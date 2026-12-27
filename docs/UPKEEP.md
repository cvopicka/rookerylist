# Upkeep plan

RookeryList should keep working for years with about an hour of care every three months. Most of
this plan is automatic: things that break or go stale **tell you**, so nothing depends on remembering.

## What watches itself

| What | How often | How you hear about it |
|---|---|---|
| **Weekly check** ([.gitea/workflows/weekly-check.yml](../.gitea/workflows/weekly-check.yml)): known security problems in PHP packages (`composer audit`), secrets anywhere in git history (gitleaks), the live site answers (page + API, which uses the database), HTTPS certificate has 14+ days left | Mondays 06:17 UTC | An issue in Gitea **and** a red run (failed-run email) |
| **Quarterly upkeep reminder**: the checklist below, packages with newer versions, the dates to watch | First Monday of Jan, Apr, Jul, Oct | Issue "🧰 Upkeep due: YEAR Qn" and a red run |
| **Uptime monitor** (Uptime Kuma, optional, see below): the site is up, certificate not expiring | Every 5 minutes | Kuma's own notification |
| **Heartbeat** (Uptime Kuma Push monitor, optional): the weekly check itself still runs | Every Monday | Kuma alerts when no heartbeat for 8 days |
| **Deploy**: every pushed tag is built, tested, deployed and verified live ("Verified live: vX.Y.Z") | Each release | Failed-run email |
| **Nightly backup** on the host (`scripts/backup-db.sh`, 03:05 ET) writes its own log (`shared/logs/backup.log`) | Daily | Check the log in the quarterly upkeep |
| **NAS pull** (TrueNAS rsync task) | Daily | TrueNAS alert email when the task fails (make sure TrueNAS email alerts are set up) |

The weekly check needs one repository secret: **`LIVE_URL`**, the app's public address
(e.g. `https://lists.example.org`). Without it, the weekly check reports "Live site not checked".

To see it work at any time: Gitea → the repository → **Actions** → **Weekly check** → **Run workflow**
(tick "Also show the quarterly upkeep reminder now" to try the reminder too; close the issue afterward).

### When the weekly check opens an issue

- **composer audit**: run `composer update` for the package named (see "Every 3 months", step 1),
  test, tag a patch release, push. Close the issue.
- **gitleaks**: something that looks like a secret is in git history. If real: change that secret
  first (password, key), then talk about removing it from history. If a false alarm: add it to
  `.gitleaksignore` with a comment.
- **Live site**: open the app. If it is down, check the host panel (PHP version still 8.4? database
  up?), then the PHP error log in the host panel. A deploy can be rolled back (docs/DEPLOY.md "Rollback").
- **Certificate**: the host panel renews Let's Encrypt automatically; if it failed, renew it in the panel.

Each week a problem stays, the same issue gets a new comment, so the inbox does not fill up.

### Uptime Kuma (optional, recommended)

Faster than weekly: you hear within minutes that the site is down. Add one monitor:

- **Monitor type**: HTTP(s) - Keyword
- **URL**: `https://YOUR-APP-ADDRESS/api/session`
- **Keyword**: `authenticated`
- **Heartbeat interval**: 300 seconds; **Retries**: 2
- **Certificate expiry notification**: on (Kuma warns ahead of expiry)

This API answers from the database, so it proves PHP **and** MySQL work. Each check creates a tiny
anonymous session that expires in an hour; the nightly cleanup removes them. Not every minute: there
is no need, and fewer checks keep the host's logs quiet.

### Heartbeat: knowing the weekly check still runs

The weekly check only speaks up when something is wrong, so if it ever stopped running (runner gone, Actions
switched off), you would hear nothing, which looks the same as "all good". A heartbeat closes that gap:

1. In Uptime Kuma add a monitor: **Monitor type** Push, **Friendly name** "RookeryList weekly check",
   **Heartbeat interval** 691200 seconds (8 days), **Retries** 0. Copy the **Push URL** it shows.
2. In Gitea: the repository → **Settings → Actions → Secrets** → add **`KUMA_PUSH_URL`** = that Push URL.
3. Run the weekly check once (Actions → weekly-check.yml → Run workflow). Kuma's monitor turns green.

From then on every weekly run, good or bad, sends the heartbeat; Kuma tells you if a Monday is missed.

**When it runs:** the schedule is in the workflow file (`cron: '17 6 * * 1'`, Mondays 06:17 UTC). Gitea reads it
from `main` and re-reads it whenever `main` changes. If the runner is offline at that moment, the job waits and runs
when it is back. A scheduled run shows the trigger **schedule** in the Actions list.

## Every 3 months (the reminder issue)

About an hour, on the development machine.

1. **PHP packages**
   ```bash
   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 outdated --direct
   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 update
   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 licenses --no-dev
   ```
   Licenses must stay MIT/BSD/Apache-compatible. A **major** version (shown with `~`) may need code
   changes: do it on a branch, or leave it for a quiet day.
2. **CI pins**: actions (`actions/checkout`, `shivammathur/setup-php`), gitleaks, and the test database images
   (`mysql:8.4@sha256:…`, `mariadb:11.4@sha256:…` in the test matrix), in `.gitea/workflows/` and `.github/workflows/`,
   plus the pre-commit hook's gitleaks image. New digest: `docker pull mysql:8.4`, then
   `docker image inspect mysql:8.4 --format '{{index .RepoDigests 0}}'` (pick a build at least two weeks old).
   Follow CLAUDE.md "Updating pinned CI dependencies" (releases at least two weeks old).
3. **Runner**: is there a newer act_runner? If so, update the pinned digest (docs/gitea-runner/README.md).
4. **Checks**: phpunit and PHPStan green (commands in CLAUDE.md).
5. **Backups**: glance at the backup log on the host (`shared/logs/backup.log` in the app folder): a line for every night?
   And at the NAS: are the newest files from last night?
6. **Dates to watch** (below): anything inside 12 months gets a plan.
7. **Release**: commit, tag a patch release (`vX.Y.Z+1`), push the branch and the tag. The deploy
   runs every check again and verifies the live site. Close the reminder issue.

## Once a year (with the January reminder)

- **Restore test** (docs/BACKUP.md "Proving it works"): copy a recent dump to the development
  machine, load it into a scratch database in Docker, compare row counts. A backup that has never been
  restored is only a hope.
- **Domains**: auto-renew still on, card still valid (rookerylist.com, rookerylist.app).
- **Deploy key**: still restricted on the host (CLAUDE.local.md has the one-line check; the control
  panel can rewrite that file).
- **This plan**: still true? Update it.

## Dates to watch

Also listed in every reminder (`scripts/upkeep-reminder.sh`; keep the two in step).

| Date | What | What to do when it gets close |
|---|---|---|
| Jun 30, 2027 | Microsoft To Do shuts down | Has Microsoft published its official export? Add a reader (the import core is ready). |
| Dec 31, 2028 | PHP 8.4 security fixes end | Move to a newer PHP: host panel, CI `php-version`, Docker image; test first. |
| May 31, 2029 | Ubuntu 24.04 (runner image) standard support ends | Point the runner label at a newer image. |
| Apr 30, 2032 | MySQL 8.4 LTS support ends | Ask the host about the next LTS; test in Docker first. |

## If someone else has to take over

Everything needed is in this repository plus three private places: `CLAUDE.local.md` (host
details), the Gitea repository secrets, and `config/config.local.php` on the host (with the
`app_key`, which a restore needs). Keep a copy of `config.local.php` somewhere safe and private.
