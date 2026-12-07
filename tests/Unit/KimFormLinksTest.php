<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Core\TemplateEngine;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Tests\Unit\Support\KimTemplatesV6;
use PHPUnit\Framework\TestCase;

/**
 * The KIM templates link to the other KIM pages with the KIM menu ({kim_nav}) at the
 * top of each, so an owner can move, restyle or delete it. Saved templates get it once
 * (Migrations 112 and 123, KimFormLinks::withMenu()), with the link lines Luster used to
 * write taken out; a link row an owner changed stays, and still works.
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
    public static function templates(): array
    {
        $keys = [];
        foreach (KimFormLinks::MENU_TEMPLATE_KEYS as $key) {
            $keys[$key] = [$key];
        }

        return $keys;
    }

    /**
     * @dataProvider templates
     */
    public function testEachDefaultStartsWithTheMenu(string $key): void
    {
        self::assertStringStartsWith(KimFormLinks::NAV . "\n<h1 ", SiteSettingsRepo::collectiveDefaults()[$key]);
    }

    /**
     * @dataProvider templates
     */
    public function testAnUneditedSavedTemplateEndsUpExactlyLikeTheDefault(string $key): void
    {
        $default     = SiteSettingsRepo::collectiveDefaults()[$key];
        $savedBefore = substr($default, strlen(KimFormLinks::NAV . "\n"));

        self::assertSame($default, KimFormLinks::withMenu($key, $savedBefore));
    }

    /**
     * What an owner who saved Collective Templates on v1.0.0-6 without changing them has,
     * Migration 112's rows included: the menu on top, the old link lines gone, nothing
     * else changed.
     *
     * @dataProvider templates
     */
    public function testEachTemplateAsV6SavedItGetsTheMenuInPlaceOfItsOldLinks(string $key): void
    {
        $result = KimFormLinks::withMenu($key, KimTemplatesV6::saved()[$key]);

        self::assertSame(KimTemplatesV6::withMenu()[$key], $result);
        foreach (['Already signed up?', 'Forgot password?', 'Forgot your password?', 'View the KIM list', 'Back to Update', 'Back to KIM List'] as $gone) {
            self::assertStringNotContainsString($gone, $result);
        }
    }

    /**
     * A template saved from a browser has CRLF line breaks. The old lines still come out,
     * and what's saved back keeps CRLF, so the next untouched save isn't a change.
     *
     * @dataProvider templates
     */
    public function testATemplateWithCrlfLineBreaksKeepsThem(string $key): void
    {
        $crlf = str_replace("\n", "\r\n", KimTemplatesV6::saved()[$key]);

        self::assertSame(str_replace("\n", "\r\n", KimTemplatesV6::withMenu()[$key]), KimFormLinks::withMenu($key, $crlf));
    }

    /**
     * @dataProvider templates
     */
    public function testTheMenuGoesAtTheTopOfAnOwnersTemplate(string $key): void
    {
        $result = KimFormLinks::withMenu($key, "\n<div class=\"mine\">{submit_button}</div>\n");

        self::assertSame(KimFormLinks::NAV . "\n<div class=\"mine\">{submit_button}</div>\n", $result);
    }

    /**
     * @dataProvider templates
     */
    public function testTheMenuIsOnlyAddedOnce(string $key): void
    {
        $once = KimFormLinks::withMenu($key, KimTemplatesV6::saved()[$key]);

        self::assertSame($once, KimFormLinks::withMenu($key, $once));
        $mine = '<p>Mine</p>{kim_nav}' . KimTemplatesV6::saved()[$key];
        self::assertSame($mine, KimFormLinks::withMenu($key, $mine), 'wherever the owner put it, and nothing else changes');
    }

    /**
     * @dataProvider templates
     */
    public function testABlankTemplateIsLeftAlone(string $key): void
    {
        self::assertSame('', KimFormLinks::withMenu($key, ''));
        self::assertSame("  \n", KimFormLinks::withMenu($key, "  \n"));
    }

    /**
     * Only lines exactly as Luster wrote them come out: one an owner changed is theirs,
     * stays where it is and still works (the conditions below).
     */
    public function testALinkLineTheOwnerChangedStays(): void
    {
        $changed = str_replace('Already signed up?', 'Been here before?', KimTemplatesV6::saved()['kim_signup_form_template']);
        self::assertSame(KimFormLinks::NAV . "\n" . $changed, KimFormLinks::withMenu('kim_signup_form_template', $changed));

        $mine = '{submit_button}' . self::OLD_UPDATE_ROW;
        self::assertSame(KimFormLinks::NAV . "\n" . $mine, KimFormLinks::withMenu('kim_update_form_template', $mine));
    }

    /**
     * An owner who moved Luster's row, or put their own words around it: the row comes
     * out wherever it is, and their words stay.
     */
    public function testLustersOwnRowComesOutWhereverItIs(): void
    {
        $row   = '{if_kim_update_url}<p class="fl-kim-meta"><a href="{kim_update_url}">&larr; Back to Update</a></p>{/if_kim_update_url}';
        $moved = $row . "\n<h2>Lost your password?</h2>\n{field_email}\n{submit_button}\n<p>Mine</p>";

        self::assertSame("{kim_nav}\n<h2>Lost your password?</h2>\n{field_email}\n{submit_button}\n<p>Mine</p>", KimFormLinks::withMenu('kim_reset_form_template', $moved));
    }

    /**
     * The list templates never had Migration 112's rows, so a form's row in one stays,
     * and the subject page's old way back only comes out of the subject template.
     */
    public function testEachTemplateLosesOnlyItsOwnOldLines(): void
    {
        $back = '{if_kim_overview_url}<p><a href="{kim_overview_url}">&larr; Back to KIM List</a></p>{/if_kim_overview_url}';

        self::assertSame("{kim_nav}\nLIST\n" . $back, KimFormLinks::withMenu('collective_kim_list_grouped_template', "LIST\n" . $back));
        self::assertSame("{kim_nav}\nLIST", KimFormLinks::withMenu('collective_kim_list_subject_template', "LIST\n" . $back));
    }

    public function testAnUnknownTemplateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        KimFormLinks::withMenu('owned_template', 'anything');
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
        $templates = [
            'kim_signup_form_template'             => 'MINE',
            'collective_kim_list_subject_template' => KimTemplatesV6::saved()['collective_kim_list_subject_template'],
            'owned_template'                       => 'OWNED',
            'kim_reset_form_template'              => null,
        ];

        $result = KimFormLinks::addToOldPack(['luster_version' => '1.0.0-5'], $templates);

        self::assertSame(KimFormLinks::NAV . "\nMINE", $result['kim_signup_form_template']);
        self::assertSame(KimTemplatesV6::withMenu()['collective_kim_list_subject_template'], $result['collective_kim_list_subject_template']);
        self::assertSame('OWNED', $result['owned_template']);
        self::assertNull($result['kim_reset_form_template']);
    }

    /**
     * A pack exported after Migration 112 but before 123 has the rows under its forms:
     * it gets what 123 gave saved templates.
     */
    public function testAPackFromBeforeTheMenuGetsItInPlaceOfItsRows(): void
    {
        $result = KimFormLinks::addToOldPack([KimFormLinks::PACK_MARKER => true], KimTemplatesV6::saved());

        self::assertSame(KimTemplatesV6::withMenu(), $result);
    }

    public function testAPackFromAfterTheMenuIsLeftAlone(): void
    {
        $templates = ['kim_signup_form_template' => 'I DELETED THE MENU', 'collective_kim_list_overview_template' => 'ME TOO'];

        self::assertSame($templates, KimFormLinks::addToOldPack([KimFormLinks::PACK_MARKER => true, KimFormLinks::MENU_PACK_MARKER => true], $templates));
    }

    /**
     * @dataProvider templates
     */
    public function testOnlyHistoryFromBeforeTheMenuGetsIt(string $key): void
    {
        self::assertSame(KimFormLinks::withMenu($key, 'OLD'), KimFormLinks::forRevision($key, 'OLD', 5, 5), 'the last old entry');
        self::assertSame('NEW', KimFormLinks::forRevision($key, 'NEW', 6, 5), 'the menu being gone was the owner\'s choice');
        self::assertSame('ANY', KimFormLinks::forRevision($key, 'ANY', 1, 0), 'a fresh install has no old entries');
        self::assertNull(KimFormLinks::forRevision($key, null, 1, 5));
    }

    public function testOtherTemplatesHistoryComesBackAsItWas(): void
    {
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

    /**
     * @dataProvider migrations
     */
    public function testEachMigrationChecksItsOwnNumberAndKeepsHistory(int $number, string $keys, string $setting): void
    {
        $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/public/migrate/index.php');
        $start  = (int) strpos($runner, "// --- Migration {$number}:");
        $end    = strpos($runner, '// --- Migration ' . ($number + 1) . ':') ?: strpos($runner, '// Build results HTML');
        $block  = substr($runner, $start, (int) $end - $start);

        // Re-opening the runner must never bring back links or a menu an owner has deleted.
        self::assertStringContainsString("WHERE migration_number = {$number}", $block);
        self::assertStringContainsString('lstr_template_revisions', $block);
        self::assertStringContainsString("KimFormLinks::{$keys} as", $block);
        // 112 gives the forms what 123 gives every KIM template, so an install that runs
        // both at once ends up like one that ran 112 first.
        self::assertStringContainsString('KimFormLinks::withMenu(', $block);
        self::assertStringContainsString("KimFormLinks::{$setting}", $block);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function migrations(): array
    {
        return [
            '112' => [KimFormLinks::MIGRATION, 'TEMPLATE_KEYS', 'LAST_OLD_REVISION_SETTING'],
            '123' => [KimFormLinks::MENU_MIGRATION, 'MENU_TEMPLATE_KEYS', 'MENU_LAST_OLD_REVISION_SETTING'],
        ];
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
