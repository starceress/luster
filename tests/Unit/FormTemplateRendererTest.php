<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\FormTemplateRenderer;
use PHPUnit\Framework\TestCase;

final class FormTemplateRendererTest extends TestCase
{
    // -----------------------------------------------------------------------
    // expandTokens()
    // -----------------------------------------------------------------------

    public function testExpandTokensReplacesAllTokens(): void
    {
        $html = FormTemplateRenderer::expandTokens(
            '<p>{field_name} {field_email}</p>',
            [
                '{field_name}'  => '<input name="name">',
                '{field_email}' => '<input name="email">',
            ],
        );

        self::assertSame('<p><input name="name"> <input name="email"></p>', $html);
    }

    public function testExpandTokensReplacesRepeatedOccurrences(): void
    {
        $html = FormTemplateRenderer::expandTokens(
            '{btn} ... {btn}',
            ['{btn}' => '<button>Go</button>'],
        );

        self::assertSame('<button>Go</button> ... <button>Go</button>', $html);
    }

    public function testExpandTokensLeavesUnknownTokensVisible(): void
    {
        $html = FormTemplateRenderer::expandTokens(
            '<p>{field_name} {field_unknown}</p>',
            ['{field_name}' => '<input name="name">'],
        );

        self::assertSame('<p><input name="name"> {field_unknown}</p>', $html);
    }

    public function testExpandTokensWithEmptyTokenMapReturnsTemplateUnchanged(): void
    {
        $html = FormTemplateRenderer::expandTokens('<p>{field_name}</p>', []);

        self::assertSame('<p>{field_name}</p>', $html);
    }

    public function testExpandTokensDoesNotReSubstituteTokenStringsInsideReplacementValues(): void
    {
        // {field_name} expands to HTML containing the literal text "{submit_button}".
        // A naive sequential str_replace() would then replace that literal text
        // too, corrupting the field's HTML. strtr() must not do this.
        $html = FormTemplateRenderer::expandTokens(
            '{field_name}{submit_button}',
            [
                '{field_name}'    => '<input value="{submit_button}">',
                '{submit_button}' => '<button>Go</button>',
            ],
        );

        self::assertSame('<input value="{submit_button}"><button>Go</button>', $html);
    }

    // -----------------------------------------------------------------------
    // wrapForm()
    // -----------------------------------------------------------------------

    public function testWrapFormProducesPostFormWithAction(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'tok123', '<i>guard</i>', false);

        self::assertStringContainsString('<form class="fl-form" method="POST" action="/join/1">', $html);
        self::assertStringContainsString('<p>inner</p>', $html);
        self::assertStringEndsWith('</form>', $html);
    }

    public function testWrapFormIncludesCsrfHiddenField(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'tok123', '<i>guard</i>', false);

        self::assertStringContainsString('<input type="hidden" name="_csrf" value="tok123">', $html);
    }

    public function testWrapFormIncludesTheGuardFieldsItIsGiven(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'tok123', '<i>guard</i>', false);

        self::assertStringContainsString('<input type="hidden" name="_csrf" value="tok123"><i>guard</i><p>inner</p>', $html, 'As given, before the form body');
        self::assertStringNotContainsString('website_confirm', $html, 'The old shared trap name is gone');
    }

    public function testWrapFormOmitsEnctypeWhenNotMultipart(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'tok123', '<i>guard</i>', false);

        self::assertStringNotContainsString('enctype', $html);
    }

    public function testWrapFormAddsMultipartEnctypeWhenRequested(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/codes-submit/1', 'tok123', '<i>guard</i>', true);

        self::assertStringContainsString('<form class="fl-form" method="POST" action="/codes-submit/1" enctype="multipart/form-data">', $html);
    }

    public function testWrapFormEscapesActionUrl(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1?ref=a&b', 'tok123', '<i>guard</i>', false);

        self::assertStringContainsString('action="/join/1?ref=a&amp;b"', $html);
    }

    public function testWrapFormEscapesCsrfToken(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'a"b<c>', '<i>guard</i>', false);

        self::assertStringContainsString('value="a&quot;b&lt;c&gt;"', $html);
    }

    public function testWrapFormPreviewAddsNonSubmittingAttribute(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '#', 'tok123', '<i>guard</i>', false, preview: true);

        self::assertStringContainsString('onsubmit="return false;"', $html);
    }

    public function testWrapFormDefaultOmitsNonSubmittingAttribute(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'tok123', '<i>guard</i>', false);

        self::assertStringNotContainsString('onsubmit', $html);
    }

    // -----------------------------------------------------------------------
    // wrapForm() — formMarker-derived CSS class
    // -----------------------------------------------------------------------

    /**
     * embed/affiliate-apply.php sets $_lusterMarker = 'affiliate_apply:' . $id for
     * both the per-listing and collective forms — there is no separate
     * 'affiliate_apply_collective' marker. Regression coverage for the bug where
     * the classMap keyed on 'aff_apply'/'aff_apply_collective' instead, so custom
     * affiliate-apply templates silently rendered with only the base fl-form class.
     */
    public function testWrapFormAddsAffiliateApplyClassForRealMarker(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/affiliate-apply/1', 'tok123', '<i>guard</i>', false, formMarker: 'affiliate_apply:1');

        self::assertStringContainsString('<form class="fl-form fl-form-affiliate-apply"', $html);
    }

    public function testWrapFormAddsAffiliateApplyClassForCollectiveMarker(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/affiliate-apply/0', 'tok123', '<i>guard</i>', false, formMarker: 'affiliate_apply:0');

        self::assertStringContainsString('<form class="fl-form fl-form-affiliate-apply"', $html);
    }

    public function testWrapFormAddsMarkerSpecificClassForKnownMarkers(): void
    {
        self::assertStringContainsString(
            '<form class="fl-form fl-form-join"',
            FormTemplateRenderer::wrapForm('<p>inner</p>', '/join/1', 'tok123', '<i>guard</i>', false, formMarker: 'join:1'),
        );

        self::assertStringContainsString(
            '<form class="fl-form fl-form-kim-signup"',
            FormTemplateRenderer::wrapForm('<p>inner</p>', '/kim-signup', 'tok123', '<i>guard</i>', false, formMarker: 'kim_signup:0'),
        );
    }

    public function testWrapFormOmitsModifierClassForUnknownMarker(): void
    {
        $html = FormTemplateRenderer::wrapForm('<p>inner</p>', '/x', 'tok123', '<i>guard</i>', false, formMarker: 'totally_unknown:1');

        self::assertStringContainsString('<form class="fl-form"', $html);
    }
}
