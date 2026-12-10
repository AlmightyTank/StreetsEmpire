#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
# First-time resolution only. Never refresh previously reviewed pins silently.
if grep -q '@sha256:' Dockerfile compose.yaml; then
    echo 'Existing image pins found; review them explicitly rather than repinning.' >&2
    exit 1
fi
resolve() {
    ref=$1
    output=$(docker buildx imagetools inspect "$ref") || return 1
    digest=$(printf '%s\n' "$output" | awk '$1 == "Digest:" {print $2; exit}')
    printf '%s\n' "$digest" | grep -Eq '^sha256:[0-9a-f]{64}$' || return 1
    pinned="$ref@$digest"
    checked=$(docker buildx imagetools inspect "$pinned") || return 1
    actual=$(printf '%s\n' "$checked" | awk '$1 == "Digest:" {print $2; exit}')
    [ "$actual" = "$digest" ] || return 1
    printf '%s\n' "$pinned"
}
# Check the expected source references before contacting the registry.
[ "$(grep -Fxc 'FROM composer:2 AS composer' Dockerfile)" = 1 ]
[ "$(grep -Fxc 'FROM php:8.5.13-fpm-bookworm' Dockerfile)" = 1 ]
[ "$(grep -Fxc '    image: postgres:18.7-trixie' compose.yaml)" = 2 ]
[ "$(grep -Fxc '    image: nginx:stable-alpine' compose.yaml)" = 1 ]
composer=$(resolve composer:2)
php=$(resolve php:8.5.13-fpm-bookworm)
postgres=$(resolve postgres:18.7-trixie)
nginx=$(resolve nginx:stable-alpine)
# All four registry lookups must succeed before either tracked file is changed.
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT HUP INT TERM
sed -e "s|^FROM composer:2 AS composer$|FROM $composer AS composer|" \
    -e "s|^FROM php:8.5.13-fpm-bookworm$|FROM $php|" Dockerfile > "$tmp/Dockerfile"
sed -e "s|^    image: postgres:18.7-trixie$|    image: $postgres|" \
    -e "s|^    image: nginx:stable-alpine$|    image: $nginx|" compose.yaml > "$tmp/compose.yaml"
[ "$(grep -c '@sha256:' "$tmp/Dockerfile")" = 2 ]
[ "$(grep -c '@sha256:' "$tmp/compose.yaml")" = 3 ]
cat "$tmp/Dockerfile" > Dockerfile
cat "$tmp/compose.yaml" > compose.yaml
printf '%s\n' "$composer" "$php" "$postgres" "$nginx"
echo 'Review and commit the pinned files only after local validation.'
