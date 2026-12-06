<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The KIM Sign Up form's reset link (the KIM menu's Forgot Password, or a saved
 * template's own "Forgot password?"). With no Password Reset page saved in
 * Collective Settings it goes to kim-reset.php, the same page the KIM Update form and
 * every KIM email use, instead of not showing at all. A saved page wins, and a host
 * page's own $luster_kim_reset_url wins over both.
 *
 * Drawn for real, both with Luster's built-in layout and with a saved form template.
 */
final class KimSignupResetLinkTest extends TestCase
{
    use RunsMemberAuthHarness;

    /** A saved Sign Up template with just the reset link in it. */
    private const TEMPLATE = ['do' => 'site_setting', 'key' => 'kim_signup_form_template',
        'value' => '{field_email}{if_lost_password_url}<a class="t-reset" href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}{submit_button}'];

    private const SAVED_PAGE = ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test/kim/lost.php'];

    /** @param list<array<string, mixed>> $steps */
    private static function draw(array $steps, array $vars = []): array
    {
        return ['layout' => 'owned', 'members' => [], 'steps' => [...$steps, ['do' => 'embed', 'embed' => 'kim-signup', 'vars' => $vars]]];
    }

    /** @param array<string, mixed> $r */
    private static function resetHref(array $r, string $label): ?string
    {
        self::assertNull($r['error'], $label);
        $html = (string) end($r['embeds'])['html'];
        self::assertStringContainsString('kim-email', $html, $label . ': the form was drawn');

        // The KIM menu's "Forgot Password", or a saved template's own "Forgot password?" link.
        return preg_match('#<a[^>]*href="([^"]*)"[^>]*>Forgot (?:your )?[Pp]assword\??</a>#', $html, $m) === 1 ? html_entity_decode($m[1]) : null;
    }

    public function testTheLinkGoesWhereItShould(): void
    {
        $results = $this->runScenarios([
            'built-in, nothing saved'   => self::draw([]),
            'template, nothing saved'   => self::draw([self::TEMPLATE]),
            'built-in, a saved page'    => self::draw([self::SAVED_PAGE]),
            'template, a saved page'    => self::draw([self::TEMPLATE, self::SAVED_PAGE]),
            'the host page\'s own link' => self::draw([self::SAVED_PAGE], ['luster_kim_reset_url' => 'https://fans.test/mine.php']),
        ]);

        $expected = [
            'built-in, nothing saved'   => 'kim-reset.php',
            'template, nothing saved'   => 'kim-reset.php',
            'built-in, a saved page'    => 'https://fans.test/kim/lost.php',
            'template, a saved page'    => 'https://fans.test/kim/lost.php',
            'the host page\'s own link' => 'https://fans.test/mine.php',
        ];
        foreach ($results as $label => $r) {
            self::assertSame($expected[$label], self::resetHref($r, $label), $label);
        }
    }

    /** A host page can still leave the link out, by setting its own address to nothing. */
    public function testAHostPageCanStillLeaveItOut(): void
    {
        $r = $this->runOne(self::draw([], ['luster_kim_reset_url' => '']));

        self::assertNull(self::resetHref($r, 'blank host link'));
    }
}
