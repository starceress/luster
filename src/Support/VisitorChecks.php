<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Lets the people visiting the owner's site start the owner's own emails (the
 overdue reminder, the pending digest, the update notice), so they go out even
 when nobody signs in. When one is due, an embed adds a small script; once the
 visitor's page has loaded, the script asks public/cron/visit.php to run the
 checks. Nothing is added when nothing is due.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\View;

/**
 * The visitor's way of starting ScheduledChecks.
 *
 * Two halves:
 *
 *   tag()          an embed asks for it as it prints its HTML: the script tag when
 *                  something is due, '' otherwise. One settings read, once a request.
 *   answerVisit()  public/cron/visit.php: answers with a 1x1 image straight away,
 *                  lets the visitor's browser go, then runs the checks with a
 *                  10-second budget for starting jobs and one email at most.
 *
 * "Due" means scheduled_checks_next_due (ScheduledChecks::saveNextDue()) holds a time
 * that has come, or isn't there yet: an install updated from before these checks
 * has no row until its first run writes one. The switch in Settings > Notifications
 * (SWITCH) turns all of it off. Neither half ever starts or reads a session: the
 * image request can carry the visitor's cookies, and nothing here depends on who
 * is asking.
 */
final class VisitorChecks
{
    /** Settings > Notifications: '1' or no row = visitors start the checks. */
    public const SWITCH = 'scheduled_visitor_trigger';

    /** How long a visitor's request may spend starting jobs (ScheduledChecks::run()). */
    public const BUDGET_SECONDS = 10.0;

    /** A transparent 1x1 GIF, what the image request gets back. */
    private const GIF_BASE64 = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /** Whether this request has already had its answer from tag(). */
    private static bool $tagDecided = false;

    /** Above 0 while withoutTag() runs: tag() answers '' and leaves the page's one tag for later. */
    private static int $holding = 0;

    /** @var \Closure(): int the time now, as a Unix timestamp */
    private readonly \Closure $now;

    /** @param \Closure(): int|null $now defaults to time() */
    public function __construct(private readonly Database $db, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn(): int => time();
    }

    // -----------------------------------------------------------------------
    // The page's half
    // -----------------------------------------------------------------------

    /**
     * The script tag for an embed to add to its HTML, or ''.
     *
     * '' unless this is a plain page view (a GET, not a redirect, not one of the
     * admin's previews) and something is due. Only the first embed on a page asks
     * the database: a page with several embeds gets one tag, and one settings read.
     * A failed read means '', never an error on the owner's page.
     */
    public static function tag(Application $app): string
    {
        return self::tagFor($app->getDatabase(), $app->getBaseUrl());
    }

    /** tag() without the Application, for the tests. */
    public static function tagFor(Database $db, string $baseUrl, ?\Closure $now = null): string
    {
        if (self::$holding > 0 || self::$tagDecided || !self::isPageView()) {
            return '';
        }
        self::$tagDecided = true;

        try {
            $due = (new self($db, $now))->due();
        } catch (\Throwable) {
            return '';
        }

        return $due ? self::scriptTag($baseUrl) : '';
    }

    /**
     * Runs $draw with tag() answering '' and without using up the page's one tag,
     * for HTML that's thrown away rather than printed: the compatibility bridge
     * draws the collective stats embed only for its counts
     * (CompatBridge::drawForValues()). An embed drawn later on the same page
     * still gets the tag.
     *
     * @template T
     * @param \Closure(): T $draw
     * @return T
     */
    public static function withoutTag(\Closure $draw): mixed
    {
        self::$holding++;
        try {
            return $draw();
        } finally {
            self::$holding--;
        }
    }

    /**
     * Whether this request is someone looking at a page: a GET that isn't being
     * sent somewhere else, and isn't the admin's Embed Codes preview or Compat Test
     * (FormGuard::previewing()). A form being sent (POST) is never a page view.
     */
    private static function isPageView(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || FormGuard::previewing()) {
            return false;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * The tag itself. The script reads data-url, waits for the page's load event,
     * then asks for that URL as an image. ?v= is the script's own date, so an updated
     * script isn't held back by the week browsers keep scripts for.
     */
    private static function scriptTag(string $baseUrl): string
    {
        $base   = rtrim($baseUrl, '/');
        $script = rtrim(str_replace('\\', '/', LUSTER_BASE), '/') . '/public/assets/js/luster-checks.js';
        $src    = $base . '/assets/js/luster-checks.js' . (is_file($script) ? '?v=' . (string) filemtime($script) : '');

        return '<script src="' . View::e($src) . '" data-url="' . View::e($base . '/cron/visit.php') . '" async></script>';
    }

    // -----------------------------------------------------------------------
    // public/cron/visit.php's half
    // -----------------------------------------------------------------------

    /** What public/cron/visit.php runs, wired to this install. */
    public static function handleVisit(Application $app): void
    {
        (new self($app->getDatabase()))->answerVisit(
            (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            send: static function (int $status, array $headers, string $body): void {
                // Nothing is printed before this in visit.php; the check is for when
                // something already has been (a PHP notice, the tests).
                if (!headers_sent()) {
                    http_response_code($status);
                    foreach ($headers as $name => $value) {
                        header($name . ': ' . $value);
                    }
                }
                echo $body;
            },
            finish: static function (): void {
                self::finishResponse();
            },
            run: static function () use ($app): void {
                $app->runScheduledNotifications(ScheduledChecks::VISITOR, self::BUDGET_SECONDS);
            },
        );
    }

    /**
     * Answers an image request: the 1x1 GIF first, whatever happens next. Then, only
     * when something is due and the switch is on, lets the visitor's browser go
     * ($finish) and runs the checks ($run). Nothing due: the one settings read, and
     * nothing else, so asking for this URL directly is harmless. Anything but a GET
     * gets a 405 and no checks.
     *
     * @param \Closure(int, array<string, string>, string): void $send   status, headers, body
     * @param \Closure(): void                                   $finish ends the response, where the server can
     * @param \Closure(): void                                   $run    runs the checks
     */
    public function answerVisit(string $method, \Closure $send, \Closure $finish, \Closure $run): void
    {
        if ($method !== 'GET') {
            $send(405, ['Allow' => 'GET', 'Cache-Control' => 'no-store'], '');
            return;
        }

        $gif = (string) base64_decode(self::GIF_BASE64, true);
        $send(200, [
            'Content-Type'   => 'image/gif',
            'Content-Length' => (string) strlen($gif),
            'Cache-Control'  => 'no-store, max-age=0',
            'X-Robots-Tag'   => 'noindex, nofollow',
        ], $gif);

        try {
            $due = $this->due();
        } catch (\Throwable) {
            // The database can't be read: nothing is ever due on a guess.
            return;
        }
        if (!$due) {
            return;
        }

        $finish();
        // The browser may close the request now; the checks still finish.
        ignore_user_abort(true);
        $run();
    }

    /**
     * Ends the response on servers that can (PHP-FPM, LiteSpeed), so the image
     * request is done before the checks start. Elsewhere it stays open while they
     * run, which is fine: the visitor's page has already loaded.
     */
    private static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    // -----------------------------------------------------------------------
    // Due or not
    // -----------------------------------------------------------------------

    /**
     * Whether a visitor should start the checks now: the switch is on (no row, NULL
     * and '1' all mean on), and the saved next-due time has come. No saved time, or
     * one that can't be read, counts as due: the run writes it. A time of 0 means
     * every email is switched off. One query. Throws when it can't read.
     */
    public function due(): bool
    {
        $stmt = $this->db->prepare('SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key IN (?, ?)');
        $stmt->execute([self::SWITCH, 'scheduled_checks_next_due']);

        $found = [];
        foreach ($stmt->fetchAll() as $row) {
            $found[(string) $row['setting_key']] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
        }

        $switch = $found[self::SWITCH] ?? null;
        if ($switch !== null && $switch !== '1') {
            return false;
        }
        if (!array_key_exists('scheduled_checks_next_due', $found)) {
            return true;
        }

        [$time] = ScheduledChecks::readNextDue($found['scheduled_checks_next_due']);
        if ($time === null) {
            return true;
        }

        return $time !== 0 && $time <= ($this->now)();
    }
}
