# RookeryList requirements

A **living** record of what RookeryList must do and why, written from the decisions made while building it
and from how the code behaves today. It describes the product; it does not freeze it. When we change our
minds, we change this file in the same commit as the code (see "How this document is used" at the end).

Requirement IDs (`SHR-3`, `PRV-1`…) are stable: refer to them in commits, tests and discussions. A
requirement that is dropped keeps its ID with a note, so old references still make sense.

---

## 1. Purpose and people

**Purpose.** Replace Microsoft To Do (which shuts down on 2027-06-30) for a household: shopping and to-do
lists that can be shared, work well on a phone, and stay under the owner's control on their own hosting.

**People.**
- **Members**: everyday users, mostly **non-technical**. They use lists on their phones and must never
  need to understand passkeys, servers or backups.
- **Administrator**: the person who runs the server. Technical (comfortable with SSH and databases), but
  administers **accounts**, never other people's content.

## 2. Guiding principles

- **P-1 Plain language.** Everything a member sees is short and non-technical, with light penguin flavor
  in small touches only. Errors say what to do next.
- **P-2 Nothing is lost by accident.** Removing goes to a trash with Undo; dangerous actions ask twice and
  say exactly what will happen. Some friction is deliberate.
- **P-3 The owner controls their data.** Only a list's owner decides who is on it and what happens to the
  list itself.
- **P-4 Admins manage accounts, never content.** No admin feature may read, list, move or reassign anyone
  else's lists, items or photos.
- **P-5 Private by default, secure by default.** Least privilege everywhere; hardening unless the upkeep
  is excessive. The repository may become public, so no host details or secrets ever go into it.
- **P-6 Works on cheap shared hosting.** PHP + MySQL only, no long-lived connections, no build step, no
  extra services.
- **P-7 Bigger features are discussed first.** Anything that adds real complexity (reminders, due-date
  alerts, new roles…) is talked through with the maintainer before it is built.
- **P-8 Standalone: no connections to other services.** RookeryList never signs in to, links to, or holds
  access to anyone's account elsewhere (Microsoft or otherwise). Data comes in only as a file the person
  gives it, so nobody can believe RookeryList changed or deleted anything in another service.

---

## 3. Accounts and sign-in (AUTH)

- **AUTH-1** Accounts are **invite-only**. There is no public sign-up and no way to look up whether
  someone has an account.
- **AUTH-2** The main way to sign in is a **passkey** (fingerprint, face or screen lock).
- **AUTH-3** The fallback is **password plus authenticator-app code**. A password alone never signs anyone in.
- **AUTH-4** **Recovery codes** (one-time) stand in for the authenticator code. They only matter to people
  who use an authenticator app.
- **AUTH-5** A signed-in person can **add a device** with a QR code (single use, 10 minutes).
- **AUTH-6** An administrator can issue a **recovery link** (single use, 24 hours) to someone who lost all
  their devices. The server's command line can do the same for the administrator.
  **Never quietly** (v0.6.9): while a link is unused, the person sees it on their own devices (who made it,
  until when) and can cancel it. Once used, each of their OTHER ways in (another passkey, password + code)
  asks once "Was that you?"; "No" removes the passkey the link added and signs it out. The passkey made by
  the link cannot answer for the others. Recent security activity names the administrator who made it.
  Limit, said plainly: whoever runs the server can always get in by other means; this makes it visible.
- **AUTH-7** Nobody can lock themselves out by accident: you can't remove your last passkey without
  password + authenticator, nor turn off the authenticator without a passkey.
- **AUTH-8** Email is a contact and username only. It is never used to sign in or to recover an account.
- **AUTH-9** People can see their signed-in devices and sign out one or all of them, and see their own
  recent security activity.
- **AUTH-10 Lockout warnings.** The Lists page warns, in plain words, when someone:
  - can sign in on only **one device** (one passkey and no authenticator). "Two ways in" is enough,
    whatever they are;
  - uses an authenticator app but has **fewer than 3 recovery codes**;
  - is the **only active administrator**.

  Each warning's button goes straight to the card that fixes it. **Later** hides it on that device for
  14 days; it returns until fixed.

## 4. Administration (ADM)

- **ADM-1** Administrators invite people, optionally as administrators or with permission to invite others.
- **ADM-2** A member may be allowed to invite (off by default). They have a small cap on open invitations
  and can never invite an administrator. Every account records who invited it.
- **ADM-3** Admin tools start **locked** in every session and need the admin's own passkey or authenticator
  code to unlock (15 minutes idle, 1 hour at most). A stolen session therefore carries no admin power.
- **ADM-4** Administrators can disable/enable accounts, grant/remove admin and invite rights, and issue
  recovery links. Disabling someone signs them out everywhere and cancels their open invitations.
- **ADM-5** Admins never see or touch content (P-4). See SHR-9 for what happens to a disabled owner's lists.
- **ADM-6** An admin-only **About** card shows the running version, database schema, PHP and MySQL versions.
  Version numbers never appear on public pages.
- **ADM-7** (v0.6.7) Everyone signed in has **About RookeryList** at the bottom of Settings: what it promises
  (nothing leaves the server), "Questions? Ask the person who invited you.", the RookeryList version (signed
  in only, never server details), **Update ready** + Reload when the server has a newer release than the open
  page, the free-software credits, and **📖 How to use RookeryList**: docs/USER_GUIDE.md shown in the app
  (shipped in the release, readable offline). Parts between `<!-- admins only -->` markers are sent to
  administrators only. Only the Markdown the guide uses is understood, and it is shown as text, never HTML.

## 5. Lists and items (LST)

- **LST-1** A person can have up to 200 lists, each with up to 5,000 items. Lists can be dragged into any
  order on the Lists page; the order is per person.
- **LST-2** An item has a title, notes, due date, ⭐ important, up to 4 photos and up to 100 **steps**.
- **LST-3** Checking an item off moves it to a collapsible **Completed** section; it is kept, not deleted.
  Completing an item completes its steps; ticking the last step completes the item.
- **LST-4 No duplicates per list.** Adding a title already on the list (ignoring case and accents) moves the
  existing item to the top instead of creating a second one:
  - if it was **completed**, it comes back as a new round: due date and ⭐ are cleared (notes and photos
    stay), and the person who re-added it becomes "added by";
  - if it is still **open**, the original "added by" is kept and the person is told it was already there.
- **LST-5 Same item, several stores.** Adding a title that is already open on another of your shopping lists
  puts the *same* item on this list too (a linked item): checking it off anywhere checks it off everywhere.
  It can be split into separate copies.
- **LST-6** Sorting per list and per person: newest first (default), my own order (drag), A to Z, due
  date, important first.
- **LST-7** **🐧 Everything** shows every open item from your shopping lists that have "Show in Everything"
  on (per person; staples and hidden lists never).
- **LST-8** Copying an item to another list makes an independent copy with its steps. Moving takes it off
  this list and puts it on the other. See SHR-6 for shared lists.
- **LST-9** Ticking something off may *offer* (never force) to tick off same-named items elsewhere.

## 6. Staples lists (STP)

- **STP-1** A 📌 Staples list holds things bought again and again. Staples are never checked off.
- **STP-2** **Add to…** puts a staple on a shopping list: nothing changes if it's already open there; it comes
  back if it was completed there; it is linked if it's already waiting on another shopping list;
  otherwise it is copied with notes, steps and photos. The last list used is remembered.
- **STP-3** Items that came from a staple show a 📌 marker on the shopping list (people had been misusing ⭐
  for this), and the staple shows which lists it is currently on.

## 7. Trash and cleanup (TRS)

- **TRS-1** Removed items, cleared completed items and deleted lists go to a **trash**, restorable for
  **7 days** (with Undo right after), then permanently deleted by housekeeping.
- **TRS-2** Only the owner can empty a list's trash early.
- **TRS-3** "Clear completed" on demand, and an optional per-list automatic clean-up of old completed
  items (off by default; 7, 30, 90 or 365 days).

## 8. Sharing (SHR)

- **SHR-1 Inviting.** Only the **owner** invites, with a single-use link or QR code valid for 7 days, one
  link per person. The person must already have an account and be signed in. Up to 50 people per list.
  Members who want someone added are told to ask the owner. ("Let members invite" was considered and
  rejected: P-3.)
- **SHR-2 What everyone on a list can do:** add, edit, check off and remove items, add steps and photos.
- **SHR-3 What only the owner can do:** rename or delete the list, change its type, auto-clean-up or privacy,
  clear completed items, empty the trash, invite and remove people, and give the list away.
- **SHR-4 Per-person settings:** sort order, position on the Lists page, "Show in Everything" and hidden
  are each person's own.
- **SHR-5** Members can **hide** a shared list or **leave** it. The owner can't leave their own shared
  list: they give it to someone or delete it, so a list is never ownerless.
- **SHR-6 Copy, not move.** On someone else's shared list a member may **copy** items but not **move** them
  off it, because moving has no trash or undo. The owner can move. *(Known trade-off: the maintainer
  usually moves items between shared lists; revisit if this gets in the way.)*
- **SHR-7 Giving a list away.** The owner can make any member the owner. Deleting a shared list offers
  "Give it to … instead" or "Delete for everyone".
- **SHR-8 Who did it.** Shared lists quietly show "added by" and "✓ name". Members see display names only,
  never email addresses.
- **SHR-8a Everyone who asked.** If others add an item that is already open, they are remembered too:
  "added by Ana + Ben" ("you" for yourself; "Ana + Ben + 2 more" past three). It answers "who do I ask why
  it's on the list", not "buy two". Per list (a linked item can have different askers at each store); 📌 staple
  ＋ and offline adds count; merging similar items keeps everyone; cleared on check-off (a later re-add starts
  fresh). Nobody can take their name off (no need yet). Never in exports.
- **SHR-8b Your choice.** Settings → Appearance → "Show who added items on shared lists" (on by default, all
  your devices) hides every "added by" on your own screens only. "Removed by" in the trash and whose list it
  is ("Costco · Ben's") stay.
- **SHR-9 Succession.** When an owner's account is disabled, each **shared** list passes to its
  longest-standing active member (with a notice and an audit entry). Lists never shared stay with the
  disabled account.
- **SHR-10 Notices.** Short messages tell people when someone joins, leaves, removes them, hands them a list,
  or moves items into their list.
- **SHR-11 Near-live updates.** Open lists and the Lists page check about every 15 seconds (and when the app
  is reopened) and reload only what changed. No long-lived connections (P-6).
- **SHR-12 Privacy between lists.** A linked item never reveals the names of lists the viewer is not on.
- **SHR-13 Same-name lists.** When a shared list has the same name as one of yours, it shows as
  "Costco · Ben's" everywhere. When joining while you own an **unshared, non-private** list with the same
  name and type, the join screen says plainly whose list it is and offers:
  - **Join and move my items in**: your items become part of the owner's list (they stay there if you
    leave), duplicates are combined (MRG-3), and your empty list goes to your trash; or
  - **Join and keep both**.

  Join and move happen together or not at all. There is no "undo merge".
- **SHR-14** Someone who joins by mistake (a forwarded link) is handled with the existing tools: the owner
  sees the "joined" notice and removes them under 👥. The removed person is told politely.

## 9. Private lists (PRV)

- **PRV-1** The owner can mark a list **🔒 Private** (for gifts, medical…). A private list can't be shared,
  its existing unused invite links stop working, and it is never offered for merging away.
- **PRV-2** Only an unshared list can be made private. To share it later, the owner turns Private off first.

## 10. Merging lists (MRG)

- **MRG-1** Options → **Merge into another list…** moves everything from this list into the chosen one, then
  puts the empty list in the trash. It can't be undone.
- **MRG-2** The list merged **away** must be yours, **unshared** and **not private** (it would otherwise take
  items away from other people, or expose private items). The list **kept** can be any other list of the
  same type that you are on: yours, a private one, or a shared one (then the same ownership warning as
  SHR-13 is shown and its owner gets a notice). Staples and shopping lists don't mix; change the type first.
- **MRG-3 Combining duplicates** (same rule as the To Do importer): items match by title ignoring case and
  accents; the kept item is open if either copy was open (taking that copy's due date and ⭐), notes are
  joined, missing steps and photos move over within the limits, and "added by" and dates are kept.

## 10a. Similar items (SIM)

- **SIM-1 Suggestions only, when asked.** Options → **Find similar items** lists look-alike items on **one**
  list (open and completed; not the trash). No banners or badges; nothing ever merges by itself. Online only.
- **SIM-2 What counts** (after ignoring case, accents, punctuation and spaces): the same name (ticked),
  English plurals (Kibble / Kibbles, Berry / Berries; ticked), one word misspelled by a letter or two or two
  letters swapped, for words of 5+ letters (a "maybe", unticked: Butter / Batter are different things), one
  name inside the other as whole words (a "maybe", unticked; a short name inside more than 4 others, like
  "Milk", is too general and not suggested). Different numbers never match (Size 4 / Size 5).
- **SIM-3 Groups.** Look-alikes are shown as a group; you tick which belong together and pick the name to keep.
  The default is from the surest matches, then an open item, then the most recently used.
- **SIM-4 Merging** uses the combine rule (MRG-3): open if any copy is open, notes, steps and photos
  together, ⭐ and due date from the open copy, latest completion kept. The others go to this list's trash
  (7 days, restorable). A copy that is also on another list keeps its steps and photos there (steps are
  copied, photos stay). 📌 copies on shopping lists follow the kept staple. Anyone on the list can merge
  (they can already edit and remove items).
- **SIM-5 "Not the same"** (unticked when merging, or "These are all different") is remembered per list by
  the two titles, for everyone on the list; renaming an item can bring the pair back. **Marked as
  different** lists the pairs with **Undo**. Matching runs in PHP, not SQL (MySQL has no useful similarity
  function), so it behaves the same on any database.
- **SIM-6 "Looks like …" when adding** a brand-new item that is a sure match or a typo of one already on the
  list (not "one name inside another": Oat milk next to Milk is normal; not pairs marked different): **Use
  Kibble** (the new one to the trash, Kibble to the top, reopened if completed) or **Keep both** (= marked
  different). Ignoring it changes nothing. **Offline adds never ask (deliberate, 2026-11-27):** cleanup is
  Options → Find similar items.

## 11. Search (SRC)

- **SRC-1** One search over every list you're on (shared and hidden too), including completed items, never
  trash or other people's lists.
- **SRC-2** It searches titles, notes and steps, ignoring case and accents; every word must match somewhere.
- **SRC-3** Results are grouped by list with matches highlighted. Back from an item returns to the results.
- **SRC-4** Search words are never written to the web server's access logs.

## 12. Photos (PHO)

- **PHO-1** Up to 4 photos per item. Photos are shrunk on the phone and stripped of location and other
  metadata, again verified and cleaned on the server.
- **PHO-2** Photos are stored outside the website folder under random names and shown only to people on a
  list that holds the item. They follow their item into the trash and are deleted with it.

## 12a. Offline (OFF)

- **OFF-1 Automatic.** There is no offline mode to switch on and nothing to sync before leaving: while online,
  the app keeps a copy of every list you're on and refreshes it every minute while it is open (only lists
  that changed are downloaded again).
- **OFF-2** With no connection, or the host down, the app and your lists still open from that copy.
- **OFF-2a Instant online too.** Online, the lists overview, a list and Everything also draw from that copy at
  once, then update from the server if anything changed. A change you just made is never undone on screen by an
  older answer. The item edit screen loads from the server (a redraw must never wipe what you're typing).
- **OFF-3 Obvious, not distracting.** A slim amber bar says "📴 Offline" and when the copy was last updated
  (or how many changes are waiting); "✓ Back online" or "All caught up ✓" shows briefly when the connection
  returns.
- **OFF-6** Admin tools and Settings are online only: nothing about other people (or account security) is
  stored on the phone, and admin unlock must be checked by the server.
- **OFF-4** Signing out, or a different account signing in on the device, wipes the copy (private lists
  included). If the session simply ended, changes still waiting are kept (the saved lists are not) and sent
  after the same person signs in again.
- **OFF-5** Offline you can add items, check off (items and steps), star, and edit title, notes and due date.
  Changes wait in an outbox on the device, show ⏳, and are sent in order when back. While anything is
  waiting, new changes join the queue too, so a newer change never overtakes an older one. Sending twice is
  harmless (adding is add-or-bump; check-offs and edits are absolute values). Not offline: creating lists,
  photos ("Photos need a connection"), steps, removing, moving, sharing, merging, account changes; an item
  added offline gets those once it has been sent. Conflicts: the last change wins per field, and a check-off
  wins over an edit (edits never touch completion). Anything that can't be applied is listed in the bar,
  never a silent failure; server errors are retried up to three times. Signing out with changes still waiting
  warns that they **will be lost** ("Stay signed in" is the big button); offline, signing out isn't possible.

## 12b. Import (IMP)

- **IMP-1 Files only (P-8).** Import reads a file the person chose, in their browser; RookeryList never signs
  in to or contacts another service. The screen says so.
- **IMP-2 Preview first.** Per list: "N tasks → M items (K still to do)"; tick which lists; target is a new
  list or one of your own lists (default: your list with the same name, exact name first). Nothing is
  written until you confirm. Lists that are mostly repeating reminders, and Outlook's flagged-emails list,
  start unticked (a deliberate choice). Adding to a list that auto-deletes completed items warns how many
  imported completed items would go to its trash.
- **IMP-3 One item per title per list** (MRG-3 rule): open if any copy is open (its due date and ⭐), else
  completed at the latest completion; notes and steps combined, exact repeats dropped. The server applies the
  rule again on every batch, so batches, re-imports and existing lists never create duplicates.
- **IMP-4** Only into your own lists. Batches of up to 500 items; rate-limited; audited.
- **IMP-5 Readers:** RookeryList's own download (JSON, or a full-backup .zip including photos; a 📌 staples list
  comes back as a NEW staples list, unticked when you already have a staples list of that name; a list someone
  else owns starts unticked and becomes your own copy; auto-delete is not carried over); CSV (ours, classic
  Outlook's tasks export, any sheet with a Title/Subject column; day/month order of ambiguous dates from the
  browser's settings); the export.json from `tools/ms-todo-export.php`; Microsoft's official export once it
  exists; To Do photo attachments when someone needs them.
- **IMP-6 Photos from a backup** go onto the item they belonged to, one at a time; a photo the item already
  has (byte for byte) is skipped, so re-importing doubles nothing. Own allowance (2,000/hour).
- **IMP-7 No Markdown import (decided 2026-11-26).** Markdown is written for people; reading it back means
  guessing (e.g. a title that contains " · due …"), which could bring in wrong data. Not faster than typing.

## 12c. Export (EXP)

- **EXP-1 Yours to keep.** Settings → Download your lists: every list you're on (all ticked, untick any), with
  completed items. Built in the browser from the data the app already loads; no export endpoint.
- **EXP-2 Formats.** JSON (complete; IMP-5 reads it back), Markdown, CSV (UTF-8 with BOM, cells starting with
  = + - @ prefixed with ' so spreadsheets never run them), or a full-backup .zip with all three, one Markdown
  file per list (`lists/`, safe file names) and photos. In the .zip, rookerylist.md stays complete and starts
  with links to the per-list files; the CSV's Photos column names the photo files (elsewhere: a count). Markdown: open items, then a Completed section per list;
  task-list syntax (`- [ ]`); escapes only what would change the look (paired `*` `_` `` ` ``, `[..]`, `<tags`).
- **EXP-3 Names (decided 2026-11-26).** No person's name in any export, except whose list it is for lists
  shared with you. No added-by / completed-by.
- **EXP-4** A full backup brings photos back too (IMP-6).
- **EXP-5 Send, don't store (decided 2026-11-26).** A backup in a mailbox you control comes from the phone's
  share sheet: Send… hands the file to the person's own mail or messages app and THEY press Send (JSON and Markdown
  always go as .txt, CSV as .csv, never a .zip: Chrome on Android claims it can share .json, then refuses). Per list, "Send this list" shares
  what's still to do as plain text (copied where there is no share sheet). Rejected: IMAP (needs a stored
  mailbox password, against P-8) and server-sent email. No automatic backups and no backup reminders (no
  nagging): the button is there when wanted. A separate auto-backup app was considered and **dropped**: it would
  need a long-lived key, which is a password by another name; passkeys can't be used by a background app.

## 12d. Appearance (APP)

- **APP-1 Theme.** Light, dark, or match the device; saved on each device.
- **APP-2 Your own top bar (v0.6.11).** Settings → Appearance: a top bar color (8 colors, navy is the original)
  and a name shown in small letters under "RookeryList" (up to 30 characters; empty = just RookeryList). Per
  person, all their devices, nobody else sees it; the phone's status bar takes the same color. Meant for
  people who use more than one RookeryList. The name under the home-screen icon is left to the phone (rename
  it in the launcher, or type it in Safari's Add to Home Screen): the phone reads it before anyone signs in.
  Every color keeps white text at least 6.5:1.
- **APP-3 Settings is a short menu (v0.6.12).** One screen: **You & appearance**, **Sign-in & security**, **Invite
  someone** (only if allowed), **Your lists in a file**, **About & help**, each with a one-line summary (a ● when
  something needs a look, the same warning the Lists page shows), and **Sign out**. Sign-in & security starts with
  "Ways to sign in": one line each for passkeys, authenticator app, password and recovery codes, each opening its
  own page. Links to a card (`#/settings/passkeys`, `/recovery`, `/about`…) still open the right page.
- **APP-4 Share to RookeryList (v0.6.13, Android).** RookeryList appears in the phone's share sheet. Shared words are
  the item title (a page title, else the text), the link goes in notes; no editing on that screen. The list last shared
  to (per device) is on top and already chosen; hidden lists are left out. Adding is the normal add (an item already on
  the list comes back to the top; offline it waits in the outbox), then the list opens. No files of any kind. iPhone:
  deliberately nothing extra; if Apple adds share targets for home-screen apps it simply starts working, and until
  then iPhone users lose nothing (they add items in the app as today).

## 13. Security and privacy (SEC)

- **SEC-1** Strict browser security: no inline scripts, no data injected as HTML, same-origin requests
  only, and every change checked against a per-session token.
- **SEC-2** Anything an attacker could hammer is rate-limited.
- **SEC-3** Security-relevant actions are recorded in an audit log.
- **SEC-4** Secrets at rest are encrypted or hashed (sessions, invite and share links, recovery codes,
  authenticator secrets).
- **SEC-5** The repository holds no host names, paths, credentials or personal data. Every commit is scanned
  for secrets first.

## 14. Operations (OPS)

- **OPS-1 Hosting.** PHP 8.4 and MySQL 8.4 on shared hosting; the app code and data live outside the website
  folder. The web database user can't change the schema; migrations use a separate user.
- **OPS-2 Deploys.** Pushing a version tag runs the checks, deploys and then **verifies** that the new version
  is live; anything else fails the job, and a failure emails the maintainer.
- **OPS-3 Database changes** are append-only and must keep working with the previous release.
- **OPS-4 Backups.** A nightly, verified database dump (7 kept), copied off the host to the NAS. A restore
  test is repeated periodically with real data.
- **OPS-5 Quiet unless broken.** Scheduled jobs (backup, cleanup) write their own logs, print nothing on
  success, and email only on failure.

- **OPS-6 Installable by others (v0.6.0).** Audience: one "family tech helper" with a hosting control panel
  installs it; everyone else only opens invite links. Every tag publishes `rookerylist-vX.Y.Z.zip` (libraries
  included) and its `.sha256`. `php bin/rookery setup` asks plain questions, checks PHP/extensions and the
  database (MySQL 8.0+ or MariaDB 11.4.5+; anything older refused with a plain message), writes the settings (mode 600), sets up the
  database, copies the public files into a fixed website folder when needed (one-line stub; refuses if the
  app sits inside the website folder), and prints the first admin link and nightly jobs. `upgrade` backs up
  first. `backup` is pure PHP (consistent snapshot, hex values, restore-tested), 7 kept. A root `.htaccess`
  refuses everything if the app folder is ever web-reachable (public/ re-allows itself). No web installer, and
  hosts without a terminal are not supported (decided 2026-11-27).

## 15. Not now, but planned

(The final logo shipped in v0.5.5: see docs/art/README.md. The deployment package shipped in v0.6.0: see OPS-6.)

**Decided against (2026-11-26):** sounds and vibration. Android gives web apps no way to see the ringer
switch (sounds play at media volume), so they could break someone's quiet; the reward isn't worth it.

**On hold, nice to have (decided 2026-11-27):** reminders and notifications together. Not planned: they bring
the complexity RookeryList avoids, above all relying on other services (even self-hosted ones). If ever revisited: (due-date alerts, a daily recurring reminder list, app-icon unread
count, shared-list highlights). Push while the app is closed must be weighed against P-8: browser push goes
through the browser makers' push servers; ntfy is the self-hosted alternative.

**When needed:** more import readers (IMP-5: Microsoft's official export once published, To Do photo
attachments).

**Separate project, later:** a simple cross-platform, download-only To Do export app (e.g. .NET) for
non-technical people, with its own neutral name (never "RookeryList" in anyone's Microsoft account).


**Considered and set aside:** storing lists in a mailbox as the main storage (sharing would need stored
mailbox passwords, and edits would be unreliable); members inviting people (P-3); a read-only member role
(no need yet); a "Remove them" button on the joined notice (👥 already covers it).
Sharing a list between two RookeryList servers (2026-11-30: a connection between servers, against P-8; get
an account on the other family's server instead). A top bar name and color set per server, recolored icons.

**Wait until someone asks (2026-11-29):** scanning a share QR code inside the app (the phone's camera already
opens the link; it matters mainly on iPhone, where a home-screen app doesn't share Safari's sign-in).

**Last of all: go public** (decided 2026-11-27: after every other task, including new ones found later).
Before it: USPTO search done 2026-12-27 by the maintainer: no "RookeryList" or "Rookery List"; the one "Rookery" mark in class 42 is for artwork and art-collection inventory (different goods), so nothing relevant (a reasonable check, not legal advice).
Reverse image search of the logo: done 2026-11-26, no conflict found. MariaDB support: done (v1.1.0, MariaDB 11.4.5+,
no shim needed, CI on MySQL 8.4 and MariaDB 11.4, same-title parity tests). The history: replaced by a fresh start (v1.0.1).

---

## How this document is used

- It records **what** RookeryList does and **why**. How it is built lives in the code, docs/ARCHITECTURE.md and
  CLAUDE.md.
- New ideas don't need to fit it first. We discuss them, build them, and then update the requirement here
  in the same commit as the code, so this file always matches the running app.
- If the app and this document disagree, that's a bug in one of them: decide which, and fix it.
