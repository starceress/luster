<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\TemplateRescueScope;
use Luster\Repositories\ListingSettingsRepo;
use PHPUnit\Framework\TestCase;

/**
 * How a site-wide template saved as the Global Template reaches each listing: the
 * pins, decided from the preview's rows alone.
 */
final class TemplateRescueScopeTest extends TestCase
{
    private const COLUMNS = ['stats_template', 'join_form_template', 'affiliates_section_template'];

    /** @return array<string, mixed> */
    private static function row(int $id, string $level, ?string $folder, string $kind, string $state, string $sha = 'aaa'): array
    {
        $import = $state === 'import';

        return [
            'id'                  => $id,
            'level'               => $level,
            'folder'              => $folder,
            'kind'                => $kind,
            'category'            => 'display',
            'known'               => $state !== 'unknown',
            'stock'               => $state === 'stock',
            'importable'          => $import,
            'target_template_key' => $import ? ['stats.php' => 'stats_template', 'join.php' => 'join_form_template'][$kind] : null,
            'translated_sha256'   => $sha,
            'source_path'         => ($folder === null ? 'templates/display/' : $folder . '/templates/') . $kind,
        ];
    }

    public function testEachListingIsPinnedForWhatItsFolderHeld(): void
    {
        $rows = [
            self::row(0, 'site', null, 'stats.php', 'import', 'site'),
            self::row(1, 'listing', 'moon', 'stats.php', 'stock'),
            self::row(2, 'listing', 'star', 'stats.php', 'refused'),
            self::row(3, 'listing', 'sky', 'stats.php', 'import', 'sky'),
            self::row(4, 'listing', 'unmatched', 'stats.php', 'stock'),
            self::row(5, 'listing', 'mixed', 'stats.php', 'stock'),
            self::row(6, 'listing', 'mixed2', 'stats.php', 'refused'),
            self::row(7, 'listing', 'odd', 'joined.php', 'unknown'),
        ];
        $rejected = [['path' => 'cloud/templates/stats.php', 'reason' => 'Not plain text.', 'kind' => 'stats.php', 'level' => 'listing', 'folder' => 'cloud']];
        $matched  = ['moon' => 1, 'star' => 2, 'sky' => 3, 'mixed' => 5, 'mixed2' => 5, 'cloud' => 6, 'odd' => 7];

        $pins = TemplateRescueScope::pins($rows, $rejected, $matched, self::COLUMNS);

        self::assertSame(['stats_template'], array_keys($pins));
        self::assertSame([1, 2, 5, 6], array_keys($pins['stats_template']), 'Sky translates (its own row); unmatched and unknown folders count for nothing');
        self::assertSame(TemplateRescueScope::STOCK, $pins['stats_template'][1]['kind']);
        self::assertSame(TemplateRescueScope::CURRENT, $pins['stats_template'][2]['kind']);
        self::assertSame(TemplateRescueScope::CURRENT, $pins['stats_template'][5]['kind'], 'One of its two folders can\'t come over');
        self::assertSame(['mixed/templates/stats.php', 'mixed2/templates/stats.php'], $pins['stats_template'][5]['paths']);
        self::assertSame(TemplateRescueScope::CURRENT, $pins['stats_template'][6]['kind'], 'Unreadable is "can\'t come over"');
    }

    public function testNoSiteWideTemplateThatImportsMeansNoPins(): void
    {
        $rows = [
            self::row(0, 'site', null, 'stats.php', 'stock'),
            self::row(1, 'listing', 'moon', 'stats.php', 'refused'),
            self::row(2, 'listing', 'moon', 'join.php', 'stock'),
        ];

        self::assertSame([], TemplateRescueScope::pins($rows, [], ['moon' => 1], self::COLUMNS));
        self::assertSame([], TemplateRescueScope::siteWide($rows, self::COLUMNS));
    }

    public function testAListingRowTheSameAsTheSiteWideOneIsMarked(): void
    {
        $rows = [
            self::row(0, 'site', null, 'stats.php', 'import', 'same'),
            self::row(1, 'listing', 'sun', 'stats.php', 'import', 'same'),
            self::row(2, 'listing', 'sky', 'stats.php', 'import', 'other'),
            self::row(3, 'listing', 'moon', 'join.php', 'import', 'same'),
        ];

        self::assertSame([1 => true], TemplateRescueScope::sameAsSiteWide($rows, self::COLUMNS), 'Only against the site-wide row for the same template');
    }

    public function testTheFilesThatMatterForPinsAreListedWithWhatTheyCanDo(): void
    {
        $rows = [
            self::row(0, 'site', null, 'stats.php', 'import'),
            self::row(1, 'listing', 'moon', 'stats.php', 'stock'),
            self::row(2, 'listing', 'moon', 'members.php', 'refused'),
            self::row(3, 'listing', 'sky', 'join.php', 'import'),
        ];
        $rejected = [['path' => 'x', 'reason' => 'r', 'kind' => 'stats.php', 'level' => 'site', 'folder' => null]];

        self::assertSame([
            ['folder' => 'moon', 'column' => 'stats_template', 'state' => 'stock', 'path' => 'moon/templates/stats.php'],
            ['folder' => 'sky', 'column' => 'join_form_template', 'state' => 'import', 'path' => 'sky/templates/join.php'],
        ], TemplateRescueScope::listingFiles($rows, $rejected, self::COLUMNS), 'members.php has no listing template here; a site-wide reject isn\'t a listing file');
    }

    public function testEveryFolderWithItsOwnVersionDecidesAGlobalTemplate(): void
    {
        $rows = [
            self::row(0, 'site', null, 'stats.php', 'import'),
            self::row(1, 'listing', 'moon', 'stats.php', 'stock'),
            self::row(2, 'listing', 'star', 'stats.php', 'refused'),
            self::row(3, 'listing', 'sky', 'stats.php', 'import'),
            self::row(4, 'listing', '12', 'stats.php', 'stock'),
            self::row(5, 'listing', 'moon', 'join.php', 'import'),
            self::row(6, 'listing', 'odd', 'joined.php', 'unknown'),
        ];
        $rejected = [['path' => 'cloud/templates/stats.php', 'reason' => 'Not plain text.', 'kind' => 'stats.php', 'level' => 'listing', 'folder' => 'cloud']];

        self::assertSame(
            ['stats_template' => ['moon', 'star', 'sky', '12', 'cloud']],
            TemplateRescueScope::foldersDeciding($rows, $rejected, self::COLUMNS),
            'Whatever the file can do, unreadable included; Join has no site-wide version that imports; a folder called 12 stays a name',
        );
        self::assertSame([], TemplateRescueScope::foldersDeciding(array_slice($rows, 1), $rejected, self::COLUMNS), 'No site-wide template, nothing to decide');
    }

    public function testAStockPinSavesLusterStandardTemplate(): void
    {
        self::assertSame(ListingSettingsRepo::defaultStatsTemplate(), TemplateRescueScope::standardText('stats_template'));
        self::assertSame(ListingSettingsRepo::defaultJoinFormTemplate(), TemplateRescueScope::standardText('join_form_template'));

        $this->expectException(\InvalidArgumentException::class);
        TemplateRescueScope::standardText('owned_template');
    }
}
