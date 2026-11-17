<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Decides how a Fanatically site-wide template, saved as Luster's Global Template,
 reaches each listing, so every listing keeps showing what Fanatically showed it.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\SuccessRenderer;

/**
 * Fanatically showed a listing the template in its own folder when it had one, and
 * the site-wide template otherwise. Luster's Global Template reaches every listing
 * without a template of its own. So once a site-wide template becomes the Global
 * Template, a listing whose folder held something else would start showing the
 * site-wide one. That listing is pinned: given a template of its own, saved in the
 * same import, so it keeps looking the way it did.
 *
 * For one listing and one template:
 * - no file in its folder: no pin. It shows the Global Template, as it showed the
 *   site-wide one in Fanatically;
 * - a file that translates: no pin. It's offered as the listing's own row, and a
 *   row that comes out the same as the site-wide one says so (sameAsSiteWide());
 * - only Fanatically's untouched default: pinned to Luster's standard template
 *   (STOCK);
 * - a file that can't come over (refused, or unreadable): pinned to what the
 *   listing shows in Luster right now (CURRENT).
 * A listing that already has a Luster template of its own needs no pin; the caller
 * checks that, since it's in the database.
 *
 * Templates are decided one row at a time here. Fanatically's affiliates page is
 * two files joined into one template: the row carrying a folder's page has the
 * state of the whole page, made from that folder's files, else the site-wide ones,
 * else Fanatically's defaults; the other file there is joined to it and skipped,
 * and so is an unreadable affiliate-item.php its page never drew (ImportController
 * works both out). The owned and wishlist items join their pages later (5B-4).
 *
 * The Success Message (SUCCESS) is made the same way from up to four files (the
 * thank-you messages in join.php, update.php, lostpass.php and delete.php), so it's
 * decided per place, not per file: the row that carries a place's message has a
 * 'success' part of its own, next to its own translation, with the state of the
 * whole message. The other files there have none. A file that couldn't be read
 * changes its folder's message, so it counts as one that can't come over.
 *
 * Pure: reads nothing, writes nothing.
 */
final class TemplateRescueScope
{
    public const STOCK   = 'stock';
    public const CURRENT = 'current';

    /** The listing template made of several files' thank-you messages, kept in a row's 'success' part. */
    public const SUCCESS = 'success_template';

    /**
     * The templates for which Luster's standard text, saved as a listing's own,
     * draws the same page as nothing saved. The others are drawn by the embed's own
     * code when nothing's saved, which looks a little different (Join gains a
     * heading, for one), so a pin to the standard text says so on the preview. The
     * real-database check draws each one both ways and fails when this list is
     * wrong, so it can't drift when an embed changes. (The Success Message's default
     * gives each moment's built-in sentence, as nothing saved does.)
     */
    public const PIN_RENDERS_THE_SAME = [
        'stats_template',
        'success_template',
    ];

    /** Luster's standard text for a listing template, which a STOCK pin saves. */
    public static function standardText(string $column): string
    {
        return match ($column) {
            'stats_template'              => ListingSettingsRepo::defaultStatsTemplate(),
            'join_form_template'          => ListingSettingsRepo::defaultJoinFormTemplate(),
            'update_form_template'        => ListingSettingsRepo::defaultUpdateFormTemplate(),
            'reset_form_template'         => ListingSettingsRepo::defaultResetFormTemplate(),
            'affiliates_section_template' => ListingSettingsRepo::defaultAffiliatesSectionTemplate(),
            'codes_template'              => ListingSettingsRepo::defaultCodesTemplate(),
            self::SUCCESS                 => SuccessRenderer::defaultListingTemplate(),
            default                       => throw new \InvalidArgumentException('Not a listing template: ' . $column),
        };
    }

    /**
     * The site-wide row for each listing template that will import: the ones that
     * can become Global Templates. For the Success Message, the row carrying the
     * site's message, when that message can come over (its own sha).
     *
     * @param list<array<string, mixed>> $rows    the preview's rows
     * @param list<string>               $columns the listing templates
     * @return array<string, array{id: int, sha: string}>
     */
    public static function siteWide(array $rows, array $columns): array
    {
        $siteWide = [];
        foreach ($rows as $row) {
            if (($row['level'] ?? '') !== ZipTemplateReader::LEVEL_SITE) {
                continue;
            }
            $key = $row['target_template_key'] ?? null;
            if (!empty($row['importable']) && is_string($key) && in_array($key, $columns, true)) {
                $siteWide[$key] ??= ['id' => (int) $row['id'], 'sha' => (string) ($row['translated_sha256'] ?? '')];
            }
            if (!empty($row['success']['importable']) && in_array(self::SUCCESS, $columns, true)) {
                $siteWide[self::SUCCESS] ??= ['id' => (int) $row['id'], 'sha' => (string) ($row['success']['translated_sha256'] ?? '')];
            }
        }

        return $siteWide;
    }

    /**
     * Every file in a fanlisting folder that's one of the listing templates, readable
     * or not, with what it can do: 'import', 'stock' (Fanatically's untouched
     * default) or 'refused' (can't come over, or couldn't be read). Files Luster
     * doesn't know, or that Fanatically never read there, aren't in it.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $rejected files that couldn't be read (path, kind, level, folder)
     * @param list<string>               $columns
     * @return list<array{folder: string, column: string, state: string, path: string}>
     */
    public static function listingFiles(array $rows, array $rejected, array $columns): array
    {
        $success = in_array(self::SUCCESS, $columns, true);
        $files   = [];
        foreach ($rows as $row) {
            if (($row['level'] ?? '') !== ZipTemplateReader::LEVEL_LISTING || empty($row['known'])
                || ($row['category'] ?? '') !== 'display') {
                continue;
            }
            $folder = (string) ($row['folder'] ?? '');
            $path   = (string) ($row['source_path'] ?? '');
            // The folder's Success Message, from the row that carries it, whatever its
            // own file can do.
            if ($success && isset($row['success'])) {
                $files[] = ['folder' => $folder, 'column' => self::SUCCESS, 'state' => self::stateOf((array) $row['success']), 'path' => $path];
            }
            // Half of an affiliates page whose other file carries it: that row decides.
            if (isset($row['joined_to'])) {
                continue;
            }
            $column = FanaticallyTemplateTranslator::targetFor('templates/display/' . (string) ($row['kind'] ?? ''));
            if ($column === null || !in_array($column, $columns, true)) {
                continue;
            }
            $files[] = ['folder' => $folder, 'column' => $column, 'state' => self::stateOf($row), 'path' => $path];
        }
        foreach ($rejected as $entry) {
            if (($entry['level'] ?? null) !== ZipTemplateReader::LEVEL_LISTING || !is_string($entry['kind'] ?? null)) {
                continue;
            }
            // Like a row: one Fanatically never read there (a copy at the top of its
            // own templates folder, say) isn't a fanlisting's file, and doesn't make
            // its folder one. An older saved preview's files have no 'known'.
            if (array_key_exists('known', $entry) && empty($entry['known'])) {
                continue;
            }
            $folder = (string) ($entry['folder'] ?? '');
            $path   = (string) ($entry['path'] ?? '');
            // A page with a thank-you message Luster can't read changes its folder's
            // Success Message, whichever file carries the rest of it.
            if ($success && isset(FanaticallyTemplateTranslator::SUCCESS_FILES[$entry['kind']])) {
                $files[] = ['folder' => $folder, 'column' => self::SUCCESS, 'state' => 'refused', 'path' => $path];
            }
            // An affiliate-item.php no page ever drew can't change what one looked like.
            if (!empty($entry['unused'])) {
                continue;
            }
            $column = FanaticallyTemplateTranslator::targetFor('templates/display/' . $entry['kind']);
            if ($column === null || !in_array($column, $columns, true)) {
                continue;
            }
            $files[] = ['folder' => $folder, 'column' => $column, 'state' => 'refused', 'path' => $path];
        }

        return $files;
    }

    /**
     * What a row, or a row's Success Message part, can do: 'import', 'stock'
     * (Fanatically's untouched default) or 'refused'.
     *
     * @param array<string, mixed> $part
     */
    private static function stateOf(array $part): string
    {
        return !empty($part['importable']) ? 'import' : (!empty($part['stock']) ? 'stock' : 'refused');
    }

    /**
     * For each template that can become a Global Template, the fanlisting folders
     * holding their own version of it, whatever that file can do. Each one decides
     * how the Global Template reaches its listing: a pin, a row of its own, or (set
     * to "Don't import") nothing. So the Global Template can't be saved until every
     * one of these folders has been matched or set to "Don't import". The caller
     * checks that, since the matches and the folder limit are its own.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $rejected
     * @param list<string>               $columns
     * @return array<string, list<string>> column => folders, in the order the ZIP lists them
     */
    public static function foldersDeciding(array $rows, array $rejected, array $columns): array
    {
        $siteWide = self::siteWide($rows, $columns);
        $folders  = [];
        foreach (self::listingFiles($rows, $rejected, $columns) as $file) {
            if (isset($siteWide[$file['column']])) {
                $folders[$file['column']][$file['folder']] = true;
            }
        }

        // A folder called "12" is an int key now.
        return array_map(static fn(array $set): array => array_map('strval', array_keys($set)), $folders);
    }

    /**
     * The listings to pin for each template that can become a Global Template, and
     * why. Whether the Global Template is really being saved, and whether a listing
     * already has a template of its own, is the caller's to check. So is whether
     * every folder in foldersDeciding() was decided: one that wasn't isn't in
     * $folderListings, so its listing would get no pin.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $rejected
     * @param array<string, int>         $folderListings folder => listing id (matched folders only)
     * @param list<string>               $columns
     * @return array<string, array<int, array{kind: string, paths: list<string>}>> column => listing id => pin
     */
    public static function pins(array $rows, array $rejected, array $folderListings, array $columns): array
    {
        $siteWide = self::siteWide($rows, $columns);

        // What each listing's folders hold for each template.
        $held = [];
        foreach (self::listingFiles($rows, $rejected, $columns) as $file) {
            $listingId = $folderListings[$file['folder']] ?? 0;
            if ($listingId <= 0 || !isset($siteWide[$file['column']])) {
                continue;
            }
            $held[$file['column']][$listingId][] = $file;
        }

        $pins = [];
        foreach ($held as $column => $listings) {
            foreach ($listings as $listingId => $files) {
                $states = array_column($files, 'state');
                if (in_array('import', $states, true)) {
                    continue; // offered as the listing's own row
                }
                $pins[$column][$listingId] = [
                    'kind'  => in_array('refused', $states, true) ? self::CURRENT : self::STOCK,
                    'paths' => array_column($files, 'path'),
                ];
            }
        }

        return $pins;
    }

    /**
     * Listing folder rows that come out exactly like the site-wide one for the same
     * template. Imported together with it, such a row adds nothing for a listing
     * with no template of its own, so it's skipped there.
     *
     * Decided per template, since a row can carry two (a form page and its
     * place's Success Message): a folder's join.php can match the site-wide form
     * and still bring thank-you words of its own, or the other way round.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $columns
     * @return array<int, array<string, true>> row number => template => true
     */
    public static function sameAsSiteWide(array $rows, array $columns): array
    {
        $siteWide = self::siteWide($rows, $columns);
        $same     = [];
        foreach ($rows as $row) {
            if (($row['level'] ?? '') !== ZipTemplateReader::LEVEL_LISTING) {
                continue;
            }
            $id  = (int) $row['id'];
            $key = $row['target_template_key'] ?? null;
            if (!empty($row['importable']) && is_string($key) && isset($siteWide[$key])
                && hash_equals($siteWide[$key]['sha'], (string) ($row['translated_sha256'] ?? ''))) {
                $same[$id][$key] = true;
            }
            if (!empty($row['success']['importable']) && isset($siteWide[self::SUCCESS])
                && hash_equals($siteWide[self::SUCCESS]['sha'], (string) ($row['success']['translated_sha256'] ?? ''))) {
                $same[$id][self::SUCCESS] = true;
            }
        }

        return $same;
    }
}
