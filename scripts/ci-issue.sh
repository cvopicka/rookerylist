#!/usr/bin/env bash
# Open an issue with this title, or comment on the open one that already has it (CI only).
# Usage: ci-issue.sh "Title" body.md      Needs TOKEN, API and RUN_URL in the environment.
set -euo pipefail
TITLE="$1"
BODY=$(printf 'Run: %s\n\n%s\n\nWhat to do: docs/UPKEEP.md\n' "$RUN_URL" "$(cat "$2")")
EXISTING=$(curl -sSf -H "Authorization: token $TOKEN" "$API/issues?state=open&type=issues&limit=50" \
  | python3 -c 'import sys,json; t=sys.argv[1]; print(next((str(i["number"]) for i in json.load(sys.stdin) if i["title"]==t), ""))' "$TITLE")
if [ -n "$EXISTING" ]; then
  python3 -c 'import json,sys; print(json.dumps({"body": sys.stdin.read()}))' <<<"$BODY" \
    | curl -sSf -X POST -H "Authorization: token $TOKEN" -H "Content-Type: application/json" -d @- "$API/issues/$EXISTING/comments" >/dev/null
  echo "Commented on issue #$EXISTING: $TITLE"
else
  python3 -c 'import json,sys; print(json.dumps({"title": sys.argv[1], "body": sys.stdin.read()}))' "$TITLE" <<<"$BODY" \
    | curl -sSf -X POST -H "Authorization: token $TOKEN" -H "Content-Type: application/json" -d @- "$API/issues" >/dev/null
  echo "Opened issue: $TITLE"
fi
