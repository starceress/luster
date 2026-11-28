<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportFailure;
use Luster\Import\ImportResult;
use Luster\Import\TemplateCoverage;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\TemplateRevisionRepo;
use PHPUnit\Framework\TestCase;

/**
 * What a template import saved (TemplateCoverage), kept with its history row: made
 * from the import's own record, read back strictly, and asked which listings it
 * reached and whether it saved anything site-wide.
 */
final class TemplateCoverageTest extends TestCase
{
    /** @return array{0: array<string, array<string, mixed>>, 1: array<string, mixed>} */
    private static function anImport(): array
    {
        $destinations = [
            'listing:12:stats_template'          => ['id' => 'listing:12:stats_template', 'type' => 'listing', 'key' => 'stats_template', 'scope' => 12, 'candidates' => [1]],
            'listing:13:stats_template'          => ['id' => 'listing:13:stats_template', 'type' => 'listing', 'key' => 'stats_template', 'scope' => 13, 'candidates' => [2]],
            'site:listing_default_stats_template' => ['id' => 'site:listing_default_stats_template', 'type' => 'site', 'key' => 'listing_default_stats_template', 'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'candidates' => [3]],
            'email:collective:approval'          => ['id' => 'email:collective:approval', 'type' => 'email', 'key' => 'approval', 'scope' => EmailTemplateRepo::COLLECTIVE_ID, 'candidates' => [4]],
        ];
        $imported = [
            'saved'   => [
                'listing:12:stats_template'           => ['row' => 1, 'label' => 'Moon: Stats'],
                'site:listing_default_stats_template' => ['row' => 3, 'label' => 'Global Templates: Stats'],
                'no:such:destination'                 => ['row' => 9, 'label' => 'gone'],
            ],
            'skipped' => ['listing:13:stats_template' => ['row' => 2, 'label' => 'Sun: Stats']],
            'pinned'  => [],
        ];
        return [$destinations, $imported];
    }

    public function testItsMadeFromTheImportsRecordAndReadsBack(): void
    {
        [$destinations, $imported] = self::anImport();

        $coverage = TemplateCoverage::ofImport($destinations, $imported);
        $again    = TemplateCoverage::fromJson($coverage->toJson());

        self::assertSame([
            ['type' => 'listing', 'key' => 'stats_template', 'scope' => 12, 'label' => 'Moon: Stats'],
            ['type' => 'site', 'key' => 'listing_default_stats_template', 'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'label' => 'Global Templates: Stats'],
        ], $again->saved, 'a destination the import no longer knows is left out');
        self::assertSame([['type' => 'listing', 'key' => 'stats_template', 'scope' => 13, 'label' => 'Sun: Stats']], $again->sameAsGlobal);
        self::assertSame([12 => ['stats_template'], 13 => ['stats_template']], $again->listings());
        self::assertTrue($again->siteWide());
        self::assertTrue($again->globalTemplates());
    }

    public function testAnEmailOrACollectivePageIsSiteWideButNotAGlobalTemplate(): void
    {
        $email = new TemplateCoverage([['type' => 'email', 'key' => 'approval', 'scope' => EmailTemplateRepo::COLLECTIVE_ID, 'label' => 'Collective email: Approval']]);
        self::assertTrue($email->siteWide());
        self::assertFalse($email->globalTemplates());
        self::assertSame([], $email->listings());

        $listingOnly = new TemplateCoverage([['type' => 'listing', 'key' => 'stats_template', 'scope' => 5, 'label' => 'Moon: Stats']]);
        self::assertFalse($listingOnly->siteWide());
    }

    /** @return array<string, array{0: string}> */
    public static function damage(): array
    {
        $entry = '{"type":"listing","key":"stats_template","scope":5,"label":"Moon: Stats"}';
        return [
            'not JSON'              => ['{'],
            'another format'        => ['{"format":2,"saved":[]}'],
            'no format'             => ['{"saved":[]}'],
            'no saved list'         => ['{"format":1}'],
            'a saved list of null'  => ['{"format":1,"saved":null}'],
            'saved as a map'        => ['{"format":1,"saved":{"a":' . $entry . '}}'],
            'an unknown kind'       => ['{"format":1,"saved":[{"type":"page","key":"x","scope":1,"label":"x"}]}'],
            'a scope as text'       => ['{"format":1,"saved":[{"type":"listing","key":"x","scope":"5","label":"x"}]}'],
            'no label'              => ['{"format":1,"saved":[{"type":"listing","key":"x","scope":5}]}'],
            'same as global null'   => ['{"format":1,"saved":[' . $entry . '],"same_as_global":null}'],
            'a list, not an object' => ['[1,2]'],
        ];
    }

    /** @dataProvider damage */
    public function testDamagedCoverageIsRefused(string $json): void
    {
        try {
            TemplateCoverage::fromJson($json);
            self::fail('Damaged coverage was read.');
        } catch (ImportFailure $e) {
            self::assertSame(ImportResult::UNREADABLE, $e->getMessage());
        }
    }

    public function testSameAsGlobalIsOptional(): void
    {
        $coverage = TemplateCoverage::fromJson('{"format":1,"saved":[]}');

        self::assertSame([], $coverage->sameAsGlobal);
        self::assertFalse($coverage->siteWide());
    }
}
