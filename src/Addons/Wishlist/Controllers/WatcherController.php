<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Wishlist Watcher page: what TFL's and TAFL's updates say about the owner's
 wishes, Check Now, the watcher's settings, and what to do with each match.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Controllers;

use Luster\Addons\Wishlist\Watcher\MatchingBusy;
use Luster\Addons\Wishlist\Watcher\WatchDelivery;
use Luster\Addons\Wishlist\Watcher\WatchPage;
use Luster\Addons\Wishlist\Watcher\WatchRun;
use Luster\Addons\Wishlist\Watcher\WishlistWatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Controllers\Admin\AdminController;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\OwnListings\OwnListingsWatch;

/**
 * Every action is a plain POST form with _csrf (CsrfMiddleware checks it first) that
 * redirects back to the page with what happened, so a reload never repeats it.
 */
final class WatcherController extends AdminController
{
    private const PAGE = '/admin/wishlist/watcher';

    /** GET /admin/wishlist/watcher */
    public function index(Request $request, array $params): Response
    {
        $db      = $this->app->getDatabase();
        $session = $this->app->getSession();
        $watcher = $this->watcher();
        $page    = new WatchPage($db, new NetworkUpdatesRepo($db));

        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        $settings = $watcher->settings();

        return $this->adminLayout('admin/addons/wishlist/watcher.php', 'Wishlist Watcher', 'wishlist', [
            'settings'     => $settings,
            'networks'     => $settings['enabled'] ? $page->networks() : [],
            'lists'        => $settings['enabled'] ? $page->lists() : ['open' => [], 'at_risk' => [], 'worth_a_look' => [], 'history' => []],
            'unrecognised' => $settings['enabled'] ? $page->unrecognised() : [],
            'watching'     => $page->watching(),
            'now'          => time(),
            'contact_email_blank' => trim((string) $this->app->getConfig()->get('owner_email', '')) === '',
            'email_status' => $settings['enabled'] ? (new WatchDelivery($db, new WishlistWatchRepo($db)))->status() : ['waiting' => 0, 'failed_at' => null],
            'success'      => $success,
            'error'        => $error,
        ], '', [
            $this->crumb('Wishlist', $this->adminUrl('/admin/wishlist')),
        ]);
    }

    /** POST /admin/wishlist/watcher/check-now */
    public function checkNow(Request $request, array $params): Response
    {
        $run = $this->watcher()->checkNow();
        // The check moved the watcher's timer, and maybe its catching up: the next
        // automatic one is due at a new time, which visits go by.
        $this->app->scheduledChecks()->writeNextDue();

        [$kind, $message] = match ($run->outcome) {
            WatchRun::DONE          => ['success', self::foundWords($run)],
            WatchRun::OUT_OF_TIME   => ['success', 'Luster read as much as there was time for (' . self::foundWords($run, false) . '). The rest is read on the next check.'],
            WatchRun::TOO_SOON      => ['error', 'A check started at ' . self::clock($run->startedAt) . '. Please wait two minutes between checks.'],
            WatchRun::STILL_RUNNING => ['error', 'A check that started at ' . self::clock($run->startedAt) . ' is still running. Please try again in a moment.'],
            WatchRun::LOCK_LOST     => ['error', 'The check stopped partway, so nothing more was saved. Please try again in a moment.'],
            default                 => ['error', 'The Wishlist Watcher is off. Switch it on below to check.'],
        };

        return $this->back($kind, $message);
    }

    /** POST /admin/wishlist/watcher/settings */
    public function settings(Request $request, array $params): Response
    {
        $watcher = $this->watcher();
        $before  = $watcher->settings()['enabled'];
        $enabled = $request->post('enabled') === '1';

        $watcher->saveSettings([
            'enabled'    => $enabled,
            'every'      => (int) $request->post('every', '0'),
            'days'       => (int) $request->post('days', '0'),
            'email_open' => $request->post('email_open') === '1',
            'email_risk' => $request->post('email_risk') === '1',
        ]);
        // Switched on or off, or a new interval: the next automatic check moves.
        $this->app->scheduledChecks()->writeNextDue();

        if ($enabled !== $before) {
            (new ActivityRepo($this->app->getDatabase()))->log(
                (int) $this->app->getSession()->get('lstr_admin_id'),
                $enabled ? 'wishlist.watcher_on' : 'wishlist.watcher_off',
                $enabled ? 'Switched the Wishlist Watcher on' : 'Switched the Wishlist Watcher off',
                $request->ip(),
            );
        }

        return $this->back('success', $enabled !== $before
            ? ($enabled ? 'The Wishlist Watcher is on. Press Check Now for a first look.' : 'The Wishlist Watcher is off: Luster won\'t ask TFL or TAFL for anything.')
            : 'Watcher settings saved.');
    }

    /** POST /admin/wishlist/watcher/seen (match_ids[]) */
    public function seen(Request $request, array $params): Response
    {
        $count = $this->watcher()->markSeen(self::ids($request));

        return $this->back('success', $count === 1 ? 'Marked 1 match seen.' : "Marked {$count} matches seen.");
    }

    /** POST /admin/wishlist/watcher/all-seen */
    public function allSeen(Request $request, array $params): Response
    {
        $count = $this->watcher()->markAllSeen();

        return $this->back('success', $count === 0 ? 'Nothing was new.' : ($count === 1 ? 'Marked 1 match seen.' : "Marked {$count} matches seen."));
    }

    /** POST /admin/wishlist/watcher/dismiss (match_ids[]) */
    public function dismiss(Request $request, array $params): Response
    {
        $count = $this->watcher()->dismiss(self::ids($request));

        return $this->back('success', $count === 1 ? 'Dismissed 1 match. It stays in History.' : "Dismissed {$count} matches. They stay in History.");
    }

    /** POST /admin/wishlist/watcher/this-is-it (match_id) */
    public function thisIsIt(Request $request, array $params): Response
    {
        return $this->answer($request, true);
    }

    /** POST /admin/wishlist/watcher/not-this (match_id) */
    public function notThis(Request $request, array $params): Response
    {
        return $this->answer($request, false);
    }

    private function answer(Request $request, bool $isIt): Response
    {
        $id = (int) $request->post('match_id', '0');
        try {
            $done = $isIt ? $this->watcher()->thisIsIt($id) : $this->watcher()->notThis($id);
        } catch (MatchingBusy $e) {
            return $this->back('error', $e->getMessage());
        }

        if (!$done) {
            return $this->back('error', 'That match isn\'t a possible one any more, so nothing was changed.');
        }

        return $this->back('success', $isIt
            ? 'Saved as one of the wish\'s other names. Updates using it now count as sure matches.'
            : 'Saved: that name is never this wish.');
    }

    /** The watcher, with your own listings at risk after it in a check (Check Now reads for both). */
    private function watcher(): WishlistWatcher
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        return WishlistWatcher::for($db, $config, [OwnListingsWatch::for($db, $config)]);
    }

    private function back(string $kind, string $message): Response
    {
        $this->app->getSession()->set($kind === 'success' ? 'lstr_flash_success' : 'lstr_flash_error', $message);

        return Response::redirect($this->app->getBaseUrl() . self::PAGE);
    }

    /** @return list<int> */
    private static function ids(Request $request): array
    {
        return array_values(array_filter(array_map('intval', (array) $request->post('match_ids', [])), static fn(int $id): bool => $id > 0));
    }

    private static function foundWords(WatchRun $run, bool $sentence = true): string
    {
        $new   = $run->matched?->sureNew ?? 0;
        $words = $new === 0
            ? 'nothing new about your wishes'
            : ($new === 1 ? '1 new update about your wishes' : "{$new} new updates about your wishes");

        return $sentence ? 'Checked the networks\' updates: ' . $words . '.' : $words;
    }

    private static function clock(?int $at): string
    {
        return $at === null ? 'a moment ago' : date('g:i a', $at);
    }
}
