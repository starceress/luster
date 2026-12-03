<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Luster\Core\Countries;
use Luster\Core\FieldRenderer;
use Luster\Core\FieldWrapper;
use Luster\Support\FormFieldBuilder;
use Luster\Support\FormIds;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Public forms and the country list:
 *  - Update: a saved country that isn't on the list (an older "UK") showed as the
 *    first country, Afghanistan, and saving the form changed it to that.
 *  - Collective Update: the country box started on the first membership's country,
 *    so changing only a name sent that country for every membership picked.
 *  - Join and Update: the Country label wasn't tied to its list.
 *  - Two forms on a page repeated their field ids, so a label in the second form
 *    put the cursor in the first. The first form keeps its ids; a repeat gets -2.
 *
 * What a browser picks and sends from a <select> is worked out the way a browser
 * does it (browserValue()), not by looking for option text.
 */
final class PublicFormCountryAndIdsTest extends TestCase
{
    use RunsMemberAuthHarness;

    protected function setUp(): void
    {
        FormIds::forget();
    }

    // --- What a browser does with a <select>

    /**
     * What a browser shows and sends for $select: the last option marked selected,
     * else the first that isn't disabled. A disabled choice is shown but not sent
     * (null).
     */
    private static function browserValue(DOMElement $select): ?string
    {
        $chosen = null;
        $first  = null;
        foreach ($select->getElementsByTagName('option') as $option) {
            if ($option->hasAttribute('selected')) {
                $chosen = $option;
            }
            if ($first === null && !$option->hasAttribute('disabled')) {
                $first = $option;
            }
        }
        $chosen ??= $first;
        if ($chosen === null || $chosen->hasAttribute('disabled')) {
            return null;
        }

        return $chosen->getAttribute('value');
    }

    private static function xpath(string $html): DOMXPath
    {
        $doc      = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    private static function selectIn(string $html, string $name): DOMElement
    {
        $select = self::xpath($html)->query('//select[@name="' . $name . '"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $select, "no <select name=\"{$name}\">");

        return $select;
    }

    /** The text of the label tied to element $id (label for=), or null when none is. */
    private static function labelFor(string $html, string $id): ?string
    {
        $labels = self::xpath($html)->query('//label[@for="' . $id . '"]');

        return $labels->length === 1 ? trim((string) $labels->item(0)?->textContent) : null;
    }

    // --- FormIds

    public function testIdsAreUniqueOnAPage(): void
    {
        self::assertSame('join-name', FormIds::claim('join-name'));
        self::assertSame('join-name-2', FormIds::claim('join-name'));
        self::assertSame('join-name-3', FormIds::claim('join-name'));
        self::assertSame('country', FormIds::claim('country'));
        self::assertSame('', FormIds::claim(''), 'a group with no id keeps none');
        self::assertSame('', FormIds::claim(''));

        FormIds::forget();
        self::assertSame('join-name', FormIds::claim('join-name'), 'a new page starts again');
    }

    public function testTwoFormsOnAPageEachLabelTheirOwnBoxes(): void
    {
        $fb          = new FormFieldBuilder(new FieldRenderer(), new FieldWrapper());
        $descriptors = [
            ['type' => 'text', 'name' => 'name', 'id' => 'join-name', 'label' => 'Name'],
            ['type' => 'text', 'name' => 'field_fave', 'id' => 'f-fave', 'label' => 'Favourite'],
        ];

        $first  = $fb->build($descriptors, '');
        $second = $fb->build($descriptors, '');

        self::assertStringContainsString('id="join-name"', $first['name'], 'the first form keeps its ids');
        self::assertStringContainsString('id="join-name-2"', $second['name']);
        self::assertSame('Name', self::labelFor($second['name'], 'join-name-2'));
        self::assertSame('Favourite', self::labelFor($second['field_fave'], 'f-fave-2'));
        self::assertStringContainsString('id="wrap-join-name-2"', $second['name'], 'the wrapper follows');
    }

    public function testReadyMadeHtmlKeepsTheIdItClaimed(): void
    {
        $fb = new FormFieldBuilder(new FieldRenderer(), new FieldWrapper());
        FormIds::claim('country');
        $id = FormIds::claim('country');

        $built = $fb->build([
            ['type' => 'text', 'name' => 'country', 'id' => $id, 'label' => 'Country', 'raw_input' => Countries::buildSelect('', $id)],
        ], '');

        self::assertSame('country-2', $id);
        self::assertSame('Country', self::labelFor($built['country'], 'country-2'));
        self::assertSame('country-2', self::selectIn($built['country'], 'country')->getAttribute('id'));
    }

    // --- Countries::buildSelect()

    /** @return array<string, array{string, ?string}> */
    public static function savedCountries(): array
    {
        return [
            'on the list'              => ['Canada', 'Canada'],
            'an older spelling'        => ['UK', 'UK'],
            'a longer spelling'        => ['United States of America', 'United States of America'],
            'none saved'               => ['', null],
            'text that needs escaping' => ['Côte d\'Ivoire & <b>', 'Côte d\'Ivoire & <b>'],
        ];
    }

    #[DataProvider('savedCountries')]
    public function testTheSavedCountryIsWhatTheBrowserPicksAndSends(string $saved, ?string $sent): void
    {
        $select = self::selectIn(Countries::buildSelect($saved), 'country');

        self::assertSame($sent, self::browserValue($select));
        self::assertNotSame('Afghanistan', self::browserValue($select));
    }

    public function testAKeepChoiceStartsPickedAndSendsNothingToChange(): void
    {
        $html   = Countries::buildSelect('', 'fl-cu-country', 'country', "Keep each membership's current country");
        $select = self::selectIn($html, 'country');

        self::assertSame('', self::browserValue($select), 'an empty country means keep each one');
        self::assertStringContainsString('Keep each membership&#039;s current country', $html);
        self::assertSame('Japan', self::browserValue(self::selectIn(
            Countries::buildSelect('Japan', 'fl-cu-country', 'country', 'Keep'),
            'country',
        )), 'a country picked on an earlier try stays picked');
    }

    // --- Real embeds

    private const FAN = ['email' => 'a@x.test', 'password' => 'a-password-1', 'listing' => 1];

    /** @return array<string, array{string}> */
    public static function updateCountries(): array
    {
        return [
            'an older spelling' => ['UK'],
            'on the list'       => ['Canada'],
            'none saved'        => [''],
        ];
    }

    #[DataProvider('updateCountries')]
    public function testUpdatingOnlyTheNameKeepsTheSavedCountry(string $saved): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [['country' => $saved] + self::FAN],
            'steps'   => [
                ['do' => 'signed_in'],
                ['do' => 'embed', 'embed' => 'update', 'url' => 'https://fans.test/update.php'],
                ['do' => 'embed_post', 'embed' => 'update', 'post' => ['new_name' => 'Renamed Fan']],
            ],
        ]);

        self::assertNull($r['error']);
        $form   = $r['embeds'][0]['html'];
        $select = self::selectIn($form, 'country');
        self::assertSame($saved === '' ? null : $saved, self::browserValue($select), 'what the browser shows and sends');
        self::assertSame('New Country', self::labelFor($form, $select->getAttribute('id')), 'the label is tied to the list');

        self::assertSame('Renamed Fan', $r['members'][1][0]['name']);
        self::assertSame($saved, $r['members'][1][0]['country']);
    }

    public function testTheJoinFormsCountryLabelIsTiedToItsList(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [['do' => 'embed', 'embed' => 'join', 'url' => 'https://fans.test/join.php']],
        ]);

        self::assertNull($r['error']);
        $form   = $r['embeds'][0]['html'];
        $select = self::selectIn($form, 'country');
        self::assertSame('country', $select->getAttribute('id'), 'a page with one form keeps the usual id');
        self::assertSame('Country', preg_replace('/\s*\*$/', '', (string) self::labelFor($form, 'country')));
    }

    public function testTwoJoinFormsOnOnePageHaveNoIdInCommon(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ['do' => 'embed', 'embed' => 'join', 'url' => 'https://fans.test/join.php', 'listing' => 1],
                ['do' => 'embed', 'embed' => 'join', 'url' => 'https://fans.test/join.php', 'listing' => 2, 'same_page' => true],
            ],
        ]);

        self::assertNull($r['error']);
        $page = $r['embeds'][0]['html'] . $r['embeds'][1]['html'];
        $ids  = [];
        foreach (self::xpath($page)->query('//*[@id]') as $element) {
            $ids[] = $element->getAttribute('id');
        }
        self::assertNotEmpty($ids);
        self::assertSame([], array_values(array_unique(array_diff_assoc($ids, array_unique($ids)))), 'no id is used twice');

        // Every label in the second form points at a box in the second form.
        $second = self::xpath($r['embeds'][1]['html']);
        foreach ($second->query('//label[@for]') as $label) {
            $for = $label->getAttribute('for');
            self::assertSame(1, $second->query('//*[@id="' . $for . '"]')->length, "label for={$for} is in its own form");
        }
    }

    public function testTwoContactFormsOnOnePageHaveNoIdInCommon(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ['do' => 'embed', 'embed' => 'contact', 'url' => 'https://fans.test/contact.php', 'listing' => 1],
                ['do' => 'embed', 'embed' => 'contact', 'url' => 'https://fans.test/contact.php', 'listing' => 2, 'same_page' => true],
            ],
        ]);

        self::assertNull($r['error']);
        $ids = [];
        foreach (self::xpath($r['embeds'][0]['html'] . $r['embeds'][1]['html'])->query('//*[@id]') as $element) {
            $ids[] = $element->getAttribute('id');
        }
        self::assertContains('contact-subject', $ids);
        self::assertSame([], array_values(array_unique(array_diff_assoc($ids, array_unique($ids)))), 'no id is used twice');

        $second = self::xpath($r['embeds'][1]['html']);
        $subject = $second->query('//select[@name="subject"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $subject);
        self::assertSame('Subject', preg_replace('/\s*\*$/', '', (string) self::labelFor($r['embeds'][1]['html'], $subject->getAttribute('id'))));
    }

    public function testCollectiveUpdateStartsOnKeepEachCountry(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [
                ['country' => 'Canada'] + self::FAN,
                ['country' => 'Japan', 'listing' => 2] + self::FAN,
            ],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
            ],
        ]);

        self::assertNull($r['error']);
        $form = $r['embeds'][0]['html'];
        self::assertSame('', self::browserValue(self::selectIn($form, 'country')), 'nothing to change unless a fan picks one');
    }

    public function testCollectiveUpdateChangingOnlyTheNameKeepsEachCountry(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [
                ['country' => 'Canada'] + self::FAN,
                ['country' => 'Japan', 'listing' => 2] + self::FAN,
            ],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
                ['do' => 'embed_post', 'embed' => 'collective-update', 'post' => ['name' => 'Renamed Fan']],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame('Renamed Fan', $r['members'][1][0]['name']);
        self::assertSame('Renamed Fan', $r['members'][2][0]['name']);
        self::assertSame('Canada', $r['members'][1][0]['country']);
        self::assertSame('Japan', $r['members'][2][0]['country'], 'the second membership keeps its own country');
    }

    public function testCollectiveUpdateChangesTheCountryAFanPicks(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [
                ['country' => 'Canada'] + self::FAN,
                ['country' => 'Japan', 'listing' => 2] + self::FAN,
            ],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
                ['do' => 'embed_post', 'embed' => 'collective-update', 'post' => ['country' => 'France', 'listing_ids' => ['2']]],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame('Canada', $r['members'][1][0]['country'], 'not picked, not changed');
        self::assertSame('France', $r['members'][2][0]['country']);
    }
}
