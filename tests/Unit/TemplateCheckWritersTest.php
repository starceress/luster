<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every change to what the all-templates report reads moves its revision on
 * (TemplateCheckRevision), or the report can show a week-old answer. This scans src/,
 * public/ and install/ for SQL that writes the tables the report reads, and fails on any
 * file that isn't on the reviewed list below, which says how its writes are covered. A
 * new writer has to be looked at and added.
 */
final class TemplateCheckWritersTest extends TestCase
{
    /** A write to one of the report's tables, the statement's first words and the table's name. */
    private const WRITE = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|REPLACE\s+INTO|DELETE\s+FROM|ALTER\s+TABLE|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?)\s+`?(?:lstr_fanlisting_settings|lstr_site_settings|lstr_email_templates|lstr_rules|lstr_addons|lstr_template_check_dismissals|owned|enth_fanlistings)\b/';

    /** How a file's writes are covered, with what it bumps through (null: it doesn't need to). */
    private const BUMPS = 'TemplateCheckRevision::';

    /**
     * Every file that writes the report's tables, and why that's covered.
     *
     * @var array<string, array{0: bool, 1: string}> path => [bumps itself, why]
     */
    private const REVIEWED = [
        'src/Repositories/ListingSettingsRepo.php'         => [true, 'its template setters bump (withBump); its other setters write columns the report doesn\'t read'],
        'src/Repositories/SiteSettingsRepo.php'            => [true, 'set() and setStrict() bump for the settings the report reads (readsSetting())'],
        'src/Repositories/EmailTemplateRepo.php'           => [true, 'every write bumps (withBump)'],
        'src/Addons/Rules/RulesRepo.php'                   => [true, 'every write bumps (withBump)'],
        'src/Support/EmailTemplateChanges.php'             => [true, 'write() bumps inside its transaction (withBump)'],
        'src/Controllers/Admin/AddonsController.php'       => [true, 'install is an unsafe write (aroundUnsafeWrite), uninstall bumps (withBump)'],
        'src/Controllers/Admin/ImportController.php'       => [true, 'the template rescue bumps before its commit; every import runs in duringImport()'],
        'src/Support/TemplateCheck/TemplateCheckRevision.php' => [false, 'the revision itself'],
        'src/Support/TemplateCheck/TemplateCheckDismissals.php' => [false, 'marks are applied when the report is read, so they don\'t change it'],
        'src/Controllers/Admin/ListingController.php'      => [false, 'purgeListingData() runs inside ListingRepo::removeListing(), an unsafe write (aroundUnsafeWrite)'],
        'src/Addons/Rules/RulesAddon.php'                  => [false, 'its install() runs inside AddonsController::install(), an unsafe write'],
        'src/Addons/Adoption/AdoptionAddon.php'            => [false, 'its install() runs inside AddonsController::install(), an unsafe write; its column isn\'t read'],
        'src/Import/AddonAutoInstaller.php'                => [false, 'runs only during an import (duringImport())'],
        'src/Import/EnthusiastImportSource.php'            => [false, 'runs only during an import (duringImport())'],
        'src/Import/FanaticallyImportSource.php'           => [false, 'runs only during an import (duringImport())'],
        'src/Import/ListingAdminImportSource.php'          => [false, 'runs only during an import (duringImport())'],
        'src/Repositories/FormQuestionRepo.php'            => [false, 'writes own_questions, which the report doesn\'t read'],
        'src/Support/AutoLinkCheck.php'                    => [false, 'writes its own state key, which the report doesn\'t read'],
        'src/Support/SettingClaim.php'                     => [false, 'claims its callers\' state keys (scheduled checks, feeds), never a template\'s'],
        'src/Support/NetworkUpdates/NetworkUpdatesRepo.php' => [false, 'writes the feeds\' own keys, which the report doesn\'t read'],
        'src/Support/ListingWordingUpgrade.php'            => [false, 'runs only in a migration: a Luster update rebuilds the report'],
        'src/Support/TruncatedEmailTemplateTypes.php'      => [false, 'runs only in a migration: a Luster update rebuilds the report'],
        'public/migrate/index.php'                         => [false, 'migrations: a Luster update rebuilds the report'],
        'install/index.php'                                => [false, 'a fresh install has no report yet'],
    ];

    /**
     * Writers of the listing registry, whose table name isn't in their SQL, and how many of
     * their writes bump around it (aroundUnsafeWrite), since the registry can be MyISAM:
     * a listing added or removed, and the fields saved.
     */
    private const REGISTRY = [
        'src/Repositories/ListingRepo.php' => 2,
        'src/Repositories/FieldRepo.php'   => 1,
    ];

    /** Writers whose writes need more than one kind of cover, and each call they make. */
    private const CALLS = [
        'src/Controllers/Admin/ImportController.php'  => ['TemplateCheckRevision::duringImport(', 'TemplateCheckRevision::bump($db);'],
        'src/Controllers/Admin/AddonsController.php'  => ['TemplateCheckRevision::aroundUnsafeWrite(', 'TemplateCheckRevision::withBump('],
        'src/Controllers/Admin/ListingController.php' => ['DELETE FROM lstr_template_check_dismissals'],
    ];

    public function testEveryWriterOfTheReportsTablesIsReviewed(): void
    {
        $root    = dirname(__DIR__, 2);
        $writers = [];
        foreach (['src', 'public', 'install'] as $top) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $top, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                if (preg_match(self::WRITE, (string) file_get_contents($file->getPathname())) === 1) {
                    $writers[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
                }
            }
        }
        sort($writers);

        self::assertSame([], array_values(array_diff($writers, array_keys(self::REVIEWED))), 'A file writes what the template check report reads: look at it and add it to REVIEWED');
        self::assertSame([], array_values(array_diff(array_keys(self::REVIEWED), $writers)), 'A reviewed file no longer writes the report\'s tables: take it off the list');
    }

    public function testTheWritersThatBumpDo(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::REVIEWED as $path => [$bumps, $why]) {
            if ($bumps) {
                self::assertStringContainsString(self::BUMPS, (string) file_get_contents($root . '/' . $path), $path . ': ' . $why);
            }
        }
        foreach (self::CALLS as $path => $calls) {
            foreach ($calls as $call) {
                self::assertStringContainsString($call, (string) file_get_contents($root . '/' . $path), $path);
            }
        }
        foreach (self::REGISTRY as $path => $writes) {
            self::assertSame($writes, substr_count((string) file_get_contents($root . '/' . $path), 'TemplateCheckRevision::aroundUnsafeWrite('), $path);
        }
    }
}
