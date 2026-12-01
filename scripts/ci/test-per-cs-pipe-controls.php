<?php

declare(strict_types=1);

/**
 * Permanent positive/negative controls for PHP Coding Style 3.1 §5 pipe placement & indentation
 * across BOTH the composed CI command (php-cs-fixer + check-per-cs-31-delta.php) and the
 * standalone supplemental checker.
 */

$repoRoot = dirname(__DIR__, 2);
$fixtures = [
    'nonconforming_placement' => [
        'expect_pass' => false,
        'code' => "<?php\n\ndeclare(strict_types=1);\n\n\$result = \$source /* Normalize the value.\n    End of note. */ |> trim(...);\n",
    ],
    'conforming_placement' => [
        'expect_pass' => true,
        'code' => "<?php\n\ndeclare(strict_types=1);\n\n\$result = \$source /* Normalize the value.\n    End of note. */\n    |> trim(...);\n",
    ],
    'conforming_indent' => [
        'expect_pass' => true,
        'code' => "<?php\n\ndeclare(strict_types=1);\n\n\$result = \$provider\n    ->value()\n    |> trim(...);\n",
    ],
    'nonconforming_indent' => [
        'expect_pass' => false,
        'code' => "<?php\n\ndeclare(strict_types=1);\n\n\$result = \$provider\n    ->value()\n        |> trim(...);\n",
    ],
];

$tmpDir = sys_get_temp_dir() . '/per-cs-pipe-controls-' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0o700, true);

$failures = [];
try {
    foreach ($fixtures as $name => $spec) {
        $file = $tmpDir . '/' . $name . '.php';
        file_put_contents($file, $spec['code']);

        // 1. Standalone supplemental checker
        $deltaOut = [];
        $deltaRc = 0;
        exec('php ' . escapeshellarg($repoRoot . '/scripts/ci/check-per-cs-31-delta.php') . ' ' . escapeshellarg($file) . ' 2>&1', $deltaOut, $deltaRc);

        // 2. Composed CI command: php-cs-fixer --dry-run + check-per-cs-31-delta.php
        $fixerOut = [];
        $fixerRc = 0;
        exec(
            escapeshellarg($repoRoot . '/vendor/bin/php-cs-fixer')
            . ' fix --dry-run --diff --config='
            . escapeshellarg($repoRoot . '/.php-cs-fixer.dist.php')
            . ' ' . escapeshellarg($file) . ' 2>&1',
            $fixerOut,
            $fixerRc,
        );

        $composedPass = ($deltaRc === 0) && ($fixerRc === 0);
        if ($spec['expect_pass'] && !$composedPass) {
            $failures[] = "FAIL: {$name} expected PASS, got deltaRc={$deltaRc}, fixerRc={$fixerRc}\n" . implode("\n", $deltaOut);
        } elseif (!$spec['expect_pass'] && $deltaRc === 0) {
            $failures[] = "FAIL: {$name} expected REJECT by check-per-cs-31-delta.php, got rc=0";
        } else {
            echo "PASS: pipe fixture '{$name}' (expect_pass=" . ($spec['expect_pass'] ? 'true' : 'false') . ", deltaRc={$deltaRc}, fixerRc={$fixerRc})\n";
        }
    }
} finally {
    array_map('unlink', glob($tmpDir . '/*.php') ?: []);
    @rmdir($tmpDir);
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "All 4 PER-CS 3.1 §5 pipe controls passed.\n";
exit(0);
