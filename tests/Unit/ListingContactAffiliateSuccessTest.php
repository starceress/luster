<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\SuccessRenderer;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * A listing's contact form and affiliate application show the listing's Success
 * Message (its contact and affiliate moments), else the Global one, else Luster's
 * sentence, through the real public forms; a request the spam trap caught shows
 * byte for byte what a real one would.
 */
final class ListingContactAffiliateSuccessTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const SUCCESS = 'lstr_flash_success_html:m1';
    private const TRAP    = ['website_confirm' => 'x'];

    /** A message for both moments, using every token they have. */
    private const MESSAGE = '{if_contact_sent}<p>C {sender_name} {sender_email} {listing_title} {listing_url}</p>{/if_contact_sent}'
        . '{if_affiliate_apply_sent}<p>A {aff_name} {aff_url} {if_aff_email}{aff_email}{/if_aff_email}{if_no_aff_email}no email{/if_no_aff_email} {listing_title}</p>{/if_affiliate_apply_sent}';

    /** @return array<string, array<string, mixed>> The three things a fan can send, each with the values it uses. */
    private static function forms(): array
    {
        return [
            'contact'                 => ['do' => 'contact', 'post' => ['name' => '  Usagi  ', 'email' => 'usagi@x.test']],
            'affiliate with email'    => ['do' => 'affiliate', 'post' => ['name' => 'Moonlit Fans', 'url' => 'https://moonlit.test/', 'email' => 'owner@moonlit.test']],
            'affiliate without email' => ['do' => 'affiliate', 'post' => ['name' => 'Moonlit Fans', 'url' => 'https://moonlit.test/', 'email' => '']],
        ];
    }

    /**
     * @param list<array<string, mixed>> $before
     * @return array<string, array<string, mixed>> Each form real and trapped.
     */
    private function sendEach(array $before, string $layout = 'owned'): array
    {
        $scenarios = [];
        foreach (self::forms() as $name => $step) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $trap) {
                $scenarios[$name . ' ' . $how] = [
                    'layout'        => $layout,
                    'owner_notices' => true,
                    'owner_email'   => 'contact-email@x.test',
                    'steps'         => [['do' => 'admin_user'], ...$before, ['post' => $step['post'] + $trap] + $step],
                ];
            }
        }

        return $this->runScenarios($scenarios);
    }

    private static function shown(array $r): ?string
    {
        $last = $r['flashes'][array_key_last($r['flashes'])];
        return $last[self::SUCCESS] ?? null;
    }

    private static function own(string $message): array
    {
        return ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET success_template = '{$message}' WHERE fanlisting_id = 1"];
    }

    /** @param array<string, array<string, mixed>> $results */
    private static function assertTrappedAsReal(array $results, array $expected): void
    {
        foreach ($expected as $name => $message) {
            self::assertNull($results[$name . ' real']['error'], $name . ': ' . (string) $results[$name . ' real']['error']);
            self::assertSame($message, self::shown($results[$name . ' real']), $name . ' real');
            self::assertSame($message, self::shown($results[$name . ' trapped']), $name . ' trapped, byte for byte');
        }
    }

    public function testTheListingsOwnMessageRealOrTrapped(): void
    {
        $r = $this->sendEach([
            ['do' => 'site_setting', 'key' => 'listing_default_success_template', 'value' => '<p>The global one</p>'],
            self::own(self::MESSAGE),
        ]);

        self::assertTrappedAsReal($r, [
            'contact'                 => '<p>C Usagi usagi@x.test Moon FL https://fans.test/fl_moon/</p>',
            'affiliate with email'    => '<p>A Moonlit Fans https://moonlit.test/ owner@moonlit.test Moon FL</p>',
            'affiliate without email' => '<p>A Moonlit Fans https://moonlit.test/ no email Moon FL</p>',
        ]);
    }

    public function testTheGlobalMessageWhenTheListingHasNone(): void
    {
        $r = $this->sendEach([['do' => 'site_setting', 'key' => 'listing_default_success_template', 'value' => self::MESSAGE]], 'enth');

        self::assertTrappedAsReal($r, [
            'contact'                 => '<p>C Usagi usagi@x.test Moon FL https://fans.test/fl_moon/</p>',
            'affiliate with email'    => '<p>A Moonlit Fans https://moonlit.test/ owner@moonlit.test Moon FL</p>',
            'affiliate without email' => '<p>A Moonlit Fans https://moonlit.test/ no email Moon FL</p>',
        ]);
    }

    public function testWithNeitherLustersOwnSentencesAsBefore(): void
    {
        $r = $this->sendEach([]);

        self::assertTrappedAsReal($r, [
            'contact'                 => '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>',
            'affiliate with email'    => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
            'affiliate without email' => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
        ]);
    }

    /** A message that only covers other moments, or an old saved message that nothing reads any more, gives Luster's. */
    public function testOtherMomentsAndTheOldColumnsGiveLustersSentence(): void
    {
        $r = $this->sendEach([
            self::own('{if_joined_pending}<p>Joined!</p>{/if_joined_pending}'),
            // The contact column (Migration 64); the harness's table has only the affiliate one.
            ['do' => 'sql', 'sql' => 'ALTER TABLE lstr_fanlisting_settings ADD COLUMN contact_sent_template TEXT NULL'],
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET contact_sent_template = '<p>Old contact words</p>', affiliate_apply_sent_template = '<p>Old affiliate words</p>' WHERE fanlisting_id = 1"],
        ]);

        self::assertTrappedAsReal($r, [
            'contact'                 => '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>',
            'affiliate with email'    => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
            'affiliate without email' => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
        ]);
    }

    /** "0" is a name; "there" only stands in for a blank one; what's typed stays text. */
    public function testTheSendersNameIsShownAsTyped(): void
    {
        $scenarios = [];
        $names     = ['zero' => '0', 'markup' => '<b>{action}</b> & co'];
        foreach ($names as $label => $name) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $trap) {
                $scenarios[$label . ' ' . $how] = [
                    'layout' => 'owned', 'owner_notices' => true, 'owner_email' => 'contact-email@x.test',
                    'steps'  => [['do' => 'admin_user'], ['do' => 'contact', 'post' => ['name' => $name, 'email' => 'usagi@x.test'] + $trap]],
                ];
            }
        }
        $scenarios['blank trapped'] = [
            'layout' => 'owned', 'owner_notices' => true, 'owner_email' => 'contact-email@x.test',
            'steps'  => [['do' => 'admin_user'], ['do' => 'contact', 'post' => ['name' => '   ', 'email' => 'usagi@x.test'] + self::TRAP]],
        ];
        $r = $this->runScenarios($scenarios);

        $sentence = static fn(string $who): string => '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, ' . $who . '!</p></div>';
        self::assertSame($sentence('0'), self::shown($r['zero real']));
        self::assertSame($sentence('0'), self::shown($r['zero trapped']), 'not "there"');
        self::assertSame($sentence('&lt;b&gt;{action}&lt;/b&gt; &amp; co'), self::shown($r['markup real']));
        self::assertSame(self::shown($r['markup real']), self::shown($r['markup trapped']));
        self::assertSame($sentence('there'), self::shown($r['blank trapped']));
    }
}
