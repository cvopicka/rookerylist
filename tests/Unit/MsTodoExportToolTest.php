<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * tools/ms-todo-export.php against a fake Microsoft (tests/fixtures/fake-graph.php on `php -S`):
 * a reply that never ends, a page that repeats and a next-page link elsewhere must each stop with a
 * problem noted, never hang or send the sign-in anywhere but Graph (a real run hung on 2026-11-28).
 */
final class MsTodoExportToolTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rookery-mstodo-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $env = ['FAKE_GRAPH_LOG' => self::$dir . '/requests.log', 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv();
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/fixtures/fake-graph.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        self::$server = $proc;
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::$port); $i++) {
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        exec('rm -rf ' . escapeshellarg(self::$dir));
    }

    /** @return array{int, string, array<string, mixed>|null, list<string>} exit code, output, export.json, request log */
    private function export(string $scenario, int $replySeconds = 300): array
    {
        $out = self::$dir . "/$scenario";
        mkdir($out, 0700);
        @unlink(self::$dir . '/requests.log');
        $base = 'http://127.0.0.1:' . self::$port . "/$scenario";
        $env = ['MSTODO_LOGIN_BASE' => "$base/consumers", 'MSTODO_GRAPH_BASE' => "$base/v1.0", 'MSTODO_REPLY_SECONDS' => (string) $replySeconds] + getenv();
        $proc = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/tools/ms-todo-export.php', '--client-id=00000000-0000-0000-0000-000000000000', "--out=$out"],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $env);
        $this->assertIsResource($proc);
        $text = (string) stream_get_contents($pipes[1]);
        $code = proc_close($proc);
        $json = glob("$out/ms-todo-export-*/export.json") ?: [];
        $export = $json ? json_decode((string) file_get_contents($json[0]), true) : null;
        $log = file(self::$dir . '/requests.log', FILE_IGNORE_NEW_LINES) ?: [];
        return [$code, $text, is_array($export) ? $export : null, $log];
    }

    /** @param array<string, mixed> $export @return array<string, list<string>> */
    private static function titles(array $export): array
    {
        $r = [];
        foreach ($export['lists'] as $l) {
            $r[$l['displayName']] = array_column($l['tasks'], 'title');
        }
        return $r;
    }

    public function testAllPagesAreRead(): void
    {
        [$code, $text, $export, $log] = $this->export('ok');
        $this->assertSame(0, $code, $text);
        $this->assertNotNull($export, $text);
        // Steps come with the tasks; a task Microsoft sent without the key has none (no asking task by task).
        $this->assertSame([], preg_grep('#/(checklistItems|linkedResources)$#', $log), 'asked again task by task');
        $tasks = array_column($export['lists'][0]['tasks'], null, 'title');
        $this->assertSame(['Big pack'], array_column($tasks['Task 2']['checklistItems'], 'displayName'));
        $this->assertSame([], $tasks['Task 1']['checklistItems']);
        $this->assertSame([], $tasks['Task 1']['linkedResources']);
        $this->assertSame(['Groceries' => ['Task 1', 'Task 2', 'Task 3', 'Task 4', 'Task 5', 'Task 6'], 'Hardware' => ['Task 100']], self::titles($export));
        $this->assertSame([], $export['problems']);
    }

    public function testARepeatingPageStopsWithAProblemAndTheRestIsStillExported(): void
    {
        [$code, $text, $export] = $this->export('loop');
        $this->assertSame(0, $code, $text);
        $this->assertNotNull($export, $text);
        $this->assertSame(['Groceries' => ['Task 1', 'Task 2', 'Task 3', 'Task 4'], 'Hardware' => ['Task 100']], self::titles($export));
        $this->assertTrue($export['lists'][0]['exportIncomplete']);
        $this->assertStringContainsString('same page', $export['problems'][0]['error']);
    }

    public function testTheSignInIsNeverSentOutsideGraph(): void
    {
        [$code, $text, $export, $log] = $this->export('foreign');
        $this->assertSame(0, $code, $text);
        $this->assertNotNull($export, $text);
        $this->assertSame([], preg_grep('#^/elsewhere/#', $log), 'followed a link outside Graph');
        $this->assertSame(['Task 1', 'Task 2'], self::titles($export)['Groceries']);
        $this->assertStringContainsString('not Microsoft Graph', $export['problems'][0]['error']);
    }

    public function testAReplyThatNeverEndsIsAbandonedNotWaitedOnForever(): void
    {
        $start = microtime(true);
        [$code, $text, $export] = $this->export('slow', 1);
        $this->assertLessThan(15, microtime(true) - $start, 'took too long: ' . $text);
        $this->assertSame(0, $code, $text);
        $this->assertNotNull($export, $text);
        $this->assertSame(['Groceries' => ['Task 1', 'Task 2'], 'Hardware' => ['Task 100']], self::titles($export));
        $this->assertStringContainsString('too slow', $export['problems'][0]['error']);
        $this->assertStringContainsString('trying again', $text);
    }
}
