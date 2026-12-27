<?php
declare(strict_types=1);

namespace Rookery\Auth;

use Rookery\Db;
use Rookery\Http\HttpError;

/** User repository. */
final class Users
{
    public function __construct(private readonly Db $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE email = ?', [self::normalizeEmail($email)]);
    }

    public function create(string $email, string $displayName, bool $isAdmin, ?string $webauthnHandle = null, ?int $invitedBy = null, bool $canInvite = false): int
    {
        $email = self::normalizeEmail($email);
        if ($this->findByEmail($email) !== null) {
            throw new HttpError(409, 'email_taken', 'That email address already has an account.');
        }
        $this->db->run(
            'INSERT INTO users (email, display_name, webauthn_handle, is_admin, can_invite, invited_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$email, $displayName, $webauthnHandle ?? random_bytes(32), $isAdmin ? 1 : 0, $canInvite ? 1 : 0, $invitedBy]
        );
        return $this->db->lastId();
    }

    public static function normalizeEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw HttpError::badRequest('Please enter a valid email address.', 'invalid_email');
        }
        return $email;
    }

    /** Top bar colors a person may pick (the first is the original). Hex values live in app.css and theme.js. */
    public const TOPBAR_COLORS = ['navy', 'teal', 'green', 'purple', 'berry', 'red', 'brown', 'slate'];

    /** The name shown under "RookeryList" in the top bar: empty means none (stored as NULL). */
    public static function validateTopbarName(string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > 30 || preg_match('/[\p{C}]/u', $name)) {
            throw HttpError::badRequest('Please keep the name to 30 characters or fewer.', 'invalid_topbar_name');
        }
        return $name;
    }

    public static function validateDisplayName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\p{C}]/u', $name)) {
            throw HttpError::badRequest('Please enter a name (up to 100 characters).', 'invalid_name');
        }
        return $name;
    }

    /**
     * Public shape of a user for API responses.
     * @param array<string, mixed> $u
     * @return array{id: int, email: mixed, displayName: mixed, isAdmin: bool, canInvite: bool, showAddedBy: bool, topbarColor: string, topbarName: ?string}
     */
    public static function publicView(array $u): array
    {
        return [
            'id' => (int) $u['id'],
            'email' => $u['email'],
            'displayName' => $u['display_name'],
            'isAdmin' => (bool) $u['is_admin'],
            'canInvite' => self::canInvite($u),
            'showAddedBy' => (bool) ($u['show_added_by'] ?? true), // "added by Ana" on shared lists, for this person's eyes
            // This person's own top bar (all their devices): a color key and an optional name under "RookeryList".
            'topbarColor' => in_array($u['topbar_color'] ?? null, self::TOPBAR_COLORS, true) ? (string) $u['topbar_color'] : 'navy',
            'topbarName' => isset($u['topbar_name']) && $u['topbar_name'] !== '' ? (string) $u['topbar_name'] : null,
        ];
    }

    /**
     * Admins can always invite new people; members only when an admin allowed it.
     * @param array<string, mixed> $u
     */
    public static function canInvite(array $u): bool
    {
        return $u['disabled_at'] === null && ((bool) $u['is_admin'] || (bool) ($u['can_invite'] ?? false));
    }
}
