<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use Luster\Import\TemplateRescueScope;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ListingSuccessMessage;
use Luster\Support\SampleTemplateData;

/**
 * Proves every token TemplateContracts says a page template fills really is filled.
 *
 * Importers may only save a translated template when every token left in it is on its
 * destination's list, so a wrong list would let a template through that shows a token
 * on the page as typed. For each page template this saves one holding every listed
 * token (plus what it needs to be drawn at all, and a marker), opens the real embed,
 * and checks the marker is there and none of the tokens are. Then it puts back what
 * was saved before.
 *
 * Runs after PagesCheck, whose rows (affiliates, codes, a joined listing, the wishlist
 * add-on) give the list templates something to draw.
 */
final class TemplateContractsCheck
{
    /**
     * Which embed draws each page template, where the template is saved, and anything
     * the address needs. The Joined embed waits for a category before it lists anything.
     * The affiliates and codes embeds draw the collective page with no listing (0), so
     * their collective templates are drawn that way ('collective_page').
     */
    private const PAGES = [
        'stats_template'              => ['embed' => 'stats',            'scope' => 'listing',    'query' => ''],
        'collective_stats_template'   => ['embed' => 'collective-stats', 'scope' => 'collective', 'query' => ''],
        'owned_template'              => ['embed' => 'owned',            'scope' => 'collective', 'query' => ''],
        'past_owned_template'         => ['embed' => 'owned',            'scope' => 'collective', 'query' => '&cat=__past__'],
        'joined_template'             => ['embed' => 'joined',           'scope' => 'collective', 'query' => '&cat=all'],
        'affiliates_section_template' => ['embed' => 'affiliates',       'scope' => 'listing',    'query' => ''],
        'codes_template'              => ['embed' => 'codes',            'scope' => 'listing',    'query' => ''],
        'collective_affiliates_section_template' => ['embed' => 'affiliates', 'scope' => 'collective', 'query' => '', 'collective_page' => true],
        'collective_codes_template'   => ['embed' => 'codes',            'scope' => 'collective', 'query' => '', 'collective_page' => true],
        'wishlist_template'           => ['embed' => 'wishlist',         'scope' => 'collective', 'query' => ''],
        'join_form_template'          => ['embed' => 'join',             'scope' => 'listing',    'query' => ''],
        'update_form_template'        => ['embed' => 'update',           'scope' => 'listing',    'query' => ''],
        'reset_form_template'         => ['embed' => 'reset',            'scope' => 'listing',    'query' => ''],
        // Unit 6-7: the KIM list's grouped view and one listing's sign-ups. 'shows' is what a
        // row must show, so the sign-up's own values are proven filled inside the member loop.
        'collective_kim_list_grouped_template' => ['embed' => 'kim', 'scope' => 'collective', 'query' => '&kim_group=1', 'collective_page' => true,
            'shows' => '[Contract Kim]'],
        'collective_kim_list_subject_template' => ['embed' => 'kim', 'scope' => 'collective', 'query' => '&kim_subject=1', 'shows' => '[Contract Kim]'],
    ];

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Imported templates only use tokens their pages fill');

        $listed = array_keys(TemplateContracts::pages());
        // The Success Message has no embed of its own (checkSuccessMessage()).
        $drawn  = [...array_keys(self::PAGES), 'success_template'];
        sort($listed);
        sort($drawn);
        $report->check('every page template with a contract is checked here', $listed === $drawn,
            'listed: ' . implode(', ', $listed) . '; checked: ' . implode(', ', $drawn));

        $listing = (int) $ids['listing'];
        $needs   = TemplateContracts::pages();

        // The collective pages get an affiliate and a code of their own to draw, a
        // picture affiliate among them, removed afterwards.
        $pdo = $site->pdo();
        $pdo->exec("INSERT INTO lstr_affiliates (fanlisting_id, name, url, image, sort_order) VALUES (NULL, 'Coll Friend', 'https://example.com/coll/', NULL, 1)");
        $collective = ['affiliates' => [(int) $pdo->lastInsertId()], 'codes' => []];
        $pdo->exec("INSERT INTO lstr_affiliates (fanlisting_id, name, url, image, sort_order) VALUES (NULL, 'Coll Pic & Co', 'https://example.com/coll-pic/', 'coll-pic.gif', 2)");
        $collective['affiliates'][] = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO lstr_codes (fanlisting_id, filename, width, height, status) VALUES (NULL, 'coll-code.gif', 88, 31, 'approved')");
        $collective['codes'][] = (int) $pdo->lastInsertId();
        // A closed listing for the Past view (no subject, no category, no opened date),
        // sharing the main listing's member table.
        $memberTable = (string) ($site->rows('SELECT dbtable FROM owned WHERE listingid = ?', [$listing])[0]['dbtable'] ?? '');
        $pdo->prepare("INSERT INTO owned (title, subject, url, status, dbtable, additional) VALUES ('Past One', '', 'https://example.com/past-one/', 0, ?, '')")->execute([$memberTable]);
        $pastListing = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES (?, 'closed')")->execute([$pastListing]);
        // An approved KIM sign-up, so both KIM views have a row to draw.
        $pdo->prepare("INSERT INTO lstr_kim_members (fanlisting_id, name, email, url, password, pending) VALUES (?, 'Contract Kim', 'contract-kim@example.com', 'https://example.com/kim/', 'x', 0)")
            ->execute([$listing]);
        $kimMember = (int) $pdo->lastInsertId();

        try {
            foreach (self::PAGES as $key => $where) {
                if (!isset($needs[$key])) {
                    continue;
                }
                $tokens = TemplateContracts::tokens($key) ?? [];
                $rows   = TemplateContracts::rowTokens($key);
                $marker = 'contract-check-' . str_replace('_', '-', $key);
                $before = self::save($site, $key, $where['scope'], $listing, self::templateFor($marker, $tokens, $needs[$key], $rows));
                try {
                    $page = $site->browser->get('/embed-host.php?embed=' . $where['embed'] . '&listing=' . (empty($where['collective_page']) ? $listing : 0) . $where['query']);
                } finally {
                    self::save($site, $key, $where['scope'], $listing, $before);
                }

                // The row loop's own tokens too, drawn inside the loop (the page has a row to draw).
                $tokens = array_merge($tokens, $rows['tokens'] ?? []);
                $left   = array_values(array_filter($tokens, static fn(string $token): bool => str_contains($page->body, $token)));
                $report->check($key . ': its page draws the saved template', str_contains($page->body, $marker), $page->excerpt());
                $report->check($key . ': every token on its list is filled (' . count($tokens) . ')', $left === [], 'left as typed: ' . implode(' ', $left));
                if ($rows !== null) {
                    $report->check($key . ': its row loop drew a row', str_contains($page->body, '<span>row</span>'), $page->excerpt());
                }
                if (isset($where['shows'])) {
                    $report->check($key . ': a row shows ' . $where['shows'], str_contains($page->body, $where['shows']), $page->excerpt());
                }
            }

            self::checkOwnedNames($report, $site, $listing);
            self::checkStatsValues($report, $site, $listing);
            self::checkSubjectOrTitle($report, $site, $listing);
            self::checkFormWrappers($report, $site, $listing);
            self::checkCodesPage($report, $site, $listing);
            self::checkAffiliatesPage($report, $site, $listing);
            self::checkCollectivePages($report, $site, $listing);
            self::checkOwnedPages($report, $site, $listing, $pastListing);
            self::checkJoinedPage($report, $site);
            self::checkWishlistPage($report, $site);
            self::checkSuccessMessage($report, $site, $listing);
            self::checkPinsRenderTheSame($report, $site, $listing);
            TemplateCatalogCheck::run($report, $site, $listing);
        } finally {
            $pdo->prepare('DELETE FROM lstr_kim_members WHERE id = ?')->execute([$kimMember]);
            $pdo->prepare('DELETE FROM lstr_listing_lifecycle WHERE fanlisting_id = ?')->execute([$pastListing]);
            $pdo->prepare('DELETE FROM owned WHERE listingid = ?')->execute([$pastListing]);
            foreach ($collective['affiliates'] as $id) {
                $pdo->prepare('DELETE FROM lstr_affiliates WHERE id = ?')->execute([$id]);
            }
            foreach ($collective['codes'] as $id) {
                $pdo->prepare('DELETE FROM lstr_codes WHERE id = ?')->execute([$id]);
            }
        }

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    /**
     * Fanatically's newest/random owned "name" is the subject, or the title when the
     * subject is blank. A token being filled isn't enough here: Luster's
     * {owned_newest_subject} is filled with nothing then. So whatever the importer does
     * with a collective stats template using the name, the page must never show
     * something else: the template stays a manual copy, or what it saves draws that same
     * name. Drawn with every active listing given a filled subject, then a blank one
     * (titles and addresses made unique, so the link says which listing was picked),
     * and all of it put back afterwards.
     */
    private static function checkOwnedNames(Report $report, LusterSite $site, int $listing): void
    {
        $original = $site->rows('SELECT listingid, title, subject, url FROM owned WHERE status = 2');
        $report->check('owned names: there is an active listing to draw', $original !== []);

        $translator = new FanaticallyTemplateTranslator();
        $set        = $site->pdo()->prepare('UPDATE owned SET title = :title, subject = :subject, url = :url WHERE listingid = :id');

        try {
            foreach (['a filled subject' => true, 'a blank subject' => false] as $state => $filled) {
                $names = [];
                foreach ($original as $row) {
                    $id      = (int) $row['listingid'];
                    $title   = 'Name Check Title ' . $id;
                    $subject = $filled ? 'Name Check Subject ' . $id : '';
                    $set->execute(['title' => $title, 'subject' => $subject, 'url' => 'https://example.com/name-check-' . $id . '/', 'id' => $id]);
                    $names[$id] = $subject !== '' ? $subject : $title;
                }

                foreach (['newest', 'random'] as $which) {
                    $token  = '{' . $which . '_owned_name}';
                    $source = '<p>name-check</p><a href="{' . $which . '_owned_url}">' . $token . '</a>';
                    $result = $translator->translate('templates/display/collective-stats.php', 'display', $source);
                    $what   = $which . ' owned name, listings with ' . $state;

                    if (!$result->importable) {
                        $report->check($what . ': left as a manual copy', in_array($token, $result->unmappedTokens, true),
                            'unmapped: ' . implode(' ', $result->unmappedTokens) . '; reason: ' . (string) $result->manualOnlyReason);
                        continue;
                    }

                    $before = self::save($site, 'collective_stats_template', 'collective', $listing, $result->translatedContent);
                    try {
                        $page = $site->browser->get('/embed-host.php?embed=collective-stats&listing=' . $listing);
                    } finally {
                        self::save($site, 'collective_stats_template', 'collective', $listing, $before);
                    }

                    $found    = preg_match('~<a href="https://example\.com/name-check-(\d+)/">(.*?)</a>~s', $page->body, $m) === 1;
                    $expected = $found ? ($names[(int) $m[1]] ?? null) : null;
                    $report->check($what . ': shows the subject, or the title when the subject is blank',
                        $found && $expected !== null && $m[2] === $expected,
                        $found ? 'showed "' . $m[2] . '", Fanatically shows "' . (string) $expected . '"' : $page->excerpt());
                }
            }
        } finally {
            foreach ($original as $row) {
                $set->execute(['title' => $row['title'], 'subject' => $row['subject'], 'url' => $row['url'], 'id' => (int) $row['listingid']]);
            }
        }
    }

    /**
     * The Stats tokens added for Fanatically's Stats must draw the right values,
     * not just something: the description (escaped), the approving network as a
     * link to the saved approval page, the site's name, address and owner from
     * Settings, and each "only when" condition both ways, checked against the value
     * it stands for. Drawn with everything set, then with nothing, and all of it put
     * back afterwards.
     */
    private static function checkStatsValues(Report $report, LusterSite $site, int $listing): void
    {
        $e      = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $config = $site->config();
        $tpl    = "<p>values-check</p>\n[D:{if_listing_description}{listing_description}{/if_listing_description}]"
            . "[A:{approved_by_link}][S:{if_site_name}{site_name}|{site_url}|{owner_name}{/if_site_name}]"
            . "[O:{if_stat_opened}yes{/if_stat_opened}|{stat_opened}][U:{if_stat_updated}yes{/if_stat_updated}|{stat_updated}]"
            . "[N:{if_stat_newmembers}yes{/if_stat_newmembers}|{stat_newmembers}]";

        $pdo          = $site->pdo();
        $beforeTpl    = self::save($site, 'stats_template', 'listing', $listing, $tpl); // makes the settings row if needed
        $settings     = $site->rows('SELECT description, approved_by, approval_url FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$listing])[0];
        $opened       = $site->value('SELECT opened FROM owned WHERE listingid = ?', [$listing]);
        $setSettings  = $pdo->prepare('UPDATE lstr_fanlisting_settings SET description = :d, approved_by = :a, approval_url = :u WHERE fanlisting_id = :id');
        $setOpened    = $pdo->prepare('UPDATE owned SET opened = :o WHERE listingid = :id');

        $states = [
            'everything set' => ['d' => 'Values <check> & co', 'a' => 'tfl', 'u' => 'https://example.com/approved?x=1&y=2', 'o' => '2020-01-15'],
            'nothing set'    => ['d' => '', 'a' => '', 'u' => '', 'o' => null],
        ];
        try {
            foreach ($states as $state => $v) {
                $setSettings->execute(['d' => $v['d'], 'a' => $v['a'], 'u' => $v['u'], 'id' => $listing]);
                $setOpened->execute(['o' => $v['o'], 'id' => $listing]);
                $page = $site->browser->get('/embed-host.php?embed=stats&listing=' . $listing);

                $part     = static fn(string $tag): ?string => preg_match('~\[' . $tag . ':(.*?)\]~s', $page->body, $m) === 1 ? $m[1] : null;
                $link     = $v['a'] === 'tfl' ? '<a href="' . $e($v['u']) . '">The Fanlistings Network</a>' : '';
                $siteLine = $e((string) $config->get('site_name', '')) . '|' . $e((string) $config->get('site_url', '')) . '|' . $e((string) $config->get('owner_name', ''));

                $report->check("stats values, {$state}: the description, escaped", $part('D') === $e($v['d']), (string) $part('D') . ' | ' . $page->excerpt());
                $report->check("stats values, {$state}: the approving network as a link", $part('A') === $link, (string) $part('A'));
                $report->check("stats values, {$state}: the site's name, address and owner", $part('S') === $siteLine, (string) $part('S'));
                // Each block shows exactly when its value isn't the page's "nothing" word.
                foreach (['O' => 'Unknown', 'U' => 'N/A', 'N' => ''] as $tag => $nothing) {
                    $pieces = explode('|', (string) $part($tag), 2);
                    $shown  = $pieces[0] === 'yes';
                    $value  = $pieces[1] ?? '';
                    $report->check("stats values, {$state}: {$tag} shows only when its value is there", $part($tag) !== null && $shown === ($value !== $nothing), (string) $part($tag));
                }
                $report->check("stats values, {$state}: the opened date's block follows the listing", str_starts_with((string) $part('O'), $v['o'] === null ? '|' : 'yes|'), (string) $part('O'));
            }
        } finally {
            $setSettings->execute(['d' => $settings['description'], 'a' => $settings['approved_by'], 'u' => $settings['approval_url'], 'id' => $listing]);
            $setOpened->execute(['o' => $opened, 'id' => $listing]);
            self::save($site, 'stats_template', 'listing', $listing, $beforeTpl);
        }

        // The collective Stats page fills the same three from Settings.
        $before = self::save($site, 'collective_stats_template', 'collective', $listing, '<p>values-check</p>[S:{if_site_name}{site_name}|{site_url}|{owner_name}{/if_site_name}]');
        try {
            $page = $site->browser->get('/embed-host.php?embed=collective-stats&listing=' . $listing);
        } finally {
            self::save($site, 'collective_stats_template', 'collective', $listing, $before);
        }
        $expected = '[S:' . $e((string) $config->get('site_name', '')) . '|' . $e((string) $config->get('site_url', '')) . '|' . $e((string) $config->get('owner_name', '')) . ']';
        $report->check("collective stats values: the site's name, address and owner", str_contains($page->body, $expected), $page->excerpt());
    }

    /**
     * Fanatically's Stats {subject} shows the title when the subject is blank, and
     * a Luster listing's subject can still be blank (an import that kept the
     * listing as it was, or a site-wide template). So a translated Stats page must
     * say "Fanlisting for Moon", never "Fanlisting for ", on the live page and in
     * the listing's Preview, without the saved subject being filled in. Drawn with
     * a subject, then a blank one, and all of it put back afterwards.
     */
    private static function checkSubjectOrTitle(Report $report, LusterSite $site, int $listing): void
    {
        $e      = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $result = (new FanaticallyTemplateTranslator())->translate('templates/display/stats.php', 'display', '<p>subject-check</p>[F:Fanlisting for {subject}]');
        if (!$report->check('subject or title: a Stats page using {subject} comes over', $result->importable,
            'unmapped: ' . implode(' ', $result->unmappedTokens) . '; reason: ' . (string) $result->manualOnlyReason)) {
            return;
        }

        $original = $site->rows('SELECT title, subject FROM owned WHERE listingid = ?', [$listing])[0];
        $set      = $site->pdo()->prepare('UPDATE owned SET title = :t, subject = :s WHERE listingid = :id');
        $title    = 'Moon & Stars';
        $before   = self::save($site, 'stats_template', 'listing', $listing, $result->translatedContent);

        try {
            foreach (['a subject' => 'Sailor <Moon>', 'a blank subject' => ''] as $state => $subject) {
                $set->execute(['t' => $title, 's' => $subject, 'id' => $listing]);
                $expected = '[F:Fanlisting for ' . $e($subject !== '' ? $subject : $title) . ']';

                $page = $site->browser->get('/embed-host.php?embed=stats&listing=' . $listing);
                $report->check("subject or title, {$state}: the live page names the listing", str_contains($page->body, $expected),
                    'wanted ' . $expected . ' | ' . $page->excerpt());

                // The Preview of the same template from the listing's Templates tab.
                $site->browser->get('/public/admin/listings/' . $listing . '/edit');
                $preview = $site->browser->post('/public/admin/listings/' . $listing . '/templates/preview', [
                    'template_type' => 'stats',
                    'template_html' => $result->translatedContent,
                ]);
                $report->check("subject or title, {$state}: the Preview names the listing the same way", str_contains($preview->body, $expected),
                    'wanted ' . $expected . ' | ' . $preview->excerpt());

                $saved = (string) $site->value('SELECT subject FROM owned WHERE listingid = ?', [$listing]);
                $report->check("subject or title, {$state}: the saved subject is left as it was", $saved === $subject, 'saved: "' . $saved . '"');
            }
        } finally {
            $set->execute(['t' => $original['title'], 's' => $original['subject'], 'id' => $listing]);
            self::save($site, 'stats_template', 'listing', $listing, $before);
        }
    }

    /**
     * A Join, Update or Lost Password page the owner changed in Fanatically comes
     * over with Luster's own form where {form} was. Saved and drawn through the
     * real embed (the form only, never sent), each must show the owner's design,
     * every box Luster needs and its button inside one form, no token as typed,
     * and none of the success message that was taken out. Put back afterwards.
     */
    private static function checkFormWrappers(Report $report, LusterSite $site, int $listing): void
    {
        $e     = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = (string) $site->value('SELECT title FROM owned WHERE listingid = ?', [$listing]);
        $pages = [
            'join'   => ['file' => 'join.php',     'key' => 'join_form_template',   'embed' => 'join',   'boxes' => ['name', 'email', 'country', 'captcha_answer']],
            'update' => ['file' => 'update.php',   'key' => 'update_form_template', 'embed' => 'update', 'boxes' => ['email', 'password']],
            'reset'  => ['file' => 'lostpass.php', 'key' => 'reset_form_template',  'embed' => 'reset',  'boxes' => ['email']],
        ];

        $translator = new FanaticallyTemplateTranslator();
        foreach ($pages as $what => $p) {
            // Like Fanatically's own file: notes in a comment (naming {form} too), the
            // success message, and the form inside {if_form}, with the owner's heading.
            $source = "<!-- notes: {form} is the form -->\n<div class=\"mine-{$what}\">{if_success}<p>success-text-{$what}</p>{/if_success}"
                . "{if_form}<h3>form-check-{$what}: {title}</h3>{form}{/if_form}</div>";
            $result = $translator->translate('templates/display/' . $p['file'], 'display', $source);
            if (!$report->check("form pages, {$what}: a changed Fanatically page comes over", $result->importable,
                'unmapped: ' . implode(' ', $result->unmappedTokens) . '; reason: ' . (string) $result->manualOnlyReason)) {
                continue;
            }

            $before = self::save($site, $p['key'], 'listing', $listing, $result->translatedContent);
            try {
                $page = $site->browser->get('/embed-host.php?embed=' . $p['embed'] . '&listing=' . $listing);
            } finally {
                self::save($site, $p['key'], 'listing', $listing, $before);
            }
            $body  = $page->body;
            $lower = strtolower($body);

            $report->check("form pages, {$what}: the owner's design is drawn",
                str_contains($body, '<div class="mine-' . $what . '"><h3>form-check-' . $what . ': ' . $e($title) . '</h3>'), $page->excerpt());
            $report->check("form pages, {$what}: the success message taken out isn't there", !str_contains($body, 'success-text-'), $page->excerpt());

            $forms = substr_count($lower, '<form');
            $report->check("form pages, {$what}: there's exactly one form", $forms === 1 && substr_count($lower, '</form>') === 1,
                $forms . ' forms | ' . $page->excerpt());
            $start  = strpos($lower, '<form');
            $end    = strpos($lower, '</form>');
            $inside = ($start !== false && $end !== false && $end > $start) ? substr($body, $start, $end - $start) : '';

            $missing = array_values(array_filter($p['boxes'], static fn(string $box): bool => !str_contains($inside, 'name="' . $box . '"')));
            $report->check("form pages, {$what}: every box Luster needs is inside the form", $missing === [], 'missing: ' . implode(', ', $missing));
            $report->check("form pages, {$what}: its button is inside the form", str_contains($inside, '<button type="submit"'), $page->excerpt());

            preg_match_all('/\{\/?\w+\}/', $source . $result->translatedContent, $tokens);
            $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($body, $t))));
            $report->check("form pages, {$what}: no token is left as typed", $left === [], 'left: ' . implode(' ', $left));
        }
    }

    /**
     * A codes page the owner changed in Fanatically comes over with Luster's codes
     * list, "no codes yet" message and donation pieces in place of Fanatically's.
     * Saved and drawn through the real embed, it must show the owner's line with the
     * listing's address and name, each of the listing's codes exactly once, at most
     * one donation form, and no token as typed. The listing's Preview, the Global
     * Templates Preview and the collective codes Preview must fill the same page
     * tokens (the live page always did; the Previews didn't fill {site_name}).
     * Put back afterwards.
     */
    private static function checkCodesPage(Report $report, LusterSite $site, int $listing): void
    {
        $e      = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $source = "<!-- notes: {codes_list} is the list -->\n<div class=\"mine-codes\">"
            . '<p>codes-check: <a href="{listing_url}">{subject}</a> by {title}</p>'
            . '{size_nav}{codes_list}{no_codes}{pagination}{donation_button}{donation_form}</div>';
        $result = (new FanaticallyTemplateTranslator())->translate('templates/display/codes.php', 'display', $source);
        if (!$report->check('codes page: a changed Fanatically codes page comes over', $result->importable,
            'unmapped: ' . implode(' ', $result->unmappedTokens) . '; reason: ' . (string) $result->manualOnlyReason)) {
            return;
        }

        $row     = $site->rows('SELECT title, subject, url FROM owned WHERE listingid = ?', [$listing])[0];
        $subject = trim((string) $row['subject']) !== '' ? (string) $row['subject'] : (string) $row['title'];
        $line    = '<p>codes-check: <a href="' . $e((string) $row['url']) . '">' . $e($subject) . '</a> by ' . $e((string) $row['title']) . '</p>';
        $files   = array_column($site->rows("SELECT filename FROM lstr_codes WHERE fanlisting_id = ? AND status = 'approved'", [$listing]), 'filename');
        $report->check('codes page: the listing has codes to draw', $files !== []);

        $before = self::save($site, 'codes_template', 'listing', $listing, $result->translatedContent);
        try {
            $page = $site->browser->get('/embed-host.php?embed=codes&listing=' . $listing);
        } finally {
            self::save($site, 'codes_template', 'listing', $listing, $before);
        }

        $report->check("codes page: the owner's line has the listing's address and name", str_contains($page->body, $line), 'wanted ' . $line . ' | ' . $page->excerpt());
        $counts = [];
        foreach ($files as $file) {
            $counts[$file] = substr_count($page->body, 'codes/' . $file . '"');
        }
        $report->check('codes page: each code is listed exactly once', $counts !== [] && array_unique(array_values($counts)) === [1], json_encode($counts));
        $report->check('codes page: no more than one donation form', substr_count(strtolower($page->body), '<form') <= 1, $page->excerpt());
        preg_match_all('/\{\/?\w+\}/', $source . $result->translatedContent, $tokens);
        $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($page->body, $t))));
        $report->check('codes page: no token is left as typed', $left === [], 'left: ' . implode(' ', $left));

        // The three Previews fill the page tokens the way the live page does.
        $tpl     = '<p>preview-check: <a href="{listing_url}">{listing_subject_or_title}</a> by {listing_title} / {site_name}</p>{each_code}{/each_code}';
        $siteName = (string) $site->config()->get('site_name', '') ?: 'Collective';
        $previews = [
            'the listing\'s Preview' => [
                '/public/admin/listings/' . $listing . '/templates/preview', 'codes',
                '<p>preview-check: <a href="' . $e((string) $row['url']) . '">' . $e($subject) . '</a> by ' . $e((string) $row['title']) . ' / ' . $e((string) $row['title']) . '</p>',
            ],
            'the Global Templates Preview' => [
                '/public/admin/listings/global-templates/preview', 'codes',
                '<p>preview-check: <a href="' . $e(SampleTemplateData::LISTING_URL) . '">' . $e(SampleTemplateData::LISTING_SUBJECT) . '</a> by '
                    . $e(SampleTemplateData::LISTING_TITLE) . ' / ' . $e(SampleTemplateData::LISTING_TITLE) . '</p>',
            ],
            'the collective codes Preview' => [
                '/public/admin/collective/templates/preview', 'collective_codes',
                '<p>preview-check: <a href="">' . $e($siteName) . '</a> by ' . $e($siteName) . ' / ' . $e($siteName) . '</p>',
            ],
        ];
        foreach ($previews as $what => [$path, $type, $wanted]) {
            $site->browser->get('/public/admin/listings/' . $listing . '/edit');
            $preview = $site->browser->post($path, ['template_type' => $type, 'template_html' => $tpl]);
            $report->check("codes page: {$what} fills the page tokens", str_contains($preview->body, $wanted), 'wanted ' . $wanted . ' | ' . $preview->excerpt());
        }
    }

    /**
     * A Fanatically affiliates page and its affiliate-item.php, both changed, come
     * over joined into one template. Saved and drawn through the real embed and the
     * listing's Preview, every affiliate of the listing shows exactly once, the one
     * with a picture as Fanatically's whole <img> ({aff_image}, its name escaped) and
     * the one without as a text link; the "none yet" message doesn't show; the apply
     * form is there at most once; and no token is left as typed. A picture affiliate
     * is added for this and removed afterwards, with the template put back.
     */
    private static function checkAffiliatesPage(Report $report, LusterSite $site, int $listing): void
    {
        $e    = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $page = "<!-- notes: {affiliates} is the list -->\n<div class=\"mine-aff\"><p>aff-check</p>"
            . '{if_affiliates}{affiliates}{/if_affiliates}{if_no_affiliates}{no_affiliates}{/if_no_affiliates}{apply_button}{apply_form}</div>';
        $item = '<span class="aff">{if_image}<a href="{affiliate_url}">{affiliate_image}</a>{/if_image}'
            . '{if_text}<a href="{affiliate_url}">{affiliate_name}</a>{/if_text}</span>';
        $result = (new FanaticallyTemplateTranslator())->composeAffiliates($page, $item);
        if (!$report->check('affiliates page: a changed page and item come over as one template', $result->importable,
            'unmapped: ' . implode(' ', $result->unmappedTokens) . '; reason: ' . (string) $result->manualOnlyReason)) {
            return;
        }

        $pdo = $site->pdo();
        $pdo->prepare("INSERT INTO lstr_affiliates (fanlisting_id, name, url, image, sort_order) VALUES (?, 'Pic Friend & Co', 'https://example.com/pic/', 'pic.gif', 2)")->execute([$listing]);
        $picId  = (int) $pdo->lastInsertId();
        $before = self::save($site, 'affiliates_section_template', 'listing', $listing, $result->translatedContent);
        try {
            $affiliates = $site->rows("SELECT name, url, image FROM lstr_affiliates WHERE fanlisting_id = ? AND active = 1 AND status = 'approved' AND pending = 0", [$listing]);
            $report->check('affiliates page: the listing has a picture and a text affiliate', count($affiliates) >= 2, (string) count($affiliates));

            $site->browser->get('/public/admin/listings/' . $listing . '/edit');
            $drawn = [
                'the live page' => $site->browser->get('/embed-host.php?embed=affiliates&listing=' . $listing),
                'the Preview'   => $site->browser->post('/public/admin/listings/' . $listing . '/templates/preview', [
                    'template_type' => 'affiliates_section',
                    'template_html' => $result->translatedContent,
                ]),
            ];
        } finally {
            self::save($site, 'affiliates_section_template', 'listing', $listing, $before);
            $pdo->prepare('DELETE FROM lstr_affiliates WHERE id = ?')->execute([$picId]);
        }

        preg_match_all('/\{\/?\w+\}/', $page . $item . $result->translatedContent, $tokens);
        foreach ($drawn as $where => $shown) {
            $body = $shown->body;
            // The Preview draws the page with the listing's affiliates, then again with
            // none ("Empty State"). Each part is checked for what it should show.
            if ($where === 'the Preview') {
                $split = strpos($body, 'Empty State');
                $empty = $split === false ? '' : substr($body, $split);
                $body  = $split === false ? $body : substr($body, 0, $split);
                $report->check('affiliates page, the Preview with none: the "none yet" message, and no affiliates',
                    str_contains($empty, 'No affiliates yet.') && !str_contains($empty, 'href="https://example.com/pic/"'), $shown->excerpt());
            }
            $report->check("affiliates page, {$where}: the owner's design is drawn", str_contains($body, '<div class="mine-aff"><p>aff-check</p>'), $shown->excerpt());
            $counts = [];
            foreach ($affiliates as $affiliate) {
                $counts[(string) $affiliate['name']] = substr_count($body, 'href="' . $e((string) $affiliate['url']) . '"');
            }
            $report->check("affiliates page, {$where}: each affiliate shows exactly once", array_unique(array_values($counts)) === [1], json_encode($counts));
            $report->check("affiliates page, {$where}: a picture is Fanatically's whole <img>, its name escaped",
                preg_match('~<a href="https://example\.com/pic/"><img src="[^"]*pic\.gif" alt="Pic Friend &amp; Co"></a>~', $body) === 1, $shown->excerpt());
            $report->check("affiliates page, {$where}: one without a picture is a text link",
                str_contains($body, '<a href="https://example.com/friend/">A Friend</a>'), $shown->excerpt());
            $report->check("affiliates page, {$where}: the \"none yet\" message doesn't show", !str_contains($body, 'No affiliates yet.'), $shown->excerpt());
            $report->check("affiliates page, {$where}: the apply form is there at most once", substr_count($body, 'fl-affiliate-apply-form-wrap') <= 1, $shown->excerpt());
            $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($body, $t))));
            $report->check("affiliates page, {$where}: no token is left as typed", $left === [], 'left: ' . implode(' ', $left));
        }
    }

    /**
     * The collective affiliates and codes pages, from Fanatically's collective
     * versions or its site-wide ones (5B-3c): a joined affiliates page and a codes
     * page, saved as the collective templates and drawn through the real embeds with
     * no listing. Every collective affiliate shows exactly once (the picture as a
     * whole escaped <img>, the other as a text link), none of the listing's; each
     * collective code exactly once; the codes page's {subject} and {title} are the
     * website's name there and {listing_url} is empty (Star's S7); and no token is
     * left as typed. Put back afterwards.
     */
    private static function checkCollectivePages(Report $report, LusterSite $site, int $listing): void
    {
        $e          = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $translator = new FanaticallyTemplateTranslator();
        $page       = '<div class="coll-aff"><p>coll-aff-check</p>{if_affiliates}{affiliates}{/if_affiliates}{if_no_affiliates}{no_affiliates}{/if_no_affiliates}{apply_button}{apply_form}</div>';
        $item       = '<span class="aff">{if_image}<a href="{affiliate_url}">{affiliate_image}</a>{/if_image}'
            . '{if_text}<a href="{affiliate_url}">{affiliate_name}</a>{/if_text}</span>';
        $codes      = '<div class="coll-codes"><p>coll-codes-check: <a href="{listing_url}">{subject}</a> at {title}</p>'
            . '{size_nav}{codes_list}{no_codes}{pagination}{donation_button}{donation_form}</div>';
        $affResult   = $translator->composeAffiliates($page, $item, 'the collective-affiliates.php', 'the collective-affiliate-item.php');
        $codesResult = $translator->translate('templates/display/codes.php', 'display', $codes);
        if (!$report->check('collective pages: a changed affiliates page and codes page come over', $affResult->importable && $codesResult->importable,
            (string) $affResult->manualOnlyReason . ' / ' . (string) $codesResult->manualOnlyReason)) {
            return;
        }

        $beforeAff   = self::save($site, 'collective_affiliates_section_template', 'collective', $listing, $affResult->translatedContent);
        $beforeCodes = self::save($site, 'collective_codes_template', 'collective', $listing, $codesResult->translatedContent);
        try {
            $affPage   = $site->browser->get('/embed-host.php?embed=affiliates&listing=0');
            $codesPage = $site->browser->get('/embed-host.php?embed=codes&listing=0');
        } finally {
            self::save($site, 'collective_affiliates_section_template', 'collective', $listing, $beforeAff);
            self::save($site, 'collective_codes_template', 'collective', $listing, $beforeCodes);
        }

        $body = $affPage->body;
        $report->check("collective affiliates: the owner's design is drawn", str_contains($body, '<div class="coll-aff"><p>coll-aff-check</p>'), $affPage->excerpt());
        $mine = $site->rows('SELECT url FROM lstr_affiliates WHERE fanlisting_id IS NULL AND active = 1 AND pending = 0');
        $counts = [];
        foreach ($mine as $affiliate) {
            $counts[(string) $affiliate['url']] = substr_count($body, 'href="' . $e((string) $affiliate['url']) . '"');
        }
        $report->check('collective affiliates: each collective affiliate shows exactly once', $counts !== [] && array_unique(array_values($counts)) === [1], json_encode($counts));
        $theirs = $site->rows('SELECT url FROM lstr_affiliates WHERE fanlisting_id = ?', [$listing]);
        $shown  = array_values(array_filter($theirs, static fn(array $a): bool => str_contains($body, 'href="' . $e((string) $a['url']) . '"')));
        $report->check("collective affiliates: none of the listing's affiliates show", $shown === [], json_encode($shown));
        $report->check("collective affiliates: a picture is Fanatically's whole <img>, its name escaped",
            preg_match('~<a href="https://example\.com/coll-pic/"><img src="[^"]*coll-pic\.gif" alt="Coll Pic &amp; Co"></a>~', $body) === 1, $affPage->excerpt());
        $report->check('collective affiliates: one without a picture is a text link', str_contains($body, '<a href="https://example.com/coll/">Coll Friend</a>'), $affPage->excerpt());
        $report->check('collective affiliates: the apply form is there at most once', substr_count($body, 'fl-affiliate-apply-form-wrap') <= 1, $affPage->excerpt());

        $siteName = (string) $site->config()->get('site_name', '') ?: 'Collective';
        $line     = '<p>coll-codes-check: <a href="">' . $e($siteName) . '</a> at ' . $e($siteName) . '</p>';
        $report->check("collective codes: the owner's line has the website's name and no address", str_contains($codesPage->body, $line), 'wanted ' . $line . ' | ' . $codesPage->excerpt());
        $files  = array_column($site->rows("SELECT filename FROM lstr_codes WHERE fanlisting_id IS NULL AND status = 'approved'"), 'filename');
        $counts = [];
        foreach ($files as $file) {
            $counts[$file] = substr_count($codesPage->body, 'codes/' . $file . '"');
        }
        $report->check('collective codes: each collective code is listed exactly once', $counts !== [] && array_unique(array_values($counts)) === [1], json_encode($counts));

        preg_match_all('/\{\/?\w+\}/', $page . $item . $codes . $affResult->translatedContent . $codesResult->translatedContent, $tokens);
        foreach (['collective affiliates' => $affPage, 'collective codes' => $codesPage] as $what => $drawn) {
            $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($drawn->body, $t))));
            $report->check("{$what}: no token is left as typed", $left === [], 'left: ' . implode(' ', $left));
        }
    }

    /**
     * Fanatically's owned page and past page, both drawn by one owned-listing-item.php
     * (5B-4a): composed, saved as the owned and past templates, and drawn through the
     * real owned embed's main view, All Listings and Past view. Each listing shows
     * exactly once, in its own status's loop: current rows with the member count
     * ({if_current}), others with their status label; a listing with no subject shows
     * its title; a row with no category or opened date shows neither; and no token is
     * left as typed. Put back afterwards.
     */
    private static function checkOwnedPages(Report $report, LusterSite $site, int $listing, int $pastListing): void
    {
        $e          = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $translator = new FanaticallyTemplateTranslator();
        $page       = '<div class="own-check">{if_listings}{content}{/if_listings}{if_no_listings}{no_listings}{/if_no_listings}</div>';
        $item       = '<p class="own-row">{listing_subject}|{listing_title}{if_current} [{member_count}]{/if_current}{if_not_current} ({status_label}){/if_not_current}'
            . '{if_categories} in {categories}{/if_categories}{if_opened_date} opened {opened_date}{/if_opened_date}</p>';
        $owned = $translator->composeOwned('owned', $page, $item);
        $past  = $translator->composeOwned('past', null, $item);
        if (!$report->check('owned pages: a changed owned page and item come over, and the past page from the item', $owned->importable && $past->importable,
            (string) $owned->manualOnlyReason . ' / ' . (string) $past->manualOnlyReason)) {
            return;
        }

        $beforeOwned = self::save($site, 'owned_template', 'collective', $listing, $owned->translatedContent);
        $beforePast  = self::save($site, 'past_owned_template', 'collective', $listing, $past->translatedContent);
        try {
            $drawn = [
                'the main view' => $site->browser->get('/embed-host.php?embed=owned&listing=0'),
                'All Listings'  => $site->browser->get('/embed-host.php?embed=owned&listing=0&cat=all'),
                'the Past view' => $site->browser->get('/embed-host.php?embed=owned&listing=0&cat=__past__'),
            ];
        } finally {
            self::save($site, 'owned_template', 'collective', $listing, $beforeOwned);
            self::save($site, 'past_owned_template', 'collective', $listing, $beforePast);
        }

        $current  = $site->rows('SELECT o.title FROM owned o WHERE o.status = 2 AND NOT EXISTS (SELECT 1 FROM lstr_listing_lifecycle ll WHERE ll.fanlisting_id = o.listingid)');
        $pastRow  = '<p class="own-row">Past One|Past One (Closed)</p>';
        $expected = [
            'the main view' => ['current' => true,  'past' => false],
            'All Listings'  => ['current' => true,  'past' => true],
            'the Past view' => ['current' => false, 'past' => true],
        ];
        preg_match_all('/\{\/?\w+\}/', $page . $item . $owned->translatedContent . $past->translatedContent, $tokens);
        foreach ($drawn as $where => $shown) {
            $body = $shown->body;
            if ($expected[$where]['current']) {
                $counts = [];
                foreach ($current as $row) {
                    $counts[(string) $row['title']] = substr_count($body, '|' . $e((string) $row['title']) . ' [');
                }
                $report->check("owned pages, {$where}: each current listing shows once, with its member count", $counts !== [] && array_unique(array_values($counts)) === [1], json_encode($counts));
                $report->check("owned pages, {$where}: the owner's design is drawn", str_contains($body, '<div class="own-check">'), $shown->excerpt());
            }
            $report->check("owned pages, {$where}: the closed listing " . ($expected[$where]['past'] ? 'shows once, with its label and its title for a subject' : "doesn't show"),
                substr_count($body, $pastRow) === ($expected[$where]['past'] ? 1 : 0), $shown->excerpt());
            $report->check("owned pages, {$where}: no current row has a status label", !str_contains($body, ' (Current)'), $shown->excerpt());
            $report->check("owned pages, {$where}: a row with no opened date (or a zero one) says none", !str_contains($body, ' opened </p>') && !str_contains($body, 'opened 0000-00-00'), $shown->excerpt());
            $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($body, $t))));
            $report->check("owned pages, {$where}: no token is left as typed", $left === [], 'left: ' . implode(' ', $left));
        }
    }

    /**
     * Fanatically's joined page (5B-4b), composed and saved as the Joined template,
     * drawn through the real joined embed: every visible joined listing once in each
     * of its two lists (Luster's own and the plain links); the Pending view drawing
     * the saved template with only the pending ones (Star's S8); a category with
     * nothing in it showing the empty state; and, with nothing saved, the Pending
     * view keeping its plain list. A pending joined listing is added for it and
     * removed afterwards, and the template put back.
     */
    private static function checkJoinedPage(Report $report, LusterSite $site): void
    {
        $e     = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $page  = '<div class="join-check">{if_current_listings}{current_content}{/if_current_listings}{content_list}'
            . '{if_no_listings}{no_listings}{/if_no_listings}<p>count {current_count}</p>'
            . '{if_pending_listings}<h2>Pending</h2>{pending_content}{/if_pending_listings}</div>';
        $result = (new FanaticallyTemplateTranslator())->composeJoined($page);
        if (!$report->check('joined page: a changed joined page comes over', $result->importable, (string) $result->manualOnlyReason)) {
            return;
        }

        $pdo = $site->pdo();
        $pdo->exec("INSERT INTO lstr_joined (name, url, category, date_joined, status, active) VALUES ('A Pending Joined', 'https://example.com/pending-joined/', 'Music', '2024-03-04', 'pending', 1)");
        $pendingId = (int) $pdo->lastInsertId();
        // What each view should list, read while the pending one is there.
        $names = [
            'All Listings'      => array_map('strval', array_column($site->rows('SELECT name FROM lstr_joined WHERE active = 1'), 'name')),
            'the Pending view'  => array_map('strval', array_column($site->rows("SELECT name FROM lstr_joined WHERE active = 1 AND status = 'pending'"), 'name')),
            'an empty category' => [],
        ];
        $before    = self::save($site, 'joined_template', 'collective', 0, $result->translatedContent);
        try {
            $drawn = [
                'All Listings'   => $site->browser->get('/embed-host.php?embed=joined&listing=0&cat=all'),
                'the Pending view' => $site->browser->get('/embed-host.php?embed=joined&listing=0&cat=__pending__'),
                'an empty category' => $site->browser->get('/embed-host.php?embed=joined&listing=0&cat=' . rawurlencode('No Such Category')),
            ];
            // Luster's built-in template, saved or not, keeps the Pending view's plain
            // list. Saving Collective Templates saves its text as it is (from a
            // browser, with Windows line endings).
            $plain = [];
            $builtIn = (string) SiteSettingsRepo::collectiveDefaults()['joined_template'];
            foreach (['nothing saved' => null, 'the built-in text saved' => str_replace("\n", "\r\n", $builtIn)] as $what => $value) {
                self::save($site, 'joined_template', 'collective', 0, $value);
                $plain[$what] = $site->browser->get('/embed-host.php?embed=joined&listing=0&cat=__pending__');
            }
        } finally {
            self::save($site, 'joined_template', 'collective', 0, $before);
            $pdo->prepare('DELETE FROM lstr_joined WHERE id = ?')->execute([$pendingId]);
        }

        preg_match_all('/\{\/?\w+\}/', $page . $result->translatedContent, $tokens);
        foreach ($drawn as $where => $shown) {
            $body = $shown->body;
            $report->check("joined page, {$where}: the owner's design is drawn", str_contains($body, '<div class="join-check">'), $shown->excerpt());
            $counts = [];
            foreach ($names[$where] as $name) {
                $counts[$name] = [
                    substr_count($body, '>' . $e($name) . '</a>') - substr_count($body, 'rel="noopener">' . $e($name) . '</a></li>'),
                    substr_count($body, 'rel="noopener">' . $e($name) . '</a></li>'),
                ];
            }
            $report->check("joined page, {$where}: each joined listing it lists shows once in each list (" . count($counts) . ')',
                array_filter($counts, static fn(array $c): bool => $c !== [1, 1]) === [] && ($where !== 'All Listings' || $counts !== []), json_encode($counts));
            $report->check("joined page, {$where}: the count is the listings drawn", str_contains($body, '<p>count ' . count($names[$where]) . '</p>'), $shown->excerpt());
            $empty = str_contains($body, '<p class="fl-empty">No listings to display.</p>');
            $report->check("joined page, {$where}: the empty state " . ($names[$where] === [] ? 'shows' : "doesn't show"), $empty === ($names[$where] === []), $shown->excerpt());
            $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($body, $t))));
            $report->check("joined page, {$where}: no token is left as typed", $left === [], 'left: ' . implode(' ', $left));
        }
        $report->check('joined page, the Pending view: the approved listing is not in it',
            !str_contains($drawn['the Pending view']->body, '>' . $e('A Joined Listing') . '</a>'), $drawn['the Pending view']->excerpt());
        foreach ($plain as $what => $shown) {
            $report->check("joined page, the Pending view with {$what}: Luster's plain list",
                str_contains($shown->body, '<ul class="fl-joined-list">') && str_contains($shown->body, $e('A Pending Joined')) && !str_contains($shown->body, '<div class="fl-joined-list">'),
                $shown->excerpt());
        }
    }

    /**
     * Fanatically's wishlist (5B-4b), its page and item composed and saved as the
     * Wishlist template, drawn through the real wishlist embed: every entry once, in
     * its own kind's section, with that kind and Fanatically's label worked out; and
     * a page past the last showing the empty state. An entry of each other kind is
     * added for it and removed afterwards, and the template put back.
     */
    private static function checkWishlistPage(Report $report, LusterSite $site): void
    {
        $e      = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $page   = '<div class="wish-check">{if_items}{content}{/if_items}{if_no_items}{no_items}{/if_no_items}</div>';
        $item   = '<p class="wish-row">{subject}|{type}|{type_label}{if_granted} (done){/if_granted}</p>';
        $result = (new FanaticallyTemplateTranslator())->composeWishlist($page, $item);
        if (!$report->check('wishlist: a changed wishlist page and item come over', $result->importable, (string) $result->manualOnlyReason)) {
            return;
        }

        $pdo   = $site->pdo();
        $added = [];
        foreach (['Top Wish' => 'top', 'Granted Wish' => 'granted'] as $subject => $type) {
            $pdo->prepare("INSERT INTO lstr_wishlist (subject, url, type, added_at) VALUES (?, '', ?, '2024-02-04')")->execute([$subject, $type]);
            $added[] = (int) $pdo->lastInsertId();
        }
        $before = self::save($site, 'wishlist_template', 'collective', 0, $result->translatedContent);
        try {
            $shown = $site->browser->get('/embed-host.php?embed=wishlist&listing=0');
            $empty = $site->browser->get('/embed-host.php?embed=wishlist&listing=0&page=99');
        } finally {
            self::save($site, 'wishlist_template', 'collective', 0, $before);
            foreach ($added as $id) {
                $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = ?')->execute([$id]);
            }
        }

        $labels   = ['top' => 'Top Priority', 'wanted' => 'Wanted', 'granted' => 'Granted (done)'];
        $entries  = $site->rows("SELECT subject, type FROM lstr_wishlist WHERE active = 1");
        $expected = [];
        foreach ($entries as $entry) {
            $expected[] = '<p class="wish-row">' . $e((string) $entry['subject']) . '|' . $entry['type'] . '|' . $labels[(string) $entry['type']] . '</p>';
        }
        $expected[] = '<p class="wish-row">Top Wish|top|Top Priority</p>';
        $expected[] = '<p class="wish-row">Granted Wish|granted|Granted (done)</p>';
        $counts = array_map(static fn(string $row): int => substr_count($shown->body, $row), $expected);
        $report->check('wishlist: the owner\'s design is drawn', str_contains($shown->body, '<div class="wish-check">'), $shown->excerpt());
        $report->check('wishlist: every entry shows once, in its own section with its kind and label (' . count($expected) . ')',
            array_unique($counts) === [1] && substr_count($shown->body, '<p class="wish-row">') === count($expected), json_encode(array_combine($expected, $counts)));
        $report->check('wishlist: only granted entries say so', substr_count($shown->body, ' (done)') === 1, $shown->excerpt());
        $report->check('wishlist: no empty state with entries', !str_contains($shown->body, 'No wishlist entries yet.'), $shown->excerpt());
        $report->check('wishlist, past the last page: the empty state shows in the owner\'s design',
            str_contains($empty->body, '<div class="wish-check">') && str_contains($empty->body, '<p class="fl-empty">No wishlist entries yet.</p>') && !str_contains($empty->body, 'wish-row'),
            $empty->excerpt());
        preg_match_all('/\{\/?\w+\}/', $page . $item . $result->translatedContent, $tokens);
        foreach (['wishlist' => $shown, 'wishlist, past the last page' => $empty] as $where => $drawn) {
            $left = array_values(array_unique(array_filter($tokens[0], static fn(string $t): bool => str_contains($drawn->body, $t))));
            $report->check("{$where}: no token is left as typed", $left === [], 'left: ' . implode(' ', $left));
        }
    }

    /**
     * A template with the marker, everything the page needs to draw it, each value
     * token on its own, and each condition around a word. Values sit outside the
     * conditions, so a false condition can't hide one.
     *
     * A row loop with its own tokens (TemplateContracts::rowTokens()) gets each of
     * them inside it, values on their own and conditions around a word.
     *
     * @param list<string> $tokens
     * @param array{needs: list<string>, needs_one_of: list<string>} $needs
     * @param array{loop: string, inside: ?string, tokens: list<string>}|null $rows
     */
    private static function templateFor(string $marker, array $tokens, array $needs, ?array $rows = null): string
    {
        $parts = ['<p>' . $marker . '</p>'];
        foreach ($needs['needs'] as $needed) {
            $parts[] = '{' . $needed . '}';
        }
        if ($needs['needs_one_of'] !== []) {
            // The row loop when it's one of the page's, so its rows are drawn (the Past
            // view lists closed listings, not current ones).
            $loop  = $rows !== null && in_array($rows['loop'], $needs['needs_one_of'], true) ? $rows['loop'] : $needs['needs_one_of'][0];
            $inner = '<span>row</span>';
            // The row loop, or a row loop that sits inside this one (the KIM grouped view's sign-ups).
            $nested = $rows !== null && ($rows['inside'] ?? null) === $loop;
            if ($rows !== null && ($rows['loop'] === $loop || $nested)) {
                foreach ($rows['tokens'] as $token) {
                    if (!str_starts_with($token, '{/')) {
                        $inner .= str_starts_with($token, '{if_') ? $token . 'shown' . str_replace('{if_', '{/if_', $token) : '[' . $token . ']';
                    }
                }
            }
            if ($nested) {
                $inner = '{' . $rows['loop'] . '}' . $inner . '{/' . $rows['loop'] . '}';
            }
            $parts[] = '{' . $loop . '}' . $inner . '{/' . $loop . '}';
        }
        foreach ($tokens as $token) {
            if (str_starts_with($token, '{/')) {
                continue;
            }
            $parts[] = str_starts_with($token, '{if_')
                ? $token . 'shown' . str_replace('{if_', '{/if_', $token)
                : '[' . $token . ']';
        }

        return implode("\n", $parts);
    }

    /**
     * A listing's Success Message, which no embed shows without a real form sent, so
     * it's drawn through ListingSuccessMessage, the one place every listing form draws
     * it. Saved as the listing's own with a part for each moment on its list, each
     * holding its own marker and every value token. Each moment must show its marker
     * and no other's, with every token filled. Put back afterwards.
     */
    private static function checkSuccessMessage(Report $report, LusterSite $site, int $listing): void
    {
        $key     = 'success_template';
        $tokens  = TemplateContracts::tokens($key) ?? [];
        $values  = array_values(array_filter($tokens, static fn(string $t): bool => !str_starts_with($t, '{if_') && !str_starts_with($t, '{/if_')));
        $parts   = [];
        $markers = []; // moment => its marker
        foreach ($tokens as $token) {
            if (preg_match('/^\{if_(\w+)\}$/', $token, $m) === 1) {
                // Closed with a colon, so one marker is never part of another
                // (updated, updated_pending).
                $markers[str_replace('_', '-', $m[1])] = 'contract-check-success:' . $m[1] . ':';
                $parts[] = $token . '<p>' . end($markers) . ' [' . implode('] [', $values) . ']</p>{/if_' . $m[1] . '}';
            }
        }

        $db      = $site->luster();
        $message = new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db));
        $row     = (new ListingRepo($db, $site->config()))->getById($listing);
        if (!$report->check($key . ': the listing to draw it for is there', $row !== null)) {
            return;
        }
        $before = self::save($site, $key, 'listing', $listing, implode("\n", $parts));
        try {
            foreach ($markers as $action => $marker) {
                $html   = $message->render($row, $action);
                $left   = array_values(array_filter($tokens, static fn(string $t): bool => str_contains($html, $t)));
                $others = array_values(array_filter($markers, static fn(string $m): bool => $m !== $marker && str_contains($html, $m)));
                $report->check("{$key}: {$action} draws its own part", str_contains($html, $marker) && $others === [], $html);
                $report->check("{$key}: {$action} fills every token on its list (" . count($tokens) . ')', $left === [], 'left as typed: ' . implode(' ', $left));
            }
        } finally {
            self::save($site, $key, 'listing', $listing, $before);
        }
    }

    /**
     * A Fanatically import pins a listing to Luster's standard template by saving its
     * text as the listing's own. With nothing saved, some embeds draw their page with
     * their own code instead, which can look different (Join gains a heading).
     * TemplateRescueScope::PIN_RENDERS_THE_SAME lists the templates where the two
     * look the same, and the preview warns about the rest. So each listing template
     * is drawn here with nothing saved (twice, to be sure the page is steady), then
     * with the standard text saved, and the list must be exactly the ones that
     * match. The Success Message is drawn as all eight of its moments. Everything is
     * put back afterwards.
     */
    private static function checkPinsRenderTheSame(Report $report, LusterSite $site, int $listing): void
    {
        $same   = [];
        $unsure = [];
        // The Success Message has no embed of its own: every one of its eight moments,
        // drawn through ListingSuccessMessage as each listing form draws it.
        $db      = $site->luster();
        $message = new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db));
        $row     = (new ListingRepo($db, $site->config()))->getById($listing);
        $moments = static function () use ($message, $row): string {
            $drawn = [];
            foreach (\Luster\Support\SuccessRenderer::LISTING_ACTIONS as $action) {
                $drawn[] = $action . ': ' . self::steady($message->render($row, $action, ['fan_name' => 'Ann']));
            }
            return implode("\n", $drawn);
        };
        foreach (['stats_template', 'join_form_template', 'update_form_template', 'reset_form_template', 'affiliates_section_template', 'codes_template', 'success_template'] as $key) {
            if ($key === 'success_template' && $row === null) {
                $unsure[] = $key;
                continue;
            }
            $where  = self::PAGES[$key] ?? null;
            $draw   = $where === null
                ? $moments
                : static fn(): string => self::steady($site->browser->get('/embed-host.php?embed=' . $where['embed'] . '&listing=' . $listing . $where['query'])->body);
            $own    = self::save($site, $key, 'listing', $listing, null);
            $global = self::save($site, 'listing_default_' . $key, 'collective', $listing, null);
            try {
                $nothing = $draw();
                $again   = $draw();
                self::save($site, $key, 'listing', $listing, TemplateRescueScope::standardText($key));
                $pinned = $draw();
            } finally {
                self::save($site, $key, 'listing', $listing, $own);
                self::save($site, 'listing_default_' . $key, 'collective', $listing, $global);
            }

            if (!$report->check($key . ': its page draws the same twice', $nothing === $again, self::whereTheyDiffer($nothing, $again))) {
                $unsure[] = $key;
                continue;
            }
            if ($nothing === $pinned) {
                $same[] = $key;
            } else {
                $report->note($key . ': saving the standard text differs: ' . self::whereTheyDiffer($nothing, $pinned));
            }
        }

        $listed = TemplateRescueScope::PIN_RENDERS_THE_SAME;
        sort($listed);
        sort($same);
        $report->check(
            'PIN_RENDERS_THE_SAME lists exactly the templates a pin draws the same',
            $unsure === [] && $same === $listed,
            'drawn the same: ' . implode(', ', $same) . '; listed: ' . implode(', ', $listed) . '; couldn\'t compare: ' . implode(', ', $unsure),
        );
    }

    /**
     * A drawn page without what changes on every load (hidden form values like the
     * CSRF token and form id, and the captcha's question, picked afresh each time),
     * and with spaces evened out.
     */
    private static function steady(string $html): string
    {
        $html = (string) preg_replace('/(<input type="hidden" name="[^"]*" value=")[^"]*"/i', '$1"', $html);
        $html = (string) preg_replace('/(<label class="fl-label" for="[a-z-]*captcha">)[^<]*/i', '$1', $html);
        $html = (string) preg_replace('/\s+/', ' ', $html);

        return trim((string) preg_replace('/>\s+</', '><', $html));
    }

    /** A short look at where two drawn pages part ways. */
    private static function whereTheyDiffer(string $a, string $b): string
    {
        $at = 0;
        $max = min(strlen($a), strlen($b));
        while ($at < $max && $a[$at] === $b[$at]) {
            $at++;
        }
        $from = max(0, $at - 60);

        return 'at ' . $at . ': "' . substr($a, $from, 200) . '" vs "' . substr($b, $from, 200) . '"';
    }

    /**
     * Saves a template where its embed reads it, and returns what was there before
     * (null for nothing), so the same call can put that back.
     */
    public static function save(LusterSite $site, string $key, string $scope, int $listing, ?string $value): ?string
    {
        $pdo = $site->pdo();

        if ($scope === 'collective') {
            $stmt = $pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :k');
            $stmt->execute(['k' => $key]);
            $row    = $stmt->fetch(\PDO::FETCH_ASSOC);
            $before = $row === false ? null : $row['setting_value'];

            if ($value === null) {
                $pdo->prepare('DELETE FROM lstr_site_settings WHERE setting_key = :k')->execute(['k' => $key]);
            } elseif ($row === false) {
                $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:k, :v)')->execute(['k' => $key, 'v' => $value]);
            } else {
                $pdo->prepare('UPDATE lstr_site_settings SET setting_value = :v WHERE setting_key = :k')->execute(['k' => $key, 'v' => $value]);
            }

            return $before;
        }

        // $key is one of PAGES' own names, never input.
        $stmt = $pdo->prepare("SELECT `{$key}` FROM lstr_fanlisting_settings WHERE fanlisting_id = :id");
        $stmt->execute(['id' => $listing]);
        $row    = $stmt->fetch(\PDO::FETCH_ASSOC);
        $before = $row === false ? null : $row[$key];

        if ($row === false) {
            $pdo->prepare("INSERT INTO lstr_fanlisting_settings (fanlisting_id, `{$key}`) VALUES (:id, :v)")->execute(['id' => $listing, 'v' => $value]);
        } else {
            $pdo->prepare("UPDATE lstr_fanlisting_settings SET `{$key}` = :v WHERE fanlisting_id = :id")->execute(['id' => $listing, 'v' => $value]);
        }

        return $before;
    }
}
