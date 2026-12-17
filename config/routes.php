<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Route definitions. Maps URL paths to controller classes and methods
 for both the public frontend and the admin panel. Loaded by
 Application during bootstrap — add-on routes are registered
 separately via each addon's registerRoutes() method.
*/

declare(strict_types=1);

use Luster\Controllers\Admin\AddonsController;
use Luster\Controllers\Admin\LinkCheckerController;
use Luster\Controllers\Admin\TflLookupController;
use Luster\Controllers\Admin\TemplateCheckController;
use Luster\Controllers\Admin\TemplateReportController;
use Luster\Controllers\Admin\TemplatePackController;
use Luster\Controllers\Admin\FeedbackController;
use Luster\Controllers\Admin\ImportController;
use Luster\Controllers\Admin\ImportMembersController;
use Luster\Controllers\Admin\ActivityLogController;
use Luster\Controllers\Admin\EmailsController;
use Luster\Controllers\Admin\BulkEmailController;
use Luster\Controllers\Admin\SearchController;
use Luster\Controllers\Admin\CountryCleanupController;
use Luster\Controllers\Admin\AdminUsersController;
use Luster\Controllers\Admin\AdminUpdateController;
use Luster\Controllers\Admin\BlacklistController;
use Luster\Controllers\Admin\FormQuestionsController;
use Luster\Controllers\Admin\RateLimitsController;
use Luster\Controllers\Admin\EmailPasswordController;
use Luster\Controllers\Admin\EmailTemplatesController;
use Luster\Controllers\Admin\AffiliateController;
use Luster\Controllers\Admin\CodesController;
use Luster\Controllers\Admin\EmbedCodesController;
use Luster\Controllers\Admin\PendingUpdateController;
use Luster\Controllers\Admin\OwnListingsController;
use Luster\Controllers\Admin\ErrorLogController;
use Luster\Controllers\Admin\SysInfoController;
use Luster\Controllers\Admin\AuthController;
use Luster\Controllers\Admin\CategoryController;
use Luster\Controllers\Admin\DashboardController;
use Luster\Controllers\Admin\StatisticsController;
use Luster\Controllers\Admin\ListingController;
use Luster\Controllers\Admin\FieldController;
use Luster\Controllers\Admin\JoinedController;
use Luster\Controllers\Admin\MemberController;
use Luster\Controllers\Admin\SettingsController;
use Luster\Controllers\Public\AffiliateApplyController;
use Luster\Controllers\Public\JoinController;
use Luster\Controllers\Public\ResetController;
use Luster\Controllers\Public\CodesSubmitController;
use Luster\Controllers\Public\ContactController;
use Luster\Controllers\Public\UpdateController;
use Luster\Core\Router;

/**
 * Route definitions for Luster.
 *
 * Returns an array of two callables:
 *   'public' — registered by public/index.php
 *   'admin'  — registered by public/admin.php
 */

return [

    // ------------------------------------------------------------------
    // Public routes
    // ------------------------------------------------------------------
    'public' => function (Router $router): void {
        // Join
        $router->post('/join/{id}',           JoinController::class,    'submit');

        // Update membership
        $router->post('/update/{id}/sign-in',  UpdateController::class, 'signIn');
        $router->post('/update/{id}',          UpdateController::class, 'submit');

        // Code submission (fan-facing)
        $router->post('/codes/submit/{id}',       CodesSubmitController::class, 'submit');

        // Contact forms — collective routes before per-listing
        $router->post('/contact',            ContactController::class, 'collectiveSubmit');
        $router->post('/contact/{id}',       ContactController::class, 'listingSubmit');

        // Affiliate applications — collective literal paths before parameterised {id} routes
        $router->post('/affiliate-apply/collective',        AffiliateApplyController::class, 'collectiveSubmit');
        $router->post('/affiliate-apply/{id}',        AffiliateApplyController::class, 'submit');

        // Password reset — confirm path before base route
        $router->post('/reset/{id}/confirm',  ResetController::class,   'submitConfirm');
        $router->post('/reset/{id}',          ResetController::class,   'submit');
    },

    // ------------------------------------------------------------------
    // Admin routes
    // ------------------------------------------------------------------
    'admin' => function (Router $router): void {

        // --- Authentication
        $router->get('/admin',         DashboardController::class, 'index');
        $router->get('/admin/statistics', StatisticsController::class, 'index');
        // Search across listings, members, affiliates and joined listings (reads only)
        $router->get('/admin/search', SearchController::class, 'index');
        $router->get('/admin/login',   AuthController::class,      'loginForm');
        $router->post('/admin/login',  AuthController::class,      'login');
        $router->post('/admin/logout', AuthController::class,      'logout');
        $router->get('/admin/forgot',          AuthController::class,      'forgotForm');
        $router->post('/admin/forgot',         AuthController::class,      'forgot');
        $router->get('/admin/reset/{token}',   AuthController::class,      'resetForm');
        $router->post('/admin/reset/{token}',  AuthController::class,      'reset');

        // --- Maintenance
        $router->post('/admin/maintenance/touch-all-updated',
            DashboardController::class, 'touchAllUpdated');
        $router->post('/admin/maintenance/bulk-touch-updated',
            DashboardController::class, 'bulkTouchUpdated');
        $router->post('/admin/listings/{id}/touch-updated',
            DashboardController::class, 'touchListing');
        $router->post('/admin/dismiss-update',
            DashboardController::class, 'dismissUpdate');
        $router->post('/admin/own-listings/dealt-with',
            OwnListingsController::class, 'dealtWith');
        $router->post('/admin/own-listings/not-mine',
            OwnListingsController::class, 'notMine');
        $router->post('/admin/own-listings/dismiss-note',
            OwnListingsController::class, 'dismissNote');
        $router->get('/admin/update',
            AdminUpdateController::class, 'index');
        $router->post('/admin/update/prepare',
            AdminUpdateController::class, 'prepare');
        $router->post('/admin/update/backup',
            AdminUpdateController::class, 'backup');
        $router->post('/admin/update/apply',
            AdminUpdateController::class, 'apply');
        $router->post('/admin/update/discard',
            AdminUpdateController::class, 'discard');
        $router->get('/admin/update/htaccess-new',
            AdminUpdateController::class, 'htaccessNew');
        $router->post('/admin/update/htaccess/accept-current',
            AdminUpdateController::class, 'acceptHtaccess');

        // --- Listings
        $router->get('/admin/listings',
            ListingController::class, 'index');
        $router->get('/admin/listings/add',      ListingController::class, 'addForm');
        $router->post('/admin/listings/add',     ListingController::class, 'add');
        $router->get('/admin/listings/global-templates',  ListingController::class, 'globalTemplates');
        $router->post('/admin/listings/global-templates', ListingController::class, 'saveGlobalTemplates');
        $router->post('/admin/listings/global-templates/reset-all', ListingController::class, 'resetAllGlobalTemplates');
        $router->post('/admin/listings/global-templates/preview', ListingController::class, 'globalTemplatesPreview');
        $router->post('/admin/templates/check', TemplateCheckController::class, 'check');
        $router->post('/admin/templates/check/dismiss', TemplateCheckController::class, 'dismiss');
        $router->get('/admin/templates/check-all', TemplateReportController::class, 'index');
        $router->post('/admin/listings/global-templates/template-pack/export',
            TemplatePackController::class, 'globalExport');
        $router->post('/admin/listings/global-templates/template-pack/export-zip',
            TemplatePackController::class, 'globalExportZip');
        $router->post('/admin/listings/global-templates/template-pack/import-preview',
            TemplatePackController::class, 'globalImportPreview');
        $router->post('/admin/listings/global-templates/template-pack/import-apply',
            TemplatePackController::class, 'globalImportApply');
        $router->get('/admin/listings/global-templates/template-pack/copy-source',
            TemplatePackController::class, 'globalCopySource');
        $router->post('/admin/listings/global-templates/template-pack/copy-apply',
            TemplatePackController::class, 'globalCopyApply');
        $router->get('/admin/listings/global-templates/template-pack/listings-for-copy',
            TemplatePackController::class, 'globalListingsForCopy');
        $router->get('/admin/listings/global-templates/template-revisions',
            TemplatePackController::class, 'globalRevisions');
        $router->get('/admin/listings/global-templates/template-revisions/{revisionId}',
            TemplatePackController::class, 'globalRevisionValue');
        $router->post('/admin/listings/global-templates/template-revisions/{revisionId}/restore',
            TemplatePackController::class, 'globalRestoreRevision');
        $router->post('/admin/listings/global-templates/template-revisions/flush',
            TemplatePackController::class, 'globalFlushRevisions');
        $router->get('/admin/listings/settings', ListingController::class, 'indexSettings');
        $router->post('/admin/listings/settings', ListingController::class, 'saveSettings');
        $router->post('/admin/listings/settings/send-overdue-now', ListingController::class, 'sendOverdueNow');
        $router->post('/admin/listings/bulk', ListingController::class, 'bulk');
        $router->get('/admin/collective',
            SettingsController::class, 'collectiveIndex');
        $router->post('/admin/collective/quick-actions/reorder',
            SettingsController::class, 'reorderQuickActions');
        $router->get('/admin/collective/templates',
            SettingsController::class, 'collectiveTemplates');
        $router->post('/admin/collective/templates/preview',
            SettingsController::class, 'previewCollectiveTemplate');
        $router->get('/admin/collective/snippets',
            SettingsController::class, 'collectiveSnippets');
        $router->get('/admin/collective/fanatically-bridges',
            SettingsController::class, 'fanaticallyBridges');
        $router->get('/admin/collective/settings',
            SettingsController::class, 'collectiveSettings');
        $router->post('/admin/collective/settings',
            SettingsController::class, 'saveCollectiveSettings');
        $router->get('/admin/listings/{id}',
            ListingController::class, 'show');
        $router->get('/admin/listings/{id}/edit',
            ListingController::class, 'edit');
        $router->post('/admin/listings/{id}/edit',
            ListingController::class, 'edit');
        $router->post('/admin/listings/{id}/finish-setup',
            ListingController::class, 'finishSetup');
        $router->post('/admin/listings/{id}/templates',
            ListingController::class, 'saveTemplates');
        $router->post('/admin/listings/{id}/templates/preview',
            ListingController::class, 'templatesPreview');
        $router->post('/admin/listings/{id}/templates/reset-all',
            ListingController::class, 'resetAllTemplates');
        // Old per-listing email-template routes — redirect to unified page
        $router->get('/admin/listings/{id}/email-templates',
            ListingController::class, 'emailTemplatesRedirect');
        $router->post('/admin/listings/{id}/email-templates',
            ListingController::class, 'emailTemplatesRedirect');
        $router->post('/admin/listings/{id}/embed',
            ListingController::class, 'saveEmbed');
        $router->post('/admin/listings/{id}/questions',
            FormQuestionsController::class, 'saveListing');
        $router->post('/admin/listings/{id}/update',
            ListingController::class, 'update');
        $router->post('/admin/listings/{id}/delete',
            ListingController::class, 'delete');
        $router->post('/admin/listings/{id}/delete-image',
            ListingController::class, 'deleteImage');
        $router->get('/admin/listings/{id}/edit-prefix',
            ListingController::class, 'editPrefix');
        $router->post('/admin/listings/{id}/edit-prefix',
            ListingController::class, 'editPrefix');

        // --- Members overview (pending across all listings)
        $router->get('/admin/members',
            MemberController::class, 'overview');
        $router->get('/admin/members/settings',
            MemberController::class, 'indexSettings');
        $router->post('/admin/members/settings',
            MemberController::class, 'saveSettings');

        // add is registered before {id} so 'add' isn't captured as a listing id.
        $router->get('/admin/members/add',
            MemberController::class, 'add');
        $router->post('/admin/members/add',
            MemberController::class, 'add');

        $router->post('/admin/members/approve-all-overview',
            MemberController::class, 'approveAllOverview');

        $router->post('/admin/members/pending-bulk',
            MemberController::class, 'pendingBulk');

        // Clean Up Countries, before {id} for the same reason
        $router->get('/admin/members/countries',
            CountryCleanupController::class, 'index');
        $router->post('/admin/members/countries/preview',
            CountryCleanupController::class, 'preview');
        $router->get('/admin/members/countries/preview',
            CountryCleanupController::class, 'showPreview');
        $router->get('/admin/members/countries/download',
            CountryCleanupController::class, 'download');
        $router->post('/admin/members/countries/backup',
            CountryCleanupController::class, 'backup');
        $router->post('/admin/members/countries/apply',
            CountryCleanupController::class, 'apply');

        // export-pending is registered before {id} so 'export-pending' isn't
        // captured as a listing id.
        $router->get('/admin/members/export-pending',
            MemberController::class, 'exportPending');

        // --- Members for a specific listing
        $router->get('/admin/members/{id}',
            MemberController::class, 'index');
        $router->get('/admin/members/{id}/edit',
            MemberController::class, 'edit');
        $router->post('/admin/members/{id}/edit',
            MemberController::class, 'edit');
        $router->post('/admin/members/{id}/approve',
            MemberController::class, 'approve');
        $router->post('/admin/members/{id}/reject',
            MemberController::class, 'reject');
        $router->post('/admin/members/{id}/delete',
            MemberController::class, 'deleteMember');
        $router->post('/admin/members/{id}/merge',
            MemberController::class, 'merge');
        $router->post('/admin/members/{id}/bulk',
            MemberController::class, 'bulk');
        $router->post('/admin/members/{id}/approve-all-pending',
            MemberController::class, 'approveAllPending');
        $router->get('/admin/members/{id}/export',
            MemberController::class, 'export');
        $router->get('/admin/members/{id}/emailmember',
            MemberController::class, 'emailMemberForm');
        $router->post('/admin/members/{id}/emailmember',
            MemberController::class, 'emailMemberSend');
        $router->get('/admin/members/{id}/email-selected',
            MemberController::class, 'emailSelectedForm');
        $router->post('/admin/members/{id}/email-selected/send',
            MemberController::class, 'emailSelectedSend');
        $router->post('/admin/members/{id}/email-selected/save-template',
            MemberController::class, 'emailSelectedSaveTemplate');

        // --- Codes for a specific listing
        //    Specific literal paths are registered before parameterised ones
        //    to prevent e.g. 'upload' or 'sizes' matching as {id}.
        $router->post('/admin/listings/{fid}/codes/upload',
            CodesController::class, 'upload');
        $router->post('/admin/listings/{fid}/codes/sizes/add',
            CodesController::class, 'addSize');
        $router->post('/admin/listings/{fid}/codes/sizes/{sid}/edit',
            CodesController::class, 'editSize');
        $router->post('/admin/listings/{fid}/codes/sizes/{sid}/delete',
            CodesController::class, 'deleteSize');
        $router->post('/admin/listings/{fid}/codes/categories/add',
            CodesController::class, 'addCategory');
        $router->post('/admin/listings/{fid}/codes/categories/{cid}/edit',
            CodesController::class, 'editCategory');
        $router->post('/admin/listings/{fid}/codes/categories/{cid}/delete',
            CodesController::class, 'deleteCategory');
        $router->post('/admin/listings/{fid}/codes/donors/add',
            CodesController::class, 'addDonor');
        $router->post('/admin/listings/{fid}/codes/donors/{did}/edit',
            CodesController::class, 'editDonor');
        $router->post('/admin/listings/{fid}/codes/donors/{did}/delete',
            CodesController::class, 'deleteDonor');
        $router->post('/admin/listings/{fid}/codes/bulk',
            CodesController::class, 'bulk');
        $router->get('/admin/listings/{fid}/codes/export',
            CodesController::class, 'export');
        $router->post('/admin/listings/{fid}/codes/reorder',
            CodesController::class, 'reorder');
        $router->post('/admin/listings/{fid}/codes/{id}/delete',
            CodesController::class, 'delete');
        $router->post('/admin/listings/{fid}/codes/{id}/size',
            CodesController::class, 'assignSize');
        $router->post('/admin/listings/{fid}/codes/{id}/categories',
            CodesController::class, 'assignCategories');
        $router->post('/admin/listings/{fid}/codes/{id}/donor',
            CodesController::class, 'assignDonor');
        $router->post('/admin/listings/{fid}/codes/{id}/status',
            CodesController::class, 'assignStatus');
        $router->post('/admin/listings/{fid}/codes/{id}/name',
            CodesController::class, 'assignName');
        $router->post('/admin/listings/{fid}/codes/{id}/update',
            CodesController::class, 'updateCode');

        // --- Additional fields for a specific listing
        $router->get('/admin/listings/{fid}/fields',
            FieldController::class, 'index');
        $router->post('/admin/listings/{fid}/fields/add',
            FieldController::class, 'add');
        $router->get('/admin/listings/{fid}/fields/{name}/edit',
            FieldController::class, 'edit');
        $router->post('/admin/listings/{fid}/fields/{name}/edit',
            FieldController::class, 'edit');
        $router->post('/admin/listings/{fid}/fields/{name}/delete',
            FieldController::class, 'delete');
        $router->post('/admin/listings/{fid}/fields/scan-template',
            FieldController::class, 'scanTemplate');
        $router->post('/admin/listings/{fid}/fields/apply-detected',
            FieldController::class, 'applyDetected');

        // --- Per-listing affiliate add
        $router->get('/admin/listings/{fid}/affiliates/add',
            AffiliateController::class, 'add');
        $router->post('/admin/listings/{fid}/affiliates/add',
            AffiliateController::class, 'add');

        // --- Affiliates
        $router->get('/admin/affiliates',
            AffiliateController::class, 'index');
        // Literal sub-paths registered before parameterised {id} routes
        $router->get('/admin/affiliates/pending',
            AffiliateController::class, 'pending');
        $router->get('/admin/affiliates/add',
            AffiliateController::class, 'add');
        $router->post('/admin/affiliates/add',
            AffiliateController::class, 'add');
        $router->post('/admin/affiliates/bulk',
            AffiliateController::class, 'bulk');
        $router->post('/admin/affiliates/reorder',
            AffiliateController::class, 'reorder');
        $router->get('/admin/affiliates/email',
            AffiliateController::class, 'emailCompose');
        $router->post('/admin/affiliates/email',
            AffiliateController::class, 'emailSend');
        $router->get('/admin/affiliates/{id}/edit',
            AffiliateController::class, 'editAffiliate');
        $router->post('/admin/affiliates/{id}/edit',
            AffiliateController::class, 'editAffiliate');
        $router->post('/admin/affiliates/{id}/toggle',
            AffiliateController::class, 'toggle');
        $router->post('/admin/affiliates/{id}/delete-image',
            AffiliateController::class, 'deleteImage');
        $router->post('/admin/affiliates/{id}/delete',
            AffiliateController::class, 'deleteAffiliate');
        $router->post('/admin/affiliates/{id}/approve',
            AffiliateController::class, 'approve');
        $router->post('/admin/affiliates/{id}/reject',
            AffiliateController::class, 'reject');
        $router->post('/admin/affiliates/{id}/re-approve',
            AffiliateController::class, 'reApprove');

        // --- Admin user management (list lives in Settings › Admin Details)
        $router->get('/admin/admin-users/add',
            AdminUsersController::class, 'addForm');
        $router->post('/admin/admin-users/add',
            AdminUsersController::class, 'add');
        $router->get('/admin/admin-users/{id}/edit',
            AdminUsersController::class, 'editForm');
        $router->post('/admin/admin-users/{id}/edit',
            AdminUsersController::class, 'edit');
        $router->post('/admin/admin-users/{id}/delete',
            AdminUsersController::class, 'delete');

        // --- Email Templates
        // Old URL → redirect to unified Emails page
        $router->get('/admin/email-templates', EmailTemplatesController::class, 'indexRedirect');
        $router->post('/admin/email-templates/save',
            EmailTemplatesController::class, 'save');
        $router->post('/admin/email-templates/reset',
            EmailTemplatesController::class, 'reset');
        $router->post('/admin/email-templates/toggle',
            EmailTemplatesController::class, 'toggleEnabled');
        $router->get('/admin/email-templates/password-switch',
            EmailPasswordController::class, 'review');
        $router->post('/admin/email-templates/password-switch',
            EmailPasswordController::class, 'apply');
        $router->post('/admin/email-templates/password-remove-stale',
            EmailPasswordController::class, 'removeStale');
        $router->post('/admin/email-templates/password-undo',
            EmailPasswordController::class, 'undo');

        // --- Settings
        $router->get('/admin/settings',
            SettingsController::class, 'index');
        $router->post('/admin/settings',
            SettingsController::class, 'updateGeneral');
        $router->post('/admin/settings/smtp',
            SettingsController::class, 'updateSmtp');
        $router->post('/admin/settings/templates',
            SettingsController::class, 'updateTemplates');
        $router->post('/admin/settings/templates/reset-all',
            SettingsController::class, 'resetAllTemplates');
        $router->post('/admin/settings/profile',
            SettingsController::class, 'updateProfile');
        $router->post('/admin/settings/devices/{id}/revoke',
            SettingsController::class, 'revokeDevice');
        $router->post('/admin/settings/devices/revoke-all',
            SettingsController::class, 'revokeAllDevices');
        $router->post('/admin/settings/test-email',
            SettingsController::class, 'testEmail');
        $router->post('/admin/settings/check-update',
            SettingsController::class, 'checkUpdate');
        $router->post('/admin/settings/check-http',
            SettingsController::class, 'checkHttp');
        $router->post('/admin/settings/import-visibility',
            SettingsController::class, 'saveImportVisibility');
        $router->post('/admin/settings/notifications',
            SettingsController::class, 'saveNotifications');
        $router->post('/admin/settings/own-listings/check',
            OwnListingsController::class, 'checkNow');
        $router->post('/admin/settings/default-theme',
            SettingsController::class, 'saveDefaultTheme');
        $router->post('/admin/settings/skin',
            SettingsController::class, 'saveSkin');

        // --- Joined listings
        $router->get('/admin/joined',
            JoinedController::class, 'index');
        $router->get('/admin/joined/add',
            JoinedController::class, 'add');
        $router->post('/admin/joined/add',
            JoinedController::class, 'add');
        $router->get('/admin/joined/{id}/edit',
            JoinedController::class, 'edit');
        $router->post('/admin/joined/{id}/edit',
            JoinedController::class, 'edit');
        $router->post('/admin/joined/{id}/delete',
            JoinedController::class, 'delete');
        $router->post('/admin/joined/{id}/delete-image',
            JoinedController::class, 'deleteImage');
        $router->post('/admin/joined/{id}/toggle',
            JoinedController::class, 'toggle');
        $router->post('/admin/joined/bulk',
            JoinedController::class, 'bulkAction');
        $router->get('/admin/joined/settings',
            JoinedController::class, 'settings');
        $router->post('/admin/joined/settings',
            JoinedController::class, 'settings');

        // --- Global Codes
        $router->get('/admin/codes',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'index');
        $router->get('/admin/codes/collective/export',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'exportCollective');
        $router->post('/admin/codes/collective-upload',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'uploadCollective');
        $router->post('/admin/codes/approve-all',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'approveAll');
        $router->post('/admin/codes/bulk',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'bulk');
        $router->post('/admin/codes/collective/bulk',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'bulkCollective');
        $router->post('/admin/codes/collective/reorder',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'reorderCollective');
        $router->post('/admin/codes/collective/{id}/update',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'updateCollective');
        $router->post('/admin/codes/collective/{id}/delete',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'deleteCollective');
        $router->post('/admin/codes/{id}/approve',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'approve');
        $router->post('/admin/codes/{id}/reject',
            \Luster\Controllers\Admin\GlobalCodesController::class, 'reject');

        // --- Categories
        $router->get('/admin/categories',
            CategoryController::class, 'index');
        $router->get('/admin/categories/add',
            CategoryController::class, 'addForm');
        $router->post('/admin/categories/add',
            CategoryController::class, 'add');
        $router->post('/admin/categories/seed',
            CategoryController::class, 'seed');
        $router->get('/admin/categories/{id}/edit',
            CategoryController::class, 'editForm');
        $router->post('/admin/categories/{id}/edit',
            CategoryController::class, 'edit');
        $router->post('/admin/categories/{id}/delete',
            CategoryController::class, 'delete');
        $router->post('/admin/categories/bulk',
            CategoryController::class, 'bulk');
        $router->get('/admin/categories/settings',
            CategoryController::class, 'settingsForm');
        $router->post('/admin/categories/settings',
            CategoryController::class, 'saveSettings');

        // --- Add-ons
        $router->get('/admin/addons',
            AddonsController::class, 'index');
        $router->post('/admin/addons/install',
            AddonsController::class, 'install');
        $router->post('/admin/addons/uninstall',
            AddonsController::class, 'uninstall');

        // --- Activity log
        $router->get('/admin/activitylog',
            ActivityLogController::class, 'index');
        $router->get('/admin/activitylog/export',
            ActivityLogController::class, 'export');
        $router->post('/admin/activitylog/flush',
            ActivityLogController::class, 'flush');

        // --- Error log
        $router->get('/admin/errorlog',
            ErrorLogController::class, 'index');
        $router->get('/admin/errorlog/export',
            ErrorLogController::class, 'export');
        $router->post('/admin/errorlog/flush',
            ErrorLogController::class, 'flush');

        // --- System info
        $router->get('/admin/sysinfo',
            SysInfoController::class, 'index');
        $router->post('/admin/sysinfo/backup',
            SysInfoController::class, 'backup');

        // --- TFL/TAFL approval URL lookup
        $router->post('/admin/tfl-lookup', TflLookupController::class, 'lookup');
        $router->post('/admin/tfl-lookup/clear-cache', TflLookupController::class, 'clearCache');

        // --- Template packs (export/import/copy/revisions) — per-listing
        $router->post('/admin/listings/{id}/template-pack/export',
            TemplatePackController::class, 'export');
        $router->post('/admin/listings/{id}/template-pack/export-zip',
            TemplatePackController::class, 'exportZip');
        $router->post('/admin/listings/{id}/template-pack/import-preview',
            TemplatePackController::class, 'importPreview');
        $router->post('/admin/listings/{id}/template-pack/import-apply',
            TemplatePackController::class, 'importApply');
        $router->get('/admin/listings/{id}/template-pack/copy-source',
            TemplatePackController::class, 'copySource');
        $router->post('/admin/listings/{id}/template-pack/copy-apply',
            TemplatePackController::class, 'copyApply');
        $router->get('/admin/listings/{id}/template-pack/listings-for-copy',
            TemplatePackController::class, 'listingsForCopy');

        // --- Template packs — collective templates
        $router->post('/admin/collective/templates/template-pack/export',
            TemplatePackController::class, 'collectiveExport');
        $router->post('/admin/collective/templates/template-pack/export-zip',
            TemplatePackController::class, 'collectiveExportZip');
        $router->post('/admin/collective/templates/template-pack/import-preview',
            TemplatePackController::class, 'collectiveImportPreview');
        $router->post('/admin/collective/templates/template-pack/import-apply',
            TemplatePackController::class, 'collectiveImportApply');
        $router->get('/admin/collective/templates/template-revisions',
            TemplatePackController::class, 'collectiveRevisions');
        $router->get('/admin/collective/templates/template-revisions/{revisionId}',
            TemplatePackController::class, 'collectiveRevisionValue');
        $router->post('/admin/collective/templates/template-revisions/{revisionId}/restore',
            TemplatePackController::class, 'collectiveRestoreRevision');
        $router->post('/admin/collective/templates/template-revisions/flush',
            TemplatePackController::class, 'collectiveFlushRevisions');
        $router->get('/admin/listings/{id}/template-revisions',
            TemplatePackController::class, 'revisions');
        $router->get('/admin/listings/{id}/template-revisions/{revisionId}',
            TemplatePackController::class, 'revisionValue');
        $router->post('/admin/listings/{id}/template-revisions/{revisionId}/restore',
            TemplatePackController::class, 'restoreRevision');
        $router->post('/admin/listings/{id}/template-revisions/flush',
            TemplatePackController::class, 'flushRevisions');

        // --- Link Checker
        $router->get('/admin/link-checker',
            LinkCheckerController::class, 'index');
        $router->get('/admin/link-checker/settings',
            LinkCheckerController::class, 'settings');
        $router->get('/admin/link-checker/all-ids',
            LinkCheckerController::class, 'allIds');
        $router->post('/admin/link-checker/settings',
            LinkCheckerController::class, 'settings');
        $router->post('/admin/link-checker/check-affiliate',
            LinkCheckerController::class, 'checkAffiliate');
        $router->post('/admin/link-checker/check-joined',
            LinkCheckerController::class, 'checkJoined');
        $router->post('/admin/link-checker/reset-affiliates',
            LinkCheckerController::class, 'resetAffiliates');
        $router->post('/admin/link-checker/reset-joined',
            LinkCheckerController::class, 'resetJoined');
        $router->post('/admin/link-checker/reset-all',
            LinkCheckerController::class, 'resetAll');
        $router->post('/admin/link-checker/apply-affiliate-redirect',
            LinkCheckerController::class, 'applyRedirectAffiliate');
        $router->post('/admin/link-checker/apply-joined-redirect',
            LinkCheckerController::class, 'applyRedirectJoined');
        $router->post('/admin/link-checker/tfl-lookup-joined',
            LinkCheckerController::class, 'tflLookupJoined');
        $router->post('/admin/link-checker/apply-tfl-url-joined',
            LinkCheckerController::class, 'applyTflUrlJoined');
        $router->post('/admin/link-checker/save-cron-settings',
            LinkCheckerController::class, 'saveCronSettings');
        $router->post('/admin/link-checker/scan-members',
            LinkCheckerController::class, 'scanMembers');
        $router->post('/admin/link-checker/check-member',
            LinkCheckerController::class, 'checkMember');
        $router->post('/admin/link-checker/apply-member-redirect',
            LinkCheckerController::class, 'applyRedirectMember');
        $router->post('/admin/link-checker/reset-members',
            LinkCheckerController::class, 'resetMembers');
        $router->post('/admin/link-checker/scan-member-ajax',
            LinkCheckerController::class, 'scanMemberAjax');
        $router->post('/admin/link-checker/check-backlink-member',
            LinkCheckerController::class, 'checkBacklinkMember');
        $router->post('/admin/link-checker/check-listed-joined',
            LinkCheckerController::class, 'checkListedJoined');

        // --- Feedback
        $router->get('/admin/feedback',  FeedbackController::class, 'showForm');
        $router->post('/admin/feedback', FeedbackController::class, 'submit');

        // --- Pending update approvals (list + detail live in Members overview)
        $router->post('/admin/pending-updates/approve-all',
            PendingUpdateController::class, 'approveAll');
        $router->post('/admin/pending-updates/bulk',
            PendingUpdateController::class, 'bulk');
        $router->post('/admin/pending-updates/{id}/approve',
            PendingUpdateController::class, 'approve');
        $router->post('/admin/pending-updates/{id}/reject',
            PendingUpdateController::class, 'reject');

        // --- Blacklist
        $router->get('/admin/blacklist',
            BlacklistController::class, 'index');
        $router->post('/admin/blacklist/add',
            BlacklistController::class, 'add');
        // Spam questions (literal paths, registered before the {id} route)
        $router->post('/admin/blacklist/questions',
            FormQuestionsController::class, 'saveCollective');
        $router->post('/admin/blacklist/questions/reset',
            FormQuestionsController::class, 'resetCollective');
        $router->post('/admin/blacklist/rules',
            BlacklistController::class, 'saveRules');
        $router->post('/admin/blacklist/{id}/delete',
            BlacklistController::class, 'delete');

        // --- Rate limits (literal sub-path registered before the parameterised route)
        $router->get('/admin/rate-limits',
            RateLimitsController::class, 'index');
        $router->post('/admin/rate-limits/clear-mine',
            RateLimitsController::class, 'clearMine');
        $router->post('/admin/rate-limits/{id}/clear',
            RateLimitsController::class, 'clear');


        // --- Import wizard
        // Literal sub-paths registered before parameterised {source} routes
        $router->get('/admin/import',
            ImportController::class, 'index');
        $router->get('/admin/import/settings',
            ImportController::class, 'settings');
        $router->post('/admin/import/settings',
            ImportController::class, 'settings');
        // Import history: every import's saved report, kept until it's deleted
        $router->get('/admin/import/history',
            ImportController::class, 'history');
        $router->get('/admin/import/runs/{id}',
            ImportController::class, 'showRun');
        $router->get('/admin/import/runs/{id}/report',
            ImportController::class, 'runReport');
        $router->post('/admin/import/runs/{id}/delete',
            ImportController::class, 'deleteRun');
        // Compare with Fanatically (reads both databases, saves what it found)
        $router->post('/admin/import/runs/{id}/compare',
            ImportController::class, 'compareRun');
        // Step 2: Connect (credentials)
        $router->get('/admin/import/{source}/connect',
            ImportController::class, 'connect');
        $router->post('/admin/import/{source}/connect',
            ImportController::class, 'connect');
        // configure → connect redirect (backward compatibility)
        $router->get('/admin/import/{source}/configure',
            ImportController::class, 'configure');
        $router->post('/admin/import/{source}/configure',
            ImportController::class, 'configure');
        // AJAX test connection
        $router->post('/admin/import/{source}/test-connection',
            ImportController::class, 'testConnection');
        // AJAX auto-detect legacy config credentials (opt-in, disabled by default)
        $router->post('/admin/import/{source}/detect-config',
            ImportController::class, 'detectConfig');
        // Step 3: Options (data types + image mode + ZIP upload)
        $router->get('/admin/import/{source}/options',
            ImportController::class, 'scope');
        $router->post('/admin/import/{source}/options',
            ImportController::class, 'scope');
        $router->post('/admin/import/{source}/zip-upload',
            ImportController::class, 'uploadZip');
        // Step 4: Preview (GET = browser followed redirect from scope POST; POST = back-compat)
        $router->get('/admin/import/{source}/preview',
            ImportController::class, 'preview');
        $router->post('/admin/import/{source}/preview',
            ImportController::class, 'preview');
        // The backup this import needs, from the Preview (Run needs one, or the owner's own)
        $router->post('/admin/import/{source}/backup',
            ImportController::class, 'backup');
        // Step 5: Run + result
        $router->post('/admin/import/{source}/run',
            ImportController::class, 'run');
        $router->get('/admin/import/{source}/result',
            ImportController::class, 'result');
        $router->post('/admin/import/{source}/forget',
            ImportController::class, 'forgetKept');
        $router->get('/admin/import/{source}/report',
            ImportController::class, 'downloadReport');
        // SQL dump upload (called from connect step)
        $router->post('/admin/import/{source}/upload-dump',
            ImportController::class, 'uploadDump');

        // --- Fanatically template rescue (Plan A)
        $router->get('/admin/import/fanatically/templates',
            ImportController::class, 'templateImport');
        $router->post('/admin/import/fanatically/templates',
            ImportController::class, 'templateImport');
        $router->get('/admin/import/fanatically/templates/preview',
            ImportController::class, 'templatePreview');
        $router->post('/admin/import/fanatically/templates/folders',
            ImportController::class, 'templateFolders');
        $router->get('/admin/import/fanatically/templates/download',
            ImportController::class, 'templateDownload');
        $router->post('/admin/import/fanatically/templates/apply',
            ImportController::class, 'templateApply');
        $router->get('/admin/import/fanatically/templates/report',
            ImportController::class, 'templateReport');
        $router->get('/admin/import/fanatically/templates/bundle',
            ImportController::class, 'templateBundle');

        // --- Embed codes + compat test
        $router->get('/admin/embed-codes',
            EmbedCodesController::class, 'index');
        $router->get('/admin/embed-codes/preview',
            EmbedCodesController::class, 'preview');
        $router->get('/admin/compat-test',
            EmbedCodesController::class, 'compatTest');
        $router->post('/admin/compat-test',
            EmbedCodesController::class, 'compatTest');

        // --- Compat bridge downloads
        $router->get('/admin/compat-bridge/{set}',
            SettingsController::class, 'compatBridgeDownload');

        // --- Import members (targeted SQL member import)
        $router->get('/admin/import-members',
            ImportMembersController::class, 'landing');
        $router->post('/admin/import-members/upload',
            ImportMembersController::class, 'upload');
        $router->get('/admin/import-members/preview',
            ImportMembersController::class, 'preview');
        $router->post('/admin/import-members/choose',
            ImportMembersController::class, 'choose');
        $router->post('/admin/import-members/run',
            ImportMembersController::class, 'run');
        $router->get('/admin/import-members/result',
            ImportMembersController::class, 'result');

// --- Unified Emails page
        $router->get('/admin/emails',
            EmailsController::class, 'index');
        $router->post('/admin/emails/preview',
            BulkEmailController::class, 'preview');
        $router->post('/admin/emails/send',
            BulkEmailController::class, 'send');
        // Back to the composer with the draft (in the session, never the URL)
        $router->post('/admin/emails/edit',
            BulkEmailController::class, 'edit');

        // --- Saved email templates (old URL → redirect)
        $router->get('/admin/new-email-template',
            BulkEmailController::class, 'savedEmailsRedirect');
        $router->post('/admin/new-email-template/save',
            BulkEmailController::class, 'saveTemplate');
        $router->post('/admin/new-email-template/{id}/delete',
            BulkEmailController::class, 'deleteTemplate');
        $router->post('/admin/new-email-template/{id}/update',
            BulkEmailController::class, 'updateTemplate');
    },

];
