<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where one Fanatically picture can be: an ordered list of paths relative to
 Fanatically's main folder, or one full web address. The Fanatically importer
 looks in the Server Path, at the site address and in an uploaded ZIP with the
 same list, so all three agree on which picture belongs to which record.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * The places one Fanatically picture can be.
 *
 * Fanatically saves a picture as a path relative to its main folder
 * (`images/listings/x.png`, `images/affiliates/3/y.png`) or as a full address,
 * and its own pages show `{site_url}/{value}`, or the address as it is
 * (show-fanatically-owned.php). Codes keep only a file name, under
 * `images/codes/{listing}/{size}/`, or `other/` when no size could be read.
 * An affiliate's own pictures are uploaded into `images/affiliates/{first
 * listing}/`, and Fanatically repairs a bare name by looking there.
 *
 * The stored value is untrusted. A value with a scheme is an address only when
 * it's http(s); anything else (javascript:, file:, a drive letter) is refused.
 * A path is normalized: backslashes become slashes, empty and "." segments go,
 * and a ".." segment, a NUL or more than 255 bytes refuses it.
 *
 * A "bare" value has no folder (`button.png`). It's an exact place in the Server
 * Path and at the site address, a file directly in Fanatically's main folder, but
 * a ZIP never matches it by the end of a path, which would match every
 * `button.png` in the archive: there it only goes to the loose-file lookup
 * (ZipImageIndex). An affiliate's bare value comes after its own folders, the
 * order Fanatically's repair uses.
 */
final class FanaticallyImagePlaces
{
    /** URL mode's limit on requests for one picture. */
    public const MAX_URL_TRIES = 4;

    /**
     * @param list<string> $places Relative paths, in order, de-duplicated.
     */
    private function __construct(
        /** What Fanatically saved, trimmed, for messages. */
        public readonly string $stored,
        /** The full http(s) address, when that's what was saved. */
        public readonly ?string $address,
        public readonly array $places,
        /** The normalized value when it's bare, else null. */
        public readonly ?string $bare,
        /** Why the value can't be used at all, or null. */
        public readonly ?string $refused,
    ) {}

    public static function listing(string $stored): self
    {
        return self::forKind($stored, 'listings');
    }

    public static function joined(string $stored): self
    {
        return self::forKind($stored, 'joined');
    }

    public static function wish(string $stored): self
    {
        return self::forKind($stored, 'wishlist');
    }

    /**
     * @param list<int> $listingIds The affiliate's Fanatically listings, in order (0 = the collective).
     */
    public static function affiliate(string $stored, array $listingIds): self
    {
        [$kind, $value] = self::normalize($stored);
        if ($kind !== 'path') {
            return self::notAPath($stored, $kind, $value);
        }

        $name    = self::name($value);
        $bare    = !str_contains($value, '/');
        $folders = [];
        foreach ($listingIds as $id) {
            $folders[] = 'images/affiliates/' . max(0, (int) $id) . '/' . $name;
        }

        return new self(trim($stored), null, self::unique(array_merge(
            $bare ? [] : [$value],
            $folders,
            ['images/affiliates/0/' . $name, 'images/affiliates/' . $name, 'images/' . $name],
            $bare ? [$value] : [],
        )), $bare ? $value : null, null);
    }

    /**
     * A code: its file name, its Fanatically listing (0 = a collective code) and
     * its size label.
     */
    public static function code(string $fileName, int $listingId, string $sizeLabel): self
    {
        [$kind, $value] = self::normalize($fileName);
        if ($kind !== 'path') {
            return self::notAPath($fileName, $kind, $value);
        }

        $name   = self::name($value);
        $folder = 'images/codes/' . max(0, $listingId) . '/';
        // As before: the label is cleaned of anything that could leave its folder.
        $size   = str_replace(['/', '\\', "\0", '..'], '', $sizeLabel);

        return new self(trim($fileName), null, self::unique(array_merge(
            $size !== '' ? [$folder . $size . '/' . $name] : [$folder . 'other/' . $name],
            [$folder . $name, 'images/codes/' . $name],
        )), null, null);
    }

    /** The places to look for in a ZIP: never a bare one (ZipImageIndex). */
    public function zipPlaces(): array
    {
        return array_values(array_filter($this->places, static fn(string $p): bool => str_contains($p, '/')));
    }

    /** The name a loose file in a ZIP must have: the bare value, else the last part of the path. */
    public function looseName(): ?string
    {
        if ($this->places === []) {
            return null;
        }

        return $this->bare ?? self::name($this->places[0]);
    }

    /**
     * The places URL mode requests, at most MAX_URL_TRIES. When the value is bare
     * and wouldn't be reached, the last try is kept for it: it's the address
     * Fanatically itself shows.
     *
     * @return list<string>
     */
    public function urlPlaces(): array
    {
        if (count($this->places) <= self::MAX_URL_TRIES) {
            return $this->places;
        }
        $first = array_slice($this->places, 0, self::MAX_URL_TRIES);
        if ($this->bare === null || in_array($this->bare, $first, true)) {
            return $first;
        }
        $others = array_values(array_filter($this->places, fn(string $p): bool => $p !== $this->bare));

        return array_merge(array_slice($others, 0, self::MAX_URL_TRIES - 1), [$this->bare]);
    }

    private static function forKind(string $stored, string $folder): self
    {
        [$kind, $value] = self::normalize($stored);
        if ($kind !== 'path') {
            return self::notAPath($stored, $kind, $value);
        }
        $name = self::name($value);

        return new self(trim($stored), null, self::unique([$value, "images/{$folder}/{$name}", 'images/' . $name]),
            str_contains($value, '/') ? null : $value, null);
    }

    private static function notAPath(string $stored, string $kind, string $value): self
    {
        return new self(
            trim($stored),
            $kind === 'address' ? $value : null,
            [],
            null,
            $kind === 'refused' ? $value : null,
        );
    }

    /**
     * 'empty', 'address' (the address), 'refused' (why) or 'path' (the normalized path).
     *
     * @return array{0: string, 1: string}
     */
    private static function normalize(string $stored): array
    {
        $value = trim($stored);
        if ($value === '') {
            return ['empty', ''];
        }
        if (str_contains($value, "\0")) {
            return ['refused', 'it has a NUL character in it'];
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $value) === 1) {
            $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
            if (in_array($scheme, ['http', 'https'], true) && str_contains($value, '://') && strlen($value) <= 500) {
                return ['address', $value];
            }
            return ['refused', "it isn't a web address Luster can download from"];
        }

        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $value)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return ['refused', 'it points outside Fanatically\'s folder'];
            }
            $parts[] = $part;
        }
        $path = implode('/', $parts);
        if ($path === '') {
            return ['empty', ''];
        }
        if (strlen($path) > 255) {
            return ['refused', "it's longer than a picture's name can be"];
        }

        return ['path', $path];
    }

    private static function name(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /**
     * @param list<string> $places
     * @return list<string>
     */
    private static function unique(array $places): array
    {
        return array_values(array_unique($places));
    }

    /** Whether there's anything to look for: false for an empty value. */
    public function isEmpty(): bool
    {
        return $this->address === null && $this->places === [] && $this->refused === null;
    }
}
