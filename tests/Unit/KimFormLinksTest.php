<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Core\TemplateEngine;
use Luster\Repositories\SiteSettingsRepo;
use PHPUnit\Framework\TestCase;

/**
 * The links under the KIM forms live in each form's template, so an owner can
 * reword, move, restyle or delete them. Templates saved before that was true
 * get them added once, by Migration 112.
 */
final class KimFormLinksTest extends TestCase
{
    private const UPDATE_LINK = '<a href="u">Update your entry</a>';
    private const RESET_LINK  = '<a href="r">Forgot your password?</a>';
    private const LIST_LINK   = '<a href="l">View the KIM list</a>';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function forms(): array
    {
        return [
            'signup' => ['kim_signup_form_template', KimFormLinks::SIGNUP],
            'update' => ['kim_update_form_template', KimFormLinks::UPDATE],
            'reset'  => ['kim_reset_form_template',  KimFormLinks::RESET],
        ];
    }

    /**
     * @dataProvider forms
     */
    public function testAnUneditedSavedTemplateEndsUpExactlyLikeTheNewDefault(string $key, string $links): void
    {
        $default = SiteSettingsRepo::collectiveDefaults()[$key];
        self::assertStringEndsWith("\n\n" . $links, $default);

        $savedBefore = substr($default, 0, -strlen("\n\n" . $links));

        self::assertSame($default, KimFormLinks::addTo($key, $savedBefore));
    }

    /**
     * @dataProvider forms
     */
    public function testTheLinksGoAfterAnOwnersTemplate(string $key, string $links): void
    {
        $result = KimFormLinks::addTo($key, '<div class="mine">{submit_button}</div>' . "\n");

        self::assertStringStartsWith('<div class="mine">{submit_button}</div>' . "\n\n", $result);
        self::assertStringContainsString('fl-form-links', $result);
    }

    /**
     * @dataProvider forms
     */
    public function testTheLinksAreOnlyAddedOnce(string $key, string $links): void
    {
        $once = KimFormLinks::addTo($key, '{submit_button}');

        self::assertSame($once, KimFormLinks::addTo($key, $once));
    }

    /**
     * @dataProvider forms
     */
    public function testABlankTemplateIsLeftAlone(string $key, string $links): void
    {
        self::assertSame('', KimFormLinks::addTo($key, ''));
        self::assertSame("  \n", KimFormLinks::addTo($key, "  \n"));
    }

    public function testAnUpdateTemplateWithItsOwnForgotLinkDoesNotGetASecondOne(): void
    {
        $saved  = '{if_lost_password_url}<a href="{lost_password_url}">Lost it?</a>{/if_lost_password_url}';
        $result = KimFormLinks::addTo('kim_update_form_template', $saved);

        self::assertSame($saved . "\n\n" . KimFormLinks::UPDATE_LIST_ONLY, $result);
    }

    public function testAnUnknownTemplateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        KimFormLinks::addTo('owned_template', 'anything');
    }

    /**
     * @dataProvider signUpLinks
     */
    public function testTheSignUpLineShowsEachAvailableLinkOnItsOwn(string $update, string $reset, string $list, string $expected): void
    {
        $html = self::fill(KimFormLinks::SIGNUP, KimFormLinks::signUpConditions($update, $reset, $list), [
            'kim_update_url' => $update, 'lost_password_url' => $reset, 'kim_list_url' => $list,
        ]);

        self::assertSame($expected, $html);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function signUpLinks(): array
    {
        $open = '<p class="fl-form-links"> Already signed up? ';
        $dot  = ' &middot; ';

        return [
            'all three'         => ['u', 'r', 'l', $open . self::UPDATE_LINK . $dot . self::RESET_LINK . $dot . self::LIST_LINK . ' </p>'],
            'update and reset'  => ['u', 'r', '', $open . self::UPDATE_LINK . $dot . self::RESET_LINK . ' </p>'],
            'update and list'   => ['u', '', 'l', $open . self::UPDATE_LINK . $dot . self::LIST_LINK . ' </p>'],
            'update only'       => ['u', '', '', $open . self::UPDATE_LINK . ' </p>'],
            'no update link'    => ['', 'r', 'l', $open . self::RESET_LINK . $dot . self::LIST_LINK . ' </p>'],
            'reset only'        => ['', 'r', '', $open . self::RESET_LINK . ' </p>'],
            'list only'         => ['', '', 'l', $open . self::LIST_LINK . ' </p>'],
            'none'              => ['', '', '', ''],
        ];
    }

    /**
     * @dataProvider updateLinks
     */
    public function testASavedUpdateTemplateWithNoForgotLinkShowsEachAvailableLinkOnItsOwn(string $reset, string $list, string $expected): void
    {
        $html = self::fill(KimFormLinks::addTo('kim_update_form_template', 'FORM'), KimFormLinks::updateConditions($reset, $list), [
            'lost_password_url' => $reset, 'kim_list_url' => $list,
        ]);

        self::assertSame($expected, $html);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function updateLinks(): array
    {
        $open = 'FORM <p class="fl-form-links"> ';

        return [
            'both'       => ['r', 'l', $open . self::RESET_LINK . ' &middot; ' . self::LIST_LINK . ' </p>'],
            'reset only' => ['r', '', $open . self::RESET_LINK . ' </p>'],
            'list only'  => ['', 'l', $open . self::LIST_LINK . ' </p>'],
            'none'       => ['', '', 'FORM'],
        ];
    }

    public function testAnOldPackGetsTheLinksAndNothingElseChanges(): void
    {
        $templates = ['kim_signup_form_template' => 'MINE', 'owned_template' => 'OWNED', 'kim_reset_form_template' => null];

        $result = KimFormLinks::addToOldPack(['luster_version' => '1.0.0-5'], $templates);

        self::assertSame(KimFormLinks::addTo('kim_signup_form_template', 'MINE'), $result['kim_signup_form_template']);
        self::assertSame('OWNED', $result['owned_template']);
        self::assertNull($result['kim_reset_form_template']);
    }

    public function testAPackFromAfterTheLinksMovedIsLeftAlone(): void
    {
        $templates = ['kim_signup_form_template' => 'I DELETED THE LINKS'];

        self::assertSame($templates, KimFormLinks::addToOldPack([KimFormLinks::PACK_MARKER => true], $templates));
    }

    public function testOnlyHistoryFromBeforeTheMoveGetsTheLinks(): void
    {
        $key = 'kim_reset_form_template';

        self::assertSame(KimFormLinks::addTo($key, 'OLD'), KimFormLinks::forRevision($key, 'OLD', 5, 5), 'the last old entry');
        self::assertSame('NEW', KimFormLinks::forRevision($key, 'NEW', 6, 5), 'the links being gone was the owner\'s choice');
        self::assertSame('ANY', KimFormLinks::forRevision($key, 'ANY', 1, 0), 'a fresh install has no old entries');
        self::assertNull(KimFormLinks::forRevision($key, null, 1, 5));
        self::assertSame('OWNED', KimFormLinks::forRevision('owned_template', 'OWNED', 1, 5));
    }

    /**
     * @dataProvider fragments
     */
    public function testATemplatedFormNoLongerGetsAnAutomaticLine(string $fragment): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/default/addons/kim/' . $fragment);

        // The branch that prints a template runs from this check to its "return;".
        $start     = (int) strpos($source, '$form_html !== null');
        $templated = substr($source, $start, (int) strpos($source, 'return;', $start) - $start);

        self::assertStringContainsString('<?= $form_html ?>', $templated);
        self::assertStringNotContainsString('fl-kim-meta', $templated);
        self::assertStringNotContainsString('fl-form-links', $templated);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fragments(): array
    {
        return ['signup' => ['signup.php'], 'update' => ['update.php'], 'reset' => ['reset.php']];
    }

    public function testEachEmbedFillsInItsLinkTokens(): void
    {
        $root = dirname(__DIR__, 2) . '/public/embed/';

        foreach (['kim-signup.php' => [['{kim_update_url}', '{lost_password_url}', '{kim_list_url}'], 'KimFormLinks::signUpConditions('],
                  'kim-update.php' => [['{lost_password_url}', '{kim_list_url}'], 'KimFormLinks::updateConditions('],
                  'kim-reset.php'  => [['{kim_update_url}'], "'kim_update_url' =>"]] as $file => [$tokens, $decides]) {
            $embed = (string) file_get_contents($root . $file);
            self::assertStringContainsString($decides, $embed, "{$file} decides which links show");
            foreach ($tokens as $token) {
                self::assertStringContainsString("'{$token}'", $embed, "{$file} fills in {$token}");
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
