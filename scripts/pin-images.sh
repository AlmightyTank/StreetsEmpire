#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
# Pins any unpinned base image in the Dockerfile. Never refreshes reviewed pins silently:
# to move to a newer build, remove its @sha256:... by hand first, then run this and review the diff.
refs=$(awk '/^FROM / && $2 !~ /@sha256:/ {print $2}' Dockerfile | sort -u)
[ -n "$refs" ] || { echo 'Every base image is already pinned; nothing to do.' >&2; exit 1; }
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT HUP INT TERM
cp Dockerfile "$tmp/Dockerfile"
# Every lookup must succeed before the tracked file is changed.
for ref in $refs; do
    printf '%s\n' "$ref" | grep -Eq '^[a-z0-9./-]+:[A-Za-z0-9._-]+$' || { echo "Unexpected image reference: $ref" >&2; exit 1; }
    digest=$(docker buildx imagetools inspect "$ref" | awk '$1 == "Digest:" {print $2; exit}')
    printf '%s\n' "$digest" | grep -Eq '^sha256:[0-9a-f]{64}$' || { echo "No digest for $ref" >&2; exit 1; }
    awk -v ref="$ref" -v pin="$ref@$digest" '$1 == "FROM" && $2 == ref {$2 = pin} {print}' "$tmp/Dockerfile" > "$tmp/next"
    mv "$tmp/next" "$tmp/Dockerfile"
    printf '%s\n' "$ref@$digest"
done
cat "$tmp/Dockerfile" > Dockerfile
echo 'Review and commit the Dockerfile only after local validation.'
