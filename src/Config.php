<?php
declare(strict_types=1);

namespace Rookery;

use RuntimeException;

/** Immutable application configuration loaded from a PHP array file. */
final class Config
{
    /** @param array<string, mixed> $values */
    public function __construct(private readonly array $values)
    {
        foreach (['app_url', 'rp_id', 'app_key', 'db'] as $required) {
            if (!isset($values[$required])) {
                throw new RuntimeException("Missing config key: $required");
            }
        }
    }

    public static function load(?string $path = null): self
    {
        $path ??= getenv('ROOKERY_CONFIG') ?: dirname(__DIR__) . '/config/config.local.php';
        if (!is_file($path)) {
            throw new RuntimeException('Config file not found. Copy config/config.example.php to config/config.local.php');
        }
        $values = require $path;
        if (!is_array($values)) {
            throw new RuntimeException('Config file must return an array');
        }
        return new self($values);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function appUrl(): string
    {
        return rtrim((string) $this->values['app_url'], '/');
    }

    /** scheme://host[:port] of app_url, used for Origin checks. */
    public function origin(): string
    {
        $p = parse_url($this->appUrl());
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
        return isset($p['port']) ? "$origin:{$p['port']}" : $origin;
    }

    public function isSecure(): bool
    {
        return str_starts_with($this->appUrl(), 'https://');
    }

    /** Raw 32-byte application key. */
    public function appKey(): string
    {
        $key = base64_decode((string) $this->values['app_key'], true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('app_key must be 32 bytes, base64 encoded (php bin/rookery key:generate)');
        }
        return $key;
    }

    public function int(string $key, int $default): int
    {
        return (int) ($this->values[$key] ?? $default);
    }
}
