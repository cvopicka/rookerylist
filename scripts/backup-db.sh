#!/usr/bin/env bash
# Nightly database dump, run from cron ON THE SERVER.
#   usage: backup-db.sh APP_PATH [KEEP]
#   e.g.   backup-db.sh /home/you/private/rookerylist 7
#
# Reads credentials from APP_PATH/shared/backup.my.cnf (mode 600), e.g.:
#   [client]
#   user=rookeryapp
#   password=...
#   socket=/path/to/mysql.sock
#   [mysqldump]
#   default-character-set=utf8mb4
# and the database name from APP_PATH/shared/backup.dbname (one line).
# The runtime (SELECT-only for this purpose) user is enough: --single-transaction needs no locks,
# --no-tablespaces avoids the PROCESS privilege.
# Writes APP_PATH/data/backups/rookery-YYYYMMDD-HHMMSS.sql.gz (mode 600), keeps the newest KEEP (default 7).
# data/ is the folder an off-site backup (e.g. the NAS) may read; it contains no secrets.
# Dump tool: $MYSQLDUMP if set, else mysqldump8 (matches a MySQL 8.x server), else mysqldump.
# Safety: skips (and logs it) if a dump younger than $MIN_HOURS (default 2) exists, so a mis-set
# cron (e.g. "every minute during hour 3") cannot rotate last week's dumps away. 2h is enough to absorb
# repeats within one hour without ever swallowing a normal nightly run. FORCE=1 overrides.
#
# Logging: every run appends one line to APP/shared/logs/backup.log BY ITSELF (control panels may
# swallow cron output). Success is silent on stdout when run from cron, so cron mails nothing; any
# failure is ALSO printed to stderr, so cron's own mail-on-output reports it. Run by hand (a terminal),
# it prints the result too. Cron line needs no redirect:
#   /bin/bash APP/current/scripts/backup-db.sh APP 7
set -euo pipefail
umask 077
# Cron starts with a minimal PATH. Add the usual places for MySQL client tools.
export PATH="/usr/local/bin:/usr/bin:/bin:${PATH:-}"

APP="${1:?app path}"; KEEP="${2:-7}"
LOG_DIR="$APP/shared/logs"; mkdir -p "$LOG_DIR"; LOG="$LOG_DIR/backup.log"
ERR_FILE=""
log()  { local line; line="$(date -u +%FT%TZ) $*"; echo "$line" >> "$LOG"; if [[ -t 1 ]]; then echo "$line"; fi; }
fail() {
    local msg="backup FAILED: $*"
    if [[ -n "$ERR_FILE" && -s "$ERR_FILE" ]]; then msg+=" | $(head -c 600 "$ERR_FILE" | tr '\n' ' ')"; fi
    echo "$(date -u +%FT%TZ) $msg" >> "$LOG"
    echo "RookeryList $msg" >&2
    [[ -n "$ERR_FILE" ]] && rm -f "$ERR_FILE"
    [[ -n "${TMP:-}" ]] && rm -f "$TMP"
    exit 1
}
trap 'fail "unexpected error at line $LINENO (exit $?)"' ERR

[[ "$KEEP" =~ ^[0-9]+$ && "$KEEP" -ge 1 ]] || fail "KEEP must be a positive number"
CNF="$APP/shared/backup.my.cnf"
[[ -f "$CNF" ]] || fail "missing $CNF"
[[ -f "$APP/shared/backup.dbname" ]] || fail "missing $APP/shared/backup.dbname"
DBNAME="$(head -1 "$APP/shared/backup.dbname" | tr -d '[:space:]')"
[[ "$DBNAME" =~ ^[A-Za-z0-9_]+$ ]] || fail "bad database name in backup.dbname"
[[ "$(stat -c %a "$CNF")" == "600" ]] || fail "$CNF must be mode 600"

MYSQLDUMP="${MYSQLDUMP:-$(command -v mysqldump8 || command -v mysqldump || true)}"
[[ -x "$MYSQLDUMP" ]] || fail "no mysqldump found (PATH=$PATH); set MYSQLDUMP=/full/path"

OUT_DIR="$APP/data/backups"
mkdir -p "$OUT_DIR"; chmod 700 "$OUT_DIR"
MIN_HOURS="${MIN_HOURS:-2}"
[[ "$MIN_HOURS" =~ ^[0-9]+$ ]] || fail "MIN_HOURS must be a number"
if [[ "${FORCE:-0}" != "1" ]] && [[ -n "$(find "$OUT_DIR" -maxdepth 1 -name 'rookery-*.sql.gz' -mmin -$((MIN_HOURS * 60)) -print -quit)" ]]; then
    log "backup skipped: a dump younger than ${MIN_HOURS}h already exists (FORCE=1 to override)"
    exit 0
fi

STAMP="$(date -u +%Y%m%d-%H%M%S)"
TMP="$OUT_DIR/.rookery-$STAMP.sql.gz.partial"
FINAL="$OUT_DIR/rookery-$STAMP.sql.gz"
ERR_FILE="$OUT_DIR/.rookery-$STAMP.err"   # mysqldump's own error text, quoted in the failure message

# Dump to a partial file first; only a complete, verified dump gets the real name.
"$MYSQLDUMP" --defaults-extra-file="$CNF" \
    --single-transaction --quick --no-tablespaces --hex-blob \
    --skip-lock-tables --set-gtid-purged=OFF --default-character-set=utf8mb4 \
    "$DBNAME" 2> "$ERR_FILE" | gzip -9 > "$TMP" || fail "mysqldump failed"
gzip -t "$TMP" || fail "dump file is corrupt"
zcat "$TMP" | tail -1 | grep -q "Dump completed" || fail "dump incomplete"
mv "$TMP" "$FINAL"
rm -f "$ERR_FILE"; ERR_FILE=""

# Retention: newest KEEP dumps only.
ls -1t "$OUT_DIR"/rookery-*.sql.gz 2>/dev/null | tail -n +"$((KEEP + 1))" | xargs -r rm -f
rm -f "$OUT_DIR"/.rookery-*.partial
log "backup ok: $(basename "$FINAL") ($(du -h "$FINAL" | cut -f1)), keeping $KEEP, via $("$MYSQLDUMP" --version | grep -oE 'Ver [^ ]+|Distrib [^ ,]+' | head -1)"
