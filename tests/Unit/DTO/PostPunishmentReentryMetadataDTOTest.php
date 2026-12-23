<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\DTO;

use Maatify\RateLimiter\DTO\PostPunishmentReentryMetadataDTO;
use PHPUnit\Framework\TestCase;

final class PostPunishmentReentryMetadataDTOTest extends TestCase
{
    public function testItExposesOnlyTheOpaqueIdentityAndTheValidityBoundary(): void
    {
        $id = '0123456789abcdef0123456789abcdef';
        $metadata = new PostPunishmentReentryMetadataDTO($id, 123);

        self::assertSame($id, $metadata->id);
        self::assertSame(123, $metadata->validUntil);
        self::assertSame(['id' => $id, 'validUntil' => 123], get_object_vars($metadata));
        self::assertSame(['id' => $id, 'validUntil' => 123], $metadata->jsonSerialize());
    }
}
