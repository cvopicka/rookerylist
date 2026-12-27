#!/usr/bin/env bash
# Runs ON THE SERVER (piped over SSH by the CI deploy job).
#   usage: deploy-remote.sh DEPLOY_PATH RELEASE PHP_BINARY [WEB_ROOT]
#
# With WEB_ROOT (hosts where the web folder cannot be a symlink): public files are
# copied into WEB_ROOT and a 1-line index.php stub loads the app from DEPLOY_PATH
# (see scripts/activate-release.sh). Without it: point the docroot at DEPLOY_PATH/current/public.
#
# Layout (zero-downtime "atomic symlink" deploys):
#   DEPLOY_PATH/
#     releases/v0.1.0/ ...      one folder per release
#     shared/config.local.php   real config, created once by hand, never in git
#     shared/logs/              persistent logs
#     data/uploads/             photos (must survive deploys!)
#     data/backups/             nightly DB dumps (scripts/backup-db.sh)
#     current -> releases/v0.1.0   (symlink layout: the docroot is current/public)
#   data/ holds everything worth backing up and NO secrets, so an off-site
#   backup key can be locked to it (read-only rrsync). Secrets stay in shared/.
#
# Roll back:  bash DEPLOY_PATH/releases/<previous>/scripts/activate-release.sh DEPLOY_PATH <previous> WEB_ROOT
#             (symlink layout: ln -sfn releases/<previous> DEPLOY_PATH/current)
set -euo pipefail

DEPLOY_PATH="$1"; RELEASE="$2"; PHP="${3:-php}"; WEB_ROOT="${4:-}"
[[ "$RELEASE" =~ ^v[0-9A-Za-z.\-]+$ ]] || { echo "bad release name"; exit 1; }
TARBALL="$DEPLOY_PATH/incoming/rookerylist-$RELEASE.tgz"
DIR="$DEPLOY_PATH/releases/$RELEASE"

[[ -f "$DEPLOY_PATH/shared/config.local.php" ]] || { echo "Missing $DEPLOY_PATH/shared/config.local.php (see docs/DEVELOPMENT.md)"; exit 1; }
mkdir -p "$DEPLOY_PATH/releases" "$DEPLOY_PATH/shared/logs" "$DEPLOY_PATH/data/uploads" "$DEPLOY_PATH/data/backups"
chmod 700 "$DEPLOY_PATH/data" "$DEPLOY_PATH/data/backups"; chmod 750 "$DEPLOY_PATH/data/uploads"
# One-time move from the old location (photos used to live in shared/uploads).
if [[ -d "$DEPLOY_PATH/shared/uploads" && ! -L "$DEPLOY_PATH/shared/uploads" ]]; then
    if [[ -n "$(ls -A "$DEPLOY_PATH/shared/uploads")" ]]; then
        cp -a "$DEPLOY_PATH/shared/uploads/." "$DEPLOY_PATH/data/uploads/"
    fi
    rm -rf "$DEPLOY_PATH/shared/uploads"
fi

rm -rf "$DIR.tmp" && mkdir -p "$DIR.tmp"
tar -xzf "$TARBALL" -C "$DIR.tmp"
rm -f "$TARBALL"

ln -sfn "$DEPLOY_PATH/shared/config.local.php" "$DIR.tmp/config/config.local.php"
rm -rf "$DIR.tmp/storage/logs" && ln -sfn "$DEPLOY_PATH/shared/logs" "$DIR.tmp/storage/logs"
rm -rf "$DIR.tmp/storage/uploads" && ln -sfn "$DEPLOY_PATH/data/uploads" "$DIR.tmp/storage/uploads"
chmod 600 "$DEPLOY_PATH/shared/config.local.php"

rm -rf "$DIR" && mv "$DIR.tmp" "$DIR"

# Migrations run BEFORE the switch, so they must stay compatible with the
# previous release (add columns/tables first; drop old ones in a later release).
"$PHP" "$DIR/bin/rookery" migrate

if [[ -n "$WEB_ROOT" ]]; then
    bash "$DIR/scripts/activate-release.sh" "$DEPLOY_PATH" "$RELEASE" "$WEB_ROOT"
else
    ln -sfn "$DIR" "$DEPLOY_PATH/current.new" && mv -Tf "$DEPLOY_PATH/current.new" "$DEPLOY_PATH/current"
    echo "Activated $RELEASE"
fi

# Keep the 5 newest releases
ls -1dt "$DEPLOY_PATH"/releases/*/ | tail -n +6 | xargs -r rm -rf

# Verify what is live now (the same check the maintainer used to run by hand). Any mismatch
# exits non-zero, so the CI deploy job turns red instead of reporting a deploy that did not happen.
LIVE_STUB=""
LIVE_CURRENT="$(basename "$(readlink -f "$DEPLOY_PATH/current")")"
[[ "$LIVE_CURRENT" == "$RELEASE" ]] || { echo "VERIFY FAILED: current points to '$LIVE_CURRENT', expected $RELEASE"; exit 1; }
if [[ -n "$WEB_ROOT" ]]; then
    LIVE_STUB="$(grep -o 'deploy (v[^)]*)' "$WEB_ROOT/index.php" || true)"
    [[ "$LIVE_STUB" == "deploy ($RELEASE)" ]] || { echo "VERIFY FAILED: web root says '$LIVE_STUB', expected deploy ($RELEASE)"; exit 1; }
fi
if [[ -f "$DIR/VERSION" ]]; then
    [[ "$(cat "$DIR/VERSION")" == "$RELEASE" ]] || { echo "VERIFY FAILED: VERSION file says '$(cat "$DIR/VERSION")'"; exit 1; }
fi
echo "Verified live: $RELEASE${LIVE_STUB:+ ($LIVE_STUB in web root)}"
