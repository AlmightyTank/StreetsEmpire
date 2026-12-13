#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
test -f .env || { echo 'Initialize a local .env first; see LOCAL-SETUP.md.' >&2; exit 1; }
test -f composer.lock || { echo 'Generate and review composer.lock first.' >&2; exit 1; }
for cmd in docker curl trivy; do
    command -v "$cmd" >/dev/null || { echo "Required local tool missing: $cmd" >&2; exit 1; }
done
# Require all source image references to be immutable, including both DB services.
[ "$(grep -Ec '^FROM [^ ]+@sha256:[0-9a-f]{64}( AS composer)?$' Dockerfile)" = 2 ]
[ "$(grep -c '^FROM ' Dockerfile)" = 2 ]
[ "$(grep -Ec '^    image: [^ ]+@sha256:[0-9a-f]{64}$' compose.yaml)" = 3 ]
[ "$(grep -c '^    image: ' compose.yaml)" = 3 ]
docker compose config --quiet
docker compose build app
docker compose run --rm --no-deps app composer validate --strict --no-check-all --no-check-publish
docker compose run --rm --no-deps app composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps app composer check-platform-reqs
docker compose run --rm --no-deps app composer audit --locked
docker compose run --rm --no-deps app php -r 'require "vendor/autoload.php"; if (PHP_VERSION !== "8.5.13" || PHP_INT_SIZE !== 8 || Illuminate\Foundation\Application::VERSION !== "13.46.0") {fwrite(STDERR, "Runtime version mismatch\n"); exit(1);} echo "Target PHP and Laravel verified\n";'
docker compose run --rm --no-deps app php scripts/offline-check.php
docker compose run --rm --no-deps app php scripts/offline-identity-check.php
docker compose run --rm --no-deps app php scripts/offline-round-check.php
docker compose run --rm --no-deps app php scripts/offline-empire-check.php
docker compose run --rm --no-deps app php scripts/offline-reward-check.php
docker compose run --rm --no-deps app php scripts/offline-core-check.php
docker compose run --rm --no-deps app php scripts/offline-scout-check.php
docker compose run --rm --no-deps app php scripts/offline-scout-ledger-check.php
docker compose run --rm --no-deps app php scripts/offline-income-check.php
docker compose run --rm --no-deps app php scripts/offline-production-check.php
docker compose run --rm --no-deps app php scripts/offline-consumption-check.php
docker compose run --rm --no-deps app php scripts/offline-consumption-ledger-check.php
docker compose run --rm --no-deps app php scripts/offline-retention-check.php
docker compose run --rm --no-deps app php scripts/offline-retention-ledger-check.php
docker compose run --rm --no-deps app php scripts/offline-economy-integration.php
docker compose run --rm --no-deps app php scripts/offline-catalog-check.php
docker compose run --rm --no-deps app php scripts/offline-purchase-check.php
docker compose run --rm --no-deps app php scripts/offline-sale-check.php
docker compose run --rm --no-deps app php scripts/offline-equipment-check.php
docker compose run --rm --no-deps app php scripts/offline-valuation-check.php
docker compose run --rm --no-deps app php scripts/offline-store-integration.php
docker compose run --rm --no-deps app php scripts/offline-encounter-check.php
docker compose run --rm --no-deps app php scripts/offline-opponent-check.php
docker compose run --rm --no-deps app php scripts/offline-skirmish-check.php
docker compose run --rm --no-deps app php scripts/offline-participation-check.php
docker compose run --rm --no-deps app php scripts/offline-history-check.php
docker compose run --rm --no-deps app php scripts/offline-competition-integration.php
docker compose run --rm --no-deps app php scripts/offline-alliance-check.php
docker compose run --rm --no-deps app php scripts/offline-invitation-check.php
docker compose run --rm --no-deps app php scripts/offline-administration-check.php
docker compose run --rm --no-deps app php scripts/offline-visibility-check.php
docker compose run --rm --no-deps app php scripts/offline-lifecycle-check.php
docker compose run --rm --no-deps app php scripts/offline-alliance-integration-check.php
docker compose run --rm --no-deps app php -l artisan
docker compose run --rm --no-deps app sh -c 'find app bootstrap config database routes tests scripts public -type f -name "*.php" ! -name "*.blade.php" -exec php -l {} +'
docker compose --profile test up -d --wait test-db
docker compose --profile test run --rm --no-deps -e APP_ENV=testing -e DB_HOST=test-db -e DB_DATABASE=streetsempire_test app vendor/bin/phpunit
# Only inspect the local dev service; no automatic migrations against an arbitrary existing database.
# Start and migrate the documented fresh development environment before this step.
base=http://127.0.0.1:8080
# Capture the full response first so a failed or truncated transfer cannot pass grep.
home=$(curl --fail --silent --show-error --max-time 10 "$base/")
case "$home" in
    *'Gameplay, account registration and competitive rounds are not available.'*) ;;
    *) echo 'Unexpected foundation landing page.' >&2; exit 1 ;;
esac
curl --fail --silent --show-error --max-time 10 "$base/up" >/dev/null
ready=$(curl --fail --silent --show-error --max-time 10 "$base/ready")
printf '%s' "$ready" | docker compose run --rm -T --no-deps app php -r '$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR); exit(($r["status"]??null)==="ready" && ($r["gameplay"]??null)==="disabled" ? 0 : 1);'
for route in /register /login /logout /forgot-password /reset-password /account /attack /rounds; do
    code=$(curl --silent --show-error --max-time 10 -o /dev/null -w '%{http_code}' "$base$route")
    [ "$code" = 404 ] || { echo "Unexpected route status: $route $code" >&2; exit 1; }
done
# Inspect the actual running app and verify it is the image just built.
running=$(docker compose ps -q app)
[ -n "$running" ]
running_image=$(docker inspect --format '{{.Image}}' "$running")
built_image=$(docker image inspect --format '{{.Id}}' streetsempire-reboot-app)
[ "$running_image" = "$built_image" ] || { echo 'Restart the local app from the just-built image, then rerun.' >&2; exit 1; }
# Current local vulnerability database; no bypass flags or ignore-unfixed.
refs=$(awk '/^FROM / {print $2}' Dockerfile; awk '/^    image: / {print $2}' compose.yaml)
for image in $(printf '%s\n' "$refs" | sort -u) "$running_image"; do
    trivy image --scanners vuln --severity HIGH,CRITICAL --exit-code 1 "$image"
done
echo 'PASS: local foundation validation, HTTP smoke checks, dependency and image vulnerability gates.'
