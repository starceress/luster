<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\ListingLifecycleService;
use Luster\Import\FanaticallyCategorySlugs;
use Luster\Repositories\ImportRecordRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use RuntimeException;
use ZipArchive;

/**
 * The compatibility bridges on a real site, the way an owner uses them: the bridge
 * ZIP is downloaded from the site's own admin, unpacked into a folder of old
 * include pages, and those pages are opened over HTTP.
 *
 * The web server runs with output_buffering=0 for this section, like many hosts.
 * One page prints HTML first with no setup line (the forms must say why they can't
 * start), one has Luster's setup line at the top, and one buffers itself (what a
 * host with buffering on does). The server is put back the way it was afterwards.
 *
 * The Fanatically set (Phase 6, unit 6-1a):
 *   - two includes on one page each show their own listing;
 *   - a listing picked by hand, then one found from $fanatically_listing_id;
 *   - a number with no link is an error on Affiliates and Codes, never the
 *     collective's;
 *   - the stats values a page prints are emptied when the next include finds nothing;
 *   - a collective file looks nothing up.
 *
 * The Listing Admin, Enthusiast and CodeSort sets (unit 6-1b), the same way:
 *   - two includes on one page; Listing Admin's $fKey = 0 is the collective's codes;
 *   - Enthusiast's $listing as a number and as a member table name, and a listing
 *     picked by hand beating it;
 *   - CodeSort's donation form for a linked listing, and an error for one with no link;
 *   - one page with Fanatically, Listing Admin and Enthusiast includes on it.
 *
 * Listing Admin's collective files (unit 6-2a), on pages copied from Listing
 * Admin's own samplecollective/ and samplefl/ pages:
 *   - kim.php's sign-up count, kim-list.php's overview, its ?sort= and ?id=
 *     links, and kim-join.php's form, with no listing on any of them;
 *   - updates.php's $fKey = 0 is the collective's own news;
 *   - upcoming.php's $status = 'upcoming';
 *   - real-stats sets the same counts the collective stats embed works out, and
 *     draws nothing, and leaves the page's check-for-due-emails script and
 *     "Powered by Luster" line for the include after it;
 *   - index.php (collective stats and random) and delete.php draw without errors.
 *
 * Listing Admin's show-form.php (unit 6-2b), on pages copied from the same samples:
 *   - site.php's two includes: the affiliates list with no apply form of its own,
 *     then Luster's contact form, then its application form; the collective's
 *     affiliates.php and contact.php the same way;
 *   - $fClose = 'y' (the closed line), $turnCon = 0 and $turnAff = 0;
 *   - applications closed in Luster, for a listing and the collective: no
 *     application form, whatever $turnAff says;
 *   - a template with the apply tokens: the list keeps only the apply link, and
 *     a show-affiliates include after it still has its form.
 *
 * Pages that went through Fanatically (unit 6-8b, checkThroughFanatically()): the
 * Listing Admin, Enthusiast and CodeSort ZIPs downloaded with ?via=, the same
 * number on an in-place and a chained page, Fanatically's own number when there's
 * no old one, CodeSort's two scripts, a refused Source ID, and the Fanatically
 * Bridge page the Migration & Bridges tile opens.
 *
 * The audit's last acceptance rows (unit 6-9, checkAcceptance()): stats, members,
 * rules and join on one page, included by bare file name and by absolute path, with
 * unrelated address parameters; a pending member kept private; the Rules add-on
 * switched off; a Closed listing; and the delete page's sign-in and removal.
 */
final class CompatBridgesCheck
{
    private const ERROR_LINE = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';

    /** The line Listing Admin's show-form.php shows for $fClose = 'y'. */
    private const FORMS_CLOSED = '<p class="fl-empty fl-forms-closed">The contact and affiliation forms are currently closed.</p>';

    /** What only the affiliates list's own apply toggle has in it. */
    private const APPLY_TOGGLE = 'fl-affiliate-apply-toggle';

    private const SOURCE = 'fanatically:bridge-check';

    /** Each set's bridge ZIP, and the folder of old pages it's unpacked into. */
    private const FOLDERS = [
        'fanatically'   => 'old-fanatically',
        'listing-admin' => 'old-listing-admin',
        'enthusiast'    => 'old-enthusiast',
        'codesort'      => 'old-codesort',
    ];

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Compatibility bridges');

        $cats = (int) $ids['listing'];
        $dogs = self::addListing($report, $site);
        // For Fanatically's owned page and its status views (unit 6-4a).
        $birds = self::addListing($report, $site, 'Birds', 'upcoming');
        if ($dogs === null || $birds === null) {
            return;
        }

        $site->pdo()->prepare(
            'INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?), (?, ?, ?), (?, ?, ?)'
        )->execute([
            $cats, self::SOURCE, '7', $dogs, self::SOURCE, '8',
            $cats, 'listing-admin', '3', $dogs, 'listing-admin', '4',
            $dogs, 'codesort', '5',
        ]);

        // Unit 6-4b: a category the Fanatically import brought in, with Dogs in it and a
        // joined listing in it (and one outside it), and the links Fanatically's pages
        // used for it: its number, 5, and its slug.
        $site->pdo()->exec("INSERT INTO lstr_categories (name, slug, source) VALUES ('Bridge Pets', 'bridge-pets', 'custom')");
        $pets = (int) $site->pdo()->lastInsertId();
        $site->pdo()->prepare('INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (?, ?)')->execute([$dogs, $pets]);
        $site->pdo()->prepare("INSERT INTO lstr_categories (name, slug, source, parent_id) VALUES ('Bridge Puppies', 'bridge-puppies', 'custom', ?)")->execute([$pets]);
        $puppies = (int) $site->pdo()->lastInsertId();
        $joined = $site->pdo()->prepare("INSERT INTO lstr_joined (name, url, category, category_id, date_joined, status, active) VALUES (?, ?, ?, ?, '2024-05-05', 'approved', 1)");
        $joined->execute(['Bridge Joined Pet', 'https://example.com/joined-pet/', 'Bridge Pets', $pets]);
        $joined->execute(['Bridge Joined Puppy', 'https://example.com/joined-puppy/', 'Bridge Puppies', $puppies]);
        $joined->execute(['Bridge Joined Other', 'https://example.com/joined-other/', '', null]);
        $records = new ImportRecordRepo($site->pdo());
        $records->save(self::SOURCE, ImportRecordRepo::CATEGORY, '5', '', $pets);
        $records->save(self::SOURCE, ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('bridge-pets'), '', $pets);

        // Unit 6-4c: Fanatically's "latest" boxes, numbered so that Fanatically's order and
        // Luster's own disagree. Birds (upcoming) was imported last, as Fanatically listing
        // 10, and Cats was 9 as well as 7 (an import that put two Fanatically listings into
        // one); Luster's own order would show Dogs, opened last. The joined listings above
        // were Fanatically's 9 (Pet), 4 (Puppy) and 3 (Other); Luster's own order would
        // show Other, added last on the same day.
        $site->pdo()->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?), (?, ?, ?)')
            ->execute([$birds, self::SOURCE, '10', $cats, self::SOURCE, '9']);
        foreach (['Bridge Joined Pet' => '9', 'Bridge Joined Puppy' => '4', 'Bridge Joined Other' => '3'] as $name => $number) {
            $records->save(self::SOURCE, ImportRecordRepo::JOINED, $number, '', (int) $site->value('SELECT id FROM lstr_joined WHERE name = ?', [$name]));
        }

        // For Listing Admin's KIM and news pages: two approved sign-ups for Cats, a
        // pending one for Dogs, and one news post each for the collective and Cats.
        $kim = $site->pdo()->prepare('INSERT INTO lstr_kim_members (fanlisting_id, name, email, password, pending) VALUES (?, ?, ?, ?, ?)');
        $kim->execute([$cats, 'Bridge Kim One', 'bridge-kim-1@example.com', 'not-a-real-hash', 0]);
        $kim->execute([$cats, 'Bridge Kim Two', 'bridge-kim-2@example.com', 'not-a-real-hash', 0]);
        $kim->execute([$dogs, 'Bridge Kim Waiting', 'bridge-kim-3@example.com', 'not-a-real-hash', 1]);
        $news = $site->pdo()->prepare('INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (?, ?, ?, ?)');
        $news->execute([null, 'Bridge collective news', 'For everyone.', '2024-06-01 12:00:00']);
        $news->execute([$cats, 'Bridge listing news', 'For Cats.', '2024-06-02 12:00:00']);

        $folders = [];
        foreach (self::FOLDERS as $set => $name) {
            $folder = self::unpack($report, $site, $set, $name);
            if ($folder === null) {
                return;
            }
            $folders[$set] = $folder;
        }
        self::writeFanaticallyPages($site, $folders['fanatically'], $dogs);
        self::writeOtherPages($site, $folders, $cats, $dogs);

        $site->stopWebServer();
        $site->startWebServer(['output_buffering=0']);
        try {
            self::checkFanatically($report, $site);
            self::checkOthers($report, $site);
            self::checkThroughFanatically($report, $site, $cats, $dogs);
            self::checkEnthusiastLinks($report, $site, $folders['enthusiast'], $cats, $dogs, $birds);
            self::checkAcceptance($report, $site, $folders['fanatically'], $dogs);
        } finally {
            $site->stopWebServer();
            $site->startWebServer();
        }

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    private static function checkOthers(Report $report, LusterSite $site): void
    {
        $get = static fn(string $page): Page => $site->browser->get('/' . $page);

        $page = $get('old-listing-admin/two-listings.php');
        $report->check(
            'Listing Admin: two stats includes on one page show their own listing each',
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('old-listing-admin/codes.php');
        $report->check(
            "Listing Admin: \$fKey = 0 shows the collective's codes, and a number with no link is an error",
            $page->contains('fl-embed--codes')
                && substr_count($page->body, self::ERROR_LINE) === 1
                && $page->contains('Listing Admin listing 99 has no link in Luster')
                && $page->contains('[PAGE-END]'),
            $page->excerpt(600),
        );

        $page = $get('old-enthusiast/two-listings.php');
        $report->check(
            "Enthusiast: \$listing as a number, then as a member table name, each finds its listing",
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('old-enthusiast/by-hand.php');
        $report->check(
            "Enthusiast: a listing picked by hand beats the page's \$listing",
            $page->contains('[FIRST=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('old-codesort/codes.php');
        $report->check(
            'CodeSort: the donation form shows for a linked listing, and a number with no link is an error',
            $page->contains('fl-embed--codes-submit')
                && substr_count($page->body, self::ERROR_LINE) === 1
                && $page->contains('CodeSort listing 6 has no link in Luster')
                && $page->contains('[PAGE-END]'),
            $page->excerpt(600),
        );

        $page = $get('old-fanatically/mixed.php');
        $report->check(
            'Fanatically, Listing Admin and Enthusiast includes on one page each find their own listing',
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]') && $page->contains('[THIRD=Cats]'),
            $page->excerpt(600),
        );

        foreach (['listing-admin' => 'Listing Admin', 'enthusiast' => 'Enthusiast'] as $set => $name) {
            $page = $get(self::FOLDERS[$set] . '/setup-line.php');
            $report->check(
                "{$name}: with buffering off and the setup line at the top, the join form shows",
                $page->contains('_luster_embed_form') && !$page->contains('sent some of its HTML'),
                $page->excerpt(600),
            );
        }

        self::checkListingAdminCollectivePages($report, $site);
        self::checkListingAdminFormPages($report, $site);
        self::checkEnthusiastPages($report, $site);
    }

    /**
     * Enthusiast's members page and its other files (unit 6-3), on pages shaped like
     * Enthusiast's own samplefl/list.php and install.txt snippets.
     */
    private static function checkEnthusiastPages(Report $report, LusterSite $site): void
    {
        $get   = static fn(string $page): Page => $site->browser->get('/old-enthusiast/' . $page);
        $lists = static fn(Page $page): int => substr_count($page->body, '<div class="fl-embed fl-embed--members">');
        $clean = static fn(Page $page): bool => !$page->contains(self::ERROR_LINE) && !$page->contains('sent some of its HTML');

        foreach ([
            'list.php'            => "Enthusiast's sample list.php (show_sort.php, then show_members.php)",
            'list-sort-field.php' => 'the install notes\' snippet with $show_sort_field between the two',
        ] as $file => $name) {
            $page = $get($file);
            $report->check(
                "Enthusiast: {$name} shows one member list, not two",
                $lists($page) === 1 && $page->contains('show_sort.php above already shows this member list') && $clean($page),
                $page->excerpt(600),
            );
        }

        $page   = $get('list-twice.php');
        $second = strpos($page->body, '[SECOND]');
        $report->check(
            'Enthusiast: a second show_members.php after the pair shows a second list',
            $lists($page) === 2 && $second !== false && $second < (int) strrpos($page->body, 'fl-embed--members') && $clean($page),
            $page->excerpt(600),
        );

        $page = $get('list-options.php');
        $report->check(
            'Enthusiast: show_members.php with other Luster settings than show_sort.php shows its own list',
            $lists($page) === 2 && !$page->contains('show_sort.php above already') && $clean($page),
            $page->excerpt(600),
        );

        $page = $get('countries.php');
        $report->check(
            'Enthusiast: a page with only show_sort.php shows the member list with its sort links',
            $lists($page) === 1 && $page->contains('fl-member-sort') && $clean($page),
            $page->excerpt(600),
        );

        $page = $get('delete.php');
        $report->check(
            "Enthusiast: show_delete.php shows Luster's update form, which does the removing",
            $page->contains('fl-embed--update') && $page->contains('_luster_embed_form') && $clean($page),
            $page->excerpt(600),
        );

        $page = $get('codes.php');
        $report->check(
            "Enthusiast: show_codes.php (Fanatically's) shows the listing's codes and the donation form",
            $page->contains('bridge-dogs-codes') && substr_count($page->body, 'fl-embed--codes-submit') === 1 && $clean($page),
            $page->excerpt(600),
        );

        $page = $get('credits.php');
        $report->check(
            "Enthusiast: show_credits.php only leaves a comment, and Luster's own credit line is there once",
            preg_match('/\[CREDITS\]<!-- Luster compat: show_credits\.php [^\n]*? -->\[END\]/', $page->body) === 1
                && substr_count($page->body, 'class="fl-powered-by"') === 1
                && $page->contains('fl-embed--join') && $clean($page),
            $page->excerpt(600),
        );
    }

    /**
     * Listing Admin's show-form.php (unit 6-2b): Luster's affiliates list, contact form
     * and application form, on pages copied from Listing Admin's own samples.
     */
    private static function checkListingAdminFormPages(Report $report, LusterSite $site): void
    {
        $get     = static fn(string $page): Page => $site->browser->get('/old-listing-admin/' . $page);
        $cats    = (int) $site->value("SELECT listing_id FROM lstr_listing_external_refs WHERE source = 'listing-admin' AND external_id = '3'");
        $contact = 'value="contact:' . $cats . '"';
        $apply   = 'value="affiliate_apply:' . $cats . '"';
        $list    = 'fl-embed--affiliates';
        $clean   = static fn(Page $page): bool => $page->status === 200 && !$page->contains(self::ERROR_LINE) && !$page->contains('sent some of its HTML');

        $page = $get('site.php');
        $report->check(
            "Listing Admin: site.php's two show-form includes show the affiliates with no apply form, then Luster's contact form, then its application form",
            $clean($page)
                && substr_count($page->body, $list) === 1 && !$page->contains(self::APPLY_TOGGLE)
                && substr_count($page->body, $contact) === 1 && substr_count($page->body, $apply) === 1
                && strpos($page->body, $list) < strpos($page->body, $contact) && strpos($page->body, $contact) < strpos($page->body, $apply)
                && substr_count($page->body, 'class="fl-powered-by"') === 1
                && !$page->contains('fl-forms-closed'),
            $page->excerpt(800),
        );

        $listPage  = $get('affiliates.php');
        $formsPage = $get('contact.php');
        $report->check(
            "Listing Admin: the collective's affiliates.php is only the list, and contact.php is the collective contact form, then the collective application form",
            $clean($listPage) && $clean($formsPage)
                && $listPage->contains($list) && !$listPage->contains('_luster_embed_form') && !$listPage->contains(self::APPLY_TOGGLE)
                && !$formsPage->contains($list) && $formsPage->contains('value="contact_collective"') && $formsPage->contains('value="affiliate_apply:0"')
                && strpos($formsPage->body, 'value="contact_collective"') < strpos($formsPage->body, 'value="affiliate_apply:0"'),
            $formsPage->excerpt(600) . "\n---\n" . $listPage->excerpt(400),
        );

        $page = $get('form-closed.php');
        $report->check(
            "Listing Admin: \$fClose = 'y' shows the affiliates and the closed line, and no form",
            $clean($page) && $page->contains($list) && $page->contains(self::FORMS_CLOSED) && !$page->contains('_luster_embed_form'),
            $page->excerpt(600),
        );

        $page = $get('form-switches.php');
        [$first, $second] = explode('[NEXT]', $page->body, 2) + ['', ''];
        $report->check(
            'Listing Admin: $turnCon = 0 leaves the contact form out, and $turnAff = 0 the application form',
            $clean($page)
                && str_contains($first, $list) && !str_contains($first, $contact) && str_contains($first, $apply)
                && !str_contains($second, $list) && str_contains($second, $contact) && !str_contains($second, $apply),
            $page->excerpt(800),
        );

        // Applications closed in Luster, for Cats and for the collective: $turnAff = 1
        // never opens them again.
        $pdo           = $site->pdo();
        $wasListing    = $site->value('SELECT affiliate_apply_enabled FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$cats]);
        $wasCollective = $site->value("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'collective_affiliate_apply_enabled'");
        $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, affiliate_apply_enabled) VALUES (?, 0) ON DUPLICATE KEY UPDATE affiliate_apply_enabled = 0')
            ->execute([$cats]);
        self::putSiteSetting($site, 'collective_affiliate_apply_enabled', '0');
        try {
            $listingPage    = $get('site.php');
            $collectivePage = $get('contact.php');
        } finally {
            if ($wasListing === false) {
                $pdo->prepare('DELETE FROM lstr_fanlisting_settings WHERE fanlisting_id = ?')->execute([$cats]);
            } else {
                $pdo->prepare('UPDATE lstr_fanlisting_settings SET affiliate_apply_enabled = ? WHERE fanlisting_id = ?')->execute([$wasListing, $cats]);
            }
            self::putSiteSetting($site, 'collective_affiliate_apply_enabled', $wasCollective === false ? null : (string) $wasCollective);
        }
        $report->check(
            "Listing Admin: with applications closed in Luster, show-form leaves the application form out, for a listing and for the collective",
            $clean($listingPage) && $clean($collectivePage)
                && $listingPage->contains($contact) && !$listingPage->contains('affiliate_apply:') && !$listingPage->contains('not open')
                && $collectivePage->contains('value="contact_collective"') && !$collectivePage->contains('affiliate_apply:') && !$collectivePage->contains('not open'),
            $listingPage->excerpt(600) . "\n---\n" . $collectivePage->excerpt(400),
        );

        // Cats's own affiliates template with every apply token: show-form's list leaves
        // the toggle and form out but keeps the link, and the show-affiliates include
        // after it still draws its own.
        $template = '<div class="bridge-tpl">[{affiliate_apply_toggle}][{affiliate_apply_form}]<a class="bridge-apply" href="{affiliate_apply_url}">Apply</a></div>';
        $wasTpl   = $site->value('SELECT affiliates_section_template FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$cats]);
        $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, affiliates_section_template) VALUES (?, ?) ON DUPLICATE KEY UPDATE affiliates_section_template = ?')
            ->execute([$cats, $template, $template]);
        try {
            $page = $get('form-template.php');
        } finally {
            if ($wasTpl === false) {
                $pdo->prepare('DELETE FROM lstr_fanlisting_settings WHERE fanlisting_id = ?')->execute([$cats]);
            } else {
                $pdo->prepare('UPDATE lstr_fanlisting_settings SET affiliates_section_template = ? WHERE fanlisting_id = ?')->execute([$wasTpl, $cats]);
            }
        }
        [$first, $second] = explode('[NEXT]', $page->body, 2) + ['', ''];
        $report->check(
            "Listing Admin: with a template that has the apply tokens, show-form's list keeps only the apply link, and a show-affiliates include after it still has its form",
            $clean($page)
                && str_contains($first, '<div class="bridge-tpl">[][]') && preg_match('#<a class="bridge-apply" href="https?://[^"]+">Apply</a>#', $first) === 1
                && !str_contains($first, 'affiliate_apply:')
                && str_contains($second, '<div class="bridge-tpl">[<') && str_contains($second, self::APPLY_TOGGLE) && str_contains($second, $apply),
            $page->excerpt(1000),
        );
    }

    /** Saves a site setting, or with null removes it. */
    private static function putSiteSetting(LusterSite $site, string $key, ?string $value): void
    {
        $site->pdo()->prepare('DELETE FROM lstr_site_settings WHERE setting_key = ?')->execute([$key]);
        if ($value !== null) {
            $site->pdo()->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
        }
    }

    /** Listing Admin's collective pages, copied from its own samples (unit 6-2a). */
    private static function checkListingAdminCollectivePages(Report $report, LusterSite $site): void
    {
        $get  = static fn(string $page): Page => $site->browser->get('/old-listing-admin/' . $page);
        $cats = (int) $site->value("SELECT fanlisting_id FROM lstr_kim_members WHERE email = 'bridge-kim-1@example.com'");
        $dogs = (int) $site->value("SELECT fanlisting_id FROM lstr_kim_members WHERE email = 'bridge-kim-3@example.com'");

        $approved = (int) $site->value('SELECT COUNT(*) FROM lstr_kim_members WHERE pending = 0');
        $page     = $get('kim.php');
        $report->check(
            'Listing Admin: kim.php counts the approved KIM sign-ups, with no listing on the page',
            $page->contains('<p class="fl-kim-stats">' . $approved . ' approved sign-up' . ($approved === 1 ? '' : 's') . '</p>')
                && !$page->contains(self::ERROR_LINE),
            $page->excerpt(600),
        );

        $overview = $get('kim-list.php?theme=dark');
        $sorted   = $get('kim-list.php?sort=3');
        $byId     = $get('kim-list.php?kim_id=' . $cats);
        $other    = $get('kim-list.php?kim_id=' . $dogs);
        $ownId    = $get('kim-list.php?id=' . $cats);
        $unlinked = $get('kim-list.php?sort=99');
        $report->check(
            "Listing Admin: kim-list.php is the overview, and ?sort= (Listing Admin's links) or ?kim_id= (Luster's, unit 6-6) shows one listing's sign-ups; the page's own ?id= doesn't",
            $overview->contains('fl-embed--kim-list') && !$overview->contains('Bridge Kim One')
                && $overview->contains('href="/old-listing-admin/kim-list.php?theme=dark&amp;kim_id=' . $cats . '"')
                && $sorted->contains('Bridge Kim One') && $sorted->contains('Bridge Kim Two')
                && $byId->contains('Bridge Kim One')
                && $other->contains('fl-embed--kim-list') && !$other->contains('Bridge Kim One') && !$other->contains('Bridge Kim Waiting')
                && !$ownId->contains('Bridge Kim One')
                && $unlinked->contains(self::ERROR_LINE) && $unlinked->contains('Listing Admin listing 99 has no link in Luster'),
            $sorted->excerpt(600) . "\n---\n" . $overview->excerpt(400) . "\n---\n" . $unlinked->excerpt(400),
        );

        // Unit 6-6: the KIM menu's View List (it was a "Back to KIM List" link) on a
        // ?sort= page goes back to the overview, with the page's own parameters.
        $sortedDark = $get('kim-list.php?sort=3&theme=dark');
        $back       = '/old-listing-admin/kim-list.php?theme=dark';
        $backPage   = $site->browser->get($back);
        $report->check(
            'Listing Admin: the KIM menu\'s View List on a ?sort= page goes back to the overview, keeping the page\'s own parameters',
            $sortedDark->contains('Bridge Kim One') && $sortedDark->contains('href="' . $back . '"><strong>View List</strong></a>')
                && $backPage->contains('fl-embed--kim-list') && !$backPage->contains('Bridge Kim One'),
            $sortedDark->excerpt(400) . "\n---\n" . $backPage->excerpt(400),
        );

        $page = $get('kim-join.php');
        $report->check(
            'Listing Admin: kim-join.php shows the KIM sign-up form, with no listing on the page, under the KIM menu',
            $page->contains('fl-embed--kim-signup') && $page->contains('_luster_embed_form') && !$page->contains(self::ERROR_LINE)
                && substr_count($page->body, 'class="fl-kim-nav"') === 1 && $page->contains('<strong aria-current="page">Join KIM</strong>'),
            $page->excerpt(600),
        );

        $collective = $get('updates.php');
        $listing    = $get('listing-updates.php');
        $report->check(
            "Listing Admin: updates.php's \$fKey = 0 is the collective's own news, and \$fKey = 3 is that listing's",
            $collective->contains('Bridge collective news') && !$collective->contains('Bridge listing news') && !$collective->contains(self::ERROR_LINE)
                && $listing->contains('Bridge listing news') && !$listing->contains('Bridge collective news'),
            $collective->excerpt(600) . "\n---\n" . $listing->excerpt(400),
        );

        $upcoming = $get('upcoming.php');
        $current  = $get('current.php');
        $report->check(
            "Listing Admin: upcoming.php's \$status = 'upcoming' leaves out the current listings",
            $upcoming->contains('fl-embed--owned') && !$upcoming->contains('Bridge Check Dogs') && $current->contains('Bridge Check Dogs'),
            $upcoming->excerpt(600),
        );

        $page = $get('real-stats.php');
        $report->check(
            "Listing Admin: real-stats sets the collective's counts under Listing Admin's names, and draws nothing",
            $page->contains('[A][B]') && $page->contains('[MATCH]'),
            $page->excerpt(800),
        );

        // With the check for due emails due, the page's one script and its one
        // "Powered by Luster" line still come, with c-stats: real-stats throws its
        // embed's HTML away and mustn't take either along.
        $saved = $site->value("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'scheduled_checks_next_due'");
        $site->pdo()->exec("DELETE FROM lstr_site_settings WHERE setting_key = 'scheduled_checks_next_due'");
        try {
            $page = $get('stats-script.php');
        } finally {
            if ($saved !== false) {
                $site->pdo()->prepare("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('scheduled_checks_next_due', ?)")
                    ->execute([$saved]);
            }
        }
        $report->check(
            'Listing Admin: real-stats leaves the check-for-due-emails script and the "Powered by Luster" line for the include after it',
            substr_count($page->body, 'luster-checks.js') === 1 && substr_count($page->body, 'class="fl-powered-by"') === 1
                && !$page->contains(self::ERROR_LINE),
            $page->excerpt(800),
        );

        foreach (['index.php' => 'index.php (collective stats and random)', 'delete.php' => 'delete.php'] as $file => $name) {
            $page = $get($file);
            $report->check(
                "Listing Admin: {$name} draws without an error",
                $page->status === 200 && !$page->contains(self::ERROR_LINE) && !$page->contains('sent some of its HTML')
                    && ($file !== 'delete.php' || ($page->contains('fl-embed--update') && $page->contains('_luster_embed_form'))),
                $page->excerpt(600),
            );
        }
    }

    /**
     * The old Listing Admin, Enthusiast and CodeSort pages, and one page that mixes
     * includes from three folders.
     *
     * @param array<string, string> $folders
     */
    private static function writeOtherPages(LusterSite $site, array $folders, int $cats, int $dogs): void
    {
        $dogsTable = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$dogs]);

        // Dogs is this check's own listing, so its codes template can stay changed. Without
        // {codes_submit_toggle} the codes embed only adds the donation form when the page
        // asks for it ($luster_append_submit), which is what Enthusiast's show_codes.php does.
        $codesTemplate = '<p class="bridge-dogs-codes">Dogs codes</p>{if_codes}<ul>{each_code}<li>{code_name}</li>{/each_code}</ul>{/if_codes}';
        if ($site->value('SELECT COUNT(*) FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$dogs]) > 0) {
            $site->pdo()->prepare('UPDATE lstr_fanlisting_settings SET codes_template = ? WHERE fanlisting_id = ?')->execute([$codesTemplate, $dogs]);
        } else {
            $site->pdo()->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, codes_template) VALUES (?, ?)')->execute([$dogs, $codesTemplate]);
        }
        $title     = "echo '[%s=' . \$luster_listing_title . ']';\n";
        $join      = static fn(string $setLine, string $file): string => self::setupLine($site) . "<!doctype html><title>An old page</title>\n"
            . "<?php {$setLine} require __DIR__ . '/{$file}'; ?>\n";

        // Listing Admin's pages find their include files through STPATH, which its
        // jac.inc.php defines as the folder the files are in.
        $la = static fn(string $lines): string => "<?php\ndefine('STPATH', __DIR__ . '/');\n" . $lines;

        // Enthusiast's pages find them through ENTH_PATH, and get $listing, both from the
        // listing's config.php. These have the setup line at the top, as the guide says.
        $enth = static fn(string $lines): string => self::setupLine($site) . "<h1>Listed Fans</h1>\n<?php\n"
            . "define('ENTH_PATH', __DIR__ . '/');\n\$listing = {$cats};\n" . $lines;

        $pages = [
            'listing-admin' => [
                'two-listings.php' => "<?php\n"
                    . "\$fKey = 3;\nrequire __DIR__ . '/show-stats.php';\n" . sprintf($title, 'FIRST')
                    . "\$fKey = 4;\nrequire __DIR__ . '/show-stats.php';\n" . sprintf($title, 'SECOND'),
                'codes.php' => "<?php ob_start();\n"
                    . "\$fKey = 0;\nrequire __DIR__ . '/show-codes.php';\n"
                    . "\$fKey = 99;\nrequire __DIR__ . '/show-codes.php';\necho '[PAGE-END]';\n",
                'setup-line.php' => $join('$fKey = 3;', 'show-join.php'),
                // Copied from Listing Admin's samplecollective/ and samplefl/ pages. The ones
                // with a form have Luster's setup line at the top, as the guide says.
                'kim.php' => $la("require(STPATH . \"show-kim-stats.php\");\n?>\n<ol><li><a href=\"kim-list.php\">List</a></li></ol>\n"),
                'kim-list.php' => self::setupLine($site) . $la("require(STPATH . \"show-kim-members.php\");\n"),
                'kim-join.php' => self::setupLine($site) . "<h3>Join</h3>\n" . $la("require(STPATH . \"show-kim-join.php\");\n"),
                'updates.php' => $la("\$fKey = 0;\n\$pagination = 3;\n\$show_all = 'y';\nrequire(STPATH . \"show-updates.php\");\n"),
                'listing-updates.php' => $la("\$fKey = 3;\nrequire(STPATH . \"show-updates.php\");\n"),
                'upcoming.php' => $la("\$list = 'n';\n\$status = 'upcoming';\nrequire(STPATH . \"show-owned.php\");\n"),
                'current.php' => $la("\$list = 'n';\n\$status = 'current';\nrequire(STPATH . \"show-owned.php\");\n"),
                'index.php' => "<h3>Welcome!</h3>\n" . $la(
                    "require(STPATH . \"show-c-stats.php\");\n"
                    . "\$show_joined = 'y';\n\$show_joined_number = 1;\n\$show_joined_rotate = 'y';\n"
                    . "\$show_owned = 'y';\n\$show_owned_number = 1;\n\$show_owned_rotate = 'y';\n"
                    . "require(STPATH . \"show-random.php\");\n"
                ),
                'delete.php' => self::setupLine($site) . "<h3>Delete</h3>\n" . $la("\$fKey = 3;\nrequire(STPATH . \"show-delete.php\");\n"),
                // show-form.php (unit 6-2b). samplefl's site.php has the list and the forms as
                // two includes on one page; samplecollective's affiliates.php and contact.php
                // are the collective's.
                'site.php' => self::setupLine($site) . "<h4>Affiliate</h4>\n" . $la(
                    "\$fKey = 3;\n\$fWhich = 'list';\nrequire(STPATH . \"show-form.php\");\n"
                    . "?>\n<h4>Contact</h4>\n<?php\n"
                    . "\$fKey = 3;\n\$fClose = 'n';\n\$fWhich = 'form';\n\$turnAff = 1;\n\$turnCon = 1;\nrequire(STPATH . \"show-form.php\");\n"
                ),
                'affiliates.php' => self::setupLine($site) . $la("\$fKey = 0;\n\$fClose = 'n';\n\$fWhich = 'list';\nrequire(STPATH . \"show-form.php\");\n"),
                'contact.php' => self::setupLine($site) . $la(
                    "\$fKey = 0;\n\$fClose = 'n';\n\$fWhich = 'form';\n\$turnAff = 1;\n\$turnCon = 1;\nrequire(STPATH . \"show-form.php\");\n"
                ),
                'form-closed.php' => self::setupLine($site) . $la("\$fKey = 3;\n\$fClose = 'y';\nrequire(STPATH . \"show-form.php\");\n"),
                'form-switches.php' => self::setupLine($site) . $la(
                    "\$fKey = 3;\n\$turnCon = 0;\nrequire(STPATH . \"show-form.php\");\necho '[NEXT]';\n"
                    . "\$turnCon = 1;\n\$turnAff = 0;\n\$fWhich = 'form';\nrequire(STPATH . \"show-form.php\");\n"
                ),
                'form-template.php' => self::setupLine($site) . $la(
                    "\$fKey = 3;\n\$fWhich = 'list';\nrequire(STPATH . \"show-form.php\");\necho '[NEXT]';\nrequire(STPATH . \"show-affiliates.php\");\n"
                ),
                'stats-script.php' => $la("require(STPATH . \"show-real-stats.php\");\nrequire(STPATH . \"show-c-stats.php\");\n"),
                // real-stats next to the counts Luster's own collective stats hand back
                // (through the Enthusiast file, which keeps Luster's names).
                'real-stats.php' => $la(
                    "echo '[A]';\nrequire(STPATH . \"show-real-stats.php\");\necho '[B]';\n"
                    . "\$la = compact('current', 'upcoming', 'pending', 'listings', 'approved', 'unapproved', 'members', 'affiliates', 'affiliates_collective', 'joined', 'categories', 'newest');\n"
                    . "ob_start();\nrequire __DIR__ . '/../old-enthusiast/show_collective_stats.php';\nob_end_clean();\n"
                    . "\$same = \$la['current'] === \$luster_owned_active && \$la['upcoming'] === \$luster_owned_upcoming\n"
                    . "    && \$la['pending'] === \$luster_owned_pending && \$la['listings'] === \$luster_owned_active + \$luster_owned_upcoming + \$luster_owned_pending\n"
                    . "    && \$la['approved'] === \$luster_members_approved && \$la['unapproved'] === \$luster_members_pending\n"
                    . "    && \$la['members'] === \$luster_members_approved + \$luster_members_pending\n"
                    . "    && \$la['affiliates'] === \$luster_affiliates_total && \$la['affiliates_collective'] === \$luster_affiliates_sitewide\n"
                    . "    && \$la['joined'] === \$luster_joined && \$la['categories'] === count(\$luster_categories)\n"
                    . "    && \$la['current'] >= 2\n"
                    . "    && str_contains(\$la['newest'], '>' . htmlspecialchars(\$luster_owned_newest[0]->subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' &#187;</a>');\n"
                    . "echo \$same ? '[MATCH]' : '[MISMATCH ' . json_encode(\$la) . ']';\n"
                ),
            ],
            'enthusiast' => [
                'two-listings.php' => "<?php\n"
                    . "\$listing = {$cats};\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'FIRST')
                    . '$listing = ' . var_export($dogsTable, true) . ";\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'SECOND'),
                'by-hand.php' => "<?php\n"
                    . "\$listing = {$cats};\n\$luster_listing_id = {$dogs};\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'FIRST'),
                'setup-line.php' => $join("\$listing = {$cats};", 'show_join.php'),
                // Unit 6-3. Enthusiast's samplefl/list.php and install.txt's two members
                // snippets: show_sort.php, then show_members.php (one list, not two).
                'list.php' => $enth("//\$hide_members_until_final = true;\ninclude ENTH_PATH . 'show_sort.php';\ninclude ENTH_PATH . 'show_members.php';\n"),
                'list-sort-field.php' => $enth(
                    "include ENTH_PATH . 'show_sort.php';\n\$show_sort_field = true;\ninclude ENTH_PATH . 'show_members.php';\n"
                ),
                // A second show_members.php after the pair, and Luster settings changed between
                // the two, are lists the page asked for.
                'list-twice.php' => $enth(
                    "include ENTH_PATH . 'show_sort.php';\ninclude ENTH_PATH . 'show_members.php';\n"
                    . "echo '[SECOND]';\ninclude ENTH_PATH . 'show_members.php';\n"
                ),
                'list-options.php' => $enth(
                    "include ENTH_PATH . 'show_sort.php';\n\$luster_per_page = 1;\ninclude ENTH_PATH . 'show_members.php';\n"
                ),
                // A sort-only page (like a "fans by country" page) still shows the list.
                'countries.php' => $enth("include ENTH_PATH . 'show_sort.php';\n"),
                'delete.php' => $enth("include ENTH_PATH . 'show_delete.php';\n"),
                // Fanatically's addition to Enthusiast folders. Dogs' codes template has no
                // donation toggle, so the form under the codes is the one the bridge asks for.
                'codes.php' => $enth("\$listing = {$dogs};\ninclude ENTH_PATH . 'show_codes.php';\n"),
                'credits.php' => $enth("include ENTH_PATH . 'show_join.php';\necho '[CREDITS]';\ninclude ENTH_PATH . 'show_credits.php';\necho '[END]';\n"),
            ],
            'codesort' => [
                'codes.php' => "<?php ob_start();\n"
                    . "\$listing = 5;\nrequire __DIR__ . '/show-donate.php';\n"
                    . "\$listing = 6;\nrequire __DIR__ . '/show-codes.php';\necho '[PAGE-END]';\n",
            ],
            'fanatically' => [
                'mixed.php' => "<?php\n"
                    . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                    . "\$fKey = 4;\nrequire __DIR__ . '/../old-listing-admin/show-stats.php';\n" . sprintf($title, 'SECOND')
                    . "\$listing = {$cats};\nrequire __DIR__ . '/../old-enthusiast/show_stats.php';\n" . sprintf($title, 'THIRD'),
            ],
        ];

        foreach ($pages as $set => $files) {
            foreach ($files as $name => $php) {
                file_put_contents($folders[$set] . '/' . $name, $php);
            }
        }
    }

    /**
     * Unit 6-8b: pages that went from Listing Admin, Enthusiast or CodeSort to the
     * Fanatically site "bridge-chain" and then to Luster, with their bridges
     * downloaded in "moved through Fanatically" mode (?via=). The links, added only
     * for this part and removed after it, so the Fanatically pages above keep one
     * Fanatically site:
     *  - Listing Admin #3: Cats in Luster's own Listing Admin import, Dogs through
     *    Fanatically (the same number on an in-place and a chained page);
     *  - Enthusiast #<Cats' ID>: Luster listing Cats in place, Dogs through Fanatically;
     *  - Fanatically's own #912, with no old number: Cats;
     *  - CodeSort #920: Cats through both Listing Admin and Enthusiast; #921: Cats
     *    through Listing Admin and Dogs through Enthusiast, so two listings; #5:
     *    Dogs in Luster's own CodeSort import only.
     */
    private static function checkThroughFanatically(Report $report, LusterSite $site, int $cats, int $dogs): void
    {
        $chain  = 'bridge-chain';
        $insert = $site->pdo()->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)');
        foreach ([
            [$dogs, "fn-la:{$chain}", '3'], [$dogs, "fn-enth:{$chain}", (string) $cats], [$cats, "fanatically:{$chain}", '912'],
            [$cats, "fn-la:{$chain}", '920'], [$cats, "fn-enth:{$chain}", '920'], [$cats, "fn-la:{$chain}", '921'], [$dogs, "fn-enth:{$chain}", '921'],
        ] as $link) {
            $insert->execute($link);
        }
        try {
            // A third site, "bridge-records", whose import brought only a joined listing:
            // an import record and no listing link. Its Fanatically pages still read it.
            (new ImportRecordRepo($site->pdo()))->save('fanatically:bridge-records', ImportRecordRepo::JOINED, '77', '',
                (int) $site->value("SELECT id FROM lstr_joined WHERE name = 'Bridge Joined Other'"));

            $page = $site->browser->get('/public/admin/collective');
            $report->check(
                "Migration & Bridges' Fanatically Bridge tile opens the Fanatically Bridge page",
                $page->contains('/admin/collective/fanatically-bridges" class="surface collective-action-tile"'),
                $page->excerpt(600),
            );

            $page = $site->browser->get('/public/admin/collective/fanatically-bridges');
            $report->check(
                "The Fanatically Bridge page offers each site's Fanatically bridge and its old pages' bridges, with its Source ID",
                $page->status === 200
                    && $page->contains('/admin/compat-bridge/fanatically?source=bridge-check"')
                    && $page->contains('/admin/compat-bridge/fanatically?source=bridge-chain"')
                    && $page->contains('/admin/compat-bridge/fanatically?source=bridge-records"')
                    && $page->contains('/admin/compat-bridge/listing-admin?via=bridge-chain"')
                    && $page->contains('/admin/compat-bridge/enthusiast?via=bridge-chain"')
                    && $page->contains('/admin/compat-bridge/codesort?via=bridge-chain"')
                    && $page->contains('/admin/compat-bridge/listing-admin?via=bridge-check"')
                    && !$page->contains('?via=bridge-records"')
                    && $page->contains('/public/embed&#039;); require_once dirname(LUSTER_EMBED)'),
                $page->excerpt(600),
            );

            $page = $site->browser->get('/public/admin/compat-bridge/fanatically?source=bridge-records');
            $zip  = $site->root . '/records-bridge.zip';
            file_put_contents($zip, $page->body);
            $archive = new ZipArchive();
            $bridge  = $archive->open($zip) === true ? (string) $archive->getFromName('luster-bridge.php') : '';
            $archive->close();
            unlink($zip);
            $report->check(
                'A site with only import records gets its Fanatically bridge, with its Source ID filled in',
                $page->status === 200 && str_contains($bridge, "define('LUSTER_FN_SOURCE', 'bridge-records');"),
                $page->excerpt(300),
            );

            $page = $site->browser->get('/public/admin/compat-bridge/listing-admin?via=nope-site');
            $report->check(
                'A Source ID with no Fanatically links is refused on the Fanatically Bridge page, not downloaded without it',
                !str_starts_with($page->body, 'PK') && str_ends_with(rtrim($page->url, '/'), '/admin/collective/fanatically-bridges')
                    && $page->contains('Luster has nothing imported from a Fanatically site with Source ID nope-site that the Listing Admin bridge uses, so it wasn'),
                $page->excerpt(600),
            );

            $folders = [];
            foreach (['listing-admin' => 'LUSTER_LA_VIA_FANATICALLY', 'enthusiast' => 'LUSTER_ENTH_VIA_FANATICALLY', 'codesort' => 'LUSTER_CS_VIA_FANATICALLY'] as $set => $setting) {
                $folder = self::unpack($report, $site, $set, 'chain-' . $set, '?via=' . $chain);
                if ($folder === null) {
                    return;
                }
                $report->check(
                    "The {$set} bridge ZIP fills in {$setting}",
                    str_contains((string) file_get_contents($folder . '/luster-bridge.php'), "define('{$setting}', 'bridge-chain');"),
                );
                $folders[$set] = $folder;
            }

            $title = "echo '[%s=' . \$luster_listing_title . ']';\n";
            file_put_contents($folders['listing-admin'] . '/stats.php', "<?php\n"
                . "\$fKey = 3;\nrequire __DIR__ . '/show-stats.php';\n" . sprintf($title, 'FIRST')
                . "\$fKey = 912;\nrequire __DIR__ . '/show-stats.php';\n" . sprintf($title, 'SECOND'));
            file_put_contents($folders['enthusiast'] . '/stats.php', "<?php\n"
                . "\$listing = {$cats};\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'FIRST'));
            file_put_contents($folders['enthusiast'] . '/luster-id.php', "<?php\n"
                . "\$listing = {$dogs};\nrequire __DIR__ . '/show_stats.php';\necho '[PAGE-END]';\n");
            file_put_contents($folders['codesort'] . '/codes.php', "<?php ob_start();\n"
                . "\$listing = 920;\nrequire __DIR__ . '/show-codes.php';\necho '[A]';\n"
                . "\$listing = 921;\nrequire __DIR__ . '/show-codes.php';\necho '[B]';\n"
                . "\$listing = 5;\nrequire __DIR__ . '/show-codes.php';\necho '[PAGE-END]';\n");

            $page = $site->browser->get('/chain-listing-admin/stats.php');
            $report->check(
                'Listing Admin through Fanatically: $fKey = 3 is the number Fanatically kept (Dogs, where the in-place page shows Cats), '
                    . "and a number with none is Fanatically's own",
                $page->contains('[FIRST=Dogs]') && $page->contains('[SECOND=Cats]'),
                $page->excerpt(600),
            );

            $page = $site->browser->get('/chain-enthusiast/stats.php');
            $report->check(
                "Enthusiast through Fanatically: \$listing = Cats' ID is Enthusiast's number there, so Dogs",
                $page->contains('[FIRST=Dogs]'),
                $page->excerpt(600),
            );

            $page = $site->browser->get('/chain-enthusiast/luster-id.php');
            $report->check(
                "Enthusiast through Fanatically: Dogs' own ID is never read as a Luster listing",
                substr_count($page->body, self::ERROR_LINE) === 1
                    && $page->contains("Enthusiast listing {$dogs} has no link in Luster through Fanatically site bridge-chain")
                    && $page->contains('[PAGE-END]'),
                $page->excerpt(600),
            );

            $page = $site->browser->get('/chain-codesort/codes.php');
            $first = (string) strstr($page->body, '[A]', true);
            $report->check(
                "CodeSort through Fanatically: one listing through both scripts shows, two listings and the CodeSort import's own link don't",
                str_contains($first, 'fl-embed--codes') && !str_contains($first, 'bridge-dogs-codes')
                    && substr_count($page->body, self::ERROR_LINE) === 2
                    && $page->contains('CodeSort listing 921 leads to more than one listing through Fanatically site bridge-chain')
                    && $page->contains('CodeSort listing 5 has no link in Luster through Fanatically site bridge-chain')
                    && $page->contains('[PAGE-END]'),
                $page->excerpt(900),
            );
        } finally {
            $site->pdo()->prepare('DELETE FROM lstr_listing_external_refs WHERE source IN (?, ?, ?)')
                ->execute(["fn-la:{$chain}", "fn-enth:{$chain}", "fanatically:{$chain}"]);
            $site->pdo()->prepare('DELETE FROM ' . ImportRecordRepo::TABLE . ' WHERE source = ?')->execute(['fanatically:bridge-records']);
        }
    }

    /**
     * C20: the Enthusiast import saves each listing's Enthusiast number with it, and
     * the in-place Enthusiast bridge reads that first. Enthusiast #900 went into Dogs
     * (a listing that got a new ID), and Birds was saved as Enthusiast #901, so an old
     * page's $listing = <Birds' ID> means a different listing. Cats has no link, so its
     * ID still finds it. The links are only here for this part.
     */
    private static function checkEnthusiastLinks(Report $report, LusterSite $site, string $folder, int $cats, int $dogs, int $birds): void
    {
        $site->pdo()->prepare(
            "INSERT INTO lstr_listing_external_refs (listing_id, source, external_id, external_slug_or_url)
             VALUES (?, 'enthusiast', '900', ''), (?, 'enthusiast', '901', ''), (0, 'enthusiast', '902', 'not-imported'), (0, 'enthusiast', '903', 'two-listings')"
        )->execute([$dogs, $birds]);
        try {
            $title = "echo '[%s=' . \$luster_listing_title . ']';\n";
            file_put_contents($folder . '/saved-numbers.php', "<?php\n"
                . "\$listing = 900;\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'FIRST')
                . "\$listing = {$cats};\nrequire __DIR__ . '/show_stats.php';\n" . sprintf($title, 'SECOND')
                . "\$listing = {$birds};\nrequire __DIR__ . '/show_stats.php';\n"
                . "\$listing = 902;\nrequire __DIR__ . '/show_stats.php';\n"
                . "\$listing = 903;\nrequire __DIR__ . '/show_stats.php';\necho '[PAGE-END]';\n");

            $page = $site->browser->get('/old-enthusiast/saved-numbers.php');
            $report->check(
                "Enthusiast: the number the import saved finds its listing, a listing's own ID still works with no link, "
                    . "and an ID saved under another number, a number that wasn't imported and one that's two listings are errors",
                $page->contains('[FIRST=Dogs]') && $page->contains('[SECOND=Cats]')
                    && substr_count($page->body, self::ERROR_LINE) === 3
                    && $page->contains("Luster&#039;s listing {$birds} is Enthusiast listing 901, a different one")
                    && $page->contains('Enthusiast listing 902 wasn&#039;t imported into Luster')
                    && $page->contains('Enthusiast listing 903 is two different listings in Luster')
                    && $page->contains('[PAGE-END]'),
                $page->excerpt(900),
            );
        } finally {
            $site->pdo()->prepare("DELETE FROM lstr_listing_external_refs WHERE source = 'enthusiast' AND external_id IN ('900', '901', '902', '903')")->execute();
        }
    }

    /**
     * Unit 6-9: the audit's last bridge acceptance rows, on old Fanatically pages with
     * Luster's setup line at the top, the way an owner would have them:
     *  - one page with stats, members, rules and join for Dogs (Fanatically #8), two
     *    includes written as a bare file name (found next to the page) and two as an
     *    absolute path, opened with address parameters Luster doesn't use. Each part
     *    is checked for what it draws for Dogs: the stats' member count, the members,
     *    the rules text with their gate, and, once the fan agrees there, the join form's
     *    own listing (the join form draws no second gate under it);
     *  - a pending member stays off that members list;
     *  - the members list's own country and page links, two members a page: a country
     *    shows only its members, and Next shows the rest;
     *  - with the Rules add-on switched off, the rules include draws nothing and the
     *    rest of the page still draws;
     *  - a Closed listing (Fish, Fanatically #11) still shows its stats, members and
     *    join form, and its join form turns a new member away;
     *  - the delete page: a member signs in on Luster's update form there and removes
     *    themselves, and every step comes back to the same old page.
     * What it adds (members, rules, Fish's link and member) is taken away again; Fish
     * itself stays, archived, as other checks' listings do.
     */
    private static function checkAcceptance(Report $report, LusterSite $site, string $folder, int $dogs): void
    {
        $pdo       = $site->pdo();
        $dogsTable = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$dogs]);
        $fish      = self::addListing($report, $site, 'Fish');
        if ($fish === null) {
            return;
        }
        $fishTable = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$fish]);
        $add       = static function (string $table, string $email, string $name, int $pending, string $country = 'Norway', string $password = '') use ($pdo): void {
            $pdo->prepare("INSERT INTO `{$table}` (email, name, country, pending, password) VALUES (?, ?, ?, ?, ?)")
                ->execute([$email, $name, $country, $pending, $password === '' ? '' : password_hash($password, PASSWORD_ARGON2ID)]);
        };
        $add($dogsTable, 'bridge-accept-1@example.com', 'Accept Approved', 0, 'Norway', 'Bridge-pass-123');
        $add($dogsTable, 'bridge-accept-2@example.com', 'Accept Pending', 1);
        $add($dogsTable, 'bridge-accept-3@example.com', 'Accept North One', 0);
        $add($dogsTable, 'bridge-accept-4@example.com', 'Accept North Two', 0);
        $add($dogsTable, 'bridge-accept-5@example.com', 'Accept Swede', 0, 'Sweden');
        $add($fishTable, 'bridge-fish-1@example.com', 'Fish Fan', 0);
        $pdo->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)')->execute([$fish, self::SOURCE, '11']);
        (new ListingLifecycleService(new ListingRepo($site->luster(), $site->config()), new ListingLifecycleRepo($site->luster())))->archive($fish, 'closed');
        $rulesWereOn = (int) $site->value("SELECT COUNT(*) FROM lstr_addons WHERE addon_key = 'Rules'") === 1;
        if (!$rulesWereOn) {
            $site->browser->get('/public/admin/addons');
            $site->browser->post('/public/admin/addons/install', ['addon_key' => 'Rules']);
        }
        $pdo->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (?, 'Bridge rules: be kind to the dogs.', 1)")->execute([$dogs]);

        // What a page drew between two of its markers, and the stats before its marker
        // with the tags and spaces gone ("Members:4total...").
        $between = static fn(string $body, string $from, string $to): string => (string) strstr((string) strstr($body, $from), $to, true);
        $stats   = static fn(string $body): string => (string) preg_replace('/\s+/', '', strip_tags((string) strstr($body, '[STATS=', true)));
        $approved = static fn(string $table): int => (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE pending = 0");
        // A link the page drew, as an address on this site.
        $link = static function (string $body, string $pattern): ?string {
            if (preg_match($pattern, $body, $found) !== 1) {
                return null;
            }
            $href = html_entity_decode($found[1], ENT_QUOTES);
            return str_starts_with($href, '?') ? '/old-fanatically/accept-members.php' . $href
                : (str_starts_with($href, '/') ? $href : '/old-fanatically/' . $href);
        };
        $ours = ['Accept Approved', 'Accept North One', 'Accept North Two', 'Accept Swede', 'Accept Pending'];
        $shows = static fn(string $html): array => array_values(array_filter($ours, static fn(string $name): bool => str_contains($html, $name)));

        try {
            $head = self::setupLine($site) . "<!doctype html><title>An old page</title>\n<?php\n";
            file_put_contents($folder . '/accept-one-page.php', $head . "\$fanatically_listing_id = 8;\n"
                . "require 'show-fanatically-stats.php';\necho '[STATS=' . \$luster_listing_title . ']';\n"
                . "require __DIR__ . '/show-fanatically-members.php';\necho '[MEMBERS-END]';\n"
                . "require 'show-fanatically-rules.php';\necho '[RULES-END]';\n"
                . "require __DIR__ . '/show-fanatically-join.php';\necho '[END]';\n");
            file_put_contents($folder . '/accept-members.php', $head . "\$fanatically_listing_id = 8;\n\$luster_per_page = 2;\n"
                . "require __DIR__ . '/show-fanatically-members.php';\necho '[END]';\n");
            file_put_contents($folder . '/accept-closed.php', $head . "\$fanatically_listing_id = 11;\n"
                . "require __DIR__ . '/show-fanatically-stats.php';\necho '[STATS=' . \$luster_listing_title . ']';\n"
                . "require __DIR__ . '/show-fanatically-members.php';\necho '[MEMBERS-END]';\n"
                . "require __DIR__ . '/show-fanatically-join.php';\necho '[END]';\n");
            file_put_contents($folder . '/accept-delete.php', $head . "\$fanatically_listing_id = 8;\n"
                . "require __DIR__ . '/show-fanatically-delete.php';\necho '[END]';\n");

            // Sorted by name, Luster's own view that lists the names, plus parameters it doesn't use.
            $onePage = '/old-fanatically/accept-one-page.php?sort=name&theme=dark&utm_source=newsletter&id=5';
            $page    = $site->browser->get($onePage);
            $members = $between($page->body, '[STATS=', '[MEMBERS-END]');
            $report->check(
                'Fanatically: stats, members, rules and join on one page, included by bare file name and by absolute path, '
                    . "with address parameters Luster doesn't use, each draw Dogs' own",
                $page->contains('[STATS=Dogs]') && str_contains($stats($page->body), 'Members:' . $approved($dogsTable) . 'total')
                    && str_contains($members, 'Accept Approved')
                    && str_contains($between($page->body, '[MEMBERS-END]', '[RULES-END]'), 'Bridge rules: be kind to the dogs.')
                    && str_contains($between($page->body, '[MEMBERS-END]', '[RULES-END]'), 'value="rules_gate:' . $dogs . '"')
                    && !str_contains($between($page->body, '[RULES-END]', '[END]'), 'rules_gate:')
                    && !$page->contains(self::ERROR_LINE) && $page->contains('[END]'),
                $page->excerpt(900),
            );
            // Join Rules J6: Dogs' rules ask fans to agree, so the join form waits under the
            // rules' gate (one gate a listing a page) and shows once the fan agrees there.
            $agreed = $site->browser->post($onePage, ['_luster_embed_form' => 'rules_gate:' . $dogs, 'agree' => '1']);
            $report->check(
                "Fanatically: agreeing to the rules there comes back to the same page, where the join form draws Dogs' own",
                $agreed->url === $site->url . $onePage
                    && str_contains($between($agreed->body, '[RULES-END]', '[END]'), 'value="join:' . $dogs . '"')
                    && !$agreed->contains('rules_gate:') && $agreed->contains('[END]'),
                $agreed->url . "\n" . $agreed->excerpt(900),
            );
            $report->check(
                'Fanatically: the members list shows the approved members and never the pending one',
                $shows($members) === ['Accept Approved', 'Accept North One', 'Accept North Two', 'Accept Swede'] && !$page->contains('bridge-accept-2@'),
                $members !== '' ? substr($members, 0, 900) : $page->excerpt(900),
            );

            // The members list's own links, two members a page: Norway's three take two pages.
            $page   = $site->browser->get('/old-fanatically/accept-members.php?sort=country');
            $sweden = $link($page->body, '/<a class="fl-member-name" href="([^"]+)">Sweden<\/a>/');
            $norway = $link($page->body, '/<a class="fl-member-name" href="([^"]+)">Norway<\/a>/');
            $swedes = $sweden !== null ? $shows($site->browser->get($sweden)->body) : null;
            $first  = $norway !== null ? $site->browser->get($norway) : null;
            $next   = $first !== null ? $link($first->body, '/<a class="fl-page-next" href="([^"]+)"/') : null;
            $second = $next !== null ? $site->browser->get($next) : null;
            $both   = array_merge($first !== null ? $shows($first->body) : [], $second !== null ? $shows($second->body) : []);
            sort($both);
            $report->check(
                "Fanatically: the members list's own country and Next links stay on the old page: a country shows only its members, and Next the rest",
                $swedes === ['Accept Swede'] && $first !== null && $second !== null
                    && str_contains($first->url, '/old-fanatically/accept-members.php') && str_contains($second->url, '/old-fanatically/accept-members.php')
                    && count($shows($first->body)) === 2 && count($shows($second->body)) === 1
                    && $both === ['Accept Approved', 'Accept North One', 'Accept North Two'],
                json_encode(['sweden' => $sweden, 'swedes' => $swedes, 'norway' => $norway, 'next' => $next,
                    'first' => $first !== null ? $shows($first->body) : null, 'second' => $second !== null ? $shows($second->body) : null]) . "\n" . $page->excerpt(600),
            );

            $site->browser->get('/public/admin/addons');
            $site->browser->post('/public/admin/addons/uninstall', ['addon_key' => 'Rules']);
            $page  = $site->browser->get($onePage);
            $rules = $between($page->body, '[MEMBERS-END]', '[RULES-END]');
            $report->check(
                'Fanatically: with the Rules add-on switched off, the rules include draws nothing and the rest of the page still draws',
                trim(substr($rules, strlen('[MEMBERS-END]'))) === '' && !$page->contains('Bridge rules: be kind')
                    && $page->contains('[STATS=Dogs]') && str_contains($stats($page->body), 'Members:' . $approved($dogsTable) . 'total')
                    && str_contains($between($page->body, '[STATS=', '[MEMBERS-END]'), 'Accept Approved')
                    && str_contains($between($page->body, '[RULES-END]', '[END]'), 'value="join:' . $dogs . '"')
                    && !$page->contains(self::ERROR_LINE) && $page->contains('[END]'),
                $page->excerpt(900),
            );
            $site->browser->get('/public/admin/addons');
            $site->browser->post('/public/admin/addons/install', ['addon_key' => 'Rules']);

            $page = $site->browser->get('/old-fanatically/accept-closed.php?sort=name');
            $report->check(
                'Fanatically: a Closed listing still shows its stats, members and join form',
                $page->contains('[STATS=Fish]') && str_contains($stats($page->body), 'Members:1total')
                    && str_contains($between($page->body, '[STATS=', '[MEMBERS-END]'), 'Fish Fan')
                    && str_contains($between($page->body, '[MEMBERS-END]', '[END]'), 'value="join:' . $fish . '"')
                    && !$page->contains(self::ERROR_LINE) && $page->contains('[END]'),
                $page->excerpt(900),
            );
            $page = $site->browser->post('/old-fanatically/accept-closed.php', ['_luster_embed_form' => 'join:' . $fish]);
            $report->check(
                'Fanatically: the Closed listing turns a new member away, back on the same old page',
                str_contains($page->url, '/old-fanatically/accept-closed.php') && $page->contains('This fanlisting is no longer accepting new members.')
                    && (int) $site->value("SELECT COUNT(*) FROM `{$fishTable}`") === 1,
                $page->excerpt(900),
            );

            $page   = $site->browser->get('/old-fanatically/accept-delete.php');
            $marker = $page->hiddenValue('_luster_embed_form');
            $page   = $site->browser->post('/old-fanatically/accept-delete.php', [
                '_luster_embed_form' => $marker, 'email' => 'bridge-accept-1@example.com', 'password' => 'Bridge-pass-123',
            ]);
            $signedIn = $marker === 'update:' . $dogs && str_contains($page->url, '/old-fanatically/accept-delete.php') && $page->contains('name="delete_membership"');
            $page     = $site->browser->post('/old-fanatically/accept-delete.php', ['_luster_embed_form' => $marker, 'delete_membership' => '1']);
            $report->check(
                "Fanatically: on the delete page a member signs in on Luster's update form and removes themselves, back on the same old page",
                $signedIn && str_contains($page->url, '/old-fanatically/accept-delete.php') && $page->contains('[END]')
                    && (int) $site->value("SELECT COUNT(*) FROM `{$dogsTable}` WHERE email = 'bridge-accept-1@example.com'") === 0,
                $page->excerpt(900),
            );
        } finally {
            $pdo->prepare("DELETE FROM `{$dogsTable}` WHERE email LIKE 'bridge-accept-%@example.com'")->execute();
            $pdo->prepare("DELETE FROM `{$fishTable}` WHERE email = 'bridge-fish-1@example.com'")->execute();
            $pdo->prepare('DELETE FROM lstr_rules WHERE fanlisting_id = ?')->execute([$dogs]);
            $pdo->prepare('DELETE FROM lstr_listing_external_refs WHERE source = ? AND external_id = ?')->execute([self::SOURCE, '11']);
            if (!$rulesWereOn) {
                $pdo->exec("DELETE FROM lstr_addons WHERE addon_key = 'Rules'");
            } elseif ((int) $site->value("SELECT COUNT(*) FROM lstr_addons WHERE addon_key = 'Rules'") === 0) {
                $pdo->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Rules')");
            }
        }
    }

    /** Luster's one-time setup line, as the admin's Embed Codes page gives it. */
    private static function setupLine(LusterSite $site): string
    {
        return "<?php defined('LUSTER_EMBED') || define('LUSTER_EMBED', " . var_export($site->root . '/public/embed', true)
            . "); require_once dirname(LUSTER_EMBED) . '/../vendor/autoload.php'; Luster\\Core\\View::serveEmbedAsset(); ?>\n";
    }

    private static function checkFanatically(Report $report, LusterSite $site): void
    {
        $get = static fn(string $page): Page => $site->browser->get('/old-fanatically/' . $page);

        $page = $get('two-listings.php');
        $report->check(
            'Fanatically: two stats includes on one page show their own listing each',
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=Dogs]'),
            $page->excerpt(600),
        );

        $page = $get('by-hand-then-found.php');
        $report->check(
            'Fanatically: a listing picked by hand, then the next include finds its own',
            $page->contains('[FIRST=Dogs]') && $page->contains('[SECOND=Cats]'),
            $page->excerpt(600),
        );

        $page = $get('not-found.php');
        $report->check(
            "Fanatically: a number with no link is an error on Affiliates and Codes, and the page carries on",
            substr_count($page->body, self::ERROR_LINE) === 2
                && $page->contains('has no link in Luster')
                && $page->contains('[PAGE-END]'),
            $page->excerpt(600),
        );

        $page = $get('stats-emptied.php');
        $report->check(
            "Fanatically: stats values are emptied when the next include finds nothing",
            $page->contains('[FIRST=Cats]') && $page->contains('[SECOND=]'),
            $page->excerpt(600),
        );

        $page = $get('collective.php');
        $report->check(
            'Fanatically: a collective file needs no listing',
            $page->contains('fl-embed--owned') && !$page->contains(self::ERROR_LINE),
            $page->excerpt(600),
        );

        $page = $get('html-first.php');
        $report->check(
            'Fanatically: with buffering off and no setup line, the join form says why it can\'t start',
            $page->contains('this page sent some of its HTML before') && !$page->contains('_luster_embed_form'),
            $page->excerpt(600),
        );

        $page = $get('setup-line.php');
        $report->check(
            'Fanatically: with buffering off and the setup line at the top, the join form shows',
            $page->contains('_luster_embed_form') && !$page->contains('sent some of its HTML'),
            $page->excerpt(600),
        );

        $page = $get('buffered.php');
        $report->check(
            'Fanatically: on a page that buffers itself, the join form shows',
            $page->contains('_luster_embed_form') && !$page->contains('sent some of its HTML'),
            $page->excerpt(600),
        );

        $page = $get('listing-id.php');
        $report->check(
            'Fanatically: $listing_id finds its Fanatically listing, and $fanatically_listing_id beats it',
            $page->contains('[FIRST=Dogs]') && $page->contains('[SECOND=Cats]'),
            $page->excerpt(600),
        );

        $current  = $get('owned.php');
        $upcoming = $get('owned.php?status=upcoming');
        $byPage   = $get('owned-upcoming.php');
        $report->check(
            "Fanatically: the owned page's ?status=upcoming and \$fanatically_status = 'upcoming' show the upcoming listings",
            $current->contains('Bridge Check Dogs') && !$current->contains('Bridge Check Birds')
                && $upcoming->contains('Bridge Check Birds') && !$upcoming->contains('Bridge Check Dogs')
                && $byPage->contains('Bridge Check Birds') && !$byPage->contains('Bridge Check Dogs'),
            $upcoming->excerpt(600),
        );

        // Unit 6-4b: old category links show the same page as Luster's own ?cat= for
        // that category, which has Dogs in it but not Cats.
        $pets     = (int) $site->value("SELECT id FROM lstr_categories WHERE name = 'Bridge Pets'");
        $catsName = (string) $site->value(
            "SELECT o.subject FROM owned o JOIN lstr_listing_external_refs r ON r.listing_id = o.listingid WHERE r.source = ? AND r.external_id = '7'",
            [self::SOURCE]
        );
        $byLuster = $get("owned.php?cat={$pets}");
        $bySlug   = $get('owned.php?fan_cat=bridge-pets');
        $byNumber = $get('owned.php?fan_cat=5');
        $report->check(
            "Fanatically: the owned page's old ?fan_cat= links, by slug and by number, show that category, as Luster's own ?cat= does",
            $bySlug->text() === $byLuster->text() && $byNumber->text() === $byLuster->text()
                && $bySlug->contains('Bridge Check Dogs') && $catsName !== '' && !$bySlug->contains($catsName) && $current->contains($catsName),
            $bySlug->excerpt(600),
        );
        // The joined page: the category and its child, as Fanatically showed them, and
        // nothing else (Luster's joined page lists the categories until one is picked;
        // ?cat=all is every listing).
        $joinedAll  = $get('joined.php?cat=all');
        $joinedSlug = $get('joined.php?category=bridge-pets');
        $joinedNum  = $get('joined.php?category=5');
        $shows      = static fn(Page $page): bool => $page->contains('Bridge Joined Pet') && $page->contains('Bridge Joined Puppy')
            && !$page->contains('Bridge Joined Other');
        $report->check(
            "Fanatically: the joined page's old ?category= links, by slug and by number, show that category and its child",
            $shows($joinedSlug) && $shows($joinedNum) && $joinedAll->contains('Bridge Joined Other'),
            $joinedSlug->excerpt(300) . ' | all: ' . $joinedAll->excerpt(300),
        );
        // In browse mode the link is a picked category, as Luster's own ?cat= is: the
        // back link and its listings, not the category index.
        $browseSlug  = $get('joined-browse.php?category=bridge-pets');
        $browseIndex = $get('joined-browse.php');
        $report->check(
            "Fanatically: with browse mode on, the joined page's old ?category= link still shows that category and its child",
            $shows($browseSlug) && $browseSlug->contains('class="fl-category-back"') && !$browseSlug->contains('class="fl-category-list"')
                && $browseIndex->contains('class="fl-category-list"') && !$browseIndex->contains('Bridge Joined Pet'),
            $browseSlug->excerpt(300) . ' | index: ' . $browseIndex->excerpt(300),
        );

        // Renamed, even to one of the joined page's ?cat= words, it's still that category:
        // its joined listings keep the old name, and they're found by the category's ID.
        $site->pdo()->prepare("UPDATE lstr_categories SET name = 'all' WHERE id = ?")->execute([$pets]);
        try {
            $renamed = $get('joined.php?category=bridge-pets');
        } finally {
            $site->pdo()->prepare("UPDATE lstr_categories SET name = 'Bridge Pets' WHERE id = ?")->execute([$pets]);
        }
        $report->check(
            "Fanatically: an old joined link still shows its category after the category is renamed (here to 'all')",
            $shows($renamed),
            $renamed->excerpt(300),
        );

        // Unit 6-4c: the "latest" boxes, in Fanatically's order: the newest by Fanatically
        // ID that still shows. Birds (10) is upcoming, so Cats (9), not Dogs, which
        // Luster's own order shows.
        $latest = $get('latest-owned.php');
        $report->check(
            "Fanatically: the latest owned box shows the newest imported listing that's current, by Fanatically ID",
            $latest->contains('fl-latest-listing-item') && $catsName !== '' && $latest->contains($catsName)
                && !$latest->contains('Bridge Check Dogs') && !$latest->contains('Bridge Check Birds') && !$latest->contains(self::ERROR_LINE),
            $latest->excerpt(600),
        );
        $pet          = (int) $site->value("SELECT id FROM lstr_joined WHERE name = 'Bridge Joined Pet'");
        $joinedLatest = $get('latest-joined.php');
        $site->pdo()->prepare('UPDATE lstr_joined SET active = 0 WHERE id = ?')->execute([$pet]);
        try {
            $joinedNext = $get('latest-joined.php');
        } finally {
            $site->pdo()->prepare('UPDATE lstr_joined SET active = 1 WHERE id = ?')->execute([$pet]);
        }
        $report->check(
            'Fanatically: the latest joined box shows the newest imported joined listing by Fanatically ID, and the one before it once that one is hidden',
            $joinedLatest->contains('Bridge Joined Pet') && !$joinedLatest->contains('Bridge Joined Other') && !$joinedLatest->contains('Bridge Joined Puppy')
                && $joinedNext->contains('Bridge Joined Puppy') && !$joinedNext->contains('Bridge Joined Pet') && !$joinedNext->contains('Bridge Joined Other'),
            $joinedLatest->excerpt(300) . ' | hidden: ' . $joinedNext->excerpt(300),
        );
        // A second imported Fanatically site (its one listing is Dogs too), and the page
        // doesn't say which it is.
        $dogsId = (int) $site->value("SELECT listing_id FROM lstr_listing_external_refs WHERE source = ? AND external_id = '8'", [self::SOURCE]);
        $site->pdo()->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)')
            ->execute([$dogsId, 'fanatically:bridge-check-two', '1']);
        try {
            $twoSites = $get('latest-owned.php');
        } finally {
            $site->pdo()->prepare('DELETE FROM lstr_listing_external_refs WHERE source = ?')->execute(['fanatically:bridge-check-two']);
        }
        $report->check(
            'Fanatically: with two imported Fanatically sites and no LUSTER_FN_SOURCE, the latest box says on the page to set it instead of guessing',
            str_contains($twoSites->text(), 'Set LUSTER_FN_SOURCE in luster-bridge.php to pick which Fanatically site this page belongs to.')
                && !$twoSites->contains('fl-latest-listing-item'),
            $twoSites->excerpt(600),
        );
        // The second site with a listing 7 of its own (Dogs, where this site's 7 is Cats):
        // a page that names Fanatically listing 7 can't say which site's it means.
        $site->pdo()->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)')
            ->execute([$dogsId, 'fanatically:bridge-check-two', '7']);
        try {
            $twoSevens = $get('two-listings.php');
        } finally {
            $site->pdo()->prepare('DELETE FROM lstr_listing_external_refs WHERE source = ?')->execute(['fanatically:bridge-check-two']);
        }
        $report->check(
            'Fanatically: a listing number two imported sites share says on the page to set LUSTER_FN_SOURCE, and the next include still shows its own',
            str_contains(
                html_entity_decode($twoSevens->text(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                "Fanatically listing 7 belongs to more than one imported Fanatically site. Set LUSTER_FN_SOURCE in luster-bridge.php to this site's Source ID.",
            )
                && !$twoSevens->contains(self::ERROR_LINE)
                && $twoSevens->contains('[FIRST=]') && $twoSevens->contains('[SECOND=Dogs]'),
            $twoSevens->excerpt(600),
        );

        // Unit 6-5: the head file and What Is.
        $tags = "<title>Dogs // the Bridge Check Dogs fanlisting</title>\n"
            . "<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<meta name=\"description\" content=\"Another listing for the bridge check.\">\n"
            . "<meta name=\"keywords\" content=\"Bridge Check Dogs fanlisting\">\n";
        $values = '[T=Dogs|S=Bridge Check Dogs|U=https://example.com/dogs/|D=Another listing for the bridge check.|ST=current|N=8]';
        $head   = $get('head.php');
        $report->check(
            "Fanatically: the head file prints Fanatically's title and meta tags in the page's <head>, and sets the \$fan_* values",
            $head->status === 200 && $head->contains("<head>\n" . $tags . '</head>') && $head->contains($values)
                && !$head->contains('fl-errors'),
            $head->excerpt(600),
        );
        $off = $get('head-off.php');
        $report->check(
            'Fanatically: $luster_head_tags = false leaves only the $fan_* values',
            $off->status === 200 && $off->contains("<head>\n</head>") && $off->contains($values),
            $off->excerpt(600),
        );
        $missing = $get('head-missing.php');
        $report->check(
            "Fanatically: a head file that can't find its listing only leaves a comment, and every \$fan_* is empty",
            $missing->status === 200
                && preg_match('#<head>\n<!-- Luster compat: [^\n]*?Fanatically listing 99 has no link in Luster[^\n]*? --></head>#', $missing->body) === 1
                && $missing->text() === '[T=|S=|U=|D=|ST=|N=0]',
            $missing->excerpt(600),
        );
        $whatIs = $get('whatis.php');
        $report->check(
            "Fanatically: What Is prints TFL's own answer",
            $whatIs->status === 200
                && str_starts_with($whatIs->body, '<div class="fl-whatis"><p>A fanlisting is simply an online list of fans of a subject,')
                && str_ends_with($whatIs->body, 'they are just a place where you can sign up with other fans.</p></div>'),
            $whatIs->excerpt(600),
        );

        // Unit 6-6: the KIM page. Cats has two approved sign-ups; Dogs only a pending one.
        $kimCats = (int) $site->value("SELECT listing_id FROM lstr_listing_external_refs WHERE source = ? AND external_id = '7'", [self::SOURCE]);
        $grouped = $get('kim.php?theme=dark');
        $report->check(
            "Fanatically: the KIM page with no listing shows every listing's approved sign-ups under its name, then the sign-up form",
            $grouped->contains('fl-embed--kim-list') && $grouped->contains('Bridge Kim One') && $grouped->contains('Bridge Kim Two')
                && $grouped->contains('>' . $catsName . '<') && !$grouped->contains('Bridge Kim Waiting')
                && $grouped->contains('fl-embed--kim-signup') && !$grouped->contains(' selected>' . $catsName)
                && strpos($grouped->body, 'Bridge Kim One') < strpos($grouped->body, 'fl-embed--kim-signup')
                && !$grouped->contains(self::ERROR_LINE),
            $grouped->excerpt(600),
        );
        // Cats' approved sign-ups as they are by now (an earlier check in a full run adds one),
        // in the list's own order: the group limit of 1 shows only the first.
        $catsNames = array_column($site->rows('SELECT name FROM lstr_kim_members WHERE fanlisting_id = ? AND pending = 0 ORDER BY name ASC', [$kimCats]), 'name');
        $capped    = $get('kim-capped.php?theme=dark');
        $more      = '/old-fanatically/kim-capped.php?theme=dark&amp;kim_id=' . $kimCats;
        $seeAll    = $get('kim-capped.php?theme=dark&kim_id=' . $kimCats);
        $report->check(
            'Fanatically: past the group limit, "See all" goes to that listing\'s own list on the same page, with the page\'s own parameters, and back',
            count($catsNames) >= 2
                && $capped->contains('<a href="' . $more . '">See all ' . count($catsNames) . '</a>')
                && $capped->contains((string) $catsNames[0]) && !$capped->contains((string) $catsNames[1])
                && $seeAll->contains((string) $catsNames[0]) && $seeAll->contains((string) $catsNames[1]) && !$seeAll->contains('See all')
                && $seeAll->contains('href="/old-fanatically/kim-capped.php?theme=dark"')
                && $seeAll->contains('<option value="' . $kimCats . '" selected>'),
            $capped->excerpt(400) . "\n---\n" . $seeAll->excerpt(400),
        );
        $ownId   = $get('kim.php?id=' . $kimCats);
        $listing = $get('kim-listing.php');
        $report->check(
            "Fanatically: the page's own ?id= still shows the groups, and a page that names its listing shows that one with it picked in the form",
            $ownId->contains('fl-embed--kim-list') && $ownId->contains('>' . $catsName . '<') && !$ownId->contains('<option value="' . $kimCats . '" selected>')
                && $listing->contains('Bridge Kim One') && $listing->contains('<option value="' . $kimCats . '" selected>'),
            $ownId->excerpt(400) . "\n---\n" . $listing->excerpt(400),
        );
        // One page, so one KIM menu (the list's), and its Join KIM is the form further down.
        $oneMenu = static fn(Page $page): bool => $page->status === 200
            && substr_count($page->body, 'class="fl-kim-nav"') === 1
            && substr_count($page->body, '<a href="#fl-kim-join">Join KIM</a>') === 1
            && substr_count($page->body, 'id="fl-kim-join"') === 1
            && strpos($page->body, 'href="#fl-kim-join"') < strpos($page->body, 'id="fl-kim-join"')
            && strpos($page->body, 'id="fl-kim-join"') < strpos($page->body, '_luster_embed_form');
        $report->check(
            "Fanatically: the KIM page has one KIM menu, and its Join KIM goes to the sign-up form on the same page",
            $oneMenu($grouped) && $oneMenu($listing) && $oneMenu($seeAll),
            $grouped->excerpt(400) . "\n---\n" . $listing->excerpt(400),
        );

        self::checkKimAtScale($report, $site, $get, $catsName);

        $page = $get('stats-extended.php');
        $report->check(
            "Fanatically: show-fanatically-stats-extended.php only leaves a comment",
            preg_match('/\[A\]<!-- Luster compat: show-fanatically-stats-extended\.php [^\n]*? -->\[B\]/', $page->body) === 1,
            $page->excerpt(600),
        );
    }

    /** Fanatically 1.2.3's templates/display/kim.php, as it ships (for the imported templates). */
    private const FANATICALLY_KIM_PAGE = "<!--\n{content}  - All keep-in-mind items, grouped under fanlisting headings\n-->\n"
        . "<div class=\"fan-kim-page\">\n\n  {if_items}\n  {content}\n  {/if_items}\n\n  {if_no_items}\n  {no_items}\n  {/if_no_items}\n\n</div>\n";

    /** Fanatically 1.2.3's templates/display/kim-item.php, as it ships. */
    private const FANATICALLY_KIM_ITEM = "<div class=\"fan-kim-item\">\n  <span class=\"fan-kim-name\">\n"
        . "    {if_url}<a href=\"{url}\" target=\"_blank\" rel=\"noopener\">{name}</a>{/if_url}\n    {if_no_url}{name}{/if_no_url}\n"
        . "  </span>\n  {if_notes}<span class=\"fan-kim-notes\">{notes}</span>{/if_notes}\n</div>\n";

    /**
     * Unit 6-7 (plan F): the KIM page at scale, followed over HTTP on the real bridge
     * page. 25 more listings with one approved sign-up each, one of them with 51, and
     * Cats' two: 26 listings. For Luster's own templates, for Fanatically's imported
     * ones, and for a hand-made grouped template with no {pagination}:
     *  - page 1 has 25 listings and a link to page 2, which has the rest;
     *  - the big listing shows 50 names and "See all 51";
     *  - that link opens its own list on the same page, whose page links reach the 51st.
     * Everything is put back afterwards.
     *
     * @param \Closure(string): Page $get
     */
    private static function checkKimAtScale(Report $report, LusterSite $site, \Closure $get, string $catsName): void
    {
        $pdo   = $site->pdo();
        $table = (string) ($site->rows('SELECT dbtable FROM owned WHERE subject = ?', [$catsName])[0]['dbtable'] ?? '');
        $added = [];
        $addListing = $pdo->prepare("INSERT INTO owned (title, subject, url, status, dbtable, additional) VALUES (?, ?, ?, 2, ?, '')");
        $addKim     = $pdo->prepare('INSERT INTO lstr_kim_members (fanlisting_id, name, email, url, password, pending) VALUES (?, ?, ?, ?, ?, 0)');
        $keys       = ['collective_kim_list_grouped_template', 'collective_kim_list_subject_template'];
        $before     = [];
        foreach ($keys as $key) {
            $before[$key] = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [$key]);
        }

        try {
            for ($n = 1; $n <= 25; $n++) {
                $subject = sprintf('KIM Scale %02d', $n);
                $addListing->execute([$subject, $subject, 'https://example.com/scale-' . $n . '/', $table]);
                $added[] = (int) $pdo->lastInsertId();
            }
            $big = $added[0];
            for ($n = 1; $n <= 51; $n++) {
                $addKim->execute([$big, sprintf('Scale Fan %02d', $n), sprintf('scale-fan-%02d@example.com', $n), $n % 2 === 1 ? 'https://example.com/fan-' . $n . '/' : '', 'x']);
            }
            foreach (array_slice($added, 1) as $id) {
                $addKim->execute([$id, 'Scale One ' . $id, 'scale-one-' . $id . '@example.com', '', 'x']);
            }

            $translator = new \Luster\Import\FanaticallyTemplateTranslator();
            $setups = [
                "Luster's own templates" => [
                    'heading'   => '<h3 class="fl-kim-heading">',
                    'templates' => [],
                ],
                "Fanatically's imported templates" => [
                    'heading'   => '<h3 class="fan-kim-heading">',
                    'templates' => [
                        'collective_kim_list_grouped_template' => $translator->composeKim('kim_grouped', self::FANATICALLY_KIM_PAGE, self::FANATICALLY_KIM_ITEM)->translatedContent,
                        'collective_kim_list_subject_template' => $translator->composeKim('kim_subject', self::FANATICALLY_KIM_PAGE, self::FANATICALLY_KIM_ITEM)->translatedContent,
                    ],
                ],
                'a hand-made grouped template with no {pagination}' => [
                    'heading'   => '<h4 class="mine">',
                    'templates' => [
                        'collective_kim_list_grouped_template' => '{each_kim_listing}<h4 class="mine">{listing_subject}</h4>{each_kim_member}<i>{member_name}</i>{/each_kim_member}{/each_kim_listing}',
                    ],
                ],
            ];

            foreach ($setups as $setup => $spec) {
                foreach ($keys as $key) {
                    $pdo->prepare('DELETE FROM lstr_site_settings WHERE setting_key = ?')->execute([$key]);
                    if (isset($spec['templates'][$key])) {
                        $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $spec['templates'][$key]]);
                    }
                }

                $first  = $get('kim.php');
                $second = $get('kim.php?page=2');
                $seeAll = '/old-fanatically/kim.php?kim_id=' . $big;
                $report->check(
                    "Fanatically KIM page at scale, {$setup}: 25 listings on page 1 and a link to page 2, which has the rest",
                    // Headings, not names alone: the sign-up form below lists every listing.
                    substr_count($first->body, $spec['heading']) === 25 && $first->contains($spec['heading'] . 'KIM Scale 25')
                        && !$first->contains($spec['heading'] . $catsName)
                        && $first->contains('href="/old-fanatically/kim.php?page=2"')
                        && $second->contains($spec['heading'] . $catsName) && $second->contains('Bridge Kim One')
                        && !$second->contains($spec['heading'] . 'KIM Scale 01'),
                    $first->excerpt(300) . "\n---\n" . $second->excerpt(300),
                );
                $report->check(
                    "Fanatically KIM page at scale, {$setup}: the big listing shows 50 names and \"See all 51\"",
                    preg_match('/\bScale Fan 50\b/', $first->body) === 1 && preg_match('/\bScale Fan 51\b/', $first->body) === 0
                        && $first->contains('<a href="' . $seeAll . '">See all 51</a>'),
                    $first->excerpt(600),
                );

                $own   = $site->browser->get($seeAll);
                $third = $site->browser->get($seeAll . '&page=3');
                $report->check(
                    "Fanatically KIM page at scale, {$setup}: \"See all\" opens its own list on the same page, and its page links reach the 51st",
                    preg_match('/\bScale Fan 25\b/', $own->body) === 1 && preg_match('/\bScale Fan 26\b/', $own->body) === 0
                        && $own->contains('href="' . $seeAll . '&amp;page=2"')
                        && preg_match('/\bScale Fan 51\b/', $third->body) === 1 && preg_match('/\bScale Fan 50\b/', $third->body) === 0,
                    $own->excerpt(400) . "\n---\n" . $third->excerpt(400),
                );
            }
        } finally {
            foreach ($added as $id) {
                $pdo->prepare('DELETE FROM lstr_kim_members WHERE fanlisting_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM owned WHERE listingid = ?')->execute([$id]);
            }
            foreach ($before as $key => $value) {
                $pdo->prepare('DELETE FROM lstr_site_settings WHERE setting_key = ?')->execute([$key]);
                if ($value !== false && $value !== null) {
                    $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
                }
            }
        }
    }

    /** The old Fanatically pages, each next to the bridge files it includes. */
    private static function writeFanaticallyPages(LusterSite $site, string $folder, int $dogs): void
    {
        $setupLine = self::setupLine($site);
        $title     = "echo '[%s=' . \$luster_listing_title . ']';\n";
        $head      = "<?php %s ?><!doctype html>\n<html><head>\n<?php require __DIR__ . '/show-fanatically-head.php'; ?>\n</head><body>"
            . "<?php echo '[T=' . \$fan_title . '|S=' . \$fan_subject . '|U=' . \$fan_url . '|D=' . \$fan_description"
            . " . '|ST=' . (isset(\$fan_listing['status']) ? \$fan_listing['status'] : '') . '|N=' . count(\$fan_listing) . ']'; ?>"
            . "</body></html>\n";

        $pages = [
            'two-listings.php' => "<?php\n"
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "\$fanatically_listing_id = 8;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'by-hand-then-found.php' => "<?php\n"
                . "\$luster_listing_id = {$dogs};\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "unset(\$luster_listing_id);\n"
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'not-found.php' => "<?php\n"
                . "\$fanatically_listing_id = 99;\nrequire __DIR__ . '/show-fanatically-affiliates.php';\n"
                . "require __DIR__ . '/show-fanatically-codes.php';\necho '[PAGE-END]';\n",
            'stats-emptied.php' => "<?php\n"
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "\$fanatically_listing_id = 99;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'collective.php' => "<?php\n\$fanatically_listing_id = 99;\nrequire __DIR__ . '/show-fanatically-owned.php';\n",
            'html-first.php' => "<!doctype html><title>An old page</title>\n"
                . "<?php \$fanatically_listing_id = 7; require __DIR__ . '/show-fanatically-join.php'; ?>\n",
            'setup-line.php' => $setupLine . "<!doctype html><title>An old page</title>\n"
                . "<?php \$fanatically_listing_id = 7; require __DIR__ . '/show-fanatically-join.php'; ?>\n",
            'buffered.php' => "<?php ob_start(); ?><!doctype html><title>An old page</title>\n"
                . "<?php \$fanatically_listing_id = 7; require __DIR__ . '/show-fanatically-join.php'; ?>\n",
            // Unit 6-4a: $listing_id when $fanatically_listing_id isn't set, the owned
            // page's status views, and the extended stats file.
            'listing-id.php' => "<?php\n"
                . "\$listing_id = 8;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'FIRST')
                . "\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-stats.php';\n" . sprintf($title, 'SECOND'),
            'owned.php' => "<?php\nrequire __DIR__ . '/show-fanatically-owned.php';\n",
            'owned-upcoming.php' => "<?php\n\$fanatically_status = 'upcoming';\nrequire __DIR__ . '/show-fanatically-owned.php';\n",
            // Unit 6-4b: opened with ?category= and ?cat=, the second in browse mode.
            'joined.php' => "<?php\nrequire __DIR__ . '/show-fanatically-joined.php';\n",
            'joined-browse.php' => "<?php\n\$luster_browse_by_category = true;\nrequire __DIR__ . '/show-fanatically-joined.php';\n",
            // Unit 6-4c: the "latest" boxes.
            'latest-owned.php' => "<?php\nrequire __DIR__ . '/show-fanatically-latest-owned.php';\n",
            'latest-joined.php' => "<?php\nrequire __DIR__ . '/show-fanatically-latest-joined.php';\n",
            'stats-extended.php' => "<?php\n\$fanatically_listing_id = 7;\necho '[A]';\nrequire __DIR__ . '/show-fanatically-stats-extended.php';\necho '[B]';\n",
            // Unit 6-5: the head file inside a real <head>, then the values it left, and What Is.
            'head.php'         => sprintf($head, '$fanatically_listing_id = 8;'),
            'head-off.php'     => sprintf($head, '$fanatically_listing_id = 8; $luster_head_tags = false;'),
            'head-missing.php' => sprintf($head, '$fanatically_listing_id = 99;'),
            'whatis.php'       => "<?php\nrequire __DIR__ . '/show-fanatically-whatis.php';\n",
            // Unit 6-6: the KIM page, with the setup line (it has a form).
            'kim.php'          => $setupLine . "<?php\nrequire __DIR__ . '/show-fanatically-kim.php';\n",
            'kim-capped.php'   => $setupLine . "<?php\n\$luster_kim_group_limit = 1;\nrequire __DIR__ . '/show-fanatically-kim.php';\n",
            'kim-listing.php'  => $setupLine . "<?php\n\$fanatically_listing_id = 7;\nrequire __DIR__ . '/show-fanatically-kim.php';\n",
        ];

        foreach ($pages as $name => $php) {
            file_put_contents($folder . '/' . $name, $php);
        }
    }

    /**
     * Downloads a set's bridge ZIP from the admin and unpacks it into a folder of
     * the site. $query is the address's query, like '?via=<Source ID>'.
     */
    private static function unpack(Report $report, LusterSite $site, string $set, string $folderName, string $query = ''): ?string
    {
        $page = $site->browser->get('/public/admin/compat-bridge/' . $set . $query);
        if (!$report->check("The {$set} bridge ZIP downloads" . ($query !== '' ? " with {$query}" : ''), $page->status === 200 && str_starts_with($page->body, "PK"), $page->excerpt(300))) {
            return null;
        }

        $zipFile = $site->root . '/' . $folderName . '.zip';
        $folder  = $site->root . '/' . $folderName;
        file_put_contents($zipFile, $page->body);

        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException("The {$set} bridge ZIP doesn't open.");
        }
        $zip->extractTo($folder);
        $zip->close();
        unlink($zipFile);

        $bridge = (string) file_get_contents($folder . '/luster-bridge.php');
        $report->check(
            "The {$set} bridge ZIP fills in LUSTER_PATH",
            str_contains($bridge, var_export(str_replace('\\', '/', $site->root), true)) && !str_contains($bridge, '%%LUSTER_PATH%%'),
        );

        return $folder;
    }

    private static function addListing(Report $report, LusterSite $site, string $title = 'Dogs', string $status = 'current'): ?int
    {
        $subject = 'Bridge Check ' . $title;
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject'      => $subject,
            'title'        => $title,
            'url'          => 'https://example.com/' . strtolower($title) . '/',
            'email'        => 'owner@example.com',
            'status'       => $status,
            'listing_type' => 'listing',
            'opened'       => '2024-04-06',
            'description'  => 'Another listing for the bridge check.',
        ]);

        $id = $site->value('SELECT listingid FROM owned WHERE subject = ?', [$subject]);
        if (!$report->check("A listing for the bridge pages: {$title}, {$status}", $id !== false, $page->excerpt())) {
            return null;
        }

        return (int) $id;
    }
}
