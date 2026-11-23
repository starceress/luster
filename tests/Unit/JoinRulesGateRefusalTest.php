<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The rules gate is its own little form: the fan ticks the box and clicks its button,
 * and only then does the join form under it go through. A fan who fills in the join
 * form first is turned away, but now they're told why, and what they typed is still
 * in the form. (Before, they landed on an empty form with no word at all.)
 *
 * Runs the real controller and the real join snippet through member-auth-harness.php.
 */
final class JoinRulesGateRefusalTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const MESSAGE = 'Please read and agree to the rules first, then send the form again.';

    /**
     * Listing 1 with rules that ask the fan to agree (the SQLite stand-in for the table
     * the Rules add-on's install() makes), plus the steps.
     *
     * @param list<array<string, mixed>> $steps
     */
    private static function scenario(array $steps): array
    {
        return [
            'layout'        => 'owned',
            'owner_notices' => true,
            'owner_email'   => 'contact-email@x.test',
            'steps'         => [
                ['do' => 'admin_user'],
                ['do' => 'sql', 'sql' => "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                    enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                    gate_label TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '', version INTEGER NOT NULL DEFAULT 1,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
                ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')"],
                ...$steps,
            ],
        ];
    }

    public function testAJoinSentBeforeAgreeingComesBackWithAMessageAndWhatWasTyped(): void
    {
        // Every step keeps the session's flashes, the way a browser following the
        // redirects would.
        $r = $this->runOne(self::scenario([
            // Sent from the join snippet's own form, then the page it redirects back to.
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1'], 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'join', 'keep_flashes' => true],
            // The fan does as the message says: agrees in the gate's own form, which
            // brings the page back again.
            ['do' => 'rules_agree', 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'join', 'keep_flashes' => true],
            // And one more look at the page later.
            ['do' => 'embed', 'embed' => 'join', 'keep_flashes' => true],
        ]));

        self::assertNull($r['error']);
        self::assertSame([], array_column($r['members'][1], 'name'), 'Nobody joined');
        self::assertSame(self::MESSAGE, array_merge(...$r['flashes'])['lstr_flash_error:join:1'] ?? null);

        $form = $r['embeds'][0]['html'];
        self::assertStringContainsString(self::MESSAGE, $form, 'The fan is told why');
        self::assertStringContainsString('value="Joined Fan"', $form, 'Their name is still there');
        self::assertStringContainsString('value="joiner@x.test"', $form, 'and so is their email');

        $afterAgreeing = $r['embeds'][1]['html'];
        self::assertStringContainsString('value="Joined Fan"', $afterAgreeing, 'After agreeing, their name is still there');
        self::assertStringContainsString('value="joiner@x.test"', $afterAgreeing, 'and so is their email');
        self::assertStringNotContainsString(self::MESSAGE, $afterAgreeing, 'The message was shown once');

        $later = $r['embeds'][2]['html'];
        self::assertStringNotContainsString('value="Joined Fan"', $later, 'Used up once the rules are agreed');
        self::assertStringNotContainsString('value="joiner@x.test"', $later);
    }

    public function testAJoinSentAfterAgreeingGoesThrough(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'rules_agree'],
            ['do' => 'join', 'email' => 'joiner@x.test', 'post' => ['_luster_embed_form' => 'join:1']],
        ]));

        self::assertNull($r['error']);
        self::assertSame(['Joined Fan'], array_column($r['members'][1], 'name'));
        self::assertArrayNotHasKey('lstr_flash_error:join:1', array_merge(...$r['flashes']));
    }
}
