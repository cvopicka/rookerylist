<?php
declare(strict_types=1);

namespace Rookery;

use Rookery\Auth\Audit;
use Rookery\Auth\Invites;
use Rookery\Auth\Passkeys;
use Rookery\Auth\RecoveryAlerts;
use Rookery\Auth\Session;
use Rookery\Auth\SessionManager;
use Rookery\Auth\Users;
use Rookery\Controller\AccountController;
use Rookery\Controller\AdminController;
use Rookery\Controller\AuthController;
use Rookery\Controller\HelpController;
use Rookery\Controller\InviteController;
use Rookery\Controller\ListController;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;
use Rookery\Security\Crypto;
use Rookery\Security\Headers;
use Rookery\Security\RateLimiter;
use Rookery\Security\RecoveryCodes;
use Rookery\Security\Totp;

/** Service container + request pipeline. One instance per request. */
final class App
{
    public readonly Db $db;
    public readonly Crypto $crypto;
    public readonly SessionManager $sessions;
    public readonly Users $users;
    public readonly Passkeys $passkeys;
    public readonly Invites $invites;
    public readonly RateLimiter $limiter;
    public readonly RecoveryCodes $recoveryCodes;
    public readonly Audit $audit;
    public readonly RecoveryAlerts $recoveryAlerts;

    /** Session for the current request (set by the pipeline / login). */
    public ?Session $session = null;
    /** Cookies queued by handlers during the current request. */
    public Response $cookieJar;

    public function __construct(public readonly Config $config, ?Db $db = null)
    {
        $this->db = $db ?? new Db($config->get('db'));
        $this->crypto = new Crypto($config->appKey());
        $this->sessions = new SessionManager($this->db, $config);
        $this->users = new Users($this->db);
        $this->passkeys = new Passkeys($this->db, $config);
        $this->invites = new Invites($this->db, $config);
        $this->limiter = new RateLimiter($this->db);
        $this->recoveryCodes = new RecoveryCodes($this->db, $this->crypto);
        $this->recoveryAlerts = new RecoveryAlerts($this->db);
        $this->audit = new Audit($this->db);
        $this->cookieJar = new Response();
    }

    public function handle(Request $request): Response
    {
        $this->session = null;
        $this->cookieJar = new Response();
        try {
            $this->guardCsrf($request);
            $response = $this->router()->dispatch($request);
        } catch (HttpError $e) {
            $response = Response::json(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra, $e->status);
            if ($e->status === 429 && isset($e->extra['retryAfter'])) {
                $response->headers['Retry-After'] = (string) $e->extra['retryAfter'];
            }
        } catch (\Throwable $e) {
            $this->logError($e);
            $msg = $this->config->get('debug') ? $e->getMessage() : 'Something went wrong on the server.';
            $response = Response::json(['error' => 'server_error', 'message' => $msg], 500);
        }
        foreach ($this->cookieJar->cookies() as $c) {
            $response->addCookie($c);
        }
        Headers::apply($response, $this->config->isSecure());
        $this->maybeHousekeep();
        return $response;
    }

    /**
     * Every state-changing request must (1) come from our own origin and
     * (2) carry the session's CSRF token in the X-CSRF-Token header.
     */
    private function guardCsrf(Request $request): void
    {
        if (in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $origin = $request->header('origin');
        if ($origin === null || !hash_equals($this->config->origin(), $origin)) {
            throw HttpError::forbidden('Cross-site request blocked.', 'bad_origin');
        }
        $session = $this->sessions->load($request);
        $token = $request->header('x-csrf-token') ?? '';
        if ($session === null || !hash_equals($session->csrfToken, $token)) {
            throw HttpError::forbidden('Your session expired. Please reload the page.', 'bad_csrf');
        }
        $this->session = $session;
    }

    /** The release running (stamped into VERSION by the release build), or "development". */
    public static function version(): string
    {
        $file = dirname(__DIR__) . '/VERSION';
        $v = is_file($file) ? trim((string) file_get_contents($file)) : '';
        return preg_match('/^v[0-9A-Za-z.\-]{1,40}$/', $v) ? $v : 'development';
    }

    /** Current session, creating an anonymous one if needed. */
    public function session(Request $request): Session
    {
        return $this->session ??= $this->sessions->ensure($request, $this->cookieJar);
    }

    /** @return array<string, mixed> the signed-in user row */
    public function requireUser(Request $request): array
    {
        $session = $this->session ?? $this->sessions->load($request);
        $this->session = $session;
        $user = $session?->userId !== null ? $this->users->find($session->userId) : null;
        if ($user === null || $user['disabled_at'] !== null) {
            throw HttpError::unauthorized();
        }
        return $user;
    }

    /** Admin mode stays unlocked for this long after the last admin action... */
    public const ADMIN_IDLE = 900;
    /** ...and never longer than this after unlocking. */
    public const ADMIN_MAX = 3600;

    /**
     * Admin powers require the account to be an admin AND admin mode to be unlocked
     * in this session (a separate passkey/code confirmation, see AdminController::elevate).
     * @return array<string, mixed>
     */
    public function requireAdmin(Request $request): array
    {
        $user = $this->requireUser($request);
        if (!$user['is_admin']) {
            throw HttpError::forbidden('Only an administrator can do that.');
        }
        $session = $this->session($request);
        if ($this->adminUnlockedUntil($session) === null) {
            throw HttpError::forbidden('Admin mode is locked. Confirm it is you to unlock it.', 'admin_locked');
        }
        // Sliding idle window, capped by ADMIN_MAX since unlocking.
        $session->data['admin_until'] = min(time() + self::ADMIN_IDLE, (int) $session->data['admin_since'] + self::ADMIN_MAX);
        $this->sessions->saveData($session);
        return $user;
    }

    /** Epoch when admin mode re-locks, or null if it is locked. */
    public function adminUnlockedUntil(Session $session): ?int
    {
        $until = (int) ($session->data['admin_until'] ?? 0);
        $since = (int) ($session->data['admin_since'] ?? 0);
        return $until > time() && $since > time() - self::ADMIN_MAX ? $until : null;
    }

    /**
     * Check a 6-digit authenticator code for $user, consuming its time-step so it
     * can never be used twice (also safe against two simultaneous submissions).
     * @param array<string, mixed> $user
     */
    public function consumeTotp(array $user, string $code): bool
    {
        if ($user['totp_secret_enc'] === null) {
            return false;
        }
        $secret = $this->crypto->decrypt((string) $user['totp_secret_enc'], 'totp');
        $step = Totp::verify($secret, $code, $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null);
        if ($step === null) {
            return false;
        }
        return $this->db->run(
            'UPDATE users SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
            [$step, $user['id'], $step]
        )->rowCount() === 1;
    }

    /** Sensitive changes need a sign-in within the last few minutes. */
    public function requireRecentAuth(): void
    {
        $authAt = $this->session->authAt ?? 0;
        if ($authAt < time() - $this->config->int('reauth_window', 900)) {
            throw HttpError::forbidden('For your security, please confirm it is you by signing in again.', 'reauth_required');
        }
    }

    /** Lists service wired with the configured photo storage directory. */
    public function lists(): Lists\Lists
    {
        $dir = (string) ($this->config->get('upload_dir') ?: Lists\Photos::defaultDir());
        return new Lists\Lists($this->db, new Lists\Photos($this->db, $dir));
    }

    public function sharing(?Lists\Lists $lists = null): Lists\Sharing
    {
        return new Lists\Sharing($this->db, $lists ?? $this->lists());
    }

    /**
     * @param string $signedInWith how: "passkey:<id>" or "password" (a recovery link asks each of
     *                             these separately whether it was really you, see RecoveryAlerts)
     */
    public function startUserSession(Request $request, int $userId, string $signedInWith): Session
    {
        $this->session = $this->sessions->login($request, $this->cookieJar, $this->session, $userId);
        $this->session->data['signed_in_with'] = $signedInWith;
        $this->sessions->saveData($this->session);
        return $this->session;
    }

    /** How this session signed in (sessions from before v0.6.9 count as their own device). */
    public function signedInWith(): string
    {
        $how = $this->session->data['signed_in_with'] ?? null;
        return is_string($how) ? $how : 'session:' . ($this->session->id ?? 0);
    }

    private function router(): Router
    {
        $r = new Router();
        (new AuthController($this))->routes($r);
        (new InviteController($this))->routes($r);
        (new AccountController($this))->routes($r);
        (new AdminController($this))->routes($r);
        (new HelpController($this))->routes($r);
        (new ListController($this))->routes($r);
        return $r;
    }

    /**
     * Now and then (1 request in `housekeeping_one_in`, default 100) tidy up in passing, so a host without cron jobs still
     * stays tidy. 0 turns it off: the tests do, because random cleanup in the middle of a test makes it flaky.
     */
    private function maybeHousekeep(): void
    {
        $oneIn = $this->config->int('housekeeping_one_in', 100);
        if ($oneIn <= 0 || random_int(1, $oneIn) !== 1) {
            return;
        }
        try {
            $this->sessions->purgeExpired();
            $this->limiter->purgeOld();
            $lists = $this->lists();
            $lists->autoClear();
            $lists->purgeExpiredTrash();
            $this->sharing($lists)->cleanup();
        } catch (\Throwable $e) {
            $this->logError($e);
        }
    }

    public function logError(\Throwable $e): void
    {
        $line = sprintf("[%s] %s: %s in %s:%d\n", gmdate('c'), $e::class, $e->getMessage(), $e->getFile(), $e->getLine());
        @error_log($line, 3, dirname(__DIR__) . '/storage/logs/error.log');
    }
}
