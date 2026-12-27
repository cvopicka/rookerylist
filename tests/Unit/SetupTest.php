<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rookery\Cli\Setup;
use Rookery\Cli\WebFolder;

/** The checks behind `php bin/rookery setup`, and copying public files into a website folder. */
final class SetupTest extends TestCase
{
    public function testWebAddressIsCheckedAndTidied(): void
    {
        $this->assertSame(['https://lists.example.com', 'lists.example.com'], Setup::webAddress(' lists.example.com '));
        $this->assertSame(['https://lists.example.com', 'lists.example.com'], Setup::webAddress('https://Lists.Example.com/'));
        $this->assertSame(['https://lists.example.com:8443', 'lists.example.com'], Setup::webAddress('https://lists.example.com:8443'));
        $this->assertSame(['http://localhost:8088', 'localhost'], Setup::webAddress('http://localhost:8088'));
        $this->assertStringContainsString('https://', (string) Setup::webAddress('http://lists.example.com'));
        $this->assertStringContainsString('own address', (string) Setup::webAddress('https://example.com/lists'));
        $this->assertStringContainsString("isn't a full", (string) Setup::webAddress('lists'));
        $this->assertIsString(Setup::webAddress(''));
        $this->assertIsString(Setup::webAddress('https://user@lists.example.com'));
    }

    public function testDatabaseServerAnswers(): void
    {
        $this->assertSame('mysql:host=localhost;dbname=r;charset=utf8mb4', Setup::dsn('', 'r'));
        $this->assertSame('mysql:host=127.0.0.1;port=3307;dbname=r;charset=utf8mb4', Setup::dsn('127.0.0.1:3307', 'r'));
        $this->assertSame('mysql:unix_socket=/path/to/mysql.sock;dbname=r;charset=utf8mb4', Setup::dsn('/path/to/mysql.sock', 'r'));
    }

    public function testConfigFileKeepsAwkwardPasswordsExactly(): void
    {
        $pw = "p@ss\"w0rd'x;\\n\$HOME <?php";
        $file = tempnam(sys_get_temp_dir(), 'rkcfg');
        file_put_contents($file, Setup::configFile(['url' => 'https://l.example.com', 'host' => 'l.example.com',
            'dsn' => 'mysql:host=localhost;dbname=r', 'user' => 'u', 'password' => $pw, 'web_folder' => null]));
        $c = require $file;
        unlink($file);
        $this->assertSame($pw, $c['db']['password']);
        $this->assertSame('l.example.com', $c['rp_id']);
        $this->assertNull($c['web_folder']);
        $this->assertSame(32, strlen((string) base64_decode($c['app_key'], true)));
    }

    public function testPublishCopiesPublicFilesAndRefusesUnsafeFolders(): void
    {
        $root = sys_get_temp_dir() . '/rk-web-' . bin2hex(random_bytes(4));
        mkdir("$root/app/public/assets", 0777, true);
        mkdir("$root/site");
        file_put_contents("$root/app/public/index.php", '<?php echo "app";');
        file_put_contents("$root/app/public/assets/a.css", 'a');
        file_put_contents("$root/app/public/.htaccess", 'x');
        $this->assertSame(2, WebFolder::publish("$root/app", "$root/site", 'v1'));
        $this->assertFileExists("$root/site/assets/a.css");
        $this->assertFileExists("$root/site/.htaccess");
        $this->assertStringContainsString("require '" . realpath("$root/app") . "/public/index.php'", (string) file_get_contents("$root/site/index.php"));
        // A file the new version no longer has is removed; files the site had of its own are left alone.
        file_put_contents("$root/site/mine.txt", 'mine');
        unlink("$root/app/public/assets/a.css");
        WebFolder::publish("$root/app", "$root/site", 'v2');
        $this->assertFileDoesNotExist("$root/site/assets/a.css");
        $this->assertFileExists("$root/site/mine.txt");
        // The app inside the website folder would expose its private files: refused.
        mkdir("$root/site/app/public", 0777, true);
        file_put_contents("$root/site/app/public/index.php", '<?php');
        try {
            WebFolder::publish("$root/site/app", "$root/site", 'v1');
            $this->fail('should refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('inside the website folder', $e->getMessage());
        }
        exec('rm -rf ' . escapeshellarg($root));
    }

    public function testDatabaseVersions(): void
    {
        foreach (['8.0.36', '8.4.3', '9.1.0', '11.4.5-MariaDB', '11.4.14-MariaDB-ubu2404', '11.8.2-MariaDB-log', '12.0.1-MariaDB'] as $ok) {
            $this->assertNull(Setup::versionProblem($ok), $ok);
        }
        foreach (['5.7.44', '5.7.44-log', '10.11.19-MariaDB', '5.5.5-10.11.19-MariaDB', '10.3.32-MariaDB', '11.4.4-MariaDB'] as $bad) {
            $this->assertNotNull(Setup::versionProblem($bad), $bad);
        }
        $this->assertStringContainsString('MariaDB 11.4.5 or newer', (string) Setup::versionProblem('10.11.11-MariaDB'));
        $this->assertStringContainsString('MariaDB 10.11.11.', (string) Setup::versionProblem('10.11.11-MariaDB-0+deb12u1'));
    }
}
