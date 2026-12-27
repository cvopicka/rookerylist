<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Settings → Recent security activity shows plain words, never a code like "list.merged". */
final class AuditLabelsTest extends TestCase
{
    public function testEveryRecordedEventHasAPlainLabel(): void
    {
        $root = dirname(__DIR__, 2);
        $logged = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/src")) as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            // Event names are written in the ->log(...) call itself or in "$event = ..." just before it.
            foreach (explode(';', (string) file_get_contents($f->getPathname())) as $statement) {
                if (str_contains($statement, 'audit->log(') || str_contains($statement, '$event =')) {
                    // ('login.password_' . $method is completed in code: both endings are labeled.)
                    preg_match_all("/'([a-z_]+\.[a-z_]*[a-z]|logout)'/", $statement, $m);
                    $logged += array_fill_keys($m[1], true);
                }
            }
        }
        $this->assertArrayHasKey('list.merged', $logged);   // the check finds events at all

        preg_match('/const EVENT_LABELS = \{(.*?)\n\};/s', (string) file_get_contents("$root/public/assets/js/app.js"), $labels);
        $this->assertNotEmpty($labels);
        $missing = array_values(array_filter(array_keys($logged),
            fn ($e) => !str_contains($labels[1], "'$e':") && !str_contains($labels[1], " $e:")));
        $this->assertSame([], $missing, 'add a plain label to EVENT_LABELS in public/assets/js/app.js');
    }
}
