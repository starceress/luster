<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Members, Clean Up Countries: choose listings and the spellings saved in them, preview
 and download what would change, then change it.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\BackupRecord;
use Luster\Core\BackupService;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CountryCleanup;
use Luster\Support\CountryCleanupFiles;
use Luster\Support\CountryCleanupRefused;

/**
 * The pages round Support\CountryCleanup, which checks and does everything.
 *
 * The session keeps one preview (PREVIEW: the record of its list file), the spellings
 * previews have already accepted for the same listings and country (ACCEPTED), and the last
 * choices, to fill the form in again after a refusal (CHOICES). Download and Apply only ever
 * use the kept preview: they carry no choices at all, only the `revision` of the preview
 * their page was showing. Another tab can have replaced it since, and then they're turned
 * away (isShown()), so nobody applies a preview they weren't looking at.
 */
final class CountryCleanupController extends AdminController
{
    private const PREVIEW  = 'lstr_country_preview';
    private const ACCEPTED = 'lstr_country_accepted';
    private const CHOICES  = 'lstr_country_choices';

    private const PATH = '/admin/members/countries';

    /**
     * @param CountryCleanupFiles|null           $files   In storage/cache when null.
     * @param (\Closure(string): void)|null      $onStep  Tests only (CountryCleanup).
     */
    public function __construct(
        Application $app,
        private readonly ?CountryCleanupFiles $files = null,
        private readonly ?\Closure $onStep = null,
    ) {
        parent::__construct($app);
    }

    // -----------------------------------------------------------------------
    // GET /admin/members/countries
    // -----------------------------------------------------------------------

    /** The listings to look in, the spellings saved in them, and the country to change them to. */
    public function index(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $error   = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_error');
        $choices = $session->get(self::CHOICES);
        $session->remove(self::CHOICES);
        $choices = is_array($choices) ? $choices : [];

        $cleanup  = $this->cleanup();
        $listings = $cleanup->listings();
        $ids      = array_map(static fn ($l): int => (int) $l->id, $listings);

        $asked  = $request->query('listings');
        $chosen = $ids;
        if (isset($choices['listings'])) {
            $chosen = array_values(array_intersect($ids, $choices['listings']));
        } elseif (is_array($asked) || $request->query('show') !== null) {
            $chosen = array_values(array_intersect($ids, self::ints($asked)));
            if ($chosen === [] && $error === '') {
                $error = 'Choose at least one listing.';
            }
        }

        return $this->page('countries.php', [
            'error'     => $error,
            'listings'  => $listings,
            'chosen'    => $chosen,
            'found'     => $chosen === [] ? ['spellings' => [], 'problems' => []] : $cleanup->spellings($chosen),
            'sources'   => $choices['sources'] ?? [],
            'target'    => (string) ($choices['target'] ?? ''),
            'rejected'  => (string) $this->app->getConfig()->get('enth_table_prefix', '') === '',
            'open'      => $this->kept() !== null && !$this->tooOld($this->kept()),
        ]);
    }

    // -----------------------------------------------------------------------
    // POST and GET /admin/members/countries/preview
    // -----------------------------------------------------------------------

    /** Makes the preview and its list, then shows it. Nothing about members is saved. */
    public function preview(Request $request, array $params): Response
    {
        $session  = $this->app->getSession();
        $listings = self::ints($request->post('listings'));
        $sources  = self::spellings($request->post('sources'));
        $target   = $request->post('target', '');
        $target   = is_string($target) ? $target : '';

        set_time_limit(0);
        sort($listings);
        $accepted = $session->get(self::ACCEPTED);
        $accepted = is_array($accepted) && ($accepted['listings'] ?? null) === $listings && ($accepted['target'] ?? null) === $target
            ? (array) ($accepted['sources'] ?? []) : [];
        try {
            $preview = $this->cleanup()->preview($listings, $sources, $target, $accepted);
        } catch (CountryCleanupRefused $e) {
            $session->set(self::CHOICES, ['listings' => $listings, 'sources' => $sources, 'target' => $target]);

            return $this->back($e->getMessage());
        }

        $old = $this->kept();
        if ($old !== null) {
            $this->files()->discard($old['handle']);
        }
        $this->keep($preview);
        $session->set(self::ACCEPTED, [
            'listings' => $listings, 'target' => $target,
            'sources'  => array_values(array_unique(array_merge($accepted, $preview['sources']), SORT_STRING)),
        ]);

        return Response::redirect($this->adminUrl(self::PATH . '/preview'));
    }

    public function showPreview(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $preview = $this->kept();
        if ($preview === null) {
            return Response::redirect($this->adminUrl(self::PATH));
        }
        if ($this->tooOld($preview)) {
            return $this->refused(new CountryCleanupRefused(CountryCleanup::TOO_OLD, true));
        }
        $error = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_error');

        return $this->previewPage($preview, $error);
    }

    /** @param array<string, mixed> $preview */
    private function previewPage(array $preview, string $error = '', string $notice = ''): Response
    {
        try {
            $backup = BackupRecord::counting($this->backupRecord()->made(), 'database', time());
        } catch (\Throwable) {
            $backup = null;
        }

        return $this->page('countries-preview.php', [
            'error' => $error, 'notice' => $notice, 'preview' => $preview, 'backup' => $backup,
        ], 'Preview');
    }

    // -----------------------------------------------------------------------
    // GET /admin/members/countries/download
    // -----------------------------------------------------------------------

    /** The preview's own list, as it was written. It stays for Apply, and is locked while it's sent. */
    public function download(Request $request, array $params): Response
    {
        $preview = $this->kept();
        if ($preview === null) {
            return $this->back('This preview is out of date. Choose the spellings and preview them again.');
        }
        if (!self::isShown($preview, $request->query('preview'))) {
            return $this->refused(new CountryCleanupRefused("That page was showing an older preview, so its list wasn't downloaded. This is your newest preview."));
        }
        try {
            $lock = $this->cleanup()->hold($preview, false);
        } catch (CountryCleanupRefused $e) {
            return $this->refused($e);
        }

        return Response::streamFile($this->files()->list($preview['handle']), 'country-cleanup-' . date('Y-m-d') . '.csv', 'text/csv; charset=UTF-8', false, $lock);
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/countries/backup
    // -----------------------------------------------------------------------

    /** Makes and downloads a database backup. BackupService notes it, which is what Apply looks for. */
    public function backup(Request $request, array $params): Response
    {
        try {
            $service = new BackupService($this->app->getDatabase(), $this->app->getBasePath(), (string) $this->app->getConfig()->get('enth_table_prefix', ''));
            $service->cleanupStale();
            $backup = $service->createZip('database');
        } catch (\Throwable $e) {
            error_log('[Luster] Clean Up Countries: the backup failed: ' . $e::class . ': ' . $e->getMessage());
            $this->app->getSession()->set('lstr_flash_error', 'Luster couldn\'t make the backup: ' . $e->getMessage());

            return Response::redirect($this->adminUrl(self::PATH . '/preview'));
        }

        return Response::streamFile($backup['path'], $backup['filename'], 'application/zip');
    }

    // -----------------------------------------------------------------------
    // POST /admin/members/countries/apply
    // -----------------------------------------------------------------------

    /** Changes what the kept preview lists, once there's a backup and nothing has changed since. */
    public function apply(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $preview = $this->kept();
        if ($preview === null) {
            return $this->back('That preview was already applied, or is out of date. Nothing more was changed.');
        }
        if (!self::isShown($preview, $request->post('preview'))) {
            return $this->refused(new CountryCleanupRefused('That page was showing an older preview, so nothing was changed. This is your newest preview: check it before you apply it.'));
        }
        $missing = $this->backupMissing($request->post('own_backup') === '1');
        if ($missing !== null) {
            return $this->previewPage($preview, $missing);
        }

        // A closed tab doesn't stop it halfway.
        ignore_user_abort(true);
        set_time_limit(0);
        try {
            $result = $this->cleanup()->apply($preview);
        } catch (CountryCleanupRefused $e) {
            return $this->refused($e);
        }

        if ($result['changed']) {
            return $this->previewPage($this->keep($result['preview']), '', 'Something changed since your preview, so nothing was changed yet. Check the new numbers and download the list again, then apply it.');
        }
        $session->remove(self::PREVIEW);
        if (!$result['stopped']) { // otherwise its line would go into the transaction nobody could end
            $this->log($result, $request);
        }

        return $this->page('countries-result.php', ['result' => $result], 'Result');
    }

    /** Why Apply can't start for want of a backup (S1), or null when it can. */
    private function backupMissing(bool $ownBackup): ?string
    {
        if ($ownBackup) {
            return null;
        }
        $or = 'or select "I have my own backup from before this cleanup". Nothing was changed.';
        try {
            $made = $this->backupRecord()->made();
        } catch (\Throwable) {
            return "Luster couldn't read when it last made a backup. Download one below, {$or}";
        }

        return BackupRecord::counting($made, 'database', time()) !== null
            ? null
            : "Back up first: Luster needs a backup from the last 24 hours. Download one below, {$or}";
    }

    private function backupRecord(): BackupRecord
    {
        return new BackupRecord(new SiteSettingsRepo($this->app->getDatabase()));
    }

    /** One line in the Activity Log. It never stops the result from showing. */
    private function log(array $result, Request $request): void
    {
        $preview   = $result['preview'];
        $spellings = array_map(static fn (string $s): string => '"' . mb_substr($s, 0, 60) . '"', array_slice($preview['sources'], 0, 10));
        $more      = count($preview['sources']) - count($spellings);
        $members   = array_sum(array_column($result['tables'], 'done'));
        $least     = in_array(true, array_column($result['tables'], 'unsure'), true) ? 'at least ' : '';
        try {
            (new ActivityRepo($this->app->getDatabase()))->log(
                (int) $this->app->getSession()->get('lstr_admin_id'),
                'members.clean_countries',
                'Changed ' . implode(', ', $spellings) . ($more > 0 ? " and {$more} more" : '') . " to \"{$preview['target']}\" for {$least}{$members} member(s)"
                    . " and {$result['requests']['done']} waiting update request(s)",
                $request->ip(),
            );
        } catch (\Throwable $e) {
            error_log('[Luster] Clean Up Countries: the activity log could not be written: ' . $e->getMessage());
        }
    }

    // -----------------------------------------------------------------------
    // Shared
    // -----------------------------------------------------------------------

    private function cleanup(): CountryCleanup
    {
        return new CountryCleanup($this->app->getDatabase(), $this->app->getConfig(), $this->files(), $this->onStep);
    }

    private function files(): CountryCleanupFiles
    {
        return $this->files ?? new CountryCleanupFiles($this->app->getBasePath() . '/storage/cache');
    }

    /**
     * Makes this the session's preview, under a revision of its own: new for every preview,
     * also when Apply finds something changed and makes the list again.
     *
     * @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    private function keep(array $preview): array
    {
        $preview['revision'] = bin2hex(random_bytes(16));
        $this->app->getSession()->set(self::PREVIEW, $preview);

        return $preview;
    }

    /**
     * Whether the page a request came from was showing the kept preview.
     *
     * @param array<string, mixed> $preview
     */
    private static function isShown(array $preview, mixed $revision): bool
    {
        return is_string($revision) && hash_equals($preview['revision'], $revision);
    }

    /**
     * The session's preview, or null when there's none (or it isn't one this version made).
     *
     * @return array<string, mixed>|null
     */
    private function kept(): ?array
    {
        $kept = $this->app->getSession()->get(self::PREVIEW);
        foreach (['handle', 'hash', 'target', 'revision'] as $key) {
            if (!is_array($kept) || !is_string($kept[$key] ?? null)) {
                return null;
            }
        }
        foreach (['listings', 'sources', 'tables'] as $key) {
            if (!is_array($kept[$key] ?? null)) {
                return null;
            }
        }

        return is_int($kept['time'] ?? null) ? $kept : null;
    }

    /** @param array<string, mixed> $preview */
    private function tooOld(array $preview): bool
    {
        return $preview['time'] < $this->files()->now() - CountryCleanupFiles::LIFETIME;
    }

    /** Back to the kept preview with why, or to the start when that preview can't be used again. */
    private function refused(CountryCleanupRefused $e): Response
    {
        if ($e->previewIsGone) {
            $kept = $this->kept();
            if ($kept !== null) {
                $this->files()->discard($kept['handle']);
                $this->app->getSession()->set(self::CHOICES, ['listings' => $kept['listings'], 'sources' => $kept['sources'], 'target' => $kept['target']]);
            }
            $this->app->getSession()->remove(self::PREVIEW);

            return $this->back($e->getMessage());
        }
        $this->app->getSession()->set('lstr_flash_error', $e->getMessage());

        return Response::redirect($this->adminUrl(self::PATH . '/preview'));
    }

    private function back(string $message): Response
    {
        $this->app->getSession()->set('lstr_flash_error', $message);

        return Response::redirect($this->adminUrl(self::PATH));
    }

    /** @param array<string, mixed> $data */
    private function page(string $template, array $data, string $step = ''): Response
    {
        $crumbs = [
            $this->crumb('Members', $this->adminUrl('/admin/members')),
            $this->crumb('Clean Up Countries', $step === '' ? null : $this->adminUrl(self::PATH)),
        ];
        if ($step !== '') {
            $crumbs[] = $this->crumb($step);
        }

        return $this->adminLayout('admin/members/' . $template, 'Clean Up Countries', 'members', $data, '', $crumbs);
    }

    /** @return list<int> */
    private static function ints(mixed $posted): array
    {
        $ints = [];
        foreach (is_array($posted) ? $posted : [] as $value) {
            if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1) {
                $ints[(int) $value] = true;
            }
        }

        return array_keys($ints);
    }

    /**
     * The spellings a form sent. Each goes to the browser and back as hex, because a browser
     * changes line breaks in a value, and a spelling has to come back byte for byte.
     *
     * @return list<string>
     */
    private static function spellings(mixed $posted): array
    {
        $found = [];
        foreach (is_array($posted) ? $posted : [] as $value) {
            if (is_string($value) && $value !== '' && strlen($value) % 2 === 0 && ctype_xdigit($value)) {
                $found[] = (string) hex2bin($value);
            }
        }

        return $found;
    }
}
