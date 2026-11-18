<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The members embed opens on the country view, which only lists members who gave a
 * country. When none did (a listing that doesn't ask for one, or members added
 * without it) it used to say "No members yet. Want to join?" above an empty page.
 * Now everyone is listed by name, with Country still the chosen sort.
 *
 * Runs the real public/embed/members.php through Support/member-auth-harness.php.
 */
final class MembersCountryViewTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const COUNTRY_CHOSEN = '<strong aria-current="page" class="fl-member-sort-link">Country</strong>';
    private const NO_MEMBERS     = 'No members yet.';

    private static function member(string $email, string $name, string $country, string $status = 'approved'): array
    {
        return ['listing' => 1, 'email' => $email, 'name' => $name, 'country' => $country, 'status' => $status];
    }

    /**
     * @param list<array<string, mixed>> $members
     * @param list<array<string, mixed>> $embeds  Extra keys for each embed step.
     * @return list<string> Each embed's HTML.
     */
    private function draw(string $layout, array $members, array $embeds, array $steps = []): array
    {
        foreach ($embeds as $embed) {
            $steps[] = ['do' => 'embed', 'embed' => 'members'] + $embed;
        }
        $r = $this->runOne(['layout' => $layout, 'members' => $members, 'steps' => $steps]);

        self::assertNull($r['error']);
        return array_column($r['embeds'], 'html');
    }

    public function testWithNoCountriesEveryApprovedMemberIsListedByName(): void
    {
        foreach (['owned', 'enth'] as $layout) {
            [$html] = $this->draw($layout, [
                self::member('zoe@x.test', 'Zoe Blank', ''),
                self::member('amy@x.test', 'Amy Blank', ''),
                self::member('pat@x.test', 'Pat Pending', '', 'pending'),
            ], [[]]);

            self::assertStringNotContainsString(self::NO_MEMBERS, $html, $layout);
            self::assertStringContainsString(self::COUNTRY_CHOSEN, $html, $layout . ': Country is still the chosen sort');
            self::assertStringContainsString('Showing 1–2 of 2 members', $html, $layout);
            self::assertStringNotContainsString('Pat Pending', $html, $layout . ': approved members only');
            self::assertLessThan(strpos($html, 'Zoe Blank'), (int) strpos($html, 'Amy Blank'), $layout . ': by name');
            self::assertStringContainsString('Amy Blank', $html, $layout);
        }
    }

    public function testTheNextPageStaysOnTheCountrySortAndShowsTheRest(): void
    {
        $members = [self::member('zoe@x.test', 'Zoe Blank', ''), self::member('amy@x.test', 'Amy Blank', '')];
        [$first, $second] = $this->draw('owned', $members, [
            ['vars' => ['luster_per_page' => 1]],
            ['vars' => ['luster_per_page' => 1], 'url' => 'https://fans.test/fans.php?sort=country&page=2'],
        ]);

        self::assertStringContainsString('Amy Blank', $first);
        self::assertStringNotContainsString('Zoe Blank', $first);
        self::assertStringContainsString('href="/members?sort=country&amp;page=2"', $first);

        self::assertStringContainsString('Zoe Blank', $second);
        self::assertStringNotContainsString('Amy Blank', $second);
        self::assertStringContainsString(self::COUNTRY_CHOSEN, $second);
        self::assertStringContainsString('Showing 2–2 of 2 members', $second);
    }

    public function testACustomTemplateListsTheMembersToo(): void
    {
        [$html] = $this->draw('owned', [self::member('amy@x.test', 'Amy Blank', '')], [[]], [
            ['do' => 'site_setting', 'key' => 'listing_default_members_template',
                'value' => '<div class="mine">{sort_link_country} {stats_line}{each_member}<p>{fan_name}</p>{/each_member}{if_no_members}Nobody{/if_no_members}</div>'],
        ]);

        self::assertStringContainsString('<div class="mine">' . self::COUNTRY_CHOSEN . ' Showing 1–1 of 1 members<p>Amy Blank</p></div>', $html);
    }

    public function testWithCountriesTheCountryViewIsUnchanged(): void
    {
        [$html] = $this->draw('owned', [
            self::member('amy@x.test', 'Amy Norway', 'Norway'),
            self::member('zoe@x.test', 'Zoe Blank', ''),
        ], [[]]);

        self::assertStringContainsString('Showing 1–1 of 1 country', $html);
        self::assertStringContainsString('href="/members?sort=country&amp;country=Norway">Norway</a>', $html);
        self::assertStringNotContainsString('Amy Norway', $html, 'countries, not members');
        self::assertStringNotContainsString(self::NO_MEMBERS, $html);
    }

    public function testWithNoApprovedMembersItStillSaysSo(): void
    {
        [$html] = $this->draw('owned', [self::member('pat@x.test', 'Pat Pending', '', 'pending')], [[]]);

        self::assertStringContainsString('<p class="fl-empty">' . self::NO_MEMBERS, $html);
        self::assertStringNotContainsString('Pat Pending', $html);
    }
}
