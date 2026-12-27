<?php
declare(strict_types=1);

namespace Rookery\Controller;

use Rookery\App;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;

/**
 * About and Help, for everyone signed in (v0.6.7). The version is shown only after signing in: on
 * public pages version numbers help attackers. Server details (PHP, MySQL) stay on the Admin page.
 */
final class HelpController
{
    /** The guide marks parts meant only for administrators with these comment lines. */
    private const ADMIN_ONLY = '/^<!-- admins only -->$.*?^<!-- \/admins only -->$\n?/ms';

    public function __construct(private readonly App $app)
    {
    }

    public function routes(Router $r): void
    {
        $r->add('GET', '/api/about', $this->about(...));
        $r->add('GET', '/api/guide', $this->guide(...));
    }

    /** The version running, and the libraries it is built with (their licenses ask to be credited). */
    private function about(Request $req): Response
    {
        $this->app->requireUser($req);
        return Response::json(['version' => App::version(), 'credits' => self::credits()]);
    }

    /** The user guide (docs/USER_GUIDE.md) as text; the app shows it as a page. */
    private function guide(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $file = dirname(__DIR__, 2) . '/docs/USER_GUIDE.md';
        $text = is_file($file) ? (string) file_get_contents($file) : '';
        if (!$user['is_admin']) {
            $text = (string) preg_replace(self::ADMIN_ONLY, '', $text);
        }
        return Response::json(['text' => $text]);
    }

    /** @return list<array{name: string, license: string}> production libraries only, no versions */
    private static function credits(): array
    {
        $file = dirname(__DIR__, 2) . '/vendor/composer/installed.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data) || !is_array($data['packages'] ?? null)) {
            return [];
        }
        $dev = is_array($data['dev-package-names'] ?? null) ? $data['dev-package-names'] : [];
        $credits = [];
        foreach ($data['packages'] as $p) {
            if (!is_array($p) || !is_string($p['name'] ?? null) || in_array($p['name'], $dev, true)) {
                continue;
            }
            $licenses = array_filter((array) ($p['license'] ?? []), 'is_string');
            $credits[] = ['name' => $p['name'], 'license' => implode(' or ', $licenses) ?: 'see the package'];
        }
        usort($credits, fn ($a, $b) => strcmp($a['name'], $b['name']));
        return $credits;
    }
}
