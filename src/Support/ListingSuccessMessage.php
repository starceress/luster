<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The message a fan sees after a listing's public form worked: the listing's own
 Success Message, else the Global one, else Luster's built-in message for that
 moment. Every listing form's real path and its fake success (the spam trap, a
 rate-limited reset request) go through here, so both show the same words.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Models\Listing;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Draws a listing's Success Message for one moment (SuccessRenderer::LISTING_ACTIONS).
 * The collective's forms have no listing and don't use this.
 */
final class ListingSuccessMessage
{
    /** The Global Templates setting every listing without its own message uses. */
    public const GLOBAL_KEY = 'listing_default_success_template';

    public function __construct(
        private readonly ListingSettingsRepo $settings,
        private readonly SiteSettingsRepo $site,
    ) {}

    /**
     * The listing's title and address are always filled in, so a token means the
     * same on every path; $context adds what the form has (the name on Join).
     *
     * @param array<string, string> $context
     */
    public function render(Listing $listing, string $action, array $context = []): string
    {
        $template = ListingTemplateResolver::resolve(
            $this->settings->getSuccessTemplate($listing->id),
            $this->site->get(self::GLOBAL_KEY),
            '',
        );

        return SuccessRenderer::render(
            $template['should_render_template'] ? $template['value'] : '',
            $action,
            array_merge($context, [
                'listing_title' => $listing->title,
                'listing_url'   => $listing->url,
            ]),
        );
    }
}
