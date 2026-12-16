<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Who a Bulk Email goes to and what each of them gets. The preview and the send
 both come here, so the example the preview shows is the email that's sent.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\Mailer;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberRepo;

/**
 * The approved members of one listing, or of all of them, and their own copy of the
 * subject and message (docs/PLAN_bulk-email-preview-2026-12-15.md).
 *
 * All Listings sends one email per address (Star, S2): the same address in two
 * capitalisations is one person, and their listing tokens come from their listing that
 * comes first A to Z by subject, in the database's own order, as the Send To list shows
 * them (ListingRepo::getAll(): the lower id for two that sort the same).
 */
final class BulkEmailAudience
{
    /** The most one send goes to (one mail server connection each; see BulkEmailController). */
    public const MAX_RECIPIENTS = 500;

    /** Every token a Bulk Email fills, in the order the composer lists them. */
    public const TOKENS = [
        '{fan_name}', '{fan_email}', '{fan_url}', '{fan_country}', '{listing_title}', '{listing_subject}',
        '{listing_subject_or_title}', '{listing_type}', '{listing_url}', '{listing_email}', '{join_url}',
        '{update_url}', '{form_url_reset}', '{form_url_join}', '{form_url_update}', '{site_name}',
        '{owner_name}', '{owner_email}',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {}

    public static function for(Application $app): self
    {
        return new self($app->getDatabase(), $app->getConfig());
    }

    /**
     * The approved members a send goes to. `missing` is true when $listingId names a listing
     * that doesn't exist (deleted since the email was written): nobody, and the caller says so.
     *
     * @return array{recipients: array<string, array<string, string>>, label: string, missing: bool}
     *         Recipients keyed by lower-case address, in order.
     */
    public function collect(int $listingId): array
    {
        $listingRepo = new ListingRepo($this->db, $this->config);
        $memberRepo  = new MemberRepo($this->db, $this->config);
        $siteName    = (string) $this->config->get('site_name', 'Luster');

        if ($listingId > 0) {
            $listing = $listingRepo->getById($listingId);
            if ($listing === null) {
                return ['recipients' => [], 'label' => '', 'missing' => true];
            }
            $listings = [$listing];
            // As the composer's Send To names it: the subject, else the title.
            $label    = $listing->subject !== '' ? $listing->subject : $listing->title;
        } else {
            // A to Z as the database sorts it (accents and capitals by its own rules), then id.
            $listings = $listingRepo->getAll();
            $label    = $siteName;
        }

        $settingsRepo = new ListingSettingsRepo($this->db);
        $recipients   = [];
        foreach ($listings as $listing) {
            if (!$memberRepo->hasTable($listing->dbprefix)) {
                continue;
            }
            $embed    = $settingsRepo->getResolvedEmbedSettings((int) $listing->id);
            $formUrls = EmailTemplateRepo::buildTokens(
                listingName: '', listingUrl: $listing->url, siteName: '',
                formUrlJoin: (string) $embed['form_url_join'], formUrlUpdate: (string) $embed['form_url_update'], formUrlReset: (string) $embed['form_url_reset'],
            );
            $listingType = $settingsRepo->getPublicListingType($listing);
            foreach ($memberRepo->getApproved($listing->dbprefix) as $member) {
                $key = strtolower($member->email);
                if (isset($recipients[$key])) {
                    continue;
                }
                $recipients[$key] = [
                    'name'            => $member->name,
                    'email'           => $member->email,
                    'url'             => $member->url,
                    'country'         => $member->country,
                    'listing_id'      => (string) $listing->id,
                    'listing_title'   => $listing->title,
                    'listing_subject' => $listing->subject,
                    'listing_type'    => $listingType,
                    'listing_url'     => $listing->url,
                    'listing_email'   => $listing->email !== '' ? $listing->email : (string) $this->config->get('owner_email', ''),
                    'form_url_join'   => $formUrls['{join_url}'],
                    'form_url_update' => $formUrls['{update_url}'],
                    'form_url_reset'  => $formUrls['{form_url_reset}'],
                ];
            }
        }

        return ['recipients' => $recipients, 'label' => $label, 'missing' => false];
    }

    /**
     * $text with every token filled for this recipient, in one pass
     * (EmailTemplateRepo::applyTokens()), so a value that looks like a token is sent as it's written.
     *
     * @param array<string, string> $recipient
     */
    public function personalize(string $text, array $recipient): string
    {
        return EmailTemplateRepo::applyTokens($text, [
            '{fan_name}'                 => $recipient['name'],
            '{fan_email}'                => $recipient['email'],
            '{fan_url}'                  => $recipient['url'],
            '{fan_country}'              => $recipient['country'],
            '{listing_title}'            => $recipient['listing_title'],
            '{listing_subject}'          => $recipient['listing_subject'],
            '{listing_subject_or_title}' => EmailTemplateRepo::subjectOrTitle($recipient['listing_subject'], $recipient['listing_title']),
            '{listing_type}'             => ListingTypeWords::publicWord($recipient['listing_type'] ?? 'listing'),
            '{listing_url}'              => $recipient['listing_url'],
            '{listing_email}'            => $recipient['listing_email'] ?? '',
            '{join_url}'                 => $recipient['form_url_join'] ?? '',
            '{update_url}'               => $recipient['form_url_update'] ?? '',
            '{form_url_reset}'           => $recipient['form_url_reset'] ?? '',
            '{form_url_join}'            => $recipient['form_url_join'] ?? '',
            '{form_url_update}'          => $recipient['form_url_update'] ?? '',
            '{site_name}'                => (string) $this->config->get('site_name', 'Luster'),
            '{owner_name}'               => (string) $this->config->get('owner_name', ''),
            '{owner_email}'              => (string) $this->config->get('owner_email', ''),
        ]);
    }

    /**
     * The subject exactly as it's sent: filled in, then cleaned the way Mailer cleans a header,
     * then trimmed as PHPMailer trims it. The preview shows this, the fingerprint hashes it,
     * and Mailer is given it.
     *
     * @param array<string, string> $recipient
     */
    public function subjectFor(array $recipient, string $subject): string
    {
        return trim(Mailer::cleanHeader($this->personalize($subject, $recipient)));
    }

    /**
     * Anything written like a token that Luster doesn't fill, in the order it first appears
     * (the subject first), each once: it would be sent as typed.
     *
     * @return list<string>
     */
    public static function unknownTokens(string $subject, string $body): array
    {
        preg_match_all('/\{[a-z_]+\}/', $subject . "\n" . $body, $m);

        return array_values(array_unique(array_diff($m[0], self::TOKENS)));
    }

    /**
     * One hash over every recipient's address and their finished subject and message, so the
     * send can tell whether anything changed since the preview: a member approved or removed, a
     * fan's details, a listing deleted, or the listing, site or owner settings.
     *
     * @param array<string, array<string, string>> $recipients
     */
    public function fingerprint(array $recipients, string $subject, string $body): string
    {
        $context = hash_init('sha256');
        foreach ($recipients as $recipient) {
            hash_update($context, json_encode([
                $recipient['email'],
                $this->subjectFor($recipient, $subject),
                $this->personalize($body, $recipient),
            ], JSON_THROW_ON_ERROR) . "\n");
        }

        return hash_final($context);
    }
}
