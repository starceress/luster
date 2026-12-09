<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What the Template Checker knows about every email: the tokens its sender fills, and
 the ones it always leaves empty.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Every email Luster sends, by its type (EmailTemplateRepo::TYPES).
 *
 * Each entry is written from the code that sends the email: the token builder it uses
 * (EmailTemplateRepo::buildTokens() and the others) and what the sender adds on top
 * (OwnerNotice's {admin_url}, {changes} and the names it groups by). An email fills
 * its tokens with one strtr() (EmailTemplateRepo::applyTokens()), so it has no blocks
 * and nothing else is ever filled.
 *
 * Some tokens are always empty in an email: its builder fills them, but its sender
 * never has anything to fill them with ({reset_url} in an owner's notice). Others are
 * also empty at the collective scope, where the site stands in for the listing and has
 * no subject.
 *
 * EmailCheckPlacementTest sends every email for real, from every place that sends it,
 * and compares. When a sender changes what it fills, change its entry here and raise
 * VERSION.
 */
final class EmailCatalog
{
    public const VERSION = 1;

    /** EmailTemplateRepo::buildTokens(): emails about a member, and about a code's donor as the fan. */
    private const MEMBER = [
        'fan_name', 'fan_email', 'fan_url', 'fan_country', 'fan_password', 'reset_url', 'listing_title', 'listing_subject',
        'listing_subject_or_title', 'listing_type', 'listing_url', 'listing_email', 'site_name', 'site_url', 'owner_name',
        'owner_email', 'join_url', 'update_url', 'form_url_join', 'form_url_update', 'form_url_reset',
    ];

    /** EmailTemplateRepo::buildAffiliateTokens(). */
    private const AFFILIATE = [
        'aff_name', 'aff_url', 'aff_email', 'aff_message', 'listing_title', 'listing_subject', 'listing_type', 'listing_url',
        'site_name', 'site_url', 'owner_name', 'owner_email',
    ];

    /** EmailTemplateRepo::buildAdoptionTokens(). */
    private const ADOPTION = [
        'applicant_name', 'applicant_email', 'applicant_url', 'applicant_message', 'listing_title', 'listing_subject',
        'listing_type', 'listing_url', 'site_name', 'site_url', 'owner_name', 'owner_email',
    ];

    /** EmailTemplateRepo::buildKimTokens(). */
    private const KIM = [
        'kim_name', 'kim_email', 'kim_url', 'kim_password', 'kim_update_url', 'reset_url', 'listing_title', 'listing_subject',
        'listing_subject_or_title', 'listing_type', 'listing_url', 'site_name', 'site_url', 'owner_name', 'owner_email',
    ];

    /** EmailTemplateRepo::buildCollectiveUpdateTokens(). */
    private const COLLECTIVE_UPDATE = ['verify_url', 'membership_list', 'site_name', 'site_url', 'owner_name', 'owner_email'];

    /**
     * Each email: [its builder's tokens, what its sender adds, the tokens it always
     * leaves empty, and the ones it also leaves empty at the collective scope].
     *
     * @var array<string, array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>}>
     */
    private const EMAILS = [
        // JoinController::submit(), and MemberController's Add Member saved as Pending.
        'join'               => [self::MEMBER, [], [], []],
        // ApprovalEmails, and Add Member saved as Approved: {reset_url} is the link to set a password.
        'approve'            => [self::MEMBER, [], ['fan_password'], []],
        // QueuedUpdateApplier, once a held update is approved. It gives no website or country.
        'update'             => [self::MEMBER, [], ['fan_password', 'reset_url', 'fan_url', 'fan_country'], []],
        // UpdateController and CollectiveUpdateController, deleting a membership: no website or country.
        'remove'             => [self::MEMBER, [], ['fan_password', 'reset_url', 'fan_url', 'fan_country'], []],
        // ResetController: {reset_url} is the reset link. It gives no website or country.
        'reset'              => [self::MEMBER, [], ['fan_password', 'fan_url', 'fan_country'], []],
        // OwnerNotice, from JoinController, UpdateController and CodesSubmitController.
        'notify_join'        => [self::MEMBER, ['admin_url'], ['fan_password', 'reset_url'], []],
        'notify_update'      => [self::MEMBER, ['admin_url', 'changes'], ['fan_password', 'reset_url'], []],
        // A code's donor gives a website ({fan_url}), but never a country.
        'notify_code'        => [self::MEMBER, ['admin_url'], ['fan_password', 'reset_url', 'fan_country'], ['listing_subject']],
        // GlobalCodesController::approve().
        'code_approved'      => [self::MEMBER, [], ['fan_password', 'reset_url', 'fan_country'], ['listing_subject']],
        // OwnerNotice::sendForEachAddress(), from KimUpdateController: one notice for several entries.
        'notify_kim_update'  => [self::KIM, ['changes'], ['kim_password', 'kim_update_url', 'reset_url', 'listing_title', 'listing_subject', 'listing_subject_or_title', 'listing_url'], []],
        // The same, from CollectiveUpdateController.
        'notify_coll_update' => [self::COLLECTIVE_UPDATE, ['fan_name', 'fan_email', 'changes'], ['verify_url', 'membership_list'], []],
        // AffiliateApplyController (OwnerNotice) and AffiliateController.
        'affiliate_applied'  => [self::AFFILIATE, ['admin_url'], [], ['listing_subject']],
        'affiliate_approved' => [self::AFFILIATE, [], [], ['listing_subject']],
        'affiliate_rejected' => [self::AFFILIATE, [], [], ['listing_subject']],
        // AdoptPublicController (both forms) and AdoptionAdminController.
        'adoption_applied'   => [self::ADOPTION, [], [], []],
        'adoption_approved'  => [self::ADOPTION, [], [], []],
        'adoption_rejected'  => [self::ADOPTION, [], [], []],
        // KimSignupController: to the fan, and the owner's notice.
        'kim_signup'         => [self::KIM, [], [], []],
        'kim_applied'        => [self::KIM, ['admin_url'], ['kim_password', 'reset_url'], []],
        // ApprovalEmails.
        'kim_approved'       => [self::KIM, [], ['kim_password'], []],
        // KimUpdateController.
        'kim_update'         => [self::KIM, [], ['kim_password', 'reset_url'], []],
        // KimResetController: one email for every entry, so the site stands in for the listing.
        'kim_reset'          => [self::KIM, [], ['kim_password', 'kim_url', 'listing_subject'], []],
        // CollectiveUpdateController.
        'collective_update'  => [self::COLLECTIVE_UPDATE, [], [], []],
        'collective_update_confirm' => [self::COLLECTIVE_UPDATE, [], ['verify_url'], []],
    ];

    private function __construct() {}

    /** @return list<string> every email type the catalog has */
    public static function types(): array
    {
        return array_keys(self::EMAILS);
    }

    /**
     * The tokens this email fills, as written ('{fan_name}'), or null for a type the
     * catalog doesn't have.
     *
     * @return list<string>|null
     */
    public static function tokens(string $type): ?array
    {
        $entry = self::EMAILS[$type] ?? null;
        if ($entry === null) {
            return null;
        }
        return array_map(
            static fn(string $name): string => '{' . $name . '}',
            array_values(array_unique([...$entry[0], ...$entry[1]])),
        );
    }

    /**
     * The tokens this email always leaves empty, as written: those of $tokens() its
     * sender never fills with anything, at the collective scope ($collective) or the
     * listing one.
     *
     * @return list<string>
     */
    public static function alwaysEmpty(string $type, bool $collective): array
    {
        $entry = self::EMAILS[$type] ?? null;
        if ($entry === null) {
            return [];
        }
        return array_map(
            static fn(string $name): string => '{' . $name . '}',
            array_values(array_unique([...$entry[2], ...($collective ? $entry[3] : [])])),
        );
    }
}
