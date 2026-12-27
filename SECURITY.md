# Security Policy

RookeryList handles sign-in for a small private group, so security reports are very welcome.

## Reporting a vulnerability

Please **do not open a public issue**. Report privately via the repository's private
vulnerability reporting / security advisory feature, or contact the maintainer directly.
Include steps to reproduce and the version (git tag or commit).

You can expect an acknowledgement within a few days. Fixes are released as a new tag
and noted in the release notes.

## Supported versions

Only the latest release receives security fixes.

## Scope notes

- The design is documented in the README's *Security model* section.
- `config/config.dev.php` and the CI workflow contain deliberately public, throwaway
  development credentials. They are not secrets.
