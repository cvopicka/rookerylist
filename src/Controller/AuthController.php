<?php
declare(strict_types=1);

namespace Rookery\Controller;

use Rookery\App;
use Rookery\Auth\Users;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;
use Rookery\Security\Passwords;
use Rookery\Security\RecoveryCodes;

/** Sign-in and sign-out. */
final class AuthController
{
    private const CHALLENGE_TTL = 300;
    private const SECOND_FACTOR_TTL = 300;

    public function __construct(private readonly App $app)
    {
    }

    public function routes(Router $r): void
    {
        $r->add('GET', '/api/session', $this->status(...));
        $r->add('POST', '/api/auth/passkey/options', $this->passkeyOptions(...));
        $r->add('POST', '/api/auth/passkey/verify', $this->passkeyVerify(...));
        $r->add('POST', '/api/auth/password', $this->password(...));
        $r->add('POST', '/api/auth/second-factor', $this->secondFactor(...));
        $r->add('POST', '/api/auth/logout', $this->logout(...));
    }

    /** Who am I? Also issues the CSRF token the client must echo on every change. */
    private function status(Request $req): Response
    {
        $session = $this->app->session($req);
        $user = $session->userId !== null ? $this->app->users->find($session->userId) : null;
        $pending = isset($session->data['pending_user'], $session->data['pending_at'])
            && $session->data['pending_at'] > time() - self::SECOND_FACTOR_TTL;
        return Response::json([
            'authenticated' => $user !== null,
            'user' => $user !== null ? Users::publicView($user) : null,
            'csrfToken' => $session->csrfToken,
            'secondFactorPending' => $user === null && $pending,
            'adminUnlockedUntil' => $user !== null && $user['is_admin'] ? $this->app->adminUnlockedUntil($session) : null,
            'appName' => $this->app->config->get('app_name', 'RookeryList'),
            // Signed in only (versions help attackers): lets the app notice a newer release.
            'version' => $user !== null ? App::version() : null,
        ]);
    }

    private function passkeyOptions(Request $req): Response
    {
        $this->app->limiter->hit('passkey_options', $req->ip, 60, 900);
        $session = $this->app->session($req);
        $opts = $this->app->passkeys->loginOptions();
        $session->data['login_challenge'] = $opts['challenge'];
        $session->data['login_challenge_at'] = time();
        $this->app->sessions->saveData($session);
        return Response::json(['publicKey' => $opts['options']]);
    }

    private function passkeyVerify(Request $req): Response
    {
        $this->app->limiter->hit('passkey_login', $req->ip, 30, 900);
        $session = $this->app->session($req);
        $challenge = $this->takeChallenge($session->data, 'login_challenge');
        $this->app->sessions->saveData($session);
        try {
            $who = $this->app->passkeys->verifyLogin($req->arr('credential'), $challenge);
        } catch (HttpError $e) {
            $this->app->audit->log('login.passkey_failed', null, $req, ['reason' => $e->errorCode]);
            throw $e;
        }
        $this->app->startUserSession($req, $who['user'], 'passkey:' . $who['credential']);
        $this->app->audit->log('login.passkey', $who['user'], $req);
        return $this->signedIn($who['user']);
    }

    /** Step 1 of the fallback: email + password. Always followed by an authenticator code. */
    private function password(Request $req): Response
    {
        $email = $req->str('email', 254);
        $password = $req->str('password', Passwords::MAX_LENGTH);
        $this->app->limiter->hit('password_ip', $req->ip, 20, 900);
        $this->app->limiter->hit('password_email', mb_strtolower($email), 10, 900);

        try {
            $user = $this->app->users->findByEmail($email);
        } catch (HttpError) {
            $user = null;
        }
        $usable = $user !== null && $user['disabled_at'] === null && $user['totp_enabled_at'] !== null;
        if (!Passwords::verify($password, $usable ? $user['password_hash'] : null)) {
            $this->app->audit->log('login.password_failed', $user['id'] ?? null, $req);
            throw new HttpError(401, 'bad_credentials', 'That email and password do not match.');
        }
        if (Passwords::needsRehash((string) $user['password_hash'])) {
            $this->app->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, Passwords::algo()), $user['id']]);
        }
        $session = $this->app->session($req);
        $session->data['pending_user'] = (int) $user['id'];
        $session->data['pending_at'] = time();
        $this->app->sessions->saveData($session);
        return Response::json(['status' => 'second_factor_required']);
    }

    /** Step 2: a 6-digit authenticator code, or a one-time recovery code. */
    private function secondFactor(Request $req): Response
    {
        $session = $this->app->session($req);
        $userId = (int) ($session->data['pending_user'] ?? 0);
        if ($userId === 0 || ($session->data['pending_at'] ?? 0) < time() - self::SECOND_FACTOR_TTL) {
            throw new HttpError(401, 'second_factor_expired', 'That took too long. Please enter your password again.');
        }
        $this->app->limiter->hit('second_factor', (string) $userId, 5, 900);
        $code = $req->str('code', 20);
        $user = $this->app->users->find($userId);
        if ($user === null || $user['totp_secret_enc'] === null) {
            throw new HttpError(401, 'bad_code', 'That code is not right.');
        }

        $method = null;
        if (preg_match('/^\s*\d{3}\s?\d{3}\s*$/', $code)) {
            $method = $this->app->consumeTotp($user, $code) ? 'totp' : null;
        } elseif ($this->app->recoveryCodes->consume($userId, RecoveryCodes::normalize($code))) {
            $method = 'recovery_code';
        }

        if ($method === null) {
            $this->app->audit->log('login.second_factor_failed', $userId, $req);
            throw new HttpError(401, 'bad_code', 'That code is not right. Check the time on your phone and try again.');
        }
        $this->app->limiter->clear('second_factor', (string) $userId);
        $this->app->startUserSession($req, $userId, 'password');
        $this->app->audit->log('login.password_' . $method, $userId, $req);
        return $this->signedIn($userId, $method === 'recovery_code' ? $this->app->recoveryCodes->remaining($userId) : null);
    }

    private function logout(Request $req): Response
    {
        $session = $this->app->session;
        if ($session !== null) {
            $this->app->audit->log('logout', $session->userId, $req);
            $this->app->sessions->logout($session, $this->app->cookieJar);
        }
        return Response::noContent();
    }

    private function signedIn(int $userId, ?int $recoveryCodesLeft = null): Response
    {
        $user = $this->app->users->find($userId);
        return Response::json([
            'authenticated' => true,
            'user' => Users::publicView((array) $user),
            'csrfToken' => $this->app->session?->csrfToken,
            'recoveryCodesLeft' => $recoveryCodesLeft,
        ]);
    }

    /**
     * Pop a one-time challenge out of session data (removed even if verification later fails).
     * @param array<string, mixed> $data
     */
    public static function takeChallenge(array &$data, string $key): string
    {
        $challenge = $data[$key] ?? null;
        $at = (int) ($data[$key . '_at'] ?? 0);
        unset($data[$key], $data[$key . '_at']);
        if (!is_string($challenge) || $at < time() - self::CHALLENGE_TTL) {
            throw HttpError::badRequest('That sign-in attempt expired. Please try again.', 'challenge_expired');
        }
        return $challenge;
    }
}
