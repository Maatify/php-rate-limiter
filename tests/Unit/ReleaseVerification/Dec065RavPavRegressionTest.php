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

            // Collision: a second collect into the same dir must FAIL (either EvidenceWriter or existing tarballs)
            $collisionProc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--mode=collect',
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--output-evidence=' . $mechanicalJson,
                '--format=json',
            ], null, null, null, true);
            self::assertNotSame(0, $collisionProc['code']);
            self::assertStringContainsString('already exists', $collisionProc['output']);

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
                'collection_sha256' => (string) hash_file('sha256', $mechanicalJson),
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

            // Absent retained dir on verifyQualifying() must fail closed
            $noRetainedOut = $this->tempDir . '/no-retained/evidence.json';
            mkdir(dirname($noRetainedOut), 0777, true);
            $noRetainedRes = (new ReleaseArtifactVerifier())->verifyQualifying([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $reviewPath,
            ], $noRetainedOut);
            self::assertSame('FAIL', $noRetainedRes['status']);
            self::assertSame('FAIL', $noRetainedRes['checks']['candidate_archive_export']['status']);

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

            // Tamper mechanical.json target_version with unchanged tar hashes -> FAIL
            $mechData = json_decode((string) file_get_contents($mechanicalJson), true);
            self::assertIsArray($mechData);
            $mechData['target_version'] = '9.9.9';
            file_put_contents($mechanicalJson, (string) json_encode($mechData, JSON_THROW_ON_ERROR));
            $tamperedRes = (new ReleaseArtifactVerifier())->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $reviewPath,
                'reviewed_archives_dir' => $collectDir,
            ]);
            self::assertSame('FAIL', $tamperedRes['status']);
            self::assertSame('FAIL', $tamperedRes['checks']['candidate_archive_export']['status']);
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
                'is_qualifying' => false,
            ]);

            self::assertSame('INSPECTION_ONLY', $result['status']);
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
        // Missing/failing non-RP mandatory check (candidate_sha_and_git) must fail schema & before PAV Composer
        $ev4 = EvidenceFixtures::validDist('1.2.3');
        $mech4 = is_array($ev4['mechanical_checks'] ?? null) ? $ev4['mechanical_checks'] : [];
        $mech4['candidate_sha_and_git'] = ['status' => 'FAIL', 'message' => 'dirty'];
        $ev4['mechanical_checks'] = $mech4;

        $errors4 = QualificationEvidenceSchema::validate($ev4);
        self::assertNotSame([], $errors4);
        self::assertStringContainsString('mandatory check "candidate_sha_and_git"', implode(' | ', $errors4));

        $marker = $this->tempDir . '/non-rp-composer.marker';
        $pavFail = (new PublishedArtifactVerifier($this->buildFakeComposer($this->tempDir, 'ok', $marker)))->verify([
            'qualification_evidence' => $ev4,
        ]);
        self::assertSame('FAIL', $pavFail['status']);
        self::assertFileDoesNotExist($marker, 'Composer must not run when mandatory mechanical check failed');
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

        // 4. Similarly named package or generic 404 -> NO_AUTO_VERDICT, undetermined
        $fakeSimilarPkg = $this->buildFakeComposer($fixture, 'resolve-similar-pkg');
        $similarResult = (new PublishedArtifactVerifier($fakeSimilarPkg))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $similarResult['status']);
        self::assertSame('undetermined', $similarResult['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $similarResult['publication_state_disposition']);

        // 5. Observed source fallback without independent cause proof -> undetermined, NO_AUTO_VERDICT
        $fallbackFixture = $this->buildInstalledFixture('1.2.3', $sha, 'source');
        $fakeFallback = $this->buildFakeComposer($fallbackFixture, 'ok');
        $fallbackResult = (new PublishedArtifactVerifier($fakeFallback))->verify([
            'qualification_evidence' => $coherentEvidence,
        ]);
        self::assertSame('FAIL', $fallbackResult['status']);
        self::assertSame('undetermined', $fallbackResult['fault_classification']);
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
        ProcessRunner::run(['tar', '--format=ustar', '-cf', $outsideTar, '-C', $archOutside, 'composer.json', 'src', 'docs', 'extra']);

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
        ProcessRunner::run(['tar', '--format=ustar', '-cf', $changedTar, '-C', $archChanged, 'composer.json', 'src', 'docs']);

        $extract2 = $this->tempDir . '/ex2';
        mkdir($extract2, 0777, true);
        $resChanged = $verifier->inspectTarArchive($changedTar, $extract2, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resChanged['problems']);
        self::assertStringContainsString('docs/NOTE.md', implode(' ', $resChanged['problems']));

        // 3. Actual duplicate tar entry -> rejected BEFORE extraction
        $part1 = $this->tempDir . '/part1.tar';
        $part2 = $this->tempDir . '/part2.tar';
        $dupTar = $this->tempDir . '/dup.tar';
        ProcessRunner::run(['tar', '--format=ustar', '-cf', $part1, '-C', $treeDir, 'composer.json', 'src']);
        ProcessRunner::run(['tar', '--format=ustar', '-cf', $part2, '-C', $treeDir, 'composer.json']);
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
        ProcessRunner::run(['tar', '--format=ustar', '-cf', $symTar, '-C', $symSrc, 'composer.json', 'src']);

        $extract4 = $this->tempDir . '/ex4';
        mkdir($extract4, 0777, true);
        $resSym = $verifier->inspectTarArchive($symTar, $extract4, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resSym['problems']);
        self::assertStringContainsString('unsupported entry type', implode(' ', $resSym['problems']));
        self::assertFileDoesNotExist($extract4 . '/src/evil-link', 'Symlink tar must never be extracted');

        // 5. Global PAX ("g") path= override -> rejected BEFORE extraction (no extractor disagreement)
        $paxGlobalTar = $this->tempDir . '/global-pax.tar';
        $paxPayload = "18 path=other.txt\n";
        $paxArchiveBytes = $this->buildRawTarBlock('pax_global_header', 'g', $paxPayload)
            . $this->buildRawTarBlock('original.txt', '0', 'test')
            . str_repeat("\0", 1024);
        file_put_contents($paxGlobalTar, $paxArchiveBytes);

        $extract5 = $this->tempDir . '/ex5';
        mkdir($extract5, 0777, true);
        $resGlobalPax = $verifier->inspectTarArchive($paxGlobalTar, $extract5, $treeDir, ['composer.json', 'src/A.php'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resGlobalPax['problems']);
        self::assertStringContainsString('unsupported global PAX override', implode(' ', $resGlobalPax['problems']));
        self::assertFileDoesNotExist($extract5 . '/original.txt');
        self::assertFileDoesNotExist($extract5 . '/other.txt');
    }

    private function buildRawTarBlock(string $name, string $typeFlag, string $payload): string
    {
        $size = strlen($payload);
        $header = str_pad(substr($name, 0, 100), 100, "\0")
            . str_pad('0000644', 7, '0', STR_PAD_LEFT) . "\0"
            . str_pad('0000000', 7, '0', STR_PAD_LEFT) . "\0"
            . str_pad('0000000', 7, '0', STR_PAD_LEFT) . "\0"
            . str_pad(decoct($size), 11, '0', STR_PAD_LEFT) . "\0"
            . str_pad(decoct(0), 11, '0', STR_PAD_LEFT) . "\0"
            . '        '
            . $typeFlag
            . str_repeat("\0", 100)
            . "ustar\0" . '00'
            . str_repeat("\0", 32)
            . str_repeat("\0", 32)
            . str_repeat("\0", 8)
            . str_repeat("\0", 8)
            . str_repeat("\0", 155)
            . str_repeat("\0", 12);
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }
        $chk = str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ";
        $header = substr($header, 0, 148) . $chk . substr($header, 156);
        $paddedLen = (int) (ceil($size / 512) * 512);

        return $header . str_pad($payload, $paddedLen, "\0");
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
                if [ "%s" = "resolve-similar-pkg" ]; then
                  echo "Could not find package maatify/php-rate-limiter-extra at version 1.2.3"
                  exit 2
                fi
                cp -R "%s/." "$PWD/" ;;
            esac
            exit 0
            BASH, $touchLine, $updateMode, $updateMode, $fixture));
        chmod($bin, 0755);

        return $bin;
    }

    public function testSchemaRejectsMissingOrMismatchedDistributionCollectionShaBeforePav(): void
    {
        $sha = str_repeat('a', 40);
        $fixture = $this->buildInstalledFixture('1.2.3', $sha);
        $actualManifest = ReleaseContract::buildManifest($fixture . '/vendor/maatify/php-rate-limiter');

        $missing = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest);
        self::assertIsArray($missing['distribution_evidence']);
        unset($missing['distribution_evidence']['collection_sha256']);
        $errorsMissing = QualificationEvidenceSchema::validate($missing);
        self::assertNotSame([], $errorsMissing);
        self::assertStringContainsString('collection_sha256', implode(' | ', $errorsMissing));

        $mismatched = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest);
        self::assertIsArray($mismatched['distribution_evidence']);
        $mismatched['distribution_evidence']['collection_sha256'] = str_repeat('e', 64);
        $errorsMismatch = QualificationEvidenceSchema::validate($mismatched);
        self::assertNotSame([], $errorsMismatch);
        self::assertStringContainsString('collection_sha256', implode(' | ', $errorsMismatch));

        $marker = $this->tempDir . '/r4-collection-sha.marker';
        $pav = (new PublishedArtifactVerifier($this->buildFakeComposer($fixture, 'ok', $marker)))->verify([
            'qualification_evidence' => $mismatched,
        ]);
        self::assertSame('FAIL', $pav['status']);
        self::assertSame('undetermined', $pav['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $pav['publication_state_disposition']);
        self::assertFileDoesNotExist($marker, 'Composer must not run when collection_sha256 bindings conflict');
    }

    public function testQualificationRejectsCollectedDeliveryPolicyFailure(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');
            $collectDir = $this->tempDir . '/r4-collect-dp';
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

            $mech = json_decode((string) file_get_contents($mechanicalJson), true);
            self::assertIsArray($mech);
            $mechChecks = is_array($mech['checks'] ?? null) ? $mech['checks'] : [];
            $mechChecks['delivery_policy'] = ['status' => 'FAIL', 'message' => 'Recorded delivery policy failure'];
            $mech['checks'] = $mechChecks;
            file_put_contents($mechanicalJson, (string) json_encode($mech, JSON_THROW_ON_ERROR));

            $dist = is_array($mech['distribution_evidence'] ?? null) ? $mech['distribution_evidence'] : [];
            $gitArch = is_array($dist['git_archive'] ?? null) ? $dist['git_archive'] : [];
            $compArch = is_array($dist['composer_archive'] ?? null) ? $dist['composer_archive'] : [];
            $reviewPath = $this->tempDir . '/r4-dp-review.json';
            file_put_contents($reviewPath, (string) json_encode([
                'schema_version' => '1.0.0',
                'package_name' => ReleaseContract::PACKAGE_NAME,
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'candidate_tree_sha' => $mech['candidate_tree_sha'] ?? '',
                'reviewer' => 'Lead Reviewer',
                'reviewed_at' => '2026-01-01T00:00:00Z',
                'work_record_ref' => 'https://github.com/Maatify/php-rate-limiter/issues/334#issuecomment-test',
                'collection_sha256' => (string) hash_file('sha256', $mechanicalJson),
                'disposition' => 'APPROVED',
                'reviewed_files' => $mech['content_manifest'] ?? [],
                'reviewed_archives' => [
                    'git_archive_sha256' => $gitArch['archive_sha256'] ?? '',
                    'composer_archive_sha256' => $compArch['archive_sha256'] ?? '',
                    'git_archive_hashes' => $gitArch['release_facing_hashes'] ?? [],
                    'composer_archive_hashes' => $compArch['release_facing_hashes'] ?? [],
                ],
                'claims' => array_fill_keys(ReleaseContract::REQUIRED_SEMANTIC_CLAIMS, 'CONFIRMED'),
            ], JSON_THROW_ON_ERROR));

            $res = (new ReleaseArtifactVerifier())->verify([
                'target' => '1.2.3',
                'candidate_sha' => $sha,
                'repo_path' => $repo->path,
                'semantic_review_file' => $reviewPath,
                'reviewed_archives_dir' => $collectDir,
            ]);
            self::assertSame('FAIL', $res['status']);
            self::assertSame('FAIL', $res['checks']['candidate_archive_export']['status']);
        } finally {
            $repo->cleanup();
        }
    }

    public function testCollectModePersistenceFailurePreservesPreExistingOutputs(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');
            $collectDir = $this->tempDir . '/r4-preserve';
            mkdir($collectDir, 0777, true);
            $preExistingTar = $collectDir . '/git-candidate.tar';
            file_put_contents($preExistingTar, 'PREEXISTING_REVIEWED_ARCHIVE');
            $mechPath = $collectDir . '/mechanical.json';

            $cli = dirname(__DIR__, 3) . '/scripts/release/verify-release-artifact.php';
            $proc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--mode=collect',
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--output-evidence=' . $mechPath,
                '--format=json',
            ]);
            self::assertNotSame(0, $proc['code']);
            self::assertFileExists($preExistingTar);
            self::assertSame('PREEXISTING_REVIEWED_ARCHIVE', file_get_contents($preExistingTar));
        } finally {
            $repo->cleanup();
        }
    }

    public function testEvidenceWriterNoClobberPreservesConcurrentDestinationAfterPreflight(): void
    {
        $outside = $this->tempDir . '/r5-noclobber';
        mkdir($outside, 0777, true);
        $final = $outside . '/mechanical.json';
        $repoRoot = dirname(__DIR__, 3);

        $writer = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceWriter(
            static function () use ($final): void {
                file_put_contents($final, '{"concurrent":"EXISTING"}');
            },
        );

        $res = $writer->write($final, ['status' => 'INSPECTION_ONLY'], $repoRoot);
        self::assertSame('FAIL', $res['status']);
        self::assertFileExists($final);
        self::assertSame('{"concurrent":"EXISTING"}', file_get_contents($final));
    }

    public function testCliRejectsAliasedOutputEvidenceAndOutputJsonUpfrontInCollectAndQualifyModes(): void
    {
        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');
            $cli = dirname(__DIR__, 3) . '/scripts/release/verify-release-artifact.php';

            // 1. Collect mode with aliased --output-evidence and --output-json (--format=json)
            $collectDir = $this->tempDir . '/r8-alias-collect';
            mkdir($collectDir, 0777, true);
            $mechPath = $collectDir . '/mechanical.json';
            $aliasedJson = $collectDir . '/./mechanical.json';

            $collectProc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--mode=collect',
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--output-evidence=' . $mechPath,
                '--output-json=' . $aliasedJson,
                '--format=json',
            ]);
            self::assertSame(2, $collectProc['code'], $collectProc['output']);
            self::assertFileDoesNotExist($mechPath);
            self::assertFileDoesNotExist($collectDir . '/git-candidate.tar');
            self::assertFileDoesNotExist($collectDir . '/composer-candidate.tar');

            // 2. Qualify mode with aliased --output-evidence and --output-json
            $reviewFile = $repo->semanticReviewFile('1.2.3', $sha);
            $qualDir = $this->tempDir . '/r8-alias-qualify';
            mkdir($qualDir, 0777, true);
            $evPath = $qualDir . '/evidence.json';
            $aliasedEvJson = $qualDir . '/./evidence.json';

            $qualProc = ProcessRunner::run([
                PHP_BINARY,
                $cli,
                '--target=1.2.3',
                '--candidate-sha=' . $sha,
                '--repo-path=' . $repo->path,
                '--semantic-review-file=' . $reviewFile,
                '--reviewed-archives-dir=' . $repo->retainedArchivesDir(),
                '--output-evidence=' . $evPath,
                '--output-json=' . $aliasedEvJson,
                '--format=json',
            ]);
            self::assertSame(2, $qualProc['code'], $qualProc['output']);
            self::assertFileDoesNotExist($evPath);
        } finally {
            $repo->cleanup();
        }
    }

    public function testCliReportWriteFailureRollsBackOwnedOutputsAndStripsQualificationEvidence(): void
    {
        require_once dirname(__DIR__, 3) . '/scripts/release/verify-release-artifact.php';

        $repo = new ReleaseRepositoryFixture();
        try {
            $repo->populateRelease('1.2.3');
            $sha = $repo->commit('release');

            // 1. Collect mode (--format=json): report write fails via existing EvidenceWriter seam
            $collectDir = $this->tempDir . '/r9-collect-rw';
            mkdir($collectDir, 0777, true);
            $mechPath = $collectDir . '/mechanical.json';
            $collectReport = $this->tempDir . '/r9-collect-report.json';
            $collectWriter = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceWriter(
                static function () use ($collectReport): void {
                    file_put_contents($collectReport, '{"pre":"EXISTING_COLLECT"}');
                },
            );
            $out1 = fopen('php://memory', 'rw+');
            $err1 = fopen('php://memory', 'rw+');
            self::assertIsResource($out1);
            self::assertIsResource($err1);
            /** @phpstan-ignore function.notFound */
            $exit1 = runReleaseArtifactCli([
                'mode' => 'collect',
                'target' => '1.2.3',
                'candidate-sha' => $sha,
                'repo-path' => $repo->path,
                'output-evidence' => $mechPath,
                'output-json' => $collectReport,
                'format' => 'json',
            ], $collectWriter, $out1, $err1);
            rewind($out1);
            $json1 = json_decode((string) stream_get_contents($out1), true);
            fclose($out1);
            fclose($err1);

            self::assertSame(1, $exit1);
            self::assertIsArray($json1);
            self::assertSame('FAIL', $json1['status'] ?? null);
            self::assertFileDoesNotExist($mechPath);
            self::assertFileDoesNotExist($collectDir . '/git-candidate.tar');
            self::assertFileDoesNotExist($collectDir . '/composer-candidate.tar');
            self::assertSame('{"pre":"EXISTING_COLLECT"}', file_get_contents($collectReport));

            // 2. Qualify mode (--format=json): report write fails -> strips qualification_evidence, updates evidence_persistence, rolls back evidence
            $reviewFile = $repo->semanticReviewFile('1.2.3', $sha);
            $qualDir = $this->tempDir . '/r9-qual-rw';
            mkdir($qualDir, 0777, true);
            $evPath = $qualDir . '/evidence.json';
            $qualReport = $this->tempDir . '/r9-qual-report.json';
            $qualWriter = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceWriter(
                static function () use ($qualReport): void {
                    file_put_contents($qualReport, '{"pre":"EXISTING_QUAL"}');
                },
            );
            $out2 = fopen('php://memory', 'rw+');
            $err2 = fopen('php://memory', 'rw+');
            self::assertIsResource($out2);
            self::assertIsResource($err2);
            /** @phpstan-ignore function.notFound */
            $exit2 = runReleaseArtifactCli([
                'target' => '1.2.3',
                'candidate-sha' => $sha,
                'repo-path' => $repo->path,
                'semantic-review-file' => $reviewFile,
                'reviewed-archives-dir' => $repo->retainedArchivesDir(),
                'output-evidence' => $evPath,
                'output-json' => $qualReport,
                'format' => 'json',
            ], $qualWriter, $out2, $err2);
            rewind($out2);
            $json2 = json_decode((string) stream_get_contents($out2), true);
            fclose($out2);
            fclose($err2);

            self::assertSame(1, $exit2);
            self::assertIsArray($json2);
            self::assertSame('FAIL', $json2['status'] ?? null);
            self::assertArrayNotHasKey('qualification_evidence', $json2);
            self::assertArrayNotHasKey('evidence_path', $json2);
            $checks2 = is_array($json2['checks'] ?? null) ? $json2['checks'] : [];
            $ep2 = is_array($checks2['evidence_persistence'] ?? null) ? $checks2['evidence_persistence'] : [];
            self::assertSame('FAIL', $ep2['status'] ?? null);
            self::assertFileDoesNotExist($evPath);
            self::assertSame('{"pre":"EXISTING_QUAL"}', file_get_contents($qualReport));

            // 3. Qualify mode (--format=summary): non-zero exit and FAIL output
            $evPathSum = $qualDir . '/evidence-summary.json';
            $qualReportSum = $this->tempDir . '/r9-qual-report-sum.json';
            $qualWriterSum = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceWriter(
                static function () use ($qualReportSum): void {
                    file_put_contents($qualReportSum, '{"pre":"EXISTING_SUM"}');
                },
            );
            $out3 = fopen('php://memory', 'rw+');
            $err3 = fopen('php://memory', 'rw+');
            self::assertIsResource($out3);
            self::assertIsResource($err3);
            /** @phpstan-ignore function.notFound */
            $exit3 = runReleaseArtifactCli([
                'target' => '1.2.3',
                'candidate-sha' => $sha,
                'repo-path' => $repo->path,
                'semantic-review-file' => $reviewFile,
                'reviewed-archives-dir' => $repo->retainedArchivesDir(),
                'output-evidence' => $evPathSum,
                'output-json' => $qualReportSum,
                'format' => 'summary',
            ], $qualWriterSum, $out3, $err3);
            rewind($err3);
            $errOut3 = (string) stream_get_contents($err3);
            fclose($out3);
            fclose($err3);

            self::assertSame(1, $exit3);
            self::assertStringContainsString('OVERALL RESULT: FAIL', $errOut3);
            self::assertFileDoesNotExist($evPathSum);
            self::assertSame('{"pre":"EXISTING_SUM"}', file_get_contents($qualReportSum));
        } finally {
            $repo->cleanup();
        }
    }

    public function testTarParserRejectsLocalPaxSizeOverrideAndLoneZeroBlockTrailer(): void
    {
        $treeDir = $this->tempDir . '/r4-tar-tree';
        mkdir($treeDir, 0777, true);
        file_put_contents($treeDir . '/note.txt', 'abcd');
        $verifier = new ReleaseArtifactVerifier();

        // 1. Local PAX ("x") with size=0 override while base USTAR header has size=4
        $paxSizeTar = $this->tempDir . '/local-pax-size.tar';
        $paxRecord = "10 size=0\n";
        $paxSizeBytes = $this->buildRawTarBlock('PaxHeader/note.txt', 'x', $paxRecord)
            . $this->buildRawTarBlock('note.txt', '0', 'abcd')
            . str_repeat("\0", 1024);
        file_put_contents($paxSizeTar, $paxSizeBytes);

        $ex1 = $this->tempDir . '/r4-ex1';
        mkdir($ex1, 0777, true);
        $resPaxSize = $verifier->inspectTarArchive($paxSizeTar, $ex1, $treeDir, ['note.txt'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resPaxSize['problems']);
        self::assertStringContainsString('size', implode(' ', $resPaxSize['problems']));
        self::assertFileDoesNotExist($ex1 . '/note.txt');

        // 2. Lone 512-byte zero block trailer instead of required two-block (1024-byte) end marker
        $loneZeroTar = $this->tempDir . '/lone-zero.tar';
        $loneZeroBytes = $this->buildRawTarBlock('note.txt', '0', 'abcd')
            . str_repeat("\0", 512);
        file_put_contents($loneZeroTar, $loneZeroBytes);

        $ex2 = $this->tempDir . '/r4-ex2';
        mkdir($ex2, 0777, true);
        $resLoneZero = $verifier->inspectTarArchive($loneZeroTar, $ex2, $treeDir, ['note.txt'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resLoneZero['problems']);
        self::assertStringContainsString('trailer', implode(' ', $resLoneZero['problems']));
        self::assertFileDoesNotExist($ex2 . '/note.txt');
    }

    public function testTarReconciliationDetectsDirectoryMismatch(): void
    {
        $treeDir = $this->tempDir . '/r4-dir-tree';
        mkdir($treeDir, 0777, true);
        file_put_contents($treeDir . '/note.txt', 'abcd');
        $verifier = new ReleaseArtifactVerifier();

        $extraDirTar = $this->tempDir . '/extra-dir.tar';
        $tarBytes = $this->buildRawTarBlock('note.txt', '0', 'abcd')
            . $this->buildRawTarBlock('ghost-dir/', '5', '')
            . str_repeat("\0", 1024);
        file_put_contents($extraDirTar, $tarBytes);

        $ex = $this->tempDir . '/r4-ex-dir';
        mkdir($ex, 0777, true);
        $resDir = $verifier->inspectTarArchive($extraDirTar, $ex, $treeDir, ['note.txt'], 'test', 'git-archive', 'tar', 0);
        self::assertNotSame([], $resDir['problems']);
        self::assertStringContainsString('ghost-dir', implode(' ', $resDir['problems']));
    }
}
