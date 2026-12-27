<?php
declare(strict_types=1);

namespace Rookery\Security;

use Rookery\Db;

/** One-time backup codes, formatted XXXXX-XXXXX (50 bits each), stored as HMACs. */
final class RecoveryCodes
{
    public const COUNT = 10;
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I confusion

    public function __construct(private readonly Db $db, private readonly Crypto $crypto)
    {
    }

    /**
     * Replace all of a user's codes; returns the plaintext codes to show ONCE.
     * @return list<string>
     */
    public function regenerate(int $userId): array
    {
        $codes = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= self::ALPHABET[random_int(0, 31)];
            }
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
        }
        $this->db->transaction(function () use ($userId, $codes) {
            $this->db->run('DELETE FROM recovery_codes WHERE user_id = ?', [$userId]);
            foreach ($codes as $code) {
                $this->db->run('INSERT INTO recovery_codes (user_id, code_hmac) VALUES (?, ?)', [$userId, $this->hash($code)]);
            }
        });
        return $codes;
    }

    /** Consume a code. True if it was valid and unused. */
    public function consume(int $userId, string $code): bool
    {
        $stmt = $this->db->run(
            'UPDATE recovery_codes SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND code_hmac = ? AND used_at IS NULL',
            [$userId, $this->hash($code)]
        );
        return $stmt->rowCount() === 1;
    }

    public function remaining(int $userId): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    public static function normalize(string $code): string
    {
        $c = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        return strlen($c) === 10 ? substr($c, 0, 5) . '-' . substr($c, 5) : $c;
    }

    private function hash(string $code): string
    {
        return $this->crypto->hmac(self::normalize($code), 'recovery');
    }
}
