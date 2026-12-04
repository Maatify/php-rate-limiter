#!/usr/bin/env bash
# Runs PHPUnit on an actual 32-bit PHP (PHP_INT_SIZE === 4, linux/386) against an isolated Redis (#213).
# Usage: run-phpunit-32bit.sh [phpunit arguments...]
set -euo pipefail

package_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
docker_bin="${REDIS_INTEGRATION_DOCKER_BIN:-docker}"
if [[ ! -x "$docker_bin" && "$docker_bin" != */* ]]; then
    docker_bin="$(command -v -- "$docker_bin" || true)"
fi
if [[ -z "$docker_bin" || ! -x "$docker_bin" ]]; then
    echo 'Configured Docker binary is unavailable.' >&2
    exit 127
fi

suffix="${RANDOM}-${RANDOM}-$$"
network="maatify-rl-php32-${suffix}"
redis_name="maatify-rl-php32-redis-${suffix}"
image="maatify-rl-php32:local"
network_created=0
network_attempted=0
redis_started=0
redis_attempted=0

# Distinguishes a confirmed absent resource (1) from an inspection that could
# not establish absence (2). A failed create/start command alone cannot prove
# that the resource was never created.
probe_resource() {
    local kind="$1"
    local name="$2"
    local output=""
    local status=0
    output="$("$docker_bin" "$kind" inspect "$name" 2>&1)" || status=$?
    if (( status == 0 )); then
        return 0
    fi
    case "$output" in
        *'No such object'*|*'No such container'*|*'No such network'*|*'not found'*|*'does not exist'*) return 1 ;;
        *) return 2 ;;
    esac
}

cleanup() {
    local original_status=$?
    local cleanup_status=0
    local probe_status=0
    local remove_status=0
    local net_status=0
    if (( redis_started == 1 )); then
        if "$docker_bin" rm -f "$redis_name" >/dev/null 2>&1; then
            :
        else
            remove_status=$?
            cleanup_status=$remove_status
            printf '32-bit Redis container cleanup failed with status %s.\n' "$remove_status" >&2
        fi
    elif (( redis_attempted == 1 )); then
        if probe_resource container "$redis_name"; then
            probe_status=0
        else
            probe_status=$?
        fi
        if (( probe_status == 0 )); then
            if "$docker_bin" rm -f "$redis_name" >/dev/null 2>&1; then
                printf 'Removed the partially created 32-bit Redis container.\n' >&2
            else
                remove_status=$?
                cleanup_status=$remove_status
                printf '32-bit Redis container cleanup failed with status %s.\n' "$remove_status" >&2
            fi
        elif (( probe_status == 1 )); then
            printf '32-bit Redis container was confirmed absent; no container cleanup needed.\n' >&2
        else
            cleanup_status=1
            printf 'Unable to confirm whether the 32-bit Redis container exists; container inspect failed.\n' >&2
        fi
    else
        printf '32-bit Redis container creation was not attempted; no container cleanup needed.\n' >&2
    fi
    if (( network_created == 1 )); then
        if "$docker_bin" network rm "$network" >/dev/null 2>&1; then
            :
        else
            net_status=$?
            if (( cleanup_status == 0 )); then
                cleanup_status=$net_status
            fi
            printf '32-bit Redis network cleanup failed with status %s.\n' "$net_status" >&2
        fi
    elif (( network_attempted == 1 )); then
        if probe_resource network "$network"; then
            probe_status=0
        else
            probe_status=$?
        fi
        if (( probe_status == 0 )); then
            if "$docker_bin" network rm "$network" >/dev/null 2>&1; then
                printf 'Removed the partially created 32-bit Redis network.\n' >&2
            else
                net_status=$?
                if (( cleanup_status == 0 )); then
                    cleanup_status=$net_status
                fi
                printf '32-bit Redis network cleanup failed with status %s.\n' "$net_status" >&2
            fi
        elif (( probe_status == 1 )); then
            printf '32-bit Redis network was confirmed absent; no network cleanup needed.\n' >&2
        else
            cleanup_status=1
            printf 'Unable to confirm whether the 32-bit Redis network exists; network inspect failed.\n' >&2
        fi
    else
        printf '32-bit Redis network creation was not attempted; no network cleanup needed.\n' >&2
    fi
    if (( original_status != 0 )); then
        return "$original_status"
    fi
    return "$cleanup_status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

echo "Runner: ${ImageOS:-unknown} ${ImageVersion:-unknown}; $(uname -srm); $("$docker_bin" --version)"
"$docker_bin" build --progress=plain --platform linux/386 -t "$image" "$package_root/docker/php32"
network_status=0
network_attempted=1
"$docker_bin" network create "$network" >/dev/null || network_status=$?
if (( network_status != 0 )); then
    printf '32-bit Redis network creation failed with status %s.\n' "$network_status" >&2
    exit "$network_status"
fi
network_created=1
redis_status=0
redis_attempted=1
"$docker_bin" run -d --name "$redis_name" --network "$network" redis:7.0.15-alpine redis-server --save "" --appendonly no >/dev/null || redis_status=$?
if (( redis_status != 0 )); then
    printf '32-bit Redis container start failed with status %s.\n' "$redis_status" >&2
    exit "$redis_status"
fi
redis_started=1

ready_attempts="${REDIS_32BIT_READY_ATTEMPTS:-60}"
ready=0
for (( attempt = 1; attempt <= ready_attempts; attempt++ )); do
    if [[ "$("$docker_bin" exec "$redis_name" redis-cli ping 2>/dev/null || true)" == PONG ]]; then
        ready=1
        break
    fi
    sleep 0.5
done
if (( ready == 0 )); then
    echo "32-bit Redis container '$redis_name' failed to become ready after $ready_attempts attempts." >&2
    exit 1
fi

php_run=("$docker_bin" run --rm --platform linux/386 --network "$network" -v "$package_root:/app" -w /app
    -e REDIS_INTEGRATION_HOST="$redis_name" -e REDIS_INTEGRATION_PORT=6379 -e REDIS_INTEGRATION_SCRIPT_MODE="${REDIS_INTEGRATION_SCRIPT_MODE:-}" "$image")

"${php_run[@]}" php -r 'if (PHP_INT_SIZE !== 4) { fwrite(STDERR, "Not a 32-bit PHP build.\n"); exit(1); } echo "PHP ", PHP_VERSION, " PHP_INT_SIZE=", PHP_INT_SIZE, PHP_EOL;'
"${php_run[@]}" php /app/scripts/ci/check-php-runtime-security.php
"$docker_bin" exec "$redis_name" redis-server --version
"${php_run[@]}" php -d memory_limit=1G vendor/bin/phpunit "$@"
