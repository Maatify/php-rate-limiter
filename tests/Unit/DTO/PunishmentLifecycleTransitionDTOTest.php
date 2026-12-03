<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\DTO;

use Maatify\RateLimiter\DTO\BlockStateDTO;
use Maatify\RateLimiter\DTO\HardBlockCycleResultDTO;
use Maatify\RateLimiter\DTO\PostPunishmentReentryStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PunishmentLifecycleTransitionDTOTest extends TestCase
{
    public function testValidAppliedAndUnappliedCombinationsAreAccepted(): void
    {
        $unapplied = new PunishmentLifecycleTransitionDTO(false, null, null, null);
        self::assertFalse($unapplied->applied);
        self::assertSame(['applied' => false, 'cycle' => null, 'block' => null, 'postPunishmentReentry' => null], $unapplied->jsonSerialize());

        $cycle = new HardBlockCycleResultDTO(true, 1, false, 0);
        $block = new BlockStateDTO(2, 1_700_000_060);
        $reentry = new PostPunishmentReentryStateDTO(str_repeat('a', 32), 1_700_086_400);
        $applied = new PunishmentLifecycleTransitionDTO(true, $cycle, $block, $reentry);
        self::assertTrue($applied->applied);
        self::assertSame($block, $applied->block);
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

        $this->expectException(\InvalidArgumentException::class);
        new PunishmentLifecycleTransitionDTO($applied, $cycle, $block, $reentry);
    }
}
