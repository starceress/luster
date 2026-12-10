<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Closure;
use Luster\Models\AdditionalField;
use Luster\Models\JoinedListing;
use Luster\Models\Listing;
use Luster\Models\Member;
use Luster\Support\JoinedListingRowRenderer;
use Luster\Support\ListingRowRenderer;
use Luster\Support\MembersTemplateRenderer;
use Luster\Support\SuccessRenderer;
use Luster\Support\TemplateCheck\CheckContext;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Tests\Unit\Support\PlacementProbes;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every token at every place in each page template, drawn by that page's real renderer
 * every way it draws, and checked with the page's profile: the checker calls a token
 * unfilled exactly where the renderer leaves it as typed. Pages drawn by an embed go
 * through the member harness (in-memory SQLite; tables it doesn't make are made here).
 */
final class TemplatePlacementTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const JOINED_TABLE = "CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '', image TEXT NULL, category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL,
        date_joined TEXT NULL, active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved',
        sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL)";

    /** Migration 119's shape. */
    private const RULES_TABLE = "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
        gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
        version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)";

    private const CATEGORIES_TABLE = "CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
        slug TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom')";

    private const PREVIOUS_OWNERS_TABLE = "CREATE TABLE lstr_listing_previous_owners (id INTEGER PRIMARY KEY AUTOINCREMENT,
        fanlisting_id INTEGER NOT NULL, owner_name TEXT NOT NULL DEFAULT '', owner_url TEXT NOT NULL DEFAULT '',
        sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)";

    private const CODES_TABLES = [
        "CREATE TABLE lstr_code_donors (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT NOT NULL,
            email TEXT NULL, url TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
        "CREATE TABLE lstr_code_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT NOT NULL,
            parent_id INTEGER NULL, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
        "CREATE TABLE lstr_code_category_map (code_id INTEGER NOT NULL, category_id INTEGER NOT NULL)",
        "CREATE TABLE lstr_code_sizes (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, label TEXT NOT NULL,
            width INTEGER NULL, height INTEGER NULL, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    ];

    private const NEWSFEED_TABLE = "CREATE TABLE lstr_newsfeed (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
        title TEXT NOT NULL, body TEXT NOT NULL, category TEXT NOT NULL DEFAULT '', author TEXT NOT NULL DEFAULT '',
        posted_at TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)";

    private const WISHLIST_TABLE = "CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '', image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
        description TEXT NULL, added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)";

    // ---------------------------------------------------------------------
    // Drawn by their renderers
    // ---------------------------------------------------------------------

    /**
     * The list with Search on and off, sorted by date or not, and the country summary.
     * Only the first {each_member} block is filled. The country summary puts its list
     * in place of the first whole block before it settles the country-sort blocks, so
     * some shapes keep their loops inside those blocks (their probes leave the early
     * conditions out: an early block inside one of its own kind pairs wrongly).
     */
    public function testMembers(): void
    {
        $members = [
            Member::fromRow(['email' => 'a@example.test', 'name' => 'Ann', 'country' => 'Norway', 'url' => 'https://a.example', 'pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-02']),
            Member::fromRow(['email' => 'b@example.test', 'name' => 'Bob', 'country' => '', 'url' => '', 'pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-03']),
        ];
        // As the renderer has them (not from the profile, which is what's being tested).
        $early = ['show_search', 'no_show_search', 'sort_date', 'no_sort_date', 'country_sort', 'no_country_sort'];
        $draw  = static function (string $tpl) use ($members): array {
            $drawn = [MembersTemplateRenderer::render($tpl, [], [], '/join', 0, 'stats', 'd', 'n', 'c')];
            foreach ([true, false] as $search) {
                foreach ([true, false] as $dateSort) {
                    $drawn[] = MembersTemplateRenderer::render($tpl, $members, [], '/join', 2, 'stats', 'd', 'n', 'c', $search, '', $dateSort);
                }
                // The country summary's body is Luster's own list: only what's around the loop is drawn.
                $country = MembersTemplateRenderer::renderWithBody($tpl, '<ul><li>Norway</li></ul>', '/join', 2, 'stats', 'd', 'n', 'c', [], $search);
                if ($country !== '') {
                    $drawn[] = $country;
                }
            }
            return $drawn;
        };

        self::assertAgree('members_template', [
            'loop'   => [
                static fn(Closure $at): string => $at() . '{each_member}' . $at() . '{/each_member}',
                static fn(PlacementProbes $p): string => '{each_member}' . $p->one('{fan_name}') . '{/each_member}' . $p->one('{typo}'),
            ],
            'legacy' => [static fn(Closure $at): string => $at(), self::typo(...)],
        ], $draw, self::lists('members', 'no_members'));
        // The country view's shapes, without the list's probes: a block the country list
        // leaves as typed still has its page conditions decided, which the checker doesn't
        // say token by token (testMembersCountrySummary has those).
        self::assertAgree('members_template', [
            'list in no_country_sort first' => [
                static fn(Closure $at): string => '{if_no_country_sort}' . $at() . '{each_member}' . $at() . '{/each_member}{/if_no_country_sort}'
                    . '{if_country_sort}' . $at() . '{each_member}' . $at() . '{/each_member}{/if_country_sort}',
                self::typo(...),
                $early,
            ],
            // The first block here is only ever the country list, so it has no probes.
            'list in country_sort first' => [
                static fn(Closure $at): string => '{if_country_sort}' . $at() . '{each_member}{/each_member}{/if_country_sort}'
                    . '{if_no_country_sort}' . $at() . '{each_member}' . $at() . '{/each_member}{/if_no_country_sort}',
                self::typo(...),
                $early,
            ],
            'list only in no_country_sort' => [
                static fn(Closure $at): string => $at() . '{if_no_country_sort}{each_member}' . $at() . '{/each_member}{/if_no_country_sort}',
                self::typo(...),
                $early,
            ],
            'list only in country_sort' => [
                static fn(Closure $at): string => $at() . '{if_country_sort}{each_member}{/each_member}{/if_country_sort}',
                self::typo(...),
                $early,
            ],
        ], $draw);
    }

    /**
     * One listing's own fields, as the checker has them on its Templates tab: each
     * field's answer and blocks, drawn by the renderer with those fields. A field
     * shares a member's own name (name, url, country), and one is called email.
     */
    public function testMembersWithAListingsOwnFields(): void
    {
        // As the listing has them (not from the profile, which is what's being tested).
        $fields = [
            new AdditionalField('fave', 'Favourite', 'text', false),
            new AdditionalField('name', 'Nickname', 'text', false),
            new AdditionalField('url', 'Other site', 'text', false),
            new AdditionalField('country', 'Home', 'text', false),
            new AdditionalField('added', 'Added', 'text', false),
            new AdditionalField('email', 'Contact', 'text', false),
        ];
        $row = ['pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-02'];
        $members = [
            Member::fromRow($row + ['email' => 'a@example.test', 'name' => 'Ann', 'country' => 'Norway', 'url' => 'https://a.example',
                'additional_fave' => 'Cats', 'additional_name' => 'Annie', 'additional_url' => 'https://b.example',
                'additional_country' => 'Iceland', 'additional_added' => 'Monday', 'additional_email' => 'typed@example.test']),
            Member::fromRow($row + ['email' => 'b@example.test', 'name' => 'Bob', 'country' => '', 'url' => '',
                'additional_fave' => '', 'additional_name' => '', 'additional_url' => '', 'additional_country' => '',
                'additional_added' => '', 'additional_email' => '']),
        ];
        $draw = static function (string $tpl) use ($members, $fields): array {
            $drawn = [MembersTemplateRenderer::render($tpl, [], $fields, '/join', 0, 'stats', 'd', 'n', 'c')];
            foreach ([true, false] as $search) {
                $drawn[] = MembersTemplateRenderer::render($tpl, $members, $fields, '/join', 2, 'stats', 'd', 'n', 'c', $search);
            }
            return $drawn;
        };
        // What the page fills for these fields (MembersTemplateRenderer), so a profile that
        // misses one is told the page fills it.
        $names = [];
        foreach (['fave', 'field:name', 'field:url', 'field:country', 'field:added', 'email'] as $key) {
            array_push($names, 'fan_' . $key, 'no_fan_' . $key);
        }
        $profile = TemplateCatalog::inContext(
            TemplateCatalog::profile('members_template') ?? self::fail('no Members profile'),
            CheckContext::forListing(1, $fields, false),
            '',
        );

        self::assertAgree($profile, [
            'loop'   => [
                static fn(Closure $at): string => $at() . '{each_member}' . $at() . '{/each_member}',
                static fn(PlacementProbes $p): string => '{each_member}' . $p->one('{fan_name}') . '{/each_member}' . $p->one('{typo}'),
            ],
            'legacy' => [static fn(Closure $at): string => $at(), self::typo(...)],
        ], $draw, self::lists('members', 'no_members'), $names);
    }

    /** @return array<string, array{string, list<string>}> Members templates, and the Problems the checker finds in them */
    public static function countryViews(): array
    {
        return [
            // The country list takes the first block, then goes with {if_no_country_sort}.
            'list in no_country_sort first' => [
                '{if_no_country_sort}N{each_member}{fan_name}{/each_member}{/if_no_country_sort}{if_country_sort}C{each_member}{fan_name}{/each_member}{/if_country_sort}',
                ['second_loop'],
            ],
            'list only in no_country_sort'  => ['{member_count}{if_no_country_sort}{each_member}{fan_name}{/each_member}{/if_no_country_sort}', []],
            // The country summary is never sorted by date.
            'date sort inside country sort' => ['{each_member}{fan_name}{/each_member}{if_country_sort}{if_sort_date}{fan_added}{/if_sort_date}{/if_country_sort}', []],
            // Without a whole {each_member} block, the country summary doesn't use the template.
            'one member row'                => ['<li>{fan_name}</li>{if_country_sort}<p>{fan_added} {member_count}</p>{/if_country_sort}', []],
            // The country summary is drawn whether the template names it or not: these have a whole block
            // as written that the search or date-sort blocks then take out, so it has no list to put in.
            'block never left in'           => ['{if_no_show_search}{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{/if_no_show_search}x{fan_name}', ['outside_loop']],
            'block only with search'        => ['{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{if_no_show_search}<p>{fan_name}</p>{/if_no_show_search}', ['outside_loop']],
            'block only sorted by date'     => ['{if_sort_date}{each_member}{fan_name}{/each_member}{/if_sort_date}{if_no_sort_date}<p>{fan_name}</p>{/if_no_sort_date}', ['outside_loop']],
            // A row means there are members, and so does the country summary: the page only draws it when
            // a member gave a country.
            'no members inside a row'       => ['{each_member}{fan_name}{if_no_members}{typo}{/if_no_members}{/each_member}', []],
            'pieces no row puts together'   => ['{each_member}{if_no_members}{fan_{/if_no_members}name}{/each_member}', []],
            'no members in the summary'     => ['{each_member}{fan_name}{/each_member}{if_country_sort}{if_no_members}{typo}{/if_no_members}{/if_country_sort}', []],
            'members in the summary'        => ['{each_member}{fan_name}{/each_member}{if_country_sort}{if_members}{typo}{/if_members}{/if_country_sort}', ['unknown_token']],
        ];
    }

    /**
     * The country summary's own order: the checker finds a Problem in these templates
     * exactly when some drawing of them shows a tag as typed.
     *
     * @param list<string> $problems
     */
    #[DataProvider('countryViews')]
    public function testMembersCountrySummary(string $template, array $problems): void
    {
        $found = array_filter(
            TemplateChecker::checkProfile(TemplateCatalog::profile('members_template'), $template),
            static fn(Finding $finding): bool => $finding->level === Finding::PROBLEM,
        );
        self::assertSame($problems, array_values(array_map(static fn(Finding $finding): string => $finding->code, $found)));

        $members = [Member::fromRow(['email' => 'a@example.test', 'name' => 'Ann', 'country' => 'Norway', 'url' => '', 'pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-02'])];
        $drawn   = [];
        foreach ([true, false] as $search) {
            $drawn[] = MembersTemplateRenderer::renderWithBody($template, '<ul><li>Norway</li></ul>', '/join', 1, '', '', '', '', [], $search);
            foreach ([true, false] as $dateSort) {
                $drawn[] = MembersTemplateRenderer::render($template, $members, [], '/join', 1, '', '', '', '', $search, '', $dateSort);
            }
        }
        $typed = array_filter($drawn, static fn(string $html): bool => str_contains($html, '{'));
        self::assertSame($problems !== [], $typed !== [], implode("\n", $drawn));
    }

    /** owned.php and the latest and random listing: in sections and flat, after owned.php fills {site_name}. */
    public function testOwned(): void
    {
        $listing  = static fn(int $id, bool $upcoming = false, bool $trouble = false, ?string $lifecycle = null): Listing => new Listing(
            id: $id, title: 'L' . $id, listingtype: 'listing', category: 0, subject: 'S' . $id, url: 'https://l' . $id . '.example',
            dbprefix: 'l' . $id . '_', email: 'l@example.test', additionalInfo: '', upcoming: $upcoming, trouble: $trouble,
            joined: '2024-01-02', opened: '2024-01-02', categoryId: null, catid: '0', lifecycle: $lifecycle,
        );
        $listings = [$listing(1), $listing(2, upcoming: true), $listing(3, trouble: true), $listing(4, lifecycle: 'closed'), $listing(5, lifecycle: 'adopted_out')];
        $settings = array_fill_keys([1, 2, 3, 4, 5], ['image' => 'x.png', 'approved_by' => 'TFL', 'description' => 'd', 'last_updated' => '2024-02-02', 'archived_at' => '2024-03-03']);
        $stats    = array_fill_keys([1, 2, 3, 4, 5], ['approved' => 2, 'pending' => 1, 'country_count' => 2]);

        self::assertAgree('owned_template', [
            'sectioned' => [static function (Closure $at): string {
                $tpl = $at();
                foreach (['current', 'upcoming', 'pending', 'closed', 'adopted_out', 'past', 'listing'] as $name) {
                    $tpl .= '{each_' . $name . '}' . $at() . '{/each_' . $name . '}';
                }
                return $tpl;
            }, self::typo(...)],
            'flat'      => [static fn(Closure $at): string => $at() . '{each_listing}' . $at() . '{/each_listing}', self::typo(...)],
        ], static fn(string $tpl): array => [
            ListingRowRenderer::renderTemplate(str_replace('{site_name}', 'Site', $tpl), $listings, '/uploads', $settings, $stats, [1 => 'Cat']),
        ]);
    }

    /** joined.php and the latest and random joined: grouped and flat, after {site_name}. */
    public function testJoined(): void
    {
        $joined   = static fn(int $id, ?string $image): JoinedListing => new JoinedListing(
            id: $id, name: 'J' . $id, url: 'https://j' . $id . '.example', image: $image, category: 'Cat', categoriesJson: null,
            dateJoined: '2024-01-02', active: true, status: 'approved', createdAt: '2024-01-02 00:00:00', linkStatus: 'ok',
            linkCheckedAt: null, linkRedirectUrl: null, description: null, comments: null, listedStatus: 'unchecked',
            listedCheckedAt: null, listedMembersUrl: null,
        );
        $listings = [$joined(1, 'b.png'), $joined(2, null)];

        self::assertAgree('joined_template', [
            'grouped' => [
                static fn(Closure $at): string => $at() . '{each_current_joined}' . $at() . '{/each_current_joined}{each_joined}' . $at() . '{/each_joined}',
                self::typo(...),
            ],
            'flat'    => [static fn(Closure $at): string => $at() . '{each_joined}' . $at() . '{/each_joined}', self::typo(...)],
        ], static fn(string $tpl): array => [
            JoinedListingRowRenderer::renderTemplate(str_replace('{site_name}', 'Site', $tpl), $listings, '/uploads'),
            JoinedListingRowRenderer::renderTemplate(str_replace('{site_name}', 'Site', $tpl), [], '/uploads'),
        ], self::lists('current_listings', 'no_current_listings'));
    }

    /** Every moment of each side, with and without the optional values. */
    public function testSuccessMessages(): void
    {
        foreach (['success_template' => SuccessRenderer::LISTING_ACTIONS, 'collective_success_template' => SuccessRenderer::COLLECTIVE_ACTIONS] as $key => $actions) {
            self::assertAgree($key, ['plain' => [static fn(Closure $at): string => $at(), self::typos(...)]], static function (string $tpl) use ($actions): array {
                $drawn = [];
                foreach ($actions as $action) {
                    $drawn[] = SuccessRenderer::drawOnly($tpl, $action, ['aff_email' => 'a@example.test'], ['changes_html' => '<b>x</b>']);
                    $drawn[] = SuccessRenderer::drawOnly($tpl, $action, [], [], ['no_changes' => true]);
                }
                return $drawn;
            });
        }
    }

    // ---------------------------------------------------------------------
    // Drawn by their embeds
    // ---------------------------------------------------------------------

    /**
     * Listing 1's Join Rules, as the join form's gate draws them (with a checkbox, then
     * with a button) and as the Rules page does, in both styles: RulesTokens fills the
     * listing's tokens, as on a real page.
     */
    public function testJoinRules(): void
    {
        self::assertAgree('rules_body', [
            'html'  => [static fn(Closure $at): string => '<p>' . $at() . '</p>', self::typos(...)],
            // {gate_button} anywhere makes a body HTML, so the plain one can't have it.
            'plain' => [static fn(Closure $at): string => $at(), self::typos(...), ['gate_button']],
        ], fn(string $tpl): array => $this->drawnByEmbeds([
            ['do' => 'sql', 'sql' => self::RULES_TABLE],
            ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, '" . str_replace("'", "''", $tpl) . "')"],
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ['do' => 'sql', 'sql' => "UPDATE lstr_rules SET gate_type = 'button'"],
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ['do' => 'embed', 'embed' => 'rules'],
        ]));
    }

    /** A listing's Stats, with two previous owners for the loop. */
    public function testStats(): void
    {
        self::assertAgree('stats_template', [
            'page' => [static fn(Closure $at): string => $at() . '{each_previous_owner}' . $at() . '{/each_previous_owner}', self::typo(...)],
        ], fn(string $tpl): array => $this->drawnByEmbeds([
            ['do' => 'sql', 'sql' => self::PREVIOUS_OWNERS_TABLE],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_listing_previous_owners (fanlisting_id, owner_name, owner_url, sort_order) VALUES
                (1, 'Ann', 'https://ann.example', 1), (1, 'Bob', '', 2)"],
            ['do' => 'embed', 'embed' => 'stats', 'listing' => 1, 'vars' => ['luster_fanlisting_id' => 1, 'luster_stats_template' => $tpl]],
        ]));
    }

    /** The collective's Stats, with a joined listing and an affiliate. */
    public function testCollectiveStats(): void
    {
        self::assertAgree('collective_stats_template', ['page' => [static fn(Closure $at): string => $at(), self::typos(...)]], fn(string $tpl): array => $this->drawnByEmbeds([
            ['do' => 'sql', 'sql' => self::JOINED_TABLE],
            ['do' => 'sql', 'sql' => self::CATEGORIES_TABLE],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_joined (name, url) VALUES ('J', 'https://j.example')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_affiliates (fanlisting_id, name, active) VALUES (NULL, 'Moon', 1)"],
            ['do' => 'site_setting', 'key' => 'collective_stats_template', 'value' => $tpl],
            ['do' => 'embed', 'embed' => 'collective-stats'],
        ]));
    }

    /**
     * A listing's (through the Global template: the harness's settings table has no
     * template columns) and the collective's, two affiliates each, one with a button.
     * Only the first {each_affiliate} block is filled.
     */
    public function testAffiliates(): void
    {
        foreach ([
            'affiliates_section_template'            => [1, 'listing_default_affiliates_section_template', '1'],
            'collective_affiliates_section_template' => [0, 'collective_affiliates_section_template', 'NULL'],
        ] as $key => [$listing, $setting, $owner]) {
            self::assertAgree($key, ['page' => [
                static fn(Closure $at): string => $at() . '{each_affiliate}' . $at() . '{/each_affiliate}',
                static fn(PlacementProbes $p): string => '{each_affiliate}' . $p->one('{aff_name}') . '{/each_affiliate}' . $p->one('{typo}'),
            ]], fn(string $tpl): array => $this->drawnByEmbeds([
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_affiliates (fanlisting_id, name, url, image, active) VALUES
                    ({$owner}, 'Moon', 'https://moon.example', 'moon.png', 1), ({$owner}, 'Sun', 'https://sun.example', NULL, 1)"],
                ['do' => 'site_setting', 'key' => $setting, 'value' => $tpl],
                ['do' => 'embed', 'embed' => 'affiliates', 'listing' => $listing],
                ['do' => 'sql', 'sql' => 'DELETE FROM lstr_affiliates'],
                ['do' => 'embed', 'embed' => 'affiliates', 'listing' => $listing],
            ]), self::lists('affiliates', 'no_affiliates'));
        }
    }

    /**
     * Grouped by size and flat, a listing's (through the Global template) and the
     * collective's: three codes in two sizes, a donor with a link, one without, and a
     * code with no donor.
     */
    public function testCodes(): void
    {
        // As the renderer has them (not from the profile, which is what's being tested).
        $early = ['codes', 'no_codes'];
        foreach (['codes_template' => [1, 'listing_default_codes_template', '1'], 'collective_codes_template' => [0, 'collective_codes_template', 'NULL']] as $key => [$listing, $setting, $owner]) {
            $fixtures = [
                "INSERT INTO lstr_code_donors (fanlisting_id, name, url) VALUES ({$owner}, 'Ann', 'https://ann.example'), ({$owner}, 'Bob', NULL)",
                "INSERT INTO lstr_codes (fanlisting_id, filename, name, width, height, donor_id, status, sort_order) VALUES
                    ({$owner}, 'a.png', 'First', 100, 35, 1, 'approved', 1), ({$owner}, 'b.png', NULL, 100, 35, 2, 'approved', 2),
                    ({$owner}, 'c.png', 'Third', 88, 31, NULL, 'approved', 3)",
            ];
            self::assertAgree($key, [
                'grouped' => [
                    static fn(Closure $at): string => $at() . '{each_size_group}' . $at() . '{each_code}' . $at() . '{/each_code}{/each_size_group}',
                    // A {each_code} outside {each_size_group} isn't filled when there is one.
                    static fn(PlacementProbes $p): string => '{each_code}' . $p->one('{code_url}') . '{/each_code}' . $p->one('{typo}'),
                ],
                'flat'    => [static fn(Closure $at): string => $at() . '{each_code}' . $at() . '{/each_code}', self::typo(...)],
                'grouped in if_codes' => [
                    static fn(Closure $at): string => '{if_codes}' . $at() . '{each_size_group}' . $at() . '{each_code}' . $at() . '{/each_code}{/each_size_group}{/if_codes}'
                        . '{if_no_codes}' . $at() . '{/if_no_codes}{each_code}' . $at() . '{/each_code}',
                    self::typo(...),
                    $early,
                ],
                // Its size groups are only ever drawn with no codes, so they have no probes.
                'grouped in if_no_codes' => [
                    static fn(Closure $at): string => '{if_no_codes}' . $at() . '{each_size_group}{each_code}{/each_code}{/each_size_group}{/if_no_codes}'
                        . '{if_codes}' . $at() . '{each_code}' . $at() . '{/each_code}{/if_codes}',
                    self::typo(...),
                    $early,
                ],
            ], fn(string $tpl): array => $this->drawnByEmbeds([
                ...array_map(static fn(string $sql): array => ['do' => 'sql', 'sql' => $sql], [...self::CODES_TABLES, ...$fixtures]),
                ['do' => 'site_setting', 'key' => $setting, 'value' => $tpl],
                ['do' => 'embed', 'embed' => 'codes', 'listing' => $listing],
                // And with no codes at all.
                ['do' => 'sql', 'sql' => 'DELETE FROM lstr_codes'],
                ['do' => 'embed', 'embed' => 'codes', 'listing' => $listing],
            ]));
        }
    }

    /** @return array<string, array{string, list<string>}> Codes templates, and the Problems the checker finds in them */
    public static function codesPages(): array
    {
        return [
            'flat'                        => ['{each_code}{code_url}{/each_code}', []],
            // Without a loop, Luster shows its own list instead: that's all that's said.
            'no loop'                     => ['<p>{listing_title}</p>', ['needs:used']],
            // With no codes, no loop has a row, so nothing inside one ever shows.
            'typo listed only with none'  => ['{if_codes}{each_code}{code_url}{/each_code}{/if_codes}{if_no_codes}{each_code}{typo}{/each_code}{/if_no_codes}', []],
            'size group only with none'   => ['{if_no_codes}{each_size_group}{code_url}{/each_size_group}{/if_no_codes}{if_codes}{each_code}{code_url}{/each_code}{/if_codes}', []],
            // Luster uses these (a loop is written), but none of their loops shows any codes.
            'loop in a comment'           => ['<!--{each_code}{code_url}{/each_code}-->', ['needs:list']],
            'loop only with no codes'     => ['{if_no_codes}{each_code}{code_url}{/each_code}{/if_no_codes}', ['needs:list']],
            'stray loop with size groups' => ['{if_codes}{each_size_group}{each_code}{code_url}{/each_code}{/each_size_group}{/if_codes}{each_code}{code_url}{/each_code}', ['outside_loop', 'outside_loop']],
            // With no codes no row is drawn, so only taking the blocks out can put anything together.
            'pieces only rows would join' => ['{if_codes}{each_code}{code_url}{/each_code}{/if_codes}{if_no_codes}{each_code}url}{code_{/each_code}{/if_no_codes}', []],
            'a tag only rows would make'  => ['{if_codes}{each_code}{code_url}{/each_code}{/if_codes}{if_no_codes}{each_code}>x<b{/each_code}{/if_no_codes}', []],
            'pieces the loop joins'       => ['{if_no_codes}{code_{each_code}x{/each_code}url}{/if_no_codes}{if_codes}{each_code}{code_url}{/each_code}{/if_codes}', ['pieced']],
            'pieces the groups join'      => ['{if_no_codes}{code_{each_size_group}x{/each_size_group}url}{/if_no_codes}{if_codes}{each_size_group}{each_code}{code_url}{/each_code}{/each_size_group}{/if_codes}', ['pieced']],
            'a tag the loop breaks up'    => ['{if_codes}{each_code}{code_url}{/each_code}{/if_codes}{if_no_codes}<p>{each_code}>x<b{/each_code}</p>{/if_no_codes}', ['pieced']],
        ];
    }

    /**
     * Listing 1's codes page with three codes and with none: the checker's Problems are
     * these, a tag shows as typed exactly when one of them isn't a need (a piece Problem,
     * which is said alone, says nothing of what shows), and the codes show (outside
     * comments) exactly when there's no need for a list.
     *
     * @param list<string> $problems
     */
    #[DataProvider('codesPages')]
    public function testCodesPage(string $template, array $problems): void
    {
        $found = array_filter(
            TemplateChecker::checkProfile(TemplateCatalog::profile('codes_template'), $template),
            static fn(Finding $finding): bool => $finding->level === Finding::PROBLEM,
        );
        self::assertSame($problems, array_values(array_map(static fn(Finding $finding): string => $finding->code, $found)));
        foreach ($found as $finding) {
            if (str_starts_with($finding->code, 'needs:')) {
                // With no codes nothing is listed either way, so it's said without a "when".
                self::assertStringStartsWith('Add {each_code} or {each_size_group}. Without one, ', $finding->message);
                self::assertStringNotContainsString('This only happens', $finding->message);
            }
        }

        [$withCodes, $without] = $this->drawnByEmbeds([
            ...array_map(static fn(string $sql): array => ['do' => 'sql', 'sql' => $sql], [
                ...self::CODES_TABLES,
                "INSERT INTO lstr_codes (fanlisting_id, filename, name, width, height, status, sort_order) VALUES (1, 'a.png', 'First', 100, 35, 'approved', 1)",
            ]),
            ['do' => 'site_setting', 'key' => 'listing_default_codes_template', 'value' => $template],
            ['do' => 'embed', 'embed' => 'codes', 'listing' => 1],
            ['do' => 'sql', 'sql' => 'DELETE FROM lstr_codes'],
            ['do' => 'embed', 'embed' => 'codes', 'listing' => 1],
        ]);
        if ($problems !== ['pieced']) {
            $typed = str_contains($withCodes . $without, '{');
            self::assertSame(array_filter($problems, static fn(string $code): bool => !str_starts_with($code, 'needs:')) !== [], $typed, $withCodes . "\n" . $without);
        }
        $shown = str_contains((string) preg_replace('/<!--.*?-->/s', '', $withCodes), 'a.png');
        self::assertSame(!in_array('needs:list', $problems, true), $shown, $withCodes);
    }

    /**
     * @return array<string, array{string, string, list<string>}> templates with a tag that a list's condition
     *         opens inside a row, their page, and what the checker finds
     */
    public static function rowTags(): array
    {
        return [
            'a current listing'  => ['owned_template', '{each_current}{if_current_listings}<div>{/if_current_listings}{listing_title}</div>{/each_current}', []],
            'an upcoming one'    => ['owned_template', '{each_upcoming}{if_upcoming_listings}<div>{/if_upcoming_listings}{listing_title}</div>{/each_upcoming}', []],
            'a pending one'      => ['owned_template', '{each_pending}{if_pending_listings}<div>{/if_pending_listings}{listing_title}</div>{/each_pending}', []],
            'a closed listing'   => ['owned_template', '{each_closed}{if_past_listings}<div>{/if_past_listings}{listing_title}</div>{/each_closed}', []],
            'an adopted out one' => ['owned_template', '{each_adopted_out}{if_past_listings}<div>{/if_past_listings}{listing_title}</div>{/each_adopted_out}', []],
            // A past listing may be adopted out, with no closed listing at all.
            'a past listing'     => ['owned_template', '{each_past}{if_closed_listings}<div>{/if_closed_listings}{listing_title}</div>{/each_past}', ['html_extra_close']],
            'a previous owner'   => ['stats_template', '{each_previous_owner}{if_previous_owners}<div>{/if_previous_owners}{previous_owner_name}</div>{/each_previous_owner}', []],
            'a member'           => ['members_template', '{each_member}{if_members}<div>{/if_members}{fan_name}</div>{/each_member}', []],
            'a post'             => ['newsfeed_template', '{each_newsfeed_entry}{if_newsfeed}<div>{/if_newsfeed}{newsfeed_title}</div>{/each_newsfeed_entry}', []],
        ];
    }

    /**
     * A row means its list has something, so a tag inside the list's condition, inside
     * a row, is always there. The checker finds these, and some drawing (with rows or
     * without) leaves a <div> unclosed or closes one it never opened exactly when it
     * finds something.
     *
     * @param list<string> $found
     */
    #[DataProvider('rowTags')]
    public function testARowsListConditionIsOn(string $key, string $template, array $found): void
    {
        $codes = array_map(static fn(Finding $finding): string => $finding->code, TemplateChecker::checkProfile(TemplateCatalog::profile($key), $template));
        self::assertSame($found, $codes);

        $drawn      = $this->drawnWithAndWithoutRows($key, $template);
        $rows       = 0;
        $unbalanced = false;
        foreach ($drawn as $html) {
            $unbalanced = $unbalanced || substr_count($html, '<div') !== substr_count($html, '</div>');
            $rows      += preg_match_all('/L[1-5]|Ann|Opened/', $html);
        }
        self::assertSame($found !== [], $unbalanced, implode("\n", $drawn));
        self::assertGreaterThan(0, $rows, 'some drawing has a row');
    }

    /**
     * A list's rows written inside its empty block: the page never draws them, so the checker only says
     * so, whatever their pieces would put together.
     *
     * @return array<string, array{string, string}>
     */
    public static function rowsInTheEmptyBlock(): array
    {
        return [
            'members' => ['members_template', '{if_no_members}{each_member}{fan_{if_fan_url}name{/if_fan_url}}{/each_member}{/if_no_members}'],
            'posts'   => ['newsfeed_template', '{if_newsfeed}{each_newsfeed_entry}{newsfeed_title}{/each_newsfeed_entry}{/if_newsfeed}{if_no_newsfeed}{each_newsfeed_entry}title}{newsfeed_{/each_newsfeed_entry}{/if_no_newsfeed}'],
        ];
    }

    #[DataProvider('rowsInTheEmptyBlock')]
    public function testRowsInTheEmptyBlockAreNeverDrawn(string $key, string $template): void
    {
        $found = array_map(
            static fn(Finding $finding): string => $finding->level . ' ' . $finding->code,
            TemplateChecker::checkProfile(TemplateCatalog::profile($key), $template),
        );
        self::assertSame(['check never_shown'], $found);

        foreach ($this->drawnWithAndWithoutRows($key, $template) as $html) {
            self::assertDoesNotMatchRegularExpression('/[{}]|fan_|newsfeed_/', $html);
            self::assertLessThanOrEqual(1, substr_count($html, 'Opened'), $html);
        }
    }

    /**
     * A list's empty block beside its rows, before the loop or after it: no page has both,
     * so their pieces never meet.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function emptyBlocksBesideRows(): array
    {
        return [
            'posts, the empty block first'   => ['newsfeed_template', '{each_newsfeed_entry}<p>{newsfeed_title}</p>{/each_newsfeed_entry}<style>.x::after { content: "{if_no_newsfeed}{newsfeed_{/if_no_newsfeed}{each_newsfeed_entry}title}{/each_newsfeed_entry}"; }</style>', ['{newsfeed_', 'title}']],
            'posts, the empty block after'   => ['newsfeed_template', '{each_newsfeed_entry}<p>{newsfeed_title}</p>{/each_newsfeed_entry}<style>.x::after { content: "{each_newsfeed_entry}{newsfeed_{/each_newsfeed_entry}{if_no_newsfeed}title}{/if_no_newsfeed}"; }</style>', ['{newsfeed_', 'title}']],
            'members, the empty block first' => ['members_template', '<style>.x::after { content: "{if_no_members}{fan_{/if_no_members}{each_member}name}{/each_member}"; }</style>', ['{fan_', 'name}']],
            'members, the empty block after' => ['members_template', '<style>.x::after { content: "{each_member}{fan_{/each_member}{if_no_members}name}{/if_no_members}"; }</style>', ['{fan_', 'name}']],
        ];
    }

    /**
     * @param list<string> $pieces
     */
    #[DataProvider('emptyBlocksBesideRows')]
    public function testAnEmptyBlockBesideItsRowsPutsNothingTogether(string $key, string $template, array $pieces): void
    {
        self::assertSame([], TemplateChecker::checkProfile(TemplateCatalog::profile($key), $template));

        $drawn = $this->drawnWithAndWithoutRows($key, $template);
        foreach ($pieces as $piece) {
            self::assertStringContainsString($piece, implode("\n", $drawn), 'some page shows each piece');
        }
        foreach ($drawn as $html) {
            self::assertStringNotContainsString(implode('', $pieces), $html);
        }
    }

    /**
     * The template drawn by its real page with rows and without them (Owned also with some sections empty,
     * Members also as the country summary).
     *
     * @return list<string>
     */
    private function drawnWithAndWithoutRows(string $key, string $template): array
    {
        $listing = static fn(int $id, ?string $lifecycle = null, bool $upcoming = false, bool $trouble = false): Listing => new Listing(
            id: $id, title: 'L' . $id, listingtype: 'listing', category: 0, subject: 'S' . $id, url: 'https://l' . $id . '.example',
            dbprefix: 'l' . $id . '_', email: 'l@example.test', additionalInfo: '', upcoming: $upcoming, trouble: $trouble,
            joined: '2024-01-02', opened: '2024-01-02', categoryId: null, catid: '0', lifecycle: $lifecycle,
        );
        $member = Member::fromRow(['email' => 'a@example.test', 'name' => 'Ann', 'country' => 'Norway', 'url' => '', 'pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-02']);
        return match ($key) {
            'owned_template'   => [
                ListingRowRenderer::renderTemplate($template, [$listing(1), $listing(2, 'closed'), $listing(3, 'adopted_out'), $listing(4, upcoming: true), $listing(5, trouble: true)], '/uploads', [], []),
                ListingRowRenderer::renderTemplate($template, [$listing(1), $listing(3, 'adopted_out')], '/uploads', [], []),
                ListingRowRenderer::renderTemplate($template, [], '/uploads', [], []),
            ],
            'members_template' => [
                MembersTemplateRenderer::render($template, [$member], [], '/join', 1),
                MembersTemplateRenderer::render($template, [], [], '/join', 0),
                MembersTemplateRenderer::renderWithBody($template, '<ul><li>Norway</li></ul>', '/join', 1),
            ],
            'stats_template'   => $this->drawnByEmbeds([
                ['do' => 'sql', 'sql' => self::PREVIOUS_OWNERS_TABLE],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_listing_previous_owners (fanlisting_id, owner_name, owner_url, sort_order) VALUES (1, 'Ann', '', 1)"],
                ['do' => 'embed', 'embed' => 'stats', 'listing' => 1, 'vars' => ['luster_fanlisting_id' => 1, 'luster_stats_template' => $template]],
                ['do' => 'sql', 'sql' => 'DELETE FROM lstr_listing_previous_owners'],
                ['do' => 'embed', 'embed' => 'stats', 'listing' => 1, 'vars' => ['luster_fanlisting_id' => 1, 'luster_stats_template' => $template]],
            ]),
            'newsfeed_template' => $this->drawnByEmbeds([
                ['do' => 'sql', 'sql' => self::NEWSFEED_TABLE],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, category, author, posted_at) VALUES (1, 'Opened', 'Hi', '', '', '2024-01-02 10:00:00')"],
                ['do' => 'site_setting', 'key' => 'listing_default_newsfeed_template', 'value' => $template],
                ['do' => 'embed', 'embed' => 'newsfeed', 'listing' => 1],
                ['do' => 'sql', 'sql' => 'DELETE FROM lstr_newsfeed'],
                ['do' => 'embed', 'embed' => 'newsfeed', 'listing' => 1],
            ]),
        };
    }

    /** A listing's (through the Global template) and the collective's, two posts, one with an author and categories. */
    public function testNewsFeeds(): void
    {
        foreach ([
            'newsfeed_template'            => ['newsfeed', 1, 'listing_default_newsfeed_template', '1'],
            'collective_newsfeed_template' => ['collective-newsfeed', 0, 'collective_newsfeed_template', 'NULL'],
        ] as $key => [$embed, $listing, $setting, $owner]) {
            self::assertAgree($key, ['page' => [
                static fn(Closure $at): string => $at() . '{each_newsfeed_entry}' . $at() . '{/each_newsfeed_entry}',
                // A listing's own tokens, which only a listing's page fills.
                static fn(PlacementProbes $p): string => $p->one('{typo}') . $p->one('{listing_title}') . $p->one('{listing_subject}') . $p->one('{listing_url}'),
            ]], fn(string $tpl): array => $this->drawnByEmbeds([
                ['do' => 'sql', 'sql' => self::NEWSFEED_TABLE],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, category, author, posted_at) VALUES
                    ({$owner}, 'Opened', '<p>Hello</p>', 'News, Site', 'Star', '2024-01-02 10:00:00'), ({$owner}, 'Moved', 'Plain', '', '', '2024-01-03 10:00:00')"],
                ['do' => 'site_setting', 'key' => $setting, 'value' => $tpl],
                ['do' => 'embed', 'embed' => $embed, 'listing' => $listing],
                ['do' => 'sql', 'sql' => 'DELETE FROM lstr_newsfeed'],
                ['do' => 'embed', 'embed' => $embed, 'listing' => $listing],
            ]), self::lists('newsfeed', 'no_newsfeed'));
        }
    }

    /** All four loops, a wish of each type (one with a link, image, category and description). */
    public function testWishlist(): void
    {
        self::assertAgree('wishlist_template', ['page' => [static function (Closure $at): string {
            $tpl = $at();
            foreach (['wishlist_item', 'wishlist_item_top', 'wishlist_item_wanted', 'wishlist_item_granted'] as $loop) {
                $tpl .= '{each_' . $loop . '}' . $at() . '{/each_' . $loop . '}';
            }
            return $tpl;
        }, self::typo(...)]], fn(string $tpl): array => $this->drawnByEmbeds([
            ['do' => 'sql', 'sql' => self::WISHLIST_TABLE],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_wishlist (subject, url, image, category, type, description) VALUES
                ('Moon', 'https://moon.example', 'moon.png', 'Space', 'top', 'Round'), ('Sun', '', NULL, '', 'wanted', NULL),
                ('Stars', 'https://stars.example', NULL, 'Space', 'granted', 'Many')"],
            ['do' => 'site_setting', 'key' => 'wishlist_template', 'value' => $tpl],
            ['do' => 'embed', 'embed' => 'wishlist', 'listing' => 0],
            ['do' => 'sql', 'sql' => 'DELETE FROM lstr_wishlist'],
            ['do' => 'embed', 'embed' => 'wishlist', 'listing' => 0],
        ]), self::lists('has_items', 'no_items'));
    }

    /**
     * The KIM list's three views through public/embed/kim.php, each drawn before and
     * after two sign-ups for the first listing (one with a site), with every page
     * address and with none.
     */
    public function testKimLists(): void
    {
        $noPages = ['luster_kim_list_url' => '', 'luster_kim_join_url' => '', 'luster_kim_update_url' => '', 'luster_kim_reset_url' => ''];
        // Before the sign-ups, each view has nothing to list (the overview only lists
        // listings with sign-ups).
        foreach ([
            'collective_kim_list_overview_template' => [[], 'kim_listing', null, self::lists('has_listings', 'no_listings')],
            'collective_kim_list_subject_template'  => [['luster_kim_subject_id' => 1], 'kim_member', null, self::lists('has_kim_members', 'no_kim_members')],
            'collective_kim_list_grouped_template'  => [['luster_kim_group_by_subject' => true], 'kim_listing', 'kim_member', self::lists('has_kim_members', 'no_kim_members')],
        ] as $key => [$vars, $loop, $inner, $lists]) {
            $shape = static fn(Closure $at): string => $at() . '{each_' . $loop . '}' . $at()
                . ($inner === null ? '' : '{each_' . $inner . '}' . $at() . '{/each_' . $inner . '}') . '{/each_' . $loop . '}';
            // Sign-ups are only listed inside a listing's block.
            $also = static fn(PlacementProbes $p): string => $p->one('{typo}')
                . ($inner === null ? '' : $p->one('{each_' . $inner . '}{member_name}{/each_' . $inner . '}'));
            $draw = static fn(array $more): array => ['do' => 'embed', 'embed' => 'kim', 'listing' => 0, 'vars' => $vars + $more];

            self::assertAgree($key, ['page' => [$shape, $also]], fn(string $tpl): array => $this->drawnByEmbeds([
                ['do' => 'site_setting', 'key' => $key, 'value' => $tpl],
                $draw([]),
                $draw($noPages),
                ['do' => 'kim_entry', 'as' => 'ann', 'name' => 'Ann', 'email' => 'ann@x.test', 'url' => 'https://ann.example', 'password' => 'pw'],
                ['do' => 'kim_entry', 'as' => 'bob', 'name' => 'Bob', 'email' => 'bob@x.test', 'password' => 'pw'],
                $draw([]),
                $draw($noPages),
            ]), $lists);
        }
    }

    // ---------------------------------------------------------------------
    // Forms, drawn by their embeds
    // ---------------------------------------------------------------------

    /**
     * Each form template, and where the harness draws it: the setting it's saved in (a
     * listing's through the Global template, as above), and each embed that draws it, for
     * a listing (1) or the collective (0).
     *
     * @return array<string, array{string, string, list<array{0: string, 1: int}>}>
     */
    public static function forms(): array
    {
        $forms = [];
        foreach ([
            'join_form'            => [['join', 1]],
            'update_form'          => [['update', 1]],
            'reset_form'           => [['reset', 1]],
            'contact_form'         => [['contact', 1]],
            'codes_submit_form'    => [['codes-submit', 1]],
            'affiliate_apply_form' => [['affiliate-apply', 1]],
        ] as $form => $embeds) {
            $forms[$form . '_template']                   = [$form . '_template', 'listing_default_' . $form . '_template', $embeds];
            $forms['listing_default_' . $form . '_template'] = ['listing_default_' . $form . '_template', 'listing_default_' . $form . '_template', $embeds];
        }
        foreach ([
            'collective_contact_form_template'         => [['collective-contact', 0]],
            'collective_codes_submit_form_template'    => [['collective-codes-submit', 0], ['codes-submit', 0]],
            'collective_affiliate_apply_form_template' => [['affiliate-apply', 0]],
            'collective_adoption_form_template'        => [['adopt', 0]],
            'kim_signup_form_template'                 => [['kim-join', 0]],
            'kim_update_form_template'                 => [['kim-update', 0]],
            'kim_reset_form_template'                  => [['kim-reset', 0]],
            'collective_update_form_template'          => [['collective-update', 0]],
        ] as $key => $embeds) {
            $forms[$key] = [$key, $key, $embeds];
        }
        return $forms;
    }

    /**
     * @param list<array{0: string, 1: int}> $embeds
     */
    #[DataProvider('forms')]
    public function testForm(string $key, string $setting, array $embeds): void
    {
        self::assertAgree($key, ['form' => [static fn(Closure $at): string => $at(), self::typos(...)]], function (string $tpl) use ($setting, $embeds): array {
            $steps = [['do' => 'site_setting', 'key' => $setting, 'value' => $tpl]];
            foreach ($embeds as [$embed, $listing]) {
                $steps[] = ['do' => 'embed', 'embed' => $embed, 'listing' => $listing];
            }
            return $this->drawnByEmbeds($steps);
        });
    }

    /**
     * Each box token's box, drawn by the form's real embed, sends the name its profile
     * says, which is the name the form reads.
     *
     * @param list<array{0: string, 1: int}> $embeds
     */
    #[DataProvider('forms')]
    public function testEachBoxSendsTheNameItsProfileSays(string $key, string $setting, array $embeds): void
    {
        $boxes = TemplateCatalog::profile($key)?->form?->boxes ?? [];
        self::assertNotSame([], $boxes, $key);
        $tokens   = array_keys($boxes);
        $template = '';
        foreach ($tokens as $i => $token) {
            $template .= '«' . $i . '»' . $token . '«/' . $i . '»';
        }
        $steps = [['do' => 'site_setting', 'key' => $setting, 'value' => $template]];
        foreach ($embeds as [$embed, $listing]) {
            $steps[] = ['do' => 'embed', 'embed' => $embed, 'listing' => $listing];
        }
        foreach ($this->drawnByEmbeds($steps) as $html) {
            $sent = [];
            foreach ($tokens as $i => $token) {
                self::assertSame(1, preg_match('/«' . $i . '»(.*?)«\/' . $i . '»/s', $html, $drawn), "{$key}: {$token} isn't drawn");
                preg_match_all('/<(?:input|select|textarea)\b[^>]*\bname="([^"]*)"/i', $drawn[1], $names);
                $sent[$token] = array_values(array_unique($names[1]));
            }
            self::assertSame(array_map(static fn(string $name): array => [$name], $boxes), $sent, $key);
        }
    }

    /**
     * The conditions each form embed settles the same way every time, written here from
     * its code (a true or false written into its TemplateEngine::conditionals() call). No
     * other form embed writes one.
     */
    private const FIXED = [
        'update'    => ['not_signed_in' => true, 'signed_in' => false],
        'reset'     => ['step_email' => true, 'step_confirm' => false, 'token_valid' => false, 'token_invalid' => false],
        'kim-reset' => ['step_email' => true, 'step_confirm' => false, 'token_valid' => false, 'token_invalid' => false],
    ];

    /**
     * A form's conditions that never change are the ones its embed settles, each the way
     * the embed draws it.
     *
     * @param list<array{0: string, 1: int}> $embeds
     */
    #[DataProvider('forms')]
    public function testAFormsFixedConditionsAreTheOnesItsEmbedSettles(string $key, string $setting, array $embeds): void
    {
        $fixed = [];
        foreach ($embeds as [$embed]) {
            $fixed += self::FIXED[$embed] ?? [];
        }
        $profile = TemplateCatalog::profile($key)?->fixed ?? [];
        ksort($fixed);
        ksort($profile);
        self::assertSame($fixed, $profile, $key);
        if ($fixed === []) {
            return;
        }

        $template = '';
        foreach (array_keys($fixed) as $name) {
            $template .= '«' . $name . '»{if_' . $name . '}on{/if_' . $name . '}«/' . $name . '»';
        }
        $steps = [['do' => 'site_setting', 'key' => $setting, 'value' => $template]];
        foreach ($embeds as [$embed, $listing]) {
            $steps[] = ['do' => 'embed', 'embed' => $embed, 'listing' => $listing];
        }
        foreach ($this->drawnByEmbeds($steps) as $html) {
            foreach ($fixed as $name => $on) {
                self::assertSame(1, preg_match('/«' . $name . '»(.*?)«\/' . $name . '»/s', $html, $drawn), "{$key}: {if_{$name}} isn't drawn");
                self::assertSame($on ? 'on' : '', $drawn[1], "{$key}: {if_{$name}}");
            }
        }
    }

    /**
     * The host page's $luster_* value for each link a form's conditions are worked out
     * from (TemplateProfile::$derived), as its embed reads it: '' leaves the link out.
     */
    private const LINK_VARS = [
        'update_url'        => 'luster_update_url',
        'lost_password_url' => 'luster_lost_password_url',
        'kim_update_url'    => 'luster_kim_update_url',
        'kim_reset_url'     => 'luster_kim_reset_url',
        'kim_list_url'      => 'luster_kim_list_url',
        'kim_join_url'      => 'luster_kim_join_url',
    ];

    /**
     * The forms whose profiles work some conditions out from others.
     *
     * @return array<string, array{string, string, list<array{0: string, 1: int}>}>
     */
    public static function formsWithDerived(): array
    {
        return array_filter(self::forms(), static fn(array $form): bool => (TemplateCatalog::profile($form[0])?->derived ?? []) !== []);
    }

    /**
     * Each condition a form's profile works out from others is on, as its embed draws
     * it, exactly when one of those is: drawn with each of them on and off.
     *
     * @param list<array{0: string, 1: int}> $embeds
     */
    #[DataProvider('formsWithDerived')]
    public function testAFormsDerivedConditionsAreTheOnesItsEmbedWorksOut(string $key, string $setting, array $embeds): void
    {
        $derived  = TemplateCatalog::profile($key)?->derived ?? [];
        $bases    = array_values(array_unique(array_merge(...array_values($derived))));
        $names    = array_values(array_unique([...array_keys($derived), ...$bases]));
        $template = '';
        foreach ($names as $name) {
            $template .= '«' . $name . '»{if_' . $name . '}on{/if_' . $name . '}«/' . $name . '»';
        }
        $steps = [['do' => 'site_setting', 'key' => $setting, 'value' => $template]];
        $ways  = [];
        for ($bits = 0; $bits < (1 << count($bases)); $bits++) {
            $way  = [];
            $vars = [];
            foreach ($bases as $i => $base) {
                self::assertArrayHasKey($base, self::LINK_VARS, $key);
                $way[$base]                   = (($bits >> $i) & 1) === 1;
                $vars[self::LINK_VARS[$base]] = $way[$base] ? 'https://fans.test/' . $base . '.php' : '';
            }
            foreach ($embeds as [$embed, $listing]) {
                $steps[] = ['do' => 'embed', 'embed' => $embed, 'listing' => $listing, 'vars' => $vars];
                $ways[]  = $way;
            }
        }
        foreach ($this->drawnByEmbeds($steps) as $i => $html) {
            foreach ($names as $name) {
                $on = $ways[$i][$name] ?? in_array(true, array_map(static fn(string $base): bool => $ways[$i][$base], $derived[$name]), true);
                self::assertSame(1, preg_match('/«' . $name . '»(.*?)«\/' . $name . '»/s', $html, $drawn), "{$key}: {if_{$name}} isn't drawn");
                self::assertSame($on ? 'on' : '', $drawn[1], "{$key}: {if_{$name}} with " . json_encode($ways[$i]));
            }
        }
    }

    /**
     * A token a form's embed always fills with nothing, or with "#" (a link to nowhere),
     * as written in its code, has a Tip: an owner who uses it is told why it shows nothing.
     */
    public function testATokenAFormAlwaysLeavesEmptyHasATip(): void
    {
        $read = [];
        foreach (self::forms() as [$key, , $embeds]) {
            $tips = TemplateCatalog::profile($key)?->tokenTips ?? [];
            foreach ($embeds as [$embed]) {
                $code = (string) file_get_contents(dirname(__DIR__, 2) . '/public/embed/' . $embed . '.php');
                preg_match_all("/'(\\{[a-z0-9_]+\\})'\\s*=>\\s*'#?'\\s*,/", $code, $empty);
                foreach ($empty[1] as $token) {
                    self::assertArrayHasKey($token, $tips, "{$key}: {$token}");
                    $read[] = $token;
                }
            }
        }
        // The code is read at all: the Update form's sign-out link is "#".
        self::assertContains('{sign_out_url}', $read);
    }

    // ---------------------------------------------------------------------

    /**
     * Each mode's shape (the places its loops make), filled twice:
     * - with every probe the profile knows at every place, and $more there too, plus the
     *   case's own probes: the renderer and the checker agree on each, every probe is
     *   drawn somewhere, and the {typo} probe is left as typed (so the probes are read at
     *   all);
     * - with every value and condition the catalog knows that the profile doesn't, at
     *   every place: the checker says each is left as typed, so the renderer must too.
     *
     * @param array<string, array{0: Closure(Closure(): string): string, 1: Closure(PlacementProbes): string, 2?: list<string>}> $cases
     *        by mode: the shape, which calls its argument for the probes at each place; the
     *        case's own probes, after it; and names this mode leaves out
     * @param callable(string): list<string> $draw every drawing of one template
     * @param list<string>                   $more more probes' bodies for every place
     * @param list<string>                   $alsoNames more names the profile mustn't leave out, if the page fills them
     */
    private static function assertAgree(string|TemplateProfile $key, array $cases, callable $draw, array $more = [], array $alsoNames = []): void
    {
        $profile = $key instanceof TemplateProfile ? $key : TemplateCatalog::profile($key);
        self::assertNotNull($profile, (string) ($key instanceof TemplateProfile ? $key->key : $key));
        $key = $profile->key;
        [$values, $conditions] = PlacementProbes::names($profile);
        [$otherValues, $otherConditions] = PlacementProbes::others($profile, $alsoNames);
        foreach ($cases as $mode => $case) {
            [$shape, $also] = $case;
            $out            = $case[2] ?? [];
            $probes         = new PlacementProbes();
            $template       = $shape(static fn(): string => $probes->all(array_values(array_diff($values, $out)), array_values(array_diff($conditions, $out)))
                . implode('', array_map($probes->one(...), $more))) . $also($probes);
            $compared       = $probes->compare($profile, $template, $draw($template));

            self::assertSame([], $compared['disagree'], "{$key}, {$mode}");
            self::assertSame([], $compared['unseen'], "{$key}, {$mode}: probes no drawing shows");
            self::assertContains('{typo}', $compared['typed'], "{$key}, {$mode}");

            $others = new PlacementProbes();
            $filled = $others->filled($draw($shape(static fn(): string => $others->all($otherValues, $otherConditions))));
            self::assertSame([], $filled['filled'], "{$key}, {$mode}: filled, though the profile doesn't know them");
            self::assertSame([], $filled['unseen'], "{$key}, {$mode}: names the profile doesn't know that no drawing shows");
        }
    }

    private static function typo(PlacementProbes $probes): string
    {
        return $probes->one('{typo}');
    }

    /**
     * A list's two conditions, each around a {typo}. Their drawings have something to
     * list and nothing, so each one's typo shows somewhere on the page, but not inside
     * a row: a row means the list has something.
     *
     * @return list<string>
     */
    private static function lists(string $something, string $nothing): array
    {
        return ['{if_' . $something . '}{typo}{/if_' . $something . '}', '{if_' . $nothing . '}{typo}{/if_' . $nothing . '}'];
    }

    private static function typos(PlacementProbes $probes): string
    {
        return $probes->one('{typo}') . $probes->one('{if_typo}a{/if_typo}');
    }

    /**
     * The HTML of each embed these harness steps draw.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<string>
     */
    private function drawnByEmbeds(array $steps): array
    {
        $result = $this->runOne(['layout' => 'owned', 'steps' => $steps]);
        self::assertNull($result['error'] ?? null);
        return array_map(static fn(array $embed): string => (string) $embed['html'], $result['embeds']);
    }
}
