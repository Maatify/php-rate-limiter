<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Support\ReleaseVerification;

use RuntimeException;

/**
 * Generic, target-agnostic Published Artifact Verifier.
 *
 * Implements post-publication Published Artifact Verification required by:
 * - CI_WORKFLOW_STANDARD.md §2.6 & §2.7
 * - COMPOSER_PACKAGE_STANDARD.md §26 & §26.1
 * - LIBRARY_PRESENTATION_STANDARD.md §14 & §23
 *
 * Qualifying PAV (`verify()`) requires complete RAV qualification evidence, resolves
 * ONLY from the qualification-bound approved channel, runs Composer in a fully
 * controlled environment, and proves exact version, delivery mode, reference and
 * content from Composer-supported metadata. `inspectPreinstalledFixture()` is
 * test-only and can never produce a qualifying PASS.
 */
final class PublishedArtifactVerifier
{
    /** @var list<string> */
    public const array REQUIRED_INSTALLED_FILES = ReleaseContract::REQUIRED_PATHS;

    public const string DEFAULT_PACKAGE_NAME = ReleaseContract::PACKAGE_NAME;

    /** The install preference the verification contract requires (manifest config AND CLI flag). */
    private const string REQUIRED_PREFERENCE = 'dist';
    private const string PREFER_FLAG = '--prefer-dist';
    public const string EXPECTED_LICENSE = ReleaseContract::LICENSE;

    /**
     * Network transport settings that cannot change repository resolution or install mode;
     * only their NAMES are ever recorded (values may embed credentials).
     *
     * @var list<string>
     */
    private const array TRANSPORT_PASSTHROUGH = [
        'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy',
        'SSL_CERT_FILE', 'SSL_CERT_DIR', 'CURL_CA_BUNDLE',
    ];

    /**
     * @param string $composerBinary Composer executable. Always `composer` in production; tests may
     *                               inject a controlled fake executable to exercise failure paths.
     */
    public function __construct(private readonly string $composerBinary = 'composer') {}

    /**
     * Executes qualifying Published Artifact Verification.
     *
     * @param array{
     *     qualification_evidence_file?: string|null,
     *     qualification_evidence?: array<string, mixed>|null,
     *     package?: string,
     *     target?: string|null,
     *     qualified_sha?: string|null,
     *     composer_repository?: string|null,
     *     repo_path?: string|null,
     *     keep_temp?: bool,
     * } $options
     * @return array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     * }
     */
    public function verify(array $options): array
    {
        $package = trim($options['package'] ?? self::DEFAULT_PACKAGE_NAME);
        $repoPath = $options['repo_path'] ?? (string) realpath(__DIR__ . '/../../..');
        $keepTemp = $options['keep_temp'] ?? false;

        $checks = [];
        $failures = [];
        $audit = $this->emptyAudit();

        $fail = function (string $target, string $sha, string $mode) use (&$checks, &$failures, &$audit, $package): array {
            return $this->buildResult('FAIL', $package, $target, $sha, $mode, '', $audit, $checks, $failures, []);
        };

        // 1. Complete qualification-evidence validation BEFORE any network work
        $evidenceEval = $this->loadAndValidateQualificationEvidence(
            $options['qualification_evidence_file'] ?? null,
            $options['qualification_evidence'] ?? null,
            $options['target'] ?? null,
            $options['qualified_sha'] ?? null,
            $package,
        );
        $checks['qualification_evidence'] = $evidenceEval;
        if ($evidenceEval['status'] === 'FAIL') {
            $failures[] = $evidenceEval['message'];

            return $fail($options['target'] ?? 'UNKNOWN', $options['qualified_sha'] ?? 'UNKNOWN', 'UNRESOLVED');
        }

        /** @var array<string, mixed> $evidence */
        $evidence = $evidenceEval['details']['evidence'] ?? [];
        $target = self::text($evidence, 'target_version');
        $qualifiedSha = self::text($evidence, 'candidate_sha');
        $deliveryPolicy = self::text($evidence, 'delivery_policy');
        $channel = self::text($evidence, 'approved_distribution_channel');
        /** @var array<string, string> $expectedContentManifest */
        $expectedContentManifest = $evidence['content_manifest'];
        /** @var array<string, mixed> $distEvidence */
        $distEvidence = is_array($evidence['distribution_evidence'] ?? null) ? $evidence['distribution_evidence'] : [];
        /** @var array<string, mixed>|null $sourceOnlyEvidence */
        $sourceOnlyEvidence = is_array($evidence['source_only_decision']) ? $evidence['source_only_decision'] : null;
        $audit['effective_repository'] = ReleaseContract::redactUrl($channel);

        // 2. Approved distribution channel is bound to qualification
        $override = $options['composer_repository'] ?? null;
        $channelCheck = $this->evaluateChannelBinding($channel, $override);
        $checks['approved_channel'] = $channelCheck;
        if ($channelCheck['status'] === 'FAIL') {
            $failures[] = $channelCheck['message'];

            return $fail($target, $qualifiedSha, 'UNRESOLVED');
        }

        // 2b. Pre-install channel-corresponding dist hash binding (CI_WORKFLOW_STANDARD.md §2.6)
        /** @var array<string, string>|null $expectedDistHashes */
        $expectedDistHashes = null;
        if ($deliveryPolicy === 'dist') {
            $distBinding = $this->resolveExpectedDistCorrespondence($channel, $distEvidence, $expectedContentManifest);
            $checks['dist_correspondence_binding'] = [
                'status' => $distBinding['status'],
                'message' => $distBinding['message'],
                'details' => $distBinding['details'],
            ];
            if ($distBinding['status'] === 'FAIL' || $distBinding['hashes'] === null) {
                $failures[] = $distBinding['message'];

                return $fail($target, $qualifiedSha, 'UNRESOLVED');
            }
            $expectedDistHashes = $distBinding['hashes'];
        }

        // 3. Source-only historical chain, proven BEFORE installation
        $sourceOnlyCheck = null;
        if ($deliveryPolicy === 'source-only') {
            $git = is_dir($repoPath) ? new GitRepository($repoPath) : null;
            $sourceOnlyCheck = (new SourceOnlyDecisionVerifier())->verifyHistoricalChain($git, $sourceOnlyEvidence ?? [], $target, $qualifiedSha);
            $checks['source_only_decision'] = $sourceOnlyCheck;
            if ($sourceOnlyCheck['status'] === 'FAIL') {
                $failures[] = $sourceOnlyCheck['message'];

                return $fail($target, $qualifiedSha, 'UNRESOLVED');
            }
        }

        $tempRoot = null;
        $observedMode = 'UNKNOWN';
        $installedPath = '';
        $deliveryEvidence = [];

        try {
            // 4. Isolated external Composer resolution & installation
            $tempRoot = $this->createIsolatedEnvironment();
            $audit['isolated_root'] = $tempRoot;
            $audit['isolated_home'] = $tempRoot . '/composer-home';
            $audit['isolated_cache'] = $tempRoot . '/composer-cache';

            // 4a. REQUIRED Composer audit/configuration evidence (fail closed, BEFORE any install)
            $context = $this->prepareComposerContext($tempRoot, $package, $target, $channel, $audit);
            foreach ($context['checks'] as $key => $check) {
                $checks[$key] = $check;
                if ($check['status'] === 'FAIL') {
                    $failures[] = $check['message'];
                }
            }
            if ($context['env'] === null) {
                return $fail($target, $qualifiedSha, 'UNRESOLVED');
            }

            // 4b. Isolated external Composer resolution & installation
            $installResult = $this->runIsolatedComposerInstall($tempRoot, $package, $target, $context['env']);
            $checks['composer_resolution'] = $installResult;
            if ($installResult['status'] === 'FAIL') {
                $failures[] = $installResult['message'];

                return $fail($target, $qualifiedSha, 'UNRESOLVED');
            }

            // 5. Composer-supported package metadata
            try {
                $installedPkg = $this->parseInstalledJson($tempRoot . '/vendor/composer/installed.json', $package);
                $lockPkg = $this->parseComposerLock($tempRoot . '/composer.lock', $package);
            } catch (RuntimeException $e) {
                $checks['installed_metadata'] = ['status' => 'FAIL', 'message' => 'Unable to read Composer installed-package metadata: ' . $e->getMessage()];
                $failures[] = $checks['installed_metadata']['message'];

                return $fail($target, $qualifiedSha, 'UNRESOLVED');
            }

            $versionEval = $this->evaluateResolvedVersion($installedPkg, $lockPkg, $package, $target);
            $checks['resolved_version'] = $versionEval;
            if ($versionEval['status'] === 'FAIL') {
                $failures[] = $versionEval['message'];
            }

            $installedPath = $this->resolveInstalledPath($tempRoot, $installedPkg, $package);
            if ($installedPath === null) {
                $checks['installed_path'] = ['status' => 'FAIL', 'message' => 'Installed package path could not be proven from Composer metadata.'];
                $failures[] = $checks['installed_path']['message'];
                $installedPath = '';
            }

            $metadataEval = $this->evaluateInstalledMetadata($installedPkg, $qualifiedSha, $deliveryPolicy, $sourceOnlyCheck, $lockPkg);
            $observedMode = $metadataEval['mode'];
            $deliveryEvidence = $metadataEval['delivery_evidence'];
            foreach ($metadataEval['checks'] as $key => $check) {
                $checks[$key] = $check;
                if ($check['status'] === 'FAIL') {
                    $failures[] = $check['message'];
                }
            }

            // 6. Installed artifact content
            if ($installedPath !== '') {
                if ($observedMode === 'dist' && $expectedDistHashes === null) {
                    $checks['installed_content'] = [
                        'status' => 'FAIL',
                        'message' => 'Observed dist installation cannot be verified without a pre-install channel-corresponding qualified hash map.',
                    ];
                    $failures[] = $checks['installed_content']['message'];
                } else {
                    $authoritativeManifest = $observedMode === 'dist'
                        ? $expectedDistHashes
                        : $expectedContentManifest;
                    $contentEval = $this->inspectInstalledArtifact($installedPath, $target, $authoritativeManifest);
                    foreach ($contentEval['checks'] as $key => $check) {
                        $checks[$key] = $check;
                        if ($check['status'] === 'FAIL') {
                            $failures[] = $check['message'];
                        }
                    }
                }
            }
        } finally {
            if ($tempRoot !== null && ! $keepTemp) {
                ReleaseContract::removeTree($tempRoot);
            }
        }

        return $this->buildResult(
            $failures === [] ? 'PASS' : 'FAIL',
            $package,
            $target,
            $qualifiedSha,
            $observedMode,
            $installedPath,
            $audit,
            $checks,
            $failures,
            $deliveryEvidence,
        );
    }

    /**
     * Qualifying PAV lifecycle: verification AND durable machine-readable report persistence.
     *
     * The report destination is validated (outside the repository tree) before any network
     * work. PASS is returned only after the complete report has been persisted and read back.
     *
     * @param array{
     *     qualification_evidence_file?: string|null,
     *     qualification_evidence?: array<string, mixed>|null,
     *     package?: string,
     *     target?: string|null,
     *     qualified_sha?: string|null,
     *     composer_repository?: string|null,
     *     repo_path?: string|null,
     *     keep_temp?: bool,
     * } $options
     * @return array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     *     report_path?: string,
     * }
     */
    public function verifyQualifying(array $options, string $reportPath, ?EvidenceWriter $writer = null): array
    {
        $writer ??= new EvidenceWriter();
        $repoPath = $options['repo_path'] ?? (string) realpath(__DIR__ . '/../../..');

        $destination = $writer->resolveDestination($reportPath, $repoPath);
        if ($destination['status'] === 'FAIL') {
            $audit = $this->emptyAudit();

            return $this->buildResult(
                'FAIL',
                trim($options['package'] ?? self::DEFAULT_PACKAGE_NAME),
                $options['target'] ?? 'UNKNOWN',
                $options['qualified_sha'] ?? 'UNKNOWN',
                'UNRESOLVED',
                '',
                $audit,
                ['report_persistence' => ['status' => 'FAIL', 'message' => $destination['message']]],
                [$destination['message']],
                [],
            );
        }

        return $this->finalizePersistence($this->verify($options), $reportPath, $repoPath, $writer);
    }

    /**
     * Makes report persistence part of PAV success. The complete result (PASS or FAIL) is
     * persisted; a PASS survives only if persistence and read-back both succeed.
     *
     * @param array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     * } $result
     * @return array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     *     report_path?: string,
     * }
     */
    public function finalizePersistence(array $result, string $reportPath, string $repoPath, ?EvidenceWriter $writer = null): array
    {
        $writer ??= new EvidenceWriter();
        $written = $writer->write($reportPath, $result, $repoPath);

        if ($written['status'] === 'FAIL') {
            return $this->withPersistenceFailure($result, $written['message']);
        }

        $decoded = json_decode((string) file_get_contents($written['path']), true);
        if (! is_array($decoded) || $decoded !== json_decode((string) json_encode($result), true)) {
            unlink($written['path']);

            return $this->withPersistenceFailure($result, 'Persisted PAV report differs from the generated result.');
        }

        $result['report_path'] = $written['path'];

        return $result;
    }

    /**
     * @param array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     * } $result
     * @return array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     *     report_path?: string,
     * }
     */
    private function withPersistenceFailure(array $result, string $message): array
    {
        $result['status'] = 'FAIL';
        $result['fault_classification'] = 'undetermined';
        $result['checks']['report_persistence'] = ['status' => 'FAIL', 'message' => $message];
        $result['failures'][] = $message;

        return $result;
    }

    /**
     * Test-only inspection of preinstalled fixtures.
     *
     * ALWAYS returns status: 'INSPECTION_ONLY', NEVER qualifying 'PASS'. Fixture and
     * test repositories can never become qualifying publication evidence.
     *
     * @param array{
     *     package?: string,
     *     target: string,
     *     qualified_sha: string,
     *     installed_path: string,
     *     installed_json_path: string,
     *     composer_lock_path?: string|null,
     *     delivery_policy?: string,
     *     source_only_check?: array{status: 'PASS'|'FAIL', message: string}|null,
     *     expected_content_manifest?: array<string, string>|null,
     * } $options
     * @return array{
     *     status: 'INSPECTION_ONLY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     verified_at: string,
     *     delivery_evidence: array<string, mixed>,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     * }
     */
    public function inspectPreinstalledFixture(array $options): array
    {
        $package = trim($options['package'] ?? self::DEFAULT_PACKAGE_NAME);
        $target = trim($options['target']);
        $qualifiedSha = trim($options['qualified_sha']);
        $installedPath = $options['installed_path'];
        $installedJsonPath = $options['installed_json_path'];

        if (! file_exists($installedJsonPath)) {
            throw new RuntimeException('Provided installed_json_path does not exist: ' . $installedJsonPath);
        }
        if (! is_dir($installedPath)) {
            throw new RuntimeException('Provided installed_path does not exist: ' . $installedPath);
        }

        $installedData = $this->parseInstalledJson($installedJsonPath, $package);
        $lockPath = $options['composer_lock_path'] ?? null;
        $lockPkg = $lockPath !== null ? $this->parseComposerLock($lockPath, $package) : null;

        $metadataEval = $this->evaluateInstalledMetadata($installedData, $qualifiedSha, $options['delivery_policy'] ?? 'dist', $options['source_only_check'] ?? null, $lockPkg);
        $versionEval = $this->evaluateResolvedVersion($installedData, $lockPkg, $package, $target);
        $contentEval = $this->inspectInstalledArtifact($installedPath, $target, $options['expected_content_manifest'] ?? null);

        $checks = array_merge(['resolved_version' => $versionEval], $metadataEval['checks'], $contentEval['checks']);
        $failures = [];
        foreach ($checks as $c) {
            if ($c['status'] === 'FAIL') {
                $failures[] = $c['message'];
            }
        }

        return [
            'status' => 'INSPECTION_ONLY',
            'package_name' => $package,
            'target_version' => $target,
            'qualified_sha' => $qualifiedSha,
            'installation_mode' => $metadataEval['mode'],
            'installed_path' => $installedPath,
            'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'delivery_evidence' => $metadataEval['delivery_evidence'],
            'checks' => $checks,
            'failures' => $failures,
        ];
    }

    /**
     * Loads RAV qualification evidence and validates it COMPLETELY against the canonical schema.
     *
     * @param array<string, mixed>|null $rawEvidence
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array{evidence: array<string, mixed>}}
     */
    public function loadAndValidateQualificationEvidence(
        ?string $evidenceFile,
        ?array $rawEvidence,
        ?string $expectedTarget,
        ?string $expectedSha,
        string $expectedPackage,
    ): array {
        if ($rawEvidence !== null) {
            $evidence = $rawEvidence;
        } elseif ($evidenceFile !== null) {
            if (! file_exists($evidenceFile)) {
                return [
                    'status' => 'FAIL',
                    'message' => sprintf('Qualification evidence file "%s" does not exist.', $evidenceFile),
                ];
            }
            $decoded = json_decode((string) file_get_contents($evidenceFile), true);
            if (! is_array($decoded)) {
                return [
                    'status' => 'FAIL',
                    'message' => sprintf('Qualification evidence file "%s" is not valid JSON.', $evidenceFile),
                ];
            }
            /** @var array<string, mixed> $decoded */
            $evidence = $decoded;
        } else {
            return [
                'status' => 'FAIL',
                'message' => 'Qualifying Published Artifact Verification requires authoritative RAV qualification evidence, but none was provided.',
            ];
        }

        $errors = QualificationEvidenceSchema::validate($evidence);
        if ($errors !== []) {
            return [
                'status' => 'FAIL',
                'message' => 'Qualification evidence is incomplete or invalid: ' . implode('; ', $errors) . '.',
            ];
        }

        $evidencePkg = self::text($evidence, 'package_name');
        if ($evidencePkg !== $expectedPackage) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Qualification evidence package "%s" does not match expected package "%s".', $evidencePkg, $expectedPackage),
            ];
        }

        $target = self::text($evidence, 'target_version');
        $sha = self::text($evidence, 'candidate_sha');

        if ($expectedTarget !== null && $expectedTarget !== $target) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Caller target version "%s" does not match qualification evidence target "%s".', $expectedTarget, $target),
            ];
        }

        if ($expectedSha !== null && (! ReleaseContract::isSha($expectedSha) || strtolower($expectedSha) !== strtolower($sha))) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Caller qualified SHA "%s" does not match qualification evidence candidate SHA "%s".', $expectedSha, $sha),
            ];
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('Complete RAV qualification evidence verified for %s at commit %s.', $target, $sha),
            'details' => ['evidence' => $evidence],
        ];
    }

    /**
     * A caller-supplied repository is never evidence: it must equal the qualification-bound channel.
     *
     * @return array{status: 'PASS'|'FAIL', message: string}
     */
    public function evaluateChannelBinding(string $qualifiedChannel, ?string $requestedRepository): array
    {
        if ($requestedRepository !== null) {
            if (
                ! ReleaseContract::isValidChannel($requestedRepository)
                || ReleaseContract::normalizeChannel($requestedRepository) !== ReleaseContract::normalizeChannel($qualifiedChannel)
            ) {
                return [
                    'status' => 'FAIL',
                    'message' => sprintf(
                        'Caller-supplied Composer repository "%s" is not the approved distribution channel bound to qualification ("%s"); it cannot produce qualifying PAV.',
                        ReleaseContract::redactUrl($requestedRepository),
                        ReleaseContract::redactUrl($qualifiedChannel),
                    ),
                ];
            }
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('Resolution is bound to the qualification-approved channel "%s".', ReleaseContract::redactUrl($qualifiedChannel)),
        ];
    }

    /**
     * Determines the expected channel-corresponding qualified hash set for `dist`
     * delivery BEFORE installation from the approved distribution channel and
     * retained qualification evidence (CI_WORKFLOW_STANDARD.md §2.6).
     *
     * @param array<string, mixed> $distEvidence
     * @param array<string, string> $contentManifest
     * @return array{
     *     status: 'PASS'|'FAIL',
     *     message: string,
     *     hashes: array<string, string>|null,
     *     details: array<string, mixed>,
     * }
     */
    public function resolveExpectedDistCorrespondence(
        string $channel,
        array $distEvidence,
        array $contentManifest,
    ): array {
        $normalizedChannel = ReleaseContract::isValidChannel($channel)
            ? ReleaseContract::normalizeChannel($channel)
            : '';
        $expectedChannel = ReleaseContract::normalizeChannel(ReleaseContract::DEFAULT_DISTRIBUTION_CHANNEL);

        if ($normalizedChannel !== $expectedChannel) {
            return [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Cannot determine channel-corresponding qualified dist archive before installation for unrecognized dist channel "%s".',
                    ReleaseContract::redactUrl($channel),
                ),
                'hashes' => null,
                'details' => [
                    'channel' => ReleaseContract::redactUrl($channel),
                    'expected_archive' => null,
                ],
            ];
        }

        $expectedArchiveKey = 'git_archive';
        $channelArchive = is_array($distEvidence[$expectedArchiveKey] ?? null) ? $distEvidence[$expectedArchiveKey] : null;
        $composerArchive = is_array($distEvidence['composer_archive'] ?? null) ? $distEvidence['composer_archive'] : null;

        if ($channelArchive === null || ($channelArchive['archive_verified'] ?? null) !== true) {
            return [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Retained qualification evidence lacks a verified channel-corresponding "%s" record for "%s".',
                    $expectedArchiveKey,
                    ReleaseContract::redactUrl($channel),
                ),
                'hashes' => null,
                'details' => [
                    'channel' => ReleaseContract::redactUrl($channel),
                    'expected_archive' => $expectedArchiveKey,
                ],
            ];
        }

        $channelHashes = $this->extractStringHashMap($channelArchive['release_facing_hashes'] ?? null);
        if ($channelHashes === null || $channelHashes === []) {
            return [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Retained channel-corresponding "%s.release_facing_hashes" is absent, empty, or malformed.',
                    $expectedArchiveKey,
                ),
                'hashes' => null,
                'details' => [
                    'channel' => ReleaseContract::redactUrl($channel),
                    'expected_archive' => $expectedArchiveKey,
                ],
            ];
        }

        if ($contentManifest === [] || $channelHashes !== $contentManifest) {
            return [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Retained channel-corresponding "%s.release_facing_hashes" does not match the qualified content_manifest.',
                    $expectedArchiveKey,
                ),
                'hashes' => null,
                'details' => [
                    'channel' => ReleaseContract::redactUrl($channel),
                    'expected_archive' => $expectedArchiveKey,
                ],
            ];
        }

        $composerHashes = $composerArchive !== null
            ? $this->extractStringHashMap($composerArchive['release_facing_hashes'] ?? null)
            : null;
        $composerParity = $composerArchive !== null
            && ($composerArchive['archive_verified'] ?? null) === true
            && $composerHashes === $channelHashes;

        if (! $composerParity) {
            return [
                'status' => 'FAIL',
                'message' => 'Retained composer_archive.release_facing_hashes is absent, unverified, or contradicts the channel-corresponding qualified hash map.',
                'hashes' => null,
                'details' => [
                    'channel' => ReleaseContract::redactUrl($channel),
                    'expected_archive' => $expectedArchiveKey,
                    'archive_hash_parity' => false,
                ],
            ];
        }

        return [
            'status' => 'PASS',
            'message' => sprintf(
                'Pre-install dist correspondence bound to channel-corresponding "%s" for "%s" (proven identical to qualified composer_archive and content_manifest; reusing single equivalent hash map).',
                $expectedArchiveKey,
                ReleaseContract::redactUrl($channel),
            ),
            'hashes' => $channelHashes,
            'details' => [
                'channel' => ReleaseContract::redactUrl($channel),
                'expected_archive' => $expectedArchiveKey,
                'archive_hash_parity' => true,
                'reused_equivalent_hash_map' => true,
            ],
        ];
    }

    /**
     * @return array<string, string>|null
     */
    private function extractStringHashMap(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $map = [];
        foreach ($value as $path => $hash) {
            if (! is_string($path) || ! is_string($hash) || ! ReleaseContract::isSha256($hash)) {
                return null;
            }
            $map[$path] = $hash;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    public function parseInstalledJson(string $installedJsonPath, string $package): array
    {
        $content = file_get_contents($installedJsonPath);
        if ($content === false) {
            throw new RuntimeException('Unable to read installed.json at: ' . $installedJsonPath);
        }

        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Malformed JSON in installed.json');
        }

        $packages = $decoded['packages'] ?? $decoded;
        if (! is_array($packages)) {
            throw new RuntimeException('Invalid installed.json format: packages list missing.');
        }

        $matches = [];
        foreach ($packages as $pkg) {
            if (is_array($pkg) && ($pkg['name'] ?? null) === $package) {
                /** @var array<string, mixed> $pkg */
                $matches[] = $pkg;
            }
        }

        if ($matches === []) {
            throw new RuntimeException(sprintf('Package "%s" was not found in installed.json packages list.', $package));
        }
        if (count($matches) > 1) {
            throw new RuntimeException(sprintf('Package "%s" appears %d times in installed.json (ambiguous).', $package, count($matches)));
        }

        return $matches[0];
    }

    /**
     * @return array<string, mixed>|null the lock entry, or null when no lock file is available
     */
    public function parseComposerLock(string $lockPath, string $package): ?array
    {
        if (! file_exists($lockPath)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($lockPath), true);
        if (! is_array($decoded) || ! is_array($decoded['packages'] ?? null)) {
            throw new RuntimeException('Malformed composer.lock');
        }

        $matches = [];
        foreach ($decoded['packages'] as $pkg) {
            if (is_array($pkg) && ($pkg['name'] ?? null) === $package) {
                /** @var array<string, mixed> $pkg */
                $matches[] = $pkg;
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf('Package "%s" resolved %d times in composer.lock (expected exactly 1).', $package, count($matches)));
        }

        return $matches[0];
    }

    /**
     * Proves the observed package name and exact version from Composer-supported metadata.
     * The package's own composer.json intentionally has no static version and is never used.
     *
     * @param array<string, mixed> $installedPkg
     * @param array<string, mixed>|null $lockPkg
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array<string, string|null>}
     */
    public function evaluateResolvedVersion(array $installedPkg, ?array $lockPkg, string $package, string $target): array
    {
        $name = is_string($installedPkg['name'] ?? null) ? $installedPkg['name'] : '';
        $version = is_string($installedPkg['version'] ?? null) ? $installedPkg['version'] : '';
        $lockVersion = is_array($lockPkg) && is_string($lockPkg['version'] ?? null) ? $lockPkg['version'] : null;
        $details = [
            'requested_version' => $target,
            'resolved_version' => $version === '' ? null : $version,
            'lock_version' => $lockVersion,
            'installed_package' => $name === '' ? null : $name,
        ];

        if ($name !== $package) {
            return ['status' => 'FAIL', 'message' => sprintf('Observed package "%s" is not the qualified package "%s".', $name, $package), 'details' => $details];
        }
        if ($version === '') {
            return ['status' => 'FAIL', 'message' => 'Composer metadata exposes no observed package version.', 'details' => $details];
        }
        if (ReleaseContract::normalizeVersion($version) !== ReleaseContract::normalizeVersion($target)) {
            return ['status' => 'FAIL', 'message' => sprintf('Observed installed version "%s" is not the exact qualified target "%s".', $version, $target), 'details' => $details];
        }
        if ($lockPkg !== null && ($lockVersion === null || ReleaseContract::normalizeVersion($lockVersion) !== ReleaseContract::normalizeVersion($target))) {
            return ['status' => 'FAIL', 'message' => sprintf('composer.lock resolved version "%s" disagrees with the qualified target "%s".', $lockVersion ?? 'none', $target), 'details' => $details];
        }

        return ['status' => 'PASS', 'message' => sprintf('Composer metadata proves %s resolved exactly to %s.', $package, $version), 'details' => $details];
    }

    /**
     * @param array<string, mixed> $installedPkg
     * @param array{status: 'PASS'|'FAIL', message: string, details?: array<string, mixed>}|null $sourceOnlyCheck
     * @param array<string, mixed>|null $lockPkg
     * @return array{
     *     mode: string,
     *     delivery_evidence: array{
     *         installation_source: string|null,
     *         dist: array{type: ?string, url: ?string, reference: ?string}|null,
     *         source: array{type: ?string, url: ?string, reference: ?string}|null,
     *         resolved_package: mixed,
     *         resolved_version: mixed,
     *         install_path: mixed,
     *     },
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     * }
     */
    public function evaluateInstalledMetadata(
        array $installedPkg,
        string $qualifiedSha,
        string $deliveryPolicy,
        ?array $sourceOnlyCheck,
        ?array $lockPkg = null,
    ): array {
        $checks = [];
        $mode = 'UNKNOWN';

        $dist = $this->describeReference($installedPkg['dist'] ?? null);
        $source = $this->describeReference($installedPkg['source'] ?? null);
        $installSource = $installedPkg['installation-source'] ?? null;
        $evidence = [
            'installation_source' => is_string($installSource) ? $installSource : null,
            'dist' => $dist,
            'source' => $source,
            'resolved_package' => $installedPkg['name'] ?? null,
            'resolved_version' => $installedPkg['version'] ?? null,
            'install_path' => $installedPkg['install-path'] ?? null,
        ];

        // 1. Installation Source Mode Proof
        if (! is_string($installSource) || ! in_array($installSource, ['dist', 'source'], true)) {
            $sourceStr = is_scalar($installSource) ? (string) $installSource : get_debug_type($installSource);
            $checks['installation_mode'] = [
                'status' => 'FAIL',
                'message' => sprintf('Unprovable installation mode: installation-source is "%s", expected "dist" or "source".', $sourceStr),
            ];
        } else {
            $mode = $installSource;
            $distExposed = $dist !== null && $dist['type'] !== null;
            $lockDistExposed = is_array($lockPkg) && is_array($lockPkg['dist'] ?? null) && ($lockPkg['dist']['type'] ?? null) !== null;

            if ($lockPkg !== null && $distExposed !== $lockDistExposed) {
                $checks['installation_mode'] = [
                    'status' => 'FAIL',
                    'message' => 'Ambiguous delivery state: installed.json and composer.lock disagree on whether dist is exposed.',
                ];
            } elseif ($distExposed) {
                // If dist archive was exposed by Composer repository metadata, actual mode MUST be dist
                $checks['installation_mode'] = $mode !== 'dist' ? [
                    'status' => 'FAIL',
                    'message' => 'Dist archive was exposed by Composer repository metadata, but actual installation mode was source (fallback or preference failure is prohibited).',
                ] : [
                    'status' => 'PASS',
                    'message' => 'Verified actual installation mode = dist, matching exposed dist archive.',
                ];
            } elseif ($mode !== 'source') {
                $checks['installation_mode'] = [
                    'status' => 'FAIL',
                    'message' => 'Ambiguous delivery state: dist is not exposed but installation mode is not source.',
                ];
            } elseif ($deliveryPolicy !== 'source-only') {
                $checks['installation_mode'] = [
                    'status' => 'FAIL',
                    'message' => 'Channel exposed no dist archive and source mode was observed, but qualification evidence did not authorize source-only delivery policy.',
                ];
            } else {
                if ($sourceOnlyCheck === null) {
                    $sourceOnlyCheck = [
                        'status' => 'FAIL',
                        'message' => 'Source-only delivery observed without qualification-time source-only Decision evidence.',
                    ];
                }
                $checks['source_only_decision'] = $sourceOnlyCheck;
                if ($sourceOnlyCheck['status'] === 'FAIL') {
                    $checks['installation_mode'] = [
                        'status' => 'FAIL',
                        'message' => 'Source-only delivery observed, but qualification-time Decision record or historical supersession chain is invalid.',
                    ];
                } elseif ($source === null || $source['type'] === null || $source['url'] === null) {
                    $checks['installation_mode'] = [
                        'status' => 'FAIL',
                        'message' => 'Source-only delivery requires the channel to expose source type and URL for the exact version.',
                    ];
                } else {
                    $checks['installation_mode'] = [
                        'status' => 'PASS',
                        'message' => 'Source-only delivery verified: dist absent, source exposed and installed, under the qualification-time approved Decision and a valid historical chain.',
                    ];
                }
            }
        }

        // 2. Qualified Release Reference Correspondence (Must Prove the SHA)
        $observed = $mode === 'dist' ? $dist : ($mode === 'source' ? $source : null);
        $observedRef = $observed['reference'] ?? null;
        $lockObserved = ($lockPkg !== null && ($mode === 'dist' || $mode === 'source'))
            ? $this->describeReference($lockPkg[$mode] ?? null)
            : null;
        $lockRef = $lockObserved['reference'] ?? null;

        if ($observedRef === null || $observedRef === '') {
            $checks['qualified_reference'] = [
                'status' => 'FAIL',
                'message' => 'Installed package metadata does not expose an exact commit or tag reference.',
            ];
        } elseif ($lockPkg !== null && ($mode === 'dist' || $mode === 'source') && ($lockRef === null || $lockRef === '' || strtolower($lockRef) !== strtolower($observedRef))) {
            $checks['qualified_reference'] = [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Contradictory selected-delivery reference between installed.json ("%s") and composer.lock ("%s") for mode "%s".',
                    $observedRef,
                    $lockRef ?? 'missing',
                    $mode,
                ),
            ];
        } elseif (strtolower($observedRef) !== strtolower($qualifiedSha)) {
            $checks['qualified_reference'] = [
                'status' => 'FAIL',
                'message' => sprintf(
                    'Observed package reference "%s" does not prove the qualified release commit SHA "%s". Tag string equality alone is insufficient.',
                    $observedRef,
                    $qualifiedSha,
                ),
            ];
        } else {
            $checks['qualified_reference'] = [
                'status' => 'PASS',
                'message' => sprintf('Observed package reference "%s" proves exact correspondence to qualified release SHA.', $observedRef),
                'details' => ['observed_reference' => $observedRef],
            ];
        }

        return ['mode' => $mode, 'delivery_evidence' => $evidence, 'checks' => $checks];
    }

    /**
     * Inspects installed artifact directory, required files, composer.json manifest,
     * forbidden content, and content hashes against the COMPLETE qualified manifest.
     *
     * @param array<string, string>|null $expectedContentManifest
     * @return array{
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     * }
     */
    public function inspectInstalledArtifact(
        string $installedPath,
        string $target,
        ?array $expectedContentManifest,
    ): array {
        $checks = [];

        if (! is_dir($installedPath)) {
            $checks['installed_path_exists'] = [
                'status' => 'FAIL',
                'message' => sprintf('Installed package directory does not exist: %s.', $installedPath),
            ];

            return ['checks' => $checks];
        }

        $checks['installed_path_exists'] = [
            'status' => 'PASS',
            'message' => sprintf('Installed package path exists: %s.', $installedPath),
        ];

        // 1. Required Files Presence
        $missing = [];
        foreach (self::REQUIRED_INSTALLED_FILES as $file) {
            if (! file_exists($installedPath . '/' . $file)) {
                $missing[] = $file;
            }
        }

        $checks['installed_required_files'] = $missing !== [] ? [
            'status' => 'FAIL',
            'message' => sprintf('Installed artifact is missing required consumer/release-facing files: %s.', implode(', ', $missing)),
            'details' => $missing,
        ] : [
            'status' => 'PASS',
            'message' => 'All required consumer/release-facing files are present in the installed artifact.',
        ];

        // 2. Prohibited content: distribution must not add sensitive/development material
        $prohibited = [];
        foreach (ReleaseContract::listFiles($installedPath) as $file) {
            if (ReleaseContract::isForbiddenDistributionPath($file) || is_link($installedPath . '/' . $file)) {
                $prohibited[] = $file;
            }
        }
        $checks['installed_forbidden_content'] = $prohibited !== [] ? [
            'status' => 'FAIL',
            'message' => sprintf('Installed artifact contains prohibited content: %s.', implode(', ', $prohibited)),
            'details' => $prohibited,
        ] : [
            'status' => 'PASS',
            'message' => 'Installed artifact contains no prohibited sensitive/development material.',
        ];

        // 3. Installed Manifest Integrity
        $installedComposer = $installedPath . '/composer.json';
        if (file_exists($installedComposer)) {
            $parsed = json_decode((string) file_get_contents($installedComposer), true);
            if (! is_array($parsed) || ($parsed['name'] ?? '') !== self::DEFAULT_PACKAGE_NAME) {
                $checks['installed_composer_manifest'] = [
                    'status' => 'FAIL',
                    'message' => 'Installed composer.json is invalid or package name does not match.',
                ];
            } elseif (($parsed['license'] ?? '') !== self::EXPECTED_LICENSE) {
                $licenseVal = $parsed['license'] ?? '';
                $instLicense = is_scalar($licenseVal) ? (string) $licenseVal : '';
                $checks['installed_composer_manifest'] = [
                    'status' => 'FAIL',
                    'message' => sprintf('Installed composer.json license is "%s", expected "%s".', $instLicense, self::EXPECTED_LICENSE),
                ];
            } elseif (array_key_exists('version', $parsed)) {
                $checks['installed_composer_manifest'] = [
                    'status' => 'FAIL',
                    'message' => 'Installed composer.json must not declare a static version property.',
                ];
            } else {
                $checks['installed_composer_manifest'] = [
                    'status' => 'PASS',
                    'message' => 'Installed composer.json manifest verified.',
                ];
            }
        }

        // 4. Installed README Consistency
        $installedReadme = $installedPath . '/README.md';
        if (file_exists($installedReadme)) {
            $checks['installed_readme_identity'] = ! str_contains((string) file_get_contents($installedReadme), $target) ? [
                'status' => 'FAIL',
                'message' => sprintf('Installed README.md does not reference the target version "%s".', $target),
            ] : [
                'status' => 'PASS',
                'message' => 'Installed README.md accurately represents target artifact identity.',
            ];
        }

        // 5. Content Manifest Correspondence against the COMPLETE RAV manifest
        if ($expectedContentManifest === null || $expectedContentManifest === []) {
            $checks['content_manifest_correspondence'] = [
                'status' => 'FAIL',
                'message' => 'No qualified content manifest is available; installed content cannot be verified.',
            ];
        } else {
            $incomplete = array_diff(self::REQUIRED_INSTALLED_FILES, array_keys($expectedContentManifest));
            if ($incomplete !== []) {
                $checks['content_manifest_correspondence'] = [
                    'status' => 'FAIL',
                    'message' => sprintf('Qualified content manifest is incomplete (missing: %s); content correspondence cannot be proven.', implode(', ', $incomplete)),
                ];

                return ['checks' => $checks];
            }

            $hashMismatches = [];
            foreach ($expectedContentManifest as $relPath => $expectedHash) {
                $fullPath = $installedPath . '/' . $relPath;
                if (! file_exists($fullPath)) {
                    $hashMismatches[] = sprintf('%s (missing from installed package)', $relPath);
                    continue;
                }
                $actualHash = ReleaseContract::hashPath($fullPath);
                if ($actualHash !== $expectedHash) {
                    $hashMismatches[] = sprintf('%s (expected %s, got %s)', $relPath, substr($expectedHash, 0, 12), substr($actualHash, 0, 12));
                }
            }

            $checks['content_manifest_correspondence'] = $hashMismatches !== [] ? [
                'status' => 'FAIL',
                'message' => sprintf('Installed artifact content differs from qualified evidence: %s.', implode('; ', $hashMismatches)),
                'details' => $hashMismatches,
            ] : [
                'status' => 'PASS',
                'message' => sprintf('Installed artifact content verified; all %d qualified content hashes match qualification evidence.', count($expectedContentManifest)),
            ];
        }

        return ['checks' => $checks];
    }

    /**
     * Recursively and deterministically hashes a file or directory using SHA-256.
     */
    public function hashPath(string $path): string
    {
        return ReleaseContract::hashPath($path);
    }

    /**
     * Redacts credentials, tokens, and authorization headers from diagnostic strings.
     */
    public function redactSensitiveData(string $text): string
    {
        return ReleaseContract::redactSensitiveData($text);
    }

    /**
     * Builds the minimal, explicit Composer child environment. NOTHING is inherited:
     * every COMPOSER_* / HOME / vendor-dir / root-selection variable is either set to an
     * isolated value here or absent. Only PATH and transport settings are passed through.
     *
     * @param array<string, string> $parentEnv
     * @return array{env: array<string, string>, evidence: array{set: array<string, string>, cleared: list<string>, passthrough: list<string>}}
     */
    public function buildComposerEnvironment(string $root, array $parentEnv): array
    {
        $set = [
            'HOME' => $root . '/home',
            'COMPOSER_HOME' => $root . '/composer-home',
            'COMPOSER_CACHE_DIR' => $root . '/composer-cache',
            'COMPOSER_VENDOR_DIR' => $root . '/vendor',
            'COMPOSER' => $root . '/composer.json',
            'COMPOSER_NO_INTERACTION' => '1',
        ];

        $env = $set;
        $env['PATH'] = $parentEnv['PATH'] ?? '/usr/local/bin:/usr/bin:/bin';

        $passthrough = [];
        foreach (self::TRANSPORT_PASSTHROUGH as $name) {
            if (isset($parentEnv[$name]) && $parentEnv[$name] !== '') {
                $env[$name] = $parentEnv[$name];
                $passthrough[] = $name;
            }
        }

        // Names (never values) of inherited state that is deliberately NOT forwarded:
        // COMPOSER_AUTH, COMPOSER_ROOT_VERSION, COMPOSER_MIRROR_PATH_REPOS, COMPOSER_PREFER_STABLE,
        // COMPOSER_MINIMAL_CHANGES, COMPOSER_WITH_ALL_DEPENDENCIES, COMPOSER_HOME overrides, etc.
        $cleared = [];
        foreach (array_keys($parentEnv) as $name) {
            if ((str_starts_with($name, 'COMPOSER') || in_array($name, ['HOME', 'XDG_CONFIG_HOME', 'XDG_CACHE_HOME', 'XDG_DATA_HOME', 'GIT_CONFIG_GLOBAL', 'GIT_CONFIG_SYSTEM', 'GIT_DIR', 'PHP_INI_SCAN_DIR', 'PHPRC'], true)) && ! isset($set[$name])) {
                $cleared[] = $name;
            }
        }
        sort($cleared);

        return ['env' => $env, 'evidence' => ['set' => $set, 'cleared' => $cleared, 'passthrough' => $passthrough]];
    }

    /**
     * Fresh external consumer manifest. Only the qualification-bound channel is enabled
     * (default Packagist is explicitly disabled so resolution cannot silently use it).
     *
     * @return array{
     *     name: string,
     *     type: string,
     *     require: array<string, string>,
     *     repositories: list<array<string, bool|string>>,
     *     minimum-stability: string,
     *     prefer-stable: bool,
     *     config: array{secure-http: bool, preferred-install: string, allow-plugins: bool, audit: array<string, string>},
     * }
     */
    public function buildConsumerManifest(string $package, string $target, string $channel): array
    {
        return [
            'name' => 'maatify/published-artifact-verification-consumer',
            'type' => 'project',
            'require' => [
                'php' => '>=8.4',
                $package => $target,
            ],
            'repositories' => [
                ['type' => 'composer', 'url' => $channel],
                ['packagist.org' => false],
            ],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => [
                'secure-http' => true,
                'preferred-install' => 'dist',
                'allow-plugins' => false,
                'audit' => [
                    'abandoned' => 'fail',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyAudit(): array
    {
        return [
            'composer_version' => 'NOT_OBSERVED',
            'isolated_root' => '',
            'isolated_home' => '',
            'isolated_cache' => '',
            'effective_repository' => null,
            'prefer_install' => ['requested_flag' => self::PREFER_FLAG, 'configured' => self::REQUIRED_PREFERENCE, 'effective_config' => 'NOT_OBSERVED', 'effective_normalized' => 'NOT_OBSERVED'],
            'controlled_environment' => ['set' => [], 'cleared' => [], 'passthrough' => []],
        ];
    }

    /**
     * @param 'PASS'|'FAIL' $status
     * @param array<string, mixed> $audit
     * @param array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}> $checks
     * @param list<string> $failures
     * @param array<string, mixed> $deliveryEvidence
     * @return array{
     *     status: 'PASS'|'FAIL',
     *     fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null,
     *     publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY',
     *     package_name: string,
     *     target_version: string,
     *     qualified_sha: string,
     *     installation_mode: string,
     *     installed_path: string,
     *     composer_audit: array<string, mixed>,
     *     delivery_evidence: array<string, mixed>,
     *     verified_at: string,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}>,
     *     failures: list<string>,
     * }
     */
    private function buildResult(
        string $status,
        string $package,
        string $target,
        string $sha,
        string $mode,
        string $installedPath,
        array $audit,
        array $checks,
        array $failures,
        array $deliveryEvidence,
    ): array {
        $classification = $this->classifyOutcome($status, $package, $checks);

        return [
            'status' => $status,
            'fault_classification' => $classification['fault_classification'],
            'publication_state_disposition' => $classification['publication_state_disposition'],
            'package_name' => $package,
            'target_version' => $target,
            'qualified_sha' => $sha,
            'installation_mode' => $mode,
            'installed_path' => $installedPath,
            'composer_audit' => $audit,
            'delivery_evidence' => $deliveryEvidence,
            'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'checks' => $checks,
            'failures' => $failures,
        ];
    }

    /**
     * Classifies PAV failure cause strictly on evidence under CI_WORKFLOW_STANDARD.md §2.6:
     * - Without independent corroborating channel/content proof, PAV retains all observed
     *   symptoms and classifies `undetermined` for ordinary operator reconciliation.
     * - `RE-VERIFY`: triggered only on credible contradiction of exact target package availability
     *   (exact package boundary not found on bound channel, or coherent Composer metadata resolved
     *   a different version for the exact package), never on generic 404s, similarly named packages,
     *   missing/ambiguous metadata, or local/tool failures.
     *
     * @param array<string, array{status: 'PASS'|'FAIL', message: string, details?: mixed}> $checks
     * @return array{fault_classification: 'distribution_channel_fault'|'published_content_fault'|'undetermined'|null, publication_state_disposition: 'NO_AUTO_VERDICT'|'RE-VERIFY'}
     */
    private function classifyOutcome(string $status, string $package, array $checks): array
    {
        if ($status === 'PASS') {
            return [
                'fault_classification' => null,
                'publication_state_disposition' => 'NO_AUTO_VERDICT',
            ];
        }

        $failed = [];
        foreach ($checks as $name => $check) {
            if ($check['status'] === 'FAIL') {
                $failed[] = $name;
            }
        }

        $resolutionMsg = $checks['composer_resolution']['message'] ?? '';
        $pkgPattern = preg_quote($package, '/');
        $exactPackageUnavailable = in_array('composer_resolution', $failed, true)
            && preg_match('/(?:could not find package|the requested package|no matching package found for)\s+' . $pkgPattern . '(?=\s|:|$)/i', $resolutionMsg) === 1;

        $coherentVersionMismatch = false;
        if (in_array('resolved_version', $failed, true)) {
            $rvDetails = is_array($checks['resolved_version']['details'] ?? null) ? $checks['resolved_version']['details'] : [];
            $instPkg = is_string($rvDetails['installed_package'] ?? null) ? $rvDetails['installed_package'] : '';
            $resVer = is_string($rvDetails['resolved_version'] ?? null) ? $rvDetails['resolved_version'] : '';
            $lockVer = is_string($rvDetails['lock_version'] ?? null) ? $rvDetails['lock_version'] : null;
            $reqVer = is_string($rvDetails['requested_version'] ?? null) ? $rvDetails['requested_version'] : '';
            if (
                $instPkg === $package
                && $resVer !== ''
                && $reqVer !== ''
                && ($lockVer === null || ReleaseContract::normalizeVersion($lockVer) === ReleaseContract::normalizeVersion($resVer))
                && ReleaseContract::normalizeVersion($resVer) !== ReleaseContract::normalizeVersion($reqVer)
            ) {
                $coherentVersionMismatch = true;
            }
        }

        $disposition = ($exactPackageUnavailable || $coherentVersionMismatch)
            ? 'RE-VERIFY'
            : 'NO_AUTO_VERDICT';

        return [
            'fault_classification' => 'undetermined',
            'publication_state_disposition' => $disposition,
        ];
    }

    /**
     * @return array{type: ?string, url: ?string, reference: ?string}|null
     */
    private function describeReference(mixed $node): ?array
    {
        if (! is_array($node)) {
            return null;
        }
        $str = static fn(string $k): ?string => is_string($node[$k] ?? null) && $node[$k] !== '' ? $node[$k] : null;
        $url = $str('url');

        return ['type' => $str('type'), 'url' => $url === null ? null : ReleaseContract::redactUrl($url), 'reference' => $str('reference')];
    }

    /**
     * @param array<string, mixed> $installedPkg
     */
    private function resolveInstalledPath(string $root, array $installedPkg, string $package): ?string
    {
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return null;
        }
        $rawVendor = $root . '/vendor';
        if (is_link($rawVendor)) {
            return null;
        }
        $vendor = realpath($rawVendor);
        if ($vendor === false || ! str_starts_with($vendor, $realRoot . '/')) {
            return null;
        }
        $cursor = $rawVendor;
        foreach (explode('/', $package) as $segment) {
            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                return null;
            }
        }
        $expected = realpath($root . '/vendor/' . $package);
        if ($expected === false || ! str_starts_with($expected, $vendor . '/')) {
            return null;
        }
        $installPath = $installedPkg['install-path'] ?? null;
        if (! is_string($installPath) || $installPath === '') {
            return $expected;
        }
        if (is_link($rawVendor . '/composer')) {
            return null;
        }
        $rawResolved = $root . '/vendor/composer/' . $installPath;
        if (is_link($rawResolved)) {
            return null;
        }
        $resolved = realpath($rawResolved);
        if (
            $resolved === false
            || ! str_starts_with($resolved, $realRoot . '/')
            || ! str_starts_with($resolved, $vendor . '/')
            || $expected !== $resolved
        ) {
            return null;
        }

        return $resolved;
    }

    private function createIsolatedEnvironment(): string
    {
        $dir = sys_get_temp_dir() . '/maatify-pav-' . bin2hex(random_bytes(6));
        foreach ([$dir, $dir . '/home', $dir . '/composer-home', $dir . '/composer-cache'] as $d) {
            if (! mkdir($d, 0700, true) && ! is_dir($d)) {
                throw new RuntimeException('Unable to create isolated directory: ' . $d);
            }
        }
        // Explicit, empty global configuration: no inherited global Composer policy.
        file_put_contents($dir . '/composer-home/config.json', "{}\n");

        return $dir;
    }

    /**
     * Qualifying Composer version evidence: the command must succeed and an actual
     * `Composer version <x.y.z...>` line must be observed. Nothing is ever recorded as UNKNOWN.
     *
     * @return array{status: 'PASS'|'FAIL', message: string, version?: string}
     */
    public function evaluateComposerVersionEvidence(int $exitCode, string $output): array
    {
        if ($exitCode !== 0) {
            return ['status' => 'FAIL', 'message' => sprintf('Composer version evidence is unavailable: `composer --version` exited with code %d.', $exitCode)];
        }
        if (trim($output) === '') {
            return ['status' => 'FAIL', 'message' => 'Composer version evidence is unavailable: `composer --version` produced no output.'];
        }
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if ((bool) preg_match('/^Composer version \d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?(?:\s.*)?$/D', $line)) {
                $line = substr($this->redactSensitiveData($line), 0, 200);

                return ['status' => 'PASS', 'message' => sprintf('Composer version evidence observed: %s.', $line), 'version' => $line];
            }
        }

        return ['status' => 'FAIL', 'message' => 'Composer version evidence is unusable: no `Composer version <x.y.z>` line was observed.'];
    }

    /**
     * Qualifying effective install-preference evidence, reconciled with the verification
     * contract (manifest configuration AND the `--prefer-dist` flag are both `dist`).
     *
     * Composer may print a plain value (`dist`) or, for a structured setting, a JSON object of
     * pattern => preference. A structured value is acceptable only when it has the catch-all `*`
     * entry and every entry is `dist`. Empty, UNKNOWN, unparseable or contradictory values fail.
     *
     * @return array{status: 'PASS'|'FAIL', message: string, effective?: string}
     */
    public function evaluatePreferredInstallEvidence(int $exitCode, string $output): array
    {
        if ($exitCode !== 0) {
            return ['status' => 'FAIL', 'message' => sprintf('Effective preferred-install evidence is unavailable: `composer config preferred-install` exited with code %d.', $exitCode)];
        }
        $raw = trim($output);
        if ($raw === '') {
            return ['status' => 'FAIL', 'message' => 'Effective preferred-install evidence is empty.'];
        }
        if (strcasecmp($raw, 'UNKNOWN') === 0) {
            return ['status' => 'FAIL', 'message' => 'Effective preferred-install evidence is UNKNOWN, which is not qualifying evidence.'];
        }

        if (str_starts_with($raw, '{')) {
            $decoded = json_decode($raw, true);
            if (! is_array($decoded) || $decoded === [] || ! array_key_exists('*', $decoded)) {
                return ['status' => 'FAIL', 'message' => 'Effective preferred-install evidence is an unparseable or incomplete structured value (catch-all "*" entry required).'];
            }
            foreach ($decoded as $preference) {
                if ($preference !== self::REQUIRED_PREFERENCE) {
                    return ['status' => 'FAIL', 'message' => sprintf('Effective preferred-install configuration contradicts the required "%s" preference.', self::REQUIRED_PREFERENCE)];
                }
            }
        } elseif ($raw !== self::REQUIRED_PREFERENCE) {
            $known = in_array($raw, ['source', 'auto'], true);

            return ['status' => 'FAIL', 'message' => $known
                ? sprintf('Effective preferred-install configuration "%s" contradicts the required "%s" preference.', $raw, self::REQUIRED_PREFERENCE)
                : 'Effective preferred-install evidence is unparseable or unrecognised.'];
        }

        return ['status' => 'PASS', 'message' => sprintf('Effective preferred-install configuration is "%s", matching the manifest setting and the %s flag.', self::REQUIRED_PREFERENCE, self::PREFER_FLAG), 'effective' => substr($raw, 0, 200)];
    }

    /**
     * Writes the consumer manifest, builds the controlled environment and gathers the REQUIRED
     * audit evidence. The environment is returned only when every evidence check passed, so a
     * missing prerequisite fails clearly before any installation is attempted.
     *
     * @param array<string, mixed> $audit
     * @return array{
     *     env: array<string, string>|null,
     *     checks: array<string, array{status: 'PASS'|'FAIL', message: string}>,
     * }
     */
    private function prepareComposerContext(string $root, string $package, string $target, string $channel, array &$audit): array
    {
        $manifest = $this->buildConsumerManifest($package, $target, $channel);
        file_put_contents($root . '/composer.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        /** @var array<string, string> $parentEnv */
        $parentEnv = array_filter(getenv(), 'is_string');
        $controlled = $this->buildComposerEnvironment($root, $parentEnv);
        $env = $controlled['env'];
        $audit['controlled_environment'] = $controlled['evidence'];

        $version = $this->evaluateComposerVersionEvidence(...$this->composer(['--version', '--no-ansi'], $root, $env));
        if ($version['status'] === 'PASS') {
            $audit['composer_version'] = $version['version'] ?? '';
        }

        $prefer = $this->evaluatePreferredInstallEvidence(...$this->composer(['config', '--no-ansi', 'preferred-install'], $root, $env));
        $configured = $manifest['config']['preferred-install'];
        if ($prefer['status'] === 'PASS' && $configured !== self::REQUIRED_PREFERENCE) {
            $prefer = ['status' => 'FAIL', 'message' => 'The consumer manifest does not configure the required dist preference.'];
        }
        if ($prefer['status'] === 'PASS') {
            $audit['prefer_install'] = [
                'requested_flag' => self::PREFER_FLAG,
                'configured' => $configured,
                'effective_config' => $prefer['effective'] ?? '',
                'effective_normalized' => self::REQUIRED_PREFERENCE,
            ];
        }

        $checks = [
            'composer_version_evidence' => ['status' => $version['status'], 'message' => $version['message']],
            'preferred_install_evidence' => ['status' => $prefer['status'], 'message' => $prefer['message']],
        ];

        return [
            'env' => $version['status'] === 'PASS' && $prefer['status'] === 'PASS' ? $env : null,
            'checks' => $checks,
        ];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string} exit code and stdout (stderr is not part of the evidence value)
     */
    private function composer(array $arguments, string $root, array $env): array
    {
        try {
            $result = ProcessRunner::run([$this->composerBinary, ...$arguments], $root, $env, null, false);
        } catch (RuntimeException) {
            return [127, ''];
        }

        return [$result['code'], $result['output']];
    }

    /**
     * @param array<string, string> $env
     * @return array{status: 'PASS'|'FAIL', message: string, details?: array<string, mixed>}
     */
    private function runIsolatedComposerInstall(string $root, string $package, string $target, array $env): array
    {
        $run = ProcessRunner::run(
            [$this->composerBinary, 'update', '--no-interaction', self::PREFER_FLAG, '--no-progress', '--no-plugins', '--no-scripts', '--no-ansi'],
            $root,
            $env,
            null,
            true,
        );

        $cleanOutput = array_map([$this, 'redactSensitiveData'], explode("\n", $run['output']));

        if ($run['code'] !== 0) {
            return [
                'status' => 'FAIL',
                'message' => sprintf('Isolated Composer resolution failed (code %d): %s', $run['code'], implode("\n", array_slice($cleanOutput, -10))),
                'details' => ['output' => $cleanOutput],
            ];
        }

        return [
            'status' => 'PASS',
            'message' => sprintf('Successfully resolved and installed "%s:%s" in isolated environment.', $package, $target),
            'details' => ['output' => $cleanOutput],
        ];
    }
}
