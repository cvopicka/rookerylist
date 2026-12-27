<?php
declare(strict_types=1);

namespace Rookery\Http;

use RuntimeException;

/** An error that is safe to show to the client: HTTP status + machine code + human message. */
final class HttpError extends RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, string $code = 'bad_request'): self
    {
        return new self(400, $code, $message);
    }

    public static function unauthorized(string $message = 'Please sign in.'): self
    {
        return new self(401, 'unauthenticated', $message);
    }

    public static function forbidden(string $message = 'Not allowed.', string $code = 'forbidden'): self
    {
        return new self(403, $code, $message);
    }

    public static function notFound(string $message = 'Not found.', string $code = 'not_found'): self
    {
        return new self(404, $code, $message);
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self(429, 'rate_limited', 'Too many attempts. Please wait a bit and try again.', ['retryAfter' => $retryAfter]);
    }
}
