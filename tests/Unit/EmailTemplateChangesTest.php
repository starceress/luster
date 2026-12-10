<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Support\EmailTemplateChanges;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

final class EmailTemplateChangesTest extends TestCase
{
    private TracingPdo $pdo;
    private EmailTemplateChanges $changes;

    protected function setUp(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_changes_' . uniqid('', true) . '.php';
        file_put_contents($path, "<?php return ['enth_table_prefix' => ''];");
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $this->pdo);

        $this->pdo->quiet("CREATE TABLE lstr_email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
            UNIQUE (fanlisting_id, type))");
        $this->pdo->quiet("CREATE TABLE lstr_email_template_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, type TEXT NOT NULL,
            had_row INTEGER NOT NULL DEFAULT 1, enabled INTEGER NOT NULL DEFAULT 1, subject TEXT NOT NULL DEFAULT '',
            body TEXT NOT NULL, left_fingerprint TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->quiet("CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)");
        $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('template_check_revision', '0')");

        $this->changes = new EmailTemplateChanges($app->getDatabase());
    }

    private function seed(string $subject = 'Old', string $body = 'Old body', int $enabled = 1, int $scope = 0, string $type = 'join'): void
    {
        $this->pdo->prepare('INSERT INTO lstr_email_templates (fanlisting_id, type, subject, body, enabled) VALUES (?, ?, ?, ?, ?)')
            ->execute([$scope, $type, $subject, $body, $enabled]);
    }

    /** @return list<array<string, mixed>> */
    private function templates(): array
    {
        return $this->pdo->query('SELECT fanlisting_id, type, subject, body, enabled FROM lstr_email_templates ORDER BY fanlisting_id, type')->fetchAll();
    }

    private function revisionCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_email_template_revisions')->fetchColumn();
    }

    private function currentFingerprint(int $scope = 0, string $type = 'join'): string
    {
        return EmailTemplateChanges::fingerprint($this->changes->read($scope, $type));
    }

    private function latestRevision(): int
    {
        return (int) $this->pdo->query('SELECT MAX(id) FROM lstr_email_template_revisions')->fetchColumn();
    }

    public function testASwitchAndItsUndoPutEverythingBack(): void
    {
        $this->seed("Old\u{2728}", "Old\r\nbody", 0);
        $before = $this->templates();

        self::assertSame(EmailTemplateChanges::DONE, $this->changes->replace(0, 'join', $this->currentFingerprint(), 'New', 'New body'));
        self::assertSame([['fanlisting_id' => 0, 'type' => 'join', 'subject' => 'New', 'body' => 'New body', 'enabled' => 0]], $this->templates(), 'still off, because the owner had it off');

        self::assertSame(EmailTemplateChanges::DONE, $this->changes->undo($this->latestRevision()));
        self::assertSame($before, $this->templates(), 'byte for byte, line endings included');
        self::assertSame(0, $this->revisionCount(), 'an undo is only good once');
    }

    public function testARowThatDidntExistBeforeIsGoneAgainAfterAnUndo(): void
    {
        self::assertSame(EmailTemplateChanges::DONE, $this->changes->replace(5, 'join', EmailTemplateChanges::fingerprint(null), 'New', 'New body'));
        self::assertCount(1, $this->templates());

        self::assertSame(EmailTemplateChanges::DONE, $this->changes->undo($this->latestRevision()));
        self::assertSame([], $this->templates());
    }

    public function testARemovedRowComesBackOnUndo(): void
    {
        $this->seed('Stale', 'Stale body', 0, 0, 'kim_signup');
        $before = $this->templates();

        self::assertSame(EmailTemplateChanges::DONE, $this->changes->remove(0, 'kim_signup', $this->currentFingerprint(0, 'kim_signup')));
        self::assertSame([], $this->templates());

        self::assertSame(EmailTemplateChanges::DONE, $this->changes->undo($this->latestRevision()));
        self::assertSame($before, $this->templates());
    }

    public function testAStalePreviewIsRefused(): void
    {
        $this->seed();
        $seen = $this->currentFingerprint();
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'Edited since'");
        $before = $this->templates();

        self::assertSame(EmailTemplateChanges::CHANGED, $this->changes->replace(0, 'join', $seen, 'New', 'New body'));
        self::assertSame($before, $this->templates());
        self::assertSame(0, $this->revisionCount());
    }

    public function testASwitchedOffOrOnTemplateCountsAsChanged(): void
    {
        $this->seed();
        $seen = $this->currentFingerprint();
        $this->pdo->quiet('UPDATE lstr_email_templates SET enabled = 0');

        self::assertSame(EmailTemplateChanges::CHANGED, $this->changes->replace(0, 'join', $seen, 'New', 'New body'));
    }

    public function testAPreviewOfARowThatHasSinceBeenDeletedIsRefused(): void
    {
        $this->seed();
        $seen = $this->currentFingerprint();
        $this->pdo->quiet('DELETE FROM lstr_email_templates');

        self::assertSame(EmailTemplateChanges::CHANGED, $this->changes->remove(0, 'join', $seen));
        self::assertSame(0, $this->revisionCount());
    }

    public function testUndoRefusesATemplateEditedSince(): void
    {
        $this->seed();
        $this->changes->replace(0, 'join', $this->currentFingerprint(), 'New', 'New body');
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'Owner edited this'");
        $before = $this->templates();

        self::assertSame(EmailTemplateChanges::CHANGED, $this->changes->undo($this->latestRevision()));
        self::assertSame($before, $this->templates());
    }

    public function testPressingSaveWithoutChangingAnythingDoesntBlockTheUndo(): void
    {
        $this->seed();
        $this->changes->replace(0, 'join', $this->currentFingerprint(), 'New', "Line one\nLine two");

        // What the Emails page stores when nobody touched the box.
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'Line one' || char(13) || char(10) || 'Line two'");

        self::assertSame(EmailTemplateChanges::DONE, $this->changes->undo($this->latestRevision()));
    }

    public function testAnUndoThatIsAlreadyDoneSaysSo(): void
    {
        $this->seed();
        $this->changes->replace(0, 'join', $this->currentFingerprint(), 'New', 'New body');
        $id = $this->latestRevision();
        $this->changes->undo($id);

        self::assertSame(EmailTemplateChanges::GONE, $this->changes->undo($id));
    }

    /** @return array<string, array{0: string}> */
    public static function writes(): array
    {
        return [
            'the undo record'   => ['/INSERT INTO lstr_email_template_revisions/'],
            'the template'      => ['/UPDATE lstr_email_templates/'],
            'the old undo goes' => ['/DELETE FROM lstr_email_template_revisions/'],
        ];
    }

    /** @dataProvider writes */
    public function testAFailedWriteLeavesNothingChangedAndSaysSo(string $failing): void
    {
        $this->seed();
        $seen   = $this->currentFingerprint();
        $before = $this->templates();
        $this->pdo->failOn = $failing;

        try {
            $this->changes->replace(0, 'join', $seen, 'New', 'New body');
            self::fail('A write that failed was reported as done.');
        } catch (\PDOException) {
            // Expected.
        }

        $this->pdo->failOn = null;
        self::assertSame($before, $this->templates());
        self::assertSame(0, $this->revisionCount());
        self::assertFalse($this->pdo->inTransaction());
    }

    public function testAFailedUndoLeavesTheUndoInPlace(): void
    {
        $this->seed();
        $this->changes->replace(0, 'join', $this->currentFingerprint(), 'New', 'New body');
        $before = $this->templates();
        $this->pdo->failOn = '/UPDATE lstr_email_templates/';

        try {
            $this->changes->undo($this->latestRevision());
            self::fail('An undo that failed was reported as done.');
        } catch (\PDOException) {
            // Expected.
        }

        $this->pdo->failOn = null;
        self::assertSame($before, $this->templates());
        self::assertSame(1, $this->revisionCount());
    }

    public function testATemplateKeepsOneUndo(): void
    {
        $this->seed();
        $this->changes->replace(0, 'join', $this->currentFingerprint(), 'First', 'First body');
        $this->changes->replace(0, 'join', $this->currentFingerprint(), 'Second', 'Second body');

        self::assertSame(1, $this->revisionCount());
        $this->changes->undo($this->latestRevision());
        self::assertSame('First', $this->templates()[0]['subject']);
    }

    public function testOnlyChangesThatCanBeUndoneAreListed(): void
    {
        $this->seed('A', 'A body', 1, 0, 'join');
        $this->seed('B', 'B body', 1, 3, 'join');
        $this->changes->replace(0, 'join', $this->currentFingerprint(0), 'New', 'New');
        $this->changes->replace(3, 'join', $this->currentFingerprint(3), 'New', 'New');
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'Edited' WHERE fanlisting_id = 3");

        $list = $this->changes->undoable();

        self::assertCount(1, $list);
        self::assertSame(0, $list[0]['listing_id']);
    }

    // --- replaceBodyWithin(): one part of a bigger save

    public function testABodyChangeWithinTheCallersTransactionLeavesTheCommitToIt(): void
    {
        $this->seed('Kept subject', 'Old body');
        $this->pdo->beginTransaction();

        $outcome = $this->changes->replaceBodyWithin(0, 'join', $this->currentFingerprint(), 'New body', 'Built-in subject');

        self::assertSame(EmailTemplateChanges::DONE, $outcome);
        self::assertTrue($this->pdo->inTransaction(), 'It neither commits nor rolls back');
        self::assertNotContains('COMMIT', $this->pdo->statements);
        $this->pdo->rollBack();
        self::assertSame('Old body', $this->templates()[0]['body'], 'So the caller\'s rollback takes it back');
        self::assertSame(0, $this->revisionCount());
    }

    public function testABodyChangeKeepsTheSubjectAndFillsABlankOne(): void
    {
        $this->seed('Kept subject', 'Old', 1, 0, 'join');
        $this->seed('', 'Old', 0, 0, 'update');
        $this->pdo->beginTransaction();
        $this->changes->replaceBodyWithin(0, 'join', $this->currentFingerprint(0, 'join'), 'New join', 'Built-in join');
        $this->changes->replaceBodyWithin(0, 'update', $this->currentFingerprint(0, 'update'), 'New update', 'Built-in update');
        $this->changes->replaceBodyWithin(0, 'remove', EmailTemplateChanges::fingerprint(null), 'New remove', 'Built-in remove');
        $this->pdo->commit();

        self::assertSame([
            ['fanlisting_id' => 0, 'type' => 'join', 'subject' => 'Kept subject', 'body' => 'New join', 'enabled' => 1],
            ['fanlisting_id' => 0, 'type' => 'remove', 'subject' => 'Built-in remove', 'body' => 'New remove', 'enabled' => 1],
            ['fanlisting_id' => 0, 'type' => 'update', 'subject' => 'Built-in update', 'body' => 'New update', 'enabled' => 0],
        ], $this->templates(), 'A switched-off email stays off');

        // Each one can be undone from the Emails page.
        self::assertCount(3, $this->changes->undoable());
    }

    public function testABodyChangeOverAnEditMadeSinceIsRefusedAndWritesNothing(): void
    {
        $this->seed('Subject', 'Old');
        $seen = $this->currentFingerprint();
        $this->pdo->quiet("UPDATE lstr_email_templates SET body = 'Edited since'");
        $this->pdo->beginTransaction();

        self::assertSame(EmailTemplateChanges::CHANGED, $this->changes->replaceBodyWithin(0, 'join', $seen, 'New', 'Built-in'));
        $this->pdo->commit();
        self::assertSame('Edited since', $this->templates()[0]['body']);
        self::assertSame(0, $this->revisionCount());
    }

    public function testABodyChangeNeedsTheCallersTransaction(): void
    {
        $this->expectException(\LogicException::class);
        $this->changes->replaceBodyWithin(0, 'join', EmailTemplateChanges::fingerprint(null), 'New', 'Built-in');
    }

    public function testBeforeTheMigrationTheListIsJustEmpty(): void
    {
        $this->pdo->quiet('DROP TABLE lstr_email_template_revisions');

        $previousLog = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_changes_' . uniqid('', true) . '.log');
        self::assertSame([], $this->changes->undoable());
        ini_set('error_log', (string) $previousLog);
    }
}
