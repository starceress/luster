<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Rules\RulesRepo;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\TemplateCheck\TemplateCheckRevision;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The all-templates report's revision: every write to what the report reads moves it on,
 * the write and its bump stand or fall together, a write that can't roll back is bumped
 * before and after, and an import is bumped at both ends, however it ends.
 */
final class TemplateCheckRevisionTest extends TestCase
{
    private const BUMP = 'UPDATE lstr_site_settings SET setting_value = COALESCE';

    private TracingPdo $pdo;
    private Database $db;
    private string $errorLog = '';

    protected function setUp(): void
    {
        $this->pdo = TracingPdo::memory();
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        foreach ([
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)',
            'CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)',
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->db = self::database($this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->errorLog !== '') {
            ini_restore('error_log');
            if (is_file($this->errorLog)) {
                unlink($this->errorLog);
            }
        }
    }

    public function testABumpMovesOnByOneAndMakesAMissingRow(): void
    {
        self::assertSame(0, TemplateCheckRevision::current($this->db));
        TemplateCheckRevision::bump($this->db);
        self::assertSame(1, TemplateCheckRevision::current($this->db));
        TemplateCheckRevision::bump($this->db);
        TemplateCheckRevision::bump($this->db);
        self::assertSame(3, TemplateCheckRevision::current($this->db));
        self::assertCount(1, $this->pdo->query("SELECT * FROM lstr_site_settings WHERE setting_key = 'template_check_revision'")->fetchAll());
    }

    public function testWithoutItsTableThereIsNoReportToMakeStale(): void
    {
        $this->pdo->quiet('DROP TABLE lstr_site_settings');
        self::assertSame('done', TemplateCheckRevision::withBump($this->db, fn(): string => $this->note('kept')));
        self::assertSame(['kept'], $this->notes());
    }

    public function testAWriteAndItsBumpCommitTogether(): void
    {
        self::assertSame('done', TemplateCheckRevision::withBump($this->db, fn(): string => $this->note('saved')));
        self::assertSame(['saved'], $this->notes());
        self::assertSame(1, TemplateCheckRevision::current($this->db));
        self::assertFalse($this->pdo->inTransaction());
    }

    public function testABumpThatFailsUndoesTheWrite(): void
    {
        $this->failBumps();
        try {
            TemplateCheckRevision::withBump($this->db, fn(): string => $this->note('lost'));
            self::fail('The bump failed');
        } catch (\PDOException) {
        }
        self::assertSame([], $this->notes());
        self::assertFalse($this->pdo->inTransaction(), 'Its own transaction is rolled back');
    }

    public function testInsideAnOpenTransactionTheyStandOrFallWithIt(): void
    {
        $this->pdo->beginTransaction();
        TemplateCheckRevision::withBump($this->db, fn(): string => $this->note('one'));
        self::assertTrue($this->pdo->inTransaction(), 'The caller\'s transaction stays open');
        $this->pdo->rollBack();
        self::assertSame([], $this->notes());
        self::assertSame(0, TemplateCheckRevision::current($this->db));

        // A bump that fails inside it fails the caller's work, which rolls back.
        $this->failBumps();
        $this->pdo->beginTransaction();
        try {
            TemplateCheckRevision::withBump($this->db, fn(): string => $this->note('two'));
            self::fail('The bump failed');
        } catch (\PDOException) {
            $this->pdo->rollBack();
        }
        self::assertSame([], $this->notes());
    }

    public function testASetterThatSwallowsAFailedBumpLeavesNothingToCommit(): void
    {
        // SiteSettingsRepo::set() swallows the error, and its caller commits: the savepoint
        // already undid the write.
        $this->pdo->upsertKey = 'setting_key';
        $this->failBumps();
        $this->pdo->beginTransaction();
        (new SiteSettingsRepo($this->db))->set('listing_default_stats_template', '<p>{stat_apprvoed}</p>');
        (new SiteSettingsRepo($this->db))->set('auto_link_check_state', 'kept');
        $this->pdo->commit();

        $this->pdo->beforeStatement = null;
        self::assertNull((new SiteSettingsRepo($this->db))->get('listing_default_stats_template'));
        self::assertSame('kept', (new SiteSettingsRepo($this->db))->get('auto_link_check_state'), 'The rest of the transaction stands');
        self::assertSame(0, TemplateCheckRevision::current($this->db));
    }

    public function testAnUnsafeWriteIsBumpedBeforeAndAfterEvenWhenItFails(): void
    {
        self::assertSame('done', TemplateCheckRevision::aroundUnsafeWrite($this->db, fn(): string => $this->note('a')));
        self::assertSame(2, TemplateCheckRevision::current($this->db));

        try {
            TemplateCheckRevision::aroundUnsafeWrite($this->db, static function (): never {
                throw new \RuntimeException('the write failed');
            });
            self::fail('The write failed');
        } catch (\RuntimeException $e) {
            self::assertSame('the write failed', $e->getMessage());
        }
        self::assertSame(4, TemplateCheckRevision::current($this->db));
    }

    public function testAnUnsafeWriteWaitsForItsFirstBump(): void
    {
        $this->failBumps();
        try {
            TemplateCheckRevision::aroundUnsafeWrite($this->db, fn(): string => $this->note('never'));
            self::fail('The first bump failed');
        } catch (\PDOException) {
        }
        self::assertSame([], $this->notes(), 'No bump, no write');
    }

    public function testASecondBumpThatFailsLeavesTheWriteAndTheFirstBump(): void
    {
        $this->quietErrors();
        $bumps = 0;
        $this->pdo->beforeStatement = static function (string $sql) use (&$bumps): void {
            if (str_starts_with($sql, self::BUMP) && ++$bumps === 2) {
                throw new \PDOException('the second bump failed');
            }
        };
        self::assertSame('done', TemplateCheckRevision::aroundUnsafeWrite($this->db, fn(): string => $this->note('kept')));
        self::assertSame(['kept'], $this->notes());
        self::assertSame(1, TemplateCheckRevision::current($this->db), 'The first bump already made an older report stale');
        self::assertStringContainsString('the bump after a write failed', (string) file_get_contents($this->errorLog));
    }

    public function testAnUnsafeWriteRefusesAnOpenTransactionOutsideAnImport(): void
    {
        $this->pdo->beginTransaction();
        try {
            TemplateCheckRevision::aroundUnsafeWrite($this->db, fn(): string => $this->note('never'));
            self::fail('Refused');
        } catch (\LogicException) {
        }
        $this->pdo->rollBack();
        self::assertSame([], $this->notes());
    }

    public function testAnImportIsBumpedAtBothEndsHoweverItEnds(): void
    {
        // Its unsafe writes run as the import has them, in its own transaction if it likes.
        $result = TemplateCheckRevision::duringImport($this->db, function (): string {
            $this->pdo->beginTransaction();
            TemplateCheckRevision::aroundUnsafeWrite($this->db, fn(): string => $this->note('registry'));
            $this->pdo->commit();
            return 'finished';
        });
        self::assertSame('finished', $result);
        self::assertSame(['registry'], $this->notes());
        self::assertSame(2, TemplateCheckRevision::current($this->db));

        try {
            TemplateCheckRevision::duringImport($this->db, static function (): never {
                throw new \RuntimeException('the import failed');
            });
            self::fail('The import failed');
        } catch (\RuntimeException) {
        }
        self::assertSame(4, TemplateCheckRevision::current($this->db));

        // Once it's over, an unsafe write outside a transaction is bumped again.
        TemplateCheckRevision::aroundUnsafeWrite($this->db, fn(): string => $this->note('after'));
        self::assertSame(6, TemplateCheckRevision::current($this->db));
    }

    public function testTheWritersMoveItOn(): void
    {
        $this->pdo->quiet("CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, success_template TEXT NULL)");
        $this->pdo->quiet("CREATE TABLE lstr_email_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL, UNIQUE (fanlisting_id, type))");
        $this->pdo->quiet("CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
            gate_label TEXT NOT NULL DEFAULT '', use_global INTEGER NOT NULL DEFAULT 0, ask_agreement INTEGER NOT NULL DEFAULT 1,
            version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)");
        $this->pdo->quiet("CREATE TABLE owned (listingid INTEGER PRIMARY KEY, additional TEXT NOT NULL DEFAULT '')");
        $this->pdo->quietWith('INSERT INTO owned (listingid) VALUES (?)', [1]);
        $revision = fn(): int => TemplateCheckRevision::current($this->db);

        $this->pdo->upsertKey = 'setting_key';
        (new SiteSettingsRepo($this->db))->set('listing_default_members_template', '<p>Global</p>');
        self::assertSame(1, $revision(), 'a Global template');
        (new SiteSettingsRepo($this->db))->set('owned_template', '<p>Owned</p>');
        self::assertSame(2, $revision(), 'a Collective template');
        (new SiteSettingsRepo($this->db))->set('rules_global_body', '<p>Rules</p>');
        self::assertSame(3, $revision(), 'the Global rules');
        (new SiteSettingsRepo($this->db))->set('auto_link_check_state', 'busy');
        self::assertSame(3, $revision(), 'a setting the report doesn\'t read');

        $this->pdo->upsertKey = 'fanlisting_id';
        (new ListingSettingsRepo($this->db))->saveSuccessTemplate(1, '<p>Thanks</p>');
        self::assertSame(4, $revision(), 'a listing template');

        $this->pdo->upsertKey = 'fanlisting_id, type';
        (new EmailTemplateRepo($this->db))->save(1, 'join', 'Hi', 'Body', true);
        self::assertSame(5, $revision(), 'an email');

        (new RulesRepo($this->db))->upsert(1, '<p>Be kind</p>', true, 'checkbox', '', false, true);
        self::assertSame(6, $revision(), 'Join Rules');

        (new FieldRepo($this->db, self::config()))->saveFields(1, [['name' => 'fave', 'label' => 'Fave', 'type' => 'text', 'required' => 0]]);
        self::assertSame(8, $revision(), 'a listing\'s fields, before and after');

        // A field change that fails is bumped before and after too.
        $this->pdo->quiet('DROP TABLE owned');
        try {
            (new FieldRepo($this->db, self::config()))->saveFields(1, []);
            self::fail('The registry is gone');
        } catch (\PDOException) {
        }
        self::assertSame(10, $revision());
    }

    private function note(string $body): string
    {
        $this->db->prepare('INSERT INTO notes (body) VALUES (:body)')->execute(['body' => $body]);
        return 'done';
    }

    /** @return list<string> */
    private function notes(): array
    {
        return array_column($this->pdo->query('SELECT body FROM notes ORDER BY id')->fetchAll(), 'body');
    }

    private function failBumps(): void
    {
        $this->pdo->beforeStatement = static function (string $sql): void {
            if (str_starts_with($sql, self::BUMP)) {
                throw new \PDOException('the bump failed');
            }
        };
    }

    private function quietErrors(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'lstr_revision_log_');
        ini_set('error_log', $this->errorLog);
    }

    private static function config(): Config
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lstr_revision_cfg_');
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => ''], true) . ';');
        $config = new Config($path);
        unlink($path);
        return $config;
    }

    private static function database(TracingPdo $pdo): Database
    {
        $db       = new Database(self::config());
        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue($db, $pdo);
        return $db;
    }
}
