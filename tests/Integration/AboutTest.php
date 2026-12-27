<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

/** The admin-only About card, and Settings → About RookeryList with the in-app guide (v0.6.7). */
final class AboutTest extends IntegrationTestCase
{
    public function testAdminOnlyAboutCard(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        $a = $admin->get('/api/admin/about')['json'];
        $this->assertSame('development', $a['version'], 'no VERSION file outside a deploy build');
        $this->assertSame(PHP_VERSION, $a['php']);
        $this->assertNotSame('', $a['mysql']);
        $this->assertMatchesRegularExpression('/^\d{3}_/', $a['schema']);

        [$member] = $this->signUp('member@example.com');
        $this->assertSame(403, $member->get('/api/admin/about')['status']);
        $this->assertSame(401, $this->client()->get('/api/admin/about')['status']);
    }

    public function testVersionAndCreditsAreForSignedInPeopleOnly(): void
    {
        $anon = $this->client();
        $this->assertNull($anon->get('/api/session')['json']['version']);   // versions help attackers
        $this->assertSame(401, $anon->get('/api/about')['status']);
        $this->assertSame(401, $anon->get('/api/guide')['status']);

        [$me] = $this->signUp('me@example.com');
        $this->assertSame('development', $me->get('/api/session')['json']['version']);
        $about = $me->get('/api/about')['json'];
        $this->assertSame('development', $about['version']);
        $names = array_column($about['credits'], 'license', 'name');
        $this->assertSame('MIT', $names['lbuchs/webauthn']);
        $this->assertArrayNotHasKey('phpunit/phpunit', $names);           // tools for building it are not credited
        $this->assertArrayNotHasKey('php', $about);                       // server details stay on the Admin page
        $this->assertArrayNotHasKey('mysql', $about);
    }

    public function testTheGuideLeavesOutTheAdministratorPartForMembers(): void
    {
        [$member] = $this->signUp('member@example.com');
        [$admin] = $this->signUp('admin@example.com', true);
        $forMember = $member->get('/api/guide')['json']['text'];
        $forAdmin = $admin->get('/api/guide')['json']['text'];
        $this->assertStringContainsString('## 1. Joining for the first time', $forMember);
        $this->assertStringContainsString('## Questions people ask', $forMember);
        $this->assertStringNotContainsString('For the administrator', $forMember);
        $this->assertStringNotContainsString('recovery-link YOUR-EMAIL', $forMember);
        $this->assertStringContainsString('## 8. For the administrator', $forAdmin);
        $this->assertStringContainsString('recovery-link YOUR-EMAIL', $forAdmin);
    }
}
