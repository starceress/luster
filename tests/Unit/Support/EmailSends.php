<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

/**
 * How to make each email a template import can write go out for real, through
 * member-auth-harness.php's steps: a fan joining, an owner approving, a code being
 * donated, and so on. For the tests that send imported emails (RunsMemberAuthHarness).
 *
 * Each send is listing 1 ("Moon FL", subject "The Moon FL") or the collective.
 */
final class EmailSends
{
    public const FAN  = 'a@x.test';
    public const PASS = 'a-password-1';

    /**
     * Each email the import can write, at each scope it's offered, and the steps
     * that send it.
     *
     * @return array<string, array{type: string, scope: int, steps: list<array<string, mixed>>}>
     */
    public static function all(): array
    {
        $member   = ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS]];
        $pending  = ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS, 'status' => 'pending']];
        $signedIn = [$member, ['do' => 'signed_in']];
        $join     = ['do' => 'join', 'email' => 'new@x.test', 'post' => ['send_email' => '1']];

        return [
            'join'                          => ['type' => 'join', 'scope' => 0, 'steps' => [$join]],
            'approve'                       => ['type' => 'approve', 'scope' => 0, 'steps' => [$pending, ['do' => 'member_approve']]],
            // Luster's update email goes out when a held update is approved.
            'update'                        => ['type' => 'update', 'scope' => 0, 'steps' => [$member, ['do' => 'queue', 'changes' => ['name' => 'New Name']], ['do' => 'approve']]],
            'remove'                        => ['type' => 'remove', 'scope' => 0, 'steps' => [...$signedIn, ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'delete_membership' => '1']]]],
            'notify_join'                   => ['type' => 'notify_join', 'scope' => 0, 'steps' => [$join]],
            'notify_update'                 => ['type' => 'notify_update', 'scope' => 0, 'steps' => [...$signedIn, ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'new_name' => 'New Name']]]],
            'notify_code'                   => ['type' => 'notify_code', 'scope' => 0, 'steps' => [['do' => 'codes']]],
            'notify_code, collective'       => ['type' => 'notify_code', 'scope' => -1, 'steps' => [['do' => 'codes', 'listing' => 0]]],
            'code_approved'                 => ['type' => 'code_approved', 'scope' => 0, 'steps' => [['do' => 'codes'], ['do' => 'code_approve']]],
            'affiliate_applied'             => ['type' => 'affiliate_applied', 'scope' => 0, 'steps' => [['do' => 'affiliate']]],
            'affiliate_applied, collective' => ['type' => 'affiliate_applied', 'scope' => -1, 'steps' => [['do' => 'affiliate_collective']]],
            'affiliate_approved'            => ['type' => 'affiliate_approved', 'scope' => 0, 'steps' => [['do' => 'affiliate'], ['do' => 'affiliate_approve']]],
            'affiliate_approved, collective' => ['type' => 'affiliate_approved', 'scope' => -1, 'steps' => [['do' => 'affiliate_collective'], ['do' => 'affiliate_approve']]],
            'kim_applied'                   => ['type' => 'kim_applied', 'scope' => -1, 'steps' => [['do' => 'kim_signup']]],
            'kim_approved'                  => ['type' => 'kim_approved', 'scope' => -1, 'steps' => [['do' => 'kim_signup'], ['do' => 'kim_approve', 'entry' => 'signed_up']]],
        ];
    }

    /**
     * Every email Luster sends, at each scope it's sent from, and each other way the
     * same email goes out (an owner adding a fan sends the join email too): all() and
     * the rest. For the email check's placement test.
     *
     * @return array<string, array{type: string, scope: int, steps: list<array<string, mixed>>}>
     */
    public static function every(): array
    {
        $member    = ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS]];
        $kimEntry  = ['do' => 'kim_entry', 'as' => 'mine', 'name' => 'Fan A', 'password' => self::PASS, 'pending' => false, 'email' => self::FAN];
        $kimSave   = [$kimEntry, ['do' => 'kim_sign_in', 'password' => self::PASS], ['do' => 'kim_save', 'entries' => ['mine'], 'post' => ['new_name' => 'New Name']]];
        $collSave  = [$member, ['do' => 'collective_token'], ['do' => 'collective', 'post' => ['listing_ids' => ['1'], 'name' => 'New Name']]];

        return self::all() + [
            // Add Member: saved as Pending, the fan gets the join email; as Approved, the approval one.
            'join, added by the owner'      => ['type' => 'join', 'scope' => 0, 'steps' => [['do' => 'add', 'email' => 'new@x.test', 'post' => ['email_fan' => '1', 'status' => 'pending']]]],
            'approve, added by the owner'   => ['type' => 'approve', 'scope' => 0, 'steps' => [['do' => 'add', 'email' => 'new@x.test', 'post' => ['email_fan' => '1', 'status' => 'approved']]]],
            'remove, collective update'     => ['type' => 'remove', 'scope' => 0, 'steps' => [$member, ['do' => 'collective_token'], ['do' => 'collective', 'post' => ['listing_ids' => ['1'], 'delete_membership' => '1']]]],
            'reset'                         => ['type' => 'reset', 'scope' => 0, 'steps' => [$member, ['do' => 'reset_request']]],
            'notify_kim_update'             => ['type' => 'notify_kim_update', 'scope' => -1, 'steps' => $kimSave],
            'notify_coll_update'            => ['type' => 'notify_coll_update', 'scope' => -1, 'steps' => $collSave],
            'affiliate_rejected'            => ['type' => 'affiliate_rejected', 'scope' => 0, 'steps' => [['do' => 'affiliate'], ['do' => 'affiliate_reject']]],
            'affiliate_rejected, collective' => ['type' => 'affiliate_rejected', 'scope' => -1, 'steps' => [['do' => 'affiliate_collective'], ['do' => 'affiliate_reject']]],
            'code_approved, collective'     => ['type' => 'code_approved', 'scope' => -1, 'steps' => [['do' => 'codes', 'listing' => 0], ['do' => 'code_approve']]],
            'adoption_applied'              => ['type' => 'adoption_applied', 'scope' => -1, 'steps' => [['do' => 'adopt']]],
            'adoption_applied, collective form' => ['type' => 'adoption_applied', 'scope' => -1, 'steps' => [['do' => 'adopt_collective']]],
            'adoption_approved'             => ['type' => 'adoption_approved', 'scope' => -1, 'steps' => [['do' => 'adopt'], ['do' => 'adoption_approve']]],
            'adoption_rejected'             => ['type' => 'adoption_rejected', 'scope' => -1, 'steps' => [['do' => 'adopt'], ['do' => 'adoption_reject']]],
            'kim_signup'                    => ['type' => 'kim_signup', 'scope' => -1, 'steps' => [['do' => 'kim_signup']]],
            'kim_update'                    => ['type' => 'kim_update', 'scope' => -1, 'steps' => $kimSave],
            'kim_reset'                     => ['type' => 'kim_reset', 'scope' => -1, 'steps' => [$kimEntry, ['do' => 'kim_reset_request']]],
            'collective_update'             => ['type' => 'collective_update', 'scope' => -1, 'steps' => [$member, ['do' => 'collective_request', 'return_to' => 'https://fans.test/update.php']]],
            'collective_update_confirm'     => ['type' => 'collective_update_confirm', 'scope' => -1, 'steps' => $collSave],
        ];
    }

    /** The send for an email at a scope ("approve" at 0, "notify_code" at -1). */
    public static function for(string $type, int $scope): ?array
    {
        foreach (self::all() as $send) {
            if ($send['type'] === $type && $send['scope'] === $scope) {
                return $send;
            }
        }

        return null;
    }
}
