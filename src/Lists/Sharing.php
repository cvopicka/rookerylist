<?php
declare(strict_types=1);

namespace Rookery\Lists;

use Rookery\Db;
use Rookery\Http\HttpError;
use Rookery\Security\Crypto;

/**
 * Sharing a list with other people (v0.3).
 *
 * Rules (decided 2026-11-22/23, see CLAUDE.md):
 *  - Only the owner shares, with a single-use link valid SHARE_DAYS. The person opening it
 *    must already have an account and be signed in. Nobody can look up who has an account.
 *  - Everyone on a list may add, edit, complete and remove items. Only the owner renames,
 *    deletes, clears completed, changes auto-delete, shares or removes people.
 *  - Members can hide or leave. The owner cannot leave: transfer first (or delete), so a
 *    list is never ownerless.
 *  - When an owner's account is disabled, each SHARED list passes automatically to its
 *    longest-standing active member (succession). Never-shared lists stay put. Admins have
 *    no power over anyone's lists: they manage accounts, never content.
 */
final class Sharing
{
    public const SHARE_DAYS = 7;
    public const MAX_MEMBERS = 50;
    public const MAX_OPEN_SHARES = 20;

    public function __construct(private readonly Db $db, private readonly Lists $lists)
    {
    }

    /**
     * New single-use join link for a list (owner only, checked by the caller).
     * @param array<string, mixed> $list
     * @return array{id: int, token: string, expiresAt: string}
     */
    public function createShare(array $list, int $userId): array
    {
        $open = (int) $this->db->value(
            'SELECT COUNT(*) FROM list_shares WHERE list_id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [$list['id']]
        );
        if ($open >= self::MAX_OPEN_SHARES) {
            throw HttpError::badRequest('This list has too many unused share links. Cancel some first.', 'too_many_shares');
        }
        $token = Crypto::token(32);
        $expires = gmdate('Y-m-d H:i:s', time() + self::SHARE_DAYS * 86400);
        $this->db->run(
            'INSERT INTO list_shares (list_id, token_hash, created_by, expires_at) VALUES (?, ?, ?, ?)',
            [$list['id'], hash('sha256', $token, true), $userId, $expires]
        );
        return ['id' => $this->db->lastId(), 'token' => $token, 'expiresAt' => $expires];
    }

    /**
     * Unused, unexpired share links of a list (for the owner to see and cancel).
     * @param array<string, mixed> $list
     * @return list<array{id: int, createdAt: mixed, expiresAt: mixed}>
     */
    public function pendingShares(array $list): array
    {
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'createdAt' => $r['created_at'], 'expiresAt' => $r['expires_at']], $this->db->all(
            'SELECT id, created_at, expires_at FROM list_shares
             WHERE list_id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC',
            [$list['id']]
        ));
    }

    /** @param array<string, mixed> $list */
    public function revokeShare(array $list, int $shareId): void
    {
        $n = $this->db->run('DELETE FROM list_shares WHERE id = ? AND list_id = ? AND used_at IS NULL', [$shareId, $list['id']])->rowCount();
        if ($n === 0) {
            throw HttpError::notFound('That share link is already used or gone.');
        }
    }

    /**
     * A valid (unused, unexpired) share link and its list, or null.
     * @return array<string, mixed>|null
     */
    public function findShare(string $token, bool $forUpdate = false): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        return $this->db->one(
            'SELECT s.*, l.name AS list_name, l.kind AS list_kind, l.owner_id, u.display_name AS owner_name
             FROM list_shares s
             JOIN lists l ON l.id = s.list_id AND l.deleted_at IS NULL AND l.is_private = 0
             JOIN users u ON u.id = l.owner_id
             WHERE s.token_hash = ? AND s.used_at IS NULL AND s.expires_at > UTC_TIMESTAMP()'
            . ($forUpdate ? ' FOR UPDATE' : ''),
            [hash('sha256', $token, true)]
        );
    }

    /**
     * Join a list with a share link. Opening your own list's link, or one for a list you are
     * already on, does not use it up (it can still be passed to the right person).
     * @return array{listId: int, listName: string, ownerId: int, already: bool}
     */
    public function accept(string $token, int $userId): array
    {
        return $this->db->transaction(function () use ($token, $userId) {
            $share = $this->findShare($token, true);
            if ($share === null) {
                throw HttpError::notFound('This share link has expired or was already used. Ask for a new one.', 'share_invalid');
            }
            $listId = (int) $share['list_id'];
            $result = ['listId' => $listId, 'listName' => (string) $share['list_name'], 'ownerId' => (int) $share['owner_id'], 'already' => true];
            if ($this->isMember($listId, $userId)) {
                return $result;
            }
            if ((int) $this->db->value('SELECT COUNT(*) FROM list_members WHERE list_id = ?', [$listId]) >= self::MAX_MEMBERS) {
                throw HttpError::badRequest('This list already has as many people as it can.', 'list_full_members');
            }
            $this->lists->addMember($listId, $userId);
            $this->db->run('UPDATE list_shares SET used_at = UTC_TIMESTAMP(), used_by = ? WHERE id = ?', [$userId, $share['id']]);
            $this->lists->touch($listId);
            $this->notify((int) $share['owner_id'], sprintf('%s joined your list "%s".', $this->displayName($userId), $share['list_name']));
            $result['already'] = false;
            return $result;
        });
    }

    public function isMember(int $listId, int $userId): bool
    {
        return $this->db->value('SELECT 1 FROM list_members WHERE list_id = ? AND user_id = ?', [$listId, $userId]) !== null;
    }

    /**
     * Everyone on a list, owner first, then by when they joined. Display names only:
     * members never see each other's email addresses.
     * @param array<string, mixed> $list
     * @return list<array{id: int, displayName: mixed, isOwner: bool, joinedAt: mixed, active: bool}>
     */
    public function members(array $list): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'], 'displayName' => $r['display_name'],
            'isOwner' => (int) $r['id'] === (int) $list['owner_id'],
            'joinedAt' => $r['joined_at'], 'active' => $r['disabled_at'] === null,
        ], $this->db->all(
            'SELECT u.id, u.display_name, u.disabled_at, m.joined_at FROM list_members m JOIN users u ON u.id = m.user_id
             WHERE m.list_id = ? ORDER BY u.id = ? DESC, m.joined_at, u.id',
            [$list['id'], $list['owner_id']]
        ));
    }

    /**
     * Take someone off a list: the owner removing a member, or a member leaving.
     * @param array<string, mixed> $list
     */
    public function removeMember(array $list, int $memberId, int $byUserId): void
    {
        if ($memberId === (int) $list['owner_id']) {
            throw HttpError::badRequest('The owner cannot leave their own list. Give it to someone else first, or delete it.', 'owner_cannot_leave');
        }
        $this->db->transaction(function () use ($list, $memberId, $byUserId) {
            $n = $this->db->run('DELETE FROM list_members WHERE list_id = ? AND user_id = ?', [$list['id'], $memberId])->rowCount();
            if ($n === 0) {
                throw HttpError::notFound('That person is not on this list.');
            }
            $this->lists->touch((int) $list['id']);
            if ($byUserId === $memberId) {
                $this->notify((int) $list['owner_id'], sprintf('%s left your list "%s".', $this->displayName($memberId), $list['name']));
            } else {
                $this->notify($memberId, sprintf('%s took you off the list "%s".', $this->displayName($byUserId), $list['name']));
            }
        });
    }

    /**
     * Hand a list to another member. With $leave, the former owner then leaves it
     * ("Give it to Bob instead" when deleting a shared list).
     * @param array<string, mixed> $list
     */
    public function transfer(array $list, int $toUserId, bool $leave): void
    {
        $fromId = (int) $list['owner_id'];
        if ($toUserId === $fromId) {
            throw HttpError::badRequest('You already own this list.');
        }
        $this->db->transaction(function () use ($list, $toUserId, $leave, $fromId) {
            $ok = $this->db->value(
                'SELECT 1 FROM list_members m JOIN users u ON u.id = m.user_id
                 WHERE m.list_id = ? AND m.user_id = ? AND u.disabled_at IS NULL',
                [$list['id'], $toUserId]
            );
            if ($ok === null) {
                throw HttpError::badRequest('You can only give a list to someone who is on it.', 'not_a_member');
            }
            $this->db->run('UPDATE lists SET owner_id = ?, rev = rev + 1 WHERE id = ?', [$toUserId, $list['id']]);
            // A hidden list is no use to its new owner: show it again.
            $this->db->run('UPDATE list_members SET hidden_at = NULL WHERE list_id = ? AND user_id = ?', [$list['id'], $toUserId]);
            if ($leave) {
                $this->db->run('DELETE FROM list_members WHERE list_id = ? AND user_id = ?', [$list['id'], $fromId]);
            }
            $this->notify($toUserId, sprintf('%s gave you the list "%s". You are its owner now.', $this->displayName($fromId), $list['name']));
        });
    }

    /**
     * Automatic succession when an account is disabled: every shared list it owns passes to
     * its longest-standing active member. The former owner stays a member (so nothing is
     * lost if the account comes back). Lists nobody else is on stay where they are.
     * @return list<array{listId: int, newOwnerId: int}>
     */
    public function succession(int $disabledUserId): array
    {
        return $this->db->transaction(function () use ($disabledUserId) {
            $moved = [];
            $owned = $this->db->all('SELECT id, name FROM lists WHERE owner_id = ? FOR UPDATE', [$disabledUserId]);
            foreach ($owned as $l) {
                $heir = $this->db->value(
                    'SELECT m.user_id FROM list_members m JOIN users u ON u.id = m.user_id
                     WHERE m.list_id = ? AND m.user_id <> ? AND u.disabled_at IS NULL
                     ORDER BY m.joined_at, m.user_id LIMIT 1',
                    [$l['id'], $disabledUserId]
                );
                if ($heir === null) {
                    continue;
                }
                $this->db->run('UPDATE lists SET owner_id = ?, rev = rev + 1 WHERE id = ?', [(int) $heir, $l['id']]);
                $this->db->run('UPDATE list_members SET hidden_at = NULL WHERE list_id = ? AND user_id = ?', [$l['id'], (int) $heir]);
                $this->notify((int) $heir, sprintf('You now own the list "%s": %s\'s account is no longer active.', $l['name'], $this->displayName($disabledUserId)));
                $moved[] = ['listId' => (int) $l['id'], 'newOwnerId' => (int) $heir];
            }
            return $moved;
        });
    }

    // ------------------------------------------------------------------ notices

    public function notify(int $userId, string $message): void
    {
        $this->db->run('INSERT INTO notices (user_id, message) VALUES (?, ?)', [$userId, mb_substr($message, 0, 500)]);
    }

    /** @return list<array{id: int, message: mixed, createdAt: mixed}> */
    public function notices(int $userId): array
    {
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'message' => $r['message'], 'createdAt' => $r['created_at']], $this->db->all(
            'SELECT id, message, created_at FROM notices WHERE user_id = ? AND read_at IS NULL ORDER BY id DESC LIMIT 20',
            [$userId]
        ));
    }

    public function dismissNotice(int $userId, int $noticeId): void
    {
        $this->db->run('UPDATE notices SET read_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ? AND read_at IS NULL', [$noticeId, $userId]);
    }

    /** Housekeeping: drop read notices after 30 days and used/expired share links after 30 days. */
    public function cleanup(): int
    {
        $n = $this->db->run('DELETE FROM notices WHERE read_at IS NOT NULL AND read_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)')->rowCount();
        $n += $this->db->run(
            'DELETE FROM list_shares WHERE (used_at IS NOT NULL AND used_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY))
                OR expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)'
        )->rowCount();
        return $n;
    }

    public function displayName(int $userId): string
    {
        return (string) ($this->db->value('SELECT display_name FROM users WHERE id = ?', [$userId]) ?? 'Someone');
    }
}
