<?php
declare(strict_types=1);

namespace Rookery\Tests\Support;

use Rookery\App;
use Rookery\Config;
use Rookery\Db;
use Rookery\Http\Request;

/** Browser-like test client: keeps cookies + CSRF token, one fresh App per request. */
final class Client
{
    /** @var array<string, string> */
    public array $cookies = [];
    public ?string $csrf = null;
    public string $origin;
    public string $ip;

    public function __construct(private readonly Config $config, private readonly Db $db, ?string $ip = null)
    {
        $this->origin = $config->origin();
        $this->ip = $ip ?? '203.0.113.' . random_int(1, 254);
    }

    /** @return array{status: int, json: array<string, mixed>|null, headers: array<string, string>} */
    public function call(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $headers = ['user-agent' => 'PHPUnit Chrome/130 Android'];
        if ($method !== 'GET') {
            $headers['origin'] = $this->origin;
            if ($this->csrf !== null) {
                $headers['x-csrf-token'] = $this->csrf;
            }
        }
        $headers = array_merge($headers, $extraHeaders);
        $req = new Request($method, $path, $headers, $body === null ? '' : (string) json_encode($body), $this->ip, $this->cookies);
        $res = (new App($this->config, $this->db))->handle($req);
        foreach ($res->cookies() as $c) {
            [$pair] = explode(';', $c, 2);
            [$name, $value] = explode('=', $pair, 2);
            if ($value === '' || str_contains($c, 'Max-Age=0')) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $value;
            }
        }
        $json = $res->body !== '' ? json_decode($res->body, true) : null;
        if (is_array($json) && isset($json['csrfToken']) && is_string($json['csrfToken'])) {
            $this->csrf = $json['csrfToken'];
        }
        return ['status' => $res->status, 'json' => $json, 'headers' => $res->headers];
    }

    public function start(): self
    {
        $this->call('GET', '/api/session');
        return $this;
    }

    /** Send a raw (non-JSON) body, e.g. a photo upload. */
    public function raw(string $method, string $path, string $body, string $contentType): array
    {
        $headers = ['user-agent' => 'PHPUnit', 'origin' => $this->origin, 'content-type' => $contentType];
        if ($this->csrf !== null) {
            $headers['x-csrf-token'] = $this->csrf;
        }
        $res = (new App($this->config, $this->db))->handle(new Request($method, $path, $headers, $body, $this->ip, $this->cookies));
        $json = str_starts_with($res->headers['Content-Type'] ?? '', 'application/json') ? json_decode($res->body, true) : null;
        return ['status' => $res->status, 'json' => $json, 'headers' => $res->headers, 'body' => $res->body];
    }

    /** GET returning the raw body (for images). */
    public function fetch(string $path): array
    {
        return $this->raw('GET', $path, '', '');
    }

    public function get(string $path): array { return $this->call('GET', $path); }
    public function post(string $path, array $body = []): array { return $this->call('POST', $path, $body); }
}
