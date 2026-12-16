<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What copying joined listings to the Wishlist did, item by item, and the one
 message the Joined pages show about it.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist;

/**
 * The outcome of JoinedToWishlist::copy(). Each list holds the subjects it applies
 * to, in the order the joined listings were given.
 */
final class JoinedCopyResult
{
    /** How many subjects a message names before "and N more". */
    private const NAMES_SHOWN = 5;

    /** @var list<string> Copied to the Wishlist. */
    public array $copied = [];

    /** @var list<string> Already on the Wishlist (or earlier in the same batch), so not copied. */
    public array $duplicates = [];

    /** Joined listings with no subject, so not copied. */
    public int $noSubject = 0;

    /** @var list<string> Copied without their image: missing, unreadable or not a picture. */
    public array $withoutImage = [];

    /** @var list<string> Copied without their web address: not a valid http(s) address, or too long. */
    public array $urlLeftOut = [];

    /** @var list<string> Copied with the subject or the category list shortened to fit. */
    public array $shortened = [];

    /** @var list<string> Not copied because the database refused the new wish. */
    public array $failed = [];

    /** Recent network updates the Wishlist Watcher found about the new wishes. */
    public int $watcherFound = 0;

    /** The Wishlist Watcher is on but couldn't check the new wishes. */
    public bool $watcherFailed = false;

    /** Whether the message is good news: something was copied, or everything already was. */
    public function isSuccess(): bool
    {
        return $this->copied !== [] || ($this->duplicates !== [] && $this->failed === [] && $this->noSubject === 0);
    }

    /** One message for the whole copy, in plain words. */
    public function message(): string
    {
        $n     = count($this->copied);
        $parts = [$n > 0 ? 'Copied ' . $n . ' to the Wishlist.' : 'Nothing was copied to the Wishlist.'];

        if ($this->duplicates !== []) {
            $parts[] = self::count($this->duplicates, 'was', 'were') . ' already on the Wishlist: ' . self::names($this->duplicates) . '.';
        }
        if ($this->noSubject > 0) {
            $parts[] = $this->noSubject . ' had no subject, so ' . ($this->noSubject === 1 ? 'it wasn\'t' : 'they weren\'t') . ' copied.';
        }
        if ($this->failed !== []) {
            $parts[] = self::count($this->failed, 'couldn\'t', 'couldn\'t') . ' be copied because of a database error: ' . self::names($this->failed) . '.';
        }
        if ($this->withoutImage !== []) {
            $parts[] = self::count($this->withoutImage, 'was', 'were') . ' copied without an image (its file is missing or isn\'t a picture): ' . self::names($this->withoutImage) . '.';
        }
        if ($this->urlLeftOut !== []) {
            $parts[] = self::count($this->urlLeftOut, 'was', 'were') . ' copied without a web address (it isn\'t a valid http or https address, or it\'s over 255 characters): ' . self::names($this->urlLeftOut) . '.';
        }
        if ($this->shortened !== []) {
            $parts[] = self::count($this->shortened, 'had', 'had') . ' a subject or categories too long for the Wishlist, so they were shortened: ' . self::names($this->shortened) . '.';
        }
        if ($this->watcherFound > 0) {
            $parts[] = 'The watcher found ' . $this->watcherFound . ' recent update' . ($this->watcherFound === 1 ? '' : 's') . ' about ' . ($n === 1 ? 'this subject' : 'these subjects') . '.';
        }
        if ($this->watcherFailed) {
            $parts[] = $this->watcherFound > 0
                ? 'The Wishlist Watcher couldn\'t check the rest just now.'
                : 'The Wishlist Watcher couldn\'t check ' . ($n === 1 ? 'it' : 'them') . ' just now.';
        }

        return implode(' ', $parts);
    }

    /** @param list<string> $items */
    private static function count(array $items, string $one, string $many): string
    {
        return count($items) . ' ' . (count($items) === 1 ? $one : $many);
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        $shown = array_slice($names, 0, self::NAMES_SHOWN);
        $more  = count($names) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }
}
