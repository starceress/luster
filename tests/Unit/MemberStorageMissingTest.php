<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\MemberStorageUnavailable;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * A listing with no member table, because none was set up (a blank name) or the one it
 * names isn't in the database, can't break anything or lose anything. Every action on
 * it stops before its first write: removing a member used to delete their queued
 * requests and reset links first and only then fail on the missing table. Public forms
 * refuse politely, the embeds say so plainly, and KIM, which has its own table, carries on.
 */
final class MemberStorageMissingTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN_A = ['listing' => 1, 'email' => 'a@x.test', 'name' => 'Fan A', 'password' => 'a-password-1'];
    private const KEEP  = ['listing' => 1, 'email' => 'keep@x.test', 'name' => 'Keeper', 'password' => 'keep-password-1'];
    private const SUN   = ['listing' => 2, 'email' => 'sun@x.test', 'name' => 'Sun Fan', 'password' => 'sun-password-1'];

    private const MISSING_OWNED = "This listing's member table, fl_moon, isn't in the database, so its members can't be shown or changed. Nothing was changed.";
    private const MISSING_ENTH  = "This listing's member table, fl_moon_members, isn't in the database, so its members can't be shown or changed. Nothing was changed.";
    private const BLANK         = "This listing isn't ready for members yet, because Luster hasn't made the place to store them. Nothing was changed.";

    /**
     * Every path that writes to a member, with what it should say. Each runs after a
     * queued request, a reset link and a Collective Update link are in place, and after
     * the table goes. "signed_in" paths sign in before it goes.
     *
     * @return array<string, array{0: list<array<string, mixed>>, 1: string, 2: string}> steps, flash key, what it says
     */
    private static function writePaths(string $refusal): array
    {
        $admin = 'lstr_flash_error';
        $queue = "Nothing was changed, and it's still in the queue.";

        return [
            'single Delete'          => [[['do' => 'admin_delete']], $admin, $refusal],
            'single Reject'          => [[['do' => 'admin_reject']], $admin, $refusal],
            'bulk Delete'            => [[['do' => 'bulk', 'action' => 'delete']], $admin, $refusal],
            'bulk Reject'            => [[['do' => 'bulk', 'action' => 'reject']], $admin, $refusal],
            'bulk Approve'           => [[['do' => 'bulk', 'action' => 'approve']], $admin, $refusal],
            'Merge'                  => [[['do' => 'merge', 'primary' => 'keep@x.test']], $admin, $refusal],
            'Edit Member, new email' => [[['do' => 'edit', 'post' => ['email' => 'new@x.test']]], $admin, $refusal],
            'Edit Member, Rejected'  => [[['do' => 'edit', 'post' => ['status' => 'rejected']]], $admin, $refusal],
            // Add Member shows its form again with the reason under the listing, not a flash.
            'Add Member'             => [[['do' => 'add', 'email' => 'new@x.test']], '', ''],
            'approve the request'    => [[['do' => 'approve']], $admin, $queue],
            'approve all, listing'   => [[['do' => 'approve_all']], $admin, 'for a listing with no member table'],
            'approve all, overview'  => [[['do' => 'approve_overview']], $admin, 'for a listing with no member table'],
            'bulk approve requests'  => [[['do' => 'bulk_approve', 'ids' => ['queued']]], $admin, 'for a listing with no member table'],
            // Rejecting a request waits too: nothing about it can be settled without the table.
            'reject the request'     => [[['do' => 'reject']], $admin, $queue],
            'bulk reject requests'   => [[['do' => 'bulk_reject', 'ids' => ['queued']]], $admin, 'for a listing with no member table'],
            'Join'                   => [[['do' => 'join', 'email' => 'new@x.test']], 'lstr_flash_error:m1', MemberStorageUnavailable::JOIN_MESSAGE],
            'Update, delete'         => [[['do' => 'submit', 'post' => ['delete_membership' => '1']]], 'lstr_flash_error:m1', MemberStorageUnavailable::UPDATE_MESSAGE],
            'Update, new email'      => [[['do' => 'submit', 'post' => ['new_email' => 'new@x.test']]], 'lstr_flash_error:m1', MemberStorageUnavailable::UPDATE_MESSAGE],
            'Update, sign in'        => [[['do' => 'sign_in']], 'lstr_flash_error:m1', MemberStorageUnavailable::UPDATE_MESSAGE],
            'Reset, ask for a link'  => [[['do' => 'reset_request']], 'lstr_flash_error:m1', MemberStorageUnavailable::RESET_MESSAGE],
            'Reset, use the link'    => [[['do' => 'reset_confirm', 'password' => 'a-new-password-1']], 'lstr_flash_error:m1', MemberStorageUnavailable::RESET_MESSAGE],
        ];
    }

    /** The table goes after everything's in place, as it would between page loads. */
    private static function scenario(string $layout, string $how, array $steps, array $memberA = []): array
    {
        return [
            'layout'  => $layout,
            'members' => [self::FAN_A + $memberA, self::KEEP, self::SUN],
            'steps'   => [
                ['do' => 'queue', 'changes' => ['name' => 'Asked For']],
                ['do' => 'reset_token'],
                ['do' => 'collective_token'],
                ['do' => 'signed_in'],
                ['do' => $how],
                ['do' => 'trace_from_here'],
                ...$steps,
            ],
        ];
    }

    /** @return array<string, string> Every flash the last step left. */
    private static function lastFlashes(array $r): array
    {
        $flashes = $r['flashes'];
        return (array) end($flashes);
    }

    private static function assertNothingLost(array $r, string $path, bool $tableGone): void
    {
        self::assertNull($r['error'], $path . ': nothing escaped as an error');
        self::assertCount(1, $r['queue'], $path . ': the queued request is still there');
        self::assertCount(1, $r['resets'], $path . ': so is the reset link');
        self::assertSame([['email' => 'a@x.test', 'used_at' => null]], $r['collective_tokens'], $path . ': and the Collective Update link');
        if ($tableGone) {
            self::assertNull($r['members'][1], $path . ': no table was made');
        } else {
            self::assertCount(2, $r['members'][1], $path . ': the old table under the blanked name was never touched');
        }
        self::assertSame(['sun@x.test'], array_column($r['members'][2], 'email'), $path . ': the other listing is untouched');
        self::assertSame([], $r['locks_held'], $path);
        foreach ($r['statements'] as $sql) {
            // The activity log may record a batch that did nothing.
            if (str_contains((string) $sql, 'lstr_activity_log')) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE)\b/i', (string) $sql, $path . ': nothing was written');
        }
    }

    public function testAMissingTableStopsEveryWriteBeforeItStarts(): void
    {
        foreach (['owned' => self::MISSING_OWNED, 'enth' => self::MISSING_ENTH] as $layout => $refusal) {
            $scenarios = [];
            foreach (self::writePaths($refusal) as $path => [$steps]) {
                $scenarios[$path] = self::scenario($layout, 'drop_member_table', $steps);
            }
            $paths   = self::writePaths($refusal);
            foreach ($this->runScenarios($scenarios) as $path => $r) {
                self::assertNothingLost($r, "{$layout}, {$path}", true);
                [, $key, $says] = $paths[$path];
                if ($key !== '') {
                    self::assertStringContainsString($says, (string) (self::lastFlashes($r)[$key] ?? ''), "{$layout}, {$path}: " . json_encode(self::lastFlashes($r)));
                }
            }
        }
    }

    public function testABlankTableNameStopsThemToo(): void
    {
        $paths     = self::writePaths(self::BLANK);
        $scenarios = [];
        foreach ($paths as $path => [$steps]) {
            $scenarios[$path] = self::scenario('owned', 'blank_member_table', $steps);
        }

        foreach ($this->runScenarios($scenarios) as $path => $r) {
            self::assertNothingLost($r, $path, false);
            [, $key, $says] = $paths[$path];
            if ($key !== '') {
                self::assertStringContainsString($says, (string) (self::lastFlashes($r)[$key] ?? ''), $path . ': ' . json_encode(self::lastFlashes($r)));
            }
        }
    }

    public function testThePendingRejectSkipsTheListingAndSaysSo(): void
    {
        $r = $this->runOne(self::scenario('owned', 'drop_member_table', [['do' => 'pending_reject']], ['status' => 'pending']));

        self::assertNothingLost($r, 'pending Reject', true);
        self::assertStringContainsString('Skipped 1 because their listing has no member table', (string) (self::lastFlashes($r)['lstr_flash_success'] ?? ''));
    }

    public function testABulkRejectSkipsOnlyTheListingWithNoTable(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [self::FAN_A, self::SUN],
            'steps'   => [
                ['do' => 'queue', 'changes' => ['name' => 'Asked For'], 'as' => 'moon'],
                ['do' => 'queue', 'listing' => 2, 'email' => 'sun@x.test', 'changes' => ['name' => 'Sun Asked'], 'as' => 'sun'],
                ['do' => 'drop_member_table'],
                ['do' => 'bulk_reject', 'ids' => ['moon', 'sun']],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame(['a@x.test'], array_column($r['queue'], 'member_email'), "only Sun's request went");
        $flash = (string) (self::lastFlashes($r)['lstr_flash_success'] ?? '');
        self::assertStringContainsString('Rejected 1 pending update.', $flash);
        self::assertStringContainsString("1 is for a listing with no member table, so nothing was changed and it's still in the queue.", $flash);
    }

    public function testARejectedRequestForADeletedListingStillGoes(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [self::FAN_A],
            'steps'   => [
                ['do' => 'queue', 'changes' => ['name' => 'Asked For']],
                ['do' => 'sql', 'sql' => 'DELETE FROM owned WHERE listingid = 1'],
                ['do' => 'reject'],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame([], $r['queue'], 'nothing is waiting on a listing that no longer exists');
    }

    /**
     * Collective Update with Moon's table gone. The fan is a member of both. Moon is named
     * as not done, whether it was chosen with Sun or alone, for an update or a deletion.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function collectiveScenarios(): array
    {
        $both = [self::FAN_A, ['listing' => 2] + self::FAN_A];
        $run  = static fn(array $members, array $post): array => [
            'layout'  => 'owned',
            'members' => $members,
            'steps'   => [
                ['do' => 'queue', 'changes' => ['name' => 'Asked For']],
                ['do' => 'reset_token'],
                ['do' => 'collective_token'],
                ['do' => 'drop_member_table'],
                ['do' => 'collective', 'post' => $post],
            ],
        ];

        return [
            'update, both chosen'   => $run($both, ['listing_ids' => ['1', '2'], 'name' => 'Renamed']),
            'delete, both chosen'   => $run($both, ['listing_ids' => ['1', '2'], 'delete_membership' => '1']),
            'update, Moon alone'    => $run($both, ['listing_ids' => ['1'], 'name' => 'Renamed']),
            'delete, Moon alone'    => $run($both, ['listing_ids' => ['1'], 'delete_membership' => '1']),
            'only ever a Moon fan'  => $run([self::FAN_A], ['listing_ids' => ['1'], 'name' => 'Renamed']),
        ];
    }

    public function testCollectiveUpdateNamesTheListingItCouldNotChange(): void
    {
        $results = $this->runScenarios(self::collectiveScenarios());
        $moon    = 'Moon FL (The Moon FL)';

        foreach ($results as $path => $r) {
            self::assertNull($r['error'], $path);
            self::assertCount(1, $r['queue'], $path . ': the request for the listing with no table is untouched');
            self::assertCount(1, $r['resets'], $path . ': and its reset link');
            self::assertNull($r['members'][1], $path);
        }

        // Chosen with Sun: Sun is done, and Moon is named, not dropped.
        $update = (string) (self::lastFlashes($results['update, both chosen'])['lstr_flash_success_html:collective_update'] ?? '');
        self::assertSame('Renamed', $results['update, both chosen']['members'][2][0]['name']);
        self::assertStringContainsString('Sun FL (The Sun FL)', $update);
        self::assertStringContainsString("The following listing(s) can&#039;t take changes right now, so nothing was changed there:</p><ul class=\"fl-success-list\"><li>{$moon}</li></ul>", $update);

        $delete = (string) (self::lastFlashes($results['delete, both chosen'])['lstr_flash_success_html:collective_update'] ?? '');
        self::assertSame([], $results['delete, both chosen']['members'][2], 'Sun membership deleted');
        self::assertStringContainsString('Membership deleted: Sun FL', $delete);
        self::assertStringContainsString("Can't be changed right now, so your membership is still there: {$moon}", $delete);

        // Chosen alone: refused, with Moon named and the link still unused.
        foreach (['update, Moon alone', 'delete, Moon alone', 'only ever a Moon fan'] as $path) {
            $r = $results[$path];
            self::assertSame(
                "These listings can't take changes right now, so nothing was changed: {$moon}. Please try again later.",
                self::lastFlashes($r)['lstr_flash_error:collective_update'] ?? null,
                $path,
            );
            self::assertSame([['email' => 'a@x.test', 'used_at' => null]], $r['collective_tokens'], $path . ': the link still works later');
        }
        self::assertSame('Fan A', $results['update, Moon alone']['members'][2][0]['name'], 'Sun was not chosen, so not changed');
    }

    /**
     * The whole trip, since the fan reads the page, not the flash: the form is opened, Moon's
     * table goes, the form is sent, and the embed is drawn from the address the controller
     * redirected to.
     */
    public function testTheCollectiveUpdatePageSaysWhatHappenedAfterTheRedirect(): void
    {
        $both = [self::FAN_A, ['listing' => 2] + self::FAN_A];
        $trip = static fn(array $members, array $post): array => [
            'layout'  => 'owned',
            'members' => $members,
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
                ['do' => 'drop_member_table'],
                ['do' => 'collective', 'post' => $post, 'keep_flashes' => true],
                ['do' => 'embed', 'embed' => 'collective-update', 'follow' => true],
                ['do' => 'embed', 'embed' => 'collective-update', 'follow' => true],
            ],
        ];

        $results = $this->runScenarios([
            'update, no other listing' => $trip([self::FAN_A], ['listing_ids' => ['1'], 'name' => 'Renamed']),
            'delete, no other listing' => $trip([self::FAN_A], ['listing_ids' => ['1'], 'delete_membership' => '1']),
            'update, Sun still there'  => $trip($both, ['listing_ids' => ['1'], 'name' => 'Renamed']),
            'update, both chosen'      => $trip($both, ['listing_ids' => ['1', '2'], 'name' => 'Renamed']),
            'delete, both chosen'      => $trip($both, ['listing_ids' => ['1', '2'], 'delete_membership' => '1']),
        ]);

        $moon    = 'Moon FL (The Moon FL)';
        $refusal = "<p class=\"fl-errors\">These listings can&#039;t take changes right now, so nothing was changed: {$moon}. Please try again later.</p>";
        $form    = 'name="_cu_token"';

        foreach ($results as $path => $r) {
            self::assertNull($r['error'], $path);
            self::assertStringContainsString($form, $r['embeds'][0]['html'], $path . ': the form opened while Moon still had its table');
        }

        foreach (['update, no other listing', 'delete, no other listing'] as $path) {
            [, $landed, $reloaded] = $results[$path]['embeds'];
            self::assertStringContainsString($refusal, $landed['html'], $path);
            self::assertStringNotContainsString('No active memberships', $landed['html'], $path);
            self::assertStringNotContainsString($form, $landed['html'], $path . ': nothing is left to fill in');
            self::assertSame([['email' => 'a@x.test', 'used_at' => null]], $results[$path]['collective_tokens'], $path . ': the link still works later');
            // The flash is spent, so a reload only knows what it can read.
            self::assertStringContainsString('No active memberships were found for your email address.', $reloaded['html'], $path);
            self::assertStringNotContainsString($refusal, $reloaded['html'], $path);
        }

        [, $landed] = $results['update, Sun still there']['embeds'];
        self::assertStringContainsString($refusal, $landed['html']);
        self::assertStringContainsString($form, $landed['html'], 'the form is still there for Sun');

        [, $landed] = $results['update, both chosen']['embeds'];
        self::assertStringContainsString('Sun FL (The Sun FL)', $landed['html']);
        self::assertStringContainsString("The following listing(s) can&#039;t take changes right now, so nothing was changed there:</p><ul class=\"fl-success-list\"><li>{$moon}</li></ul>", $landed['html']);

        [, $landed] = $results['delete, both chosen']['embeds'];
        self::assertStringContainsString('Membership deleted: Sun FL', $landed['html']);
        self::assertStringContainsString("Can't be changed right now, so your membership is still there: {$moon}", $landed['html']);
    }

    public function testTheQueueSaysWhyAndTheRequestWaits(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [self::FAN_A, self::SUN],
            'steps'   => [
                ['do' => 'queue', 'changes' => ['name' => 'Asked For'], 'as' => 'moon'],
                ['do' => 'queue', 'listing' => 2, 'email' => 'sun@x.test', 'changes' => ['name' => 'Sun Asked'], 'as' => 'sun'],
                ['do' => 'drop_member_table'],
                ['do' => 'apply_all', 'ids' => ['moon', 'sun']],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame(['no_table' => 1, 'applied' => 1], $r['tallies'][0], 'one waits, and the batch carries on to the other');
        self::assertSame(['a@x.test'], array_column($r['queue'], 'member_email'));
        self::assertSame('Sun Asked', $r['members'][2][0]['name']);
    }

    public function testKimKeepsWorkingBecauseItHasItsOwnTable(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [],
            'steps'   => [
                ['do' => 'kim_entry', 'as' => 'one', 'password' => 'one-password-1'],
                ['do' => 'drop_member_table'],
                ['do' => 'kim_sign_in', 'password' => 'one-password-1'],
                ['do' => 'kim_save', 'entries' => ['one'], 'post' => ['new_name' => 'Changed']],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame('Changed', $r['kim']['one']['name']);
    }

    public function testTheEmbedsSayItPlainly(): void
    {
        $plain = '<p class="fl-empty">Member information for this listing isn&#039;t available right now.</p>';
        $leftOver = ['luster_page_title' => 'Sun FL', 'luster_listing_title' => 'Sun FL', 'luster_listing_subject' => 'The Sun FL', 'luster_listing_url' => 'https://fans.test/fl_sun/', 'luster_description' => 'about the sun', 'luster_meta_description' => 'about the sun'];

        foreach (['missing' => 'drop_member_table', 'blank' => 'blank_member_table'] as $kind => $how) {
            $r = $this->runOne([
                'layout'  => 'owned',
                'members' => [self::FAN_A, self::SUN],
                'steps'   => [
                    ['do' => 'signed_in'],
                    ['do' => $how],
                    ['do' => 'embed', 'embed' => 'members'],
                    ['do' => 'embed', 'embed' => 'stats', 'vars' => $leftOver],
                    ['do' => 'embed', 'embed' => 'update'],
                ],
            ]);

            self::assertNull($r['error'], $kind);
            [$members, $stats, $update] = $r['embeds'];
            self::assertSame($plain, $members['html'], $kind);
            self::assertSame($plain, $stats['html'], $kind);

            // A page with two stats embeds: the second's values replace the first's,
            // even with nothing to count.
            self::assertSame('Moon FL', $stats['vars']['luster_page_title'], $kind);
            self::assertSame('Moon FL', $stats['vars']['luster_listing_title'], $kind);
            self::assertSame('The Moon FL', $stats['vars']['luster_listing_subject'], $kind);
            self::assertSame('https://fans.test/fl_moon/', $stats['vars']['luster_listing_url'], $kind);
            self::assertSame('', $stats['vars']['luster_description'], $kind);
            self::assertSame('A fanlisting for The Moon FL', $stats['vars']['luster_meta_description'], $kind);

            // The signed-in fan gets the sign-in form back, and no error page.
            self::assertStringContainsString('fl-form-signin', $update['html'], $kind);
            self::assertStringNotContainsString('Fan A', $update['html'], $kind);
            self::assertStringNotContainsString('Fatal', $update['html'], $kind);
        }
    }
}
