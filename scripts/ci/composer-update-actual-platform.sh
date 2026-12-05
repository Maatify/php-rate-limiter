#!/usr/bin/env bash
set -euo pipefail

# Resolves latest compatible dependencies against the effective actual PHP platform
# without persisting a modified composer.json (CI_WORKFLOW_STANDARD.md §6,
# COMPOSER_PACKAGE_STANDARD.md §23.3).
#
# Preserves original composer.json bytes in a temporary backup and fails loudly
# if restoration or SHA-256 verification fails (never uses `git checkout --`).

php -v
composer --version

hash_file() {
    local file="$1"
    local output=""
    local status=0
    if command -v sha256sum >/dev/null 2>&1; then
        output="$(sha256sum "$file")" || status=$?
    else
        output="$(shasum -a 256 "$file")" || status=$?
    fi
    if (( status != 0 )); then
        echo "FAIL: Unable to compute SHA-256 digest for '$file' (status $status)." >&2
        return 1
    fi
    local digest="${output%% *}"
    if [[ ! "$digest" =~ ^[0-9a-fA-F]{64}$ ]]; then
        echo "FAIL: SHA-256 tool returned a malformed digest for '$file'." >&2
        return 1
    fi
    printf '%s\n' "$digest"
}

if ! ORIG_BACKUP="$(mktemp "${TMPDIR:-/tmp}/maatify-composer-json.XXXXXX")"; then
    echo 'FAIL: Unable to create a temporary composer.json backup path.' >&2
    exit 1
fi
if ! cp composer.json "$ORIG_BACKUP"; then
    echo "FAIL: Unable to create the composer.json backup '$ORIG_BACKUP'." >&2
    rm -f "$ORIG_BACKUP"
    exit 1
fi
if ! ORIG_SHA256="$(hash_file composer.json)"; then
    rm -f "$ORIG_BACKUP"
    exit 1
fi

restore_composer_json() {
    local rc=$?
    local restore_failed=0
    if [[ ! -f "$ORIG_BACKUP" ]]; then
        echo "FAIL: Backup file '$ORIG_BACKUP' is missing; cannot verify composer.json restoration." >&2
        restore_failed=1
    elif ! cp "$ORIG_BACKUP" composer.json; then
        echo "FAIL: Unable to restore composer.json from backup; the backup was retained at '$ORIG_BACKUP'." >&2
        restore_failed=1
    else
        local restored_sha256=""
        if ! restored_sha256="$(hash_file composer.json)"; then
            echo "FAIL: Unable to verify the restored composer.json; the backup was retained at '$ORIG_BACKUP'." >&2
            restore_failed=1
        elif [[ "$restored_sha256" != "$ORIG_SHA256" ]]; then
            echo "FAIL: Restored composer.json SHA-256 mismatch ($restored_sha256 != $ORIG_SHA256); the backup was retained at '$ORIG_BACKUP'." >&2
            restore_failed=1
        fi
    fi
    if (( restore_failed == 1 )); then
        if (( rc != 0 )); then
            return "$rc"
        fi
        return 1
    fi
    local remove_status=0
    rm -f "$ORIG_BACKUP" || remove_status=$?
    if (( remove_status != 0 )); then
        echo "FAIL: Unable to remove the composer.json backup '$ORIG_BACKUP'; it was retained (status $remove_status)." >&2
        if (( rc != 0 )); then
            return "$rc"
        fi
        return 1
    fi
    return "$rc"
}
trap restore_composer_json EXIT

composer config --unset platform.php

bash "$(dirname "$0")/assert-effective-platform-unset.sh" "."

composer update --no-interaction --prefer-dist --no-progress

restore_status=0
restore_composer_json || restore_status=$?
trap - EXIT
if (( restore_status != 0 )); then
    exit "$restore_status"
fi

composer dump-autoload --optimize --strict-psr
composer check-platform-reqs
if ! LOCK_SHA256="$(hash_file composer.lock)"; then
    exit 1
fi
echo "composer.lock sha256: $LOCK_SHA256"
composer show --no-ansi
