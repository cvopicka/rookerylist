# RookeryList User Guide 🐧

Welcome to the colony! RookeryList is a private place for your to-do lists.
Only people who are invited can get in.

> **What's in it:** lists with items, steps, notes, photos and due dates, 📌 Staples lists, sharing lists
> with each other, and it keeps working with no signal. This guide is also in the app:
> **Settings → About & help → 📖 How to use RookeryList**.

---

## 1. Joining for the first time

You will get a **link** from the person who runs RookeryList (by text message or email).

1. Open the link on your **phone** (Chrome on Android works best).
2. Type your **name** and **email**. (If the invitation was made for a specific email, it's already
   filled in. You can change it later in **Settings**.)
3. Tap **Create my account**.
4. Your phone asks you to confirm with your **fingerprint, face, or screen lock**. Do it.
5. That's it, you're in!

What just happened: your phone made a **passkey**. It's like a key that lives safely
on your phone. There's **no password to remember** and nobody can trick you into
giving it away.

> The link works **only once** and expires after a few days. If it doesn't work, ask for a new one.

## 2. Put RookeryList on your home screen

So it opens like a normal app:

- **Android (Chrome):** open RookeryList, tap the **⋮ menu**, then **Add to Home screen** (or **Install app**).
- **Computer (Chrome or Edge):** look for the small **install icon** at the right end of the address bar.

## 3. Signing in

1. Open RookeryList.
2. Tap **Sign in with passkey**.
3. Use your fingerprint, face, or screen lock.

You normally stay signed in for about a month on each device.

### Signing in on your phone (after joining on a computer)

On the computer, go to **Settings → Sign-in & security → Passkeys → 📱 Add a phone or computer**. A QR code appears.
Point your phone's camera at it, open the link, and tap **Add this device**. Your phone makes its own
passkey and you're signed in. The code works once and only for 10 minutes. Only scan it with **your own**
phone.

### Signing in on a computer

- **Easiest:** sign in once on the computer using your phone. When the computer shows a
  **QR code**, scan it with your phone's camera and confirm on the phone.
- Then go to **Settings → Sign-in & security → Passkeys → Add a passkey** on that computer, so next time it works on its own.

## 4. Using your lists

**Make a list:** on the **Lists** page, type a name (like *Costco*) under **New list** and tap **Create**.

**Put your lists in order:** on the Lists page, drag a list by its **⠿** handle.

**📴 No signal?** RookeryList keeps a copy of your lists on your phone while you're online, so they still
open in a store with no signal. You don't have to do anything before you go. A yellow **📴 Offline** bar
tells you you're looking at the saved copy and when it was last updated.

You can still **add items, check things off, star them and change names, notes and due dates**. Those
changes are kept on your phone (the bar counts them, and changed items show ⏳) and sent by themselves as
soon as you have a connection again: the bar says **Back online · catching up…**, then **All caught up ✓**.
If one can't be saved (say someone removed that item while you were offline), the bar tells you which.
New lists, photos, steps, sharing and Settings need a connection.

Signing out removes the copy from that phone. If changes are still waiting to be sent, you're warned first,
because signing out then would lose them.

**💾 Download your lists:** in **Settings → Your lists in a file**, tap **Download your lists**. Untick any
list you don't want, choose the kind of file and tap **Download**:
- **JSON**: everything, and RookeryList can bring it back in later (keep it as your own backup).
- **Markdown**: easy to read or print. Each list shows what's still to do, then a *Completed* section.
- **CSV**: opens in a spreadsheet.
- **Full backup (.zip)**: all three, plus every photo, plus a `lists` folder with one Markdown file per list
  (handy for notes apps like Obsidian or Joplin). Its Markdown file starts with links to those, and its CSV
  names each item's photo files. Needs a connection and can be large.

Completed items are included. Lists shared with you are marked with whose they are; nobody else's name is in
the file. To bring a download back in, use **Bring in lists from a file** below and choose the .zip (lists
and photos), the .json or the .csv. The Markdown file can't be brought back in: it's made for reading.

**📊 From a spreadsheet:** save it as CSV with a **Title** column (one row per thing). It can also have
**List**, **Done**, **Completed**, **Due**, **Important** and **Notes** columns. Without a List column, the
file name becomes the list name. Classic Outlook's tasks export (CSV) works too.

**📤 Sending a list or a backup:** in a list's **Options**, tap **📤 Send this list** to send what's still to
do as plain text through your phone's Share (Messages, email…). You choose who gets it and press Send
yourself. On a computer it is copied, ready to paste. To send yourself a backup from your phone, open
**Download your lists**, choose JSON and tap **Send…**. If you have a lot of lists, it gets the file ready first
and shows **📤 Send it now**: tap that (phones only open Share straight after a tap). It arrives as a plain text file
(`rookerylist-<date>-backup.txt`, because phones won't send .json files); RookeryList brings that back in. RookeryList never sends email on its own and never reminds you: back up whenever you
like.

**📥 Moving from Microsoft To Do:** in **Settings → Your lists in a file**, tap **Bring in lists from a file** and
choose your To Do export file (easiest on a computer). RookeryList never connects to your Microsoft account:
it only reads that file, and can't change or delete anything at Microsoft. You see each list first, with how
many tasks become how many items (To Do kept every repeat; RookeryList keeps one *Carrots* with its history).
Tick the lists you want and choose **New list** or **Add to my** existing one, then **Bring in the ticked
lists**. Things you'd checked off come in as completed, so search still knows when you last bought them.
Lists that are mostly repeating reminders start unticked, because RookeryList has no reminders yet. If a list
you add to deletes completed items after a while, you're warned first. Bringing the same file in twice is
safe: nothing is doubled.

**🔍 Search:** type in **Search all lists** on the Lists page and tap 🔍. It looks through every list
you're on (shared and hidden ones too), including things you've already checked off, so *"when did I last
buy carrots?"* works. It finds words in names, notes and steps, and doesn't care about capitals or accents
(*jalapeno* finds *Jalapeño*). Results update as you type. Tap one to open it; **Back** brings you to
your results again. Add more words to narrow it down: every word has to be there somewhere.

**🐧 Everything:** the button at the top of the Lists page shows everything still to get from **all** your
lists in one place (each item says which list it's on). Handy when you're out and just want to see it all.
Don't want a list in there (say, a work list)? Open it, tap **Options**, and untick **Show in Everything**.

**Add things:** type in the **Add an item** box and tap **Add** (or Enter). The box stays ready,
so you can add a whole shopping list quickly. New items go on top.

**Check things off:** tap the **circle**. The item moves down into **Completed**.
Tap **Completed** to see those items. Need it again? Tap its circle to **bring it back**.

**Important:** tap the **☆ star** to mark something important.

**Steps show right in the list.** If an item has steps (like *Pot roast* → carrots, onions), they appear
underneath it and you can tick them off right there. Tap **▾** to fold them away, **▸** to show them again.
When you drag an item in "my order" mode, its steps move with it.

**More detail:** tap an item's name to open it. There you can:
- add **steps** (for *Pot roast*: carrots, onions…). Checking off the main item checks off its steps too,
  and bringing it back un-checks them, ready for next time
- set a **due date** and write **notes** (brand, size, price, aisle…)
- **move** or **copy** it to another list
- **delete** it

**Oops, deleted something?** Nothing is deleted right away. Right after you remove an item (or a list),
tap **Undo**. Later, open the list and tap **🗑 Trash** at the bottom to **Restore** it. Deleted lists
appear under **Recently deleted lists** on the Lists page. The trash empties itself after **7 days**.

**No duplicates:** if you add something that's already on the list (like *Carrots*), you won't get a
second one. The existing one jumps to the top, and if it was in **Completed** it comes back
(its old due date and ⭐ are cleared, its notes are kept).

**Same thing at several stores:** if you add *Chocolate* to Cash and Carry while it's already waiting on
Costco, it becomes **one item on both lists** (it shows "also on Costco"). Buy it at either store, check it
off, and it's done on both. If you really want two separate ones, tap **Keep separate** in the message.
On the item's page you can **Remove from this list** or **Remove from all lists**.

**Same thing in several recipes:** when you tick off *Carrots* and other recipes on the list also need
carrots, a message asks **"Also check off Carrots in Soup?"** Tap **Yes** if what you bought covers
them, or ignore it if it doesn't.

**Recipes:** when you tick off the last step (the last ingredient), the item ticks itself off too.
The number next to each list counts the things still to get, including steps.

**Photos:** open an item and tap **📷 Take photo** (opens the camera) or **🖼 Choose from gallery** (a product, a price tag,
the right brand…). Up to 4 per item. Tap a photo to see it big, **✕** to delete it. Items with photos
show a 📷 on the list. Photos are made smaller before upload, and the phone's location info is
removed, so nobody can tell where a photo was taken.

**📌 Staples lists:** for things you buy again and again (coffee syrups, pantry basics…). When you create a
list, tick **Staples list** (or change it later under **Options → Type of list**). Staples don't get checked
off. Instead, tap **＋** next to one to put it on a shopping list: the first time you pick the list, after
that the button remembers it (**＋ Cash and Carry**), and **▾** lets you pick another. Notes, steps and
photos come along. On the shopping list it shows **📌 Coffee** so you know it's a staple, and on the
staples list it shows **on Cash and Carry** until you've bought it. If it's already on that list, nothing is
added twice. Put it on **two stores** and it's the same item on both: buy it at either one, check it off,
and it's done on both. Staples lists have their own **📌 Staples** section at the bottom of the Lists page.

**List options:** on a list, tap **Options** to rename it, change how it's sorted (newest, A to Z, due date,
important first, or your own order where you drag the **⠿** handle), choose whether old completed items
are deleted automatically (off unless you turn it on), clear completed items now, or delete the list.

**🔒 Private lists:** for lists you never want to share by accident (gifts, medical…), tick **🔒 Private** in
**Options**. A private list can't be shared, and any invite links you made for it stop working. To share it
later, untick Private first. A list that is already shared can't be made private.

**Merging two lists:** have *Cash and Carry* and *Cash & Carry*? Open the one you want to get rid of, tap
**Options → Merge into another list…**, and pick the list to keep. Everything moves over, things on both
are combined into one, and the emptied list goes to your recently deleted lists. You can merge your own
lists that aren't shared. A shared list or a 🔒 private list can't be merged away, but you *can* merge into
them (into a shared list, your items become part of that list). A 📌 staples list and a shopping list
can't be merged; change the type in Options first.

**🔍 Similar items:** have *Kibble*, *Kibbles* and *Puppy Kibble* on one list? In the list's **Options**, tap
**🔍 Find similar items**. It shows look-alikes in groups: plurals and the same name written differently come
ticked; possible typos and "one name inside another" are only suggestions, so they start unticked. Tick the
ones that are the same, choose **Keep this name**, and tap **Merge**. The merged item is open if any of them
was, with all the notes, steps and photos together; the others go to the list's 🗑 Trash for 7 days, in case.
Anything you leave unticked (or **These are all different**) won't be suggested again for this list, for
anyone on it. Changed your mind? Open **Marked as different** at the bottom and tap **Undo**. Nothing ever
merges by itself. It needs a connection.

**"Looks like Kibble"**: when you add something that looks like an item already on the list (*Kibbles* when
*Kibble* is there, or a typo), a message offers **Use Kibble** (what you typed goes to the trash and Kibble
comes to the top, back from Completed if needed) or **Keep both** (it won't ask about those two again). Or just
ignore it: nothing changes. Things added while offline don't ask; tidy up later with **Find similar items**.

**Add from another app (Android)**: in Chrome, Messages or any app, tap **Share** and pick **RookeryList**. What you
shared becomes the item, and a link goes in its notes. Pick the list (the one you used last is already chosen) and
tap **Add**. To change the wording, open the item afterward. Pictures and files can't be shared in: open the app and
add a photo to the item you want. On iPhone, RookeryList doesn't show up in the share sheet; add items in the app.
If RookeryList isn't in your share sheet yet, give the phone a day to notice the update, or remove the app from
your home screen and add it again.

### Sharing a list 👥

**Share a list:** open it and tap **👥 Share**, then **＋ Invite someone with a link**. The other person
scans the QR code with their phone, or you send them the link (text, email…). They need their own
RookeryList account first (see "Inviting someone" below), and they must be signed in when they open it.
Each link works **once** and only for **7 days**, so make one link per person.

**Already have a list with that name?** Say Ben shares his *Costco* and you have your own *Costco*. When you
join, you choose:
- **Join and move my items in:** your items become part of **Ben's** list (he stays the owner, so only he can
  rename or delete it). Things on both lists are combined into one. If you leave later, your items stay
  on Ben's list. Your own, now empty *Costco* goes to your recently deleted lists.
- **Join and keep both:** nothing moves. Ben's list shows as **Costco · Ben's** next to your own *Costco*,
  everywhere (Lists page, search, 🐧 Everything, "Add to…").

Moving is only offered when your own list isn't shared with anyone else.

**What everyone on a shared list can do:** add, change, check off and remove items, add steps and photos.
On a shared list you'll see small gray notes like *added by Ben* and *✓ Ana* (who checked it off).
If more than one person adds the same thing while it's waiting, you'll see them all: *added by Ben + you*.
That's who to ask why it's on the list. The names clear when it's checked off. Don't want to see who added
what? Turn off **Settings → You & appearance → Show who added items on shared lists** (only changes what *you* see).
Changes made by others show up on your screen by themselves within about 15 seconds.

**Copy, not move:** on someone else's shared list you can **copy** an item to one of your lists, but only the
owner can **move** things off it (moving takes it off the list for everyone).

**What only the owner can do:** rename or delete the list, change its type or auto-delete setting, clear
completed items, empty the trash, and invite or remove people. The owner can invite as many people as they like:
one link per person. Want someone else on a list you don't own? Ask its owner to invite them.

**Your own settings:** how the list is sorted, where it sits on your Lists page, and whether it appears in
your 🐧 Everything are yours alone. Changing them doesn't change anything for the others.

**Hide or leave:** don't need a shared list on your screen right now? **Options → Hide from my lists.** It moves to
**Hidden lists** at the bottom of the Lists page (tap **Show again** there). To stop using it altogether, tap
**👥**, then **Leave this list**. The owner can invite you again later.

**Giving a list away:** the owner can tap **👥** and **Make owner** next to someone. When the owner deletes a
shared list, RookeryList asks whether to **Give it to …** someone else instead (you leave, they keep it)
or **Delete for everyone**. The owner can't simply leave their own list, so a list never ends up without
an owner.

**Messages:** a short note appears at the top of the Lists page when someone joins your list, leaves it,
takes you off a list, or gives you a list. Tap **OK** to clear it.

## 5. Settings (keeping your account safe)

**Yellow ⚠️ messages on the Lists page** warn you about things that could lock you out: signing in on only
one device, having no (or few) recovery codes for your authenticator app, or being the only administrator.
The button on the message takes you straight to the right place to fix it, or tap **Later** to hide the
message on this device for two weeks. It comes back until it's fixed.


Tap **Settings** at the top. It opens a short menu; tap a row to open it, and **‹ Settings** (or your
phone's back button) to come back. Under each row is a one-line summary, and a ● means something needs a look.

| Row | What's inside |
|---|---|
| **👤 You & appearance** | Your name and email. Light, dark, or match your phone/computer (saved on each device). Whether to show who added items on shared lists. Your own top bar color, and a name shown under RookeryList, for example "Smith family": handy if you use more than one RookeryList (all your devices, only you see them). |
| **🔐 Sign-in & security** | **Ways to sign in**, one line each (tap one to open it): **Passkeys** (the devices that can sign you in; add one for each phone or computer you use), **Authenticator app** (*optional*, a backup way to sign in with an app like Google Authenticator), **Password** (*optional*, only after the authenticator app; you'll always need a code from the app too) and **Recovery codes** (10 one-time codes for emergencies: **write them down or save them somewhere safe**). Below that: **Signed-in devices** (sign out a lost phone from here) and **Recent security activity** (if something looks wrong, tell your administrator). |
| **✉️ Invite someone** | Only if an administrator allowed you to invite (see section 6). |
| **📁 Your lists in a file** | Download a copy of your lists, or bring lists in (see section 4). |
| **ℹ️ About & help** | Which version you have, this guide, and the free-software credits. If a newer version is waiting, it says **Update ready** with a button to reload. |

**Sign out** is right on the menu, under the rows.

Sometimes RookeryList asks you to **"Confirm it is you"** before changing something important.
Just sign in again with your fingerprint. This protects you if someone picks up your unlocked phone.

## 6. Inviting someone

Only administrators can invite new people, unless an administrator has turned on
**"Allow invites"** for you. If they have, you'll see **Invite someone** in **Settings**:

1. Type who it's for (only you see this). Optionally type **their email**: then the link only works for
   that address. Tap **Create invite link**.
2. Tap **Copy link** or **Share…** and send it to them.

You can have a few open invitations at a time (usually 3). Once someone uses theirs,
you can make another. You can cancel an invitation you haven't sent yet.

## 7. "Help, I lost my phone!"

- If you have **another device** that's signed in: go to **Settings → Sign-in & security → Signed-in devices** and sign out the lost phone.
- If you set up a **password + authenticator app**: sign in with those, or use a **recovery code** instead of the app code.
- If you have **nothing else**: ask your administrator for a **recovery link**. Open it on your new phone
  and create a new passkey. All your other devices will be signed out for safety.

A recovery link is never kept from you. While it is unused, your own devices show who made it, and you
can **cancel it** (handy if you find your phone after all). Once it is used, each of your other devices
asks **"Was that you?"** the next time you sign in there. If it wasn't you, tap **No, remove it**: the new
passkey stops working at once.

Your lists are stored on the server, not on your phone, so **nothing is lost**.

<!-- admins only -->
## 8. For the administrator

Tap **Admin** at the top (only administrators see it).

Admin tools start **locked 🔒** every time you sign in. Tap **Unlock admin mode** and confirm with
your fingerprint (or an authenticator code). They stay unlocked while you work and lock again by
themselves after 15 quiet minutes (or 1 hour at most). Tap **Lock now** when you're done.

- **Invite someone:** type who it's for, tap **Create invite link**, then **Copy** or **Share** it to them.
  Tick **Let them invite others** if they should be able to invite people too.
- **Recovery link:** next to a person, tap **Recovery link** and send it to them. It works once, for 24 hours.
- **Allow invites / Stop invites:** lets a member invite new people (they're limited to a few open invitations,
  and can never invite an administrator). Stopping it cancels their open invitations.
- **Make admin / Remove admin:** gives or removes full administrator rights. You can't change your own.
- **Disable:** stops someone from signing in (and signs them out everywhere, and cancels their open invitations).
  You can enable them again later.
- **About:** at the bottom, shows which RookeryList version is running (plus database, PHP and MySQL versions).
  Only administrators see those details; everyone sees the RookeryList version in **Settings → About & help**.
- Each person shows **who invited them**, and open links show **who made them**.

### If *you* (the administrator) lose your phone
1. **Another signed-in device?** (e.g. your computer) Sign in there, then **Settings → Sign-in & security → Signed-in devices**
   to sign the phone out, and **Settings → Sign-in & security → Passkeys** to remove its passkey. Add the new phone later with
   **📱 Add a phone or computer**.
2. **New Android phone, same Google account?** Your passkey may simply come back via Google Password Manager.
3. **Recovery codes** work if you set up a password + authenticator app (keep the codes somewhere other
   than your phone: if the authenticator app was on the lost phone, only the codes help).
4. **Nothing else left?** As the administrator you can always get back in from the server itself. Over SSH,
   in the folder where RookeryList is installed: `php bin/rookery recovery-link YOUR-EMAIL`
   Open the printed link on any device and create a new passkey (your other devices are signed out).

Tip: having **two** passkeys (phone **and** computer) means losing one device is never an emergency.
<!-- /admins only -->

## Questions people ask

**Can the administrator see my lists?** No. Administrators manage accounts (invitations, recovery links,
turning accounts on and off). The app gives them no way to see, move or change anyone's lists.

**What happens to a shared list if its owner's account is closed?** It passes automatically to the person
who has been on it longest, and they get a message saying so. Nobody has to pick, and the administrator
never sees which lists moved. Lists that were never shared simply stay with the closed account.

**Is my fingerprint sent to the server?** No. Your fingerprint never leaves your phone. The phone just proves it's you.

**What if I get a new phone?** Android usually copies your passkeys to the new phone through your Google account.
If not, sign in on the new phone using the old one, or ask for a recovery link.

**Why is there no "forgot password" button?** Because email resets are a common way accounts get stolen.
Your administrator can send you a recovery link instead.
