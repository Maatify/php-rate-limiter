#!/usr/bin/env bash
set -euo pipefail

# Resolves latest compatible dependencies against the effective actual PHP platform
# without persisting a modified composer.json (CI_WORKFLOW_STANDARD.md §6,
# COMPOSER_PACKAGE_STANDARD.md §23.3).
#
# composer.json keeps config.platform.php=8.4.0 for lowest-supported resolution.
# Unsetting it ephemerally for resolution and restoring composer.json before
# check-platform-reqs ensures both dependency selection and installed platform
# verification reflect the real PHP interpreter.

php -v
composer --version
composer config --unset platform.php
trap 'git checkout -- composer.json >/dev/null 2>&1 || true' EXIT
composer update --no-interaction --prefer-dist --no-progress
git checkout -- composer.json
trap - EXIT
composer dump-autoload --optimize --strict-psr
composer check-platform-reqs
composer show --no-ansi
