# Contributing

Thanks for wanting to help. One rule matters more than the rest: **talk before code.**

## Talk first

Open an issue and describe what you'd like to change, and why, **before** you write code. Many
features in RookeryList are deliberate decisions, and some popular ideas were set aside on purpose
(for example reminders, sounds, sign-in with other services, connections to other servers, and API
keys for other apps). The reasons are recorded in [docs/ROADMAP.md](docs/ROADMAP.md) and
[docs/REQUIREMENTS.md](docs/REQUIREMENTS.md). A short conversation first saves you from writing
something that can't be merged.

Pull requests that arrive without an agreed issue may be closed without review. That's not
personal; it's how one person keeps a project manageable.

## Reporting a bug

Open an issue with:

- the RookeryList version (Settings → About RookeryList);
- your phone or computer and browser (for example "Android 15, Chrome");
- what you did, what you expected, and what happened instead.

Leave out passwords, server names and anything else private. Security problems go through the
private **Report a vulnerability** button, never a public issue (see [SECURITY.md](SECURITY.md)).

## If we agree on a change

- Set up the project with [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) (Docker Compose).
- Read [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for how the pieces fit together.
- House rules: no front-end build step; no inline scripts or styles (the CSP forbids them); never
  `innerHTML` with data; error messages people see are plain language, never technical; US English
  everywhere (code, comments, docs, screens).
- All checks must pass: PHPUnit (on MySQL and MariaDB), PHPStan and gitleaks.
- New dependencies must have an MIT, BSD or Apache-compatible license.
- Database changes are new migration files only; never edit an old one.

## License

RookeryList is licensed under [BSD-3-Clause](LICENSE). By contributing, you agree that your
contribution is licensed the same way.

Everyone taking part follows the [code of conduct](CODE_OF_CONDUCT.md).
