# CLAUDE.md: working notes for AI assistants on RookeryList

Self-hosted, shareable to-do lists (penguin themed 🐧). PHP 8.4 + MySQL 8.4 on shared hosting,
vanilla-JS PWA front end, passkey-first auth. License BSD-3-Clause. See docs/ARCHITECTURE.md for architecture.

## Hard rules

- **Never `git push`** (branches or tags). Commit and tag locally; the maintainer pushes.
- **Security scan before every commit**: review the staged diff for secrets, hostnames, emails,
  personal paths. The pre-commit hook (`.githooks/pre-commit`) runs gitleaks plus a private
  denylist in `.git/rookery-denylist`; never bypass it with `--no-verify`.
- Host-specific details (server names, ports, paths, credentials) go **only** in `CLAUDE.local.md`
  or `config/config.local.php` (both gitignored). The repo may become public.
- Dependencies must be MIT/BSD/Apache-compatible. Check `composer licenses --no-dev` when adding one.
- No build step for the front end. No inline scripts/styles (CSP is `script-src 'self'`).
  Never use `innerHTML` with data. Use `h()` from `public/assets/js/dom.js`.
- Migrations are append-only (`migrations/NNN_name.sql`), backward compatible with the previous
  release, and must not contain `;` inside comments or strings (the migrator splits on `;`).

## Conventions

- `declare(strict_types=1)` everywhere; PSR-4 `Rookery\` → `src/`; PHPStan level 6 must pass.
- All DB times are UTC (`UTC_TIMESTAMP()`); the connection sets `time_zone = '+00:00'`.
- Errors shown to users: throw `Rookery\Http\HttpError` with a friendly, non-technical message
  (end users are non-technical) and a stable machine `errorCode`.
- Every state-changing endpoint is protected by `App::guardCsrf` (Origin + `X-CSRF-Token`).
  Sensitive account changes call `$app->requireRecentAuth()`. Every admin power goes through
  `$app->requireAdmin()`, which also requires admin mode to be unlocked in the session.
- Rate-limit anything an attacker could hammer (`$app->limiter->hit(bucket, key, max, window)`).
- Security-relevant actions write to `audit_log` via `$app->audit->log()`.
- Requests tidy up in passing 1 time in `housekeeping_one_in` (default 100; App::maybeHousekeep). Integration tests set it
  to 0: random cleanup mid-test made testClearCompletedAndAutoClear flaky (both CIs, 2026-12-27). Keep tests deterministic.
- Controls (v0.6.10, after a tester could hardly see the default checkbox): an on/off setting uses `switchRow()` from
  dom.js (switch on the right, whole row tappable); picking several things uses `input.pick` (big checkbox). Never a
  bare browser checkbox. Show the maintainer a clickable mock-up before visible UI changes (they are visual).
- UI wording: plain language, light penguin flavor in small touches only. **US English only** (maintainer, 2026-11-28):
  code, comments, docs, UI text and commit messages (color, behavior, canceled, gray, center, catalog).

## Commands

```bash
docker compose up -d                                   # http://localhost:8088
docker compose exec app php bin/rookery migrate
docker compose exec app php bin/rookery invite --admin
docker compose exec -e ROOKERY_TEST_DSN='mysql:host=db;dbname=rookery_test;charset=utf8mb4' \
  -e ROOKERY_TEST_DB_USER=rookery -e ROOKERY_TEST_DB_PASSWORD=rookery-dev-only app vendor/bin/phpunit
docker compose exec app vendor/bin/phpstan analyse
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 <composer args>
```

## Updating pinned CI dependencies

`.gitea/workflows/ci.yml` pins actions to commit SHAs and gitleaks to a SHA-256. To bump one:
1. Pick a release at least ~2 weeks old (lets bad releases get caught and pulled).
2. Resolve the **commit**, not the tag object: `git ls-remote https://github.com/OWNER/REPO 'refs/tags/TAG^{}'`
   (if that prints nothing it is a lightweight tag: use `refs/tags/TAG`).
3. Replace `uses: OWNER/REPO@<sha> # TAG`. For gitleaks, take the hash from the release's
   `*_checksums.txt` and update both `GITLEAKS_VERSION` and `GITLEAKS_SHA256` (and the hook's image tag).
4. Hardening by default: prefer official images/actions; pin anything that downloads code.

## History (decided 2026-12-27)

- **This history starts at v1.0.1 (fresh start, one commit)**, made for publishing (GitHub, private first). The full
  development history before it is kept in a private archive repository (CLAUDE.local.md). Do not try to reconnect it.
- Commits use the GitHub no-reply email (repo-local `git config user.email`), never a personal address.

## Security reports (SECURITY.md, decided 2026-12-27)

- Reports ONLY via GitHub's private vulnerability reporting ("Report a vulnerability" button, Security tab): no email
  address anywhere (maintainer). Promise: "as soon as I can", NEVER a fixed number of days (maintainer: people would
  expect it). The button is ON (2026-12-28).

## Upkeep (docs/UPKEEP.md, decided 2026-12-27)

- `.gitea/workflows/weekly-check.yml` (Mondays): composer audit, full-history gitleaks, live site (scripts/check-live.sh:
  page + /api/session + cert >= 14 days, secret LIVE_URL), quarterly reminder (scripts/upkeep-reminder.sh, first Monday
  of Jan/Apr/Jul/Oct). Findings = issue (scripts/ci-issue.sh) AND red run (failed-run email is the proven path).
  Dates to watch live in BOTH upkeep-reminder.sh and docs/UPKEEP.md: keep in step. Optional Uptime Kuma monitor
  (keyword `authenticated` on /api/session, 5 min) for fast down alerts; the weekly check is the backstop.
  Optional KUMA_PUSH_URL secret = Kuma Push monitor (8 days): heartbeat on EVERY weekly run, so a check that stops
  running is noticed (dead man's switch).
- The app version stays signed-in only (no public version endpoint): deploys verify the version, the weekly check
  verifies the site works.

## Release process

1. All checks green locally (phpunit, phpstan, gitleaks).
2. Update docs/REQUIREMENTS.md, docs/ROADMAP.md, docs/FEATURES.md and docs/USER_GUIDE.md if behavior changed (the
   requirements doc is living: it follows decisions, it does not block them).
3. Annotated tag `vX.Y.Z`. The maintainer pushes `main` and the tag BY NAME (never `--tags`) to both remotes:
   `origin` (Gitea: CI, deploy "Verified live", release zip) and `github` (PUBLIC since 2026-12-28: CI + release zip).
   Deploys and host secrets exist only on Gitea. Keep action pins in `.gitea/workflows/` and `.github/workflows/` in step.

## Roadmap / decisions

- v0.2 lists & items (keep completed items) · v0.3 sharing + near-live updates (polling while
  visible; long-lived connections are unreliable on shared hosting) · v0.4 offline PWA ·
  v0.5 Microsoft To Do import (Graph API) + JSON/Markdown/CSV export.
- IMAP storage was considered and deferred (sharing needs stored mailbox credentials, PHP imap
  ext left core in 8.4, immutable messages make edits racy). **IMAP dropped entirely (decided 2026-11-26)**: even as
  a backup mirror it needs a stored mailbox password (against "touch nothing"). Instead (BUILT v0.5.6): the phone's
  share sheet (Send… on the download page; "📤 Send this list" in list Options), the PERSON presses Send. JSON/MD ALWAYS go
  as .txt (-backup.txt / -lists.txt): Chrome Android's canShare says yes to .json, then share() fails "Permission
  denied" (real phone, 2026-11-27).
  Instant screens (v0.6.2): listsHome/listView/everythingView draw the saved copy first (lists.js savedFirst), then the server
  answer if different; redraw waits while busy and refetches if you changed something meanwhile (api.js changeState);
  after your own action use { fresh: true }. itemView (edit form) deliberately stays server-first.
  Startup speed (v0.6.1): templates/app.html modulepreloads every module (keep in sync with sw.js SHELL); api() shares an
  identical in-flight GET; the first sync waits 2.5 s after boot (0 s on a device with no copy) and reuses a <10 s old
  /api/lists answer, fetching changed lists 3 at a time. Never trust canShare for file types. Share needs a fresh tap: big exports show
  "Send it now". Import reads .txt by contents. NO automatic backups, NO backup reminders (no nagging).
  Auto-backup app (via read-only backup keys) considered and **DROPPED (maintainer, 2026-11-26)**: a long-lived key is a
  password by another name, and passwords are exactly what passkeys avoid. No API keys / tokens for other apps.
- Sharing rules (decided 2026-11-22): only the list **owner** can delete or rename the list, clear
  completed items, or change auto-delete (`Lists::requireOwner`). People a list is shared with can
  **hide** it or **leave** it instead. Everyone on a list may add, edit, complete and remove items.
  Sort order becomes a per-person preference (store per member, not on `lists`). No read-only role
  unless a real need appears.
  Only the owner invites (one link per person); "let members invite" was considered and rejected
  (2026-11-24): the owner controls their data. Members are told to ask the owner.
- Staples (v0.2.3): items copied from a Staples list must show a staple marker (e.g. 📌) on the
  target list, derived from `items.source_item_id`. Users had been abusing ⭐ for this.
- Re-adding a completed item (duplicate bump) clears due date and ⭐, keeps notes/photos.
- To Do import de-duplication (noted 2026-11-23): To Do never merged repeats, so one list may hold
  hundreds of completed copies of the same title (e.g. 200 × "Carrots"). Importer collapses to one
  item per normalized title (case/whitespace-insensitive) per list: open if any copy is open, else
  completed at the latest completion time; union notes/steps/photos (drop exact repeats); ⭐/due
  date from the open copy, else the newest. Show a per-list preview ("1,240 tasks → 85 items")
  before writing. The raw export stays untouched, so the rule can change later.
  A real export (2026-11-23): thousands of tasks, about half of them repeats, very few still open. Near-duplicates ("Kibble" /
  "Kibbles" / "Puppy Kibble") are NOT the importer's job (decided 2026-11-26): a separate, later "Similar items"
  feature (talk first), suggestions only, user merges or marks "not the same" per pair. A daily recurring
  reminder list collapses to a handful of titles; RookeryList has no reminders yet.
- Similar items (decided + BUILT 2026-11-27, v0.6.3): src/Lists/Similar.php (pure PHP, NOT SQL: MySQL SOUNDEX is useless),
  Lists::similar/mergeSimilar/markDifferent/forgetDifferent, table list_not_similar (per list, by title pair hash, titles
  kept for Undo). Options button only, no nags. Ticked: same/plural. Maybe (unticked): spelling, inside. Merge = absorb()
  (combine rule), others to TRASH; a dup also on another list keeps its steps/photos there (steps copied). Any member may
  merge. Online only. v0.6.4: adding returns `lookAlike` (same/plural/spelling, never "inside", skips not-same pairs);
  toast "Use Kibble" (POST use-instead) / "Keep both" (= mark different). Offline adds never ask: DELIBERATE (maintainer).
  v0.6.5: toasts ride above the on-screen keyboard (dom.js placeToast, visualViewport -> --keyboard). Maintainer chose
  this over an inline hint under the Add box (mock-up shown 2026-11-27): fewer things on screen.
- "Added by Ana + Ben" (decided + BUILT 2026-11-27, v0.6.6): list_items.added_by stays the FIRST adder; extra askers in
  list_item_askers (per list; recordAsk in addOrBump-still-open and staple add-to "already"; cleared in updateItem
  check-off + syncParent; carryAskers on similar merge). Purpose = who to ask WHY, not quantity. No "remove my name".
  users.show_added_by (account-wide, default on) hides all "added by" for that person only; trash "Removed by" and
  "· Ben's" stay. Not in exports.
- Sharing built (2026-11-23): owner-only single-use share links/QR (7 days, recipient must be signed in),
  `list_members` holds everyone incl. owner + per-person settings, `lists.rev` + `GET /api/changes` for
  15 s polling, `notices` table. Shown "who did it" by id. Linked items never reveal list names the viewer
  is not on (`alsoOn`/`onLists` filter by membership). Tagged v0.3.0. v0.3.1: lockout warnings
  (`/api/account/safety`) + backup-db.sh writes its own log (host cron output was being lost).
- Ownership transfer (decided 2026-11-23, part of v0.3 sharing): the owner can transfer a shared list
  to a current member at any time. Deleting a shared list offers "Give it to <member> instead"
  (transfer, then the former owner leaves) or "Delete for everyone" (trash). An owner cannot just
  leave their own shared list: transfer or delete, so a list is never ownerless.
- **Privacy rule (decided 2026-11-23): admins manage accounts, never content.** No admin feature may
  read, list, move or reassign another user's lists/items/photos. Orphaned shared lists are solved by
  **automatic succession**: when an owner's account is disabled/removed, each SHARED list passes to its
  longest-standing member (notice + audit entry); never-shared lists stay with the disabled account.
- Trash (decided): removed items go to a per-list trash, restorable for 7 days, then hard-deleted.
- Feature requests that add real complexity (reminders, due dates, subtasks…) are discussed
  with the maintainer before building.
- Logo: placeholder crested penguin. Final direction (decided 2026-11-23): a Macaroni penguin in phoenix
  style, rising from ashes and fire (RookeryList rising from Microsoft To Do's shutdown). Its yellow-orange
  crest becomes flame-like feathers. Original art only. Must still read clearly as a small app icon.
  **Keep ALL artwork (maintainer, 2026-11-26)**, demos and rejected concepts too, in docs/art/ (README lists each).
  The classic placeholder is kept as docs/art/penguin-classic.svg. Chosen 2026-11-26: concept A (classic penguin,
  flame crest, check on belly) for the app icon; concept B (flame wings, rising from ashes) for larger artwork.
  BUILT v0.5.5 with the round-4 "v8" crest (slim plumes arched over the eyes, close to the head like the real bird):
  public/assets/img/icon.svg (tab, installed app, header, empty state) and art-rising.svg (sign-in, invite, join
  screens). Reverse image search done 2026-11-26 by the maintainer: no conflict (not legal advice, a reasonable check).
  USPTO search done 2026-12-27 by the maintainer: no "RookeryList" or "Rookery List"; the one "Rookery" mark in class 42 is for artwork and art-collection inventory (different goods), so nothing relevant (a reasonable check, not legal advice).
  If RookeryList ever becomes a business: ask a trademark lawyer.
- Same-name lists (decided 2026-11-24, v0.3.7): joining a shared list when you own an UNSHARED list of the same
  name/kind offers "move my items in" (`Lists::mergeInto`: owner stays the sharer, duplicates combined with the
  importer rule, empty list to trash) or "keep both". Clashing shared lists display as "Name · Owner's"
  (client `nameOf()`). Join screen must state plainly whose list it is.
- Private lists & merging (decided 2026-11-25, v0.3.10): `lists.is_private` (owner option, only on unshared lists,
  cancels unused share links, blocks sharing/merge-away/join-merge). Merge rule (`Lists::mergeProblem`): the list
  merged AWAY must be yours, unshared, not private; the kept list is any other same-kind list you are on.
  Members may copy but not move items off someone else's list (move has no trash/undo).
- Offline plan (decided 2026-11-25; BUILT: v0.4.0 reading via store.js/offline.js/sw.js, v0.4.1 outbox via outbox.js,
  api.js queues add/PATCH-item writes when offline or while the outbox is non-empty): automatic, no offline "mode". While online the app keeps a copy
  of every list you're on (refreshed by the 15 s polling) so nothing needs syncing before leaving. Offline: view,
  add items, check off, edit; NOT create lists, NOT photos ("Photos need a connection"). Changes go to an outbox,
  replayed in order when back; idempotent (add = addOrBump, check-off/edit sent as absolute values). Conflicts:
  last change wins per field, a check-off wins over an edit; anything that can't apply gets a notice. UI: slim amber
  bar "📴 Offline · N changes waiting", ⏳ on changed items, "Back online · catching up…" → "All caught up ✓".
  Sign-out wipes the local copy and WARNS first when N changes are still waiting ("will be lost"). Ship as v0.4.0
  (read offline, changes blocked) then v0.4.1 (outbox).
- **No connections to other services (decided 2026-11-26).** RookeryList never signs in to, links to, or holds
  access to anyone's Microsoft (or other) account, not even read-only in the browser: imports are FILES ONLY,
  so nobody can think RookeryList changed or deleted anything elsewhere. The import screen says so plainly.
  Import readers: our own tool's export.json now, classic-Outlook tasks CSV, and Microsoft's official To Do
  export once published (promised before 2027-06-30, format unknown). The import core (preview, pick lists,
  de-duplication rule) is format-independent. BUILT v0.5.0: public/assets/js/import.js (reader, preview, batches)
  and src/Lists/Importer.php (server re-applies the combine rule on every batch, so re-import doubles nothing).
  Import targets (decided 2026-11-26): only lists you OWN (shared or not); never a list someone else owns (bulk history
  on their data) and never a 📌 staples list (server refuses, `import_staples`; import to a new list, then change kind).
  Rules the screen enforces must also be enforced by the server.
- Export (decided + BUILT 2026-11-26, v0.5.1): public/assets/js/export.js builds JSON / Markdown / CSV / full-backup .zip
  (stored zip: photos + lists/<name>.md per list) in the BROWSER from existing GETs; no export endpoint. All lists you're on, untickable.
  **No person's name in any export** except `ownedBy` for lists shared with you. CSV is formula-safe. Import reads our
  JSON (format "rookerylist-export", also inside the .zip): staples come back as a NEW staples list (create normal,
  import, then PATCH kind), someone else's list starts unticked, auto-delete never carried over.
  v0.5.3: photos come back from the .zip (`POST /api/lists/{id}/items/{item}/import-photo`, owner only, byte-identical
  photo skipped, bucket photo_import 2000/h; import returns `ids` per input). CSV import (ours / Outlook / any Title
  column). **Markdown is deliberately NOT imported** (decided 2026-11-26): too many guesses, risk of wrong data.
  Separate project (BUILT, its own repo and neutral name): a simple cross-platform, download-only To Do export app that a
  non-technical person can be walked through; PHP CLI is not reasonable for normal users. Its own neutral name and app
  registration, so the consent shown in someone's Microsoft account never says "RookeryList". Tested on Windows and
  Linux; published WITHOUT a Mac test, Mac reports of success or failure welcome (maintainer, 2026-12-27).
- **No sounds, no vibration (decided 2026-11-26)**: on Android a web app can't see the ringer switch (media volume),
  so sounds could break someone's quiet. Do not propose them again.
- Deployment package (decided + BUILT 2026-11-27, v0.6.0): packages start at v0.6.0, older tags are NOT backfilled (source on the Tags page only, decided 2026-11-27); audience = a family tech helper with a control panel + terminal;
  hosts without a terminal are NOT supported; no web installer. scripts/build-release.sh (used by deploy AND the new
  `release` CI job: zip + sha256 attached to a Gitea release and a GitHub release). bin/rookery setup/upgrade/
  backup/publish (src/Cli/Setup, WebFolder, Backup). Setup loads the config it just wrote explicitly (the dev container sets
  ROOKERY_CONFIG). Backup: pure PHP, text as _utf8mb4 0x.., binary as 0x.., numbers plain (JSON columns refuse raw hex).
  **MariaDB (decided + BUILT 2026-12-27, v1.1.0): MariaDB 11.4.5+ only** (Setup::MARIADB_MIN): it knows utf8mb4_0900_ai_ci
  natively (compat name for uca1400_nopad_ai_ci), so NO shim, migrations untouched. 10.x and 11.4.0-11.4.4 lack it: refused.
  10.11 NOT supported (maintainer: run a MariaDB 11.4 container instead; revisit only if asked). Parity PROVEN by
  tests/Integration/CollationParityTest.php (54 pairs, LIKE, A-Z sort, app combine; expected = MySQL's); CI matrix runs
  every test on MySQL 8.4 + MariaDB 11.4 (images pinned by digest). SQLite/PostgreSQL: REJECTED (maintainer, 2026-12-27):
  second code path through dates, collation-based matching, upserts, migrations and backup; wait until someone asks.
  MariaDB's ONLY_FULL_GROUP_BY lacks primary-key dependency: never SELECT t.* with GROUP BY t.id (group in a subquery).
- **Public since 2026-12-28** (github.com/cvopicka/rookerylist). GitHub settings: private vulnerability reporting,
  Dependabot ALERTS (no Dependabot PRs: fixes go the usual local way, pushed to both remotes), secret scanning + push
  protection, fork PR workflows need approval, default workflow token read-only, Wiki/Projects/Discussions off,
  no PR template (CONTRIBUTING says talk first). CodeQL off (no PHP support).
- Website rookerylist.com (2026-12-28): separate repo rookerylist-site, GitHub Pages from main, ONE static page (system fonts,
  no scripts, strict CSP, no cookies). ToDon't Export is deliberately NOT mentioned anywhere (kept isolated, maintainer).
- Tips (2026-12-28): Ko-fi only (ko-fi.com/cvopicka, matches the GitHub name), via .github/FUNDING.yml + README line + site
  footer link. GitHub Sponsors rejected as too much paperwork for a hobby. Wording: a thank-you only, buys no support/fixes/features.
  **NEVER inside the app** (screens, in-app guide, About, release zip): no tip/donate/sponsor link anywhere people use
  RookeryList (maintainer: nobody should feel pressured). GitHub and rookerylist.com only. Verified 2026-12-28.
- Roadmap order (agreed 2026-11-26): ~~IMAP~~ share sheet (done v0.5.6) → ~~sounds~~ (dropped) →
  ~~deployment package~~ (done v0.6.0) (release .zip with vendor/ + checksums, INSTALL.md shared hosting + Docker Compose, upgrade
  note, NO web installer). **Go public is ALWAYS LAST (maintainer, 2026-11-27)**: after every other task, including
  new ones identified later; never suggest it as "next". Reminders + notifications: ON HOLD, nice to have only (maintainer, 2026-11-27):
  adds complexity we avoided, esp. other services even self-hosted; do not propose. If ever revisited: push while closed
  must be weighed against "no connections to other services" (browser push uses vendor push servers; ntfy alt).
- About + in-app guide (decided + BUILT 2026-11-28, v0.6.7): "About RookeryList" card at the BOTTOM of Settings (no new
  button), for everyone signed in: promise line, "Questions? Ask the person who invited you." (NOT the admin's name),
  version (signed in only; server details stay admin-only), Update ready + Reload (session `version` at load vs
  /api/about now), credits from vendor/composer/installed.json (no versions). Guide = docs/USER_GUIDE.md (ONE source,
  shipped by build-release.sh), shown by public/assets/js/guide.js; wrap admin-only parts in `<!-- admins only -->`
  ... `<!-- /admins only -->`. If the guide starts using other Markdown (links, images), extend guide.js first.
- Recovery links never quiet (decided + BUILT 2026-11-28, v0.6.9): the person sees an unused link on their devices
  (who made it, until when) and can cancel it ("I asked for it" hides it on that device); once used, each OTHER sign-in
  method (session data `signed_in_with` = passkey:<id> / password) asks "Was that you?" once (recovery_alerts +
  recovery_alert_seen); "No" removes the passkey the link added (no re-auth), signs out its sessions, cancels open
  recovery links. Activity names the admin (or "on the server" for bin/rookery). SKIPPED on purpose: a waiting period,
  two-admin approval, email alerts. Limit: whoever runs the server can always get in; this makes it visible.
- Lockout warnings rule (decided 2026-11-23): "two ways in" is enough, whatever they are (2 passkeys, or
  passkey + authenticator). No separate authenticator nag; recovery-code warning only for authenticator
  users (codes replace the TOTP code). Revisit only if real testing shows a need.
- Scan a QR code inside the app (considered 2026-11-29, NOT built): the maintainer had to leave the app to join via
  link/QR while setting up several phones. Decided: do nothing until someone complains (the testers' Android phones, where
  the phone camera opens the link in Chrome, which shares the sign-in with the installed app). If revisited: it needs
  camera=(self) in src/Security/Headers.php (camera is blocked on purpose), BarcodeDetector on Android plus a library
  (e.g. jsQR, Apache-2.0) for iPhone/Firefox, and a mock-up first. iPhone is the real case: a home-screen app does not
  share Safari's sign-in. A "paste a share link" box was REJECTED (maintainer): people tap a link, they never paste it.
- Share a list across two RookeryList servers (raised 2026-11-30): **REJECTED (maintainer)**. Server-to-server is a
  connection (hard rule), plus trust/sync/ownership between admins. Answer: an account on the other family's server
  (invite). Known downside: identical installed apps.
- Top bar color + name (decided 2026-11-30, mock-up 2026-12-01: option B, BUILT v0.6.11): PER PERSON in Settings →
  Appearance, nothing per server. users.topbar_color (a KEY from Users::TOPBAR_COLORS, NULL = navy) + topbar_name
  (<= 30, NULL = just "RookeryList", shown as a small line UNDER RookeryList, never replacing it). Hex values in
  app.css AND theme.js (keep in sync); theme.js applies the color before first paint from localStorage
  "rookery.topbar" (app.js applyTopbar keeps it, sign-out clears it) and sets meta theme-color. Quality of life only. The home-screen icon name is left
  to the phone (launcher rename on Android, typed name in Safari's Add to Home Screen): the manifest is read before
  sign-in, so it can't be per person. Rejected: server-config name/color, recolored icons, color dot.
- Settings as a short menu (decided 2026-12-01 after a mock-up, BUILT v0.6.12): option A (phone-style menu) + option C
  ("Ways to sign in" summary, like Microsoft's account security page). app.js SETTINGS_PAGES (you, security, invite,
  file, about; passkeys/totp/password/recovery have parent security) and SETTINGS_CARD_PAGE (old card links ->
  page + spotlight). Pages reuse the existing card functions: a new setting goes on the right page, never a new
  copy. Menu summaries come from /api/account + /api/account/safety. Rejected: fold-up sections (option B).
- Share TO RookeryList (decided 2026-12-14 after a mock-up, BUILT v0.6.13: lists.js readShare/shareView, app.js /share ->
  #/share, store key rookery.shareLast): manifest `share_target` (GET, title/text/url),
  Android Chrome only (iPhone home-screen apps can't receive shares; nothing changes there). Screen "Add to a list":
  shared title (or text) = item title, link = notes, NO editing there (edit the item later). Lists you're on, hidden left
  out; the list last SHARED to is on top, preselected, marked "Last used" (per device). Add = the normal add (addOrBump,
  outbox offline; the look-alike toast is NOT shown there, Find similar items tidies up), then the list opens (new item on top). Not signed in: sign in, then
  the screen with the shared text kept. **No files of any kind (maintainer)**, photos included: to add a photo, open
  the app and add it where you want it. Fits "no connections": the person presses Share, nothing else is involved.
  iPhone: DELIBERATE (maintainer): if Apple adds share targets it just starts working; if not, iPhone users keep the
  same level of service (add in the app). Do not build an iPhone workaround.
