#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
fixture="$root/consumer-verification"

if [[ ! -d "$fixture" ]]; then
    echo "Consumer verification boundary check failed: missing fixture root directory: $fixture" >&2
    exit 1
fi
if [[ ! -d "$fixture/src" ]]; then
    echo "Consumer verification boundary check failed: missing fixture src directory: $fixture/src" >&2
    exit 1
fi
if [[ ! -f "$fixture/verify.php" || ! -r "$fixture/verify.php" ]]; then
    echo "Consumer verification boundary check failed: missing or unreadable verify.php: $fixture/verify.php" >&2
    exit 1
fi

assert_absent_pattern() {
    local rule_name="$1"
    local pattern="$2"
    local rc=0
    local output=""

    output="$(grep -REn "$pattern" "$fixture" 2>&1)" || rc=$?
    if (( rc == 1 )); then
        return 0
    fi
    if (( rc == 0 )); then
        echo "Consumer verification boundary violation ($rule_name):" >&2
        echo "$output" >&2
        exit 1
    fi

    echo "Consumer verification boundary scan error ($rule_name, grep exit=$rc):" >&2
    if [[ -n "$output" ]]; then
        echo "$output" >&2
    fi
    exit 1
}

assert_absent_forbidden_store_files() {
    local find_rc=0
    local found_files=""

    found_files="$(find "$fixture/src" -type f \( -name 'InMemory*Store.php' -o -name '*CorrelationStore.php' \))" || find_rc=$?
    if (( find_rc != 0 )); then
        echo "Consumer verification boundary discovery error (forbidden store files scan, find exit=$find_rc)" >&2
        exit 1
    fi
    if [[ -n "$found_files" ]]; then
        echo "Consumer verification boundary violation (forbidden store files):" >&2
        echo "$found_files" >&2
        exit 1
    fi
}

assert_present_marker() {
    local marker="$1"
    local rc=0

    grep -E "$marker" "$fixture/verify.php" >/dev/null || rc=$?
    if (( rc == 0 )); then
        return 0
    fi
    if (( rc == 1 )); then
        echo "Consumer verification boundary violation (missing required verify.php marker: $marker)" >&2
        exit 1
    fi

    echo "Consumer verification boundary scan error (verify.php marker '$marker', grep exit=$rc)" >&2
    exit 1
}

for forbidden in EvaluationPipeline CircuitBreaker FailureModeResolver BudgetTracker AntiEquilibriumGate DecayCalculator EphemeralBucket RateLimiterEngine; do
    assert_absent_pattern "internal class $forbidden" "(use .*${forbidden}|new[[:space:]]+.*${forbidden})"
done

assert_absent_forbidden_store_files

assert_absent_pattern \
    'forbidden autoload/test/src-include reference' \
    "autoload-dev|tests/Support|Maatify\\\\RateLimiter\\\\Tests|(^|[[:space:];])(require|include)(_once)?[[:space:]].*src/"

assert_present_marker 'RateLimiterBuilder::fromFullCapabilityStore'
assert_present_marker 'RedisFullCapabilityStore'
