# Roadmap

What each version added, and what may come later.

## Done

- **v0.1.0**: foundation, auth, CI/CD ✅
- **v0.1.1**: invite permissions ("can invite" + per-member cap), lockable admin mode ✅
- **Add a device** (QR code to add a passkey on another phone or computer) ✅
- **v0.2.0**: lists and items, steps, completed section, sorting, move/copy, cleanup ✅
- **v0.2.1**: trash (7-day restore), steps on the list, parent auto-complete, step-aware counts ✅
- **v0.2.2**: photos on items ✅
- **v0.2.3**: Staples lists ✅ (linked items UI still to do)
- **Backup plan** ([docs/BACKUP.md](BACKUP.md)): nightly verified DB dumps (7 kept), host backups,
  off-host copy pulled to the NAS, restore tested ✅
- **v0.3.0**: sharing lists (links/QR, members, hide/leave, transfer, automatic succession), near-live updates ✅
- **v0.3.1**: lockout warnings; backup script writes its own log (silent on success, errors mailed by cron) ✅
- **v0.3.2**: warnings link straight to the card that fixes them; recovery-code warning only for authenticator users ✅
- **v0.3.3**: admin-only About card (release from a `VERSION` file stamped by the deploy build, schema, PHP, MySQL) ✅
- **v0.3.4**: `cleanup` logs itself and prints only errors, so cron emails just failures ✅
- **v0.3.5**: 🔍 search across all your lists (titles, notes, steps, completed items) ✅
- **v0.3.6**: deploy verifies the live version itself (job fails if the new tag is not live) ✅
- **v0.3.7**: same-name lists: "Costco · Ben's" labels, and join-and-move-my-items-in ✅
- **v0.3.8**: re-adding a completed item shows *you* as the one who added it; members are told to ask the owner to invite people ✅
- **v0.3.9**: re-adding a still-open item keeps who added it first ("already on the list (added by Ana)") ✅
- **v0.3.10**: 🔒 private lists (never shared), merge one list into another, members can copy but not move items off someone else's list ✅
- **v0.4.0**: works offline for reading (saved copy of your lists, app shell via service worker, 📴 bar) ✅
- **v0.4.1**: changes made offline (add, check off, edit) wait in an outbox and are sent when back online ✅
- **v0.5.0**: import from a Microsoft To Do export file (files only, never connected), repeats combined ✅
- **v0.5.1**: download your lists (JSON / Markdown / CSV, or a full backup .zip with photos); RookeryList reads its own download back in ✅
- **v0.5.2**: Markdown refinements: *Completed* section per list, lighter escaping, one file per list in the full backup ✅
- **v0.5.3**: photos come back from a full backup; import from CSV (ours, Outlook's, any sheet with a Title column) ✅
- **v0.5.4**: full backup: its CSV names each item's photo files; its rookerylist.md opens with links to the per-list files ✅
- **v0.5.5**: final logo: a Macaroni penguin with a flame crest (app icon) and with flame wings rising from ashes (sign-in and joining screens); original art, every concept kept in `docs/art/` ✅
- **v0.5.6**: send a backup or a list through the phone's share sheet (you press Send; RookeryList sends nothing); IMAP dropped ✅
- **v0.5.7**: PNG home-screen icons (Android 192/512 + maskable, iPhone apple-touch-icon) ✅
- **v0.5.8**: Send… works for big accounts: when gathering takes longer than the phone allows after a tap, a "Send it now" button finishes it ✅
- **v0.5.9**: Send… on Android: JSON/Markdown always go as .txt (Chrome refused .json with "Permission denied") ✅
- **v0.6.0**: installable by others: release .zip + .sha256 on every tag, `bin/rookery setup` / `upgrade` / `backup` (pure-PHP, restore-tested), INSTALL.md, safety .htaccess ✅
- **v0.6.1**: faster start: all app code loads at once, no duplicate requests, the offline copy refreshes after the screen shows (3 lists at a time) ✅
- **v0.6.2**: instant screens online: your lists, a list and Everything draw from this device's copy at once, then update from the server if anything changed (never undoing a tick you just made) ✅
- **v0.6.3**: similar items: Options → Find similar items groups look-alikes on a list (plurals, typos, "Kibble" inside "Puppy Kibble"); you tick, pick the name and merge (others to the trash), or mark them different (remembered for the list, undoable) ✅
- **v0.6.4**: "Looks like Kibble" when adding a look-alike: Use Kibble (yours to the trash, Kibble to the top) or Keep both (remembered) ✅
- **v0.6.5**: messages stay above the phone's on-screen keyboard (they used to hide behind it, buttons included) ✅
- **v0.6.6**: "added by Ana + Ben": everyone who asked for a still-open item, per list, cleared on check-off; Settings switch to hide names (only for you, all your devices) ✅
- **v0.6.7**: About RookeryList at the bottom of Settings (version, "Update ready" + Reload, credits) and the user guide inside the app (📖 How to use RookeryList, works offline, admin part for admins only) ✅
- **v0.6.8**: Recent security activity in plain words ("Merged two lists", not `list.merged`); a test makes sure every new event gets a label ✅
- **v0.6.9**: Recovery links are never quiet: the person sees an unused one and can cancel it; once used, their other devices ask "Was that you?" and "No" removes the new passkey; activity names the admin who made it ✅
- **v0.6.10**: Bigger, easier controls: on/off settings are switches (Show who added, 📌 Staples, 🔒 Private, Everything, invite options); picking lists (Export, Import, Similar items) uses big checkboxes; bigger radio buttons ✅
- **v0.6.11**: Your own top bar: pick a color and a name shown under RookeryList (Settings → Appearance), handy with more than one RookeryList; only you see it ✅
- **v0.6.12**: Settings is a short menu, like a phone's Settings app: You & appearance, Sign-in & security (a short "Ways to sign in" summary, each line opens its own page), Invite someone, Your lists in a file, About & help, and Sign out; a ● shows when something needs a look ✅
- **v0.6.13**: Share to RookeryList (Android): pick RookeryList in any app's share sheet, the text becomes an item and the link goes in its notes, the list you used last is already chosen. No files ✅
- **v1.0.0**: the first real-world success: live since Nov 23, 2026, used every day by a family on shared lists ✅
- **v1.0.1**: upkeep plan ([docs/UPKEEP.md](UPKEEP.md)) and the weekly check (security, live site, quarterly reminder). This public history starts here ✅
- **v1.0.2**: GitHub Actions (tests and the download on GitHub too) ✅
- **v1.1.0**: **MariaDB 11.4.5+ supported** alongside MySQL 8: every test runs on both, and same-title matching, search and A-to-Z sorting are proven identical. Setup refuses older databases with a plain message ✅
- **v1.1.1**: SECURITY.md (report problems privately with GitHub's button), setup and INSTALL mention MariaDB, a flaky test fixed ✅

## Later / to be discussed

- **No sounds or vibration (decided 2026-11-26)**: a web app can't see the phone's ringer switch on Android (its
  sounds play at media volume), so it could make noise when someone's phone is meant to be quiet. Not worth it.

- Import reader for Microsoft's official To Do export (once published); To Do photo attachments
- Separate project: a simple cross-platform, download-only To Do export app for non-technical people

- **Reminders + notifications: ON HOLD (nice to have, decided 2026-11-27)**: not planned, because it brings the
  complexity we have avoided, above all depending on other services (even self-hosted ones). If ever revisited, one design talk: due-date alerts and reminders (a daily recurring reminder list), unread
  count on the app icon, a highlight when someone adds to a shared list. Push when the app is closed needs a
  decision against "no connections to other services": browser push always goes through Google's / Apple's /
  Mozilla's push servers (encrypted, no account linked); the self-hosted alternative is ntfy (needs its app)

## Last: go public

Always the final step, after every other task, including new ones found later (decided 2026-11-27).

**Go public**: the git history was replaced by a fresh start (v1.0.1; files reviewed for personal details); trademarks:
USPTO search done 2026-12-27 by the maintainer: no "RookeryList" or "Rookery List"; the one "Rookery" mark in class 42 is for artwork and art-collection inventory (different goods), so nothing relevant (a reasonable check, not legal advice). (Reverse image search of the logo:
done 2026-11-26 by the maintainer, no conflict found.) **MariaDB support: done** (v1.1.0: MariaDB 11.4.5+ knows
MySQL 8's collation natively, so no shim; CI runs every test on MySQL 8.4 and MariaDB 11.4).
