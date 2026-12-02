<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The join form brings its own rules gate (Join Rules plan, J6, Star's S3 = A). While a
 * listing's rules ask fans to agree and this fan hasn't, join.php draws the gate in place
 * of its form; the gate posts back to the same page, join.php records the agreement
 * there (before its "not my form" return), and the form shows. A page with both the
 * gate (rules-gate.php) and the form gets one gate a listing, whichever comes first,
 * in echo and return modes; a second listing on the page gets its own.
 *
 * Each harness step is a new page unless it says "same_page". Where a redirect goes
 * isn't visible here (PHP's command line keeps no headers): the real-database
 * JoinFormGateCheck follows them over HTTP.
 */
final class JoinFormRulesGateTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const MESSAGE = 'Please read and agree to the rules first, then send the form again.';

    /** Listing 1's own rules, which ask fans to agree. */
    private const OWN = ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')"];

    private const JOIN = ['do' => 'embed', 'embed' => 'join'];
    private const GATE = ['do' => 'embed', 'embed' => 'rules-gate'];

    /**
     * Listing 1 (and 2) with an lstr_rules table (Migration 119's shape), the switch on
     * $mode ("Choose per listing" unless said), global rules with text, and the given steps.
     *
     * @param list<array<string, mixed>> $steps
     */
    private static function scenario(array $steps, string $layout = 'owned', string $mode = 'per_listing'): array
    {
        return [
            'layout' => $layout,
            'steps'  => [
                ['do' => 'admin_user'],
                ['do' => 'sql', 'sql' => "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                    enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                    gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                    version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
                ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => 'Be kind to the sun.'],
                ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => $mode],
                ...$steps,
            ],
        ];
    }

    /** @param array{html: string, printed: string} $drawn */
    private static function drawn(array $drawn): string
    {
        return $drawn['html'] . $drawn['printed'];
    }

    public function testTheJoinFormShowsTheRulesFirstWhileTheyAskFansToAgree(): void
    {
        $r = $this->runScenarios([
            'asks'             => self::scenario([self::OWN, self::JOIN]),
            'asks, enth'       => self::scenario([self::OWN, self::JOIN], 'enth'),
            'asks, printed'    => self::scenario([self::OWN, self::JOIN + ['echo' => true]]),
            'asks, global'     => self::scenario([self::JOIN], 'owned', 'every_listing'),
            'absolute override' => self::scenario([self::OWN, self::JOIN + ['vars' => ['luster_redirect_url' => 'https://fans.test/thanks.php']]]),
            'relative override' => self::scenario([self::OWN, self::JOIN + ['vars' => ['luster_redirect_url' => 'thanks.php']]]),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            $html = self::drawn($result['embeds'][0]);
            self::assertStringContainsString('fl-embed--rules-gate', $html, "{$label}: the gate");
            self::assertStringContainsString('value="rules_gate:1"', $html, "{$label}: with the gate's own marker");
            self::assertStringNotContainsString('value="join:1"', $html, "{$label}: and no join form");
            self::assertStringContainsString('action="/join"', $html, "{$label}: it posts back to this page");
            self::assertStringContainsString('name="return_to" value="/join"', $html, "{$label}: and comes back to it, whatever the join's override says");
            self::assertStringNotContainsString('thanks.php', $html, $label);
            self::assertSame(0, $result['form_entries'], "{$label}: drawing the gate makes no join form entry");
        }
        self::assertStringContainsString('Be kind to the moon.', $r['asks']['embeds'][0]['html']);
        self::assertStringContainsString('Be kind to the sun.', $r['asks, global']['embeds'][0]['html'], 'Every listing has rules: the global ones');
        self::assertSame('', $r['asks, printed']['embeds'][0]['html'], 'Without $luster_return it prints');
    }

    public function testTheFormShowsWhenThereIsNothingToAgreeTo(): void
    {
        $r = $this->runScenarios([
            'no rules'         => self::scenario([self::JOIN]),
            'asks nothing'     => self::scenario([self::OWN, ['do' => 'sql', 'sql' => 'UPDATE lstr_rules SET ask_agreement = 0'], self::JOIN]),
            'agreed already'   => self::scenario([self::OWN, ['do' => 'rules_agree'], self::JOIN]),
            'add-on off'       => self::scenario([self::OWN, ['do' => 'addon_off', 'key' => 'Rules'], self::JOIN]),
            'no listing has rules' => self::scenario([self::OWN, self::JOIN], 'owned', 'off'),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            $html = $result['embeds'][0]['html'];
            self::assertStringContainsString('value="join:1"', $html, "{$label}: the form");
            self::assertStringNotContainsString('rules_gate', $html, "{$label}: no gate");
            self::assertSame(1, $result['form_entries'], "{$label}: the form's own entry");
        }
    }

    /**
     * Both orders on one page, in return and echo modes: one gate, from whichever comes
     * first, and the other gives back (or prints) exactly nothing. On a new page each
     * draws its own; once the fan agrees, the gate is gone and the form is there.
     */
    public function testAPageWithTheGateAndTheFormGetsOneGate(): void
    {
        $page = static fn(array $first, array $second, bool $echo): array => self::scenario([
            self::OWN,
            $first + ($echo ? ['echo' => true] : []),
            $second + ['same_page' => true] + ($echo ? ['echo' => true] : []),
        ]);
        $r = $this->runScenarios([
            'gate, then form'          => $page(self::GATE, self::JOIN, false),
            'form, then gate'          => $page(self::JOIN, self::GATE, false),
            'gate, then form, printed' => $page(self::GATE, self::JOIN, true),
            'form, then gate, printed' => $page(self::JOIN, self::GATE, true),
            'two pages'                => self::scenario([self::OWN, self::GATE, self::JOIN]),
            'agreed'                   => self::scenario([self::OWN, ['do' => 'rules_agree'], self::GATE, self::JOIN + ['same_page' => true]]),
        ]);

        foreach (['gate, then form', 'form, then gate', 'gate, then form, printed', 'form, then gate, printed'] as $label) {
            self::assertNull($r[$label]['error'], $label);
            [$first, $second] = $r[$label]['embeds'];
            self::assertSame(1, substr_count(self::drawn($first), 'value="rules_gate:1"'), "{$label}: the first draws the gate");
            self::assertSame('', $second['html'], "{$label}: the second gives back nothing");
            self::assertSame('', $second['printed'], "{$label}: and prints nothing");
        }

        self::assertStringContainsString('value="rules_gate:1"', $r['two pages']['embeds'][0]['html'], 'A new page: the gate');
        self::assertStringContainsString('value="rules_gate:1"', $r['two pages']['embeds'][1]['html'], 'and the join page its own');

        self::assertSame('', $r['agreed']['embeds'][0]['html'], 'Agreed: no gate');
        self::assertStringContainsString('value="join:1"', $r['agreed']['embeds'][1]['html'], 'and the form');
    }

    /** One gate a listing: a second listing on the same page still gets its own. */
    public function testTwoListingsOnOnePageEachGetTheirGate(): void
    {
        $r = $this->runScenarios([
            'two join forms'      => self::scenario([self::JOIN, self::JOIN + ['listing' => 2, 'same_page' => true]], 'owned', 'every_listing'),
            'a gate and a form'   => self::scenario([self::GATE + ['listing' => 2], self::JOIN + ['same_page' => true]], 'owned', 'every_listing'),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            $page = $result['embeds'][0]['html'] . $result['embeds'][1]['html'];
            self::assertSame(1, substr_count($page, 'value="rules_gate:1"'), "{$label}: listing 1's gate");
            self::assertSame(1, substr_count($page, 'value="rules_gate:2"'), "{$label}: and listing 2's");
        }
    }

    /**
     * The gate the join form drew, sent back to the join page: join.php takes it before
     * its "not my form" return and records the agreement (or doesn't, with no tick, a
     * bad token, or the add-on switched off since). A gate drawn by rules-gate.php has
     * the same marker, so a join page takes that one too.
     */
    public function testTheJoinPageTakesTheGatesPost(): void
    {
        $send = static fn(array $post, array $before = [], array $vars = []): array => self::scenario([
            self::OWN,
            self::JOIN + ['vars' => $vars],
            ...$before,
            ['do' => 'embed_post', 'embed' => 'join', 'post' => $post, 'vars' => $vars],
        ]);
        // A handled post ends in exit(), so each runs on its own.
        $r = array_map(fn(array $scenario): array => $this->runOne($scenario), [
            'agreed'             => $send(['agree' => '1']),
            'agreed, override'   => $send(['agree' => '1'], [], ['luster_redirect_url' => 'https://fans.test/thanks.php']),
            'not ticked'         => $send([]),
            'bad token'          => $send(['agree' => '1', '_csrf' => 'not-the-token']),
            'switched off since' => $send(['agree' => '1'], [['do' => 'addon_off', 'key' => 'Rules']]),
            'from rules-gate.php' => self::scenario([
                self::OWN,
                self::GATE,
                ['do' => 'embed_post', 'embed' => 'join', 'post' => ['agree' => '1']],
            ]),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            self::assertTrue($result['exited'], "{$label}: handled, with a redirect");
            self::assertSame([], array_column($result['members'][1], 'name'), "{$label}: nobody joined");
        }
        foreach (['agreed', 'agreed, override', 'from rules-gate.php'] as $label) {
            self::assertSame(['lstr_rules_agreed_1'], $r[$label]['rules_agreed'], "{$label}: the agreement is recorded");
        }
        foreach (['not ticked', 'bad token', 'switched off since'] as $label) {
            self::assertSame([], $r[$label]['rules_agreed'], "{$label}: nothing is recorded");
        }
        self::assertSame(
            'Security check failed. Please reload the page and try again.',
            end($r['bad token']['flashes'])['lstr_flash_error:join:1'] ?? null,
            'A bad token: the join form says so, above the gate it draws next',
        );
    }

    /**
     * agree() comes back to the address the join form hands it, never to the session's
     * return address (which holds the join's $luster_redirect_url); without one, the
     * session's address as before.
     */
    public function testAgreeComesBackToThePageItIsGiven(): void
    {
        $r = $this->runScenarios([
            'given' => self::scenario([
                self::OWN,
                self::JOIN,
                ['do' => 'session_set', 'key' => 'lstr_embed_return_to', 'value' => 'https://fans.test/thanks.php'],
                ['do' => 'rules_agree', 'back_to' => '/fans/join.php?from=gate'],
                self::JOIN + ['follow' => true],
            ]),
            'not given' => self::scenario([
                self::OWN,
                self::JOIN,
                ['do' => 'session_set', 'key' => 'lstr_embed_return_to', 'value' => 'https://fans.test/thanks.php'],
                ['do' => 'rules_agree'],
                self::JOIN + ['follow' => true],
            ]),
        ]);

        self::assertNull($r['given']['error']);
        self::assertStringContainsString('action="/fans/join.php?from=gate"', $r['given']['embeds'][1]['html'], 'Back on the page it was given, with the form');
        self::assertNull($r['not given']['error']);
        self::assertStringContainsString('action="/thanks.php', $r['not given']['embeds'][1]['html'], "Without one, the session's address");
    }

    /**
     * A join refused for not agreeing, back on a page where rules-gate.php comes first:
     * that draws the gate, and the join form shows only the message (no second gate).
     * Once the fan agrees, the form is back with what they typed.
     */
    public function testARefusedJoinsMessageUnderAGateDrawnAbove(): void
    {
        $r = $this->runOne(self::scenario([
            self::OWN,
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1'], 'keep_flashes' => true],
            self::GATE + ['keep_flashes' => true],
            self::JOIN + ['same_page' => true, 'keep_flashes' => true],
            ['do' => 'rules_agree', 'keep_flashes' => true],
            self::GATE + ['keep_flashes' => true],
            self::JOIN + ['same_page' => true, 'keep_flashes' => true],
        ]));

        self::assertNull($r['error']);
        [$gate, $message, $noGate, $form] = $r['embeds'];
        self::assertStringContainsString('value="rules_gate:1"', $gate['html'], 'The gate above');
        self::assertStringContainsString(self::MESSAGE, $message['html'], 'The join form: the message');
        self::assertStringNotContainsString('rules_gate', $message['html'], 'and no second gate');
        self::assertStringNotContainsString('value="join:1"', $message['html'], 'and no form yet');
        self::assertSame('', $noGate['html'], 'Agreed: no gate');
        self::assertStringContainsString('value="Joined Fan"', $form['html'], 'and the form, with what they typed');
        self::assertStringNotContainsString(self::MESSAGE, $form['html'], 'the message shown once');
    }
}
