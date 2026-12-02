<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The Rules embed (public/embed/rules.php, Join Rules plan J5): a listing's rules to
 * read, with no agreement form. It shows whichever rules the listing has (its custom
 * rules or the global ones, as ActiveRules decides), whether or not they ask fans to
 * agree, and still after a fan has agreed; it prints nothing while the listing has no
 * rules, while no listing has rules, or while the add-on is switched off.
 *
 * Runs the real embed through member-auth-harness.php.
 */
final class RulesEmbedTest extends TestCase
{
    use RunsMemberAuthHarness;

    /**
     * Listing 1 with an lstr_rules table (Migration 119's shape) and the given steps.
     *
     * @param list<array<string, mixed>> $steps
     */
    private static function scenario(array $steps, string $layout = 'owned'): array
    {
        return [
            'layout' => $layout,
            'steps'  => [
                ['do' => 'admin_user'],
                ['do' => 'sql', 'sql' => "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                    enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                    gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
                    version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
                ['do' => 'site_setting', 'key' => 'rules_global_body', 'value' => '<p>Be kind to the sun.</p>'],
                ...$steps,
            ],
        ];
    }

    private const CUSTOM = ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, '<p>Be kind to the moon, fans of {subject}.</p>{if_gate_checkbox}{gate_checkbox}{/if_gate_checkbox}{gate_button}')"];
    private const DRAW   = ['do' => 'embed', 'embed' => 'rules'];

    /** Plain text (no tags, no {gate_button}), which the gate renders as paragraphs, with a gate token on a line of its own. */
    private const PLAIN = ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon, fans of {subject}.' || char(10) || '{gate_checkbox}')"];

    public function testItShowsTheRulesTheListingHas(): void
    {
        $plain = static fn(string $layout): array => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'], self::PLAIN, self::DRAW], $layout);
        $r = $this->runScenarios([
            'plain text, owned'  => $plain('owned'),
            'plain text, enth'   => $plain('enth'),
            'custom'             => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'], self::CUSTOM, self::DRAW]),
            'custom, no agreement' => self::scenario([
                ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'],
                self::CUSTOM,
                ['do' => 'sql', 'sql' => 'UPDATE lstr_rules SET ask_agreement = 0'],
                self::DRAW,
                ['do' => 'embed', 'embed' => 'rules-gate'],
            ]),
            'global'             => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'every_listing'], self::DRAW]),
            'printed'            => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'], self::CUSTOM,
                ['do' => 'embed', 'embed' => 'rules', 'echo' => true]]),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            $html = $result['embeds'][0]['html'] . $result['embeds'][0]['printed'];
            self::assertStringContainsString('fl-embed fl-embed--rules', $html, $label);
            self::assertStringContainsString('<div class="fl-rules">', $html, $label);
            self::assertStringNotContainsString('<form', $html, "{$label}: no form");
            self::assertStringNotContainsString('<input', $html, "{$label}: no checkbox");
            self::assertStringNotContainsString('<button', $html, "{$label}: no button");
            self::assertStringNotContainsString('{', $html, "{$label}: every token filled or removed");
        }

        self::assertStringContainsString('Be kind to the moon, fans of ', $r['custom']['embeds'][0]['html']);
        foreach (['plain text, owned', 'plain text, enth'] as $label) {
            self::assertMatchesRegularExpression('~<p>Be kind to the moon, fans of [^<{]+\.</p>~', $r[$label]['embeds'][0]['html'], "{$label}: the text as a paragraph, the token gone");
        }
        self::assertStringNotContainsString('Be kind to the moon', $r['global']['embeds'][0]['html']);
        self::assertStringContainsString('Be kind to the sun.', $r['global']['embeds'][0]['html'], 'Every listing has rules: the global rules');
        self::assertStringContainsString('Be kind to the moon', $r['custom, no agreement']['embeds'][0]['html'], 'Rules that ask nothing still show here');
        self::assertSame('', $r['custom, no agreement']['embeds'][1]['html'], 'while the gate asks nothing');
        self::assertStringContainsString('Be kind to the moon', $r['printed']['embeds'][0]['printed'], 'Without $luster_return it prints');
    }

    /** The gate disappears once a fan agrees; the rules stay readable. */
    public function testItStillShowsAfterTheFanAgreed(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'],
            self::CUSTOM,
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ['do' => 'rules_agree'],
            ['do' => 'embed', 'embed' => 'rules-gate'],
            self::DRAW,
        ]));

        self::assertNull($r['error']);
        self::assertStringContainsString('Be kind to the moon', $r['embeds'][0]['html'], 'The gate before agreeing');
        self::assertSame('', $r['embeds'][1]['html'], 'No gate after agreeing');
        self::assertStringContainsString('Be kind to the moon', $r['embeds'][2]['html'], 'The rules are still there to read');
    }

    public function testItPrintsNothingWithoutRules(): void
    {
        $r = $this->runScenarios([
            'no rules'               => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'], self::DRAW]),
            'switched off rules'     => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'], self::CUSTOM,
                ['do' => 'sql', 'sql' => 'UPDATE lstr_rules SET enabled = 0'], self::DRAW]),
            'no listing has rules'   => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'off'], self::CUSTOM, self::DRAW]),
            'the add-on switched off' => self::scenario([['do' => 'site_setting', 'key' => 'rules_mode', 'value' => 'per_listing'], self::CUSTOM,
                ['do' => 'addon_off', 'key' => 'Rules'], self::DRAW, ['do' => 'embed', 'embed' => 'rules', 'echo' => true]]),
        ]);

        foreach ($r as $label => $result) {
            self::assertNull($result['error'], $label);
            foreach ($result['embeds'] as $drawn) {
                self::assertSame('', $drawn['html'], "{$label}: gives back nothing");
                self::assertSame('', $drawn['printed'], "{$label}: prints nothing");
            }
        }
    }

    public function testItNeedsAListing(): void
    {
        $r = $this->runOne(self::scenario([['do' => 'embed', 'embed' => 'rules', 'listing' => 0]]));

        self::assertNull($r['error']);
        self::assertStringContainsString('$luster_fanlisting_id</code> is not set', $r['embeds'][0]['html']);
    }
}
