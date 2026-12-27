<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

final class StaplesTest extends IntegrationTestCase
{
    public function testAddToShoppingListLifecycle(): void
    {
        [$c] = $this->signUp();
        $coffee = $c->post('/api/lists', ['name' => 'Coffee', 'kind' => 'staples'])['json']['list'];
        $this->assertSame('staples', $coffee['kind']);
        $costco = $c->post('/api/lists', ['name' => 'Costco'])['json']['list']['id'];
        $staple = $c->post("/api/lists/{$coffee['id']}/items", ['title' => 'Torani chocolate', 'notes' => 'Better than DaVinci'])['json']['item'];
        $c->post("/api/items/{$staple['id']}/steps", ['title' => '2 bottles']);

        // First time: a copy lands on Costco, with notes and steps, marked as a staple.
        $r = $c->post("/api/lists/{$coffee['id']}/items/{$staple['id']}/add-to", ['toListId' => $costco]);
        $this->assertSame('added', $r['json']['status']);
        $copy = $r['json']['item'];
        $this->assertNotSame($staple['id'], $copy['id']);
        $this->assertSame('Better than DaVinci', $copy['notes']);
        $this->assertSame(['2 bottles'], array_column($copy['steps'], 'title'));
        $this->assertSame(['id' => $coffee['id'], 'name' => 'Coffee'], $copy['staple']);

        // The staples list shows where it is waiting.
        $onStaples = $c->get("/api/lists/{$coffee['id']}")['json']['items'][0];
        $this->assertSame([['id' => $costco, 'name' => 'Costco']], $onStaples['onLists']);

        // Again while still open: nothing changes.
        $again = $c->post("/api/lists/{$coffee['id']}/items/{$staple['id']}/add-to", ['toListId' => $costco]);
        $this->assertSame('already', $again['json']['status']);
        $this->assertCount(1, $c->get("/api/lists/$costco")['json']['items']);

        // Bought it: completing the copy leaves the staple alone.
        $c->call('PATCH', "/api/items/{$copy['id']}", ['completed' => true, 'dueDate' => '2026-10-31']);
        $onStaples = $c->get("/api/lists/{$coffee['id']}")['json']['items'][0];
        $this->assertNull($onStaples['completedAt']);
        $this->assertSame([], $onStaples['onLists']);

        // Needed again: the same copy comes back (no duplicate), old date cleared.
        $back = $c->post("/api/lists/{$coffee['id']}/items/{$staple['id']}/add-to", ['toListId' => $costco]);
        $this->assertSame('reopened', $back['json']['status']);
        $this->assertSame($copy['id'], $back['json']['item']['id']);
        $this->assertNull($back['json']['item']['completedAt']);
        $this->assertNull($back['json']['item']['dueDate']);
        $this->assertCount(1, $c->get("/api/lists/$costco")['json']['items']);
    }

    public function testAddingToASecondStoreLinksTheSameItem(): void
    {
        [$c] = $this->signUp();
        $coffee = $c->post('/api/lists', ['name' => 'Coffee', 'kind' => 'staples'])['json']['list']['id'];
        $costco = $c->post('/api/lists', ['name' => 'Costco'])['json']['list']['id'];
        $cc = $c->post('/api/lists', ['name' => 'Cash and Carry'])['json']['list']['id'];
        $staple = $c->post("/api/lists/$coffee/items", ['title' => 'Torani chocolate'])['json']['item'];

        $first = $c->post("/api/lists/$coffee/items/{$staple['id']}/add-to", ['toListId' => $costco])['json'];
        $second = $c->post("/api/lists/$coffee/items/{$staple['id']}/add-to", ['toListId' => $cc])['json'];
        $this->assertSame('linked', $second['status']);
        $this->assertSame($first['item']['id'], $second['item']['id'], 'same item, not a second copy');
        $this->assertSame([['id' => $costco, 'name' => 'Costco']], $second['item']['alsoOn']);

        // Bought at Cash and Carry: gone from Costco's open items too.
        $c->call('PATCH', "/api/items/{$first['item']['id']}", ['completed' => true]);
        $this->assertNotNull($c->get("/api/lists/$costco")['json']['items'][0]['completedAt']);
        $onStaples = $c->get("/api/lists/$coffee")['json']['items'][0]['onLists'];
        $this->assertSame([], $onStaples);
    }

    public function testMatchesByTitleOnTheTargetList(): void
    {
        [$c] = $this->signUp();
        $staples = $c->post('/api/lists', ['name' => 'Pantry', 'kind' => 'staples'])['json']['list']['id'];
        $store = $c->post('/api/lists', ['name' => 'Safeway'])['json']['list']['id'];
        $c->post("/api/lists/$store/items", ['title' => 'Milk']);
        $milk = $c->post("/api/lists/$staples/items", ['title' => 'milk'])['json']['item'];
        $r = $c->post("/api/lists/$staples/items/{$milk['id']}/add-to", ['toListId' => $store]);
        $this->assertSame('already', $r['json']['status']);
        $this->assertCount(1, $c->get("/api/lists/$store")['json']['items']);
    }

    public function testCannotAddToSomeoneElsesListOrItself(): void
    {
        [$c] = $this->signUp();
        $staples = $c->post('/api/lists', ['name' => 'Pantry', 'kind' => 'staples'])['json']['list']['id'];
        $item = $c->post("/api/lists/$staples/items", ['title' => 'Rice'])['json']['item'];
        [$bob] = $this->signUp('bob@example.com');
        $bobs = $bob->post('/api/lists', ['name' => 'Bob'])['json']['list']['id'];
        $this->assertSame(404, $c->post("/api/lists/$staples/items/{$item['id']}/add-to", ['toListId' => $bobs])['status']);
        $this->assertSame(400, $c->post("/api/lists/$staples/items/{$item['id']}/add-to", ['toListId' => $staples])['status']);
    }

    public function testOwnerCanTurnAListIntoStaples(): void
    {
        [$c] = $this->signUp();
        $id = $c->post('/api/lists', ['name' => 'Household'])['json']['list']['id'];
        $this->assertSame('staples', $c->call('PATCH', "/api/lists/$id", ['kind' => 'staples'])['json']['list']['kind']);
    }
}
