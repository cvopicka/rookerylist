<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

/** Private lists, merging lists, and who may move items off a shared list. */
final class ListRulesTest extends IntegrationTestCase
{
    private function newList(Client $c, string $name, string $kind = 'normal'): int
    {
        return $c->post('/api/lists', ['name' => $name, 'kind' => $kind])['json']['list']['id'];
    }

    private function add(Client $c, int $listId, string $title): int
    {
        return $c->post("/api/lists/$listId/items", ['title' => $title])['json']['item']['id'];
    }

    private function join(Client $owner, Client $who, int $listId): void
    {
        $token = substr($owner->post("/api/lists/$listId/share")['json']['link'], -43);
        $this->assertSame(200, $who->post('/api/list-shares/accept', ['token' => $token])['status']);
    }

    /** @return list<string> */
    private function titles(Client $c, int $listId): array
    {
        $t = array_column($c->get("/api/lists/$listId")['json']['items'], 'title');
        sort($t);
        return $t;
    }

    public function testPrivateListCannotBeShared(): void
    {
        [$me] = $this->signUp('me@example.com');
        [$ana] = $this->signUp('ana@example.com');
        $gifts = $this->newList($me, 'Gifts');

        // An unused link made before the list became private stops working.
        $old = substr($me->post("/api/lists/$gifts/share")['json']['link'], -43);
        $r = $me->call('PATCH', "/api/lists/$gifts", ['private' => true]);
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['list']['private']);
        $this->assertSame('share_invalid', $ana->post('/api/list-shares/accept', ['token' => $old])['json']['error']);
        $this->assertSame('list_private', $me->post("/api/lists/$gifts/share")['json']['error']);

        // Turning it off allows sharing again; a shared list can't be made private.
        $me->call('PATCH', "/api/lists/$gifts", ['private' => false]);
        $this->join($me, $ana, $gifts);
        $this->assertSame('list_shared', $me->call('PATCH', "/api/lists/$gifts", ['private' => true])['json']['error']);
        $this->assertSame('owner_only', $ana->call('PATCH', "/api/lists/$gifts", ['private' => true])['json']['error']);

        // A private list is never offered for "move my items in" when joining.
        $costco = $this->newList($ana, 'Costco');
        $mine = $this->newList($me, 'Costco');
        $me->call('PATCH', "/api/lists/$mine", ['private' => true]);
        $token = substr($ana->post("/api/lists/$costco/share")['json']['link'], -43);
        $this->assertNull($me->post('/api/list-shares/check', ['token' => $token])['json']['mergeCandidate']);
    }

    public function testMergeMyOwnLists(): void
    {
        [$me] = $this->signUp();
        $keep = $this->newList($me, 'Cash and Carry');
        $away = $this->newList($me, 'Cash & Carry');
        $this->add($me, $keep, 'Rice');
        $this->add($me, $away, 'rice');
        $this->add($me, $away, 'Oil');

        $r = $me->post("/api/lists/$away/merge", ['intoListId' => $keep]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame(['moved' => 1, 'combined' => 1], $r['json']['merged']);
        $this->assertSame(['Oil', 'Rice'], $this->titles($me, $keep));
        $this->assertSame([$away], array_column($me->get('/api/trash/lists')['json']['lists'], 'id'));

        // Into a private list is fine; a private list can't be merged away.
        $private = $this->newList($me, 'Medical');
        $me->call('PATCH', "/api/lists/$private", ['private' => true]);
        $this->assertSame(200, $me->post("/api/lists/$keep/merge", ['intoListId' => $private])['status']);
        $other = $this->newList($me, 'Pharmacy');
        $this->assertSame('cannot_merge', $me->post("/api/lists/$private/merge", ['intoListId' => $other])['json']['error']);

        // Staples and shopping lists don't mix.
        $staples = $this->newList($me, 'Pantry', 'staples');
        $this->assertSame('cannot_merge', $me->post("/api/lists/$other/merge", ['intoListId' => $staples])['json']['error']);
    }

    public function testMergeWithSharedLists(): void
    {
        [$me] = $this->signUp('me@example.com');
        [$ana, , $anaUser] = $this->signUp('ana@example.com');
        $hers = $this->newList($ana, 'Costco');
        $this->join($ana, $me, $hers);
        $mine = $this->newList($me, 'My Costco');
        $this->add($me, $mine, 'Chicken');

        // My unshared list into her shared one: allowed, she is told, it stays hers.
        $this->assertSame(200, $me->post("/api/lists/$mine/merge", ['intoListId' => $hers])['status']);
        $this->assertSame(['Chicken'], $this->titles($ana, $hers));
        $this->assertTrue($ana->get("/api/lists/$hers")['json']['list']['isOwner']);
        $this->assertStringContainsString('moved 1 item(s) from their own list into "Costco"', implode(' | ', array_column($ana->get('/api/notices')['json']['notices'], 'message')));

        // A shared list can't be merged away, not even by its owner, and a member can't merge it either.
        $target = $this->newList($ana, 'Elsewhere');
        $this->assertSame('cannot_merge', $ana->post("/api/lists/$hers/merge", ['intoListId' => $target])['json']['error']);
        $mine2 = $this->newList($me, 'Spare');
        $this->assertSame('cannot_merge', $me->post("/api/lists/$hers/merge", ['intoListId' => $mine2])['json']['error']);
        $this->assertSame(404, $me->post("/api/lists/$mine2/merge", ['intoListId' => $target])['status'], "can't merge into a list you are not on");
        $this->assertNotNull($anaUser);
    }

    public function testMembersCanCopyButNotMoveOffSomeoneElsesList(): void
    {
        [$me] = $this->signUp('me@example.com');
        [$ana] = $this->signUp('ana@example.com');
        $hers = $this->newList($ana, 'Costco');
        $this->join($ana, $me, $hers);
        $chicken = $this->add($ana, $hers, 'Chicken');
        $mine = $this->newList($me, 'Walmart');

        $r = $me->post("/api/lists/$hers/items/$chicken/move", ['toListId' => $mine]);
        $this->assertSame('owner_only', $r['json']['error']);
        $this->assertSame(['Chicken'], $this->titles($ana, $hers), 'still on her list');
        $this->assertSame(201, $me->post("/api/lists/$hers/items/$chicken/copy", ['toListId' => $mine])['status']);
        $this->assertSame(['Chicken'], $this->titles($me, $mine));

        // The owner can still move things off their own shared list.
        $anaOther = $this->newList($ana, 'Target');
        $this->assertSame(200, $ana->post("/api/lists/$hers/items/$chicken/move", ['toListId' => $anaOther])['status']);
    }
}
