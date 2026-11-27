<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\ImportErrorText;
use PHPUnit\Framework\TestCase;

/**
 * Enthusiast import: when a read fails on a real server, its error can name the
 * database, the user, the host and a full path. The results describe it with a
 * reference to PHP's error log instead, and keep the listing's own names.
 */
final class EnthusiastErrorTextTest extends TestCase
{
    use EnthusiastImportFixture;

    public function testFailedReadsLeaveNoServerDetailsInTheResults(): void
    {
        $src = $this->sourceDb();
        $this->addSourceListing($src, 1, 'moone', 'https://e.example/moon/');
        $this->addFan($src, 'moone', ['email' => 'fan@example.com', 'name' => 'Fan']);
        // The listing's members can't be read, and neither can the categories.
        ImportErrorText::plant($src, '/^SELECT \* FROM `moone`|FROM `?category`?/');
        $tgt = $this->targetDb();

        $result = $this->runImport($src, $tgt, ['import_owned_listings' => '1', 'import_members' => '1', 'import_categories' => '1']);
        $text   = $result->toText();

        self::assertSame([], ImportErrorText::serverDetailsIn($text), $text);
        self::assertStringContainsString('Could not read `moone`: ' . ImportErrorText::PLANTED, $text);
        self::assertStringContainsString('Could not read source categories: ' . ImportErrorText::PLANTED, $text);
        self::assertSame('Listing moone', (string) $tgt->query('SELECT title FROM owned')->fetchColumn());
    }

    public function testAPictureThatWasntCopiedSaysWhatWasTriedNotWhere(): void
    {
        $src = $this->sourceDb();
        $src->exec("CREATE TABLE affiliates (affiliateid INTEGER PRIMARY KEY, url TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
            imagefile TEXT NULL, email TEXT NOT NULL DEFAULT '', added TEXT NULL)");
        $src->exec("INSERT INTO affiliates (url, title, imagefile, email) VALUES ('https://friend.example/', 'Friend', '/home/private-account/public_html/friend.png', 'f@example.com')");
        $tgt = $this->targetDb();

        // Neither the Server Path nor the Site URL has it: the address is a private one,
        // which Luster refuses before asking anything, so nothing is downloaded.
        $result = $this->runImport($src, $tgt, [
            'import_affiliates' => '1',
            'image_path'        => 'C:/private-account/htdocs/fan',
            'image_url'         => 'https://img-user:img-secret@127.0.0.1/private?token=private-token',
        ]);
        $text = $result->toText();

        foreach (['private-account', 'img-user', 'img-secret', 'private-token', 'htdocs', '127.0.0.1'] as $part) {
            self::assertStringNotContainsString($part, $text);
        }
        self::assertStringContainsString('Image not copied: …/friend.png (tried the Server Path, then the Site URL)', $text);
    }
}
