<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\CI;

use PHPUnit\Framework\TestCase;

final class Group6CiHarnessRegressionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(__DIR__ . '/../../..');
    }

    /**
     * @param list<string> $cmd
     * @param array<string, string> $env
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCmd(array $cmd, array $env = [], ?string $cwd = null): array
    {
        $baseEnv = array_filter(getenv(), 'is_string');
        foreach ($env as $k => $v) {
            $baseEnv[$k] = $v;
        }
        $pipes = [];
        $proc = proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd ?? $this->root,
            $baseEnv,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public function testD89AndD99RunPhpunit32bitBoundedReadinessAndCleanupFailure(): void
    {
        $tmp = sys_get_temp_dir() . '/d89-d99-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0700, true);
        $fakeDocker = $tmp . '/fake-docker.sh';
        file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env bash
case "${1:-}" in
    --version) echo "Docker version fake"; exit 0 ;;
    build) exit 0 ;;
    network)
        if [[ "${2:-}" == "create" ]]; then echo "net-id"; exit 0; fi
        if [[ "${2:-}" == "rm" ]]; then exit "${FAKE_NET_RM_STATUS:-0}"; fi
        ;;
    run)
        if [[ "${2:-}" == "-d" ]]; then echo "cid"; exit 0; fi
        exit "${FAKE_PHP_RUN_STATUS:-0}"
        ;;
    exec)
        if [[ "${FAKE_PING_FAIL:-0}" == "1" ]]; then exit 1; fi
        echo "PONG"; exit 0
        ;;
    rm) exit "${FAKE_RM_STATUS:-0}" ;;
esac
exit 0
SH);
        chmod($fakeDocker, 0755);

        try {
            // D89: Bounded readiness failure exits non-zero quickly
            $resTimeout = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                [
                    'REDIS_INTEGRATION_DOCKER_BIN' => $fakeDocker,
                    'REDIS_32BIT_READY_ATTEMPTS' => '2',
                    'FAKE_PING_FAIL' => '1',
                ],
            );
            self::assertNotSame(0, $resTimeout['code']);
            self::assertStringContainsString('failed to become ready', $resTimeout['stderr']);

            // D99: Test passes (0), cleanup fails (9) -> overall exits non-zero (9)
            $resCleanupFail = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                [
                    'REDIS_INTEGRATION_DOCKER_BIN' => $fakeDocker,
                    'REDIS_32BIT_READY_ATTEMPTS' => '2',
                    'FAKE_RM_STATUS' => '9',
                ],
            );
            self::assertSame(9, $resCleanupFail['code']);
            self::assertStringContainsString('cleanup failed', $resCleanupFail['stderr']);

            // D99: Test fails (7), cleanup also fails (9) -> preserves test exit code (7)
            $resPreserveTestFail = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                [
                    'REDIS_INTEGRATION_DOCKER_BIN' => $fakeDocker,
                    'REDIS_32BIT_READY_ATTEMPTS' => '2',
                    'FAKE_PHP_RUN_STATUS' => '7',
                    'FAKE_RM_STATUS' => '9',
                ],
            );
            self::assertSame(7, $resPreserveTestFail['code']);
        } finally {
            @unlink($fakeDocker);
            @rmdir($tmp);
        }
    }

    public function testD90RunWithRedisServiceHandlesSpacesInDockerPath(): void
    {
        $tmp = sys_get_temp_dir() . '/d90 dir ' . bin2hex(random_bytes(4));
        mkdir($tmp, 0700, true);
        $fakeDocker = $tmp . '/fake docker.sh';
        copy($this->root . '/tests/Support/Redis/fake-docker.sh', $fakeDocker);
        chmod($fakeDocker, 0755);

        try {
            $res = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-with-redis-service.sh', 'true'],
                [
                    'REDIS_INTEGRATION_DOCKER_BIN' => $fakeDocker,
                    'REDIS_FAKE_COMPOSE_UP_STATUS' => '0',
                    'REDIS_FAKE_COMPOSE_DOWN_STATUS' => '0',
                ],
            );
            self::assertSame(0, $res['code'], $res['stderr']);
        } finally {
            @unlink($fakeDocker);
            @rmdir($tmp);
        }
    }

    public function testD91SingleConsumerVerificationEnablesFailFastInNestedBash(): void
    {
        $script = (string) file_get_contents($this->root . '/scripts/ci/run-single-consumer-verification.sh');
        self::assertStringContainsString('bash -euo pipefail -c', $script);
    }

    public function testD92AssertEffectivePlatformUnsetFailsClosedOnGrepError(): void
    {
        $tmp = sys_get_temp_dir() . '/d92-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0700, true);
        $fakeGrep = $tmp . '/grep';
        file_put_contents($fakeGrep, "#!/usr/bin/env bash\necho 'injected grep failure' >&2\nexit 2\n");
        chmod($fakeGrep, 0755);

        try {
            $res = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/assert-effective-platform-unset.sh', $this->root],
                ['PATH' => $tmp . ':' . (string) getenv('PATH')],
            );
            self::assertNotSame(0, $res['code']);
            self::assertStringContainsString('pattern scan failed', $res['stderr']);
        } finally {
            @unlink($fakeGrep);
            @rmdir($tmp);
        }
    }

    public function testD93CanonicalCvhRejectsConsumerVerificationScriptOverride(): void
    {
        $res = $this->runCmd(
            ['bash', $this->root . '/scripts/ci/run-consumer-verification.sh'],
            ['CONSUMER_VERIFICATION_SCRIPT' => 'noop.php'],
        );
        self::assertNotSame(0, $res['code']);
        self::assertStringContainsString('CONSUMER_VERIFICATION_SCRIPT override is prohibited', $res['stderr']);
    }

    public function testD97CheckPhpSyntaxFailsOnMissingTrackedFile(): void
    {
        $tmp = sys_get_temp_dir() . '/d97-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0700, true);
        try {
            $this->runCmd(['git', 'init', '-q'], [], $tmp);
            file_put_contents($tmp . '/a.php', "<?php\n");
            file_put_contents($tmp . '/b.php', "<?php\n");
            $this->runCmd(['git', 'add', 'a.php', 'b.php'], [], $tmp);
            unlink($tmp . '/b.php');

            $res = $this->runCmd(['bash', $this->root . '/scripts/ci/check-php-syntax.sh'], [], $tmp);
            self::assertNotSame(0, $res['code']);
            self::assertStringContainsString('Tracked PHP file is missing', $res['stderr']);
        } finally {
            @unlink($tmp . '/a.php');
            // Remove .git recursively
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $item) {
                if ($item instanceof \SplFileInfo) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
            }
            @rmdir($tmp);
        }
    }

    public function testD98ComposerUpdateScriptFailsClosedOnMissingBackupAndHashFailure(): void
    {
        $script = (string) file_get_contents($this->root . '/scripts/ci/composer-update-actual-platform.sh');
        self::assertStringContainsString('if [[ ! -f "$ORIG_BACKUP" ]]', $script);
        self::assertStringContainsString('LOCK_SHA256="$(hash_file composer.lock)"', $script);
    }

    public function testD103RunPhpunitWithRedisRejectsStatusOverride(): void
    {
        $res = $this->runCmd(
            ['bash', $this->root . '/scripts/ci/run-phpunit-with-redis.sh'],
            ['REDIS_INTEGRATION_TEST_STATUS' => '0'],
        );
        self::assertNotSame(0, $res['code']);
        self::assertStringContainsString('REDIS_INTEGRATION_TEST_STATUS override is prohibited', $res['stderr']);
    }
}
