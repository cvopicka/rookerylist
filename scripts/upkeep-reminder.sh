#!/usr/bin/env bash
# The quarterly upkeep reminder (weekly check, first Monday of Jan/Apr/Jul/Oct). Prints Markdown.
# Keep WATCH in step with docs/UPKEEP.md "Dates to watch".
set -uo pipefail
cat <<'TXT'
Time for the quarterly upkeep (about an hour). Full steps: docs/UPKEEP.md "Every 3 months".

- [ ] Update PHP packages (composer update), run the tests and PHPStan
- [ ] Update the pinned CI actions and gitleaks (releases at least 2 weeks old; CLAUDE.md "Updating pinned CI dependencies")
- [ ] Check the Gitea runner: act_runner release and image digest (docs/gitea-runner/README.md)
- [ ] Look at the dates below
- [ ] Tag a patch release and push it (the deploy proves it all still works)
TXT
echo
echo "### PHP packages with newer versions"
echo '```'
composer outdated --direct --locked --no-interaction 2>&1 || true
echo '```'
echo
echo "### Dates to watch"
# date|what|what to do when it gets close
WATCH='2027-06-30|Microsoft To Do shuts down|Has Microsoft published its official export? Add a reader for it (import core is ready).
2028-12-31|PHP 8.4 security fixes end|Move to a newer PHP: host panel, CI php-version, Docker image, then test.
2029-05-31|Ubuntu 24.04 runner image standard support ends|Move the runner label to a newer image.
2032-04-30|MySQL 8.4 LTS support ends|Ask the host about MySQL 9.x LTS; test in Docker first.'
now=$(date -u +%s)
while IFS='|' read -r when what todo; do
  days=$(( ( $(date -u -d "$when" +%s) - now ) / 86400 ))
  if [ "$days" -lt 0 ]; then flag="❗ PASSED"; elif [ "$days" -lt 365 ]; then flag="⚠️ $days days left"; else flag="ok ($((days / 30)) months)"; fi
  echo "- **$when** $what: $flag"
  [ "$days" -lt 365 ] && echo "  - $todo"
done <<<"$WATCH"
exit 0
