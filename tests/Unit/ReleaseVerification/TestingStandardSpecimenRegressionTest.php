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
 *  - Accepted: CHANGELOG code example resembling target heading; new target while supported line exists
 *  - PAV: installed release-facing files matching qualified hashes remain PASS after default branch moves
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
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testCompetingInstallCommandInReadmePreventsRavPass(): void
    {
        file_put_contents(
            $this->repoDir . '/README.md',
            "# php-rate-limiter v1.2.3\n\n"
            . "After publication, install with `composer require maatify/php-rate-limiter:1.2.3`.\n"
            . "Or legacy: `composer require maatify/php-rate-limiter:1.2.2`.\n",
        );
        $this->commitRepo('competing install target in readme');
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'REJECTED');

        $verifier = new ReleaseArtifactVerifier();
        $result = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
        ]);

        self::assertSame('FAIL', $result['status']);
    }

    public function testChangelogDatedDuplicateAfterUndatedHeadingFailsRav(): void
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
        ]);

        self::assertSame('FAIL', $result['status']);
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

        $verifier = new ReleaseArtifactVerifier();
        $result = $verifier->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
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

        $verifier = new ReleaseArtifactVerifier();
        $result = $verifier->verify([
            'target' => '2.0.0',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
        ]);

        self::assertSame('PASS', $result['status']);
    }

    public function testPavPassesWhenInstalledFilesMatchQualifiedHashesEvenAfterDefaultBranchChanges(): void
    {
        $semanticFile = $this->writeSemanticReview($this->tempDir, '1.2.3', $this->headSha, 'APPROVED');
        $rav = new ReleaseArtifactVerifier();
        $ravResult = $rav->verify([
            'target' => '1.2.3',
            'candidate_sha' => $this->headSha,
            'repo_path' => $this->repoDir,
            'semantic_review_file' => $semanticFile,
        ]);
        self::assertSame('PASS', $ravResult['status']);

        $qualifiedManifest = ReleaseContract::buildManifest($this->repoDir);

        // Simulate a later commit on the live default branch after qualification/publication
        file_put_contents($this->repoDir . '/README.md', "# Later default branch edit\n");
        $this->commitRepo('later default branch change');

        // Installed consumer artifact matches the qualified 1.2.3 bytes/hashes
        $installedPath = $this->tempDir . '/consumer/vendor/maatify/php-rate-limiter';
        mkdir($installedPath, 0777, true);
        $this->populatePresentationRepo($installedPath, '1.2.3');

        $pav = new PublishedArtifactVerifier();
        $pavResult = $pav->inspectInstalledArtifact($installedPath, '1.2.3', $qualifiedManifest);

        self::assertSame('PASS', $pavResult['checks']['content_manifest_correspondence']['status']);
        foreach ($pavResult['checks'] as $checkName => $check) {
            self::assertSame('PASS', $check['status'], $checkName . ': ' . $check['message']);
        }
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

    private function writeSemanticReview(string $dir, string $target, string $sha, string $disposition): string
    {
        $path = $dir . '/semantic-review.json';
        $claimStatus = $disposition === 'APPROVED' ? 'CONFIRMED' : 'REJECTED';
        file_put_contents($path, json_encode([
            'schema_version' => '1.0.0',
            'target' => $target,
            'candidate_sha' => $sha,
            'reviewer' => 'Lead Reviewer <lead@maatify.dev>',
            'reviewed_at' => '2026-12-01T20:00:00Z',
            'disposition' => $disposition,
            'claims' => [
                'readme.release_artifact_identity' => $claimStatus,
                'readme.exact_install_target' => $claimStatus,
                'readme.pre_publication_truth' => 'CONFIRMED',
                'changelog.target_allocation' => 'CONFIRMED',
                'changelog.undated_target_preparation' => 'CONFIRMED',
                'changelog.no_unallocated_represented_changes' => 'CONFIRMED',
                'security.lifecycle_support_semantics' => 'CONFIRMED',
                'package_reference.consumer_identity_consistency' => 'CONFIRMED',
            ],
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
