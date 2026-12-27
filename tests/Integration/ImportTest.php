<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

/** Importing items from a file (v0.5): repeats combine, re-importing changes nothing. */
final class ImportTest extends IntegrationTestCase
{
    private function newList(Client $c, string $name): int
    {
        return $c->post('/api/lists', ['name' => $name])['json']['list']['id'];
    }

    /** @return array<string, array<string, mixed>> items by title */
    private function items(Client $c, int $listId): array
    {
        return array_column($c->get("/api/lists/$listId")['json']['items'], null, 'title');
    }

    public function testRepeatsCombineAcrossBatchesAndReimportChangesNothing(): void
    {
        [$me] = $this->signUp('me@example.com');
        $list = $this->newList($me, 'Groceries');
        $batch1 = [
            ['title' => 'Carrots', 'completedAt' => '2025-01-05T12:00:00Z', 'addedAt' => '2025-01-01T10:00:00Z', 'notes' => '2 lb bag'],
            ['title' => 'Milk', 'addedAt' => '2025-03-01T10:00:00Z', 'dueDate' => '2025-03-02', 'important' => true,
             'steps' => [['title' => 'Oat'], ['title' => 'Whole', 'completedAt' => '2025-03-01T11:00:00Z']]],
            ['title' => '   '], // no title: skipped
        ];
        $batch2 = [
            ['title' => 'carrots', 'completedAt' => '2025-06-07T12:00:00Z', 'addedAt' => '2025-06-01T10:00:00Z', 'notes' => 'organic'],
            ['title' => 'Milk', 'completedAt' => '2024-01-01T12:00:00Z', 'addedAt' => '2024-01-01T10:00:00Z', 'steps' => [['title' => 'oat'], ['title' => 'Skim']]],
        ];
        $r = $me->post("/api/lists/$list/import", ['items' => $batch1]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame(2, $r['json']['added']);
        $this->assertSame(0, $r['json']['combined']);
        // ids: which item each input became, in input order (null = skipped: no title).
        [$carrots, $milk, $none] = $r['json']['ids'];
        $this->assertNull($none);
        $r2 = $me->post("/api/lists/$list/import", ['items' => $batch2])['json'];
        $this->assertSame(['added' => 0, 'combined' => 2, 'ids' => [$carrots, $milk]], $r2);

        $items = $this->items($me, $list);
        $this->assertCount(2, $items);
        // Completed everywhere: latest completion, notes combined.
        $this->assertSame('2025-06-07 12:00:00', $items['Carrots']['completedAt']);
        $this->assertSame("2 lb bag\n\norganic", $items['Carrots']['notes']);
        // Open in one copy: stays open with its due date and star; steps combined ("oat" = "Oat").
        $milk = $items['Milk'];
        $this->assertNull($milk['completedAt']);
        $this->assertSame('2025-03-02', $milk['dueDate']);
        $this->assertTrue($milk['important']);
        $this->assertSame(['Oat', 'Whole', 'Skim'], array_column($milk['steps'], 'title'));
        $this->assertNotNull($milk['steps'][1]['completedAt']);

        // The same file again: nothing new, nothing doubled.
        $me->post("/api/lists/$list/import", ['items' => $batch1]);
        $me->post("/api/lists/$list/import", ['items' => $batch2]);
        $again = $this->items($me, $list);
        $this->assertCount(2, $again);
        $this->assertSame("2 lb bag\n\norganic", $again['Carrots']['notes']);
        $this->assertCount(3, $again['Milk']['steps']);
    }

    public function testAnOpenImportedCopyBringsBackACompletedItem(): void
    {
        [$me] = $this->signUp('me@example.com');
        $list = $this->newList($me, 'Costco');
        $id = $me->post("/api/lists/$list/items", ['title' => 'Bread'])['json']['item']['id'];
        $me->call('PATCH', "/api/items/$id", ['completed' => true]);
        $me->post("/api/lists/$list/import", ['items' => [['title' => 'bread', 'dueDate' => '2026-12-01']]]);
        $bread = $this->items($me, $list)['Bread'];
        $this->assertNull($bread['completedAt']);
        $this->assertSame('2026-12-01', $bread['dueDate']);
    }

    public function testOnlyTheOwnerCanImportAndBadInputIsRefused(): void
    {
        [$ana] = $this->signUp('ana@example.com');
        [$ben] = $this->signUp('ben@example.com');
        $list = $this->newList($ana, 'Shared');
        $token = substr($ana->post("/api/lists/$list/share")['json']['link'], -43);
        $ben->post('/api/list-shares/accept', ['token' => $token]);

        $this->assertSame(403, $ben->post("/api/lists/$list/import", ['items' => [['title' => 'X']]])['status']);
        $this->assertSame(400, $ana->post("/api/lists/$list/import", ['items' => 'nope'])['status']);
        $staples = $ana->post('/api/lists', ['name' => 'Pantry', 'kind' => 'staples'])['json']['list']['id'];
        $this->assertSame('import_staples', $ana->post("/api/lists/$staples/import", ['items' => [['title' => 'X']]])['json']['error'] ?? null);
        $this->assertSame(400, $ana->post("/api/lists/$list/import", ['items' => ['just text']])['status']);
        $tooMany = array_fill(0, 501, ['title' => 'X']);
        $this->assertSame(400, $ana->post("/api/lists/$list/import", ['items' => $tooMany])['status']);
        // Odd dates are ignored, not stored.
        $ana->post("/api/lists/$list/import", ['items' => [['title' => 'Y', 'dueDate' => '2025-02-30', 'completedAt' => 'yesterday']]]);
        $y = $this->items($ana, $list)['Y'];
        $this->assertNull($y['dueDate']);
        $this->assertNull($y['completedAt']);
    }

    public function testBackupPhotosComeBackOnceAndOnlyOntoYourOwnList(): void
    {
        $jpeg = (string) file_get_contents(dirname(__DIR__) . '/fixtures/with-gps.jpg');
        [$ana] = $this->signUp('ana@example.com');
        [$ben] = $this->signUp('ben@example.com');
        $list = $this->newList($ana, 'Costco');
        $id = $ana->post("/api/lists/$list/import", ['items' => [['title' => 'Syrup']]])['json']['ids'][0];
        $send = fn (Client $c, int $l, int $i) => $c->raw('POST', "/api/lists/$l/items/$i/import-photo", $jpeg, 'image/jpeg');

        $first = $send($ana, $list, $id);
        $this->assertSame(201, $first['status'], json_encode($first['json']) ?: '');
        $this->assertFalse($first['json']['duplicate']);
        // The same backup again: recognized, not added twice.
        $again = $send($ana, $list, $id);
        $this->assertSame(200, $again['status']);
        $this->assertTrue($again['json']['duplicate']);
        $this->assertSame($first['json']['photo']['id'], $again['json']['photo']['id']);
        $this->assertCount(1, $this->items($ana, $list)['Syrup']['photos']);

        // Not someone else's list, and not an item from another list.
        $token = substr($ana->post("/api/lists/$list/share")['json']['link'], -43);
        $ben->post('/api/list-shares/accept', ['token' => $token]);
        $this->assertSame(403, $send($ben, $list, $id)['status']);
        $other = $this->newList($ana, 'Target');
        $this->assertSame(404, $send($ana, $other, $id)['status']);
        $this->assertSame('bad_photo', $ana->raw('POST', "/api/lists/$list/items/$id/import-photo", $jpeg, 'image/png')['json']['error']);
    }
}
