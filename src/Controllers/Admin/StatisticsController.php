<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Statistics page: how many members joined each month, where they're from,
 and each listing, for all listings or one picked (Repositories\ExtendedStatsRepo).
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ErrorLogRepo;
use Luster\Repositories\ExtendedStatsRepo;
use Luster\Repositories\ListingRepo;

/**
 * One GET page, no forms that change anything. Its two choices come from the address
 * (listing_id, months), and anything it doesn't know is all listings and 12 months.
 * The listings are the Dashboard's (every listing in the registry).
 */
final class StatisticsController extends AdminController
{
    /** Growth's windows: the address's months value, and how many months (null = all time). */
    public const WINDOWS = ['12' => 12, '24' => 24, 'all' => null];

    /** GET /admin/statistics */
    public function index(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        // Only a plain value it knows: "?months[]=12" is an array, not 12.
        $months = $request->query('months', '12');
        if (!is_string($months) || !array_key_exists($months, self::WINDOWS)) {
            $months = '12';
        }

        $nothing = ['months' => $months, 'listing_id' => 0, 'names' => [], 'growth' => null, 'countries' => null, 'listings' => null, 'error' => ''];
        $data    = $nothing;

        try {
            $names = [];
            foreach ((new ListingRepo($db, $config))->getAll() as $listing) {
                $names[$listing->id] = $listing->subject !== '' ? $listing->subject : $listing->title;
            }
            uasort($names, static fn(string $a, string $b): int => strcasecmp($a, $b));
            $data['names'] = $names;

            $asked  = $request->query('listing_id', '');
            $picked = is_string($asked) && ctype_digit($asked) && isset($names[(int) $asked]) ? (int) $asked : null;
            $data['listing_id'] = $picked ?? 0;

            if ($names !== []) {
                $stats             = new ExtendedStatsRepo($db, $config);
                $data['growth']    = $stats->growth($picked, self::WINDOWS[$months]);
                $data['countries'] = $stats->countries($picked);
                $data['listings']  = $stats->listings($picked);
            }
        } catch (\Throwable $e) {
            try {
                (new ErrorLogRepo($db))->log('Statistics could not be read: ' . $e->getMessage(), 'error', 'StatisticsController::index');
            } catch (\Throwable) {
                // The database is down too: the page says so either way.
            }
            // Nothing half-read is shown: every card or none.
            $data = ['error' => "Luster couldn't read your listings and members just now. Please try again in a moment."] + $nothing;
        }

        return $this->adminLayout('admin/statistics/index.php', 'Statistics', 'statistics', $data);
    }
}
