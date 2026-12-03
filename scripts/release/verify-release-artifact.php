<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceWriter;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseArtifactVerifier;

/**
 * @param array<string, mixed> $options
 * @param resource $stdout
 * @param resource $stderr
 */
function runReleaseArtifactCli(array $options, ?EvidenceWriter $reportWriter = null, mixed $stdout = STDOUT, mixed $stderr = STDERR): int
{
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
        fwrite($stdout, <<<'HELP'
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
  --repo-path=<path>              Repository root path (default: repository root resolved relative to this script)
  --delivery-policy=<mode>        Intended delivery policy (dist or source-only, default: dist)
  --source-only-decision-id=<id>  Decision ID when delivery policy is source-only (e.g. DEC-019)
  --source-only-decision-file=<f> Path to source-only Decision Record file
  --source-only-commit=<sha>      Immutable 40-hex commit of the source-only Decision Record
  --output-json=<path>            Optional verification report JSON (also outside the repository; never overwritten)
  --format=<summary|json>         Console output format (default: summary)
  --help                          Show this help message

HELP);
        return isset($options['help']) ? 0 : 2;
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

    // Validate BOTH destinations BEFORE verification so bad, duplicate, or aliased paths
    // can never leave valid evidence or retained tarballs behind next to a failed command.
    $evidenceDest = $writer->resolveDestination($evidenceDestination, $repoRoot);
    if ($evidenceDest['status'] === 'FAIL') {
        fwrite($stderr, $evidenceDest['message'] . "\n");
        return 2;
    }
    if ($mode === 'collect' && basename((string) $evidenceDest['path']) !== 'mechanical.json') {
        fwrite($stderr, "In collect mode, --output-evidence must end with /mechanical.json so the retained bundle matches --reviewed-archives-dir.\n");
        return 2;
    }

    $bundleDir = dirname((string) $evidenceDest['path']);
    if (isset($options['output-json'])) {
        $reportDestination = is_string($options['output-json'])
            ? $writer->resolveDestination($options['output-json'], $repoRoot)
            : ['status' => 'FAIL', 'message' => '--output-json requires a path.'];
        if ($reportDestination['status'] === 'FAIL') {
            fwrite($stderr, $reportDestination['message'] . "\n");
            return 2;
        }
        $reportPath = (string) $reportDestination['path'];
        if ($reportPath === (string) $evidenceDest['path']) {
            fwrite($stderr, "Refusing aliased or identical --output-evidence and --output-json destinations.\n");
            return 2;
        }
        if ($mode === 'collect' && in_array($reportPath, [$bundleDir . '/git-candidate.tar', $bundleDir . '/composer-candidate.tar'], true)) {
            fwrite($stderr, "Refusing --output-json destination that collides with retained collect tarballs.\n");
            return 2;
        }
    }

    $rollbackOwned = static function (string $path, string $label): ?string {
        if (! is_file($path) && ! is_link($path)) {
            return null;
        }
        $unlinked = @unlink($path);
        if (! $unlinked || file_exists($path) || is_link($path)) {
            return sprintf('Failed to roll back owned output "%s" (%s).', $path, $label);
        }

        return null;
    };

    $retainedCreated = false;
    $evidenceCreatedPath = null;
    if ($mode === 'collect') {
        $verifyOptions['retain_artifacts_dir'] = $bundleDir;
        $result = $verifier->verify($verifyOptions);
        $retainedCreated = ($result['checks']['candidate_archive_export']['details']['retained_created'] ?? false) === true;
        $write = $writer->write($evidenceDestination, $result, $repoRoot);
        if ($write['status'] === 'FAIL') {
            if ($retainedCreated) {
                foreach (['git-candidate.tar', 'composer-candidate.tar'] as $tarName) {
                    $rbErr = $rollbackOwned($bundleDir . '/' . $tarName, 'retained collect tarball');
                    if ($rbErr !== null) {
                        fwrite($stderr, $rbErr . "\n");
                    }
                }
            }
            fwrite($stderr, $write['message'] . "\n");
            return 1;
        }
        $evidenceCreatedPath = $write['path'];
        $result['evidence_path'] = $write['path'];
    } else {
        $result = $verifier->verifyQualifying($verifyOptions, $evidenceDestination);
        if ($result['status'] === 'PASS' && isset($result['evidence_path']) && is_string($result['evidence_path'])) {
            $evidenceCreatedPath = $result['evidence_path'];
        }
    }

    $reportWriteFailed = false;
    if (isset($options['output-json']) && is_string($options['output-json'])) {
        $activeReportWriter = $reportWriter ?? new EvidenceWriter();
        $reportWrite = $activeReportWriter->write($options['output-json'], $result, $repoRoot);
        if ($reportWrite['status'] === 'FAIL') {
            $reportWriteFailed = true;
            $result['status'] = 'FAIL';
            $result['failures'][] = $reportWrite['message'];
            unset($result['qualification_evidence'], $result['evidence_path']);

            $rollbackErrors = [];
            if ($evidenceCreatedPath !== null) {
                $rbErr = $rollbackOwned($evidenceCreatedPath, $mode === 'collect' ? 'collected mechanical.json' : 'qualifying evidence');
                if ($rbErr !== null) {
                    $rollbackErrors[] = $rbErr;
                }
            }
            if ($mode === 'collect' && $retainedCreated) {
                foreach (['git-candidate.tar', 'composer-candidate.tar'] as $tarName) {
                    $rbErr = $rollbackOwned($bundleDir . '/' . $tarName, 'retained collect tarball');
                    if ($rbErr !== null) {
                        $rollbackErrors[] = $rbErr;
                    }
                }
            }
            foreach ($rollbackErrors as $rbErr) {
                $result['failures'][] = $rbErr;
            }
            if (isset($result['checks']['evidence_persistence']) && is_array($result['checks']['evidence_persistence'])) {
                $result['checks']['evidence_persistence'] = [
                    'status' => 'FAIL',
                    'message' => $rollbackErrors === []
                        ? 'Report persistence failed; owned qualification evidence was rolled back.'
                        : 'Report persistence failed and owned evidence rollback failed: ' . implode(' ', $rollbackErrors),
                ];
            }
        }
    }

    $format = isset($options['format']) ? strtolower((string) $options['format']) : 'summary';

    if ($format === 'json') {
        fwrite($stdout, (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        if ($reportWriteFailed) {
            return 1;
        }
        if ($mode === 'collect') {
            $mechanicalFailures = array_filter(
                $result['checks'],
                static fn(array $c, string $k): bool => $k !== 'semantic_review' && $c['status'] === 'FAIL',
                ARRAY_FILTER_USE_BOTH,
            );
            return $mechanicalFailures === [] ? 0 : 1;
        }
        return $result['status'] === 'PASS' ? 0 : 1;
    }

    fwrite($stdout, sprintf(
        "Release Artifact Verification for %s (target %s, candidate SHA %s):\n",
        $result['package_name'],
        $result['target_version'],
        $result['candidate_sha'],
    ));
    if ($result['candidate_tree_sha'] !== '') {
        fwrite($stdout, sprintf("  Candidate tree SHA: %s\n", $result['candidate_tree_sha']));
    }
    fwrite($stdout, sprintf("  Delivery policy: %s\n", $result['delivery_policy']));

    foreach ($result['checks'] as $name => $check) {
        fwrite($stdout, sprintf("  [%s] %s: %s\n", $check['status'], $name, $check['message']));
    }
    if (isset($result['rp_obligations']) && is_array($result['rp_obligations'])) {
        fwrite($stdout, sprintf("  RP obligations mapped: %d\n", count($result['rp_obligations'])));
    }

    if ($result['status'] === 'INSPECTION_ONLY') {
        fwrite($stdout, sprintf("  Mechanical evidence persisted: %s\n", $result['evidence_path'] ?? 'UNKNOWN'));
        fwrite($stdout, "\nOVERALL RESULT: INSPECTION_ONLY (pre-acceptance collection only; not qualified)\n");
        $mechanicalFailures = array_filter(
            $result['checks'],
            static fn(array $c, string $k): bool => $k !== 'semantic_review' && $c['status'] === 'FAIL',
            ARRAY_FILTER_USE_BOTH,
        );
        return $mechanicalFailures === [] ? 0 : 1;
    }

    if ($result['status'] === 'PASS') {
        fwrite($stdout, sprintf("  Qualification evidence persisted: %s\n", $result['evidence_path'] ?? 'UNKNOWN'));
        fwrite($stdout, "\nOVERALL RESULT: PASS\n");
        return 0;
    }

    fwrite($stderr, "\nOVERALL RESULT: FAIL\n");
    foreach ($result['failures'] as $failure) {
        fwrite($stderr, sprintf("  - %s\n", $failure));
    }
    return 1;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $cliOptions = getopt('', [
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
    exit(runReleaseArtifactCli(is_array($cliOptions) ? $cliOptions : []));
}
