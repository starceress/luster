<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\SettingsController;
use Luster\Core\Application;
use Luster\Core\Database;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The collective codes Preview fills a codes template's page tokens once, the way
 * the live collective codes page does (CodesTemplateRenderer::pageTokens()). It
 * used to fill {site_name} a second time first, so a Website Name that itself
 * holds a token's name showed as something else in the Preview than on the page.
 */
final class CollectiveCodesPreviewPageTokensTest extends TestCase
{
    private string $config = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
    }

    private function preview(string $siteName, string $tpl): string
    {
        $this->config = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_col_codes_preview_' . uniqid('', true) . '.php';
        file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test', 'site_name' => $siteName], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $this->config);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE lstr_codes (id INTEGER PRIMARY KEY, fanlisting_id INTEGER NULL, name TEXT NULL, filename TEXT NOT NULL,
            width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, size_id INTEGER NULL, donor_id INTEGER NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT \'approved\', submitter_name TEXT NULL,
            submitter_email TEXT NULL, submitter_url TEXT NULL, created_at TEXT NULL)');
        $pdo->exec('CREATE TABLE lstr_code_donors (id INTEGER PRIMARY KEY, fanlisting_id INTEGER NULL, name TEXT, email TEXT, url TEXT)');
        $pdo->exec('CREATE TABLE lstr_code_categories (id INTEGER PRIMARY KEY, fanlisting_id INTEGER NULL, name TEXT, parent_id INTEGER NULL, sort_order INTEGER NOT NULL DEFAULT 0)');
        $pdo->exec('CREATE TABLE lstr_code_category_map (code_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $pdo->exec("INSERT INTO lstr_codes (fanlisting_id, filename, width, height) VALUES (NULL, 'moon.gif', 88, 31)");

        $db = new Database($app->getConfig());
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);

        $method = new ReflectionMethod(SettingsController::class, 'coltplPreviewCodes');
        $method->setAccessible(true);

        return (string) $method->invoke(new SettingsController($app), $tpl, $db, 'https://luster.test/uploads/codes');
    }

    public function testAWebsiteNameHoldingATokensNameShowsAsTyped(): void
    {
        $html = $this->preview('Moon {listing_url} & Stars', '<p>[{site_name}]</p>{each_code}<img src="{code_url}">{/each_code}');

        self::assertStringContainsString('<p>[Moon {listing_url} &amp; Stars]</p>', $html);
        self::assertStringContainsString('codes/moon.gif', $html);
    }

    public function testThePageTokensShowTheSiteOnTheCollectivePage(): void
    {
        $html = $this->preview('Moon', '<p>[{listing_title}|{listing_url}|{listing_subject_or_title}]</p>{each_code}{/each_code}');

        self::assertStringContainsString('<p>[Moon||Moon]</p>', $html);
    }
}
