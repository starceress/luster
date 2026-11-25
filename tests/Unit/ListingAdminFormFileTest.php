<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Listing Admin's show-form.php, run from a stand-in host page
 * (RunsCompatBridgePages). Listing Admin's file drew the affiliates list and one
 * form with a Contact/Affiliation reason menu. Luster's draws the list, then the
 * contact form, then the affiliate application form, from Listing Admin's
 * $fWhich, $fClose, $turnCon and $turnAff, and Luster's own "takes affiliate
 * applications" settings. The list itself never draws an apply form
 * ($luster_affiliates_apply_form = 'never'); what that does inside the real
 * affiliates embed is in AffiliatesApplyFormNeverTest.
 *
 * The links for Listing Admin listing 7:
 *   shared 'listing-admin'           → Luster listing 12
 *   'listing-admin:second-site'      → Luster listing 40
 */
final class ListingAdminFormFileTest extends TestCase
{
    use RunsCompatBridgePages;

    private const CLOSED_LINE = '<p class="fl-empty fl-forms-closed">The contact and affiliation forms are currently closed.</p>';

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([[12, 'listing-admin', '7'], [40, 'listing-admin:second-site', '7']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    /** Listing Admin's default, 'both': the list, then the contact form, then the application form. */
    public function testBothIsTheListThenTheContactFormThenTheApplicationForm(): void
    {
        $both = [['affiliates', 12], ['contact', 12], ['affiliate-apply', 12]];

        foreach (['', "\$fWhich = 'both';", "\$fWhich = '';", "\$fWhich = 'lists';", "\$fWhich = 'LIST';", '$fWhich = 1;'] as $which) {
            $out = $this->page(['$fKey = 7;', $which, $this->inc('form')]);

            self::assertSame($both, $this->drawn($out), "with '{$which}'");
            self::assertStringNotContainsString(self::CLOSED_LINE, $out, "with '{$which}'");
            self::assertStringNotContainsString(self::bridgeErrorLine(), $out, "with '{$which}'");
        }

        self::assertSame([['affiliates', 40], ['contact', 40], ['affiliate-apply', 40]], $this->drawn($this->page(['$fKey = 7;', $this->inc('form')], 'second-site')));
    }

    /** The list never draws an apply form of its own, so the application form's messages wait for that form. */
    public function testTheListNeverDrawsAnApplyFormOfItsOwn(): void
    {
        foreach (["\$fWhich = 'both';", "\$fWhich = 'list';", "\$luster_affiliates_apply_form = 'template';"] as $line) {
            $out = $this->page(['$fKey = 7;', $line, $this->inc('form')]);

            self::assertSame('never', $this->seen($out, 'affiliates')['luster_affiliates_apply_form'], "with {$line}");
        }
    }

    public function testListAndFormEachShowTheirOwnPart(): void
    {
        self::assertSame([['affiliates', 12]], $this->drawn($this->page(['$fKey = 7;', "\$fWhich = 'list';", $this->inc('form')])));
        self::assertSame([['contact', 12], ['affiliate-apply', 12]], $this->drawn($this->page(['$fKey = 7;', "\$fWhich = 'form';", $this->inc('form')])));
    }

    /** $fKey = 0 (or no number) is the collective, with Luster's collective contact form. */
    public function testZeroIsTheCollective(): void
    {
        $collective = [['affiliates', 0], ['collective-contact', 0], ['affiliate-apply', 0]];

        self::assertSame($collective, $this->drawn($this->page(['$fKey = 0;', $this->inc('form')])));
        self::assertSame($collective, $this->drawn($this->page([$this->inc('form')])));
        self::assertSame([['collective-contact', 0], ['affiliate-apply', 0]], $this->drawn($this->page(['$fKey = 0;', "\$fWhich = 'form';", $this->inc('form')])));
    }

    public function testAListingThatCantBeFoundIsAnErrorNeverTheCollective(): void
    {
        $out = $this->page(['$fKey = 8;', $this->inc('form'), "echo '[END]';"]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: Listing Admin listing 8 has no link in Luster.');
        self::assertStringContainsString('[END]', $out);
    }

    /** $fClose = 'y': the closed line where the forms were. The list still shows, as in Listing Admin. */
    public function testFCloseShowsTheClosedLineInsteadOfTheForms(): void
    {
        $out = $this->page(['$fKey = 7;', "\$fClose = 'y';", $this->inc('form')]);
        self::assertSame([['affiliates', 12]], $this->drawn($out));
        self::assertSame(1, substr_count($out, self::CLOSED_LINE));
        self::assertLessThan(strpos($out, self::CLOSED_LINE), strpos($out, 'EMBED[affiliates]'), 'After the list');

        $out = $this->page(['$fKey = 0;', "\$fClose = 'y';", "\$fWhich = 'form';", $this->inc('form')]);
        self::assertSame([], $this->drawn($out));
        self::assertSame(self::CLOSED_LINE, trim($out));

        $out = $this->page(['$fKey = 7;', "\$fClose = 'y';", "\$fWhich = 'list';", $this->inc('form')]);
        self::assertSame([['affiliates', 12]], $this->drawn($out));
        self::assertStringNotContainsString(self::CLOSED_LINE, $out, "Only the list: there's no form to close");

        foreach (["\$fClose = 'n';", "\$fClose = '';", "\$fClose = 'Y';", "\$fClose = 'yes';"] as $fClose) {
            $out = $this->page(['$fKey = 7;', $fClose, $this->inc('form')]);
            self::assertSame([['affiliates', 12], ['contact', 12], ['affiliate-apply', 12]], $this->drawn($out), "with {$fClose}");
            self::assertStringNotContainsString(self::CLOSED_LINE, $out, "with {$fClose}");
        }
    }

    /** $turnCon = 0 leaves the contact form out, $turnAff = 0 the application form; '0' and false count too. */
    public function testTurnConAndTurnAffLeaveOneFormOut(): void
    {
        foreach (['0', "'0'", 'false'] as $off) {
            self::assertSame([['affiliates', 12], ['affiliate-apply', 12]], $this->drawn($this->page(['$fKey = 7;', "\$turnCon = {$off};", $this->inc('form')])), "\$turnCon = {$off}");
            self::assertSame([['affiliates', 12], ['contact', 12]], $this->drawn($this->page(['$fKey = 7;', "\$turnAff = {$off};", $this->inc('form')])), "\$turnAff = {$off}");
            self::assertSame([['collective-contact', 0]], $this->drawn($this->page(['$fKey = 0;', "\$fWhich = 'form';", "\$turnAff = {$off};", $this->inc('form')])), "collective, \$turnAff = {$off}");
        }

        // Listing Admin only knew 0 and 1: anything else leaves the form on.
        foreach (['1', "'1'", 'true', "'n'", "'off'", 'null'] as $on) {
            self::assertSame([['affiliates', 12], ['contact', 12], ['affiliate-apply', 12]], $this->drawn($this->page(['$fKey = 7;', "\$turnCon = {$on};", "\$turnAff = {$on};", $this->inc('form')])), "{$on}");
        }
    }

    /** With both switched off there's no form left, and only $fClose shows the closed line. */
    public function testWithBothFormsSwitchedOffOnlyTheListShows(): void
    {
        $out = $this->page(['$fKey = 7;', '$turnCon = 0;', '$turnAff = 0;', $this->inc('form'), "echo '[END]';"]);

        self::assertSame([['affiliates', 12]], $this->drawn($out));
        self::assertStringNotContainsString(self::CLOSED_LINE, $out);
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
    }

    /** $turnAff only lets the bridge ask for the application form: it never opens applications Luster has closed. */
    public function testApplicationsClosedInLusterLeaveTheApplicationFormOut(): void
    {
        $db = $this->database();
        // The harness's own settings table (description and picture) has none of the application columns.
        $db->exec('DROP TABLE lstr_fanlisting_settings');
        $db->exec("CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, affiliate_apply_enabled INTEGER NOT NULL DEFAULT 1,
            form_url_affiliate_apply TEXT NOT NULL DEFAULT '', redirect_url_affiliate_apply TEXT NOT NULL DEFAULT '')");
        $db->exec('INSERT INTO lstr_fanlisting_settings (fanlisting_id, affiliate_apply_enabled) VALUES (12, 0), (40, 1)');

        self::assertSame([['affiliates', 12], ['contact', 12]], $this->drawn($this->page(['$fKey = 7;', '$turnAff = 1;', $this->inc('form')])));
        self::assertSame([['contact', 12]], $this->drawn($this->page(['$fKey = 7;', "\$fWhich = 'form';", $this->inc('form')])));
        self::assertSame([['affiliates', 40], ['contact', 40], ['affiliate-apply', 40]], $this->drawn($this->page(['$fKey = 7;', $this->inc('form')], 'second-site')), 'Another listing still takes them');
        self::assertSame([['affiliates', 0], ['collective-contact', 0], ['affiliate-apply', 0]], $this->drawn($this->page(['$fKey = 0;', $this->inc('form')])), 'So does the collective');

        $db->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('collective_affiliate_apply_enabled', '0')");
        self::assertSame([['affiliates', 0], ['collective-contact', 0]], $this->drawn($this->page(['$fKey = 0;', '$turnAff = 1;', $this->inc('form')])));
        self::assertSame([['affiliates', 40], ['contact', 40], ['affiliate-apply', 40]], $this->drawn($this->page(['$fKey = 7;', $this->inc('form')], 'second-site')), 'The collective setting is only the collective\'s');

        // Closed in Luster and no contact form either: nothing where the forms were.
        $out = $this->page(['$fKey = 7;', "\$fWhich = 'form';", '$turnCon = 0;', $this->inc('form'), "echo '[END]';"]);
        self::assertSame('[END]', trim($out));
    }

    /**
     * Each include starts from the page alone: show-form's 'never' doesn't reach the
     * next affiliates include, and two show-form includes each find their own listing.
     * The page's own options still reach the forms.
     */
    public function testNothingFromOneIncludeReachesTheNext(): void
    {
        $out = $this->page(['$fKey = 7;', "\$fWhich = 'list';", $this->inc('form'), $this->inc('affiliates')]);
        self::assertSame([['affiliates', 12], ['affiliates', 12]], $this->drawn($out));
        preg_match_all('/^EMBED\[affiliates\](\{.*\})$/m', $out, $m);
        self::assertSame('never', json_decode($m[1][0], true)['luster_affiliates_apply_form']);
        self::assertArrayNotHasKey('luster_affiliates_apply_form', json_decode($m[1][1], true), 'show-affiliates draws its apply form as usual');

        // A line break after the closed line, so the next include's stand-in starts a line of its own.
        $out = $this->page([
            '$fKey = 7;', $this->inc('form'),
            '$fKey = 0;', "\$fClose = 'y';", $this->inc('form'), 'echo "\n";',
            '$fKey = 7;', "\$fClose = 'n';", $this->inc('form'),
        ]);
        self::assertSame([
            ['affiliates', 12], ['contact', 12], ['affiliate-apply', 12],
            ['affiliates', 0],
            ['affiliates', 12], ['contact', 12], ['affiliate-apply', 12],
        ], $this->drawn($out));
        self::assertSame(1, substr_count($out, self::CLOSED_LINE));

        $out = $this->page(['$fKey = 7;', "\$luster_redirect_url = '/thanks.php';", "\$luster_contact_action = '/send.php';", '$luster_per_page = 5;', $this->inc('form')]);
        self::assertSame(
            ['luster_contact_action' => '/send.php', 'luster_fanlisting_id' => 12, 'luster_redirect_url' => '/thanks.php', 'luster_return' => true],
            $this->seen($out, 'contact'),
        );
        self::assertSame(['luster_fanlisting_id' => 12, 'luster_redirect_url' => '/thanks.php', 'luster_return' => true], $this->seen($out, 'affiliate-apply'));
        self::assertSame(
            ['luster_affiliates_apply_form' => 'never', 'luster_fanlisting_id' => 12, 'luster_per_page' => 5, 'luster_return' => true],
            $this->seen($out, 'affiliates'),
        );
    }

    /** A listing picked by hand wins, as everywhere. */
    public function testAListingPickedByHandBeatsFKey(): void
    {
        self::assertSame([['affiliates', 30], ['contact', 30], ['affiliate-apply', 30]], $this->drawn($this->page(['$fKey = 7;', '$luster_listing_id = 30;', $this->inc('form')])));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return $this->bridgeInclude('listing-admin', $file);
    }

    /** @param list<string> $lines PHP statements, in order. */
    private function page(array $lines, ?string $laSource = null): string
    {
        return $this->bridgePage($lines, $laSource !== null ? ['LUSTER_LA_SOURCE' => $laSource] : []);
    }

    private function database(): PDO
    {
        $db = new PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $db;
    }
}
