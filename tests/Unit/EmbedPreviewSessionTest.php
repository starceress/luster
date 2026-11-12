<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\FormGuard;
use Luster\Tests\Unit\Support\RunsMemberSaveHarness;
use PHPUnit\Framework\TestCase;

/**
 * The admin pages that run real embeds, the Embed Codes preview and the Compat
 * Test, run them in FormGuard's preview mode. A fan's form open in another tab
 * keeps its entry and its question's answer, so it still goes through.
 *
 * Runs through embed-preview-harness.php, which points LUSTER_BASE at copies of
 * the embeds that boot the test's own database.
 */
final class EmbedPreviewSessionTest extends TestCase
{
    use RunsMemberSaveHarness;

    /** Every embed preview with a new-submission form, a listing's and the collective's. */
    private const FORM_PREVIEWS = ['join', 'contact', 'aff-apply', 'codes-submit', 'adopt', 'col-contact', 'col-aff-apply', 'col-codes-submit', 'kim'];

    /** @param array<string, mixed> $more */
    private function previewRun(array $more): array
    {
        return $this->runScenarios(['only' => ['layout' => 'owned', 'action' => 'embed_previews'] + $more], 'embed-preview-harness.php')['only'];
    }

    public function testPreviewsAndTheCompatTestLeaveAFansOpenFormAsItWas(): void
    {
        $r = $this->previewRun([
            'previews'          => self::FORM_PREVIEWS,
            'compat'            => ['join', 'update', 'reset', 'members'],
            'template_previews' => self::TEMPLATE_PREVIEWS,
        ]);

        self::assertNull($r['error']);
        $forms = $r['display']['forms_before'];
        self::assertCount(1, $forms, "The fan's Join form");
        self::assertNotEmpty(array_values($forms)[0]['answer'] ?? null, "with its question's answers");
        self::assertSame($r['display']['session_before'], $r['display']['session_after'],
            "The whole session as it was: the fan's entry, message, typed details, success, where they go back to, sign-in");
        self::assertFalse($r['display']['previewing_after']);

        // The previews ran the real forms, with an id that has no entry, and showed
        // none of what was waiting for the fan.
        self::assertStringContainsString('name="' . FormGuard::ID_FIELD . '" value="' . FormGuard::PREVIEW_ID . '"', $r['display']['preview:join']);
        self::assertMatchesRegularExpression('/Captcha: [^<]+\?/', $r['display']['preview:join'], 'A built-in question (no migration in this fixture)');

        // The Compat Test is a POST, but each embed runs as a fan's first visit, so
        // Join, Update and Reset draw their forms instead of nothing. Update asks
        // for a sign-in: Ann's sign-in in the session isn't the preview's to use.
        // Afterwards the Compat Test's own request is back.
        foreach (['join' => 'join:1', 'update' => 'update:1', 'reset' => 'reset:1'] as $type => $marker) {
            self::assertStringContainsString('name="_luster_embed_form" value="' . $marker . '"', $r['display']['compat:' . $type], "The Compat Test shows the {$type} form");
            self::assertSame(
                ['method' => 'POST', 'get' => ['from' => 'admin'], 'post' => ['_csrf' => $r['display']['csrf'], 'listing_id' => '1', 'embed_type' => $type]],
                $r['display']['compat_request:' . $type],
                "{$type}: the request is put back"
            );
        }
        self::assertStringContainsString('name="' . FormGuard::ID_FIELD . '" value="' . FormGuard::PREVIEW_ID . '"', $r['display']['compat:join']);
        self::assertStringNotContainsString('ann@example.com', $r['display']['compat:update'], 'Update stays on its sign-in step');
        foreach ($r['display'] as $name => $html) {
            if (is_string($html)) {
                foreach (['Waiting Fan', 'waiting@example.com', 'Incorrect answer, please try again.', 'Waiting success'] as $theirs) {
                    self::assertStringNotContainsString($theirs, $html, "{$name} shows the fan's {$theirs}");
                }
            }
        }

        // The template editors' previews: new-submission forms carry the inert id,
        // member forms only the trap.
        foreach (self::TEMPLATE_PREVIEWS as $type) {
            $html = (string) $r['display']['template:' . $type];
            self::assertStringContainsString('<div style="display:none" aria-hidden="true"><input type="text" name="', $html, $type . ': the trap');
            $memberForm = in_array($type, ['update_form', 'reset_form', 'collective_update_form', 'kim_update_form', 'kim_reset_form'], true);
            self::assertSame(!$memberForm, str_contains($html, 'name="' . FormGuard::ID_FIELD . '" value="' . FormGuard::PREVIEW_ID . '"'), $type . ': the id');
        }
    }

    /** The template editors' form previews (ListingController, SettingsController). */
    private const TEMPLATE_PREVIEWS = [
        'join_form', 'contact_form', 'codes_submit_form', 'affiliate_apply_form', 'update_form', 'reset_form',
        'collective_adopt_form', 'collective_affiliate_apply_form', 'collective_codes_submit_form', 'collective_contact_form',
        'collective_update_form', 'kim_signup_form', 'kim_update_form', 'kim_reset_form',
    ];

    public function testEachEmbedOpensTheEntryItsControllerChecks(): void
    {
        $r = $this->runScenarios(['only' => [
            'layout'   => 'owned',
            'action'   => 'embed_entries',
            'seed_sql' => [
                'CREATE TABLE lstr_addons (addon_key TEXT NOT NULL)',
                "INSERT INTO lstr_addons (addon_key) VALUES ('Kim')",
                'CREATE TABLE lstr_kim_members (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT, email TEXT, url TEXT, password TEXT, pending INTEGER, added_at TEXT NULL)',
            ],
            'embeds'   => [
                ['join', 1], ['contact', 1], ['collective-contact', 0], ['affiliate-apply', 1], ['affiliate-apply', 0],
                ['codes-submit', 1], ['codes-submit', 0], ['collective-codes-submit', 0], ['kim-signup', 0],
            ],
        ]], 'embed-preview-harness.php')['only'];

        // What each controller passes to FormGuard::check().
        $expected = [
            'join:1'                    => ['join', 1],
            'contact:1'                 => ['contact_listing', 1],
            'collective-contact:0'      => ['contact_collective', 0],
            'affiliate-apply:1'         => ['affiliate_apply', 1],
            'affiliate-apply:0'         => ['affiliate_apply', 0],
            'codes-submit:1'            => ['code_submit', 1],
            'codes-submit:0'            => ['code_submit', 0],
            'collective-codes-submit:0' => ['code_submit', 0],
            'kim-signup:0'              => ['kim_signup', 0],
        ];
        self::assertNull($r['error']);
        foreach ($expected as $embed => [$form, $scope]) {
            $entry = $r['display']['entry:' . $embed];
            self::assertIsArray($entry, "{$embed} drew a form: " . json_encode($entry));
            self::assertSame(['form' => $form, 'scope' => $scope, 'answered' => true, 'in_page' => true, 'opened' => 1], $entry, $embed);
        }
    }

    public function testAPreviewWhoseEmbedThrowsStillLeavesItAsItWas(): void
    {
        // The trap's secret can't be read, so the embed throws inside preview mode.
        $r = $this->previewRun(['previews' => ['join'], 'compat' => ['members'], 'preview_fail_on' => '/lstr_site_settings/']);

        self::assertNull($r['error']);
        self::assertStringContainsString('Error:', $r['display']['preview:join'], 'The embed threw');
        self::assertStringContainsString('Embed error:', $r['display']['compat:members']);
        self::assertSame('POST', $r['display']['compat_request:members']['method'], 'The request is put back after the throw');
        self::assertSame(['from' => 'admin'], $r['display']['compat_request:members']['get']);
        self::assertSame($r['display']['session_before'], $r['display']['session_after']);
        self::assertFalse($r['display']['previewing_after'], 'Preview mode ended anyway');
    }
}
