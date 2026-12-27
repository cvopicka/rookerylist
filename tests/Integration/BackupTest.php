<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

use Rookery\Cli\Backup;

/** `php bin/rookery backup` (v0.6): a backup must load back to exactly the same data. */
final class BackupTest extends IntegrationTestCase
{
    /** @return array<string, string> table => checksum */
    private function checksums(): array
    {
        $out = [];
        foreach (self::$db->all("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $t) {
            $name = (string) array_values($t)[0];
            $out[$name] = (string) self::$db->one("CHECKSUM TABLE `$name`")['Checksum'];
        }
        ksort($out);
        return $out;
    }

    public function testABackupRestoresToExactlyTheSameData(): void
    {
        [$ana] = $this->signUp('ana@example.com');
        self::$db->run('UPDATE users SET display_name = ?', ['Ana "the penguin" O\'Neil']);
        $list = $ana->post('/api/lists', ['name' => '🐧 Groceries; "quoted"'])['json']['list']['id'];
        $id = $ana->post("/api/lists/$list/items", ['title' => "Jalapeño\\n0x41 ' \" ; -- end"])['json']['item']['id'];
        $ana->call('PATCH', "/api/items/$id", ['notes' => "line 1\nline 2 \u{1F600}", 'completed' => true, 'dueDate' => '2026-12-01']);
        $ana->post("/api/lists/$list/share"); // a BINARY(32) token hash

        $before = $this->checksums();
        $dir = sys_get_temp_dir() . '/rookery-backup-test-' . bin2hex(random_bytes(4));
        $file = Backup::run(self::$config->get('db'), $dir, 7, 0);
        $this->assertNotNull($file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));

        // Damage the data, then load the backup back in (as phpMyAdmin or the mysql command would).
        self::$db->run('DELETE FROM list_items');
        self::$db->run("UPDATE users SET display_name = 'changed'");
        $this->assertNotSame($before, $this->checksums());
        $sql = (string) gzdecode((string) file_get_contents($file));
        foreach (preg_split('/;\n/', $sql) ?: [] as $stmt) {
            $stmt = trim(preg_replace('/^--.*$/m', '', $stmt) ?? '');
            if ($stmt !== '') {
                self::$db->pdo()->exec($stmt);
            }
        }
        $this->assertSame($before, $this->checksums());

        // Keeps the newest N; a second run within 2 hours is skipped unless forced.
        $this->assertNull(Backup::run(self::$config->get('db'), $dir, 7));
        Backup::run(self::$config->get('db'), $dir, 1, 0);
        $this->assertCount(1, Backup::existing($dir));
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);
    }
}
