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
        $saved = $this->saved();

        return SuccessRenderer::render(trim($saved) === '' ? '' : $saved, $action, $context, $html);
    }

    /** The saved message as it is ('' when there's none), for a caller that draws it later (drawWithChanges()). */
    public function saved(): string
    {
        return (string) ($this->site->get(self::KEY) ?? '');
    }

    /**
     * render() for the collective update form's results, whose lists of what happened
     * ({changes_html}) Luster builds and always shows: drawWithChanges() on the saved
     * message.
     *
     * @param string $changesHtml the lists, built and escaped by Luster ('' when there are none)
     */
    public function renderWithChanges(string $action, string $changesHtml, bool $noChanges = false): string
    {
        return self::drawWithChanges($this->saved(), $action, $changesHtml, $noChanges);
    }

    /**
     * A message with {changes_html} in it, drawn so the lists reach the fan exactly once
     * and the message is never blank (Preview draws the box's text the same way):
     *  1. the owner's part is drawn with a marker standing in for {changes_html};
     *  2. the slot counts only where a fan would see the marker: not in a comment, a
     *     <script> or <style>, or inside a tag (an attribute), as showsNothing() reads it;
     *  3. a counted marker becomes the lists, any other one nothing;
     *  4. if the owner's part then shows nothing (no part for this moment, a blank part,
     *     or only {changes_html} when nothing changed), Luster's built-in is drawn instead,
     *     with the same lists;
     *  5. otherwise, when the slot didn't count, the lists go after the owner's words.
     */
    public static function drawWithChanges(string $template, string $action, string $changesHtml, bool $noChanges = false): string
    {
        $html  = ['changes_html' => $changesHtml];
        $flags = ['no_changes' => $noChanges];
        if (trim($template) === '') {
            return SuccessRenderer::render('', $action, [], $html, $flags);
        }

        $marker = 'lstrchanges' . bin2hex(random_bytes(8));
        $drawn  = SuccessRenderer::drawOnly($template, $action, [], ['changes_html' => $marker], $flags);

        // Where a fan can't see it: comments, scripts and styles, and inside tags, read the
        // way showsNothing() reads them (SuccessRenderer::TAG_REST).
        $tag    = SuccessRenderer::TAG_REST;
        $hidden = '/<!--.*?-->|<(script|style)\b' . $tag . '.*?<\/\1\s*>|<[a-zA-Z\/!?]' . $tag . '/is';
        $own    = preg_replace_callback($hidden, static fn(array $m): string => str_replace($marker, '', $m[0]), $drawn);
        if ($own === null) {
            $own = str_replace($marker, '', $drawn);
        }
        $counted = str_contains($own, $marker);
        $own     = str_replace($marker, $changesHtml, $own);

        if (SuccessRenderer::showsNothing($own)) {
            return SuccessRenderer::render('', $action, [], $html, $flags);
        }

        return $counted ? $own : $own . $changesHtml;
    }
}
