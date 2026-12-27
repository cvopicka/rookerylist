# Deploying RookeryList (shared hosting, least privilege)

Placeholders: `WEB` = the subdomain's web folder (e.g. `~/www/lists`), `APP` = the app's private
folder outside any web root (e.g. `~/private/rookerylist`).

## 1. Database: two users
| User | Used by | Grants (on the RookeryList database only) |
|---|---|---|
| `rookery_app` | the web app, cron | `SELECT, INSERT, UPDATE, DELETE` |
| `rookery_migrate` | `bin/rookery migrate` during deploys only | `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES` |

If the control panel lets you run SQL as an admin:
```sql
CREATE USER 'rookery_app'@'localhost'     IDENTIFIED BY '<long random>';
CREATE USER 'rookery_migrate'@'localhost' IDENTIFIED BY '<different long random>';
GRANT SELECT, INSERT, UPDATE, DELETE ON rookery.* TO 'rookery_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES ON rookery.* TO 'rookery_migrate'@'localhost';
```
Otherwise set the same privileges per user in the panel. The app user can never alter or drop
tables, even if the web app were compromised.

## 2. Folders
```
APP/                      private, not web-accessible (mode 750)
  releases/<tag>/         one folder per deploy (created by CI)
  shared/config.local.php real config (mode 600)  <- you create this once (secrets live in shared/)
  shared/logs/
  data/uploads/           photos (created by the deploy script) <- backed up
  data/backups/           nightly DB dumps                     <- backed up (NAS pulls data/)
  current -> releases/<tag>   (for cron / CLI)
WEB/                      the subdomain's web folder (created by the hosting panel)
  index.php               1-line stub: require APP/releases/<tag>/public/index.php
  .htaccess, manifest.webmanifest, assets/   copied public files (nothing secret)
```
Two ways to connect them; the deploy picks based on the `DEPLOY_WEBROOT` secret:
- **Copy (set `DEPLOY_WEBROOT`)**: for hosts where the web folder cannot be replaced by a symlink.
  Each deploy copies the public files into `WEB` and rewrites the stub
  ([scripts/activate-release.sh](../scripts/activate-release.sh)). Files removed in a release are
  removed from `WEB`; anything the panel put there is left alone.
- **Symlink (no `DEPLOY_WEBROOT`)**: point the docroot at `APP/current/public`.

Either way code, config, passwords and photos never enter the web folder.

## 3. Config
`APP/shared/config.local.php` from `config/config.example.php`: `app_url`, `rp_id` (bare hostname),
`app_key` (`php bin/rookery key:generate`, **store a copy in your password manager**), `db`
(app user), `db_migrate` (migrate user). Then `chmod 600`.

## 4. Deploy key (CI -> host)
Dedicated key, only for deploys:
```bash
ssh-keygen -t ed25519 -C "rookerylist-deploy" -f rookery_deploy -N ''
```
On the host, add `rookery_deploy.pub` to `~/.ssh/authorized_keys` **restricted**:
```
restrict ssh-ed25519 AAAA... rookerylist-deploy
```
`restrict` turns off port/agent/X11 forwarding and PTY for this key.

## 5. Gitea secrets (repo -> Settings -> Actions -> Secrets)
`DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_PATH` (absolute path of APP), `DEPLOY_PHP`
(PHP 8.4 CLI path), `DEPLOY_SSH_KEY` (private key), `DEPLOY_KNOWN_HOSTS` (`ssh-keyscan -p PORT HOST`;
verify the fingerprint against your host's documentation or a first manual login), and for the copy
layout `DEPLOY_WEBROOT` (absolute path of WEB).

## 6. First deploy
`git tag -a vX.Y.Z -m "..." && git push --tags` -> CI tests, uploads, migrates, activates the release,
then verifies it is live (`current` link, web-root stub and `VERSION` all say the new tag). The deploy log ends
with `Verified live: vX.Y.Z`; anything else fails the job.
Then once: `php APP/current/bin/rookery invite --admin` to create the first account.

## 7. Cron (daily)
`php APP/current/bin/rookery cleanup` (expired sessions, rate limits, auto-clear, 7-day trash purge), and
the nightly database dump: see [BACKUP.md](BACKUP.md).

Use no `>>` redirect: `cleanup` appends its own line to `APP/shared/logs/cleanup.log` (`cleanup ok: …` or
`cleanup FAILED: …`), prints nothing on success, and on failure writes the error to stderr and exits 1.
Set the cron job to email only when there is output, and you get mail only when something went wrong.

## Rollback
Copy layout: `bash APP/releases/<previous-tag>/scripts/activate-release.sh APP <previous-tag> WEB`.
Symlink layout: `ln -sfn APP/releases/<previous-tag> APP/current`. Migrations are forward-only and backward-compatible
with the previous release, so the old code keeps working.
