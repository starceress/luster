<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\CodesTemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * A saved codes template's page tokens: {site_name} and {listing_title} (the
 * listing's title), {listing_url}, {listing_subject_or_title}. The live page and
 * every Preview fill them with CodesTemplateRenderer::pageTokens().
 */
final class CodesTemplatePageTokensTest extends TestCase
{
    public function testThePageTokensAreFilledAndEscaped(): void
    {
        $html = CodesTemplateRenderer::pageTokens(
            '[{site_name}][{listing_title}][{listing_url}][{listing_subject_or_title}]',
            'Moon & Stars',
            'https://example.com/moon?a=1&b=2',
            'Sailor <Moon>',
        );

        self::assertSame('[Moon &amp; Stars][Moon &amp; Stars][https://example.com/moon?a=1&amp;b=2][Sailor &lt;Moon&gt;]', $html);
    }

    public function testATitleThatLooksLikeATokenIsntReadAgain(): void
    {
        self::assertSame('{listing_url}|x', CodesTemplateRenderer::pageTokens('{listing_title}|{listing_url}', '{listing_url}', 'x', ''));
    }

    /**
     * The page tokens are filled before the codes are drawn, so a code's name (which
     * anyone donating a code can choose) that looks like one stays as typed.
     */
    public function testACodeNamedLikeAPageTokenStaysAsTyped(): void
    {
        $code = (object) [
            'id' => 1, 'filename' => 'a.gif', 'width' => 88, 'height' => 31, 'name' => '{listing_url}',
            'donorId' => null, 'submitterName' => null, 'submitterUrl' => null,
        ];
        $tpl  = CodesTemplateRenderer::pageTokens('<a href="{listing_url}">x</a>{each_code}[{code_name}]{/each_code}', 'Moon', 'https://example.com/moon', 'Moon');
        $html = (string) CodesTemplateRenderer::render($tpl, [$code], [], [], '/codes');

        self::assertSame('<a href="https://example.com/moon">x</a>[{listing_url}]', $html);
    }
}
