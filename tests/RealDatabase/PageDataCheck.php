<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

/**
 * public/embed/page-data.php on a real install, over real HTTP:
 *
 *   - it prints nothing;
 *   - its listing and site values are the ones the stats box gives for the same listing;
 *   - coming back to a listing after another listing's stats box blanks that box's
 *     numbers, and a box for the same listing keeps them;
 *   - without a listing ID it loads only the site's details, and a wrong ID blanks the
 *     listing's.
 *
 * A stand-in for an owner's page (page-data-host.php) includes the steps a check asks
 * for, in order and in one scope, the way a header and a page would, and answers with
 * each step's $luster_ values as JSON.
 */
final class PageDataCheck
{
    private const LISTING = [
        'luster_listing_title', 'luster_page_title', 'luster_listing_subject', 'luster_listing_subject_or_title',
        'luster_listing_url', 'luster_listing_description', 'luster_description', 'luster_meta_description',
        'luster_stat_opened', 'luster_listing_image_url', 'luster_listing_status',
    ];

    private const SITE = ['luster_site_name', 'luster_site_url', 'luster_owner_name'];

    private const STATS = [
        'luster_stat_approved', 'luster_stat_pending', 'luster_stat_total', 'luster_stat_countries', 'luster_stat_affiliates',
        'luster_stat_updated', 'luster_stat_newmembers', 'luster_stat_growth', 'luster_stat_growth_rate', 'luster_approved_by',
        'luster_approved_by_link', 'luster_network_name', 'luster_approval_url', 'luster_tfl_url', 'luster_tafl_url',
    ];

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Page data for a site\'s own header');
        self::writeHost($site);

        $listings = ['the listing' => (int) $ids['listing'], 'the capitals listing' => (int) $ids['capitals_listing']];
        foreach ($listings as $name => $listing) {
            $page = $site->browser->get('/embed-host.php?embed=page-data&listing=' . $listing);
            $report->check("{$name}: page-data.php prints nothing", $page->status === 200 && $page->body === '', $page->excerpt());

            $steps = self::steps($report, $site, ['page-data:' . $listing, 'stats:' . $listing]);
            if ($steps === null) {
                continue;
            }
            [$pageData, $stats] = $steps;
            $different = [];
            foreach (array_merge(self::LISTING, self::SITE) as $var) {
                if (($pageData['vars'][$var] ?? null) !== ($stats['vars'][$var] ?? null)) {
                    $different[] = $var;
                }
            }
            $report->check("{$name}: page-data.php and the stats box give the same listing and site values", $different === [], implode(', ', $different));
            $report->check("{$name}: its title is there", ($pageData['vars']['luster_listing_title'] ?? '') !== '');
        }

        [$first, $other] = array_values($listings);

        // Another listing's box, then back to the first: that box's numbers go.
        $steps = self::steps($report, $site, ['page-data:' . $first, 'stats:' . $other, 'page-data:' . $first]);
        if ($steps !== null) {
            [$header, $box, $back] = $steps;
            $left = array_filter(self::STATS, static fn(string $var): bool => ($back['vars'][$var] ?? null) !== '');
            $report->check('another listing\'s stats box counted its members', is_int($box['vars']['luster_stat_approved'] ?? null));
            $report->check('back to the first listing: the other box\'s numbers are blank', $left === [], implode(', ', $left));
            $report->check('and the first listing\'s title is back', ($back['vars']['luster_listing_title'] ?? null) === ($header['vars']['luster_listing_title'] ?? ''));
        }

        // A stats box for the same listing first: its numbers stay.
        $steps = self::steps($report, $site, ['stats:' . $first, 'page-data:' . $first]);
        if ($steps !== null) {
            $report->check(
                'a stats box for the same listing keeps its numbers',
                ($steps[1]['vars']['luster_stat_approved'] ?? null) === ($steps[0]['vars']['luster_stat_approved'] ?? 'not set')
                && is_int($steps[1]['vars']['luster_stat_approved'] ?? null),
            );
        }

        // No listing ID: the site only. A wrong one: the listing blank too.
        foreach (['no listing ID' => 0, 'a listing that isn\'t there' => 999999] as $name => $listing) {
            $steps = self::steps($report, $site, ['page-data:' . $listing]);
            if ($steps === null) {
                continue;
            }
            $vars = $steps[0]['vars'];
            $set  = array_filter(self::LISTING, static fn(string $var): bool => ($vars[$var] ?? null) !== '');
            $report->check("{$name}: the listing's values are blank", $set === [], implode(', ', $set));
            $report->check(
                "{$name}: the site's name is there",
                ($vars['luster_site_name'] ?? null) === htmlspecialchars((string) $site->config()->get('site_name', ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            );
        }
    }

    /**
     * Each step's printed output and values, or null (with a failed check) when the host
     * page didn't answer with them.
     *
     * @param list<string> $steps "embed:listing" each
     * @return list<array{embed: string, printed: string, vars: array<string, mixed>}>|null
     */
    private static function steps(Report $report, LusterSite $site, array $steps): ?array
    {
        $page   = $site->browser->get('/page-data-host.php?steps=' . rawurlencode(implode(',', $steps)));
        $answer = json_decode($page->body, true);
        if ($page->status !== 200 || !is_array($answer) || count($answer) !== count($steps)) {
            $report->fail('the page-data host page answered for ' . implode(', ', $steps), $page->excerpt());
            return null;
        }

        return $answer;
    }

    private static function writeHost(LusterSite $site): void
    {
        file_put_contents($site->root . '/page-data-host.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            // A stand-in for an owner's page: the steps, in order, in one scope.
            $lusterCheckSteps = [];
            foreach (explode(',', (string) ($_GET['steps'] ?? '')) as $lusterCheckStep) {
                [$lusterCheckEmbed, $lusterCheckId] = explode(':', $lusterCheckStep) + ['', '0'];
                $luster_fanlisting_id = (int) $lusterCheckId;
                $luster_return        = true;
                ob_start();
                include __DIR__ . '/public/embed/' . basename($lusterCheckEmbed) . '.php';
                $lusterCheckPrinted = (string) ob_get_clean();
                $lusterCheckVars    = [];
                foreach (get_defined_vars() as $lusterCheckName => $lusterCheckValue) {
                    if ((str_starts_with($lusterCheckName, 'luster_') || $lusterCheckName === '_lusterStatsListingId') && is_scalar($lusterCheckValue)) {
                        $lusterCheckVars[$lusterCheckName] = $lusterCheckValue;
                    }
                }
                $lusterCheckSteps[] = ['embed' => $lusterCheckEmbed, 'printed' => $lusterCheckPrinted, 'vars' => $lusterCheckVars];
            }
            header('Content-Type: application/json');
            echo json_encode($lusterCheckSteps);
            PHP);
    }
}
