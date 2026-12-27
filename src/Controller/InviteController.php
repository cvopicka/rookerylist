<?php
declare(strict_types=1);

namespace Rookery\Controller;

use Rookery\App;
use Rookery\Auth\Users;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;
use Rookery\Security\Crypto;

/** Redeeming sign-up invitations and account-recovery links (both end by creating a passkey). */
final class InviteController
{
    public function __construct(private readonly App $app)
    {
    }

    public function routes(Router $r): void
    {
        $r->add('POST', '/api/invites/check', $this->check(...));
        $r->add('POST', '/api/invites/options', $this->options(...));
        $r->add('POST', '/api/invites/complete', $this->complete(...));
        $r->add('POST', '/api/invites', $this->create(...));
        $r->add('GET', '/api/invites/mine', $this->mine(...));
        $r->add('DELETE', '/api/invites/mine/{id}', $this->revokeMine(...));
    }

    /** Create a sign-up link. Admins: unlimited, may grant admin. Members with "can invite": capped, never admin. */
    private function create(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        if (!Users::canInvite($user)) {
            throw HttpError::forbidden('Ask an administrator if you would like to invite someone.', 'invite_not_allowed');
        }
        $isAdmin = (bool) $user['is_admin'];
        if ($isAdmin) {
            $this->app->requireAdmin($req); // admin mode must be unlocked
        }
        $makeAdmin = (bool) ($req->json()['makeAdmin'] ?? false);
        if ($makeAdmin && !$isAdmin) {
            throw HttpError::forbidden('Only an administrator can invite another administrator.', 'invite_not_allowed');
        }
        // Only admins may hand out invite rights, otherwise invitations could chain without limit.
        $grantCanInvite = (bool) ($req->json()['grantCanInvite'] ?? false);
        if ($grantCanInvite && !$isAdmin) {
            throw HttpError::forbidden('Only an administrator can let new people invite others.', 'invite_not_allowed');
        }
        $uid = (int) $user['id'];
        if (!$isAdmin) {
            $this->app->limiter->hit('invite_create', (string) $uid, 10, 86400);
            $cap = $this->app->config->int('member_invite_cap', 3);
            if ($this->app->invites->countOpenBy($uid) >= $cap) {
                throw new HttpError(409, 'invite_cap_reached', "You already have $cap open invitations. Cancel one or wait until it is used.");
            }
        }
        $days = max(1, min(30, (int) ($req->json()['days'] ?? 7)));
        $note = $req->str('note', 100, false) ?: null;
        $email = $req->str('email', 254, false);
        if ($email !== '') {
            $email = Users::normalizeEmail($email);
            if ($this->app->users->findByEmail($email) !== null) {
                throw new HttpError(409, 'email_taken', 'Someone already has an account with that email address.');
            }
        }
        $invite = $this->app->invites->create('signup', $uid, $note, $makeAdmin, null, $days * 86400, $grantCanInvite, $email ?: null);
        $this->app->audit->log('invite.created', $uid, $req, ['invite' => $invite['id'], 'admin' => $makeAdmin, 'canInvite' => $grantCanInvite]);
        return Response::json(['link' => $invite['link'], 'expiresInDays' => $days], 201);
    }

    private function mine(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        $isAdmin = (bool) $user['is_admin'];
        return Response::json([
            'canInvite' => Users::canInvite($user),
            'cap' => $isAdmin ? null : $this->app->config->int('member_invite_cap', 3),
            'invites' => array_map(fn ($i) => [
                'id' => (int) $i['id'], 'note' => $i['note'], 'email' => $i['email'], 'createdAt' => $i['created_at'], 'expiresAt' => $i['expires_at'],
            ], $this->app->invites->listPending((int) $user['id'])),
        ]);
    }

    private function revokeMine(Request $req): Response
    {
        $user = $this->app->requireUser($req);
        if (!$this->app->invites->revoke($req->intParam('id'), (int) $user['id'])) {
            throw HttpError::notFound();
        }
        return Response::noContent();
    }

    /** @return array<string, mixed> */
    private function validInvite(Request $req): array
    {
        $this->app->limiter->hit('invite', $req->ip, 30, 3600);
        $invite = $this->app->invites->findValid($req->str('token', 64));
        if ($invite === null) {
            throw new HttpError(404, 'invite_invalid', 'This link is no longer valid. It may have expired or already been used. Ask for a new one.');
        }
        return $invite;
    }

    private function check(Request $req): Response
    {
        $invite = $this->validInvite($req);
        $target = $invite['target_user_id'] !== null ? $this->app->users->find((int) $invite['target_user_id']) : null;
        return Response::json([
            'purpose' => $invite['purpose'],
            'note' => $invite['note'],
            'displayName' => $target['display_name'] ?? null,
            // Locked invites: the sign-up form shows this address and does not let it change.
            'email' => $invite['purpose'] === 'signup' ? $invite['email'] : null,
            'expiresAt' => $invite['expires_at'],
        ]);
    }

    private function options(Request $req): Response
    {
        $invite = $this->validInvite($req);
        $session = $this->app->session($req);

        if ($invite['purpose'] === 'recovery' || $invite['purpose'] === 'device') {
            $user = $this->app->users->find((int) $invite['target_user_id']);
            if ($user === null || $user['disabled_at'] !== null) {
                throw new HttpError(404, 'invite_invalid', 'This link is no longer valid.');
            }
            $opts = $this->app->passkeys->registrationOptions($user);
            $session->data['reg'] = ['invite' => (int) $invite['id'], 'purpose' => $invite['purpose']];
        } else {
            // A locked invite always uses its own address, whatever the browser sends.
            $email = $invite['email'] !== null ? (string) $invite['email'] : Users::normalizeEmail($req->str('email', 254));
            $name = Users::validateDisplayName($req->str('displayName', 100));
            if ($this->app->users->findByEmail($email) !== null) {
                throw new HttpError(409, 'email_taken', 'That email address already has an account.');
            }
            $handle = random_bytes(32);
            $opts = $this->app->passkeys->registrationOptionsFor($handle, $email, $name);
            $session->data['reg'] = ['invite' => (int) $invite['id'], 'email' => $email, 'name' => $name, 'handle' => Crypto::b64url($handle)];
        }
        $session->data['reg_challenge'] = $opts['challenge'];
        $session->data['reg_challenge_at'] = time();
        $this->app->sessions->saveData($session);
        return Response::json(['publicKey' => $opts['options']]);
    }

    private function complete(Request $req): Response
    {
        $this->app->limiter->hit('invite', $req->ip, 30, 3600);
        $session = $this->app->session($req);
        $reg = $session->data['reg'] ?? null;
        $challenge = AuthController::takeChallenge($session->data, 'reg_challenge');
        unset($session->data['reg']);
        $this->app->sessions->saveData($session);
        if (!is_array($reg)) {
            throw HttpError::badRequest('Please start again from your link.', 'challenge_expired');
        }
        $token = $req->str('token', 64);
        $passkeyName = mb_substr($req->str('passkeyName', 100, false) ?: 'My passkey', 0, 100);
        $verified = $this->app->passkeys->verifyRegistration($req->arr('credential'), $challenge);

        $done = $this->app->db->transaction(function () use ($token, $reg, $verified, $passkeyName): array {
            $invite = $this->app->invites->findValid($token, true);
            if ($invite === null || (int) $invite['id'] !== (int) $reg['invite']) {
                throw new HttpError(404, 'invite_invalid', 'This link is no longer valid.');
            }
            if ($invite['purpose'] === 'recovery') {
                $userId = (int) $invite['target_user_id'];
                // Recovery means a device may be lost: sign out everywhere else. Each of the
                // person's other ways in will then ask whether this was really them.
                $this->app->sessions->revokeAll($userId);
            } elseif ($invite['purpose'] === 'device') {
                $userId = (int) $invite['target_user_id']; // adding a device: other sessions stay
            } else {
                $userId = $this->app->users->create(
                    $reg['email'], $reg['name'], (bool) $invite['make_admin'], Crypto::b64urlDecode($reg['handle']),
                    $invite['created_by'] !== null ? (int) $invite['created_by'] : null,
                    (bool) $invite['grant_can_invite'],
                );
            }
            $credentialId = $this->app->passkeys->store($userId, $verified, $passkeyName);
            if ($invite['purpose'] === 'recovery') {
                $this->app->recoveryAlerts->record($userId, $credentialId, $invite);
            }
            $this->app->invites->markUsed((int) $invite['id'], $userId);
            return [$userId, $credentialId];
        });
        [$userId, $credentialId] = [(int) $done[0], (int) $done[1]];

        $this->app->startUserSession($req, $userId, 'passkey:' . $credentialId);
        $event = isset($reg['email']) ? 'account.created' : (($reg['purpose'] ?? '') === 'device' ? 'device.added' : 'account.recovered');
        $this->app->audit->log($event, $userId, $req, ['passkey' => $passkeyName]);
        $user = (array) $this->app->users->find($userId);
        return Response::json([
            'authenticated' => true,
            'user' => Users::publicView($user),
            'csrfToken' => $this->app->session?->csrfToken,
        ]);
    }
}
