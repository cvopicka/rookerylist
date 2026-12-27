<?php
declare(strict_types=1);

namespace Rookery\Auth;

use Rookery\Config;
use Rookery\Db;
use Rookery\Security\Crypto;

/** One-time sign-up and account-recovery links. Only the token's SHA-256 is stored. */
final class Invites
{
    public function __construct(private readonly Db $db, private readonly Config $config)
    {
    }

    /**
     * @param string|null $email lock the sign-up to this (already normalized) address
     * @return array{id: int, token: string, link: string}
     */
    public function create(string $purpose, ?int $createdBy, ?string $note, bool $makeAdmin, ?int $targetUserId, int $ttlSeconds, bool $grantCanInvite = false, ?string $email = null): array
    {
        $token = Crypto::token(32);
        $this->db->run(
            'INSERT INTO invites (token_hash, purpose, target_user_id, note, email, make_admin, grant_can_invite, created_by, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))',
            [hash('sha256', $token, true), $purpose, $targetUserId, $note, $email, $makeAdmin ? 1 : 0, $grantCanInvite ? 1 : 0, $createdBy, $ttlSeconds]
        );
        // Token travels in the URL fragment (#...), which browsers never send to the server or put in logs.
        $route = ['recovery' => 'recover', 'device' => 'device'][$purpose] ?? 'join';
        return ['id' => $this->db->lastId(), 'token' => $token, 'link' => $this->config->appUrl() . "/#/$route/$token"];
    }

    /** @return array<string, mixed>|null */
    public function findValid(string $token, bool $forUpdate = false): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        return $this->db->one(
            'SELECT * FROM invites WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()' . ($forUpdate ? ' FOR UPDATE' : ''),
            [hash('sha256', $token, true)]
        );
    }

    public function markUsed(int $inviteId, int $userId): void
    {
        $this->db->run('UPDATE invites SET used_at = UTC_TIMESTAMP(), used_by = ? WHERE id = ?', [$userId, $inviteId]);
    }

    /**
     * Open (unused, unexpired) links; all of them, or only sign-up links created by $createdBy.
     * @return list<array<string, mixed>>
     */
    public function listPending(?int $createdBy = null): array
    {
        $sql = "SELECT i.id, i.purpose, i.note, i.email, i.make_admin, i.grant_can_invite, i.created_at, i.expires_at,
                       t.display_name AS target_name, c.display_name AS creator_name
                FROM invites i
                LEFT JOIN users t ON t.id = i.target_user_id
                LEFT JOIN users c ON c.id = i.created_by
                WHERE i.used_at IS NULL AND i.expires_at > UTC_TIMESTAMP() AND i.purpose <> 'device'";
        $params = [];
        if ($createdBy !== null) {
            $sql .= " AND i.created_by = ? AND i.purpose = 'signup'";
            $params[] = $createdBy;
        }
        return $this->db->all($sql . ' ORDER BY i.created_at DESC', $params);
    }

    public function countOpenBy(int $userId): int
    {
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM invites WHERE created_by = ? AND purpose = 'signup' AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()",
            [$userId]
        );
    }

    /** Cancel an open link; when $createdBy is given, only if that user created it. */
    public function revoke(int $id, ?int $createdBy = null): bool
    {
        $sql = 'DELETE FROM invites WHERE id = ? AND used_at IS NULL';
        $params = [$id];
        if ($createdBy !== null) {
            $sql .= ' AND created_by = ?';
            $params[] = $createdBy;
        }
        return $this->db->run($sql, $params)->rowCount() > 0;
    }

    /** Cancel a user's unused "Add a device" links (only the newest one should work). */
    public function revokeDeviceLinks(int $userId): void
    {
        $this->db->run("DELETE FROM invites WHERE purpose = 'device' AND target_user_id = ? AND used_at IS NULL", [$userId]);
    }

    /** Cancel every open sign-up link a user created (permission removed / account disabled). */
    public function revokeAllBy(int $userId): int
    {
        return $this->db->run("DELETE FROM invites WHERE created_by = ? AND purpose = 'signup' AND used_at IS NULL", [$userId])->rowCount();
    }
}
