<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The menu at the top of every KIM page: View List | Join KIM | Update Details |
 Forgot Password, the page the visitor is on in bold. Works out where each of the
 four KIM pages is, one rule for every KIM embed, so the menu always agrees with
 itself, and fills a KIM template's menu and page tokens ({kim_list_url} and the
 like). Pure functions with no DB calls.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

use Luster\Core\TemplateEngine;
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

    /** The token for each page's address: {kim_list_url}, {kim_join_url}, {kim_update_url}, {kim_reset_url}. */
    public const TOKENS = [
        'list'   => 'kim_list_url',
        'signup' => 'kim_join_url',
        'update' => 'kim_update_url',
        'reset'  => 'kim_reset_url',
    ];

    /** Older names for three of them, still filled: saved templates and packs have them. */
    public const OLD_TOKENS = [
        'kim_overview_url'  => 'list',
        'kim_signup_url'    => 'signup',
        'lost_password_url' => 'reset',
    ];

    /**
     * Where each KIM page is: the host page's own address when it set one
     * ($luster_kim_list_url, $luster_kim_join_url (older name $luster_kim_signup_url),
     * $luster_kim_update_url, $luster_kim_reset_url; '' leaves that page out of the menu), else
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

    /**
     * A KIM template with {kim_nav} and every page token filled in (TOKENS and
     * OLD_TOKENS, escaped), and their {if_...} blocks kept or dropped (dropped when
     * the page has no address). For the template itself, before anything a visitor
     * typed goes in, so a name that reads like a token stays text. All in one pass,
     * with $extra (token => HTML, already escaped) for the page's other own tokens.
     *
     * @param array<string, string> $urls  From urls().
     * @param array<string, string> $extra
     */
    public static function fill(string $template, array $urls, string $nav, array $extra = []): string
    {
        $conditions = [];
        $tokens     = [KimFormLinks::NAV => $nav] + $extra;
        foreach (array_flip(self::TOKENS) + self::OLD_TOKENS as $token => $page) {
            $url                        = (string) ($urls[$page] ?? '');
            $conditions[$token]         = $url !== '';
            $tokens['{' . $token . '}'] = View::e($url);
        }

        return strtr(TemplateEngine::conditionals($template, $conditions), $tokens);
    }
}
