<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Repository\Redis\RedisCommandExecutorInterface;
use Maatify\RateLimiter\Service\LocalFallbackLimiter;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Redis\OverlayWire;
use Maatify\RateLimiter\Tests\Support\Redis\PhpRedisScriptExecutor;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #261 (DEC-037, DEC-015, DEC-018): the request save of the official Redis store under a Redis ACL that does not give the application
 * account everything the request path needs. STUDY ONLY: it characterises what the shipped code does, through the public
 * `transactRequest()` and `RateLimiterBuilder`/`limit()`, with a restricted account per case, a success-control account configured with the
 * commands the request path uses, an independent `MONITOR` connection and the keyspace read from outside Lua. It changes no behaviour.
 *
 * Every case has its own temporary ACL account (removed afterwards); the data is synthetic. With the environment variable
 * `ACL_261_EVIDENCE` set to a file path each case appends one JSON line of what it observed; the assertions below are the observed
 * contract, and the issue's inferred-from-source expectations that the observation refuted are recorded in the study's README.
 * F11–15 add permanent actual-plan ACL regressions; F16 checks native returned-field refusal before mutation on both
 * client shapes, including complete-delta caught refusals under DEC-051. These current contracts do not rewrite the study.
 */
#[Group('redis-acl-request-save-261')]
#[Group('php32')]
final class RequestSaveAclRedisTest extends TestCase
{
    private const PASSWORD = 'synthetic-study-password';

    private const SCOPE = 'maatify:rate-limiter:v1:*';

    private const NAMESPACE = 'acl-261';

    private const CONTROL_KEY = 'maatify:rate-limiter:v1:control-261';

    /** Every command the request path sends to Redis (see the study's inventory): the commands of the overlay's live reads and of the commit. */
    private const REQUEST_COMMANDS = ['eval', 'time', 'exists', 'type', 'pexpiretime', 'get', 'hgetall', 'smembers', 'zrange', 'del', 'set', 'hset', 'sadd', 'zadd', 'pexpireat'];

    private const WRITES = ['DEL', 'SET', 'HSET', 'SADD', 'ZADD', 'PEXPIREAT', 'HDEL', 'ZREM', 'SREM', 'PERSIST', 'EXPIRE', 'PEXPIRE'];

    private RespRedisCommandExecutor $admin;

    private string $host;

    private int $port;

    /** @var list<string> */
    private array $users = [];

    /** @var list<resource> */
    private array $processes = [];

    /** @var resource|null */
    private $monitor;

    private int $marker = 0;

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }
        if (! extension_loaded('redis')) {
            self::fail('ext-redis is required for the #261 study (the native Host shape).');
        }
        $this->host = $host;
        $this->port = (int) $port;
        $this->admin = new RespRedisCommandExecutor($host, (int) $port, RespRedisCommandExecutor::MODE_EVAL);
        $this->admin->execute(['FLUSHDB']);
        $this->admin->execute(['ACL', 'LOG', 'RESET']);
        $info = self::text($this->admin->execute(['INFO', 'server']));
        self::assertMatchesRegularExpression('/redis_version:7\./', $info, 'The study needs Redis 7 (ACL in scripts, redis.acl_check_cmd).');
        $socket = stream_socket_client("tcp://{$host}:{$port}", $errorCode, $errorMessage, 5);
        self::assertIsResource($socket);
        stream_set_timeout($socket, 5);
        fwrite($socket, "MONITOR\r\n");
        self::assertSame("+OK\r\n", fgets($socket));
        $this->monitor = $socket;
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        if (isset($this->admin)) {
            foreach ($this->users as $user) {
                $this->admin->execute(['ACL', 'DELUSER', $user]);
            }
            $this->admin->execute(['FLUSHDB']);
        }
        if (is_resource($this->monitor)) {
            fclose($this->monitor);
        }
    }

    // ------------------------------------------------------------------ accounts and Host shapes

    /** @param list<string> $denied commands the account lacks
     * @param list<string> $keys the key rules */
    private function createUser(string $user, array $denied = [], array $keys = ['~' . self::SCOPE]): void
    {
        $rules = array_map(static fn(string $command): string => '+' . $command, array_values(array_diff(self::REQUEST_COMMANDS, $denied)));
        $this->admin->execute(['ACL', 'SETUSER', $user, 'reset', 'on', '>' . self::PASSWORD, ...$keys, ...$rules]);
        $this->users[] = $user;
    }

    /** The Host executor of a shape, authenticated as $user. `phpredis` is ext-redis `rawCommand()`, `resp` is the suite's own RESP client. */
    private function host(string $shape, string $user, ?int $port = null): RedisCommandExecutorInterface
    {
        // A proxy port means the reply-dropping proxy of this process, which listens on the loopback.
        $host = $port === null ? $this->host : '127.0.0.1';
        $port ??= $this->port;
        if ($shape === 'resp') {
            $executor = new RespRedisCommandExecutor($host, $port, RespRedisCommandExecutor::MODE_EVAL);
            self::assertSame('OK', $executor->execute(['AUTH', $user, self::PASSWORD]));

            return $executor;
        }
        $redis = new \Redis();
        self::assertTrue($redis->connect($host, $port, 5.0));
        self::assertTrue($redis->auth([$user, self::PASSWORD]));
        $inner = new PhpRedisScriptExecutor($redis, false);

        // The Host's duty (DEC-015/DEC-018): only a failure with positive evidence of a lost connection is a BackendFailureException. ext-redis
        // keeps its connection flag (`isConnected()`) true after a server error reply and after a protocol error, and clears it when the connection is
        // lost ('Connection lost', 'went away'); the flag, not the message text, is the evidence. A server reply (known code or not, coded or not) and
        // an exception without that evidence propagate unchanged: they are not reclassified here.
        return new class ($inner, $redis) implements RedisCommandExecutorInterface {
            public function __construct(private readonly PhpRedisScriptExecutor $inner, private readonly \Redis $redis) {}

            public function execute(array $command): mixed
            {
                try {
                    return $this->inner->execute($command);
                } catch (\RedisException $exception) {
                    if (! $this->redis->isConnected()) {
                        throw new BackendFailureException('Redis transport failure: ' . $exception->getMessage());
                    }

                    throw $exception;
                }
            }
        };
    }

    // ------------------------------------------------------------------ observation from outside the store

    /** @return array<string, array{type: string, dump: string, expires: string}> every key of the database */
    private function keyspace(): array
    {
        $state = [];
        $cursor = '0';
        do {
            $reply = $this->admin->execute(['SCAN', $cursor, 'COUNT', 1000]);
            self::assertIsArray($reply);
            $cursor = self::text($reply[0]);
            foreach ((array) $reply[1] as $name) {
                $key = self::text($name);
                $dump = $this->admin->execute(['DUMP', $key]);
                $state[$key] = [
                    'type' => self::text($this->admin->execute(['TYPE', $key])),
                    'dump' => is_string($dump) ? bin2hex($dump) : '',
                    'expires' => self::text($this->admin->execute(['PEXPIRETIME', $key])),
                ];
            }
        } while ($cursor !== '0');
        ksort($state);

        return $state;
    }

    /** The local fallback limiter's counters (static state of the process), read directly: the direct metric of a fallback charge. */
    private static function fallbackSnapshot(): string
    {
        $counters = new \ReflectionProperty(LocalFallbackLimiter::class, 'counters');
        $tracked = new \ReflectionProperty(LocalFallbackLimiter::class, 'trackedSubjects');

        return json_encode([$counters->getValue(), $tracked->getValue()], JSON_THROW_ON_ERROR);
    }

    /** One pipe of a `proc_open()` call; `$pipes` is typed differently by different PHPStan versions, so it is read through `mixed`. */
    private static function pipeOf(mixed $pipes, int $index): mixed
    {
        return is_array($pipes) ? ($pipes[$index] ?? null) : null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function family(string $key): string
    {
        if ($key === self::CONTROL_KEY) {
            return 'control';
        }

        return preg_match('/^maatify:rate-limiter:(?:v1|e1):[0-9a-f]{64}:([a-z-]+):/', $key, $match) === 1 ? $match[1] : 'other';
    }

    /**
     * @param array<string, array{type: string, dump: string, expires: string}> $before
     * @param array<string, array{type: string, dump: string, expires: string}> $after
     * @return array<string, string> family:keyIndex => what changed
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $b = $before[$key] ?? null;
            $a = $after[$key] ?? null;
            $what = match (true) {
                $b === null => 'created',
                $a === null => 'DELETED',
                $a['dump'] !== $b['dump'] && $a['expires'] !== $b['expires'] => 'content+expiry',
                $a['dump'] !== $b['dump'] => 'content',
                $a['expires'] !== $b['expires'] => 'expiry',
                default => null,
            };
            if ($what !== null && $a !== null && $a['expires'] === '-1' && ($b === null || $b['expires'] !== '-1')) {
                $what .= ' (WITHOUT EXPIRY)';
            }
            if ($what !== null) {
                $changes[$this->family($key) . ' ' . substr(sha1($key), 0, 6)] = $what;
            }
        }
        ksort($changes);

        return $changes;
    }

    /** The address of the account's connection, from CLIENT LIST (the account name is unique to this role). */
    private function addressOf(string $user): ?string
    {
        foreach (explode("\n", self::text($this->admin->execute(['CLIENT', 'LIST']))) as $line) {
            if (preg_match('/ addr=(\S+) .* user=' . preg_quote($user, '/') . ' /', $line . ' ', $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    private function markMonitor(): void
    {
        $label = 'monitor-marker-' . ++$this->marker;
        $this->admin->execute(['ECHO', $label]);
        $this->drainMonitor($label);
    }

    /** @return list<string> every MONITOR line up to the one that carries $label */
    private function drainMonitor(string $label): array
    {
        $lines = [];
        $socket = $this->monitor;
        self::assertIsResource($socket);
        while (($line = fgets($socket)) !== false) {
            if (str_contains($line, $label)) {
                return $lines;
            }
            $lines[] = rtrim($line);
        }
        self::fail('The MONITOR connection did not deliver its marker.');
    }

    /**
     * @param list<string> $lines
     * @return array{evals: int, luaCommands: array<string, int>, luaWrites: list<string>}
     */
    private function monitorSummary(array $lines, ?string $address): array
    {
        $evals = 0;
        $lua = [];
        $writes = [];
        foreach ($lines as $line) {
            if (preg_match('/^\+?\d+\.\d+ \[\d+ ([^\]]+)\] "([^"]+)"(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $command = strtoupper($match[2]);
            if ($match[1] === 'lua') {
                $lua[$command] = ($lua[$command] ?? 0) + 1;
                if (in_array($command, self::WRITES, true)) {
                    preg_match('/"([^"]*)"/', $match[3], $key);
                    $writes[] = $command . ' ' . $this->family($key[1] ?? '');
                }
            } elseif ($command === 'EVAL' && $match[1] === $address) {
                $evals++;
            }
        }
        ksort($lua);

        return ['evals' => $evals, 'luaCommands' => $lua, 'luaWrites' => $writes];
    }

    /** @return list<array<string, string>> ACL LOG entries of one account, oldest first */
    private function aclLog(string $user): array
    {
        $entries = [];
        foreach ((array) $this->admin->execute(['ACL', 'LOG', 100]) as $entry) {
            $map = [];
            $flat = (array) $entry;
            for ($i = 0; $i + 1 < count($flat); $i += 2) {
                $map[self::text($flat[$i])] = is_array($flat[$i + 1]) ? '[...]' : self::text($flat[$i + 1]);
            }
            if (($map['username'] ?? '') === $user) {
                $entries[] = ['reason' => $map['reason'] ?? '', 'context' => $map['context'] ?? '', 'object' => substr($map['object'] ?? '', 0, 24), 'count' => $map['count'] ?? ''];
            }
        }

        return array_reverse($entries);
    }

    // ------------------------------------------------------------------ the request under study

    /** @return array{score: string, block: string, budget: string, distinct: string, watch: string, bounded: string, cycle: string, 'cycle-previous': string} the synthetic request's logical keys */
    private function names(): array
    {
        return ['score' => 'score-a', 'block' => 'block-a', 'budget' => 'budget-a', 'distinct' => 'distinct-a', 'watch' => 'watch-a', 'bounded' => 'bounded-a', 'cycle' => 'cycle-a', 'cycle-previous' => 'cycle-b'];
    }

    /**
     * The synthetic request: five store operations over the five families the request path saves (string score, block hash, budget
     * hash, distinct set and its metadata hash, watch counter and its metadata hash). Used for seeding (directly) and as the evaluation.
     *
     * @param (callable(int): void)|null $afterStep called after each completed step with its number
     * @return list<mixed>
     */
    private function operations(RedisFullCapabilityStore $store, int $now, ?callable $afterStep = null, int $cycleOffset = 0): array
    {
        $names = $this->names();
        $results = [];
        $steps = [
            fn(): mixed => $store->incrementAt($names['score'], 600, 1, $now),
            static function () use ($store, $names, $now): mixed {
                $store->blockAt($names['block'], 1, 300, $now);

                return null;
            },
            fn(): mixed => $store->incrementBudgetAt($names['budget'], 3600, 1, $now)->count,
            fn(): mixed => $store->addDistinctAt($names['distinct'], 'item-' . random_int(1, PHP_INT_MAX), 600, $now),
            fn(): mixed => $store->incrementWatchFlagAt($names['watch'], 600, $now),
            fn(): mixed => $store->addDistinctBoundedAt($names['bounded'], 'item-' . random_int(1, PHP_INT_MAX), 600, 100, $now)->count,
            fn(): mixed => $store->blockWithCycleTracking($names['cycle'], $names['cycle-previous'], 2, 300, $now + $cycleOffset, 3600, 3, 600, 86400)->cycleCount,
        ];
        foreach ($steps as $index => $step) {
            $results[] = $step();
            if ($afterStep !== null) {
                $afterStep($index + 1);
            }
        }

        return $results;
    }

    /**
     * One case. Returns what it observed.
     *
     * @param array{shape: string, seed?: bool, denied?: list<string>, keys?: list<string>, hook?: string, proxy?: bool, engine?: bool, plan?: string} $case
     * @return array{case: string, shape: string, sentCommit: bool, evaluations: int, stepsReached: int, wire: list<string>, monitor: array{evals: int, luaCommands: array<string, int>, luaWrites: list<string>}, monitorLines: int, monitorSample: list<string>, address: string|null, aclLog: list<array<string, string>>, result: string, thrown: string|null, signals: list<string>, changed: array<string, string>, types: array<string, string>, controlUnchanged: bool, writerSnapshotEqualsFinal: bool|null, fallbackCharged: bool, keysBefore: int, keysAfter: int, redis: string}
     */
    private function observe(string $name, array $case): array
    {
        $this->admin->execute(['FLUSHDB']);
        $this->admin->execute(['ACL', 'LOG', 'RESET']);
        // The seeding account runs the store's direct (non-overlay) scripts, which use more commands than the request path does.
        $this->admin->execute(['ACL', 'SETUSER', 'seed-261', 'reset', 'on', '>' . self::PASSWORD, '~*', '+@all']);
        $this->users[] = 'seed-261';
        $subject = 'subject-261';
        $this->createUser($subject, $case['denied'] ?? [], $case['keys'] ?? ['~' . self::SCOPE]);

        // Seed: the same five operations, directly, by an account that has everything; and a control key outside the request's state.
        $now = time();
        $seedStore = new RedisFullCapabilityStore($this->host('resp', 'seed-261'), self::NAMESPACE);
        if (($case['seed'] ?? true) === true) {
            $this->operations($seedStore, $now);
        }
        if (($case['plan'] ?? '') === 'past-expiry') {
            // The key the request will leave expired, present beforehand so that its removal is visible from outside Lua.
            $seedStore->setAt('past-a', 1, 600, $now);
        }
        $this->admin->execute(['SET', self::CONTROL_KEY, 'control-value', 'PX', 3_600_000]);

        $proxyPort = null;
        if (($case['proxy'] ?? false) === true) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, __DIR__ . '/../../Support/Redis/reply-dropping-proxy.php', $this->host, (string) $this->port, 'drop-commit'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $this->processes[] = $process;
            $output = self::pipeOf($pipes, 1);
            self::assertIsResource($output);
            stream_set_timeout($output, 5);
            $proxyPort = (int) fgets($output);
            self::assertGreaterThan(0, $proxyPort);
        }
        $inner = $this->host($case['shape'], $subject, $proxyPort);
        $address = $this->addressOf($subject);

        $log = new class ($inner) implements RedisCommandExecutorInterface {
            /** @var list<array{string, string}> */
            public array $entries = [];

            /** @var array<string, \Closure> a one-shot action before the first command of a kind (`verify`, `commit`) */
            public array $before = [];

            public function __construct(private readonly RedisCommandExecutorInterface $inner) {}

            public function execute(array $command): mixed
            {
                $kind = self::kind($command);
                if (isset($this->before[$kind])) {
                    $action = $this->before[$kind];
                    unset($this->before[$kind]);
                    $action();
                }
                try {
                    $reply = $this->inner->execute($command);
                    $this->entries[] = [$kind, $kind === 'commit' ? 'ok:' . json_encode($reply) : 'ok'];

                    return $reply;
                } catch (\Throwable $exception) {
                    $count = is_int($command[2] ?? null) ? $command[2] : 0;
                    $declared = array_map(static fn(mixed $key): string => (string) $key, array_slice($command, 3, $count));
                    $this->entries[] = [$kind, $exception::class . ': ' . substr(str_replace("\n", ' ', $exception->getMessage()), 0, 150) . ($kind === 'eval' || $kind === 'step' || $kind === 'commit' ? ' [keys: ' . implode(', ', array_map(static fn(string $key): string => preg_replace('/[0-9a-f]{64}/', '#', $key) ?? $key, $declared)) . ']' : '')];

                    throw $exception;
                }
            }

            /** @param non-empty-list<int|string|float> $command */
            private static function kind(array $command): string
            {
                if ($command[0] !== 'EVAL') {
                    return strtolower((string) $command[0]);
                }
                if (OverlayWire::isCommit($command)) {
                    return 'commit';
                }
                $text = is_string($command[1] ?? null) ? $command[1] : '';

                return str_contains($text, 'request commit') ? 'verify' : (str_contains($text, '__ov_result') ? 'step' : 'eval');
            }
        };

        $executor = $log;
        if (($case['hook'] ?? '') === 'outage') {
            // The positive control of the fallback metric: a real backend outage (every request script fails with the Host's BackendFailureException).
            $working = $executor;
            $executor = new class ($working) implements RedisCommandExecutorInterface {
                public function __construct(private readonly RedisCommandExecutorInterface $inner) {}

                public function execute(array $command): mixed
                {
                    if (OverlayWire::isScript($command, '__ov_result')) {
                        throw new BackendFailureException('Test outage.');
                    }

                    return $this->inner->execute($command);
                }
            };
        }
        $store = new RedisFullCapabilityStore($executor, self::NAMESPACE);

        $hook = $case['hook'] ?? '';
        $writerSnapshot = null;
        $names = $this->names();
        $scoreKey = $this->keyOf('score', $names['score']);
        if ($hook === 'revoke-del') {
            $log->before['commit'] = fn() => $this->admin->execute(['ACL', 'SETUSER', $subject, '-del']);
        } elseif ($hook === 'conflict-before-commit') {
            // A competing writer changes the expiry of a key the request read, just before its FIRST save, and the keyspace right after the writer is
            // kept: whatever the two attempts do afterwards must leave exactly that keyspace.
            $log->before['commit'] = function () use ($scoreKey, &$writerSnapshot): void {
                $this->admin->execute(['PEXPIRE', $scoreKey, 777_000]);
                $writerSnapshot = $this->keyspace();
            };
        } elseif ($hook === 'revoke-hset') {
            $log->before['commit'] = fn() => $this->admin->execute(['ACL', 'SETUSER', $subject, '-hset']);
        } elseif ($hook === 'revoke-hgetall-before-commit') {
            $log->before['commit'] = fn() => $this->admin->execute(['ACL', 'SETUSER', $subject, '-hgetall']);
        } elseif ($hook === 'revoke-hgetall-before-verify') {
            $log->before['verify'] = fn() => $this->admin->execute(['ACL', 'SETUSER', $subject, '-hgetall']);
        } elseif ($hook === 'kill') {
            $log->before['commit'] = fn() => $this->admin->execute(['CLIENT', 'KILL', 'USER', $subject]);
        }

        $before = $this->keyspace();
        $this->markMonitor();
        // The suite's RESP client emits an E_NOTICE for a write on a socket the server closed: expected in the cases that close it.
        $transport = in_array($hook, ['kill'], true) || ($case['proxy'] ?? false) === true;
        if ($transport) {
            set_error_handler(static fn(int $number, string $message): bool => $number === E_NOTICE && str_contains($message, 'Broken pipe'));
        }
        $fallbackBefore = self::fallbackSnapshot();
        $evaluations = 0;
        $stepsReached = 0;
        $outcome = null;
        $thrown = null;
        /** @var \ArrayObject<int, string> $signals */
        $signals = new \ArrayObject();
        $engine = $case['engine'] ?? false;
        try {
            if ($engine === true) {
                $emitter = new class ($signals) implements FailureSignalEmitterInterface {
                    /** @param \ArrayObject<int, string> $signals */
                    public function __construct(private readonly \ArrayObject $signals) {}

                    public function emit(FailureSignalDTO $signal): void
                    {
                        $this->signals->append($signal->type);
                    }
                };
                // One request, or four in a row for the outage control (three failures open the circuit, the fourth is answered by the local fallback).
                for ($round = 0; $round < (($case['hook'] ?? '') === 'outage' ? 4 : 1); $round++) {
                    $limiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('test_secret', 'test_fp', 'prod'), $store, $emitter)
                        ->withClock(new FixedClock('@' . (1_000_000 + $round)))->build();
                    $result = $limiter->limit(new RateLimitContextDTO(ip: '10.61.0.' . ($round + 1), ua: 'acl-261', accountId: 'acl-261-account-' . $round), RateLimitCommand::checkOnly('login_protection'));
                    $outcome = $result->decision . '/' . $result->failureMode;
                }
            } else {
                $outcome = $store->transactRequest(function () use ($store, $now, &$evaluations, &$stepsReached, $hook, $scoreKey, $case): array {
                    $evaluations++;
                    $plan = $case['plan'] ?? '';
                    if ($plan === 'no-expiry') {
                        // A plan whose only entry is a string written without an expiry (a circuit-breaker state): no PEXPIREAT in the commit.
                        $store->save('policy-261', new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, []));
                        $stepsReached = 1;

                        return [];
                    }
                    if ($plan === 'past-expiry') {
                        // A key whose one-second lifetime has run out by the time the request is saved: the commit deletes it (no PEXPIREAT).
                        $store->setAt('past-a', 9, 1, $now);
                        usleep(1_300_000);
                        $stepsReached = 1;

                        return [];
                    }
                    if ($plan === 'batches') {
                        // One set of 401 members: the save writes it in three SADD batches (200, 200, 1).
                        for ($member = 0; $member < 401; $member++) {
                            $store->addDistinctAt('batch-a', 'member-' . $member, 600, $now);
                        }
                        $stepsReached = 401;

                        return [];
                    }
                    if ($plan === 'read-only') {
                        // A request that changes nothing: it sends no commit at all.
                        $store->get('score-a');
                        $stepsReached = 1;

                        return [];
                    }

                    return $this->operations($store, $now, function (int $step) use (&$stepsReached, $hook, $evaluations, $scoreKey): void {
                        $stepsReached = max($stepsReached, $step);
                        if ($hook === 'conflict' && $evaluations === 1 && $step === 1) {
                            // A concurrent writer: the expiry of a key this request has read moves (a conflict, not an ACL matter).
                            $this->admin->execute(['PEXPIRE', $scoreKey, 777_000]);
                        }
                    }, 400);
                });
            }
        } catch (\Throwable $exception) {
            $thrown = $exception;
        }
        if ($transport) {
            restore_error_handler();
        }
        $this->admin->execute(['ECHO', 'monitor-marker-end']);
        $window = $this->drainMonitor('monitor-marker-end');
        $after = $this->keyspace();
        $summary = $this->monitorSummary($window, $address);

        $record = [
            'case' => $name,
            'shape' => $case['shape'],
            'sentCommit' => in_array('commit', array_column($log->entries, 0), true),
            'evaluations' => $evaluations,
            'stepsReached' => $stepsReached,
            'wire' => array_map(static fn(array $entry): string => $entry[0] . ' -> ' . $entry[1], $log->entries),
            'monitor' => $summary,
            'monitorLines' => count($window),
            'monitorSample' => array_map(static fn(string $line): string => substr($line, 0, 100), array_slice($window, 0, 6)),
            'address' => $address,
            'aclLog' => $this->aclLog($subject),
            'result' => $thrown === null ? 'returned ' . json_encode($outcome) : 'thrown ' . $thrown::class . ': ' . substr(str_replace("\n", ' ', $thrown->getMessage()), 0, 170),
            'thrown' => $thrown === null ? null : $thrown::class,
            'signals' => array_values($signals->getArrayCopy()),
            'changed' => $this->diff($before, $after),
            'fallbackCharged' => self::fallbackSnapshot() !== $fallbackBefore,
            'writerSnapshotEqualsFinal' => $writerSnapshot === null ? null : $writerSnapshot === $after,
            'controlUnchanged' => ($before[self::CONTROL_KEY] ?? null) === ($after[self::CONTROL_KEY] ?? null),
            'types' => array_map(static fn(array $entry): string => $entry['type'], $this->typesByFamily($before)),
            'keysBefore' => count($before),
            'keysAfter' => count($after),
            'redis' => $this->redisVersion(),
        ];
        $path = getenv('ACL_261_EVIDENCE');
        if (is_string($path) && $path !== '') {
            // The evidence file is written only if it is not a symbolic link (the runner refuses links; this is the test's own guard).
            self::assertFalse(is_link($path), 'ACL_261_EVIDENCE must not be a symbolic link.');
            file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        }

        return $record;
    }

    /**
     * @param array<string, array{type: string, dump: string, expires: string}> $state
     * @return array<string, array{type: string, dump: string, expires: string}>
     */
    private function typesByFamily(array $state): array
    {
        $byFamily = [];
        foreach ($state as $key => $entry) {
            $byFamily[$this->family($key)] = $entry;
        }

        return $byFamily;
    }

    private function redisVersion(): string
    {
        preg_match('/redis_version:(\S+)/', self::text($this->admin->execute(['INFO', 'server'])), $match);

        return $match[1] ?? '';
    }

    private function keyOf(string $family, string $logical): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':' . $family . ':' . hash('sha256', $logical);
    }

    // ------------------------------------------------------------------ cases

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function cases(): array
    {
        $cases = [];
        foreach (['resp', 'phpredis'] as $shape) {
            $cases["$shape control"] = ['control', ['shape' => $shape]];
            foreach (self::REQUEST_COMMANDS as $command) {
                $cases["$shape deny -$command"] = ["deny -$command", ['shape' => $shape, 'denied' => [$command]]];
            }
            $cases["$shape keys narrow (score family only)"] = ['keys narrow', ['shape' => $shape, 'keys' => ['~maatify:rate-limiter:v1:*:score:*']]];
            $cases["$shape keys read-only"] = ['keys read-only', ['shape' => $shape, 'keys' => ['%R~' . self::SCOPE]]];
            $cases["$shape keys write-only"] = ['keys write-only', ['shape' => $shape, 'keys' => ['%W~' . self::SCOPE]]];
            $cases["$shape conflict"] = ['conflict', ['shape' => $shape, 'hook' => 'conflict']];
            $cases["$shape conflict + deny -smembers"] = ['conflict + deny -smembers', ['shape' => $shape, 'hook' => 'conflict', 'denied' => ['smembers']]];
            $cases["$shape fresh keyspace + deny every read of a key"] = ['fresh keyspace + deny reads', ['shape' => $shape, 'seed' => false, 'denied' => ['type', 'pexpiretime', 'get', 'hgetall', 'smembers', 'zrange']]];
            $cases["$shape revoke -hgetall before the verify that follows a step error"] = ['revoke -hgetall before verify', ['shape' => $shape, 'denied' => ['get'], 'hook' => 'revoke-hgetall-before-verify']];
            $cases["$shape revoke -hgetall before the commit comparison"] = ['revoke -hgetall before commit', ['shape' => $shape, 'hook' => 'revoke-hgetall-before-commit']];
            $cases["$shape plan past expiry (control)"] = ['plan past expiry', ['shape' => $shape, 'seed' => false, 'plan' => 'past-expiry']];
            $cases["$shape plan past expiry + deny -pexpireat"] = ['plan past expiry + deny -pexpireat', ['shape' => $shape, 'seed' => false, 'plan' => 'past-expiry', 'denied' => ['pexpireat']]];
            $cases["$shape plan past expiry + deny -del"] = ['plan past expiry + deny -del', ['shape' => $shape, 'seed' => false, 'plan' => 'past-expiry', 'denied' => ['del']]];
            $cases["$shape plan batches (control)"] = ['plan batches', ['shape' => $shape, 'seed' => false, 'plan' => 'batches']];
            $cases["$shape plan batches + deny -sadd"] = ['plan batches + deny -sadd', ['shape' => $shape, 'seed' => false, 'plan' => 'batches', 'denied' => ['sadd']]];
            $cases["$shape plan read-only + deny every write"] = ['plan read-only + deny writes', ['shape' => $shape, 'plan' => 'read-only', 'denied' => ['del', 'set', 'hset', 'sadd', 'zadd', 'pexpireat']]];
            $cases["$shape conflict at the first save, then deny -hset"] = ['conflict then deny -hset', ['shape' => $shape, 'hook' => 'conflict-before-commit', 'denied' => ['hset']]];
            $cases["$shape revoke -hset before the commit"] = ['revoke -hset before commit', ['shape' => $shape, 'hook' => 'revoke-hset']];
            $cases["$shape plan without expiry (control)"] = ['plan without expiry', ['shape' => $shape, 'seed' => false, 'plan' => 'no-expiry']];
            $cases["$shape plan without expiry + deny -pexpireat"] = ['plan without expiry + deny -pexpireat', ['shape' => $shape, 'seed' => false, 'plan' => 'no-expiry', 'denied' => ['pexpireat']]];
            $cases["$shape revoke -del before the commit"] = ['revoke -del before commit', ['shape' => $shape, 'hook' => 'revoke-del']];
            $cases["$shape connection killed before the commit"] = ['connection killed before commit', ['shape' => $shape, 'hook' => 'kill']];
            $cases["$shape reply lost after the save"] = ['reply lost after the save', ['shape' => $shape, 'proxy' => true]];
            // The engine's scripts declare empty-string placeholder keys: a prefix pattern alone does not admit them, `~` (the empty pattern) does.
            $engineKeys = ['~' . self::SCOPE, '~maatify:rate-limiter:e1:*', '~'];
            $cases["$shape engine outage (positive control of the fallback metric)"] = ['engine outage', ['shape' => $shape, 'engine' => true, 'keys' => $engineKeys, 'hook' => 'outage']];
            $cases["$shape engine control (prefix pattern only)"] = ['engine control (prefix pattern only)', ['shape' => $shape, 'engine' => true]];
            $cases["$shape engine control"] = ['engine control', ['shape' => $shape, 'engine' => true, 'keys' => $engineKeys]];
            $cases["$shape engine deny -pexpiretime"] = ['engine deny -pexpiretime', ['shape' => $shape, 'engine' => true, 'keys' => $engineKeys, 'denied' => ['pexpiretime']]];
            $cases["$shape engine deny -pexpireat"] = ['engine deny -pexpireat', ['shape' => $shape, 'engine' => true, 'keys' => $engineKeys, 'denied' => ['pexpireat']]];
            $cases["$shape engine connection killed before the commit"] = ['engine connection killed before commit', ['shape' => $shape, 'engine' => true, 'keys' => $engineKeys, 'hook' => 'kill']];
            $cases["$shape engine reply lost after the save"] = ['engine reply lost after the save', ['shape' => $shape, 'engine' => true, 'keys' => $engineKeys, 'proxy' => true]];
        }

        return $cases;
    }

    /**
     * What the shipped code was observed to do (Redis 7.0.15, both Host shapes, PHP_INT_SIZE 4 and 8), one entry per case; `Name|shape` where the
     * two Host shapes differ. `kind` is the provenance of the outcome: `returned` (the request's answer), `script` (an ACL denial of a command
     * inside a script), `toplevel-command` and `toplevel-key` (an ACL denial of the EVAL itself or of a key it declares), `preflight` (the study
     * commit's own ACL refusal), `transport` (a lost connection, with positive evidence), `unclassified` (a lost reply that ext-redis reports as a protocol or socket error on a connection it still considers open). `changed` is the family:change of every key whose DUMP or PEXPIRETIME
     * differs before and after, read from outside Lua.
     *
     * @return array<string, array{sent: bool, evaluations: int|null, steps: int|null, kind: string, changed: list<string>, engine: string|null, fallback: bool, signals: list<string>}>
     */
    private static function expectations(): array
    {
        return [
            'conflict' => ['sent' => true, 'evaluations' => 2, 'steps' => 7, 'kind' => 'returned', 'changed' => ['block:content+expiry', 'budget:content', 'cycle:content', 'distinct:content', 'distinct:content', 'score:content+expiry', 'watch:content'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'conflict + deny -smembers' => ['sent' => false, 'evaluations' => 2, 'steps' => 3, 'kind' => 'script', 'changed' => ['score:expiry'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'conflict then deny -hset' => ['sent' => true, 'evaluations' => 2, 'steps' => 7, 'kind' => 'preflight', 'changed' => ['score:expiry'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'connection killed before commit|resp' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'transport', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'connection killed before commit|phpredis' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'returned', 'changed' => ['block:content+expiry', 'budget:content', 'cycle:content', 'distinct:content', 'distinct:content', 'score:content', 'watch:content'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'control' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'returned', 'changed' => ['block:content+expiry', 'budget:content', 'cycle:content', 'distinct:content', 'distinct:content', 'score:content', 'watch:content'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -del' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -eval' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'toplevel-command', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -exists' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -get' => ['sent' => false, 'evaluations' => 1, 'steps' => 4, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -hgetall' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -hset' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -pexpireat' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -pexpiretime' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -sadd' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -set' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -smembers' => ['sent' => false, 'evaluations' => 1, 'steps' => 3, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -time' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -type' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -zadd' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'deny -zrange' => ['sent' => false, 'evaluations' => 1, 'steps' => 6, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'engine connection killed before commit|resp' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'returned', 'changed' => [], 'engine' => 'HARD_BLOCK/FAIL_CLOSED', 'fallback' => false, 'signals' => []],
            'engine connection killed before commit|phpredis' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'returned', 'changed' => ['distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created'], 'engine' => 'ALLOW/NORMAL', 'fallback' => false, 'signals' => []],
            'engine control' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'returned', 'changed' => ['distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created'], 'engine' => 'ALLOW/NORMAL', 'fallback' => false, 'signals' => []],
            'engine control (prefix pattern only)' => ['sent' => false, 'evaluations' => null, 'steps' => null, 'kind' => 'toplevel-key', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'engine deny -pexpireat' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'engine deny -pexpiretime' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'returned', 'changed' => ['distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created'], 'engine' => 'ALLOW/NORMAL', 'fallback' => false, 'signals' => []],
            'engine outage' => ['sent' => false, 'evaluations' => null, 'steps' => null, 'kind' => 'returned', 'changed' => ['circuit:created (WITHOUT EXPIRY)'], 'engine' => 'ALLOW/DEGRADED_MODE', 'fallback' => true, 'signals' => ['CB_OPENED']],
            'engine reply lost after the save|resp' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'returned', 'changed' => ['distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created'], 'engine' => 'HARD_BLOCK/FAIL_CLOSED', 'fallback' => false, 'signals' => []],
            'engine reply lost after the save|phpredis' => ['sent' => true, 'evaluations' => null, 'steps' => null, 'kind' => 'unclassified', 'changed' => ['distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created', 'distinct:created'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'fresh keyspace + deny reads' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'returned', 'changed' => ['block:created', 'block:created', 'budget:created', 'cycle:created', 'distinct-meta:created', 'distinct-meta:created', 'distinct:created', 'distinct:created', 'score:created', 'watch-meta:created', 'watch:created'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'keys narrow' => ['sent' => false, 'evaluations' => 1, 'steps' => 1, 'kind' => 'toplevel-key', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'keys read-only' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'toplevel-key', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'keys write-only' => ['sent' => false, 'evaluations' => 1, 'steps' => 0, 'kind' => 'toplevel-key', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan batches' => ['sent' => true, 'evaluations' => 1, 'steps' => 401, 'kind' => 'returned', 'changed' => ['distinct-meta:created', 'distinct:created'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan batches + deny -sadd' => ['sent' => true, 'evaluations' => 1, 'steps' => 401, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan past expiry' => ['sent' => true, 'evaluations' => 1, 'steps' => 1, 'kind' => 'returned', 'changed' => ['score:DELETED'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan past expiry + deny -del' => ['sent' => true, 'evaluations' => 1, 'steps' => 1, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan past expiry + deny -pexpireat' => ['sent' => true, 'evaluations' => 1, 'steps' => 1, 'kind' => 'returned', 'changed' => ['score:DELETED'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan read-only + deny writes' => ['sent' => false, 'evaluations' => 1, 'steps' => 1, 'kind' => 'returned', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan without expiry' => ['sent' => true, 'evaluations' => 1, 'steps' => 1, 'kind' => 'returned', 'changed' => ['circuit:created (WITHOUT EXPIRY)'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'plan without expiry + deny -pexpireat' => ['sent' => true, 'evaluations' => 1, 'steps' => 1, 'kind' => 'returned', 'changed' => ['circuit:created (WITHOUT EXPIRY)'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'reply lost after the save|resp' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'transport', 'changed' => ['block:content+expiry', 'budget:content', 'cycle:content', 'distinct:content', 'distinct:content', 'score:content', 'watch:content'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'reply lost after the save|phpredis' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'unclassified', 'changed' => ['block:content+expiry', 'budget:content', 'cycle:content', 'distinct:content', 'distinct:content', 'score:content', 'watch:content'], 'engine' => null, 'fallback' => false, 'signals' => []],
            'revoke -del before commit' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'revoke -hgetall before commit' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'revoke -hgetall before verify' => ['sent' => false, 'evaluations' => 1, 'steps' => 4, 'kind' => 'script', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
            'revoke -hset before commit' => ['sent' => true, 'evaluations' => 1, 'steps' => 7, 'kind' => 'preflight', 'changed' => [], 'engine' => null, 'fallback' => false, 'signals' => []],
        ];
    }

    /**
     * The phpredis Host shape's classification controls (F269-02): a server error reply that is not in anyone's list of known codes, with a code or
     * without one, reaches the store as the server's error, never as a transport failure; a connection lost for real (the peer is gone), which
     * ext-redis reports with its connection flag cleared, is the typed transport failure.
     */
    public function testThePhpRedisShapeKeepsAnUnknownServerErrorAServerErrorAndTypesALostConnection(): void
    {
        $this->createUser('shape-261', []);
        $this->admin->execute(['ACL', 'SETUSER', 'shape-261', '+eval', '+ping']);
        $executor = $this->host('phpredis', 'shape-261');
        foreach (['XCUSTOM something unknown', 'plain text without an error code'] as $text) {
            try {
                $executor->execute(['EVAL', "return redis.error_reply('" . $text . "')", 0]);
                self::fail('The script was expected to answer with an error reply.');
            } catch (\RedisException $exception) {
                self::assertSame($text, $exception->getMessage());
            }
        }

        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__ . '/../../Support/Redis/reply-dropping-proxy.php', $this->host, (string) $this->port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->processes[] = $process;
        $output = self::pipeOf($pipes, 1);
        self::assertIsResource($output);
        stream_set_timeout($output, 5);
        $viaProxy = $this->host('phpredis', 'shape-261', (int) fgets($output));
        self::assertNotFalse($viaProxy->execute(['PING']), 'The connection works before the peer disappears.');
        proc_terminate($process);
        proc_close($process);
        $this->processes = [];
        usleep(200_000);
        $this->expectException(BackendFailureException::class);
        $viaProxy->execute(['PING']);
    }

    /**
     * A save by an account with the right permissions writes the exact data and the exact lifetimes, for the three expiry branches and for a
     * save derived into several batches (the success half of the contract, read from outside Lua). The expected values are taken from the plan the
     * evaluation handed to the save (the payload of the commit command as the executor saw it), and compared **exactly**: the absolute expiry as
     * the decimal `PEXPIRETIME` reply, with no margin, and the members of the batched set as a list, not a count (F271-01).
     */
    public function testASuccessfulSaveWritesTheDataAndTheLifetimes(): void
    {
        $this->createUser('writer-261', [], ['~' . self::SCOPE]);
        $capture = new class ($this->host('resp', 'writer-261')) implements RedisCommandExecutorInterface {
            /** @var list<array{string, string}> the key and the exact planned state of every entry of the last commit */
            public array $plan = [];

            public function __construct(private readonly RedisCommandExecutorInterface $inner) {}

            public function execute(array $command): mixed
            {
                if (OverlayWire::isCommit($command)) {
                    $count = is_int($command[2] ?? null) ? $command[2] : 0;
                    $payload = json_decode((string) ($command[3 + $count] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
                    $this->plan = [];
                    if (is_array($payload)) {
                        foreach ($payload as $pair) {
                            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null)) {
                                $this->plan[] = [$pair[0], $pair[1]];
                            }
                        }
                    }
                }

                return $this->inner->execute($command);
            }
        };
        $store = new RedisFullCapabilityStore($capture, self::NAMESPACE);
        // The seeding account runs the store's direct scripts, which use more commands than the save does.
        $this->admin->execute(['ACL', 'SETUSER', 'seed-261', 'reset', 'on', '>' . self::PASSWORD, '~*', '+@all']);
        $this->users[] = 'seed-261';
        $seed = new RedisFullCapabilityStore($this->host('resp', 'seed-261'), self::NAMESPACE);
        $now = time();
        $seed->setAt('past-a', 1, 600, $now);

        $store->transactRequest(function () use ($store, $now): void {
            $store->incrementAt('future-a', 600, 1, $now);                                  // a future expiry
            $store->save('policy-261', new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, [])); // no expiry
            $store->setAt('past-a', 9, 1, $now);                                            // an expiry that has passed by the save
            for ($member = 0; $member < 401; $member++) {                                    // three SADD batches
                $store->addDistinctAt('batch-a', 'member-' . $member, 600, $now);
            }
            usleep(1_300_000);
        });

        /** @var array<string, array<array-key, mixed>> $planned */
        $planned = [];
        foreach ($capture->plan as [$key, $json]) {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $planned[$key] = $decoded;
        }
        $redisNow = (array) $this->admin->execute(['TIME']);
        $redisNowMs = self::text($redisNow[0]) . str_pad(substr(self::text($redisNow[1]), 0, 3), 3, '0', STR_PAD_LEFT);

        // A future expiry: the exact absolute value the plan carried.
        $future = $this->keyOf('score', 'future-a');
        self::assertArrayHasKey($future, $planned);
        $plannedExpiry = self::text($planned[$future]['x'] ?? null);
        self::assertMatchesRegularExpression('/^[1-9][0-9]{12,}$/', $plannedExpiry, 'The plan carries an absolute expiry in milliseconds.');
        self::assertSame($plannedExpiry, self::text($this->admin->execute(['PEXPIRETIME', $future])), 'The future expiry is the planned absolute value, to the millisecond.');
        self::assertSame('1', self::text($this->admin->execute(['HGET', $future, 'value'])), 'The future-expiry key holds its value.');

        // No expiry: none.
        $circuit = $this->keyOf('circuit', 'policy-261');
        self::assertArrayHasKey($circuit, $planned);
        self::assertArrayNotHasKey('x', $planned[$circuit], 'The plan of the circuit state carries no expiry.');
        self::assertSame('-1', self::text($this->admin->execute(['PEXPIRETIME', $circuit])), 'The key saved without an expiry has none.');

        // A passed expiry: the plan carried an expiry already behind Redis time, and the key is deleted.
        $past = $this->keyOf('score', 'past-a');
        self::assertArrayHasKey($past, $planned);
        $pastExpiry = self::text($planned[$past]['x'] ?? null);
        self::assertTrue(strlen($pastExpiry) < strlen($redisNowMs) || (strlen($pastExpiry) === strlen($redisNowMs) && $pastExpiry < $redisNowMs), 'The planned expiry is behind Redis time.');
        self::assertSame('-2', self::text($this->admin->execute(['PEXPIRETIME', $past])), 'The key whose lifetime had passed is deleted.');

        // The batched set: the members, as a list, and the planned expiry.
        $batch = $this->keyOf('distinct', 'batch-a');
        self::assertArrayHasKey($batch, $planned);
        $expectedMembers = [];
        for ($member = 0; $member < 401; $member++) {
            $expectedMembers[] = 'member-' . $member;
        }
        sort($expectedMembers, SORT_STRING);
        $plannedMembers = array_map('strval', array_keys((array) $planned[$batch]['v']));
        sort($plannedMembers, SORT_STRING);
        self::assertSame($expectedMembers, $plannedMembers, 'The plan holds the 401 members.');
        $actualMembers = array_map(self::text(...), (array) $this->admin->execute(['SMEMBERS', $batch]));
        sort($actualMembers, SORT_STRING);
        self::assertSame($expectedMembers, $actualMembers, 'Every member of the batched save is written, as a list.');
        self::assertSame(self::text($planned[$batch]['x'] ?? null), self::text($this->admin->execute(['PEXPIRETIME', $batch])), 'The batched set has the planned absolute expiry, to the millisecond.');
    }

    /** The observer's own control: it reports a known change of content, of expiry, a deletion and a creation, and nothing for an untouched key. */
    public function testTheObserverReportsAKnownChangeAndNothingElse(): void
    {
        $this->admin->execute(['SET', self::CONTROL_KEY, 'one', 'PX', 3_600_000]);
        $this->admin->execute(['SET', 'other-261', 'x']);
        $before = $this->keyspace();
        self::assertSame([], $this->diff($before, $this->keyspace()), 'Unchanged state, unchanged report.');

        $this->admin->execute(['SET', self::CONTROL_KEY, 'two', 'KEEPTTL']);
        self::assertSame(['control ' . substr(sha1(self::CONTROL_KEY), 0, 6) => 'content'], $this->diff($before, $this->keyspace()));
        $this->admin->execute(['SET', self::CONTROL_KEY, 'one', 'PX', 3_600_000]);
        $before = $this->keyspace();
        $this->admin->execute(['PEXPIRE', self::CONTROL_KEY, 1_000_000]);
        self::assertSame(['control ' . substr(sha1(self::CONTROL_KEY), 0, 6) => 'expiry'], $this->diff($before, $this->keyspace()));
        $before = $this->keyspace();
        $this->admin->execute(['DEL', 'other-261']);
        $this->admin->execute(['SET', 'third-261', 'y']);
        $expected = ['other ' . substr(sha1('other-261'), 0, 6) => 'DELETED', 'other ' . substr(sha1('third-261'), 0, 6) => 'created (WITHOUT EXPIRY)'];
        ksort($expected);
        self::assertSame($expected, $this->diff($before, $this->keyspace()));
    }

    /**
     * F15 reconciles the original direct #270 score-expiry case: the required EXPIRE permission is refused by the whole
     * actual plan before HSET, with an exact native NOPERM and no ACL log entry from executing a denied command.
     * Historical reached-expiry evidence remains in #270; genuine non-ACL expiry refusal keeps DEC-043 cleanup.
     */
    public function testADirectScriptThatMayNotRunExpireAnswersNoperm(): void
    {
        $this->createUser('direct-261', ['expire']);
        $this->admin->execute(['ACL', 'SETUSER', 'direct-261', '+hincrby', '+hget', '+hset', '+incr', '+get', '+set', '+ttl', '+pttl', '+del', '+exists', '+type', '+hgetall', '+time']);
        $store = new RedisFullCapabilityStore($this->host('resp', 'direct-261'), self::NAMESPACE);
        $before = $this->keyspace();

        try {
            $store->incrementAt('direct-a', 600, 1, time());
            self::fail('The direct script was expected to refuse.');
        } catch (\Maatify\RateLimiter\Exception\RateLimiterException $exception) {
            self::assertSame('NOPERM direct state mutation: the account may not run EXPIRE (plan step 2 of 2)', $exception->getMessage());
            self::assertStringNotContainsString('direct-a', $exception->getMessage(), 'The refusal names the command, never the key.');
        }
        self::assertSame([], $this->diff($before, $this->keyspace()), 'Preflight leaves the full keyspace unchanged.');
        $log = $this->aclLog('direct-261');
        self::assertSame([], $log, 'The refused expiry is not executed.');
    }

    /** Lossless JSON evidence for binary DUMP fields inside native wire replies. */
    private static function f11ReplyBytes(mixed $value): mixed
    {
        if (is_string($value)) {
            return ['hex' => bin2hex($value)];
        }
        return is_array($value) ? array_map(self::f11ReplyBytes(...), $value) : $value;
    }

    /** The exact deadline implied by a relative TTL at an independently observed Redis clock instant (no PHP millisecond int). */
    private function f11ExpiryDeadline(int $ttl): string
    {
        $clock = $this->admin->execute(['TIME']);
        self::assertIsArray($clock);
        $seconds = self::text($clock[0]);
        $micros = self::text($clock[1]);
        self::assertMatchesRegularExpression('/^[0-9]+$/', $seconds);
        self::assertMatchesRegularExpression('/^[0-9]+$/', $micros);
        return (string) ((int) $seconds + $ttl) . str_pad((string) intdiv((int) $micros, 1000), 3, '0', STR_PAD_LEFT);
    }

    private static function f11CompareDecimal(string $left, string $right): int
    {
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    /**
     * Fixture-owned contract, independent of the production builder and observed reply.
     * Single fresh: SADD/EXPIRE/HSET/EXPIRE; reset prepends DEL. Pair: two five-operation reset scopes.
     * Group fresh: retained SADD then WATCH SET EX/DEL/HSET/EXPIRE; retained: SADD/SET KEEPTTL;
     * group reset: five bounded operations then four WATCH operations. The request save rebuilds 9/12 operations.
     *
     * @return array{class: class-string<\Throwable>, prefix: string, command: string, step: int|null, total: int, message: string|null}
     */
    private static function f11ExpectedRefusal(string $shape, string $mode, string $branch, string $denied, bool $overlay): array
    {
        $class = $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class;
        if ($overlay) {
            $total = match ($mode) {
                'group' => 9, 'pair' => 12, default => throw new \LogicException('Missing F11 overlay refusal fixture.'),
            };
            return ['class' => $class, 'prefix' => 'request commit', 'command' => 'HSET', 'step' => null, 'total' => $total, 'message' => null];
        }
        $contracts = [
            'bounded/fresh/sadd' => ['SADD', 1, 4], 'bounded/fresh/expire' => ['EXPIRE', 2, 4], 'bounded/fresh/hset' => ['HSET', 3, 4],
            'bounded/reset/del' => ['DEL', 1, 5], 'bounded/reset/sadd' => ['SADD', 2, 5],
            'bounded/reset/expire' => ['EXPIRE', 3, 5], 'bounded/reset/hset' => ['HSET', 4, 5],
            'bounded/retained/sadd' => ['SADD', 1, 1],
            'pair/fresh/del' => ['DEL', 1, 10], 'pair/fresh/hset' => ['HSET', 4, 10], 'pair/fresh/late-key' => ['DEL', 6, 10],
            'pair/reset/hset' => ['HSET', 4, 10],
            'group/fresh/set' => ['SET', 2, 5], 'group/fresh/del' => ['DEL', 3, 5],
            'group/fresh/hset' => ['HSET', 4, 5], 'group/fresh/expire' => ['EXPIRE', 5, 5],
            'group/retained/set' => ['SET', 2, 2], 'group/reset/hset' => ['HSET', 4, 9],
        ];
        [$command, $step, $total] = $contracts["$mode/$branch/$denied"] ?? throw new \LogicException('Missing F11 direct refusal fixture.');
        return ['class' => $class, 'prefix' => 'bounded observation', 'command' => $command, 'step' => $step, 'total' => $total,
            'message' => "NOPERM bounded observation: the account may not run $command (plan step $step of $total)"];
    }

    /** @param array{class: class-string<\Throwable>, prefix: string, command: string, step: int|null, total: int, message: string|null} $expected */
    private static function f11RefusalMatches(array $expected, string $class, string $message): bool
    {
        if ($class !== $expected['class']) {
            return false;
        }
        if ($expected['message'] !== null) {
            return $message === $expected['message'];
        }
        // COMMIT traverses unordered entries: enforce HSET and the fixture total, but accept any canonical step in 1..total.
        $pattern = '/\ANOPERM request commit: the account may not run HSET \(plan step ([1-9][0-9]*) of ' . $expected['total'] . '\)\z/';
        return preg_match($pattern, $message, $matches) === 1 && self::f11CompareDecimal($matches[1], (string) $expected['total']) <= 0;
    }

    /**
     * Assertions of the oracle itself use fixture-generated references, never a production error or the observed message.
     *
     * @param array{class: class-string<\Throwable>, prefix: string, command: string, step: int|null, total: int, message: string|null} $expected
     * @return array<string, bool>
     */
    private static function f11OracleControls(array $expected): array
    {
        $step = $expected['step'] ?? 1;
        $total = $expected['total'];
        $reference = $expected['message'] ?? "NOPERM request commit: the account may not run HSET (plan step 1 of $total)";
        $differentStep = $expected['step'] === null ? $total + 1 : ($total === 1 ? 0 : ($step % $total) + 1);
        $wrongPrefix = $expected['prefix'] === 'request commit' ? 'bounded observation' : 'request commit';
        $match = static fn(string $message): bool => self::f11RefusalMatches($expected, $expected['class'], $message);
        return [
            'valid-reference' => $match($reference),
            'wrong-native-class-rejected' => ! self::f11RefusalMatches($expected, \LogicException::class, $reference),
            'wrong-command-rejected' => ! $match(str_replace('run ' . $expected['command'] . ' ', 'run UNLINK ', $reference)),
            'wrong-prefix-rejected' => ! $match(str_replace($expected['prefix'], $wrongPrefix, $reference)),
            'wrong-position-rejected' => ! $match(str_replace("plan step $step of", "plan step $differentStep of", $reference)),
            'zero-position-rejected' => ! $match(str_replace("plan step $step of", 'plan step 0 of', $reference)),
            'oversized-position-rejected' => ! $match(str_replace("plan step $step of", 'plan step ' . ($total + 1) . ' of', $reference)),
            'noncanonical-position-rejected' => ! $match(str_replace("plan step $step of", "plan step 0$step of", $reference)),
            'wrong-total-rejected' => ! $match(str_replace("of $total)", 'of ' . ($total + 1) . ')', $reference)),
            'extra-key-value-rejected' => ! $match($reference . ' key=maatify:rate-limiter:v1:physical-key value=new-a'),
            'trailing-newline-rejected' => ! $match($reference . "\n"),
        ];
    }

    /** @return iterable<string, array{string, string, string, string, bool, string}> */
    public static function f11Cases(): iterable
    {
        $cases = [
            ['bounded', 'fresh', 'hset', 'error', false], ['bounded', 'fresh', 'expire', 'error', false],
            ['bounded', 'fresh', 'sadd', 'clean-error', false], ['bounded', 'fresh', 'del', 'success', false],
            ['bounded', 'reset', 'hset', 'error', false], ['bounded', 'reset', 'expire', 'error', false],
            ['bounded', 'reset', 'del', 'clean-error', false], ['bounded', 'reset', 'sadd', 'error', false],
            ['pair', 'fresh', 'hset', 'error', false], ['pair', 'fresh', 'late-key', 'error', false],
            ['pair', 'fresh', 'del', 'clean-error', false], ['pair', 'reset', 'hset', 'error', false],
            ['group', 'fresh', 'hset', 'error', false], ['group', 'fresh', 'set', 'error', false],
            ['group', 'fresh', 'del', 'error', false], ['group', 'fresh', 'expire', 'error', false],
            ['group', 'retained', 'set', 'error', false], ['group', 'reset', 'hset', 'error', false],
            ['bounded', 'retained', 'hset,expire,del', 'success', false], ['bounded', 'retained', 'sadd', 'clean-error', false],
            ['bounded', 'duplicate', 'all-writes', 'success', false], ['bounded', 'full', 'all-writes', 'success', false],
            ['bounded', 'fresh', '', 'success', false], ['bounded', 'reset', '', 'success', false],
            ['pair', 'fresh', '', 'success', false], ['pair', 'reset', '', 'success', false],
            ['group', 'fresh', '', 'success', false], ['group', 'reset', '', 'success', false],
            ['group', 'retained', 'hset,expire,del', 'success', false], ['group', 'fresh', 'hset', 'conflict', false],
            ['bounded', 'fresh', '', 'success', true], ['pair', 'fresh', '', 'success', true],
            ['group', 'fresh', 'expire', 'success', true], ['group', 'fresh', 'hset', 'error', true],
            ['pair', 'fresh', 'hset', 'error', true],
        ];
        foreach (['resp', 'phpredis'] as $shape) {
            foreach ($cases as [$mode, $branch, $denied, $expect, $overlay]) {
                yield "$shape/$mode/$branch/" . ($denied === '' ? 'allowed' : $denied) . '/' . ($overlay ? 'overlay' : 'direct') . "/$expect" => [$shape, $mode, $branch, $denied, $overlay, $expect];
            }
        }
    }

    /** F-G4-11: public direct observations with real restricted accounts; the existing oracle and MONITOR see every data/meta/control key. */
    #[DataProvider('f11Cases')]
    public function testF11BoundedObservationWritesArePreflightedAsOneActualPlan(string $shape, string $mode, string $branch, string $denied, bool $overlay, string $expect): void
    {
        $now = 1_000_000;
        $ttl = 600;
        $adminStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        $this->admin->execute(['SET', self::CONTROL_KEY, 'f11-outside-control']);
        $adminStore->addDistinctBoundedWithSnapshotAt('f11-previous', 'previous-secret', $ttl, 2, $now);
        $seedTime = $branch === 'reset' ? $now - $ttl - 1 : $now;
        if ($branch !== 'fresh' || $mode === 'group') {
            $adminStore->addDistinctBoundedWithSnapshotAt('f11-a', $branch === 'duplicate' ? 'new-a' : 'old-a', $ttl, 2, $seedTime);
            if ($branch === 'full') {
                $adminStore->addDistinctBoundedWithSnapshotAt('f11-a', 'old-b', $ttl, 2, $seedTime);
            }
            if ($mode === 'pair') {
                $adminStore->addDistinctBoundedWithSnapshotAt('f11-b', 'old-b', $ttl, 2, $seedTime);
            }
            if ($mode === 'group' && $branch !== 'fresh') {
                $adminStore->incrementWatchFlagAt('f11-watch', $ttl, $seedTime);
            }
        }
        $subject = 'f11-' . $shape;
        $rules = ['~' . self::SCOPE];
        if ($denied === 'late-key') {
            $rules = ['%R~' . self::SCOPE];
            foreach ([['distinct', 'f11-a'], ['distinct-meta', 'f11-a'], ['distinct-meta', 'f11-b']] as [$family, $logical]) {
                $rules[] = '%W~' . $this->keyOf($family, $logical);
            }
        }
        $this->createUser($subject, [], $rules);
        if ($denied === 'late-key') {
            // EVAL may declare all read scopes; write permissions still come only from the restricted command selector.
            $this->admin->execute(['ACL', 'SETUSER', $subject, '(+eval ~' . self::SCOPE . ')']);
        }
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+ttl', '+scard', '+sismember', '+hget', '+dump', '+expire']);
        $denials = $denied === 'all-writes' ? ['del', 'sadd', 'hset', 'expire', 'set', 'pexpireat']
            : ($denied === '' || $denied === 'late-key' ? [] : explode(',', $denied));
        foreach ($denials as $command) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . $command]);
        }
        $host = $this->host($shape, $subject);
        $trace = new class ($host) implements RedisCommandExecutorInterface {
            /** @var list<array{kind: string, keys: list<string>, reply?: mixed, error?: string}> */
            public array $calls = [];
            public function __construct(private readonly RedisCommandExecutorInterface $inner) {}
            public function execute(array $command): mixed
            {
                $script = is_string($command[1] ?? null) ? $command[1] : '';
                $kind = OverlayWire::isScript($command, \Maatify\RateLimiter\Repository\Redis\RedisRequestOverlay::commitScript()) ? 'request-commit'
                    : (str_contains($script, 'local scopes = #KEYS / 2') ? 'observation-commit' : 'read-or-bounded');
                $entry = ['kind' => $kind, 'keys' => OverlayWire::keys($command)];
                try {
                    $reply = $this->inner->execute($command);
                    $entry['reply'] = $reply;
                    $this->calls[] = $entry;
                    return $reply;
                } catch (\Throwable $error) {
                    $entry['error'] = $error::class . ': ' . $error->getMessage();
                    $this->calls[] = $entry;
                    throw $error;
                }
            }
        };
        $store = new RedisFullCapabilityStore($trace, self::NAMESPACE);
        $groupEvaluations = 0;
        $outerEvaluations = 0;
        $reference = $this->keyspace();
        $before = $reference;
        $invoke = function () use ($store, $adminStore, $mode, $now, $ttl, $expect, &$groupEvaluations, &$reference): array {
            if ($mode === 'bounded') {
                return ['bounded' => get_object_vars($store->addDistinctBoundedWithSnapshotAt('f11-a', 'new-a', $ttl, 2, $now))];
            }
            if ($mode === 'pair') {
                return ['pair' => array_map(get_object_vars(...), $store->addDeviceCapPairAt('f11-a', 'new-a', 2, 'f11-b', 'new-b', 2, $ttl, $now))];
            }
            $evaluate = function () use ($store, $now, $ttl, &$groupEvaluations): array {
                $groupEvaluations++;
                [$bounded, $boundedPlan] = $store->readBoundedObservationPlanAt('f11-a', 'new-a', 2, $ttl, $now);
                [$watch, $watchPlan] = $store->readWatchObservationPlanAt('f11-watch', $ttl, $now);
                return [['bounded' => get_object_vars($bounded), 'watch' => $watch], [$boundedPlan, $watchPlan]];
            };
            if ($expect === 'conflict') {
                [, $plans] = $evaluate();
                $adminStore->addDistinctBoundedWithSnapshotAt('f11-a', 'rival-secret', $ttl, 2, $now);
                $reference = $this->keyspace();
                $this->markMonitor(); // Keep rival writes outside the subject commit's observation window.
                return ['committed' => $store->commitDeviceCapPlans($plans)];
            }
            return $store->commitBoundedObservationGroup($evaluate);
        };
        $firstPossibleExpiry = $this->f11ExpiryDeadline($ttl);
        $this->markMonitor();
        $fallbackBefore = self::fallbackSnapshot();
        $result = null;
        $caught = null;
        try {
            $result = $overlay ? $store->transactRequest(function () use ($invoke, &$outerEvaluations): array {
                $outerEvaluations++;
                return $invoke();
            }) : $invoke();
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $lastPossibleExpiry = $this->f11ExpiryDeadline($ttl);
        $this->admin->execute(['ECHO', 'f11-end']);
        $window = $this->drainMonitor('f11-end');
        $writes = [];
        foreach ($window as $line) {
            if (preg_match('/\[\d+ lua\] "([A-Za-z]+)"/', $line, $match) === 1 && in_array(strtoupper($match[1]), self::WRITES, true)) {
                $writes[] = $line;
            }
        }
        $after = $this->keyspace();
        $actual = ['thrown' => $caught !== null, 'backend' => $caught instanceof BackendFailureException,
            'same' => $reference === $after, 'groupEvaluations' => $groupEvaluations, 'outerEvaluations' => $outerEvaluations,
            'requestCommits' => count(array_filter($trace->calls, static fn(array $call): bool => $call['kind'] === 'request-commit')),
            'observationCommits' => count(array_filter($trace->calls, static fn(array $call): bool => $call['kind'] === 'observation-commit')),
            'fallbackChanged' => self::fallbackSnapshot() !== $fallbackBefore];
        $expectedRefusal = $expect === 'error' || $expect === 'clean-error' ? self::f11ExpectedRefusal($shape, $mode, $branch, $denied, $overlay) : null;
        $oracleControls = $expectedRefusal === null ? [] : self::f11OracleControls($expectedRefusal);
        $record = ['actual' => $actual, 'result' => $result, 'errorClass' => $caught === null ? null : $caught::class,
            'expectedRefusal' => $expectedRefusal, 'oracleControls' => $oracleControls,
            'message' => $caught?->getMessage(), 'wireBytes' => self::f11ReplyBytes($trace->calls), 'luaWrites' => $writes, 'aclLog' => $this->aclLog($subject),
            'expiryClockBounds' => [$firstPossibleExpiry, $lastPossibleExpiry],
            'before' => $before, 'referenceAfterRival' => $reference, 'after' => $after];
        $diagnostic = json_encode($record, JSON_THROW_ON_ERROR);
        fwrite(STDERR, "\nF-G4-11 $shape/$mode/$branch/" . ($denied === '' ? 'allowed' : $denied) . '/' . ($overlay ? 'overlay' : 'direct') . "/$expect diagnostic: $diagnostic\n");
        $isError = $expect === 'error' || $expect === 'clean-error';
        $noChange = $isError || $expect === 'conflict' || $branch === 'duplicate' || $branch === 'full';
        self::assertSame(['thrown' => $isError, 'backend' => false, 'same' => $noChange,
            'groupEvaluations' => $mode === 'group' ? 1 : 0, 'outerEvaluations' => $overlay ? 1 : 0,
            'requestCommits' => $overlay ? 1 : 0, 'observationCommits' => $mode === 'bounded' ? 0 : 1,
            'fallbackChanged' => false], $actual, $diagnostic);
        if ($isError) {
            self::assertNotNull($caught);
            foreach (['f11-a', 'f11-b', 'f11-watch', 'new-a', 'old-a', 'new-b', self::NAMESPACE] as $secret) {
                self::assertStringNotContainsString($secret, $caught->getMessage());
            }
            self::assertNotNull($expectedRefusal);
            self::assertSame(array_fill_keys(array_keys($oracleControls), true), $oracleControls, 'Fixture reference passes and every corrupted oracle input is rejected.');
            self::assertSame($expectedRefusal['class'], $caught::class, 'Every refusal keeps its native client exception class.');
            if ($expectedRefusal['message'] !== null) {
                self::assertSame($expectedRefusal['message'], $caught->getMessage(), 'Exact direct command, step, total and no extra bytes.');
            }
            self::assertTrue(self::f11RefusalMatches($expectedRefusal, $caught::class, $caught->getMessage()), 'Full native refusal contract, including the bounded overlay step.');
        }
        if ($isError || $expect === 'conflict' || $branch === 'duplicate' || $branch === 'full') {
            self::assertSame([], $writes, 'A refusal/conflict/no-op executes no write command, including no temporary write followed by cleanup.');
        }
        if ($expect === 'conflict') {
            self::assertSame(['committed' => false], $result);
        }
        if ($expect === 'success') {
            self::assertIsArray($result);
            $active = $branch === 'retained' || ($mode === 'group' && $branch === 'fresh');
            $expectedA = ['count' => $active ? 2 : 1, 'accepted' => true, 'added' => true,
                'members' => $active ? ['new-a', 'old-a'] : ['new-a'], 'expiresAt' => $now + $ttl];
            if ($branch === 'duplicate') {
                $expectedA = ['count' => 1, 'accepted' => true, 'added' => false, 'members' => ['new-a'], 'expiresAt' => $now + $ttl];
            } elseif ($branch === 'full') {
                $expectedA = ['count' => 2, 'accepted' => false, 'added' => false, 'members' => ['old-a', 'old-b'], 'expiresAt' => $now + $ttl];
            }
            $expected = $mode === 'pair' ? ['pair' => [$expectedA, ['count' => 1, 'accepted' => true, 'added' => true, 'members' => ['new-b'], 'expiresAt' => $now + $ttl]]]
                : ($mode === 'group' ? ['bounded' => $expectedA, 'watch' => $branch === 'retained' ? 2 : 1] : ['bounded' => $expectedA]);
            self::assertSame($expected, $result);
            $scopes = $mode === 'pair' ? [['distinct', 'distinct-meta', 'f11-a'], ['distinct', 'distinct-meta', 'f11-b']]
                : ($mode === 'group' ? [['distinct', 'distinct-meta', 'f11-a'], ['watch', 'watch-meta', 'f11-watch']] : [['distinct', 'distinct-meta', 'f11-a']]);
            foreach ($scopes as [$dataFamily, $metaFamily, $logical]) {
                $dataKey = $this->keyOf($dataFamily, $logical);
                $metaKey = $this->keyOf($metaFamily, $logical);
                self::assertSame((string) ($now + $ttl), self::text($this->admin->execute(['HGET', $metaKey, 'expiresAt'])));
                if ($branch === 'retained' || $branch === 'duplicate' || $branch === 'full' || ($mode === 'group' && $branch === 'fresh' && $dataFamily === 'distinct')) {
                    self::assertSame($before[$dataKey]['expires'], $after[$dataKey]['expires'], 'Retained physical lifetime is fixed.');
                    self::assertSame($before[$metaKey]['expires'], $after[$metaKey]['expires']);
                } else {
                    // Separate EXPIRE/SET EX commands may choose different milliseconds. Each exact deadline must
                    // belong to the independently measured Redis interval plus the requested TTL, without slack.
                    foreach ([$dataKey, $metaKey] as $key) {
                        self::assertGreaterThanOrEqual(0, self::f11CompareDecimal($after[$key]['expires'], $firstPossibleExpiry));
                        self::assertLessThanOrEqual(0, self::f11CompareDecimal($after[$key]['expires'], $lastPossibleExpiry));
                    }
                }
                if ($dataFamily === 'distinct') {
                    $members = (array) $this->admin->execute(['SMEMBERS', $dataKey]);
                    sort($members);
                    self::assertSame($logical === 'f11-b' ? ['new-b'] : $expectedA['members'], $members);
                } else {
                    self::assertSame($branch === 'retained' ? '2' : '1', self::text($this->admin->execute(['GET', $dataKey])));
                }
            }
        }
        foreach ([self::CONTROL_KEY, $this->keyOf('distinct', 'f11-previous'), $this->keyOf('distinct-meta', 'f11-previous')] as $control) {
            self::assertSame($before[$control], $after[$control]);
        }
    }

    // ------------------------------------------------------------------ F-G4-12: direct hard-block publication, independent fixtures

    /** @return list<string> Actual operations specified by the fixture, never read from the script or its reply. */
    private static function f12Operations(string $branch, bool $lifecycle): array
    {
        $operations = match ($branch) {
            'fresh', 'alias' => ['HSET:block', 'EXPIRE:block', 'ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'EXPIRE:cycle'],
            'threshold' => ['HSET:block', 'EXPIRE:block', 'ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause', 'EXPIRE:pause', 'EXPIRE:cycle'],
            'existing', 'threshold-high' => ['EXPIRE:block', 'HSET:block', 'ZADD:cycle', 'ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause', 'EXPIRE:pause'],
            'previous' => ['HSET:block', 'EXPIRE:block', 'ZADD:cycle', 'ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause', 'EXPIRE:pause', 'EXPIRE:cycle'],
            'recreated' => ['EXPIRE:block', 'HSET:block', 'ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZREM:pause', 'ZADD:pause', 'EXPIRE:pause'],
            'retained' => ['EXPIRE:block', 'HSET:block', 'ZADD:cycle', 'ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause', 'ZADD:pause'],
            'no-extension', 'republication' => ['ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause'],
            'pause-extension' => ['ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause', 'EXPIRE:pause'],
            'cycle-extension' => ['ZADD:cycle', 'ZREMRANGEBYSCORE:cycle', 'ZADD:pause', 'EXPIRE:cycle'],
            'stale', 'absent', 'malformed' => [],
            default => throw new \LogicException('Missing F12 operations fixture.'),
        };
        if ($branch === 'threshold-high') {
            $operations = array_slice($operations, 0, 5);
        }
        if ($lifecycle && ! in_array($branch, ['stale', 'absent', 'malformed'], true)) {
            $operations[] = 'HSET:score';
        }
        return $operations;
    }

    /** @return iterable<string, array{string, bool, string, string, bool}> */
    public static function f12Cases(): iterable
    {
        foreach (['resp', 'phpredis'] as $shape) {
            foreach ([false, true] as $lifecycle) {
                foreach (['fresh', 'threshold', 'existing', 'previous', 'alias', 'recreated', 'retained', 'no-extension', 'pause-extension', 'cycle-extension', 'threshold-high'] as $branch) {
                    $operations = self::f12Operations($branch, $lifecycle);
                    $denials = array_values(array_unique(['allowed', ...$operations]));
                    if ($branch === 'no-extension') {
                        $denials[] = 'unused-expire';
                    }
                    foreach ($denials as $denied) {
                        yield "$shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/$branch/$denied/direct" => [$shape, $lifecycle, $branch, $denied, false];
                    }
                }
                foreach (['ttl', 'exists', 'zrange', 'zscore'] as $read) {
                    yield "$shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/existing/read-$read" => [$shape, $lifecycle, 'existing', 'read-' . $read, false];
                }
                foreach (['ttl', 'zcard', 'zrange', 'zscore'] as $read) {
                    yield "$shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/fresh/unused-read-$read" => [$shape, $lifecycle, 'fresh', 'unused-read-' . $read, false];
                }
                foreach (['allowed', 'EXPIRE:block', 'HSET:block'] as $denied) {
                    yield "$shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/threshold/$denied/overlay" => [$shape, $lifecycle, 'threshold', $denied, true];
                }
            }
            foreach (['stale', 'absent', 'malformed', 'republication'] as $branch) {
                yield "$shape/lifecycle/$branch" => [$shape, true, $branch, $branch === 'republication' ? 'allowed' : 'all-writes', false];
            }
        }
    }

    /** F12 oracle: exact native class and full direct message; final COMMIT has an unordered but bounded plan position. */
    private static function f12RefusalMatches(string $class, string $message, string $expectedClass, string $command, int $step, int $total, bool $overlay): bool
    {
        if ($class !== $expectedClass) {
            return false;
        }
        if (! $overlay) {
            return $message === "NOPERM hard-block publication: the account may not run $command (plan step $step of $total)";
        }
        return preg_match('/\ANOPERM request commit: the account may not run HSET \(plan step ([1-9][0-9]*) of ' . $total . '\)\z/', $message, $m) === 1
            && strlen($m[1]) <= strlen((string) $total) && (int) $m[1] <= $total;
    }

    #[DataProvider('f12Cases')]
    public function testF12HardBlockPublicationPreflightsItsWholeActualPlan(string $shape, bool $lifecycle, string $branch, string $denied, bool $overlay): void
    {
        $now = 1_000_000;
        $adminStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        $current = 'f12-current';
        $previous = $branch === 'alias' ? $current : 'f12-previous';
        $id = str_repeat('a', 32);
        $oldId = str_repeat('b', 32);
        $key = fn(string $family, string $logical = 'f12-current'): string => $this->keyOf($family, $logical);
        $this->admin->execute(['SET', self::CONTROL_KEY, 'f12-outside-control']);
        // Independent previous state is present even when it is not adopted; it must remain byte-identical.
        $adminStore->blockWithCycleTracking('f12-outside', null, 2, 600, $now - 20, 3600, 1, 60, 7200);
        if ($lifecycle && $branch !== 'absent') {
            $adminStore->mutateGenerationBoundScoreAtMilliseconds($current, null, null, 12000, 5, $now . '000');
        }
        if ($branch === 'previous') {
            $adminStore->blockWithCycleTracking($previous, null, 2, 600, $now - 1000, 3600, 1, 1040, 7200);
        } elseif (in_array($branch, ['existing', 'threshold-high', 'retained', 'recreated', 'no-extension', 'pause-extension', 'cycle-extension', 'republication'], true)) {
            $seedTime = match ($branch) {
                'recreated' => $now - 10000, 'retained' => $now - 1000, 'existing', 'threshold-high' => $now - 1000, default => $now,
            };
            $seedLevel = in_array($branch, ['no-extension', 'pause-extension', 'cycle-extension', 'republication'], true) ? 3 : 1;
            $seedThreshold = in_array($branch, ['existing', 'threshold-high'], true) ? 3 : 1;
            $adminStore->blockWithCycleTracking($current, null, max(2, $seedLevel), 600, $seedTime, 3600, $seedThreshold, 60, 7200);
            if ($seedLevel === 1) {
                // Public L1 write leaves the earlier cycle/pause history available for a later hard-block transition.
                $adminStore->blockAt($current, 1, 600, $seedTime);
            }
        }
        // Fixed long physical deadlines keep retained/no-extension branches independent of runner speed.
        foreach (['cycle', 'pause'] as $family) {
            if ($this->admin->execute(['EXISTS', $key($family)]) === 1) {
                $this->admin->execute(['PEXPIRE', $key($family), 10000000]);
            }
        }
        if ($branch === 'pause-extension' || $branch === 'cycle-extension') {
            $this->admin->execute(['PEXPIRE', $key($branch === 'pause-extension' ? 'pause' : 'cycle'), 1000000]);
        }
        if ($branch === 'republication') {
            $adminStore->blockWithPunishmentLifecycleTrackingAt($current, null, 1, $oldId, 2, 600, 3600, 1, 60, 7200, $now);
        }
        if ($branch === 'malformed') {
            $this->admin->execute(['HSET', $key('score'), 'reentryId', 'partial']);
        }
        $subject = 'f12-' . $shape;
        $this->createUser($subject, [], ['~' . self::SCOPE, '~']);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all']);
        $isRead = str_starts_with($denied, 'read-');
        $isDenied = ! in_array($denied, ['allowed', 'unused-expire', 'all-writes'], true) && ! $isRead && ! str_starts_with($denied, 'unused-read-');
        if (str_starts_with($denied, 'unused-read-')) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . substr($denied, 12)]);
        } elseif ($isRead) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . substr($denied, 5)]);
        } elseif ($denied === 'all-writes') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-@write']);
        } elseif ($denied === 'unused-expire') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-expire']);
        } elseif ($isDenied) {
            [$command, $family] = explode(':', $denied);
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . strtolower($command)]);
            // The command is allowed on all other Current families: late key-scoped refusals are real ACL selectors.
            foreach (['block', 'cycle', 'pause', 'score'] as $allowedFamily) {
                if ($allowedFamily !== $family) {
                    $this->admin->execute(['ACL', 'SETUSER', $subject, '(+' . strtolower($command) . ' ~' . $key($allowedFamily) . ')']);
                }
            }
        }
        $host = $this->host($shape, $subject);
        $trace = new class ($host) implements RedisCommandExecutorInterface {
            public int $evals = 0;
            public int $commits = 0;
            public function __construct(private readonly RedisCommandExecutorInterface $inner) {}
            public function execute(array $command): mixed
            {
                if (strtoupper(self::text($command[0])) === 'EVAL') {
                    $this->evals++;
                }
                if (OverlayWire::isScript($command, \Maatify\RateLimiter\Repository\Redis\RedisRequestOverlay::commitScript())) {
                    $this->commits++;
                }
                return $this->inner->execute($command);
            }
            private static function text(mixed $value): string
            {
                return is_scalar($value) ? (string) $value : '';
            }
        };
        $store = new RedisFullCapabilityStore($trace, self::NAMESPACE);
        $evaluations = 0;
        $threshold = in_array($branch, ['fresh', 'alias'], true) ? 3 : ($branch === 'threshold-high' ? 3 : 2);
        if (in_array($branch, ['threshold', 'recreated'], true)) {
            $threshold = 1;
        }
        $invoke = function () use ($store, $lifecycle, $current, $previous, $now, $id, $branch, $threshold, &$evaluations): mixed {
            $evaluations++;
            return $lifecycle
                ? $store->blockWithPunishmentLifecycleTrackingAt($current, $previous, in_array($branch, ['stale', 'malformed'], true) ? 2 : 1, $id, 2, 600, 3600, $threshold, 60, 7200, $now)
                : $store->blockWithCycleTracking($current, $previous, 2, 600, $now, 3600, $threshold, 60, 7200);
        };
        $before = $this->keyspace();
        $fallback = self::fallbackSnapshot();
        $firstExpiry = $this->f11ExpiryDeadline(0);
        $this->markMonitor();
        $result = null;
        $caught = null;
        try {
            $result = $overlay ? $store->transactRequest($invoke) : $invoke();
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $lastExpiry = $this->f11ExpiryDeadline(0);
        $this->admin->execute(['ECHO', 'f12-end']);
        $window = $this->drainMonitor('f12-end');
        $writes = [];
        $operations = [];
        foreach ($window as $line) {
            if (preg_match('/\[\d+ lua\] "([A-Za-z]+)" "([^"]+)"/', $line, $m) === 1 && in_array(strtoupper($m[1]), [...self::WRITES, 'ZREMRANGEBYSCORE'], true)) {
                $writes[] = $line;
                foreach (['block', 'cycle', 'pause', 'score'] as $family) {
                    if ($m[2] === $key($family)) {
                        $operations[] = strtoupper($m[1]) . ':' . $family;
                    }
                }
            }
        }
        $after = $this->keyspace();
        $fixture = self::f12Operations($branch, $lifecycle);
        $errorExpected = ($isDenied && ! ($overlay && str_starts_with($denied, 'EXPIRE:'))) || $isRead || $branch === 'malformed';
        $record = ['int' => PHP_INT_SIZE, 'exception' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(),
            'fixtureOperations' => $fixture, 'operations' => $operations, 'writes' => $writes, 'before' => $before, 'after' => $after,
            'result' => $result, 'evaluations' => $evaluations, 'evals' => $trace->evals, 'commits' => $trace->commits,
            'aclLog' => $this->aclLog($subject), 'clockBounds' => [$firstExpiry, $lastExpiry], 'fallbackChanged' => self::fallbackSnapshot() !== $fallback];
        fwrite(STDERR, "\nF-G4-12 $shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/$branch/$denied/" . ($overlay ? 'overlay' : 'direct') . ' diagnostic: ' . json_encode($record, JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(1, $evaluations, 'A refusal never causes evaluation replay.');
        self::assertFalse($caught instanceof BackendFailureException);
        self::assertSame($fallback, self::fallbackSnapshot());
        self::assertSame($errorExpected, $caught !== null);
        if ($errorExpected || in_array($branch, ['stale', 'absent'], true)) {
            self::assertSame($before, $after, 'Every key, exact DUMP/type/deadline, including Previous and outside controls.');
            self::assertSame([], $writes, 'No temporary write or cleanup is allowed on ACL refusal.');
        }
        if ($caught !== null) {
            $class = $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class;
            self::assertSame($class, $caught::class);
            if ($isDenied) {
                [$command] = explode(':', $denied);
                $step = (int) array_search($denied, $fixture, true) + 1;
                $total = $overlay ? ($lifecycle ? 12 : 9) : count($fixture);
                $message = $overlay ? "NOPERM request commit: the account may not run HSET (plan step 1 of $total)"
                    : "NOPERM hard-block publication: the account may not run $command (plan step $step of $total)";
                self::assertTrue(self::f12RefusalMatches($class, $caught->getMessage(), $class, $command, $step, $total, $overlay));
                self::assertTrue(self::f12RefusalMatches($class, $message, $class, $command, $step, $total, $overlay));
                self::assertFalse(self::f12RefusalMatches(\LogicException::class, $message, $class, $command, $step, $total, $overlay));
                foreach ([str_replace('NOPERM ', 'ERR ', $message), str_replace($overlay ? 'HSET' : $command, 'UNLINK', $message),
                    str_replace("step " . ($overlay ? 1 : $step), 'step 0', $message), str_replace("of $total)", 'of ' . ($total + 1) . ')', $message), str_replace('step ', 'step 0', $message), str_replace('step ' . ($overlay ? 1 : $step), 'step 999999999999999999999999999999999999', $message), $message . ' key=value', $message . "\n"] as $wrong) {
                    self::assertFalse(self::f12RefusalMatches($class, $wrong, $class, $command, $step, $total, $overlay));
                }
                self::assertSame([], $record['aclLog'], 'Preflight never executes the refused command.');
            } elseif ($branch === 'malformed') {
                self::assertStringContainsString('malformed lifecycle evidence', $caught->getMessage());
            } else {
                self::assertMatchesRegularExpression('/\AERR The user executing the script can\'t run this command or subcommand script: [a-f0-9]{40}, on @user_script:[1-9][0-9]*\.\z/', $caught->getMessage());
            }
        } elseif (! in_array($branch, ['stale', 'absent'], true)) {
            $transition = $result instanceof \Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO ? $result : null;
            $cycle = $result instanceof \Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO ? $result->cycle : $result;
            self::assertInstanceOf(\Maatify\RateLimiter\DTO\HardBlockCycleResultDTO::class, $cycle);
            $new = ! in_array($branch, ['no-extension', 'pause-extension', 'cycle-extension', 'republication'], true);
            $count = in_array($branch, ['existing', 'previous', 'retained', 'threshold-high'], true) ? 2 : 1;
            $activated = $new && ! in_array($branch, ['fresh', 'alias', 'previous', 'threshold-high'], true);
            $until = in_array($branch, ['fresh', 'alias', 'threshold-high'], true) ? 0 : ($branch === 'previous' ? $now + 40 : $now + 60);
            self::assertSame(['newCycle' => $new, 'cycleCount' => $count, 'pauseActivated' => $activated, 'pauseUntil' => $until], get_object_vars($cycle));
            if (! $overlay) {
                self::assertSame($fixture, $operations, 'Execution preserves the fixture command order and omits unused writes.');
            }
            if ($lifecycle) {
                self::assertNotNull($transition);
                self::assertTrue($transition->applied);
                self::assertNotNull($transition->postPunishmentReentry);
                self::assertSame($branch === 'republication' ? $oldId : $id, $transition->postPunishmentReentry->id);
                self::assertSame((string) ($now + 12000), self::text($this->admin->execute(['HGET', $key('score'), 'reentryValidUntil'])));
                self::assertSame($before[$key('score')]['expires'], $after[$key('score')]['expires']);
            }
            foreach (['block', 'cycle', 'pause'] as $family) {
                $physical = $key($family);
                if (! isset($after[$physical])) {
                    self::assertSame('pause', $family);
                    self::assertContains($branch, ['fresh', 'alias', 'threshold-high']);
                    continue;
                }
                $extended = in_array('EXPIRE:' . $family, $fixture, true);
                if ($extended) {
                    $seconds = match ($family) {
                        'block' => 600, 'cycle' => 3600, default => $branch === 'previous' ? 7240 : 7260,
                    };
                    self::assertGreaterThanOrEqual((float) $firstExpiry + $seconds * 1000, (float) $after[$physical]['expires']);
                    self::assertLessThanOrEqual((float) $lastExpiry + $seconds * 1000, (float) $after[$physical]['expires']);
                } else {
                    self::assertSame($before[$physical]['expires'], $after[$physical]['expires'], 'Unextended TTL is exactly retained.');
                }
            }
            $inventory = array_keys($before);
            foreach ($fixture as $operation) {
                [, $family] = explode(':', $operation);
                $inventory[] = $key($family);
            }
            $inventory = array_values(array_unique($inventory));
            sort($inventory);
            self::assertSame($inventory, array_keys($after), 'Complete key inventory includes no unauthorized key.');
            $strong = in_array($branch, ['no-extension', 'pause-extension', 'cycle-extension', 'republication'], true);
            self::assertSame($strong ? '3' : '2', self::text($this->admin->execute(['HGET', $key('block'), 'level'])));
            self::assertSame((string) ($now + 600), self::text($this->admin->execute(['HGET', $key('block'), 'expiresAt'])));
            $expectedCycles = match ($branch) {
                'existing', 'threshold-high', 'previous' => [(string) ($now - 1000), (string) $now], 'retained' => [(string) ($now - 1000), (string) $now], default => [(string) $now],
            };
            self::assertSame($expectedCycles, $this->admin->execute(['ZRANGE', $key('cycle'), 0, -1]));
            if ($until !== 0) {
                $expectedPauses = match ($branch) {
                    'previous' => [($now - 1000) . ':' . ($now + 40)], 'retained' => [($now - 1000) . ':' . ($now - 940), "$now:" . ($now + 60)], default => ["$now:" . ($now + 60)],
                };
                self::assertSame($expectedPauses, $this->admin->execute(['ZRANGE', $key('pause'), 0, -1]));
            }
        } else {
            self::assertInstanceOf(\Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO::class, $result);
            self::assertFalse($result->applied);
        }
        foreach ($before as $physical => $entry) {
            if (! in_array($physical, [$key('block'), $key('cycle'), $key('pause'), $key('score')], true)) {
                self::assertSame($entry, $after[$physical] ?? null, 'Previous and outside keys are read-only.');
            }
        }
        self::assertSame($overlay ? 1 : 0, $trace->commits);
        if (! $overlay) {
            self::assertSame(1, $trace->evals, 'A direct call has no retry or extra roundtrip.');
        }
    }

    /**
     * F313-01: every width runs a native-domain boundary. PHP64 additionally runs valid large caller times whose
     * cutoff rounds up/down under Lua's implicit %.14g conversion; those values cannot be PHP32 public inputs.
     * No wide value is cast on PHP32 and no new case is skipped. Existing 350 F12 fixtures remain independent.
     *
     * @return iterable<string, array{string, bool, string, string, bool, bool}>
     */
    public static function f12BoundaryCases(): iterable
    {
        $times = ['native' => '2147000000'];
        if (PHP_INT_SIZE === 8) {
            $times += ['round-up' => '1000000000000080', 'round-down' => '1000000000000040'];
        }
        foreach ($times as $label => $time) {
            foreach (['resp', 'phpredis'] as $shape) {
                foreach ([false, true] as $lifecycle) {
                    foreach (['fresh', 'current', 'previous'] as $history) {
                        foreach ([false, true] as $overlay) {
                            foreach ([false, true] as $denyCycleExpiry) {
                                yield "$label/$shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/$history/" . ($overlay ? 'overlay' : 'direct') . '/' . ($denyCycleExpiry ? 'deny-cycle-expire' : 'allowed')
                                    => [$shape, $lifecycle, $time, $history, $overlay, $denyCycleExpiry];
                            }
                        }
                    }
                }
            }
        }
    }

    /** Exact decimal pruning must preserve the planned cycle and its lifetime, including the inclusive retained boundary. */
    #[DataProvider('f12BoundaryCases')]
    public function testF12CyclePruneBoundaryMatchesTheActualPlan(string $shape, bool $lifecycle, string $time, string $history, bool $overlay, bool $denyCycleExpiry): void
    {
        // The provider admits a value only on a width whose public int domain contains it.
        $now = (int) $time;
        self::assertSame($time, (string) $now);
        $cutoff = $now - 20;
        $currentHistory = $history === 'current';
        $expectedMembers = $history === 'fresh' ? [$time] : [(string) $cutoff, (string) ($cutoff + 1), $time];
        $current = 'f12-boundary-current';
        $previous = 'f12-boundary-previous';
        $key = fn(string $family, string $logical = 'f12-boundary-current'): string => $this->keyOf($family, $logical);
        $this->admin->execute(['SET', self::CONTROL_KEY, 'boundary-outside']);
        if ($history !== 'fresh') {
            $historyKey = $key('cycle', $currentHistory ? $current : $previous);
            foreach ([$cutoff - 1, $cutoff, $cutoff + 1] as $member) {
                $this->admin->execute(['ZADD', $historyKey, (string) $member, (string) $member]);
            }
            $this->admin->execute(['PEXPIRE', $historyKey, 500000]);
        }
        $adminStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        if ($lifecycle) {
            // The score mutation's millisecond API has a smaller time domain than HARD_BLOCK's seconds API.
            // For the large-time fixture, keep its public seed's generation/value/physical TTL and supply valid
            // canonical persisted semantic fields through the independent admin connection, without widening either API.
            $large = strlen($time) > 13;
            $adminStore->mutateGenerationBoundScoreAtMilliseconds($current, null, null, 12000, 5, $large ? '1000000000' : $time . '000');
            if ($large) {
                $this->admin->execute(['HSET', $key('score'), 'updatedAt', $time, 'expiresAt', (string) ($now + 12000)]);
            }
        }
        $subject = 'f12-boundary-' . $shape;
        $this->createUser($subject);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all']);
        if ($denyCycleExpiry) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-expire', '(+expire ~' . $key('block') . ')']);
        }
        $store = new RedisFullCapabilityStore($this->host($shape, $subject), self::NAMESPACE);
        $before = $this->keyspace();
        $first = $this->f11ExpiryDeadline(0);
        $fallback = self::fallbackSnapshot();
        $evaluations = 0;
        $invoke = function () use ($store, $current, $previous, $now, $lifecycle, &$evaluations): \Maatify\RateLimiter\DTO\HardBlockCycleResultDTO|\Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO {
            $evaluations++;
            return $lifecycle
                ? $store->blockWithPunishmentLifecycleTrackingAt($current, $previous, 1, str_repeat('c', 32), 2, 600, 20, 99, 60, 7200, $now)
                : $store->blockWithCycleTracking($current, $previous, 2, 600, $now, 20, 99, 60, 7200);
        };
        $this->markMonitor();
        $result = null;
        $caught = null;
        try {
            $result = $overlay ? $store->transactRequest($invoke) : $invoke();
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $last = $this->f11ExpiryDeadline(0);
        $this->admin->execute(['ECHO', 'f12-boundary-end']);
        $window = $this->drainMonitor('f12-boundary-end');
        $writes = [];
        $pruneArguments = [];
        foreach ($window as $line) {
            if (preg_match('/\[\d+ lua\] "([A-Za-z]+)" "([^"]+)"/', $line, $m) === 1 && in_array(strtoupper($m[1]), [...self::WRITES, 'ZREMRANGEBYSCORE'], true)) {
                $writes[] = $line;
                if (strtoupper($m[1]) === 'ZREMRANGEBYSCORE' && $m[2] === $key('cycle')) {
                    if (preg_match('/"-inf" "([^"]+)"\z/', $line, $argument) !== 1) {
                        self::fail('MONITOR must contain the complete exclusive prune argument.');
                    }
                    $pruneArguments[] = $argument[1];
                }
            }
        }
        $after = $this->keyspace();
        $expectedScores = [];
        foreach ($expectedMembers as $member) {
            array_push($expectedScores, $member, $member);
        }
        $membersAndScores = $this->admin->execute(['ZRANGE', $key('cycle'), 0, -1, 'WITHSCORES']);
        $actualCount = self::text($this->admin->execute(['ZCARD', $key('cycle')]));
        $mustRefuse = $denyCycleExpiry && ! $overlay && ! $currentHistory;
        $step = 4 + count($expectedMembers);
        $total = $step + ($lifecycle ? 1 : 0);
        $expectedMessage = "NOPERM hard-block publication: the account may not run EXPIRE (plan step $step of $total)";
        $record = ['int' => PHP_INT_SIZE, 'time' => $time, 'cutoff' => (string) $cutoff, 'expectedPruneArgument' => '(' . $cutoff,
            'pruneArguments' => $pruneArguments, 'expectedMembersAndScores' => $expectedScores, 'membersAndScores' => $membersAndScores,
            'actualCount' => $actualCount, 'before' => $before, 'after' => $after, 'result' => $result,
            'class' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(), 'expectedMessage' => $mustRefuse ? $expectedMessage : null,
            'writes' => $writes, 'aclLog' => $this->aclLog($subject), 'clockBounds' => [$first, $last], 'evaluations' => $evaluations,
            'fallbackChanged' => self::fallbackSnapshot() !== $fallback];
        $label = "$time/$shape/" . ($lifecycle ? 'lifecycle' : 'cycle') . "/$history/" . ($overlay ? 'overlay' : 'direct') . '/' . ($denyCycleExpiry ? 'deny-cycle-expire' : 'allowed');
        fwrite(STDERR, "\nF313-01 $label diagnostic: " . json_encode($record, JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(1, $evaluations);
        self::assertSame($fallback, self::fallbackSnapshot());
        self::assertSame($mustRefuse, $caught !== null);
        if ($mustRefuse) {
            self::assertNotNull($caught);
            self::assertSame($shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class, $caught::class);
            self::assertSame($expectedMessage, $caught->getMessage());
            self::assertSame($before, $after);
            self::assertSame([], $writes);
            self::assertSame([], $pruneArguments);
            self::assertSame([], $record['aclLog']);
        } else {
            $cycle = $result instanceof \Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO ? $result->cycle : $result;
            self::assertInstanceOf(\Maatify\RateLimiter\DTO\HardBlockCycleResultDTO::class, $cycle);
            self::assertSame(['newCycle' => true, 'cycleCount' => count($expectedMembers), 'pauseActivated' => false, 'pauseUntil' => 0], get_object_vars($cycle));
            self::assertSame($expectedScores, $membersAndScores, 'Exact retained boundary members and scores; cutoff-1 must be pruned, cutoff retained.');
            self::assertSame((string) count($expectedMembers), $actualCount);
            if (! $overlay) {
                self::assertSame(['(' . $cutoff], $pruneArguments, 'Canonical complete decimal, exclusive boundary, no implicit %.14g conversion.');
            }
            self::assertSame('2', self::text($this->admin->execute(['HGET', $key('block'), 'level'])));
            self::assertSame((string) ($now + 600), self::text($this->admin->execute(['HGET', $key('block'), 'expiresAt'])));
            foreach (['block' => 600, 'cycle' => 20] as $family => $seconds) {
                if ($family === 'cycle' && $currentHistory) {
                    self::assertSame($before[$key($family)]['expires'], $after[$key($family)]['expires'], 'A surviving Current member preserves the exact TTL; no cycle EXPIRE permission needed.');
                } else {
                    self::assertGreaterThanOrEqual((float) $first + $seconds * 1000, (float) $after[$key($family)]['expires']);
                    self::assertLessThanOrEqual((float) $last + $seconds * 1000, (float) $after[$key($family)]['expires']);
                }
            }
            if ($lifecycle) {
                self::assertInstanceOf(\Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO::class, $result);
                self::assertTrue($result->applied);
                self::assertNotNull($result->postPunishmentReentry);
                self::assertSame(str_repeat('c', 32), $result->postPunishmentReentry->id);
                self::assertSame($now + 12000, $result->postPunishmentReentry->validUntil);
                self::assertSame((string) ($now + 12000), self::text($this->admin->execute(['HGET', $key('score'), 'reentryValidUntil'])));
                self::assertSame($before[$key('score')]['expires'], $after[$key('score')]['expires']);
            }
            $inventory = array_keys($before);
            array_push($inventory, $key('cycle'), $key('block'));
            $inventory = array_values(array_unique($inventory));
            sort($inventory);
            self::assertSame($inventory, array_keys($after));
        }
        foreach ($before as $physical => $state) {
            if (! in_array($physical, [$key('cycle'), $key('block'), $key('score')], true)) {
                self::assertSame($state, $after[$physical] ?? null, 'Previous/outside state is byte-identical.');
            }
        }
    }

    // ------------------------------------------------------------------ F-G4-13: correlation mutations and rotation

    /** @return array{current: string, bridge: string, previous: bool, alias: bool, known: bool, full: bool} Fixture topology, not observed state. */
    private static function f13Layout(string $mode, string $branch): array
    {
        return [
            'current' => in_array($branch, ['reset', 'range', 'no-prev-reset', 'both-reset'], true) ? 'stale'
                : (in_array($branch, ['retained', 'duplicate', 'zero', 'max', 'overflow', 'malformed', 'current-retained', 'current-duplicate', 'both-retained', 'bridge-reset', 'known-prev-retained', 'no-prev-retained', 'no-prev-duplicate', 'no-prev-full'], true) ? 'active' : 'fresh'),
            'bridge' => in_array($branch, ['both-reset', 'bridge-reset', 'alias-reset'], true) ? 'stale'
                : (in_array($branch, ['bridge-retained', 'both-retained', 'known-bridge', 'known-bridge-old', 'alias-bridge-old'], true) ? 'active' : 'fresh'),
            'previous' => str_contains($mode, 'rotated') && ! str_starts_with($branch, 'no-prev') && $branch !== 'prev-expired',
            'alias' => str_starts_with($branch, 'alias'),
            'known' => in_array($branch, ['known-prev', 'known-prev-retained', 'known-bridge', 'known-bridge-old', 'alias-known', 'alias-known-old', 'alias-bridge-old', 'no-prev-duplicate'], true),
            'full' => in_array($branch, ['full', 'alias-full', 'no-prev-full'], true),
        ];
    }

    /** @return list<string> Fixture-owned operation order and permission positions. */
    private static function f13Operations(string $mode, string $branch): array
    {
        $layout = self::f13Layout($mode, $branch);
        if ($branch === 'overflow' || $branch === 'malformed') {
            return [];
        }
        $watch = str_starts_with($mode, 'watch');
        $pair = static function (string $scope, bool $stale, bool $absolute, bool $string): array {
            $expiry = $absolute ? 'PEXPIREAT' : 'EXPIRE';
            return [...($stale ? ['DEL:' . $scope . '-data'] : []), ($string ? 'SET:' : 'SADD:') . $scope . '-data', "$expiry:$scope-data", 'HSET:' . $scope . '-meta', "$expiry:$scope-meta"];
        };
        $current = $layout['current'] === 'active' ? [($watch ? 'INCR:' : 'SADD:') . 'current-data']
            : $pair('current', $layout['current'] === 'stale', false, $watch);
        if ($mode !== 'rotated') {
            return $current;
        }
        if ($layout['full'] || (! $layout['previous'] && $layout['known'])) {
            return [];
        }
        if (! $layout['previous']) {
            return $current;
        }
        $current = $layout['alias'] ? [] : $current;
        if ($layout['known']) {
            return $current;
        }
        $bridge = $layout['bridge'] === 'active' ? ['SADD:bridge-data'] : $pair('bridge', $layout['bridge'] === 'stale', true, false);
        return [...$current, ...$bridge];
    }

    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function f13Cases(): iterable
    {
        $families = [
            'distinct' => ['fresh', 'reset', 'retained', 'duplicate', 'range'],
            'watch' => ['fresh', 'reset', 'retained', 'range', 'zero', 'max', 'overflow', 'malformed'],
            'watch-rotated' => ['fresh', 'reset', 'retained', 'no-prev-fresh', 'no-prev-reset', 'no-prev-retained', 'zero', 'max', 'overflow', 'malformed'],
            'rotated' => ['fresh', 'reset', 'current-retained', 'current-duplicate', 'bridge-retained', 'both-retained', 'both-reset', 'bridge-reset', 'known-prev', 'known-prev-retained', 'known-bridge', 'known-bridge-old', 'full', 'alias-new', 'alias-reset', 'alias-known', 'alias-known-old', 'alias-bridge-old', 'alias-full', 'prev-short', 'prev-expired', 'no-prev-fresh', 'no-prev-reset', 'no-prev-retained', 'no-prev-duplicate', 'no-prev-full'],
        ];
        foreach (['resp', 'phpredis'] as $shape) {
            foreach ($families as $mode => $branches) {
                foreach ($branches as $branch) {
                    $denials = array_values(array_unique(['allowed', ...self::f13Operations($mode, $branch)]));
                    if (self::f13Operations($mode, $branch) === [] || in_array($branch, ['retained', 'duplicate', 'both-retained', 'zero', 'max'], true)) {
                        $denials[] = 'unused-expiry';
                    }
                    if (self::f13Operations($mode, $branch) === []) {
                        $denials[] = 'unused-all-writes';
                    }
                    // A metadata denial targets the second key of the same DEL, not another plan operation.
                    if ($branch === 'reset'
                        || ($mode === 'rotated' && in_array($branch, ['bridge-reset', 'alias-reset'], true))) {
                        $denials[] = $branch === 'reset' ? 'DEL:current-meta' : 'DEL:bridge-meta';
                    }
                    foreach ($denials as $denied) {
                        yield "$shape/$mode/$branch/$denied/direct" => [$shape, $mode, $branch, $denied, false];
                    }
                }
            }
            foreach ([['rotated', 'no-prev-retained', 'read-smembers'], ['rotated', 'no-prev-fresh', 'unused-smembers'],
                ['watch-rotated', 'fresh', 'unused-current-get'], ['distinct', 'fresh', 'unused-scard'],
                ['rotated', 'fresh', 'read-hget'], ['watch', 'retained', 'read-get'], ['watch', 'overflow', 'INCR:current-data'],
                ['watch-rotated', 'overflow', 'INCR:current-data'], ['watch', 'malformed', 'HSET:current-meta']] as [$mode, $branch, $denied]) {
                yield "$shape/$mode/$branch/$denied/read-control" => [$shape, $mode, $branch, $denied, false];
            }
            foreach (['distinct', 'watch', 'rotated', 'watch-rotated'] as $mode) {
                foreach (['allowed', 'unused-direct-expiry', 'overlay-hset', 'overlay-pexpireat'] as $denied) {
                    yield "$shape/$mode/fresh/$denied/overlay" => [$shape, $mode, 'fresh', $denied, true];
                }
            }
        }
    }

    /** Native direct contract, or the full bounded final-COMMIT contract without depending on unordered key iteration. */
    private static function f13RefusalMatches(string $expectedClass, string $class, string $message, string $command, int $step, int $total, bool $overlay): bool
    {
        if ($class !== $expectedClass) {
            return false;
        }
        if (! $overlay) {
            return $message === "NOPERM correlation mutation: the account may not run $command (plan step $step of $total)";
        }
        return preg_match('/\ANOPERM request commit: the account may not run ' . $command . ' \(plan step ([1-9][0-9]*) of ' . $total . '\)\z/', $message, $m) === 1
            && self::f11CompareDecimal($m[1], (string) $total) <= 0;
    }

    /**
     * Seed a valid pair through the public API before any ACL restriction.
     *
     * @param list<string> $members
     */
    private function f13Seed(RedisFullCapabilityStore $store, bool $watch, string $logical, int $time, int $duration, array $members): void
    {
        if ($watch) {
            $store->incrementWatchFlagAt($logical, $duration, $time);
        } else {
            foreach ($members as $member) {
                $store->addDistinctAt($logical, $member, $duration, $time);
            }
        }
    }

    #[DataProvider('f13Cases')]
    public function testF13CorrelationMutationPreflightsItsWholeActualPlan(string $shape, string $mode, string $branch, string $denied, bool $overlay): void
    {
        $layout = self::f13Layout($mode, $branch);
        $watch = str_starts_with($mode, 'watch');
        $now = $branch === 'range' ? 1061 : 1000;
        $ttl = $branch === 'range' && PHP_INT_SIZE === 8 ? PHP_INT_MAX : 60;
        $current = 'f13-current';
        $previous = $layout['alias'] ? $current : 'f13-previous';
        $bridge = 'f13-bridge';
        $dataFamily = $watch ? 'watch' : 'distinct';
        $key = fn(string $scope, bool $meta = false): string => $this->keyOf($dataFamily . ($meta ? '-meta' : ''), match ($scope) {
            'current' => $current, 'bridge' => $bridge, default => $previous,
        });
        $adminStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        $this->admin->execute(['SET', self::CONTROL_KEY, 'f13-outside']);
        $adminStore->addDistinctAt('f13-outside', 'outside-member', 900, 1000);
        $currentMembers = in_array($branch, ['duplicate', 'current-duplicate', 'known-prev-retained', 'no-prev-duplicate'], true) ? ['new-current']
            : ($branch === 'no-prev-full' ? ['old-current', 'other-current'] : ['old-current']);
        $previousMembers = in_array($branch, ['known-prev', 'known-prev-retained', 'alias-known-old'], true) ? ['new-previous']
            : ($branch === 'alias-known' ? ['new-current'] : ($layout['full'] ? ['old-previous', 'other-previous'] : ['old-previous']));
        $bridgeMembers = in_array($branch, ['known-bridge-old', 'alias-bridge-old'], true) ? ['new-previous'] : ($branch === 'known-bridge' ? ['new-current'] : ['old-bridge']);
        $previousTtl = $branch === 'prev-short' ? 30 : 300;
        if ($layout['previous'] || $branch === 'prev-expired') {
            $this->f13Seed($adminStore, $watch, $previous, $branch === 'prev-expired' ? 699 : 1000, $previousTtl, $previousMembers);
        }
        if (! $layout['alias'] && $layout['current'] !== 'fresh') {
            $this->f13Seed($adminStore, $watch, $current, $layout['current'] === 'stale' ? ($branch === 'range' ? 1000 : 939) : 1000, 60, $currentMembers);
        }
        if ($mode === 'rotated' && $layout['bridge'] !== 'fresh') {
            $this->f13Seed($adminStore, $watch, $bridge, $layout['bridge'] === 'stale' ? 939 : 1000, 60, $bridgeMembers);
        }
        $oldCount = 1;
        if ($branch === 'zero') {
            $oldCount = 0;
            $this->admin->execute(['SET', $key('current'), '0', 'KEEPTTL']);
        }
        if ($branch === 'max' || $branch === 'overflow') {
            $oldCount = PHP_INT_MAX - ($branch === 'max' ? 1 : 0) - ($mode === 'watch-rotated' ? 1 : 0);
            $this->admin->execute(['SET', $key('current'), (string) $oldCount, 'KEEPTTL']);
        }
        if ($branch === 'malformed') {
            $this->admin->execute(['HSET', $key('current', true), 'expiresAt', 'not-a-time']);
        }
        $operations = self::f13Operations($mode, $branch);
        $subject = 'f13-' . $shape;
        $this->createUser($subject);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all']);
        $isRead = str_starts_with($denied, 'read-');
        $delMetadata = str_starts_with($denied, 'DEL:') && str_ends_with($denied, '-meta');
        $selectorChecks = [];
        if ($isRead) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . substr($denied, 5)]);
        } elseif ($denied === 'unused-smembers' || $denied === 'unused-scard') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . substr($denied, 7)]);
        } elseif ($denied === 'unused-current-get') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-get', '(+get ~' . $key('previous') . ')']);
        } elseif ($denied === 'unused-direct-expiry') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-expire']);
        } elseif ($denied === 'unused-all-writes') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-@write']);
        } elseif (str_starts_with($denied, 'unused-')) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-expire', '-pexpireat']);
        } elseif ($denied === 'overlay-pexpireat') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-pexpireat']);
        } elseif ($denied === 'overlay-hset') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-hset']);
        } elseif (str_contains($denied, ':')) {
            [$command, $target] = explode(':', $denied);
            $allowed = [];
            foreach (['current', 'bridge', 'previous'] as $scope) {
                foreach ([false, true] as $meta) {
                    if ($scope . ($meta ? '-meta' : '-data') !== $target) {
                        $allowed[] = '~' . $key($scope, $meta);
                    }
                }
            }
            // One selector must authorize every key of a DEL pair; exclude the denied key even under Current=Previous alias.
            [$scope, $part] = explode('-', $target);
            $forbidden = '~' . $key($scope, $part === 'meta');
            $allowed = array_values(array_diff(array_unique($allowed), [$forbidden]));
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . strtolower($command), '(+' . strtolower($command) . ' ' . implode(' ', $allowed) . ')']);
            if ($delMetadata) {
                // The actual two-key DEL must be refused even though its first key is independently allowed.
                foreach ([[$key($scope)], [$key($scope, true)], [$key($scope), $key($scope, true)]] as $keys) {
                    try {
                        $selectorChecks[] = $this->admin->execute(['ACL', 'DRYRUN', $subject, 'DEL', ...$keys]);
                    } catch (\Maatify\RateLimiter\Exception\RateLimiterException $error) {
                        $selectorChecks[] = $error->getMessage();
                    }
                }
                self::assertSame('OK', $selectorChecks[0]);
                foreach (array_slice($selectorChecks, 1) as $refused) {
                    self::assertSame("This user has no permissions to access the '" . $key($scope, true) . "' key", $refused);
                }
            }
        }
        $trace = new class ($this->host($shape, $subject)) implements RedisCommandExecutorInterface {
            public int $evals = 0;
            public int $commits = 0;
            public mixed $lastReply = null;
            public function __construct(private readonly RedisCommandExecutorInterface $inner) {}
            public function execute(array $command): mixed
            {
                if (strtoupper((string) $command[0]) === 'EVAL') {
                    $this->evals++;
                }
                if (OverlayWire::isScript($command, \Maatify\RateLimiter\Repository\Redis\RedisRequestOverlay::commitScript())) {
                    $this->commits++;
                }
                $this->lastReply = $this->inner->execute($command);
                return $this->lastReply;
            }
        };
        $store = new RedisFullCapabilityStore($trace, self::NAMESPACE);
        $cap = $layout['full'] ? 2 : 5;
        $evaluations = 0;
        $invoke = function () use ($store, $mode, $current, $previous, $bridge, $ttl, $now, $cap, &$evaluations): int|\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO {
            $evaluations++;
            return match ($mode) {
                'distinct' => $store->addDistinctAt($current, 'new-current', $ttl, $now),
                'watch' => $store->incrementWatchFlagAt($current, $ttl, $now),
                'watch-rotated' => $store->incrementWatchFlagAcrossRotationAt($current, $previous, $ttl, $now),
                default => $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds($current, $bridge, $previous, 'new-current', 'new-previous', $ttl, $cap, $now . '000'),
            };
        };
        $before = $this->keyspace();
        $first = $this->f11ExpiryDeadline(0);
        $fallback = self::fallbackSnapshot();
        $this->markMonitor();
        $result = null;
        $caught = null;
        try {
            $result = $overlay ? $store->transactRequest($invoke) : $invoke();
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $last = $this->f11ExpiryDeadline(0);
        $this->admin->execute(['ECHO', 'f13-end']);
        $window = $this->drainMonitor('f13-end');
        $writes = [];
        $actualOperations = [];
        foreach ($window as $line) {
            if (preg_match('/\[\d+ lua\] "([A-Za-z]+)" "([^"]+)"/', $line, $m) === 1 && in_array(strtoupper($m[1]), [...self::WRITES, 'INCR'], true)) {
                $writes[] = $line;
                $tag = 'foreign';
                foreach (['current', 'bridge'] as $scope) {
                    foreach ([false, true] as $meta) {
                        if ($m[2] === $key($scope, $meta)) {
                            $tag = $scope . ($meta ? '-meta' : '-data');
                        }
                    }
                }
                $actualOperations[] = strtoupper($m[1]) . ':' . $tag;
            }
        }
        $after = $this->keyspace();
        $rangeError = $branch === 'range' && PHP_INT_SIZE === 8;
        $explicitError = $rangeError || in_array($branch, ['malformed', 'overflow'], true);
        $aclRefusal = ! $explicitError && (str_contains($denied, ':') || in_array($denied, ['overlay-hset', 'overlay-pexpireat'], true));
        $expectError = $explicitError || $aclRefusal || $isRead;
        $expectedClass = $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class;
        $command = $overlay ? ($denied === 'overlay-pexpireat' ? 'PEXPIREAT' : 'HSET') : explode(':', $denied)[0];
        $deniedOperation = $delMetadata ? str_replace('-meta', '-data', $denied) : $denied;
        $step = (int) array_search($deniedOperation, $operations, true) + 1;
        $total = $overlay ? ($mode === 'rotated' ? 12 : 6) : count($operations);
        $reference = $overlay ? "NOPERM request commit: the account may not run $command (plan step 1 of $total)"
            : "NOPERM correlation mutation: the account may not run $command (plan step $step of $total)";
        $negativeControls = [];
        if ($aclRefusal) {
            $match = static fn(string $class, string $message): bool => self::f13RefusalMatches($expectedClass, $class, $message, $command, $step, $total, $overlay);
            $negativeControls[] = $match($expectedClass, $reference);
            $negativeControls[] = ! $match(\LogicException::class, $reference);
            foreach ([str_replace('NOPERM ', 'ERR ', $reference), str_replace($command, 'UNLINK', $reference), str_replace($overlay ? 'request commit' : 'correlation mutation', 'wrong-scope', $reference),
                str_replace('step ', 'step 0', $reference), str_replace('step ' . ($overlay ? 1 : $step), 'step 0', $reference),
                str_replace("of $total)", 'of ' . ($total + 1) . ')', $reference), str_replace('step ' . ($overlay ? 1 : $step), 'step 99999999999999999999999999999999', $reference), $reference . ' key=value', $reference . "\n"] as $wrong) {
                $negativeControls[] = ! $match($expectedClass, $wrong);
            }
        }
        $record = ['int' => PHP_INT_SIZE, 'callerTime' => (string) $now, 'requestedTtl' => (string) $ttl, 'layout' => $layout, 'operations' => $operations, 'actualOperations' => $actualOperations, 'writes' => $writes,
            'class' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(), 'expectedRefusal' => $aclRefusal ? $reference : null,
            'negativeControls' => $negativeControls, 'result' => $result, 'before' => $before, 'after' => $after,
            'clockBounds' => [$first, $last], 'aclLog' => $this->aclLog($subject), 'evaluations' => $evaluations, 'evals' => $trace->evals,
            'commits' => $trace->commits, 'wireReplyType' => get_debug_type($trace->lastReply), 'fallbackChanged' => self::fallbackSnapshot() !== $fallback];
        if ($delMetadata) {
            $record['selectorChecks'] = $selectorChecks;
            $record['deniedOperation'] = $deniedOperation;
        }
        fwrite(STDERR, "\nF-G4-13 $shape/$mode/$branch/$denied/" . ($overlay ? 'overlay' : 'direct') . ' diagnostic: ' . json_encode($record, JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(1, $evaluations);
        self::assertSame($fallback, self::fallbackSnapshot());
        self::assertSame($expectError, $caught !== null);
        if ($caught !== null) {
            self::assertSame($expectedClass, $caught::class);
            self::assertSame($before, $after, 'Full exact type/DUMP/PEXPIRETIME snapshot, including every Current/Bridge/Previous/outside key.');
            self::assertSame([], $writes, 'No temporary mutation or cleanup write at refusal.');
            if ($aclRefusal) {
                self::assertTrue(self::f13RefusalMatches($expectedClass, $caught::class, $caught->getMessage(), $command, $step, $total, $overlay));
                self::assertSame(array_fill(0, count($negativeControls), true), $negativeControls);
                self::assertSame([], $record['aclLog']);
            } elseif ($isRead) {
                self::assertMatchesRegularExpression('/\AERR The user executing the script can\'t run this command or subcommand script: [a-f0-9]{40}, on @user_script:[1-9][0-9]*\.\z/', $caught->getMessage());
            } else {
                self::assertSame($rangeError ? 'correlation TTL exceeds Redis backend expiry representability' : ($branch === 'overflow' ? 'watch count overflow' : ($mode === 'watch' ? 'malformed watch metadata' : 'malformed current watch state')), $caught->getMessage());
            }
        } else {
            if (! $overlay) {
                self::assertSame($operations, $actualOperations, 'Actual ordered writes equal the independent fixture plan.');
                $expectedWireType = $mode === 'rotated' ? 'array' : ($mode === 'distinct' || ($mode === 'watch' && $layout['current'] !== 'active') ? 'int' : 'string');
                self::assertSame($expectedWireType, get_debug_type($trace->lastReply), 'Fresh integer replies and retained exact decimal bulk replies keep their wire representation.');
            }
            if ($watch) {
                $next = $layout['current'] === 'active' ? $oldCount + 1 : 1;
                $expected = $branch === 'max' ? PHP_INT_MAX : $next + ($layout['previous'] ? 1 : 0);
                self::assertSame($expected, $result);
                self::assertSame((string) $next, self::text($this->admin->execute(['GET', $key('current')])));
            } else {
                if ($mode === 'distinct') {
                    $expectedMembers = $layout['current'] === 'active' ? array_values(array_unique([...$currentMembers, 'new-current'])) : ['new-current'];
                    self::assertSame(count($expectedMembers), $result);
                } else {
                    $members = $layout['previous'] ? $previousMembers : ($layout['current'] === 'active' ? $currentMembers : []);
                    sort($members);
                    if ($layout['previous'] && $layout['bridge'] === 'active') {
                        sort($bridgeMembers);
                        array_push($members, ...$bridgeMembers);
                    }
                    $added = ! $layout['known'] && ! $layout['full'];
                    if ($added) {
                        $members[] = 'new-current';
                    }
                    if (! $layout['previous']) {
                        sort($members);
                    }
                    self::assertInstanceOf(\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO::class, $result);
                    self::assertSame(['count' => count($members), 'accepted' => $layout['known'] || $added, 'added' => $added,
                        'members' => $members, 'expiresAt' => $layout['previous'] ? 1000 + $previousTtl : $now + 60], get_object_vars($result));
                }
            }
            $inventory = array_keys($before);
            foreach (['current', 'bridge'] as $scope) {
                $mutated = in_array(($watch ? 'SET:' : 'SADD:') . $scope . '-data', $operations, true) || in_array('INCR:' . $scope . '-data', $operations, true);
                if (! $mutated) {
                    continue;
                }
                foreach ([false, true] as $meta) {
                    $physical = $key($scope, $meta);
                    $inventory[] = $physical;
                    self::assertArrayHasKey($physical, $after);
                    $fresh = in_array('HSET:' . $scope . '-meta', $operations, true);
                    if (! $fresh) {
                        self::assertSame($before[$physical]['expires'], $after[$physical]['expires']);
                    } else {
                        $seconds = $scope === 'bridge' ? min(60, $previousTtl) : 60;
                        $lower = (float) $first + $seconds * 1000;
                        $upper = (float) $last + $seconds * 1000;
                        if ($scope === 'bridge') {
                            // Previous was seeded before the observation interval; its exact physical deadline can win.
                            $lower = min($lower, (float) $before[$key('previous')]['expires'], (float) $before[$key('previous', true)]['expires']);
                            $upper = min($upper, (float) $before[$key('previous')]['expires'], (float) $before[$key('previous', true)]['expires']);
                        }
                        self::assertGreaterThanOrEqual($lower, (float) $after[$physical]['expires']);
                        self::assertLessThanOrEqual($upper, (float) $after[$physical]['expires']);
                    }
                }
                $expectedExpiry = $scope === 'bridge' ? ($layout['bridge'] === 'active' ? 1060 : 1000 + $previousTtl) : $now + 60;
                self::assertSame((string) $expectedExpiry, self::text($this->admin->execute(['HGET', $key($scope, true), 'expiresAt'])));
                if (! $watch) {
                    $oldMembers = $scope === 'bridge' ? ($layout['bridge'] === 'active' ? $bridgeMembers : []) : ($layout['current'] === 'active' ? $currentMembers : []);
                    $expectedPhysical = array_values(array_unique([...$oldMembers, 'new-current']));
                    sort($expectedPhysical);
                    $physicalMembers = $this->admin->execute(['SMEMBERS', $key($scope)]);
                    self::assertIsArray($physicalMembers);
                    sort($physicalMembers);
                    self::assertSame($expectedPhysical, $physicalMembers);
                }
                if ($scope === 'bridge' && in_array('PEXPIREAT:bridge-data', $operations, true)) {
                    self::assertSame($after[$key('bridge')]['expires'], $after[$key('bridge', true)]['expires']);
                    foreach ([false, true] as $meta) {
                        self::assertLessThanOrEqual(0, self::f11CompareDecimal($after[$key('bridge')]['expires'], $before[$key('previous', $meta)]['expires']));
                    }
                }
            }
            $inventory = array_values(array_unique($inventory));
            sort($inventory);
            self::assertSame($inventory, array_keys($after), 'No unapproved physical key, with no exclusions.');
        }
        foreach ($before as $physical => $state) {
            $touched = [];
            foreach ($operations as $operation) {
                [, $tag] = explode(':', $operation);
                [$scope, $part] = explode('-', $tag);
                $touched[] = $key($scope, $part === 'meta');
                if (str_starts_with($operation, 'DEL:')) {
                    $touched[] = $key($scope, true);
                }
            }
            if (! in_array($physical, $touched, true)) {
                self::assertSame($state, $after[$physical] ?? null, 'Previous/outside/unmutated pairs are byte-identical.');
            }
        }
        self::assertSame($overlay ? 1 : 0, $trace->commits);
        if (! $overlay) {
            self::assertSame(1, $trace->evals);
        }
    }

    // ------------------------------------------------------------------ F-G4-14: identical WATCH identity

    /** @return iterable<string, array{string, string, string, string, bool}> Independent one-generation fixtures. */
    public static function f14Cases(): iterable
    {
        foreach (['resp', 'phpredis'] as $shape) {
            foreach (['caller', 'clock'] as $entry) {
                foreach (['fresh', 'active', 'zero', 'stale', 'physical-expired', 'max-minus-one', 'overflow', 'corrupt', 'invalid-ttl', 'invalid-time', 'distinct-numeric'] as $state) {
                    yield "$shape/$entry/$state/allowed" => [$shape, $entry, $state, 'allowed', false];
                }
            }
            foreach ([['fresh', 'SET:data'], ['fresh', 'EXPIRE:data'], ['fresh', 'HSET:meta'], ['fresh', 'EXPIRE:meta'],
                ['stale', 'DEL:data'], ['stale', 'DEL:meta'], ['active', 'INCR:data'], ['active', 'GET:data'],
                ['active', 'HGET:meta'], ['fresh', 'read-exists'], ['fresh', 'unused-get'], ['active', 'unused-expiry']] as [$state, $denied]) {
                yield "$shape/caller/$state/$denied" => [$shape, 'caller', $state, $denied, false];
            }
            yield "$shape/caller/active/allowed/overlay" => [$shape, 'caller', 'active', 'allowed', true];
            foreach (['allowed', 'overlay-hset', 'overlay-pexpireat'] as $denied) {
                yield "$shape/caller/fresh/$denied/overlay" => [$shape, 'caller', 'fresh', $denied, true];
            }
        }
    }

    /** @return list<string> One fixture-owned logical WATCH write sequence, after required validation/reads. */
    private static function f14ExpectedLogicalOperations(string $state): array
    {
        return match ($state) {
            'active', 'zero', 'max-minus-one', 'distinct-numeric' => ['INCR:data'],
            'fresh', 'physical-expired' => ['SET:data', 'EXPIRE:data', 'HSET:meta', 'EXPIRE:meta'],
            'stale' => ['DEL:data', 'SET:data', 'EXPIRE:data', 'HSET:meta', 'EXPIRE:meta'],
            'overflow', 'corrupt', 'invalid-ttl', 'invalid-time' => [],
            default => throw new \LogicException('Unknown F14 fixture state.'),
        };
    }

    /**
     * Compare one public alias mutation with ordinary WATCH on the exact restored pre-state.
     * The expected count/operation order is fixture-owned; the ordinary probe additionally checks
     * native provenance, wire type, Host clock reads and command count, including held saves.
     */
    #[DataProvider('f14Cases')]
    public function testF14IdenticalWatchKeysAreOneOrdinaryGeneration(string $shape, string $entry, string $state, string $denied, bool $overlay): void
    {
        $current = $state === 'distinct-numeric' ? '01' : 'f14-same';
        $previous = $state === 'distinct-numeric' ? '1' : $current;
        $data = $this->keyOf('watch', $current);
        $meta = $this->keyOf('watch-meta', $current);
        $adminStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        $this->admin->execute(['SET', self::CONTROL_KEY, 'f14-outside']);
        $seeded = ! in_array($state, ['fresh', 'invalid-ttl', 'invalid-time'], true);
        if ($seeded) {
            $adminStore->incrementWatchFlagAt($current, 60, $state === 'stale' ? 939 : 1000);
        }
        if ($state === 'distinct-numeric') {
            $adminStore->incrementWatchFlagAt($previous, 60, 1000);
        }
        $old = $state === 'zero' ? 0 : ($state === 'max-minus-one' ? PHP_INT_MAX - 1 : ($state === 'overflow' ? PHP_INT_MAX : 1));
        if (in_array($state, ['zero', 'max-minus-one', 'overflow'], true)) {
            $this->admin->execute(['SET', $data, (string) $old, 'KEEPTTL']);
        }
        if ($state === 'corrupt') {
            $this->admin->execute(['HSET', $meta, 'expiresAt', 'not-a-time']);
        }
        if ($state === 'physical-expired') {
            $this->admin->execute(['PEXPIREAT', $data, '1']);
            $this->admin->execute(['PEXPIREAT', $meta, '1']);
        }
        $before = $this->keyspace();
        $subject = 'f14-' . $shape;
        $this->createUser($subject);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all']);
        $selectorChecks = [];
        if (str_contains($denied, ':')) {
            [$command, $target] = explode(':', $denied);
            $permitted = $target === 'meta' ? $data : $meta;
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . strtolower($command), '(+' . strtolower($command) . ' ~' . $permitted . ')']);
            if ($denied === 'DEL:meta') {
                foreach ([[$data], [$meta], [$data, $meta]] as $keys) {
                    $selectorChecks[] = $this->admin->execute(['ACL', 'DRYRUN', $subject, 'DEL', ...$keys]);
                }
                self::assertSame(['OK', "This user has no permissions to access the '$meta' key", "This user has no permissions to access the '$meta' key"], $selectorChecks);
            }
        } elseif ($denied === 'read-exists') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-exists']);
        } elseif ($denied === 'unused-get') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-get']);
        } elseif ($denied === 'unused-expiry') {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-expire', '-pexpireat']);
        } elseif (str_starts_with($denied, 'overlay-')) {
            $this->admin->execute(['ACL', 'SETUSER', $subject, '-' . substr($denied, 8)]);
        }
        $clock = new class extends FixedClock {
            public int $reads = 0;
            public function now(): \DateTimeImmutable
            {
                $this->reads++;
                return parent::now();
            }
        };
        $now = $state === 'invalid-time' ? -1 : 1001;
        $clock->setNow(new \DateTimeImmutable('@' . $now));
        $trace = new class ($this->host($shape, $subject)) implements RedisCommandExecutorInterface {
            public int $commands = 0;
            public int $evals = 0;
            public int $commits = 0;
            public mixed $reply = null;
            public function __construct(private readonly RedisCommandExecutorInterface $inner) {}
            public function execute(array $command): mixed
            {
                $this->commands++;
                if ($command[0] === 'EVAL') {
                    $this->evals++;
                }
                if (OverlayWire::isScript($command, \Maatify\RateLimiter\Repository\Redis\RedisRequestOverlay::commitScript())) {
                    $this->commits++;
                }
                return $this->reply = $this->inner->execute($command);
            }
        };
        $store = new RedisFullCapabilityStore($trace, self::NAMESPACE, $clock);
        $ttl = $state === 'invalid-ttl' ? 0 : 60;
        $run = function (bool $alias) use ($store, $current, $previous, $entry, $ttl, $now, $overlay, $clock, $trace, $subject, $data): array {
            $clock->reads = $trace->commands = $trace->evals = $trace->commits = 0;
            $trace->reply = null;
            $evaluations = 0;
            $heldSnapshot = null;
            $invoke = function () use ($store, $alias, $current, $previous, $entry, $ttl, $now, $overlay, &$heldSnapshot, &$evaluations): int {
                $evaluations++;
                $value = $alias
                    ? ($entry === 'caller' ? $store->incrementWatchFlagAcrossRotationAt($current, $previous, $ttl, $now) : $store->incrementWatchFlagAcrossRotation($current, $previous, $ttl))
                    : ($entry === 'caller' ? $store->incrementWatchFlagAt($current, $ttl, $now) : $store->incrementWatchFlag($current, $ttl));
                if ($overlay) {
                    $heldSnapshot = $this->keyspace();
                }
                return $value;
            };
            $first = $this->f11ExpiryDeadline(0);
            $fallback = self::fallbackSnapshot();
            $this->admin->execute(['ACL', 'LOG', 'RESET']);
            $this->markMonitor();
            $result = null;
            $caught = null;
            try {
                $result = $overlay ? $store->transactRequest($invoke) : $invoke();
            } catch (\Throwable $error) {
                $caught = $error;
            }
            $last = $this->f11ExpiryDeadline(0);
            $this->admin->execute(['ECHO', 'f14-end']);
            $window = $this->drainMonitor('f14-end');
            $writes = [];
            foreach ($window as $line) {
                if (preg_match('/\[\d+ lua\] "([A-Za-z]+)"/', $line, $m) === 1 && in_array(strtoupper($m[1]), [...self::WRITES, 'INCR'], true)) {
                    $writes[] = $line;
                }
            }
            return ['stored' => $this->admin->execute(['GET', $data]), 'heldSnapshot' => $heldSnapshot, 'result' => $result, 'class' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(),
                'wireType' => get_debug_type($trace->reply), 'commands' => $trace->commands, 'evals' => $trace->evals, 'commits' => $trace->commits,
                'clockReads' => $clock->reads, 'evaluations' => $evaluations, 'fallbackChanged' => self::fallbackSnapshot() !== $fallback,
                'writes' => $writes, 'after' => $this->keyspace(), 'bounds' => [$first, $last], 'acl' => $this->aclLog($subject)];
        };
        $ordinary = $run(false);
        // Restore exactly the external snapshot, including absolute expiries, before the alias probe.
        $this->admin->execute(['FLUSHDB']);
        foreach ($before as $key => $snapshot) {
            $dump = hex2bin($snapshot['dump']);
            self::assertNotFalse($dump);
            $this->admin->execute(['RESTORE', $key, '0', $dump]);
            if ($snapshot['expires'] !== '-1') {
                $this->admin->execute(['PEXPIREAT', $key, $snapshot['expires']]);
            }
        }
        self::assertSame($before, $this->keyspace());
        $actual = $run(true);
        $directPlanRefusal = ! $overlay && str_contains($denied, ':') && ! str_starts_with($denied, 'GET:') && ! str_starts_with($denied, 'HGET:');
        $overlayPlanRefusal = $overlay && str_starts_with($denied, 'overlay-');
        $planRefusal = $directPlanRefusal || $overlayPlanRefusal;
        $nativeClass = $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class;
        $ops = self::f14ExpectedLogicalOperations($state);
        $step = 1;
        $total = $overlay ? ($state === 'active' ? 3 : 6) : count($ops);
        $command = $overlay ? ($denied === 'overlay-hset' ? 'HSET' : 'PEXPIREAT') : explode(':', $denied)[0];
        if ($directPlanRefusal) {
            $op = $denied === 'DEL:meta' ? 'DEL:data' : $denied;
            self::assertContains($op, $ops, 'A denied direct operation must exist in the independent fixture plan.');
            $position = array_search($op, $ops, true);
            self::assertNotFalse($position);
            $step = $position + 1;
        }
        $reference = 'NOPERM ' . ($overlay ? 'request commit' : 'correlation mutation') . ': the account may not run ' . $command . " (plan step $step of $total)";
        $negative = [];
        if ($planRefusal) {
            $match = static fn(string $class, string $message): bool => self::f13RefusalMatches($nativeClass, $class, $message, $command, $step, $total, $overlay);
            $negative[] = $match($nativeClass, $reference);
            $negative[] = ! $match(\LogicException::class, $reference);
            foreach ([str_replace('NOPERM ', 'ERR ', $reference), str_replace($command, 'UNLINK', $reference), str_replace($overlay ? 'request commit' : 'correlation mutation', 'wrong-scope', $reference),
                str_replace('step ', 'step 0', $reference), str_replace('step ' . $step, 'step 0', $reference),
                str_replace("of $total)", 'of ' . ($total + 1) . ')', $reference), str_replace('step ' . $step, 'step 99999999999999999999999999999999', $reference), $reference . ' key=value', $reference . "\n"] as $wrong) {
                $negative[] = ! $match($nativeClass, $wrong);
            }
        }
        $overlayPositionControls = [];
        if ($overlayPlanRefusal) {
            // Synthetic predicate controls: two legal positions need not equal across independent saves.
            foreach ([1, $total] as $position) {
                $valid = "NOPERM request commit: the account may not run $command (plan step $position of $total)";
                $overlayPositionControls[] = self::f13RefusalMatches($nativeClass, $nativeClass, $valid, $command, 1, $total, true);
            }
        }
        $expectationPhase = $ops === [] ? 'validation-rejection-no-mutation-plan'
            : ($overlay ? 'held-logical-writes-not-commit-plan'
                : (in_array($denied, ['GET:data', 'HGET:meta', 'read-exists'], true) ? 'hypothetical-after-required-reads' : 'direct-plan-after-required-validation-and-reads'));
        $record = ['logicalOperationExpectation' => ['scope' => $overlay ? 'held-WATCH' : 'direct-WATCH', 'phase' => $expectationPhase, 'operations' => $ops],
            'commitExpectation' => $overlay ? ['total' => $total, 'deniedCommand' => $overlayPlanRefusal ? $command : null, 'positionContract' => 'independent-bounded-position-not-key-order'] : null,
            'overlayPositionControls' => $overlayPositionControls, 'expectedRefusal' => $planRefusal ? $reference : null, 'negativeControls' => $negative, 'int' => PHP_INT_SIZE, 'entry' => $entry, 'state' => $state, 'denied' => $denied, 'overlay' => $overlay,
            'before' => $before, 'ordinary' => $ordinary, 'alias' => $actual, 'selectorChecks' => $selectorChecks];
        fwrite(STDERR, "\nF-G4-14 $shape/$entry/$state/$denied/" . ($overlay ? 'overlay' : 'direct') . ' diagnostic: ' . json_encode($record, JSON_THROW_ON_ERROR) . "\n");
        foreach ([$ordinary, $actual] as $r) {
            self::assertSame(1, $r['evaluations']);
            self::assertFalse($r['fallbackChanged']);
            self::assertSame($entry === 'caller' ? 0 : 1, $r['clockReads']);
            self::assertSame($overlay ? 1 : 0, $r['commits']);
            if ($overlay) {
                self::assertSame($before, $r['heldSnapshot'], 'The operation changes only held state before COMMIT.');
            }
            if ($overlay && ! $overlayPlanRefusal) {
                self::assertCount($total, $r['writes'], 'Successful COMMIT write count equals its separate fixture expectation.');
            }
            if (! $overlay) {
                self::assertSame(in_array($state, ['invalid-ttl', 'invalid-time'], true) ? 0 : 1, $r['evals']);
            }
        }
        if (! $overlay && $actual['class'] === null) {
            $expectedCommands = array_map(static fn(string $operation): string => explode(':', $operation)[0], $ops);
            foreach ([$ordinary, $actual] as $r) {
                $commands = [];
                foreach ($r['writes'] as $line) {
                    if (preg_match('/\\[\\d+ lua\\] "([A-Za-z]+)"/', $line, $m) !== 1) {
                        self::fail('A recorded Lua write must identify its command.');
                    }
                    $commands[] = strtoupper($m[1]);
                }
                self::assertSame($expectedCommands, $commands, 'Actual commands equal the single fixture-owned logical operation sequence.');
            }
        }
        if ($state === 'distinct-numeric') {
            self::assertNull($actual['class']);
            self::assertSame(3, $actual['result']);
            self::assertSame('2', self::text($this->admin->execute(['GET', $data])));
            foreach ([$this->keyOf('watch', $previous), $this->keyOf('watch-meta', $previous)] as $key) {
                self::assertSame($before[$key], $actual['after'][$key]);
            }
            self::assertSame(array_keys($before), array_keys($actual['after']), 'No extra key in the distinct-key control.');
            self::assertSame($before[$data]['expires'], $actual['after'][$data]['expires']);
            foreach ($before as $key => $snapshot) {
                if ($key !== $data) {
                    self::assertSame($snapshot, $actual['after'][$key], 'Previous, metadata and outside snapshots stay exact.');
                }
            }
            return;
        }
        self::assertCount(count($ordinary['writes']), $actual['writes'], 'One alias mutation issues the same number of actual Lua writes as ordinary WATCH.');
        foreach (['result', 'class', 'wireType', 'commands', 'evals', 'commits'] as $field) {
            self::assertSame($ordinary[$field], $actual[$field], $field . ' must equal one ordinary WATCH operation.');
        }
        if (! $overlayPlanRefusal) {
            self::assertSame($ordinary['message'], $actual['message'], 'Direct denials and read errors retain exact ordinary provenance.');
        }
        if ($planRefusal) {
            foreach ([$ordinary, $actual] as $r) {
                self::assertTrue(self::f13RefusalMatches($nativeClass, (string) $r['class'], (string) $r['message'], $command, $step, $total, $overlay));
                self::assertSame([], $r['acl']);
                self::assertSame($before, $r['after']);
                self::assertSame([], $r['writes']);
            }
            self::assertSame(array_fill(0, 11, true), $negative);
            if ($overlayPlanRefusal) {
                self::assertSame([true, true], $overlayPositionControls);
            }
        }
        $error = in_array($state, ['overflow', 'corrupt', 'invalid-ttl', 'invalid-time'], true)
            || ! in_array($denied, ['allowed', 'unused-get', 'unused-expiry'], true);
        self::assertSame($error, $actual['class'] !== null);
        if ($error) {
            self::assertSame(in_array($state, ['invalid-ttl', 'invalid-time'], true) || $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class, $actual['class']);
            self::assertSame($before, $actual['after']);
            self::assertSame([], $actual['writes']);
            if ($state === 'overflow') {
                self::assertSame('watch count overflow', $actual['message']);
            } elseif ($state === 'corrupt') {
                self::assertSame('malformed watch metadata', $actual['message']);
            }
            if ($directPlanRefusal) {
                self::assertSame($reference, $actual['message']);
            }
            return;
        }
        $retained = $ops === ['INCR:data'];
        $expected = $retained ? $old + 1 : 1;
        self::assertSame($expected, $actual['result']);
        self::assertSame((string) $expected, self::text($this->admin->execute(['GET', $data])));
        self::assertSame((string) ($retained ? 1060 : 1061), self::text($this->admin->execute(['HGET', $meta, 'expiresAt'])));
        $inventory = array_values(array_unique([...array_keys($before), $data, $meta]));
        sort($inventory);
        self::assertSame($inventory, array_keys($actual['after']));
        foreach ([$data, $meta] as $key) {
            if ($retained) {
                self::assertSame($before[$key]['expires'], $actual['after'][$key]['expires']);
            } else {
                self::assertGreaterThanOrEqual((float) $actual['bounds'][0] + 60000, (float) $actual['after'][$key]['expires']);
                self::assertLessThanOrEqual((float) $actual['bounds'][1] + 60000, (float) $actual['after'][$key]['expires']);
            }
        }
        foreach ($before as $key => $snapshot) {
            if ($key !== $data && $key !== $meta) {
                self::assertSame($snapshot, $actual['after'][$key]);
            }
        }
    }

    /** @return array<string, array{type: string, value: string|array<string, string>, expires: string}> */
    private function f15StoredState(): array
    {
        $state = [];
        foreach ($this->keyspace() as $key => $snapshot) {
            if ($snapshot['type'] === 'hash') {
                $fields = $this->admin->execute(['HGETALL', $key]);
                self::assertIsArray($fields);
                $value = [];
                for ($i = 0; $i < count($fields); $i += 2) {
                    $value[self::text($fields[$i])] = self::text($fields[$i + 1]);
                }
                ksort($value);
            } else {
                $value = self::text($this->admin->execute(['GET', $key]));
            }
            $state[$key] = ['type' => $snapshot['type'], 'value' => $value, 'expires' => $snapshot['expires']];
        }
        return $state;
    }

    /**
     * Expected payloads come from fixture literals, never from the observed result or persisted mutation.
     * @param array<string, array{type: string, value: string|array<string, string>, expires: string}> $expected
     * @param array<string, array{type: string, value: string|array<string, string>, expires: string}> $actual
     * @param array{string, string} $bounds Redis-clock bounds for the fixture's new relative deadline.
     */
    private static function f15StateMatches(array $expected, array $actual, array $bounds): bool
    {
        ksort($expected);
        ksort($actual);
        if (array_keys($expected) !== array_keys($actual)) {
            return false;
        }
        foreach ($expected as $key => $entry) {
            $observed = $actual[$key];
            if (is_array($entry['value'])) {
                ksort($entry['value']);
            }
            if ($entry['expires'] === '@relative') {
                if (preg_match('/^[1-9][0-9]*$/D', $observed['expires']) !== 1 || self::f11CompareDecimal($observed['expires'], $bounds[0]) < 0 || self::f11CompareDecimal($observed['expires'], $bounds[1]) > 0) {
                    return false;
                }
                $entry['expires'] = $observed['expires'];
            }
            if ($entry !== $observed) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string> $lines
     * @return list<list<string>>
     */
    private static function f15MonitorOperations(array $lines): array
    {
        $operations = [];
        foreach ($lines as $line) {
            if (preg_match('/\[\d+ lua\] "([A-Z]+)"/', $line, $match) !== 1 || ! in_array($match[1], ['HINCRBY', ...self::WRITES], true)) {
                continue;
            }
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $line, $tokens);
            $operations[] = array_map(stripcslashes(...), $tokens[1]);
        }
        return $operations;
    }

    /**
     * Direct order is exact. COMMIT compares per-key sequences, without imposing independent key order or hash field order.
     * @param list<list<string>> $expected
     * @param list<list<string>> $actual
     * @param array<string, array{string, string}> $deadlines Independent fixed/relative deadline expectations.
     */
    private static function f15PlanMatches(array $expected, array $actual, array $deadlines, bool $commit): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }
        // Expiry operands are checked against independent clock bounds or the exact pre-existing deadline.
        foreach ($actual as &$operation) {
            if (count($operation) < 2) {
                return false;
            }
            if ($operation[0] === 'HSET') {
                $fields = array_filter(array_slice($operation, 2), static fn(int $index): bool => $index % 2 === 0, ARRAY_FILTER_USE_KEY);
                if (count($operation) < 4 || count($operation) % 2 !== 0 || count(array_unique($fields)) !== count($fields)) {
                    return false;
                }
            }
            if ($operation[0] === 'PEXPIREAT') {
                $bounds = $deadlines[$operation[1]] ?? null;
                if ($bounds === null || count($operation) !== 3 || preg_match('/^[1-9][0-9]*$/D', $operation[2]) !== 1 || self::f11CompareDecimal($operation[2], $bounds[0]) < 0 || self::f11CompareDecimal($operation[2], $bounds[1]) > 0) {
                    return false;
                }
                $operation[2] = '@expiry';
            }
        }
        unset($operation);
        return self::f15NormalisePlan($expected, $commit) === self::f15NormalisePlan($actual, $commit);
    }

    /**
     * @param list<list<string>> $operations
     * @return array<string, list<list<string>>>
     */
    private static function f15NormalisePlan(array $operations, bool $commit): array
    {
        $groups = [];
        foreach ($operations as $operation) {
            if ($commit && $operation[0] === 'HSET') {
                $fields = [];
                for ($i = 2; $i < count($operation); $i += 2) {
                    $fields[$operation[$i]] = $operation[$i + 1] ?? '@missing';
                }
                ksort($fields);
                $operation = [$operation[0], $operation[1]];
                foreach ($fields as $field => $value) {
                    $operation[] = $field;
                    $operation[] = $value;
                }
            }
            $groups[$commit ? $operation[1] : 'direct'][] = $operation;
        }
        ksort($groups);
        return $groups;
    }

    /**
     * @param array<string, array{type: string, value: string|array<string, string>, expires: string}> $changes
     * @param list<string> $removed
     * @return list<list<string>>
     */
    private static function f15CommitPlan(array $changes, array $removed): array
    {
        $plan = [];
        foreach ($removed as $key) {
            $plan[] = ['DEL', $key];
        }
        foreach ($changes as $key => $entry) {
            $plan[] = ['DEL', $key];
            $write = [$entry['type'] === 'hash' ? 'HSET' : 'SET', $key];
            if (is_array($entry['value'])) {
                foreach ($entry['value'] as $field => $value) {
                    $write[] = $field;
                    $write[] = $value;
                }
            } else {
                $write[] = $entry['value'];
            }
            $plan[] = $write;
            $plan[] = ['PEXPIREAT', $key, '@expiry'];
        }
        return $plan;
    }

    /** @param \Closure(): void $onCommit */
    private function f15TracedHost(string $shape, string $subject, \Closure $onCommit): RedisCommandExecutorInterface
    {
        return new class ($this->host($shape, $subject), $onCommit) implements RedisCommandExecutorInterface {
            public function __construct(private readonly RedisCommandExecutorInterface $inner, private readonly \Closure $onCommit) {}
            public function execute(array $command): mixed
            {
                if (OverlayWire::isCommit($command)) {
                    ($this->onCommit)();
                }
                return $this->inner->execute($command);
            }
        };
    }

    public function testF15F16SuccessOraclesRejectSyntheticDeviations(): void
    {
        // Detector controls only: no production mutation, and no claim of a runtime RED from stronger positive checks.
        $payload = ['value' => '5', 'updatedAt' => '1001', 'generation' => '2', 'expiresAt' => '1061',
            'count' => '2', 'epochStart' => '9223372036854775807', 'epochDuration' => '60', 'level' => '2'];
        ksort($payload);
        $expected = ['current' => ['type' => 'hash', 'value' => $payload, 'expires' => '@relative'],
            'claim' => ['type' => 'string', 'value' => str_repeat('a', 32), 'expires' => '900000'],
            'lease' => ['type' => 'string', 'value' => '1061', 'expires' => '900000'],
            'outside' => ['type' => 'string', 'value' => 'unchanged', 'expires' => '-1']];
        $valid = $expected;
        $valid['current']['expires'] = '100060';
        ksort($valid);
        $bounds = ['100060', '100061'];
        self::assertTrue(self::f15StateMatches($expected, $valid, $bounds));
        $controls = [];
        foreach (array_keys($payload) as $field) {
            $wrong = $valid;
            $wrong['current']['value'][$field] = '999';
            $controls['stored-' . $field] = ! self::f15StateMatches($expected, $wrong, $bounds);
        }
        foreach (['reentryId', 'reentryValidUntil', 'reentryGeneration'] as $field) {
            $wrong = $valid;
            $wrong['current']['value'][$field] = 'stale-evidence';
            $controls['uncleared-' . $field] = ! self::f15StateMatches($expected, $wrong, $bounds);
        }
        foreach (['claim', 'lease', 'outside'] as $key) {
            $wrong = $valid;
            $wrong[$key]['value'] = 'wrong';
            $controls['stored-' . $key] = ! self::f15StateMatches($expected, $wrong, $bounds);
        }
        foreach (['missing-current', 'extra-marker', 'wrong-type', 'new-expiry-low', 'new-expiry-high', 'retained-expiry'] as $kind) {
            $wrong = $valid;
            switch ($kind) {
                case 'missing-current': unset($wrong['current']);
                    break;
                case 'extra-marker': $wrong['old-marker'] = $valid['claim'];
                    break;
                case 'wrong-type': $wrong['current']['type'] = 'string';
                    break;
                case 'new-expiry-low': $wrong['current']['expires'] = '100059';
                    break;
                case 'new-expiry-high': $wrong['current']['expires'] = '100062';
                    break;
                case 'retained-expiry': $wrong['claim']['expires'] = '900001';
                    break;
            }
            $controls[$kind] = ! self::f15StateMatches($expected, $wrong, $bounds);
        }
        $direct = [['HSET', 'current', 'value', '5', 'updatedAt', '1001'],
            ['HDEL', 'current', 'reentryId', 'reentryValidUntil', 'reentryGeneration'], ['DEL', 'old-marker'],
            ['SET', 'claim', str_repeat('a', 32), 'NX']];
        self::assertTrue(self::f15PlanMatches($direct, $direct, [], false));
        foreach (['missing-write', 'wrong-command', 'wrong-key', 'wrong-value', 'wrong-hdel', 'wrong-marker', 'missing-nx', 'wrong-order'] as $kind) {
            $wrong = $direct;
            switch ($kind) {
                case 'missing-write': array_shift($wrong);
                    break;
                case 'wrong-command': $wrong[0][0] = 'SET';
                    break;
                case 'wrong-key': $wrong[0][1] = 'outside';
                    break;
                case 'wrong-value': $wrong[0][3] = '999';
                    break;
                case 'wrong-hdel': $wrong[1][2] = 'value';
                    break;
                case 'wrong-marker': $wrong[2][1] = 'other-marker';
                    break;
                case 'missing-nx': array_pop($wrong[3]);
                    break;
                case 'wrong-order': $wrong = array_reverse($wrong);
                    break;
            }
            $controls[$kind] = ! self::f15PlanMatches($direct, $wrong, [], false);
        }
        $commit = self::f15CommitPlan(['current' => $expected['current'], 'claim' => $expected['claim']], ['old-marker']);
        $actualCommit = $commit;
        foreach ($actualCommit as &$operation) {
            if ($operation[0] === 'PEXPIREAT') {
                $operation[2] = $operation[1] === 'current' ? '100060' : '900000';
            }
        }
        unset($operation);
        $deadlines = ['current' => $bounds, 'claim' => ['900000', '900000']];
        self::assertTrue(self::f15PlanMatches($commit, $actualCommit, $deadlines, true));
        // Independent keys may be visited in either order; fields of a COMMIT HSET are a map.
        $reordered = [...array_slice($actualCommit, 4), $actualCommit[1],
            ['HSET', 'current', ...array_merge(...array_reverse(array_chunk(array_slice($actualCommit[2], 2), 2)))],
            $actualCommit[3], $actualCommit[0]];
        self::assertTrue(self::f15PlanMatches($commit, $reordered, $deadlines, true));
        foreach (['missing-commit-write', 'commit-extra-key', 'commit-wrong-payload', 'commit-wrong-expiry', 'commit-wrong-cleanup', 'duplicate-field', 'missing-field-value'] as $kind) {
            $wrong = $actualCommit;
            switch ($kind) {
                case 'missing-commit-write': array_splice($wrong, 2, 1);
                    break;
                case 'commit-extra-key': $wrong[] = ['DEL', 'outside'];
                    break;
                case 'commit-wrong-payload': $wrong[2][3] = 'wrong';
                    break;
                case 'commit-wrong-expiry': $wrong[3][2] = '100062';
                    break;
                case 'commit-wrong-cleanup': $wrong[0][1] = 'wrong-marker';
                    break;
                case 'duplicate-field': $wrong[2] = [...$wrong[2], 'value', '5'];
                    break;
                case 'missing-field-value': array_pop($wrong[2]);
                    break;
            }
            $sequence = [];
            foreach ($wrong as $operation) {
                $sequence[] = [...$operation];
            }
            $controls[$kind] = ! self::f15PlanMatches($commit, $sequence, $deadlines, true);
        }
        foreach ($controls as $kind => $detected) {
            self::assertTrue($detected, 'Synthetic deviation must be detected: ' . $kind);
        }
        fwrite(STDERR, "\nF316-R1 synthetic detector controls: " . json_encode($controls, JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return list<list<string>> Fixture-owned direct keys, arguments, modifiers and operation order. */
    private function f15DirectPlan(string $api, string $state, string $key, string $marker): array
    {
        if ($state === 'noop') {
            return [];
        }
        $score = ['HSET', $key, 'value', '5', 'updatedAt', '1000'];
        $expiry = ['EXPIRE', $key, '60'];
        if ($api === 'increment') {
            return $state === 'active' ? [['HINCRBY', $key, 'value', '3'], ['HSET', $key, 'updatedAt', '1000']]
                : [['HSET', $key, 'value', '3', 'updatedAt', '1000'], $expiry];
        }
        if ($api === 'fenced') {
            return $state === 'active' ? [$score] : [$score, $expiry];
        }
        if ($api === 'budget' || $api === 'seed') {
            if ($state === 'active') {
                return [['HINCRBY', $key, 'count', '3']];
            }
            $write = ['HSET', $key, 'count', $api === 'seed' ? '10' : '3', 'epochStart', $api === 'seed' ? '980' : '1000', 'epochDuration', '60'];
            $expiry = ['EXPIRE', $key, $api === 'seed' ? '40' : '60'];
            return $state === 'stale' ? [$expiry, ['DEL', $key], $write, $expiry] : [$write, $expiry];
        }
        if ($api === 'mutate') {
            $write = [...$score, 'generation', in_array($state, ['active', 'previous'], true) ? '2' : '1', 'expiresAt', '1060'];
            $clear = ['HDEL', $key, 'reentryId', 'reentryValidUntil', 'reentryGeneration'];
            return match ($state) {
                'active' => [['PEXPIRE', $key, '60000'], $write, $clear, ['DEL', $marker]],
                'previous' => [$write, ['PEXPIRE', $key, '60000'], $clear, ['DEL', $marker]],
                'stale' => [$expiry, $clear, ['DEL', $marker], $write],
                default => [$write, $expiry],
            };
        }
        if ($api === 'claim') {
            return [['SET', $marker, str_repeat('a', 32), 'NX'], ['PEXPIRE', $marker, '60000']];
        }
        $write = match ($api) {
            'lease' => $state === 'active' ? ['SET', $key, '1060', 'KEEPTTL'] : ['SET', $key, '1060'],
            'block' => ['HSET', $key, 'level', '2', 'expiresAt', '1060'],
            default => $score,
        };
        return $state === 'active' ? [$expiry, $write] : [$write, $expiry];
    }

    /** @return list<string> Independent successful direct operation order, including branch-specific cleanup. */
    private static function f15Operations(string $api, string $state): array
    {
        if ($state === 'noop') {
            return [];
        }
        if ($api === 'increment' && $state === 'active') {
            return ['HINCRBY', 'HSET'];
        }
        if ($api === 'fenced' && $state === 'active') {
            return ['HSET'];
        }
        if (($api === 'budget' || $api === 'seed') && $state === 'active') {
            return ['HINCRBY'];
        }
        if (($api === 'budget' || $api === 'seed') && $state === 'stale') {
            return ['EXPIRE', 'DEL', 'HSET', 'EXPIRE'];
        }
        if ($api === 'mutate') {
            return match ($state) {
                'stale' => ['EXPIRE', 'HDEL', 'DEL', 'HSET'],
                'active' => ['PEXPIRE', 'HSET', 'HDEL', 'DEL'],
                'previous' => ['HSET', 'PEXPIRE', 'HDEL', 'DEL'],
                default => ['HSET', 'EXPIRE'],
            };
        }
        if ($api === 'claim') {
            return ['SET', 'PEXPIRE'];
        }
        $write = $api === 'lease' ? 'SET' : 'HSET';
        return $state === 'active' ? ['EXPIRE', $write] : [$write, 'EXPIRE'];
    }

    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function f15Cases(): iterable
    {
        foreach (['resp', 'phpredis'] as $shape) {
            foreach (['increment', 'fenced', 'replace', 'set', 'budget', 'seed', 'block', 'lease', 'mutate', 'claim'] as $api) {
                $states = ['fresh', 'active'];
                if ($api === 'claim') {
                    $states = ['fresh', 'noop'];
                } elseif (in_array($api, ['fenced', 'block', 'lease'], true)) {
                    $states[] = 'noop';
                } elseif (in_array($api, ['budget', 'seed', 'mutate'], true)) {
                    $states[] = 'stale';
                    if ($api === 'mutate') {
                        $states[] = 'previous';
                    }
                }
                foreach ($states as $state) {
                    $ops = self::f15Operations($api, $state);
                    $denials = ['allowed', ...array_unique($ops)];
                    if (! in_array('DEL', $ops, true)) {
                        $denials[] = 'unused-DEL';
                    }
                    if (in_array('EXPIRE', $ops, true) || in_array('PEXPIRE', $ops, true)) {
                        $denials[] = 'expiry-and-cleanup';
                    }
                    if (in_array('HSET', $ops, true)) {
                        $denials[] = 'key-HSET';
                    }
                    if ($state === 'active' || $api === 'claim') {
                        $denials[] = $api === 'lease' ? 'read-GET' : ($api === 'set' ? 'unused-HGET' : 'read-HGET');
                    }
                    foreach ($denials as $denied) {
                        yield "$shape/$api/$state/$denied/direct" => [$shape, $api, $state, $denied, false];
                    }
                    foreach (['allowed', 'PEXPIREAT', 'EXPIRE'] as $denied) {
                        yield "$shape/$api/$state/$denied/held" => [$shape, $api, $state, $denied, true];
                    }
                }
            }
        }
    }

    #[DataProvider('f15Cases')]
    public function testF15DirectStateMutationPreflightsTheActualBranch(string $shape, string $api, string $state, string $denied, bool $overlay): void
    {
        $subject = 'f15-' . bin2hex(random_bytes(5));
        $this->createUser($subject, [], ['~*']);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all']);
        $commits = 0;
        $trace = $this->f15TracedHost($shape, $subject, static function () use (&$commits): void {
            $commits++;
        });
        $store = new RedisFullCapabilityStore($trace, self::NAMESPACE);
        $adminStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        $family = match ($api) {
            'budget', 'seed' => 'budget', 'block' => 'block', 'lease' => 'probe', default => 'score',
        };
        $key = $this->keyOf($family, 'f15');
        $previous = $this->keyOf('score', 'f15-previous');
        $marker = $this->keyOf('reentry-claim', 'f15');
        $id = str_repeat('a', 32);
        // All fixtures have unrelated and Previous controls with stable physical expiry.
        $adminStore->setAt('f15-previous', 3, 3600, 990);
        $this->admin->execute(['SET', self::CONTROL_KEY, 'outside']);
        if ($state !== 'fresh' || $api === 'claim') {
            if ($api === 'budget' || $api === 'seed') {
                $this->admin->execute(['HSET', $key, 'count', 2, 'epochStart', $state === 'stale' ? 900 : 990, 'epochDuration', 60]);
            } elseif ($api === 'block') {
                $this->admin->execute(['HSET', $key, 'level', $state === 'noop' ? 6 : 1, 'expiresAt', 1050]);
            } elseif ($api === 'lease') {
                $this->admin->execute(['SET', $key, $state === 'noop' ? 1060 : 999]);
            } elseif ($api === 'mutate' || $api === 'claim') {
                $source = $state === 'previous' ? $previous : $key;
                $this->admin->execute(['HSET', $source, 'value', 2, 'updatedAt', 990, 'generation', 1, 'expiresAt', $state === 'stale' ? 999 : 1060,
                    'reentryId', $id, 'reentryValidUntil', $state === 'stale' ? 999 : 1060, 'reentryGeneration', 1]);
                if ($api === 'mutate' || $state === 'noop') {
                    $this->admin->execute(['SET', $marker, $id]);
                    $this->admin->execute(['EXPIRE', $marker, 600]);
                }
                $this->admin->execute(['EXPIRE', $source, 600]);
            } else {
                $adminStore->setAt('f15', 2, 600, 990);
            }
            if ($state !== 'previous') {
                $this->admin->execute(['EXPIRE', $key, 600]);
            }
        }
        $expected = $api === 'mutate' && in_array($state, ['active', 'previous'], true)
            ? $adminStore->readGenerationBoundScoreStateAtMilliseconds('f15', 'f15-previous', '1000000') : null;
        $ops = self::f15Operations($api, $state);
        $command = match ($denied) {
            'expiry-and-cleanup' => in_array('EXPIRE', $ops, true) ? 'EXPIRE' : 'PEXPIRE',
            'read-GET' => 'GET', 'read-HGET', 'unused-HGET' => 'HGET',
            'key-HSET' => 'HSET', 'unused-DEL' => 'DEL', default => $denied,
        };
        if ($denied !== 'allowed') {
            $rules = ['-' . strtolower($command)];
            if ($denied === 'expiry-and-cleanup') {
                $rules[] = '-del';
            } elseif ($denied === 'key-HSET') {
                $rules[] = '(+hset ~' . self::CONTROL_KEY . ')';
            }
            $this->admin->execute(['ACL', 'SETUSER', $subject, ...$rules]);
        }
        $before = $this->keyspace();
        $storedBefore = $this->f15StoredState();
        $changes = [];
        $removed = [];
        if ($ops !== []) {
            $payload = match ($api) {
                'budget', 'seed' => ['count' => $state === 'active' ? '5' : ($api === 'seed' ? '10' : '3'), 'epochStart' => $state === 'active' ? '990' : ($api === 'seed' ? '980' : '1000'), 'epochDuration' => '60'],
                'block' => ['level' => '2', 'expiresAt' => '1060'],
                'lease' => '1060',
                'claim' => $id,
                'mutate' => ['value' => '5', 'updatedAt' => '1000', 'generation' => in_array($state, ['active', 'previous'], true) ? '2' : '1', 'expiresAt' => '1060'],
                default => ['value' => $api === 'increment' && $state === 'fresh' ? '3' : '5', 'updatedAt' => '1000'],
            };
            $changedKey = $api === 'claim' ? $marker : $key;
            $retainsDeadline = $state === 'active' && in_array($api, ['increment', 'fenced', 'budget', 'seed'], true);
            $changes[$changedKey] = ['type' => is_array($payload) ? 'hash' : 'string', 'value' => $payload,
                'expires' => $retainsDeadline ? $before[$changedKey]['expires'] : '@relative'];
            if ($api === 'mutate' && $state !== 'fresh') {
                $removed[] = $marker;
            }
        }
        $expectedStored = array_replace($storedBefore, $changes);
        foreach ($removed as $removedKey) {
            unset($expectedStored[$removedKey]);
        }
        $heldSnapshot = null;
        $fallback = self::fallbackSnapshot();
        $evaluations = 0;
        $invoke = function () use ($store, $api, $state, $expected, $id, &$evaluations): mixed {
            $evaluations++;
            if ($api === 'set') {
                $store->setAt('f15', 5, 60, 1000);
                return null;
            }
            if ($api === 'block') {
                $store->blockAt('f15', 2, 60, 1000);
                return null;
            }
            return match ($api) {
                'increment' => $store->incrementAt('f15', 60, 3, 1000),
                'fenced' => $store->incrementIfSnapshotAt('f15', 60, $state === 'fresh' ? null : ($state === 'noop' ? 99 : 2), $state === 'fresh' ? null : 990, 5, 1000),
                'replace' => $store->replaceScoreAt('f15', 5, 60, 1000),
                'budget' => $store->incrementBudgetAt('f15', 60, 3, 1000),
                'seed' => $store->incrementBudgetWithSeedAt('f15', 60, new \Maatify\RateLimiter\DTO\BudgetStateDTO(7, 980), 3, 1000),
                'lease' => $store->acquireProbeLease('f15', 1000, 60),
                'mutate' => $store->mutateGenerationBoundScoreAtMilliseconds('f15', 'f15-previous', $expected, 60, 5, '1000000'),
                'claim' => $store->claimPostPunishmentReentryAtMilliseconds('f15', null, $id, '1000000'),
                default => throw new \LogicException('Unknown F15 fixture API.'),
            };
        };
        // Fresh lifecycle must not adopt the unrelated Previous control.
        if ($api === 'mutate' && $state === 'fresh') {
            $invoke = function () use ($store, &$evaluations): mixed {
                $evaluations++;
                return $store->mutateGenerationBoundScoreAtMilliseconds('f15', null, null, 60, 5, '1000000');
            };
        }
        $this->markMonitor();
        $relativeTtl = $api === 'seed' && $state !== 'active' ? 40 : 60;
        $first = $this->f11ExpiryDeadline($relativeTtl);
        $result = null;
        $caught = null;
        try {
            $result = $overlay ? $store->transactRequest(function () use ($invoke, &$heldSnapshot): mixed {
                try {
                    return $invoke();
                } finally {
                    $heldSnapshot = $this->keyspace();
                }
            }) : $invoke();
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $last = $this->f11ExpiryDeadline($relativeTtl);
        $this->admin->execute(['ECHO', 'f15-end']);
        $lines = $this->drainMonitor('f15-end');
        $writes = [];
        foreach ($lines as $line) {
            if (preg_match('/\[\d+ lua\] "(HINCRBY|HSET|HDEL|SET|DEL|EXPIRE|PEXPIRE|PEXPIREAT)" "([^"]+)"/', $line, $m) === 1) {
                $writes[] = [$m[1], $m[2], $line];
            }
        }
        $after = $this->keyspace();
        $storedAfter = $this->f15StoredState();
        $operations = self::f15MonitorOperations($lines);
        $readRefusal = str_starts_with($denied, 'read-');
        $refusal = $readRefusal || ($overlay ? $command === 'PEXPIREAT' && $ops !== [] : in_array($command, $ops, true));
        fwrite(STDERR, "\nF-G4-15 $shape/$api/$state/$denied/" . ($overlay ? 'held' : 'direct') . ' diagnostic: ' . json_encode([
            'int' => PHP_INT_SIZE, 'fixturePlan' => $ops, 'before' => $before, 'after' => $after, 'writes' => $writes,
            'class' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(), 'result' => $result,
            'storedExpected' => $expectedStored, 'storedActual' => $storedAfter, 'operations' => $operations, 'heldSnapshot' => $heldSnapshot, 'commits' => $commits,
            'evaluations' => $evaluations, 'acl' => $this->aclLog($subject), 'expiryBounds' => [$first, $last],
        ], JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(1, $evaluations);
        if ($overlay) {
            self::assertSame($before, $heldSnapshot, 'Physical state stays exact inside the callback, before save.');
        }
        self::assertSame($fallback, self::fallbackSnapshot());
        self::assertSame($refusal, $caught !== null);
        if ($refusal) {
            self::assertNotNull($caught);
            $nativeClass = $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class;
            self::assertSame($nativeClass, $caught::class);
            if ($readRefusal) {
                self::assertStringStartsWith('ERR The user executing the script can\'t run this command', $caught->getMessage());
            } elseif ($overlay) {
                // One changed key rebuilds in three operations; lifecycle also deletes its existing marker.
                $total = $api === 'mutate' && $state !== 'fresh' ? 4 : 3;
                self::assertTrue(self::f13RefusalMatches($nativeClass, $caught::class, $caught->getMessage(), 'PEXPIREAT', 3, $total, true));
            } else {
                $position = (int) array_search($command, $ops, true) + 1;
                $total = count($ops);
                self::assertSame("NOPERM direct state mutation: the account may not run $command (plan step $position of $total)", $caught->getMessage());
            }
            self::assertSame($before, $after);
            self::assertSame([], $writes);
            if (! $readRefusal) {
                self::assertSame([], $this->aclLog($subject));
            }
            return;
        }
        self::assertNull($caught);
        self::assertSame($overlay && $ops !== [] ? 1 : 0, $commits, 'One save for changed held state; no save for no-op/direct.');
        self::assertTrue(self::f15StateMatches($expectedStored, $storedAfter, [$first, $last]), 'Complete fixture-owned stored payload, inventory and fixed/relative expiry.');
        foreach ($before as $unchangedKey => $snapshot) {
            if (! isset($changes[$unchangedKey]) && ! in_array($unchangedKey, $removed, true)) {
                self::assertSame($snapshot, $after[$unchangedKey], 'Every read-only/outside key retains its full physical snapshot.');
            }
        }
        $deadlines = [];
        foreach ($changes as $changedKey => $entry) {
            $deadlines[$changedKey] = $entry['expires'] === '@relative' ? [$first, $last] : [$entry['expires'], $entry['expires']];
        }
        $expectedPlan = $overlay ? self::f15CommitPlan($changes, $removed) : $this->f15DirectPlan($api, $state, $key, $marker);
        self::assertTrue(self::f15PlanMatches($expectedPlan, $operations, $deadlines, $overlay), 'Exact fixture-owned direct plan or separate per-key COMMIT plan.');
        foreach ($operations as $operation) {
            if ($operation[0] === 'PEXPIREAT') {
                self::assertSame($storedAfter[$operation[1]]['expires'], $operation[2], 'Save operand is the actual persisted deadline.');
            }
        }
        if ($ops === []) {
            self::assertSame($before, $after);
            self::assertSame([], $writes);
        } elseif (! $overlay) {
            self::assertSame($ops, array_column($writes, 0), 'Actual successful write order is fixture-owned, including HINCRBY/SET KEEPTTL/NX.');
            if (in_array('HINCRBY', $ops, true) || ($api === 'fenced' && $state === 'active')) {
                self::assertSame($before[$key]['expires'], $after[$key]['expires']);
            }
        }
        if ($ops !== []) {
            if ($api === 'increment' || $api === 'fenced') {
                self::assertSame($api === 'increment' && $state === 'fresh' ? 3 : 5, $result);
                self::assertSame((string) $result, self::text($this->admin->execute(['HGET', $key, 'value'])));
                self::assertSame('1000', self::text($this->admin->execute(['HGET', $key, 'updatedAt'])));
            } elseif ($api === 'replace') {
                if ($state === 'fresh') {
                    self::assertNull($result);
                } else {
                    self::assertInstanceOf(\Maatify\RateLimiter\DTO\RateLimitStateDTO::class, $result);
                    self::assertSame(2, $result->value);
                    self::assertSame(990, $result->updatedAt);
                }
            } elseif ($api === 'budget' || $api === 'seed') {
                self::assertInstanceOf(\Maatify\RateLimiter\DTO\BudgetStateDTO::class, $result);
                self::assertSame($state === 'active' ? 5 : ($api === 'seed' ? 10 : 3), $result->count);
                self::assertSame($state === 'active' ? 990 : ($api === 'seed' ? 980 : 1000), $result->epochStart);
            } elseif ($api === 'lease' || $api === 'claim') {
                self::assertTrue($result);
                if ($api === 'lease' && ! $overlay) {
                    self::assertStringContainsString($state === 'active' ? '"KEEPTTL"' : '"SET"', $writes[$state === 'active' ? 1 : 0][2]);
                }
                if ($api === 'claim' && ! $overlay) {
                    self::assertStringContainsString('"NX"', $writes[0][2]);
                }
            } elseif ($api === 'mutate') {
                self::assertInstanceOf(\Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO::class, $result);
                self::assertTrue($result->applied);
                self::assertNotNull($result->state);
                self::assertSame(5, $result->state->value);
                self::assertSame(1000, $result->state->updatedAt);
                self::assertSame(1060, $result->state->expiresAt);
                self::assertSame(in_array($state, ['active', 'previous'], true) ? 2 : 1, $result->state->generation);
            }
            $retained = $state === 'active' && in_array($api, ['increment', 'fenced', 'budget', 'seed'], true);
            if (! $retained) {
                $expiryKey = $api === 'claim' ? $marker : $key;
                self::assertGreaterThanOrEqual(0, self::f11CompareDecimal($after[$expiryKey]['expires'], $first), 'Relative expiry uses Redis clock lower bound.');
                self::assertLessThanOrEqual(0, self::f11CompareDecimal($after[$expiryKey]['expires'], $last), 'Relative expiry uses Redis clock upper bound.');
            }
        } else {
            self::assertSame($api === 'fenced' ? null : ($api === 'block' ? null : false), $result);
        }
        self::assertSame($before[self::CONTROL_KEY], $after[self::CONTROL_KEY]);
        self::assertSame($before[$previous], $after[$previous], 'Distinct Previous stays read-only.');
    }

    /**
     * F16 fixtures use exact Redis64 boundary text, including states unrepresentable by PHP32. The independent
     * cross-width probe supplies actual public PHP64 seeds for each of the four reproduced result-field paths. No out-of-range PHP32 cast is used here.
     *
     * @return iterable<string, array{string, string, string, string, string, bool}>
     */
    public static function f16Cases(): iterable
    {
        $fixtures = [
            ['score', '2147483648', '1000', true],
            ['score', '-2147483649', '1000', true],
            ['score', '2147483647', '1000', false],
            ['score', '-2147483648', '1000', false],
            ['score', '9223372036854775807', '1000', true],
            ['score', '-9223372036854775808', '1000', true],
            ['score', '2', '2147483648', true],
            ['score', '2', '2147483647', false],
            ['score', '2', '9223372036854775807', true],
            ['budget', '1', '2147483648', true],
            ['seeded', '1', '2147483648', true],
            ['budget', '1', '2147483647', false],
            ['seeded', '1', '2147483647', false],
            ['budget', '1', '9223372036854775807', true],
            ['seeded', '1', '9223372036854775807', true],
            ['stale-budget', '2147483648', '1000', false],
            ['stale-seeded', '2147483648', '1000', false],
            ['absent', '0', '1000', false],
        ];
        foreach (['resp', 'phpredis'] as $shape) {
            foreach ($fixtures as [$kind, $value, $updated, $wide]) {
                foreach (['direct', 'wrapper', 'held', 'caught'] as $path) {
                    yield "$shape/$kind/$value/$updated/$path" => [$shape, $kind, $value, $updated, $path, $wide];
                }
            }
        }
    }

    #[DataProvider('f16Cases')]
    public function testF16ReturnedNativeFieldsAreRefusedBeforeMutation(string $shape, string $kind, string $value, string $updated, string $path, bool $wide): void
    {
        $subject = 'f16-' . bin2hex(random_bytes(5));
        $this->createUser($subject, [], ['~*']);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all']);
        $commits = 0;
        $trace = $this->f15TracedHost($shape, $subject, static function () use (&$commits): void {
            $commits++;
        });
        $store = new RedisFullCapabilityStore($trace, self::NAMESPACE);
        $score = $kind === 'score' || $kind === 'absent';
        $key = $this->keyOf($score ? 'score' : 'budget', 'f16');
        if ($kind !== 'absent') {
            $fields = $score ? ['value', $value, 'updatedAt', $updated]
                : ['count', $value, 'epochStart', $updated, 'epochDuration', '60'];
            $this->admin->execute(['HSET', $key, ...$fields]);
            $this->admin->execute(['EXPIRE', $key, 600]);
        }
        $this->admin->execute(['SET', self::CONTROL_KEY, 'outside']);
        $before = $this->keyspace();
        $storedBefore = $this->f15StoredState();
        $heldSnapshot = null;
        $fallback = self::fallbackSnapshot();
        $refused = $wide && PHP_INT_SIZE === 4;
        $now = $score ? 1001 : 2147483647;
        $invoke = static function () use ($store, $score, $kind, $path, $now): mixed {
            if ($score) {
                return $path === 'wrapper' ? $store->replaceScore('f16', 5, 60) : $store->replaceScoreAt('f16', 5, 60, $now);
            }
            if (str_contains($kind, 'seeded')) {
                $seed = new \Maatify\RateLimiter\DTO\BudgetStateDTO(7, $now);
                return $path === 'wrapper' ? $store->incrementBudgetWithSeed('f16', 60, $seed, 1)
                    : $store->incrementBudgetWithSeedAt('f16', 60, $seed, 1, $now);
            }
            return $path === 'wrapper' ? $store->incrementBudget('f16', 60, 1) : $store->incrementBudgetAt('f16', 60, 1, $now);
        };
        // Wrappers use the store clock; choose the same selected epoch rather than allowing wall time to reset it.
        if ($path === 'wrapper') {
            $store = new RedisFullCapabilityStore(
                $trace,
                self::NAMESPACE,
                new FixedClock('@' . $now),
            );
            $invoke = $score ? static fn() => $store->replaceScore('f16', 5, 60)
                : (str_contains($kind, 'seeded') ? static fn() => $store->incrementBudgetWithSeed('f16', 60, new \Maatify\RateLimiter\DTO\BudgetStateDTO(7, $now), 1)
                    : static fn() => $store->incrementBudget('f16', 60, 1));
        }
        $caught = null;
        $result = null;
        $evaluations = 0;
        $changes = [];
        if (! $refused) {
            $payload = $score ? ['value' => '5', 'updatedAt' => '1001']
                : ['count' => str_starts_with($kind, 'stale-') ? (str_contains($kind, 'seeded') ? '8' : '1') : '2',
                    'epochStart' => str_starts_with($kind, 'stale-') ? '2147483647' : $updated, 'epochDuration' => '60'];
            $changes[$key] = ['type' => 'hash', 'value' => $payload,
                'expires' => ! $score && ! str_starts_with($kind, 'stale-') ? $before[$key]['expires'] : '@relative'];
        } elseif ($path === 'caught') {
            $changes[$this->keyOf('score', 'unrelated')] = ['type' => 'hash', 'value' => ['value' => '9', 'updatedAt' => '1001'], 'expires' => '@relative'];
        }
        $expectedStored = array_replace($storedBefore, $changes);
        $first = $this->f11ExpiryDeadline($refused && $path === 'caught' ? 600 : 60);
        $this->markMonitor();
        try {
            if ($path === 'held' || $path === 'caught') {
                $result = $store->transactRequest(function () use ($invoke, $path, $refused, $store, &$caught, &$evaluations, &$heldSnapshot): mixed {
                    $evaluations++;
                    try {
                        return $invoke();
                    } catch (\Throwable $error) {
                        if ($path !== 'caught') {
                            throw $error;
                        }
                        $caught = $error;
                        if ($refused) {
                            $store->setAt('unrelated', 9, 600, 1001);
                        }
                        return null;
                    } finally {
                        $heldSnapshot = $this->keyspace();
                    }
                });
            } else {
                $evaluations++;
                $result = $invoke();
            }
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $last = $this->f11ExpiryDeadline($refused && $path === 'caught' ? 600 : 60);
        $this->admin->execute(['ECHO', 'f16-end']);
        $lines = $this->drainMonitor('f16-end');
        $writes = [];
        foreach ($lines as $line) {
            if (preg_match('/\[\d+ lua\] "(HINCRBY|HSET|SET|DEL|EXPIRE|PEXPIRE|PEXPIREAT)" "([^"]+)"/', $line, $m) === 1) {
                $writes[] = [$m[1], $m[2]];
            }
        }
        $after = $this->keyspace();
        $storedAfter = $this->f15StoredState();
        $operations = self::f15MonitorOperations($lines);
        fwrite(STDERR, "\nF-G4-16 $shape/$kind/$value/$updated/$path diagnostic: " . json_encode([
            'int' => PHP_INT_SIZE, 'before' => $before, 'after' => $after, 'writes' => $writes,
            'class' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(),
            'storedExpected' => $expectedStored, 'storedActual' => $storedAfter, 'operations' => $operations, 'heldSnapshot' => $heldSnapshot, 'commits' => $commits, 'expiryBounds' => [$first, $last],
            'result' => $result, 'evaluations' => $evaluations, 'acl' => $this->aclLog($subject),
        ], JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(1, $evaluations);
        self::assertSame($fallback, self::fallbackSnapshot());
        self::assertSame([], $this->aclLog($subject));
        $held = $path === 'held' || $path === 'caught';
        if ($held) {
            self::assertSame($before, $heldSnapshot, 'Native success/refusal and catch/continue change only held state before save.');
        }
        self::assertSame($held && $changes !== [] ? 1 : 0, $commits);
        if (! $refused || $path === 'caught') {
            self::assertTrue(self::f15StateMatches($expectedStored, $storedAfter, [$first, $last]), 'Exact native-boundary write or unrelated caught work, including metadata, inventory and expiry.');
            foreach ($before as $unchangedKey => $snapshot) {
                if (! isset($changes[$unchangedKey])) {
                    self::assertSame($snapshot, $after[$unchangedKey]);
                }
            }
            $deadlines = [];
            foreach ($changes as $changedKey => $entry) {
                $deadlines[$changedKey] = $entry['expires'] === '@relative' ? [$first, $last] : [$entry['expires'], $entry['expires']];
            }
            if ($held) {
                $plan = self::f15CommitPlan($changes, []);
            } elseif ($score) {
                $write = ['HSET', $key, 'value', '5', 'updatedAt', '1001'];
                $expiry = ['EXPIRE', $key, '60'];
                $plan = $kind === 'absent' ? [$write, $expiry] : [$expiry, $write];
            } elseif (str_starts_with($kind, 'stale-')) {
                $plan = [['EXPIRE', $key, '60'], ['DEL', $key], ['HSET', $key, 'count', str_contains($kind, 'seeded') ? '8' : '1', 'epochStart', '2147483647', 'epochDuration', '60'], ['EXPIRE', $key, '60']];
            } else {
                $plan = [['HINCRBY', $key, 'count', '1']];
            }
            self::assertTrue(self::f15PlanMatches($plan, $operations, $deadlines, $held), 'Successful native boundary must actually execute the independent write/save plan.');
            foreach ($operations as $operation) {
                if ($operation[0] === 'PEXPIREAT') {
                    self::assertSame($storedAfter[$operation[1]]['expires'], $operation[2]);
                }
            }
        }
        if ($refused) {
            self::assertNotNull($caught);
            self::assertSame(\Maatify\RateLimiter\Exception\RateLimiterException::class, $caught::class);
            $field = $score ? ($value === '2' ? 'score updatedAt' : 'score value') : 'budget epochStart';
            self::assertSame('Malformed ' . $field . '.', $caught->getMessage());
            if ($path === 'caught') {
                $other = $this->keyOf('score', 'unrelated');
                self::assertArrayHasKey($other, $after, 'A complete semantic refusal does not poison unrelated valid held work.');
                unset($after[$other]);
                self::assertSame([], array_values(array_filter($writes, static fn(array $write): bool => $write[1] !== $other)));
            } else {
                self::assertSame([], $writes, 'Refusal must execute no writes, including temporary writes.');
            }
            self::assertSame($before, $after, 'Full key inventory, TYPE, DUMP and PEXPIRETIME remain exact.');
            return;
        }
        self::assertNull($caught);
        if ($kind === 'absent') {
            self::assertNull($result);
        } elseif ($score) {
            self::assertInstanceOf(\Maatify\RateLimiter\DTO\RateLimitStateDTO::class, $result);
            self::assertSame((int) $value, $result->value);
            self::assertSame((int) $updated, $result->updatedAt);
        } else {
            self::assertInstanceOf(\Maatify\RateLimiter\DTO\BudgetStateDTO::class, $result);
            self::assertSame(str_starts_with($kind, 'stale-') ? (str_contains($kind, 'seeded') ? 8 : 1) : 2, $result->count);
            self::assertSame(str_starts_with($kind, 'stale-') ? $now : (int) $updated, $result->epochStart);
            if (! str_starts_with($kind, 'stale-')) {
                self::assertSame($before[$key]['expires'], $after[$key]['expires']);
            }
        }
        self::assertSame($before[self::CONTROL_KEY], $after[self::CONTROL_KEY]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function f16PrecedenceCases(): iterable
    {
        foreach (['resp', 'phpredis'] as $shape) {
            foreach (['score', 'budget', 'seeded'] as $kind) {
                foreach (['native', 'structural', 'count-or-value', 'ttl', 'simple'] as $state) {
                    if ($kind === 'score' && $state === 'simple') {
                        continue;
                    }
                    yield "$shape/$kind/$state" => [$shape, $kind, $state];
                }
            }
        }
    }

    /** Native result guard precedes ACL; structural/count/Simple guards retain their earlier precedence. */
    #[DataProvider('f16PrecedenceCases')]
    public function testF16RefusalPrecedenceAndCrossedAcl(string $shape, string $kind, string $state): void
    {
        $subject = 'f16-precedence-' . bin2hex(random_bytes(4));
        $this->createUser($subject, [], ['~*']);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all', '-hset', '-hincrby', '-expire']);
        $store = new RedisFullCapabilityStore($this->host($shape, $subject), self::NAMESPACE);
        $score = $kind === 'score';
        $key = $this->keyOf($score ? 'score' : 'budget', 'f16-p');
        $value = $state === 'structural' ? '9223372036854775808' : ($state === 'count-or-value' ? (string) PHP_INT_MAX : '1');
        $fields = $score ? ['value', $state === 'count-or-value' ? '2147483648' : $value, 'updatedAt', '2147483648']
            : ['count', $value, 'epochStart', '2147483648', 'epochDuration', 60];
        $this->admin->execute(['HSET', $key, ...$fields]);
        if ($state !== 'ttl') {
            $this->admin->execute(['EXPIRE', $key, 600]);
        }
        $before = $this->keyspace();
        $this->markMonitor();
        $caught = null;
        try {
            if ($score) {
                $store->replaceScoreAt('f16-p', 5, 60, 1001);
            } elseif ($state === 'simple') {
                $store->incrementSimpleBudgetAt(
                    'f16-p',
                    60,
                    1,
                    2147483647,
                    $kind === 'seeded' ? new \Maatify\RateLimiter\DTO\BudgetStateDTO(PHP_INT_MAX, 0) : null,
                );
            } elseif ($kind === 'seeded') {
                // An overflowing unused seed must not override authoritative Current's native refusal.
                $store->incrementBudgetWithSeedAt('f16-p', 60, new \Maatify\RateLimiter\DTO\BudgetStateDTO(PHP_INT_MAX, 0), 1, 2147483647);
            } else {
                $store->incrementBudgetAt('f16-p', 60, 1, 2147483647);
            }
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $this->admin->execute(['ECHO', 'f16-precedence-end']);
        $lines = $this->drainMonitor('f16-precedence-end');
        $writes = array_values(array_filter($lines, static fn(string $line): bool => preg_match('/\[\d+ lua\] "(HSET|HINCRBY|DEL|EXPIRE)"/', $line) === 1));
        $native = PHP_INT_SIZE === 4 && ! in_array($state, ['structural', 'ttl'], true)
            && ($score || $state === 'native');
        $simple = ! $score && $state === 'simple' && PHP_INT_SIZE === 4;
        $message = match (true) {
            $state === 'structural', $state === 'ttl' => 'malformed ' . ($score ? 'score' : 'budget') . ' state',
            ! $score && $state === 'count-or-value' => 'budget count overflow',
            $simple => 'Simple fixed-window reset boundary must be representable as a PHP integer.',
            $native => 'Malformed ' . ($score ? ($state === 'count-or-value' ? 'score value' : 'score updatedAt') : 'budget epochStart') . '.',
            default => $score ? 'NOPERM direct state mutation: the account may not run EXPIRE (plan step 1 of 2)'
                : 'NOPERM direct state mutation: the account may not run HINCRBY (plan step 1 of 1)',
        };
        fwrite(STDERR, "\nF-G4-16 precedence/$shape/$kind/$state diagnostic: " . json_encode([
            'int' => PHP_INT_SIZE, 'before' => $before, 'after' => $this->keyspace(), 'writes' => $writes,
            'class' => $caught === null ? null : $caught::class, 'message' => $caught?->getMessage(), 'expected' => $message,
        ], JSON_THROW_ON_ERROR) . "\n");
        self::assertNotNull($caught);
        $class = $native || $simple || $shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class;
        self::assertSame($class, $caught::class);
        self::assertSame($message, $caught->getMessage());
        self::assertSame($before, $this->keyspace());
        self::assertSame([], $writes);
        self::assertSame([], $this->aclLog($subject));
    }

    /** A complete native refusal may re-evaluate only after Redis proves its captured state changed. */
    public function testF16CompleteSemanticRefusalRetainsVerifiedConflictHandling(): void
    {
        $key = $this->keyOf('score', 'f16-conflict');
        $this->admin->execute(['HSET', $key, 'value', PHP_INT_SIZE === 4 ? '2147483648' : '2', 'updatedAt', 990]);
        $this->admin->execute(['EXPIRE', $key, 600]);
        $script = (new \ReflectionClass(RedisFullCapabilityStore::class))->getConstant('SCORE_REPLACE');
        self::assertIsString($script);
        $wire = new class ($this->admin, $key, $script) implements RedisCommandExecutorInterface {
            public bool $rival = false;
            public function __construct(private readonly RespRedisCommandExecutor $inner, private readonly string $key, private readonly string $script) {}
            public function execute(array $command): mixed
            {
                $result = $this->inner->execute($command);
                if (PHP_INT_SIZE === 4 && ! $this->rival && $command[0] === 'EVAL'
                    && OverlayWire::isScript($command, $this->script)) {
                    $this->rival = true;
                    $this->inner->execute(['HSET', $this->key, 'value', 2]);
                }
                return $result;
            }
        };
        $store = new RedisFullCapabilityStore($wire, self::NAMESPACE);
        $evaluations = 0;
        $previous = $store->transactRequest(function () use ($store, &$evaluations): mixed {
            $evaluations++;
            return $store->replaceScoreAt('f16-conflict', 5, 60, 1000);
        });
        self::assertSame(PHP_INT_SIZE === 4 ? 2 : 1, $evaluations);
        self::assertInstanceOf(\Maatify\RateLimiter\DTO\RateLimitStateDTO::class, $previous);
        self::assertSame(2, $previous->value);
        self::assertSame(990, $previous->updatedAt);
        self::assertSame('5', self::text($this->admin->execute(['HGET', $key, 'value'])));
    }

    /**
     * A deterministic real Redis zero-PTTL fixture: the Host prefixes only the fixture expiry at the script's frozen
     * Redis millisecond, then runs the unmodified claim script. No PEXPIRE/DEL permission is needed by this no-op.
     */
    public function testF15AnExistingZeroPttlClaimMarkerNeedsNoMutationPermission(): void
    {
        foreach (['resp', 'phpredis'] as $shape) {
            $this->admin->execute(['FLUSHDB']);
            $this->admin->execute(['ACL', 'LOG', 'RESET']);
            $key = $this->keyOf('score', 'f15-zero');
            $marker = $this->keyOf('reentry-claim', 'f15-zero');
            $id = str_repeat('a', 32);
            $this->admin->execute(['HSET', $key, 'value', 2, 'updatedAt', 990, 'generation', 1, 'expiresAt', 1060,
                'reentryId', $id, 'reentryValidUntil', 1060, 'reentryGeneration', 1]);
            $this->admin->execute(['EXPIRE', $key, 600]);
            $this->admin->execute(['SET', $marker, $id]);
            $this->admin->execute(['EXPIRE', $marker, 600]);
            $subject = 'f15-zero-' . bin2hex(random_bytes(4));
            $this->createUser($subject, [], ['~*']);
            $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all', '-pexpire', '-del']);
            $wire = new class ($this->host($shape, $subject)) implements RedisCommandExecutorInterface {
                public function __construct(private readonly RedisCommandExecutorInterface $inner) {}
                public function execute(array $command): mixed
                {
                    if ($command[0] === 'EVAL' && is_string($command[1]) && str_contains($command[1], 'local liveBlock = false')) {
                        $fixtureScript = "local clock = redis.call('TIME')\n"
                            . "redis.call('SET', KEYS[5], ARGV[1], 'PXAT', clock[1] .. string.format('%03d', math.floor(tonumber(clock[2]) / 1000)))\n"
                            . "if redis.call('PTTL', KEYS[5]) ~= 0 then return redis.error_reply('zero-PTTL fixture was not established') end\n"
                            . $command[1];
                        $command = [$command[0], $fixtureScript, ...array_slice($command, 2)];
                    }
                    return $this->inner->execute($command);
                }
            };
            $store = new RedisFullCapabilityStore($wire, self::NAMESPACE);
            $before = $this->keyspace();
            $this->markMonitor();
            self::assertFalse($store->claimPostPunishmentReentryAtMilliseconds('f15-zero', null, $id, '1000000'));
            $this->admin->execute(['ECHO', 'f15-zero-end']);
            $lines = $this->drainMonitor('f15-zero-end');
            $writes = array_values(array_filter($lines, static fn(string $line): bool => preg_match('/\[\d+ lua\] "(SET|PEXPIRE|PEXPIREAT|DEL|HSET|HDEL)"/', $line) === 1));
            self::assertGreaterThanOrEqual(1, count($writes));
            self::assertLessThanOrEqual(2, count($writes), 'Only fixture SET PXAT and an optional unsuccessful SET NX may execute.');
            self::assertStringContainsString('"PXAT"', $writes[0]);
            if (count($writes) === 2) {
                self::assertStringContainsString('"NX"', $writes[1], 'An unsuccessful NX is not a stored mutation.');
            }
            $after = $this->keyspace();
            unset($before[$marker], $after[$marker]);
            self::assertSame($before, $after, 'Every key except the deliberately expiring fixture marker remains exact.');
            $pttl = $this->admin->execute(['PTTL', $marker]);
            self::assertTrue($pttl === 0 || $pttl === -2, 'The fixture marker is exactly at its deadline or absent; never renewed or left without expiry.');
            self::assertSame([], $this->aclLog($subject));
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function testCase(string $name, array $case): void
    {
        /** @var array{shape: string, seed?: bool, denied?: list<string>, keys?: list<string>, hook?: string, proxy?: bool, engine?: bool} $case */
        $record = $this->observe($name, $case);
        $shape = $case['shape'];
        $expected = self::expectations()[$name . '|' . $shape] ?? self::expectations()[$name] ?? null;
        self::assertNotNull($expected, 'No expectation for ' . $name);

        $changed = array_map(static fn(string $family, string $what): string => explode(' ', $family)[0] . ':' . $what, array_keys($record['changed']), array_values($record['changed']));
        sort($changed);
        $kind = $this->kindOf($record['result']);

        self::assertSame($expected['kind'], $kind, $name . ': provenance of the outcome: ' . $record['result']);
        self::assertSame($expected['sent'], $record['sentCommit'], $name . ': whether the request reached its save');
        if ($expected['evaluations'] !== null) {
            self::assertSame($expected['evaluations'], $record['evaluations'], $name . ': evaluations of the request');
            self::assertSame($expected['steps'], $record['stepsReached'], $name . ': steps completed by the last evaluation');
        }
        // A key that is rewritten also gets a new absolute expiry when the request and its seed straddle a second boundary, so `content` and
        // `content+expiry` are one change here; the exact expiry is asserted by testASuccessfulSaveWritesTheDataAndTheLifetimes, and `expiry` alone,
        // `(WITHOUT EXPIRY)`, `DELETED` and `created` stay distinct.
        $unify = static function (array $list): array {
            $unified = [];
            foreach ($list as $change) {
                $unified[] = str_replace(':content+expiry', ':content', self::text($change));
            }

            return $unified;
        };
        self::assertSame($unify($expected['changed']), $unify($changed), $name . ': keys that changed, read from outside Lua');
        self::assertTrue($record['controlUnchanged'], $name . ': the control key outside the request state is untouched');
        self::assertSame($expected['fallback'], $record['fallbackCharged'], $name . ': the local fallback limiter was charged');
        self::assertSame($expected['signals'], $record['signals'], $name . ': failure signals emitted');
        if ($expected['engine'] !== null) {
            self::assertSame('returned ' . json_encode($expected['engine']), $record['result']);
        }

        if ($name === 'conflict then deny -hset') {
            // A real conflict comes first: the first save answers 0 (nothing written, no plan checked), the request is evaluated again, and the
            // second save is refused with NOPERM over the current state; neither attempt wrote anything beyond the competing writer's change.
            $commits = array_values(array_filter($record['wire'], static fn(string $entry): bool => str_starts_with($entry, 'commit ->')));
            self::assertCount(2, $commits, 'Two saves reached Redis.');
            self::assertSame('commit -> ok:0', $commits[0], 'The first save answered a conflict (0).');
            self::assertStringContainsString('NOPERM request commit: the account may not run', $commits[1], 'The second save was refused by the plan check.');
            self::assertSame(2, $record['evaluations'], 'Evaluated again after the conflict, not after the refusal.');
            self::assertTrue($record['writerSnapshotEqualsFinal'], 'The final keyspace equals the keyspace right after the competing writer: no write from either attempt.');
        }

        // The error class the consumer receives: the Host's own for a server error reply, never a transport failure.
        $thrown = $record['thrown'];
        if (in_array($kind, ['script', 'toplevel-command', 'toplevel-key', 'preflight'], true)) {
            self::assertSame($shape === 'resp' ? \Maatify\RateLimiter\Exception\RateLimiterException::class : \RedisException::class, $thrown);
            self::assertNotSame(BackendFailureException::class, $thrown);
            if ($kind === 'preflight') {
                // The refusal names the command and its position in the plan, never a key or a value (DEC-042).
                self::assertMatchesRegularExpression('/^thrown [^:]+: NOPERM request commit: the account may not run [A-Z]+ \(plan step \d+ of \d+\)$/', $record['result']);
            }
        } elseif ($kind === 'transport') {
            self::assertSame(BackendFailureException::class, $thrown);
        } elseif ($kind === 'unclassified') {
            // ext-redis reported a protocol error or a socket read error (which of the two varies with timing and width) on a connection it still
            // considers open: no positive evidence, so no reclassification.
            self::assertSame(\RedisException::class, $thrown);
        } else {
            self::assertNull($thrown);
        }

        // Redis' own account of the denial (ACL LOG) agrees with the provenance; a transport failure and the study variant's refusal are not in it.
        $log = $record['aclLog'];
        $reasons = [];
        foreach ($log as $entry) {
            $reasons[] = [$entry['reason'] ?? '', $entry['context'] ?? '', $entry['object'] ?? ''];
        }
        match ($kind) {
            'script' => $name === 'revoke -hgetall before verify'
                // The step was refused (GET), then the verify that follows a step error was itself refused (HGETALL): its error is the one that
                // reaches the caller, in place of the step's.
                ? self::assertSame([['command', 'lua', 'get'], ['command', 'lua', 'hgetall']], $reasons)
                : self::assertSame([['command', 'lua']], array_map(static fn(array $entry): array => [$entry[0], $entry[1]], $reasons)),
            'toplevel-command' => self::assertSame([['command', 'toplevel']], array_map(static fn(array $entry): array => [$entry[0], $entry[1]], $reasons)),
            'toplevel-key' => self::assertSame([['key', 'toplevel']], array_map(static fn(array $entry): array => [$entry[0], $entry[1]], $reasons)),
            default => self::assertSame([], $log),
        };

        // The independent MONITOR connection saw the same EVALs from the account's connection as the executor sent, except where the connection
        // was lost, and except an EVAL that ACL refused before it ran (a rejected command is not fed to MONITOR).
        $monitor = $record['monitor'];
        $sentEvals = 0;
        foreach ($record['wire'] as $entry) {
            if (preg_match('/^(step|verify|commit|eval) ->/', $entry) === 1 && ! str_contains($entry, 'NOPERM this user has no permissions')) {
                $sentEvals++;
            }
        }
        if (! str_contains($name, 'killed') && ! str_contains($name, 'lost')) {
            self::assertSame($sentEvals, $monitor['evals'], $name . ': EVALs seen by MONITOR');
        }
    }

    private function kindOf(string $result): string
    {
        if (str_starts_with($result, 'returned')) {
            return 'returned';
        }
        $message = explode(': ', $result, 2)[1] ?? $result;

        return match (true) {
            str_starts_with($message, "ERR The user executing the script can't run") => 'script',
            str_starts_with($message, "NOPERM this user has no permissions to run the") => 'toplevel-command',
            str_starts_with($message, 'NOPERM this user has no permissions to access one') => 'toplevel-key',
            str_starts_with($message, 'NOPERM request commit:') => 'preflight',
            str_contains($result, 'BackendFailureException') => 'transport',
            str_starts_with($result, 'thrown RedisException: protocol error'), str_starts_with($result, 'thrown RedisException: socket error') => 'unclassified',
            default => 'OTHER ' . $result,
        };
    }

    /**
     * D61 ACL and complete-read-set verification:
     * 1. Replaying a claim against a retained Previous marker takes the read-only
     *    no-op branch (requiring no SET/PEXPIRE/EXPIRE/DEL permission) and leaves
     *    the entire keyspace untouched.
     * 2. Denying GET fails with the exact script-command ACL refusal and leaves
     *    the keyspace untouched.
     * 3. Denying key access to the Previous marker (`KEYS[6]`) fails with the
     *    exact top-level EVAL key ACL refusal and leaves the keyspace untouched.
     * 4. Inside `transactRequest()`, `KEYS[6]` is tracked in the complete read-set
     *    so a concurrent change to the Previous marker triggers conflict retry.
     */
    public function testClaimReplayAgainstRetainedPreviousMarkerRequiresNoWriteOrExpiryAclPermission(): void
    {
        $id = str_repeat('a', 32);
        $oldKey = 'd61-acl-old';
        $newKey = 'd61-acl-new';
        $oldScore = $this->keyOf('score', $oldKey);
        $newScore = $this->keyOf('score', $newKey);
        $oldBlock = $this->keyOf('block', $oldKey);
        $newBlock = $this->keyOf('block', $newKey);
        $oldMarker = $this->keyOf('reentry-claim', $oldKey);
        $newMarker = $this->keyOf('reentry-claim', $newKey);

        $this->admin->execute(['HSET', $oldScore, 'value', '8', 'updatedAt', '990', 'generation', '1', 'expiresAt', '1060', 'reentryId', $id, 'reentryValidUntil', '1060', 'reentryGeneration', '1']);
        $this->admin->execute(['EXPIRE', $oldScore, '600']);
        $this->admin->execute(['SET', $oldMarker, $id, 'EX', '600']);
        $before = $this->keyspace();

        // 1. Read-only user (-set -pexpire -expire -del): replay returns false with exact keyspace non-mutation.
        $subject = 'd61-acl-' . bin2hex(random_bytes(5));
        $this->createUser($subject, [], ['~*']);
        $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all', '-set', '-pexpire', '-expire', '-del']);

        $store = new RedisFullCapabilityStore($this->host('resp', $subject), self::NAMESPACE);
        self::assertFalse($store->claimPostPunishmentReentryAtMilliseconds($newKey, $oldKey, $id, '1000000'));
        self::assertSame($before, $this->keyspace());
        self::assertSame([], $this->aclLog($subject));

        // 2. Denying GET fails with the exact script-command ACL error and leaves the keyspace untouched.
        $this->admin->execute(['ACL', 'SETUSER', $subject, '-get']);
        $caughtGet = null;
        try {
            $store->claimPostPunishmentReentryAtMilliseconds($newKey, $oldKey, $id, '1000000');
        } catch (\Throwable $error) {
            $caughtGet = $error;
        }
        self::assertInstanceOf(\Maatify\RateLimiter\Exception\RateLimiterException::class, $caughtGet);
        self::assertStringStartsWith("ERR The user executing the script can't run this command", $caughtGet->getMessage());
        self::assertSame($before, $this->keyspace());
        self::assertNotEmpty($this->aclLog($subject));

        // 3. Denying key access to KEYS[6] (Previous claim marker) fails at top-level EVAL key ACL with no mutation.
        $keySubject = 'd61-acl-key-' . bin2hex(random_bytes(5));
        $this->createUser($keySubject, [], ['~' . $newScore, '~' . $oldScore, '~' . $newBlock, '~' . $oldBlock, '~' . $newMarker]);
        $this->admin->execute(['ACL', 'SETUSER', $keySubject, '+@all']);
        $keyStore = new RedisFullCapabilityStore($this->host('resp', $keySubject), self::NAMESPACE);
        $caughtKey = null;
        try {
            $keyStore->claimPostPunishmentReentryAtMilliseconds($newKey, $oldKey, $id, '1000000');
        } catch (\Throwable $error) {
            $caughtKey = $error;
        }
        self::assertInstanceOf(\Maatify\RateLimiter\Exception\RateLimiterException::class, $caughtKey);
        self::assertStringStartsWith('NOPERM this user has no permissions to access one of the keys used as arguments', $caughtKey->getMessage());
        self::assertSame($before, $this->keyspace());
        self::assertNotEmpty($this->aclLog($keySubject));

        // 4. Complete read-set inside transactRequest(): concurrent removal of KEYS[6] before commit forces retry.
        $overlayStore = new RedisFullCapabilityStore($this->admin, self::NAMESPACE);
        $attempts = 0;
        $claimedAfterRetry = $overlayStore->transactRequest(function () use ($overlayStore, $newKey, $oldKey, $id, $oldMarker, &$attempts): bool {
            $attempts++;
            $claimed = $overlayStore->claimPostPunishmentReentryAtMilliseconds($newKey, $oldKey, $id, '1000000');
            if ($attempts === 1) {
                self::assertFalse($claimed);
                // Stage a held write so commit verifies the complete read-set including KEYS[6].
                $overlayStore->incrementAt('d61-acl-held-write', 60, 1, 1000);
                // Mutate KEYS[6] externally before commit; complete read-set verification must detect conflict.
                $this->admin->execute(['DEL', $oldMarker]);
            }

            return $claimed;
        });
        self::assertSame(2, $attempts, 'Concurrent change to KEYS[6] must trigger a transactRequest() conflict retry.');
        self::assertTrue($claimedAfterRetry, 'After KEYS[6] was removed, the retry sees unclaimed Previous evidence and succeeds once.');
        self::assertSame($id, $this->admin->execute(['GET', $newMarker]));
    }

    /**
     * F363-R6-01: Deterministic real-Redis zero-PTTL boundary on KEYS[6]
     * (Previous claim marker) across both resp and phpredis client shapes.
     * Matching Previous marker at PTTL == 0 returns false as a read-only no-op
     * (no PEXPIRE/DEL permission needed, no Current marker written); a foreign
     * Previous marker at PTTL == 0 neither fails nor suppresses an unclaimed
     * Previous identity.
     */
    public function testZeroPttlPreviousClaimMarkerBoundaryAcrossClientShapes(): void
    {
        foreach (['resp', 'phpredis'] as $shape) {
            // 1. Matching Previous marker at PTTL == 0 -> false, no-op without PEXPIRE/DEL, no Current marker written.
            $this->admin->execute(['FLUSHDB']);
            $this->admin->execute(['ACL', 'LOG', 'RESET']);
            $oldKey = 'd61-prev-zero-old';
            $newKey = 'd61-prev-zero-new';
            $oldScore = $this->keyOf('score', $oldKey);
            $oldMarker = $this->keyOf('reentry-claim', $oldKey);
            $newMarker = $this->keyOf('reentry-claim', $newKey);
            $id = str_repeat('a', 32);
            $this->admin->execute(['HSET', $oldScore, 'value', 2, 'updatedAt', 990, 'generation', 1, 'expiresAt', 1060,
                'reentryId', $id, 'reentryValidUntil', 1060, 'reentryGeneration', 1]);
            $this->admin->execute(['EXPIRE', $oldScore, 600]);
            $this->admin->execute(['SET', $oldMarker, $id, 'EX', 600]);

            $subject = 'd61-pz-' . bin2hex(random_bytes(4));
            $this->createUser($subject, [], ['~*']);
            $this->admin->execute(['ACL', 'SETUSER', $subject, '+@all', '-pexpire', '-del']);
            $wireMatch = new class ($this->host($shape, $subject)) implements RedisCommandExecutorInterface {
                public function __construct(private readonly RedisCommandExecutorInterface $inner) {}
                public function execute(array $command): mixed
                {
                    if ($command[0] === 'EVAL' && is_string($command[1]) && str_contains($command[1], 'local liveBlock = false')) {
                        $fixtureScript = "local clock = redis.call('TIME')\n"
                            . "redis.call('SET', KEYS[6], ARGV[1], 'PXAT', clock[1] .. string.format('%03d', math.floor(tonumber(clock[2]) / 1000)))\n"
                            . "if redis.call('PTTL', KEYS[6]) ~= 0 then return redis.error_reply('zero-PTTL previous fixture was not established') end\n"
                            . $command[1];
                        $command = [$command[0], $fixtureScript, ...array_slice($command, 2)];
                    }
                    return $this->inner->execute($command);
                }
            };
            $store = new RedisFullCapabilityStore($wireMatch, self::NAMESPACE);
            $before = $this->keyspace();
            $this->markMonitor();
            self::assertFalse($store->claimPostPunishmentReentryAtMilliseconds($newKey, $oldKey, $id, '1000000'));
            $this->admin->execute(['ECHO', 'd61-pz-end']);
            $lines = $this->drainMonitor('d61-pz-end');
            $writes = array_values(array_filter($lines, static fn(string $line): bool => preg_match('/\[\d+ lua\] "(SET|PEXPIRE|PEXPIREAT|DEL|HSET|HDEL)"/', $line) === 1));
            self::assertCount(1, $writes, 'Only the fixture SET PXAT on KEYS[6] may execute; no Current marker write or expiry.');
            self::assertStringContainsString('"PXAT"', $writes[0]);
            self::assertSame(0, $this->admin->execute(['EXISTS', $newMarker]));
            $after = $this->keyspace();
            unset($before[$oldMarker], $after[$oldMarker]);
            self::assertSame($before, $after, 'Every key except the deliberately expiring Previous fixture marker remains exact.');
            $pttl = $this->admin->execute(['PTTL', $oldMarker]);
            self::assertTrue($pttl === 0 || $pttl === -2, 'The Previous fixture marker is at its deadline or absent; never renewed.');
            self::assertSame([], $this->aclLog($subject));

            // 2. Foreign Previous marker at PTTL == 0 -> neither inconsistent error nor suppression; claims once on Current.
            $this->admin->execute(['FLUSHDB']);
            $this->admin->execute(['ACL', 'LOG', 'RESET']);
            $foreignId = str_repeat('f', 32);
            $this->admin->execute(['HSET', $oldScore, 'value', 2, 'updatedAt', 990, 'generation', 1, 'expiresAt', 1060,
                'reentryId', $id, 'reentryValidUntil', 1060, 'reentryGeneration', 1]);
            $this->admin->execute(['EXPIRE', $oldScore, 600]);
            $this->admin->execute(['SET', $oldMarker, $foreignId, 'EX', 600]);
            $subjectForeign = 'd61-pzf-' . bin2hex(random_bytes(4));
            $this->createUser($subjectForeign, [], ['~*']);
            $this->admin->execute(['ACL', 'SETUSER', $subjectForeign, '+@all']);
            $wireForeign = new class ($this->host($shape, $subjectForeign), $foreignId) implements RedisCommandExecutorInterface {
                public function __construct(private readonly RedisCommandExecutorInterface $inner, private readonly string $foreignId) {}
                public function execute(array $command): mixed
                {
                    if ($command[0] === 'EVAL' && is_string($command[1]) && str_contains($command[1], 'local liveBlock = false')) {
                        $fixtureScript = "local clock = redis.call('TIME')\n"
                            . "redis.call('SET', KEYS[6], '" . $this->foreignId . "', 'PXAT', clock[1] .. string.format('%03d', math.floor(tonumber(clock[2]) / 1000)))\n"
                            . "if redis.call('PTTL', KEYS[6]) ~= 0 then return redis.error_reply('zero-PTTL foreign previous fixture was not established') end\n"
                            . $command[1];
                        $command = [$command[0], $fixtureScript, ...array_slice($command, 2)];
                    }
                    return $this->inner->execute($command);
                }
            };
            $storeForeign = new RedisFullCapabilityStore($wireForeign, self::NAMESPACE);
            self::assertTrue($storeForeign->claimPostPunishmentReentryAtMilliseconds($newKey, $oldKey, $id, '1000000'));
            self::assertSame($id, $this->admin->execute(['GET', $newMarker]));
            self::assertSame([], $this->aclLog($subjectForeign));
        }
    }
}
