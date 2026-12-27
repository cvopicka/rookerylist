<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;
use Rookery\Tests\Support\SoftAuthenticator;

/** An administrator can help someone back in, but never quietly (v0.6.9). */
final class RecoveryAlertsTest extends IntegrationTestCase
{
    /** @return array{0: Client, 1: SoftAuthenticator} the person's own phone, signed in again after the recovery */
    private function recoverWithNewPasskey(Client $admin, int $userId, SoftAuthenticator $oldPhone): array
    {
        $link = $admin->post("/api/admin/users/$userId/recovery-link")['json']['link'];
        $token = substr($link, strrpos($link, '/') + 1);
        $newPhone = $this->authenticator();
        $c = $this->client();
        $opts = $c->post('/api/invites/options', ['token' => $token]);
        $done = $c->post('/api/invites/complete', ['token' => $token, 'credential' => $newPhone->create($opts['json']['publicKey']), 'passkeyName' => 'Stranger']);
        $this->assertSame(200, $done['status']);
        $owner = $this->client();
        $this->assertSame(200, $this->passkeyLogin($owner, $oldPhone)['status']);
        return [$owner, $c];
    }

    public function testTheOwnerSeesAnUnusedLinkAndCanCancelIt(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [$me, , $user] = $this->signUp('me@example.com');
        $this->assertSame([], $me->get('/api/account/safety')['json']['recovery']['links']);

        $admin->post("/api/admin/users/{$user['id']}/recovery-link");
        $links = $me->get('/api/account/safety')['json']['recovery']['links'];
        $this->assertCount(1, $links);
        $this->assertSame('Pat', $links[0]['madeBy']);   // the admin's display name

        $this->assertSame(204, $me->call('DELETE', "/api/account/recovery-links/{$links[0]['id']}")['status']);
        $this->assertSame([], $me->get('/api/account/safety')['json']['recovery']['links']);
        $this->assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM invites WHERE purpose = 'recovery'"));

        $activity = $me->get('/api/account')['json']['activity'];
        $this->assertSame('Pat', array_column($activity, 'by', 'event')['recovery_link.created'], 'activity names the admin who made it');
        $this->assertContains('recovery_link.canceled', array_column($activity, 'event'));
    }

    public function testNobodyElseCanCancelSomeoneElsesLink(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [, , $user] = $this->signUp('me@example.com');
        [$other] = $this->signUp('other@example.com');
        $admin->post("/api/admin/users/{$user['id']}/recovery-link");
        $id = (int) self::$db->value("SELECT id FROM invites WHERE purpose = 'recovery'");
        $this->assertSame(404, $other->call('DELETE', "/api/account/recovery-links/$id")['status']);
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM invites WHERE purpose = 'recovery'"));
    }

    public function testTheOwnersOtherDeviceAsksAndCanRemoveThePasskey(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [, $oldPhone, $user] = $this->signUp('me@example.com');
        [$owner, $stranger] = $this->recoverWithNewPasskey($admin, (int) $user['id'], $oldPhone);

        // The device the link made only gets told; it cannot answer for the others.
        $theirs = $stranger->get('/api/account/safety')['json']['recovery']['alerts'];
        $this->assertCount(1, $theirs);
        $this->assertTrue($theirs[0]['mine']);
        $this->assertSame(204, $stranger->post("/api/account/recovery-alerts/{$theirs[0]['id']}/ok")['status']);
        $this->assertSame(400, $stranger->post("/api/account/recovery-alerts/{$theirs[0]['id']}/remove")['status']);

        $mine = $owner->get('/api/account/safety')['json']['recovery']['alerts'];
        $this->assertCount(1, $mine, 'the stranger saying OK does not hide it from the owner');
        $this->assertFalse($mine[0]['mine']);
        $this->assertSame('Stranger', $mine[0]['passkeyName']);
        $this->assertSame('Pat', $mine[0]['madeBy']);

        $this->assertSame(200, $owner->post("/api/account/recovery-alerts/{$mine[0]['id']}/remove")['status']);
        $this->assertSame(401, $stranger->get('/api/account')['status'], 'the stranger is signed out');
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?', [$user['id']]));
        $this->assertSame([], $owner->get('/api/account/safety')['json']['recovery']['alerts']);
        $this->assertSame(200, $owner->get('/api/account')['status'], 'the owner stays signed in');
    }

    public function testYesThatWasMeAnswersForThatDeviceOnly(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [, $oldPhone, $user] = $this->signUp('me@example.com');
        [$owner] = $this->recoverWithNewPasskey($admin, (int) $user['id'], $oldPhone);
        $id = $owner->get('/api/account/safety')['json']['recovery']['alerts'][0]['id'];
        $this->assertSame(204, $owner->post("/api/account/recovery-alerts/$id/ok")['status']);
        $this->assertSame([], $owner->get('/api/account/safety')['json']['recovery']['alerts']);
        $again = $this->client();
        $this->passkeyLogin($again, $oldPhone);
        $this->assertSame([], $again->get('/api/account/safety')['json']['recovery']['alerts'], 'same passkey, already answered');

        // Someone else cannot answer for this account.
        [$other] = $this->signUp('other@example.com');
        $this->assertSame(404, $other->post("/api/account/recovery-alerts/$id/ok")['status']);
    }

    public function testALinkFromTheServerTerminalSaysSo(): void
    {
        [$me, , $user] = $this->signUp('me@example.com');
        self::$db->run("INSERT INTO invites (token_hash, purpose, target_user_id, note, expires_at) VALUES (?, 'recovery', ?, 'CLI', UTC_TIMESTAMP() + INTERVAL 1 DAY)",
            [random_bytes(32), $user['id']]);
        $this->assertSame('an administrator (from the server)', $me->get('/api/account/safety')['json']['recovery']['links'][0]['madeBy']);
    }
}
