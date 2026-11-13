<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 An index of the safe picture files in an uploaded ZIP, read once, so an
 importer can find each picture by its folder instead of searching the whole
 archive by file name for every one.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * The safe picture entries in a ZIP, found by path.
 *
 * Built once from the archive's directory, without extracting anything. It keeps
 * entries that are pictures by extension (jpg, jpeg, png, gif, webp; the bytes
 * are checked with finfo when one is stored) and refuses:
 *  - folders, and names with "..", a leading "/", a drive letter or a NUL;
 *  - symlinks (Unix mode bits in the external attributes) and encrypted entries;
 *  - entries over 10 MB, and macOS's `__MACOSX/` folder and `._*` files.
 *
 * A ZIP it can only read part of can't be used at all (unusable says why), because
 * a picture it didn't read could be a second, different file at the same place,
 * and deciding without it could copy the wrong one. That's a ZIP with more than
 * MAX_ENTRIES entries, a picture whose name is over MAX_PATH_BYTES or MAX_DEPTH
 * folders deep, or more than MAX_INDEX_BYTES of picture names altogether. Those
 * bounds also keep the index's memory small whatever the ZIP holds: entries are
 * kept by file name with their path, so it grows with the names' length and no
 * faster.
 *
 * A place is matched when an entry's path is that place, or ends in "/" and the
 * place, so the ZIP can be of the whole site, the `images` folder, or what's
 * inside it (a place under `images/` is also tried without that start). Places are
 * always paths with a folder: a bare name would match every file with that name
 * anywhere in the archive. A bare name only finds a *loose* file, one that isn't
 * inside a Fanatically folder (listings, affiliates, codes, joined, wishlist).
 * So a flat ZIP of pictures still works, and a structured one never lends one
 * listing's `button.png` to another.
 *
 * Several matches for one place are compared: CRC-32 and size first, as a quick
 * filter, then SHA-256 of the bytes. The same file twice is fine; different files
 * are ambiguous and nothing is guessed.
 */
final class ZipImageIndex
{
    public const MAX_ENTRIES = 20000;

    /** The longest picture name (its whole path in the ZIP) Luster reads. */
    public const MAX_PATH_BYTES = 1024;

    /** The most folders a picture can be inside. */
    public const MAX_DEPTH = 64;

    /** All the picture names together, at most. */
    public const MAX_INDEX_BYTES = 4 * 1024 * 1024;

    private const MAX_BYTES = 10 * 1024 * 1024;

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** Folders a Fanatically picture lives in; a file inside one isn't loose. */
    private const FANATICALLY_FOLDERS = ['listings', 'affiliates', 'codes', 'joined', 'wishlist'];

    /** @var array<string, list<array{0: int, 1: string, 2: bool}>> A file name (lowercase) → [entry index, path (lowercase), loose] */
    private array $byName = [];

    /** Why this ZIP can't be used for matching at all, or null when it can. */
    public readonly ?string $unusable;

    /** How many picture entries were kept. */
    public readonly int $pictures;

    public function __construct(private readonly \ZipArchive $zip)
    {
        [$this->unusable, $this->pictures] = $this->build();
        if ($this->unusable !== null) {
            $this->byName = [];
        }
    }

    /** @return array{0: ?string, 1: int} Why it can't be used (or null), and how many pictures were kept. */
    private function build(): array
    {
        $count = $this->zip->count();
        if ($count > self::MAX_ENTRIES) {
            return ['it has more than ' . number_format(self::MAX_ENTRIES) . " files, and Luster won't match pictures from only part of a ZIP", 0];
        }

        $kept  = 0;
        $bytes = 0;
        for ($i = 0; $i < $count; $i++) {
            $stat = $this->zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $name = (string) $stat['name'];
            if (!self::hasPictureExtension($name)) {
                continue;
            }
            // Checked before anything is built from the name.
            if (strlen($name) > self::MAX_PATH_BYTES || substr_count(str_replace('\\', '/', $name), '/') > self::MAX_DEPTH) {
                return ['a picture in it has a name too long or too many folders deep for Luster to read safely', 0];
            }
            $path = $this->safePicturePath($i, $stat, $name);
            if ($path === null) {
                continue;
            }
            $bytes += strlen($path);
            if ($bytes > self::MAX_INDEX_BYTES) {
                return ["its pictures' names are too long altogether for Luster to read safely", 0];
            }

            $lower  = strtolower($path);
            $slash  = strrpos($lower, '/');
            $file   = $slash === false ? $lower : substr($lower, $slash + 1);
            $folder = $slash === false ? [] : explode('/', substr($lower, 0, $slash));
            $this->byName[$file][] = [$i, $lower, array_intersect($folder, self::FANATICALLY_FOLDERS) === []];
            $kept++;
        }

        return [null, $kept];
    }

    /**
     * The entry for the first place that has one, else a loose file named $looseName.
     *
     * 'found' is how many files matched where it was decided, so a caller can say
     * "matches 2 different files". 'index' is null when nothing matched, when the
     * matches differ (ambiguous), or when the ZIP can't be used (unusable).
     *
     * @param list<string> $places Paths with a folder, in order.
     * @return array{index: ?int, outcome: string, found: int}
     *         outcome: 'found', 'ambiguous', 'missing' or 'unusable'
     */
    public function find(array $places, ?string $looseName): array
    {
        if ($this->unusable !== null) {
            return ['index' => null, 'outcome' => 'unusable', 'found' => 0];
        }

        foreach ($places as $place) {
            $place = strtolower(trim($place, '/'));
            $slash = strrpos($place, '/');
            if ($slash === false) {
                continue; // a bare name never matches by its end
            }
            $variants = [$place];
            if (str_starts_with($place, 'images/') && str_contains(substr($place, 7), '/')) {
                $variants[] = substr($place, 7);
            }
            $matches = [];
            foreach ($this->byName[substr($place, $slash + 1)] ?? [] as [$index, $path]) {
                foreach ($variants as $variant) {
                    if ($path === $variant || str_ends_with($path, '/' . $variant)) {
                        $matches[] = $index;
                        break;
                    }
                }
            }
            if ($matches !== []) {
                return $this->decide($matches);
            }
        }

        if ($looseName !== null && $looseName !== '') {
            $loose = [];
            foreach ($this->byName[strtolower($looseName)] ?? [] as [$index, , $isLoose]) {
                if ($isLoose) {
                    $loose[] = $index;
                }
            }
            if ($loose !== []) {
                return $this->decide($loose);
            }
        }

        return ['index' => null, 'outcome' => 'missing', 'found' => 0];
    }

    /**
     * @param list<int> $indexes
     * @return array{index: ?int, outcome: string, found: int}
     */
    private function decide(array $indexes): array
    {
        sort($indexes);
        $found = count($indexes);
        if ($found === 1 || $this->allTheSame($indexes)) {
            return ['index' => $indexes[0], 'outcome' => 'found', 'found' => $found];
        }

        return ['index' => null, 'outcome' => 'ambiguous', 'found' => $found];
    }

    /** @param list<int> $indexes */
    private function allTheSame(array $indexes): bool
    {
        $first = $this->zip->statIndex($indexes[0]);
        if ($first === false) {
            return false;
        }
        foreach ($indexes as $index) {
            $stat = $this->zip->statIndex($index);
            if ($stat === false || $stat['crc'] !== $first['crc'] || $stat['size'] !== $first['size']) {
                return false;
            }
        }

        // CRC-32 and size only filter: the bytes decide.
        $hash = null;
        foreach ($indexes as $index) {
            $bytes = $this->zip->getFromIndex($index, self::MAX_BYTES + 1);
            if (!is_string($bytes)) {
                return false;
            }
            $sum = hash('sha256', $bytes);
            if ($hash !== null && $sum !== $hash) {
                return false;
            }
            $hash = $sum;
        }

        return true;
    }

    private static function hasPictureExtension(string $name): bool
    {
        $dot = strrpos($name, '.');

        return $dot !== false && in_array(strtolower(substr($name, $dot + 1)), self::EXTENSIONS, true);
    }

    /**
     * The entry's path with "/" separators, or null when it isn't a safe picture.
     *
     * @param array<string, mixed> $stat
     */
    private function safePicturePath(int $index, array $stat, string $name): ?string
    {
        if ($name === '' || str_contains($name, "\0") || str_ends_with($name, '/') || str_ends_with($name, '\\')) {
            return null;
        }
        $path = str_replace('\\', '/', $name);
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            return null;
        }
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || strcasecmp($segment, '__MACOSX') === 0) {
                return null;
            }
        }
        if (str_starts_with($segments[count($segments) - 1], '._')) {
            return null;
        }
        if ((int) ($stat['size'] ?? 0) > self::MAX_BYTES || (int) ($stat['encryption_method'] ?? 0) !== 0) {
            return null;
        }
        if ($this->zip->getExternalAttributesIndex($index, $opsys, $attr) === true
            && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0xF000) === 0xA000) {
            return null; // a symlink
        }

        return $path;
    }
}
