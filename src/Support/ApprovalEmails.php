<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Everything that happens when a member or a KIM entry is approved: the change
 itself, the set-password link, and the email. Every way of approving someone
 comes through here, so they can't disagree about any of it.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Addons\Kim\KimMember;
use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimPageLink;
use Luster\Addons\Kim\KimPasswordResetRepo;
use Luster\Core\Application;
use Luster\Core\Mailer;
use Luster\Models\Listing;
use Luster\Models\Member;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FanPasswordResetRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * An email and a link only go out when someone really became approved, so a repeat
 * click sends nothing.
 *
 * A link is only made when the email will use it and there's a Reset page to send it
 * to. "A Reset page" means one the owner set: a listing's homepage or a guessed
 * filename has no reset form on it, so a link there would look fine and do nothing.
 * The address comes only from those saved settings, never from a request.
 *
 * Members: the approval and the link happen under the address's lock, and the mail
 * goes out after it's let go, because the lock's rule is no mail inside.
 * KIM: the approval and the link are one transaction with the entry locked.
 */
final class ApprovalEmails
{
    /** Three days, because an approval email may not be opened straight away. A requested reset stays at an hour. */
    public const LINK_SECONDS = 259200;

    public const SENT     = 'sent';
    public const DISABLED = 'disabled';
    public const FAILED   = 'failed';
    public const NONE     = 'none';

    public function __construct(private readonly Application $app) {}

    public static function for(Application $app): self
    {
        return new self($app);
    }

    /** What a batch adds to its message when some of the emails didn't go. */
    public static function failureNote(int $failed): string
    {
        return match (true) {
            $failed === 0 => '',
            $failed === 1 => " 1 approval email couldn't be sent.",
            default       => " {$failed} approval emails couldn't be sent.",
        };
    }

    /**
     * Approves a member who isn't approved yet, and emails them.
     *
     * @return array{changed: bool, member: ?Member, mail: string}
     * @throws MemberAddressBusy if the address is locked. Nothing changed.
     */
    public function approveMember(Listing $listing, string $email): array
    {
        $prepared = $this->app->getMemberAddressLock()->run(
            [[$listing->id, $email]],
            fn(): ?array => $this->approveAndIssue($listing, $email),
        );

        return $this->deliver($listing, $prepared);
    }

    /**
     * The half of approving that belongs under the lock, for a caller already holding
     * it. Pass what this returns to deliver() once the lock's let go.
     *
     * @return array{member: Member, link: string}|null Null when nobody became approved.
     */
    public function approveAndIssue(Listing $listing, string $email): ?array
    {
        $members = new MemberRepo($this->app->getDatabase(), $this->app->getConfig());
        if (!$members->approveIfNotApproved($listing->dbprefix, $email)) {
            return null;
        }

        $member = $members->getByEmail($listing->dbprefix, $email);

        return $member === null ? null : $this->memberAddedApproved($listing, $member);
    }

    /**
     * For a member saved as approved in the first place, who has no change of state
     * to detect. Called under the lock the insert is in.
     *
     * @return array{member: Member, link: string}
     */
    public function memberAddedApproved(Listing $listing, Member $member): array
    {
        return ['member' => $member, 'link' => $this->issueMemberLink($listing, $member->email)];
    }

    /**
     * @param array{member: Member, link: string}|null $prepared
     * @return array{changed: bool, member: ?Member, mail: string}
     */
    public function deliver(Listing $listing, ?array $prepared): array
    {
        if ($prepared === null) {
            return ['changed' => false, 'member' => null, 'mail' => self::NONE];
        }

        return [
            'changed' => true,
            'member'  => $prepared['member'],
            'mail'    => $this->mailMember($listing, $prepared['member'], $prepared['link']),
        ];
    }

    /**
     * Approves a pending KIM entry and emails them. The approval and its link land
     * together or not at all.
     *
     * @return array{changed: bool, member: ?KimMember, mail: string}
     * @throws \Throwable if the save fails. Nothing changed.
     */
    public function approveKim(int $entryId): array
    {
        $db      = $this->app->getDatabase();
        $entries = new KimMemberRepo($db);

        $db->beginTransaction();
        try {
            $entry = $entries->lockById($entryId);
            if ($entry === null || !$entry->pending || !$entries->approveIfPending($entryId)) {
                $db->rollBack();
                return ['changed' => false, 'member' => null, 'mail' => self::NONE];
            }
            $link = $this->issueKimLink($entry);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return ['changed' => true, 'member' => $entry, 'mail' => $this->mailKim($entry, $link)];
    }

    /** A link that can't be made leaves the approval standing, and the email says nothing about one. */
    private function issueMemberLink(Listing $listing, string $email): string
    {
        try {
            $db = $this->app->getDatabase();
            if (!$this->emailUsesLink((new EmailTemplateRepo($db))->effective($listing->id, EmailTemplateRepo::TYPE_APPROVE))) {
                return '';
            }

            $page = $this->memberResetPage($listing);
            if ($page === '') {
                return '';
            }

            $rawToken = bin2hex(random_bytes(32));
            $resets   = new FanPasswordResetRepo($db);
            $resets->deleteByEmail($listing->id, $email);
            $resets->create($listing->id, $email, hash('sha256', $rawToken), $db->expiresIn(self::LINK_SECONDS));

            return self::withToken($page, $rawToken);
        } catch (\Throwable $e) {
            error_log('[Luster] Approval: making a password link for ' . $email . ' failed: ' . $e->getMessage());
            return '';
        }
    }

    /** Runs inside approveKim()'s transaction, so a failure here undoes the approval too. */
    private function issueKimLink(KimMember $entry): string
    {
        $db = $this->app->getDatabase();
        if (!$this->emailUsesLink((new EmailTemplateRepo($db))->effective($entry->fanlistingId, EmailTemplateRepo::TYPE_KIM_APPROVED))) {
            return '';
        }

        $page = $this->kimResetPage();
        if ($page === '') {
            return '';
        }

        return self::withToken($page, (new KimPasswordResetRepo($db))->issueWithinTransaction($entry->id, self::LINK_SECONDS));
    }

    /** @param array{subject: string, body: string, builtIn: bool} $template */
    private function emailUsesLink(array $template): bool
    {
        return $template['subject'] !== '' && str_contains($template['subject'] . $template['body'], '{reset_url}');
    }

    /** The listing's own Reset page or the site-wide one, or '' when neither was set. */
    private function memberResetPage(Listing $listing): string
    {
        $db       = $this->app->getDatabase();
        $override = trim((string) ((new ListingSettingsRepo($db))->getEmbedSettings($listing->id)['form_url_reset'] ?? ''));
        $global   = trim((string) ((new SiteSettingsRepo($db))->getGlobalFormUrls()['global_form_url_reset'] ?? ''));
        if ($override === '' && $global === '') {
            return '';
        }

        return self::usable(ListingFormUrlResolver::resolve($override, $listing->url, $global));
    }

    /** The saved KIM Reset page, or '' when none was set. */
    private function kimResetPage(): string
    {
        $saved = trim((string) (new SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_reset'));
        if ($saved === '') {
            return '';
        }

        return self::usable(KimPageLink::address($saved, $this->siteUrl()));
    }

    private function siteUrl(): string
    {
        $siteUrl = (string) $this->app->getConfig()->get('site_url', '');

        return $siteUrl !== '' ? $siteUrl : $this->app->getBaseUrl();
    }

    /** A link goes in an email, so it has to be a whole web address. */
    private static function usable(string $address): string
    {
        return preg_match('#^https?://[^/\s]#i', $address) === 1 ? $address : '';
    }

    /** Ahead of any #anchor, because a browser never sends what's after the # to the server. */
    private static function withToken(string $page, string $rawToken): string
    {
        [$address, $anchor] = explode('#', $page, 2) + [1 => null];

        return $address . (str_contains($address, '?') ? '&' : '?') . 'token=' . urlencode($rawToken)
            . ($anchor === null ? '' : '#' . $anchor);
    }

    private function mailMember(Listing $listing, Member $member, string $link): string
    {
        try {
            $db       = $this->app->getDatabase();
            $config   = $this->app->getConfig();
            $settings = new ListingSettingsRepo($db);
            $emails   = new EmailTemplateRepo($db);
            $embed    = $settings->getResolvedEmbedSettings($listing->id);

            $template = $emails->effective($listing->id, EmailTemplateRepo::TYPE_APPROVE);
            if ($template['subject'] === '') {
                return self::DISABLED;
            }

            $tokens = EmailTemplateRepo::buildTokens(
                listingName:    $listing->title,
                listingUrl:     $listing->url,
                siteName:       (string) $config->get('site_name', 'Luster'),
                listingSubject: $listing->subject,
                ownerName:      (string) $config->get('owner_name', ''),
                ownerEmail:     (string) $config->get('owner_email', ''),
                fanName:        $member->name,
                fanEmail:       $member->email,
                fanUrl:         $member->url,
                fanCountry:     $member->country,
                // A customized email that asks for this with no link to give still gets the page's address.
                resetUrl:       $link !== '' ? $link : ListingFormUrlResolver::resolve(
                    (string) ($embed['form_url_reset'] ?? ''),
                    $listing->url,
                    $settings->getGlobalFormUrlDefaults()['form_url_reset'],
                ),
                listingEmail:   $listing->email,
                formUrlJoin:    (string) $embed['form_url_join'],
                formUrlUpdate:  (string) $embed['form_url_update'],
                formUrlReset:   (string) $embed['form_url_reset'],
                listingType:    $settings->getListingType($listing->id),
            );

            return $this->send($member->email, $member->name, EmailTemplateRepo::TYPE_APPROVE, $template, $link, $tokens);
        } catch (\Throwable $e) {
            error_log('[Luster] Approve email failed for ' . $member->email . ': ' . $e->getMessage());
            return self::FAILED;
        }
    }

    private function mailKim(KimMember $entry, string $link): string
    {
        try {
            $db       = $this->app->getDatabase();
            $config   = $this->app->getConfig();
            $emails   = new EmailTemplateRepo($db);
            $listing  = (new ListingRepo($db, $config))->getById($entry->fanlistingId);

            $template = $emails->effective($entry->fanlistingId, EmailTemplateRepo::TYPE_KIM_APPROVED);
            if ($template['subject'] === '') {
                return self::DISABLED;
            }

            $tokens = EmailTemplateRepo::buildKimTokens(
                listingName:    $listing?->title ?? '',
                listingUrl:     $listing?->url   ?? '',
                siteName:       (string) $config->get('site_name', ''),
                ownerName:      (string) $config->get('owner_name', ''),
                ownerEmail:     (string) $config->get('owner_email', ''),
                kimName:        $entry->name,
                kimEmail:       $entry->email,
                kimUrl:         $entry->url,
                resetUrl:       $link,
                listingSubject: $listing?->subject ?? '',
                listingType:    $listing !== null ? (new ListingSettingsRepo($db))->getListingType($entry->fanlistingId) : 'listing',
                kimUpdateUrl:   KimPageLink::address(
                    (new SiteSettingsRepo($db))->get('kim_url_update') ?: 'kim-update.php',
                    ((string) $config->get('site_url', '')) ?: (string) $config->get('app_url', ''),
                ),
            );

            return $this->send($entry->email, $entry->name, EmailTemplateRepo::TYPE_KIM_APPROVED, $template, $link, $tokens);
        } catch (\Throwable $e) {
            error_log('[Luster] KIM approve email failed for ' . $entry->email . ': ' . $e->getMessage());
            return self::FAILED;
        }
    }

    /**
     * Luster's own email only offers a link when there is one. An email the owner
     * wrote is sent as they wrote it.
     *
     * @param array{subject: string, body: string, builtIn: bool} $template
     * @param array<string, string> $tokens
     */
    private function send(string $to, string $name, string $type, array $template, string $link, array $tokens): string
    {
        $body = $template['builtIn'] && $link === '' ? EmailTemplateRepo::builtInWithoutResetLink($type) : $template['body'];

        (new Mailer($this->app->getConfig()))->send(
            $to,
            $name,
            EmailTemplateRepo::applyTokens($template['subject'], $tokens),
            EmailTemplateRepo::applyTokens($body, $tokens),
        );

        return self::SENT;
    }
}
