#!/usr/bin/env bash
# Is the live site working? Prints a Markdown problem report (nothing when all is well).
# Usage: check-live.sh https://lists.example.org     (the weekly check passes the LIVE_URL secret)
# Each check tries 3 times, 30 s apart, so a passing hiccup is not reported.
set -uo pipefail
URL="${1%/}"
if [ -z "$URL" ]; then
  printf '## Live site not checked\nAdd the repository secret LIVE_URL (the app address) so the weekly check can test it.\n'
  exit 0
fi
try() { for i in 1 2 3; do "$@" && return 0; [ "$i" -lt 3 ] && sleep 30; done; return 1; }
# Read the whole answer first: grep -q in a pipe can stop early and make curl fail (false alarm).
# shellcheck disable=SC2329  # called through try()
page() { local b; b=$(curl -sf --max-time 20 "$URL/") && grep -q '<title>RookeryList' <<<"$b"; }
# shellcheck disable=SC2329
api() { local b; b=$(curl -sf --max-time 20 "$URL/api/session") && grep -q '"authenticated"' <<<"$b"; }
# The session API answers from the database, so this also proves the database is up.
try page || printf '## The app page does not load\n%s/ did not answer with the RookeryList page (3 tries).\n' "$URL"
try api || printf '## The app API does not answer\n%s/api/session failed (3 tries). Often the database, PHP version or config on the host.\n' "$URL"
case "$URL" in https://*)
  host=${URL#https://}; host=${host%%/*}
  end=$(echo | openssl s_client -servername "${host%%:*}" -connect "$host$( [[ $host == *:* ]] || echo :443)" 2>/dev/null \
        | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)
  if [ -z "$end" ]; then
    printf '## HTTPS certificate could not be read\n'
  else
    days=$(( ( $(date -u -d "$end" +%s) - $(date -u +%s) ) / 86400 ))
    echo "Certificate: $days days left" >&2
    [ "$days" -ge 14 ] || printf '## HTTPS certificate expires in %s days\nThe automatic renewal (host control panel, Let'"'"'s Encrypt) seems to have failed. Expires: %s\n' "$days" "$end"
  fi;;
esac
exit 0
