<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Security\Totp;

final class AdminModeTest extends IntegrationTestCase
{
    public function testAdminModeIsLockedAfterNormalSignIn(): void
    {
        [$c, $auth] = $this->signUp('admin@example.com', admin: true, unlock: false);
        $res = $c->get('/api/admin/users');
        $this->assertSame(403, $res['status']);
        $this->assertSame('admin_locked', $res['json']['error']);
        $this->assertSame('admin_locked', $c->post('/api/invites', ['note' => 'x'])['json']['error']);
        $this->assertNull($c->get('/api/session')['json']['adminUnlockedUntil']);

        $this->unlockAdmin($c, $auth);
        $this->assertSame(200, $c->get('/api/admin/users')['status']);
        $this->assertGreaterThan(time(), $c->get('/api/session')['json']['adminUnlockedUntil']);

        $this->assertSame(204, $c->post('/api/admin/lock')['status']);
        $this->assertSame('admin_locked', $c->get('/api/admin/users')['json']['error']);
    }

    public function testFreshSignInDoesNotCarryAdminMode(): void
    {
        [, $auth] = $this->signUp('admin@example.com', admin: true);
        $c2 = $this->client();
        $this->passkeyLogin($c2, $auth);
        $this->assertSame('admin_locked', $c2->get('/api/admin/users')['json']['error']);
    }

    public function testCannotUnlockWithSomeoneElsesPasskey(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true, unlock: false);
        [, $otherAuth] = $this->signUp('other@example.com');
        $opts = $admin->post('/api/admin/unlock/options');
        $res = $admin->post('/api/admin/unlock', ['credential' => $otherAuth->get($opts['json']['publicKey'])]);
        $this->assertSame(403, $res['status']);
        $this->assertSame('admin_locked', $admin->get('/api/admin/users')['json']['error']);
    }

    public function testMembersCannotUnlock(): void
    {
        [$c, $auth] = $this->signUp('member@example.com');
        $this->assertSame(403, $c->post('/api/admin/unlock/options')['status']);
        $this->assertSame(403, $c->post('/api/admin/unlock', ['credential' => []])['status']);
        unset($auth);
    }

    public function testUnlockWithAuthenticatorCodeAndNoReplay(): void
    {
        [$c] = $this->signUp('admin@example.com', admin: true, unlock: false);
        $setup = $c->post('/api/account/totp/setup');
        $secret = self::b32(str_replace(' ', '', $setup['json']['secret']));
        $step = intdiv(time(), 30);
        $c->post('/api/account/totp/enable', ['code' => Totp::code($secret, $step)]);

        $this->assertSame(403, $c->post('/api/admin/unlock', ['code' => Totp::code($secret, $step)])['status'], 'replayed code');
        $this->assertSame(200, $c->post('/api/admin/unlock', ['code' => Totp::code($secret, $step + 1)])['status']);
        $this->assertSame(200, $c->get('/api/admin/users')['status']);
    }

    public function testAdminModeExpires(): void
    {
        [$c] = $this->signUp('admin@example.com', admin: true);
        $this->assertSame(200, $c->get('/api/admin/users')['status']);
        // Simulate unlocking more than an hour ago: the absolute cap must re-lock it.
        $row = self::$db->one('SELECT id, data FROM sessions WHERE user_id IS NOT NULL ORDER BY id DESC LIMIT 1');
        $data = json_decode((string) $row['data'], true);
        $data['admin_since'] = time() - 3700;
        self::$db->run('UPDATE sessions SET data = ? WHERE id = ?', [json_encode($data), $row['id']]);
        $this->assertSame('admin_locked', $c->get('/api/admin/users')['json']['error']);
    }

    private static function b32(string $s): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($s) as $ch) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $ch)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $b) {
            if (strlen($b) === 8) {
                $out .= chr((int) bindec($b));
            }
        }
        return $out;
    }
}
