<?php

declare(strict_types=1);

namespace Rookery\Lists;

/**
 * "Find similar items": look-alike titles on ONE list, as suggestions only (people decide).
 * Pure functions, no database, so the rules are easy to test and identical on MySQL and MariaDB.
 *
 * Two titles are similar when, after folding case, accents and punctuation:
 *  - same      they are equal ("Paper towels" / "paper-towels" / "Papertowels")
 *  - plural    every word matches allowing English plurals (Kibble / Kibbles, Berry / Berries, Box / Boxes)
 *  - spelling  one word differs by a letter or two (Bananna / Banana), only for words of 5+ letters: a "maybe"
 *  - inside    one title appears as whole words inside the other (Kibble / Puppy Kibble): a "maybe"
 * Different numbers never match ("Size 4 diapers" / "Size 5 diapers").
 */
final class Similar
{
    /** Ticked by default. A spelling match is only a maybe: Butter / Batter are one letter apart. */
    public const STRONG = ['same', 'plural'];
    private const STOP = ['the', 'and', 'for', 'with', 'of', 'a', 'an', 'to', 'in', 'on'];
    /** A short title found inside more than this many others is too general to suggest ("Milk"). */
    private const INSIDE_MAX = 4;
    private const MAX_GROUPS = 100;

    /**
     * @param list<array{id: int, title: string, open: bool, at: string}> $items at = completed time or added time
     * @param array<string, true> $notSame pair keys (Similar::pairKey) people said are different
     * @return list<array{keep: int, items: list<array{id: int, likely: bool, why: ?string}>}>
     */
    public static function groups(array $items, array $notSame = []): array
    {
        $rows = [];
        foreach ($items as $it) {
            $row = self::row($it['title']);
            if ($row !== null) {
                $rows[] = $it + $row;
            }
        }
        $n = count($rows);

        // Blocking: only titles sharing their first 2 letters, or a meaningful word, are compared.
        $byPrefix = [];
        $byForm = [];
        foreach ($rows as $i => $r) {
            $byPrefix[mb_substr(str_replace(' ', '', $r['fold']), 0, 2)][] = $i;
            foreach ($r['forms'] as $k => $forms) {
                if (mb_strlen($r['words'][$k]) >= 3 && !in_array($r['words'][$k], self::STOP, true)) {
                    foreach ($forms as $f) {
                        $byForm[$f][$i] = true;
                    }
                }
            }
        }
        $pairs = [];
        $consider = function (int $a, int $b) use (&$pairs, $rows, $notSame): void {
            if ($a === $b || isset($pairs["$a-$b"]) || isset($pairs["$b-$a"])) {
                return;
            }
            if (isset($notSame[self::pairKey($rows[$a]['title'], $rows[$b]['title'])])) {
                $pairs["$a-$b"] = null; // remembered as different
                return;
            }
            $pairs["$a-$b"] = self::relation($rows[$a], $rows[$b]);
        };
        foreach ($byPrefix as $ids) {
            if (count($ids) > 400) {
                continue; // a huge bucket of near-identical starts: skip rather than stall
            }
            foreach ($ids as $x => $a) {
                foreach (array_slice($ids, $x + 1) as $b) {
                    $consider($a, $b);
                }
            }
        }
        // "inside": candidates share a word with the shorter title.
        $insideCount = [];
        foreach ($rows as $a => $r) {
            $cands = [];
            foreach ($r['forms'] as $k => $forms) {
                foreach ($forms as $f) {
                    foreach (array_keys($byForm[$f] ?? []) as $b) {
                        if (count($rows[$b]['words']) > count($r['words'])) {
                            $cands[$b] = true;
                        }
                    }
                }
            }
            foreach (array_keys($cands) as $b) {
                $consider($a, $b);
                if (($pairs["$a-$b"] ?? null) === 'inside') {
                    $insideCount[$a] = ($insideCount[$a] ?? 0) + 1;
                }
            }
        }

        // Union-find over the pairs that matched.
        $parent = range(0, max(0, $n - 1));
        $find = function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $x = $parent[$x] = $parent[$parent[$x]];
            }
            return $x;
        };
        $edges = [];
        foreach ($pairs as $key => $why) {
            [$a, $b] = array_map('intval', explode('-', $key));
            if ($why === null) {
                continue;
            }
            if ($why === 'inside' && ($insideCount[$a] ?? 0) > self::INSIDE_MAX && ($insideCount[$b] ?? 0) > self::INSIDE_MAX) {
                continue;
            }
            if ($why === 'inside') {
                $short = count($rows[$a]['words']) < count($rows[$b]['words']) ? $a : $b;
                if (($insideCount[$short] ?? 0) > self::INSIDE_MAX) {
                    continue;
                }
            }
            $edges[] = [$a, $b, $why];
            $parent[$find($a)] = $find($b);
        }
        $members = [];
        foreach ($edges as [$a, $b]) {
            $members[$find($a)][$a] = true;
            $members[$find($a)][$b] = true;
        }

        $out = [];
        foreach ($members as $set) {
            $ids = array_keys($set);
            // Keep: from the biggest cluster of sure matches (Kibble + Kibbles, not Puppy Kibble), then an
            // open one, then the most recent.
            $core = [];
            foreach ($ids as $i) {
                $core[$i] = $i;
            }
            $root = function (int $x) use (&$core): int {
                while ($core[$x] !== $x) {
                    $x = $core[$x];
                }
                return $x;
            };
            foreach ($edges as [$a, $b, $w]) {
                if (isset($set[$a]) && in_array($w, self::STRONG, true)) {
                    $core[$root($a)] = $root($b);
                }
            }
            $size = [];
            $degree = [];
            foreach ($ids as $i) {
                $size[$root($i)] = ($size[$root($i)] ?? 0) + 1;
            }
            foreach ($edges as [$a, $b]) {
                if (isset($set[$a])) {
                    $degree[$a] = ($degree[$a] ?? 0) + 1;
                    $degree[$b] = ($degree[$b] ?? 0) + 1;
                }
            }
            // Then: with only maybes, the hub ("Milk" for Oat milk / Almond milk); an open one; among sure matches
            // the name with spaces ("Paper towels" over "Papertowels"), among maybes the shorter; the most recently used.
            $key = function (int $i) use ($size, $root, $degree, $rows): array {
                $alone = $size[$root($i)] === 1; // only maybes: prefer the general name ("Kibble", not "Puppy Kibble")
                $words = count($rows[$i]['words']);
                return [$size[$root($i)], $alone ? ($degree[$i] ?? 0) : 0, $rows[$i]['open'], $alone ? -$words : $words, $rows[$i]['at']];
            };
            usort($ids, fn ($x, $y) => $key($y) <=> $key($x));
            $keep = $ids[0];
            // Ticked by default: linked to the kept one through strong matches only.
            $why = [$keep => 'keep'];
            $queue = [$keep];
            while ($queue !== []) {
                $c = array_shift($queue);
                foreach ($edges as [$a, $b, $w]) {
                    if (!in_array($w, self::STRONG, true) || ($a !== $c && $b !== $c)) {
                        continue;
                    }
                    $o = $a === $c ? $b : $a;
                    if (!isset($why[$o])) {
                        $why[$o] = $w;
                        $queue[] = $o;
                    }
                }
            }
            $weak = [];
            foreach ($edges as [$a, $b, $w]) {
                foreach ([$a, $b] as $x) {
                    if (isset($set[$x]) && !isset($why[$x]) && ($weak[$x] ?? '') !== 'spelling') {
                        $weak[$x] = $w; // spelling beats inside as the reason shown
                    }
                }
            }
            // Shown: the kept one, then likely matches, then maybes.
            $rest = array_slice($ids, 1);
            usort($rest, fn ($x, $y) => (int) !isset($why[$x]) <=> (int) !isset($why[$y]));
            $ids = array_merge([$keep], $rest);
            $list = [];
            $strong = false;
            foreach ($ids as $i) {
                $likely = isset($why[$i]);
                $strong = $strong || ($likely && $i !== $keep);
                $list[] = ['id' => $rows[$i]['id'], 'likely' => $likely, 'why' => $i === $keep ? null : ($why[$i] ?? $weak[$i] ?? 'inside')];
            }
            $out[] = ['keep' => $rows[$keep]['id'], 'items' => $list, 'strong' => $strong];
        }
        // Surest first, then bigger groups.
        usort($out, fn ($x, $y) => [$y['strong'], count($y['items'])] <=> [$x['strong'], count($x['items'])]);
        return array_map(fn ($g) => ['keep' => $g['keep'], 'items' => $g['items']], array_slice($out, 0, self::MAX_GROUPS));
    }

    /**
     * Just added $title: the item on the list it most likely duplicates ("Did you mean Kibble?"), or null.
     * Sure matches and typos only; "one name inside another" is normal when adding (Oat milk next to Milk).
     * @param list<array{id: int, title: string, open: bool}> $items the rest of the list
     * @param array<string, true> $notSame
     */
    public static function lookAlike(string $title, array $items, array $notSame = []): ?int
    {
        $new = self::row($title);
        if ($new === null) {
            return null;
        }
        $start = mb_substr(str_replace(' ', '', $new['fold']), 0, 2);
        $best = null;
        foreach ($items as $it) {
            $row = self::row($it['title']);
            if ($row === null || mb_substr(str_replace(' ', '', $row['fold']), 0, 2) !== $start || $row['fold'] === $new['fold']
                || isset($notSame[self::pairKey($title, $it['title'])])) {
                continue;
            }
            $why = self::relation($new, $row);
            $rank = ['same' => 3, 'plural' => 2, 'spelling' => 1][$why ?? ''] ?? 0;
            if ($rank > 0 && ($best === null || [$rank, $it['open']] > [$best[0], $best[1]])) {
                $best = [$rank, $it['open'], $it['id']];
            }
        }
        return $best[2] ?? null;
    }

    /** @return array{fold: string, words: list<string>, forms: list<list<string>>, digits: string}|null */
    private static function row(string $title): ?array
    {
        $fold = self::fold($title);
        if ($fold === '') {
            return null; // only emoji or punctuation: nothing to compare
        }
        $words = explode(' ', $fold);
        return ['fold' => $fold, 'words' => $words, 'forms' => array_map(self::forms(...), $words),
            'digits' => (string) preg_replace('/\D+/', ' ', $fold)];
    }

    /**
     * @param array{fold: string, words: list<string>, forms: list<list<string>>, digits: string} $a
     * @param array{fold: string, words: list<string>, forms: list<list<string>>, digits: string} $b
     */
    private static function relation(array $a, array $b): ?string
    {
        if (trim($a['digits']) !== trim($b['digits'])) {
            return null; // Size 4 / Size 5, 2 % / 1 %: different things
        }
        if ($a['fold'] === $b['fold'] || str_replace(' ', '', $a['fold']) === str_replace(' ', '', $b['fold'])) {
            return 'same';
        }
        $na = count($a['words']);
        $nb = count($b['words']);
        if ($na === $nb) {
            $off = [];
            for ($k = 0; $k < $na; $k++) {
                if (array_intersect($a['forms'][$k], $b['forms'][$k]) === []) {
                    $off[] = $k;
                }
            }
            if ($off === []) {
                return 'plural';
            }
            if (count($off) === 1 && self::typo($a['words'][$off[0]], $b['words'][$off[0]], $a['forms'][$off[0]], $b['forms'][$off[0]])) {
                return 'spelling';
            }
            return null;
        }
        [$short, $long] = $na < $nb ? [$a, $b] : [$b, $a];
        $ns = count($short['words']);
        $meaningful = false;
        foreach ($short['words'] as $w) {
            $meaningful = $meaningful || (mb_strlen($w) >= 3 && !in_array($w, self::STOP, true));
        }
        if (!$meaningful) {
            return null;
        }
        for ($start = 0; $start + $ns <= count($long['words']); $start++) {
            $all = true;
            for ($k = 0; $k < $ns && $all; $k++) {
                $all = array_intersect($short['forms'][$k], $long['forms'][$start + $k]) !== [];
            }
            if ($all) {
                return 'inside';
            }
        }
        return null;
    }

    /**
     * One word misspelled: 1 letter off for words of 5+ letters, 2 for 9+.
     * @param list<string> $fa
     * @param list<string> $fb
     */
    private static function typo(string $a, string $b, array $fa, array $fb): bool
    {
        $len = min(mb_strlen($a), mb_strlen($b));
        if ($len < 5 || preg_match('/\d/', $a . $b)) {
            return false;
        }
        $max = $len >= 9 ? 2 : 1;
        foreach ($fa as $x) {
            foreach ($fb as $y) {
                if (abs(strlen($x) - strlen($y)) <= $max && (levenshtein($x, $y) <= $max || self::swapped($x, $y))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Two neighbouring letters swapped (Toliet / Toilet): one slip, not two. */
    private static function swapped(string $x, string $y): bool
    {
        if (strlen($x) !== strlen($y) || $x === $y) {
            return false;
        }
        $d = [];
        for ($i = 0, $n = strlen($x); $i < $n; $i++) {
            if ($x[$i] !== $y[$i]) {
                $d[] = $i;
            }
        }
        return count($d) === 2 && $d[1] === $d[0] + 1 && $x[$d[0]] === $y[$d[1]] && $x[$d[1]] === $y[$d[0]];
    }

    /**
     * Forms a word may stand for, allowing English plurals: "berries" → berries, berrie, berri, berry.
     * Two words match when their forms overlap. Words of 3 letters or fewer are left alone (gas, bus).
     * @return list<string>
     */
    public static function forms(string $w): array
    {
        $out = [$w];
        if (mb_strlen($w) <= 3) {
            return $out;
        }
        if (str_ends_with($w, 's') && !str_ends_with($w, 'ss')) {
            $out[] = substr($w, 0, -1);
            if (str_ends_with($w, 'es')) {
                $out[] = substr($w, 0, -2);
            }
            if (str_ends_with($w, 'ies') && mb_strlen($w) > 4) {
                $out[] = substr($w, 0, -3) . 'y';
            }
        }
        return $out;
    }

    /** Lower case, accents off, punctuation and emoji to spaces, spaces collapsed. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, self::ACCENTS);
        $s = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        return trim($s);
    }

    /** Order-independent key for a pair of titles (stored for "not the same"). */
    public static function pairKey(string $a, string $b): string
    {
        $x = self::fold($a);
        $y = self::fold($b);
        return hash('sha256', $x < $y ? "$x\0$y" : "$y\0$x", true);
    }

    private const ACCENTS = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'æ' => 'ae', 'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ğ' => 'g', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'į' => 'i', 'ı' => 'i',
        'ł' => 'l', 'ľ' => 'l', 'ñ' => 'n', 'ń' => 'n', 'ň' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ő' => 'o', 'œ' => 'oe',
        'ŕ' => 'r', 'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ß' => 'ss', 'ť' => 't', 'ţ' => 't',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z', 'þ' => 'th', 'ð' => 'd',
        '’' => "'", '‘' => "'",
    ];
}
