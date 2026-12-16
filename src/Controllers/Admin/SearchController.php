<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The admin Search page: GET /admin/search?q=…[&kind=…&page=…]. Reads only, so it
 has no form token; the sidebar's search box links here.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\AdminSearch;

/** Searches listings, members, affiliates and joined listings (Support\AdminSearch). */
final class SearchController extends AdminController
{
    public function index(Request $request, array $params): Response
    {
        $q    = $request->query('q', '');
        $kind = $request->query('kind', '');
        $page = $request->query('page', '1');

        $results = AdminSearch::for($this->app)->run(
            is_string($q) ? $q : '',
            is_string($kind) ? $kind : '',
            is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/', $page) === 1 ? (int) $page : 1,
        );

        return $this->adminLayout('admin/search.php', 'Search', 'search', ['results' => $results]);
    }
}
