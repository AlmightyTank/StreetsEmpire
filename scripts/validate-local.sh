#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
test -f .env || { echo 'Initialize a local .env first; see LOCAL-SETUP.md.' >&2; exit 1; }
test -f composer.lock || { echo 'Generate and review composer.lock first.' >&2; exit 1; }
for cmd in docker curl trivy; do
    command -v "$cmd" >/dev/null || { echo "Required local tool missing: $cmd" >&2; exit 1; }
done
# Every base image must be pinned, and every service must run an image built from the Dockerfile.
[ "$(grep -Ec '^FROM [^ ]+@sha256:[0-9a-f]{64} AS [a-z]+$' Dockerfile)" = "$(grep -c '^FROM ' Dockerfile)" ]
[ "$(grep -Ec '^    image: streetsempire-reboot-(app|db|web)$' compose.yaml)" = "$(grep -c '^    image: ' compose.yaml)" ]
docker compose config --quiet
docker compose --profile test build
# Compilers and headers belong in the build stage only.
docker compose run --rm --no-deps app sh -c '! command -v gcc && ! command -v cc && ! command -v make && [ ! -e /usr/local/include/php ] && [ ! -e /usr/include/libpq-fe.h ]' || { echo 'Build tools found in the app image.' >&2; exit 1; }
docker compose run --rm --no-deps app composer validate --strict --no-check-all --no-check-publish
docker compose run --rm --no-deps app composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps app composer check-platform-reqs
docker compose run --rm --no-deps app composer audit --locked
docker compose run --rm --no-deps app php -r 'require "vendor/autoload.php"; if (PHP_VERSION !== "8.5.13" || PHP_INT_SIZE !== 8 || Illuminate\Foundation\Application::VERSION !== "13.46.0") {fwrite(STDERR, "Runtime version mismatch\n"); exit(1);} echo "Target PHP and Laravel verified\n";'
# Every scripts/offline-*.php suite, stopping at the first failure.
docker compose run --rm --no-deps app sh -c 'set -e; for suite in scripts/offline-*.php; do php "$suite"; done'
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
    *'there is nothing to play yet.'*) ;;
    *) echo 'Unexpected landing page.' >&2; exit 1 ;;
esac
curl --fail --silent --show-error --max-time 10 "$base/up" >/dev/null
ready=$(curl --fail --silent --show-error --max-time 10 "$base/ready")
printf '%s' "$ready" | docker compose run --rm -T --no-deps app php -r '$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR); exit(($r["status"]??null)==="ready" && ($r["gameplay"]??null)==="disabled" ? 0 : 1);'
for route in /register /login; do
    curl --fail --silent --show-error --max-time 10 -o /dev/null "$base$route"
done
# A form without its token is refused, even when the browser claims to be on the same site.
code=$(curl --silent --show-error --max-time 10 -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' -d 'name=nobody&password=nothing' "$base/login")
[ "$code" = 419 ] || { echo "Tokenless form was not refused: $code" >&2; exit 1; }
for route in /forgot-password /reset-password /attack /rounds /bank; do
    code=$(curl --silent --show-error --max-time 10 -o /dev/null -w '%{http_code}' "$base$route")
    [ "$code" = 404 ] || { echo "Unexpected route status: $route $code" >&2; exit 1; }
done
# The running services must be the images just built, and those exact images are scanned.
# Current vulnerability database; no bypass flags or ignore-unfixed. The composer and extension
# stages are not scanned: only their output files reach the app image.
for service in app web db; do
    running=$(docker compose ps -q "$service")
    [ -n "$running" ] || { echo "Service not running: $service" >&2; exit 1; }
    image=$(docker inspect --format '{{.Image}}' "$running")
    built=$(docker image inspect --format '{{.Id}}' "streetsempire-reboot-$service")
    [ "$image" = "$built" ] || { echo "Restart $service from the just-built image, then rerun." >&2; exit 1; }
    trivy image --scanners vuln --severity HIGH,CRITICAL --exit-code 1 "$image"
done
echo 'PASS: local foundation validation, HTTP smoke checks, dependency and image vulnerability gates.'
