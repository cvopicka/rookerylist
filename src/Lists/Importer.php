<?php

declare(strict_types=1);

namespace Rookery\Lists;

use Rookery\Db;
use Rookery\Http\HttpError;

/**
 * Imports items into one of your lists from a file you chose (v0.5, e.g. a Microsoft To Do export).
 * RookeryList never connects to another service: the browser reads the file and sends plain items
 * here in small batches. The server knows nothing about the source format.
 *
 * Repeats are combined, one item per title per list (case- and accent-insensitive), using the same
 * rule whether they arrive in one batch, in several, or on a list that already has that item:
 *   - open if any copy is open (the open copy's due date and star win)
 *   - otherwise completed, at the latest completion time
 *   - notes and steps are combined, exact repeats dropped
 * So importing the same file twice changes nothing.
 */
final class Importer
{
    public const MAX_BATCH = 500;
    private const GAP = 1024;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param array<string, mixed> $list
     * @param list<mixed> $raw
     * @return array{added: int, combined: int, ids: list<int|null>} ids: the item each input became (null = skipped), in input order
     */
    public function import(array $list, int $userId, array $raw): array
    {
        if (count($raw) > self::MAX_BATCH) {
            throw HttpError::badRequest('Too many items in one go.', 'batch_too_big');
        }
        $items = array_filter(array_map(self::clean(...), array_values($raw)));
        $listId = (int) $list['id'];
        $count = count($raw);
        return $this->db->transaction(function () use ($items, $listId, $userId, $count) {
            $added = 0;
            $combined = 0;
            $ids = array_fill(0, $count, null);
            $have = (int) $this->db->value('SELECT COUNT(*) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$listId]);
            $pos = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) FROM list_items WHERE list_id = ? AND deleted_at IS NULL', [$listId]);
            foreach ($items as $k => $it) {
                $twin = $this->db->one(
                    'SELECT i.* FROM list_items li JOIN items i ON i.id = li.item_id
                     WHERE li.list_id = ? AND li.deleted_at IS NULL AND i.title = ?
                     ORDER BY i.completed_at IS NULL DESC, li.added_at DESC LIMIT 1',
                    [$listId, $it['title']]
                );
                if ($twin !== null) {
                    $this->combine($twin, $it, $userId);
                    $ids[$k] = (int) $twin['id'];
                    $combined++;
                    continue;
                }
                if (++$have > Lists::MAX_ITEMS_PER_LIST) {
                    throw HttpError::badRequest('That list would have too many items (5,000 at most).', 'list_full');
                }
                $this->db->run(
                    'INSERT INTO items (title, notes, due_date, important, completed_at, completed_by, created_by, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$it['title'], $it['notes'], $it['dueDate'], (int) $it['important'], $it['completedAt'],
                     $it['completedAt'] === null ? null : $userId, $userId, substr($it['addedAt'], 0, 19)]
                );
                $itemId = $this->db->lastId();
                $pos += self::GAP;
                $this->db->run(
                    'INSERT INTO list_items (list_id, item_id, position, added_at, added_by) VALUES (?, ?, ?, ?, ?)',
                    [$listId, $itemId, $pos, $it['addedAt'], $userId]
                );
                $this->addSteps($itemId, [], $it['steps'], $userId);
                $ids[$k] = $itemId;
                $added++;
            }
            if ($items !== []) {
                $this->db->run('UPDATE lists SET rev = rev + 1 WHERE id = ?', [$listId]);
            }
            return ['added' => $added, 'combined' => $combined, 'ids' => $ids];
        });
    }

    /**
     * Fold an imported copy into the item already on the list.
     * @param array<string, mixed> $keep
     * @param array{title: string, notes: ?string, dueDate: ?string, important: bool, completedAt: ?string, addedAt: string, steps: list<array{title: string, completedAt: ?string}>} $it
     */
    private function combine(array $keep, array $it, int $userId): void
    {
        $set = [];
        $params = [];
        if ($it['completedAt'] === null && $keep['completed_at'] !== null) {
            // The open copy wins: bring it back, with its due date and star.
            array_push($set, 'completed_at = NULL', 'completed_by = NULL', 'due_date = ?', 'important = ?');
            array_push($params, $it['dueDate'], (int) $it['important']);
        } elseif ($it['completedAt'] !== null && $keep['completed_at'] !== null && $it['completedAt'] > (string) $keep['completed_at']) {
            $set[] = 'completed_at = ?';
            $params[] = $it['completedAt'];
        }
        $a = trim((string) $keep['notes']);
        $b = (string) $it['notes'];
        if ($b !== '' && $b !== $a && !str_contains($a, $b)) {
            $set[] = 'notes = ?';
            $params[] = mb_substr($a === '' ? $b : "$a\n\n$b", 0, 10000);
        }
        if ($set !== []) {
            $set[] = 'version = version + 1';
            $params[] = $keep['id'];
            $this->db->run('UPDATE items SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
        }
        $known = array_column($this->db->all('SELECT title FROM items WHERE parent_id = ?', [$keep['id']]), 'title');
        $this->addSteps((int) $keep['id'], $known, $it['steps'], $userId);
    }

    /**
     * Add the steps the item does not have yet (by title), up to the limit.
     * @param list<mixed> $known titles already there
     * @param list<array{title: string, completedAt: ?string}> $steps
     */
    private function addSteps(int $parentId, array $known, array $steps, int $userId): void
    {
        $next = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) FROM items WHERE parent_id = ?', [$parentId]);
        foreach ($steps as $s) {
            if (count($known) >= Lists::MAX_STEPS) {
                return;
            }
            foreach ($known as $t) {
                if ((bool) $this->db->value('SELECT ? = ?', [(string) $t, $s['title']])) {
                    continue 2;
                }
            }
            $this->db->run(
                'INSERT INTO items (parent_id, title, position, completed_at, completed_by, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                [$parentId, $s['title'], ++$next, $s['completedAt'], $s['completedAt'] === null ? null : $userId, $userId]
            );
            $known[] = $s['title'];
        }
    }

    /**
     * One imported item, checked and trimmed to what RookeryList stores. Null = skip it (no title).
     * @return array{title: string, notes: ?string, dueDate: ?string, important: bool, completedAt: ?string, addedAt: string, steps: list<array{title: string, completedAt: ?string}>}|null
     */
    private static function clean(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            throw HttpError::badRequest('That file has an item we could not read.', 'bad_item');
        }
        $title = self::text($raw['title'] ?? '', 500);
        if ($title === '') {
            return null;
        }
        $notes = is_string($raw['notes'] ?? null) ? mb_substr(trim(str_replace("\r\n", "\n", $raw['notes'])), 0, 10000) : '';
        $steps = [];
        foreach (array_slice(is_array($raw['steps'] ?? null) ? $raw['steps'] : [], 0, Lists::MAX_STEPS) as $s) {
            $t = is_array($s) ? self::text($s['title'] ?? '', 500) : '';
            if ($t !== '') {
                $steps[] = ['title' => $t, 'completedAt' => self::time($s['completedAt'] ?? null)];
            }
        }
        return [
            'title' => $title,
            'notes' => $notes === '' ? null : $notes,
            'dueDate' => self::date($raw['dueDate'] ?? null),
            'important' => ($raw['important'] ?? false) === true,
            'completedAt' => self::time($raw['completedAt'] ?? null),
            'addedAt' => self::time($raw['addedAt'] ?? null, true) ?? gmdate('Y-m-d H:i:s.000'),
            'steps' => $steps,
        ];
    }

    private static function text(mixed $s, int $max): string
    {
        return is_string($s) ? mb_substr(trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $s)), 0, $max) : '';
    }

    private static function date(mixed $d): ?string
    {
        if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d && (int) $dt->format('Y') >= 1990 && (int) $dt->format('Y') <= 2200 ? $d : null;
    }

    /** ISO 8601 time (any zone) → UTC "Y-m-d H:i:s" (with milliseconds when $ms), or null. */
    private static function time(mixed $t, bool $ms = false): ?string
    {
        if (!is_string($t) || strlen($t) > 40 || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $t)) {
            return null;
        }
        try {
            $dt = (new \DateTimeImmutable($t))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
        $y = (int) $dt->format('Y');
        if ($y < 1990 || $y > 2200) {
            return null;
        }
        return $dt->format($ms ? 'Y-m-d H:i:s.v' : 'Y-m-d H:i:s');
    }
}
