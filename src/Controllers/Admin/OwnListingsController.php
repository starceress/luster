<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Your own listings at risk: what the owner does with a warning on the Dashboard
 ("Dealt with it", "Not mine"), putting the one-time note away, and Check Now in
 Settings, Notifications.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Support\NetworkUpdates\UpdatesRun;
use Luster\Support\OwnListings\OwnListingsWatch;

final class OwnListingsController extends AdminController
{
    /** POST /admin/own-listings/dealt-with */
    public function dealtWith(Request $request, array $params): Response
    {
        [$listingId, $network, $mentionId] = $this->warningFrom($request);
        if ($this->watch()->dealtWith($listingId, $network, $mentionId)) {
            $this->log($request, 'own_listings.dealt_with', "Dealt with a network warning for listing #{$listingId}");
            $this->app->getSession()->set('lstr_flash_success', 'Done: that warning is put away. A newer post about the listing shows again.');
        } else {
            $this->app->getSession()->set('lstr_flash_error', 'That warning isn\'t there any more, so nothing was changed.');
        }

        return Response::redirect($this->app->getBaseUrl() . '/admin');
    }

    /** POST /admin/own-listings/not-mine */
    public function notMine(Request $request, array $params): Response
    {
        [$listingId, $network, $mentionId] = $this->warningFrom($request);
        if ($this->watch()->notMine($listingId, $network, $mentionId)) {
            $this->log($request, 'own_listings.not_mine', "Said a network's category isn't listing #{$listingId}'s");
            $this->app->getSession()->set('lstr_flash_success', 'Saved: entries under that category are ignored for this listing from now on.');
        } else {
            $this->app->getSession()->set('lstr_flash_error', 'That warning isn\'t there any more, or it\'s certainly yours, so nothing was changed.');
        }

        return Response::redirect($this->app->getBaseUrl() . '/admin');
    }

    /** POST /admin/own-listings/dismiss-note */
    public function dismissNote(Request $request, array $params): Response
    {
        $this->watch()->dismissNote();

        return Response::redirect($this->app->getBaseUrl() . '/admin');
    }

    /** POST /admin/settings/own-listings/check: reads the feeds now, for every feature that's on. */
    public function checkNow(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $back    = $this->app->getBaseUrl() . '/admin/settings#panel-notifications';

        if (!$this->watch()->isOn()) {
            $session->set('lstr_flash_error', 'Switch on the network warnings first, then check.');
            return Response::redirect($back);
        }

        $run = $this->app->updatesCheck()->checkNow();
        // The check moved the attempt timer (and maybe catching up): the next one counts from it.
        $this->app->scheduledChecks()->writeNextDue();

        switch ($run->outcome) {
            case UpdatesRun::TOO_SOON:
                $session->set('lstr_flash_error', 'Luster checked the networks less than 2 minutes ago. Try again in a moment.');
                break;
            case UpdatesRun::STILL_RUNNING:
                $session->set('lstr_flash_error', 'Another check is reading the networks right now. Try again in a minute.');
                break;
            case UpdatesRun::LOCK_LOST:
                $session->set('lstr_flash_error', 'The check stopped partway. What it read is kept; try again in a minute.');
                break;
            case UpdatesRun::OFF:
                $session->set('lstr_flash_error', 'Switch on the network warnings first, then check.');
                break;
            default:
                $read = $run->feeds !== null && $run->feeds->allRead();
                $session->set('lstr_flash_success', ($read ? 'Checked TFL and TAFL.' : 'Checked, but not every network could be read this time.')
                    . ' Any warnings show on the Dashboard.');
        }

        return Response::redirect($back);
    }

    /** @return array{0: int, 1: string, 2: int} */
    private function warningFrom(Request $request): array
    {
        $network = (string) $request->post('network', '');

        return [
            max(0, (int) $request->post('listing_id', 0)),
            in_array($network, ['tfl', 'tafl'], true) ? $network : '',
            max(0, (int) $request->post('mention_id', 0)),
        ];
    }

    private function watch(): OwnListingsWatch
    {
        return OwnListingsWatch::for($this->app->getDatabase(), $this->app->getConfig());
    }

    private function log(Request $request, string $action, string $description): void
    {
        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id'),
            $action,
            $description,
            $request->ip(),
        );
    }
}
