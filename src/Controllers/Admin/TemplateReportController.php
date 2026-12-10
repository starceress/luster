<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 GET /admin/templates/check-all: every template and email in use, checked at once
 (AllTemplatesReport). The saved report is shown while it's current, and built again
 here when it isn't.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ListingRepo;
use Luster\Support\TemplateCheck\AllTemplatesReport;
use Luster\Support\TemplateCheck\TemplateCheckDismissals;

final class TemplateReportController extends AdminController
{
    public function index(Request $request, array $params): Response
    {
        // A read that fails leaves the page saying so; nothing is saved from it.
        $titles = [];
        try {
            foreach ((new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->getAll() as $listing) {
                $titles[(int) $listing->id] = (string) $listing->title;
            }
            $report = AllTemplatesReport::withoutDismissed(
                (new AllTemplatesReport($this->app))->current(),
                (new TemplateCheckDismissals($this->app->getDatabase()))->all(),
            );
        } catch (\Throwable $e) {
            error_log('[Luster] The template check report failed: ' . $e->getMessage());
            $report = null;
        }

        return $this->adminLayout('admin/templates/check-all.php', 'Check All Templates', 'listings', [
            'report'         => $report,
            'listing_titles' => $titles,
        ], '', [
            $this->crumb('Owned Listings', $this->adminUrl('/admin/listings')),
            $this->crumb('Global Templates', $this->adminUrl('/admin/listings/global-templates')),
        ]);
    }
}
