#!/usr/bin/env bash
set -euo pipefail

# Verifies that effective Composer config has no platform.php override by
# requiring `composer config --list` to succeed (distinguishing an absent key
# from an operational/config inspection failure).

WORK_DIR="${1:-.}"

if ! CONFIG_LIST="$(composer config --list --no-interaction --no-plugins --working-dir="$WORK_DIR" 2>&1)"; then
    echo "FAIL: Effective Composer config inspection failed in '$WORK_DIR': $CONFIG_LIST" >&2
    exit 1
fi

if printf '%s\n' "$CONFIG_LIST" | grep -E '^\[platform\.php\]' >/dev/null 2>&1; then
    OVERRIDE_LINE="$(printf '%s\n' "$CONFIG_LIST" | grep -E '^\[platform\.php\]' | head -n1)"
    echo "FAIL: Effective Composer config override detected: $OVERRIDE_LINE" >&2
    exit 1
fi

echo "Effective platform.php verified unset via composer config --list (actual PHP $(php -r 'echo PHP_VERSION;'))."
