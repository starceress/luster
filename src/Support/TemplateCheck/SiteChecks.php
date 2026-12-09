<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Checks one template box or email of this site, with what the database says about
 it: the listing's fields and Country, the Global templates it hands on to, and
 what was saved last.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\RulesRepo;
use Luster\Core\Application;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ListingTemplateBoxes;

/**
 * The Template Checker for this site's own boxes: the Check button
 * (TemplateCheckController) and the line after a save (AfterSave) both go through
 * here, so they read the same things.
 *
 * Each method takes a box's setting key and its text as it is now, and reads the
 * rest: the saved text (what's new is new since then), the listing's fields and
 * Country, and the Global template or Join Rules an empty listing box hands on to.
 */
final class SiteChecks
{
    /** A listing's own template boxes (Templates tab), by setting key; each Global one is 'listing_default_' . key. */
    public const LISTING_KEYS = [
        'members_template', 'stats_template', 'affiliates_section_template', 'codes_template',
        'newsfeed_template', 'success_template', 'join_form_template', 'update_form_template',
        'reset_form_template', 'contact_form_template', 'codes_submit_form_template',
        'affiliate_apply_form_template',
    ];

    /** The Join Rules boxes' key, on a listing and on the Global Rules Template. */
    public const RULES = 'rules_body';

    public function __construct(private readonly Application $app) {}

    /** Whether the Join Rules add-on is on (its pages and table are there). */
    public function rulesOn(): bool
    {
        return $this->app->isAddonInstalled('Rules');
    }

    /**
     * A box on one listing's Templates tab (or its Join Rules): its own text, then the
     * Global template (the Global rules), then Luster's own. Null when the listing isn't
     * there.
     *
     * @throws \InvalidArgumentException for a key that isn't one of a listing's boxes
     */
    public function listing(int $listingId, string $key, string $text): ?CheckReport
    {
        $this->listingKey($key);

        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();
        if ($listingId <= 0 || (new ListingRepo($db, $config))->getById($listingId) === null) {
            return null;
        }

        $settings = new ListingSettingsRepo($db);
        $globals  = (new SiteSettingsRepo($db))->getGlobalTemplates();
        $handOn   = [];
        foreach (self::LISTING_KEYS as $own) {
            $handOn[$own] = $globals['listing_default_' . $own] ?? null;
        }
        if ($key === self::RULES) {
            $handOn[self::RULES] = $this->rulesHandOn($listingId);
        }

        $context = CheckContext::forListing(
            $listingId,
            (new FieldRepo($db, $config))->getFieldsForListing($listingId),
            (bool) $settings->getEmbedSettings($listingId)['country_field_enabled'],
            $handOn,
        );

        $saved = match ($key) {
            self::RULES        => (new RulesRepo($db))->getForListing($listingId)?->body,
            'codes_template'   => $settings->getCodesTemplate($listingId),
            'success_template' => $settings->getSuccessTemplate($listingId),
            default            => $settings->getTemplates($listingId)[$key] ?? null,
        };
        // Save stores some boxes as nothing (ListingTemplateBoxes::stored()): such a box is
        // checked as the empty box it becomes, so Check never passes text that saving swaps
        // for the Global template.
        $checked = $text;
        $sameAs  = null;
        if ($key !== self::RULES && trim($text) !== ''
            && ListingTemplateBoxes::stored($key, $text, $saved, $handOn[$key], false) === null) {
            $checked = '';
            $sameAs  = ListingTemplateBoxes::sameText($text, (string) ListingTemplateBoxes::builtIn($key))
                ? 'Luster\'s built-in template'
                : 'the Global template';
        }

        // The editor shows an old built-in Members template as the template it hands on to
        // (ListingSettingsRepo::isLegacyMembersTemplate()), so that's what was saved, as far
        // as the box goes.
        if ($key === 'members_template' && ListingSettingsRepo::isLegacyMembersTemplate($saved)) {
            $saved = null;
        }

        $report = TemplateCheck::run($key, $checked, $context, $saved);
        return $sameAs === null ? $report : new CheckReport($report->source, self::emptiedNote($report->note, $sameAs), $report->findings);
    }

    /** An empty box's note (TemplateCheck::run()) for a box that saving leaves empty, since it's the same as $sameAs. */
    private static function emptiedNote(string $note, string $sameAs): string
    {
        $because = 'Saving leaves this box empty, because it\'s the same as ' . $sameAs;
        foreach ([
            'This box and the Global one are empty, so ' => $because . ', and the Global one is empty, so ',
            'This box is empty, so '                     => $because . ', so ',
        ] as $empty => $emptied) {
            if (str_starts_with($note, $empty)) {
                return $emptied . substr($note, strlen($empty));
            }
        }
        return $note;
    }

    /**
     * A box on Global Templates ('listing_default_' . a listing key), or the Global Join
     * Rules (RULES): its own text, then Luster's own.
     *
     * @throws \InvalidArgumentException for any other key
     */
    public function global(string $key, string $text): CheckReport
    {
        $this->listingKey(match (true) {
            $key === self::RULES                     => $key,
            str_starts_with($key, 'listing_default_') => substr($key, strlen('listing_default_')),
            default                                  => '',
        });

        $db      = $this->app->getDatabase();
        $settings = new SiteSettingsRepo($db);
        $saved    = $key === self::RULES ? $settings->get('rules_global_body') : $settings->getGlobalTemplates()[$key] ?? null;
        if ($key === 'listing_default_members_template' && ListingSettingsRepo::isLegacyMembersTemplate($saved)) {
            $saved = null;
        }

        // Every listing's fields, as one list: what depends on the listing is said for any of them.
        $anyFields = array_merge(...array_values((new FieldRepo($db, $this->app->getConfig()))->getAllFields()));
        return TemplateCheck::run($key, $text, CheckContext::forGlobal($anyFields), $saved);
    }

    /**
     * A box on Collective Templates: its own text, then Luster's own.
     *
     * @throws \InvalidArgumentException for a key that isn't one of its boxes
     */
    public function collective(string $key, string $text): CheckReport
    {
        $saved = (new SiteSettingsRepo($this->app->getDatabase()))->get($key);
        return TemplateCheck::run($key, $text, CheckContext::forCollective(), $saved);
    }

    /**
     * An email on the Emails page, as it is in the editor: the email that goes out
     * instead of it (EmailCheck), with the Global email a listing's own hands on to.
     * $scope is the page's: CheckContext::LISTING (with $listingId), GLOBAL or
     * COLLECTIVE. Null when the listing isn't there.
     *
     * @param array{subject: string, body: string, enabled: bool} $email
     * @throws \InvalidArgumentException for an email the scope doesn't have
     */
    public function email(string $scope, int $listingId, string $type, array $email): ?EmailReport
    {
        $db = $this->app->getDatabase();
        $id = match ($scope) {
            CheckContext::GLOBAL     => 0,
            CheckContext::COLLECTIVE => EmailTemplateRepo::COLLECTIVE_ID,
            default                  => $listingId,
        };
        if ($scope === CheckContext::LISTING
            && ($listingId <= 0 || (new ListingRepo($db, $this->app->getConfig()))->getById($listingId) === null)) {
            return null;
        }

        $emails = new EmailTemplateRepo($db);
        $row    = static fn(?object $saved): ?array => $saved === null ? null : [
            'subject' => (string) $saved->subject,
            'body'    => (string) $saved->body,
            'enabled' => (bool) $saved->enabled,
        ];

        return EmailCheck::run(
            $type,
            $scope,
            $email,
            $scope === CheckContext::LISTING ? $row($emails->getGlobal($type)) : null,
            $row($emails->get($id, $type)),
        );
    }

    /** Refuses a key that isn't one of a listing's boxes (the Join Rules only while their add-on is on). */
    private function listingKey(string $key): void
    {
        if ($key === self::RULES ? !$this->rulesOn() : !in_array($key, self::LISTING_KEYS, true)) {
            throw new \InvalidArgumentException(sprintf('"%s" isn\'t a template box here.', $key));
        }
    }

    /**
     * The Global Join Rules a listing shows when its own rules box is empty: custom rules
     * without text count as off (ActiveRules::pick()), and a listing that's off shows the
     * Global rules only while every listing has rules.
     */
    private function rulesHandOn(int $listingId): ?string
    {
        if (ActiveRules::modeFrom(new SiteSettingsRepo($this->app->getDatabase())) !== ActiveRules::MODE_EVERY_LISTING) {
            return null;
        }
        return ActiveRules::for($this->app)->globalRules($listingId)?->body;
    }
}
