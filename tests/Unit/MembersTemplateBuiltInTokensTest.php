<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Models\AdditionalField;
use Luster\Models\Member;
use Luster\Support\MembersTemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * {fan_name}, {fan_url}, {fan_country} and {fan_added} are always the member's own. A field
 * an import gave one of those names answers to {fan_field:name} instead. Also: a per-row
 * template on the country view gives the country list, not its own tokens as text.
 */
final class MembersTemplateBuiltInTokensTest extends TestCase
{
    private const ROW = '{each_member}[{fan_name}|{fan_url}|{fan_country}|{fan_added}]'
        . '[{fan_field:name}|{fan_field:url}|{fan_field:country}|{fan_field:added}]{/each_member}';

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function builtIns(): array
    {
        return [
            'name'    => ['name', '{fan_name}', 'Real Name'],
            'url'     => ['url', '{fan_url}', 'https://real.test/'],
            'country' => ['country', '{fan_country}', 'Norway'],
            'added'   => ['added', '{fan_added}', 'January 2nd 2026'],
        ];
    }

    /** @dataProvider builtIns */
    public function testTheBuiltInTokenIsTheMembersOwnAndTheFieldHasItsOwn(string $fieldName, string $token, string $membersOwn): void
    {
        $html = $this->render('{each_member}' . $token . '|{fan_field:' . $fieldName . '}{/each_member}', [$this->field($fieldName)], [
            'additional_' . $fieldName => 'Field answer',
        ]);

        self::assertSame($membersOwn . '|Field answer', $html);
    }

    /** @dataProvider builtIns */
    public function testTheFieldTokenWorksOnAPerRowTemplateToo(string $fieldName, string $token, string $membersOwn): void
    {
        $html = $this->render($token . '|{fan_field:' . $fieldName . '}', [$this->field($fieldName)], [
            'additional_' . $fieldName => 'Field answer',
        ]);

        self::assertSame($membersOwn . '|Field answer', $html);
    }

    public function testAllFourAtOnce(): void
    {
        $fields = array_map(fn(string $name): AdditionalField => $this->field($name), ['name', 'url', 'country', 'added']);

        $html = $this->render(self::ROW, $fields, [
            'additional_name' => 'n', 'additional_url' => 'u', 'additional_country' => 'c', 'additional_added' => 'a',
        ]);

        self::assertSame('[Real Name|https://real.test/|Norway|January 2nd 2026][n|u|c|a]', $html);
    }

    public function testWithNoSuchFieldsTheBuiltInsAreUnchanged(): void
    {
        $html = $this->render('{each_member}{fan_name}|{fan_url}|{fan_country}|{fan_added}{/each_member}', [], []);

        self::assertSame('Real Name|https://real.test/|Norway|January 2nd 2026', $html);
    }

    public function testOnlyThoseFourNamesGetAFieldToken(): void
    {
        $html = $this->render('{each_member}{fan_fave}|{fan_field:fave}{/each_member}', [$this->field('fave')], ['additional_fave' => 'F']);

        self::assertSame('F|{fan_field:fave}', $html);
    }

    public function testOtherCapitalsAreTheirOwnTokenAsBefore(): void
    {
        $html = $this->render('{each_member}{fan_name}|{fan_Name}|{fan_field:Name}{/each_member}', [$this->field('Name')], ['additional_Name' => 'Field']);

        self::assertSame('Real Name|Field|{fan_field:Name}', $html);
    }

    public function testAFieldNamedEmailKeepsItsToken(): void
    {
        $html = $this->render('{each_member}{fan_email}|{fan_field:email}{/each_member}', [$this->field('email')], ['additional_email' => 'Typed']);

        self::assertSame('Typed|{fan_field:email}', $html);
    }

    public function testTheFieldAnswerIsEscaped(): void
    {
        $html = $this->render('{each_member}{fan_field:name}{/each_member}', [$this->field('name')], ['additional_name' => '<b>"x"</b>']);

        self::assertSame('&lt;b&gt;&quot;x&quot;&lt;/b&gt;', $html);
    }

    /**
     * A field called name next to one called additional_name: each answer goes where it
     * belongs, whichever comes first.
     *
     * @return array<string, array{0: list<string>}>
     */
    public static function fieldOrders(): array
    {
        return ['name first' => [['name', 'additional_name']], 'additional_name first' => [['additional_name', 'name']]];
    }

    /**
     * @dataProvider fieldOrders
     * @param list<string> $order
     */
    public function testNameAndAdditionalNameTogether(array $order): void
    {
        $fields = array_map(fn(string $name): AdditionalField => $this->field($name), $order);
        $tpl    = '{each_member}{fan_name}|{fan_field:name}|{fan_additional_name}'
            . '|{if_fan_field:name}F{/if_fan_field:name}{if_no_fan_field:name}-{/if_no_fan_field:name}'
            . '|{if_fan_additional_name}A{/if_fan_additional_name}{if_no_fan_additional_name}-{/if_no_fan_additional_name}{/each_member}';

        self::assertSame('Real Name|Field|Other|F|A', $this->render($tpl, $fields, [
            'additional_name' => 'Field', 'additional_additional_name' => 'Other',
        ]));
        self::assertSame('Real Name||Other|-|A', $this->render($tpl, $fields, [
            'additional_name' => '', 'additional_additional_name' => 'Other',
        ]));
        self::assertSame('Real Name|Field||F|-', $this->render($tpl, $fields, [
            'additional_name' => 'Field', 'additional_additional_name' => '',
        ]));
    }

    // -----------------------------------------------------------------------
    // Conditionals
    // -----------------------------------------------------------------------

    /** @dataProvider builtIns */
    public function testTheFieldConditionalsFollowTheFieldsAnswer(string $fieldName): void
    {
        $tpl = '{each_member}{if_fan_field:' . $fieldName . '}yes{/if_fan_field:' . $fieldName . '}'
            . '{if_no_fan_field:' . $fieldName . '}no{/if_no_fan_field:' . $fieldName . '}{/each_member}';

        self::assertSame('yes', $this->render($tpl, [$this->field($fieldName)], ['additional_' . $fieldName => 'x']));
        self::assertSame('no', $this->render($tpl, [$this->field($fieldName)], ['additional_' . $fieldName => '']));
    }

    public function testIfFanUrlAndIfFanCountryStayTheMembersOwn(): void
    {
        $fields = [$this->field('url'), $this->field('country')];
        $tpl    = '{each_member}{if_fan_url}U{/if_fan_url}{if_no_fan_url}u{/if_no_fan_url}'
            . '{if_fan_country}C{/if_fan_country}{if_no_fan_country}c{/if_no_fan_country}{/each_member}';

        // The member has both, the fields are blank.
        self::assertSame('UC', $this->render($tpl, $fields, ['additional_url' => '', 'additional_country' => '']));
        // The member has neither, the fields are answered.
        self::assertSame('uc', $this->render($tpl, $fields, ['additional_url' => 'x', 'additional_country' => 'y'], url: '', country: ''));
    }

    public function testIfFanNameAndIfFanAddedStayTheFields(): void
    {
        $fields = [$this->field('name'), $this->field('added')];
        $tpl    = '{each_member}{if_fan_name}N{/if_fan_name}{if_no_fan_name}n{/if_no_fan_name}'
            . '{if_fan_added}A{/if_fan_added}{if_no_fan_added}a{/if_no_fan_added}{/each_member}';

        self::assertSame('NA', $this->render($tpl, $fields, ['additional_name' => 'x', 'additional_added' => 'y']));
        self::assertSame('na', $this->render($tpl, $fields, ['additional_name' => '', 'additional_added' => '']));
    }

    // -----------------------------------------------------------------------
    // The country view
    // -----------------------------------------------------------------------

    public function testAPerRowTemplateLeavesTheCountryViewToLuster(): void
    {
        $html = MembersTemplateRenderer::renderWithBody(
            '{fan_name} {fan_email} - {fan_url} {fan_fave}',
            '<ul class="fl-member-list"><li class="fl-member-item">Norway (2)</li></ul>',
            'https://example.test/join',
            1,
            'Showing 1 of 1 country',
            '<a>Date</a>',
            '<a>Name</a>',
            '<strong>Country</strong>',
            [$this->field('fave')],
        );

        self::assertSame('', $html, 'members.php shows its own country view for an empty string');
    }

    /**
     * The whole country page, put together the way public/embed/members.php does it:
     * the renderer's answer goes into the real members.php fragment.
     *
     * @return array<string, array{0: list<array{country: string, fan_count: int}>, 1: bool}>
     */
    public static function countryPages(): array
    {
        $two = [['country' => 'Norway', 'fan_count' => 2], ['country' => 'Peru <&>', 'fan_count' => 1]];

        return [
            'countries, sort links on'     => [$two, true],
            'countries, sort links off'    => [$two, false],
            'no countries, sort links on'  => [[], true],
            'no countries, sort links off' => [[], false],
        ];
    }

    /**
     * @dataProvider countryPages
     * @param list<array{country: string, fan_count: int}> $countries
     */
    public function testAPerRowTemplateGetsLustersWholeCountryPage(array $countries, bool $showSearch): void
    {
        $html = $this->countryPage('{fan_name} {fan_email} - {fan_url}', $countries, $showSearch);

        self::assertStringNotContainsString('{fan_', $html);
        self::assertSame($showSearch, str_contains($html, 'class="fl-member-sort"'), 'the sort links follow the setting');
        self::assertSame($showSearch, str_contains($html, 'href="/fans?sort=name"'), 'Name sort reaches members with no country');
        if ($countries === []) {
            self::assertStringContainsString('No countries', $html);
            self::assertStringContainsString('<p class="fl-empty">No members yet.', $html);
        } else {
            self::assertStringContainsString('Showing 1–2 of 2 countries', $html);
            self::assertStringContainsString('href="/fans?sort=country&amp;country=Norway">Norway</a>', $html);
            self::assertStringContainsString('>Peru &lt;&amp;&gt;</a>', $html);
            self::assertStringNotContainsString('fl-empty', $html);
        }
    }

    public function testATemplateWithALoopKeepsItsOwnCountryPage(): void
    {
        $html = $this->countryPage('<div class="mine">{each_member}{fan_name}{/each_member}</div>', [['country' => 'Norway', 'fan_count' => 2]], true);

        self::assertStringContainsString('<div class="mine"><ul class="fl-member-list">', $html);
        self::assertStringNotContainsString('class="fl-member-sort"', $html, "Luster's own sort bar isn't added to a custom page");
    }

    public function testATemplateWithALoopStillWrapsTheCountryList(): void
    {
        $html = MembersTemplateRenderer::renderWithBody(
            '<div>{sort_link_country} {stats_line}{each_member}{fan_name}{/each_member}</div>',
            '<ul>Norway</ul>',
            'https://example.test/join',
            1,
            'Showing 1 of 1 country',
            '',
            '',
            '<strong>Country</strong>',
        );

        self::assertSame('<div><strong>Country</strong> Showing 1 of 1 country<ul>Norway</ul></div>', $html);
    }

    public function testALoopBlockSplitOverLinesCountsAsALoop(): void
    {
        $html = MembersTemplateRenderer::renderWithBody(
            "<div>{each_member}\n{fan_name}\n{/each_member}</div>",
            '<ul>Norway</ul>',
            'https://example.test/join',
            1,
        );

        self::assertSame('<div><ul>Norway</ul></div>', $html);
    }

    // -----------------------------------------------------------------------

    /**
     * The country view as public/embed/members.php builds it (Path B), through the real
     * templates/default/members.php.
     *
     * @param list<array{country: string, fan_count: int}> $countries
     */
    private function countryPage(string $template, array $countries, bool $showSearch): string
    {
        $e       = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $summary = [];
        $rows    = '';
        foreach ($countries as $row) {
            $url       = '/fans?sort=country&country=' . urlencode($row['country']);
            $summary[] = $row + ['url' => $url];
            $rows     .= '<li class="fl-member-item"><a class="fl-member-name" href="' . $e($url) . '">' . $e($row['country'])
                . '</a> <span class="fl-member-country">(' . $row['fan_count'] . ')</span></li>' . "\n";
        }
        $total     = count($countries);
        $statsLine = $total === 0 ? 'No countries' : 'Showing 1–' . $total . ' of ' . $total . ' ' . ($total === 1 ? 'country' : 'countries');

        $members_html    = MembersTemplateRenderer::renderWithBody(
            $template, '<ul class="fl-member-list">' . "\n" . $rows . '</ul>', 'https://example.test/join', $total,
            $statsLine, '', '', '', [], $showSearch,
        );
        $country_summary = $summary;
        $stats_line      = $statsLine;
        $show_search     = $showSearch;
        $members         = [];
        $fields          = [];
        $country         = '';
        $sort            = 'country';
        $members_base    = '/fans';
        $pagination      = '';
        $join_url        = 'https://example.test/join';
        $date_format     = '';

        ob_start();
        try {
            include dirname(__DIR__, 2) . '/templates/default/members.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /**
     * @param AdditionalField[]     $fields
     * @param array<string, string> $columns The member's extra columns, on the enth_ layout.
     */
    private function render(string $template, array $fields, array $columns, string $url = 'https://real.test/', string $country = 'Norway'): string
    {
        $member = new Member(
            id: 1,
            name: 'Real Name',
            email: 'fan@example.test',
            url: $url,
            country: $country,
            showurl: true,
            password: 'hash',
            approved: true,
            rejected: false,
            added: '2026-01-02',
            updated: '2026-01-02',
            extraColumns: $columns,
            bareLayout: false,
        );

        return MembersTemplateRenderer::render($template, [$member], $fields, 'https://example.test/join', 1);
    }

    private function field(string $name): AdditionalField
    {
        return new AdditionalField($name, ucfirst($name), 'text', false);
    }
}
