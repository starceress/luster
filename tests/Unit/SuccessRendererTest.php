<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\SuccessRenderer;
use PHPUnit\Framework\TestCase;

final class SuccessRendererTest extends TestCase
{
    // -----------------------------------------------------------------------
    // Default (empty template) path
    // -----------------------------------------------------------------------

    /** @return list<string> */
    private static function knownActions(): array
    {
        return [
            'joined-pending', 'updated', 'updated-pending',
            'removed', 'reset-sent', 'reset-done', 'code-submitted',
            'kim-signed-up', 'kim-updated', 'kim-email-changed', 'kim-reset-done', 'kim-removed',
            'adopt-submitted', 'contact-sent', 'affiliate-apply-sent',
        ];
    }

    public function testRemovingKimEntriesSaysSoInsteadOfDone(): void
    {
        $html = SuccessRenderer::render('', 'kim-removed');
        self::assertStringContainsString('KIM List entries have been removed', $html);
        self::assertStringNotContainsString('Done.', $html);
        self::assertSame('yes', SuccessRenderer::render('{if_kim_removed}yes{/if_kim_removed}', 'kim-removed'));
    }

    // -----------------------------------------------------------------------
    // A listing's default Success Message
    // -----------------------------------------------------------------------

    public function testTheDefaultListingMessageHasAPartForEachListingMoment(): void
    {
        $default = SuccessRenderer::defaultListingTemplate();
        self::assertSame(
            ['joined-pending', 'updated', 'updated-pending', 'removed', 'reset-sent', 'reset-done', 'code-submitted', 'adopt-submitted', 'contact-sent', 'affiliate-apply-sent'],
            SuccessRenderer::LISTING_ACTIONS,
        );
        foreach (SuccessRenderer::LISTING_ACTIONS as $action) {
            $condition = str_replace('-', '_', $action);
            self::assertSame(1, substr_count($default, '{if_' . $condition . '}'), $action);
            self::assertSame(1, substr_count($default, '{/if_' . $condition . '}'), $action);
        }
        self::assertCount(10, explode("\n", $default), 'one part to a line');
    }

    /** Saving the default unchanged must change nothing anyone sees. */
    public function testTheDefaultListingMessageDrawsEachMomentsBuiltInMessage(): void
    {
        $default = SuccessRenderer::defaultListingTemplate();
        $context = ['fan_name' => 'Alice', 'listing_title' => 'Moon FL', 'sender_name' => 'Usagi', 'aff_name' => 'Moonlit Fans'];
        foreach (SuccessRenderer::LISTING_ACTIONS as $action) {
            $drawn = SuccessRenderer::render($default, $action, $context);
            self::assertSame(SuccessRenderer::render('', $action, $context), trim($drawn), $action);
            if (!str_contains(SuccessRenderer::defaultTemplate($action), '{')) {
                self::assertSame(SuccessRenderer::defaultTemplate($action), trim($drawn), $action);
            }
        }
        self::assertSame(
            '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>',
            trim(SuccessRenderer::render($default, 'contact-sent', $context)),
        );
    }

    // -----------------------------------------------------------------------
    // A moment the saved message shows nothing for
    // -----------------------------------------------------------------------

    /** @return array<string, array{string, bool}> */
    public static function shownOrNot(): array
    {
        $nbsp = "\u{00A0}";
        $zwsp = "\u{200B}";
        return [
            'nothing'                     => ['', true],
            'tags only'                   => ['<div class="fl-success"><p></p></div>', true],
            'spaces and line breaks'      => [" \n\t<p> </p>\r\n", true],
            '&nbsp;'                      => ['<p>&nbsp;</p>', true],
            '&#160;'                      => ['<p>&#160;</p>', true],
            '&#xA0;'                      => ['<p>&#xA0;</p>', true],
            'a raw no-break space'        => ['<p>' . $nbsp . '</p>', true],
            '&#8203; (zero-width space)'  => ['<p>&#8203;</p>', true],
            'a raw zero-width space'      => ['<p>' . $zwsp . '</p>', true],
            '&zwnj; and a BOM'            => ["<p>&zwnj;\u{FEFF}</p>", true],
            'a comment'                   => ['<!-- thanks! --><p></p>', true],
            'a style element'             => ['<style>.fl-success{color:red}</style>', true],
            'a script element'            => ['<script>var x = "hi";</script>', true],
            'a style, its tag quoting >'  => ['<style data-note="> </style>">/* hidden */</style>', true],
            'a script, its tag quoting >' => ["<script data-x='> </script>'>var x = 'hidden';</script>", true],
            'text after such a style'     => ['<style data-note="> </style>">/* hidden */</style><p>Thanks!</p>', false],
            'text'                        => ['<p>Thanks!</p>', false],
            'text after a no-break space' => ['<p>&nbsp;Thanks</p>', false],
            'one character'               => ['x', false],
            'an image'                    => ['<img src="thanks.gif" alt="">', false],
            'an image, capitals, no space' => ['<IMG/src=x>', false],
            'an image, a newline after'   => ["<img\nsrc=\"x\">", false],
            'an image, a tab after'       => ["<img\tsrc=\"x\">", false],
            'inline svg'                  => ['<svg viewBox="0 0 1 1"><circle r="1"/></svg>', false],
            'svg with a newline after'    => ["<svg\nwidth=\"1\"></svg>", false],
            'imgx is not an image'        => ['<imgx src="x">', true],
            'svgfoo is not svg'           => ['<svgfoo></svgfoo>', true],
            'an image only in a comment'  => ['<!-- <img src="x"> -->', true],
            'not valid UTF-8'             => ["<p>\xC3\x28</p>", false],
        ];
    }

    /** @dataProvider shownOrNot */
    public function testShowsNothingReadsTheMarkup(string $html, bool $nothing): void
    {
        self::assertSame($nothing, SuccessRenderer::showsNothing($html));
    }

    public function testAMomentTheMessageLeavesEmptyGetsItsBuiltInMessage(): void
    {
        $tpl = '{if_joined_pending}<p>Welcome, {fan_name}!</p>{/if_joined_pending}';
        self::assertSame('<p>Welcome, Alice!</p>', SuccessRenderer::render($tpl, 'joined-pending', ['fan_name' => 'Alice']));
        self::assertSame(SuccessRenderer::defaultTemplate('updated'), SuccessRenderer::render($tpl, 'updated'));
    }

    public function testAPartLeftWithOnlyANoBreakSpaceGetsTheBuiltInMessage(): void
    {
        $tpl = '{if_updated}<div class="fl-success"><p>&nbsp;</p></div>{/if_updated}';
        self::assertSame(SuccessRenderer::defaultTemplate('updated'), SuccessRenderer::render($tpl, 'updated'));
    }

    public function testAPartWithOnlyAPictureIsKept(): void
    {
        $tpl = "{if_updated}<img\nsrc=\"saved.gif\" alt=\"\">{/if_updated}";
        self::assertSame("<img\nsrc=\"saved.gif\" alt=\"\">", SuccessRenderer::render($tpl, 'updated'));
    }

    public function testDefaultContainsFlSuccessWrapperForAllActions(): void
    {
        foreach (self::knownActions() as $action) {
            $html = SuccessRenderer::render('', $action);
            self::assertStringContainsString('class="fl-success"', $html, "Action '$action' missing fl-success wrapper");
            self::assertStringContainsString('<p>', $html, "Action '$action' missing <p> tag");
        }
    }

    public function testUnknownActionReturnsGenericFallback(): void
    {
        $html = SuccessRenderer::render('', 'nonexistent-action');
        self::assertStringContainsString('fl-success', $html);
        self::assertStringContainsString('Done', $html);
    }

    public function testEachKnownActionHasDistinctDefault(): void
    {
        $seen = [];
        foreach (self::knownActions() as $action) {
            $html = SuccessRenderer::render('', $action);
            self::assertFalse(
                in_array($html, $seen, true),
                "Action '$action' shares its default HTML with another action",
            );
            $seen[] = $html;
        }
    }

    // -----------------------------------------------------------------------
    // Template processing path — action conditionals
    // -----------------------------------------------------------------------

    // Auto Approve Joins was removed, so 'joined' (the "now live" action) is retired.

    public function testRetiredJoinedBlockIsHiddenForPendingJoins(): void
    {
        // An owner's template saved back when auto-approve existed.
        $tpl  = 'Thanks! {if_joined}You are live.{/if_joined}{if_joined_pending}Awaiting approval.{/if_joined_pending}';
        $html = SuccessRenderer::render($tpl, 'joined-pending');
        self::assertSame('Thanks! Awaiting approval.', $html);
    }

    public function testRetiredJoinedBlockNeverPrintsRawTags(): void
    {
        $html = SuccessRenderer::render('Hi{if_joined} live{/if_joined}', 'joined-pending');
        self::assertSame('Hi', $html);
        self::assertStringNotContainsString('{if_joined}', $html);
    }

    public function testLegacyJoinedActionRendersAsPending(): void
    {
        $tpl  = '{if_joined}live{/if_joined}{if_joined_pending}pending{/if_joined_pending}';
        self::assertSame('pending', SuccessRenderer::render($tpl, 'joined'));
    }

    public function testLegacyJoinedActionDefaultIsThePendingMessage(): void
    {
        $html = SuccessRenderer::render('', 'joined');
        self::assertSame(SuccessRenderer::render('', 'joined-pending'), $html);
        self::assertStringNotContainsString('now live', $html);
        self::assertStringContainsString('awaiting approval', $html);
        self::assertSame(SuccessRenderer::defaultTemplate('joined-pending'), SuccessRenderer::defaultTemplate('joined'));
    }

    public function testJoinedPendingConditionTrueForJoinedPendingAction(): void
    {
        $tpl  = '{if_joined}no{/if_joined}{if_joined_pending}yes{/if_joined_pending}';
        $html = SuccessRenderer::render($tpl, 'joined-pending');
        self::assertSame('yes', $html);
    }

    public function testUpdatedPendingConditionTrueForUpdatedPendingAction(): void
    {
        $tpl  = '{if_updated}no{/if_updated}{if_updated_pending}yes{/if_updated_pending}';
        $html = SuccessRenderer::render($tpl, 'updated-pending');
        self::assertSame('yes', $html);
    }

    public function testContactSentConditionTrueForContactSentAction(): void
    {
        $tpl  = '{if_contact_sent}yes{/if_contact_sent}{if_joined}no{/if_joined}';
        $html = SuccessRenderer::render($tpl, 'contact-sent');
        self::assertSame('yes', $html);
    }

    public function testAffiliateApplySentConditionTrueForCorrectAction(): void
    {
        $tpl  = '{if_affiliate_apply_sent}yes{/if_affiliate_apply_sent}';
        $html = SuccessRenderer::render($tpl, 'affiliate-apply-sent');
        self::assertSame('yes', $html);
    }

    public function testActionConditionFalseForDifferentAction(): void
    {
        $tpl  = '{if_joined}joined{/if_joined}{if_removed}removed{/if_removed}';
        $html = SuccessRenderer::render($tpl, 'removed');
        self::assertSame('removed', $html);
    }

    // -----------------------------------------------------------------------
    // Template processing path — context tokens
    // -----------------------------------------------------------------------

    public function testFanNameTokenReplacedFromContext(): void
    {
        $html = SuccessRenderer::render('Hello {fan_name}!', 'joined-pending', ['fan_name' => 'Alice']);
        self::assertSame('Hello Alice!', $html);
    }

    public function testListingTitleTokenReplacedFromContext(): void
    {
        $html = SuccessRenderer::render('You joined {listing_title}.', 'joined-pending', ['listing_title' => 'Best Fanlisting']);
        self::assertSame('You joined Best Fanlisting.', $html);
    }

    public function testSenderNameTokenReplacedFromContext(): void
    {
        $html = SuccessRenderer::render('From: {sender_name}', 'contact-sent', ['sender_name' => 'Bob']);
        self::assertSame('From: Bob', $html);
    }

    public function testAffNameTokenReplacedFromContext(): void
    {
        $html = SuccessRenderer::render('Site: {aff_name}', 'affiliate-apply-sent', ['aff_name' => 'Cool Site']);
        self::assertSame('Site: Cool Site', $html);
    }

    public function testUnknownContextTokenProducesEmptyOutput(): void
    {
        $html = SuccessRenderer::render('X:{fan_name}Y', 'joined-pending');
        self::assertSame('X:Y', $html);
    }

    public function testContextTokensAreXssEscaped(): void
    {
        $html = SuccessRenderer::render('{fan_name}', 'joined-pending', ['fan_name' => '<script>alert(1)</script>']);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    // -----------------------------------------------------------------------
    // Template processing path — aff_email conditions
    // -----------------------------------------------------------------------

    public function testAffEmailConditionTrueWhenEmailProvided(): void
    {
        $tpl  = '{if_aff_email}has email{/if_aff_email}{if_no_aff_email}no email{/if_no_aff_email}';
        $html = SuccessRenderer::render($tpl, 'affiliate-apply-sent', ['aff_email' => 'test@example.com']);
        self::assertSame('has email', $html);
    }

    public function testAffEmailConditionFalseWhenEmailMissing(): void
    {
        $tpl  = '{if_aff_email}has email{/if_aff_email}{if_no_aff_email}no email{/if_no_aff_email}';
        $html = SuccessRenderer::render($tpl, 'affiliate-apply-sent');
        self::assertSame('no email', $html);
    }

    public function testAffEmailConditionFalseWhenEmailEmptyString(): void
    {
        $tpl  = '{if_aff_email}has email{/if_aff_email}{if_no_aff_email}no email{/if_no_aff_email}';
        $html = SuccessRenderer::render($tpl, 'affiliate-apply-sent', ['aff_email' => '']);
        self::assertSame('no email', $html);
    }

    // -----------------------------------------------------------------------
    // Template processing path — action token
    // -----------------------------------------------------------------------

    public function testActionTokenAvailableInTemplate(): void
    {
        $html = SuccessRenderer::render('action={action}', 'reset-done');
        self::assertSame('action=reset-done', $html);
    }

    // -----------------------------------------------------------------------
    // Edge cases
    // -----------------------------------------------------------------------

    public function testEmptyTemplateUsesDefaultRegardlessOfContext(): void
    {
        $html = SuccessRenderer::render('', 'joined-pending', ['fan_name' => 'Ignored']);
        self::assertStringContainsString('fl-success', $html);
        self::assertStringNotContainsString('{fan_name}', $html);
        self::assertStringNotContainsString('Ignored', $html);
    }

    public function testTemplateWithNoTokensReturnedVerbatim(): void
    {
        $tpl  = '<div class="fl-success"><p>Custom message with no tokens.</p></div>';
        $html = SuccessRenderer::render($tpl, 'joined-pending');
        self::assertSame($tpl, $html);
    }

    public function testKimResetDoneConditionKey(): void
    {
        $tpl  = '{if_kim_reset_done}yes{/if_kim_reset_done}';
        $html = SuccessRenderer::render($tpl, 'kim-reset-done');
        self::assertSame('yes', $html);
    }

    public function testCodeSubmittedConditionKey(): void
    {
        $tpl  = '{if_code_submitted}yes{/if_code_submitted}';
        $html = SuccessRenderer::render($tpl, 'code-submitted');
        self::assertSame('yes', $html);
    }

    // -----------------------------------------------------------------------
    // Built-ins with tokens, and Luster-built markup
    // -----------------------------------------------------------------------

    /** The contact built-in says the sender's name, escaped, and what they typed stays text. */
    public function testTheContactBuiltInSaysTheNameAsTyped(): void
    {
        $context = ['sender_name' => '<b>{action}</b> & {listing_title}', 'listing_title' => 'Moon FL'];
        $expected = '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, &lt;b&gt;{action}&lt;/b&gt; &amp; {listing_title}!</p></div>';

        self::assertSame($expected, SuccessRenderer::render('', 'contact-sent', $context), 'no message saved');
        self::assertSame($expected, SuccessRenderer::render('{if_joined_pending}<p>Hi</p>{/if_joined_pending}', 'contact-sent', $context), 'a message with nothing for this moment');
    }

    public function testMarkupLusterBuiltGoesInAsIsUnderAnHtmlName(): void
    {
        self::assertSame(
            '<p>Done: <ul><li>Moon</li></ul></p>',
            SuccessRenderer::render('{if_contact_sent}<p>Done: {list_html}</p>{/if_contact_sent}', 'contact-sent', [], ['list_html' => '<ul><li>Moon</li></ul>']),
        );
    }

    /** Stricter than TemplateEngine, which lets a few raw names through without _html (input, aff_image...). */
    public function testMarkupUnderAnyOtherNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'aff_image' is markup, so its name must end in _html");
        SuccessRenderer::render('{aff_image}', 'affiliate-apply-sent', [], ['aff_image' => '<img src="x">']);
    }
}
