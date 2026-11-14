<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyStockTemplates as Stock;
use Luster\Import\ZipTemplateReader;
use PHPUnit\Framework\TestCase;

/**
 * Telling Fanatically's untouched defaults from the owner's edits.
 *
 * The references are hashes, so these use made-up ones, plus the real 1.2.3 hashes
 * where the list itself is what's tested.
 */
final class FanaticallyStockTemplatesTest extends TestCase
{
    private const MINE  = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const STOCK = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const OTHER = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** A key Luster's 1.2.3 list doesn't have, so only the ZIP's references count. */
    private const UNLISTED = 'display/not-in-the-list.php';

    /** @param array{state: string, reference: ?string, conflict: ?string} $result */
    private static function assertState(string $state, ?string $reference, ?string $conflict, array $result): void
    {
        self::assertSame(['state' => $state, 'reference' => $reference, 'conflict' => $conflict], $result);
    }

    public function testIdenticalToTheShippedDefaultIsUnchanged(): void
    {
        self::assertState(Stock::UNCHANGED, Stock::IN_ZIP_DEFAULT, null, Stock::state(self::UNLISTED, self::STOCK, self::STOCK, self::STOCK));
        self::assertState(Stock::UNCHANGED, Stock::IN_ZIP_DEFAULT, null, Stock::state('display/stats.php', self::STOCK, self::STOCK, null));
    }

    /** Both uploaded copies could have been edited, so their agreeing proves nothing on its own. */
    public function testIdenticalToTheShippedDefaultButNotDefaultsJsonCantBeTold(): void
    {
        self::assertState(Stock::DISAGREE, Stock::IN_ZIP_DEFAULT, Stock::DEFAULTS_JSON, Stock::state(self::UNLISTED, self::MINE, self::MINE, self::STOCK));
    }

    /** ...except where defaults.json is the known-stale 1.2.3 entry. */
    public function testIdenticalToTheShippedDefaultWithAStaleDefaultsJsonIsUnchanged(): void
    {
        foreach (Stock::STALE_DEFAULTS_JSON as $key => $stale) {
            $stock = Stock::HASHES[$key];
            self::assertState(Stock::UNCHANGED, Stock::IN_ZIP_DEFAULT, null, Stock::state($key, $stock, $stock, $stale));
        }
    }

    public function testMatchingAHashListButNotTheShippedDefaultDisagrees(): void
    {
        self::assertState(Stock::DISAGREE, Stock::DEFAULTS_JSON, Stock::IN_ZIP_DEFAULT, Stock::state(self::UNLISTED, self::MINE, self::STOCK, self::MINE));

        $listed = Stock::HASHES['display/stats.php'];
        self::assertState(Stock::DISAGREE, Stock::LUSTER_LIST, Stock::IN_ZIP_DEFAULT, Stock::state('display/stats.php', $listed, self::STOCK, null));
    }

    public function testDifferentFromTheShippedDefaultIsChanged(): void
    {
        self::assertState(Stock::CHANGED, Stock::IN_ZIP_DEFAULT, null, Stock::state('display/stats.php', self::MINE, self::STOCK, self::STOCK));
    }

    public function testDefaultsJsonDecidesWithoutTheShippedDefault(): void
    {
        self::assertState(Stock::UNCHANGED, Stock::DEFAULTS_JSON, null, Stock::state(self::UNLISTED, self::STOCK, null, self::STOCK));
        self::assertState(Stock::CHANGED, Stock::DEFAULTS_JSON, null, Stock::state(self::UNLISTED, self::MINE, null, self::STOCK));

        // The owner's defaults.json says otherwise, but it's Fanatically 1.2.3's text.
        $listed = Stock::HASHES['display/stats.php'];
        self::assertState(Stock::DISAGREE, Stock::LUSTER_LIST, Stock::DEFAULTS_JSON, Stock::state('display/stats.php', $listed, null, self::STOCK));
    }

    /** Luster's list only knows 1.2.3, so a file that differs may be another version's stock. */
    public function testLustersListCanProveUnchangedButNeverChanged(): void
    {
        $listed = Stock::HASHES['email/join.txt'];
        self::assertState(Stock::UNCHANGED, Stock::LUSTER_LIST, null, Stock::state('email/join.txt', $listed, null, null));
        self::assertState(Stock::UNKNOWN, null, null, Stock::state('email/join.txt', self::MINE, null, null));
        self::assertState(Stock::UNKNOWN, null, null, Stock::state(self::UNLISTED, self::MINE, null, null));
    }

    /** 1.2.3's defaults.json is out of date for these two; their stock copies are still stock. */
    public function testTheStaleDefaultsJsonEntriesAreIgnored(): void
    {
        foreach (Stock::STALE_DEFAULTS_JSON as $key => $stale) {
            self::assertNotSame(Stock::HASHES[$key], $stale, $key);
            self::assertState(Stock::UNCHANGED, Stock::LUSTER_LIST, null, Stock::state($key, Stock::HASHES[$key], null, $stale));
            self::assertState(Stock::UNKNOWN, null, null, Stock::state($key, self::MINE, null, $stale));
        }
    }

    public function testTheListCoversExactlyTheFilesFanatically123Ships(): void
    {
        $expected = ['style.css'];
        foreach (ZipTemplateReader::DISPLAY_NAMES as $name) {
            $expected[] = 'display/' . $name;
        }
        foreach (['collective-affiliates.php', 'collective-codes.php'] as $name) {
            $expected[] = 'display/' . $name;
        }
        foreach (ZipTemplateReader::EMAIL_NAMES as $name) {
            $expected[] = 'email/' . $name;
        }
        sort($expected);
        $listed = array_keys(Stock::HASHES);
        sort($listed);

        self::assertSame($expected, $listed);
        foreach (Stock::HASHES as $key => $hash) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash, $key);
        }
        self::assertSame(array_values(array_intersect(ZipTemplateReader::LISTING_NAMES, ZipTemplateReader::DISPLAY_NAMES)), ZipTemplateReader::LISTING_NAMES);
    }
}
