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
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    else
        shasum -a 256 "$1" | awk '{print $1}'
    fi
}

ORIG_BACKUP="$(mktemp)"
cp composer.json "$ORIG_BACKUP"
ORIG_SHA256="$(hash_file composer.json)"

restore_composer_json() {
    local rc=$?
    if [[ -f "$ORIG_BACKUP" ]]; then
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
    fi
    return "$rc"
}
trap restore_composer_json EXIT

composer config --unset platform.php

EFFECTIVE_PLATFORM="$(composer config platform.php 2>/dev/null || true)"
if [[ -n "$EFFECTIVE_PLATFORM" ]]; then
    echo "FAIL: Effective composer config platform.php is still set to '$EFFECTIVE_PLATFORM' (global or env override detected)." >&2
    exit 1
fi
echo "Effective platform.php during resolution: <unset> (actual PHP $(php -r 'echo PHP_VERSION;'))"

composer update --no-interaction --prefer-dist --no-progress

restore_composer_json
trap - EXIT

composer dump-autoload --optimize --strict-psr
composer check-platform-reqs
echo "composer.lock sha256: $(hash_file composer.lock)"
composer show --no-ansi
