<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\EmailsController;
use Luster\Models\Listing;
use PHPUnit\Framework\TestCase;

/**
 * Bulk Email opened from a listing's own page starts with that listing's name as
 * the subject: its Title (what {listing_title} says), or its Subject when it has
 * no title. The page and its JavaScript are checked in a browser; this is the rule.
 */
final class BulkEmailListingSubjectTest extends TestCase
{
    private static function listing(string $title, string $subject): Listing
    {
        return Listing::fromRow([
            'listingid' => 1, 'title' => $title, 'subject' => $subject, 'dbtable' => 't',
            'email' => 'a@b.test', 'url' => 'https://a.test/', 'additional' => '', 'status' => 2,
        ]);
    }

    public function testTheSubjectStartsAsTheListingsTitle(): void
    {
        self::assertSame('Lionheart', EmailsController::listingName(self::listing('Lionheart', 'Squall Leonhart')));
    }

    public function testAListingWithNoTitleUsesItsSubject(): void
    {
        self::assertSame('Squall Leonhart', EmailsController::listingName(self::listing('  ', ' Squall Leonhart ')));
    }

    public function testOnlyTheListingsPageButtonAsksForIt(): void
    {
        $root = dirname(__DIR__, 2);
        // The listing's page links with its id; the Emails page's own Bulk Email tab doesn't.
        self::assertStringContainsString('/admin/emails?tab=bulk&listing=<?= (int) $listing->id ?>', (string) file_get_contents($root . '/templates/admin/listings/edit.php'));
        $controller = (string) file_get_contents($root . '/src/Controllers/Admin/EmailsController.php');
        self::assertMatchesRegularExpression('/elseif \(\$tab === \'bulk\'\) \{.*?\$preListingId = \(int\) \$request->query\(\'listing\', 0\);.*?\$preSubject\s+= self::listingName\(\$lst\);/s', $controller);
    }
}
