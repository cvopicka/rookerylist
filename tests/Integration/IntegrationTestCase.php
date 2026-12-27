<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Rookery\Config;
use Rookery\Db;
use Rookery\Migrator;
use Rookery\Tests\Support\Client;
use Rookery\Tests\Support\SoftAuthenticator;

/**
 * Runs against a real, disposable MySQL database given by ROOKERY_TEST_DSN /
 * ROOKERY_TEST_DB_USER / ROOKERY_TEST_DB_PASSWORD. ALL TABLES IN IT ARE DROPPED.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected static Db $db;
    protected static Config $config;
    private static bool $migrated = false;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('ROOKERY_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('ROOKERY_TEST_DSN not set; integration tests need a throwaway MySQL database.');
        }
        self::$config = new Config([
            'app_url' => 'http://localhost:8088',
            'app_name' => 'RookeryList Test',
            'rp_id' => 'localhost',
            'app_key' => base64_encode(str_repeat("\x42", 32)),
            'db' => ['dsn' => $dsn, 'user' => getenv('ROOKERY_TEST_DB_USER') ?: 'root', 'password' => getenv('ROOKERY_TEST_DB_PASSWORD') ?: ''],
            'debug' => true,
            'upload_dir' => self::uploadDir(),
            'housekeeping_one_in' => 0,   // no random cleanup in the middle of a test (it once removed what a test checked)
        ]);
        self::$db = new Db(self::$config->get('db'));
        if (!self::$migrated) {
            $pdo = self::$db->pdo();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $t) {
                $pdo->exec("DROP TABLE `$t`");
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            (new Migrator(self::$db, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::$migrated = true;
        }
    }

    protected function setUp(): void
    {
        $pdo = self::$db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            if ($t !== 'schema_migrations') {
                $pdo->exec("TRUNCATE TABLE `$t`");
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    public static function uploadDir(): string
    {
        $dir = sys_get_temp_dir() . '/rookery-test-uploads';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        return $dir;
    }

    protected function client(?string $ip = null): Client
    {
        return (new Client(self::$config, self::$db, $ip))->start();
    }

    protected function authenticator(): SoftAuthenticator
    {
        return new SoftAuthenticator('localhost', self::$config->origin());
    }

    protected function createInvite(bool $admin = false): string
    {
        $inv = (new \Rookery\Auth\Invites(self::$db, self::$config))->create('signup', null, 'test', $admin, null, 3600);
        return $inv['token'];
    }

    /** Sign up a new user through the real invite + passkey flow. */
    protected function signUp(string $email = 'pat@example.com', bool $admin = false, ?SoftAuthenticator $auth = null, bool $unlock = true): array
    {
        $auth ??= $this->authenticator();
        $c = $this->client();
        $token = $this->createInvite($admin);
        $opts = $c->post('/api/invites/options', ['token' => $token, 'email' => $email, 'displayName' => 'Pat']);
        $this->assertSame(200, $opts['status'], json_encode($opts['json']) ?: '');
        $done = $c->post('/api/invites/complete', ['token' => $token, 'credential' => $auth->create($opts['json']['publicKey']), 'passkeyName' => 'Phone']);
        $this->assertSame(200, $done['status'], json_encode($done['json']) ?: '');
        if ($admin && $unlock) {
            $this->unlockAdmin($c, $auth);
        }
        return [$c, $auth, $done['json']['user']];
    }

    /** Unlock admin mode with the admin's passkey. */
    protected function unlockAdmin(\Rookery\Tests\Support\Client $c, SoftAuthenticator $auth): array
    {
        $opts = $c->post('/api/admin/unlock/options');
        $res = $c->post('/api/admin/unlock', ['credential' => $auth->get($opts['json']['publicKey'])]);
        $this->assertSame(200, $res['status'], json_encode($res['json']) ?: '');
        return $res;
    }

    protected function passkeyLogin(\Rookery\Tests\Support\Client $c, SoftAuthenticator $auth): array
    {
        $opts = $c->post('/api/auth/passkey/options');
        return $c->post('/api/auth/passkey/verify', ['credential' => $auth->get($opts['json']['publicKey'])]);
    }
}
