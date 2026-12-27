<?php
declare(strict_types=1);

namespace Rookery\Auth;

use Rookery\Db;

/**
 * An administrator can always help someone back in with a recovery link, but never silently (v0.6.9):
 *  - while a link is unused, the person sees it on their own devices and can cancel it;
 *  - once used, every OTHER way they sign in asks once "Was that you?", and "No" removes the passkey
 *    the link added. The passkey made by the link cannot answer for the other devices.
 * Whoever runs the server can still get in by other means; the point is that it is never quiet.
 */
final class RecoveryAlerts
{
    public function __construct(private readonly Db $db)
    {
    }

    /** Who made a recovery link, in plain words. */
    public static function madeBy(?string $name, bool $onServer): string
    {
        return $onServer ? 'an administrator (from the server)' : ($name ?? 'an administrator');
    }

    /**
     * A recovery link was just used: remember the passkey it added and who made the link.
     * @param array<string, mixed> $invite
     */
    public function record(int $userId, int $credentialId, array $invite): void
    {
        $maker = $invite['created_by'] !== null ? $this->db->value('SELECT display_name FROM users WHERE id = ?', [$invite['created_by']]) : null;
        $this->db->run(
            'INSERT INTO recovery_alerts (user_id, credential_id, made_by, made_by_name, made_on_server, made_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $credentialId, $invite['created_by'], is_string($maker) ? $maker : null, $invite['created_by'] === null ? 1 : 0, $invite['created_at']]
        );
    }

    /**
     * Recovery links made for this person that nobody has used yet.
     * @return list<array{id: int, madeBy: string, createdAt: string, expiresAt: string}>
     */
    public function openLinks(int $userId): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'madeBy' => self::madeBy($r['display_name'], $r['created_by'] === null),
            'createdAt' => (string) $r['created_at'],
            'expiresAt' => (string) $r['expires_at'],
        ], $this->db->all(
            "SELECT i.id, i.created_by, i.created_at, i.expires_at, u.display_name FROM invites i
             LEFT JOIN users u ON u.id = i.created_by
             WHERE i.purpose = 'recovery' AND i.target_user_id = ? AND i.used_at IS NULL AND i.expires_at > UTC_TIMESTAMP()
             ORDER BY i.id",
            [$userId]
        ));
    }

    /** The person cancels a recovery link made for them. */
    public function cancelLink(int $userId, int $inviteId): bool
    {
        return $this->db->run(
            "DELETE FROM invites WHERE id = ? AND purpose = 'recovery' AND target_user_id = ? AND used_at IS NULL",
            [$inviteId, $userId]
        )->rowCount() > 0;
    }

    /**
     * Used recovery links this sign-in method has not answered yet.
     * `mine` = this device signed in with the passkey the link made (it can only say OK, for itself).
     * @return list<array{id: int, madeBy: string, madeAt: string, usedAt: string, passkeyName: string, mine: bool}>
     */
    public function unanswered(int $userId, string $signedInWith): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'madeBy' => self::madeBy($r['made_by_name'], (bool) $r['made_on_server']),
            'madeAt' => (string) $r['made_at'],
            'usedAt' => (string) $r['used_at'],
            'passkeyName' => (string) $r['name'],
            'mine' => $signedInWith === 'passkey:' . $r['credential_id'],
        ], $this->db->all(
            'SELECT a.id, a.credential_id, a.made_by_name, a.made_on_server, a.made_at, a.used_at, c.name
             FROM recovery_alerts a JOIN webauthn_credentials c ON c.id = a.credential_id
             WHERE a.user_id = ? AND NOT EXISTS (SELECT 1 FROM recovery_alert_seen s WHERE s.alert_id = a.id AND s.seen_with = ?)
             ORDER BY a.id',
            [$userId, $signedInWith]
        ));
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, int $alertId): ?array
    {
        return $this->db->one('SELECT * FROM recovery_alerts WHERE id = ? AND user_id = ?', [$alertId, $userId]);
    }

    /** "Yes, that was me", from one sign-in method. */
    public function confirm(int $alertId, string $signedInWith): void
    {
        $this->db->run('INSERT IGNORE INTO recovery_alert_seen (alert_id, seen_with) VALUES (?, ?)', [$alertId, $signedInWith]);
    }
}
