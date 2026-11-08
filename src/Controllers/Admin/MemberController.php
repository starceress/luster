<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Manages members for individual listings. Provides the unified members page
 (overview across all listings, per-listing member list, and search), plus
 member editing, approval/rejection, bulk actions, CSV export, and the
 compose-and-send flow for emailing selected members. Each member action
 logs to the activity log and sends email notifications where configured.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Countries;
use Luster\Core\Mailer;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Validator;
use Luster\Models\AdditionalField;
use Luster\Models\Listing;
use Luster\Models\Member;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberLinkCheckRepo;
use Luster\Repositories\MemberRepo;
use Luster\Repositories\PendingUpdateRepo;
use Luster\Support\FieldAnswers;
use Luster\Support\ListingFormUrlResolver;
use Luster\Support\MemberAddressBusy;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberEmailRekey;
use Luster\Support\MemberRemoval;
use Luster\Support\MemberStorageUnavailable;
use Luster\Support\MemberWidths;
use Luster\Support\QueuedUpdateApplier;

/**
 * Unified member management controller.
 *
 * Serves the member overview (cross-listing counts), per-listing member list
 * (approve/reject/delete/edit, bulk actions, pending updates), global search,
 * CSV export, merge (deduplicate), email-selected, and per-listing member
 * settings. All writes are logged to the activity log.
 */
final class MemberController extends AdminController
{

    // -----------------------------------------------------------------------
    // GET /admin/members          — unified listing+overview page
    // GET /admin/members/{id}     — redirects here with listing_id={id}
    // -----------------------------------------------------------------------

    /**
     * Unified member page. Renders the overview (cross-listing counts and a
     * listing selector) when no listing is selected, or the per-listing member
     * list with status tabs, pending-updates section, and sort/search controls
     * when a listing_id is provided. Also handles cross-listing search.
     */
    public function overview(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo       = new ListingRepo($db, $config);
        $memberRepo        = new MemberRepo($db, $config);
        $fieldRepo         = new FieldRepo($db, $config);
        $pendingUpdateRepo = new PendingUpdateRepo($db);
        $allListings       = $listingRepo->getAll();

        // Only these have members to count, list or search. A listing with no member
        // table is left out of every loop here, the way a blank one always was.
        $memberListings = array_values(array_filter(
            $allListings,
            static fn(Listing $fl): bool => $memberRepo->hasTable($fl->dbprefix),
        ));

        $flById = [];
        foreach ($allListings as $fl) {
            $flById[(int) $fl->id] = $fl;
        }

        $listingId   = (int) $request->query('listing_id', 0);
        $search      = trim((string) $request->query('search', ''));
        $statusParam = $request->query('status', null);
        $sort        = trim((string) $request->query('sort', 'name'));
        $dir         = trim((string) $request->query('dir', 'asc'));
        $page        = max(1, (int) $request->query('page', 1));
        $puPage      = max(1, (int) $request->query('pu_page', 1));
        $perPage     = max(5, min(200, (int) $config->get('per_page', 25)));

        if (!in_array($sort, ['id', 'name', 'email', 'country', 'status', 'listing', 'total', 'pending', 'rejected'], true)) { $sort = 'name'; }
        if (!in_array($dir, ['asc', 'desc'], true)) { $dir = 'asc'; }

        $validStatuses = ['all', 'pending', 'approved', 'rejected'];

        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        // Resolve listing (null if not selected or not found). One with no member table
        // stays chosen, so its page can say why there's nothing to show.
        $listing = $listingId > 0 ? ($flById[$listingId] ?? null) : null;
        if ($listing === null) {
            $listingId = 0;
        }
        $memberStorageProblem = '';
        if ($listing !== null && !in_array($listing, $memberListings, true)) {
            $memberStorageProblem = MemberStorageUnavailable::describe($memberRepo->tableNameFor($listing->dbprefix));
        }

        // ------------------------------------------------------------------
        // Tab counts (per-listing or cross-listing)
        // ------------------------------------------------------------------
        $listingCountsMap = [];
        if ($listing !== null && $memberStorageProblem !== '') {
            $cntPendingNew     = 0;
            $cntApproved       = 0;
            $cntRejected       = 0;
            $cntPendingUpdates = 0;
            foreach ($memberListings as $fl) {
                $listingCountsMap[(int) $fl->id] = [
                    'approved' => $memberRepo->countApproved($fl->dbprefix),
                    'pending'  => $memberRepo->countPending($fl->dbprefix),
                    'rejected' => $memberRepo->countRejected($fl->dbprefix),
                ];
            }
        } elseif ($listing !== null) {
            $cntPendingNew     = $memberRepo->countPending($listing->dbprefix);
            $cntApproved       = $memberRepo->countApproved($listing->dbprefix);
            $cntRejected       = $memberRepo->countRejected($listing->dbprefix);
            $cntPendingUpdates = $pendingUpdateRepo->countByListing($listingId);
            // Populate the full map so the dropdown "All Listings" total is accurate
            foreach ($memberListings as $fl) {
                if ((int) $fl->id === (int) $listing->id) {
                    $listingCountsMap[(int) $fl->id] = ['approved' => $cntApproved, 'pending' => $cntPendingNew, 'rejected' => $cntRejected];
                } else {
                    $p = $memberRepo->countPending($fl->dbprefix);
                    $a = $memberRepo->countApproved($fl->dbprefix);
                    $r = $memberRepo->countRejected($fl->dbprefix);
                    $listingCountsMap[(int) $fl->id] = ['approved' => $a, 'pending' => $p, 'rejected' => $r];
                }
            }
        } else {
            $cntPendingNew     = 0;
            $cntApproved       = 0;
            $cntRejected       = 0;
            $cntPendingUpdates = $pendingUpdateRepo->countAll();
            foreach ($memberListings as $fl) {
                $p = $memberRepo->countPending($fl->dbprefix);
                $a = $memberRepo->countApproved($fl->dbprefix);
                $r = $memberRepo->countRejected($fl->dbprefix);
                $cntPendingNew += $p;
                $cntApproved   += $a;
                $cntRejected   += $r;
                $listingCountsMap[(int) $fl->id] = ['approved' => $a, 'pending' => $p, 'rejected' => $r];
            }
        }
        $tabCounts = [
            'all'      => $cntPendingNew + $cntApproved + $cntRejected,
            'pending'  => $cntPendingNew + $cntPendingUpdates,
            'approved' => $cntApproved,
            'rejected' => $cntRejected,
        ];

        // Auto-select tab when no explicit status param
        if ($statusParam === null) {
            $status = $tabCounts['pending'] > 0 ? 'pending' : 'all';
        } else {
            $status = in_array($statusParam, $validStatuses, true) ? $statusParam : 'all';
        }

        // ------------------------------------------------------------------
        // Load content data for the active tab
        // ------------------------------------------------------------------
        $members               = [];
        $fields                = [];
        $total                 = 0;
        $pages                 = 1;
        $listingPendingUpdates = [];
        $pendingMemberData     = [];
        // Request id => why it's stopped, the same answer an approval would give.
        $pendingHolds          = [];
        $applier               = QueuedUpdateApplier::for($this->app);
        $grouped               = [];
        $pendingUpdates        = [];
        $crossListingSearch    = [];
        $puTotal               = 0;
        $puPages               = 1;

        if ($listing !== null && $memberStorageProblem !== '') {
            // --- Per-listing, with no member table: nothing to read, the page explains.
        } elseif ($listing !== null) {
            // --- Per-listing
            $fields = $fieldRepo->getFieldsForListing($listingId);

            if ($status === 'pending') {
                // Pending new members
                if ($search !== '') {
                    $all = array_filter(
                        $memberRepo->search($listing->dbprefix, $search),
                        static fn($m) => !$m->approved
                    );
                    usort($all, static fn($a, $b) => strcasecmp($a->name, $b->name));
                    $total   = count($all);
                    $pages   = max(1, (int) ceil($total / $perPage));
                    $members = array_slice(array_values($all), ($page - 1) * $perPage, $perPage);
                } else {
                    $r       = $memberRepo->paginateByStatus($listing->dbprefix, 'pending', $page, $perPage, $sort, $dir);
                    $members = $r['members'];
                    $total   = $r['total'];
                    $pages   = $r['pages'];
                }
                // Pending updates for this listing (paginated)
                $puResult              = $pendingUpdateRepo->paginateByListing($listingId, $puPage, $perPage);
                $listingPendingUpdates = $puResult['updates'];
                $puTotal               = $puResult['total'];
                $puPages               = $puResult['pages'];
                foreach ($listingPendingUpdates as $pu) {
                    $key = $listingId . ':' . $pu->member_email;
                    if (!isset($pendingMemberData[$key])) {
                        $m = $memberRepo->getByEmail($listing->dbprefix, $pu->member_email);
                        if ($m !== null) {
                            $pendingMemberData[$key] = $m;
                        }
                    }
                    $pendingHolds[$pu->id] = $applier->holdForScreen($pu, $pendingMemberData[$key] ?? null, $listing->dbprefix);
                }
            } else {
                // All or Approved — paginated member table
                if ($search !== '') {
                    $all = $memberRepo->search($listing->dbprefix, $search);
                    if ($status === 'approved') {
                        $all = array_filter($all, static fn($m) => $m->approved);
                    }
                    usort($all, static function ($a, $b) use ($sort, $dir): int {
                        $cmp = match ($sort) {
                            'email'   => strcasecmp($a->email,   $b->email),
                            'country' => strcasecmp($a->country, $b->country) ?: strcasecmp($a->name, $b->name),
                            'status'  => ($a->approved <=> $b->approved)      ?: strcasecmp($a->name, $b->name),
                            default   => strcasecmp($a->name, $b->name),
                        };
                        return $dir === 'desc' ? -$cmp : $cmp;
                    });
                    $total   = count($all);
                    $pages   = max(1, (int) ceil($total / $perPage));
                    $members = array_slice(array_values($all), ($page - 1) * $perPage, $perPage);
                } else {
                    $r       = $memberRepo->paginateByStatus($listing->dbprefix, $status, $page, $perPage, $sort, $dir);
                    $members = $r['members'];
                    $total   = $r['total'];
                    $pages   = $r['pages'];
                }
            }
        } else {
            // --- Cross-listing
            if ($search !== '') {
                // Cross-listing search: results shown in the active tab
                foreach ($memberListings as $fl) {
                    foreach ($memberRepo->search($fl->dbprefix, $search) as $member) {
                        $crossListingSearch[] = ['listing' => $fl, 'member' => $member];
                    }
                }
                usort($crossListingSearch, static fn($a, $b) =>
                    strcmp($a['listing']->title, $b['listing']->title) ?:
                    strcmp($a['member']->name,   $b['member']->name)
                );
            } elseif ($status === 'pending') {
                // Flat paginated pending new members + paginated pending updates
                $puOrderBy = match ($sort) {
                    'listing' => $dir === 'desc' ? 'fanlisting_id DESC' : 'fanlisting_id ASC',
                    default   => 'submitted_at DESC',
                };
                $puResult       = $pendingUpdateRepo->paginateAll($puPage, $perPage, $puOrderBy);
                $pendingUpdates = $puResult['updates'];
                $puTotal        = $puResult['total'];
                $puPages        = $puResult['pages'];

                // Build member-data map for pending updates (name/url/country lookup)
                foreach ($pendingUpdates as $pu) {
                    $puFl = $flById[(int) $pu->fanlisting_id] ?? null;
                    $puHasTable = $puFl !== null && in_array($puFl, $memberListings, true);
                    // By listing too: one address can be a different fan's name in each.
                    $key = (int) $pu->fanlisting_id . ':' . $pu->member_email;
                    if ($puHasTable && !isset($pendingMemberData[$key])) {
                        $m = $memberRepo->getByEmail($puFl->dbprefix, $pu->member_email);
                        if ($m !== null) {
                            $pendingMemberData[$key] = $m;
                        }
                    }
                    // With no listing or member table, a stored hold still shows. There's nothing else to look up.
                    $pendingHolds[$pu->id] = $puHasTable
                        ? $applier->holdForScreen($pu, $pendingMemberData[$key] ?? null, $puFl->dbprefix)
                        : QueuedUpdateApplier::holdReason($pu, null);
                }

                $flatPending = [];
                foreach ($memberListings as $fl) {
                    foreach ($memberRepo->getPending($fl->dbprefix) as $m) {
                        $flatPending[] = ['listing' => $fl, 'member' => $m];
                    }
                }
                usort($flatPending, static function (array $a, array $b) use ($sort, $dir): int {
                    $cmp = match ($sort) {
                        'listing' => strcmp($a['listing']->title, $b['listing']->title) ?: strcasecmp($a['member']->name, $b['member']->name),
                        'country' => strcasecmp($a['member']->country, $b['member']->country) ?: strcmp($a['listing']->title, $b['listing']->title),
                        default   => strcasecmp($a['member']->name, $b['member']->name) ?: strcmp($a['listing']->title, $b['listing']->title),
                    };
                    return $dir === 'desc' ? -$cmp : $cmp;
                });
                $total  = count($flatPending);
                $pages  = max(1, (int) ceil($total / $perPage));
                $page   = min($page, $pages);
                $members = array_slice($flatPending, ($page - 1) * $perPage, $perPage);
            }
            // All/Approved with no search: template shows listing summary table
        }

        return $this->adminLayout('admin/members/index.php', 'Members', 'members', [
            'listing'                 => $listing,
            'listing_id'              => $listingId,
            'all_listings'            => $allListings,
            // The listings that have members. The filter also offers the chosen one.
            'member_listings'         => $memberListings,
            'filter_listings'         => $memberStorageProblem !== '' ? array_merge($memberListings, [$listing]) : $memberListings,
            'member_storage_problem'  => $memberStorageProblem,
            'finish_setup_action'     => $listing !== null && $memberStorageProblem !== '' ? $this->finishSetupAction($listing, $listingRepo) : '',
            'fl_by_id'                => $flById,
            'status'                  => $status,
            'tab_counts'              => $tabCounts,
            'search'                  => $search,
            'sort'                    => $sort,
            'dir'                     => $dir,
            'page'                    => $page,
            'pu_page'                 => $puPage,
            'per_page'                => $perPage,
            // Per-listing data
            'members'                 => $members,
            'fields'                  => $fields,
            'total'                   => $total,
            'pages'                   => $pages,
            'listing_pending_updates' => $listingPendingUpdates,
            'pending_member_data'     => $pendingMemberData,
            'pending_holds'           => $pendingHolds,
            // Cross-listing data
            'pending_updates'         => $pendingUpdates,
            'pending_updates_total'   => $puTotal,
            'pending_updates_pages'   => $puPages,
            'listing_counts'          => $listingCountsMap,
            'cross_listing_search'    => $crossListingSearch,
            'filters_active'          => $listingId > 0 || $search !== '',
            // Closed / Adopted Out listings take no new members (Add Member).
            'can_add_member'          => $listing === null
                || ($memberStorageProblem === '' && (new ListingLifecycleRepo($db))->getByListingId($listingId) === null),
            'success'                 => $success,
            'error'                   => $error,
        ]);
    }

    // GET /admin/members/{id} — redirect to unified page
    /**
     * Redirects /members/{id} to the unified members page pre-filtered to the
     * given listing ID (backwards-compatible URL shim).
     */
    public function index(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $baseUrl   = $this->app->getBaseUrl();
        return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
    }

    // -----------------------------------------------------------------------
    // GET + POST /admin/members/add  (?listing_id=N preselects that listing)
    // -----------------------------------------------------------------------

    /**
     * Adds one member by hand. GET renders the form; POST checks it, saves the
     * member and, when "Email Fan?" is on, sends the approval email (Approved)
     * or the join email (Pending, with the password, like a real join). The
     * owner's new-member notification never goes out: the admin did this.
     *
     * Luster makes up the password, exactly as the join form does when a fan
     * leaves it blank; the member can choose their own later with Reset
     * Password. Only listings that can take new members are offered (see
     * addableListings()). Required extra fields aren't enforced here, so the
     * admin can leave any of them blank.
     */
    public function add(Request $request, array $params): Response
    {
        $listings = $this->addableListings();

        if (!$request->isPost()) {
            $listingId = self::idFrom($request->query('listing_id', ''));
            return $this->renderAddForm($listings, isset($listings[$listingId]) ? $listingId : 0, [], [], '');
        }

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();
        $post   = $request->postAll();

        $listingId = self::idFrom($post['listing_id'] ?? '');
        $listing   = $listings[$listingId] ?? null;

        // Each of these posts one value. An array is a field error here, never
        // cast to "Array"; a missing radio takes the form's default.
        $defaults = ['name' => '', 'email' => '', 'url' => '', 'country' => '', 'showurl' => '1', 'status' => 'approved', 'email_fan' => '0'];
        $input    = [];
        $notValid = [];
        foreach ($defaults as $key => $default) {
            $raw = $post[$key] ?? $default;
            if (!is_string($raw)) {
                $notValid[] = $key;
                $raw        = $default;
            }
            $input[$key] = trim($raw);
        }

        $v = new Validator($input);
        foreach ($notValid as $key) {
            $v->addFieldError($key, "That value isn't valid.");
        }
        if ($listingId === 0) {
            $v->addFieldError('listing_id', 'Choose a listing.');
        } elseif ($listing === null) {
            $v->addFieldError('listing_id', "That listing can't take new members: it's closed, adopted out, or has no member table.");
        }
        // Same limits as the join form. Checked in the form's order, so the
        // error summary lists them the way the fields appear.
        if (!$v->hasFieldErrors('name')) {
            $v->field('name')->required()->maxLength(100);
        }
        if (!$v->hasFieldErrors('email')) {
            $v->field('email')->required()->email()->maxLength(255);
        }
        if (!$v->hasFieldErrors('url')) {
            $v->field('url')->httpUrl()->maxLength(500);
        }
        if ($input['country'] !== '' && !in_array($input['country'], Countries::list(), true)) {
            $v->addFieldError('country', 'Choose a country from the list.');
        }
        if (!in_array($input['showurl'], ['1', '0'], true)) {
            $v->addFieldError('showurl', 'Choose Show or Hide.');
        }
        if (!in_array($input['status'], ['approved', 'pending'], true)) {
            $v->addFieldError('status', 'Choose Approved or Pending.');
        }
        if (!in_array($input['email_fan'], ['0', '1'], true)) {
            $v->addFieldError('email_fan', 'Choose Off or On.');
        }

        // Extra fields: only the posted listing's own definitions are read, so
        // anything else posted (another listing's fields included) is ignored.
        // Each is posted as field_{listing id}_{field name}: two listings' radios
        // with the same name would be one radio group in the browser, even while
        // hidden and disabled, so picking one would untick the other.
        $dbError = "Couldn't save this member because of a database error. Nothing was added.";
        $extra   = [];
        if ($listing !== null) {
            $fieldRepo = new FieldRepo($db, $config);
            $fields    = $fieldRepo->getFieldsForListing($listingId);
            $answers   = [];
            foreach ($fields as $field) {
                $key   = 'field_' . $listingId . '_' . $field->name;
                $value = self::addFieldValue($field, $key, $post[$key] ?? '', $v);
                if ($value !== null) {
                    $answers[$field->name] = $value;
                }
            }
            if ($fields !== []) {
                try {
                    $placed = FieldAnswers::place($fields, $fieldRepo->fieldColumns($listing->dbprefix, $fields), $answers);
                } catch (\RuntimeException | \InvalidArgumentException $e) {
                    error_log('[Luster] Add Member: reading the member table for listing #' . $listingId . ' failed: ' . $e->getMessage());
                    return $this->renderAddForm($listings, $listingId, $post, $v->errors(), $dbError);
                }
                $extra = $placed['values'];
                foreach ($placed['unplaceable'] as $field) {
                    $v->addFieldError('field_' . $listingId . '_' . $field->name, FieldAnswers::adminRefusal($field));
                }
            }
        }

        $memberRepo = new MemberRepo($db, $config);

        // Already in this listing, in any status (pending and rejected too).
        if ($listing !== null && !$v->hasFieldErrors('email')) {
            try {
                $existing = $memberRepo->getByEmail($listing->dbprefix, $input['email']);
            } catch (\RuntimeException $e) {
                error_log('[Luster] Add Member: checking listing #' . $listingId . ' for ' . $input['email'] . ' failed: ' . $e->getMessage());
                return $this->renderAddForm($listings, $listingId, $post, $v->errors(), $dbError);
            }
            if ($existing !== null) {
                $existingStatus = $existing->approved ? 'Approved' : ($existing->rejected ? 'Rejected' : 'Pending');
                $v->addFieldError('email', "This email is already in this listing ({$existingStatus}).");
            }
        }

        if ($v->fails()) {
            return $this->renderAddForm($listings, $listing !== null ? $listingId : 0, $post, $v->errors(), implode(' ', $v->allErrors()));
        }

        $isApproved  = $input['status'] === 'approved';
        $rawPassword = bin2hex(random_bytes(8));
        $row = [
            'name'     => $input['name'],
            'email'    => $input['email'],
            'url'      => $input['url'],
            'country'  => $input['country'],
            'showurl'  => (int) $input['showurl'],
            'password' => password_hash($rawPassword, PASSWORD_ARGON2ID),
            'added'    => date('Y-m-d H:i:s'),
        ] + ($isApproved ? $memberRepo->approvedColumns() : $memberRepo->pendingJoinColumns()) + $extra;

        // Real member tables are often narrower than this form's own limits.
        $tooLong = MemberWidths::tooLong($memberRepo, $listing, $row, 'Add Member');
        if ($tooLong === null) {
            return $this->renderAddForm($listings, $listingId, $post, $v->errors(), $dbError);
        }
        if ($tooLong !== []) {
            foreach ($tooLong as $column) {
                $field = MemberWidths::fieldFor($column, $fields);
                $v->addFieldError($field !== null ? 'field_' . $listingId . '_' . $field->name : $column, MemberWidths::adminProblem($column, $fields));
            }
            return $this->renderAddForm($listings, $listingId, $post, $v->errors(), implode(' ', $v->allErrors()));
        }

        try {
            // Checked again under the address's lock, which also keeps a save still in
            // progress for whoever had this address before from landing on this member.
            $inserted = $this->app->getMemberAddressLock()->run(
                [[$listingId, $input['email']]],
                static function () use ($db, $config, $memberRepo, $listing, $listingId, $input, $row): bool {
                    if ($memberRepo->getByEmail($listing->dbprefix, $input['email']) !== null) {
                        return false;
                    }
                    (new MemberAddressHandover($db, $config))->clear($listingId, $listing->dbprefix, $input['email']);
                    $memberRepo->insert($listing->dbprefix, $row);
                    return true;
                },
            );
            if (!$inserted) {
                $v->addFieldError('email', 'This email is already in this listing.');
                return $this->renderAddForm($listings, $listingId, $post, $v->errors(), implode(' ', $v->allErrors()));
            }
        } catch (MemberAddressBusy) {
            return $this->renderAddForm($listings, $listingId, $post, [], MemberAddressBusy::MESSAGE);
        } catch (\RuntimeException $e) {
            // Only MySQL/MariaDB's duplicate-entry error means "already here";
            // anything else isn't guessed at.
            $info = $e instanceof \PDOException ? $e->errorInfo : null;
            if (is_array($info) && ($info[0] ?? null) === '23000' && (int) ($info[1] ?? 0) === 1062) {
                $v->addFieldError('email', 'This email is already in this listing.');
                return $this->renderAddForm($listings, $listingId, $post, $v->errors(), implode(' ', $v->allErrors()));
            }
            error_log('[Luster] Add Member: saving ' . $input['email'] . ' to listing #' . $listingId . ' failed: ' . $e->getMessage());
            return $this->renderAddForm($listings, $listingId, $post, [], $dbError);
        }

        // An approved member counts as listing activity, like approving one.
        if ($isApproved) {
            (new ListingSettingsRepo($db))->touchLastUpdated($listingId);
            if ($input['url'] !== '') {
                try {
                    (new MemberLinkCheckRepo($db, $config))->upsertMember($listingId, $input['email'], $input['name'], $input['url']);
                } catch (\Throwable) {}
            }
        }

        $emailOutcome = 'off';
        if ($input['email_fan'] === '1') {
            $member       = Member::fromRow($row);
            $emailOutcome = $isApproved
                ? $this->sendApprovalEmail($listing, $member)
                : $this->sendJoinEmail($listing, $member, $rawPassword);
        }

        $session = $this->app->getSession();
        (new ActivityRepo($db))->log(
            (int) $session->get('lstr_admin_id'),
            'member.add',
            "Added member {$input['email']} to listing #{$listingId} as " . ($isApproved ? 'approved' : 'pending'),
            $request->ip(),
        );

        $session->set('lstr_flash_success', match ($emailOutcome) {
            'off'      => 'Member added.',
            'sent'     => 'Member added and emailed.',
            'disabled' => 'Member added. No email went out because that email template is turned off.',
            default    => "Member added, but the email couldn't be sent.",
        });
        return Response::redirect($this->app->getBaseUrl() . '/admin/members?listing_id=' . $listingId . '&status=all');
    }

    /**
     * The listings Add Member offers, keyed by id, sorted like the Members
     * page's listing filter: every listing with a member table that isn't
     * Closed or Adopted Out (the join form's rule).
     *
     * @return array<int, Listing>
     */
    private function addableListings(): array
    {
        $db         = $this->app->getDatabase();
        $memberRepo = new MemberRepo($db, $this->app->getConfig());
        $listings   = array_values(array_filter(
            (new ListingRepo($db, $this->app->getConfig()))->getAll(),
            static fn(Listing $l): bool => $memberRepo->hasTable($l->dbprefix),
        ));
        $archived = (new ListingLifecycleRepo($db))->getMapForListings(array_map(static fn(Listing $l): int => $l->id, $listings));
        usort($listings, static fn(Listing $a, Listing $b): int => strcasecmp($a->subject ?: $a->title, $b->subject ?: $b->title));

        $addable = [];
        foreach ($listings as $l) {
            if (!isset($archived[$l->id])) {
                $addable[$l->id] = $l;
            }
        }
        return $addable;
    }

    /**
     * Renders the Add Member form. $selectedId is 0 or a key of $listings;
     * $old (the post, on an error) only fills the selected listing's fields.
     *
     * @param array<int, Listing>         $listings
     * @param array<string, list<string>> $fieldErrors
     */
    private function renderAddForm(array $listings, int $selectedId, array $old, array $fieldErrors, string $error): Response
    {
        $fieldsByListing = array_filter(
            array_intersect_key((new FieldRepo($this->app->getDatabase(), $this->app->getConfig()))->getAllFields(), $listings),
            static fn(array $fields): bool => $fields !== [],
        );
        $selected = $listings[$selectedId] ?? null;

        return $this->adminLayout('admin/members/add.php', 'Add Member', 'members', [
            'listings'          => $listings,
            'fields_by_listing' => $fieldsByListing,
            'selected_id'       => $selected !== null ? $selectedId : 0,
            'old'               => $old,
            'field_errors'      => $fieldErrors,
            'error'             => $error,
        ], '', $selected !== null
            ? $this->memberBreadcrumbs($selected, 'Add Member')
            : [$this->crumb('Members', $this->adminUrl('/admin/members')), $this->crumb('Add Member')]);
    }

    /**
     * Normalizes one posted extra-field answer for Add Member, then checks it
     * against the field's control (AdditionalField::controlKind()). Returns
     * the value to store, or null after recording a field error under $key
     * (the posted name). Blank is always fine. Arrays never reach
     * Validator::field(), which would cast them to "Array".
     */
    private static function addFieldValue(AdditionalField $field, string $key, mixed $raw, Validator $v): ?string
    {
        $answer = $field->answerFrom($raw);
        if ($answer['error'] !== null) {
            $v->addFieldError($key, $answer['error']);
            return null;
        }
        return $answer['value'];
    }

    /** A posted or query id: digits only, anything else (an array included) is 0. */
    private static function idFrom(mixed $value): int
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }

    // -----------------------------------------------------------------------
    // GET + POST /admin/members/{id}/edit  (?email=addr@example.com)
    // -----------------------------------------------------------------------

    /**
     * Renders the member edit form (GET) or saves name/URL/country/custom-field
     * changes (POST). Touches the listing's last_updated date on save.
     */
    public function edit(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo = new ListingRepo($db, $config);
        $memberRepo     = new MemberRepo($db, $config);
        $fieldRepo      = new FieldRepo($db, $config);
        $activityRepo   = new ActivityRepo($db);

        $listing     = $listingRepo->getById($listingId);
        $allListings = $listingRepo->getAll();

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $refused = $this->refuseWithoutMemberTable($listing, $memberRepo, !$request->isPost());
        if ($refused !== null) {
            return $refused;
        }

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();
        $fields  = $fieldRepo->getFieldsForListing($listingId);

        // ---- POST: save ----
        if ($request->isPost()) {
            $email = trim((string) $request->post('member_email', ''));

            if ($email === '') {
                return Response::notFound('Member email not provided.');
            }

            try {
                return $this->app->getMemberAddressLock()->run(
                    [[$listingId, $email], [$listingId, trim((string) $request->post('email', $email))]],
                    fn(): Response => $this->saveEdit($request, $listing, $listingId, $email, $fields, $allListings),
                );
            } catch (MemberAddressBusy) {
                $session->set('lstr_flash_error', MemberAddressBusy::MESSAGE);
                return Response::redirect($baseUrl . '/admin/members/' . $listingId . '/edit?email=' . urlencode($email));
            } catch (MemberStorageUnavailable $e) {
                $session->set('lstr_flash_error', MemberStorageUnavailable::refusal($e->table));
                return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
            }
        }

        // ---- GET: show form ----
        $email = trim((string) $request->query('email', ''));

        if ($email === '') {
            return Response::notFound('Member email not specified.');
        }

        $member = $memberRepo->getByEmail($listing->dbprefix, $email);

        if ($member === null) {
            return Response::notFound('Member not found.');
        }

        $flashSuccess = (string) $session->get('lstr_flash_success', '');
        $flashError   = (string) $session->get('lstr_flash_error',   '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        return $this->adminLayout('admin/members/edit.php', 'Edit Member', 'members', [
            'listing'      => $listing,
            'member'          => $member,
            'fields'          => $fields,
            'error'           => $flashError,
            'success'         => $flashSuccess,
            'old'             => [],
            'all_listings' => $allListings,
            'supports_rejected_state' => $memberRepo->supportsRejectedState(),
        ], '', $this->memberBreadcrumbs($listing, $member->name));
    }

    /**
     * Saves Edit Member, with the member's old and new addresses locked.
     *
     * @param array<int, object> $fields
     * @param array<int, object> $allListings
     */
    private function saveEdit(Request $request, Listing $listing, int $listingId, string $email, array $fields, array $allListings): Response
    {
        $db      = $this->app->getDatabase();
        $config  = $this->app->getConfig();
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $memberRepo   = new MemberRepo($db, $config);
        $fieldRepo    = new FieldRepo($db, $config);
        $activityRepo = new ActivityRepo($db);

        $member = $memberRepo->getByEmail($listing->dbprefix, $email);

        if ($member === null) {
            return Response::notFound('Member not found.');
        }

        $newEmail = trim((string) $request->post('email', $email));
        $name     = trim((string) $request->post('name', ''));
        $url      = trim((string) $request->post('url', ''));
        $country  = trim((string) $request->post('country', ''));
        $showurl  = $request->post('showurl') === '1';

        $currentStatus = $member->approved ? 'approved' : ($member->rejected ? 'rejected' : 'pending');
        $status        = (string) $request->post('status', $currentStatus);
        if (!in_array($status, ['approved', 'pending', 'rejected'], true)) {
            $status = $currentStatus;
        }

        $v = new Validator(['name' => $name, 'url' => $url, 'email' => $newEmail, 'country' => $country]);
        // The same limits as the other forms, but only on what's being changed, so editing
        // a website doesn't force shortening a long name that came in with an import.
        // Tidying stray spaces off a saved value isn't changing it.
        $nameRules = $v->field('name')->required();
        if ($name !== trim((string) $member->name)) {
            $nameRules->maxLength(100);
        }
        if ($country !== trim((string) $member->country)) {
            $v->field('country')->maxLength(100);
        }
        $v->field('email')->required()->email()->maxLength(255);
        if ($url !== '') {
            $v->field('url')->httpUrl()->maxLength(500);
        }

        $emailChanged = strtolower($newEmail) !== strtolower($email);
        if (!$v->fails() && $emailChanged && $memberRepo->getByEmail($listing->dbprefix, $newEmail) !== null) {
            $v->addFieldError('email', 'Another member in this listing already uses that email.');
        }

        // Where each extra answer goes, worked out before anything is written.
        // These inputs only ever post text, so anything else is an error.
        $answers = [];
        foreach ($fields as $field) {
            $raw = $request->post('field_' . $field->name, '');
            if (is_string($raw)) {
                $answers[$field->name] = trim($raw);
            } else {
                $v->addFieldError('field_' . $field->name, $field->displayName() . ": that answer isn't valid.");
            }
        }
        $extraValues = [];
        if ($fields !== []) {
            try {
                $placed      = FieldAnswers::place($fields, $fieldRepo->fieldColumns($listing->dbprefix, $fields), $answers);
                $extraValues = $placed['values'];
                foreach ($placed['unplaceable'] as $field) {
                    $v->addFieldError('field_' . $field->name, FieldAnswers::adminRefusal($field));
                }
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                error_log('[Luster] Edit Member: reading the member table for listing #' . $listingId . ' failed: ' . $e->getMessage());
                $v->addFieldError('fields', "Couldn't check this listing's member table because of a database error. Nothing was changed.");
            }
        }

        $updateData = [
            'email'   => $newEmail,
            'name'    => $name,
            'url'     => $url,
            'country' => $country,
            'showurl' => (int) $showurl,
        ];

        foreach ($extraValues as $column => $value) {
            $updateData[$column] = $value;
        }

        // Real member tables are often narrower than this form's own limits.
        if (!$v->fails()) {
            $tooLong = MemberWidths::tooLong($memberRepo, $listing, $updateData, 'Edit Member');
            if ($tooLong === null) {
                $v->addFieldError('fields', "Couldn't check this listing's member table because of a database error. Nothing was changed.");
            }
            foreach ($tooLong ?? [] as $column) {
                $field = MemberWidths::fieldFor($column, $fields);
                $v->addFieldError($field !== null ? 'field_' . $field->name : $column, MemberWidths::adminProblem($column, $fields));
            }
        }

        if ($v->fails()) {
            return $this->adminLayout('admin/members/edit.php', 'Edit Member', 'members', [
                'listing'      => $listing,
                'member'          => $member,
                'fields'          => $fields,
                'error'           => implode(' ', $v->allErrors()),
                'field_errors'    => $v->errors(),
                'success'         => '',
                'old'             => $request->postAll(),
                'all_listings' => $allListings,
                'supports_rejected_state' => $memberRepo->supportsRejectedState(),
            ], '', $this->memberBreadcrumbs($listing, $member->name));
        }

        if ($newEmail !== $email) {
            // Queued updates, link checks and reset links point at the member by
            // address, so they move with it. Other capitals count too, so they all match.
            $rekey = MemberEmailRekey::for($this->app)->run($listingId, $listing->dbprefix, $email, $updateData);

            if ($rekey['outcome'] === MemberEmailRekey::FAILED) {
                $session->set('lstr_flash_error', "Couldn't save this member because of a database error. Nothing was changed, so you can try again.");
                return Response::redirect($baseUrl . '/admin/members/' . $listingId . '/edit?email=' . urlencode($email));
            }
            if ($rekey['outcome'] === MemberEmailRekey::UNCONFIRMED || $rekey['outcome'] === MemberEmailRekey::UNRESOLVED) {
                $session->set('lstr_flash_error', $rekey['held'] > 0
                    ? "Luster couldn't confirm this save finished, so the member may already have some of these changes. Their queued requests are being held for you to check."
                    : "Luster couldn't confirm this save finished. Check this member's details, and make any changes you still want by hand.");
                return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
            }

            $email = $newEmail;
        } else {
            $memberRepo->update($listing->dbprefix, $email, $updateData);
        }
        if ($url !== '') {
            try {
                (new MemberLinkCheckRepo($db, $config))->upsertMember($listingId, $email, $name, $url);
            } catch (\Throwable) {}
        }

        // Status change, applied last since a 'rejected' choice deletes the
        // member outright on schemas with no separate rejected state (see
        // MemberRepo::supportsRejectedState()) — everything else above must
        // already be saved by the time that can happen.
        $deleted = false;
        if ($status !== $currentStatus) {
            if ($status === 'approved') {
                $memberRepo->approve($listing->dbprefix, $email);
            } elseif ($status === 'pending') {
                $memberRepo->setPending($listing->dbprefix, $email);
            } else { // 'rejected'
                $deleted = MemberRemoval::for($this->app)->reject($listingId, $listing->dbprefix, $email);
            }
        }

        (new ListingSettingsRepo($db))->touchLastUpdated($listingId);

        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            'member.edit',
            $deleted
                ? "Edited member {$email} in listing #{$listingId} and rejected (removed, no rejected state on this schema)"
                : "Edited member {$email} in listing #{$listingId}",
            $request->ip(),
        );

        $session->set('lstr_flash_success', $deleted ? 'Member updated and rejected (removed).' : 'Member updated.');
        return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/approve
    // -----------------------------------------------------------------------

    /**
     * Approves a single pending member and sends a confirmation email if enabled.
     */
    public function approve(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $email        = trim((string) $request->post('member_email', ''));

        return $this->singleAction($listingId, $email, 'approve', $request);
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/reject
    // -----------------------------------------------------------------------

    /**
     * Rejects (removes) a pending member without sending a notification email.
     */
    public function reject(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $email        = trim((string) $request->post('member_email', ''));

        return $this->singleAction($listingId, $email, 'reject', $request);
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/delete
    // -----------------------------------------------------------------------

    /**
     * Permanently deletes an approved or pending member from the member table.
     */
    public function deleteMember(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $email        = trim((string) $request->post('member_email', ''));

        return $this->singleAction($listingId, $email, 'delete', $request);
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/merge
    // -----------------------------------------------------------------------

    /**
     * Merges two member records by deleting the duplicate (secondary) email.
     * The primary member being edited is kept unchanged. Both must belong to
     * the same listing.
     */
    public function merge(Request $request, array $params): Response
    {
        $listingId    = (int) ($params['id'] ?? 0);
        $primaryEmail = trim((string) $request->post('member_email',   ''));
        $dupeEmail    = trim((string) $request->post('duplicate_email', ''));

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $listingRepo = new ListingRepo($db, $config);
        $memberRepo  = new MemberRepo($db, $config);
        $activityRepo = new ActivityRepo($db);

        $listing = $listingRepo->getById($listingId);
        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $refused = $this->refuseWithoutMemberTable($listing, $memberRepo);
        if ($refused !== null) {
            return $refused;
        }

        $redirectEdit = $baseUrl . '/admin/members/' . $listingId
            . '/edit?email=' . urlencode($primaryEmail);

        if ($primaryEmail === '' || $dupeEmail === '') {
            $session->set('lstr_flash_error', 'Both emails are required for a merge.');
            return Response::redirect($redirectEdit);
        }

        if (strtolower($primaryEmail) === strtolower($dupeEmail)) {
            $session->set('lstr_flash_error', 'The primary and duplicate email must be different.');
            return Response::redirect($redirectEdit);
        }

        try {
            $problem = $this->app->getMemberAddressLock()->run(
                [[$listingId, $primaryEmail], [$listingId, $dupeEmail]],
                function () use ($memberRepo, $listing, $listingId, $primaryEmail, $dupeEmail): ?string {
                    // Verify both members exist
                    $primary = $memberRepo->getByEmail($listing->dbprefix, $primaryEmail);
                    if ($primary === null) {
                        return 'Primary member not found.';
                    }

                    $duplicate = $memberRepo->getByEmail($listing->dbprefix, $dupeEmail);
                    if ($duplicate === null) {
                        return 'Duplicate member "' . $dupeEmail . '" not found in this listing.';
                    }

                    // Carry over the earlier join date before deleting — otherwise a
                    // duplicate that actually joined first would silently lose its date
                    // the moment its row is discarded.
                    if ($duplicate->added !== '' && ($primary->added === '' || $duplicate->added < $primary->added)) {
                        $memberRepo->update($listing->dbprefix, $primaryEmail, ['added' => $duplicate->added]);
                    }

                    // Delete the duplicate, along with anything it had queued
                    MemberRemoval::for($this->app)->remove($listingId, $listing->dbprefix, $dupeEmail);

                    return null;
                },
            );
        } catch (MemberAddressBusy) {
            $problem = MemberAddressBusy::MESSAGE;
        } catch (MemberStorageUnavailable $e) {
            $problem = MemberStorageUnavailable::refusal($e->table);
        }
        if ($problem !== null) {
            $session->set('lstr_flash_error', $problem);
            return Response::redirect($redirectEdit);
        }

        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            'member.merge',
            'Merged duplicate member ' . $dupeEmail . ' into ' . $primaryEmail
                . ' in listing #' . $listingId . ' (' . $listing->title . ')',
            $request->ip(),
        );

        $session->set(
            'lstr_flash_success',
            'Duplicate member "' . $dupeEmail . '" removed. "' . $primaryEmail . '" retained. Any update requests it had queued were removed too.',
        );
        return Response::redirect($baseUrl . '/admin/members/' . $listingId
            . '/edit?email=' . urlencode($primaryEmail));
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/bulk
    // -----------------------------------------------------------------------

    /**
     * Handles per-listing bulk member actions: approve, pending, reject,
     * delete, and email_selected. The email_selected action stashes the chosen
     * email addresses in the session and redirects to the email-selected composer.
     */
    public function bulk(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo = new ListingRepo($db, $config);
        $memberRepo     = new MemberRepo($db, $config);
        $activityRepo   = new ActivityRepo($db);

        $listing = $listingRepo->getById($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $refused = $this->refuseWithoutMemberTable($listing, $memberRepo);
        if ($refused !== null) {
            return $refused;
        }

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $action    = (string) $request->post('bulk_action', '');
        $selectAll = $request->post('select_all', '0') === '1';

        if ($selectAll) {
            $saStatus = trim((string) $request->post('sa_filter_status', 'all'));
            $saSearch = trim((string) $request->post('sa_filter_search', ''));
            $emails   = $memberRepo->getAllEmailsByFilter($listing->dbprefix, $saStatus, $saSearch);
        } else {
            $emails = (array) $request->post('emails', []);
            $emails = array_filter(array_map('trim', $emails));
        }

        if (empty($emails) || !in_array($action, ['approve', 'pending', 'reject', 'delete', 'email_selected'], true)) {
            $session->set('lstr_flash_error', 'No members selected or invalid action.');
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
        }

        if ($action === 'email_selected') {
            $session->set('lstr_selected_emails', array_values($emails));
            return Response::redirect($baseUrl . '/admin/members/' . $listingId . '/email-selected');
        }

        $mailer   = new Mailer($this->app->getConfig());
        $siteName = (string) $config->get('site_name', 'Luster');

        $count = 0;
        $busy  = 0;
        foreach ($emails as $email) {
            if ($email === '') {
                continue;
            }

            try {
                match ($action) {
                    'approve' => $memberRepo->approve($listing->dbprefix, $email),
                    'pending' => $memberRepo->setPending($listing->dbprefix, $email),
                    'reject'  => MemberRemoval::for($this->app)->reject($listingId, $listing->dbprefix, $email),
                    'delete'  => MemberRemoval::for($this->app)->remove($listingId, $listing->dbprefix, $email),
                };
            } catch (MemberAddressBusy) {
                $busy++;
                continue;
            } catch (MemberStorageUnavailable $e) {
                // Only if the table went away after the check above: stop, nothing more is tried.
                $session->set('lstr_flash_error', MemberStorageUnavailable::refusal($e->table) . ($count > 0 ? " {$count} member(s) were done before that." : ''));
                return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
            }

            // Sync member link check snapshot (best-effort)
            if (in_array($action, ['reject', 'delete'], true)) {
                try {
                    (new MemberLinkCheckRepo($db, $config))->removeMember($listingId, $email);
                } catch (\Throwable) {}
            }

            // Approval email — mirrors the single-action path (best-effort)
            if ($action === 'approve') {
                $member = $memberRepo->getByEmail($listing->dbprefix, $email);
                if ($member !== null) {
                    if (($member->url ?? '') !== '') {
                        try {
                            (new MemberLinkCheckRepo($db, $config))->upsertMember($listingId, $member->email, $member->name, $member->url);
                        } catch (\Throwable) {}
                    }
                    try {
                        $cfg       = $this->app->getConfig();
                        $emailRepo = new EmailTemplateRepo($db);
                        $_lsr      = new ListingSettingsRepo($db);
                        $_es       = $_lsr->getResolvedEmbedSettings($listingId);
                        $tokens    = EmailTemplateRepo::buildTokens(
                            listingName:    $listing->title,
                            listingUrl:     $listing->url,
                            siteName:       (string) $cfg->get('site_name', 'Luster'),
                            listingSubject: $listing->subject,
                            ownerName:      (string) $cfg->get('owner_name', ''),
                            ownerEmail:     (string) $cfg->get('owner_email', ''),
                            fanName:        $member->name,
                            fanEmail:       $member->email,
                            listingEmail:   $listing->email,
                            formUrlJoin:    (string) $_es['form_url_join'],
                            formUrlUpdate:  (string) $_es['form_url_update'],
                            formUrlReset:   (string) $_es['form_url_reset'],
                            listingType:    $_lsr->getListingType($listingId),
                        );
                        [$subject, $body] = $emailRepo->resolveForListing($listingId, EmailTemplateRepo::TYPE_APPROVE, $tokens);
                        if ($subject !== '') { $mailer->send($member->email, $member->name, $subject, $body); }
                    } catch (\Throwable $e) {
                        error_log('[Luster] Bulk approve email failed for ' . $email . ': ' . $e->getMessage());
                    }
                }
            }

            $count++;
        }

        // Touch last_updated when at least one member was approved
        if ($count > 0 && $action === 'approve') {
            (new ListingSettingsRepo($db))->touchLastUpdated($listingId);
        }

        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            "member.bulk_{$action}",
            "Bulk {$action}: {$count} member(s) in listing #{$listingId}",
            $request->ip(),
        );

        $session->set('lstr_flash_success', "Bulk {$action}: {$count} member(s) processed." . ($busy > 0 ? " {$busy} couldn't be done just now. Try them again in a moment." : ''));

        $pendingUpdateRepo = new PendingUpdateRepo($db);
        $from = (string) $request->post('from', '');
        if ($from === 'overview') {
            $allListings   = $listingRepo->getAll();
            $globalPending = $pendingUpdateRepo->countAll();
            foreach ($allListings as $fl) {
                if ($memberRepo->hasTable($fl->dbprefix)) {
                    $globalPending += $memberRepo->countPending($fl->dbprefix);
                }
            }
            $redirectStatus = $globalPending > 0 ? 'pending' : 'all';
            return Response::redirect($baseUrl . '/admin/members?status=' . $redirectStatus);
        }
        $remaining      = $memberRepo->countPending($listing->dbprefix) + $pendingUpdateRepo->countByListing($listingId);
        $redirectStatus = $remaining > 0 ? 'pending' : 'all';
        return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=' . $redirectStatus);
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/approve-all-pending
    // -----------------------------------------------------------------------

    /**
     * Approves all pending members for a single listing in one operation,
     * sending an approval email for each. Touches the listing's last_updated
     * date after all approvals complete.
     */
    public function approveAllPending(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo  = new ListingRepo($db, $config);
        $memberRepo   = new MemberRepo($db, $config);
        $activityRepo = new ActivityRepo($db);

        $listing = $listingRepo->getById($listingId);

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $refused = $this->refuseWithoutMemberTable($listing, $memberRepo);
        if ($refused !== null) {
            return $refused;
        }

        $pending = $memberRepo->getPending($listing->dbprefix);

        if (empty($pending)) {
            $session->set('lstr_flash_error', 'No pending members to approve.');
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
        }

        $mailer    = new Mailer($config);
        $emailRepo = new EmailTemplateRepo($db);
        $_lsr      = new ListingSettingsRepo($db);
        $_es       = $_lsr->getResolvedEmbedSettings($listingId);
        $_lt       = $_lsr->getListingType($listingId);
        $count     = 0;

        foreach ($pending as $member) {
            $memberRepo->approve($listing->dbprefix, $member->email);

            if (($member->url ?? '') !== '') {
                try {
                    (new MemberLinkCheckRepo($db, $config))->upsertMember($listingId, $member->email, $member->name, $member->url);
                } catch (\Throwable) {}
            }

            try {
                $tokens    = EmailTemplateRepo::buildTokens(
                    listingName:    $listing->title,
                    listingUrl:     $listing->url,
                    siteName:       (string) $config->get('site_name', 'Luster'),
                    listingSubject: $listing->subject,
                    ownerName:      (string) $config->get('owner_name', ''),
                    ownerEmail:     (string) $config->get('owner_email', ''),
                    fanName:        $member->name,
                    fanEmail:       $member->email,
                    listingEmail:   $listing->email,
                    formUrlJoin:    (string) $_es['form_url_join'],
                    formUrlUpdate:  (string) $_es['form_url_update'],
                    formUrlReset:   (string) $_es['form_url_reset'],
                    listingType:    $_lt,
                );
                [$subject, $body] = $emailRepo->resolveForListing($listingId, EmailTemplateRepo::TYPE_APPROVE, $tokens);
                if ($subject !== '') { $mailer->send($member->email, $member->name, $subject, $body); }
            } catch (\Throwable $e) {
                error_log('[Luster] Approve-all email failed for ' . $member->email . ': ' . $e->getMessage());
            }

            $count++;
        }

        (new ListingSettingsRepo($db))->touchLastUpdated($listingId);

        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            'member.approve_all_pending',
            "Approved all {$count} pending member(s) in listing #{$listingId} ({$listing->title})",
            $request->ip(),
        );

        $session->set('lstr_flash_success', "Approved {$count} pending member" . ($count !== 1 ? 's' : '') . '.');
        return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/approve-all-overview
    //
    // Approves every pending new member across all listings AND every pending
    // member update. Sends approval/update emails best-effort for each.
    // -----------------------------------------------------------------------

    /**
     * Approves every pending new member across all listings AND every pending
     * member update in a single operation. Sends approval/update confirmation
     * emails best-effort for each. Logs aggregate counts to the activity log.
     */
    public function approveAllOverview(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo       = new ListingRepo($db, $config);
        $memberRepo        = new MemberRepo($db, $config);
        $settingsRepo      = new ListingSettingsRepo($db);
        $pendingUpdateRepo = new PendingUpdateRepo($db);
        $emailTemplateRepo = new EmailTemplateRepo($db);
        $activityRepo      = new ActivityRepo($db);
        $mailer            = new Mailer($config);

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $approvedMembers = 0;
        $approvedUpdates = 0;

        // --- 1. Approve all pending new members
        foreach ($listingRepo->getAll() as $fl) {
            if (!$memberRepo->hasTable($fl->dbprefix)) {
                continue;
            }

            $pending     = $memberRepo->getPending($fl->dbprefix);
            $listingCount = 0;

            foreach ($pending as $member) {
                $memberRepo->approve($fl->dbprefix, $member->email);
                $listingCount++;

                if (($member->url ?? '') !== '') {
                    try {
                        (new MemberLinkCheckRepo($db, $config))->upsertMember((int) $fl->id, $member->email, $member->name, $member->url);
                    } catch (\Throwable) {}
                }

                try {
                    $_es    = $settingsRepo->getResolvedEmbedSettings((int) $fl->id);
                    $tokens = EmailTemplateRepo::buildTokens(
                        listingName:    $fl->title,
                        listingUrl:     $fl->url,
                        siteName:       (string) $config->get('site_name', 'Luster'),
                        listingSubject: $fl->subject,
                        ownerName:      (string) $config->get('owner_name', ''),
                        ownerEmail:     (string) $config->get('owner_email', ''),
                        fanName:        $member->name,
                        fanEmail:       $member->email,
                        listingEmail:   $fl->email,
                        formUrlJoin:    (string) $_es['form_url_join'],
                        formUrlUpdate:  (string) $_es['form_url_update'],
                        formUrlReset:   (string) $_es['form_url_reset'],
                        listingType:    $settingsRepo->getListingType((int) $fl->id),
                    );
                    [$subject, $body] = $emailTemplateRepo->resolveForListing(
                        (int) $fl->id,
                        EmailTemplateRepo::TYPE_APPROVE,
                        $tokens,
                    );
                    if ($subject !== '') { $mailer->send($member->email, $member->name, $subject, $body); }
                } catch (\Throwable $e) {
                    error_log('[Luster] approve-all-overview email failed for ' . $member->email . ': ' . $e->getMessage());
                }
            }

            if ($listingCount > 0) {
                $settingsRepo->touchLastUpdated((int) $fl->id);
                $approvedMembers += $listingCount;
            }
        }

        // --- 2. Approve all pending member updates, oldest first
        $updateTally     = QueuedUpdateApplier::for($this->app)->applyAll($pendingUpdateRepo->idsOldestFirst(), true);
        $approvedUpdates = $updateTally['applied'] ?? 0;
        $stopped         = isset($updateTally['unresolved']);

        // After a transaction that can't be closed, nothing more goes near the database.
        if (!$stopped) {
            $activityRepo->log(
                (int) $session->get('lstr_admin_id'),
                'member.approve_all_overview',
                "Approved all pending across all listings: {$approvedMembers} new member(s), {$approvedUpdates} update(s)",
                $request->ip(),
            );
        }

        $parts = [];
        if ($approvedMembers > 0) {
            $parts[] = "{$approvedMembers} new member" . ($approvedMembers !== 1 ? 's' : '');
        }
        if ($approvedUpdates > 0) {
            $parts[] = "{$approvedUpdates} pending update" . ($approvedUpdates !== 1 ? 's' : '');
        }
        $notes = QueuedUpdateApplier::batchNotes($updateTally);

        if (empty($parts) && $notes !== '') {
            $session->set('lstr_flash_error', 'Pending updates: ' . $notes);
            return Response::redirect($baseUrl . '/admin/members');
        }

        $msg = empty($parts) ? 'Nothing pending to approve.' : 'Approved: ' . implode(' and ', $parts) . '.';
        if ($notes !== '') {
            $msg .= ' Pending updates: ' . $notes;
        }

        $session->set($stopped ? 'lstr_flash_error' : 'lstr_flash_success', $msg);
        return Response::redirect($baseUrl . '/admin/members');
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/pending-bulk
    //
    // Cross-listing bulk approve/reject for the unified pending table.
    // Checkbox values are encoded as "{listingId}:{email}".
    // -----------------------------------------------------------------------

    /**
     * Cross-listing bulk approve or reject for the unified pending members table.
     * Checkbox values are encoded as '{listingId}:{email}' strings and grouped
     * by listing for efficient processing.
     */
    public function pendingBulk(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $session      = $this->app->getSession();
        $baseUrl      = $this->app->getBaseUrl();
        $action       = (string) $request->post('action', '');
        $raw          = (array)  $request->post('items', []);

        if (!in_array($action, ['approve', 'reject'], true) || empty($raw)) {
            $session->set('lstr_flash_error', 'No members selected or invalid action.');
            return Response::redirect($baseUrl . '/admin/members?status=pending');
        }

        $listingRepo  = new ListingRepo($db, $config);
        $memberRepo   = new MemberRepo($db, $config);
        $settingsRepo = new ListingSettingsRepo($db);
        $activityRepo = new ActivityRepo($db);
        $mailer       = new Mailer($config);

        // Group by listing ID
        $byListing = [];
        foreach ($raw as $item) {
            $parts = explode(':', (string) $item, 2);
            if (count($parts) !== 2) { continue; }
            [$lid, $email] = $parts;
            $lid = (int) $lid;
            if ($lid > 0 && $email !== '') {
                $byListing[$lid][] = $email;
            }
        }

        $count   = 0;
        $busy    = 0;
        $noTable = 0;
        foreach ($byListing as $listingId => $emails) {
            $listing = $listingRepo->getById($listingId);
            if ($listing === null) { continue; }
            // Checked before anything, because a rejection removes the requests first.
            if (!$memberRepo->hasTable($listing->dbprefix)) {
                $noTable += count($emails);
                continue;
            }

            foreach ($emails as $email) {
                if ($action === 'approve') {
                    $memberRepo->approve($listing->dbprefix, $email);

                    $member = $memberRepo->getByEmail($listing->dbprefix, $email);
                    if ($member !== null) {
                        try {
                            $emailRepo = new EmailTemplateRepo($db);
                            $_es       = (new ListingSettingsRepo($db))->getResolvedEmbedSettings($listingId);
                            $tokens    = EmailTemplateRepo::buildTokens(
                                listingName:    $listing->title,
                                listingUrl:     $listing->url,
                                siteName:       (string) $config->get('site_name', 'Luster'),
                                listingSubject: $listing->subject,
                                ownerName:      (string) $config->get('owner_name', ''),
                                ownerEmail:     (string) $config->get('owner_email', ''),
                                fanName:        $member->name,
                                fanEmail:       $member->email,
                                listingEmail:   $listing->email,
                                formUrlJoin:    (string) $_es['form_url_join'],
                                formUrlUpdate:  (string) $_es['form_url_update'],
                                formUrlReset:   (string) $_es['form_url_reset'],
                                listingType:    $settingsRepo->getListingType($listingId),
                            );
                            [$subj, $body] = $emailRepo->resolveForListing($listingId, EmailTemplateRepo::TYPE_APPROVE, $tokens);
                            if ($subj !== '') { $mailer->send($member->email, $member->name, $subj, $body); }
                        } catch (\Throwable) {}
                    }
                } else {
                    try {
                        MemberRemoval::for($this->app)->remove($listingId, $listing->dbprefix, $email);
                    } catch (MemberAddressBusy) {
                        $busy++;
                        continue;
                    } catch (MemberStorageUnavailable) {
                        $noTable++;
                        continue;
                    }
                }
                $count++;
            }

            if ($action === 'approve') {
                $settingsRepo->touchLastUpdated($listingId);
            }
        }

        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            'member.pending_bulk_' . $action,
            "Cross-listing pending bulk {$action}: {$count} member(s)",
            $request->ip(),
        );

        $label = $action === 'approve' ? "Approved {$count} member(s)." : "Rejected {$count} member(s).";
        if ($busy > 0) {
            $label .= " {$busy} couldn't be done just now. Try them again in a moment.";
        }
        if ($noTable > 0) {
            $label .= " Skipped {$noTable} because their listing has no member table, so nothing was changed for them.";
        }
        $session->set('lstr_flash_success', $label);

        $allListings   = $listingRepo->getAll();
        $globalPending = (new PendingUpdateRepo($db))->countAll();
        foreach ($allListings as $fl) {
            if ($memberRepo->hasTable($fl->dbprefix)) {
                $globalPending += $memberRepo->countPending($fl->dbprefix);
            }
        }
        $redirectStatus = $globalPending > 0 ? 'pending' : 'all';
        return Response::redirect($baseUrl . '/admin/members?status=' . $redirectStatus);
    }

    // -----------------------------------------------------------------------
    // GET /admin/members/{id}/export
    // -----------------------------------------------------------------------

    /**
     * Streams approved members for a single listing as a CSV file download,
     * including all custom additional-field columns.
     */
    public function export(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo = new ListingRepo($db, $config);
        $memberRepo     = new MemberRepo($db, $config);
        $fieldRepo      = new FieldRepo($db, $config);

        $listing = $listingRepo->getById($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $refused = $this->refuseWithoutMemberTable($listing, $memberRepo, true);
        if ($refused !== null) {
            return $refused;
        }

        $members = $memberRepo->getApproved($listing->dbprefix);
        $fields  = $fieldRepo->getFieldsForListing($listingId);

        // Build CSV in memory
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return Response::serverError('Could not open temp stream for CSV export.');
        }

        // Header row
        $headerRow = ['name', 'email', 'url', 'country', 'added'];
        foreach ($fields as $field) {
            $headerRow[] = $field->name;
        }
        fputcsv($handle, $headerRow);

        // Data rows
        foreach ($members as $m) {
            $row = [
                $m->name,
                $m->email,
                $m->url,
                $m->country,
                $m->added,
            ];
            $answers = $m->answers($fields);
            foreach ($fields as $field) {
                $row[] = $answers[$field->name] ?? '';
            }
            fputcsv($handle, $row);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = 'members_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($listing->title)) . '.csv';

        return Response::csv((string) $csv, $filename);
    }

    /**
     * Streams all pending members across every listing as a single CSV file
     * download. Includes the listing title alongside each member row.
     */
    public function exportPending(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo = new ListingRepo($db, $config);
        $memberRepo     = new MemberRepo($db, $config);

        $all    = $listingRepo->getAll();
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, ['Listing', 'Name', 'Email', 'Country', 'URL']);

        foreach ($all as $fl) {
            if (!$memberRepo->hasTable($fl->dbprefix)) {
                continue;
            }

            foreach ($memberRepo->getPending($fl->dbprefix) as $m) {
                fputcsv($handle, [$fl->title, $m->name, $m->email, $m->country, $m->url]);
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return Response::csv((string) $csv, 'pending_members.csv');
    }

    // -----------------------------------------------------------------------
    // Shared helpers
    // -----------------------------------------------------------------------

    /**
     * Executes a single approve / reject / delete action and redirects.
     */
    private function singleAction(int $listingId, string $email, string $action, Request $request): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo = new ListingRepo($db, $config);
        $memberRepo     = new MemberRepo($db, $config);
        $activityRepo   = new ActivityRepo($db);

        $listing = $listingRepo->getById($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $refused = $this->refuseWithoutMemberTable($listing, $memberRepo);
        if ($refused !== null) {
            return $refused;
        }

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($email === '') {
            $session->set('lstr_flash_error', 'No member email provided.');
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
        }

        try {
            match ($action) {
                'approve' => $memberRepo->approve($listing->dbprefix, $email),
                'pending' => $memberRepo->setPending($listing->dbprefix, $email),
                'reject'  => MemberRemoval::for($this->app)->reject($listingId, $listing->dbprefix, $email),
                'delete'  => MemberRemoval::for($this->app)->remove($listingId, $listing->dbprefix, $email),
            };
        } catch (MemberAddressBusy) {
            $session->set('lstr_flash_error', MemberAddressBusy::MESSAGE);
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
        } catch (MemberStorageUnavailable $e) {
            $session->set('lstr_flash_error', MemberStorageUnavailable::refusal($e->table));
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=all');
        }

        // Sync member link check snapshot (best-effort)
        if (in_array($action, ['reject', 'delete'], true)) {
            try {
                (new MemberLinkCheckRepo($db, $config))->removeMember($listingId, $email);
            } catch (\Throwable) {}
        }

        // Touch last_updated when a member is approved (signals listing activity)
        if ($action === 'approve') {
            (new ListingSettingsRepo($db))->touchLastUpdated($listingId);

            // Approval email (best-effort)
            $member = $memberRepo->getByEmail($listing->dbprefix, $email);
            if ($member !== null) {
                if (($member->url ?? '') !== '') {
                    try {
                        (new MemberLinkCheckRepo($db, $config))->upsertMember($listingId, $member->email, $member->name, $member->url);
                    } catch (\Throwable) {}
                }
                $this->sendApprovalEmail($listing, $member);
            }
        }

        $actionPastTense = match ($action) {
            'approve' => 'Approved',
            'reject'  => 'Rejected',
            'delete'  => 'Deleted',
        };

        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            "member.{$action}",
            "{$actionPastTense} member {$email} in listing #{$listingId}",
            $request->ip(),
        );

        $label = match ($action) {
            'approve' => 'Member approved.',
            'reject'  => 'Member rejected and removed.',
            'delete'  => 'Member deleted.',
        };

        $session->set('lstr_flash_success', $label);

        $pendingUpdateRepo = new PendingUpdateRepo($db);
        $fromGlobal        = $request->post('_from_global', '') === '1';

        if ($fromGlobal) {
            $allListings   = (new ListingRepo($db, $config))->getAll();
            $globalPending = $pendingUpdateRepo->countAll();
            foreach ($allListings as $fl) {
                if ($memberRepo->hasTable($fl->dbprefix)) {
                    $globalPending += $memberRepo->countPending($fl->dbprefix);
                }
            }
            $redirectStatus = $globalPending > 0 ? 'pending' : 'all';
            return Response::redirect($baseUrl . '/admin/members?status=' . $redirectStatus);
        }

        $remaining      = $memberRepo->countPending($listing->dbprefix) + $pendingUpdateRepo->countByListing($listingId);
        $redirectStatus = $remaining > 0 ? 'pending' : 'all';
        return Response::redirect($baseUrl . '/admin/members?listing_id=' . $listingId . '&status=' . $redirectStatus);
    }

    /**
     * Sends one member the approval email (the Approve button and Add Member)
     * and says how it went: 'sent', 'disabled' (the template is turned off, so
     * nothing went out) or 'failed' (logged). Best-effort: never throws.
     */
    private function sendApprovalEmail(Listing $listing, Member $member): string
    {
        try {
            $db       = $this->app->getDatabase();
            $cfg      = $this->app->getConfig();
            $settings = new ListingSettingsRepo($db);
            $embed    = $settings->getResolvedEmbedSettings($listing->id);
            $tokens   = EmailTemplateRepo::buildTokens(
                listingName:    $listing->title,
                listingUrl:     $listing->url,
                siteName:       (string) $cfg->get('site_name', 'Luster'),
                listingSubject: $listing->subject,
                ownerName:      (string) $cfg->get('owner_name', ''),
                ownerEmail:     (string) $cfg->get('owner_email', ''),
                fanName:        $member->name,
                fanEmail:       $member->email,
                fanUrl:         $member->url,
                fanCountry:     $member->country,
                resetUrl:       $this->resetPageUrl($listing, $settings, $embed),
                listingEmail:   $listing->email,
                formUrlJoin:    (string) $embed['form_url_join'],
                formUrlUpdate:  (string) $embed['form_url_update'],
                formUrlReset:   (string) $embed['form_url_reset'],
                listingType:    $settings->getListingType($listing->id),
            );
            [$subject, $body] = (new EmailTemplateRepo($db))->resolveForListing($listing->id, EmailTemplateRepo::TYPE_APPROVE, $tokens);
            if ($subject === '') {
                return 'disabled';
            }
            (new Mailer($cfg))->send($member->email, $member->name, $subject, $body);
            return 'sent';
        } catch (\Throwable $e) {
            error_log('[Luster] Approve email failed: ' . $e->getMessage());
            return 'failed';
        }
    }

    /**
     * Sends a member Add Member saved as Pending the join email, the same one
     * the public join form sends, password included. Returns 'sent',
     * 'disabled' or 'failed' like sendApprovalEmail().
     */
    private function sendJoinEmail(Listing $listing, Member $member, string $rawPassword): string
    {
        try {
            $db       = $this->app->getDatabase();
            $cfg      = $this->app->getConfig();
            $settings = new ListingSettingsRepo($db);
            $embed    = $settings->getResolvedEmbedSettings($listing->id);
            $globals  = $settings->getGlobalFormUrlDefaults();
            $tokens   = EmailTemplateRepo::buildTokens(
                listingName:    $listing->title,
                listingUrl:     $listing->url,
                siteName:       (string) $cfg->get('site_name', 'Luster'),
                listingSubject: $listing->subject,
                ownerName:      (string) $cfg->get('owner_name', ''),
                ownerEmail:     (string) $cfg->get('owner_email', ''),
                fanName:        $member->name,
                fanEmail:       $member->email,
                fanUrl:         $member->url,
                fanCountry:     $member->country,
                resetUrl:       $this->resetPageUrl($listing, $settings, $embed),
                fanPassword:    $rawPassword,
                listingEmail:   $listing->email,
                formUrlJoin:    (string) ($embed['form_url_join']   ?: $globals['form_url_join']),
                formUrlUpdate:  (string) ($embed['form_url_update'] ?: $globals['form_url_update']),
                formUrlReset:   (string) ($embed['form_url_reset']  ?: $globals['form_url_reset']),
                listingType:    $settings->getListingType($listing->id),
            );
            [$subject, $body] = (new EmailTemplateRepo($db))->resolveForListing($listing->id, EmailTemplateRepo::TYPE_JOIN, $tokens);
            if ($subject === '') {
                return 'disabled';
            }
            (new Mailer($cfg))->send($member->email, $member->name, $subject, $body);
            return 'sent';
        } catch (\Throwable $e) {
            error_log('[Luster] Join email failed: ' . $e->getMessage());
            return 'failed';
        }
    }

    /**
     * The listing's Reset Password page for {reset_url}, found the way the
     * join form finds it. The member asks for a link there once approved.
     *
     * @param array<string, mixed> $embed getResolvedEmbedSettings() for the listing
     */
    private function resetPageUrl(Listing $listing, ListingSettingsRepo $settings, array $embed): string
    {
        return ListingFormUrlResolver::resolve(
            (string) ($embed['form_url_reset'] ?? ''),
            $listing->url,
            $settings->getGlobalFormUrlDefaults()['form_url_reset'],
        );
    }

    // -----------------------------------------------------------------------
    // GET /admin/members/settings
    // -----------------------------------------------------------------------

    /**
     * Renders the member display settings page (members per page, etc.).
     */
    public function indexSettings(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        return $this->adminLayout('admin/members/settings.php', 'Members Settings', 'members', [
            'cfg'     => $this->app->getConfig()->all(),
            'success' => $success,
            'error'   => $error,
        ], '', [
            $this->crumb('Members', $this->adminUrl('/admin/members')),
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/settings
    // -----------------------------------------------------------------------

    /**
     * Saves member display settings (per_page) to config/app.php.
     * The 'reset_defaults' POST flag restores the built-in default of 25.
     */
    public function saveSettings(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($request->post('reset_defaults') === '1') {
            $perPage = 25;
            $msg     = 'Settings reset to defaults.';
        } else {
            $perPage = max(5, min(200, (int) $request->post('per_page', 25)));
            $msg     = 'Settings saved successfully.';
        }

        $updated             = $this->app->getConfig()->all();
        $updated['per_page'] = $perPage;

        try {
            $this->writeConfig($updated);
        } catch (\RuntimeException $e) {
            $session->set('lstr_flash_error', 'Could not save settings: ' . $e->getMessage());
            return Response::redirect($baseUrl . '/admin/members/settings');
        }

        $activityRepo = new ActivityRepo($this->app->getDatabase());
        $activityRepo->log(
            (int) $session->get('lstr_admin_id'),
            'members.settings.save',
            'Members display settings updated',
            $request->ip(),
        );

        $session->set('lstr_flash_success', $msg);
        return Response::redirect($baseUrl . '/admin/members/settings');
    }

    /**
     * Renders the single-member email composer, pre-populated with the member's
     * name and contact details. Supports saved email template load/save.
     */
    public function emailMemberForm(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();
        $id     = (int) $params['id'];

        $listingRepo = new ListingRepo($db, $config);
        $listing     = $listingRepo->getById($id);

        if ($listing === null) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/members');
        }

        $memberRepo = new MemberRepo($db, $config);
        $refused    = $this->refuseWithoutMemberTable($listing, $memberRepo, true);
        if ($refused !== null) {
            return $refused;
        }

        $email       = trim((string) $request->query('email', ''));
        $member      = $memberRepo->getByEmail($listing->dbprefix, $email);
        $savedEmails = (new \Luster\Repositories\SavedEmailRepo($db))->getAll();
        $baseUrl     = $this->app->getBaseUrl();
        $session       = $this->app->getSession();
        $csrf          = $this->app->getCSRF()->token();
        $fromEmail = (string) $config->get('owner_email', '');
        $fromName  = (string) $config->get('owner_name',  '');
        $flash_error   = $session->get('lstr_flash_error', '');
        $flash_success = $session->get('lstr_flash_success', '');
        $old           = (array) $session->get('lstr_email_old', []);
        $session->remove('lstr_flash_error');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_email_old');

        $referer = $request->header('referer') ?? $baseUrl . '/admin/members?listing_id=' . $id . '&status=all';

        return $this->adminLayout('admin/members/email.php', 'Email Member', 'members', [
            'listing'        => $listing,
            'listing_type'   => (new ListingSettingsRepo($db))->getListingType($id),
            'member_email'   => $email,
            'member_name'    => $member ? $member->name    : '',
            'member_url'     => $member ? $member->url     : '',
            'member_country' => $member ? $member->country : '',
            'from_email'     => $fromEmail,
            'from_name'      => $fromName,
            'site_name'      => (string) $config->get('site_name', ''),
            'saved_emails'   => $savedEmails,
            'csrf_token'     => $csrf,
            'base_url'       => $baseUrl,
            'error'          => $flash_error,
            'success'        => $flash_success,
            'old'            => $old,
            'referer'        => $referer,
        ], '', $this->memberBreadcrumbs($listing, $member ? $member->name : $email));
    }

    /**
     * Sends a one-off email to a single member with per-recipient token
     * substitution ({fan_name}, {listing_title}, etc.) applied to the subject
     * and body before delivery.
     */
    public function emailMemberSend(Request $request, array $params): Response
    {
        $config   = $this->app->getConfig();
        $id       = (int) $params['id'];
        $toEmail         = trim((string) $request->post('member_email', ''));
        $db              = $this->app->getDatabase();
        $listingRepo  = new ListingRepo($db, $config);
        $listing      = $listingRepo->getById($id);
        $flName          = $listing ? $listing->title : '';
        $suffix          = trim((string) $request->post('subject_suffix', ''));
        $subject         = $flName !== '' ? $flName . ': ' . $suffix : $suffix;
        $body            = trim((string) $request->post('body', ''));
        $baseUrl  = $this->app->getBaseUrl();
        $session  = $this->app->getSession();

        $redirectBack = $baseUrl . '/admin/members/' . $id . '/emailmember?email=' . urlencode($toEmail);

        if ($listing !== null) {
            $refused = $this->refuseWithoutMemberTable($listing, new MemberRepo($db, $config));
            if ($refused !== null) {
                return $refused;
            }
        }

        if ($subject === '' || $body === '') {
            $session->set('lstr_flash_error', 'Please fill in both the subject and message before sending.');
            $session->set('lstr_email_old', ['subject' => $suffix, 'body' => $body]);
            return Response::redirect($redirectBack);
        }

        $member = $listing !== null ? (new MemberRepo($db, $config))->getByEmail($listing->dbprefix, $toEmail) : null;

        $_es = $listing ? (new ListingSettingsRepo($db))->getResolvedEmbedSettings($id) : ['form_url_join' => '', 'form_url_update' => '', 'form_url_reset' => ''];
        $_formTokens = $listing ? EmailTemplateRepo::buildTokens(
            listingName: '', listingUrl: $listing->url, siteName: '',
            formUrlJoin: (string) $_es['form_url_join'], formUrlUpdate: (string) $_es['form_url_update'], formUrlReset: (string) $_es['form_url_reset'],
        ) : ['{join_url}' => '', '{update_url}' => '', '{form_url_reset}' => ''];

        $search  = ['{fan_name}', '{fan_email}', '{fan_url}', '{fan_country}',
                    '{listing_title}', '{listing_subject}', '{listing_type}', '{listing_url}', '{listing_email}',
                    '{join_url}', '{update_url}', '{form_url_reset}',
                    '{form_url_join}', '{form_url_update}',
                    '{site_name}', '{owner_name}', '{owner_email}'];
        $replace = [
            $member ? $member->name    : '',
            $toEmail,
            $member ? $member->url     : '',
            $member ? $member->country : '',
            $listing ? $listing->title   : '',
            $listing ? $listing->subject : '',
            $listing ? (new ListingSettingsRepo($db))->getListingType($id) : 'listing',
            $listing ? $listing->url     : '',
            $listing ? $listing->email   : '',
            $_formTokens['{join_url}'],
            $_formTokens['{update_url}'],
            $_formTokens['{form_url_reset}'],
            $_formTokens['{join_url}'],
            $_formTokens['{update_url}'],
            (string) $config->get('site_name', 'Luster'),
            (string) $config->get('owner_name', ''),
            (string) $config->get('owner_email', ''),
        ];

        $finalSubject = str_replace($search, $replace, $subject);
        $finalBody    = str_replace($search, $replace, $body);

        try {
            $mailer = new \Luster\Core\Mailer($config);
            $mailer->send($toEmail, $member ? $member->name : '', $finalSubject, $finalBody);
            $session->set('lstr_flash_success', 'Email sent successfully!');
        } catch (\RuntimeException $e) {
            $session->set('lstr_flash_error', 'The email could not be sent. Check that Owner Email is set in Settings and that your server supports outgoing mail.');
            $session->set('lstr_email_old', ['subject' => $suffix, 'body' => $body]);
        }

        return Response::redirect($redirectBack);
    }

    // -----------------------------------------------------------------------
    // GET /admin/members/{id}/email-selected
    // -----------------------------------------------------------------------

    /**
     * Renders the email-selected-members composer. The list of recipient
     * addresses is read from the session key 'lstr_selected_emails', which
     * is written by the bulk() action when 'email_selected' is chosen.
     */
    public function emailSelectedForm(Request $request, array $params): Response
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();
        $id     = (int) ($params['id'] ?? 0);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $listingRepo = new ListingRepo($db, $config);
        $listing     = $listingRepo->getById($id);

        if ($listing === null) {
            return Response::redirect($baseUrl . '/admin/members');
        }

        $refused = $this->refuseWithoutMemberTable($listing, new MemberRepo($db, $config), true);
        if ($refused !== null) {
            return $refused;
        }

        $selectedEmails = array_values(array_filter(array_map(
            'trim',
            (array) $session->get('lstr_selected_emails', []),
        )));
        $session->remove('lstr_selected_emails');

        if (empty($selectedEmails)) {
            $session->set('lstr_flash_error', 'No members selected for email.');
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $id . '&status=all');
        }

        $savedEmails = (new \Luster\Repositories\SavedEmailRepo($db))->getAll();
        $error   = (string) $session->get('lstr_flash_error', '');
        $success = (string) $session->get('lstr_flash_success', '');
        $old     = (array)  $session->get('lstr_email_old', []);
        $session->remove('lstr_flash_error');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_email_old');

        // Look up member names so chips can show "Name <email>"
        $memberRepo  = new MemberRepo($db, $config);
        $memberNames = [];
        foreach ($selectedEmails as $email) {
            $m = $memberRepo->getByEmail($listing->dbprefix, $email);
            $memberNames[$email] = $m ? $m->name : '';
        }

        return $this->adminLayout('admin/members/email-selected.php', 'Email Selected Members', 'members', [
            'listing'         => $listing,
            'selected_emails' => $selectedEmails,
            'member_names'    => $memberNames,
            'saved_emails'    => $savedEmails,
            'from_name'       => (string) $config->get('owner_name',  ''),
            'from_email'      => (string) $config->get('owner_email', ''),
            'owner_name'      => (string) $config->get('owner_name', ''),
            'owner_email'     => (string) $config->get('owner_email', ''),
            'site_name'       => (string) $config->get('site_name', 'Luster'),
            'error'           => $error,
            'success'         => $success,
            'old'             => $old,
        ], '', $this->memberBreadcrumbs($listing));
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/email-selected/send
    // -----------------------------------------------------------------------

    /**
     * Sends the composed email to each selected member with per-recipient token
     * substitution ({fan_name}, {listing_title}, etc.) applied individually.
     * Partial failures are reported without aborting remaining sends.
     */
    public function emailSelectedSend(Request $request, array $params): Response
    {
        $db      = $this->app->getDatabase();
        $config  = $this->app->getConfig();
        $id      = (int) ($params['id'] ?? 0);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $listingRepo = new ListingRepo($db, $config);
        $listing     = $listingRepo->getById($id);

        if ($listing === null) {
            return Response::redirect($baseUrl . '/admin/members');
        }

        $refused = $this->refuseWithoutMemberTable($listing, new MemberRepo($db, $config));
        if ($refused !== null) {
            return $refused;
        }

        $emails  = array_values(array_filter(array_map('trim', (array) $request->post('emails', []))));
        $subject = trim((string) $request->post('subject', ''));
        $body    = trim((string) $request->post('body', ''));

        if ($subject === '' || $body === '') {
            $session->set('lstr_flash_error', 'Subject and message are required.');
            $session->set('lstr_selected_emails', $emails);
            $session->set('lstr_email_old', ['subject' => $subject, 'body' => $body]);
            return Response::redirect($baseUrl . '/admin/members/' . $id . '/email-selected');
        }

        if (empty($emails)) {
            $session->set('lstr_flash_error', 'No recipients found.');
            return Response::redirect($baseUrl . '/admin/members?listing_id=' . $id . '&status=all');
        }

        $memberRepo  = new MemberRepo($db, $config);
        $siteName    = (string) $config->get('site_name', 'Luster');
        $ownerName   = (string) $config->get('owner_name', '');
        $ownerEmail  = (string) $config->get('owner_email', '');
        $mailer      = new Mailer($this->app->getConfig());

        $_es = (new ListingSettingsRepo($db))->getResolvedEmbedSettings($id);
        $_formTokens = EmailTemplateRepo::buildTokens(
            listingName: '', listingUrl: $listing->url, siteName: '',
            formUrlJoin: (string) $_es['form_url_join'], formUrlUpdate: (string) $_es['form_url_update'], formUrlReset: (string) $_es['form_url_reset'],
        );

        $sent   = 0;
        $failed = [];

        foreach ($emails as $email) {
            $member  = $memberRepo->getByEmail($listing->dbprefix, $email);
            $name    = $member ? $member->name    : '';
            $url     = $member ? $member->url     : '';
            $country = $member ? $member->country : '';

            $search  = ['{fan_name}', '{fan_email}', '{fan_url}', '{fan_country}',
                        '{listing_title}', '{listing_subject}', '{listing_type}', '{listing_url}', '{listing_email}',
                        '{join_url}', '{update_url}', '{form_url_reset}',
                        '{form_url_join}', '{form_url_update}',
                        '{site_name}', '{owner_name}', '{owner_email}'];
            $replace = [$name,        $email,        $url,        $country,
                        $listing->title, $listing->subject, (new ListingSettingsRepo($db))->getListingType($id), $listing->url, $listing->email,
                        $_formTokens['{join_url}'], $_formTokens['{update_url}'], $_formTokens['{form_url_reset}'],
                        $_formTokens['{join_url}'], $_formTokens['{update_url}'],
                        $siteName,    $ownerName,    $ownerEmail];

            $personalSubject = str_replace($search, $replace, $subject);
            $personalBody    = str_replace($search, $replace, $body);

            try {
                $mailer->send($email, $name, $personalSubject, $personalBody);
                $sent++;
            } catch (\Throwable $e) {
                $failed[] = $email;
                error_log('[Luster] email-selected send failed for ' . $email . ': ' . $e->getMessage());
            }
        }

        (new ActivityRepo($db))->log(
            (int) $session->get('lstr_admin_id'),
            'member.email_selected',
            "Sent email to {$sent} selected member(s) in listing #{$id} ({$listing->title}). Subject: {$subject}",
            $request->ip(),
        );

        if (!empty($failed)) {
            $session->set('lstr_flash_error', "Sent to {$sent} member(s). Failed for: " . implode(', ', $failed));
        } else {
            $session->set('lstr_flash_success', "Email sent to {$sent} member(s).");
        }

        return Response::redirect($baseUrl . '/admin/members?listing_id=' . $id . '&status=all');
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/{id}/email-selected/save-template
    // -----------------------------------------------------------------------

    /**
     * Saves a reusable email template from the email-selected composer to
     * lstr_saved_emails, then restores the compose state (recipient list +
     * draft fields) so the user can continue composing after saving.
     */
    public function emailSelectedSaveTemplate(Request $request, array $params): Response
    {
        $db      = $this->app->getDatabase();
        $config  = $this->app->getConfig();
        $id      = (int) ($params['id'] ?? 0);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $listingRepo = new ListingRepo($db, $config);
        $listing     = $listingRepo->getById($id);

        if ($listing === null) {
            return Response::redirect($baseUrl . '/admin/members');
        }

        $name    = trim((string) $request->post('tpl_name', ''));
        $subject = trim((string) $request->post('tpl_subject', ''));
        $body    = trim((string) $request->post('tpl_body', ''));
        $emails  = array_values(array_filter(array_map('trim', (array) $request->post('emails', []))));

        $redirect = $baseUrl . '/admin/members/' . $id . '/email-selected';

        if ($name === '' || $body === '') {
            $session->set('lstr_flash_error', 'Template name and message body are required.');
        } else {
            (new \Luster\Repositories\SavedEmailRepo($db))->create($name, $subject, $body);
            $session->set('lstr_flash_success', 'Template "' . $name . '" saved.');
        }

        // Restore compose state so the page can re-show recipients + filled fields
        if (!empty($emails)) {
            $session->set('lstr_selected_emails', $emails);
        }
        $session->set('lstr_email_old', ['subject' => $subject, 'body' => $body]);

        return Response::redirect($redirect);
    }

    // -----------------------------------------------------------------------

    /**
     * Stops anything on a listing with no member table before it reads or writes a thing:
     * sets the message and returns the redirect to that listing's Members page, which
     * explains. Null means the table is there. If the check itself fails, that stops it
     * too, because Luster can't tell whether the table is there.
     *
     * @param bool $pageView True for a page that only shows something. The Members page
     *                       already explains a missing table, so only a failed check is said.
     */
    private function refuseWithoutMemberTable(Listing $listing, MemberRepo $memberRepo, bool $pageView = false): ?Response
    {
        try {
            if ($memberRepo->hasTable($listing->dbprefix)) {
                return null;
            }
            $message = $pageView ? '' : MemberStorageUnavailable::refusal($memberRepo->tableNameFor($listing->dbprefix));
        } catch (\Throwable $e) {
            error_log('[Luster] Checking the member table for listing #' . $listing->id . ' failed: ' . $e->getMessage());
            $message = $pageView
                ? "Couldn't check this listing's member table because of a database error."
                : MemberStorageUnavailable::CHECK_FAILED;
        }

        if ($message !== '') {
            $this->app->getSession()->set('lstr_flash_error', $message);
        }

        return Response::redirect($this->app->getBaseUrl() . '/admin/members?listing_id=' . $listing->id . '&status=all');
    }

    // -----------------------------------------------------------------------

    /**
     * @return array<int,array{label:string,url?:string|null}>
     */
    private function memberBreadcrumbs(object $listing, ?string $memberLabel = null, bool $includeMembers = true): array
    {
        if (!$includeMembers) {
            return [
                $this->crumb('Owned Listings', $this->adminUrl('/admin/listings')),
                $this->crumb($listing->subject),
            ];
        }

        $crumbs = [
            $this->crumb($listing->subject, $this->adminUrl('/admin/listings/' . $listing->id . '/edit')),
        ];

        if ($memberLabel !== null && trim($memberLabel) !== '') {
            $crumbs[] = $this->crumb('Members', $this->adminUrl('/admin/members?listing_id=' . $listing->id . '&status=all'));
            $crumbs[] = $this->crumb($memberLabel);
        } else {
            $crumbs[] = $this->crumb('Members');
        }

        return $crumbs;
    }

    private function writeConfig(array $config): void
    {
        $configPath = $this->app->getBasePath() . '/config/app.php';
        $tmpPath    = $configPath . '.tmp';

        $export  = "<?php\n\ndeclare(strict_types=1);\n\nreturn ";
        $export .= var_export($config, true);
        $export .= ";\n";

        $bytes = file_put_contents($tmpPath, $export, LOCK_EX);

        if ($bytes === false) {
            throw new \RuntimeException('Could not write temp config file: ' . $tmpPath);
        }

        if (!rename($tmpPath, $configPath)) {
            unlink($tmpPath);
            throw new \RuntimeException('Could not rename temp config file to: ' . $configPath);
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($configPath, true);
        }
    }
}
