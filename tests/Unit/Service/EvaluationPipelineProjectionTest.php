<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Service;

use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use PHPUnit\Framework\TestCase;

final class EvaluationPipelineProjectionTest extends TestCase
{
    public function testD101WithoutDroppedK4ContributionRemovesAccountScopeFromMixedCandidate(): void
    {
        $method = new \ReflectionMethod(EvaluationPipeline::class, 'withoutDroppedK4Contribution');
        $pipeline = (new \ReflectionClass(EvaluationPipeline::class))->newInstanceWithoutConstructor();

        $mixed = [
            'decision' => RateLimitResultDTO::DECISION_HARD_BLOCK,
            'level' => 2,
            'retryAfter' => 60,
            'source' => 'score_update',
            'persistence' => [
                ['key' => 'k4-key', 'previousKey' => null, 'level' => 2, 'duration' => 60, 'retryAfter' => 60],
                ['key' => 'k5-key', 'previousKey' => null, 'level' => 1, 'duration' => 15, 'retryAfter' => 600],
            ],
            'scopes' => ['account', 'device'],
        ];
        $independentAccount = [
            'decision' => RateLimitResultDTO::DECISION_SOFT_BLOCK,
            'level' => 1,
            'retryAfter' => 300,
            'source' => 'existing_score',
            'persistence' => [],
            'scopes' => ['account'],
        ];

        /** @var list<array{decision: string, level: int, retryAfter: int, source: string, persistence: list<array{key: string, previousKey: ?string, level: int, duration: int, retryAfter: int}>, scopes: list<string>}> $result */
        $result = $method->invoke($pipeline, [$mixed, $independentAccount], ['k4-key']);

        self::assertCount(2, $result);
        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $result[0]['decision']);
        self::assertSame(1, $result[0]['level']);
        self::assertSame(600, $result[0]['retryAfter']);
        self::assertSame(['device'], $result[0]['scopes']);
        self::assertSame(['account'], $result[1]['scopes']);
    }

    public function testD102DeviceScopedOnlyPreservesK5DecayRetryAfterInsteadOfLadderDuration(): void
    {
        $method = new \ReflectionMethod(EvaluationPipeline::class, 'deviceScopedOnly');
        $pipeline = (new \ReflectionClass(EvaluationPipeline::class))->newInstanceWithoutConstructor();

        $mixed = [
            'decision' => RateLimitResultDTO::DECISION_HARD_BLOCK,
            'level' => 2,
            'retryAfter' => 60,
            'source' => 'score_update',
            'persistence' => [
                ['key' => 'k4-key', 'previousKey' => null, 'level' => 2, 'duration' => 60, 'retryAfter' => 60],
                ['key' => 'k5-key', 'previousKey' => null, 'level' => 1, 'duration' => 15, 'retryAfter' => 600],
            ],
            'scopes' => ['account', 'device'],
        ];

        /** @var list<array{decision: string, level: int, retryAfter: int, source: string, persistence: list<array{key: string, previousKey: ?string, level: int, duration: int, retryAfter: int}>, scopes: list<string>}> $result */
        $result = $method->invoke($pipeline, [$mixed], ['k4' => 'k4-key', 'k5' => 'k5-key'], []);

        self::assertCount(1, $result);
        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $result[0]['decision']);
        self::assertSame(1, $result[0]['level']);
        self::assertSame(600, $result[0]['retryAfter']);
        self::assertSame(['device'], $result[0]['scopes']);
    }
}
