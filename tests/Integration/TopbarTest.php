<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

/** Each person's own top bar color and name (v0.6.11): quality of life, nobody else sees it. */
final class TopbarTest extends IntegrationTestCase
{
    public function testDefaultsLookLikeTheOriginal(): void
    {
        [$ana] = $this->signUp('ana@example.com');
        $user = $ana->get('/api/session')['json']['user'];
        $this->assertSame('navy', $user['topbarColor']);
        $this->assertNull($user['topbarName']);
    }

    public function testColorAndNameAreSavedForThatPersonOnly(): void
    {
        [$ana] = $this->signUp('ana@example.com');
        [$ben] = $this->signUp('ben@example.com');
        $r = $ana->call('PATCH', '/api/account', ['topbarColor' => 'green', 'topbarName' => '  Smith   family ']);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame('green', $r['json']['user']['topbarColor']);
        $this->assertSame('Smith family', $r['json']['user']['topbarName']);
        $this->assertSame('green', $ana->get('/api/session')['json']['user']['topbarColor']);
        // Ben sees nothing of it.
        $this->assertSame('navy', $ben->get('/api/session')['json']['user']['topbarColor']);
        $this->assertNull($ben->get('/api/session')['json']['user']['topbarName']);
        // Each setting on its own leaves the other alone.
        $this->assertSame('green', $ana->call('PATCH', '/api/account', ['topbarName' => 'Home'])['json']['user']['topbarColor']);
        $this->assertSame('Home', $ana->call('PATCH', '/api/account', ['topbarColor' => 'teal'])['json']['user']['topbarName']);
    }

    public function testBackToTheOriginal(): void
    {
        [$ana, , $user] = $this->signUp('ana@example.com');
        $ana->call('PATCH', '/api/account', ['topbarColor' => 'red', 'topbarName' => 'Home']);
        $r = $ana->call('PATCH', '/api/account', ['topbarColor' => 'navy', 'topbarName' => '   ']);
        $this->assertSame('navy', $r['json']['user']['topbarColor']);
        $this->assertNull($r['json']['user']['topbarName']);
        $this->assertNull($ana->call('PATCH', '/api/account', ['topbarName' => null])['json']['user']['topbarName']);
        // Stored as NULL, so "the original" stays the original even if the default ever changes.
        $row = self::$db->one('SELECT topbar_color, topbar_name FROM users WHERE id = ?', [$user['id']]);
        $this->assertNull($row['topbar_color']);
        $this->assertNull($row['topbar_name']);
    }

    public function testOnlyTheOfferedColorsAndShortNames(): void
    {
        [$ana] = $this->signUp('ana@example.com');
        foreach (['#ff0000', 'pink', 'red; color: x', 7, null] as $bad) {
            $r = $ana->call('PATCH', '/api/account', ['topbarColor' => $bad]);
            $this->assertSame(400, $r['status'], var_export($bad, true));
            $this->assertSame('invalid_topbar_color', $r['json']['error']);
        }
        foreach ([str_repeat('a', 31), "Bell\u{0007}", ['x'], 5] as $bad) {
            $r = $ana->call('PATCH', '/api/account', ['topbarName' => $bad]);
            $this->assertSame(400, $r['status'], var_export($bad, true));
            $this->assertSame('invalid_topbar_name', $r['json']['error']);
        }
        $this->assertSame(str_repeat('é', 30), $ana->call('PATCH', '/api/account', ['topbarName' => str_repeat('é', 30)])['json']['user']['topbarName']);
    }
}
