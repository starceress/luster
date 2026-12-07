<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Support\ListingWordingUpgrade;
use Luster\Tests\Unit\Support\KimTemplatesV6;

/**
 * Updating a real install to Migration 123: saved KIM templates get the KIM menu. It
 * installs v1.0.0-6 (the last release before the menu), saves KIM templates the ways an
 * owner could have (untouched, re-saved from a browser with CRLF line breaks, changed by
 * hand, blank, never saved), puts today's code on and runs the real migration page, then
 * checks:
 *
 * - each saved template has the menu on top and the link lines Luster used to write gone
 *   (KimTemplatesV6::withMenu()), with its own line breaks; the owner's own lines stay;
 *   a blank one and one never saved stay as they were; the KIM list for one listing also gets
 *   Migration 124's new words ("listing", not "fanlisting"), which the same page runs;
 * - every template it changed has its old text in History, and the cutoff for bringing
 *   old History back is the last of those;
 * - running the page again changes nothing, and a menu the owner then removes stays gone;
 * - the KIM pages draw one menu each, and no old link row.
 */
final class KimMenuUpgradeCheck
{
    /** A reset form an owner wrote, with a way back of their own. */
    private const OWN_RESET = "<h2>Lost it?</h2>\n{field_email}\n{submit_button}\n\n"
        . '{if_kim_update_url}<p class="mine"><a href="{kim_update_url}">Back</a></p>{/if_kim_update_url}';

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('KIM menu: updating to Migration 123');

        $site->useCodeFrom('v1.0.0-6');
        $site->startWebServer();
        $site->runInstaller();

        $v6    = KimTemplatesV6::saved();
        $saved = [
            'kim_signup_form_template'              => $v6['kim_signup_form_template'],
            'kim_update_form_template'              => str_replace("\n", "\r\n", $v6['kim_update_form_template']),
            'kim_reset_form_template'               => self::OWN_RESET,
            'collective_kim_list_subject_template'  => $v6['collective_kim_list_subject_template'],
            'collective_kim_list_overview_template' => '',
        ];
        $pdo = $site->pdo();
        foreach ($saved as $key => $value) {
            $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute([$key, $value]);
        }
        $pdo->exec('DELETE FROM lstr_site_settings WHERE setting_key = ' . $pdo->quote('collective_kim_list_grouped_template'));
        $historyBefore = (int) $site->value('SELECT COALESCE(MAX(id), 0) FROM lstr_template_revisions');

        $site->useCurrentCode();
        $site->logIn();
        $run = $site->runMigrations();
        $report->check('the migrations run with no errors', $run['errors'] === [], implode(' | ', $run['errors']));

        // 1. What each saved template became. Migration 124 runs on the same page and gives the
        // untouched KIM list for one listing its new words too.
        $expected = [
            'kim_signup_form_template'              => KimTemplatesV6::withMenu()['kim_signup_form_template'],
            'kim_update_form_template'              => str_replace("\n", "\r\n", KimTemplatesV6::withMenu()['kim_update_form_template']),
            'kim_reset_form_template'               => KimFormLinks::NAV . "\n" . self::OWN_RESET,
            'collective_kim_list_subject_template'  => strtr(KimTemplatesV6::withMenu()['collective_kim_list_subject_template'], ListingWordingUpgrade::SWAPS),
            'collective_kim_list_overview_template' => '',
        ];
        $wrong = [];
        foreach ($expected as $key => $value) {
            if (self::setting($site, $key) !== $value) {
                $wrong[] = $key . ': ' . json_encode(self::setting($site, $key));
            }
        }
        $report->check(
            'saved KIM templates get the menu on top and lose the link lines Luster wrote; CRLF stays CRLF, an owner\'s own way back stays, a blank one stays blank',
            $wrong === [],
            implode(' | ', $wrong),
        );
        $report->check('a template never saved stays unsaved (the built-in one has the menu)', self::setting($site, 'collective_kim_list_grouped_template') === null);

        // 2. History has the old ones.
        $history = $site->rows('SELECT id, template_key, value FROM lstr_template_revisions WHERE id > ? ORDER BY id', [$historyBefore]);
        $kept    = [];
        foreach ($history as $row) {
            $kept[(string) $row['template_key']] = (string) $row['value'];
        }
        $changed = array_diff_key($saved, ['collective_kim_list_overview_template' => true]);
        ksort($kept);
        ksort($changed);
        $report->check('each changed template\'s old text is in its History, exactly', $kept === $changed, json_encode(array_keys($kept)));
        $lastId = $history === [] ? 0 : (int) end($history)['id'];
        $report->check(
            'History entries up to the last of those bring the menu with them',
            self::setting($site, KimFormLinks::MENU_LAST_OLD_REVISION_SETTING) === (string) $lastId,
            (string) self::setting($site, KimFormLinks::MENU_LAST_OLD_REVISION_SETTING) . ' vs ' . $lastId,
        );

        // 3. Running it again, and an owner who removes the menu afterwards.
        $pdo->prepare('UPDATE lstr_site_settings SET setting_value = ? WHERE setting_key = ?')
            ->execute(['<p>No menu, thanks.</p>{submit_button}', 'kim_signup_form_template']);
        $again = $site->runMigrations();
        $report->check('running the page again has nothing left to do', $again['applied'] === 0 && $again['errors'] === [], "applied {$again['applied']}, errors: " . implode(' | ', $again['errors']));
        $report->check('a menu the owner removed stays gone', self::setting($site, 'kim_signup_form_template') === '<p>No menu, thanks.</p>{submit_button}');
        $pdo->prepare('UPDATE lstr_site_settings SET setting_value = ? WHERE setting_key = ?')
            ->execute([$expected['kim_signup_form_template'], 'kim_signup_form_template']);

        // 4. The pages.
        foreach (['kim-join' => 'Already signed up?', 'kim-update' => 'View the KIM list', 'kim-reset' => 'Back to Update', 'kim' => 'Back to KIM List'] as $embed => $old) {
            $page = (new Browser($site->url))->get('/embed-host.php?embed=' . $embed);
            $report->check(
                "{$embed}.php draws one KIM menu and no old link row",
                $page->status === 200 && substr_count($page->body, 'class="fl-kim-nav"') === 1 && !str_contains($page->body, $old),
                $page->excerpt(),
            );
        }
        $reset = (new Browser($site->url))->get('/embed-host.php?embed=kim-reset');
        $report->check('the owner\'s own way back is still on their reset page', str_contains($reset->body, '<p class="mine"><a href='), $reset->excerpt());

        FreshInstallCheck::checkNothingWasLogged($report, $site);
        $site->stopWebServer();
    }

    private static function setting(LusterSite $site, string $key): ?string
    {
        $value = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?', [$key]);

        return $value === false || $value === null ? null : (string) $value;
    }
}
