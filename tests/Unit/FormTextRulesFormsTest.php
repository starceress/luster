<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\FormTextRules;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Blocked words and the link limit on every new-submission form, through the
 * real controllers (member-auth-harness.php, mail captured). A form that goes
 * through sends the owner its notice; one that's turned away sends nothing and
 * tells the fan why.
 */
final class FormTextRulesFormsTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const BLOCKED = ['do' => 'site_setting', 'key' => FormTextRules::BLOCKED_WORDS_KEY, 'value' => "seo\nauroravpn"];

    /**
     * Each form: its step, the box a fan types their name in, and the subject of the
     * owner's notice when it goes through.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function forms(): array
    {
        return [
            'Join'                      => [['do' => 'join', 'email' => 'new@x.test'], 'name', 'New member joined Moon FL'],
            'Contact'                   => [['do' => 'contact'], 'name', '[Moon FL] Contact Form - A question'],
            'Contact, collective'       => [['do' => 'contact_collective', 'listing' => 0], 'name', '[Test Collective] Contact Form - A question'],
            'Affiliate application'     => [['do' => 'affiliate'], 'name', 'New affiliate application for Moon FL'],
            'Affiliate, collective'     => [['do' => 'affiliate_collective', 'listing' => 0], 'name', 'New affiliate application for Test Collective'],
            'Adoption application'      => [['do' => 'adopt'], 'name', 'New adoption application for The Moon FL'],
            'Adoption, collective form' => [['do' => 'adopt_collective'], 'name', 'New adoption application for The Moon FL'],
            'Code donation'             => [['do' => 'codes'], 'submitter_name', 'New code donation for Moon FL'],
            'KIM sign-up'               => [['do' => 'kim_signup'], 'name', 'New KIM List sign-up for The Moon FL'],
        ];
    }

    /** @param list<array<string, mixed>> $steps */
    private static function scenario(array $steps): array
    {
        return [
            'layout'        => 'owned',
            'owner_notices' => true,
            'owner_email'   => 'contact-email@x.test',
            'steps'         => [['do' => 'admin_user'], ...$steps],
        ];
    }

    /** @return list<string> Every subject mailed. */
    private static function subjects(array $r): array
    {
        preg_match_all('/^Subject:\s*(.+(?:\R[ \t].+)*)$/mi', (string) $r['mail'], $m);
        return array_map(static fn(string $s): string => (string) preg_replace('/\R[ \t]+/', ' ', trim($s)), $m[1]);
    }

    /** @return list<string> Every message shown to the fan. */
    private static function flashes(array $r): array
    {
        $all = [];
        foreach ($r['flashes'] as $step) {
            foreach ($step as $value) {
                if (is_string($value)) {
                    $all[] = $value;
                }
            }
        }
        return $all;
    }

    public function testABlockedWordInAnyBoxTurnsEveryFormAway(): void
    {
        $scenarios = [];
        foreach (self::forms() as $label => [$step, $nameBox]) {
            $scenarios[$label] = self::scenario([self::BLOCKED, $step + ['post' => [$nameBox => 'Cheap SEO Tips']]]);
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertContains(FormTextRules::BLOCKED_MESSAGE, self::flashes($r), $label . ': the fan is told');
            self::assertNotContains(self::forms()[$label][2], self::subjects($r), $label . ": the owner hears nothing, so it wasn't taken");
        }
    }

    public function testOnlyTheBoxesAFanTypesInAreChecked(): void
    {
        // The blocked words sit in an unknown box, and in passwords where a form has them.
        $elsewhere = ['made_up_box' => 'seo', 'password' => 'auroravpn-password-1', 'password_confirm' => 'auroravpn-password-1'];
        $scenarios = [];
        foreach (self::forms() as $label => [$step]) {
            $scenarios[$label] = self::scenario([self::BLOCKED, $step + ['post' => $elsewhere]]);
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertNotContains(FormTextRules::BLOCKED_MESSAGE, self::flashes($r), $label);
            self::assertContains(self::forms()[$label][2], self::subjects($r), $label . ': it went through');
        }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> The forms with a message box. */
    public static function messageForms(): array
    {
        $forms = self::forms();
        return [
            'Contact'                   => [$forms['Contact'][0], $forms['Contact'][2]],
            'Contact, collective'       => [$forms['Contact, collective'][0], $forms['Contact, collective'][2]],
            'Affiliate application'     => [$forms['Affiliate application'][0], $forms['Affiliate application'][2]],
            'Affiliate, collective'     => [$forms['Affiliate, collective'][0], $forms['Affiliate, collective'][2]],
            'Adoption application'      => [$forms['Adoption application'][0], $forms['Adoption application'][2]],
            'Adoption, collective form' => [$forms['Adoption, collective form'][0], $forms['Adoption, collective form'][2]],
        ];
    }

    public function testAMessageWithTooManyLinksIsTurnedAway(): void
    {
        $three     = 'See <a href="https://a.test">https://a.test</a>, https://b.test and www.c.test';
        $two       = 'See <a href="https://a.test">https://a.test</a> and https://b.test';
        $scenarios = [];
        foreach (self::messageForms() as $label => [$step]) {
            $scenarios[$label . ', three'] = self::scenario([$step + ['post' => ['message' => $three]]]);
            $scenarios[$label . ', two']   = self::scenario([$step + ['post' => ['message' => $two]]]);
        }
        $results = $this->runScenarios($scenarios);

        foreach (self::messageForms() as $label => [, $subject]) {
            $three = $results[$label . ', three'];
            self::assertNull($three['error'], $label);
            self::assertContains('Please include no more than 2 links.', self::flashes($three), $label . ': three is over the default 2');
            self::assertNotContains($subject, self::subjects($three), $label);

            $two = $results[$label . ', two'];
            self::assertNull($two['error'], $label);
            self::assertContains($subject, self::subjects($two), $label . ': two goes through');
        }
    }

    public function testAnOversizedMessageIsStoppedByTheFormsOwnLengthRuleFirst(): void
    {
        // About 132 KB of links: the form's own length rule turns it away before the
        // links are ever counted.
        $huge      = str_repeat('<a href="https://a.test/x">https://b.test/x</a> ', 2900);
        $scenarios = [];
        foreach (self::messageForms() as $label => [$step]) {
            $scenarios[$label] = self::scenario([$step + ['post' => ['message' => $huge]]]);
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            $shown = self::flashes($r);
            self::assertNull($r['error'], $label);
            self::assertNotEmpty(array_filter($shown, static fn(string $m): bool => str_contains($m, 'message field must not exceed')), $label . ': ' . implode(' | ', $shown));
            self::assertNotContains('Please include no more than 2 links.', $shown, $label . ': the links were never counted');
            self::assertNotContains(self::messageForms()[$label][1], self::subjects($r), $label);
        }
    }

    public function testBoxesNoLengthRuleCoversStillHaveALimit(): void
    {
        $r = $this->runScenarios([
            // Code Submit had no length rule for its boxes; now they match its columns.
            'a long donor name'   => self::scenario([['do' => 'codes', 'post' => ['submitter_name' => str_repeat('n', 151)]]]),
            // Join's send_info box has no length rule of its own.
            'a huge send_info'    => self::scenario([['do' => 'join', 'email' => 'new@x.test', 'post' => ['send_info' => str_repeat('x', FormTextRules::MAX_TEXT_BYTES + 1)]]]),
            'a 150-letter name'   => self::scenario([['do' => 'codes', 'post' => ['submitter_name' => str_repeat('n', 150)]]]),
        ]);

        self::assertContains('Please keep your name to 150 characters, and your email and website address to 255 each.', self::flashes($r['a long donor name']));
        self::assertNotContains('New code donation for Moon FL', self::subjects($r['a long donor name']));
        self::assertContains(FormTextRules::TOO_LONG_MESSAGE, self::flashes($r['a huge send_info']));
        self::assertNotContains('New member joined Moon FL', self::subjects($r['a huge send_info']));
        self::assertContains('New code donation for Moon FL', self::subjects($r['a 150-letter name']), 'Up to the limit still goes through');
    }

    public function testLinksOutsideTheMessageArentCounted(): void
    {
        // Links aren't allowed at all, but a website box can still hold an address.
        $none = ['do' => 'site_setting', 'key' => FormTextRules::LINK_LIMIT_KEY, 'value' => '0'];
        $r    = $this->runOne(self::scenario([$none, ['do' => 'affiliate', 'post' => ['url' => 'https://aff.test/', 'message' => 'Hi!']]]));

        self::assertNull($r['error']);
        self::assertContains('New affiliate application for Moon FL', self::subjects($r));
    }
}
