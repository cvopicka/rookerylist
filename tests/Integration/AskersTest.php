<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

/** "Added by Ana + Ben" (v0.6.6): everyone who asked for a still-open item, per list, cleared on check-off. */
final class AskersTest extends IntegrationTestCase
{
    /** @return array{Client, int} */
    private function person(string $name): array
    {
        [$c, , $user] = $this->signUp(strtolower($name) . '@example.com');
        self::$db->run('UPDATE users SET display_name = ? WHERE id = ?', [$name, $user['id']]);
        return [$c, (int) $user['id']];
    }

    private function newList(Client $c, string $name, string $kind = 'normal'): int
    {
        return $c->post('/api/lists', ['name' => $name, 'kind' => $kind])['json']['list']['id'];
    }

    private function join(Client $owner, Client $who, int $list): void
    {
        $link = $owner->post("/api/lists/$list/share")['json']['link'];
        $r = $who->post('/api/list-shares/accept', ['token' => substr($link, strrpos($link, '/') + 1)]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
    }

    /** @return array<string, mixed> */
    private function item(Client $c, int $list, string $title): array
    {
        return array_column($c->get("/api/lists/$list")['json']['items'], null, 'title')[$title];
    }

    private static function names(array $item): array
    {
        return array_merge([$item['addedBy']], array_column($item['askedBy'], 'name'));
    }

    public function testEveryoneWhoAskedIsShownUntilCheckedOff(): void
    {
        [$ana] = $this->person('Ana');
        [$ben, $benId] = $this->person('Ben');
        [$cy] = $this->person('Cy');
        $list = $this->newList($ana, 'Costco');
        $this->join($ana, $ben, $list);
        $this->join($ana, $cy, $list);

        $milk = $ana->post("/api/lists/$list/items", ['title' => 'Milk'])['json']['item']['id'];
        $r = $ben->post("/api/lists/$list/items", ['title' => 'milk'])['json'];
        $this->assertTrue($r['existing']);
        $this->assertSame(['Ana', 'Ben'], self::names($r['item']));
        $ben->post("/api/lists/$list/items", ['title' => 'Milk']); // asking twice counts once
        $ana->post("/api/lists/$list/items", ['title' => 'Milk']); // the first adder is not repeated
        $cy->post("/api/lists/$list/items", ['title' => 'MILK']);
        $this->assertSame(['Ana', 'Ben', 'Cy'], self::names($this->item($ana, $list, 'Milk')));
        $this->assertSame($benId, $this->item($ana, $list, 'Milk')['askedBy'][0]['id']);

        // Checked off: the askers are cleared; asked again later = a fresh start with that person.
        $cy->call('PATCH', "/api/items/$milk", ['completed' => true]);
        $this->assertSame([], $this->item($ana, $list, 'Milk')['askedBy']);
        $ben->post("/api/lists/$list/items", ['title' => 'Milk']);
        $again = $this->item($ana, $list, 'Milk');
        $this->assertNull($again['completedAt']);
        $this->assertSame(['Ben'], self::names($again));
        $this->assertSame($benId, $again['addedById']);
    }

    public function testTickingTheLastStepAlsoClears(): void
    {
        [$ana] = $this->person('Ana');
        [$ben] = $this->person('Ben');
        $list = $this->newList($ana, 'Recipes');
        $this->join($ana, $ben, $list);
        $roast = $ana->post("/api/lists/$list/items", ['title' => 'Pot roast'])['json']['item']['id'];
        $step = $ana->post("/api/items/$roast/steps", ['title' => 'Carrots'])['json']['step']['id'] ?? null;
        $ben->post("/api/lists/$list/items", ['title' => 'Pot roast']);
        $this->assertCount(1, $this->item($ana, $list, 'Pot roast')['askedBy']);
        $step ??= $this->item($ana, $list, 'Pot roast')['steps'][0]['id'];
        $ben->call('PATCH', "/api/items/$step", ['completed' => true]);
        $roastNow = $this->item($ana, $list, 'Pot roast');
        $this->assertNotNull($roastNow['completedAt']);
        $this->assertSame([], $roastNow['askedBy']);
    }

    public function testEachListKeepsItsOwnAskersAndStaplesCount(): void
    {
        [$ana] = $this->person('Ana');
        [$ben] = $this->person('Ben');
        $costco = $this->newList($ana, 'Costco');
        $target = $this->newList($ana, 'Target');
        $pantry = $this->newList($ana, 'Pantry', 'staples');
        foreach ([$costco, $target, $pantry] as $l) {
            $this->join($ana, $ben, $l);
        }
        // The same (linked) item on two lists: Ben asking at Target doesn't show at Costco.
        $ana->post("/api/lists/$costco/items", ['title' => 'Chocolate']);
        $linked = $ana->post("/api/lists/$target/items", ['title' => 'Chocolate'])['json'];
        $this->assertTrue($linked['linked']);
        $ben->post("/api/lists/$target/items", ['title' => 'Chocolate']);
        $this->assertSame(['Ana', 'Ben'], self::names($this->item($ana, $target, 'Chocolate')));
        $this->assertSame(['Ana'], self::names($this->item($ana, $costco, 'Chocolate')));

        // Tapping ＋ on a staple whose copy is already waiting counts as asking.
        $coffee = $ana->post("/api/lists/$pantry/items", ['title' => 'Coffee'])['json']['item']['id'];
        $ana->post("/api/lists/$pantry/items/$coffee/add-to", ['toListId' => $costco]);
        $r = $ben->post("/api/lists/$pantry/items/$coffee/add-to", ['toListId' => $costco]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame(['Ana', 'Ben'], self::names($this->item($ana, $costco, 'Coffee')));
    }

    public function testMergingSimilarItemsKeepsEveryonesAsk(): void
    {
        [$ana] = $this->person('Ana');
        [$ben] = $this->person('Ben');
        $list = $this->newList($ana, 'Pets');
        $this->join($ana, $ben, $list);
        $kibble = $ana->post("/api/lists/$list/items", ['title' => 'Kibble'])['json']['item']['id'];
        $kibbles = $ben->post("/api/lists/$list/items", ['title' => 'Kibbles'])['json']['item']['id'];
        $r = $ana->post("/api/lists/$list/similar/merge", ['keep' => $kibble, 'merge' => [$kibbles], 'different' => []]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame(['Ana', 'Ben'], self::names($this->item($ana, $list, 'Kibble')));
    }

    public function testShowWhoAddedIsYourOwnSetting(): void
    {
        [$ana] = $this->person('Ana');
        $this->assertTrue($ana->get('/api/session')['json']['user']['showAddedBy']);
        $r = $ana->call('PATCH', '/api/account', ['showAddedBy' => false]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertFalse($r['json']['user']['showAddedBy']);
        $this->assertSame('Ana', $r['json']['user']['displayName']); // the name is untouched
        $this->assertFalse($ana->get('/api/session')['json']['user']['showAddedBy']);
        $this->assertSame(400, $ana->call('PATCH', '/api/account', ['showAddedBy' => 'no'])['status']);
        // Renaming still works on its own.
        $this->assertSame('Ana B', $ana->call('PATCH', '/api/account', ['displayName' => 'Ana B'])['json']['user']['displayName']);
        $this->assertFalse($ana->get('/api/session')['json']['user']['showAddedBy']);
    }
}
