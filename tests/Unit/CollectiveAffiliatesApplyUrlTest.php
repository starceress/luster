<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\SettingsController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The collective Affiliates page's {affiliate_apply_url}: the Host page URL saved in
 * Collective Settings (Affiliate Applications), or with that box blank, affiliates.php,
 * the filename it shows, under the Website Public URL. The Affiliates embed and the
 * Collective Templates Preview give the same address for every saved value. Both used
 * to take a saved "0" for a blank box, and a box of only spaces for the Website Public
 * URL itself.
 *
 * Where the application form itself sends a fan back to is in CollectiveFormFallbackTest.
 */
final class CollectiveAffiliatesApplyUrlTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const SITE = 'https://fans.test';
    private const KEY  = 'collective_form_url_affiliate_apply';
    private const TPL  = '<a class="t-apply" href="{affiliate_apply_url}">Apply</a>';

    private string $config = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
    }

    /**
     * What's in the box => where the link goes. null is nothing saved at all.
     *
     * @return array<string, array{0: ?string, 1: string}>
     */
    private static function boxes(): array
    {
        return [
            'nothing saved'   => [null, self::SITE . '/affiliates.php'],
            'saved empty'     => ['', self::SITE . '/affiliates.php'],
            'only spaces'     => ['   ', self::SITE . '/affiliates.php'],
            'a page named 0'  => ['0', self::SITE . '/0'],
            'a page'          => ['become-an-affiliate.php', self::SITE . '/become-an-affiliate.php'],
            'a page from /'   => ['/become-an-affiliate.php', self::SITE . '/become-an-affiliate.php'],
            'a full address'  => ['https://elsewhere.test/apply.php', 'https://elsewhere.test/apply.php'],
        ];
    }

    /** @return list<string> every {affiliate_apply_url} drawn in $html */
    private static function links(string $html): array
    {
        preg_match_all('#<a class="t-apply" href="([^"]*)">Apply</a>#', $html, $m);

        return array_map('html_entity_decode', $m[1]);
    }

    public function testTheEmbedLinksToTheRightPage(): void
    {
        $scenarios = [];
        foreach (self::boxes() as $label => [$saved]) {
            $steps = [['do' => 'site_setting', 'key' => 'collective_affiliates_section_template', 'value' => self::TPL]];
            if ($saved !== null) {
                $steps[] = ['do' => 'site_setting', 'key' => self::KEY, 'value' => $saved];
            }
            $steps[] = ['do' => 'embed', 'embed' => 'affiliates', 'vars' => ['luster_fanlisting_id' => 0]];
            $scenarios[$label] = ['layout' => 'owned', 'members' => [], 'steps' => $steps];
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertSame([self::boxes()[$label][1]], self::links((string) end($r['embeds'])['html']), $label);
        }
    }

    public function testThePreviewLinksToTheSamePage(): void
    {
        foreach (self::boxes() as $label => [$saved, $expected]) {
            // The Preview draws the template twice: with the affiliates there are, and empty.
            self::assertSame([$expected, $expected], self::links($this->preview($saved)), $label);
        }
    }

    private function preview(?string $saved): string
    {
        $this->config = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_col_aff_preview_' . uniqid('', true) . '.php';
        file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test', 'site_url' => self::SITE, 'site_name' => 'Moon'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $this->config);
        unlink($this->config);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $pdo->exec("CREATE TABLE lstr_affiliates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, name TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NULL, image TEXT NULL, status TEXT NOT NULL DEFAULT 'approved',
            active INTEGER NOT NULL DEFAULT 1, application_message TEXT NULL, pending INTEGER NOT NULL DEFAULT 0,
            added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0)");
        if ($saved !== null) {
            $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([self::KEY, $saved]);
        }

        $db = new Database($app->getConfig());
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);

        $method = new ReflectionMethod(SettingsController::class, 'coltplPreviewAffiliates');
        $method->setAccessible(true);

        return (string) $method->invoke(new SettingsController($app), self::TPL, $db, 'https://luster.test/uploads/affiliates');
    }
}
