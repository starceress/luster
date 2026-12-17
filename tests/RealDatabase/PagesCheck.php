<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

/**
 * Opens every admin page and every public embed. Most of Luster's SQL only ever runs
 * when a page asks for it, so this is what catches a query a real server refuses.
 * A page that catches the error and carries on still fails here, because the error
 * ends up in the log.
 *
 * A page only counts if it was really reached. By default that means HTTP 200 at the
 * same address that was asked for, so being sent to Login, or getting "not found",
 * is a failure. Anything else has to be written down in forwards() or
 * needsAnEarlierStep() below, so a new route that doesn't open properly fails until
 * someone decides what it should do.
 */
final class PagesCheck
{
    /** The doors of the admin panel, which only make sense when you aren't logged in. */
    private const OPENED_LOGGED_OUT = ['/admin/login', '/admin/forgot', '/admin/reset/{token}'];

    /**
     * What an embed has to show for the first listing, which proves its rows were read.
     * A failed read in some embeds looks just like having nothing to show.
     */
    private const EMBED_MUST_SHOW = [
        'adopt'                 => 'Cats',
        'affiliates'            => 'A Friend',
        'collective-newsfeed'   => PageFixtures::COLLECTIVE_NEWS,
        'collective-stats'      => 'Total members',
        // The listing's rules ask fans to agree, so the join form shows them first (J6).
        'join'                  => PageFixtures::RULES_TEXT,
        'kim'                   => 'Cats',
        // The KIM list's old file name, which forwards to kim.php.
        'kim-list'              => 'Cats',
        'latest-joined-listing' => PageFixtures::JOINED_NAME,
        'members'               => 'Brazil (20)',
        'newsfeed'              => PageFixtures::LISTING_NEWS,
        'random-joined-listing' => PageFixtures::JOINED_NAME,
        'rules'                 => PageFixtures::RULES_TEXT,
        'rules-gate'            => PageFixtures::RULES_TEXT,
        'stats'                 => 'Members:',
        'wishlist'              => PageFixtures::WISHED_SUBJECT,
    ];

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Every admin page and public embed');

        $ids     = PageFixtures::add($report, $site, $ids);
        $visitor = new Browser($site->url);

        self::checkTheLoginDoorIsShut($report, $site, $visitor);

        $routes      = self::adminRoutes();
        $addressEnds = self::addressEndings($ids);
        $forwards    = self::forwards($site, $ids);
        $earlierStep = self::needsAnEarlierStep($ids);

        $unknown = array_diff(array_merge(array_keys($addressEnds), array_keys($forwards), array_keys($earlierStep)), $routes);
        $report->check('every special case listed here is still a real route', $unknown === [], implode(', ', $unknown));

        foreach ($routes as $route) {
            $browser = in_array($route, self::OPENED_LOGGED_OUT, true) ? $visitor : $site->browser;
            $url     = self::fillIn($route, $ids) . ($addressEnds[$route] ?? '');
            $lands   = $forwards[$route] ?? $earlierStep[$route][0] ?? $url;

            self::open($report, $site, $browser, '/public' . $url, '/public' . $lands);
        }
        $reached = count($routes) - count($earlierStep);
        $report->check($reached . ' admin pages were reached, out of ' . count($routes), $routes !== []);

        foreach ($earlierStep as $route => [, $why]) {
            $report->note("{$route} wasn't reached itself, only its way back out: {$why}");
        }

        self::openTheEmailSelectedPage($report, $site, $ids);

        $extra = self::pagesWithOptions($ids);
        foreach ($extra as $url) {
            self::open($report, $site, $site->browser, '/public' . $url, '/public' . $url);
        }
        $report->check(count($extra) . ' pages with sorting, searching and paging were reached', $extra !== []);

        $embeds = self::embeds();
        foreach ($embeds as $embed) {
            $first = '/embed-host.php?embed=' . $embed . '&listing=' . $ids['listing'];
            self::openEmbed($report, $site, $first, self::EMBED_MUST_SHOW[$embed] ?? '');
            self::openEmbed($report, $site, '/embed-host.php?embed=' . $embed . '&listing=' . $ids['capitals_listing'], '');
        }
        $report->check(count($embeds) . ' public embeds were opened for two listings', $embeds !== []);

        foreach (self::embedsWithOptions($ids) as $url => $mustShow) {
            self::openEmbed($report, $site, $url, $mustShow);
        }

        // The rules PageFixtures gave both listings ask fans to agree, which puts the gate in
        // front of their join forms (Join Rules J6). The checks after this one draw those
        // join forms as a fan who hasn't agreed, so the rules go once they're drawn here.
        $site->pdo()->prepare('DELETE FROM lstr_rules WHERE fanlisting_id IN (?, ?)')
            ->execute([(int) $ids['listing'], (int) $ids['capitals_listing']]);

        $report->check('the scheduled job (cron.php) runs', $site->runCron() === 0);

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    /** Where a page ended up, the same way the addresses here are written. */
    private static function landedAt(LusterSite $site, Page $page): string
    {
        return substr($page->url, strlen($site->url));
    }

    private static function open(Report $report, LusterSite $site, Browser $browser, string $url, string $expected): void
    {
        $page = $browser->get($url);

        // Some pages are asked for by the admin panel's scripts. Those answer an
        // unusable request with HTTP 200 and {"error":...}, so 200 alone proves nothing.
        $reached = $page->status === 200
            && self::landedAt($site, $page) === $expected
            && !str_starts_with($page->body, '{"error"');

        $report->checkQuietly('opened ' . $url, $reached, 'expected HTTP 200 at ' . $expected . ', got ' . $page->excerpt());
    }

    private static function openEmbed(Report $report, LusterSite $site, string $url, string $mustShow): void
    {
        $page = $site->browser->get($url);

        $reached = $page->status === 200
            && self::landedAt($site, $page) === $url
            && trim($page->body) !== ''
            && !str_contains($page->body, 'Luster embed error')
            && !str_contains($page->body, '<!-- Luster')
            && str_contains($page->text(), $mustShow);

        $wanted = $mustShow !== '' ? ', showing "' . $mustShow . '"' : '';
        $report->checkQuietly('opened ' . $url, $reached, 'expected a working embed' . $wanted . ', got ' . $page->excerpt() . ' ' . substr($page->body, 0, 120));
    }

    /** Shows the checks above can tell a locked page from a page that really opened. */
    private static function checkTheLoginDoorIsShut(Report $report, LusterSite $site, Browser $visitor): void
    {
        $page = $visitor->get('/public/admin/members');
        $report->check("someone who isn't logged in gets sent to Login", self::landedAt($site, $page) === '/public/admin/login', $page->excerpt());
    }

    /**
     * This page has no address of its own to link to. It reads who was picked from
     * the session, so it's reached the way it really is: tick members, press the button.
     *
     * @param array<string, int|string> $ids
     */
    private static function openTheEmailSelectedPage(Report $report, LusterSite $site, array $ids): void
    {
        $listing = $ids['listing'];

        $site->browser->get('/public/admin/members?listing_id=' . $listing . '&status=all');
        $page = $site->browser->post('/public/admin/members/' . $listing . '/bulk', [
            'bulk_action' => 'email_selected',
            'emails'      => [(string) $ids['member']],
        ]);

        $report->check(
            'Email Selected opens with the chosen member',
            $page->status === 200 && self::landedAt($site, $page) === '/public/admin/members/' . $listing . '/email-selected' && $page->contains((string) $ids['member']),
            $page->excerpt(),
        );
    }

    /** @return list<string> Every GET route, read from the same files Luster reads. */
    private static function adminRoutes(): array
    {
        $root  = LusterSite::repoRoot();
        $files = array_merge([$root . '/config/routes.php'], glob($root . '/src/Addons/*/*Addon.php') ?: []);

        $routes = [];
        foreach ($files as $file) {
            preg_match_all("#router->get\(\s*'(/admin[^']*)'#", (string) file_get_contents($file), $found);
            $routes = array_merge($routes, $found[1]);
        }

        return array_values(array_unique($routes));
    }

    /**
     * Puts real ids in a route. A wrong id now fails the check, so each kind of
     * record has to be looked up properly.
     *
     * @param array<string, int|string> $ids
     */
    private static function fillIn(string $route, array $ids): string
    {
        $id = match (true) {
            str_starts_with($route, '/admin/affiliates/')     => $ids['affiliate'],
            str_starts_with($route, '/admin/admin-users/')    => $ids['admin'],
            str_starts_with($route, '/admin/categories/')     => $ids['category'],
            str_starts_with($route, '/admin/joined/')         => $ids['joined'],
            str_starts_with($route, '/admin/adoptions/')      => $ids['adoption'],
            str_starts_with($route, '/admin/kim/')            => $ids['kim'],
            str_starts_with($route, '/admin/newsfeed/entry/') => $ids['newsfeed'],
            str_starts_with($route, '/admin/wishlist/')       => $ids['wishlist'],
            str_starts_with($route, '/admin/import/runs/')    => $ids['import_run'],
            default                                           => $ids['listing'],
        };

        $revision = match (true) {
            str_contains($route, '/global-templates/') => $ids['revision_global'],
            str_contains($route, '/collective/')       => $ids['revision_collective'],
            default                                    => $ids['revision_listing'],
        };

        return strtr($route, [
            '{id}'         => (string) $id,
            '{fid}'        => (string) $ids['listing'],
            '{lid}'        => (string) $ids['listing'],
            '{revisionId}' => (string) $revision,
            '{name}'       => (string) $ids['field'],
            '{source}'     => 'enthusiast',
            '{set}'        => 'enthusiast',
            '{token}'      => (string) $ids['reset_token'],
        ]);
    }

    /**
     * What a page needs on the end of its address before it shows anything real.
     * Without these it refuses politely, sometimes with HTTP 200.
     *
     * @param array<string, int|string> $ids
     * @return array<string, string>
     */
    private static function addressEndings(array $ids): array
    {
        $email = urlencode((string) $ids['member']);

        return [
            '/admin/members/{id}/edit'                                => "?email={$email}",
            '/admin/listings/{id}/template-revisions'                 => '?key=stats_template',
            '/admin/listings/global-templates/template-revisions'     => '?key=listing_default_stats_template',
            '/admin/collective/templates/template-revisions'          => '?key=owned_template',
            '/admin/listings/{id}/template-pack/copy-source'          => '?from=' . $ids['capitals_listing'],
            '/admin/listings/global-templates/template-pack/copy-source' => '?from=' . $ids['listing'],
            '/admin/embed-codes/preview'                              => '?key=members&lid=' . $ids['listing'],
            '/admin/link-checker/all-ids'                             => '?panel=affiliates',
            '/admin/kim/email-selected'                               => '?ids%5B%5D=' . $ids['kim'],
            '/admin/adoptions/email'                                  => '?ids%5B%5D=' . $ids['adoption'],
        ];
    }

    /**
     * Pages whose job is to send you to another address, so that's what gets checked.
     *
     * @param array<string, int|string> $ids
     * @return array<string, string>
     */
    private static function forwards(LusterSite $site, array $ids): array
    {
        $listing = $ids['listing'];

        return [
            '/admin/listings/{id}'                 => "/admin/listings/{$listing}/edit",
            '/admin/listings/{id}/email-templates' => "/admin/emails?tab=templates&listing={$listing}",
            '/admin/members/{id}'                  => "/admin/members?listing_id={$listing}&status=all",
            '/admin/affiliates'                    => '/admin/affiliates?tab=all',
            '/admin/affiliates/pending'            => '/admin/affiliates?tab=pending',
            '/admin/email-templates'               => '/admin/emails?tab=templates',
            '/admin/new-email-template'            => '/admin/emails?tab=custom',
            '/admin/sysinfo'                       => '/admin/settings#tab-sysinfo',
            '/admin/blacklist'                     => '/admin/settings?tab=spam-emails#panel-blacklist',
            '/admin/rate-limits'                   => '/admin/settings?tab=spam-rate-limits#panel-blacklist',
            '/admin/import/{source}/configure'     => '/admin/import/enthusiast/connect',
            '/admin/adoptions'                     => '/admin/adoptions?tab=all',
            '/admin/kim/{fid}/show'                => "/admin/kim?listing_id={$listing}",
            '/admin/adoptions/{lid}/email-all'     => '/admin/adoptions/email?' . http_build_query([
                'listing_id' => $listing,
                'statuses'   => 'approved,granted',
                '_return'    => $site->url . '/public/admin/adoptions?tab=listings',
            ]),
        ];
    }

    /**
     * Pages that only exist partway through something else. Opened cold, each should
     * send you back out, so that's what gets checked. The run prints a note for each
     * one, so nobody takes it for a page that was really exercised.
     *
     * @param array<string, int|string> $ids
     * @return array<string, array{0: string, 1: string}> Where it sends you, and why.
     */
    private static function needsAnEarlierStep(array $ids): array
    {
        $import  = 'needs an import in progress';
        $members = 'needs a member-list file uploaded first';
        $rescue  = 'needs a Fanatically template file uploaded first';
        $rescued = 'needs a Fanatically template import done first (opened for real in the import checks)';
        $cleanup = 'needs a preview made first (opened for real in the Clean Up Countries section)';

        return [
            '/admin/import/{source}/options'           => ['/admin/import/enthusiast/connect', $import],
            '/admin/import/{source}/preview'           => ['/admin/import/enthusiast/connect', $import],
            '/admin/import/{source}/result'            => ['/admin/import/enthusiast/connect', $import],
            '/admin/import/{source}/report'            => ['/admin/import', $import],
            '/admin/import/fanatically/templates/preview'  => ['/admin/import/fanatically/templates', $rescue],
            '/admin/import/fanatically/templates/download' => ['/admin/import/fanatically/templates', $rescue],
            '/admin/import/fanatically/templates/report'   => ['/admin/import/fanatically/templates', $rescued],
            '/admin/import/fanatically/templates/bundle'   => ['/admin/import/fanatically/templates', $rescued],
            '/admin/import-members/preview'            => ['/admin/import-members', $members],
            '/admin/import-members/result'             => ['/admin/import-members', $members],
            '/admin/members/countries/preview'         => ['/admin/members/countries', $cleanup],
            '/admin/members/countries/download'        => ['/admin/members/countries', $cleanup],
            '/admin/update/htaccess-new'               => ['/admin/update', 'only exists while an update is waiting'],
            '/admin/email-templates/password-switch'   => ['/admin/emails?tab=templates#password-emails', 'opened for real in the password reminder section'],
            '/admin/members/{id}/email-selected'       => ['/admin/members?listing_id=' . $ids['listing'] . '&status=all', 'opened for real just below, by ticking a member'],
        ];
    }

    /**
     * Only options each page really reads. One it doesn't know is ignored, and the
     * check would then open the same page twice and say it tested something.
     *
     * @param array<string, int|string> $ids
     * @return list<string>
     */
    private static function pagesWithOptions(array $ids): array
    {
        $listing = $ids['listing'];
        $email   = urlencode((string) $ids['member']);

        $urls = [
            "/admin/members?listing_id={$listing}",
            "/admin/members/add?listing_id={$listing}",
            "/admin/members/{$listing}/emailmember?email={$email}",
            '/admin/emails?tab=templates&listing=global',
            "/admin/emails?tab=templates&listing={$listing}",
            '/admin/emails?tab=templates&listing=collective',
            '/admin/activitylog?page=2',
            '/admin/errorlog?page=2',
            '/admin/affiliates?search=a',
            '/admin/joined?search=a',
            '/admin/codes?search=a',
            '/admin/listings?search=a&sort=title&dir=desc',
            '/admin/listings?tab=current',
            '/admin/link-checker/all-ids?panel=joined',
            "/admin/link-checker/all-ids?panel=members&listing_id={$listing}",
            "/admin/link-checker?listing_id={$listing}&search=a",
            "/admin/link-checker?listing_id={$listing}&status=ok&search=a",
            "/admin/newsfeed/{$listing}?search=a",
            "/admin/newsfeed/{$listing}?category=News&search=a",
            '/admin/newsfeed/collective?search=a',
            "/admin/statistics?listing_id={$listing}",
            '/admin/statistics?months=24',
            "/admin/statistics?listing_id={$listing}&months=all",
        ];

        $oneListing = "/admin/members?listing_id={$listing}";
        foreach (['id', 'name', 'email', 'country', 'status'] as $sort) {
            foreach (['asc', 'desc'] as $dir) {
                $urls[] = "{$oneListing}&status=all&sort={$sort}&dir={$dir}";
            }
        }
        foreach (['status=pending', 'status=approved', 'status=rejected', 'status=all&search=bulk', 'status=approved&page=2', 'status=approved&search=bulk&sort=country&dir=desc&page=2'] as $query) {
            $urls[] = "{$oneListing}&{$query}";
        }

        // With no listing chosen, the same page reads every listing's table at once.
        foreach (['status=all&search=bulk', 'status=pending', 'status=approved&sort=listing&dir=desc', 'status=all&sort=total', 'status=all&sort=pending', 'status=all&sort=rejected'] as $query) {
            $urls[] = "/admin/members?{$query}";
        }

        return $urls;
    }

    /**
     * Every embed that draws something. page-data.php draws nothing on purpose (it
     * only sets the page's variables): PageDataCheck opens it.
     *
     * @return list<string>
     */
    private static function embeds(): array
    {
        return array_values(array_filter(
            array_map(
                static fn(string $file): string => basename($file, '.php'),
                glob(LusterSite::repoRoot() . '/public/embed/*.php') ?: [],
            ),
            static fn(string $embed): bool => $embed !== 'page-data',
        ));
    }

    /**
     * Addresses and what each has to show. The second page proves paging really ran.
     * The Joined embed waits for a category before it lists anything.
     *
     * @param array<string, int|string> $ids
     * @return array<string, string>
     */
    private static function embedsWithOptions(array $ids): array
    {
        $members = '/embed-host.php?embed=members&listing=' . $ids['listing'];
        $joined  = '/embed-host.php?embed=joined&listing=' . $ids['listing'];

        return [
            $members . '&sort=name'         => 'Showing 1',
            $members . '&sort=added'        => 'Showing 1',
            $members . '&sort=country'      => 'Brazil (20)',
            $members . '&country=Japan'     => 'of 21 members',
            $members . '&sort=name&page=2'  => 'Showing 26',
            $members . '&sort=added&page=2' => 'Showing 26',
            $joined . '&cat=all'            => PageFixtures::JOINED_NAME,
            $joined . '&cat=' . PageFixtures::JOINED_CATEGORY => PageFixtures::JOINED_NAME,
        ];
    }
}
