<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

final class SafetyTest extends IntegrationTestCase
{
    private function codes(\Rookery\Tests\Support\Client $c): array
    {
        return array_column($c->get('/api/account/safety')['json']['warnings'], 'code');
    }

    public function testOneDeviceAndRecoveryCodeWarnings(): void
    {
        [$c, , $user] = $this->signUp();
        $this->assertContains('one_device', $this->codes($c));

        // A second passkey (another device) clears the one-device warning.
        self::$db->run("INSERT INTO webauthn_credentials (user_id, credential_id, public_key_pem, sign_count, name)
                        SELECT user_id, RANDOM_BYTES(32), public_key_pem, 0, 'Laptop' FROM webauthn_credentials WHERE user_id = ? LIMIT 1", [$user['id']]);
        $this->assertNotContains('one_device', $this->codes($c));

        // No authenticator app: recovery codes would be useless, so no nagging about them.
        $this->assertNotContains('recovery_codes', $this->codes($c));
        self::$db->run('UPDATE users SET totp_enabled_at = UTC_TIMESTAMP() WHERE id = ?', [$user['id']]);
        $this->assertContains('recovery_codes', $this->codes($c));

        // With an authenticator app: few or no recovery codes left.
        $this->assertSame(200, $c->post('/api/account/recovery-codes')['status'], 'needs no re-auth right after sign-up');
        $this->assertNotContains('recovery_codes', $this->codes($c));
        $left = (int) self::$db->value('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
        self::$db->run('UPDATE recovery_codes SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL LIMIT ' . ($left - 2), [$user['id']]);
        $w = array_column($c->get('/api/account/safety')['json']['warnings'], 'message', 'code');
        $this->assertStringContainsString('only 2 recovery codes', $w['recovery_codes']);
        self::$db->run('UPDATE recovery_codes SET used_at = UTC_TIMESTAMP() WHERE user_id = ?', [$user['id']]);
        $w = array_column($c->get('/api/account/safety')['json']['warnings'], 'message', 'code');
        $this->assertStringContainsString('no recovery codes', $w['recovery_codes']);
        $this->assertNotContains('only_admin', $this->codes($c), 'members get no admin warning');
    }

    public function testOnlyAdministratorWarning(): void
    {
        [$admin] = $this->signUp('admin@example.com', admin: true);
        $this->assertContains('only_admin', $this->codes($admin));
        // A second active administrator clears it; a disabled one does not count.
        [, , $other] = $this->signUp('second@example.com');
        self::$db->run('UPDATE users SET is_admin = 1, disabled_at = UTC_TIMESTAMP() WHERE id = ?', [$other['id']]);
        $this->assertContains('only_admin', $this->codes($admin));
        self::$db->run('UPDATE users SET disabled_at = NULL WHERE id = ?', [$other['id']]);
        $this->assertNotContains('only_admin', $this->codes($admin));
        $this->assertSame(401, $this->client()->get('/api/account/safety')['status']);
    }
}
