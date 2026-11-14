<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use Luster\Import\TemplateRescueScope;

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
     */
    private const PAGES = [
        'stats_template'              => ['embed' => 'stats',            'scope' => 'listing',    'query' => ''],
        'collective_stats_template'   => ['embed' => 'collective-stats', 'scope' => 'collective', 'query' => ''],
        'owned_template'              => ['embed' => 'owned',            'scope' => 'collective', 'query' => ''],
        'joined_template'             => ['embed' => 'joined',           'scope' => 'collective', 'query' => '&cat=all'],
        'affiliates_section_template' => ['embed' => 'affiliates',       'scope' => 'listing',    'query' => ''],
        'codes_template'              => ['embed' => 'codes',            'scope' => 'listing',    'query' => ''],
        'wishlist_template'           => ['embed' => 'wishlist',         'scope' => 'collective', 'query' => ''],
        'join_form_template'          => ['embed' => 'join',             'scope' => 'listing',    'query' => ''],
        'update_form_template'        => ['embed' => 'update',           'scope' => 'listing',    'query' => ''],
        'reset_form_template'         => ['embed' => 'reset',            'scope' => 'listing',    'query' => ''],
    ];

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Imported templates only use tokens their pages fill');

        $listed = array_keys(TemplateContracts::pages());
        $drawn  = array_keys(self::PAGES);
        sort($listed);
        sort($drawn);
        $report->check('every page template with a contract is checked here', $listed === $drawn,
            'listed: ' . implode(', ', $listed) . '; checked: ' . implode(', ', $drawn));

        $listing = (int) $ids['listing'];
        $needs   = TemplateContracts::pages();
        foreach (self::PAGES as $key => $where) {
            if (!isset($needs[$key])) {
                continue;
            }
            $tokens = TemplateContracts::tokens($key) ?? [];
            $marker = 'contract-check-' . str_replace('_', '-', $key);
            $before = self::save($site, $key, $where['scope'], $listing, self::templateFor($marker, $tokens, $needs[$key]));
            try {
                $page = $site->browser->get('/embed-host.php?embed=' . $where['embed'] . '&listing=' . $listing . $where['query']);
            } finally {
                self::save($site, $key, $where['scope'], $listing, $before);
            }

            $left = array_values(array_filter($tokens, static fn(string $token): bool => str_contains($page->body, $token)));
            $report->check($key . ': its page draws the saved template', str_contains($page->body, $marker), $page->excerpt());
            $report->check($key . ': every token on its list is filled (' . count($tokens) . ')', $left === [], 'left as typed: ' . implode(' ', $left));
        }

        self::checkOwnedNames($report, $site, $listing);
        self::checkPinsRenderTheSame($report, $site, $listing);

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
     * A template with the marker, everything the page needs to draw it, each value
     * token on its own, and each condition around a word. Values sit outside the
     * conditions, so a false condition can't hide one.
     *
     * @param list<string> $tokens
     * @param array{needs: list<string>, needs_one_of: list<string>} $needs
     */
    private static function templateFor(string $marker, array $tokens, array $needs): string
    {
        $parts = ['<p>' . $marker . '</p>'];
        foreach ($needs['needs'] as $needed) {
            $parts[] = '{' . $needed . '}';
        }
        if ($needs['needs_one_of'] !== []) {
            $loop    = $needs['needs_one_of'][0];
            $parts[] = '{' . $loop . '}<span>row</span>{/' . $loop . '}';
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
     * A Fanatically import pins a listing to Luster's standard template by saving its
     * text as the listing's own. With nothing saved, some embeds draw their page with
     * their own code instead, which can look different (Join gains a heading).
     * TemplateRescueScope::PIN_RENDERS_THE_SAME lists the templates where the two
     * look the same, and the preview warns about the rest. So each listing template
     * is drawn here with nothing saved (twice, to be sure the page is steady), then
     * with the standard text saved, and the list must be exactly the ones that
     * match. Everything is put back afterwards.
     */
    private static function checkPinsRenderTheSame(Report $report, LusterSite $site, int $listing): void
    {
        $same   = [];
        $unsure = [];
        foreach (['stats_template', 'join_form_template', 'update_form_template', 'reset_form_template', 'affiliates_section_template', 'codes_template'] as $key) {
            $where  = self::PAGES[$key];
            $draw   = static fn(): string => self::steady($site->browser->get('/embed-host.php?embed=' . $where['embed'] . '&listing=' . $listing . $where['query'])->body);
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
    private static function save(LusterSite $site, string $key, string $scope, int $listing, ?string $value): ?string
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
