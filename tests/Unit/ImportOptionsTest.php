<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportOptions;
use PHPUnit\Framework\TestCase;

/**
 * ImportOptions::fromPost() image-mode auto-detection. Enthusiast, Listing
 * Admin, Fanatically, and CodeSort all read image folder/URL settings from
 * the source database itself, so the wizard hides the manual "import
 * images?" checkbox for them and expects imageMode to come out 'auto'
 * without import_images ever being posted.
 */
final class ImportOptionsTest extends TestCase
{
    /** @dataProvider alwaysAutoSources */
    public function testSourcesWithOwnImageSettingsDefaultToAutoModeWithoutOptIn(string $source): void
    {
        $opts = ImportOptions::fromPost(['source' => $source]);

        self::assertSame('auto', $opts->imageMode);
    }

    public static function alwaysAutoSources(): array
    {
        return [
            'enthusiast'    => ['enthusiast'],
            'listing-admin' => ['listing-admin'],
            'fanatically'   => ['fanatically'],
            'codesort'      => ['codesort'],
        ];
    }

    public function testSourceWithoutOwnImageSettingsStaysBlankWithoutOptIn(): void
    {
        $opts = ImportOptions::fromPost(['source' => 'fanupdate']);

        self::assertSame('', $opts->imageMode);
    }

    /**
     * No Options page has had a "Migrate images" switch since every source that brings
     * images over became automatic, so an old import_images value changes nothing.
     */
    public function testSourcesWithoutImagesIgnoreAnOldOptIn(): void
    {
        foreach (['fanupdate', 'bellabuffs'] as $source) {
            $opts = ImportOptions::fromPost(['source' => $source, 'import_images' => '1']);

            self::assertSame('', $opts->imageMode, $source);
        }
    }

    public function testZipPathTakesPrecedenceOverAutoSources(): void
    {
        $opts = ImportOptions::fromPost(['source' => 'codesort', '_zip_path' => '/tmp/upload.zip']);

        self::assertSame('zip', $opts->imageMode);
    }

    public function testCodeSortSourceIdAndMatchOptionAreReadForCodeSortOnly(): void
    {
        $post = ['cs_source_id' => ' old-codes ', 'cs_match_earlier' => '1'];

        $codesort = ImportOptions::fromPost(['source' => 'codesort'] + $post);
        self::assertSame('old-codes', $codesort->csSourceId);
        self::assertTrue($codesort->csMatchEarlier);

        $unticked = ImportOptions::fromPost(['source' => 'codesort']);
        self::assertSame('', $unticked->csSourceId);
        self::assertFalse($unticked->csMatchEarlier);

        $other = ImportOptions::fromPost(['source' => 'listing-admin'] + $post);
        self::assertSame('', $other->csSourceId);
        self::assertFalse($other->csMatchEarlier);
    }

    public function testFanaticallySourceIdAndMatchOptionAreReadForFanaticallyOnly(): void
    {
        $post = ['fn_source_id' => ' old-site ', 'fn_match_earlier' => '1'];

        $fanatically = ImportOptions::fromPost(['source' => 'fanatically'] + $post);
        self::assertSame('old-site', $fanatically->fnSourceId);
        self::assertTrue($fanatically->fnMatchEarlier);

        $unticked = ImportOptions::fromPost(['source' => 'fanatically']);
        self::assertSame('', $unticked->fnSourceId);
        self::assertFalse($unticked->fnMatchEarlier);

        $other = ImportOptions::fromPost(['source' => 'codesort'] + $post);
        self::assertSame('', $other->fnSourceId);
        self::assertFalse($other->fnMatchEarlier);
    }
}
