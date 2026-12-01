<?php

declare(strict_types=1);

/**
 * Qualifying CLI entrypoint for PHP runtime security verification.
 * Accepts zero override arguments so qualifying lanes cannot inject test inputs.
 */

require __DIR__ . '/lib-php-runtime-security.php';

if ($argc > 1) {
    fwrite(STDERR, "FAIL: Qualifying guard does not accept CLI overrides.\n");
    exit(2);
}

$repoRoot = dirname(__DIR__, 2);
$result = evaluatePhpRuntimeSecurity(
    PHP_VERSION,
    $repoRoot . '/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md',
    $repoRoot . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md',
    $repoRoot . '/scripts/ci/php-branch-security-evidence.json',
);

if (!$result['ok']) {
    fwrite(STDERR, $result['message'] . "\n");
    exit(1);
}

echo $result['message'] . "\n";
exit(0);
