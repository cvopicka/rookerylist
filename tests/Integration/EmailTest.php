<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

final class EmailTest extends IntegrationTestCase
{
    public function testLockedInviteForcesItsEmail(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        $r = $admin->post('/api/invites', ['note' => 'Mom', 'email' => ' Mom@Example.com ']);
        $this->assertSame(201, $r['status']);
        $token = substr($r['json']['link'], strrpos($r['json']['link'], '/') + 1);

        $c = $this->client();
        $this->assertSame('mom@example.com', $c->post('/api/invites/check', ['token' => $token])['json']['email']);
        // A tampered browser sending another address still gets the locked one.
        $opts = $c->post('/api/invites/options', ['token' => $token, 'email' => 'someone-else@example.com', 'displayName' => 'Mom']);
        $done = $c->post('/api/invites/complete', ['token' => $token, 'credential' => $this->authenticator()->create($opts['json']['publicKey'])]);
        $this->assertSame('mom@example.com', $done['json']['user']['email']);
        $this->assertNull(self::$db->value("SELECT id FROM users WHERE email = 'someone-else@example.com'"));
    }

    public function testUnlockedInviteStillAcceptsAnyAddress(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        $link = $admin->post('/api/invites', ['note' => 'anyone'])['json']['link'];
        $token = substr($link, strrpos($link, '/') + 1);
        $c = $this->client();
        $this->assertNull($c->post('/api/invites/check', ['token' => $token])['json']['email']);
        $opts = $c->post('/api/invites/options', ['token' => $token, 'email' => 'free@example.com', 'displayName' => 'F']);
        $done = $c->post('/api/invites/complete', ['token' => $token, 'credential' => $this->authenticator()->create($opts['json']['publicKey'])]);
        $this->assertSame('free@example.com', $done['json']['user']['email']);
    }

    public function testCannotLockInviteToExistingAccountOrBadAddress(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        $this->assertSame('email_taken', $admin->post('/api/invites', ['email' => 'ADMIN@example.com'])['json']['error']);
        $this->assertSame('invalid_email', $admin->post('/api/invites', ['email' => 'not-an-email'])['json']['error']);
    }

    public function testChangeOwnEmail(): void
    {
        [$c, , $user] = $this->signUp('old@example.com');
        $this->signUp('taken@example.com');

        $r = $c->call('PUT', '/api/account/email', ['email' => 'New@Example.com']);
        $this->assertSame(200, $r['status'], json_encode($r['json']) ?: '');
        $this->assertSame('new@example.com', $r['json']['user']['email']);
        $this->assertSame('email_taken', $c->call('PUT', '/api/account/email', ['email' => 'taken@example.com'])['json']['error']);
        $this->assertSame('invalid_email', $c->call('PUT', '/api/account/email', ['email' => 'nope'])['json']['error']);

        $log = self::$db->one("SELECT detail FROM audit_log WHERE event = 'email.changed' AND user_id = ?", [$user['id']]);
        $this->assertEquals(['from' => 'old@example.com', 'to' => 'new@example.com'], json_decode((string) $log['detail'], true));

        // Needs a recent sign-in, like other sensitive changes.
        self::$db->run('UPDATE sessions SET auth_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $this->assertSame('reauth_required', $c->call('PUT', '/api/account/email', ['email' => 'later@example.com'])['json']['error']);
    }
}
