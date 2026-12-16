<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The admin Search page's search: listings, members, affiliates and joined listings,
 each a page of 25 with its total.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Models\Affiliate;
use Luster\Models\JoinedListing;
use Luster\Models\Listing;
use Luster\Repositories\AffiliateRepo;
use Luster\Repositories\JoinedListingRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\MemberRepo;

/**
 * Searches the four kinds of record (docs/PLAN_admin-search-2026-12-16.md; Star's S1-S3).
 *
 * - Listings: subject or title contains the text. Affiliates: name, URL or email contains
 *   it, approved and pending by `status` (never rejected). Joined listings: name or URL.
 * - Members (S2): text shaped like an email address is matched exactly in every listing;
 *   anything else matches member names that contain it. Every status, each hit named with
 *   its listing and status.
 * - `%`, `_` and `!` typed in a search match only themselves (contains()).
 * - Each kind reads at most one page (25) of rows into PHP, plus its count. Members count
 *   per member table first, then read rows only from the tables the page falls in,
 *   walking the listings A to Z by subject, then id (ListingRepo::getAll()).
 * - Reads only. A member table that can't be read is named in `problems` and the other
 *   listings are still searched; a kind whose own table can't be read is named the same way.
 */
final class AdminSearch
{
    public const PER_PAGE   = 25;
    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 100;

    /** The kinds, in the order the page shows them. */
    public const KINDS = ['listings', 'members', 'affiliates', 'joined'];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {}

    public static function for(Application $app): self
    {
        return new self($app->getDatabase(), $app->getConfig());
    }

    /**
     * A LIKE pattern for "contains $text", escaped with "!" so every character in $text
     * matches only itself. Every query it's used in says ESCAPE '!': one plain character
     * that works the same on MySQL, MariaDB (with or without NO_BACKSLASH_ESCAPES) and SQLite.
     */
    public static function contains(string $text): string
    {
        return '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /**
     * Runs a search. With a $kind, only that kind is searched, at $page; without one, every
     * kind's first page. `problem` says why nothing was searched (too short or too long;
     * '' when nothing was typed). A page past the last is the last page.
     *
     * @return array{
     *     query: string,
     *     problem: string,
     *     by_email: bool,
     *     kind: string,
     *     groups: array<string, array{total: int, page: int, pages: int, items: list<array<string, mixed>>, problems: list<string>}>
     * }
     */
    public function run(string $q, string $kind = '', int $page = 1): array
    {
        $q      = trim($q);
        $kind   = in_array($kind, self::KINDS, true) ? $kind : '';
        $result = ['query' => $q, 'problem' => '', 'by_email' => false, 'kind' => $kind, 'groups' => []];

        $length = mb_strlen($q);
        if ($length < self::MIN_LENGTH) {
            $result['problem'] = $q === '' ? '' : 'Type at least ' . self::MIN_LENGTH . ' characters to search.';
            return $result;
        }
        if ($length > self::MAX_LENGTH) {
            $result['problem'] = 'A search can be up to ' . self::MAX_LENGTH . ' characters. Shorten it and search again.';
            return $result;
        }

        $byEmail            = filter_var($q, FILTER_VALIDATE_EMAIL) !== false;
        $result['by_email'] = $byEmail;
        $pattern            = self::contains($q);

        foreach (self::KINDS as $each) {
            if ($kind !== '' && $each !== $kind) {
                continue;
            }
            $at = $kind === '' ? 1 : max(1, $page);
            $result['groups'][$each] = match ($each) {
                'listings'   => $this->listings($pattern, $at),
                'members'    => $this->members($byEmail ? $q : $pattern, $byEmail, $at),
                'affiliates' => $this->affiliates($pattern, $at),
                'joined'     => $this->joined($pattern, $at),
            };
        }

        return $result;
    }

    /** @return array{total: int, page: int, pages: int, items: list<array<string, mixed>>, problems: list<string>} */
    private function listings(string $pattern, int $page): array
    {
        $repo = new ListingRepo($this->db, $this->config);

        return $this->paged($page, 'listings',
            static fn (int $limit, int $offset): array => $repo->searchPage($pattern, $limit, $offset),
            static fn (Listing $l): array => ['id' => (int) $l->id, 'subject' => $l->subject, 'title' => $l->title],
        );
    }

    /** @return array{total: int, page: int, pages: int, items: list<array<string, mixed>>, problems: list<string>} */
    private function affiliates(string $pattern, int $page): array
    {
        $repo = new AffiliateRepo($this->db);

        return $this->paged($page, 'affiliates',
            static fn (int $limit, int $offset): array => $repo->searchPage($pattern, $limit, $offset),
            static fn (Affiliate $a): array => [
                'id' => $a->id, 'name' => $a->name, 'url' => $a->url,
                'status' => $a->status === 'pending' ? 'pending' : ($a->active ? 'approved' : 'inactive'),
            ],
        );
    }

    /** @return array{total: int, page: int, pages: int, items: list<array<string, mixed>>, problems: list<string>} */
    private function joined(string $pattern, int $page): array
    {
        $repo = new JoinedListingRepo($this->db);

        return $this->paged($page, 'joined listings',
            static fn (int $limit, int $offset): array => $repo->searchPage($pattern, $limit, $offset),
            static fn (JoinedListing $j): array => ['id' => $j->id, 'name' => $j->name, 'url' => $j->url],
        );
    }

    /**
     * One page of a kind that lives in one table: $fetch returns that page's rows and the
     * total. A page past the last is read again as the last.
     *
     * @param \Closure(int, int): array{total: int, items: list<object>} $fetch
     * @param \Closure(object): array<string, mixed> $item
     * @return array{total: int, page: int, pages: int, items: list<array<string, mixed>>, problems: list<string>}
     */
    private function paged(int $page, string $what, \Closure $fetch, \Closure $item): array
    {
        try {
            $found = $fetch(self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $pages = self::pages($found['total']);
            if ($page > $pages) {
                $page  = $pages;
                $found = $fetch(self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            }
        } catch (\Throwable $e) {
            error_log('[Luster] Search: ' . $what . ' could not be searched: ' . $e::class . ': ' . $e->getMessage());

            return ['total' => 0, 'page' => 1, 'pages' => 1, 'items' => [], 'problems' => ["Couldn't search the {$what}."]];
        }

        return [
            'total'    => $found['total'],
            'page'     => $page,
            'pages'    => self::pages($found['total']),
            'items'    => array_values(array_map($item, $found['items'])),
            'problems' => [],
        ];
    }

    /**
     * Members (S2): counted in every listing's member table, then only the tables this page
     * falls in are read, each with its own LIMIT and OFFSET, so at most PER_PAGE members are
     * read into PHP whatever the totals. A table that can be counted but then not read is
     * left out like one that can't be counted: the totals and the page are worked out again
     * without it, so it never takes up the places of another listing's members.
     *
     * @return array{total: int, page: int, pages: int, items: list<array<string, mixed>>, problems: list<string>}
     */
    private function members(string $value, bool $byEmail, int $page): array
    {
        $memberRepo = new MemberRepo($this->db, $this->config);
        $problems   = [];

        try {
            $listings = (new ListingRepo($this->db, $this->config))->getAll();
        } catch (\Throwable $e) {
            error_log('[Luster] Search: listings could not be read for members: ' . $e::class . ': ' . $e->getMessage());

            return ['total' => 0, 'page' => 1, 'pages' => 1, 'items' => [], 'problems' => ["Couldn't search the members."]];
        }

        $tables = [];
        foreach ($listings as $listing) {
            try {
                if (!$memberRepo->hasTable($listing->dbprefix)) {
                    continue;
                }
                $count = $memberRepo->countForSearch($listing->dbprefix, $byEmail, $value);
            } catch (\Throwable $e) {
                $problems[] = self::cantSearch($listing, $e);
                continue;
            }
            if ($count > 0) {
                $tables[] = [$listing, $count];
            }
        }

        // Each time round without a full answer takes one table out, so this ends.
        do {
            $total  = array_sum(array_column($tables, 1));
            $pages  = self::pages($total);
            $at     = min($page, $pages);
            $skip   = ($at - 1) * self::PER_PAGE;
            $want   = self::PER_PAGE;
            $items  = [];
            $failed = null;
            foreach ($tables as $i => [$listing, $count]) {
                if ($want === 0) {
                    break;
                }
                if ($skip >= $count) {
                    $skip -= $count;
                    continue;
                }
                $take = min($want, $count - $skip);
                try {
                    $rows = $memberRepo->pageForSearch($listing->dbprefix, $byEmail, $value, $take, $skip);
                } catch (\Throwable $e) {
                    $problems[] = self::cantSearch($listing, $e);
                    $failed     = $i;
                    break;
                }
                foreach ($rows as $row) {
                    $items[] = [
                        'listing_id' => (int) $listing->id,
                        'listing'    => self::listingName($listing),
                        'name'       => $row['name'],
                        'email'      => $row['email'],
                        'status'     => $row['status'],
                    ];
                }
                $want -= $take;
                $skip  = 0;
            }
            if ($failed !== null) {
                unset($tables[$failed]);
            }
        } while ($failed !== null);

        return ['total' => $total, 'page' => $at, 'pages' => $pages, 'items' => $items, 'problems' => $problems];
    }

    private static function cantSearch(Listing $listing, \Throwable $e): string
    {
        error_log('[Luster] Search: listing ' . (int) $listing->id . "'s members could not be searched: " . $e::class . ': ' . $e->getMessage());

        return "Couldn't search " . self::listingName($listing) . "'s members.";
    }

    private static function listingName(Listing $listing): string
    {
        return $listing->subject !== '' ? $listing->subject : $listing->title;
    }

    private static function pages(int $total): int
    {
        return max(1, (int) ceil($total / self::PER_PAGE));
    }
}
