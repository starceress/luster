<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads TFL's and TAFL's update feeds a page at a time and stores what they say,
 carrying on next time from wherever the last run had to stop.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

use Luster\Core\FetchResult;
use Luster\Core\GuardedFetch;
use Luster\Support\Deadline;

/**
 * One run of reading both networks' feeds.
 *
 * Page 1 of a feed is asked for when the caller says so (once per check interval),
 * with If-None-Match / If-Modified-Since when the site gave those before under this
 * reader's version, so an unchanged feed costs a 304. Older pages are read through
 * cursors kept in each network's state, at most one of each kind, worked in this
 * order:
 *  1. catch-up: page 1 had no post already stored (more than a page of news since
 *     the last read): from page 2 back to the newest post stored before;
 *  2. look-back: the look-back (30 days, say) hasn't been read in full, or was
 *     raised: from where the earlier read stopped back to now minus the look-back;
 *  3. weekly refresh: page 2 back through the look-back again, so edits to posts
 *     that have left page 1 are found (WordPress's page-1 validators can't show them).
 * Every page read moves its cursor on, and its progress is saved after the run, so
 * a deadline or a 304 next time loses nothing. A cursor is done when a page's
 * oldest post is older than what it has to reach, when the feed has no more pages
 * (404), or after MAX_CURSOR_PAGES pages.
 *
 * A new UpdatePostReader::VERSION owes page 1 one request without validators (so it
 * can't answer 304 and keep the old reading) and restarts the refresh from page 2;
 * both are saved until done.
 *
 * The networks take turns page by page, and the one that went second this run goes
 * first next time, so a slow network can use up one run but not two in a row.
 *
 * Before storing each page the run asks $stillHeld(): a run that has lost its lock
 * stops at once and writes nothing more, its state included. A network whose page
 * fails (no answer, a bad status, a cut-off or unreadable feed) keeps everything it
 * had; its cursors wait for the next run. The deadline stopping a request isn't a
 * failure: the run just ends there.
 */
final class UpdateFeeds
{
    public const FEEDS = [
        'tfl'  => [
            'url'   => 'https://thefanlistings.org/updates/feed/',
            'hosts' => ['thefanlistings.org', 'www.thefanlistings.org'],
        ],
        'tafl' => [
            'url'   => 'https://www.animefanlistings.com/updates/feed/',
            'hosts' => ['animefanlistings.com', 'www.animefanlistings.com'],
        ],
    ];

    /** Nothing that identifies the install or its owner. */
    public const USER_AGENT = 'Mozilla/5.0 (compatible; LusterWishlistWatcher/1.0)';

    /** A feed page is about 20 KB; anything near this is not one. */
    public const MAX_FEED_BYTES = 1048576;

    public const MAX_CURSOR_PAGES = 12;

    public const REFRESH_EVERY_SECONDS = 7 * 86400;

    /** Unrecognised headings kept per network, newest first. */
    public const UNRECOGNISED_KEPT = 20;

    /** The most the list of unrecognised headings may take up in the saved state, as JSON. */
    public const UNRECOGNISED_BYTES = 16384;

    /** Which network goes first next run. */
    public const TURN_KEY = 'network_updates_turn';

    private const CURSOR_ORDER = ['catchup', 'lookback', 'refresh'];

    public function __construct(
        private readonly NetworkUpdatesRepo $repo,
        private readonly GuardedFetch $fetch,
    ) {}

    /**
     * @param bool            $askPageOne     Ask for page 1 this run (the caller allows it once per interval).
     * @param int             $lookbackDays   How far back to read.
     * @param int             $maxOlderPages  The most older pages (cursor pages) this run may read.
     * @param callable(): bool $stillHeld     Whether the run still holds its lock.
     */
    public function run(bool $askPageOne, int $lookbackDays, int $maxOlderPages, Deadline $deadline, callable $stillHeld, int $now): FeedsRun
    {
        $states = [];
        foreach (array_keys(self::FEEDS) as $network) {
            $states[$network] = $this->prepare($this->repo->readState($network), $lookbackDays, $now);
        }

        $order = array_keys(self::FEEDS);
        if ($this->repo->readSetting(self::TURN_KEY) === $order[1]) {
            $order = array_reverse($order);
        }

        $status     = array_fill_keys($order, FeedsRun::NOTHING_DUE);
        $page1Done  = array_fill_keys($order, false);
        $stopped    = array_fill_keys($order, false);
        $stored     = [];
        $requests   = 0;
        $olderPages = 0;
        $outcome    = FeedsRun::DONE;

        while (true) {
            $anyStep = false;

            foreach ($order as $network) {
                if ($stopped[$network]) {
                    continue;
                }

                $step = $this->nextStep($states[$network], $page1Done[$network], $askPageOne);
                if ($step === null) {
                    $stopped[$network] = true;
                    continue;
                }
                if ($step !== 'page1' && $olderPages >= $maxOlderPages) {
                    $stopped[$network] = true;
                    if ($status[$network] === FeedsRun::NOTHING_DUE) {
                        $status[$network] = FeedsRun::NOT_REACHED;
                    }
                    continue;
                }

                $anyStep = true;
                $requests++;
                $result = $step === 'page1'
                    ? $this->readPageOne($network, $states[$network], $deadline, $stillHeld, $now, $lookbackDays, $stored)
                    : $this->readCursorPage($network, $step, $states[$network], $deadline, $stillHeld, $now, $lookbackDays, $stored);

                if ($step === 'page1') {
                    $page1Done[$network] = true;
                } else {
                    $olderPages++;
                }

                if ($result === FeedsRun::LOCK_LOST) {
                    return new FeedsRun(FeedsRun::LOCK_LOST, $this->notReached($status), $stored, false, $requests);
                }
                if ($result === FeedsRun::OUT_OF_TIME) {
                    $outcome = FeedsRun::OUT_OF_TIME;
                    if ($status[$network] === FeedsRun::NOTHING_DUE) {
                        $status[$network] = FeedsRun::NOT_REACHED;
                    }
                    break 2;
                }
                if ($result === FeedsRun::FAILED) {
                    $status[$network]  = FeedsRun::FAILED;
                    $stopped[$network] = true;
                    continue;
                }
                if ($status[$network] !== FeedsRun::FAILED) {
                    $status[$network] = FeedsRun::READ;
                }
            }

            if (!$anyStep) {
                break;
            }
        }

        if ($outcome === FeedsRun::OUT_OF_TIME) {
            // Networks whose due work never got a turn.
            foreach ($order as $network) {
                if ($status[$network] === FeedsRun::NOTHING_DUE && $this->nextStep($states[$network], $page1Done[$network], $askPageOne) !== null) {
                    $status[$network] = FeedsRun::NOT_REACHED;
                }
            }
        }

        if (!$stillHeld()) {
            return new FeedsRun(FeedsRun::LOCK_LOST, $this->notReached($status), $stored, false, $requests);
        }

        $catchingUp = false;
        foreach ($order as $network) {
            $this->repo->saveState($network, $states[$network]);
            foreach (self::CURSOR_ORDER as $kind) {
                $catchingUp = $catchingUp || $states[$network]['cursors'][$kind] !== null;
            }
        }
        $this->repo->saveSetting(self::TURN_KEY, $order[1]);

        return new FeedsRun($outcome, $status, $stored, $catchingUp, $requests);
    }

    // -----------------------------------------------------------------------
    // State
    // -----------------------------------------------------------------------

    /**
     * A network's saved state with every field there, upgraded for a new reader
     * version, and with any cursor that's now due opened.
     *
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function prepare(array $saved, int $lookbackDays, int $now): array
    {
        $state = [
            'ok_at'              => self::intOrNull($saved['ok_at'] ?? null),
            'failed_at'          => self::intOrNull($saved['failed_at'] ?? null),
            'error'              => (string) ($saved['error'] ?? ''),
            'cut_off'            => (bool) ($saved['cut_off'] ?? false),
            'etag'               => self::stringOrNull($saved['etag'] ?? null),
            'last_modified'      => self::stringOrNull($saved['last_modified'] ?? null),
            'validators_version' => (int) ($saved['validators_version'] ?? 0),
            'read_version'       => (int) ($saved['read_version'] ?? 0),
            'page1_owed'         => (bool) ($saved['page1_owed'] ?? false),
            'upgrading'          => (bool) ($saved['upgrading'] ?? false),
            'cursors'            => [
                'catchup'  => self::cursorOrNull($saved['cursors']['catchup'] ?? null),
                'lookback' => self::cursorOrNull($saved['cursors']['lookback'] ?? null),
                'refresh'  => self::cursorOrNull($saved['cursors']['refresh'] ?? null),
            ],
            'lookback_page'      => max(2, (int) ($saved['lookback_page'] ?? 2)),
            'lookback_days_done' => (int) ($saved['lookback_days_done'] ?? 0),
            'lookback_reached'   => self::intOrNull($saved['lookback_reached'] ?? null),
            'refresh_at'         => self::intOrNull($saved['refresh_at'] ?? null),
            'unrecognised'       => is_array($saved['unrecognised'] ?? null) ? array_values($saved['unrecognised']) : [],
        ];

        $hasRead = $state['ok_at'] !== null;

        // A Luster update with new reading rules: page 1 once without validators, and
        // the refresh started again from page 2 (one part-way through read under the old rules).
        if ($hasRead && $state['read_version'] !== UpdatePostReader::VERSION) {
            $state['page1_owed']         = true;
            $state['upgrading']          = true;
            $state['cursors']['refresh'] = self::newCursor(2, $now - $lookbackDays * 86400);
            $state['refresh_at']         = $now;
        }
        $state['read_version'] = UpdatePostReader::VERSION;

        if ($hasRead && $state['cursors']['lookback'] === null && $state['lookback_days_done'] < $lookbackDays) {
            $state['cursors']['lookback'] = self::newCursor($state['lookback_page'], $now - $lookbackDays * 86400, $lookbackDays);
        }

        // The look-back was raised while its cursor was still reading: it now reads
        // that far, and only that counts as done when it finishes. (Lowered, it just
        // carries on to where it was going.)
        $lookback = $state['cursors']['lookback'];
        if ($lookback !== null && $lookbackDays > $lookback['days']) {
            $state['cursors']['lookback']['reach'] = $now - $lookbackDays * 86400;
            $state['cursors']['lookback']['days']  = $lookbackDays;
        }

        if ($hasRead && $state['cursors']['refresh'] === null
            && ($state['refresh_at'] === null || $state['refresh_at'] <= $now - self::REFRESH_EVERY_SECONDS)) {
            $state['cursors']['refresh'] = self::newCursor(2, $now - $lookbackDays * 86400);
            $state['refresh_at']         = $now;
        }

        return $state;
    }

    /** @param array<string, mixed> $state */
    private function nextStep(array $state, bool $page1Done, bool $askPageOne): ?string
    {
        if (!$page1Done && ($askPageOne || $state['page1_owed'] || $state['ok_at'] === null)) {
            return 'page1';
        }
        foreach (self::CURSOR_ORDER as $kind) {
            if ($state['cursors'][$kind] !== null) {
                return $kind;
            }
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // Reading pages
    // -----------------------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     * @param list<StoredPost>     $stored
     */
    private function readPageOne(string $network, array &$state, Deadline $deadline, callable $stillHeld, int $now, int $lookbackDays, array &$stored): string
    {
        $headers = [];
        if (!$state['page1_owed'] && $state['validators_version'] === UpdatePostReader::VERSION) {
            if ($state['etag'] !== null) {
                $headers['If-None-Match'] = $state['etag'];
            }
            if ($state['last_modified'] !== null) {
                $headers['If-Modified-Since'] = $state['last_modified'];
            }
        }

        $answer = $this->fetch->get(self::FEEDS[$network]['url'], self::MAX_FEED_BYTES, self::FEEDS[$network]['hosts'], $deadline, $headers);
        if ($answer->reason === FetchResult::OUT_OF_TIME) {
            return FeedsRun::OUT_OF_TIME;
        }

        if ($answer->ok() && $answer->status === 304 && $headers !== []) {
            $this->succeeded($state, $now);
            return FeedsRun::READ;
        }

        $page = $this->pageFrom($network, $answer, $state, $now);
        if ($page === null) {
            return FeedsRun::FAILED;
        }

        if (!$stillHeld()) {
            return FeedsRun::LOCK_LOST;
        }

        $firstRead    = $state['ok_at'] === null;
        $newestBefore = $this->repo->newestPublished($network);
        $anyKnown     = false;
        foreach ($page->posts as $post) {
            $anyKnown = $anyKnown || $this->repo->storedPost($network, $post->postId) !== null;
            $stored[] = $this->store($post, $state, $now);
        }

        $state['etag']               = $answer->etag;
        $state['last_modified']      = $answer->lastModified;
        $state['validators_version'] = UpdatePostReader::VERSION;
        $state['page1_owed']         = false;
        $this->finishUpgradeIfDone($state);

        if ($newestBefore !== null && !$anyKnown && $page->posts !== [] && $state['cursors']['catchup'] === null) {
            $state['cursors']['catchup'] = self::newCursor(2, $newestBefore);
        }

        if ($firstRead) {
            $oldest                    = $page->oldestPublishedAt();
            $state['lookback_reached'] = $oldest;
            $state['refresh_at']       = $now;
            if ($oldest !== null && $oldest < $now - $lookbackDays * 86400) {
                // Page 1 already reaches further back than the look-back.
                $state['lookback_days_done'] = $lookbackDays;
            } elseif ($state['lookback_days_done'] < $lookbackDays) {
                $state['cursors']['lookback'] = self::newCursor(2, $now - $lookbackDays * 86400, $lookbackDays);
            }
        }

        $this->succeeded($state, $now);

        return FeedsRun::READ;
    }

    /**
     * @param array<string, mixed> $state
     * @param list<StoredPost>     $stored
     */
    private function readCursorPage(string $network, string $kind, array &$state, Deadline $deadline, callable $stillHeld, int $now, int $lookbackDays, array &$stored): string
    {
        $cursor = $state['cursors'][$kind];
        $url    = self::FEEDS[$network]['url'] . '?paged=' . $cursor['page'];

        $answer = $this->fetch->get($url, self::MAX_FEED_BYTES, self::FEEDS[$network]['hosts'], $deadline);
        if ($answer->reason === FetchResult::OUT_OF_TIME) {
            return FeedsRun::OUT_OF_TIME;
        }

        // WordPress answers 404 past the last page: nothing older to read.
        if ($answer->ok() && $answer->status === 404) {
            $this->finishCursor($state, $kind);
            $this->succeeded($state, $now);
            return FeedsRun::READ;
        }

        $page = $this->pageFrom($network, $answer, $state, $now);
        if ($page === null) {
            return FeedsRun::FAILED;
        }

        if (!$stillHeld()) {
            return FeedsRun::LOCK_LOST;
        }

        foreach ($page->posts as $post) {
            $stored[] = $this->store($post, $state, $now);
        }

        $cursor['page']++;
        $cursor['pages']++;
        $oldest = $page->oldestPublishedAt();

        if ($kind === 'lookback') {
            $state['lookback_page'] = $cursor['page'];
            if ($oldest !== null && ($state['lookback_reached'] === null || $oldest < $state['lookback_reached'])) {
                $state['lookback_reached'] = $oldest;
            }
        }

        if ($oldest === null || $oldest < $cursor['reach'] || $cursor['pages'] >= self::MAX_CURSOR_PAGES) {
            $this->finishCursor($state, $kind);
        } else {
            $state['cursors'][$kind] = $cursor;
        }

        $this->succeeded($state, $now);

        return FeedsRun::READ;
    }

    /**
     * The page read from a good answer, or null after recording why it can't be read.
     *
     * @param array<string, mixed> $state
     */
    private function pageFrom(string $network, FetchResult $answer, array &$state, int $now): ?FeedPage
    {
        if (!$answer->ok()) {
            $this->failed($state, $now, $answer->error(), false);
            return null;
        }
        if ($answer->status !== 200) {
            $this->failed($state, $now, 'The update feed answered with status ' . $answer->status . '.', false);
            return null;
        }

        $page = FeedReader::parse($network, $answer->body);
        if (!$page->ok()) {
            $this->failed($state, $now, $page->error(), $page->problem === FeedPage::CUT_OFF);
            return null;
        }

        return $page;
    }

    /** @param array<string, mixed> $state */
    private function store(UpdatePost $post, array &$state, int $now): StoredPost
    {
        // Read already, and nothing that changes how it reads has changed: no need to read it again.
        $known = $this->repo->storedPost($post->network, $post->postId);
        if ($known !== null && $known['read_hash'] === UpdatePostReader::readHash($post)) {
            return $this->repo->touchPost($known['id'], $now);
        }

        $reading = UpdatePostReader::read($post);
        $this->noteUnrecognised($state, $post, $reading);

        return $this->repo->storePost($post, $reading, $now);
    }

    /**
     * Keeps the headings Luster didn't recognise, newest posts first, replacing
     * whatever an earlier reading of the same post left.
     *
     * @param array<string, mixed> $state
     */
    private function noteUnrecognised(array &$state, UpdatePost $post, PostReading $reading): void
    {
        $kept = array_values(array_filter(
            $state['unrecognised'],
            static fn($entry): bool => is_array($entry) && (int) ($entry['post_id'] ?? 0) !== $post->postId,
        ));

        foreach ($reading->unrecognised as $heading) {
            $kept[] = [
                'post_id'      => $post->postId,
                'title'        => self::cut($post->title, 200),
                'url'          => self::cut($post->url, 500),
                'published_at' => $post->publishedAt,
                'heading'      => self::cut($heading, 200),
            ];
        }

        usort($kept, static fn(array $a, array $b): int => ((int) $b['published_at']) <=> ((int) $a['published_at']));
        $kept = array_slice($kept, 0, self::UNRECOGNISED_KEPT);

        // The whole state is one setting (a TEXT column, 64 KB): the list keeps to its
        // own share of that, dropping the oldest entries first.
        while ($kept !== [] && strlen((string) json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) > self::UNRECOGNISED_BYTES) {
            array_pop($kept);
        }

        $state['unrecognised'] = $kept;
    }

    private static function cut(string $text, int $length): string
    {
        return mb_strlen($text, 'UTF-8') > $length ? mb_substr($text, 0, $length, 'UTF-8') . '...' : $text;
    }

    /**
     * A look-back cursor that finishes has read as far back as it was asked to (its
     * own `days`), or gave up at MAX_CURSOR_PAGES or the end of the feed, which
     * `lookback_reached` shows.
     *
     * @param array<string, mixed> $state
     */
    private function finishCursor(array &$state, string $kind): void
    {
        if ($kind === 'lookback' && $state['cursors']['lookback'] !== null) {
            $state['lookback_days_done'] = max($state['lookback_days_done'], $state['cursors']['lookback']['days']);
        }
        $state['cursors'][$kind] = null;
        $this->finishUpgradeIfDone($state);
    }

    /** @param array<string, mixed> $state */
    private function finishUpgradeIfDone(array &$state): void
    {
        if ($state['upgrading'] && !$state['page1_owed'] && $state['cursors']['refresh'] === null) {
            $state['upgrading'] = false;
        }
    }

    /** @param array<string, mixed> $state */
    private function succeeded(array &$state, int $now): void
    {
        $state['ok_at']   = $now;
        $state['error']   = '';
        $state['cut_off'] = false;
    }

    /** @param array<string, mixed> $state */
    private function failed(array &$state, int $now, string $error, bool $cutOff): void
    {
        $state['failed_at'] = $now;
        $state['error']     = $error;
        $state['cut_off']   = $cutOff;
    }

    /**
     * @param array<string, string> $status
     * @return array<string, string>
     */
    private function notReached(array $status): array
    {
        return array_map(
            static fn(string $s): string => $s === FeedsRun::NOTHING_DUE ? FeedsRun::NOT_REACHED : $s,
            $status,
        );
    }

    /**
     * $days is the look-back a look-back cursor reads for (0 for the others).
     *
     * @return array{page: int, reach: int, pages: int, days: int}
     */
    private static function newCursor(int $page, int $reach, int $days = 0): array
    {
        return ['page' => $page, 'reach' => $reach, 'pages' => 0, 'days' => $days];
    }

    /** @return array{page: int, reach: int, pages: int, days: int}|null */
    private static function cursorOrNull(mixed $value): ?array
    {
        if (!is_array($value) || !isset($value['page'], $value['reach'])) {
            return null;
        }

        return [
            'page'  => max(2, (int) $value['page']),
            'reach' => (int) $value['reach'],
            'pages' => max(0, (int) ($value['pages'] ?? 0)),
            'days'  => max(0, (int) ($value['days'] ?? 0)),
        ];
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
