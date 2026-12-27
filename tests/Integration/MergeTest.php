<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

/** Joining a shared list when you already have one with the same name. */
final class MergeTest extends IntegrationTestCase
{
    private function newList(Client $c, string $name): int
    {
        return $c->post('/api/lists', ['name' => $name])['json']['list']['id'];
    }

    private function add(Client $c, int $listId, string $title, array $patch = []): int
    {
        $id = $c->post("/api/lists/$listId/items", ['title' => $title])['json']['item']['id'];
        if ($patch !== []) {
            $c->call('PATCH', "/api/items/$id", $patch);
        }
        return $id;
    }

    private function token(Client $owner, int $listId): string
    {
        return substr($owner->post("/api/lists/$listId/share")['json']['link'], -43);
    }

    /** @return array<string, array<string, mixed>> items by title */
    private function items(Client $c, int $listId): array
    {
        $items = $c->get("/api/lists/$listId")['json']['items'];
        return array_column($items, null, 'title');
    }

    public function testJoinAndMoveMyItemsIn(): void
    {
        [$ben] = $this->signUp('ben@example.com');
        [$me, , $meUser] = $this->signUp('me@example.com');
        $shared = $this->newList($ben, 'Costco');
        $this->add($ben, $shared, 'Milk', ['completed' => true]);
        $this->add($ben, $shared, 'Bread', ['notes' => 'rye']);

        $mine = $this->newList($me, 'costco'); // same name, different capitals
        $this->add($me, $mine, 'milk');
        $this->add($me, $mine, 'Eggs', ['completed' => true]);
        $bread = $this->add($me, $mine, 'Bread', ['notes' => 'whole wheat']);
        $me->post("/api/items/$bread/steps", ['title' => 'Sliced']);

        $token = $this->token($ben, $shared);
        $check = $me->post('/api/list-shares/check', ['token' => $token])['json'];
        $this->assertSame(['id' => $mine, 'name' => 'costco', 'openCount' => 2, 'itemCount' => 3], $check['mergeCandidate']);

        $r = $me->post('/api/list-shares/accept', ['token' => $token, 'mergeFrom' => $mine]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame(['moved' => 1, 'combined' => 2], $r['json']['merged']);

        $items = $this->items($ben, $shared);
        $this->assertSame(['Bread', 'Eggs', 'Milk'], array_values(array_intersect(['Bread', 'Eggs', 'Milk'], array_keys($items))));
        $this->assertCount(3, $items, 'no duplicate Milk or Bread');
        $this->assertNull($items['Milk']['completedAt'], 'my open milk reopened their completed one');
        $this->assertNotNull($items['Eggs']['completedAt'], 'completed items stay completed');
        $this->assertSame("rye\n\nwhole wheat", $items['Bread']['notes']);
        $this->assertSame(['Sliced'], array_column($items['Bread']['steps'], 'title'));
        $this->assertSame((int) $meUser['id'], $items['Eggs']['addedById'], 'moved items keep who added them');

        // The list stays Ben's; mine is in my trash; Ben is told.
        $this->assertTrue($ben->get("/api/lists/$shared")['json']['list']['isOwner']);
        $this->assertFalse($me->get("/api/lists/$shared")['json']['list']['isOwner']);
        $this->assertSame([$mine], array_column($me->get('/api/trash/lists')['json']['lists'], 'id'));
        $notices = array_column($ben->get('/api/notices')['json']['notices'], 'message');
        $this->assertContains('Someone moved 3 item(s) from their own list into "Costco".', array_map(
            fn ($m) => preg_replace('/^.*? moved/', 'Someone moved', $m), $notices));
    }

    public function testNoMergeOfferForListsSharedWithOthersAndBadRequestsChangeNothing(): void
    {
        [$ben] = $this->signUp('ben@example.com');
        [$me] = $this->signUp('me@example.com');
        [$amy] = $this->signUp('amy@example.com');
        $shared = $this->newList($ben, 'Costco');

        // My Costco is shared with Amy: merging would take items away from her, so it is never offered.
        $mine = $this->newList($me, 'Costco');
        $this->add($me, $mine, 'Milk');
        $this->assertSame(200, $amy->post('/api/list-shares/accept', ['token' => $this->token($me, $mine)])['status']);
        $token = $this->token($ben, $shared);
        $this->assertNull($me->post('/api/list-shares/check', ['token' => $token])['json']['mergeCandidate']);

        // Forcing it anyway fails, and the join itself is rolled back (the link still works).
        $r = $me->post('/api/list-shares/accept', ['token' => $token, 'mergeFrom' => $mine]);
        $this->assertSame('bad_merge', $r['json']['error']);
        $this->assertNotSame(200, $me->get("/api/lists/$shared")['status'], 'not joined');
        $this->assertSame(['Milk'], array_keys($this->items($me, $mine)), 'my list is untouched');
        $this->assertSame(200, $me->post('/api/list-shares/accept', ['token' => $token])['status'], 'joining without a merge still works');
    }

    public function testItemLinkedToAnotherOfMyListsMovesAsIs(): void
    {
        [$ben] = $this->signUp('ben@example.com');
        [$me] = $this->signUp('me@example.com');
        $shared = $this->newList($ben, 'Costco');
        $this->add($ben, $shared, 'Paper towels');

        $mine = $this->newList($me, 'Costco');
        $staples = $me->post('/api/lists', ['name' => 'Home staples', 'kind' => 'staples'])['json']['list']['id'];
        $staple = $this->add($me, $staples, 'Paper towels');
        $other = $this->newList($me, 'Walmart');
        $this->assertContains($me->post("/api/lists/$staples/items/$staple/add-to", ['toListId' => $other])['status'], [200, 201]);
        $towel = $this->items($me, $other)['Paper towels']['id'];
        $this->assertContains($me->post("/api/lists/$staples/items/$staple/add-to", ['toListId' => $mine])['status'], [200, 201]);
        $this->assertSame($towel, $this->items($me, $mine)['Paper towels']['id'], 'linked: same item on Walmart and my Costco');

        $this->assertSame(200, $me->post('/api/list-shares/accept', ['token' => $this->token($ben, $shared), 'mergeFrom' => $mine])['status']);
        $this->assertSame($towel, $this->items($me, $other)['Paper towels']['id'], 'still on Walmart');
    }
}
