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

        // Sink/report diagnostic through PublishedArtifactVerifier
        $verifier = new PublishedArtifactVerifier();
        $channelRes = $verifier->evaluateChannelBinding(
            'https://repo.packagist.org',
            'https://secret-token@evil.example.test/repo',
        );
        self::assertSame('FAIL', $channelRes['status']);
        self::assertStringNotContainsString('secret-token', $channelRes['message']);

        // Also verify redactSensitiveData redacts Authorization headers and URL userinfo with [REDACTED]
        $redacted = ReleaseContract::redactSensitiveData(
            "Authorization: Basic dXNlcjpwYXNz\nhttps://secret-token@evil.example.test/pkg.zip",
        );
        self::assertStringNotContainsString('dXNlcjpwYXNz', $redacted);
        self::assertStringNotContainsString('secret-token', $redacted);
        self::assertStringContainsString('[REDACTED]', $redacted);
    }

    public function testD63CliRejectsEmptyBareAndDuplicateOptionalAssertionsBeforeComposer(): void
    {
        $root = (string) realpath(__DIR__ . '/../../..');
        $tmpDir = sys_get_temp_dir() . '/d63-cli-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        $evFile = $tmpDir . '/evidence.json';
        $ev = EvidenceFixtures::validDist();
        file_put_contents($evFile, json_encode($ev, JSON_THROW_ON_ERROR));

        /** @param list<string> $extraArgs */
        $runCli = static function (array $extraArgs, string $outJson) use ($root, $evFile): array {
            /** @var list<string> $cmd */
            $cmd = array_values(array_merge(
                [PHP_BINARY, $root . '/scripts/release/verify-published-artifact.php', '--qualification-evidence=' . $evFile, '--output-json=' . $outJson],
                $extraArgs,
            ));
            $pipes = [];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($proc);
            /** @var array<int, resource> $pipes */
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);

            return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
        };

        try {
            $evTarget = is_string($ev['target_version'] ?? null) ? $ev['target_version'] : '';
            $evSha = is_string($ev['candidate_sha'] ?? null) ? $ev['candidate_sha'] : '';
            $cases = [
                'bare-target' => ['--target'],
                'empty-target' => ['--target='],
                'empty-then-valid-target' => ['--target=', '--target=' . $evTarget],
                'valid-then-empty-target' => ['--target=' . $evTarget, '--target='],
                'empty-then-valid-sha' => ['--qualified-sha=', '--qualified-sha=' . $evSha],
                'empty-then-valid-repo' => ['--composer-repository=', '--composer-repository=https://repo.packagist.org'],
            ];

            foreach ($cases as $label => $args) {
                $outJson = $tmpDir . '/' . $label . '.json';
                $res = $runCli($args, $outJson);
                self::assertNotSame(0, $res['code'], $label . ' must fail closed before Composer.');
                self::assertFileExists($outJson, $label . ' must still persist FAIL report.');
                $report = json_decode((string) file_get_contents($outJson), true);
                self::assertIsArray($report);
                self::assertSame('FAIL', $report['status'] ?? null, $label);
            }
        } finally {
            ReleaseContract::removeTree($tmpDir);
        }
    }

    public function testD62RavCliRejectsWhitespacePaddedTargetAndCandidateSha(): void
    {
        $root = (string) realpath(__DIR__ . '/../../..');
        $tmpDir = sys_get_temp_dir() . '/d62-cli-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        $outEv = $tmpDir . '/ev.json';
        $cmd = [
            PHP_BINARY,
            $root . '/scripts/release/verify-release-artifact.php',
            '--mode=collect',
            '--target= 1.0.0-rc.4 ',
            '--candidate-sha= ' . str_repeat('a', 40) . ' ',
            '--output-evidence=' . $tmpDir . '/mechanical.json',
        ];
        try {
            $pipes = [];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($proc);
            /** @var array<int, resource> $pipes */
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            self::assertNotSame(0, $code);
        } finally {
            @unlink($outEv);
            ReleaseContract::removeTree($tmpDir);
        }
    }

    public function testD79RemoveTreePreservesDirectorySymlinkTargetsAndCleansDanglingAndNormalTrees(): void
    {
        $parent = sys_get_temp_dir() . '/d79-dir-' . bin2hex(random_bytes(4));
        $workspace = $parent . '/workspace';
        $outsideDir = $parent . '/outside-dir';
        mkdir($workspace . '/nested', 0700, true);
        mkdir($outsideDir, 0700, true);
        $outsideFile = $outsideDir . '/secret.txt';
        file_put_contents($outsideFile, 'keep');
        chmod($outsideFile, 0600);
        chmod($outsideDir, 0700);
        file_put_contents($workspace . '/nested/normal.txt', 'delete');
        symlink($outsideDir, $workspace . '/dir-link');
        symlink($parent . '/nonexistent-target', $workspace . '/dangling-link');

        try {
            ReleaseContract::removeTree($workspace);
            self::assertDirectoryDoesNotExist($workspace);
            self::assertDirectoryExists($outsideDir);
            self::assertFileExists($outsideFile);
            self::assertSame(0700, fileperms($outsideDir) & 0777);
            self::assertSame(0600, fileperms($outsideFile) & 0777);
        } finally {
            ReleaseContract::removeTree($parent);
        }
    }

    public function testD80GitRepositoryExportTreeValidatesNestedFilesAndFailsOnReadOnlyTarget(): void
    {
        $dir = sys_get_temp_dir() . '/d80-' . bin2hex(random_bytes(4));
        $repoDir = $dir . '/repo';
        $exportOk = $dir . '/export-ok';
        $exportFail = $dir . '/export-ro';
        mkdir($repoDir . '/src/Sub', 0700, true);
        mkdir($exportOk, 0700, true);
        mkdir($exportFail, 0500, true);

        try {
            $git = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\GitRepository($repoDir);
            $git->run(['init', '-q']);
            $git->run(['config', 'user.email', 'test@example.test']);
            $git->run(['config', 'user.name', 'Test']);
            file_put_contents($repoDir . '/src/Sub/Nested.php', "<?php\n// nested\n");
            $git->run(['add', 'src/Sub/Nested.php']);
            $git->run(['commit', '-q', '-m', 'init']);
            $sha = $git->resolve('HEAD');
            self::assertNotNull($sha);

            $exported = $git->exportTree($sha, $exportOk);
            self::assertSame(['src/Sub/Nested.php'], $exported['files']);
            self::assertSame("<?php\n// nested\n", file_get_contents($exportOk . '/src/Sub/Nested.php'));
            self::assertSame(['src/Sub/Nested.php'], $git->listFiles($sha));

            $threw = false;
            try {
                $git->exportTree($sha, $exportFail);
            } catch (\RuntimeException) {
                $threw = true;
            }
            self::assertTrue($threw, 'exportTree must fail closed when target directory is not writable.');
        } finally {
            @chmod($exportFail, 0700);
            ReleaseContract::removeTree($dir);
        }
    }

    public function testD81SchemaRejectsComposerArchiveOverflowAndPavRejectsPreNetwork(): void
    {
        $evidence = EvidenceFixtures::validDist();
        /** @var array<string, mixed> $dist */
        $dist = $evidence['distribution_evidence'];
        /** @var array<string, mixed> $compArchive */
        $compArchive = $dist['composer_archive'];
        $compArchive['archive_entry_count'] = 1;
        $dist['composer_archive'] = $compArchive;
        $evidence['distribution_evidence'] = $dist;

        $errors = QualificationEvidenceSchema::validate($evidence);
        self::assertNotEmpty($errors);
        self::assertStringContainsString('exceeds archive_entry_count', implode(' ', $errors));

        $pav = new PublishedArtifactVerifier('/nonexistent/composer-binary-must-not-run');
        $res = $pav->verify([
            'qualification_evidence' => $evidence,
            'package' => ReleaseContract::PACKAGE_NAME,
        ]);
        self::assertSame('FAIL', $res['status']);
        self::assertSame('FAIL', $res['checks']['qualification_evidence']['status']);
        self::assertSame('UNRESOLVED', $res['installation_mode']);
    }

    public function testD82VerifyHistoricalChainRejectsDuplicateDeclarationsInSupersededAndSuccessorRecords(): void
    {
        $dir = sys_get_temp_dir() . '/d82-chain-' . bin2hex(random_bytes(4));
        mkdir($dir . '/docs/decisions', 0700, true);
        try {
            $git = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\GitRepository($dir);
            $git->run(['init', '-q']);
            $git->run(['config', 'user.email', 'test@example.test']);
            $git->run(['config', 'user.name', 'Test']);

            $dec1Active = <<<'MD'
## Decision ID
DEC-900

## Status
ACTIVE

## Decision Authority
Owner-approved package delivery decision.

## Supersedes
None

## Superseded By
None

## Source-Only Delivery Declaration
- Owner Approval: APPROVED
- Approving Authority: Package Owner
- Approval Date: 2026-01-01
- Effective Date: 2026-01-01
- Package: maatify/php-rate-limiter
- Composer Channel: https://repo.packagist.org
- Delivery Mode: source-only
- Intentional Canonical Delivery: yes
- Version Scope: 1.0.0-rc.4
- Dist Rationale: Test rationale.
MD;
            $indexActive = "| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |\n| --- | --- | --- | --- | --- | --- | --- | --- |\n| [DEC-900](DEC-900_SOURCE_ONLY.md) | Test | ACTIVE | Delivery | [DEC-900](DEC-900_SOURCE_ONLY.md) | Owner | None | None |\n";

            file_put_contents($dir . '/docs/decisions/DEC-900_SOURCE_ONLY.md', $dec1Active);
            file_put_contents($dir . '/docs/decisions/DECISIONS_INDEX.md', $indexActive);
            $git->run(['add', '.']);
            $git->run(['commit', '-q', '-m', 'dec-900 active']);
            $decCommit = $git->resolve('HEAD');
            self::assertNotNull($decCommit);

            $verifier = new SourceOnlyDecisionVerifier();
            $qual = $verifier->qualify($git, 'DEC-900', 'docs/decisions/DEC-900_SOURCE_ONLY.md', $decCommit, '1.0.0-rc.4', $decCommit, '2026-02-01T00:00:00Z');
            self::assertSame('PASS', $qual['status']);
            $evidence = $qual['details'] ?? [];

            // Now supersede DEC-900 with DEC-901 that has a duplicate ## Status (conflicting)
            $dec1Superseded = str_replace("## Status\nACTIVE", "## Status\nSUPERSEDED", str_replace("## Superseded By\nNone", "## Superseded By\nDEC-901", $dec1Active));
            $dec2Ambiguous = <<<'MD'
## Decision ID
DEC-901

## Status
REJECTED

## Status
ACTIVE

## Decision Authority
Owner-approved package delivery decision.

## Supersedes
DEC-900

## Superseded By
None
MD;
            $indexSuperseded = "| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |\n| --- | --- | --- | --- | --- | --- | --- | --- |\n| [DEC-900](DEC-900_SOURCE_ONLY.md) | Test | SUPERSEDED | Delivery | [DEC-900](DEC-900_SOURCE_ONLY.md) | DEC-901 | None | DEC-901 |\n| [DEC-901](DEC-901_NEXT.md) | Next | ACTIVE | Delivery | [DEC-901](DEC-901_NEXT.md) | Owner | DEC-900 | None |\n";
            file_put_contents($dir . '/docs/decisions/DEC-900_SOURCE_ONLY.md', $dec1Superseded);
            file_put_contents($dir . '/docs/decisions/DEC-901_NEXT.md', $dec2Ambiguous);
            file_put_contents($dir . '/docs/decisions/DECISIONS_INDEX.md', $indexSuperseded);
            $git->run(['add', '.']);
            $git->run(['commit', '-q', '-m', 'supersede with ambiguous successor']);

            $chainRes = $verifier->verifyHistoricalChain($git, $evidence, '1.0.0-rc.4', $decCommit);
            self::assertSame('FAIL', $chainRes['status']);
            self::assertStringContainsString('ambiguous duplicate declarations', $chainRes['message']);
        } finally {
            ReleaseContract::removeTree($dir);
        }
    }

    public function testD84PavCoherentDistPassesAndSourceOnlyMismatchFails(): void
    {
        $verifier = new PublishedArtifactVerifier();
        $shaA = str_repeat('a', 40);
        $shaB = str_repeat('b', 40);
        $coherentDist = [
            'name' => ReleaseContract::PACKAGE_NAME,
            'version' => '1.0.0-rc.4',
            'installation-source' => 'dist',
            'dist' => ['type' => 'zip', 'url' => 'https://example.test/a.zip', 'reference' => $shaA],
            'source' => ['type' => 'git', 'url' => 'https://example.test/repo.git', 'reference' => $shaA],
        ];
        $coherentLock = [
            'name' => ReleaseContract::PACKAGE_NAME,
            'version' => '1.0.0-rc.4',
            'dist' => ['type' => 'zip', 'url' => 'https://example.test/a.zip', 'reference' => $shaA],
        ];
        $passDist = $verifier->evaluateInstalledMetadata($coherentDist, $shaA, 'dist', null, $coherentLock);
        self::assertSame('PASS', $passDist['checks']['qualified_reference']['status']);

        $passNoLock = $verifier->evaluateInstalledMetadata($coherentDist, $shaA, 'dist', null, null);
        self::assertSame('PASS', $passNoLock['checks']['qualified_reference']['status']);

        $srcInstalled = [
            'name' => ReleaseContract::PACKAGE_NAME,
            'version' => '1.0.0-rc.4',
            'installation-source' => 'source',
            'source' => ['type' => 'git', 'url' => 'https://example.test/repo.git', 'reference' => $shaA],
        ];
        $srcLockMismatch = [
            'name' => ReleaseContract::PACKAGE_NAME,
            'version' => '1.0.0-rc.4',
            'source' => ['type' => 'git', 'url' => 'https://example.test/repo.git', 'reference' => $shaB],
        ];
        $failSrc = $verifier->evaluateInstalledMetadata($srcInstalled, $shaA, 'source-only', ['status' => 'PASS', 'message' => 'ok'], $srcLockMismatch);
        self::assertSame('FAIL', $failSrc['checks']['qualified_reference']['status']);
    }

    public function testD85PavRejectsSymlinkedVendorAncestorAndAllowsContainedInstall(): void
    {
        $parent = sys_get_temp_dir() . '/d85-vendor-' . bin2hex(random_bytes(4));
        $root = $parent . '/project';
        $outsideVendor = $parent . '/outside-vendor';
        mkdir($root, 0700, true);
        mkdir($outsideVendor . '/maatify/php-rate-limiter', 0700, true);
        mkdir($outsideVendor . '/composer', 0700, true);
        symlink($outsideVendor, $root . '/vendor');

        try {
            $method = new \ReflectionMethod(PublishedArtifactVerifier::class, 'resolveInstalledPath');
            self::assertNull($method->invoke(new PublishedArtifactVerifier(), $root, [], 'maatify/php-rate-limiter'));
            self::assertNull($method->invoke(new PublishedArtifactVerifier(), $root, ['install-path' => '../maatify/php-rate-limiter'], 'maatify/php-rate-limiter'));

            // Positive contained control
            $root2 = $parent . '/project-clean';
            mkdir($root2 . '/vendor/maatify/php-rate-limiter', 0700, true);
            mkdir($root2 . '/vendor/composer', 0700, true);
            $resolved = $method->invoke(new PublishedArtifactVerifier(), $root2, ['install-path' => '../maatify/php-rate-limiter'], 'maatify/php-rate-limiter');
            self::assertSame(realpath($root2 . '/vendor/maatify/php-rate-limiter'), $resolved);
        } finally {
            ReleaseContract::removeTree($parent);
        }
    }

    public function testD86RavEvaluatesWildcardExportIgnoreOverridesMatchingRealGit(): void
    {
        $dir = sys_get_temp_dir() . '/d86-wild-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        try {
            file_put_contents($dir . '/.gitattributes', "README.md export-ignore\n*.md -export-ignore\n");
            $res = (new ReleaseArtifactVerifier())->evaluateDistributionSafety($dir);
            self::assertSame('PASS', $res['status']);

            file_put_contents($dir . '/.gitattributes', "*.md export-ignore\n");
            $resWildIgnore = (new ReleaseArtifactVerifier())->evaluateDistributionSafety($dir);
            self::assertSame('FAIL', $resWildIgnore['status']);
        } finally {
            ReleaseContract::removeTree($dir);
        }
    }

    public function testD87PavRejectsNullVersionAndAcceptsAbsentVersion(): void
    {
        $dir = sys_get_temp_dir() . '/d87-pav-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        try {
            $sha = str_repeat('a', 40);
            $installedJson = $dir . '/installed.json';
            $pkg = [
                'name' => ReleaseContract::PACKAGE_NAME,
                'version' => '1.0.0-rc.4',
                'installation-source' => 'dist',
                'dist' => [
                    'type' => 'zip',
                    'url' => 'https://api.github.com/repos/Maatify/php-rate-limiter/zipball/' . $sha,
                    'reference' => $sha,
                ],
            ];
            file_put_contents($installedJson, json_encode(['packages' => [$pkg]], JSON_THROW_ON_ERROR));

            file_put_contents($dir . '/composer.json', json_encode([
                'name' => ReleaseContract::PACKAGE_NAME,
                'license' => ReleaseContract::LICENSE,
                'version' => null,
            ], JSON_THROW_ON_ERROR));
            $verifier = new PublishedArtifactVerifier();
            $nullRes = $verifier->inspectPreinstalledFixture([
                'target' => '1.0.0-rc.4',
                'qualified_sha' => $sha,
                'installed_path' => $dir,
                'installed_json_path' => $installedJson,
            ]);
            self::assertSame('FAIL', $nullRes['checks']['installed_composer_manifest']['status']);

            file_put_contents($dir . '/composer.json', json_encode([
                'name' => ReleaseContract::PACKAGE_NAME,
                'license' => ReleaseContract::LICENSE,
            ], JSON_THROW_ON_ERROR));
            $absentRes = $verifier->inspectPreinstalledFixture([
                'target' => '1.0.0-rc.4',
                'qualified_sha' => $sha,
                'installed_path' => $dir,
                'installed_json_path' => $installedJson,
            ]);
            self::assertSame('PASS', $absentRes['checks']['installed_composer_manifest']['status']);
        } finally {
            ReleaseContract::removeTree($dir);
        }
    }
}
