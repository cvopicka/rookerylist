<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Security\Crypto;
use Rookery\Security\Totp;

final class AuthFlowTest extends IntegrationTestCase
{
    public function testSessionIssuesCsrfTokenAndCookie(): void
    {
        $c = $this->client();
        $this->assertNotNull($c->csrf);
        $this->assertArrayHasKey('rookery', $c->cookies);
        $this->assertFalse($c->get('/api/session')['json']['authenticated']);
    }

    public function testCrossOriginAndMissingCsrfAreRejected(): void
    {
        $c = $this->client();
        $c->origin = 'https://evil.example';
        $this->assertSame('bad_origin', $c->post('/api/auth/passkey/options')['json']['error']);

        $c = $this->client();
        $c->csrf = 'wrong';
        $this->assertSame('bad_csrf', $c->post('/api/auth/passkey/options')['json']['error']);
    }

    public function testSignUpWithInviteAndPasskeyThenSignInAgain(): void
    {
        [$c, $auth, $user] = $this->signUp('Pat@Example.com', admin: true);
        $this->assertSame('pat@example.com', $user['email']);
        $this->assertTrue($user['isAdmin']);
        $this->assertTrue($c->get('/api/session')['json']['authenticated']);

        // Fresh browser, sign in with the same passkey (discoverable, no email typed).
        $c2 = $this->client();
        $res = $this->passkeyLogin($c2, $auth);
        $this->assertSame(200, $res['status'], json_encode($res['json']) ?: '');
        $this->assertSame($user['id'], $res['json']['user']['id']);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM webauthn_credentials WHERE last_used_at IS NOT NULL'));
    }

    public function testInviteIsSingleUse(): void
    {
        $token = $this->createInvite();
        $c = $this->client();
        $opts = $c->post('/api/invites/options', ['token' => $token, 'email' => 'a@example.com', 'displayName' => 'A']);
        $c->post('/api/invites/complete', ['token' => $token, 'credential' => $this->authenticator()->create($opts['json']['publicKey'])]);

        $again = $this->client()->post('/api/invites/check', ['token' => $token]);
        $this->assertSame(404, $again['status']);
        $this->assertSame('invite_invalid', $again['json']['error']);
    }

    public function testPasskeyFromWrongOriginIsRejected(): void
    {
        $token = $this->createInvite();
        $c = $this->client();
        $opts = $c->post('/api/invites/options', ['token' => $token, 'email' => 'a@example.com', 'displayName' => 'A']);
        $cred = $this->authenticator()->create($opts['json']['publicKey'], 'http://localhost.evil.example:8088');
        $res = $c->post('/api/invites/complete', ['token' => $token, 'credential' => $cred]);
        $this->assertSame(400, $res['status']);
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM users'));
    }

    public function testTamperedSignatureAndReusedChallengeFail(): void
    {
        [, $auth] = $this->signUp();
        $c = $this->client();
        $opts = $c->post('/api/auth/passkey/options');
        $cred = $auth->get($opts['json']['publicKey']);
        $sig = Crypto::b64urlDecode($cred['response']['signature']);
        $sig[10] = chr(ord($sig[10]) ^ 0xff);
        $cred['response']['signature'] = Crypto::b64url($sig);
        $this->assertSame(403, $c->post('/api/auth/passkey/verify', ['credential' => $cred])['status']);

        // Challenge was consumed by the failed attempt: a valid response to it must also fail now.
        $res = $c->post('/api/auth/passkey/verify', ['credential' => $auth->get($opts['json']['publicKey'])]);
        $this->assertSame('challenge_expired', $res['json']['error']);
    }

    public function testUnknownPasskeyRejected(): void
    {
        $this->signUp();
        $res = $this->passkeyLogin($this->client(), $this->authenticator());
        $this->assertSame('passkey_unknown', $res['json']['error']);
    }

    public function testPasswordRequiresAuthenticatorCodeAndBlocksReplay(): void
    {
        [$c] = $this->signUp('pw@example.com');
        // Password cannot be set before TOTP.
        $this->assertSame('totp_required', $c->call('PUT', '/api/account/password', ['password' => 'a long enough passphrase'])['json']['error']);

        $setup = $c->post('/api/account/totp/setup');
        $this->assertSame(200, $setup['status']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $setup['json']['qr']);
        $secret = self::base32Decode(str_replace(' ', '', $setup['json']['secret']));
        $enable = $c->post('/api/account/totp/enable', ['code' => Totp::code($secret, intdiv(time(), 30))]);
        $this->assertSame(200, $enable['status'], json_encode($enable['json']) ?: '');
        $this->assertCount(10, $enable['json']['recoveryCodes']);
        $this->assertSame(200, $c->call('PUT', '/api/account/password', ['password' => 'a long enough passphrase'])['status']);

        // Wrong password
        $b = $this->client();
        $this->assertSame(401, $b->post('/api/auth/password', ['email' => 'pw@example.com', 'password' => 'not the passphrase'])['status']);
        // Right password -> still not signed in until the code is given
        $step1 = $b->post('/api/auth/password', ['email' => 'PW@example.com', 'password' => 'a long enough passphrase']);
        $this->assertSame('second_factor_required', $step1['json']['status']);
        $this->assertFalse($b->get('/api/session')['json']['authenticated']);
        $this->assertSame(401, $b->post('/api/auth/second-factor', ['code' => '000000'])['status']);

        // The code used to enable TOTP was this step: it must not be accepted again (replay).
        // Use the next step instead (allowed by the +1 drift window).
        $next = Totp::code($secret, intdiv(time(), 30) + 1);
        $ok = $b->post('/api/auth/second-factor', ['code' => $next]);
        $this->assertSame(200, $ok['status'], json_encode($ok['json']) ?: '');

        // Same code in another browser is a replay
        $d = $this->client();
        $d->post('/api/auth/password', ['email' => 'pw@example.com', 'password' => 'a long enough passphrase']);
        $this->assertSame(401, $d->post('/api/auth/second-factor', ['code' => $next])['status']);

        // ...but a recovery code works, exactly once.
        $code = $enable['json']['recoveryCodes'][0];
        $this->assertSame(200, $d->post('/api/auth/second-factor', ['code' => strtolower($code)])['status']);
        $e = $this->client();
        $e->post('/api/auth/password', ['email' => 'pw@example.com', 'password' => 'a long enough passphrase']);
        $this->assertSame(401, $e->post('/api/auth/second-factor', ['code' => $code])['status']);
    }

    public function testPasswordLoginIsRateLimitedPerEmail(): void
    {
        $this->signUp('rl@example.com');
        $statuses = [];
        for ($i = 0; $i < 11; $i++) {
            $statuses[] = $this->client()->post('/api/auth/password', ['email' => 'rl@example.com', 'password' => 'wrong password ' . $i])['status'];
        }
        $this->assertSame(401, $statuses[0]);
        $this->assertSame(429, end($statuses));
    }

    public function testAuthorizationBoundaries(): void
    {
        $anon = $this->client();
        $this->assertSame(401, $anon->get('/api/account')['status']);
        $this->assertSame(401, $anon->get('/api/admin/users')['status']);

        [$user] = $this->signUp('user@example.com');
        $this->assertSame(403, $user->get('/api/admin/users')['status']);
        $this->assertSame(403, $user->post('/api/invites', ['note' => 'x'])['status']);

        [$admin] = $this->signUp('admin@example.com', admin: true);
        $this->assertSame(2, count($admin->get('/api/admin/users')['json']['users']));
        $link = $admin->post('/api/invites', ['note' => 'Mom', 'days' => 3]);
        $this->assertSame(201, $link['status']);
        $this->assertMatchesRegularExpression('~^http://localhost:8088/#/join/[A-Za-z0-9_-]{43}$~', $link['json']['link']);
    }

    public function testCannotRemoveLastPasskeyAndReauthIsEnforced(): void
    {
        [$c] = $this->signUp();
        $pk = $c->get('/api/account')['json']['passkeys'][0];
        $this->assertSame('last_credential', $c->call('DELETE', "/api/account/passkeys/{$pk['id']}")['json']['error']);

        self::$db->run('UPDATE sessions SET auth_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $this->assertSame('reauth_required', $c->post('/api/account/recovery-codes')['json']['error']);
    }

    public function testRecoveryLinkAddsPasskeyAndSignsOutOldSessions(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [$victim, , $vUser] = $this->signUp('lost@example.com');
        $link = $admin->post("/api/admin/users/{$vUser['id']}/recovery-link");
        $token = substr($link['json']['link'], strrpos($link['json']['link'], '/') + 1);

        $newPhone = $this->authenticator();
        $c = $this->client();
        $this->assertSame('recovery', $c->post('/api/invites/check', ['token' => $token])['json']['purpose']);
        $opts = $c->post('/api/invites/options', ['token' => $token]);
        $done = $c->post('/api/invites/complete', ['token' => $token, 'credential' => $newPhone->create($opts['json']['publicKey'])]);
        $this->assertSame($vUser['id'], $done['json']['user']['id']);

        $this->assertSame(401, $victim->get('/api/account')['status'], 'old session must be revoked');
        $this->assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?', [$vUser['id']]));
        $this->assertSame(200, $this->passkeyLogin($this->client(), $newPhone)['status']);
    }

    public function testDisabledUserIsLockedOut(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        [$u, $auth, $user] = $this->signUp('bye@example.com');
        $this->assertSame(204, $admin->post("/api/admin/users/{$user['id']}/disable")['status']);
        $this->assertSame(401, $u->get('/api/account')['status']);
        $this->assertSame(403, $this->passkeyLogin($this->client(), $auth)['status']);
    }

    public function testLogoutEndsSession(): void
    {
        [$c] = $this->signUp();
        $this->assertSame(204, $c->post('/api/auth/logout')['status']);
        $this->assertSame(401, $c->get('/api/account')['status']);
    }

    public function testSessionTokensAreStoredHashed(): void
    {
        [$c] = $this->signUp();
        $raw = $c->cookies['rookery'];
        $this->assertNull(self::$db->value('SELECT id FROM sessions WHERE token_hash = ?', [$raw]));
        $this->assertNotNull(self::$db->value('SELECT id FROM sessions WHERE token_hash = ?', [hash('sha256', $raw, true)]));
    }

    private static function base32Decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($b32) as $ch) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $ch)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }
        return $out;
    }
}
