<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

final class DeviceLinkTest extends IntegrationTestCase
{
    private static function token(string $link): string
    {
        return substr($link, strrpos($link, '/') + 1);
    }

    public function testAddAPhoneToMyAccount(): void
    {
        [$desktop, $desktopKey, $user] = $this->signUp();
        $r = $desktop->post('/api/account/device-link');
        $this->assertSame(201, $r['status']);
        $this->assertMatchesRegularExpression('~/#/device/[A-Za-z0-9_-]{43}$~', $r['json']['link']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $r['json']['qr']);
        $this->assertSame(600, $r['json']['expiresInSeconds']);
        $token = self::token($r['json']['link']);

        // The phone scans it.
        $phone = $this->client();
        $phoneKey = $this->authenticator();
        $check = $phone->post('/api/invites/check', ['token' => $token]);
        $this->assertSame('device', $check['json']['purpose']);
        $this->assertSame('Pat', $check['json']['displayName']);
        $opts = $phone->post('/api/invites/options', ['token' => $token]);
        $done = $phone->post('/api/invites/complete', ['token' => $token, 'credential' => $phoneKey->create($opts['json']['publicKey']), 'passkeyName' => 'My phone']);
        $this->assertSame($user['id'], $done['json']['user']['id']);

        // Desktop stays signed in (unlike recovery), the account now has two passkeys.
        $this->assertSame(200, $desktop->get('/api/account')['status']);
        $this->assertSame(['Phone', 'My phone'], array_column($desktop->get('/api/account')['json']['passkeys'], 'name'));
        $this->assertSame(200, $this->passkeyLogin($this->client(), $phoneKey)['status']);
        $this->assertSame(200, $this->passkeyLogin($this->client(), $desktopKey)['status']);

        // Single use.
        $this->assertSame(404, $this->client()->post('/api/invites/check', ['token' => $token])['status']);
        $this->assertNotNull(self::$db->value("SELECT id FROM audit_log WHERE event = 'device.added' AND user_id = ?", [$user['id']]));
    }

    public function testOnlyNewestLinkWorksAndLinksExpire(): void
    {
        [$c] = $this->signUp();
        $old = self::token($c->post('/api/account/device-link')['json']['link']);
        $new = self::token($c->post('/api/account/device-link')['json']['link']);
        $this->assertSame(404, $this->client()->post('/api/invites/check', ['token' => $old])['status']);
        $this->assertSame(200, $this->client()->post('/api/invites/check', ['token' => $new])['status']);

        self::$db->run("UPDATE invites SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE purpose = 'device'");
        $this->assertSame(404, $this->client()->post('/api/invites/check', ['token' => $new])['status']);
    }

    public function testNeedsRecentSignInAndIsHiddenFromAdmins(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        $admin->post('/api/account/device-link');
        $this->assertSame([], $admin->get('/api/admin/invites')['json']['invites'], 'device links are private');

        self::$db->run('UPDATE sessions SET auth_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $this->assertSame('reauth_required', $admin->post('/api/account/device-link')['json']['error']);
        $this->assertSame(401, $this->client()->post('/api/account/device-link')['status']);
    }
}
