<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Lists\Lists;
use Rookery\Tests\Support\Client;

final class ListsTest extends IntegrationTestCase
{
    private function newList(Client $c, string $name = 'Costco'): int
    {
        $r = $c->post('/api/lists', ['name' => $name]);
        $this->assertSame(201, $r['status'], json_encode($r['json']) ?: '');
        return $r['json']['list']['id'];
    }

    private function add(Client $c, int $listId, array $fields): array
    {
        $r = $c->post("/api/lists/$listId/items", $fields);
        $this->assertSame(201, $r['status'], json_encode($r['json']) ?: '');
        return $r['json']['item'];
    }

    /** @return list<array<string, mixed>> */
    private function items(Client $c, int $listId): array
    {
        return $c->get("/api/lists/$listId")['json']['items'];
    }

    public function testCreateListAddItemsNewestFirst(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $this->add($c, $id, ['title' => 'Milk']);
        usleep(5000);
        $item = $this->add($c, $id, ['title' => '  Torani   chocolate ', 'notes' => 'Better than DaVinci', 'dueDate' => '2026-12-01', 'important' => true]);
        $this->assertSame('Torani chocolate', $item['title']);
        $this->assertSame('2026-12-01', $item['dueDate']);
        $this->assertTrue($item['important']);

        $this->assertSame(['Torani chocolate', 'Milk'], array_column($this->items($c, $id), 'title'));
        $lists = $c->get('/api/lists')['json']['lists'];
        $this->assertSame(2, $lists[0]['openCount']);
        $this->assertSame('newest', $lists[0]['sortMode']);
        $this->assertNull($lists[0]['autoClearDays'], 'cleanup defaults to never');
    }

    public function testValidation(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $this->assertSame('empty_title', $c->post("/api/lists/$id/items", ['title' => '   '])['json']['error']);
        $this->assertSame(400, $c->post("/api/lists/$id/items", ['title' => 'x', 'dueDate' => '2026-02-30'])['status']);
        $this->assertSame(400, $c->post("/api/lists/$id/items", ['title' => 'x', 'important' => 'yes'])['status']);
        $this->assertSame(400, $c->call('PATCH', "/api/lists/$id", ['sortMode' => 'random'])['status']);
        $this->assertSame(400, $c->call('PATCH', "/api/lists/$id", ['autoClearDays' => 12])['status']);
        $this->assertSame(200, $c->call('PATCH', "/api/lists/$id", ['sortMode' => 'alpha', 'autoClearDays' => 30, 'name' => 'Cash and Carry'])['status']);
        $list = $c->get("/api/lists/$id")['json']['list'];
        $this->assertSame(['Cash and Carry', 'alpha', 30], [$list['name'], $list['sortMode'], $list['autoClearDays']]);
    }

    public function testListsArePrivateToTheirOwner(): void
    {
        [$alice] = $this->signUp('alice@example.com');
        [$bob] = $this->signUp('bob@example.com');
        $id = $this->newList($alice);
        $item = $this->add($alice, $id, ['title' => 'Secret']);
        $step = $alice->post("/api/items/{$item['id']}/steps", ['title' => 'sub'])['json']['step'];
        $bobsList = $this->newList($bob, 'Bob');

        $this->assertSame(404, $bob->get("/api/lists/$id")['status']);
        $this->assertSame(404, $bob->call('PATCH', "/api/lists/$id", ['name' => 'hacked'])['status']);
        $this->assertSame(404, $bob->call('DELETE', "/api/lists/$id")['status']);
        $this->assertSame(404, $bob->post("/api/lists/$id/items", ['title' => 'spam'])['status']);
        $this->assertSame(404, $bob->call('PATCH', "/api/items/{$item['id']}", ['completed' => true])['status']);
        $this->assertSame(404, $bob->call('PATCH', "/api/items/{$step['id']}", ['title' => 'x'])['status']);
        $this->assertSame(404, $bob->call('DELETE', "/api/items/{$step['id']}")['status']);
        $this->assertSame(404, $bob->post("/api/items/{$item['id']}/steps", ['title' => 'x'])['status']);
        // Cannot pull Alice's item into Bob's list, or push into Alice's list.
        $this->assertSame(404, $bob->post("/api/lists/$id/items/{$item['id']}/copy", ['toListId' => $bobsList])['status']);
        $this->assertSame(404, $alice->post("/api/lists/$id/items/{$item['id']}/move", ['toListId' => $bobsList])['status']);
        $this->assertNotContains($id, array_column($bob->get('/api/lists')['json']['lists'], 'id'));
        // Bob's reorder cannot touch Alice's lists.
        $bob->post('/api/lists/reorder', ['ids' => [$id, $bobsList]]);
        $this->assertSame('Secret', $this->items($alice, $id)[0]['title']);
        $this->assertSame(1, (int) self::$db->value('SELECT position FROM list_members WHERE list_id = ?', [$id]));
    }

    public function testCompleteAndBringBackWithSteps(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $roast = $this->add($c, $id, ['title' => 'Pot roast']);
        $carrots = $c->post("/api/items/{$roast['id']}/steps", ['title' => 'Carrots'])['json']['step'];
        $c->post("/api/items/{$roast['id']}/steps", ['title' => 'Onions']);
        $c->call('PATCH', "/api/items/{$carrots['id']}", ['completed' => true]);

        // Checking off the parent checks off all its open steps.
        $this->assertSame(200, $c->call('PATCH', "/api/items/{$roast['id']}", ['completed' => true])['status']);
        $item = $this->items($c, $id)[0];
        $this->assertNotNull($item['completedAt']);
        $this->assertSame([true, true], array_map(fn ($s) => $s['completedAt'] !== null, $item['steps']));
        $this->assertSame(1, $c->get('/api/lists')['json']['lists'][0]['doneCount']);

        // Bringing it back re-opens everything, ready to shop again.
        $c->call('PATCH', "/api/items/{$roast['id']}", ['completed' => false]);
        $item = $this->items($c, $id)[0];
        $this->assertNull($item['completedAt']);
        $this->assertSame([false, false], array_map(fn ($s) => $s['completedAt'] !== null, $item['steps']));
        $this->assertSame(['Carrots', 'Onions'], array_column($item['steps'], 'title'));

        // Adding a step to a finished item re-opens it.
        $c->call('PATCH', "/api/items/{$roast['id']}", ['completed' => true]);
        $c->post("/api/items/{$roast['id']}/steps", ['title' => 'Potatoes']);
        $this->assertNull($this->items($c, $id)[0]['completedAt']);

        // Steps cannot have steps.
        $this->assertSame(400, $c->post("/api/items/{$carrots['id']}/steps", ['title' => 'x'])['status']);
    }

    public function testTickingLastStepFinishesParentAndUntickingReopensIt(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $salad = $this->add($c, $id, ['title' => 'Chicken salad']);
        $s1 = $c->post("/api/items/{$salad['id']}/steps", ['title' => 'Chicken'])['json']['step'];
        $s2 = $c->post("/api/items/{$salad['id']}/steps", ['title' => 'Celery'])['json']['step'];

        $r = $c->call('PATCH', "/api/items/{$s1['id']}", ['completed' => true]);
        $this->assertNull($r['json']['parentCompletedAt']);
        $r = $c->call('PATCH', "/api/items/{$s2['id']}", ['completed' => true]);
        $this->assertNotNull($r['json']['parentCompletedAt'], 'last step finishes the recipe');
        $this->assertNotNull($this->items($c, $id)[0]['completedAt']);

        $r = $c->call('PATCH', "/api/items/{$s1['id']}", ['completed' => false]);
        $this->assertNull($r['json']['parentCompletedAt'], 'un-ticking a step brings the recipe back');
        $this->assertNull($this->items($c, $id)[0]['completedAt']);
    }

    public function testAddingADuplicateBumpsTheExistingItem(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $carrots = $this->add($c, $id, ['title' => 'Carrots']);
        $this->add($c, $id, ['title' => 'Milk']);

        // Same title (any case): no new item, the old one jumps to the top.
        $r = $c->post("/api/lists/$id/items", ['title' => '  CARROTS ']);
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['existing']);
        $this->assertFalse($r['json']['reopened']);
        $this->assertSame($carrots['id'], $r['json']['item']['id']);
        $this->assertSame(['Carrots', 'Milk'], array_column($this->items($c, $id), 'title'));
        $this->assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM items'));

        // A completed one comes back from Completed, without its old due date but with its notes.
        $c->call('PATCH', "/api/items/{$carrots['id']}", ['completed' => true, 'dueDate' => '2026-10-31', 'notes' => 'organic', 'important' => true]);
        $r = $c->post("/api/lists/$id/items", ['title' => 'carrots']);
        $this->assertTrue($r['json']['reopened']);
        $this->assertNull($r['json']['item']['completedAt']);
        $this->assertNull($r['json']['item']['dueDate']);
        $this->assertFalse($r['json']['item']['important']);
        $this->assertSame('organic', $r['json']['item']['notes']);

        // Manual order: bumped to the top too.
        $c->call('PATCH', "/api/lists/$id", ['sortMode' => 'manual']);
        $this->add($c, $id, ['title' => 'Bread']);
        $r = $c->post("/api/lists/$id/items", ['title' => 'Milk']);
        $items = $this->items($c, $id);
        usort($items, fn ($a, $b) => $a['position'] <=> $b['position']);
        $this->assertSame('Milk', $items[0]['title']);

        // Trashed items do not block adding it fresh; other lists are unaffected.
        $other = $this->newList($c, 'Other');
        $this->assertSame(201, $c->post("/api/lists/$other/items", ['title' => 'Carrots'])['status']);
    }

    public function testSameItemOnTwoShoppingListsIsLinked(): void
    {
        [$c] = $this->signUp();
        $costco = $this->newList($c, 'Costco');
        $cc = $this->newList($c, 'Cash and Carry');
        $first = $this->add($c, $costco, ['title' => 'Chocolate']);
        $r = $c->post("/api/lists/$cc/items", ['title' => 'chocolate']);
        $this->assertSame(201, $r['status']);
        $this->assertTrue($r['json']['linked']);
        $this->assertSame($first['id'], $r['json']['item']['id'], 'same item on both lists');
        $this->assertSame([['id' => $costco, 'name' => 'Costco']], $r['json']['item']['alsoOn']);

        // Bought at Cash and Carry: done at Costco too.
        $c->call('PATCH', "/api/items/{$first['id']}", ['completed' => true]);
        $this->assertNotNull($this->items($c, $costco)[0]['completedAt']);

        // "Keep separate" splits it back into an independent copy.
        $c->call('PATCH', "/api/items/{$first['id']}", ['completed' => false]);
        $sep = $c->post("/api/lists/$cc/items/{$first['id']}/separate");
        $this->assertNotSame($first['id'], $sep['json']['item']['id']);
        $this->assertSame([], $sep['json']['item']['alsoOn']);
        $this->assertSame($first['id'], $this->items($c, $costco)[0]['id']);
    }

    public function testCompletingOffersSameNameOnOtherLists(): void
    {
        [$c] = $this->signUp();
        $a = $this->newList($c, 'Costco');
        $b = $this->newList($c, 'Safeway');
        $x = $this->add($c, $a, ['title' => 'Bread']);
        // An older, separate "Bread" on Safeway (e.g. made before linking existed).
        self::$db->run('INSERT INTO items (title) VALUES (?)', ['Bread']);
        $y = self::$db->lastId();
        self::$db->run('INSERT INTO list_items (list_id, item_id) VALUES (?, ?)', [$b, $y]);

        $r = $c->call('PATCH', "/api/items/{$x['id']}", ['completed' => true]);
        $this->assertSame([['id' => $y, 'listId' => $b, 'listName' => 'Safeway']], $r['json']['sameNameElsewhere']);
        $this->assertNull($this->items($c, $b)[0]['completedAt'], 'only offered, never automatic');
    }

    public function testEverythingView(): void
    {
        [$c] = $this->signUp();
        $costco = $this->newList($c, 'Costco');
        $cc = $this->newList($c, 'Cash and Carry');
        $hidden = $this->newList($c, 'Work');
        $staples = $c->post('/api/lists', ['name' => 'Pantry', 'kind' => 'staples'])['json']['list']['id'];
        $this->add($c, $costco, ['title' => 'Milk']);
        $choc = $this->add($c, $costco, ['title' => 'Chocolate']);
        $this->add($c, $cc, ['title' => 'Chocolate']);   // linked: appears once
        $done = $this->add($c, $cc, ['title' => 'Eggs']);
        $c->call('PATCH', "/api/items/{$done['id']}", ['completed' => true]);
        $this->add($c, $hidden, ['title' => 'Report']);
        $c->call('PATCH', "/api/lists/$hidden", ['showInAll' => false]);
        $this->add($c, $staples, ['title' => 'Rice']);

        $all = $c->get('/api/everything')['json']['items'];
        $this->assertSame(['Chocolate', 'Milk'], array_column($all, 'title'));
        $this->assertSame([['id' => $costco, 'name' => 'Costco'], ['id' => $cc, 'name' => 'Cash and Carry']], $all[0]['lists']);
        $this->assertSame($choc['id'], $all[0]['id']);
        $this->assertFalse($c->get("/api/lists/$hidden")['json']['list']['showInAll']);
    }

    public function testOpenCountIncludesSteps(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $this->add($c, $id, ['title' => 'Milk']);
        $roast = $this->add($c, $id, ['title' => 'Pot roast']);
        foreach (['Carrots', 'Onions', 'Chuck'] as $t) {
            $steps[] = $c->post("/api/items/{$roast['id']}/steps", ['title' => $t])['json']['step'];
        }
        $c->call('PATCH', "/api/items/{$steps[0]['id']}", ['completed' => true]);
        $this->assertSame(3, $c->get('/api/lists')['json']['lists'][0]['openCount'], 'Milk + 2 open steps');
    }

    public function testEditAndClearFields(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $item = $this->add($c, $id, ['title' => 'Bread', 'notes' => 'sourdough', 'dueDate' => '2026-12-24']);
        $c->call('PATCH', "/api/items/{$item['id']}", ['title' => 'Rye bread', 'notes' => '', 'dueDate' => null, 'important' => true]);
        $got = $this->items($c, $id)[0];
        $this->assertSame(['Rye bread', null, null, true], [$got['title'], $got['notes'], $got['dueDate'], $got['important']]);
        $this->assertGreaterThan($item['version'], $got['version']);
    }

    public function testMoveAndCopy(): void
    {
        [$c] = $this->signUp();
        $costco = $this->newList($c, 'Costco');
        $cc = $this->newList($c, 'Cash and Carry');
        $roast = $this->add($c, $costco, ['title' => 'Pot roast', 'important' => true]);
        $c->post("/api/items/{$roast['id']}/steps", ['title' => 'Carrots']);
        $c->call('PATCH', "/api/items/{$roast['id']}", ['completed' => true]);

        $copy = $c->post("/api/lists/$costco/items/{$roast['id']}/copy", ['toListId' => $cc]);
        $this->assertSame(201, $copy['status']);
        $this->assertNotSame($roast['id'], $copy['json']['item']['id']);
        $this->assertTrue($copy['json']['item']['important']);
        $this->assertNull($copy['json']['item']['completedAt'], 'a copy starts open');
        $this->assertSame(['Carrots'], array_column($copy['json']['item']['steps'], 'title'));
        $this->assertNull($copy['json']['item']['steps'][0]['completedAt']);
        $this->assertCount(1, $this->items($c, $costco), 'original stays');

        $move = $c->post("/api/lists/$costco/items/{$roast['id']}/move", ['toListId' => $cc]);
        $this->assertSame(200, $move['status']);
        $this->assertSame([], $this->items($c, $costco));
        $this->assertCount(2, $this->items($c, $cc));
    }

    public function testLinkedItemCompletesEverywhereButRemovesPerList(): void
    {
        [$c] = $this->signUp();
        $a = $this->newList($c, 'Costco');
        $b = $this->newList($c, 'Safeway');
        $bread = $this->add($c, $a, ['title' => 'Bread']);
        // Linking UI arrives in v0.2.2; the data model already supports it.
        self::$db->run('INSERT INTO list_items (list_id, item_id) VALUES (?, ?)', [$b, $bread['id']]);

        $this->assertSame([['id' => $b, 'name' => 'Safeway']], $this->items($c, $a)[0]['alsoOn']);
        $c->call('PATCH', "/api/items/{$bread['id']}", ['completed' => true]);
        $this->assertNotNull($this->items($c, $b)[0]['completedAt'], 'completed everywhere');

        $this->assertSame(200, $c->call('DELETE', "/api/lists/$a/items/{$bread['id']}")['status']);
        $this->assertSame([], $this->items($c, $a));
        $this->assertCount(1, $this->items($c, $b), 'still on the other list');

        // Removed from both: it lingers in both trashes until purged, then the orphan is deleted.
        $c->call('DELETE', "/api/lists/$b/items/{$bread['id']}");
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM items'));
        self::$db->run('UPDATE list_items SET deleted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY)');
        (new Lists(self::$db))->purgeExpiredTrash();
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM items'), 'orphan deleted after purge');
    }

    public function testDeleteListKeepsLinkedItemsElsewhere(): void
    {
        [$c] = $this->signUp();
        $a = $this->newList($c, 'A');
        $b = $this->newList($c, 'B');
        $only = $this->add($c, $a, ['title' => 'Only on A']);
        $c->post("/api/items/{$only['id']}/steps", ['title' => 'step']);
        $shared = $this->add($c, $a, ['title' => 'On both']);
        self::$db->run('INSERT INTO list_items (list_id, item_id) VALUES (?, ?)', [$b, $shared['id']]);

        $this->assertSame(204, $c->call('DELETE', "/api/lists/$a")['status']);
        $this->assertSame(404, $c->get("/api/lists/$a")['status'], 'deleted list is hidden');
        $this->assertSame(['On both'], array_column($this->items($c, $b), 'title'));
        $this->assertSame([], $this->items($c, $b)[0]['alsoOn'], 'trashed list not shown as a link');

        self::$db->run('UPDATE lists SET deleted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY) WHERE id = ?', [$a]);
        (new Lists(self::$db))->purgeExpiredTrash();
        $this->assertSame(['On both'], array_column($this->items($c, $b), 'title'));
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM items'), 'item and its step purged');
    }

    public function testClearCompletedAndAutoClear(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $done = $this->add($c, $id, ['title' => 'done']);
        $this->add($c, $id, ['title' => 'open']);
        $c->call('PATCH', "/api/items/{$done['id']}", ['completed' => true]);
        $this->assertSame(1, $c->post("/api/lists/$id/clear-completed")['json']['removed']);
        $this->assertSame(['open'], array_column($this->items($c, $id), 'title'));
        $this->assertSame(['done'], array_column($c->get("/api/lists/$id/trash")['json']['items'], 'title'), 'cleared items go to trash');

        // Auto-clear: only lists that opted in, only items completed long enough ago.
        $keep = $this->newList($c, 'Never clear');
        $old1 = $this->add($c, $id, ['title' => 'old']);
        $old2 = $this->add($c, $keep, ['title' => 'old but kept']);
        $recent = $this->add($c, $id, ['title' => 'recent']);
        foreach ([$old1, $old2, $recent] as $it) {
            $c->call('PATCH', "/api/items/{$it['id']}", ['completed' => true]);
        }
        self::$db->run('UPDATE items SET completed_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE id IN (?, ?)', [$old1['id'], $old2['id']]);
        $c->call('PATCH', "/api/lists/$id", ['autoClearDays' => 30]);

        // If this ever fails again, say what the database held instead of making anyone guess.
        $state = json_encode([
            'now' => self::$db->value('SELECT UTC_TIMESTAMP()'),
            'list' => self::$db->one('SELECT auto_clear_days, deleted_at FROM lists WHERE id = ?', [$id]),
            'items' => self::$db->all('SELECT i.title, i.completed_at, li.list_id, li.deleted_at FROM items i
                JOIN list_items li ON li.item_id = i.id WHERE li.list_id IN (?, ?) ORDER BY i.id', [$id, $keep]),
        ]) ?: '';
        $this->assertSame(1, (new Lists(self::$db))->autoClear(), $state);
        $this->assertSame(['recent', 'open'], array_column($this->items($c, $id), 'title'));
        $this->assertSame(['old but kept'], array_column($this->items($c, $keep), 'title'));
    }

    public function testManualReorder(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $x = $this->add($c, $id, ['title' => 'x']);
        $y = $this->add($c, $id, ['title' => 'y']);
        $z = $this->add($c, $id, ['title' => 'z']);
        $this->assertSame(204, $c->post("/api/lists/$id/reorder", ['ids' => [$x['id'], $z['id'], $y['id']]])['status']);
        $items = $this->items($c, $id);
        usort($items, fn ($a, $b) => $a['position'] <=> $b['position']);
        $this->assertSame(['x', 'z', 'y'], array_column($items, 'title'));
        $this->assertSame(400, $c->post("/api/lists/$id/reorder", ['ids' => ['1; DROP TABLE items']])['status']);
    }

    public function testDeleteStep(): void
    {
        [$c] = $this->signUp();
        $id = $this->newList($c);
        $item = $this->add($c, $id, ['title' => 'Roast']);
        $step = $c->post("/api/items/{$item['id']}/steps", ['title' => 'Onions'])['json']['step'];
        $this->assertSame(400, $c->call('DELETE', "/api/items/{$item['id']}")['status'], 'top-level items are removed per list');
        $this->assertSame(204, $c->call('DELETE', "/api/items/{$step['id']}")['status']);
        $this->assertSame([], $this->items($c, $id)[0]['steps']);
    }
}
