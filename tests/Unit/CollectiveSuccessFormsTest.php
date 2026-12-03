<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\FormGuard;
use Luster\Support\SuccessRenderer;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Thank-you messages, unit T2b: every one of the collective's own forms (contact,
 * affiliate application, code donation, the Adoption add-on's form, and the KIM List's
 * sign-up, signed-in save and password reset) shows the Collective Success Message,
 * else Luster's sentence, through the real public forms. A request the spam trap caught,
 * and a KIM reset request for an unknown or rate-limited address, shows byte for byte
 * what a real one would. A listing's Success Message never shows on a collective form,
 * and the Collective one never on a listing's.
 */
final class CollectiveSuccessFormsTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const TRAP = [FormGuard::OLD_TRAP => 'https://spam.example/'];

    /** A message for every collective moment, using every token they have. */
    private const MESSAGE = '{if_contact_sent}<p>C {sender_name} {sender_email}</p>{/if_contact_sent}'
        . '{if_affiliate_apply_sent}<p>A {aff_name} {aff_url} {if_aff_email}{aff_email}{/if_aff_email}{if_no_aff_email}no email{/if_no_aff_email}</p>{/if_affiliate_apply_sent}'
        . '{if_code_submitted}<p>Code thanks</p>{/if_code_submitted}'
        . '{if_adopt_submitted}<p>Adopt {listing_title} {listing_url}</p>{/if_adopt_submitted}'
        . '{if_kim_signed_up}<p>KIM hi {fan_name}</p>{/if_kim_signed_up}'
        . '{if_kim_updated}<p>KIM saved</p>{/if_kim_updated}'
        . '{if_kim_email_changed}<p>KIM new address</p>{/if_kim_email_changed}'
        . '{if_kim_removed}<p>KIM gone</p>{/if_kim_removed}'
        . '{if_kim_reset_sent}<p>KIM link sent</p>{/if_kim_reset_sent}'
        . '{if_kim_reset_done}<p>KIM password set</p>{/if_kim_reset_done}';

    /** A listing message with no conditions: it would show for every moment it were asked about. */
    private const LISTING = '<p>Listing words for {action}</p>';

    private const SIGNED_IN = [
        ['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'],
        ['do' => 'kim_sign_in', 'password' => 'same-password-1'],
    ];

    /**
     * Each collective form: the steps that end with it, its flash, what MESSAGE draws for
     * it, and Luster's own sentence.
     *
     * @return array<string, array{steps: list<array<string, mixed>>, flash: string, own: string, builtIn: string}>
     */
    private static function forms(): array
    {
        $kimSave = static fn(array $save): array => [...self::SIGNED_IN, $save + ['do' => 'kim_save']];

        return [
            'contact' => [
                'steps'   => [['do' => 'contact_collective', 'post' => ['name' => '  Usagi  ', 'email' => 'usagi@x.test']]],
                'flash'   => 'm1',
                'own'     => '<p>C Usagi usagi@x.test</p>',
                'builtIn' => '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>',
            ],
            'affiliate with email' => [
                'steps'   => [['do' => 'affiliate_collective', 'post' => ['name' => 'Moonlit Fans', 'url' => 'https://moonlit.test/', 'email' => 'owner@moonlit.test']]],
                'flash'   => 'm1',
                'own'     => '<p>A Moonlit Fans https://moonlit.test/ owner@moonlit.test</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
            ],
            'affiliate without email' => [
                'steps'   => [['do' => 'affiliate_collective', 'post' => ['name' => 'Moonlit Fans', 'url' => 'https://moonlit.test/', 'email' => '']]],
                'flash'   => 'm1',
                'own'     => '<p>A Moonlit Fans https://moonlit.test/ no email</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
            ],
            'code' => [
                'steps'   => [['do' => 'codes', 'listing' => 0]],
                'flash'   => 'm1',
                'own'     => '<p>Code thanks</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('code-submitted'),
            ],
            'adoption' => [
                'steps'   => [['do' => 'adopt_collective']],
                'flash'   => 'adopt_collective',
                'own'     => '<p>Adopt Moon FL https://fans.test/fl_moon/</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('adopt-submitted'),
            ],
            'kim sign-up' => [
                'steps'   => [['do' => 'kim_signup', 'post' => ['name' => '  Chibiusa  ']]],
                'flash'   => 'kim_signup',
                'own'     => '<p>KIM hi Chibiusa</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('kim-signed-up'),
            ],
            'kim save' => [
                'steps'   => $kimSave(['entries' => ['one'], 'post' => ['new_name' => 'Renamed']]),
                'flash'   => 'kim_update',
                'own'     => '<p>KIM saved</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('kim-updated'),
            ],
            'kim new address' => [
                'steps'   => $kimSave(['entries' => ['one'], 'post' => ['new_email' => 'new@x.test']]),
                'flash'   => 'kim_update',
                'own'     => '<p>KIM new address</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('kim-email-changed'),
            ],
            'kim everything removed' => [
                'steps'   => $kimSave(['removes' => ['one']]),
                'flash'   => 'kim_update',
                'own'     => '<p>KIM gone</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('kim-removed'),
            ],
            'kim reset link, address found' => [
                'steps'   => [['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'], ['do' => 'kim_reset_request']],
                'flash'   => 'kim_reset',
                'own'     => '<p>KIM link sent</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('kim-reset-sent'),
            ],
            'kim reset link, address unknown' => [
                'steps'   => [['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'], ['do' => 'kim_reset_request', 'email' => 'nobody@x.test']],
                'flash'   => 'kim_reset',
                'own'     => '<p>KIM link sent</p>',
                'builtIn' => SuccessRenderer::defaultTemplate('kim-reset-sent'),
            ],
        ];
    }

    /**
     * Each form real and trapped, after $before.
     *
     * @param list<array<string, mixed>> $before
     * @return array<string, array<string, mixed>>
     */
    private function sendEach(array $before): array
    {
        $scenarios = [];
        foreach (self::forms() as $name => $form) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $trap) {
                $steps   = $form['steps'];
                $last    = array_pop($steps);
                $steps[] = ['post' => ($last['post'] ?? []) + $trap] + $last;
                $scenarios[$name . ' ' . $how] = [
                    'layout'        => 'owned',
                    'owner_notices' => true,
                    'steps'         => [['do' => 'admin_user'], ...$before, ...$steps],
                ];
            }
        }

        return $this->runScenarios($scenarios);
    }

    /** @param array<string, mixed> $r */
    private static function shown(array $r, string $flash): ?string
    {
        $last = $r['flashes'][array_key_last($r['flashes'])];

        return $last['lstr_flash_success_html:' . $flash] ?? null;
    }

    /**
     * @param array<string, array<string, mixed>> $results
     * @param 'own'|'builtIn'                      $which
     */
    private static function assertEachShows(array $results, string $which): void
    {
        foreach (self::forms() as $name => $form) {
            $real    = $results[$name . ' real'];
            $trapped = $results[$name . ' trapped'];
            self::assertNull($real['error'], $name . ': ' . (string) $real['error']);
            self::assertNull($trapped['error'], $name . ' trapped: ' . (string) $trapped['error']);
            self::assertSame($form[$which], self::shown($real, $form['flash']), $name . ' real');
            self::assertSame($form[$which], self::shown($trapped, $form['flash']), $name . ' trapped, byte for byte');
        }
    }

    /** Every listing, and Global Templates, has a message too: none of it shows. */
    private static function listingMessages(): array
    {
        return [
            ['do' => 'site_setting', 'key' => 'listing_default_success_template', 'value' => self::LISTING],
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET success_template = '" . self::LISTING . "'"],
        ];
    }

    public function testEveryCollectiveFormShowsTheCollectiveMessageRealOrTrapped(): void
    {
        $results = $this->sendEach([
            ...self::listingMessages(),
            ['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => self::MESSAGE],
        ]);

        self::assertEachShows($results, 'own');
        self::assertNotSame('', $results['kim reset link, address found real']['mail'], 'the found address got its link');
        self::assertSame('', $results['kim reset link, address unknown real']['mail']);
    }

    public function testWithoutOneLustersOwnSentencesAsBefore(): void
    {
        self::assertEachShows($this->sendEach(self::listingMessages()), 'builtIn');
    }

    /**
     * A message that only covers other moments gives Luster's sentence; so do the two
     * old collective messages (contact and affiliate), which nothing reads any more.
     */
    public function testOtherMomentsAndTheOldMessagesGiveLustersSentence(): void
    {
        self::assertEachShows($this->sendEach([
            ['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => '{if_joined_pending}<p>A listing moment</p>{/if_joined_pending}'],
            ['do' => 'site_setting', 'key' => 'collective_contact_sent_template', 'value' => '<p>Old contact words</p>'],
            ['do' => 'site_setting', 'key' => 'collective_affiliate_apply_sent_template', 'value' => '<p>Old affiliate words</p>'],
        ]), 'builtIn');
    }

    public function testABlankMessageIsLustersOwn(): void
    {
        self::assertEachShows($this->sendEach([
            ['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => "  \r\n "],
        ]), 'builtIn');
    }

    /** A reset request from an address that asked too often says what every other request says, and sends nothing. */
    public function testARateLimitedResetRequestSaysTheSame(): void
    {
        $blocked = ['do' => 'sql', 'sql' => "INSERT INTO lstr_rate_limits (identifier, action, attempts, blocked_until) VALUES ('127.0.0.1', 'kim_reset', 5, '2100-01-01 00:00:00')"];
        $steps   = static fn(array $before): array => ['layout' => 'owned', 'steps' => [
            ['do' => 'admin_user'],
            ...$before,
            ['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'],
            ['do' => 'kim_reset_request'],
        ]];
        $results = $this->runScenarios([
            'own'      => $steps([['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => self::MESSAGE], $blocked]),
            'built-in' => $steps([$blocked]),
        ]);

        self::assertSame('<p>KIM link sent</p>', self::shown($results['own'], 'kim_reset'));
        self::assertSame(SuccessRenderer::defaultTemplate('kim-reset-sent'), self::shown($results['built-in'], 'kim_reset'));
        self::assertSame('', $results['own']['mail'] . $results['built-in']['mail'], 'no link sent');
    }

    public function testSettingANewKimPasswordShowsItsMoment(): void
    {
        $steps   = static fn(array $before): array => ['layout' => 'owned', 'steps' => [
            ['do' => 'admin_user'],
            ...$before,
            ['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'],
            ['do' => 'kim_reset_token', 'entry' => 'one'],
            ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-2'],
        ]];
        $results = $this->runScenarios([
            'own'      => $steps([['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => self::MESSAGE]]),
            'built-in' => $steps([]),
        ]);

        self::assertNull($results['own']['error']);
        self::assertSame('<p>KIM password set</p>', self::shown($results['own'], 'kim_reset'));
        self::assertSame(SuccessRenderer::defaultTemplate('kim-reset-done'), self::shown($results['built-in'], 'kim_reset'));
    }

    /** A listing's own forms keep the listing's message, or Luster's: never the Collective one. */
    public function testAListingsFormsNeverShowTheCollectiveMessage(): void
    {
        $forms = [
            'contact'   => [['do' => 'contact', 'post' => ['name' => 'Usagi', 'email' => 'usagi@x.test']], '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>'],
            'affiliate' => [['do' => 'affiliate'], SuccessRenderer::defaultTemplate('affiliate-apply-sent')],
            'code'      => [['do' => 'codes'], SuccessRenderer::defaultTemplate('code-submitted')],
            'adoption'  => [['do' => 'adopt'], SuccessRenderer::defaultTemplate('adopt-submitted')],
        ];
        $scenarios = [];
        foreach ($forms as $name => [$step]) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $trap) {
                $scenarios[$name . ' ' . $how] = ['layout' => 'owned', 'owner_notices' => true, 'steps' => [
                    ['do' => 'admin_user'],
                    ['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => self::MESSAGE . '<p>Collective words</p>'],
                    ['post' => ($step['post'] ?? []) + $trap] + $step,
                ]];
            }
        }
        $results = $this->runScenarios($scenarios);

        foreach ($forms as $name => [, $builtIn]) {
            foreach (['real', 'trapped'] as $how) {
                self::assertNull($results[$name . ' ' . $how]['error'], $name . ' ' . $how . ': ' . (string) $results[$name . ' ' . $how]['error']);
                self::assertSame($builtIn, self::shown($results[$name . ' ' . $how], 'm1'), $name . ' ' . $how);
            }
        }
    }

    /** What a fan typed stays text, the same real or trapped. */
    public function testWhatAFanTypedIsShownAsText(): void
    {
        $typed     = '<b>{action}</b> & co';
        $scenarios = [];
        foreach (['real' => [], 'trapped' => self::TRAP] as $how => $trap) {
            $scenarios['contact ' . $how] = ['layout' => 'owned', 'owner_notices' => true, 'steps' => [
                ['do' => 'admin_user'],
                ['do' => 'contact_collective', 'post' => ['name' => $typed, 'email' => 'usagi@x.test'] + $trap],
            ]];
            $scenarios['kim ' . $how] = ['layout' => 'owned', 'steps' => [
                ['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => self::MESSAGE],
                ['do' => 'kim_signup', 'post' => ['name' => $typed] + $trap],
            ]];
        }
        $results = $this->runScenarios($scenarios);

        $escaped = '&lt;b&gt;{action}&lt;/b&gt; &amp; co';
        self::assertSame('<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, ' . $escaped . '!</p></div>', self::shown($results['contact real'], 'm1'));
        self::assertSame(self::shown($results['contact real'], 'm1'), self::shown($results['contact trapped'], 'm1'));
        self::assertSame('<p>KIM hi ' . $escaped . '</p>', self::shown($results['kim real'], 'kim_signup'));
        self::assertSame(self::shown($results['kim real'], 'kim_signup'), self::shown($results['kim trapped'], 'kim_signup'));
    }
}
