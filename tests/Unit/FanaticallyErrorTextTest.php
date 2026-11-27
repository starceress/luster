<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\ImportErrorText;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically import: when a read or a save fails on a real server, its error can
 * name the database, the user, the host and a full path. The results (and so the
 * saved report) describe it with a reference to PHP's error log instead, and keep
 * the listing titles, addresses and Source ID they always had.
 */
final class FanaticallyErrorTextTest extends TestCase
{
    use FanaticallyImportFixture;

    public function testFailedReadsAndSavesLeaveNoServerDetailsInTheResults(): void
    {
        $src = $this->makeTracingPdo();
        $this->makeSource($src);
        $this->addSourceListing($src, 1, 'Moon e', 'https://e.example/moon/');
        $this->addSourceMember($src, 1, 'fan@example.com');
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Friend', 'https://friend.example/', '[1]')");
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kim', 'kim@example.com')");
        // Fanatically's members can't be counted, its affiliates can't be read, and
        // Luster can't read its own KIM list.
        ImportErrorText::plant($src, '/^SELECT MAX\(id\) FROM `members`|^SELECT \* FROM `affiliates`/');
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        ImportErrorText::plant($tgt, '/FROM lstr_kim_members/');

        $result = $this->runImport($src, $tgt, $this->options([
            'import_listings' => '1', 'import_members' => '1', 'import_affiliates' => '1', 'import_kim' => '1',
        ]));
        $text = $result->toText();

        self::assertSame([], ImportErrorText::serverDetailsIn($text), $text);
        self::assertStringContainsString('Could not read affiliates: ' . ImportErrorText::PLANTED, $text);
        self::assertStringContainsString("Luster couldn't find where your Fanatically members end (" . ImportErrorText::PLANTED, $text);
        self::assertStringContainsString("Luster couldn't read its KIM list (" . ImportErrorText::PLANTED, $text);
        // What the report always says stays as it was.
        self::assertStringContainsString('test-site', $text, 'The Source ID');
        self::assertSame('Moon e', (string) $tgt->query('SELECT title FROM owned')->fetchColumn());
    }

    public function testCodesNamedByAFullServerPathAreShownByTheirFileNameOnARepeatToo(): void
    {
        $src = $this->makeSource();
        // A collective code, and one on a listing that isn't imported.
        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES
            (0, '88x31', '/home/private-account/public_html/codes/heart.png'),
            (9, '88x31', 'C:/private-account/htdocs/codes/star.png')");
        $tgt = $this->makeOwnedTarget();

        $first = $this->runImport($src, $tgt, $this->options(['import_codes' => '1']))->toText();
        $again = $this->runImport($src, $tgt, $this->options(['import_codes' => '1', 'conflict_strategy' => 'overwrite']))->toText();

        self::assertStringNotContainsString('private-account', $first . $again);
        self::assertStringContainsString("Collective code '…/heart.png' (#1, 88x31)", $first, 'Its picture line');
        self::assertStringContainsString('…/star.png — Listing not imported', $first);
        self::assertStringContainsString("Collective code '…/heart.png' (#1, 88x31)", $again);
    }
}
