<?php
declare(strict_types=1);

namespace Rookery\Tests\Support;

use Rookery\Security\Crypto;

/**
 * A software passkey (ES256, "none" attestation) so tests exercise the real
 * WebAuthn verification code without a phone or security key.
 */
final class SoftAuthenticator
{
    private \OpenSSLAsymmetricKey $key;
    public readonly string $credentialId;
    public ?string $userHandle = null;
    private int $counter = 0;

    public function __construct(private readonly string $rpId, private readonly string $origin)
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        assert($key !== false);
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /** @param array<string, mixed> $publicKey options from the server */
    public function create(array $publicKey, ?string $origin = null): array
    {
        $this->userHandle = Crypto::b64urlDecode($publicKey['user']['id']);
        $clientData = $this->clientData('webauthn.create', $publicKey['challenge'], $origin);
        $details = openssl_pkey_get_details($this->key);
        // OpenSSL strips leading zero bytes from coordinates; COSE requires exactly 32 bytes each.
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $cose = self::cbor([1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes($x), -3 => new CborBytes($y)]);
        $authData = hash('sha256', $this->rpId, true)
            . chr(0x01 | 0x04 | 0x40 | 0x08 | 0x10) // UP | UV | AT | BE | BS (synced passkey)
            . pack('N', $this->counter)
            . str_repeat("\0", 16)
            . pack('n', strlen($this->credentialId)) . $this->credentialId
            . $cose;
        $att = self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => new CborBytes($authData)]);
        return [
            'id' => Crypto::b64url($this->credentialId),
            'rawId' => Crypto::b64url($this->credentialId),
            'type' => 'public-key',
            'response' => ['clientDataJSON' => Crypto::b64url($clientData), 'attestationObject' => Crypto::b64url($att)],
        ];
    }

    /** @param array<string, mixed> $publicKey */
    public function get(array $publicKey, bool $incrementCounter = false): array
    {
        if ($incrementCounter) {
            $this->counter++;
        }
        $clientData = $this->clientData('webauthn.get', $publicKey['challenge']);
        $authData = hash('sha256', $this->rpId, true) . chr(0x01 | 0x04 | 0x08 | 0x10) . pack('N', $this->counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $sig, $this->key, OPENSSL_ALGO_SHA256);
        return [
            'id' => Crypto::b64url($this->credentialId),
            'rawId' => Crypto::b64url($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Crypto::b64url($clientData),
                'authenticatorData' => Crypto::b64url($authData),
                'signature' => Crypto::b64url($sig),
                'userHandle' => $this->userHandle !== null ? Crypto::b64url($this->userHandle) : null,
            ],
        ];
    }

    private function clientData(string $type, string $challenge, ?string $origin = null): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin ?? $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    /** Minimal CBOR encoder (ints, text, byte strings, maps). */
    public static function cbor(mixed $v): string
    {
        if ($v instanceof CborBytes) {
            return self::head(2, strlen($v->bytes)) . $v->bytes;
        }
        if (is_int($v)) {
            return $v >= 0 ? self::head(0, $v) : self::head(1, -1 - $v);
        }
        if (is_string($v)) {
            return self::head(3, strlen($v)) . $v;
        }
        if (is_array($v)) {
            $out = self::head(5, count($v));
            foreach ($v as $k => $item) {
                $out .= self::cbor($k) . self::cbor($item);
            }
            return $out;
        }
        throw new \InvalidArgumentException('Unsupported CBOR type');
    }

    private static function head(int $major, int $len): string
    {
        $m = $major << 5;
        return match (true) {
            $len < 24 => chr($m | $len),
            $len < 256 => chr($m | 24) . chr($len),
            $len < 65536 => chr($m | 25) . pack('n', $len),
            default => chr($m | 26) . pack('N', $len),
        };
    }
}
