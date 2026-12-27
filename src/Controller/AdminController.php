<?php
declare(strict_types=1);

namespace Rookery\Controller;

use Rookery\App;
use Rookery\Auth\Users;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;

/** Administrator tools: invitations, recovery links, enabling/disabling accounts. */
final class AdminController
{
    public function __construct(private readonly App $app)
    {
    }

    public function routes(Router $r): void
    {
        $r->add('POST', '/api/admin/unlock/options', $this->unlockOptions(...));
        $r->add('POST', '/api/admin/unlock', $this->unlock(...));
        $r->add('POST', '/api/admin/lock', $this->lock(...));
        $r->add('GET', '/api/admin/users', $this->users(...));
        $r->add('GET', '/api/admin/about', $this->about(...));
        $r->add('GET', '/api/admin/invites', $this->invites(...));
        $r->add('DELETE', '/api/admin/invites/{id}', $this->revokeInvite(...));
        $r->add('POST', '/api/admin/users/{id}/recovery-link', $this->recoveryLink(...));
        $r->add('POST', '/api/admin/users/{id}/permissions', $this->permissions(...));
        $r->add('POST', '/api/admin/users/{id}/disable', fn (Request $q) => $this->setDisabled($q, true));
        $r->add('POST', '/api/admin/users/{id}/enable', fn (Request $q) => $this->setDisabled($q, false));
    }

    /** @return array<string, mixed> signed-in admin account (admin mode may still be locked) */
    private function adminAccount(Request $req): array
    {
        $user = $this->app->requireUser($req);
        if (!$user['is_admin']) {
            throw HttpError::forbidden('Only an administrator can do that.');
        }
        return $user;
    }

    private function unlockOptions(Request $req): Response
    {
        $user = $this->adminAccount($req);
        $opts = $this->app->passkeys->loginOptionsForUser((int) $user['id']);
        $session = $this->app->session($req);
        $session->data['unlock_challenge'] = $opts['challenge'];
        $session->data['unlock_challenge_at'] = time();
        $this->app->sessions->saveData($session);
        return Response::json(['publicKey' => $opts['options'], 'totpAvailable' => $user['totp_enabled_at'] !== null]);
    }

    /** Unlock admin mode with the admin's own passkey, or their authenticator code. */
    private function unlock(Request $req): Response
    {
        $user = $this->adminAccount($req);
        $uid = (int) $user['id'];
        $this->app->limiter->hit('admin_unlock', (string) $uid, 10, 900);
        $session = $this->app->session($req);
        $body = $req->json();

        if (isset($body['credential'])) {
            $challenge = AuthController::takeChallenge($session->data, 'unlock_challenge');
            $this->app->sessions->saveData($session);
            $ok = $this->app->passkeys->verifyLogin($req->arr('credential'), $challenge)['user'] === $uid;
            $method = 'passkey';
        } else {
            $ok = $this->app->consumeTotp($user, $req->str('code', 10));
            $method = 'totp';
        }
        if (!$ok) {
            $this->app->audit->log('admin.unlock_failed', $uid, $req, ['method' => $method]);
            throw HttpError::forbidden('That did not match your account.', 'admin_unlock_failed');
        }
        $session->data['admin_since'] = time();
        $session->data['admin_until'] = time() + App::ADMIN_IDLE;
        $this->app->sessions->saveData($session);
        $this->app->audit->log('admin.unlocked', $uid, $req, ['method' => $method]);
        return Response::json(['adminUnlockedUntil' => $session->data['admin_until']]);
    }

    private function lock(Request $req): Response
    {
        $this->adminAccount($req);
        $session = $this->app->session($req);
        unset($session->data['admin_since'], $session->data['admin_until']);
        $this->app->sessions->saveData($session);
        return Response::noContent();
    }

    /**
     * What is running: the release (stamped into VERSION by the deploy build), database schema,
     * PHP and MySQL versions. Admin-only: version numbers help attackers pick exploits.
     */
    private function about(Request $req): Response
    {
        $this->app->requireAdmin($req);
        return Response::json([
            'version' => App::version(),
            'schema'  => (string) $this->app->db->value('SELECT MAX(version) FROM schema_migrations'),
            'php'     => PHP_VERSION,
            'mysql'   => (string) $this->app->db->value('SELECT VERSION()'),
        ]);
    }

    private function users(Request $req): Response
    {
        $this->app->requireAdmin($req);
        $rows = $this->app->db->all(
            'SELECT u.id, u.email, u.display_name, u.is_admin, u.can_invite, u.disabled_at, u.created_at,
                    inv.display_name AS invited_by_name,
                    (u.totp_enabled_at IS NOT NULL) AS totp,
                    (SELECT COUNT(*) FROM webauthn_credentials c WHERE c.user_id = u.id) AS passkeys,
                    (SELECT MAX(s.last_seen_at) FROM sessions s WHERE s.user_id = u.id) AS last_seen
             FROM users u LEFT JOIN users inv ON inv.id = u.invited_by ORDER BY u.display_name'
        );
        return Response::json(['users' => array_map(fn ($u) => [
            'id' => (int) $u['id'], 'email' => $u['email'], 'displayName' => $u['display_name'],
            'isAdmin' => (bool) $u['is_admin'], 'canInvite' => (bool) $u['is_admin'] || (bool) $u['can_invite'],
            'invitedBy' => $u['invited_by_name'], 'disabled' => $u['disabled_at'] !== null,
            'createdAt' => $u['created_at'], 'lastSeenAt' => $u['last_seen'],
            'passkeys' => (int) $u['passkeys'], 'totp' => (bool) $u['totp'],
        ], $rows)]);
    }

    private function invites(Request $req): Response
    {
        $this->app->requireAdmin($req);
        return Response::json(['invites' => array_map(fn ($i) => [
            'id' => (int) $i['id'], 'purpose' => $i['purpose'], 'note' => $i['note'], 'email' => $i['email'],
            'makeAdmin' => (bool) $i['make_admin'], 'grantCanInvite' => (bool) $i['grant_can_invite'], 'createdAt' => $i['created_at'],
            'expiresAt' => $i['expires_at'], 'targetName' => $i['target_name'], 'createdBy' => $i['creator_name'],
        ], $this->app->invites->listPending())]);
    }

    private function revokeInvite(Request $req): Response
    {
        $this->app->requireAdmin($req);
        if (!$this->app->invites->revoke($req->intParam('id'))) {
            throw HttpError::notFound();
        }
        return Response::noContent();
    }

    private function recoveryLink(Request $req): Response
    {
        $admin = $this->app->requireAdmin($req);
        $target = $this->app->users->find($req->intParam('id'));
        if ($target === null) {
            throw HttpError::notFound();
        }
        $invite = $this->app->invites->create('recovery', (int) $admin['id'], null, false, (int) $target['id'], 86400);
        $this->app->audit->log('recovery_link.created', (int) $target['id'], $req, ['by' => (int) $admin['id']]);
        return Response::json(['link' => $invite['link'], 'expiresInHours' => 24], 201);
    }

    /** Grant/remove "can invite" and admin rights. Admins cannot change their own role (avoids locking everyone out). */
    private function permissions(Request $req): Response
    {
        $admin = $this->app->requireAdmin($req);
        $id = $req->intParam('id');
        if ($this->app->users->find($id) === null) {
            throw HttpError::notFound();
        }
        $body = $req->json();
        $changes = [];
        if (array_key_exists('isAdmin', $body)) {
            if ($id === (int) $admin['id']) {
                throw HttpError::badRequest('You cannot change your own administrator status.');
            }
            $changes['is_admin'] = (bool) $body['isAdmin'];
        }
        if (array_key_exists('canInvite', $body)) {
            $changes['can_invite'] = (bool) $body['canInvite'];
        }
        if ($changes === []) {
            throw HttpError::badRequest('Nothing to change.');
        }
        foreach ($changes as $col => $val) {
            $this->app->db->run("UPDATE users SET $col = ? WHERE id = ?", [$val ? 1 : 0, $id]);
        }
        $updated = (array) $this->app->users->find($id);
        $revoked = Users::canInvite($updated) ? 0 : $this->app->invites->revokeAllBy($id);
        $this->app->audit->log('user.permissions_changed', $id, $req, ['by' => (int) $admin['id'], 'changes' => $changes, 'invitesCancelled' => $revoked]);
        return Response::json(['user' => Users::publicView($updated), 'invitesCancelled' => $revoked]);
    }

    private function setDisabled(Request $req, bool $disabled): Response
    {
        $admin = $this->app->requireAdmin($req);
        $id = $req->intParam('id');
        if ($id === (int) $admin['id']) {
            throw HttpError::badRequest('You cannot disable your own account.');
        }
        $n = $this->app->db->run('UPDATE users SET disabled_at = ' . ($disabled ? 'UTC_TIMESTAMP()' : 'NULL') . ' WHERE id = ?', [$id])->rowCount();
        if ($n === 0 && $this->app->users->find($id) === null) {
            throw HttpError::notFound();
        }
        $moved = [];
        if ($disabled) {
            $this->app->sessions->revokeAll($id);
            $this->app->invites->revokeAllBy($id);
            // Shared lists must never be left without an active owner: each passes to its
            // longest-standing member automatically. The admin never picks or sees them.
            $moved = $this->app->sharing()->succession($id);
        }
        $this->app->audit->log($disabled ? 'user.disabled' : 'user.enabled', $id, $req, ['by' => (int) $admin['id']]);
        foreach ($moved as $m) {
            $this->app->audit->log('list.succession', $m['newOwnerId'], $req, ['list' => $m['listId'], 'from' => $id]);
        }
        return Response::noContent();
    }
}
