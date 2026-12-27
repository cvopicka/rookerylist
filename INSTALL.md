# Installing RookeryList

RookeryList is installed **once, by one person** (often "the family's tech helper"), on a web host.
Everyone else never installs anything: they open an invite link and use it on their phone or computer.

This guide assumes you can find your way around a hosting **control panel** (cPanel, Plesk, DirectAdmin
or similar) and are willing to type two commands. Expect about 30 minutes.

---

## 1. What you need

| | |
|---|---|
| **A web host with PHP 8.4** | Most hosts let you pick the PHP version in the control panel. |
| **MySQL 8.0 or newer, or MariaDB 11.4.5 or newer** | The control panel usually shows which one you have, and its version. Older MariaDB (10.x) won't work. |
| **Your own web address with HTTPS** | For example `lists.yourfamily.net`. Sign-in uses *passkeys*, which only work on a secure (https) address of its own, not a folder of another site. Most hosts add a subdomain and free HTTPS ("Let's Encrypt") in a few clicks. |
| **A terminal** | SSH, or the "Terminal" page many control panels have. Setup is one command. Hosts with no terminal at all aren't supported. |
| **Scheduled jobs ("cron jobs")** | For the nightly backup and tidy-up. Almost every host has them. |

---

## 2. Get the download

1. Download `rookerylist-vX.Y.Z.zip` and `rookerylist-vX.Y.Z.zip.sha256` from the project's releases page.
2. Optional but wise: check the download wasn't damaged or changed. On a computer with a terminal:
   `sha256sum -c rookerylist-vX.Y.Z.zip.sha256` should say **OK**.

---

## 3. Create the database

In your control panel, under **MySQL Databases** or **MariaDB Databases** (or similar):

1. Create a new, empty **database**, e.g. `yourname_rookery`.
2. Create a database **user** with a long random password.
3. **Add the user to the database** with all privileges.

Write down the database name, user name and password: setup asks for them.

---

## 4. Create the web address

1. Add a **subdomain** (or domain) for RookeryList, e.g. `lists.yourfamily.net`.
2. Turn on **HTTPS / SSL** for it (often "Let's Encrypt", free).
3. Note which **folder** the control panel gives it (e.g. `/home/you/lists.yourfamily.net` or
   `/home/you/public_html/lists`). You need this in step 6.

---

## 5. Upload RookeryList, outside the website folder

Upload the zip with the control panel's **File Manager** and **Extract** it into your home folder, so you
get a folder like `/home/you/rookerylist`.

> **Important:** the `rookerylist` folder holds private files (your database password, everyone's photos,
> backups). Put it **next to** your website folders, **never inside** one (not inside `public_html`,
> `www` or the subdomain's folder). As a safety net, RookeryList refuses to show its private files even if
> it does end up in the wrong place (Apache servers), and setup refuses to continue.

```
/home/you/
├── public_html/            ← your website folders (leave RookeryList out of these)
├── lists.yourfamily.net/   ← the subdomain's folder (step 4)
└── rookerylist/            ← RookeryList goes here
```

---

## 6. Run setup

Open the **Terminal** (or connect with SSH) and type:

```
cd ~/rookerylist
php -v
```

`php -v` must show **8.4** or newer. If it shows something older, your host has several PHP versions: ask
their help pages for the PHP 8.4 command (often `php84` or `/usr/local/bin/php84`) and use that instead of
`php` everywhere below.

Then:

```
php bin/rookery setup
```

Setup checks the server, then asks:

1. **Web address**: e.g. `https://lists.yourfamily.net`
2. **Database**: server (usually just press Enter for `localhost`), name, user, password (from step 3).
   It checks the connection straight away and tells you plainly if something is wrong.
3. **Website folder**:
   - If your control panel lets you set the subdomain's folder to `/home/you/rookerylist/public`, do that
     and answer **y**. This is the best setup.
   - Otherwise answer **n** and type the subdomain's folder from step 4. Setup copies the public files
     (pictures, styles) there and keeps everything private in `rookerylist`.

At the end it shows **a link for your own admin account** and **two scheduled jobs** to add. Keep that
window open for steps 7 and 8.

---

## 7. Create your account

Open the link from setup on your phone or computer, choose your name, and save a **passkey** (your phone's
fingerprint, face or screen lock). That's your admin account. The link works once, for 7 days.

Then in the app: **Settings → Passkeys** to add a second way in (another phone or a computer), or set up an
authenticator app, so losing one phone never locks you out. The app reminds you until you have two.

---

## 8. Add the nightly jobs

In the control panel, open **Cron Jobs** and add the two lines setup printed, for example:

```
15 3 * * *  /usr/local/bin/php /home/you/rookerylist/bin/rookery backup
45 3 * * *  /usr/local/bin/php /home/you/rookerylist/bin/rookery cleanup
```

- **backup** saves the database every night to `rookerylist/storage/backups` (keeps the last 7).
- **cleanup** signs out old sessions, removes items lists were set to auto-delete, and empties the 7-day trash.

Both stay quiet when all is well and write one line each night to `rookerylist/storage/logs/`.

---

## 9. Invite your people

In the app: open **Admin** (top menu; it asks you to unlock admin mode) → **Invite someone** → **Create invite
link**. Send them the link (message or email). They open it,
pick a name, save a passkey, and they're in. People can share lists with each other from there.

---

## Backups: what to copy off the server

Two things hold everything:

| | Where |
|---|---|
| The database (all lists and items) | `rookerylist/storage/backups/` (nightly, from step 8) |
| Photos | `rookerylist/storage/uploads/` |

Many hosts back up your whole account; if yours does, you're covered. Otherwise, now and then download
both folders to a computer. Also keep a copy of `rookerylist/config/config.local.php` somewhere **private**
(it holds the database password and the key that authenticator-app codes depend on).

**Restoring the database:** in the control panel open **phpMyAdmin**, pick the RookeryList database,
choose **Import** and select a `rookery-….sql.gz` file. (Or in the terminal:
`zcat backup.sql.gz | mysql -u USER -p DATABASE`.)

Each person can also keep their own copy: **Settings → Your lists in a file → Download your lists**.

---

## Upgrading to a new version

1. Download the new zip (and check it, step 2).
2. Upload and **extract it over** the existing `rookerylist` folder (replace the files). Your settings,
   photos and backups are not in the zip, so they are kept.
3. In the terminal:
   ```
   cd ~/rookerylist
   php bin/rookery upgrade
   ```
   It backs up the database first, applies any database changes, refreshes the public files, and says
   **"… is live"** when done.

If a phone still shows the old version, close the app fully and open it again. A new **app icon** on an
Android home screen can take a day or more to appear: it updates by itself, no reinstall needed.

---

## Something's not right

| What you see | What to do |
|---|---|
| "RookeryList is not configured yet" | Setup hasn't finished. Run `php bin/rookery setup` again. |
| Setup says the database refused the user | Check the user was **added to the database** (step 3) and the password has no typo. |
| Setup says the database is too old | RookeryList needs MySQL 8.0+ or MariaDB 11.4.5+. Ask your host whether they offer a newer version (many offer both MySQL and MariaDB). |
| A blank page or "500 error" | Check the PHP version for the subdomain is 8.4 (control panel). |
| Passkeys won't save | The address must be **https** and exactly the one you gave setup. |
| Lost your passkey and every other way in | In the terminal: `php bin/rookery recovery-link you@example.com` prints a 24-hour link to add a new passkey. |
| Started setup over | Delete `rookerylist/config/config.local.php`, empty the database, and run setup again. |

`php bin/rookery help` lists every command.

---

## For the curious (optional)

- **Nginx** servers ignore the `.htaccess` safety files. With Nginx, the subdomain's folder **must** be
  `rookerylist/public` (or a copy made by setup), and the `rookerylist` folder must not be reachable from
  any website.
- **Tighter database permissions:** the web app only needs to read and write data. You can give it a user
  with just SELECT, INSERT, UPDATE and DELETE, and add a second user with schema rights for upgrades only
  (`db_migrate` in `config/config.example.php`).
- All settings are explained in `config/config.example.php`.
