<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\ReleaseVerification;

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceFixtures;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\PublishedArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\QualificationEvidenceSchema;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseContract;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseRepositoryFixture;
use PHPUnit\Framework\TestCase;

/**
 * Discriminating controls for DEC-065 (CI_WORKFLOW_STANDARD.md@10.1.0 §§2.5-2.7,
 * TESTING_STANDARD.md@5.1.0 §4.5, LIBRARY_PRESENTATION_STANDARD.md@7.0.1 §20.2).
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
            foreach (ReleaseContract::RP_OBLIGATION_COMPONENTS as $id => $expectedComponents) {
                $rpEntry = $rp[$id] ?? null;
                self::assertIsArray($rpEntry);
                self::assertSame('CENTRAL', $rpEntry['scope'] ?? null, $id);
                self::assertSame($expectedComponents, $rpEntry['minimum_components'] ?? null, $id);
                self::assertSame('PASS', $rpEntry['status'] ?? null, $id);
                if ($expectedComponents === 'A') {
                    self::assertSame([], $rpEntry['semantic_claims'] ?? null, $id . ' must require no semantic verdict');
                }
            }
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

    public function testPavDistHashMismatchAgainstComposerArchiveClassifiesPublishedContentFault(): void
    {
        $sha = str_repeat('a', 40);
        $fixture = $this->buildInstalledFixture('1.2.3', $sha);
        $fakeComposer = $this->buildFakeComposer($fixture, 'ok');

        $actualManifest = ReleaseContract::buildManifest($fixture . '/vendor/maatify/php-rate-limiter');
        // Tamper only composer_archive.release_facing_hashes to prove PAV consumes composer_archive for dist
        $tampered = $actualManifest;
        $tampered['README.md'] = str_repeat('f', 64);
        $evidence = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest, $tampered);

        $result = (new PublishedArtifactVerifier($fakeComposer))->verify([
            'qualification_evidence' => $evidence,
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('published_content_fault', $result['fault_classification']);
        self::assertSame('NO_AUTO_VERDICT', $result['publication_state_disposition']);
        self::assertSame('FAIL', $result['checks']['content_manifest_correspondence']['status']);
    }

    public function testPavChannelResolutionFailureClassifiesChannelFaultAndReVerify(): void
    {
        $sha = str_repeat('a', 40);
        $fixture = $this->buildInstalledFixture('1.2.3', $sha);
        $fakeComposer = $this->buildFakeComposer($fixture, 'resolve-fail');

        $actualManifest = ReleaseContract::buildManifest($fixture . '/vendor/maatify/php-rate-limiter');
        $evidence = EvidenceFixtures::withManifest(EvidenceFixtures::validDist('1.2.3', $sha), $actualManifest);

        $result = (new PublishedArtifactVerifier($fakeComposer))->verify([
            'qualification_evidence' => $evidence,
        ]);

        self::assertSame('FAIL', $result['status']);
        self::assertSame('distribution_channel_fault', $result['fault_classification']);
        self::assertSame('RE-VERIFY', $result['publication_state_disposition']);
        self::assertSame('FAIL', $result['checks']['composer_resolution']['status']);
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

    private function buildFakeComposer(string $fixture, string $updateMode): string
    {
        $dir = $this->tempDir . '/fake-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $bin = $dir . '/composer';
        file_put_contents($bin, sprintf(<<<'BASH'
            #!/usr/bin/env bash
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
            BASH, $updateMode, $fixture));
        chmod($bin, 0755);

        return $bin;
    }
}
