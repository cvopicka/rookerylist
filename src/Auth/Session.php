<?php
declare(strict_types=1);

namespace Rookery\Auth;

/** A loaded server-side session (anonymous when $userId is null). */
final class Session
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly int $id,
        public readonly ?int $userId,
        public readonly string $csrfToken,
        public array $data,
        public readonly ?int $authAt,
    ) {
    }

    public function isAuthenticated(): bool
    {
        return $this->userId !== null;
    }
}
