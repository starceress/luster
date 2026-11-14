<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * Regression tests for ImportController::COLLECTIVE_SCOPE_KEYS and
 * TPL_RESCUE_LISTING_COLUMNS.
 *
 * When FanaticallyTemplateTranslator gains a new TYPE_TO_TARGET_KEY entry, the
 * matching key must appear in one of them (or be an email) — otherwise the template
 * import would have nowhere to save it, and the file would quietly never be offered.
 */
final class ImportControllerScopeTest extends TestCase
{
    /** @return list<string> */
    private function collectiveKeys(): array
    {
        $rc = new ReflectionClassConstant(ImportController::class, 'COLLECTIVE_SCOPE_KEYS');
        return $rc->getValue();
    }

    public function testEveryTranslationTargetHasSomewhereToGo(): void
    {
        $targets = array_filter((new ReflectionClassConstant(\Luster\Import\FanaticallyTemplateTranslator::class, 'TYPE_TO_TARGET_KEY'))->getValue());
        $listing = (new ReflectionClassConstant(ImportController::class, 'TPL_RESCUE_LISTING_COLUMNS'))->getValue();

        foreach ($targets as $type => $key) {
            self::assertTrue(
                str_starts_with($key, 'email:') || in_array($key, $this->collectiveKeys(), true) || in_array($key, $listing, true),
                "{$type} translates to {$key}, which the template import can't save anywhere",
            );
        }
        self::assertSame([], array_intersect($listing, $this->collectiveKeys()), 'No key is both a listing\'s and the collective\'s');
    }

    // -----------------------------------------------------------------------
    // Known collective keys
    // -----------------------------------------------------------------------

    public function testCollectiveStatsMappedAsCollective(): void
    {
        self::assertContains('collective_stats_template', $this->collectiveKeys());
    }

    public function testOwnedTemplateMappedAsCollective(): void
    {
        self::assertContains('owned_template', $this->collectiveKeys());
    }

    public function testJoinedTemplateMappedAsCollective(): void
    {
        self::assertContains('joined_template', $this->collectiveKeys());
    }

    public function testWishlistTemplateMappedAsCollective(): void
    {
        // wishlist_template is stored in SiteSettingsRepo (collective), not
        // ListingSettingsRepo. Routing it to the listing repo would throw
        // InvalidArgumentException because 'wishlist_template' is not in the
        // saveTemplateColumnStrict() allowlist.
        self::assertContains('wishlist_template', $this->collectiveKeys());
    }

    // -----------------------------------------------------------------------
    // Sanity: no per-listing keys accidentally included
    // -----------------------------------------------------------------------

    public function testStatsTemplateNotInCollectiveKeys(): void
    {
        // stats_template is per-listing (ListingSettingsRepo), not collective.
        self::assertNotContains('stats_template', $this->collectiveKeys());
    }

    public function testEmailKeyNotInCollectiveKeys(): void
    {
        // email:* keys go to EmailTemplateRepo, never collective.
        self::assertNotContains('email:join', $this->collectiveKeys());
    }
}
