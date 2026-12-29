<p align="center">
  <img src="public/assets/img/icon.svg" alt="RookeryList: a penguin with a flame-shaped crest and a check mark on its belly" width="128" height="128">
</p>

<h1 align="center">RookeryList</h1>

<p align="center"><b>Shareable to-do lists for a family or small group, on a server you control.</b></p>

RookeryList is a to-do and shopping-list app that you install once on ordinary web hosting, then share with
the people you choose. It installs on phones and computers like an app, signs in with passkeys (fingerprint,
face or screen lock, no passwords to remember), and keeps working without a connection.

It was built so a family would never have to move its lists again when a big company shuts down its app
(Microsoft To Do closes on Jun 30, 2027). Your lists stay on your server; RookeryList connects to no other
service.

## Highlights

- **Shared lists**: invite someone with a link or QR code; everyone on a list can add, edit and check off items,
  while only the owner can rename, delete or invite. Changes show up on everyone's phone within about 15 seconds.
- **Made for shopping**: quick add, no duplicates (adding "milk" again brings the existing item back to the top),
  📌 staples lists for things you buy again and again, the same item on several store lists, and suggestions to
  merge look-alikes ("Kibble" / "Kibbles").
- **Works offline**: read, add, check off and edit with no signal; changes are sent when you are back.
- **Passkeys first**: phishing-resistant sign-in; a password always needs an authenticator code as well.
- **Private by design**: invite-only accounts; administrators manage accounts but can never see anyone's lists.
- **Nothing lost by accident**: a 7-day trash for items and lists, and a nightly database backup.
- **Your data is yours**: download everything as JSON, Markdown, CSV or a full backup with photos, and bring
  lists in from a file (including Microsoft To Do and Outlook). Search, steps, photos, due dates and more.
- **Small and plain**: PHP and MySQL or MariaDB on shared hosting, no build step, no tracking, no ads.

The full list is in **[docs/FEATURES.md](docs/FEATURES.md)**.

## Is it for you?

You need someone (often "the family's tech helper") to install it once on a web host with:

- **PHP 8.4 or newer** with the usual extensions (`pdo_mysql`, `sodium`, `openssl`, `mbstring`),
- **MySQL 8.0+** or **MariaDB 11.4.5+** (older MariaDB versions are refused by setup, with a plain message),
- **its own web address with HTTPS** (passkeys require it; most hosts add a subdomain and free HTTPS in a few clicks),
- **a terminal (SSH) and cron jobs**. There is deliberately no web installer.

Everyone else only opens an invite link on their phone.

## Install

1. Download the newest **`rookerylist-vX.Y.Z.zip`** and its `.sha256` from the
   **[Releases page](https://github.com/cvopicka/rookerylist/releases/latest)**.
2. Follow **[INSTALL.md](INSTALL.md)**: create a database and a web address, upload, run `php bin/rookery setup`,
   open the link it prints to create your admin account, and add the two nightly jobs.

Upgrading: unpack the new zip over the old folder and run `php bin/rookery upgrade` (it backs up first).

## Documentation

| | |
|---|---|
| [User guide](docs/USER_GUIDE.md) | For everyone using the app (also shown inside it) |
| [INSTALL.md](INSTALL.md) | Installing and upgrading, step by step |
| [Features](docs/FEATURES.md) | Everything RookeryList does, in detail |
| [Architecture](docs/ARCHITECTURE.md) | How it is built: security model, configuration, database, API |
| [Development](docs/DEVELOPMENT.md) | Local setup with Docker, tests, CI/CD |
| [Requirements](docs/REQUIREMENTS.md) | What it must do and why, with the decisions behind it |
| [Roadmap](docs/ROADMAP.md) | What each version added, and what may come later |
| [Upkeep](docs/UPKEEP.md) | How the maintainer keeps it current |
| [Backups](docs/BACKUP.md) | Backup and restore in detail |

## Contributing and security

- Found a bug, or tried it somewhere new (a Mac, another host)? Please **[open an issue](https://github.com/cvopicka/rookerylist/issues)**.
- Want to change something? Read **[CONTRIBUTING.md](CONTRIBUTING.md)** first: talk before code.
- Found a security problem? **Don't open an issue**; see **[SECURITY.md](SECURITY.md)**.
- Everyone taking part follows the **[code of conduct](CODE_OF_CONDUCT.md)**.
- Like it? You can leave a tip on **[Ko-fi](https://ko-fi.com/cvopicka)**. It's a thank-you only: it doesn't buy
  support, faster fixes or features, and RookeryList stays free either way.

## License

BSD 3-Clause. See [LICENSE](LICENSE). The penguin artwork is original; every concept is kept in [docs/art/](docs/art/).
