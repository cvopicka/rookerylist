<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Lists\Lists;

final class TrashTest extends IntegrationTestCase
{
    private function setUpList(): array
    {
        [$c, , $user] = $this->signUp();
        $id = $c->post('/api/lists', ['name' => 'Costco'])['json']['list']['id'];
        $item = $c->post("/api/lists/$id/items", ['title' => 'Pot roast'])['json']['item'];
        $c->post("/api/items/{$item['id']}/steps", ['title' => 'Carrots']);
        return [$c, $id, $item, $user];
    }

    public function testRemoveGoesToTrashAndRestoresWithSteps(): void
    {
        [$c, $id, $item] = $this->setUpList();
        $r = $c->call('DELETE', "/api/lists/$id/items/{$item['id']}");
        $this->assertSame(7, $r['json']['trashDays']);
        $this->assertSame([], $c->get("/api/lists/$id")['json']['items']);
        $this->assertSame(0, $c->get('/api/lists')['json']['lists'][0]['openCount']);

        $trash = $c->get("/api/lists/$id/trash")['json']['items'];
        $this->assertSame('Pot roast', $trash[0]['title']);
        $this->assertSame('Pat', $trash[0]['deletedBy']);
        $this->assertSame(1, $trash[0]['stepCount']);

        // Trashed items cannot be edited until restored.
        $this->assertSame(404, $c->call('PATCH', "/api/items/{$item['id']}", ['title' => 'x'])['status']);

        $back = $c->post("/api/lists/$id/trash/{$item['id']}/restore");
        $this->assertSame(200, $back['status']);
        $this->assertSame(['Carrots'], array_column($back['json']['item']['steps'], 'title'));
        $this->assertSame([], $c->get("/api/lists/$id/trash")['json']['items']);
    }

    public function testPurgeAfterSevenDaysOnly(): void
    {
        [$c, $id, $item] = $this->setUpList();
        $c->call('DELETE', "/api/lists/$id/items/{$item['id']}");
        self::$db->run('UPDATE list_items SET deleted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 6 DAY)');
        (new Lists(self::$db))->purgeExpiredTrash();
        $this->assertCount(1, $c->get("/api/lists/$id/trash")['json']['items'], 'day 6: still restorable');

        self::$db->run('UPDATE list_items SET deleted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY)');
        (new Lists(self::$db))->purgeExpiredTrash();
        $this->assertSame([], $c->get("/api/lists/$id/trash")['json']['items']);
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM items'), 'item and step gone for good');
    }

    public function testDeleteForeverAndEmptyTrash(): void
    {
        [$c, $id, $item] = $this->setUpList();
        $other = $c->post("/api/lists/$id/items", ['title' => 'Milk'])['json']['item'];
        $c->call('DELETE', "/api/lists/$id/items/{$item['id']}");
        $c->call('DELETE', "/api/lists/$id/items/{$other['id']}");

        $this->assertSame(204, $c->call('DELETE', "/api/lists/$id/trash/{$item['id']}")['status']);
        $this->assertSame(['Milk'], array_column($c->get("/api/lists/$id/trash")['json']['items'], 'title'));
        $this->assertSame(1, $c->call('DELETE', "/api/lists/$id/trash")['json']['removed']);
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM items'));
    }

    public function testReAddingAnItemFromTrashRevivesIt(): void
    {
        [$c, $id, $item] = $this->setUpList();
        $other = $c->post('/api/lists', ['name' => 'Safeway'])['json']['list']['id'];
        $c->call('DELETE', "/api/lists/$id/items/{$item['id']}");
        // Move it back onto the list it is trashed from (via another list): no duplicate row.
        $c->post("/api/lists/$id/trash/{$item['id']}/restore");
        $c->post("/api/lists/$id/items/{$item['id']}/move", ['toListId' => $other]);
        $c->post("/api/lists/$other/items/{$item['id']}/move", ['toListId' => $id]);
        $this->assertCount(1, $c->get("/api/lists/$id")['json']['items']);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM list_items'));
    }

    public function testDeletedListCanBeRestoredByOwner(): void
    {
        [$c, $id] = $this->setUpList();
        $c->call('DELETE', "/api/lists/$id");
        $this->assertSame([], $c->get('/api/lists')['json']['lists']);
        $trashed = $c->get('/api/trash/lists')['json']['lists'];
        $this->assertSame('Costco', $trashed[0]['name']);

        [$bob] = $this->signUp('bob@example.com');
        $this->assertSame(404, $bob->post("/api/lists/$id/restore")['status'], 'only the owner');
        $this->assertSame([], $bob->get('/api/trash/lists')['json']['lists']);

        $this->assertSame(200, $c->post("/api/lists/$id/restore")['status']);
        $this->assertSame(['Pot roast'], array_column($c->get("/api/lists/$id")['json']['items'], 'title'));
    }

    public function testTrashIsPrivate(): void
    {
        [$c, $id, $item] = $this->setUpList();
        $c->call('DELETE', "/api/lists/$id/items/{$item['id']}");
        [$bob] = $this->signUp('bob@example.com');
        $this->assertSame(404, $bob->get("/api/lists/$id/trash")['status']);
        $this->assertSame(404, $bob->post("/api/lists/$id/trash/{$item['id']}/restore")['status']);
        $this->assertSame(404, $bob->call('DELETE', "/api/lists/$id/trash")['status']);
    }
}
