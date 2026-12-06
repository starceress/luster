<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The menu at the top of every KIM page: View List | Join KIM | Update Details |
 Forgot Password, the page the visitor is on in bold. Works out where each of the
 four KIM pages is, one rule for every KIM embed, so the menu always agrees with
 itself. Pure functions with no DB calls.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

use Luster\Core\View;

/**
 * The KIM embeds draw it on their built-in pages and fill {kim_nav} with it in a
 * saved template, so an owner can move or delete it there.
 */
final class KimNav
{
    /** Each KIM page and what the menu calls it, in the menu's order. */
    public const PAGES = [
        'list'   => 'View List',
        'signup' => 'Join KIM',
        'update' => 'Update Details',
        'reset'  => 'Forgot Password',
    ];

    /** The Collective Settings box (KIM Page URLs) for each page. */
    public const SETTINGS = [
        'list'   => 'kim_url_list',
        'signup' => 'kim_url_signup',
        'update' => 'kim_url_update',
        'reset'  => 'kim_url_reset',
    ];

    /** The usual file name of each page, for when nothing's saved. */
    public const DEFAULT_PAGES = [
        'list'   => 'kim.php',
        'signup' => 'kim-join.php',
        'update' => 'kim-update.php',
        'reset'  => 'kim-reset.php',
    ];

    /**
     * Where each KIM page is: the host page's own address when it set one
     * ($luster_kim_list_url and the like; '' leaves that page out of the menu), else
     * what's saved in Collective Settings, else the usual file name (KimPageLink).
     *
     * @param array<string, string|null> $saved    The four settings, by setting name.
     * @param string                     $siteUrl  The Website Public URL.
     * @param array<string, string|null> $hostPage The host page's own addresses by page
     *                                             ('list', 'signup', 'update', 'reset'),
     *                                             null where it didn't set one.
     * @return array<string, string> Each page's address by page, '' for none.
     */
    public static function urls(array $saved, string $siteUrl, array $hostPage): array
    {
        $urls = [];
        foreach (self::SETTINGS as $page => $setting) {
            $own = $hostPage[$page] ?? null;
            $urls[$page] = $own !== null
                ? (string) $own
                : (string) KimPageLink::to($saved[$setting] ?? null, $siteUrl, self::DEFAULT_PAGES[$page]);
        }

        return $urls;
    }

    /**
     * The menu. The page the visitor is on is in bold, and isn't a link, unless
     * $linkCurrent: one listing's sign-ups are part of View List, and its bold
     * "View List" goes back to the whole list. A page with no address is left out.
     *
     * @param array<string, string> $urls From urls().
     */
    public static function html(array $urls, string $current, bool $linkCurrent = false): string
    {
        $items = [];
        foreach (self::PAGES as $page => $label) {
            $url = (string) ($urls[$page] ?? '');
            if ($page === $current) {
                $items[] = $linkCurrent && $url !== ''
                    ? '<a href="' . View::e($url) . '"><strong>' . View::e($label) . '</strong></a>'
                    : '<strong aria-current="page">' . View::e($label) . '</strong>';
            } elseif ($url !== '') {
                $items[] = '<a href="' . View::e($url) . '">' . View::e($label) . '</a>';
            }
        }

        return '<p class="fl-kim-nav">' . implode(' | ', $items) . '</p>';
    }
}
