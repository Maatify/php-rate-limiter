<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\ReleaseVerification;

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceFixtures;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ProcessRunner;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\PublishedArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\QualificationEvidenceSchema;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseContract;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseRepositoryFixture;
use PHPUnit\Framework\TestCase;

/**
 * Discriminating controls for DEC-065 and R1 findings F338-01..F338-06
 * (CI_WORKFLOW_STANDARD.md@10.1.0 §§2.5-2.7, TESTING_STANDARD.md@5.1.0 §4.5,
 * LIBRARY_PRESENTATION_STANDARD.md@7.0.1 §20.2).
 */
final class Dec065RavPavRegressionTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/maatify-dec065-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        ReleaseContract::removeTree($this->tempDir);
        parent::tearDown();
    }

    public function testRavProducesDualArchiveHashesAndAllTenRpObligations(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');

            $reviewFile = $repo->semanticReviewFile('1.2.3', $sha);
            $evidenceOut = $this->tempDir . '/out/evidence.json';
            mkdir(dirname($evidenceOut), 0777, true);

            $result = (new ReleaseArtifactVerifier())->verifyQualifying([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $reviewFile,
            ], $evidenceOut);

            self::assertSame('PASS', $result['status'], implode("\n", $result['failures']));
            $ev = $result['qualification_evidence'] ?? [];
            self::assertSame('3.0.0', $ev['schema_version'] ?? null);

            $dist = $ev['distribution_evidence'] ?? null;
            self::assertIsArray($dist);
            $gitArch = $dist['git_archive'] ?? null;
            $compArch = $dist['composer_archive'] ?? null;
            self::assertIsArray($gitArch);
            self::assertIsArray($compArch);
            self::assertSame('git-archive', $gitArch['archive_format'] ?? null);
            self::assertSame('composer-archive', $compArch['archive_format'] ?? null);
            self::assertSame(0, $gitArch['exit_code'] ?? null);
            self::assertSame(0, $compArch['exit_code'] ?? null);
            self::assertTrue(ReleaseContract::isSha256(is_string($gitArch['archive_sha256'] ?? null) ? $gitArch['archive_sha256'] : ''));
            self::assertTrue(ReleaseContract::isSha256(is_string($compArch['archive_sha256'] ?? null) ? $compArch['archive_sha256'] : ''));
            self::assertSame($ev['content_manifest'] ?? null, $compArch['release_facing_hashes'] ?? null);

            $rp = $ev['rp_obligations'] ?? null;
            self::assertIsArray($rp);
            self::assertCount(10, $rp);
            foreach (ReleaseContract::RP_OBLIGATION_SPEC as $id => $spec) {
                $rpEntry = $rp[$id] ?? null;
                self::assertIsArray($rpEntry);
                self::assertSame($spec['scope'], $rpEntry['scope'] ?? null, $id);
                self::assertSame($spec['minimum_components'], $rpEntry['minimum_components'] ?? null, $id);
                self::assertSame($spec['mechanical_checks'], $rpEntry['mechanical_checks'] ?? null, $id);
                self::assertSame($spec['semantic_claims'], $rpEntry['semantic_claims'] ?? null, $id);
                self::assertSame('PASS', $rpEntry['status'] ?? null, $id);
            }
        } finally {
            $repo->cleanup();
        }
    }

    public function testCollectModeRetainsDualArchivesAndMechanicalEvidenceWithoutQualifying(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');

            $collectDir = $this->tempDir . '/collect';
            mkdir($collectDir, 0777, true);
            $mechanicalJson = $collectDir . '/mechanical.json';
            $cli = dirname(__DIR__, 3) . '/scripts/release/verify-release-artifact.php';

            $collectProc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--mode=collect',
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--output-evidence=' . $mechanicalJson,
                '--format=json',
            ]);

            self::assertSame(0, $collectProc['code'], $collectProc['output']);
            self::assertFileExists($mechanicalJson);
            self::assertFileExists($collectDir . '/git-candidate.tar');
            self::assertFileExists($collectDir . '/composer-candidate.tar');

            $collected = json_decode((string) file_get_contents($mechanicalJson), true);
            self::assertIsArray($collected);
            self::assertSame('INSPECTION_ONLY', $collected['status'] ?? null);

            // Bind Lead semantic review to the exact retained collect artifacts and qualify
            $dist = is_array($collected['distribution_evidence'] ?? null) ? $collected['distribution_evidence'] : [];
            $gitArch = is_array($dist['git_archive'] ?? null) ? $dist['git_archive'] : [];
            $compArch = is_array($dist['composer_archive'] ?? null) ? $dist['composer_archive'] : [];

            $reviewPath = $this->tempDir . '/bound-review.json';
            file_put_contents($reviewPath, (string) json_encode([
                'schema_version' => '1.0.0',
                'package_name' => ReleaseContract::PACKAGE_NAME,
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'candidate_tree_sha' => $collected['candidate_tree_sha'] ?? '',
                'reviewer' => 'Lead Reviewer',
                'reviewed_at' => '2026-01-01T00:00:00Z',
                'work_record_ref' => 'https://github.com/Maatify/php-rate-limiter/issues/334#issuecomment-test',
                'disposition' => 'APPROVED',
                'reviewed_files' => $collected['content_manifest'] ?? [],
                'reviewed_archives' => [
                    'git_archive_sha256' => $gitArch['archive_sha256'] ?? '',
                    'composer_archive_sha256' => $compArch['archive_sha256'] ?? '',
                    'git_archive_hashes' => $gitArch['release_facing_hashes'] ?? [],
                    'composer_archive_hashes' => $compArch['release_facing_hashes'] ?? [],
                ],
                'claims' => array_fill_keys(ReleaseContract::REQUIRED_SEMANTIC_CLAIMS, 'CONFIRMED'),
            ], JSON_THROW_ON_ERROR));

            $qualifiedJson = $this->tempDir . '/qualified/evidence.json';
            mkdir(dirname($qualifiedJson), 0777, true);
            $qualifyProc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--semantic-review-file=' . $reviewPath,
                '--reviewed-archives-dir=' . $collectDir,
                '--output-evidence=' . $qualifiedJson,
                '--format=json',
            ]);
            self::assertSame(0, $qualifyProc['code'], $qualifyProc['output']);
            $qualified = json_decode((string) file_get_contents($qualifiedJson), true);
            self::assertIsArray($qualified);
            self::assertSame('PASS', $qualified['status'] ?? null);
        } finally {
            $repo->cleanup();
        }
    }

    public function testQualifyingRavRejectsUnboundOrMismatchedSemanticReview(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');
            $reviewPath = $repo->semanticReviewFile('1.2.3', $sha);
            $review = json_decode((string) file_get_contents($reviewPath), true);
            self::assertIsArray($review);

            // Missing work_record_ref and mismatched reviewed_files must fail RAV
            unset($review['work_record_ref']);
            $badReview1 = $this->tempDir . '/bad-review-1.json';
            file_put_contents($badReview1, (string) json_encode($review, JSON_THROW_ON_ERROR));
            $res1 = (new ReleaseArtifactVerifier())->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $badReview1,
            ]);
            self::assertSame('FAIL', $res1['status']);
            self::assertSame('FAIL', $res1['checks']['semantic_review']['status']);

            $review2 = json_decode((string) file_get_contents($reviewPath), true);
            self::assertIsArray($review2);
            $revArchives = is_array($review2['reviewed_archives'] ?? null) ? $review2['reviewed_archives'] : [];
            $revArchives['git_archive_sha256'] = str_repeat('0', 64);
            $review2['reviewed_archives'] = $revArchives;
            $badReview2 = $this->tempDir . '/bad-review-2.json';
            file_put_contents($badReview2, (string) json_encode($review2, JSON_THROW_ON_ERROR));
            $res2 = (new ReleaseArtifactVerifier())->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $badReview2,
            ]);
            self::assertSame('FAIL', $res2['status']);
            self::assertStringContainsString('git_archive_sha256', $res2['checks']['semantic_review']['message']);
        } finally {
            $repo->cleanup();
        }
    }

    public function testRavFailsWhenComposerArchiveCommandFails(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');

            $failingComposer = $this->tempDir . '/failing-composer';
            file_put_contents($failingComposer, "#!/usr/bin/env bash\nexit 17\n");
            chmod($failingComposer, 0755);

            $result = (new ReleaseArtifactVerifier($failingComposer))->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $repo->semanticReviewFile('1.2.3', $sha),
            ]);

            self::assertSame('FAIL', $result['status']);
            self::assertSame('FAIL', $result['checks']['candidate_archive_export']['status']);
            self::assertStringContainsString('composer archive', $result['checks']['candidate_archive_export']['message']);
            $rpDist = $result['rp_obligations']['RP-DIST'] ?? null;
            self::assertIsArray($rpDist);
            self::assertSame('FAIL', $rpDist['status']);
        } finally {
            $repo->cleanup();
        }
    }

    public function testSchemaRejectsContradictoryArchiveHashMapsAndWrongRpMapping(): void
    {
        $ev1 = EvidenceFixtures::validDist('1.2.3');
        $dist = is_array($ev1['distribution_evidence'] ?? null) ? $ev1['distribution_evidence'] : [];
        $comp = is_array($dist['composer_archive'] ?? null) ? $dist['composer_archive'] : [];
        $hashes = is_array($comp['release_facing_hashes'] ?? null) ? $comp['release_facing_hashes'] : [];
        $hashes['README.md'] = str_repeat('f', 64);
        $comp['release_facing_hashes'] = $hashes;
        $dist['composer_archive'] = $comp;
        $ev1['distribution_evidence'] = $dist;

        $errors1 = QualificationEvidenceSchema::validate($ev1);
        self::assertNotSame([], $errors1);
        self::assertStringContainsString('contradicts content_manifest', implode(' | ', $errors1));

        $ev2 = EvidenceFixtures::validDist('1.2.3');
        $rp = is_array($ev2['rp_obligations'] ?? null) ? $ev2['rp_obligations'] : [];
        $rpManifest = is_array($rp['RP-MANIFEST'] ?? null) ? $rp['RP-MANIFEST'] : [];
        $rpManifest['mechanical_checks'] = ['wrong_check'];
        $rp['RP-MANIFEST'] = $rpManifest;
        $ev2['rp_obligations'] = $rp;

        $errors2 = QualificationEvidenceSchema::validate($ev2);
        self::assertNotSame([], $errors2);
        self::assertStringContainsString('mechanical_checks do not match authoritative mapping', implode(' | ', $errors2));
    }

    public function testIncompleteLegacySchema200EvidenceIsRejectedBeforePav(): void
    {
        $legacy = EvidenceFixtures::validDist('1.2.3');
        $legacy['schema_version'] = '2.0.0';
        unset($legacy['rp_obligations']);

        self::assertNotSame([], QualificationEvidenceSchema::validate($legacy));

        $result = (new PublishedArtifactVerifier($this->tempDir . '/never-called'))->verify([
            'qualification_evidence' => $legacy,
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('undetermined', $result['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $result['publication_state_disposition']);
        self::assertSame('FAIL', $result['checks']['qualification_evidence']['status']);
    }

    public function testPavContradictoryEvidenceFailsBeforeComposerWorkWithUndetermined(): void
    {
        $sha = str_repeat('a', 40);
        $fixture = $this->buildInstalledFixture('1.2.3', $sha);
        $marker = $this->tempDir . '/composer-invoked.marker';
        $fakeComposer = $this->buildFakeComposer($fixture, 'ok', $marker);

        $actualManifest = ReleaseContract::buildManifest($fixture . '/vendor/maatify/php-rate-limiter');
        $tampered = $actualManifest;
        $tampered['README.md'] = str_repeat('f', 64);
        $evidence = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest, $tampered);

        $result = (new PublishedArtifactVerifier($fakeComposer))->verify([
            'qualification_evidence' => $evidence,
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('undetermined', $result['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $result['publication_state_disposition']);
        self::assertSame('FAIL', $result['checks']['qualification_evidence']['status']);
        self::assertFileDoesNotExist($marker, 'Composer must not run when qualification evidence is contradictory');
    }

    public function testPavFaultClassificationSeparatesChannelContentAndUndetermined(): void
    {
        $sha = str_repeat('a', 40);
        $fixture = $this->buildInstalledFixture('1.2.3', $sha);
        $actualManifest = ReleaseContract::buildManifest($fixture . '/vendor/maatify/php-rate-limiter');
        $coherentEvidence = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest);

        // 1. Local tool failure -> undetermined, NO_AUTO_VERDICT (never channel fault!)
        $missingBinResult = (new PublishedArtifactVerifier($this->tempDir . '/missing-composer'))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $missingBinResult['status']);
        self::assertSame('undetermined', $missingBinResult['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $missingBinResult['publication_state_disposition']);

        // 2. Installed byte mismatch WITHOUT independent immutable-content confirmation -> undetermined
        $tamperedFixture = $this->buildInstalledFixture('1.2.3', $sha);
        file_put_contents($tamperedFixture . '/vendor/maatify/php-rate-limiter/README.md', "Tampered\ncomposer require maatify/php-rate-limiter:1.2.3\n");
        $fakeOk = $this->buildFakeComposer($tamperedFixture, 'ok');
        $unestablishedMismatch = (new PublishedArtifactVerifier($fakeOk))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $unestablishedMismatch['status']);
        self::assertSame('undetermined', $unestablishedMismatch['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $unestablishedMismatch['publication_state_disposition']);

        // 3. Installed byte mismatch WITH independent immutable-content confirmation -> published_content_fault
        $confirmedMismatch = (new PublishedArtifactVerifier($fakeOk))->verify([
            'qualification_evidence' => $coherentEvidence,
            'immutable_content_confirmed' => true,
        ]);
        self::assertSame('FAIL', $confirmedMismatch['status']);
        self::assertSame('published_content_fault', $confirmedMismatch['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $confirmedMismatch['publication_state_disposition']);

        // 4. Credible availability contradiction ("Could not find package") -> distribution_channel_fault + RE-VERIFY
        $fakeNotFound = $this->buildFakeComposer($fixture, 'resolve-fail');
        $notFoundResult = (new PublishedArtifactVerifier($fakeNotFound))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $notFoundResult['status']);
        self::assertSame('distribution_channel_fault', $notFoundResult['fault_classification']);
        self::assertSame('RE-VERIFY', $notFoundResult['publication_state_disposition']);
    }

    public function testRavRejectsDuplicateTarEntriesSymlinkAndUnexpectedExtraFileInRequiredDir(): void
    {
        $treeDir = $this->tempDir . '/tree';
        $srcDir = $treeDir . '/src';
        mkdir($srcDir, 0777, true);
        file_put_contents($treeDir . '/composer.json', '{"name":"maatify/php-rate-limiter","license":"proprietary"}');
        file_put_contents($srcDir . '/A.php', "<?php\n");

        // Case 1: archive contains an unexpected extra file inside src/
        $archiveSrc = $this->tempDir . '/arch-src';
        mkdir($archiveSrc . '/src', 0777, true);
        copy($treeDir . '/composer.json', $archiveSrc . '/composer.json');
        copy($srcDir . '/A.php', $archiveSrc . '/src/A.php');
        file_put_contents($archiveSrc . '/src/UnexpectedExtra.php', "<?php\n// extra\n");
        $extraTar = $this->tempDir . '/extra.tar';
        ProcessRunner::run(['tar', '-cf', $extraTar, '-C', $archiveSrc, 'composer.json', 'src']);

        $verifier = new ReleaseArtifactVerifier();
        $extractExtra = $this->tempDir . '/extract-extra';
        mkdir($extractExtra, 0777, true);
        $extraInspect = $verifier->inspectTarArchive($extraTar, $extractExtra, $treeDir, ['composer.json', 'src/A.php'], 'test archive', 'git-archive', 'tar', 0);
        self::assertNotSame([], $extraInspect['problems']);
        self::assertStringContainsString('src/UnexpectedExtra.php', implode(' ', $extraInspect['problems']));

        // Case 2: archive contains a symlink -> rejected BEFORE extraction (extract dir remains empty)
        $symSrc = $this->tempDir . '/sym-src';
        mkdir($symSrc . '/src', 0777, true);
        copy($treeDir . '/composer.json', $symSrc . '/composer.json');
        symlink('/etc/passwd', $symSrc . '/src/evil-link');
        $symTar = $this->tempDir . '/sym.tar';
        ProcessRunner::run(['tar', '-cf', $symTar, '-C', $symSrc, 'composer.json', 'src']);

        $extractSym = $this->tempDir . '/extract-sym';
        mkdir($extractSym, 0777, true);
        $symInspect = $verifier->inspectTarArchive($symTar, $extractSym, $treeDir, ['composer.json', 'src/A.php'], 'test archive', 'git-archive', 'tar', 0);
        self::assertNotSame([], $symInspect['problems']);
        self::assertStringContainsString('unsupported entry type', implode(' ', $symInspect['problems']));
        self::assertFileDoesNotExist($extractSym . '/src/evil-link', 'Symlink archive must never be extracted');
    }

    public function testRpClStructEnforcesUniquenessAndPositionWithoutMixingBAndRpInstallRequiresExactCommand(): void
    {
        $verifier = new ReleaseArtifactVerifier();
        $dir = $this->tempDir . '/rp-checks';
        mkdir($dir, 0777, true);

        // Duplicate ## [1.2.3] -> FAIL
        file_put_contents($dir . '/CHANGELOG.md', "## [Unreleased]\n\n## [1.2.3]\n- A\n\n## [1.2.3]\n- B\n");
        $dup = $verifier->evaluateChangelogAllocation($dir, '1.2.3');
        self::assertSame('FAIL', $dup['status']);
        self::assertStringContainsString('duplicate', $dup['message']);

        // Out of order (below 1.0.0) -> FAIL
        file_put_contents($dir . '/CHANGELOG.md', "## [Unreleased]\n\n## [1.0.0]\n- Old\n\n## [1.2.3]\n- New\n");
        $order = $verifier->evaluateChangelogAllocation($dir, '1.2.3');
        self::assertSame('FAIL', $order['status']);
        self::assertStringContainsString('top release position', $order['message']);

        // Without [Unreleased] and without B flag -> RP-CL-STRUCT (A-only) PASSES!
        file_put_contents($dir . '/CHANGELOG.md', "## [1.2.3]\n- New\n\n## [1.0.0]\n- Old\n");
        $noUnreleased = $verifier->evaluateChangelogAllocation($dir, '1.2.3', false);
        self::assertSame('PASS', $noUnreleased['status']);

        // README mentioning 1.2.3 in prose but showing only 1.0.0 install command -> FAIL (RP-INSTALL A)
        file_put_contents($dir . '/README.md', "# Target 1.2.3\n\n```bash\ncomposer require maatify/php-rate-limiter:1.0.0\n```\n");
        $badReadme = $verifier->evaluateReadmeIdentity($dir, '1.2.3');
        self::assertSame('FAIL', $badReadme['status']);
        self::assertStringContainsString('exact installation command', $badReadme['message']);
    }

    private function buildInstalledFixture(string $target, string $sha): string
    {
        $fixture = $this->tempDir . '/fixture-' . bin2hex(random_bytes(4));
        $pkg = $fixture . '/vendor/maatify/php-rate-limiter';
        foreach (['src', 'docs/guides', 'examples', $fixture . '/vendor/composer'] as $d) {
            mkdir(str_starts_with($d, '/') ? $d : $pkg . '/' . $d, 0777, true);
        }
        file_put_contents($pkg . '/composer.json', (string) json_encode(['name' => 'maatify/php-rate-limiter', 'license' => 'proprietary']));
        file_put_contents($pkg . '/README.md', "# php-rate-limiter\ncomposer require maatify/php-rate-limiter:" . $target . "\n");
        foreach (['LICENSE' => 'Proprietary', 'CHANGELOG.md' => '# c', 'SECURITY.md' => '# s', 'RATE_LIMITER_PACKAGE_REFERENCE.md' => '# r', 'docs/guides/USAGE_GUIDE.md' => '# u', 'llms.txt' => 'l', 'src/A.php' => "<?php\n", 'examples/e.php' => "<?php\n"] as $f => $c) {
            file_put_contents($pkg . '/' . $f, $c);
        }
        $dist = ['type' => 'zip', 'url' => 'https://api.example.test/zipball/' . $sha, 'reference' => $sha];
        file_put_contents($fixture . '/vendor/composer/installed.json', (string) json_encode(['packages' => [[
            'name' => 'maatify/php-rate-limiter',
            'version' => $target,
            'installation-source' => 'dist',
            'install-path' => '../maatify/php-rate-limiter',
            'dist' => $dist,
        ]]]));
        file_put_contents($fixture . '/composer.lock', (string) json_encode(['packages' => [[
            'name' => 'maatify/php-rate-limiter',
            'version' => $target,
            'dist' => $dist,
        ]]]));

        return $fixture;
    }

    private function buildFakeComposer(string $fixture, string $updateMode, ?string $markerPath = null): string
    {
        $dir = $this->tempDir . '/fake-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $bin = $dir . '/composer';
        $touchLine = $markerPath !== null ? sprintf('touch "%s"', $markerPath) : ':';
        file_put_contents($bin, sprintf(<<<'BASH'
            #!/usr/bin/env bash
            %s
            case "$1" in
              --version) echo "Composer version 2.10.3 2026-08-27 13:34:23" ;;
              config) echo "dist" ;;
              update)
                if [ "%s" = "resolve-fail" ]; then
                  echo "Could not find package maatify/php-rate-limiter"
                  exit 2
                fi
                cp -R "%s/." "$PWD/" ;;
            esac
            exit 0
            BASH, $touchLine, $updateMode, $fixture));
        chmod($bin, 0755);

        return $bin;
    }
}
