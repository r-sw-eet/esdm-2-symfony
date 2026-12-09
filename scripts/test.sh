#!/usr/bin/env bash
# The tests on real stores, in the PHP of the generated apps. Needs Docker.
#   scripts/test.sh                      the core tier
#   scripts/test.sh --full               both tiers
#   scripts/test.sh --filter 'V.feel'    one test; every other argument goes to phpunit too
#   ESDM_IT_KEEP=1 keeps the stores for the next run; scripts/stores.sh down removes them
set -euo pipefail
cd "$(dirname "$0")/.."

export ESDM_IT_PREFIX="${ESDM_IT_PREFIX:-esdm-symfony-it}"
image="${ESDM_IT_PREFIX}-php"
tier=(--exclude-group full)
if [ "${1:-}" = --full ]; then
    tier=()
    shift
fi

docker build -q -t "$image" tests/docker >/dev/null
if [ -z "${ESDM_IT_KEEP:-}" ] || ! docker ps --format '{{.Names}}' | grep -qx "${ESDM_IT_PREFIX}-mongo-auth"; then
    scripts/stores.sh up >/dev/null
fi
eval "$(scripts/stores.sh env)"

tmp="$(mktemp -d)"
cleanup() {
    rm -rf "$tmp"
    [ -n "${ESDM_IT_KEEP:-}" ] || scripts/stores.sh down
}
trap cleanup EXIT

# The same paths inside and outside, so the family repository beside this one is found.
docker run --rm --init --network host --name "${ESDM_IT_PREFIX}-run-$$" \
    -u "$(id -u):$(id -g)" --group-add "$(stat -c %g /var/run/docker.sock)" --ulimit nofile=64000:64000 \
    -v "$(dirname "$PWD"):$(dirname "$PWD"):ro" -v "$PWD:$PWD" -v "$tmp:/tmp" -w "$PWD" \
    -v /var/run/docker.sock:/var/run/docker.sock -v "$(command -v docker):/usr/local/bin/docker:ro" \
    -v "$(docker info --format '{{range .ClientInfo.Plugins}}{{if eq .Name "compose"}}{{.Path}}{{end}}{{end}}'):/usr/libexec/docker/cli-plugins/docker-compose:ro" \
    -e HOME=/tmp -e ESDM_TEST_SEED -e ESDM_IT_PREFIX \
    -e ESDM_IT_POSTGRES_URL -e ESDM_IT_ESDB_URL -e ESDM_IT_ESDB_TOKEN -e ESDM_IT_MONGO_URL -e ESDM_IT_MONGO_AUTH_URL \
    --entrypoint php "$image" vendor/bin/phpunit --do-not-cache-result --colors=never "${tier[@]}" "$@"
