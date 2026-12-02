<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ListingController;
use Luster\Core\Application;
use Luster\Support\SampleTemplateData;
use PHPUnit\Framework\TestCase;

/**
 * The Global Templates Preview draws the Stats tokens added for Fanatically's
 * Stats (description, the date and newest-member conditions, the approving
 * network as a link, the site's name, address and owner) the way the live page
 * does, so the Preview never shows one as typed.
 */
final class StatsPreviewNewTokensTest extends TestCase
{
    private string $config = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
    }

    private function preview(string $tpl): string
    {
        $this->config = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_stats_preview_' . uniqid('', true) . '.php';
        file_put_contents($this->config, '<?php return ' . var_export([
            'app_url'    => 'https://luster.test',
            'site_name'  => 'Moon & Stars',
            'site_url'   => 'https://moon.test',
            'owner_name' => 'Star',
        ], true) . ';');
        $controller = new ListingController(new Application(dirname(__DIR__, 2), $this->config));

        $method = new \ReflectionMethod(ListingController::class, 'gtplPreviewStats');
        $method->setAccessible(true);

        return (string) $method->invoke($controller, $tpl);
    }

    public function testTheSampleAndTheEmptyListingShowWhatTheLivePageWould(): void
    {
        $html = $this->preview(
            '[{if_site_name}{site_name} ({site_url}) by {owner_name}{/if_site_name}]'
            . '[{if_listing_description}D:{listing_description}{/if_listing_description}]'
            . '[{if_stat_updated}U{/if_stat_updated}{if_stat_opened}O{/if_stat_opened}{if_stat_newmembers}N{/if_stat_newmembers}]'
            . '[{approved_by_link}]',
        );

        $site = '[Moon &amp; Stars (https://moon.test) by Star]';
        self::assertStringContainsString(
            $site . '[D:' . SampleTemplateData::LISTING_DESCRIPTION . '][UON][<a href="https://thefanlistings.org/">The Fanlistings Network</a>]',
            $html,
            'Sample data: every condition shown, the sample listing approved by TFL',
        );
        self::assertStringContainsString($site . '[][][]', $html, 'A new listing: no description, dates, newest member or approval');
        self::assertDoesNotMatchRegularExpression('/\{\/?(if_)?(site_name|site_url|owner_name|listing_description|stat_updated|stat_opened|stat_newmembers|approved_by_link)\}/', $html);
    }

    public function testTheSubjectOrTitleShowsTheSampleSubject(): void
    {
        $html = $this->preview('[S:{listing_subject_or_title}]');

        self::assertSame(2, substr_count($html, '[S:' . SampleTemplateData::LISTING_SUBJECT . ']'), 'Both the sample and the new listing');
        self::assertStringNotContainsString('{listing_subject_or_title}', $html);
    }

    public function testTheTotalAndTheAffiliateCountShowInBothPreviews(): void
    {
        $html = $this->preview('[T:{stat_total}][A:{stat_affiliates}{if_stat_affiliates} shown{/if_stat_affiliates}]');

        // The sample listing: 42 approved + 3 pending, and 8 affiliates.
        self::assertStringContainsString('[T:45][A:8 shown]', $html, 'Sample data');
        self::assertStringContainsString('[T:0][A:0]', $html, 'A new listing: no members, no affiliates, so the block is hidden');
        self::assertDoesNotMatchRegularExpression('/\{\/?(if_)?stat_(total|affiliates)\}/', $html);
    }
}
