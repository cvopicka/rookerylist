# Architecture

How RookeryList is built: for developers and anyone reviewing its security.

## Architecture

```
Browser (vanilla JS ES modules, no build step)
   │  JSON over HTTPS, same-origin, cookie session + CSRF header
   ▼
public/index.php ── front controller ── src/App.php (pipeline: CSRF/origin guard → router → controllers)
   │                                         │
   │                                         ├─ src/Auth/*      sessions, passkeys, invites, users, audit
   │                                         ├─ src/Security/*  crypto, TOTP, passwords, rate limits, recovery codes
   │                                         └─ src/Controller/* HTTP endpoints
   ▼
MySQL 8.4 (InnoDB, utf8mb4, all times UTC)
```

- **No framework**: a small (~3k lines incl. UI) codebase that is easy to audit. Dependencies are kept to
  [`lbuchs/webauthn`](https://github.com/lbuchs/WebAuthn) (MIT) and
  [`chillerlan/php-qrcode`](https://github.com/chillerlan/php-qrcode) (MIT/Apache-2.0).
- **Document root is `public/`**, so `src/`, `config/`, `vendor/` and `migrations/` are never web-reachable.
- **Client routing uses the URL fragment** (`#/settings`, `#/join/<token>`). Invite tokens in the
  fragment are never sent to the server or written to access logs.

## Security model

| Concern | Approach |
|---|---|
| Primary auth | WebAuthn passkeys, discoverable credentials, `userVerification: required`, attestation `none`. The library's origin check only suffix-matches, so we **also** require an exact origin match ([src/Auth/Passkeys.php](../src/Auth/Passkeys.php)). |
| Fallback auth | Argon2id password, only usable with TOTP (RFC 6238, ±1 step, replay-blocked via `totp_last_step` with a conditional update). Recovery codes as a TOTP substitute. |
| Sessions | 256-bit random token in an `HttpOnly; SameSite=Strict; Secure` cookie (`__Host-` prefix on HTTPS). Only SHA-256 of the token is stored. Rotated on every sign-in. 30-day idle / 90-day absolute expiry. |
| CSRF | Every non-GET request must have `Origin` = app origin **and** `X-CSRF-Token` = the session's token. |
| Sensitive changes | Require a sign-in within the last 15 minutes (`reauth_required` → client re-prompts the passkey). |
| Admin mode | Admin accounts start every session **locked** (`admin_locked`). Unlocking needs the admin's own passkey or a fresh TOTP code; it stays unlocked for 15 min of activity, 60 min maximum, and can be locked manually. A stolen session cookie therefore carries no admin power unless admin mode happened to be unlocked. |
| Secrets at rest | TOTP secrets encrypted with libsodium `secretbox` under a key derived from `app_key`. Recovery codes stored as HMAC-SHA256. Invite tokens stored as SHA-256. |
| Uploads | JPEG only, ≤4 MB, ≤4096 px, metadata stripped server-side, random file names outside the web root, served with `private` caching after an access check, 60 uploads/hour/user. |
| Brute force | Fixed-window rate limits per IP and per account; constant-time password check for unknown accounts. |
| Browser hardening | Strict CSP (`script-src 'self'`, no inline script), `frame-ancestors 'none'`, HSTS, `nosniff`, `no-referrer`, COOP/CORP. The UI never uses `innerHTML` with data. |
| Lockout safety | You can't remove your last passkey unless password + TOTP are set, and you can't turn off TOTP without a passkey. |

Report vulnerabilities privately: see [SECURITY.md](../SECURITY.md).

## Configuration

Copy [config/config.example.php](../config/config.example.php) to `config/config.local.php` (gitignored)
and fill it in. Generate the key with `php bin/rookery key:generate`.

| Key | Meaning |
|---|---|
| `app_url` | Public URL, e.g. `https://lists.example.com` (used for the Origin check and invite links) |
| `rp_id` | Passkey relying-party ID: the bare hostname. **Changing it invalidates all passkeys.** |
| `app_key` | 32 random bytes, base64. **Back it up.** Losing it disables authenticator codes and recovery codes (passkeys keep working). |
| `db` | PDO DSN, user, password: the **runtime** user (data only: `SELECT, INSERT, UPDATE, DELETE`) |
| `db_migrate` | optional `{user, password}` used only by `bin/rookery migrate` (schema grants) |
| `session_idle_ttl`, `session_absolute_ttl`, `reauth_window` | Seconds |
| `member_invite_cap` | Max open sign-up links a non-admin member may have at once (default 3) |
| `upload_dir` | Photo storage directory (default `storage/uploads`; deploys link it to `data/uploads`) |
| `trust_proxy` | Only `true` behind a reverse proxy you control (uses `X-Forwarded-For`) |

The config path can be overridden with the `ROOKERY_CONFIG` environment variable.

## CLI

```
php bin/rookery key:generate            new app_key
php bin/rookery migrate                 apply pending migrations
php bin/rookery invite [--admin] [--can-invite] [--email=ADDRESS] [--note=TEXT] [--days=N]
php bin/rookery recovery-link EMAIL     24h link to add a new passkey to an account
php bin/rookery users                   list accounts
php bin/rookery cleanup                 purge expired sessions / rate-limit rows
```

## Database

Migrations live in [migrations/](../migrations/) as plain SQL, applied in filename order and recorded in
`schema_migrations`. The migrator splits on `;`, so never put a semicolon inside a comment or string literal.
The connection forces `time_zone = '+00:00'` and strict SQL mode.

| Table | Purpose |
|---|---|
| `users` | accounts; `webauthn_handle` is a random opaque ID given to authenticators; `can_invite`, `invited_by` |
| `webauthn_credentials` | passkeys (credential ID, PEM public key, sign counter) |
| `sessions` | server-side sessions (token hash, CSRF token, ceremony state JSON) |
| `invites` | single-use sign-up and recovery links (token hash) |
| `item_photos` | photo metadata; file at `upload_dir/<path>` |
| `recovery_codes` | one-time backup codes (HMAC) |
| `rate_limits` | fixed-window counters |
| `audit_log` | security events |
| `lists` | lists: `owner_id`, kind (`normal`/`staples`), auto-clear days, `rev` (change counter for polling), `deleted_at` = in trash. `position`/`sort_mode`/`show_in_all` are pre-v0.3 leftovers (now per member) |
| `list_members` | everyone on a list (owner included) and their own settings: position, sort mode, show in Everything, `hidden_at` |
| `list_shares` | single-use join links for a list (token hash, 7-day expiry, used by) |
| `notices` | short messages for one person (joined / left / removed / handed a list) |
| `items` | items and steps (`parent_id`); completion, due date, notes, `version` for future sync |
| `list_items` | which lists an item is on (an item may be on several: "linked items"), manual position, `deleted_at` = in that list's trash |

Removing an item from a list trashes only that link. Purging (after 7 days, or "Delete now") hard-deletes
the link; an item left on no list at all is then deleted with its steps.

## API

All endpoints are under `/api`, JSON in and out. Errors are `{"error": "<code>", "message": "<human text>"}`.

| Method | Path | Notes |
|---|---|---|
| GET | `/session` | auth state + CSRF token (creates an anonymous session); `version` when signed in |
| GET | `/about`, `/guide` | signed in: release version + library credits (names, licenses); the user guide text (admin part for admins only) |
| POST | `/auth/passkey/options`, `/auth/passkey/verify` | passkey sign-in |
| POST | `/auth/password`, `/auth/second-factor` | password, then TOTP or recovery code |
| POST | `/auth/logout` | |
| POST | `/invites/check`, `/invites/options`, `/invites/complete` | redeem sign-up or recovery link |
| POST | `/invites` | create a sign-up link `{note?, email?, days?, makeAdmin?, grantCanInvite?}` (admins, or members with "can invite"; capped for members) |
| GET/DELETE | `/invites/mine[/{id}]` | your own open sign-up links |
| GET/PATCH | `/account` | profile, passkeys, sessions, activity |
| PUT | `/account/email` | change your email (recent sign-in required) |
| POST | `/account/device-link` | "Add a device" link + QR (recent sign-in required) |
| POST/PATCH/DELETE | `/account/passkeys[/{id}]`, `/account/passkeys/options` | manage passkeys |
| POST/DELETE | `/account/totp/setup`, `/account/totp/enable`, `/account/totp` | authenticator app |
| PUT/DELETE | `/account/password` | requires TOTP |
| POST | `/account/recovery-codes` | regenerate |
| DELETE/POST | `/account/sessions/{id}`, `/account/sessions/revoke-others` | |
| POST | `/admin/unlock/options`, `/admin/unlock`, `/admin/lock` | admin mode (`{credential}` or `{code}`) |
| GET/POST | `/lists`, `/lists/reorder` | lists you are on (counts, `isOwner`, `memberCount`, `hidden`, `rev`); create; reorder `{ids}` (yours only) |
| GET | `/everything` | all open items from your lists with `showInAll` (not hidden) |
| POST | `/search` | `{q}`: items on lists you are on (hidden and completed too, never trash) whose title, notes or a step contain every word; accent/case-insensitive; max 200, `more` flag. POST keeps search words out of access logs |
| GET/PATCH/DELETE | `/lists/{id}` | list with all items + steps; `name`/`autoClearDays`/`kind` (owner), `sortMode`/`showInAll`/`hidden` (your own); delete (owner) |
| POST | `/lists/{id}/import` | `{items:[{title, notes, completedAt, addedAt, dueDate, important, steps:[{title, completedAt}]}]}` (≤ 500): your own list only; repeats combined with what is there → `{added, combined, ids}` (ids: the item each input became, in order; null = skipped) |
| POST | `/lists/{id}/items/{item}/import-photo` | raw JPEG: a photo from a full backup onto an item on your own list; one the item already has is skipped → `{photo, duplicate}` (separate allowance: 2,000/hour) |
| POST | `/lists/{id}/merge` | `{intoListId}`: move this list's items into another (this one: yours, unshared, not private; same type); then trash it |
| GET | `/changes` | `{lists: [{id, rev}], notices: n}` for cheap polling |
| POST | `/lists/{id}/share` | owner: new single-use join link + QR (7 days) |
| GET | `/lists/{id}/members` | people on the list (display names); owner also gets unused links |
| DELETE | `/lists/{id}/shares/{share}`, `/lists/{id}/members/{user}` | owner cancels a link / removes someone; your own id = leave |
| POST | `/lists/{id}/transfer` | owner: `{userId, leave?}` hand the list to a member (and leave it) |
| POST | `/list-shares/check`, `/list-shares/accept` | `{token}` (signed in): what the link is for (+ `mergeCandidate`: your own unshared same-name list); join, optionally `{mergeFrom}` to move that list's items in (all-or-nothing) |
| GET / POST | `/notices`, `/notices/{id}/dismiss` | your unread notices |
| POST | `/lists/{id}/items`, `/lists/{id}/reorder`, `/lists/{id}/clear-completed` | add item; manual order (`{ids}`); clear |
| DELETE | `/lists/{id}/items/{item}` | move to this list's trash |
| GET/DELETE | `/lists/{id}/trash` | trashed items; empty trash (owner) |
| POST/DELETE | `/lists/{id}/trash/{item}/restore`, `/lists/{id}/trash/{item}` | restore; delete now (owner) |
| GET / POST | `/trash/lists`, `/lists/{id}/restore` | deleted lists; restore (owner) |
| POST | `/lists/{id}/items/{item}/move`, `.../copy` | `{toListId}` |
| POST | `/lists/{id}/items/{item}/separate` | turn a linked item into an independent copy on this list |
| GET | `/lists/{id}/similar` | look-alike groups on this list + pairs marked different |
| POST | `/lists/{id}/similar/merge`, `/similar/different`, `/similar/undo` | merge `{keep, merge[], different[]}`; mark `{ids[]}` different; undo `{key}` |
| POST | `/lists/{id}/items/{item}/use-instead` | "Use Kibble": `{instead}`; the just-added item to the trash, the other to the top (adding returns `lookAlike`) |
| POST | `/lists/{id}/items/{item}/add-to` | Staples: `{toListId}` → `status` `added` / `reopened` / `already` |
| PATCH | `/items/{item}` | `{title?, notes?, dueDate?, important?, completed?}` (items and steps) |
| POST/DELETE | `/items/{item}/steps`, `/items/{item}/steps/reorder`, `/items/{step}` | steps |
| POST | `/items/{item}/photos` | raw `image/jpeg` body |
| GET/DELETE | `/photos/{id}` | the image (access-checked) / delete |
| GET/POST/DELETE | `/admin/users`, `/admin/invites[/{id}]`, `/admin/users/{id}/{recovery-link,permissions,disable,enable}` | admin only; `permissions` takes `{canInvite?, isAdmin?}` (not on yourself) |

## Project layout

```
bin/rookery            CLI
config/                example + dev config (real config is config.local.php, gitignored)
docker/, docker-compose.yml   local dev stack
docs/                  USER_GUIDE (plain language), DEPLOY, BACKUP, gitea-runner/
migrations/            SQL migrations
public/                web root: index.php, .htaccess, assets/, manifest
scripts/               deploy-remote.sh (runs on the server)
src/                   PHP application (PSR-4 namespace Rookery\)
templates/app.html     SPA shell
tests/                 PHPUnit unit + integration tests
.githooks/pre-commit   gitleaks + private denylist
.gitea/workflows/      CI/CD
```
