<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Draws the KIM list's grouped view from the Collective Templates' KIM Grouped
 View template, with the navigation a saved template may have left out.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

use Luster\Core\TemplateEngine;
use Luster\Core\View;

/**
 * The grouped view's HTML (collective_kim_list_grouped_template):
 *  - page level: {if_has_kim_members}, {if_no_kim_members}, {pagination} and
 *    {site_name};
 *  - {each_kim_listing}, once a listing: {listing_title}, {listing_subject},
 *    {listing_subject_or_title}, {listing_url}, {listing_kim_count},
 *    {listing_kim_more_url}, {if_listing_kim_more}, and {if_listing_subject} and
 *    {if_listing_title} (whether the listing has one);
 *  - inside it, {each_kim_member}: {member_name}, {member_url}, {if_member_url}
 *    and {if_no_member_url}.
 *
 * Conditions always run before names go in, and members' names go in last: they
 * come from the public sign-up form, so a name that reads like a token or a
 * condition stays text.
 *
 * The navigation can't go missing (a saved template can leave it out, and then
 * everyone after the first page would be unreachable):
 *  - without {pagination}, Luster's pagination goes after the template;
 *  - a capped group whose {each_kim_listing} loop has no {listing_kim_more_url}
 *    gets the default "See all N" line at its end.
 * Pagination::render() gives '' for a single page, so a list that fits adds nothing.
 */
final class KimGroupedList
{
    /**
     * @param list<array{title: string, subject: string, subject_or_title: string, url: string, count: int, more_url: string, members: list<object>}> $groups
     *        One entry for each group on this page. more_url is '' when the group isn't capped;
     *        each member has ->name and ->url.
     */
    public static function render(string $template, array $groups, string $pagination, string $siteName): string
    {
        $template      = str_replace('{site_name}', View::e($siteName), $template);
        $loopInner     = preg_match('/\{each_kim_listing\}(.*?)\{\/each_kim_listing\}/s', $template, $m) === 1 ? $m[1] : '';
        $loopHasMore   = str_contains($loopInner, '{listing_kim_more_url}');
        $hasPagination = str_contains($template, '{pagination}');
        $hasGroups     = $groups !== [];

        $html = TemplateEngine::conditionals($template, ['has_kim_members' => $hasGroups, 'no_kim_members' => !$hasGroups]);
        $html = TemplateEngine::tokens($html, [], ['pagination' => $pagination]);
        $html = TemplateEngine::loop($html, 'kim_listing', $groups, static function (string $inner, array $group) use ($loopHasMore): string {
            $more  = $group['more_url'] !== '';
            $inner = TemplateEngine::conditionals($inner, [
                'listing_kim_more' => $more,
                'listing_subject'  => $group['subject'] !== '',
                'listing_title'    => $group['title'] !== '',
            ]);
            $inner = TemplateEngine::tokens($inner, [
                'listing_title'            => $group['title'],
                'listing_subject'          => $group['subject'],
                'listing_subject_or_title' => $group['subject_or_title'],
                'listing_url'              => $group['url'],
                'listing_kim_count'        => (string) $group['count'],
                'listing_kim_more_url'     => $group['more_url'],
            ]);
            $inner = TemplateEngine::loop(
                $inner,
                'kim_member',
                $group['members'],
                static fn(string $row, object $member): string => TemplateEngine::tokens(
                    TemplateEngine::conditionals($row, ['member_url' => $member->url !== '', 'no_member_url' => $member->url === '']),
                    ['member_name' => $member->name, 'member_url' => $member->url],
                ),
            );

            return $more && !$loopHasMore ? $inner . self::seeAllLine($group['more_url'], $group['count']) : $inner;
        });

        if (!$hasPagination && $pagination !== '') {
            $html .= '<div class="fl-pagination-wrap">' . $pagination . '</div>';
        }

        return $html;
    }

    /** The default "See all N" line, as in the built-in template. */
    public static function seeAllLine(string $url, int $count): string
    {
        return '<p class="fl-kim-more"><a href="' . View::e($url) . '">See all ' . $count . '</a></p>';
    }
}
