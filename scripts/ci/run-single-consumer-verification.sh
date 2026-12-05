#!/usr/bin/env bash
set -euo pipefail

# Runs one clean consumer verification attempt into an already-prepared,
# already-isolated consumer root. This body MUST run as its own bash process
# (not a `{ }` brace group or `( )` subshell inside a caller that tests this
# script's exit status with `||`): bash suspends `errexit` for every command
# inside a compound command that is itself the tested operand of `||`/`&&`/
# `if`, so a caller that inlined this logic in such a construct would keep
# running past a failed `composer`/`php` step instead of stopping and
# reporting the real failure. A separate process has its own `errexit`
# behavior that the caller's `||` cannot reach into, so failures here abort
# immediately and this script's exit status is always the true result.

if (( $# != 4 )); then
    echo 'Usage: run-single-consumer-verification.sh run_number consumer_root fixture_root package_root' >&2
    exit 2
fi

run_number="$1"
consumer_root="$2"
fixture_root="$3"
package_root="$4"
# Canonical qualification always runs verify.php. The #173 reproducer is a
# historical diagnostic for the pre-DEC-033 fixed-window behaviour; it may only
# run when explicitly requested as a non-qualifying diagnostic and must never be
# reported as a clean/qualifying Consumer Verification Harness run.
verification_script="${CONSUMER_VERIFICATION_SCRIPT:-verify.php}"
run_disposition='qualifying'
case "$verification_script" in
    verify.php) ;;
    reproduce-cvh2-window.php)
        if [[ "${CONSUMER_VERIFICATION_HISTORICAL:-0}" != '1' ]]; then
            echo "FAIL: '$verification_script' is a historical diagnostic and is not a qualifying Consumer Verification Harness script." >&2
            echo 'Set CONSUMER_VERIFICATION_HISTORICAL=1 only to run the non-qualifying historical diagnostic.' >&2
            exit 1
        fi
        run_disposition='NON-QUALIFYING historical diagnostic'
        ;;
    *)
        echo "FAIL: Unsupported CONSUMER_VERIFICATION_SCRIPT '$verification_script'." >&2
        exit 1
        ;;
esac

echo "Consumer Verification Harness $run_disposition run #$run_number starting at $(date -u +%FT%TZ)"

cp -R "$fixture_root/." "$consumer_root/"
sed "s|__PACKAGE_ROOT__|$package_root|g" \
    "$consumer_root/composer.json.template" > "$consumer_root/composer.json"

bash "$package_root/scripts/ci/run-with-redis-service.sh" bash -euo pipefail -c '
    cd "$1"
    echo "Consumer Verification Harness $5 run #$2"
    # The external fixture intentionally accepts any detached development ref from its path repository.
    php -v
    composer --version
    bash "$4/scripts/ci/assert-effective-platform-unset.sh" "."
    composer validate --strict --no-check-all
    composer update --no-interaction --prefer-dist --no-progress
    composer dump-autoload --optimize --strict-psr
    composer check-platform-reqs
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum composer.lock
    else
        shasum -a 256 composer.lock
    fi
    composer show maatify/php-rate-limiter
    php "$3"
' _ "$consumer_root" "$run_number" "$verification_script" "$package_root" "$run_disposition"

echo "Consumer Verification Harness $run_disposition run #$run_number finished at $(date -u +%FT%TZ)"
