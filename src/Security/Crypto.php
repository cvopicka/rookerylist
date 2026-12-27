<?php
declare(strict_types=1);

namespace Rookery\Security;

use RuntimeException;

/** Symmetric encryption and keyed hashing derived from the 32-byte app key. */
final class Crypto
{
    public function __construct(private readonly string $appKey)
    {
        if (strlen($appKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('App key must be 32 bytes');
        }
    }

    /** Independent sub-key per purpose so one use can never weaken another. */
    private function subkey(string $purpose): string
    {
        return hash_hmac('sha256', 'rookery:' . $purpose, $this->appKey, true);
    }

    public function encrypt(string $plaintext, string $purpose): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->subkey($purpose));
    }

    public function decrypt(string $blob, string $purpose): string
    {
        $nonce = substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->subkey($purpose));
        if ($plain === false) {
            throw new RuntimeException('Decryption failed (wrong app_key?)');
        }
        return $plain;
    }

    /** Keyed hash for low-entropy-ish secrets (recovery codes): useless without the app key. */
    public function hmac(string $data, string $purpose): string
    {
        return hash_hmac('sha256', $data, $this->subkey('hmac:' . $purpose), true);
    }

    /** URL-safe random token with $bytes of entropy. */
    public static function token(int $bytes = 32): string
    {
        return self::b64url(random_bytes($bytes));
    }

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s): string
    {
        $bin = base64_decode(strtr($s, '-_', '+/'), true);
        if ($bin === false) {
            throw new \InvalidArgumentException('Invalid base64url');
        }
        return $bin;
    }
}
