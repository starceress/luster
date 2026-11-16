<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * {admin_url} in the five owner notices Fanatically linked to its admin: the Luster
 * admin page where the thing the notice is about is waiting, for its listing or the
 * collective. Built from Luster's own address, install folder included. Through the
 * real public forms, with mail captured.
 */
final class OwnerNoticeAdminLinkTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN  = 'a@x.test';
    private const PASS = 'a-password-1';
    private const APP  = 'https://fans.test/luster';

    /**
     * @dataProvider notices
     * @param list<array<string, mixed>> $steps
     */
    public function testEachNoticeLinksToWhereItsThingIsWaiting(string $type, int $scope, array $steps, string $path, bool $reviewOn = false): void
    {
        $r = $this->runOne([
            'layout'        => 'owned',
            'owner_notices' => true,
            'owner_email'   => 'contact@x.test',
            'app_url'       => self::APP . '/',
            'queue_updates' => $reviewOn,
            'steps'         => [
                ['do' => 'admin_user'],
                ['do' => 'template', 'scope' => $scope, 'type' => $type, 'subject' => 'Notice', 'body' => 'Look: {admin_url} :end'],
                ...$steps,
                // What's really waiting, so a link to waiting members is never to an empty page.
                ['do' => 'read', 'sql' => 'SELECT COUNT(*) AS n FROM lstr_pending_updates'],
            ],
        ]);

        self::assertNull($r['error'], $type);
        self::assertStringContainsString('Look: ' . self::APP . $path . ' :end', (string) $r['mail'], $type);
        if ($type === 'notify_update') {
            $linksToWaiting = str_ends_with($path, '&status=pending');
            self::assertSame($linksToWaiting ? 1 : 0, (int) $r['reads'][0][0]['n'], $type . ': held updates waiting');
        }
    }

    /** @return array<string, array{0: string, 1: int, 2: list<array<string, mixed>>, 3: string, 4?: bool}> */
    public static function notices(): array
    {
        $member   = ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS]];
        $signedIn = [$member, ['do' => 'signed_in']];
        $rename   = ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'new_name' => 'New Name']];
        $password = ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'new_password' => 'a-different-pw-2', 'new_password_confirm' => 'a-different-pw-2']];
        $remove   = ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'delete_membership' => '1']];
        $waiting  = '/admin/members?listing_id=1&status=pending';
        $all      = '/admin/members?listing_id=1&status=all';

        return [
            'new member'              => ['notify_join', 0, [['do' => 'join', 'email' => 'new@x.test']], $waiting],
            // An update links to the waiting members only when it's held for approval.
            'member update, held'     => ['notify_update', 0, [...$signedIn, $rename], $waiting, true],
            'member update, saved'    => ['notify_update', 0, [...$signedIn, $rename], $all],
            'password only, held on'  => ['notify_update', 0, [...$signedIn, $password], $all, true],
            'removal'                 => ['notify_update', 0, [...$signedIn, $remove], $all, true],
            'code donation'           => ['notify_code', 0, [['do' => 'codes']], '/admin/codes?listing_id=1&tab=pending'],
            'collective code'         => ['notify_code', -1, [['do' => 'codes', 'listing' => 0]], '/admin/codes?collective=1&tab=pending'],
            'affiliate application'   => ['affiliate_applied', 0, [['do' => 'affiliate']], '/admin/affiliates?tab=pending&scope=1'],
            'collective affiliate'    => ['affiliate_applied', -1, [['do' => 'affiliate_collective']], '/admin/affiliates?tab=pending&scope=collective'],
            'KIM sign-up'             => ['kim_applied', -1, [['do' => 'kim_signup']], '/admin/kim?listing_id=1&tab=pending'],
        ];
    }

    /**
     * Only those five: another owner notice (an adoption application) and a fan's own
     * email leave {admin_url} as it's written.
     */
    public function testNoOtherEmailGetsAnAdminLink(): void
    {
        $r = $this->runOne([
            'layout'        => 'owned',
            'owner_notices' => true,
            'owner_email'   => 'contact@x.test',
            'steps'         => [
                ['do' => 'admin_user'],
                ['do' => 'template', 'scope' => -1, 'type' => 'adoption_applied', 'subject' => 'Adoption', 'body' => 'Notice: {admin_url}'],
                ['do' => 'template', 'scope' => 0, 'type' => 'join', 'subject' => 'Welcome', 'body' => 'Fan: {admin_url}'],
                ['do' => 'adopt'],
                ['do' => 'join', 'email' => 'new@x.test', 'post' => ['send_email' => '1']],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertStringContainsString('Notice: {admin_url}', (string) $r['mail']);
        self::assertStringContainsString('Fan: {admin_url}', (string) $r['mail']);
    }
}
