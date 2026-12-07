<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Addons\Kim\KimNav;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The menu at the top of every KIM page: View List | Join KIM | Update Details |
 * Forgot Password, the page the visitor is on in bold. One rule for where each page
 * is, so every KIM page's menu agrees, drawn for real on each page.
 */
final class KimNavTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const DEFAULT_MENU_LINKS = [
        'list'   => '<a href="kim.php">View List</a>',
        'signup' => '<a href="kim-join.php">Join KIM</a>',
        'update' => '<a href="kim-update.php">Update Details</a>',
        'reset'  => '<a href="kim-reset.php">Forgot Password</a>',
    ];

    // ------------------------------------------------------------------
    // Where each page is
    // ------------------------------------------------------------------

    public function testWithNothingSavedEachPageIsItsUsualFile(): void
    {
        self::assertSame(
            ['list' => 'kim.php', 'signup' => 'kim-join.php', 'update' => 'kim-update.php', 'reset' => 'kim-reset.php'],
            KimNav::urls([], 'https://fans.test/', []),
        );
    }

    public function testASavedPageAndAHostPagesOwnAddressWin(): void
    {
        $urls = KimNav::urls(
            ['kim_url_list' => 'kim/list.php', 'kim_url_update' => 'https://elsewhere.test/u.php'],
            'https://fans.test/gaia/',
            ['reset' => 'mine-reset.php', 'signup' => ''],
        );

        self::assertSame('https://fans.test/gaia/kim/list.php', $urls['list'], 'a saved page goes under the Website Public URL');
        self::assertSame('https://elsewhere.test/u.php', $urls['update']);
        self::assertSame('mine-reset.php', $urls['reset'], "the host page's own address");
        self::assertSame('', $urls['signup'], 'a blank one leaves the page out');
    }

    // ------------------------------------------------------------------
    // The menu
    // ------------------------------------------------------------------

    public function testTheMenuShowsEveryPageWithTheCurrentOneInBold(): void
    {
        $menu = KimNav::html(KimNav::urls([], '', []), 'update');

        self::assertSame(
            '<p class="fl-kim-nav">' . self::DEFAULT_MENU_LINKS['list'] . ' | ' . self::DEFAULT_MENU_LINKS['signup']
                . ' | <strong aria-current="page">Update Details</strong> | ' . self::DEFAULT_MENU_LINKS['reset'] . '</p>',
            $menu,
        );
    }

    public function testAPageWithNoAddressIsLeftOutButTheCurrentOneStays(): void
    {
        $menu = KimNav::html(['list' => '', 'signup' => '', 'update' => 'u.php', 'reset' => ''], 'reset');

        self::assertSame('<p class="fl-kim-nav"><a href="u.php">Update Details</a> | <strong aria-current="page">Forgot Password</strong></p>', $menu);
    }

    public function testOneListingsSignUpsLinkBackToTheWholeList(): void
    {
        $menu = KimNav::html(['list' => 'kim.php?theme=dark', 'signup' => 'j.php', 'update' => 'u.php', 'reset' => 'r.php'], 'list', linkCurrent: true);

        self::assertStringStartsWith('<p class="fl-kim-nav"><a href="kim.php?theme=dark"><strong>View List</strong></a> | ', $menu);
    }

    public function testAddressesAreEscaped(): void
    {
        $menu = KimNav::html(['list' => 'kim.php?a=1&b="x"', 'signup' => '', 'update' => '', 'reset' => ''], 'signup');

        self::assertStringContainsString('href="kim.php?a=1&amp;b=&quot;x&quot;"', $menu);
    }

    // ------------------------------------------------------------------
    // The page tokens
    // ------------------------------------------------------------------

    /** Every page token, new names and old, and every one's {if_...}. */
    private const PAGE_TOKENS = '[L:{kim_list_url}][J:{kim_join_url}][U:{kim_update_url}][R:{kim_reset_url}]'
        . '[O:{kim_overview_url}][S:{kim_signup_url}][P:{lost_password_url}]'
        . '{if_kim_list_url}[iL]{/if_kim_list_url}{if_kim_join_url}[iJ]{/if_kim_join_url}'
        . '{if_kim_update_url}[iU]{/if_kim_update_url}{if_kim_reset_url}[iR]{/if_kim_reset_url}'
        . '{if_kim_overview_url}[iO]{/if_kim_overview_url}{if_kim_signup_url}[iS]{/if_kim_signup_url}'
        . '{if_lost_password_url}[iP]{/if_lost_password_url}';

    /** PAGE_TOKENS with nothing saved. */
    private const PAGE_TOKENS_FILLED = '[L:kim.php][J:kim-join.php][U:kim-update.php][R:kim-reset.php]'
        . '[O:kim.php][S:kim-join.php][P:kim-reset.php][iL][iJ][iU][iR][iO][iS][iP]';

    public function testFillPutsInTheMenuAndEveryPageTokenInOnePass(): void
    {
        $urls = ['list' => 'kim.php?a=1&b=2', 'signup' => '{kim_nav}', 'update' => 'u.php', 'reset' => ''];

        self::assertSame(
            'NAV[L:kim.php?a=1&amp;b=2][J:{kim_nav}][U:u.php][R:][O:kim.php?a=1&amp;b=2][S:{kim_nav}][P:][iL][iJ][iU][iO][iS] Moon',
            KimNav::fill('{kim_nav}' . self::PAGE_TOKENS . ' {site_name}', $urls, 'NAV', ['{site_name}' => 'Moon']),
            'escaped, a blank one drops its {if_...} (old name too), and nothing put in is read again',
        );
    }

    public function testEveryKimPageFillsThePageTokens(): void
    {
        $tpl = static fn(string $key): array => ['do' => 'site_setting', 'key' => $key, 'value' => '{kim_nav}' . self::PAGE_TOKENS];
        $one = ['luster_kim_subject_id' => 1];

        $results = $this->runScenarios([
            'join'        => self::draw('kim-join', [$tpl('kim_signup_form_template')]),
            'update'      => self::draw('kim-update', [$tpl('kim_update_form_template')]),
            'reset'       => self::draw('kim-reset', [$tpl('kim_reset_form_template')]),
            'overview'    => self::draw('kim', [$tpl('collective_kim_list_overview_template')], [], 'https://fans.test/kim.php'),
            'grouped'     => self::draw('kim', [$tpl('collective_kim_list_grouped_template')], ['luster_kim_group_by_subject' => true], 'https://fans.test/kim.php'),
            'one listing' => self::draw('kim', [$tpl('collective_kim_list_subject_template')], $one, 'https://fans.test/kim.php?id=1'),
            'no reset'    => self::draw('kim-join', [$tpl('kim_signup_form_template')], ['luster_kim_reset_url' => '']),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            $html = (string) end($r['embeds'])['html'];
            $want = $label === 'no reset'
                ? '[L:kim.php][J:kim-join.php][U:kim-update.php][R:][O:kim.php][S:kim-join.php][P:][iL][iJ][iU][iO][iS]'
                : self::PAGE_TOKENS_FILLED;
            self::assertStringContainsString($want, $html, $label);
            self::assertSame(1, substr_count($html, 'class="fl-kim-nav"'), $label . ': the menu too');
        }
    }

    public function testASignUpsNameThatReadsLikeATokenStaysText(): void
    {
        $name    = ['do' => 'kim_entry', 'as' => 'odd', 'name' => '{kim_join_url} {kim_nav} {if_kim_list_url}', 'password' => 'one-password-1'];
        $results = $this->runScenarios([
            'one listing' => self::draw('kim', [$name], ['luster_kim_subject_id' => 1], 'https://fans.test/kim.php?id=1'),
            'one listing, template' => self::draw('kim', [$name, ['do' => 'site_setting', 'key' => 'collective_kim_list_subject_template',
                'value' => SiteSettingsRepo::defaultCollectiveKimListSubjectTemplate()]], ['luster_kim_subject_id' => 1], 'https://fans.test/kim.php?id=1'),
            'grouped, template'     => self::draw('kim', [$name, ['do' => 'site_setting', 'key' => 'collective_kim_list_grouped_template',
                'value' => SiteSettingsRepo::defaultCollectiveKimListGroupedTemplate()]], ['luster_kim_group_by_subject' => true]),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            $html = (string) end($r['embeds'])['html'];
            self::assertStringContainsString('{kim_join_url} {kim_nav} {if_kim_list_url}', $html, $label);
            self::assertSame(1, substr_count($html, 'class="fl-kim-nav"'), $label);
        }
    }

    public function testThePreviewsFillThePageTokens(): void
    {
        $steps = [];
        foreach (['SignupForm', 'UpdateForm', 'ResetForm', 'ListOverview', 'ListSubject', 'ListGrouped'] as $method) {
            $steps[] = ['do' => 'kim_preview', 'method' => $method, 'template' => '{kim_nav}' . self::PAGE_TOKENS];
        }
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => $steps]);

        self::assertNull($r['error']);
        self::assertCount(6, $r['reads']);
        foreach ($r['reads'] as $i => $html) {
            self::assertStringContainsString('[L:#][J:#][U:#][R:#][O:#][S:#][P:#][iL][iJ][iU][iR][iO][iS][iP]', (string) $html, (string) $i);
            // The Update preview shows both its pages: the sign-in, and the signed-in one.
            self::assertSame($i === 1 ? 2 : 1, substr_count((string) $html, 'class="fl-kim-nav"'), (string) $i);
        }
    }

    /**
     * The embeds' old file names (kim-list.php, kim-signup.php) still work for pages made
     * before the rename: the same page, printed or given back, with the page's settings.
     */
    public function testTheOldFileNamesDrawWhatTheNewOnesDraw(): void
    {
        $page = static fn(string $embed, bool $echo): array => ['layout' => 'owned', 'members' => [], 'steps' => [
            ['do' => 'kim_entry', 'as' => 'one', 'name' => 'Fan One', 'password' => 'one-password-1'],
            ['do' => 'embed', 'embed' => $embed, 'echo' => $echo, 'url' => 'https://fans.test/kim.php?id=1',
                'vars' => ['luster_kim_subject_id' => 1, 'luster_kim_preselect_id' => 1, 'luster_kim_reset_url' => 'my-reset.php']],
        ]];
        $scenarios = [];
        foreach (['kim-list' => 'kim', 'kim-signup' => 'kim-join'] as $old => $new) {
            foreach ([false => 'given back', true => 'printed'] as $echo => $how) {
                $scenarios["{$old} {$how}"] = $page($old, (bool) $echo);
                $scenarios["{$new} {$how}"] = $page($new, (bool) $echo);
            }
        }
        $results = $this->runScenarios($scenarios);

        // What differs from one drawing to the next: the form's one-time values and its
        // trap's name, and the "Powered by" line, which only a page's first drawing gets
        // (these share a process).
        $same = static fn(string $html): string => trim((string) preg_replace(
            ['#value="[^"]*"#', '#Captcha: [^<]*#', '#\s*<p class="fl-powered-by">.*?</p>#s', '#<div style="display:none" aria-hidden="true">.*?</div>#s'],
            ['value=""', 'Captcha:', '', ''],
            $html,
        ));
        foreach (['kim-list' => 'kim', 'kim-signup' => 'kim-join'] as $old => $new) {
            foreach (['given back' => 'html', 'printed' => 'printed'] as $how => $part) {
                $before = $results["{$old} {$how}"];
                $after  = $results["{$new} {$how}"];
                self::assertNull($before['error'], "{$old} {$how}");
                self::assertNull($after['error'], "{$new} {$how}");
                $drawn = (string) end($after['embeds'])[$part];
                self::assertStringContainsString('<a href="my-reset.php">Forgot Password</a>', $drawn, "{$new} {$how}: the page's setting");
                self::assertSame($same($drawn), $same((string) end($before['embeds'])[$part]), "{$old} {$how}");
            }
        }
        self::assertStringContainsString('Fan One', (string) end($results['kim-list given back']['embeds'])['html'], 'the listing the page picked');
        self::assertStringContainsString(' selected>', (string) end($results['kim-signup printed']['embeds'])['printed'], 'the listing the page picked');
    }

    public function testEveryKimDefaultStartsWithTheMenu(): void
    {
        $defaults = SiteSettingsRepo::collectiveDefaults();
        foreach (['kim_signup_form_template', 'kim_update_form_template', 'kim_reset_form_template',
                  'collective_kim_list_overview_template', 'collective_kim_list_subject_template',
                  'collective_kim_list_grouped_template'] as $key) {
            self::assertStringStartsWith(KimFormLinks::NAV . "\n", $defaults[$key], $key);
            self::assertStringNotContainsString('Back to', $defaults[$key], $key);
        }
    }

    // ------------------------------------------------------------------
    // Every KIM page, drawn
    // ------------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed>       $vars
     */
    private static function draw(string $embed, array $before = [], array $vars = [], string $url = ''): array
    {
        $step = ['do' => 'embed', 'embed' => $embed, 'vars' => $vars];
        if ($url !== '') {
            $step['url'] = $url;
        }

        return ['layout' => 'owned', 'members' => [], 'steps' => [...$before, $step]];
    }

    /** @param array<string, mixed> $r */
    private static function menuIn(array $r, string $label): string
    {
        self::assertNull($r['error'], $label);
        $html = (string) end($r['embeds'])['html'];
        self::assertSame(1, preg_match('#<p class="fl-kim-nav">.*?</p>#s', $html, $menu), $label . ': one menu');
        self::assertSame(1, substr_count($html, 'class="fl-kim-nav"'), $label . ': only one');
        self::assertStringNotContainsString('Back to', $html, $label . ': no back link');

        return $menu[0];
    }

    private static function expected(string $current): string
    {
        $items = [];
        foreach (KimNav::PAGES as $page => $label) {
            $items[] = $page === $current ? '<strong aria-current="page">' . $label . '</strong>' : self::DEFAULT_MENU_LINKS[$page];
        }

        return '<p class="fl-kim-nav">' . implode(' | ', $items) . '</p>';
    }

    public function testEveryKimPageHasTheMenuBuiltInAndFromItsTemplate(): void
    {
        $saved = static fn(string $key): array => ['do' => 'site_setting', 'key' => $key, 'value' => SiteSettingsRepo::collectiveDefaults()[$key]];

        $results = $this->runScenarios([
            'sign up'            => self::draw('kim-join'),
            'sign up, template'  => self::draw('kim-join', [$saved('kim_signup_form_template')]),
            'update'             => self::draw('kim-update'),
            'update, template'   => self::draw('kim-update', [$saved('kim_update_form_template')]),
            'reset'              => self::draw('kim-reset'),
            'reset, template'    => self::draw('kim-reset', [$saved('kim_reset_form_template')]),
            'list'               => self::draw('kim'),
            'list, template'     => self::draw('kim', [$saved('collective_kim_list_overview_template')]),
            'grouped'            => self::draw('kim', [], ['luster_kim_group_by_subject' => true]),
        ]);

        $current = [
            'sign up' => 'signup', 'sign up, template' => 'signup', 'update' => 'update', 'update, template' => 'update',
            'reset' => 'reset', 'reset, template' => 'reset', 'list' => 'list', 'list, template' => 'list', 'grouped' => 'list',
        ];
        foreach ($results as $label => $r) {
            self::assertSame(self::expected($current[$label]), self::menuIn($r, $label), $label);
        }
    }

    public function testOneListingsSignUpsHaveTheMenuWithAWayBack(): void
    {
        $results = $this->runScenarios([
            'built in' => self::draw('kim', [], ['luster_kim_subject_id' => 1], 'https://fans.test/kim.php?id=1'),
            'template' => self::draw('kim', [['do' => 'site_setting', 'key' => 'collective_kim_list_subject_template',
                'value' => SiteSettingsRepo::defaultCollectiveKimListSubjectTemplate()]], ['luster_kim_subject_id' => 1], 'https://fans.test/kim.php?id=1'),
        ]);

        foreach ($results as $label => $r) {
            self::assertStringStartsWith('<p class="fl-kim-nav"><a href="kim.php"><strong>View List</strong></a> | ', self::menuIn($r, $label), $label);
        }
    }

    public function testEveryConfirmationHasTheMenuToo(): void
    {
        $keep   = ['keep_flashes' => true];
        $entry  = ['do' => 'kim_entry', 'as' => 'mine', 'name' => 'Fan A', 'password' => 'one-password-1'];
        $signIn = ['do' => 'kim_sign_in', 'password' => 'one-password-1'];

        $results = $this->runScenarios([
            'signed up'     => self::draw('kim-join', [['do' => 'kim_signup'] + $keep]),
            'reset asked'   => self::draw('kim-reset', [$entry, ['do' => 'kim_reset_request'] + $keep]),
            'password set'  => self::draw('kim-reset', [$entry, ['do' => 'kim_reset_token', 'entry' => 'mine'],
                ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-22'] + $keep]),
            'entry saved'   => self::draw('kim-update', [$entry, $signIn, ['do' => 'kim_save', 'entries' => ['mine'], 'post' => ['new_name' => 'Changed']] + $keep]),
            'entry removed' => self::draw('kim-update', [$entry, $signIn, ['do' => 'kim_save', 'removes' => ['mine']] + $keep]),
        ]);

        $current = ['signed up' => 'signup', 'reset asked' => 'reset', 'password set' => 'reset', 'entry saved' => 'update', 'entry removed' => 'update'];
        foreach ($results as $label => $r) {
            $menu = self::menuIn($r, $label);
            $html = (string) end($r['embeds'])['html'];
            self::assertSame(self::expected($current[$label]), $menu, $label);
            self::assertStringNotContainsString('<form', $html, $label . ': the confirmation, not the form');
            self::assertMatchesRegularExpression('#^(<div class="fl-embed fl-embed--kim-update"><div class="fl-kim">)?<p class="fl-kim-nav">#', ltrim($html), $label . ': the menu comes first');
        }
    }

    public function testAPageCanLeaveTheMenuOut(): void
    {
        $saved = static fn(string $key): array => ['do' => 'site_setting', 'key' => $key, 'value' => SiteSettingsRepo::collectiveDefaults()[$key]];
        $off   = ['luster_kim_nav' => false];
        $one   = $off + ['luster_kim_subject_id' => 1];

        $results = $this->runScenarios([
            'sign up'               => self::draw('kim-join', [], $off),
            'sign up, template'     => self::draw('kim-join', [$saved('kim_signup_form_template')], $off),
            'signed up'             => self::draw('kim-join', [['do' => 'kim_signup', 'keep_flashes' => true]], $off),
            'update'                => self::draw('kim-update', [], $off),
            'update, template'      => self::draw('kim-update', [$saved('kim_update_form_template')], $off),
            'reset'                 => self::draw('kim-reset', [], $off),
            'reset, template'       => self::draw('kim-reset', [$saved('kim_reset_form_template')], $off),
            'list'                  => self::draw('kim', [], $off),
            'list, template'        => self::draw('kim', [$saved('collective_kim_list_overview_template')], $off),
            'grouped'               => self::draw('kim', [], $off + ['luster_kim_group_by_subject' => true]),
            'grouped, template'     => self::draw('kim', [$saved('collective_kim_list_grouped_template')], $off + ['luster_kim_group_by_subject' => true]),
            'one listing'           => self::draw('kim', [], $one, 'https://fans.test/kim.php?id=1'),
            'one listing, template' => self::draw('kim', [$saved('collective_kim_list_subject_template')], $one, 'https://fans.test/kim.php?id=1'),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            $html = (string) end($r['embeds'])['html'];
            self::assertNotSame('', trim($html), $label);
            self::assertStringNotContainsString('fl-kim-nav', $html, $label);
            self::assertStringNotContainsString(KimFormLinks::NAV, $html, $label);
        }
    }

    /**
     * A page with the list and the sign-up form on it (Fanatically's KIM page, through
     * its bridge, is one): the list's menu only, and its Join KIM goes down to the form.
     */
    public function testAPageWithTheListAndTheFormHasOneMenuThatGoesToTheForm(): void
    {
        $page = static fn(array ...$before): array => ['layout' => 'owned', 'members' => [], 'steps' => [
            ...$before,
            // One page: the list draws first, so it keeps any confirmation for the form.
            ['do' => 'embed', 'embed' => 'kim', 'keep_flashes' => true, 'vars' => ['luster_kim_group_by_subject' => true, 'luster_kim_join_url' => '#fl-kim-join']],
            ['do' => 'embed', 'embed' => 'kim-join', 'vars' => ['luster_kim_nav' => false]],
        ]];

        $template = ['do' => 'site_setting', 'key' => 'kim_signup_form_template', 'value' => SiteSettingsRepo::defaultKimSignupFormTemplate()];
        // After a sign-up the browser comes back to the same page, the confirmation waiting.
        $signedUp = ['do' => 'kim_signup', 'keep_flashes' => true];
        $results  = $this->runScenarios([
            'built in'                  => $page(),
            'template'                  => $page($template),
            'after a sign-up'           => $page($signedUp),
            'after a sign-up, template' => $page($template, $signedUp),
        ]);
        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            $html = implode('', array_column($r['embeds'], 'html'));
            self::assertSame(1, substr_count($html, 'class="fl-kim-nav"'), $label . ': one menu');
            self::assertSame(1, substr_count($html, '<a href="#fl-kim-join">Join KIM</a>'), $label);
            self::assertSame(1, substr_count($html, 'id="fl-kim-join"'), $label . ': where Join KIM goes');
            self::assertLessThan(strpos($html, 'id="fl-kim-join"'), strpos($html, 'href="#fl-kim-join"'), $label);
            self::assertGreaterThan(strpos($html, 'id="fl-kim-join"'), strpos($html, '<form'), $label . ': the form is in it');

            $thanks = strpos($html, 'Thank you for signing up!');
            if (str_starts_with($label, 'after')) {
                self::assertIsInt($thanks, $label . ': the confirmation shows');
                self::assertGreaterThan(strpos($html, 'id="fl-kim-join"'), $thanks, $label . ': in the form\'s box');
                self::assertLessThan(strpos($html, '<form'), $thanks, $label . ': above the form');
                self::assertSame(1, substr_count($html, 'Thank you for signing up!'), $label);
            } else {
                self::assertFalse($thanks, $label);
            }
        }
    }

    /**
     * The join page's address on a host page is $luster_kim_join_url, like its token;
     * its older name still works, and the new one wins when a page sets both.
     */
    public function testTheJoinPagesAddressTakesItsNewNameAndItsOldOne(): void
    {
        $join = '<a href="my-join.php">Join KIM</a>';
        foreach (['kim', 'kim-update', 'kim-reset'] as $embed) {
            foreach ([
                'new name' => ['luster_kim_join_url' => 'my-join.php'],
                'old name' => ['luster_kim_signup_url' => 'my-join.php'],
                'both'     => ['luster_kim_join_url' => 'my-join.php', 'luster_kim_signup_url' => 'old-join.php'],
            ] as $label => $vars) {
                self::assertStringContainsString($join, self::menuIn($this->runOne(self::draw($embed, [], $vars)), "{$embed}, {$label}"));
            }
            $hidden = self::menuIn($this->runOne(self::draw($embed, [], ['luster_kim_join_url' => '', 'luster_kim_signup_url' => 'old-join.php'])), "{$embed}, hidden");
            self::assertStringNotContainsString('Join KIM', $hidden, "{$embed}: '' under the new name leaves it out");
        }
    }

    public function testAHostPageCanLeaveAPageOutOfTheMenu(): void
    {
        $r = $this->runOne(self::draw('kim-join', [], ['luster_kim_list_url' => '', 'luster_kim_reset_url' => 'my-reset.php']));

        self::assertSame(
            '<p class="fl-kim-nav"><strong aria-current="page">Join KIM</strong> | ' . self::DEFAULT_MENU_LINKS['update']
                . ' | <a href="my-reset.php">Forgot Password</a></p>',
            self::menuIn($r, 'host page'),
        );
    }
}
