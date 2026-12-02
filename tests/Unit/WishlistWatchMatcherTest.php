<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Watcher\WatchMatchRules;
use Luster\Addons\Wishlist\Watcher\WishlistWatchMatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Addons\Wishlist\WishlistRepo;
use Luster\Core\Database;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use PHPUnit\Framework\TestCase;

/**
 * Matching the Wishlist against stored network update mentions (Wishlist Watcher
 * plan, "Matching"). Every case reads from the database, the way a wish saved next
 * week is matched against posts stored today.
 */
final class WishlistWatchMatcherTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const DAY = 86400;

    private Database $db;
    private NetworkUpdatesRepo $updates;
    private WishlistWatchRepo $watch;
    private WishlistWatchMatcher $matcher;
    private int $nextPost = 900100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db      = NetworkUpdatesTables::makeWithWishlist();
        $this->updates = new NetworkUpdatesRepo($this->db);
        $this->watch   = new WishlistWatchRepo($this->db);
        $this->matcher = new WishlistWatchMatcher($this->db, $this->watch);
    }

    // -----------------------------------------------------------------------
    // The kinds
    // -----------------------------------------------------------------------

    public function testTheSameAddressIsASureMatchItsQueryIncluded(): void
    {
        $wish = $this->wish('My Harbor Wish', 'https://www.fan.example.org/fl/index.php?id=2');
        $this->post([
            self::mention('Moonlit Harbor', 'http://fan.example.org/fl/?id=2'),
            self::mention('Moonlit Harbor', 'http://fan.example.org/fl/?id=1'),
        ]);

        $this->match();

        self::assertSame([[$wish, 'Moonlit Harbor', WatchMatchRules::ADDRESS]], $this->matchRows());
    }

    public function testTheSameNameIsASureMatch(): void
    {
        $wish = $this->wish('Glass Orchard, The');
        $this->post([self::mention('Glass  Orchard -- the'), self::mention('Glass Orchards')]);

        $this->match();

        self::assertSame([[$wish, 'Glass  Orchard -- the', WatchMatchRules::NAME]], $this->matchRows());
    }

    public function testTheCommaSwapIsANameOnlyInAPostAboutPeople(): void
    {
        $given   = $this->wish('Rosalind Quill');
        $surname = $this->wish('Quill, Rosalind');
        $this->post([self::mention('Quill, Rosalind'), self::mention('Rosalind Quill')], ['Actors']);
        $this->post([self::mention('Quill, Rosalind', status: UpdateMention::AVAILABLE, section: 'Albums')], ['Albums']);

        $this->match();

        $kinds = $this->kindsBySubject();
        self::assertSame(WatchMatchRules::NAME, $kinds[$given]['Quill, Rosalind#Actors']);
        self::assertSame(WatchMatchRules::NAME, $kinds[$given]['Rosalind Quill#Actors']);
        self::assertSame(WatchMatchRules::POSSIBLE, $kinds[$given]['Quill, Rosalind#Albums'], 'one comma proves nothing outside people');
        self::assertSame(WatchMatchRules::NAME, $kinds[$surname]['Rosalind Quill#Actors'], 'both directions');
    }

    public function testTwoCommasAreNeverSwapped(): void
    {
        $wish = $this->wish('Rosalind Quill');
        $this->post([self::mention('Quill, Rosalind, Jr.')], ['Actors']);

        $this->match();

        self::assertSame([], $this->matchRows(), 'no swap, and "rosalind quill" isn\'t a run of words in "quill rosalind jr"');
        self::assertIsInt($wish);
    }

    public function testADroppedBracketAnotherWordOrderOrWholeWordsInsideAreOnlyPossible(): void
    {
        $bracket = $this->wish('Moonlit Harbor');
        $order   = $this->wish('Kettle Copper');
        $inside  = $this->wish('Lanterns');
        $short   = $this->wish('Pix');
        $this->post([
            self::mention('Moonlit Harbor (2019)'),
            self::mention('Copper Kettle'),
            self::mention('Paper Lanterns'),
            self::mention('Pix Quest: Fizz'),
        ]);

        $this->match();

        $kinds = $this->kindsBySubject();
        self::assertSame(['Moonlit Harbor (2019)#Movies' => WatchMatchRules::POSSIBLE], $kinds[$bracket]);
        self::assertSame(['Copper Kettle#Movies' => WatchMatchRules::POSSIBLE], $kinds[$order], 'the same words in another order');
        self::assertSame(['Paper Lanterns#Movies' => WatchMatchRules::POSSIBLE], $kinds[$inside], '8 letters, a whole word');
        self::assertArrayNotHasKey($short, $kinds, '3 letters is too little to be sure of anything');
    }

    public function testNestedBracketsAreDroppedWhole(): void
    {
        $wish = $this->wish('Up');
        $this->post([self::mention('Up (Film (2009))'), self::mention('Up (2009) (Remastered)')]);

        $this->match();

        self::assertSame([
            [$wish, 'Up (Film (2009))', WatchMatchRules::POSSIBLE],
            [$wish, 'Up (2009) (Remastered)', WatchMatchRules::POSSIBLE],
        ], $this->matchRows());
    }

    public function testANameWithEncodedEntitiesMatchesItselfAndKeepsItsMatch(): void
    {
        $wish = $this->wish('D&amp;apos;Angelo');
        $this->post([self::mention('D&amp;apos;Angelo'), self::mention('O&#039;Brien, Conan')], ['Personalities']);
        $other = $this->wish("Conan O'Brien");

        $this->match();
        [$first] = $this->matchIds();
        $this->db->pdo()->exec("UPDATE lstr_wishlist_watch_matches SET email_state = 'waiting' WHERE id = {$first}");
        $again = $this->match();

        self::assertSame([
            [$wish, 'D&amp;apos;Angelo', WatchMatchRules::NAME],
            [$other, 'O&#039;Brien, Conan', WatchMatchRules::NAME],
        ], $this->matchRows());
        self::assertSame([], $again->removed);
        self::assertSame([], $again->kept);
        self::assertSame('waiting', $this->db->pdo()->query("SELECT email_state FROM lstr_wishlist_watch_matches WHERE id = {$first}")->fetchColumn());
    }

    public function testAnEncodedCommaOrBracketCountsLikeAWrittenOne(): void
    {
        // Each of these only matches through the comma swap or a dropped bracket.
        $surname   = $this->wish('O&#039;Brien&#44; Conan');
        $bracketed = $this->wish('Moon &#40;Comet&#41;');
        $given     = $this->wish('Rosalind Quill');
        $short     = $this->wish('Up');
        $this->post([
            self::mention("Conan O'Brien"),
            self::mention("Conan O'Brien", status: UpdateMention::TAKEN, section: 'Taken'),
            self::mention('Quill&#44; Rosalind', status: UpdateMention::TAKEN, section: 'Taken'),
        ], ['Personalities']);
        $this->post([self::mention('Moon'), self::mention('Up &#40;2009&#41;')]);

        $this->match();

        self::assertSame([
            [$surname, "Conan O'Brien", WatchMatchRules::NAME],
            [$surname, "Conan O'Brien", WatchMatchRules::NAME],
            [$bracketed, 'Moon', WatchMatchRules::POSSIBLE],
            [$given, 'Quill&#44; Rosalind', WatchMatchRules::NAME],
            [$short, 'Up &#40;2009&#41;', WatchMatchRules::POSSIBLE],
        ], $this->matchRows());
    }

    public function testEntitiesAreDecodedOnceForEveryForm(): void
    {
        // Decoded twice, the bracket-free form would be "D'Angelo" and the swap "D'Angelo Angelo".
        $this->wish('D&amp;apos;Angelo');
        $this->wish('Angelo, D&amp;apos;Angelo');
        $this->post([self::mention("D'Angelo"), self::mention("D'Angelo Angelo")]);

        $this->match();

        self::assertSame([], $this->matchRows());
    }

    public function testJudgingOnlyTheCandidatesFindsExactlyWhatJudgingEveryPairWould(): void
    {
        mt_srand(20261202);
        $words   = ['moon', 'harbor', 'paper', 'lanterns', 'glass', 'orchard', 'quill', 'rosalind', 'velvet', 'comet', 'pix', 'quest'];
        $make    = static function (int $min, int $max) use ($words): string {
            $picked = [];
            for ($i = 0, $n = mt_rand($min, $max); $i < $n; $i++) {
                $picked[] = ucfirst($words[mt_rand(0, count($words) - 1)]);
            }
            $name = implode(' ', $picked);
            return match (mt_rand(0, 4)) {
                0 => $name . ' (' . ucfirst($words[mt_rand(0, count($words) - 1)]) . ')',
                1 => count($picked) > 1 ? $picked[1] . ', ' . $picked[0] . ' ' . implode(' ', array_slice($picked, 2)) : $name,
                2 => $name . ' (' . mt_rand(1990, 2026) . ' (Remake))',
                default => $name,
            };
        };
        $statuses = [UpdateMention::AVAILABLE, UpdateMention::AT_RISK, UpdateMention::CLEARED, UpdateMention::TAKEN];

        // Names with encoded entities, which a reader can pass on as written.
        $encoded = ['D&amp;apos;Angelo', 'Salt &amp; Pepper', 'Tom &amp;amp; Jerry (Film (1992))', 'O&#039;Brien, Conan', 'Moon &#40;Comet&#41;'];

        $wishes = [];
        for ($i = 0; $i < 40; $i++) {
            $wishes[] = $this->wish($make(1, 3), $i % 7 === 0 ? 'https://fan.example.org/w' . ($i % 5) . '/' : '');
        }
        foreach ($encoded as $name) {
            $wishes[] = $this->wish($name);
        }
        $this->watch->addName($wishes[0], 'Harbor Moon', WishlistWatchRepo::ALIAS, self::NOW);
        foreach ([['Actors'], ['Movies'], ['Albums', 'Musicians: Female']] as $categories) {
            $mentions = [];
            for ($i = 0; $i < 60; $i++) {
                $mentions[] = new UpdateMention($statuses[mt_rand(0, 3)], $make(1, 4), $i % 9 === 0 ? 'http://www.fan.example.org/w' . ($i % 5) : 'https://other.example.org/' . $i, '', 'Section', null);
            }
            foreach (['D&amp;apos;Angelo', 'Salt & Pepper', 'Tom &amp; Jerry', 'Conan O&#039;Brien', 'Moon (Comet)', 'Pepper'] as $j => $name) {
                $mentions[] = new UpdateMention($statuses[$j % 2], $name, 'https://enc.example.org/' . $j, '', 'Section', null);
            }
            $this->post($mentions, $categories);
        }

        $this->match();
        $indexed = $this->db->pdo()->query('SELECT wishlist_id, mention_id, kind FROM lstr_wishlist_watch_matches ORDER BY wishlist_id, mention_id')->fetchAll(\PDO::FETCH_NUM);

        // Every pair judged, the slow way.
        $everyPair = [];
        $mentionRows = $this->db->pdo()->query('SELECT m.id, m.status, m.subject, m.link_hash, p.categories FROM lstr_network_update_mentions m JOIN lstr_network_update_posts p ON p.id = m.post_ref ORDER BY m.id')->fetchAll();
        foreach ($this->db->pdo()->query('SELECT id, subject, url FROM lstr_wishlist ORDER BY id')->fetchAll() as $wish) {
            $aliases  = array_map([WatchMatchRules::class, 'profile'], $this->watch->namesFor([(int) $wish['id']])[(int) $wish['id']]['alias'] ?? []);
            $address  = \Luster\Support\NetworkUpdates\SubjectName::address((string) $wish['url']);
            foreach ($mentionRows as $m) {
                $kind = WatchMatchRules::kind(
                    WatchMatchRules::profile((string) $wish['subject']),
                    $aliases,
                    $address === '' ? '' : hash('sha256', $address),
                    [],
                    (string) $m['status'],
                    WatchMatchRules::profile((string) $m['subject']),
                    (string) $m['link_hash'],
                    \Luster\Support\NetworkUpdates\SubjectName::isAboutPeople(json_decode((string) $m['categories'], true)),
                );
                if ($kind !== null) {
                    $everyPair[] = [(int) $wish['id'], (int) $m['id'], $kind];
                }
            }
        }

        self::assertGreaterThan(50, count($everyPair), 'the names are close enough to match often');
        self::assertSame($everyPair, array_map(static fn(array $r): array => [(int) $r[0], (int) $r[1], (string) $r[2]], $indexed));
    }

    public function testPossibleIsOnlyForOpenAndAtRiskButSureMatchesAreForEveryStatus(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post([
            self::mention('Moonlit Harbor (2019)', status: UpdateMention::CLEARED),
            self::mention('Moonlit Harbor (2020)', status: UpdateMention::TAKEN),
            self::mention('Moonlit Harbor', status: UpdateMention::TAKEN),
            self::mention('Moonlit Harbor', status: UpdateMention::CLEARED, section: 'Removed from Troubles'),
        ]);

        $this->match();

        self::assertSame([
            [$wish, 'Moonlit Harbor', WatchMatchRules::NAME],
            [$wish, 'Moonlit Harbor', WatchMatchRules::NAME],
        ], $this->matchRows());
    }

    public function testAnAliasIsASureMatchAndNotThisHidesAPossibleOne(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->watch->addName($wish, 'Harbour of the Moon', WishlistWatchRepo::ALIAS, self::NOW);
        $this->watch->addName($wish, 'Moonlit Harbor (2019)', WishlistWatchRepo::NOT_THIS, self::NOW);
        $this->post([
            self::mention('Harbour of the Moon'),
            self::mention('Moonlit Harbor (2019)'),
            self::mention('Moonlit Harbor (2020)'),
        ]);

        $this->match();

        self::assertSame([
            [$wish, 'Harbour of the Moon', WatchMatchRules::ALIAS],
            [$wish, 'Moonlit Harbor (2020)', WatchMatchRules::POSSIBLE],
        ], $this->matchRows());
    }

    public function testTwoListingsWithOneNameAreTwoMatches(): void
    {
        $wish = $this->wish('Example');
        $this->post([self::mention('Example', 'https://one.example.org/'), self::mention('Example', 'https://two.example.org/')]);

        $this->match();

        self::assertCount(2, $this->matchRows());
    }

    // -----------------------------------------------------------------------
    // Which wishes and mentions
    // -----------------------------------------------------------------------

    public function testGrantedWishesAreNotMatchedHiddenOnesAre(): void
    {
        $this->wish('Moonlit Harbor', type: 'granted');
        $hidden = $this->wish('Paper Lanterns', active: false);
        $this->post([self::mention('Moonlit Harbor'), self::mention('Paper Lanterns')]);

        $this->match();

        self::assertSame([[$hidden, 'Paper Lanterns', WatchMatchRules::NAME]], $this->matchRows());
    }

    public function testAWishSavedAfterThePostsIsMatchedFromWhatIsStoredAndCountsAsSeen(): void
    {
        $this->post([self::mention('Quill, Rosalind')], ['Actors']);
        $this->post([self::mention('Quill, Rosalind')], ['Albums']);
        $wish = $this->wish('Rosalind Quill');

        $outcome = $this->matcher->match(self::NOW, 30, 'wish_saved', [$wish]);

        $kinds = $this->kindsBySubject();
        self::assertSame(WatchMatchRules::NAME, $kinds[$wish]['Quill, Rosalind#Actors']);
        self::assertSame(WatchMatchRules::POSSIBLE, $kinds[$wish]['Quill, Rosalind#Albums']);
        self::assertSame(1, $outcome->sureNew);
        self::assertSame(2, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM lstr_wishlist_watch_matches WHERE seen_at = ' . self::NOW)->fetchColumn());
        self::assertSame(['wish_saved'], $this->db->pdo()->query('SELECT DISTINCT found_by FROM lstr_wishlist_watch_matches')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testOnlyTheWishesAskedForAreMatched(): void
    {
        $asked = $this->wish('Moonlit Harbor');
        $this->wish('Paper Lanterns');
        $this->post([self::mention('Moonlit Harbor'), self::mention('Paper Lanterns')]);

        $this->matcher->match(self::NOW, 30, 'check_now', [$asked]);

        self::assertSame([[$asked, 'Moonlit Harbor', WatchMatchRules::NAME]], $this->matchRows());
        self::assertSame(0, $this->matcher->match(self::NOW, 30, 'check_now', [])->sureNew);
    }

    public function testWithdrawnAndOlderMentionsAreLeftAsTheyAre(): void
    {
        $wish  = $this->wish('Moonlit Harbor');
        $old   = $this->post([self::mention('Moonlit Harbor')], publishedAt: self::NOW - 60 * self::DAY);
        $kept  = self::mention('Paper Lanterns');
        $later = $this->post([self::mention('Moonlit Harbor', 'https://fan.example.org/mh/'), $kept]);
        $this->matcher->match(self::NOW, 90, 'automatic');
        self::assertCount(2, $this->matchRows());

        // The network takes the opening out of its post; the old post leaves the look-back.
        $edited = new UpdatePost('tfl', $later['post']->postId, $later['post']->title, $later['post']->url, $later['post']->publishedAt, $later['post']->categories, '<p>edited</p>');
        $this->updates->storePost($edited, new PostReading([$kept], []), self::NOW);
        self::assertNotNull($this->db->pdo()->query("SELECT withdrawn_at FROM lstr_network_update_mentions WHERE subject = 'Moonlit Harbor' AND link_url <> ''")->fetchColumn());
        self::assertIsArray($old);
        $outcome = $this->matcher->match(self::NOW, 30, 'automatic');

        self::assertSame([], $outcome->removed);
        self::assertCount(2, $this->matchRows(), 'history stays: withdrawn and older mentions are never re-judged');
    }

    // -----------------------------------------------------------------------
    // Keeping rows in line
    // -----------------------------------------------------------------------

    public function testAWishEditedSoItNoLongerMatches(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post([self::mention('Moonlit Harbor'), self::mention('Moonlit Harbor', 'https://two.example.org/')]);
        $this->match();
        [$unseen, $seen] = $this->matchIds();
        $this->db->pdo()->exec("UPDATE lstr_wishlist_watch_matches SET seen_at = 5, email_state = 'waiting' WHERE id = {$seen}");

        $this->db->pdo()->exec("UPDATE lstr_wishlist SET subject = 'Something Else' WHERE id = {$wish}");
        $outcome = $this->match();

        self::assertSame([$unseen], $outcome->removed, 'never seen: gone');
        self::assertSame([$seen], $outcome->kept);
        $row = $this->db->pdo()->query("SELECT kind, email_state, cancel_reason FROM lstr_wishlist_watch_matches WHERE id = {$seen}")->fetch();
        self::assertSame(['kind' => WatchMatchRules::NO_LONGER, 'email_state' => 'cancelled', 'cancel_reason' => 'wish_changed'], $row);

        $again = $this->match();
        self::assertSame([], $again->kept, 'already history: left alone');

        $this->db->pdo()->exec("UPDATE lstr_wishlist SET subject = 'Moonlit Harbor' WHERE id = {$wish}");
        $back = $this->match();
        self::assertContains($seen, $back->changed);
        self::assertSame(WatchMatchRules::NAME, $this->db->pdo()->query("SELECT kind FROM lstr_wishlist_watch_matches WHERE id = {$seen}")->fetchColumn());
    }

    public function testACategoryChangeTurnsANameMatchIntoAPossibleOneAndCancelsItsWaitingEmail(): void
    {
        $wish    = $this->wish('Rosalind Quill');
        $mention = self::mention('Quill, Rosalind');
        $stored  = $this->post([$mention], ['Actors']);
        $this->match();
        [$id] = $this->matchIds();
        $this->db->pdo()->exec("UPDATE lstr_wishlist_watch_matches SET email_state = 'waiting' WHERE id = {$id}");

        $recategorised = new UpdatePost('tfl', $stored['post']->postId, $stored['post']->title, $stored['post']->url, $stored['post']->publishedAt, ['Albums'], $stored['post']->html);
        $this->updates->storePost($recategorised, new PostReading([$mention], []), self::NOW);
        $outcome = $this->match();

        self::assertSame([$id], $outcome->changed);
        $row = $this->db->pdo()->query("SELECT kind, email_state, cancel_reason FROM lstr_wishlist_watch_matches WHERE id = {$id}")->fetch();
        self::assertSame(['kind' => WatchMatchRules::POSSIBLE, 'email_state' => 'cancelled', 'cancel_reason' => 'weaker_match'], $row);
    }

    public function testMatchingAgainChangesNothing(): void
    {
        $this->wish('Moonlit Harbor');
        $this->post([self::mention('Moonlit Harbor'), self::mention('Moonlit Harbor (2019)')]);

        $first  = $this->match();
        $second = $this->match();

        self::assertCount(2, $first->inserted);
        self::assertSame(1, $first->sureNew);
        self::assertSame([], $second->inserted);
        self::assertSame([], $second->changed);
        self::assertSame([], $second->removed);
    }

    public function testDeletingAWishRemovesItsWatchRowsOnly(): void
    {
        $gone = $this->wish('Moonlit Harbor');
        $stay = $this->wish('Paper Lanterns');
        $this->watch->addName($gone, 'Harbour of the Moon', WishlistWatchRepo::ALIAS, self::NOW);
        $this->watch->addName($stay, 'Lanterns of Paper', WishlistWatchRepo::ALIAS, self::NOW);
        $this->post([self::mention('Moonlit Harbor'), self::mention('Paper Lanterns')]);
        $this->match();

        (new WishlistRepo($this->db))->delete($gone);

        self::assertSame([[$stay, 'Paper Lanterns', WatchMatchRules::NAME]], $this->matchRows());
        self::assertSame([$stay], array_map('intval', $this->db->pdo()->query('SELECT wishlist_id FROM lstr_wishlist_watch_names')->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testTheSameNameTwiceIsKeptOnceAndABlankNameNotAtAll(): void
    {
        $wish = $this->wish('Moonlit Harbor');

        $this->watch->addName($wish, 'Harbour of the Moon', WishlistWatchRepo::ALIAS, self::NOW);
        $this->watch->addName($wish, ' harbour  OF the moon ', WishlistWatchRepo::ALIAS, self::NOW);
        $this->watch->addName($wish, ' ;; ', WishlistWatchRepo::ALIAS, self::NOW);

        self::assertSame(['Harbour of the Moon'], $this->watch->namesFor([$wish])[$wish]['alias']);

        $this->watch->replaceAliases($wish, ['Moon Harbour', 'Harbor Moon'], self::NOW);
        self::assertSame(['Moon Harbour', 'Harbor Moon'], $this->watch->namesFor([$wish])[$wish]['alias']);
    }

    public function testALongNameIsKeptAsStoredAndKeyedTheSameWay(): void
    {
        $wish = $this->wish('Moonlit Harbor');

        $this->watch->addName($wish, str_repeat('a', 256), WishlistWatchRepo::ALIAS, self::NOW);
        $this->watch->addName($wish, str_repeat('a', 255), WishlistWatchRepo::ALIAS, self::NOW);
        $this->watch->addName($wish, str_repeat('b', 255), WishlistWatchRepo::ALIAS, self::NOW);

        self::assertSame([str_repeat('a', 255), str_repeat('b', 255)], $this->watch->namesFor([$wish])[$wish]['alias'], 'cut to 255 first, so the 256 and the 255 are one name');
    }

    public function testAnUnknownWayOfFindingThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->matcher->match(self::NOW, 30, 'guessed');
    }

    // -----------------------------------------------------------------------

    private function match(int $lookbackDays = 30): \Luster\Addons\Wishlist\Watcher\MatchOutcome
    {
        return $this->matcher->match(self::NOW, $lookbackDays, 'automatic');
    }

    private function wish(string $subject, string $url = '', string $type = 'wanted', bool $active = true): int
    {
        $this->db->prepare('INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, ?, ?, ?)')
            ->execute([$subject, $url, $type, $active ? 1 : 0]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    private static function mention(
        string $subject,
        string $link = '',
        string $status = UpdateMention::AVAILABLE,
        string $section = 'Closed Movies (open for applications)',
    ): UpdateMention {
        return new UpdateMention($status, $subject, $link, '', $section, null);
    }

    /**
     * @param list<UpdateMention> $mentions
     * @param list<string>        $categories
     * @return array{post: UpdatePost, ref: int}
     */
    private function post(array $mentions, array $categories = ['Movies'], ?int $publishedAt = null): array
    {
        $id   = $this->nextPost++;
        $post = new UpdatePost('tfl', $id, 'Update ' . $id, 'https://thefanlistings.org/updates/?p=' . $id, $publishedAt ?? self::NOW - self::DAY, $categories, '<p>' . $id . '</p>');

        return ['post' => $post, 'ref' => $this->updates->storePost($post, new PostReading($mentions, []), self::NOW)->postRef];
    }

    /** @return list<array{0: int, 1: string, 2: string}> wish, mention subject, kind, in mention order */
    private function matchRows(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT w.wishlist_id, m.subject, w.kind FROM lstr_wishlist_watch_matches w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id ORDER BY w.wishlist_id, m.id'
        )->fetchAll(\PDO::FETCH_NUM);

        return array_map(static fn(array $r): array => [(int) $r[0], (string) $r[1], (string) $r[2]], $rows);
    }

    /** @return array<int, array<string, string>> wish => "subject#first category" => kind */
    private function kindsBySubject(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT w.wishlist_id, m.subject, p.categories, w.kind FROM lstr_wishlist_watch_matches w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id
               JOIN lstr_network_update_posts p ON p.id = m.post_ref'
        )->fetchAll(\PDO::FETCH_NUM);

        $kinds = [];
        foreach ($rows as [$wish, $subject, $categories, $kind]) {
            $kinds[(int) $wish][$subject . '#' . (json_decode((string) $categories, true)[0] ?? '')] = (string) $kind;
        }

        return $kinds;
    }

    /** @return list<int> */
    private function matchIds(): array
    {
        return array_map('intval', $this->db->pdo()->query('SELECT id FROM lstr_wishlist_watch_matches ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }
}
