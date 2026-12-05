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
run_token="$(od -An -tx1 -N16 /dev/urandom 2>/dev/null | tr -d ' \n' || true)"
if [[ -z "$run_token" ]]; then
    run_token="$(php -r 'echo bin2hex(random_bytes(16));')"
fi
owner_label="maatify.php32.run=${run_token}"
network="maatify-rl-php32-${suffix}"
redis_name="maatify-rl-php32-redis-${suffix}"
image="maatify-rl-php32:local"
network_created=0
network_attempted=0
redis_started=0
redis_attempted=0

# Distinguishes a confirmed absent resource (1) from an inspection that could
# not establish absence (2). Only resource-specific absence diagnostics for
# the named target confirm absence; unrelated errors fail closed.
probe_resource() {
    local kind="$1"
    local name="$2"
    local output=""
    local status=0
    output="$("$docker_bin" "$kind" inspect "$name" 2>&1)" || status=$?
    if (( status == 0 )); then
        return 0
    fi
    case "$kind" in
        container)
            case "$output" in
                *"No such container: ${name}"*|*"No such object: ${name}"*) return 1 ;;
                *) return 2 ;;
            esac
            ;;
        network)
            case "$output" in
                *"No such network: ${name}"*|*"network ${name} not found"*|*"No such object: ${name}"*) return 1 ;;
                *) return 2 ;;
            esac
            ;;
        *)
            return 2
            ;;
    esac
}

# Confirms whether an existing resource carries this invocation's ownership label:
# 0 = confirmed owned, 1 = confirmed not owned, 2 = ownership inspect failed.
resource_owned_by_run() {
    local kind="$1"
    local name="$2"
    local format='{{index .Labels "maatify.php32.run"}}'
    local actual=""
    local status=0
    if [[ "$kind" == "container" ]]; then
        format='{{index .Config.Labels "maatify.php32.run"}}'
    fi
    actual="$("$docker_bin" "$kind" inspect --format "$format" "$name" 2>/dev/null)" || status=$?
    if (( status != 0 )); then
        return 2
    fi
    if [[ -n "$run_token" && "$actual" == "$run_token" ]]; then
        return 0
    fi
    return 1
}

remove_resource() {
    local kind="$1"
    local name="$2"
    local status=0
    if [[ "$kind" == "container" ]]; then
        "$docker_bin" rm -f "$name" >/dev/null 2>&1 || status=$?
    else
        "$docker_bin" network rm "$name" >/dev/null 2>&1 || status=$?
    fi
    return "$status"
}

cleanup_resource() {
    local kind="$1"
    local name="$2"
    local created="$3"
    local attempted="$4"
    local label="$5"
    local probe_status=0
    local remove_status=0
    local ownership_status=0
    if (( created == 1 )); then
        remove_resource "$kind" "$name" || remove_status=$?
        if (( remove_status == 0 )); then
            return 0
        fi
        probe_resource "$kind" "$name" || probe_status=$?
        if (( probe_status == 1 )); then
            printf '32-bit Redis %s was already absent during cleanup.\n' "$label" >&2
            return 0
        fi
        printf '32-bit Redis %s cleanup failed with status %s.\n' "$label" "$remove_status" >&2
        return "$remove_status"
    fi
    if (( attempted == 1 )); then
        probe_resource "$kind" "$name" || probe_status=$?
        if (( probe_status == 0 )); then
            resource_owned_by_run "$kind" "$name" || ownership_status=$?
            if (( ownership_status == 1 )); then
                printf '32-bit Redis %s %s is not owned by this run; skipping cleanup.\n' "$label" "$name" >&2
                return 0
            fi
            if (( ownership_status != 0 )); then
                printf 'Unable to confirm ownership of 32-bit Redis %s %s; ownership inspect failed.\n' "$label" "$name" >&2
                return 1
            fi
            remove_resource "$kind" "$name" || remove_status=$?
            if (( remove_status == 0 )); then
                printf 'Removed the partially created 32-bit Redis %s.\n' "$label" >&2
                return 0
            fi
            probe_status=0
            probe_resource "$kind" "$name" || probe_status=$?
            if (( probe_status == 1 )); then
                printf '32-bit Redis %s was already absent during cleanup.\n' "$label" >&2
                return 0
            fi
            printf '32-bit Redis %s cleanup failed with status %s.\n' "$label" "$remove_status" >&2
            return "$remove_status"
        fi
        if (( probe_status == 1 )); then
            printf '32-bit Redis %s was confirmed absent; no %s cleanup needed.\n' "$label" "$label" >&2
            return 0
        fi
        printf 'Unable to confirm whether the 32-bit Redis %s exists; %s inspect failed.\n' "$label" "$label" >&2
        return 1
    fi
    printf '32-bit Redis %s creation was not attempted; no %s cleanup needed.\n' "$label" "$label" >&2
    return 0
}

cleanup() {
    local original_status=$?
    local cleanup_status=0
    local container_status=0
    local net_status=0
    cleanup_resource container "$redis_name" "$redis_started" "$redis_attempted" "container" || container_status=$?
    if (( container_status != 0 )); then
        cleanup_status=$container_status
    fi
    cleanup_resource network "$network" "$network_created" "$network_attempted" "network" || net_status=$?
    if (( net_status != 0 && cleanup_status == 0 )); then
        cleanup_status=$net_status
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
"$docker_bin" network create --label "$owner_label" "$network" >/dev/null || network_status=$?
if (( network_status != 0 )); then
    printf '32-bit Redis network creation failed with status %s.\n' "$network_status" >&2
    exit "$network_status"
fi
network_created=1
redis_status=0
redis_attempted=1
"$docker_bin" run -d --label "$owner_label" --name "$redis_name" --network "$network" redis:7.0.15-alpine redis-server --save "" --appendonly no >/dev/null || redis_status=$?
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
