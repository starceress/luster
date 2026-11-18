<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportDate;
use PHPUnit\Framework\TestCase;

/** Old scripts' "no date" values and impossible dates become no date; real ones stay. */
final class ImportDateTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function dates(): array
    {
        return [
            'a date'                => ['2010-02-03', '2010-02-03'],
            'a date and a time'     => ['2010-02-03 14:05:00', '2010-02-03'],
            'spaces around it'      => [' 2010-02-03 ', '2010-02-03'],
            'nothing'               => [null, null],
            'blank'                 => ['', null],
            '0000-00-00'            => ['0000-00-00', null],
            '0000-00-00 00:00:00'   => ['0000-00-00 00:00:00', null],
            '1970-01-01'            => ['1970-01-01', null],
            'day zero'              => ['2009-05-00', null],
            'February 30th'         => ['2024-02-30', null],
            'not a date'            => ['last spring', null],
            'another order'         => ['03/02/2010', null],
            'a leap day'            => ['2024-02-29', '2024-02-29'],
        ];
    }

    /** @dataProvider dates */
    public function testNormalize(mixed $raw, ?string $expected): void
    {
        self::assertSame($expected, ImportDate::normalize($raw));
    }
}
