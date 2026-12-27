# Security Policy

RookeryList handles sign-in and private lists for families and small groups, so security reports are
very welcome. Thank you for taking the time.

## Reporting a vulnerability

Please **do not open a public issue**. Report it privately instead:

1. Go to this repository's **Security** tab.
2. Click **Report a vulnerability**.
3. Describe the problem, the steps to reproduce it, and the version (release tag, or commit).

Only the maintainer sees the report. You can talk it through there, privately, until a fix is out.

## What to expect

RookeryList is maintained by one person in their spare time. I will reply **as soon as I can**. I can't
promise a fixed timeline, but security reports come before everything else. Fixes are released as a new
version and noted in the release notes. Unless you would rather not be named, you will be credited.

## Supported versions

Only the **latest release** receives security fixes. Upgrading is described in INSTALL.md.

## Scope

In scope, for example:

- Signing in: passkeys, the authenticator app, passwords, recovery codes, recovery links, invitations.
- Seeing or changing lists, items or photos you were not given (including through sharing links).
- An administrator reading another person's lists (administrators manage accounts, never content).
- Reaching private server files (settings, backups, uploads) from the web.
- Cross-site scripting, request forgery, or anything that gets around the Content Security Policy.

Out of scope:

- Attacks that need someone's already unlocked phone or computer.
- Problems in the web host, PHP, the database server or the browser themselves (please report those to
  their makers), and missing hardening that the host controls.
- Denial of service by flooding the server with traffic.

## Testing

Please test on **your own installation** (INSTALL.md, or "Local development" in docs/DEVELOPMENT.md), not on someone
else's server, and don't access other people's data beyond what you need to show the problem.

## Notes

- The design is documented in the *Security model* section of docs/ARCHITECTURE.md.
- `config/config.dev.php`, `docker-compose.yml` and the CI workflows contain deliberately public, throwaway
  development credentials. They are not secrets.
