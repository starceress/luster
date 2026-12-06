<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Core\TemplateEngine;
use Luster\Repositories\SiteSettingsRepo;
use PHPUnit\Framework\TestCase;

/**
 * The KIM forms link to the other KIM pages from their templates, so an owner can
 * move, restyle or delete the links: the KIM menu ({kim_nav}) at the top of each.
 * Templates saved before Migration 112 get it added once; templates saved with the
 * older link rows under the form keep them, and those still work.
 */
final class KimFormLinksTest extends TestCase
{
    /**
     * The link rows Migration 112 put under saved templates, before the menu. Saved
     * templates can still hold them, so the conditions that drive them still matter.
     */
    private const OLD_SIGNUP_ROW = '{if_kim_any_link}<p class="fl-kim-meta">Already signed up?'
        . ' {if_kim_update_url}<a href="{kim_update_url}">Update your entry</a>{/if_kim_update_url}'
        . ' {if_lost_password_url}{if_kim_update_url}&middot; {/if_kim_update_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}'
        . ' {if_kim_list_url}{if_kim_link_before_list}&middot; {/if_kim_link_before_list}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}'
        . '</p>{/if_kim_any_link}';

    private const OLD_UPDATE_ROW = '{if_kim_any_link}<p class="fl-kim-meta">'
        . '{if_lost_password_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}'
        . ' {if_kim_list_url}{if_lost_password_url}&middot; {/if_lost_password_url}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}'
        . '</p>{/if_kim_any_link}';

    private const UPDATE_LINK = '<a href="u">Update your entry</a>';
    private const RESET_LINK  = '<a href="r">Forgot password?</a>';
    private const LIST_LINK   = '<a href="l">View the KIM list</a>';

    /**
     * @return array<string, array{0: string}>
     */
    public static function forms(): array
    {
        return [
            'signup' => ['kim_signup_form_template'],
            'update' => ['kim_update_form_template'],
            'reset'  => ['kim_reset_form_template'],
        ];
    }

    /**
     * @dataProvider forms
     */
    public function testEachDefaultStartsWithTheMenu(string $key): void
    {
        self::assertStringStartsWith(KimFormLinks::NAV . "\n<h2 ", SiteSettingsRepo::collectiveDefaults()[$key]);
    }

    /**
     * @dataProvider forms
     */
    public function testAnUneditedSavedTemplateEndsUpExactlyLikeTheDefault(string $key): void
    {
        $default     = SiteSettingsRepo::collectiveDefaults()[$key];
        $savedBefore = substr($default, strlen(KimFormLinks::NAV . "\n"));

        self::assertSame($default, KimFormLinks::addTo($key, $savedBefore));
    }

    /**
     * @dataProvider forms
     */
    public function testTheMenuGoesAtTheTopOfAnOwnersTemplate(string $key): void
    {
        $result = KimFormLinks::addTo($key, "\n<div class=\"mine\">{submit_button}</div>\n");

        self::assertSame(KimFormLinks::NAV . "\n<div class=\"mine\">{submit_button}</div>\n", $result);
    }

    /**
     * @dataProvider forms
     */
    public function testTheMenuIsOnlyAddedOnce(string $key): void
    {
        $once = KimFormLinks::addTo($key, '{submit_button}');

        self::assertSame($once, KimFormLinks::addTo($key, $once));
        self::assertSame('<p>Mine</p>{kim_nav}{submit_button}', KimFormLinks::addTo($key, '<p>Mine</p>{kim_nav}{submit_button}'), 'wherever the owner put it');
    }

    /**
     * @dataProvider forms
     */
    public function testABlankTemplateIsLeftAlone(string $key): void
    {
        self::assertSame('', KimFormLinks::addTo($key, ''));
        self::assertSame("  \n", KimFormLinks::addTo($key, "  \n"));
    }

    /**
     * A template saved with the older link rows already links to the other pages: it
     * keeps its rows and gets no menu on top.
     *
     * @dataProvider forms
     */
    public function testATemplateWithTheOlderLinkRowsIsLeftAlone(string $key): void
    {
        foreach (['{submit_button}' . self::OLD_SIGNUP_ROW, '{submit_button}' . self::OLD_UPDATE_ROW, '<a href="{kim_update_url}">Back</a>'] as $saved) {
            self::assertSame($saved, KimFormLinks::addTo($key, $saved));
        }
    }

    public function testAnUnknownTemplateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        KimFormLinks::addTo('owned_template', 'anything');
    }

    /**
     * @dataProvider signUpLinks
     */
    public function testAnOlderSignUpRowStillShowsEachAvailableLinkOnItsOwn(string $update, string $reset, string $list, string $expected): void
    {
        $html = self::fill(self::OLD_SIGNUP_ROW, KimFormLinks::signUpConditions($update, $reset, $list), [
            'kim_update_url' => $update, 'lost_password_url' => $reset, 'kim_list_url' => $list,
        ]);

        self::assertSame($expected, $html);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function signUpLinks(): array
    {
        $open = '<p class="fl-kim-meta">Already signed up? ';
        $dot  = ' &middot; ';

        return [
            'all three'         => ['u', 'r', 'l', $open . self::UPDATE_LINK . $dot . self::RESET_LINK . $dot . self::LIST_LINK . '</p>'],
            'update and reset'  => ['u', 'r', '', $open . self::UPDATE_LINK . $dot . self::RESET_LINK . ' </p>'],
            'update and list'   => ['u', '', 'l', $open . self::UPDATE_LINK . $dot . self::LIST_LINK . '</p>'],
            'update only'       => ['u', '', '', $open . self::UPDATE_LINK . ' </p>'],
            'no update link'    => ['', 'r', 'l', $open . self::RESET_LINK . $dot . self::LIST_LINK . '</p>'],
            'reset only'        => ['', 'r', '', $open . self::RESET_LINK . ' </p>'],
            'list only'         => ['', '', 'l', $open . self::LIST_LINK . '</p>'],
            'none'              => ['', '', '', ''],
        ];
    }

    /**
     * @dataProvider updateLinks
     */
    public function testAnOlderUpdateRowStillShowsEachAvailableLinkOnItsOwn(string $reset, string $list, string $expected): void
    {
        $html = self::fill('FORM ' . self::OLD_UPDATE_ROW, KimFormLinks::updateConditions($reset, $list), [
            'lost_password_url' => $reset, 'kim_list_url' => $list,
        ]);

        self::assertSame($expected, $html);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function updateLinks(): array
    {
        $open = 'FORM <p class="fl-kim-meta">';

        return [
            'both'       => ['r', 'l', $open . self::RESET_LINK . ' &middot; ' . self::LIST_LINK . '</p>'],
            'reset only' => ['r', '', $open . self::RESET_LINK . ' </p>'],
            'list only'  => ['', 'l', $open . ' ' . self::LIST_LINK . '</p>'],
            'none'       => ['', '', 'FORM'],
        ];
    }

    public function testAnOldPackGetsTheMenuAndNothingElseChanges(): void
    {
        $templates = ['kim_signup_form_template' => 'MINE', 'owned_template' => 'OWNED', 'kim_reset_form_template' => null];

        $result = KimFormLinks::addToOldPack(['luster_version' => '1.0.0-5'], $templates);

        self::assertSame(KimFormLinks::NAV . "\nMINE", $result['kim_signup_form_template']);
        self::assertSame('OWNED', $result['owned_template']);
        self::assertNull($result['kim_reset_form_template']);
    }

    public function testAPackFromAfterTheLinksMovedIsLeftAlone(): void
    {
        $templates = ['kim_signup_form_template' => 'I DELETED THE LINKS'];

        self::assertSame($templates, KimFormLinks::addToOldPack([KimFormLinks::PACK_MARKER => true], $templates));
    }

    public function testOnlyHistoryFromBeforeTheMoveGetsTheMenu(): void
    {
        $key = 'kim_reset_form_template';

        self::assertSame(KimFormLinks::addTo($key, 'OLD'), KimFormLinks::forRevision($key, 'OLD', 5, 5), 'the last old entry');
        self::assertSame('NEW', KimFormLinks::forRevision($key, 'NEW', 6, 5), 'the links being gone was the owner\'s choice');
        self::assertSame('ANY', KimFormLinks::forRevision($key, 'ANY', 1, 0), 'a fresh install has no old entries');
        self::assertNull(KimFormLinks::forRevision($key, null, 1, 5));
        self::assertSame('OWNED', KimFormLinks::forRevision('owned_template', 'OWNED', 1, 5));
    }

    /**
     * A saved template draws the form on its own: the built-in page adds no menu and no
     * link row around it (the menu is the template's {kim_nav}).
     *
     * @dataProvider fragments
     */
    public function testATemplatedFormGetsNothingAddedAroundIt(string $fragment): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/default/addons/kim/' . $fragment);

        // The branch that prints a template runs from this check to its "return;".
        $start     = (int) strpos($source, '$form_html !== null');
        $templated = substr($source, $start, (int) strpos($source, 'return;', $start) - $start);

        self::assertStringContainsString('<?= $form_html ?>', $templated);
        self::assertStringNotContainsString('fl-kim-meta', $templated);
        self::assertStringNotContainsString('fl-form-links', $templated);
        self::assertStringNotContainsString('kim_nav', $templated);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fragments(): array
    {
        return ['signup' => ['signup.php'], 'update' => ['update.php'], 'reset' => ['reset.php']];
    }

    /**
     * The menu and the page tokens (old names too) go in through KimNav::fill() on every
     * KIM page (KimNavTest draws them); the two forms whose older link rows have groups
     * of their own still decide those.
     */
    public function testEachEmbedFillsInTheMenuAndDecidesTheOlderLinkGroups(): void
    {
        $root = dirname(__DIR__, 2) . '/public/embed/';

        foreach (['kim-join.php' => 'KimFormLinks::signUpConditions(', 'kim-update.php' => 'KimFormLinks::updateConditions(',
                  'kim-reset.php' => null, 'kim.php' => null] as $file => $decides) {
            $embed = (string) file_get_contents($root . $file);
            self::assertStringContainsString('KimNav::fill(', $embed, "{$file} fills in the menu and the page tokens");
            if ($decides !== null) {
                self::assertStringContainsString($decides, $embed, "{$file} decides which older link groups show");
            }
        }
    }

    public function testTheMigrationChecksItsOwnNumberAndKeepsHistory(): void
    {
        $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/public/migrate/index.php');
        $start  = (int) strpos($runner, '// --- Migration 112:');
        $block  = substr($runner, $start);

        // Re-opening the runner must never bring back links an owner has deleted.
        self::assertStringContainsString('WHERE migration_number = 112', $block);
        self::assertStringContainsString('lstr_template_revisions', $block);
        self::assertStringContainsString('KimFormLinks::addTo(', $block);
        self::assertStringContainsString('KimFormLinks::LAST_OLD_REVISION_SETTING', $block);
    }

    /**
     * Fills a template the way the embeds do, with whitespace tidied for comparing.
     *
     * @param array<string, bool>   $conditions
     * @param array<string, string> $urls
     */
    private static function fill(string $template, array $conditions, array $urls): string
    {
        $tokens = [];
        foreach ($urls as $name => $url) {
            $tokens['{' . $name . '}'] = $url;
        }

        return trim((string) preg_replace('/\s+/', ' ', strtr(TemplateEngine::conditionals($template, $conditions), $tokens)));
    }
}
