<?php
declare(strict_types=1);

namespace Rookery\Lists;

use Rookery\Db;
use Rookery\Http\HttpError;

/**
 * Lists, items and steps, with access control.
 *
 * Access rule (v0.3): a user may see and change a list they are a member of
 * (list_members; the owner is a member too). Owner-only actions are checked with
 * requireOwner(). Each member keeps their own sort order, list order, Everything
 * setting and "hidden" flag in their list_members row.
 * Items not reachable by the user are reported as "not found" so IDs leak nothing.
 */
final class Lists
{
    public const SORT_MODES = ['newest', 'manual', 'alpha', 'due', 'important'];
    public const CLEAR_DAYS = [7, 30, 90, 365];
    public const MAX_LISTS = 200;
    public const MAX_ITEMS_PER_LIST = 5000;
    public const MAX_STEPS = 100;
    private const GAP = 1024;
    public const TRASH_DAYS = 7;

    private readonly Photos $photos;

    public function __construct(private readonly Db $db, ?Photos $photos = null)
    {
        $this->photos = $photos ?? new Photos($db, Photos::defaultDir());
    }

    public function photos(): Photos
    {
        return $this->photos;
    }

    // ------------------------------------------------------------------ lists

    /**
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId): array
    {
        // open_count = things still to get: open items without steps, plus open steps
        // (a recipe with 3 open ingredients counts 3, not 4).
        $rows = $this->db->all(
            'SELECT l.*, ' . self::MEMBER_COLS . ',
                    COALESCE(c.open_count, 0) AS open_count, COALESCE(c.done_count, 0) AS done_count
             FROM list_members m
             JOIN lists l ON l.id = m.list_id AND l.deleted_at IS NULL
             JOIN users ou ON ou.id = l.owner_id
             LEFT JOIN (
                 SELECT li.list_id,
                        SUM(i.completed_at IS NULL AND NOT EXISTS (SELECT 1 FROM items s WHERE s.parent_id = i.id))
                      + SUM((SELECT COUNT(*) FROM items s WHERE s.parent_id = i.id AND s.completed_at IS NULL)) AS open_count,
                        SUM(i.completed_at IS NOT NULL) AS done_count
                 FROM list_items li JOIN items i ON i.id = li.item_id
                 WHERE li.deleted_at IS NULL AND li.list_id IN (SELECT list_id FROM list_members WHERE user_id = ?)
                 GROUP BY li.list_id
             ) c ON c.list_id = l.id
             WHERE m.user_id = ?
             ORDER BY m.position, l.id',
            [$userId, $userId]
        );
        return array_map(fn ($r) => self::listView($r + ['viewer_id' => $userId]), $rows);
    }

    public function create(int $userId, string $name, string $kind = 'normal'): int
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM lists WHERE owner_id = ? AND deleted_at IS NULL', [$userId]) >= self::MAX_LISTS) {
            throw HttpError::badRequest('You have reached the maximum number of lists.', 'too_many_lists');
        }
        return $this->db->transaction(function () use ($userId, $name, $kind) {
            $this->db->run(
                'INSERT INTO lists (owner_id, name, kind) VALUES (?, ?, ?)',
                [$userId, self::name($name), $kind === 'staples' ? 'staples' : 'normal']
            );
            $id = $this->db->lastId();
            $this->addMember($id, $userId);
            return $id;
        });
    }

    /** Put a user on a list (at the end of their overview). No-op if already a member. */
    public function addMember(int $listId, int $userId): void
    {
        $pos = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM list_members WHERE user_id = ?', [$userId]);
        $this->db->run(
            'INSERT IGNORE INTO list_members (list_id, user_id, position, joined_at) VALUES (?, ?, ?, UTC_TIMESTAMP())',
            [$listId, $userId, $pos]
        );
    }

    /** Columns of the viewer's own list_members row (alias m) plus sharing facts, for listView(). */
    private const MEMBER_COLS = 'm.sort_mode AS my_sort_mode, m.show_in_all AS my_show_in_all, m.hidden_at AS my_hidden_at,
                    ou.display_name AS owner_name,
                    (SELECT COUNT(*) FROM list_members x WHERE x.list_id = l.id) AS member_count';

    /** Someone changed this list or its items: phones polling it will reload. */
    public function touch(int ...$listIds): void
    {
        if ($listIds === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($listIds), '?'));
        $this->db->run("UPDATE lists SET rev = rev + 1 WHERE id IN ($in)", $listIds);
    }

    /** An item (or step) changed: touch every list it is on. */
    public function touchItem(int $itemId): void
    {
        $this->db->run(
            'UPDATE lists l JOIN list_items li ON li.list_id = l.id
             JOIN items i ON i.id = ? AND li.item_id = COALESCE(i.parent_id, i.id)
             SET l.rev = l.rev + 1',
            [$itemId]
        );
    }

    /**
     * Change counters of the user's visible lists, for cheap polling.
     * @return list<array{id: int, rev: int}>
     */
    public function revs(int $userId): array
    {
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'rev' => (int) $r['rev']], $this->db->all(
            'SELECT l.id, l.rev FROM list_members m JOIN lists l ON l.id = m.list_id AND l.deleted_at IS NULL
             WHERE m.user_id = ? ORDER BY l.id',
            [$userId]
        ));
    }

    /**
     * @return array<string, mixed> list row the user may access (else 404)
     */
    public function get(int $listId, int $userId, bool $includeTrashed = false): array
    {
        $row = $this->db->one(
            'SELECT l.*, ' . self::MEMBER_COLS . '
             FROM lists l
             JOIN list_members m ON m.list_id = l.id AND m.user_id = ?
             JOIN users ou ON ou.id = l.owner_id
             WHERE l.id = ?',
            [$userId, $listId]
        );
        if ($row === null || ($row['deleted_at'] !== null && !$includeTrashed)) {
            throw HttpError::notFound('That list does not exist.');
        }
        $row['viewer_id'] = $userId;
        return $row;
    }

    /**
     * Owner-only actions: delete or rename the list, clear completed items, change
     * the auto-delete setting or the type, share it. People a list is shared with
     * can hide or leave it instead, never destroy its history.
     * @param array<string, mixed> $list
     */
    public static function requireOwner(array $list, int $userId): void
    {
        if ((int) $list['owner_id'] !== $userId) {
            throw HttpError::forbidden('Only the owner of this list can do that.', 'owner_only');
        }
    }

    /** Settings that belong to the list itself (owner only); the rest are per person. */
    public const OWNER_SETTINGS = ['name', 'autoClearDays', 'kind', 'private'];

    /**
     * @param array<string, mixed> $list
     * @param array<string, mixed> $changes keys: name, autoClearDays, kind (the list's, owner only)
     *                                      and sortMode, showInAll, hidden (the viewer's own)
     */
    public function update(array $list, int $userId, array $changes): void
    {
        $mine = [];
        $mineParams = [];
        if (array_key_exists('sortMode', $changes)) {
            if (!in_array($changes['sortMode'], self::SORT_MODES, true)) {
                throw HttpError::badRequest('Unknown sort order.');
            }
            $mine[] = 'sort_mode = ?';
            $mineParams[] = $changes['sortMode'];
        }
        if (array_key_exists('showInAll', $changes)) {
            if (!is_bool($changes['showInAll'])) {
                throw HttpError::badRequest('showInAll must be true or false.');
            }
            $mine[] = 'show_in_all = ?';
            $mineParams[] = (int) $changes['showInAll'];
        }
        if (array_key_exists('hidden', $changes)) {
            if (!is_bool($changes['hidden'])) {
                throw HttpError::badRequest('hidden must be true or false.');
            }
            $mine[] = $changes['hidden'] ? 'hidden_at = COALESCE(hidden_at, UTC_TIMESTAMP())' : 'hidden_at = NULL';
        }
        if ($mine !== []) {
            $this->db->run('UPDATE list_members SET ' . implode(', ', $mine) . ' WHERE list_id = ? AND user_id = ?', [...$mineParams, $list['id'], $userId]);
        }

        $set = [];
        $params = [];
        if (array_key_exists('name', $changes)) {
            $set[] = 'name = ?';
            $params[] = self::name((string) $changes['name']);
        }
        if (array_key_exists('autoClearDays', $changes)) {
            $d = $changes['autoClearDays'];
            if ($d !== null && !in_array($d, self::CLEAR_DAYS, true)) {
                throw HttpError::badRequest('Choose never, 7, 30, 90 or 365 days.');
            }
            $set[] = 'auto_clear_days = ?';
            $params[] = $d;
        }
        if (array_key_exists('kind', $changes)) {
            $set[] = 'kind = ?';
            $params[] = $changes['kind'] === 'staples' ? 'staples' : 'normal';
        }
        if (array_key_exists('private', $changes)) {
            if (!is_bool($changes['private'])) {
                throw HttpError::badRequest('private must be true or false.');
            }
            if ($changes['private']) {
                if ((int) $this->db->value('SELECT COUNT(*) FROM list_members WHERE list_id = ?', [$list['id']]) > 1) {
                    throw HttpError::badRequest('This list is shared, so it can\'t be made private. Remove the other people first.', 'list_shared');
                }
                // Unused invite links would still let someone in: cancel them.
                $this->db->run('DELETE FROM list_shares WHERE list_id = ? AND used_at IS NULL', [$list['id']]);
            }
            $set[] = 'is_private = ?';
            $params[] = (int) $changes['private'];
        }
        if ($set === []) {
            return;
        }
        $set[] = 'rev = rev + 1';
        $params[] = $list['id'];
        $this->db->run('UPDATE lists SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
    }

    /**
     * Delete a list. Items that were only on this list are deleted; linked items stay on their other lists.
     * @param array<string, mixed> $list
     */
    public function delete(array $list): void
    {
        // Into the trash: hidden now, restorable for TRASH_DAYS, then purged.
        $this->db->run('UPDATE lists SET deleted_at = UTC_TIMESTAMP(), rev = rev + 1 WHERE id = ? AND deleted_at IS NULL', [$list['id']]);
    }

    /** @param array<string, mixed> $list */
    public function restoreList(array $list): void
    {
        $this->db->run('UPDATE lists SET deleted_at = NULL, rev = rev + 1 WHERE id = ?', [$list['id']]);
    }

    /**
     * The user's lists that are in the trash.
     * @return list<array<string, mixed>>
     */
    public function trashedLists(int $userId): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'], 'name' => $r['name'], 'deletedAt' => $r['deleted_at'],
            'purgeAt' => gmdate('Y-m-d H:i:s', (int) strtotime($r['deleted_at'] . ' UTC') + self::TRASH_DAYS * 86400),
        ], $this->db->all('SELECT id, name, deleted_at FROM lists WHERE owner_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC', [$userId]));
    }

    /**
     * @param list<int> $ids the user's list IDs in the desired order
     */
    public function reorderLists(int $userId, array $ids): void
    {
        $this->db->transaction(function () use ($userId, $ids) {
            foreach (array_values($ids) as $pos => $id) {
                $this->db->run('UPDATE list_members SET position = ? WHERE list_id = ? AND user_id = ?', [$pos + 1, (int) $id, $userId]);
            }
        });
    }

    // ------------------------------------------------------------------ items

    /**
     * All top-level items of a list (open and completed), each with its steps
     * and the other lists it is linked to.
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    public function items(array $list, int $userId): array
    {
        $rows = $this->db->all(
            'SELECT i.*, li.position AS list_position, li.added_at, li.added_by, ab.display_name AS added_by_name, cb.display_name AS completed_by_name
             FROM list_items li JOIN items i ON i.id = li.item_id
             LEFT JOIN users ab ON ab.id = li.added_by
             LEFT JOIN users cb ON cb.id = i.completed_by
             WHERE li.list_id = ? AND li.deleted_at IS NULL
             ORDER BY li.added_at DESC, i.id DESC',
            [$list['id']]
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));

        $steps = [];
        foreach ($this->db->all("SELECT * FROM items WHERE parent_id IN ($in) ORDER BY position, id", $ids) as $s) {
            $steps[(int) $s['parent_id']][] = self::stepView($s);
        }
        $links = [];
        foreach ($this->db->all(
            "SELECT li.item_id, l.id, l.name FROM list_items li JOIN lists l ON l.id = li.list_id
             JOIN list_members m ON m.list_id = l.id AND m.user_id = ?
             WHERE li.item_id IN ($in) AND li.list_id <> ?
               AND li.deleted_at IS NULL AND l.deleted_at IS NULL",
            [$userId, ...$ids, $list['id']]
        ) as $l) {
            $links[(int) $l['item_id']][] = ['id' => (int) $l['id'], 'name' => $l['name']];
        }
        $photos = $this->photos->forItems($ids);

        // 📌 marker: copies whose source item lives on one of the user's Staples lists.
        $staple = [];
        foreach ($this->db->all(
            "SELECT c.id AS copy_id, l.id, l.name FROM items c
             JOIN list_items li ON li.item_id = c.source_item_id AND li.deleted_at IS NULL
             JOIN lists l ON l.id = li.list_id AND l.kind = 'staples' AND l.deleted_at IS NULL
             JOIN list_members m ON m.list_id = l.id AND m.user_id = ?
             WHERE c.id IN ($in)",
            [$userId, ...$ids]
        ) as $s) {
            $staple[(int) $s['copy_id']] ??= ['id' => (int) $s['id'], 'name' => $s['name']];
        }
        // On a Staples list: which shopping lists already have an open copy ("on Costco").
        $onLists = [];
        if ($list['kind'] === 'staples') {
            foreach ($this->db->all(
                "SELECT c.source_item_id, l.id, l.name FROM items c
                 JOIN list_items li ON li.item_id = c.id AND li.deleted_at IS NULL
                 JOIN lists l ON l.id = li.list_id AND l.deleted_at IS NULL
                 JOIN list_members m ON m.list_id = l.id AND m.user_id = ?
                 WHERE c.source_item_id IN ($in) AND c.completed_at IS NULL",
                [$userId, ...$ids]
            ) as $o) {
                $onLists[(int) $o['source_item_id']][] = ['id' => (int) $o['id'], 'name' => $o['name']];
            }
        }
        // Everyone else who asked for a still-open item here ("added by Ana + Ben"), in order.
        $askers = [];
        foreach ($this->db->all(
            "SELECT a.item_id, u.id, u.display_name FROM list_item_askers a JOIN users u ON u.id = a.user_id
             WHERE a.list_id = ? AND a.item_id IN ($in) ORDER BY a.asked_at, u.id",
            [$list['id'], ...$ids]
        ) as $a) {
            $askers[(int) $a['item_id']][] = ['id' => (int) $a['id'], 'name' => $a['display_name']];
        }
        return array_map(fn ($r) => self::itemView($r, $steps[(int) $r['id']] ?? [], $links[(int) $r['id']] ?? [], $photos[(int) $r['id']] ?? [], [
            'staple' => $staple[(int) $r['id']] ?? null,
            'askedBy' => $r['completed_at'] === null ? ($askers[(int) $r['id']] ?? []) : [],
            'onLists' => $onLists[(int) $r['id']] ?? [],
            'addedBy' => $r['added_by_name'],
            'addedById' => $r['added_by'] !== null ? (int) $r['added_by'] : null,
            'completedBy' => $r['completed_at'] !== null ? $r['completed_by_name'] : null,
            'completedById' => $r['completed_at'] !== null && $r['completed_by'] !== null ? (int) $r['completed_by'] : null,
        ]), $rows);
    }

    /**
     * The "Everything" view: every open item from the user's shopping lists that
     * they have not hidden or left out of Everything (their own setting). A linked item appears once, with all its lists.
     * @return list<array<string, mixed>>
     */
    public function everything(int $userId): array
    {
        // Grouped in a subquery, then joined: MariaDB's ONLY_FULL_GROUP_BY does not accept i.* with GROUP BY i.id
        // (MySQL does, by primary-key dependency), and this form means the same on both.
        $rows = $this->db->all(
            "SELECT i.*, a.added_at, a.list_position, a.on_lists
             FROM items i
             JOIN (SELECT li.item_id, MAX(li.added_at) AS added_at, MIN(li.position) AS list_position,
                          JSON_ARRAYAGG(JSON_OBJECT('id', l.id, 'name', l.name, 'pos', m.position)) AS on_lists
                   FROM list_items li
                   JOIN lists l ON l.id = li.list_id AND l.deleted_at IS NULL AND l.kind = 'normal'
                   JOIN list_members m ON m.list_id = l.id AND m.user_id = ? AND m.show_in_all = 1 AND m.hidden_at IS NULL
                   WHERE li.deleted_at IS NULL
                   GROUP BY li.item_id) a ON a.item_id = i.id
             WHERE i.parent_id IS NULL AND i.completed_at IS NULL
             ORDER BY a.added_at DESC, i.id DESC",
            [$userId]
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $steps = [];
        foreach ($this->db->all("SELECT * FROM items WHERE parent_id IN ($in) ORDER BY position, id", $ids) as $s) {
            $steps[(int) $s['parent_id']][] = self::stepView($s);
        }
        $photos = $this->photos->forItems($ids);
        return array_map(function ($r) use ($steps, $photos) {
            $lists = json_decode((string) $r['on_lists'], true) ?: [];
            usort($lists, fn ($a, $b) => [$a['pos'], $a['id']] <=> [$b['pos'], $b['id']]);
            $lists = array_map(fn ($l) => ['id' => (int) $l['id'], 'name' => $l['name']], $lists);
            return self::itemView($r, $steps[(int) $r['id']] ?? [], [], $photos[(int) $r['id']] ?? [], ['lists' => $lists]);
        }, $rows);
    }

    public const SEARCH_LIMIT = 200;

    /**
     * Search every list this person is a member of (shared and hidden lists too, completed items
     * too, never trash or other people's lists). Each word must appear somewhere in the item:
     * its title, its notes, or one of its steps. Case- and accent-insensitive via the column
     * collation. One row per item per list, open items first, then newest.
     * @return array{results: list<array<string, mixed>>, more: bool}
     */
    public function search(int $userId, string $query): array
    {
        $words = self::searchWords($query);
        if ($words === []) {
            return ['results' => [], 'more' => false];
        }
        $where = [];
        $params = [$userId];
        foreach ($words as $w) {
            $like = '%' . addcslashes($w, '%_\\') . '%';
            $where[] = '(i.title LIKE ? OR i.notes LIKE ? OR EXISTS (SELECT 1 FROM items s WHERE s.parent_id = i.id AND (s.title LIKE ? OR s.notes LIKE ?)))';
            array_push($params, $like, $like, $like, $like);
        }
        $rows = $this->db->all(
            'SELECT i.id, i.title, i.notes, i.important, i.due_date, i.completed_at, li.added_at,
                    l.id AS list_id, l.name AS list_name, l.kind AS list_kind
             FROM list_members m
             JOIN lists l ON l.id = m.list_id AND l.deleted_at IS NULL
             JOIN list_items li ON li.list_id = l.id AND li.deleted_at IS NULL
             JOIN items i ON i.id = li.item_id AND i.parent_id IS NULL
             WHERE m.user_id = ? AND ' . implode(' AND ', $where) . '
             ORDER BY i.completed_at IS NULL DESC, COALESCE(i.completed_at, li.added_at) DESC, i.id DESC
             LIMIT ' . (self::SEARCH_LIMIT + 1),
            $params
        );
        $more = count($rows) > self::SEARCH_LIMIT;
        $rows = array_slice($rows, 0, self::SEARCH_LIMIT);

        // Steps that match any word, so the result can say why it was found.
        $stepHits = [];
        if ($rows !== []) {
            $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['id'], $rows)));
            $in = implode(',', array_fill(0, count($ids), '?'));
            $or = [];
            $p = $ids;
            foreach ($words as $w) {
                $like = '%' . addcslashes($w, '%_\\') . '%';
                $or[] = '(title LIKE ? OR notes LIKE ?)';
                array_push($p, $like, $like);
            }
            foreach ($this->db->all("SELECT parent_id, title FROM items WHERE parent_id IN ($in) AND (" . implode(' OR ', $or) . ') ORDER BY position, id', $p) as $st) {
                $stepHits[(int) $st['parent_id']][] = $st['title'];
            }
        }
        return ['more' => $more, 'results' => array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'title' => $r['title'],
            'notes' => $r['notes'],
            'important' => (bool) $r['important'],
            'dueDate' => $r['due_date'],
            'completedAt' => $r['completed_at'],
            'list' => ['id' => (int) $r['list_id'], 'name' => $r['list_name'], 'kind' => $r['list_kind']],
            'steps' => array_slice($stepHits[(int) $r['id']] ?? [], 0, 3),
        ], $rows)];
    }

    /** @return list<string> up to 6 distinct words of 1-50 characters */
    public static function searchWords(string $query): array
    {
        $words = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($words as $w) {
            if (preg_match('/^.{1,50}/us', $w, $m) && !in_array($m[0], $out, true)) {
                $out[] = $m[0];
            }
        }
        return array_slice($out, 0, 6);
    }

    /**
     * @param array<string, mixed> $list
     * @param array<string, mixed> $fields validated by Lists::itemFields()
     */
    public function addItem(array $list, int $userId, array $fields): int
    {
        return $this->addOrBump($list, $userId, $fields)['id'];
    }

    /**
     * Add an item, unless the list already has one with the same title (case- and
     * accent-insensitive): then that one moves to the top instead, and is brought
     * back if it was completed. No duplicate "Carrots" on one list.
     * @param array<string, mixed> $list
     * @param array<string, mixed> $fields validated by Lists::itemFields()
     * @return array{id: int, existing: bool, reopened: bool, linked: bool}
     */
    public function addOrBump(array $list, int $userId, array $fields, bool $allowLink = true): array
    {
        $match = $this->db->one(
            'SELECT i.* FROM list_items li JOIN items i ON i.id = li.item_id
             WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.title = ?
             ORDER BY i.completed_at IS NULL DESC, li.added_at DESC LIMIT 1',
            [$list['id'], $fields['title']]
        );
        if ($match !== null) {
            return $this->db->transaction(function () use ($list, $userId, $match) {
                $reopened = $match['completed_at'] !== null;
                if ($reopened) {
                    // Needed again = a new round: the old due date and "important" no longer
                    // apply. Notes/photos describe the product, so they stay.
                    $this->updateItem($match, $userId, ['completed' => false, 'dueDate' => null, 'important' => false]);
                }
                $top = (int) $this->db->value('SELECT COALESCE(MIN(position), 0) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$list['id']]);
                // Brought back from Completed = a new round: whoever asked for it again is now the
                // one who added it. Still open = it was already wanted: keep who added it first.
                $this->db->run(
                    'UPDATE list_items SET position = ?, added_at = CURRENT_TIMESTAMP(3), added_by = IF(?, ?, added_by)
                     WHERE list_id = ? AND item_id = ?',
                    [$top - self::GAP, (int) $reopened, $userId, $list['id'], $match['id']]
                );
                if ($reopened) {
                    $this->db->run('DELETE FROM list_item_askers WHERE list_id = ? AND item_id = ?', [$list['id'], $match['id']]);
                } else {
                    $this->recordAsk((int) $list['id'], (int) $match['id'], $userId); // "added by Ana + Ben"
                }
                return ['id' => (int) $match['id'], 'existing' => true, 'reopened' => $reopened, 'linked' => false];
            });
        }
        // Already waiting (open) on another of your shopping lists? Put that SAME item
        // on this list too: buy it at either store and it is done on both.
        if ($allowLink && $list['kind'] !== 'staples') {
            $other = $this->db->value(
                "SELECT i.id FROM items i
                 JOIN list_items li ON li.item_id = i.id AND li.deleted_at IS NULL
                 JOIN lists l ON l.id = li.list_id AND l.deleted_at IS NULL AND l.kind = 'normal'
                 JOIN list_members m ON m.list_id = l.id AND m.user_id = ? AND m.hidden_at IS NULL
                 WHERE i.parent_id IS NULL AND i.completed_at IS NULL AND i.title = ? AND li.list_id <> ?
                 ORDER BY li.added_at DESC LIMIT 1",
                [$userId, $fields['title'], $list['id']]
            );
            if ($other !== null) {
                $this->link((int) $list['id'], (int) $other, $userId);
                return ['id' => (int) $other, 'existing' => false, 'reopened' => false, 'linked' => true];
            }
        }
        if ((int) $this->db->value('SELECT COUNT(*) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$list['id']]) >= self::MAX_ITEMS_PER_LIST) {
            throw HttpError::badRequest('This list is full. Clear some completed items first.', 'list_full');
        }
        $id = $this->db->transaction(function () use ($list, $userId, $fields) {
            $this->db->run(
                'INSERT INTO items (title, notes, due_date, important, created_by) VALUES (?, ?, ?, ?, ?)',
                [$fields['title'], $fields['notes'] ?? null, $fields['dueDate'] ?? null, (int) ($fields['important'] ?? false), $userId]
            );
            $itemId = $this->db->lastId();
            $this->link((int) $list['id'], $itemId, $userId);
            return $itemId;
        });
        return ['id' => $id, 'existing' => false, 'reopened' => false, 'linked' => false];
    }

    /**
     * "Keep separate": turn a linked item into an independent copy on this list
     * (notes, steps, photos copied); the other lists keep the original.
     * @param array<string, mixed> $list
     */
    public function separate(array $list, int $itemId, int $userId): int
    {
        $this->assertOnList($list, $itemId);
        $others = (int) $this->db->value(
            'SELECT COUNT(*) FROM list_items WHERE item_id = ? AND list_id <> ? AND deleted_at IS NULL', [$itemId, $list['id']]
        );
        if ($others === 0) {
            return $itemId; // not linked: nothing to do
        }
        return $this->db->transaction(function () use ($list, $itemId, $userId) {
            $newId = $this->copy($list, $itemId, $list, $userId);
            $this->db->run('DELETE FROM list_items WHERE list_id = ? AND item_id = ?', [$list['id'], $itemId]);
            return $newId;
        });
    }

    /**
     * Open items with the same title on the user's OTHER lists that are not the
     * same (linked) item: candidates for "Also check off Chocolate on Costco?".
     * @param array<string, mixed> $item the item or step just completed
     * @return list<array{id: int, listId: int, listName: mixed}>
     */
    public function sameNameElsewhere(array $item, int $userId): array
    {
        $rootId = $item['parent_id'] !== null ? (int) $item['parent_id'] : (int) $item['id'];
        $rows = $this->db->all(
            "SELECT i.id, l.id AS list_id, l.name FROM items i
             JOIN list_items li ON li.item_id = i.id AND li.deleted_at IS NULL
             JOIN lists l ON l.id = li.list_id AND l.deleted_at IS NULL AND l.kind = 'normal'
             JOIN list_members m ON m.list_id = l.id AND m.user_id = ? AND m.hidden_at IS NULL
             WHERE i.parent_id IS NULL AND i.completed_at IS NULL AND i.title = ? AND i.id <> ? AND i.id <> ?
               AND NOT EXISTS (SELECT 1 FROM items s WHERE s.parent_id = i.id)
               AND li.list_id NOT IN (SELECT x.list_id FROM list_items x WHERE x.item_id = ? AND x.deleted_at IS NULL)
             ORDER BY l.position, l.id",
            [$userId, $item['title'], $item['id'], $rootId, $rootId]
        );
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'listId' => (int) $r['list_id'], 'listName' => $r['name']], $rows);
    }

    /** Put an item on a list at the top (manual order). No-op if it is already there. */
    /** Someone else asks for an item already open on this list: remember them too ("added by Ana + Ben"). */
    private function recordAsk(int $listId, int $itemId, int $userId): void
    {
        $this->db->run(
            'INSERT IGNORE INTO list_item_askers (list_id, item_id, user_id)
             SELECT list_id, item_id, ? FROM list_items
             WHERE list_id = ? AND item_id = ? AND deleted_at IS NULL AND NOT (added_by <=> ?)',
            [$userId, $listId, $itemId, $userId]
        );
    }

    private function link(int $listId, int $itemId, int $userId): void
    {
        $top = (int) $this->db->value('SELECT COALESCE(MIN(position), 0) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$listId]);
        // If the item is in this list's trash, bring it back rather than duplicating.
        $this->db->run(
            'INSERT INTO list_items (list_id, item_id, position, added_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               position = IF(deleted_at IS NULL, position, VALUES(position)),
               added_at = IF(deleted_at IS NULL, added_at, CURRENT_TIMESTAMP(3)),
               added_by = IF(deleted_at IS NULL, added_by, VALUES(added_by)),
               deleted_at = NULL, deleted_by = NULL',
            [$listId, $itemId, $top - self::GAP, $userId]
        );
    }

    /**
     * Load an item (or step) the user can reach through one of their lists.
     * @return array<string, mixed>
     */
    public function item(int $itemId, int $userId): array
    {
        $row = $this->db->one('SELECT * FROM items WHERE id = ?', [$itemId]);
        if ($row === null) {
            throw HttpError::notFound('That item does not exist.');
        }
        $rootId = $row['parent_id'] !== null ? (int) $row['parent_id'] : $itemId;
        $ok = $this->db->value(
            'SELECT 1 FROM list_items li JOIN lists l ON l.id = li.list_id
             JOIN list_members m ON m.list_id = l.id AND m.user_id = ?
             WHERE li.item_id = ? AND li.deleted_at IS NULL AND l.deleted_at IS NULL LIMIT 1',
            [$userId, $rootId]
        );
        if ($ok === null) {
            throw HttpError::notFound('That item does not exist.');
        }
        return $row;
    }

    /**
     * Update an item or step. Completing a parent also completes its open steps;
     * bringing a parent back re-opens all its steps (ready to shop again).
     * @param array<string, mixed> $item
     * @param array<string, mixed> $fields validated by Lists::itemFields()
     */
    public function updateItem(array $item, int $userId, array $fields): void
    {
        $this->db->transaction(function () use ($item, $userId, $fields) {
            $set = [];
            $params = [];
            foreach (['title' => 'title', 'notes' => 'notes', 'dueDate' => 'due_date'] as $key => $col) {
                if (array_key_exists($key, $fields)) {
                    $set[] = "$col = ?";
                    $params[] = $fields[$key];
                }
            }
            if (array_key_exists('important', $fields)) {
                $set[] = 'important = ?';
                $params[] = (int) $fields['important'];
            }
            if (array_key_exists('completed', $fields)) {
                $done = (bool) $fields['completed'];
                $set[] = $done ? 'completed_at = COALESCE(completed_at, UTC_TIMESTAMP()), completed_by = COALESCE(completed_by, ?)'
                               : 'completed_at = NULL, completed_by = NULL';
                if ($done) {
                    $params[] = $userId;
                }
                if ($item['parent_id'] === null && $done) {
                    $this->db->run('DELETE FROM list_item_askers WHERE item_id = ?', [$item['id']]);
                    $this->db->run(
                        'UPDATE items SET completed_at = UTC_TIMESTAMP(), completed_by = ?, version = version + 1 WHERE parent_id = ? AND completed_at IS NULL',
                        [$userId, $item['id']]
                    );
                } elseif ($item['parent_id'] === null && $item['completed_at'] !== null) {
                    $this->db->run(
                        'UPDATE items SET completed_at = NULL, completed_by = NULL, version = version + 1 WHERE parent_id = ? AND completed_at IS NOT NULL',
                        [$item['id']]
                    );
                }
            }
            if ($set === []) {
                return;
            }
            $set[] = 'version = version + 1';
            $params[] = $item['id'];
            $this->db->run('UPDATE items SET ' . implode(', ', $set) . ' WHERE id = ?', $params);

            if ($item['parent_id'] !== null && array_key_exists('completed', $fields)) {
                $this->syncParent((int) $item['parent_id'], $userId);
            }
        });
    }

    /**
     * A parent is finished exactly when all of its steps are: ticking the last
     * step checks off the parent, un-ticking any step brings the parent back.
     */
    private function syncParent(int $parentId, int $userId): void
    {
        $open = (int) $this->db->value('SELECT COUNT(*) FROM items WHERE parent_id = ? AND completed_at IS NULL', [$parentId]);
        if ($open === 0) {
            $this->db->run(
                'UPDATE items SET completed_at = UTC_TIMESTAMP(), completed_by = ?, version = version + 1 WHERE id = ? AND completed_at IS NULL',
                [$userId, $parentId]
            );
            $this->db->run('DELETE FROM list_item_askers WHERE item_id = ?', [$parentId]);
        } else {
            $this->db->run(
                'UPDATE items SET completed_at = NULL, completed_by = NULL, version = version + 1 WHERE id = ? AND completed_at IS NOT NULL',
                [$parentId]
            );
        }
    }

    /**
     * @param array<string, mixed> $parent
     */
    public function addStep(array $parent, int $userId, string $title): int
    {
        if ($parent['parent_id'] !== null) {
            throw HttpError::badRequest('Steps cannot have their own steps.');
        }
        if ((int) $this->db->value('SELECT COUNT(*) FROM items WHERE parent_id = ?', [$parent['id']]) >= self::MAX_STEPS) {
            throw HttpError::badRequest('That item has too many steps.');
        }
        $pos = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM items WHERE parent_id = ?', [$parent['id']]);
        $this->db->run(
            'INSERT INTO items (parent_id, title, position, created_by) VALUES (?, ?, ?, ?)',
            [$parent['id'], self::title($title), $pos, $userId]
        );
        $stepId = $this->db->lastId(); // read before any other statement resets it
        // A parent with a new open step is no longer finished.
        $this->db->run('UPDATE items SET completed_at = NULL, completed_by = NULL, version = version + 1 WHERE id = ? AND completed_at IS NOT NULL', [$parent['id']]);
        return $stepId;
    }

    /**
     * @param array<string, mixed> $step
     */
    public function deleteStep(array $step): void
    {
        if ($step['parent_id'] === null) {
            throw HttpError::badRequest('That is not a step.');
        }
        $this->db->run('DELETE FROM items WHERE id = ?', [$step['id']]);
    }

    /**
     * Take an item off one list. If it is on no other list, it is deleted.
     * @param array<string, mixed> $list
     */
    public function removeFromList(array $list, int $itemId, int $userId): void
    {
        $n = $this->db->run(
            'UPDATE list_items SET deleted_at = UTC_TIMESTAMP(), deleted_by = ? WHERE list_id = ? AND item_id = ? AND deleted_at IS NULL',
            [$userId, $list['id'], $itemId]
        )->rowCount();
        if ($n === 0) {
            throw HttpError::notFound('That item is not on this list.');
        }
    }

    /**
     * Items in this list's trash, newest first.
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    public function trash(array $list): array
    {
        $rows = $this->db->all(
            'SELECT i.id, i.title, i.completed_at, li.deleted_at, u.display_name AS deleted_by_name,
                    (SELECT COUNT(*) FROM items s WHERE s.parent_id = i.id) AS step_count
             FROM list_items li JOIN items i ON i.id = li.item_id LEFT JOIN users u ON u.id = li.deleted_by
             WHERE li.list_id = ? AND li.deleted_at IS NOT NULL
             ORDER BY li.deleted_at DESC, i.id DESC',
            [$list['id']]
        );
        return array_map(fn ($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'completedAt' => $r['completed_at'],
            'stepCount' => (int) $r['step_count'], 'deletedAt' => $r['deleted_at'], 'deletedBy' => $r['deleted_by_name'],
            'purgeAt' => gmdate('Y-m-d H:i:s', (int) strtotime($r['deleted_at'] . ' UTC') + self::TRASH_DAYS * 86400),
        ], $rows);
    }

    /** @param array<string, mixed> $list */
    public function restoreItem(array $list, int $itemId): void
    {
        $n = $this->db->run(
            'UPDATE list_items SET deleted_at = NULL, deleted_by = NULL WHERE list_id = ? AND item_id = ? AND deleted_at IS NOT NULL',
            [$list['id'], $itemId]
        )->rowCount();
        if ($n === 0) {
            throw HttpError::notFound('That item is not in the trash.');
        }
    }

    /**
     * Permanently delete trashed items of this list now (one, or all when $itemId is null).
     * @param array<string, mixed> $list
     */
    public function purgeFromTrash(array $list, ?int $itemId = null): int
    {
        return $this->db->transaction(function () use ($list, $itemId) {
            $sql = 'DELETE FROM list_items WHERE list_id = ? AND deleted_at IS NOT NULL';
            $params = [$list['id']];
            if ($itemId !== null) {
                $sql .= ' AND item_id = ?';
                $params[] = $itemId;
            }
            $n = $this->db->run($sql, $params)->rowCount();
            $this->deleteOrphans();
            return $n;
        });
    }

    /** Housekeeping: hard-delete anything that has been in the trash longer than TRASH_DAYS. */
    public function purgeExpiredTrash(): int
    {
        return $this->db->transaction(function () {
            $cutoff = gmdate('Y-m-d H:i:s', time() - self::TRASH_DAYS * 86400);
            $n = $this->db->run('DELETE FROM list_items WHERE deleted_at IS NOT NULL AND deleted_at < ?', [$cutoff])->rowCount();
            $n += $this->db->run('DELETE FROM lists WHERE deleted_at IS NOT NULL AND deleted_at < ?', [$cutoff])->rowCount();
            $this->deleteOrphans();
            return $n;
        });
    }

    /**
     * The person's own list that could be merged into a shared list they are joining: same name
     * (case/accent-insensitive) and type, owned by them, and NOT shared with anyone else, so a
     * merge can never take items away from other people.
     * @return array{id: int, name: string, openCount: int, itemCount: int}|null
     */
    public function mergeCandidate(int $userId, string $name, string $kind, int $exceptListId): ?array
    {
        $r = $this->db->one(
            "SELECT l.id, l.name,
                    (SELECT COUNT(*) FROM list_items li JOIN items i ON i.id = li.item_id
                      WHERE li.list_id = l.id AND li.deleted_at IS NULL) AS item_count,
                    (SELECT COUNT(*) FROM list_items li JOIN items i ON i.id = li.item_id
                      WHERE li.list_id = l.id AND li.deleted_at IS NULL AND i.completed_at IS NULL) AS open_count
             FROM lists l
             WHERE l.owner_id = ? AND l.deleted_at IS NULL AND l.name = ? AND l.kind = ? AND l.id <> ? AND l.is_private = 0
               AND (SELECT COUNT(*) FROM list_members m WHERE m.list_id = l.id) = 1
             ORDER BY l.id LIMIT 1",
            [$userId, $name, $kind, $exceptListId]
        );
        return $r === null ? null : ['id' => (int) $r['id'], 'name' => (string) $r['name'],
            'openCount' => (int) $r['open_count'], 'itemCount' => (int) $r['item_count']];
    }

    /**
     * Why a list cannot be merged into another one, or null when it can. The list that is merged
     * away must be the person's own, unshared and not private; the one kept must be a different
     * list of the same type that they are on (theirs, private or not, or a shared one).
     * @param array<string, mixed> $from
     * @param array<string, mixed> $into
     */
    public function mergeProblem(array $from, array $into, int $userId): ?string
    {
        $members = fn (array $l) => (int) $this->db->value('SELECT COUNT(*) FROM list_members WHERE list_id = ?', [$l['id']]);
        return match (true) {
            (int) $from['owner_id'] !== $userId => 'Only the owner of a list can merge it into another one.',
            (bool) $from['is_private'] => 'This list is private 🔒, so it can\'t be merged into another list. Turn that off in Options first.',
            $members($from) > 1 => 'This list is shared, so it can\'t be merged away (other people use it). Merge the other list into this one instead.',
            (int) $from['id'] === (int) $into['id'] => 'Pick a different list.',
            $from['kind'] !== $into['kind'] => 'A 📌 staples list and a shopping list can\'t be merged. Change one of them in Options first.',
            default => null,
        };
    }

    /**
     * Move everything from one of the person's own lists into a shared list, then put the
     * (now empty) list in the trash. Items keep their "added by" and dates. An item whose title
     * is already on the shared list is combined with it, like the To Do importer rule: open if
     * either copy is open, notes joined, missing steps and photos moved over (up to the limits).
     * Items also on another of the person's lists move as they are, so those links keep working.
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     * @return array{moved: int, combined: int}
     */
    public function mergeInto(array $from, array $to): array
    {
        return $this->db->transaction(function () use ($from, $to) {
            $fromId = (int) $from['id'];
            $toId = (int) $to['id'];
            $items = $this->db->all(
                'SELECT i.*, li.added_at AS li_added_at, li.added_by AS li_added_by,
                        (SELECT COUNT(*) FROM list_items o WHERE o.item_id = i.id AND o.deleted_at IS NULL) AS on_lists
                 FROM list_items li JOIN items i ON i.id = li.item_id
                 WHERE li.list_id = ? AND li.deleted_at IS NULL
                 ORDER BY li.position, li.added_at',
                [$fromId]
            );
            $have = (int) $this->db->value('SELECT COUNT(*) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$toId]);
            if ($have + count($items) > self::MAX_ITEMS_PER_LIST) {
                throw HttpError::badRequest('Together these lists would have too many items. Join without moving them.', 'merge_too_big');
            }
            $pos = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$toId]);
            $moved = 0;
            $combined = 0;
            foreach ($items as $it) {
                $itemId = (int) $it['id'];
                if ($this->db->value('SELECT 1 FROM list_items WHERE list_id = ? AND item_id = ? AND deleted_at IS NULL', [$toId, $itemId]) !== null) {
                    // A linked item that is already on the kept list: just take it off this one.
                    $this->db->run('DELETE FROM list_items WHERE list_id = ? AND item_id = ?', [$fromId, $itemId]);
                    $combined++;
                    continue;
                }
                $twin = (int) $it['on_lists'] > 1 ? null : $this->db->one(
                    'SELECT i.* FROM list_items li JOIN items i ON i.id = li.item_id
                     WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.title = ? AND i.id <> ?
                     ORDER BY i.completed_at IS NULL DESC, li.added_at DESC LIMIT 1',
                    [$toId, $it['title'], $itemId]
                );
                $this->db->run('DELETE FROM list_items WHERE list_id = ? AND item_id = ?', [$fromId, $itemId]);
                if ($twin === null) {
                    $pos += self::GAP;
                    $this->db->run(
                        'INSERT INTO list_items (list_id, item_id, position, added_at, added_by) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE deleted_at = NULL, deleted_by = NULL',
                        [$toId, $itemId, $pos, $it['li_added_at'], $it['li_added_by']]
                    );
                    $moved++;
                    continue;
                }
                $this->absorb($twin, $it);
                $combined++;
            }
            $this->delete($from);
            $this->deleteOrphans();
            $this->touch($fromId, $toId);
            return ['moved' => $moved, 'combined' => $combined];
        });
    }

    /**
     * Fold a duplicate item into the one kept on the list.
     * @param array<string, mixed> $keep
     * @param array<string, mixed> $dup
     */
    private function absorb(array $keep, array $dup, bool $moveExtras = true): void
    {
        $keepId = (int) $keep['id'];
        $dupId = (int) $dup['id'];
        $set = [];
        $params = [];
        if ($keep['completed_at'] !== null && $dup['completed_at'] === null) {
            // The open copy wins: reopen, and take its due date and star.
            array_push($set, 'completed_at = NULL', 'completed_by = NULL', 'due_date = ?', 'important = ?');
            array_push($params, $dup['due_date'], (int) $dup['important']);
        } elseif ($keep['completed_at'] !== null && strcmp((string) $dup['completed_at'], (string) $keep['completed_at']) > 0) {
            // Both done: remember the latest time it was done.
            array_push($set, 'completed_at = ?', 'completed_by = ?');
            array_push($params, $dup['completed_at'], $dup['completed_by']);
        }
        $a = trim((string) $keep['notes']);
        $b = trim((string) $dup['notes']);
        if ($b !== '' && $b !== $a && !str_contains($a, $b)) {
            $set[] = 'notes = ?';
            $params[] = mb_substr($a === '' ? $b : "$a\n\n$b", 0, 10000);
        }
        $set[] = 'version = version + 1';
        $params[] = $keepId;
        $this->db->run('UPDATE items SET ' . implode(', ', $set) . ' WHERE id = ?', $params);

        // Steps the kept item does not have yet (by title), up to the limit.
        $titles = array_column($this->db->all('SELECT title FROM items WHERE parent_id = ?', [$keepId]), 'title');
        $room = self::MAX_STEPS - count($titles);
        $next = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) FROM items WHERE parent_id = ?', [$keepId]);
        foreach ($this->db->all('SELECT id, title FROM items WHERE parent_id = ? ORDER BY position, id', [$dupId]) as $st) {
            $known = false;
            foreach ($titles as $t) {
                if ($this->sameTitle((string) $t, (string) $st['title'])) {
                    $known = true;
                    break;
                }
            }
            if ($known || $room <= 0) {
                continue;
            }
            if ($moveExtras) {
                $this->db->run('UPDATE items SET parent_id = ?, position = ? WHERE id = ?', [$keepId, ++$next, $st['id']]);
            } else {
                // The duplicate stays on another list: copy the step, so that list keeps its own.
                $this->db->run(
                    'INSERT INTO items (parent_id, title, completed_at, completed_by, position, created_by)
                     SELECT ?, title, completed_at, completed_by, ?, created_by FROM items WHERE id = ?',
                    [$keepId, ++$next, $st['id']]
                );
            }
            $titles[] = $st['title'];
            $room--;
        }
        if (!$moveExtras) {
            return; // photos stay with the duplicate on its other list
        }
        // Photos, up to the per-item limit (the rest go with the duplicate).
        $room = Photos::MAX_PER_ITEM - (int) $this->db->value('SELECT COUNT(*) FROM item_photos WHERE item_id = ?', [$keepId]);
        if ($room > 0) {
            $next = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) FROM item_photos WHERE item_id = ?', [$keepId]);
            foreach ($this->db->all('SELECT id FROM item_photos WHERE item_id = ? ORDER BY position, id LIMIT ' . $room, [$dupId]) as $ph) {
                $this->db->run('UPDATE item_photos SET item_id = ?, position = ? WHERE id = ?', [$keepId, ++$next, $ph['id']]);
            }
        }
    }

    // ------------------------------------------------------------------ similar items

    public const SIMILAR_MAX_PICK = 50;

    /**
     * Look-alike items on this list (suggestions), plus the pairs people said are different.
     * @param array<string, mixed> $list
     * @return array{groups: list<array{keep: int, items: list<array<string, mixed>>}>, different: list<array{key: string, a: string, b: string}>}
     */
    public function similar(array $list): array
    {
        $rows = $this->db->all(
            'SELECT i.id, i.title, i.completed_at, li.added_at, i.notes <> \'\' AS has_notes,
                    (SELECT COUNT(*) FROM items s WHERE s.parent_id = i.id) AS steps,
                    (SELECT COUNT(*) FROM item_photos p WHERE p.item_id = i.id) AS photos
             FROM list_items li JOIN items i ON i.id = li.item_id
             WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.parent_id IS NULL',
            [$list['id']]
        );
        $notSame = [];
        $different = [];
        foreach ($this->db->all('SELECT pair_key, title_a, title_b FROM list_not_similar WHERE list_id = ? ORDER BY created_at DESC, title_a', [$list['id']]) as $p) {
            $notSame[(string) $p['pair_key']] = true;
            $different[] = ['key' => bin2hex((string) $p['pair_key']), 'a' => (string) $p['title_a'], 'b' => (string) $p['title_b']];
        }
        $byId = [];
        $input = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
            $input[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'open' => $r['completed_at'] === null,
                'at' => (string) ($r['completed_at'] ?? $r['added_at'])];
        }
        $groups = array_map(fn ($g) => ['keep' => $g['keep'], 'items' => array_map(fn ($m) => [
            'id' => $m['id'], 'title' => $byId[$m['id']]['title'], 'completedAt' => $byId[$m['id']]['completed_at'],
            'hasNotes' => (bool) $byId[$m['id']]['has_notes'], 'steps' => (int) $byId[$m['id']]['steps'],
            'photos' => (int) $byId[$m['id']]['photos'], 'likely' => $m['likely'], 'why' => $m['why'],
        ], $g['items'])], Similar::groups($input, $notSame));
        return ['groups' => $groups, 'different' => $different];
    }

    /** Whoever asked for $dupId on this list now counts as asking for $keepId (only while it is open). */
    private function carryAskers(int $listId, int $dupId, int $keepId): void
    {
        if ($this->db->value('SELECT completed_at FROM items WHERE id = ?', [$keepId]) !== null) {
            return;
        }
        $this->db->run(
            'INSERT IGNORE INTO list_item_askers (list_id, item_id, user_id, asked_at)
             SELECT ?, ?, x.u, x.t FROM (
                 SELECT added_by AS u, added_at AS t FROM list_items WHERE list_id = ? AND item_id = ? AND added_by IS NOT NULL
                 UNION ALL
                 SELECT user_id, asked_at FROM list_item_askers WHERE list_id = ? AND item_id = ?
             ) x
             WHERE NOT (x.u <=> (SELECT added_by FROM list_items WHERE list_id = ? AND item_id = ?))',
            [$listId, $keepId, $listId, $dupId, $listId, $dupId, $listId, $keepId]
        );
    }

    /**
     * "Did you mean …?" for an item just added: a look-alike already on the list, or null.
     * @param array<string, mixed> $list
     * @return array{id: int, title: string, completedAt: ?string}|null
     */
    public function lookAlike(array $list, int $itemId): ?array
    {
        $rows = $this->db->all(
            'SELECT i.id, i.title, i.completed_at FROM list_items li JOIN items i ON i.id = li.item_id
             WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.parent_id IS NULL',
            [$list['id']]
        );
        $title = null;
        $others = [];
        foreach ($rows as $r) {
            if ((int) $r['id'] === $itemId) {
                $title = (string) $r['title'];
            } else {
                $others[(int) $r['id']] = $r;
            }
        }
        if ($title === null || $others === []) {
            return null;
        }
        $notSame = [];
        foreach ($this->db->all('SELECT pair_key FROM list_not_similar WHERE list_id = ?', [$list['id']]) as $p) {
            $notSame[(string) $p['pair_key']] = true;
        }
        $id = Similar::lookAlike($title, array_values(array_map(fn ($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'],
            'open' => $r['completed_at'] === null], $others)), $notSame);
        return $id === null ? null : ['id' => $id, 'title' => (string) $others[$id]['title'], 'completedAt' => $others[$id]['completed_at']];
    }

    /**
     * "Use Kibble": the item just added goes to the trash and the look-alike moves to the top (back
     * from Completed if it was done), exactly as if you had typed its name.
     * @param array<string, mixed> $list
     * @return array{id: int, existing: bool, reopened: bool, linked: bool}
     */
    public function useInstead(array $list, int $userId, int $addedId, int $insteadId): array
    {
        return $this->db->transaction(function () use ($list, $userId, $addedId, $insteadId) {
            if ($addedId === $insteadId) {
                throw HttpError::badRequest('Pick the other item.', 'bad_similar');
            }
            $rows = $this->itemsOnList($list, [$addedId, $insteadId]);
            $this->removeFromList($list, $addedId, $userId);
            return $this->addOrBump($list, $userId, ['title' => (string) $rows[$insteadId]['title']], false);
        });
    }

    /**
     * Merge look-alikes into the kept item with the combine rule (open if any copy is open; notes,
     * steps and photos together). The others go to this list's trash (restorable for 7 days). A copy
     * that is also on another list keeps its steps and photos there (steps are copied, not moved).
     * $differentIds: items of the group you left out, remembered as "not the same" as the kept one.
     * @param array<string, mixed> $list
     * @param list<int> $mergeIds
     * @param list<int> $differentIds
     */
    public function mergeSimilar(array $list, int $userId, int $keepId, array $mergeIds, array $differentIds): int
    {
        return $this->db->transaction(function () use ($list, $userId, $keepId, $mergeIds, $differentIds) {
            $ids = array_values(array_unique(array_merge([$keepId], $mergeIds, $differentIds)));
            if (in_array($keepId, $mergeIds, true) || array_intersect($mergeIds, $differentIds) !== []) {
                throw HttpError::badRequest('Pick each item once.', 'bad_similar');
            }
            $rows = $this->itemsOnList($list, $ids);
            foreach ($mergeIds as $dupId) {
                $keep = $this->db->one('SELECT * FROM items WHERE id = ?', [$keepId]) ?? [];
                $dup = $rows[$dupId];
                $linked = (int) $dup['on_lists'] > 1;
                $this->absorb($keep, $dup, !$linked);
                $this->carryAskers((int) $list['id'], $dupId, $keepId);
                if (!$linked) {
                    // 📌 copies made from a merged staple now point at the kept one.
                    $this->db->run('UPDATE items SET source_item_id = ? WHERE source_item_id = ?', [$keepId, $dupId]);
                }
                if ($keep['source_item_id'] === null && $dup['source_item_id'] !== null && (int) $dup['source_item_id'] !== $keepId) {
                    $this->db->run('UPDATE items SET source_item_id = ? WHERE id = ?', [$dup['source_item_id'], $keepId]);
                }
                $this->removeFromList($list, $dupId, $userId);
            }
            foreach ($differentIds as $id) {
                $this->rememberDifferent($list, $userId, (string) $rows[$keepId]['title'], (string) $rows[$id]['title']);
            }
            $this->touchItem($keepId);
            $this->touch((int) $list['id']);
            return count($mergeIds);
        });
    }

    /**
     * "These are different": remember every pair among these items.
     * @param array<string, mixed> $list
     * @param list<int> $ids
     */
    public function markDifferent(array $list, int $userId, array $ids): void
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) < 2 || count($ids) > 20) {
            throw HttpError::badRequest('Pick the items that are different.', 'bad_similar');
        }
        $this->db->transaction(function () use ($list, $userId, $ids) {
            $rows = $this->itemsOnList($list, $ids);
            foreach ($ids as $x => $a) {
                foreach (array_slice($ids, $x + 1) as $b) {
                    $this->rememberDifferent($list, $userId, (string) $rows[$a]['title'], (string) $rows[$b]['title']);
                }
            }
        });
    }

    /**
     * Undo a "not the same": the pair can be suggested (and merged) again.
     * @param array<string, mixed> $list
     */
    public function forgetDifferent(array $list, string $keyHex): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $keyHex)) {
            throw HttpError::badRequest('That pair was not found.', 'bad_similar');
        }
        $this->db->run('DELETE FROM list_not_similar WHERE list_id = ? AND pair_key = ?', [$list['id'], hex2bin($keyHex)]);
    }

    /** @param array<string, mixed> $list */
    private function rememberDifferent(array $list, int $userId, string $a, string $b): void
    {
        if (Similar::fold($a) === Similar::fold($b)) {
            return; // the very same title can't be "different"
        }
        [$a, $b] = Similar::fold($a) < Similar::fold($b) ? [$a, $b] : [$b, $a];
        $this->db->run(
            'INSERT IGNORE INTO list_not_similar (list_id, pair_key, title_a, title_b, created_by) VALUES (?, ?, ?, ?, ?)',
            [$list['id'], Similar::pairKey($a, $b), $a, $b, $userId]
        );
    }

    /**
     * Top-level items on this list, locked for the change; all must still be there.
     * @param array<string, mixed> $list
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function itemsOnList(array $list, array $ids): array
    {
        if ($ids === [] || count($ids) > self::SIMILAR_MAX_PICK + 1) {
            throw HttpError::badRequest('Pick fewer items at a time.', 'bad_similar');
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->all(
            "SELECT i.*, (SELECT COUNT(*) FROM list_items o WHERE o.item_id = i.id AND o.deleted_at IS NULL) AS on_lists
             FROM list_items li JOIN items i ON i.id = li.item_id
             WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.parent_id IS NULL AND i.id IN ($place) FOR UPDATE",
            array_merge([$list['id']], $ids)
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $r;
        }
        if (count($out) !== count($ids)) {
            throw new HttpError(409, 'similar_changed', 'Some of these items changed meanwhile. Have another look.');
        }
        return $out;
    }

    /** Case- and accent-insensitive title comparison, the same as the database collation. */
    private function sameTitle(string $a, string $b): bool
    {
        return (bool) $this->db->value('SELECT ? = ?', [$a, $b]);
    }

    /**
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     */
    public function move(array $from, int $itemId, array $to, int $userId): void
    {
        $this->assertOnList($from, $itemId);
        if ((int) $from['id'] === (int) $to['id']) {
            return;
        }
        $this->db->transaction(function () use ($from, $itemId, $to, $userId) {
            $this->db->run('DELETE FROM list_items WHERE list_id = ? AND item_id = ? AND deleted_at IS NULL', [$from['id'], $itemId]);
            $this->link((int) $to['id'], $itemId, $userId);
        });
    }

    /**
     * "Add to…" from a Staples list: put a copy on a shopping list unless one is
     * already there. Matches the staple's earlier copies or the same title.
     *  - already open there  -> 'already' (nothing changes)
     *  - completed there     -> 'reopened' (back to the top, old date/star cleared)
     *  - open on another list -> 'linked' (same item now on both lists)
     *  - not there           -> 'added' (copy with notes, steps and photos)
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     * @return array{status: string, id: int}
     */
    public function addFromStaple(array $from, int $itemId, array $to, int $userId): array
    {
        $this->assertOnList($from, $itemId);
        $staple = $this->db->one('SELECT * FROM items WHERE id = ?', [$itemId]);
        if ($staple === null) {
            throw HttpError::notFound();
        }
        $match = $this->db->one(
            'SELECT i.* FROM list_items li JOIN items i ON i.id = li.item_id
             WHERE li.list_id = ? AND li.deleted_at IS NULL AND (i.source_item_id = ? OR i.title = ?)
             ORDER BY i.completed_at IS NULL DESC, li.added_at DESC LIMIT 1',
            [$to['id'], $itemId, $staple['title']]
        );
        if ($match !== null && $match['completed_at'] === null) {
            $this->recordAsk((int) $to['id'], (int) $match['id'], $userId);
            $this->touch((int) $to['id']);
            return ['status' => 'already', 'id' => (int) $match['id']];
        }
        if ($match !== null) {
            $r = $this->addOrBump($to, $userId, ['title' => $match['title']]);
            return ['status' => 'reopened', 'id' => $r['id']];
        }
        // Already waiting on another shopping list? Put THAT item on this list too
        // (a linked item): buy it at either store and it is checked off on both.
        $open = $this->db->value(
            'SELECT c.id FROM items c
             JOIN list_items li ON li.item_id = c.id AND li.deleted_at IS NULL
             JOIN lists l ON l.id = li.list_id AND l.deleted_at IS NULL
             JOIN list_members m ON m.list_id = l.id AND m.user_id = ?
             WHERE c.source_item_id = ? AND c.completed_at IS NULL
             ORDER BY c.id DESC LIMIT 1',
            [$userId, $itemId]
        );
        if ($open !== null) {
            $this->link((int) $to['id'], (int) $open, $userId);
            return ['status' => 'linked', 'id' => (int) $open];
        }
        return ['status' => 'added', 'id' => $this->copy($from, $itemId, $to, $userId)];
    }

    /**
     * Independent duplicate (with its steps, re-opened) on another list.
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     */
    public function copy(array $from, int $itemId, array $to, int $userId): int
    {
        $this->assertOnList($from, $itemId);
        return $this->db->transaction(function () use ($itemId, $to, $userId) {
            $this->db->run(
                'INSERT INTO items (title, notes, due_date, important, created_by, source_item_id)
                 SELECT title, notes, due_date, important, ?, id FROM items WHERE id = ?',
                [$userId, $itemId]
            );
            $newId = $this->db->lastId();
            $this->db->run(
                'INSERT INTO items (parent_id, title, position, created_by)
                 SELECT ?, title, position, ? FROM items WHERE parent_id = ? ORDER BY position, id',
                [$newId, $userId, $itemId]
            );
            $this->photos->copyAll($itemId, $newId, $userId);
            $this->link((int) $to['id'], $newId, $userId);
            return $newId;
        });
    }

    /**
     * @param list<int> $itemIds top-level items of the list in the desired order
         * @param array<string, mixed> $list
     */
    public function reorderItems(array $list, array $itemIds): void
    {
        $this->db->transaction(function () use ($list, $itemIds) {
            foreach (array_values($itemIds) as $pos => $id) {
                $this->db->run('UPDATE list_items SET position = ? WHERE list_id = ? AND item_id = ? AND deleted_at IS NULL', [($pos + 1) * self::GAP, $list['id'], (int) $id]);
            }
        });
    }

    /**
     * @param list<int> $stepIds
         * @param array<string, mixed> $parent
     */
    public function reorderSteps(array $parent, array $stepIds): void
    {
        $this->db->transaction(function () use ($parent, $stepIds) {
            foreach (array_values($stepIds) as $pos => $id) {
                $this->db->run('UPDATE items SET position = ? WHERE id = ? AND parent_id = ?', [$pos + 1, (int) $id, $parent['id']]);
            }
        });
    }

    /**
     * Move all completed items of this list to its trash. Returns how many.
     * @param array<string, mixed> $list
     */
    public function clearCompleted(array $list, int $userId): int
    {
        return $this->db->run(
            'UPDATE list_items li JOIN items i ON i.id = li.item_id
             SET li.deleted_at = UTC_TIMESTAMP(), li.deleted_by = ?
             WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.completed_at IS NOT NULL',
            [$userId, $list['id']]
        )->rowCount();
    }

    /** Housekeeping: per-list "delete completed after N days" moves them to the trash. */
    public function autoClear(): int
    {
        $this->db->run(
            'UPDATE lists l SET l.rev = l.rev + 1
             WHERE l.deleted_at IS NULL AND l.auto_clear_days IS NOT NULL AND EXISTS (
                 SELECT 1 FROM list_items li JOIN items i ON i.id = li.item_id
                 WHERE li.list_id = l.id AND li.deleted_at IS NULL
                   AND i.completed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL l.auto_clear_days DAY))'
        );
        return $this->db->run(
            'UPDATE list_items li
             JOIN lists l ON l.id = li.list_id
             JOIN items i ON i.id = li.item_id
             SET li.deleted_at = UTC_TIMESTAMP(), li.deleted_by = NULL
             WHERE li.deleted_at IS NULL AND l.deleted_at IS NULL AND l.auto_clear_days IS NOT NULL
               AND i.completed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL l.auto_clear_days DAY)'
        )->rowCount();
    }

    /** Top-level items that are no longer on any list (their steps cascade). */
    private function deleteOrphans(): void
    {
        $orphans = array_map('intval', array_column($this->db->all(
            'SELECT i.id FROM items i LEFT JOIN list_items li ON li.item_id = i.id
             WHERE i.parent_id IS NULL AND li.item_id IS NULL'
        ), 'id'));
        if ($orphans === []) {
            return;
        }
        $files = $this->photos->pathsForItems($orphans); // rows cascade away with the items
        $in = implode(',', array_fill(0, count($orphans), '?'));
        $this->db->run("DELETE FROM items WHERE id IN ($in)", $orphans);
        $this->photos->unlinkFiles($files);
    }

    /**
     * @param array<string, mixed> $list
     */
    public function assertOnList(array $list, int $itemId): void
    {
        if ($this->db->value('SELECT 1 FROM list_items WHERE list_id = ? AND item_id = ? AND deleted_at IS NULL', [$list['id'], $itemId]) === null) {
            throw HttpError::notFound('That item is not on this list.');
        }
    }

    // ------------------------------------------------------------ validation

    /**
     * Validate item fields from a request body. Only keys present are returned.
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function itemFields(array $body, bool $requireTitle): array
    {
        $out = [];
        if ($requireTitle || array_key_exists('title', $body)) {
            $out['title'] = self::title(is_string($body['title'] ?? null) ? $body['title'] : '');
        }
        if (array_key_exists('notes', $body)) {
            $notes = $body['notes'];
            if ($notes !== null && !is_string($notes)) {
                throw HttpError::badRequest('Notes must be text.');
            }
            $notes = $notes === null ? null : trim($notes);
            if ($notes !== null && mb_strlen($notes) > 10000) {
                throw HttpError::badRequest('Notes are too long (10,000 characters max).');
            }
            $out['notes'] = $notes === '' ? null : $notes;
        }
        if (array_key_exists('dueDate', $body)) {
            $d = $body['dueDate'];
            if ($d !== null && $d !== '') {
                $dt = is_string($d) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $d) : false;
                if ($dt === false || $dt->format('Y-m-d') !== $d || (int) $dt->format('Y') < 2000 || (int) $dt->format('Y') > 2200) {
                    throw HttpError::badRequest('That date is not valid.');
                }
                $out['dueDate'] = $d;
            } else {
                $out['dueDate'] = null;
            }
        }
        foreach (['important', 'completed'] as $flag) {
            if (array_key_exists($flag, $body)) {
                if (!is_bool($body[$flag])) {
                    throw HttpError::badRequest("$flag must be true or false.");
                }
                $out[$flag] = $body[$flag];
            }
        }
        return $out;
    }

    public static function title(string $title): string
    {
        $title = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $title));
        if ($title === '') {
            throw HttpError::badRequest('Please type something.', 'empty_title');
        }
        if (mb_strlen($title) > 500) {
            throw HttpError::badRequest('That is too long (500 characters max).');
        }
        return $title;
    }

    public static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 100) {
            throw HttpError::badRequest('Please give the list a name (up to 100 characters).', 'invalid_name');
        }
        return $name;
    }

    // ----------------------------------------------------------------- views

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function listView(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'kind' => $r['kind'],
            'sortMode' => $r['my_sort_mode'] ?? $r['sort_mode'],
            'autoClearDays' => $r['auto_clear_days'] !== null ? (int) $r['auto_clear_days'] : null,
            'showInAll' => (bool) ($r['my_show_in_all'] ?? $r['show_in_all'] ?? true),
            'hidden' => ($r['my_hidden_at'] ?? null) !== null,
            'openCount' => (int) ($r['open_count'] ?? 0),
            'doneCount' => (int) ($r['done_count'] ?? 0),
            'rev' => (int) ($r['rev'] ?? 0),
            'isOwner' => isset($r['viewer_id']) ? (int) $r['owner_id'] === (int) $r['viewer_id'] : null,
            'ownerName' => $r['owner_name'] ?? null,
            'memberCount' => (int) ($r['member_count'] ?? 1),
            'private' => (bool) ($r['is_private'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @param list<array<string, mixed>> $steps
     * @param list<array{id: int, name: mixed}> $alsoOn
     * @param list<array<string, mixed>> $photos
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function itemView(array $r, array $steps, array $alsoOn, array $photos = [], array $extra = []): array
    {
        return $extra + [
            'id' => (int) $r['id'],
            'title' => $r['title'],
            'notes' => $r['notes'],
            'dueDate' => $r['due_date'],
            'important' => (bool) $r['important'],
            'completedAt' => $r['completed_at'],
            'addedAt' => $r['added_at'] ?? $r['created_at'],
            'position' => (int) ($r['list_position'] ?? 0),
            'version' => (int) $r['version'],
            'steps' => $steps,
            'alsoOn' => $alsoOn,
            'photos' => $photos,
        ];
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    public static function stepView(array $s): array
    {
        return ['id' => (int) $s['id'], 'title' => $s['title'], 'completedAt' => $s['completed_at'], 'position' => (int) $s['position']];
    }
}
