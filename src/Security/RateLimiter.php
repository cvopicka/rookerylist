<?php
declare(strict_types=1);

namespace Rookery\Security;

use Rookery\Db;
use Rookery\Http\HttpError;

/** Fixed-window rate limiter stored in MySQL (works on shared hosting, no Redis needed). */
final class RateLimiter
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Count a hit and throw 429 once $max hits happen within $windowSeconds.
     */
    public function hit(string $bucket, string $key, int $max, int $windowSeconds): void
    {
        $keyHash = hash('sha256', strtolower($key), true);
        $windowStart = Db::at(time() - $windowSeconds);
        // Atomic upsert: reset the window if it expired, otherwise increment.
        $this->db->run(
            'INSERT INTO rate_limits (bucket, key_hash, hits, window_start) VALUES (?, ?, 1, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
               hits = IF(window_start < ?, 1, hits + 1),
               window_start = IF(window_start < ?, UTC_TIMESTAMP(), window_start)',
            [$bucket, $keyHash, $windowStart, $windowStart]
        );
        $row = $this->db->one('SELECT hits, window_start FROM rate_limits WHERE bucket = ? AND key_hash = ?', [$bucket, $keyHash]);
        if ($row !== null && (int) $row['hits'] > $max) {
            $retry = max(1, strtotime($row['window_start'] . ' UTC') + $windowSeconds - time());
            throw HttpError::tooMany($retry);
        }
    }

    public function clear(string $bucket, string $key): void
    {
        $this->db->run('DELETE FROM rate_limits WHERE bucket = ? AND key_hash = ?', [$bucket, hash('sha256', strtolower($key), true)]);
    }

    public function purgeOld(int $olderThanSeconds = 86400): void
    {
        $this->db->run('DELETE FROM rate_limits WHERE window_start < ?', [Db::at(time() - $olderThanSeconds)]);
    }
}
