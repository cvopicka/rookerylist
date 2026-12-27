<?php
declare(strict_types=1);

namespace Rookery\Auth;

use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use Rookery\Config;
use Rookery\Db;
use Rookery\Http\HttpError;
use Rookery\Security\Crypto;

/**
 * Passkey (WebAuthn) registration and sign-in. Always requires user verification
 * (fingerprint / face / PIN), so a passkey alone counts as two factors.
 */
final class Passkeys
{
    private const TIMEOUT = 120;

    public function __construct(private readonly Db $db, private readonly Config $config)
    {
    }

    private function webauthn(): WebAuthn
    {
        return new WebAuthn((string) $this->config->get('app_name', 'RookeryList'), (string) $this->config->get('rp_id'), ['none'], true);
    }

    /**
     * @param array<string, mixed> $user row from users table
     * @return array{options: mixed, challenge: string} challenge is base64url for session storage
     */
    public function registrationOptions(array $user): array
    {
        $existing = array_map(
            fn ($r) => (string) $r['credential_id'],
            $this->db->all('SELECT credential_id FROM webauthn_credentials WHERE user_id = ?', [$user['id']])
        );
        return $this->registrationOptionsFor((string) $user['webauthn_handle'], (string) $user['email'], (string) $user['display_name'], $existing);
    }

    /**
     * Options for someone who has no account row yet (sign-up via invite).
     * @param list<string> $excludeIds
     * @return array{options: mixed, challenge: string}
     */
    public function registrationOptionsFor(string $handle, string $email, string $displayName, array $excludeIds = []): array
    {
        $wa = $this->webauthn();
        $args = $wa->getCreateArgs($handle, $email, $displayName, self::TIMEOUT, true, true, null, $excludeIds);
        unset($args->publicKey->extensions);
        return ['options' => $args->publicKey, 'challenge' => Crypto::b64url($wa->getChallenge()->getBinaryString())];
    }

    /**
     * Verify the browser's registration response.
     * @param array<string, mixed> $credential PublicKeyCredential JSON from the browser
     * @return array{credentialId: string, publicKeyPem: string, signCount: int, aaguid: ?string, backedUp: bool}
     */
    public function verifyRegistration(array $credential, string $challengeB64): array
    {
        $resp = is_array($credential['response'] ?? null) ? $credential['response'] : [];
        $this->checkClientData(self::bin($resp, 'clientDataJSON'), 'webauthn.create');
        try {
            $data = $this->webauthn()->processCreate(
                self::bin($resp, 'clientDataJSON'),
                self::bin($resp, 'attestationObject'),
                Crypto::b64urlDecode($challengeB64),
                true,   // require user verification
                true,   // require user presence
                false,  // attestation roots not checked: we accept any authenticator
                false,
            );
        } catch (WebAuthnException $e) {
            throw HttpError::badRequest('The passkey could not be verified: ' . $e->getMessage(), 'passkey_invalid');
        }
        $aaguid = $data->AAGUID instanceof ByteBuffer ? $data->AAGUID->getBinaryString() : (is_string($data->AAGUID) ? $data->AAGUID : null);
        return [
            'credentialId' => (string) $data->credentialId,
            'publicKeyPem' => (string) $data->credentialPublicKey,
            'signCount' => (int) ($data->signatureCounter ?? 0),
            'aaguid' => $aaguid !== null && strlen($aaguid) === 16 ? $aaguid : null,
            'backedUp' => (bool) ($data->isBackedUp ?? false),
        ];
    }

    /** @param array{credentialId: string, publicKeyPem: string, signCount: int, aaguid: ?string, backedUp: bool} $verified */
    public function store(int $userId, array $verified, string $name): int
    {
        try {
            $this->db->run(
                'INSERT INTO webauthn_credentials (user_id, credential_id, public_key_pem, sign_count, aaguid, is_backed_up, name)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$userId, $verified['credentialId'], $verified['publicKeyPem'], $verified['signCount'],
                 $verified['aaguid'], $verified['backedUp'] ? 1 : 0, $name]
            );
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new HttpError(409, 'passkey_exists', 'That passkey is already registered.');
            }
            throw $e;
        }
        return $this->db->lastId();
    }

    /** @return array{options: mixed, challenge: string} */
    public function loginOptions(): array
    {
        $wa = $this->webauthn();
        // Empty allow-list = discoverable credentials: the user just picks their passkey, no email needed.
        $args = $wa->getGetArgs([], self::TIMEOUT, true, true, true, true, true, true);
        return ['options' => $args->publicKey, 'challenge' => Crypto::b64url($wa->getChallenge()->getBinaryString())];
    }

    /**
     * Options that only accept this user's own passkeys (used to confirm identity while signed in).
     * @return array{options: mixed, challenge: string}
     */
    public function loginOptionsForUser(int $userId): array
    {
        $ids = array_map(fn ($r) => (string) $r['credential_id'], $this->db->all('SELECT credential_id FROM webauthn_credentials WHERE user_id = ?', [$userId]));
        $wa = $this->webauthn();
        $args = $wa->getGetArgs($ids, self::TIMEOUT, true, true, true, true, true, true);
        return ['options' => $args->publicKey, 'challenge' => Crypto::b64url($wa->getChallenge()->getBinaryString())];
    }

    /**
     * Verify a sign-in assertion.
     * @param array<string, mixed> $credential
     * @return array{user: int, credential: int} the account, and which of its passkeys was used
     */
    public function verifyLogin(array $credential, string $challengeB64): array
    {
        $resp = is_array($credential['response'] ?? null) ? $credential['response'] : [];
        $credId = Crypto::b64urlDecode((string) ($credential['rawId'] ?? $credential['id'] ?? ''));
        $row = $this->db->one(
            'SELECT c.*, u.webauthn_handle, u.disabled_at FROM webauthn_credentials c JOIN users u ON u.id = c.user_id
             WHERE c.credential_id = ?',
            [$credId]
        );
        if ($row === null || $row['disabled_at'] !== null) {
            throw HttpError::forbidden('That passkey is not registered here.', 'passkey_unknown');
        }
        $userHandle = isset($resp['userHandle']) && $resp['userHandle'] !== '' ? self::bin($resp, 'userHandle') : null;
        if ($userHandle !== null && !hash_equals((string) $row['webauthn_handle'], $userHandle)) {
            throw HttpError::forbidden('Passkey does not match its account.', 'passkey_unknown');
        }
        $this->checkClientData(self::bin($resp, 'clientDataJSON'), 'webauthn.get');
        $wa = $this->webauthn();
        try {
            $wa->processGet(
                self::bin($resp, 'clientDataJSON'),
                self::bin($resp, 'authenticatorData'),
                self::bin($resp, 'signature'),
                (string) $row['public_key_pem'],
                Crypto::b64urlDecode($challengeB64),
                (int) $row['sign_count'],
                true,
                true,
            );
        } catch (WebAuthnException $e) {
            throw HttpError::forbidden('Passkey sign-in failed: ' . $e->getMessage(), 'passkey_invalid');
        }
        $this->db->run(
            'UPDATE webauthn_credentials SET sign_count = ?, last_used_at = UTC_TIMESTAMP() WHERE id = ?',
            [(int) ($wa->getSignatureCounter() ?? $row['sign_count']), $row['id']]
        );
        return ['user' => (int) $row['user_id'], 'credential' => (int) $row['id']];
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'createdAt' => $r['created_at'],
            'lastUsedAt' => $r['last_used_at'],
            'synced' => (bool) $r['is_backed_up'],
        ], $this->db->all('SELECT id, name, created_at, last_used_at, is_backed_up FROM webauthn_credentials WHERE user_id = ? ORDER BY created_at', [$userId]));
    }

    public function count(int $userId): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?', [$userId]);
    }

    /**
     * Defence in depth: the library only suffix-matches the origin against the RP ID,
     * so we additionally require an exact match with our configured app origin.
     */
    private function checkClientData(string $clientDataJSON, string $type): void
    {
        $cd = json_decode($clientDataJSON, true);
        if (!is_array($cd) || ($cd['type'] ?? null) !== $type || ($cd['crossOrigin'] ?? false) === true
            || !is_string($cd['origin'] ?? null) || !hash_equals($this->config->origin(), $cd['origin'])) {
            throw HttpError::badRequest('Passkey response came from an unexpected website.', 'passkey_invalid');
        }
    }

    /** @param array<string, mixed> $resp */
    private static function bin(array $resp, string $key): string
    {
        $v = $resp[$key] ?? null;
        if (!is_string($v) || $v === '') {
            throw HttpError::badRequest("Passkey response is missing $key.", 'passkey_invalid');
        }
        try {
            return Crypto::b64urlDecode($v);
        } catch (\InvalidArgumentException) {
            throw HttpError::badRequest("Passkey response field $key is malformed.", 'passkey_invalid');
        }
    }
}
