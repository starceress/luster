<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Draws one old include from a compatibility bridge folder (public/compat/<set>/).
 Every wrapper there calls this, once per include, so two old includes on one
 page each find their own listing and nothing from one is left behind for the
 next.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Repositories\ErrorLogRepo;
use Throwable;

/**
 * The shared core of the compatibility bridges.
 *
 * A wrapper hands over the old page's variables (get_defined_vars()). For each
 * include this:
 *  1. works out the listing, in this order:
 *     - a listing picked by hand: $luster_fanlisting_id, then $luster_listing_id
 *       (a 0 there means "not picked", as it always has);
 *     - the old script's own variable (FILES / OWN_VARIABLES). The first one the
 *       page sets decides, an explicit 0 included, so an unrelated variable
 *       further down can't pick a listing;
 *     - only whole numbers count: 7 or '7'. '7abc', '7.0', -7, a list, true or an
 *       empty string is an error, never cast to a number;
 *     - a number with no link, more than one possible listing, or a failed
 *       database read is an error, never a fallback to the collective or to
 *       another rule;
 *  2. draws each embed in a function scope of its own, with only the options
 *     that embed takes (OPTIONS) and the listing it found, as the Compat Test
 *     does (EmbedCodesController::runEmbedAsVisit());
 *  3. returns the HTML, plus the values a few embeds hand back to the page
 *     (EXPORTS). When the lookup or the draw fails, every one of those comes
 *     back empty, so the previous include's values never stay on the page.
 *
 * Errors are one short line in the embeds' own style, the same for every case,
 * with the details in an HTML comment (escaped, no '--', never a server path).
 * A database failure or an embed that throws is also logged (Admin, Error Log).
 */
final class CompatBridge
{
    /** A file that always shows one listing. */
    private const LISTING = 'listing';

    /** A file that shows one listing, or the collective for an explicit 0 or no number at all. */
    private const LISTING_OR_COLLECTIVE = 'listing-or-collective';

    /** A collective file. No listing is looked up. */
    private const COLLECTIVE = 'collective';

    /** Stands for the listing that was found, in a file's own fixed options. */
    private const FOUND_LISTING = "\0found-listing";

    /** The visible line every error shows. The details go in a comment after it. */
    private const ERROR_LINE = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';

    /**
     * Every file a set's folder has: what it needs, and the embeds it draws, in
     * order, each with the options the wrapper sets itself (these beat the page's).
     *
     * @var array<string, array<string, array{0: string, 1: list<array{0: string, 1: array<string, mixed>}>}>>
     */
    private const FILES = [
        'fanatically' => [
            'stats'             => [self::LISTING, [['stats', []]]],
            'join'              => [self::LISTING, [['join', []]]],
            'members'           => [self::LISTING, [['members', []]]],
            'update'            => [self::LISTING, [['update', []]]],
            'delete'            => [self::LISTING, [['update', []]]],
            'lostpass'          => [self::LISTING, [['reset', []]]],
            'rules'             => [self::LISTING, [['rules-gate', []]]],
            'kim'               => [self::LISTING, [
                ['kim-list', ['luster_kim_subject_id' => self::FOUND_LISTING]],
                ['kim-signup', []],
            ]],
            'affiliates'        => [self::LISTING_OR_COLLECTIVE, [['affiliates', []]]],
            'codes'             => [self::LISTING_OR_COLLECTIVE, [['codes', ['luster_append_submit' => true]]]],
            'owned'             => [self::COLLECTIVE, [['owned', []]]],
            'joined'            => [self::COLLECTIVE, [['joined', []]]],
            'wishlist'          => [self::COLLECTIVE, [['wishlist', []]]],
            'adopt'             => [self::COLLECTIVE, [['adopt', []]]],
            'collective-stats'  => [self::COLLECTIVE, [['collective-stats', []]]],
            'latest-owned'      => [self::COLLECTIVE, [['latest-listing', []]]],
            'latest-joined'     => [self::COLLECTIVE, [['latest-joined-listing', []]]],
            'random-owned'      => [self::COLLECTIVE, [['random-listing', []]]],
            'random-joined'     => [self::COLLECTIVE, [['random-joined-listing', []]]],
        ],
    ];

    /**
     * The old script's own listing variables, in the order they're read.
     *
     * @var array<string, list<string>>
     */
    private const OWN_VARIABLES = [
        'fanatically' => ['fanatically_listing_id'],
    ];

    /**
     * The $luster_* options each embed takes from a page, without the listing
     * ($luster_fanlisting_id, which the bridge sets) and $luster_return (always
     * true here). Nothing else on the page reaches the embed.
     *
     * @var array<string, list<string>>
     */
    public const OPTIONS = [
        'adopt'                 => ['luster_redirect_url'],
        'affiliates'            => ['luster_page', 'luster_per_page'],
        'codes'                 => ['luster_per_page', 'luster_append_submit'],
        'collective-stats'      => ['luster_count', 'luster_cache_ttl'],
        'join'                  => ['luster_redirect_url'],
        'joined'                => [
            'luster_browse_by_category', 'luster_category', 'luster_date_format',
            'luster_show_all_by_default', 'luster_show_pending',
        ],
        'kim-list'              => [
            'luster_kim_list_base', 'luster_kim_only_with_signups', 'luster_kim_signup_url', 'luster_per_page',
        ],
        'kim-signup'            => [
            'luster_kim_list_url', 'luster_kim_reset_url', 'luster_kim_signup_url', 'luster_kim_update_url',
            'luster_redirect_url',
        ],
        'latest-joined-listing' => ['luster_date_format'],
        'latest-listing'        => ['luster_date_format'],
        'members'               => ['luster_date_format', 'luster_per_page', 'luster_show_search', 'luster_sort_by'],
        'owned'                 => [
            'luster_browse_by_category', 'luster_category_id', 'luster_date_format', 'luster_exclude_pending',
            'luster_hide_dropdown', 'luster_order', 'luster_show_adopted_out', 'luster_show_closed',
            'luster_show_past', 'luster_show_pending', 'luster_show_upcoming', 'luster_sort_by', 'luster_status',
        ],
        'random-joined-listing' => ['luster_date_format'],
        'random-listing'        => ['luster_date_format', 'luster_status'],
        'reset'                 => ['luster_redirect_url'],
        'rules-gate'            => ['luster_redirect_url'],
        'stats'                 => ['luster_date_format', 'luster_stats_template'],
        'update'                => ['luster_lost_password_url', 'luster_redirect_url'],
        'wishlist'              => ['luster_per_page', 'luster_wishlist_type'],
    ];

    /**
     * The values an embed hands back to the page, each with what it is when the
     * embed didn't set it (not found, failed, or it stopped early).
     *
     * @var array<string, array<string, mixed>>
     */
    public const EXPORTS = [
        // stats.php:105-121, for the page's <head> or body.
        'stats' => [
            'luster_description'      => '',
            'luster_page_title'       => '',
            'luster_listing_title'    => '',
            'luster_listing_subject'  => '',
            'luster_listing_url'      => '',
            'luster_meta_description' => '',
        ],
        // collective-stats.php, section 4: every count, plus Enthusiast's own names.
        'collective-stats' => [
            'luster_owned'                   => 0,
            'luster_owned_active'            => 0,
            'luster_owned_upcoming'          => 0,
            'luster_owned_pending'           => 0,
            'luster_joined'                  => 0,
            'luster_joined_active'           => 0,
            'luster_joined_approved'         => 0,
            'luster_joined_upcoming'         => 0,
            'luster_joined_pending'          => 0,
            'luster_affiliates'              => 0,
            'luster_affiliates_sitewide'     => 0,
            'luster_affiliates_total'        => 0,
            'luster_members_approved'        => 0,
            'luster_members_pending'         => 0,
            'luster_members_total'           => 0,
            'luster_owned_growth_rate'       => 0,
            'luster_joined_growth_rate'      => 0,
            'luster_members_growth_rate'     => 0,
            'luster_owned_newest'            => [],
            'luster_owned_random'            => null,
            'luster_joined_newest'           => [],
            'luster_joined_random'           => null,
            'luster_categories'              => [],
            'luster_joined_categories'       => [],
            'luster_joined_total_cats'       => 0,
            'luster_owned_tfl_count'         => 0,
            'luster_owned_tafl_count'        => 0,
            'luster_joined_tfl_count'        => 0,
            'luster_joined_tafl_count'       => 0,
            'luster_countries_count'         => 0,
            'luster_collective_last_updated' => '',
            'luster_total_cats'              => 0,
            'total_cats'                     => 0,
            'owned'                          => 0,
            'owned_current'                  => 0,
            'owned_upcoming'                 => 0,
            'owned_pending'                  => 0,
            'joined'                         => 0,
            'joined_current'                 => 0,
            'joined_approved'                => 0,
            'joined_upcoming'                => 0,
            'joined_pending'                 => 0,
            'affiliates_collective'          => 0,
            'collective_affiliates'          => 0,
            'collective_total_fans_approved' => 0,
            'collective_total_fans_pending'  => 0,
            'collective_total_fans'          => 0,
            'collective_categories'          => 0,
            'countries_count'                => 0,
            'collective_last_updated'        => '',
            'owned_growth_rate'              => 0,
            'joined_growth_rate'             => 0,
            'collective_fans_growth_rate'    => 0,
        ],
    ];

    /** Longer than this, a string of digits can't be a listing number (and wouldn't fit an int). */
    private const MAX_DIGITS = 18;

    /** One Luster per page: every include on it shares the same install. */
    private static ?object $app = null;

    /**
     * Draws one old include and returns its HTML.
     *
     * @param array<string, mixed> $page The old page's variables (get_defined_vars()).
     */
    public static function show(string $set, string $file, array $page): string
    {
        return self::run($set, $file, $page)['html'];
    }

    /**
     * Draws one old include, for a wrapper that hands values back to the page.
     *
     * @param array<string, mixed> $page The old page's variables (get_defined_vars()).
     * @return array{html: string, exports: array<string, mixed>}
     */
    public static function run(string $set, string $file, array $page): array
    {
        $spec = self::FILES[$set][$file] ?? null;
        if ($spec === null) {
            return ['html' => self::error("there's no " . $set . ' file called ' . $file . '.'), 'exports' => []];
        }

        [$needs, $steps] = $spec;
        $exports         = self::emptyExports($steps);

        try {
            $listingId = 0;
            if ($needs !== self::COLLECTIVE) {
                $choice = self::chooseListing($set, $page);
                if (is_string($choice)) {
                    return ['html' => self::error($choice), 'exports' => $exports];
                }
                if ($choice === 0 && $needs === self::LISTING) {
                    return ['html' => self::error(self::noListingMessage($set)), 'exports' => $exports];
                }
                $listingId = $choice;
            }

            $html = '';
            foreach ($steps as [$embed, $fixed]) {
                [$part, $seen] = self::draw($embed, self::options($embed, $page, $fixed, $needs === self::COLLECTIVE ? null : $listingId));
                $html   .= $part;
                $exports = array_replace($exports, $seen);
            }

            return ['html' => $html, 'exports' => $exports];
        } catch (Throwable $e) {
            self::log($set . '/' . $file, $e);

            return [
                'html'    => self::error('the ' . $set . ' ' . $file . " include stopped with an error. The Error Log in Luster's admin has the details."),
                'exports' => self::emptyExports($steps),
            ];
        }
    }

    /**
     * An HTML comment that's safe whatever the text holds: escaped, with no
     * '--' left in it, so nothing in it can end the comment early.
     */
    public static function comment(string $text): string
    {
        $safe = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safe = (string) preg_replace('/-(?=-)/', '- ', $safe);

        return '<!-- Luster compat: ' . $safe . ' -->';
    }

    // -----------------------------------------------------------------------
    // Which listing
    // -----------------------------------------------------------------------

    /**
     * The listing this include shows: a Luster listing ID, 0 for the collective
     * (or none), or an error message for the comment.
     *
     * @param array<string, mixed> $page
     */
    private static function chooseListing(string $set, array $page): int|string
    {
        // 1. Picked by hand. A 0 here means "not picked", as it always has, so
        //    the old script's own variable still counts.
        foreach (['luster_fanlisting_id', 'luster_listing_id'] as $name) {
            if (!isset($page[$name])) {
                continue;
            }
            $number = self::wholeNumber($page[$name]);
            if ($number === null) {
                return '$' . $name . " isn't a whole number (" . self::describe($page[$name]) . ').';
            }
            if ($number > 0) {
                return $number;
            }
        }

        // 2. The old script's own variable: the first one that's set decides.
        foreach (self::OWN_VARIABLES[$set] ?? [] as $name) {
            if (!isset($page[$name])) {
                continue;
            }
            $number = self::wholeNumber($page[$name]);
            if ($number === null) {
                return '$' . $name . " isn't a whole number (" . self::describe($page[$name]) . ').';
            }

            return $number === 0 ? 0 : self::lookUp($set, $number);
        }

        return 0;
    }

    /** 7 and '7' are 7. Anything else that isn't a whole number of 0 or more is null. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && $value !== '' && strlen($value) <= self::MAX_DIGITS && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    /** A page value for an error comment, short and without the value's own type quirks. */
    private static function describe(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . (strlen($value) > 40 ? substr($value, 0, 40) . '...' : $value) . "'";
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return get_debug_type($value);
    }

    /** The old script's listing number, through the links its import saved. */
    private static function lookUp(string $set, int $number): int|string
    {
        if ($set !== 'fanatically') {
            throw new \LogicException('No lookup for the ' . $set . ' bridge yet.');
        }

        $key = defined('LUSTER_FN_SOURCE') ? (string) constant('LUSTER_FN_SOURCE') : '';
        if ($key !== '' && !\Luster\Import\ListingAdminSourceKey::isValid($key)) {
            return "LUSTER_FN_SOURCE in luster-bridge.php isn't a valid Source ID.";
        }

        try {
            $ids = FanaticallyBridgeResolver::matches(self::app()->getDatabase()->pdo(), $number, $key);
        } catch (Throwable $e) {
            self::log('fanatically lookup', $e);

            return "Luster couldn't read its listing links, so it can't tell which listing Fanatically listing "
                . $number . ' is.';
        }

        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === []) {
            return 'listing not found: Fanatically listing ' . $number . ' has no link in Luster'
                . ($key !== '' ? ' for Source ID ' . $key : '')
                . '. Run the Fanatically import, or pick the listing with $luster_listing_id.';
        }

        return 'Fanatically listing ' . $number . ' belongs to more than one imported Fanatically site. '
            . "Set LUSTER_FN_SOURCE in luster-bridge.php to this site's Source ID.";
    }

    private static function noListingMessage(string $set): string
    {
        $names = array_map(static fn(string $n): string => '$' . $n, self::OWN_VARIABLES[$set] ?? []);

        return 'this include shows one listing, and the page names none (0 means the collective). Set '
            . ($names === [] ? '' : implode(' or ', $names) . ' or ') . '$luster_listing_id above the include.';
    }

    // -----------------------------------------------------------------------
    // Drawing
    // -----------------------------------------------------------------------

    /**
     * The variables one embed gets: the options it takes that the page set, the
     * wrapper's own fixed options, and the listing (not for collective files).
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $fixed
     * @return array<string, mixed>
     */
    private static function options(string $embed, array $page, array $fixed, ?int $listingId): array
    {
        $vars = [];
        foreach (self::OPTIONS[$embed] ?? [] as $name) {
            if (array_key_exists($name, $page)) {
                $vars[$name] = $page[$name];
            }
        }
        foreach ($fixed as $name => $value) {
            $vars[$name] = $value === self::FOUND_LISTING ? (int) $listingId : $value;
        }
        if ($listingId !== null) {
            $vars['luster_fanlisting_id'] = $listingId;
        }

        return $vars;
    }

    /**
     * Runs one embed with only $vars in scope and returns what it drew, plus the
     * values it hands back (EXPORTS) that it actually set.
     *
     * @param array<string, mixed> $vars
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function draw(string $embed, array $vars): array
    {
        $file        = self::lusterPath() . '/public/embed/' . $embed . '.php';
        $exportNames = array_keys(self::EXPORTS[$embed] ?? []);
        $level       = ob_get_level();

        ob_start();
        try {
            [$returned, $seen] = (static function (string $compatBridgeFile, array $compatBridgeVars, array $compatBridgeExports): array {
                extract($compatBridgeVars);
                $luster_return = true;

                $compatBridgeReturned = require $compatBridgeFile;

                $compatBridgeAll  = get_defined_vars();
                $compatBridgeSeen = [];
                foreach ($compatBridgeExports as $compatBridgeName) {
                    if (array_key_exists($compatBridgeName, $compatBridgeAll)) {
                        $compatBridgeSeen[$compatBridgeName] = $compatBridgeAll[$compatBridgeName];
                    }
                }

                return [$compatBridgeReturned, $compatBridgeSeen];
            })($file, $vars, $exportNames);

            $printed = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$printed . (is_string($returned) ? $returned : ''), $seen];
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $steps
     * @return array<string, mixed>
     */
    private static function emptyExports(array $steps): array
    {
        $exports = [];
        foreach ($steps as [$embed]) {
            $exports += self::EXPORTS[$embed] ?? [];
        }

        return $exports;
    }

    // -----------------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------------

    private static function error(string $detail): string
    {
        return self::ERROR_LINE . self::comment($detail);
    }

    /** Luster's folder: the bridge's LUSTER_PATH. */
    private static function lusterPath(): string
    {
        return defined('LUSTER_PATH') ? rtrim((string) constant('LUSTER_PATH'), '/\\') : dirname(__DIR__, 2);
    }

    private static function app(): object
    {
        return self::$app ??= require self::lusterPath() . '/bootstrap.php';
    }

    /** Admin → Error Log, or PHP's own log when that can't be written either. */
    private static function log(string $where, Throwable $e): void
    {
        $message = 'Compatibility bridge (' . $where . '): ' . get_class($e) . ': ' . $e->getMessage();

        try {
            $app = self::app();
            if (!$app instanceof Application) {
                throw new \RuntimeException('No Luster application to log with.');
            }
            (new ErrorLogRepo($app->getDatabase()))->log($message, 'error', 'CompatBridge');
        } catch (Throwable) {
            error_log($message);
        }
    }
}
