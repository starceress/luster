<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\CheckContext;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateCheck;
use Luster\Support\TemplateCheck\TemplateSources;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * An empty box, drawn by its page's real embed: what the page shows is what the check
 * of that box says it checks (TemplateCheck): the Global template, Luster's built-in
 * one, or nothing to check when the page draws its own layout. And a box of nothing but
 * spaces is empty where its page says so, and drawn as the template where it doesn't
 * (TemplateSources::isEmpty()). Through the member harness, as fans' pages draw them.
 *
 * The Joined pages, collective Codes and the Wishlist aren't drawn here: the harness has
 * no tables for them. Each tests its box with trim(), like the Owned pages.
 */
final class TemplateCheckHandOnTest extends TestCase
{
    use RunsMemberAuthHarness;

    /** A listing's own templates, by key, and the embed that draws each. */
    private const LISTING_EMBEDS = [
        'members_template'              => 'members',
        'stats_template'                => 'stats',
        'join_form_template'            => 'join',
        'update_form_template'          => 'update',
        'reset_form_template'           => 'reset',
        'contact_form_template'         => 'contact',
        'codes_submit_form_template'    => 'codes-submit',
        'affiliate_apply_form_template' => 'affiliate-apply',
    ];

    /** Collective templates whose page counts spaces as empty, by key, and the embed that draws each. */
    private const COLLECTIVE_EMBEDS = [
        'owned_template'                         => 'owned',
        'latest_listing_template'                => 'latest-listing',
        'random_listing_template'                => 'random-listing',
        'collective_stats_template'              => 'collective-stats',
        'collective_affiliates_section_template' => 'affiliates',
        'collective_codes_submit_form_template'  => 'collective-codes-submit',
    ];

    /**
     * Collective templates whose page draws a box of spaces as the template, by key: the
     * embed that draws each, and the host page's $luster_* values it's drawn with.
     */
    private const SPACES_DRAWN = [
        'collective_kim_list_grouped_template'     => ['kim', ['luster_kim_group_by_subject' => true, 'luster_kim_only_with_signups' => false]],
        'collective_kim_list_overview_template'    => ['kim', ['luster_kim_only_with_signups' => false]],
        'collective_kim_list_subject_template'     => ['kim', ['luster_kim_subject_id' => 1]],
        'collective_adoption_form_template'        => ['adopt', []],
        'collective_update_form_template'          => ['collective-update', []],
        'collective_contact_form_template'         => ['collective-contact', []],
        'collective_affiliate_apply_form_template' => ['affiliate-apply', []],
        'kim_signup_form_template'                 => ['kim-join', []],
        'kim_update_form_template'                 => ['kim-update', []],
        'kim_reset_form_template'                  => ['kim-reset', []],
    ];

    /**
     * What each page draws when the box and anything it hands on to are empty, read from
     * its embed: Luster's built-in template text, or its own layout.
     */
    private const LAST_RESORTS = [
        'members_template'              => TemplateSources::LAYOUT,
        'stats_template'                => TemplateSources::BUILT_IN,
        'join_form_template'            => TemplateSources::LAYOUT,
        'update_form_template'          => TemplateSources::LAYOUT,
        'reset_form_template'           => TemplateSources::LAYOUT,
        'contact_form_template'         => TemplateSources::LAYOUT,
        'codes_submit_form_template'    => TemplateSources::LAYOUT,
        'affiliate_apply_form_template' => TemplateSources::LAYOUT,
        'owned_template'                => TemplateSources::BUILT_IN,
        'latest_listing_template'       => TemplateSources::BUILT_IN,
        'random_listing_template'       => TemplateSources::BUILT_IN,
        // Its default text is only where the editor starts: an empty box draws the page's own layout.
        'collective_stats_template'     => TemplateSources::LAYOUT,
        'collective_affiliates_section_template' => TemplateSources::LAYOUT,
        'collective_codes_submit_form_template'  => TemplateSources::LAYOUT,
        'collective_kim_list_grouped_template'     => TemplateSources::BUILT_IN,
        'collective_kim_list_overview_template'    => TemplateSources::LAYOUT,
        'collective_kim_list_subject_template'     => TemplateSources::LAYOUT,
        'collective_adoption_form_template'        => TemplateSources::BUILT_IN,
        'collective_update_form_template'          => TemplateSources::BUILT_IN,
        'collective_contact_form_template'         => TemplateSources::LAYOUT,
        'collective_affiliate_apply_form_template' => TemplateSources::LAYOUT,
        'kim_signup_form_template'                 => TemplateSources::LAYOUT,
        'kim_update_form_template'                 => TemplateSources::LAYOUT,
        'kim_reset_form_template'                  => TemplateSources::LAYOUT,
    ];

    private const SPACES = "  \n ";

    /** The harness's settings table has these already; the rest are added here. */
    private const HARNESS_COLUMNS = ['members_template', 'stats_template', 'success_template'];

    private const GLOBAL_MARK = '<p>GLOBAL MARK</p>';
    private const OWN_MARK    = '<p>OWN MARK</p>';

    public function testAListingsEmptyBoxShowsWhatItsCheckChecks(): void
    {
        $scenarios = [];
        foreach (self::LISTING_EMBEDS as $key => $embed) {
            // The column is one of LISTING_EMBEDS' keys; the text goes in as a parameter.
            $own = static fn(string $text): array => [
                'do'     => 'sql',
                'sql'    => "UPDATE lstr_fanlisting_settings SET {$key} = ? WHERE fanlisting_id = ?",
                'params' => [$text, 1],
            ];
            $column = in_array($key, self::HARNESS_COLUMNS, true)
                ? []
                : [['do' => 'sql', 'sql' => "ALTER TABLE lstr_fanlisting_settings ADD COLUMN {$key} TEXT NULL"]];
            $draw = ['do' => 'embed', 'embed' => $embed, 'listing' => 1];
            // Without a loop, a Members template is one member's row, and the harness has no members.
            $loop = $key === 'members_template' ? '{each_member}{/each_member}' : '';
            $scenarios[$key] = ['layout' => 'owned', 'steps' => [
                ...$column,
                ['do' => 'site_setting', 'key' => TemplateSources::globalKey($key), 'value' => self::GLOBAL_MARK . $loop],
                $own(self::OWN_MARK . $loop),
                $draw,
                // Nothing but spaces counts as empty.
                $own("  \n "),
                $draw,
                ['do' => 'site_setting', 'key' => TemplateSources::globalKey($key), 'value' => " \n"],
                $draw,
            ]];
        }

        foreach ($this->runScenarios($scenarios) as $key => $r) {
            self::assertNull($r['error'], $key);
            [$own, $global, $last] = array_map(static fn(array $embed): string => (string) $embed['html'], $r['embeds']);
            self::assertStringContainsString(self::OWN_MARK, $own, "{$key}: the box's own text");

            self::assertStringContainsString(self::GLOBAL_MARK, $global, "{$key}: an empty box draws the Global template");
            $report = TemplateCheck::run($key, "  \n ", CheckContext::forListing(1, [], false, [$key => self::GLOBAL_MARK]), null);
            self::assertSame(Finding::IN_GLOBAL, $report->source, $key);

            $report = TemplateCheck::run($key, "  \n ", CheckContext::forListing(1, [], false, [$key => " \n"]), null);
            self::assertLastResort($key, $last, $report->source);
        }
    }

    public function testAnEmptyCollectiveBoxShowsWhatItsCheckChecks(): void
    {
        $scenarios = [];
        foreach (self::COLLECTIVE_EMBEDS as $key => $embed) {
            $draw = ['do' => 'embed', 'embed' => $embed, 'listing' => 0];
            $scenarios[$key] = ['layout' => 'owned', 'steps' => [
                // The latest-listing embed only shows a listing with an opening date.
                ['do' => 'sql', 'sql' => 'UPDATE owned SET opened = ?', 'params' => ['2020-01-01']],
                ['do' => 'site_setting', 'key' => $key, 'value' => self::OWN_MARK],
                $draw,
                ['do' => 'site_setting', 'key' => $key, 'value' => "  \n "],
                $draw,
            ]];
        }

        foreach ($this->runScenarios($scenarios) as $key => $r) {
            self::assertNull($r['error'], $key);
            [$own, $last] = array_map(static fn(array $embed): string => (string) $embed['html'], $r['embeds']);
            self::assertStringContainsString(self::OWN_MARK, $own, "{$key}: the box's own text");
            self::assertLastResort($key, $last, TemplateCheck::run($key, "  \n ", CheckContext::forCollective(), null)->source);
        }
    }

    public function testACollectiveBoxOfSpacesIsDrawnWhereItsPageSaysSo(): void
    {
        $scenarios = [];
        foreach (self::SPACES_DRAWN as $key => [$embed, $vars]) {
            $draw = ['do' => 'embed', 'embed' => $embed, 'listing' => 0, 'vars' => $vars];
            $scenarios[$key] = ['layout' => 'owned', 'steps' => [
                // Someone on listing 1's KIM list, so the lists have someone to show.
                ['do' => 'kim_entry', 'as' => 'mine', 'name' => 'Fan A', 'password' => 'a-password-1', 'pending' => false, 'email' => 'kim@x.test'],
                $draw,
                ['do' => 'site_setting', 'key' => $key, 'value' => self::OWN_MARK],
                $draw,
                ['do' => 'site_setting', 'key' => $key, 'value' => self::SPACES],
                $draw,
                ['do' => 'site_setting', 'key' => $key, 'value' => '0'],
                $draw,
            ]];
        }

        $collective = CheckContext::forCollective();
        foreach ($this->runScenarios($scenarios) as $key => $r) {
            self::assertNull($r['error'], $key);
            [$none, $own, $spaces, $zero] = array_map(static fn(array $embed): string => (string) $embed['html'], $r['embeds']);
            self::assertLastResort($key, $none, TemplateCheck::run($key, '', $collective, null)->source);
            self::assertStringContainsString(self::OWN_MARK, $own, "{$key}: the box's own text");

            // Spaces are the template: drawn where the box's text goes, and checked as they are.
            self::assertFalse(TemplateSources::isEmpty($key, self::SPACES), $key);
            self::assertSame(self::drawnWith(self::SPACES, $own), self::withoutValues($spaces), "{$key}: spaces drawn as the template");
            self::assertSame(Finding::IN_BOX, TemplateCheck::run($key, self::SPACES, $collective, null)->source, $key);

            // '0' is empty only to a page that tests its box with ?:.
            if (TemplateSources::isEmpty($key, '0')) {
                self::assertLastResort($key, $zero, TemplateCheck::run($key, '0', $collective, null)->source);
            } else {
                self::assertSame(self::drawnWith('0', $own), self::withoutValues($zero), "{$key}: '0' drawn as the template");
                self::assertSame(Finding::IN_BOX, TemplateCheck::run($key, '0', $collective, null)->source, $key);
            }
        }
    }

    /** A page drawn with OWN_MARK as its template, as it would be with $text instead (withoutValues()). */
    private static function drawnWith(string $text, string $ownHtml): string
    {
        return self::withoutValues(str_replace(self::OWN_MARK, $text, $ownHtml));
    }

    /** A page without its boxes' values, which change from one drawing to the next (the form's time check). */
    private static function withoutValues(string $html): string
    {
        return (string) preg_replace('/ value="[^"]*"/', '', $html);
    }

    /**
     * What a page draws once the box and anything it hands on to are empty: Luster's
     * built-in template, which the check checks, or its own layout, with nothing to check.
     */
    private static function assertLastResort(string $key, string $html, ?string $source): void
    {
        self::assertStringNotContainsString(self::GLOBAL_MARK, $html, $key);
        self::assertStringNotContainsString(self::OWN_MARK, $html, $key);
        self::assertNotSame('', trim($html), "{$key}: the page still draws something");

        self::assertSame(self::LAST_RESORTS[$key], TemplateSources::lastResort($key), $key);
        $builtIn = TemplateSources::builtIn($key);
        if (self::LAST_RESORTS[$key] === TemplateSources::LAYOUT) {
            self::assertNull($builtIn, $key);
            self::assertNull($source, "{$key}: its own layout, nothing to check");
            return;
        }
        self::assertNotNull($builtIn, $key);
        self::assertSame(Finding::IN_BUILT_IN, $source, $key);
        // The built-in template's first line without a token is on the page as written, or
        // when every line has one, its first line up to its first token.
        $first = '';
        foreach (explode("\n", $builtIn) as $line) {
            if (trim($line) !== '' && !str_contains($line, '{')) {
                $first = trim($line);
                break;
            }
        }
        $first = $first !== '' ? $first : trim(strtok(substr($builtIn, 0, (int) strpos($builtIn, '{')), "\n"));
        self::assertNotSame('', $first, $key);
        self::assertStringContainsString($first, $html, "{$key}: the built-in template");
    }
}
