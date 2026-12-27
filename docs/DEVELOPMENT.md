# Development

Working on RookeryList: the local setup, tests and the CI/CD pipeline.

## Local development

Requires Docker.

```bash
git config core.hooksPath .githooks      # enable the secret-scanning pre-commit hook (once per clone)
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 install
docker compose up -d                      # PHP 8.4 + Apache on http://localhost:8088, MySQL 8.4 on 127.0.0.1:33306
docker compose exec app php bin/rookery migrate
docker compose exec app php bin/rookery invite --admin     # prints a sign-up link: open it in Chrome
```

`config/config.dev.php` holds **throwaway** development values only.

### Tests and checks

```bash
# one-time: a disposable test database (ALL TABLES IN IT ARE DROPPED by the tests)
docker compose exec db mysql -uroot -prookery-dev-root \
  -e "CREATE DATABASE IF NOT EXISTS rookery_test; GRANT ALL ON rookery_test.* TO 'rookery'@'%';"

docker compose exec \
  -e ROOKERY_TEST_DSN='mysql:host=db;dbname=rookery_test;charset=utf8mb4' \
  -e ROOKERY_TEST_DB_USER=rookery -e ROOKERY_TEST_DB_PASSWORD=rookery-dev-only \
  app vendor/bin/phpunit

docker compose exec app vendor/bin/phpstan analyse
```

Integration tests drive the real HTTP pipeline with a **software passkey authenticator**
([tests/Support/SoftAuthenticator.php](../tests/Support/SoftAuthenticator.php)) that produces genuine CBOR
attestations and ECDSA signatures, so the WebAuthn verification is exercised without hardware.

## Installation with automatic deploys (CI)

The maintainer's own setup. Step-by-step with least-privilege details: **[docs/DEPLOY.md](DEPLOY.md)** (two database users,
restricted deploy key, folder layout).

1. Create a MySQL database and user (grant `ALL` on that database only).
2. Create the subdomain and enable Let's Encrypt HTTPS.
3. Choose a deploy path outside the web root, e.g. `~/rookerylist`, and create
   `~/rookerylist/shared/config.local.php` from the example (`chmod 600`). Photos are stored in
   `~/rookerylist/data/uploads/` (created by the deploy script). **Back up that folder together
   with the database.**
4. Point the subdomain's **document root** at `~/rookerylist/current/public`.
5. Run the first deploy (below), or copy the release manually and run `php bin/rookery migrate`.
6. `php ~/rookerylist/current/bin/rookery invite --admin` and open the link to create your account.
7. Optional cron (daily): `php ~/rookerylist/current/bin/rookery cleanup` (no redirect: it logs to
   `shared/logs/cleanup.log` itself and prints only errors).

> Shared hosts often have several PHP CLIs. Use the 8.4 one explicitly (e.g. `/opt/cpanel/ea-php84/root/usr/bin/php`)
> and set the same version for the subdomain in the control panel.

## CI/CD pipeline

[.gitea/workflows/ci.yml](../.gitea/workflows/ci.yml) runs on Gitea Actions (GitHub Actions syntax):

```
push / PR ──► secret-scan (gitleaks, full history)
          └─► test: composer audit → php -l → PHPStan → PHPUnit against a MySQL 8.4 service

tag v*    ──► both of the above ──► deploy:
                 composer install --no-dev → tarball → scp → scripts/deploy-remote.sh on the server:
                 unpack to releases/<tag> → link shared config + logs → migrate → atomic symlink switch → keep 5
                 → verify the live version is <tag> (job fails if not)
```

**Weekly check** ([.gitea/workflows/weekly-check.yml](../.gitea/workflows/weekly-check.yml)): every Monday (and on
demand via *Run workflow*) it runs `composer audit --locked`, a full-history gitleaks scan, and a live-site check (page,
API, HTTPS certificate; needs the repo secret `LIVE_URL`). On the first Monday of each quarter it also posts the upkeep
reminder. Anything found opens an issue (or comments on the open one) and turns the run red, so Gitea emails you even
if nobody has pushed for months. It uses only the automatic job token (`contents: read`, `issues: write`). The full
upkeep plan, including an optional Uptime Kuma monitor, is [docs/UPKEEP.md](UPKEEP.md).

**On GitHub** ([.github/workflows/ci.yml](../.github/workflows/ci.yml)): the same secret scan and tests run on GitHub's
machines for every push, and a version tag publishes the download (zip + sha256) as a GitHub release. There is no
deploy and there are no server secrets on GitHub: deploys run only from the maintainer's Gitea.

**One-time setup:**

1. Enable Actions for the repository and register an `act_runner` **0.6 or newer** (older runners reject
   actions built for Node 24, e.g. current `setup-php`) with the label
   `ubuntu-latest:docker://gitea/runner-images:ubuntu-24.04` (Gitea's official job image). Pin the runner
   image by digest. Register it on the **repository** (not instance-wide) so it only runs this repo.
2. Create a dedicated SSH key pair for deploys (`ssh-keygen -t ed25519 -f rookery_deploy -N ''`) and add the
   public key to the host's `~/.ssh/authorized_keys`.
3. Add repository **secrets**: `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_PATH`,
   `DEPLOY_SSH_KEY` (private key), `DEPLOY_KNOWN_HOSTS` (output of `ssh-keyscan -p PORT HOST`), `DEPLOY_PHP`.

**Release:** `git tag -a v0.1.0 -m "..." && git push --tags`. **Roll back:** on the server,
`ln -sfn releases/<previous-tag> ~/rookerylist/current`.

Migrations run before the switch, so they must be **backward compatible** with the previous release
(expand first, contract in a later release).
