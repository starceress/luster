<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Which Fanatically site an import came from (FanaticallySourceKey).
 */
final class FanaticallySourceKeyTest extends TestCase
{
    private static function keyOf(string $url, string $prefix = 'fanatic_'): string
    {
        return substr(sha1(ListingAdminSourceKey::normalizeUrl($url) . '|' . $prefix), 0, 12);
    }

    public function testATypedSourceIdWins(): void
    {
        self::assertSame(
            ['key' => 'old-collective', 'origin' => 'override'],
            FanaticallySourceKey::resolve('old-collective', 'https://fans.test/admin', 'fanatic_')
        );
    }

    public function testATypedSourceIdIsCheckedByTheListingAdminRule(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(ListingAdminSourceKey::INVALID_ID_MESSAGE);
        FanaticallySourceKey::resolve('Old Collective', 'https://fans.test/admin', 'fanatic_');
    }

    public function testTheKeyComesFromTheAddressAndTheTablePrefix(): void
    {
        $resolved = FanaticallySourceKey::resolve('', 'https://fans.test/admin', 'fanatic_');

        self::assertSame(['key' => self::keyOf('https://fans.test/admin'), 'origin' => 'site_url'], $resolved);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (string) $resolved['key']);
        self::assertTrue(ListingAdminSourceKey::isValid((string) $resolved['key']));
        self::assertNotSame($resolved['key'], FanaticallySourceKey::resolve('', 'https://fans.test/admin', 'other_')['key'],
            'Two installs in one database, told apart by their prefix');
    }

    public function testSmallDifferencesInTheAddressDontChangeTheKey(): void
    {
        $key = FanaticallySourceKey::resolve('', 'https://fans.test/Admin', 'fanatic_')['key'];

        foreach (['http://fans.test/Admin', 'HTTPS://FANS.TEST/Admin/', '  https://Fans.Test/Admin//  '] as $same) {
            self::assertSame($key, FanaticallySourceKey::resolve('', $same, 'fanatic_')['key'], $same);
        }
        self::assertNotSame($key, FanaticallySourceKey::resolve('', 'https://fans.test/admin', 'fanatic_')['key'],
            'Folder capitals can be a different folder');
    }

    public function testNoAddressGivesNoKey(): void
    {
        self::assertSame(['key' => null, 'origin' => 'none'], FanaticallySourceKey::resolve('', '', 'fanatic_'));
        self::assertSame(['key' => null, 'origin' => 'none'], FanaticallySourceKey::resolve('', "  \t", 'fanatic_'));
    }

    /** @return array<string, array{0: string}> */
    public static function unusableAddressProvider(): array
    {
        return [
            'no host'           => ['https:///Moon'],
            'not a web address' => ['ftp://fans.test/admin'],
            'no scheme'         => ['fans.test/admin'],
            'protocol-relative' => ['//fans.test/admin'],
            'just words'        => ['not a url'],
            'space in the host' => ['http://fans test/admin'],
            'a path only'       => ['/Moon'],
        ];
    }

    /** @dataProvider unusableAddressProvider */
    public function testAnAddressThatIsntAWebAddressGivesNoKey(string $url): void
    {
        self::assertFalse(FanaticallySourceKey::isUsableAddress($url));
        self::assertSame(['key' => null, 'origin' => 'unusable'], FanaticallySourceKey::resolve('', $url, 'fanatic_'));
    }

    public function testATypedSourceIdIsUsedEvenWhenTheAddressIsUnusable(): void
    {
        self::assertSame('moon-site', FanaticallySourceKey::resolve('moon-site', 'https:///Moon', 'fanatic_')['key']);
    }

    public function testTheUnusableAddressMessageShowsAShortenedAddress(): void
    {
        $message = FanaticallySourceKey::unusableAddressMessage(' https:///Moon ');
        self::assertStringContainsString('(https:///Moon)', $message);
        self::assertStringContainsString('Type a Source ID on the Options step.', $message);

        $long = FanaticallySourceKey::unusableAddressMessage('ftp://' . str_repeat('a', 200));
        self::assertStringContainsString('(ftp://' . str_repeat('a', 74) . '...)', $long);
    }

    public function testRecordAndCodeRefsFitTheirColumns(): void
    {
        $longest = str_repeat('a', 36);

        self::assertSame('fanatically:moon-site', FanaticallySourceKey::refSource('moon-site'));
        self::assertSame(48, strlen(FanaticallySourceKey::refSource($longest)), 'lstr_listing_external_refs.source is 50');
        self::assertSame('fanatically:moon-site:42', FanaticallySourceKey::codeRef('moon-site', 42));
        self::assertSame('fanatically:moon-site:', FanaticallySourceKey::codeRefPrefix('moon-site'));
        self::assertLessThanOrEqual(100, strlen(FanaticallySourceKey::codeRef($longest, PHP_INT_MAX)), 'lstr_codes.import_ref is 100');
    }

    public function testOriginSourcesFitTheColumnAndNeverLookLikeFanaticallysOwnRecords(): void
    {
        $longest = str_repeat('a', 36);

        self::assertSame('fn-la:moon-site', FanaticallySourceKey::originSource('listing_admin', 'moon-site'));
        self::assertSame('fn-enth:moon-site', FanaticallySourceKey::originSource('enthusiast', 'moon-site'));
        self::assertSame(44, strlen(FanaticallySourceKey::originSource('enthusiast', $longest)), 'lstr_listing_external_refs.source is 50');
        foreach (array_keys(FanaticallySourceKey::ORIGIN_SCRIPTS) as $script) {
            self::assertStringStartsNotWith('fanatically', FanaticallySourceKey::originSource($script, 'moon-site'));
        }

        $this->expectException(\InvalidArgumentException::class);
        FanaticallySourceKey::originSource('native', 'moon-site');
    }

    public function testKnownSourcesLeavesOriginLinksOut(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE lstr_listing_external_refs (id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
            source TEXT NOT NULL, external_id TEXT NOT NULL, UNIQUE (source, external_id))");
        $db->exec("CREATE TABLE lstr_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, import_ref TEXT NULL UNIQUE)");
        $db->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES
            (1, 'fanatically:moon-site', '1'), (1, 'fn-la:moon-site', '7'), (2, 'fn-enth:sun-site', '3')");

        self::assertSame([['key' => 'moon-site', 'listings' => 1, 'codes' => 0]], FanaticallySourceKey::knownSources($db));
    }

    public function testKnownSourcesListsEarlierKeysWithTheirCounts(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE lstr_listing_external_refs (id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
            source TEXT NOT NULL, external_id TEXT NOT NULL, UNIQUE (source, external_id))");
        $db->exec("CREATE TABLE lstr_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, import_ref TEXT NULL UNIQUE)");
        $db->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES
            (1, 'fanatically:moon-site', '1'), (2, 'fanatically:moon-site', '2'), (3, 'fanatically:sun-site', '1'),
            (4, 'fanatically', '1'), (5, 'listing-admin:moon-site', '1'), (6, 'fanatically:Bad Key', '1')");
        $db->exec("INSERT INTO lstr_codes (import_ref) VALUES ('fanatically:sun-site:4'), ('fanatically:star-site:9'), ('codesort:moon-site:1')");

        self::assertSame([
            ['key' => 'moon-site', 'listings' => 2, 'codes' => 0],
            ['key' => 'star-site', 'listings' => 0, 'codes' => 1],
            ['key' => 'sun-site',  'listings' => 1, 'codes' => 1],
        ], FanaticallySourceKey::knownSources($db));
    }

    public function testKnownSourcesIsEmptyWhenNothingCanBeRead(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        self::assertSame([], FanaticallySourceKey::knownSources($db));
    }
}
