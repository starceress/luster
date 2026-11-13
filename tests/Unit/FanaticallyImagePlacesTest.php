<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyImagePlaces;
use PHPUnit\Framework\TestCase;

/**
 * Where each kind of Fanatically picture is looked for, in what order, and what
 * a saved value Luster can't use looks like.
 */
final class FanaticallyImagePlacesTest extends TestCase
{
    public function testAListingLooksWhereFanaticallyShowsItFirst(): void
    {
        $where = FanaticallyImagePlaces::listing('images/listings/moon.png');
        self::assertSame(['images/listings/moon.png', 'images/moon.png'], $where->places, 'The same place twice is tried once');
        self::assertNull($where->bare);
        self::assertSame('moon.png', $where->looseName());

        $typed = FanaticallyImagePlaces::listing('pics/old/moon.png');
        self::assertSame(['pics/old/moon.png', 'images/listings/moon.png', 'images/moon.png'], $typed->places);
    }

    public function testABareValueIsAnExactPlaceButNeverAZipPlace(): void
    {
        $where = FanaticallyImagePlaces::listing('button.png');
        self::assertSame(['button.png', 'images/listings/button.png', 'images/button.png'], $where->places);
        self::assertSame('button.png', $where->bare);
        self::assertSame(['images/listings/button.png', 'images/button.png'], $where->zipPlaces());
        self::assertSame('button.png', $where->looseName());
    }

    public function testAnAffiliatesOwnFoldersComeBeforeItsBareValue(): void
    {
        $where = FanaticallyImagePlaces::affiliate('button.png', [3, 7, 0]);
        self::assertSame([
            'images/affiliates/3/button.png', 'images/affiliates/7/button.png', 'images/affiliates/0/button.png',
            'images/affiliates/button.png', 'images/button.png', 'button.png',
        ], $where->places);

        $stored = FanaticallyImagePlaces::affiliate('images/affiliates/3/aff_1.png', [3]);
        self::assertSame('images/affiliates/3/aff_1.png', $stored->places[0], 'A saved path is tried first');
        self::assertNull($stored->bare);
    }

    public function testURLModeKeepsOneTryForTheBareValue(): void
    {
        $where = FanaticallyImagePlaces::affiliate('button.png', [3, 7, 9]);
        self::assertCount(7, $where->places);
        self::assertSame([
            'images/affiliates/3/button.png', 'images/affiliates/7/button.png', 'images/affiliates/9/button.png', 'button.png',
        ], $where->urlPlaces());

        // Within the limit, nothing is dropped; a listing's bare value is first anyway.
        self::assertSame(['button.png', 'images/listings/button.png', 'images/button.png'], FanaticallyImagePlaces::listing('button.png')->urlPlaces());
        $codes = FanaticallyImagePlaces::code('c.png', 4, '');
        self::assertLessThanOrEqual(FanaticallyImagePlaces::MAX_URL_TRIES, count($codes->urlPlaces()));
    }

    public function testACodeLooksInItsSizeFolderOrOtherWhenItHasNoSize(): void
    {
        self::assertSame(
            ['images/codes/4/88x31/c.png', 'images/codes/4/c.png', 'images/codes/c.png'],
            FanaticallyImagePlaces::code('c.png', 4, '88x31')->places,
        );
        self::assertSame(
            ['images/codes/4/other/c.png', 'images/codes/4/c.png', 'images/codes/c.png'],
            FanaticallyImagePlaces::code('c.png', 4, '')->places,
        );
        self::assertSame('images/codes/0/50x50/c.png', FanaticallyImagePlaces::code('c.png', 0, '50x50')->places[0], 'Collective codes are listing 0');
        self::assertSame('images/codes/4/8831/c.png', FanaticallyImagePlaces::code('c.png', 4, '88/../31')->places[0], 'A size label never leaves its folder');
    }

    public function testJoinedAndWishesHaveTheirOwnFolders(): void
    {
        self::assertSame(['j.png', 'images/joined/j.png', 'images/j.png'], FanaticallyImagePlaces::joined('j.png')->places);
        self::assertSame(['w.png', 'images/wishlist/w.png', 'images/w.png'], FanaticallyImagePlaces::wish('w.png')->places);
    }

    public function testAFullAddressIsKeptAsItIs(): void
    {
        $where = FanaticallyImagePlaces::listing('https://host.test/pics/moon.png');
        self::assertSame('https://host.test/pics/moon.png', $where->address);
        self::assertSame([], $where->places);
        self::assertNull($where->refused);
    }

    /** @return array<string, array{0: string}> */
    public static function unusable(): array
    {
        return [
            'javascript'      => ['javascript:alert(1)'],
            'file address'    => ['file:///etc/passwd'],
            'ftp'             => ['ftp://host.test/x.png'],
            'a drive letter'  => ['C:/pics/x.png'],
            'up a folder'     => ['images/../../secret.png'],
            'a NUL'           => ["x\0.png"],
            'far too long'    => [str_repeat('a/', 130) . 'x.png'],
        ];
    }

    /** @dataProvider unusable */
    public function testAValueLusterCantUseIsRefused(string $stored): void
    {
        $where = FanaticallyImagePlaces::listing($stored);
        self::assertNotNull($where->refused, $stored);
        self::assertSame([], $where->places);
        self::assertNull($where->address);
    }

    public function testBackslashesAndDotsAreTidied(): void
    {
        self::assertSame('images/listings/moon.png', FanaticallyImagePlaces::listing('.\\images\\listings\\.\\moon.png')->places[0]);
        self::assertSame('images/listings/moon.png', FanaticallyImagePlaces::listing('/images//listings/moon.png')->places[0]);
    }

    public function testAnEmptyValueHasNothingToLookFor(): void
    {
        self::assertTrue(FanaticallyImagePlaces::listing('  ')->isEmpty());
        self::assertTrue(FanaticallyImagePlaces::code('', 1, '88x31')->isEmpty());
        self::assertFalse(FanaticallyImagePlaces::listing('x.png')->isEmpty());
    }
}
