<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyCategorySlugs;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically's category slugs (show-fanatically-owned.php:119-143), which its owned
 * and joined pages put in their category links and the import saves for the bridge.
 */
final class FanaticallyCategorySlugsTest extends TestCase
{
    public function testANamesSlugIsLowerCaseWithEveryOtherRunOfCharactersOneDash(): void
    {
        self::assertSame('tv-shows', FanaticallyCategorySlugs::slug('TV Shows'));
        self::assertSame('actors-actresses', FanaticallyCategorySlugs::slug('  Actors & Actresses!! '));
        self::assertSame('caf-society', FanaticallyCategorySlugs::slug('Café Society'), 'Only a-z and 0-9 count, as in Fanatically');
        self::assertSame('2024', FanaticallyCategorySlugs::slug('2024'));
        self::assertSame('', FanaticallyCategorySlugs::slug('!!!'));
    }

    public function testEachSlugLeadsToItsCategory(): void
    {
        self::assertSame(
            ['anime' => 1, 'books' => 2],
            FanaticallyCategorySlugs::slugs([self::cat(1, 'Anime'), self::cat(2, 'Books')]),
        );
    }

    /** Only when names clash does a child get its parent's slug in front, and its parent's own slug, not a prefixed one. */
    public function testAClashingChildGetsItsParentsSlugInFront(): void
    {
        $slugs = FanaticallyCategorySlugs::slugs([
            self::cat(1, 'Anime'),
            self::cat(2, 'Games'),
            self::cat(3, 'Characters', 1),
            self::cat(4, 'Characters', 2),
            self::cat(5, 'Music', 1),
        ]);

        self::assertSame(['anime' => 1, 'games' => 2, 'anime-characters' => 3, 'games-characters' => 4, 'music' => 5], $slugs);
    }

    /** A slug two categories still share leads to the last one in Fanatically's order. */
    public function testAStillSharedSlugLeadsToTheLastCategoryRead(): void
    {
        self::assertSame(['anime' => 7], FanaticallyCategorySlugs::slugs([self::cat(4, 'Anime'), self::cat(7, 'anime!')]));

        // A top-level category has no parent to put in front, so it keeps the bare slug,
        // and a child whose parent isn't there keeps it too.
        $slugs = FanaticallyCategorySlugs::slugs([self::cat(1, 'Music'), self::cat(2, 'Rock'), self::cat(3, 'Music', 2), self::cat(4, 'Music', 99)]);
        self::assertSame(['music' => 4, 'rock' => 2, 'rock-music' => 3], $slugs);
    }

    public function testARecordIdIsTheSlugsSha256(): void
    {
        $long = str_repeat('a', 255) . '-' . str_repeat('b', 255);

        self::assertSame(hash('sha256', 'anime'), FanaticallyCategorySlugs::recordId('anime'));
        self::assertSame(64, strlen(FanaticallyCategorySlugs::recordId($long)), 'Fits the 100-character external_id column');
        self::assertNotSame(FanaticallyCategorySlugs::recordId($long), FanaticallyCategorySlugs::recordId($long . 'c'));
    }

    /** @return array{id: int, name: string, parent_id: int} */
    private static function cat(int $id, string $name, int $parent = 0): array
    {
        return ['id' => $id, 'name' => $name, 'parent_id' => $parent];
    }
}
