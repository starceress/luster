<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\TemplateCheck\EmailCatalog;
use Luster\Tests\Unit\Support\EmailSends;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Every email Luster sends, sent for real from every place that sends it (EmailSends),
 * with every token anything in Luster fills written in it: what the email checker says
 * each email fills (EmailCatalog) is what was filled, and what it says each email
 * always leaves empty was empty. And every token the Emails page offers for an email
 * is one that email fills.
 *
 * Through the real controllers, with mail captured.
 */
final class EmailCheckPlacementTest extends TestCase
{
    use RunsMemberAuthHarness;

    /**
     * Every token a Luster email or page fills that could be mistaken for an email's,
     * written out here (never from EmailCatalog, which is what's being tested).
     */
    private const CANDIDATES = [
        '{fan_name}', '{fan_email}', '{fan_url}', '{fan_country}', '{fan_password}', '{fan_added}', '{fan_id}', '{reset_url}',
        '{listing_title}', '{listing_subject}', '{listing_subject_or_title}', '{listing_type}', '{listing_url}', '{listing_email}',
        '{site_name}', '{site_url}', '{owner_name}', '{owner_email}', '{join_url}', '{update_url}', '{lost_password_url}',
        '{form_url_join}', '{form_url_update}', '{form_url_reset}', '{admin_url}', '{changes}', '{member_count}', '{date}',
        '{aff_name}', '{aff_url}', '{aff_email}', '{aff_message}', '{applicant_name}', '{applicant_email}', '{applicant_url}',
        '{applicant_message}', '{app_name}', '{app_email}', '{app_url}', '{app_message}', '{app_status}', '{kim_name}',
        '{kim_email}', '{kim_url}', '{kim_password}', '{kim_update_url}', '{kim_reset_url}', '{kim_list_url}', '{kim_join_url}',
        '{verify_url}', '{membership_list}', '{name}', '{email}', '{url}', '{added_at}', '{code_url}', '{code_size}',
        '{donor_name}', '{donor_email}', '{donor_url}',
    ];

    /**
     * Tokens an email fills that the Emails page doesn't offer for it, by email: the
     * old form addresses kept for saved emails, and some the page leaves out. Written
     * out so a change on either side shows here.
     */
    private const OLD_ADDRESSES = ['{form_url_join}', '{form_url_update}', '{form_url_reset}'];
    private const NOT_OFFERED = [
        'join'              => self::OLD_ADDRESSES,
        'approve'           => self::OLD_ADDRESSES,
        'update'            => self::OLD_ADDRESSES,
        'remove'            => self::OLD_ADDRESSES,
        'reset'             => self::OLD_ADDRESSES,
        'notify_join'       => self::OLD_ADDRESSES,
        'notify_update'     => self::OLD_ADDRESSES,
        'notify_code'       => ['{site_url}', '{join_url}', '{update_url}', ...self::OLD_ADDRESSES],
        'affiliate_applied' => ['{site_url}'],
        'affiliate_approved' => ['{site_url}'],
        'affiliate_rejected' => ['{site_url}'],
        'code_approved'     => ['{site_url}', '{join_url}', '{update_url}', ...self::OLD_ADDRESSES],
        'notify_kim_update' => ['{listing_type}'],
        'adoption_applied'  => ['{site_url}'],
        'adoption_approved' => ['{site_url}'],
        'adoption_rejected' => ['{site_url}'],
        'kim_signup'        => ['{site_url}'],
        'kim_applied'       => ['{site_url}'],
        'kim_approved'      => ['{site_url}'],
        'kim_update'        => ['{site_url}'],
        'kim_reset'         => ['{listing_subject_or_title}', '{listing_type}', '{site_url}'],
    ];

    /** @var array<string, array{error: ?string, filled: array<string, string>|null}>|null every send's result, worked out once */
    private static ?array $sent = null;

    public function testEveryEmailFillsTheTokensTheCheckerSays(): void
    {
        foreach (self::sends() as $name => $send) {
            $result = $this->sent()[$name];
            self::assertNull($result['error'], $name);
            self::assertNotNull($result['filled'], "{$name}: the email with the tokens wasn't sent");
            $expected = EmailCatalog::tokens($send['type']);
            self::assertNotNull($expected, $name);
            $filled = array_keys($result['filled']);
            sort($filled);
            sort($expected);
            self::assertSame($expected, $filled, $name);
        }
    }

    public function testATokenAnEmailAlwaysLeavesEmptyIsEmpty(): void
    {
        foreach (self::sends() as $name => $send) {
            $filled = (array) $this->sent()[$name]['filled'];
            $always = EmailCatalog::alwaysEmpty($send['type'], $send['scope'] === EmailTemplateRepo::COLLECTIVE_ID);
            foreach ($always as $token) {
                self::assertSame('', trim($filled[$token] ?? 'not filled'), "{$name}: {$token}");
            }
            // And nothing else is empty: every send gives all it can (givingEverything()).
            $empty = array_keys(array_filter($filled, static fn(string $value): bool => trim($value) === ''));
            self::assertSame([], array_values(array_diff($empty, $always)), "{$name}: empty, though the checker doesn't say so");
        }
    }

    public function testEveryEmailIsSentAtEveryScopeItsOfferedAt(): void
    {
        $sent = [];
        foreach (self::sends() as $send) {
            $sent[$send['type'] . ' ' . $send['scope']] = true;
        }
        foreach (EmailTemplateRepo::LISTING_TYPES as $type) {
            self::assertArrayHasKey($type . ' 0', $sent, "{$type} at a listing's scope");
        }
        foreach (EmailTemplateRepo::COLLECTIVE_TYPES as $type) {
            self::assertArrayHasKey($type . ' ' . EmailTemplateRepo::COLLECTIVE_ID, $sent, "{$type} at the collective scope");
        }
        self::assertSame([], array_values(array_diff(EmailTemplateRepo::TYPES, EmailCatalog::types())), 'emails the checker has no entry for');
    }

    public function testEveryTokenTheEmailsPageOffersIsFilled(): void
    {
        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ['do' => 'admin_user'],
                ['do' => 'emails_page', 'query' => ['tab' => 'templates', 'listing' => 'global']],
                ['do' => 'emails_page', 'query' => ['tab' => 'templates', 'listing' => 'collective']],
            ],
        ]);
        self::assertNull($r['error']);

        $offered = [];
        foreach ($r['reads'] as $page) {
            preg_match_all('#data-et-tokens="([a-z_]+)"(.*?)</table>#s', (string) $page, $tables, PREG_SET_ORDER);
            foreach ($tables as [, $type, $table]) {
                preg_match_all('#data-token="(\{[a-z_]+\})"#', $table, $tokens);
                $offered[$type] = array_values(array_unique([...($offered[$type] ?? []), ...$tokens[1]]));
            }
        }
        self::assertSame([], array_values(array_diff(EmailTemplateRepo::TYPES, array_keys($offered))), 'emails the page has no tokens for');

        $notOffered = [];
        foreach ($offered as $type => $tokens) {
            $fills = (array) EmailCatalog::tokens($type);
            self::assertSame([], array_values(array_diff($tokens, $fills)), "{$type}: offered, but never filled");
            $missing = array_values(array_diff($fills, $tokens, EmailCatalog::alwaysEmpty($type, false)));
            if ($missing !== []) {
                $notOffered[$type] = $missing;
            }
        }
        self::assertSame(self::NOT_OFFERED, $notOffered, 'filled, but the Emails page does not offer them');
    }

    /** @return array<string, array{type: string, scope: int, steps: list<array<string, mixed>>}> */
    private static function sends(): array
    {
        return EmailSends::every();
    }

    /**
     * Every send, once for the class: each token's value as the email went out, with
     * the tokens it left as typed left out; null when the email wasn't sent.
     *
     * @return array<string, array{error: ?string, filled: array<string, string>|null}>
     */
    private function sent(): array
    {
        if (self::$sent !== null) {
            return self::$sent;
        }
        // Each token between markers of its own, on a line of its own, so a value with
        // line breaks in it ({changes}) is still read whole and no line gets wrapped.
        $body = "TOKENS-START\n";
        foreach (self::CANDIDATES as $i => $token) {
            $body .= "[[{$i}:{$token}:{$i}]]\n";
        }
        $body .= 'TOKENS-END';

        $scenarios = [];
        foreach (self::sends() as $name => $send) {
            $scenarios[$name] = [
                'layout'        => 'owned',
                'owner_notices' => true,
                'owner_email'   => 'contact@x.test',
                'app_url'       => 'https://fans.test/luster',
                'steps'         => [
                    ['do' => 'admin_user'],
                    ['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => 'https://fans.test/reset.php'],
                    ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test/kim-reset.php'],
                    ['do' => 'template', 'scope' => $send['scope'], 'type' => $send['type'], 'subject' => 'Tokens', 'body' => $body],
                    ...self::givingEverything($send['steps']),
                ],
            ];
        }

        self::$sent = [];
        foreach ($this->runScenarios($scenarios) as $name => $r) {
            // Mail as written, with quoted-printable's soft line breaks and = taken back out.
            $mail = str_replace('=3D', '=', str_replace(["=\r\n", "=\n"], '', (string) $r['mail']));
            if (preg_match('/TOKENS-START(.*?)TOKENS-END/s', $mail, $m) !== 1) {
                self::$sent[$name] = ['error' => $r['error'], 'filled' => null];
                continue;
            }
            $filled = [];
            preg_match_all('/\[\[(\d+):(.*?):\1\]\]/s', $m[1], $all, PREG_SET_ORDER);
            foreach ($all as [, $i, $value]) {
                $token = self::CANDIDATES[(int) $i];
                if ($value !== $token) {
                    $filled[$token] = $value;
                }
            }
            self::$sent[$name] = ['error' => $r['error'], 'filled' => $filled];
        }
        return self::$sent;
    }

    /**
     * The send's steps with everything a fan can give filled in (a website, a message;
     * members and the forms already give a country), so a token still empty is one the
     * email leaves empty whatever was given.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<array<string, mixed>>
     */
    private static function givingEverything(array $steps): array
    {
        $website = 'https://fan.test/';
        $message = 'A message';
        return array_map(static fn(array $step): array => match ($step['do']) {
            'insert_member'                   => ['member' => $step['member'] + ['url' => $website]] + $step,
            'kim_entry'                       => $step + ['url' => $website],
            'join', 'add', 'kim_signup'       => ['post' => ($step['post'] ?? []) + ['url' => $website]] + $step,
            'affiliate', 'affiliate_collective' => ['post' => ($step['post'] ?? []) + ['message' => $message]] + $step,
            'adopt', 'adopt_collective'       => ['post' => ($step['post'] ?? []) + ['url' => $website, 'message' => $message]] + $step,
            default                           => $step,
        }, $steps);
    }
}
