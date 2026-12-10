<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\ListingSuccessMessage;
use Luster\Support\SuccessRenderer;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateMode;
use Luster\Support\TemplateCheck\TemplateProfile;

/**
 * Every token the Template Checker says a template fills really is filled by its page,
 * on a real database.
 *
 * For each template in TemplateCatalog, and each way its page draws it (a mode), this
 * saves one holding every value, condition and loop its profile says that way fills,
 * each loop with a row marker, opens the real embed and checks the template was drawn,
 * no token is left as typed, and each loop drew a row. The token lists come from the
 * catalog on purpose: what's checked is the catalog's own claim that these are filled,
 * which is the claim that hides a Problem if it's wrong. The other way round (a token
 * the checker calls unfilled that the page does fill) is TemplatePlacementTest's.
 *
 * Runs inside TemplateContractsCheck, whose rows (the collective affiliate and code, a
 * closed listing, a KIM sign-up) and PagesCheck's give the loops something to draw.
 */
final class TemplateCatalogCheck
{
    /**
     * Which embed draws each template, where it's saved, and anything the address needs.
     * 'collective_page' draws it with no listing (0). 'empty' lists loops this page never
     * has rows for (the Past view lists no current listings; the latest and random pages
     * list one current listing), so their blocks draw nothing. 'view' is the address and
     * text of the view an early condition draws instead (TemplateView).
     */
    private const PAGES = [
        // Sorted by name, the page lists the members; sorted by country, its country view
        // lists the countries in the loop's place.
        'members_template'                      => ['embed' => 'members', 'scope' => 'listing', 'query' => '&sort=name',
            'view' => ['query' => '&sort=country', 'shows' => 'Brazil (20)']],
        'stats_template'                        => ['embed' => 'stats', 'scope' => 'listing'],
        'affiliates_section_template'           => ['embed' => 'affiliates', 'scope' => 'listing'],
        'collective_affiliates_section_template' => ['embed' => 'affiliates', 'scope' => 'collective', 'collective_page' => true],
        'codes_template'                        => ['embed' => 'codes', 'scope' => 'listing'],
        'collective_codes_template'             => ['embed' => 'codes', 'scope' => 'collective', 'collective_page' => true],
        'newsfeed_template'                     => ['embed' => 'newsfeed', 'scope' => 'listing'],
        'collective_newsfeed_template'          => ['embed' => 'collective-newsfeed', 'scope' => 'collective', 'collective_page' => true],
        'wishlist_template'                     => ['embed' => 'wishlist', 'scope' => 'collective', 'collective_page' => true],
        'owned_template'                        => ['embed' => 'owned', 'scope' => 'collective', 'collective_page' => true, 'query' => '&status=all&exclude_pending=0'],
        'past_owned_template'                   => ['embed' => 'owned', 'scope' => 'collective', 'collective_page' => true, 'query' => '&cat=__past__',
            'empty' => ['current', 'upcoming', 'pending']],
        'latest_listing_template'               => ['embed' => 'latest-listing', 'scope' => 'collective', 'collective_page' => true,
            'empty' => ['upcoming', 'pending', 'closed', 'adopted_out', 'past']],
        'random_listing_template'               => ['embed' => 'random-listing', 'scope' => 'collective', 'collective_page' => true,
            'empty' => ['upcoming', 'pending', 'closed', 'adopted_out', 'past']],
        'joined_template'                       => ['embed' => 'joined', 'scope' => 'collective', 'collective_page' => true, 'query' => '&cat=all'],
        'latest_joined_listing_template'        => ['embed' => 'latest-joined-listing', 'scope' => 'collective', 'collective_page' => true],
        'random_joined_listing_template'        => ['embed' => 'random-joined-listing', 'scope' => 'collective', 'collective_page' => true],
        'collective_stats_template'             => ['embed' => 'collective-stats', 'scope' => 'collective'],
        'collective_kim_list_overview_template' => ['embed' => 'kim', 'scope' => 'collective', 'collective_page' => true],
        'collective_kim_list_subject_template'  => ['embed' => 'kim', 'scope' => 'collective', 'query' => '&kim_subject=1'],
        'collective_kim_list_grouped_template'  => ['embed' => 'kim', 'scope' => 'collective', 'collective_page' => true, 'query' => '&kim_group=1'],
        'join_form_template'                    => ['embed' => 'join', 'scope' => 'listing'],
        'update_form_template'                  => ['embed' => 'update', 'scope' => 'listing'],
        'reset_form_template'                   => ['embed' => 'reset', 'scope' => 'listing'],
        'contact_form_template'                 => ['embed' => 'contact', 'scope' => 'listing'],
        'collective_contact_form_template'      => ['embed' => 'collective-contact', 'scope' => 'collective', 'collective_page' => true],
        'codes_submit_form_template'            => ['embed' => 'codes-submit', 'scope' => 'listing'],
        'collective_codes_submit_form_template' => ['embed' => 'collective-codes-submit', 'scope' => 'collective', 'collective_page' => true],
        'affiliate_apply_form_template'         => ['embed' => 'affiliate-apply', 'scope' => 'listing'],
        'collective_affiliate_apply_form_template' => ['embed' => 'affiliate-apply', 'scope' => 'collective', 'collective_page' => true],
        'collective_adoption_form_template'     => ['embed' => 'adopt', 'scope' => 'collective', 'collective_page' => true],
        'kim_signup_form_template'              => ['embed' => 'kim-join', 'scope' => 'collective', 'collective_page' => true],
        'kim_update_form_template'              => ['embed' => 'kim-update', 'scope' => 'collective', 'collective_page' => true],
        'kim_reset_form_template'               => ['embed' => 'kim-reset', 'scope' => 'collective', 'collective_page' => true],
        'collective_update_form_template'       => ['embed' => 'collective-update', 'scope' => 'collective', 'collective_page' => true],
    ];

    /** Drawn here by their own renderers: Join Rules through both rules embeds, the Success Messages for each moment. */
    private const ELSEWHERE = ['rules_body', 'success_template', 'collective_success_template'];

    public static function run(Report $report, LusterSite $site, int $listing): void
    {
        $report->section('The template checker\'s tokens are the ones the pages fill');

        $keys  = TemplateCatalog::keys();
        $own   = array_values(array_filter($keys, static fn(string $key): bool => !str_starts_with($key, 'listing_default_')));
        $drawn = [...array_keys(self::PAGES), ...self::ELSEWHERE];
        sort($own);
        sort($drawn);
        $report->check('every template the checker knows is drawn here', $own === $drawn,
            'known: ' . implode(', ', array_diff($own, $drawn)) . '; drawn but unknown: ' . implode(', ', array_diff($drawn, $own)));

        // A Global template is drawn wherever a listing has none of its own, with that template's profile.
        $differ = [];
        foreach ($keys as $key) {
            if (str_starts_with($key, 'listing_default_') && !self::sameProfile($key, substr($key, strlen('listing_default_')))) {
                $differ[] = $key;
            }
        }
        $report->check('each Global template is checked as its listing template is', $differ === [], implode(', ', $differ));

        $undo = self::addRows($site, $listing);
        try {
            foreach (self::PAGES as $key => $where) {
                self::draw($report, $site, $listing, $key, $where);
            }
            self::drawRules($report, $site, $listing);
            self::drawSuccess($report, $site, $listing);
        } finally {
            $undo();
        }
    }

    private static function sameProfile(string $global, string $listing): bool
    {
        $a = TemplateCatalog::profile($global);
        $b = TemplateCatalog::profile($listing);
        if ($a === null || $b === null) {
            return false;
        }
        $modes = static fn(TemplateProfile $p): array => array_map(static fn(TemplateMode $m): array => [$m->name, $m->loops, $m->pageTokens, $m->rowOf], $p->modes);

        return $a->knownTokens() === $b->knownTokens() && array_keys($a->loops) === array_keys($b->loops) && $modes($a) === $modes($b)
            && $a->view == $b->view;
    }

    /**
     * Rows the main site doesn't have yet: a previous owner, a Top Wanted and a Granted
     * wish, an upcoming, a pending and an adopted-out listing, and Contact switched on.
     *
     * @return \Closure(): void puts it all back
     */
    private static function addRows(LusterSite $site, int $listing): \Closure
    {
        $pdo   = $site->pdo();
        $added = ['owners' => [], 'wishes' => [], 'listings' => []];

        $pdo->prepare("INSERT INTO lstr_listing_previous_owners (fanlisting_id, owner_name, owner_url, sort_order) VALUES (?, 'Catalog Previous', 'https://example.com/previous/', 1)")
            ->execute([$listing]);
        $added['owners'][] = (int) $pdo->lastInsertId();

        foreach (['top', 'granted'] as $type) {
            $pdo->prepare("INSERT INTO lstr_wishlist (subject, url, type, added_at) VALUES (?, 'https://example.com/wish-catalog/', ?, '2024-02-04')")
                ->execute(['Catalog Wish ' . $type, $type]);
            $added['wishes'][] = (int) $pdo->lastInsertId();
        }

        $memberTable = (string) ($site->rows('SELECT dbtable FROM owned WHERE listingid = ?', [$listing])[0]['dbtable'] ?? '');
        foreach ([['Catalog Upcoming', 1, null], ['Catalog Pending', 0, null], ['Catalog Adopted', 0, 'adopted_out']] as [$title, $status, $lifecycle]) {
            $pdo->prepare("INSERT INTO owned (title, subject, url, status, dbtable, additional) VALUES (?, ?, 'https://example.com/catalog/', ?, ?, '')")
                ->execute([$title, $title, $status, $memberTable]);
            $id = (int) $pdo->lastInsertId();
            $added['listings'][] = $id;
            if ($lifecycle !== null) {
                $pdo->prepare('INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES (?, ?)')->execute([$id, $lifecycle]);
            }
        }

        $contact = $site->value('SELECT contact_enabled FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$listing]);
        $pdo->prepare('UPDATE lstr_fanlisting_settings SET contact_enabled = 1 WHERE fanlisting_id = ?')->execute([$listing]);

        return static function () use ($pdo, $added, $contact, $listing): void {
            $pdo->prepare('UPDATE lstr_fanlisting_settings SET contact_enabled = ? WHERE fanlisting_id = ?')->execute([$contact === false ? 0 : $contact, $listing]);
            foreach ($added['owners'] as $id) {
                $pdo->prepare('DELETE FROM lstr_listing_previous_owners WHERE id = ?')->execute([$id]);
            }
            foreach ($added['wishes'] as $id) {
                $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = ?')->execute([$id]);
            }
            foreach ($added['listings'] as $id) {
                $pdo->prepare('DELETE FROM lstr_listing_lifecycle WHERE fanlisting_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM owned WHERE listingid = ?')->execute([$id]);
            }
        };
    }

    /** @param array{embed: string, scope: string, collective_page?: bool, query?: string, empty?: list<string>, view?: array{query: string, shows: string}} $where */
    private static function draw(Report $report, LusterSite $site, int $listing, string $key, array $where): void
    {
        $profile = TemplateCatalog::profile($key);
        if (!$report->check($key . ': the checker knows it', $profile !== null)) {
            return;
        }
        $address = '/embed-host.php?embed=' . $where['embed'] . '&listing=' . (($where['collective_page'] ?? false) ? 0 : $listing) . ($where['query'] ?? '');

        foreach ($profile->modes === [] ? [null] : $profile->modes as $mode) {
            $name   = $key . ($mode !== null ? ', drawn ' . $mode->name : '');
            $marker = 'catalog-check-' . str_replace('_', '-', $key) . ($mode !== null ? '-' . $mode->name : '');
            [$text, $tokens, $loops] = self::written($profile, $mode, $marker, true);

            $before = TemplateContractsCheck::save($site, $key, $where['scope'], $listing, $text);
            try {
                $page = $site->browser->get($address);
            } finally {
                TemplateContractsCheck::save($site, $key, $where['scope'], $listing, $before);
            }
            self::checkDrawn($report, $name, $page->body, $marker, $tokens, array_values(array_diff($loops, $where['empty'] ?? [])), $page->excerpt());
        }

        // The view an early condition draws instead (Members sorted by country): its own
        // code fills the page's tokens around the page's own list, which takes the place of
        // the loop's first block, so the loop draws no row.
        $view = $profile->view;
        if ($view === null || !$report->check($key . ': drawn in its ' . $view->condition . ' view too', isset($where['view']))) {
            return;
        }
        $mode = null;
        foreach ($profile->modes as $candidate) {
            if ($candidate->pageTokens && in_array($view->loop, $candidate->loops, true)) {
                $mode = $candidate;
            }
        }
        $name   = $key . ', drawn in its ' . $view->condition . ' view';
        $marker = 'catalog-check-' . str_replace('_', '-', $key) . '-view';
        [$text, $tokens] = self::written($profile, $mode, $marker, true);

        $before = TemplateContractsCheck::save($site, $key, $where['scope'], $listing, $text);
        try {
            $page = $site->browser->get('/embed-host.php?embed=' . $where['embed'] . '&listing=' . (($where['collective_page'] ?? false) ? 0 : $listing) . $where['view']['query']);
        } finally {
            TemplateContractsCheck::save($site, $key, $where['scope'], $listing, $before);
        }
        self::checkDrawn($report, $name, $page->body, $marker, $tokens, [], $page->excerpt());
        $report->check($name . ': the page\'s own list takes the loop\'s place',
            !str_contains($page->body, self::row($view->loop)) && str_contains($page->text(), $where['view']['shows']), $page->excerpt());
    }

    /**
     * Join Rules, written as HTML and as plain lines (no HTML: each line a rule), saved as
     * the listing's own rules and drawn by the rules page and the agreement gate.
     */
    private static function drawRules(Report $report, LusterSite $site, int $listing): void
    {
        $profile = TemplateCatalog::profile('rules_body');
        if (!$report->check('rules_body: the checker knows it', $profile !== null)) {
            return;
        }
        $pdo = $site->pdo();
        foreach ($profile->modes as $mode) {
            $marker = 'catalog-check-rules-' . $mode->name;
            [$text, $tokens] = self::written($profile, $mode, $marker, $mode->name === 'html');
            $pdo->prepare('INSERT INTO lstr_rules (fanlisting_id, body, enabled, use_global, ask_agreement) VALUES (?, ?, 1, 0, 1)')->execute([$listing, $text]);
            try {
                foreach (['rules', 'rules-gate'] as $embed) {
                    $page = $site->browser->get('/embed-host.php?embed=' . $embed . '&listing=' . $listing);
                    self::checkDrawn($report, 'rules_body, drawn ' . $mode->name . ' by ' . $embed, $page->body, $marker, $tokens, [], $page->excerpt());
                }
            } finally {
                $pdo->prepare('DELETE FROM lstr_rules WHERE fanlisting_id = ?')->execute([$listing]);
            }
        }
    }

    /**
     * Each Success Message, with a part for every moment holding every value and the other
     * conditions, drawn for each moment its forms have (SuccessRenderer's lists).
     */
    private static function drawSuccess(Report $report, LusterSite $site, int $listing): void
    {
        $db  = $site->luster();
        $row = (new ListingRepo($db, $site->config()))->getById($listing);
        if (!$report->check('success messages: the listing to draw them for is there', $row !== null)) {
            return;
        }
        $draws = [
            'success_template'            => [SuccessRenderer::LISTING_ACTIONS, 'listing',
                static fn(string $action): string => (new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db)))->render($row, $action)],
            'collective_success_template' => [SuccessRenderer::COLLECTIVE_ACTIONS, 'collective',
                static fn(string $action): string => (new CollectiveSuccessMessage(new SiteSettingsRepo($db)))->render($action)],
        ];
        foreach ($draws as $key => [$actions, $scope, $render]) {
            $profile = TemplateCatalog::profile($key);
            if (!$report->check($key . ': the checker knows it', $profile !== null)) {
                continue;
            }
            $tokens = [];
            $inner  = '';
            foreach ($profile->values as $value) {
                $inner .= self::value($value, $tokens);
            }
            $moments = array_map(static fn(string $action): string => str_replace('-', '_', $action), $actions);
            foreach ($profile->conditions as $condition) {
                if (!in_array($condition, $moments, true)) {
                    $inner .= self::block('if_' . $condition, 'y', $tokens);
                }
            }
            $parts = [];
            foreach ($profile->conditions as $condition) {
                if (in_array($condition, $moments, true)) {
                    // Closed with a colon, so one marker is never part of another (updated, updated_pending).
                    $parts[] = self::block('if_' . $condition, '<p>catalog-check-success:' . $condition . ':</p>' . $inner, $tokens);
                }
            }
            $missing = array_values(array_diff($moments, $profile->conditions));
            $report->check($key . ': the checker knows every moment its forms have', $missing === [], implode(', ', $missing));

            $before = TemplateContractsCheck::save($site, $key, $scope, $listing, implode("\n", $parts));
            try {
                foreach ($actions as $action) {
                    $html = $render($action);
                    self::checkDrawn($report, $key . ', for ' . $action, $html, 'catalog-check-success:' . str_replace('-', '_', $action) . ':', $tokens, [], $html);
                }
            } finally {
                TemplateContractsCheck::save($site, $key, $scope, $listing, $before);
            }
        }
    }

    /**
     * @param list<string> $tokens every token written
     * @param list<string> $loops  the loops that must have drawn a row
     */
    private static function checkDrawn(Report $report, string $name, string $html, string $marker, array $tokens, array $loops, string $excerpt): void
    {
        $tokens = array_values(array_unique($tokens));
        $left   = array_values(array_filter($tokens, static fn(string $token): bool => str_contains($html, $token)));
        $empty  = array_values(array_filter($loops, static fn(string $loop): bool => !str_contains($html, self::row($loop))));
        $report->check($name . ': its page draws it', str_contains($html, $marker), $excerpt);
        $report->check($name . ': every token the checker calls filled is filled (' . count($tokens) . ')', $left === [], 'left as typed: ' . implode(' ', $left));
        if ($loops !== []) {
            $report->check($name . ': each loop drew a row', $empty === [], 'no row: ' . implode(', ', $empty));
        }
    }

    /**
     * The template for one way its page draws it: the early tokens (filled whichever way),
     * the page's own values and conditions when this way fills them, and each loop of this
     * way, a loop inside another inside it. A way whose template is the row (Members
     * without its loop) is written as the row.
     *
     * @return array{0: string, 1: list<string>, 2: list<string>} the text, every token in it, every loop in it
     */
    private static function written(TemplateProfile $profile, ?TemplateMode $mode, string $marker, bool $html): array
    {
        $tokens = [];
        $parts  = [$html ? '<p>' . $marker . '</p>' : $marker];
        foreach ($profile->earlyValues as $value) {
            $parts[] = self::value($value, $tokens);
        }
        foreach ($profile->earlyConditions as $condition) {
            $parts[] = self::block('if_' . $condition, 'y', $tokens);
        }

        if ($mode !== null && $mode->rowOf !== null) {
            $loop    = $profile->loops[$mode->rowOf];
            $parts[] = self::row($loop->name);
            foreach ($loop->values as $value) {
                $parts[] = self::value($value, $tokens);
            }
            foreach ($loop->conditions as $condition) {
                $parts[] = self::block('if_' . $condition, 'y', $tokens);
            }

            return [implode("\n", $parts), $tokens, [$loop->name]];
        }

        if ($mode === null || $mode->pageTokens) {
            foreach ($profile->values as $value) {
                $parts[] = self::value($value, $tokens);
            }
            foreach ($profile->conditions as $condition) {
                $parts[] = self::block('if_' . $condition, 'y', $tokens);
            }
        }

        $loops = $mode === null ? array_keys($profile->loops) : $mode->loops;
        foreach ($loops as $name) {
            $parent = $profile->loops[$name]->parent;
            if ($parent === null || !in_array($parent, $loops, true)) {
                $parts[] = self::loop($profile, $name, $loops, $tokens);
            }
        }

        return [implode("\n", $parts), $tokens, $loops];
    }

    /**
     * @param list<string> $loops  the loops of this way
     * @param list<string> $tokens every token written, added to
     */
    private static function loop(TemplateProfile $profile, string $name, array $loops, array &$tokens): string
    {
        $loop  = $profile->loops[$name];
        $inner = self::row($name);
        foreach ($loop->values as $value) {
            $inner .= self::value($value, $tokens);
        }
        foreach ($loop->conditions as $condition) {
            $inner .= self::block('if_' . $condition, 'y', $tokens);
        }
        foreach ($loops as $child) {
            if ($profile->loops[$child]->parent === $name) {
                $inner .= self::loop($profile, $child, $loops, $tokens);
            }
        }

        return self::block('each_' . $name, $inner, $tokens);
    }

    /** @param list<string> $tokens */
    private static function value(string $name, array &$tokens): string
    {
        $tokens[] = '{' . $name . '}';

        return '[{' . $name . '}]';
    }

    /** @param list<string> $tokens */
    private static function block(string $open, string $inner, array &$tokens): string
    {
        $tokens[] = '{' . $open . '}';
        $tokens[] = '{/' . $open . '}';

        return '{' . $open . '}' . $inner . '{/' . $open . '}';
    }

    private static function row(string $loop): string
    {
        return '<span>row-' . $loop . '</span>';
    }
}
