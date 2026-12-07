<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Controllers\Admin\TemplatePackController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Tests\Unit\Support\KimTemplatesV6;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Migrations 112 and 123 only touch what's saved when they run. A template pack
 * exported earlier, or a History entry from earlier, comes back without the KIM menu
 * (and maybe with the old link rows), so it gets what the migration gave saved ones
 * (KimFormLinks::withMenu()). Runs the real controller, because the template that
 * matters is the one that ends up saved or in the editor.
 */
final class KimLinksInOldTemplatesTest extends TestCase
{
    private const SIGNUP_KEY = 'kim_signup_form_template';
    private const UPDATE_KEY = 'kim_update_form_template';
    private const RESET_KEY  = 'kim_reset_form_template';
    private const LIST_KEY   = 'collective_kim_list_subject_template';

    private TemplatePackController $controller;
    private PDO $pdo;
    private string $packPath = '';

    protected function setUp(): void
    {
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_kim_links_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'site_name' => 'Test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        // SiteSettingsRepo's save is written for MySQL, so swap in SQLite's spelling of it.
        $this->pdo = new class ('sqlite::memory:') extends PDO {
            /** Statements containing this throw, for testing a failed read. */
            public string $failOn = '';

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if ($this->failOn !== '' && str_contains($query, $this->failOn)) {
                    throw new PDOException('Simulated read failure');
                }

                return parent::prepare(str_replace(
                    'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                    'ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value',
                    $query,
                ), $options);
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_migrations (migration_number INTEGER PRIMARY KEY)');
        $this->pdo->exec(
            'CREATE TABLE lstr_template_revisions (
                id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, template_key TEXT NOT NULL,
                value TEXT NULL, saved_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, saved_by_admin_id INTEGER NULL
            )'
        );

        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue($app->getDatabase(), $this->pdo);

        $_SESSION = ['lstr_admin_id' => 1];
        $this->controller = new TemplatePackController($app);
    }

    protected function tearDown(): void
    {
        unset($_FILES['template_pack'], $_SESSION);
        if ($this->packPath !== '' && is_file($this->packPath)) {
            unlink($this->packPath);
        }
    }

    public function testAnOldPackGetsTheMenuThroughPreviewAndApply(): void
    {
        $this->importPack(['luster_template_pack' => '1.0', 'templates' => [
            self::SIGNUP_KEY => 'SIGNUP FORM',
            self::UPDATE_KEY => 'UPDATE FORM',
            self::RESET_KEY  => 'RESET FORM',
            self::LIST_KEY   => 'LIST',
            'owned_template' => 'OWNED',
        ]]);

        foreach ([self::SIGNUP_KEY => 'SIGNUP FORM', self::UPDATE_KEY => 'UPDATE FORM', self::RESET_KEY => 'RESET FORM', self::LIST_KEY => 'LIST'] as $key => $value) {
            self::assertSame("{kim_nav}\n{$value}", $this->saved($key), $key);
        }
        self::assertSame('OWNED', $this->saved('owned_template'));
    }

    /** A pack exported after Migration 112 but before 123: its forms have the rows. */
    public function testAPackFromBeforeTheMenuGetsItInPlaceOfItsRows(): void
    {
        $this->importPack(['luster_template_pack' => '1.0', KimFormLinks::PACK_MARKER => true, 'templates' => KimTemplatesV6::saved()]);

        foreach (KimTemplatesV6::withMenu() as $key => $expected) {
            self::assertSame($expected, $this->saved($key), $key);
        }
    }

    public function testAPackFromAfterTheMenuKeepsTheOwnersDeletedMenu(): void
    {
        $this->importPack(['luster_template_pack' => '1.0', KimFormLinks::PACK_MARKER => true, KimFormLinks::MENU_PACK_MARKER => true, 'templates' => [
            self::SIGNUP_KEY => 'NO MENU ON PURPOSE',
            self::LIST_KEY   => 'NONE HERE EITHER',
        ]]);

        self::assertSame('NO MENU ON PURPOSE', $this->saved(self::SIGNUP_KEY));
        self::assertSame('NONE HERE EITHER', $this->saved(self::LIST_KEY));
    }

    public function testAnExportSaysWhetherItsTemplatesHoldTheirLinksAndTheMenu(): void
    {
        $export = $this->export();
        self::assertFalse($export[KimFormLinks::PACK_MARKER], 'before the migrations have run they do not');
        self::assertFalse($export[KimFormLinks::MENU_PACK_MARKER]);

        $this->pdo->exec('INSERT INTO lstr_migrations (migration_number) VALUES (' . KimFormLinks::MIGRATION . ')');
        $export = $this->export();
        self::assertTrue($export[KimFormLinks::PACK_MARKER]);
        self::assertFalse($export[KimFormLinks::MENU_PACK_MARKER]);

        $this->pdo->exec('INSERT INTO lstr_migrations (migration_number) VALUES (' . KimFormLinks::MENU_MIGRATION . ')');
        self::assertTrue($this->export()[KimFormLinks::MENU_PACK_MARKER]);
    }

    public function testAnOldHistoryEntryComesBackWithTheMenu(): void
    {
        $old = $this->revision(KimTemplatesV6::saved()[self::SIGNUP_KEY]);
        $this->rememberLastOldRevision($old);
        $expected = KimTemplatesV6::withMenu()[self::SIGNUP_KEY];

        // Revert reads this into the editor, and the next save writes what's there.
        self::assertSame($expected, $this->json($this->controller->collectiveRevisionValue($this->request(), ['revisionId' => (string) $old]))['value']);

        $restored = $this->json($this->controller->collectiveRestoreRevision($this->request(), ['revisionId' => (string) $old]));
        self::assertSame($expected, $restored['value']);
        self::assertSame($expected, $this->saved(self::SIGNUP_KEY));
    }

    public function testAHistoryEntryFromAfterTheMenuKeepsTheOwnersDeletedMenu(): void
    {
        $this->rememberLastOldRevision($this->revision('OLD FORM'));
        $newer = $this->revision('NO MENU ON PURPOSE');

        self::assertSame('NO MENU ON PURPOSE', $this->json($this->controller->collectiveRevisionValue($this->request(), ['revisionId' => (string) $newer]))['value']);

        $this->controller->collectiveRestoreRevision($this->request(), ['revisionId' => (string) $newer]);
        self::assertSame('NO MENU ON PURPOSE', $this->saved(self::SIGNUP_KEY));
    }

    /**
     * Between the code update and the migration page (only 112 has run), a form's entry
     * from before 112 still gets the menu, as it did; a list template's doesn't yet, as
     * the saved one hasn't got it either. After 123, both do.
     */
    public function testEachTemplatesHistoryUsesTheCutoffOfTheMigrationThatChangedIt(): void
    {
        $form = $this->revision('OLD FORM');
        $list = $this->revision('OLD LIST', self::LIST_KEY);
        $this->rememberLastOldRevision($list, KimFormLinks::LAST_OLD_REVISION_SETTING);

        self::assertSame("{kim_nav}\nOLD FORM", $this->revisionValue($form));
        self::assertSame('OLD LIST', $this->revisionValue($list));

        $this->rememberLastOldRevision($list);
        self::assertSame("{kim_nav}\nOLD LIST", $this->revisionValue($list));
        self::assertSame("{kim_nav}\nOLD FORM", $this->revisionValue($form));
    }

    public function testBeforeTheMigrationHasRunHistoryComesBackAsItWas(): void
    {
        // The migration adds the links to whatever is saved when it does run.
        $old = $this->revision('OLD FORM');

        self::assertSame('OLD FORM', $this->json($this->controller->collectiveRevisionValue($this->request(), ['revisionId' => (string) $old]))['value']);
    }

    public function testAnExportStopsWhenItCannotTellWhetherTheLinksMoved(): void
    {
        $this->pdo->failOn = 'lstr_migrations';

        $this->assertStopped($this->controller->collectiveExport($this->request(), []));
    }

    public function testAZipExportStopsWhenItCannotTellWhetherTheLinksMoved(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the zip extension.');
        }

        $this->pdo->failOn = 'lstr_migrations';

        $this->assertStopped($this->controller->collectiveExportZip($this->request(), []));
    }

    public function testRevertAndRestoreStopWhenTheCutoffCannotBeRead(): void
    {
        $old = $this->revision('OLD FORM');
        $this->saveSetting(KimFormLinks::LAST_OLD_REVISION_SETTING, (string) $old);
        $this->saveSetting(self::SIGNUP_KEY, 'CURRENT FORM');

        $this->pdo->failOn = 'SELECT setting_value';
        $revert  = $this->controller->collectiveRevisionValue($this->request(), ['revisionId' => (string) $old]);
        $restore = $this->controller->collectiveRestoreRevision($this->request(), ['revisionId' => (string) $old]);
        $this->pdo->failOn = '';

        $this->assertStopped($revert);
        $this->assertStopped($restore);
        self::assertSame('CURRENT FORM', $this->saved(self::SIGNUP_KEY));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_template_revisions')->fetchColumn(), 'restore records nothing either');
    }

    public function testOtherTemplatesHistoryDoesNotNeedTheCutoff(): void
    {
        $revision = $this->revision('OWNED', 'owned_template');

        $this->pdo->failOn = 'SELECT setting_value';
        $reverted = $this->json($this->controller->collectiveRevisionValue($this->request(), ['revisionId' => (string) $revision]));

        self::assertSame('OWNED', $reverted['value']);
    }

    private function assertStopped(Response $response): void
    {
        self::assertSame(500, $response->getStatus());
        self::assertStringNotContainsString(KimFormLinks::PACK_MARKER, $response->getBody());
        self::assertStringNotContainsString(KimFormLinks::MENU_PACK_MARKER, $response->getBody());

        $body = $this->json($response);
        self::assertArrayNotHasKey('ok', $body);
        self::assertStringContainsString('could not be read', $body['error']);
    }

    /** @param array<string, mixed> $pack */
    private function importPack(array $pack): void
    {
        $this->packPath = (string) tempnam(sys_get_temp_dir(), 'lstr_pack_');
        file_put_contents($this->packPath, json_encode($pack, JSON_THROW_ON_ERROR));
        $_FILES['template_pack'] = ['tmp_name' => $this->packPath, 'error' => UPLOAD_ERR_OK];

        $preview = $this->json($this->controller->collectiveImportPreview($this->request(), []));
        self::assertTrue($preview['ok']);

        // The page posts back exactly the values the preview gave it.
        $selected = [];
        foreach ($preview['changes'] as $change) {
            $selected[$change['key']] = $change['incoming'];
        }

        $applied = $this->json($this->controller->collectiveImportApply(
            $this->request(['templates_json' => json_encode($selected, JSON_THROW_ON_ERROR)]),
            [],
        ));
        self::assertTrue($applied['ok']);
    }

    /** @return array<string, mixed> */
    private function export(): array
    {
        return $this->json($this->controller->collectiveExport($this->request(), []));
    }

    private function revision(string $value, string $key = self::SIGNUP_KEY): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO lstr_template_revisions (fanlisting_id, template_key, value) VALUES (0, :k, :v)');
        $stmt->execute(['k' => $key, 'v' => $value]);

        return (int) $this->pdo->lastInsertId();
    }

    private function rememberLastOldRevision(int $id, string $setting = KimFormLinks::MENU_LAST_OLD_REVISION_SETTING): void
    {
        $this->saveSetting($setting, (string) $id);
    }

    private function revisionValue(int $id): ?string
    {
        return $this->json($this->controller->collectiveRevisionValue($this->request(), ['revisionId' => (string) $id]))['value'];
    }

    private function saveSetting(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:k, :v)');
        $stmt->execute(['k' => $key, 'v' => $value]);
    }

    private function saved(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :k');
        $stmt->execute(['k' => $key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** @param array<string, string> $post */
    private function request(array $post = []): Request
    {
        return new Request([], $post + ['_csrf' => 'x'], [], [], []);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
