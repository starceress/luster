<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Collective Update and KIM Update sent back with an error (here, passwords that
 * don't match) used to come back blank with every membership or entry ticked again,
 * so trying again changed the ones the fan had left out on purpose. Now the typed
 * name, email and URL, the picked country and the picked memberships/entries come
 * back; passwords and "delete" ticks never do. A membership that's gone isn't ticked.
 *
 * Also: KIM Update's checkboxes have names a screen reader can say.
 */
final class PublicFormRetryTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN  = ['email' => 'a@x.test', 'password' => 'a-password-1', 'listing' => 1];
    private const SUN  = ['email' => 'a@x.test', 'password' => 'a-password-1', 'listing' => 2];
    private const GOOD = 'a-new-password-2';

    private static function xpath(string $html): DOMXPath
    {
        $doc      = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    /** @return list<string> the values of the ticked boxes called $name */
    private static function ticked(string $html, string $name): array
    {
        $values = [];
        foreach (self::xpath($html)->query('//input[@name="' . $name . '"][@checked]') as $box) {
            $values[] = $box->getAttribute('value');
        }

        return $values;
    }

    private static function valueOf(string $html, string $name): string
    {
        $input = self::xpath($html)->query('//input[@name="' . $name . '"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $input, "no input {$name}");

        return $input->getAttribute('value');
    }

    private static function chosenCountry(string $html): string
    {
        $chosen = self::xpath($html)->query('//select[@name="country"]/option[@selected]');

        return $chosen->length > 0 ? (string) $chosen->item($chosen->length - 1)?->getAttribute('value') : '';
    }

    // --- Collective Update

    /** @return array<string, string> */
    private static function collectiveRetry(array $extra = []): array
    {
        return $extra + [
            'listing_ids'          => ['2'],
            'name'                 => 'Retry Name',
            'url'                  => 'https://retry.test/',
            'country'              => 'France',
            'new_password'         => self::GOOD,
            'new_password_confirm' => 'something-else-3',
        ];
    }

    public function testCollectiveUpdateKeepsWhatWasTypedAndPicked(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [['country' => 'Canada'] + self::FAN, ['country' => 'Japan'] + self::SUN],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'collective', 'post' => self::collectiveRetry(), 'keep_flashes' => true],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
            ],
        ]);

        self::assertNull($r['error']);
        $form = $r['embeds'][0]['html'];
        self::assertStringContainsString('do not match', $form, 'the error is shown');
        self::assertSame(['2'], self::ticked($form, 'listing_ids[]'), 'only the listing picked before');
        self::assertSame('Retry Name', self::valueOf($form, 'name'));
        self::assertSame('https://retry.test/', self::valueOf($form, 'url'));
        self::assertSame('France', self::chosenCountry($form));
        self::assertSame('', self::valueOf($form, 'new_password'), 'passwords never come back');
        self::assertSame([], self::ticked($form, 'delete_membership'));
    }

    public function testCollectiveUpdateRetryChangesOnlyThePickedMembership(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [['country' => 'Canada', 'name' => 'Moon Fan'] + self::FAN, ['country' => 'Japan', 'name' => 'Sun Fan'] + self::SUN],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'collective', 'post' => self::collectiveRetry()],
                ['do' => 'collective', 'post' => self::collectiveRetry(['new_password_confirm' => self::GOOD])],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame('Moon Fan', $r['members'][1][0]['name'], 'left out on purpose');
        self::assertSame('Canada', $r['members'][1][0]['country']);
        self::assertSame('Retry Name', $r['members'][2][0]['name']);
        self::assertSame('France', $r['members'][2][0]['country']);
    }

    public function testCollectiveUpdateDoesntTickAMembershipThatsGone(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [self::FAN, self::SUN],
            'steps'   => [
                ['do' => 'collective_token'],
                // Picked: listing 2 and a listing this fan isn't in.
                ['do' => 'collective', 'post' => self::collectiveRetry(['listing_ids' => ['2', '99']]), 'keep_flashes' => true],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame(['2'], self::ticked($r['embeds'][0]['html'], 'listing_ids[]'));
    }

    public function testCollectiveUpdateWithNothingKeptTicksEveryMembership(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [self::FAN, self::SUN],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame(['1', '2'], self::ticked($r['embeds'][0]['html'], 'listing_ids[]'));
        self::assertSame('', self::valueOf($r['embeds'][0]['html'], 'name'));
    }

    // --- KIM Update

    /** @return list<array<string, mixed>> */
    private static function kimEntries(): array
    {
        return [
            ['do' => 'kim_entry', 'as' => 'moon', 'listing' => 1, 'name' => 'Moon Fan', 'password' => 'kim-password-1'],
            ['do' => 'kim_entry', 'as' => 'sun', 'listing' => 2, 'name' => 'Sun Fan', 'password' => 'kim-password-1'],
            ['do' => 'kim_sign_in', 'password' => 'kim-password-1'],
        ];
    }

    private const KIM_RETRY = ['new_name' => 'Retry Name', 'new_url' => 'https://retry.test/', 'new_password' => self::GOOD, 'new_password_confirm' => 'something-else-3'];

    public function testKimUpdateKeepsWhatWasTypedAndPicked(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ...self::kimEntries(),
                ['do' => 'kim_save', 'entries' => ['sun'], 'post' => self::KIM_RETRY, 'keep_flashes' => true],
                ['do' => 'embed', 'embed' => 'kim-update', 'url' => 'https://fans.test/kim-update.php'],
            ],
        ]);

        self::assertNull($r['error']);
        $form  = $r['embeds'][0]['html'];
        $sunId = (string) $r['kim']['sun']['id'];
        self::assertStringContainsString('do not match', $form);
        self::assertSame([$sunId], self::ticked($form, 'entry_ids[]'), 'only the entry picked before');
        self::assertSame('Retry Name', self::valueOf($form, 'new_name'));
        self::assertSame('https://retry.test/', self::valueOf($form, 'new_url'));
        self::assertSame('', self::valueOf($form, 'new_password'));
        self::assertSame([], self::ticked($form, 'remove_ids[]'));
    }

    public function testKimUpdateRetryChangesOnlyThePickedEntryAndThenForgetsIt(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ...self::kimEntries(),
                // Refused for its URL (no new password here: a new password signs the
                // fan out of KIM Update, and this checks the form drawn after saving).
                ['do' => 'kim_save', 'entries' => ['sun'], 'post' => ['new_name' => 'Retry Name', 'new_url' => 'not a web address'], 'keep_flashes' => true],
                ['do' => 'kim_save', 'entries' => ['sun'], 'post' => ['new_name' => 'Retry Name', 'new_url' => 'https://retry.test/'], 'keep_flashes' => true],
                ['do' => 'embed', 'embed' => 'kim-update', 'url' => 'https://fans.test/kim-update.php'],
                ['do' => 'embed', 'embed' => 'kim-update', 'url' => 'https://fans.test/kim-update.php'],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame('Moon Fan', $r['kim']['moon']['name']);
        self::assertSame('Retry Name', $r['kim']['sun']['name']);
        self::assertSame('https://retry.test/', $r['kim']['sun']['url']);

        // Saved: the thank-you message, then the form starts fresh on the next visit.
        self::assertStringContainsString('fl-success', $r['embeds'][0]['html']);
        $form = $r['embeds'][1]['html'];
        self::assertCount(2, self::ticked($form, 'entry_ids[]'));
        self::assertSame('', self::valueOf($form, 'new_name'));
    }

    public function testKimUpdateRetryNeverUpdatesAnEntryThatWasMarkedForRemoval(): void
    {
        // Moon ticked for an update AND for removal, Sun for an update. The removal tick
        // comes back blank, so Moon mustn't come back ticked for an update either, or
        // sending the form again renames the entry the fan meant to remove.
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ...self::kimEntries(),
                ['do' => 'kim_save', 'entries' => ['moon', 'sun'], 'removes' => ['moon'], 'post' => self::KIM_RETRY, 'keep_flashes' => true],
                ['do' => 'embed', 'embed' => 'kim-update', 'url' => 'https://fans.test/kim-update.php'],
                ['do' => 'embed_post', 'embed' => 'kim-update', 'post' => ['new_password' => self::GOOD, 'new_password_confirm' => self::GOOD]],
            ],
        ]);

        $form = $r['embeds'][0]['html'];
        self::assertSame([(string) $r['kim']['sun']['id']], self::ticked($form, 'entry_ids[]'), 'only the entry that was being updated');
        self::assertSame([], self::ticked($form, 'remove_ids[]'));

        // Sent again as drawn: Sun changes, Moon is left as it was.
        self::assertSame('Retry Name', $r['kim']['sun']['name']);
        self::assertSame('Moon Fan', $r['kim']['moon']['name']);
    }

    public function testKimUpdateCheckboxesSayWhatTheyDoAndToWhich(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ...self::kimEntries(),
                ['do' => 'embed', 'embed' => 'kim-update', 'url' => 'https://fans.test/kim-update.php'],
            ],
        ]);

        self::assertNull($r['error']);
        $x     = self::xpath($r['embeds'][0]['html']);
        $names = [];
        foreach ($x->query('//input[@type="checkbox"][@name="entry_ids[]" or @name="remove_ids[]"]') as $box) {
            $names[] = $box->getAttribute('aria-label');
        }
        self::assertCount(4, $names);
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^(Update|Remove) \S/', $name);
        }
        self::assertCount(4, array_unique($names), 'each says which entry');
        self::assertSame('Update', trim((string) $x->query('//table//thead//th[1]')->item(0)?->textContent));
    }
}
