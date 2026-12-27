# Backup & restore plan

## What matters (and where it lives)
| Asset | Location (server) | Replaceable? |
|---|---|---|
| Database (lists, items, accounts, passkeys) | MySQL `<db name>` | **No** - back up |
| Photos | `APP/data/uploads/` | **No** - back up |
| `app_key` | `APP/shared/config.local.php` | **No** - kept in the password manager. Losing it breaks authenticator-app codes and recovery codes (passkeys keep working). |
| DB passwords | `APP/shared/config.local.php` | Yes - reset in the panel, update the config |
| Code / releases | Git (Gitea) + `APP/releases/` | Yes - redeploy a tag |
| Deploy key, runner token | Gitea secret / runner volume | Yes - generate new ones |

## Layers
1. **Host's own daily full backup** (files + databases). Good baseline, but it lives with the same provider.
2. **Nightly DB dump on the server**, last 7 kept: `APP/data/backups/rookery-YYYYMMDD-HHMMSS.sql.gz` (mode 600),
   made by [scripts/backup-db.sh](../scripts/backup-db.sh) with the server-matching dump tool (`mysqldump8`
   preferred over an older `mysqldump`). Self-service restore in minutes.
3. **Off-host copy to the NAS**: the NAS **pulls** `APP/data/` (dumps + photos) nightly over SSH with
   its own key, locked on the web host to **read-only rsync of `APP/data` only** (`rrsync -ro`). `data/`
   contains no secrets; `shared/` (config, DB passwords) is unreachable for that key. Pulling (rather
   than the web host pushing) means the web host never holds a key to the NAS.

## Setup (once, on the server)
```bash
APP=~/private/rookerylist
# DB name for the dump
echo 'YOUR_DB_NAME' > $APP/shared/backup.dbname
# Credentials for the dump: the runtime user is enough (read rights; no locks needed)
cat > $APP/shared/backup.my.cnf <<'CNF'
[client]
user=rookeryapp
password=__PASTE__
socket=/path/to/mysql.sock
CNF
chmod 600 $APP/shared/backup.my.cnf $APP/shared/backup.dbname
nano $APP/shared/backup.my.cnf          # replace __PASTE__ (watch for stray line breaks!)
bash $APP/current/scripts/backup-db.sh $APP 7    # first run by hand: expect "backup ok"
```
Cron, nightly (e.g. 03:15). **No redirect needed** (since v0.3.1):
```
/bin/bash /home/USER/private/rookerylist/current/scripts/backup-db.sh /home/USER/private/rookerylist 7
```
- The `7` is how many dumps to keep (the newest 7, one week of nightly runs).
- The script writes one line per run to `shared/logs/backup.log` itself (`backup ok`, `backup skipped`,
  or `backup FAILED: … | <mysqldump's own error>`), so a control panel that discards cron output cannot
  hide anything.
- Success prints nothing (no cron mail). A failure is **also** printed to stderr, so if your host emails
  cron output you get an email only when something is wrong. Run by hand, it prints the result.
- It sets its own `PATH` (cron's is minimal) and prefers `mysqldump8`; override with `MYSQLDUMP=/path`.

## Restore
Restoring rewrites tables, so use the **migrations** user (it has CREATE/DROP):
```bash
APP=~/private/rookerylist
ls -1t $APP/data/backups/                                   # pick a dump
zcat $APP/data/backups/rookery-YYYYMMDD-HHMMSS.sql.gz \
  | mysql -S /path/to/mysql.sock -u rookerymigrate -p YOUR_DB_NAME     # use the MySQL 8 client if your host has several
```
Then: same release (or newer) of the code, the same `app_key` in `config.local.php`, and photos in
`data/uploads/`. Users keep their passkeys and sessions (sessions may simply have expired).

## Proving it works
- Every dump is checked before it is kept (gzip integrity + mysqldump's "Dump completed" trailer).
- The script skips (and logs `backup skipped`) if a dump younger than 2 hours exists, so a cron entry that fires repeatedly
  (some panels' "every N minutes" settings) can never rotate older dumps away. `FORCE=1` makes one now.
- **Test a restore regularly** (e.g. every 3 months, and after schema changes): copy a dump to the dev
  machine and load it into a scratch database in the Docker stack; compare row counts. A backup that
  has never been restored is only a hope.
- The dump uses `--hex-blob`, so binary columns (passkey IDs, token hashes) round-trip exactly
  (verified: identical SHA-256 of credential IDs and WebAuthn handles after restore).
