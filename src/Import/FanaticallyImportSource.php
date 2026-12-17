<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import adapter for Fanatically 1.x databases. Fanatically is a newer fanlisting
 management script with a central member table, JSON-encoded affiliate mappings,
 and a configurable table prefix (default fanatic_). This adapter imports
 listings, members, categories, affiliates, joined listings, codes, site
 settings, and (when the corresponding add-ons are installed) wishlist entries,
 KIM sign-ups, and adoption applications. Custom member fields are parsed from
 the Fanatically JSON field definitions.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Addons\Adoption\AdoptionAddon;
use Luster\Addons\Kim\KimAddon;
use Luster\Addons\Wishlist\WishlistAddon;
use Luster\Models\AdditionalField;
use Luster\Repositories\ImportRecordRepo;
use Luster\Repositories\PendingUpdateRepo;
use Luster\Support\ExpectedFailure;
use Luster\Support\RequiredColumns;
use Luster\Support\WebLink;
use PDO;

/**
 * Import adapter for Fanatically 1.x databases.
 *
 * Fanatically uses a central member table with JSON-encoded custom field
 * definitions, JSON-encoded affiliate listing mappings, and a configurable table
 * prefix (default "fanatic_"). This adapter imports listings, members, categories,
 * affiliates, joined listings, fan graphic codes, and non-sensitive site settings.
 * When the corresponding add-ons are installed it also imports wishlist entries,
 * KIM sign-ups, and adoption applications. Table prefix validation is enforced via
 * assertValidPrefix() before any SQL interpolation.
 */
final class FanaticallyImportSource implements ImportSourceInterface, WritesMembers, MatchesAddresses
{
    private const CHUNK = 500;

    /**
     * The email column a member table this import creates gets on MySQL and MariaDB
     * (createMemberTable()), so the Preview compares addresses for a table that isn't
     * there yet the way it will (AddressMatcher::trackNew()).
     */
    private const NEW_MEMBER_EMAIL_TYPE      = 'varchar';
    private const NEW_MEMBER_EMAIL_LENGTH    = 255;
    private const NEW_MEMBER_TABLE_CHARSET   = 'utf8mb4';
    private const NEW_MEMBER_TABLE_COLLATION = 'utf8mb4_unicode_ci';

    /** The columns createMemberTable() gives a new member table, before its field columns. */
    private const NEW_MEMBER_COLUMNS_OWNED = ['email', 'name', 'country', 'url', 'pending', 'password', 'showemail', 'showurl', 'added'];
    private const NEW_MEMBER_COLUMNS_ENTH  = ['id', 'email', 'name', 'country', 'url', 'approved', 'password', 'showemail', 'showurl', 'added', 'updated'];

    /**
     * Whether someone is on Luster's KIM list for a listing: runKim() and the Preview
     * walk ask the database this, so its email column's collation decides.
     */
    private const KIM_FIND = 'SELECT id FROM lstr_kim_members WHERE fanlisting_id = :fid AND email = :email LIMIT 1';

    /** The email column the KIM add-on gives lstr_kim_members (KimAddon::install()), for a Preview before it's installed. */
    private const KIM_EMAIL_TYPE      = 'varchar';
    private const KIM_EMAIL_LENGTH    = 255;
    private const KIM_TABLE_CHARSET   = 'utf8mb4';
    private const KIM_TABLE_COLLATION = 'utf8mb4_unicode_ci';

    /** Shown on the Preview's Members row when it has no connection of its own to compare addresses on. */
    private const NO_OWN_CONNECTION = "open a second connection to its own database to compare your members' addresses with the ones it has";

    // Settings keys never imported into Luster.
    private const EXCLUDED_SETTINGS = [
        'smtp_enabled', 'smtp_host', 'smtp_port', 'smtp_encryption',
        'smtp_username', 'smtp_password',
        'admin_username', 'admin_password_hash', 'api_key',
        'bridge_la_enabled', 'bridge_enth_enabled',
        'import_codesort_enabled', 'import_bellabuffs_enabled', 'import_kimadmin_enabled',
    ];

    /**
     * Names a custom field can't keep (see AdditionalField::RESERVED_NAMES).
     * A clashing field gets a _2/_3 suffix instead.
     */
    private const RESERVED_FIELD_NAMES = AdditionalField::RESERVED_NAMES;

    /** Same limit as the admin Fields form, so an imported field can be edited there. */
    private const FIELD_NAME_MAX = 30;

    /**
     * Shown when the Luster database uses the standard Enthusiast layout (no
     * `owned` table). Luster's own installer always creates the unprefixed
     * layout, and this importer's enth_fanlistings branches have never been
     * tested end to end, so the import is refused before anything is written
     * until they are.
     */
    private const ENTH_LAYOUT_UNSUPPORTED =
        "This Luster database uses the older Enthusiast table layout (enth_ tables), and the Fanatically import can't write to that layout yet.";

    /**
     * Shown when the source has custom fields but Luster can't remember which
     * field got which name (no metadata_json, added by Migration 91). Without
     * that, a repeat import can't tell its own fields from the listing's and
     * would give them new names every time, so the import waits for it.
     */
    private const FIELD_NAMES_NEED_MIGRATION =
        "Your Fanatically listings have custom fields, and Luster needs a database update to keep track of them between imports. Run the migration page first (Luster needs Migration 91), then import again.";

    /**
     * Shown when the field names Luster already has (stored by earlier imports,
     * or a listing's own fields) couldn't be read. Naming fields without them
     * could hand an existing column to a different field, so nothing is imported.
     */
    private const FIELD_NAMES_UNREADABLE =
        "Luster couldn't read the custom field names it already has (from earlier imports, or your listings' own fields), so it can't tell which columns belong to which field. Try the import again.";

    /**
     * Shown when Luster couldn't read part of its own database that decides where
     * listings go: its listings, its import records, or which tables exist (or
     * whether import records can hold field names, the lifecycle table an
     * unknown date, or the previous-owners table is there). Read as "nothing
     * there", that could put a listing into another one, hand it someone else's
     * table, or write a Closed listing or previous owners Luster can't hold.
     */
    private const TARGET_UNREADABLE =
        "Luster couldn't read part of its own database (its listings, its import records, its list of tables, its Closed and Adopted Out listings or its previous owners), so it can't tell where your Fanatically listings belong. Try the import again; if it keeps happening, run the migration page first.";

    /**
     * Shown when some Fanatically listings have previous owners but Luster's
     * table for them (Migration 102) isn't there yet. Nothing is written first.
     */
    private const PREVIOUS_OWNERS_NEED_MIGRATION =
        "Some of your Fanatically listings have previous owners, and Luster needs a database update before it can bring them over. Run the migration page first (Luster needs Migration 102), then import again.";

    /**
     * Shown when a failed save couldn't be undone and the database is still in
     * the middle of it. Anything run after it (member tables, the SQL dump
     * clean-up) would save it half-done, so the import stops right there. The
     * error above it says what to check first (a listing it may have left).
     */
    private const TRANSACTION_LEFT_OPEN =
        "Luster couldn't finish undoing a save that failed, so the import stopped right there, before changing anything else. Nothing after that point was imported. Reload the page and do what the errors above say, then import again with Overwrite.";

    /** Shown when the queued-update step wasn't given its locks (useLocks()). */
    private const QUEUE_NEEDS_LOCKS =
        "Luster couldn't lock members' addresses for this step, so no queued updates were imported, to keep them from crossing with a fan's own update. Try the import again from the import page.";

    /**
     * Shown by the Members and queued updates steps when where the members end
     * couldn't be read (membersBound()): what went wrong, then what wasn't read.
     */
    private const BOUND_UNREAD = "Luster couldn't find where your Fanatically members end (%s), so no %s were read. Try the import again.";

    /** Shown when lstr_pending_updates has no import_ref yet (Migration 115). */
    private const QUEUE_NEEDS_MIGRATION =
        "Queued updates can't be imported yet: run the migration page first (Luster needs Migration 115), then import again.";

    /** Why a member's request wasn't queued: their address lock was busy. */
    private const QUEUE_ADDRESS_BUSY =
        "Someone was using this member's address in Luster at the time, so their request wasn't queued. Run the import again.";

    /** Shown when the queued-update step found the run lock gone, or couldn't check it. */
    private const RUN_LOCK_LOST =
        "The import lost its hold on Luster's database while it was queuing member updates, so another import could have started. It stopped right there, before changing anything else. The rows above show what was saved before that. Import again.";

    /**
     * Shown when some Fanatically listings are Closed or Adopted Out but Luster's
     * lifecycle table can't hold an unknown date yet (Migration 108, or the table
     * itself from Migration 93). Fanatically keeps no closing date, so those
     * listings need one, and writing them anyway would fail partway through.
     */
    private const LIFECYCLE_NEEDS_MIGRATION =
        "Some of your Fanatically listings are Closed or Adopted Out, and Luster needs a database update before it can bring them over that way. Run the migration page first (Luster needs Migration 108), then import again.";

    /**
     * Shown when the Fanatically site's settings couldn't be read to find its
     * address, which is what tells one Fanatically site from another (see
     * FanaticallySourceKey). Read as "no address", it would refuse anyway, but
     * with the wrong reason.
     */
    private const SITE_URL_UNREADABLE =
        "Luster couldn't read this Fanatically site's settings to find its Installation URL, which is how it tells one Fanatically site from another. Check the connection details and try again, or type a Source ID on the Options step.";

    /**
     * Shown when a ticked step keeps import records (lstr_import_records) but
     * Migration 115 hasn't made the table yet. Without them, a second import
     * would add copies, so nothing is written first.
     */
    private const RECORDS_NEED_MIGRATION =
        "Luster needs a database update before it can keep track of what it imports from Fanatically, so importing again updates things instead of adding copies. Run the migration page first (Luster needs Migration 115), then import again.";

    /**
     * The optional parts of a Fanatically database capabilityStates() checks, and how
     * capabilityRefusal() names one it couldn't check. {p} is the table prefix.
     */
    private const CAPABILITY_PARTS = [
        'listing_categories' => 'a table of listing categories ({p}listing_categories)',
        'joined_categories'  => 'a table of joined listing categories ({p}joined_categories)',
        'wishlist'           => 'a Wishlist table ({p}wishlist)',
        'kim'                => 'a KIM table ({p}kim)',
        'adoption'           => 'an adoption applications table ({p}adoption_applications)',
        'pending_update'     => 'queued member updates (the pending_update column in {p}members)',
        'parent_id'          => 'sub-categories (the parent_id column in {p}categories)',
        'origins'            => 'the old Listing Admin and Enthusiast numbers (the data_source and ext_listing_id columns in {p}listings)',
        'fff_ids'            => 'FansFansFans IDs (the fansfansfans_id column in {p}listings)',
    ];

    /** Starts every Preview note whose number Luster couldn't read (unreadNote()). */
    private const COULDNT_CHECK = "Couldn't check — ";

    /** unreadNote()'s ending on a row with no numbers. */
    private const UNREAD_ROW = 'so this row has no numbers';

    /** unreadNote()'s ending on a note that would have had a number. */
    private const UNREAD_COUNT = "so it can't say how many there are";

    /** Shown when the Fanatically listings themselves couldn't be read. */
    private const SOURCE_LISTINGS_UNREADABLE =
        "Luster couldn't read your Fanatically listings, so it couldn't work out their custom fields. Check the connection details and try the import again.";

    /** Shown when Migration 104's column couldn't be checked, which isn't the same as it being missing. */
    private const CODES_CHECK_FAILED = "Couldn't check how Luster keeps track of imported codes, so no codes were imported.";

    /** Shown when lstr_codes has no import_ref or import_source_file yet (Migration 104). */
    private const CODES_NEED_MIGRATION =
        "Codes can't be imported yet: run the migration page first (Luster needs Migration 104), then import again.";

    /** Shown when Luster's own codes couldn't be read, so it can't tell which ones it already has. */
    private const CODES_UNREADABLE = "Couldn't read the codes Luster already has, so no codes were imported.";

    /** Why a code with no ID can't be imported: its import_ref is made from the ID. */
    private const CODE_HAS_NO_ID = "It has no ID in Fanatically, so Luster can't keep track of it between imports.";

    /** Why a listing code whose import_ref is on a collective code in Luster is left alone. */
    private const CODE_IS_COLLECTIVE_HERE = 'It was imported before, and is a collective code in Luster now, so it was left alone.';

    /** Why a collective code whose import_ref is on a listing's code in Luster is left alone. */
    private const CODE_IS_IN_A_LISTING_HERE = "It was imported before, and belongs to a listing in Luster now, so it was left alone.";

    /** Why a code that was about to be claimed is left alone: something else gave it an import_ref first. */
    private const CODE_CLAIM_LOST = 'It changed in Luster during the import, so it was left alone. Run the import again.';

    /** Why a code Overwrite was updating wasn't: it was deleted from Luster first. */
    private const CODE_GONE = "It was deleted from Luster during the import, so it wasn't updated. Run the import again to bring it back.";

    /** lstr_code_sizes.label, in characters. */
    private const CODE_SIZE_LABEL_LIMIT = 100;

    /** The largest width or height the code tables can hold (SMALLINT UNSIGNED). */
    private const CODE_DIMENSION_LIMIT = 65535;

    /** What runListings() gives a new `owned` row itself. See RequiredColumns. */
    private const OWNED_INSERT_COLUMNS = ['dbtable', 'title', 'subject', 'url', 'catid', 'category_id', 'status', 'opened', 'additional'];

    /** How a code's size is told apart: see planListingCodes(). */
    private const CODE_NO_SIZE     = 'none';
    private const CODE_STORED_SIZE = 'id:';
    private const CODE_NEW_SIZE    = 'new:';

    private ?\ZipArchive $activeZip = null;

    /** The uploaded ZIP's pictures, read once (ZIP mode only). */
    private ?ZipImageIndex $zipIndex = null;

    /**
     * Where pictures are downloaded from: the Live Site URL typed in the wizard,
     * else the site address saved in Fanatically (pictureSite()). '' in ZIP mode.
     */
    private string $pictureSite = '';

    /** @var array<string, int> A host → how many downloads in a row it didn't answer. */
    private array $unanswered = [];

    /** @var array<string, true> Hosts Luster stopped trying this run (UNANSWERED_LIMIT). */
    private array $stoppedHosts = [];

    /** @var array<string, true> Code donor websites runCodes() didn't keep (keptWebsite()). */
    private array $droppedWebsites = [];

    /** Downloads from one site that get no answer in a row before Luster stops trying it. */
    private const UNANSWERED_LIMIT = 3;

    /** @var (callable(array): array)|null One HTTP request for ImageMigrator. Tests only. */
    private $imageTransfer;

    /** See refsHaveMetadata(). */
    private ?bool $refsHaveMetadata = null;

    /** Set by finishFailedTransaction() when a rollback left a transaction open; run() stops. */
    private bool $transactionLeftOpen = false;

    /**
     * Set when the members or queued-update step finds the run lock gone, or can't
     * check it (loseRunLock()); run() stops. Another import could have started by then.
     */
    private bool $runLockLost = false;

    /** What the "Import stopped" row says when runLockLost: which step it happened in. */
    private string $runLockLostMessage = self::RUN_LOCK_LOST;

    /**
     * The run lock the caller holds around run(), and the address lock each member
     * and queued request is saved under (see useLocks()). Null when none were given.
     */
    private ?ImportLocks $locks = null;

    /**
     * Opens a connection of its own to Luster's database, for the Preview's address
     * matching (useOwnConnection()). Null when none was given.
     *
     * @var (\Closure(): PDO)|null
     */
    private ?\Closure $ownConnection = null;

    /**
     * This Fanatically site's source key (FanaticallySourceKey), worked out at the
     * start of every preview and import. Null until then, and when no step that
     * needs it was ticked.
     */
    private ?string $sourceKey = null;

    /** Where $sourceKey came from: 'override' (typed) or 'site_url'. */
    private string $sourceKeyOrigin = '';

    /**
     * What run()'s report header says about this Fanatically database
     * (ImportResult::$sourceInfo): the Source ID, its version stamp and its
     * optional parts. Filled at the start of every run.
     *
     * @var array<string,mixed>
     */
    private array $sourceInfo = [];

    /**
     * Each Fanatically listing the Listings step read and what happened to it
     * (ImportResult::$listingMap). Empty until that step has run.
     *
     * @var list<array{id:int,title:string,luster_id:int|null,outcome:string,reason:string}>
     */
    private array $listingMap = [];

    /** Folder that holds uploads/: the real public/ folder unless a test points it elsewhere. */
    private readonly string $publicDir;

    /**
     * @param callable|null $imageTransfer One HTTP request for ImageMigrator (see its
     *                                     constructor). Injected by tests only.
     */
    public function __construct(?string $publicDir = null, ?callable $imageTransfer = null)
    {
        $this->publicDir     = rtrim($publicDir ?? dirname(__DIR__, 2) . '/public', '/\\');
        $this->imageTransfer = $imageTransfer;
    }

    /**
     * Validates a table prefix string against the same pattern as Database::validatePrefix().
     * Only [a-zA-Z0-9_] characters are allowed. An empty string is valid (prefix-less install).
     *
     * @throws \RuntimeException when the prefix contains illegal characters.
     */
    private static function assertValidPrefix(string $prefix): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
            throw new ImportFailure(
                "Invalid table prefix: '{$prefix}'. Only [a-zA-Z0-9_] allowed."
            );
        }
    }

    // -----------------------------------------------------------------------
    // ImportSourceInterface
    // -----------------------------------------------------------------------

    public function getName(): string
    {
        return 'Fanatically';
    }

    public function testConnection(array $credentials): ?string
    {
        try {
            $pdo    = $this->openConnection($credentials);
            $prefix = $credentials['fn_prefix'] ?? 'fanatic_';
            if ($prefix !== '') {
                self::assertValidPrefix($prefix);
            }
            foreach (["{$prefix}settings", "{$prefix}listings", "{$prefix}members"] as $tbl) {
                $stmt = $pdo->query("SHOW TABLES LIKE '{$tbl}'");
                if (!$stmt || $stmt->fetchColumn() === false) {
                    return "Required table `{$tbl}` not found. Check the table prefix (configured: '{$prefix}').";
                }
            }
            return null;
        } catch (\Throwable $e) {
            return ImportError::message($e);
        }
    }

    public function openConnection(array $credentials): PDO
    {
        if (isset($credentials['fn_prefix']) && $credentials['fn_prefix'] !== '') {
            self::assertValidPrefix((string) $credentials['fn_prefix']);
        }

        return SourceConnection::open($credentials);
    }

    public function detectSchema(PDO $source): string
    {
        return 'fanatically_1x';
    }

    // -----------------------------------------------------------------------
    // Preview (read-only)
    // -----------------------------------------------------------------------

    public function preview(PDO $source, PDO $target, ImportOptions $options): ImportPreview
    {
        // What the walk keeps on its own connection (FanaticallyRunPlan::$matcher) is
        // dropped when the Preview is done, however it ends.
        $plan = new FanaticallyRunPlan();
        try {
            return $this->previewWith($source, $target, $options, $plan);
        } finally {
            $plan->close();
        }
    }

    /** preview() itself, walking the import into $plan (which preview() closes). */
    private function previewWith(PDO $source, PDO $target, ImportOptions $options, FanaticallyRunPlan $plan): ImportPreview
    {
        $p = $options->tablePrefix . $options->fnTablePrefix;
        if ($p !== '') {
            self::assertValidPrefix($p);
        }
        $rows   = [];
        $states = $this->capabilityStates($source, $p);

        if ($this->detectTargetSchema($target) !== 'enthusiast_unprefixed') {
            return new ImportPreview([[
                'type' => 'Database layout', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . self::ENTH_LAYOUT_UNSUPPORTED],
            ]], 'fanatically_1x', false);
        }

        // A part Luster couldn't check stops here, the same as in run().
        $capsRefusal = self::capabilityRefusal($states, $p);
        if ($capsRefusal !== null) {
            return new ImportPreview([[
                'type' => 'Fanatically database', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . $capsRefusal],
            ]], 'fanatically_1x', false);
        }
        $caps = self::capabilityFlags($states);

        // Which Fanatically site this is, before anything else reads Luster's records.
        $keyRefusal = $this->resolveSourceKey($source, $p, $options);
        if ($keyRefusal !== null) {
            return new ImportPreview([[
                'type' => 'Source ID', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . $keyRefusal],
            ]], 'fanatically_1x', false);
        }
        $recordsRefusal = $this->importRecordsRefusal($target, $options, $caps);
        if ($recordsRefusal !== null) {
            return new ImportPreview([[
                'type' => 'Database update', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . $recordsRefusal],
            ]], 'fanatically_1x', false);
        }

        // Same custom-field names (and renames) the import will use, from the same
        // up-front reads of Luster's own database, and the same listing matches. The
        // table list too, which new listings' member tables are named around.
        $fieldPlans     = [];
        $fieldNotes     = [];
        $fieldError     = null;
        $listingMatches = [];
        $listingRows    = []; // the Fanatically listings all of that was worked out from
        $state          = null;
        if ($options->importListings) {
            $state = $this->readListingTargetState($target, $this->detectTargetSchema($target), true, $options->fnMatchEarlier);
            if ($state === null) {
                return new ImportPreview([[
                    'type' => 'Database', 'found' => 0, 'import' => 0, 'skip' => 0,
                    'warnings' => ["Can't import — " . self::TARGET_UNREADABLE],
                ]], 'fanatically_1x', false);
            }
            [$fieldPlans, $fieldNotes, $fieldError, $listingMatches, $listingRows] = $this->readCustomFieldPlans($source, $target, $p, $options, $state['index']);
        }
        if ($fieldError !== null) {
            return new ImportPreview([[
                'type' => 'Custom fields', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . $fieldError],
            ]], 'fanatically_1x', false);
        }
        if ($this->fieldNamesCantBeKept($target, $fieldPlans)) {
            return new ImportPreview([[
                'type' => 'Database update', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . self::FIELD_NAMES_NEED_MIGRATION],
            ]], 'fanatically_1x', false);
        }
        if ($state !== null && $state['previousOwners'] === 'missing' && $this->plansHavePreviousOwners($fieldPlans)) {
            return new ImportPreview([[
                'type' => 'Database update', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . self::PREVIOUS_OWNERS_NEED_MIGRATION],
            ]], 'fanatically_1x', false);
        }
        if ($state !== null && $state['lifecycle'] !== 'nullable' && $this->sourceHasArchivedListings($source, $p)) {
            return new ImportPreview([[
                'type' => 'Database update', 'found' => 0, 'import' => 0, 'skip' => 0,
                'warnings' => ["Can't import — " . self::LIFECYCLE_NEEDS_MIGRATION],
            ]], 'fanatically_1x', false);
        }

        // Add-on availability (Wishlist/KIM/Adoption) is checked against the Luster
        // target DB, matching run()'s use of wishlistAddonInstalled($target) etc.
        $addonCheckPdo = $target;

        // ── Data dropped ─────────────────────────────────────────────────
        $droppedNotes = [];

        // A count that can't be read is null, and its note says so instead of
        // leaving the note out (which would read as "there are none").
        $pendingUpdateCount = 0;
        if ($caps['has_pending_update'] && !$options->importMembers) {
            $pendingUpdateCount = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}members` WHERE pending_update IS NOT NULL AND pending_update != ''");
        }
        if (!$options->importMembers) {
            if ($pendingUpdateCount === null) {
                $droppedNotes[] = self::unreadNote('count the queued update requests (pending_update) in your members', self::UNREAD_COUNT);
            } elseif ($pendingUpdateCount > 0) {
                $droppedNotes[] = "Data dropped — {$pendingUpdateCount} member(s) have queued update requests (pending_update). Enable Members to migrate them to the pending updates queue.";
            }
        }

        if ($caps['has_kim'] && $options->importKim) {
            $kimZeroCount = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}kim` WHERE listing_id = 0 OR listing_id IS NULL");
            if ($kimZeroCount === null) {
                $droppedNotes[] = self::unreadNote('count the KIM entries with no listing (listing_id=0), which are skipped', self::UNREAD_COUNT);
            } elseif ($kimZeroCount > 0) {
                $droppedNotes[] = "Data dropped — {$kimZeroCount} KIM entry(ies) with listing_id=0 (collective/unassigned) have no Luster target and will be skipped.";
            }
        }

        // ── Data transformed ─────────────────────────────────────────────
        $transformedNotes = [];

        // Run saves each listing's FansFansFans ID as one of its links (upsertExternalRef()).
        if ($options->importListings && $caps['has_fff_ids']) {
            $fansCount = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}listings` WHERE fansfansfans_id IS NOT NULL AND fansfansfans_id != ''");
            if ($fansCount === null) {
                $transformedNotes[] = self::unreadNote('count the listings with FansFansFans IDs', self::UNREAD_COUNT);
            } elseif ($fansCount > 0) {
                $transformedNotes[] = "Data kept — {$fansCount} listing(s) have FansFansFans IDs. Luster keeps each one with its listing, "
                    . "though it doesn't show or use them.";
            }
        }

        if ($options->importMembers) {
            $blankPwCount = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}members` WHERE password_hash IS NULL OR password_hash = ''");
            if ($blankPwCount === null) {
                $transformedNotes[] = self::unreadNote('count the members with blank passwords, who have to use forgot-password to log in', self::UNREAD_COUNT);
            } elseif ($blankPwCount > 0) {
                $transformedNotes[] = "Data transformed — {$blankPwCount} member(s) have blank passwords and must use forgot-password to log in.";
            }
        }

        if ($options->importListings && $caps['has_origins']) {
            // Only for showing: what the import saves is read on its own (rebuildOrigins()).
            $originCounts = [];
            try {
                foreach (self::strictRows($source,
                    "SELECT data_source, COUNT(*) AS listings FROM `{$p}listings`
                      WHERE data_source IN ('listing_admin', 'enthusiast') AND ext_listing_id > 0
                      GROUP BY data_source"
                ) as $countRow) {
                    $originCounts[(string) $countRow['data_source']] = (int) $countRow['listings'];
                }
            } catch (\Throwable) {
                $originCounts = null;
                $transformedNotes[] = self::unreadNote('count the listings that came into Fanatically from Listing Admin or Enthusiast', self::UNREAD_COUNT);
            }
            $counted = $originCounts === null ? '' : self::originCounts($originCounts, '%d from %s');
            if ($counted !== '') {
                $transformedNotes[] = "Data transformed — listings that came into Fanatically from another script: {$counted}. "
                    . "They're imported as ordinary Luster listings, and Luster saves their old numbers with them, so their old pages work with "
                    . self::originBridges($originCounts) . ' set up as "moved through Fanatically". The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has the downloads.';
            }
        }

        if ($options->importListings) {
            $aflCount = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}listings` WHERE approved_by = 'afl'");
            if ($aflCount === null) {
                $transformedNotes[] = self::unreadNote("count the listings approved by 'afl' (which become 'tafl')", self::UNREAD_COUNT);
            } elseif ($aflCount > 0) {
                $transformedNotes[] = "Data transformed — {$aflCount} listing(s) have approved_by='afl' which will be mapped to 'tafl'.";
            }
        }

        if ($options->importListings) {
            $globalSettings = $this->readGlobalSettings($source, $p);
            foreach ([$this->joinApprovalNote($globalSettings), $this->joinEmailNote($globalSettings)] as $joinNote) {
                if ($joinNote !== null) {
                    $transformedNotes[] = 'Data transformed — ' . $joinNote;
                }
            }
            // Same custom-field renames the import will report.
            foreach ($fieldNotes as $fieldNote) {
                $transformedNotes[] = 'Data transformed — ' . $fieldNote;
            }
        }

        // Fanatically's Adoption Watcher settings mean nothing to Luster's Wishlist
        // Watcher, so none come over; say where Luster's is switched on, whether the
        // listings or only the Wishlist are coming over.
        if ($options->importListings || $options->importWishlist) {
            $watchSettings = $options->importListings ? $globalSettings : $this->readGlobalSettings($source, $p);
            if (($watchSettings['adoption_watch_auto'] ?? '0') === '1') {
                $transformedNotes[] = 'Not brought over — Fanatically\'s Adoption Watcher was checking automatically. '
                    . 'Luster has its own Wishlist Watcher (with the Wishlist add-on), off until you switch it on under Wishlist, then Watcher.';
            }
        }

        if ($options->importJoined) {
            $upcomingJoinedCount = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}joined` WHERE status = 'upcoming'");
            if ($upcomingJoinedCount === null) {
                $transformedNotes[] = self::unreadNote("count the joined listings marked 'upcoming' (which come over as active)", self::UNREAD_COUNT);
            } elseif ($upcomingJoinedCount > 0) {
                $transformedNotes[] = "Data transformed — {$upcomingJoinedCount} joined listing(s) have status='upcoming'; Luster has no upcoming state so they will be imported as active/approved.";
            }
        }

        // ── Needs decision / conditional ─────────────────────────────────
        $conditionalNotes = [];

        if ($caps['no_parent_id']) {
            $conditionalNotes[] = 'Needs decision — categories.parent_id not present; all categories will be imported as top-level.';
        }

        $smtpKeys = self::previewCount($source, "SELECT COUNT(*) FROM `{$p}settings` WHERE setting_key LIKE 'smtp_%'");
        if ($smtpKeys === null) {
            $conditionalNotes[] = self::unreadNote('check your Fanatically settings for email (SMTP) passwords', "so it can't say whether there are any. They're never imported either way");
        } elseif ($smtpKeys > 0) {
            $conditionalNotes[] = 'Needs decision — SMTP, admin credentials, and API key found in source settings are excluded from import for security.';
        }

        if (!$caps['has_listing_categories']) {
            $conditionalNotes[] = 'Needs decision — listing_categories junction table not found; owned multi-category data will not be migrated.';
        }
        if (!$caps['has_joined_categories']) {
            $conditionalNotes[] = 'Needs decision — joined_categories junction table not found; joined multi-category data will not be migrated.';
        }

        // Warn when dependent data types are selected without Listings.
        // The Fanatically→Luster listing ID map is rebuilt on every run; selecting
        // Listings is required even when listings already exist in Luster — otherwise
        // all member/code/KIM/adoption rows will be skipped because the map is empty.
        $dependentWithoutListings = [];
        if ($options->importMembers    && !$options->importListings) { $dependentWithoutListings[] = 'Members'; }
        if ($options->importCodes      && !$options->importListings) { $dependentWithoutListings[] = 'Codes'; }
        if ($options->importKim        && !$options->importListings) { $dependentWithoutListings[] = 'KIM List'; }
        if ($options->fnImportAdoption && !$options->importListings) { $dependentWithoutListings[] = 'Adoption Applications'; }
        if (!empty($dependentWithoutListings)) {
            $label = implode(', ', $dependentWithoutListings);
            $conditionalNotes[] = "Needs decision — {$label} selected without Listings. The listing ID map is rebuilt each run; all {$label} rows will be skipped unless Listings is also selected.";
            if (in_array('Codes', $dependentWithoutListings, true)) {
                $conditionalNotes[] = "Collective codes (Fanatically's \"Collective\") don't belong to a listing, so they still import without Listings.";
            }
        }

        // Add grouped warning rows
        foreach ([$droppedNotes, $transformedNotes, $conditionalNotes] as $notes) {
            foreach ($notes as $note) {
                $rows[] = ['type' => '—', 'found' => 0, 'import' => 0, 'skip' => 0, 'warnings' => [$note]];
            }
        }

        // ── The walk ─────────────────────────────────────────────────────
        // Run's steps in Run's order, writing nothing, each leaving in $plan what the
        // ones after it read (FanaticallyRunPlan), so a row's numbers are what Run's
        // will be. Codes has its own Preview, which follows Run's decisions already
        // (previewCodes()).
        $listingWalk  = null;
        $categoryWalk = null;
        if ($options->importCategories) {
            $categoryWalk = $this->walkCategories($source, $target, $options, $p, $caps, $plan);
        }
        if ($options->importListings) {
            $listingWalk = $this->walkListings($source, $target, $options, $p, $caps, $listingRows, $state, $listingMatches, $plan);
            $this->walkMemberStorage($target, $state, $fieldPlans, $plan);
        }

        // ── Per-table counts ─────────────────────────────────────────────
        if ($categoryWalk !== null) {
            $rows[] = self::walkedRow('Categories', $categoryWalk, $categoryWalk['notes']);
        }
        if ($options->importListings) {
            $listWarnings = array_merge(
                [$this->sourceIdPreviewNote()],
                $this->previewListingStatusWarnings($source, "{$p}listings")
            );
            // Listings that can't be matched safely (planListingMatches()), each with why.
            foreach ($listingMatches as $match) {
                if ($match['dest'] === null) {
                    $listWarnings[] = (string) $match['refusal'];
                }
            }
            // Which listing a shared one takes its fields from (C9), and under Skip
            // the blanks it fills in (S3).
            $listWarnings = array_merge($listWarnings, self::sharedListingNotes($listingMatches, self::listingLabels($listingRows)));
            if ($options->conflictStrategy === 'skip') {
                [,, $isOwnedTarget] = $this->targetRegistryInfo($this->detectTargetSchema($target));
                $listWarnings       = array_merge($listWarnings, $this->previewSkipFills($target, $isOwnedTarget, $listingMatches, $listingRows));
            }
            $listWarnings = array_merge($listWarnings, $this->previewListingCategories($source, $target, $options, $p, $caps, $listingMatches, $listingRows, $plan));
            $rows[] = self::walkedRow('Owned Listings', $listingWalk, $listWarnings);
            $ownersRow = $this->previewPreviousOwners($options, $state ?? [], $fieldPlans);
            if ($ownersRow !== null) {
                $rows[] = $ownersRow;
            }
        }
        if ($options->importMembers) {
            $memberWalk     = $this->walkMembers($source, $target, $options, $p, $plan);
            $memberWarnings = ['Members are stored centrally in Fanatically and will be split into per-listing tables in Luster.'];
            if ($memberWalk['unread'] === '' && $memberWalk['dropped'] > 0) {
                $memberWarnings[] = "{$memberWalk['dropped']} custom field value(s) won't be imported because their listing in Luster has no matching field. "
                    . "(A listing that's already in Luster keeps its own fields when you pick Skip.)";
            }
            if ($memberWalk['unread'] === '' && $memberWalk['noListings'] && $memberWalk['found'] > 0) {
                $memberWarnings[] = "None of them would be imported, because no listing they belong to is imported.";
            }
            $rows[] = self::walkedRow('Members', $memberWalk, $memberWarnings);

            if ($caps['has_pending_update']) {
                $pendingWalk = $this->walkPendingUpdates($source, $target, $options, $p, $plan);
                if ($pendingWalk['unread'] !== '' || $pendingWalk['found'] > 0) {
                    $rows[] = self::walkedRow('Pending Member Updates', $pendingWalk, self::pendingPreviewNotes($pendingWalk));
                }
            }
        }
        if ($options->importAffiliates) {
            $affWalk     = $this->walkAffiliates($source, $target, $options, $p, $plan);
            $affWarnings = ['Multi-listing affiliates (listing_ids JSON array) will produce one Luster row per matched listing.'];
            if ($affWalk['unread'] === '' && $affWalk['malformed'] > 0) {
                $affWarnings[] = $this->malformedAffiliatesNote($affWalk['malformed'], true);
            }
            $rows[] = self::walkedRow('Affiliates', $affWalk, $affWarnings);
        }
        if ($options->importCodes) {
            $rows[] = $this->previewCodes($source, $target, $p, $options, $fieldPlans);
        }
        if ($options->importJoined) {
            $rows[] = self::walkedRow('Joined Listings', $this->walkJoined($source, $target, $options, $p, $caps, $plan), []);
        }
        if ($options->importWishlist) {
            if ($caps['has_wishlist']) {
                $wishlistWarns = $this->wishlistAddonInstalled($addonCheckPdo) ? [] : [
                    'Wishlist add-on is not installed — running the import will install it automatically so this data is not lost.',
                ];
                $rows[] = self::walkedRow('Wishlist', $this->walkWishlist($source, $target, $options, $p), $wishlistWarns);
            }
        }
        if ($options->importKim) {
            if ($caps['has_kim']) {
                $kimWarns = $this->kimAddonInstalled($addonCheckPdo) ? [] : [
                    'KIM add-on is not installed — running the import will install it automatically so this data is not lost.',
                ];
                $kimWarns = array_merge($kimWarns, $this->previewKimWarnings($source, $p, $options));
                $rows[] = self::walkedRow('KIM List', $this->walkKim($source, $target, $options, $p, $plan), $kimWarns);
            }
        }
        if ($options->fnImportAdoption) {
            if ($caps['has_adoption']) {
                $adoptionWarns = $this->adoptionAddonInstalled($addonCheckPdo) ? [] : [
                    'Adoption add-on is not installed — running the import will install it automatically so this data is not lost.',
                ];
                $rows[] = self::walkedRow('Adoption Applications', $this->walkAdoption($source, $target, $options, $p, $plan), $adoptionWarns);
            }
        }

        // Each step's pictures, as a note on its row (counting them in the row's own
        // numbers would mix pictures with records).
        $pictureNotes = $this->previewPictureNotes($source, $p, $options, $caps);
        foreach ($rows as $i => $row) {
            if (isset($pictureNotes[$row['type']])) {
                $rows[$i]['warnings'][] = $pictureNotes[$row['type']];
            }
        }

        return new ImportPreview($rows, 'fanatically_1x', false);
    }

    /**
     * The preview's note about each step's pictures, keyed by its row's type.
     *
     * In ZIP mode every picture is looked up in the ZIP (ZipImageIndex), and in the
     * other mode the Server Path is checked for each, so those counts are what the
     * import will find. Nothing is downloaded: a picture the import would download is
     * only counted, with the site it would come from (pictureSite()).
     *
     * @param array<string, bool> $caps
     * @return array<string, string>
     */
    private function previewPictureNotes(PDO $source, string $p, ImportOptions $options, array $caps): array
    {
        if ($options->imageMode === '') {
            return [];
        }

        $kinds = [];
        $read  = static function (string $sql) use ($source): array {
            try {
                $st = $source->query($sql);
                return $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (\Throwable) {
                return [];
            }
        };
        if ($options->importListings) {
            foreach ($read("SELECT image_file FROM `{$p}listings`") as $r) {
                $kinds['Owned Listings'][] = FanaticallyImagePlaces::listing((string) ($r['image_file'] ?? ''));
            }
        }
        if ($options->importAffiliates) {
            foreach ($read("SELECT image_file, listing_ids FROM `{$p}affiliates`") as $r) {
                [$scope, $ids] = $this->parseAffiliateListingIds($r['listing_ids'] ?? null);
                if ($scope !== 'malformed') {
                    $kinds['Affiliates'][] = FanaticallyImagePlaces::affiliate((string) ($r['image_file'] ?? ''), array_map('intval', $ids));
                }
            }
        }
        if ($options->importCodes) {
            foreach ($read("SELECT file_name, listing_id, size_label FROM `{$p}codes`") as $r) {
                $kinds['Codes'][] = FanaticallyImagePlaces::code(
                    (string) ($r['file_name'] ?? ''), (int) ($r['listing_id'] ?? 0), (string) ($r['size_label'] ?? '')
                );
            }
        }
        if ($options->importJoined) {
            foreach ($read("SELECT image_file FROM `{$p}joined`") as $r) {
                $kinds['Joined Listings'][] = FanaticallyImagePlaces::joined((string) ($r['image_file'] ?? ''));
            }
        }
        if ($options->importWishlist && ($caps['has_wishlist'] ?? false)) {
            foreach ($read("SELECT image_file FROM `{$p}wishlist`") as $r) {
                $kinds['Wishlist'][] = FanaticallyImagePlaces::wish((string) ($r['image_file'] ?? ''));
            }
        }

        $zip   = null;
        $index = null;
        if ($options->imageMode === 'zip') {
            $zip = new \ZipArchive();
            if ($options->zipPath !== '' && $zip->open($options->zipPath) === true) {
                try {
                    $index = new ZipImageIndex($zip);
                } catch (\Throwable) {
                    $index = null;
                }
            } else {
                $zip = null;
            }
        }
        $site = $options->imageMode === 'auto' ? $this->pictureSite($source, $p, $options) : '';
        $host = (string) parse_url($site, PHP_URL_HOST);
        $root = trim($options->imagePath);

        $notes = [];
        foreach ($kinds as $type => $list) {
            $list  = array_values(array_filter($list, static fn(FanaticallyImagePlaces $w): bool => !$w->isEmpty()));
            $total = count($list);
            if ($total === 0) {
                continue;
            }
            $n = ['found' => 0, 'missing' => 0, 'ambiguous' => 0, 'download' => 0, 'elsewhere' => 0, 'refused' => 0];
            foreach ($list as $where) {
                if ($where->refused !== null) {
                    $n['refused']++;
                } elseif ($options->imageMode === 'zip') {
                    if ($index === null) {
                        $n['missing']++;
                    } elseif ($where->address !== null) {
                        $n['elsewhere']++;
                    } else {
                        $outcome = $index->find($where->zipPlaces(), $where->looseName())['outcome'];
                        $n[$outcome === 'found' || $outcome === 'ambiguous' ? $outcome : 'missing']++;
                    }
                } elseif ($where->address !== null) {
                    $n['download']++;
                } elseif ($root !== '' && self::anyInImagePath($root, $where->places)) {
                    $n['found']++;
                } elseif ($site !== '') {
                    $n['download']++;
                } else {
                    $n['missing']++;
                }
            }
            $notes[$type] = self::pictureNote($options->imageMode === 'zip', $index, $total, $n, $host);
        }
        $zip?->close();

        return $notes;
    }

    /** @param list<string> $places */
    private static function anyInImagePath(string $root, array $places): bool
    {
        foreach ($places as $place) {
            if (self::inImagePath($root, $place) !== null) {
                return true;
            }
        }
        return false;
    }

    /** @param array{found: int, missing: int, ambiguous: int, download: int, elsewhere: int, refused: int} $n */
    private static function pictureNote(bool $zipMode, ?ZipImageIndex $index, int $total, array $n, string $host): string
    {
        $plural = static fn(int $k, string $one, string $many): string => $k === 1 ? $one : str_replace('{n}', number_format($k), $many);
        if ($zipMode && $index === null) {
            return 'Pictures: ' . $plural($total, "1 picture, but the ZIP couldn't be opened, so it won't be copied.",
                "{n} pictures, but the ZIP couldn't be opened, so they won't be copied.");
        }
        if ($zipMode && $index->unusable !== null) {
            return 'Pictures: ' . $plural($total, '1 picture', '{n} pictures') . ", but the ZIP can't be used, because {$index->unusable}. "
                . 'Upload a ZIP of just your Fanatically images folder.';
        }
        $parts = [];
        if ($zipMode) {
            $parts[] = number_format($n['found']) . ' of ' . number_format($total) . ' found in the ZIP.';
        } elseif ($n['found'] > 0) {
            $parts[] = number_format($n['found']) . ' of ' . number_format($total) . ' found in the Server Path.';
        }
        if ($n['download'] > 0) {
            $parts[] = $plural($n['download'], '1 will be downloaded', '{n} will be downloaded')
                . ($host !== '' ? " from {$host}" : '') . " during the import (the preview doesn't download anything).";
        }
        if ($n['missing'] > 0) {
            $parts[] = $zipMode
                ? $plural($n['missing'], "1 wasn't found.", "{n} weren't found.")
                : $plural($n['missing'], '1 has', '{n} have') . ' nowhere to be found: no file in the Server Path, and no site address to download from.';
        }
        if ($n['ambiguous'] > 0) {
            $parts[] = $plural($n['ambiguous'], '1 matches', '{n} match') . " more than one different file, so Luster won't guess.";
        }
        if ($n['elsewhere'] > 0) {
            $parts[] = $plural($n['elsewhere'], '1 is', '{n} are') . " on another website, and a ZIP import doesn't download.";
        }
        if ($n['refused'] > 0) {
            $parts[] = $plural($n['refused'], '1 has', '{n} have') . " a saved value Luster can't use.";
        }

        return 'Pictures: ' . implode(' ', $parts);
    }

    // -----------------------------------------------------------------------
    // The Preview walk (read-only): Run's steps, in Run's order
    // -----------------------------------------------------------------------
    //
    // Each walk* method mirrors one of run()'s steps and the decisions it makes,
    // using the same helpers (categoryTarget(), planListingMatches(), skipFills(),
    // storageDecision(), memberDecision()), so a Preview row says what Run will do.
    // Nothing is written: what Luster would hold by each step is kept in a
    // FanaticallyRunPlan, and the addresses the walk "adds" in an AddressMatcher's
    // temporary tables, on a connection of its own. What only shows up while saving
    // (a busy address, a write or a table change that fails) can't be known here.

    /**
     * The walk's Categories step, runCategories() without the saves. Pass 1: which
     * Luster category each Fanatically category goes into (categoryTarget(), then
     * newCategoryName() for a new one), keeping its own copy of Luster's categories the
     * way Run's grows row by row; one Run would add gets a number below 0. Pass 2: where
     * each one it places goes (categoryPlacement(), shared with placeCategories()), so
     * one Luster already had counts as updated when it moves. Fills $plan->categoryMap
     * and ->categoriesRead, or says in ->categoriesUnread what couldn't be read.
     *
     * @param array<string,bool> $caps
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>, notes: list<string>}
     */
    private function walkCategories(PDO $source, PDO $target, ImportOptions $options, string $p, array $caps, FanaticallyRunPlan $plan): array
    {
        $unread = static function (string $what) use ($plan): array {
            $plan->categoriesUnread = $what;
            return ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => [], 'notes' => []];
        };
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}categories` ORDER BY id ASC");
        } catch (\Throwable) {
            return $unread('read your Fanatically categories');
        }
        // Read the way runCategories() reads them; a failure there is the same as none.
        $seedNames     = $this->buildSeedNameMap($target);
        $catApprovedBy = $this->buildCategoryApprovedByMap($source, $p, $caps);
        try {
            [$info, $existing, $customByName, $seenSlugs] = $this->lusterCategories($target);
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::CATEGORY);
            $held    = $records->heldTargets(ImportRecordRepo::CATEGORY);
        } catch (\Throwable) {
            return $unread('read its own categories, or which of them earlier imports brought in');
        }

        $overwrite = $options->conflictStrategy !== 'skip';
        $matched   = []; // Fanatically id => the Luster category it is, for ones Luster already had
        $managed   = []; // Fanatically ids whose parent this import sets (pass 2)
        $items     = [];
        $created   = 0;
        $nextNew   = -1;
        foreach ($rows as $cat) {
            $srcId     = (int) $cat['id'];
            $name      = trim((string) $cat['name']);
            $nameLower = strtolower($name);
            if ($name === '') {
                $items[] = ['label' => "Category #{$srcId}", 'reason' => 'Empty name'];
                continue;
            }
            [$goesTo, $targetId] = $this->categoryTarget(
                $srcId, $nameLower, $mine, $info, $seedNames, $catApprovedBy[$srcId] ?? [], $existing, $customByName, $held
            );
            if ($goesTo === 'record' || $goesTo === 'seed') {
                $plan->categoryMap[$srcId] = $targetId;
                $matched[$srcId]           = $targetId;
                if ($goesTo === 'record' && $info[$targetId]['source'] === 'custom' && $overwrite) {
                    $managed[$srcId] = true;
                }
                continue;
            }
            if ($goesTo === 'claim') {
                $plan->categoryMap[$srcId] = $targetId;
                $matched[$srcId]           = $targetId;
                $held[$targetId]           = true;
                if ($overwrite) {
                    $managed[$srcId] = true;
                }
                continue;
            }
            // A new custom category, with everything runCategories() notes about it.
            [$finalName, $slug] = self::newCategoryName($name, $customByName, $seenSlugs);
            $id                                         = $nextNew--;
            $plan->categoryMap[$srcId]                  = $id;
            $info[$id]                                  = ['name' => $finalName, 'source' => 'custom', 'parent' => null];
            $customByName[strtolower($finalName)]       = $id;
            $existing['custom:' . strtolower($finalName)] = $id;
            $existing['any:' . strtolower($finalName)]    = $id;
            $seenSlugs['custom'][$slug]                 = true;
            $held[$id]                                  = true;
            $managed[$srcId]                            = true;
            $created++;
        }
        $plan->categoriesRead = array_map(static fn(array $cat): int => (int) $cat['id'], $rows);

        // Pass 2: one Luster already had only changes when it moves.
        $notes = [];
        $moved = [];
        if (!$caps['no_parent_id']) {
            [$notes, $changes] = self::categoryPlacement($rows, $plan->categoryMap, $managed, $info);
            $moved = array_fill_keys(array_keys($changes), true);
        }
        $updated = 0;
        foreach ($matched as $lusterId) {
            $updated += isset($moved[$lusterId]) ? 1 : 0;
        }

        return [
            'unread' => '',
            'found'  => count($rows),
            'counts' => ['created' => $created, 'updated' => $updated, 'unchanged' => count($matched) - $updated],
            'items'  => $items,
            'notes'  => $notes,
        ];
    }

    /**
     * The walk's Owned Listings step: what runListings() does with each Fanatically
     * listing, from the same rows and the same plan (planListingMatches()) the field
     * plans were worked out from:
     *  - one Luster can't place safely isn't imported (its refusal says why);
     *  - Skip on a listing Luster has, and a listing whose own fields come from a lower
     *    one going into the same Luster listing (C9), are unchanged, unless Skip fills
     *    in a blank opened date or description there (skipFills()): updated;
     *  - otherwise created, or (Overwrite) updated;
     *  - then the categories, as applyListingCategories() saves them: a Luster listing
     *    that only changes because it gets them counts as updated (countCategorized()).
     * Fills $plan->listingIdMap, ->listingOutcomes and ->listingDbtables for the steps
     * after it, with a member table name for each new listing as runListings() makes
     * them up (generateDbtable(), around every table there is).
     *
     * @param array<string,bool>             $caps
     * @param list<array<string,mixed>>      $rows           the Fanatically listings, ORDER BY id
     * @param array<string,mixed>            $state          readListingTargetState(), with its tables
     * @param array<int,array<string,mixed>> $listingMatches planListingMatches()
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>}
     */
    private function walkListings(
        PDO $source, PDO $target, ImportOptions $options, string $p, array $caps,
        array $rows, array $state, array $listingMatches, FanaticallyRunPlan $plan
    ): array {
        [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));
        $skip    = $options->conflictStrategy === 'skip';
        $index   = $state['index'];
        $leads   = self::listingLeads($listingMatches);
        $countAs = []; // Fanatically listing id => 'created' | 'updated' | 'unchanged'
        $items   = [];
        $created = []; // planned stand-in id (below 0) => the listing standing for it once its lead made it
        $unread  = static fn(string $what): array => ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => []];

        $usedDbtables = [];
        foreach ($index['dbtables'] as $dt) {
            $usedDbtables[strtolower($dt)] = true;
        }
        foreach ($state['tables'] as $tableName) {
            $usedDbtables[strtolower($tableName)] = true;
        }

        try {
            foreach ($rows as $lst) {
                $srcId = (int) $lst['id'];
                $match = $listingMatches[$srcId] ?? null;
                $label = trim((string) ($lst['title'] ?? '')) ?: "Fanatically listing #{$srcId}";
                if ($match === null || $match['dest'] === null) {
                    $items[] = ['label' => $label, 'reason' => 'Not imported, see the note above'];
                    continue;
                }

                $planned    = $match['dest'];
                $existingId = $planned > 0 ? $planned : ($created[$planned] ?? null);
                $isLead     = ($leads[$planned] ?? $srcId) === $srcId;
                if ($existingId !== null && ($skip || !$isLead)) {
                    $plan->listingIdMap[$srcId]    = $existingId;
                    $plan->listingOutcomes[$srcId] = $skip ? 'kept' : 'updated';
                    $filled = $skip && $isLead && $this->skipFills(
                        $target, $isOwned, $existingId, (string) ($lst['opened_date'] ?? ''), (string) ($lst['description'] ?? '')
                    ) !== [];
                    $countAs[$srcId] = $filled ? 'updated' : 'unchanged';
                    if (!$skip && isset($index['dbtables'][$existingId])) {
                        $plan->listingDbtables[$srcId] = $index['dbtables'][$existingId];
                    }
                    continue;
                }

                $title   = (string) ($lst['title'] ?? '');
                $subject = !empty($lst['subject']) ? (string) $lst['subject'] : $title;
                if ($existingId !== null && isset($index['dbtables'][$existingId])) {
                    $dbtable = $index['dbtables'][$existingId];
                } else {
                    $dbtable = $this->generateDbtable($subject ?: $title, $usedDbtables);
                    $usedDbtables[$dbtable] = true;
                }
                $newId                          = $existingId ?? $planned;
                $countAs[$srcId]                = $existingId === null ? 'created' : 'updated';
                $plan->listingIdMap[$srcId]     = $newId;
                $plan->listingDbtables[$srcId]  = $dbtable;
                $plan->listingOutcomes[$srcId]  = $existingId !== null ? 'updated' : 'created';
                if ($planned < 0) {
                    $created[$planned] = $newId;
                }
                $index['dbtables'][$newId] = $dbtable;
            }
        } catch (\Throwable) {
            // The rest of the map is missing too, so nothing after this can be worked out.
            $plan->listingsUnread = "read which of your listings' opened dates and descriptions are blank in Luster";
            return $unread($plan->listingsUnread);
        }

        // Categories, as applyListingCategories() saves them. Nothing is saved while
        // they're held: Categories not ticked, or no table of them in Fanatically.
        $hold = $options->importCategories ? null : 'unticked';
        if ($hold === null && !$caps['has_listing_categories']) {
            $hold = 'no_table';
        }
        $categorized = []; // Luster listings whose categories Run would save
        if ($hold === null) {
            if ($plan->categoriesUnread !== '') {
                return $unread($plan->categoriesUnread . ', so it can\'t tell which listings get new categories');
            }
            try {
                $junction = [];
                foreach (self::strictRows($source, "SELECT listing_id, category_id FROM `{$p}listing_categories`") as $r) {
                    $junction[(int) $r['listing_id']][] = (int) $r['category_id'];
                }
            } catch (\Throwable) {
                return $unread('read which categories your Fanatically listings are in');
            }
            $read   = array_fill_keys($plan->categoriesRead, true);
            $groups = []; // planned destination => Fanatically listings going there
            foreach ($rows as $lst) {
                $dest = $listingMatches[(int) $lst['id']]['dest'] ?? null;
                if ($dest !== null) {
                    $groups[$dest][] = (int) $lst['id'];
                }
            }
            try {
                foreach ($groups as $dest => $srcIds) {
                    if ($dest < 0) {
                        continue; // a new listing counts as created, whatever its categories
                    }
                    sort($srcIds);
                    $ids   = [];
                    $short = false; // one the Categories step reads but doesn't bring over
                    foreach ($srcIds as $srcId) {
                        foreach ($junction[$srcId] ?? [] as $srcCatId) {
                            $lusterCatId = $plan->categoryMap[$srcCatId] ?? null;
                            if ($lusterCatId !== null) {
                                if (!in_array($lusterCatId, $ids, true)) {
                                    $ids[] = $lusterCatId;
                                }
                            } elseif (isset($read[$srcCatId])) {
                                $short = true;
                            }
                            // Otherwise it isn't a category Fanatically has, and Run leaves it out too.
                        }
                    }
                    if ($short) {
                        continue;
                    }
                    $before  = $this->listingCategoriesNow($target, $regTable, $pkCol, $isOwned, $dest);
                    $replace = !$skip && ($plan->listingOutcomes[$srcIds[0]] ?? '') === 'updated';
                    if (!$replace && !self::hasNoCategories($before)) {
                        continue;
                    }
                    // A category Run would add (below 0) is never one the listing has.
                    $after = ['junction' => self::sortedIds($ids), 'registry' => self::categoryRegistryValues($isOwned, $ids)];
                    if ($after !== $before) {
                        $categorized[$dest] = true;
                    }
                }
            } catch (\Throwable) {
                return $unread('read the categories of the listings it already has');
            }
        }
        $countAs = self::countCategorized($countAs, $plan->listingIdMap, $categorized);

        $tally = array_count_values($countAs);
        return [
            'unread' => '',
            'found'  => count($rows),
            'counts' => ['created' => $tally['created'] ?? 0, 'updated' => $tally['updated'] ?? 0, 'unchanged' => $tally['unchanged'] ?? 0],
            'items'  => $items,
        ];
    }

    /**
     * The walk's member storage: what provisionMemberStorage() would set up for each
     * Luster listing a Fanatically listing goes into, without changing anything. The
     * same groups, outcome and table name it uses, then storageDecision()'s answer,
     * and the columns the table has once it's set up: its own, plus the field columns
     * it gets (none under Skip), or a new table's (createMemberTable()). Fills
     * $plan->memberStorage, each entry with 'exists' (whether its table is there now),
     * or says in ->storageUnread what couldn't be read. Saving the field names
     * (saveFieldMap()) and the table changes themselves can still fail in Run.
     *
     * @param array<string,mixed>            $state      readListingTargetState()
     * @param array<int,array<string,mixed>> $fieldPlans readCustomFieldPlans()
     */
    private function walkMemberStorage(PDO $target, array $state, array $fieldPlans, FanaticallyRunPlan $plan): void
    {
        if ($plan->listingsUnread !== '') {
            $plan->storageUnread = $plan->listingsUnread;
            return;
        }
        [, , $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));

        $groups = []; // Luster listing => the Fanatically listings going there, in Run's order
        foreach ($plan->listingIdMap as $srcId => $newId) {
            $groups[$newId][] = (int) $srcId;
        }
        foreach ($groups as $newId => $srcIds) {
            $plansHere = [];
            $labels    = [];
            $outcomes  = [];
            $dbtable   = null;
            foreach ($srcIds as $srcId) {
                $plansHere[$srcId] = $fieldPlans[$srcId] ?? ['label' => "listing #{$srcId}", 'fields' => [], 'bySource' => [], 'retained' => []];
                $labels[]          = (string) $plansHere[$srcId]['label'];
                $outcomes[]        = $plan->listingOutcomes[$srcId] ?? 'kept';
                $dbtable         ??= $plan->listingDbtables[$srcId] ?? null;
            }
            $outcome = in_array('created', $outcomes, true) ? 'created' : (in_array('updated', $outcomes, true) ? 'updated' : 'kept');
            // Run reads a kept listing's table name from its row; this is the same read the plan used.
            $dbtable ??= ((string) ($state['index']['dbtables'][$newId] ?? '')) ?: '';

            $decision = $this->storageDecision($target, $isOwned, $dbtable, $outcome, implode(' / ', array_unique($labels)), $plansHere);
            if ($decision['setup'] === 'unread') {
                $plan->storageUnread = "read the columns of the member table {$decision['entry']['table']}";
                return;
            }
            $entry = $decision['entry'];
            if ($decision['setup'] !== 'none') {
                $columns = $decision['columns'] ?? [];
                if ($decision['setup'] === 'create') {
                    $columns = array_fill_keys($isOwned ? self::NEW_MEMBER_COLUMNS_OWNED : self::NEW_MEMBER_COLUMNS_ENTH, true);
                }
                if ($decision['setup'] !== 'kept') {
                    foreach ($decision['wanted'] as $column) {
                        $columns[strtolower($column)] = true;
                    }
                }
                $entry['columns'] = $columns;
                $entry['usable']  = $columns !== [];
            }
            $entry['exists'] = $decision['columns'] !== null;
            foreach ($srcIds as $srcId) {
                $plan->memberStorage[$srcId] = $entry + ['plan' => $plansHere[$srcId]];
            }
        }
    }

    /**
     * The walk's Members step: runMembers() without the saves. The same pages up to
     * the same bound (membersBound(), sourcePage()) and the same decision for each
     * member (memberDecision()); then their address against their table as it would be
     * by then, Luster's members plus the ones the walk has already added, compared the
     * way that table's column compares them (AddressMatcher). Found there: unchanged
     * under Skip, updated under Overwrite; otherwise new. So an address that comes
     * twice is new the first time and unchanged or updated after, as in Run.
     *
     * When no listing is imported Run doesn't read members at all; then they're all
     * counted as not imported ('noListings'). Fills $plan->membersBound, opens
     * $plan->matcher (left open for the queued updates; the Preview closes it), and
     * says in ->membersUnread why it couldn't be worked out.
     *
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>, dropped: int, noListings: bool}
     */
    private function walkMembers(PDO $source, PDO $target, ImportOptions $options, string $p, FanaticallyRunPlan $plan): array
    {
        // The queued updates depend on this step, so why it stopped is kept for them.
        $unread = static function (string $what) use ($plan): array {
            $plan->membersUnread = $what;
            return ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => [], 'dropped' => 0, 'noListings' => false];
        };
        if ($plan->storageUnread !== '') {
            return $unread($plan->storageUnread);
        }

        $bound              = $this->membersBound($source, $p);
        $plan->membersBound = $bound;
        if ($bound['error'] !== '') {
            return $unread("find where your Fanatically members end ({$bound['error']})");
        }

        if ($plan->listingIdMap === []) {
            $found = 0;
            if ($bound['upTo'] !== null) {
                try {
                    $st = $source->prepare("SELECT COUNT(*) FROM `{$p}members` WHERE id <= :upTo");
                    $st->bindValue(':upTo', $bound['upTo'], PDO::PARAM_INT);
                    $st->execute();
                    $found = (int) $st->fetchColumn();
                } catch (\Throwable) {
                    return $unread('count your Fanatically members');
                }
            }
            return ['unread' => '', 'found' => $found, 'counts' => [], 'items' => [], 'dropped' => 0, 'noListings' => true];
        }

        $noMatcher = $this->openWalkMatcher($plan);
        if ($noMatcher !== '') {
            return $unread($noMatcher);
        }
        $matcher = $plan->matcher;

        [, , $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));
        $overwrite     = $options->conflictStrategy !== 'skip';
        $listingTitles = $this->listingTitlesOnce($source, $p);
        $read          = 0;
        $tally         = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items         = [];
        $dropped       = 0;
        $lastId        = null;
        while ($bound['upTo'] !== null) {
            try {
                $chunk = self::sourcePage($source, "{$p}members", $lastId, $bound['upTo']);
            } catch (\Throwable) {
                return $unread('read your Fanatically members');
            }
            $read += count($chunk);
            if ($chunk !== []) {
                $lastId = (int) $chunk[array_key_last($chunk)]['id'];
            }

            foreach ($chunk as $mem) {
                $member = $this->memberDecision($mem, $plan->listingIdMap, $plan->memberStorage, $isOwned, $overwrite, $listingTitles);
                if (isset($member['skip'])) {
                    $items[] = $member['skip'];
                    continue;
                }

                $table = $member['table'];
                try {
                    $this->trackMemberTable($plan, $table);
                    $there = $matcher->has($table, $member['email']);
                } catch (\Throwable $e) {
                    return $unread("compare your members' addresses with the ones in {$table} (" . ImportError::detail($e) . ')');
                }

                if ($there) {
                    $outcome = $overwrite ? 'updated' : 'unchanged';
                } else {
                    $outcome = 'created';
                    // Run clears the address before it adds them: the queued updates step reads that.
                    $plan->addedMembers[] = [$member['listing'], $member['email']];
                    try {
                        $matcher->add($table, $member['email']);
                    } catch (\Throwable) {
                        // Run's own save of this address would fail the same way, and
                        // then the next one with it isn't found there either.
                    }
                }
                $tally[$outcome]++;
                if ($outcome !== 'unchanged') {
                    $dropped += $member['dropped'];
                }
            }

            if (count($chunk) < self::CHUNK) {
                break;
            }
        }

        return ['unread' => '', 'found' => $read, 'counts' => $tally, 'items' => $items, 'dropped' => $dropped, 'noListings' => false];
    }

    /**
     * Opens the walk's AddressMatcher on a connection of its own (useOwnConnection()),
     * the first time a step needs it, and keeps it in the plan, where later steps add to
     * it, until preview() closes it (FanaticallyRunPlan::close()). Never the import's
     * own connection.
     *
     * @return string '' when it's open; otherwise what Luster couldn't do, for unreadNote()
     */
    private function openWalkMatcher(FanaticallyRunPlan $plan): string
    {
        if ($plan->matcher !== null) {
            return '';
        }
        if ($this->ownConnection === null) {
            return self::NO_OWN_CONNECTION;
        }
        try {
            $own = ($this->ownConnection)();
        } catch (\Throwable $e) {
            return self::NO_OWN_CONNECTION . ' (' . ImportError::detail($e) . ')';
        }
        $plan->matcher = new AddressMatcher($own);
        return '';
    }

    /**
     * Starts matching a member table's addresses the way it will be when Run gets there
     * (AddressMatcher): its own email column when it's there now, or the one a table
     * the import creates gets (createMemberTable()).
     *
     * @throws \Throwable When its column can't be read or the temporary table can't be made.
     */
    private function trackMemberTable(FanaticallyRunPlan $plan, string $table): void
    {
        $matcher = $plan->matcher;
        if ($matcher === null) {
            throw new \LogicException('The Members step opens the matcher first.');
        }
        if ($matcher->tracks($table)) {
            return;
        }
        $exists = false;
        foreach ($plan->memberStorage as $entry) {
            if ($entry['usable'] && (string) $entry['table'] === $table) {
                $exists = (bool) $entry['exists'];
                break;
            }
        }
        if ($exists) {
            $matcher->track($table);
        } else {
            $matcher->trackNew($table, self::NEW_MEMBER_EMAIL_TYPE, self::NEW_MEMBER_EMAIL_LENGTH,
                self::NEW_MEMBER_TABLE_CHARSET, self::NEW_MEMBER_TABLE_COLLATION);
        }
    }

    /**
     * The walk's queued updates step: runPendingUpdates() and queueOneRequest() without
     * the saves. The same requests (up to the members' bound) and the same checks in the
     * same order, against Luster as it would be by then:
     *  - its listing isn't imported, its member table can't be used, no member ID, no
     *    address: listed with Run's reasons;
     *  - what it asks for (queuedChanges(), through the walk's member storage): one with
     *    nothing Luster can keep, only a new password, or that can't be read is counted
     *    in the notes, as Run counts it;
     *  - the member has to be at that address in that table by then: Luster's members
     *    plus the ones the walk added (AddressMatcher);
     *  - then queueDecision() with this site's request and its history as Luster has
     *    them now, and the other requests waiting for that member: Luster's own (Run's
     *    query), plus any this walk has queued already for that listing and address,
     *    compared the way lstr_pending_updates.member_email compares them.
     * A busy address and a save that fails are only known while saving.
     *
     * When no listing is imported Run has no step at all; then every request is counted
     * as not imported ('noListings'). Without Migration 115's import_ref Run stops the
     * step ('migration'), so none are imported either.
     *
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>, notes: array<string,int>, noListings: bool, migration: bool}
     */
    private function walkPendingUpdates(PDO $source, PDO $target, ImportOptions $options, string $p, FanaticallyRunPlan $plan): array
    {
        $notes  = ['handled' => 0, 'without_password' => 0, 'password' => 0, 'unreadable' => 0, 'empty' => 0];
        $result = static fn(int $found, array $counts = [], array $items = [], array $notes = [], bool $noListings = false, bool $migration = false): array => [
            'unread' => '', 'found' => $found, 'counts' => $counts, 'items' => $items, 'notes' => $notes, 'noListings' => $noListings, 'migration' => $migration,
        ];
        $unread = static fn(string $what): array => [
            'unread' => $what, 'found' => 0, 'counts' => [], 'items' => [], 'notes' => [], 'noListings' => false, 'migration' => false,
        ];

        if ($plan->membersUnread !== '') {
            return $unread('work out the Members row, which this one depends on');
        }
        $bound = $plan->membersBound;
        if ($bound === null || $bound['upTo'] === null) {
            return $result(0); // no members when the Members step began
        }

        try {
            $st = $source->prepare(
                "SELECT id, listing_id, email, pending_update FROM `{$p}members` WHERE pending_update IS NOT NULL AND pending_update != '' AND id <= :upTo ORDER BY id ASC"
            );
            $st->bindValue(':upTo', $bound['upTo'], PDO::PARAM_INT);
            $st->execute();
            $requests = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return $unread('count the queued update requests (pending_update) in your members');
        }
        if ($requests === []) {
            return $result(0);
        }
        if ($plan->listingIdMap === []) {
            return $result(count($requests), [], [], [], true);
        }
        try {
            $hasRef = $this->tableHasColumn($target, 'lstr_pending_updates', 'import_ref', true);
        } catch (\Throwable) {
            return $unread('check how it keeps track of imported requests');
        }
        if (!$hasRef) {
            return $result(count($requests), [], [], [], false, true);
        }
        $matcher = $plan->matcher;
        if ($matcher === null) {
            return $unread(self::NO_OWN_CONNECTION);
        }

        [, , $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));
        $records       = new ImportRecordRepo($target);
        $tally         = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items         = [];
        try {
            $matcher->trackScoped('queued', 'lstr_pending_updates', 'member_email');
            // What the Members step cleared: every address it added a member at, where Run
            // deleted the requests that weren't held (PendingUpdateRepo::deleteStale(), by
            // member_email's own `=`). Only Luster's own listings can have any.
            $matcher->trackScoped('cleared', 'lstr_pending_updates', 'member_email');
            foreach ($plan->addedMembers as [$addedTo, $addedEmail]) {
                if ($addedTo > 0) {
                    $matcher->addIn('cleared', $addedTo, $addedEmail);
                }
            }
            // Without review_state nothing can be held, so a clear took every request there.
            $canHold = $this->tableHasColumn($target, 'lstr_pending_updates', 'review_state', true);
            $holds   = implode(',', array_fill(0, count(PendingUpdateRepo::HOLDS), '?'));

            foreach ($requests as $mem) {
                $memberId     = (int) ($mem['id'] ?? 0);
                $email        = strtolower(trim((string) ($mem['email'] ?? '')));
                $label        = $email !== '' ? $email : "Member #{$memberId}";
                $srcListingId = (int) ($mem['listing_id'] ?? 0);
                $listingId    = $plan->listingIdMap[$srcListingId] ?? null;
                $storage      = $plan->memberStorage[$srcListingId] ?? null;

                if ($listingId === null) {
                    $items[] = ['label' => $label, 'reason' => 'Listing not imported'];
                    continue;
                }
                if ($storage === null || !$storage['usable']) {
                    $items[] = ['label' => $label, 'reason' => (string) ($storage['reason'] ?? 'The listing has no member table')];
                    continue;
                }
                if ($memberId <= 0) {
                    $items[] = ['label' => $label, 'reason' => "It has no member ID in Fanatically, so Luster can't keep track of the request between imports."];
                    continue;
                }
                if ($email === '') {
                    $items[] = ['label' => $label, 'reason' => 'The member has no email address.'];
                    continue;
                }

                [$changes, $why, $askedForPassword] = $this->queuedChanges((string) $mem['pending_update'], $storage, $isOwned);
                if ($changes === null) {
                    $notes[(string) $why]++;
                    continue;
                }
                $changesJson = (string) json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $request     = [
                    'listing'     => (int) $listingId,
                    'email'       => $email,
                    'changes'     => $changesJson,
                    'fingerprint' => self::requestFingerprint((int) $listingId, $email, $changesJson),
                ];
                $ref   = FanaticallySourceKey::requestRef($this->knownSourceKey(), $memberId);
                $table = (string) $storage['table'];

                // queueOneRequest()'s reads, against Luster as it would be by then.
                $this->trackMemberTable($plan, $table);
                if (!$matcher->has($table, $email)) {
                    $items[] = ['label' => $label, 'reason' => "The member isn't in this listing in Luster, so their request wasn't queued."];
                    continue;
                }
                $st = $target->prepare('SELECT * FROM lstr_pending_updates WHERE import_ref = :ref');
                $st->execute(['ref' => $ref]);
                $ours = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $st->closeCursor();
                if ($ours !== null && !in_array($ours['review_state'] ?? null, PendingUpdateRepo::HOLDS, true)
                    && $matcher->hasIn('cleared', (int) $ours['fanlisting_id'], (string) $ours['member_email'])) {
                    $ours = null; // cleared by the Members step
                }
                $cleared = $matcher->hasIn('cleared', $request['listing'], $email);
                if ($cleared && !$canHold) {
                    $stillWaiting = 0;
                } else {
                    // Run's own query; where the address was cleared, only the held ones are left.
                    $st = $target->prepare(
                        'SELECT COUNT(*) FROM lstr_pending_updates
                          WHERE fanlisting_id = ? AND member_email = ? AND (import_ref IS NULL OR import_ref <> ?)'
                        . ($cleared ? " AND review_state IN ({$holds})" : '')
                    );
                    $st->execute(array_merge([$request['listing'], $email, $ref], $cleared ? PendingUpdateRepo::HOLDS : []));
                    $stillWaiting = (int) $st->fetchColumn();
                    $st->closeCursor();
                }
                $othersWaiting = $stillWaiting + ($matcher->hasIn('queued', $request['listing'], $email) ? 1 : 0);
                $history       = $records->find($this->listingRefSource(), ImportRecordRepo::QUEUED_UPDATE, (string) $memberId);

                $decision = self::queueDecision($request, $ours, $history['fingerprint'] ?? null, $othersWaiting, $options->conflictStrategy === 'skip');
                if (isset($decision['skip'])) {
                    $items[] = ['label' => $label, 'reason' => $decision['skip']];
                    continue;
                }
                $outcome = $decision['write'] ?? $decision['result'];
                if ($outcome === 'queue') {
                    try {
                        $matcher->addIn('queued', $request['listing'], $email);
                    } catch (\Throwable) {
                        // Run's own save of it would fail the same way, and then it isn't waiting there either.
                    }
                }
                $tally[['queue' => 'created', 'update' => 'updated'][$outcome] ?? 'unchanged']++;
                if ($outcome === 'handled') {
                    $notes['handled']++;
                }
                if ($askedForPassword) {
                    $notes['without_password']++;
                }
            }
        } catch (\Throwable $e) {
            return $unread('read the requests it already has, to see which of these it would queue (' . ImportError::detail($e) . ')');
        }

        return $result(count($requests), $tally, $items, $notes);
    }

    /**
     * The walk's Affiliates step: runAffiliates() without the saves. The same reads and
     * the same placements (affiliatePlacements(), through the walk's listing map), each
     * decided by affiliateDecision() against Luster's affiliates as they'd be by then:
     * a row the walk adds gets a number below 0, and is held, so a later placement
     * finds it the way Run finds the row it just saved. Found is what Run counts
     * (placementUnits()).
     *
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>, malformed: int}
     */
    private function walkAffiliates(PDO $source, PDO $target, ImportOptions $options, string $p, FanaticallyRunPlan $plan): array
    {
        $unread = static fn(string $what): array => ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => [], 'malformed' => 0];
        if ($plan->listingsUnread !== '') {
            return $unread($plan->listingsUnread);
        }
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}affiliates` ORDER BY id ASC");
        } catch (\Throwable) {
            return $unread('read your Fanatically affiliates');
        }
        $listingOf = [];
        $byUrl     = [];
        try {
            foreach (self::strictRows($target, 'SELECT id, fanlisting_id, url FROM lstr_affiliates') as $row) {
                $id  = (int) $row['id'];
                $fid = (int) ($row['fanlisting_id'] ?? 0);
                $key = self::rowAddressKey((string) $row['url']);
                $listingOf[$id] = $fid;
                if ($key !== '') {
                    $byUrl[$fid . ':' . $key][] = $id;
                }
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::AFFILIATE);
            $held    = $records->heldTargets(ImportRecordRepo::AFFILIATE);
        } catch (\Throwable) {
            return $unread('read its own affiliates, or which of them earlier imports brought in');
        }

        $skip      = $options->conflictStrategy === 'skip';
        $read      = 0;
        $tally     = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items     = [];
        $malformed = 0;
        $nextNew   = -1;
        foreach ($rows as $aff) {
            $affId = (int) ($aff['id'] ?? 0);
            $url   = rtrim(trim((string) ($aff['url'] ?? '')), '/');
            $key   = self::rowAddressKey($url);
            [$scope, $decoded] = $this->parseAffiliateListingIds($aff['listing_ids'] ?? null);
            if ($scope === 'malformed') {
                $items[] = [
                    'label'  => $url !== '' ? $url : (string) ($aff['subject'] ?? '?'),
                    'reason' => "Luster couldn't read which listings it's on (listing_ids), so it wasn't imported: "
                        . mb_substr(trim((string) ($aff['listing_ids'] ?? '')), 0, 80),
                ];
                $read++;
                $malformed++;
                continue;
            }
            [$placements, $lostIds] = self::affiliatePlacements($scope, $decoded, $plan->listingIdMap);
            foreach ($lostIds as $lid) {
                $items[] = ['label' => $url, 'reason' => "Fanatically listing_id {$lid} not imported"];
            }
            $read += self::placementUnits($placements, $lostIds);

            $rowForListing = [];
            foreach ($placements as $placement => $fid) {
                $recorded = $mine[ImportRecordRepo::key((string) $affId, $placement)]['target_id'] ?? null;
                $decision = self::affiliateDecision($recorded, $fid, $key, $listingOf, $byUrl, $held, $rowForListing, $skip);
                if (isset($decision['skip'])) {
                    $items[] = ['label' => $url, 'reason' => $decision['skip']];
                    continue;
                }
                $rowId = $decision['row'];
                $id    = $rowId ?? $nextNew--;
                $tally[$decision['as']]++;
                $held[$id]           = true;
                $rowForListing[$fid] = $id;
                if ($rowId === null) {
                    $listingOf[$id] = $fid;
                    if ($key !== '') {
                        $byUrl[$fid . ':' . $key][] = $id;
                    }
                }
            }
        }

        return ['unread' => '', 'found' => $read, 'counts' => $tally, 'items' => $items, 'malformed' => $malformed];
    }

    /**
     * The walk's Joined Listings step: runJoined() without the saves. The same reads
     * (its categories too, which Run reads strictly before anything), and each joined
     * listing decided the same way (recordOrClaim()), against Luster's joined listings
     * as they'd be by then.
     *
     * @param array<string,bool> $caps
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>}
     */
    private function walkJoined(PDO $source, PDO $target, ImportOptions $options, string $p, array $caps, FanaticallyRunPlan $plan): array
    {
        $unread = static fn(string $what): array => ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => []];
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}joined` ORDER BY id ASC");
            if ($caps['has_joined_categories']) {
                self::strictRows($source, "SELECT joined_id, category_id FROM `{$p}joined_categories`");
            }
        } catch (\Throwable) {
            return $unread('read your Fanatically joined listings and their categories');
        }
        $existing = [];
        $byUrl    = [];
        try {
            foreach (self::strictRows($target, 'SELECT id, url FROM lstr_joined') as $row) {
                $existing[(int) $row['id']] = true;
                $key = self::rowAddressKey((string) $row['url']);
                if ($key !== '') {
                    $byUrl[$key][] = (int) $row['id'];
                }
            }
            self::strictRows($target, 'SELECT id, name, source FROM lstr_categories');
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::JOINED);
            $held    = $records->heldTargets(ImportRecordRepo::JOINED);
        } catch (\Throwable) {
            return $unread('read its own joined listings, its categories, or which of them earlier imports brought in');
        }

        $skip    = $options->conflictStrategy === 'skip';
        $tally   = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items   = [];
        $nextNew = -1;
        foreach ($rows as $jl) {
            $srcId = (int) $jl['id'];
            $url   = rtrim(trim((string) ($jl['url'] ?? '')), '/');
            $key   = self::rowAddressKey($url);
            if ($url === '') {
                $items[] = ['label' => trim((string) ($jl['subject'] ?? '')) ?: "Joined listing #{$srcId}", 'reason' => 'It has no address, and Luster needs one'];
                continue;
            }
            $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
            [$rowId, $could] = self::recordOrClaim($recorded, $recorded !== null && isset($existing[$recorded]), $byUrl[$key] ?? [], $held, true);
            if ($could > 1) {
                $items[] = ['label' => $url, 'reason' => "Luster already has {$could} joined listings at this address, so it wasn't imported: it can't tell which one this is."];
                continue;
            }
            if ($rowId !== null && $skip) {
                $held[$rowId] = true;
                $tally['unchanged']++;
                continue;
            }
            $id        = $rowId ?? $nextNew--;
            $held[$id] = true;
            if ($rowId === null) {
                $existing[$id] = true;
                $byUrl[$key][] = $id;
            }
            $tally[$rowId === null ? 'created' : 'updated']++;
        }

        return ['unread' => '', 'found' => count($rows), 'counts' => $tally, 'items' => $items];
    }

    /**
     * The walk's Wishlist step: runWishlist() without the saves, each wish decided by
     * recordOrClaim() against Luster's wishes as they'd be by then. When the Wishlist
     * add-on isn't installed yet, Run installs it first, so Luster has no wishes.
     *
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>}
     */
    private function walkWishlist(PDO $source, PDO $target, ImportOptions $options, string $p): array
    {
        $unread = static fn(string $what): array => ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => []];
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}wishlist` ORDER BY id ASC");
        } catch (\Throwable) {
            return $unread('read your Fanatically wishlist');
        }
        $existing = [];
        $byUrl    = [];
        try {
            if ($this->tableHasColumn($target, 'lstr_wishlist', 'url', true)) {
                foreach (self::strictRows($target, 'SELECT id, url FROM lstr_wishlist') as $row) {
                    $existing[(int) $row['id']] = true;
                    $key = self::rowAddressKey((string) $row['url']);
                    if ($key !== '') {
                        $byUrl[$key][] = (int) $row['id'];
                    }
                }
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::WISHLIST);
            $held    = $records->heldTargets(ImportRecordRepo::WISHLIST);
        } catch (\Throwable) {
            return $unread('read its own wishlist, or which wishes earlier imports brought in');
        }

        $skip    = $options->conflictStrategy === 'skip';
        $tally   = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items   = [];
        $nextNew = -1;
        foreach ($rows as $wl) {
            $srcId = (int) ($wl['id'] ?? 0);
            $url   = rtrim(trim((string) ($wl['url'] ?? '')), '/');
            $key   = self::rowAddressKey($url);
            $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
            [$rowId, $could] = self::recordOrClaim($recorded, $recorded !== null && isset($existing[$recorded]), $byUrl[$key] ?? [], $held, $key !== '');
            if ($could > 1) {
                $items[] = ['label' => $url, 'reason' => "Luster already has {$could} wishes at this address, so it wasn't imported: it can't tell which one this is."];
                continue;
            }
            $as        = $rowId !== null && $skip ? 'unchanged' : ($rowId === null ? 'created' : 'updated');
            $id        = $rowId ?? $nextNew--;
            $held[$id] = true;
            if ($rowId === null) {
                $existing[$id] = true;
                if ($key !== '') {
                    $byUrl[$key][] = $id;
                }
            }
            $tally[$as]++;
        }

        return ['unread' => '', 'found' => count($rows), 'counts' => $tally, 'items' => $items];
    }

    /**
     * The walk's KIM step: runKim() without the saves. Each entry is looked up with
     * Run's own query (KIM_FIND, the database's `=`) and among the ones the walk has
     * added for that listing (a scoped set copied from lstr_kim_members.email, or the
     * add-on's own column when it isn't installed yet, since Run installs it first).
     * Found: unchanged under Skip, updated under Overwrite; otherwise new.
     *
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>}
     */
    private function walkKim(PDO $source, PDO $target, ImportOptions $options, string $p, FanaticallyRunPlan $plan): array
    {
        $unread = static fn(string $what): array => ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => []];
        if ($plan->listingsUnread !== '') {
            return $unread($plan->listingsUnread);
        }
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}kim` ORDER BY id ASC");
        } catch (\Throwable) {
            return $unread('read your Fanatically KIM list');
        }
        $noMatcher = $this->openWalkMatcher($plan);
        if ($noMatcher !== '') {
            return $unread($noMatcher);
        }
        $matcher = $plan->matcher;

        $skip  = $options->conflictStrategy === 'skip';
        $tally = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items = [];
        try {
            $installed = $this->tableHasColumn($target, 'lstr_kim_members', 'email', true);
            if ($installed) {
                $matcher->trackScoped('kim', 'lstr_kim_members', 'email');
                $find = $target->prepare(self::KIM_FIND);
            } else {
                $matcher->trackScopedNew('kim', self::KIM_EMAIL_TYPE, self::KIM_EMAIL_LENGTH, self::KIM_TABLE_CHARSET, self::KIM_TABLE_COLLATION);
                $find = null;
            }
            foreach ($rows as $kim) {
                $srcListingId = (int) ($kim['listing_id'] ?? 0);
                if ($srcListingId === 0) {
                    $items[] = ['label' => (string) ($kim['email'] ?? '?'), 'reason' => 'listing_id=0 (collective/unassigned) has no Luster target'];
                    continue;
                }
                $listingId = $plan->listingIdMap[$srcListingId] ?? null;
                if ($listingId === null) {
                    $items[] = ['label' => (string) ($kim['email'] ?? '?'), 'reason' => 'Listing not imported'];
                    continue;
                }
                $email = strtolower(trim((string) ($kim['email'] ?? '')));

                $there = false;
                if ($find !== null && $listingId > 0) {
                    $find->execute(['fid' => $listingId, 'email' => $email]);
                    $there = $find->fetchColumn() !== false;
                    $find->closeCursor();
                }
                $there = $there || $matcher->hasIn('kim', (int) $listingId, $email);
                if ($there) {
                    $tally[$skip ? 'unchanged' : 'updated']++;
                    continue;
                }
                $tally['created']++;
                try {
                    $matcher->addIn('kim', (int) $listingId, $email);
                } catch (\Throwable) {
                    // Run's own save of it would fail the same way.
                }
            }
        } catch (\Throwable $e) {
            return $unread("check who's on its KIM list already (" . ImportError::detail($e) . ')');
        }

        return ['unread' => '', 'found' => count($rows), 'counts' => $tally, 'items' => $items];
    }

    /**
     * The walk's Adoption Applications step: runAdoption() without the saves, each
     * application decided by recordOrClaim() against Luster's applications as they'd be
     * by then (by listing and lowercased address, as Run matches them). When the
     * Adoption add-on isn't installed yet, Run installs it first, so there are none.
     *
     * @return array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>}
     */
    private function walkAdoption(PDO $source, PDO $target, ImportOptions $options, string $p, FanaticallyRunPlan $plan): array
    {
        $unread = static fn(string $what): array => ['unread' => $what, 'found' => 0, 'counts' => [], 'items' => []];
        if ($plan->listingsUnread !== '') {
            return $unread($plan->listingsUnread);
        }
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}adoption_applications` ORDER BY id ASC");
        } catch (\Throwable) {
            return $unread('read your Fanatically adoption applications');
        }
        $listingOf = [];
        $byEmail   = [];
        try {
            if ($this->tableHasColumn($target, 'lstr_adoption_applications', 'email', true)) {
                foreach (self::strictRows($target, 'SELECT id, fanlisting_id, email FROM lstr_adoption_applications') as $row) {
                    $id    = (int) $row['id'];
                    $email = strtolower(trim((string) $row['email']));
                    $listingOf[$id] = (int) $row['fanlisting_id'];
                    if ($email !== '') {
                        $byEmail[$listingOf[$id] . ':' . $email][] = $id;
                    }
                }
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::ADOPTION);
            $held    = $records->heldTargets(ImportRecordRepo::ADOPTION);
        } catch (\Throwable) {
            return $unread('read its own adoption applications, or which of them earlier imports brought in');
        }

        $skip    = $options->conflictStrategy === 'skip';
        $tally   = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $items   = [];
        $nextNew = -1;
        foreach ($rows as $app) {
            $srcId        = (int) ($app['id'] ?? 0);
            $srcListingId = (int) ($app['listing_id'] ?? 0);
            $listingId    = $plan->listingIdMap[$srcListingId] ?? null;
            if ($listingId === null) {
                $items[] = ['label' => (string) ($app['email'] ?? '?'), 'reason' => 'Listing not imported'];
                continue;
            }
            $email    = strtolower(trim((string) ($app['email'] ?? '')));
            $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
            [$rowId, $could] = self::recordOrClaim(
                $recorded, $recorded !== null && ($listingOf[$recorded] ?? null) === $listingId,
                $byEmail[$listingId . ':' . $email] ?? [], $held, $email !== ''
            );
            if ($could > 1) {
                $items[] = ['label' => $email, 'reason' => "Luster already has {$could} applications from this address for this listing, so it wasn't imported: it can't tell which one this is."];
                continue;
            }
            $as        = $rowId !== null && $skip ? 'unchanged' : ($rowId === null ? 'created' : 'updated');
            $id        = $rowId ?? $nextNew--;
            $held[$id] = true;
            if ($rowId === null) {
                $listingOf[$id] = (int) $listingId;
                if ($email !== '') {
                    $byEmail[$listingId . ':' . $email][] = $id;
                }
            }
            $tally[$as]++;
        }

        return ['unread' => '', 'found' => count($rows), 'counts' => $tally, 'items' => $items];
    }

    /**
     * The Pending Member Updates row's notes on the Preview: what happens to queued
     * requests, then each count the walk worked out, as Run's results will say them.
     *
     * @param array{unread: string, found: int, notes: array<string,int>, noListings: bool, migration: bool} $walk walkPendingUpdates()
     * @return list<string>
     */
    private static function pendingPreviewNotes(array $walk): array
    {
        $notes = [
            'Queued update requests will be migrated to the pending updates queue.',
            "Each one is queued once: a request Luster already approved or rejected isn't queued again.",
            "Luster never queues a password change, so a new password in a request is left out (those members keep their current one), and a request that only changes a password isn't imported.",
        ];
        if ($walk['unread'] !== '') {
            return $notes;
        }
        if ($walk['migration']) {
            $notes[] = self::QUEUE_NEEDS_MIGRATION;
        }
        if ($walk['noListings'] && $walk['found'] > 0) {
            $notes[] = 'None of them would be imported, because no listing they belong to is imported.';
        }
        $texts = [
            'handled'          => "%d request(s) were already approved or rejected in Luster, so they won't be queued again.",
            'without_password' => '%d request(s) also ask for a new password. Luster never queues a password change, so the new password is left out, and those members keep their current one.',
            'password'         => "%d request(s) only change a password. Luster never queues a password change, so they won't be imported.",
            'unreadable'       => "%d request(s) can't be read, so they won't be imported.",
            'empty'            => "%d request(s) have no changes Luster can keep, so they won't be imported.",
        ];
        foreach ($walk['notes'] as $kind => $count) {
            if ($count > 0) {
                $notes[] = sprintf($texts[$kind], $count);
            }
        }
        return $notes;
    }

    /**
     * A Preview row from the walk: Found, then what Run would do with them, in the
     * result page's four counts, and why each one that isn't imported isn't. 'import'
     * and 'skip' are the sums the page's totals add (new + updated, unchanged + not
     * imported), the way a result row's imported and skipped are. A walk that couldn't
     * be worked out gives a row with no numbers, saying what Luster couldn't read.
     *
     * @param array{unread: string, found: int, counts: array<string,int>, items: list<array{label: string, reason: string}>} $walk
     * @param list<string> $warnings
     * @return array<string,mixed>
     */
    private static function walkedRow(string $type, array $walk, array $warnings): array
    {
        $row = ['type' => $type, 'found' => 0, 'import' => 0, 'skip' => 0, 'warnings' => $warnings];
        if ($walk['unread'] !== '') {
            return self::unreadRow($row, $walk['unread']);
        }
        $created     = (int) ($walk['counts']['created'] ?? 0);
        $updated     = (int) ($walk['counts']['updated'] ?? 0);
        $unchanged   = (int) ($walk['counts']['unchanged'] ?? 0);
        $notImported = max(0, $walk['found'] - $created - $updated - $unchanged);
        return [
            'type'          => $type,
            'found'         => $walk['found'],
            'import'        => $created + $updated,
            'skip'          => $unchanged + $notImported,
            'created'       => $created,
            'updated'       => $updated,
            'unchanged'     => $unchanged,
            'not_imported'  => $notImported,
            'warnings'      => $warnings,
            'skipped_items' => $walk['items'],
        ];
    }

    // -----------------------------------------------------------------------
    // Compare (read-only, plan design F)
    // -----------------------------------------------------------------------

    /** The sections compare() compares so far; the rest say they're not compared yet. */
    public const COMPARED_SECTIONS = ['listings', 'members', 'queued', 'codes', 'affiliates', 'kim', 'pictures', 'collective'];

    /**
     * Compares this Fanatically site with what's in Luster now, reading both and
     * writing neither. It starts from Fanatically's rows, so a listing that was never
     * imported shows up too, and each Fanatically listing is found in Luster only
     * through its import record (lstr_listing_external_refs for this site's Source ID),
     * never by guessing. Values are compared as the import writes them (its status
     * mapping, its category records).
     *
     * @param array{at: string, copy: array{kind: string, where: ?string, uploaded: ?int}} $header
     * @param list<array<string,mixed>> $listingMap the run's own listing map (ImportResult),
     *        for why the import left a listing out
     */
    public function compare(PDO $source, PDO $target, ImportOptions $options, array $header, array $listingMap = []): FanaticallyComparison
    {
        $comparison = new FanaticallyComparison($header['at'], $header['copy']);

        $p = $options->tablePrefix . $options->fnTablePrefix;
        try {
            if ($p !== '') {
                self::assertValidPrefix($p);
            }
            if ($this->detectTargetSchema($target) !== 'enthusiast_unprefixed') {
                throw new ImportFailure(self::ENTH_LAYOUT_UNSUPPORTED);
            }
            $states  = $this->capabilityStates($source, $p);
            $refusal = self::capabilityRefusal($states, $p) ?? $this->resolveSourceKey($source, $p, $options, true);
            if ($refusal !== null) {
                throw new ImportFailure($refusal);
            }
            $comparison->setSourceKey($this->knownSourceKey());
        } catch (\Throwable $e) {
            $comparison->unreadAll("Luster couldn't start comparing: " . ImportError::detail($e), self::COMPARED_SECTIONS);
            return $comparison;
        }
        $caps = self::capabilityFlags($states);

        $this->compareListings($source, $target, $p, $caps, $listingMap, $comparison);
        $this->compareMembers($source, $target, $p, $caps, $options, $comparison);
        $this->compareCodes($source, $target, $p, $comparison);
        $this->compareAffiliates($source, $target, $p, $comparison);
        $this->compareKim($source, $target, $p, $caps, $options, $comparison);
        $this->comparePictures($source, $target, $p, $comparison);
        $this->compareCollective($source, $target, $p, $caps, $comparison);

        return $comparison;
    }

    /**
     * Compare's Listings: every Fanatically listing, in Luster or not (and why not, where
     * the import said), and for one that is, its status, categories and how many
     * previous owners it has, each as the import writes them.
     *
     * @param array<string, bool>       $caps
     * @param list<array<string,mixed>> $listingMap
     */
    private function compareListings(PDO $source, PDO $target, string $p, array $caps, array $listingMap, FanaticallyComparison $c): void
    {
        $section = 'listings';
        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}listings` ORDER BY id ASC");
            [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));
            $registry = [];
            foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                $registry[(int) $row[$pkCol]] = $row;
            }
            $records = $this->readListingRecords($target, $this->listingRefSource(), $registry);

            $lifecycle    = [];
            $hasLifecycle = $this->lifecycleTableState($target) !== 'missing';
            if ($hasLifecycle) {
                foreach (self::strictRows($target, 'SELECT fanlisting_id, lifecycle_status FROM `lstr_listing_lifecycle`') as $row) {
                    $lifecycle[(int) $row['fanlisting_id']] = (string) $row['lifecycle_status'];
                }
            }
            $ownersTable = $this->previousOwnersTableState($target) === 'present';

            // Categories: Fanatically's for each listing, and which Luster category each
            // became (the Categories step's records), by name for the words.
            $fnCategories = null; // listing id => category ids; null without the table
            $categoryNames = [];
            $categoryTo    = [];
            if ($caps['has_listing_categories']) {
                $fnCategories = [];
                foreach (self::strictRows($source, "SELECT listing_id, category_id FROM `{$p}listing_categories`") as $row) {
                    $fnCategories[(int) $row['listing_id']][] = (int) $row['category_id'];
                }
                foreach (self::strictRows($source, "SELECT id, name FROM `{$p}categories`") as $row) {
                    $categoryNames['f' . (int) $row['id']] = trim((string) $row['name']);
                }
                foreach ((new ImportRecordRepo($target))->forSource($this->listingRefSource(), ImportRecordRepo::CATEGORY) as $record) {
                    $categoryTo[(int) $record['external_id']] = (int) $record['target_id'];
                }
                foreach (self::strictRows($target, 'SELECT id, name FROM lstr_categories') as $row) {
                    $categoryNames['l' . (int) $row['id']] = trim((string) $row['name']);
                }
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't read the listings: " . ImportError::detail($e));
            return;
        }

        // Why the import left a listing out, from the run's own listing map.
        $leftOut = [];
        foreach ($listingMap as $entry) {
            if (is_array($entry) && ($entry['outcome'] ?? null) === 'not_imported' && is_int($entry['id'] ?? null)) {
                $leftOut[$entry['id']] = trim((string) ($entry['reason'] ?? ''));
            }
        }

        $c->compared($section);

        // Fanatically listings that went into one Luster listing are compared together,
        // the way Run made it (C9): its own fields (the status) come from the lowest id
        // going there, its categories and previous owners from all of them combined.
        $groups = []; // Luster id => the Fanatically rows going there, lowest id first ($rows is in id order)
        foreach ($rows as $lst) {
            $srcId = (int) $lst['id'];
            $id    = $records[(string) $srcId] ?? null;
            if ($id !== null) {
                $groups[$id][] = $lst;
                continue;
            }
            $label = self::comparedListingLabel($lst);
            if (($leftOut[$srcId] ?? '') !== '') {
                $c->add($section, FanaticallyComparison::EXPECTED, '', $label, "Not in Luster: the import left it out ({$leftOut[$srcId]}).");
            } else {
                $c->add($section, FanaticallyComparison::UNKNOWN, '', $label, 'Not in Luster: it was never imported, or it was deleted in Luster since.');
            }
        }

        foreach ($groups as $id => $group) {
            $lead  = $group[0];
            $label = implode(' and ', array_map(self::comparedListingLabel(...), $group));
            try {
                $differences = [];

                // Status: the lead's, the way the import maps it, against both parts Luster
                // keeps (a lifecycle row, and the listing's own row), which have to agree.
                $fnStatus = (string) ($lead['status'] ?? 'current');
                $now      = self::lusterListingStatus($registry[$id], $isOwned, $lifecycle[$id] ?? null);
                $wanted   = self::comparedListingStatus($fnStatus, rtrim(trim((string) ($lead['url'] ?? '')), '/'), $hasLifecycle, $now['lifecycle']);
                if ($wanted !== $now) {
                    $differences[] = 'its status is ' . self::statusPairWords($wanted) . ' from Fanatically (' . self::fnStatusWords($fnStatus) . ') but '
                        . self::statusPairWords($now) . ' in Luster';
                }

                // Categories: every listing's going there, through the Categories step's records.
                if ($fnCategories !== null) {
                    $theirs  = [];
                    $missing = []; // a Fanatically category Luster has no record of
                    foreach ($group as $lst) {
                        foreach ($fnCategories[(int) $lst['id']] ?? [] as $catId) {
                            if (isset($categoryTo[$catId])) {
                                $theirs[$categoryTo[$catId]] = true;
                            } else {
                                $missing[$catId] = $categoryNames['f' . $catId] ?? "#{$catId}";
                            }
                        }
                    }
                    $st = $target->prepare('SELECT category_id FROM lstr_listing_categories WHERE fanlisting_id = :id');
                    if ($st === false || !$st->execute(['id' => $id])) {
                        throw new ImportFailure("the database didn't answer");
                    }
                    $ours = array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
                    $name = static fn(int $cid): string => "'" . ($categoryNames['l' . $cid] ?? "#{$cid}") . "'";
                    $onlyTheirs = array_map($name, array_keys(array_diff_key($theirs, $ours)));
                    $onlyOurs   = array_map($name, array_keys(array_diff_key($ours, $theirs)));
                    if ($onlyTheirs !== [] || $missing !== []) {
                        $differences[] = 'in Fanatically it has the categor(ies) ' . implode(', ', array_merge($onlyTheirs, array_map(static fn(string $n): string => "'{$n}'", array_values($missing))))
                            . ($missing !== [] ? ' (' . count($missing) . " of them not in Luster's categories)" : '') . ' that the Luster listing doesn\'t';
                    }
                    if ($onlyOurs !== []) {
                        $differences[] = 'in Luster it has the categor(ies) ' . implode(', ', $onlyOurs) . ' that Fanatically doesn\'t';
                    }
                }

                // How many previous owners, combined as Run combines them (planPreviousOwners():
                // an entry an earlier listing going there has is dropped from a later one), and
                // only when Fanatically says (an empty list included). A list it can't read or
                // use changes what the import did in ways Compare can't see (a new listing gets
                // the usable ones, one already in Luster keeps its own), so then they aren't
                // compared, and the listing doesn't count as agreeing.
                $says     = false;
                $unusable = [];
                $combined = 0;
                $earlier  = [];
                foreach ($group as $lst) {
                    $owners = $this->parsePreviousOwners($lst, self::comparedListingLabel($lst));
                    if (in_array($owners['state'], ['malformed', 'unusable'], true)) {
                        $unusable[] = self::comparedListingLabel($lst);
                    }
                    if (!in_array($owners['state'], ['clear', 'list'], true)) {
                        continue;
                    }
                    $says  = true;
                    $added = [];
                    foreach ($owners['owners'] as $owner) {
                        if (!isset($earlier[$owner['key']])) {
                            $combined++;
                            $added[$owner['key']] = true;
                        }
                    }
                    $earlier += $added;
                }
                if ($unusable !== []) {
                    $c->add($section, FanaticallyComparison::EXPECTED, '', $label,
                        'Its previous owners weren\'t compared: the list ' . (count($group) > 1 ? 'of ' . implode(' and ', $unusable) . ' ' : '')
                        . "in Fanatically can't be used, so the import left it out. Check this listing's previous owners in Luster by hand.");
                } elseif ($says) {
                    $ourCount = $ownersTable ? count($this->readPreviousOwnerRows($target, $id)) : 0;
                    if ($combined !== $ourCount) {
                        $differences[] = "it has {$combined} previous owner(s) in Fanatically and {$ourCount} in Luster";
                    }
                }
            } catch (\Throwable $e) {
                $c->add($section, FanaticallyComparison::CHECK, '', $label, "Luster couldn't compare it: " . ImportError::detail($e));
                continue;
            }

            if ($differences === []) {
                if ($unusable === []) {
                    $c->matched($section, count($group));
                }
                continue;
            }
            $c->add($section, FanaticallyComparison::UNKNOWN, '', $label,
                ucfirst(implode('; ', $differences)) . '. It was changed in Fanatically or in Luster since the import: check which is right.');
        }
    }

    /**
     * Compare's Members, then its Queued updates (compareQueued(), which needs the same
     * member storage). Every Fanatically member goes through its listing's Luster member
     * table, by address the way the database compares them; then every Luster member
     * nobody in Fanatically has.
     *
     * A Fanatically member's values are made what the import writes (memberDecision(),
     * as Overwrite writes them) before they're compared: approval, name, website,
     * country and field answers. Never a password, the joined date, or a member's own
     * privacy choices (show email, show website), which the import leaves as Luster has
     * them. Values that differ are named, never shown.
     *
     * An address Fanatically has more than once in a Luster listing (the same one, or
     * two listings that came over as one) is one member, with what Run leaves it:
     * Overwrite writes each in turn, so the last one's values (and an earlier one's
     * answers the later ones don't have); Skip keeps the first one's. So the members are
     * read twice: first to find the repeated addresses, then to compare.
     *
     * Each listing's member table and fields are worked out the way Run works them out
     * for a listing that's already there (walkMemberStorage() with every recorded listing
     * 'kept'). Addresses are matched in AddressMatcher's temporary sets, on a connection
     * of its own, and the Luster row is found with the database's own `=`, so cafe@ and
     * café@ are one member where the database says so. Fanatically's members are read by
     * id in pages; what grows with the members is the temporary sets, in the database
     * (and, for a repeated address, its rows until it's compared).
     *
     * @param array<string, bool> $caps
     */
    private function compareMembers(PDO $source, PDO $target, string $p, array $caps, ImportOptions $options, FanaticallyComparison $c): void
    {
        $section = 'members';
        $plan    = new FanaticallyRunPlan();
        try {
            try {
                $schema = $this->detectTargetSchema($target);
                [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($schema);
                $registry = [];
                foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                    $registry[(int) $row[$pkCol]] = $row;
                }
                $records = $this->readListingRecords($target, $this->listingRefSource(), $registry);
                $state   = $this->readListingTargetState($target, $schema, true, $options->fnMatchEarlier);
                if ($state === null) {
                    throw new ImportFailure(self::TARGET_UNREADABLE);
                }
                [$fieldPlans, , $fieldError] = $this->readCustomFieldPlans($source, $target, $p, $options, $state['index']);
                if ($fieldError !== null) {
                    throw new ImportFailure($fieldError);
                }
                foreach ($records as $srcId => $lusterId) {
                    $plan->listingIdMap[(int) $srcId]    = (int) $lusterId;
                    $plan->listingOutcomes[(int) $srcId] = 'kept';
                }
                $this->walkMemberStorage($target, $state, $fieldPlans, $plan);
                if ($plan->storageUnread !== '') {
                    throw new ImportFailure("Luster couldn't {$plan->storageUnread}");
                }
                $bound = $this->membersBound($source, $p);
                if ($bound['error'] !== '') {
                    throw new ImportFailure($bound['error']);
                }
                $noMatcher = $this->openWalkMatcher($plan);
                if ($noMatcher !== '') {
                    throw new ImportFailure($noMatcher);
                }
            } catch (\Throwable $e) {
                $why = "Luster couldn't read the members: " . ImportError::detail($e);
                $c->unread($section, $why);
                $c->unread('queued', $why);
                return;
            }

            // Items are grouped by the Luster listing (or the Fanatically one, for a
            // member whose listing isn't in Luster).
            $titles  = $this->listingTitlesOnce($source, $p);
            $groupOf = static function (int $lusterId) use ($registry): string {
                $title = trim((string) ($registry[$lusterId]['title'] ?? ''));
                return $title !== '' ? "'{$title}'" : "Luster listing #{$lusterId}";
            };
            $fnGroupOf = static function (int $srcListing) use ($titles): string {
                $title = trim((string) ($titles()[$srcListing] ?? ''));
                return ($title !== '' ? "'{$title}'" : 'Untitled') . " (Fanatically #{$srcListing})";
            };

            // Three temporary sets per member table, each scoped by the Luster listing:
            // every address Fanatically has, the ones it has more than once, and the ones
            // compared so far. Keyed by the table's own name: where the database tells
            // capitals apart, Fans and fans are two tables (a spelling the database takes
            // as one table just gets its own sets, which is harmless, being scoped).
            $sets  = []; // table => ['all' => set, 'twice' => set, 'done' => set]
            $finds = []; // table => its prepared `=` look-up
            $setsOf = function (string $table) use (&$sets, &$finds, $plan, $target): array {
                if (!isset($sets[$table])) {
                    $n = count($sets);
                    $sets[$table] = ['all' => "cmp{$n}a", 'twice' => "cmp{$n}t", 'done' => "cmp{$n}d"];
                    foreach ($sets[$table] as $set) {
                        $plan->matcher->trackScoped($set, $table, 'email');
                    }
                    $find = $target->prepare("SELECT * FROM `{$table}` WHERE email = :email");
                    if ($find === false) {
                        throw new ImportFailure("Luster couldn't prepare its look-up in {$table}.");
                    }
                    $finds[$table] = $find;
                }
                return $sets[$table];
            };
            $lookUp = static function (string $table, string $email) use (&$finds): array|false {
                $finds[$table]->execute(['email' => $email]);
                $row = $finds[$table]->fetch(PDO::FETCH_ASSOC);
                $finds[$table]->closeCursor();
                return $row;
            };
            // Fanatically's members, page by page, each with its decision; $each gets them.
            // In id order, or ($lastFirst) from the last id back.
            $everyMember = function (\Closure $each, bool $lastFirst = false) use ($source, $p, $bound, $plan, $isOwned, $titles): void {
                $from = null; // the last id the page before read
                while ($bound['upTo'] !== null) {
                    $page = $lastFirst
                        ? self::sourcePageBack($source, "{$p}members", $from, $bound['upTo'])
                        : self::sourcePage($source, "{$p}members", $from, $bound['upTo']);
                    if ($page === []) {
                        return;
                    }
                    $from = (int) $page[array_key_last($page)]['id'];
                    foreach ($page as $mem) {
                        $each($mem, $this->memberDecision($mem, $plan->listingIdMap, $plan->memberStorage, $isOwned, true, $titles));
                    }
                    if (count($page) < self::CHUNK) {
                        return;
                    }
                }
            };

            $c->compared($section);
            $overwrite = $options->conflictStrategy !== 'skip';
            $dropped   = []; // Luster listing => field answers with nowhere to go
            // A repeated address, by its table, Luster listing and Luster's own spelling of it:
            // which of its parts are decided and which differ. Never a value.
            $repeated  = []; // key => ['listing' => int, 'email' => string, 'decided' => array<string,true>, 'differ' => array<string,true>]
            try {
                // First: the skips, and every address, noting the ones that come more than once.
                $everyMember(function (array $mem, array $decision) use ($c, $section, $fnGroupOf, $groupOf, $setsOf, $plan): void {
                    if (isset($decision['skip'])) {
                        $c->add($section, FanaticallyComparison::EXPECTED, $fnGroupOf((int) ($mem['listing_id'] ?? 0)), $decision['skip']['label'], match ($decision['skip']['reason']) {
                            'No email address'     => 'Not in Luster: it has no email address, and every Luster member needs one.',
                            'Listing not imported' => "Not in Luster: its listing isn't in Luster (see Listings).",
                            default                => "Not in Luster: {$decision['skip']['reason']}.",
                        });
                        return;
                    }
                    $sets = $setsOf($decision['table']);
                    if (!$plan->matcher->hasIn($sets['all'], $decision['listing'], $decision['email'])) {
                        $plan->matcher->addIn($sets['all'], $decision['listing'], $decision['email']);
                    } elseif (!$plan->matcher->hasIn($sets['twice'], $decision['listing'], $decision['email'])) {
                        $plan->matcher->addIn($sets['twice'], $decision['listing'], $decision['email']);
                        $c->add($section, FanaticallyComparison::EXPECTED, $groupOf($decision['listing']), $decision['email'],
                            'In Fanatically more than once (the same address, or two listings that came over as one): the import made it one member in Luster.');
                    }
                });

                // Then each member against its Luster row. A repeated address is one member,
                // with what Run leaves it: Skip keeps the first one's values, so they're read in
                // id order and only its first row counts; Overwrite writes each in turn, so they're
                // read from the last id back and each part counts from the last row that has it.
                $everyMember(function (array $mem, array $decision) use ($c, $section, $groupOf, $setsOf, $lookUp, $plan, $isOwned, $overwrite, &$dropped, &$repeated): void {
                    if (isset($decision['skip'])) {
                        return;
                    }
                    $table     = $decision['table'];
                    $listingId = $decision['listing'];
                    $email     = $decision['email'];
                    $sets      = $setsOf($table);
                    $twice     = $plan->matcher->hasIn($sets['twice'], $listingId, $email);
                    $first     = !$plan->matcher->hasIn($sets['done'], $listingId, $email);
                    if ($first) {
                        $plan->matcher->addIn($sets['done'], $listingId, $email);
                    }

                    $row = $lookUp($table, $email);
                    if ($row === false) {
                        if ($first) {
                            $c->add($section, FanaticallyComparison::CHECK, $groupOf($listingId), $email, 'In Fanatically but not in Luster: it joined Fanatically after the import, or it was removed in Luster since.');
                        }
                        return;
                    }
                    $dropped[$listingId] = ($dropped[$listingId] ?? 0) + $decision['dropped'];

                    if (!$twice) {
                        self::compareMemberRow($c, $section, $groupOf($listingId), $email, (array) $decision['update'], $row, $isOwned);
                        return;
                    }
                    if (!$first && !$overwrite) {
                        return; // Skip: only its first row counts
                    }
                    // Luster's own spelling, whatever its email column is called.
                    $key = $table . "\0" . $listingId . "\0" . (string) (array_change_key_case($row, CASE_LOWER)['email'] ?? '');
                    $repeated[$key] ??= ['listing' => $listingId, 'email' => $email, 'decided' => [], 'differ' => []];
                    $writes = array_diff_key((array) $decision['update'], $repeated[$key]['decided']);
                    foreach (array_keys($writes) as $column) {
                        $repeated[$key]['decided'][$column] = true;
                    }
                    foreach (self::memberDifferences($writes, $row, $isOwned) as $part) {
                        $repeated[$key]['differ'][$part] = true;
                    }
                }, $overwrite);

                foreach ($repeated as $member) {
                    $differ = array_keys($member['differ']);
                    if ($differ === []) {
                        $c->matched($section);
                        continue;
                    }
                    $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf($member['listing']), $member['email'],
                        'Its ' . implode(', ', $differ) . ' ' . (count($differ) > 1 ? 'differ' : 'differs')
                        . '. It was changed in Fanatically or in Luster since the import: check which is right.');
                }

                // Every Luster member nobody in Fanatically has.
                $tables = []; // Luster listing => its member table
                foreach ($plan->listingIdMap as $srcId => $lusterId) {
                    $storage = $plan->memberStorage[$srcId] ?? null;
                    if ($storage !== null && $storage['usable']) {
                        $tables[$lusterId] ??= (string) $storage['table'];
                    }
                }
                foreach ($tables as $lusterId => $table) {
                    $all  = $setsOf($table)['all'];
                    $rows = $target->query("SELECT email FROM `{$table}`");
                    if ($rows === false) {
                        throw new ImportFailure("Luster couldn't read {$table}.");
                    }
                    foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $email) {
                        if (!$plan->matcher->hasIn($all, $lusterId, (string) $email)) {
                            $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf($lusterId), (string) $email, 'In Luster but not in Fanatically: added in Luster, or removed from Fanatically since.');
                        }
                    }
                }
            } catch (\Throwable $e) {
                $c->unread($section, "Luster couldn't compare the members: " . ImportError::detail($e));
                $c->unread('queued', "Luster couldn't compare the members, which the queued updates go with.");
                return;
            }

            foreach ($dropped as $lusterId => $count) {
                if ($count > 0) {
                    $c->add($section, FanaticallyComparison::EXPECTED, $groupOf($lusterId), 'Field answers',
                        "{$count} answer(s) in Fanatically are to fields this Luster listing doesn't have, so the import left them out (a listing that was already in Luster keeps its own fields under Skip).");
                }
            }

            $this->compareQueued($source, $target, $p, $caps, $isOwned, $plan, $groupOf, $c);
        } finally {
            $plan->close();
        }
    }

    /** One member's Luster row against what the import writes for it: agrees, or which parts differ. */
    private static function compareMemberRow(FanaticallyComparison $c, string $section, string $group, string $email, array $writes, array $row, bool $isOwned): void
    {
        $differ = self::memberDifferences($writes, $row, $isOwned);
        if ($differ === []) {
            $c->matched($section);
            return;
        }
        $c->add($section, FanaticallyComparison::UNKNOWN, $group, $email,
            'Its ' . implode(', ', $differ) . ' ' . (count($differ) > 1 ? 'differ' : 'differs')
            . '. It was changed in Fanatically or in Luster since the import: check which is right.');
    }

    /**
     * Which of the compared values differ between what the import writes for a member
     * ($update, memberDecision()'s, as Overwrite writes it) and their Luster row, by
     * name: approval, name, website, country, and each field ("the answer to 'colour'").
     * The password, the joined date and the last-updated time are never compared.
     *
     * @param array<string, mixed> $update
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function memberDifferences(array $update, array $row, bool $isOwned): array
    {
        $row    = array_change_key_case($row, CASE_LOWER);
        $words  = ['name' => 'name', 'url' => 'website', 'country' => 'country', 'pending' => 'approval', 'approved' => 'approval'];
        $differ = [];
        foreach ($update as $column => $value) {
            $column = (string) $column;
            if (in_array($column, ['password', 'added', 'updated'], true) || !array_key_exists(strtolower($column), $row)) {
                continue;
            }
            if ((string) $value === (string) ($row[strtolower($column)] ?? '')) {
                continue;
            }
            $differ[] = $words[$column] ?? "answer to '" . (!$isOwned && str_starts_with($column, 'additional_') ? substr($column, 11) : $column) . "'";
        }

        return array_values(array_unique($differ));
    }

    /**
     * Compare's Queued updates: every member's request in Fanatically (pending_update),
     * made what the import queues (queuedChanges(), the fingerprint it keeps), against
     * Luster's queued request for this site (by its import_ref) and the import's history
     * of what it queued. A request still waiting as the history has it agrees; one Luster
     * approved or rejected since is expected; one changed on either side since is unknown.
     * Then every request Luster has for this site that Fanatically doesn't any more.
     * Fanatically's requests are read by id in pages, and Luster's one at a time, so their
     * answers are never all in memory.
     *
     * @param array<string, bool>      $caps
     * @param \Closure(int): string    $groupOf a Luster listing's group label
     */
    private function compareQueued(PDO $source, PDO $target, string $p, array $caps, bool $isOwned, FanaticallyRunPlan $plan, \Closure $groupOf, FanaticallyComparison $c): void
    {
        $section = 'queued';
        try {
            if (!$this->tableHasColumn($target, 'lstr_pending_updates', 'import_ref', true)) {
                throw new ImportFailure(self::QUEUE_NEEDS_MIGRATION);
            }
            $ours = $target->prepare('SELECT fanlisting_id, member_email, changes FROM lstr_pending_updates WHERE import_ref = :ref');
            $others = $target->prepare(
                'SELECT COUNT(*) FROM lstr_pending_updates WHERE fanlisting_id = :fid AND member_email = :email AND (import_ref IS NULL OR import_ref <> :ref)'
            );
            if ($ours === false || $others === false) {
                throw new ImportFailure("the database didn't answer");
            }
            $records = new ImportRecordRepo($target);
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't read the queued updates: " . ImportError::detail($e));
            return;
        }

        $c->compared($section);
        $seen = []; // the import_refs of Fanatically's requests (short strings, never the answers)
        try {
            $lastId = 0;
            while ($caps['has_pending_update']) {
                $st = $source->prepare(
                    "SELECT id, listing_id, email, pending_update FROM `{$p}members`
                      WHERE pending_update IS NOT NULL AND pending_update != '' AND id > :after ORDER BY id ASC LIMIT :limit"
                );
                $st->bindValue(':after', $lastId, PDO::PARAM_INT);
                $st->bindValue(':limit', self::CHUNK, PDO::PARAM_INT);
                $st->execute();
                $page = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($page === []) {
                    break;
                }
                $lastId = (int) $page[array_key_last($page)]['id'];

                foreach ($page as $mem) {
                    $this->compareOneRequest($mem, $isOwned, $plan, $groupOf, $records, $ours, $others, $seen, $c);
                }
                if (count($page) < self::CHUNK) {
                    break;
                }
            }

            // Every request Luster has for this site that Fanatically doesn't any more.
            $prefix = FanaticallySourceKey::refSource($this->knownSourceKey()) . ':';
            $st     = $target->prepare('SELECT fanlisting_id, member_email, import_ref FROM lstr_pending_updates WHERE SUBSTR(import_ref, 1, :n) = :prefix');
            if ($st === false || !$st->execute(['n' => strlen($prefix), 'prefix' => $prefix])) {
                throw new ImportFailure("the database didn't answer");
            }
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!isset($seen[(string) $row['import_ref']])) {
                    $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf((int) $row['fanlisting_id']), strtolower(trim((string) $row['member_email'])),
                        'Waiting in Luster but not in Fanatically any more: approved or rejected in Fanatically, or the member removed there, since.');
                }
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't compare the queued updates: " . ImportError::detail($e));
        }
    }

    /**
     * One Fanatically request for compareQueued(), in runPendingUpdates()' order.
     *
     * @param array<string, mixed> $mem   its {p}members row (id, listing_id, email, pending_update)
     * @param array<string, true>  $seen  the import_refs seen so far, added to
     */
    private function compareOneRequest(
        array $mem, bool $isOwned, FanaticallyRunPlan $plan, \Closure $groupOf, ImportRecordRepo $records,
        \PDOStatement $ours, \PDOStatement $others, array &$seen, FanaticallyComparison $c
    ): void {
        $section    = 'queued';
        $memberId   = (int) ($mem['id'] ?? 0);
        $email      = strtolower(trim((string) ($mem['email'] ?? '')));
        $label      = $email !== '' ? $email : "Member #{$memberId}";
        $srcListing = (int) ($mem['listing_id'] ?? 0);
        $listingId  = $plan->listingIdMap[$srcListing] ?? null;
        $storage    = $plan->memberStorage[$srcListing] ?? null;
        $group      = $listingId !== null ? $groupOf($listingId) : '';

        $why = match (true) {
            $listingId === null                       => "Not queued in Luster: the member's listing isn't in Luster (see Listings).",
            $storage === null || !$storage['usable']  => 'Not queued in Luster: ' . rtrim((string) ($storage['reason'] ?? 'the listing has no member table'), '.') . '.',
            $memberId <= 0                            => "Not queued in Luster: it has no member ID in Fanatically, so Luster can't keep track of it.",
            $email === ''                             => 'Not queued in Luster: the member has no email address.',
            default                                   => null,
        };
        if ($why !== null) {
            $c->add($section, FanaticallyComparison::EXPECTED, $group, $label, $why);
            return;
        }

        [$changes, $empty] = $this->queuedChanges((string) $mem['pending_update'], $storage, $isOwned);
        if ($changes === null) {
            $c->add($section, FanaticallyComparison::EXPECTED, $group, $label, match ($empty) {
                'password'   => 'Not queued in Luster: it only changes a password, and Luster never queues one.',
                'unreadable' => "Not queued in Luster: Fanatically's request can't be read.",
                default      => 'Not queued in Luster: it asks for nothing Luster keeps.',
            });
            return;
        }

        $ref        = FanaticallySourceKey::requestRef($this->knownSourceKey(), $memberId);
        $seen[$ref] = true;
        $wanted     = self::requestFingerprint((int) $listingId, $email, (string) json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $last       = $records->find($this->listingRefSource(), ImportRecordRepo::QUEUED_UPDATE, (string) $memberId)['fingerprint'] ?? null;

        $ours->execute(['ref' => $ref]);
        $mine = $ours->fetch(PDO::FETCH_ASSOC);
        $ours->closeCursor();
        // Luster's own request as it is now: its listing, address and changes, the way the
        // history's fingerprint was made.
        $mineNow = $mine === false ? null : self::requestFingerprint((int) $mine['fanlisting_id'], (string) $mine['member_email'], (string) $mine['changes']);

        if ($last !== null && hash_equals((string) $last, $wanted)) {
            if ($mineNow === null) {
                $c->add($section, FanaticallyComparison::EXPECTED, $group, $label, 'Approved or rejected in Luster already, so it isn\'t waiting there.');
            } elseif (hash_equals((string) $last, $mineNow)) {
                $c->matched($section);
            } else {
                $c->add($section, FanaticallyComparison::UNKNOWN, $group, $label, "Luster's queued request was changed in Luster since the import (its changes, address or listing). Check which is right.");
            }
            return;
        }
        if ($mineNow !== null) {
            $c->add($section, FanaticallyComparison::UNKNOWN, $group, $label, "Luster's queued request isn't the one in Fanatically. It was changed in Fanatically or in Luster since the import: check which is right.");
            return;
        }
        $others->execute(['fid' => $listingId, 'email' => $email, 'ref' => $ref]);
        $waiting = (int) $others->fetchColumn();
        $others->closeCursor();
        $c->add($section, $waiting > 0 ? FanaticallyComparison::EXPECTED : FanaticallyComparison::CHECK, $group, $label, $waiting > 0
            ? "Another request for this member was waiting in Luster, so the import didn't queue this one."
            : 'In Fanatically but not waiting in Luster: it was made after the import, or Luster\'s was removed since.');
    }

    /**
     * Compare's Codes, sizes and donors: every Fanatically listing code (a collective
     * one, listing 0, is the collective part's), in runCodes()' order, found in Luster
     * only through its import_ref, then compared the way the import writes it: its
     * Luster listing, its file (import_source_file), its approval, and its size and
     * donor through the code's own size_id and donor_id (those tables have no
     * import_ref), each worked out the way Run works them out (resolveCodeSize(), the
     * donor by its name with the database's `=`). Then every Luster code with this
     * site's import_ref whose Fanatically code is gone. Fanatically's codes are read by
     * id in pages; only code numbers are kept.
     */
    private function compareCodes(PDO $source, PDO $target, string $p, FanaticallyComparison $c): void
    {
        $section = 'codes';
        try {
            if (!$this->hasCodeRefColumns($target)) {
                throw new ImportFailure(self::CODES_NEED_MIGRATION);
            }
            [$regTable, $pkCol] = $this->targetRegistryInfo($this->detectTargetSchema($target));
            $registry = [];
            foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                $registry[(int) $row[$pkCol]] = $row;
            }
            $listings = $this->readListingRecords($target, $this->listingRefSource(), $registry);
            $recorded = $this->recordedCodes($target);
            $st       = $source->query("SELECT MAX(id) FROM `{$p}codes`");
            if ($st === false) {
                throw new ImportFailure("the database didn't answer");
            }
            $max  = $st->fetchColumn();
            $upTo = $max === null || $max === false ? null : (int) $max;
            $code = $target->prepare('SELECT fanlisting_id, size_id, donor_id, status, import_source_file FROM lstr_codes WHERE id = :id');
            $donor = $target->prepare('SELECT id FROM lstr_code_donors WHERE fanlisting_id = :fid AND name = :name LIMIT 1');
            if ($code === false || $donor === false) {
                throw new ImportFailure("the database didn't answer");
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't read the codes: " . ImportError::detail($e));
            return;
        }

        $groupOf = static function (int $lusterId) use ($registry): string {
            $title = trim((string) ($registry[$lusterId]['title'] ?? ''));
            return $title !== '' ? "'{$title}'" : "Luster listing #{$lusterId}";
        };

        $c->compared($section);
        $seen  = []; // Fanatically code numbers this site still has
        $sizes = []; // Luster listing => its sizes (codeSizesOf()), read once
        try {
            $lastId = null;
            while ($upTo !== null) {
                $page = self::sourcePage($source, "{$p}codes", $lastId, $upTo);
                if ($page === []) {
                    break;
                }
                $lastId = (int) $page[array_key_last($page)]['id'];

                foreach ($page as $row) {
                    $srcCodeId    = (int) ($row['id'] ?? 0);
                    $srcListingId = (int) ($row['listing_id'] ?? 0);
                    $sizeLabel    = trim((string) ($row['size_label'] ?? ''));
                    $fileName     = trim((string) ($row['file_name'] ?? ''));
                    if ($srcListingId === 0) {
                        continue; // a collective code: the collective part's
                    }
                    $seen[$srcCodeId] = true;
                    $label     = $fileName !== '' ? PictureLabel::of($fileName) : "Code #{$srcCodeId}";
                    $listingId = $listings[(string) $srcListingId] ?? null;

                    $why = match (true) {
                        $listingId === null => "Not in Luster: its listing isn't in Luster (see Listings).",
                        $fileName === ''    => 'Not in Luster: it has no file name in Fanatically, so the import left it out.',
                        default             => null,
                    };
                    $cantTrack = $why === null
                        ? ($this->codeIdProblem($srcCodeId) ?? CodeIdentity::cantTrack($fileName, true) ?? $this->codeSizeProblem($sizeLabel))
                        : null;
                    if ($cantTrack !== null) {
                        $why = 'Not in Luster: ' . rtrim($cantTrack, '.') . '.';
                    }
                    $mine = $recorded[$srcCodeId] ?? null;
                    if ($why === null && $mine !== null && $mine['listing'] === null) {
                        $why = 'Not a listing code in Luster: ' . rtrim(self::CODE_IS_COLLECTIVE_HERE, '.') . '.';
                    }
                    $group = $listingId !== null ? $groupOf($listingId) : '';
                    if ($why !== null) {
                        $c->add($section, FanaticallyComparison::EXPECTED, $group, $label, $why);
                        continue;
                    }
                    if ($mine === null) {
                        $c->add($section, FanaticallyComparison::CHECK, $group, $label, 'In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.');
                        continue;
                    }

                    $code->execute(['id' => $mine['id']]);
                    $ours = $code->fetch(PDO::FETCH_ASSOC);
                    $code->closeCursor();
                    if ($ours === false) {
                        continue; // removed between the two reads: the last pass doesn't list it either
                    }

                    // Its size and donor as the import works them out.
                    $sizes[$listingId] ??= $this->codeSizesOf($target, $listingId);
                    $wantedSize = $sizeLabel === '' ? null : $this->resolveCodeSize($sizes[$listingId], $sizeLabel);
                    $donorName  = trim((string) ($row['donor_name'] ?? ''));
                    $wantedDonor = null;
                    if ($donorName !== '') {
                        $donor->execute(['fid' => $listingId, 'name' => $donorName]);
                        $found = $donor->fetchColumn();
                        $donor->closeCursor();
                        $wantedDonor = $found === false ? -1 : (int) $found; // -1: Luster has no such donor
                    }

                    $differ = [];
                    if ((int) $ours['fanlisting_id'] !== $listingId) {
                        $differ[] = 'listing';
                    }
                    // Its file. A code an import claimed under Skip keeps no file name
                    // (import_source_file): Run found it by its name, which is cut at 150
                    // characters and can be edited since, so nothing says which file it
                    // is now. Then the file isn't compared, and the code doesn't count as
                    // agreeing; its other parts still are.
                    $fileUnknown = $ours['import_source_file'] === null;
                    if (!$fileUnknown && (string) $ours['import_source_file'] !== $fileName) {
                        $differ[] = 'file';
                    }
                    if ((string) $ours['status'] !== ((int) ($row['is_approved'] ?? 1) === 1 ? 'approved' : 'pending')) {
                        $differ[] = 'approval';
                    }
                    if (($ours['size_id'] === null ? null : (int) $ours['size_id']) !== $wantedSize || ($sizeLabel !== '' && $wantedSize === null)) {
                        $differ[] = 'size';
                    }
                    if (($ours['donor_id'] === null ? null : (int) $ours['donor_id']) !== $wantedDonor) {
                        $differ[] = 'donor';
                    }
                    if ($fileUnknown) {
                        $c->add($section, FanaticallyComparison::EXPECTED, $group, $label,
                            "Its file wasn't compared: an import under Skip found this code in Luster by its name and didn't note which file it was. Importing with Overwrite notes it.");
                    }
                    if ($differ === []) {
                        if (!$fileUnknown) {
                            $c->matched($section);
                        }
                        continue;
                    }
                    $c->add($section, FanaticallyComparison::UNKNOWN, $group, $label,
                        'Its ' . implode(', ', $differ) . ' ' . (count($differ) > 1 ? 'differ' : 'differs')
                        . '. It was changed in Fanatically or in Luster since the import: check which is right.');
                }
                if (count($page) < self::CHUNK) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't compare the codes: " . ImportError::detail($e));
            return;
        }

        // Every listing code of this site's whose Fanatically code is gone.
        foreach ($recorded as $srcCodeId => $mine) {
            if ($mine['listing'] !== null && !isset($seen[$srcCodeId])) {
                $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf($mine['listing']), "Code #{$srcCodeId}",
                    'In Luster but not in Fanatically any more: removed from Fanatically, or moved to its collective codes, since.');
            }
        }
    }

    /**
     * Compare's Affiliates: every Fanatically affiliate's placement on a listing
     * (affiliatePlacements(), Run's own; a collective one is the collective part's),
     * found in Luster only through its import record, then compared the way the import
     * writes it: its listing, address, name, email and approval (never its link-check
     * results, which Luster's own link check changes). Then every record of this site's
     * whose placement Fanatically doesn't have any more.
     */
    private function compareAffiliates(PDO $source, PDO $target, string $p, FanaticallyComparison $c): void
    {
        $section = 'affiliates';
        try {
            [$regTable, $pkCol] = $this->targetRegistryInfo($this->detectTargetSchema($target));
            $registry = [];
            foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                $registry[(int) $row[$pkCol]] = $row;
            }
            $listingIdMap = [];
            foreach ($this->readListingRecords($target, $this->listingRefSource(), $registry) as $srcId => $lusterId) {
                $listingIdMap[(int) $srcId] = (int) $lusterId;
            }
            $rows    = self::strictRows($source, "SELECT * FROM `{$p}affiliates` ORDER BY id ASC");
            $records = (new ImportRecordRepo($target))->forSource($this->listingRefSource(), ImportRecordRepo::AFFILIATE);
            $find    = $target->prepare('SELECT fanlisting_id, name, url, email, pending FROM lstr_affiliates WHERE id = :id');
            if ($find === false) {
                throw new ImportFailure("the database didn't answer");
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't read the affiliates: " . ImportError::detail($e));
            return;
        }
        $groupOf = static function (int $lusterId) use ($registry): string {
            $title = trim((string) ($registry[$lusterId]['title'] ?? ''));
            return $title !== '' ? "'{$title}'" : "Luster listing #{$lusterId}";
        };
        $rowOf = static function (int $id) use ($find): array|false {
            $find->execute(['id' => $id]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();
            return $row;
        };

        $c->compared($section);
        $seen = []; // record keys of the placements Fanatically has
        try {
            foreach ($rows as $aff) {
                $affId = (int) ($aff['id'] ?? 0);
                $url   = rtrim(trim((string) ($aff['url'] ?? '')), '/');
                $label = $url !== '' ? $url : ((string) ($aff['subject'] ?? '') ?: "Affiliate #{$affId}");

                [$scope, $decoded] = $this->parseAffiliateListingIds($aff['listing_ids'] ?? null);
                if ($scope === 'malformed') {
                    $c->add($section, FanaticallyComparison::EXPECTED, '', $label, "Not in Luster: which listings it's on in Fanatically (listing_ids) can't be read, so the import left it out.");
                    continue;
                }
                [$placements, $lost] = self::affiliatePlacements($scope, $decoded, $listingIdMap);
                foreach ($lost as $lid) {
                    $c->add($section, FanaticallyComparison::EXPECTED, '', $label, "Not on Fanatically listing #{$lid} in Luster: that listing isn't in Luster (see Listings).");
                }

                foreach ($placements as $placement => $fid) {
                    if ($placement === 'collective') {
                        continue; // a collective affiliate: the collective part's
                    }
                    $key        = ImportRecordRepo::key((string) $affId, $placement);
                    $seen[$key] = true;
                    $recorded   = $records[$key]['target_id'] ?? null;
                    $ours       = $recorded !== null ? $rowOf((int) $recorded) : false;
                    if ($ours === false) {
                        $c->add($section, FanaticallyComparison::CHECK, $groupOf($fid), $label, 'In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.');
                        continue;
                    }

                    $differ = [];
                    if ((int) ($ours['fanlisting_id'] ?? 0) !== $fid) {
                        $differ[] = 'listing';
                    }
                    if ((string) $ours['url'] !== $url) {
                        $differ[] = 'address';
                    }
                    if ((string) $ours['name'] !== (string) ($aff['subject'] ?? '')) {
                        $differ[] = 'name';
                    }
                    if ((string) $ours['email'] !== (string) ($aff['email'] ?? '')) {
                        $differ[] = 'email';
                    }
                    if ((int) $ours['pending'] !== ((int) ($aff['is_approved'] ?? 1) === 0 ? 1 : 0)) {
                        $differ[] = 'approval';
                    }
                    if ($differ === []) {
                        $c->matched($section);
                        continue;
                    }
                    $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf($fid), $label,
                        'Its ' . implode(', ', $differ) . ' ' . (count($differ) > 1 ? 'differ' : 'differs')
                        . '. It was changed in Fanatically or in Luster since the import: check which is right.');
                }
            }

            // Every listing placement of this site's that Fanatically doesn't have any more.
            foreach ($records as $key => $record) {
                if (!str_starts_with((string) $record['placement'], 'listing:') || isset($seen[$key])) {
                    continue;
                }
                $ours = $rowOf((int) $record['target_id']);
                if ($ours === false) {
                    continue;
                }
                $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf((int) ($ours['fanlisting_id'] ?? 0)), rtrim((string) $ours['url'], '/') ?: "Affiliate #{$record['external_id']}",
                    'In Luster but not in Fanatically any more (or not on this listing there): removed from Fanatically, or taken off this listing, since.');
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't compare the affiliates: " . ImportError::detail($e));
        }
    }

    /**
     * Compare's KIM: every Fanatically KIM entry with a listing in Luster, by listing and
     * address the way the database compares them (KIM has no import records), compared
     * the way runKim() writes it: name, website and approval (kimPendingValue(), with the
     * run's own Options). An address Fanatically has more than once on one listing is one
     * entry: Overwrite leaves the last one's values, Skip the first one's. Then every
     * entry on those listings nobody in Fanatically has.
     *
     * @param array<string, bool> $caps
     */
    private function compareKim(PDO $source, PDO $target, string $p, array $caps, ImportOptions $options, FanaticallyComparison $c): void
    {
        $section = 'kim';
        if (!$caps['has_kim']) {
            $c->compared($section); // Fanatically has no KIM list, so there's nothing to compare
            return;
        }
        $plan = new FanaticallyRunPlan();
        try {
            try {
                [$regTable, $pkCol] = $this->targetRegistryInfo($this->detectTargetSchema($target));
                $registry = [];
                foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                    $registry[(int) $row[$pkCol]] = $row;
                }
                $listingIdMap = [];
                foreach ($this->readListingRecords($target, $this->listingRefSource(), $registry) as $srcId => $lusterId) {
                    $listingIdMap[(int) $srcId] = (int) $lusterId;
                }
                $rows = self::strictRows($source, "SELECT * FROM `{$p}kim` ORDER BY id ASC");
                // Without Luster's KIM add-on there's no list in Luster to compare with.
                $lusterKim = $this->sourceTableState($target, 'lstr_kim_members');
                if ($lusterKim === 'unreadable') {
                    throw new ImportFailure("Luster couldn't check whether it has a KIM list.");
                }
                if ($lusterKim === 'absent') {
                    $c->compared($section);
                    if ($rows !== []) {
                        $c->add($section, FanaticallyComparison::CHECK, '', count($rows) . ' in Fanatically',
                            "Luster has no lstr_kim_members table (its KIM add-on isn't installed, or KIM was never imported), so none of them are in Luster.");
                    }
                    return;
                }
                if ($options->conflictStrategy !== 'skip') {
                    $rows = array_reverse($rows); // Overwrite: the last one's values are what's left
                }
                $noMatcher = $this->openWalkMatcher($plan);
                if ($noMatcher !== '') {
                    throw new ImportFailure($noMatcher);
                }
                $plan->matcher->trackScoped('kimall', 'lstr_kim_members', 'email');
                $plan->matcher->trackScoped('kimtwice', 'lstr_kim_members', 'email');
                $find = $target->prepare('SELECT name, url, pending FROM lstr_kim_members WHERE fanlisting_id = :fid AND email = :email');
                if ($find === false) {
                    throw new ImportFailure("the database didn't answer");
                }
            } catch (\Throwable $e) {
                $c->unread($section, "Luster couldn't read the KIM lists: " . ImportError::detail($e));
                return;
            }
            $groupOf = static function (int $lusterId) use ($registry): string {
                $title = trim((string) ($registry[$lusterId]['title'] ?? ''));
                return $title !== '' ? "'{$title}'" : "Luster listing #{$lusterId}";
            };

            $c->compared($section);
            try {
                foreach ($rows as $kim) {
                    $srcListingId = (int) ($kim['listing_id'] ?? 0);
                    $email        = strtolower(trim((string) ($kim['email'] ?? '')));
                    $label        = $email !== '' ? $email : 'KIM #' . (int) ($kim['id'] ?? 0);
                    if ($srcListingId === 0) {
                        $c->add($section, FanaticallyComparison::EXPECTED, '', $label, "Not in Luster: it's on no listing in Fanatically (listing 0), so Luster has nowhere to put it.");
                        continue;
                    }
                    $fid = $listingIdMap[$srcListingId] ?? null;
                    if ($fid === null) {
                        $c->add($section, FanaticallyComparison::EXPECTED, '', $label, "Not in Luster: its listing isn't in Luster (see Listings).");
                        continue;
                    }
                    if ($plan->matcher->hasIn('kimall', $fid, $email)) {
                        if (!$plan->matcher->hasIn('kimtwice', $fid, $email)) {
                            $plan->matcher->addIn('kimtwice', $fid, $email);
                            $c->add($section, FanaticallyComparison::EXPECTED, $groupOf($fid), $label, 'On its KIM list in Fanatically more than once: the import made it one entry in Luster.');
                        }
                        continue;
                    }
                    $plan->matcher->addIn('kimall', $fid, $email);

                    $find->execute(['fid' => $fid, 'email' => $email]);
                    $ours = $find->fetch(PDO::FETCH_ASSOC);
                    $find->closeCursor();
                    if ($ours === false) {
                        $c->add($section, FanaticallyComparison::CHECK, $groupOf($fid), $label, 'In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.');
                        continue;
                    }
                    $differ = [];
                    if ((string) $ours['name'] !== (string) ($kim['name'] ?? '')) {
                        $differ[] = 'name';
                    }
                    if ((string) $ours['url'] !== (string) ($kim['url'] ?? '')) {
                        $differ[] = 'website';
                    }
                    if ((int) $ours['pending'] !== $this->kimPendingValue($kim, $options)) {
                        $differ[] = 'approval';
                    }
                    if ($differ === []) {
                        $c->matched($section);
                        continue;
                    }
                    $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf($fid), $label,
                        'Its ' . implode(', ', $differ) . ' ' . (count($differ) > 1 ? 'differ' : 'differs')
                        . '. It was changed in Fanatically or in Luster since the import: check which is right.');
                }

                // Every entry on those listings nobody in Fanatically has.
                $onList = $target->prepare('SELECT email FROM lstr_kim_members WHERE fanlisting_id = :fid');
                if ($onList === false) {
                    throw new ImportFailure("the database didn't answer");
                }
                foreach (array_unique(array_values($listingIdMap)) as $fid) {
                    $onList->execute(['fid' => $fid]);
                    foreach ($onList->fetchAll(PDO::FETCH_COLUMN) as $email) {
                        if (!$plan->matcher->hasIn('kimall', $fid, (string) $email)) {
                            $c->add($section, FanaticallyComparison::UNKNOWN, $groupOf($fid), (string) $email, 'In Luster but not in Fanatically: added in Luster, or removed from Fanatically since.');
                        }
                    }
                }
            } catch (\Throwable $e) {
                $c->unread($section, "Luster couldn't compare the KIM lists: " . ImportError::detail($e));
            }
        } finally {
            $plan->close();
        }
    }

    /**
     * Compare's Pictures: whether each record that has a picture in Fanatically (a
     * listing, a listing code, an affiliate on a listing) has one in Luster, with its file
     * really in Luster's uploads folder. It can't tell whether a picture Luster has still
     * matches Fanatically's (design F); the section's lines say which part is which.
     */
    private function comparePictures(PDO $source, PDO $target, string $p, FanaticallyComparison $c): void
    {
        $section = 'pictures';
        try {
            [$regTable, $pkCol] = $this->targetRegistryInfo($this->detectTargetSchema($target));
            $registry = [];
            foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                $registry[(int) $row[$pkCol]] = $row;
            }
            $listingIdMap = [];
            foreach ($this->readListingRecords($target, $this->listingRefSource(), $registry) as $srcId => $lusterId) {
                $listingIdMap[(int) $srcId] = (int) $lusterId;
            }
            $settingsImage = $target->prepare('SELECT image FROM lstr_fanlisting_settings WHERE fanlisting_id = :id');
            $codeFile      = $target->prepare('SELECT filename FROM lstr_codes WHERE id = :id');
            $affImage      = $target->prepare('SELECT image FROM lstr_affiliates WHERE id = :id');
            if ($settingsImage === false || $codeFile === false || $affImage === false) {
                throw new ImportFailure("the database didn't answer");
            }
            $codes = $this->hasCodeRefColumns($target) ? $this->recordedCodes($target) : [];
            $affs  = (new ImportRecordRepo($target))->forSource($this->listingRefSource(), ImportRecordRepo::AFFILIATE);
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't read the pictures: " . ImportError::detail($e));
            return;
        }
        $groupOf = static function (int $lusterId) use ($registry): string {
            $title = trim((string) ($registry[$lusterId]['title'] ?? ''));
            return $title !== '' ? "'{$title}'" : "Luster listing #{$lusterId}";
        };
        $value = static function (\PDOStatement $st, int $id): string {
            $st->execute(['id' => $id]);
            $found = $st->fetchColumn();
            $st->closeCursor();
            return $found === false || $found === null ? '' : (string) $found;
        };
        // One record's picture: agrees, or none in Luster, or Luster's file missing.
        $check = function (string $group, string $label, string $folder, string $ours) use ($c, $section): void {
            if ($ours === '') {
                $c->add($section, FanaticallyComparison::CHECK, $group, $label, "It has a picture in Fanatically but none in Luster. Importing again with Skip fills in a missing picture.");
            } elseif ($this->uploadedFile($folder, $ours) === null) {
                $c->add($section, FanaticallyComparison::CHECK, $group, $label, "Luster has a picture for it, but its file isn't in Luster's uploads folder any more. Importing again with Skip fills it in.");
            } else {
                $c->matched($section);
            }
        };

        $c->compared($section);
        try {
            // Listings.
            foreach (self::strictRows($source, "SELECT id, title, image_file FROM `{$p}listings` ORDER BY id ASC") as $lst) {
                $fid = $listingIdMap[(int) $lst['id']] ?? null;
                if ($fid === null || trim((string) ($lst['image_file'] ?? '')) === '') {
                    continue;
                }
                $check($groupOf($fid), 'Its listing picture', 'listings', $value($settingsImage, $fid));
            }

            // Listing codes: every code has its picture (its file).
            $st = $source->query("SELECT MAX(id) FROM `{$p}codes`");
            $max  = $st === false ? null : $st->fetchColumn();
            $upTo = $max === null || $max === false ? null : (int) $max;
            $lastId = null;
            while ($upTo !== null) {
                $page = self::sourcePage($source, "{$p}codes", $lastId, $upTo);
                if ($page === []) {
                    break;
                }
                $lastId = (int) $page[array_key_last($page)]['id'];
                foreach ($page as $code) {
                    $mine     = $codes[(int) ($code['id'] ?? 0)] ?? null;
                    $fileName = trim((string) ($code['file_name'] ?? ''));
                    if ($mine === null || $mine['listing'] === null || $fileName === '' || (int) ($code['listing_id'] ?? 0) === 0) {
                        continue; // not a listing code Luster has (the Codes section says so)
                    }
                    $check($groupOf((int) $mine['listing']), PictureLabel::of($fileName), 'codes', $value($codeFile, (int) $mine['id']));
                }
                if (count($page) < self::CHUNK) {
                    break;
                }
            }

            // Affiliates with a picture in Fanatically, on each listing Fanatically has them
            // on now (affiliatePlacements(), as Run visits them, so a Skip import can fill
            // in a missing one). One taken off a listing since is the Affiliates section's.
            foreach (self::strictRows($source, "SELECT id, url, subject, image_file, listing_ids FROM `{$p}affiliates` ORDER BY id ASC") as $aff) {
                if (trim((string) ($aff['image_file'] ?? '')) === '') {
                    continue;
                }
                [$scope, $decoded] = $this->parseAffiliateListingIds($aff['listing_ids'] ?? null);
                if ($scope === 'malformed') {
                    continue;
                }
                $label = rtrim(trim((string) ($aff['url'] ?? '')), '/') ?: (string) ($aff['subject'] ?? '');
                foreach (self::affiliatePlacements($scope, $decoded, $listingIdMap)[0] as $placement => $fid) {
                    $record = $placement === 'collective' ? null : ($affs[ImportRecordRepo::key((string) (int) $aff['id'], $placement)] ?? null);
                    if ($record === null) {
                        continue; // collective (the collective part's), or not in Luster (the Affiliates section's)
                    }
                    $check($groupOf($fid), $label, 'affiliates', $value($affImage, (int) $record['target_id']));
                }
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't compare the pictures: " . ImportError::detail($e));
        }
    }

    /**
     * Compare's collective and site-wide part: collective codes (Fanatically listing 0,
     * by import_ref), collective affiliates (their 'collective' placement's record),
     * joined listings, wishes, adoption applications and categories (each through its
     * import record), each compared the way the import writes it; one the import leaves
     * out is expected, with Run's reason. Items are grouped by what they are ("Joined",
     * "Wishlist" ...). Then every record of this site's whose Fanatically row is gone,
     * while its Luster row is there. A part Fanatically doesn't have (no wishlist table,
     * say) has nothing to compare; one Luster has no table for says so in one line.
     *
     * @param array<string, bool> $caps
     */
    private function compareCollective(PDO $source, PDO $target, string $p, array $caps, FanaticallyComparison $c): void
    {
        $section = 'collective';
        try {
            $records  = new ImportRecordRepo($target);
            $refSource = $this->listingRefSource();
            [$regTable, $pkCol] = $this->targetRegistryInfo($this->detectTargetSchema($target));
            $registry = [];
            foreach (self::strictRows($target, "SELECT * FROM `{$regTable}`") as $row) {
                $registry[(int) $row[$pkCol]] = $row;
            }
            $listingIdMap = [];
            foreach ($this->readListingRecords($target, $refSource, $registry) as $srcId => $lusterId) {
                $listingIdMap[(int) $srcId] = (int) $lusterId;
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't read the collective's records: " . ImportError::detail($e));
            return;
        }

        $c->compared($section);
        $differs = static function (array $differ): ?string {
            return $differ === [] ? null
                : 'Its ' . implode(', ', $differ) . ' ' . (count($differ) > 1 ? 'differ' : 'differs')
                    . '. It was changed in Fanatically or in Luster since the import: check which is right.';
        };
        // One record-kept kind: its Fanatically rows, the Luster row each record points
        // at, the parts to compare; then the records whose Fanatically row is gone (while
        // their Luster row is there). A row Run leaves out before it looks for it
        // ($leftOut: its reason) is expected, whether or not Luster has it from before.
        // A row in Fanatically only is a check, unless Run can't tell which Luster row it
        // is ($whyNot: its reason).
        $kind = function (string $group, string $entity, array $rows, \Closure $labelOf, \PDOStatement $find, \Closure $partsOf, \Closure $oursLabel, \Closure $leftOut, \Closure $whyNot) use ($c, $section, $records, $refSource, $differs): void {
            $mine = $records->forSource($refSource, $entity);
            $rowOf = static function (int $id) use ($find): array|false {
                $find->execute(['id' => $id]);
                $ours = $find->fetch(PDO::FETCH_ASSOC);
                $find->closeCursor();
                return $ours;
            };
            $seen = [];
            foreach ($rows as $row) {
                $srcId = (int) ($row['id'] ?? 0);
                $key   = ImportRecordRepo::key((string) $srcId, '');
                $seen[$key] = true;
                $ours  = isset($mine[$key]) ? $rowOf((int) $mine[$key]['target_id']) : false;
                $skip  = $leftOut($row);
                if ($skip !== null) {
                    $c->add($section, FanaticallyComparison::EXPECTED, $group, $labelOf($row),
                        $ours === false ? "Not in Luster: {$skip}" : "Not compared: the import leaves it out now, as {$skip}");
                    continue;
                }
                if ($ours === false) {
                    $why = $whyNot($row);
                    if ($why !== null) {
                        $c->add($section, FanaticallyComparison::EXPECTED, $group, $labelOf($row), "Not in Luster: {$why}");
                    } else {
                        $c->add($section, FanaticallyComparison::CHECK, $group, $labelOf($row), 'In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.');
                    }
                    continue;
                }
                $what = $differs($partsOf($row, $ours));
                if ($what === null) {
                    $c->matched($section);
                } else {
                    $c->add($section, FanaticallyComparison::UNKNOWN, $group, $labelOf($row), $what);
                }
            }
            foreach ($mine as $key => $record) {
                if (isset($seen[$key])) {
                    continue;
                }
                $ours = $rowOf((int) $record['target_id']);
                if ($ours !== false) {
                    $c->add($section, FanaticallyComparison::UNKNOWN, $group, $oursLabel($ours) ?: "#{$record['external_id']} in Fanatically",
                        'In Luster but not in Fanatically any more: removed from Fanatically since.');
                }
            }
        };
        // How many Luster rows at one address no record holds: more than one, and Run
        // can't tell which one a row is, so it leaves it out (claimable()).
        $couldBe = static function (PDO $target, string $sql, string $entity, \Closure $keyOf) use ($records): \Closure {
            $byKey = [];
            foreach (self::strictRows($target, $sql) as $row) {
                $key = $keyOf($row);
                if ($key !== '') {
                    $byKey[$key][] = (int) $row['id'];
                }
            }
            $held = $records->heldTargets($entity);
            return static fn(string $key): int => $key === '' ? 0 : self::claimable($byKey[$key] ?? [], $held)[1];
        };

        // Whether a part can be compared: Fanatically has its table (else there's nothing
        // to compare), and so does Luster (else one item says none of them are in Luster:
        // an add-on that isn't installed, or a step that was never imported). A table
        // whose check fails makes the whole part unread.
        $present = function (PDO $pdo, string $table): bool {
            $state = $this->sourceTableState($pdo, $table);
            if ($state === 'unreadable') {
                throw new ImportFailure("Luster couldn't check whether {$table} is there.");
            }
            return $state === 'present';
        };
        $partReady = function (string $group, string $fnTable, string $lusterTable) use ($present, $source, $target, $c, $section): bool {
            if (!$present($source, $fnTable)) {
                return false;
            }
            if ($present($target, $lusterTable)) {
                return true;
            }
            $st    = $source->query("SELECT COUNT(*) FROM `{$fnTable}`");
            $count = $st === false ? 0 : (int) $st->fetchColumn();
            if ($count > 0) {
                $c->add($section, FanaticallyComparison::CHECK, $group, "{$count} in Fanatically",
                    "Luster has no {$lusterTable} table (its add-on isn't installed, or these were never imported), so none of them are in Luster.");
            }
            return false;
        };

        try {
            // Joined listings (runJoined()).
            if ($partReady('Joined', "{$p}joined", 'lstr_joined')) {
            $find  = $target->prepare('SELECT name, url, active, status FROM lstr_joined WHERE id = :id');
            $could = $couldBe($target, 'SELECT id, url FROM lstr_joined', ImportRecordRepo::JOINED,
                static fn(array $row): string => self::rowAddressKey((string) $row['url']));
            $kind('Joined', ImportRecordRepo::JOINED, self::strictRows($source, "SELECT * FROM `{$p}joined` ORDER BY id ASC"),
                static fn(array $jl): string => rtrim(trim((string) ($jl['url'] ?? '')), '/') ?: (trim((string) ($jl['subject'] ?? '')) ?: 'Joined listing #' . (int) ($jl['id'] ?? 0)),
                $find,
                static function (array $jl, array $ours): array {
                    $status = (string) ($jl['status'] ?? 'current');
                    $differ = [];
                    if ((string) $ours['name'] !== (string) ($jl['subject'] ?? '')) {
                        $differ[] = 'name';
                    }
                    if ((string) $ours['url'] !== rtrim(trim((string) ($jl['url'] ?? '')), '/')) {
                        $differ[] = 'address';
                    }
                    if ((int) $ours['active'] !== (in_array($status, ['current', 'joined', 'upcoming'], true) ? 1 : 0)
                        || (string) $ours['status'] !== (in_array($status, ['pending', 'inactive'], true) ? 'pending' : 'approved')) {
                        $differ[] = 'status';
                    }
                    return $differ;
                },
                static fn(array $ours): string => rtrim((string) $ours['url'], '/') ?: (string) $ours['name'],
                static fn(array $jl): ?string => rtrim(trim((string) ($jl['url'] ?? '')), '/') === '' ? 'it has no address, and Luster needs one.' : null,
                static function (array $jl) use ($could): ?string {
                    $n = $could(self::rowAddressKey(rtrim(trim((string) ($jl['url'] ?? '')), '/')));
                    return $n > 1 ? "Luster has {$n} joined listings at this address, so the import couldn't tell which one this is." : null;
                });
            }

            // Wishes (runWishlist()).
            if ($caps['has_wishlist'] && $partReady('Wishlist', "{$p}wishlist", 'lstr_wishlist')) {
                $typeMap = ['wanted' => 'wanted', 'granted' => 'granted', 'top' => 'top', 'pending' => 'wanted'];
                $find    = $target->prepare('SELECT subject, url, type FROM lstr_wishlist WHERE id = :id');
                $could   = $couldBe($target, 'SELECT id, url FROM lstr_wishlist', ImportRecordRepo::WISHLIST,
                    static fn(array $row): string => self::rowAddressKey((string) $row['url']));
                $kind('Wishlist', ImportRecordRepo::WISHLIST, self::strictRows($source, "SELECT * FROM `{$p}wishlist` ORDER BY id ASC"),
                    static fn(array $wl): string => (string) ($wl['subject'] ?? '') ?: (rtrim(trim((string) ($wl['url'] ?? '')), '/') ?: 'Wish #' . (int) ($wl['id'] ?? 0)),
                    $find,
                    static function (array $wl, array $ours) use ($typeMap): array {
                        $differ = [];
                        if ((string) $ours['subject'] !== (string) ($wl['subject'] ?? '')) {
                            $differ[] = 'subject';
                        }
                        if ((string) $ours['url'] !== rtrim(trim((string) ($wl['url'] ?? '')), '/')) {
                            $differ[] = 'address';
                        }
                        if ((string) $ours['type'] !== ($typeMap[(string) ($wl['type'] ?? 'wanted')] ?? 'wanted')) {
                            $differ[] = 'type';
                        }
                        return $differ;
                    },
                    static fn(array $ours): string => (string) $ours['subject'] ?: rtrim((string) $ours['url'], '/'),
                    static fn(array $wl): ?string => null,
                    static function (array $wl) use ($could): ?string {
                        $n = $could(self::rowAddressKey(rtrim(trim((string) ($wl['url'] ?? '')), '/')));
                        return $n > 1 ? "Luster has {$n} wishes at this address, so the import couldn't tell which one this is." : null;
                    });
            }

            // Adoption applications (runAdoption()); their status is Luster's to keep.
            if ($caps['has_adoption'] && $partReady('Adoption', "{$p}adoption_applications", 'lstr_adoption_applications')) {
                $find  = $target->prepare('SELECT fanlisting_id, name, email, url FROM lstr_adoption_applications WHERE id = :id');
                $could = $couldBe($target, 'SELECT id, fanlisting_id, email FROM lstr_adoption_applications', ImportRecordRepo::ADOPTION,
                    static fn(array $row): string => ($email = strtolower(trim((string) $row['email']))) === '' ? '' : (int) $row['fanlisting_id'] . ':' . $email);
                $kind('Adoption', ImportRecordRepo::ADOPTION, self::strictRows($source, "SELECT * FROM `{$p}adoption_applications` ORDER BY id ASC"),
                    static fn(array $app): string => strtolower(trim((string) ($app['email'] ?? ''))) ?: 'Application #' . (int) ($app['id'] ?? 0),
                    $find,
                    static function (array $app, array $ours) use ($listingIdMap): array {
                        $differ = [];
                        if ((int) $ours['fanlisting_id'] !== $listingIdMap[(int) $app['listing_id']]) {
                            $differ[] = 'listing';
                        }
                        if ((string) $ours['name'] !== (string) ($app['name'] ?? '')) {
                            $differ[] = 'name';
                        }
                        if ((string) $ours['email'] !== strtolower(trim((string) ($app['email'] ?? '')))) {
                            $differ[] = 'email';
                        }
                        if ((string) ($ours['url'] ?? '') !== (string) ($app['url'] ?? '')) {
                            $differ[] = 'website';
                        }
                        return $differ;
                    },
                    static fn(array $ours): string => (string) $ours['email'] ?: (string) $ours['name'],
                    static fn(array $app): ?string => isset($listingIdMap[(int) ($app['listing_id'] ?? 0)]) ? null : "the listing it's for isn't in Luster (see Listings).",
                    static function (array $app) use ($could, $listingIdMap): ?string {
                        $email = strtolower(trim((string) ($app['email'] ?? '')));
                        $n     = $email === '' ? 0 : $could($listingIdMap[(int) $app['listing_id']] . ':' . $email);
                        return $n > 1 ? "Luster has {$n} applications from this address for this listing, so the import couldn't tell which one this is." : null;
                    });
            }

            // Categories: whether each is there (its name can have had " (2)" added, to
            // keep two sites' apart, so it isn't compared).
            if ($partReady('Categories', "{$p}categories", 'lstr_categories')) {
                $find = $target->prepare('SELECT id, name FROM lstr_categories WHERE id = :id');
                $kind('Categories', ImportRecordRepo::CATEGORY, self::strictRows($source, "SELECT * FROM `{$p}categories` ORDER BY id ASC"),
                    static fn(array $cat): string => ($name = trim((string) ($cat['name'] ?? ''))) !== '' ? "'{$name}'" : 'Category #' . (int) ($cat['id'] ?? 0),
                    $find,
                    static fn(array $cat, array $ours): array => [],
                    static fn(array $ours): string => "'" . (string) $ours['name'] . "'",
                    static fn(array $cat): ?string => trim((string) ($cat['name'] ?? '')) === '' ? 'it has no name.' : null,
                    static fn(array $cat): ?string => null);
            }

            // Collective codes (Fanatically listing 0), by import_ref, each decided the way
            // Run decides it (collectiveCodeDecision(), against the codes no import owns,
            // in Run's order): one Run leaves out is expected, with Run's reason. Without
            // Migration 104's columns nothing can be found by import_ref, and one line
            // says so.
            $codeRows = [];
            $hasRefs  = false;
            if ($partReady('Collective codes', "{$p}codes", 'lstr_codes')) {
                $codeRows = self::strictRows($source, "SELECT * FROM `{$p}codes` WHERE listing_id = 0 ORDER BY id ASC");
                $hasRefs  = $this->hasCodeRefColumns($target);
                if (!$hasRefs && $codeRows !== []) {
                    $c->add($section, FanaticallyComparison::CHECK, 'Collective codes', count($codeRows) . ' in Fanatically',
                        "Not compared: Luster's codes table can't tell which codes an import brought in yet (it needs Migration 104: run the migration page).");
                }
            }
            if ($hasRefs) {
                $recorded  = $this->recordedCodes($target);
                $stored    = $this->unownedCollectiveCodes($target);
                $ambiguous = $this->ambiguousCollectiveCodes(array_map(static fn(array $row): array => [
                    'id'      => (int) ($row['id'] ?? 0),
                    'listing' => 0,
                    'label'   => trim((string) ($row['size_label'] ?? '')),
                    'file'    => trim((string) ($row['file_name'] ?? '')),
                ], $codeRows), $stored);
                $code      = $target->prepare('SELECT fanlisting_id, status, import_source_file FROM lstr_codes WHERE id = :id');
                $seen      = [];
                foreach ($codeRows as $row) {
                    $srcCodeId = (int) ($row['id'] ?? 0);
                    $fileName  = trim((string) ($row['file_name'] ?? ''));
                    $seen[$srcCodeId] = true;
                    $mine  = $recorded[$srcCodeId] ?? null;
                    $label = $fileName !== '' ? PictureLabel::of($fileName) : "Code #{$srcCodeId}";
                    $ours  = false;
                    if ($mine !== null && $mine['listing'] === null) {
                        $code->execute(['id' => $mine['id']]);
                        $ours = $code->fetch(PDO::FETCH_ASSOC);
                        $code->closeCursor();
                    }
                    $decision = $fileName === ''
                        ? ['id' => null, 'reason' => 'It has no file name in Fanatically.']
                        : $this->collectiveCodeDecision($srcCodeId, $mine, $fileName, trim((string) ($row['size_label'] ?? '')), $ambiguous, $stored);
                    if ($decision['reason'] === self::CODE_IS_IN_A_LISTING_HERE) {
                        $c->add($section, FanaticallyComparison::EXPECTED, 'Collective codes', $label, 'Not a collective code in Luster: ' . rtrim(self::CODE_IS_IN_A_LISTING_HERE, '.') . '.');
                        continue;
                    }
                    if ($decision['reason'] !== null) {
                        $c->add($section, FanaticallyComparison::EXPECTED, 'Collective codes', $label,
                            ($ours === false ? 'Not in Luster: ' : 'Not compared: the import leaves it out now. ') . $decision['reason']);
                        continue;
                    }
                    if ($mine === null && $decision['id'] !== null) {
                        $stored = self::withoutCode($stored, $decision['id']); // Run would claim it
                    }
                    if ($ours === false) {
                        $c->add($section, FanaticallyComparison::CHECK, 'Collective codes', $label, 'In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.');
                        continue;
                    }
                    $differ      = [];
                    $fileUnknown = $ours['import_source_file'] === null;
                    if (!$fileUnknown && (string) $ours['import_source_file'] !== $fileName) {
                        $differ[] = 'file';
                    }
                    if ((string) $ours['status'] !== ((int) ($row['is_approved'] ?? 1) === 1 ? 'approved' : 'pending')) {
                        $differ[] = 'approval';
                    }
                    if ($fileUnknown) {
                        $c->add($section, FanaticallyComparison::EXPECTED, 'Collective codes', $label,
                            "Its file wasn't compared: an import under Skip found this code in Luster by its name and didn't note which file it was. Importing with Overwrite notes it.");
                    }
                    $what = $differs($differ);
                    if ($what !== null) {
                        $c->add($section, FanaticallyComparison::UNKNOWN, 'Collective codes', $label, $what);
                    } elseif (!$fileUnknown) {
                        $c->matched($section);
                    }
                }
                foreach ($recorded as $srcCodeId => $mine) {
                    if ($mine['listing'] === null && !isset($seen[$srcCodeId])) {
                        $c->add($section, FanaticallyComparison::UNKNOWN, 'Collective codes', "Code #{$srcCodeId}",
                            'In Luster but not in Fanatically any more: removed from Fanatically, or moved to a listing, since.');
                    }
                }
            }

            // Collective affiliates: their 'collective' placement's record.
            if (!$partReady('Collective affiliates', "{$p}affiliates", 'lstr_affiliates')) {
                return;
            }
            $affs = $records->forSource($refSource, ImportRecordRepo::AFFILIATE);
            $aff  = $target->prepare('SELECT fanlisting_id, name, url, email, pending FROM lstr_affiliates WHERE id = :id');
            $seen = [];
            foreach (self::strictRows($source, "SELECT * FROM `{$p}affiliates` ORDER BY id ASC") as $row) {
                [$scope, $decoded] = $this->parseAffiliateListingIds($row['listing_ids'] ?? null);
                if ($scope === 'malformed' || !isset(self::affiliatePlacements($scope, $decoded, $listingIdMap)[0]['collective'])) {
                    continue; // the Affiliates section's
                }
                $affId = (int) ($row['id'] ?? 0);
                $key   = ImportRecordRepo::key((string) $affId, 'collective');
                $seen[$key] = true;
                $url   = rtrim(trim((string) ($row['url'] ?? '')), '/');
                $label = $url !== '' ? $url : ((string) ($row['subject'] ?? '') ?: "Affiliate #{$affId}");
                $ours  = false;
                if (isset($affs[$key])) {
                    $aff->execute(['id' => (int) $affs[$key]['target_id']]);
                    $ours = $aff->fetch(PDO::FETCH_ASSOC);
                    $aff->closeCursor();
                }
                if ($ours === false) {
                    $c->add($section, FanaticallyComparison::CHECK, 'Collective affiliates', $label, 'In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.');
                    continue;
                }
                $differ = [];
                if ($ours['fanlisting_id'] !== null && (int) $ours['fanlisting_id'] !== 0) {
                    $differ[] = 'listing';
                }
                if ((string) $ours['url'] !== $url) {
                    $differ[] = 'address';
                }
                if ((string) $ours['name'] !== (string) ($row['subject'] ?? '')) {
                    $differ[] = 'name';
                }
                if ((string) $ours['email'] !== (string) ($row['email'] ?? '')) {
                    $differ[] = 'email';
                }
                if ((int) $ours['pending'] !== ((int) ($row['is_approved'] ?? 1) === 0 ? 1 : 0)) {
                    $differ[] = 'approval';
                }
                $what = $differs($differ);
                if ($what === null) {
                    $c->matched($section);
                } else {
                    $c->add($section, FanaticallyComparison::UNKNOWN, 'Collective affiliates', $label, $what);
                }
            }
            foreach ($affs as $key => $record) {
                if ((string) $record['placement'] !== 'collective' || isset($seen[$key])) {
                    continue;
                }
                $aff->execute(['id' => (int) $record['target_id']]);
                $ours = $aff->fetch(PDO::FETCH_ASSOC);
                $aff->closeCursor();
                if ($ours !== false) {
                    $c->add($section, FanaticallyComparison::UNKNOWN, 'Collective affiliates', rtrim((string) $ours['url'], '/') ?: "Affiliate #{$record['external_id']}",
                        'In Luster but not in Fanatically any more (or not collective there): removed from Fanatically, or put on a listing, since.');
                }
            }
        } catch (\Throwable $e) {
            $c->unread($section, "Luster couldn't compare the collective: " . ImportError::detail($e));
        }
    }

    /** A Fanatically listing as Compare names it: its title and number. */
    private static function comparedListingLabel(array $lst): string
    {
        $title = trim((string) ($lst['title'] ?? ''));
        return ($title !== '' ? "'{$title}'" : 'Untitled') . ' (Fanatically #' . (int) $lst['id'] . ')';
    }

    /**
     * The status the import gives a Fanatically listing, as Luster keeps it: a lifecycle
     * row (or none) and the listing row's own status (runListings()' mapping and
     * importLifecycle()). 'current' and 'upcoming' keep theirs, with no lifecycle row;
     * 'closed' and 'adopted_out' are that lifecycle row with an inactive listing row
     * (only inactive where Luster keeps no lifecycle rows); 'pending' and a listing with
     * no address are inactive with no lifecycle row. A status Luster doesn't know is
     * inactive too, and the import leaves any lifecycle row as it is ($lifecycleNow).
     *
     * @return array{lifecycle: ?string, registry: string}
     */
    private static function comparedListingStatus(string $status, string $url, bool $hasLifecycle, ?string $lifecycleNow): array
    {
        if (in_array($status, ['closed', 'adopted_out'], true)) {
            return ['lifecycle' => $hasLifecycle ? $status : null, 'registry' => 'inactive'];
        }
        if (!in_array($status, ['current', 'upcoming', 'pending'], true)) {
            return ['lifecycle' => $lifecycleNow, 'registry' => 'inactive'];
        }
        if ($url === '' || $status === 'pending') {
            return ['lifecycle' => null, 'registry' => 'inactive'];
        }
        return ['lifecycle' => null, 'registry' => $status];
    }

    /**
     * A Luster listing's status as it's kept: its lifecycle row ('closed' /
     * 'adopted_out', or none) and its listing row's own status.
     *
     * @param array<string,mixed> $row its registry row
     * @return array{lifecycle: ?string, registry: string}
     */
    private static function lusterListingStatus(array $row, bool $isOwned, ?string $lifecycle): array
    {
        $lifecycle = $lifecycle !== null && $lifecycle !== '' ? $lifecycle : null;
        if ($isOwned) {
            $registry = match ((int) ($row['status'] ?? 0)) {
                2       => 'current',
                1       => 'upcoming',
                default => 'inactive',
            };
        } elseif ((int) ($row['upcoming'] ?? 0) === 1) {
            $registry = 'upcoming';
        } else {
            $registry = (int) ($row['trouble'] ?? 0) === 1 ? 'inactive' : 'current';
        }

        return ['lifecycle' => $lifecycle, 'registry' => $registry];
    }

    /** A status pair in words: "Closed", or "Closed, with its listing row saying Current" when they disagree. */
    private static function statusPairWords(array $pair): string
    {
        if ($pair['lifecycle'] === null) {
            return self::statusWords($pair['registry']);
        }
        return self::statusWords($pair['lifecycle'])
            . ($pair['registry'] === 'inactive' ? '' : ', with its listing row saying ' . self::statusWords($pair['registry']));
    }

    private static function statusWords(string $status): string
    {
        return match ($status) {
            'current'     => 'Current',
            'upcoming'    => 'Upcoming',
            'closed'      => 'Closed',
            'adopted_out' => 'Adopted Out',
            'inactive'    => 'Inactive',
            default       => $status,
        };
    }

    private static function fnStatusWords(string $status): string
    {
        return match ($status) {
            'pending' => 'Pending',
            default   => self::statusWords($status),
        };
    }

    // -----------------------------------------------------------------------
    // Run (writes to $target)
    // -----------------------------------------------------------------------

    public function run(PDO $source, PDO $target, ImportOptions $options): ImportResult
    {
        set_time_limit(0);
        ini_set('memory_limit', '256M');

        $start  = microtime(true);
        $fnBase = $options->fnTablePrefix;
        $p      = $options->tablePrefix . $fnBase;
        if ($p !== '') {
            try {
                self::assertValidPrefix($p);
            } catch (ImportFailure $e) {
                throw ImportRefused::from($e);
            }
        }
        $rows   = [];
        $imgRows = [];
        $this->transactionLeftOpen = false;
        $this->runLockLost         = false;
        $this->runLockLostMessage  = self::RUN_LOCK_LOST;
        $this->listingMap          = [];
        $states = $this->capabilityStates($source, $p);

        // What the report's header says about this database, read before anything
        // can refuse, so even a refused import's report has it.
        $this->sourceInfo = ['source_key' => '', 'fanatically_version' => $this->versionStamp($source, $p), 'parts' => $states];

        $targetSchema = $this->detectTargetSchema($target);

        // Refused before anything is written: see ENTH_LAYOUT_UNSUPPORTED. So is a part
        // of the Fanatically database Luster couldn't check (capabilityStates()), which
        // is never skipped as if it weren't there.
        $earlyRefusal = null;
        if ($targetSchema !== 'enthusiast_unprefixed') {
            $earlyRefusal = ['Database layout', self::ENTH_LAYOUT_UNSUPPORTED];
        } else {
            $capsRefusal = self::capabilityRefusal($states, $p);
            if ($capsRefusal !== null) {
                $earlyRefusal = ['Fanatically database', $capsRefusal];
            }
        }
        if ($earlyRefusal !== null) {
            return $this->runResult([[
                'type' => $earlyRefusal[0], 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                'errors' => [$earlyRefusal[1] . ' Nothing was imported.'], 'skipped_items' => [],
            ]], [], $start, ImportResult::REFUSED);
        }
        $caps = self::capabilityFlags($states);

        // Where listings go is read from Luster's own database once, strictly, and
        // every listing's custom-field names are worked out from that (reserved
        // names and clashes renamed), all before anything is written. The import
        // waits when any of it couldn't be read, and for Migration 91 when Luster
        // couldn't remember the names: see TARGET_UNREADABLE and FIELD_NAMES_NEED_MIGRATION.
        // Which Fanatically site this is comes first: every listing record is kept
        // under it (FanaticallySourceKey), so without one nothing may be written.
        $keyRefusal     = $this->resolveSourceKey($source, $p, $options);
        $this->sourceInfo['source_key'] = $this->sourceKey ?? '';
        $listingState   = null;
        $fieldPlans     = [];
        $fieldNotes     = [];
        $fieldError     = null;
        $listingMatches = [];
        if ($keyRefusal === null && $options->importListings) {
            $listingState = $this->readListingTargetState($target, $targetSchema, true, $options->fnMatchEarlier);
            if ($listingState !== null) {
                [$fieldPlans, $fieldNotes, $fieldError, $listingMatches] = $this->readCustomFieldPlans($source, $target, $p, $options, $listingState['index']);
            }
        }
        $recordsRefusal = $keyRefusal === null ? $this->importRecordsRefusal($target, $options, $caps) : null;
        $refusal = match (true) {
            $keyRefusal !== null                               => ['Source ID', $keyRefusal],
            $recordsRefusal !== null                           => ['Database update', $recordsRefusal],
            $options->importListings && $listingState === null => ['Database', self::TARGET_UNREADABLE],
            $fieldError !== null                               => ['Custom fields', $fieldError],
            $this->fieldNamesCantBeKept($target, $fieldPlans)  => ['Database update', self::FIELD_NAMES_NEED_MIGRATION],
            $options->importListings && $listingState['lifecycle'] !== 'nullable' && $this->sourceHasArchivedListings($source, $p)
                                                               => ['Database update', self::LIFECYCLE_NEEDS_MIGRATION],
            $options->importListings && $listingState['previousOwners'] === 'missing' && $this->plansHavePreviousOwners($fieldPlans)
                                                               => ['Database update', self::PREVIOUS_OWNERS_NEED_MIGRATION],
            default                                            => null,
        };
        if ($refusal !== null) {
            return $this->runResult([[
                'type' => $refusal[0], 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                'errors' => [$refusal[1] . ' Nothing was imported.'], 'skipped_items' => [],
            ]], [], $start, ImportResult::REFUSED);
        }

        $migrator = $options->imageMode !== ''
            ? new ImageMigrator($this->publicDir, $this->imageTransfer)
            : null;

        $this->zipIndex     = null;
        $this->unanswered   = [];
        $this->stoppedHosts = [];
        $this->pictureSite  = $options->imageMode === 'auto' ? $this->pictureSite($source, $p, $options) : '';
        if ($options->imageMode === 'zip' && $options->zipPath !== '' && $migrator !== null) {
            $this->activeZip = new \ZipArchive();
            if ($this->activeZip->open($options->zipPath) !== true) {
                $this->activeZip = null;
            } else {
                try {
                    $this->zipIndex = new ZipImageIndex($this->activeZip);
                } catch (\Throwable) {
                    $this->zipIndex = null; // each picture says the ZIP couldn't be opened
                }
            }
        }

        // Build a seed-name map for category matching (TFL + TAFL canonical names)
        $seedNames = $this->buildSeedNameMap($target);

        // ── Phase 2: Categories ───────────────────────────────────────────
        $categoryIdMap  = []; // fanatic category_id → lstr_categories.id
        $categoryStep   = ['hold' => 'unticked', 'read' => []]; // for listing categories (R7)
        if ($options->importCategories) {
            [$catRow, $categoryIdMap, $categoriesRead] = $this->runCategories($source, $target, $options, $p, $caps, $seedNames);
            $rows[] = $catRow;
            $categoryStep = ['hold' => $catRow['errors'] === [] ? null : 'failed', 'read' => $categoriesRead];
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 3: Owned Listings + per-listing settings ────────────────
        $listingIdMap    = []; // fanatic listing_id → Luster registry pk
        $memberStorage   = []; // fanatic listing_id → member table, its columns, field plan
        if ($options->importListings) {
            [$listRow, $listingIdMap, $listingDbtables, $imgList, $listingOutcomes, $listingsRead, $this->listingMap] =
                $this->runListings($source, $target, $targetSchema, $options, $p, $caps, $categoryIdMap, $migrator, $listingState, $listingMatches, $categoryStep);

            // Previous owners next, while every listing's save is finished and
            // before any member-table DDL, which would commit an open transaction.
            $ownersRow = $this->transactionLeftOpen
                ? null
                : $this->importPreviousOwners($target, $options, $listingState, $fieldPlans, $listingIdMap, $listingOutcomes);
            if ($this->mustStop()) {
                $rows[] = $listRow;
                if ($ownersRow !== null && self::hasSomethingToReport($ownersRow)) {
                    $rows[] = $ownersRow;
                }
                return $this->importStopped($rows, $imgRows, $start, $options);
            }

            // Member table + field definitions for every imported listing, even one
            // with no members or when Members isn't ticked.
            $provisioned   = $this->provisionMemberStorage($target, $targetSchema, $listingIdMap, $listingDbtables, $listingOutcomes, $fieldPlans);
            $memberStorage = $provisioned['storage'];
            $listRow['warnings'] = array_merge($listRow['warnings'], $fieldNotes, $provisioned['warnings']);
            $listRow['errors']   = array_merge($listRow['errors'], $provisioned['errors']);

            // The old Listing Admin and Enthusiast numbers Fanatically kept, last of
            // all: once every error of the Listings step is in, member tables
            // included, and in a transaction of their own, after the DDL.
            if ($caps['has_origins'] && !$this->transactionLeftOpen && !$this->mustStop()) {
                [$originNotes, $originErrors] = $this->rebuildOrigins($target, $listingsRead, $listingIdMap, $listRow['errors'] !== []);
                $listRow['warnings'] = array_merge($listRow['warnings'], $originNotes);
                $listRow['errors']   = array_merge($listRow['errors'], $originErrors);
            }

            $rows[] = $listRow;
            if (self::hasSomethingToReport($ownersRow)) {
                $rows[] = $ownersRow;
            }
            if (PictureTally::worthShowing($imgList)) {
                $imgRows[] = array_merge(['type' => 'Images (listings)'], $imgList);
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 4: Members ──────────────────────────────────────────────
        // Where Fanatically's members end, read once as the step starts. Members
        // and their queued updates are read up to it and no further (membersBound()).
        // Null: the Members step doesn't run.
        $membersBound = $options->importMembers && !empty($listingIdMap) ? $this->membersBound($source, $p) : null;
        if ($membersBound !== null) {
            $rows[] = $this->runMembers($source, $target, $targetSchema, $options, $p, $caps, $listingIdMap, $memberStorage, $membersBound);
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 11: Pending Member Updates ─────────────────────────────
        if ($membersBound !== null && $caps['has_pending_update']) {
            $rows[] = $this->runPendingUpdates($source, $target, $targetSchema, $p, $listingIdMap, $memberStorage, $options, $membersBound);
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 5: Affiliates ───────────────────────────────────────────
        if ($options->importAffiliates) {
            [$affRow, $imgAff] = $this->runAffiliates($source, $target, $options, $p, $listingIdMap, $migrator);
            $rows[] = $affRow;
            if (PictureTally::worthShowing($imgAff)) {
                $imgRows[] = array_merge(['type' => 'Images (affiliates)'], $imgAff);
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 6: Codes ────────────────────────────────────────────────
        if ($options->importCodes) {
            [$codeRow, $imgCodes] = $this->runCodes($source, $target, $options, $p, $listingIdMap, $migrator);
            $rows[] = $codeRow;
            if (PictureTally::worthShowing($imgCodes)) {
                $imgRows[] = array_merge(['type' => 'Images (codes)'], $imgCodes);
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 7: Joined listings ──────────────────────────────────────
        if ($options->importJoined) {
            [$joinRow, $imgJoin] = $this->runJoined($source, $target, $options, $p, $caps, $categoryIdMap, $migrator);
            $rows[] = $joinRow;
            if (PictureTally::worthShowing($imgJoin)) {
                $imgRows[] = array_merge(['type' => 'Images (joined)'], $imgJoin);
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 8: Wishlist (conditional) ───────────────────────────────
        if ($options->importWishlist && $caps['has_wishlist']) {
            if (AddonAutoInstaller::ensureInstalled($target, WishlistAddon::class) || $this->wishlistAddonInstalled($target)) {
                [$wlRow, $imgWl] = $this->runWishlist($source, $target, $options, $p, $migrator);
                $rows[] = $wlRow;
                if (PictureTally::worthShowing($imgWl)) {
                    $imgRows[] = array_merge(['type' => 'Images (wishlist)'], $imgWl);
                }
            } else {
                $rows[] = ['type' => 'Wishlist', 'imported' => 0, 'skipped' => 0,
                           'warnings' => ['Wishlist add-on could not be installed automatically — wishlist entries were skipped.'],
                           'errors' => [], 'skipped_items' => []];
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 9: KIM (conditional) ────────────────────────────────────
        if ($options->importKim && $caps['has_kim']) {
            if (AddonAutoInstaller::ensureInstalled($target, KimAddon::class) || $this->kimAddonInstalled($target)) {
                $rows[] = $this->runKim($source, $target, $options, $p, $listingIdMap);
            } else {
                $rows[] = ['type' => 'KIM List', 'imported' => 0, 'skipped' => 0,
                           'warnings' => ['KIM add-on could not be installed automatically — KIM entries were skipped.'],
                           'errors' => [], 'skipped_items' => []];
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 10: Adoption applications (conditional) ─────────────────
        if ($options->fnImportAdoption && $caps['has_adoption']) {
            if (AddonAutoInstaller::ensureInstalled($target, AdoptionAddon::class) || $this->adoptionAddonInstalled($target)) {
                $rows[] = $this->runAdoption($source, $target, $options, $p, $listingIdMap);
            } else {
                $rows[] = ['type' => 'Adoption Applications', 'imported' => 0, 'skipped' => 0,
                           'warnings' => ['Adoption add-on could not be installed automatically — adoption applications were skipped.'],
                           'errors' => [], 'skipped_items' => []];
            }
        }

        if ($this->mustStop()) {
            return $this->importStopped($rows, $imgRows, $start, $options);
        }

        // ── Phase 12: Site settings (optional) ────────────────────────────
        if ($options->fnImportSiteSettings) {
            $rows[] = $this->runSiteSettings($source, $target, $p, $options);
        }

        $this->closeActiveZip();

        return $this->runResult($rows, $imgRows, $start);
    }

    /**
     * run()'s result: the rows (with their four counts), what the report's header
     * says about this database ($sourceInfo), and the listing map, when the Listings
     * step got that far.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $imgRows
     * @param string|null $stop ImportResult::REFUSED, ImportResult::STOPPED or null
     */
    private function runResult(array $rows, array $imgRows, float $start, ?string $stop = null): ImportResult
    {
        return new ImportResult(
            self::withZeroCounts($rows), $imgRows, microtime(true) - $start, 'fanatically_1x',
            $stop, $this->sourceInfo, $this->listingMap,
        );
    }

    /**
     * What Fanatically's own database says last upgraded it: the `_schema_version`
     * setting 1.1.16 and later keep. That's Fanatically's word about its last
     * upgrade, not proof that every optional part is there (capabilityStates() looks).
     *
     * @return array{state: 'stamped'|'none'|'unreadable', value: string}
     */
    private function versionStamp(PDO $source, string $p): array
    {
        try {
            $st = $source->prepare("SELECT setting_value FROM `{$p}settings` WHERE setting_key = '_schema_version'");
            if ($st === false || !$st->execute()) {
                return ['state' => 'unreadable', 'value' => ''];
            }
            $value = $st->fetchColumn();
            $st->closeCursor();
        } catch (\Throwable) {
            return ['state' => 'unreadable', 'value' => ''];
        }
        $value = is_scalar($value) ? trim((string) $value) : '';
        return $value === '' ? ['state' => 'none', 'value' => ''] : ['state' => 'stamped', 'value' => mb_substr($value, 0, 40)];
    }

    /**
     * The locks the members and queued-update steps work under: the run lock the
     * caller holds around run(), and each member's address lock, taken before they
     * or their request are read or saved. They must be on the target connection.
     * Without them those steps write nothing.
     */
    public function useLocks(ImportLocks $locks): void
    {
        $this->locks = $locks;
    }

    /**
     * How the Preview opens a connection of its own to Luster's database, where its
     * AddressMatcher keeps the addresses it pretends to add. It's opened for each
     * Preview and closed at its end. Without one, the Members row has no numbers.
     */
    public function useOwnConnection(\Closure $open): void
    {
        $this->ownConnection = $open;
    }

    /** Whether run() has to stop where it is: see importStopped(). */
    private function mustStop(): bool
    {
        return $this->transactionLeftOpen || $this->runLockLost;
    }

    /** The run lock is gone, or couldn't be checked: run() stops, with $message as the reason. */
    private function loseRunLock(string $message): void
    {
        $this->runLockLost        = true;
        $this->runLockLostMessage = $message;
    }

    /** Whether a result row has anything to show (it did something, or has a note or error). @param array<string,mixed> $row */
    private static function hasSomethingToReport(array $row): bool
    {
        return $row['imported'] + $row['skipped'] > 0 || $row['warnings'] !== [] || $row['errors'] !== [];
    }

    /**
     * Closes the image ZIP once the import is done with it. The file is the import
     * page's: it keeps it for a while after the import (ImportKeeps), then removes it.
     */
    private function closeActiveZip(): void
    {
        $this->zipIndex = null;
        if ($this->activeZip !== null) {
            $this->activeZip->close();
            $this->activeZip = null;
        }
    }

    /**
     * The results when the import has to stop (mustStop()): what ran so far, then
     * an "Import stopped" row. When a save left a transaction open
     * (transactionLeftOpen), nothing after it runs, because its first write would
     * commit the half-undone save. When the run lock was lost (runLockLost), nothing
     * after it runs, because another import could be writing too.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $imgRows
     */
    private function importStopped(array $rows, array $imgRows, float $start, ImportOptions $options): ImportResult
    {
        $rows[] = ['type' => 'Import stopped', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                   'errors' => [$this->transactionLeftOpen ? self::TRANSACTION_LEFT_OPEN : $this->runLockLostMessage], 'skipped_items' => []];
        $this->closeActiveZip();
        return $this->runResult($rows, $imgRows, $start, ImportResult::STOPPED);
    }

    /**
     * A step's result row with its four counts (2C). Every Fanatically row a step
     * read comes out created, updated (Luster's row changed to match), unchanged
     * (Luster's row left as it is) or not imported, so not imported is what the
     * other three leave of $read: rows refused, rows that failed, and rows a stop
     * kept it from reaching. imported and skipped stay the sums ImportResult adds
     * up (totalImported(), totalSkipped()).
     *
     * @param array<string,mixed> $rest warnings, errors, skipped_items and the like
     * @return array<string,mixed>
     */
    private static function countedRow(string $type, int $read, int $created, int $updated, int $unchanged, array $rest): array
    {
        $notImported = max(0, $read - $created - $updated - $unchanged);
        return ['type' => $type, 'imported' => $created + $updated, 'skipped' => $unchanged + $notImported,
                'created' => $created, 'updated' => $updated, 'unchanged' => $unchanged, 'not_imported' => $notImported] + $rest;
    }

    /**
     * Rows that never got as far as counting (a step that couldn't start, an
     * add-on that isn't installed, "Import stopped") get four zeros, so every
     * Fanatically row has them. A row with numbers of its own is left alone.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function withZeroCounts(array $rows): array
    {
        foreach ($rows as $i => $row) {
            if (!isset($row['created']) && (int) ($row['imported'] ?? 0) === 0 && (int) ($row['skipped'] ?? 0) === 0) {
                $rows[$i] += ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'not_imported' => 0];
            }
        }
        return $rows;
    }

    // -----------------------------------------------------------------------
    // Phase 2 — Categories
    // -----------------------------------------------------------------------

    /**
     * @param array<string,bool>               $caps
     * @param array<string,array{id:int,network:string}> $seedNames
     * @return array{0:array,1:array<int,int>,2:list<int>} The result row, Fanatically
     *         category id => Luster category id, and every Fanatically category id read
     */
    private function runCategories(PDO $source, PDO $target, ImportOptions $options, string $p, array $caps, array $seedNames): array
    {
        $created      = 0;
        $matched      = []; // Fanatically id => the Luster category it is, for ones Luster already had
        $errors       = [];
        $skippedItems = [];
        $srcIdToNewId = [];
        // A step that can't start: whatever Fanatically rows it had read already
        // ($read) count as not imported.
        $stopped      = static fn(string $error, int $read = 0): array => [
            self::countedRow('Categories', $read, 0, 0, 0, ['warnings' => [], 'errors' => [$error], 'skipped_items' => []]),
            [],
            [],
        ];

        try {
            $rows = self::strictRows($source, "SELECT * FROM `{$p}categories` ORDER BY id ASC");
        } catch (\Throwable $e) {
            return $stopped('Could not read source categories: ' . ImportError::detail($e));
        }

        // Which networks the listings in each category belong to (for seed matching)
        $catApprovedBy = $this->buildCategoryApprovedByMap($source, $p, $caps);

        // Luster's categories, and which of them earlier imports brought in. Read
        // strictly: taken as "nothing there", every category would be added again.
        try {
            [$info, $existing, $customByName, $seenSlugs] = $this->lusterCategories($target);
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::CATEGORY);
            $held    = $records->heldTargets(ImportRecordRepo::CATEGORY);
        } catch (\Throwable $e) {
            return $stopped("Luster couldn't read its categories or what earlier imports brought in (" . ImportError::detail($e) . '), so no categories were imported. Try the import again.', count($rows));
        }
        $writer    = new RecordedRowWriter($target, $records);
        $overwrite = $options->conflictStrategy !== 'skip';
        $managed   = []; // source category ids whose parent this import sets (pass 2)

        // Pass 1: which Luster category each one is.
        foreach ($rows as $cat) {
            $srcId     = (int) $cat['id'];
            $name      = trim((string) $cat['name']);
            $nameLower = strtolower($name);

            if ($name === '') {
                $skippedItems[] = ['label' => "Category #{$srcId}", 'reason' => 'Empty name'];
                continue;
            }
            $label  = "Category '{$name}'";
            $record = $this->importRecord(ImportRecordRepo::CATEGORY, (string) $srcId);
            [$goesTo, $targetId] = $this->categoryTarget(
                $srcId, $nameLower, $mine, $info, $seedNames, $catApprovedBy[$srcId] ?? [], $existing, $customByName, $held
            );

            // 1. Its record.
            if ($goesTo === 'record') {
                $srcIdToNewId[$srcId] = $targetId;
                $matched[$srcId]      = $targetId;
                if ($info[$targetId]['source'] === 'custom' && $overwrite) {
                    $managed[$srcId] = true;
                }
                continue;
            }

            // 2. An official TFL/TAFL category.
            if ($goesTo === 'seed') {
                $seedId = $targetId;
                $result = $writer->save('lstr_categories', $seedId, null, $record);
                if ($result['outcome'] === RecordedRowWriter::SAVED) {
                    $srcIdToNewId[$srcId] = $seedId;
                    $matched[$srcId]      = $seedId;
                    continue;
                }
                $failure  = $this->failedSave($label, $result);
                $errors[] = $failure['error'];
                if ($failure['stop']) {
                    break;
                }
                continue;
            }

            // 3. A custom category with this name that no other record holds.
            if ($goesTo === 'claim') {
                $claimId = $targetId;
                $result  = $writer->save('lstr_categories', $claimId, null, $record);
                if ($result['outcome'] === RecordedRowWriter::SAVED) {
                    $srcIdToNewId[$srcId] = $claimId;
                    $matched[$srcId]      = $claimId;
                    $held[$claimId]       = true;
                    if ($overwrite) {
                        $managed[$srcId] = true;
                    }
                    continue;
                }
                $failure  = $this->failedSave($label, $result);
                $errors[] = $failure['error'];
                if ($failure['stop']) {
                    break;
                }
                continue;
            }

            // 4. A new custom category, numbered when its name is taken.
            [$finalName, $slug] = self::newCategoryName($name, $customByName, $seenSlugs);

            $result = $writer->save('lstr_categories', null, ['name' => $finalName, 'slug' => $slug, 'source' => 'custom', 'parent_id' => null], $record);
            if ($result['outcome'] === RecordedRowWriter::SAVED) {
                $id                                     = $result['id'];
                $srcIdToNewId[$srcId]                   = $id;
                $info[$id]                              = ['name' => $finalName, 'source' => 'custom', 'parent' => null];
                $customByName[strtolower($finalName)]   = $id;
                $existing['custom:' . strtolower($finalName)] = $id;
                $existing['any:' . strtolower($finalName)]    = $id;
                $seenSlugs['custom'][$slug]             = true;
                $held[$id]                              = true;
                $managed[$srcId]                        = true;
                $created++;
                continue;
            }
            $failure  = $this->failedSave($label, $result);
            $errors[] = $failure['error'];
            if ($failure['stop']) {
                break;
            }
        }

        // Pass 2: where each one goes, once every category is known.
        $warnings = [];
        $moved    = []; // Luster categories whose parent pass 2 changed
        if (!$caps['no_parent_id'] && !$this->transactionLeftOpen) {
            [$warnings, $parentErrors, $moved] = $this->placeCategories($target, $rows, $srcIdToNewId, $managed, $info);
            $errors = array_merge($errors, $parentErrors);
        }

        // Where each of Fanatically's category links leads, for old pages.
        if (!$this->transactionLeftOpen) {
            $warnings = array_merge($warnings, $this->saveCategorySlugs($source, $records, $p, $caps, $srcIdToNewId));
        }

        // One Luster already had only changes when pass 2 moved it: Luster keeps its
        // own name, and Skip and official categories never move.
        $updated = 0;
        foreach ($matched as $lusterId) {
            $updated += isset($moved[$lusterId]) ? 1 : 0;
        }

        return [
            self::countedRow('Categories', count($rows), $created, $updated, count($matched) - $updated,
                ['warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems]),
            $srcIdToNewId,
            array_map(static fn(array $cat): int => (int) $cat['id'], $rows),
        ];
    }

    /**
     * Luster's categories as the Categories step matches against them, read strictly
     * (runCategories() and the Preview walk):
     *  0. id => its name, source and parent;
     *  1. "source:name" and "any:name" (lowercased) => id, for resolveSeedId();
     *  2. lowercased custom name => id;
     *  3. source => slug => true.
     *
     * @return array{0: array<int, array{name: string, source: string, parent: ?int}>, 1: array<string,int>, 2: array<string,int>, 3: array<string, array<string,true>>}
     * @throws \Throwable When they can't be read.
     */
    private function lusterCategories(PDO $target): array
    {
        $info         = [];
        $existing     = [];
        $customByName = [];
        $seenSlugs    = [];
        foreach (self::strictRows($target, 'SELECT id, name, slug, source, parent_id FROM lstr_categories') as $row) {
            $id        = (int) $row['id'];
            $nameLower = strtolower((string) $row['name']);
            $info[$id] = [
                'name'   => (string) $row['name'],
                'source' => (string) $row['source'],
                'parent' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            ];
            $existing[$row['source'] . ':' . $nameLower] = $id;
            $existing['any:' . $nameLower]               = $id;
            if ((string) $row['source'] === 'custom') {
                $customByName[$nameLower] = $id;
            }
            if ((string) $row['slug'] !== '') {
                $seenSlugs[(string) $row['source']][(string) $row['slug']] = true;
            }
        }
        return [$info, $existing, $customByName, $seenSlugs];
    }

    /**
     * The name and slug a new custom category gets: its own name, or "Name (2)",
     * "Name (3)" and so on when a custom category already has it, and a slug no custom
     * category has. runCategories() and the Preview walk (walkCategories()) both use it.
     *
     * @param array<string,int>                  $customByName lowercased custom name => id
     * @param array<string, array<string, true>> $seenSlugs    source => slug => true
     * @return array{0: string, 1: string}
     */
    private static function newCategoryName(string $name, array $customByName, array $seenSlugs): array
    {
        $finalName = $name;
        $suffix    = 2;
        while (isset($customByName[strtolower($finalName)])) {
            $finalName = $name . ' (' . $suffix++ . ')';
        }
        $baseSlug = \Luster\Repositories\CategoryRepo::slugify($finalName);
        $slug     = $baseSlug;
        $sn       = 2;
        while (isset($seenSlugs['custom'][$slug])) {
            $slug = $baseSlug . '-' . $sn++;
        }
        return [$finalName, $slug];
    }

    /**
     * Saves where each of Fanatically's category links leads: a CATEGORY_SLUG
     * record for every slug (FanaticallyCategorySlugs) whose category came over,
     * pointing at its Luster category. The compatibility bridge follows an old
     * page's ?fan_cat= or ?category= through them.
     *
     * Fanatically gives a slug two categories share to the last one it read, so the
     * categories are read again in its own order (ORDER BY parent_id, name), sorted
     * by the old database the way Fanatically's page saw them. A slug's record is
     * saved again, pointing wherever it leads now; one a renamed category no longer
     * has keeps leading to that category, so an old link still works. An empty
     * slug, or one of only digits, is never followed (Fanatically reads digits as a
     * category number), so it isn't saved.
     *
     * This never stops the import: when the links can't be read or saved, that's a
     * note, and an old link to a category whose slug wasn't saved shows the whole
     * page, as one Fanatically didn't know did.
     *
     * @param array<string,bool> $caps
     * @param array<int,int>     $map  Fanatically category id => Luster category id
     * @return list<string> notes
     */
    private function saveCategorySlugs(PDO $source, ImportRecordRepo $records, string $p, array $caps, array $map): array
    {
        if ($map === []) {
            return [];
        }
        $note = static fn(string $why): array => [
            "Old category links (?fan_cat= and ?category= on old Fanatically pages) couldn't all be saved, "
                . 'so some of them will show every listing instead of one category: ' . $why,
        ];

        try {
            $ordered = self::strictRows($source, $caps['no_parent_id']
                ? "SELECT id, name FROM `{$p}categories` ORDER BY name ASC"
                : "SELECT id, name, parent_id FROM `{$p}categories` ORDER BY parent_id ASC, name ASC");
        } catch (\Throwable $e) {
            return $note(ImportError::detail($e));
        }
        $slugs = FanaticallyCategorySlugs::slugs(array_map(static fn(array $row): array => [
            'id'        => (int) $row['id'],
            'name'      => (string) $row['name'],
            'parent_id' => (int) ($row['parent_id'] ?? 0),
        ], $ordered));

        foreach ($slugs as $slug => $srcId) {
            $slug = (string) $slug; // A slug of digits comes back from the array as a number.
            if ($slug === '' || ctype_digit($slug) || !isset($map[$srcId])) {
                continue;
            }
            try {
                $records->save($this->listingRefSource(), ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId($slug), '', $map[$srcId]);
            } catch (\Throwable $e) {
                return $note(ImportError::detail($e));
            }
        }

        return [];
    }

    /**
     * Pass 2 of the Categories step: each custom category this import placed gets
     * its Fanatically parent, by the rules the admin form uses (CategoryRepo): one
     * level only, and a parent has to be a top-level custom category.
     *
     *  - Only categories in $managed move: one this import created, and under
     *    Overwrite one with a record or claimed by name. Skip never moves a
     *    category Luster already had, and official TFL/TAFL categories never move.
     *  - Deeper than one level in Fanatically: it goes under its top-level
     *    ancestor and keeps its own name.
     *  - A loop, a parent that's gone or wasn't imported, an official parent, or a
     *    parent that would make two levels in Luster: it's top-level.
     *
     * Each of those is noted. The parents are saved as one batch
     * (saveCategoryParents()); when that fails, it's an error, every category stays
     * where it was, and the notes are left out, since they say where things went.
     *
     * @param list<array<string,mixed>>                                   $rows    Fanatically's categories
     * @param array<int,int>                                              $map     Fanatically id => Luster id
     * @param array<int,true>                                             $managed Fanatically ids this import places
     * @param array<int, array{name: string, source: string, parent: ?int}> $info    Luster's categories, this import's included
     * @return array{0: list<string>, 1: list<string>, 2: array<int,true>} notes, errors, and the
     *         Luster categories whose parent changed (none when saving failed)
     */
    private function placeCategories(PDO $target, array $rows, array $map, array $managed, array $info): array
    {
        [$notes, $changes] = self::categoryPlacement($rows, $map, $managed, $info);
        $error = $changes === [] ? null : $this->saveCategoryParents($target, $changes, $info);

        // The notes say where categories went, so they only stand when they did.
        return $error === null
            ? [$notes, [], array_fill_keys(array_keys($changes), true)]
            : [[], [$error], []];
    }

    /**
     * placeCategories()'s decision, without saving: where each category in $managed
     * goes, by the rules above, and which Luster categories that changes (id => its new
     * parent, null = top level). The Preview walk asks it too, with the categories it
     * pretends to add (ids below 0) in $map and $info.
     *
     * @param list<array<string,mixed>>                                   $rows
     * @param array<int,int>                                              $map
     * @param array<int,true>                                             $managed
     * @param array<int, array{name: string, source: string, parent: ?int}> $info
     * @return array{0: list<string>, 1: array<int, ?int>} the notes, and the changes
     */
    private static function categoryPlacement(array $rows, array $map, array $managed, array $info): array
    {
        $srcParent = [];
        $srcName   = [];
        foreach ($rows as $row) {
            $srcParent[(int) $row['id']] = (int) ($row['parent_id'] ?? 0);
            $srcName[(int) $row['id']]   = trim((string) $row['name']);
        }

        $notes = [];
        $want  = []; // Luster id => the parent it should have (null = top level)
        foreach (array_keys($managed) as $srcId) {
            $lid = $map[$srcId] ?? null;
            if ($lid === null || isset($want[$lid])) {
                continue;
            }
            $name  = $info[$lid]['name'];
            $up    = $srcParent[$srcId] ?? 0;
            $seen  = [$srcId => true];
            $deep  = false;
            $issue = null;
            while ($up !== 0) {
                if (isset($seen[$up])) {
                    $issue = "{$name}: its parent categories in Fanatically go round in a circle, so it's a top-level category in Luster.";
                    break;
                }
                if (!isset($srcParent[$up])) {
                    $issue = "{$name}: its parent category isn't in Fanatically anymore, so it's a top-level category in Luster.";
                    break;
                }
                $seen[$up] = true;
                if ($srcParent[$up] === 0) {
                    break;
                }
                $deep = true;
                $up   = $srcParent[$up];
            }
            if ($up === 0 || $issue !== null) {
                $want[$lid] = null;
                if ($issue !== null) {
                    $notes[] = $issue;
                }
                continue;
            }

            $parentId = $map[$up] ?? null;
            if ($parentId === null) {
                $want[$lid] = null;
                $notes[]    = "{$name}: its parent category, {$srcName[$up]}, wasn't imported, so it's a top-level category in Luster.";
                continue;
            }
            if ($info[$parentId]['source'] !== 'custom') {
                $want[$lid] = null;
                $notes[]    = "{$name}: its parent, {$info[$parentId]['name']}, is an official TFL/TAFL category, and custom categories can't go under those in Luster, so it's a top-level category.";
                continue;
            }
            if ($parentId === $lid) {
                $want[$lid] = null;
                continue;
            }
            $want[$lid] = $parentId;
            if ($deep) {
                $notes[] = "{$name}: it's more than one level deep in Fanatically, and Luster allows one, so it's under {$info[$parentId]['name']}.";
            }
        }

        // One level only, checked against Luster as it will be: the parent has to be
        // top-level, and a category with children of its own can't go under another.
        $parentOf = [];
        foreach ($info as $id => $category) {
            $parentOf[$id] = array_key_exists($id, $want) ? $want[$id] : $category['parent'];
        }
        $hasChildren = [];
        foreach ($parentOf as $id => $parentId) {
            if ($parentId !== null) {
                $hasChildren[$parentId] = true;
            }
        }
        foreach ($want as $lid => $parentId) {
            if ($parentId !== null && ($parentOf[$parentId] !== null || isset($hasChildren[$lid]))) {
                $want[$lid] = null;
                $notes[]    = "{$info[$lid]['name']}: Luster allows one level of categories, and putting it under {$info[$parentId]['name']} would make two, so it's a top-level category.";
            }
        }

        $changes = []; // Luster id => its new parent
        foreach ($want as $lid => $parentId) {
            if ($parentId !== $info[$lid]['parent']) {
                $changes[$lid] = $parentId;
            }
        }
        return [array_values(array_unique($notes)), $changes];
    }

    /**
     * Saves pass 2's parent changes as one batch: all of them or none, because only
     * some of them could leave two levels where Luster allows one (C under A, then
     * A under B). The parents they replace are read first, in the same transaction.
     * A table that can't roll back (MyISAM) keeps what it did, so after a failure
     * each one is read back, put back by hand if it needs it, and read again.
     *
     * @param array<int, ?int> $changes Luster id => the parent it gets (null = top level)
     * @param array<int, array{name: string, source: string, parent: ?int}> $info
     * @return string|null The error, or null when they're all saved.
     */
    private function saveCategoryParents(PDO $target, array $changes, array $info): ?string
    {
        $name     = static fn(int $id): string => $info[$id]['name'] ?? "#{$id}";
        $parentOf = static function (int $id) use ($target, $name): ?int {
            $st = $target->prepare('SELECT parent_id FROM lstr_categories WHERE id = :id');
            if ($st === false || !$st->execute(['id' => $id])) {
                throw new ImportFailure("the database didn't answer");
            }
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $st->closeCursor();
            if ($row === false) {
                throw new ImportFailure("{$name($id)} isn't in Luster anymore");
            }
            return $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
        };
        $setParent = static function (int $id, ?int $parentId) use ($target): void {
            $st = $target->prepare('UPDATE lstr_categories SET parent_id = :pid WHERE id = :id');
            if ($st === false || !$st->execute(['pid' => $parentId, 'id' => $id])) {
                throw new ImportFailure("the database didn't accept it");
            }
        };

        $before = []; // Luster id => its parent before this batch
        try {
            $target->beginTransaction();
            foreach (array_keys($changes) as $id) {
                $before[$id] = $parentOf($id);
            }
            foreach ($changes as $id => $parentId) {
                $setParent($id, $parentId);
            }
            $target->commit();
            return null;
        } catch (\Throwable $e) {
            $error = ImportError::detail($e);
        }

        if ($target->inTransaction()) {
            try {
                $target->rollBack();
            } catch (\Throwable) {}
            if ($target->inTransaction()) {
                $this->transactionLeftOpen = true;
                return "Categories: Luster couldn't set their parent categories ({$error}), and couldn't finish undoing it.";
            }
        }

        foreach ($before as $id => $parentId) {
            try {
                if ($parentOf($id) !== $parentId) {
                    $setParent($id, $parentId);
                }
            } catch (\Throwable) {
                // Read again below, with the rest.
            }
        }
        $left = [];
        foreach ($before as $id => $parentId) {
            try {
                $now = $parentOf($id);
            } catch (\Throwable $e) {
                $left[] = "Luster couldn't check where {$name($id)} is (" . ImportError::detail($e) . ')';
                continue;
            }
            if ($now !== $parentId) {
                $left[] = $now === null ? "{$name($id)} is a top-level category now" : "{$name($id)} is under {$name($now)} now";
            }
        }

        return $left === []
            ? "Categories: Luster couldn't set their parent categories ({$error}), so they're all where they were. Import again to place them."
            : "Categories: Luster couldn't set their parent categories ({$error}), and couldn't put them all back: " . implode('; ', $left)
                . '. Check your categories in Luster, then import again.';
    }

    // -----------------------------------------------------------------------
    // Phase 3 — Owned Listings
    // -----------------------------------------------------------------------

    /**
     * @param array<int,int>      $categoryIdMap Fanatically category id => Luster category id
     * @param array<string,mixed> $state From readListingTargetState(): the same reads the field plans used.
     * @param array<int, array{dest: ?int, via: string, refusal: ?string, address: string, claimMap?: array<string,string>}> $listingMatches
     *        planListingMatches(), via readCustomFieldPlans(): where each Fanatically
     *        listing goes. A destination below 0 is a listing this step creates;
     *        null is a listing that isn't imported.
     * @param array{hold: ?string, read: list<int>} $categoryStep How the Categories step went:
     *        'hold' is why listing categories can't change ('unticked', 'failed') or
     *        null, 'read' every Fanatically category id it read (R7).
     * @return array{0:array,1:array<int,int>,2:array<int,string>,3:array,4:array<int,string>,5:list<array<string,mixed>>}
     *         The last is the Fanatically listings it read (none when the read failed),
     *         for rebuildOrigins(), which run() calls once the step's errors are all in.
     */
    private function runListings(
        PDO $source, PDO $target, string $targetSchema,
        ImportOptions $options, string $p, array $caps,
        array $categoryIdMap, ?ImageMigrator $migrator, array $state, array $listingMatches,
        array $categoryStep = ['hold' => 'unticked', 'read' => []]
    ): array {
        $countAs      = []; // Fanatically listing id => 'created' | 'updated' | 'unchanged' (the 2C counts)
        $errors       = [];
        $skippedItems = [];
        $listingIdMap    = [];
        $listingDbtables = [];
        $listingOutcomes = []; // fanatic listing_id → 'created' | 'updated' | 'kept' (Skip)
        $listingNotes    = []; // "Title: ..." notes for the results page
        $pictures = new PictureTally();

        [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($targetSchema);

        // Each existing listing's member table: Overwrite reuses it instead of
        // generating a new one (which would leave members in an orphaned table).
        // Where each listing goes was planned once, with this same copy
        // ($listingMatches), so the field plans and this step agree.
        $index      = $state['index'];
        $createdIds = []; // planned stand-in id (below 0) => the listing this step created for it
        $refusals   = [];

        $usedDbtables = []; // lower(dbtable/dbprefix) → true
        foreach ($index['dbtables'] as $dt) {
            $usedDbtables[strtolower($dt)] = true;
        }

        // Every table already in the database is off limits for a new listing's
        // member table, not only the ones other listings use. Otherwise a listing
        // called "owned" or "lstr_codes" would be handed Luster's own table.
        foreach ($state['tables'] as $tableName) {
            $usedDbtables[strtolower($tableName)] = true;
        }

        try {
            $srcListings = $source->query("SELECT * FROM `{$p}listings` ORDER BY id ASC")->fetchAll();
        } catch (\Throwable $e) {
            return [
                ['type' => 'Owned Listings', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                 'errors' => ['Could not read listings: ' . ImportError::detail($e)], 'skipped_items' => [],
                 'image_copied' => 0, 'image_skipped' => 0, 'image_errors' => []],
                [], [], ['copied' => 0, 'skipped' => 0, 'errors' => []], [], [], [],
            ];
        }

        // For the report's listing map: why a listing wasn't imported, and why the
        // ones the loop never reached weren't.
        $notImported = []; // Fanatically listing id => why
        $notReached  = null;

        // A Luster listing several Fanatically listings go into gets its own fields
        // (title, dates, description, picture, settings) from the one with the
        // lowest ID, on every import, so the result doesn't depend on order (C9).
        // The leads are the planned ones. One deleted in Fanatically since the
        // import was planned doesn't hand over to the next: planListingMatches()
        // gave its listing its address and matched every later row with that, so
        // the rows after it stop below, the same way they do after an address
        // change. A listing that isn't a lead shaped nothing, so losing one is fine.
        $labels   = self::listingLabels($srcListings);
        $leads    = self::listingLeads($listingMatches);
        $goneLead = null;
        foreach ($leads as $leadId) {
            if (!isset($labels[$leadId]) && ($goneLead === null || $leadId < $goneLead)) {
                $goneLead = $leadId;
            }
        }

        // Load global Fanatically settings that apply to all listings.
        // Fanatically does not store these per-listing; they are site-wide.
        $globalSettings = $this->readGlobalSettings($source, $p);
        $joinNotes      = array_values(array_filter([$this->joinApprovalNote($globalSettings), $this->joinEmailNote($globalSettings)]));

        // Every listing's Fanatically categories, read in full or not at all: a
        // listing whose choices came back short would lose the rest (R7). Read
        // even when they can't change, so the results only explain why when
        // there were some (null: unknown).
        $lcJunction   = []; // listing_id → [category_id, ...]
        $categoryHold = $categoryStep['hold'];
        if (!$caps['has_listing_categories']) {
            $categoryHold ??= 'no_table';
        } else {
            try {
                foreach (self::strictRows($source, "SELECT listing_id, category_id FROM `{$p}listing_categories`") as $row) {
                    $lcJunction[(int) $row['listing_id']][] = (int) $row['category_id'];
                }
            } catch (\Throwable $e) {
                $lcJunction     = null;
                $categoryHold ??= 'unread: ' . ImportError::detail($e);
            }
        }

        foreach (array_values($srcListings) as $position => $lst) {
            $srcId = (int) $lst['id'];
            $url   = rtrim(trim((string) ($lst['url'] ?? '')), '/');

            if ($goneLead !== null && $srcId > $goneLead) {
                // Where this row and the rest belong was worked out with the deleted
                // lead still there: the address it gave its listing, or the listing
                // it would have created. Nothing is written for them.
                $left = count($srcListings) - $position;
                $errors[] = "Fanatically listing #{$goneLead} was deleted in Fanatically while this import was running. "
                    . "The {$left} listing(s) after it weren't imported, because where they belong was worked out with it still there. "
                    . 'Import again to bring them over.';
                $notReached = "Fanatically listing #{$goneLead} was deleted in Fanatically during the import; import again";
                break;
            }

            // Status mapping — whitelist-only: only 'current' and 'upcoming' get their
            // corresponding Luster states; closed, adopted_out, pending, and any future
            // unknown status all map to inactive (trouble=1) to fail safe. Closed and
            // adopted_out also get a lifecycle row (importLifecycle()), and inactive is
            // the registry state an archived listing has anyway.
            $status   = (string) ($lst['status'] ?? 'current');
            $upcoming = $status === 'upcoming' ? 1 : 0;
            $trouble  = ($status !== 'current' && $status !== 'upcoming') ? 1 : 0;

            // Blank-URL listings are imported as inactive regardless of their source status;
            // they can still be matched on re-import via the external-ref map.
            if ($url === '') {
                $trouble  = 1;
                $upcoming = 0;
            }

            // Keep the source status on the import record when the mapping above loses
            // it (Migration 93 made lifecycle rows from this for imports done before
            // the table existed). Only written when the status or blank-URL state
            // produced a lossy mapping.
            $sourceStatusMeta = (($trouble === 1 && $status !== 'pending') || $url === '')
                ? ['source_status' => $status]
                : null;

            // approved_by: '' → '', 'tfl' → 'tfl', 'afl' → 'tafl'
            $approvedBy = (string) ($lst['approved_by'] ?? '');
            if ($approvedBy === 'afl') {
                $approvedBy = 'tafl';
            }

            $openedDate  = (string) ($lst['opened_date'] ?? '');
            $description = (string) ($lst['description'] ?? '');

            $match = $listingMatches[$srcId] ?? null;
            $label = trim((string) ($lst['title'] ?? '')) ?: "Fanatically listing #{$srcId}";
            if ($match === null || $match['dest'] === null) {
                // Not imported: either Luster can't tell safely where it belongs (the
                // refusal says why), or it wasn't there when the import was planned.
                // Nothing is written for it, and it's left out of every later step.
                $refusals[] = $match === null
                    ? "Fanatically listing #{$srcId} ({$label}) wasn't there when this import started, so it wasn't imported. Import again to bring it over."
                    : (string) $match['refusal'];
                $notImported[$srcId] = end($refusals);
                $skippedItems[] = ['label' => $label, 'reason' => 'Not imported, see the note above'];
                continue;
            }
            if (self::addressKey((string) ($lst['url'] ?? '')) !== $match['address']) {
                // Its address changed in Fanatically after the import was planned, so
                // where it was matched may be wrong (another listing's address now, or
                // two). Nothing is written for it, so it's left out of every later step.
                // Later rows were matched after it, assuming it had its old address
                // (a listing it would create or move there), so they stop too, the
                // same way they do after a save that fails.
                $errors[] = "Fanatically listing #{$srcId} ({$label}): its address changed in Fanatically while this import was running, so it wasn't imported and nothing was saved for it. Import again to bring it over.";
                $skippedItems[] = ['label' => $label, 'reason' => 'Its address changed during the import'];
                $notImported[$srcId] = 'Its address changed in Fanatically during the import; import again';
                $left = count($srcListings) - $position - 1;
                if ($left > 0) {
                    $errors[] = "The {$left} listing(s) after it weren't imported either, because where they belong was worked out with its old address. Import again to bring them over.";
                }
                $notReached = "Fanatically listing #{$srcId}'s address changed during the import; import again";
                break;
            }
            $planned    = $match['dest'];
            $existingId = $planned > 0 ? $planned : ($createdIds[$planned] ?? null);

            // The import record this listing gets. Claiming an earlier import's
            // shared record brings its field names along, so they're kept even if
            // saving the field names later fails.
            $refMeta = $sourceStatusMeta ?? [];
            if ($match['via'] === 'legacy' && ($match['claimMap'] ?? []) !== []) {
                $refMeta['field_map'] = $match['claimMap'];
            }
            $refMeta = $refMeta !== [] ? $refMeta : null;

            $isLead = ($leads[$planned] ?? $srcId) === $srcId;
            if ($existingId !== null && ($options->conflictStrategy === 'skip' || !$isLead)) {
                // Left as it is: Skip on a listing Luster already has, or a listing
                // whose own fields come from a Fanatically listing with a lower ID
                // (C9), under either strategy. Skip only fills in what the lead
                // leaves blank in Luster (S3). Its categories are combined with the
                // others' after this loop (applyListingCategories()), and its
                // members, codes and so on follow in their own steps.
                $skip                    = $options->conflictStrategy === 'skip';
                $listingIdMap[$srcId]    = $existingId;
                $listingOutcomes[$srcId] = $skip ? 'kept' : 'updated';
                $filled                  = false;
                if ($skip && $isLead) {
                    [$fillError, $filled] = $this->fillListingBlanks($target, $isOwned, $existingId, $openedDate, $description);
                    if ($fillError !== '') {
                        $errors[] = "Listing '{$label}': {$fillError}";
                    }
                    // A missing picture is filled in too, and nothing else about it
                    // changes (B1). With no settings row yet, one is made holding
                    // just the picture (writePicture()).
                    if ($migrator !== null) {
                        $where = FanaticallyImagePlaces::listing((string) ($lst['image_file'] ?? ''));
                        $this->pictureForSavedRecord($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                            'listings', 'lstr_fanlisting_settings', 'image', 'fanlisting_id', $existingId, true, "Listing '{$label}'", $pictures,
                            [$regTable, $pkCol]);
                    }
                }
                // A blank filled in is a change. Otherwise it's left as it is: Skip,
                // or a listing whose fields come from the lead (C9).
                $countAs[$srcId] = $filled ? 'updated' : 'unchanged';
                // Its record is written even here, so the next import finds it
                // without needing an Overwrite pass.
                if (!$this->upsertExternalRef($target, $existingId, $this->listingRefSource(), (string) $srcId, $refMeta)) {
                    $errors[] = "Listing '" . (string) ($lst['title'] ?? '') . "': Luster couldn't update its record of which Fanatically listing it came from.";
                }
                $fansFansId = trim((string) ($lst['fansfansfans_id'] ?? ''));
                if ($fansFansId !== '') {
                    $this->upsertExternalRef($target, $existingId, 'fansfansfans', $fansFansId);
                }
                if (!$skip && isset($index['dbtables'][$existingId])) {
                    // Its members go into the table the listing has.
                    $listingDbtables[$srcId] = $index['dbtables'][$existingId];
                }
                continue;
            }

            $title   = (string) ($lst['title']   ?? '');
            // Fanatically shows the title wherever a listing's subject is blank, and
            // Luster needs a subject, so a blank one is saved as the title: what
            // Fanatically showed. Fanatically's own test is empty(), so "0" is blank too.
            $subject = !empty($lst['subject']) ? (string) $lst['subject'] : $title;

            // Overwrite: reuse the existing listing's actual dbtable so that member
            // rows land in the correct table, not a freshly generated orphan.
            // Insert: generate a new unique slug.
            $existingIdForOverwrite = $existingId;
            if ($existingIdForOverwrite !== null && isset($index['dbtables'][$existingIdForOverwrite])) {
                $dbtable = $index['dbtables'][$existingIdForOverwrite];
            } else {
                $dbtable = $this->generateDbtable($subject ?: $title, $usedDbtables);
                $usedDbtables[$dbtable] = true;
            }
            $registryWritten = false; // saved for good (committed)
            $registryTouched = false; // the registry statement ran, so it may need undoing
            $before          = null;  // an overwritten row's old values, for undoRegistryWrite()
            try {
                // The registry row and its Closed / Adopted Out record change together
                // or not at all (importLifecycle()). An active row with the archive
                // record left behind shows in both Current and Past; a Closed listing
                // without one is only inactive, and open to joins. Nothing else goes
                // in here, and member tables are set up later, well outside it. A
                // MyISAM `owned` can't roll back, so the catch below checks and puts
                // the row back by hand.
                $target->beginTransaction();
                if ($existingId !== null) {
                    $before = $this->registryRow($target, $regTable, $pkCol, $isOwned, $existingId);
                }
                if ($isOwned) {
                    if ($existingId !== null) {
                        // Categories are saved after this loop (applyListingCategories()).
                        $target->prepare(
                            "UPDATE `owned` SET title=:title, subject=:subject, url=:url,
                             status=:status, opened=:opened
                             WHERE listingid=:id"
                        )->execute([
                            'title' => $title, 'subject' => $subject, 'url' => $url,
                            'status' => ($upcoming ? 1 : ($trouble ? 0 : 2)),
                            'opened' => $openedDate ?: null,
                            'id' => $existingId,
                        ]);
                        $newId = $existingId;
                    } else {
                        $target->prepare(
                            "INSERT INTO `owned` (dbtable, title, subject, url, catid, category_id, status, opened, additional{$state['ownedFill']['columns']})
                             VALUES (:dbtable, :title, :subject, :url, :catid, :category_id, :status, :opened, ''{$state['ownedFill']['values']})"
                        )->execute([
                            'dbtable' => $dbtable, 'title' => $title, 'subject' => $subject,
                            'url' => $url, 'catid' => '', 'category_id' => null,
                            'status' => ($upcoming ? 1 : ($trouble ? 0 : 2)),
                            'opened' => $openedDate ?: null,
                        ]);
                        $newId = (int) $target->lastInsertId();
                    }
                } else {
                    if ($existingId !== null) {
                        $target->prepare(
                            "UPDATE `enth_fanlistings` SET name=:name, subject=:subject, url=:url,
                             upcoming=:upcoming, trouble=:trouble, opened=:opened
                             WHERE id=:id"
                        )->execute([
                            'name' => $title, 'subject' => $subject, 'url' => $url,
                            'upcoming' => $upcoming, 'trouble' => $trouble,
                            'opened' => $openedDate ?: null,
                            'id' => $existingId,
                        ]);
                        $newId = $existingId;
                    } else {
                        $target->prepare(
                            "INSERT INTO `enth_fanlistings` (dbprefix, name, subject, url, catid, upcoming, trouble, opened)
                             VALUES (:dbprefix, :name, :subject, :url, :catid, :upcoming, :trouble, :opened)"
                        )->execute([
                            'dbprefix' => $dbtable, 'name' => $title, 'subject' => $subject,
                            'url' => $url, 'catid' => null,
                            'upcoming' => $upcoming, 'trouble' => $trouble, 'opened' => $openedDate ?: null,
                        ]);
                        $newId = (int) $target->lastInsertId();
                    }
                }
                $registryTouched = true;

                // Closed / Adopted Out come over as real archived listings, and a
                // listing archived in Luster but active in Fanatically is reopened.
                // Before Migration 93 there's nowhere to keep it.
                $lifecycleNote = $state['lifecycle'] !== 'missing'
                    ? $this->importLifecycle($target, (int) $newId, $status, $title, $url !== '')
                    : '';
                $target->commit();

                // Only now, with both saved, does this listing count and get mapped.
                $registryWritten = true;
                $countAs[$srcId] = $existingId === null ? 'created' : 'updated';
                if ($lifecycleNote !== '') {
                    $listingNotes[] = $lifecycleNote;
                }

                $listingIdMap[$srcId]    = $newId;
                $listingDbtables[$srcId] = $dbtable;
                $listingOutcomes[$srcId] = $existingId !== null ? 'updated' : 'created';
                // A later row planned for the same new listing (same address) finds
                // it, and its member table, instead of creating another.
                if ($planned < 0) {
                    $createdIds[$planned] = (int) $newId;
                }
                $index['dbtables'][$newId] = $dbtable;

                // This site's own record (FanaticallySourceKey). REPLACE INTO
                // repairs a stale mapping when the same external ID re-imports to a
                // different Luster listing. When it can't, the record still names
                // another listing, and the field names can't be saved with it
                // (saveFieldMap() checks), so this listing's fields and members are
                // held back and reported.
                if (!$this->upsertExternalRef($target, $newId, $this->listingRefSource(), (string) $srcId, $refMeta)) {
                    $errors[] = "Listing '{$title}': Luster couldn't update its record of which Fanatically listing it came from.";
                }
                $fansFansId = trim((string) ($lst['fansfansfans_id'] ?? ''));
                if ($fansFansId !== '') {
                    $this->upsertExternalRef($target, $newId, 'fansfansfans', $fansFansId);
                }

                // Insert/update lstr_fanlisting_settings
                $this->upsertListingSettings($target, $newId, $approvedBy, $lst['last_updated'] ?? null, $globalSettings, (int) ($lst['for_adoption'] ?? 0), $description);

                // Its picture (B1): Fanatically's, unless Luster's is the same file. A
                // save that fails is listed, and its new file only removed when nothing uses it.
                if ($migrator !== null) {
                    $where = FanaticallyImagePlaces::listing((string) ($lst['image_file'] ?? ''));
                    $this->pictureForSavedRecord($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                        'listings', 'lstr_fanlisting_settings', 'image', 'fanlisting_id', (int) $newId, false, "Listing '{$title}'", $pictures,
                        [$regTable, $pkCol]);
                }

            } catch (\Throwable $e) {
                // Only a save that didn't finish is undone, never one already
                // committed, and nothing more is written while one is still open.
                $undone = '';
                if (!$this->finishFailedTransaction($target)) {
                    // Nothing more may run, not even a check, so a listing the
                    // save may have left behind (a MyISAM `owned` keeps it) is
                    // named with what to do before importing again.
                    $undone = ", and Luster couldn't finish undoing it"
                        . ($registryTouched && !$registryWritten
                            ? ', so it ' . self::uncheckedSaveAdvice($existingId === null, (int) $newId, $url, '')
                            : '.');
                } elseif ($registryTouched && !$registryWritten) {
                    $undone = $this->unfinishedSaveOutcome(
                        $target, $regTable, $pkCol, $isOwned, (int) $newId, $before,
                        $url, (string) $srcId, $refMeta
                    );
                }
                $errors[] = "Listing '{$title}': " . ImportError::detail($e) . $undone;
                if (!$registryWritten) {
                    // The field plans were worked out expecting this listing to be
                    // saved (a new listing, or its new address), and later rows were
                    // matched with that in mind. Carrying on could put a later
                    // listing, and its members' answers, into the wrong listing.
                    $notImported[$srcId] = "It couldn't be saved (the Owned Listings errors say why)";
                    $left = count($srcListings) - $position - 1;
                    if ($left > 0) {
                        $errors[] = "The {$left} listing(s) after it weren't imported, because where they belong depended on this one being saved. Fix the problem above and import again.";
                    }
                    $notReached = "Fanatically listing #{$srcId} couldn't be saved, and where this one belongs depended on it";
                    break;
                }
            }
        }

        // Categories last, once every listing going into a Luster listing is
        // known, so they're combined and saved once (R7). Nothing more runs while
        // a failed save is still open, or once the import has lost its lock.
        if (!$this->transactionLeftOpen && !$this->mustStop()) {
            [$categoryNotes, $categoryErrors, $categorized] = $this->applyListingCategories(
                $source, $p, $target, $regTable, $pkCol, $isOwned, $options->conflictStrategy === 'skip', $srcListings, $labels,
                $listingMatches, $listingIdMap, $listingOutcomes, $lcJunction, $categoryIdMap, $categoryStep['read'], $categoryHold
            );
            $listingNotes = array_merge($listingNotes, $categoryNotes);
            $errors       = array_merge($errors, $categoryErrors);
            $countAs      = self::countCategorized($countAs, $listingIdMap, $categorized);
        }
        $tally = array_count_values($countAs);

        // The report's listing map, in Fanatically's own order.
        $listingMap = [];
        foreach ($srcListings as $lst) {
            $srcId   = (int) $lst['id'];
            $entry   = ['id' => $srcId, 'title' => trim((string) ($lst['title'] ?? '')), 'luster_id' => null, 'outcome' => 'not_imported', 'reason' => ''];
            $counted = $countAs[$srcId] ?? null;
            if ($counted !== null && isset($listingIdMap[$srcId])) {
                $entry['luster_id'] = (int) $listingIdMap[$srcId];
                $entry['outcome']   = match ($counted) {
                    'created' => 'new',
                    'updated' => 'updated',
                    default   => 'kept',
                };
            } else {
                $entry['reason'] = $notImported[$srcId] ?? $notReached ?? "It wasn't saved (the Owned Listings errors say why)";
            }
            $listingMap[] = $entry;
        }

        return [
            self::countedRow('Owned Listings', count($srcListings), $tally['created'] ?? 0, $tally['updated'] ?? 0, $tally['unchanged'] ?? 0, [
                'warnings' => array_merge([$this->sourceIdResultNote()], $refusals, self::sharedListingNotes($listingMatches, $labels), $joinNotes, $listingNotes),
                'errors' => $errors, 'skipped_items' => $skippedItems,
                'image_copied' => $pictures->copied, 'image_skipped' => $pictures->notCopied, 'image_errors' => $pictures->errors,
            ]),
            $listingIdMap,
            $listingDbtables,
            $pictures->row(self::MISSING_PICTURES_ADVICE),
            $listingOutcomes,
            $srcListings,
            $listingMap,
        ];
    }

    // -----------------------------------------------------------------------
    // Phase 4 — Members
    // -----------------------------------------------------------------------

    /**
     * Each member is saved holding the address lock for their address in their
     * Luster listing, the one Join and Update take, so a fan joining or updating
     * there at that moment can't cross with the import (ImportLocks::forAddresses(),
     * MemberImportWrite::save()):
     *  - someone already there is kept (Skip) or updated (Overwrite, their own
     *    showemail/showurl kept);
     *  - someone new gets Join's clean start first: what was left at that free
     *    address (an unused reset link, a request that isn't held, the Collective
     *    Update link) is cleared, then they're added;
     *  - a busy address costs that member only (listed, not imported);
     *  - a read or write that fails costs that member only (an error, not added or
     *    updated);
     *  - the run lock gone after any attempt, or uncheckable, stops the whole
     *    import (runLockLost).
     * Without the locks, or with them on another connection, nothing is written.
     *
     * Members are read in pages by ID, up to the bound read as the step started
     * (membersBound()): each page starts after the last ID the one before it
     * read, so a member deleted from an earlier page can't make the next one skip
     * somebody, and one added while the import runs waits for the next import
     * (the results say how many). No bound, no read.
     *
     * @param array<int,int>                 $listingIdMap
     * @param array<int,array<string,mixed>> $memberStorage From provisionMemberStorage(), keyed by source listing id
     * @param array{upTo: ?int, error: string} $bound       From membersBound()
     */
    private function runMembers(
        PDO $source, PDO $target, string $targetSchema,
        ImportOptions $options, string $p, array $caps,
        array $listingIdMap, array $memberStorage, array $bound
    ): array {
        $read          = 0; // every Fanatically member this step went through
        $tally         = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors        = [];
        $warnings      = [];
        $skippedItems  = [];
        $droppedValues = 0;
        $listingTitles = $this->listingTitlesOnce($source, $p);

        [, , $isOwned] = $this->targetRegistryInfo($targetSchema);

        $locks = $this->locks;
        if ($locks === null || !$locks->isOn($target)) {
            // Nothing was read yet, so nothing counts as not imported.
            return self::countedRow('Members', 0, 0, 0, 0,
                ['warnings' => [], 'errors' => [ImportLocks::MEMBERS_NEED_LOCKS], 'skipped_items' => []]);
        }
        // The address clean-up asks whether the member table is there, and the
        // answer may have been remembered before this import made it.
        $locks->forgetTables();
        $writer  = new MemberImportWrite($locks);
        $countAs = [
            MemberImportWrite::CREATED => 'created',
            MemberImportWrite::UPDATED => 'updated',
            MemberImportWrite::KEPT    => 'unchanged',
        ];

        // Without the bound nothing is read: reading on without it could take in
        // members added while the import runs, and their queued updates with them.
        if ($bound['error'] !== '') {
            return self::countedRow('Members', 0, 0, 0, 0,
                ['warnings' => [], 'errors' => [sprintf(self::BOUND_UNREAD, $bound['error'], 'members')], 'skipped_items' => []]);
        }

        $readFailed = false;
        $lastId     = null; // the last ID the page before read; null on the first page
        $chunk      = [];
        while ($bound['upTo'] !== null) {
            try {
                $chunk = self::sourcePage($source, "{$p}members", $lastId, $bound['upTo']);
                $read += count($chunk);
            } catch (\Throwable $e) {
                $errors[]   = 'Could not read members: ' . ImportError::detail($e);
                $readFailed = true;
                break;
            }
            if ($chunk !== []) {
                $lastId = (int) $chunk[array_key_last($chunk)]['id'];
            }

            foreach ($chunk as $mem) {
                $member = $this->memberDecision($mem, $listingIdMap, $memberStorage, $isOwned, $options->conflictStrategy !== 'skip', $listingTitles);
                if (isset($member['skip'])) {
                    $skippedItems[] = $member['skip'];
                    continue;
                }
                $email       = $member['email'];
                $memberTable = $member['table'];
                $listingId   = $member['listing'];
                $dbprefix    = $member['dbprefix'];
                $data        = $member['insert'];
                $update      = $member['update'];
                $dropped     = $member['dropped'];

                try {
                    [$locked, $saved] = $locks->forAddresses(
                        [[$listingId, $email]],
                        static fn(): string => $writer->save($target, $memberTable, $listingId, $dbprefix, $email, $data, $update),
                    );
                } catch (\Throwable $e) {
                    // This member wasn't added or updated; the rest go on.
                    $errors[] = "Member '{$email}': " . ImportError::detail($e);
                    continue;
                }

                if ($locked === ImportLocks::LOST) {
                    $this->loseRunLock(ImportLocks::RUN_LOCK_LOST_MEMBERS);
                    break 2;
                }
                if ($locked === ImportLocks::BUSY) {
                    $skippedItems[] = ['label' => $email, 'reason' => ImportLocks::MEMBER_ADDRESS_BUSY];
                    continue;
                }
                $tally[$countAs[$saved]]++;
                if ($saved !== MemberImportWrite::KEPT) {
                    $droppedValues += $dropped;
                }
            }

            if (count($chunk) < self::CHUNK) {
                break;
            }
        }

        if ($droppedValues > 0) {
            $warnings[] = "{$droppedValues} custom field value(s) weren't imported because their listing in Luster has no matching field. "
                . '(A listing that was already in Luster keeps its own fields when you pick Skip.)';
        }
        if (!$readFailed && !$this->mustStop()) {
            $added = self::addedSinceNote(self::rowsAbove($source, "{$p}members", $bound['upTo']), 'member');
            if ($added !== null) {
                $warnings[] = $added;
            }
        }

        return self::countedRow('Members', $read, $tally['created'], $tally['updated'], $tally['unchanged'],
            ['warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems]);
    }

    /**
     * What the Members step does with one Fanatically member, up to the save itself.
     * runMembers() and the Preview walk (walkMembers()) both ask it, so they agree on
     * who can be imported, where they go and what's saved:
     *  - no email: listed by number and listing, never imported (every Luster member
     *    needs an address, and the number and listing find them in Fanatically);
     *  - their listing isn't imported, has no usable member table, or that table has no
     *    approval column: listed with why;
     *  - otherwise their address (lowercased and trimmed: it's matched that way), the
     *    table, and what a new member gets ('insert') and one already there ('update';
     *    null under Skip, which keeps them as they are, and without showemail/showurl
     *    under Overwrite, which keeps their own choices). Custom field values go to the
     *    column each field was given by the field plan; one with nowhere to go (a
     *    listing already in Luster left alone under Skip) is dropped and counted
     *    ('dropped'), for the note once they're really added or updated.
     *
     * @param array<string,mixed>            $mem           one {p}members row
     * @param array<int,int>                 $listingIdMap  Fanatically listing id => Luster listing
     * @param array<int,array<string,mixed>> $memberStorage provisionMemberStorage()'s, keyed by Fanatically listing id
     * @param \Closure(): array<int,string>  $listingTitles the Fanatically listings' titles (listingTitlesOnce())
     * @return array{skip: array{label: string, reason: string}}|array{email: string, table: string, dbprefix: string, listing: int, insert: array<string,mixed>, update: ?array<string,mixed>, dropped: int}
     */
    private function memberDecision(
        array $mem, array $listingIdMap, array $memberStorage, bool $isOwned, bool $overwrite, \Closure $listingTitles
    ): array {
        $srcListingId = (int) ($mem['listing_id'] ?? 0);

        $email = strtolower(trim((string) ($mem['email'] ?? '')));
        if ($email === '') {
            $title = (string) ($listingTitles()[$srcListingId] ?? '');
            return ['skip' => [
                'label'  => 'Member #' . (int) ($mem['id'] ?? 0) . ' on '
                    . ($title !== '' ? "'{$title}'" : "Fanatically listing #{$srcListingId}"),
                'reason' => 'No email address',
            ]];
        }

        if (!isset($listingIdMap[$srcListingId])) {
            return ['skip' => ['label' => $email, 'reason' => 'Listing not imported']];
        }

        // The member table was set up once per listing, before any member was
        // written (provisionMemberStorage), whether or not it had members.
        $storage = $memberStorage[$srcListingId] ?? null;
        if ($storage === null || !$storage['usable']) {
            return ['skip' => [
                'label'  => $email,
                'reason' => (string) ($storage['reason'] ?? 'The listing has no member table'),
            ]];
        }
        $memberTable = (string) $storage['table'];
        $columns     = $storage['columns'];

        // Pending vs approved lives in a different column on each schema.
        $statusColumn = $isOwned ? 'pending' : 'approved';
        if (!isset($columns[$statusColumn])) {
            return ['skip' => [
                'label'  => $email,
                'reason' => "The listing's member table has no {$statusColumn} column, so this member's approval couldn't be saved",
            ]];
        }
        $approved = (int) ($mem['is_approved'] ?? 1) === 1;

        $fieldValues = []; // column => value
        $dropped     = 0;
        $cfJson      = trim((string) ($mem['custom_field_values'] ?? ''));
        if ($cfJson !== '' && $cfJson !== 'null') {
            $cf = json_decode($cfJson, true);
            if (is_array($cf)) {
                foreach ($cf as $origName => $val) {
                    $column = $this->plannedFieldColumn($storage['plan'], (string) $origName, $isOwned);
                    if ($column === null || !isset($columns[$column])) {
                        $dropped++;
                        continue;
                    }
                    $fieldValues[$column] = is_scalar($val) ? (string) $val : '';
                }
            }
        }

        $data = [
            'email'     => $email,
            'name'      => (string) ($mem['name']    ?? ''),
            'country'   => \Luster\Core\Countries::canonical((string) ($mem['country'] ?? '')),
            'url'       => (string) ($mem['url']     ?? ''),
            'password'  => (string) ($mem['password_hash'] ?? ''),
            // Fanatically has no such setting, so nobody agreed to show it.
            'showemail' => 0,
            'showurl'   => 1,
            'added'     => (string) ($mem['joined_at'] ?? date('Y-m-d')),
        ];
        if ($isOwned) {
            $data['pending'] = $approved ? 0 : 1;
        } else {
            $data['approved'] = $approved ? 1 : 0;
            $data['updated']  = date('Y-m-d H:i:s');
        }
        // Only columns the table really has: an existing table may be older.
        $data = array_filter($data, static fn(string $col): bool => isset($columns[$col]), ARRAY_FILTER_USE_KEY);
        $data = array_merge($data, $fieldValues);

        $update = null;
        if ($overwrite) {
            $update = $data;
            unset($update['email'], $update['showemail'], $update['showurl']);
        }

        return [
            'email'    => $email,
            'table'    => $memberTable,
            'dbprefix' => (string) ($storage['dbprefix'] ?? $memberTable),
            'listing'  => (int) $listingIdMap[$srcListingId],
            'insert'   => $data,
            'update'   => $update,
            'dropped'  => $dropped,
        ];
    }

    /**
     * The Fanatically listings' titles (sourceListingTitles()), read the first time
     * they're asked for and kept after that: a step only needs them for a member with
     * no email, which most imports don't have.
     *
     * @return \Closure(): array<int,string>
     */
    private function listingTitlesOnce(PDO $source, string $p): \Closure
    {
        $titles = null;
        return function () use (&$titles, $source, $p): array {
            $titles ??= $this->sourceListingTitles($source, $p);
            return $titles;
        };
    }

    /**
     * Where Fanatically's members end, read once as the Members step starts: the
     * highest member ID there is then. The Members step and the queued updates
     * step both read up to it and no further, so a member added while the import
     * runs waits for the next import, and so does their request. It fixes which
     * members are read, not their values: one edited in Fanatically during the
     * import may come over either way, which is what the quiet switch-over is for.
     *
     * @return array{upTo: ?int, error: string} upTo null with no error: there are
     *         no members. An error (what went wrong): it couldn't be read, and
     *         neither step reads without it (BOUND_UNREAD says so).
     */
    private function membersBound(PDO $source, string $p): array
    {
        try {
            $st = $source->query("SELECT MAX(id) FROM `{$p}members`");
            if ($st === false) {
                throw new ImportFailure("the database didn't answer");
            }
            $max = $st->fetchColumn();
        } catch (\Throwable $e) {
            return ['upTo' => null, 'error' => ImportError::detail($e)];
        }

        return ['upTo' => $max === null || $max === false ? null : (int) $max, 'error' => ''];
    }

    /**
     * One page of a Fanatically table, in ID order, up to $upTo: the first page
     * ($afterId null) from the start, each later one after the last ID the page
     * before it read. Paging by ID instead of by position means a row deleted from
     * an earlier page can't shift the next one, and a row added after the step
     * began (above $upTo) isn't read.
     *
     * @return list<array<string,mixed>>
     * @throws \Throwable If it can't be read.
     */
    /**
     * sourcePage() from the other end: the page of rows up to $upTo below $beforeId (all
     * up to $upTo on the first page), highest id first. Compare reads members this way
     * to find what Overwrite leaves a repeated address (the last row's values).
     *
     * @return list<array<string,mixed>>
     */
    private static function sourcePageBack(PDO $source, string $table, ?int $beforeId, int $upTo): array
    {
        if ($beforeId === null) {
            $st = $source->prepare("SELECT * FROM `{$table}` WHERE id <= :upTo ORDER BY id DESC LIMIT :limit");
        } else {
            $st = $source->prepare("SELECT * FROM `{$table}` WHERE id < :before AND id <= :upTo ORDER BY id DESC LIMIT :limit");
            $st->bindValue(':before', $beforeId, PDO::PARAM_INT);
        }
        $st->bindValue(':upTo',  $upTo,       PDO::PARAM_INT);
        $st->bindValue(':limit', self::CHUNK, PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function sourcePage(PDO $source, string $table, ?int $afterId, int $upTo): array
    {
        if ($afterId === null) {
            $st = $source->prepare("SELECT * FROM `{$table}` WHERE id <= :upTo ORDER BY id LIMIT :limit");
        } else {
            $st = $source->prepare("SELECT * FROM `{$table}` WHERE id > :after AND id <= :upTo ORDER BY id LIMIT :limit");
            $st->bindValue(':after', $afterId, PDO::PARAM_INT);
        }
        $st->bindValue(':upTo',  $upTo,       PDO::PARAM_INT);
        $st->bindValue(':limit', self::CHUNK, PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * How many rows of a Fanatically table are above the bound a step read up to
     * (every row, when it had none to read): the ones added after the step began.
     * Null when that can't be read.
     */
    private static function rowsAbove(PDO $source, string $table, ?int $upTo): ?int
    {
        try {
            if ($upTo === null) {
                $st = $source->query("SELECT COUNT(*) FROM `{$table}`");
            } else {
                $st = $source->prepare("SELECT COUNT(*) FROM `{$table}` WHERE id > :upTo");
                $st->bindValue(':upTo', $upTo, PDO::PARAM_INT);
                $st->execute();
            }
            $count = $st === false ? false : $st->fetchColumn();
        } catch (\Throwable) {
            return null;
        }

        return $count === false ? null : (int) $count;
    }

    /**
     * The note for rows added to Fanatically after a step began (rowsAbove()), or
     * null when there were none.
     *
     * @param string $what What the rows are, one of them ('member', 'code').
     */
    private static function addedSinceNote(?int $added, string $what): ?string
    {
        if ($added === 0) {
            return null;
        }
        if ($added === null) {
            return "Luster couldn't check whether any {$what}s were added to Fanatically while this step ran. Any that were come over on the next import.";
        }

        return "{$added} {$what}(s) were added to Fanatically after this step started, so they weren't imported this time. They come over on the next import.";
    }

    // -----------------------------------------------------------------------
    // Phase 5 — Affiliates
    // -----------------------------------------------------------------------

    /** @param array<int,int> $listingIdMap */
    private function runAffiliates(
        PDO $source, PDO $target,
        ImportOptions $options, string $p,
        array $listingIdMap, ?ImageMigrator $migrator
    ): array {
        $read           = 0; // each placement this step went through, and 1 for an affiliate with none
        $tally          = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors         = [];
        $skippedItems   = [];
        $pictures = new PictureTally();
        $malformedCount = 0;
        // A step that can't start: the placements of every affiliate it had read
        // already ($read) count as not imported.
        $stopped        = static fn(string $error, int $read = 0): array => [
            self::countedRow('Affiliates', $read, 0, 0, 0, ['warnings' => [], 'errors' => [$error], 'skipped_items' => []]),
            ['copied' => 0, 'skipped' => 0, 'errors' => []],
        ];

        try {
            $st   = $source->query("SELECT * FROM `{$p}affiliates` ORDER BY id ASC");
            $rows = $st ? $st->fetchAll() : [];
        } catch (\Throwable $e) {
            return $stopped('Could not read affiliates: ' . ImportError::detail($e));
        }

        // Luster's affiliates, and which of them earlier imports brought in. Read
        // strictly: taken as "nothing there", every affiliate would be added again.
        $listingOf = []; // affiliate id => its listing (0 = collective)
        $byUrl     = []; // "listing:address" => affiliate ids
        try {
            foreach (self::strictRows($target, 'SELECT id, fanlisting_id, url FROM lstr_affiliates') as $row) {
                $id  = (int) $row['id'];
                $fid = (int) ($row['fanlisting_id'] ?? 0);
                $key = self::rowAddressKey((string) $row['url']);
                $listingOf[$id] = $fid;
                if ($key !== '') {
                    $byUrl[$fid . ':' . $key][] = $id;
                }
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::AFFILIATE);
            $held    = $records->heldTargets(ImportRecordRepo::AFFILIATE);
        } catch (\Throwable $e) {
            return $stopped("Luster couldn't read its affiliates or what earlier imports brought in (" . ImportError::detail($e) . '), so no affiliates were imported. Try the import again.',
                $this->affiliateUnits($rows, $listingIdMap));
        }
        $writer = new RecordedRowWriter($target, $records);

        foreach ($rows as $index => $aff) {
            $affId = (int) ($aff['id'] ?? 0);
            $url   = rtrim(trim((string) ($aff['url'] ?? '')), '/');
            $key   = self::rowAddressKey($url);

            // Which listings this affiliate belongs to. A list Luster can't read
            // is skipped and reported, never turned into a site-wide affiliate.
            [$scope, $decoded] = $this->parseAffiliateListingIds($aff['listing_ids'] ?? null);
            if ($scope === 'malformed') {
                $skippedItems[] = [
                    'label'  => $url !== '' ? $url : (string) ($aff['subject'] ?? '?'),
                    'reason' => "Luster couldn't read which listings it's on (listing_ids), so it wasn't imported: "
                        . mb_substr(trim((string) ($aff['listing_ids'] ?? '')), 0, 80),
                ];
                $read++;
                $malformedCount++;
                continue;
            }

            // One placement per listing it's on, or 'collective' (R3). A listing that
            // wasn't imported, or was refused, costs that placement only.
            [$placements, $lostIds] = self::affiliatePlacements($scope, $decoded, $listingIdMap);
            foreach ($lostIds as $lid) {
                $skippedItems[] = ['label' => $url, 'reason' => "Fanatically listing_id {$lid} not imported"];
            }
            $read += self::placementUnits($placements, $lostIds);
            if ($placements === []) {
                continue;
            }

            // Its picture is found once (downloaded once, when it comes from the site)
            // and stored once for each row it's written to, so every row owns its file
            // (B2): the admin deletes a row's file when that row's picture changes.
            $where        = FanaticallyImagePlaces::affiliate((string) ($aff['image_file'] ?? ''), array_map('intval', $decoded));
            $find         = $migrator !== null ? $this->pictureFinder($migrator, $options, $where) : null;
            $pictureLabel = "Affiliate '" . ((string) ($aff['subject'] ?? '') ?: $url) . "'";

            $values = [
                'name'                  => (string) ($aff['subject'] ?? ''),
                'email'                 => (string) ($aff['email']   ?? ''),
                'pending'               => (int) ($aff['is_approved'] ?? 1) === 0 ? 1 : 0,
                'link_status'           => $this->mapLinkStatus((string) ($aff['link_status'] ?? 'unchecked')),
                'link_checked_at'       => ($aff['link_checked_at'] ?? null) ?: null,
                'link_redirect_url'     => (string) ($aff['link_redirect_url'] ?? ''),
                'reciprocal_status'     => $this->mapReciprocalStatus((string) ($aff['reciprocal_status'] ?? 'unchecked')),
                'reciprocal_checked_at' => ($aff['reciprocal_checked_at'] ?? null) ?: null,
            ];
            $label = "Affiliate '" . ($url !== '' ? $url : (string) ($aff['subject'] ?? "#{$affId}")) . "'";

            // Placements that land on one Luster listing (two Fanatically listings
            // sharing it) share that listing's row.
            $rowForListing = []; // Luster listing => this affiliate's row there
            foreach ($placements as $placement => $fid) {
                $recorded = $mine[ImportRecordRepo::key((string) $affId, $placement)]['target_id'] ?? null;
                $decision = self::affiliateDecision($recorded, $fid, $key, $listingOf, $byUrl, $held, $rowForListing, $options->conflictStrategy === 'skip');
                if (isset($decision['skip'])) {
                    $skippedItems[] = ['label' => $url, 'reason' => $decision['skip']];
                    continue;
                }
                $rowId   = $decision['row'];
                $claimed = $decision['claimed'];

                $record = $this->importRecord(ImportRecordRepo::AFFILIATE, (string) $affId, $placement);
                if ($decision['as'] === 'unchanged') {
                    // Left as it is (Skip, or this run already wrote it for another
                    // placement). A row claimed for this placement gets its record.
                    $result = $claimed ? $writer->save('lstr_affiliates', $rowId, null, $record) : null;
                    $as     = 'unchanged';
                    // Keep existing fills in a missing picture (B1). A row this run already
                    // wrote for another placement has had its picture.
                    if ($find !== null && !isset($rowForListing[$fid]) && ($result === null || $result['outcome'] === RecordedRowWriter::SAVED)) {
                        $this->pictureForSavedRecord($target, $migrator, $find, $where, 'affiliates', 'lstr_affiliates', 'image', 'id', $rowId, true, $pictureLabel, $pictures);
                    }
                } else {
                    $newImage = $find !== null
                        ? $this->pictureForRow($target, $migrator, $find, $where, 'affiliates', 'lstr_affiliates', 'image', $rowId, $pictureLabel, $pictures)
                        : null;
                    $columns = $rowId !== null
                        // The address too: an affiliate found by its record may have moved since.
                        // Its picture only changes when a new one was copied.
                        ? ['url' => $url] + $values + ($newImage !== null ? ['image' => $newImage] : [])
                        // Fanatically's added_at is Luster's created_at (lstr_affiliates
                        // has no added_at column).
                        : ['fanlisting_id' => $fid === 0 ? null : $fid, 'url' => $url, 'image' => $newImage,
                           'created_at' => (string) (($aff['added_at'] ?? null) ?: date('Y-m-d H:i:s'))] + $values;
                    $result = $writer->save('lstr_affiliates', $rowId, $columns, $record);
                    $as     = $rowId === null ? 'created' : 'updated';
                    if ($newImage !== null && $result['outcome'] !== RecordedRowWriter::SAVED) {
                        $this->dropStoredPicture($target, $newImage, 'lstr_affiliates', 'image', 'affiliates', $result['outcome'] === RecordedRowWriter::NOT_SAVED, $pictures);
                    }
                }

                if ($result === null || $result['outcome'] === RecordedRowWriter::SAVED) {
                    $tally[$as]++;
                    $id                  = $result['id'] ?? (int) $rowId;
                    $held[$id]           = true;
                    $rowForListing[$fid] = $id;
                    if ($rowId === null) {
                        $listingOf[$id] = $fid;
                        if ($key !== '') {
                            $byUrl[$fid . ':' . $key][] = $id;
                        }
                    }
                    continue;
                }
                $failure  = $this->failedSave($label, $result);
                $errors[] = $failure['error'];
                if ($failure['stop']) {
                    // The affiliates after this one aren't reached: their placements
                    // count as not imported, by the same rules as above.
                    $read += $this->affiliateUnits(array_slice($rows, $index + 1), $listingIdMap);
                    break 2;
                }
            }
        }

        $warnings = [];
        if ($malformedCount > 0) {
            $warnings[] = $this->malformedAffiliatesNote($malformedCount, false);
        }

        return [
            self::countedRow('Affiliates', $read, $tally['created'], $tally['updated'], $tally['unchanged'],
                ['warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems]),
            $pictures->row(self::MISSING_PICTURES_ADVICE),
        ];
    }

    /**
     * Where one placement of an affiliate goes (runAffiliates() and the Preview walk):
     * the row its import record points at, while that row is still on this listing;
     * else the row this run already gave the affiliate on this Luster listing (two
     * Fanatically listings sharing it); else the one row at its address there that no
     * other record holds (claimable()). A row this run already wrote for another
     * placement, and any row Luster has under Skip, is left as it is.
     *
     * @param array<int,int>         $listingOf     affiliate row => its listing (0 = collective)
     * @param array<string,list<int>> $byUrl        "listing:address" => affiliate rows
     * @param array<int,true>        $held
     * @param array<int,int>         $rowForListing Luster listing => this affiliate's row there, this run
     * @return array{skip: string}|array{row: ?int, claimed: bool, as: 'created'|'updated'|'unchanged'}
     */
    private static function affiliateDecision(
        ?int $recorded, int $fid, string $key, array $listingOf, array $byUrl, array $held, array $rowForListing, bool $skip
    ): array {
        $rowId   = $recorded !== null && ($listingOf[$recorded] ?? null) === $fid ? $recorded : null;
        $claimed = false;
        if ($rowId === null && isset($rowForListing[$fid])) {
            $rowId   = $rowForListing[$fid];
            $claimed = true;
        } elseif ($rowId === null && $key !== '') {
            [$rowId, $could] = self::claimable($byUrl[$fid . ':' . $key] ?? [], $held);
            if ($could > 1) {
                return ['skip' => "Luster already has {$could} affiliates at this address " . ($fid === 0 ? 'for the collective' : 'on this listing') . ", so it wasn't imported there: it can't tell which one this is."];
            }
            $claimed = $rowId !== null;
        }
        $keep = $rowId !== null && ($skip || isset($rowForListing[$fid]));
        return ['row' => $rowId, 'claimed' => $claimed, 'as' => $keep ? 'unchanged' : ($rowId === null ? 'created' : 'updated')];
    }

    /**
     * Where one affiliate goes: one placement per listing it's on, or 'collective'
     * (R3; 0 in the list is the collective too), and the Fanatically listings it's
     * on that weren't imported.
     *
     * @param list<int>      $decoded      parseAffiliateListingIds()'s ids
     * @param array<int,int> $listingIdMap Fanatically listing id => Luster listing id
     * @return array{0: array<string,int>, 1: list<int>} placement => Luster listing (0 = collective), and the lost listing ids
     */
    private static function affiliatePlacements(string $scope, array $decoded, array $listingIdMap): array
    {
        if ($scope === 'collective') {
            return [['collective' => 0], []];
        }
        $placements = [];
        $lost       = [];
        foreach ($decoded as $lid) {
            if ($lid === 0) {
                $placements['collective'] = 0;
            } elseif (isset($listingIdMap[$lid])) {
                $placements["listing:{$lid}"] = (int) $listingIdMap[$lid];
            } else {
                $lost[] = $lid;
            }
        }
        return [$placements, $lost];
    }

    /**
     * What one affiliate counts as (2C): each placement once, each listing it's on
     * that wasn't imported once, and an affiliate on no listing at all once.
     *
     * @param array<string,int> $placements
     * @param list<int>         $lost
     */
    private static function placementUnits(array $placements, array $lost): int
    {
        return max(1, count($placements) + count($lost));
    }

    /**
     * How many units (placementUnits()) these Fanatically affiliates count as,
     * worked out without writing anything: for the ones a step that stopped never
     * reached. An affiliate whose listing_ids can't be read counts once.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<int,int>            $listingIdMap
     */
    private function affiliateUnits(array $rows, array $listingIdMap): int
    {
        $units = 0;
        foreach ($rows as $aff) {
            [$scope, $decoded] = $this->parseAffiliateListingIds($aff['listing_ids'] ?? null);
            if ($scope === 'malformed') {
                $units++;
                continue;
            }
            [$placements, $lost] = self::affiliatePlacements($scope, $decoded, $listingIdMap);
            $units += self::placementUnits($placements, $lost);
        }
        return $units;
    }

    /**
     * Reads a Fanatically affiliate's listing_ids. Empty, null and [] mean the
     * whole collective (Fanatically's own convention), as does [0]. A JSON list
     * of whole numbers means those listings (0 in the list adds a collective
     * copy). Anything else (broken JSON, a JSON object even if empty, a bare
     * number, text or nested values) is 'malformed': the caller skips and
     * reports it rather than guessing,
     * because guessing "collective" would show a corrupt affiliate site-wide.
     *
     * @return array{0: 'collective'|'listings'|'malformed', 1: list<int>}
     */
    private function parseAffiliateListingIds(mixed $raw): array
    {
        $text = trim((string) ($raw ?? ''));
        if ($text === '' || $text === 'null' || $text === '[]') {
            return ['collective', []];
        }

        // Decoded as objects (not associative arrays), so a JSON object such as
        // {} or {"0":1} stays an object and is rejected: only a real JSON list counts.
        $decoded = json_decode($text);
        if (!is_array($decoded)) {
            return ['malformed', []];
        }

        $ids = [];
        foreach ($decoded as $value) {
            if (is_int($value) && $value >= 0) {
                $ids[] = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $ids[] = (int) $value;
            } else {
                return ['malformed', []];
            }
        }

        if ($ids === [] || $ids === [0]) {
            return ['collective', []];
        }
        return ['listings', array_values(array_unique($ids))];
    }

    private function malformedAffiliatesNote(int $count, bool $forPreview): string
    {
        return $forPreview
            ? "Data dropped — Luster can't read which listings {$count} affiliate(s) are on (listing_ids). They'll be skipped and listed on the results page, so you can add them by hand."
            : "{$count} affiliate(s) were skipped because Luster couldn't read which listings they're on (listing_ids). They're listed below, so you can add them by hand.";
    }

    // -----------------------------------------------------------------------
    // Phase 6 — Codes
    // -----------------------------------------------------------------------

    /**
     * Imports Fanatically's codes, listing and collective.
     *
     * Every code is saved with import_ref = 'fanatically:<key>:<code id>'
     * (FanaticallySourceKey::codeRef()), so a repeat import finds it by that,
     * whatever its file or name is now, and another site's code is never taken
     * for it. A code with no import_ref yet is matched the way it was before
     * (CodeIdentity for listing codes, collectiveCodeMatches() for collective
     * ones), but only among codes no import owns: a code with any import_ref
     * belongs to the import that wrote it. A match is claimed: Skip only writes
     * its import_ref, and Overwrite updates it as well. Nothing found means a new
     * code, so two Fanatically codes with the same file are two codes here too.
     *
     * Skip leaves a code it finds exactly as it is. Overwrite updates its size,
     * donor, approval and measurements, and its image only when a new one was
     * copied; an admin's name for it stays.
     *
     * @param array<int,int> $listingIdMap
     */
    private function runCodes(
        PDO $source, PDO $target,
        ImportOptions $options, string $p,
        array $listingIdMap, ?ImageMigrator $migrator
    ): array {
        $read          = 0; // every Fanatically code this step went through
        $this->droppedWebsites = [];
        $tally         = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors        = [];
        $skippedItems  = [];
        $pictures = new PictureTally();

        // Per-listing code size ID maps: [listing_id][label] → lstr_code_sizes.id
        $codeSizeIdMap  = [];
        $codeDonorIdMap = [];

        // Codes are tracked by import_ref and their full filename (Migration 104). If
        // those can't be checked, or the source or Luster's codes can't be read up
        // front, the step stops rather than falling back to weaker matching that
        // could add copies.
        try {
            $hasColumns = $this->hasCodeRefColumns($target);
        } catch (\Throwable $e) {
            return $this->codesStepStopped(self::CODES_CHECK_FAILED . ' ' . ImportError::detail($e));
        }
        if (!$hasColumns) {
            return $this->codesStepStopped(self::CODES_NEED_MIGRATION);
        }
        try {
            $sourceCodes        = $this->readSourceCodes($source, $p);
            $codesByDestination = $this->codesByDestination($sourceCodes, $listingIdMap);
        } catch (\Throwable $e) {
            return $this->codesStepStopped('Could not read codes: ' . ImportError::detail($e));
        }
        try {
            // This site's codes, by their Fanatically ID.
            $recorded = $this->recordedCodes($target);
            // Collective codes no import owns, matched in PHP byte for byte (the
            // database compares filenames ignoring case). One this import claims
            // leaves the list.
            $storedCollective = $this->unownedCollectiveCodes($target);
        } catch (\Throwable $e) {
            return $this->codesStepStopped(self::CODES_UNREADABLE . ' ' . ImportError::detail($e), count($sourceCodes));
        }

        // How each listing's codes line up with its sizes, worked out when first needed.
        $listingPlans = [];

        // Each listing and size's codes no import owns, read once when first needed.
        // One this import claims leaves the list. Keyed [listing][size identity].
        $knownCodes = [];

        // Collective codes (Fanatically listing 0) whose name comes under more than
        // one size label that isn't WxH can't be told apart once stored. Worked out
        // before anything is written: name => labels, and whether Luster already had one.
        $ambiguousCollective = $this->ambiguousCollectiveCodes($sourceCodes, $storedCollective);

        // Codes are read in pages by ID, up to the highest one planned above, so
        // every code read has its size planned. A deleted code can't shift a page,
        // and one added after the plan waits for the next import.
        $upTo       = $sourceCodes === [] ? null : max(array_column($sourceCodes, 'id'));
        $readFailed = false;
        $lastId     = null; // the last ID the page before read; null on the first page
        $chunk      = [];
        while ($upTo !== null) {
            try {
                $chunk = self::sourcePage($source, "{$p}codes", $lastId, $upTo);
                $read += count($chunk);
            } catch (\Throwable $e) {
                $errors[] = 'Could not read codes: ' . ImportError::detail($e);
                // The codes it didn't get to were read up front: they count as not imported.
                $read       = max($read, count($sourceCodes));
                $readFailed = true;
                break;
            }
            if ($chunk !== []) {
                $lastId = (int) $chunk[array_key_last($chunk)]['id'];
            }

            foreach ($chunk as $code) {
                $srcCodeId    = (int) ($code['id'] ?? 0);
                $srcListingId = (int) ($code['listing_id'] ?? 0);
                $sizeLabel    = trim((string) ($code['size_label'] ?? ''));
                $fileName     = trim((string) ($code['file_name']  ?? ''));

                // Fanatically's "Collective" is listing 0. It becomes a Luster
                // collective code (no listing). Any other listing has to have come
                // over: an unknown listing never turns into a collective code.
                if ($srcListingId === 0) {
                    if ($fileName === '') {
                        continue;
                    }
                    $outcome = $this->importCollectiveCode(
                        $target, $options, $code, $srcCodeId, $recorded[$srcCodeId] ?? null, $sizeLabel, $fileName,
                        $ambiguousCollective, $storedCollective, $migrator, $pictures,
                    );
                    if ($outcome['outcome'] !== 'not_imported') {
                        $tally[$outcome['outcome']]++;
                    } elseif ($outcome['reason'] !== '') {
                        $skippedItems[] = ['label' => PictureLabel::of($fileName), 'reason' => $outcome['reason']];
                    }
                    if ($outcome['error'] !== '') {
                        $errors[] = $outcome['error'];
                    }
                    continue;
                }

                $newListingId = $listingIdMap[$srcListingId] ?? null;
                if ($newListingId === null) {
                    $skippedItems[] = ['label' => PictureLabel::of((string) ($code['file_name'] ?? '?')), 'reason' => 'Listing not imported'];
                    continue;
                }

                if ($fileName === '') {
                    continue;
                }

                $cantImport = $this->codeIdProblem($srcCodeId)
                    ?? CodeIdentity::cantTrack($fileName, true)
                    ?? $this->codeSizeProblem($sizeLabel);
                if ($cantImport !== null) {
                    $skippedItems[] = ['label' => PictureLabel::of($fileName), 'reason' => $cantImport];
                    continue;
                }

                // This site's own code, from an earlier import. Skip leaves it as it is.
                $mine = $recorded[$srcCodeId] ?? null;
                if ($mine !== null && $mine['listing'] === null) {
                    $skippedItems[] = ['label' => PictureLabel::of($fileName), 'reason' => self::CODE_IS_COLLECTIVE_HERE];
                    continue;
                }
                if ($mine !== null && $options->conflictStrategy === 'skip') {
                    $tally['unchanged']++;
                    $this->fillCodePicture($target, $migrator, $options, $mine['id'], $fileName, $srcListingId, $sizeLabel, $srcCodeId, $pictures);
                    continue;
                }

                // The same filename under a different size is a different code. A failed
                // read here costs this code and nothing else, and it never counts as
                // "not found", which would add a copy.
                try {
                    $listingPlans[$newListingId] ??= $this->planListingCodes($target, $newListingId, $codesByDestination[$newListingId] ?? []);
                    $sizeKey = $listingPlans[$newListingId]['sizes'][$sizeLabel]
                        ?? throw new ImportFailure('This code was added to Fanatically during the import.');
                    $sizeId = $this->upsertCodeSize($target, $newListingId, $sizeLabel, $codeSizeIdMap);
                    if ($mine === null) {
                        $knownCodes[$newListingId][$sizeKey] ??= $this->codesForSize($target, $newListingId, $sizeId);
                    }
                } catch (\Throwable $e) {
                    $errors[] = "Code '" . PictureLabel::of($fileName) . "': " . ImportError::detail($e);
                    continue;
                }

                // Not this site's yet: one no import owns can be claimed, by its file.
                if ($mine === null) {
                    $decision = CodeIdentity::decide(
                        $fileName,
                        true,
                        isset($listingPlans[$newListingId]['colliding'][$sizeKey][$fileName]),
                        $knownCodes[$newListingId][$sizeKey],
                    );
                    if ($decision['action'] === CodeIdentity::SKIP) {
                        $skippedItems[] = ['label' => PictureLabel::of($fileName), 'reason' => (string) $decision['reason']];
                        continue;
                    }
                    $existingCodeId = $decision['id'];
                } else {
                    $existingCodeId = $mine['id'];
                }
                $claim = $mine === null && $existingCodeId !== null;
                $ref   = $this->codeRef($srcCodeId);

                if ($claim && $options->conflictStrategy === 'skip') {
                    // Skip leaves the code as it is, and only remembers which one it is.
                    try {
                        $this->updateCode($target, $existingCodeId, [], $ref);
                    } catch (\Throwable $e) {
                        $errors[] = "Code '" . PictureLabel::of($fileName) . "': " . ImportError::detail($e);
                        continue;
                    }
                    $knownCodes[$newListingId][$sizeKey] = self::withoutCode($knownCodes[$newListingId][$sizeKey], $existingCodeId);
                    $tally['unchanged']++;
                    $this->fillCodePicture($target, $migrator, $options, $existingCodeId, $fileName, $srcListingId, $sizeLabel, $srcCodeId, $pictures);
                    continue;
                }

                // Upsert donor
                $donorName  = trim((string) ($code['donor_name']  ?? ''));
                $donorUrl   = $this->keptWebsite(trim((string) ($code['donor_url'] ?? '')));
                $donorEmail = trim((string) ($code['donor_email'] ?? ''));
                $donorId    = null;
                if ($donorName !== '') {
                    $donorId = $this->upsertCodeDonor($target, $newListingId, $donorName, $donorUrl, $donorEmail, $codeDonorIdMap);
                }

                // Its picture (B1). A new code whose picture can't be copied gets no file
                // name (C5): Fanatically's would name a file Luster doesn't have.
                $copiedFile = null;
                if ($migrator !== null) {
                    $where      = FanaticallyImagePlaces::code($fileName, $srcListingId, $sizeLabel);
                    $copiedFile = $this->pictureForRow($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                        'codes', 'lstr_codes', 'filename', $existingCodeId, self::codeLabel($fileName, $srcCodeId, $sizeLabel, false), $pictures);
                }
                $newImageFile = $copiedFile ?? '';

                $codeStatus = (int) ($code['is_approved'] ?? 1) === 1 ? 'approved' : 'pending';
                [$codeW, $codeH] = $this->parseSize($sizeLabel);

                try {
                    if ($existingCodeId !== null) {
                        // overwrite: update the existing row. Its image file only changes
                        // when a new one was actually copied; otherwise a working, already
                        // migrated file would be swapped for the bare source name. Its
                        // file is the one Fanatically has now, and a code of this site's
                        // that's in another Luster listing goes where Fanatically says.
                        $update = [
                            'size_id' => $sizeId, 'donor_id' => $donorId,
                            'status'  => $codeStatus, 'width' => $codeW, 'height' => $codeH,
                            'import_source_file' => $fileName,
                        ];
                        if ($copiedFile !== null) {
                            $update['filename'] = $copiedFile;
                        }
                        if ($mine !== null && $mine['listing'] !== $newListingId) {
                            $update['fanlisting_id'] = $newListingId;
                        }
                        $this->updateCode($target, $existingCodeId, $update, $claim ? $ref : null);
                        if ($claim) {
                            $knownCodes[$newListingId][$sizeKey] = self::withoutCode($knownCodes[$newListingId][$sizeKey], $existingCodeId);
                        }
                    } else {
                        // A new code is this site's from the start, so no other code
                        // in this import can claim it.
                        $fields = [
                            'fanlisting_id' => $newListingId, 'size_id' => $sizeId, 'donor_id' => $donorId,
                            'name'          => CodeIdentity::cappedName($fileName), 'filename' => $newImageFile,
                            'status'        => $codeStatus, 'width' => $codeW, 'height' => $codeH,
                            'import_ref'    => $ref, 'import_source_file' => $fileName,
                        ];
                        $cols = implode(', ', array_keys($fields));
                        $vals = implode(', ', array_map(static fn(string $col): string => ':' . $col, array_keys($fields)));
                        $target->prepare("INSERT INTO lstr_codes ({$cols}) VALUES ({$vals})")->execute($fields);
                    }
                    $tally[$existingCodeId !== null ? 'updated' : 'created']++;
                } catch (\Throwable $e) {
                    $errors[] = "Code '" . PictureLabel::of($fileName) . "': " . ImportError::detail($e);
                    if ($copiedFile !== null) {
                        // One statement, so a failure changed nothing.
                        $this->dropStoredPicture($target, $copiedFile, 'lstr_codes', 'filename', 'codes', true, $pictures);
                    }
                }
            }

            if (count($chunk) < self::CHUNK) {
                break;
            }
        }

        $warnings = array_values(array_filter([WebLink::notKept(count($this->droppedWebsites), 'donor website', 'donor websites')]));
        if (!$readFailed) {
            $added = self::addedSinceNote(self::rowsAbove($source, "{$p}codes", $upTo), 'code');
            if ($added !== null) {
                $warnings[] = $added;
            }
        }

        return [
            self::countedRow('Codes', $read, $tally['created'], $tally['updated'], $tally['unchanged'],
                ['warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems]),
            $pictures->row(self::MISSING_PICTURES_ADVICE),
        ];
    }

    /**
     * runCodes()'s result when the step can't start, with nothing written. The
     * codes it had read already ($read) count as not imported.
     */
    private function codesStepStopped(string $error, int $read = 0): array
    {
        return [
            self::countedRow('Codes', $read, 0, 0, 0, ['warnings' => [], 'errors' => [$error], 'skipped_items' => []]),
            ['copied' => 0, 'skipped' => 0, 'errors' => []],
        ];
    }

    /**
     * The preview's Codes row. Collective and listing codes are each counted with the
     * same rules the import applies.
     *
     * @param array<int,array<string,mixed>> $fieldPlans From readCustomFieldPlans().
     * @return array<string,mixed>
     */
    private function previewCodes(PDO $source, PDO $target, string $p, ImportOptions $options, array $fieldPlans): array
    {
        $codesRow = $this->previewTable($source, "{$p}codes", 'Codes', [
            'Fanatically stores codes in a flat table. Size labels and donor fields will be normalized into lstr_code_sizes and lstr_code_donors.',
        ]);
        if (!empty($codesRow['unread'])) {
            // Nothing below has a number to take from.
            return $codesRow;
        }

        // A failed check isn't a missing column, so it doesn't get that advice.
        try {
            $hasColumns = $this->hasCodeRefColumns($target);
        } catch (\Throwable) {
            $codesRow['warnings'][] = self::CODES_CHECK_FAILED . ' These numbers may be off, and the import will stop at this step.';
            return $codesRow;
        }
        if (!$hasColumns) {
            $codesRow['warnings'][] = 'Needs decision — ' . self::CODES_NEED_MIGRATION;
            $codesRow['skip']  += $codesRow['import'];
            $codesRow['import'] = 0;
            return $codesRow;
        }
        try {
            $recorded         = $this->recordedCodes($target);
            $storedCollective = $this->unownedCollectiveCodes($target);
        } catch (\Throwable) {
            $codesRow['warnings'][] = "Couldn't read the codes Luster already has, so these numbers may be off, and the import will stop at this step.";
            return $codesRow;
        }

        // Collective codes: each decided the way the import decides it, in the same
        // order, from the same list the import plans from (readSourceCodes()).
        $collectiveCodes = 0;
        $collectiveSkips = 0;
        $unsortable      = [];
        try {
            $sourceCodes = $this->readSourceCodes($source, $p);
            $ambiguous   = $this->ambiguousCollectiveCodes($sourceCodes, $storedCollective);
            foreach ($sourceCodes as $code) {
                if ($code['listing'] !== 0) {
                    continue;
                }
                $collectiveCodes++;
                $fileName = $code['file'];
                if ($fileName === '') {
                    $collectiveSkips++;
                    continue;
                }
                $codeId   = $code['id'];
                $mine     = $recorded[$codeId] ?? null;
                $decision = $this->collectiveCodeDecision($codeId, $mine, $fileName, $code['label'], $ambiguous, $storedCollective);
                if ($decision['reason'] !== null) {
                    $collectiveSkips++;
                    if ($decision['unsortable']) {
                        $unsortable[$fileName] = true;
                    }
                    continue;
                }
                if ($decision['id'] !== null && $mine === null) {
                    $storedCollective = self::withoutCode($storedCollective, $decision['id']);
                }
                if ($decision['id'] !== null && $options->conflictStrategy === 'skip') {
                    $collectiveSkips++;
                }
            }
        } catch (\Throwable) {
            // How many of the codes are collective, and what happens to them, is unknown.
            return self::unreadRow($codesRow, "read your codes to work out which collective ones (listing_id 0) it would import");
        }

        if ($collectiveCodes > 0) {
            $codesRow['warnings'][] = "{$collectiveCodes} collective code(s) (Fanatically's \"Collective\") will be imported as collective codes, "
                . 'with any donor credited on the code itself.';
        }
        if (!$options->importListings) {
            // Without Listings only collective codes have somewhere to go.
            $codesRow['skip']   = $codesRow['found'] - $collectiveCodes;
            $codesRow['import'] = $collectiveCodes;
        } else {
            try {
                $listingCodes = $this->previewListingCodes($source, $target, $p, $options, $fieldPlans, $recorded);
                $codesRow['import'] -= $listingCodes['skipped'];
                $codesRow['skip']   += $listingCodes['skipped'];
                array_push($codesRow['warnings'], ...$listingCodes['warnings']);
            } catch (\Throwable) {
                $codesRow['warnings'][] = "Couldn't read the codes to compare them with Luster's, so these numbers may be off.";
            }
        }
        $codesRow['import'] -= $collectiveSkips;
        $codesRow['skip']   += $collectiveSkips;

        foreach (array_keys($unsortable) as $name) {
            $name = (string) $name;
            $codesRow['warnings'][] = "Needs decision — collective code \"{$name}\" comes in sizes Luster can't read as width x height ("
                . implode(', ', $ambiguous[$name]['labels']) . ') and is already in Luster, so those copies will be skipped. Update them on the collective codes page.';
        }

        return $codesRow;
    }

    /**
     * How many listing codes the import will skip, walking them the same way runCodes()
     * does but writing nothing. Listings and sizes that don't exist yet have no stored
     * codes. A code an earlier code in this import would claim leaves the list as it
     * goes, so a repeated file counts the way the import counts it.
     *
     * @param array<int,array<string,mixed>>          $plans    From readCustomFieldPlans().
     * @param array<int,array{id: int, listing: ?int}> $recorded From recordedCodes().
     * @return array{skipped: int, warnings: list<string>}
     * @throws \Throwable If the source or Luster's codes can't be read.
     */
    private function previewListingCodes(PDO $source, PDO $target, string $p, ImportOptions $options, array $plans, array $recorded): array
    {
        $destinations = [];
        foreach ($plans as $srcId => $plan) {
            $destinations[(int) $srcId] = (int) ($plan['destination'] ?? 0);
        }

        $sourceCodes   = $this->readSourceCodes($source, $p);
        $byDestination = $this->codesByDestination($sourceCodes, $destinations);

        $plans    = [];
        $known    = [];
        $skipped  = 0;
        $orphans  = 0;
        $warnings = [];
        foreach ($sourceCodes as $code) {
            if ($code['listing'] === 0) {
                continue;
            }
            $destination = $destinations[$code['listing']] ?? null;
            if ($destination === null) {
                $orphans++;
                continue;
            }
            $file = $code['file'];
            if ($file === '') {
                $skipped++;
                continue;
            }

            $cantImport = $this->codeIdProblem($code['id'])
                ?? CodeIdentity::cantTrack($file, true)
                ?? $this->codeSizeProblem($code['label']);
            if ($cantImport !== null) {
                $skipped++;
                $warnings[] = 'Code "' . PictureLabel::of($file) . "\" will be skipped. {$cantImport}";
                continue;
            }

            $mine = $recorded[$code['id']] ?? null;
            if ($mine !== null && $mine['listing'] === null) {
                $skipped++;
                $warnings[] = 'Code "' . PictureLabel::of($file) . '" will be skipped. ' . self::CODE_IS_COLLECTIVE_HERE;
                continue;
            }
            if ($mine !== null) {
                if ($options->conflictStrategy === 'skip') {
                    $skipped++;
                }
                continue;
            }

            $plans[$destination] ??= $this->planListingCodes($target, $destination, $byDestination[$destination] ?? []);
            $sizeKey = $plans[$destination]['sizes'][$code['label']];
            $known[$destination][$sizeKey] ??= $this->storedCodesForPreview($target, $destination, $sizeKey);

            $decision = CodeIdentity::decide($file, true, isset($plans[$destination]['colliding'][$sizeKey][$file]), $known[$destination][$sizeKey]);
            if ($decision['action'] === CodeIdentity::SKIP) {
                $skipped++;
                $warnings[] = 'Code "' . PictureLabel::of($file) . "\" will be skipped. {$decision['reason']}";
            } elseif ($decision['action'] === CodeIdentity::EXISTING) {
                $known[$destination][$sizeKey] = self::withoutCode($known[$destination][$sizeKey], (int) $decision['id']);
                if ($options->conflictStrategy === 'skip') {
                    $skipped++;
                }
            }
        }

        if ($orphans > 0) {
            $skipped += $orphans;
            $warnings[] = "{$orphans} code(s) belong to a listing that isn't being imported, so they'll be skipped.";
        }

        return ['skipped' => $skipped, 'warnings' => $warnings];
    }

    /**
     * The codes no import owns for a listing and size identity, without creating
     * anything. A destination below 0 is a listing this import will create, and a size
     * that doesn't exist yet has no codes.
     *
     * @return list<array{id: int, name: ?string, src: ?string}>
     * @throws \Throwable If they can't be read.
     */
    private function storedCodesForPreview(PDO $target, int $destination, string $sizeKey): array
    {
        if ($destination <= 0) {
            return [];
        }
        if ($sizeKey === self::CODE_NO_SIZE) {
            return $this->codesForSize($target, $destination, null);
        }
        if (str_starts_with($sizeKey, self::CODE_STORED_SIZE)) {
            return $this->codesForSize($target, $destination, (int) substr($sizeKey, strlen(self::CODE_STORED_SIZE)));
        }

        return [];
    }

    /**
     * Every code in the source, read up front so a preview and a run see the same list.
     *
     * @return list<array{id: int, listing: int, label: string, file: string}>
     * @throws \Throwable If it can't be read.
     */
    private function readSourceCodes(PDO $source, string $p): array
    {
        $st = $source->query("SELECT id, listing_id, file_name, size_label FROM `{$p}codes` ORDER BY id");
        if ($st === false) {
            throw new ImportFailure("Couldn't read {$p}codes.");
        }

        $codes = [];
        foreach ($st->fetchAll() as $row) {
            $codes[] = [
                'id'      => (int) ($row['id'] ?? 0),
                'listing' => (int) ($row['listing_id'] ?? 0),
                'label'   => trim((string) ($row['size_label'] ?? '')),
                'file'    => trim((string) ($row['file_name'] ?? '')),
            ];
        }

        return $codes;
    }

    /**
     * The source's listing codes, grouped by the Luster listing they go into. Source
     * listings that share a Luster listing go together, because their codes end up together.
     *
     * @param list<array{id: int, listing: int, label: string, file: string}> $sourceCodes
     * @param array<int,int>                                         $destinations Source listing id => Luster listing id.
     * @return array<int, list<array{id: int, listing: int, label: string, file: string}>>
     */
    private function codesByDestination(array $sourceCodes, array $destinations): array
    {
        $grouped = [];
        foreach ($sourceCodes as $code) {
            $destination = $destinations[$code['listing']] ?? null;
            if ($code['listing'] !== 0 && $destination !== null) {
                $grouped[$destination][] = $code;
            }
        }

        return $grouped;
    }

    /**
     * How one Luster listing's incoming codes line up with its sizes, for the run and the
     * preview alike. Different labels can mean the same stored size: "Small" by its name
     * and "88x31" by its measurements can both be one row. So everything about a code's
     * size goes by which size it really is, never by the label it arrived with.
     *
     * @param list<array{id: int, listing: int, label: string, file: string}> $codes
     * @return array{sizes: array<string, string>, colliding: array<string, array<string, true>>}
     *         sizes is label => size identity, and colliding is [size identity][file] => true.
     * @throws \Throwable If the listing's sizes can't be read.
     */
    private function planListingCodes(PDO $target, int $destination, array $codes): array
    {
        $stored = $destination > 0 ? $this->codeSizesOf($target, $destination) : [];

        $sizes = [];
        $files = [];
        foreach ($codes as $code) {
            $sizes[$code['label']] ??= $this->codeSizeIdentity($stored, $code['label']);
            if ($code['file'] !== '') {
                $files[$sizes[$code['label']]][] = $code['file'];
            }
        }

        $colliding = [];
        foreach ($files as $sizeKey => $names) {
            $colliding[$sizeKey] = CodeIdentity::colliding($names);
        }

        return ['sizes' => $sizes, 'colliding' => $colliding];
    }

    /**
     * Which size a label really is: no size for a blank, the stored row if it has one, or
     * the size this import will add. Adding one can't change the answer for another label,
     * because a new row is only ever found again by the same measurements or exact label.
     *
     * @param list<array{id: int, label: string, width: ?int, height: ?int}> $stored
     */
    private function codeSizeIdentity(array $stored, string $label): string
    {
        if ($label === '') {
            return self::CODE_NO_SIZE;
        }

        $id = $this->resolveCodeSize($stored, $label);

        return $id !== null ? self::CODE_STORED_SIZE . $id : self::CODE_NEW_SIZE . $this->newCodeSizeKey($label);
    }

    /** What a size that doesn't exist yet goes by. WxH labels are one size whatever their capitals. */
    private function newCodeSizeKey(string $label): string
    {
        [$w, $h] = $this->parseSize($label);

        return $w > 0 || $h > 0 ? "{$w}x{$h}" : 'label:' . $label;
    }

    /**
     * Why a size label can't be stored as it is, or null if it can. A value that doesn't
     * fit is cut short on a server that isn't strict, so it would never match again and
     * every repeat import would add a new size and a copy of the code.
     */
    private function codeSizeProblem(string $label): ?string
    {
        if (mb_strlen($label) > self::CODE_SIZE_LABEL_LIMIT) {
            return "Its size label is longer than 100 characters, so Luster can't keep track of it between imports.";
        }
        [$w, $h] = $this->parseSize($label);
        if ($w > self::CODE_DIMENSION_LIMIT || $h > self::CODE_DIMENSION_LIMIT) {
            return "Its size is too big for Luster to store, so it can't keep track of it between imports.";
        }

        return null;
    }

    /**
     * The codes no import owns (no import_ref) for a listing and size, the ones a code
     * this site hasn't imported yet can claim. A null size means codes with no size.
     *
     * @return list<array{id: int, name: ?string, src: ?string}>
     * @throws \Throwable If they can't be read.
     */
    private function codesForSize(PDO $target, int $listingId, ?int $sizeId): array
    {
        $size   = $sizeId !== null ? 'size_id = :sid' : 'size_id IS NULL';
        $params = ['fid' => $listingId] + ($sizeId !== null ? ['sid' => $sizeId] : []);

        $st = $target->prepare(
            "SELECT id, name, import_source_file FROM lstr_codes
              WHERE fanlisting_id = :fid AND {$size} AND import_ref IS NULL ORDER BY id"
        );
        $st->execute($params);

        $rows = [];
        foreach ($st->fetchAll() as $row) {
            $rows[] = [
                'id'   => (int) $row['id'],
                'name' => $row['name'] !== null ? (string) $row['name'] : null,
                'src'  => isset($row['import_source_file']) ? (string) $row['import_source_file'] : null,
            ];
        }

        return $rows;
    }

    /**
     * Collective code names that come under more than one size label that isn't
     * WxH (e.g. "small" and "big"). Collective codes have no size row, only a
     * width and height, so two such copies look identical once stored. Copies
     * this site imported are found by their import_ref, so this only matters for
     * copies with none: when Luster already has an unreadable-size copy no import
     * owns ('existing'), it can't tell which is which, so those copies are
     * skipped; otherwise each is added. A copy of the same name under a readable
     * size (e.g. 88x31) isn't affected. 'existing' is worked out once, from
     * $stored (codes no import owns), before this import writes anything.
     *
     * Worked out from the codes readSourceCodes() read, the same list the run
     * plans everything else from, never from a read of its own.
     *
     * @param list<array{id: int, listing: int, label: string, file: string}> $sourceCodes From readSourceCodes()
     * @param list<array{id: int, name: string, src: ?string, w: int, h: int}> $stored
     * @return array<string, array{labels: list<string>, existing: bool}>
     */
    private function ambiguousCollectiveCodes(array $sourceCodes, array $stored): array
    {
        $labelsByName = [];
        foreach ($sourceCodes as $code) {
            if ($code['listing'] !== 0 || $this->parseSize($code['label']) !== [0, 0]) {
                continue;
            }
            $labelsByName[$code['file']][$code['label']] = true;
        }

        $ambiguous = [];
        foreach ($labelsByName as $name => $labels) {
            $name = (string) $name;
            if ($name === '' || count($labels) < 2) {
                continue;
            }
            $ambiguous[$name] = [
                'labels'   => array_map('strval', array_keys($labels)),
                'existing' => $this->collectiveCodeMatches($stored, $name, 0, 0) !== [],
            ];
        }
        return $ambiguous;
    }

    /**
     * Luster's collective codes (no listing, no size row) that no import owns (no
     * import_ref), the ones a collective code this site hasn't imported yet can
     * claim, for matching in PHP. The database compares filenames ignoring case,
     * so it can't be asked which one is "code.png". Read strictly: a failed read
     * taken as "none" would add copies.
     *
     * @return list<array{id: int, name: string, src: ?string, w: int, h: int}>
     * @throws \Throwable If they can't be read.
     */
    private function unownedCollectiveCodes(PDO $target): array
    {
        $st = $target->query(
            'SELECT id, name, import_source_file, width, height FROM lstr_codes
              WHERE fanlisting_id IS NULL AND size_id IS NULL AND import_ref IS NULL ORDER BY id'
        );
        if ($st === false) {
            throw new ImportFailure("Couldn't read Luster's collective codes.");
        }

        $stored = [];
        foreach ($st->fetchAll() as $row) {
            $stored[] = [
                'id'   => (int) $row['id'],
                'name' => (string) ($row['name'] ?? ''),
                'src'  => $row['import_source_file'] !== null ? (string) $row['import_source_file'] : null,
                'w'    => (int) $row['width'],
                'h'    => (int) $row['height'],
            ];
        }
        return $stored;
    }

    /**
     * The stored collective codes a Fanatically collective code matches, by id:
     * those imported from exactly this filename at this width and height, or, only
     * when there are none, codes added in Luster (no import_source_file) with
     * exactly this name and size. Filenames are compared byte for byte. $stored
     * only has codes no import owns.
     *
     * @param list<array{id: int, name: string, src: ?string, w: int, h: int}> $stored
     * @return list<int>
     */
    private function collectiveCodeMatches(array $stored, string $fileName, int $w, int $h): array
    {
        $imported = [];
        $manual   = [];
        foreach ($stored as $code) {
            if ($code['w'] !== $w || $code['h'] !== $h) {
                continue;
            }
            if ($code['src'] !== null) {
                if ($code['src'] === $fileName) {
                    $imported[] = $code['id'];
                }
            } elseif ($code['name'] === $fileName) {
                $manual[] = $code['id'];
            }
        }
        return $imported !== [] ? $imported : $manual;
    }

    /**
     * Which stored collective code a Fanatically collective code is, or why it's
     * skipped. The preview and the import both use this, so they agree.
     *
     *  - Its own code, by import_ref, unless that's a listing's code in Luster now.
     *  - Otherwise one it can claim among codes no import owns (collectiveCodeMatches()),
     *    when there's exactly one.
     *  - Otherwise none, so it's added, except a copy under a size Luster can't read
     *    whose name Luster already has a copy of under such a size ('unsortable').
     *
     * @param array{id: int, listing: ?int}|null                                $mine      Its code with this import_ref.
     * @param array<string, array{labels: list<string>, existing: bool}>         $ambiguous
     * @param list<array{id: int, name: string, src: ?string, w: int, h: int}> $stored    Codes no import owns.
     * @return array{id: ?int, reason: ?string, unsortable: bool} id is the code it is, when not skipped.
     */
    private function collectiveCodeDecision(
        int $codeId, ?array $mine, string $fileName, string $sizeLabel, array $ambiguous, array $stored
    ): array {
        $skip = static fn(string $reason, bool $unsortable = false): array => ['id' => null, 'reason' => $reason, 'unsortable' => $unsortable];

        $idProblem = $this->codeIdProblem($codeId);
        if ($idProblem !== null) {
            return $skip($idProblem);
        }
        if (strlen($fileName) > 255) {
            return $skip("Its filename is longer than 255 characters, so Luster can't keep track of it between imports.");
        }
        if ($mine !== null) {
            return $mine['listing'] === null
                ? ['id' => $mine['id'], 'reason' => null, 'unsortable' => false]
                : $skip(self::CODE_IS_IN_A_LISTING_HERE);
        }

        [$w, $h] = $this->parseSize($sizeLabel);
        if ($w === 0 && $h === 0 && isset($ambiguous[$fileName])) {
            // Copies under unreadable sizes can't be matched, so each one is added,
            // unless Luster has one already and can't tell which copy it is.
            return $ambiguous[$fileName]['existing']
                ? $skip(
                    "This collective code comes in sizes Luster can't read as width x height ("
                        . implode(', ', array_map(static fn(string $l): string => $l === '' ? '(none)' : $l, $ambiguous[$fileName]['labels']))
                        . "), so it can't tell which copy already in Luster is which. Add or update it on the collective codes page.",
                    true,
                )
                : ['id' => null, 'reason' => null, 'unsortable' => false];
        }

        // Anything else is looked up, and has to find at most one copy.
        $copies = $this->collectiveCodeMatches($stored, $fileName, $w, $h);
        if (count($copies) > 1) {
            return $skip('Luster already has ' . count($copies) . " copies of this collective code that can't be told apart, "
                . 'so it was left alone. Update it on the collective codes page.');
        }
        return ['id' => $copies[0] ?? null, 'reason' => null, 'unsortable' => false];
    }

    /**
     * Imports one Fanatically collective code (listing 0) as a Luster collective
     * code, the same way the Listing Admin import does: no listing, no size or
     * donor row, the real width/height on the code, and the donor credited on
     * the code itself (submitter_*), which is what the collective codes pages
     * read. The image is looked up under Fanatically's own listing-0 folder.
     *
     * It's saved with its import_ref and its full filename (import_source_file;
     * the name column only holds 150 characters), and found again by its
     * import_ref. What it is is decided by collectiveCodeDecision(). A code it
     * claims leaves $stored, because this import owns it from then on: Skip only
     * writes its import_ref, and Overwrite updates it too. Overwrite keeps the
     * code's current image file unless a new one was copied.
     *
     * @param array<string,mixed>                                                $code
     * @param array{id: int, listing: ?int}|null                                $mine      Its code with this import_ref.
     * @param array<string, array{labels: list<string>, existing: bool}>         $ambiguous
     * @param list<array{id: int, name: string, src: ?string, w: int, h: int}> $stored    Codes no import owns.
     * @return array{outcome: 'created'|'updated'|'unchanged'|'not_imported', reason: string, error: string}
     */
    private function importCollectiveCode(
        PDO $target, ImportOptions $options, array $code, int $codeId, ?array $mine, string $sizeLabel, string $fileName,
        array $ambiguous, array &$stored, ?ImageMigrator $migrator, PictureTally $pictures
    ): array {
        $decision = $this->collectiveCodeDecision($codeId, $mine, $fileName, $sizeLabel, $ambiguous, $stored);
        if ($decision['reason'] !== null) {
            return ['outcome' => 'not_imported', 'reason' => $decision['reason'], 'error' => ''];
        }

        $existingCodeId = $decision['id'];
        $claimRef       = $existingCodeId !== null && $mine === null ? $this->codeRef($codeId) : null;

        if ($existingCodeId !== null && $options->conflictStrategy === 'skip') {
            // Skip leaves the code as it is, and only remembers which one it is.
            if ($claimRef !== null) {
                try {
                    $this->updateCode($target, $existingCodeId, [], $claimRef);
                } catch (\Throwable $e) {
                    return ['outcome' => 'not_imported', 'reason' => '', 'error' => "Collective code '" . PictureLabel::of($fileName) . "': " . ImportError::detail($e)];
                }
                $stored = self::withoutCode($stored, $existingCodeId);
            }
            $this->fillCodePicture($target, $migrator, $options, $existingCodeId, $fileName, 0, $sizeLabel, $codeId, $pictures);
            return ['outcome' => 'unchanged', 'reason' => '', 'error' => ''];
        }

        // Fanatically keeps collective images under its listing-0 folder (B1, as a
        // listing's code).
        $copiedFile = null;
        if ($migrator !== null) {
            $where      = FanaticallyImagePlaces::code($fileName, 0, $sizeLabel);
            $copiedFile = $this->pictureForRow($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                'codes', 'lstr_codes', 'filename', $existingCodeId, self::codeLabel($fileName, $codeId, $sizeLabel, true), $pictures);
        }

        [$w, $h]    = $this->parseSize($sizeLabel);
        $donorName  = trim((string) ($code['donor_name']  ?? ''));
        $donorUrl   = $this->keptWebsite(trim((string) ($code['donor_url'] ?? '')));
        $donorEmail = trim((string) ($code['donor_email'] ?? ''));
        $fields = [
            'status'             => (int) ($code['is_approved'] ?? 1) === 1 ? 'approved' : 'pending',
            'width'              => $w,
            'height'             => $h,
            'submitter_name'     => $donorName !== '' ? mb_substr($donorName, 0, 150) : null,
            'submitter_email'    => $donorName !== '' && $donorEmail !== '' ? mb_substr($donorEmail, 0, 255) : null,
            'submitter_url'      => $donorName !== '' && $donorUrl !== '' ? mb_substr($donorUrl, 0, 255) : null,
            'import_source_file' => $fileName,
        ];

        try {
            if ($existingCodeId !== null) {
                // Only a successfully copied image replaces the one already there.
                if ($copiedFile !== null) {
                    $fields['filename'] = $copiedFile;
                }
                $this->updateCode($target, $existingCodeId, $fields, $claimRef);
                if ($claimRef !== null) {
                    $stored = self::withoutCode($stored, $existingCodeId);
                }
            } else {
                // A new code is this site's from the start, so no other code in this
                // import can claim it.
                $fields = [
                    'fanlisting_id' => null, 'size_id' => null, 'donor_id' => null,
                    'name'          => mb_substr($fileName, 0, 150),
                    'filename'      => $copiedFile ?? '',
                    'import_ref'    => $this->codeRef($codeId),
                ] + $fields;
                $cols = implode(', ', array_keys($fields));
                $vals = implode(', ', array_map(static fn(string $col): string => ':' . $col, array_keys($fields)));
                $target->prepare("INSERT INTO lstr_codes ({$cols}) VALUES ({$vals})")->execute($fields);
            }
        } catch (\Throwable $e) {
            if ($copiedFile !== null) {
                $this->dropStoredPicture($target, $copiedFile, 'lstr_codes', 'filename', 'codes', true, $pictures);
            }
            return ['outcome' => 'not_imported', 'reason' => '', 'error' => "Collective code '" . PictureLabel::of($fileName) . "': " . ImportError::detail($e)];
        }

        return ['outcome' => $existingCodeId !== null ? 'updated' : 'created', 'reason' => '', 'error' => ''];
    }

    /**
     * Whether lstr_codes has Migration 104's import_ref and import_source_file,
     * which every code is saved with.
     *
     * @throws \Throwable If it can't be checked, which isn't the same as them missing.
     */
    private function hasCodeRefColumns(PDO $target): bool
    {
        return $this->tableHasColumn($target, 'lstr_codes', 'import_ref', true)
            && $this->tableHasColumn($target, 'lstr_codes', 'import_source_file', true);
    }

    /**
     * This site's codes in Luster, by their Fanatically code ID: the codes whose
     * import_ref this site's imports wrote. Read strictly, because a code that
     * wasn't found would be added again.
     *
     * @return array<int, array{id: int, listing: ?int}> listing is null for a collective code.
     * @throws \Throwable If they can't be read.
     */
    private function recordedCodes(PDO $target): array
    {
        $prefix = FanaticallySourceKey::codeRefPrefix($this->knownSourceKey());
        $st     = $target->prepare('SELECT id, fanlisting_id, import_ref FROM lstr_codes WHERE import_ref LIKE :pattern');
        $st->execute(['pattern' => $prefix . '%']);

        $codes = [];
        foreach ($st->fetchAll() as $row) {
            // LIKE ignores case in MySQL, so the start is checked again here, and the
            // rest has to be a code ID.
            $ref    = (string) $row['import_ref'];
            $codeId = substr($ref, strlen($prefix));
            if (!str_starts_with($ref, $prefix) || preg_match('/^[1-9][0-9]*$/', $codeId) !== 1) {
                continue;
            }
            $codes[(int) $codeId] = [
                'id'      => (int) $row['id'],
                'listing' => $row['fanlisting_id'] !== null ? (int) $row['fanlisting_id'] : null,
            ];
        }

        return $codes;
    }

    /** One of this site's codes' lstr_codes.import_ref. */
    private function codeRef(int $codeId): string
    {
        return FanaticallySourceKey::codeRef($this->knownSourceKey(), $codeId);
    }

    /** Why a code can't be tracked by its Fanatically ID, or null when it can. */
    private function codeIdProblem(int $codeId): ?string
    {
        return $codeId > 0 ? null : self::CODE_HAS_NO_ID;
    }

    /**
     * Writes a code's new values. A claim also writes its import_ref, but only
     * while no import owns the code yet, so a code something else took in the
     * meantime is left alone.
     *
     * @param array<string,mixed> $columns Column => value, column names from this class only.
     *                                     A filename is a file this run just stored.
     * @throws \RuntimeException When the code to claim is gone or owned by now, or
     *                           the code to update is gone.
     * @throws \Throwable        When the write, or the check that the code is still
     *                           there, fails.
     */
    private function updateCode(PDO $target, int $id, array $columns, ?string $claimRef): void
    {
        if ($claimRef !== null) {
            $columns['import_ref'] = $claimRef;
        }
        $set   = implode(', ', array_map(static fn(string $col): string => "{$col} = :{$col}", array_keys($columns)));
        $where = $claimRef !== null ? 'id = :id AND import_ref IS NULL' : 'id = :id';

        $st = $target->prepare("UPDATE lstr_codes SET {$set} WHERE {$where}");
        $st->execute($columns + ['id' => $id]);
        // A claim always changes import_ref, and a new file's name is new and random,
        // so in either case the row counts as changed whenever it matched. (Other
        // values can match without changing, which MySQL counts as no row.)
        if ($st->rowCount() === 1) {
            return;
        }
        if ($claimRef !== null) {
            throw new ImportFailure(self::CODE_CLAIM_LOST);
        }
        // With a new file, no row means the code is gone, and the caller removes the
        // file (dropStoredPicture()). Without one, a code whose values were all the
        // same also counts as no row, so a check tells the two apart.
        if (array_key_exists('filename', $columns) || !$this->codeStillThere($target, $id)) {
            throw new ImportFailure(self::CODE_GONE);
        }
    }

    /**
     * Whether a code is in lstr_codes.
     *
     * @throws \Throwable If it can't be checked, which isn't the same as it being gone.
     */
    private function codeStillThere(PDO $target, int $id): bool
    {
        $st = $target->prepare('SELECT 1 FROM lstr_codes WHERE id = :id');
        $st->execute(['id' => $id]);

        return $st->fetchColumn() !== false;
    }

    /**
     * The codes without one of them.
     *
     * @template T of array{id: int}
     * @param list<T> $codes
     * @return list<T>
     */
    private static function withoutCode(array $codes, int $id): array
    {
        return array_values(array_filter($codes, static fn(array $code): bool => $code['id'] !== $id));
    }

    // -----------------------------------------------------------------------
    // Phase 7 — Joined Listings
    // -----------------------------------------------------------------------

    /**
     * @param array<int,int> $categoryIdMap
     */
    private function runJoined(
        PDO $source, PDO $target,
        ImportOptions $options, string $p, array $caps,
        array $categoryIdMap, ?ImageMigrator $migrator
    ): array {
        $tally        = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors       = [];
        $skippedItems = [];
        $pictures = new PictureTally();
        // A step that can't start: whatever Fanatically rows it had read already
        // ($read) count as not imported.
        $stopped      = static fn(string $error, int $read = 0): array => [
            self::countedRow('Joined Listings', $read, 0, 0, 0, ['warnings' => [], 'errors' => [$error], 'skipped_items' => []]),
            ['copied' => 0, 'skipped' => 0, 'errors' => []],
        ];

        try {
            $st   = $source->query("SELECT * FROM `{$p}joined` ORDER BY id ASC");
            $rows = $st ? $st->fetchAll() : [];
        } catch (\Throwable $e) {
            return $stopped('Could not read joined listings: ' . ImportError::detail($e));
        }

        // Each joined listing's categories, when Fanatically has the table. Read
        // strictly: taken as "none", every listing would lose its categories.
        $joinedCatJunction = []; // joined_id → [category_id, ...]
        if ($caps['has_joined_categories']) {
            try {
                foreach (self::strictRows($source, "SELECT joined_id, category_id FROM `{$p}joined_categories`") as $row) {
                    $joinedCatJunction[(int) $row['joined_id']][] = (int) $row['category_id'];
                }
            } catch (\Throwable $e) {
                return $stopped("Couldn't read which categories your joined listings are in (" . ImportError::detail($e) . '), so no joined listings were imported. Try the import again.', count($rows));
            }
        }

        // Luster's joined listings, its categories, and which joined listings earlier
        // imports brought in. Read strictly: taken as "nothing there", every joined
        // listing would be added again.
        $existing     = []; // joined id => true
        $byUrl        = []; // address => joined ids
        $catSourceMap = []; // lstr_categories.id → source ('tfl'|'tafl'|'custom')
        $catNameMap   = []; // lstr_categories.id → name
        try {
            foreach (self::strictRows($target, 'SELECT id, url FROM lstr_joined') as $row) {
                $existing[(int) $row['id']] = true;
                $key = self::rowAddressKey((string) $row['url']);
                if ($key !== '') {
                    $byUrl[$key][] = (int) $row['id'];
                }
            }
            foreach (self::strictRows($target, 'SELECT id, name, source FROM lstr_categories') as $row) {
                $catSourceMap[(int) $row['id']] = (string) $row['source'];
                $catNameMap[(int) $row['id']]   = (string) $row['name'];
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::JOINED);
            $held    = $records->heldTargets(ImportRecordRepo::JOINED);
        } catch (\Throwable $e) {
            return $stopped("Luster couldn't read its joined listings, its categories or what earlier imports brought in (" . ImportError::detail($e) . '), so no joined listings were imported. Try the import again.', count($rows));
        }
        $writer = new RecordedRowWriter($target, $records);

        foreach ($rows as $jl) {
            $srcId = (int) $jl['id'];
            $url   = rtrim(trim((string) ($jl['url'] ?? '')), '/');
            $key   = self::rowAddressKey($url);

            // Luster needs an address for every joined listing.
            if ($url === '') {
                $skippedItems[] = ['label' => trim((string) ($jl['subject'] ?? '')) ?: "Joined listing #{$srcId}", 'reason' => 'It has no address, and Luster needs one'];
                continue;
            }

            // Which joined listing it is: its record, or else the one at its address
            // no other record holds.
            $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
            [$rowId, $could, $claimed] = self::recordOrClaim($recorded, $recorded !== null && isset($existing[$recorded]), $byUrl[$key] ?? [], $held, true);
            if ($could > 1) {
                $skippedItems[] = ['label' => $url, 'reason' => "Luster already has {$could} joined listings at this address, so it wasn't imported: it can't tell which one this is."];
                continue;
            }

            $record = $this->importRecord(ImportRecordRepo::JOINED, (string) $srcId);
            $label  = "Joined listing '{$url}'";
            if ($rowId !== null && $options->conflictStrategy === 'skip') {
                $result = $claimed ? $writer->save('lstr_joined', $rowId, null, $record) : null;
                if ($result !== null && $result['outcome'] !== RecordedRowWriter::SAVED) {
                    $failure  = $this->failedSave($label, $result);
                    $errors[] = $failure['error'];
                    if ($failure['stop']) {
                        break;
                    }
                } else {
                    $held[$rowId] = true;
                    $tally['unchanged']++;
                    // Keep existing fills in a missing picture (B1).
                    if ($migrator !== null) {
                        $where = FanaticallyImagePlaces::joined((string) ($jl['image_file'] ?? ''));
                        $this->pictureForSavedRecord($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                            'joined', 'lstr_joined', 'image', 'id', $rowId, true, self::joinedLabel($jl, $srcId), $pictures);
                    }
                }
                continue;
            }

            $status     = (string) ($jl['status'] ?? 'current');
            $active     = in_array($status, ['current', 'joined', 'upcoming'], true) ? 1 : 0;
            // Luster's joined statuses are 'approved' and 'pending' (Migration 38). The
            // Random/Latest Joined embeds only read 'approved' rows.
            $lstrStatus = ($status === 'pending' || $status === 'inactive') ? 'pending' : 'approved';

            // Categories: the row's own junction rows when it has any, otherwise its old
            // category_id (decided per row, not by whether the table exists).
            $catIds = $joinedCatJunction[$srcId] ?? [];
            if ($catIds === [] && (int) ($jl['category_id'] ?? 0) > 0) {
                $catIds = [(int) $jl['category_id']];
            }
            $catName     = '';
            $catId       = null;
            $jsonEntries = [];
            foreach ($catIds as $srcCatId) {
                $lusterCatId = $categoryIdMap[$srcCatId] ?? null;
                if ($lusterCatId === null) {
                    continue;
                }
                $resolvedName = $catNameMap[$lusterCatId] ?? '';
                // Category sources are lowercase ('tfl'); the joined edit form
                // only recognises its own labels ('TFL'), see networkLabel().
                $jsonEntries[] = [
                    'name'    => $resolvedName,
                    'network' => \Luster\Support\JoinedCategories::networkLabel($catSourceMap[$lusterCatId] ?? 'custom'),
                ];
                if ($catId === null) {
                    $catId   = $lusterCatId;
                    $catName = $resolvedName;
                }
            }
            $categoriesJson = $jsonEntries !== [] ? \Luster\Support\JoinedCategories::encode($jsonEntries) : null;

            // Its picture (B1).
            $newImage = null;
            if ($migrator !== null) {
                $where    = FanaticallyImagePlaces::joined((string) ($jl['image_file'] ?? ''));
                $newImage = $this->pictureForRow($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                    'joined', 'lstr_joined', 'image', $rowId, self::joinedLabel($jl, $srcId), $pictures);
            }

            // The address too: a joined listing found by its record may have moved since.
            $columns = [
                'name'              => (string) ($jl['subject'] ?? ''),
                'url'               => $url,
                'image'             => $newImage,
                'category'          => $catName,
                'category_id'       => $catId,
                'date_joined'       => (string) ($jl['added_at'] ?? date('Y-m-d')),
                'active'            => $active,
                'status'            => $lstrStatus,
                'categories_json'   => $categoriesJson,
                'link_status'       => $this->mapLinkStatus((string) ($jl['link_status'] ?? 'unchecked')),
                'link_checked_at'   => ($jl['link_checked_at'] ?? null) ?: null,
                'link_redirect_url' => (string) ($jl['link_redirect_url'] ?? ''),
            ];
            if ($rowId === null) {
                $columns += ['sort_order' => 0];
            } elseif ($newImage === null) {
                // Overwrite only changes its picture when a new one was copied.
                unset($columns['image']);
            }

            $result = $writer->save('lstr_joined', $rowId, $columns, $record);
            if ($newImage !== null && $result['outcome'] !== RecordedRowWriter::SAVED) {
                $this->dropStoredPicture($target, $newImage, 'lstr_joined', 'image', 'joined', $result['outcome'] === RecordedRowWriter::NOT_SAVED, $pictures);
            }
            if ($result['outcome'] === RecordedRowWriter::SAVED) {
                $held[$result['id']] = true;
                if ($rowId === null) {
                    $existing[$result['id']] = true;
                    $byUrl[$key][]           = $result['id'];
                }
                $tally[$rowId === null ? 'created' : 'updated']++;
                continue;
            }
            $failure  = $this->failedSave($label, $result);
            $errors[] = $failure['error'];
            if ($failure['stop']) {
                break;
            }
        }

        return [
            self::countedRow('Joined Listings', count($rows), $tally['created'], $tally['updated'], $tally['unchanged'],
                ['warnings' => [], 'errors' => $errors, 'skipped_items' => $skippedItems]),
            $pictures->row(self::MISSING_PICTURES_ADVICE),
        ];
    }

    // -----------------------------------------------------------------------
    // Phase 8 — Wishlist
    // -----------------------------------------------------------------------

    private function runWishlist(
        PDO $source, PDO $target,
        ImportOptions $options, string $p,
        ?ImageMigrator $migrator
    ): array {
        $tally        = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors       = [];
        $skippedItems = [];
        $pictures = new PictureTally();

        try {
            $st   = $source->query("SELECT * FROM `{$p}wishlist` ORDER BY id ASC");
            $rows = $st ? $st->fetchAll() : [];
        } catch (\Throwable $e) {
            return [
                ['type' => 'Wishlist', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                 'errors' => ['Could not read wishlist: ' . ImportError::detail($e)], 'skipped_items' => []],
                ['copied' => 0, 'skipped' => 0, 'errors' => []],
            ];
        }

        // Luster's wishes, and which of them earlier imports brought in. Read strictly:
        // taken as "nothing there", every wish would be added again.
        $existing = []; // wish id => true
        $byUrl    = []; // address => wish ids
        try {
            foreach (self::strictRows($target, 'SELECT id, url FROM lstr_wishlist') as $row) {
                $existing[(int) $row['id']] = true;
                $key = self::rowAddressKey((string) $row['url']);
                if ($key !== '') {
                    $byUrl[$key][] = (int) $row['id'];
                }
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::WISHLIST);
            $held    = $records->heldTargets(ImportRecordRepo::WISHLIST);
        } catch (\Throwable $e) {
            // The wishes it had read count as not imported.
            return [
                self::countedRow('Wishlist', count($rows), 0, 0, 0, ['warnings' => [],
                 'errors' => ["Luster couldn't read its wishlist or what earlier imports brought in (" . ImportError::detail($e) . '), so no wishes were imported. Try the import again.'],
                 'skipped_items' => []]),
                ['copied' => 0, 'skipped' => 0, 'errors' => []],
            ];
        }
        $writer = new RecordedRowWriter($target, $records);

        $typeMap = ['wanted' => 'wanted', 'granted' => 'granted', 'top' => 'top', 'pending' => 'wanted'];

        foreach ($rows as $wl) {
            $srcId = (int) ($wl['id'] ?? 0);
            $url   = rtrim(trim((string) ($wl['url'] ?? '')), '/');
            $key   = self::rowAddressKey($url);

            $srcType     = (string) ($wl['type'] ?? 'wanted');
            $lusterType  = $typeMap[$srcType] ?? 'wanted';
            $subject     = (string) ($wl['subject']     ?? '');
            $category    = (string) ($wl['category']    ?? '');
            $description = (string) ($wl['description'] ?? '');
            $label       = "Wish '" . ($url !== '' ? $url : ($subject !== '' ? $subject : "#{$srcId}")) . "'";

            // Which wish it is: its record, or else the one wish at its address no
            // other record holds. A wish with no address is always its own.
            $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
            [$rowId, $could, $claimed] = self::recordOrClaim($recorded, $recorded !== null && isset($existing[$recorded]), $byUrl[$key] ?? [], $held, $key !== '');
            if ($could > 1) {
                $skippedItems[] = ['label' => $url, 'reason' => "Luster already has {$could} wishes at this address, so it wasn't imported: it can't tell which one this is."];
                continue;
            }

            $record = $this->importRecord(ImportRecordRepo::WISHLIST, (string) $srcId);
            if ($rowId !== null && $options->conflictStrategy === 'skip') {
                // Left as it is, except a missing picture is filled in (B1).
                // A wish claimed for the first time gets its record.
                $result = $claimed ? $writer->save('lstr_wishlist', $rowId, null, $record) : null;
                $as     = 'unchanged';
                if ($migrator !== null && ($result === null || $result['outcome'] === RecordedRowWriter::SAVED)) {
                    $where = FanaticallyImagePlaces::wish((string) ($wl['image_file'] ?? ''));
                    $this->pictureForSavedRecord($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                        'wishlist', 'lstr_wishlist', 'image', 'id', $rowId, true, "Wish '" . ($subject !== '' ? $subject : $url) . "'", $pictures);
                }
            } else {
                $newImage = null;
                if ($migrator !== null) {
                    $where    = FanaticallyImagePlaces::wish((string) ($wl['image_file'] ?? ''));
                    $newImage = $this->pictureForRow($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
                        'wishlist', 'lstr_wishlist', 'image', $rowId, "Wish '" . ($subject !== '' ? $subject : $url) . "'", $pictures);
                }
                // The address too: a wish found by its record may have moved since.
                // Overwrite only changes its picture when a new one was copied.
                $columns = ['subject' => $subject, 'url' => $url, 'category' => $category, 'description' => $description, 'type' => $lusterType];
                if ($rowId === null || $newImage !== null) {
                    $columns['image'] = $newImage;
                }
                $result  = $writer->save('lstr_wishlist', $rowId, $columns, $record);
                $as      = $rowId === null ? 'created' : 'updated';
                if ($newImage !== null && $result['outcome'] !== RecordedRowWriter::SAVED) {
                    $this->dropStoredPicture($target, $newImage, 'lstr_wishlist', 'image', 'wishlist', $result['outcome'] === RecordedRowWriter::NOT_SAVED, $pictures);
                }
            }

            if ($result === null || $result['outcome'] === RecordedRowWriter::SAVED) {
                $tally[$as]++;
                $id = $result['id'] ?? (int) $rowId;
                $held[$id] = true;
                if ($rowId === null) {
                    $existing[$id] = true;
                    if ($key !== '') {
                        $byUrl[$key][] = $id;
                    }
                }
                continue;
            }
            $failure  = $this->failedSave($label, $result);
            $errors[] = $failure['error'];
            if ($failure['stop']) {
                break;
            }
        }

        return [
            self::countedRow('Wishlist', count($rows), $tally['created'], $tally['updated'], $tally['unchanged'],
                ['warnings' => [], 'errors' => $errors, 'skipped_items' => $skippedItems]),
            $pictures->row(self::MISSING_PICTURES_ADVICE),
        ];
    }

    // -----------------------------------------------------------------------
    // Phase 9 — KIM
    // -----------------------------------------------------------------------

    /** @param array<int,int> $listingIdMap */
    private function runKim(
        PDO $source, PDO $target,
        ImportOptions $options, string $p,
        array $listingIdMap
    ): array {
        $tally        = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors       = [];
        $skippedItems = [];

        try {
            $st   = $source->query("SELECT * FROM `{$p}kim` ORDER BY id ASC");
            $rows = $st ? $st->fetchAll() : [];
        } catch (\Throwable $e) {
            return [
                'type' => 'KIM List', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                'errors' => ['Could not read KIM entries: ' . ImportError::detail($e)], 'skipped_items' => [],
            ];
        }

        // Whether someone is on Luster's KIM list already is asked of the database, one
        // entry at a time, with its own `=` (KIM_FIND): its collation decides, so cafe@
        // and café@ are one address, as its unique key says, and an entry this step
        // just added is found too. The statements are prepared first: when they can't
        // be, nothing is imported (every entry read counts as not imported), never as
        // if the list were empty.
        $stopped = static fn(string $error): array => self::countedRow('KIM List', count($rows), 0, 0, 0, [
            'warnings' => [], 'errors' => [$error], 'skipped_items' => [],
        ]);
        try {
            $findStmt = $target->prepare(self::KIM_FIND);
            if ($findStmt === false) {
                throw new ImportFailure("the database didn't answer");
            }
        } catch (\Throwable $e) {
            return $stopped("Luster couldn't read its KIM list (" . ImportError::detail($e) . '), so no KIM entries were imported. Try the import again.');
        }
        try {
            $insStmt = $target->prepare(
                'INSERT INTO lstr_kim_members (fanlisting_id, name, email, url, password, pending, added_at)
                 VALUES (:fid, :name, :email, :url, :password, :pending, :added_at)'
            );
            if ($insStmt === false) {
                throw new ImportFailure("the database didn't answer");
            }
        } catch (\Throwable $e) {
            return $stopped("Luster couldn't get its KIM list ready to add to (" . ImportError::detail($e) . '), so no KIM entries were imported. Try the import again.');
        }

        // Luster's KIM list has no notes field. Every entry's note is listed on the
        // results page (and in its downloadable report) instead, whether or not the
        // entry itself came over, so nothing is lost and nothing becomes public.
        $warnings = $this->kimNoteWarnings($rows, $this->sourceListingTitles($source, $p));

        foreach ($rows as $kim) {
            $kimPending   = $this->kimPendingValue($kim, $options);
            $srcListingId = (int) ($kim['listing_id'] ?? 0);
            if ($srcListingId === 0) {
                $skippedItems[] = ['label' => (string) ($kim['email'] ?? '?'), 'reason' => 'listing_id=0 (collective/unassigned) has no Luster target'];
                continue;
            }

            $newListingId = $listingIdMap[$srcListingId] ?? null;
            if ($newListingId === null) {
                $skippedItems[] = ['label' => (string) ($kim['email'] ?? '?'), 'reason' => 'Listing not imported'];
                continue;
            }

            $email = strtolower(trim((string) ($kim['email'] ?? '')));

            $kimName    = (string) ($kim['name']     ?? '');
            $kimUrl     = (string) ($kim['url']      ?? '');
            $kimAddedAt = (string) ($kim['added_at'] ?? date('Y-m-d'));

            try {
                $findStmt->execute(['fid' => $newListingId, 'email' => $email]);
                $existingId = $findStmt->fetchColumn();
                $findStmt->closeCursor();
            } catch (\Throwable $e) {
                // Never read as "not there": that could add them twice.
                $errors[] = "KIM '{$email}': Luster couldn't check whether they're on its KIM list already (" . ImportError::detail($e) . "), so they weren't imported.";
                continue;
            }

            if ($existingId !== false) {
                if ($options->conflictStrategy === 'skip') {
                    $tally['unchanged']++;
                    continue;
                }
                // overwrite: update name, url, pending (preserve password — KIM has no password in Fanatically)
                try {
                    $target->prepare(
                        'UPDATE lstr_kim_members SET name=:name, url=:url, pending=:pending WHERE id=:id'
                    )->execute([
                        'name' => $kimName, 'url' => $kimUrl,
                        'pending' => $kimPending, 'id' => (int) $existingId,
                    ]);
                    $tally['updated']++;
                } catch (\Throwable $e) {
                    $errors[] = "KIM '{$email}': " . ImportError::detail($e);
                }
                continue;
            }

            try {
                $insStmt->execute([
                    'fid'      => $newListingId,
                    'name'     => $kimName,
                    'email'    => $email,
                    'url'      => $kimUrl,
                    'password' => '',
                    'pending'  => $kimPending,
                    'added_at' => $kimAddedAt,
                ]);
                $tally['created']++;
            } catch (\Throwable $e) {
                $errors[] = "KIM '{$email}': " . ImportError::detail($e);
            }
        }

        return self::countedRow('KIM List', count($rows), $tally['created'], $tally['updated'], $tally['unchanged'],
            ['warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems]);
    }

    /**
     * The pending value (1 = waiting for approval) for one KIM entry. By default
     * each entry keeps its own Fanatically approval; a missing is_approved column
     * (older Fanatically) counts as approved, which is what Fanatically assumed.
     *
     * @param array<string,mixed> $kim
     */
    private function kimPendingValue(array $kim, ImportOptions $options): int
    {
        return match ($options->fnKimStatus) {
            'pending' => 1,
            'active'  => 0,
            default   => (int) ($kim['is_approved'] ?? 1) === 1 ? 0 : 1,
        };
    }

    /**
     * One results-page line per KIM entry that has a note, since Luster's KIM
     * list has nowhere to keep them.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<int,string>         $listingTitles source listing id => title
     * @return list<string>
     */
    private function kimNoteWarnings(array $rows, array $listingTitles): array
    {
        $lines = [];
        foreach ($rows as $kim) {
            $note = trim((string) ($kim['notes'] ?? ''));
            if ($note === '') {
                continue;
            }
            $srcListingId = (int) ($kim['listing_id'] ?? 0);
            $listing      = $listingTitles[$srcListingId] ?? ($srcListingId === 0 ? 'no listing' : "listing #{$srcListingId}");
            $lines[] = 'KIM note for ' . strtolower(trim((string) ($kim['email'] ?? '?'))) . " ({$listing}): {$note}";
        }

        if ($lines === []) {
            return [];
        }
        array_unshift($lines, count($lines) . " KIM note(s) weren't imported, because Luster's KIM list has no notes field. "
            . "They're listed here so you can copy them, and only you can see this page. They aren't saved anywhere in Luster, "
            . 'so download the import report before you leave this page or start another import.');
        return $lines;
    }

    /** @return array<int,string> source listing id => title (subject when untitled) */
    private function sourceListingTitles(PDO $source, string $p): array
    {
        $titles = [];
        try {
            $st = $source->query("SELECT * FROM `{$p}listings`");
            foreach ($st ? $st->fetchAll() : [] as $row) {
                $titles[(int) $row['id']] = trim((string) ($row['title'] ?? '')) ?: trim((string) ($row['subject'] ?? ''));
            }
        } catch (\Throwable) {}
        return $titles;
    }

    // -----------------------------------------------------------------------
    // Phase 10 — Adoption Applications
    // -----------------------------------------------------------------------

    /** @param array<int,int> $listingIdMap */
    private function runAdoption(
        PDO $source, PDO $target,
        ImportOptions $options, string $p,
        array $listingIdMap
    ): array {
        $tally        = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors       = [];
        $skippedItems = [];

        try {
            $st   = $source->query("SELECT * FROM `{$p}adoption_applications` ORDER BY id ASC");
            $rows = $st ? $st->fetchAll() : [];
        } catch (\Throwable $e) {
            return [
                'type' => 'Adoption Applications', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                'errors' => ['Could not read adoption applications: ' . ImportError::detail($e)], 'skipped_items' => [],
            ];
        }

        // Luster's applications, and which of them earlier imports brought in. Read
        // strictly: taken as "nothing there", every application would be added again.
        $listingOf = []; // application id => its listing
        $byEmail   = []; // "listing:email" => application ids
        try {
            foreach (self::strictRows($target, 'SELECT id, fanlisting_id, email FROM lstr_adoption_applications') as $row) {
                $id    = (int) $row['id'];
                $email = strtolower(trim((string) $row['email']));
                $listingOf[$id] = (int) $row['fanlisting_id'];
                if ($email !== '') {
                    $byEmail[$listingOf[$id] . ':' . $email][] = $id;
                }
            }
            $records = new ImportRecordRepo($target);
            $mine    = $records->forSource($this->listingRefSource(), ImportRecordRepo::ADOPTION);
            $held    = $records->heldTargets(ImportRecordRepo::ADOPTION);
        } catch (\Throwable $e) {
            // The applications it had read count as not imported.
            return self::countedRow('Adoption Applications', count($rows), 0, 0, 0, ['warnings' => [],
                'errors' => ["Luster couldn't read its adoption applications or what earlier imports brought in (" . ImportError::detail($e) . '), so none were imported. Try the import again.'],
                'skipped_items' => [],
            ]);
        }
        $writer = new RecordedRowWriter($target, $records);

        foreach ($rows as $app) {
            $srcId        = (int) ($app['id'] ?? 0);
            $srcListingId = (int) ($app['listing_id'] ?? 0);
            $newListingId = $listingIdMap[$srcListingId] ?? null;
            if ($newListingId === null) {
                $skippedItems[] = ['label' => (string) ($app['email'] ?? '?'), 'reason' => 'Listing not imported'];
                continue;
            }

            $email   = strtolower(trim((string) ($app['email'] ?? '')));
            $appName = (string) ($app['name']       ?? '');
            $appUrl  = (string) ($app['url']        ?? '');
            $appMsg  = (string) ($app['message']    ?? '');
            $appAt   = (string) ($app['applied_at'] ?? date('Y-m-d H:i:s'));
            $label   = "Adoption '" . ($email !== '' ? $email : "#{$srcId}") . "'";

            // Which application it is: its record, while that application is still on
            // this listing, or else the one there from this address no other record holds.
            $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
            [$rowId, $could, $claimed] = self::recordOrClaim(
                $recorded, $recorded !== null && ($listingOf[$recorded] ?? null) === $newListingId,
                $byEmail[$newListingId . ':' . $email] ?? [], $held, $email !== ''
            );
            if ($could > 1) {
                $skippedItems[] = ['label' => $email, 'reason' => "Luster already has {$could} applications from this address for this listing, so it wasn't imported: it can't tell which one this is."];
                continue;
            }

            $record = $this->importRecord(ImportRecordRepo::ADOPTION, (string) $srcId);
            if ($rowId !== null && $options->conflictStrategy === 'skip') {
                $result = $claimed ? $writer->save('lstr_adoption_applications', $rowId, null, $record) : null;
                $as     = 'unchanged';
            } else {
                $columns = $rowId !== null
                    // The email too: an application found by its record may have a new one.
                    ? ['name' => $appName, 'email' => $email, 'url' => $appUrl, 'message' => $appMsg]
                    // 'pending', not the old 'new': the status column only allows
                    // pending, approved, rejected and granted, and a strict server
                    // refuses anything else (the add-on turned old 'new' rows into
                    // 'pending' when it was updated).
                    : ['fanlisting_id' => $newListingId, 'name' => $appName, 'email' => $email, 'url' => $appUrl,
                       'message' => $appMsg, 'status' => 'pending', 'applied_at' => $appAt];
                $result = $writer->save('lstr_adoption_applications', $rowId, $columns, $record);
                $as     = $rowId === null ? 'created' : 'updated';
            }

            if ($result === null || $result['outcome'] === RecordedRowWriter::SAVED) {
                $tally[$as]++;
                $id = $result['id'] ?? (int) $rowId;
                $held[$id] = true;
                if ($rowId === null) {
                    $listingOf[$id] = $newListingId;
                    if ($email !== '') {
                        $byEmail[$newListingId . ':' . $email][] = $id;
                    }
                }
                continue;
            }
            $failure  = $this->failedSave($label, $result);
            $errors[] = $failure['error'];
            if ($failure['stop']) {
                break;
            }
        }

        return self::countedRow('Adoption Applications', count($rows), $tally['created'], $tally['updated'], $tally['unchanged'],
            ['warnings' => [], 'errors' => $errors, 'skipped_items' => $skippedItems]);
    }

    // -----------------------------------------------------------------------
    // Phase 11 — Pending Member Updates
    // -----------------------------------------------------------------------

    /**
     * Brings Fanatically's queued update requests (members.pending_update) over to
     * lstr_pending_updates.
     *
     * Fanatically keeps one request on the member row, as JSON: the proposed name,
     * email, url and country, custom field answers as a JSON string in
     * 'custom_field_values', and a new password as 'password_hash'. Luster never
     * queues a password, so that part is left out, and a request that only changes
     * the password isn't imported (queuedChanges()). Both are counted in the
     * results, with no hash shown: Fanatically's form always sends the name,
     * email, url and country, so nearly every request with a new password is the
     * first kind, and the owner needs to know those members kept their old one.
     *
     * Two things remember a request, kept apart on purpose:
     *  - Ownership is on the request row: import_ref = 'fanatically:<key>:<member id>'
     *    (FanaticallySourceKey::requestRef()). It goes when the row goes, whoever
     *    deletes it, and a reused ID never has it.
     *  - History is the import record (entity queued_update, external_id the member's
     *    Fanatically ID). Its fingerprint (requestFingerprint()) is what this import
     *    last queued. It outlives the request, which is how a request Luster already
     *    approved or rejected is remembered and not queued again.
     *
     * Each member's request is decided and saved holding the address lock for their
     * address and the one the request asks for, as QueuedUpdateApplier does
     * (queueOneRequest()). A busy address writes nothing for that member. The run
     * lock is checked after every address-lock attempt, failed ones included,
     * because older MySQL drops it when another named lock is taken. If it's gone,
     * or can't be checked, the whole import stops (runLockLost). Without the locks
     * (useLocks()), nothing is written.
     *
     * Only members up to the Members step's bound (membersBound()) are read, so a
     * member added after that step began never has a request handled here, even
     * when Luster already has someone at their address: they and their request
     * come over together on the next import. Without the bound nothing is read.
     *
     * @param array<int,int>                 $listingIdMap  fanatic listing_id → Luster registry pk
     * @param array<int,array<string,mixed>> $memberStorage From provisionMemberStorage(), keyed by source listing id
     * @param array{upTo: ?int, error: string} $bound       The Members step's, from membersBound()
     */
    private function runPendingUpdates(
        PDO $source, PDO $target, string $targetSchema,
        string $p, array $listingIdMap, array $memberStorage, ImportOptions $options, array $bound
    ): array {
        $row = [
            'type' => 'Pending Member Updates', 'imported' => 0, 'skipped' => 0,
            'warnings' => [], 'errors' => [], 'skipped_items' => [],
        ];
        // A step that can't start: the requests it had read already ($read) count
        // as not imported.
        $stopped = static fn(array $row, string $error, int $read = 0): array => self::countedRow(
            $row['type'], $read, 0, 0, 0,
            ['warnings' => $row['warnings'], 'errors' => array_merge($row['errors'], [$error]), 'skipped_items' => $row['skipped_items']]
        );

        [,, $isOwned] = $this->targetRegistryInfo($targetSchema);

        if ($bound['error'] !== '') {
            return $stopped($row, sprintf(self::BOUND_UNREAD, $bound['error'], 'queued updates'));
        }
        if ($bound['upTo'] === null) {
            // There were no members when the Members step began.
            return $row;
        }

        // Every request is read first, so one that can't be read stops the step
        // before anything is written.
        try {
            $st = $source->prepare(
                "SELECT id, listing_id, email, pending_update FROM `{$p}members`
                  WHERE pending_update IS NOT NULL AND pending_update != '' AND id <= :upTo ORDER BY id ASC"
            );
            $st->bindValue(':upTo', $bound['upTo'], PDO::PARAM_INT);
            $st->execute();
            $requests = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return $stopped($row, 'Could not read queued updates: ' . ImportError::detail($e));
        }
        if ($requests === []) {
            return $row;
        }

        $locks = $this->locks;
        if ($locks === null || !$locks->isOn($target)) {
            return $stopped($row, self::QUEUE_NEEDS_LOCKS, count($requests));
        }
        try {
            $hasRef = $this->tableHasColumn($target, 'lstr_pending_updates', 'import_ref', true);
        } catch (\Throwable $e) {
            return $stopped($row, "Luster couldn't check how it keeps track of imported requests (" . ImportError::detail($e) . '), so no queued updates were imported. Try the import again.', count($requests));
        }
        if (!$hasRef) {
            return $stopped($row, self::QUEUE_NEEDS_MIGRATION, count($requests));
        }

        $records = new ImportRecordRepo($target);
        $writer  = new RecordedRowWriter($target, $records);
        $notes   = ['handled' => 0, 'without_password' => 0, 'password' => 0, 'unreadable' => 0, 'empty' => 0];
        $tally   = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $skip    = static function (array &$row, string $label, string $reason): void {
            $row['skipped_items'][] = ['label' => $label, 'reason' => $reason];
        };

        foreach ($requests as $mem) {
            $memberId     = (int) ($mem['id'] ?? 0);
            $email        = strtolower(trim((string) ($mem['email'] ?? '')));
            $label        = $email !== '' ? $email : "Member #{$memberId}";
            $srcListingId = (int) ($mem['listing_id'] ?? 0);
            $listingId    = $listingIdMap[$srcListingId] ?? null;
            $storage      = $memberStorage[$srcListingId] ?? null;

            if ($listingId === null) {
                $skip($row, $label, 'Listing not imported');
                continue;
            }
            if ($storage === null || !$storage['usable']) {
                $skip($row, $label, (string) ($storage['reason'] ?? 'The listing has no member table'));
                continue;
            }
            if ($memberId <= 0) {
                $skip($row, $label, "It has no member ID in Fanatically, so Luster can't keep track of the request between imports.");
                continue;
            }
            if ($email === '') {
                $skip($row, $label, 'The member has no email address.');
                continue;
            }

            [$changes, $why, $askedForPassword] = $this->queuedChanges((string) $mem['pending_update'], $storage, $isOwned);
            if ($changes === null) {
                $notes[(string) $why]++;
                continue;
            }

            $changesJson = (string) json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $request     = [
                'listing'     => $listingId,
                'email'       => $email,
                'changes'     => $changesJson,
                'fingerprint' => self::requestFingerprint($listingId, $email, $changesJson),
                'ref'         => FanaticallySourceKey::requestRef($this->knownSourceKey(), $memberId),
                'memberId'    => $memberId,
                'table'       => (string) $storage['table'],
            ];
            // The member's address, and the one the request asks for.
            $addresses = [[$listingId, $email]];
            $asked     = $changes['email'] ?? '';
            if (trim($asked) !== '') {
                $addresses[] = [$listingId, trim($asked)];
            }

            // The run lock is checked after the address-lock attempt, got or not
            // (ImportLocks::forAddresses()).
            try {
                [$locked, $outcome] = $locks->forAddresses(
                    $addresses,
                    fn(): array => $this->queueOneRequest($target, $records, $writer, $request, $options),
                );
            } catch (\Throwable $e) {
                // A read under the lock failed. Nothing was written for this member,
                // and nothing more is in this step.
                $row['errors'][] = "Queued update for {$label}: Luster couldn't read what it needed (" . ImportError::detail($e)
                    . "), so it wasn't imported, and neither were the requests after it. Try the import again.";
                break;
            }

            if ($locked === ImportLocks::LOST) {
                $this->loseRunLock(self::RUN_LOCK_LOST);
                break;
            }
            if ($locked === ImportLocks::BUSY) {
                $skip($row, $label, self::QUEUE_ADDRESS_BUSY);
                continue;
            }
            if (isset($outcome['skip'])) {
                $skip($row, $label, $outcome['skip']);
                continue;
            }
            if (isset($outcome['failed'])) {
                $failure         = $this->failedSave("Queued update for {$label}", $outcome['failed']);
                $row['errors'][] = $failure['error'];
                if ($failure['stop']) {
                    break;
                }
                continue;
            }
            // One already approved or rejected in Luster counts as unchanged, with its note.
            $tally[['queued' => 'created', 'updated' => 'updated'][$outcome['result']] ?? 'unchanged']++;
            if ($outcome['result'] === 'handled') {
                $notes['handled']++;
            }
            // The request is in Luster (queued now, or before and maybe already
            // handled) without the new password it asked for. One skipped above
            // isn't counted: it isn't in Luster, and its own reason says so.
            if ($askedForPassword) {
                $notes['without_password']++;
            }
        }

        $notesText = [
            'handled'          => "%d request(s) were already approved or rejected in Luster, so they weren't queued again.",
            'without_password' => '%d request(s) also asked for a new password. Luster never queues a password change, so the new password was left out, and those members keep their current one.',
            'password'         => "%d request(s) only changed a password. Luster never queues a password change, so they weren't imported.",
            'unreadable'       => "%d request(s) couldn't be read, so they weren't imported.",
            'empty'            => "%d request(s) had no changes Luster can keep, so they weren't imported.",
        ];
        foreach ($notes as $kind => $count) {
            if ($count > 0) {
                $row['warnings'][] = sprintf($notesText[$kind], $count);
            }
        }

        return self::countedRow('Pending Member Updates', count($requests), $tally['created'], $tally['updated'], $tally['unchanged'],
            ['warnings' => $row['warnings'], 'errors' => $row['errors'], 'skipped_items' => $row['skipped_items']]);
    }

    /**
     * Decides and saves one member's request, holding their address lock and with
     * the run lock just checked. See runPendingUpdates().
     *
     * "Ours" is the request with this member's import_ref. It's "untouched" when its
     * own listing, address and changes still give the history's fingerprint; no
     * history means it can't be shown untouched.
     *
     *  - The source request gives the history's fingerprint: nothing to do. With
     *    nothing of ours left, Luster already handled it.
     *  - Ours, untouched, not held, at this listing and address: Overwrite updates
     *    its changes and the history; Skip leaves it.
     *  - Ours but edited, held, or at another listing or address: left alone and
     *    reported, under both.
     *  - None of ours, but another request is waiting for that member: not queued,
     *    reported, under both. A request the import didn't make is never replaced
     *    or stacked on.
     *  - Nothing waiting: queued, with its history.
     *
     * @param array{listing: int, email: string, changes: string, fingerprint: string, ref: string, memberId: int, table: string} $request
     * @return array{result?: string, skip?: string, failed?: array{outcome: string, id: int, error: string, left: list<string>}}
     * @throws \Throwable When something it reads to decide can't be read.
     */
    private function queueOneRequest(PDO $target, ImportRecordRepo $records, RecordedRowWriter $writer, array $request, ImportOptions $options): array
    {
        // The member has to really be at that address in that listing.
        $st = $target->prepare("SELECT COUNT(*) FROM `{$request['table']}` WHERE email = :email");
        $st->execute(['email' => $request['email']]);
        if ((int) $st->fetchColumn() === 0) {
            return ['skip' => "The member isn't in this listing in Luster, so their request wasn't queued."];
        }

        $st = $target->prepare('SELECT * FROM lstr_pending_updates WHERE import_ref = :ref');
        $st->execute(['ref' => $request['ref']]);
        $ours = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        $st = $target->prepare(
            'SELECT COUNT(*) FROM lstr_pending_updates
              WHERE fanlisting_id = :fid AND member_email = :email AND (import_ref IS NULL OR import_ref <> :ref)'
        );
        $st->execute(['fid' => $request['listing'], 'email' => $request['email'], 'ref' => $request['ref']]);
        $othersWaiting = (int) $st->fetchColumn();

        $history = $records->find($this->listingRefSource(), ImportRecordRepo::QUEUED_UPDATE, (string) $request['memberId']);

        $decision = self::queueDecision($request, $ours, $history['fingerprint'] ?? null, $othersWaiting, $options->conflictStrategy === 'skip');
        if (!isset($decision['write'])) {
            return $decision;
        }

        $record = $this->importRecord(ImportRecordRepo::QUEUED_UPDATE, (string) $request['memberId'], '', $request['fingerprint']);
        if ($decision['write'] === 'update') {
            $saved = $writer->save('lstr_pending_updates', (int) $ours['id'], ['changes' => $request['changes']], $record);
            return $saved['outcome'] === RecordedRowWriter::SAVED ? ['result' => 'updated'] : ['failed' => $saved];
        }

        $saved = $writer->save(
            'lstr_pending_updates',
            null,
            ['fanlisting_id' => $request['listing'], 'member_email' => $request['email'], 'changes' => $request['changes'], 'import_ref' => $request['ref']],
            $record,
        );
        return $saved['outcome'] === RecordedRowWriter::SAVED ? ['result' => 'queued'] : ['failed' => $saved];
    }

    /**
     * What happens to one member's request, once queueOneRequest() has read what it
     * needs (and the Preview walk the same, walkPendingUpdates()): its own request
     * ($ours, by import_ref), its history's fingerprint ($last), and how many other
     * requests are waiting for that member there. Nothing is read or written here.
     *
     * @param array{listing: int, email: string, changes: string, fingerprint: string} $request
     * @param array<string,mixed>|null $ours
     * @return array{result: 'unchanged'|'handled'}|array{skip: string}|array{write: 'update'|'queue'}
     */
    private static function queueDecision(array $request, ?array $ours, ?string $last, int $othersWaiting, bool $skip): array
    {
        if ($last !== null && hash_equals($last, $request['fingerprint'])) {
            return ['result' => $ours !== null ? 'unchanged' : 'handled'];
        }

        if ($ours !== null) {
            $oursEmail = strtolower(trim((string) $ours['member_email']));
            $oursAt    = (int) $ours['fanlisting_id'];
            if (in_array($ours['review_state'] ?? null, PendingUpdateRepo::HOLDS, true)) {
                return ['skip' => 'The request this import queued before is held for you to look at in Luster, so it was left alone.'];
            }
            if ($oursAt !== $request['listing'] || $oursEmail !== $request['email']) {
                return ['skip' => 'The request this import queued before is at another address in Luster now, so it was left alone. Approve or reject it there.'];
            }
            if ($last === null || !hash_equals($last, self::requestFingerprint($oursAt, $oursEmail, (string) $ours['changes']))) {
                return ['skip' => 'The request this import queued before was changed in Luster since, so it was left alone. Approve or reject it there.'];
            }
            return $skip ? ['result' => 'unchanged'] : ['write' => 'update'];
        }

        if ($othersWaiting > 0) {
            return ['skip' => "Another request for this member is already waiting in Luster, so this one wasn't queued. Approve or reject that one, then import again."];
        }
        return ['write' => 'queue'];
    }

    /**
     * What a Fanatically request asks Luster to queue: the core fields, and custom
     * field answers through the same field plan the members step uses, so keys name
     * real columns. A field the member table doesn't have, and the password, are
     * left out.
     *
     * A request asks for a new password when it has a 'password_hash' that isn't
     * null, the same test Fanatically uses when it applies one (admin/members.php).
     *
     * @param array<string,mixed> $storage From provisionMemberStorage().
     * @return array{0: array<string,string>|null, 1: string|null, 2: bool} The changes, or null
     *         and why: 'unreadable', 'password' (it only changed the password) or 'empty'.
     *         Then whether it asked for a new password, which is never in the changes.
     */
    private function queuedChanges(string $json, array $storage, bool $isOwned): array
    {
        $raw = json_decode($json, true);
        if (!is_array($raw)) {
            return [null, 'unreadable', false];
        }
        $askedForPassword = isset($raw['password_hash']);

        $changes = [];
        foreach (['name', 'email', 'url', 'country'] as $field) {
            if (array_key_exists($field, $raw)) {
                $changes[$field] = is_scalar($raw[$field]) ? (string) $raw[$field] : '';
            }
        }

        $cfJson = $raw['custom_field_values'] ?? '';
        if (is_string($cfJson) && $cfJson !== '') {
            $cfValues = json_decode($cfJson, true);
            if (is_array($cfValues)) {
                foreach ($cfValues as $fieldName => $value) {
                    $key = $this->plannedFieldColumn($storage['plan'], (string) $fieldName, $isOwned);
                    if ($key === null || !isset($storage['columns'][$key])) {
                        continue;
                    }
                    $changes[$key] = is_scalar($value) ? (string) $value : '';
                }
            }
        }

        if ($changes === []) {
            return [null, $askedForPassword ? 'password' : 'empty', $askedForPassword];
        }
        return [$changes, null, $askedForPassword];
    }

    /**
     * What a queued request is, for its history: the Luster listing, the address
     * (trimmed, lowercased) and the changes as saved.
     */
    private static function requestFingerprint(int $listingId, string $email, string $changesJson): string
    {
        return hash('sha256', $listingId . "\0" . strtolower(trim($email)) . "\0" . $changesJson);
    }

    // -----------------------------------------------------------------------
    // Phase 12 — Site Settings
    // -----------------------------------------------------------------------

    private function runSiteSettings(PDO $source, PDO $target, string $p, ImportOptions $options): array
    {
        $tally    = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $errors   = [];

        // Maps Fanatically setting_key → Luster config key.
        // SMTP and credential keys are never imported (see EXCLUDED_SETTINGS above).
        // email_from / email_from_name are intentionally omitted — they are SMTP
        // config that lives in config/app.php, not in lstr_site_settings.
        $settingMap = [
            'collective_name' => 'site_name',
            'owner_email'     => 'owner_email',
            'owner_name'      => 'owner_name',
            'per_page'        => 'per_page',
        ];

        try {
            $st      = $source->query("SELECT setting_key, setting_value FROM `{$p}settings`");
            $srcRows = $st ? $st->fetchAll() : [];
        } catch (\Throwable $e) {
            return [
                'type' => 'Site Settings', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                'errors' => ['Could not read settings: ' . ImportError::detail($e)], 'skipped_items' => [],
            ];
        }

        $excluded = [];
        foreach ($srcRows as $row) {
            $key   = (string) ($row['setting_key']   ?? '');
            $value = (string) ($row['setting_value'] ?? '');

            if (in_array($key, self::EXCLUDED_SETTINGS, true)) {
                $excluded[] = $key;
                continue;
            }

            $lusterKey = $settingMap[$key] ?? null;
            if ($lusterKey === null) {
                continue;
            }

            // Check whether this key already exists in Luster
            try {
                $chk     = $target->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key=:k');
                $chk->execute(['k' => $lusterKey]);
                $current = $chk->fetch();
            } catch (\Throwable $e) {
                $errors[] = "Setting '{$key}': " . ImportError::detail($e);
                continue;
            }

            if ($current !== false) {
                if ($options->conflictStrategy === 'skip') {
                    $tally['unchanged']++;
                    continue;
                }
                // overwrite: update the existing row
                try {
                    $target->prepare('UPDATE lstr_site_settings SET setting_value=:v WHERE setting_key=:k')
                        ->execute(['v' => $value, 'k' => $lusterKey]);
                    $tally['updated']++;
                } catch (\Throwable $e) {
                    $errors[] = "Setting '{$key}': " . ImportError::detail($e);
                }
            } else {
                try {
                    $target->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:k, :v)')
                        ->execute(['k' => $lusterKey, 'v' => $value]);
                    $tally['created']++;
                } catch (\Throwable $e) {
                    $errors[] = "Setting '{$key}': " . ImportError::detail($e);
                }
            }
        }

        $warnings = [];
        if (!empty($excluded)) {
            $warnings[] = 'Excluded keys (SMTP, admin credentials, API key): ' . implode(', ', $excluded);
        }

        return self::countedRow('Site Settings', count($srcRows), $tally['created'], $tally['updated'], $tally['unchanged'],
            ['warnings' => $warnings, 'errors' => $errors, 'skipped_items' => []]);
    }

    // -----------------------------------------------------------------------
    // Code size / donor upsert helpers
    // -----------------------------------------------------------------------

    /**
     * Parses size_label ("50x50") into [w, h].
     * Non-parseable labels return [0, 0].
     *
     * @return array{0:int,1:int}
     */
    private function parseSize(string $label): array
    {
        if ($label === '') {
            return [0, 0];
        }
        $parts = explode('x', strtolower($label), 2);
        if (count($parts) === 2 && ctype_digit($parts[0]) && ctype_digit($parts[1])) {
            return [(int) $parts[0], (int) $parts[1]];
        }
        return [0, 0];
    }

    /**
     * Finds or adds the lstr_code_sizes row for a listing and label, and returns its id.
     * A blank label means the code has no size, so it returns null with no row: a size's
     * label is required, so a blank one can't be stored. Anything else that fails throws,
     * because a code landing with no size would be a different code on the next import.
     *
     * @param array<int,array<string,int>> $idMap In/out cache: [listing][label] => id
     * @throws \Throwable If the size can't be read or added.
     */
    private function upsertCodeSize(PDO $target, int $listingId, string $label, array &$idMap): ?int
    {
        if ($label === '') {
            return null;
        }
        if (isset($idMap[$listingId][$label])) {
            return $idMap[$listingId][$label];
        }

        $id = $this->resolveCodeSize($this->codeSizesOf($target, $listingId), $label);
        if ($id === null) {
            [$w, $h] = $this->parseSize($label);
            $target->prepare(
                'INSERT INTO lstr_code_sizes (fanlisting_id, label, width, height)
                 VALUES (:fid, :label, :w, :h)'
            )->execute(['fid' => $listingId, 'label' => $label, 'w' => $w, 'h' => $h]);
            $id = (int) $target->lastInsertId();
        }

        $idMap[$listingId][$label] = $id;

        return $id;
    }

    /**
     * A listing's stored sizes, oldest first.
     *
     * @return list<array{id: int, label: string, width: ?int, height: ?int}>
     * @throws \Throwable If they can't be read.
     */
    private function codeSizesOf(PDO $target, int $listingId): array
    {
        $st = $target->prepare('SELECT id, label, width, height FROM lstr_code_sizes WHERE fanlisting_id = :fid ORDER BY id');
        $st->execute(['fid' => $listingId]);

        $sizes = [];
        foreach ($st->fetchAll() as $row) {
            $sizes[] = [
                'id'     => (int) $row['id'],
                'label'  => (string) $row['label'],
                'width'  => $row['width'] !== null ? (int) $row['width'] : null,
                'height' => $row['height'] !== null ? (int) $row['height'] : null,
            ];
        }

        return $sizes;
    }

    /**
     * The stored size a non-blank label means, or null if there isn't one yet. WxH labels
     * match by their numbers, so 100x35 and 100X35 are one size on purpose, and they take
     * the oldest row with those measurements. Any other label has to match exactly here,
     * because Small and small are two sizes.
     *
     * @param list<array{id: int, label: string, width: ?int, height: ?int}> $stored
     */
    private function resolveCodeSize(array $stored, string $label): ?int
    {
        [$w, $h] = $this->parseSize($label);
        foreach ($stored as $size) {
            $matches = $w > 0 || $h > 0
                ? $size['width'] === $w && $size['height'] === $h
                : $size['label'] === $label;
            if ($matches) {
                return $size['id'];
            }
        }

        return null;
    }

    /**
     * A code donor's website as runCodes() keeps it: the same when it's http(s) (WebLink),
     * else empty, noted once per website for the step's report.
     */
    private function keptWebsite(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $kept = WebLink::http($url);
        if ($kept === null) {
            $this->droppedWebsites[$url] = true;
        }

        return $kept ?? '';
    }

    /**
     * Upserts lstr_code_donors for a given listing + donor name.
     *
     * @param array<int,array<string,int>> $idMap  In/out map for caching
     */
    private function upsertCodeDonor(PDO $target, int $listingId, string $name, string $url, string $email, array &$idMap): ?int
    {
        $cacheKey = strtolower($name);

        if (isset($idMap[$listingId][$cacheKey])) {
            return $idMap[$listingId][$cacheKey];
        }

        try {
            $st = $target->prepare(
                'SELECT id FROM lstr_code_donors WHERE fanlisting_id=:fid AND name=:name LIMIT 1'
            );
            $st->execute(['fid' => $listingId, 'name' => $name]);
            $existing = $st->fetchColumn();

            if ($existing !== false) {
                $idMap[$listingId][$cacheKey] = (int) $existing;
                return (int) $existing;
            }

            $target->prepare(
                'INSERT INTO lstr_code_donors (fanlisting_id, name, url, email)
                 VALUES (:fid, :name, :url, :email)'
            )->execute(['fid' => $listingId, 'name' => $name, 'url' => $url ?: null, 'email' => $email ?: null]);
            $newId = (int) $target->lastInsertId();
            $idMap[$listingId][$cacheKey] = $newId;
            return $newId;
        } catch (\Throwable) {
            return null;
        }
    }

    // -----------------------------------------------------------------------
    // Pictures: finding each one, and saying why when it can't be copied
    // -----------------------------------------------------------------------

    /** What to do about the pictures in an image row's missing_images (ImportResult). */
    public const MISSING_PICTURES_ADVICE = 'make the missing pictures available (add them to the ZIP of your '
        . 'Fanatically images folder, or check the Server Path or site address) and run the import again with '
        . 'Keep existing: it fills in the missing pictures and leaves everything else as it is.';

    /**
     * Where pictures are downloaded from (S1): the Live Site URL typed in the wizard,
     * else the site address saved in Fanatically's settings, which the wizard says
     * Luster uses. Read here, not through the source key, which doesn't read
     * site_url when a Source ID is typed. '' when there's neither, or the saved one
     * isn't an http(s) address.
     */
    private function pictureSite(PDO $source, string $p, ImportOptions $options): string
    {
        $typed = rtrim(trim($options->imageUrl), '/');
        if ($typed !== '') {
            return $typed;
        }
        try {
            $st = $source->prepare("SELECT setting_value FROM `{$p}settings` WHERE setting_key = 'site_url'");
            $st->execute();
            $saved = trim((string) $st->fetchColumn());
        } catch (\Throwable) {
            return '';
        }
        $scheme = strtolower((string) parse_url($saved, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && (string) parse_url($saved, PHP_URL_HOST) !== ''
            ? rtrim($saved, '/')
            : '';
    }

    /**
     * findPicture(), once: the first call looks, later ones get the same answer.
     * An affiliate on several listings is found (or downloaded) once and stored once
     * for each of its rows (B2), and a picture Keep existing doesn't need is never
     * looked for at all. Never throws: an error is the picture's reason.
     *
     * @return \Closure(): array{0: ?string, 1: string}
     */
    private function pictureFinder(ImageMigrator $migrator, ImportOptions $options, FanaticallyImagePlaces $where): \Closure
    {
        $found = null;

        return function () use (&$found, $migrator, $options, $where): array {
            if ($found === null) {
                try {
                    $found = $this->findPicture($migrator, $options, $where);
                } catch (\Throwable $e) {
                    // One picture's trouble (a ZIP that can't be read, say) is that
                    // picture's reason, never the end of the import.
                    $found = [null, self::shown($where) . " couldn't be copied: " . ImportError::detail($e)];
                }
            }

            return $found;
        };
    }

    /**
     * What one record's picture should be after this import (B1). Returns a new file,
     * already stored in uploads/{folder}, to write to the record, or null to leave
     * its picture as it is.
     *
     * - A picture is "missing" when Luster's is empty or names a file that isn't in
     *   uploads/{folder}.
     * - $fillOnly (Keep existing, on a record Luster already has): only a missing
     *   picture is filled in. One that's there is kept, and Fanatically's isn't even
     *   looked for.
     * - Otherwise (Overwrite, or a new record): Fanatically's picture, unless
     *   Luster's file has the same bytes (SHA-256), when nothing is stored ("already
     *   there"). A different picture is replaced and named in the results (S2).
     * - When Fanatically's can't be found, the picture is left as it is, never
     *   blanked, and the reason is listed.
     *
     * Nothing it does can stop the import: an error is that picture's reason.
     */
    private function pictureForRecord(
        ImageMigrator $migrator, \Closure $find, FanaticallyImagePlaces $where, string $folder, string $current,
        bool $fillOnly, string $label, PictureTally $tally
    ): ?string {
        if ($where->isEmpty()) {
            return null;
        }
        $have = $this->uploadedFile($folder, $current);
        if ($fillOnly && $have !== null) {
            $tally->kept++;
            return null;
        }

        [$bytes, $reason] = $find();
        if ($bytes === null) {
            $tally->notCopied($label, $reason);
            return null;
        }
        if ($have !== null && hash_file('sha256', $have) === hash('sha256', $bytes)) {
            $tally->already++;
            return null;
        }

        try {
            $file = $migrator->storeBytes($bytes, $folder, 'fn_');
        } catch (\Throwable $e) {
            $tally->notCopied($label, self::shown($where) . " couldn't be copied: " . ImportError::detail($e));
            return null;
        }
        if ($file === null) {
            $tally->notCopied($label, self::shown($where) . " couldn't be saved in Luster's uploads folder");
            return null;
        }
        $tally->stored($file, $label, $have !== null);

        return $file;
    }

    /**
     * pictureForRecord() for a row that's about to be saved with every other column
     * (Overwrite, or a new row): Luster's current picture is read first when the row
     * is already there. Returns the new file for the row's picture column, or null to
     * leave it out. The caller drops the file if the save fails (dropStoredPicture()).
     */
    private function pictureForRow(
        PDO $target, ImageMigrator $migrator, \Closure $find, FanaticallyImagePlaces $where, string $folder,
        string $table, string $column, ?int $rowId, string $label, PictureTally $tally
    ): ?string {
        if ($where->isEmpty()) {
            return null;
        }
        $current = $rowId !== null ? $this->currentPicture($target, $table, $column, 'id', $rowId) : '';
        if ($current === false) {
            $tally->notCopied($label, "Luster couldn't read its picture, so it was left as it is");
            return null;
        }

        return $this->pictureForRecord($migrator, $find, $where, $folder, $current, false, $label, $tally);
    }

    /**
     * pictureForRecord() for a record that's already saved, with the picture written
     * on its own (writePicture()): a listing's picture, and a missing picture Keep
     * existing fills in on a record it otherwise leaves alone.
     *
     * @param array{0: string, 1: string}|null $addRowFrom See writePicture().
     */
    private function pictureForSavedRecord(
        PDO $target, ImageMigrator $migrator, \Closure $find, FanaticallyImagePlaces $where, string $folder,
        string $table, string $column, string $idColumn, int $id, bool $fillOnly, string $label, PictureTally $tally,
        ?array $addRowFrom = null
    ): void {
        if ($where->isEmpty() || $this->transactionLeftOpen) {
            return;
        }
        $current = $this->currentPicture($target, $table, $column, $idColumn, $id);
        if ($current === false) {
            $tally->notCopied($label, "Luster couldn't read its picture, so it was left as it is");
            return;
        }
        $file = $this->pictureForRecord($migrator, $find, $where, $folder, $current, $fillOnly, $label, $tally);
        if ($file !== null) {
            $this->writePicture($target, $table, $column, $idColumn, $id, $file, $folder, $label, $tally, $addRowFrom);
        }
    }

    /** Keep existing on a code Luster already has: only a missing picture is filled in (B1). */
    private function fillCodePicture(
        PDO $target, ?ImageMigrator $migrator, ImportOptions $options, int $codeId, string $fileName,
        int $srcListingId, string $sizeLabel, int $srcCodeId, PictureTally $tally
    ): void {
        if ($migrator === null) {
            return;
        }
        $where = FanaticallyImagePlaces::code($fileName, $srcListingId, $sizeLabel);
        $this->pictureForSavedRecord($target, $migrator, $this->pictureFinder($migrator, $options, $where), $where,
            'codes', 'lstr_codes', 'filename', 'id', $codeId, true, self::codeLabel($fileName, $srcCodeId, $sizeLabel, $srcListingId === 0), $tally);
    }

    private static function codeLabel(string $fileName, int $codeId, string $sizeLabel, bool $collective): string
    {
        return ($collective ? 'Collective code' : 'Code') . " '" . PictureLabel::of($fileName) . "' (#{$codeId}" . ($sizeLabel !== '' ? ", {$sizeLabel}" : '') . ')';
    }

    /** @param array<string, mixed> $joined */
    private static function joinedLabel(array $joined, int $srcId): string
    {
        return "Joined '" . ((string) ($joined['subject'] ?? '') ?: "#{$srcId}") . "'";
    }

    /** A record's picture as Luster has it ('' for none), or false when it can't be read. */
    private function currentPicture(PDO $target, string $table, string $column, string $idColumn, int $id): string|false
    {
        try {
            $st = $target->prepare("SELECT `{$column}` FROM `{$table}` WHERE `{$idColumn}` = :id");
            $st->execute(['id' => $id]);
            $value = $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }

        return $value === false || $value === null ? '' : (string) $value;
    }

    /** The file in uploads/{folder}, when $file is a plain file name that's there. Null otherwise. */
    private function uploadedFile(string $folder, ?string $file): ?string
    {
        $file = (string) $file;
        if ($file === '' || $file !== basename($file) || str_starts_with($file, '.')) {
            return null;
        }
        $path = $this->publicDir . '/uploads/' . $folder . '/' . $file;

        return is_file($path) ? $path : null;
    }

    /**
     * Saves a new file as one record's picture with a single UPDATE. When that fails,
     * or finds no record, it's listed and the file is dropped by B3's rules: a
     * statement that didn't go through, or found nothing, changed nothing.
     *
     * $addRowFrom is for a listing's picture, whose record is its settings row: the
     * registry table and its id column. A listing with no settings row yet gets one
     * holding just the picture, with every other setting at Luster's default, the
     * way Luster's own settings pages add one. It's made in one statement, and only
     * while the listing is still in the registry, so a listing deleted during the
     * import doesn't get a settings row back.
     *
     * @param array{0: string, 1: string}|null $addRowFrom [registry table, its id column], names from this class only.
     */
    private function writePicture(
        PDO $target, string $table, string $column, string $idColumn, int $id, string $file, string $folder, string $label, PictureTally $tally,
        ?array $addRowFrom = null
    ): void {
        try {
            $st = $target->prepare("UPDATE `{$table}` SET `{$column}` = :file WHERE `{$idColumn}` = :id");
            $st->execute(['file' => $file, 'id' => $id]);
            if ($st->rowCount() > 0) {
                return;
            }
            if ($addRowFrom !== null) {
                [$registry, $registryId] = $addRowFrom;
                $st = $target->prepare(
                    "INSERT INTO `{$table}` (`{$idColumn}`, `{$column}`)
                     SELECT `{$registryId}`, :file FROM `{$registry}` WHERE `{$registryId}` = :id"
                );
                $st->execute(['file' => $file, 'id' => $id]);
                if ($st->rowCount() > 0) {
                    return;
                }
            }
            $tally->errors[] = "{$label}: Luster couldn't find its record to save the picture to.";
        } catch (\Throwable $e) {
            $tally->errors[] = "{$label}: Luster couldn't save its picture (" . ImportError::detail($e) . ').';
        }
        $this->dropStoredPicture($target, $file, $table, $column, $folder, true, $tally);
    }

    /**
     * A file stored this run for a record whose save then failed (B3). It no longer
     * counts as copied. It's deleted only when it's certain nothing uses it:
     *  - the save is known to have changed nothing ($confirmedUndone: the writer's
     *    NOT_SAVED, or one statement that didn't go through), and
     *  - a check finds no record naming it in {table}.{column}. Its name is new and
     *    random, so a record that does name it is the one the save was for.
     * Otherwise it's kept and listed: the writer's STOP or LEFT_OPEN, a save left
     * open, a lost run lock (no more SQL then), or a check that fails.
     */
    private function dropStoredPicture(
        PDO $target, string $file, string $table, string $column, string $folder, bool $confirmedUndone, PictureTally $tally
    ): void {
        $tally->unstore($file, "its record wasn't saved, so the picture copied for it wasn't kept");
        $keep = static function () use ($tally, $file, $folder): void {
            $tally->errors[] = "Kept {$file} in uploads/{$folder}: Luster couldn't confirm nothing uses it.";
        };
        if (!$confirmedUndone || $this->mustStop()) {
            $keep();
            return;
        }
        try {
            $st = $target->prepare("SELECT 1 FROM `{$table}` WHERE `{$column}` = :file LIMIT 1");
            $st->execute(['file' => $file]);
            $used = $st->fetchColumn() !== false;
        } catch (\Throwable) {
            $keep();
            return;
        }
        if ($used) {
            $keep();
            return;
        }
        $path = $this->uploadedFile($folder, $file);
        if ($path !== null) {
            unlink($path);
        }
    }

    /**
     * A picture's bytes, already checked to be a JPEG, PNG, GIF or WebP, or null and
     * why not.
     *
     * - ZIP mode looks only in the ZIP (ZipImageIndex), and never downloads.
     * - Otherwise each place under the Server Path first. A file there is the one:
     *   it must stay inside the Server Path (realpath), and if it's too big or not a
     *   picture, that's the answer. Then the site address (pictureSite()), at most
     *   FanaticallyImagePlaces::MAX_URL_TRIES requests; a full address saved in
     *   Fanatically is downloaded as it is. A page that isn't a picture, or a 404,
     *   moves on to the next place. A site that doesn't answer at all ends this
     *   picture, and after UNANSWERED_LIMIT in a row Luster stops trying it for the
     *   rest of the import, so a dead old domain can't hold everything up. Any
     *   answer, a 404 included, starts the count again.
     *
     * @return array{0: ?string, 1: string}
     */
    private function findPicture(ImageMigrator $migrator, ImportOptions $options, FanaticallyImagePlaces $where): array
    {
        $shown = self::shown($where);
        if ($where->refused !== null) {
            return [null, "{$shown} can't be used: {$where->refused}"];
        }

        if ($options->imageMode === 'zip') {
            if ($this->zipIndex === null || $this->activeZip === null) {
                return [null, "the ZIP couldn't be opened, so {$shown} wasn't looked for"];
            }
            if ($where->address !== null) {
                return [null, "{$shown} is on another website, and a ZIP import doesn't download"];
            }
            $hit = $this->zipIndex->find($where->zipPlaces(), $where->looseName());
            if ($hit['outcome'] === 'unusable') {
                return [null, "{$shown} wasn't looked for: the ZIP can't be used, because {$this->zipIndex->unusable}. "
                    . 'Upload a ZIP of just your Fanatically images folder'];
            }
            if ($hit['outcome'] === 'ambiguous') {
                return [null, "{$shown} matches {$hit['found']} different files in the ZIP, so Luster didn't guess"];
            }
            if ($hit['index'] === null) {
                return [null, "{$shown} wasn't found in the ZIP"];
            }
            $bytes = $migrator->zipEntryBytes($this->activeZip, $hit['index']);
            if ($bytes === null) {
                return [null, "{$shown} couldn't be read from the ZIP"];
            }

            return $migrator->isImage($bytes) ? [$bytes, ''] : [null, "{$shown} isn't a JPG, PNG, GIF or WebP"];
        }

        $root = trim($options->imagePath);
        if ($where->address === null && $root !== '') {
            foreach ($where->places as $place) {
                $path = self::inImagePath($root, $place);
                if ($path === null) {
                    continue;
                }
                if (ImageMigrator::isOverTheCap($path)) {
                    return [null, "{$shown} is over 10 MB"];
                }
                $bytes = $migrator->localBytes($path);

                return $bytes !== null && $migrator->isImage($bytes)
                    ? [$bytes, '']
                    : [null, "{$shown} isn't a JPG, PNG, GIF or WebP"];
            }
        }

        $urls = [];
        if ($where->address !== null) {
            $urls[] = $where->address;
        } elseif ($this->pictureSite !== '') {
            foreach ($where->urlPlaces() as $place) {
                $urls[] = $this->pictureSite . '/' . implode('/', array_map('rawurlencode', explode('/', $place)));
            }
        }
        if ($urls === []) {
            return [null, $root !== ''
                ? "{$shown} wasn't found in the Server Path, and there's no site address to download it from"
                : "Luster had nowhere to look for {$shown}: no Server Path, site address or ZIP"];
        }

        $last = '';
        foreach ($urls as $url) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (isset($this->stoppedHosts[$host])) {
                return [null, "Luster stopped trying {$host} after it didn't answer " . self::UNANSWERED_LIMIT . ' times in a row'];
            }
            $got = $migrator->download($url);
            if (!$got['answered']) {
                $this->unanswered[$host] = ($this->unanswered[$host] ?? 0) + 1;
                if ($this->unanswered[$host] >= self::UNANSWERED_LIMIT) {
                    $this->stoppedHosts[$host] = true;
                }

                return [null, $got['reason'] === 'refused'
                    ? "{$shown} can't be downloaded: Luster only downloads from public web addresses"
                    : "{$host} didn't answer, so {$shown} couldn't be downloaded"];
            }
            $this->unanswered[$host] = 0;
            if ($got['bytes'] !== null && $migrator->isImage($got['bytes'])) {
                return [$got['bytes'], ''];
            }
            $last = match ($got['reason']) {
                ''          => "{$shown} isn't a JPG, PNG, GIF or WebP",
                'too_big'   => "{$shown} is over 10 MB",
                'status'    => in_array($got['status'], [404, 410], true)
                    ? "{$shown} wasn't found at {$host}"
                    : "{$host} answered {$got['status']} for {$shown}",
                'redirects' => "{$host} redirected {$shown} too many times, or somewhere Luster won't download from",
                default     => "{$shown} couldn't be downloaded from {$host}",
            };
        }

        return [null, $last];
    }

    /** What Fanatically saved, for a picture message: safe to show (PictureLabel), and short. */
    private static function shown(FanaticallyImagePlaces $where): string
    {
        return mb_strimwidth(PictureLabel::of($where->stored), 0, 120, '…');
    }

    /**
     * $place under the Server Path, when it's a file there that really is inside it
     * (realpath, so a link can't lead out). Null otherwise.
     */
    private static function inImagePath(string $root, string $place): ?string
    {
        $rootReal = realpath($root);
        if ($rootReal === false) {
            return null;
        }
        $real = realpath($rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $place));
        if ($real === false || !is_file($real)) {
            return null;
        }

        return str_starts_with($real, rtrim($rootReal, '\\/') . DIRECTORY_SEPARATOR) ? $real : null;
    }

    // -----------------------------------------------------------------------
    // Schema capability detection
    // -----------------------------------------------------------------------

    /**
     * Whether each optional part of the Fanatically database is there: 'present',
     * 'absent', or 'unreadable' when the check itself failed. A failed check is
     * never taken as "absent", which would skip that part's Preview row and Run step
     * without a word. capabilityRefusal() stops the import on any unreadable one,
     * and only then does capabilityFlags() turn the answers into yes/no.
     *
     * @return array<string, 'present'|'absent'|'unreadable'> keyed by self::CAPABILITY_PARTS
     */
    /**
     * Whether a Fanatically table is there: 'present', 'absent' or 'unreadable' (the
     * check itself failed). $table is the prefixed name, made from a checked prefix.
     */
    private function sourceTableState(PDO $source, string $table): string
    {
        try {
            $driver = $source->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $source->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=:t");
                if ($st === false || !$st->execute(['t' => $table])) {
                    return 'unreadable';
                }
                return $st->fetchColumn() !== false ? 'present' : 'absent';
            }
            $st = $source->query("SHOW TABLES LIKE '{$table}'");
            if ($st === false) {
                return 'unreadable';
            }
            return $st->fetchColumn() !== false ? 'present' : 'absent';
        } catch (\Throwable) {
            return 'unreadable';
        }
    }

    private function capabilityStates(PDO $source, string $p): array
    {
        $tableState = fn(string $table): string => $this->sourceTableState($source, $table);

        $columnState = function (string $table, string $column) use ($source): string {
            try {
                $driver = $source->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $st = $source->query("PRAGMA table_info(`{$table}`)");
                    if ($st === false) {
                        return 'unreadable';
                    }
                    foreach ($st->fetchAll() as $row) {
                        if (($row['name'] ?? '') === $column) {
                            return 'present';
                        }
                    }
                    return 'absent';
                }
                if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                    return 'unreadable';
                }
                $st = $source->prepare(
                    'SELECT 1
                     FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = :table
                       AND COLUMN_NAME = :column
                     LIMIT 1'
                );
                if ($st === false || !$st->execute(['table' => $table, 'column' => $column])) {
                    return 'unreadable';
                }
                return $st->fetchColumn() !== false ? 'present' : 'absent';
            } catch (\Throwable) {
                return 'unreadable';
            }
        };

        // Which script a listing came into Fanatically from, and its number there.
        // Without both, the old numbers aren't touched (rebuildOrigins()).
        $origins = $columnState("{$p}listings", 'data_source');
        if ($origins === 'present') {
            $origins = $columnState("{$p}listings", 'ext_listing_id');
        }

        return [
            'listing_categories' => $tableState("{$p}listing_categories"),
            'joined_categories'  => $tableState("{$p}joined_categories"),
            'wishlist'           => $tableState("{$p}wishlist"),
            'kim'                => $tableState("{$p}kim"),
            'adoption'           => $tableState("{$p}adoption_applications"),
            'pending_update'     => $columnState("{$p}members", 'pending_update'),
            'parent_id'          => $columnState("{$p}categories", 'parent_id'),
            'origins'            => $origins,
            'fff_ids'            => $columnState("{$p}listings", 'fansfansfans_id'),
        ];
    }

    /**
     * Why the import can't go on when an optional part couldn't be checked, naming
     * each one, or null when every part was answered.
     *
     * @param array<string, string> $states capabilityStates()
     */
    private static function capabilityRefusal(array $states, string $p): ?string
    {
        $parts = [];
        foreach (self::CAPABILITY_PARTS as $part => $description) {
            if (($states[$part] ?? 'unreadable') === 'unreadable') {
                $parts[] = str_replace('{p}', $p, $description);
            }
        }
        if ($parts === []) {
            return null;
        }
        $last  = array_pop($parts);
        $named = $parts === [] ? $last : implode(', ', $parts) . ' or ' . $last;

        return "Luster couldn't check whether your Fanatically database has {$named}, so it can't tell what there is to import. "
            . 'Check that the connection still works and try again.';
    }

    /**
     * The yes/no answers the import steps read. Only for answers capabilityRefusal()
     * passed: an unreadable part has no yes or no, so it throws.
     *
     * @param array<string, string> $states capabilityStates()
     * @return array{has_listing_categories:bool,has_joined_categories:bool,has_wishlist:bool,has_kim:bool,has_adoption:bool,has_pending_update:bool,no_parent_id:bool,has_origins:bool,has_fff_ids:bool}
     */
    private static function capabilityFlags(array $states): array
    {
        foreach (array_keys(self::CAPABILITY_PARTS) as $part) {
            if (!in_array($states[$part] ?? null, ['present', 'absent'], true)) {
                throw new \LogicException("The {$part} check has no answer; capabilityRefusal() comes first.");
            }
        }

        return [
            'has_listing_categories' => $states['listing_categories'] === 'present',
            'has_joined_categories'  => $states['joined_categories'] === 'present',
            'has_wishlist'           => $states['wishlist'] === 'present',
            'has_kim'                => $states['kim'] === 'present',
            'has_adoption'           => $states['adoption'] === 'present',
            'has_pending_update'     => $states['pending_update'] === 'present',
            'no_parent_id'           => $states['parent_id'] === 'absent',
            'has_origins'            => $states['origins'] === 'present',
            'has_fff_ids'            => $states['fff_ids'] === 'present',
        ];
    }

    // -----------------------------------------------------------------------
    // Category seed / approval-by mapping helpers
    // -----------------------------------------------------------------------

    /**
     * Builds a map of [lowercase_name => {id:int, network:'tfl'|'tafl'}] for all
     * existing TFL and TAFL seed categories in the Luster target.
     *
     * @return array<string,array{id:int,network:string}>
     */
    private function buildSeedNameMap(PDO $target): array
    {
        $map = [];
        try {
            $st = $target->prepare("SELECT id, name, source FROM lstr_categories WHERE source IN ('tfl', 'tafl')");
            $st->execute();
            foreach ($st->fetchAll() as $row) {
                $map[strtolower((string) $row['name'])] = [
                    'id'      => (int) $row['id'],
                    'network' => (string) $row['source'],
                ];
            }
        } catch (\Throwable) {}
        return $map;
    }

    /**
     * Returns a map of [fanatically_category_id => approved_by[]] by looking at
     * which listings use each category via the listing_categories junction.
     *
     * Used to choose TFL vs TAFL seed when a category name matches both.
     *
     * @param array<string,bool> $caps
     * @return array<int,string[]>
     */
    private function buildCategoryApprovedByMap(PDO $source, string $p, array $caps): array
    {
        $map = [];
        if (!$caps['has_listing_categories']) {
            return $map;
        }
        try {
            $st = $source->query(
                "SELECT lc.category_id, l.approved_by
                 FROM `{$p}listing_categories` lc
                 JOIN `{$p}listings` l ON l.id = lc.listing_id"
            );
            foreach ($st ? $st->fetchAll() : [] as $row) {
                $catId     = (int) $row['category_id'];
                $approvedBy = (string) ($row['approved_by'] ?? '');
                $map[$catId][] = $approvedBy;
            }
        } catch (\Throwable) {}
        return $map;
    }

    /**
     * Attempts to resolve a seed category ID from the approved_by context.
     * Returns null when the context is ambiguous or no match.
     *
     * @param array{id:int,network:string} $seedInfo
     * @param string[]                     $approvedBys  approved_by values from linked listings
     * @param array<string,int>            $existing     existing category name→id map
     */
    private function resolveSeedId(array $seedInfo, array $approvedBys, array $existing, string $nameLower): ?int
    {
        if (empty($approvedBys)) {
            return null; // no context — create as custom
        }

        $approvedBys = array_unique($approvedBys);
        // Normalise: '' and 'tfl' → tfl; 'afl' → tafl
        $networks = array_map(function (string $ab): string {
            return match ($ab) {
                'tfl'  => 'tfl',
                'afl'  => 'tafl',
                default => '', // blank or unknown
            };
        }, $approvedBys);
        $networks = array_unique(array_filter($networks));

        if (count($networks) !== 1) {
            return null; // mixed or all-blank — ambiguous; import as custom
        }

        $network = reset($networks);
        if ($seedInfo['network'] === $network) {
            return $seedInfo['id'];
        }

        // Seed is for the other network — check if there's a matching row
        $altKey = $network . ':' . $nameLower;
        return $existing[$altKey] ?? null;
    }

    /**
     * Which Luster category a Fanatically category goes into, before anything is
     * written. runCategories() acts on it, and the preview guesses with it, so
     * the two can't drift apart:
     *
     *  1. 'record': the one this site's import record points at, if it's there.
     *  2. 'seed': an official TFL/TAFL category. Those are shared: any number of
     *     records can point at one, and one never blocks another.
     *  3. 'claim': a custom category with this name that no record holds (R4).
     *     Two with one name from one site stay two, and so do two from two
     *     sites. The caller marks it held once it's claimed.
     *  4. 'new': a new custom category.
     *
     * @param array<string, array{target_id: int}>        $mine         this site's category records
     * @param array<int, array{source: string}>           $info         Luster's categories
     * @param array<string, array{id:int, network:string}> $seedNames
     * @param list<string>                                $approvedBys  approved_by of the listings in it
     * @param array<string,int>                           $existing     "source:name" and "any:name" => id
     * @param array<string,int>                           $customByName lowercased custom name => id
     * @param array<int,true>                             $held         categories a record holds
     * @return array{0: 'record'|'seed'|'claim'|'new', 1: ?int}
     */
    private function categoryTarget(
        int $srcId, string $nameLower, array $mine, array $info, array $seedNames, array $approvedBys,
        array $existing, array $customByName, array $held
    ): array {
        $recorded = $mine[ImportRecordRepo::key((string) $srcId)]['target_id'] ?? null;
        if ($recorded !== null && isset($info[$recorded])) {
            return ['record', $recorded];
        }
        $seedId = isset($seedNames[$nameLower])
            ? $this->resolveSeedId($seedNames[$nameLower], $approvedBys, $existing, $nameLower)
            : null;
        if ($seedId !== null && isset($info[$seedId]) && $info[$seedId]['source'] !== 'custom') {
            return ['seed', $seedId];
        }
        [$claimId] = self::claimable(isset($customByName[$nameLower]) ? [$customByName[$nameLower]] : [], $held);
        return $claimId !== null ? ['claim', $claimId] : ['new', null];
    }

    // -----------------------------------------------------------------------
    // DDL helpers (shared with ListingAdminImportSource pattern)
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Custom fields and member storage
    // -----------------------------------------------------------------------

    /**
     * Works out every source listing's custom-field names before anything is
     * written (see planCustomFields()).
     *
     * First, each source listing is matched to the Luster listing it will go into
     * (planListingMatches()), including the address changes runListings() makes
     * as it goes: a listing an earlier row creates, and (Overwrite only) an
     * existing listing's new address. The names earlier imports gave
     * (storedFieldMaps()) only count while their import record still points at
     * that Luster listing.
     *
     * Then each listing's fields are named. A field can't take a name that Luster
     * listing already has, a name kept for a field that's gone from Fanatically,
     * or a name that belongs to another source listing going into the same Luster
     * listing: everything those listings have on record is reserved up front, so
     * the order of the rows doesn't matter, plus whatever earlier rows were given.
     *
     * The third value is an error (FIELD_NAMES_UNREADABLE) when the names Luster
     * already has couldn't be read; there are no plans then, and nothing may be
     * imported, because names chosen without them could take another field's column.
     *
     * $index is the same existingListingIndex() copy runListings() gets, and
     * where each listing goes is planListingMatches()'s answer, returned fourth
     * so runListings() follows the very same plan. A listing it refuses gets no
     * field plan, so every later step leaves it alone.
     *
     * @param array<string,mixed> $index existingListingIndex()
     * @return array{0: array<int, array<string,mixed>>, 1: list<string>, 2: string|null, 3: array<int, array<string,mixed>>, 4: list<array<string,mixed>>}
     *         plans keyed by source listing id, notes, error, listing matches, and the
     *         Fanatically listings they were all worked out from (empty with an error)
     */
    private function readCustomFieldPlans(PDO $source, PDO $target, string $p, ImportOptions $options, array $index): array
    {
        // Without the listings there's nothing to plan from; carrying on would
        // import them later without their fields and drop their members' answers.
        try {
            $st = $source->query("SELECT * FROM `{$p}listings` ORDER BY id ASC");
            if ($st === false) {
                return [[], [], self::SOURCE_LISTINGS_UNREADABLE, [], []];
            }
            $rows = $st->fetchAll();
        } catch (\Throwable) {
            return [[], [], self::SOURCE_LISTINGS_UNREADABLE, [], []];
        }

        [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));
        $overwrite  = $options->conflictStrategy !== 'skip';
        // This site's own records, and the shared ones earlier imports left only
        // when the admin says they came from this site.
        $storedMaps = $this->storedFieldMaps($target, $this->listingRefSource());
        $legacyMaps = $options->fnMatchEarlier ? $this->storedFieldMaps($target, FanaticallySourceKey::LEGACY_SOURCE) : [];
        if ($storedMaps === null || $legacyMaps === null) {
            return [[], [], self::FIELD_NAMES_UNREADABLE, [], []];
        }

        $matches = $this->planListingMatches($rows, $index, $overwrite);

        // 1. Where each source listing goes, and what it has on record there.
        $listings  = [];
        $destNames = []; // Luster listing id => field names it already has
        $onRecord  = []; // Luster listing id => stored name => source listing ids holding it
        foreach ($rows as $row) {
            $srcId = (int) ($row['id'] ?? 0);
            $label = trim((string) ($row['title'] ?? '')) ?: trim((string) ($row['subject'] ?? '')) ?: "listing #{$srcId}";

            // Below 0: a listing runListings() creates. Null: not imported.
            $destId = $matches[$srcId]['dest'] ?? null;
            if ($destId === null) {
                continue;
            }
            if ($destId > 0 && !isset($destNames[$destId])) {
                $destNames[$destId] = $this->destinationFieldNames(
                    $target, $destId, $index['dbtables'][$destId] ?? '', $regTable, $pkCol, $isOwned
                );
                if ($destNames[$destId] === null) {
                    return [[], [], self::FIELD_NAMES_UNREADABLE, [], []];
                }
            }

            // A claimed shared record's names are kept, and go onto this site's
            // record when runListings() writes it.
            $claimed = $matches[$srcId]['via'] === 'legacy';
            $stored  = ($claimed ? $legacyMaps : $storedMaps)[$srcId] ?? null;
            $map     = $stored !== null && $stored['listing_id'] === $destId ? $stored['map'] : [];
            if ($claimed) {
                $matches[$srcId]['claimMap'] = $map;
            }
            foreach ($map as $name) {
                $onRecord[$destId][$name][] = $srcId;
            }

            $defs = [];
            $note = null;
            $json = trim((string) ($row['custom_fields'] ?? ''));
            if ($json !== '' && $json !== 'null') {
                $decoded = json_decode($json, true);
                if (is_array($decoded)) {
                    $defs = $decoded;
                } else {
                    $note = "{$label}: its list of custom fields couldn't be read, so none of its fields were imported.";
                }
            }

            $listings[] = ['srcId' => $srcId, 'label' => $label, 'destId' => $destId, 'map' => $map, 'defs' => $defs, 'note' => $note,
                           'owners' => $this->parsePreviousOwners($row, $label)];
        }

        // 2. Name each listing's fields.
        $plans   = [];
        $notes   = [];
        $claimed = []; // Luster listing id => names earlier rows in this import were given
        foreach ($listings as $listing) {
            $destId = $listing['destId'];
            $others = $claimed[$destId] ?? [];
            foreach ($onRecord[$destId] ?? [] as $name => $holders) {
                if (array_diff($holders, [$listing['srcId']]) !== []) {
                    $others[$name] = true;
                }
            }

            [$plan, $planNotes] = $this->planCustomFields(
                $listing['defs'], $listing['label'], $listing['map'], $destNames[$destId] ?? [], $others
            );
            foreach ([$plan['bySource'], $plan['retained']] as $names) {
                foreach ($names as $name) {
                    $claimed[$destId][$name] = true;
                }
            }
            // Where it goes (an existing id, or a placeholder below 0 for a listing
            // the import creates) and its previous owners, for importPreviousOwners().
            $plans[$listing['srcId']] = $plan + ['destination' => $destId, 'previousOwners' => $listing['owners']];
            if ($listing['note'] !== null) {
                $notes[] = $listing['note'];
            }
            $notes = array_merge($notes, $planNotes);
        }

        return [$plans, $notes, null, $matches, $rows];
    }

    /**
     * The source-field → Luster-field names each earlier import gave a listing's
     * custom fields, keyed by Fanatically listing id, with the Luster listing the
     * import record points at. Kept with the listing's import record
     * (lstr_listing_external_refs.metadata_json, 'field_map'), so a repeat import
     * gives every field the same name again even if the fields were reordered or
     * a new one now clashes. Source names come back as strings. Empty when
     * there's nothing stored (or nowhere to store it: no metadata_json before
     * Migration 91). Null when the names are there but couldn't be read: planning
     * without them would hand their columns to other fields.
     *
     * @return array<int, array{listing_id: int, map: array<string,string>}>|null
     */
    private function storedFieldMaps(PDO $target, string $refSource): ?array
    {
        if (!$this->refsHaveMetadata($target)) {
            return [];
        }

        $maps = [];
        try {
            $st = $target->prepare(
                'SELECT external_id, listing_id, metadata_json FROM lstr_listing_external_refs
                  WHERE source = :src AND metadata_json IS NOT NULL'
            );
            $st->execute(['src' => $refSource]);
            foreach ($st->fetchAll() as $row) {
                $meta = json_decode((string) $row['metadata_json'], true);
                if (!is_array($meta) || !is_array($meta['field_map'] ?? null)) {
                    continue;
                }
                $map = [];
                foreach ($meta['field_map'] as $sourceName => $name) {
                    if (is_string($name)) {
                        $map[(string) $sourceName] = $name;
                    }
                }
                $maps[(int) $row['external_id']] = ['listing_id' => (int) $row['listing_id'], 'map' => $map];
            }
        } catch (\Throwable) {
            return null;
        }
        return $maps;
    }

    /**
     * The field names a Luster listing already has: its field definitions, and
     * its member table's field columns when that table is a real member table.
     * Null when its field definitions or its table's columns couldn't be read.
     *
     * @return array<string,true>|null
     */
    private function destinationFieldNames(
        PDO $target, int $listingId, string $dbtable, string $regTable, string $pkCol, bool $isOwned
    ): ?array {
        $names = [];
        try {
            $infoCol = $isOwned ? 'additional' : 'additional_info';
            $st      = $target->prepare("SELECT {$infoCol} FROM `{$regTable}` WHERE {$pkCol} = :id");
            $st->execute(['id' => $listingId]);
            foreach (array_keys($this->parseFieldDefinitions((string) ($st->fetchColumn() ?: ''), $isOwned)) as $name) {
                $names[strtolower((string) $name)] = true;
            }
        } catch (\Throwable) {
            return null;
        }

        $table = $isOwned ? $dbtable : $dbtable . 'members';
        try {
            $columns = $dbtable !== '' && !$this->isProtectedTableName($table) ? $this->memberTableColumns($target, $table) : null;
        } catch (\Throwable) {
            return null;
        }
        if ($columns !== null && $this->looksLikeMemberTable($columns, $isOwned)) {
            foreach (array_keys($columns) as $column) {
                $column = (string) $column;
                if (!$isOwned) {
                    if (!str_starts_with($column, 'additional_')) {
                        continue;
                    }
                    $column = substr($column, strlen('additional_'));
                }
                $names[$column] = true;
            }
        }
        return $names;
    }

    /**
     * Gives each of one listing's Fanatically custom fields a Luster field name,
     * once, so the member table, the field definitions, member values and queued
     * updates all agree.
     *
     * A field an earlier import already named ($stored) keeps that name, so
     * reordering fields or adding one that clashes can't move values into
     * another field's column. A stored name whose field is gone from Fanatically
     * is kept as well ('retained'), with its column and values, so a new field
     * can never take it over. Every other field is named in source order: its
     * name cleaned to letters/numbers/underscores, a leading "additional_"
     * dropped (Luster reads that prefix as its own and would lose the value), cut
     * to FIELD_NAME_MAX, and given a _2, _3... suffix when the name is reserved
     * (RESERVED_FIELD_NAMES), already in the Luster listing ($destinationNames),
     * kept for a removed field, or taken by another field here or by another
     * source listing going into the same Luster listing ($claimedElsewhere).
     * Each rename, and every entry that couldn't be used, is reported.
     *
     * Source names travel in a list, never as array keys to iterate: PHP turns
     * a numeric key such as "123" into an integer.
     *
     * @param array<int|string, mixed> $defs             Fanatically custom_fields entries
     * @param array<string,string>     $stored           source field name => name an earlier import gave it
     * @param array<string,true>       $destinationNames names the Luster listing already has
     * @param array<string,true>       $claimedElsewhere names other source listings going into it were given
     * @return array{0: array{label: string, fields: list<array{source: string, name: string, def: array<string,mixed>}>, bySource: array<string,string>, retained: array<string,string>}, 1: list<string>}
     */
    private function planCustomFields(
        array $defs, string $label, array $stored = [], array $destinationNames = [], array $claimedElsewhere = []
    ): array {
        $reserved = array_flip(self::RESERVED_FIELD_NAMES);
        $notes    = [];

        // 1. The usable entries, in source order.
        $entries = []; // list<array{source: string, def: array<string,mixed>, base: string}>
        $seen    = []; // source name => true
        foreach (array_values($defs) as $i => $def) {
            if (!is_array($def)) {
                $notes[] = "{$label}: custom field entry #" . ($i + 1) . " couldn't be read, so it was left out.";
                continue;
            }
            $sourceName = trim((string) ($def['name'] ?? ''));
            if ($sourceName === '') {
                $notes[] = "{$label}: custom field entry #" . ($i + 1) . " has no name, so it was left out.";
                continue;
            }
            if (isset($seen[$sourceName])) {
                $notes[] = "{$label}: there are two fields called \"{$sourceName}\", so only the first one was kept.";
                continue;
            }

            $base = $this->sanitizeFieldName($sourceName);
            while (str_starts_with($base, 'additional_')) {
                $base = substr($base, strlen('additional_'));
            }
            $base = trim(substr($base, 0, self::FIELD_NAME_MAX), '_');
            if ($base === '') {
                $notes[] = "{$label}: the field \"{$sourceName}\" has no letters or numbers to name it by, so it was left out.";
                continue;
            }
            $seen[$sourceName] = true;
            $entries[]         = ['source' => $sourceName, 'def' => $def, 'base' => $base];
        }

        // 2. Names an earlier import gave these fields come first, so they stay put
        //    (unless another source listing going into the same listing has it).
        $taken = $claimedElsewhere; // name => true
        $names = [];                // entry index => name
        foreach ($entries as $i => $entry) {
            $name = $stored[$entry['source']] ?? null;
            if (is_string($name) && $this->isUsableFieldName($name) && !isset($taken[$name])) {
                $taken[$name] = true;
                $names[$i]    = $name;
            }
        }

        // 3. A field that's gone from Fanatically keeps its name, so its column and
        //    values are never handed to a new field.
        $retained = [];
        foreach ($stored as $sourceName => $name) {
            $sourceName = (string) $sourceName;
            if (!isset($seen[$sourceName]) && is_string($name) && $this->isUsableFieldName($name)) {
                $retained[$sourceName] = $name;
                $taken[$name]          = true;
            }
        }

        // 4. Everything else gets its cleaned name, or the next free suffix.
        foreach ($entries as $i => $entry) {
            if (isset($names[$i])) {
                continue;
            }
            $base = $entry['base'];
            $name = $base;
            $n    = 2;
            while (isset($reserved[$name]) || isset($taken[$name]) || isset($destinationNames[$name])) {
                $suffix = '_' . $n++;
                $name   = rtrim(substr($base, 0, self::FIELD_NAME_MAX - strlen($suffix)), '_') . $suffix;
            }
            $taken[$name] = true;
            $names[$i]    = $name;
        }

        $byName   = array_flip($names); // name => entry index
        $fields   = [];
        $bySource = [];
        foreach ($entries as $i => $entry) {
            $sourceName = $entry['source'];
            $name       = $names[$i];
            $base       = $entry['base'];
            $fields[]   = ['source' => $sourceName, 'name' => $name, 'def' => $entry['def']];
            $bySource[$sourceName] = $name;

            $plain = $this->sanitizeFieldName($sourceName);
            if ($name === $plain) {
                continue;
            }
            $why = match (true) {
                ($stored[$sourceName] ?? null) === $name
                    => "that's the name an earlier import gave it",
                $name === $base && str_starts_with($plain, 'additional_')
                    => 'Luster keeps "additional_" for its own use',
                $name === $base
                    => 'Luster field names can be at most ' . self::FIELD_NAME_MAX . ' characters',
                isset($reserved[$base])
                    => "\"{$base}\" is already part of every member's details",
                isset($byName[$base])
                    => "another field already uses \"{$base}\"",
                in_array($base, $retained, true)
                    => "an earlier import used \"{$base}\" for a field that's no longer in Fanatically",
                isset($claimedElsewhere[$base])
                    => "another Fanatically listing going into the same Luster listing already uses \"{$base}\"",
                isset($destinationNames[$base])
                    => "the listing in Luster already has a field called \"{$base}\"",
                default
                    => "another field already uses \"{$base}\"",
            };
            $notes[] = "{$label}: the field \"{$sourceName}\" is saved as \"{$name}\" because {$why}.";
        }

        return [['label' => $label, 'fields' => $fields, 'bySource' => $bySource, 'retained' => $retained], $notes];
    }

    /** A name planCustomFields() could have produced: safe to reuse from storage. */
    private function isUsableFieldName(string $name): bool
    {
        return preg_match('/^[a-z0-9_]+$/', $name) === 1
            && strlen($name) <= self::FIELD_NAME_MAX
            && !str_starts_with($name, 'additional_')
            && !in_array($name, self::RESERVED_FIELD_NAMES, true);
    }

    /**
     * The member-table column for a source field name, using the listing's field
     * plan: an exact match first (a current field, then one kept for a field
     * that's gone from Fanatically), then a field whose cleaned name matches when
     * exactly one of all of them does (stored values sometimes differ from the
     * field definition in spacing or capitals). Null when there's no such field.
     *
     * @param array<string,mixed> $plan
     */
    private function plannedFieldColumn(array $plan, string $sourceName, bool $isOwned): ?string
    {
        // An answer saved under a field that's gone from Fanatically still belongs
        // to that field: Fanatically renames a field's definition without touching
        // the answers members already gave. It goes to the field's own kept column
        // (or is left out and counted when that column is gone), never to the new
        // field whose name happens to clean up the same.
        $retained = $plan['retained'] ?? [];
        $name     = $plan['bySource'][$sourceName] ?? $plan['bySource'][trim($sourceName)]
            ?? $retained[$sourceName] ?? $retained[trim($sourceName)]
            ?? null;
        if ($name === null) {
            $wanted     = $this->sanitizeFieldName($sourceName);
            $candidates = array_map(static fn(array $f): array => [$f['source'], $f['name']], $plan['fields'] ?? []);
            foreach ($retained as $retainedSource => $retainedName) {
                $candidates[] = [(string) $retainedSource, $retainedName];
            }
            $matches = array_values(array_filter(
                $candidates,
                fn(array $c): bool => $wanted !== '' && $this->sanitizeFieldName($c[0]) === $wanted,
            ));
            $name = count($matches) === 1 ? $matches[0][1] : null;
        }

        if ($name === null) {
            return null;
        }
        return $isOwned ? $name : 'additional_' . $name;
    }

    /**
     * Makes sure every imported listing has somewhere to keep members before any
     * member is written, whether or not it has members (or Members is ticked):
     *  - a listing created by this import gets a member table with its planned
     *    field columns, plus its field definitions;
     *  - a listing updated by Overwrite gets any missing table or field columns
     *    added, and any missing field definitions;
     *  - a listing that was already in Luster and kept under Skip isn't changed
     *    at all; its existing table and columns are just looked up.
     * Fanatically listings that share an address go into one Luster listing, so
     * they're set up together with all of their fields. A Luster listing this
     * import created gets every one of their fields, even when the later source
     * listings were kept (Skip) because the first one had just created it.
     * A failure only affects that one Luster listing and is reported.
     *
     * @param array<int,int>                 $listingIdMap
     * @param array<int,string>              $listingDbtables
     * @param array<int,string>              $listingOutcomes 'created' | 'updated' | 'kept'
     * @param array<int,array<string,mixed>> $plans
     * @return array{storage: array<int,array<string,mixed>>, warnings: list<string>, errors: list<string>}
     */
    private function provisionMemberStorage(
        PDO $target, string $targetSchema,
        array $listingIdMap, array $listingDbtables, array $listingOutcomes, array $plans
    ): array {
        [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($targetSchema);

        $storage  = [];
        $warnings = [];
        $errors   = [];

        // Source listings by the Luster listing they went into.
        $groups = [];
        foreach ($listingIdMap as $srcId => $newId) {
            $groups[$newId][] = (int) $srcId;
        }

        foreach ($groups as $newId => $srcIds) {
            $plansHere = [];
            $labels    = [];
            $outcomes  = [];
            $dbtable   = null;
            foreach ($srcIds as $srcId) {
                $plansHere[$srcId] = $plans[$srcId] ?? ['label' => "listing #{$srcId}", 'fields' => [], 'bySource' => [], 'retained' => []];
                $labels[]          = (string) $plansHere[$srcId]['label'];
                $outcomes[]        = $listingOutcomes[$srcId] ?? 'kept';
                $dbtable         ??= $listingDbtables[$srcId] ?? null;
            }
            $outcome = in_array('created', $outcomes, true) ? 'created' : (in_array('updated', $outcomes, true) ? 'updated' : 'kept');

            $result = $this->provisionListingStorage(
                $target, $isOwned, $regTable, $pkCol, (int) $newId, $dbtable, $outcome,
                implode(' / ', array_unique($labels)), $plansHere
            );
            $warnings = array_merge($warnings, $result['warnings']);
            $errors   = array_merge($errors, $result['errors']);

            foreach ($srcIds as $srcId) {
                $storage[$srcId] = $result['entry'] + ['plan' => $plansHere[$srcId]];
            }
        }

        return ['storage' => $storage, 'warnings' => $warnings, 'errors' => $errors];
    }

    /**
     * provisionMemberStorage() for one Luster listing and the source listings
     * going into it ($plans, keyed by source listing id).
     *
     * Their field names are saved with their import records (saveFieldMap())
     * before any column is created, and the listing is only set up once that
     * worked. Otherwise a repeat import would find columns it has no record of,
     * treat them as the listing's own and give the same fields new names.
     *
     * @param array<int,array<string,mixed>> $plans
     * @return array{entry: array{table: string, columns: array<string,true>, usable: bool, reason: string}, warnings: list<string>, errors: list<string>}
     */
    private function provisionListingStorage(
        PDO $target, bool $isOwned, string $regTable, string $pkCol,
        int $newId, ?string $dbtable, string $outcome, string $label, array $plans
    ): array {
        $entry = ['table' => '', 'columns' => [], 'usable' => false, 'reason' => ''];

        if ($dbtable === null) {
            $dtCol = $isOwned ? 'dbtable' : 'dbprefix';
            try {
                $st = $target->prepare("SELECT {$dtCol} FROM `{$regTable}` WHERE {$pkCol}=:id");
                $st->execute(['id' => $newId]);
                $dbtable = (string) ($st->fetchColumn() ?: '');
            } catch (\Throwable) {
                $dbtable = '';
            }
        }
        $warnings = [];
        $decision = $this->storageDecision($target, $isOwned, $dbtable, $outcome, $label, $plans);
        $entry    = $decision['entry'];
        if ($decision['setup'] === 'none') {
            return ['entry' => $entry, 'warnings' => $decision['warnings'], 'errors' => $decision['errors']];
        }
        try {
            if ($decision['setup'] === 'unread') {
                throw $decision['failure'];
            }
            $table   = $entry['table'];
            $columns = $decision['columns'];
            $wanted  = $decision['wanted'];

            // The names first: nothing is created (or written) that the next import
            // couldn't recognise as this import's own.
            foreach ($plans as $srcId => $plan) {
                if (!$this->saveFieldMap($target, (int) $srcId, $newId, $plan)) {
                    $entry['reason'] = "Luster couldn't save which of the listing's fields is which";
                    return ['entry' => $entry, 'warnings' => [],
                            'errors' => ["{$label}: Luster couldn't save which of its custom fields is which, so nothing was changed and its members weren't imported. Import again to try once more."]];
                }
            }

            if ($decision['setup'] === 'kept') {
                // Nothing in the listing changes; its names are remembered (above),
                // so a later Overwrite gives its fields the same ones.
                $entry['columns'] = $columns;
                $entry['usable']  = true;
                return ['entry' => $entry, 'warnings' => [], 'errors' => []];
            }

            if ($decision['setup'] === 'create') {
                $this->createMemberTable($target, $table, $wanted, $isOwned);
            } else {
                $this->addMemberColumns($target, $table, array_values(array_diff($wanted, array_keys($columns))));
            }
            $entry['columns'] = $this->memberTableColumns($target, $table) ?? [];
            $entry['usable']  = $entry['columns'] !== [];
            if (!$entry['usable']) {
                $entry['reason'] = "The listing's member table couldn't be read after it was set up";
            }
        } catch (\Throwable $e) {
            $entry['reason'] = "The listing's member table couldn't be set up";
            return ['entry' => $entry, 'warnings' => [],
                    'errors' => ["{$label}: its member table couldn't be set up (" . ImportError::detail($e) . "), so its members weren't imported."]];
        }

        if (!$this->persistCustomFieldDefinitions($target, $newId, $isOwned, $decision['fields'])) {
            $warnings[] = "{$label}: its custom field definitions couldn't be saved. The fields' columns are there; add them on the listing's Fields page.";
        }

        return ['entry' => $entry, 'warnings' => $warnings, 'errors' => []];
    }

    /**
     * What provisionListingStorage() does for one Luster listing, worked out without
     * changing anything, so the Preview walk (walkMemberStorage()) asks the very same
     * question. Its member table ('table'), and either why its members can't go there
     * ('setup' none, with the warning or error the results give) or the set-up it
     * needs: 'kept' (Skip on a listing that has its table: nothing changes), 'create'
     * (a new table with its field columns) or 'alter' (the field columns it's missing).
     * 'unread' when the table's columns couldn't be read ('failure' says why). Never
     * alters, or writes members into, a table that isn't this listing's member table:
     * one of Luster's own, one that already existed for a brand-new listing, or one
     * that isn't shaped like a member table.
     *
     * @param array<int,array<string,mixed>> $plans the field plans of the Fanatically listings going there
     * @return array{entry: array{table: string, columns: array<string,true>, usable: bool, reason: string, dbprefix?: string},
     *               setup: 'none'|'unread'|'kept'|'create'|'alter', columns: array<string,true>|null, wanted: list<string>,
     *               fields: list<array<string,mixed>>, warnings: list<string>, errors: list<string>, failure: ?\Throwable}
     *         'columns' are the table's now (null: it isn't there), 'wanted' the field columns it should have
     */
    private function storageDecision(PDO $target, bool $isOwned, string $dbtable, string $outcome, string $label, array $plans): array
    {
        $entry   = ['table' => '', 'columns' => [], 'usable' => false, 'reason' => ''];
        $refused = static fn(array $entry, array $warnings, array $errors, ?\Throwable $failure = null): array => [
            'entry' => $entry, 'setup' => $failure === null ? 'none' : 'unread', 'columns' => null, 'wanted' => [], 'fields' => [],
            'warnings' => $warnings, 'errors' => $errors, 'failure' => $failure,
        ];

        if ($dbtable === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $dbtable)) {
            $entry['reason'] = "The listing has no usable member table name in Luster";
            return $refused($entry, ["{$label}: it has no usable member table name in Luster, so its members weren't imported."], []);
        }

        $fields = [];
        foreach ($plans as $plan) {
            $fields = array_merge($fields, $plan['fields']);
        }

        // enth_ schema: MemberRepo reads {dbprefix}members, with additional_ columns.
        $table             = $isOwned ? $dbtable : $dbtable . 'members';
        $entry['table']    = $table;
        // What the registry calls it, for the address clean-up (MemberRepo's own name).
        $entry['dbprefix'] = $dbtable;
        $wanted            = array_map(
            static fn(array $f): string => $isOwned ? $f['name'] : 'additional_' . $f['name'],
            $fields,
        );

        if ($this->isProtectedTableName($table)) {
            $entry['reason'] = "The listing points at {$table}, which is one of Luster's own tables";
            return $refused($entry, [], ["{$label}: it points at {$table}, which is one of Luster's own tables, so nothing was changed and its members weren't imported."]);
        }

        try {
            $columns = $this->memberTableColumns($target, $table);
        } catch (\Throwable $e) {
            return $refused($entry, [], [], $e);
        }

        $refusal = null;
        if ($columns !== null && $outcome === 'created') {
            $refusal = "a table called {$table} already exists";
        } elseif ($columns !== null && !$this->looksLikeMemberTable($columns, $isOwned)) {
            $refusal = "its table {$table} doesn't look like a member table";
        }
        if ($refusal !== null) {
            $entry['reason'] = ucfirst($refusal);
            return $refused($entry, [], ["{$label}: {$refusal}, so nothing was changed and its members weren't imported."]);
        }

        if ($outcome === 'kept' && $columns === null) {
            $entry['reason'] = 'The listing was already in Luster and was left as it is (Skip), but it has no member table';
            return $refused($entry, ["{$label}: it was already in Luster and was left as it is (Skip), but it has no member table, so its members weren't imported."], []);
        }

        return [
            'entry'    => $entry,
            'setup'    => $outcome === 'kept' ? 'kept' : ($columns === null ? 'create' : 'alter'),
            'columns'  => $columns,
            'wanted'   => $wanted,
            'fields'   => $fields,
            'warnings' => [],
            'errors'   => [],
            'failure'  => null,
        ];
    }

    /**
     * True when some source listing has custom fields but Luster has nowhere to
     * remember their names: no metadata_json, which Migration 91 adds.
     *
     * @param array<int,array<string,mixed>> $plans
     */
    private function fieldNamesCantBeKept(PDO $target, array $plans): bool
    {
        foreach ($plans as $plan) {
            if ($plan['fields'] !== []) {
                return !$this->refsHaveMetadata($target);
            }
        }
        return false;
    }

    /**
     * Stores the names this import gave a source listing's custom fields with
     * its import record (lstr_listing_external_refs.metadata_json 'field_map'),
     * so the next import reuses them: the plan's fields plus the names kept for
     * fields that are gone from Fanatically. It replaces what was there, so a map
     * an earlier import left for another Luster listing is cleared, even when the
     * listing has no fields now.
     *
     * The names are only saved on a record that points at $listingId, the Luster
     * listing they're for. A record still naming another listing (moving it
     * failed) keeps that listing's names untouched.
     *
     * Returns whether the names are safely stored on this listing's record: it
     * reads them back after writing. With nothing to store it's true; with names
     * to store and no import record, a record for another listing, or no
     * metadata_json column (Migration 91) it's false.
     *
     * @param array<string,mixed> $plan
     */
    private function saveFieldMap(PDO $target, int $srcId, int $listingId, array $plan): bool
    {
        $map = [];
        foreach ($plan['retained'] ?? [] as $sourceName => $name) {
            $map[(string) $sourceName] = $name;
        }
        foreach ($plan['fields'] as $field) {
            $map[$field['source']] = $field['name'];
        }

        if (!$this->refsHaveMetadata($target)) {
            return $map === [];
        }

        $refSource = $this->listingRefSource();
        $read = static function () use ($target, $srcId, $refSource): array|false {
            $st = $target->prepare(
                'SELECT listing_id, metadata_json FROM lstr_listing_external_refs WHERE source = :src AND external_id = :eid'
            );
            $st->execute(['src' => $refSource, 'eid' => (string) $srcId]);
            return $st->fetch(PDO::FETCH_ASSOC);
        };

        try {
            $record = $read();
            if ($record === false || (int) $record['listing_id'] !== $listingId) {
                return $map === []; // no record for this listing to keep the names with
            }
            $meta = json_decode((string) ($record['metadata_json'] ?? ''), true);
            $meta = is_array($meta) ? $meta : [];
            if ($map === [] && !array_key_exists('field_map', $meta)) {
                return true;
            }
            unset($meta['field_map']);
            if ($map !== []) {
                $meta['field_map'] = $map;
            }

            $target->prepare(
                'UPDATE lstr_listing_external_refs SET metadata_json = :meta
                  WHERE source = :src AND external_id = :eid AND listing_id = :lid'
            )->execute(['meta' => $this->encodeRefMetadata($meta), 'src' => $refSource, 'eid' => (string) $srcId, 'lid' => $listingId]);

            $saved = $read();
            if ($saved === false || (int) $saved['listing_id'] !== $listingId) {
                return false;
            }
            $savedMeta = json_decode((string) ($saved['metadata_json'] ?? ''), true);
            $savedMap  = is_array($savedMeta) && is_array($savedMeta['field_map'] ?? null) ? $savedMeta['field_map'] : [];
            return $this->sameFieldMap($savedMap, $map);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether two source → Luster field-name maps hold the same names (keys that
     * look like numbers come back from JSON as integers).
     *
     * @param array<int|string,mixed> $a
     * @param array<int|string,mixed> $b
     */
    private function sameFieldMap(array $a, array $b): bool
    {
        $normalize = static function (array $map): array {
            $out = [];
            foreach ($map as $sourceName => $name) {
                $out[(string) $sourceName] = $name;
            }
            ksort($out, SORT_STRING);
            return $out;
        };
        return $normalize($a) === $normalize($b);
    }

    /**
     * metadata_json for an import record, or null when there's nothing to keep.
     * field_map is always written as an object, so a source field called "0"
     * stays a name.
     *
     * @param array<string,mixed> $meta
     */
    private function encodeRefMetadata(array $meta): ?string
    {
        if ($meta === []) {
            return null;
        }
        if (is_array($meta['field_map'] ?? null)) {
            $meta['field_map'] = (object) $meta['field_map'];
        }
        return json_encode($meta);
    }

    /**
     * What planListingMatches() matches with, read once per preview or import,
     * before anything is written, so the field plans and runListings() follow the
     * same plan:
     *
     *  - 'urls': every Luster listing at each address (addressKey()). All of
     *    them, never just the last one read, so two at one address are seen.
     *  - 'byRecord': this site's own import records ('fanatically:<key>'),
     *    Fanatically listing id => Luster listing.
     *  - 'byLegacy': the shared 'fanatically' records earlier imports left, only
     *    when $matchEarlier (the admin says they came from this site).
     *  - 'dbtables' and 'titles': every listing's member table and name.
     *
     * Records only count while their Luster listing exists, so a deleted listing
     * doesn't absorb a re-imported one. Throws when a read fails: an empty index
     * would make every listing look new.
     *
     * @return array{urls: array<string, list<int>>, byRecord: array<string,int>, byLegacy: array<string,int>, dbtables: array<int,string>, titles: array<int,string>}
     */
    private function existingListingIndex(PDO $target, string $regTable, string $pkCol, bool $isOwned, bool $matchEarlier): array
    {
        $urls     = [];
        $dbtables = [];
        $titles   = [];
        $dtCol    = $isOwned ? 'dbtable' : 'dbprefix';
        $titleCol = $isOwned ? 'title' : 'name';
        $stmt     = $target->query("SELECT {$pkCol}, url, {$dtCol}, {$titleCol} FROM `{$regTable}`");
        if ($stmt === false) {
            throw new ImportFailure("Couldn't read {$regTable}.");
        }
        foreach ($stmt->fetchAll() as $row) {
            $rid     = (int) $row[$pkCol];
            $address = self::addressKey((string) $row['url']);
            if ($address !== '') {
                $urls[$address][] = $rid;
            }
            $dbtables[$rid] = (string) $row[$dtCol];
            $titles[$rid]   = (string) $row[$titleCol];
        }

        return [
            'urls'     => $urls,
            'byRecord' => $this->readListingRecords($target, $this->listingRefSource(), $dbtables),
            'byLegacy' => $matchEarlier ? $this->readListingRecords($target, FanaticallySourceKey::LEGACY_SOURCE, $dbtables) : [],
            'dbtables' => $dbtables,
            'titles'   => $titles,
        ];
    }

    /**
     * One source value's listing records, Fanatically listing id => Luster
     * listing, for listings that still exist. Throws when they can't be read.
     *
     * @param array<int,string> $existing Luster listing id => member table
     * @return array<string,int>
     */
    private function readListingRecords(PDO $target, string $refSource, array $existing): array
    {
        $stmt = $target->prepare('SELECT listing_id, external_id FROM lstr_listing_external_refs WHERE source = :src');
        if ($stmt === false || !$stmt->execute(['src' => $refSource])) {
            throw new ImportFailure("Couldn't read lstr_listing_external_refs.");
        }
        $records = [];
        foreach ($stmt->fetchAll() as $row) {
            if (isset($existing[(int) $row['listing_id']])) {
                $records[(string) $row['external_id']] = (int) $row['listing_id'];
            }
        }
        return $records;
    }

    /**
     * The parts of Luster's database that decide where listings go, read once,
     * strictly, before anything is written: whether import records can hold field
     * names (refsHaveMetadata(), then remembered for the rest of the run), the
     * existing-listing index, what the lifecycle table can hold
     * (lifecycleTableState()), and for an import every table name. Null when any of
     * them couldn't be read: the import then stops (TARGET_UNREADABLE), because
     * each of them read as empty would put something in the wrong place.
     *
     * @return array<string,mixed>|null 'index' (existingListingIndex()), 'tables', 'lifecycle', 'previousOwners', 'ownedFill'
     */
    private function readListingTargetState(PDO $target, string $targetSchema, bool $withTables, bool $matchEarlier): ?array
    {
        [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($targetSchema);
        $this->refsHaveMetadata = null;
        try {
            $this->refsHaveMetadata($target);
            return [
                'index'     => $this->existingListingIndex($target, $regTable, $pkCol, $isOwned, $matchEarlier),
                'tables'    => $withTables ? $this->physicalTableNames($target) : [],
                'lifecycle' => $this->lifecycleTableState($target),
                'previousOwners' => $this->previousOwnersTableState($target),
                'ownedFill' => $isOwned
                    ? RequiredColumns::forInsert($target, 'owned', self::OWNED_INSERT_COLUMNS)
                    : ['columns' => '', 'values' => ''],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether lstr_listing_previous_owners is there (Migration 102): 'missing' or
     * 'present'. Throws when it can't be checked.
     */
    private function previousOwnersTableState(PDO $target): string
    {
        if ($target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $target->query('PRAGMA table_info(`lstr_listing_previous_owners`)');
            if ($st === false) {
                throw new ImportFailure("Couldn't read lstr_listing_previous_owners.");
            }
            return $st->fetchAll(PDO::FETCH_ASSOC) === [] ? 'missing' : 'present';
        }

        $st = $target->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lstr_listing_previous_owners'"
        );
        if ($st === false || !$st->execute()) {
            throw new ImportFailure("Couldn't read lstr_listing_previous_owners.");
        }
        return (int) $st->fetchColumn() > 0 ? 'present' : 'missing';
    }

    /**
     * Whether any Fanatically listing has previous owners Luster would have to
     * keep (the Migration 102 guard). An explicit [] or a list with nothing
     * usable doesn't count: without the table there's nothing to clear.
     *
     * @param array<int, array<string,mixed>> $plans readCustomFieldPlans()
     */
    private function plansHavePreviousOwners(array $plans): bool
    {
        foreach ($plans as $plan) {
            if (($plan['previousOwners']['state'] ?? '') === 'list') {
                return true;
            }
        }
        return false;
    }

    /**
     * A Fanatically listing's previous owners (listings.previous_owners, a JSON
     * list of {name, url}), and what Luster may do with them:
     *
     *  - 'no_column' / 'no_value': Fanatically has no information (an install
     *    from before 1.1.10, or a listing not saved since), so Luster's are
     *    left alone;
     *  - 'malformed': not a JSON list (an object such as {} included); left
     *    alone, with a note;
     *  - 'clear': exactly [], so Fanatically says there are none;
     *  - 'list': at least one usable entry, in order, repeats kept;
     *  - 'unusable': a list where none of the entries can be used; left alone,
     *    with a note, and never taken for [].
     *
     * An entry is used when it's an object whose name and url are strings (or
     * missing). Names are kept as stored, trimmed: Fanatically shows them escaped,
     * as Luster does. A link that isn't http(s) (in any case: HTTPS:// is kept
     * as written) or is over 500 characters is dropped and the name kept; an
     * entry with only a bad link is left out; a name over 255 characters is cut
     * at a character. 'key' is the entry as
     * Fanatically has it, so a repeat is spotted before anything was cut.
     *
     * @param array<string,mixed> $row A source listings row
     * @return array{state: string, owners: list<array{name: string, url: string, key: string}>, notes: list<string>}
     */
    private function parsePreviousOwners(array $row, string $label): array
    {
        $result = static fn(string $state, array $owners = [], array $notes = []): array
            => ['state' => $state, 'owners' => $owners, 'notes' => $notes];

        if (!array_key_exists('previous_owners', $row)) {
            return $result('no_column');
        }
        $raw = $row['previous_owners'];
        if ($raw === null || trim((string) $raw) === '') {
            return $result('no_value');
        }
        // Without assoc, a JSON object stays an object, so {} is never mistaken for [].
        $decoded = json_decode((string) $raw);
        if (!is_array($decoded)) {
            return $result('malformed', [], ["{$label}: its previous owners couldn't be read, so Luster left them alone."]);
        }
        if ($decoded === []) {
            return $result('clear');
        }

        $owners   = [];
        $unusable = 0; // not an object, a field that isn't text, or only a bad link
        $linkless = 0;
        $cut      = 0;
        foreach ($decoded as $entry) {
            if (!$entry instanceof \stdClass) {
                $unusable++;
                continue;
            }
            $name = $entry->name ?? null;
            $url  = $entry->url ?? null;
            if (($name !== null && !is_string($name)) || ($url !== null && !is_string($url))) {
                $unusable++;
                continue;
            }
            $name = trim((string) $name);
            $url  = trim((string) $url);
            if ($name === '' && $url === '') {
                continue; // a blank row, which Fanatically doesn't show either
            }
            $key = $name . "\x00" . $url;
            if ($url !== '' && (mb_strlen($url) > 500
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))) {
                if ($name === '') {
                    $unusable++;
                    continue;
                }
                $url = '';
                $linkless++;
            }
            if (mb_strlen($name) > 255) {
                $name = mb_substr($name, 0, 255);
                $cut++;
            }
            $owners[] = ['name' => $name, 'url' => $url, 'key' => $key];
        }

        if ($owners === []) {
            return $result('unusable', [], ["{$label}: none of its previous owners could be used, so Luster left them alone."]);
        }
        $notes = [];
        if ($unusable > 0) {
            $notes[] = "{$label}: {$unusable} of its previous owners couldn't be read and were left out.";
        }
        if ($linkless > 0) {
            $notes[] = "{$label}: {$linkless} previous owner link(s) aren't web addresses Luster can use (or are over 500 characters), so those previous owners are saved without a link.";
        }
        if ($cut > 0) {
            $notes[] = "{$label}: {$cut} previous owner name(s) were over 255 characters and were shortened.";
        }
        return $result('list', $owners, $notes);
    }

    /**
     * What happens to each Luster listing's previous owners, worked out from
     * every Fanatically listing planned to go into it (readCustomFieldPlans()'s
     * 'destination'), in source order. The preview and the import both use it,
     * so they combine, count and hold back previous owners the same way:
     *
     *  - created by this import: the previous owners of each of them that was
     *    saved or kept, an exact repeat from a later one dropped. Nothing was
     *    there to lose, so one that wasn't imported costs nothing, and the next
     *    Overwrite brings the full set.
     *  - already in Luster, Skip: left alone ('kept').
     *  - already in Luster, Overwrite: replaced with theirs (an explicit [] clears
     *    them), but only when every one of them with previous owners, or with
     *    broken ones, was saved and readable. Otherwise they're left alone
     *    ('held') with a note saying why, so a sibling that's missing can't have
     *    its previous owners erased.
     *
     * $listingOutcomes is what runListings() did with each Fanatically listing
     * (created | updated | kept). The preview passes null: there, every listing
     * is expected to be saved, as the Owned Listings row expects.
     *
     * Each group has its 'action' ('write', 'kept', 'held', 'unsaved' when none
     * of its listings was saved, or 'none' for a new listing with none to
     * write), a 'label', the source listings in it that were 'saved' (the first
     * one's Luster id is the listing), the 'owners' to write ([] = clear), how
     * many previous owners its listings have in all ('found') and how many of
     * those aren't written ('skipped'). The notes are the parser's, then why any
     * were held, then how many Skip kept.
     *
     * @param array<int, array<string,mixed>> $plans           readCustomFieldPlans(), keyed by source listing id
     * @param array<int,string>|null          $listingOutcomes Source listing id → created | updated | kept
     * @return array{groups: list<array<string,mixed>>, notes: list<string>}
     */
    private function planPreviousOwners(array $plans, bool $overwrite, ?array $listingOutcomes): array
    {
        $bySource = []; // destination → its source listing ids, in source order
        $notes    = [];
        foreach ($plans as $srcId => $plan) {
            $notes = array_merge($notes, $plan['previousOwners']['notes'] ?? []);
            $bySource[(int) ($plan['destination'] ?? 0)][] = (int) $srcId;
        }
        $outcomeOf = static fn(int $srcId, int $destination): ?string => $listingOutcomes === null
            ? ($destination < 0 ? 'created' : ($overwrite ? 'updated' : 'kept'))
            : ($listingOutcomes[$srcId] ?? null);

        $groups = [];
        $kept   = 0; // listings already in Luster that Skip leaves with their own
        foreach ($bySource as $destination => $srcIds) {
            if ($destination === 0) {
                continue;
            }
            $states = [];
            $found  = 0;
            foreach ($srcIds as $srcId) {
                $states[$srcId] = (string) ($plans[$srcId]['previousOwners']['state'] ?? 'no_column');
                $found         += count($plans[$srcId]['previousOwners']['owners'] ?? []);
            }
            $relevant = array_keys(array_filter($states, static fn(string $s): bool => in_array($s, ['clear', 'list', 'malformed', 'unusable'], true)));
            if ($relevant === []) {
                continue;
            }
            $saved = array_values(array_filter($srcIds, static fn(int $s): bool => $outcomeOf($s, $destination) !== null));
            $group = [
                'destination' => $destination,
                'label'       => implode(' / ', array_unique(array_map(static fn(int $s): string => (string) $plans[$s]['label'], $srcIds))),
                'saved'       => $saved,
                'owners'      => [],
                'found'       => $found,
                'skipped'     => $found,
            ];

            if ($saved === []) {
                $groups[] = ['action' => 'unsaved'] + $group; // the listing itself wasn't imported (reported there)
                continue;
            }
            if ($destination > 0 && !$overwrite) {
                $kept    += $found > 0 ? 1 : 0;
                $groups[] = ['action' => 'kept'] + $group;
                continue;
            }
            if ($destination > 0) {
                $why = null;
                foreach ($relevant as $srcId) {
                    $other = (string) $plans[$srcId]['label'];
                    if ($outcomeOf($srcId, $destination) !== 'updated') {
                        $why = "\"{$other}\", which has the same address in Fanatically, wasn't imported. Import again with Overwrite to bring them over.";
                        break;
                    }
                    if ($states[$srcId] === 'malformed' || $states[$srcId] === 'unusable') {
                        // On its own, its note already says they were left alone.
                        $why = count($relevant) > 1
                            ? "the previous owners of \"{$other}\", which has the same address in Fanatically, couldn't be used. Fix them in Fanatically, then import again with Overwrite to bring them over."
                            : '';
                        break;
                    }
                }
                if ($why !== null) {
                    if ($why !== '') {
                        $notes[] = "{$group['label']}: previous owners weren't changed, because {$why}";
                    }
                    $groups[] = ['action' => 'held'] + $group;
                    continue;
                }
            }

            $owners  = [];
            $skipped = 0;
            $merged  = 0; // the same entry from a later source listing, kept once
            $earlier = []; // entries from earlier source listings, as Fanatically has them
            foreach ($srcIds as $srcId) {
                $mine = $plans[$srcId]['previousOwners']['owners'] ?? [];
                if (!in_array($srcId, $saved, true)) {
                    $skipped += count($mine);
                    continue;
                }
                $added = [];
                foreach ($mine as $owner) {
                    if (isset($earlier[$owner['key']])) {
                        $skipped++;
                        $merged++;
                        continue;
                    }
                    $owners[]             = $owner;
                    $added[$owner['key']] = true;
                }
                $earlier += $added;
            }
            // A new listing has none to clear.
            $action   = $destination < 0 && $owners === [] ? 'none' : 'write';
            $groups[] = ['action' => $action, 'owners' => $owners, 'skipped' => $skipped, 'merged' => $merged] + $group;
        }
        if ($kept > 0) {
            $notes[] = "{$kept} listing(s) already in Luster keep their own previous owners, because you chose Skip.";
        }
        return ['groups' => $groups, 'notes' => $notes];
    }

    /**
     * The preview's "Previous Owners" row, from planPreviousOwners(), so it
     * counts and holds back exactly what the import will: how many there are,
     * how many get written, how many don't (repeats, ones Skip leaves, ones held
     * back), and every note, with each listing an Overwrite will clear named.
     * Like the Owned Listings row, it doesn't read what Luster has now, so one
     * that already matches still counts as written. Null when no listing has any
     * previous-owner information.
     *
     * @param array<string,mixed>             $state readListingTargetState()
     * @param array<int, array<string,mixed>> $plans readCustomFieldPlans()
     * @return array<string,mixed>|null
     */
    private function previewPreviousOwners(ImportOptions $options, array $state, array $plans): ?array
    {
        $notes = [];
        $any   = false;
        foreach ($plans as $plan) {
            $notes = array_merge($notes, $plan['previousOwners']['notes'] ?? []);
            $any   = $any || in_array($plan['previousOwners']['state'] ?? '', ['clear', 'list', 'malformed', 'unusable'], true);
        }
        if (!$any) {
            return null;
        }
        // Before Migration 102 the guard refused anything with previous owners,
        // so what's left is [] or nothing usable, and nowhere to clear them.
        if (($state['previousOwners'] ?? 'missing') !== 'present') {
            return ['type' => 'Previous Owners', 'found' => 0, 'import' => 0, 'skip' => 0, 'warnings' => $notes];
        }

        $plan   = $this->planPreviousOwners($plans, $options->conflictStrategy !== 'skip', null);
        $notes  = $plan['notes'];
        $found  = 0;
        $import = 0;
        $skip   = 0;
        foreach ($plan['groups'] as $group) {
            $found += $group['found'];
            $skip  += $group['skipped'];
            if ($group['action'] === 'write') {
                $import += count($group['owners']);
                if ($group['owners'] === []) {
                    $notes[] = "{$group['label']}: Fanatically has no previous owners for it, so Overwrite clears the ones it has in Luster.";
                }
            }
        }
        return ['type' => 'Previous Owners', 'found' => $found, 'import' => $import, 'skip' => $skip, 'warnings' => $notes];
    }

    /**
     * Brings the previous owners over, after the Listings step and before any
     * member-table DDL, as planPreviousOwners() works them out from what the
     * Listings step really saved.
     *
     * Each write is checked (writePreviousOwners()). A failure is that listing's
     * error and the import goes on, unless its transaction couldn't be finished:
     * then nothing more is written (transactionLeftOpen).
     *
     * @param array<string,mixed>             $state           readListingTargetState()
     * @param array<int, array<string,mixed>> $plans           readCustomFieldPlans(), keyed by source listing id
     * @param array<int,int>                  $listingIdMap    Source listing id → the Luster listing it's in
     * @param array<int,string>               $listingOutcomes Source listing id → created | updated | kept
     * @return array<string,mixed> The "Previous Owners" result row
     */
    private function importPreviousOwners(
        PDO $target, ImportOptions $options, array $state, array $plans, array $listingIdMap, array $listingOutcomes
    ): array {
        $result = ['type' => 'Previous Owners', 'imported' => 0, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => []];
        // Before Migration 102 the guard refused anything with previous owners,
        // so what's left is [] or nothing usable: there's nothing to clear.
        if (($state['previousOwners'] ?? 'missing') !== 'present') {
            foreach ($plans as $plan) {
                $result['warnings'] = array_merge($result['warnings'], $plan['previousOwners']['notes'] ?? []);
            }
            return $result;
        }

        // Saved means it has a Luster listing to write to.
        $plan   = $this->planPreviousOwners($plans, $options->conflictStrategy !== 'skip', array_intersect_key($listingOutcomes, $listingIdMap));
        $groups = $plan['groups'];
        $result['warnings'] = $plan['notes'];
        // Counted by entry (2C): every one Fanatically has for these listings was
        // read, and what isn't created, updated or unchanged wasn't imported.
        $read  = array_sum(array_column($groups, 'found'));
        $tally = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($groups as $i => $group) {
            if ($group['action'] === 'kept') {
                $tally['unchanged'] += $group['found']; // Skip: the listing keeps its own
            }
            if ($group['action'] !== 'write') {
                continue;
            }
            $label  = (string) $group['label'];
            $owners = $group['owners'];
            $write  = $this->writePreviousOwners($target, (int) $listingIdMap[$group['saved'][0]], $owners);
            $count  = count($owners);
            $error  = $write['error'];
            switch ($write['outcome']) {
                case 'unchanged':
                    $tally['unchanged'] += $count + $group['merged'];
                    break;
                case 'saved':
                    $tally[($listingOutcomes[$group['saved'][0]] ?? '') === 'created' ? 'created' : 'updated'] += $count;
                    $tally['unchanged'] += $group['merged'];
                    if ($count === 0) {
                        $result['warnings'][] = "{$label}: previous owners cleared, to match Fanatically.";
                    }
                    break;
                case 'unread':
                    $result['errors'][]  = "Listing '{$label}': Luster couldn't read the previous owners it already has ({$error}), so it left them alone. Import again with Overwrite to try once more.";
                    break;
                case 'restored':
                    $result['errors'][]  = "Listing '{$label}': Luster couldn't save its previous owners ({$error}), so they're as they were. Import again with Overwrite to try once more.";
                    break;
                case 'changed':
                    $now  = (array) $write['now'];
                    $have = count($now);
                    $what = $have > 0 && $have < $count && array_slice($write['want'], 0, $have) === $now
                        ? "only the first {$have} of its {$count} previous owners were saved"
                        : "Luster now has {$have} previous owner(s) for it, which isn't what was there before or what Fanatically has";
                    $result['errors'][]  = "Listing '{$label}': "
                        . ($error !== '' ? "Luster couldn't save its previous owners ({$error}), and they're not as they were either: " : 'its previous owners came out different from what was saved: ')
                        . "{$what}. Import again with Overwrite to finish it.";
                    break;
                case 'unverified':
                    $result['errors'][]  = "Listing '{$label}': "
                        . ($error !== ''
                            ? "Luster couldn't save its previous owners ({$error}) and couldn't check what's there now ({$write['checkError']}). Check them on the listing's edit page, then import again with Overwrite."
                            : "Luster saved its previous owners but couldn't check them afterwards ({$write['checkError']}). Check them on the listing's edit page.");
                    break;
                default: // left_open
                    $result['errors'][]  = "Listing '{$label}': Luster couldn't save its previous owners ({$error}) or finish undoing that.";
                    $left = count(array_filter(array_slice($groups, $i + 1), static fn(array $g): bool => $g['action'] === 'write'));
                    if ($left > 0) {
                        $result['errors'][] = "The previous owners of the {$left} listing(s) after it weren't imported.";
                    }
                    break 2;
            }
        }
        return self::countedRow('Previous Owners', $read, $tally['created'], $tally['updated'], $tally['unchanged'],
            ['warnings' => $result['warnings'], 'errors' => $result['errors'], 'skipped_items' => []]);
    }

    /**
     * Replaces a listing's previous owners with $owners and says, from what is
     * really there afterwards, how it went:
     *
     *  - 'unchanged': they already matched, so nothing was written;
     *  - 'saved': they match now;
     *  - 'restored': the write failed and they're exactly as they were;
     *  - 'changed': they match neither (described from 'now');
     *  - 'unverified': they couldn't be read back;
     *  - 'unread': the ones there couldn't be read first, so nothing was written;
     *  - 'left_open': the write failed and couldn't be undone (finishFailedTransaction()).
     *
     * Its own transaction (the listing's save committed before it), written
     * straight to the table, never through PreviousOwnersRepo::replaceForListing(),
     * which hides failures. Compared as ordered (name, link) pairs.
     *
     * @param list<array{name: string, url: string}> $owners
     * @return array{outcome: string, error: string, checkError: string, now: list<array{0: string, 1: string}>|null, want: list<array{0: string, 1: string}>}
     */
    private function writePreviousOwners(PDO $target, int $listingId, array $owners): array
    {
        $want = array_map(static fn(array $o): array => [$o['name'], $o['url']], $owners);
        $out  = static fn(string $outcome, string $error = '', string $checkError = '', ?array $now = null): array
            => ['outcome' => $outcome, 'error' => $error, 'checkError' => $checkError, 'now' => $now, 'want' => $want];

        try {
            $before = $this->readPreviousOwnerRows($target, $listingId);
        } catch (\Throwable $e) {
            return $out('unread', ImportError::detail($e));
        }
        if ($before === $want) {
            return $out('unchanged');
        }

        $error = '';
        try {
            if (!$target->beginTransaction()) {
                throw new ImportFailure("the database didn't start the save");
            }
            $st = $target->prepare('DELETE FROM lstr_listing_previous_owners WHERE fanlisting_id = :fid');
            if ($st === false || !$st->execute(['fid' => $listingId])) {
                throw new ImportFailure("the database didn't accept it");
            }
            foreach ($want as $i => [$name, $url]) {
                $st = $target->prepare(
                    'INSERT INTO lstr_listing_previous_owners (fanlisting_id, owner_name, owner_url, sort_order)
                     VALUES (:fid, :name, :url, :sort)'
                );
                if ($st === false || !$st->execute(['fid' => $listingId, 'name' => $name, 'url' => $url, 'sort' => $i])) {
                    throw new ImportFailure("the database didn't accept it");
                }
            }
            $target->commit();
        } catch (\Throwable $e) {
            $error = ImportError::detail($e);
            if (!$this->finishFailedTransaction($target)) {
                return $out('left_open', $error);
            }
        }

        try {
            $now = $this->readPreviousOwnerRows($target, $listingId);
        } catch (\Throwable $e) {
            return $out('unverified', $error, ImportError::detail($e));
        }
        return match (true) {
            $now === $want   => $out('saved', $error),
            $now === $before => $out('restored', $error !== '' ? $error : "it didn't take"),
            default          => $out('changed', $error, '', $now),
        };
    }

    /**
     * A listing's previous owners as (name, link) pairs, in the order they show.
     * Throws when they can't be read.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function readPreviousOwnerRows(PDO $target, int $listingId): array
    {
        $st = $target->prepare(
            'SELECT owner_name, owner_url FROM lstr_listing_previous_owners
              WHERE fanlisting_id = :fid ORDER BY sort_order ASC, id ASC'
        );
        if ($st === false || !$st->execute(['fid' => $listingId])) {
            throw new ImportFailure("the database didn't answer");
        }
        return array_map(
            static fn(array $r): array => [(string) $r['owner_name'], (string) $r['owner_url']],
            $st->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * After a failed write, rolls back the transaction it was in. False when one
     * is still open afterwards: anything run next (member-table DDL, the SQL dump
     * clean-up's DROPs) would commit it half-done, so transactionLeftOpen is set
     * and run() stops before writing anything else.
     */
    private function finishFailedTransaction(PDO $target): bool
    {
        if ($target->inTransaction()) {
            try {
                $target->rollBack();
            } catch (\Throwable) {}
        }
        if ($target->inTransaction()) {
            $this->transactionLeftOpen = true;
            return false;
        }
        return true;
    }

    /**
     * What lstr_listing_lifecycle can hold: 'missing' (before Migration 93),
     * 'not_null' (before Migration 108, no unknown dates), or 'nullable'. Throws
     * when it can't be checked.
     */
    private function lifecycleTableState(PDO $target): string
    {
        if ($target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $target->query('PRAGMA table_info(`lstr_listing_lifecycle`)');
            if ($st === false) {
                throw new ImportFailure("Couldn't read lstr_listing_lifecycle.");
            }
            $columns = $st->fetchAll(PDO::FETCH_ASSOC);
            if ($columns === []) {
                return 'missing';
            }
            foreach ($columns as $column) {
                if (($column['name'] ?? '') === 'archived_at') {
                    return (int) $column['notnull'] === 0 ? 'nullable' : 'not_null';
                }
            }
            return 'not_null';
        }

        $st = $target->prepare(
            "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lstr_listing_lifecycle' AND COLUMN_NAME = 'archived_at'"
        );
        if ($st === false || !$st->execute()) {
            throw new ImportFailure("Couldn't read lstr_listing_lifecycle.");
        }
        $nullable = $st->fetchColumn();
        return match (true) {
            $nullable === false => 'missing',
            $nullable === 'YES' => 'nullable',
            default             => 'not_null',
        };
    }

    /**
     * Whether any Fanatically listing is Closed or Adopted Out. True when that
     * can't be read, so the Migration 108 check errs on the side of asking.
     */
    private function sourceHasArchivedListings(PDO $source, string $p): bool
    {
        try {
            $st = $source->query("SELECT COUNT(*) FROM `{$p}listings` WHERE status IN ('closed', 'adopted_out')");
            return $st === false || (int) $st->fetchColumn() > 0;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Brings a listing's Closed / Adopted Out state over from Fanatically, in the
     * same transaction as its registry row (runListings()), so the two never
     * disagree. Only called for a listing this import just created or overwrote
     * (Skip leaves Luster's state alone), right after its registry row was written
     * from the source status. For Closed / Adopted Out, and for any status Luster
     * doesn't know, that's the inactive state an archived listing has anyway.
     *
     *  - Archived in Fanatically, not in Luster: a new lifecycle row. Fanatically
     *    keeps no closing date or new owner, so the date is unknown (run() made
     *    sure Migration 108 is in), and reopening gives what an active import of
     *    this listing would: Current, or inactive when it has no address.
     *  - Archived in both: the owner's date, note and reopen state are kept and
     *    only a changed status is written. One that's now Closed loses its
     *    adopted-to details, the same as the edit form.
     *  - Current, Upcoming or Pending in Fanatically, archived in Luster: the row
     *    is removed, which reopens it (the registry already has that status).
     *  - Any other status, or none, while archived in Luster: nothing changes,
     *    and the note says why. An unknown status is no reason to throw away the
     *    owner's archive details.
     *
     * Written straight to the table, never through ListingLifecycleService::archive(),
     * whose snapshot would capture the inactive state this import just wrote.
     *
     * @return string A note for the results page, or ''
     * @throws \RuntimeException When it can't be read or written, so the caller
     *         rolls the registry change back with it
     */
    private function importLifecycle(PDO $target, int $listingId, string $sourceStatus, string $title, bool $hasAddress): string
    {
        $labels     = ['closed' => 'Closed', 'adopted_out' => 'Adopted Out'];
        $dateLabels = ['closed' => 'Closed On', 'adopted_out' => 'Adopted On'];
        $archived   = isset($labels[$sourceStatus]);
        $active     = in_array($sourceStatus, ['current', 'upcoming', 'pending'], true);
        $run        = static function (string $sql, array $params) use ($target): \PDOStatement {
            $st = $target->prepare($sql);
            if ($st === false || !$st->execute($params)) {
                throw new ImportFailure("the database didn't accept it");
            }
            return $st;
        };

        try {
            $stored = $run(
                'SELECT lifecycle_status, archived_at FROM `lstr_listing_lifecycle` WHERE fanlisting_id = :id',
                ['id' => $listingId]
            )->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            throw new ImportFailure("Luster couldn't check whether it's closed or adopted out", $e);
        }

        if ($stored === false) {
            if (!$archived) {
                return '';
            }
            try {
                $run(
                    'INSERT INTO `lstr_listing_lifecycle`
                        (fanlisting_id, lifecycle_status, archived_at, legacy_upcoming, legacy_trouble)
                     VALUES (:id, :status, NULL, 0, :trouble)',
                    ['id' => $listingId, 'status' => $sourceStatus, 'trouble' => $hasAddress ? 0 : 1]
                );
            } catch (\Throwable $e) {
                throw new ImportFailure("Luster couldn't mark it {$labels[$sourceStatus]}", $e);
            }
            return '';
        }

        $storedStatus = (string) $stored['lifecycle_status'];
        $storedLabel  = $labels[$storedStatus] ?? $storedStatus;

        if ($archived) {
            if ($storedStatus === $sourceStatus) {
                return '';
            }
            try {
                $run(
                    $sourceStatus === 'closed'
                        ? 'UPDATE `lstr_listing_lifecycle` SET lifecycle_status = :status, adopted_to_name = NULL, adopted_to_url = NULL WHERE fanlisting_id = :id'
                        : 'UPDATE `lstr_listing_lifecycle` SET lifecycle_status = :status WHERE fanlisting_id = :id',
                    ['id' => $listingId, 'status' => $sourceStatus]
                );
            } catch (\Throwable $e) {
                throw new ImportFailure("Luster couldn't change it to {$labels[$sourceStatus]}", $e);
            }
            $date = (string) ($stored['archived_at'] ?? '');
            return "{$title}: now {$labels[$sourceStatus]} instead of {$storedLabel}, to match Fanatically. "
                . ($date !== ''
                    ? 'Its ' . ($dateLabels[$storedStatus] ?? 'archive') . ' date (' . substr($date, 0, 10) . ") is kept as its {$dateLabels[$sourceStatus]} date; you can change it on the listing's edit page."
                    : 'Its date is still unknown.');
        }

        if ($active) {
            try {
                $run('DELETE FROM `lstr_listing_lifecycle` WHERE fanlisting_id = :id', ['id' => $listingId]);
            } catch (\Throwable $e) {
                throw new ImportFailure("Luster couldn't reopen it", $e);
            }
            return "{$title}: reopened, because it isn't closed or adopted out in Fanatically.";
        }

        $shown = trim($sourceStatus) === '' ? 'is blank' : "is \"{$sourceStatus}\"";
        return "{$title}: stays {$storedLabel}, with its date and note as they were. Its status in Fanatically {$shown}, which Luster doesn't know.";
    }

    /** What owned.catid / enth_fanlistings.catid can hold (VARCHAR(255) in Enthusiast and Luster's installer). */
    private const CATID_MAX_LENGTH = 255;

    /**
     * The listing's categories as the old '|1|2|' list Enthusiast-style pages read
     * ('' for none), cut at a whole id so it fits CATID_MAX_LENGTH. Luster itself
     * reads lstr_listing_categories, which keeps every one.
     *
     * @param list<int> $categoryIds
     * @return array{0: string, 1: int} The list, and how many ids it holds
     */
    private static function legacyCatidList(array $categoryIds): array
    {
        $list = '';
        $held = 0;
        foreach ($categoryIds as $categoryId) {
            $next = ($list === '' ? '|' : $list) . $categoryId . '|';
            if (strlen($next) > self::CATID_MAX_LENGTH) {
                break;
            }
            $list = $next;
            $held++;
        }
        return [$list, $held];
    }

    /**
     * The registry columns a Fanatically listing save writes on Overwrite.
     * Categories are saved on their own (applyListingCategories()).
     *
     * @return list<string>
     */
    private function registryColumns(bool $isOwned): array
    {
        return $isOwned
            ? ['title', 'subject', 'url', 'status', 'opened']
            : ['name', 'subject', 'url', 'upcoming', 'trouble', 'opened'];
    }

    /**
     * A listing's registry columns as they are now, or null when it has no row.
     * Throws when they can't be read.
     *
     * @return array<string, mixed>|null
     */
    private function registryRow(PDO $target, string $regTable, string $pkCol, bool $isOwned, int $listingId): ?array
    {
        $cols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $this->registryColumns($isOwned)));
        $st   = $target->prepare("SELECT {$cols} FROM `{$regTable}` WHERE `{$pkCol}` = :id");
        if ($st === false || !$st->execute(['id' => $listingId])) {
            throw new ImportFailure("couldn't read the listing back");
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * After a listing save that didn't finish was rolled back, makes sure its
     * registry row really is back the way it was. InnoDB's rollback already did
     * it. A MyISAM `owned` (installs that began on Enthusiast) can't roll back, so
     * the row is put back by hand: a new listing removed, an overwritten one given
     * its old values ($before, read in the same save before it wrote anything).
     * The row is read back afterwards, so the outcome is what's really there:
     * 'restored', 'survived' (with the row as it is now), or 'unknown' when it
     * couldn't be read.
     *
     * @param array<string, mixed>|null $before Null for a new listing
     * @return array{outcome: string, row: array<string, mixed>|null, error: string}
     */
    private function undoRegistryWrite(PDO $target, string $regTable, string $pkCol, bool $isOwned, int $listingId, ?array $before): array
    {
        $isBack = static fn(?array $row): bool => $before === null ? $row === null : $row === $before;
        try {
            $now = $this->registryRow($target, $regTable, $pkCol, $isOwned, $listingId);
        } catch (\Throwable $e) {
            return ['outcome' => 'unknown', 'row' => null, 'error' => ImportError::detail($e)];
        }
        if ($isBack($now)) {
            return ['outcome' => 'restored', 'row' => null, 'error' => ''];
        }

        $error = '';
        try {
            if ($before === null) {
                $st     = $target->prepare("DELETE FROM `{$regTable}` WHERE `{$pkCol}` = :id");
                $params = ['id' => $listingId];
            } else {
                $set    = [];
                $params = ['id' => $listingId];
                foreach ($this->registryColumns($isOwned) as $i => $column) {
                    $set[]           = "`{$column}` = :c{$i}";
                    $params["c{$i}"] = $before[$column];
                }
                $st = $target->prepare("UPDATE `{$regTable}` SET " . implode(', ', $set) . " WHERE `{$pkCol}` = :id");
            }
            if ($st === false || !$st->execute($params)) {
                throw new ImportFailure("the database didn't accept it");
            }
        } catch (\Throwable $e) {
            $error = ImportError::detail($e);
        }

        try {
            $now = $this->registryRow($target, $regTable, $pkCol, $isOwned, $listingId);
        } catch (\Throwable $e) {
            return ['outcome' => 'unknown', 'row' => null, 'error' => $error !== '' ? $error : ImportError::detail($e)];
        }
        if ($isBack($now)) {
            return ['outcome' => 'restored', 'row' => null, 'error' => ''];
        }
        return ['outcome' => 'survived', 'row' => $now, 'error' => $error !== '' ? $error : "it didn't change back"];
    }

    /**
     * What's left of a listing whose save didn't finish, worded for the end of
     * its error, from undoRegistryWrite()'s checked outcome (never assumed).
     *
     * A new listing that's still there gets its import record now, so the next
     * import finds it instead of adding a second copy: a listing with no address
     * can't be found any other way. The record is read back before the message
     * relies on it. An overwritten listing can always be found again (by its new
     * address, or by the record it was matched with).
     *
     * @param array<string, mixed>|null $before    Null for a new listing
     * @param array<string, mixed>|null $refMeta   The import record's metadata, as runListings() writes it
     */
    private function unfinishedSaveOutcome(
        PDO $target, string $regTable, string $pkCol, bool $isOwned, int $listingId, ?array $before,
        string $url, string $externalId, ?array $refMeta
    ): string {
        $undo  = $this->undoRegistryWrite($target, $regTable, $pkCol, $isOwned, $listingId, $before);
        $isNew = $before === null;

        if ($undo['outcome'] === 'restored') {
            return ', so nothing about this listing was saved.';
        }
        if ($undo['outcome'] === 'unknown') {
            return ', and Luster ' . self::uncheckedSaveAdvice($isNew, $listingId, $url, " ({$undo['error']})");
        }

        $shows = $this->registryStateLabel($target, $isOwned, $listingId, (array) $undo['row']);
        if (!$isNew) {
            return ", and Luster couldn't put listing #{$listingId} back the way it was ({$undo['error']}). It has its new details from Fanatically and {$shows}. Import again with Overwrite to finish it.";
        }

        $recorded = $this->upsertExternalRef($target, $listingId, $this->listingRefSource(), $externalId, $refMeta)
            && $this->externalRefPointsAt($target, $externalId, $listingId);
        return ", and Luster couldn't remove the new listing again ({$undo['error']}). It's saved as listing #{$listingId}, which {$shows}."
            . ($recorded || $url !== ''
                ? ' Import again with Overwrite to finish it.'
                : " Luster couldn't record which Fanatically listing it came from either, so importing again would add it a second time: delete listing #{$listingId} first, then import again.");
    }

    /**
     * The end of a listing's error when Luster couldn't see whether its save was
     * undone, starting at "couldn't check whether": what to look at before
     * importing again. A listing that was already in Luster is always found
     * again (by its new address, or by the record it was matched with), and so
     * is a new one with an address. A new one with no address can only be found
     * by an import record it may not have, so it has to go first, or the next
     * import adds it a second time. $why goes in brackets after the check.
     */
    private static function uncheckedSaveAdvice(bool $isNew, int $listingId, string $url, string $why): string
    {
        if (!$isNew) {
            return "couldn't check whether listing #{$listingId} was put back the way it was{$why}. Check it on your Listings page, then import again with Overwrite to finish it.";
        }
        return "couldn't check whether the new listing (#{$listingId}) was removed again{$why}."
            . ($url !== ''
                ? ' Import again with Overwrite to finish it.'
                : " If listing #{$listingId} is on your Listings page, delete it before importing again, or the import will add it a second time.");
    }

    /** Whether this site's import record for $externalId now names $listingId. */
    private function externalRefPointsAt(PDO $target, string $externalId, int $listingId): bool
    {
        try {
            $st = $target->prepare('SELECT listing_id FROM lstr_listing_external_refs WHERE source = :src AND external_id = :eid');
            if ($st === false || !$st->execute(['src' => $this->listingRefSource(), 'eid' => $externalId])) {
                return false;
            }
            $found = $st->fetchColumn();
            return $found !== false && (int) $found === $listingId;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Where a listing shows up now, from its registry row and its lifecycle row:
     * "shows as Current", "shows as Closed", "shows as both Current and Closed".
     *
     * @param array<string, mixed> $row registryRow()
     */
    private function registryStateLabel(PDO $target, bool $isOwned, int $listingId, array $row): string
    {
        $main = $isOwned
            ? ([0 => 'Pending', 1 => 'Upcoming', 2 => 'Current'][(int) ($row['status'] ?? 0)] ?? 'Pending')
            : ((int) ($row['upcoming'] ?? 0) === 1 ? 'Upcoming' : ((int) ($row['trouble'] ?? 0) === 1 ? 'Pending' : 'Current'));
        try {
            $st = $target->prepare('SELECT lifecycle_status FROM `lstr_listing_lifecycle` WHERE fanlisting_id = :id');
            if ($st === false || !$st->execute(['id' => $listingId])) {
                throw new ImportFailure("couldn't read it");
            }
            $found = $st->fetchColumn();
        } catch (\Throwable) {
            return "shows as {$main} (Luster couldn't check whether it's also marked Closed or Adopted Out)";
        }
        if ($found === false) {
            return "shows as {$main}";
        }
        $archived = ['closed' => 'Closed', 'adopted_out' => 'Adopted Out'][(string) $found] ?? (string) $found;
        return $main === 'Pending' ? "shows as {$archived}" : "shows as both {$main} and {$archived}";
    }

    /**
     * Saves each Luster listing's categories once, after every Fanatically
     * listing going into it has been written (R7). The way the listing edit page
     * saves them: every one in lstr_listing_categories (where Luster reads them),
     * plus the old fields Enthusiast-style pages read (registry catid '|1|2|' and
     * the first one in category_id; enth_fanlistings.catid holds the first one).
     *
     * - Several Fanatically listings going into one Luster listing are combined,
     *   lowest id first, so the lead's first category is the main one.
     * - A new listing gets that set. Overwrite replaces an existing listing's
     *   categories with it, so ones Fanatically dropped come off. Skip only gives
     *   it to a listing that has none at all.
     * - Nothing changes when the Categories step didn't run cleanly ($hold), when
     *   a Fanatically listing going into it wasn't imported this time, or when one
     *   of its categories wasn't brought over. A category id the Categories step
     *   didn't read ($categoriesRead) is left out only once Fanatically is asked
     *   and doesn't have it: one added after that read wasn't brought over either,
     *   and leaving it out would take the listing's categories off.
     *
     * @param list<array<string,mixed>> $srcListings    runListings()' read, ORDER BY id
     * @param array<int,string>         $labels         listingLabels()
     * @param array<int, array{dest: ?int}> $listingMatches planListingMatches()
     * @param array<int,int>            $listingIdMap   Fanatically listing id => Luster listing, for the ones written
     * @param array<int,string>         $listingOutcomes 'created' | 'updated' | 'kept'
     * @param array<int, list<int>>|null $lcJunction    Fanatically listing id => its category ids (null: unreadable)
     * @param array<int,int>            $categoryIdMap  Fanatically category id => Luster category id
     * @param list<int>                 $categoriesRead every Fanatically category id the Categories step read
     * @return array{0: list<string>, 1: list<string>, 2: array<int,true>} notes, errors, and the Luster
     *         listings whose categories were saved (for the counts)
     */
    private function applyListingCategories(
        PDO $source, string $p, PDO $target, string $regTable, string $pkCol, bool $isOwned, bool $skip,
        array $srcListings, array $labels, array $listingMatches, array $listingIdMap, array $listingOutcomes,
        ?array $lcJunction, array $categoryIdMap, array $categoriesRead, ?string $hold
    ): array {
        $notes  = [];
        $errors = [];

        $groups = []; // planned destination => Fanatically listings in this read going there
        foreach ($srcListings as $lst) {
            $srcId = (int) $lst['id'];
            $dest  = $listingMatches[$srcId]['dest'] ?? null;
            if ($dest !== null) {
                $groups[$dest][] = $srcId;
            }
        }
        $read       = array_fill_keys($categoriesRead, true);
        $anyChoices = $lcJunction === null; // a written listing has categories in Fanatically, or it can't be told
        $lcJunction ??= [];
        $fanaticallyNow = null; // Fanatically's category ids now, read once one turns up that $read hasn't got
        $nowUnread      = null; // why that read failed
        $saved          = [];   // Luster listings whose categories were saved

        foreach ($groups as $srcIds) {
            sort($srcIds);
            $written = array_values(array_filter($srcIds, static fn(int $id): bool => isset($listingIdMap[$id])));
            if ($written === []) {
                continue;
            }
            foreach ($srcIds as $srcId) {
                $anyChoices = $anyChoices || ($lcJunction[$srcId] ?? []) !== [];
            }
            $listingId = $listingIdMap[$written[0]];
            $name      = $labels[$written[0]] ?? "Fanatically listing #{$written[0]}";
            if ($hold !== null) {
                continue;
            }
            if (count($written) < count($srcIds)) {
                $notes[] = "{$name}: its categories weren't changed, because not every Fanatically listing that goes into it was imported this time. Import again to update them.";
                continue;
            }

            $ids       = [];
            $short     = false; // one the Categories step read but didn't bring over
            $added     = false; // one added in Fanatically after that read
            $unchecked = false; // one Luster couldn't look up
            foreach ($srcIds as $srcId) {
                foreach ($lcJunction[$srcId] ?? [] as $srcCatId) {
                    $lusterCatId = $categoryIdMap[$srcCatId] ?? null;
                    if ($lusterCatId !== null) {
                        if (!in_array($lusterCatId, $ids, true)) {
                            $ids[] = $lusterCatId;
                        }
                        continue;
                    }
                    if (isset($read[$srcCatId])) {
                        $short = true;
                        continue;
                    }
                    if ($fanaticallyNow === null && $nowUnread === null) {
                        try {
                            $fanaticallyNow = [];
                            foreach (self::strictRows($source, "SELECT id FROM `{$p}categories`") as $row) {
                                $fanaticallyNow[(int) $row['id']] = true;
                            }
                        } catch (\Throwable $e) {
                            $fanaticallyNow = null;
                            $nowUnread      = ImportError::detail($e);
                        }
                    }
                    if ($nowUnread !== null) {
                        $unchecked = true;
                    } elseif (isset($fanaticallyNow[$srcCatId])) {
                        $added = true;
                    }
                }
            }
            if ($unchecked) {
                $errors[] = "Listing '{$name}': Luster couldn't check one of its categories in Fanatically ({$nowUnread}), so they weren't changed. Import again to update them.";
                continue;
            }
            if ($added) {
                $notes[] = "{$name}: its categories weren't changed, because one of them was added in Fanatically while this import was running. Import again to bring it over.";
                continue;
            }
            if ($short) {
                $notes[] = "{$name}: its categories weren't changed, because Luster didn't bring over every one of them (see Categories). Import again once they're all there.";
                continue;
            }

            try {
                $before = $this->listingCategoriesNow($target, $regTable, $pkCol, $isOwned, $listingId);
            } catch (\Throwable $e) {
                $errors[] = "Listing '{$name}': Luster couldn't read its categories (" . ImportError::detail($e) . "), so they weren't changed. Import again to update them.";
                continue;
            }
            $replace = !$skip && ($listingOutcomes[$written[0]] ?? '') === 'updated';
            if (!$replace && !self::hasNoCategories($before)) {
                continue; // Skip, or a new listing: only one with none gets them
            }
            $after = ['junction' => self::sortedIds($ids), 'registry' => self::categoryRegistryValues($isOwned, $ids)];
            if ($after === $before) {
                continue;
            }

            $error = $this->saveListingCategories($target, $regTable, $pkCol, $isOwned, $listingId, $ids, $before);
            if ($error !== '') {
                $errors[] = "Listing '{$name}': {$error}";
                if ($this->transactionLeftOpen) {
                    break;
                }
                continue;
            }
            $saved[$listingId] = true;
            [, $held] = self::legacyCatidList($ids);
            if ($isOwned && $held < count($ids)) {
                $notes[] = "{$name}: has " . count($ids) . ' categories. All of them are saved, but the older category field '
                    . "that Enthusiast-style pages read only has room for the first {$held}.";
            }
        }

        if ($hold !== null && str_starts_with($hold, 'unread: ')) {
            $errors[] = "Luster couldn't read which categories your Fanatically listings are in (" . substr($hold, strlen('unread: '))
                . "), so no listing's categories were changed. Import again to update them.";
        } elseif ($hold !== null && $anyChoices) {
            if ($hold === 'unticked') {
                $notes[] = "Categories wasn't ticked, so no listing's categories were changed, and new listings don't have any yet. Tick it and import again to bring them over.";
            } else {
                $notes[] = "Categories didn't import cleanly (see above), so no listing's categories were changed. Fix that and import again to update them.";
            }
        }
        return [$notes, $errors, $saved];
    }

    /**
     * The counts after listing categories are saved: a Luster listing that only
     * changed because it got its categories (Skip gives them to one with none)
     * counts as updated, once, on the lowest Fanatically listing going into it.
     * One already counted as created or updated stays as it is.
     *
     * @param array<int,string> $countAs      Fanatically listing id => 'created' | 'updated' | 'unchanged'
     * @param array<int,int>    $listingIdMap Fanatically listing id => Luster listing
     * @param array<int,true>   $categorized  Luster listings whose categories were saved
     * @return array<int,string>
     */
    private static function countCategorized(array $countAs, array $listingIdMap, array $categorized): array
    {
        $into = []; // Luster listing => the Fanatically listings counted for it
        foreach ($countAs as $srcId => $as) {
            if (isset($listingIdMap[$srcId], $categorized[$listingIdMap[$srcId]])) {
                $into[$listingIdMap[$srcId]][$srcId] = $as;
            }
        }
        foreach ($into as $srcIds) {
            if (!in_array('created', $srcIds, true) && !in_array('updated', $srcIds, true)) {
                ksort($srcIds);
                $countAs[array_key_first($srcIds)] = 'updated';
            }
        }
        return $countAs;
    }

    /**
     * Where a listing's categories are kept, and what those hold for $ids:
     * the registry's old fields, as listing saves write them.
     *
     * @param list<int> $ids
     * @return array<string, ?string>
     */
    private static function categoryRegistryValues(bool $isOwned, array $ids): array
    {
        $first = isset($ids[0]) ? (string) $ids[0] : null;
        return $isOwned
            ? ['catid' => self::legacyCatidList($ids)[0], 'category_id' => $first]
            : ['catid' => $first];
    }

    /**
     * A listing's categories as they are now: its lstr_listing_categories rows
     * (sorted) and the registry's old fields, as strings. Throws when either
     * can't be read, or the listing isn't there.
     *
     * @return array{junction: list<int>, registry: array<string, ?string>}
     */
    private function listingCategoriesNow(PDO $target, string $regTable, string $pkCol, bool $isOwned, int $listingId): array
    {
        $st = $target->prepare('SELECT category_id FROM lstr_listing_categories WHERE fanlisting_id = :id');
        if ($st === false || !$st->execute(['id' => $listingId])) {
            throw new ImportFailure("the database didn't answer");
        }
        $junction = self::sortedIds(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));

        $columns = array_keys(self::categoryRegistryValues($isOwned, []));
        $cols    = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        $st      = $target->prepare("SELECT {$cols} FROM `{$regTable}` WHERE `{$pkCol}` = :id");
        if ($st === false || !$st->execute(['id' => $listingId])) {
            throw new ImportFailure("the database didn't answer");
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if ($row === false) {
            throw new ImportFailure("the listing isn't in Luster anymore");
        }
        $registry = [];
        foreach ($columns as $column) {
            $registry[$column] = $row[$column] === null ? null : (string) $row[$column];
        }
        return ['junction' => $junction, 'registry' => $registry];
    }

    /** @param array{junction: list<int>, registry: array<string, ?string>} $now */
    private static function hasNoCategories(array $now): bool
    {
        if ($now['junction'] !== []) {
            return false;
        }
        foreach ($now['registry'] as $value) {
            if ($value !== null && $value !== '' && $value !== '0') {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function sortedIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    /**
     * Gives a listing exactly these categories, in one save: its
     * lstr_listing_categories rows, then the registry's old fields. If that
     * fails, the save is rolled back, and both are checked and put back by hand
     * where needed (a MyISAM `owned` can't roll back).
     *
     * @param list<int> $ids
     * @param array{junction: list<int>, registry: array<string, ?string>} $before listingCategoriesNow(), read just before
     * @return string '' when saved, or what went wrong and where it left them
     */
    private function saveListingCategories(
        PDO $target, string $regTable, string $pkCol, bool $isOwned, int $listingId, array $ids, array $before
    ): string {
        $write = function (array $junction, array $registry) use ($target, $regTable, $pkCol, $listingId): void {
            $st = $target->prepare('DELETE FROM lstr_listing_categories WHERE fanlisting_id = :id');
            if ($st === false || !$st->execute(['id' => $listingId])) {
                throw new ImportFailure("the database didn't accept it");
            }
            foreach ($junction as $categoryId) {
                $st = $target->prepare('INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (:fid, :cid)');
                if ($st === false || !$st->execute(['fid' => $listingId, 'cid' => $categoryId])) {
                    throw new ImportFailure("the database didn't accept it");
                }
            }
            $set    = [];
            $params = ['id' => $listingId];
            foreach (array_keys($registry) as $i => $column) {
                $set[]           = "`{$column}` = :c{$i}";
                $params["c{$i}"] = $registry[$column];
            }
            $st = $target->prepare("UPDATE `{$regTable}` SET " . implode(', ', $set) . " WHERE `{$pkCol}` = :id");
            if ($st === false || !$st->execute($params)) {
                throw new ImportFailure("the database didn't accept it");
            }
        };

        try {
            $target->beginTransaction();
            $write($ids, self::categoryRegistryValues($isOwned, $ids));
            $target->commit();
            return '';
        } catch (\Throwable $e) {
            $error = ImportError::detail($e);
        }

        if (!$this->finishFailedTransaction($target)) {
            return "Luster couldn't save its categories ({$error}), and couldn't finish undoing it.";
        }
        try {
            if ($this->listingCategoriesNow($target, $regTable, $pkCol, $isOwned, $listingId) !== $before) {
                try {
                    $write($before['junction'], $before['registry']);
                } catch (\Throwable) {
                    // Read again below.
                }
            }
            $back = $this->listingCategoriesNow($target, $regTable, $pkCol, $isOwned, $listingId) === $before;
        } catch (\Throwable $e) {
            return "Luster couldn't save its categories ({$error}), and couldn't check they're as they were (" . ImportError::detail($e)
                . '). Check its categories in Luster, then import again.';
        }
        return $back
            ? "Luster couldn't save its categories ({$error}), so they're as they were. Import again to update them."
            : "Luster couldn't save its categories ({$error}), and couldn't put them back as they were. Check its categories in Luster, then import again.";
    }

    /**
     * Where every Fanatically listing goes, worked out once for the preview, the
     * field plans and runListings(), in source order. Per listing:
     *
     *  - R, this site's own record, wins, unless Luster has listings at the
     *    listing's address and R isn't one of them: then it's a conflict.
     *  - Without R, L (an earlier import's shared record, only when the admin
     *    ticked that it came from this site) is used the same way, conflict
     *    check included. runListings() then writes R with L's field names.
     *  - Without either, one Luster listing at the address is that listing.
     *    Two or more is ambiguous.
     *  - Otherwise it's a new listing, given a stand-in id below 0.
     *
     * A conflict or an ambiguous address is refused under Skip and Overwrite
     * ('dest' null, with the reason): neither listing is touched, and the listing
     * is left out of every later step. R matching where other Luster listings
     * share its address is fine: the record says which one it is.
     *
     * It follows the address changes runListings() makes as it goes: a listing
     * an earlier row creates (so a later row at the same address shares it, the
     * one way listings may share), and under Overwrite an existing listing's new
     * address, so a later row can't land in it by the address it had before.
     * Only the first row going to a listing gives it its address, as in
     * runListings(), where that row's fields win (C9).
     *
     * @param list<array<string,mixed>> $rows  Fanatically listings, ORDER BY id
     * @param array<string,mixed>       $index existingListingIndex()
     * @return array<int, array{dest: ?int, via: 'record'|'legacy'|'address'|'new'|'refused', refusal: ?string, address: string}>
     *         keyed by Fanatically listing id. 'address' is the addressKey() it was matched by,
     *         which runListings() checks is still the listing's address before writing it.
     */
    private function planListingMatches(array $rows, array $index, bool $overwrite): array
    {
        $matches = [];
        $claimed = []; // destinations a row already goes to
        $nextNew = -1;
        foreach ($rows as $row) {
            $srcId   = (int) ($row['id'] ?? 0);
            $label   = trim((string) ($row['title'] ?? '')) ?: trim((string) ($row['subject'] ?? '')) ?: "listing #{$srcId}";
            $address = self::addressKey((string) ($row['url'] ?? ''));
            $atIt    = $address !== '' ? ($index['urls'][$address] ?? []) : [];

            $recorded = $index['byRecord'][(string) $srcId] ?? null;
            $via      = 'record';
            if ($recorded === null && isset($index['byLegacy'][(string) $srcId])) {
                $recorded = $index['byLegacy'][(string) $srcId];
                $via      = 'legacy';
            }

            if ($recorded !== null) {
                if ($atIt !== [] && !in_array($recorded, $atIt, true)) {
                    $matches[$srcId] = ['dest' => null, 'via' => 'refused', 'address' => $address, 'refusal' =>
                        "Fanatically listing #{$srcId} ({$label}) was imported before as " . self::quotedTitles($index, [$recorded])
                        . ', but its address now belongs to ' . self::quotedTitles($index, $atIt) . ' in Luster. It wasn\'t imported, so '
                        . "neither listing changes. Check which one is right and change the other one's address, then import again."];
                    continue;
                }
                $dest = $recorded;
            } elseif (count($atIt) === 1) {
                $dest = $atIt[0];
                $via  = 'address';
            } elseif ($atIt !== []) {
                $matches[$srcId] = ['dest' => null, 'via' => 'refused', 'address' => $address, 'refusal' =>
                    'Luster has more than one listing at the address of Fanatically listing #' . $srcId . " ({$label}): "
                    . self::quotedTitles($index, $atIt) . ". It wasn't imported, so it can't land in the wrong one. "
                    . 'Give one of them a different address, then import again.'];
                continue;
            } else {
                $dest = $nextNew--;
                $via  = 'new';
                $index['titles'][$dest] = $label;
            }

            // The listing takes this address when it's new, or under Overwrite, but
            // only from the first (lowest id) Fanatically listing going there:
            // runListings() gives it that one's fields, address included (C9).
            if (!isset($claimed[$dest]) && ($via === 'new' || $overwrite)) {
                self::moveListingAddress($index['urls'], $dest, $address);
            }
            $claimed[$dest] = true;
            $matches[$srcId] = ['dest' => $dest, 'via' => $via, 'address' => $address, 'refusal' => null];
        }
        return $matches;
    }

    /**
     * How addresses are compared: ListingAdminSourceKey::normalizeUrl(), so
     * http/https and capitals in the domain don't matter, and capitals in folder
     * names do ('/Moon' and '/moon' can be different folders). '' for none.
     */
    private static function addressKey(string $url): string
    {
        return ListingAdminSourceKey::normalizeUrl($url);
    }

    /**
     * Gives a listing its new address in the planner's index: it's dropped from
     * every address it was at, so a later row at an old address can't land in it.
     *
     * @param array<string, list<int>> $urls
     */
    private static function moveListingAddress(array &$urls, int $listingId, string $address): void
    {
        foreach ($urls as $key => $ids) {
            $left = array_values(array_filter($ids, static fn(int $id): bool => $id !== $listingId));
            if ($left === []) {
                unset($urls[$key]);
            } else {
                $urls[$key] = $left;
            }
        }
        if ($address !== '') {
            $urls[$address][] = $listingId;
        }
    }

    /**
     * Luster listings by name, for a message: "Moon" or "Moon" and "Luna".
     *
     * @param array<string,mixed> $index existingListingIndex()
     * @param list<int>           $ids
     */
    private static function quotedTitles(array $index, array $ids): string
    {
        $names = array_map(static function (int $id) use ($index): string {
            $title = trim((string) ($index['titles'][$id] ?? ''));
            return $title !== '' ? "\"{$title}\"" : "listing #{$id}";
        }, $ids);
        $last = array_pop($names);
        return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
    }

    /**
     * Every table in the target database. Throws when they can't be listed: an
     * empty list would let a new listing be handed a table that's already there.
     *
     * @return list<string>
     */
    private function physicalTableNames(PDO $target): array
    {
        $st = $target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $target->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            : $target->query('SHOW TABLES');
        if ($st === false) {
            throw new ImportFailure("Couldn't list the database's tables.");
        }
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Luster's own tables and the listing registries: never a member table. */
    private function isProtectedTableName(string $table): bool
    {
        $lower = strtolower($table);
        return str_starts_with($lower, 'lstr_')
            || in_array($lower, ['owned', 'enth_fanlistings', 'enth_listings'], true);
    }

    /**
     * Whether an existing table has the columns MemberRepo needs for this
     * schema, so it's safe to add field columns to and write members into.
     *
     * @param array<string,true> $columns
     */
    private function looksLikeMemberTable(array $columns, bool $isOwned): bool
    {
        $required = ['email', 'name', 'country', 'url', 'password', $isOwned ? 'pending' : 'approved'];
        foreach ($required as $column) {
            if (!isset($columns[$column])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The columns a member table has, as lowercase name => true, or null when the
     * table doesn't exist. Throws when the columns couldn't be read: treating that
     * as "no table" would hide a listing's own columns from the field plan.
     *
     * @return array<string,true>|null
     */
    private function memberTableColumns(PDO $target, string $table): ?array
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return null;
        }

        if ($target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $target->query("PRAGMA table_info(`{$table}`)");
            if ($st === false) {
                throw new ImportFailure("Couldn't read the columns of {$table}.");
            }
            $names = array_column($st->fetchAll(PDO::FETCH_ASSOC), 'name');
        } else {
            $st = $target->prepare(
                'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
            );
            if ($st === false || !$st->execute(['t' => $table])) {
                throw new ImportFailure("Couldn't read the columns of {$table}.");
            }
            $names = $st->fetchAll(PDO::FETCH_COLUMN);
        }

        if ($names === []) {
            return null;
        }
        $columns = [];
        foreach ($names as $name) {
            $columns[strtolower((string) $name)] = true;
        }
        return $columns;
    }

    /**
     * Creates a per-listing member table in the shape MemberRepo reads for this
     * schema. Unprefixed: email is the key and pending=1 means queued. Standard
     * enth_: an id key, approved=1 means approved, and an updated timestamp that
     * approvals and edits stamp. Custom field columns are TEXT NULL, the same as
     * the admin Fields page adds them.
     *
     * @param list<string> $fieldColumns Final column names (already prefixed for enth_)
     */
    private function createMemberTable(PDO $target, string $table, array $fieldColumns, bool $isOwned): void
    {
        $sqlite = $target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        $extra = [];
        foreach ($fieldColumns as $column) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
                $extra[] = "`{$column}` TEXT NULL";
            }
        }

        if ($isOwned) {
            $cols = $sqlite
                ? ["`email` TEXT NOT NULL", "`name` TEXT NOT NULL DEFAULT ''", "`country` TEXT NOT NULL DEFAULT ''",
                   "`url` TEXT NOT NULL DEFAULT ''", '`pending` INTEGER NOT NULL DEFAULT 0', "`password` TEXT NOT NULL DEFAULT ''",
                   '`showemail` INTEGER NOT NULL DEFAULT 1', '`showurl` INTEGER NOT NULL DEFAULT 1', '`added` TEXT NULL']
                : ['`email` ' . self::newMemberEmailType() . ' NOT NULL', "`name` VARCHAR(100) NOT NULL DEFAULT ''", "`country` VARCHAR(100) NOT NULL DEFAULT ''",
                   "`url` VARCHAR(500) NOT NULL DEFAULT ''", '`pending` TINYINT(1) NOT NULL DEFAULT 0', "`password` VARCHAR(255) NOT NULL DEFAULT ''",
                   '`showemail` TINYINT(1) NOT NULL DEFAULT 1', '`showurl` TINYINT(1) NOT NULL DEFAULT 1', '`added` DATE NULL'];
            $keys = ['PRIMARY KEY (`email`)'];
        } else {
            $cols = $sqlite
                ? ['`id` INTEGER PRIMARY KEY AUTOINCREMENT', '`email` TEXT NOT NULL UNIQUE', "`name` TEXT NOT NULL DEFAULT ''",
                   "`country` TEXT NOT NULL DEFAULT ''", "`url` TEXT NOT NULL DEFAULT ''", '`approved` INTEGER NOT NULL DEFAULT 0',
                   "`password` TEXT NOT NULL DEFAULT ''", '`showemail` INTEGER NOT NULL DEFAULT 1', '`showurl` INTEGER NOT NULL DEFAULT 1',
                   '`added` TEXT NULL', '`updated` TEXT NULL']
                : ['`id` INT UNSIGNED NOT NULL AUTO_INCREMENT', '`email` ' . self::newMemberEmailType() . ' NOT NULL', "`name` VARCHAR(100) NOT NULL DEFAULT ''",
                   "`country` VARCHAR(100) NOT NULL DEFAULT ''", "`url` VARCHAR(500) NOT NULL DEFAULT ''", '`approved` TINYINT(1) NOT NULL DEFAULT 0',
                   "`password` VARCHAR(255) NOT NULL DEFAULT ''", '`showemail` TINYINT(1) NOT NULL DEFAULT 1', '`showurl` TINYINT(1) NOT NULL DEFAULT 1',
                   '`added` DATE NULL', '`updated` DATETIME NULL'];
            $keys = $sqlite ? [] : ['PRIMARY KEY (`id`)', 'UNIQUE KEY `uq_email` (`email`)'];
        }

        $body   = implode(",\n  ", array_merge($cols, $extra, $keys));
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=' . self::NEW_MEMBER_TABLE_CHARSET . ' COLLATE=' . self::NEW_MEMBER_TABLE_COLLATION;
        $target->exec("CREATE TABLE IF NOT EXISTS `{$table}` (\n  {$body}\n){$suffix}");
    }

    /** The email column's type in a new member table on MySQL and MariaDB: VARCHAR(255). */
    private static function newMemberEmailType(): string
    {
        return strtoupper(self::NEW_MEMBER_EMAIL_TYPE) . '(' . self::NEW_MEMBER_EMAIL_LENGTH . ')';
    }

    /**
     * Adds missing custom field columns to an existing member table (Overwrite
     * only), as TEXT NULL like the admin Fields page does.
     *
     * @param list<string> $columns Final column names
     */
    private function addMemberColumns(PDO $target, string $table, array $columns): void
    {
        foreach ($columns as $column) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
                $target->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` TEXT NULL");
            }
        }
    }

    private function detectTargetSchema(PDO $target): string
    {
        $driver = $target->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $st = $target->query("SELECT name FROM sqlite_master WHERE type='table' AND name='owned'");
            return $st->fetchColumn() !== false ? 'enthusiast_unprefixed' : 'enthusiast_enth';
        }
        $st = $target->query("SHOW TABLES LIKE 'owned'");
        return ($st && $st->fetchColumn() !== false) ? 'enthusiast_unprefixed' : 'enthusiast_enth';
    }

    /** @return array{0:string, 1:string, 2:bool} */
    private function targetRegistryInfo(string $targetSchema): array
    {
        $isOwned = ($targetSchema === 'enthusiast_unprefixed');
        return [$isOwned ? 'owned' : 'enth_fanlistings', $isOwned ? 'listingid' : 'id', $isOwned];
    }

    /**
     * A new member table name from the listing subject. $existing holds every
     * name already taken (lowercase): other listings' tables and every table in
     * the database. Names starting with lstr_ are Luster's own (an add-on not
     * installed yet may still create one), so those get an fl_ prefix.
     *
     * @param array<string,true> $existing
     */
    private function generateDbtable(string $subject, array $existing): string
    {
        $base = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $subject));
        $base = trim($base, '_') ?: 'listing';
        if (str_starts_with($base, 'lstr_')) {
            $base = 'fl_' . $base;
        }
        if (strlen($base) > 50) {
            $base = substr($base, 0, 50);
        }
        $candidate = $base;
        $i = 2;
        while (isset($existing[$candidate])) {
            $candidate = $base . '_' . $i++;
        }
        return $candidate;
    }

    private function sanitizeFieldName(string $name): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_]/', '_', strtolower($name));
        $safe = preg_replace('/_{2,}/', '_', (string) $safe);
        $safe = trim((string) $safe, '_');
        if ($safe !== '' && ctype_digit($safe[0])) {
            $safe = 'f_' . $safe;
        }
        return substr((string) $safe, 0, 64);
    }

    /**
     * Fanatically's site-wide settings ({p}settings key/value rows). Empty when the
     * table can't be read.
     *
     * @return array<string,string>
     */
    private function readGlobalSettings(PDO $source, string $p): array
    {
        $globalSettings = [];
        try {
            $st = $source->query("SELECT setting_key, setting_value FROM `{$p}settings`");
            foreach ($st ? $st->fetchAll() : [] as $row) {
                $globalSettings[(string) $row['setting_key']] = (string) $row['setting_value'];
            }
        } catch (\Throwable) {}

        return $globalSettings;
    }

    // -----------------------------------------------------------------------
    // Source identity (FanaticallySourceKey)
    // -----------------------------------------------------------------------

    /**
     * Works out which Fanatically site this is ($sourceKey) at the start of a
     * preview or import, and returns why the import can't go ahead, or null.
     *
     * A typed Source ID is always checked, and a bad one always refuses. Without
     * one, the site's own address is only read when a step that keeps records
     * under the key is ticked (usesSourceKey()); then a site with no address, or
     * one that isn't a web address, refuses, and so does a settings table that
     * can't be read. Nothing has been written when it refuses.
     */
    private function resolveSourceKey(PDO $source, string $p, ImportOptions $options, bool $always = false): ?string
    {
        $this->sourceKey       = null;
        $this->sourceKeyOrigin = '';

        // Compare always reads this site's records ($always), whatever the run imported.
        if (!$always && $options->fnSourceId === '' && !self::usesSourceKey($options)) {
            return null;
        }

        $siteUrl = '';
        if ($options->fnSourceId === '') {
            try {
                $st = $source->prepare("SELECT setting_value FROM `{$p}settings` WHERE setting_key = 'site_url'");
                if ($st === false || !$st->execute()) {
                    return self::SITE_URL_UNREADABLE;
                }
                $found = $st->fetchColumn();
                $st->closeCursor();
                $siteUrl = $found === false || $found === null ? '' : (string) $found;
            } catch (\Throwable) {
                return self::SITE_URL_UNREADABLE;
            }
        }

        try {
            $resolved = FanaticallySourceKey::resolve($options->fnSourceId, $siteUrl, $options->fnTablePrefix);
        } catch (\RuntimeException $e) {
            return ImportError::message($e);
        }

        if ($resolved['key'] === null) {
            return $resolved['origin'] === 'unusable'
                ? FanaticallySourceKey::unusableAddressMessage($siteUrl)
                : FanaticallySourceKey::NO_ADDRESS_MESSAGE;
        }

        $this->sourceKey       = $resolved['key'];
        $this->sourceKeyOrigin = $resolved['origin'];
        return null;
    }

    /**
     * Whether the import keeps records under the source key ('fanatically:<key>'):
     * listings, categories, joined listings, wishes, affiliates and adoption
     * applications (lstr_import_records), and codes (import_ref). Categories,
     * wishes, joined listings, collective affiliates and collective codes can run
     * without Listings, so each counts on its own. Members and KIM don't.
     */
    private static function usesSourceKey(ImportOptions $options): bool
    {
        return $options->importListings
            || $options->importCategories
            || $options->importJoined
            || $options->importWishlist
            || $options->importAffiliates
            || $options->importCodes
            || $options->fnImportAdoption;
    }

    /**
     * This site's listing record source ('fanatically:<key>'). A step that writes
     * or reads records only runs after resolveSourceKey() found the key, so a
     * missing one is a bug, never a reason to fall back to the shared records.
     */
    private function listingRefSource(): string
    {
        return FanaticallySourceKey::refSource($this->knownSourceKey());
    }

    /** This site's source key, for a step that only runs after resolveSourceKey() found it. See listingRefSource(). */
    private function knownSourceKey(): string
    {
        if ($this->sourceKey === null) {
            throw new \LogicException('The Fanatically source key was used before it was worked out.');
        }
        return $this->sourceKey;
    }

    /** The preview's note on the Owned Listings row: which Source ID records go under. */
    private function sourceIdPreviewNote(): string
    {
        return $this->sourceKeyOrigin === 'override'
            ? "Listings will be saved under the Source ID you entered: {$this->sourceKey}."
            : "Listings will be saved under Source ID {$this->sourceKey}, worked out from this Fanatically site's Installation URL. "
                . 'Running the import again finds them by it.';
    }

    // -----------------------------------------------------------------------
    // Import records (lstr_import_records, Migration 115)
    // -----------------------------------------------------------------------

    /**
     * Whether a ticked step keeps import records: categories, joined listings,
     * wishes, affiliates, adoption applications and queued updates (which also need
     * Migration 115's lstr_pending_updates.import_ref).
     *
     * @param array<string,bool> $caps
     */
    private static function usesImportRecords(ImportOptions $options, array $caps): bool
    {
        return $options->importCategories
            || $options->importJoined
            || $options->importAffiliates
            || ($options->importWishlist && ($caps['has_wishlist'] ?? false))
            || ($options->fnImportAdoption && ($caps['has_adoption'] ?? false))
            || ($options->importMembers && $options->importListings && ($caps['has_pending_update'] ?? false));
    }

    /**
     * Why the import can't keep its records, or null when it can or doesn't need
     * to. Worked out before anything is written.
     *
     * @param array<string,bool> $caps
     */
    private function importRecordsRefusal(PDO $target, ImportOptions $options, array $caps): ?string
    {
        if (!self::usesImportRecords($options, $caps)) {
            return null;
        }
        try {
            return (new ImportRecordRepo($target))->isAvailable() ? null : self::RECORDS_NEED_MIGRATION;
        } catch (\Throwable) {
            return self::TARGET_UNREADABLE;
        }
    }

    /**
     * The import record a save writes for one row from this site.
     *
     * @return array{source: string, entity: string, external_id: string, placement: string, fingerprint: ?string}
     */
    private function importRecord(string $entity, string $externalId, string $placement = '', ?string $fingerprint = null): array
    {
        return [
            'source'      => $this->listingRefSource(),
            'entity'      => $entity,
            'external_id' => $externalId,
            'placement'   => $placement,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * The one Luster row a source row with no record can claim (R4): of the rows
     * it naturally matches, the ones no other record holds and this run hasn't
     * claimed. One left is that row. None means a new row. More than one means it
     * isn't imported, because picking one could pick the wrong one.
     *
     * @param list<int>       $candidates
     * @param array<int,true> $held       Rows a record points at, plus ones this run claimed or added.
     * @return array{0: ?int, 1: int} The row, and how many rows it could be.
     */
    private static function claimable(array $candidates, array $held): array
    {
        $free = array_values(array_filter(array_unique($candidates), static fn(int $id): bool => !isset($held[$id])));
        return count($free) === 1 ? [$free[0], 1] : [null, count($free)];
    }

    /**
     * Which Luster row a joined listing, wish or adoption application goes to (R4):
     * the one its import record points at, while $stillThere says that's still the
     * right one; otherwise, when it has something to match by ($mayClaim), the one
     * row among $candidates no other record holds (claimable()). Run and the Preview
     * walk both ask it.
     *
     * @param list<int>       $candidates
     * @param array<int,true> $held
     * @return array{0: ?int, 1: int, 2: bool} the row (null: a new one), how many it could
     *         be (more than 1: it isn't imported), and whether it's being claimed
     */
    private static function recordOrClaim(?int $recorded, bool $stillThere, array $candidates, array $held, bool $mayClaim): array
    {
        if ($recorded !== null && $stillThere) {
            return [$recorded, 1, false];
        }
        if (!$mayClaim) {
            return [null, 0, false];
        }
        [$rowId, $could] = self::claimable($candidates, $held);
        return [$rowId, $could, $rowId !== null];
    }

    /**
     * What a save that didn't work means for its step (RecordedRowWriter's outcome):
     * the error to show, and whether the step stops. Everything put back: that row
     * isn't imported and the step goes on. Something that couldn't be put back or
     * checked: the step stops, so a retry can't add a copy or lose a row. A
     * transaction left open stops the import.
     *
     * @param array{outcome: string, id: int, error: string, left: list<string>} $result
     * @return array{error: string, stop: bool}
     */
    private function failedSave(string $label, array $result): array
    {
        if ($result['outcome'] === RecordedRowWriter::LEFT_OPEN) {
            $this->transactionLeftOpen = true;
            return ['error' => "{$label}: {$result['error']}, and Luster couldn't finish undoing it.", 'stop' => true];
        }
        if ($result['outcome'] === RecordedRowWriter::STOP) {
            return [
                'error' => "{$label}: {$result['error']}, and " . implode('; ', $result['left'])
                    . ". The rest of this step wasn't imported, so nothing gets copied or lost. Check that in Luster, then import again.",
                'stop'  => true,
            ];
        }
        return ['error' => "{$label}: {$result['error']}, so it wasn't imported.", 'stop' => false];
    }

    /**
     * The rows of a read that has to work: a failure throws, never comes back empty.
     *
     * @return list<array<string,mixed>>
     */
    private static function strictRows(PDO $pdo, string $sql): array
    {
        $st = $pdo->query($sql);
        if ($st === false) {
            throw new ImportFailure("the database didn't answer");
        }
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** How a joined listing, wish or affiliate address is compared: lowercase, no trailing slash. */
    private static function rowAddressKey(string $url): string
    {
        return strtolower(rtrim(trim($url), '/'));
    }

    /** The results' note on the Owned Listings row: the Source ID, and where the bridge needs it. */
    private function sourceIdResultNote(): string
    {
        return "Source ID for this Fanatically site: {$this->sourceKey}. If you import more than one Fanatically site into "
            . "this Luster, set LUSTER_FN_SOURCE to \"{$this->sourceKey}\" in this site's luster-bridge.php, so its pages "
            . 'only use this site\'s listings. The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has a '
            . 'download for each site with it filled in.';
    }

    /**
     * Fanatically approves new joins automatically unless hold_for_approval is on
     * (it's off by default). Luster always holds new joins for approval, so the
     * owner is told when that changes for them. Members brought over keep their
     * own approval status either way.
     *
     * @param array<string,string> $globalSettings
     */
    private function joinApprovalNote(array $globalSettings): ?string
    {
        $holdsJoins = isset($globalSettings['hold_for_approval'])
            && (int) $globalSettings['hold_for_approval'] !== 0;

        return $holdsJoins
            ? null
            : 'Fanatically approved new joins automatically. Luster holds every new join for approval, '
                . 'so new members will wait in the pending queue. Imported members keep their current approval status.';
    }

    /**
     * Fanatically can be set not to email new members. That isn't copied: Luster's join
     * email can carry their password and a reset link, so switching it off for them could
     * leave a fan with no way in. The owner is told, and told where to turn it off.
     *
     * @param array<string,string> $globalSettings
     */
    private function joinEmailNote(array $globalSettings): ?string
    {
        $sendsNothing = isset($globalSettings['notify_member_on_join'])
            && (int) $globalSettings['notify_member_on_join'] === 0;

        return $sendsNothing
            ? 'Fanatically was set not to email new members when they joined. Luster sends them a join email, '
                . 'which can include their password and a reset link. You can turn it off on the Emails page.'
            : null;
    }

    /**
     * @param array<string,string> $globalSettings  Key/value rows from {p}settings (all listings share these)
     */
    private function upsertListingSettings(
        PDO $target, int $listingId, string $approvedBy,
        ?string $lastUpdated, array $globalSettings, int $forAdoption,
        string $description
    ): void {
        $lu = $lastUpdated ? date('Y-m-d', strtotime($lastUpdated)) : null;

        // Fanatically behaviour flags live in the global settings table, not per listing.
        //
        // hold_for_approval isn't copied: Luster holds every new join for approval.
        // joinApprovalNote() tells the owner when Fanatically was approving them
        // automatically.

        // hold_update_for_approval=1 → queue_updates=1; 0 or absent → 0
        $queueUpdates = isset($globalSettings['hold_update_for_approval'])
            ? ((int) $globalSettings['hold_update_for_approval'] ? 1 : 0)
            : 0;

        // approved_by is ENUM('','tfl','tafl') NOT NULL DEFAULT '' — never store null
        $lstrApprovedBy = in_array($approvedBy, ['tfl', 'tafl'], true) ? $approvedBy : '';

        try {
            $st = $target->prepare('SELECT fanlisting_id FROM lstr_fanlisting_settings WHERE fanlisting_id=:id');
            $st->execute(['id' => $listingId]);
            $exists = $st->fetchColumn() !== false;

            if ($exists) {
                // Overwrite: the description is Fanatically's, so an empty one there
                // clears Luster's. (Skip never gets here: fillListingBlanks().)
                $target->prepare(
                    'UPDATE lstr_fanlisting_settings
                     SET last_updated=:lu, approved_by=:ab, queue_updates=:qu, description=:description
                     WHERE fanlisting_id=:id'
                )->execute([
                    'lu' => $lu,  'ab' => $lstrApprovedBy,
                    'qu' => $queueUpdates, 'id' => $listingId,
                    'description' => $description !== '' ? $description : null,
                ]);
            } else {
                $hasAffApply = $this->tableHasColumn($target, 'lstr_fanlisting_settings', 'affiliate_apply_enabled');
                $affCol = $hasAffApply ? ', affiliate_apply_enabled' : '';
                $affVal = $hasAffApply ? ', 1'                       : '';
                $target->prepare(
                    "INSERT INTO lstr_fanlisting_settings
                       (fanlisting_id, last_updated, approved_by, queue_updates, description{$affCol})
                     VALUES (:id, :lu, :ab, :qu, :description{$affVal})"
                )->execute([
                    'id' => $listingId, 'lu' => $lu,    'ab' => $lstrApprovedBy,
                    'qu' => $queueUpdates,
                    'description' => $description ?: null,
                ]);
            }
        } catch (\Throwable) {}

        // for_adoption lives in an optional Adoption add-on column.
        // Always attempt the UPDATE (including 0) so overwrite mode can clear an existing 1.
        // Try silently; if the column doesn't exist (add-on not installed) the catch discards it.
        try {
            $target->prepare(
                'UPDATE lstr_fanlisting_settings SET for_adoption=:fa WHERE fanlisting_id=:id'
            )->execute(['fa' => $forAdoption, 'id' => $listingId]);
        } catch (\Throwable) {}
    }

    /**
     * Skip, on a listing Luster already has: fills in only what Luster's listing
     * leaves blank (NULL or ''), its opened date and its description, and changes
     * nothing else (S3). A listing with no settings row yet gets one holding just
     * the description, the way Luster's own settings pages add one.
     *
     * Whether anything was filled in comes from the row counts: each UPDATE only
     * matches a blank and writes something that isn't, so every row it matches
     * changes, which MySQL, MariaDB and SQLite all report the same way.
     *
     * @return array{0: string, 1: bool} '' when done or what couldn't be filled in, and whether anything was
     */
    private function fillListingBlanks(PDO $target, bool $isOwned, int $listingId, string $openedDate, string $description): array
    {
        $failed = [];
        $filled = false;
        if ($openedDate !== '') {
            $idCol = $isOwned ? 'listingid' : 'id';
            $tbl   = $isOwned ? '`owned`' : '`enth_fanlistings`';
            try {
                // CAST(opened AS CHAR) keeps MySQL's strict mode from refusing '' as a date.
                $st = $target->prepare(
                    "UPDATE {$tbl} SET opened = :opened WHERE {$idCol} = :id AND (opened IS NULL OR CAST(opened AS CHAR) = '')"
                );
                $st->execute(['opened' => $openedDate, 'id' => $listingId]);
                $filled = $st->rowCount() > 0;
            } catch (\Throwable $e) {
                $failed[] = 'its opened date (' . ImportError::detail($e) . ')';
            }
        }
        if ($description !== '') {
            try {
                $st = $target->prepare('SELECT COUNT(*) FROM lstr_fanlisting_settings WHERE fanlisting_id = :id');
                $st->execute(['id' => $listingId]);
                if ((int) $st->fetchColumn() === 0) {
                    $target->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, description) VALUES (:id, :description)')
                        ->execute(['id' => $listingId, 'description' => $description]);
                    $filled = true;
                } else {
                    $st = $target->prepare(
                        "UPDATE lstr_fanlisting_settings SET description = :description
                          WHERE fanlisting_id = :id AND (description IS NULL OR description = '')"
                    );
                    $st->execute(['id' => $listingId, 'description' => $description]);
                    $filled = $filled || $st->rowCount() > 0;
                }
            } catch (\Throwable $e) {
                $failed[] = 'its description (' . ImportError::detail($e) . ')';
            }
        }
        return [
            $failed === []
                ? ''
                : 'Skip only fills in what this listing leaves blank in Luster, and Luster couldn\'t do that for '
                    . implode(' or ', $failed) . '. Nothing else was changed. Import again to try once more.',
            $filled,
        ];
    }

    /**
     * Each Fanatically listing's name for a message, by its id.
     *
     * @param list<array<string,mixed>> $rows Fanatically listings
     * @return array<int,string>
     */
    private static function listingLabels(array $rows): array
    {
        $labels = [];
        foreach ($rows as $row) {
            $labels[(int) ($row['id'] ?? 0)] = trim((string) ($row['title'] ?? '')) ?: trim((string) ($row['subject'] ?? '')) ?: 'Untitled';
        }
        return $labels;
    }

    /**
     * For each Luster listing the import plans to write, the Fanatically listing
     * whose own fields it gets: the one with the lowest id going there (C9). The
     * others going there add only what combines (records, categories, members and
     * so on), so the result doesn't depend on which was imported last.
     *
     * @param array<int, array{dest: ?int}> $listingMatches planListingMatches()
     * @return array<int,int> planned destination => Fanatically listing id
     */
    private static function listingLeads(array $listingMatches): array
    {
        $leads = [];
        foreach ($listingMatches as $srcId => $match) {
            $dest = $match['dest'];
            if ($dest !== null && (!isset($leads[$dest]) || (int) $srcId < $leads[$dest])) {
                $leads[$dest] = (int) $srcId;
            }
        }
        return $leads;
    }

    /**
     * One note for each Luster listing several Fanatically listings go into,
     * naming the one its own fields come from (C9). Preview and results.
     *
     * @param array<int, array{dest: ?int}> $listingMatches planListingMatches()
     * @param array<int,string>             $labels         listingLabels(); listings missing from it are left out
     * @return list<string>
     */
    private static function sharedListingNotes(array $listingMatches, array $labels): array
    {
        $groups = [];
        foreach ($listingMatches as $srcId => $match) {
            if ($match['dest'] !== null && isset($labels[$srcId])) {
                $groups[$match['dest']][] = (int) $srcId;
            }
        }

        $notes = [];
        foreach ($groups as $srcIds) {
            if (count($srcIds) < 2) {
                continue;
            }
            sort($srcIds);
            $names = array_map(static fn(int $id): string => "\"{$labels[$id]}\" (#{$id})", $srcIds);
            $lead  = $names[0];
            $last  = array_pop($names);
            $notes[] = 'Fanatically listings ' . implode(', ', $names) . " and {$last} go into the same Luster listing. "
                . "Its title, description, dates, picture and settings come from {$lead}, the one with the lowest ID, every time you import. "
                . 'Members, codes and everything else from all of them go into it.';
        }
        return $notes;
    }

    /** How a note ends when the old Listing Admin and Enthusiast numbers stay as they were (rebuildOrigins()). */
    private const ORIGINS_KEPT = "So Luster didn't update the old Listing Admin and Enthusiast numbers this time, "
        . 'and the ones from the last import are kept.';

    /**
     * Saves the old Listing Admin and Enthusiast numbers Fanatically kept for its
     * listings (data_source, ext_listing_id) as this site's origin links
     * (FanaticallySourceKey::originSource(), external_id = the old number), so the
     * old pages of a listing that went Listing Admin or Enthusiast -> Fanatically
     * -> Luster can find it. At the end of every Listings step, Skip included: a
     * listing whose own fields didn't change can still have a new origin (C16).
     * run() calls it after the member tables are set up, so their errors count too.
     *
     * The links are rebuilt as a whole set, never one at a time with REPLACE,
     * which would hand a number to whichever listing came last (C2):
     * - a number belongs to the Luster listing of the Fanatically listing with
     *   the lowest ID that carries it (the C9 rule), and the others with it are
     *   named on the results page;
     * - one transaction reads this site's links, deletes the ones whose number is
     *   gone or whose listing changed, inserts the new ones with a plain INSERT,
     *   and reads the set back to compare it.
     *
     * The previous set stays as it is, and the note says why, when the step had
     * errors, when a listing's number can't be read, or when the listing a number
     * belongs to wasn't imported. A data_source Luster doesn't know is left out
     * with a note: no import ever saved one, so leaving it out loses nothing.
     *
     * @param list<array<string,mixed>> $srcListings  runListings()' read, ORDER BY id
     * @param array<int,int>            $listingIdMap Fanatically listing id => the Luster listing it went into
     * @param bool                      $stepFailed   Whether the Owned Listings row has errors
     * @return array{0: list<string>, 1: list<string>} [notes, errors]
     */
    private function rebuildOrigins(PDO $target, array $srcListings, array $listingIdMap, bool $stepFailed): array
    {
        $labels   = self::listingLabels($srcListings);
        $carriers = []; // script => [old number => Fanatically ids carrying it]
        $notes    = [];
        $unread   = [];
        foreach ($srcListings as $row) {
            $srcId  = (int) ($row['id'] ?? 0);
            $named  = "Fanatically listing #{$srcId} (" . ($labels[$srcId] ?? 'Untitled') . ')';
            if (!array_key_exists('data_source', $row) || !array_key_exists('ext_listing_id', $row)) {
                $unread[] = $named;
                continue;
            }
            $script = $row['data_source'];
            if ($script === null || $script === '' || $script === 'native') {
                continue;
            }
            if (!is_string($script) || !isset(FanaticallySourceKey::ORIGIN_SCRIPTS[$script])) {
                $shown   = mb_substr(is_scalar($script) ? (string) $script : '?', 0, 30, 'UTF-8');
                $notes[] = "{$named} came from \"{$shown}\", which Luster doesn't keep old numbers for. "
                    . 'Set $luster_listing_id on its old pages.';
                continue;
            }
            $number = self::originNumber($row['ext_listing_id']);
            if ($number === null) {
                $unread[] = $named;
                continue;
            }
            if ($number > 0) {
                $carriers[$script][$number][] = $srcId;
            }
        }

        if ($stepFailed) {
            if ($carriers !== [] || $unread !== []) {
                $notes[] = 'Some listings came into Fanatically from Listing Admin or Enthusiast, and this step had errors. ' . self::ORIGINS_KEPT;
            }
            return [$notes, []];
        }
        if ($unread !== []) {
            $notes[] = 'Luster couldn\'t read which script ' . implode(', ', $unread) . ' came from, or its number there. ' . self::ORIGINS_KEPT;
            return [$notes, []];
        }

        $key        = $this->knownSourceKey();
        $want       = []; // source => [old number => Luster listing id]
        $unresolved = [];
        $shared     = [];
        $nameOf     = static fn(int $id): string => '"' . ($labels[$id] ?? 'Untitled') . "\" (#{$id})";
        $listOf     = static function (array $ids) use ($nameOf): string {
            $names = array_map($nameOf, $ids);
            $last  = array_pop($names);
            return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
        };
        foreach (FanaticallySourceKey::ORIGIN_SCRIPTS as $script => $about) {
            $source        = FanaticallySourceKey::originSource($script, $key);
            $want[$source] = [];
            $numbers       = $carriers[$script] ?? [];
            ksort($numbers);
            foreach ($numbers as $number => $srcIds) {
                sort($srcIds);
                $owner = $srcIds[0];
                if (!isset($listingIdMap[$owner])) {
                    $unresolved[] = "Old pages for {$about['name']} listing #{$number} belong to Fanatically listing {$nameOf($owner)}, which wasn't imported.";
                    continue;
                }
                $want[$source][(string) $number] = (int) $listingIdMap[$owner];

                // Only the ones in another Luster listing need their pages changed.
                $elsewhere = array_values(array_filter(
                    array_slice($srcIds, 1),
                    static fn(int $id): bool => isset($listingIdMap[$id]) && (int) $listingIdMap[$id] !== (int) $listingIdMap[$owner]
                ));
                if ($elsewhere !== []) {
                    $shared[] = "{$about['name']} listing #{$number} was on " . (count($srcIds) === 2 ? 'two' : count($srcIds))
                        . " Fanatically listings: {$listOf($srcIds)}. Old pages for #{$number} show {$nameOf($owner)}. "
                        . "Set \$luster_listing_id on the pages of {$listOf($elsewhere)}.";
                }
            }
        }
        if ($unresolved !== []) {
            $notes[] = implode(' ', $unresolved) . ' ' . self::ORIGINS_KEPT
                . (count($unresolved) === 1 ? " Import again once it's imported." : " Import again once they're imported.");
            return [$notes, []];
        }

        try {
            $target->beginTransaction();
            $before  = self::readOrigins($target, array_keys($want));
            $delete  = null;
            $insert  = null;
            $removed = 0;
            foreach ($before as $source => $links) {
                foreach ($links as $number => $listingId) {
                    if (($want[$source][$number] ?? null) !== $listingId) {
                        $delete ??= $target->prepare('DELETE FROM lstr_listing_external_refs WHERE source = :src AND external_id = :eid');
                        $delete->execute(['src' => $source, 'eid' => (string) $number]);
                        $removed += isset($want[$source][$number]) ? 0 : 1;
                    }
                }
            }
            foreach ($want as $source => $links) {
                foreach ($links as $number => $listingId) {
                    if (($before[$source][$number] ?? null) !== $listingId) {
                        $insert ??= $target->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (:lid, :src, :eid)');
                        $insert->execute(['lid' => $listingId, 'src' => $source, 'eid' => (string) $number]);
                    }
                }
            }
            if (self::readOrigins($target, array_keys($want)) !== self::sortedOrigins($want)) {
                throw new ImportFailure("they didn't read back the way they were saved");
            }
            $target->commit();
        } catch (\Throwable $e) {
            $undone = $this->finishFailedTransaction($target)
                ? ' The ones from the last import are kept.'
                : " Luster couldn't finish undoing it either.";
            return [$notes, ["Luster couldn't save the old Listing Admin and Enthusiast numbers Fanatically kept: " . ImportError::detail($e) . '.' . $undone]];
        }

        $saved = [];
        foreach (FanaticallySourceKey::ORIGIN_SCRIPTS as $script => $about) {
            $saved[$script] = count($want[FanaticallySourceKey::originSource($script, $key)]);
        }
        $counted = self::originCounts($saved, '%2$s (%1$d)');
        if ($counted !== '') {
            $notes[] = "Luster saved the old numbers Fanatically kept for listings that came from {$counted}.";
            $notes[] = 'For their old pages, use ' . self::originBridges($saved) . " set up as \"moved through Fanatically\" for Source ID {$key}, "
                . 'and the CodeSort bridge the same way for CodeSort pages that show their codes. '
                . 'The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has the downloads, with the Source ID filled in.';
        }
        if ($removed > 0) {
            $notes[] = "{$removed} old Listing Admin or Enthusiast number(s) an earlier import saved aren't in Fanatically any more, so Luster removed them.";
        }
        return [array_merge($notes, $shared), []];
    }

    /**
     * This site's saved origin links, read strictly, in the order sortedOrigins() gives.
     *
     * @param list<string> $sources FanaticallySourceKey::originSource() values
     * @return array<string, array<string,int>> source => [old number => Luster listing id]
     */
    private static function readOrigins(PDO $target, array $sources): array
    {
        $found = array_fill_keys($sources, []);
        $st    = $target->prepare(
            'SELECT source, external_id, listing_id FROM lstr_listing_external_refs
              WHERE source IN (' . implode(', ', array_fill(0, count($sources), '?')) . ')'
        );
        if ($st === false || !$st->execute($sources)) {
            throw new ImportFailure("the database didn't answer");
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(string) $row['source']][(string) $row['external_id']] = (int) $row['listing_id'];
        }
        return self::sortedOrigins($found);
    }

    /**
     * @param array<string, array<string,int>> $origins
     * @return array<string, array<string,int>> The same, sources and numbers in order
     */
    private static function sortedOrigins(array $origins): array
    {
        ksort($origins, SORT_STRING);
        foreach ($origins as &$links) {
            ksort($links, SORT_STRING);
        }
        unset($links);
        return $origins;
    }

    /** A Fanatically ext_listing_id as a whole number, or null when it isn't one. */
    private static function originNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        return is_string($value) && preg_match('/^[0-9]{1,10}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * "2 from Listing Admin and 1 from Enthusiast" (or with another format), the
     * scripts with none left out. Empty when there are none.
     *
     * @param array<string,int> $counts data_source => how many
     * @param string            $format sprintf() format given the count, then the script's name
     */
    private static function originCounts(array $counts, string $format): string
    {
        $parts = [];
        foreach (FanaticallySourceKey::ORIGIN_SCRIPTS as $script => $about) {
            if (($counts[$script] ?? 0) > 0) {
                $parts[] = sprintf($format, $counts[$script], $about['name']);
            }
        }
        return implode(' and ', $parts);
    }

    /**
     * The bridges the old pages of listings from these scripts use: "the Listing
     * Admin bridge", or "the Listing Admin and Enthusiast bridges". Empty when
     * there are none.
     *
     * @param array<string,int> $counts data_source => how many
     */
    private static function originBridges(array $counts): string
    {
        $names = [];
        foreach (FanaticallySourceKey::ORIGIN_SCRIPTS as $script => $about) {
            if (($counts[$script] ?? 0) > 0) {
                $names[] = $about['name'];
            }
        }
        return match (count($names)) {
            0       => '',
            1       => "the {$names[0]} bridge",
            default => 'the ' . implode(' and ', $names) . ' bridges',
        };
    }

    /**
     * For the preview under Skip: which listings Luster already has will get a
     * blank opened date or description filled in (S3), the only change Skip makes
     * to them. Only the lead of a shared listing fills anything in.
     *
     * @param array<int, array{dest: ?int}> $listingMatches planListingMatches()
     * @param list<array<string,mixed>>     $rows           Fanatically listings
     * @return list<string>
     */
    private function previewSkipFills(PDO $target, bool $isOwned, array $listingMatches, array $rows): array
    {
        $labels = self::listingLabels($rows);
        $leads  = self::listingLeads($listingMatches); // a lead missing from $rows fills nothing, as in runListings()
        $notes  = [];
        try {
            foreach ($rows as $row) {
                $srcId = (int) ($row['id'] ?? 0);
                $dest  = $listingMatches[$srcId]['dest'] ?? null;
                if ($dest === null || $dest <= 0 || ($leads[$dest] ?? null) !== $srcId) {
                    continue;
                }
                $fills = $this->skipFills($target, $isOwned, $dest, (string) ($row['opened_date'] ?? ''), (string) ($row['description'] ?? ''));
                if ($fills !== []) {
                    $notes[] = "\"{$labels[$srcId]}\" is already in Luster, so Skip leaves it as it is, apart from filling in its "
                        . implode(' and ', $fills) . ', which ' . (count($fills) > 1 ? 'are' : 'is') . ' blank there.';
                }
            }
        } catch (\Throwable) {
            return ["Skip leaves listings Luster already has as they are, apart from filling in an opened date or description that's blank there. Luster couldn't check which ones those are."];
        }
        return $notes;
    }

    /**
     * What Skip fills in on a listing Luster already has (fillListingBlanks()): its
     * opened date and description, each only when Fanatically has one and it's blank
     * in Luster (a listing with no settings row has a blank description). For the
     * Preview's notes and its walk, which counts a listing with a fill as updated.
     *
     * Run fills a blank with one UPDATE ... WHERE <it's blank>, and counts it when the
     * database says a row changed, so the database decides both here too: which values
     * are blank (its own `=`, where a description of spaces equals '' under a PAD SPACE
     * collation and doesn't under NO PAD), and whether writing Fanatically's value
     * changes anything. MySQL and MariaDB only count a row whose value really changes;
     * SQLite counts every row the WHERE matches.
     *
     * @return list<string> 'opened date' and/or 'description'
     * @throws \Throwable When Luster's listing can't be read.
     */
    private function skipFills(PDO $target, bool $isOwned, int $listingId, string $openedDate, string $description): array
    {
        $changesOnly = $target->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
        // The blank value the WHERE finds, if any: false when it finds none.
        $blank = static function (string $sql) use ($target, $listingId): string|false|null {
            $st = $target->prepare($sql);
            $st->execute(['id' => $listingId]);
            $row = $st->fetch(PDO::FETCH_NUM);
            $st->closeCursor();
            return $row === false ? false : ($row[0] === null ? null : (string) $row[0]);
        };
        // Whether Run's UPDATE of that blank to $value would count.
        $counts = static fn(string|false|null $found, string $value): bool =>
            $found !== false && !($changesOnly && $found === $value);

        $fills = [];
        if ($openedDate !== '') {
            $idCol = $isOwned ? 'listingid' : 'id';
            $tbl   = $isOwned ? '`owned`' : '`enth_fanlistings`';
            // CAST(opened AS CHAR), as fillListingBlanks() asks it.
            $found = $blank("SELECT opened FROM {$tbl} WHERE {$idCol} = :id AND (opened IS NULL OR CAST(opened AS CHAR) = '')");
            if ($counts($found, $openedDate)) {
                $fills[] = 'opened date';
            }
        }
        if ($description !== '') {
            $st = $target->prepare('SELECT COUNT(*) FROM lstr_fanlisting_settings WHERE fanlisting_id = :id');
            $st->execute(['id' => $listingId]);
            $hasSettings = (int) $st->fetchColumn() > 0;
            $st->closeCursor();
            // No settings row: Run adds one holding the description.
            $found = $hasSettings
                ? $blank("SELECT description FROM lstr_fanlisting_settings WHERE fanlisting_id = :id AND (description IS NULL OR description = '')")
                : null;
            if ($counts($found, $description)) {
                $fills[] = 'description';
            }
        }
        return $fills;
    }

    /**
     * For the preview: what the import does to the categories of listings Luster
     * already has (R7). Overwrite names the ones whose categories change (one
     * with none in Fanatically loses all of its own), Skip the ones that get some
     * because they have none. Without Categories ticked, it says nothing changes,
     * when a listing has categories in Fanatically. Where each Fanatically
     * category goes is the walk's answer (walkCategories(), the way the Categories
     * step works it out). It's still advice: a save that fails changes that, and
     * a failed read leaves the notes out.
     *
     * @param array<string,bool>            $caps
     * @param array<int, array{dest: ?int}> $listingMatches planListingMatches()
     * @param list<array<string,mixed>>     $rows           Fanatically listings
     * @return list<string>
     */
    private function previewListingCategories(
        PDO $source, PDO $target, ImportOptions $options, string $p, array $caps, array $listingMatches, array $rows, FanaticallyRunPlan $plan
    ): array {
        if (!$caps['has_listing_categories']) {
            return [];
        }
        $groups = []; // planned destination => Fanatically listings going there
        foreach ($rows as $row) {
            $srcId = (int) ($row['id'] ?? 0);
            $dest  = $listingMatches[$srcId]['dest'] ?? null;
            if ($dest !== null) {
                $groups[$dest][] = $srcId;
            }
        }
        try {
            $junction = [];
            foreach (self::strictRows($source, "SELECT listing_id, category_id FROM `{$p}listing_categories`") as $r) {
                $junction[(int) $r['listing_id']][] = (int) $r['category_id'];
            }
            if (!$options->importCategories) {
                // Only worth saying when a listing has categories in Fanatically.
                return array_intersect_key($junction, array_flip(array_merge([], ...array_values($groups)))) === []
                    ? []
                    : ["Categories isn't ticked, so listings Luster already has keep their categories, and new ones won't have any yet."];
            }
            // Ticked: a listing with none in Fanatically is still checked, as
            // Overwrite takes off the ones it has in Luster.

            // Where each Fanatically category goes: the walk's map (below 0: one the
            // import would add), or null for one it read but doesn't bring over.
            if ($plan->categoriesUnread !== '') {
                return [];
            }
            $goesTo = [];
            foreach ($plan->categoriesRead as $srcCatId) {
                $goesTo[$srcCatId] = $plan->categoryMap[$srcCatId] ?? null;
            }
            [$regTable, $pkCol, $isOwned] = $this->targetRegistryInfo($this->detectTargetSchema($target));

            $labels    = self::listingLabels($rows);
            $overwrite = $options->conflictStrategy !== 'skip';
            $named     = [];
            foreach ($groups as $dest => $srcIds) {
                if ($dest <= 0) {
                    continue; // a new listing
                }
                sort($srcIds);
                $guess = []; // Luster category id, below 0 for one the import would add
                foreach ($srcIds as $srcId) {
                    foreach ($junction[$srcId] ?? [] as $srcCatId) {
                        if (!array_key_exists($srcCatId, $goesTo)) {
                            continue; // not a category Fanatically has
                        }
                        if ($goesTo[$srcCatId] === null) {
                            continue 3; // not brought over, so its categories are left alone
                        }
                        $id = $goesTo[$srcCatId];
                        if (!in_array($id, $guess, true)) {
                            $guess[] = $id;
                        }
                    }
                }
                $now   = $this->listingCategoriesNow($target, $regTable, $pkCol, $isOwned, $dest);
                $known = array_values(array_filter($guess, static fn(int $id): bool => $id > 0));
                if ($overwrite) {
                    $changes = count($known) < count($guess)
                        || self::sortedIds($known) !== $now['junction']
                        || self::categoryRegistryValues($isOwned, $known) !== $now['registry'];
                } else {
                    $changes = $guess !== [] && self::hasNoCategories($now);
                }
                if ($changes) {
                    $named[] = '"' . $labels[$srcIds[0]] . '"';
                }
            }
        } catch (\Throwable) {
            return [];
        }

        if ($named === []) {
            return [];
        }
        $last = array_pop($named);
        $list = $named === [] ? $last : implode(', ', $named) . " and {$last}";
        return [$overwrite
            ? "These listings' categories change to match Fanatically, which takes off any they only have in Luster: {$list}."
            : "Skip adds categories to these listings, which have none in Luster yet: {$list}."];
    }

    // -----------------------------------------------------------------------
    // Add-on detection
    // -----------------------------------------------------------------------

    /**
     * Returns true if the given PDO connection points to a Luster database
     * (i.e. lstr_admin_users exists). Used to guard add-on table checks so
     * we don't falsely report add-ons missing when the source is a foreign DB.
     */
    private function looksLikeLusterDb(PDO $pdo): bool
    {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name='lstr_admin_users'");
                $st->execute();
                return $st->fetchColumn() !== false;
            }
            $st = $pdo->query("SHOW TABLES LIKE 'lstr_admin_users'");
            return $st && $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function wishlistAddonInstalled(PDO $target): bool
    {
        try {
            $driver = $target->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $target->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name='lstr_wishlist'");
                $st->execute();
                return $st->fetchColumn() !== false;
            }
            $st = $target->query("SHOW TABLES LIKE 'lstr_wishlist'");
            return $st && $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function kimAddonInstalled(PDO $target): bool
    {
        try {
            $driver = $target->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $target->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name='lstr_kim_members'");
                $st->execute();
                return $st->fetchColumn() !== false;
            }
            $st = $target->query("SHOW TABLES LIKE 'lstr_kim_members'");
            return $st && $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function adoptionAddonInstalled(PDO $target): bool
    {
        try {
            $driver = $target->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $target->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name='lstr_adoption_applications'");
                $st->execute();
                return $st->fetchColumn() !== false;
            }
            $st = $target->query("SHOW TABLES LIKE 'lstr_adoption_applications'");
            return $st && $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    // -----------------------------------------------------------------------
    // Status mapping helpers
    // -----------------------------------------------------------------------

    /**
     * Maps Fanatically affiliate/joined link_status to Luster's ENUM value.
     * Fanatically uses 'moved'; Luster uses 'redirect'.
     */
    private function mapLinkStatus(string $fnStatus): string
    {
        return match ($fnStatus) {
            'moved' => 'redirect',
            'ok'    => 'ok',
            'dead'  => 'dead',
            default => 'unchecked',
        };
    }

    /**
     * Maps Fanatically reciprocal_status to Luster's ENUM value.
     * Fanatically uses 'ok'; Luster uses 'found'.
     */
    private function mapReciprocalStatus(string $fnStatus): string
    {
        return match ($fnStatus) {
            'ok'      => 'found',
            'missing' => 'missing',
            default   => 'unchecked',
        };
    }

    /**
     * Persists field definitions to the listing registry's additional-fields
     * column, merging with whatever is already there. Existing entries (by
     * name) are never overwritten, so this is safe to call on every import
     * pass without clobbering a field an admin has since re-typed via the
     * Fields UI — it only ever adds genuinely new names.
     *
     * Preserves label/required/options from Fanatically's own custom_fields
     * JSON when available (Fanatically has no explicit "type" concept — a
     * field is a dropdown purely by having a non-empty options list, same
     * convention its own join-form renderer uses) rather than collapsing
     * every imported field to a bare untyped name.
     *
     * Field names come from planCustomFields(), so they match the member
     * table's columns. Returns false when the registry couldn't be read or
     * written, so the caller can report it.
     *
     * @param list<array{source: string, name: string, def: array<string,mixed>}> $plannedFields
     */
    private function persistCustomFieldDefinitions(PDO $target, int $listingId, bool $isOwned, array $plannedFields): bool
    {
        if (empty($plannedFields)) {
            return true;
        }

        $table   = $isOwned ? 'owned'      : 'enth_fanlistings';
        $idCol   = $isOwned ? 'listingid'  : 'id';
        $infoCol = $isOwned ? 'additional' : 'additional_info';

        try {
            $st = $target->prepare("SELECT {$infoCol} FROM `{$table}` WHERE {$idCol}=:id");
            $st->execute(['id' => $listingId]);
            $raw      = (string) ($st->fetchColumn() ?: '');
            $existing = $this->parseFieldDefinitions($raw, $isOwned);

            $added = false;
            foreach ($plannedFields as $field) {
                $name = $field['name'];
                $def  = $field['def'];
                if (isset($existing[$name])) {
                    continue;
                }
                $options = array_values(array_filter(array_map('trim', (array) ($def['options'] ?? []))));
                $existing[$name] = [
                    'name'     => $name,
                    'label'    => trim((string) ($def['label'] ?? '')) ?: ucwords(str_replace('_', ' ', $name)),
                    'type'     => $options !== [] ? 'dropdown' : 'text',
                    'required' => (bool) ($def['required'] ?? false),
                    // Comma-separated, matching FormFieldBuilder/FieldRenderer's
                    // explode(',', ...) convention and the admin Fields UI's own
                    // "Option A, Option B" placeholder — not pipe-delimited.
                    'options'  => implode(', ', $options),
                ];
                $added = true;
            }

            if ($added || ($raw === '' && !empty($existing))) {
                $target->prepare("UPDATE `{$table}` SET {$infoCol}=:info WHERE {$idCol}=:id")
                    ->execute(['info' => serialize(array_values($existing)), 'id' => $listingId]);
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * A listing's stored field definitions as a name-keyed map. owned.additional
     * supports the same serialized-array format additional_info does (both are
     * read through FieldRepo::getFieldsForListing(), which tries unserialize()
     * first regardless of schema), so a listing that already has rich field
     * metadata (from a prior Enthusiast import, or a manual admin edit) keeps it
     * rather than being downgraded back to bare names on every re-import.
     *
     * @return array<string, array<int|string,mixed>>
     */
    private function parseFieldDefinitions(string $raw, bool $isOwned): array
    {
        $existing = [];
        if ($raw === '') {
            return $existing;
        }

        $decoded = ExpectedFailure::run(static fn (): mixed => unserialize($raw, ['allowed_classes' => false]));
        if (is_array($decoded)) {
            foreach ($decoded as $item) {
                $n = (string) ($item['name'] ?? $item[0] ?? '');
                if ($n !== '') {
                    $existing[$n] = $item;
                }
            }
        } elseif ($isOwned) {
            // Legacy owned schema: bare comma-separated names, no metadata.
            foreach (array_filter(array_map('trim', explode(',', $raw))) as $n) {
                $existing[$n] = ['name' => $n, 'label' => ucwords(str_replace('_', ' ', $n)), 'type' => 'text', 'required' => false];
            }
        } else {
            // Legacy enth_ schema: pipe-delimited name,Label,type,required.
            foreach (explode('|', $raw) as $piece) {
                $piece = trim($piece);
                if ($piece === '') {
                    continue;
                }
                $parts = explode(',', $piece, 4);
                $n = trim($parts[0]);
                if ($n !== '') {
                    $existing[$n] = [
                        'name'     => $n,
                        'label'    => trim($parts[1] ?? ucwords(str_replace('_', ' ', $n))),
                        'type'     => trim($parts[2] ?? 'text'),
                        'required' => (bool) (int) trim($parts[3] ?? '0'),
                    ];
                }
            }
        }
        return $existing;
    }

    // -----------------------------------------------------------------------
    // External-ref helpers
    /**
     * Writes or replaces a listing→external-ID mapping. When $metadata is provided
     * and the lstr_listing_external_refs table has a metadata_json column (added by
     * Migration 91), the JSON-encoded payload is stored alongside the row.
     * Returns false when the record couldn't be written.
     *
     * @param array<string,mixed>|null $metadata
     */
    private function upsertExternalRef(
        PDO    $target,
        int    $listingId,
        string $source,
        string $externalId,
        ?array $metadata = null,
    ): bool {
        try {
            if ($this->refsHaveMetadata($target)) {
                // REPLACE rewrites the whole row, so carry over the field names
                // (field_map) earlier imports stored, but only while the record
                // stays with the same Luster listing: names that belong to another
                // listing's columns must never come along. $metadata replaces the rest.
                $st = $target->prepare(
                    'SELECT listing_id, metadata_json FROM lstr_listing_external_refs WHERE source = :src AND external_id = :eid'
                );
                $st->execute(['src' => $source, 'eid' => $externalId]);
                $oldRow = $st->fetch();
                $old    = $oldRow !== false && (int) $oldRow['listing_id'] === $listingId
                    ? json_decode((string) ($oldRow['metadata_json'] ?? ''), true)
                    : null;
                $keep = is_array($old) && isset($old['field_map']) ? ['field_map' => $old['field_map']] : [];
                $meta = array_merge($keep, $metadata ?? []);

                $target->prepare(
                    'REPLACE INTO lstr_listing_external_refs (listing_id, source, external_id, metadata_json)
                     VALUES (:lid, :src, :eid, :meta)'
                )->execute([
                    'lid'  => $listingId,
                    'src'  => $source,
                    'eid'  => $externalId,
                    'meta' => $this->encodeRefMetadata($meta),
                ]);
            } else {
                $target->prepare(
                    'REPLACE INTO lstr_listing_external_refs (listing_id, source, external_id)
                     VALUES (:lid, :src, :eid)'
                )->execute(['lid' => $listingId, 'src' => $source, 'eid' => $externalId]);
            }
        } catch (\Throwable) {
            return false;
        }
        return true;
    }

    // -----------------------------------------------------------------------

    /**
     * Whether import records have metadata_json (Migration 91), where the field
     * names are kept. Worked out once per preview or import, before anything is
     * written (an import resets it first), and strictly: a failed check throws
     * rather than reading as "no column", which would skip the Migration 91 guard
     * and rewrite import records without their saved names.
     */
    private function refsHaveMetadata(PDO $target): bool
    {
        return $this->refsHaveMetadata ??= $this->tableHasColumn($target, 'lstr_listing_external_refs', 'metadata_json', true);
    }

    /** $strict: throw when the check itself fails, instead of answering false. */
    private function tableHasColumn(PDO $pdo, string $table, string $column, bool $strict = false): bool
    {
        if ($strict) {
            return $this->tableHasColumnOrFail($pdo, $table, $column);
        }
        try {
            return $this->tableHasColumnOrFail($pdo, $table, $column);
        } catch (\Throwable) {
            return false;
        }
    }

    private function tableHasColumnOrFail(PDO $pdo, string $table, string $column): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return false;
        }

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(`{$table}`)");
            if ($stmt === false) {
                throw new ImportFailure("Couldn't read the columns of {$table}.");
            }
            foreach ($stmt->fetchAll() as $row) {
                if (($row['name'] ?? '') === $column) {
                    return true;
                }
            }
            return false;
        }

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND COLUMN_NAME = :column
             LIMIT 1'
        );
        if ($stmt === false || !$stmt->execute(['table' => $table, 'column' => $column])) {
            throw new ImportFailure("Couldn't read the columns of {$table}.");
        }
        return $stmt->fetchColumn() !== false;
    }

    /** @return string[] */
    private function previewListingStatusWarnings(PDO $source, string $table): array
    {
        $warns = [];
        try {
            $st = $source->query(
                "SELECT
                    SUM(CASE WHEN TRIM(COALESCE(url, '')) = '' THEN 1 ELSE 0 END) AS blank_url,
                    SUM(CASE WHEN status = 'closed'       THEN 1 ELSE 0 END) AS closed,
                    SUM(CASE WHEN status = 'adopted_out'  THEN 1 ELSE 0 END) AS adopted_out,
                    SUM(CASE WHEN status IN ('closed', 'adopted_out') AND TRIM(COALESCE(url, '')) = '' THEN 1 ELSE 0 END) AS archived_blank_url
                 FROM `{$table}`"
            );
            $row = $st ? $st->fetch() : null;
            if ($row !== null && $row !== false) {
                $blankUrl   = (int) ($row['blank_url']   ?? 0);
                $closed     = (int) ($row['closed']      ?? 0);
                $adoptedOut = (int) ($row['adopted_out'] ?? 0);

                if ($blankUrl > 0) {
                    $warns[] = "Data transformed — {$blankUrl} listing(s) have no URL and will be imported as inactive; they can be matched again on re-import.";
                }
                if ($closed > 0) {
                    $warns[] = "Data transformed — {$closed} closed listing(s) will come over as Closed. Fanatically doesn't record when a listing closed, so the date is marked unknown; reopening one in Luster makes it Current.";
                }
                if ($adoptedOut > 0) {
                    $warns[] = "Data transformed — {$adoptedOut} adopted-out listing(s) will come over as Adopted Out. Fanatically doesn't record when a listing was adopted out or who took it, so the date is marked unknown and there's no new owner; reopening one in Luster makes it Current.";
                }
                $archivedBlankUrl = (int) ($row['archived_blank_url'] ?? 0);
                if ($archivedBlankUrl > 0) {
                    $warns[] = "Data transformed — {$archivedBlankUrl} of the closed or adopted-out listing(s) have no URL, so reopening one in Luster makes it inactive instead of Current.";
                }
            }
        } catch (\Throwable) {}
        return $warns;
    }

    /**
     * What the KIM import will do with approval and notes, using the same
     * kimPendingValue() rule the import uses.
     *
     * @return list<string>
     */
    private function previewKimWarnings(PDO $source, string $p, ImportOptions $options): array
    {
        try {
            $st   = $source->query("SELECT * FROM `{$p}kim`");
            $rows = $st ? $st->fetchAll() : [];
        } catch (\Throwable) {
            return [];
        }
        if ($rows === []) {
            return [];
        }

        $waiting = 0;
        $notes   = 0;
        foreach ($rows as $kim) {
            $waiting += $this->kimPendingValue($kim, $options);
            if (trim((string) ($kim['notes'] ?? '')) !== '') {
                $notes++;
            }
        }
        $total   = count($rows);
        $visible = $total - $waiting;

        $warns   = [];
        $warns[] = match ($options->fnKimStatus) {
            'pending' => "All {$total} KIM entr(ies) will wait for your approval.",
            'active'  => "All {$total} KIM entr(ies) will show on the public KIM list, including any you hadn't approved in Fanatically.",
            default   => "{$visible} KIM entr(ies) will show on the public KIM list and {$waiting} will wait for approval, the same as in Fanatically.",
        };
        if ($notes > 0) {
            $warns[] = "Data dropped — {$notes} KIM note(s) can't be imported, because Luster's KIM list has no notes field. "
                . "The results page will list them so you can copy them, but they aren't saved anywhere in Luster: "
                . 'download the import report before you leave that page.';
        }
        return $warns;
    }

    /**
     * A Preview row counting a whole table. When the count can't be read, the row
     * has no numbers and says so (unreadRow()), so it never reads as "nothing to import".
     *
     * @return array{type:string,found:int,import:int,skip:int,warnings:string[],unread?:true}
     */
    private function previewTable(PDO $source, string $table, string $label, array $warnings = []): array
    {
        $row   = ['type' => $label, 'found' => 0, 'import' => 0, 'skip' => 0, 'warnings' => $warnings];
        $found = self::previewCount($source, "SELECT COUNT(*) FROM `{$table}`");
        if ($found === null) {
            return self::unreadRow($row, "read {$table}");
        }
        $row['found']  = $found;
        $row['import'] = $found;
        return $row;
    }

    /** A Preview count, or null when it couldn't be read (never 0 for "couldn't"). */
    private static function previewCount(PDO $source, string $sql): ?int
    {
        try {
            $st = $source->query($sql);
            if ($st === false) {
                return null;
            }
            $count = $st->fetchColumn();
            return $count === false ? null : (int) $count;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A Preview note for something Luster couldn't read: "Couldn't check — Luster
     * couldn't <what>, <so>." $so says what's missing because of it: UNREAD_ROW on
     * a row with no numbers, UNREAD_COUNT on a note that would have had one.
     */
    private static function unreadNote(string $what, string $so): string
    {
        return self::COULDNT_CHECK . "Luster couldn't {$what}, {$so}. The import reads it again, and its results say if it still can't.";
    }

    /**
     * $row with no numbers, marked 'unread' (the Preview shows "?" for each), and a
     * note saying what Luster couldn't read.
     *
     * @param array{type:string,found:int,import:int,skip:int,warnings:string[]} $row
     * @return array{type:string,found:int,import:int,skip:int,warnings:string[],unread:true}
     */
    private static function unreadRow(array $row, string $what): array
    {
        $row['found']      = 0;
        $row['import']     = 0;
        $row['skip']       = 0;
        $row['unread']     = true;
        $row['warnings'][] = self::unreadNote($what, self::UNREAD_ROW);
        return $row;
    }
}
