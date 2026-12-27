# Exporting Microsoft To Do (insurance before the 2027-06-30 shutdown)

[tools/ms-todo-export.php](../tools/ms-todo-export.php) downloads **all** your To Do data via the Microsoft
Graph API, read-only: every list, task, step (checklist item), note, due date, reminder, importance,
completion state, linked resource and attachment.

## One-time: register an app (free, ~5 minutes)
https://entra.microsoft.com → **App registrations → New registration**
- Name: anything (e.g. "RookeryList To Do export"), **Personal Microsoft accounts only**, no redirect URI.
- **Authentication → Allow public client flows: Yes** (device-code sign-in, no client secret needed).
- **API permissions → Microsoft Graph → Delegated → `Tasks.Read`** (read-only; nothing else).
- Copy the **Application (client) ID** (not a secret).

## Run
```bash
php tools/ms-todo-export.php --client-id=<Application (client) ID> --out=<folder>
```
Open the printed link, enter the code, sign in, approve. The consent screen also lists "maintain access
to data you have given it access to" (`offline_access`): that lets a long export renew its one-hour
sign-in instead of stopping with a 401. Steps and links are fetched together with their tasks, so even
thousands of tasks take only a few minutes. Output: `<folder>/ms-todo-export-<UTC time>/`
with `export.json`, `attachments/`, and `manifest.json` (counts + SHA-256 of every file).

If Microsoft is slow it says "(still waiting for Microsoft…)". A reply that takes over 5 minutes or is
oversized is tried 3 times and then skipped; so is a list whose pages repeat. The export still finishes,
and each skip is listed under `problems` in export.json (with `exportIncomplete` on that list): run it
again later to fill the gap. To see every request while it runs (path, status, size, time; never the sign-in),
add `MSTODO_DEBUG=1` to the environment (with Docker: `docker compose exec -e MSTODO_DEBUG=1 app php …`).

## Privacy & safety
- Your sign-in is only ever sent to Microsoft Graph: a next-page link pointing anywhere else is not followed.
- Read-only permission; the access and renewal tokens stay in memory and are never written to disk.
- The output folder is created mode 700 (files 600) and is gitignored (`ms-todo-export-*/`). It holds your
  personal data: copy it to the NAS, keep it private, and re-run periodically until the import is done.
- Remove the app's access any time: https://account.microsoft.com/privacy/app-access
