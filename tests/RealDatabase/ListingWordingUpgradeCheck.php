<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Support\ListingWordingUpgrade;
use Luster\Tests\Unit\Support\KimTemplatesV6;

/**
 * Updating a real install to Migration 124: saved copies of Luster's old built-in texts
 * say "listing" instead of "fanlisting". It installs v1.0.0-6, saves texts the ways an
 * owner could have (an untouched copy, one re-saved from a browser with CRLF line
 * breaks, one with a word re-capitalised, one with a line of the owner's own), puts
 * today's code on and runs the real migration page, then checks:
 *
 * - each untouched copy has the new words and its own line breaks; the KIM lists get
 *   them after Migration 123 has put the KIM menu on;
 * - a copy that differs only in capitals stays as it is: MySQL's utf8mb4_unicode_ci
 *   `=` would call it the same text, and the migration must not;
 * - Join Rules keep their version, so fans don't have to agree again;
 * - no row's updated_at moves, in any of the three tables (but for the KIM lists,
 *   which Migration 123 wrote first);
 * - running the page again changes nothing.
 *
 * Its per-listing rows use listing numbers no real listing has: neither table has a
 * foreign key.
 */
final class ListingWordingUpgradeCheck
{
    private const PINNED         = 9101; // a per-listing Success Message: an untouched copy of the old built-in
    private const OWN_SUCCESS    = 9102; // the same with a line of the owner's own
    private const CRLF_RULES     = 9103; // a listing's own rules: the old starter rules, saved from a browser
    private const RECAPPED_RULES = 9104; // the old starter rules with one word re-capitalised

    /** A time no row would get by itself. */
    private const BEFORE = '2020-01-02 03:04:05';

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Listing wording: updating to Migration 124');

        $site->useCodeFrom('v1.0.0-6');
        $site->startWebServer();
        $site->runInstaller();

        $crlf    = static fn(string $text): string => str_replace("\n", "\r\n", $text);
        $success = self::old('listing_success');
        $rules   = self::old('rules_body');
        $v6      = KimTemplatesV6::saved();
        $withMenu = KimTemplatesV6::withMenu();

        // What each saved text should become: null = stays as it is.
        $settings = [
            'listing_default_success_template'      => [$success, ListingWordingUpgrade::rewrite('listing_success', $success)],
            'rules_global_body'                     => [$crlf($rules), $crlf((string) ListingWordingUpgrade::rewrite('rules_body', $rules))],
            'collective_kim_list_subject_template'  => [
                $v6['collective_kim_list_subject_template'],
                ListingWordingUpgrade::rewrite('kim_subject', $withMenu['collective_kim_list_subject_template']),
            ],
            'collective_kim_list_overview_template' => [
                $crlf($v6['collective_kim_list_overview_template']),
                $crlf((string) ListingWordingUpgrade::rewrite('kim_overview', $withMenu['collective_kim_list_overview_template'])),
            ],
            'collective_success_template'           => [self::recapitalise(self::old('collective_success')), null],
            'collective_update_form_template'       => [self::old('collective_update_form') . "\n<p>My own line.</p>", null],
        ];
        $report->check(
            'every case the check saves is one the migration would change, before an owner\'s edit',
            !in_array(null, [
                $settings['listing_default_success_template'][1],
                ListingWordingUpgrade::rewrite('rules_body', $rules),
                $settings['collective_kim_list_subject_template'][1],
                ListingWordingUpgrade::rewrite('kim_overview', $withMenu['collective_kim_list_overview_template']),
                ListingWordingUpgrade::rewrite('collective_success', self::old('collective_success')),
                ListingWordingUpgrade::rewrite('collective_update_form', self::old('collective_update_form')),
            ], true)
                && self::recapitalise($rules) !== $rules
                && self::recapitalise(self::old('collective_success')) !== self::old('collective_success'),
        );

        $pdo = $site->pdo();
        $put = $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($settings as $key => [$saved]) {
            $put->execute([$key, $saved]);
        }
        $put->execute(['rules_global_version', '3']);
        $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, success_template) VALUES (?, ?), (?, ?)')
            ->execute([self::PINNED, $success, self::OWN_SUCCESS, $success . "\n<p>Thanks!</p>"]);
        $pdo->prepare('INSERT INTO lstr_rules (fanlisting_id, body, enabled, version) VALUES (?, ?, 1, 4), (?, ?, 1, 2)')
            ->execute([self::CRLF_RULES, $crlf($rules), self::RECAPPED_RULES, self::recapitalise($rules)]);
        $keys = array_keys($settings);
        $in   = implode(', ', array_fill(0, count($keys), '?'));
        $pdo->prepare("UPDATE lstr_site_settings SET updated_at = ? WHERE setting_key IN ({$in})")->execute([self::BEFORE, ...$keys]);
        $pdo->prepare('UPDATE lstr_fanlisting_settings SET updated_at = ? WHERE fanlisting_id IN (?, ?)')->execute([self::BEFORE, self::PINNED, self::OWN_SUCCESS]);
        $pdo->prepare('UPDATE lstr_rules SET updated_at = ? WHERE fanlisting_id IN (?, ?)')->execute([self::BEFORE, self::CRLF_RULES, self::RECAPPED_RULES]);

        $site->useCurrentCode();
        $site->logIn();
        $run = $site->runMigrations();
        $report->check('the migrations run with no errors', $run['errors'] === [], implode(' | ', $run['errors']));

        // 1. The site-wide texts.
        $wrong = [];
        foreach ($settings as $key => [$saved, $expected]) {
            $now = self::setting($site, $key);
            if ($now !== ($expected ?? $saved)) {
                $wrong[] = $key . ': ' . json_encode($now);
            }
        }
        $report->check(
            'untouched copies say "listing" now, keeping CRLF where they had it, and the KIM lists keep the KIM menu; a re-capitalised copy and an owner\'s edit stay as they were',
            $wrong === [],
            implode(' | ', $wrong),
        );
        $report->check('the global rules keep their version', self::setting($site, 'rules_global_version') === '3', (string) self::setting($site, 'rules_global_version'));

        // 2. The per-listing rows.
        $successNow = array_column($site->rows('SELECT fanlisting_id, success_template FROM lstr_fanlisting_settings WHERE fanlisting_id IN (?, ?)', [self::PINNED, self::OWN_SUCCESS]), 'success_template', 'fanlisting_id');
        $report->check(
            'a pinned Success Message gets the new words and stays pinned; one the owner changed stays as it was',
            ($successNow[self::PINNED] ?? null) === $settings['listing_default_success_template'][1]
                && ($successNow[self::OWN_SUCCESS] ?? null) === $success . "\n<p>Thanks!</p>",
            json_encode($successNow),
        );
        $rulesNow = [];
        foreach ($site->rows('SELECT fanlisting_id, body, version FROM lstr_rules WHERE fanlisting_id IN (?, ?)', [self::CRLF_RULES, self::RECAPPED_RULES]) as $row) {
            $rulesNow[(int) $row['fanlisting_id']] = [(string) $row['body'], (int) $row['version']];
        }
        $report->check(
            'a listing\'s own copy of the old rules gets the new words with its CRLF and keeps its version; a re-capitalised copy stays as it was',
            ($rulesNow[self::CRLF_RULES] ?? null) === [$settings['rules_global_body'][1], 4]
                && ($rulesNow[self::RECAPPED_RULES] ?? null) === [self::recapitalise($rules), 2],
            json_encode($rulesNow),
        );

        // 3. updated_at, everywhere but the KIM lists: Migration 123 changed those first,
        // and its writes move updated_at.
        $timed   = array_values(array_diff($keys, ['collective_kim_list_subject_template', 'collective_kim_list_overview_template']));
        $timedIn = implode(', ', array_fill(0, count($timed), '?'));
        $times   = array_merge(
            $site->rows("SELECT setting_key AS row_name, updated_at FROM lstr_site_settings WHERE setting_key IN ({$timedIn})", $timed),
            $site->rows("SELECT CONCAT('listing ', fanlisting_id) AS row_name, updated_at FROM lstr_fanlisting_settings WHERE fanlisting_id IN (?, ?)", [self::PINNED, self::OWN_SUCCESS]),
            $site->rows("SELECT CONCAT('rules ', fanlisting_id) AS row_name, updated_at FROM lstr_rules WHERE fanlisting_id IN (?, ?)", [self::CRLF_RULES, self::RECAPPED_RULES]),
        );
        $moved = array_filter($times, static fn(array $row): bool => (string) $row['updated_at'] !== self::BEFORE);
        $report->check(
            'no row\'s updated_at moved',
            count($times) === count($timed) + 4 && $moved === [],
            json_encode(array_values($moved)),
        );

        // 4. Running it again.
        $again = $site->runMigrations();
        $report->check('running the page again has nothing left to do', $again['applied'] === 0 && $again['errors'] === [], "applied {$again['applied']}, errors: " . implode(' | ', $again['errors']));

        FreshInstallCheck::checkNothingWasLogged($report, $site);
        $site->stopWebServer();
    }

    /** The oldest old built-in text of its kind: the released one where there is one. */
    private static function old(string $text): string
    {
        return ListingWordingUpgrade::oldTexts($text)[0];
    }

    /** The text with its first "fanlisting" as "FANLISTING": the same text to MySQL's `=`, not to PHP's `===`. */
    private static function recapitalise(string $text): string
    {
        $at = stripos($text, 'fanlisting');

        return $at === false ? $text : substr_replace($text, 'FANLISTING', $at, strlen('fanlisting'));
    }

    private static function setting(LusterSite $site, string $key): ?string
    {
        $value = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [$key]);

        return $value === false || $value === null ? null : (string) $value;
    }
}
