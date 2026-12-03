<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\PublishedArtifactVerifier;

$options = getopt('', [
    'qualification-evidence::',
    'rav-evidence::',
    'target::',
    'qualified-sha::',
    'package::',
    'composer-repository::',
    'output-json::',
    'format::',
    'keep-temp',
    'help',
]);

$qualificationEvidenceFile = $options['qualification-evidence'] ?? $options['rav-evidence'] ?? null;

$reportDestination = $options['output-json'] ?? null;

if (
    isset($options['help'])
    || ! is_string($qualificationEvidenceFile)
    || ! is_string($reportDestination)
    || trim($reportDestination) === ''
) {
    fwrite(STDOUT, <<<'HELP'
Usage: php scripts/release/verify-published-artifact.php --qualification-evidence=<evidence-path> --output-json=<report-path> [options]

Post-publication Published Artifact Verification (CI Workflow Standard §2.6, §2.7; Composer Package Standard §26).

Required arguments:
  --qualification-evidence=<f>    Path to machine-readable RAV qualification evidence JSON (alias: --rav-evidence)
  --output-json=<report-path>     MANDATORY durable machine-readable PAV report. It must be OUTSIDE the repository
                                  tree and must not already exist. PASS is reported only after the complete report
                                  is persisted and read back; any persistence failure is FAIL.

Options:
  --target=<version>              Expected target SemVer version (must match qualification evidence)
  --qualified-sha=<sha>           Expected qualified commit SHA (must match qualification evidence)
  --package=<name>                Package identity (default: maatify/php-rate-limiter)
  --composer-repository=<url>     Optional assertion only: MUST equal the approved channel bound in the
                                  qualification evidence, otherwise PAV FAILS (it never selects the channel)
  --format=<summary|json>         Console output format (default: summary)
  --keep-temp                     Retain temporary isolated consumer environment
  --help                          Show this help message

HELP);
    exit(isset($options['help']) ? 0 : 2);
}

$verifier = new PublishedArtifactVerifier();

// Preserve explicit empty/bare/duplicate assertions that getopt(::) either turns into false, drops on '=', or collapses.
/** @var list<string> $rawArgv */
$rawArgv = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], 'is_string')) : [];
$extractOptionalAssertion = static function (string $name) use ($options, $rawArgv): ?string {
    $prefix = '--' . $name;
    $rawMatches = [];
    foreach (array_slice($rawArgv, 1) as $arg) {
        if ($arg === $prefix || str_starts_with($arg, $prefix . '=')) {
            $rawMatches[] = str_starts_with($arg, $prefix . '=') ? substr($arg, strlen($prefix) + 1) : '';
        }
    }
    if ($rawMatches !== []) {
        if (count($rawMatches) > 1) {
            return '';
        }

        return $rawMatches[0];
    }
    if (array_key_exists($name, $options)) {
        return is_string($options[$name]) ? $options[$name] : '';
    }

    return null;
};

$verifyOptions = [
    'qualification_evidence_file' => $qualificationEvidenceFile,
    'package' => is_string($options['package'] ?? null) ? $options['package'] : PublishedArtifactVerifier::DEFAULT_PACKAGE_NAME,
    'target' => $extractOptionalAssertion('target'),
    'qualified_sha' => $extractOptionalAssertion('qualified-sha'),
    'composer_repository' => $extractOptionalAssertion('composer-repository'),
    'repo_path' => (string) realpath(__DIR__ . '/../..'),
    'keep_temp' => isset($options['keep-temp']),
];

$result = $verifier->verifyQualifying($verifyOptions, $reportDestination);

$format = is_string($options['format'] ?? null) ? strtolower($options['format']) : 'summary';

if ($format === 'json') {
    fwrite(STDOUT, (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit($result['status'] === 'PASS' ? 0 : 1);
}

fwrite(STDOUT, sprintf(
    "Published Artifact Verification for %s (target %s, qualified SHA %s):\n",
    $result['package_name'],
    $result['target_version'],
    $result['qualified_sha'],
));
fwrite(STDOUT, sprintf("  Observed installation mode: %s\n", $result['installation_mode']));
if ($result['fault_classification'] !== null) {
    fwrite(STDOUT, sprintf("  Fault classification: %s\n", $result['fault_classification']));
}
fwrite(STDOUT, sprintf("  Publication state disposition: %s\n", $result['publication_state_disposition']));
if ($result['installed_path'] !== '') {
    fwrite(STDOUT, sprintf("  Installed package path: %s\n", $result['installed_path']));
}
$audit = $result['composer_audit'];
$composerVersion = is_string($audit['composer_version'] ?? null) ? $audit['composer_version'] : 'UNKNOWN';
$effectiveRepo = is_string($audit['effective_repository'] ?? null) ? $audit['effective_repository'] : 'UNKNOWN';
fwrite(STDOUT, sprintf("  Composer version: %s\n", $composerVersion));
fwrite(STDOUT, sprintf("  Approved channel (qualification-bound): %s\n", $effectiveRepo));

foreach ($result['checks'] as $name => $check) {
    fwrite(STDOUT, sprintf("  [%s] %s: %s\n", $check['status'], $name, $check['message']));
}

if ($result['status'] === 'PASS') {
    fwrite(STDOUT, sprintf("  PAV report persisted: %s\n", $result['report_path'] ?? 'UNKNOWN'));
    fwrite(STDOUT, "\nOVERALL RESULT: PASS\n");
    exit(0);
}

fwrite(STDERR, "\nOVERALL RESULT: FAIL\n");
foreach ($result['failures'] as $failure) {
    fwrite(STDERR, sprintf("  - %s\n", $failure));
}
exit(1);
