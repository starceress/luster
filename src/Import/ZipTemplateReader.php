<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads template files from a Fanatically installation/site-backup ZIP archive.
 All security constraints are enforced here before any content reaches the
 translator or the database: path traversal, symlinks, encryption, size caps,
 entry count caps, binary/NUL content, and invalid UTF-8 are all rejected.

 Never executes any archive content. Never writes to disk.
*/

declare(strict_types=1);

namespace Luster\Import;

use ZipArchive;

/**
 * Finds and reads every Fanatically template in a ZIP: a templates folder, a whole
 * Fanatically install, or a whole site with fanlisting folders.
 *
 * Where things are, relative to the install root (the folder holding
 * `templates/display/`, `templates/email/` or `admin/default-templates/`, at any
 * depth; more than one is refused; without any, a lone `templates/style.css`
 * outside a fanlisting folder, see findInstallRoot()):
 *   templates/display/<name>.php           site-wide page template ('site')
 *   templates/display/collective-<name>.php collective version of <name> ('collective')
 *   templates/email/<name>.txt             email
 *   templates/style.css                    stylesheet
 *   admin/default-templates/...            Fanatically's shipped defaults, read only to
 *                                          compare against, with defaults.json
 * and anywhere else:
 *   <folder>/templates/<name>.php          that fanlisting's own template ('listing'),
 *                                          kept by its full folder path
 *
 * Fanatically looks names up exactly, so names are matched with their capitals.
 *
 * Entries are found by name first, without reading anything, and read by their
 * index, so two entries with one name can't be confused. Folders, macOS's
 * `__MACOSX/` and `._*` files, and files Fanatically never reads are passed over.
 *
 * A ZIP Luster could only read part of is refused outright: over MAX_ENTRIES
 * entries, over MAX_TEMPLATE_FILES template files, a template name over
 * MAX_PATH_BYTES or MAX_DEPTH folders deep, template names over MAX_NAME_BYTES
 * altogether, or templates over MAX_TOTAL_BYTES. A file
 * left unread could be the one Fanatically really showed (a listing's own Stats,
 * say), and the rest would then be read as if it weren't there.
 *
 * One bad file is listed in getRejected() with the reason, and with its kind,
 * level and folder when they're known, so later steps can treat it as there but
 * unreadable: unsafe paths, symlinks, encrypted entries, over MAX_ENTRY_BYTES, not
 * UTF-8 text, and two paths that differ only in capitals (both, so archive order
 * never decides).
 *
 * Each entry says what it is and whether it's Fanatically's stock text
 * (FanaticallyStockTemplates). Returns value arrays; never writes anything.
 */
final class ZipTemplateReader
{
    /** The most entries a ZIP may have, folders and everything else included. */
    public const MAX_ENTRIES = 20000;

    /** The longest template name (its whole path in the ZIP) Luster reads. */
    public const MAX_PATH_BYTES = 1024;

    /** The most folders a template can be inside. */
    public const MAX_DEPTH = 64;

    /** All the template names together, at most. */
    public const MAX_NAME_BYTES = 4 * 1024 * 1024;

    /**
     * The most template files (shipped defaults included) one ZIP may hold. A whole
     * collective with every listing customising every page stays far below it, and
     * it keeps the reader, the preview and its saved copy small whatever is uploaded.
     */
    public const MAX_TEMPLATE_FILES = 5000;

    /** Maximum decompressed bytes for a single entry. */
    public const MAX_ENTRY_BYTES = 524_288; // 512 KB

    /** Maximum total decompressed bytes across everything read. */
    public const MAX_TOTAL_BYTES = 10_485_760; // 10 MB

    public const LEVEL_SITE       = 'site';
    public const LEVEL_COLLECTIVE = 'collective';
    public const LEVEL_LISTING    = 'listing';

    /** The page templates Fanatically 1.2.3 ships. */
    public const DISPLAY_NAMES = [
        'adopt.php', 'affiliate-item.php', 'affiliates.php', 'codes.php', 'collective-stats.php',
        'delete.php', 'head.php', 'join.php', 'joined.php', 'kim-item.php', 'kim.php',
        'lostpass.php', 'members.php', 'owned-listing-item.php', 'owned-listings-past.php',
        'owned-listings.php', 'rules.php', 'stats.php', 'update.php', 'wishlist-item.php',
        'wishlist.php',
    ];

    /**
     * The page templates Fanatically looks for in a fanlisting's own folder: the ones
     * it resolves with that listing's id (`show-fanatically-*.php`). The others are
     * collective pages and never read from there.
     */
    public const LISTING_NAMES = [
        'affiliate-item.php', 'affiliates.php', 'codes.php', 'delete.php', 'head.php',
        'join.php', 'kim-item.php', 'kim.php', 'lostpass.php', 'members.php', 'rules.php',
        'stats.php', 'update.php',
    ];

    /** The emails Fanatically 1.2.3 ships. */
    public const EMAIL_NAMES = [
        'admin-member-update.txt', 'admin-new-affiliate.txt', 'admin-new-code-donation.txt',
        'admin-new-member.txt', 'admin-overdue-listings.txt', 'affiliate-approved.txt',
        'approved.txt', 'donor-code-approved.txt', 'join.txt', 'kim-approved.txt',
        'kim-suggestion.txt', 'lostpassword.txt', 'removal.txt', 'reset-password.txt',
        'update-approved.txt', 'update-pending.txt', 'update.txt',
    ];

    /**
     * @var list<array{path: string, category: string, kind: string, level: string, folder: ?string,
     *                 known: bool, note: ?string, unused: bool, content: string, sha256: string,
     *                 state: string, reference: ?string, conflict: ?string}>
     */
    private array $entries = [];

    /** @var list<array{path: string, reason: string, kind: ?string, level: ?string, folder: ?string}> */
    private array $rejected = [];

    /** @var array<string, string> defaults.json key → sha256, from the ZIP's defaults.json */
    private array $defaultHashes = [];

    /** @var array<string, string> defaults.json key → sha256 of the shipped default read from the ZIP */
    private array $shippedDefaults = [];

    private ?string $installRoot = null;

    private ?string $parseError = null;

    /**
     * Reads the ZIP. Returns false, with getParseError() saying why, when it can't be
     * used at all; one bad file only lands in getRejected().
     */
    public function read(string $zipPath): bool
    {
        $this->entries         = [];
        $this->rejected        = [];
        $this->defaultHashes   = [];
        $this->shippedDefaults = [];
        $this->installRoot     = null;
        $this->parseError      = null;

        $zip    = new ZipArchive();
        $opened = $zip->open($zipPath);
        if ($opened !== true) {
            $this->parseError = 'Luster couldn\'t open it as a ZIP (error code ' . $opened . ').';
            return false;
        }

        try {
            return $this->readOpen($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * The templates found, one per file Fanatically could use (or that sits where a
     * template would, with a note saying why Luster can't use it).
     *
     * state: 'unchanged' / 'changed' / 'unknown' (Luster can't tell) / 'disagree';
     * reference: what decided it; see FanaticallyStockTemplates.
     *
     * @return list<array{path: string, category: string, kind: string, level: string, folder: ?string,
     *                    known: bool, note: ?string, unused: bool, content: string, sha256: string,
     *                    state: string, reference: ?string, conflict: ?string}>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * Files that look like templates but couldn't be read, with the reason, and what
     * they are when the path says so.
     *
     * known, note and unused are as for a file that could be read, so a copy
     * Fanatically never read where it is isn't taken for that place's template.
     *
     * @return list<array{path: string, reason: string, kind: ?string, level: ?string, folder: ?string,
     *                    known: bool, note: ?string, unused: bool}>
     */
    public function getRejected(): array
    {
        return $this->rejected;
    }

    /**
     * The ZIP's defaults.json hashes (empty without one).
     *
     * @return array<string, string>  'display/stats.php' => sha256hex
     */
    public function getDefaultHashes(): array
    {
        return $this->defaultHashes;
    }

    /** How many of Fanatically's shipped default files were read to compare against. */
    public function getShippedDefaultCount(): int
    {
        return count($this->shippedDefaults);
    }

    /** The Fanatically folder in the ZIP ('' for the ZIP's top level), or null without one. */
    public function getInstallRoot(): ?string
    {
        return $this->installRoot;
    }

    /** Why read() returned false, or null when it didn't. */
    public function getParseError(): ?string
    {
        return $this->parseError;
    }

    // -------------------------------------------------------------------------
    // Reading
    // -------------------------------------------------------------------------

    private function readOpen(ZipArchive $zip): bool
    {
        $count = $zip->count();
        if ($count > self::MAX_ENTRIES) {
            return $this->refuse('It has ' . number_format($count) . ' files, more than the '
                . number_format(self::MAX_ENTRIES) . ' Luster reads. Zip your Fanatically templates folder '
                . 'and your fanlisting folders, not the whole site.');
        }

        // Memory stays bounded by the caps: only names are kept until a file is read,
        // what a path is gets worked out again where it's needed rather than stored,
        // and each file is read into a buffer the size its entry declares.

        // 1. Names only: which entries could be templates. Nothing is read yet.
        $names     = [];
        $nameBytes = 0;
        for ($i = 0; $i < $count; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || !self::mightBeTemplate($name) || self::isMacMetadata($name)) {
                continue;
            }
            // Checked before anything is built from the name.
            if (strlen($name) > self::MAX_PATH_BYTES || substr_count(str_replace('\\', '/', $name), '/') > self::MAX_DEPTH) {
                return $this->refuse('A template file in it has a name too long, or too many folders deep, '
                    . 'for Luster to read safely.');
            }
            $nameBytes += strlen($name);
            if ($nameBytes > self::MAX_NAME_BYTES) {
                return $this->refuse('Its template files\' names are too long altogether for Luster to read safely.');
            }
            if (count($names) >= self::MAX_TEMPLATE_FILES) {
                return $this->refuse('It has more than ' . number_format(self::MAX_TEMPLATE_FILES) . ' template files. '
                    . 'Zip your Fanatically templates folder and your fanlisting folders, not the whole site.');
            }
            $names[$i] = $name;
        }

        // 2. Where the Fanatically folder is.
        $why = $this->findInstallRoot($names);
        if ($why !== null) {
            return $this->refuse($why);
        }

        // 3. Paths that differ only in capitals, where either is a template: both are
        // refused, so archive order never decides which one Luster uses.
        $sameApartFromCapitals = [];
        foreach ($names as $name) {
            if (self::unsafeReason($name) === null) {
                $lower = strtolower($name);
                $sameApartFromCapitals[$lower] = ($sameApartFromCapitals[$lower] ?? 0) + 1;
            }
        }
        $collides = [];
        foreach ($names as $name) {
            $lower = strtolower($name);
            if (($sameApartFromCapitals[$lower] ?? 0) > 1 && self::unsafeReason($name) === null && $this->classify($name) !== null) {
                $collides[$lower] = true;
            }
        }
        unset($sameApartFromCapitals);

        // 4. The checks that don't need the content, and the declared total.
        $toRead   = [];
        $declared = 0;
        foreach ($names as $i => $name) {
            $unsafe = self::unsafeReason($name);
            if ($unsafe !== null) {
                $this->reject($name, $unsafe, null);
                continue;
            }
            $what = $this->classify($name);
            if (isset($collides[strtolower($name)])) {
                $this->reject($name, 'Another file in the ZIP has the same name apart from capitals, '
                    . 'so Luster can\'t tell which one Fanatically used.', $what);
                continue;
            }
            if ($what === null) {
                continue;
            }
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                $this->reject($name, 'Luster couldn\'t read it from the ZIP.', $what);
                continue;
            }
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) === true
                && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0xF000) === 0xA000) {
                $this->reject($name, 'It\'s a link to another file, which Luster doesn\'t follow.', $what);
                continue;
            }
            if ((int) ($stat['encryption_method'] ?? 0) !== 0) {
                $this->reject($name, 'It\'s encrypted.', $what);
                continue;
            }
            $size = (int) $stat['size'];
            if ($size > self::MAX_ENTRY_BYTES) {
                $this->reject($name, 'It\'s over 512 KB.', $what);
                continue;
            }
            $declared += $size;
            if ($declared > self::MAX_TOTAL_BYTES) {
                return $this->refuse('Its template files add up to more than 10 MB. Zip your Fanatically '
                    . 'templates folder and your fanlisting folders, not the whole site.');
            }
            $toRead[$i] = $size;
        }

        // 5. Read the shipped defaults and defaults.json first, so each template's
        // state is decided as it's read and nothing is held twice.
        foreach ([true, false] as $references) {
            foreach ($toRead as $i => $size) {
                $name = $names[$i];
                $what = (array) $this->classify($name);
                if (in_array($what['category'], ['default', 'defaults_json'], true) !== $references) {
                    continue;
                }
                $bytes = $this->readEntry($zip, $i, $size, $name, $what);
                if ($bytes === null) {
                    continue;
                }

                if ($what['category'] === 'defaults_json') {
                    $this->defaultHashes = self::parseDefaultsJson($bytes);
                } elseif ($what['category'] === 'default') {
                    $this->shippedDefaults[(string) $what['key']] = hash('sha256', $bytes);
                } else {
                    $sha   = hash('sha256', $bytes);
                    $state = $this->stateOf($what, $sha);
                    $this->entries[] = [
                        'path'      => $name,
                        'category'  => (string) $what['category'],
                        'kind'      => (string) $what['kind'],
                        'level'     => (string) $what['level'],
                        'folder'    => $what['folder'],
                        'known'     => (bool) $what['known'],
                        'note'      => $what['note'],
                        // A copy Fanatically never read where it is.
                        'unused'    => !empty($what['unused']),
                        'content'   => $bytes,
                        'sha256'    => $sha,
                        'state'     => $state['state'],
                        'reference' => $state['reference'],
                        'conflict'  => $state['conflict'],
                    ];
                }
            }
        }

        return true;
    }

    /**
     * One entry's text, or null (with the reason in getRejected()).
     *
     * The buffer is the entry's declared size plus one byte: PHP keeps the whole
     * buffer a read asks for, so asking for the 512 KB maximum every time held half a
     * megabyte per file. A file bigger than it says is refused, and since the
     * declared sizes are capped altogether, so is everything read.
     *
     * @param array<string, mixed> $what
     */
    private function readEntry(ZipArchive $zip, int $index, int $size, string $name, array $what): ?string
    {
        $bytes = $zip->getFromIndex($index, $size + 1);
        if (!is_string($bytes)) {
            $this->reject($name, 'Luster couldn\'t read it from the ZIP.', $what);
            return null;
        }
        if (strlen($bytes) > $size) {
            $this->reject($name, 'It\'s bigger than the ZIP says it is.', $what);
            return null;
        }
        if (!self::isPlainText($bytes)) {
            $this->reject($name, 'It isn\'t plain text (UTF-8).', $what);
            return null;
        }

        return $bytes;
    }

    /**
     * UTF-8 with no control characters but tab, line feed and carriage return.
     *
     * Templates and emails never need the others, and each would grow sixfold when
     * the preview is saved (JSON writes it as \u0001), so a ZIP inside the size caps
     * could still swell past what Luster can hold.
     */
    private static function isPlainText(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) !== 1;
    }

    /**
     * Sets installRoot from the names, or says why the ZIP can't be used.
     *
     * Fanatically's own page, email or default files decide (rootOf()); two such
     * folders refuse the ZIP. Without any, a lone `templates/style.css` outside a
     * fanlisting folder does: Fanatically deletes untouched templates, so an install
     * may have nothing but its stylesheet left. More than one such stylesheet, and
     * Luster can't tell which is Fanatically's, so each is listed (classify()).
     *
     * @param array<int, string> $names
     */
    private function findInstallRoot(array $names): ?string
    {
        $roots          = [];
        $styleFolders   = [];
        $listingFolders = [];
        foreach ($names as $name) {
            if (self::unsafeReason($name) !== null) {
                continue;
            }
            $root = self::rootOf($name);
            if ($root !== null) {
                $roots[$root] = true;
            } elseif (preg_match('#^(?:(.*)/)?templates/style\.css$#', $name, $m) === 1) {
                $styleFolders[$m[1] ?? ''] = true;
            } elseif (preg_match('#^(?:(.*)/)?templates/([^/]+\.php)$#', $name, $m) === 1 && in_array($m[2], self::LISTING_NAMES, true)) {
                $listingFolders[$m[1] ?? ''] = true;
            }
        }

        if (count($roots) > 1) {
            $list = array_map(static fn($r): string => $r === '' ? '(the top of the ZIP)' : (string) $r, array_keys($roots));
            sort($list);
            return 'It holds more than one Fanatically folder (' . implode(', ', $list) . '). Zip just the one you use.';
        }
        if ($roots === []) {
            $stylesheetOnly = array_diff_key($styleFolders, $listingFolders);
            $roots          = count($stylesheetOnly) === 1 ? $stylesheetOnly : [];
        }
        $this->installRoot = $roots === [] ? null : (string) array_key_first($roots);

        return null;
    }

    private function refuse(string $why): bool
    {
        $this->entries         = [];
        $this->rejected        = [];
        $this->defaultHashes   = [];
        $this->shippedDefaults = [];
        $this->installRoot     = null;
        $this->parseError      = $why;

        return false;
    }

    /** @param ?array<string, mixed> $what */
    private function reject(string $path, string $reason, ?array $what): void
    {
        $this->rejected[] = [
            // Shown as best it can be; a name that isn't UTF-8 or has control
            // characters is refused for that.
            'path'   => (string) preg_replace('/[\x00-\x1F\x7F]/', '?', mb_check_encoding($path, 'UTF-8') ? $path : mb_scrub($path, 'UTF-8')),
            'reason' => $reason,
            'kind'   => isset($what['kind']) ? (string) $what['kind'] : null,
            'level'  => isset($what['level']) ? (string) $what['level'] : null,
            'folder' => isset($what['folder']) ? (string) $what['folder'] : null,
            'known'  => !empty($what['known']),
            'note'   => isset($what['note']) ? (string) $what['note'] : null,
            'unused' => !empty($what['unused']),
        ];
    }

    // -------------------------------------------------------------------------
    // Names
    // -------------------------------------------------------------------------

    /**
     * A cheap first look, ignoring capitals and with "\" as "/": could this entry be a
     * template, a shipped default or defaults.json? Everything else in the ZIP is
     * passed over unread and unchecked.
     */
    private static function mightBeTemplate(string $name): bool
    {
        $path = strtolower(str_replace('\\', '/', $name));

        return preg_match(
            '#(?:^|/)(?:templates/(?:display/[^/]+\.php|email/[^/]+\.txt|style\.css|[^/]+\.php)'
            . '|admin/default-templates/(?:display/[^/]+\.php|email/[^/]+\.txt|style\.css|defaults\.json))$#',
            $path
        ) === 1;
    }

    /** macOS's `__MACOSX/` copies and `._*` files: not templates, and not worth a reason. */
    private static function isMacMetadata(string $name): bool
    {
        $segments = explode('/', str_replace('\\', '/', $name));
        foreach ($segments as $segment) {
            if (strcasecmp($segment, '__MACOSX') === 0) {
                return true;
            }
        }

        return str_starts_with((string) end($segments), '._');
    }

    /**
     * Why a path can't be used safely, or null when it can. Also what tells
     * TemplateRescueReportText which refused names a kept report may show as they are.
     */
    public static function unsafeReason(string $name): ?string
    {
        if (str_contains($name, "\0")) {
            return 'Its name has a NUL byte.';
        }
        if (preg_match('/[\x01-\x1F\x7F]/', $name) === 1) {
            return 'Its name has a control character.';
        }
        // Some ZIP tools store names in an old code page. Luster keeps names as text,
        // and a name that isn't UTF-8 couldn't be saved with the preview.
        if (!mb_check_encoding($name, 'UTF-8')) {
            return 'Its name isn\'t plain text (UTF-8).';
        }
        if (str_contains($name, '\\')) {
            return 'Its name has a backslash.';
        }
        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            return 'Its name is an absolute path.';
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return 'Its name points outside its folder.';
            }
            if (str_starts_with($part, '.')) {
                return 'Its name has a hidden part (starting with a dot).';
            }
        }

        return null;
    }

    /**
     * The install root this exact path proves, or null. Only Fanatically's own names
     * count, so another script's `templates/email/` in a whole-site ZIP doesn't look
     * like a second Fanatically folder.
     */
    private static function rootOf(string $path): ?string
    {
        if (preg_match('#^(?:(.*)/)?templates/display/([^/]+\.php)$#', $path, $m) === 1
            && (in_array($m[2], self::DISPLAY_NAMES, true) || self::collectiveKind($m[2]) !== null)) {
            return $m[1] ?? '';
        }
        if (preg_match('#^(?:(.*)/)?templates/email/([^/]+\.txt)$#', $path, $m) === 1
            && in_array($m[2], self::EMAIL_NAMES, true)) {
            return $m[1] ?? '';
        }
        if (preg_match('#^(?:(.*)/)?admin/default-templates/(?:display/[^/]+\.php|email/[^/]+\.txt|style\.css|defaults\.json)$#', $path, $m) === 1) {
            return $m[1] ?? '';
        }

        return null;
    }

    /** For `collective-<name>.php`, the <name> it's the collective version of; else null. */
    private static function collectiveKind(string $file): ?string
    {
        if (!str_starts_with($file, 'collective-')) {
            return null;
        }
        $kind = substr($file, strlen('collective-'));

        // collective-stats.php is a template of its own, not a version of stats.php.
        return $kind !== 'collective-stats.php' && $kind !== 'stats.php' && in_array($kind, self::DISPLAY_NAMES, true)
            ? $kind
            : null;
    }

    /**
     * What a safe path is, or null when Fanatically never reads it.
     *
     * category: 'display' / 'email' / 'style' for templates, 'default' (key) for a
     * shipped default, 'defaults_json'.
     *
     * @return ?array{category: string, kind?: string, level?: string, folder?: ?string, known?: bool, note?: ?string, unused?: bool, key?: string}
     */
    private function classify(string $path): ?array
    {
        $root = $this->installRoot;
        if ($root !== null) {
            $prefix = $root === '' ? '' : $root . '/';
            if ($prefix === '' || str_starts_with($path, $prefix)) {
                $what = $this->classifyInInstall(substr($path, strlen($prefix)));
                if ($what !== false) {
                    return $what;
                }
            }
        }

        // No Fanatically folder decided by its own files, and more than one stylesheet
        // (or one inside a fanlisting folder): list them rather than guess.
        if ($root === null && preg_match('#^(?:(.*)/)?templates/style\.css$#', $path, $m) === 1) {
            return self::listed('style', 'style.css', self::LEVEL_SITE, $m[1] ?? '',
                'Luster can\'t tell whether this is Fanatically\'s stylesheet. Download it to copy any styles you want into your site\'s stylesheet.');
        }

        // A fanlisting folder's own template: <folder>/templates/<name>.php.
        if (preg_match('#^(?:(.*)/)?templates/([^/]+\.php)$#', $path, $m) !== 1) {
            return null;
        }
        $folder = $m[1] ?? '';
        $file   = $m[2];
        $known  = in_array($file, self::DISPLAY_NAMES, true) || self::collectiveKind($file) !== null;
        if (!$known) {
            return null; // another script's template, in a whole-site ZIP
        }
        if ($root !== null && ($folder === $root || self::isInside($folder, $root === '' ? 'admin' : $root . '/admin')
            || self::isInside($folder, $root === '' ? 'templates' : $root . '/templates'))) {
            return $folder === $root
                ? ['unused' => true] + self::listed('display', $file, self::LEVEL_LISTING, $folder,
                    'This is in Fanatically\'s own templates folder, not a fanlisting\'s folder. Fanatically reads its templates from templates/display/ there, so this copy wasn\'t used.')
                : null;
        }
        if ($folder === '') {
            return self::listed('display', $file, self::LEVEL_LISTING, $folder,
                'Luster can\'t tell which fanlisting\'s folder this came from. Zip the fanlisting\'s folder itself, with its templates folder inside.');
        }
        if (!in_array($file, self::LISTING_NAMES, true)) {
            return ['unused' => true] + self::listed('display', $file, self::LEVEL_LISTING, $folder,
                'Fanatically never reads ' . $file . ' from a fanlisting\'s folder, so this copy wasn\'t used.');
        }

        return self::template('display', $file, self::LEVEL_LISTING, $folder);
    }

    /**
     * What a path inside the install root is; false when it's not one of the install's
     * own places (it may still be a fanlisting folder inside the install).
     *
     * @return array<string, mixed>|null|false
     */
    private function classifyInInstall(string $rel): array|null|false
    {
        if (preg_match('#^templates/display/([^/]+\.php)$#', $rel, $m) === 1) {
            if (in_array($m[1], self::DISPLAY_NAMES, true)) {
                return self::template('display', $m[1], self::LEVEL_SITE, null);
            }
            $kind = self::collectiveKind($m[1]);
            if ($kind !== null) {
                return self::template('display', $kind, self::LEVEL_COLLECTIVE, null);
            }

            return self::listed('display', $m[1], self::LEVEL_SITE, null, 'Luster doesn\'t know this file. It isn\'t one Fanatically 1.2.3 ships.');
        }
        if (preg_match('#^templates/email/([^/]+\.txt)$#', $rel, $m) === 1) {
            return in_array($m[1], self::EMAIL_NAMES, true)
                ? self::template('email', $m[1], self::LEVEL_SITE, null)
                : self::listed('email', $m[1], self::LEVEL_SITE, null, 'Luster doesn\'t know this email. It isn\'t one Fanatically 1.2.3 ships.');
        }
        if ($rel === 'templates/style.css') {
            return self::template('style', 'style.css', self::LEVEL_SITE, null);
        }
        if (preg_match('#^admin/default-templates/(display/[^/]+\.php|email/[^/]+\.txt|style\.css)$#', $rel, $m) === 1) {
            return ['category' => 'default', 'key' => $m[1]];
        }
        if ($rel === 'admin/default-templates/defaults.json') {
            return ['category' => 'defaults_json'];
        }

        return false;
    }

    private static function isInside(string $folder, string $parent): bool
    {
        return $folder === $parent || str_starts_with($folder, $parent . '/');
    }

    /** @return array{category: string, kind: string, level: string, folder: ?string, known: bool, note: ?string} */
    private static function template(string $category, string $kind, string $level, ?string $folder): array
    {
        return ['category' => $category, 'kind' => $kind, 'level' => $level, 'folder' => $folder, 'known' => true, 'note' => null];
    }

    /** @return array{category: string, kind: string, level: string, folder: ?string, known: bool, note: ?string} */
    private static function listed(string $category, string $kind, string $level, ?string $folder, string $note): array
    {
        return ['category' => $category, 'kind' => $kind, 'level' => $level, 'folder' => $folder, 'known' => false, 'note' => $note];
    }

    // -------------------------------------------------------------------------
    // Stock or edited
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $what
     * @return array{state: string, reference: ?string, conflict: ?string}
     */
    private function stateOf(array $what, string $sha): array
    {
        $unknown = ['state' => FanaticallyStockTemplates::UNKNOWN, 'reference' => null, 'conflict' => null];
        if (!$what['known']) {
            return $unknown;
        }

        $key = match ($what['category']) {
            'email' => 'email/' . $what['kind'],
            'style' => 'style.css',
            default => 'display/' . ($what['level'] === self::LEVEL_COLLECTIVE ? 'collective-' : '') . $what['kind'],
        };
        $state = FanaticallyStockTemplates::state($key, $sha, $this->shippedDefaults[$key] ?? null, $this->defaultHashes[$key] ?? null);

        // No Fanatically version ships this collective version, so it's the owner's own.
        if ($state['state'] === FanaticallyStockTemplates::UNKNOWN && $what['level'] === self::LEVEL_COLLECTIVE
            && !isset(FanaticallyStockTemplates::HASHES[$key])) {
            return ['state' => FanaticallyStockTemplates::CHANGED, 'reference' => FanaticallyStockTemplates::NOT_SHIPPED, 'conflict' => null];
        }

        return $state;
    }

    /**
     * defaults.json as a map of key → SHA-256, keeping only well-formed pairs.
     *
     * @return array<string, string>
     */
    private static function parseDefaultsJson(string $raw): array
    {
        if (strlen($raw) > 65536) { // 64 KB guard on the JSON itself
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $hashes = [];
        foreach ($decoded as $key => $hash) {
            if (!is_string($key) || !is_string($hash)) {
                continue;
            }
            if (preg_match('#^(?:display/[^/]+\.php|email/[^/]+\.txt|style\.css)$#', $key) !== 1) {
                continue;
            }
            if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
                continue;
            }
            $hashes[$key] = $hash;
        }

        return $hashes;
    }
}
