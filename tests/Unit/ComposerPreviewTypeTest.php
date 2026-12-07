<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * {listing_type} in the admin's one-at-a-time email composers: the word the page hands
 * its Preview (data-listing-type) is the word the email says once it's sent. Each
 * composer is opened and sent for real, for a clique, for a listing typed Other (which
 * fans read as "listing") and for one with no type saved (a fanlisting).
 *
 * Email Member and Email Selected (members), Email Member (KIM) and Email Applicant
 * (Adoptions). The KIM and Adoptions ones had no type for their Preview before, so it
 * always said "fanlisting".
 */
final class ComposerPreviewTypeTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN = 'a@x.test';

    /** Each composer: the page the harness opens, and how it sends. */
    private const COMPOSERS = [
        'member'          => ['page' => ['page' => 'member_email', 'id' => 1, 'query' => ['email' => self::FAN]], 'send' => ['do' => 'admin_email_member']],
        'member selected' => ['page' => ['page' => 'member_email_selected', 'id' => 1], 'send' => ['do' => 'admin_email_selected']],
        'kim'             => ['page' => ['page' => 'kim_email_member', 'id' => 'kim_fan'], 'send' => ['do' => 'kim_email_member', 'entry' => 'kim_fan']],
        'adoption'        => ['page' => ['page' => 'adoption_email', 'id' => 1], 'send' => ['do' => 'adoption_email', 'id' => 1]],
    ];

    /** @return array<string, array{?string, string}> The saved type and the word fans read. */
    public static function types(): array
    {
        return [
            'a clique'          => ['clique', 'clique'],
            'Other'             => ['other', 'listing'],
            'nothing saved'     => [null, 'fanlisting'],
        ];
    }

    /** @dataProvider types */
    public function testThePreviewSaysWhatTheEmailSays(?string $saved, string $word): void
    {
        $steps = [
            ['do' => 'admin_user'],
            ['do' => 'sql', 'sql' => 'UPDATE lstr_fanlisting_settings SET listing_type = ' . ($saved === null ? 'NULL' : "'" . $saved . "'") . ' WHERE fanlisting_id = 1'],
            ['do' => 'kim_entry', 'as' => 'kim_fan', 'name' => 'Kim Fan', 'email' => 'k@x.test', 'password' => 'secret-words'],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_adoption_applications (id, fanlisting_id, name, email) VALUES (1, 1, 'Adopter', 'b@x.test')"],
        ];
        foreach (self::COMPOSERS as $name => $composer) {
            if ($name === 'member selected') {
                // The members page hands its ticked rows over in the session.
                $steps[] = ['do' => 'session_set', 'key' => 'lstr_selected_emails', 'value' => [self::FAN]];
            }
            $steps[] = ['do' => 'composer_page'] + $composer['page'];
            $steps[] = $composer['send'] + ['subject' => 'Hello', 'body' => '[' . $name . ': {listing_type}]'];
        }

        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [['email' => self::FAN, 'name' => 'Fan A', 'status' => 'approved']],
            'steps'   => $steps,
        ]);

        self::assertNull($r['error']);
        $mail = (string) $r['mail'];
        foreach (array_keys(self::COMPOSERS) as $i => $name) {
            $page = (string) $r['reads'][$i];
            self::assertSame(1, preg_match('/<div[^>]*\sid="(?:preview-modal|es-preview-data)"[^>]*\sdata-listing-type="([^"]*)"/', $page, $m), $name . ': the Preview gets a type');
            self::assertSame($word, $m[1], $name . ': the Preview');
            self::assertStringContainsString('[' . $name . ': ' . $word . ']', $mail, $name . ': the email');
        }
        self::assertStringNotContainsString('{listing_type}', $mail);
    }
}
