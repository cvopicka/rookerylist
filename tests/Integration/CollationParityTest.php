<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

/**
 * "Same title" must mean the same on MySQL 8 and MariaDB 11.4.5+ (decided 2026-12-27): combining duplicates,
 * linking, search and A-to-Z sorting all rest on the utf8mb4_0900_ai_ci collation. The expected answers below
 * are MySQL 8.4's; CI runs this on both databases, so any difference fails the build.
 */
final class CollationParityTest extends IntegrationTestCase
{
    /** [a, b, equal?] */
    private const PAIRS = [
        ['Carrots', 'carrots', true], ['Café', 'cafe', true], ['CAFÉ', 'café', true], ['Straße', 'strasse', true],
        ['Straße', 'STRASSE', true], ['ﬁsh', 'fish', true], ['Æble', 'aeble', true], ['Ångström', 'angstrom', true],
        ['naïve', 'naive', true], ['Jalapeño', 'jalapeno', true], ['Crème brûlée', 'creme brulee', true],
        ['İstanbul', 'istanbul', true], ['ı', 'i', false], ['Ølen', 'olen', true], ['Łódź', 'lodz', true],
        ['Dvořák', 'dvorak', true], ['ǅ', 'dž', true], ['Milk ', 'Milk', false], ['Milk', 'Milk  ', false],
        [' Milk', 'Milk', false], ['Kibble', 'Kibbles', false], ['½ lb', '1/2 lb', false], ['①', '1', true],
        ['ｍｉｌｋ', 'milk', true], ['🍎 Apples', '🍏 Apples', false], ['🍎', '🍎', true], ['👍🏽', '👍', false],
        ['🫐 Blueberries', '🫐 blueberries', true], ['🫛', '🫑', false], ["❤\u{FE0F}", '❤', true], ['ア', 'あ', true],
        ['ｶ', 'カ', true], ['Ⅳ', 'IV', true], ['x²', 'x2', true], ['co-op', 'coop', false], ["e\u{301}", 'é', true],
        ["A\u{30A}", 'Å', true], ["\u{2126}", 'Ω', true], ['ß', 'ss', true], ['ẞ', 'ss', true], ['œuf', 'oeuf', true],
        ['Þorn', 'thorn', false], ['Ð', 'd', true], ['đ', 'd', true], ['ŉ', "'n", false], ['Σίσυφος', 'ΣΊΣΥΦΟΣ', true],
        ['Москва', 'МОСКВА', true], ['ё', 'е', true], ['й', 'и', false], ['ç', 'c', true], ['ñ', 'n', true],
        ['ü', 'ue', false], ['ö', 'o', true], ['č', 'c', true],
    ];

    /** [text, LIKE pattern, matches?] (search) */
    private const LIKES = [
        ['Crème brûlée', '%creme%', true], ['Straße', '%STRASSE%', false], ['Jalapeño peppers', '%jalapeno%', true],
        ['🫐 Blueberries', '%blue%', true], ['Ångström', 'ang%', true], ['co-op', '%coop%', false],
        ['Kibbles', '%kibble%', true], ['ｍｉｌｋ', '%milk%', true], ['Æble', '%ae%', false], ['ﬁsh', '%fi%', false],
        ['100% juice', '%\\%%', true], ['a_b', '%\\_%', true], ['Milk', 'milk ', false],
    ];

    private const SORTED = ['_x', '🍎 Apples', '1 dozen', '10 lb', '2 cans', 'Ångström', 'Äpfel', 'apple', 'banana',
        'Bananas', 'éclair', 'Eggs', 'oil', 'Øl', 'ß', 'st', 'Zebra', 'zucchini'];

    private const C = 'CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci';

    public function testSameTitleMeansTheSame(): void
    {
        foreach (self::PAIRS as [$a, $b, $equal]) {
            $got = (int) self::$db->one('SELECT (' . self::C . ') = (' . self::C . ') AS e', [$a, $b])['e'];
            $this->assertSame($equal ? 1 : 0, $got, json_encode([$a, $b], JSON_UNESCAPED_UNICODE) ?: '');
        }
    }

    public function testSearchMatchesTheSame(): void
    {
        foreach (self::LIKES as [$text, $pattern, $match]) {
            $got = (int) self::$db->one('SELECT (' . self::C . ') LIKE ? AS m', [$text, $pattern])['m'];
            $this->assertSame($match ? 1 : 0, $got, json_encode([$text, $pattern], JSON_UNESCAPED_UNICODE) ?: '');
        }
    }

    public function testAToZSortsTheSame(): void
    {
        $shuffled = self::SORTED;
        shuffle($shuffled);
        $union = implode(' UNION ALL ', array_fill(0, count($shuffled), 'SELECT ' . self::C . ' AS t'));
        $rows = self::$db->all("SELECT t FROM ($union) x ORDER BY t, BINARY t", $shuffled);
        $this->assertSame(self::SORTED, array_column($rows, 't'));
    }

    public function testTheAppCombinesTheSameWay(): void
    {
        [$c] = $this->signUp('ana@example.com');
        $list = $c->post('/api/lists', ['name' => 'Groceries'])['json']['list']['id'];
        $first = $c->post("/api/lists/$list/items", ['title' => 'Crème Brûlée'])['json'];
        $again = $c->post("/api/lists/$list/items", ['title' => 'creme brulee'])['json'];
        $this->assertFalse($first['existing']);
        $this->assertTrue($again['existing']);
        $this->assertSame($first['item']['id'], $again['item']['id']);
        $this->assertFalse($c->post("/api/lists/$list/items", ['title' => 'Crème Brûlées'])['json']['existing']);
    }
}
