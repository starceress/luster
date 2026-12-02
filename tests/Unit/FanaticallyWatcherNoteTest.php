<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PHPUnit\Framework\TestCase;

/**
 * The Fanatically import brings none of its Adoption Watcher's settings over (Wishlist
 * Watcher plan, S4 = A). When the Fanatically site had it checking automatically
 * (adoption_watch_auto, admin/modules/AdoptionWatcher.php in 1.2.3), the preview says
 * where Luster's own watcher is switched on.
 */
final class FanaticallyWatcherNoteTest extends TestCase
{
    use FanaticallyImportFixture;

    private const NOTE = "Not brought over — Fanatically's Adoption Watcher was checking automatically. "
        . 'Luster has its own Wishlist Watcher (with the Wishlist add-on), off until you switch it on under Wishlist, then Watcher.';

    public function testTheNoteShowsOnlyWhileFanaticallysWatcherWasCheckingAutomatically(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $options = $this->options(['import_listings' => '1']);

        self::assertNotContains(self::NOTE, $this->previewWarnings($src, $tgt, $options), 'never set');

        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('adoption_watch_auto', '1')");
        self::assertContains(self::NOTE, $this->previewWarnings($src, $tgt, $options));

        $src->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'adoption_watch_auto'");
        self::assertNotContains(self::NOTE, $this->previewWarnings($src, $tgt, $options), 'switched off there');
    }

    public function testTheNoteShowsForAWishlistOnlyImportToo(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('adoption_watch_auto', '1')");

        self::assertContains(self::NOTE, $this->previewWarnings($src, $tgt, $this->options(['import_wishlist' => '1'])));
        self::assertNotContains(self::NOTE, $this->previewWarnings($src, $tgt, $this->options(['import_categories' => '1'])), 'not for a step with nothing to do with it');
    }
}
