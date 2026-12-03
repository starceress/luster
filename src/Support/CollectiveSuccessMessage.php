<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The message a fan sees after one of the collective's own forms worked: the
 owner's Collective Success Message (Collective Templates), else Luster's built-in
 message for that moment. Every collective form's real path and its fake success
 (the spam trap, a rate-limited reset request) go through here, so both show the
 same words.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Repositories\SiteSettingsRepo;

/**
 * Draws the Collective Success Message for one moment (SuccessRenderer::COLLECTIVE_ACTIONS).
 * A listing's forms use ListingSuccessMessage instead, and never this one.
 */
final class CollectiveSuccessMessage
{
    /** The Collective Templates setting it's saved in. */
    public const KEY = 'collective_success_template';

    public function __construct(private readonly SiteSettingsRepo $site) {}

    /**
     * A blank or missing message is Luster's built-in one; a saved message whose part
     * for this moment draws nothing gets that moment's built-in one (SuccessRenderer).
     *
     * @param array<string, string> $context plain text the form has (the sender's name ...), escaped
     * @param array<string, string> $html    markup Luster built itself; keys end in _html
     */
    public function render(string $action, array $context = [], array $html = []): string
    {
        $saved = (string) ($this->site->get(self::KEY) ?? '');

        return SuccessRenderer::render(trim($saved) === '' ? '' : $saved, $action, $context, $html);
    }
}
