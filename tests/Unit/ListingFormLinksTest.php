<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\ListingFormLinks;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The links under a listing's Join, Update and Password Reset forms: "Already a
 * member? Update your information, Forgot your password?", "Forgot your password?"
 * and "Back to Update". Each one goes to the listing's own page for it, and a host
 * page can send it somewhere else or leave it out. Drawn for real, with Luster's
 * built-in page and with the default saved as the Global Template.
 */
final class ListingFormLinksTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const LISTING_URL = 'https://fans.test/fl_moon/';

    // ------------------------------------------------------------------
    // Where a link goes
    // ------------------------------------------------------------------

    public function testAHostPagesOwnAddressWinsAndABlankOneLeavesTheLinkOut(): void
    {
        self::assertSame('https://mine.test/u.php', ListingFormLinks::url('https://mine.test/u.php', 'upd.php', 'update.php', self::LISTING_URL));
        self::assertSame('', ListingFormLinks::url('', 'upd.php', 'update.php', self::LISTING_URL));
    }

    public function testTheListingsOwnPageComesBeforeTheGlobalOne(): void
    {
        self::assertSame(self::LISTING_URL . 'upd.php', ListingFormLinks::url(null, 'upd.php', 'update.php', self::LISTING_URL));
        self::assertSame(self::LISTING_URL . 'update.php', ListingFormLinks::url(null, '', 'update.php', self::LISTING_URL));
        self::assertSame('https://elsewhere.test/u.php', ListingFormLinks::url(null, 'https://elsewhere.test/u.php', 'update.php', self::LISTING_URL));
    }

    public function testNoPageAnywhereMeansNoLink(): void
    {
        self::assertSame('', ListingFormLinks::url(null, '', '', self::LISTING_URL));
        self::assertSame('', ListingFormLinks::url(null, '  ', ' ', self::LISTING_URL));
    }

    public function testTheConditionsFollowTheLinksThereAre(): void
    {
        self::assertSame(['any_link' => true, 'update_url' => true, 'lost_password_url' => true], ListingFormLinks::joinConditions('u', 'r'));
        self::assertSame(['any_link' => true, 'update_url' => false, 'lost_password_url' => true], ListingFormLinks::joinConditions('', 'r'));
        self::assertSame(['any_link' => false, 'update_url' => false, 'lost_password_url' => false], ListingFormLinks::joinConditions('', ''));
        self::assertSame(['lost_password_url' => false], ListingFormLinks::updateConditions(''));
        self::assertSame(['update_url' => true], ListingFormLinks::resetConditions('u'));
    }

    // ------------------------------------------------------------------
    // The forms, drawn
    // ------------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed>       $vars
     */
    private static function draw(string $embed, array $before = [], array $vars = []): array
    {
        return ['layout' => 'owned', 'members' => [], 'steps' => [
            ...$before,
            ['do' => 'embed', 'embed' => $embed, 'url' => 'https://fans.test/fl_moon/' . $embed . '.php', 'vars' => $vars],
        ]];
    }

    /** @param list<array<string, mixed>> $results */
    private static function html(array $r, string $label): string
    {
        self::assertNull($r['error'], $label);

        return (string) end($r['embeds'])['html'];
    }

    /** The default saved as the Global Template, so the page is drawn from the template. */
    private static function globalDefault(string $key, string $template): array
    {
        return ['do' => 'site_setting', 'key' => $key, 'value' => $template];
    }

    public function testJoinLinksToUpdateAndPasswordReset(): void
    {
        $template = self::globalDefault('listing_default_join_form_template', ListingSettingsRepo::defaultJoinFormTemplate());
        $ownPage  = ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET form_url_update = 'https://elsewhere.test/upd.php' WHERE fanlisting_id = 1"];

        $results = $this->runScenarios([
            'built-in'                 => self::draw('join'),
            'template'                 => self::draw('join', [$template]),
            'built-in, own page'       => self::draw('join', [$ownPage]),
            'template, own page'       => self::draw('join', [$template, $ownPage]),
            'built-in, host addresses' => self::draw('join', [], ['luster_update_url' => 'https://mine.test/u.php', 'luster_lost_password_url' => 'https://mine.test/r.php']),
            'template, both left out'  => self::draw('join', [$template], ['luster_update_url' => '', 'luster_lost_password_url' => '']),
            'built-in, both left out'  => self::draw('join', [], ['luster_update_url' => '', 'luster_lost_password_url' => '']),
            'template, reset only'     => self::draw('join', [$template], ['luster_update_url' => '']),
        ]);

        $update = '<a href="' . self::LISTING_URL . 'update.php">Update your information</a>';
        $reset  = '<a href="' . self::LISTING_URL . 'reset.php">Forgot your password?</a>';
        foreach (['built-in', 'template'] as $label) {
            $html = self::html($results[$label], $label);
            self::assertStringContainsString('<h1 class="fl-heading">Join Form</h1>', $html, $label);
            self::assertStringContainsString('Already a member?', $html, $label);
            self::assertStringContainsString($update, $html, $label);
            self::assertStringContainsString($reset, $html, $label);
            self::assertStringContainsString('&middot; ', $html, $label);
        }
        foreach (['built-in, own page', 'template, own page'] as $label) {
            self::assertStringContainsString('href="https://elsewhere.test/upd.php"', self::html($results[$label], $label), $label);
        }
        $mine = self::html($results['built-in, host addresses'], 'host addresses');
        self::assertStringContainsString('href="https://mine.test/u.php"', $mine);
        self::assertStringContainsString('href="https://mine.test/r.php"', $mine);
        foreach (['template, both left out', 'built-in, both left out'] as $label) {
            $html = self::html($results[$label], $label);
            self::assertStringNotContainsString('Already a member?', $html, $label);
            self::assertStringNotContainsString('{', $html, $label . ': no token or condition left over');
        }
        $resetOnly = self::html($results['template, reset only'], 'reset only');
        self::assertStringContainsString('Already a member?', $resetOnly);
        self::assertStringContainsString($reset, $resetOnly);
        self::assertStringNotContainsString('Update your information', $resetOnly);
        self::assertStringNotContainsString('&middot;', $resetOnly, 'No dot before the only link');
    }

    public function testUpdateLinksToPasswordReset(): void
    {
        $template = self::globalDefault('listing_default_update_form_template', ListingSettingsRepo::defaultUpdateFormTemplate());

        $results = $this->runScenarios([
            'built-in'           => self::draw('update'),
            'template'           => self::draw('update', [$template]),
            'template, left out' => self::draw('update', [$template], ['luster_lost_password_url' => '']),
        ]);

        foreach (['built-in', 'template'] as $label) {
            $html = self::html($results[$label], $label);
            self::assertStringContainsString('<h1 class="fl-heading">Update or Remove Information</h1>', $html, $label);
            self::assertStringContainsString('<p class="fl-form-links"><a href="' . self::LISTING_URL . 'reset.php">Forgot your password?</a></p>', $html, $label);
        }
        $leftOut = self::html($results['template, left out'], 'left out');
        self::assertStringNotContainsString('Forgot your password?', $leftOut);
        self::assertStringNotContainsString('{', $leftOut);
    }

    public function testResetLinksBackToUpdate(): void
    {
        $template = self::globalDefault('listing_default_reset_form_template', ListingSettingsRepo::defaultResetFormTemplate());

        $results = $this->runScenarios([
            'built-in'           => self::draw('reset'),
            'template'           => self::draw('reset', [$template]),
            'built-in, host'     => self::draw('reset', [], ['luster_update_url' => 'https://mine.test/u.php']),
            'template, left out' => self::draw('reset', [$template], ['luster_update_url' => '']),
            'built-in, left out' => self::draw('reset', [], ['luster_update_url' => '']),
        ]);

        foreach (['built-in', 'template'] as $label) {
            $html = self::html($results[$label], $label);
            self::assertStringContainsString('<h1 class="fl-heading">Reset Password</h1>', $html, $label);
            self::assertStringContainsString('<p class="fl-form-links"><a href="' . self::LISTING_URL . 'update.php">&larr; Back to Update</a></p>', $html, $label);
        }
        self::assertStringContainsString('href="https://mine.test/u.php">&larr; Back to Update', self::html($results['built-in, host'], 'host'));
        foreach (['template, left out', 'built-in, left out'] as $label) {
            $html = self::html($results[$label], $label);
            self::assertStringNotContainsString('Back to Update', $html, $label);
            self::assertStringNotContainsString('{', $html, $label);
        }
    }
}
