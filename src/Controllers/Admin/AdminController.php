<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Abstract base class that every admin controller extends. Provides the
 adminLayout() method, which renders a page inside the Velvet Geode admin
 shell (layout.php) with sidebar highlighting, breadcrumbs, and flash
 messages. Also supplies shared helpers for building admin URLs, breadcrumb
 arrays, and config lookups so subclasses stay focused on their own logic.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\Captcha;
use Luster\Core\Response;
use Luster\Support\FormGuard;
use Luster\Support\FormQuestions;
use Luster\Support\TemplateCheck\AfterSave;

/**
 * Abstract base for all admin controllers.
 *
 * Provides adminLayout() — the single shared method for rendering an admin
 * page inside the Velvet Geode shell (layout.php).
 *
 * Usage in subclasses:
 *   return $this->adminLayout('admin/foo/index.php', 'Page Title', 'section', $data);
 *   return $this->adminLayout('admin/foo/edit.php',  'Edit Foo',   'section', $data, '', [
 *       $this->crumb('Foo', $this->adminUrl('/admin/foo')),
 *       $this->crumb('Bar'),
 *   ]);
 */
abstract class AdminController
{
    public function __construct(protected readonly Application $app) {}

    /**
     * Renders an admin page inside the Velvet Geode layout shell.
     *
     * @param string $template     Path relative to templates/ (e.g. 'admin/foo/index.php')
     * @param string $pageTitle    Value of $page_title in the layout
     * @param string $section      Value of $current_section (drives sidebar highlight)
     * @param array  $data         Variables injected into the inner content template
     * @param string $pageSubtitle Optional legacy breadcrumb subtitle
     * @param array<int,array{label:string,url?:string|null}> $breadcrumbs Structured topbar breadcrumbs
     */
    protected function adminLayout(
        string $template,
        string $pageTitle,
        string $section,
        array  $data         = [],
        string $pageSubtitle = '',
        array  $breadcrumbs  = [],
    ): Response {
        $view      = $this->app->getView();
        $config    = $this->app->getConfig();
        $session   = $this->app->getSession();
        $baseUrl   = $this->app->getBaseUrl();
        $csrfToken = $this->app->getCSRF()->token();
        $pageBreadcrumbs = $breadcrumbs !== []
            ? $this->normalizeBreadcrumbs($breadcrumbs)
            : $this->breadcrumbsFromSubtitle($pageSubtitle);

        // The line a template or email save left for this page (AfterSave), shown once.
        $templateCheck = $session->get(AfterSave::FLASH);
        $session->remove(AfterSave::FLASH);

        $inner = $view->render($template, array_merge($this->app->getAdminNavData(), $data, [
            'base_url'             => $baseUrl,
            'csrf_token'           => $csrfToken,
            'template_check_flash' => is_array($templateCheck) ? $templateCheck : null,
        ]));

        return Response::html($view->render('admin/layout.php', array_merge([
            'page_title'       => $pageTitle,
            'page_subtitle'    => $pageSubtitle,
            'page_breadcrumbs' => $pageBreadcrumbs,
            'site_name'        => (string) $config->get('site_name', 'Luster'),
            'admin_username'   => (string) $session->get('lstr_admin_username', ''),
            'csrf_token'       => $csrfToken,
            'current_section'  => $section,
            'base_url'         => $baseUrl,
            'content'          => $inner,
        ], $this->app->getAdminNavData())));
    }

    /**
     * Creates a structured breadcrumb item for the admin topbar.
     *
     * @return array{label:string,url?:string|null}
     */
    protected function crumb(string $label, ?string $url = null): array
    {
        $crumb = ['label' => trim($label)];
        if ($url !== null && trim($url) !== '') {
            $crumb['url'] = $url;
        }

        return $crumb;
    }

    /**
     * Builds an absolute admin URL by joining the base URL with $path.
     */
    protected function adminUrl(string $path = ''): string
    {
        $base = rtrim($this->app->getBaseUrl(), '/');
        $path = '/' . ltrim($path, '/');

        return $base . ($path === '/' ? '' : $path);
    }

    /**
     * Ensures a subdirectory of public/uploads/ exists with a hardening
     * .htaccess guard that blocks PHP (and other script) execution.
     * $subdir is a literal, hardcoded path segment under public/uploads/
     * (e.g. 'listings', 'joined', 'wishlist') — callers own that value; it
     * is never derived from request input. Delegates to UploadDirectoryGuard,
     * the single shared source of truth also used by ImageMigrator (the
     * import wizard's own image-writing path) — see that class.
     */
    protected function ensureUploadSubdirectory(string $subdir): string
    {
        return \Luster\Core\UploadDirectoryGuard::ensure(LUSTER_BASE . '/public/uploads/' . $subdir);
    }

    /**
     * A new-submission form preview's question and hidden fields (FormGuard),
     * made in preview mode: nothing goes in the session, so a preview never
     * replaces what a public form open in another tab is waiting for. The
     * question is one of the collective's (or the built-ins): a preview shows the
     * template's layout, not one listing's question.
     *
     * @return array{0: string, 1: string} The question, and the hidden fields
     */
    protected function previewForm(string $formKey): array
    {
        return FormGuard::preview(function () use ($formKey): array {
            $db    = $this->app->getDatabase();
            $guard = new FormGuard($db);
            $id    = $guard->open($formKey, 0);
            return [Captcha::getQuestion($id, 0, new FormQuestions($db)), $guard->fields($id)];
        });
    }

    /** A member form preview's hidden trap (FormGuard). It keeps nothing in the session. */
    protected function previewTrap(): string
    {
        return (new FormGuard($this->app->getDatabase()))->trapField();
    }

    /**
     * Where the Finish Setting Up button posts, or '' when it shouldn't show: a listing
     * that names a table already, even a missing one, or a layout Luster can't make one on.
     */
    protected function finishSetupAction(\Luster\Models\Listing $listing, \Luster\Repositories\ListingRepo $listings): string
    {
        return $listing->dbprefix === '' && $listings->supportsInsert()
            ? $this->app->getBaseUrl() . '/admin/listings/' . $listing->id . '/finish-setup'
            : '';
    }

    /**
     * Validates and normalises a raw breadcrumb array, dropping entries with
     * empty labels and trimming whitespace from all strings.
     *
     * @param array<int,array{label:string,url?:string|null}> $breadcrumbs
     * @return array<int,array{label:string,url?:string|null}>
     */
    private function normalizeBreadcrumbs(array $breadcrumbs): array
    {
        $out = [];
        foreach ($breadcrumbs as $crumb) {
            $label = trim((string) ($crumb['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $item = ['label' => $label];
            $url = trim((string) ($crumb['url'] ?? ''));
            if ($url !== '') {
                $item['url'] = $url;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Keeps legacy subtitle strings visible while pages migrate to breadcrumbs.
     *
     * @return array<int,array{label:string,url?:string|null}>
     */
    private function breadcrumbsFromSubtitle(string $subtitle): array
    {
        $subtitle = trim($subtitle);
        if ($subtitle === '') {
            return [];
        }

        $parts = preg_split('/\s*(?:›|>)\s*/u', $subtitle) ?: [$subtitle];
        $crumbs = [];
        foreach ($parts as $part) {
            $label = trim($part);
            if ($label !== '') {
                $crumbs[] = ['label' => $label];
            }
        }

        return $crumbs;
    }
}
