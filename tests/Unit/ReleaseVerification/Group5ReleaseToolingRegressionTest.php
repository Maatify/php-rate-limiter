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
        mkdir($dir . '/src', 0700, true);
        try {
            $git = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\GitRepository($dir);
            $git->run(['init', '-q']);
            $git->run(['config', 'user.email', 'test@example.test']);
            $git->run(['config', 'user.name', 'Test']);

            foreach (['README.md', 'LICENSE', 'CHANGELOG.md', 'SECURITY.md', 'llms.txt', 'src/Stub.php'] as $rf) {
                file_put_contents($dir . '/' . $rf, "ok\n");
            }
            file_put_contents($dir . '/composer.json', json_encode([
                'name' => ReleaseContract::PACKAGE_NAME,
                'license' => ReleaseContract::LICENSE,
            ], JSON_THROW_ON_ERROR));

            $verifier = new ReleaseArtifactVerifier();

            // Unset via -export-ignore: dual-archive owner passes and unconditional distribution_safety passes
            file_put_contents($dir . '/.gitattributes', "README.md export-ignore\nREADME.md -export-ignore\n");
            $git->run(['add', '.']);
            $git->run(['commit', '-q', '-m', 'unset']);
            $shaUnset = $git->resolve('HEAD');
            self::assertNotNull($shaUnset);

            $resSafety = $verifier->evaluateDistributionSafety($dir);
            self::assertSame('PASS', $resSafety['status']);
            $resArchive = $verifier->evaluateCandidateArchiveExport($dir, $shaUnset);
            self::assertSame('PASS', $resArchive['status'], $resArchive['message']);

            // Direct export-ignore: actual dual-archive owner rejects missing README.md
            file_put_contents($dir . '/.gitattributes', "README.md export-ignore\n");
            $git->run(['add', '.gitattributes']);
            $git->run(['commit', '-q', '-m', 'ignored']);
            $shaIgnored = $git->resolve('HEAD');
            self::assertNotNull($shaIgnored);

            $resIgnored = $verifier->evaluateCandidateArchiveExport($dir, $shaIgnored);
            self::assertSame('FAIL', $resIgnored['status']);
            self::assertStringContainsString('omits required release content file(s): README.md', $resIgnored['message']);
            $gitArchiveDetails = is_array($resIgnored['details']['git_archive'] ?? null) ? $resIgnored['details']['git_archive'] : [];
            $missingFiles = is_array($gitArchiveDetails['required_files_missing'] ?? null) ? $gitArchiveDetails['required_files_missing'] : [];
            self::assertContains('README.md', $missingFiles);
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

        // Sink/report diagnostic through PublishedArtifactVerifier::verifyQualifying() on both PASS and FAIL
        $tmpDir = sys_get_temp_dir() . '/d88-pav-' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/bin', 0700, true);
        $fakeComposer = $tmpDir . '/bin/composer';
        $ev = EvidenceFixtures::validDist();
        $evFile = $tmpDir . '/evidence.json';
        file_put_contents($evFile, json_encode($ev, JSON_THROW_ON_ERROR));

        $failFlag = $tmpDir . '/should-fail';
        $script = <<<SH
#!/usr/bin/env sh
if [ "\$1" = "--version" ]; then
  echo "Composer version 2.10.3 2026-08-27 13:34:23"
  exit 0
fi
if [ "\$1" = "config" ]; then
  echo "dist"
  exit 0
fi
if [ "\$1" = "update" ]; then
  echo "Downloading https://secret-token@evil.example.test/pkg.zip"
  echo "Authorization: Basic dXNlcjpwYXNz" >&2
  if [ -f "$failFlag" ]; then
    exit 1
  fi
  mkdir -p vendor/composer
  printf '{"packages":[]}' > vendor/composer/installed.json
  exit 0
fi
exit 0
SH;
        file_put_contents($fakeComposer, $script);
        chmod($fakeComposer, 0755);

        try {
            $verifier = new PublishedArtifactVerifier($fakeComposer);

            // FAIL sink: message, details.output, failures, and serialized report redact secrets
            file_put_contents($failFlag, '1');
            $failReportPath = $tmpDir . '/fail-report.json';
            $failRes = $verifier->verifyQualifying([
                'qualification_evidence_file' => $evFile,
                'package' => ReleaseContract::PACKAGE_NAME,
            ], $failReportPath);
            self::assertSame('FAIL', $failRes['status']);
            self::assertSame('FAIL', $failRes['checks']['composer_resolution']['status'] ?? null);
            $failMsg = $failRes['checks']['composer_resolution']['message'];
            self::assertStringNotContainsString('dXNlcjpwYXNz', $failMsg);
            self::assertStringNotContainsString('secret-token', $failMsg);
            self::assertStringContainsString('[REDACTED]', $failMsg);
            $failRaw = (string) file_get_contents($failReportPath);
            self::assertStringNotContainsString('dXNlcjpwYXNz', $failRaw);
            self::assertStringNotContainsString('secret-token', $failRaw);
            self::assertStringContainsString('[REDACTED]', $failRaw);

            // PASS sink: composer_resolution.details.output preserves redacted diagnostics without leaking secrets
            @unlink($failFlag);
            $passReportPath = $tmpDir . '/pass-report.json';
            $passRes = $verifier->verifyQualifying([
                'qualification_evidence_file' => $evFile,
                'package' => ReleaseContract::PACKAGE_NAME,
            ], $passReportPath);
            self::assertArrayHasKey('composer_resolution', $passRes['checks']);
            self::assertSame('PASS', $passRes['checks']['composer_resolution']['status']);
            $passOutput = json_encode($passRes['checks']['composer_resolution']['details'] ?? [], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('dXNlcjpwYXNz', $passOutput);
            self::assertStringNotContainsString('secret-token', $passOutput);
            self::assertStringContainsString('[REDACTED]', $passOutput);
            $passRaw = (string) file_get_contents($passReportPath);
            self::assertStringNotContainsString('dXNlcjpwYXNz', $passRaw);
            self::assertStringNotContainsString('secret-token', $passRaw);
        } finally {
            ReleaseContract::removeTree($tmpDir);
        }
    }

    public function testD63CliRejectsEmptyBareAndDuplicateOptionalAssertionsBeforeComposer(): void
    {
        $root = (string) realpath(__DIR__ . '/../../..');
        $tmpDir = sys_get_temp_dir() . '/d63-cli-' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/bin', 0700, true);
        $evFile = $tmpDir . '/evidence.json';
        $ev = EvidenceFixtures::validDist();
        file_put_contents($evFile, json_encode($ev, JSON_THROW_ON_ERROR));

        $markerFile = $tmpDir . '/composer.invoked';
        $fakeComposer = $tmpDir . '/bin/composer';
        $composerScript = <<<SH
#!/usr/bin/env sh
touch "$markerFile"
if [ "\$1" = "--version" ]; then
  echo "Composer version 2.10.3 2026-08-27 13:34:23"
  exit 0
fi
if [ "\$1" = "config" ]; then
  echo "dist"
  exit 0
fi
exit 1
SH;
        file_put_contents($fakeComposer, $composerScript);
        chmod($fakeComposer, 0755);

        $baseEnv = getenv();
        $baseEnv['PATH'] = $tmpDir . '/bin:' . ($baseEnv['PATH'] ?? '/usr/bin:/bin');

        /** @param list<string> $extraArgs */
        $runCli = static function (array $extraArgs, string $outJson) use ($root, $evFile, $baseEnv): array {
            /** @var list<string> $cmd */
            $cmd = array_values(array_merge(
                [PHP_BINARY, $root . '/scripts/release/verify-published-artifact.php', '--qualification-evidence=' . $evFile, '--output-json=' . $outJson],
                $extraArgs,
            ));
            $pipes = [];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $baseEnv);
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
                'bare-package' => [['--package'], 'qualification_evidence'],
                'empty-package' => [['--package='], 'qualification_evidence'],
                'dup-package' => [['--package=other/package', '--package=other/package'], 'qualification_evidence'],
                'dup-matching-package' => [['--package=' . ReleaseContract::PACKAGE_NAME, '--package=' . ReleaseContract::PACKAGE_NAME], 'qualification_evidence'],
                'mismatch-package' => [['--package=other/package'], 'qualification_evidence'],
                'bare-target' => [['--target'], 'qualification_evidence'],
                'empty-target' => [['--target='], 'qualification_evidence'],
                'empty-then-valid-target' => [['--target=', '--target=' . $evTarget], 'qualification_evidence'],
                'valid-then-empty-target' => [['--target=' . $evTarget, '--target='], 'qualification_evidence'],
                'empty-then-valid-sha' => [['--qualified-sha=', '--qualified-sha=' . $evSha], 'qualification_evidence'],
                'empty-then-valid-repo' => [['--composer-repository=', '--composer-repository=https://repo.packagist.org'], 'approved_channel'],
            ];

            foreach ($cases as $label => [$args, $expectedCheck]) {
                @unlink($markerFile);
                $outJson = $tmpDir . '/' . $label . '.json';
                $res = $runCli($args, $outJson);
                self::assertNotSame(0, $res['code'], $label . ' must fail closed before Composer.');
                self::assertFileDoesNotExist($markerFile, $label . ' must NOT invoke Composer.');
                self::assertFileExists($outJson, $label . ' must still persist FAIL report.');
                $report = json_decode((string) file_get_contents($outJson), true);
                self::assertIsArray($report);
                self::assertSame('FAIL', $report['status'] ?? null, $label);
                self::assertSame('UNRESOLVED', $report['installation_mode'] ?? null, $label);
                $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
                $checkNode = is_array($checks[$expectedCheck] ?? null) ? $checks[$expectedCheck] : [];
                self::assertSame('FAIL', $checkNode['status'] ?? null, $label);
            }

            // Positive controls: omitted --package and exact matching --package pass pre-Composer checks and invoke Composer
            foreach (['omitted-package' => [], 'exact-package' => ['--package=' . ReleaseContract::PACKAGE_NAME]] as $label => $args) {
                @unlink($markerFile);
                $outJson = $tmpDir . '/' . $label . '.json';
                $runCli($args, $outJson);
                self::assertFileExists($markerFile, $label . ' should pass pre-Composer checks and reach Composer.');
                $report = json_decode((string) file_get_contents($outJson), true);
                self::assertIsArray($report);
                $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
                $qualNode = is_array($checks['qualification_evidence'] ?? null) ? $checks['qualification_evidence'] : [];
                $chanNode = is_array($checks['approved_channel'] ?? null) ? $checks['approved_channel'] : [];
                self::assertSame('PASS', $qualNode['status'] ?? null, $label);
                self::assertSame('PASS', $chanNode['status'] ?? null, $label);
            }
        } finally {
            ReleaseContract::removeTree($tmpDir);
        }
    }

    public function testD62RavCliRejectsWhitespacePaddedTargetAndCandidateSha(): void
    {
        $root = (string) realpath(__DIR__ . '/../../..');
        $tmpDir = sys_get_temp_dir() . '/d62-cli-' . bin2hex(random_bytes(4));
        $repoDir = $tmpDir . '/repo';
        mkdir($repoDir, 0700, true);
        $outEv = $tmpDir . '/mechanical.json';

        try {
            $git = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\GitRepository($repoDir);
            $git->run(['init', '-q']);
            $git->run(['config', 'user.email', 'test@example.test']);
            $git->run(['config', 'user.name', 'Test']);
            file_put_contents($repoDir . '/README.md', "# Test\n");
            $git->run(['add', 'README.md']);
            $git->run(['commit', '-q', '-m', 'init']);
            $realSha = $git->resolve('HEAD');
            self::assertNotNull($realSha);

            $cmd = [
                PHP_BINARY,
                $root . '/scripts/release/verify-release-artifact.php',
                '--mode=collect',
                '--repo-path=' . $repoDir,
                '--target= 1.0.0-rc.4 ',
                '--candidate-sha=  ' . $realSha . "\n",
                '--delivery-policy=dist',
                '--output-evidence=' . $outEv,
                '--format=json',
            ];
            $pipes = [];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($proc);
            /** @var array<int, resource> $pipes */
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);

            self::assertNotSame(0, $code);
            $report = json_decode($stdout, true);
            self::assertIsArray($report);
            self::assertSame('INSPECTION_ONLY', $report['status'] ?? null);
            $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
            $targetNode = is_array($checks['target_version_syntax'] ?? null) ? $checks['target_version_syntax'] : [];
            $shaNode = is_array($checks['candidate_sha_and_git'] ?? null) ? $checks['candidate_sha_and_git'] : [];
            self::assertSame('FAIL', $targetNode['status'] ?? null);
            self::assertSame('FAIL', $shaNode['status'] ?? null);
            $shaMsg = is_string($shaNode['message'] ?? null) ? $shaNode['message'] : '';
            self::assertStringContainsString('40-character hexadecimal commit hash', $shaMsg);
        } finally {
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

    public function testD80GitRepositoryExportTreeValidatesNestedFilesAndFailsOnWriteFailureAndAbnormalBatch(): void
    {
        $dir = sys_get_temp_dir() . '/d80-' . bin2hex(random_bytes(4));
        $repoDir = $dir . '/repo';
        $exportOk = $dir . '/export-ok';
        $exportFail = $dir . '/export-write-fail';
        mkdir($repoDir . '/src/Sub', 0700, true);
        mkdir($exportOk, 0700, true);
        // Pre-create writable parent directory AND a directory at the target file path so mkdir succeeds and file_put_contents fails
        mkdir($exportFail . '/src/Sub/Nested.php', 0700, true);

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

            $threwWrite = false;
            try {
                $git->exportTree($sha, $exportFail);
            } catch (\RuntimeException $e) {
                $threwWrite = str_contains($e->getMessage(), 'Unable to write snapshot file src/Sub/Nested.php');
            }
            self::assertTrue($threwWrite, 'exportTree must fail closed when file_put_contents fails.');

            // Invalid revision fails at listTreeBlobs
            $threwInvalid = false;
            try {
                $git->exportTree(str_repeat('f', 40), $exportOk);
            } catch (\RuntimeException $e) {
                $threwInvalid = str_contains($e->getMessage(), 'Unable to list tree for');
            }
            self::assertTrue($threwInvalid, 'exportTree must fail closed on invalid revision.');

            // Actual git cat-file --batch abnormal exit (exit 7 after streaming all bytes) with valid SHA
            $realGit = trim((string) shell_exec('command -v git'));
            self::assertNotSame('', $realGit);
            mkdir($dir . '/bin', 0700, true);
            $flagFile = $dir . '/force-batch-exit7';
            $gitWrapper = $dir . '/bin/git';
            $wrapperScript = <<<SH
#!/usr/bin/env sh
"$realGit" "\$@"
rc=\$?
case " \$* " in
  *" cat-file --batch "*)
    if [ -f "$flagFile" ]; then
      exit 7
    fi
    ;;
esac
exit \$rc
SH;
            file_put_contents($gitWrapper, $wrapperScript);
            chmod($gitWrapper, 0755);

            $origPath = getenv('PATH');
            $exportBatchOk = $dir . '/export-batch-ok';
            $exportBatchFail = $dir . '/export-batch-fail';
            mkdir($exportBatchOk, 0700, true);
            mkdir($exportBatchFail, 0700, true);

            try {
                putenv('PATH=' . $dir . '/bin:' . (is_string($origPath) ? $origPath : '/usr/bin:/bin'));

                // Positive control (exit 0)
                $batchOk = $git->exportTree($sha, $exportBatchOk);
                self::assertSame(['src/Sub/Nested.php'], $batchOk['files']);
                self::assertSame("<?php\n// nested\n", file_get_contents($exportBatchOk . '/src/Sub/Nested.php'));

                // Abnormal completion (exit 7 after streaming all blob bytes)
                file_put_contents($flagFile, '1');
                $threwBatch = false;
                try {
                    $git->exportTree($sha, $exportBatchFail);
                } catch (\RuntimeException $e) {
                    $threwBatch = $e->getMessage() === 'git cat-file exited with status 7';
                }
                self::assertTrue($threwBatch, 'exportTree must throw exact git cat-file exit status failure even after all bytes stream.');
            } finally {
                if ($origPath === false) {
                    putenv('PATH');
                } else {
                    putenv('PATH=' . $origPath);
                }
            }
        } finally {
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
        $dir = sys_get_temp_dir() . '/d86-git-' . bin2hex(random_bytes(4));
        $tplDir = sys_get_temp_dir() . '/d86-tpl-' . bin2hex(random_bytes(4));
        mkdir($dir . '/docs/guides', 0700, true);
        mkdir($dir . '/src', 0700, true);
        mkdir($tplDir . '/info', 0700, true);
        file_put_contents($tplDir . '/info/attributes', "README.md export-ignore\n");

        $origTpl = getenv('GIT_TEMPLATE_DIR');
        try {
            $git = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\GitRepository($dir);
            $git->run(['init', '-q']);
            $git->run(['config', 'user.email', 'test@example.test']);
            $git->run(['config', 'user.name', 'Test']);

            foreach (['README.md', 'LICENSE', 'CHANGELOG.md', 'SECURITY.md', 'llms.txt', 'src/Stub.php', 'docs/guides/USAGE_GUIDE.md'] as $rf) {
                file_put_contents($dir . '/' . $rf, "ok\n");
            }
            file_put_contents($dir . '/composer.json', json_encode([
                'name' => ReleaseContract::PACKAGE_NAME,
                'license' => ReleaseContract::LICENSE,
            ], JSON_THROW_ON_ERROR));
            $git->run(['add', '.']);
            $git->run(['commit', '-q', '-m', 'base']);

            $verifier = new ReleaseArtifactVerifier();
            $cases = [
                'wildcard-override' => ["README.md export-ignore\n*.md -export-ignore\n", 'PASS'],
                'globstar-override' => ["README.md export-ignore\n**/README.md -export-ignore\n", 'PASS'],
                'root-anchored-only' => ["/USAGE_GUIDE.md export-ignore\n", 'PASS'],
                'direct-export-ignore' => ["README.md export-ignore\n", 'FAIL'],
            ];

            foreach ($cases as $label => [$rules, $expectedStatus]) {
                file_put_contents($dir . '/.gitattributes', $rules);
                $git->run(['add', '.gitattributes']);
                $git->run(['commit', '-q', '-m', $label]);
                $sha = $git->resolve('HEAD');
                self::assertNotNull($sha);

                $archiveRes = $verifier->evaluateCandidateArchiveExport($dir, $sha);
                self::assertSame($expectedStatus, $archiveRes['status'], $label . ' (dual-archive owner): ' . $archiveRes['message']);
                if ($expectedStatus === 'FAIL') {
                    self::assertStringContainsString('omits required release content file(s): README.md', $archiveRes['message']);
                    $gitArchiveDetails = is_array($archiveRes['details']['git_archive'] ?? null) ? $archiveRes['details']['git_archive'] : [];
                    $missingFiles = is_array($gitArchiveDetails['required_files_missing'] ?? null) ? $gitArchiveDetails['required_files_missing'] : [];
                    self::assertContains('README.md', $missingFiles);
                }
            }

            // Full canonical verify() with retained reviewed_archives_dir + override rules + post-collection .git/info/attributes & GIT_TEMPLATE_DIR poison
            $fixtureRepo = new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\ReleaseRepositoryFixture();
            try {
                $fixtureRepo->populateRelease('1.0.0-rc.4');
                // Override rule exposes any default-regex precheck reintroduction
                $fixtureRepo->write('.gitattributes', "README.md export-ignore\nREADME.md -export-ignore\n");
                $cleanSha = $fixtureRepo->commit('override-unset');
                $semanticReviewFile = $fixtureRepo->semanticReviewFile('1.0.0-rc.4', $cleanSha);
                $retainedDir = $fixtureRepo->retainedArchivesDir();
                $gitTarShaBefore = hash_file('sha256', $retainedDir . '/git-candidate.tar');
                $compTarShaBefore = hash_file('sha256', $retainedDir . '/composer-candidate.tar');

                // Mutate local .git/info/attributes and GIT_TEMPLATE_DIR AFTER collection
                file_put_contents($fixtureRepo->path . '/.git/info/attributes', "README.md export-ignore\n");
                putenv('GIT_TEMPLATE_DIR=' . $tplDir);

                $verifyRes = $verifier->verify([
                    'target' => '1.0.0-rc.4',
                    'candidate_sha' => $cleanSha,
                    'repo_path' => $fixtureRepo->path,
                    'semantic_review_file' => $semanticReviewFile,
                    'reviewed_archives_dir' => $retainedDir,
                    'is_qualifying' => true,
                ]);
                self::assertSame('PASS', $verifyRes['status'], implode("\n", $verifyRes['failures']));
                self::assertSame('PASS', $verifyRes['checks']['distribution_safety']['status'] ?? null);
                self::assertSame('PASS', $verifyRes['checks']['candidate_archive_export']['status'] ?? null);
                self::assertSame($gitTarShaBefore, hash_file('sha256', $retainedDir . '/git-candidate.tar'));
                self::assertSame($compTarShaBefore, hash_file('sha256', $retainedDir . '/composer-candidate.tar'));

                // Forbidden artifact check remains independent in distribution_safety
                $snapshotDir = $dir . '-snapshot';
                mkdir($snapshotDir, 0700, true);
                (new \Maatify\RateLimiter\Tests\Support\ReleaseVerification\GitRepository($fixtureRepo->path))->exportTree($cleanSha, $snapshotDir);
                file_put_contents($snapshotDir . '/.env', "SECRET=1\n");
                $safetyForbidden = $verifier->evaluateDistributionSafety($snapshotDir);
                self::assertSame('FAIL', $safetyForbidden['status']);
                self::assertStringContainsString('.env', $safetyForbidden['message']);
            } finally {
                $fixtureRepo->cleanup();
            }
        } finally {
            if ($origTpl === false) {
                putenv('GIT_TEMPLATE_DIR');
            } else {
                putenv('GIT_TEMPLATE_DIR=' . $origTpl);
            }
            ReleaseContract::removeTree($dir);
            ReleaseContract::removeTree($tplDir);
            ReleaseContract::removeTree($dir . '-snapshot');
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
