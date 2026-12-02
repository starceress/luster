<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\FetchResult;
use Luster\Core\GuardedFetch;
use Luster\Core\NetworkAddressGuard;
use Luster\Support\Deadline;
use PHPUnit\Framework\TestCase;

/**
 * GuardedFetch with a fake transfer, a fake DNS lookup and a fake clock. Every
 * check around them is the real one. LinkCheckerCurlTransferTest's sibling,
 * GuardedFetchCurlTransferTest, checks the real cURL transfer itself.
 */
final class GuardedFetchTest extends TestCase
{
    private const USER_AGENT = 'Mozilla/5.0 (compatible; LusterTest/1.0)';

    /** A public address the fake DNS gives every listed test host. */
    private const PUBLIC_IP = '93.184.215.14';

    private const HOSTS = ['feeds.test', 'www.feeds.test'];

    private float $now = 500.0;

    /** @var list<array<string, mixed>> Every request the fake transfer received. */
    private array $requests = [];

    /** @var list<string> Every host the fake DNS was asked about. */
    private array $lookups = [];

    /** @var array<string, list<string>> Host => what the fake DNS answers. Hosts not here get PUBLIC_IP. */
    private array $dns = [];

    /** Seconds each DNS lookup takes on the fake clock. */
    private float $lookupTakes = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        NetworkAddressGuard::useResolverForTests(function (string $host): array {
            $this->lookups[] = $host;
            $this->now += $this->lookupTakes;

            return $this->dns[$host] ?? [self::PUBLIC_IP];
        });
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    public function testFetchesAListedHostPinnedToTheCheckedAddress(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => '<rss></rss>']]);

        $result = $fetch->get('https://feeds.test/updates/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertTrue($result->ok());
        self::assertSame(200, $result->status);
        self::assertSame('<rss></rss>', $result->body);
        self::assertSame('https://feeds.test/updates/feed/', $result->finalUrl);
        self::assertSame('', $result->error());

        self::assertCount(1, $this->requests);
        self::assertSame('https://feeds.test/updates/feed/', $this->requests[0]['url']);
        self::assertSame('feeds.test:443:' . self::PUBLIC_IP, $this->requests[0]['resolve']);
        self::assertSame(5000, $this->requests[0]['max_bytes']);
        self::assertSame(self::USER_AGENT, $this->requests[0]['user_agent']);
        self::assertSame(10000, $this->requests[0]['timeout_ms']);
    }

    public function testTheHostIsComparedWithoutCase(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => 'ok']]);

        $result = $fetch->get('https://FEEDS.Test/feed/', 5000, ['Feeds.TEST'], $this->deadline(60));

        self::assertTrue($result->ok());
        self::assertSame('feeds.test:443:' . self::PUBLIC_IP, $this->requests[0]['resolve']);
    }

    public function testAHostThatIsNotListedIsRefusedWithoutALookup(): void
    {
        $fetch = $this->fetchWith([]);

        $result = $fetch->get('https://elsewhere.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::REFUSED, $result->reason);
        self::assertFalse($result->ok());
        self::assertSame('', $result->body);
        self::assertNotSame('', $result->error());
        self::assertSame([], $this->requests);
        self::assertSame([], $this->lookups);
    }

    public function testNothingButHttpAndHttpsIsFetched(): void
    {
        $fetch = $this->fetchWith([]);

        foreach (['ftp://feeds.test/feed/', 'file:///etc/passwd', 'gopher://feeds.test/', 'javascript:alert(1)', '//feeds.test/feed/', 'feeds.test/feed/'] as $url) {
            $result = $fetch->get($url, 5000, self::HOSTS, $this->deadline(60));
            self::assertSame(FetchResult::REFUSED, $result->reason, $url);
        }

        self::assertSame([], $this->requests);
    }

    public function testAnAddressWithAUserNameOrPasswordIsRefused(): void
    {
        $fetch = $this->fetchWith([]);

        self::assertSame(FetchResult::REFUSED, $fetch->get('https://me:secret@feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60))->reason);
        self::assertSame(FetchResult::REFUSED, $fetch->get('https://me@feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60))->reason);
        self::assertSame([], $this->requests);
    }

    public function testAListedHostOnAPrivateAddressIsRefused(): void
    {
        $this->dns['feeds.test'] = ['10.0.0.5'];
        $fetch = $this->fetchWith([]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::REFUSED, $result->reason);
        self::assertSame([], $this->requests);
    }

    public function testAListedLoopbackAddressIsStillRefused(): void
    {
        $fetch = $this->fetchWith([]);

        self::assertSame(FetchResult::REFUSED, $fetch->get('http://127.0.0.1/feed/', 5000, ['127.0.0.1'], $this->deadline(60))->reason);
        self::assertSame(FetchResult::REFUSED, $fetch->get('http://localhost/feed/', 5000, ['localhost'], $this->deadline(60))->reason);
        self::assertSame([], $this->requests);
    }

    public function testAHostWithNoAddressIsNoAnswer(): void
    {
        $this->dns['feeds.test'] = [];
        $fetch = $this->fetchWith([]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::NO_ANSWER, $result->reason);
        self::assertSame([], $this->requests);
    }

    public function testARedirectToAnotherListedHostIsFollowedAndPinnedAgain(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['HTTP/1.1 301 Moved Permanently', 'Location: https://www.feeds.test/updates/feed/'], 'body' => '<p>Moved</p>'],
            ['status' => 200, 'body' => '<rss>www</rss>'],
        ]);

        $result = $fetch->get('http://feeds.test/updates/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertTrue($result->ok());
        self::assertSame('<rss>www</rss>', $result->body);
        self::assertSame('https://www.feeds.test/updates/feed/', $result->finalUrl);
        self::assertCount(2, $this->requests);
        self::assertSame('feeds.test:80:' . self::PUBLIC_IP, $this->requests[0]['resolve']);
        self::assertSame('www.feeds.test:443:' . self::PUBLIC_IP, $this->requests[1]['resolve']);
        self::assertSame(['feeds.test', 'www.feeds.test'], $this->lookups);
    }

    public function testARelativeRedirectIsResolvedAgainstTheAddressThatSentIt(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 302, 'headers' => ['Location: /updates/feed/?paged=2']],
            ['status' => 200, 'body' => 'page two'],
        ]);

        $result = $fetch->get('https://feeds.test/updates/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertTrue($result->ok());
        self::assertSame('https://feeds.test/updates/feed/?paged=2', $this->requests[1]['url']);
    }

    public function testARedirectOffTheListedHostsIsRefused(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 302, 'headers' => ['Location: https://tracker.test/feed/']],
            ['status' => 200, 'body' => 'never read'],
        ]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::REDIRECT_REFUSED, $result->reason);
        self::assertSame('', $result->body);
        self::assertCount(1, $this->requests);
        self::assertSame(['feeds.test'], $this->lookups, 'the unlisted host was never looked up');
    }

    public function testARedirectToABadSchemeIsRefused(): void
    {
        foreach (['ftp://feeds.test/feed/', 'file:///etc/passwd', 'javascript:alert(1)', 'data:text/plain,hi'] as $location) {
            $this->requests = [];
            $fetch = $this->fetchWith([
                ['status' => 302, 'headers' => ['Location: ' . $location]],
                ['status' => 200, 'body' => 'never read'],
            ]);

            $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

            self::assertSame(FetchResult::REDIRECT_REFUSED, $result->reason, $location);
            self::assertCount(1, $this->requests, $location);
        }
    }

    public function testARedirectFromHttpsToHttpIsRefused(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['Location: http://feeds.test/feed/']],
            ['status' => 200, 'body' => 'never read'],
        ]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::REDIRECT_REFUSED, $result->reason);
        self::assertCount(1, $this->requests);
    }

    public function testARedirectToAListedHostOnAPrivateAddressIsRefused(): void
    {
        $this->dns['www.feeds.test'] = ['192.168.1.20'];
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['Location: https://www.feeds.test/feed/']],
            ['status' => 200, 'body' => 'never read'],
        ]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::REDIRECT_REFUSED, $result->reason);
        self::assertCount(1, $this->requests);
    }

    public function testARedirectWithNoLocationIsRefused(): void
    {
        $fetch = $this->fetchWith([['status' => 302, 'headers' => ['HTTP/1.1 302 Found'], 'body' => 'somewhere']]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::REDIRECT_REFUSED, $result->reason);
        self::assertSame(302, $result->status);
    }

    public function testAtMostThreeRedirectsAreFollowed(): void
    {
        $hop = ['status' => 302, 'headers' => ['Location: /feed/']];
        $fetch = $this->fetchWith([$hop, $hop, $hop, $hop, ['status' => 200, 'body' => 'never read']]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::TOO_MANY_REDIRECTS, $result->reason);
        self::assertCount(4, $this->requests, 'the first request and three redirects');
    }

    public function testThreeRedirectsAreStillFine(): void
    {
        $hop = ['status' => 307, 'headers' => ['Location: /feed/']];
        $fetch = $this->fetchWith([$hop, $hop, $hop, ['status' => 200, 'body' => 'arrived']]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertTrue($result->ok());
        self::assertSame('arrived', $result->body);
    }

    public function testA304IsAnAnswerNotARedirect(): void
    {
        $fetch = $this->fetchWith([['status' => 304, 'headers' => ['HTTP/1.1 304 Not Modified', 'ETag: "v7"']]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60), ['If-None-Match' => '"v7"']);

        self::assertTrue($result->ok());
        self::assertSame(304, $result->status);
        self::assertSame('', $result->body);
        self::assertSame('"v7"', $result->etag);
        self::assertCount(1, $this->requests);
    }

    public function testErrorStatusesAreAnswersToo(): void
    {
        $fetch = $this->fetchWith([['status' => 404, 'body' => 'Not here'], ['status' => 500, 'body' => 'Broken']]);

        $missing = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));
        $broken  = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertTrue($missing->ok());
        self::assertSame(404, $missing->status);
        self::assertSame('Not here', $missing->body);
        self::assertSame(500, $broken->status);
    }

    public function testABodyOverTheCapIsRefusedNotCut(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'too_big' => true, 'error' => 23]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::TOO_BIG, $result->reason);
        self::assertTrue($result->tooBig());
        self::assertSame('', $result->body);
        self::assertSame(200, $result->status);
    }

    public function testABodyOverTheCapIsRefusedEvenIfTheTransferMissedIt(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => str_repeat('x', 5001)]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::TOO_BIG, $result->reason);
        self::assertSame('', $result->body);
    }

    public function testATooBigRedirectBodyIsRefusedToo(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['Location: /feed/'], 'too_big' => true, 'error' => 23],
            ['status' => 200, 'body' => 'never read'],
        ]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::TOO_BIG, $result->reason);
        self::assertCount(1, $this->requests);
    }

    public function testHeadersAreSentAndTheValidatorsComeBack(): void
    {
        $fetch = $this->fetchWith([[
            'status'  => 200,
            'headers' => [
                'HTTP/1.1 200 OK',
                'Content-Type: application/rss+xml; charset=UTF-8',
                'ETag: W/"abc123"',
                'Last-Modified: Sat, 21 Nov 2026 10:02:00 GMT',
            ],
            'body'    => '<rss></rss>',
        ]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60), [
            'If-None-Match'     => 'W/"abc122"',
            'If-Modified-Since' => 'Fri, 20 Nov 2026 08:00:00 GMT',
        ]);

        self::assertSame([
            'If-None-Match: W/"abc122"',
            'If-Modified-Since: Fri, 20 Nov 2026 08:00:00 GMT',
        ], $this->requests[0]['headers']);
        self::assertSame('W/"abc123"', $result->etag);
        self::assertSame('Sat, 21 Nov 2026 10:02:00 GMT', $result->lastModified);
    }

    public function testOnlyTheLastAnswersHeadersCount(): void
    {
        $fetch = $this->fetchWith([[
            'status'  => 200,
            'headers' => ['HTTP/1.1 100 Continue', 'ETag: "interim"', '', 'HTTP/1.1 200 OK', 'Last-Modified: Sat, 21 Nov 2026 10:02:00 GMT'],
            'body'    => 'ok',
        ]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertNull($result->etag);
        self::assertSame('Sat, 21 Nov 2026 10:02:00 GMT', $result->lastModified);
    }

    public function testARedirectsValidatorsAreNotHandedBack(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['HTTP/1.1 301 Moved', 'ETag: "redirect"', 'Location: /feed/']],
            ['status' => 200, 'headers' => ['HTTP/1.1 200 OK'], 'body' => 'ok'],
        ]);

        $result = $fetch->get('https://feeds.test/old/', 5000, self::HOSTS, $this->deadline(60));

        self::assertNull($result->etag);
    }

    public function testAnOverlongValidatorIsIgnored(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'headers' => ['ETag: "' . str_repeat('a', 300) . '"'], 'body' => 'ok']]);

        self::assertNull($fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60))->etag);
    }

    public function testAHeaderValueWithALineBreakOrNothingInItIsNotSent(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => 'ok']]);

        $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60), [
            'If-None-Match'     => "\"a\"\r\nX-Injected: yes",
            'If-Modified-Since' => "Fri\0day",
            'Accept'            => '  ',
            'X-Kept'            => ' fine ',
        ]);

        self::assertSame(['X-Kept: fine'], $this->requests[0]['headers']);
    }

    public function testABadHeaderNameThrows(): void
    {
        $fetch = $this->fetchWith([]);

        foreach (["X-Bad\r\nName", "If-None-Match\n", "If-None-Match\r\n", 'If None', 'X:Y', ''] as $name) {
            try {
                $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60), [$name => 'v']);
                self::fail('no exception for ' . json_encode($name));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        self::assertSame([], $this->requests);
    }

    public function testACapUnderOneByteThrows(): void
    {
        $fetch = $this->fetchWith([]);

        $this->expectException(\InvalidArgumentException::class);
        $fetch->get('https://feeds.test/feed/', 0, self::HOSTS, $this->deadline(60));
    }

    public function testNothingStartsWithUnderTwoSecondsLeft(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => 'never read']]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(1.9));

        self::assertSame(FetchResult::OUT_OF_TIME, $result->reason);
        self::assertSame([], $this->requests);
        self::assertSame([], $this->lookups, 'no lookup is started either: it can\'t be cut short');
    }

    public function testTwoSecondsLeftIsEnoughToStart(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => 'ok']]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(2.0));

        self::assertTrue($result->ok());
        self::assertSame(2000, $this->requests[0]['timeout_ms']);
    }

    public function testEachRequestGetsTheSmallerOfTenSecondsAndWhatIsLeft(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => 'a'], ['status' => 200, 'body' => 'b']]);

        $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(6.5));
        $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(6500, $this->requests[0]['timeout_ms']);
        self::assertSame(10000, $this->requests[1]['timeout_ms']);
    }

    public function testARedirectIsRefusedWhenTooLittleTimeIsLeft(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['Location: /feed/'], 'takes' => 8.5],
            ['status' => 200, 'body' => 'never read'],
        ]);

        $result = $fetch->get('https://feeds.test/old/', 5000, self::HOSTS, $this->deadline(10));

        self::assertSame(FetchResult::OUT_OF_TIME, $result->reason);
        self::assertSame('', $result->body);
        self::assertCount(1, $this->requests);
        self::assertSame(['feeds.test'], $this->lookups, 'the redirect\'s lookup never started');
    }

    public function testARedirectGetsOnlyWhatIsLeftOfTheDeadline(): void
    {
        $fetch = $this->fetchWith([
            ['status' => 301, 'headers' => ['Location: /feed/'], 'takes' => 4.0],
            ['status' => 200, 'body' => 'ok'],
        ]);

        $result = $fetch->get('https://feeds.test/old/', 5000, self::HOSTS, $this->deadline(9));

        self::assertTrue($result->ok());
        self::assertSame(9000, $this->requests[0]['timeout_ms']);
        self::assertSame(5000, $this->requests[1]['timeout_ms']);
    }

    public function testTheDeadlineIsCheckedAgainAfterASlowLookup(): void
    {
        $this->lookupTakes = 3.5;
        $fetch = $this->fetchWith([['status' => 200, 'body' => 'never read']]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(5));

        self::assertSame(FetchResult::OUT_OF_TIME, $result->reason);
        self::assertSame(['feeds.test'], $this->lookups);
        self::assertSame([], $this->requests);
    }

    public function testASlowServerStoppedByTheDeadlineIsOutOfTime(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => '<rss><item>half', 'error' => 28, 'timed_out' => true]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(5));

        self::assertSame(FetchResult::OUT_OF_TIME, $result->reason);
        self::assertSame('', $result->body, 'what arrived before the deadline is never handed back');
        self::assertSame(5000, $this->requests[0]['timeout_ms']);
    }

    public function testASlowServerWithTimeToSpareTimedOut(): void
    {
        $fetch = $this->fetchWith([['status' => 0, 'error' => 28, 'timed_out' => true]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::TIMED_OUT, $result->reason);
    }

    public function testAFailedConnectionIsNoAnswer(): void
    {
        $fetch = $this->fetchWith([['status' => 0, 'error' => 7]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::NO_ANSWER, $result->reason);
        self::assertSame(0, $result->status);
    }

    public function testAnAnswerThatBreaksOffIsCutOff(): void
    {
        $fetch = $this->fetchWith([['status' => 200, 'body' => '<rss><item>', 'error' => 56]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::CUT_OFF, $result->reason);
        self::assertSame('', $result->body);
        self::assertSame(200, $result->status);
    }

    public function testNoCurlIsUnavailable(): void
    {
        $fetch = $this->fetchWith([['unavailable' => true]]);

        $result = $fetch->get('https://feeds.test/feed/', 5000, self::HOSTS, $this->deadline(60));

        self::assertSame(FetchResult::UNAVAILABLE, $result->reason);
        self::assertStringContainsString('cURL', $result->error());
    }

    public function testEveryFailureHasPlainWordsWithoutAnAddress(): void
    {
        foreach ([
            FetchResult::REFUSED, FetchResult::REDIRECT_REFUSED, FetchResult::TOO_MANY_REDIRECTS,
            FetchResult::TOO_BIG, FetchResult::NO_ANSWER, FetchResult::CUT_OFF, FetchResult::TIMED_OUT,
            FetchResult::OUT_OF_TIME, FetchResult::UNAVAILABLE,
        ] as $reason) {
            $message = FetchResult::failed($reason, 'https://feeds.test/feed/')->error();
            self::assertNotSame('', $message, $reason);
            self::assertStringNotContainsString('feeds.test', $message, $reason);
        }
    }

    public function testAnUnknownFailureThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FetchResult::failed('nonsense', 'https://feeds.test/');
    }

    private function deadline(float $seconds): Deadline
    {
        return new Deadline($seconds, fn(): float => $this->now);
    }

    /**
     * A GuardedFetch whose transfer answers with $responses in order and records
     * every request. A response's 'takes' moves the fake clock on by that many
     * seconds, as if the request had taken that long.
     *
     * @param list<array<string, mixed>> $responses
     */
    private function fetchWith(array $responses): GuardedFetch
    {
        return new GuardedFetch(self::USER_AGENT, function (array $request) use (&$responses): array {
            $this->requests[] = $request;
            $response = array_shift($responses);
            self::assertIsArray($response, 'more requests were made than the test expected');
            $this->now += (float) ($response['takes'] ?? 0.0);
            unset($response['takes']);

            return $response;
        });
    }
}
