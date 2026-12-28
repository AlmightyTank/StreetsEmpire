# Local foundation setup
No production deployment and no GitHub Actions. Players can register, join a round and see their empire; there are no actions yet. Requires Docker Engine/Desktop with Compose v2 and Buildx, Git, curl, Trivy with a current vulnerability DB, network access to official images and Packagist. Run shell commands in Linux/macOS or Git Bash/WSL. Shell scripts and the environment template are checked out with LF via .gitattributes; the PHP initializer also accepts CRLF templates. Use the default Compose project name streetsempire-reboot and port 8080; do not connect to legacy or production services.

1. If host PHP is available, run `php scripts/init-local.php` to create a private .env with a random application key and DB password; it refuses to overwrite. Otherwise copy .env.example to .env, fill DB_PASSWORD with a unique random local value, and after installing Composer dependencies generate APP_KEY once with `docker compose run --rm --no-deps app php artisan key:generate`. Never commit .env or regenerate an existing key. The app service injects .env via env_file so PHP-FPM need not read a host-owned 0600 file; keep Docker administration trusted. Keep APP_ENV=local, DB_HOST=db and DB_DATABASE=streetsempire.
2. Base images are already pinned in the Dockerfile. To move one to a newer build, delete its `@sha256:...`, run `sh scripts/pin-images.sh`, and review the diff.
3. Run `docker compose config --quiet` and `docker compose build app`. First lock generation ONLY: `docker compose run --rm --no-deps app composer update --no-interaction --prefer-dist`. Review composer.lock and run `docker compose run --rm --no-deps app composer audit --locked`. Future installs use composer install, not automatic update. If dependencies or images are vulnerable, resolve explicitly and document any approved version changes; do not suppress the gate.
4. Ensure storage and bootstrap/cache are writable by PHP-FPM, e.g. `docker compose run --rm --no-deps app sh -c "chown -R www-data:www-data storage bootstrap/cache"` on Linux. On Windows bind mounts ensure appropriate access. Never chmod 777.
5. Start the development database: `docker compose up -d --wait db`. Verify that this is the new local database, then `docker compose run --rm app php artisan migrate --force`, repeat the migration, and `docker compose up -d app web`. Open http://127.0.0.1:8080. /up liveness; /ready checks DB and infrastructure tables, not game readiness.
6. Run `sh scripts/validate-local.sh`. It requires the lockfile and pinned base images, checks target PHP/Laravel, Composer audit, lint, the PHPUnit suite against the dedicated disposable test-db with PostgreSQL version and repeat migration checks, actual local HTTP endpoints, refused tokenless forms, unbuilt pages and Trivy scans of the three images in use. If a running image differs from the just-built one, run `docker compose up -d` and rerun. Security updates are applied when an image is built, so refresh them with `docker compose build --no-cache`. Review failure details; do not skip checks. A vulnerability finding is a blocker, not permission to bypass scanning. Record exact versions, image digests, audit and test results without secrets. See [latest acceptance recheck](../pw5-reconstruction/v0.0J-runtime-recheck-20261210.md); offline or stub results are not a substitute for this gate.
7. Commit the generated lockfile, digest pins, any verified fixes and actual validation evidence on the existing branch. Merge to main only after acceptance passes. Stop locally with `docker compose --profile test down`; do not use -v unless intentionally deleting local volumes. No CI, paid services or artifact uploads.

## Accounts and rounds

- Registration is off unless `.env` contains `REGISTRATION_OPEN=true`. New `.env` files have it; add the line to an older one and run `docker compose up -d app`. Keep it off anywhere outside players could reach until v0.9A.
- Schedule a round: `docker compose exec app php artisan rounds:schedule SE-LIVE-0003.json --starts="+1 day" --ends="+29 days"`. Only one live round can be open or running at a time. Players can join until it ends, or until `--closes` if given.
- Rounds open, start and close on time only while the scheduler runs: `docker compose exec app php artisan schedule:work`. `rounds:advance` does the same once.
- Rules live in `rules/live`. Published rules never change; copy the file to a new revision number to alter them. Provisional rules work in local and testing environments only.
- Attempt limits use the address PHP sees. Behind a proxy or load balancer, set Laravel's trusted proxies first, or all players will share one limit.

## Moving from the Debian images

The images changed from Debian to Alpine in v0.0M. Database files cannot be shared between them, so Compose now uses a new, empty volume, `pgdata-alpine`. **The old `pgdata` volume is not touched or deleted.** If it holds anything you want:

1. On the commit before this change, run `docker compose up -d db`, then `docker compose exec -T db pg_dump -U streetsempire -Fc streetsempire > old.dump`, then `docker compose down`.
2. On this version, run `docker compose up -d --build --wait db`, then `docker compose exec -T db pg_restore -U streetsempire -d streetsempire --no-owner < old.dump`.
3. Run `docker compose run --rm app php artisan migrate --force`.

PHP's user ID also changed, so on Linux repeat the `chown` in step 4 above.

Production is not supported by this scaffold. Bind mounts, local HTTP, development DB owner and root setup are dev-only. No gameplay, economy or combat.
