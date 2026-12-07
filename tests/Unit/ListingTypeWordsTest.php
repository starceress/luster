<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Models\Listing;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\ListingTypeWords;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A listing's type words (listing wording plan, L2): the admin pages say "Fanlisting"
 * and "Other"; fans read "fanlisting" and "listing". What Edit Listing saved wins over
 * the registry's free-text column, and a failed read still gives a word.
 */
final class ListingTypeWordsTest extends TestCase
{
    private const DDL = <<<SQL
CREATE TABLE lstr_fanlisting_settings (
    fanlisting_id INTEGER PRIMARY KEY,
    listing_type  TEXT NULL
)
SQL;

    public function testTheAdminPagesSayOtherAndFansReadListing(): void
    {
        $this->assertSame('Fanlisting', ListingTypeWords::adminLabel('listing'));
        $this->assertSame('Other', ListingTypeWords::adminLabel('other'));
        $this->assertSame('fanlisting', ListingTypeWords::publicWord('listing'));
        $this->assertSame('listing', ListingTypeWords::publicWord('other'));
    }

    /** @return array<string, array{string, string}> */
    public static function publicWords(): array
    {
        return [
            'fanlisting' => ['listing', 'fanlisting'],
            'clique'     => ['clique', 'clique'],
            'collective' => ['collective', 'collective'],
            'shrine'     => ['shrine', 'shrine'],
            'webring'    => ['webring', 'webring'],
            'other'      => ['other', 'listing'],
            'blank'      => ['', 'fanlisting'],
            'unknown'    => ['fan site', 'listing'],
        ];
    }

    #[DataProvider('publicWords')]
    public function testEachKeyHasItsPublicWord(string $key, string $word): void
    {
        $this->assertSame($word, ListingTypeWords::publicWord($key));
    }

    public function testEveryAdminLabelHasAPublicWord(): void
    {
        foreach (array_keys(ListingTypeWords::ADMIN_LABELS) as $key) {
            $this->assertSame($key, ListingTypeWords::fromText($key), $key);
        }
    }

    /** @return array<string, array{string, ?string}> */
    public static function storedTexts(): array
    {
        return [
            'an old install says fanlisting' => ['fanlisting', 'listing'],
            'capitals and spaces'            => ['  Clique ', 'clique'],
            'Fanlisting with a capital'      => ['Fanlisting', 'listing'],
            'the key itself'                 => ['listing', 'listing'],
            'something else'                 => ['Fan Club', 'other'],
            'blank'                          => ['', null],
            'only spaces'                    => ['   ', null],
        ];
    }

    #[DataProvider('storedTexts')]
    public function testStoredTextBecomesAKey(string $text, ?string $key): void
    {
        $this->assertSame($key, ListingTypeWords::fromText($text));
    }

    /** @return array<string, array{?string, string, string}> */
    public static function resolvedTypes(): array
    {
        return [
            'a saved Fanlisting beats a clique in the registry' => ['listing', 'clique', 'listing'],
            'a saved Clique beats the registry saying listing'  => ['clique', 'listing', 'clique'],
            'nothing saved: the registry'                       => [null, 'clique', 'clique'],
            'a blank save: the registry'                        => ['', 'shrine', 'shrine'],
            'an old registry saying fanlisting'                 => [null, 'fanlisting', 'listing'],
            'registry text Luster does not know'                => [null, 'Fan Club', 'other'],
            'nothing anywhere'                                  => [null, '', 'listing'],
        ];
    }

    #[DataProvider('resolvedTypes')]
    public function testWhatEditListingSavedWins(?string $saved, string $registry, string $expected): void
    {
        $this->assertSame($expected, ListingTypeWords::resolve($saved, $registry));
    }

    public function testTheRepoReadsEditListingsSaveFirst(): void
    {
        $db = SqliteDatabase::make(self::DDL);
        $db->pdo()->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, listing_type) VALUES (1, 'listing'), (2, ''), (3, NULL)");
        $repo = new ListingSettingsRepo($db);

        $this->assertSame('listing', $repo->getPublicListingType($this->listing(1, 'clique')));
        $this->assertSame('clique', $repo->getPublicListingType($this->listing(2, 'clique')));
        $this->assertSame('shrine', $repo->getPublicListingType($this->listing(3, 'shrine')));
        $this->assertSame('collective', $repo->getPublicListingType($this->listing(4, 'collective')));
        $this->assertSame('listing', $repo->getPublicListingType($this->listing(5, '')));
    }

    public function testAFailedReadFallsBackToTheRegistry(): void
    {
        // No lstr_fanlisting_settings table: the read fails.
        $repo = new ListingSettingsRepo(SqliteDatabase::make('CREATE TABLE unrelated (id INTEGER)'));

        $this->assertSame('clique', $repo->getPublicListingType($this->listing(1, 'clique')));
        $this->assertSame('listing', $repo->getPublicListingType($this->listing(1, '')));
    }

    private function listing(int $id, string $registryType): Listing
    {
        return Listing::fromRow([
            'listingid'   => $id,
            'title'       => 'Test',
            'listingtype' => $registryType,
            'subject'     => 'Subject',
            'url'         => 'https://example.com/',
            'dbtable'     => 'test',
            'status'      => 2,
        ]);
    }
}
