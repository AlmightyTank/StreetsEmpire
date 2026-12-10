#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
test -f .env || { echo 'Copy .env.example to .env and set a unique local DB_PASSWORD first.' >&2; exit 1; }
test -f composer.lock || { echo 'Generate and review composer.lock using the documented initial lock step first.' >&2; exit 1; }
docker compose config --quiet
docker compose build app
docker compose run --rm --no-deps app composer validate --strict --no-check-all --no-check-publish
docker compose run --rm --no-deps app composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps app composer check-platform-reqs
docker compose run --rm --no-deps app composer audit --locked
docker compose run --rm --no-deps app php scripts/offline-check.php
docker compose run --rm --no-deps app sh -c 'find app bootstrap config database routes tests scripts public -type f -name "*.php" ! -name "*.blade.php" -exec php -l {} +'
docker compose --profile test up -d --wait test-db
docker compose --profile test run --rm --no-deps -e DB_HOST=test-db -e DB_DATABASE=streetsempire_test app vendor/bin/phpunit
echo 'Local foundation checks passed; image digest verification and vulnerability scan still require review.'
