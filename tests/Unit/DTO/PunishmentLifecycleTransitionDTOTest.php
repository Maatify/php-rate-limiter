<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\DTO;

use Maatify\RateLimiter\DTO\BlockStateDTO;
use Maatify\RateLimiter\DTO\HardBlockCycleResultDTO;
use Maatify\RateLimiter\DTO\PostPunishmentReentryStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PunishmentLifecycleTransitionDTOTest extends TestCase
{
    public function testValidAppliedAndUnappliedCombinationsAreAcceptedWithUnchangedSerialization(): void
    {
        $unapplied = new PunishmentLifecycleTransitionDTO(false, null, null, null);
        self::assertFalse($unapplied->applied);
        self::assertNull($unapplied->cycle);
        self::assertNull($unapplied->block);
        self::assertNull($unapplied->postPunishmentReentry);
        self::assertSame([
            'applied' => false,
            'cycle' => null,
            'block' => null,
            'postPunishmentReentry' => null,
        ], $unapplied->jsonSerialize());
        self::assertSame(
            '{"applied":false,"cycle":null,"block":null,"postPunishmentReentry":null}',
            json_encode($unapplied, JSON_THROW_ON_ERROR),
        );

        $cycle = new HardBlockCycleResultDTO(true, 1, false, 0);
        $block = new BlockStateDTO(2, 1_700_000_060);
        $reentry = new PostPunishmentReentryStateDTO(str_repeat('a', 32), 1_700_086_400);
        $applied = new PunishmentLifecycleTransitionDTO(true, $cycle, $block, $reentry);
        self::assertTrue($applied->applied);
        self::assertSame($cycle, $applied->cycle);
        self::assertSame($block, $applied->block);
        self::assertSame($reentry, $applied->postPunishmentReentry);
        self::assertSame([
            'applied' => true,
            'cycle' => $cycle,
            'block' => $block,
            'postPunishmentReentry' => $reentry,
        ], $applied->jsonSerialize());
        self::assertSame(
            json_encode([
                'applied' => true,
                'cycle' => [
                    'newCycle' => true,
                    'cycleCount' => 1,
                    'pauseActivated' => false,
                    'pauseUntil' => 0,
                ],
                'block' => [
                    'level' => 2,
                    'expiresAt' => 1_700_000_060,
                ],
                'postPunishmentReentry' => [
                    'id' => str_repeat('a', 32),
                    'validUntil' => 1_700_086_400,
                ],
            ], JSON_THROW_ON_ERROR),
            json_encode($applied, JSON_THROW_ON_ERROR),
        );
    }

    /** @return iterable<string, array{bool, bool, bool, bool}> */
    public static function invalidCombinations(): iterable
    {
        // applied=false with any non-null field (7 invalid combinations out of 8)
        yield 'false with cycle only' => [false, true, false, false];
        yield 'false with block only' => [false, false, true, false];
        yield 'false with reentry only' => [false, false, false, true];
        yield 'false with cycle+block' => [false, true, true, false];
        yield 'false with cycle+reentry' => [false, true, false, true];
        yield 'false with block+reentry' => [false, false, true, true];
        yield 'false with all present' => [false, true, true, true];
        // applied=true with any null field (7 invalid combinations out of 8)
        yield 'true with none' => [true, false, false, false];
        yield 'true with cycle only' => [true, true, false, false];
        yield 'true with block only' => [true, false, true, false];
        yield 'true with reentry only' => [true, false, false, true];
        yield 'true with cycle+block' => [true, true, true, false];
        yield 'true with cycle+reentry' => [true, true, false, true];
        yield 'true with block+reentry' => [true, false, true, true];
    }

    #[DataProvider('invalidCombinations')]
    public function testInvalidPresenceCombinationsAreRejected(bool $applied, bool $hasCycle, bool $hasBlock, bool $hasReentry): void
    {
        $cycle = $hasCycle ? new HardBlockCycleResultDTO(true, 1, false, 0) : null;
        $block = $hasBlock ? new BlockStateDTO(2, 1_700_000_060) : null;
        $reentry = $hasReentry ? new PostPunishmentReentryStateDTO(str_repeat('a', 32), 1_700_086_400) : null;

        $this->expectException(RateLimiterException::class);
        $this->expectExceptionMessage('Applied lifecycle transitions require all state results, and unapplied transitions require none.');
        new PunishmentLifecycleTransitionDTO($applied, $cycle, $block, $reentry);
    }
}
