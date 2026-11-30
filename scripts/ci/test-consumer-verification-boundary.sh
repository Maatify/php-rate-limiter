#!/usr/bin/env bash
set -euo pipefail

package_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
source_checker="${1:-$package_root/scripts/ci/check-consumer-verification-boundary.sh}"

if [[ ! -f "$source_checker" ]]; then
    echo "Boundary checker not found: $source_checker" >&2
    exit 2
fi

real_grep="$(command -v grep)"
real_find="$(command -v find)"

if [[ -z "$real_grep" || -z "$real_find" ]]; then
    echo 'Required tools (grep, find) not found in PATH.' >&2
    exit 2
fi

work_root="$(mktemp -d "${TMPDIR:-/tmp}/maatify-cvb-regression.XXXXXX")"
trap 'rm -rf -- "$work_root"' EXIT

if command -v sha256sum >/dev/null 2>&1; then
    checker_sha256="$(sha256sum "$source_checker" | awk '{print $1}')"
else
    checker_sha256="$(shasum -a 256 "$source_checker" | awk '{print $1}')"
fi
checker_blob="$(git -C "$package_root" hash-object "$source_checker")"
echo "Testing checker: $source_checker"
echo "Checker git_blob=$checker_blob sha256=$checker_sha256"

passed=0
failed=0
total=0

setup_clean_fixture() {
    local case_dir="$1"
    mkdir -p "$case_dir/scripts/ci" "$case_dir/consumer-verification/src"
    cp "$source_checker" "$case_dir/scripts/ci/check-consumer-verification-boundary.sh"
    if ! cmp -s "$source_checker" "$case_dir/scripts/ci/check-consumer-verification-boundary.sh"; then
        echo "Checker byte-equality check failed for $case_dir" >&2
        return 1
    fi

    cat >"$case_dir/consumer-verification/composer.json.template" <<'EOF'
{
    "name": "maatify/consumer-verification-fixture",
    "require": {
        "maatify/php-rate-limiter": "@dev"
    }
}
EOF

    cat >"$case_dir/consumer-verification/verify.php" <<'EOF'
<?php
declare(strict_types=1);
// RateLimiterBuilder::fromFullCapabilityStore
// RedisFullCapabilityStore
EOF

    cat >"$case_dir/consumer-verification/src/ConsumerApp.php" <<'EOF'
<?php
declare(strict_types=1);
namespace ConsumerApp;
final class ConsumerApp {}
EOF
}

run_case() {
    local name="$1"
    local expected="$2"
    local setup_fn="$3"
    local fault_mode="${4:-none}"

    total=$((total + 1))
    local case_dir="$work_root/$name"
    local case_checker="$case_dir/scripts/ci/check-consumer-verification-boundary.sh"
    local fault_marker="$case_dir/fault-invoked.marker"
    local fault_bin="$case_dir/fault-bin"

    setup_clean_fixture "$case_dir"
    "$setup_fn" "$case_dir"

    local run_path="$PATH"
    if [[ "$fault_mode" != "none" ]]; then
        mkdir -p "$fault_bin"
        case "$fault_mode" in
            negative-grep-error)
                cat >"$fault_bin/grep" <<EOF
#!/usr/bin/env bash
if [[ "\${1:-}" == "-REn" ]]; then
    touch "$fault_marker"
    echo "injected grep scan error (negative)" >&2
    exit 2
fi
exec "$real_grep" "\$@"
EOF
                chmod +x "$fault_bin/grep"
                ;;
            positive-grep-error)
                cat >"$fault_bin/grep" <<EOF
#!/usr/bin/env bash
for arg in "\$@"; do
    if [[ "\$arg" == *"verify.php" ]]; then
        touch "$fault_marker"
        echo "injected grep scan error (positive)" >&2
        exit 2
    fi
done
exec "$real_grep" "\$@"
EOF
                chmod +x "$fault_bin/grep"
                ;;
            find-error)
                cat >"$fault_bin/find" <<EOF
#!/usr/bin/env bash
touch "$fault_marker"
echo "injected find error" >&2
exit 2
EOF
                chmod +x "$fault_bin/find"
                ;;
            *)
                echo "Unknown fault mode: $fault_mode" >&2
                exit 2
                ;;
        esac
        run_path="$fault_bin:$PATH"
    fi

    local rc=0
    local stderr_file="$case_dir/stderr.log"
    PATH="$run_path" bash "$case_checker" >/dev/null 2>"$stderr_file" || rc=$?

    local fault_ok=1
    if [[ "$fault_mode" != "none" && ! -f "$fault_marker" ]]; then
        fault_ok=0
    fi

    local case_ok=0
    if [[ "$expected" == "zero" ]]; then
        if (( rc == 0 && fault_ok == 1 )); then
            case_ok=1
        fi
    else
        if (( rc != 0 && fault_ok == 1 )); then
            case_ok=1
        fi
    fi

    if (( case_ok == 1 )); then
        passed=$((passed + 1))
        printf 'PASS  %-34s expected=%-7s exit=%d\n' "$name" "$expected" "$rc"
    else
        failed=$((failed + 1))
        printf 'FAIL  %-34s expected=%-7s exit=%d fault_ok=%d\n' "$name" "$expected" "$rc" "$fault_ok" >&2
    fi
}

case_noop() { :; }

case_internal_use_EvaluationPipeline() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\EvaluationPipeline;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_CircuitBreaker() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\CircuitBreaker;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_FailureModeResolver() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\FailureModeResolver;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_BudgetTracker() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\BudgetTracker;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_AntiEquilibriumGate() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\AntiEquilibriumGate;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_DecayCalculator() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\DecayCalculator;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_EphemeralBucket() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\EphemeralBucket;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_use_RateLimiterEngine() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Service\RateLimiterEngine;' >"$1/consumer-verification/src/Bad.php"; }
case_internal_new_branch() { printf '%s\n' '<?php' '$x = new EvaluationPipeline();' >"$1/consumer-verification/src/Bad.php"; }

case_require_src() { printf '%s\n' '<?php' 'require "src/Foo.php";' >"$1/consumer-verification/src/Bad.php"; }
case_require_once_src() { printf '%s\n' '<?php' 'require_once "src/Foo.php";' >"$1/consumer-verification/src/Bad.php"; }
case_include_src() { printf '%s\n' '<?php' 'include "src/Foo.php";' >"$1/consumer-verification/src/Bad.php"; }
case_include_once_src() { printf '%s\n' '<?php' 'include_once "src/Foo.php";' >"$1/consumer-verification/src/Bad.php"; }

case_test_namespace() { printf '%s\n' '<?php' 'use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;' >"$1/consumer-verification/src/Bad.php"; }
case_autoload_dev() { printf '%s\n' '{"autoload-dev": {"psr-4": {}}}' >"$1/consumer-verification/composer.json.template"; }
case_tests_support() { printf '%s\n' '<?php' '// tests/Support/Helper.php' >"$1/consumer-verification/src/Bad.php"; }

case_forbidden_inmemory_store() { touch "$1/consumer-verification/src/InMemoryScoreStore.php"; }
case_forbidden_correlation_store() { touch "$1/consumer-verification/src/FooCorrelationStore.php"; }

case_missing_src() { rm -rf -- "$1/consumer-verification/src"; }
case_missing_fixture_root() { rm -rf -- "$1/consumer-verification"; }
case_absent_builder_marker() {
    printf '%s\n' '<?php' '// RedisFullCapabilityStore' >"$1/consumer-verification/verify.php"
}
case_absent_redis_marker() {
    printf '%s\n' '<?php' '// RateLimiterBuilder::fromFullCapabilityStore' >"$1/consumer-verification/verify.php"
}
case_absent_verify_php() { rm -f -- "$1/consumer-verification/verify.php"; }

run_case 'clean'                              'zero'    case_noop
run_case 'internal-use-EvaluationPipeline'    'nonzero' case_internal_use_EvaluationPipeline
run_case 'internal-use-CircuitBreaker'        'nonzero' case_internal_use_CircuitBreaker
run_case 'internal-use-FailureModeResolver'   'nonzero' case_internal_use_FailureModeResolver
run_case 'internal-use-BudgetTracker'         'nonzero' case_internal_use_BudgetTracker
run_case 'internal-use-AntiEquilibriumGate'   'nonzero' case_internal_use_AntiEquilibriumGate
run_case 'internal-use-DecayCalculator'       'nonzero' case_internal_use_DecayCalculator
run_case 'internal-use-EphemeralBucket'       'nonzero' case_internal_use_EphemeralBucket
run_case 'internal-use-RateLimiterEngine'     'nonzero' case_internal_use_RateLimiterEngine
run_case 'internal-new-EvaluationPipeline'    'nonzero' case_internal_new_branch
run_case 'require-src'                        'nonzero' case_require_src
run_case 'require-once-src'                   'nonzero' case_require_once_src
run_case 'include-src'                        'nonzero' case_include_src
run_case 'include-once-src'                   'nonzero' case_include_once_src
run_case 'test-namespace'                     'nonzero' case_test_namespace
run_case 'autoload-dev'                       'nonzero' case_autoload_dev
run_case 'tests-support'                      'nonzero' case_tests_support
run_case 'forbidden-file-inmemory-store'      'nonzero' case_forbidden_inmemory_store
run_case 'forbidden-file-correlation-store'   'nonzero' case_forbidden_correlation_store
run_case 'missing-src'                        'nonzero' case_missing_src
run_case 'missing-fixture-root'               'nonzero' case_missing_fixture_root
run_case 'negative-grep-error'                'nonzero' case_noop 'negative-grep-error'
run_case 'find-error'                         'nonzero' case_noop 'find-error'
run_case 'absent-builder-marker'              'nonzero' case_absent_builder_marker
run_case 'absent-redis-marker'                'nonzero' case_absent_redis_marker
run_case 'absent-verify-php'                  'nonzero' case_absent_verify_php
run_case 'positive-grep-error'                'nonzero' case_noop 'positive-grep-error'

cleanup_status=0
rm -rf -- "$work_root" || cleanup_status=$?
trap - EXIT

echo "Summary: total=$total passed=$passed failed=$failed cleanup_status=$cleanup_status"
if (( failed != 0 || cleanup_status != 0 )); then
    exit 1
fi
