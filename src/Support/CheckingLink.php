<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The checking link: a secret address the owner can give a free scheduling site, so
 the owner's own emails get checked on time even when nobody visits or signs in.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Repositories\SiteSettingsRepo;

/**
 * public/cron/run.php?token=<TOKEN> runs ScheduledChecks as 'link': every job that's
 * due, with no time budget and no one-email limit (only a visitor's request has
 * those). It answers with a little JSON: what ran, what was left for next time, and
 * what wasn't due yet.
 *
 * The token (TOKEN in lstr_site_settings, 32 hex characters) is made the first time
 * Settings > Notifications shows the link, and the owner can make a new one there,
 * which stops the old link working at once. A request without the right token gets
 * a 403 and runs nothing; anything but a GET gets a 405. Like public/cron/visit.php,
 * it never starts or reads a session.
 */
final class CheckingLink
{
    public const TOKEN = 'scheduled_checks_token';

    /**
     * The saved token, made and saved now if there isn't one yet. A read that fails
     * throws (getStrict()) instead of counting as "none": a new token would stop the
     * link the owner already gave a scheduling site, and Settings just leaves the link
     * out until the next page view.
     */
    public static function token(SiteSettingsRepo $settings): string
    {
        $token = (string) ($settings->getStrict(self::TOKEN) ?? '');

        return $token !== '' ? $token : self::newToken($settings);
    }

    /** A new token, saved over the old one, so the old link stops working. */
    public static function newToken(SiteSettingsRepo $settings): string
    {
        $token = bin2hex(random_bytes(16));
        $settings->setStrict(self::TOKEN, $token);

        return $token;
    }

    /** The link, at this install's public address (app_url). */
    public static function url(string $appUrl, string $token): string
    {
        return rtrim($appUrl, '/') . '/cron/run.php?token=' . rawurlencode($token);
    }

    /**
     * What a request for the link gets. $expected is the saved token, null when there
     * isn't one (then nothing gets in). The checks ($run) only run for a GET with the
     * right token.
     *
     * @param \Closure(): array{ran: array<string, string>, left: list<string>} $run
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function answer(string $method, ?string $expected, string $submitted, \Closure $run): array
    {
        if ($method !== 'GET') {
            return ['status' => 405, 'body' => ['error' => 'Method Not Allowed']];
        }
        if ($expected === null || $expected === '' || !hash_equals($expected, $submitted)) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden']];
        }

        $result = $run();
        $ran    = $result['ran'];
        $left   = $result['left'];

        return ['status' => 200, 'body' => [
            'ok'      => true,
            'ran'     => (object) $ran,
            'left'    => $left,
            'not_due' => array_values(array_diff(ScheduledChecks::JOBS, array_keys($ran), $left)),
        ]];
    }

    /** What public/cron/run.php runs, wired to this install. */
    public static function handle(Application $app): void
    {
        // A scheduling site that stops waiting mustn't stop a check halfway.
        ignore_user_abort(true);

        try {
            $expected = (new SiteSettingsRepo($app->getDatabase()))->get(self::TOKEN);
        } catch (\Throwable) {
            $expected = null;
        }
        $token  = $_GET['token'] ?? '';
        $answer = self::answer(
            (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            $expected,
            is_string($token) ? $token : '',
            static fn(): array => $app->runScheduledNotifications(ScheduledChecks::LINK),
        );

        http_response_code($answer['status']);
        if (!headers_sent()) {
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
        }
        echo json_encode($answer['body']);
    }

    /**
     * The Notifications card's "Last checked" words: "3 hours ago, by a visitor", or
     * "Not yet". $lastRun and $trigger are scheduled_checks_last_run and
     * scheduled_checks_last_trigger as saved (or null).
     */
    public static function lastChecked(?string $lastRun, ?string $trigger, int $now): string
    {
        if ($lastRun === null || preg_match('/^\d+$/', $lastRun) !== 1 || (int) $lastRun <= 0) {
            return 'Not yet';
        }

        $ago = max(0, $now - (int) $lastRun);
        if ($ago < 60) {
            $when = 'just now';
        } elseif ($ago < 3600) {
            $when = self::count(intdiv($ago, 60), 'minute') . ' ago';
        } elseif ($ago < 86400) {
            $when = self::count(intdiv($ago, 3600), 'hour') . ' ago';
        } else {
            $when = self::count(intdiv($ago, 86400), 'day') . ' ago';
        }

        $by = match ($trigger) {
            ScheduledChecks::ADMIN   => 'while you were signed in',
            ScheduledChecks::VISITOR => 'by a visitor',
            ScheduledChecks::LINK    => 'by your checking link',
            ScheduledChecks::TASK    => 'by your scheduled task',
            default                  => '',
        };

        return $by === '' ? ucfirst($when) : ucfirst($when) . ', ' . $by;
    }

    private static function count(int $n, string $unit): string
    {
        return $n . ' ' . $unit . ($n === 1 ? '' : 's');
    }
}
