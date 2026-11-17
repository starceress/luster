<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\TemplateRescueScope;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\SuccessRenderer;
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

        self::assertSame([1 => ['stats_template' => true]], TemplateRescueScope::sameAsSiteWide($rows, self::COLUMNS), 'Only against the site-wide row for the same template');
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
        self::assertSame(SuccessRenderer::defaultListingTemplate(), TemplateRescueScope::standardText('success_template'));
        self::assertContains('success_template', TemplateRescueScope::PIN_RENDERS_THE_SAME, 'Its default gives each moment\'s built-in sentence, as nothing saved does');

        $this->expectException(\InvalidArgumentException::class);
        TemplateRescueScope::standardText('owned_template');
    }

    // -----------------------------------------------------------------------
    // The Success Message: one per place, from the row that carries it
    // -----------------------------------------------------------------------

    private const WITH_SUCCESS = ['join_form_template', 'success_template'];

    /**
     * A form row carrying its place's Success Message.
     *
     * @return array<string, mixed>
     */
    private static function carrier(int $id, string $level, ?string $folder, string $kind, string $formState, string $successState, string $sha = 'm'): array
    {
        return self::row($id, $level, $folder, $kind, $formState) + ['success' => [
            'importable'        => $successState === 'import',
            'stock'             => $successState === 'stock',
            'translated_sha256' => $sha,
        ]];
    }

    public function testEachFolderHasOneSuccessEntryFromItsCarrierAndOneForEachUnreadablePage(): void
    {
        $rows = [
            self::carrier(0, 'site', null, 'join.php', 'import', 'import'),
            // A refused form page still carries a message that comes over (C1).
            self::carrier(1, 'listing', 'moon', 'join.php', 'refused', 'import'),
            self::row(2, 'listing', 'moon', 'update.php', 'stock'),
            self::carrier(3, 'listing', 'sky', 'delete.php', 'refused', 'stock'),
        ];
        $rejected = [['path' => 'star/templates/lostpass.php', 'reason' => 'Not plain text.', 'kind' => 'lostpass.php', 'level' => 'listing', 'folder' => 'star']];

        self::assertSame([
            ['folder' => 'moon', 'column' => 'success_template', 'state' => 'import', 'path' => 'moon/templates/join.php'],
            ['folder' => 'moon', 'column' => 'join_form_template', 'state' => 'refused', 'path' => 'moon/templates/join.php'],
            ['folder' => 'sky', 'column' => 'success_template', 'state' => 'stock', 'path' => 'sky/templates/delete.php'],
            ['folder' => 'star', 'column' => 'success_template', 'state' => 'refused', 'path' => 'star/templates/lostpass.php'],
        ], TemplateRescueScope::listingFiles($rows, $rejected, self::WITH_SUCCESS), 'update.php carries nothing; delete.php has no form template; lostpass.php has no Reset template here');
        self::assertSame(['id' => 0, 'sha' => 'm'], TemplateRescueScope::siteWide($rows, self::WITH_SUCCESS)['success_template']);

        $pins = TemplateRescueScope::pins($rows, $rejected, ['moon' => 1, 'sky' => 2, 'star' => 3], self::WITH_SUCCESS);
        self::assertSame([2, 3], array_keys($pins['success_template']), 'Moon\'s message is its own row');
        self::assertSame(TemplateRescueScope::STOCK, $pins['success_template'][2]['kind']);
        self::assertSame(TemplateRescueScope::CURRENT, $pins['success_template'][3]['kind']);
        self::assertSame(['success_template' => ['moon', 'sky', 'star']], array_intersect_key(
            TemplateRescueScope::foldersDeciding($rows, $rejected, self::WITH_SUCCESS),
            ['success_template' => true],
        ));
    }

    public function testWithoutTheSuccessColumnNothingCountsForIt(): void
    {
        $rows = [
            self::carrier(0, 'site', null, 'join.php', 'import', 'import'),
            self::carrier(1, 'listing', 'moon', 'join.php', 'import', 'import'),
        ];

        self::assertArrayNotHasKey('success_template', TemplateRescueScope::siteWide($rows, self::COLUMNS));
        self::assertSame(['join_form_template'], array_unique(array_column(TemplateRescueScope::listingFiles($rows, [], self::COLUMNS), 'column')));
    }

    public function testSameAsSiteWideIsPerTemplate(): void
    {
        $rows = [
            self::carrier(0, 'site', null, 'join.php', 'import', 'import', 'site-message'),
            self::carrier(1, 'listing', 'alpha', 'join.php', 'import', 'import', 'other-message'),
            self::carrier(2, 'listing', 'beta', 'join.php', 'import', 'import', 'site-message'),
            self::carrier(3, 'listing', 'gamma', 'join.php', 'refused', 'import', 'site-message'),
            self::carrier(4, 'listing', 'delta', 'join.php', 'import', 'refused', 'site-message'),
        ];
        $rows[2]['translated_sha256'] = 'other-form';

        self::assertSame([
            1 => ['join_form_template' => true],
            2 => ['success_template' => true],
            3 => ['success_template' => true],
            4 => ['join_form_template' => true],
        ], TemplateRescueScope::sameAsSiteWide($rows, self::WITH_SUCCESS), 'A message that can\'t come over is never "the same"');
    }
}
