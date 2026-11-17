<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\TemplateRescueGroups as G;
use PHPUnit\Framework\TestCase;

/**
 * TemplateRescueGroups (5C-2): one line per part at each destination, or per part
 * with none, each in one group; joined files follow the part that carries them.
 * Hand-made rows, shaped like the preview's.
 */
final class TemplateRescueGroupsTest extends TestCase
{
    /** A site-wide codes page goes to two places, each its own line; a waiting Global Template is waiting. */
    public function testAPartHasALineForEachPlaceItCanGo(): void
    {
        $rows  = [0 => self::row(0, 'templates/display/codes.php', ['importable' => true])];
        $dests = [
            'site:listing_default_codes_template' => self::dest('listing_default_codes_template', [0]),
            'site:collective_codes_template'      => self::dest('collective_codes_template', [0]),
        ];

        self::assertSame(
            [['ready', 0, '', 'site:listing_default_codes_template'], ['ready', 0, '', 'site:collective_codes_template']],
            self::brief(G::lines($rows, [], $dests)),
        );

        $dests['site:listing_default_codes_template']['blocked'] = 'Match the folders first.';
        self::assertSame(['waiting', 'ready'], array_column(G::lines($rows, [], $dests), 'group'));
    }

    /** A part with nowhere to go: waiting for its folder, a default, unused, or copy by hand. */
    public function testAPartWithNowhereToGoSaysWhy(): void
    {
        $rows = [
            0 => self::row(0, 'moon/templates/stats.php', ['importable' => true, 'level' => 'listing']),
            1 => self::row(1, 'templates/display/stats.php', ['stock' => true]),
            2 => self::row(2, 'moon/templates/owned-listings.php', ['unused' => true, 'level' => 'listing']),
            3 => self::row(3, 'templates/display/members.php', []),
            // Can come over, but site-wide with no place: never left waiting for a folder.
            4 => self::row(4, 'templates/display/odd.php', ['importable' => true]),
        ];

        self::assertSame(
            [['waiting', 0, '', null], ['stock', 1, '', null], ['unused', 2, '', null], ['copy', 3, '', null], ['copy', 4, '', null]],
            self::brief(G::lines($rows, [], [])),
        );
    }

    /** A form page's Success Message is a part of its own, picked by the destination's key. */
    public function testASuccessMessageIsItsOwnPart(): void
    {
        $rows  = [0 => self::row(0, 'moon/templates/join.php', [
            'importable' => true, 'level' => 'listing',
            'success'    => ['importable' => true, 'components' => [['file' => 'e0'], ['file' => 'r0']]],
        ])];
        $dests = [
            'listing:5:join_form_template' => self::dest('join_form_template', [0]),
            'listing:5:success_template'   => self::dest('success_template', [0]),
        ];
        $rejected = [['path' => 'moon/templates/update.php', 'reason' => 'It\'s encrypted.']];

        $lines = G::lines($rows, $rejected, $dests);
        self::assertSame([['ready', 0, '', 'listing:5:join_form_template'], ['ready', 0, 'success', 'listing:5:success_template'], ['unreadable', null, null, null]], self::brief($lines));
        self::assertSame(['e0', 'r0'], $lines[1]['files'], 'The message names the unreadable file it was made from');
        self::assertSame('success', G::partFor($rows[0], 'success_template'));
        self::assertSame('', G::partFor($rows[0], 'join_form_template'));
    }

    /**
     * A joined affiliate-item.php has no line of its own where its affiliates page
     * comes over (it's named on that page's lines), is copy by hand where the page
     * can't, and unused where the page never draws it.
     */
    public function testAJoinedFileFollowsThePageThatCarriesIt(): void
    {
        $page = static fn(array $fields): array => self::row(0, 'templates/display/affiliates.php', $fields + [
            'components' => [['path' => 'templates/display/affiliates.php'], ['path' => 'templates/display/affiliate-item.php', 'used' => $fields['uses'] ?? true]],
        ]);
        $item  = self::row(1, 'templates/display/affiliate-item.php', ['joined_to' => 0, 'joined_pages' => [['row' => 0, 'part' => '']]]);
        $dests = ['site:listing_default_affiliates_section_template' => self::dest('listing_default_affiliates_section_template', [0])];

        $comes = G::lines([0 => $page(['importable' => true]), 1 => $item], [], $dests);
        self::assertSame([['ready', 0, '', 'site:listing_default_affiliates_section_template']], self::brief($comes));
        self::assertSame(['e0', 'e1'], $comes[0]['files']);

        $cant = G::lines([0 => $page(['manual_only_reason' => 'No.']), 1 => $item], [], []);
        self::assertSame([['copy', 0, '', null], ['copy', 1, null, null]], self::brief($cant));
        self::assertSame(['row' => 0, 'rejected' => null, 'part' => ''], $cant[1]['via']);

        $never = G::lines([0 => $page(['importable' => true, 'uses' => false]), 1 => $item], [], $dests);
        self::assertSame([['ready', 0, '', 'site:listing_default_affiliates_section_template'], ['unused', 1, null, null]], self::brief($never));
        self::assertSame(['e0'], $never[0]['files'], 'An item the page never drew isn\'t one of its files');

        // Fanatically's own item is a default, however its page does.
        $stockItem = ['stock' => true] + $item;
        self::assertSame([['ready', 0, '', 'site:listing_default_affiliates_section_template'], ['stock', 1, null, null]], self::brief(G::lines([0 => $page(['importable' => true]), 1 => $stockItem], [], $dests)));
        self::assertSame([['copy', 0, '', null], ['stock', 1, null, null]], self::brief(G::lines([0 => $page(['manual_only_reason' => 'No.']), 1 => $stockItem], [], [])));
    }

    /**
     * An owned-listing-item.php both owned pages use, carried by owned-listings.php
     * for one and owned-listings-past.php for the other: with only the past page
     * unable to come over, it's listed to copy by hand once, for that page.
     */
    public function testAnItemWithTwoCarriersIsListedOnlyForThePageThatCantComeOver(): void
    {
        $component = [['path' => 'templates/display/owned-listing-item.php']];
        $rows = [
            0 => self::row(0, 'templates/display/owned-listings.php', ['outputs' => ['owned_template' => ['importable' => true, 'components' => $component]]]),
            1 => self::row(1, 'templates/display/owned-listings-past.php', ['outputs' => ['past_owned_template' => ['manual_only_reason' => 'No.', 'components' => $component]]]),
            2 => self::row(2, 'templates/display/owned-listing-item.php', [
                'joined_to'    => 0,
                'joined_pages' => [['row' => 0, 'part' => 'owned_template'], ['row' => 1, 'part' => 'past_owned_template']],
            ]),
        ];
        $dests = ['site:owned_template' => self::dest('owned_template', [0])];

        $lines = G::lines($rows, [], $dests);
        self::assertSame([['ready', 0, 'owned_template', 'site:owned_template'], ['copy', 1, 'past_owned_template', null], ['copy', 2, null, null]], self::brief($lines));
        self::assertSame(['row' => 1, 'rejected' => null, 'part' => 'past_owned_template'], $lines[2]['via']);
        self::assertSame(['e0', 'e2'], $lines[0]['files'], 'The owned page names the item');
    }

    /**
     * A site-wide affiliate-item.php is drawn by its own page and by each other page
     * with no item of its own. It's listed to copy by hand for each of those that
     * can't come over, and for one Luster couldn't read (which might draw it), and
     * it's unused only when none of them draws it.
     */
    public function testAJoinedFileFollowsEveryPageThatDrawsIt(): void
    {
        $item  = 'templates/display/affiliate-item.php';
        $page  = static fn(int $id, string $path, array $fields): array => self::row($id, $path, $fields + [
            'components' => [['path' => $path], ['path' => $item, 'used' => $fields['uses'] ?? true]],
        ]);
        $pages = [['row' => 0, 'part' => ''], ['row' => 1, 'part' => ''], ['row' => 2, 'part' => '']];
        $rows  = static fn(array $site, array $moon, array $collective, array $more = []): array => [
            0 => $page(0, 'templates/display/affiliates.php', $site),
            1 => $page(1, 'moon/templates/affiliates.php', ['level' => 'listing'] + $moon),
            2 => $page(2, 'templates/display/collective-affiliates.php', ['level' => 'collective'] + $collective),
            3 => self::row(3, $item, ['joined_to' => 0, 'joined_pages' => array_merge($pages, $more)]),
        ];

        $dests = ['site:listing_default_affiliates_section_template' => self::dest('listing_default_affiliates_section_template', [0])];
        $item  = static fn(array $lines): array => array_values(array_filter($lines, static fn(array $l): bool => $l['row'] === 3));

        // The site page comes over; the folder's and the collective page can't.
        $lines = G::lines($rows(['importable' => true], ['manual_only_reason' => 'No.'], ['contains_php' => true]), [], $dests);
        self::assertSame([['ready', 0, '', 'site:listing_default_affiliates_section_template'], ['copy', 1, '', null], ['copy', 2, '', null], ['copy', 3, null, null], ['copy', 3, null, null]], self::brief($lines));
        self::assertSame([1, 2], array_column(array_column($item($lines), 'via'), 'row'), 'One line for each page that can\'t come over');

        // The site page never draws it, but the folder's does, and can't come over.
        $mine = $item(G::lines($rows(['importable' => true, 'uses' => false], ['manual_only_reason' => 'No.'], ['importable' => true]), [], $dests));
        self::assertSame([['copy', 3, null, null]], self::brief($mine));
        self::assertSame(['row' => 1, 'rejected' => null, 'part' => ''], $mine[0]['via']);

        // Every page that draws it comes over: it's named on their lines.
        self::assertSame([], $item(G::lines($rows(['importable' => true, 'uses' => false], ['importable' => true], ['importable' => true]), [], $dests)));

        // No page draws it, apart from one Luster couldn't read, which might.
        $never = ['importable' => true, 'uses' => false];
        $mine  = $item(G::lines($rows($never, $never, $never, [['rejected' => 0, 'part' => '']]), [['path' => 'sun/templates/affiliates.php', 'reason' => 'x']], $dests));
        self::assertSame([['copy', 3, null, null]], self::brief($mine));
        self::assertSame(['row' => null, 'rejected' => 0, 'part' => ''], $mine[0]['via']);

        // No page draws it at all.
        self::assertSame([['unused', 3, null, null]], self::brief($item(G::lines($rows($never, $never, $never), [], $dests))));
    }

    /**
     * With the import's record (the report), a part at a place came over when the
     * import saved its row there, wasn't saved when the import skipped it, and is
     * ready, not imported, otherwise (the other file at a place where one was
     * picked, too). A Global Template still waiting for its folders stays waiting.
     * Without the record (the preview), each is ready or waiting, as before.
     */
    public function testTheReportSaysWhatTheImportDidAtEachPlace(): void
    {
        $rows  = [
            0 => self::row(0, 'templates/display/stats.php', ['importable' => true]),
            1 => self::row(1, 'moon/templates/stats.php', ['importable' => true, 'level' => 'listing']),
            2 => self::row(2, 'sun/templates/stats.php', ['importable' => true, 'level' => 'listing']),
            3 => self::row(3, 'templates/display/codes.php', ['importable' => true]),
        ];
        $dests = [
            'site:listing_default_stats_template' => self::dest('listing_default_stats_template', [0]),
            'listing:5:stats_template'            => self::dest('stats_template', [1, 2]),
            'listing:6:stats_template'            => self::dest('stats_template', [2]),
            'site:listing_default_codes_template' => ['blocked' => 'Save the folder matches first.'] + self::dest('listing_default_codes_template', [3]),
        ];
        $imported = [
            'saved'   => ['site:listing_default_stats_template' => ['row' => 0, 'label' => 'x'], 'listing:5:stats_template' => ['row' => 2, 'label' => 'x']],
            'skipped' => ['listing:6:stats_template' => ['row' => 2, 'label' => 'x']],
        ];
        $brief = [
            [0, 'site:listing_default_stats_template'], [1, 'listing:5:stats_template'], [2, 'listing:5:stats_template'],
            [2, 'listing:6:stats_template'], [3, 'site:listing_default_codes_template'],
        ];
        $groups = static function (array $lines) use ($brief): array {
            $at = [];
            foreach ($lines as $l) {
                $at[$l['row'] . '|' . $l['dest']] = $l['group'];
            }
            return array_map(static fn(array $b): string => $at[$b[0] . '|' . $b[1]] ?? 'none', $brief);
        };

        self::assertSame(['imported', 'ready', 'imported', 'skipped', 'waiting'], $groups(G::lines($rows, [], $dests, $imported)));
        self::assertSame(['ready', 'ready', 'ready', 'ready', 'waiting'], $groups(G::lines($rows, [], $dests)));
    }

    /** A file Luster couldn't read is unreadable, or unused when its page never drew it. */
    public function testAFileLusterCouldntReadIsListedOnce(): void
    {
        $rejected = [['path' => 'a.php', 'reason' => 'x'], ['path' => 'templates/display/affiliate-item.php', 'reason' => 'y', 'unused' => true]];

        $lines = G::lines([], $rejected, []);
        self::assertSame(['unreadable', 'unused'], array_column($lines, 'group'));
        self::assertSame([['r0'], ['r1']], array_column($lines, 'files'));
    }

    // -----------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function row(int $id, string $path, array $fields): array
    {
        return $fields + ['id' => $id, 'source_path' => $path, 'level' => 'site', 'importable' => false, 'stock' => false];
    }

    /** @return array<string, mixed> */
    private static function dest(string $key, array $candidates): array
    {
        return ['key' => $key, 'candidates' => $candidates, 'blocked' => null];
    }

    /** Each line as [group, row, part, destination]. */
    private static function brief(array $lines): array
    {
        return array_map(static fn(array $l): array => [$l['group'], $l['row'], $l['part'], $l['dest']], $lines);
    }
}
