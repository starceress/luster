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
 * The Collective Templates Preview of the wishlist fills {if_has_items} and
 * {if_no_items} the way the live wishlist page does (public/embed/wishlist.php):
 * shown with entries, and in the Preview's empty state, the other way round.
 */
final class CollectiveWishlistPreviewTest extends TestCase
{
    private string $config = '';

    protected function tearDown(): void
    {
        if ($this->config !== '' && is_file($this->config)) {
            unlink($this->config);
        }
    }

    private function preview(string $tpl): string
    {
        $this->config = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_col_wishlist_preview_' . uniqid('', true) . '.php';
        file_put_contents($this->config, '<?php return ' . var_export(['app_url' => 'https://luster.test', 'site_name' => 'Moon'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $this->config);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', description TEXT NULL,
            added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        $pdo->exec("INSERT INTO lstr_wishlist (subject, type) VALUES ('A Wish', 'top')");
        // The Preview asks the server whether the add-on's table is there.
        $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'main', 0);
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');
        $pdo->exec("INSERT INTO information_schema.tables VALUES ('main', 'lstr_wishlist')");

        $db = new Database($app->getConfig());
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);

        $method = new ReflectionMethod(SettingsController::class, 'coltplPreviewWishlist');
        $method->setAccessible(true);

        return (string) $method->invoke(new SettingsController($app), $tpl, $db, 'https://luster.test/uploads/wishlist', 'https://luster.test/assets/images');
    }

    public function testTheItemsConditionsFollowTheEntriesInBothStates(): void
    {
        $html = $this->preview('{if_has_items}<p>[has]</p>{each_wishlist_item}<i>{item_subject}</i>{/each_wishlist_item}{/if_has_items}{if_no_items}<p>[none]</p>{/if_no_items}');

        [$active, $empty] = explode('Empty State', $html, 2) + ['', ''];
        self::assertStringContainsString('<p>[has]</p><i>A Wish</i>', $active);
        self::assertStringNotContainsString('[none]', $active);
        self::assertStringContainsString('<p>[none]</p>', $empty);
        self::assertStringNotContainsString('[has]', $empty);
        self::assertStringNotContainsString('{if_', $html);
    }
}
