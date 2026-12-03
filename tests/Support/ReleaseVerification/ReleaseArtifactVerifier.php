<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Support\ReleaseVerification;

use RuntimeException;

/**
 * Generic, target-agnostic Release Artifact Verifier.
 *
 * Implements pre-publication Release Artifact Verification required by:
 * - CI_WORKFLOW_STANDARD.md §2.5
 * - COMPOSER_PACKAGE_STANDARD.md §26 & §26.1
 * - LIBRARY_PRESENTATION_STANDARD.md §8.1.2, §14 & §23
 *
 * Evidence boundary: qualification is for the exact Git candidate commit/tree. The
 * checked-out worktree must be clean and at the candidate, but every content check
 * reads an export of the candidate tree's Git objects (a "snapshot"), never the
 * mutable filesystem, and distribution is proven from the actual `git archive` of the
 * candidate. Source-only governance is proven from immutable Git commits.
 */
final class ReleaseArtifactVerifier
{
    /** @var list<string> */
    public const array REQUIRED_RELEASE_FACING_FILES = ReleaseContract::REQUIRED_PATHS;

    /** @var list<string> */
    public const array REQUIRED_SEMANTIC_CLAIMS = ReleaseContract::REQUIRED_SEMANTIC_CLAIMS;

    public const string EXPECTED_PACKAGE_NAME = ReleaseContract::PACKAGE_NAME;
    public const string EXPECTED_LICENSE = ReleaseContract::LICENSE;
    public const string SEMANTIC_REVIEW_SCHEMA_VERSION = ReleaseContract::SEMANTIC_REVIEW_SCHEMA_VERSION;
    public const string QUALIFICATION_EVIDENCE_SCHEMA_VERSION = ReleaseContract::EVIDENCE_SCHEMA_VERSION;

    public function __construct(private readonly string $composerBinary = 'composer') {}

    /**
     * Executes qualifying Release Artifact Verification.
     *
     * In qualifying mode (default), all evidence gates are strictly required:
     * - Real Git repository with valid candidate commit object
     * - Candidate SHA matching checked-out HEAD
     * - Clean Git worktree and index
     * - Valid canonical semantic review record with all required claims
     * - Checks run against the candidate tree export; distribution proven from `git archive`
     * - Source-only governance proven from immutable Decision commits
     * - Emitted qualification evidence satisfies the canonical schema
     *
     * @param array{
     *     target: string,
     *     candidate_sha: string,
     *     repo_path?: string,
     *     semantic_review_file?: string|null,
     *     delivery_policy?: string,
     *     source_only_decision_id?: string|null,
     *     source_only_decision_file?: string|null,
     *     source_only_commit?: string|null,
     *     is_qualifying?: bool,
     *     retain_artifacts_dir?: string|null,
     *     reviewed_archives_dir?: string|null,
     * } $options
     * @return array{
     *     status: 'PASS'|'FAIL'|'INSPECTION_ONLY',
     *     package_name: string,
     *     target_version: string,
     *     candidate_sha: string,
     *     candidate_tree_sha: string,
     *     delivery_policy: string,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     rp_obligations: array<string, array{scope: 'CENTRAL', minimum_components: 'A'|'A+B'|'B', status: 'PASS'|'FAIL', mechanical_checks: list<string>, semantic_claims: list<string>}>,
     *     content_manifest?: array<string, string>,
     *     distribution_evidence?: array<string, mixed>,
     *     failures: list<string>,
     *     qualification_evidence?: array<string, mixed>,
     * }
     */
    public function verify(array $options): array
    {
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        $target = $options['target'];
        $candidateSha = $options['candidate_sha'];
        $repoPath = realpath($options['repo_path'] ?? (string) getcwd());
        if ($repoPath === false || ! is_dir($repoPath)) {
            throw new RuntimeException('Invalid repository path provided: ' . ($options['repo_path'] ?? ''));
        }

        $semanticReviewFile = $options['semantic_review_file'] ?? null;
        $deliveryPolicy = strtolower(trim($options['delivery_policy'] ?? 'dist'));
        $isQualifying = $options['is_qualifying'] ?? true;

        $ledger = new CheckLedger();
        // 1. Target Version Syntax
        $ledger->record('target_version_syntax', $this->evaluateTargetVersionSyntax($target));

        // 2. Candidate SHA, Git Identity, and Clean Tree
        $gitCheck = $this->evaluateCandidateShaAndGit($repoPath, $candidateSha);
        $ledger->record('candidate_sha_and_git', $gitCheck);
        $candidateTreeSha = $gitCheck['details']['candidate_tree_sha'] ?? '';

        // 3. Candidate tree snapshot (immutable Git objects, not the mutable worktree)
        $snapshot = null;
        $snapshotDir = null;
        $archiveDetails = [];
        try {
            if ($gitCheck['status'] === 'PASS') {
                $snapshotDir = sys_get_temp_dir() . '/maatify-rav-tree-' . bin2hex(random_bytes(6));
                mkdir($snapshotDir, 0777, true);
                try {
                    $snapshot = (new GitRepository($repoPath))->exportTree($candidateSha, $snapshotDir);
                    $unsupported = array_filter($snapshot['unsupported'], static fn(string $p): bool => self::isRequiredPath($p));
                    if ($unsupported !== []) {
                        $ledger->record('candidate_tree_snapshot', [
                            'status' => 'FAIL',
                            'message' => 'Candidate tree contains symlink/submodule entries inside required release content: ' . implode(', ', $unsupported) . '.',
                        ]);
                        $snapshot = null;
                    }
                } catch (RuntimeException $e) {
                    $ledger->record('candidate_tree_snapshot', ['status' => 'FAIL', 'message' => 'Unable to export candidate tree: ' . $e->getMessage()]);
                    $snapshot = null;
                }
            }

            $contentRoot = $snapshot !== null ? $snapshotDir : null;
            $retainArtifactsDir = $options['retain_artifacts_dir'] ?? null;
            $reviewedArchivesDir = $options['reviewed_archives_dir'] ?? null;

            $contentManifest = $contentRoot !== null ? ReleaseContract::buildManifest($contentRoot) : [];

            if ($contentRoot !== null) {
                $ledger->record('package_identity_and_manifest', $this->evaluatePackageManifest($contentRoot));
                $ledger->record('required_files', $this->evaluateRequiredFiles($contentRoot));
                $ledger->record('distribution_safety', $this->evaluateDistributionSafety($contentRoot));

                $retainedDirStr = is_string($reviewedArchivesDir) && $reviewedArchivesDir !== '' ? $reviewedArchivesDir : null;
                if ($isQualifying && $retainedDirStr === null) {
                    $archiveCheck = [
                        'status' => 'FAIL',
                        'message' => 'Qualifying RAV requires retained pre-acceptance collection bundle (--reviewed-archives-dir).',
                    ];
                } else {
                    $archiveCheck = $this->evaluateCandidateArchiveExport(
                        $repoPath,
                        $candidateSha,
                        $contentRoot,
                        $candidateTreeSha,
                        is_string($retainArtifactsDir) && $retainArtifactsDir !== '' ? $retainArtifactsDir : null,
                        $retainedDirStr,
                        $target,
                        $deliveryPolicy,
                        $contentManifest,
                    );
                }
                $ledger->record('candidate_archive_export', $archiveCheck);
                $archiveDetails = is_array($archiveCheck['details'] ?? null) ? $archiveCheck['details'] : [];

                $ledger->record('readme_artifact_identity', $this->evaluateReadmeIdentity($contentRoot, $target));
                $ledger->record('changelog_target_allocation', $this->evaluateChangelogAllocation($contentRoot, $target));
                $ledger->record('security_lifecycle', $this->evaluateSecurityLifecycle($contentRoot, $target));
            }

            // 4. Canonical Semantic Review Evidence Boundary (bound to actual candidate tree & archives)
            $semanticReviewResult = $this->evaluateSemanticReviewEvidence(
                $semanticReviewFile,
                $target,
                $candidateSha,
                $startedAt,
                $candidateTreeSha,
                $contentManifest,
                $archiveDetails,
            );
            $ledger->record('semantic_review', $semanticReviewResult);
            $semanticDetails = $semanticReviewResult['details'] ?? [];
            $claims = isset($semanticDetails['claims']) && is_array($semanticDetails['claims']) ? $semanticDetails['claims'] : [];

            // 5. Delivery Policy & Source-Only Qualification Governance (immutable Git evidence)
            $sourceOnlyOptions = $deliveryPolicy === 'source-only' ? [
                'decision_id' => $options['source_only_decision_id'] ?? null,
                'decision_file' => $options['source_only_decision_file'] ?? null,
                'commit_ref' => $options['source_only_commit'] ?? null,
            ] : null;
            $policyCheck = $this->evaluateSourceOnlyPolicy($sourceOnlyOptions, $repoPath, $target, $candidateSha, $deliveryPolicy, $startedAt);
            $ledger->record('delivery_policy', $policyCheck);
        } finally {
            if ($snapshotDir !== null) {
                ReleaseContract::removeTree($snapshotDir);
            }
        }

        // Non-qualifying inspection mode handling
        $rpObligations = $this->buildRpObligations($ledger->checks(), $claims);

        if (! $isQualifying) {
            return [
                'status' => 'INSPECTION_ONLY',
                'package_name' => self::EXPECTED_PACKAGE_NAME,
                'target_version' => $target,
                'candidate_sha' => $candidateSha,
                'candidate_tree_sha' => $candidateTreeSha,
                'delivery_policy' => $deliveryPolicy,
                'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'checks' => $ledger->checks(),
                'rp_obligations' => $rpObligations,
                'content_manifest' => $contentManifest,
                'distribution_evidence' => $archiveDetails,
                'failures' => $ledger->failures(),
            ];
        }

        $qualificationEvidence = null;
        if ($ledger->failures() === []) {
            $policyDetails = $policyCheck['details'] ?? null;
            $mechanicalChecks = [];
            foreach ($ledger->checks() as $checkKey => $checkResult) {
                if ($checkKey === 'semantic_review' || $checkKey === 'qualification_evidence_schema') {
                    continue;
                }
                $mechanicalChecks[$checkKey] = [
                    'status' => $checkResult['status'],
                    'message' => $checkResult['message'],
                ];
            }
            $qualificationEvidence = [
                'schema_version' => ReleaseContract::EVIDENCE_SCHEMA_VERSION,
                'status' => 'PASS',
                'package_name' => self::EXPECTED_PACKAGE_NAME,
                'target_version' => $target,
                'candidate_sha' => $candidateSha,
                'candidate_tree_sha' => $candidateTreeSha,
                'qualification_started_at' => $startedAt,
                'qualified_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'delivery_policy' => $deliveryPolicy,
                'approved_distribution_channel' => $deliveryPolicy === 'source-only' && is_array($policyDetails) && is_string($policyDetails['approved_distribution_channel'] ?? null)
                    ? $policyDetails['approved_distribution_channel']
                    : ReleaseContract::DEFAULT_DISTRIBUTION_CHANNEL,
                'semantic_review' => $semanticDetails,
                'content_manifest' => $contentManifest,
                'distribution_evidence' => $archiveDetails,
                'rp_obligations' => $rpObligations,
                'mechanical_checks' => $mechanicalChecks,
                'source_only_decision' => is_array($policyDetails) ? $policyDetails : null,
            ];

            $schemaErrors = QualificationEvidenceSchema::validate($qualificationEvidence);
            $ledger->record('qualification_evidence_schema', $schemaErrors === [] ? [
                'status' => 'PASS',
                'message' => 'Qualification evidence satisfies the canonical schema.',
            ] : [
                'status' => 'FAIL',
                'message' => 'Qualification evidence violates the canonical schema: ' . implode('; ', $schemaErrors) . '.',
            ]);
        }

        $overallStatus = ($ledger->failures() === []) ? 'PASS' : 'FAIL';
        $result = [
            'status' => $overallStatus,
            'package_name' => self::EXPECTED_PACKAGE_NAME,
            'target_version' => $target,
            'candidate_sha' => $candidateSha,
            'candidate_tree_sha' => $candidateTreeSha,
            'delivery_policy' => $deliveryPolicy,
            'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'checks' => $ledger->checks(),
            'rp_obligations' => $rpObligations,
            'failures' => $ledger->failures(),
        ];

        if ($overallStatus === 'PASS' && $qualificationEvidence !== null) {
            // In-memory result only: the candidate is NOT release-qualified until the evidence is
            // durably persisted (see verifyQualifying() / finalizePersistence()).
            $result['qualification_evidence'] = $qualificationEvidence;
        }

        return $result;
    }

    /**
     * Qualifying RAV lifecycle: verification AND durable evidence persistence.
     *
     * The destination is validated before any verification work (it must be outside the
     * candidate repository), and PASS is returned only after the complete evidence has
     * been persisted and read back. Any persistence failure is a RAV FAIL.
     *
     * @param array{
     *     target: string,
     *     candidate_sha: string,
     *     repo_path?: string,
     *     semantic_review_file?: string|null,
     *     delivery_policy?: string,
     *     source_only_decision_id?: string|null,
     *     source_only_decision_file?: string|null,
     *     source_only_commit?: string|null,
     * } $options
     * @return array{
     *     status: 'PASS'|'FAIL'|'INSPECTION_ONLY',
     *     package_name: string,
     *     target_version: string,
     *     candidate_sha: string,
     *     candidate_tree_sha: string,
     *     delivery_policy: string,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     rp_obligations: array<string, array{scope: 'CENTRAL', minimum_components: 'A'|'A+B'|'B', status: 'PASS'|'FAIL', mechanical_checks: list<string>, semantic_claims: list<string>}>,
     *     content_manifest?: array<string, string>,
     *     distribution_evidence?: array<string, mixed>,
     *     failures: list<string>,
     *     qualification_evidence?: array<string, mixed>,
     *     evidence_path?: string,
     * }
     */
    public function verifyQualifying(array $options, string $evidencePath, ?EvidenceWriter $writer = null): array
    {
        $writer ??= new EvidenceWriter();
        $repoPath = realpath($options['repo_path'] ?? (string) getcwd());
        if ($repoPath === false || ! is_dir($repoPath)) {
            throw new RuntimeException('Invalid repository path provided: ' . ($options['repo_path'] ?? ''));
        }

        $destination = $writer->resolveDestination($evidencePath, $repoPath);
        if ($destination['status'] === 'FAIL') {
            return [
                'status' => 'FAIL',
                'package_name' => self::EXPECTED_PACKAGE_NAME,
                'target_version' => trim($options['target']),
                'candidate_sha' => trim($options['candidate_sha']),
                'candidate_tree_sha' => '',
                'delivery_policy' => strtolower(trim($options['delivery_policy'] ?? 'dist')),
                'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'checks' => ['evidence_persistence' => ['status' => 'FAIL', 'message' => $destination['message']]],
                'rp_obligations' => $this->buildRpObligations([], []),
                'failures' => [$destination['message']],
            ];
        }

        return $this->finalizePersistence($this->verify($options), $evidencePath, $repoPath, $writer);
    }

    /**
     * Makes persistence part of qualification success. A PASS result is returned only when the
     * complete evidence was persisted, read back, schema-valid and equal to the in-memory
     * evidence, and the candidate worktree is still clean at the candidate.
     *
     * @param array{
     *     status: 'PASS'|'FAIL'|'INSPECTION_ONLY',
     *     package_name: string,
     *     target_version: string,
     *     candidate_sha: string,
     *     candidate_tree_sha: string,
     *     delivery_policy: string,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     rp_obligations: array<string, array{scope: 'CENTRAL', minimum_components: 'A'|'A+B'|'B', status: 'PASS'|'FAIL', mechanical_checks: list<string>, semantic_claims: list<string>}>,
     *     content_manifest?: array<string, string>,
     *     distribution_evidence?: array<string, mixed>,
     *     failures: list<string>,
     *     qualification_evidence?: array<string, mixed>,
     * } $result
     * @return array{
     *     status: 'PASS'|'FAIL'|'INSPECTION_ONLY',
     *     package_name: string,
     *     target_version: string,
     *     candidate_sha: string,
     *     candidate_tree_sha: string,
     *     delivery_policy: string,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     rp_obligations: array<string, array{scope: 'CENTRAL', minimum_components: 'A'|'A+B'|'B', status: 'PASS'|'FAIL', mechanical_checks: list<string>, semantic_claims: list<string>}>,
     *     content_manifest?: array<string, string>,
     *     distribution_evidence?: array<string, mixed>,
     *     failures: list<string>,
     *     qualification_evidence?: array<string, mixed>,
     *     evidence_path?: string,
     * }
     */
    public function finalizePersistence(array $result, string $evidencePath, string $repoPath, ?EvidenceWriter $writer = null): array
    {
        if ($result['status'] !== 'PASS') {
            return $result;
        }

        $writer ??= new EvidenceWriter();
        $evidence = $result['qualification_evidence'] ?? null;
        $failure = null;
        $persistedPath = null;

        if ($evidence === null) {
            $failure = 'Qualifying RAV produced no qualification evidence to persist.';
        } else {
            $written = $writer->write($evidencePath, $evidence, $repoPath);
            if ($written['status'] === 'FAIL') {
                $failure = $written['message'];
            } else {
                $persistedPath = $written['path'];
                $decoded = json_decode((string) file_get_contents($persistedPath), true);
                if (! is_array($decoded) || $decoded !== json_decode((string) json_encode($evidence), true)) {
                    $failure = 'Persisted qualification evidence differs from the generated evidence.';
                } elseif (QualificationEvidenceSchema::validate($decoded) !== []) {
                    $failure = 'Persisted qualification evidence does not satisfy the canonical schema.';
                } elseif ($this->evaluateCandidateShaAndGit($repoPath, $result['candidate_sha'])['status'] !== 'PASS') {
                    $failure = 'Persisting evidence left the candidate repository not clean at the candidate SHA.';
                }
            }
        }

        if ($failure !== null) {
            if ($persistedPath !== null && is_file($persistedPath)) {
                unlink($persistedPath);
            }
            $result['status'] = 'FAIL';
            unset($result['qualification_evidence']);
            $result['checks']['evidence_persistence'] = ['status' => 'FAIL', 'message' => $failure];
            $result['failures'][] = $failure;

            return $result;
        }

        $result['checks']['evidence_persistence'] = [
            'status' => 'PASS',
            'message' => sprintf('Complete qualification evidence persisted and verified at "%s".', (string) $persistedPath),
        ];
        $result['evidence_path'] = (string) $persistedPath;

        return $result;
    }

    private static function isRequiredPath(string $path): bool
    {
        foreach (ReleaseContract::REQUIRED_PATHS as $required) {
            if ($path === $required || str_starts_with($path, $required . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{status: 'PASS'|'FAIL', message: string}
     */
    public function evaluateTargetVersionSyntax(string $target): array
    {
        $isSemVer = ReleaseContract::isValidExactSemVer($target);
        if (! $isSemVer) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Target version "%s" is not a valid Semantic Version.', $target),
            ];
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('Target version "%s" is valid SemVer.', $target),
        ];
    }

    /**
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array{candidate_sha: string, candidate_tree_sha: string, head_sha: string}}
     */
    public function evaluateCandidateShaAndGit(string $repoPath, string $candidateSha): array
    {
        // 1. Is repository inside a valid Git work tree?
        $out = [];
        $code = 0;
        exec(sprintf('git -C %s rev-parse --is-inside-work-tree 2>/dev/null', escapeshellarg($repoPath)), $out, $code);
        if ($code !== 0 || trim($out[0] ?? '') !== 'true') {
            return [
                'status' => 'FAIL',
                'message' => 'Repository path is not inside a valid Git work tree. Qualifying RAV requires a real Git repository.',
            ];
        }

        // 2. Validate candidate SHA syntax
        if (! (bool) preg_match('/^[0-9a-f]{40}$/i', $candidateSha)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Candidate SHA "%s" must be a 40-character hexadecimal commit hash.', $candidateSha),
            ];
        }

        // 3. Verify candidate SHA exists as a commit object in the repository
        $typeOut = [];
        $typeCode = 0;
        exec(sprintf('git -C %s cat-file -t %s 2>/dev/null', escapeshellarg($repoPath), escapeshellarg($candidateSha)), $typeOut, $typeCode);
        if ($typeCode !== 0 || trim($typeOut[0] ?? '') !== 'commit') {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Candidate SHA "%s" does not exist as a commit object in this repository.', $candidateSha),
            ];
        }

        // 4. Verify checked-out HEAD equals candidate SHA
        $headOut = [];
        $headCode = 0;
        exec(sprintf('git -C %s rev-parse HEAD 2>/dev/null', escapeshellarg($repoPath)), $headOut, $headCode);
        $headSha = trim($headOut[0] ?? '');
        if ($headCode !== 0 || strtolower($headSha) !== strtolower($candidateSha)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Checked-out HEAD "%s" does not match candidate SHA "%s".', $headSha, $candidateSha),
            ];
        }

        // 5. Obtain candidate tree SHA
        $treeOut = [];
        $treeCode = 0;
        exec(sprintf('git -C %s rev-parse %s^{tree} 2>/dev/null', escapeshellarg($repoPath), escapeshellarg($candidateSha)), $treeOut, $treeCode);
        $treeSha = trim($treeOut[0] ?? '');
        if ($treeCode !== 0 || ! (bool) preg_match('/^[0-9a-f]{40}$/i', $treeSha)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Unable to resolve candidate tree object for commit "%s".', $candidateSha),
            ];
        }

        // 6. Verify clean worktree and clean index
        $statusOut = [];
        $statusCode = 0;
        exec(sprintf('git -C %s status --porcelain 2>/dev/null', escapeshellarg($repoPath)), $statusOut, $statusCode);
        if ($statusCode !== 0 || ! empty($statusOut)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Git worktree or index is not clean (%d uncommitted modification(s)). Qualifying RAV requires an immutable clean tree.',
                    count($statusOut),
                ),
            ];
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('Candidate commit object (%s) and tree (%s) verified; git HEAD matches and working tree is clean.', $candidateSha, $treeSha),
            'details' => [
                'candidate_sha' => $candidateSha,
                'candidate_tree_sha' => $treeSha,
                'head_sha' => $headSha,
            ],
        ];
    }

    /**
     * @return array{status: 'PASS'|'FAIL', message: string}
     */
    public function evaluatePackageManifest(string $repoPath): array
    {
        $manifestPath = $repoPath . '/composer.json';
        if (! file_exists($manifestPath)) {
            return [
                'status' => 'FAIL',
                'message' => 'composer.json does not exist in repository root.',
            ];
        }

        $manifestRaw = file_get_contents($manifestPath);
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (! is_array($manifest)) {
            return [
                'status' => 'FAIL',
                'message' => 'composer.json contains invalid JSON.',
            ];
        }

        $manifestName = is_scalar($manifest['name'] ?? null) ? (string) $manifest['name'] : '';
        if ($manifestName !== self::EXPECTED_PACKAGE_NAME) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('composer.json name "%s" does not match expected package identity "%s".', $manifestName, self::EXPECTED_PACKAGE_NAME),
            ];
        }

        $manifestLicense = is_scalar($manifest['license'] ?? null) ? (string) $manifest['license'] : '';
        if ($manifestLicense !== self::EXPECTED_LICENSE) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('composer.json license "%s" does not match expected package license "%s".', $manifestLicense, self::EXPECTED_LICENSE),
            ];
        }

        if (array_key_exists('version', $manifest)) {
            return [
                'status' => 'FAIL',
                'message' => 'composer.json MUST NOT declare a static "version" field; versions are governed by Git tags.',
            ];
        }

        return [
            'status' => 'PASS',
            'message' => 'Package identity matches, license is proprietary, and manifest is structurally valid.',
        ];
    }

    /**
     * @return array{status: 'PASS'|'FAIL', message: string, details?: list<string>}
     */
    public function evaluateRequiredFiles(string $repoPath): array
    {
        $missingFiles = [];
        foreach (self::REQUIRED_RELEASE_FACING_FILES as $file) {
            $fullPath = $repoPath . '/' . $file;
            if (! file_exists($fullPath)) {
                $missingFiles[] = $file;
            }
        }

        if ($missingFiles !== []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Missing required consumer/release-facing files: %s.', implode(', ', $missingFiles)),
                'details' => $missingFiles,
            ];
        }

        return [
            'status' => 'PASS',
            'message' => 'All required consumer/release-facing files are present.',
        ];
    }

    /**
     * Evaluates ordered `.gitattributes` rules (`export-ignore`, `-export-ignore`, `!export-ignore`)
     * for a relative path, matching Git's basename-vs-anchored pattern rules including wildcards.
     *
     * @param list<string> $lines
     */
    private static function isGitattributesExportIgnored(string $relativePath, array $lines): bool
    {
        $ignored = false;
        $normalizedPath = ltrim($relativePath, '/');
        $basename = basename($normalizedPath);

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $parts = preg_split('/\s+/', $trimmed, 2);
            if ($parts === false || count($parts) < 2) {
                continue;
            }
            $pattern = rtrim(ltrim($parts[0], '/'), '/');
            if ($pattern === '') {
                continue;
            }
            $matches = str_contains($pattern, '/')
                ? fnmatch($pattern, $normalizedPath, FNM_PATHNAME | FNM_NOESCAPE)
                : fnmatch($pattern, $basename, FNM_NOESCAPE);
            if (! $matches) {
                continue;
            }
            $attrs = preg_split('/\s+/', trim($parts[1])) ?: [];
            foreach ($attrs as $attr) {
                if ($attr === 'export-ignore') {
                    $ignored = true;
                } elseif ($attr === '-export-ignore' || $attr === '!export-ignore') {
                    $ignored = false;
                }
            }
        }

        return $ignored;
    }

    /**
     * Scans the given tree for prohibited artifacts and invalid export exclusions.
     *
     * @return array{status: 'PASS'|'FAIL', message: string, details?: list<string>}
     */
    public function evaluateDistributionSafety(string $repoPath): array
    {
        $forbiddenFound = [];
        foreach (ReleaseContract::listFiles($repoPath) as $file) {
            if (ReleaseContract::isForbiddenPath($file)) {
                $forbiddenFound[] = $file;
            }
        }

        if (file_exists($repoPath . '/.gitattributes')) {
            $gitAttr = (string) file_get_contents($repoPath . '/.gitattributes');
            $lines = preg_split('/\R/', $gitAttr) ?: [];
            foreach (self::REQUIRED_RELEASE_FACING_FILES as $rf) {
                if (self::isGitattributesExportIgnored($rf, $lines)) {
                    $forbiddenFound[] = sprintf('Required file "%s" is excluded by .gitattributes export-ignore', $rf);
                }
            }
        }

        if ($forbiddenFound !== []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Distribution safety violation: %s.', implode(', ', $forbiddenFound)),
                'details' => $forbiddenFound,
            ];
        }

        return [
            'status' => 'PASS',
            'message' => 'Distribution safety verified: no forbidden artifacts or invalid export exclusions.',
        ];
    }

    /**
     * Proves actual candidate distribution content.
     *
     * Generates the real `git archive` of the candidate, derives the tracked required
     * content from the candidate tree, and requires every required FILE (including nested
     * files) to be present in the archive with identical content. Also evaluates the
     * effective impact of `.gitattributes` export-ignore and `composer.json` archive.exclude
     * and rejects forbidden entries entering the archive.
     *
     * @param string|null $treeDir Pre-exported candidate tree; exported on demand when null
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array<string, mixed>}
     */
    /**
     * @param array<string, string>|null $expectedContentManifest
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array<string, mixed>}
     */
    public function evaluateCandidateArchiveExport(
        string $repoPath,
        string $candidateSha,
        ?string $treeDir = null,
        ?string $expectedTreeSha = null,
        ?string $retainArtifactsDir = null,
        ?string $reviewedArchivesDir = null,
        ?string $expectedTarget = null,
        ?string $expectedDeliveryPolicy = null,
        ?array $expectedContentManifest = null,
    ): array {
        $work = sys_get_temp_dir() . '/maatify-rav-archive-' . bin2hex(random_bytes(6));
        mkdir($work . '/extract-git', 0777, true);
        mkdir($work . '/extract-composer', 0777, true);
        mkdir($work . '/composer-out', 0777, true);
        mkdir($work . '/composer-home', 0777, true);
        mkdir($work . '/composer-cache', 0777, true);

        try {
            $git = new GitRepository($repoPath);
            $resolvedTreeSha = $expectedTreeSha ?? $git->resolve($candidateSha . '^{tree}');
            if ($resolvedTreeSha === null) {
                return ['status' => 'FAIL', 'message' => 'Unable to resolve candidate tree SHA for ' . $candidateSha];
            }
            if ($treeDir === null) {
                $treeDir = $work . '/tree';
                mkdir($treeDir, 0777, true);
                $exported = $git->exportTree($candidateSha, $treeDir);
                $trackedFiles = $exported['files'];
            } else {
                $trackedFiles = $git->listFiles($candidateSha);
            }

            $requiredFiles = array_values(array_filter(
                $trackedFiles,
                static fn(string $p): bool => self::isRequiredPath($p),
            ));
            if ($requiredFiles === []) {
                return ['status' => 'FAIL', 'message' => 'Candidate tree contains no required release content.'];
            }

            $collectionSha256 = null;
            if ($reviewedArchivesDir !== null) {
                $dirTrimmed = rtrim($reviewedArchivesDir, '/');
                $gitTar = $dirTrimmed . '/git-candidate.tar';
                $composerTar = $dirTrimmed . '/composer-candidate.tar';
                $collectionFile = $dirTrimmed . '/mechanical.json';
                if (! is_file($gitTar) || ! is_file($composerTar) || ! is_file($collectionFile)) {
                    return ['status' => 'FAIL', 'message' => sprintf('Retained reviewed archives and mechanical.json not found in "%s".', $reviewedArchivesDir)];
                }
                $rawCollection = @file_get_contents($collectionFile);
                if (! is_string($rawCollection)) {
                    return ['status' => 'FAIL', 'message' => sprintf('Unable to read retained mechanical.json in "%s".', $reviewedArchivesDir)];
                }
                $collectionSha256 = hash('sha256', $rawCollection);
                $collection = json_decode($rawCollection, true);
                $colDist = is_array($collection) && is_array($collection['distribution_evidence'] ?? null) ? $collection['distribution_evidence'] : [];
                $colGit = is_array($colDist['git_archive'] ?? null) ? $colDist['git_archive'] : [];
                $colComp = is_array($colDist['composer_archive'] ?? null) ? $colDist['composer_archive'] : [];
                $colChecks = is_array($collection) && is_array($collection['checks'] ?? null) ? $collection['checks'] : [];
                $colMechanicalValid = true;
                foreach (ReleaseContract::MANDATORY_MECHANICAL_CHECKS as $mKey) {
                    $cNode = $colChecks[$mKey] ?? null;
                    if (! is_array($cNode) || ($cNode['status'] ?? null) !== 'PASS') {
                        $colMechanicalValid = false;
                        break;
                    }
                }
                if (
                    ! is_array($collection)
                    || ($collection['status'] ?? null) !== 'INSPECTION_ONLY'
                    || ($collection['package_name'] ?? null) !== self::EXPECTED_PACKAGE_NAME
                    || ($expectedTarget !== null && ($collection['target_version'] ?? null) !== $expectedTarget)
                    || ($collection['candidate_sha'] ?? null) !== $candidateSha
                    || ($collection['candidate_tree_sha'] ?? null) !== $resolvedTreeSha
                    || ($expectedDeliveryPolicy !== null && ($collection['delivery_policy'] ?? null) !== $expectedDeliveryPolicy)
                    || ($expectedContentManifest !== null && ($collection['content_manifest'] ?? null) !== $expectedContentManifest)
                    || ! $colMechanicalValid
                    || ($colGit['exit_code'] ?? null) !== 0
                    || ($colComp['exit_code'] ?? null) !== 0
                    || ! is_string($colGit['command'] ?? null)
                    || ! is_string($colComp['command'] ?? null)
                    || ($colGit['archive_sha256'] ?? null) !== hash_file('sha256', $gitTar)
                    || ($colComp['archive_sha256'] ?? null) !== hash_file('sha256', $composerTar)
                ) {
                    return ['status' => 'FAIL', 'message' => sprintf('Retained collection provenance in "%s" is invalid, failed mechanical checks, or does not match candidate/target/tree/tarballs.', $reviewedArchivesDir)];
                }
                $gitCommand = $colGit['command'];
                $gitCode = 0;
                $composerCommand = $colComp['command'];
                $composerCode = 0;
            } else {
                $gitTar = $work . '/git-candidate.tar';
                $gitCommand = 'git archive --format=tar ' . $candidateSha;
                $gitProc = $git->run(['archive', '--format=tar', $candidateSha], $gitTar);
                if ($gitProc['code'] !== 0 || ! is_file($gitTar)) {
                    return ['status' => 'FAIL', 'message' => 'Unable to generate git archive for candidate commit ' . $candidateSha];
                }
                $gitCode = $gitProc['code'];

                $composerRepo = $work . '/composer-repo';
                $cloneProc = $git->run(['clone', '--no-hardlinks', '--quiet', $repoPath, $composerRepo]);
                if ($cloneProc['code'] !== 0) {
                    return ['status' => 'FAIL', 'message' => 'Unable to prepare isolated git clone for composer archive at ' . $candidateSha];
                }
                $isolatedGit = new GitRepository($composerRepo);
                $checkoutProc = $isolatedGit->run(['checkout', '--detach', '--quiet', $candidateSha]);
                if ($checkoutProc['code'] !== 0) {
                    return ['status' => 'FAIL', 'message' => 'Unable to checkout exact candidate SHA for composer archive: ' . $candidateSha];
                }
                $clonedHead = $isolatedGit->resolve('HEAD^{commit}');
                $clonedTree = $isolatedGit->resolve('HEAD^{tree}');
                $clonedStatus = $isolatedGit->run(['status', '--porcelain', '--untracked-files=all', '--ignored=matching']);
                if ($clonedHead !== strtolower($candidateSha) || $clonedTree !== strtolower($resolvedTreeSha) || $clonedStatus['code'] !== 0 || trim($clonedStatus['output']) !== '') {
                    return [
                        'status' => 'FAIL',
                        'message' => sprintf('Isolated composer archive checkout failed exact HEAD/tree/clean verification for %s.', $candidateSha),
                    ];
                }

                $pathEnv = getenv('PATH');
                $composerEnv = [
                    'PATH' => is_string($pathEnv) && $pathEnv !== '' ? $pathEnv : '/usr/local/bin:/usr/bin:/bin',
                    'HOME' => $work,
                    'TMPDIR' => $work,
                    'COMPOSER_HOME' => $work . '/composer-home',
                    'COMPOSER_CACHE_DIR' => $work . '/composer-cache',
                    'COMPOSER_NO_INTERACTION' => '1',
                    'COMPOSER_DISABLE_XDEBUG_WARN' => '1',
                ];
                $composerArgs = [
                    $this->composerBinary,
                    'archive',
                    '--format=tar',
                    '--dir=' . $work . '/composer-out',
                    '--file=composer-candidate',
                    '--no-interaction',
                ];
                $composerCommand = 'composer archive --format=tar --dir=<isolated> --file=composer-candidate --no-interaction';
                $composerProc = ProcessRunner::run($composerArgs, $composerRepo, $composerEnv);
                $composerTar = $work . '/composer-out/composer-candidate.tar';
                if ($composerProc['code'] !== 0 || ! is_file($composerTar)) {
                    return [
                        'status' => 'FAIL',
                        'message' => sprintf('Unable to generate composer archive for candidate commit %s (exit %d).', $candidateSha, $composerProc['code']),
                        'details' => [
                            'composer_archive' => [
                                'command' => $composerCommand,
                                'exit_code' => $composerProc['code'],
                                'stderr' => trim($composerProc['output']),
                            ],
                        ],
                    ];
                }
                $composerCode = $composerProc['code'];
            }

            $gitInspect = $this->inspectTarArchive($gitTar, $work . '/extract-git', $treeDir, $requiredFiles, 'git archive', 'git-archive', $gitCommand, $gitCode);
            $composerInspect = $this->inspectTarArchive($composerTar, $work . '/extract-composer', $treeDir, $requiredFiles, 'composer archive', 'composer-archive', $composerCommand, $composerCode);

            $attributes = is_file($treeDir . '/.gitattributes') ? (string) file_get_contents($treeDir . '/.gitattributes') : '';
            $hasExportIgnore = str_contains($attributes, 'export-ignore');

            $archiveExclude = [];
            $composerRaw = is_file($treeDir . '/composer.json') ? json_decode((string) file_get_contents($treeDir . '/composer.json'), true) : null;
            if (is_array($composerRaw) && is_array($composerRaw['archive'] ?? null) && is_array($composerRaw['archive']['exclude'] ?? null)) {
                $archiveExclude = array_values(array_filter($composerRaw['archive']['exclude'], 'is_string'));
            }

            $problems = array_merge($gitInspect['problems'], $composerInspect['problems']);
            if ($problems !== []) {
                return [
                    'status' => 'FAIL',
                    'message' => implode('. ', $problems) . '.',
                    'details' => [
                        'git_archive' => $gitInspect['details'],
                        'composer_archive' => $composerInspect['details'],
                    ],
                ];
            }

            $retainedCreated = false;
            if ($retainArtifactsDir !== null) {
                $destDir = rtrim($retainArtifactsDir, '/');
                if (! is_dir($destDir) && ! mkdir($destDir, 0777, true) && ! is_dir($destDir)) {
                    return ['status' => 'FAIL', 'message' => sprintf('Unable to create retain_artifacts_dir "%s".', $destDir)];
                }
                $destGit = $destDir . '/git-candidate.tar';
                $destComp = $destDir . '/composer-candidate.tar';
                $destMech = $destDir . '/mechanical.json';
                if (file_exists($destMech) || is_link($destMech)) {
                    return ['status' => 'FAIL', 'message' => sprintf('Refusing to overwrite existing retained archive(s) or symlink in "%s".', $destDir)];
                }
                $createdRetained = [];
                $writeExclusive = static function (string $src, string $dest) use (&$createdRetained): bool {
                    $dstFh = @fopen($dest, 'xb');
                    if ($dstFh === false) {
                        return false;
                    }
                    $createdRetained[] = $dest;
                    $srcFh = @fopen($src, 'rb');
                    if ($srcFh === false) {
                        fclose($dstFh);

                        return false;
                    }
                    $copied = stream_copy_to_stream($srcFh, $dstFh);
                    fclose($srcFh);
                    fclose($dstFh);

                    return $copied !== false;
                };
                if (! $writeExclusive($gitTar, $destGit) || ! $writeExclusive($composerTar, $destComp)) {
                    foreach ($createdRetained as $ownedPath) {
                        @unlink($ownedPath);
                    }

                    return ['status' => 'FAIL', 'message' => sprintf('Refusing to overwrite existing retained archive(s) or failed exclusive write in "%s".', $destDir)];
                }
                if (hash_file('sha256', $destGit) !== hash_file('sha256', $gitTar) || hash_file('sha256', $destComp) !== hash_file('sha256', $composerTar)) {
                    foreach ($createdRetained as $ownedPath) {
                        @unlink($ownedPath);
                    }

                    return ['status' => 'FAIL', 'message' => sprintf('Retained archive readback SHA-256 mismatch in "%s".', $destDir)];
                }
                $retainedCreated = true;
            }

            return [
                'status' => 'PASS',
                'message' => sprintf('Both git archive and composer archive verified; all %d required content files are preserved with identical content, valid entry types, and no forbidden or unexpected entries.', count($requiredFiles)),
                'details' => [
                    'git_archive' => $gitInspect['details'],
                    'composer_archive' => $composerInspect['details'],
                    'collection_sha256' => $collectionSha256,
                    'retained_created' => $retainedCreated,
                    'gitattributes_export_ignore' => ['status' => $hasExportIgnore ? 'APPLIED_NO_REQUIRED_IMPACT' : 'NOT_APPLICABLE'],
                    'composer_archive_exclude' => [
                        'status' => $archiveExclude === [] ? 'NOT_APPLICABLE' : 'APPLIED_NO_REQUIRED_IMPACT',
                        'patterns' => $archiveExclude,
                    ],
                ],
            ];
        } finally {
            ReleaseContract::removeTree($work);
        }
    }

    /**
     * Inspects tar archive entries BEFORE extraction (rejecting unsafe paths, duplicate
     * entries, symlinks/hardlinks/special entries, and prohibited paths), then extracts
     * and verifies full correspondence against the candidate tree.
     *
     * @param list<string> $requiredFiles
     * @return array{problems: list<string>, details: array<string, mixed>}
     */
    public function inspectTarArchive(
        string $tarPath,
        string $extractDir,
        string $treeDir,
        array $requiredFiles,
        string $label,
        string $format,
        string $command,
        int $exitCode,
    ): array {
        $parsed = $this->parseTarEntriesLosslessly($tarPath);
        if ($parsed['error'] !== null) {
            return [
                'problems' => [sprintf('Unable to parse %s losslessly: %s', $label, $parsed['error'])],
                'details' => [
                    'command' => $command,
                    'exit_code' => $exitCode,
                    'archive_format' => $format,
                    'archive_verified' => false,
                ],
            ];
        }

        // 1. Pre-extraction lossless safety inspection (entry types, path safety, duplicates, prefix conflicts, forbidden paths)
        $unsupportedTypes = [];
        $unsafePaths = [];
        $duplicateEntries = [];
        $prefixConflicts = [];
        $seenEntries = [];
        $entryKind = []; // path => 'file'|'dir'
        $archiveFiles = [];
        $forbidden = [];

        foreach ($parsed['entries'] as $entry) {
            $rawName = $entry['path'];
            $typeFlag = $entry['typeflag'];
            if ($typeFlag !== '0' && $typeFlag !== "\0" && $typeFlag !== '5') {
                $unsupportedTypes[] = sprintf('%s (type=%s)', $rawName, $typeFlag);
                continue;
            }
            $isDir = $typeFlag === '5' || str_ends_with($rawName, '/');
            $normalized = str_starts_with($rawName, './') ? substr($rawName, 2) : $rawName;
            $trimmedTrailingSlash = $isDir ? rtrim($normalized, '/') : $normalized;

            if ($trimmedTrailingSlash === '' && $isDir) {
                continue;
            }
            if (
                $trimmedTrailingSlash === ''
                || str_starts_with($trimmedTrailingSlash, '/')
                || str_contains($trimmedTrailingSlash, '\\')
                || str_contains($trimmedTrailingSlash, '//')
                || preg_match('/[\x00-\x1f\x7f]/', $trimmedTrailingSlash) === 1
                || in_array('..', explode('/', $trimmedTrailingSlash), true)
                || in_array('.', explode('/', $trimmedTrailingSlash), true)
            ) {
                $unsafePaths[] = $rawName;
                continue;
            }

            if (isset($seenEntries[$trimmedTrailingSlash])) {
                $duplicateEntries[] = $trimmedTrailingSlash;
                continue;
            }
            $seenEntries[$trimmedTrailingSlash] = true;
            $entryKind[$trimmedTrailingSlash] = $isDir ? 'dir' : 'file';

            if (ReleaseContract::isForbiddenDistributionPath($trimmedTrailingSlash)) {
                $forbidden[] = $trimmedTrailingSlash;
            }

            if (! $isDir) {
                $archiveFiles[$trimmedTrailingSlash] = true;
            } else {
                $archiveDirs[$trimmedTrailingSlash] = true;
            }
        }

        // Detect file/directory prefix conflicts (e.g. "src" as file and "src/A.php" as child)
        foreach ($entryKind as $path => $kind) {
            if ($kind === 'file') {
                $prefix = $path . '/';
                foreach ($entryKind as $otherPath => $otherKind) {
                    if (str_starts_with($otherPath, $prefix)) {
                        $prefixConflicts[] = sprintf('%s (file) conflicts with %s', $path, $otherPath);
                    }
                }
            }
        }

        $preProblems = [];
        if ($unsupportedTypes !== []) {
            $preProblems[] = sprintf('Candidate %s contains unsupported entry type(s): %s', $label, implode(', ', $unsupportedTypes));
        }
        if ($unsafePaths !== []) {
            $preProblems[] = sprintf('Candidate %s contains unsafe path(s): %s', $label, implode(', ', $unsafePaths));
        }
        if ($duplicateEntries !== []) {
            $preProblems[] = sprintf('Candidate %s contains duplicate entry(ies): %s', $label, implode(', ', $duplicateEntries));
        }
        if ($prefixConflicts !== []) {
            $preProblems[] = sprintf('Candidate %s contains path prefix conflict(s): %s', $label, implode(', ', $prefixConflicts));
        }
        if ($forbidden !== []) {
            $preProblems[] = sprintf('Candidate %s contains forbidden entries: %s', $label, implode(', ', $forbidden));
        }
        if ($preProblems !== []) {
            // Do NOT extract unsafe/forbidden/duplicate/conflicting archives
            return [
                'problems' => $preProblems,
                'details' => [
                    'command' => $command,
                    'exit_code' => $exitCode,
                    'archive_format' => $format,
                    'archive_sha256' => (string) hash_file('sha256', $tarPath),
                    'archive_verified' => false,
                    'archive_entry_count' => count($archiveFiles),
                    'unsupported_entry_types' => $unsupportedTypes,
                    'unsafe_paths' => $unsafePaths,
                    'duplicate_entries' => $duplicateEntries,
                    'prefix_conflicts' => $prefixConflicts,
                    'required_files_in_archive' => 0,
                    'required_files_missing' => [],
                    'unexpected_entries' => [],
                    'archive_content_matches_tree' => false,
                    'forbidden_entries' => $forbidden,
                    'release_facing_hashes' => [],
                ],
            ];
        }

        // 2. Safe extraction only after pre-extraction checks pass
        $extract = ProcessRunner::run(['tar', '-xf', $tarPath, '-C', $extractDir]);
        if ($extract['code'] !== 0) {
            return [
                'problems' => [sprintf('Unable to extract %s (%s)', $label, $tarPath)],
                'details' => [
                    'command' => $command,
                    'exit_code' => $exitCode,
                    'archive_format' => $format,
                    'archive_verified' => false,
                ],
            ];
        }

        $missing = [];
        $differing = [];
        foreach ($requiredFiles as $file) {
            $extractedFile = $extractDir . '/' . $file;
            if (! isset($archiveFiles[$file]) || ! is_file($extractedFile)) {
                $missing[] = $file;
            } elseif (is_link($extractedFile)) {
                $unsupportedTypes[] = $file . ' (symlink)';
            } elseif (hash_file('sha256', $treeDir . '/' . $file) !== hash_file('sha256', $extractedFile)) {
                $differing[] = $file;
            }
        }

        // Full candidate & parsed-vs-materialized correspondence (including .git and symlinks)
        $unexpected = [];
        $differingSet = array_flip($differing);
        $materialized = $this->listAllMaterializedEntries($extractDir);
        foreach ($materialized['links'] as $linkRel) {
            $unsupportedTypes[] = $linkRel . ' (symlink)';
        }
        foreach ($materialized['special'] as $specRel) {
            $unsupportedTypes[] = $specRel . ' (special)';
        }
        foreach ($materialized['dirs'] as $dirRel) {
            if (! is_dir($treeDir . '/' . $dirRel)) {
                $unexpected[] = $dirRel . '/ (unexpected directory)';
            }
        }
        foreach (array_keys($archiveDirs ?? []) as $parsedDir) {
            if (! in_array($parsedDir, $materialized['dirs'], true)) {
                $missing[] = $parsedDir . '/ (parsed directory not materialized)';
            }
        }
        foreach ($materialized['files'] as $extractedRel) {
            $extractedFile = $extractDir . '/' . $extractedRel;
            $treeFile = $treeDir . '/' . $extractedRel;
            if (! isset($archiveFiles[$extractedRel])) {
                $unexpected[] = $extractedRel . ' (not in parsed tar)';
            } elseif (! is_file($treeFile)) {
                $unexpected[] = $extractedRel;
            } elseif (! isset($differingSet[$extractedRel]) && hash_file('sha256', $treeFile) !== hash_file('sha256', $extractedFile)) {
                $differing[] = $extractedRel;
                $differingSet[$extractedRel] = true;
            }
        }
        foreach (array_keys($archiveFiles) as $parsedFile) {
            if (! in_array($parsedFile, $materialized['files'], true) && ! in_array($parsedFile, $materialized['links'], true)) {
                $missing[] = $parsedFile . ' (parsed but not materialized)';
            }
        }

        $problems = [];
        if ($unsupportedTypes !== []) {
            $problems[] = sprintf('Candidate %s contains unsupported entry type(s): %s', $label, implode(', ', $unsupportedTypes));
        }
        if ($missing !== []) {
            $problems[] = sprintf('Candidate %s omits required release content file(s): %s', $label, implode(', ', $missing));
        }
        if ($differing !== []) {
            $problems[] = sprintf('Candidate %s content differs from the candidate tree for: %s', $label, implode(', ', $differing));
        }
        if ($unexpected !== []) {
            $problems[] = sprintf('Candidate %s contains unexpected file(s) absent from candidate tree: %s', $label, implode(', ', $unexpected));
        }

        return [
            'problems' => $problems,
            'details' => [
                'command' => $command,
                'exit_code' => $exitCode,
                'archive_format' => $format,
                'archive_sha256' => (string) hash_file('sha256', $tarPath),
                'archive_verified' => $problems === [],
                'archive_entry_count' => count($archiveFiles),
                'unsupported_entry_types' => $unsupportedTypes,
                'required_files_in_archive' => count($requiredFiles) - count($missing),
                'required_files_missing' => $missing,
                'unexpected_entries' => $unexpected,
                'archive_content_matches_tree' => $differing === [] && $unexpected === [],
                'forbidden_entries' => $forbidden,
                'release_facing_hashes' => $problems === [] ? ReleaseContract::buildManifest($extractDir) : [],
            ],
        ];
    }

    /**
     * Walks all materialized entries under $root without skipping `.git`, symlinks, directories, or special entries.
     *
     * @return array{files: list<string>, links: list<string>, dirs: list<string>, special: list<string>}
     */
    private function listAllMaterializedEntries(string $root): array
    {
        $files = [];
        $links = [];
        $dirs = [];
        $special = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        $prefixLen = strlen(rtrim($root, '/')) + 1;
        /** @var \SplFileInfo $info */
        foreach ($it as $info) {
            $rel = str_replace('\\', '/', substr($info->getPathname(), $prefixLen));
            if ($info->isLink()) {
                $links[] = $rel;
            } elseif ($info->isDir()) {
                $dirs[] = $rel;
            } elseif ($info->isFile()) {
                $files[] = $rel;
            } else {
                $special[] = $rel;
            }
        }
        sort($files);
        sort($links);
        sort($dirs);
        sort($special);

        return ['files' => $files, 'links' => $links, 'dirs' => $dirs, 'special' => $special];
    }

    /**
     * Strict, fail-closed 512-byte POSIX/USTAR/PAX tar header parser for the supported
     * git-archive / composer-archive dialect:
     * - Verifies 512-byte header checksums and strict octal sizes.
     * - Parses PAX records strictly (rejects malformed lengths/delimiters).
     * - Permits global PAX (`g`) only with `comment` (git-archive commit metadata); rejects any path/type/size override in `g`.
     * - Permits local PAX (`x`) only with known safe keys (`path`, `comment`, `mtime`, `uid`, `gid`, `uname`, `gname`); rejects framing overrides such as `size`.
     * - Verifies complete two-block (1024-byte) EOF zero-block trailer with no hidden trailing non-zero data.
     *
     * @return array{error: ?string, entries: list<array{path: string, typeflag: string}>}
     */
    private function parseTarEntriesLosslessly(string $tarPath): array
    {
        $fh = @fopen($tarPath, 'rb');
        if ($fh === false) {
            return ['error' => 'unable to open tar file', 'entries' => []];
        }

        $entries = [];
        $nextPaxPath = null;
        $nextLongName = null;
        $sawZeroTrailer = false;

        try {
            while (! feof($fh)) {
                $header = fread($fh, 512);
                if ($header === false || $header === '') {
                    break;
                }
                if (strlen($header) !== 512) {
                    return ['error' => 'truncated tar header block', 'entries' => []];
                }
                $zeroBlock = str_repeat("\0", 512);
                if ($header === $zeroBlock) {
                    $secondZero = fread($fh, 512);
                    if ($secondZero === false || strlen($secondZero) !== 512 || $secondZero !== $zeroBlock) {
                        return ['error' => 'incomplete tar EOF trailer (expected two 512-byte zero blocks)', 'entries' => []];
                    }
                    $sawZeroTrailer = true;
                    while (! feof($fh)) {
                        $rest = fread($fh, 8192);
                        if ($rest === false || $rest === '') {
                            break;
                        }
                        if (trim($rest, "\0") !== '') {
                            return ['error' => 'non-zero data after tar EOF zero block', 'entries' => []];
                        }
                    }
                    break;
                }

                // Verify 512-byte header checksum (bytes 148..155)
                $chksumRaw = trim(str_replace("\0", '', substr($header, 148, 8)));
                if ($chksumRaw === '' || preg_match('/^[0-7]+$/', $chksumRaw) !== 1) {
                    return ['error' => 'invalid tar header checksum field', 'entries' => []];
                }
                $expectedSum = (int) octdec($chksumRaw);
                $headerForSum = substr($header, 0, 148) . '        ' . substr($header, 156);
                $actualSum = 0;
                for ($i = 0; $i < 512; $i++) {
                    $actualSum += ord($headerForSum[$i]);
                }
                if ($actualSum !== $expectedSum) {
                    return ['error' => 'tar header checksum mismatch', 'entries' => []];
                }

                $nameRaw = substr($header, 0, 100);
                $name = explode("\0", $nameRaw, 2)[0];
                $sizeOctal = trim(str_replace("\0", '', substr($header, 124, 12)));
                if ($sizeOctal !== '' && preg_match('/^[0-7]+$/', $sizeOctal) !== 1) {
                    return ['error' => 'invalid octal size in tar header', 'entries' => []];
                }
                $size = $sizeOctal === '' ? 0 : (int) octdec($sizeOctal);
                $typeFlag = $header[156];
                $prefixRaw = substr($header, 345, 155);
                $prefix = explode("\0", $prefixRaw, 2)[0];
                $fullName = $prefix !== '' ? $prefix . '/' . $name : $name;

                $paddedSize = (int) (ceil($size / 512) * 512);
                $data = $paddedSize > 0 ? fread($fh, $paddedSize) : '';
                if ($paddedSize > 0 && ($data === false || strlen($data) !== $paddedSize)) {
                    return ['error' => 'truncated tar data block', 'entries' => []];
                }
                $payload = $size > 0 && is_string($data) ? substr($data, 0, $size) : '';

                if ($typeFlag === 'g') {
                    $pax = $this->parsePaxRecords($payload);
                    if ($pax['error'] !== null) {
                        return ['error' => 'malformed global PAX header: ' . $pax['error'], 'entries' => []];
                    }
                    foreach (array_keys($pax['records']) as $k) {
                        if ($k !== 'comment') {
                            return ['error' => sprintf('unsupported global PAX override key "%s"', $k), 'entries' => []];
                        }
                    }
                    continue;
                }

                if ($typeFlag === 'x') {
                    $pax = $this->parsePaxRecords($payload);
                    if ($pax['error'] !== null) {
                        return ['error' => 'malformed local PAX header: ' . $pax['error'], 'entries' => []];
                    }
                    $allowedLocalKeys = ['path', 'comment', 'mtime', 'uid', 'gid', 'uname', 'gname'];
                    foreach ($pax['records'] as $k => $v) {
                        if (! in_array($k, $allowedLocalKeys, true)) {
                            return ['error' => sprintf('unsupported local PAX key "%s"', $k), 'entries' => []];
                        }
                        if ($k === 'path') {
                            $nextPaxPath = $v;
                        }
                    }
                    continue;
                }

                if ($typeFlag === 'L') {
                    $nextLongName = rtrim($payload, "\0");
                    continue;
                }

                $resolvedPath = $nextPaxPath ?? $nextLongName ?? $fullName;
                $nextPaxPath = null;
                $nextLongName = null;

                $entries[] = [
                    'path' => $resolvedPath,
                    'typeflag' => $typeFlag,
                ];
            }
        } finally {
            fclose($fh);
        }

        if (! $sawZeroTrailer || $nextPaxPath !== null || $nextLongName !== null) {
            return ['error' => 'incomplete tar trailer or dangling extended header', 'entries' => []];
        }

        return ['error' => null, 'entries' => $entries];
    }

    /**
     * @return array{error: ?string, records: array<string, string>}
     */
    private function parsePaxRecords(string $payload): array
    {
        $records = [];
        $offset = 0;
        $len = strlen($payload);
        while ($offset < $len) {
            $sp = strpos($payload, ' ', $offset);
            if ($sp === false) {
                return ['error' => 'missing length delimiter', 'records' => []];
            }
            $lenStr = substr($payload, $offset, $sp - $offset);
            if ($lenStr === '' || preg_match('/^[0-9]+$/', $lenStr) !== 1) {
                return ['error' => 'invalid record length', 'records' => []];
            }
            $recLen = (int) $lenStr;
            if ($recLen < 5 || $offset + $recLen > $len) {
                return ['error' => 'out-of-bounds record length', 'records' => []];
            }
            $rec = substr($payload, $offset, $recLen);
            if (! str_ends_with($rec, "\n")) {
                return ['error' => 'record missing trailing newline', 'records' => []];
            }
            $body = substr($rec, $sp - $offset + 1, -1);
            $eq = strpos($body, '=');
            if ($eq === false || $eq === 0) {
                return ['error' => 'record missing key=value separator', 'records' => []];
            }
            $records[substr($body, 0, $eq)] = substr($body, $eq + 1);
            $offset += $recLen;
        }

        return ['error' => null, 'records' => $records];
    }

    /**
     * Maps all ten LP §20.2 Release Presentation obligation identifiers to CI §2.5.1
     * minimum proof components (A, A+B, B), explicit evidence, and outcome.
     *
     * @param array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}> $checks
     * @param array<mixed> $claims
     * @return array<string, array{
     *     scope: 'CENTRAL',
     *     minimum_components: 'A'|'A+B'|'B',
     *     status: 'PASS'|'FAIL',
     *     mechanical_checks: list<string>,
     *     semantic_claims: list<string>,
     * }>
     */
    private function buildRpObligations(array $checks, array $claims): array
    {
        $obligations = [];
        foreach (ReleaseContract::RP_OBLIGATION_SPEC as $id => $spec) {
            $allPass = true;
            foreach ($spec['mechanical_checks'] as $checkKey) {
                if (($checks[$checkKey]['status'] ?? 'FAIL') !== 'PASS') {
                    $allPass = false;
                }
            }
            foreach ($spec['semantic_claims'] as $claimKey) {
                if (($claims[$claimKey] ?? null) !== 'CONFIRMED') {
                    $allPass = false;
                }
            }
            $obligations[$id] = [
                'scope' => $spec['scope'],
                'minimum_components' => $spec['minimum_components'],
                'status' => $allPass ? 'PASS' : 'FAIL',
                'mechanical_checks' => $spec['mechanical_checks'],
                'semantic_claims' => $spec['semantic_claims'],
            ];
        }

        return $obligations;
    }

    /**
     * @return array{status: 'PASS'|'FAIL', message: string}
     */
    public function evaluateReadmeIdentity(string $repoPath, string $target): array
    {
        $readmePath = $repoPath . '/README.md';
        if (! file_exists($readmePath)) {
            return [
                'status' => 'FAIL',
                'message' => 'README.md not found.',
            ];
        }

        $readmeContent = (string) file_get_contents($readmePath);
        $hasTargetMention = str_contains($readmeContent, $target);
        $hasExactInstallCmd = (bool) preg_match(
            '/\bcomposer\s+require\s+' . preg_quote(self::EXPECTED_PACKAGE_NAME, '/') . '(?::|\s+)' . preg_quote($target, '/') . '(?=\s|`|$)/',
            $readmeContent,
        );
        $hasFalsePublishedClaim = (bool) preg_match('/(?:^|\n)#[^\n]*Published on Packagist[^\n]*\b' . preg_quote($target, '/') . '\b/i', $readmeContent);

        if (! $hasTargetMention) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('README.md does not reference exact target release identity "%s".', $target),
            ];
        }

        if ($hasFalsePublishedClaim) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('README.md contains unqualified pre-publication availability claim for "%s".', $target),
            ];
        }

        if (! $hasExactInstallCmd) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('README.md does not show an exact installation command for "%s:%s".', self::EXPECTED_PACKAGE_NAME, $target),
            ];
        }

        return [
            'status' => 'PASS',
            'message' => 'README artifact identity and exact installation target verified without false pre-publication assertions.',
        ];
    }

    /**
     * Evaluates structural CHANGELOG allocation (RP-CL-STRUCT, A-only) against
     * CI_WORKFLOW_STANDARD.md §2.5.2 and LIBRARY_PRESENTATION_STANDARD.md §15:
     * - Strips fenced code blocks so examples are not misread as headings.
     * - Rejects dated or status-suffixed target headings (`## [<target>] - YYYY-MM-DD`, `- upcoming`, etc.).
     * - Requires `## [<target>]` to be present, unique, and positioned at the top release position
     *   (immediately after `## [Unreleased]` when present, and before any other versioned heading).
     *
     * @return array{status: 'PASS'|'FAIL', message: string}
     */
    public function evaluateChangelogAllocation(string $repoPath, string $target, bool $unusedNoUnallocated = false): array
    {
        unset($unusedNoUnallocated);
        $changelogPath = $repoPath . '/CHANGELOG.md';
        if (! file_exists($changelogPath)) {
            return [
                'status' => 'FAIL',
                'message' => 'CHANGELOG.md not found.',
            ];
        }

        $rawChangelogContent = (string) file_get_contents($changelogPath);
        $changelogContent = $this->stripFencedCodeBlocks($rawChangelogContent);
        if ($changelogContent === null) {
            return [
                'status' => 'FAIL',
                'message' => 'CHANGELOG.md contains an unclosed or malformed fenced code block.',
            ];
        }

        // Detect improper suffixed or dated headings
        $hasDatedTarget = (bool) preg_match('/^## \[' . preg_quote($target, '/') . '\]\s*-\s*\d{4}-\d{2}-\d{2}/m', $changelogContent);
        $hasSuffixedTarget = (bool) preg_match('/^## \[' . preg_quote($target, '/') . '\]\s*-\s*(upcoming|unreleased|planned)/im', $changelogContent);

        if ($hasDatedTarget) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('CHANGELOG.md target section "[%s]" contains a publication date prior to publication.', $target),
            ];
        }

        if ($hasSuffixedTarget) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('CHANGELOG.md target section "[%s]" must be an exact undated heading without status suffix (e.g. "## [%s]").', $target, $target),
            ];
        }

        preg_match_all('/^## \[([^\]]+)\](.*)$/m', $changelogContent, $headingMatches, PREG_SET_ORDER);
        $unreleasedIndices = [];
        $targetIndices = [];
        $targetTrailingFound = [];
        $versionedHeadings = [];

        foreach ($headingMatches as $idx => $match) {
            $headingName = trim($match[1]);
            $trailing = trim($match[2]);
            if (strcasecmp($headingName, 'Unreleased') === 0 && $trailing === '') {
                $unreleasedIndices[] = $idx;
            } else {
                $versionedHeadings[] = ['idx' => $idx, 'name' => $headingName, 'trailing' => $trailing];
                if ($headingName === $target) {
                    $targetIndices[] = $idx;
                    if ($trailing !== '') {
                        $targetTrailingFound[] = $trailing;
                    }
                }
            }
        }

        if ($targetTrailingFound !== []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('CHANGELOG.md target section "[%s]" must be an exact undated heading without trailing suffix ("%s").', $target, $targetTrailingFound[0]),
            ];
        }

        if (count($unreleasedIndices) > 1) {
            return [
                'status' => 'FAIL',
                'message' => 'CHANGELOG.md contains duplicate "## [Unreleased]" headings.',
            ];
        }

        if ($unreleasedIndices !== [] && $unreleasedIndices[0] !== 0) {
            return [
                'status' => 'FAIL',
                'message' => 'CHANGELOG.md "## [Unreleased]" heading must precede all versioned release headings.',
            ];
        }

        if ($targetIndices === []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('CHANGELOG.md does not contain an allocated undated section for target version "## [%s]".', $target),
            ];
        }

        if (count($targetIndices) > 1) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('CHANGELOG.md contains duplicate target headings for "## [%s]".', $target),
            ];
        }

        $firstVersioned = $versionedHeadings[0] ?? null;
        if ($firstVersioned === null || $firstVersioned['idx'] !== $targetIndices[0]) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('CHANGELOG.md target heading "## [%s]" must be in the top release position (above older releases).', $target),
            ];
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('CHANGELOG undated target section "## [%s]" is unique and correctly positioned.', $target),
        ];
    }

    /**
     * Strips CommonMark-compliant fenced code blocks (backtick or tilde, >= 3 chars, <= 3 leading spaces).
     * Returns null (fail-closed) when a fenced code block is left unclosed at EOF or splitting fails.
     */
    private function stripFencedCodeBlocks(string $markdown): ?string
    {
        $lines = preg_split('/\R/', $markdown);
        if (! is_array($lines)) {
            return null;
        }

        $kept = [];
        $fenceChar = null;
        $fenceLen = 0;

        foreach ($lines as $line) {
            if ($fenceChar === null) {
                // Only 0..3 literal ASCII spaces may precede a fenced code block (a leading tab is 4-column indented code, not a fence).
                if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $open) === 1) {
                    $marker = $open[1];
                    $info = $open[2];
                    $char = $marker[0];
                    if ($char === '`' && str_contains($info, '`')) {
                        $kept[] = $line;
                        continue;
                    }
                    $fenceChar = $char;
                    $fenceLen = strlen($marker);
                    continue;
                }
                $kept[] = $line;
                continue;
            }

            if (preg_match('/^ {0,3}(`{3,}|~{3,})[ \t]*$/', $line, $close) === 1) {
                $closeMarker = $close[1];
                if ($closeMarker[0] === $fenceChar && strlen($closeMarker) >= $fenceLen) {
                    $fenceChar = null;
                    $fenceLen = 0;
                }
            }
        }

        if ($fenceChar !== null) {
            return null;
        }

        return implode("\n", $kept);
    }

    /**
     * @return array{status: 'PASS'|'FAIL', message: string}
     */
    public function evaluateSecurityLifecycle(string $repoPath, string $target): array
    {
        $securityPath = $repoPath . '/SECURITY.md';
        if (! file_exists($securityPath)) {
            return [
                'status' => 'FAIL',
                'message' => 'SECURITY.md not found.',
            ];
        }

        $securityContent = (string) file_get_contents($securityPath);
        $isPrerelease = str_contains($target, '-');
        $promisesPrereleaseSupport = $isPrerelease && (bool) preg_match('/\|[ ]*' . preg_quote($target, '/') . '[ ]*\|[ ]*:white_check_mark:[ ]*\|/i', $securityContent);

        if ($promisesPrereleaseSupport) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('SECURITY.md falsely promises active Stable support for pre-release target "%s".', $target),
            ];
        }

        return [
            'status' => 'PASS',
            'message' => 'SECURITY.md lifecycle and pre-release support semantics verified.',
        ];
    }

    /**
     * Validates canonical semantic review evidence.
     *
     * Schema requirements:
     * - schema_version: "1.0.0"
     * - target: exact SemVer target
     * - candidate_sha: exact 40-hex commit SHA
     * - reviewer: non-empty string
     * - reviewed_at: strict UTC timestamp (YYYY-MM-DDTHH:MM:SSZ); when $qualificationStartedAt is
     *   given it MUST NOT be later than it (the review must already exist when RAV consumes it)
     * - disposition: "APPROVED"
     * - claims: array containing all 9 REQUIRED_SEMANTIC_CLAIMS confirmed as "CONFIRMED"
     *
     * @param array<string, string> $contentManifest
     * @param array<string, mixed> $archiveDetails
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array<string, mixed>}
     */
    public function evaluateSemanticReviewEvidence(
        ?string $filePath,
        string $target,
        string $candidateSha,
        ?string $qualificationStartedAt = null,
        string $candidateTreeSha = '',
        array $contentManifest = [],
        array $archiveDetails = [],
    ): array {
        if ($filePath === null || ! file_exists($filePath)) {
            return [
                'status' => 'FAIL',
                'message' => 'Canonical semantic review evidence record is required for qualifying RAV but was not provided or does not exist.',
            ];
        }

        $raw = file_get_contents($filePath);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review evidence file "%s" is not valid JSON.', $filePath),
            ];
        }

        $recordedSchema = is_scalar($data['schema_version'] ?? null) ? (string) $data['schema_version'] : '';
        $recordedPackage = is_scalar($data['package_name'] ?? null) ? (string) $data['package_name'] : '';
        $recordedTarget = is_scalar($data['target'] ?? null) ? (string) $data['target'] : '';
        $recordedSha = is_scalar($data['candidate_sha'] ?? null) ? (string) $data['candidate_sha'] : '';
        $recordedTreeSha = is_scalar($data['candidate_tree_sha'] ?? null) ? (string) $data['candidate_tree_sha'] : '';
        $disposition = is_scalar($data['disposition'] ?? null) ? (string) $data['disposition'] : '';
        $reviewer = is_scalar($data['reviewer'] ?? null) ? (string) $data['reviewer'] : '';
        $reviewedAt = is_scalar($data['reviewed_at'] ?? null) ? (string) $data['reviewed_at'] : '';
        $workRecordRef = is_scalar($data['work_record_ref'] ?? null) ? trim((string) $data['work_record_ref']) : '';
        $collectionSha256 = is_scalar($data['collection_sha256'] ?? null) ? trim((string) $data['collection_sha256']) : '';
        $claims = $data['claims'] ?? null;

        if ($recordedSchema !== self::SEMANTIC_REVIEW_SCHEMA_VERSION) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review evidence schema_version "%s" does not match expected version "%s".', $recordedSchema, self::SEMANTIC_REVIEW_SCHEMA_VERSION),
            ];
        }

        if ($recordedPackage !== self::EXPECTED_PACKAGE_NAME) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review package_name "%s" does not match expected package "%s".', $recordedPackage, self::EXPECTED_PACKAGE_NAME),
            ];
        }

        if ($recordedTarget !== $target) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review target "%s" does not match verification target "%s".', $recordedTarget, $target),
            ];
        }

        if (strtolower($recordedSha) !== strtolower($candidateSha)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review SHA "%s" does not match candidate SHA "%s".', $recordedSha, $candidateSha),
            ];
        }

        if ($candidateTreeSha !== '' && strtolower($recordedTreeSha) !== strtolower($candidateTreeSha)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review candidate_tree_sha "%s" does not match candidate tree SHA "%s".', $recordedTreeSha, $candidateTreeSha),
            ];
        }

        if ($disposition !== 'APPROVED') {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review disposition is "%s", expected "APPROVED".', $disposition),
            ];
        }

        if ($reviewer === '' || $reviewedAt === '') {
            return [
                'status' => 'FAIL',
                'message' => 'Semantic review evidence must include non-empty reviewer identity and reviewed_at timestamp.',
            ];
        }

        if ($workRecordRef === '') {
            return [
                'status' => 'FAIL',
                'message' => 'Semantic review evidence must include non-empty work_record_ref binding to an ordinary work record.',
            ];
        }

        if (! ReleaseContract::isSha256($collectionSha256)) {
            return [
                'status' => 'FAIL',
                'message' => 'Semantic review evidence must include valid 64-hex collection_sha256 binding to mechanical.json.',
            ];
        }
        $expectedCollectionSha = is_string($archiveDetails['collection_sha256'] ?? null) ? $archiveDetails['collection_sha256'] : null;
        if ($expectedCollectionSha !== null && $collectionSha256 !== $expectedCollectionSha) {
            return [
                'status' => 'FAIL',
                'message' => 'Semantic review collection_sha256 does not match the retained mechanical.json collection.',
            ];
        }

        $reviewedInstant = ReleaseContract::parseTimestamp($reviewedAt);
        if ($reviewedInstant === null) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review reviewed_at "%s" is not a strict UTC timestamp (YYYY-MM-DDTHH:MM:SSZ).', $reviewedAt),
            ];
        }
        if ($qualificationStartedAt !== null) {
            $startedInstant = ReleaseContract::parseTimestamp($qualificationStartedAt);
            if ($startedInstant === null || $reviewedInstant > $startedInstant) {
                return [
                    'status' => 'FAIL',
                    'message' => sprintf('Semantic review reviewed_at "%s" is later than the RAV qualification start "%s"; the review did not exist when RAV consumed it.', $reviewedAt, $qualificationStartedAt),
                ];
            }
        }

        if (! is_array($claims)) {
            return [
                'status' => 'FAIL',
                'message' => 'Semantic review evidence claims must be an associative map of confirmed assertions.',
            ];
        }

        $missingClaims = [];
        $unconfirmedClaims = [];
        foreach (self::REQUIRED_SEMANTIC_CLAIMS as $requiredClaim) {
            if (! array_key_exists($requiredClaim, $claims)) {
                $missingClaims[] = $requiredClaim;
            } elseif ($claims[$requiredClaim] !== 'CONFIRMED') {
                $unconfirmedClaims[] = sprintf('%s (value: %s)', $requiredClaim, is_scalar($claims[$requiredClaim]) ? (string) $claims[$requiredClaim] : get_debug_type($claims[$requiredClaim]));
            }
        }

        if ($missingClaims !== []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review evidence is missing required claim(s): %s.', implode(', ', $missingClaims)),
            ];
        }

        if ($unconfirmedClaims !== []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Semantic review evidence contains unconfirmed required claim(s): %s.', implode(', ', $unconfirmedClaims)),
            ];
        }

        $reviewedFiles = $data['reviewed_files'] ?? null;
        $reviewedArchives = $data['reviewed_archives'] ?? null;

        if ($contentManifest !== []) {
            if (! is_array($reviewedFiles) || $reviewedFiles !== $contentManifest) {
                return [
                    'status' => 'FAIL',
                    'message' => 'Semantic review reviewed_files hashes do not match the actual candidate content_manifest.',
                ];
            }
        }

        if ($archiveDetails !== []) {
            $gitArch = is_array($archiveDetails['git_archive'] ?? null) ? $archiveDetails['git_archive'] : [];
            $compArch = is_array($archiveDetails['composer_archive'] ?? null) ? $archiveDetails['composer_archive'] : [];
            if (! is_array($reviewedArchives)) {
                return [
                    'status' => 'FAIL',
                    'message' => 'Semantic review reviewed_archives binding is missing.',
                ];
            }
            $revGitSha = is_string($reviewedArchives['git_archive_sha256'] ?? null) ? $reviewedArchives['git_archive_sha256'] : '';
            $revCompSha = is_string($reviewedArchives['composer_archive_sha256'] ?? null) ? $reviewedArchives['composer_archive_sha256'] : '';
            if (! ReleaseContract::isSha256($revGitSha) || $revGitSha !== ($gitArch['archive_sha256'] ?? '')) {
                return [
                    'status' => 'FAIL',
                    'message' => 'Semantic review reviewed_archives.git_archive_sha256 does not match the candidate git archive.',
                ];
            }
            if (! ReleaseContract::isSha256($revCompSha) || $revCompSha !== ($compArch['archive_sha256'] ?? '')) {
                return [
                    'status' => 'FAIL',
                    'message' => 'Semantic review reviewed_archives.composer_archive_sha256 is invalid or does not match the candidate composer archive.',
                ];
            }
            if (($reviewedArchives['git_archive_hashes'] ?? null) !== ($gitArch['release_facing_hashes'] ?? null)) {
                return [
                    'status' => 'FAIL',
                    'message' => 'Semantic review reviewed_archives.git_archive_hashes do not match the candidate git archive release-facing hashes.',
                ];
            }
            if (($reviewedArchives['composer_archive_hashes'] ?? null) !== ($compArch['release_facing_hashes'] ?? null)) {
                return [
                    'status' => 'FAIL',
                    'message' => 'Semantic review reviewed_archives.composer_archive_hashes do not match the candidate composer archive release-facing hashes.',
                ];
            }
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('Semantic review evidence approved by %s at %s with all %d required claims CONFIRMED.', $reviewer, $reviewedAt, count(self::REQUIRED_SEMANTIC_CLAIMS)),
            'details' => [
                'schema_version' => $recordedSchema,
                'package_name' => $recordedPackage,
                'target' => $recordedTarget,
                'candidate_sha' => $recordedSha,
                'candidate_tree_sha' => $recordedTreeSha,
                'reviewer' => $reviewer,
                'reviewed_at' => $reviewedAt,
                'work_record_ref' => $workRecordRef,
                'collection_sha256' => $collectionSha256,
                'disposition' => $disposition,
                'reviewed_files' => is_array($reviewedFiles) ? $reviewedFiles : [],
                'reviewed_archives' => is_array($reviewedArchives) ? $reviewedArchives : [],
                'claims' => $claims,
                'notes' => is_scalar($data['notes'] ?? null) ? (string) $data['notes'] : null,
            ],
        ];
    }

    /**
     * Verifies delivery-policy governance. For source-only delivery, the Decision,
     * Index and Owner-approval state are proven from the immutable Decision commit.
     *
     * @param array{
     *     decision_id?: string|null,
     *     decision_file?: string|null,
     *     commit_ref?: string|null,
     * }|null $sourceOnlyOptions
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array<string, mixed>|null}
     */
    public function evaluateSourceOnlyPolicy(
        ?array $sourceOnlyOptions,
        string $repoPath,
        string $target,
        string $candidateSha,
        string $deliveryPolicy,
        string $qualificationStartedAt = '',
    ): array {
        if (! in_array($deliveryPolicy, ReleaseContract::DELIVERY_POLICIES, true)) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Unknown delivery policy "%s" (allowed: %s).', $deliveryPolicy, implode(', ', ReleaseContract::DELIVERY_POLICIES)),
            ];
        }

        if ($deliveryPolicy !== 'source-only') {
            return [
                'status' => 'PASS',
                'message' => 'Standard archive distribution (dist) delivery policy verified.',
                'details' => null,
            ];
        }

        if ($sourceOnlyOptions === null) {
            return [
                'status' => 'FAIL',
                'message' => 'Delivery policy is configured as source-only, but no source-only governance parameters were provided.',
            ];
        }

        $result = (new SourceOnlyDecisionVerifier())->qualify(
            new GitRepository($repoPath),
            (string) ($sourceOnlyOptions['decision_id'] ?? ''),
            (string) ($sourceOnlyOptions['decision_file'] ?? ''),
            (string) ($sourceOnlyOptions['commit_ref'] ?? ''),
            $target,
            $candidateSha,
            $qualificationStartedAt !== '' ? $qualificationStartedAt : gmdate('Y-m-d\TH:i:s\Z'),
        );

        return $result;
    }

    /**
     * Builds deterministic SHA-256 content hashes of all required release-facing files and composer.json.
     *
     * @return array<string, string>
     */
    public function buildContentManifest(string $repoPath): array
    {
        return ReleaseContract::buildManifest($repoPath);
    }

    /**
     * Recursively and deterministically hashes a file or directory using SHA-256.
     */
    public function hashPath(string $path): string
    {
        return ReleaseContract::hashPath($path);
    }
}
