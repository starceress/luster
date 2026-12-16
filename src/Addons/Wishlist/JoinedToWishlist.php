<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Copies joined listings to the Wishlist: Add Joined Listing's "Also add to my
 Wishlist" box and the Joined list's Copy to Wishlist action both come here.
 Each copy is a wish of its own with its own image file, so editing or
 deleting either one never touches the other.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist;

use Luster\Core\Database;
use Luster\Core\UploadDirectoryGuard;
use Luster\Models\JoinedListing;
use Luster\Support\ExpectedFailure;
use Luster\Support\JoinedCategories;

/**
 * Turns joined listings into wishes (Star, Dec 16): the subject, categories, image and
 * web address carry over; the joined description is a private note and stays behind;
 * every copy is Wanted. A subject already on the Wishlist is skipped and named.
 *
 * Whether the Wishlist add-on is installed is the caller's check, on every request.
 */
final class JoinedToWishlist
{
    /** The wishlist table's limits, in characters (utf8mb4 VARCHAR counts characters). */
    public const SUBJECT_MAX  = 255;
    public const URL_MAX      = 255;
    public const CATEGORY_MAX = 500;

    private const IMAGE_MAX_BYTES = 2 * 1024 * 1024;

    /** The picture types an upload may be, and the extension each copy gets. */
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /**
     * @param string        $basePath  Luster's own folder (public/uploads/ is under it).
     * @param \Closure|null $matchWish The Wishlist Watcher's match for one new wish, returning how
     *                                 many recent updates it found; null when the watcher is off.
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $basePath,
        private readonly ?\Closure $matchWish = null,
    ) {}

    /**
     * What counts as the same subject: entities decoded once, spaces at the ends
     * ignored, capitals ignored (Unicode too). Punctuation and accents still count,
     * so "Rock &amp; Roll" is "Rock & Roll" but "Pokemon" isn't "Pokémon".
     */
    public static function subjectKey(string $subject): string
    {
        return mb_strtolower(trim(html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
    }

    /** The Wishlist editor's own check for a web address, which a copy has to pass too. */
    public static function usableUrl(string $url): bool
    {
        return $url !== ''
            && mb_strlen($url) <= self::URL_MAX
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && preg_match('/^https?:\/\//i', $url) === 1;
    }

    /**
     * Copies each joined listing to the Wishlist, in the order given. One that can't be
     * copied is reported and the rest carry on.
     *
     * @param list<JoinedListing> $items
     */
    public function copy(array $items): JoinedCopyResult
    {
        $result = new JoinedCopyResult();
        $repo   = new WishlistRepo($this->db);
        $taken  = $this->existingSubjectKeys();
        $newIds = [];

        foreach ($items as $joined) {
            $subject = trim($joined->name);
            if (trim(html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
                $result->noSubject++;
                continue;
            }

            // Cut first: the subject compared is the one the wish would really have.
            $shortened = false;
            if (mb_strlen($subject) > self::SUBJECT_MAX) {
                $subject   = rtrim(mb_substr($subject, 0, self::SUBJECT_MAX));
                $shortened = true;
            }

            $key = self::subjectKey($subject);
            if (isset($taken[$key])) {
                $result->duplicates[] = $subject;
                continue;
            }
            [$category, $categoryCut] = self::categoryList(JoinedCategories::names($joined->categoriesJson, $joined->category));

            $url     = trim($joined->url);
            $urlLost = false;
            if (!self::usableUrl($url)) {
                $urlLost = $url !== '';
                $url     = '';
            }

            [$image, $imageRefused] = $this->copyImage($joined->image);

            try {
                $newIds[] = $repo->insert([
                    'subject'  => $subject,
                    'url'      => $url,
                    'image'    => $image,
                    'category' => $category,
                    'type'     => 'wanted',
                    'added_at' => date('Y-m-d'),
                    'active'   => true,
                ]);
            } catch (\Throwable $e) {
                if ($image !== null) {
                    // The folder exists: the image was just copied into it.
                    $copy = $this->basePath . '/public/uploads/wishlist/' . $image;
                    ExpectedFailure::run(static fn (): bool => is_file($copy) && unlink($copy));
                }
                error_log('[Luster] Copy to Wishlist: "' . $subject . '" wasn\'t saved: ' . $e->getMessage());
                $result->failed[] = $subject;
                continue;
            }

            $taken[$key]      = true;
            $result->copied[] = $subject;
            // Only a wish that was saved can be reported as copied without something.
            if ($urlLost) {
                $result->urlLeftOut[] = $subject;
            }
            if ($imageRefused) {
                $result->withoutImage[] = $subject;
            }
            if ($shortened || $categoryCut) {
                $result->shortened[] = $subject;
            }
        }

        if ($this->matchWish !== null && $newIds !== []) {
            try {
                foreach ($newIds as $id) {
                    $result->watcherFound += (int) ($this->matchWish)($id);
                }
            } catch (\Throwable $e) {
                // The copies stay: the watcher checks them on its next run anyway.
                error_log('[Luster] Copy to Wishlist: the watcher couldn\'t match the new wishes: ' . get_class($e));
                $result->watcherFailed = true;
            }
        }

        return $result;
    }

    /** @return array<string, true> Every wish's subject, as subjectKey() compares it. */
    private function existingSubjectKeys(): array
    {
        $stmt = $this->db->prepare('SELECT subject FROM lstr_wishlist');
        $stmt->execute();

        $keys = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $subject) {
            $keys[self::subjectKey((string) $subject)] = true;
        }

        return $keys;
    }

    /**
     * The categories as the Wishlist keeps them ("Comics, Games"), with whole names only
     * while they fit. A first name too long on its own is cut.
     *
     * @param list<string> $names
     * @return array{0: string, 1: bool} The list, and whether anything was left out or cut.
     */
    private static function categoryList(array $names): array
    {
        $kept = [];
        foreach ($names as $name) {
            $next = implode(', ', [...$kept, $name]);
            if (mb_strlen($next) > self::CATEGORY_MAX) {
                if ($kept === []) {
                    return [mb_substr($name, 0, self::CATEGORY_MAX), true];
                }
                return [implode(', ', $kept), true];
            }
            $kept[] = $name;
        }

        return [implode(', ', $kept), false];
    }

    /**
     * Copies a joined listing's image into the Wishlist's folder under a new name. Only a
     * plain file name in public/uploads/joined/ that is a JPEG, PNG, GIF or WebP picture of
     * 2 MB or less is copied; it's never moved or linked, so each record owns its file.
     *
     * @return array{0: ?string, 1: bool} The copy's file name, and whether there was an image
     *                                    that couldn't be copied.
     */
    private function copyImage(?string $image): array
    {
        if ($image === null || $image === '') {
            return [null, false];
        }
        if ($image !== basename($image) || str_starts_with($image, '.')) {
            return [null, true];
        }

        $source = $this->basePath . '/public/uploads/joined/' . $image;
        $size   = is_file($source) ? ExpectedFailure::run(static fn (): int|false => filesize($source)) : false;
        if ($size === false || $size > self::IMAGE_MAX_BYTES) {
            return [null, true];
        }
        $mime = ExpectedFailure::run(static fn (): string|false => (new \finfo(FILEINFO_MIME_TYPE))->file($source));
        if (!is_string($mime) || !isset(self::IMAGE_TYPES[$mime])) {
            return [null, true];
        }

        try {
            $folder = $this->wishlistFolder();
        } catch (\RuntimeException $e) {
            error_log('[Luster] Copy to Wishlist: ' . $e->getMessage());
            return [null, true];
        }

        $name = uniqid() . bin2hex(random_bytes(8)) . '.' . self::IMAGE_TYPES[$mime];
        $copy = $folder . '/' . $name;
        if (ExpectedFailure::run(static fn (): bool => copy($source, $copy)) !== true) {
            return [null, true];
        }

        return [$name, false];
    }

    private function wishlistFolder(): string
    {
        return UploadDirectoryGuard::ensure($this->basePath . '/public/uploads/wishlist');
    }
}
