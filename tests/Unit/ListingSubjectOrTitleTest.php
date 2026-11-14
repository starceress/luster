<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Models\Listing;
use PHPUnit\Framework\TestCase;

/**
 * {listing_subject_or_title} on the Stats page: the subject, or the title when
 * the subject is blank, which is what Fanatically showed for {subject}. The
 * Stats page and its Preview both use Listing::subjectOrTitle().
 */
final class ListingSubjectOrTitleTest extends TestCase
{
    private static function listing(string $subject): Listing
    {
        return Listing::fromRow(['listingid' => 7, 'title' => 'Moon', 'subject' => $subject, 'url' => 'https://example.com/', 'status' => 2]);
    }

    public function testASubjectIsShown(): void
    {
        self::assertSame('Sailor Moon', self::listing('Sailor Moon')->subjectOrTitle());
    }

    public function testABlankSubjectShowsTheTitle(): void
    {
        self::assertSame('Moon', self::listing('')->subjectOrTitle());
    }

    public function testASubjectOfOnlySpacesShowsTheTitle(): void
    {
        self::assertSame('Moon', self::listing("  \t")->subjectOrTitle());
    }

    public function testASubjectOfZeroIsStillASubject(): void
    {
        // Only a blank one is replaced: "0" is something the owner typed.
        self::assertSame('0', self::listing('0')->subjectOrTitle());
    }
}
