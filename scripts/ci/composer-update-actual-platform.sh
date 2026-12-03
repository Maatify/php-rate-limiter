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
    local digest=""
    if command -v sha256sum >/dev/null 2>&1; then
        digest="$(sha256sum "$1" | awk '{print $1}')"
    else
        digest="$(shasum -a 256 "$1" | awk '{print $1}')"
    fi
    if [[ ! "$digest" =~ ^[0-9a-fA-F]{64}$ ]]; then
        echo "FAIL: Unable to compute SHA-256 digest for '$1'." >&2
        return 1
    fi
    printf '%s\n' "$digest"
}

ORIG_BACKUP="$(mktemp)"
cp composer.json "$ORIG_BACKUP"
ORIG_SHA256="$(hash_file composer.json)"

restore_composer_json() {
    local rc=$?
    if [[ ! -f "$ORIG_BACKUP" ]]; then
        echo "FAIL: Backup file '$ORIG_BACKUP' is missing; cannot verify composer.json restoration." >&2
        if (( rc != 0 )); then
            return "$rc"
        fi
        exit 1
    fi
    if ! cp "$ORIG_BACKUP" composer.json; then
        echo "FAIL: Unable to restore composer.json from backup." >&2
        rm -f "$ORIG_BACKUP"
        exit 1
    fi
    local restored_sha256
    restored_sha256="$(hash_file composer.json)"
    rm -f "$ORIG_BACKUP"
    if [[ "$restored_sha256" != "$ORIG_SHA256" ]]; then
        echo "FAIL: Restored composer.json SHA-256 mismatch ($restored_sha256 != $ORIG_SHA256)." >&2
        exit 1
    fi
    return "$rc"
}
trap restore_composer_json EXIT

composer config --unset platform.php

bash "$(dirname "$0")/assert-effective-platform-unset.sh" "."

composer update --no-interaction --prefer-dist --no-progress

restore_composer_json
trap - EXIT

composer dump-autoload --optimize --strict-psr
composer check-platform-reqs
LOCK_SHA256="$(hash_file composer.lock)"
echo "composer.lock sha256: $LOCK_SHA256"
composer show --no-ansi
