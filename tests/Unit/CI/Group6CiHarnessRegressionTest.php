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
        /** @var array<int, resource> $pipes */
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function tempDir(string $label): string
    {
        $dir = sys_get_temp_dir() . '/' . $label . '-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true));

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function writeExecutable(string $path, string $contents): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0700, true));
        }
        self::assertNotFalse(file_put_contents($path, $contents));
        chmod($path, 0755);
    }

    private function pathWith(string $directory): string
    {
        return $directory . ':' . (string) getenv('PATH');
    }

    /** @return array{tool: string, path: string} */
    private function realHashTool(): array
    {
        foreach (['sha256sum', 'shasum'] as $tool) {
            $path = trim((string) shell_exec('command -v ' . $tool . ' 2>/dev/null'));
            if ($path !== '') {
                return ['tool' => $tool, 'path' => $path];
            }
        }

        self::fail('No SHA-256 command is available for the CI harness tests.');
    }

    private function createFakePhp32Docker(string $path): void
    {
        $this->writeExecutable($path, <<<'SH'
#!/usr/bin/env bash
set -u
printf 'CALL %s\n' "$*" >> "$DOCKER_LOG"
case "${1:-}" in
    --version)
        printf 'Docker version fake\n'
        exit 0
        ;;
    build)
        exit "${FAKE_BUILD_STATUS:-0}"
        ;;
    network)
        case "${2:-}" in
            create)
                for arg in "$@"; do
                    if [[ "$arg" == maatify.php32.run=* ]]; then
                        printf '%s\n' "${arg#maatify.php32.run=}" > "${DOCKER_LOG}.net_owner"
                    fi
                done
                exit "${FAKE_NETWORK_CREATE_STATUS:-0}"
                ;;
            inspect)
                if [[ "${3:-}" == '--format' ]]; then
                    if [[ -n "${FAKE_NETWORK_OWNER_INSPECT_STATUS:-}" && "${FAKE_NETWORK_OWNER_INSPECT_STATUS}" != '0' ]]; then
                        if [[ "${FAKE_NETWORK_OWNER_INSPECT_STDOUT:-}" == 'match' && -f "${DOCKER_LOG}.net_owner" ]]; then
                            cat "${DOCKER_LOG}.net_owner"
                        fi
                        exit "${FAKE_NETWORK_OWNER_INSPECT_STATUS}"
                    fi
                    if [[ "${FAKE_NETWORK_OWNER_MATCH:-1}" == 'same-suffix' ]]; then
                        printf '%s\n' "${5#maatify-rl-php32-}"
                    elif [[ "${FAKE_NETWORK_OWNER_MATCH:-1}" == '1' && -f "${DOCKER_LOG}.net_owner" ]]; then
                        cat "${DOCKER_LOG}.net_owner"
                    else
                        printf 'other-run\n'
                    fi
                    exit 0
                fi
                if [[ "${FAKE_NETWORK_EXISTS:-0}" == '1' ]]; then
                    printf '[{"Name":"%s"}]\n' "${3:-}"
                    exit 0
                fi
                if [[ -n "${FAKE_NETWORK_INSPECT_ERR:-}" ]]; then
                    printf '%s\n' "$FAKE_NETWORK_INSPECT_ERR" >&2
                    exit "${FAKE_NETWORK_INSPECT_STATUS:-1}"
                fi
                if [[ -n "${FAKE_NETWORK_INSPECT_STATUS:-}" && "${FAKE_NETWORK_INSPECT_STATUS}" != '0' ]]; then
                    printf 'Error response from daemon: network inspect failed\n' >&2
                    exit "${FAKE_NETWORK_INSPECT_STATUS}"
                fi
                printf 'Error: No such network: %s\n' "${3:-}" >&2
                exit 1
                ;;
            rm)
                printf 'NETWORK_RM %s\n' "$*" >> "$DOCKER_LOG"
                exit "${FAKE_NET_RM_STATUS:-0}"
                ;;
        esac
        ;;
    container)
        case "${2:-}" in
            inspect)
                if [[ "${3:-}" == '--format' ]]; then
                    if [[ -n "${FAKE_CONTAINER_OWNER_INSPECT_STATUS:-}" && "${FAKE_CONTAINER_OWNER_INSPECT_STATUS}" != '0' ]]; then
                        if [[ "${FAKE_CONTAINER_OWNER_INSPECT_STDOUT:-}" == 'match' && -f "${DOCKER_LOG}.container_owner" ]]; then
                            cat "${DOCKER_LOG}.container_owner"
                        fi
                        exit "${FAKE_CONTAINER_OWNER_INSPECT_STATUS}"
                    fi
                    if [[ "${FAKE_CONTAINER_OWNER_MATCH:-1}" == 'same-suffix' ]]; then
                        printf '%s\n' "${5#maatify-rl-php32-redis-}"
                    elif [[ "${FAKE_CONTAINER_OWNER_MATCH:-1}" == '1' && -f "${DOCKER_LOG}.container_owner" ]]; then
                        cat "${DOCKER_LOG}.container_owner"
                    else
                        printf 'other-run\n'
                    fi
                    exit 0
                fi
                if [[ "${FAKE_CONTAINER_ABSENT_AFTER_RM:-0}" == '1' && -f "${DOCKER_LOG}.container_rm_called" ]]; then
                    printf 'Error: No such container: %s\n' "${3:-}" >&2
                    exit 1
                fi
                if [[ "${FAKE_CONTAINER_EXISTS:-0}" == '1' ]]; then
                    printf '[{"Id":"fake"}]\n'
                    exit 0
                fi
                if [[ -n "${FAKE_CONTAINER_INSPECT_ERR:-}" ]]; then
                    printf '%s\n' "$FAKE_CONTAINER_INSPECT_ERR" >&2
                    exit "${FAKE_CONTAINER_INSPECT_STATUS:-1}"
                fi
                if [[ -n "${FAKE_CONTAINER_INSPECT_STATUS:-}" && "${FAKE_CONTAINER_INSPECT_STATUS}" != '0' ]]; then
                    printf 'Error response from daemon: container inspect failed\n' >&2
                    exit "${FAKE_CONTAINER_INSPECT_STATUS}"
                fi
                printf 'Error: No such container: %s\n' "${3:-}" >&2
                exit 1
                ;;
        esac
        ;;
    run)
        if [[ "${2:-}" == '-d' ]]; then
            for arg in "$@"; do
                if [[ "$arg" == maatify.php32.run=* ]]; then
                    printf '%s\n' "${arg#maatify.php32.run=}" > "${DOCKER_LOG}.container_owner"
                fi
            done
            exit "${FAKE_REDIS_START_STATUS:-0}"
        fi
        if [[ "$*" == *'php -r'* ]]; then
            exit "${FAKE_WIDTH_STATUS:-0}"
        fi
        if [[ "$*" == *'check-php-runtime-security.php'* ]]; then
            exit "${FAKE_SECURITY_STATUS:-0}"
        fi
        if [[ "$*" == *'vendor/bin/phpunit'* ]]; then
            printf 'PHPUNIT %s\n' "$*" >> "$DOCKER_LOG"
            exit "${FAKE_PHPUNIT_STATUS:-0}"
        fi
        exit 0
        ;;
    exec)
        if [[ "$*" == *'redis-cli ping'* ]]; then
            if [[ "${FAKE_PING_FAIL:-0}" == '1' ]]; then
                exit 1
            fi
            printf 'PONG\n'
            exit 0
        fi
        if [[ "$*" == *'redis-server --version'* ]]; then
            printf 'redis-server v7.0.15\n'
            exit 0
        fi
        exit 0
        ;;
    rm)
        printf 'CONTAINER_RM %s\n' "$*" >> "$DOCKER_LOG"
        : > "${DOCKER_LOG}.container_rm_called"
        exit "${FAKE_RM_STATUS:-0}"
        ;;
esac
exit 0
SH);
    }

    public function testD89AndD99RunPhpunit32bitBoundedReadinessAndCleanupFailure(): void
    {
        $tmp = $this->tempDir('d89-d99');
        $fakeDocker = $tmp . '/fake-docker.sh';
        $log = $tmp . '/docker.log';
        $this->createFakePhp32Docker($fakeDocker);

        $baseEnv = [
            'REDIS_INTEGRATION_DOCKER_BIN' => $fakeDocker,
            'REDIS_32BIT_READY_ATTEMPTS' => '2',
            'DOCKER_LOG' => $log,
        ];

        try {
            @unlink($log);
            $success = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh', '--group', 'php32', '--filter', 'Consumer'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(0, $success['code'], $success['stderr']);
            $successLog = (string) file_get_contents($log);
            self::assertStringContainsString('PHPUNIT ', $successLog);
            self::assertStringContainsString('--group php32 --filter Consumer', $successLog);

            @unlink($log);
            $phpunitFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '7', 'FAKE_RM_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(7, $phpunitFailure['code']);
            self::assertStringContainsString('PHPUNIT ', (string) file_get_contents($log));

            @unlink($log);
            $cleanupFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '9', 'FAKE_CONTAINER_EXISTS' => '1'],
            );
            self::assertSame(9, $cleanupFailure['code']);
            self::assertStringContainsString('container cleanup failed', $cleanupFailure['stderr']);
            self::assertStringContainsString('NETWORK_RM ', (string) file_get_contents($log));

            @unlink($log);
            $containerAlreadyAbsent = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '1', 'FAKE_CONTAINER_EXISTS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(0, $containerAlreadyAbsent['code'], $containerAlreadyAbsent['stderr']);
            self::assertStringContainsString('already absent during cleanup', $containerAlreadyAbsent['stderr']);

            @unlink($log);
            $networkAlreadyAbsent = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '1', 'FAKE_NETWORK_EXISTS' => '0'],
            );
            self::assertSame(0, $networkAlreadyAbsent['code'], $networkAlreadyAbsent['stderr']);
            self::assertStringContainsString('already absent during cleanup', $networkAlreadyAbsent['stderr']);

            @unlink($log);
            $preserveFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '7', 'FAKE_RM_STATUS' => '9'],
            );
            self::assertSame(7, $preserveFailure['code']);

            @unlink($log);
            $widthFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_WIDTH_STATUS' => '3', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0'],
            );
            self::assertSame(3, $widthFailure['code']);
            self::assertStringNotContainsString('PHPUNIT ', (string) file_get_contents($log));

            @unlink($log);
            $securityFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_SECURITY_STATUS' => '4', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0'],
            );
            self::assertSame(4, $securityFailure['code']);
            self::assertStringNotContainsString('PHPUNIT ', (string) file_get_contents($log));

            @unlink($log);
            $readinessFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PING_FAIL' => '1', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0'],
            );
            self::assertSame(1, $readinessFailure['code']);
            self::assertStringContainsString('failed to become ready', $readinessFailure['stderr']);
            $readinessLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('PHPUNIT ', $readinessLog);
            self::assertStringContainsString('CONTAINER_RM ', $readinessLog);
            self::assertStringContainsString('NETWORK_RM ', $readinessLog);

            @unlink($log);
            $networkAbsentFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_NETWORK_CREATE_STATUS' => '5', 'FAKE_NETWORK_EXISTS' => '0', 'FAKE_PHPUNIT_STATUS' => '0'],
            );
            self::assertSame(5, $networkAbsentFailure['code']);
            $networkAbsentLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('PHPUNIT ', $networkAbsentLog);
            self::assertStringNotContainsString('CONTAINER_RM ', $networkAbsentLog);
            self::assertStringNotContainsString('NETWORK_RM ', $networkAbsentLog);
            self::assertStringContainsString('network was confirmed absent', $networkAbsentFailure['stderr']);
            self::assertStringContainsString('container creation was not attempted', $networkAbsentFailure['stderr']);

            @unlink($log);
            $networkPartialFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_NETWORK_CREATE_STATUS' => '5', 'FAKE_NETWORK_EXISTS' => '1', 'FAKE_NETWORK_OWNER_MATCH' => '1', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(5, $networkPartialFailure['code']);
            $networkPartialLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('PHPUNIT ', $networkPartialLog);
            self::assertStringNotContainsString('CONTAINER_RM ', $networkPartialLog);
            self::assertStringContainsString('NETWORK_RM ', $networkPartialLog);
            self::assertStringContainsString('Removed the partially created 32-bit Redis network.', $networkPartialFailure['stderr']);

            @unlink($log);
            $networkConflictSkipped = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_NETWORK_CREATE_STATUS' => '1', 'FAKE_NETWORK_EXISTS' => '1', 'FAKE_NETWORK_OWNER_MATCH' => '0', 'FAKE_PHPUNIT_STATUS' => '0'],
            );
            self::assertSame(1, $networkConflictSkipped['code']);
            self::assertStringNotContainsString('NETWORK_RM ', (string) file_get_contents($log));
            self::assertStringContainsString('not owned by this run; skipping cleanup', $networkConflictSkipped['stderr']);

            @unlink($log);
            $networkConflictSameSuffix = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_NETWORK_CREATE_STATUS' => '5', 'FAKE_NETWORK_EXISTS' => '1', 'FAKE_NETWORK_OWNER_MATCH' => 'same-suffix', 'FAKE_PHPUNIT_STATUS' => '0'],
            );
            self::assertSame(5, $networkConflictSameSuffix['code']);
            self::assertStringNotContainsString('NETWORK_RM ', (string) file_get_contents($log));
            self::assertStringContainsString('not owned by this run; skipping cleanup', $networkConflictSameSuffix['stderr']);

            @unlink($log);
            $networkOwnerInspectFailed = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_NETWORK_CREATE_STATUS' => '5', 'FAKE_NETWORK_EXISTS' => '1', 'FAKE_NETWORK_OWNER_INSPECT_STATUS' => '7', 'FAKE_NETWORK_OWNER_INSPECT_STDOUT' => 'match', 'FAKE_PHPUNIT_STATUS' => '0'],
            );
            self::assertSame(5, $networkOwnerInspectFailed['code']);
            self::assertStringNotContainsString('NETWORK_RM ', (string) file_get_contents($log));
            self::assertStringContainsString('Unable to confirm ownership', $networkOwnerInspectFailed['stderr']);
            self::assertStringNotContainsString('not owned by this run', $networkOwnerInspectFailed['stderr']);

            @unlink($log);
            $networkInspectError = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_NETWORK_CREATE_STATUS' => '5', 'FAKE_NETWORK_INSPECT_STATUS' => '2', 'FAKE_PHPUNIT_STATUS' => '0'],
            );
            self::assertSame(5, $networkInspectError['code']);
            self::assertStringContainsString('Unable to confirm whether the 32-bit Redis network exists', $networkInspectError['stderr']);

            @unlink($log);
            $redisAbsentFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_REDIS_START_STATUS' => '5', 'FAKE_CONTAINER_EXISTS' => '0', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(5, $redisAbsentFailure['code']);
            $redisAbsentLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('PHPUNIT ', $redisAbsentLog);
            self::assertStringNotContainsString('CONTAINER_RM ', $redisAbsentLog);
            self::assertStringContainsString('NETWORK_RM ', $redisAbsentLog);
            self::assertStringContainsString('container was confirmed absent', $redisAbsentFailure['stderr']);

            @unlink($log);
            $redisPartialFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_REDIS_START_STATUS' => '5', 'FAKE_CONTAINER_EXISTS' => '1', 'FAKE_CONTAINER_OWNER_MATCH' => '1', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '9', 'FAKE_NETWORK_EXISTS' => '1'],
            );
            self::assertSame(5, $redisPartialFailure['code']);
            $redisPartialLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('PHPUNIT ', $redisPartialLog);
            self::assertStringContainsString('CONTAINER_RM ', $redisPartialLog);
            self::assertStringContainsString('NETWORK_RM ', $redisPartialLog);
            self::assertStringContainsString('Removed the partially created 32-bit Redis container.', $redisPartialFailure['stderr']);
            self::assertStringContainsString('network cleanup failed', $redisPartialFailure['stderr']);

            @unlink($log);
            $redisConflictSkipped = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_REDIS_START_STATUS' => '125', 'FAKE_CONTAINER_EXISTS' => '1', 'FAKE_CONTAINER_OWNER_MATCH' => '0', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(125, $redisConflictSkipped['code']);
            $redisConflictLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('CONTAINER_RM ', $redisConflictLog);
            self::assertStringContainsString('NETWORK_RM ', $redisConflictLog);
            self::assertStringContainsString('not owned by this run; skipping cleanup', $redisConflictSkipped['stderr']);

            @unlink($log);
            $redisConflictSameSuffix = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_REDIS_START_STATUS' => '125', 'FAKE_CONTAINER_EXISTS' => '1', 'FAKE_CONTAINER_OWNER_MATCH' => 'same-suffix', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(125, $redisConflictSameSuffix['code']);
            $redisSameSuffixLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('CONTAINER_RM ', $redisSameSuffixLog);
            self::assertStringContainsString('NETWORK_RM ', $redisSameSuffixLog);
            self::assertStringContainsString('not owned by this run; skipping cleanup', $redisConflictSameSuffix['stderr']);

            foreach (['', 'match'] as $ownerStdoutMode) {
                @unlink($log);
                $redisOwnerInspectFailed = $this->runCmd(
                    ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                    $baseEnv + [
                        'FAKE_REDIS_START_STATUS' => '5',
                        'FAKE_CONTAINER_EXISTS' => '1',
                        'FAKE_CONTAINER_OWNER_INSPECT_STATUS' => '7',
                        'FAKE_CONTAINER_OWNER_INSPECT_STDOUT' => $ownerStdoutMode,
                        'FAKE_PHPUNIT_STATUS' => '0',
                        'FAKE_NET_RM_STATUS' => '0',
                    ],
                );
                self::assertSame(5, $redisOwnerInspectFailed['code']);
                $redisOwnerInspectLog = (string) file_get_contents($log);
                self::assertStringNotContainsString('CONTAINER_RM ', $redisOwnerInspectLog);
                self::assertStringContainsString('NETWORK_RM ', $redisOwnerInspectLog);
                self::assertStringContainsString('Unable to confirm ownership', $redisOwnerInspectFailed['stderr']);
                self::assertStringNotContainsString('not owned by this run', $redisOwnerInspectFailed['stderr']);
            }

            @unlink($log);
            @unlink($log . '.container_rm_called');
            $redisPartialAlreadyAbsent = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + [
                    'FAKE_REDIS_START_STATUS' => '5',
                    'FAKE_CONTAINER_EXISTS' => '1',
                    'FAKE_CONTAINER_OWNER_MATCH' => '1',
                    'FAKE_RM_STATUS' => '1',
                    'FAKE_CONTAINER_ABSENT_AFTER_RM' => '1',
                    'FAKE_PHPUNIT_STATUS' => '0',
                    'FAKE_NET_RM_STATUS' => '0',
                ],
            );
            self::assertSame(5, $redisPartialAlreadyAbsent['code']);
            $redisPartialAbsentLog = (string) file_get_contents($log);
            self::assertStringContainsString('CONTAINER_RM ', $redisPartialAbsentLog);
            self::assertStringContainsString('NETWORK_RM ', $redisPartialAbsentLog);
            self::assertStringContainsString('already absent during cleanup', $redisPartialAlreadyAbsent['stderr']);
            @unlink($log . '.container_rm_called');

            foreach ([
                'Error: No such network: target',
                'Error: context unavailable: context not found',
                'Error: Docker configuration does not exist',
            ] as $unrelatedDiag) {
                @unlink($log);
                $redisUnrelatedInspect = $this->runCmd(
                    ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                    $baseEnv + ['FAKE_REDIS_START_STATUS' => '5', 'FAKE_CONTAINER_INSPECT_STATUS' => '1', 'FAKE_CONTAINER_INSPECT_ERR' => $unrelatedDiag, 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
                );
                self::assertSame(5, $redisUnrelatedInspect['code']);
                $redisUnrelatedLog = (string) file_get_contents($log);
                self::assertStringNotContainsString('CONTAINER_RM ', $redisUnrelatedLog);
                self::assertStringContainsString('NETWORK_RM ', $redisUnrelatedLog);
                self::assertStringContainsString('Unable to confirm whether the 32-bit Redis container exists', $redisUnrelatedInspect['stderr']);
            }

            @unlink($log);
            $redisInspectError = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_REDIS_START_STATUS' => '5', 'FAKE_CONTAINER_INSPECT_STATUS' => '2', 'FAKE_PHPUNIT_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '0'],
            );
            self::assertSame(5, $redisInspectError['code']);
            $redisInspectLog = (string) file_get_contents($log);
            self::assertStringNotContainsString('CONTAINER_RM ', $redisInspectLog);
            self::assertStringContainsString('NETWORK_RM ', $redisInspectLog);
            self::assertStringContainsString('Unable to confirm whether the 32-bit Redis container exists', $redisInspectError['stderr']);

            @unlink($log);
            $networkCleanupFailure = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-phpunit-32bit.sh'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '0', 'FAKE_RM_STATUS' => '0', 'FAKE_NET_RM_STATUS' => '8', 'FAKE_NETWORK_EXISTS' => '1'],
            );
            self::assertSame(8, $networkCleanupFailure['code']);
            self::assertStringContainsString('network cleanup failed', $networkCleanupFailure['stderr']);
        } finally {
            $this->removeDir($tmp);
        }
    }

    public function testD90RunWithRedisServicePreservesCheckoutAndDockerPathsWithSpaces(): void
    {
        $tmp = $this->tempDir('d90');
        $log = $tmp . '/docker.log';
        $fakeDocker = $tmp . '/fake-docker.sh';
        $this->writeExecutable($fakeDocker, <<<'SH'
#!/usr/bin/env bash
set -u
printf 'CALL' >> "$DOCKER_LOG"
for arg in "$@"; do
    printf '\t%s' "$arg" >> "$DOCKER_LOG"
done
printf '\n' >> "$DOCKER_LOG"
case " $* " in
    *' up '*) exit "${FAKE_UP_STATUS:-0}" ;;
    *' port '*) printf '127.0.0.1:6399\n' ;;
    *' down '*) exit "${FAKE_DOWN_STATUS:-0}" ;;
esac
exit 0
SH);

        $assertComposeCalls = static function (string $logPath, string $expectedCompose): void {
            $lines = array_values(array_filter(explode("\n", trim((string) file_get_contents($logPath))), static fn(string $line): bool => $line !== ''));
            self::assertCount(3, $lines);
            $expectedActions = [
                ['up', '-d', '--wait'],
                ['port', 'redis', '6379'],
                ['down', '--volumes', '--remove-orphans'],
            ];
            foreach ($expectedActions as $index => $actionTokens) {
                $parts = explode("\t", $lines[$index]);
                self::assertSame('CALL', $parts[0]);
                $argv = array_slice($parts, 1);
                self::assertCount(8, $argv);
                self::assertSame('compose', $argv[0]);
                self::assertSame('-p', $argv[1]);
                self::assertNotSame('', $argv[2]);
                self::assertSame('-f', $argv[3]);
                self::assertSame($expectedCompose, $argv[4]);
                self::assertSame($actionTokens, array_slice($argv, 5));
            }
        };

        try {
            $normalEnv = [
                'REDIS_INTEGRATION_DOCKER_BIN' => $fakeDocker,
                'DOCKER_LOG' => $log,
                'FAKE_UP_STATUS' => '0',
                'FAKE_DOWN_STATUS' => '0',
            ];
            $normal = $this->runCmd(
                ['bash', $this->root . '/scripts/ci/run-with-redis-service.sh', 'bash', '-c', 'printf "CONSUMER:%s:%s\n" "$1" "$REDIS_INTEGRATION_PORT"', '_', 'arg with space'],
                $normalEnv,
            );
            self::assertSame(0, $normal['code'], $normal['stderr']);
            self::assertStringContainsString('CONSUMER:arg with space:6399', $normal['stdout']);
            $assertComposeCalls($log, $this->root . '/docker/redis-integration/compose.yaml');

            $spaceRoot = $tmp . '/checkout with space';
            mkdir($spaceRoot . '/scripts/ci', 0700, true);
            mkdir($spaceRoot . '/docker/redis-integration', 0700, true);
            self::assertNotFalse(copy($this->root . '/scripts/ci/run-with-redis-service.sh', $spaceRoot . '/scripts/ci/run-with-redis-service.sh'));
            self::assertNotFalse(file_put_contents($spaceRoot . '/docker/redis-integration/compose.yaml', "services: {}\n"));

            @unlink($log);
            $checkoutOnly = $this->runCmd(
                ['bash', $spaceRoot . '/scripts/ci/run-with-redis-service.sh', 'bash', '-c', 'printf "CONSUMER:%s:%s\n" "$1" "$REDIS_INTEGRATION_PORT"', '_', 'arg with space'],
                $normalEnv,
            );
            self::assertSame(0, $checkoutOnly['code'], $checkoutOnly['stderr']);
            self::assertStringContainsString('CONSUMER:arg with space:6399', $checkoutOnly['stdout']);
            $assertComposeCalls($log, $spaceRoot . '/docker/redis-integration/compose.yaml');

            $spaceDocker = $tmp . '/fake docker.sh';
            self::assertNotFalse(copy($fakeDocker, $spaceDocker));
            chmod($spaceDocker, 0755);
            @unlink($log);

            $spacedEnv = [
                'REDIS_INTEGRATION_DOCKER_BIN' => $spaceDocker,
                'DOCKER_LOG' => $log,
                'FAKE_UP_STATUS' => '0',
                'FAKE_DOWN_STATUS' => '0',
            ];
            $spaced = $this->runCmd(
                ['bash', $spaceRoot . '/scripts/ci/run-with-redis-service.sh', 'bash', '-c', 'printf "CONSUMER:%s:%s\n" "$1" "$REDIS_INTEGRATION_PORT"', '_', 'arg with space'],
                $spacedEnv,
            );
            self::assertSame(0, $spaced['code'], $spaced['stderr']);
            self::assertStringContainsString('CONSUMER:arg with space:6399', $spaced['stdout']);
            $assertComposeCalls($log, $spaceRoot . '/docker/redis-integration/compose.yaml');
        } finally {
            $this->removeDir($tmp);
        }
    }

    public function testD92AssertEffectivePlatformUnsetFailsClosedOnGrepErrorAfterSuccessfulInspection(): void
    {
        $tmp = $this->tempDir('d92');
        $bin = $tmp . '/bin';
        $marker = $tmp . '/grep-called';
        $script = $this->root . '/scripts/ci/assert-effective-platform-unset.sh';
        $this->writeExecutable($bin . '/composer', <<<'SH'
#!/usr/bin/env bash
set -u
if [[ "${1:-}" == 'config' && "${2:-}" == '--list' ]]; then
    if [[ "${FAKE_CONFIG_STATUS:-0}" != '0' ]]; then
        printf 'injected config inspection failure\n' >&2
        exit "${FAKE_CONFIG_STATUS}"
    fi
    printf '%s\n' "${FAKE_CONFIG_OUTPUT:-[name] fixture}"
    exit 0
fi
exit 0
SH);

        try {
            $clean = $this->runCmd(['bash', $script, $tmp], ['PATH' => $this->pathWith($bin)]);
            self::assertSame(0, $clean['code'], $clean['stderr']);

            $override = $this->runCmd(
                ['bash', $script, $tmp],
                ['PATH' => $this->pathWith($bin), 'FAKE_CONFIG_OUTPUT' => '[platform.php] 8.4.0'],
            );
            self::assertNotSame(0, $override['code']);
            self::assertStringContainsString('override detected', $override['stderr']);

            $this->writeExecutable($bin . '/grep', <<<'SH'
#!/usr/bin/env bash
set -u
touch "$GREP_MARKER"
printf 'injected grep failure\n' >&2
exit 2
SH);
            $grepError = $this->runCmd(
                ['bash', $script, $tmp],
                ['PATH' => $this->pathWith($bin), 'GREP_MARKER' => $marker],
            );
            self::assertNotSame(0, $grepError['code']);
            self::assertStringContainsString('pattern scan failed', $grepError['stderr']);
            self::assertFileExists($marker);

            @unlink($marker);
            $inspectionFailure = $this->runCmd(
                ['bash', $script, $tmp],
                ['PATH' => $this->pathWith($bin), 'FAKE_CONFIG_STATUS' => '3', 'GREP_MARKER' => $marker],
            );
            self::assertNotSame(0, $inspectionFailure['code']);
            self::assertStringContainsString('inspection failed', $inspectionFailure['stderr']);
            self::assertFileDoesNotExist($marker);
        } finally {
            $this->removeDir($tmp);
        }
    }

    public function testD93CanonicalCvhRejectsEveryConsumerVerificationScriptOverride(): void
    {
        $script = $this->root . '/scripts/ci/run-consumer-verification.sh';
        foreach (['noop.php', 'verify.php', 'reproduce-cvh2-window.php', ''] as $override) {
            // proc_open drops empty environment values, so export the
            // set-but-empty override inside a shell for that one case.
            $cmd = $override === ''
                ? ['bash', '-c', 'CONSUMER_VERIFICATION_SCRIPT=; export CONSUMER_VERIFICATION_SCRIPT; exec bash "$1"', '_', $script]
                : ['bash', $script];
            $result = $this->runCmd($cmd, ['CONSUMER_VERIFICATION_SCRIPT' => $override]);
            self::assertNotSame(0, $result['code'], 'Override "' . $override . '" was accepted.');
            self::assertStringContainsString('override is prohibited', $result['stderr']);
            self::assertStringNotContainsString('Consumer Verification Harness clean run', $result['stdout']);
        }
    }

    /**
     * @param array<string, string> $env
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runSingleConsumerVerification(string $work, array $env, string $script = 'verify.php', bool $historical = false): array
    {
        $consumer = $work . '/consumer-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($consumer, 0700, true));
        $env['CONSUMER_VERIFICATION_SCRIPT'] = $script;
        if ($historical) {
            $env['CONSUMER_VERIFICATION_HISTORICAL'] = '1';
        }

        return $this->runCmd(['bash',
            $this->root . '/scripts/ci/run-single-consumer-verification.sh',
            '1',
            $consumer,
            $work . '/fixture',
            $this->root,
        ], $env);
    }

    /**
     * @return array{work: string, fixture: string, bin: string, log: string}
     */
    private function prepareConsumerHarness(string $label): array
    {
        $work = $this->tempDir($label);
        $fixture = $work . '/fixture';
        self::assertTrue(mkdir($fixture, 0700, true));
        self::assertNotFalse(file_put_contents(
            $fixture . '/composer.json.template',
            '{"name":"maatify/consumer-fixture","require":{"maatify/php-rate-limiter":"__PACKAGE_ROOT__"},"require-dev":{}}',
        ));
        self::assertNotFalse(file_put_contents($fixture . '/verify.php', "<?php\ndeclare(strict_types=1);\n"));
        $bin = $work . '/bin';
        self::assertTrue(mkdir($bin, 0700, true));
        $log = $work . '/verify.log';
        $this->writeExecutable($bin . '/composer', <<<'SH'
#!/usr/bin/env bash
set -u
printf 'composer %s\n' "$*" >> "$VERIFY_LOG"
case "${1:-}" in
    --version)
        printf 'Composer version fake\n'
        exit 0
        ;;
    config)
        if [[ "${2:-}" == '--list' ]]; then
            if [[ "${FAKE_CONFIG_LIST_STATUS:-0}" != '0' ]]; then
                printf 'injected config inspection failure\n' >&2
                exit "${FAKE_CONFIG_LIST_STATUS}"
            fi
            if [[ "${FAKE_PLATFORM_OVERRIDE:-0}" == '1' ]]; then
                printf '[platform.php] 8.4.0\n'
            else
                printf '[name] fixture\n'
            fi
            exit 0
        fi
        exit 0
        ;;
    validate|update|dump-autoload|check-platform-reqs|show)
        if [[ "${FAKE_FAIL_STEP:-}" == "$1" ]]; then
            if [[ -n "${FAKE_ONESHOT_DIR:-}" ]]; then
                if mkdir "$FAKE_ONESHOT_DIR" 2>/dev/null; then
                    exit "${FAKE_FAIL_STATUS:-7}"
                fi
            else
                exit "${FAKE_FAIL_STATUS:-7}"
            fi
        fi
        if [[ "$1" == 'update' ]]; then
            : > composer.lock
        fi
        exit 0
        ;;
esac
exit 0
SH);
        $this->writeExecutable($bin . '/php', <<<'SH'
#!/usr/bin/env bash
set -u
printf 'php %s\n' "$*" >> "$VERIFY_LOG"
case "${1:-}" in
    -v)
        printf 'PHP 8.4.0\n'
        exit 0
        ;;
    -r)
        printf '8.4.0\n'
        exit 0
        ;;
esac
if [[ "${FAKE_FAIL_STEP:-}" == 'verify' && "$*" == *'verify.php'* ]]; then
    if [[ -n "${FAKE_ONESHOT_DIR:-}" ]]; then
        if mkdir "$FAKE_ONESHOT_DIR" 2>/dev/null; then
            exit "${FAKE_FAIL_STATUS:-7}"
        fi
    else
        exit "${FAKE_FAIL_STATUS:-7}"
    fi
fi
exit 0
SH);
        $hash = $this->realHashTool();
        $this->writeExecutable($bin . '/' . $hash['tool'], str_replace(
            '__REAL_HASH__',
            $hash['path'],
            <<<'SH'
#!/usr/bin/env bash
set -u
printf 'hash %s\n' "$*" >> "$VERIFY_LOG"
if [[ "${FAKE_FAIL_STEP:-}" == 'hash' && "$*" == *'composer.lock'* ]]; then
    printf 'injected hash failure\n' >&2
    exit "${FAKE_FAIL_STATUS:-9}"
fi
exec "__REAL_HASH__" "$@"
SH,
        ));
        self::assertNotFalse(copy($this->root . '/tests/Support/Redis/fake-docker.sh', $work . '/fake-docker.sh'));
        chmod($work . '/fake-docker.sh', 0755);

        return ['work' => $work, 'fixture' => $fixture, 'bin' => $bin, 'log' => $log];
    }

    /**
     * @param array{work: string, fixture: string, bin: string, log: string} $harness
     * @return array<string, string>
     */
    private function consumerHarnessEnv(array $harness): array
    {
        return [
            'PATH' => $this->pathWith($harness['bin']),
            'VERIFY_LOG' => $harness['log'],
            'REDIS_INTEGRATION_DOCKER_BIN' => $harness['work'] . '/fake-docker.sh',
            'REDIS_FAKE_COMPOSE_UP_STATUS' => '0',
            'REDIS_FAKE_COMPOSE_DOWN_STATUS' => '0',
        ];
    }

    public function testD91SingleConsumerVerificationStopsAtEachMandatoryFailure(): void
    {
        $harness = $this->prepareConsumerHarness('d91-fail-fast');
        try {
            $failures = ['config-list', 'validate', 'update', 'dump-autoload', 'check-platform-reqs', 'show', 'hash', 'verify'];
            $expectedOrder = [
                'composer validate',
                'composer update',
                'composer dump-autoload',
                'composer check-platform-reqs',
                'hash ',
                'composer show',
                'php verify.php',
            ];
            foreach ($failures as $step) {
                @unlink($harness['log']);
                $env = $this->consumerHarnessEnv($harness);
                $env['FAKE_FAIL_STEP'] = $step === 'config-list' ? '' : $step;
                if ($step === 'config-list') {
                    $env['FAKE_CONFIG_LIST_STATUS'] = '3';
                }
                $result = $this->runSingleConsumerVerification($harness['work'], $env);
                self::assertNotSame(0, $result['code'], 'Failure at ' . $step . ' was not propagated.');
                self::assertStringNotContainsString('finished', $result['stdout']);
                $log = (string) file_get_contents($harness['log']);
                $failureIndex = match ($step) {
                    'config-list' => strpos($log, 'composer config --list'),
                    'validate' => strpos($log, 'composer validate'),
                    'update' => strpos($log, 'composer update'),
                    'dump-autoload' => strpos($log, 'composer dump-autoload'),
                    'check-platform-reqs' => strpos($log, 'composer check-platform-reqs'),
                    'show' => strpos($log, 'composer show'),
                    'hash' => strpos($log, 'hash '),
                    'verify' => strpos($log, 'php verify.php'),
                };
                self::assertNotFalse($failureIndex, 'Missing failure marker for ' . $step . ' in: ' . $log);
                foreach ($expectedOrder as $laterStep) {
                    if (strpos($log, $laterStep) !== false && (int) strpos($log, $laterStep) > (int) $failureIndex) {
                        self::fail('Step "' . $laterStep . '" ran after the mandatory failure at ' . $step . '.');
                    }
                }
            }

            @unlink($harness['log']);
            $platformOverride = $this->runSingleConsumerVerification(
                $harness['work'],
                $this->consumerHarnessEnv($harness) + ['FAKE_PLATFORM_OVERRIDE' => '1'],
            );
            self::assertNotSame(0, $platformOverride['code']);
            self::assertStringContainsString('override detected', $platformOverride['stderr']);
            self::assertStringNotContainsString('composer validate', (string) file_get_contents($harness['log']));

            $unsupported = $this->runSingleConsumerVerification(
                $harness['work'],
                $this->consumerHarnessEnv($harness),
                'unsupported.php',
            );
            self::assertNotSame(0, $unsupported['code']);
            self::assertStringContainsString('Unsupported CONSUMER_VERIFICATION_SCRIPT', $unsupported['stderr']);

            $historicalWithoutFlag = $this->runSingleConsumerVerification(
                $harness['work'],
                $this->consumerHarnessEnv($harness),
                'reproduce-cvh2-window.php',
            );
            self::assertNotSame(0, $historicalWithoutFlag['code']);
            self::assertStringContainsString('historical diagnostic', $historicalWithoutFlag['stderr']);

            @unlink($harness['log']);
            $historical = $this->runSingleConsumerVerification(
                $harness['work'],
                $this->consumerHarnessEnv($harness),
                'reproduce-cvh2-window.php',
                true,
            );
            self::assertSame(0, $historical['code'], $historical['stderr']);
            self::assertStringContainsString('NON-QUALIFYING historical diagnostic', $historical['stdout']);
            self::assertStringNotContainsString('clean run', $historical['stdout']);
            self::assertStringContainsString('php reproduce-cvh2-window.php', (string) file_get_contents($harness['log']));
        } finally {
            $this->removeDir($harness['work']);
        }
    }

    /**
     * Builds an isolated copy of the canonical two-run orchestrator. Only its
     * child-runner dependency is replaced with a controlled seam; the real
     * run-consumer-verification.sh logic (two concurrent runs, explicit cleanup
     * status, first-failure authority, final summary) is what executes. The real
     * child runner itself is covered separately by the D91 test below, and the
     * live Redis verification is never invoked by this unit harness.
     *
     * @return array{work: string, package: string, script: string, log: string}
     */
    private function prepareCanonicalHarness(string $label): array
    {
        $work = $this->tempDir($label);
        $package = $work . '/package';
        $ci = $package . '/scripts/ci';
        self::assertTrue(mkdir($ci, 0700, true));
        self::assertTrue(mkdir($package . '/consumer-verification', 0700, true));
        self::assertNotFalse(copy(
            $this->root . '/scripts/ci/run-consumer-verification.sh',
            $ci . '/run-consumer-verification.sh',
        ));
        self::assertNotFalse(file_put_contents($package . '/consumer-verification/composer.json.template', "{}\n"));
        self::assertNotFalse(file_put_contents($package . '/consumer-verification/verify.php', "<?php\n"));

        foreach (['check-consumer-verification-boundary.sh', 'test-consumer-verification-boundary.sh'] as $stub) {
            $this->writeExecutable($ci . '/' . $stub, "#!/usr/bin/env bash\nexit 0\n");
        }

        $log = $work . '/single.log';
        $this->writeExecutable($ci . '/run-single-consumer-verification.sh', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf 'single %s\n' "$*" >> "$CANON_LOG"
if [[ "${FAKE_SINGLE_FAIL_RUN:-}" == "$1" ]]; then
    if [[ -n "${FAKE_SINGLE_ONESHOT:-}" ]] && ! mkdir "$FAKE_SINGLE_ONESHOT" 2>/dev/null; then
        echo "single run $1 pass after one-shot failure"
        exit 0
    fi
    echo "injected single-run failure for run $1" >&2
    exit "${FAKE_SINGLE_STATUS:-7}"
fi
echo "single run $1 pass"
SH);

        return ['work' => $work, 'package' => $package, 'script' => $ci . '/run-consumer-verification.sh', 'log' => $log];
    }

    public function testD93CanonicalTwoRunExecutionAndChildFailureCleanup(): void
    {
        $harness = $this->prepareCanonicalHarness('d93-two-run');
        try {
            $env = ['CANON_LOG' => $harness['log']];
            $success = $this->runCmd(['bash', $harness['script']], $env);
            self::assertSame(0, $success['code'], $success['stderr']);
            self::assertSame(2, substr_count($success['stdout'], 'verification: PASS'));
            self::assertSame(2, substr_count($success['stdout'], 'cleanup: PASS'));
            self::assertStringContainsString('passed twice from clean consumer states', $success['stdout']);
            $successLog = (string) file_get_contents($harness['log']);
            self::assertSame(1, substr_count($successLog, 'single 1 '));
            self::assertSame(1, substr_count($successLog, 'single 2 '));

            @unlink($harness['log']);
            $failure = $this->runCmd(['bash', $harness['script']], $env + [
                'FAKE_SINGLE_FAIL_RUN' => '1',
                'FAKE_SINGLE_ONESHOT' => $harness['work'] . '/one-shot-failure',
                'FAKE_SINGLE_STATUS' => '7',
            ]);
            self::assertNotSame(0, $failure['code']);
            self::assertSame(1, substr_count($failure['stdout'], 'verification: FAIL (status 7)'));
            self::assertSame(1, substr_count($failure['stdout'], 'verification: PASS'));
            self::assertSame(2, substr_count($failure['stdout'], 'cleanup: PASS'));
            self::assertStringContainsString('clean run #1 failed with status 7', $failure['stderr']);
            self::assertStringNotContainsString('passed twice', $failure['stdout']);
            self::assertSame(1, substr_count((string) file_get_contents($harness['log']), 'single 1 '));
            self::assertSame(1, substr_count((string) file_get_contents($harness['log']), 'single 2 '));
        } finally {
            $this->removeDir($harness['work']);
        }
    }

    public function testD97CheckPhpSyntaxCoversValidSyntaxErrorMissingAndStagedDeletion(): void
    {
        $tmp = $this->tempDir('d97');
        $script = $this->root . '/scripts/ci/check-php-syntax.sh';

        try {
            foreach (['valid', 'syntax', 'missing', 'staged'] as $case) {
                $repo = $tmp . '/' . $case;
                self::assertTrue(mkdir($repo, 0700, true));
                $this->runCmd(['git', 'init', '-q'], [], $repo);
                self::assertNotFalse(file_put_contents($repo . '/Valid.php', "<?php\necho 1;\n"));
                $this->runCmd(['git', 'add', 'Valid.php'], [], $repo);

                if ($case === 'valid') {
                    $result = $this->runCmd(['bash', $script], [], $repo);
                    self::assertSame(0, $result['code'], $result['stderr']);
                } elseif ($case === 'syntax') {
                    self::assertNotFalse(file_put_contents($repo . '/Broken.php', "<?php\nif (\n"));
                    $this->runCmd(['git', 'add', 'Broken.php'], [], $repo);
                    $result = $this->runCmd(['bash', $script], [], $repo);
                    self::assertNotSame(0, $result['code']);
                    self::assertMatchesRegularExpression('/syntax error|parse error/i', $result['stdout'] . $result['stderr']);
                } elseif ($case === 'missing') {
                    self::assertNotFalse(file_put_contents($repo . '/Missing.php', "<?php\n"));
                    $this->runCmd(['git', 'add', 'Missing.php'], [], $repo);
                    unlink($repo . '/Missing.php');
                    $result = $this->runCmd(['bash', $script], [], $repo);
                    self::assertNotSame(0, $result['code']);
                    self::assertStringContainsString('missing', $result['stderr']);
                } else {
                    self::assertNotFalse(file_put_contents($repo . '/StagedDeletion.php', "<?php\n"));
                    $this->runCmd(['git', 'add', 'StagedDeletion.php'], [], $repo);
                    $this->runCmd(['git', 'rm', '-q', 'StagedDeletion.php'], [], $repo);
                    $result = $this->runCmd(['bash', $script], [], $repo);
                    self::assertSame(0, $result['code'], $result['stderr']);
                }
            }
        } finally {
            $this->removeDir($tmp);
        }
    }

    /**
     * @return array{work: string, bin: string, log: string, json: string, lock: string}
     */
    private function prepareComposerUpdateHarness(string $label): array
    {
        $work = $this->tempDir($label);
        $original = "{\n    \"name\": \"maatify/fixture\"\n}\n";
        self::assertNotFalse(file_put_contents($work . '/composer.json', $original));
        self::assertNotFalse(file_put_contents($work . '/composer.lock', "fixture-lock\n"));
        $tmp = $work . '/tmp';
        self::assertTrue(mkdir($tmp, 0700, true));
        $bin = $work . '/bin';
        self::assertTrue(mkdir($bin, 0700, true));
        $log = $work . '/composer.log';
        $realCp = trim((string) shell_exec('command -v cp 2>/dev/null'));
        self::assertNotSame('', $realCp);
        $this->writeExecutable($bin . '/cp', str_replace('__REAL_CP__', $realCp, <<<'SH'
#!/usr/bin/env bash
set -u
printf 'cp %s\n' "$*" >> "$COMPOSER_LOG"
if [[ "${FAKE_CP_MODE:-}" == 'fail-backup' && "${1:-}" == 'composer.json' ]]; then
    printf 'injected backup copy failure\n' >&2
    exit 3
fi
if [[ "${FAKE_CP_MODE:-}" == 'fail-restore' && "${1:-}" != 'composer.json' ]]; then
    printf 'injected restore copy failure\n' >&2
    exit 3
fi
if [[ "${FAKE_CP_MODE:-}" == 'corrupt-restore' && "${1:-}" != 'composer.json' ]]; then
    printf 'corrupted-by-stub\n' > "${2:-/dev/null}"
    exit 0
fi
exec "__REAL_CP__" "$@"
SH));
        $this->writeExecutable($bin . '/composer', <<<'SH'
#!/usr/bin/env bash
set -u
printf 'composer %s\n' "$*" >> "$COMPOSER_LOG"
case "${1:-}" in
    --version)
        printf 'Composer version fake\n'
        exit 0
        ;;
    config)
        if [[ "${2:-}" == '--list' ]]; then
            printf '[name] fixture\n'
            exit 0
        fi
        exit 0
        ;;
    update)
        if [[ "${FAKE_UPDATE_MUTATE:-0}" == '1' ]]; then
            printf '\n/* mutated */\n' >> composer.json
        fi
        if [[ "${FAKE_UPDATE_DELETE_BACKUP:-0}" == '1' ]]; then
            rm -f "${TMPDIR:-/tmp}"/maatify-composer-json.* 2>/dev/null || true
        fi
        exit "${FAKE_UPDATE_STATUS:-0}"
        ;;
    dump-autoload|check-platform-reqs)
        exit 0
        ;;
    show)
        printf 'fixture\n'
        exit 0
        ;;
esac
exit 0
SH);
        $this->writeExecutable($bin . '/php', <<<'SH'
#!/usr/bin/env bash
set -u
printf 'php %s\n' "$*" >> "$COMPOSER_LOG"
case "${1:-}" in
    -v)
        printf 'PHP 8.4.0\n'
        ;;
    -r)
        printf '8.4.0\n'
        ;;
esac
exit 0
SH);
        $hash = $this->realHashTool();
        $this->writeExecutable($bin . '/' . $hash['tool'], str_replace(
            '__REAL_HASH__',
            $hash['path'],
            <<<'SH'
#!/usr/bin/env bash
set -u
printf 'hash %s\n' "$*" >> "$COMPOSER_LOG"
if [[ -n "${FAKE_HASH_FAIL_FOR:-}" && "$*" == *"$FAKE_HASH_FAIL_FOR"* ]]; then
    printf 'injected hash failure\n' >&2
    exit 5
fi
if [[ -n "${FAKE_HASH_MALFORMED_FOR:-}" && "$*" == *"$FAKE_HASH_MALFORMED_FOR"* ]]; then
    printf 'not-a-sha256-digest  %s\n' "$*"
    exit 0
fi
exec "__REAL_HASH__" "$@"
SH,
        ));
        $realRm = trim((string) shell_exec('command -v rm 2>/dev/null'));
        self::assertNotSame('', $realRm);
        $this->writeExecutable($bin . '/rm', str_replace('__REAL_RM__', $realRm, <<<'SH'
#!/usr/bin/env bash
set -u
printf 'rm %s\n' "$*" >> "$COMPOSER_LOG"
if [[ -n "${FAKE_RM_BACKUP_STATUS:-}" && "$*" == *'maatify-composer-json.'* ]]; then
    printf 'injected backup rm failure\n' >&2
    exit "${FAKE_RM_BACKUP_STATUS}"
fi
exec "__REAL_RM__" "$@"
SH));

        return ['work' => $work, 'bin' => $bin, 'log' => $log, 'json' => $original, 'lock' => "fixture-lock\n"];
    }

    /**
     * @param array{work: string, bin: string, log: string, json: string, lock: string} $harness
     * @param array<string, string> $env
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runComposerUpdateScript(array $harness, array $env = []): array
    {
        return $this->runCmd(
            ['bash', $this->root . '/scripts/ci/composer-update-actual-platform.sh'],
            $env + [
                'PATH' => $this->pathWith($harness['bin']),
                'COMPOSER_LOG' => $harness['log'],
                'TMPDIR' => $harness['work'] . '/tmp',
            ],
            $harness['work'],
        );
    }

    /**
     * @param array{work: string, bin: string, log: string, json: string, lock: string} $harness
     * @return list<string>
     */
    private function retainedBackups(array $harness): array
    {
        $backups = glob($harness['work'] . '/tmp/maatify-composer-json.*');
        self::assertNotFalse($backups);

        return $backups;
    }

    public function testD98ComposerUpdateActualPlatformPreservesRestorationAndToolFailures(): void
    {
        $harness = $this->prepareComposerUpdateHarness('d98');
        try {
            $positive = $this->runComposerUpdateScript($harness, ['FAKE_UPDATE_MUTATE' => '1']);
            self::assertSame(0, $positive['code'], $positive['stderr']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertSame($harness['lock'], (string) file_get_contents($harness['work'] . '/composer.lock'));
            self::assertMatchesRegularExpression('/composer\.lock sha256: [0-9a-f]{64}/', $positive['stdout']);
            $positiveLog = (string) file_get_contents($harness['log']);
            self::assertStringContainsString('composer dump-autoload --optimize --strict-psr', $positiveLog);
            self::assertStringContainsString('composer check-platform-reqs', $positiveLog);
            self::assertStringContainsString('composer show --no-ansi', $positiveLog);
            self::assertCount(0, $this->retainedBackups($harness));

            @unlink($harness['log']);
            $updateFailure = $this->runComposerUpdateScript($harness, ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_UPDATE_STATUS' => '7']);
            self::assertSame(7, $updateFailure['code']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertCount(0, $this->retainedBackups($harness));

            @unlink($harness['log']);
            $restoreFailurePreservesFirstFailure = $this->runComposerUpdateScript(
                $harness,
                ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_UPDATE_STATUS' => '7', 'FAKE_CP_MODE' => 'fail-restore'],
            );
            self::assertSame(7, $restoreFailurePreservesFirstFailure['code']);
            self::assertStringContainsString('retained', $restoreFailurePreservesFirstFailure['stderr']);
            self::assertNotSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertGreaterThan(0, count($this->retainedBackups($harness)));
            foreach ($this->retainedBackups($harness) as $backup) {
                @unlink($backup);
            }

            @unlink($harness['log']);
            $restoreFailure = $this->runComposerUpdateScript(
                $harness,
                ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_CP_MODE' => 'fail-restore'],
            );
            self::assertSame(1, $restoreFailure['code']);
            self::assertStringContainsString('retained', $restoreFailure['stderr']);
            foreach ($this->retainedBackups($harness) as $backup) {
                @unlink($backup);
            }
            self::assertNotFalse(file_put_contents($harness['work'] . '/composer.json', $harness['json']));

            @unlink($harness['log']);
            $mismatch = $this->runComposerUpdateScript(
                $harness,
                ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_CP_MODE' => 'corrupt-restore'],
            );
            self::assertSame(1, $mismatch['code']);
            self::assertStringContainsString('mismatch', $mismatch['stderr']);
            self::assertSame("corrupted-by-stub\n", (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertGreaterThan(0, count($this->retainedBackups($harness)));
            foreach ($this->retainedBackups($harness) as $backup) {
                @unlink($backup);
            }
            self::assertNotFalse(file_put_contents($harness['work'] . '/composer.json', $harness['json']));

            @unlink($harness['log']);
            $missingBackup = $this->runComposerUpdateScript(
                $harness,
                ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_UPDATE_DELETE_BACKUP' => '1'],
            );
            self::assertSame(1, $missingBackup['code']);
            self::assertStringContainsString('missing', $missingBackup['stderr']);
            self::assertCount(0, $this->retainedBackups($harness));
            self::assertNotFalse(file_put_contents($harness['work'] . '/composer.json', $harness['json']));

            @unlink($harness['log']);
            $backupFailure = $this->runComposerUpdateScript($harness, ['FAKE_CP_MODE' => 'fail-backup']);
            self::assertSame(1, $backupFailure['code']);
            self::assertStringContainsString('Unable to create the composer.json backup', $backupFailure['stderr']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertCount(0, $this->retainedBackups($harness));

            @unlink($harness['log']);
            $lockHashFailure = $this->runComposerUpdateScript($harness, ['FAKE_HASH_FAIL_FOR' => 'composer.lock']);
            self::assertSame(1, $lockHashFailure['code']);
            self::assertStringContainsString("Unable to compute SHA-256 digest for 'composer.lock'", $lockHashFailure['stderr']);
            self::assertStringNotContainsString('composer.lock sha256:', $lockHashFailure['stdout']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertCount(0, $this->retainedBackups($harness));

            @unlink($harness['log']);
            $malformedHash = $this->runComposerUpdateScript($harness, ['FAKE_HASH_MALFORMED_FOR' => 'composer.lock']);
            self::assertSame(1, $malformedHash['code']);
            self::assertStringContainsString('malformed digest', $malformedHash['stderr']);
            self::assertStringNotContainsString('composer.lock sha256:', $malformedHash['stdout']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertCount(0, $this->retainedBackups($harness));

            @unlink($harness['log']);
            $originalHashFailure = $this->runComposerUpdateScript($harness, ['FAKE_HASH_FAIL_FOR' => 'composer.json']);
            self::assertSame(1, $originalHashFailure['code']);
            self::assertStringContainsString("Unable to compute SHA-256 digest for 'composer.json'", $originalHashFailure['stderr']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));

            @unlink($harness['log']);
            $backupRemoveOnSuccess = $this->runComposerUpdateScript(
                $harness,
                ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_UPDATE_STATUS' => '0', 'FAKE_RM_BACKUP_STATUS' => '9'],
            );
            self::assertSame(1, $backupRemoveOnSuccess['code']);
            self::assertStringContainsString('Unable to remove the composer.json backup', $backupRemoveOnSuccess['stderr']);
            self::assertStringContainsString('retained', $backupRemoveOnSuccess['stderr']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertStringNotContainsString('composer show --no-ansi', (string) file_get_contents($harness['log']));
            self::assertCount(1, $this->retainedBackups($harness));
            foreach ($this->retainedBackups($harness) as $backup) {
                @unlink($backup);
            }

            @unlink($harness['log']);
            $backupRemovePreservesFailure = $this->runComposerUpdateScript(
                $harness,
                ['FAKE_UPDATE_MUTATE' => '1', 'FAKE_UPDATE_STATUS' => '7', 'FAKE_RM_BACKUP_STATUS' => '9'],
            );
            self::assertSame(7, $backupRemovePreservesFailure['code']);
            self::assertStringContainsString('Unable to remove the composer.json backup', $backupRemovePreservesFailure['stderr']);
            self::assertStringContainsString('retained', $backupRemovePreservesFailure['stderr']);
            self::assertSame($harness['json'], (string) file_get_contents($harness['work'] . '/composer.json'));
            self::assertCount(1, $this->retainedBackups($harness));
            foreach ($this->retainedBackups($harness) as $backup) {
                @unlink($backup);
            }
        } finally {
            $this->removeDir($harness['work']);
        }
    }

    public function testD103RunPhpunitWithRedisForwardsCanonicalSelectionAndFailures(): void
    {
        $tmp = $this->tempDir('d103');
        $log = $tmp . '/phpunit.log';
        $script = $this->root . '/scripts/ci/run-phpunit-with-redis.sh';
        $runner = $tmp . '/vendor/bin/phpunit';
        self::assertNotFalse(copy($this->root . '/tests/Support/Redis/fake-docker.sh', $tmp . '/fake-docker.sh'));
        chmod($tmp . '/fake-docker.sh', 0755);
        $this->writeExecutable($runner, <<<'SH'
#!/usr/bin/env bash
set -u
printf 'ARGC=%d' "$#" >> "$PHPUNIT_LOG"
for arg in "$@"; do
    printf '\t%s' "$arg" >> "$PHPUNIT_LOG"
done
printf '\nHOST=%s PORT=%s\n' "${REDIS_INTEGRATION_HOST:-}" "${REDIS_INTEGRATION_PORT:-}" >> "$PHPUNIT_LOG"
exit "${FAKE_PHPUNIT_STATUS:-0}"
SH);
        $baseEnv = [
            'REDIS_INTEGRATION_DOCKER_BIN' => $tmp . '/fake-docker.sh',
            'PHPUNIT_LOG' => $log,
        ];

        try {
            $selections = [
                [],
                ['--testsuite', 'Unit'],
                ['--exclude-group', 'archive'],
                ['--testsuite', 'Integration'],
                ['--group', 'archive', '--fail-on-empty-test-suite'],
            ];
            foreach ($selections as $selection) {
                @unlink($log);
                $result = $this->runCmd(array_merge(['bash', $script], $selection), $baseEnv, $tmp);
                self::assertSame(0, $result['code'], $result['stderr']);
                $logged = (string) file_get_contents($log);
                $lines = explode("\n", trim($logged));
                $expectedArgLine = 'ARGC=' . count($selection) . ($selection === [] ? '' : "\t" . implode("\t", $selection));
                self::assertCount(2, $lines);
                self::assertSame($expectedArgLine, $lines[0]);
                self::assertSame('HOST=127.0.0.1 PORT=6379', $lines[1]);
            }

            @unlink($log);
            $runnerFailure = $this->runCmd(
                ['bash', $script, '--testsuite', 'Unit'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '7'],
                $tmp,
            );
            self::assertSame(7, $runnerFailure['code']);
            self::assertStringContainsString("ARGC=2\t--testsuite\tUnit", (string) file_get_contents($log));

            @unlink($log);
            $teardownFailure = $this->runCmd(
                ['bash', $script, '--testsuite', 'Unit'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '0', 'REDIS_FAKE_COMPOSE_DOWN_STATUS' => '9'],
                $tmp,
            );
            self::assertSame(9, $teardownFailure['code']);
            self::assertStringContainsString("ARGC=2\t--testsuite\tUnit", (string) file_get_contents($log));

            @unlink($log);
            $preserveFailure = $this->runCmd(
                ['bash', $script, '--testsuite', 'Unit'],
                $baseEnv + ['FAKE_PHPUNIT_STATUS' => '7', 'REDIS_FAKE_COMPOSE_DOWN_STATUS' => '9'],
                $tmp,
            );
            self::assertSame(7, $preserveFailure['code']);

            @unlink($log);
            unlink($runner);
            $missingRunner = $this->runCmd(
                ['bash', $script, '--testsuite', 'Unit'],
                $baseEnv,
                $tmp,
            );
            self::assertContains($missingRunner['code'], [1, 127]);
            self::assertStringContainsString('vendor/bin/phpunit', $missingRunner['stderr']);
            self::assertFileDoesNotExist($log);

            foreach (['0', ''] as $override) {
                @unlink($log);
                // proc_open drops empty environment values, so export the
                // set-but-empty override inside a shell for that one case.
                $overrideCmd = $override === ''
                    ? ['bash', '-c', 'REDIS_INTEGRATION_TEST_STATUS=; export REDIS_INTEGRATION_TEST_STATUS; exec bash "$1" --testsuite Unit', '_', $script]
                    : ['bash', $script, '--testsuite', 'Unit'];
                $overrideResult = $this->runCmd(
                    $overrideCmd,
                    $baseEnv + ['REDIS_INTEGRATION_TEST_STATUS' => $override],
                    $tmp,
                );
                self::assertNotSame(0, $overrideResult['code']);
                self::assertStringContainsString('override is prohibited', $overrideResult['stderr']);
                self::assertFileDoesNotExist($log);
            }
        } finally {
            $this->removeDir($tmp);
        }
    }
}
