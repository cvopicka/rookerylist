<?php
declare(strict_types=1);

namespace Rookery\Auth;

use Rookery\Config;
use Rookery\Db;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Security\Crypto;

/**
 * Database-backed sessions. The browser holds a random 256-bit token in an
 * HttpOnly cookie; only its SHA-256 is stored, so a DB leak cannot hijack sessions.
 */
final class SessionManager
{
    private const ANON_TTL = 3600;
    private const TOUCH_INTERVAL = 300;

    public function __construct(private readonly Db $db, private readonly Config $config)
    {
    }

    public function cookieName(): string
    {
        // __Host- prefix: browser enforces Secure, Path=/ and no Domain attribute.
        return $this->config->isSecure() ? '__Host-rookery' : 'rookery';
    }

    public function load(Request $request): ?Session
    {
        $token = $request->cookies[$this->cookieName()] ?? '';
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        $row = $this->db->one(
            'SELECT s.*, u.disabled_at FROM sessions s LEFT JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()',
            [hash('sha256', $token, true)]
        );
        if ($row === null || ($row['user_id'] !== null && $row['disabled_at'] !== null)) {
            return null;
        }
        $session = self::hydrate($row);
        if ($row['user_id'] !== null && strtotime($row['last_seen_at'] . ' UTC') < time() - self::TOUCH_INTERVAL) {
            $this->db->run(
                'UPDATE sessions SET last_seen_at = UTC_TIMESTAMP(), ip = ?, user_agent = ?,
                   expires_at = LEAST(DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND), DATE_ADD(created_at, INTERVAL ? SECOND))
                 WHERE id = ?',
                [$request->ip, $request->userAgent(), $this->config->int('session_idle_ttl', 2592000),
                 $this->config->int('session_absolute_ttl', 7776000), $session->id]
            );
        }
        return $session;
    }

    /** Existing session, or a fresh anonymous one (needed to carry CSRF + ceremony state). */
    public function ensure(Request $request, Response $response): Session
    {
        return $this->load($request) ?? $this->create($request, $response, null);
    }

    /** Start an authenticated session, destroying the old one (prevents session fixation). */
    public function login(Request $request, Response $response, ?Session $old, int $userId): Session
    {
        if ($old !== null) {
            $this->db->run('DELETE FROM sessions WHERE id = ?', [$old->id]);
        }
        return $this->create($request, $response, $userId);
    }

    public function logout(Session $session, Response $response): void
    {
        $this->db->run('DELETE FROM sessions WHERE id = ?', [$session->id]);
        $response->addCookie($this->cookie('', -1));
    }

    public function saveData(Session $session): void
    {
        $this->db->run('UPDATE sessions SET data = ? WHERE id = ?', [
            $session->data === [] ? null : json_encode($session->data, JSON_THROW_ON_ERROR), $session->id,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        return $this->db->all(
            'SELECT id, created_at, last_seen_at, ip, user_agent FROM sessions
             WHERE user_id = ? AND expires_at > UTC_TIMESTAMP() ORDER BY last_seen_at DESC',
            [$userId]
        );
    }

    public function revoke(int $userId, int $sessionId): bool
    {
        return $this->db->run('DELETE FROM sessions WHERE id = ? AND user_id = ?', [$sessionId, $userId])->rowCount() > 0;
    }

    public function revokeAll(int $userId, ?int $exceptSessionId = null): int
    {
        return $this->db->run('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, $exceptSessionId ?? 0])->rowCount();
    }

    public function purgeExpired(): int
    {
        return $this->db->run('DELETE FROM sessions WHERE expires_at <= UTC_TIMESTAMP()')->rowCount();
    }

    private function create(Request $request, Response $response, ?int $userId): Session
    {
        $token = Crypto::token(32);
        $csrf = Crypto::token(32);
        $ttl = $userId === null ? self::ANON_TTL : $this->config->int('session_idle_ttl', 2592000);
        $this->db->run(
            'INSERT INTO sessions (token_hash, user_id, csrf_token, auth_at, expires_at, ip, user_agent)
             VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND), ?, ?)',
            [hash('sha256', $token, true), $userId, $csrf, $userId === null ? null : Db::now(), $ttl, $request->ip, $request->userAgent()]
        );
        $response->addCookie($this->cookie($token, $userId === null ? 0 : $this->config->int('session_absolute_ttl', 7776000)));
        return new Session($this->db->lastId(), $userId, $csrf, [], $userId === null ? null : time());
    }

    /** @param int $maxAge 0 = browser-session cookie, negative = delete */
    private function cookie(string $value, int $maxAge): string
    {
        $c = $this->cookieName() . '=' . $value . '; Path=/; HttpOnly; SameSite=Strict';
        if ($this->config->isSecure()) {
            $c .= '; Secure';
        }
        if ($maxAge !== 0) {
            $c .= '; Max-Age=' . max(0, $maxAge);
        }
        return $c;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): Session
    {
        $data = $row['data'] !== null ? json_decode((string) $row['data'], true) : [];
        return new Session(
            (int) $row['id'],
            $row['user_id'] !== null ? (int) $row['user_id'] : null,
            (string) $row['csrf_token'],
            is_array($data) ? $data : [],
            $row['auth_at'] !== null ? (int) strtotime($row['auth_at'] . ' UTC') : null,
        );
    }
}
