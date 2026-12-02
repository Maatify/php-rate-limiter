<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\ReleaseVerification;

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\PublishedArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseContract;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for TESTING_STANDARD.md §4.5 non-U4-mechanism-dependent specimen classes:
 *  - Qualified Archive Fixture (first Stable 1.2.3) & its README/CHANGELOG/SECURITY mutations
 *  - CommonMark fenced-code-block handling in CHANGELOG allocation (F336-01)
 *  - Accepted: CHANGELOG code example resembling target heading; new target while supported line exists
 *  - Qualifying PAV (`PublishedArtifactVerifier::verify`) after default-branch moves & mismatch failure
 */
final class TestingStandardSpecimenRegressionTest extends TestCase
{
    private string $tempDir;
    private string $repoDir;
    private string $headSha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/ts-specimen-' . bin2hex(random_bytes(6));
        $this->repoDir = $this->tempDir . '/repo';
        mkdir($this->repoDir, 0777, true);

        exec(sprintf('git -C %s init -q', escapeshellarg($this->repoDir)));
        exec(sprintf('git -C %s config user.name "Test"', escapeshellarg($this->repoDir)));
        exec(sprintf('git -C %s config user.email "test@example.com"', escapeshellarg($this->repoDir)));

        $this->populatePresentationRepo($this->repoDir, '1.2.3');
        exec(sprintf('git -C %s add -A && git -C %s commit -q -m "candidate 1.2.3"', escapeshellarg($this->repoDir), escapeshellarg($this->repoDir)));
        $out = [];
        exec(sprintf('git -C %s rev-parse HEAD', escapeshellarg($this->repoDir)), $out);
        $this->headSha = trim($out[0] ?? '');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function testQualifiedStablePresentationFixturePassesRav(): void
    {
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $verifier = new ReleaseArtifactVerifier();
        $result = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testCompetingInstallCommandInReadmePreventsRavPassViaSemanticOrMissingReview(): void
    {
        file_put_contents(
            $this->repoDir . '/README.md',
            "# php-rate-limiter v1.2.3\n\n"
            . "After publication, install with `composer require maatify/php-rate-limiter:1.2.3`.\n"
            . "Or legacy: `composer require maatify/php-rate-limiter:1.2.2`.\n",
        );
        $this->commitRepo('competing install target in readme');

        $verifier = new ReleaseArtifactVerifier();

        // 1. Missing semantic review cannot reach PASS
        $missingResult = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
        ]);
        self::assertSame('FAIL', $missingResult['status']);
        self::assertSame('FAIL', $missingResult['checks']['semantic_review']['status']);

        // 2. Semantic review REJECTED on readme.exact_install_target cannot reach PASS
        $rejectedFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'REJECTED', ['readme.exact_install_target']);
        $rejectedResult = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $rejectedFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);
        self::assertSame('FAIL', $rejectedResult['status']);
        self::assertSame('FAIL', $rejectedResult['checks']['semantic_review']['status']);
        $decodedReview = json_decode((string) file_get_contents($rejectedFile), true);
        self::assertIsArray($decodedReview);
        self::assertIsArray($decodedReview['claims'] ?? null);
        self::assertSame('REJECTED', $decodedReview['claims']['readme.exact_install_target'] ?? null);
        self::assertSame('CONFIRMED', $decodedReview['claims']['security.lifecycle_support_semantics'] ?? null);
    }

    public function testChangelogDatedDuplicateAfterUndatedHeadingFailsChangelogCheck(): void
    {
        file_put_contents(
            $this->repoDir . '/CHANGELOG.md',
            "## [Unreleased]\n\n## [1.2.3]\n- Valid undated entry.\n\n## [1.2.3] - 2026-12-01\n- Dated duplicate.\n",
        );
        $this->commitRepo('dated duplicate changelog heading');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $verifier = new ReleaseArtifactVerifier();
        $result = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('FAIL', $result['checks']['changelog_target_allocation']['status']);
        self::assertStringContainsString('publication date', $result['checks']['changelog_target_allocation']['message']);
    }

    public function testChangelogFourBacktickFenceContainingThreeBackticksDoesNotHideDatedHeading(): void
    {
        file_put_contents(
            $this->repoDir . '/CHANGELOG.md',
            "## [Unreleased]\n\n## [1.2.3]\n- Undated.\n\n"
            . "````markdown\n```\n````\n\n"
            . "## [1.2.3] - 2026-12-01\n- Real dated heading outside fence.\n\n"
            . "```\nexample\n```\n",
        );
        $this->commitRepo('4-backtick fence before dated heading');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('FAIL', $result['checks']['changelog_target_allocation']['status']);
        self::assertStringContainsString('publication date', $result['checks']['changelog_target_allocation']['message']);
    }

    public function testChangelogCodeExampleResemblingTargetHeadingPassesRav(): void
    {
        file_put_contents(
            $this->repoDir . '/CHANGELOG.md',
            "## [Unreleased]\n\n"
            . "Example format:\n"
            . "```markdown\n## [1.2.3] - 2026-01-01\n```\n\n"
            . "## [1.2.3]\n- Actual undated release entry.\n",
        );
        $this->commitRepo('changelog code example');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testChangelogTildeFencedCodeExampleResemblingTargetHeadingPassesRav(): void
    {
        file_put_contents(
            $this->repoDir . '/CHANGELOG.md',
            "## [Unreleased]\n\n"
            . "Example format:\n"
            . "   ~~~markdown\n## [1.2.3] - 2026-01-01\n   ~~~\n\n"
            . "## [1.2.3]\n- Actual undated release entry.\n",
        );
        $this->commitRepo('changelog tilde fence example');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testChangelogUnclosedFenceFailsClosed(): void
    {
        file_put_contents(
            $this->repoDir . '/CHANGELOG.md',
            "## [Unreleased]\n\n## [1.2.3]\n- Valid entry.\n\n```markdown\nunclosed\n",
        );
        $this->commitRepo('unclosed fence in changelog');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('FAIL', $result['checks']['changelog_target_allocation']['status']);
        self::assertStringContainsString('unclosed', $result['checks']['changelog_target_allocation']['message']);
    }

    public function testChangelogTabIndentedFenceDoesNotHideDatedHeading(): void
    {
        file_put_contents(
            $this->repoDir . '/CHANGELOG.md',
            "## [Unreleased]\n\n## [1.2.3]\n- Undated.\n\n"
            . "\t```\n\n"
            . "## [1.2.3] - 2026-12-01\n- Real dated heading outside indented code.\n\n"
            . "\t```\n",
        );
        $this->commitRepo('tab-indented code before dated heading');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('FAIL', $result['checks']['changelog_target_allocation']['status']);
        self::assertStringContainsString('publication date', $result['checks']['changelog_target_allocation']['message']);
    }

    public function testStableSecurityMutationClaimingSupportBeforePublicationPreventsRavPass(): void
    {
        file_put_contents(
            $this->repoDir . '/SECURITY.md',
            "## Supported Versions\n| 1.2.3 | Yes (supported) |\n",
        );
        $this->commitRepo('false stable support before publication');

        $verifier = new ReleaseArtifactVerifier();

        // 1. Missing semantic review cannot reach PASS
        $missingResult = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
        ]);
        self::assertSame('FAIL', $missingResult['status']);
        self::assertSame('FAIL', $missingResult['checks']['semantic_review']['status']);

        // 2. Semantic review REJECTED on security.lifecycle_support_semantics cannot reach PASS
        $rejectedFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'REJECTED', ['security.lifecycle_support_semantics']);
        $rejectedResult = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $rejectedFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);
        self::assertSame('FAIL', $rejectedResult['status']);
        self::assertSame('FAIL', $rejectedResult['checks']['semantic_review']['status']);
        $decodedReview = json_decode((string) file_get_contents($rejectedFile), true);
        self::assertIsArray($decodedReview);
        self::assertIsArray($decodedReview['claims'] ?? null);
        self::assertSame('REJECTED', $decodedReview['claims']['security.lifecycle_support_semantics'] ?? null);
        self::assertSame('CONFIRMED', $decodedReview['claims']['readme.exact_install_target'] ?? null);
    }

    public function testFirstStableArtifactWithDatedHistoricalRcInstallBlockPassesRav(): void
    {
        file_put_contents(
            $this->repoDir . '/README.md',
            "# php-rate-limiter v1.2.3\n\n"
            . "After publication, install with `composer require maatify/php-rate-limiter:1.2.3`.\n\n"
            . "Latest published pre-release (2026-10-07): `composer require maatify/php-rate-limiter:1.0.0-rc.3`.\n",
        );
        $this->commitRepo('first stable with dated historical RC install block');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testNewTargetWhileSupportedLineExistsInSecurityPassesRav(): void
    {
        $this->populatePresentationRepo($this->repoDir, '2.0.0');
        file_put_contents(
            $this->repoDir . '/SECURITY.md',
            "## Supported Versions\n"
            . "| 1.x | Yes (active security support) |\n"
            . "| 2.0.0 | Release target (unpublished; support starts after publication) |\n",
        );
        $this->commitRepo('new target while 1.x supported');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '2.0.0', $this->headSha, 'APPROVED');

        $result = (new ReleaseArtifactVerifier())->verify([
            'target' => '2.0.0',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testQualifyingPavPassesAfterDefaultBranchMovesAndFailsOnContentMismatch(): void
    {
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');
        $ravResult = (new ReleaseArtifactVerifier())->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
            'reviewed_archives_dir' => $this->tempDir . '/retained',
        ]);
        self::assertSame('PASS', $ravResult['status']);
        $qualifiedSha = $this->headSha;
        $qualificationEvidence = $ravResult['qualification_evidence'] ?? null;
        self::assertIsArray($qualificationEvidence);

        // Snapshot qualified presentation files before moving the live default branch
        $snapshotDir = $this->tempDir . '/qualified-snapshot';
        mkdir($snapshotDir, 0777, true);
        $this->populatePresentationRepo($snapshotDir, '1.2.3');

        // Simulate a later commit on the live default branch after qualification/publication
        file_put_contents($this->repoDir . '/README.md', "# Later default branch edit\n");
        $this->commitRepo('later default branch change');

        // 1. Qualifying PAV PASS with matching qualified hashes & direct isolated_root cleanup check
        $fakeComposerPass = $this->writeFakeComposer($this->tempDir . '/fake-composer-pass.php', $snapshotDir, '1.2.3', $qualifiedSha, false);
        $pavPass = (new PublishedArtifactVerifier($fakeComposerPass))->verify([
            'qualification_evidence' => $qualificationEvidence,
            'repo_path' => $this->repoDir,
        ]);
        $isolatedRootPass = $pavPass['composer_audit']['isolated_root'] ?? null;
        self::assertIsString($isolatedRootPass);
        self::assertNotSame('', $isolatedRootPass);
        self::assertDirectoryDoesNotExist($isolatedRootPass);

        self::assertSame('PASS', $pavPass['status'], (string) json_encode($pavPass));
        self::assertSame('dist', $pavPass['installation_mode']);
        self::assertSame('PASS', $pavPass['checks']['content_manifest_correspondence']['status']);
        self::assertSame('PASS', $pavPass['checks']['resolved_version']['status']);
        self::assertSame('PASS', $pavPass['checks']['qualified_reference']['status']);
        self::assertSame('PASS', $pavPass['checks']['composer_resolution']['status']);

        // 2. Qualifying PAV FAIL when installed README content mismatches qualified hash & direct isolated_root cleanup check
        $fakeComposerFail = $this->writeFakeComposer($this->tempDir . '/fake-composer-fail.php', $snapshotDir, '1.2.3', $qualifiedSha, true);
        $pavFail = (new PublishedArtifactVerifier($fakeComposerFail))->verify([
            'qualification_evidence' => $qualificationEvidence,
            'repo_path' => $this->repoDir,
        ]);
        $isolatedRootFail = $pavFail['composer_audit']['isolated_root'] ?? null;
        self::assertIsString($isolatedRootFail);
        self::assertNotSame('', $isolatedRootFail);
        self::assertDirectoryDoesNotExist($isolatedRootFail);

        self::assertSame('FAIL', $pavFail['status']);
        self::assertSame('FAIL', $pavFail['checks']['content_manifest_correspondence']['status']);
    }

    private function writeFakeComposer(
        string $scriptPath,
        string $snapshotDir,
        string $version,
        string $qualifiedSha,
        bool $mutateReadme,
    ): string {
        $php = <<<'PHP'
#!/usr/bin/env php
<?php
$cmd = $argv[1] ?? '';
if ($cmd === '--version') {
    echo "Composer version 2.10.3 2026-08-27 13:34:23\n";
    exit(0);
}
if ($cmd === 'config' && in_array('preferred-install', $argv, true)) {
    echo "dist\n";
    exit(0);
}
$workDir = getcwd();
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--working-dir=')) {
        $workDir = substr($arg, strlen('--working-dir='));
    }
}
if ($cmd === 'update' || $cmd === 'install') {
    $pkgDir = $workDir . '/vendor/maatify/php-rate-limiter';
    $compDir = $workDir . '/vendor/composer';
    @mkdir($compDir, 0777, true);
    @mkdir($pkgDir, 0777, true);
    $src = __SNAPSHOT_DIR__;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $rel = substr($item->getPathname(), strlen($src) + 1);
        $dst = $pkgDir . '/' . $rel;
        if ($item->isDir()) {
            @mkdir($dst, 0777, true);
        } else {
            @mkdir(dirname($dst), 0777, true);
            copy($item->getPathname(), $dst);
        }
    }
    if (__MUTATE_README__) {
        file_put_contents($pkgDir . '/README.md', "# Mutated installed README\n");
    }
    $pkgMeta = [
        'name' => 'maatify/php-rate-limiter',
        'version' => __VERSION__,
        'installation-source' => 'dist',
        'install-path' => '../maatify/php-rate-limiter',
        'dist' => [
            'type' => 'zip',
            'url' => 'https://api.github.com/repos/Maatify/php-rate-limiter/zipball/' . __SHA__,
            'reference' => __SHA__,
        ],
    ];
    file_put_contents($compDir . '/installed.json', json_encode(['packages' => [$pkgMeta]], JSON_PRETTY_PRINT));
    file_put_contents($workDir . '/composer.lock', json_encode(['packages' => [$pkgMeta]], JSON_PRETTY_PRINT));
}
exit(0);
PHP;
        $code = strtr($php, [
            '__SNAPSHOT_DIR__' => var_export($snapshotDir, true),
            '__VERSION__' => var_export($version, true),
            '__SHA__' => var_export($qualifiedSha, true),
            '__MUTATE_README__' => $mutateReadme ? 'true' : 'false',
        ]);
        file_put_contents($scriptPath, $code);
        chmod($scriptPath, 0755);

        return $scriptPath;
    }

    private function commitRepo(string $message): void
    {
        exec(sprintf('git -C %s add -A && git -C %s commit -q -m %s', escapeshellarg($this->repoDir), escapeshellarg($this->repoDir), escapeshellarg($message)));
        $out = [];
        exec(sprintf('git -C %s rev-parse HEAD', escapeshellarg($this->repoDir)), $out);
        $this->headSha = trim($out[0] ?? '');
    }

    private function populatePresentationRepo(string $dir, string $version): void
    {
        foreach (['src', 'docs/guides', 'examples'] as $sub) {
            if (!is_dir($dir . '/' . $sub)) {
                mkdir($dir . '/' . $sub, 0777, true);
            }
        }

        file_put_contents($dir . '/composer.json', json_encode([
            'name' => 'maatify/php-rate-limiter',
            'license' => 'proprietary',
        ], JSON_PRETTY_PRINT));
        file_put_contents($dir . '/README.md', "# php-rate-limiter v{$version}\n\nAfter publication, install with `composer require maatify/php-rate-limiter:{$version}`.\n");
        file_put_contents($dir . '/LICENSE', 'Maatify Proprietary License');
        file_put_contents($dir . '/CHANGELOG.md', "## [Unreleased]\n\n## [{$version}]\n- Release target change.\n");
        file_put_contents($dir . '/SECURITY.md', "Status: {$version} is a release target. Stable support starts after publication.\n");
        file_put_contents($dir . '/RATE_LIMITER_PACKAGE_REFERENCE.md', '# Package Reference');
        file_put_contents($dir . '/docs/guides/USAGE_GUIDE.md', '# Usage Guide');
        file_put_contents($dir . '/llms.txt', '# LLM Reference');
        file_put_contents($dir . '/src/RateLimiter.php', "<?php\n");
        file_put_contents($dir . '/examples/basic.php', "<?php\n");
    }

    /**
     * @param list<string> $rejectedClaims
     */
    private function writeSemanticReview(string $dir, string $target, string $sha, string $disposition, array $rejectedClaims = []): string
    {
        $path = $dir . '/semantic-review.json';
        $claims = [
            'readme.release_artifact_identity' => 'CONFIRMED',
            'readme.exact_install_target' => 'CONFIRMED',
            'readme.pre_publication_truth' => 'CONFIRMED',
            'presentation.time_scoping' => 'CONFIRMED',
            'changelog.target_allocation' => 'CONFIRMED',
            'changelog.undated_target_preparation' => 'CONFIRMED',
            'changelog.no_unallocated_represented_changes' => 'CONFIRMED',
            'security.lifecycle_support_semantics' => 'CONFIRMED',
            'package_reference.consumer_identity_consistency' => 'CONFIRMED',
        ];
        foreach ($rejectedClaims as $claimKey) {
            $claims[$claimKey] = 'REJECTED';
        }
        $retainDir = $dir . '/retained';
        ReleaseContract::removeTree($retainDir);
        mkdir($retainDir, 0777, true);
        $collected = (new ReleaseArtifactVerifier())->verify([
            'target' => $target,
            'candidate_sha' => $sha,
            'repo_path' => $this->repoDir,
            'is_qualifying' => false,
            'retain_artifacts_dir' => $retainDir,
        ]);
        $mechanicalPath = $retainDir . '/mechanical.json';
        file_put_contents($mechanicalPath, (string) json_encode($collected, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $collectionSha256 = (string) hash_file('sha256', $mechanicalPath);
        $contentManifest = $collected['content_manifest'] ?? [];
        $dist = $collected['distribution_evidence'] ?? [];
        $gitArch = is_array($dist['git_archive'] ?? null) ? $dist['git_archive'] : [];
        $compArch = is_array($dist['composer_archive'] ?? null) ? $dist['composer_archive'] : [];

        file_put_contents($path, json_encode([
            'schema_version' => '1.0.0',
            'package_name' => ReleaseContract::PACKAGE_NAME,
            'target' => $target,
            'candidate_sha' => $sha,
            'candidate_tree_sha' => $collected['candidate_tree_sha'],
            'reviewer' => 'Lead Reviewer <lead@maatify.dev>',
            'reviewed_at' => '2026-12-01T20:00:00Z',
            'work_record_ref' => 'https://github.com/Maatify/php-rate-limiter/issues/334#issuecomment-fixture',
            'collection_sha256' => $collectionSha256,
            'disposition' => $disposition,
            'reviewed_files' => $contentManifest,
            'reviewed_archives' => [
                'git_archive_sha256' => $gitArch['archive_sha256'] ?? str_repeat('0', 64),
                'composer_archive_sha256' => $compArch['archive_sha256'] ?? str_repeat('0', 64),
                'git_archive_hashes' => $gitArch['release_facing_hashes'] ?? $contentManifest,
                'composer_archive_hashes' => $compArch['release_facing_hashes'] ?? $contentManifest,
            ],
            'claims' => $claims,
            'notes' => 'Specimen regression semantic review.',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $path;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        chmod($dir, 0777);
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            if (is_dir($p)) {
                $this->removeDir($p);
            } else {
                chmod($p, 0666);
                unlink($p);
            }
        }
        rmdir($dir);
    }
}
