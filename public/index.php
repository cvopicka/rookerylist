<?php
/**
 * RookeryList front controller. The web server's document root must be this
 * public/ directory so that src/, config/ and vendor/ are never web-reachable.
 */
declare(strict_types=1);

use Rookery\App;
use Rookery\Config;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Security\Headers;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $config = Config::load();
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "RookeryList is not configured yet. See README.md (Installation).\n";
    exit;
}

$request = Request::fromGlobals((bool) $config->get('trust_proxy', false));

if (str_starts_with($request->path, '/api/')) {
    (new App($config))->handle($request)->send();
    exit;
}

if (str_starts_with($request->path, '/assets/')) {
    $response = new Response(404, 'Not found', ['Content-Type' => 'text/plain']);
} else {
    // Single-page app shell; client-side routing uses the URL #fragment.
    $response = new Response(200, (string) file_get_contents(dirname(__DIR__) . '/templates/app.html'), [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]);
}
Headers::apply($response, $config->isSecure());
$response->send();
