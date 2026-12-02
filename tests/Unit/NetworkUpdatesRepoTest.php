<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\StoredPost;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use PHPUnit\Framework\TestCase;

/**
 * Storing network update posts and keeping their mentions in step with edits
 * (Wishlist Watcher plan, "Storing a post").
 */
final class NetworkUpdatesRepoTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private Database $db;
    private NetworkUpdatesRepo $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db   = NetworkUpdatesTables::make();
        $this->repo = new NetworkUpdatesRepo($this->db);
    }

    public function testStoringAPostTwiceAddsNothing(): void
    {
        $post    = self::post('<p>Body</p>');
        $reading = self::reading([self::mention(UpdateMention::AVAILABLE, 'Example')]);

        $first  = $this->repo->storePost($post, $reading, self::NOW);
        $second = $this->repo->storePost($post, $reading, self::NOW + 60);

        self::assertSame(StoredPost::NEW, $first->outcome);
        self::assertCount(1, $first->added);
        self::assertSame(StoredPost::UNCHANGED, $second->outcome);
        self::assertSame($first->postRef, $second->postRef);
        self::assertSame([], $second->added);
        self::assertSame(1, $this->rowCount('lstr_network_update_posts'));
        self::assertSame(1, $this->rowCount('lstr_network_update_mentions'));
        self::assertSame(self::NOW + 60, (int) $this->value('SELECT last_read_at FROM lstr_network_update_posts'));
        self::assertSame(self::NOW, (int) $this->value('SELECT first_read_at FROM lstr_network_update_posts'));
    }

    public function testAnEditedPostKeepsUnchangedMentionsAndRefreshesWhatTheySay(): void
    {
        $kept   = self::mention(UpdateMention::AT_RISK, 'Example', 'https://fan.example.org/', 'Overdue', '2026-12-01');
        $stored = $this->repo->storePost(self::post('<p>One</p>'), self::reading([$kept]), self::NOW);
        $id     = $stored->added[0];

        $corrected = self::mention(UpdateMention::AT_RISK, 'Example ', 'https://www.fan.example.org', 'Overdue (corrected)', '2026-12-03');
        $result    = $this->repo->storePost(self::post('<p>Two</p>'), self::reading([$corrected]), self::NOW + 60);

        self::assertSame(StoredPost::CHANGED, $result->outcome);
        self::assertSame([$id], $result->kept);
        self::assertSame([], $result->added);
        self::assertSame([], $result->withdrawn);
        self::assertSame([], $result->identities, 'nothing about which listings are mentioned changed');
        $row = $this->row('SELECT * FROM lstr_network_update_mentions WHERE id = ?', [$id]);
        self::assertSame('2026-12-03', $row['deadline'], 'a deadline corrected in place');
        self::assertSame('Overdue (corrected)', $row['section']);
        self::assertSame('https://www.fan.example.org', $row['link_url']);
        self::assertNull($row['withdrawn_at']);
    }

    public function testAChangedAddressIsAWithdrawnMentionAndANewOne(): void
    {
        $stored = $this->repo->storePost(
            self::post('<p>One</p>'),
            self::reading([self::mention(UpdateMention::AVAILABLE, 'Example', 'https://one.example.org/')]),
            self::NOW,
        );

        $result = $this->repo->storePost(
            self::post('<p>Two</p>'),
            self::reading([self::mention(UpdateMention::AVAILABLE, 'Example', 'https://two.example.org/')]),
            self::NOW + 60,
        );

        self::assertSame($stored->added, $result->withdrawn);
        self::assertCount(1, $result->added);
        self::assertNotSame($stored->added[0], $result->added[0], 'two listings with one name never share a row');
        self::assertSame(self::NOW + 60, (int) $this->value('SELECT withdrawn_at FROM lstr_network_update_mentions WHERE id = ?', [$stored->added[0]]));
        self::assertCount(2, $result->identities);
    }

    public function testAChangedStatusIsAWithdrawnMentionAndANewOne(): void
    {
        $stored = $this->repo->storePost(self::post('<p>One</p>'), self::reading([self::mention(UpdateMention::AT_RISK, 'Example')]), self::NOW);
        $result = $this->repo->storePost(self::post('<p>Two</p>'), self::reading([self::mention(UpdateMention::CLEARED, 'Example')]), self::NOW + 60);

        self::assertSame($stored->added, $result->withdrawn);
        self::assertCount(1, $result->added);
        self::assertCount(1, $result->identities, 'the same listing, now with another status');
    }

    public function testARemovedMentionIsWithdrawnNotDeletedAndComesBackAsTheSameRow(): void
    {
        $a = self::mention(UpdateMention::AVAILABLE, 'Alpha');
        $b = self::mention(UpdateMention::AVAILABLE, 'Beta');

        $first  = $this->repo->storePost(self::post('<p>One</p>'), self::reading([$a, $b]), self::NOW);
        $second = $this->repo->storePost(self::post('<p>Two</p>'), self::reading([$a]), self::NOW + 60);
        $third  = $this->repo->storePost(self::post('<p>Three</p>'), self::reading([$a, $b]), self::NOW + 120);

        $betaId = $first->added[1];
        self::assertSame([$betaId], $second->withdrawn);
        self::assertSame(2, $this->rowCount('lstr_network_update_mentions'), 'never deleted here');
        self::assertSame([$betaId], $third->returned);
        self::assertSame([], $third->added);
        self::assertNull($this->value('SELECT withdrawn_at FROM lstr_network_update_mentions WHERE id = ?', [$betaId]));
        self::assertSame([$b->identityKey('tfl')], $third->identities);
    }

    public function testATitleOrCategoryChangeIsReadAgain(): void
    {
        $this->repo->storePost(self::post('<p>Body</p>', 'Movies: Troubles'), self::reading([]), self::NOW);

        $title    = $this->repo->storePost(self::post('<p>Body</p>', 'Movies: F/U/C/O'), self::reading([]), self::NOW + 1);
        $category = $this->repo->storePost(self::post('<p>Body</p>', 'Movies: F/U/C/O', ['Albums']), self::reading([]), self::NOW + 2);

        self::assertSame(StoredPost::CHANGED, $title->outcome);
        self::assertSame(StoredPost::CHANGED, $category->outcome);
        self::assertSame('["Albums"]', $this->value('SELECT categories FROM lstr_network_update_posts'));
        self::assertSame(UpdatePostReader::readHash(self::post('<p>Body</p>', 'Movies: F/U/C/O', ['Albums'])), $this->value('SELECT read_hash FROM lstr_network_update_posts'));
    }

    public function testLongTextIsCutToFitButKeyedInFull(): void
    {
        $long    = str_repeat('Long name ', 70);
        $mention = self::mention(UpdateMention::AVAILABLE, $long, 'https://example.org/' . str_repeat('a', 1200));

        $stored = $this->repo->storePost(self::post('<p>x</p>', str_repeat('T', 600)), self::reading([$mention]), self::NOW);
        $row    = $this->row('SELECT * FROM lstr_network_update_mentions WHERE id = ?', [$stored->added[0]]);

        self::assertSame(500, mb_strlen($row['subject']));
        self::assertSame(1000, mb_strlen($row['link_url']));
        self::assertSame($mention->mentionKey(), $row['mention_key']);
        self::assertSame(hash('sha256', $mention->subjectNorm()), $row['subject_hash']);
        self::assertSame(500, mb_strlen((string) $this->value('SELECT title FROM lstr_network_update_posts')));
    }

    public function testAMentionWithoutALinkHasNoLinkHash(): void
    {
        $stored = $this->repo->storePost(self::post('<p>x</p>'), self::reading([self::mention(UpdateMention::AVAILABLE, 'Example')]), self::NOW);

        self::assertSame('', $this->value('SELECT link_hash FROM lstr_network_update_mentions WHERE id = ?', [$stored->added[0]]));
    }

    public function testAFailedStoreLeavesNothingHalfDone(): void
    {
        $this->db->pdo()->exec('CREATE TRIGGER no_mentions BEFORE INSERT ON lstr_network_update_mentions BEGIN SELECT RAISE(ABORT, \'refused\'); END');

        try {
            $this->repo->storePost(self::post('<p>x</p>'), self::reading([self::mention(UpdateMention::AVAILABLE, 'Example')]), self::NOW);
            self::fail('the insert should have failed');
        } catch (\PDOException) {
            // expected
        }

        self::assertSame(0, $this->rowCount('lstr_network_update_posts'), 'the post went with its mentions');
    }

    public function testOldPostsGoExceptWhatSomethingPointsAt(): void
    {
        $this->db->pdo()->exec('CREATE TABLE lstr_wishlist_watch_matches (id INTEGER PRIMARY KEY, mention_id INTEGER NOT NULL)');

        $old       = $this->repo->storePost(self::post('<p>a</p>', 'Old', [], 100, 1), self::reading([self::mention(UpdateMention::AVAILABLE, 'Kept'), self::mention(UpdateMention::AVAILABLE, 'Gone')]), self::NOW);
        $oldUnused = $this->repo->storePost(self::post('<p>b</p>', 'Old too', [], 100, 2), self::reading([self::mention(UpdateMention::AVAILABLE, 'Gone too')]), self::NOW);
        $recent    = $this->repo->storePost(self::post('<p>c</p>', 'Recent', [], 5000, 3), self::reading([self::mention(UpdateMention::AVAILABLE, 'Recent')]), self::NOW);
        $this->db->prepare('INSERT INTO lstr_wishlist_watch_matches (mention_id) VALUES (?)')->execute([$old->added[0]]);

        $removed = $this->repo->removeOld(1000, [['lstr_wishlist_watch_matches', 'mention_id'], ['lstr_not_there', 'mention_id']]);

        self::assertSame(1, $removed);
        self::assertSame([$old->added[0], $recent->added[0]], array_map('intval', $this->db->pdo()->query('SELECT id FROM lstr_network_update_mentions ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame([$old->postRef, $recent->postRef], array_map('intval', $this->db->pdo()->query('SELECT id FROM lstr_network_update_posts ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertNotContains($oldUnused->postRef, array_map('intval', $this->db->pdo()->query('SELECT id FROM lstr_network_update_posts')->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testStateIsSavedAndReadAsJson(): void
    {
        self::assertSame([], $this->repo->readState('tfl'));

        $this->repo->saveState('tfl', ['ok_at' => 5, 'error' => '']);
        $this->repo->saveState('tfl', ['ok_at' => 6, 'error' => 'Nope']);

        self::assertSame(['ok_at' => 6, 'error' => 'Nope'], $this->repo->readState('tfl'));
        self::assertSame([], $this->repo->readState('tafl'));

        $this->db->prepare('UPDATE lstr_site_settings SET setting_value = ? WHERE setting_key = ?')->execute(['not json', 'network_updates_tfl_read']);
        self::assertSame([], $this->repo->readState('tfl'));
    }

    public function testAStateTooBigForItsSettingIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->repo->saveState('tfl', ['ok_at' => 5]);

        try {
            $this->repo->saveState('tfl', ['ok_at' => 6, 'unrecognised' => [str_repeat('x', NetworkUpdatesRepo::MAX_SETTING_BYTES)]]);
            self::fail('an oversized state was saved');
        } catch (\LengthException) {
            // expected: a TEXT column holds 65,535 bytes, and strict MySQL refuses more
        }

        self::assertSame(['ok_at' => 5], $this->repo->readState('tfl'));
    }

    public function testAnUnknownNetworkHasNoState(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->readState('other');
    }

    public function testTheNewestStoredPost(): void
    {
        self::assertNull($this->repo->newestPublished('tfl'));

        $this->repo->storePost(self::post('<p>a</p>', 'A', [], 300, 1), self::reading([]), self::NOW);
        $this->repo->storePost(self::post('<p>b</p>', 'B', [], 700, 2), self::reading([]), self::NOW);

        self::assertSame(700, $this->repo->newestPublished('tfl'));
        self::assertNull($this->repo->newestPublished('tafl'));
    }

    // -----------------------------------------------------------------------

    /** @param list<string> $categories */
    private static function post(string $html, string $title = 'Movies: F/U/C/O', array $categories = ['Movies'], int $publishedAt = 1_790_000_000, int $postId = 900101): UpdatePost
    {
        return new UpdatePost('tfl', $postId, $title, 'https://thefanlistings.org/updates/?p=' . $postId, $publishedAt, $categories, $html);
    }

    /** @param list<UpdateMention> $mentions */
    private static function reading(array $mentions): PostReading
    {
        return new PostReading($mentions, []);
    }

    private static function mention(string $status, string $subject, string $link = '', string $section = 'Section', ?string $deadline = null): UpdateMention
    {
        return new UpdateMention($status, $subject, $link, '', $section, $status === UpdateMention::AT_RISK ? $deadline : null);
    }

    private function rowCount(string $table): int
    {
        return (int) $this->db->pdo()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    /** @param list<mixed> $params */
    private function value(string $sql, array $params = []): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    private function row(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }
}
