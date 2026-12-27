<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

/** "Find similar items" (v0.6.3): suggestions per list, merge with the combine rule, "not the same" remembered. */
final class SimilarItemsTest extends IntegrationTestCase
{
    private function newList(Client $c, string $name, string $kind = 'normal'): int
    {
        return $c->post('/api/lists', ['name' => $name, 'kind' => $kind])['json']['list']['id'];
    }

    private function add(Client $c, int $list, string $title, array $extra = []): int
    {
        return $c->post("/api/lists/$list/items", ['title' => $title] + $extra)['json']['item']['id'];
    }

    /** @return array<string, array<string, mixed>> */
    private function items(Client $c, int $list): array
    {
        return array_column($c->get("/api/lists/$list")['json']['items'], null, 'title');
    }

    public function testMergeCombinesIntoTheKeptItemAndTheRestGoToTrash(): void
    {
        [$me] = $this->signUp('me@example.com');
        $list = $this->newList($me, 'Pets');
        $kibble = $this->add($me, $list, 'Kibble', ['notes' => 'the blue bag']);
        $me->call('PATCH', "/api/items/$kibble", ['completed' => true]);
        $kibbles = $this->add($me, $list, 'Kibbles', ['dueDate' => '2026-12-24', 'important' => true]);
        $me->post("/api/items/$kibbles/steps", ['title' => 'Check the price']);
        $puppy = $this->add($me, $list, 'Puppy Kibble');
        $this->add($me, $list, 'Carrots');

        $r = $me->get("/api/lists/$list/similar");
        $this->assertSame(200, $r['status']);
        $this->assertCount(1, $r['json']['groups']);
        $g = $r['json']['groups'][0];
        $this->assertSame(['Kibble', 'Kibbles', 'Puppy Kibble'], self::sorted(array_column($g['items'], 'title')));
        $byTitle = array_column($g['items'], null, 'title');
        $this->assertTrue($byTitle['Kibble']['likely']);
        $this->assertFalse($byTitle['Puppy Kibble']['likely']);
        $this->assertTrue($byTitle['Kibble']['hasNotes'], json_encode($g) . json_encode($this->items($me, $list)['Kibble']['notes']));

        // Keep the completed "Kibble" name; Kibbles is open, so the kept item comes back open with its star and date.
        $m = $me->post("/api/lists/$list/similar/merge", ['keep' => $kibble, 'merge' => [$kibbles], 'different' => [$puppy]]);
        $this->assertSame(200, $m['status'], json_encode($m['json']) ?: '');
        $this->assertSame(1, $m['json']['merged']);
        $items = $this->items($me, $list);
        $this->assertSame(['Carrots', 'Kibble', 'Puppy Kibble'], self::sorted(array_keys($items)));
        $k = $items['Kibble'];
        $this->assertNull($k['completedAt']);
        $this->assertTrue($k['important']);
        $this->assertSame('2026-12-24', $k['dueDate']);
        $this->assertSame('the blue bag', $k['notes']);
        $this->assertSame(['Check the price'], array_column($k['steps'], 'title'));
        // Kibbles is in the trash, restorable.
        $trash = $me->get("/api/lists/$list/trash")['json']['items'];
        $this->assertSame(['Kibbles'], array_column($trash, 'title'));

        // Puppy Kibble was left out: remembered as different, no more suggestions, and it can be undone.
        $s = $me->get("/api/lists/$list/similar")['json'];
        $this->assertSame([], $s['groups']);
        $this->assertCount(1, $s['different']);
        $this->assertSame(['Kibble', 'Puppy Kibble'], [$s['different'][0]['a'], $s['different'][0]['b']]);
        $this->assertSame(200, $me->post("/api/lists/$list/similar/undo", ['key' => $s['different'][0]['key']])['status']);
        $s = $me->get("/api/lists/$list/similar")['json'];
        $this->assertSame([], $s['different']);
        $this->assertCount(1, $s['groups']);
    }

    public function testMarkingDifferentCountsForEveryoneOnTheListAndFollowsTheTitle(): void
    {
        [$me] = $this->signUp('me@example.com');
        $list = $this->newList($me, 'Store');
        $a = $this->add($me, $list, 'Butter');
        $b = $this->add($me, $list, 'Butters');
        $this->assertSame(200, $me->post("/api/lists/$list/similar/different", ['ids' => [$a, $b]])['status']);
        $this->assertSame([], $me->get("/api/lists/$list/similar")['json']['groups']);
        // A rename means a new pair: suggested again.
        $me->call('PATCH', "/api/items/$b", ['title' => 'Buter']);
        $this->assertCount(1, $me->get("/api/lists/$list/similar")['json']['groups']);
    }

    public function testACopyAlsoOnAnotherListKeepsItsStepsAndPhotosThere(): void
    {
        [$me] = $this->signUp('me@example.com');
        $costco = $this->newList($me, 'Costco');
        $target = $this->newList($me, 'Target');
        $linked = $this->add($me, $target, 'Paper towels');
        $me->post("/api/items/$linked/steps", ['title' => 'Big pack']);
        $me->raw('POST', "/api/items/$linked/photos", (string) file_get_contents(dirname(__DIR__) . '/fixtures/with-gps.jpg'), 'image/jpeg');
        $this->assertSame($linked, $this->add($me, $costco, 'Paper towels')); // the same item on both lists
        $keep = $this->add($me, $costco, 'Paper towel');

        $m = $me->post("/api/lists/$costco/similar/merge", ['keep' => $keep, 'merge' => [$linked], 'different' => []]);
        $this->assertSame(200, $m['status'], json_encode($m['json']) ?: '');
        $onCostco = $this->items($me, $costco);
        $this->assertSame(['Paper towel'], array_keys($onCostco));
        $this->assertSame(['Big pack'], array_column($onCostco['Paper towel']['steps'], 'title')); // copied
        $onTarget = $this->items($me, $target)['Paper towels'];
        $this->assertSame(['Big pack'], array_column($onTarget['steps'], 'title'));             // still there
        $this->assertCount(1, $onTarget['photos']);
    }

    public function testMergingAStapleKeepsItsShoppingListCopiesMarked(): void
    {
        [$me] = $this->signUp('me@example.com');
        $staples = $this->newList($me, 'Pantry', 'staples');
        $costco = $this->newList($me, 'Costco');
        $old = $this->add($me, $staples, 'Coffee beans');
        $keep = $this->add($me, $staples, 'Coffee bean');
        $me->post("/api/lists/$staples/items/$old/add-to", ['toListId' => $costco]);
        $me->post("/api/lists/$staples/similar/merge", ['keep' => $keep, 'merge' => [$old], 'different' => []]);
        $copy = $this->items($me, $costco)['Coffee beans'];
        $this->assertSame($staples, $copy['staple']['id']);
        // The 📌 copy now belongs to the kept staple: adding it again bumps the same copy.
        $again = $me->post("/api/lists/$staples/items/$keep/add-to", ['toListId' => $costco]);
        $this->assertSame(200, $again['status'], json_encode($again['json']) ?: '');
        $this->assertCount(1, $this->items($me, $costco));
    }

    public function testAddingALookAlikeOffersTheExistingItem(): void
    {
        [$me] = $this->signUp('me@example.com');
        [$stranger] = $this->signUp('stranger@example.com');
        $list = $this->newList($me, 'Pets');
        $kibble = $this->add($me, $list, 'Kibble', ['notes' => 'blue bag']);
        $me->call('PATCH', "/api/items/$kibble", ['completed' => true]);

        $r = $me->post("/api/lists/$list/items", ['title' => 'Kibbles'])['json'];
        $this->assertSame(['id' => $kibble, 'title' => 'Kibble'], array_intersect_key($r['lookAlike'], ['id' => 1, 'title' => 1]));
        $this->assertNotNull($r['lookAlike']['completedAt']);
        // Exact repeats and "inside" never ask.
        $this->assertNull($me->post("/api/lists/$list/items", ['title' => 'kibble'])['json']['lookAlike']);
        $this->assertNull($me->post("/api/lists/$list/items", ['title' => 'Puppy Kibble'])['json']['lookAlike']);

        // Use Kibble: what was typed goes to the trash, Kibble is open again at the top.
        $this->assertSame(404, $stranger->post("/api/lists/$list/items/{$r['item']['id']}/use-instead", ['instead' => $kibble])['status']);
        $u = $me->post("/api/lists/$list/items/{$r['item']['id']}/use-instead", ['instead' => $kibble]);
        $this->assertSame(200, $u['status'], json_encode($u['json']) ?: '');
        $this->assertSame($kibble, $u['json']['item']['id']);
        $items = $this->items($me, $list);
        $this->assertArrayNotHasKey('Kibbles', $items);
        $this->assertNull($items['Kibble']['completedAt']);
        $this->assertSame('blue bag', $items['Kibble']['notes']);
        $this->assertSame(['Kibbles'], array_column($me->get("/api/lists/$list/trash")['json']['items'], 'title'));

        // Keep both (= marked different): no more asking for that pair.
        $again = $me->post("/api/lists/$list/items", ['title' => 'Kibbles'])['json'];
        $this->assertSame($kibble, $again['lookAlike']['id']);
        $me->post("/api/lists/$list/similar/different", ['ids' => [$again['item']['id'], $kibble]]);
        $me->call('DELETE', "/api/lists/$list/items/{$again['item']['id']}");
        $this->assertNull($me->post("/api/lists/$list/items", ['title' => 'Kibbles'])['json']['lookAlike']);
    }

    public function testRulesAndBadInput(): void
    {
        [$me] = $this->signUp('me@example.com');
        [$stranger] = $this->signUp('stranger@example.com');
        $list = $this->newList($me, 'Pets');
        $a = $this->add($me, $list, 'Kibble');
        $b = $this->add($me, $list, 'Kibbles');
        $other = $this->newList($me, 'Other');
        $c = $this->add($me, $other, 'Bread');

        $this->assertSame(404, $stranger->get("/api/lists/$list/similar")['status']);
        $this->assertSame(404, $stranger->post("/api/lists/$list/similar/merge", ['keep' => $a, 'merge' => [$b]])['status']);
        // Items must be on this list.
        $this->assertSame('similar_changed', $me->post("/api/lists/$list/similar/merge", ['keep' => $a, 'merge' => [$c]])['json']['error']);
        $this->assertSame('bad_similar', $me->post("/api/lists/$list/similar/merge", ['keep' => $a, 'merge' => [$a]])['json']['error']);
        $this->assertSame('bad_similar', $me->post("/api/lists/$list/similar/merge", ['keep' => 'x', 'merge' => [$b]])['json']['error']);
        $this->assertSame('bad_similar', $me->post("/api/lists/$list/similar/merge", ['keep' => $a, 'merge' => ['1']])['json']['error']);
        $this->assertSame('bad_similar', $me->post("/api/lists/$list/similar/undo", ['key' => 'nope'])['json']['error']);
        $this->assertCount(2, $this->items($me, $list));
    }

    /** @param list<string> $a */
    private static function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
