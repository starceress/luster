<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What GuardedFetch got back: the answer of the last request it made, or why
 there's no answer. A body is only ever handed back whole; anything cut short
 (too big, a dropped connection, a timeout) comes back as a failure with no body.
*/

declare(strict_types=1);

namespace Luster\Core;

/**
 * The outcome of one GuardedFetch::get().
 *
 * ok() is true whenever a site answered with a status that isn't a redirect to
 * follow: 200, 304, 404 and 500 are all answers. What a status means is the
 * caller's business. Otherwise $reason says why there's no answer, and error()
 * says it in plain words for the admin pages.
 */
final class FetchResult
{
    /** An answer came back (any status that isn't a followed redirect). */
    public const OK = '';

    /** The first address can't be fetched: not http(s), not a listed host, or a private address. */
    public const REFUSED = 'refused';

    /** A redirect pointed somewhere that can't be fetched, had no Location, or went from https to http. */
    public const REDIRECT_REFUSED = 'redirect_refused';

    /** More redirects than GuardedFetch::MAX_REDIRECTS. */
    public const TOO_MANY_REDIRECTS = 'too_many_redirects';

    /** A body over the size cap. It's refused, never cut down to size. */
    public const TOO_BIG = 'too_big';

    /** Nothing came back: no connection, or the host's address couldn't be looked up. */
    public const NO_ANSWER = 'no_answer';

    /** An answer started but the connection failed before it was complete. */
    public const CUT_OFF = 'cut_off';

    /** The site took longer than a request is ever allowed (GuardedFetch::REQUEST_TIMEOUT_SECONDS). */
    public const TIMED_OUT = 'timed_out';

    /** The deadline came first: too little time to start a request, or it stopped one partway. */
    public const OUT_OF_TIME = 'out_of_time';

    /** This server's PHP can't make the request (no cURL). */
    public const UNAVAILABLE = 'unavailable';

    private const MESSAGES = [
        self::REFUSED            => 'That address isn\'t one Luster is allowed to fetch.',
        self::REDIRECT_REFUSED   => 'The site sent Luster on to an address it won\'t follow.',
        self::TOO_MANY_REDIRECTS => 'The site sent Luster on too many times.',
        self::TOO_BIG            => 'The site\'s answer was too big to read.',
        self::NO_ANSWER          => 'The site couldn\'t be reached.',
        self::CUT_OFF            => 'The site\'s answer was cut off partway.',
        self::TIMED_OUT          => 'The site took too long to answer.',
        self::OUT_OF_TIME        => 'There wasn\'t enough time left to finish reading the site.',
        self::UNAVAILABLE        => 'This server\'s PHP can\'t fetch pages (the cURL extension isn\'t available).',
    ];

    private function __construct(
        /** The HTTP status of the last answer; 0 when nothing came back. Kept on some failures (too big, cut off). */
        public readonly int $status,
        /** The whole body of a good answer; always '' on a failure. */
        public readonly string $body,
        /** The address the last request went to (after any redirects that were followed). */
        public readonly string $finalUrl,
        /** The answer's ETag as the site wrote it, or null. */
        public readonly ?string $etag,
        /** The answer's Last-Modified as the site wrote it, or null. */
        public readonly ?string $lastModified,
        /** One of the constants above; OK ('') for an answer. */
        public readonly string $reason,
    ) {}

    public static function answered(int $status, string $body, string $finalUrl, ?string $etag, ?string $lastModified): self
    {
        return new self($status, $body, $finalUrl, $etag, $lastModified, self::OK);
    }

    public static function failed(string $reason, string $finalUrl, int $status = 0): self
    {
        if (!isset(self::MESSAGES[$reason])) {
            throw new \InvalidArgumentException('Unknown fetch failure: ' . $reason);
        }

        return new self($status, '', $finalUrl, null, null, $reason);
    }

    public function ok(): bool
    {
        return $this->reason === self::OK;
    }

    public function tooBig(): bool
    {
        return $this->reason === self::TOO_BIG;
    }

    /** Why there's no answer, in plain words; '' for an answer. Never names an IP address. */
    public function error(): string
    {
        return self::MESSAGES[$this->reason] ?? '';
    }
}
