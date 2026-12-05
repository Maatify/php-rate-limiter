#!/usr/bin/env bash
set -euo pipefail

script_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
bash "$script_root/check-redis-lifecycle-status.sh"

if [[ -n "${REDIS_INTEGRATION_TEST_STATUS+x}" ]]; then
    echo 'FAIL: REDIS_INTEGRATION_TEST_STATUS override is prohibited in run-phpunit-with-redis.sh.' >&2
    exit 1
fi

command=(vendor/bin/phpunit "$@")

exec "$script_root/run-with-redis-service.sh" "${command[@]}"
