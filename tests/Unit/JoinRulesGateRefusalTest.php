<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The rules gate is its own little form: the fan ticks the box and clicks its button,
 * and only then does a join go through. A join sent first (from a tab opened before the
 * rules asked, or straight to the controller) is turned away, but now the fan is told
 * why, above the gate the join snippet shows in place of its form (J6), and what they
 * typed is back in the form once they agree. (Before, they landed on an empty form with
 * no word at all.)
 *
 * The same goes for a listing that only has the global rules (Gate Enabled on the
 * Global Rules Template page): the gate shows them, so the join has to ask for them
 * too. Before ActiveRules, the join only looked at the listing's own rules, and a fan
 * could join under the global gate without agreeing.
 *
 * Runs the real controller and the real join snippet through member-auth-harness.php.
 */
final class JoinRulesGateRefusalTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const MESSAGE = 'Please read and agree to the rules first, then send the form again.';

    /** Listing 1's own rules, which ask the fan to agree. */
    private const OWN_RULES = [
        ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')"],
    ];

    /** Only the global rules, with Gate Enabled on. Listing 1 has nothing of its own. */
    private const GLOBAL_RULES = [
        ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => 'Be kind to the sun.'],
        ['do' => 'site_setting', 'key' => 'rules_global_gate_enabled', 'value' => '1'],
    ];

    /**
     * Listing 1 in the given layout, with an lstr_rules table (the SQLite stand-in for
     * the table the Rules add-on's install() makes), the given rules, and the steps.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $steps
     */
    private static function scenario(array $rules, array $steps, string $layout = 'owned'): array
    {
        return [
            'layout'        => $layout,
            'owner_notices' => true,
            'owner_email'   => 'contact-email@x.test',
            'steps'         => [
                ['do' => 'admin_user'],
                ['do' => 'sql', 'sql' => "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                    enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                    gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                    version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
                ...$rules,
                ...$steps,
            ],
        ];
    }

    public function testAJoinSentBeforeAgreeingComesBackWithAMessageAndWhatWasTyped(): void
    {
        // Every step keeps the session's flashes, the way a browser following the
        // redirects would.
        $steps = [
            // Sent from the join snippet's own form, then the page it redirects back to.
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1'], 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'join', 'keep_flashes' => true],
            // The fan does as the message says: agrees in the gate's own form, which
            // brings the page back again.
            ['do' => 'rules_agree', 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'join', 'keep_flashes' => true],
            // And one more look at the page later.
            ['do' => 'embed', 'embed' => 'join', 'keep_flashes' => true],
        ];
        $results = $this->runScenarios([
            'own rules'    => self::scenario(self::OWN_RULES, $steps),
            'global rules' => self::scenario(self::GLOBAL_RULES, $steps),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertSame([], array_column($r['members'][1], 'name'), "{$label}: nobody joined");
            self::assertSame(self::MESSAGE, array_merge(...$r['flashes'])['lstr_flash_error:join:1'] ?? null, $label);

            // Join Rules plan, J6: the join snippet shows the rules gate in place of its
            // form until the fan agrees, with the message above it; what they typed waits.
            $gate = $r['embeds'][0]['html'];
            self::assertStringContainsString(self::MESSAGE, $gate, "{$label}: the fan is told why");
            self::assertStringContainsString('value="rules_gate:1"', $gate, "{$label}: with the rules gate");
            self::assertStringNotContainsString('value="join:1"', $gate, "{$label}: and no join form yet");
            self::assertStringNotContainsString('value="Joined Fan"', $gate, $label);

            $afterAgreeing = $r['embeds'][1]['html'];
            self::assertStringContainsString('value="join:1"', $afterAgreeing, "{$label}: after agreeing, the form");
            self::assertStringContainsString('value="Joined Fan"', $afterAgreeing, "{$label}: after agreeing, their name is still there");
            self::assertStringContainsString('value="joiner@x.test"', $afterAgreeing, "{$label}: and so is their email");
            self::assertStringNotContainsString(self::MESSAGE, $afterAgreeing, "{$label}: the message was shown once");

            $later = $r['embeds'][2]['html'];
            self::assertStringNotContainsString('value="Joined Fan"', $later, "{$label}: used up once the rules are agreed");
            self::assertStringNotContainsString('value="joiner@x.test"', $later, $label);
        }
    }

    public function testAJoinSentAfterAgreeingGoesThrough(): void
    {
        $steps = [
            ['do' => 'rules_agree'],
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
        ];
        $results = $this->runScenarios([
            'own rules'    => self::scenario(self::OWN_RULES, $steps),
            'global rules' => self::scenario(self::GLOBAL_RULES, $steps),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertSame(['Joined Fan'], array_column($r['members'][1], 'name'), $label);
            self::assertArrayNotHasKey('lstr_flash_error:join:1', array_merge(...$r['flashes']), $label);
        }
    }

    /**
     * A listing gets the global rules whenever it has none of its own that are in use:
     * no row, a switched-off row, or a switched-on row with no text (what bulk Enable
     * can leave). In each, in both table layouts, the gate shows the global rules, a
     * join is refused until the fan agrees, and goes through once they have.
     */
    public function testAListingWithOnlyTheGlobalRulesAsksForAgreement(): void
    {
        $rows = [
            'no row'            => [],
            'disabled row'      => [['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (1, 'Be kind to the moon.', 0)"]],
            'enabled blank row' => [['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (1, '  ', 1)"]],
        ];
        $steps = [
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ['do' => 'join', 'email' => 'early@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
            ['do' => 'rules_agree'],
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
        ];
        $scenarios = [];
        foreach (['owned', 'enth'] as $layout) {
            foreach ($rows as $row => $rowSteps) {
                $scenarios["{$layout}, {$row}"] = self::scenario([...self::GLOBAL_RULES, ...$rowSteps], $steps, $layout);
            }
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            self::assertNull($r['error'], $label);
            $gate = $r['embeds'][0]['html'];
            self::assertStringContainsString('Be kind to the sun.', $gate, "{$label}: the gate shows the global rules");
            self::assertStringNotContainsString('Be kind to the moon.', $gate, "{$label}: not the listing's saved text");

            // The refused join is the step before the agreement, the one that went through
            // is the last.
            $flashes = $r['flashes'];
            $refused = $flashes[count($flashes) - 3];
            self::assertSame(self::MESSAGE, $refused['lstr_flash_error:join:1'] ?? null, "{$label}: the join before agreeing was refused");
            self::assertArrayNotHasKey('lstr_flash_error:join:1', end($flashes), "{$label}: the join after agreeing wasn't");

            self::assertSame(['joiner@x.test'], array_column($r['members'][1], 'email'), "{$label}: only the fan who agreed joined");
            self::assertSame(['lstr_rules_agreed_1'], $r['rules_agreed'], $label);
        }
    }

    /**
     * No lstr_rules table at all (it can't be read): nothing throws and nobody is kept
     * out. The global rules aren't kept in that table, so with Gate Enabled on they still
     * apply, and agreeing to them works; with it off there are no rules.
     */
    public function testAMissingRulesTableNeverStopsAJoin(): void
    {
        $noTable = static fn(string $gate): array => [
            'layout' => 'owned',
            'steps'  => [
                ['do' => 'admin_user'],
                ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => 'Be kind to the sun.'],
                ['do' => 'site_setting', 'key' => 'rules_global_gate_enabled', 'value' => $gate],
                ['do' => 'embed', 'embed' => 'rules-gate'],
                ['do' => 'rules_agree'],
                ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
            ],
        ];
        $r = $this->runScenarios(['gate on' => $noTable('1'), 'gate off' => $noTable('0')]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], "{$label}: nothing threw");
            self::assertSame(['joiner@x.test'], array_column($result['members'][1], 'email'), "{$label}: the fan joined");
        }
        self::assertStringContainsString('Be kind to the sun.', $r['gate on']['embeds'][0]['html']);
        self::assertSame(['lstr_rules_agreed_1'], $r['gate on']['rules_agreed'], 'Gate on: agreeing to the global rules was recorded');
        self::assertSame('', $r['gate off']['embeds'][0]['html'], 'Gate off: no gate');
        self::assertSame([], $r['gate off']['rules_agreed'], 'and nothing to agree to');
    }

    /**
     * Join Rules plan, J2: rules that don't ask fans to agree draw no gate and never hold
     * a join up, and "No listing has rules" asks nothing anywhere. In each case the gate
     * prints nothing and a join sent without agreeing goes straight through.
     */
    public function testRulesThatDontAskForAgreementLetTheJoinThrough(): void
    {
        $globalRules = [
            ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => 'Be kind to the sun.'],
        ];
        $setups = [
            'custom rules, agreement off' => [
                ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body, ask_agreement) VALUES (1, 'Be kind to the moon.', 0)"],
            ],
            'global rules, their agreement off' => [
                ...$globalRules,
                ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'every_listing'],
                ['do' => 'site_setting', 'key' => 'rules_global_ask_agreement', 'value' => '0'],
            ],
            'no listing has rules' => [
                ...$globalRules,
                ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'off'],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')"],
            ],
        ];
        $steps = [
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
        ];
        $scenarios = [];
        foreach ($setups as $label => $setup) {
            $scenarios[$label] = self::scenario($setup, $steps);
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertSame('', $r['embeds'][0]['html'], "{$label}: no gate");
            self::assertSame(['joiner@x.test'], array_column($r['members'][1], 'email'), "{$label}: the fan joined without agreeing");
            self::assertArrayNotHasKey('lstr_flash_error:join:1', array_merge(...$r['flashes']), $label);
        }
    }

    /**
     * A listing set to "Use the global rules" gets them while the switch says "Choose per
     * listing", and its fans agree to the global rules (fingerprint 0:{version}), not to
     * the listing's own saved text.
     */
    public function testAListingSetToUseTheGlobalRulesAsksForThem(): void
    {
        $r = $this->runOne(self::scenario(
            [
                ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => 'Be kind to the sun.'],
                ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body, use_global) VALUES (1, 'Be kind to the moon.', 1)"],
            ],
            [
                ['do' => 'embed', 'embed' => 'rules-gate'],
                ['do' => 'join', 'email' => 'early@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
                ['do' => 'rules_agree'],
                ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
            ],
        ));

        self::assertNull($r['error']);
        self::assertStringContainsString('Be kind to the sun.', $r['embeds'][0]['html'], 'The gate shows the global rules');
        self::assertStringNotContainsString('Be kind to the moon.', $r['embeds'][0]['html'], 'not the listing\'s saved text');
        $flashes = $r['flashes'];
        self::assertSame(self::MESSAGE, $flashes[count($flashes) - 3]['lstr_flash_error:join:1'] ?? null, 'The join before agreeing was refused');
        self::assertSame(['joiner@x.test'], array_column($r['members'][1], 'email'), 'The one after agreeing went through');
    }

    /** Gate Enabled off: the global text isn't used, so nothing is asked and the join goes through. */
    public function testTheGlobalRulesAskNothingWhileGateEnabledIsOff(): void
    {
        $r = $this->runOne(self::scenario(
            [
                ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => 'Be kind to the sun.'],
                ['do' => 'site_setting', 'key' => 'rules_global_gate_enabled', 'value' => '0'],
            ],
            [
                ['do' => 'embed', 'embed' => 'rules-gate'],
                ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
            ],
        ));

        self::assertNull($r['error']);
        self::assertSame('', $r['embeds'][0]['html'], 'No gate');
        self::assertSame(['joiner@x.test'], array_column($r['members'][1], 'email'));
        self::assertArrayNotHasKey('lstr_flash_error:join:1', array_merge(...$r['flashes']));
    }
}
