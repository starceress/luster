<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/fanatically/luster-bridge.php and checks which
 * listing it picks.
 *
 * Each case runs in its own PHP process, since the bridge defines constants.
 * LUSTER_PATH points at a temporary folder whose bootstrap.php hands the bridge
 * a SQLite database holding these records:
 *   Fanatically listing 7: 'fanatically:site-a' → 12, 'fanatically:site-b' → 40
 *   Fanatically listing 8: 'fanatically:site-a' → 15
 */
final class FanaticallyBridgeFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/luster_fn_bridge_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir);

        $db = new PDO('sqlite:' . $this->dir . '/refs.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec(
            'CREATE TABLE lstr_listing_external_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
                source TEXT NOT NULL, external_id TEXT NOT NULL,
                external_slug_or_url TEXT NOT NULL DEFAULT \'\', UNIQUE (source, external_id)
            )'
        );
        $db->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES
            (12, 'fanatically:site-a', '7'), (40, 'fanatically:site-b', '7'), (15, 'fanatically:site-a', '8')");
        $db = null;

        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $dbFile   = var_export($this->dir . '/refs.sqlite', true);
        file_put_contents($this->dir . '/bootstrap.php', <<<PHP
            <?php
            require_once {$autoload};
            \$pdo = new PDO('sqlite:' . {$dbFile});
            \$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // Stands in for Luster\Core\Application: the bridge only calls getDatabase()->pdo().
            return new class (\$pdo) {
                public function __construct(private PDO \$pdo) {}
                public function getDatabase(): object
                {
                    return new class (\$this->pdo) {
                        public function __construct(private PDO \$pdo) {}
                        public function pdo(): PDO { return \$this->pdo; }
                    };
                }
            };
            PHP);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testOneSitesListingIsFoundWithoutTheSetting(): void
    {
        self::assertSame(15, $this->bridgePicks(fnId: 8));
    }

    public function testAListingNumberTwoSitesShareIsNotFoundWithoutTheSetting(): void
    {
        self::assertSame(0, $this->bridgePicks(fnId: 7));
    }

    public function testTheSettingPicksThatSitesListing(): void
    {
        self::assertSame(12, $this->bridgePicks(fnId: 7, fnSource: 'site-a'));
        self::assertSame(40, $this->bridgePicks(fnId: 7, fnSource: 'site-b'));
    }

    public function testTheSettingNeverFallsBackToAnotherSite(): void
    {
        self::assertSame(0, $this->bridgePicks(fnId: 8, fnSource: 'site-b'));
    }

    public function testAListingIdSetByHandWins(): void
    {
        self::assertSame(30, $this->bridgePicks(fnId: 8, manualId: '30'));
        self::assertSame(30, $this->bridgePicks(fnId: 7, manualId: '30', fnSource: 'site-a'));
        self::assertSame(55, $this->bridgePicks(fnId: 8, manualId: '30', fanlistingId: '55'));
    }

    public function testAZeroManualIdIsIgnored(): void
    {
        self::assertSame(15, $this->bridgePicks(fnId: 8, manualId: '0'));
    }

    public function testNothingFoundLeavesZero(): void
    {
        self::assertSame(0, $this->bridgePicks(fnId: 9));
        self::assertSame(0, $this->bridgePicks(fnId: 0));
    }

    /**
     * Includes the real bridge the way a wrapper does and returns the
     * $luster_fanlisting_id it settles on. Manual values are PHP literals.
     */
    private function bridgePicks(int $fnId, ?string $manualId = null, ?string $fnSource = null, ?string $fanlistingId = null): int
    {
        $bridge = var_export(dirname(__DIR__, 2) . '/public/compat/fanatically/luster-bridge.php', true);

        $script = "<?php\n"
            . 'define(' . var_export('LUSTER_PATH', true) . ', ' . var_export($this->dir, true) . ");\n"
            . ($fnSource !== null ? "define('LUSTER_FN_SOURCE', " . var_export($fnSource, true) . ");\n" : '')
            . "\$fanatically_listing_id = {$fnId};\n"
            . ($manualId !== null ? "\$luster_listing_id = {$manualId};\n" : '')
            . ($fanlistingId !== null ? "\$luster_fanlisting_id = {$fanlistingId};\n" : '')
            . "require {$bridge};\n"
            . "echo 'PICKED=', var_export(\$luster_fanlisting_id, true);\n";

        $file = $this->dir . '/page.php';
        file_put_contents($file, $script);

        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($file) . ' 2>&1');
        self::assertMatchesRegularExpression('/PICKED=(-?\d+)$/', trim($out), "Bridge run failed:\n{$out}");
        preg_match('/PICKED=(-?\d+)$/', trim($out), $m);

        return (int) $m[1];
    }
}
