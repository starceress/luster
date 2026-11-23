<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The affiliates embed with $luster_affiliates_apply_form = 'never', which the
 * Listing Admin bridge's show-form.php sets because it draws its own application
 * form after the list: no apply form and no toggle, in the built-in layout or a
 * template that has their tokens, and the application form's message after it was
 * sent stays for that form. {affiliate_apply_url} still works. Without the option
 * nothing changes.
 *
 * Runs the real embeds through member-auth-harness.php.
 */
final class AffiliatesApplyFormNeverTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const NEVER = ['luster_affiliates_apply_form' => 'never'];

    /** A template with every apply token, each inside brackets so an empty one shows as []. */
    private const TEMPLATE = '<div class="t">[{affiliate_apply_toggle}][{affiliate_apply_form}]<a class="t-apply" href="{affiliate_apply_url}">Apply</a></div>';

    /** What only the toggle and the form inside the list have in them. */
    private const TOGGLE = 'fl-affiliate-apply-toggle';
    private const FORM   = 'fl-affiliate-apply-form-wrap';

    /** @param list<array<string, mixed>> $steps */
    private static function scenario(array $steps): array
    {
        return ['layout' => 'owned', 'members' => [], 'steps' => [['do' => 'admin_user'], ...$steps]];
    }

    /** @return list<string> Each embed's HTML, in order. */
    private static function htmls(array $r): array
    {
        return array_column($r['embeds'], 'html');
    }

    public function testTheBuiltInLayoutShowsNoApplyFormOrToggle(): void
    {
        $r = $this->runScenarios([
            'as before' => self::scenario([['do' => 'embed', 'embed' => 'affiliates']]),
            'never'     => self::scenario([['do' => 'embed', 'embed' => 'affiliates', 'vars' => self::NEVER]]),
        ]);

        self::assertNull($r['as before']['error']);
        self::assertNull($r['never']['error']);
        [$before] = self::htmls($r['as before']);
        [$never]  = self::htmls($r['never']);

        self::assertStringContainsString(self::TOGGLE, $before, 'Without the option the toggle shows');
        self::assertStringContainsString('value="affiliate_apply:1"', $before, 'and the form inside');
        self::assertStringContainsString('fl-embed--affiliates', $never);
        self::assertStringNotContainsString(self::TOGGLE, $never);
        self::assertStringNotContainsString(self::FORM, $never);
        self::assertStringNotContainsString('affiliate_apply:', $never);
    }

    /** A listing's template and the collective's: the toggle and form tokens come out empty, the link stays. */
    public function testATemplateWithTheTokensGetsNeitherButKeepsTheLink(): void
    {
        $listing    = ['do' => 'site_setting', 'key' => 'listing_default_affiliates_section_template', 'value' => self::TEMPLATE];
        $collective = ['do' => 'site_setting', 'key' => 'collective_affiliates_section_template', 'value' => self::TEMPLATE];

        $r = $this->runScenarios([
            'listing'                => self::scenario([$listing, ['do' => 'embed', 'embed' => 'affiliates']]),
            'listing, never'         => self::scenario([$listing, ['do' => 'embed', 'embed' => 'affiliates', 'vars' => self::NEVER]]),
            'collective'             => self::scenario([$collective, ['do' => 'embed', 'embed' => 'affiliates', 'listing' => 0]]),
            'collective, never'      => self::scenario([$collective, ['do' => 'embed', 'embed' => 'affiliates', 'listing' => 0, 'vars' => self::NEVER]]),
            'listing, another value' => self::scenario([$listing, ['do' => 'embed', 'embed' => 'affiliates', 'vars' => ['luster_affiliates_apply_form' => 'Never']]]),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            $html = self::htmls($result)[0];
            self::assertStringContainsString('<div class="t">', $html, "{$label}: the template was used");
            self::assertMatchesRegularExpression('#<a class="t-apply" href="https?://[^"]+">Apply</a>#', $html, "{$label}: {affiliate_apply_url} still works");

            if (str_ends_with($label, ', never')) {
                self::assertStringContainsString('<div class="t">[][]', $html, "{$label}: both tokens empty");
                self::assertStringNotContainsString('affiliate_apply:', $html, $label);
            } else {
                self::assertStringContainsString(self::TOGGLE, $html, $label);
                self::assertStringContainsString(self::FORM, $html, $label);
            }
        }
    }

    /**
     * The point of 'never': after an application is sent, its message waits in the
     * session for the application form. A list that drew its own form would show
     * the message there and use it up, and the page's real form would show nothing.
     */
    public function testTheApplicationFormsMessageWaitsForThatForm(): void
    {
        // Sent from the application form, whose marker names the listing, as the real one does.
        $sent = static fn(array $listVars): array => self::scenario([
            ['do' => 'affiliate', 'post' => ['_luster_embed_form' => 'affiliate_apply:1'], 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'affiliates', 'vars' => $listVars, 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'affiliate-apply', 'same_page' => true],
        ]);
        $r = $this->runScenarios(['never' => $sent(self::NEVER), 'as before' => $sent([])]);

        $key = 'lstr_flash_success_html:affiliate_apply:1';
        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            self::assertArrayHasKey($key, $result['flashes'][1], "{$label}: the application was sent");
        }
        $message = (string) $r['never']['flashes'][1][$key];
        self::assertNotSame('', trim(strip_tags($message)));

        [$list, $form] = self::htmls($r['never']);
        self::assertArrayHasKey($key, $r['never']['flashes'][2], 'The list left the message alone');
        self::assertStringNotContainsString($message, $list);
        self::assertStringContainsString($message, $form, 'The application form shows it');
        self::assertArrayNotHasKey($key, $r['never']['flashes'][3], 'and that used it up');

        [$list, $form] = self::htmls($r['as before']);
        self::assertArrayNotHasKey($key, $r['as before']['flashes'][2], 'Without the option the list uses it up');
        self::assertStringContainsString($message, $list);
        self::assertStringNotContainsString($message, $form);
    }
}
