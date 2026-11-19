<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Disable on the Add-ons page switches an add-on off on the owner's site too. Its
 * snippets print nothing and give back nothing, and a form sent to one (or straight
 * to its controller) saves nothing, emails nothing and uses nothing up. Nothing is
 * deleted, so switching it back on brings everything back.
 *
 * Runs the real snippets and controllers through member-auth-harness.php. A form is
 * opened while the add-on is on (its token, entry and question are real), then the
 * add-on is switched off and the form sent. The same send with the add-on left on
 * is the control: it goes through, so the switched-off case can't pass just because
 * the form was broken anyway. A snippet answers a form it handles with a redirect
 * and exit(), which ends the harness run, so those scenarios run on their own and
 * come back marked "exited" (the redirect itself is checked over HTTP, in the
 * real-database check, since PHP's command line doesn't show the Location header).
 */
final class AddonSwitchedOffTest extends TestCase
{
    use RunsMemberAuthHarness;

    /** What a fan types into the collective adoption form; the rest comes from the form drawn. */
    private const ADOPTER = ['listing_id' => '1', 'name' => 'Adopter', 'email' => 'adopter@x.test', 'url' => '', 'message' => 'Pick me', 'captcha_answer' => '7'];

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

    // -------------------------------------------------------------------------
    // Adoption
    // -------------------------------------------------------------------------

    public function testTheAdoptionSnippetShowsNothingWhileSwitchedOff(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'addon_off', 'key' => 'Adoption'],
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'embed', 'embed' => 'adopt', 'echo' => true],
        ]));

        self::assertNull($r['error']);
        self::assertSame('', $r['embeds'][0]['html'], 'Given back to a page that uses $luster_return');
        self::assertSame('', $r['embeds'][1]['printed'], 'Printed on a page that lets it echo');
    }

    public function testSwitchingAdoptionBackOnBringsTheFormBack(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'addon_off', 'key' => 'Adoption'],
            ['do' => 'addon_on', 'key' => 'Adoption'],
            ['do' => 'embed', 'embed' => 'adopt', 'echo' => true],
        ]));

        self::assertNull($r['error']);
        self::assertStringContainsString('<form', $r['embeds'][0]['html'], 'On: the form shows');
        self::assertStringContainsString('<form', $r['embeds'][1]['printed'], 'Back on: the form shows again');
    }

    public function testAnAdoptionFormOpenedBeforeSwitchingOffSavesNothing(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'addon_off', 'key' => 'Adoption'],
            ['do' => 'embed_post', 'embed' => 'adopt', 'post' => self::ADOPTER],
        ]));

        self::assertNull($r['error']);
        self::assertFalse($r['exited'], 'The snippet stops before it handles the form, so nothing redirects');
        self::assertSame('', $r['embeds'][1]['html'], 'and it gives back nothing');
        self::assertSame([], $r['adoptions']);
        self::assertSame('', $r['mail']);
        self::assertSame(1, $r['form_entries'], 'The form and its question are still unused');
        self::assertSame(0, $r['rate_limits'], 'and nothing counted against the visitor');
    }

    public function testTheSameAdoptionFormGoesThroughWhileSwitchedOn(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'embed_post', 'embed' => 'adopt', 'post' => self::ADOPTER],
        ]));

        self::assertNull($r['error']);
        self::assertTrue($r['exited'], 'Handled, and redirected back to the page');
        self::assertSame(['Adopter'], array_column($r['adoptions'], 'name'));
        self::assertStringContainsString('New adoption application for The Moon FL', $r['mail']);
        self::assertSame(0, $r['form_entries'], 'The form was used up');
    }

    /** @return array<string, array{0: bool, 1: int}> */
    public static function adoptionSwitch(): array
    {
        return [
            'switched off' => [false, 0],
            'switched on'  => [true, 2],
        ];
    }

    /** @dataProvider adoptionSwitch */
    public function testTheAdoptionControllerOnlyTakesApplicationsWhileSwitchedOn(bool $on, int $saved): void
    {
        $r = $this->runOne(self::scenario([
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Adoption']]),
            ['do' => 'adopt', 'listing' => 1, 'email' => 'one@x.test'],
            ['do' => 'adopt_collective', 'listing' => 1, 'email' => 'two@x.test'],
        ]));

        self::assertNull($r['error']);
        self::assertCount($saved, $r['adoptions']);
        if ($on) {
            self::assertSame(0, $r['form_entries'], 'On: both forms were used up');
            return;
        }
        self::assertSame('', $r['mail']);
        self::assertSame(2, $r['form_entries'], 'Off: neither form was used up');
        self::assertSame(0, $r['rate_limits']);
    }
}
