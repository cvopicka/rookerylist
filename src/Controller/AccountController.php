<?php
declare(strict_types=1);

namespace Rookery\Controller;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Rookery\App;
use Rookery\Auth\RecoveryAlerts;
use Rookery\Auth\Users;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;
use Rookery\Security\Crypto;
use Rookery\Security\Passwords;
use Rookery\Security\Totp;

/** The signed-in user's own security settings. */
final class AccountController
{
    public function __construct(private readonly App $app)
    {
    }

    public function routes(Router $r): void
    {
        $r->add('GET', '/api/account', $this->show(...));
        $r->add('PATCH', '/api/account', $this->update(...));
        $r->add('PUT', '/api/account/email', $this->changeEmail(...));
        $r->add('POST', '/api/account/device-link', $this->deviceLink(...));
        $r->add('GET', '/api/account/safety', $this->safety(...));
        $r->add('DELETE', '/api/account/recovery-links/{id}', $this->recoveryLinkCancel(...));
        $r->add('POST', '/api/account/recovery-alerts/{id}/ok', $this->recoveryAlertOk(...));
        $r->add('POST', '/api/account/recovery-alerts/{id}/remove', $this->recoveryAlertRemove(...));
        $r->add('POST', '/api/account/passkeys/options', $this->passkeyOptions(...));
        $r->add('POST', '/api/account/passkeys', $this->passkeyAdd(...));
        $r->add('PATCH', '/api/account/passkeys/{id}', $this->passkeyRename(...));
        $r->add('DELETE', '/api/account/passkeys/{id}', $this->passkeyDelete(...));
        $r->add('POST', '/api/account/totp/setup', $this->totpSetup(...));
        $r->add('POST', '/api/account/totp/enable', $this->totpEnable(...));
        $r->add('DELETE', '/api/account/totp', $this->totpDisable(...));
        $r->add('PUT', '/api/account/password', $this->passwordSet(...));
        $r->add('DELETE', '/api/account/password', $this->passwordRemove(...));
        $r->add('POST', '/api/account/recovery-codes', $this->recoveryCodes(...));
        $r->add('DELETE', '/api/account/sessions/{id}', $this->sessionRevoke(...));
        $r->add('POST', '/api/account/sessions/revoke-others', $this->sessionRevokeOthers(...));
    }

    private function show(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $uid = (int) $user['id'];
        $current = $this->app->session?->id;
        return Response::json([
            'user' => Users::publicView($user),
            'passkeys' => $this->app->passkeys->listForUser($uid),
            'totpEnabled' => $user['totp_enabled_at'] !== null,
            'hasPassword' => $user['password_hash'] !== null,
            'recoveryCodesLeft' => $this->app->recoveryCodes->remaining($uid),
            'sessions' => array_map(fn ($s) => [
                'id' => (int) $s['id'],
                'current' => (int) $s['id'] === $current,
                'createdAt' => $s['created_at'],
                'lastSeenAt' => $s['last_seen_at'],
                'ip' => $s['ip'],
                'userAgent' => $s['user_agent'],
            ], $this->app->sessions->listForUser($uid)),
            'activity' => array_map(fn ($a) => $this->activityEntry($a), $this->app->audit->recentForUser($uid)),
        ]);
    }

    private function update(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $body = $req->json();
        if (array_key_exists('displayName', $body)) {
            $name = Users::validateDisplayName($req->str('displayName', 100));
            $this->app->db->run('UPDATE users SET display_name = ? WHERE id = ?', [$name, $user['id']]);
        }
        if (array_key_exists('showAddedBy', $body)) {
            if (!is_bool($body['showAddedBy'])) {
                throw HttpError::badRequest('That setting must be on or off.');
            }
            $this->app->db->run('UPDATE users SET show_added_by = ? WHERE id = ?', [(int) $body['showAddedBy'], $user['id']]);
        }
        if (array_key_exists('topbarColor', $body)) {
            $color = $body['topbarColor'];
            if (!is_string($color) || !in_array($color, Users::TOPBAR_COLORS, true)) {
                throw HttpError::badRequest('Please pick one of the colors shown.', 'invalid_topbar_color');
            }
            $this->app->db->run('UPDATE users SET topbar_color = ? WHERE id = ?', [$color === 'navy' ? null : $color, $user['id']]);
        }
        if (array_key_exists('topbarName', $body)) {
            if ($body['topbarName'] !== null && !is_string($body['topbarName'])) {
                throw HttpError::badRequest('Please keep the name to 30 characters or fewer.', 'invalid_topbar_name');
            }
            $name = Users::validateTopbarName((string) ($body['topbarName'] ?? ''));
            $this->app->db->run('UPDATE users SET topbar_name = ? WHERE id = ?', [$name, $user['id']]);
        }
        return Response::json(['user' => Users::publicView((array) $this->app->users->find((int) $user['id']))]);
    }

    /**
     * Lockout warnings, in plain words: things that would leave this person (or everyone,
     * for the only administrator) stuck if a phone got lost. Shown as banners in the app.
     */
    private function safety(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $uid = (int) $user['id'];
        $passkeys = $this->app->passkeys->count($uid);
        $totp = $user['totp_enabled_at'] !== null;
        $codes = $this->app->recoveryCodes->remaining($uid);
        $warnings = [];
        if ($passkeys <= 1 && !$totp) {
            $warnings[] = ['code' => 'one_device', 'message' => 'You can only sign in on one device. If you lose it, you will need help to get back in. Add a second phone or computer, or set up an authenticator app.'];
        }
        // Recovery codes only stand in for the authenticator code at password sign-in, so
        // they matter only to people who use an authenticator app.
        if ($totp && $codes < 3) {
            $warnings[] = ['code' => 'recovery_codes', 'message' => $codes === 0
                ? 'You have no recovery codes. They get you in if you lose the phone with your authenticator app. Make some and keep them somewhere safe (not on that phone).'
                : "You have only $codes recovery code" . ($codes === 1 ? '' : 's') . ' left. Make new ones and keep them somewhere safe.'];
        }
        if ((bool) $user['is_admin']) {
            $admins = (int) $this->app->db->value('SELECT COUNT(*) FROM users WHERE is_admin = 1 AND disabled_at IS NULL');
            if ($admins <= 1) {
                $warnings[] = ['code' => 'only_admin', 'message' => 'You are the only administrator. If you get locked out, nobody else can send you a recovery link. Consider making a trusted person a second administrator.'];
            }
        }
        return Response::json(['warnings' => $warnings, 'recovery' => [
            'links' => $this->app->recoveryAlerts->openLinks($uid),
            'alerts' => $this->app->recoveryAlerts->unanswered($uid, $this->app->signedInWith()),
        ]]);
    }

    /**
     * One line of "Recent security activity". The detail stays private except who made a
     * recovery link: naming the administrator is the point.
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private function activityEntry(array $a): array
    {
        $entry = ['event' => $a['event'], 'ip' => $a['ip'], 'user_agent' => $a['user_agent'], 'created_at' => $a['created_at']];
        $detail = is_string($a['detail']) ? json_decode($a['detail'], true) : null;
        if ($a['event'] === 'recovery_link.created' && is_array($detail)) {
            $onServer = ($detail['by'] ?? null) === 'server';
            $name = is_int($detail['by'] ?? null) ? $this->app->db->value('SELECT display_name FROM users WHERE id = ?', [$detail['by']]) : null;
            $entry['by'] = RecoveryAlerts::madeBy(is_string($name) ? $name : null, $onServer);
        }
        return $entry;
    }

    /** The person cancels a recovery link an administrator made for them. */
    private function recoveryLinkCancel(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $uid = (int) $user['id'];
        if (!$this->app->recoveryAlerts->cancelLink($uid, $req->intParam('id'))) {
            throw new HttpError(404, 'link_gone', 'That link is already used or canceled.');
        }
        $this->app->audit->log('recovery_link.canceled', $uid, $req);
        return Response::noContent();
    }

    /** "Yes, that was me": answers for the way this device signed in only. */
    private function recoveryAlertOk(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $uid = (int) $user['id'];
        $alert = $this->app->recoveryAlerts->find($uid, $req->intParam('id')) ?? throw HttpError::notFound();
        $this->app->recoveryAlerts->confirm((int) $alert['id'], $this->app->signedInWith());
        $this->app->audit->log('recovery.confirmed', $uid, $req);
        return Response::noContent();
    }

    /**
     * "No, that wasn't me": remove the passkey the recovery link made and sign out wherever it is used.
     * No fresh sign-in is asked for: this device already got in another way, and removing a passkey
     * someone else may have added must be quick. The passkey that was added cannot remove itself here.
     */
    private function recoveryAlertRemove(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $uid = (int) $user['id'];
        $this->app->limiter->hit('recovery_undo', (string) $uid, 20, 3600);
        $alert = $this->app->recoveryAlerts->find($uid, $req->intParam('id')) ?? throw HttpError::notFound();
        $passkey = 'passkey:' . $alert['credential_id'];
        if ($this->app->signedInWith() === $passkey) {
            throw HttpError::badRequest('This device signed in with that passkey, so it cannot remove it. Use one of your other devices.', 'recovery_own_passkey');
        }
        $name = $this->app->db->value('SELECT name FROM webauthn_credentials WHERE id = ? AND user_id = ?', [$alert['credential_id'], $uid]);
        $this->app->db->transaction(function () use ($uid, $alert, $passkey): void {
            $this->app->db->run('DELETE FROM webauthn_credentials WHERE id = ? AND user_id = ?', [$alert['credential_id'], $uid]);
            $this->app->db->run(
                "DELETE FROM sessions WHERE user_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.signed_in_with')) = ?",
                [$uid, $passkey]
            );
            $this->app->db->run("DELETE FROM invites WHERE purpose = 'recovery' AND target_user_id = ? AND used_at IS NULL", [$uid]);
        });
        $this->app->audit->log('recovery.undone', $uid, $req, ['passkey' => $name]);
        return Response::json(['passkeys' => $this->app->passkeys->listForUser($uid)]);
    }

    /**
     * "Add a device": a 10-minute, single-use link (shown as a QR code) that lets
     * the user create a passkey on another phone/computer for THIS account.
     * Making one needs a recent sign-in; only the newest link works.
     */
    private function deviceLink(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $uid = (int) $user['id'];
        $this->app->limiter->hit('device_link', (string) $uid, 10, 3600);
        $this->app->invites->revokeDeviceLinks($uid);
        $link = $this->app->invites->create('device', $uid, null, false, $uid, 600);
        $this->app->audit->log('device.link_created', $uid, $req);
        $qr = (new QRCode(new QROptions(['outputBase64' => true, 'svgUseFillAttributes' => true])))->render($link['link']);
        return Response::json(['link' => $link['link'], 'qr' => $qr, 'expiresInSeconds' => 600], 201);
    }

    /** Change your own email address (it is your contact/username; sign-in uses passkeys). */
    private function changeEmail(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $email = Users::normalizeEmail($req->str('email', 254));
        $uid = (int) $user['id'];
        if ($email !== $user['email']) {
            $other = $this->app->users->findByEmail($email);
            if ($other !== null) {
                throw new HttpError(409, 'email_taken', 'Someone already has an account with that email address.');
            }
            try {
                $this->app->db->run('UPDATE users SET email = ? WHERE id = ?', [$email, $uid]);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new HttpError(409, 'email_taken', 'Someone already has an account with that email address.');
                }
                throw $e;
            }
            // Both addresses go in the log so a hijacked change is visible later.
            $this->app->audit->log('email.changed', $uid, $req, ['from' => $user['email'], 'to' => $email]);
        }
        return Response::json(['user' => Users::publicView((array) $this->app->users->find($uid))]);
    }

    private function passkeyOptions(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $opts = $this->app->passkeys->registrationOptions($user);
        $session = $this->app->session($req);
        $session->data['add_challenge'] = $opts['challenge'];
        $session->data['add_challenge_at'] = time();
        $this->app->sessions->saveData($session);
        return Response::json(['publicKey' => $opts['options']]);
    }

    private function passkeyAdd(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $session = $this->app->session($req);
        $challenge = AuthController::takeChallenge($session->data, 'add_challenge');
        $this->app->sessions->saveData($session);
        $verified = $this->app->passkeys->verifyRegistration($req->arr('credential'), $challenge);
        $name = mb_substr($req->str('name', 100, false) ?: 'Passkey', 0, 100);
        $this->app->passkeys->store((int) $user['id'], $verified, $name);
        $this->app->audit->log('passkey.added', (int) $user['id'], $req, ['name' => $name]);
        return Response::json(['passkeys' => $this->app->passkeys->listForUser((int) $user['id'])], 201);
    }

    private function passkeyRename(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $name = mb_substr($req->str('name', 100), 0, 100);
        $n = $this->app->db->run('UPDATE webauthn_credentials SET name = ? WHERE id = ? AND user_id = ?', [$name, $req->intParam('id'), $user['id']]);
        if ($n->rowCount() === 0 && $this->app->db->value('SELECT 1 FROM webauthn_credentials WHERE id = ? AND user_id = ?', [$req->intParam('id'), $user['id']]) === null) {
            throw HttpError::notFound();
        }
        return Response::json(['passkeys' => $this->app->passkeys->listForUser((int) $user['id'])]);
    }

    private function passkeyDelete(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $uid = (int) $user['id'];
        $hasFallback = $user['password_hash'] !== null && $user['totp_enabled_at'] !== null;
        if ($this->app->passkeys->count($uid) <= 1 && !$hasFallback) {
            throw HttpError::badRequest('You cannot remove your only way to sign in. Add another passkey first.', 'last_credential');
        }
        $n = $this->app->db->run('DELETE FROM webauthn_credentials WHERE id = ? AND user_id = ?', [$req->intParam('id'), $uid])->rowCount();
        if ($n === 0) {
            throw HttpError::notFound();
        }
        $this->app->audit->log('passkey.removed', $uid, $req);
        return Response::json(['passkeys' => $this->app->passkeys->listForUser($uid)]);
    }

    private function totpSetup(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $secret = Totp::generateSecret();
        $session = $this->app->session($req);
        // Pending secret is encrypted even in the session table.
        $session->data['totp_pending'] = Crypto::b64url($this->app->crypto->encrypt($secret, 'totp-pending'));
        $this->app->sessions->saveData($session);
        $uri = Totp::uri($secret, (string) $user['email'], (string) $this->app->config->get('app_name', 'RookeryList'));
        $qr = (new QRCode(new QROptions(['outputBase64' => true, 'svgUseFillAttributes' => true])))->render($uri);
        return Response::json(['secret' => trim(chunk_split(Totp::base32($secret), 4, ' ')), 'uri' => $uri, 'qr' => $qr]);
    }

    private function totpEnable(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $session = $this->app->session($req);
        $pending = $session->data['totp_pending'] ?? null;
        if (!is_string($pending)) {
            throw HttpError::badRequest('Please start authenticator setup again.', 'totp_not_started');
        }
        $secret = $this->app->crypto->decrypt(Crypto::b64urlDecode($pending), 'totp-pending');
        $step = Totp::verify($secret, $req->str('code', 10));
        if ($step === null) {
            throw HttpError::badRequest('That code is not right. Make sure the time on your phone is correct.', 'bad_code');
        }
        unset($session->data['totp_pending']);
        $this->app->sessions->saveData($session);
        $uid = (int) $user['id'];
        $this->app->db->run(
            'UPDATE users SET totp_secret_enc = ?, totp_enabled_at = UTC_TIMESTAMP(), totp_last_step = ? WHERE id = ?',
            [$this->app->crypto->encrypt($secret, 'totp'), $step, $uid]
        );
        $this->app->audit->log('totp.enabled', $uid, $req);
        $codes = $this->app->recoveryCodes->remaining($uid) === 0 ? $this->app->recoveryCodes->regenerate($uid) : null;
        return Response::json(['totpEnabled' => true, 'recoveryCodes' => $codes]);
    }

    private function totpDisable(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $uid = (int) $user['id'];
        if ($this->app->passkeys->count($uid) === 0) {
            throw HttpError::badRequest('Add a passkey before turning this off, or you will be locked out.', 'last_credential');
        }
        // Password sign-in always needs the authenticator code, so the password goes too.
        $this->app->db->run('UPDATE users SET totp_secret_enc = NULL, totp_enabled_at = NULL, totp_last_step = NULL, password_hash = NULL WHERE id = ?', [$uid]);
        $this->app->audit->log('totp.disabled', $uid, $req);
        return Response::json(['totpEnabled' => false, 'hasPassword' => false]);
    }

    private function passwordSet(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        if ($user['totp_enabled_at'] === null) {
            throw HttpError::badRequest('Set up an authenticator app first. Password sign-in always needs a code from it.', 'totp_required');
        }
        $hash = Passwords::hash($req->str('password', Passwords::MAX_LENGTH));
        $uid = (int) $user['id'];
        $this->app->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $uid]);
        $this->app->sessions->revokeAll($uid, $this->app->session?->id);
        $this->app->audit->log('password.set', $uid, $req);
        return Response::json(['hasPassword' => true]);
    }

    private function passwordRemove(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $uid = (int) $user['id'];
        if ($this->app->passkeys->count($uid) === 0) {
            throw HttpError::badRequest('Add a passkey before removing your password, or you will be locked out.', 'last_credential');
        }
        $this->app->db->run('UPDATE users SET password_hash = NULL WHERE id = ?', [$uid]);
        $this->app->audit->log('password.removed', $uid, $req);
        return Response::json(['hasPassword' => false]);
    }

    private function recoveryCodes(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $this->app->requireRecentAuth();
        $codes = $this->app->recoveryCodes->regenerate((int) $user['id']);
        $this->app->audit->log('recovery_codes.regenerated', (int) $user['id'], $req);
        return Response::json(['recoveryCodes' => $codes]);
    }

    private function sessionRevoke(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        if (!$this->app->sessions->revoke((int) $user['id'], $req->intParam('id'))) {
            throw HttpError::notFound();
        }
        return Response::noContent();
    }

    private function sessionRevokeOthers(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $n = $this->app->sessions->revokeAll((int) $user['id'], $this->app->session?->id);
        $this->app->audit->log('sessions.revoked_others', (int) $user['id'], $req, ['count' => $n]);
        return Response::json(['revoked' => $n]);
    }
}
