<?php

declare(strict_types=1);

/**
 * Qualifying CLI entrypoint that verifies and records the actual PHP interpreter.
 * Accepts no arguments, so a qualifying lane cannot substitute another version.
 */

require __DIR__ . '/lib-php-interpreter.php';

if ($argc > 1) {
    fwrite(STDERR, "FAIL: The interpreter check does not accept CLI arguments.\n");
    exit(2);
}

$result = evaluatePhpInterpreter(PHP_VERSION);
if (!$result['ok']) {
    fwrite(STDERR, $result['message'] . "\n");
    exit(1);
}

echo $result['message'] . ' sapi=' . PHP_SAPI . ' binary=' . PHP_BINARY . "\n";
exit(0);
