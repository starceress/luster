<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Fetches a page from a short list of known sites, safely and within a deadline.
 Built for reading the networks' update feeds (the Wishlist Watcher), and kept
 general so other fetches of known sites can use it later.
*/

declare(strict_types=1);

namespace Luster\Core;

use Luster\Support\Deadline;

/**
 * One GET, following at most MAX_REDIRECTS redirects itself, hop by hop.
 *
 * Every hop, the first request included, goes through the same checks:
 *  - http or https only, no user name or password in the address, and the host
 *    must be one of $allowedHosts (exact, case-insensitive: list "www." spellings
 *    separately). A redirect from https to http is refused, since it would throw
 *    away the TLS check.
 *  - NetworkAddressGuard looks the host up and refuses private and reserved
 *    addresses; the connection is then pinned to the addresses it approved
 *    (CURLOPT_RESOLVE), so a second lookup can't send it somewhere else.
 *  - TLS is verified, cURL may only speak http/https, and no proxy is used, not
 *    even one set in the server's environment (it would do its own lookup).
 *  - The body is capped at $maxBytes, counted after unpacking gzip. A body over the
 *    cap is refused outright, never cut down and handed back as if it were whole.
 *
 * The deadline. No request or redirect starts with less than MIN_SECONDS_TO_START
 * left, and each request may take the smaller of REQUEST_TIMEOUT_SECONDS and what's
 * left. The one wait that can't be shortened is the DNS lookup inside
 * NetworkAddressGuard (dns_get_record() has no timeout), so the deadline is checked
 * just before each lookup, and again after it, before the request starts.
 *
 * The user agent is set by whoever creates this, and must never identify the
 * install or its owner.
 *
 * Tests inject the transfer (one HTTP request, see curlTransfer()) and fake the DNS
 * lookup with NetworkAddressGuard::useResolverForTests(); every check around them
 * still runs for real.
 */
final class GuardedFetch
{
    public const MAX_REDIRECTS = 3;

    /** The longest any one request may take, deadline or not. */
    public const REQUEST_TIMEOUT_SECONDS = 10.0;

    /** No request or redirect starts with less time than this left on the deadline. */
    public const MIN_SECONDS_TO_START = 2.0;

    /** Redirect statuses that are followed. Any other 3xx (a 304, say) is an answer. */
    private const FOLLOWED_STATUSES = [301, 302, 303, 307, 308];

    /** ETag and Last-Modified values longer than this are ignored rather than handed on to be saved. */
    private const MAX_VALIDATOR_LENGTH = 256;

    /** @var callable(array{url: string, resolve: string, timeout_ms: int, max_bytes: int, user_agent: string, headers: list<string>}): array{status?: int, headers?: list<string>, body?: string, too_big?: bool, error?: int, timed_out?: bool, unavailable?: bool} */
    private $transfer;

    /**
     * @param string        $userAgent  Sent with every request. Nothing that identifies the install.
     * @param callable|null $transfer   One HTTP request (see curlTransfer()). Tests only.
     */
    public function __construct(
        private readonly string $userAgent,
        ?callable $transfer = null,
    ) {
        $this->transfer = $transfer ?? self::curlTransfer(...);
    }

    /**
     * Fetches $url. See the class comment for every check made on the way.
     *
     * @param int                   $maxBytes      The most body any one answer may have (unpacked).
     * @param list<string>          $allowedHosts  The only hosts any hop may go to.
     * @param Deadline              $deadline      Bounds the whole fetch, redirects included.
     * @param array<string, string> $headers       Request headers, name => value. A name that isn't
     *                                             a plain header name throws. A value holding a line
     *                                             break or NUL, or an empty one, isn't sent: values
     *                                             like a saved ETag come from a site's earlier answer.
     */
    public function get(string $url, int $maxBytes, array $allowedHosts, Deadline $deadline, array $headers = []): FetchResult
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('maxBytes must be at least 1.');
        }

        $headerLines = self::headerLines($headers);
        $allowed     = [];
        foreach ($allowedHosts as $host) {
            $allowed[] = NetworkAddressGuard::normalizeHost($host);
        }

        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            // The first address failing a check means it can't be fetched at all;
            // a later one failing means a redirect went somewhere it shouldn't.
            $refused = $hop === 0 ? FetchResult::REFUSED : FetchResult::REDIRECT_REFUSED;

            $target = self::target($current, $allowed);
            if ($target === null) {
                return FetchResult::failed($refused, $current);
            }

            if (!$deadline->allows(self::MIN_SECONDS_TO_START)) {
                return FetchResult::failed(FetchResult::OUT_OF_TIME, $current);
            }

            $guard = NetworkAddressGuard::validateAndResolve($target['host']);
            if ($guard['error'] !== null) {
                return FetchResult::failed($refused, $current);
            }
            if ($guard['ips'] === []) {
                return FetchResult::failed(FetchResult::NO_ANSWER, $current);
            }

            // The lookup above may have used up time, and there's no way to shorten it.
            $remaining = $deadline->remaining();
            if ($remaining < self::MIN_SECONDS_TO_START) {
                return FetchResult::failed(FetchResult::OUT_OF_TIME, $current);
            }

            // If the deadline is what limits this request, a timeout means the deadline
            // stopped it; otherwise the site was just slow.
            $limitedByDeadline = $remaining < self::REQUEST_TIMEOUT_SECONDS;
            $limitSeconds      = min(self::REQUEST_TIMEOUT_SECONDS, $remaining);

            $response = ($this->transfer)([
                'url'        => $current,
                'resolve'    => NetworkAddressGuard::buildCurlResolveEntry($target['host'], $target['port'], $guard['ips']),
                // Never 0: to cURL a timeout of 0 means "no timeout at all".
                'timeout_ms' => max(1, (int) floor($limitSeconds * 1000)),
                'max_bytes'  => $maxBytes,
                'user_agent' => $this->userAgent,
                'headers'    => $headerLines,
            ]);

            if (!empty($response['unavailable'])) {
                return FetchResult::failed(FetchResult::UNAVAILABLE, $current);
            }

            $status = (int) ($response['status'] ?? 0);
            $body   = (string) ($response['body'] ?? '');
            $error  = (int) ($response['error'] ?? 0);

            if (!empty($response['too_big']) || strlen($body) > $maxBytes) {
                return FetchResult::failed(FetchResult::TOO_BIG, $current, $status);
            }

            if ($error !== 0 || $status === 0) {
                if (!empty($response['timed_out'])) {
                    return FetchResult::failed(
                        $limitedByDeadline ? FetchResult::OUT_OF_TIME : FetchResult::TIMED_OUT,
                        $current,
                        $status,
                    );
                }

                return FetchResult::failed($status > 0 ? FetchResult::CUT_OFF : FetchResult::NO_ANSWER, $current, $status);
            }

            $answerHeaders = self::lastAnswerHeaders($response['headers'] ?? []);

            if (!in_array($status, self::FOLLOWED_STATUSES, true)) {
                return FetchResult::answered(
                    $status,
                    $body,
                    $current,
                    self::validator($answerHeaders['etag'] ?? null),
                    self::validator($answerHeaders['last-modified'] ?? null),
                );
            }

            // A redirect: its body is never kept. The next address goes through every
            // check above on the next hop.
            $location = $answerHeaders['location'] ?? null;
            $next     = $location !== null ? UrlNormalizer::resolveHttpLocation($current, $location) : null;
            if ($next === null) {
                return FetchResult::failed(FetchResult::REDIRECT_REFUSED, $current, $status);
            }
            if ($target['scheme'] === 'https' && strtolower((string) parse_url($next, PHP_URL_SCHEME)) !== 'https') {
                return FetchResult::failed(FetchResult::REDIRECT_REFUSED, $current, $status);
            }

            $current = $next;
        }

        return FetchResult::failed(FetchResult::TOO_MANY_REDIRECTS, $current);
    }

    /**
     * The scheme, host and port to connect to, or null when $url mustn't be fetched:
     * not http(s), a user name or password in it, no host, or a host not in $allowed.
     *
     * @param list<string> $allowed  Normalised hosts.
     * @return array{scheme: string, host: string, port: int}|null
     */
    private static function target(string $url, array $allowed): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = NetworkAddressGuard::normalizeHost((string) ($parts['host'] ?? ''));
        if ($host === '' || !in_array($host, $allowed, true)) {
            return null;
        }

        $port = (int) (($parts['port'] ?? null) ?: ($scheme === 'https' ? 443 : 80));

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    /**
     * The request headers as "Name: value" lines for cURL.
     *
     * @param array<string, string> $headers
     * @return list<string>
     */
    private static function headerLines(array $headers): array
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            // \z, not $: in PHP, $ also matches just before a final line break.
            if (!is_string($name) || preg_match('/^[A-Za-z0-9-]+\z/', $name) !== 1) {
                throw new \InvalidArgumentException('Not a header name: ' . $name);
            }
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Header ' . $name . ' needs a string value.');
            }

            // A line break would start a header of the site's choosing, and an empty
            // value tells cURL to drop one of its own headers. Either way, it isn't sent.
            $value = trim($value);
            if ($value === '' || preg_match('/[\r\n\0]/', $value) === 1) {
                continue;
            }

            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }

    /**
     * The headers of the last answer in $lines, by lower-case name (the last of
     * each name wins). A status line starts a new answer, so the headers of an
     * interim one (100 Continue) are dropped.
     *
     * @param mixed $lines  list<string> from the transfer.
     * @return array<string, string>
     */
    private static function lastAnswerHeaders(mixed $lines): array
    {
        $headers = [];
        if (!is_array($lines)) {
            return $headers;
        }

        foreach ($lines as $line) {
            $line = rtrim((string) $line, "\r\n");
            if (str_starts_with($line, 'HTTP/')) {
                $headers = [];
                continue;
            }

            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }

            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }

        return $headers;
    }

    /** An ETag or Last-Modified worth handing on, or null when it's missing, empty or too long. */
    private static function validator(?string $value): ?string
    {
        if ($value === null || $value === '' || strlen($value) > self::MAX_VALIDATOR_LENGTH) {
            return null;
        }

        return $value;
    }

    /**
     * One HTTP request, exactly as described: no redirects followed, the connection
     * pinned to the resolve entry, TLS verified, http/https only, the body capped
     * (gzip unpacked before it's counted, because cURL hands the write callback
     * unpacked data). A body over the cap stops the transfer and comes back as
     * too_big with no body.
     *
     * @param array{url: string, resolve: string, timeout_ms: int, max_bytes: int, user_agent: string, headers: list<string>} $request
     * @return array{status: int, headers: list<string>, body: string, too_big: bool, error: int, timed_out: bool, unavailable?: bool}
     */
    private static function curlTransfer(array $request): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'too_big' => false, 'error' => 0, 'timed_out' => false, 'unavailable' => true];
        }

        $ch = curl_init();
        if ($ch === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'too_big' => false, 'error' => 0, 'timed_out' => false, 'unavailable' => true];
        }

        $maxBytes  = $request['max_bytes'];
        $headers   = [];
        $bodyParts = [];
        $bodyLen   = 0;
        $tooBig    = false;

        curl_setopt_array($ch, [
            CURLOPT_URL               => $request['url'],
            CURLOPT_RETURNTRANSFER    => false,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_MAXREDIRS         => 0,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS   => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // No proxy, not even one from the server's environment (http_proxy and
            // friends): a proxy looks the host up itself, which would undo the pin.
            CURLOPT_PROXY             => '',
            // Timeouts under a second need this, or cURL ignores them on some systems.
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_CONNECTTIMEOUT_MS => $request['timeout_ms'],
            CURLOPT_TIMEOUT_MS        => $request['timeout_ms'],
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_RESOLVE           => [$request['resolve']],
            CURLOPT_USERAGENT         => $request['user_agent'],
            CURLOPT_HTTPHEADER        => $request['headers'],
            // '' = every encoding this cURL can unpack (gzip, deflate, ...).
            CURLOPT_ENCODING          => '',
            CURLOPT_HEADERFUNCTION    => static function ($ch, string $line) use (&$headers): int {
                $headers[] = rtrim($line, "\r\n");
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION     => static function ($ch, string $chunk) use (&$bodyParts, &$bodyLen, &$tooBig, $maxBytes): int {
                $len = strlen($chunk);
                if ($bodyLen + $len > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $bodyParts[] = $chunk;
                $bodyLen += $len;
                return $len;
            },
        ]);

        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_errno($ch);

        return [
            'status'    => $status,
            'headers'   => $headers,
            'body'      => $tooBig ? '' : implode('', $bodyParts),
            'too_big'   => $tooBig,
            'error'     => $error,
            'timed_out' => $error === CURLE_OPERATION_TIMEDOUT,
        ];
    }
}
