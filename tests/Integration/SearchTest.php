<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

final class SearchTest extends IntegrationTestCase
{
    private function newList(Client $c, string $name): int
    {
        return $c->post('/api/lists', ['name' => $name])['json']['list']['id'];
    }

    private function add(Client $c, int $listId, string $title): int
    {
        return $c->post("/api/lists/$listId/items", ['title' => $title])['json']['item']['id'];
    }

    /** @return list<string> "List: Title" for each result */
    private function find(Client $c, string $q): array
    {
        $r = $c->post('/api/search', ['q' => $q]);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        return array_map(fn ($x) => "{$x['list']['name']}: {$x['title']}", $r['json']['results']);
    }

    public function testFindsTitlesNotesStepsAndCompletedAcrossMyLists(): void
    {
        [$c] = $this->signUp();
        $groceries = $this->newList($c, 'Groceries');
        $costco = $this->newList($c, 'Costco');
        $this->add($c, $groceries, 'Jalapeño peppers');
        $carrots = $this->add($c, $costco, 'Carrots');
        $c->call('PATCH', "/api/items/$carrots", ['completed' => true]);
        $party = $this->add($c, $groceries, 'Party supplies');
        $c->call('PATCH', "/api/items/$party", ['notes' => 'Ask Sam about the CAKE flavor']);
        $roast = $this->add($c, $groceries, 'Sunday roast');
        $c->post("/api/items/$roast/steps", ['title' => 'Fresh rosemary']);

        $this->assertSame(['Groceries: Jalapeño peppers'], $this->find($c, 'jalapeno'), 'accent- and case-insensitive');
        $this->assertSame(['Costco: Carrots'], $this->find($c, 'carrot'), 'completed items are found');
        $this->assertSame(['Groceries: Party supplies'], $this->find($c, 'cake'), 'notes are searched');
        $r = $c->post('/api/search', ['q' => 'rosemary'])['json']['results'];
        $this->assertSame('Sunday roast', $r[0]['title'], 'a matching step finds its item');
        $this->assertSame(['Fresh rosemary'], $r[0]['steps']);
        $this->assertSame(['Groceries: Sunday roast'], $this->find($c, 'roast rosemary'), 'every word must match somewhere');
        $this->assertSame([], $this->find($c, 'roast cake'));

        // Open items come before completed ones.
        $this->add($c, $groceries, 'Carrot cake');
        $this->assertSame(['Groceries: Carrot cake', 'Costco: Carrots'], $this->find($c, 'carrot'));

        // LIKE wildcards are plain characters, and very short searches return nothing.
        $this->assertSame([], $this->find($c, '%%'));
        $this->assertSame([], $this->find($c, '__'));
        $this->assertSame([], $this->find($c, 'c'));
    }

    public function testNeverSearchesOtherPeoplesListsOrTrash(): void
    {
        [$alice] = $this->signUp('alice@example.com');
        [$bob] = $this->signUp('bob@example.com');
        $this->add($alice, $this->newList($alice, 'Secret'), 'Birthday present for Bob');
        $this->assertSame([], $this->find($bob, 'present'), "Bob never sees Alice's lists");

        // Once Alice shares a list, Bob finds its items too (even when he hides it).
        $shared = $this->newList($alice, 'Family');
        $this->add($alice, $shared, 'Paper towels');
        $token = substr($alice->post("/api/lists/$shared/share")['json']['link'], -43);
        $this->assertSame(200, $bob->post('/api/list-shares/accept', ['token' => $token])['status']);
        $bob->call('PATCH', "/api/lists/$shared", ['hidden' => true]);
        $this->assertSame(['Family: Paper towels'], $this->find($bob, 'towels'));

        // Removed items (trash) and deleted lists are not searched.
        $tmp = $this->newList($bob, 'Hardware');
        $nails = $this->add($bob, $tmp, 'Nails');
        $bob->call('DELETE', "/api/lists/$tmp/items/$nails");
        $this->assertSame([], $this->find($bob, 'nails'));
        $this->add($bob, $tmp, 'Screws');
        $bob->call('DELETE', "/api/lists/$tmp");
        $this->assertSame([], $this->find($bob, 'screws'));

        $this->assertSame(401, $this->client()->post('/api/search', ['q' => 'towels'])['status']);
    }
}
