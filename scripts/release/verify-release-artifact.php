<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceWriter;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseArtifactVerifier;

$options = getopt('', [
    'mode::',
    'target:',
    'candidate-sha:',
    'semantic-review-file::',
    'semantic-review-record::',
    'repo-path::',
    'delivery-policy::',
    'source-only-decision-id::',
    'source-only-decision-file::',
    'source-only-commit::',
    'reviewed-archives-dir::',
    'output-evidence::',
    'output-json::',
    'format::',
    'help',
]);

$mode = isset($options['mode']) ? strtolower(trim((string) $options['mode'])) : 'qualify';
$semanticReviewFile = $options['semantic-review-file'] ?? $options['semantic-review-record'] ?? null;
$reviewedArchivesDir = $options['reviewed-archives-dir'] ?? null;
$evidenceDestination = $options['output-evidence'] ?? null;
$needsSemantic = $mode !== 'collect';

if (
    isset($options['help'])
    || ! in_array($mode, ['collect', 'qualify'], true)
    || ! isset($options['target'], $options['candidate-sha'])
    || ($needsSemantic && (! is_string($semanticReviewFile) || ! is_string($reviewedArchivesDir) || trim($reviewedArchivesDir) === ''))
    || ! is_string($evidenceDestination)
    || trim($evidenceDestination) === ''
) {
    fwrite(STDOUT, <<<'HELP'
Usage:
  Collect (pre-acceptance):
    php scripts/release/verify-release-artifact.php --mode=collect --target=<SemVer> --candidate-sha=<SHA> --output-evidence=<bundle-dir>/mechanical.json [options]
  Qualify (post-Lead-acceptance):
    php scripts/release/verify-release-artifact.php --target=<SemVer> --candidate-sha=<SHA> --semantic-review-file=<path> --reviewed-archives-dir=<dir> --output-evidence=<evidence-path> [options]

Pre-publication Release Artifact Verification (CI Workflow Standard §2.5, §2.7; Composer Package Standard §26).

Required arguments:
  --target=<version>              Exact target SemVer version (e.g. 1.0.0-rc.3)
  --candidate-sha=<sha>           Exact candidate commit SHA (40 hex characters)
  --semantic-review-file=<f>      Path to canonical semantic review evidence JSON file (required in qualify mode;
                                  must bind package_name, target, candidate_sha, candidate_tree_sha, work_record_ref,
                                  collection_sha256, reviewed_files, and reviewed_archives)
  --output-evidence=<evidence-path>
                                  MANDATORY durable destination outside the candidate repository (must not already exist).
                                  In collect mode, must end with /mechanical.json; retains mechanical.json +
                                  git-candidate.tar + composer-candidate.tar in <bundle-dir> and reports INSPECTION_ONLY (never PASS).

Options:
  --mode=<collect|qualify>        Execution mode (default: qualify)
  --reviewed-archives-dir=<dir>   Directory containing retained mechanical.json, git-candidate.tar, and composer-candidate.tar (required in qualify mode)
  --repo-path=<path>              Repository root path (default: current directory)
  --delivery-policy=<mode>        Intended delivery policy (dist or source-only, default: dist)
  --source-only-decision-id=<id>  Decision ID when delivery policy is source-only (e.g. DEC-019)
  --source-only-decision-file=<f> Path to source-only Decision Record file
  --source-only-commit=<sha>      Immutable 40-hex commit of the source-only Decision Record
  --output-json=<path>            Optional verification report JSON (also outside the repository; never overwritten)
  --format=<summary|json>         Console output format (default: summary)
  --help                          Show this help message

HELP);
    exit(isset($options['help']) ? 0 : 2);
}

$verifier = new ReleaseArtifactVerifier();

$verifyOptions = [
    'target' => (string) $options['target'],
    'candidate_sha' => (string) $options['candidate-sha'],
    'repo_path' => isset($options['repo-path']) ? (string) $options['repo-path'] : (string) realpath(__DIR__ . '/../..'),
    'semantic_review_file' => is_string($semanticReviewFile) ? $semanticReviewFile : null,
    'delivery_policy' => isset($options['delivery-policy']) ? (string) $options['delivery-policy'] : 'dist',
    'source_only_decision_id' => isset($options['source-only-decision-id']) ? (string) $options['source-only-decision-id'] : null,
    'source_only_decision_file' => isset($options['source-only-decision-file']) ? (string) $options['source-only-decision-file'] : null,
    'source_only_commit' => isset($options['source-only-commit']) ? (string) $options['source-only-commit'] : null,
    'reviewed_archives_dir' => isset($options['reviewed-archives-dir']) ? (string) $options['reviewed-archives-dir'] : null,
    'is_qualifying' => $mode === 'qualify',
];

$repoRoot = (string) $verifyOptions['repo_path'];
$writer = new EvidenceWriter();

// The optional report destination is validated BEFORE verification so a bad path can never
// leave valid evidence behind next to a failed command.
if (isset($options['output-json'])) {
    $reportDestination = is_string($options['output-json'])
        ? $writer->resolveDestination($options['output-json'], $repoRoot)
        : ['status' => 'FAIL', 'message' => '--output-json requires a path.'];
    if ($reportDestination['status'] === 'FAIL') {
        fwrite(STDERR, $reportDestination['message'] . "\n");
        exit(2);
    }
}

if ($mode === 'collect') {
    $collectDest = $writer->resolveDestination($evidenceDestination, $repoRoot);
    if ($collectDest['status'] === 'FAIL') {
        fwrite(STDERR, $collectDest['message'] . "\n");
        exit(2);
    }
    if (basename((string) $collectDest['path']) !== 'mechanical.json') {
        fwrite(STDERR, "In collect mode, --output-evidence must end with /mechanical.json so the retained bundle matches --reviewed-archives-dir.\n");
        exit(2);
    }
    $bundleDir = dirname((string) $collectDest['path']);
    $verifyOptions['retain_artifacts_dir'] = $bundleDir;
    $result = $verifier->verify($verifyOptions);
    $write = $writer->write($evidenceDestination, $result, $repoRoot);
    if ($write['status'] === 'FAIL') {
        $retainedCreated = $result['checks']['candidate_archive_export']['details']['retained_created'] ?? false;
        if ($retainedCreated === true) {
            @unlink($bundleDir . '/git-candidate.tar');
            @unlink($bundleDir . '/composer-candidate.tar');
        }
        fwrite(STDERR, $write['message'] . "\n");
        exit(1);
    }
    $result['evidence_path'] = $write['path'];
} else {
    $result = $verifier->verifyQualifying($verifyOptions, $evidenceDestination);
}

if (isset($options['output-json']) && is_string($options['output-json'])) {
    $reportWrite = (new EvidenceWriter())->write($options['output-json'], $result, $repoRoot);
    if ($reportWrite['status'] === 'FAIL') {
        $result['status'] = 'FAIL';
        $result['failures'][] = $reportWrite['message'];
    }
}

$format = isset($options['format']) ? strtolower((string) $options['format']) : 'summary';

if ($format === 'json') {
    fwrite(STDOUT, (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    if ($mode === 'collect') {
        $mechanicalFailures = array_filter(
            $result['checks'],
            static fn(array $c, string $k): bool => $k !== 'semantic_review' && $c['status'] === 'FAIL',
            ARRAY_FILTER_USE_BOTH,
        );
        exit($mechanicalFailures === [] ? 0 : 1);
    }
    exit($result['status'] === 'PASS' ? 0 : 1);
}

fwrite(STDOUT, sprintf(
    "Release Artifact Verification for %s (target %s, candidate SHA %s):\n",
    $result['package_name'],
    $result['target_version'],
    $result['candidate_sha'],
));
if ($result['candidate_tree_sha'] !== '') {
    fwrite(STDOUT, sprintf("  Candidate tree SHA: %s\n", $result['candidate_tree_sha']));
}
fwrite(STDOUT, sprintf("  Delivery policy: %s\n", $result['delivery_policy']));

foreach ($result['checks'] as $name => $check) {
    fwrite(STDOUT, sprintf("  [%s] %s: %s\n", $check['status'], $name, $check['message']));
}
if (isset($result['rp_obligations']) && is_array($result['rp_obligations'])) {
    fwrite(STDOUT, sprintf("  RP obligations mapped: %d\n", count($result['rp_obligations'])));
}

if ($result['status'] === 'INSPECTION_ONLY') {
    fwrite(STDOUT, sprintf("  Mechanical evidence persisted: %s\n", $result['evidence_path'] ?? 'UNKNOWN'));
    fwrite(STDOUT, "\nOVERALL RESULT: INSPECTION_ONLY (pre-acceptance collection only; not qualified)\n");
    $mechanicalFailures = array_filter(
        $result['checks'],
        static fn(array $c, string $k): bool => $k !== 'semantic_review' && $c['status'] === 'FAIL',
        ARRAY_FILTER_USE_BOTH,
    );
    exit($mechanicalFailures === [] ? 0 : 1);
}

if ($result['status'] === 'PASS') {
    fwrite(STDOUT, sprintf("  Qualification evidence persisted: %s\n", $result['evidence_path'] ?? 'UNKNOWN'));
    fwrite(STDOUT, "\nOVERALL RESULT: PASS\n");
    exit(0);
}

fwrite(STDERR, "\nOVERALL RESULT: FAIL\n");
foreach ($result['failures'] as $failure) {
    fwrite(STDERR, sprintf("  - %s\n", $failure));
}
exit(1);
