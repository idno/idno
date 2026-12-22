#!/usr/bin/env bash
# Runs the file store's test against a real S3-compatible service (composer test:s3).
#
#   s3.sh              Tests/Storage/S3ServiceTest: files stored, read, streamed (a few megabytes, never held in
#                      memory), deleted and given metadata on an S3-compatible service, reached by `aws_endpoint` with path-style
#                      addressing, the site's default of sending no ACL, and the file unreadable without credentials
#
# Everything runs in Docker: an S3 service container and a PHP 8.4 container, built from Tests/rig/mail.Dockerfile
# (PHP 8.4 and the extensions composer.json requires) around a COPY of this checkout, never the checkout itself.
# No port is published on the host: the containers share a network of their own. The service's login is a throwaway
# one made for the run and given to the PHP container only. The PHP container runs Tests/rig/s3-container.sh on the
# test rig in its SQLite mode. A run in which the test was skipped fails. The copy leaves out .git, vendor/,
# var/cache, the whole configuration/ directory, .env and SQLite database files, so no local configuration or
# secret is baked into the image. Whatever the outcome, the containers (with their volumes) and the network this
# script started are removed. The image (idno-s3:local) is kept as a build cache; when a build replaces it, the
# previous image is removed.
set -euo pipefail

RIG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$RIG_DIR/../.." && pwd -P)"
if [ "$#" -ne 0 ]; then
    echo "Usage: $0" >&2
    exit 2
fi

IMAGE=idno-s3:local
# The service under test: the image and the command that serves a directory on port 9000 with the root login the
# environment gives (swap these two lines, the readiness check in s3-container.sh and nothing else, to test another).
# Versity S3 Gateway (https://github.com/versity/versitygw), its POSIX backend, which refuses unsigned requests.
SERVICE_IMAGE=versity/versitygw:v1.12.0
SERVICE_COMMAND=(--port :9000 posix /data)
NAME="idno-s3-$$-$RANDOM"
NETWORK="$NAME"
SERVICE="$NAME-service"
PHP_CONTAINER="$NAME-php"
STAGE="$(mktemp -d "${TMPDIR:-/tmp}/idno-s3.XXXXXX")"
# The service's login: made for this run, known to the two containers it starts and nothing else.
S3_KEY="idno$(openssl rand -hex 6)"
S3_SECRET="$(openssl rand -hex 16)"

# Removes what this run started: its containers (with their anonymous volumes) and its network, all named after
# this run, so nothing else is touched. It runs on every exit, an interrupted one included.
cleanup() {
    local status=$?
    docker rm -f -v "$PHP_CONTAINER" "$SERVICE" >/dev/null 2>&1 || true
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    if [ -n "$(docker ps -aq --filter "name=^$NAME-")" ] || [ -n "$(docker network ls -q --filter "name=^$NETWORK\$")" ]; then
        echo "Warning: could not remove everything named $NAME (docker ps -a, docker network ls)." >&2
    fi
    rm -rf "$STAGE"
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

if ! docker info >/dev/null 2>&1; then
    echo "Docker is not running: the S3 service test needs it." >&2
    exit 1
fi

echo "Copying the checkout..."
mkdir -p "$STAGE/app"
tar -C "$ROOT" \
    --exclude=./.git --exclude=./vendor --exclude=./var/cache --exclude=./configuration --exclude=./.env \
    --exclude='./data/*.sqlite*' --exclude=./Tests/rig/.mode --exclude=./Tests/rig/.server.pid \
    --exclude=./Tests/rig/.server.log --exclude=./node_modules --exclude=./frontend/node_modules \
    --exclude=./.superpowers --exclude=./.claude \
    -cf - . | tar -C "$STAGE/app" -xf -

echo "Building $IMAGE..."
PREVIOUS="$(docker image inspect -f '{{.Id}}' "$IMAGE" 2>/dev/null || true)"
docker build --quiet -t "$IMAGE" -f "$RIG_DIR/mail.Dockerfile" "$STAGE" >/dev/null
CURRENT="$(docker image inspect -f '{{.Id}}' "$IMAGE")"
if [ -n "$PREVIOUS" ] && [ "$PREVIOUS" != "$CURRENT" ]; then
    docker image rm "$PREVIOUS" >/dev/null 2>&1 || true
fi

docker network create "$NETWORK" >/dev/null

docker run -d --name "$SERVICE" --network "$NETWORK" --network-alias s3service -v /data \
    -e ROOT_ACCESS_KEY_ID="$S3_KEY" -e ROOT_SECRET_ACCESS_KEY="$S3_SECRET" \
    "$SERVICE_IMAGE" "${SERVICE_COMMAND[@]}" >/dev/null

# The PHP container waits for the service itself (Tests/rig/s3-container.sh), so the wait is the same wherever this runs.
docker create --name "$PHP_CONTAINER" --network "$NETWORK" \
    -e IDNO_TEST_S3_ENDPOINT="http://s3service:9000" \
    -e IDNO_TEST_S3_KEY="$S3_KEY" \
    -e IDNO_TEST_S3_SECRET="$S3_SECRET" \
    "$IMAGE" bash Tests/rig/s3-container.sh >/dev/null
docker start -a "$PHP_CONTAINER" &
wait "$!"
