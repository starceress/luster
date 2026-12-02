<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Core\NetworkAddressGuard;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedsRun;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\StoredPost;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use PHPUnit\Framework\TestCase;

/**
 * Reading both networks' feeds a page at a time, with the cursors that carry the work
 * across runs (Wishlist Watcher plan, "Older pages"). The two sites are fakes that
 * serve made-up posts ten to a page, newest first, a 304 for an unchanged page 1, and
 * a 404 past the last page, the way WordPress does. Everything else is real: the
 * guarded fetch, the feed and post readers, and the repository on SQLite.
 */
final class UpdateFeedsTest extends TestCase
{
    private const DAY = 86400;

    private int $now = 1_800_000_000;

    private float $clock = 0.0;

    /** Seconds every request takes on the fake clock, per network. */
    private array $takes = ['tfl' => 0.0, 'tafl' => 0.0];

    /** @var array<string, list<array{id: int, at: int, html: string}>> Newest first. */
    private array $feeds = ['tfl' => [], 'tafl' => []];

    /** @var array<string, string> network => 'error' (a 500) or 'cut' (a cut-off feed) */
    private array $trouble = [];

    /** @var list<array{0: string, 1: int, 2: bool}> network, page, conditional */
    private array $requests = [];

    /** @var list<string> */
    private array $userAgents = [];

    private bool $held = true;

    private int $nextId = 1000;

    private Database $db;
    private NetworkUpdatesRepo $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db   = NetworkUpdatesTables::make();
        $this->repo = new NetworkUpdatesRepo($this->db);
        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // Page 1 and the first read
    // -----------------------------------------------------------------------

    public function testAFirstRunReadsBothNetworksAndStoresEveryPost(): void
    {
        $this->addPosts('tfl', 5);
        $this->addPosts('tafl', 4);

        $run = $this->readFeeds();

        self::assertSame(FeedsRun::DONE, $run->outcome);
        self::assertSame(['tfl' => FeedsRun::READ, 'tafl' => FeedsRun::READ], $run->networks);
        self::assertTrue($run->allRead());
        self::assertSame(9, $this->posts());
        self::assertSame(9, $this->mentions());
        // Page 1 of each, then each look-back cursor finds the feed has no page 2.
        self::assertSame([['tfl', 1, false], ['tafl', 1, false], ['tfl', 2, false], ['tafl', 2, false]], $this->requests);
        self::assertFalse($run->catchingUp);
        self::assertSame(30, $this->state('tfl')['lookback_days_done']);
        self::assertSame($this->now, $this->state('tafl')['ok_at']);
        self::assertSame(['Mozilla/5.0 (compatible; LusterWishlistWatcher/1.0)'], array_values(array_unique($this->userAgents)));
    }

    public function testAnUnchangedPageOneIsA304AndStoresNothingNew(): void
    {
        $this->addPosts('tfl', 5);
        $this->addPosts('tafl', 5);
        $this->readFeeds();
        $this->requests = [];

        $run = $this->readFeeds();

        // tafl went second last time, so it goes first now.
        self::assertSame([['tafl', 1, true], ['tfl', 1, true]], $this->requests, 'the saved ETag sent, a 304 back, nothing else due');
        self::assertSame([], $run->stored);
        self::assertTrue($run->allRead());
    }

    public function testAFeedThatChangedIsReadAgain(): void
    {
        $this->addPosts('tfl', 5);
        $this->addPosts('tafl', 5);
        $this->readFeeds();
        $this->now += 3600;
        $this->addPosts('tfl', 1);
        $this->requests = [];

        $run = $this->readFeeds();

        self::assertContains(['tfl', 1, true], $this->requests, 'asked with the old ETag, and the new one came back');
        self::assertSame(11, $this->posts());
        self::assertCount(1, array_filter($run->stored, static fn(StoredPost $p): bool => $p->outcome === StoredPost::NEW));
        self::assertCount(5, array_filter($run->stored, static fn(StoredPost $p): bool => $p->outcome === StoredPost::UNCHANGED));
    }

    // -----------------------------------------------------------------------
    // Cursors
    // -----------------------------------------------------------------------

    public function testPageOneStoredThenTheDeadlineAndTheNextRunsA304StillReadsPage2(): void
    {
        $this->addPosts('tfl', 25);
        $this->addPosts('tafl', 5);
        $this->takes = ['tfl' => 29.5, 'tafl' => 29.5];

        $first = $this->readFeeds(seconds: 60.0);

        self::assertSame(FeedsRun::OUT_OF_TIME, $first->outcome);
        self::assertSame([['tfl', 1, false], ['tafl', 1, false]], $this->requests);
        self::assertSame(15, $this->posts());
        self::assertSame(2, $this->state('tfl')['cursors']['lookback']['page'], 'the cursor waits at page 2');

        $this->takes    = ['tfl' => 0.0, 'tafl' => 0.0];
        $this->requests = [];
        $this->readFeeds();

        self::assertSame([['tafl', 1, true], ['tfl', 1, true], ['tafl', 2, false], ['tfl', 2, false], ['tfl', 3, false], ['tfl', 4, false]], $this->requests);
        self::assertSame(30, $this->posts());
    }

    public function testShortRunsWithRoomForOneOlderPageEachGetThroughEveryPage(): void
    {
        $this->addPosts('tfl', 45);
        $this->readFeeds(maxOlderPages: 0);
        $this->requests = [];

        $runs = 0;
        do {
            $run = $this->readFeeds(askPageOne: false, maxOlderPages: 1);
            $runs++;
        } while ($run->catchingUp && $runs < 10);

        self::assertSame(45, $this->posts());
        $pages = array_map(static fn(array $r): int => $r[1], array_filter($this->requests, static fn(array $r): bool => $r[0] === 'tfl'));
        self::assertSame([2, 3, 4, 5, 6], array_values($pages), 'every older page read once, page 6 the 404');
        self::assertFalse($run->catchingUp);
    }

    public function testCatchingUpRunsSkipPageOne(): void
    {
        $this->addPosts('tfl', 25);
        $first = $this->readFeeds(maxOlderPages: 0);
        self::assertTrue($first->catchingUp);
        $this->requests = [];

        $this->readFeeds(askPageOne: false);

        self::assertNotContains(1, array_map(static fn(array $r): int => $r[1], $this->requests));
        self::assertSame(25, $this->posts());
    }

    public function testASlowNetworkCannotUseUpTwoRunsInARow(): void
    {
        $this->addPosts('tfl', 45);
        $this->addPosts('tafl', 45);
        $this->readFeeds(maxOlderPages: 0);
        $this->takes    = ['tfl' => 9.0, 'tafl' => 9.0];
        $this->requests = [];

        $this->readFeeds(askPageOne: false, seconds: 10.0);
        $firstRun = $this->requests;
        $this->requests = [];
        $this->readFeeds(askPageOne: false, seconds: 10.0);

        self::assertSame('tafl', $firstRun[0][0], 'tfl went first in the run before, so tafl goes first now');
        self::assertCount(1, $firstRun, 'one slow page used the run up');
        self::assertSame('tfl', $this->requests[0][0], 'and then tfl first again');
    }

    public function testARaisedLookBackCarriesOnFromWhereTheLastOneStopped(): void
    {
        $this->addPosts('tfl', 30, gap: 2 * self::DAY);

        $this->readFeeds(lookbackDays: 14);
        self::assertSame(10, $this->posts('tfl'), 'page 1 already reaches back 18 days');
        self::assertSame(14, $this->state('tfl')['lookback_days_done']);
        $nextPage = $this->state('tfl')['lookback_page'];
        $this->requests = [];

        $this->readFeeds(askPageOne: false, lookbackDays: 60);

        $tfl = array_values(array_filter($this->requests, static fn(array $r): bool => $r[0] === 'tfl'));
        self::assertSame(['tfl', $nextPage, false], $tfl[0]);
        self::assertSame(30, $this->posts());
        self::assertSame(60, $this->state('tfl')['lookback_days_done']);
    }

    public function testRaisingTheLookBackWhileItsCursorIsStillOpenReadsTheWholeNewRange(): void
    {
        $this->addPosts('tfl', 100, gap: self::DAY);

        $first = $this->readFeeds(lookbackDays: 14, maxOlderPages: 0);
        self::assertTrue($first->catchingUp, 'page 1 covers 10 days of 14');
        self::assertSame(0, $this->state('tfl')['lookback_days_done']);

        $run = $this->readFeeds(askPageOne: false, lookbackDays: 60);

        // Page k holds posts 10(k-1) to 10k-1 days old; page 7 is the first that reaches past 60.
        self::assertSame(70, $this->posts('tfl'));
        self::assertSame(60, $this->state('tfl')['lookback_days_done']);
        self::assertFalse($run->catchingUp);
    }

    public function testLoweringTheLookBackWhileItsCursorIsOpenLetsItFinishWhereItWasGoing(): void
    {
        $this->addPosts('tfl', 100, gap: self::DAY);
        $this->readFeeds(lookbackDays: 40, maxOlderPages: 0);

        $this->readFeeds(askPageOne: false, lookbackDays: 14);

        self::assertSame(50, $this->posts('tfl'));
        self::assertSame(40, $this->state('tfl')['lookback_days_done']);
    }

    public function testHeadingsLusterDidNotRecogniseNeverOutgrowTheStatesSetting(): void
    {
        $heading = str_repeat('Adopted Series ', 250);
        $this->addPosts('tfl', 25, html: "<p><strong>{$heading}</strong><br />Something</p>", title: str_repeat('Very long title ', 200), query: '?ref=' . str_repeat('a', 800));

        $this->readFeeds();

        $state = $this->state('tfl');
        self::assertGreaterThan(0, count($state['unrecognised']));
        self::assertLessThan(UpdateFeeds::UNRECOGNISED_KEPT, count($state['unrecognised']), 'the oldest dropped to stay within its share');
        self::assertLessThanOrEqual(UpdateFeeds::UNRECOGNISED_BYTES, strlen((string) json_encode($state['unrecognised'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        self::assertLessThanOrEqual(203, mb_strlen($state['unrecognised'][0]['heading']));
        self::assertLessThan(NetworkUpdatesRepo::MAX_SETTING_BYTES, strlen((string) $this->repo->readSetting('network_updates_tfl_read')));
    }

    public function testNewPostsBetweenRunsSkipNothing(): void
    {
        $this->addPosts('tfl', 15);
        $this->readFeeds();
        $this->now += 13 * 3600;
        $this->addPosts('tfl', 12);
        $this->requests = [];

        $run = $this->readFeeds();

        self::assertSame(27, $this->posts());
        self::assertContains(['tfl', 2, false], $this->requests, 'a catch-up cursor read page 2');
        self::assertFalse($run->catchingUp, 'and stopped once it reached what was stored');
    }

    public function testACursorStopsAfterTwelvePages(): void
    {
        $this->addPosts('tfl', 200, gap: 600);

        $run = $this->readFeeds();

        $pages = array_map(static fn(array $r): int => $r[1], array_filter($this->requests, static fn(array $r): bool => $r[0] === 'tfl'));
        self::assertSame(range(1, 13), array_values($pages));
        self::assertSame(130, $this->posts());
        self::assertFalse($run->catchingUp);
        self::assertSame(30, $this->state('tfl')['lookback_days_done'], 'not reopened');
        self::assertNotNull($this->state('tfl')['lookback_reached'], 'how far back it got is noted');
    }

    public function testTheWeeklyRefreshFindsAnEditThatLeftPageOne(): void
    {
        $this->addPosts('tfl', 25);
        $this->readFeeds();
        $edited = $this->feeds['tfl'][22]['id'];
        $this->feeds['tfl'][22]['html'] .= '<p><strong>Closed Movies (open for applications)</strong><br />Fresh Opening</p>';
        $this->requests = [];

        $this->now += 2 * self::DAY;
        $this->readFeeds();
        self::assertSame(0, $this->mentionsNamed('Fresh Opening'), 'not due yet: page 1 answered 304');

        $this->now += 6 * self::DAY;
        $this->requests = [];
        $run = $this->readFeeds();

        self::assertSame(1, $this->mentionsNamed('Fresh Opening'));
        self::assertContains(['tfl', 3, false], $this->requests);
        $changed = array_filter($run->stored, static fn(StoredPost $p): bool => $p->outcome === StoredPost::CHANGED);
        self::assertCount(1, $changed, "only post {$edited} was read again");
    }

    public function testTheWeeklyRefreshFindsAPostACursorSkippedWhenANewerOneWasDeleted(): void
    {
        $this->addPosts('tfl', 25);
        $this->readFeeds(maxOlderPages: 1);                 // page 1 and page 2 read
        $skipped = $this->feeds['tfl'][20]['id'];     // will slide onto page 2
        array_splice($this->feeds['tfl'], 3, 1);      // the network deletes a post on page 1

        $this->readFeeds(askPageOne: false);                // the cursor reads page 3 on
        self::assertFalse($this->stored('tfl', $skipped));

        $this->now += 8 * self::DAY;
        $this->readFeeds();

        self::assertTrue($this->stored('tfl', $skipped));
    }

    // -----------------------------------------------------------------------
    // A new reader version
    // -----------------------------------------------------------------------

    public function testANewReaderVersionAsksPageOneWithoutValidatorsAndReadsPostsAgain(): void
    {
        $this->addPosts('tfl', 5);
        $this->addPosts('tafl', 5);
        $this->readFeeds();
        $this->pretendReadUnderAnOldVersion();
        $this->requests = [];

        $run = $this->readFeeds(askPageOne: false);

        // Owed: asked even in a run that skips page 1, and with no If-None-Match, so no 304.
        self::assertEqualsCanonicalizing([['tfl', 1, false], ['tafl', 1, false]], array_slice($this->requests, 0, 2));
        self::assertCount(10, array_filter($run->stored, static fn(StoredPost $p): bool => $p->outcome === StoredPost::CHANGED));
        self::assertFalse($this->state('tfl')['upgrading']);
        self::assertFalse($this->state('tfl')['page1_owed']);
    }

    public function testTheOwedPageOneAndTheRestartedRefreshSurviveShortRuns(): void
    {
        $this->addPosts('tfl', 25);
        $this->addPosts('tafl', 25);
        $this->readFeeds();
        $this->pretendReadUnderAnOldVersion();
        $this->takes    = ['tfl' => 9.0, 'tafl' => 9.0];
        $this->requests = [];

        $this->readFeeds(askPageOne: false, seconds: 10.0);
        self::assertCount(1, $this->requests);
        $first = $this->requests[0][0];
        $other = $first === 'tfl' ? 'tafl' : 'tfl';
        self::assertTrue($this->state($other)['page1_owed'], 'saved until done');
        self::assertTrue($this->state($first)['upgrading'], 'its refresh is still to come');
        self::assertSame(2, $this->state($first)['cursors']['refresh']['page']);

        $this->takes    = ['tfl' => 0.0, 'tafl' => 0.0];
        $this->requests = [];
        $this->readFeeds(askPageOne: false);

        self::assertContains([$other, 1, false], $this->requests);
        self::assertFalse($this->state('tfl')['upgrading']);
        self::assertFalse($this->state('tafl')['upgrading']);
    }

    public function testAnUpgradeDuringAPartDoneRefreshStartsItOver(): void
    {
        $this->addPosts('tfl', 45);
        $this->readFeeds();
        $this->now += 8 * self::DAY;
        $this->readFeeds(askPageOne: false, maxOlderPages: 3);   // tafl's empty refresh, then tfl's pages 2 and 3
        self::assertSame(4, $this->state('tfl')['cursors']['refresh']['page']);

        $this->pretendReadUnderAnOldVersion();
        $this->requests = [];
        $this->readFeeds(askPageOne: false, maxOlderPages: 0);

        self::assertSame(2, $this->state('tfl')['cursors']['refresh']['page'], 'started over for the new reading');
    }

    // -----------------------------------------------------------------------
    // Failures
    // -----------------------------------------------------------------------

    public function testAFailedNetworkKeepsWhatItHadAndTheOtherCarriesOn(): void
    {
        $this->addPosts('tfl', 5);
        $this->addPosts('tafl', 5);
        $this->readFeeds();
        $okAt = $this->state('tfl')['ok_at'];
        $this->now += 3600;
        $this->addPosts('tafl', 1);
        $this->trouble['tfl'] = 'error';

        $run = $this->readFeeds();

        self::assertSame(FeedsRun::FAILED, $run->networks['tfl']);
        self::assertSame(FeedsRun::READ, $run->networks['tafl']);
        self::assertFalse($run->allRead());
        self::assertSame(11, $this->posts());
        self::assertSame($okAt, $this->state('tfl')['ok_at']);
        self::assertSame($this->now, $this->state('tfl')['failed_at']);
        self::assertStringContainsString('500', $this->state('tfl')['error']);
    }

    public function testACutOffFeedIsAFailureAndSaysSo(): void
    {
        $this->addPosts('tfl', 5);
        $this->trouble['tfl'] = 'cut';

        $run = $this->readFeeds();

        self::assertSame(FeedsRun::FAILED, $run->networks['tfl']);
        self::assertTrue($this->state('tfl')['cut_off']);
        self::assertSame(0, $this->posts('tfl'));
    }

    public function testALostLockStoresNothingAndSavesNothing(): void
    {
        $this->addPosts('tfl', 5);
        $this->held = false;

        $run = $this->readFeeds();

        self::assertSame(FeedsRun::LOCK_LOST, $run->outcome);
        self::assertFalse($run->allRead());
        self::assertSame(0, $this->posts());
        self::assertSame([], $this->repo->readState('tfl'));
        self::assertNull($this->repo->readSetting(UpdateFeeds::TURN_KEY));
    }

    public function testHeadingsLusterDidNotRecogniseAreKeptWithTheirPost(): void
    {
        $this->addPosts('tfl', 1, html: '<p><strong>Adopted Series</strong><br />Something</p>');

        $this->readFeeds();

        $unrecognised = $this->state('tfl')['unrecognised'];
        self::assertCount(1, $unrecognised);
        self::assertSame('Adopted Series', $unrecognised[0]['heading']);
        self::assertSame($this->feeds['tfl'][0]['id'], $unrecognised[0]['post_id']);
    }

    // -----------------------------------------------------------------------

    private function readFeeds(bool $askPageOne = true, int $lookbackDays = 30, int $maxOlderPages = 24, float $seconds = 60.0): FeedsRun
    {
        $fetch = new GuardedFetch(UpdateFeeds::USER_AGENT, fn(array $request): array => $this->answer($request));

        return (new UpdateFeeds($this->repo, $fetch))->run(
            $askPageOne,
            $lookbackDays,
            $maxOlderPages,
            new Deadline($seconds, fn(): float => $this->clock),
            fn(): bool => $this->held,
            $this->now,
        );
    }

    /**
     * @param array{url: string, headers: list<string>, user_agent: string} $request
     * @return array<string, mixed>
     */
    private function answer(array $request): array
    {
        $network = str_contains($request['url'], 'animefanlistings') ? 'tafl' : 'tfl';
        $page    = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;
        $sent    = '';
        foreach ($request['headers'] as $line) {
            if (stripos($line, 'If-None-Match:') === 0) {
                $sent = trim(substr($line, 14));
            }
        }

        $this->requests[]   = [$network, $page, $sent !== ''];
        $this->userAgents[] = $request['user_agent'];
        $this->clock       += $this->takes[$network];

        if (($this->trouble[$network] ?? '') === 'error') {
            return ['status' => 500, 'body' => 'Oops', 'headers' => ['HTTP/1.1 500 Internal Server Error']];
        }

        $posts = array_slice($this->feeds[$network], ($page - 1) * 10, 10);
        if ($posts === [] && $page > 1) {
            return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
        }

        $etag = '"' . md5(serialize($posts)) . '"';
        if ($page === 1 && $sent === $etag) {
            return ['status' => 304, 'body' => '', 'headers' => ['HTTP/1.1 304 Not Modified', 'ETag: ' . $etag]];
        }

        $body = $this->rss($network, $posts);
        if (($this->trouble[$network] ?? '') === 'cut') {
            $body = substr($body, 0, (int) (strlen($body) / 2));
        }

        return ['status' => 200, 'body' => $body, 'headers' => ['HTTP/1.1 200 OK', 'ETag: ' . $etag]];
    }

    /** @param list<array{id: int, at: int, html: string}> $posts */
    private function rss(string $network, array $posts): string
    {
        $base  = $network === 'tfl' ? 'https://thefanlistings.org/updates/' : 'https://www.animefanlistings.com/updates/';
        $items = '';
        foreach ($posts as $post) {
            $items .= '<item><title>' . htmlspecialchars($post['title'] ?? 'Movies: F/U/C/O', ENT_XML1) . '</title>'
                . '<link>' . $base . '2026/11/' . $post['id'] . '/' . htmlspecialchars($post['query'] ?? '', ENT_XML1) . '</link>'
                . '<pubDate>' . gmdate('D, d M Y H:i:s', $post['at']) . ' +0000</pubDate>'
                . '<category><![CDATA[Movies]]></category>'
                . '<guid isPermaLink="false">' . $base . '?p=' . $post['id'] . '</guid>'
                . '<content:encoded><![CDATA[' . $post['html'] . ']]></content:encoded></item>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
            . '<channel><title>Updates</title>' . $items . '</channel></rss>';
    }

    /** Adds $count posts at the top of a feed, newest first, an hour (or $gap seconds) apart. */
    private function addPosts(string $network, int $count, int $gap = 3600, ?string $html = null, ?string $title = null, string $query = ''): void
    {
        $newest = $this->feeds[$network][0]['at'] ?? $this->now - $count * $gap;
        $new    = [];
        for ($i = $count; $i >= 1; $i--) {
            $id    = $this->nextId++;
            $new[] = [
                'id'    => $id,
                'at'    => min($this->now, $newest + $i * $gap),
                'html'  => $html ?? '<p><strong>Closed Movies (open for applications)</strong><br />Subject ' . $id . '</p>',
                'title' => $title ?? 'Movies: F/U/C/O',
                'query' => $query,
            ];
        }
        $this->feeds[$network] = array_merge($new, $this->feeds[$network]);
    }

    private function pretendReadUnderAnOldVersion(): void
    {
        foreach (['tfl', 'tafl'] as $network) {
            $state = $this->repo->readState($network);
            if ($state === []) {
                continue;
            }
            $state['read_version']       = UpdatePostReader::VERSION - 1;
            $state['validators_version'] = UpdatePostReader::VERSION - 1;
            $this->repo->saveState($network, $state);
        }
        $this->db->pdo()->exec("UPDATE lstr_network_update_posts SET read_hash = 'from-an-older-reader'");
    }

    /** @return array<string, mixed> */
    private function state(string $network): array
    {
        return $this->repo->readState($network);
    }

    private function posts(?string $network = null): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM lstr_network_update_posts' . ($network !== null ? ' WHERE network = ?' : ''));
        $stmt->execute($network !== null ? [$network] : []);

        return (int) $stmt->fetchColumn();
    }

    private function mentions(): int
    {
        return (int) $this->db->pdo()->query('SELECT COUNT(*) FROM lstr_network_update_mentions')->fetchColumn();
    }

    private function mentionsNamed(string $subject): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM lstr_network_update_mentions WHERE subject = ? AND withdrawn_at IS NULL');
        $stmt->execute([$subject]);

        return (int) $stmt->fetchColumn();
    }

    private function stored(string $network, int $postId): bool
    {
        return $this->repo->storedPost($network, $postId) !== null;
    }
}
