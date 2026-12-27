# Features

Everything RookeryList does today, in detail. The short version is in the [README](../README.md).

## Features (current)

What the app must do and why, with stable IDs: [docs/REQUIREMENTS.md](REQUIREMENTS.md).

- **Lists and items**: title, notes, due date, important ⭐, and **steps** (sub-items). Quick-add for
  shopping-style entry. Completed items stay in a collapsible **Completed** section and can be brought back
  with one tap. Completing an item completes its steps; bringing it back re-opens them.
- **Sharing** (👥): the owner invites someone with a single-use link or QR code (valid 7 days; the
  person must already have an account and be signed in; nobody can look up who has an account, and members
  see each other's display names only, never emails). Everyone on a list can add, edit, check off and remove
  items; only the owner renames, deletes, clears completed, changes auto-delete/type, invites or removes
  people. Members can **hide** or **leave** a list. The owner can **make someone else the owner**; deleting a
  shared list offers "Give it to … instead" or "Delete for everyone". If an owner's account is disabled, each
  shared list passes automatically to its longest-standing active member (notice + audit entry);
  administrators never see or move anyone's lists. Shared lists show "added by" / "✓ name" quietly ("added by Ana + Ben" when several asked; each person can hide names in Settings).
  Sort order, list order, "Show in Everything" and hidden are **per person**. Joining when you already have
  an unshared list with the same name offers **"Join and move my items in"** (duplicates combined, items
  stay with the owner's list, your empty list goes to the trash) or **"Join and keep both"**; a shared list
  whose name clashes with one of yours is shown as **"Costco · Ben's"** everywhere. Short notices tell you when
  someone joins, leaves, removes you or hands you a list.
- **🔍 Search** across every list you are on (shared and hidden ones too), including completed items:
  titles, notes and steps, ignoring case and accents ("jalapeno" finds "Jalapeño"). Results are grouped by
  list with matches highlighted; Back from an item returns to the results.
- **Send a backup or a list** (share sheet, decided 2026-11-26): on phones, *Download your lists* also has
  **Send…**, which hands the file to the phone's Share (Gmail, Messages, Drive…); you choose who gets it and press
  Send. JSON goes as `…-backup.txt` and Markdown as `…-lists.txt` (Android only shares text, CSV, PDF and
  images, and wrongly says yes when asked about .json); the import reads a backup by its contents. Each list's
  Options has **📤 Send this list**: what's still to do as plain text (☐ Milk). Without a share sheet it is
  copied. RookeryList never sends email, stores no mailbox password, and has no backup schedule or reminders:
  the button is there when you want it.
- **Download your lists**: Settings → *Your lists in a file* → *Download your lists*. Tick lists (all you're on,
  shared ones marked with whose they are), then JSON (complete, and RookeryList can bring it back in), Markdown,
  CSV (formula-safe, opens in a spreadsheet) or a **full backup .zip** (all three, one Markdown file per list for
  notes apps like Obsidian or Joplin, and every photo). Markdown shows each list's open items, then a *Completed* section. Built in
  the browser from the same data the app loads, so no new server endpoint; nobody's name is in the file except
  whose list it is. Bringing a download back in reads the JSON (or the JSON inside the .zip); 📌 staples lists
  come back as new staples lists (unticked if you already have one by that name), and photos come back from
  the .zip (a photo the item already has is skipped, so bringing a backup in twice doubles nothing).
- **Import from CSV**: our own CSV download, classic Outlook's tasks export, or any spreadsheet saved as CSV
  with a *Title* (or *Subject*) column. Optional columns: List, Done/Status, Completed, Due, Important/Priority,
  Notes, Steps, Added. Dates like 3/4/2026 follow this computer's day/month order (13/4/2026 is read either
  way). Without a List column, the file name becomes the list name.
- **Markdown is deliberately not imported** (decided 2026-11-26): it is written for people, and reading it back
  would mean guessing, which could bring in wrong data.
- **Import from Microsoft To Do (files only)**: Settings → *Bring in lists from a file* reads a To Do export file in
  the browser (RookeryList never connects to anyone's Microsoft account), previews each list ("3,801 tasks →
  2,088 items"), lets you tick lists and choose *new list* or *add to my existing one*, then sends items in
  small batches. Repeats are combined (one item per title; open if any copy is open; notes and steps combined),
  completed history comes in for search, and importing the same file again doubles nothing. Lists that are
  mostly repeating reminders start unticked. Reads the export from `tools/ms-todo-export.php` today;
  Microsoft's own export gets a reader once it exists.
- **Works offline**: while online the app keeps a copy of every list you're on (IndexedDB, refreshed
  every minute while open, only changed lists re-downloaded); a service worker keeps the app itself. With no
  connection (or the host down) it opens from that copy under a slim amber **📴 Offline** bar. Adding,
  checking off and editing items still work: those changes wait in an outbox on the device (marked ⏳) and
  are sent in order when the server is back ("All caught up ✓"). A change that can no longer apply (the item
  was removed meanwhile) is listed, never dropped silently. New lists, photos, sharing and account changes
  need a connection. Signing out wipes the copy (with a warning if changes are still waiting); another
  account signing in on the device wipes it too.
- **Near-live updates**: an open list (and the Lists page) asks the server every 15 s, and when you return to
  the app, whether anything changed (a cheap per-list change counter) and reloads only then. No long-lived
  connections, so it works on shared hosting.
- **🐧 Everything**: one view of every open item from all shopping lists that have "Show in Everything" on
  for you (default on; staples and hidden lists never). Linked items appear once with all their lists. Lists can be **dragged** into
  any order on the Lists page.
- **Sorting** per list: newest first (default), drag to reorder, A to Z, due date, important first.
- **Move / copy** items between lists (copies are independent and include steps). On someone else's shared
  list members can copy but not move (moving has no trash/undo).
- **🔒 Private lists**: an owner option on unshared lists; a private list can't be shared or merged away.
- **Merge lists**: Options → "Merge into another list…" moves everything into the list you keep (duplicates
  combined) and trashes the empty one. The list merged away must be yours, unshared and not private.
- **Similar items**: Options → "Find similar items" suggests look-alikes on a list (Kibble / Kibbles / Puppy Kibble);
  you merge them into one (the rest go to the trash) or mark them different. Nothing merges by itself.
  Adding a look-alike asks "Looks like Kibble": use that one, or keep both.
- **Cleanup**: "Clear completed" on demand, and an optional per-list auto-delete of completed items
  (off by default).
- **Trash**: nothing is deleted immediately. Removed items, cleared/auto-cleared completed items and
  deleted lists go to a trash, restorable (with Undo right after) for **7 days**, then purged by
  housekeeping. Only the owner can delete from the trash early.
- **Staples lists** (📌): lists of things you buy again and again. Staples are never checked off; **Add to…**
  copies one onto a shopping list (notes, steps and photos included), remembering the last list used.
  If it is already open there nothing changes; if it was completed there it comes back; if it is already
  waiting on another shopping list, the **same item** is linked onto this list too (checking it off anywhere
  checks it off everywhere). Copies show
  `📌 <staples list>`; staples show `on <list>` while a copy is open.
- **Photos** (up to 4 per item): the browser shrinks photos to ≤1600 px and re-encodes them as JPEG
  (dropping EXIF/GPS); the server verifies the JPEG, strips any remaining metadata segments (no GD/Imagick
  needed), stores it outside the web root under a random name, and serves it only through an
  access-checked endpoint. Photos follow their item into the trash and are deleted from disk on purge.
- **No duplicates per list**: adding a title that is already on the list (case/accent-insensitive) bumps the
  existing item to the top and brings it back if completed, instead of creating a second one.
- **Same item, several stores**: adding a title that is already open on another of your shopping lists (yours
  or shared with you) puts
  that **same item** on this list too (a linked item: check it off anywhere, done everywhere). "Keep
  separate" splits it into an independent copy. Removing it takes it off one list, or "Remove from all lists".
- **"Also check off…"**: ticking off a step or item offers (never forces) to tick off same-named open
  steps/items on the same list and same-named separate items on your other lists.
- **Steps on the list**: steps show under their item and can be ticked there; ticking the last step
  completes the item, un-ticking one re-opens it. Open counts include open steps (not their parent).

- **Passkey sign-in** (WebAuthn, user verification required): fingerprint, face or screen lock; phishing-resistant.
- **Fallback sign-in**: password (Argon2id) **plus** authenticator-app code (TOTP). There is no password-only sign-in.
- **One-time recovery codes** (HMAC-stored) and admin-issued **recovery links**.
- **Add a device**: a signed-in user (recent sign-in required) gets a QR code with a single-use, 10-minute
  link that creates a passkey on another phone/computer for the same account. Only the newest link works;
  other sessions stay signed in. (Phone → computer also works natively via the passkey "use a phone" QR.)
- **Invite-only accounts**: no public registration. Roles: *member* and *admin*, plus a per-member
  **"can invite"** permission (off by default). Members who may invite are capped at
  `member_invite_cap` open invitations and can never create admin invites; every account records who invited it.
  Admin invitations can pre-grant "can invite" to the new person. Any invitation can be **locked to an
  email address**; the server then ignores whatever address the browser sends. Users can change their
  own email later (re-auth required, old and new address recorded in the audit log). Email ownership is
  not verified by mail: email is a contact/username, never a sign-in or recovery channel.
- **Session management**: see every signed-in device, sign out one or all.
- **Lockout warnings** (`GET /api/account/safety`): banners on the Lists page when you can sign in on only
  one device, use an authenticator app but have fewer than 3 recovery codes, or are the only active
  administrator. Each banner links straight to the card that fixes it (`#/settings/recovery`, etc.).
  "Later" snoozes one for 14 days on that device; it returns until fixed.
- **Recovery links are never quiet** (v0.6.9): the same `safety` answer lists unused recovery links made for
  you (`DELETE /api/account/recovery-links/{id}` cancels one) and used ones this sign-in method hasn't
  answered (`POST /api/account/recovery-alerts/{id}/ok` or `/remove`). Each session remembers how it signed
  in (`passkey:<id>` or `password`), so the passkey a link made can only answer for itself.
- **Security activity log** per user (sign-ins, failures, credential changes).
- **Rate limiting** on every authentication endpoint (MySQL-backed, no Redis needed).
