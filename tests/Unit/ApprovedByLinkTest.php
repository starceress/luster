<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\ApprovedByLink;
use PHPUnit\Framework\TestCase;

/**
 * {approved_by_link}: the network a listing is approved by, as a link with the
 * network's full name, going where {tfl_url} / {tafl_url} go.
 */
final class ApprovedByLinkTest extends TestCase
{
    public function testEachNetworkLinksToItsHomePageWithItsFullName(): void
    {
        self::assertSame('<a href="https://thefanlistings.org/">The Fanlistings Network</a>', ApprovedByLink::html('tfl', ''));
        self::assertSame('<a href="https://www.animefanlistings.com/">The Anime Fanlistings Network</a>', ApprovedByLink::html('tafl', ''));
    }

    public function testASavedApprovalPageIsWhereTheLinkGoes(): void
    {
        self::assertSame(
            '<a href="https://thefanlistings.org/listing/42?a=1&amp;b=2">The Fanlistings Network</a>',
            ApprovedByLink::html('tfl', 'https://thefanlistings.org/listing/42?a=1&b=2'),
        );
    }

    public function testAListingNotApprovedByANetworkGetsNothing(): void
    {
        self::assertSame('', ApprovedByLink::html('', 'https://example.com/'));
        self::assertSame('', ApprovedByLink::html('other', ''));
    }

    public function testAnAddressIsEscaped(): void
    {
        self::assertSame('<a href="&quot;&gt;&lt;x">The Fanlistings Network</a>', ApprovedByLink::html('tfl', '"><x'));
    }
}
