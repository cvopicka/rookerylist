<?php
declare(strict_types=1);

namespace Rookery\Auth;

use Rookery\Db;
use Rookery\Http\Request;

/** Append-only security event log (sign-ins, failures, credential changes). */
final class Audit
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param ?Request $request null when run on the server itself (bin/rookery)
     * @param array<string, mixed> $detail
     */
    public function log(string $event, ?int $userId, ?Request $request, array $detail = []): void
    {
        $this->db->run(
            'INSERT INTO audit_log (user_id, event, ip, user_agent, detail) VALUES (?, ?, ?, ?, ?)',
            [$userId, $event, $request?->ip, $request?->userAgent(), $detail === [] ? null : json_encode($detail, JSON_THROW_ON_ERROR)]
        );
    }

    /** @return list<array<string, mixed>> */
    public function recentForUser(int $userId, int $limit = 20): array
    {
        return $this->db->all(
            'SELECT event, ip, user_agent, detail, created_at FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)),
            [$userId]
        );
    }
}
