<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin controller for the Join Rules add-on. Provides the paginated listing
 index showing each listing's rule status, the rule editor with live preview,
 bulk enable/disable/delete operations, per-listing toggle and delete actions,
 the global fallback rules editor, and the rules settings page.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules\Controllers;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\RuleSet;
use Luster\Addons\Rules\RulesRepo;
use Luster\Controllers\Admin\AdminController;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\RulesBodyRenderer;
use Luster\Support\SampleTemplateData;
use Luster\Support\TemplateCheck\AfterSave;
use Luster\Support\TemplateCheck\SiteChecks;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateCheckDismissals;

/**
 * Admin management of per-listing rules.
 *
 * Routes (registered by RulesAddon::registerRoutes()):
 *   GET  /admin/rules                 index()        — list all listings + rules status
 *   POST /admin/rules/bulk            bulk()         — bulk delete / enable / disable / use global rules
 *   POST /admin/rules/mode            modeSave()     — the switch for every listing (rules_mode)
 *   GET  /admin/rules/global          globalForm()   — the Global Rules Template
 *   POST /admin/rules/global          globalSave()
 *   GET  /admin/rules/settings        settingsForm() — per-page settings
 *   POST /admin/rules/settings        settingsSave() — save settings
 *   GET  /admin/rules/{id}/edit       editForm()     — edit rules for a listing
 *   POST /admin/rules/{id}/edit       editSave()     — save rules
 *   POST /admin/rules/{id}/toggle     toggle()       — enable/disable without editing
 *   POST /admin/rules/{id}/delete     delete()       — remove rules for a listing
 */
final class RulesAdminController extends AdminController
{
    /** The switch for every listing's three settings, as the Join Rules page names them. */
    public const MODE_LABELS = [
        ActiveRules::MODE_PER_LISTING   => 'Choose per listing',
        ActiveRules::MODE_EVERY_LISTING => 'Every listing has rules',
        ActiveRules::MODE_OFF           => 'No listing has rules',
    ];

    /** Said when a choice needs Migration 119's columns and they aren't there yet. */
    private const MIGRATION_FIRST = 'This needs the latest update\'s migration step. Run it from Settings, System & Updates, then try again.';

    // -----------------------------------------------------------------------
    // GET /admin/rules
    // -----------------------------------------------------------------------

    /**
     * Renders the paginated rules index listing every fanlisting's rule status.
     * Supports sorting by ID, subject, or last-updated date; search by subject;
     * and filtering by listing type. Per-page count is read from site settings.
     */
    public function index(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error',   '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        $sort = trim((string) $request->query('sort', 'id'));
        $dir  = trim((string) $request->query('dir',  'asc'));
        if (!in_array($sort, ['id', 'subject', 'updated_at'], true)) {
            $sort = 'id';
        }
        if (!in_array($dir, ['asc', 'desc'], true)) {
            $dir = 'asc';
        }

        $search = trim((string) $request->query('search', ''));
        $type   = trim((string) $request->query('type',   ''));
        if (!in_array($type, ['', 'listing', 'clique', 'collective', 'shrine', 'webring', 'other'], true)) {
            $type = '';
        }

        $siteRepo    = new SiteSettingsRepo($this->app->getDatabase());
        $perPage     = self::perPageFrom($siteRepo);
        $page     = max(1, (int) $request->query('page', 1));

        $repo     = new RulesRepo($this->app->getDatabase());
        $allRows  = $repo->getAllWithListings($sort, $dir, $search, $type);
        $total    = count($allRows);
        $pages    = max(1, (int) ceil($total / $perPage));
        $page     = min($page, $pages);
        $rows         = array_slice($allRows, ($page - 1) * $perPage, $perPage);
        $subjects     = $repo->getSubjects();
        $lifecycleMap = (new ListingLifecycleRepo($this->app->getDatabase()))
            ->getMapForListings(array_column($rows, 'listing_id'));

        // Derive used types from search-only results so the dropdown shows all
        // in-use types regardless of which type filter is currently active.
        $unfiltered = $type !== '' ? $repo->getAllWithListings($sort, $dir, $search, '') : $allRows;
        $usedTypes  = array_values(array_unique(array_filter(
            array_column($unfiltered, 'listing_type'),
            static fn(string $t): bool => $t !== ''
        )));

        // The Status column says what each listing's fans get, decided the way the gate
        // decides it (ActiveRules::pick()): Custom, Global or Off, or Paused while the
        // switch says no listing has rules.
        $mode   = ActiveRules::modeFrom($siteRepo);
        $active = ActiveRules::for($this->app);
        $saved  = $repo->getForListings(array_column($rows, 'listing_id'));
        foreach ($rows as $i => $row) {
            $listingId = (int) $row['listing_id'];
            $gets      = ActiveRules::pick($saved[$listingId] ?? null, $mode, $active->globalRules($listingId));
            $rows[$i]['fans_get'] = match (true) {
                $mode === ActiveRules::MODE_OFF => 'paused',
                $gets === null                  => 'off',
                $gets->id === 0                 => 'global',
                default                         => 'custom',
            };
            $rows[$i]['asks_agreement'] = $gets !== null && $gets->askAgreement;
        }

        return $this->adminLayout('admin/addons/rules/index.php', 'Join Rules', 'rules', [
            'rules_mode'      => $mode,
            'global_has_text' => trim((string) ($siteRepo->get('rules_global_body') ?? '')) !== '',
            'rows'         => $rows,
            'lifecycle_map' => $lifecycleMap,
            'total'      => $total,
            'page'       => $page,
            'pages'      => $pages,
            'per_page'   => $perPage,
            'subjects'   => $subjects,
            'used_types' => $usedTypes,
            'success'    => $success,
            'error'      => $error,
            'sort'       => $sort,
            'dir'      => $dir,
            'search'   => $search,
            'type'     => $type,
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/rules/bulk
    // -----------------------------------------------------------------------

    /**
     * Applies a bulk action to the selected listings: delete, enable, disable, or use the
     * global rules.
     *
     * Enable only switches on rows that would show something once on: Custom rules with
     * their own text, or Use the global rules while the Global Rules Template has text
     * (the same test as a row's own Enable button, toggle()). The others are skipped and
     * the message says how many. "Use global rules" also works on a listing with no rules
     * yet (RulesRepo::bulkUseGlobal()), and needs the global text.
     */
    public function bulk(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $action = trim((string) $request->post('bulk_action', ''));
        $ids    = array_values(array_filter(
            array_map('intval', (array) $request->post('ids', [])),
            static fn(int $i): bool => $i > 0,
        ));

        if ($ids === [] || !in_array($action, ['delete', 'enable', 'disable', 'use_global'], true)) {
            $session->set('lstr_flash_error', 'No items selected or invalid action.');
            return Response::redirect($baseUrl . '/admin/rules');
        }

        $repo       = new RulesRepo($this->app->getDatabase());
        $globalText = $this->globalHasText();
        $labels     = ['delete' => 'deleted', 'enable' => 'enabled', 'disable' => 'disabled', 'use_global' => 'set to use the global rules'];
        $count      = 0;
        $skipped    = 0;

        if ($action === 'use_global') {
            if (!$repo->supportsChoice()) {
                $session->set('lstr_flash_error', self::MIGRATION_FIRST);
                return Response::redirect($baseUrl . '/admin/rules');
            }
            if (!$globalText) {
                $session->set('lstr_flash_error', 'The Global Rules Template has no rules text yet. Add some there first, then use it for these listings.');
                return Response::redirect($baseUrl . '/admin/rules');
            }
            $count = $repo->bulkUseGlobal($ids);
        } elseif ($action === 'delete') {
            $count = $repo->bulkDelete($ids);
        } elseif ($action === 'enable') {
            // Every selected listing counts: one with no rules row has nothing to show
            // either, and every row has a checkbox now.
            $canEnable = [];
            $saved     = $repo->getForListings($ids);
            foreach (array_unique($ids) as $listingId) {
                if (isset($saved[$listingId]) && $this->hasSomethingToShow($saved[$listingId], $globalText)) {
                    $canEnable[] = $listingId;
                } else {
                    $skipped++;
                }
            }
            $repo->bulkSetEnabled($canEnable, true);
            $count = count($canEnable);
        } else {
            $count = $repo->bulkSetEnabled($ids, false);
        }

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $session->get('lstr_admin_id', 0),
            'rules.bulk_' . $action,
            ucfirst($labels[$action]) . ' rules for ' . $count . ' listing' . ($count === 1 ? '' : 's')
                . ($skipped > 0 ? ' (' . $skipped . ' skipped, no rules text)' : ''),
            $request->ip(),
        );

        $message = $action === 'use_global'
            ? $count . ' listing' . ($count === 1 ? '' : 's') . ' now use' . ($count === 1 ? 's' : '') . ' the global rules.'
            : $count . ' rule set' . ($count === 1 ? '' : 's') . ' ' . $labels[$action] . '.';
        if ($skipped > 0) {
            $message .= ' ' . $skipped . ' skipped: ' . ($skipped === 1 ? 'it has' : 'they have') . ' no rules text to show'
                . ' (no rules yet, custom rules with no text, or the global rules while the Global Rules Template has none).';
        }
        $session->set('lstr_flash_success', $message);

        return Response::redirect($baseUrl . '/admin/rules');
    }

    // -----------------------------------------------------------------------
    // POST /admin/rules/mode
    // -----------------------------------------------------------------------

    /**
     * Saves the switch for every listing (rules_mode): Choose per listing, Every listing
     * has rules, or No listing has rules. Only this setting changes: no listing's own
     * choice is touched, so switching back restores everything. "Every listing has rules"
     * is refused while the Global Rules Template has no text, since it would show nothing.
     */
    public function modeSave(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $mode    = trim((string) $request->post('rules_mode', ''));

        if (!isset(self::MODE_LABELS[$mode])) {
            $session->set('lstr_flash_error', 'Choose one of the three settings for every listing.');
            return Response::redirect($this->adminUrl('/admin/rules'));
        }
        if ($mode === ActiveRules::MODE_EVERY_LISTING && !$this->globalHasText()) {
            $session->set('lstr_flash_error', '"Every listing has rules" uses the Global Rules Template, and it has no rules text yet. Add some there first.');
            return Response::redirect($this->adminUrl('/admin/rules'));
        }

        (new SiteSettingsRepo($this->app->getDatabase()))->set('rules_mode', $mode);

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $session->get('lstr_admin_id', 0),
            'rules.mode_saved',
            'Join Rules for every listing: ' . self::MODE_LABELS[$mode],
            $request->ip(),
        );
        $session->set('lstr_flash_success', 'Saved: ' . self::MODE_LABELS[$mode] . '.');

        return Response::redirect($this->adminUrl('/admin/rules'));
    }

    // -----------------------------------------------------------------------
    // GET /admin/rules/{id}/edit
    // POST /admin/rules/{id}/edit
    // -----------------------------------------------------------------------

    /** Renders the rule editor for a listing, pre-filling any existing rule body. */
    public function editForm(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $listing   = $this->requireListing($listingId);
        if ($listing instanceof Response) {
            return $listing;
        }

        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error',   '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        $ruleSet = (new RulesRepo($this->app->getDatabase()))->getForListing($listingId);

        return $this->adminLayout('admin/addons/rules/edit.php', 'Edit Rules', 'rules', [
            'listing'    => $listing,
            'listing_id' => $listingId,
            'rules'      => $ruleSet,
            // For the note at the top when the switch for every listing overrides this
            // listing's own choice.
            'rules_mode'      => ActiveRules::modeFrom(new SiteSettingsRepo($this->app->getDatabase())),
            'global_has_text' => $this->globalHasText(),
            'success'    => $success,
            'error'      => $error,
        ], '', [
            $this->crumb('Join Rules', $this->adminUrl('/admin/rules')),
            $this->crumb($listing->subject),
        ]);
    }

    /**
     * Saves a listing's rules: its choice ("Rules for this listing": Off, Use the global
     * rules or Custom rules, posted as rules_choice) and, for Custom, the rules text,
     * "Fans must agree before joining", gate style and gate label. If the text changes the
     * version is bumped, invalidating the listing's own fan agreements.
     *
     * Off keeps the row (switched off) with everything in it, use_global included, so the
     * row's Enable button later puts back what it had. Off and Use the global rules keep
     * the saved custom text and gate settings as they are, whatever the hidden Custom part
     * of the form holds. A form that sends no rules_choice (Edit Listing's Forms tab, from
     * J4 on) keeps the choice as saved and saves the Custom part, so it can never switch
     * a listing's rules off by leaving a field out.
     *
     * Refused, with nothing saved: Custom (or a kept Custom choice that's on) with no text;
     * Use the global rules while the Global Rules Template has no text, or before
     * Migration 119 has run. When a "_redirect_to_listing" ID is posted the redirect
     * returns to the listing edit page instead of the rule editor.
     */
    public function editSave(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $listing   = $this->requireListing($listingId);
        if ($listing instanceof Response) {
            return $listing;
        }

        $redirectListingId = (int) $request->post('_redirect_to_listing', 0);
        $backUrl           = ($redirectListingId > 0 && $redirectListingId === $listingId)
            ? '/admin/listings/' . $listingId . '/edit?tab=rules'
            : '/admin/rules/' . $listingId . '/edit';
        $refuse = function (string $message) use ($backUrl): Response {
            $this->app->getSession()->set('lstr_flash_error', $message);
            return Response::redirect($this->adminUrl($backUrl));
        };

        $repo       = new RulesRepo($this->app->getDatabase());
        $existing   = $repo->getForListing($listingId);
        $oldVersion = $existing?->version ?? 0;

        $choice = trim((string) $request->post('rules_choice', ''));
        if (!in_array($choice, ['', 'off', 'global', 'custom'], true)) {
            $choice = '';
        }

        // Off and Global keep the listing's saved state: on or off, and the choice of
        // global rules (Off keeps it, so Enable brings Global back).
        $enabled   = match ($choice) {
            'off'              => false,
            'global', 'custom' => true,
            default            => $existing?->enabled ?? false,
        };
        $useGlobal = match ($choice) {
            'global' => true,
            'custom' => false,
            default  => $existing?->useGlobal ?? false,
        };

        // The Custom part of the form: saved for Custom, and when no choice was sent.
        if ($choice === 'custom' || $choice === '') {
            $body     = trim((string) $request->post('body', ''));
            $gateType = (string) $request->post('gate_type', 'checkbox');
            $gateType = in_array($gateType, ['checkbox', 'button'], true) ? $gateType : 'checkbox';
            $gateLabel = trim((string) $request->post('gate_label', ''));
            if (mb_strlen($gateLabel) > 255) {
                $gateLabel = mb_substr($gateLabel, 0, 255);
            }
            // The checkbox posts nothing when unticked, so a marker says it was on the form.
            $askAgreement = $request->post('ask_agreement_shown', '') !== ''
                ? $request->post('ask_agreement', '') !== ''
                : ($existing?->askAgreement ?? true);
        } else {
            $body         = $existing?->body ?? '';
            $gateType     = $existing?->gateType ?? 'checkbox';
            $gateLabel    = $existing?->gateLabel ?? '';
            $askAgreement = $existing?->askAgreement ?? true;
        }

        if ($enabled && !$useGlobal && $body === '') {
            return $refuse('Custom rules need some rules text. Add text, or choose Off or Use the global rules.');
        }
        if ($choice === 'global' && !$repo->supportsChoice()) {
            return $refuse(self::MIGRATION_FIRST);
        }
        if ($choice === 'global' && !$this->globalHasText()) {
            return $refuse('The Global Rules Template has no rules text yet. Add some there first, or choose Custom rules.');
        }

        $repo->upsert($listingId, $body, $enabled, $gateType, $gateLabel, $useGlobal, $askAgreement);

        $newVersion = $repo->getForListing($listingId)?->version ?? 0;
        $bumped     = $newVersion > $oldVersion;

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0),
            'rules.saved',
            'Saved rules for listing "' . $listing->subject . '"'
                . ($bumped ? ' (version bumped to ' . $newVersion . ')' : ''),
            $request->ip(),
        );

        $session = $this->app->getSession();
        $session->set('lstr_flash_success', 'Rules saved.' . ($bumped ? ' All existing fan agreements have been reset.' : ''));

        // Custom rules whose text fans now get for the first time are checked (AfterSave).
        // $backUrl's ?tab=rules opens the listing's Forms tab at its Join Rules section.
        $back    = $this->adminUrl($backUrl);
        $site    = new SiteChecks($this->app);
        $changed = $site->rulesOn() && $enabled && !$useGlobal
            && ($existing === null || !$existing->enabled || $existing->useGlobal || !RulesRepo::sameText($body, $existing->body));
        AfterSave::remember($session, 'rules', 'template', $back, fn(): array => $changed ? [[
            TemplateCatalog::profile(SiteChecks::RULES)?->label ?? 'Join Rules',
            'rules-body',
            $site->listing($listingId, SiteChecks::RULES, $body),
            [TemplateCheckDismissals::LISTING, $listingId, SiteChecks::RULES],
        ]] : [], $this->app->getDatabase());
        return Response::redirect($back);
    }

    // -----------------------------------------------------------------------
    // POST /admin/rules/{id}/toggle
    // -----------------------------------------------------------------------

    /**
     * Flips the enabled state of an existing rule set without entering the editor. Only
     * `enabled` changes: Use the global rules, the custom text and the gate settings stay,
     * so Disable then Enable puts back what the listing had.
     *
     * Enabling is refused when it would show nothing: Custom rules with no text, or Use
     * the global rules while the Global Rules Template has none.
     */
    public function toggle(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $listing   = $this->requireListing($listingId);
        if ($listing instanceof Response) {
            return $listing;
        }

        $repo    = new RulesRepo($this->app->getDatabase());
        $ruleSet = $repo->getForListing($listingId);

        if ($ruleSet === null) {
            $this->app->getSession()->set('lstr_flash_error', 'No rules exist for this listing yet. Use the edit page to create them.');
            return Response::redirect($this->adminUrl('/admin/rules'));
        }

        $newState = !$ruleSet->enabled;

        if ($newState && !$this->hasSomethingToShow($ruleSet, $this->globalHasText())) {
            $this->app->getSession()->set('lstr_flash_error', $ruleSet->useGlobal
                ? 'This listing uses the global rules, and the Global Rules Template has no rules text yet. Add some there first.'
                : 'Rules cannot be enabled without any rules text. Use the edit page to add text first.');
            return Response::redirect($this->adminUrl('/admin/rules'));
        }

        $repo->setEnabled($listingId, $newState);

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0),
            'rules.toggled',
            ($newState ? 'Enabled' : 'Disabled') . ' rules for listing "' . $listing->subject . '"',
            $request->ip(),
        );

        $this->app->getSession()->set(
            'lstr_flash_success',
            'Rules ' . ($newState ? 'enabled' : 'disabled') . ' for ' . $listing->subject . '.',
        );

        return Response::redirect($this->adminUrl('/admin/rules'));
    }

    // -----------------------------------------------------------------------
    // POST /admin/rules/{id}/delete
    // -----------------------------------------------------------------------

    /** Deletes the rule set for a listing and redirects to the rules index. */
    public function delete(Request $request, array $params): Response
    {
        $listingId = (int) ($params['id'] ?? 0);
        $listing   = $this->requireListing($listingId);
        if ($listing instanceof Response) {
            return $listing;
        }

        (new RulesRepo($this->app->getDatabase()))->delete($listingId);

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0),
            'rules.deleted',
            'Deleted rules for listing "' . $listing->subject . '"',
            $request->ip(),
        );

        $this->app->getSession()->set('lstr_flash_success', 'Rules deleted for ' . $listing->subject . '.');

        return Response::redirect($this->adminUrl('/admin/rules'));
    }

    // -----------------------------------------------------------------------
    // GET /admin/rules/global
    // POST /admin/rules/global
    // -----------------------------------------------------------------------

    /** Renders the global rules template editor used as a collective-wide fallback. */
    public function globalForm(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error',   '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        $siteRepo = new SiteSettingsRepo($this->app->getDatabase());
        $mode     = ActiveRules::modeFrom($siteRepo);
        [$users, $listings] = $this->globalRulesUsers($mode);

        return $this->adminLayout('admin/addons/rules/global.php', 'Global Rules Template', 'rules', [
            'global_body'          => (string) ($siteRepo->get('rules_global_body')         ?? ''),
            'global_ask_agreement' => $siteRepo->get('rules_global_ask_agreement') !== '0',
            'global_gate_type'     => (string) ($siteRepo->get('rules_global_gate_type')    ?? 'checkbox'),
            'global_gate_label'    => (string) ($siteRepo->get('rules_global_gate_label')   ?? ''),
            // Which listings use these rules, said in words at the top of the page.
            'rules_mode'           => $mode,
            'global_users'         => $users,
            'listing_count'        => $listings,
            'success'           => $success,
            'error'             => $error,
        ], '', [
            $this->crumb('Join Rules', $this->adminUrl('/admin/rules')),
            $this->crumb('Global Rules Template'),
        ]);
    }

    /**
     * Saves the global rules template: its text, "Fans must agree before joining"
     * (rules_global_ask_agreement, '1' or '0'), gate style and gate label. If the body
     * text changes (RulesRepo::sameText(), so line endings alone don't count) the version
     * is bumped, which resets any fan session agreements that
     * relied on the global template. Which listings use these rules is the Join Rules
     * page's switch and each listing's own choice, not this page's.
     */
    public function globalSave(Request $request, array $params): Response
    {
        $body     = trim((string) $request->post('body', ''));
        $gateType = (string) $request->post('gate_type', 'checkbox');
        $gateType  = in_array($gateType, ['checkbox', 'button'], true) ? $gateType : 'checkbox';
        $gateLabel = trim((string) $request->post('gate_label', ''));
        if (mb_strlen($gateLabel) > 255) {
            $gateLabel = mb_substr($gateLabel, 0, 255);
        }

        $siteRepo     = new SiteSettingsRepo($this->app->getDatabase());
        $existingBody = trim((string) ($siteRepo->get('rules_global_body') ?? ''));
        $existingVer  = (int) ($siteRepo->get('rules_global_version') ?? 1);

        $bumpVersion = $body !== '' && !RulesRepo::sameText($body, $existingBody);
        $newVersion  = $bumpVersion ? $existingVer + 1 : $existingVer;

        $askAgreement = $request->post('ask_agreement', '') !== '' ? '1' : '0';

        $siteRepo->set('rules_global_body',          $body);
        $siteRepo->set('rules_global_ask_agreement', $askAgreement);
        $siteRepo->set('rules_global_gate_type',     $gateType);
        $siteRepo->set('rules_global_gate_label',    $gateLabel);
        $siteRepo->set('rules_global_version',       (string) $newVersion);

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0),
            'rules.global_saved',
            'Saved global rules template' . ($bumpVersion ? ' (version bumped to ' . $newVersion . ')' : ''),
            $request->ip(),
        );

        $back = $this->adminUrl('/admin/rules/global');
        $site = new SiteChecks($this->app);
        AfterSave::remember($this->app->getSession(), 'global-rules', 'template', $back, fn(): array => $bumpVersion && $site->rulesOn() ? [[
            TemplateCatalog::profile(SiteChecks::RULES)?->label ?? 'Join Rules',
            'global-rules-body',
            $site->global(SiteChecks::RULES, $body),
            [TemplateCheckDismissals::GLOBAL, 0, SiteChecks::RULES],
        ]] : [], $this->app->getDatabase());

        // Emptied while listings still use it: say so, since they now show no rules.
        [$users] = $this->globalRulesUsers(ActiveRules::modeFrom($siteRepo));
        $this->app->getSession()->set(
            'lstr_flash_success',
            'Global rules template saved.'
                . ($bumpVersion ? ' All existing agreements on listings using the global template have been reset.' : '')
                . ($body === '' && $users > 0
                    ? ' It has no rules text now, so the ' . $users . ' listing' . ($users === 1 ? '' : 's') . ' set to use it show' . ($users === 1 ? 's' : '') . ' no rules until it does.'
                    : ''),
        );

        return Response::redirect($back);
    }

    // -----------------------------------------------------------------------
    // POST /admin/rules/global/preview
    // -----------------------------------------------------------------------

    /**
     * Returns a standalone HTML preview of the submitted global rules template,
     * rendered with sample token values and the configured gate type.
     */
    public function globalPreview(Request $request, array $params): Response
    {
        $this->app->getCSRF()->validate($request->post('_csrf', ''));

        $appUrl    = rtrim((string) $this->app->getConfig()->get('app_url', ''), '/');
        $tpl         = (string) $request->post('template_html', '');
        $gateLabel   = trim((string) $request->post('gate_label', ''));
        $gateEnabled = (string) $request->post('gate_enabled', '1') !== '0';
        $gateType    = trim((string) $request->post('gate_type', ''));

        if ($tpl === '') {
            return $this->previewWrap('<p style="color:#c00">Template is empty.</p>', $appUrl);
        }

        try {
            $html = RulesBodyRenderer::renderPreview($tpl, [
                'subject'       => SampleTemplateData::LISTING_SUBJECT,
                'listing_title' => SampleTemplateData::LISTING_TITLE,
                'listing_type'  => 'listing',
                'listing_url'   => SampleTemplateData::LISTING_URL,
                'join_url'      => SampleTemplateData::LISTING_URL . '/join',
                'update_url'    => SampleTemplateData::LISTING_URL . '/update',
            ], $gateLabel, $gateEnabled, $gateType);
        } catch (\Throwable $e) {
            $html = '<p style="color:#c00;font-family:monospace">Preview error: '
                  . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }

        return $this->previewWrap($html, $appUrl);
    }

    /**
     * Wraps a preview fragment in a minimal standalone HTML document, loading
     * the public default stylesheet so previews look like the real public page.
     * Mirrors ListingController::previewWrap() / SettingsController::coltplPreviewWrap().
     */
    private function previewWrap(string $content, string $appUrl): Response
    {
        $cssUrl = htmlspecialchars(
            $appUrl . '/assets/css/default/style.css',
            ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8',
        );
        return Response::html(
            '<!DOCTYPE html><html lang="en"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<link rel="stylesheet" href="' . $cssUrl . '?v=' . filemtime(
                rtrim(LUSTER_BASE, '/') . '/public/assets/css/default/style.css'
            ) . '">'
            . '<style>body{padding:1rem;background:#fff;font-family:sans-serif;font-size:14px}</style>'
            . '</head><body>' . $content . '</body></html>'
        );
    }

    // -----------------------------------------------------------------------
    // GET /admin/rules/settings
    // POST /admin/rules/settings
    // -----------------------------------------------------------------------

    /** Renders the rules settings page (currently: configurable items per page). */
    public function settingsForm(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error',   '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        $siteRepo = new SiteSettingsRepo($this->app->getDatabase());
        $perPage  = self::perPageFrom($siteRepo);

        return $this->adminLayout('admin/addons/rules/settings.php', 'Join Rules Settings', 'rules', [
            'rules_per_page' => $perPage,
            'success'        => $success,
            'error'          => $error,
        ], '', [
            $this->crumb('Join Rules', $this->adminUrl('/admin/rules')),
            $this->crumb('Settings'),
        ]);
    }

    /**
     * How many listings a page of the Join Rules index shows: the saved number kept within
     * 5-100, or the default 10 when nothing is saved. An empty saved value (the old Clear
     * button stored one) is "nothing saved" too, so the index and the Settings page agree.
     */
    private static function perPageFrom(SiteSettingsRepo $siteRepo): int
    {
        $stored = trim((string) ($siteRepo->get('rules_index_per_page') ?? ''));

        return $stored !== '' ? max(5, min(100, (int) $stored)) : 10;
    }

    /**
     * Saves rules display settings, or the "reset" action puts them back to the default.
     * The page's Clear button only undoes unsaved typing in the browser (a reset button,
     * like KIM Settings'), so it never reaches here; an older page that still sends
     * "clear" just saves what its form shows.
     */
    public function settingsSave(Request $request, array $params): Response
    {
        $siteRepo = new SiteSettingsRepo($this->app->getDatabase());
        $action   = trim((string) $request->post('settings_action', ''));

        if ($action === 'reset') {
            $siteRepo->set('rules_index_per_page', '10');
            $this->app->getSession()->set('lstr_flash_success', 'Settings reset to default (10 entries per page).');
        } else {
            $perPage = max(5, min(100, (int) $request->post('rules_per_page', 10)));
            $siteRepo->set('rules_index_per_page', (string) $perPage);
            $this->app->getSession()->set('lstr_flash_success', 'Settings saved.');
        }

        return Response::redirect($this->adminUrl('/admin/rules/settings'));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** Whether the Global Rules Template has any rules text. */
    private function globalHasText(): bool
    {
        return trim((string) ((new SiteSettingsRepo($this->app->getDatabase()))->get('rules_global_body') ?? '')) !== '';
    }

    /**
     * Whether a listing's row would show something if it were on: its own text for Custom
     * rules, the global text for Use the global rules. Enable (the row's and bulk) needs it.
     */
    private function hasSomethingToShow(RuleSet $ruleSet, bool $globalHasText): bool
    {
        return $ruleSet->useGlobal ? $globalHasText : trim($ruleSet->body) !== '';
    }

    /**
     * How many listings use the global rules under $mode (whether or not they have text
     * right now), and how many listings there are: ActiveRules::pick() over every listing,
     * with a stand-in for the global rules.
     *
     * @return array{0: int, 1: int}
     */
    private function globalRulesUsers(string $mode): array
    {
        $repo     = new RulesRepo($this->app->getDatabase());
        $ids      = array_column($repo->getAllWithListings(), 'listing_id');
        $saved    = $repo->getForListings($ids);
        $standIn  = new RuleSet(id: 0, fanlistingId: 0, body: 'global', enabled: true, version: 1, updatedAt: '', useGlobal: true);

        $users = 0;
        foreach ($ids as $listingId) {
            if (ActiveRules::pick($saved[(int) $listingId] ?? null, $mode, $standIn)?->id === 0) {
                $users++;
            }
        }

        return [$users, count($ids)];
    }

    /**
     * Returns the listing model, or a redirect Response if not found.
     *
     * @return \Luster\Models\Listing|Response
     */
    private function requireListing(int $listingId): mixed
    {
        if ($listingId <= 0) {
            return Response::redirect($this->adminUrl('/admin/rules'));
        }

        $listing = (new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))
            ->getById($listingId);

        if ($listing === null) {
            $this->app->getSession()->set('lstr_flash_error', 'Listing not found.');
            return Response::redirect($this->adminUrl('/admin/rules'));
        }

        return $listing;
    }
}
