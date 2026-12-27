<?php
declare(strict_types=1);

namespace Rookery\Http;

/** Immutable view of the incoming HTTP request. */
final class Request
{
    private const MAX_BODY = 5 * 1024 * 1024;  // raw uploads (photos)
    private const MAX_JSON = 256 * 1024;

    /** @var array<string, mixed>|null */
    private ?array $json = null;

    /** @param array<string, string> $headers lower-cased names */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $headers,
        private readonly string $body,
        public readonly string $ip,
        /** @var array<string, string> */
        public readonly array $cookies = [],
        /** @var array<string, string> */
        public readonly array $params = [],
    ) {
    }

    public static function fromGlobals(bool $trustProxy = false): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with((string) $k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if ($trustProxy && isset($headers['x-forwarded-for'])) {
            $ip = trim(explode(',', $headers['x-forwarded-for'])[0]);
        }
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        /** @var array<string, string> $cookies */
        $cookies = array_map('strval', $_COOKIE);
        return new self(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), $path, $headers, $body, $ip, $cookies);
    }

    /** @param array<string, string> $params */
    public function withParams(array $params): self
    {
        return new self($this->method, $this->path, $this->headers, $this->body, $this->ip, $this->cookies, $params);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function userAgent(): string
    {
        return mb_substr($this->header('user-agent') ?? '', 0, 255);
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        if ($this->body === '') {
            return $this->json = [];
        }
        if (strlen($this->body) > self::MAX_JSON) {
            throw new HttpError(413, 'too_large', 'Request is too large.');
        }
        $data = json_decode($this->body, true, 32);
        if (!is_array($data)) {
            throw HttpError::badRequest('Request body must be a JSON object.');
        }
        return $this->json = $data;
    }

    /** Raw request body (for binary uploads). */
    public function rawBody(): string
    {
        if (strlen($this->body) > self::MAX_BODY) {
            throw new HttpError(413, 'too_large', 'That file is too large.');
        }
        return $this->body;
    }

    public function str(string $key, int $maxLen = 1000, bool $required = true): string
    {
        $v = $this->json()[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                throw HttpError::badRequest("Missing field: $key", 'missing_field');
            }
            return '';
        }
        if (!is_string($v)) {
            throw HttpError::badRequest("Field must be text: $key");
        }
        $v = trim($v);
        if (mb_strlen($v) > $maxLen) {
            throw HttpError::badRequest("Field is too long: $key");
        }
        return $v;
    }

    /** @return array<string, mixed> */
    public function arr(string $key): array
    {
        $v = $this->json()[$key] ?? null;
        if (!is_array($v)) {
            throw HttpError::badRequest("Missing field: $key", 'missing_field');
        }
        return $v;
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    public function intParam(string $name): int
    {
        $v = $this->param($name);
        if (!ctype_digit($v)) {
            throw HttpError::notFound();
        }
        return (int) $v;
    }
}
