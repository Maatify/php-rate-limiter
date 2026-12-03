<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\ReleaseVerification;

use Maatify\RateLimiter\Tests\Support\ReleaseVerification\EvidenceFixtures;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\PublishedArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\QualificationEvidenceSchema;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseArtifactVerifier;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseContract;
use Maatify\RateLimiter\Tests\Support\ReleaseVerification\SourceOnlyDecisionVerifier;
use PHPUnit\Framework\TestCase;

final class Group5ReleaseToolingRegressionTest extends TestCase
{
    public function testD62RavRejectsRawWhitespaceTargetAndCandidateSha(): void
    {
        $verifier = new ReleaseArtifactVerifier();
        $result = $verifier->verify([
            'target' => ' 1.0.0-rc.4',
            'candidate_sha' => ' ' . str_repeat('a', 40) . ' ',
            'repo_path' => (string) realpath(__DIR__ . '/../../..'),
            'is_qualifying' => false,
        ]);

        self::assertSame('FAIL', $result['checks']['target_version_syntax']['status']);
        self::assertSame('FAIL', $result['checks']['candidate_sha_and_git']['status']);
    }

    public function testD63PavRejectsEmptyOrDecoratedOptionalAssertions(): void
    {
        $verifier = new PublishedArtifactVerifier();
        $evidence = EvidenceFixtures::validDist();
        $tmp = tempnam(sys_get_temp_dir(), 'd63-ev-');
        self::assertIsString($tmp);
        file_put_contents($tmp, json_encode($evidence, JSON_THROW_ON_ERROR));

        try {
            // Empty target assertion supplied -> FAIL
            $resEmptyTarget = $verifier->verify([
                'qualification_evidence_file' => $tmp,
                'package' => ReleaseContract::PACKAGE_NAME,
                'target' => '',
            ]);
            self::assertSame('FAIL', $resEmptyTarget['status']);
            self::assertSame('FAIL', $resEmptyTarget['checks']['qualification_evidence']['status']);

            // Empty qualified SHA supplied -> FAIL
            $resEmptySha = $verifier->verify([
                'qualification_evidence_file' => $tmp,
                'package' => ReleaseContract::PACKAGE_NAME,
                'qualified_sha' => '',
            ]);
            self::assertSame('FAIL', $resEmptySha['status']);
            self::assertSame('FAIL', $resEmptySha['checks']['qualification_evidence']['status']);

            // Empty / whitespace / query-decorated channel -> FAIL
            self::assertSame('FAIL', $verifier->evaluateChannelBinding('https://repo.packagist.org', '')['status']);
            self::assertSame('FAIL', $verifier->evaluateChannelBinding('https://repo.packagist.org', '   ')['status']);
            self::assertSame('FAIL', $verifier->evaluateChannelBinding('https://repo.packagist.org', 'https://repo.packagist.org?x=1#frag')['status']);

            // Valid channel normalization -> PASS
            self::assertSame('PASS', $verifier->evaluateChannelBinding('https://repo.packagist.org', 'https://repo.packagist.org/')['status']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testD79RemoveTreeDoesNotChmodSymlinkTargetsOutsideWorkspace(): void
    {
        $parent = sys_get_temp_dir() . '/d79-' . bin2hex(random_bytes(4));
        $workspace = $parent . '/workspace';
        $sentinel = $parent . '/sentinel.txt';
        mkdir($workspace, 0700, true);
        file_put_contents($sentinel, 'sentinel');
        chmod($sentinel, 0600);
        symlink($sentinel, $workspace . '/link.txt');

        try {
            ReleaseContract::removeTree($workspace);
            self::assertDirectoryDoesNotExist($workspace);
            self::assertFileExists($sentinel);
            self::assertSame(0600, fileperms($sentinel) & 0777);
        } finally {
            @unlink($sentinel);
            @rmdir($parent);
        }
    }

    public function testD81SchemaRejectsRequiredFilesExceedingArchiveEntryCount(): void
    {
        $evidence = EvidenceFixtures::validDist();
        /** @var array<string, mixed> $dist */
        $dist = $evidence['distribution_evidence'];
        /** @var array<string, mixed> $gitArchive */
        $gitArchive = $dist['git_archive'];
        $gitArchive['archive_entry_count'] = 1;
        $dist['git_archive'] = $gitArchive;
        $evidence['distribution_evidence'] = $dist;

        $errors = QualificationEvidenceSchema::validate($evidence);
        self::assertNotEmpty($errors);
        self::assertStringContainsString('exceeds archive_entry_count', implode(' ', $errors));
    }

    public function testD82SourceOnlyParserDetectsDuplicateSectionsAndKeys(): void
    {
        $markdown = <<<'MD'
## Decision ID
DEC-999

## Status
PROPOSED

## Status
ACTIVE

## Decision Authority
Owner-approved package delivery decision.

## Source-Only Delivery Declaration
- Owner Approval: NOT APPROVED
- Owner Approval: APPROVED
- Composer Channel: https://a.example
- Composer Channel: https://b.example
MD;

        $parsed = (new SourceOnlyDecisionVerifier())->parseRecord($markdown);
        self::assertNotEmpty($parsed['ambiguities']);
        self::assertStringContainsString('duplicate section "## Status"', implode('; ', $parsed['ambiguities']));
        self::assertStringContainsString('duplicate declaration key "Owner Approval"', implode('; ', $parsed['ambiguities']));
    }

    public function testD83ChangelogStructRejectsSecondTargetHeadingWithArbitrarySuffix(): void
    {
        $dir = sys_get_temp_dir() . '/d83-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/CHANGELOG.md', "## [1.2.3]\n- First\n\n## [1.2.3] - deferred\n- Second\n");
        try {
            $res = (new ReleaseArtifactVerifier())->evaluateChangelogAllocation($dir, '1.2.3');
            self::assertSame('FAIL', $res['status']);
        } finally {
            ReleaseContract::removeTree($dir);
        }
    }

    public function testD84PavRejectsContradictorySelectedDeliveryReferenceBetweenInstalledAndLock(): void
    {
        $verifier = new PublishedArtifactVerifier();
        $shaA = str_repeat('a', 40);
        $shaB = str_repeat('b', 40);
        $installed = [
            'name' => ReleaseContract::PACKAGE_NAME,
            'version' => '1.0.0-rc.4',
            'installation-source' => 'dist',
            'dist' => ['type' => 'zip', 'url' => 'https://example.test/a.zip', 'reference' => $shaA],
            'source' => ['type' => 'git', 'url' => 'https://example.test/repo.git', 'reference' => $shaA],
        ];
        $lock = [
            'name' => ReleaseContract::PACKAGE_NAME,
            'version' => '1.0.0-rc.4',
            'dist' => ['type' => 'zip', 'url' => 'https://example.test/b.zip', 'reference' => $shaB],
            'source' => ['type' => 'git', 'url' => 'https://example.test/repo.git', 'reference' => $shaA],
        ];

        $res = $verifier->evaluateInstalledMetadata($installed, $shaA, 'dist', null, $lock);
        self::assertSame('FAIL', $res['checks']['qualified_reference']['status']);
    }

    public function testD85PavRejectsPackageRootSymlinkEscapeEvenWhenInstallPathMissing(): void
    {
        $parent = sys_get_temp_dir() . '/d85-' . bin2hex(random_bytes(4));
        $root = $parent . '/project';
        $outside = $parent . '/outside';
        mkdir($root . '/vendor/maatify', 0700, true);
        mkdir($outside, 0700, true);
        symlink($outside, $root . '/vendor/maatify/php-rate-limiter');

        try {
            $method = new \ReflectionMethod(PublishedArtifactVerifier::class, 'resolveInstalledPath');
            $resolved = $method->invoke(new PublishedArtifactVerifier(), $root, [], 'maatify/php-rate-limiter');
            self::assertNull($resolved);
        } finally {
            ReleaseContract::removeTree($parent);
        }
    }

    public function testD86RavHonorsUnsetAndOverriddenGitExportIgnoreRules(): void
    {
        $dir = sys_get_temp_dir() . '/d86-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        try {
            file_put_contents($dir . '/.gitattributes', "README.md export-ignore\nREADME.md -export-ignore\n");
            $res = (new ReleaseArtifactVerifier())->evaluateDistributionSafety($dir);
            self::assertSame('PASS', $res['status']);

            file_put_contents($dir . '/.gitattributes', "README.md export-ignore\n");
            $resIgnored = (new ReleaseArtifactVerifier())->evaluateDistributionSafety($dir);
            self::assertSame('FAIL', $resIgnored['status']);
        } finally {
            ReleaseContract::removeTree($dir);
        }
    }

    public function testD87RavRejectsExplicitNullVersionPropertyInComposerJson(): void
    {
        $dir = sys_get_temp_dir() . '/d87-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/composer.json', json_encode([
            'name' => ReleaseContract::PACKAGE_NAME,
            'license' => 'proprietary',
            'version' => null,
        ], JSON_THROW_ON_ERROR));

        try {
            $res = (new ReleaseArtifactVerifier())->evaluatePackageManifest($dir);
            self::assertSame('FAIL', $res['status']);
        } finally {
            ReleaseContract::removeTree($dir);
        }
    }

    public function testD88RedactsBasicAuthorizationAndSingleComponentUrlUserinfo(): void
    {
        $input = 'Authorization: Basic dXNlcjpwYXNz and https://secret-token@repo.example.test/pkg.zip';
        $redacted = ReleaseContract::redactSensitiveData($input);

        self::assertStringNotContainsString('dXNlcjpwYXNz', $redacted);
        self::assertStringNotContainsString('secret-token', $redacted);
        self::assertStringContainsString('[REDACTED]', $redacted);
    }
}
