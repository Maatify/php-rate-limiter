<?php

declare(strict_types=1);

/**
 * Qualifying CLI entrypoint for offline Composer PHP technical boundary verification.
 */

require __DIR__ . '/lib-composer-php-boundary.php';

if ($argc > 1) {
    fwrite(STDERR, "FAIL: Qualifying boundary checker does not accept CLI arguments.\n");
    exit(2);
}

$repoRoot = dirname(__DIR__, 2);
$result = runComposerPhpBoundaryCheck($repoRoot . '/composer.json');

foreach ($result['results'] as $line) {
    echo $line . "\n";
}

if (!$result['ok']) {
    foreach ($result['errors'] as $err) {
        fwrite(STDERR, $err . "\n");
    }
    exit(1);
}

echo "Composer technical boundary verification PASS (^8.4 accepted across 8.4.0..8.99.0; 7.4/8.3/9.x rejected).\n";
exit(0);
