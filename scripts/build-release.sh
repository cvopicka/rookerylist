#!/usr/bin/env bash
# Builds a release from a checkout whose vendor/ holds production dependencies only
# (composer install --no-dev). Used by CI for both the deploy and the public download.
#   usage: scripts/build-release.sh vX.Y.Z
# Writes:
#   build/release.tgz                    what the CI deploy uploads to the server
#   build/rookerylist-vX.Y.Z.zip         the download for people installing it themselves (INSTALL.md)
#   build/rookerylist-vX.Y.Z.zip.sha256  its checksum, so a download can be checked
set -euo pipefail
RELEASE="${1:?release name, e.g. v0.6.0}"
[[ "$RELEASE" =~ ^v[0-9A-Za-z.\-]+$ ]] || { echo "bad release name: $RELEASE"; exit 1; }
cd "$(dirname "$0")/.."
[[ -d vendor ]] || { echo "vendor/ missing: run composer install --no-dev first"; exit 1; }
[[ ! -e config/config.local.php ]] || { echo "refusing to build: config/config.local.php exists (it holds secrets)"; exit 1; }

printf '%s\n' "$RELEASE" > VERSION   # shown on the Admin page and by bin/rookery
# Only what a server needs: no tests, docs (except the user guide, shown in the app), docker or dev config,
# and never real settings.
FILES=(.htaccess bin config/config.example.php migrations public scripts src templates vendor
       storage/logs/.gitkeep storage/uploads/.gitkeep LICENSE VERSION INSTALL.md docs/USER_GUIDE.md)
rm -rf build && mkdir -p build/stage/rookerylist
tar -czf build/release.tgz "${FILES[@]}"
tar -cf - "${FILES[@]}" | tar -xf - -C build/stage/rookerylist
chmod +x build/stage/rookerylist/bin/rookery
(cd build/stage && zip -qrX "../rookerylist-$RELEASE.zip" rookerylist)
(cd build && sha256sum "rookerylist-$RELEASE.zip" > "rookerylist-$RELEASE.zip.sha256")
rm -rf build/stage
echo "Built release.tgz and rookerylist-$RELEASE.zip"
cat "build/rookerylist-$RELEASE.zip.sha256"
