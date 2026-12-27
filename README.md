# RookeryList 🐧

Self-hosted, shareable to-do lists for a small group of people, built so you
never have to migrate your lists again. Runs on ordinary PHP shared hosting
with MySQL, installs on Android and desktop as a Progressive Web App, and uses
passkeys for sign-in.

> **Status: v0.2 (lists, trash, photos).** Staples lists and sharing are next.
> See [Roadmap](#roadmap). For non-technical instructions see [docs/USER_GUIDE.md](docs/USER_GUIDE.md).

## Features (current)

What the app must do and why, with stable IDs: [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md).

- **Lists and items**: title, notes, due date, important ⭐, and **steps** (sub-items). Quick-add for
  shopping-style entry. Completed items stay in a collapsible **Completed** section and can be brought back
  with one tap. Completing an item completes its steps; bringing it back re-opens them.
- **Sharing** (👥): the owner invites someone with a single-use link or QR code (valid 7 days; the
  person must already have an account and be signed in; nobody can look up who has an account, and members
  see each other's display names only, never emails). Everyone on a list can add, edit, check off and remove
  items; only the owner renames, deletes, clears completed, changes auto-delete/type, invites or removes
  people. Members can **hide** or **leave** a list. The owner can **make someone else the owner**; deleting a
  shared list offers "Give it to … instead" or "Delete for everyone". If an owner's account is disabled, each
  shared list passes automatically to its longest-standing active member (notice + audit entry);
  administrators never see or move anyone's lists. Shared lists show "added by" / "✓ name" quietly ("added by Ana + Ben" when several asked; each person can hide names in Settings).
  Sort order, list order, "Show in Everything" and hidden are **per person**. Joining when you already have
  an unshared list with the same name offers **"Join and move my items in"** (duplicates combined, items
  stay with the owner's list, your empty list goes to the trash) or **"Join and keep both"**; a shared list
  whose name clashes with one of yours is shown as **"Costco · Ben's"** everywhere. Short notices tell you when
  someone joins, leaves, removes you or hands you a list.
- **🔍 Search** across every list you are on (shared and hidden ones too), including completed items:
  titles, notes and steps, ignoring case and accents ("jalapeno" finds "Jalapeño"). Results are grouped by
  list with matches highlighted; Back from an item returns to the results.
- **Send a backup or a list** (share sheet, decided 2026-11-26): on phones, *Download your lists* also has
  **Send…**, which hands the file to the phone's Share (Gmail, Messages, Drive…); you choose who gets it and press
  Send. JSON goes as `…-backup.txt` and Markdown as `…-lists.txt` (Android only shares text, CSV, PDF and
  images, and wrongly says yes when asked about .json); the import reads a backup by its contents. Each list's
  Options has **📤 Send this list**: what's still to do as plain text (☐ Milk). Without a share sheet it is
  copied. RookeryList never sends email, stores no mailbox password, and has no backup schedule or reminders:
  the button is there when you want it.
- **Download your lists**: Settings → *Your lists in a file* → *Download your lists*. Tick lists (all you're on,
  shared ones marked with whose they are), then JSON (complete, and RookeryList can bring it back in), Markdown,
  CSV (formula-safe, opens in a spreadsheet) or a **full backup .zip** (all three, one Markdown file per list for
  notes apps like Obsidian or Joplin, and every photo). Markdown shows each list's open items, then a *Completed* section. Built in
  the browser from the same data the app loads, so no new server endpoint; nobody's name is in the file except
  whose list it is. Bringing a download back in reads the JSON (or the JSON inside the .zip); 📌 staples lists
  come back as new staples lists (unticked if you already have one by that name), and photos come back from
  the .zip (a photo the item already has is skipped, so bringing a backup in twice doubles nothing).
- **Import from CSV**: our own CSV download, classic Outlook's tasks export, or any spreadsheet saved as CSV
  with a *Title* (or *Subject*) column. Optional columns: List, Done/Status, Completed, Due, Important/Priority,
  Notes, Steps, Added. Dates like 3/4/2026 follow this computer's day/month order (13/4/2026 is read either
  way). Without a List column, the file name becomes the list name.
- **Markdown is deliberately not imported** (decided 2026-11-26): it is written for people, and reading it back
  would mean guessing, which could bring in wrong data.
- **Import from Microsoft To Do (files only)**: Settings → *Bring in lists from a file* reads a To Do export file in
  the browser (RookeryList never connects to anyone's Microsoft account), previews each list ("3,801 tasks →
  2,088 items"), lets you tick lists and choose *new list* or *add to my existing one*, then sends items in
  small batches. Repeats are combined (one item per title; open if any copy is open; notes and steps combined),
  completed history comes in for search, and importing the same file again doubles nothing. Lists that are
  mostly repeating reminders start unticked. Reads the export from `tools/ms-todo-export.php` today;
  Microsoft's own export gets a reader once it exists.
- **Works offline**: while online the app keeps a copy of every list you're on (IndexedDB, refreshed
  every minute while open, only changed lists re-downloaded); a service worker keeps the app itself. With no
  connection (or the host down) it opens from that copy under a slim amber **📴 Offline** bar. Adding,
  checking off and editing items still work: those changes wait in an outbox on the device (marked ⏳) and
  are sent in order when the server is back ("All caught up ✓"). A change that can no longer apply (the item
  was removed meanwhile) is listed, never dropped silently. New lists, photos, sharing and account changes
  need a connection. Signing out wipes the copy (with a warning if changes are still waiting); another
  account signing in on the device wipes it too.
- **Near-live updates**: an open list (and the Lists page) asks the server every 15 s, and when you return to
  the app, whether anything changed (a cheap per-list change counter) and reloads only then. No long-lived
  connections, so it works on shared hosting.
- **🐧 Everything**: one view of every open item from all shopping lists that have "Show in Everything" on
  for you (default on; staples and hidden lists never). Linked items appear once with all their lists. Lists can be **dragged** into
  any order on the Lists page.
- **Sorting** per list: newest first (default), drag to reorder, A to Z, due date, important first.
- **Move / copy** items between lists (copies are independent and include steps). On someone else's shared
  list members can copy but not move (moving has no trash/undo).
- **🔒 Private lists**: an owner option on unshared lists; a private list can't be shared or merged away.
- **Merge lists**: Options → "Merge into another list…" moves everything into the list you keep (duplicates
  combined) and trashes the empty one. The list merged away must be yours, unshared and not private.
- **Similar items**: Options → "Find similar items" suggests look-alikes on a list (Kibble / Kibbles / Puppy Kibble);
  you merge them into one (the rest go to the trash) or mark them different. Nothing merges by itself.
  Adding a look-alike asks "Looks like Kibble": use that one, or keep both.
- **Cleanup**: "Clear completed" on demand, and an optional per-list auto-delete of completed items
  (off by default).
- **Trash**: nothing is deleted immediately. Removed items, cleared/auto-cleared completed items and
  deleted lists go to a trash, restorable (with Undo right after) for **7 days**, then purged by
  housekeeping. Only the owner can delete from the trash early.
- **Staples lists** (📌): lists of things you buy again and again. Staples are never checked off; **Add to…**
  copies one onto a shopping list (notes, steps and photos included), remembering the last list used.
  If it is already open there nothing changes; if it was completed there it comes back; if it is already
  waiting on another shopping list, the **same item** is linked onto this list too (checking it off anywhere
  checks it off everywhere). Copies show
  `📌 <staples list>`; staples show `on <list>` while a copy is open.
- **Photos** (up to 4 per item): the browser shrinks photos to ≤1600 px and re-encodes them as JPEG
  (dropping EXIF/GPS); the server verifies the JPEG, strips any remaining metadata segments (no GD/Imagick
  needed), stores it outside the web root under a random name, and serves it only through an
  access-checked endpoint. Photos follow their item into the trash and are deleted from disk on purge.
- **No duplicates per list**: adding a title that is already on the list (case/accent-insensitive) bumps the
  existing item to the top and brings it back if completed, instead of creating a second one.
- **Same item, several stores**: adding a title that is already open on another of your shopping lists (yours
  or shared with you) puts
  that **same item** on this list too (a linked item: check it off anywhere, done everywhere). "Keep
  separate" splits it into an independent copy. Removing it takes it off one list, or "Remove from all lists".
- **"Also check off…"**: ticking off a step or item offers (never forces) to tick off same-named open
  steps/items on the same list and same-named separate items on your other lists.
- **Steps on the list**: steps show under their item and can be ticked there; ticking the last step
  completes the item, un-ticking one re-opens it. Open counts include open steps (not their parent).

- **Passkey sign-in** (WebAuthn, user verification required): fingerprint, face or screen lock; phishing-resistant.
- **Fallback sign-in**: password (Argon2id) **plus** authenticator-app code (TOTP). There is no password-only sign-in.
- **One-time recovery codes** (HMAC-stored) and admin-issued **recovery links**.
- **Add a device**: a signed-in user (recent sign-in required) gets a QR code with a single-use, 10-minute
  link that creates a passkey on another phone/computer for the same account. Only the newest link works;
  other sessions stay signed in. (Phone → computer also works natively via the passkey "use a phone" QR.)
- **Invite-only accounts**: no public registration. Roles: *member* and *admin*, plus a per-member
  **"can invite"** permission (off by default). Members who may invite are capped at
  `member_invite_cap` open invitations and can never create admin invites; every account records who invited it.
  Admin invitations can pre-grant "can invite" to the new person. Any invitation can be **locked to an
  email address**; the server then ignores whatever address the browser sends. Users can change their
  own email later (re-auth required, old and new address recorded in the audit log). Email ownership is
  not verified by mail: email is a contact/username, never a sign-in or recovery channel.
- **Session management**: see every signed-in device, sign out one or all.
- **Lockout warnings** (`GET /api/account/safety`): banners on the Lists page when you can sign in on only
  one device, use an authenticator app but have fewer than 3 recovery codes, or are the only active
  administrator. Each banner links straight to the card that fixes it (`#/settings/recovery`, etc.).
  "Later" snoozes one for 14 days on that device; it returns until fixed.
- **Recovery links are never quiet** (v0.6.9): the same `safety` answer lists unused recovery links made for
  you (`DELETE /api/account/recovery-links/{id}` cancels one) and used ones this sign-in method hasn't
  answered (`POST /api/account/recovery-alerts/{id}/ok` or `/remove`). Each session remembers how it signed
  in (`passkey:<id>` or `password`), so the passkey a link made can only answer for itself.
- **Security activity log** per user (sign-ins, failures, credential changes).
- **Rate limiting** on every authentication endpoint (MySQL-backed, no Redis needed).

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
| Primary auth | WebAuthn passkeys, discoverable credentials, `userVerification: required`, attestation `none`. The library's origin check only suffix-matches, so we **also** require an exact origin match ([src/Auth/Passkeys.php](src/Auth/Passkeys.php)). |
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

Report vulnerabilities privately: see [SECURITY.md](SECURITY.md).

## Requirements

- PHP **8.3+** (8.4 recommended) with `pdo_mysql`, `sodium`, `openssl`, `json`, `mbstring`
- MySQL **8.0+** (developed on 8.4) or MariaDB **11.4.5+**. CI runs every test on both; same-title matching, search and
  sorting are proven identical (`tests/Integration/CollationParityTest.php`). Older MariaDB (10.x, 11.4.0–11.4.4) lacks the
  `utf8mb4_0900_ai_ci` collation and is refused by setup.
- HTTPS (passkeys require a secure context; `localhost` is allowed for development)
- Apache with `mod_rewrite` (and ideally `mod_headers`), or an equivalent nginx config

## Local development

Requires Docker.

```bash
git config core.hooksPath .githooks      # enable the secret-scanning pre-commit hook (once per clone)
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 install
docker compose up -d                      # PHP 8.4 + Apache on http://localhost:8088, MySQL 8.4 on 127.0.0.1:33306
docker compose exec app php bin/rookery migrate
docker compose exec app php bin/rookery invite --admin     # prints a sign-up link: open it in Chrome
```

`config/config.dev.php` holds **throwaway** development values only.

### Tests and checks

```bash
# one-time: a disposable test database (ALL TABLES IN IT ARE DROPPED by the tests)
docker compose exec db mysql -uroot -prookery-dev-root \
  -e "CREATE DATABASE IF NOT EXISTS rookery_test; GRANT ALL ON rookery_test.* TO 'rookery'@'%';"

docker compose exec \
  -e ROOKERY_TEST_DSN='mysql:host=db;dbname=rookery_test;charset=utf8mb4' \
  -e ROOKERY_TEST_DB_USER=rookery -e ROOKERY_TEST_DB_PASSWORD=rookery-dev-only \
  app vendor/bin/phpunit

docker compose exec app vendor/bin/phpstan analyse
```

Integration tests drive the real HTTP pipeline with a **software passkey authenticator**
([tests/Support/SoftAuthenticator.php](tests/Support/SoftAuthenticator.php)) that produces genuine CBOR
attestations and ECDSA signatures, so the WebAuthn verification is exercised without hardware.

## Configuration

Copy [config/config.example.php](config/config.example.php) to `config/config.local.php` (gitignored)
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

## Installing it yourself

**Follow [INSTALL.md](INSTALL.md)**, written for the one person who sets RookeryList up for family and friends:
download the release .zip (with its .sha256), create a database and an https subdomain, upload, then run
`php bin/rookery setup`. Setup asks a few plain questions, checks PHP and the database, writes the settings,
sets up the database, copies the public files into the website folder when the host can't point at `public/`,
and prints the first admin link and the two nightly jobs (`backup`, `cleanup`). Upgrades: extract the new zip
over the old folder and run `php bin/rookery upgrade` (backs up first). There is deliberately no web installer.
Requirements: PHP 8.4, **MySQL 8.0+ or MariaDB 11.4.5+**, an https address of its own, a terminal and cron jobs.

**Which versions have a download:** v0.6.0 and later. Earlier versions predate `setup` and INSTALL.md, so
they are deliberately not packaged (an old version installed by mistake would be a liability). Their source
is still on the repository's Tags page, as-is and unsupported.

## Installation with automatic deploys (CI)

The maintainer's own setup. Step-by-step with least-privilege details: **[docs/DEPLOY.md](docs/DEPLOY.md)** (two database users,
restricted deploy key, folder layout).

1. Create a MySQL database and user (grant `ALL` on that database only).
2. Create the subdomain and enable Let's Encrypt HTTPS.
3. Choose a deploy path outside the web root, e.g. `~/rookerylist`, and create
   `~/rookerylist/shared/config.local.php` from the example (`chmod 600`). Photos are stored in
   `~/rookerylist/data/uploads/` (created by the deploy script). **Back up that folder together
   with the database.**
4. Point the subdomain's **document root** at `~/rookerylist/current/public`.
5. Run the first deploy (below), or copy the release manually and run `php bin/rookery migrate`.
6. `php ~/rookerylist/current/bin/rookery invite --admin` and open the link to create your account.
7. Optional cron (daily): `php ~/rookerylist/current/bin/rookery cleanup` (no redirect: it logs to
   `shared/logs/cleanup.log` itself and prints only errors).

> Shared hosts often have several PHP CLIs. Use the 8.4 one explicitly (e.g. `/opt/cpanel/ea-php84/root/usr/bin/php`)
> and set the same version for the subdomain in the control panel.

## CI/CD pipeline

[.gitea/workflows/ci.yml](.gitea/workflows/ci.yml) runs on Gitea Actions (GitHub Actions syntax):

```
push / PR ──► secret-scan (gitleaks, full history)
          └─► test: composer audit → php -l → PHPStan → PHPUnit against a MySQL 8.4 service

tag v*    ──► both of the above ──► deploy:
                 composer install --no-dev → tarball → scp → scripts/deploy-remote.sh on the server:
                 unpack to releases/<tag> → link shared config + logs → migrate → atomic symlink switch → keep 5
                 → verify the live version is <tag> (job fails if not)
```

**Weekly check** ([.gitea/workflows/weekly-check.yml](.gitea/workflows/weekly-check.yml)): every Monday (and on
demand via *Run workflow*) it runs `composer audit --locked`, a full-history gitleaks scan, and a live-site check (page,
API, HTTPS certificate; needs the repo secret `LIVE_URL`). On the first Monday of each quarter it also posts the upkeep
reminder. Anything found opens an issue (or comments on the open one) and turns the run red, so Gitea emails you even
if nobody has pushed for months. It uses only the automatic job token (`contents: read`, `issues: write`). The full
upkeep plan, including an optional Uptime Kuma monitor, is [docs/UPKEEP.md](docs/UPKEEP.md).

**On GitHub** ([.github/workflows/ci.yml](.github/workflows/ci.yml)): the same secret scan and tests run on GitHub's
machines for every push, and a version tag publishes the download (zip + sha256) as a GitHub release. There is no
deploy and there are no server secrets on GitHub: deploys run only from the maintainer's Gitea.

**One-time setup:**

1. Enable Actions for the repository and register an `act_runner` **0.6 or newer** (older runners reject
   actions built for Node 24, e.g. current `setup-php`) with the label
   `ubuntu-latest:docker://gitea/runner-images:ubuntu-24.04` (Gitea's official job image). Pin the runner
   image by digest. Register it on the **repository** (not instance-wide) so it only runs this repo.
2. Create a dedicated SSH key pair for deploys (`ssh-keygen -t ed25519 -f rookery_deploy -N ''`) and add the
   public key to the host's `~/.ssh/authorized_keys`.
3. Add repository **secrets**: `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_PATH`,
   `DEPLOY_SSH_KEY` (private key), `DEPLOY_KNOWN_HOSTS` (output of `ssh-keyscan -p PORT HOST`), `DEPLOY_PHP`.

**Release:** `git tag -a v0.1.0 -m "..." && git push --tags`. **Roll back:** on the server,
`ln -sfn releases/<previous-tag> ~/rookerylist/current`.

Migrations run before the switch, so they must be **backward compatible** with the previous release
(expand first, contract in a later release).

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

Migrations live in [migrations/](migrations/) as plain SQL, applied in filename order and recorded in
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

## Roadmap

### Done

- **v0.1.0**: foundation, auth, CI/CD ✅
- **v0.1.1**: invite permissions ("can invite" + per-member cap), lockable admin mode ✅
- **Add a device** (QR code to add a passkey on another phone or computer) ✅
- **v0.2.0**: lists and items, steps, completed section, sorting, move/copy, cleanup ✅
- **v0.2.1**: trash (7-day restore), steps on the list, parent auto-complete, step-aware counts ✅
- **v0.2.2**: photos on items ✅
- **v0.2.3**: Staples lists ✅ (linked items UI still to do)
- **Backup plan** ([docs/BACKUP.md](docs/BACKUP.md)): nightly verified DB dumps (7 kept), host backups,
  off-host copy pulled to the NAS, restore tested ✅
- **v0.3.0**: sharing lists (links/QR, members, hide/leave, transfer, automatic succession), near-live updates ✅
- **v0.3.1**: lockout warnings; backup script writes its own log (silent on success, errors mailed by cron) ✅
- **v0.3.2**: warnings link straight to the card that fixes them; recovery-code warning only for authenticator users ✅
- **v0.3.3**: admin-only About card (release from a `VERSION` file stamped by the deploy build, schema, PHP, MySQL) ✅
- **v0.3.4**: `cleanup` logs itself and prints only errors, so cron emails just failures ✅
- **v0.3.5**: 🔍 search across all your lists (titles, notes, steps, completed items) ✅
- **v0.3.6**: deploy verifies the live version itself (job fails if the new tag is not live) ✅
- **v0.3.7**: same-name lists: "Costco · Ben's" labels, and join-and-move-my-items-in ✅
- **v0.3.8**: re-adding a completed item shows *you* as the one who added it; members are told to ask the owner to invite people ✅
- **v0.3.9**: re-adding a still-open item keeps who added it first ("already on the list (added by Ana)") ✅
- **v0.3.10**: 🔒 private lists (never shared), merge one list into another, members can copy but not move items off someone else's list ✅
- **v0.4.0**: works offline for reading (saved copy of your lists, app shell via service worker, 📴 bar) ✅
- **v0.4.1**: changes made offline (add, check off, edit) wait in an outbox and are sent when back online ✅
- **v0.5.0**: import from a Microsoft To Do export file (files only, never connected), repeats combined ✅
- **v0.5.1**: download your lists (JSON / Markdown / CSV, or a full backup .zip with photos); RookeryList reads its own download back in ✅
- **v0.5.2**: Markdown refinements: *Completed* section per list, lighter escaping, one file per list in the full backup ✅
- **v0.5.3**: photos come back from a full backup; import from CSV (ours, Outlook's, any sheet with a Title column) ✅
- **v0.5.4**: full backup: its CSV names each item's photo files; its rookerylist.md opens with links to the per-list files ✅
- **v0.5.5**: final logo: a Macaroni penguin with a flame crest (app icon) and with flame wings rising from ashes (sign-in and joining screens); original art, every concept kept in `docs/art/` ✅
- **v0.5.6**: send a backup or a list through the phone's share sheet (you press Send; RookeryList sends nothing); IMAP dropped ✅
- **v0.5.7**: PNG home-screen icons (Android 192/512 + maskable, iPhone apple-touch-icon) ✅
- **v0.5.8**: Send… works for big accounts: when gathering takes longer than the phone allows after a tap, a "Send it now" button finishes it ✅
- **v0.5.9**: Send… on Android: JSON/Markdown always go as .txt (Chrome refused .json with "Permission denied") ✅
- **v0.6.0**: installable by others: release .zip + .sha256 on every tag, `bin/rookery setup` / `upgrade` / `backup` (pure-PHP, restore-tested), INSTALL.md, safety .htaccess ✅
- **v0.6.1**: faster start: all app code loads at once, no duplicate requests, the offline copy refreshes after the screen shows (3 lists at a time) ✅
- **v0.6.2**: instant screens online: your lists, a list and Everything draw from this device's copy at once, then update from the server if anything changed (never undoing a tick you just made) ✅
- **v0.6.3**: similar items: Options → Find similar items groups look-alikes on a list (plurals, typos, "Kibble" inside "Puppy Kibble"); you tick, pick the name and merge (others to the trash), or mark them different (remembered for the list, undoable) ✅
- **v0.6.4**: "Looks like Kibble" when adding a look-alike: Use Kibble (yours to the trash, Kibble to the top) or Keep both (remembered) ✅
- **v0.6.5**: messages stay above the phone's on-screen keyboard (they used to hide behind it, buttons included) ✅
- **v0.6.6**: "added by Ana + Ben": everyone who asked for a still-open item, per list, cleared on check-off; Settings switch to hide names (only for you, all your devices) ✅
- **v0.6.7**: About RookeryList at the bottom of Settings (version, "Update ready" + Reload, credits) and the user guide inside the app (📖 How to use RookeryList, works offline, admin part for admins only) ✅
- **v0.6.8**: Recent security activity in plain words ("Merged two lists", not `list.merged`); a test makes sure every new event gets a label ✅
- **v0.6.9**: Recovery links are never quiet: the person sees an unused one and can cancel it; once used, their other devices ask "Was that you?" and "No" removes the new passkey; activity names the admin who made it ✅
- **v0.6.10**: Bigger, easier controls: on/off settings are switches (Show who added, 📌 Staples, 🔒 Private, Everything, invite options); picking lists (Export, Import, Similar items) uses big checkboxes; bigger radio buttons ✅
- **v0.6.11**: Your own top bar: pick a color and a name shown under RookeryList (Settings → Appearance), handy with more than one RookeryList; only you see it ✅
- **v0.6.12**: Settings is a short menu, like a phone's Settings app: You & appearance, Sign-in & security (a short "Ways to sign in" summary, each line opens its own page), Invite someone, Your lists in a file, About & help, and Sign out; a ● shows when something needs a look ✅
- **v0.6.13**: Share to RookeryList (Android): pick RookeryList in any app's share sheet, the text becomes an item and the link goes in its notes, the list you used last is already chosen. No files ✅
- **v1.0.0**: the first real-world success: live since Nov 23, 2026, used every day by a family on shared lists ✅
- **v1.0.1**: upkeep plan ([docs/UPKEEP.md](docs/UPKEEP.md)) and the weekly check (security, live site, quarterly reminder). This public history starts here ✅
- **v1.0.2**: GitHub Actions (tests and the download on GitHub too) ✅
- **v1.1.0**: **MariaDB 11.4.5+ supported** alongside MySQL 8: every test runs on both, and same-title matching, search and A-to-Z sorting are proven identical. Setup refuses older databases with a plain message ✅
- **v1.1.1**: SECURITY.md (report problems privately with GitHub's button), setup and INSTALL mention MariaDB, a flaky test fixed ✅

### Later / to be discussed

- **No sounds or vibration (decided 2026-11-26)**: a web app can't see the phone's ringer switch on Android (its
  sounds play at media volume), so it could make noise when someone's phone is meant to be quiet. Not worth it.

- Import reader for Microsoft's official To Do export (once published); To Do photo attachments
- Separate project: a simple cross-platform, download-only To Do export app for non-technical people

- **Reminders + notifications: ON HOLD (nice to have, decided 2026-11-27)**: not planned, because it brings the
  complexity we have avoided, above all depending on other services (even self-hosted ones). If ever revisited, one design talk: due-date alerts and reminders (a daily recurring reminder list), unread
  count on the app icon, a highlight when someone adds to a shared list. Push when the app is closed needs a
  decision against "no connections to other services": browser push always goes through Google's / Apple's /
  Mozilla's push servers (encrypted, no account linked); the self-hosted alternative is ntfy (needs its app)

### Last: go public

Always the final step, after every other task, including new ones found later (decided 2026-11-27).

**Go public**: the git history was replaced by a fresh start (v1.0.1; files reviewed for personal details); trademarks:
USPTO search done 2026-12-27 by the maintainer: no "RookeryList" or "Rookery List"; the one "Rookery" mark in class 42 is for artwork and art-collection inventory (different goods), so nothing relevant (a reasonable check, not legal advice). (Reverse image search of the logo:
done 2026-11-26 by the maintainer, no conflict found.) **MariaDB support: done** (v1.1.0: MariaDB 11.4.5+ knows
MySQL 8's collation natively, so no shim; CI runs every test on MySQL 8.4 and MariaDB 11.4).

## License

BSD 3-Clause. See [LICENSE](LICENSE).
