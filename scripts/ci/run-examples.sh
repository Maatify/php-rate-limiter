#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

offline_examples=(
    'examples/admission-hardening.php'
    'examples/infrastructure-failure.php'
)

live_examples=(
    'examples/basic-rate-limit.php'
    'examples/simple-fixed-window.php'
    'examples/operational-read.php'
    'examples/admission-hardening.php'
)

# Verify every standalone example file under examples/ is explicitly scheduled.
while IFS= read -r -d '' found; do
    rel="${found#./}"
    matched=0
    for scheduled in "${offline_examples[@]}" "${live_examples[@]}"; do
        if [[ "$rel" == "$scheduled" ]]; then
            matched=1
            break
        fi
    done
    if [[ "$matched" -eq 0 ]]; then
        printf 'Unscheduled standalone example found: %s\n' "$rel" >&2
        exit 1
    fi
done < <(find examples -type f -name '*.php' -print0)

echo '=== Offline synthetic standalone examples ==='
for example in "${offline_examples[@]}"; do
    echo "Running offline: $example"
    if [[ "$example" == 'examples/admission-hardening.php' ]]; then
        # Prove default offline execution ignores ambient Redis env vars (no Redis I/O without --live).
        output="$(REDIS_INTEGRATION_HOST=127.0.0.1 REDIS_INTEGRATION_PORT=1 php "$example")"
    else
        output="$(env -u REDIS_INTEGRATION_HOST -u REDIS_INTEGRATION_PORT php "$example")"
    fi
    printf '%s\n' "$output"
    if [[ "$example" == 'examples/admission-hardening.php' ]] && ! grep -q '"mode": "offline-codec-and-config"' <<<"$output"; then
        echo "Expected offline mode marker from $example." >&2
        exit 1
    fi
    if [[ "$example" == 'examples/infrastructure-failure.php' ]] && ! grep -q '"mode": "offline-deterministic-fault-injection"' <<<"$output"; then
        echo "Expected offline fault-injection mode marker from $example." >&2
        exit 1
    fi
done

echo 'Checking fail-closed live mode when prerequisites are missing: examples/admission-hardening.php --live'
if env -u REDIS_INTEGRATION_HOST -u REDIS_INTEGRATION_PORT php examples/admission-hardening.php --live >/dev/null 2>&1; then
    echo 'Expected examples/admission-hardening.php --live to fail closed without Redis prerequisites.' >&2
    exit 1
fi

echo '=== Live disposable-Redis standalone examples ==='
bash "$root/scripts/ci/run-with-redis-service.sh" bash -euo pipefail -c '
    for example in "$@"; do
        echo "Running live (disposable Redis): $example"
        if [[ "$example" == "examples/admission-hardening.php" ]]; then
            output="$(php "$example" --live)"
        else
            output="$(php "$example")"
        fi
        printf "%s\n" "$output"
        if ! grep -q "\"mode\": \"live-redis-official-composition\"" <<<"$output"; then
            echo "Expected live-redis-official-composition mode marker from $example." >&2
            exit 1
        fi
    done
' _ "${live_examples[@]}"

echo 'Standalone PHP examples passed offline and live disposable-Redis smoke execution.'
