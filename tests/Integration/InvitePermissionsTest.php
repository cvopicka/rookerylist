<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Tests\Support\Client;

final class InvitePermissionsTest extends IntegrationTestCase
{
    private static function token(string $link): string
    {
        return substr($link, strrpos($link, '/') + 1);
    }

    /** Redeem a sign-up link as a brand-new person. */
    private function redeem(string $link, string $email): array
    {
        $c = $this->client();
        $token = self::token($link);
        $opts = $c->post('/api/invites/options', ['token' => $token, 'email' => $email, 'displayName' => 'New']);
        return $c->post('/api/invites/complete', ['token' => $token, 'credential' => $this->authenticator()->create($opts['json']['publicKey'])]);
    }

    /** @return array{Client, Client, array<string, mixed>} admin client, member client, member user */
    private function adminAndMember(): array
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [$member, , $user] = $this->signUp('member@example.com');
        return [$admin, $member, $user];
    }

    public function testMembersCannotInviteByDefault(): void
    {
        [, $member, $user] = $this->adminAndMember();
        $this->assertFalse($user['canInvite']);
        $res = $member->post('/api/invites', ['note' => 'friend']);
        $this->assertSame(403, $res['status']);
        $this->assertSame('invite_not_allowed', $res['json']['error']);
    }

    public function testGrantedMemberCanInviteWithinCapButNeverAdmins(): void
    {
        [$admin, $member, $user] = $this->adminAndMember();
        $grant = $admin->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => true]);
        $this->assertSame(200, $grant['status'], json_encode($grant['json']) ?: '');
        $this->assertTrue($member->get('/api/session')['json']['user']['canInvite']);

        $this->assertSame('invite_not_allowed', $member->post('/api/invites', ['makeAdmin' => true])['json']['error']);

        $links = [];
        for ($i = 0; $i < 3; $i++) {
            $r = $member->post('/api/invites', ['note' => "friend $i"]);
            $this->assertSame(201, $r['status']);
            $links[] = $r['json']['link'];
        }
        $this->assertSame('invite_cap_reached', $member->post('/api/invites', ['note' => 'one too many'])['json']['error']);

        $mine = $member->get('/api/invites/mine')['json'];
        $this->assertSame(3, $mine['cap']);
        $this->assertCount(3, $mine['invites']);

        // Using one frees a slot, and the new account records who invited it.
        $done = $this->redeem($links[0], 'friend@example.com');
        $this->assertSame(200, $done['status']);
        $this->assertFalse($done['json']['user']['isAdmin']);
        $this->assertSame($user['id'], (int) self::$db->value('SELECT invited_by FROM users WHERE email = ?', ['friend@example.com']));
        $this->assertSame(201, $member->post('/api/invites', ['note' => 'slot freed'])['status']);

        $people = $admin->get('/api/admin/users')['json']['users'];
        $friend = array_values(array_filter($people, fn ($p) => $p['email'] === 'friend@example.com'))[0];
        $this->assertSame('Pat', $friend['invitedBy']);
    }

    public function testAdminInviteCanPreGrantInviteRightsButMembersCannot(): void
    {
        [$admin, $member, $user] = $this->adminAndMember();
        $link = $admin->post('/api/invites', ['note' => 'helper', 'grantCanInvite' => true])['json']['link'];
        $done = $this->redeem($link, 'helper@example.com');
        $this->assertTrue($done['json']['user']['canInvite']);
        $this->assertFalse($done['json']['user']['isAdmin']);

        $admin->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => true]);
        $this->assertSame('invite_not_allowed', $member->post('/api/invites', ['grantCanInvite' => true])['json']['error']);
        $plain = $this->redeem($member->post('/api/invites', [])['json']['link'], 'plain@example.com');
        $this->assertFalse($plain['json']['user']['canInvite']);
    }

    public function testAdminsAreNotCapped(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(201, $admin->post('/api/invites', ['note' => "n$i"])['status']);
        }
        $this->assertNull($admin->get('/api/invites/mine')['json']['cap']);
    }

    public function testRemovingPermissionCancelsOpenInvites(): void
    {
        [$admin, $member, $user] = $this->adminAndMember();
        $admin->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => true]);
        $link = $member->post('/api/invites', ['note' => 'x'])['json']['link'];

        $off = $admin->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => false]);
        $this->assertSame(1, $off['json']['invitesCancelled']);
        $this->assertSame(404, $this->client()->post('/api/invites/check', ['token' => self::token($link)])['status']);
        $this->assertSame(403, $member->post('/api/invites', [])['status']);
    }

    public function testDisablingMemberCancelsTheirInvites(): void
    {
        [$admin, $member, $user] = $this->adminAndMember();
        $admin->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => true]);
        $link = $member->post('/api/invites', ['note' => 'x'])['json']['link'];
        $admin->post("/api/admin/users/{$user['id']}/disable");
        $this->assertSame(404, $this->client()->post('/api/invites/check', ['token' => self::token($link)])['status']);
    }

    public function testOnlyAdminsChangePermissionsAndNotTheirOwn(): void
    {
        [$admin, $member, $user] = $this->adminAndMember();
        $adminId = $admin->get('/api/session')['json']['user']['id'];
        $this->assertSame(403, $member->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => true])['status']);
        $this->assertSame(400, $admin->post("/api/admin/users/$adminId/permissions", ['isAdmin' => false])['status']);

        $promote = $admin->post("/api/admin/users/{$user['id']}/permissions", ['isAdmin' => true]);
        $this->assertTrue($promote['json']['user']['isAdmin']);
        $this->assertTrue($promote['json']['user']['canInvite']);
    }

    public function testMembersOnlySeeAndCancelTheirOwnInvites(): void
    {
        [$admin, $member, $user] = $this->adminAndMember();
        $admin->post("/api/admin/users/{$user['id']}/permissions", ['canInvite' => true]);
        $admin->post('/api/invites', ['note' => 'admins invite']);
        $member->post('/api/invites', ['note' => 'members invite']);

        $mine = $member->get('/api/invites/mine')['json']['invites'];
        $this->assertCount(1, $mine);
        $this->assertSame('members invite', $mine[0]['note']);

        $adminInviteId = (int) self::$db->value("SELECT id FROM invites WHERE note = 'admins invite'");
        $this->assertSame(404, $member->call('DELETE', "/api/invites/mine/$adminInviteId")['status']);
        $this->assertSame(204, $member->call('DELETE', "/api/invites/mine/{$mine[0]['id']}")['status']);

        // Admin sees every open link, with who created it.
        $all = $admin->get('/api/admin/invites')['json']['invites'];
        $this->assertSame(['admins invite'], array_column($all, 'note'));
        $this->assertSame('Pat', $all[0]['createdBy']);
    }
}
