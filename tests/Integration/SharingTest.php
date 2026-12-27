<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

final class SharingTest extends IntegrationTestCase
{
    /** @return array{0: Client, 1: int} signed-in client with a display name, and user id */
    private function person(string $name): array
    {
        [$c, , $user] = $this->signUp(strtolower($name) . '@example.com');
        self::$db->run('UPDATE users SET display_name = ? WHERE id = ?', [$name, $user['id']]);
        return [$c, (int) $user['id']];
    }

    private function newList(Client $c, string $name = 'Family groceries', string $kind = 'normal'): int
    {
        $r = $c->post('/api/lists', ['name' => $name, 'kind' => $kind]);
        $this->assertSame(201, $r['status'], json_encode($r['json']) ?: '');
        return $r['json']['list']['id'];
    }

    private function add(Client $c, int $listId, string $title): array
    {
        $r = $c->post("/api/lists/$listId/items", ['title' => $title]);
        $this->assertContains($r['status'], [200, 201], json_encode($r['json']) ?: '');
        return $r['json']['item'];
    }

    private function shareToken(Client $owner, int $listId): string
    {
        $r = $owner->post("/api/lists/$listId/share");
        $this->assertSame(201, $r['status'], json_encode($r['json']) ?: '');
        $this->assertMatchesRegularExpression('~/#/join-list/[A-Za-z0-9_-]{43}$~', $r['json']['link']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $r['json']['qr']);
        return substr($r['json']['link'], strrpos($r['json']['link'], '/') + 1);
    }

    /** Alice shares a list with Bob. @return array{Client, int, Client, int, int} */
    private function sharedList(): array
    {
        [$alice, $aliceId] = $this->person('Alice');
        [$bob, $bobId] = $this->person('Bob');
        $list = $this->newList($alice);
        $r = $bob->post('/api/list-shares/accept', ['token' => $this->shareToken($alice, $list)]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame($list, $r['json']['listId']);
        return [$alice, $aliceId, $bob, $bobId, $list];
    }

    private function listIds(Client $c): array
    {
        return array_column($c->get('/api/lists')['json']['lists'], 'id');
    }

    public function testReAddingACompletedItemMakesYouTheAdder(): void
    {
        [$alice, $aliceId, $bob, $bobId, $list] = $this->sharedList();
        $chicken = $this->add($alice, $list, 'Chicken');
        $bob->call('PATCH', "/api/items/{$chicken['id']}", ['completed' => true]);
        $again = $this->add($bob, $list, 'chicken');
        $this->assertSame($chicken['id'], $again['id'], 'the completed one came back, no duplicate');
        $item = array_column($alice->get("/api/lists/$list")['json']['items'], null, 'id')[$chicken['id']];
        $this->assertNull($item['completedAt']);
        $this->assertSame($bobId, $item['addedById'], 'Bob asked for it again, so it is added by Bob');
        $this->assertSame('Bob', $item['addedBy']);

        // Adding it again while it is still open keeps who added it (it was already wanted).
        $this->add($alice, $list, 'Chicken');
        $item = array_column($bob->get("/api/lists/$list")['json']['items'], null, 'id')[$chicken['id']];
        $this->assertSame($bobId, $item['addedById']);
        $this->assertNotSame($aliceId, $item['addedById']);
    }

    public function testShareLinkLetsSomeoneJoin(): void
    {
        [$alice, , $bob, $bobId, $list] = $this->sharedList();

        $this->assertContains($list, $this->listIds($bob));
        $view = $bob->get("/api/lists/$list")['json']['list'];
        $this->assertSame([false, 'Alice', 2], [$view['isOwner'], $view['ownerName'], $view['memberCount']]);
        $this->assertTrue($alice->get("/api/lists/$list")['json']['list']['isOwner']);

        $members = $bob->get("/api/lists/$list/members")['json'];
        $this->assertSame(['Alice', 'Bob'], array_column($members['members'], 'displayName'));
        $this->assertSame([true, false], array_column($members['members'], 'isOwner'));
        $this->assertArrayNotHasKey('email', $members['members'][0], 'members never see each other\'s email');
        $this->assertSame([], $members['shares'], 'only the owner sees pending links');

        $notices = $alice->get('/api/notices')['json']['notices'];
        $this->assertSame('Bob joined your list "Family groceries".', $notices[0]['message']);
        $this->assertNotNull(self::$db->value("SELECT id FROM audit_log WHERE event = 'list.joined' AND user_id = ?", [$bobId]));
    }

    public function testShareLinksAreSingleUseExpireAndCanBeCancelled(): void
    {
        [$alice] = $this->person('Alice');
        [$bob] = $this->person('Bob');
        [$carol] = $this->person('Carol');
        $list = $this->newList($alice);
        $token = $this->shareToken($alice, $list);

        // Checking does not use it up; the owner opening their own link does not either.
        $check = $bob->post('/api/list-shares/check', ['token' => $token])['json'];
        $this->assertSame(['Family groceries', 'Alice', false], [$check['listName'], $check['ownerName'], $check['alreadyOn']]);
        $this->assertTrue($alice->post('/api/list-shares/accept', ['token' => $token])['json']['already']);

        $this->assertSame(200, $bob->post('/api/list-shares/accept', ['token' => $token])['status']);
        $used = $carol->post('/api/list-shares/accept', ['token' => $token]);
        $this->assertSame([404, 'share_invalid'], [$used['status'], $used['json']['error']]);
        $this->assertNotContains($list, $this->listIds($carol));

        // Signed-out people cannot use a link.
        $t2 = $this->shareToken($alice, $list);
        $this->assertSame(401, $this->client()->post('/api/list-shares/accept', ['token' => $t2])['status']);

        // Canceled and expired links stop working.
        $shares = $alice->get("/api/lists/$list/members")['json']['shares'];
        $this->assertCount(1, $shares);
        $this->assertSame(204, $alice->call('DELETE', "/api/lists/$list/shares/{$shares[0]['id']}")['status']);
        $this->assertSame(404, $carol->post('/api/list-shares/accept', ['token' => $t2])['status']);
        $t3 = $this->shareToken($alice, $list);
        self::$db->run('UPDATE list_shares SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
        $this->assertSame(404, $carol->post('/api/list-shares/check', ['token' => $t3])['status']);
        $this->assertSame(404, $carol->post('/api/list-shares/check', ['token' => 'not-a-token'])['status']);
    }

    public function testMembersShareItemsButOnlyTheOwnerManagesTheList(): void
    {
        [$alice, , $bob, , $list] = $this->sharedList();
        $milk = $this->add($alice, $list, 'Milk');

        // Bob can add, edit, complete, add steps and photos-free things, and remove items.
        $eggs = $this->add($bob, $list, 'Eggs');
        $this->assertSame(200, $bob->call('PATCH', "/api/items/{$milk['id']}", ['completed' => true])['status']);
        $this->assertSame(201, $bob->post("/api/items/{$eggs['id']}/steps", ['title' => 'Large'])['status']);
        $this->assertSame(200, $bob->call('PATCH', "/api/items/{$eggs['id']}", ['notes' => 'A dozen'])['status']);
        $items = $alice->get("/api/lists/$list")['json']['items'];
        $byTitle = array_column($items, null, 'title');
        $this->assertSame('Bob', $byTitle['Eggs']['addedBy']);
        $this->assertSame('Alice', $byTitle['Milk']['addedBy']);
        $this->assertSame('Bob', $byTitle['Milk']['completedBy']);
        $this->assertSame('A dozen', $byTitle['Eggs']['notes']);
        $this->assertSame(200, $bob->call('DELETE', "/api/lists/$list/items/{$eggs['id']}")['status']);
        $this->assertSame(200, $bob->post("/api/lists/$list/trash/{$eggs['id']}/restore")['status']);

        // Owner-only: rename, auto-delete, type, delete, clear completed, share, purge trash.
        foreach ([['name' => 'Mine now'], ['autoClearDays' => 7], ['kind' => 'staples']] as $change) {
            $r = $bob->call('PATCH', "/api/lists/$list", $change);
            $this->assertSame([403, 'owner_only'], [$r['status'], $r['json']['error']], json_encode($change) ?: '');
        }
        $this->assertSame(403, $bob->call('DELETE', "/api/lists/$list")['status']);
        $this->assertSame(403, $bob->post("/api/lists/$list/clear-completed")['status']);
        $this->assertSame(403, $bob->post("/api/lists/$list/share")['status']);
        $bob->call('DELETE', "/api/lists/$list/items/{$eggs['id']}");
        $this->assertSame(403, $bob->call('DELETE', "/api/lists/$list/trash/{$eggs['id']}")['status']);
        $this->assertSame(403, $bob->call('DELETE', "/api/lists/$list/trash")['status']);

        // The Options form re-sends unchanged owner settings with a personal change: fine.
        $r = $bob->call('PATCH', "/api/lists/$list", ['name' => 'Family groceries', 'autoClearDays' => null, 'kind' => 'normal', 'sortMode' => 'alpha']);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame('Family groceries', $alice->get("/api/lists/$list")['json']['list']['name']);
    }

    public function testSortOrderListOrderEverythingAndHiddenArePerPerson(): void
    {
        [$alice, , $bob, , $list] = $this->sharedList();
        $bobsOwn = $this->newList($bob, 'Hardware');
        $this->add($alice, $list, 'Milk');

        $bob->call('PATCH', "/api/lists/$list", ['sortMode' => 'alpha', 'showInAll' => false]);
        $this->assertSame('newest', $alice->get("/api/lists/$list")['json']['list']['sortMode']);
        $this->assertSame('alpha', $bob->get("/api/lists/$list")['json']['list']['sortMode']);
        $this->assertTrue($alice->get("/api/lists/$list")['json']['list']['showInAll']);
        $this->assertContains('Milk', array_column($alice->get('/api/everything')['json']['items'], 'title'));
        $this->assertNotContains('Milk', array_column($bob->get('/api/everything')['json']['items'], 'title'));

        // Joined lists go to the end of your overview; reordering is yours alone.
        $this->assertSame([$list, $bobsOwn], $this->listIds($bob));
        $bob->post('/api/lists/reorder', ['ids' => [$bobsOwn, $list]]);
        $this->assertSame([$bobsOwn, $list], $this->listIds($bob));
        $this->assertSame([$list], $this->listIds($alice));

        // Hiding: still a member, list flagged hidden for Bob only.
        $this->assertSame(200, $bob->call('PATCH', "/api/lists/$list", ['hidden' => true])['status']);
        $mine = array_column($bob->get('/api/lists')['json']['lists'], null, 'id');
        $this->assertTrue($mine[$list]['hidden']);
        $this->assertFalse(array_column($alice->get('/api/lists')['json']['lists'], null, 'id')[$list]['hidden']);
        $bob->call('PATCH', "/api/lists/$list", ['showInAll' => true]);
        $this->assertNotContains('Milk', array_column($bob->get('/api/everything')['json']['items'], 'title'), 'hidden lists stay out of Everything');
        $this->assertSame(200, $bob->get("/api/lists/$list")['status']);
    }

    public function testLeavingAndBeingRemoved(): void
    {
        [$alice, $aliceId, $bob, $bobId, $list] = $this->sharedList();
        $milk = $this->add($alice, $list, 'Milk');

        // The owner cannot just leave.
        $r = $alice->call('DELETE', "/api/lists/$list/members/$aliceId");
        $this->assertSame([400, 'owner_cannot_leave'], [$r['status'], $r['json']['error']]);
        // A member cannot remove others.
        $this->assertSame(403, $bob->call('DELETE', "/api/lists/$list/members/$aliceId")['status']);

        $this->assertSame(204, $bob->call('DELETE', "/api/lists/$list/members/$bobId")['status']);
        $this->assertSame(404, $bob->get("/api/lists/$list")['status']);
        $this->assertSame(404, $bob->call('PATCH', "/api/items/{$milk['id']}", ['completed' => true])['status']);
        $this->assertSame('Bob left your list "Family groceries".', $alice->get('/api/notices')['json']['notices'][0]['message']);

        // Rejoin, then the owner takes Bob off.
        $bob->post('/api/list-shares/accept', ['token' => $this->shareToken($alice, $list)]);
        $this->assertSame(204, $alice->call('DELETE', "/api/lists/$list/members/$bobId")['status']);
        $this->assertNotContains($list, $this->listIds($bob));
        $this->assertSame('Alice took you off the list "Family groceries".', $bob->get('/api/notices')['json']['notices'][0]['message']);
    }

    public function testTransferOwnershipAndGiveAwayInsteadOfDeleting(): void
    {
        [$alice, $aliceId, $bob, $bobId, $list] = $this->sharedList();
        [$carol, $carolId] = $this->person('Carol');

        $r = $alice->post("/api/lists/$list/transfer", ['userId' => $carolId]);
        $this->assertSame([400, 'not_a_member'], [$r['status'], $r['json']['error']], 'only to people on the list');
        $this->assertSame(403, $bob->post("/api/lists/$list/transfer", ['userId' => $bobId])['status']);

        $bob->call('PATCH', "/api/lists/$list", ['hidden' => true]);
        $this->assertSame(200, $alice->post("/api/lists/$list/transfer", ['userId' => $bobId])['status']);
        $view = $bob->get("/api/lists/$list")['json']['list'];
        $this->assertSame([true, false], [$view['isOwner'], $view['hidden']], 'new owner sees it again');
        $this->assertFalse($alice->get("/api/lists/$list")['json']['list']['isOwner']);
        $this->assertSame(403, $alice->call('DELETE', "/api/lists/$list")['status']);
        $this->assertStringContainsString('Alice gave you the list', $bob->get('/api/notices')['json']['notices'][0]['message']);

        // "Give it to Alice instead" when Bob would delete it: transfer and leave.
        $this->assertSame(200, $bob->post("/api/lists/$list/transfer", ['userId' => $aliceId, 'leave' => true])['status']);
        $this->assertSame(404, $bob->get("/api/lists/$list")['status']);
        $this->assertTrue($alice->get("/api/lists/$list")['json']['list']['isOwner']);
        $this->assertSame(1, $alice->get("/api/lists/$list")['json']['list']['memberCount']);
        $this->assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE event = 'list.transferred'"));
    }

    public function testDeletingASharedListRemovesItForEveryone(): void
    {
        [$alice, , $bob, , $list] = $this->sharedList();
        $this->assertSame(204, $alice->call('DELETE', "/api/lists/$list")['status']);
        $this->assertNotContains($list, $this->listIds($bob));
        $this->assertSame(404, $bob->get("/api/lists/$list")['status']);
        $this->assertSame([], $bob->get('/api/trash/lists')['json']['lists'], 'only the owner can restore it');
        $alice->post("/api/lists/$list/restore");
        $this->assertContains($list, $this->listIds($bob));
    }

    public function testSuccessionWhenTheOwnersAccountIsDisabled(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [$alice, $aliceId, $bob, $bobId, $shared] = $this->sharedList();
        [$carol] = $this->person('Carol');
        $carol->post('/api/list-shares/accept', ['token' => $this->shareToken($alice, $shared)]);
        $private = $this->newList($alice, 'Diary');
        self::$db->run('UPDATE list_members SET joined_at = DATE_SUB(joined_at, INTERVAL 1 DAY) WHERE user_id = ?', [$bobId]);

        $this->assertSame(204, $admin->post("/api/admin/users/$aliceId/disable")['status']);

        // The shared list passes to its longest-standing member, Bob; the private one stays.
        $this->assertSame($bobId, (int) self::$db->value('SELECT owner_id FROM lists WHERE id = ?', [$shared]));
        $this->assertSame($aliceId, (int) self::$db->value('SELECT owner_id FROM lists WHERE id = ?', [$private]));
        $this->assertTrue($bob->get("/api/lists/$shared")['json']['list']['isOwner']);
        $this->assertStringContainsString('You now own the list "Family groceries"', $bob->get('/api/notices')['json']['notices'][0]['message']);
        $this->assertNotNull(self::$db->value("SELECT id FROM audit_log WHERE event = 'list.succession' AND user_id = ?", [$bobId]));
        // Alice stays a member (inactive), so nothing is lost if her account comes back.
        $members = $bob->get("/api/lists/$shared/members")['json']['members'];
        $this->assertSame([['Bob', true], ['Alice', false], ['Carol', true]], array_map(fn ($m) => [$m['displayName'], $m['active']], $members));
        // The admin never learns which lists moved.
        $this->assertSame([], $admin->get("/api/lists")['json']['lists']);
    }

    public function testLinkedItemsNeverRevealListsYouCannotSee(): void
    {
        [$alice, , $bob, , $shared] = $this->sharedList();
        $costco = $this->newList($alice, 'Costco (private)');
        $this->add($alice, $costco, 'Milk');
        $milk = $this->add($alice, $shared, 'Milk'); // auto-links to Alice's private Costco
        $this->assertSame(['Costco (private)'], array_column($milk['alsoOn'], 'name'));

        $bobsView = array_column($bob->get("/api/lists/$shared")['json']['items'], null, 'title')['Milk'];
        $this->assertSame([], $bobsView['alsoOn'], 'Bob must not learn the name of Alice\'s private list');
        // Bob checking it off on the shared list checks it off everywhere (same item).
        $bob->call('PATCH', "/api/items/{$milk['id']}", ['completed' => true]);
        $this->assertNotNull(array_column($alice->get("/api/lists/$costco")['json']['items'], null, 'title')['Milk']['completedAt']);
        // But Bob cannot reach the private list itself.
        $this->assertSame(404, $bob->get("/api/lists/$costco")['status']);

        // Bob adding "Milk" to his own list does not link to Alice's private list.
        $bobs = $this->newList($bob, 'Bob shop');
        $bob->call('PATCH', "/api/items/{$milk['id']}", ['completed' => false]);
        $own = $this->add($bob, $bobs, 'Bread');
        $this->assertSame([], $own['alsoOn']);
    }

    public function testChangesPollSeesOtherPeoplesEdits(): void
    {
        [$alice, , $bob, , $list] = $this->sharedList();
        $rev = fn (Client $c) => array_column($c->get('/api/changes')['json']['lists'], 'rev', 'id')[$list];
        $start = $rev($alice);

        $milk = $this->add($bob, $list, 'Milk');
        $afterAdd = $rev($alice);
        $this->assertGreaterThan($start, $afterAdd);
        $step = $bob->post("/api/items/{$milk['id']}/steps", ['title' => '2%'])['json']['step'];
        $bob->call('PATCH', "/api/items/{$step['id']}", ['completed' => true]);
        $this->assertGreaterThan($afterAdd, $rev($alice));
        $before = $rev($alice);
        $alice->call('PATCH', "/api/lists/$list", ['sortMode' => 'alpha']);
        $this->assertSame($before, $rev($alice), 'personal settings do not wake up everyone else');
        $this->assertIsInt($bob->get('/api/changes')['json']['notices']);
    }

    public function testNoticesCanBeDismissedOnlyByTheirOwner(): void
    {
        [$alice, , $bob] = $this->sharedList();
        $n = $alice->get('/api/notices')['json']['notices'][0];
        $bob->post("/api/notices/{$n['id']}/dismiss");
        $this->assertCount(1, $alice->get('/api/notices')['json']['notices']);
        $this->assertSame(204, $alice->post("/api/notices/{$n['id']}/dismiss")['status']);
        $this->assertSame([], $alice->get('/api/notices')['json']['notices']);
        $this->assertSame(0, $alice->get('/api/changes')['json']['notices']);
    }

    public function testSharedStaplesList(): void
    {
        [$alice] = $this->person('Alice');
        [$bob] = $this->person('Bob');
        $staples = $this->newList($alice, 'Pantry', 'staples');
        $bob->post('/api/list-shares/accept', ['token' => $this->shareToken($alice, $staples)]);
        $coffee = $this->add($alice, $staples, 'Coffee');
        $bobShop = $this->newList($bob, 'Bob shop');

        $r = $bob->post("/api/lists/$staples/items/{$coffee['id']}/add-to", ['toListId' => $bobShop]);
        $this->assertSame([201, 'added'], [$r['status'], $r['json']['status']]);
        $this->assertSame('Pantry', $r['json']['item']['staple']['name']);
        // Alice sees it is on a list (by name) only if she can see that list: she cannot.
        $this->assertSame([], array_column($alice->get("/api/lists/$staples")['json']['items'], null, 'title')['Coffee']['onLists']);
        $this->assertSame(['Bob shop'], array_column(array_column($bob->get("/api/lists/$staples")['json']['items'], null, 'title')['Coffee']['onLists'], 'name'));
    }
}
