<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The service worker must know every app file, or the app won't open offline after a new file is added. */
final class ServiceWorkerTest extends TestCase
{
    public function testShellListsEveryAppFile(): void
    {
        $public = dirname(__DIR__, 2) . '/public';
        $sw = (string) file_get_contents("$public/sw.js");
        $this->assertSame(1, preg_match('/const SHELL = \[(.*?)\];/s', $sw, $m));
        preg_match_all("/'([^']+)'/", $m[1], $paths);
        $shell = $paths[1];
        sort($shell);

        $files = ['/', '/manifest.webmanifest'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$public/assets", \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[] = substr((string) $f, strlen($public));
        }
        sort($files);
        $this->assertSame($files, $shell, 'Update SHELL in public/sw.js (and bump CACHE when it changes)');
    }

    public function testApiIsNeverCachedByTheWorker(): void
    {
        $sw = (string) file_get_contents(dirname(__DIR__, 2) . '/public/sw.js');
        $this->assertStringContainsString("url.pathname.startsWith('/api/')) return;", $sw);
    }
}
