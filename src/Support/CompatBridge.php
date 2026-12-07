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

use Luster\Addons\Kim\KimGroups;
use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimPageLink;
use Luster\Core\Application;
use Luster\Core\View;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use Luster\Models\Listing;
use Luster\Repositories\ErrorLogRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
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
 *       empty string is an error, never cast to a number. The one exception is
 *       Enthusiast's $listing, where text names the listing's member table;
 *     - how a number is looked up depends on the set: Fanatically, Listing Admin
 *       and CodeSort numbers go through the links their imports saved, and an
 *       Enthusiast number goes through the link its import saved, or with none is
 *       the Luster listing's own ID (Luster uses Enthusiast's listing table, and
 *       its import keeps Enthusiast's numbers unless one was already taken), which
 *       has to be there (lookUpEnthusiast()). A Listing Admin, Enthusiast or
 *       CodeSort bridge set up for pages that went through Fanatically reads the
 *       number through the Fanatically import's links instead
 *       (lookUpViaFanatically());
 *     - a number with no link, more than one possible listing, or a failed
 *       database read is an error, never a fallback to the collective or to
 *       another rule;
 *  2. draws each embed in a function scope of its own, with only the options
 *     that embed takes (OPTIONS) and the listing it found, as the Compat Test
 *     does (EmbedCodesController::runEmbedAsVisit());
 *  3. returns the HTML, plus the values a few embeds hand back to the page
 *     (EXPORTS, or a file's own list in FILE_EXPORTS). When the lookup or the
 *     draw fails, every one of those comes back empty, so the previous include's
 *     values never stay on the page.
 *
 * A few Listing Admin files do something of their own, each in a method named
 * after it: random picks its embeds from the page's $show_* settings, real-stats
 * sets Listing Admin's 13 counts and draws nothing, kim-stats prints one short
 * line, kim-members finds its listing in the address (?sort=, ?id=), and form
 * picks the list and forms from $fWhich, $fClose, $turnCon and $turnAff. So do
 * Enthusiast's sort and members, which share one list (enthusiastMembers()), and
 * Fanatically's owned page, which reads its status view (fanaticallyOwnedStatus()),
 * and its owned and joined pages, which follow old category links
 * (fanaticallyCategoryLink()), and its latest owned and latest joined files,
 * which pick in Fanatically's own order (fanaticallyLatest()), and its head
 * file, which sets Fanatically's $fan_* values and prints its <head> tags
 * (fanaticallyHead()), and its KIM page, which shows every listing's sign-ups in
 * groups and follows its own ?kim_id= links (fanaticallyKim()).
 *
 * Errors are one short line in the embeds' own style, the same for every case,
 * with the details in an HTML comment (escaped, no '--', never a server path).
 * A database failure or an embed that throws is also logged (Admin, Error Log).
 * The one exception is a setting only the owner can make: with more than one
 * Fanatically site imported, a page that needs LUSTER_FN_SOURCE says so on the
 * page itself (settingLine()), for a listing number two sites share
 * (NEEDS_SETTING) and for the latest files (fanaticallyLatest()). A file that
 * goes in the page's <head> (IN_HEAD) never shows anything: whatever stops it
 * is only the comment.
 */
final class CompatBridge
{
    /** A file that always shows one listing. */
    private const LISTING = 'listing';

    /** A file that shows one listing, or the collective for an explicit 0 or no number at all. */
    private const LISTING_OR_COLLECTIVE = 'listing-or-collective';

    /** A collective file. No listing is looked up. */
    private const COLLECTIVE = 'collective';

    /**
     * Listing Admin's KIM members file: one listing's sign-ups when a listing is
     * picked by hand or named in the address (kimSubject()), otherwise the
     * overview. Like Listing Admin's own file, it never reads $fKey.
     */
    private const KIM_SUBJECT = 'kim-subject';

    /** A step that only draws when a listing was found. */
    private const WHEN_LISTING = 'when-listing';

    /** A step that only draws for the collective (0, or no number at all). */
    private const WHEN_COLLECTIVE = 'when-collective';

    /** Stands for the listing that was found, in a file's own fixed options. */
    private const FOUND_LISTING = "\0found-listing";

    /**
     * Stands for the page itself (its path and query, KimPageLink::thisPage()), in
     * a file's own fixed options: the KIM list's links come back to the same old page.
     * Names after it, comma-separated, are left out of the query: an old script's own
     * parameter that picks a listing (Listing Admin's ?sort=), so the KIM menu's View
     * List really goes back.
     */
    private const THIS_PAGE = "\0this-page:";

    /**
     * The address parameter a bridge page's KIM links use for a listing
     * ($luster_kim_id_param). Not "id", which an old page can use for something else
     * (C18): it could match an eligible listing, and nothing could tell the two apart.
     */
    private const KIM_ID = 'kim_id';

    /** The KIM list on a bridge page: its links use KIM_ID and come back to the page itself. */
    private const KIM_LINKS = ['luster_kim_id_param' => self::KIM_ID, 'luster_kim_list_base' => self::THIS_PAGE];

    /**
     * The KIM list on a page that shows the join form under it (Fanatically's KIM
     * page): the menu's Join KIM goes down to the form (its id, in kim/signup.php).
     * Under the join page's current name, which the embeds read before its older one.
     */
    private const KIM_ON_ONE_PAGE = ['luster_kim_join_url' => '#fl-kim-join'] + self::KIM_LINKS;

    /**
     * Starts a lookup's message that asks the owner for a setting: run() shows
     * the rest with settingLine(), on the page, instead of in the error comment.
     */
    private const NEEDS_SETTING = "\0needs-setting:";

    /**
     * Files that go in the page's <head>, where nothing may show: whatever stops
     * them is only a comment (notDrawn()). Their luster-bridge.php is quiet too
     * ($luster_bridge_quiet).
     */
    private const IN_HEAD = ['fanatically/head'];

    /** The visible line every error shows (but settingLine()'s). The details go in a comment after it. */
    private const ERROR_LINE = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';

    /** What Listing Admin's show-form.php shows instead of its forms for $fClose = 'y' (show-form.php:579). */
    private const FORMS_CLOSED_LINE = '<p class="fl-empty fl-forms-closed">The contact and affiliation forms are currently closed.</p>';

    /** The comment an Enthusiast show_members.php leaves when show_sort.php already drew its list. */
    private const ALREADY_SORTED = 'show_members.php: show_sort.php above already shows this member list, '
        . 'with its sort links, so it isn\'t shown twice.';

    /**
     * Every file a set's folder has: what it needs, and the embeds it draws, in
     * order, each with the options the wrapper sets itself (these beat the page's).
     * A step can end with WHEN_LISTING or WHEN_COLLECTIVE when it only draws in
     * one of the two cases. The key is the wrapper's own name:
     * show-fanatically-<key>.php, show-<key>.php (Listing Admin, CodeSort) or
     * show_<key>.php (Enthusiast).
     *
     * @var array<string, array<string, array{0: string, 1: list<array{0: string, 1: array<string, mixed>, 2?: string}>}>>
     */
    public const FILES = [
        'fanatically' => [
            // Draws nothing: sets Fanatically's $fan_* values and prints its <head> tags (fanaticallyHead()).
            'head'              => [self::LISTING, []],
            'stats'             => [self::LISTING, [['stats', []]]],
            'join'              => [self::LISTING, [['join', []]]],
            'members'           => [self::LISTING, [['members', []]]],
            'update'            => [self::LISTING, [['update', []]]],
            'delete'            => [self::LISTING, [['update', []]]],
            'lostpass'          => [self::LISTING, [['reset', []]]],
            'rules'             => [self::LISTING, [['rules-gate', []]]],
            // A listing's sign-ups, else every listing's in groups, then the sign-up form
            // (fanaticallyKim(), which also reads the list's own ?kim_id= links). One page,
            // so one KIM menu, the list's: its Join KIM goes down to the form below.
            'kim'               => [self::LISTING_OR_COLLECTIVE, [
                ['kim', ['luster_kim_subject_id' => self::FOUND_LISTING] + self::KIM_ON_ONE_PAGE, self::WHEN_LISTING],
                ['kim', ['luster_kim_group_by_subject' => true] + self::KIM_ON_ONE_PAGE, self::WHEN_COLLECTIVE],
                ['kim-join', ['luster_kim_preselect_id' => self::FOUND_LISTING, 'luster_kim_nav' => false], self::WHEN_LISTING],
                ['kim-join', ['luster_kim_nav' => false], self::WHEN_COLLECTIVE],
            ]],
            'affiliates'        => [self::LISTING_OR_COLLECTIVE, [['affiliates', []]]],
            'codes'             => [self::LISTING_OR_COLLECTIVE, [['codes', ['luster_append_submit' => true]]]],
            'owned'             => [self::COLLECTIVE, [['owned', []]]],
            'joined'            => [self::COLLECTIVE, [['joined', []]]],
            'wishlist'          => [self::COLLECTIVE, [['wishlist', []]]],
            'adopt'             => [self::COLLECTIVE, [['adopt', []]]],
            'collective-stats'  => [self::COLLECTIVE, [['collective-stats', []]]],
            // Fanatically's own "latest": this site's newest imported listing (fanaticallyLatest()).
            'latest-owned'      => [self::COLLECTIVE, [['latest-listing', ['luster_latest_by' => 'fanatically']]]],
            'latest-joined'     => [self::COLLECTIVE, [['latest-joined-listing', ['luster_latest_by' => 'fanatically']]]],
            'random-owned'      => [self::COLLECTIVE, [['random-listing', []]]],
            'random-joined'     => [self::COLLECTIVE, [['random-joined-listing', []]]],
        ],
        'listing-admin' => [
            'join'        => [self::LISTING, [['join', []]]],
            'members'     => [self::LISTING, [['members', []]]],
            'update'      => [self::LISTING, [['update', []]]],
            // Listing Admin's self-removal: Luster's update form signs in, then removes.
            'delete'      => [self::LISTING, [['update', []]]],
            'reset'       => [self::LISTING, [['reset', []]]],
            'stats'       => [self::LISTING, [['stats', []]]],
            // Draws nothing: sets Listing Admin's 13 counts (listingAdminRealStats()).
            'real-stats'  => [self::COLLECTIVE, [['collective-stats', []]]],
            'c-stats'     => [self::COLLECTIVE, [['collective-stats', []]]],
            'affiliates'  => [self::LISTING, [['affiliates', []]]],
            // Listing Admin's one form with a reason menu is Luster's two forms: the list,
            // then the contact form, then the application form, picked by listingAdminForm().
            'form'        => [self::LISTING_OR_COLLECTIVE, [
                ['affiliates', ['luster_affiliates_apply_form' => 'never']],
                ['contact', [], self::WHEN_LISTING],
                ['collective-contact', [], self::WHEN_COLLECTIVE],
                ['affiliate-apply', []],
            ]],
            'codes'       => [self::LISTING_OR_COLLECTIVE, [['codes', []]]],
            'codes-form'  => [self::LISTING_OR_COLLECTIVE, [['codes-submit', []]]],
            // Fanatically's alias for a page that went through it: codes plus the donation form.
            'donate'      => [self::LISTING_OR_COLLECTIVE, [['codes', ['luster_append_submit' => true]]]],
            // A listing's news, or for 0 the collective's own news.
            'updates'     => [self::LISTING_OR_COLLECTIVE, [
                ['newsfeed', [], self::WHEN_LISTING],
                ['collective-newsfeed', [], self::WHEN_COLLECTIVE],
            ]],
            // Owned and joined, each newest or random, picked by listingAdminRandom().
            'random'      => [self::COLLECTIVE, [
                ['latest-listing', []], ['random-listing', []],
                ['latest-joined-listing', []], ['random-joined-listing', []],
            ]],
            // Listing Admin's KIM pages are for the whole collective, so they need no listing.
            'kim-join'    => [self::COLLECTIVE, [['kim-join', []]]],
            'kim-update'  => [self::COLLECTIVE, [['kim-update', []]]],
            'kim-reset'   => [self::COLLECTIVE, [['kim-reset', []]]],
            // ?sort= picks a listing too, so the list's way back leaves it out.
            'kim-members' => [self::KIM_SUBJECT, [['kim', [
                'luster_kim_subject_id' => self::FOUND_LISTING, 'luster_kim_list_base' => self::THIS_PAGE . 'sort',
            ] + self::KIM_LINKS]]],
            // One short line, no embed (kimStatsLine()).
            'kim-stats'   => [self::COLLECTIVE, []],
            'owned'       => [self::COLLECTIVE, [['owned', []]]],
            'joined'      => [self::COLLECTIVE, [['joined', []]]],
            'wishlist'    => [self::COLLECTIVE, [['wishlist', []]]],
        ],
        'enthusiast' => [
            'join'                  => [self::LISTING, [['join', []]]],
            // Luster's list has its own sort links, so sort draws the list too, and the
            // members file right after it leaves that list out (enthusiastMembers()).
            'members'               => [self::LISTING, [['members', []]]],
            'sort'                  => [self::LISTING, [['members', []]]],
            'update'                => [self::LISTING, [['update', []]]],
            // Enthusiast's self-removal: Luster's update form signs in, then removes.
            'delete'                => [self::LISTING, [['update', []]]],
            'lostpass'              => [self::LISTING, [['reset', []]]],
            'stats'                 => [self::LISTING, [['stats', []]]],
            'affiliates'            => [self::LISTING, [['affiliates', []]]],
            // Fanatically's addition to Enthusiast folders: codes plus the donation form.
            'codes'                 => [self::LISTING, [['codes', ['luster_append_submit' => true]]]],
            'collective_affiliates' => [self::COLLECTIVE, [['affiliates', []]]],
            'collective_stats'      => [self::COLLECTIVE, [['collective-stats', []]]],
            'owned'                 => [self::COLLECTIVE, [['owned', []]]],
            'joined'                => [self::COLLECTIVE, [['joined', []]]],
        ],
        'codesort' => [
            'codes'  => [self::LISTING, [['codes', []]]],
            'donate' => [self::LISTING, [['codes-submit', []]]],
        ],
    ];

    /**
     * The old script's own listing variables, in the order they're read. The
     * first is the one messages suggest. Listing Admin pages set $fKey; $listid
     * and $listing_id are names Luster's own guide used before, still read for
     * pages set up with them. Fanatically's includes take $listing_id as well as
     * $fanatically_listing_id (show-fanatically-stats.php:23). Luster reads it
     * only when $fanatically_listing_id isn't set, since a host page can use that
     * name for something else, and an explicit $fanatically_listing_id = 0 keeps
     * it out. Like the other, it's a Fanatically number, never a Luster ID.
     *
     * @var array<string, list<string>>
     */
    private const OWN_VARIABLES = [
        'fanatically'   => ['fanatically_listing_id', 'listing_id'],
        'listing-admin' => ['fKey', 'listid', 'listing_id'],
        'enthusiast'    => ['listing'],
        'codesort'      => ['listing'],
    ];

    /** Each set's name in messages. */
    private const NAMES = [
        'fanatically'   => 'Fanatically',
        'listing-admin' => 'Listing Admin',
        'enthusiast'    => 'Enthusiast',
        'codesort'      => 'CodeSort',
    ];

    /** The sets where a listing number of 0 means the collective. */
    private const ZERO_IS_COLLECTIVE = ['fanatically', 'listing-admin'];

    /** What Enthusiast's $listing can hold when it names a member table instead of a number. */
    private const MEMBER_TABLE_NAME = '/^[A-Za-z0-9_]{1,64}$/';

    /**
     * The $luster_* options each embed takes from a page, without the listing
     * ($luster_fanlisting_id, which the bridge sets) and $luster_return (always
     * true here). Nothing else on the page reaches the embed.
     *
     * @var array<string, list<string>>
     */
    public const OPTIONS = [
        'adopt'                 => ['luster_redirect_url'],
        'affiliate-apply'       => ['luster_redirect_url'],
        'affiliates'            => ['luster_affiliates_apply_form', 'luster_page', 'luster_per_page'],
        'codes'                 => ['luster_per_page', 'luster_append_submit'],
        'codes-submit'          => ['luster_redirect_url'],
        'collective-contact'    => ['luster_contact_action', 'luster_redirect_url'],
        'collective-newsfeed'   => ['luster_per_page', 'luster_show_cats'],
        'collective-stats'      => ['luster_count', 'luster_cache_ttl'],
        'contact'               => ['luster_contact_action', 'luster_redirect_url'],
        'join'                  => ['luster_lost_password_url', 'luster_redirect_url', 'luster_update_url'],
        'joined'                => [
            'luster_browse_by_category', 'luster_category', 'luster_date_format',
            'luster_show_all_by_default', 'luster_show_pending',
        ],
        'kim'                   => [
            'luster_kim_group_by_subject', 'luster_kim_group_limit', 'luster_kim_groups_per_page', 'luster_kim_join_url',
            'luster_kim_list_base', 'luster_kim_nav', 'luster_kim_only_with_signups', 'luster_kim_reset_url',
            'luster_kim_signup_url', 'luster_kim_update_url', 'luster_per_page',
        ],
        'kim-join'              => [
            'luster_kim_join_url', 'luster_kim_list_url', 'luster_kim_nav', 'luster_kim_reset_url',
            'luster_kim_signup_url', 'luster_kim_update_url', 'luster_redirect_url',
        ],
        'kim-reset'             => [
            'luster_kim_join_url', 'luster_kim_list_url', 'luster_kim_nav', 'luster_kim_reset_url',
            'luster_kim_signup_url', 'luster_kim_update_url', 'luster_redirect_url',
        ],
        'kim-update'            => [
            'luster_kim_join_url', 'luster_kim_list_url', 'luster_kim_nav', 'luster_kim_reset_url',
            'luster_kim_signup_url', 'luster_kim_update_url', 'luster_redirect_url',
        ],
        'latest-joined-listing' => ['luster_date_format'],
        'latest-listing'        => ['luster_date_format'],
        'members'               => ['luster_date_format', 'luster_per_page', 'luster_show_search', 'luster_sort_by'],
        'newsfeed'              => ['luster_per_page', 'luster_show_cats'],
        'owned'                 => [
            'luster_browse_by_category', 'luster_category_id', 'luster_date_format', 'luster_exclude_pending',
            'luster_hide_dropdown', 'luster_order', 'luster_show_adopted_out', 'luster_show_closed',
            'luster_show_past', 'luster_show_pending', 'luster_show_upcoming', 'luster_sort_by', 'luster_status',
        ],
        'random-joined-listing' => ['luster_date_format'],
        'random-listing'        => ['luster_date_format', 'luster_status'],
        'reset'                 => ['luster_redirect_url', 'luster_update_url'],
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
        // stats.php, section 0: a twin for every stats token, for the page's <head> or body.
        'stats' => [
            'luster_description'              => '',
            'luster_page_title'               => '',
            'luster_listing_title'            => '',
            'luster_listing_subject'          => '',
            'luster_listing_subject_or_title' => '',
            'luster_listing_url'              => '',
            'luster_listing_description'      => '',
            'luster_meta_description'         => '',
            'luster_stat_opened'              => '',
            'luster_listing_image_url'        => '',
            'luster_listing_status'           => '',
            'luster_site_name'                => '',
            'luster_site_url'                 => '',
            'luster_owner_name'               => '',
            'luster_stat_approved'            => '',
            'luster_stat_pending'             => '',
            'luster_stat_total'               => '',
            'luster_stat_countries'           => '',
            'luster_stat_affiliates'          => '',
            'luster_stat_updated'             => '',
            'luster_stat_newmembers'          => '',
            'luster_stat_growth'              => '',
            'luster_stat_growth_rate'         => '',
            'luster_approved_by'              => '',
            'luster_approved_by_link'         => '',
            'luster_network_name'             => '',
            'luster_approval_url'             => '',
            'luster_tfl_url'                  => '',
            'luster_tafl_url'                 => '',
            // Which listing the stats numbers are for (0: none), so page-data.php on
            // the page can tell when they belong to another listing and blank them.
            // Not a $luster_ name: it's Luster's own.
            '_lusterStatsListingId'           => 0,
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
            'luster_wishlist_granted'        => 0,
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

    /**
     * Files that hand back something other than what their embeds set
     * (EXPORTS), each with what it is when the include didn't set it.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private const FILE_EXPORTS = [
        'fanatically' => [
            // show-fanatically-head.php:38-49, worked out by fanaticallyHead().
            'head' => [
                'fan_title'       => '',
                'fan_subject'     => '',
                'fan_description' => '',
                'fan_url'         => '',
                'fan_image_url'   => '',
                'fan_listing'     => [],
            ],
        ],
        'listing-admin' => [
            // Listing Admin's show-c-stats.php only prints its template.
            'c-stats'    => [],
            // show-real-stats.php:24-56, worked out by listingAdminRealStats().
            'real-stats' => [
                'affiliates'            => 0,
                'affiliates_collective' => 0,
                'categories'            => 0,
                'categories_listed'     => 0,
                'current'               => 0,
                'upcoming'              => 0,
                'pending'               => 0,
                'listings'              => 0,
                'joined'                => 0,
                'approved'              => 0,
                'unapproved'            => 0,
                'members'               => 0,
                'newest'                => '',
            ],
        ],
    ];

    /**
     * A page variable an old script reads that Luster's embed takes under its own
     * name. The page's own $luster_* value wins when it set one.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private const RENAMED = [
        // Listing Admin's owned pages set $status = 'current', 'upcoming' or 'pending'.
        'listing-admin' => ['owned' => ['status' => 'luster_status']],
    ];

    /** The status views Fanatically's owned page takes (show-fanatically-owned.php:203), each one of Luster's too. */
    private const FANATICALLY_OWNED_STATUSES = ['pending', 'upcoming', 'closed', 'adopted_out', 'past'];

    /** Longer than this, a string of digits can't be a listing number (and wouldn't fit an int). */
    private const MAX_DIGITS = 18;

    /** One Luster per page: every include on it shares the same install. */
    private static ?object $app = null;

    /**
     * The member list an Enthusiast show_sort.php drew last (the variables its
     * embed got), until a show_members.php that would draw the same list uses it
     * up. Null when there's none waiting.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $sortedList = null;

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
        $exports         = self::exportsFor($set, $file);

        try {
            $listingId = 0;
            if ($needs !== self::COLLECTIVE) {
                $choice = $needs === self::KIM_SUBJECT ? self::kimSubject($page) : self::chooseListing($set, $page);
                if (is_string($choice)) {
                    return ['html' => self::notDrawn($set, $file, $choice), 'exports' => $exports];
                }
                if ($choice === 0 && $needs === self::LISTING) {
                    return ['html' => self::notDrawn($set, $file, self::noListingMessage($set)), 'exports' => $exports];
                }
                $listingId = $choice;
            }

            $page = self::renamed($set, $file, $page);
            if ($set === 'fanatically' && $file === 'owned') {
                $page = self::fanaticallyOwnedStatus($page);
            }

            return match ($set . '/' . $file) {
                'listing-admin/real-stats' => self::listingAdminRealStats($page, $steps, $exports),
                'listing-admin/kim-stats'  => ['html' => self::kimStatsLine(), 'exports' => $exports],
                'listing-admin/random'     => self::drawSteps(self::listingAdminRandom($page, $steps), $page, null, $exports),
                'listing-admin/form'       => self::listingAdminForm($page, self::stepsFor($steps, $listingId), $listingId),
                'enthusiast/sort',
                'enthusiast/members'       => self::enthusiastMembers($file, $page, $steps, $listingId),
                'fanatically/owned',
                'fanatically/joined'       => self::fanaticallyCategoryLink($file, $page, $steps, $exports),
                'fanatically/latest-owned',
                'fanatically/latest-joined' => self::fanaticallyLatest($page, $steps, $exports),
                'fanatically/head'         => self::fanaticallyHead($page, $listingId, $exports),
                'fanatically/kim'          => self::fanaticallyKim($page, $steps, $listingId, $exports),
                default                    => self::drawSteps(
                    self::stepsFor($steps, $listingId),
                    $page,
                    $needs === self::COLLECTIVE ? null : $listingId,
                    $exports,
                ),
            };
        } catch (Throwable $e) {
            self::log($set . '/' . $file, $e);

            return [
                'html'    => self::notDrawn($set, $file, 'the ' . $set . ' ' . $file . " include stopped with an error. The Error Log in Luster's admin has the details."),
                'exports' => self::exportsFor($set, $file),
            ];
        }
    }

    /**
     * The values a file hands back to the page, each as it is when the include
     * didn't set it: its own list in FILE_EXPORTS, or else what its embeds hand
     * back (EXPORTS). A wrapper for a file with any uses run() and extract().
     *
     * @return array<string, mixed>
     */
    public static function exportsFor(string $set, string $file): array
    {
        if (isset(self::FILE_EXPORTS[$set]) && array_key_exists($file, self::FILE_EXPORTS[$set])) {
            return self::FILE_EXPORTS[$set][$file];
        }

        $exports = [];
        foreach (self::FILES[$set][$file][1] ?? [] as [$embed]) {
            $exports += self::EXPORTS[$embed] ?? [];
        }

        return $exports;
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
     * (or none), or an error message for the comment (one that starts with
     * NEEDS_SETTING goes on the page instead).
     *
     * @param array<string, mixed> $page
     */
    private static function chooseListing(string $set, array $page): int|string
    {
        // 1. Picked by hand.
        $picked = self::pickedByHand($page);
        if ($picked !== 0) {
            return $picked;
        }

        // 2. The old script's own variable: the first one that's set decides.
        foreach (self::OWN_VARIABLES[$set] ?? [] as $name) {
            if (isset($page[$name])) {
                return self::fromOwnVariable($set, $name, $page[$name]);
            }
        }

        return 0;
    }

    /**
     * A listing picked by hand ($luster_fanlisting_id, then $luster_listing_id):
     * its ID, 0 when none was, or an error message. A 0 there means "not picked",
     * as it always has, so the old script's own variable still counts.
     *
     * @param array<string, mixed> $page
     */
    private static function pickedByHand(array $page): int|string
    {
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

        return 0;
    }

    /**
     * Listing Admin's KIM members page: the listing whose sign-ups it shows, 0
     * for the overview, or an error message. In this order:
     *  1. a listing picked by hand, as everywhere;
     *  2. ?sort=<Listing Admin listing number>, Listing Admin's own links, through
     *     the import's links (show-kim-members.php:60-68);
     *  3. ?kim_id=<Luster listing ID>, the links Luster's KIM list makes itself on
     *     a bridge page (the overview's links and the page numbers). Not ?id=,
     *     which an old page can use for something else (C18).
     * An address value that isn't a whole number is left alone, as Listing Admin
     * did, so the page shows the overview.
     *
     * @param array<string, mixed> $page
     */
    private static function kimSubject(array $page): int|string
    {
        $picked = self::pickedByHand($page);
        if ($picked !== 0) {
            return $picked;
        }

        $sort = self::wholeNumber($_GET['sort'] ?? null);
        if ($sort !== null && $sort > 0) {
            return self::lookUp('listing-admin', $sort);
        }

        return self::wholeNumber($_GET[self::KIM_ID] ?? null) ?? 0;
    }

    /** The listing an old script's own variable names: an ID, 0, or an error message. */
    private static function fromOwnVariable(string $set, string $name, mixed $value): int|string
    {
        $number = self::wholeNumber($value);
        if ($number !== null) {
            return $number === 0 ? 0 : self::lookUp($set, $number);
        }

        if ($set === 'enthusiast') {
            // Text names the listing's member table, as Luster's bridge has always allowed.
            if (is_string($value) && !ctype_digit($value) && preg_match(self::MEMBER_TABLE_NAME, $value) === 1) {
                return self::lookUpMemberTable($value);
            }

            return '$' . $name . " isn't a listing number or a member table name (" . self::describe($value) . ').';
        }

        return '$' . $name . " isn't a whole number (" . self::describe($value) . ').';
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

    /**
     * The old script's listing number, as a Luster listing ID or an error message.
     * A Listing Admin, Enthusiast or CodeSort bridge set up for pages that went
     * through Fanatically (FanaticallyBridgeSources::VIA_SETTINGS) looks it up
     * there instead (lookUpViaFanatically()).
     */
    private static function lookUp(string $set, int $number): int|string
    {
        $via = FanaticallyBridgeSources::VIA_SETTINGS[$set] ?? null;
        if ($via !== null && self::setting($via) !== '') {
            return self::lookUpViaFanatically($set, $number, $via);
        }

        return match ($set) {
            'fanatically'   => self::lookUpFanatically($number),
            'listing-admin' => self::lookUpListingAdmin($number),
            'enthusiast'    => self::lookUpEnthusiast($number),
            'codesort'      => self::lookUpCodeSort($number),
            default         => throw new \LogicException('No lookup for the ' . $set . ' bridge.'),
        };
    }

    /** Through the Fanatically import's links, this site's only (LUSTER_FN_SOURCE) when it's set. */
    private static function lookUpFanatically(int $number): int|string
    {
        $key = self::setting('LUSTER_FN_SOURCE');
        if ($key !== '' && !ListingAdminSourceKey::isValid($key)) {
            return "LUSTER_FN_SOURCE in luster-bridge.php isn't a valid Source ID.";
        }

        try {
            $ids = FanaticallyBridgeResolver::matches(self::app()->getDatabase()->pdo(), $number, $key);
        } catch (Throwable $e) {
            return self::linksUnreadable('fanatically', $number, $e);
        }

        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === []) {
            return self::notLinked('fanatically', $number, $key);
        }

        return self::NEEDS_SETTING . 'Fanatically listing ' . $number . ' belongs to more than one imported Fanatically site. '
            . "Set LUSTER_FN_SOURCE in luster-bridge.php to this site's Source ID.";
    }

    /**
     * A page that went from Listing Admin or Enthusiast (or CodeSort, which shows
     * one of their listings' codes) to Fanatically and then to Luster, with its
     * bridge's setting ($setting) holding that Fanatically site's Source ID. The
     * number is looked up as Fanatically's own files for those pages did:
     *  1. the old numbers Fanatically kept (the origin links, saved by the
     *     Fanatically import): Listing Admin's for a Listing Admin page,
     *     Enthusiast's for an Enthusiast page, and both for a CodeSort page, where
     *     the answer has to be one listing (both may lead to it);
     *  2. only when there's no such link at all, Fanatically's own listing number
     *     on that site;
     *  3. otherwise the listing isn't found.
     * Never the links Luster's own imports saved, and never the number as a Luster
     * listing's ID: a page whose $listing = 10 means Luster listing 10 in place, and
     * Enthusiast listing 10 here. A failed read or two answers stops (C3, C4).
     */
    private static function lookUpViaFanatically(string $set, int $number, string $setting): int|string
    {
        $key = self::setting($setting);
        if (!ListingAdminSourceKey::isValid($key)) {
            return $setting . " in luster-bridge.php isn't a valid Source ID.";
        }
        if ($set === 'listing-admin' && self::setting('LUSTER_LA_SOURCE') !== '') {
            return 'LUSTER_LA_SOURCE and ' . $setting . ' are both set in luster-bridge.php. '
                . "Pages that went through Fanatically don't use the Listing Admin import's links, so leave LUSTER_LA_SOURCE blank.";
        }

        $sources = [];
        foreach (FanaticallyBridgeSources::VIA_SCRIPTS[$set] as $script) {
            $sources[] = FanaticallySourceKey::originSource($script, $key);
        }

        try {
            $pdo  = self::app()->getDatabase()->pdo();
            $stmt = $pdo->prepare(
                'SELECT DISTINCT listing_id FROM lstr_listing_external_refs
                  WHERE external_id = ? AND source IN (' . implode(', ', array_fill(0, count($sources), '?')) . ')'
            );
            $stmt->execute(array_merge([(string) $number], $sources));
            $ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN))));
            $own = $ids === [] ? FanaticallyBridgeResolver::matches($pdo, $number, $key) : [];
        } catch (Throwable $e) {
            return self::linksUnreadable($set, $number, $e);
        }

        if (count($ids) === 1) {
            return $ids[0];
        }
        if (count($ids) > 1 || count($own) > 1) {
            return self::NAMES[$set] . ' listing ' . $number . ' leads to more than one listing through Fanatically site ' . $key
                . ($set === 'codesort' ? ' (Listing Admin listing ' . $number . ' and Enthusiast listing ' . $number . ' are different listings)' : '')
                . '. Pick the listing with $luster_listing_id.';
        }
        if (count($own) === 1) {
            return $own[0];
        }

        return 'listing not found: ' . self::NAMES[$set] . ' listing ' . $number . ' has no link in Luster through Fanatically site '
            . $key . ', as an old number Fanatically kept or as a Fanatically listing. '
            . 'Run the Fanatically import, or pick the listing with $luster_listing_id.';
    }

    /**
     * Through the Listing Admin import's links: the shared ones, or this
     * install's only (LUSTER_LA_SOURCE) when it's set, never falling back.
     * A source and number have one link at most (a unique key).
     */
    private static function lookUpListingAdmin(int $number): int|string
    {
        $key = self::setting('LUSTER_LA_SOURCE');
        if ($key !== '' && !ListingAdminSourceKey::isValid($key)) {
            return "LUSTER_LA_SOURCE in luster-bridge.php isn't a valid Source ID.";
        }

        try {
            $id = ListingAdminBridgeResolver::resolve(self::app()->getDatabase()->pdo(), $number, $key);
        } catch (Throwable $e) {
            return self::linksUnreadable('listing-admin', $number, $e);
        }

        return $id ?? self::notLinked('listing-admin', $number, $key);
    }

    /** Through the CodeSort import's links. A number has one link at most (a unique key). */
    private static function lookUpCodeSort(int $number): int|string
    {
        try {
            $stmt = self::app()->getDatabase()->pdo()->prepare(
                'SELECT listing_id FROM lstr_listing_external_refs WHERE source = :src AND external_id = :eid'
            );
            $stmt->execute(['src' => 'codesort', 'eid' => (string) $number]);
            $id = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return self::linksUnreadable('codesort', $number, $e);
        }

        return $id === false ? self::notLinked('codesort', $number, '') : (int) $id;
    }

    /**
     * Enthusiast's number, in this order (C20):
     *  1. the listing the Enthusiast import saved that number with
     *     (EnthusiastImportSource::LINK_SOURCE), which follows a listing that got a
     *     new ID because its own was taken, or that went into a listing Luster
     *     already had. A number the import saved as not imported, or as two
     *     imports' listings, is an error: it isn't one Luster listing;
     *  2. with no such link, the listing with that ID, as Luster on Enthusiast's own
     *     listing table, or an import from before the links, always had it. It has to
     *     be there, whatever its status, and it can't be a listing the import saved
     *     under another Enthusiast number: that one is a different listing, so the
     *     page gets an error instead of it.
     * A failed read is an error, never a guess.
     */
    private static function lookUpEnthusiast(int $number): int|string
    {
        try {
            $pdo  = self::app()->getDatabase()->pdo();
            $stmt = $pdo->prepare('SELECT listing_id, external_slug_or_url FROM lstr_listing_external_refs WHERE source = :src AND external_id = :eid');
            $stmt->execute(['src' => EnthusiastImportSource::LINK_SOURCE, 'eid' => (string) $number]);
            $linked = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($linked !== false) {
                if ((int) $linked['listing_id'] > 0) {
                    return (int) $linked['listing_id'];
                }

                return (string) $linked['external_slug_or_url'] === EnthusiastImportSource::LINK_TWO_LISTINGS
                    ? 'Enthusiast listing ' . $number . " is two different listings in Luster, from two imports, so Luster can't tell "
                        . 'which one this page shows. Pick the listing with $luster_listing_id.'
                    : 'listing not found: Enthusiast listing ' . $number . " wasn't imported into Luster (the Enthusiast import's results say why). "
                        . 'Import it, or pick the listing with $luster_listing_id.';
            }

            $stmt = $pdo->prepare(
                'SELECT external_id FROM lstr_listing_external_refs WHERE source = :src AND listing_id = :lid ORDER BY external_id LIMIT 1'
            );
            $stmt->execute(['src' => EnthusiastImportSource::LINK_SOURCE, 'lid' => $number]);
            $savedAs = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return self::linksUnreadable('enthusiast', $number, $e);
        }

        if ($savedAs !== false) {
            return 'listing not found: Enthusiast listing ' . $number . ' has no link in Luster, and Luster\'s listing ' . $number
                . ' is Enthusiast listing ' . $savedAs . ', a different one. Run the Enthusiast import again, '
                . 'or pick the listing with $luster_listing_id.';
        }

        try {
            $there = self::listings()->exists($number);
        } catch (Throwable $e) {
            self::log('enthusiast lookup', $e);

            return "Luster couldn't read its listings, so it can't tell whether listing " . $number . ' is there.';
        }

        return $there ? $number : 'listing not found: there is no listing ' . $number . ' in Luster. '
            . "Enthusiast's \$listing is the listing's ID, so check it against Luster's admin, "
            . 'or pick the listing with $luster_listing_id.';
    }

    /** Enthusiast's $listing as a member table name (owned.dbtable): exactly one listing has to have it. */
    private static function lookUpMemberTable(string $name): int|string
    {
        try {
            $ids = self::listings()->idsWithMemberTableName($name);
        } catch (Throwable $e) {
            self::log('enthusiast lookup', $e);

            return "Luster couldn't read its listings, so it can't tell which listing has the member table " . $name . '.';
        }

        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === []) {
            return 'listing not found: no listing in Luster has the member table ' . $name
                . '. Check $listing, or pick the listing with $luster_listing_id.';
        }

        return 'more than one listing in Luster has the member table ' . $name
            . '. Pick the listing with $luster_listing_id.';
    }

    private static function notLinked(string $set, int $number, string $key): string
    {
        return 'listing not found: ' . self::NAMES[$set] . ' listing ' . $number . ' has no link in Luster'
            . ($key !== '' ? ' for Source ID ' . $key : '')
            . '. Run the ' . self::NAMES[$set] . ' import, or pick the listing with $luster_listing_id.';
    }

    private static function linksUnreadable(string $set, int $number, Throwable $e): string
    {
        self::log($set . ' lookup', $e);

        return "Luster couldn't read its listing links, so it can't tell which listing "
            . self::NAMES[$set] . ' listing ' . $number . ' is.';
    }

    private static function noListingMessage(string $set): string
    {
        $own = self::OWN_VARIABLES[$set][0] ?? null;

        return 'this include shows one listing, and the page names none'
            . (in_array($set, self::ZERO_IS_COLLECTIVE, true) ? ' (0 means the collective)' : '')
            . '. Set ' . ($own !== null ? '$' . $own . ' or ' : '') . '$luster_listing_id above the include.';
    }

    // -----------------------------------------------------------------------
    // Drawing
    // -----------------------------------------------------------------------

    /**
     * The page itself (THIS_PAGE), without the comma-separated parameters in $names.
     * With none, the address is used as it is.
     */
    private static function thisPageWithout(string $names): string
    {
        $page   = KimPageLink::thisPage((string) ($_SERVER['REQUEST_URI'] ?? ''));
        $remove = array_values(array_filter(explode(',', $names), static fn(string $name): bool => $name !== ''));

        return $remove === [] ? $page : KimPageLink::withParams($page, [], $remove);
    }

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
            $vars[$name] = match (true) {
                $value === self::FOUND_LISTING                                  => (int) $listingId,
                is_string($value) && str_starts_with($value, self::THIS_PAGE) => self::thisPageWithout(substr($value, strlen(self::THIS_PAGE))),
                default                                                         => $value,
            };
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
     * draw() for an embed whose HTML is thrown away, wanted only for the values
     * it sets. A page has one check-for-due-emails script (VisitorChecks::tag())
     * and one "Powered by Luster" line (View::attribution()), each going to the
     * first embed that asks. Both are held back here, so an include that really
     * prints still gets them.
     *
     * @param array<string, mixed> $vars
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function drawForValues(string $embed, array $vars): array
    {
        return VisitorChecks::withoutTag(
            static fn(): array => View::withoutAttribution(static fn(): array => self::draw($embed, $vars)),
        );
    }

    /**
     * Draws the steps in order: their HTML, plus the file's exports that the
     * embeds set (only the names in $exports, so an embed can't hand back more
     * than its file does).
     *
     * @param list<array{0: string, 1: array<string, mixed>, 2?: string}> $steps
     * @param array<string, mixed>                                         $page
     * @param array<string, mixed>                                         $exports
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function drawSteps(array $steps, array $page, ?int $listingId, array $exports): array
    {
        $html = '';
        foreach ($steps as [$embed, $fixed]) {
            [$part, $seen] = self::draw($embed, self::options($embed, $page, $fixed, $listingId));
            $html   .= $part;
            $exports = array_replace($exports, array_intersect_key($seen, $exports));
        }

        return ['html' => $html, 'exports' => $exports];
    }

    /**
     * The steps that draw: every step without a WHEN_ marker, and a marked one
     * only in its own case (a listing found, or the collective).
     *
     * @param list<array{0: string, 1: array<string, mixed>, 2?: string}> $steps
     * @return list<array{0: string, 1: array<string, mixed>, 2?: string}>
     */
    private static function stepsFor(array $steps, int $listingId): array
    {
        $case = $listingId === 0 ? self::WHEN_COLLECTIVE : self::WHEN_LISTING;

        return array_values(array_filter($steps, static fn(array $step): bool => ($step[2] ?? $case) === $case));
    }

    /**
     * The page's variables with an old script's names copied to Luster's (RENAMED),
     * unless the page set Luster's name itself.
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private static function renamed(string $set, string $file, array $page): array
    {
        foreach (self::RENAMED[$set][$file] ?? [] as $old => $new) {
            if (!isset($page[$new]) && isset($page[$old])) {
                $page[$new] = $page[$old];
            }
        }

        return $page;
    }

    /**
     * Fanatically's owned page shows a status view, read as Fanatically read it
     * (show-fanatically-owned.php:202-205): ?status= in the address when it's
     * there, or else the page's $fanatically_status. Only pending, upcoming,
     * closed, adopted_out and past count; anything else, an address value
     * included, means the current listings. Luster's owned embed takes the same
     * names as $luster_status, so that's what the page gets, unless it set
     * $luster_status itself. Once Luster's own ?cat= is in the address (a visitor
     * clicked one of the embed's own category or status links), ?status= no
     * longer counts.
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private static function fanaticallyOwnedStatus(array $page): array
    {
        if (isset($page['luster_status'])) {
            return $page;
        }

        $status = isset($_GET['status']) && !isset($_GET['cat']) ? $_GET['status'] : ($page['fanatically_status'] ?? null);
        if (is_string($status) && in_array($status, self::FANATICALLY_OWNED_STATUSES, true)) {
            $page['luster_status'] = $status;
        }

        return $page;
    }

    /**
     * An old Fanatically category link: ?fan_cat= on the owned page, ?category= on
     * the joined page, each a category slug or Fanatically category number, found
     * through FanaticallyBridgeResolver::category() (this site's links when
     * LUSTER_FN_SOURCE is set). Like Fanatically, a category's link takes in its
     * children too:
     *  - the owned page: while the embed draws, the address gets Luster's own ?cat=
     *    with the category's ID (the owned embed's ?cat= includes children), and
     *    it's taken out again after. A number can never be one of ?cat='s special
     *    words ('all', '__pending__' ...);
     *  - the joined page: the embed gets $luster_category_ids, the category and its
     *    children, and shows their listings as one group. Not through ?cat=, which
     *    there is a category name: a name can be 'all', and a renamed category's
     *    joined listings keep the old name (they're matched by ID too).
     *
     * Left alone, so the page shows every listing as Fanatically did for a link it
     * didn't know:
     *  - when Luster's own ?cat= is already there (a visitor clicked one of the
     *    embed's own links);
     *  - on the owned page while a status view shows (Fanatically only filtered
     *    the current listings by category);
     *  - when no single category is found;
     *  - when the links can't be read, with a comment saying so (and logged).
     *
     * @param array<string, mixed>                             $page
     * @param list<array{0: string, 1: array<string, mixed>}>  $steps
     * @param array<string, mixed>                             $exports
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function fanaticallyCategoryLink(string $file, array $page, array $steps, array $exports): array
    {
        $param   = $file === 'owned' ? 'fan_cat' : 'category';
        $value   = $_GET[$param] ?? null;
        $current = $file !== 'owned' || ($page['luster_status'] ?? 'current') === 'current';
        if (!is_string($value) || $value === '' || isset($_GET['cat']) || !$current) {
            return self::drawSteps($steps, $page, null, $exports);
        }

        $categoryIds = [];
        $note        = '';
        try {
            $categoryId = FanaticallyBridgeResolver::category(self::app()->getDatabase()->pdo(), $value, self::setting('LUSTER_FN_SOURCE'));
            if ($categoryId !== null) {
                $categoryIds = $file === 'owned' ? [$categoryId] : [$categoryId, ...self::childCategoryIds($categoryId)];
            }
        } catch (Throwable $e) {
            self::log('fanatically category link', $e);
            $note = self::comment("Luster couldn't read its category links, so ?{$param}= is left out and every listing shows.");
        }
        if ($categoryIds === []) {
            $drawn = self::drawSteps($steps, $page, null, $exports);

            return ['html' => $drawn['html'] . $note, 'exports' => $drawn['exports']];
        }

        if ($file === 'joined') {
            $steps = array_map(
                static fn(array $step): array => [$step[0], ['luster_category_ids' => $categoryIds] + $step[1]] + array_slice($step, 2, null, true),
                $steps,
            );

            return self::drawSteps($steps, $page, null, $exports);
        }

        $_GET['cat'] = (string) $categoryIds[0];
        try {
            return self::drawSteps($steps, $page, null, $exports);
        } finally {
            unset($_GET['cat']);
        }
    }

    /**
     * Fanatically's latest owned and latest joined files. Fanatically showed the
     * current listing it had added last (the highest ID), so the embeds get
     * $luster_latest_by = 'fanatically' (FILES): the newest by Fanatically ID
     * among this site's imported listings. Which site goes to the embed as
     * $luster_fanatically_source: LUSTER_FN_SOURCE, or '' for the only Fanatically
     * site Luster has (FanaticallyBridgeResolver::latestSource()).
     *
     * With more than one site and no setting, the page can't say which site it
     * is, so it says on the page that LUSTER_FN_SOURCE is needed (settingLine())
     * instead of showing a listing: picking from every site, or from listings
     * added in Luster, could show one this site never had.
     * A setting that isn't a valid Source ID is an error too, as everywhere.
     *
     * @param array<string, mixed>                             $page
     * @param list<array{0: string, 1: array<string, mixed>}>  $steps
     * @param array<string, mixed>                             $exports
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function fanaticallyLatest(array $page, array $steps, array $exports): array
    {
        $key = self::setting('LUSTER_FN_SOURCE');
        if ($key !== '' && !ListingAdminSourceKey::isValid($key)) {
            return ['html' => self::error("LUSTER_FN_SOURCE in luster-bridge.php isn't a valid Source ID."), 'exports' => $exports];
        }
        if (FanaticallyBridgeResolver::latestSource(self::app()->getDatabase()->pdo(), $key) === null) {
            return ['html' => self::settingLine(
                'More than one Fanatically site is imported into Luster. '
                . 'Set LUSTER_FN_SOURCE in luster-bridge.php to pick which Fanatically site this page belongs to.'
            ), 'exports' => $exports];
        }

        $steps = array_map(
            static fn(array $step): array => [$step[0], ['luster_fanatically_source' => $key] + $step[1]] + array_slice($step, 2, null, true),
            $steps,
        );

        return self::drawSteps($steps, $page, null, $exports);
    }

    /**
     * Fanatically's KIM page (show-fanatically-kim.php:141-195): with a listing, its
     * approved sign-ups, else every listing's in groups under its name; then the
     * sign-up form, with the listing picked when there is one. Fanatically's "Add
     * yourself" button opened the form with inline JavaScript, so the form simply
     * shows.
     *
     * With no listing set by the page, ?kim_id= (the links the KIM list makes on this
     * page: "See all", its page numbers) picks one, but only a listing the grouped
     * view shows (KimGroups::shows()). Anything else, and any ?id= the old page has,
     * shows the groups.
     *
     * @param array<string, mixed>                                         $page
     * @param list<array{0: string, 1: array<string, mixed>, 2?: string}>  $steps
     * @param array<string, mixed>                                         $exports
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function fanaticallyKim(array $page, array $steps, int $listingId, array $exports): array
    {
        $asked = self::wholeNumber($_GET[self::KIM_ID] ?? null);
        if ($listingId === 0 && $asked !== null && $asked > 0 && self::app()->isAddonInstalled('Kim')) {
            $db = self::app()->getDatabase();
            if ((new KimGroups(self::listings(), new ListingLifecycleRepo($db), new KimMemberRepo($db)))->shows($asked)) {
                $listingId = $asked;
            }
        }

        return self::drawSteps(self::stepsFor($steps, $listingId), $page, $listingId > 0 ? $listingId : null, $exports);
    }

    /**
     * Fanatically's head file (show-fanatically-head.php:38-55). It hands the page
     * Fanatically's $fan_* values for its own <head> code, not escaped, as
     * Fanatically did, then prints the tags its default head.php printed
     * (templates/display/head.php:16-22), escaped, with the listing's own type word
     * where Fanatically said "fanlisting" ("the Totoro clique"; ListingTypeWords), unless
     * the page sets $luster_head_tags = false. Like Fanatically's getById(), any status counts.
     * $fan_image_url is the picture's address the way Luster's embeds use it
     * (?luster_img=), and $fan_listing has the keys of Fanatically's listings table
     * that Luster has a value for, with Luster's listing ID as its id.
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $exports
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function fanaticallyHead(array $page, int $listingId, array $exports): array
    {
        $listing = self::listings()->getById($listingId);
        if ($listing === null) {
            return ['html' => self::comment("there's no listing " . $listingId . ' in Luster.'), 'exports' => $exports];
        }

        $db          = self::app()->getDatabase();
        $settings    = new ListingSettingsRepo($db);
        $description = $settings->getDescription($listingId);
        $image       = (string) $settings->getImage($listingId);
        $imageUrl    = $image !== '' ? '?luster_img=listings/' . $image : '';
        $lifecycle   = (new ListingLifecycleRepo($db))->getByListingId($listingId);

        $values = [
            'fan_title'       => $listing->title,
            'fan_subject'     => $listing->subject,
            'fan_description' => $description,
            'fan_url'         => $listing->url,
            'fan_image_url'   => $imageUrl,
            'fan_listing'     => [
                'id'          => $listing->id,
                'title'       => $listing->title,
                'subject'     => $listing->subject,
                'url'         => $listing->url,
                'description' => $description,
                // Fanatically's status words, which are Luster's too (ListingRowRenderer).
                'status'      => match (true) {
                    $lifecycle !== null => $lifecycle['lifecycle_status'],
                    $listing->trouble   => 'pending',
                    $listing->upcoming  => 'upcoming',
                    default             => 'current',
                },
                'opened_date' => $listing->opened,
                'image_url'   => $imageUrl,
            ],
        ];

        if (($page['luster_head_tags'] ?? true) === false) {
            return ['html' => '', 'exports' => $values];
        }

        $title = $listing->title !== '' ? $listing->title : $listing->subject;
        $type  = ListingTypeWords::publicWord($settings->getPublicListingType($listing));
        $html  = '<title>' . View::e($title) . ' // the ' . View::e($listing->subject) . ' ' . View::e($type) . "</title>\n"
            . "<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . ($description !== '' ? '<meta name="description" content="' . View::e($description) . "\">\n" : '')
            . '<meta name="keywords" content="' . View::e($listing->subject) . ' ' . View::e($type) . "\">\n";

        return ['html' => $html, 'exports' => $values];
    }

    /**
     * A Luster category's children, as Fanatically's category filter took them in
     * (show-fanatically-joined.php:103). Luster categories are one level deep.
     *
     * @return list<int>
     */
    private static function childCategoryIds(int $id): array
    {
        $stmt = self::app()->getDatabase()->pdo()->prepare('SELECT id FROM lstr_categories WHERE parent_id = :id ORDER BY id');
        $stmt->execute(['id' => $id]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    // -----------------------------------------------------------------------
    // Listing Admin files with work of their own
    // -----------------------------------------------------------------------

    /**
     * Listing Admin's show-random.php (show-random.php:19-131): owned listings
     * only when $show_owned = 'y', joined ones unless $show_joined = 'n', as its
     * defaults were. Each is the newest one, or a random one when its
     * $show_owned_rotate / $show_joined_rotate is 'y'. Luster draws one of each,
     * where Listing Admin drew $show_*_number (2 unless the page said otherwise).
     *
     * @param array<string, mixed>                             $page
     * @param list<array{0: string, 1: array<string, mixed>}>  $steps
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private static function listingAdminRandom(array $page, array $steps): array
    {
        $wanted = [];
        if (($page['show_owned'] ?? null) === 'y') {
            $wanted[] = ($page['show_owned_rotate'] ?? null) === 'y' ? 'random-listing' : 'latest-listing';
        }
        if (($page['show_joined'] ?? null) !== 'n') {
            $wanted[] = ($page['show_joined_rotate'] ?? null) === 'y' ? 'random-joined-listing' : 'latest-joined-listing';
        }

        return array_values(array_filter($steps, static fn(array $step): bool => in_array($step[0], $wanted, true)));
    }

    /**
     * Listing Admin's show-form.php (show-form.php:35-93, 327-584): the affiliates
     * list, then one form for contact and affiliation with a reason menu. Luster has
     * a form for each, so this draws the list, then the contact form, then the
     * affiliate application form, from the page's settings, read as Listing Admin
     * read them:
     *  - $fWhich: 'list' (only the list), 'form' (only the forms) or 'both', the
     *    default. Anything else counts as 'both';
     *  - $fClose = 'y': one line saying the forms are closed, instead of them. The
     *    list still shows;
     *  - $turnCon = 0 leaves the contact form out, $turnAff = 0 the application
     *    form ('0' and false count as 0 too, as in Listing Admin's loose check).
     *
     * Luster's own settings still decide: the application form only draws while
     * Luster takes applications for that listing or the collective, and a contact
     * embed draws nothing while its form is switched off. So with everything off,
     * nothing shows where the forms were. Only $fClose = 'y' shows the closed line.
     *
     * The list never draws an apply form of its own ($luster_affiliates_apply_form
     * = 'never'), even when its template asks for one. So the message the
     * application form leaves after it's sent waits for that form, instead of being
     * used up by the list.
     *
     * @param array<string, mixed>                                         $page
     * @param list<array{0: string, 1: array<string, mixed>, 2?: string}> $steps This listing's or the collective's steps (stepsFor()).
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function listingAdminForm(array $page, array $steps, int $listingId): array
    {
        $which = $page['fWhich'] ?? null;
        if (!in_array($which, ['list', 'form'], true)) {
            $which = 'both';
        }
        $closed = $which !== 'list' && ($page['fClose'] ?? null) === 'y';

        $wanted = [];
        if ($which !== 'form') {
            $wanted[] = 'affiliates';
        }
        if ($which !== 'list' && !$closed) {
            if (self::switchedOn($page, 'turnCon')) {
                array_push($wanted, 'contact', 'collective-contact');
            }
            if (self::switchedOn($page, 'turnAff') && self::takesAffiliateApplications($listingId)) {
                $wanted[] = 'affiliate-apply';
            }
        }

        $drawn = self::drawSteps(
            array_values(array_filter($steps, static fn(array $step): bool => in_array($step[0], $wanted, true))),
            $page,
            $listingId,
            [],
        );

        return ['html' => $drawn['html'] . ($closed ? self::FORMS_CLOSED_LINE : ''), 'exports' => []];
    }

    /**
     * Listing Admin's $turnAff and $turnCon: on unless the page sets 0.
     *
     * @param array<string, mixed> $page
     */
    private static function switchedOn(array $page, string $name): bool
    {
        return !in_array($page[$name] ?? 1, [0, '0', false], true);
    }

    /**
     * Whether Luster takes affiliate applications for the listing (for 0, the
     * collective), read the way affiliate-apply.php reads it: Allow Affiliate
     * Applications on the listing's page, or Collective Settings. A setting that
     * can't be read counts as on there too, and the form then shows what's wrong.
     */
    private static function takesAffiliateApplications(int $listingId): bool
    {
        $db = self::app()->getDatabase();
        if ($listingId === 0) {
            return ((new SiteSettingsRepo($db))->get('collective_affiliate_apply_enabled') ?? '1') === '1';
        }

        return (new ListingSettingsRepo($db))->getAffiliateApplySettings($listingId)['enabled'];
    }

    /**
     * Listing Admin's show-real-stats.php draws nothing: it sets 13 counts for
     * the page to print (show-real-stats.php:24-56). Luster's collective stats
     * embed works them out, with Luster's own rules for what counts, and what it
     * drew is left out (drawForValues()). When the embed stopped before its
     * counts, its message shows instead and every count stays empty.
     *
     * @param array<string, mixed>                             $page
     * @param list<array{0: string, 1: array<string, mixed>}>  $steps
     * @param array<string, mixed>                             $exports
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function listingAdminRealStats(array $page, array $steps, array $exports): array
    {
        [$embed, $fixed] = $steps[0];
        [$drawn, $seen]  = self::drawForValues($embed, self::options($embed, $page, $fixed, null));
        if (!array_key_exists('luster_owned', $seen)) {
            return ['html' => $drawn, 'exports' => $exports];
        }

        $stats      = $seen + self::EXPORTS['collective-stats'];
        $categories = is_array($stats['luster_categories']) ? $stats['luster_categories'] : [];
        $newest     = is_array($stats['luster_owned_newest']) ? ($stats['luster_owned_newest'][0] ?? null) : null;
        $current    = (int) $stats['luster_owned_active'];
        $upcoming   = (int) $stats['luster_owned_upcoming'];
        $pending    = (int) $stats['luster_owned_pending'];
        $approved   = (int) $stats['luster_members_approved'];
        $unapproved = (int) $stats['luster_members_pending'];

        $listed = 0;
        foreach ($categories as $category) {
            $listed += is_array($category) ? (int) ($category['count'] ?? 0) : 0;
        }

        return ['html' => '', 'exports' => [
            'affiliates'            => (int) $stats['luster_affiliates_total'],
            'affiliates_collective' => (int) $stats['luster_affiliates_sitewide'],
            'categories'            => count($categories),
            'categories_listed'     => $listed,
            'current'               => $current,
            'upcoming'              => $upcoming,
            'pending'               => $pending,
            'listings'              => $current + $upcoming + $pending,
            'joined'                => (int) $stats['luster_joined'],
            'approved'              => $approved,
            'unapproved'            => $unapproved,
            'members'               => $approved + $unapproved,
            'newest'                => $newest instanceof Listing ? self::newestLink($newest) : '',
        ]];
    }

    /**
     * Listing Admin's $newest: a link to the newest current listing, worded the
     * way its getNewest() wrote it (fun-listings.inc.php:229), but escaped.
     */
    private static function newestLink(Listing $listing): string
    {
        return '<a href="' . View::e($listing->url) . '" title="' . View::e($listing->title . ', the ' . $listing->subject . ' listing') . '">'
            . View::e($listing->subject) . ' &#187;</a>';
    }

    /**
     * Listing Admin's show-kim-stats.php: "12 approved sign-ups". Sign-ups, not
     * people, since one person can sign up for several listings. Listing Admin's
     * pending count and last-updated date are left out. With the KIM add-on
     * switched off it prints nothing, as the KIM embeds do.
     */
    private static function kimStatsLine(): string
    {
        $app = self::app();
        if (!$app->isAddonInstalled('Kim')) {
            return '';
        }

        $count = (int) array_sum((new KimMemberRepo($app->getDatabase()))->getApprovedCountsAll());

        return '<p class="fl-kim-stats">' . $count . ' approved sign-up' . ($count === 1 ? '' : 's') . '</p>';
    }

    // -----------------------------------------------------------------------
    // Enthusiast files with work of their own
    // -----------------------------------------------------------------------

    /**
     * Enthusiast's show_sort.php and show_members.php. Enthusiast's own members
     * snippet includes both, sort first (install.txt, step 3, and its sample
     * list.php): show_sort.php drew the sort links, show_members.php the list, and
     * show_members.php's own copy of the sort links was skipped (require_once).
     *
     * Luster's member list has its sort links in it, so show_sort.php draws the
     * whole list (a page with only show_sort.php still shows one), and leaves a
     * mark saying what it drew: the listing and every Luster setting the list got.
     * The next show_members.php that would draw exactly that list draws nothing
     * but a comment, and uses the mark up. So:
     *  - the old pair shows one list, not two, whatever Enthusiast settings like
     *    $show_sort_field sit between them;
     *  - a second show_members.php after the pair draws again, as the page asked;
     *  - a show_members.php for another listing, or with other Luster settings
     *    ($luster_per_page and so on) set between the two, is a different list,
     *    and draws. The mark waits for one that matches;
     *  - a show_sort.php that showed the bridge's error instead (its listing
     *    wasn't found, or the embed threw) leaves no mark of its own. One that
     *    drew replaces any earlier mark.
     *
     * @param array<string, mixed>                             $page
     * @param list<array{0: string, 1: array<string, mixed>}>  $steps
     * @return array{html: string, exports: array<string, mixed>}
     */
    private static function enthusiastMembers(string $file, array $page, array $steps, int $listingId): array
    {
        [$embed, $fixed] = $steps[0];
        $list            = self::options($embed, $page, $fixed, $listingId);

        if ($file === 'members' && self::$sortedList === $list) {
            self::$sortedList = null;

            return ['html' => self::comment(self::ALREADY_SORTED), 'exports' => []];
        }

        $drawn = self::drawSteps($steps, $page, $listingId, []);
        if ($file === 'sort') {
            self::$sortedList = $list;
        }

        return $drawn;
    }

    // -----------------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------------

    private static function error(string $detail): string
    {
        return self::ERROR_LINE . self::comment($detail);
    }

    /**
     * What a file shows when it can't draw, for $message (an error, or a setting
     * the owner has to make when it starts with NEEDS_SETTING): the error line and
     * a comment, the setting on the page (settingLine()), or only the comment for
     * a file in the page's <head> (IN_HEAD), where nothing may show.
     */
    private static function notDrawn(string $set, string $file, string $message): string
    {
        $needsSetting = str_starts_with($message, self::NEEDS_SETTING);
        if ($needsSetting) {
            $message = substr($message, strlen(self::NEEDS_SETTING));
        }
        if (in_array($set . '/' . $file, self::IN_HEAD, true)) {
            return self::comment($message);
        }

        return $needsSetting ? self::settingLine($message) : self::error($message);
    }

    /**
     * A setting only the owner can make, said on the page in place of the error
     * line, the way luster-bridge.php says a folder needs a newer PHP: a comment
     * would leave the owner with just "couldn't be shown". Only fixed text and a
     * listing number the bridge has already checked is a whole number go in it,
     * never a page's own text.
     */
    private static function settingLine(string $text): string
    {
        return '<p class="fl-errors">' . View::e($text) . '</p>';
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

    private static function listings(): ListingRepo
    {
        $app = self::app();

        return new ListingRepo($app->getDatabase(), $app->getConfig());
    }

    /** A bridge setting (a constant luster-bridge.php defines), '' when it's not there. */
    private static function setting(string $name): string
    {
        return defined($name) ? (string) constant($name) : '';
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
