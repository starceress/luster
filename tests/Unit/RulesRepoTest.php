<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\RulesRepo;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\TestCase;

final class RulesRepoTest extends TestCase
{
    // SQLite doesn't support ENUM; TEXT is used instead. use_global and ask_agreement
    // are Migration 119's.
    private const DDL = <<<SQL
CREATE TABLE lstr_rules (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    fanlisting_id INTEGER NOT NULL,
    body          TEXT    NOT NULL,
    enabled       INTEGER NOT NULL DEFAULT 1,
    list_style    TEXT    NOT NULL DEFAULT 'numbered',
    gate_type     TEXT    NOT NULL DEFAULT 'checkbox',
    gate_label    TEXT    NOT NULL DEFAULT '',
    use_global    INTEGER NOT NULL DEFAULT 0,
    ask_agreement INTEGER NOT NULL DEFAULT 1,
    version       INTEGER NOT NULL DEFAULT 1,
    updated_at    TEXT    NOT NULL DEFAULT '2025-01-01 00:00:00'
);

CREATE TABLE owned (
    listingid INTEGER PRIMARY KEY AUTOINCREMENT,
    title     TEXT NOT NULL DEFAULT '',
    subject   TEXT NOT NULL DEFAULT ''
);

CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL);
INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')
SQL;

    /** The table as it is before Migration 119 runs. */
    private const DDL_BEFORE_119 = <<<SQL
CREATE TABLE lstr_rules (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    fanlisting_id INTEGER NOT NULL,
    body          TEXT    NOT NULL,
    enabled       INTEGER NOT NULL DEFAULT 1,
    list_style    TEXT    NOT NULL DEFAULT 'numbered',
    gate_type     TEXT    NOT NULL DEFAULT 'checkbox',
    gate_label    TEXT    NOT NULL DEFAULT '',
    version       INTEGER NOT NULL DEFAULT 1,
    updated_at    TEXT    NOT NULL DEFAULT '2025-01-01 00:00:00'
);

CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL);
INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')
SQL;

    private RulesRepo $repo;

    protected function setUp(): void
    {
        $db         = SqliteDatabase::make(self::DDL);
        $this->repo = new RulesRepo($db);
    }

    /** upsert() with the choice and agreement as a new Custom row has them. */
    private function save(int $listingId, string $body, bool $enabled = true, string $gateType = 'checkbox', string $gateLabel = ''): void
    {
        $this->repo->upsert($listingId, $body, $enabled, $gateType, $gateLabel, false, true);
    }

    // -------------------------------------------------------------------------
    // upsert (insert) + hydrate round trip
    // -------------------------------------------------------------------------

    public function testUpsertInsertsNewRuleSetWithGateSettings(): void
    {
        $this->save(1, "<ol>\n<li>Be nice</li>\n</ol>", true, 'button', 'Continue to Join');

        $rules = $this->repo->getForListing(1);

        self::assertNotNull($rules);
        self::assertSame(1, $rules->fanlistingId);
        self::assertSame("<ol>\n<li>Be nice</li>\n</ol>", $rules->body);
        self::assertTrue($rules->enabled);
        self::assertSame('button', $rules->gateType);
        self::assertSame('Continue to Join', $rules->gateLabel);
        self::assertSame(1, $rules->version);
        self::assertFalse($rules->useGlobal);
        self::assertTrue($rules->askAgreement);
    }

    public function testUpsertSavesTheListingsChoiceAndWhetherFansAgree(): void
    {
        $this->repo->upsert(1, 'Be nice.', true, 'checkbox', '', true, false);
        $inserted = $this->repo->getForListing(1);
        self::assertTrue($inserted?->useGlobal, 'Inserted: uses the global rules');
        self::assertFalse($inserted?->askAgreement, 'Inserted: fans needn\'t agree');

        $this->repo->upsert(1, 'Be nice.', true, 'checkbox', '', false, true);
        $updated = $this->repo->getForListing(1);
        self::assertFalse($updated?->useGlobal, 'Updated: Custom again');
        self::assertTrue($updated?->askAgreement, 'Updated: asks again');
        self::assertSame(1, $updated?->version, 'Neither is a change to the text');
    }

    public function testARowFromBeforeTheNewColumnsReadsAsCustomAskingToAgree(): void
    {
        $db = SqliteDatabase::make(self::DDL_BEFORE_119);
        $db->prepare("INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')")->execute();

        $rules = (new RulesRepo($db))->getForListing(1);

        self::assertNotNull($rules);
        self::assertFalse($rules->useGlobal);
        self::assertTrue($rules->askAgreement);
    }

    /** Until Migration 119 runs, saving still works: the two new values aren't written. */
    public function testSavingBeforeTheMigrationLeavesTheNewColumnsOut(): void
    {
        $db   = SqliteDatabase::make(self::DDL_BEFORE_119);
        $repo = new RulesRepo($db);

        $repo->upsert(1, 'Be kind.', true, 'button', 'Go', true, false);
        $repo->upsert(1, 'Be kinder.', false, 'checkbox', '', true, false);

        $rules = $repo->getForListing(1);
        self::assertSame('Be kinder.', $rules?->body);
        self::assertFalse($rules?->enabled);
        self::assertSame(2, $rules?->version);
        self::assertFalse($rules?->useGlobal, 'Not saved: there is no column for it yet');
        self::assertTrue($rules?->askAgreement);
    }

    /** The same repo after the migration adds the columns writes them on its next save. */
    public function testTheNewColumnsAreWrittenOnceTheyAreThere(): void
    {
        $db   = SqliteDatabase::make(self::DDL_BEFORE_119);
        $repo = new RulesRepo($db);
        $repo->upsert(1, 'Be kind.', true, 'checkbox', '', false, true);

        $db->prepare('ALTER TABLE lstr_rules ADD COLUMN use_global INTEGER NOT NULL DEFAULT 0')->execute();
        $db->prepare('ALTER TABLE lstr_rules ADD COLUMN ask_agreement INTEGER NOT NULL DEFAULT 1')->execute();
        $repo->upsert(1, 'Be kind.', true, 'checkbox', '', true, false);

        $rules = $repo->getForListing(1);
        self::assertTrue($rules?->useGlobal);
        self::assertFalse($rules?->askAgreement);
    }

    // -------------------------------------------------------------------------
    // version-bump behaviour
    // -------------------------------------------------------------------------

    public function testUpsertBumpsVersionWhenBodyChanges(): void
    {
        $this->save(1, 'Original body.');
        $original = $this->repo->getForListing(1);
        self::assertSame(1, $original?->version);

        $this->save(1, 'Updated body.');
        $updated = $this->repo->getForListing(1);

        self::assertSame(2, $updated?->version);
    }

    public function testUpsertDoesNotBumpVersionWhenOnlyGateSettingsChange(): void
    {
        $this->save(1, 'Same body.', true, 'checkbox', '');
        $original = $this->repo->getForListing(1);
        self::assertSame(1, $original?->version);

        // Change gate type and gate label — body untouched.
        $this->save(1, 'Same body.', true, 'button', 'Custom Label');
        $updated = $this->repo->getForListing(1);

        self::assertSame(1, $updated?->version);
        self::assertSame('button', $updated?->gateType);
        self::assertSame('Custom Label', $updated?->gateLabel);
    }

    public function testUpsertDoesNotBumpVersionWhenBodyOnlyDiffersByWhitespace(): void
    {
        $this->save(1, 'Be nice.');
        $original = $this->repo->getForListing(1);
        self::assertSame(1, $original?->version);

        $this->save(1, "  Be nice.  \n");
        $updated = $this->repo->getForListing(1);

        self::assertSame(1, $updated?->version);
    }

    public function testUpsertDoesNotBumpVersionWhenOnlyTheLineEndingsDiffer(): void
    {
        // Stored with LF (an import or a template pack), then saved untouched from the
        // browser, which always posts CRLF.
        $this->save(1, "Be nice.\nNo direct links.");
        $this->save(1, "Be nice.\r\nNo direct links.");
        self::assertSame(1, $this->repo->getForListing(1)?->version);

        // And the other way round.
        $this->save(2, "Be nice.\r\nNo direct links.");
        $this->save(2, "Be nice.\nNo direct links.");
        self::assertSame(1, $this->repo->getForListing(2)?->version);
    }

    public function testUpsertStillBumpsVersionForARealChangeWithOtherLineEndings(): void
    {
        $this->save(1, "Be nice.\nNo direct links.");
        $this->save(1, "Be nice.\r\nNo hotlinking.");

        self::assertSame(2, $this->repo->getForListing(1)?->version);
    }

    public function testSameTextIgnoresOnlyLineEndingsAndOuterSpaces(): void
    {
        self::assertTrue(RulesRepo::sameText("A\nB", "A\r\nB"));
        self::assertTrue(RulesRepo::sameText("A\rB", "A\nB"));
        self::assertTrue(RulesRepo::sameText("  A\nB\n", "A\r\nB"));
        self::assertFalse(RulesRepo::sameText("A\nB", "A\n\nB"), 'An extra blank line is a change');
        self::assertFalse(RulesRepo::sameText("A\nB", "a\nB"), 'So is a capital');
        self::assertFalse(RulesRepo::sameText("A \nB", "A\nB"), 'And a space inside the text');
    }

    // -------------------------------------------------------------------------
    // RuleSet::effectiveGateLabel()
    // -------------------------------------------------------------------------

    public function testEffectiveGateLabelReturnsCustomLabelWhenSet(): void
    {
        $this->save(1, 'Be nice.', true, 'button', 'Click to Join');

        $rules = $this->repo->getForListing(1);

        self::assertSame('Click to Join', $rules?->effectiveGateLabel());
    }

    public function testEffectiveGateLabelDefaultsForCheckboxGate(): void
    {
        $this->save(1, 'Be nice.', true, 'checkbox', '');

        $rules = $this->repo->getForListing(1);

        self::assertSame('Proceed', $rules?->effectiveGateLabel());
    }

    public function testEffectiveGateLabelDefaultsForButtonGate(): void
    {
        $this->save(1, 'Be nice.', true, 'button', '');

        $rules = $this->repo->getForListing(1);

        self::assertSame('Proceed', $rules?->effectiveGateLabel());
    }

    // -------------------------------------------------------------------------
    // getForListing — no rules
    // -------------------------------------------------------------------------

    public function testGetForListingReturnsNullWhenNoRulesExist(): void
    {
        self::assertNull($this->repo->getForListing(99));
    }

    // -------------------------------------------------------------------------
    // setEnabled / delete
    // -------------------------------------------------------------------------

    public function testSetEnabledTogglesState(): void
    {
        $this->save(1, 'Be nice.');

        $this->repo->setEnabled(1, false);
        self::assertFalse($this->repo->getForListing(1)?->enabled);

        $this->repo->setEnabled(1, true);
        self::assertTrue($this->repo->getForListing(1)?->enabled);
    }

    public function testDeleteRemovesRuleSet(): void
    {
        $this->save(1, 'Be nice.');
        self::assertNotNull($this->repo->getForListing(1));

        $this->repo->delete(1);
        self::assertNull($this->repo->getForListing(1));
    }
}
