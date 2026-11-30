<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\LinkChecker;
use Luster\Core\NetworkAddressGuard;
use PHPUnit\Framework\TestCase;

/**
 * The deadline on LinkChecker's backlink search, tested through the real fetch
 * code. Only the DNS lookup and the curl transfer at the very end are fakes, so
 * the host checks, the deadline checks and the timeout worked out for each
 * transfer are the real ones: taking any of them out makes a test here fail.
 *
 * The fake site is a list of addresses, each with how long it takes to answer
 * and what it answers. A transfer that would take longer than the timeout it
 * was given stops at that timeout and fails, the way curl does. A "stalling"
 * page sends its headers and part of itself at once, then never finishes, so
 * its transfer always runs to the timeout and comes back with what arrived
 * (LinkCheckerCurlTransferTest shows real curl doing exactly that). The clock
 * only moves when a fake lookup or transfer says so.
 */
final class LinkCheckerDeadlineTest extends TestCase
{
    private const OWNER     = 'https://owner.test/';
    private const HOME      = 'https://fan.test/';
    private const PUBLIC_IP = '93.184.215.14';

    private const BACKLINK = '<a href="https://owner.test/">Owner</a>';

    private float $clock = 1000.0;

    /** @var array<string, array{0: float, 1: int, 2: string, 3: ?string, 4: bool}> address => [seconds, code, body, Location, stalls] */
    private array $site = [];

    /** @var list<array{url: string, timeout: int}> every transfer that started, with the timeout it was given */
    private array $transfers = [];

    /** @var list<float> seconds each DNS lookup takes, in order; once empty, lookups are instant */
    private array $lookupDelays = [];

    private int $lookups = 0;

    private string $resolvedIp = self::PUBLIC_IP;

    protected function setUp(): void
    {
        NetworkAddressGuard::useResolverForTests(fn (string $host): array => $this->resolve());
        LinkChecker::useTransferForTests(
            fn (string $url, array $ips, int $timeoutMs): array => $this->transfer($url, $timeoutMs),
            fn (): float => $this->clock,
        );
    }

    protected function tearDown(): void
    {
        // PHPUnit runs this even when the test failed, so the fakes never
        // outlive the test that set them.
        LinkChecker::useTransferForTests(null, null);
        NetworkAddressGuard::useResolverForTests(null);
    }

    // -----------------------------------------------------------------------
    // No deadline: the answers the page has always had
    // -----------------------------------------------------------------------

    public function testNoDeadlineFindsABacklinkOnTheHomePage(): void
    {
        $this->page(self::HOME, '<p>Hi!</p>' . self::BACKLINK);

        self::assertSame('found', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
        self::assertSame([10000], array_column($this->transfers, 'timeout'));
    }

    public function testNoDeadlineFindsABacklinkOnTheLinksPage(): void
    {
        $this->page(self::HOME, '<p>No buttons here.</p>');
        $this->page('https://fan.test/links/', self::BACKLINK);

        self::assertSame('found', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
        self::assertSame(
            [self::HOME, 'https://fan.test/fanlistings/', 'https://fan.test/affiliates/', 'https://fan.test/links/'],
            array_column($this->transfers, 'url'),
        );
    }

    public function testNoDeadlineSaysMissingWhenTheBacklinkIsNowhere(): void
    {
        $this->page(self::HOME, '<p>No buttons here.</p>');

        self::assertSame('missing', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    public function testNoDeadlineSaysUncheckedWhenTheSiteDoesNotAnswer(): void
    {
        $this->down(self::HOME, 2.0);

        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    public function testNoDeadlineGivesEveryTransferTheUsualTenSeconds(): void
    {
        $this->slowSite();

        LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER);

        self::assertNotSame([], $this->transfers);
        foreach ($this->transfers as $transfer) {
            self::assertSame(10000, $transfer['timeout'], $transfer['url']);
        }
    }

    /**
     * The case that made the deadline necessary: every fetch answers inside its
     * 10 seconds, but redirects on the home page and on all three usual pages
     * add up to minutes. Without a deadline that's still today's behaviour.
     */
    public function testNoDeadlineASlowSiteTakesMinutesAndSaysMissing(): void
    {
        $this->slowSite();
        $start = $this->clock;

        self::assertSame('missing', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
        self::assertGreaterThan(200.0, $this->clock - $start);
    }

    // -----------------------------------------------------------------------
    // With a deadline
    // -----------------------------------------------------------------------

    public function testTheDeadlineStopsTheSlowSiteWithOutOfTime(): void
    {
        $this->slowSite();
        $deadline = $this->clock + 60.0;

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $deadline));
        self::assertLessThanOrEqual($deadline, $this->clock, 'nothing ran past the deadline');

        // The last transfer was given only the time that was left, not 10 seconds.
        $last = end($this->transfers);
        self::assertIsArray($last);
        self::assertLessThan(10000, $last['timeout']);
        self::assertGreaterThan(0, $last['timeout']);
    }

    public function testABacklinkFoundBeforeTheDeadlineIsStillFound(): void
    {
        $this->page(self::HOME, '<p>No buttons here.</p>', 3.0);
        $this->page('https://fan.test/affiliates/', self::BACKLINK, 3.0);

        self::assertSame('found', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock + 60.0));
    }

    public function testEachTransferGetsTenSecondsWhenThereIsPlentyOfTime(): void
    {
        $this->page(self::HOME, self::BACKLINK);

        LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 60.0);

        self::assertSame([10000], array_column($this->transfers, 'timeout'));
    }

    public function testATransferGetsOnlyTheTimeLeftWhenThatIsLess(): void
    {
        $this->page(self::HOME, self::BACKLINK);

        LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 3.5);

        self::assertSame([3500], array_column($this->transfers, 'timeout'));
    }

    public function testATransferCutShortByTheDeadlineIsOutOfTimeNotAFailedFetch(): void
    {
        // Answers in 9 seconds, but only 4 are left.
        $this->page(self::HOME, self::BACKLINK, 9.0);
        $deadline = $this->clock + 4.0;

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocal(self::HOME, self::OWNER, $deadline));
        self::assertSame([4000], array_column($this->transfers, 'timeout'));
    }

    public function testASlowLookupInsideTheFetchLeavesNoTimeAndNoTransferStarts(): void
    {
        // The first lookup is the host check before the fetch; the second is the
        // fetch's own, just before the transfer. Only the second one is slow, so
        // this needs the time to be worked out again after the lookup.
        $this->page(self::HOME, self::BACKLINK);
        $this->lookupDelays = [0.0, 61.0];

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 60.0));
        self::assertSame(2, $this->lookups);
        self::assertSame([], $this->transfers);
    }

    public function testASlowHostCheckLeavesNoTimeAndNoTransferStarts(): void
    {
        $this->page(self::HOME, self::BACKLINK);
        $this->lookupDelays = [61.0];

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 60.0));
        self::assertSame([], $this->transfers);
        // Once the time is gone, the fetch doesn't even look the host up again.
        self::assertSame(1, $this->lookups);
    }

    public function testNoLookupStartsWhenTheHomePageFinishesRightAtTheDeadline(): void
    {
        // The home page is read in exactly the second that was left. The deep
        // check's own host check would be a third lookup, and here a slow one:
        // it must not start at all.
        $this->page(self::HOME, '<p>No buttons here.</p>', 1.0);
        $this->lookupDelays = [0.0, 0.0, 61.0];
        $deadline = $this->clock + 1.0;

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $deadline));
        self::assertSame(2, $this->lookups, 'only the home page fetch looked the host up');
        self::assertSame($deadline, $this->clock);
        self::assertSame([self::HOME], array_column($this->transfers, 'url'));
    }

    public function testAnExpiredDeadlineFetchesNothing(): void
    {
        $this->page(self::HOME, self::BACKLINK);

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock - 1.0));
        self::assertSame(0, $this->lookups);
        self::assertSame([], $this->transfers);
    }

    public function testSafeGetFetchesNothingOnceTheDeadlineHasPassed(): void
    {
        $this->page(self::HOME, 'hello');

        self::assertNull(LinkChecker::safeGet(self::HOME, $this->clock));
        self::assertSame([], $this->transfers);
        self::assertSame('hello', LinkChecker::safeGet(self::HOME, $this->clock + 60.0));
    }

    public function testRunningOutOfTimeDuringTheCrawlIsOutOfTime(): void
    {
        $this->crawlSite(2.0);

        // The home page and the three usual pages take 2 seconds; the crawl
        // then fetches a page every 2 seconds and the deadline lands mid-way.
        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock + 10.0));
    }

    public function testTheCrawlsOwnLimitStillMeansMissing(): void
    {
        $this->crawlSite(2.0);
        $start = $this->clock;

        // Plenty of deadline left: the crawl stops at its own 18 seconds, which
        // means it looked as hard as it ever does and didn't find a backlink.
        self::assertSame('missing', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock + 60.0));
        self::assertLessThan(60.0, $this->clock - $start);
    }

    // -----------------------------------------------------------------------
    // A page the deadline cuts off partway
    // -----------------------------------------------------------------------

    public function testAPageThatStallsPartwayIsOutOfTimeNotMissing(): void
    {
        // The buttons would have come after the part that arrived.
        $this->stalling(self::HOME, '<p>Our affiliates:</p>');

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 5.0));
        self::assertSame([5000], array_column($this->transfers, 'timeout'));
    }

    public function testACrawlPageThatStallsPartwayIsOutOfTimeNotMissing(): void
    {
        $this->crawlSite(2.0);
        $this->stalling('https://fan.test/aff2.php', '<p>Our affiliates:</p>');

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock + 10.0));
    }

    public function testThePartOfAStalledPageThatArrivedStillCountsWhenItHasTheBacklink(): void
    {
        $this->stalling(self::HOME, '<p>Our affiliates:</p>' . self::BACKLINK);

        self::assertSame('found', LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 5.0));
    }

    public function testTheSameOnACrawlPage(): void
    {
        $this->crawlSite(2.0);
        $this->stalling('https://fan.test/aff2.php', '<p>Our affiliates:</p>' . self::BACKLINK);

        self::assertSame('found', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock + 10.0));
    }

    /**
     * Only a timeout the deadline set makes a fetch out of time. A page that
     * stalls for the usual full 10 seconds is the site being slow, deadline or
     * not, and the page wasn't read to the end, so it's unchecked, never missing.
     */
    public function testAStallThatUsesTheUsualTenSecondsIsUncheckedNotOutOfTime(): void
    {
        $this->stalling(self::HOME, '<p>Our affiliates:</p>');

        self::assertSame('unchecked', LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 60.0));
        self::assertSame('unchecked', LinkChecker::checkReciprocal(self::HOME, self::OWNER));
        self::assertSame([10000, 10000], array_column($this->transfers, 'timeout'));
    }

    // -----------------------------------------------------------------------
    // A page that stalls for the usual ten seconds, everywhere
    // -----------------------------------------------------------------------

    public function testSafeGetGivesNothingForAStalledPage(): void
    {
        $this->stalling(self::HOME, '<p>Our affiliates:</p>');
        $this->page('https://fan.test/whole.php', '<p>All of it.</p>');

        self::assertNull(LinkChecker::safeGet(self::HOME));
        self::assertSame('<p>All of it.</p>', LinkChecker::safeGet('https://fan.test/whole.php'));
    }

    public function testTheDeepSearchKeepsLookingPastAStalledHomePage(): void
    {
        $this->stalling(self::HOME, '<p>Welcome</p>');
        $this->page('https://fan.test/links/', self::BACKLINK);

        self::assertSame('found', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    public function testTheDeepSearchSaysUncheckedWhenTheHomePageStalledAndNothingElseHasIt(): void
    {
        $this->stalling(self::HOME, '<p>Welcome</p>');
        foreach (['fanlistings/', 'affiliates/', 'links/'] as $path) {
            $this->page(self::HOME . $path, '<p>Nothing here.</p>');
        }

        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    public function testTheDeepSearchSaysUncheckedWhenAUsualPageStalled(): void
    {
        $this->page(self::HOME, '<p>Welcome</p>');
        $this->stalling('https://fan.test/affiliates/', '<p>Our affiliates:</p>');

        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    public function testTheDeepSearchSaysUncheckedWhenACrawlPageStalled(): void
    {
        $this->crawlSite(0.5);
        $this->stalling('https://fan.test/aff2.php', '<p>Our affiliates:</p>');

        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    public function testWithNoStallTheDeepSearchStillSaysMissing(): void
    {
        $this->page(self::HOME, '<p>Welcome</p>');
        foreach (['fanlistings/', 'affiliates/', 'links/'] as $path) {
            $this->page(self::HOME . $path, '<p>Nothing here.</p>');
        }

        self::assertSame('missing', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
    }

    // -----------------------------------------------------------------------
    // Fractions of a millisecond
    // -----------------------------------------------------------------------

    public function testATimeoutRoundedDownToTheMillisecondIsStillOutOfTime(): void
    {
        // 250.75 ms left: the transfer gets 250 and stops there, a fraction of
        // a millisecond before the deadline. It was still the deadline's doing.
        $this->page(self::HOME, self::BACKLINK, 9.0);
        $deadline = $this->clock + 0.25075;

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocal(self::HOME, self::OWNER, $deadline));
        self::assertSame([250], array_column($this->transfers, 'timeout'));
        self::assertLessThan($deadline, $this->clock, 'the clock alone would not have shown it');
    }

    public function testHalfAMillisecondLeftIsOutOfTimeAndNothingIsFetched(): void
    {
        $this->page(self::HOME, self::BACKLINK);

        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 0.0005));
        self::assertSame(LinkChecker::OUT_OF_TIME, LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER, $this->clock + 0.0005));
        self::assertNull(LinkChecker::safeGet(self::HOME, $this->clock + 0.0005));
        self::assertSame([], $this->transfers);
    }

    // -----------------------------------------------------------------------
    // The address checks still run on what the fake lookup returns
    // -----------------------------------------------------------------------

    public function testAPrivateAddressFromTheLookupIsRefusedAndNothingIsFetched(): void
    {
        $this->page(self::HOME, self::BACKLINK);
        $this->resolvedIp = '10.0.0.5';

        self::assertSame('unchecked', LinkChecker::checkReciprocal(self::HOME, self::OWNER, $this->clock + 60.0));
        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep(self::HOME, self::OWNER));
        self::assertSame('dead', LinkChecker::check(self::HOME)['status']);
        self::assertNull(LinkChecker::safeGet(self::HOME));
        self::assertSame([], $this->transfers);
    }

    public function testALoopbackAddressFromTheLookupIsRefusedToo(): void
    {
        $this->page(self::HOME, self::BACKLINK);
        $this->resolvedIp = '127.0.0.1';

        self::assertSame('unchecked', LinkChecker::checkReciprocal(self::HOME, self::OWNER));
        self::assertSame([], $this->transfers);
    }

    // -----------------------------------------------------------------------
    // The fake site
    // -----------------------------------------------------------------------

    /** @return list<string> */
    private function resolve(): array
    {
        $this->lookups++;
        $this->clock += array_shift($this->lookupDelays) ?? 0.0;

        return [$this->resolvedIp];
    }

    /** @return array{int, string, ?string, bool} [code, body, Location, timed out] */
    private function transfer(string $url, int $timeoutMs): array
    {
        $this->transfers[] = ['url' => $url, 'timeout' => $timeoutMs];
        [$seconds, $code, $body, $location, $stalls] = $this->site[$url] ?? [0.5, 404, '', null, false];

        if ($stalls) {
            $this->clock += $timeoutMs / 1000;
            return [$code, $body, $location, true];
        }

        if ($seconds * 1000 > $timeoutMs) {
            $this->clock += $timeoutMs / 1000;
            return [0, '', null, true];
        }

        $this->clock += $seconds;

        return $code === 0 ? [0, '', null, false] : [$code, $body, $location, false];
    }

    private function page(string $url, string $body, float $seconds = 0.5): void
    {
        $this->site[$url] = [$seconds, 200, $body, null, false];
    }

    /** Sends a 200 and $partOfThePage at once, then never finishes. */
    private function stalling(string $url, string $partOfThePage): void
    {
        $this->site[$url] = [0.0, 200, $partOfThePage, null, true];
    }

    private function redirect(string $from, string $to, float $seconds): void
    {
        $this->site[$from] = [$seconds, 301, '', $to, false];
    }

    /** Never answers: the connection fails after $seconds, before any timeout. */
    private function down(string $url, float $seconds): void
    {
        $this->site[$url] = [$seconds, 0, '', null, false];
    }

    /**
     * Every fetch answers in 9 seconds, inside its 10. The home page and each
     * of the three usual pages redirect five times before answering, and
     * nowhere links back.
     */
    private function slowSite(): void
    {
        foreach ([self::HOME, 'https://fan.test/fanlistings/', 'https://fan.test/affiliates/', 'https://fan.test/links/'] as $start) {
            $url = $start;
            for ($hop = 1; $hop <= 5; $hop++) {
                $next = $start . 'hop' . $hop . '.php';
                $this->redirect($url, $next, 9.0);
                $url = $next;
            }
            $this->page($url, '<p>No buttons here.</p>', 9.0);
        }
    }

    /**
     * The home page and the three usual pages answer at once with no backlink.
     * The home page links to an affiliates page, which links to another, and
     * so on, each taking $seconds, and none of them links back.
     */
    private function crawlSite(float $seconds): void
    {
        $this->page(self::HOME, '<a href="/aff1.php">My affiliates</a>');
        foreach (['fanlistings/', 'affiliates/', 'links/'] as $path) {
            $this->page(self::HOME . $path, '<p>Nothing here.</p>');
        }
        for ($i = 1; $i <= 40; $i++) {
            $this->page(
                'https://fan.test/aff' . $i . '.php',
                '<a href="/aff' . ($i + 1) . '.php">More affiliates</a>',
                $seconds,
            );
        }
    }
}
