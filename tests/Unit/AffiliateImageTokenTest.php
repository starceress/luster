<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Models\Affiliate;
use Luster\Support\AffiliateRowRenderer;
use PHPUnit\Framework\TestCase;

/**
 * {aff_image}: an affiliate's whole picture, or nothing without one, the way
 * Fanatically's {affiliate_image} worked, so an imported affiliate-item.php can use
 * it inside or outside {if_aff_image}.
 */
final class AffiliateImageTokenTest extends TestCase
{
    private static function affiliate(string $name, ?string $image): Affiliate
    {
        return new Affiliate(
            id: 1, listingId: null, name: $name, url: 'https://example.com/', email: null, image: $image,
            sortOrder: 0, active: true, status: 'approved', createdAt: '', updatedAt: '',
            linkStatus: 'unchecked', linkCheckedAt: null, linkRedirectUrl: null,
            reciprocalStatus: 'unchecked', reciprocalCheckedAt: null, pending: false, applicationMessage: null,
        );
    }

    public function testThePictureIsAWholeTagWithItsNameEscaped(): void
    {
        $html = AffiliateRowRenderer::render(self::affiliate('Moon & "Stars"', 'moon b.gif'), '[{aff_image}]', '/up?x=1&y=2');

        self::assertSame('[<img src="/up?x=1&amp;y=2/moon b.gif" alt="Moon &amp; &quot;Stars&quot;">]', $html);
    }

    public function testWithoutAPictureItsNothing(): void
    {
        self::assertSame('[]', AffiliateRowRenderer::render(self::affiliate('Moon', null), '[{aff_image}]', '/up'));
        self::assertSame('[]', AffiliateRowRenderer::render(self::affiliate('Moon', ''), '[{aff_image}]', '/up'));
    }

    public function testItWorksInsideItsOwnCondition(): void
    {
        $tpl = '{if_aff_image}<a href="{aff_url}">{aff_image}</a>{/if_aff_image}{if_no_aff_image}{aff_name}{/if_no_aff_image}';

        self::assertSame('<a href="https://example.com/"><img src="/up/m.gif" alt="Moon"></a>', AffiliateRowRenderer::render(self::affiliate('Moon', 'm.gif'), $tpl, '/up'));
        self::assertSame('Moon', AffiliateRowRenderer::render(self::affiliate('Moon', null), $tpl, '/up'));
    }

    /** A name sent in an application can't pull the picture's markup in by naming it. */
    public function testANameThatLooksLikeTheTokenStaysAsTyped(): void
    {
        self::assertSame('{aff_image}|', AffiliateRowRenderer::render(self::affiliate('{aff_image}', null), '{aff_name}|{aff_image}', '/up'));
    }
}
