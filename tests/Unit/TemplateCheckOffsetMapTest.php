<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\OffsetMap;
use PHPUnit\Framework\TestCase;

/**
 * Where each part of a cut-down copy of a template came from (OffsetMap), cut once
 * and cut again.
 */
final class TemplateCheckOffsetMapTest extends TestCase
{
    public function testAnUncutTextIsItsOwnMap(): void
    {
        $map = OffsetMap::identity(5);

        self::assertSame(3, $map->toSource(3));
        self::assertTrue($map->keeps(4));
        self::assertSame(0, OffsetMap::identity(0)->toSource(0));
    }

    /** Cuts come in any order and may overlap, one inside another included. */
    public function testCutsInAnyOrderMayOverlap(): void
    {
        [$text, $map] = OffsetMap::identity(10)->cut('0123456789', [[6, 8], [1, 5], [2, 3]]);

        self::assertSame('0589', $text);
        self::assertSame([0, 5, 8, 9], array_map($map->toSource(...), [0, 1, 2, 3]));
    }

    public function testKeepsSaysWhichBytesAreLeft(): void
    {
        [, $map] = OffsetMap::identity(10)->cut('0123456789', [[1, 5], [6, 8]]);

        $kept = array_values(array_filter(range(0, 9), $map->keeps(...)));

        self::assertSame([0, 5, 8, 9], $kept);
    }

    /** A copy cut again still points into the template as written. */
    public function testACutCopyCanBeCutAgain(): void
    {
        [$text, $map] = OffsetMap::identity(10)->cut('0123456789', [[1, 5], [6, 8]]);
        [$text, $map] = $map->cut($text, [[1, 2]]);

        self::assertSame('089', $text);
        self::assertSame([0, 8, 9], array_map($map->toSource(...), [0, 1, 2]));
        self::assertFalse($map->keeps(5));
        self::assertTrue($map->keeps(8));
    }
}
