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
 * Discriminating controls for DEC-065 and R1/R2 findings F338-01..F338-06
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
                'reviewed_archives_dir' => $repo->retainedArchivesDir(),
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

            $mech = $ev['mechanical_checks'] ?? null;
            self::assertIsArray($mech);
            self::assertSame('PASS', is_array($mech['candidate_archive_export'] ?? null) ? ($mech['candidate_archive_export']['status'] ?? null) : null);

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

    public function testCollectModeRetainsDualArchivesRefusesCollisionAndQualifiesViaRetainedDir(): void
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

            // Collision: a second collect into the same dir with a new JSON name must FAIL rather than overwrite tarballs
            $collisionProc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--mode=collect',
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--output-evidence=' . $collectDir . '/mechanical-2.json',
                '--format=json',
            ]);
            self::assertNotSame(0, $collisionProc['code']);
            self::assertStringContainsString('Refusing to overwrite', $collisionProc['output']);

            $collected = json_decode((string) file_get_contents($mechanicalJson), true);
            self::assertIsArray($collected);
            self::assertSame('INSPECTION_ONLY', $collected['status'] ?? null);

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

    public function testQualifyingRavRejectsUnboundOrMismatchedSemanticReviewIncludingComposerSha(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');
            $reviewPath = $repo->semanticReviewFile('1.2.3', $sha);
            $review = json_decode((string) file_get_contents($reviewPath), true);
            self::assertIsArray($review);

            // Missing work_record_ref
            unset($review['work_record_ref']);
            $badReview1 = $this->tempDir . '/bad-review-1.json';
            file_put_contents($badReview1, (string) json_encode($review, JSON_THROW_ON_ERROR));
            $res1 = (new ReleaseArtifactVerifier())->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $badReview1,
                'reviewed_archives_dir' => $repo->retainedArchivesDir(),
            ]);
            self::assertSame('FAIL', $res1['status']);
            self::assertSame('FAIL', $res1['checks']['semantic_review']['status']);

            // Mismatched composer_archive_sha256 (unconditional, even without strict flag)
            $review2 = json_decode((string) file_get_contents($reviewPath), true);
            self::assertIsArray($review2);
            $revArchives = is_array($review2['reviewed_archives'] ?? null) ? $review2['reviewed_archives'] : [];
            $revArchives['composer_archive_sha256'] = str_repeat('0', 64);
            $review2['reviewed_archives'] = $revArchives;
            $badReview2 = $this->tempDir . '/bad-review-2.json';
            file_put_contents($badReview2, (string) json_encode($review2, JSON_THROW_ON_ERROR));
            $res2 = (new ReleaseArtifactVerifier())->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $badReview2,
                'reviewed_archives_dir' => $repo->retainedArchivesDir(),
            ]);
            self::assertSame('FAIL', $res2['status']);
            self::assertStringContainsString('composer_archive_sha256', $res2['checks']['semantic_review']['message']);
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

    public function testSchemaRejectsContradictoryArchiveHashesMissingMechanicalLedgerAndComposerShaMismatch(): void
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

        // Missing/failing referenced mechanical check in mechanical_checks
        $ev2 = EvidenceFixtures::validDist('1.2.3');
        $mech = is_array($ev2['mechanical_checks'] ?? null) ? $ev2['mechanical_checks'] : [];
        $mech['package_identity_and_manifest'] = ['status' => 'FAIL', 'message' => 'bad'];
        $ev2['mechanical_checks'] = $mech;

        $errors2 = QualificationEvidenceSchema::validate($ev2);
        self::assertNotSame([], $errors2);
        self::assertStringContainsString('missing or non-PASS mechanical check "package_identity_and_manifest"', implode(' | ', $errors2));

        // Contradictory reviewed composer_archive_sha256 in schema
        $ev3 = EvidenceFixtures::validDist('1.2.3');
        $rev = is_array($ev3['semantic_review'] ?? null) ? $ev3['semantic_review'] : [];
        $revArch = is_array($rev['reviewed_archives'] ?? null) ? $rev['reviewed_archives'] : [];
        $revArch['composer_archive_sha256'] = str_repeat('0', 64);
        $rev['reviewed_archives'] = $revArch;
        $ev3['semantic_review'] = $rev;

        $errors3 = QualificationEvidenceSchema::validate($ev3);
        self::assertNotSame([], $errors3);
        self::assertStringContainsString('composer_archive_sha256 does not match', implode(' | ', $errors3));
    }

    public function testIncompleteLegacySchema200EvidenceIsRejectedBeforePav(): void
    {
        $legacy = EvidenceFixtures::validDist('1.2.3');
        $legacy['schema_version'] = '2.0.0';
        unset($legacy['rp_obligations'], $legacy['mechanical_checks']);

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

    public function testPavFaultClassificationIsConservativeAndEvidenceDriven(): void
    {
        $sha = str_repeat('a', 40);
        $fixture = $this->buildInstalledFixture('1.2.3', $sha);
        $actualManifest = ReleaseContract::buildManifest($fixture . '/vendor/maatify/php-rate-limiter');
        $coherentEvidence = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest);

        // 1. Local tool failure -> undetermined, NO_AUTO_VERDICT
        $missingBinResult = (new PublishedArtifactVerifier($this->tempDir . '/missing-composer'))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $missingBinResult['status']);
        self::assertSame('undetermined', $missingBinResult['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $missingBinResult['publication_state_disposition']);

        // 2. Installed byte mismatch without independent corroboration -> remains undetermined (never guessed!)
        $tamperedFixture = $this->buildInstalledFixture('1.2.3', $sha);
        file_put_contents($tamperedFixture . '/vendor/maatify/php-rate-limiter/README.md', "Tampered\ncomposer require maatify/php-rate-limiter:1.2.3\n");
        $fakeOk = $this->buildFakeComposer($tamperedFixture, 'ok');
        $mismatchResult = (new PublishedArtifactVerifier($fakeOk))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $mismatchResult['status']);
        self::assertSame('undetermined', $mismatchResult['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $mismatchResult['publication_state_disposition']);

        // 3. Exact-package availability contradiction -> RE-VERIFY, but still undetermined (not guessed channel fault)
        $fakeNotFound = $this->buildFakeComposer($fixture, 'resolve-exact-not-found');
        $notFoundResult = (new PublishedArtifactVerifier($fakeNotFound))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $notFoundResult['status']);
        self::assertSame('undetermined', $notFoundResult['fault_classification']);
        self::assertSame('RE-VERIFY', $notFoundResult['publication_state_disposition']);

        // 4. Generic 404 / unrelated dependency error -> NO_AUTO_VERDICT, undetermined
        $fakeGeneric404 = $this->buildFakeComposer($fixture, 'resolve-generic-404');
        $generic404Result = (new PublishedArtifactVerifier($fakeGeneric404))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $generic404Result['status']);
        self::assertSame('undetermined', $generic404Result['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $generic404Result['publication_state_disposition']);

        // 5. Proven channel fallback (dist exposed, source installed) with intact content -> distribution_channel_fault
        $fallbackFixture = $this->buildInstalledFixture('1.2.3', $sha, 'source');
        $fakeFallback = $this->buildFakeComposer($fallbackFixture, 'ok');
        $fallbackResult = (new PublishedArtifactVerifier($fakeFallback))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $fallbackResult['status']);
        self::assertSame('distribution_channel_fault', $fallbackResult['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $fallbackResult['publication_state_disposition']);
    }

    public function testRavLosslesslyRejectsDuplicatesSymlinksUnexpectedOutsideFilesAndChangedNonRequiredBytes(): void
    {
        $treeDir = $this->tempDir . '/tree';
        mkdir($treeDir . '/src', 0777, true);
        mkdir($treeDir . '/docs', 0777, true);
        file_put_contents($treeDir . '/composer.json', '{"name":"maatify/php-rate-limiter","license":"proprietary"}');
        file_put_contents($treeDir . '/src/A.php', "<?php\n");
        file_put_contents($treeDir . '/docs/NOTE.md', "Original note\n");

        $verifier = new ReleaseArtifactVerifier();

        // 1. Unexpected extra file OUTSIDE required paths (extra/Injected.txt) -> FAIL
        $archOutside = $this->tempDir . '/arch-outside';
        mkdir($archOutside . '/src', 0777, true);
        mkdir($archOutside . '/docs', 0777, true);
        mkdir($archOutside . '/extra', 0777, true);
        copy($treeDir . '/composer.json', $archOutside . '/composer.json');
        copy($treeDir . '/src/A.php', $archOutside . '/src/A.php');
        copy($treeDir . '/docs/NOTE.md', $archOutside . '/docs/NOTE.md');
        file_put_contents($archOutside . '/extra/Injected.txt', "unexpected\n");
        $outsideTar = $this->tempDir . '/outside.tar';
        ProcessRunner::run(['tar', '-cf', $outsideTar, '-C', $archOutside, 'composer.json', 'src', 'docs', 'extra']);

        $extract1 = $this->tempDir . '/ex1';
        mkdir($extract1, 0777, true);
        $resOutside = $verifier->inspectTarArchive($outsideTar, $extract1, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resOutside['problems']);
        self::assertStringContainsString('extra/Injected.txt', implode(' ', $resOutside['problems']));

        // 2. Changed included non-required file bytes (docs/NOTE.md) -> FAIL
        $archChanged = $this->tempDir . '/arch-changed';
        mkdir($archChanged . '/src', 0777, true);
        mkdir($archChanged . '/docs', 0777, true);
        copy($treeDir . '/composer.json', $archChanged . '/composer.json');
        copy($treeDir . '/src/A.php', $archChanged . '/src/A.php');
        file_put_contents($archChanged . '/docs/NOTE.md', "Drifted note\n");
        $changedTar = $this->tempDir . '/changed.tar';
        ProcessRunner::run(['tar', '-cf', $changedTar, '-C', $archChanged, 'composer.json', 'src', 'docs']);

        $extract2 = $this->tempDir . '/ex2';
        mkdir($extract2, 0777, true);
        $resChanged = $verifier->inspectTarArchive($changedTar, $extract2, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resChanged['problems']);
        self::assertStringContainsString('docs/NOTE.md', implode(' ', $resChanged['problems']));

        // 3. Actual duplicate tar entry -> rejected BEFORE extraction
        $part1 = $this->tempDir . '/part1.tar';
        $part2 = $this->tempDir . '/part2.tar';
        $dupTar = $this->tempDir . '/dup.tar';
        ProcessRunner::run(['tar', '-cf', $part1, '-C', $treeDir, 'composer.json', 'src']);
        ProcessRunner::run(['tar', '-cf', $part2, '-C', $treeDir, 'composer.json']);
        // Concatenate tar archives (strip trailing 1024-byte EOF zero blocks from part1)
        $p1Bytes = (string) file_get_contents($part1);
        $p1Trimmed = rtrim($p1Bytes, "\0");
        $p1AlignedLen = (int) (ceil(strlen($p1Trimmed) / 512) * 512);
        file_put_contents($dupTar, str_pad($p1Trimmed, $p1AlignedLen, "\0") . (string) file_get_contents($part2));

        $extract3 = $this->tempDir . '/ex3';
        mkdir($extract3, 0777, true);
        $resDup = $verifier->inspectTarArchive($dupTar, $extract3, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resDup['problems']);
        self::assertStringContainsString('duplicate entry', implode(' ', $resDup['problems']));
        self::assertFileDoesNotExist($extract3 . '/composer.json', 'Duplicate tar must never be extracted');

        // 4. Symlink entry -> rejected BEFORE extraction
        $symSrc = $this->tempDir . '/sym-src';
        mkdir($symSrc . '/src', 0777, true);
        copy($treeDir . '/composer.json', $symSrc . '/composer.json');
        symlink('/etc/passwd', $symSrc . '/src/evil-link');
        $symTar = $this->tempDir . '/sym.tar';
        ProcessRunner::run(['tar', '-cf', $symTar, '-C', $symSrc, 'composer.json', 'src']);

        $extract4 = $this->tempDir . '/ex4';
        mkdir($extract4, 0777, true);
        $resSym = $verifier->inspectTarArchive($symTar, $extract4, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resSym['problems']);
        self::assertStringContainsString('unsupported entry type', implode(' ', $resSym['problems']));
        self::assertFileDoesNotExist($extract4 . '/src/evil-link', 'Symlink tar must never be extracted');
    }

    public function testRpClStructEnforcesUniquenessAndPositionWithoutMixingBAndRpInstallRequiresExactCommand(): void
    {
        $verifier = new ReleaseArtifactVerifier();
        $dir = $this->tempDir . '/rp-checks';
        mkdir($dir, 0777, true);

        file_put_contents($dir . '/CHANGELOG.md', "## [Unreleased]\n\n## [1.2.3]\n- A\n\n## [1.2.3]\n- B\n");
        $dup = $verifier->evaluateChangelogAllocation($dir, '1.2.3');
        self::assertSame('FAIL', $dup['status']);
        self::assertStringContainsString('duplicate', $dup['message']);

        file_put_contents($dir . '/CHANGELOG.md', "## [Unreleased]\n\n## [1.0.0]\n- Old\n\n## [1.2.3]\n- New\n");
        $order = $verifier->evaluateChangelogAllocation($dir, '1.2.3');
        self::assertSame('FAIL', $order['status']);
        self::assertStringContainsString('top release position', $order['message']);

        file_put_contents($dir . '/CHANGELOG.md', "## [1.2.3]\n- New\n\n## [1.0.0]\n- Old\n");
        $noUnreleased = $verifier->evaluateChangelogAllocation($dir, '1.2.3', false);
        self::assertSame('PASS', $noUnreleased['status']);

        file_put_contents($dir . '/README.md', "# Target 1.2.3\n\n```bash\ncomposer require maatify/php-rate-limiter:1.0.0\n```\n");
        $badReadme = $verifier->evaluateReadmeIdentity($dir, '1.2.3');
        self::assertSame('FAIL', $badReadme['status']);
        self::assertStringContainsString('exact installation command', $badReadme['message']);
    }

    private function buildInstalledFixture(string $target, string $sha, string $installSource = 'dist'): string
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
            'installation-source' => $installSource,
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
                if [ "%s" = "resolve-exact-not-found" ]; then
                  echo "Could not find package maatify/php-rate-limiter at version 1.2.3"
                  exit 2
                fi
                if [ "%s" = "resolve-generic-404" ]; then
                  echo "The https://repo.example.test/p2/other/dep.json file could not be downloaded (HTTP/2 404)"
                  exit 2
                fi
                cp -R "%s/." "$PWD/" ;;
            esac
            exit 0
            BASH, $touchLine, $updateMode, $updateMode, $fixture));
        chmod($bin, 0755);

        return $bin;
    }
}
