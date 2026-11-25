<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Support\CompatBridge;
use PDO;

/**
 * Runs the real public/compat/<set>/ wrappers from a stand-in host page and
 * shows what each include drew (Luster\Support\CompatBridge).
 *
 * Each page runs in its own PHP process, since the bridges define constants.
 * LUSTER_PATH points at a temporary folder with:
 *  - a bootstrap.php whose stand-in app hands the bridge a real Database and
 *    Config over a SQLite file (or, with TEST_BROKEN_DB defined, a database with
 *    no tables). Config's enth_table_prefix is '' (the owned table), or 'enth_'
 *    when TEST_ENTH_SCHEMA is defined;
 *  - in that database, the listing links the test gives, plus:
 *      owned: 10 'huntrix', 12 'other', 13 and 14 both 'shared'
 *      enth_fanlistings: 5 'abc_'
 *      lstr_kim_members: 3 approved sign-ups (two for 10, one for 12) and 1 pending
 *      lstr_fanlisting_settings, lstr_listing_lifecycle: empty
 *  - an app whose add-ons are all switched on, or all off with TEST_ADDONS_OFF;
 *  - stand-in embeds that print EMBED[name] and every $luster_* variable they can
 *    see, so a test sees exactly what reached the embed. The stats stand-in sets
 *    its page values except for listing 40 (as the real one does for a listing
 *    with no stats); members throws for listing 66; owned and joined also show
 *    the address's ?cat= as GET_cat while they draw; collective-stats sets
 *    $owned and $luster_owned to 5, two categories and the other counts
 *    stubEmbed() lists, or stops with an error line when TEST_STATS_FAIL is
 *    defined. Like the real one, it ends with VisitorChecks' script tag, which
 *    only a page that sets $_SERVER['REQUEST_METHOD'] = 'GET' gets (the
 *    database's empty lstr_site_settings means the check is due), and the
 *    page's one "Powered by Luster" line (View::attribution()).
 */
trait RunsCompatBridgePages
{
    private string $bridgeDir;

    /** The visible line every bridge error shows. */
    private static function bridgeErrorLine(): string
    {
        return '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';
    }

    /**
     * @param list<array{0: int, 1: string, 2: string}> $links Luster listing, source, old number.
     */
    private function setUpBridgeFolder(array $links): void
    {
        $this->bridgeDir = sys_get_temp_dir() . '/luster_bridge_test_' . bin2hex(random_bytes(4));
        mkdir($this->bridgeDir . '/public/embed', 0777, true);
        mkdir($this->bridgeDir . '/vendor');

        $db = new PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec(
            'CREATE TABLE lstr_listing_external_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
                source TEXT NOT NULL, external_id TEXT NOT NULL,
                external_slug_or_url TEXT NOT NULL DEFAULT \'\', UNIQUE (source, external_id)
            )'
        );
        $db->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
            subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2,
            imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', dbserver TEXT NOT NULL DEFAULT '',
            dbuser TEXT NOT NULL DEFAULT '', dbpassword TEXT NOT NULL DEFAULT '', dbdatabase TEXT NOT NULL DEFAULT ''
        )");
        $db->exec("INSERT INTO owned (listingid, dbtable, subject, url) VALUES
            (10, 'huntrix', 'Huntrix', 'http://huntrix.example.com'), (12, 'other', 'Other', 'http://other.example.com'),
            (13, 'shared', 'Shared one', 'http://shared1.example.com'), (14, 'shared', 'Shared two', 'http://shared2.example.com')");
        $db->exec("CREATE TABLE enth_fanlistings (id INTEGER PRIMARY KEY AUTOINCREMENT, dbprefix TEXT NOT NULL DEFAULT '')");
        $db->exec("INSERT INTO enth_fanlistings (id, dbprefix) VALUES (5, 'abc_')");
        $db->exec('CREATE TABLE lstr_kim_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, pending INTEGER NOT NULL DEFAULT 1
        )');
        $db->exec('INSERT INTO lstr_kim_members (fanlisting_id, pending) VALUES (10, 0), (10, 0), (12, 0), (12, 1)');
        // Empty: the check for due emails is due (VisitorChecks::due()).
        $db->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        // Empty: a listing's description and picture, and its Closed / Adopted Out state.
        $db->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, description TEXT NULL, image TEXT NULL)');
        $db->exec('CREATE TABLE lstr_listing_lifecycle (
            fanlisting_id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL, archived_at TEXT NULL,
            legacy_upcoming INTEGER NOT NULL DEFAULT 0, legacy_trouble INTEGER NOT NULL DEFAULT 0,
            adopted_to_name TEXT NULL, adopted_to_url TEXT NULL, archive_note TEXT NULL
        )');

        $insert = $db->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)');
        foreach ($links as $link) {
            $insert->execute($link);
        }
        $db = null;

        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        file_put_contents($this->bridgeDir . '/vendor/autoload.php', "<?php\nrequire_once {$autoload};\n");
        file_put_contents($this->bridgeDir . '/config-owned.php', "<?php\nreturn ['enth_table_prefix' => ''];\n");
        file_put_contents($this->bridgeDir . '/config-enth.php', "<?php\nreturn ['enth_table_prefix' => 'enth_'];\n");

        $dbFile = var_export($this->bridgeDir . '/luster.sqlite', true);
        file_put_contents($this->bridgeDir . '/bootstrap.php', <<<PHP
            <?php
            \$pdo = defined('TEST_BROKEN_DB') ? new PDO('sqlite::memory:') : new PDO('sqlite:' . {$dbFile});
            \$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            \$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            \$config = new Luster\Core\Config(__DIR__ . (defined('TEST_ENTH_SCHEMA') ? '/config-enth.php' : '/config-owned.php'));
            \$db     = new Luster\Core\Database(\$config);
            (new ReflectionProperty(Luster\Core\Database::class, 'pdo'))->setValue(\$db, \$pdo);
            // Stands in for Luster\Core\Application: the bridge only asks it for these three.
            return new class (\$db, \$config) {
                public function __construct(private Luster\Core\Database \$db, private Luster\Core\Config \$config) {}
                public function getDatabase(): Luster\Core\Database { return \$this->db; }
                public function getConfig(): Luster\Core\Config { return \$this->config; }
                public function isAddonInstalled(string \$key): bool { return !defined('TEST_ADDONS_OFF'); }
            };
            PHP);

        $embeds = [];
        foreach (CompatBridge::FILES as $files) {
            foreach ($files as [, $steps]) {
                foreach ($steps as [$embed]) {
                    $embeds[$embed] = true;
                }
            }
        }
        foreach (array_keys($embeds) as $embed) {
            file_put_contents($this->bridgeDir . '/public/embed/' . $embed . '.php', $this->stubEmbed($embed));
        }
    }

    private function tearDownBridgeFolder(): void
    {
        $this->removeBridgeFolder($this->bridgeDir);
    }

    /** The line a host page uses to include one of a set's wrappers. */
    private function bridgeInclude(string $set, string $file): string
    {
        $name = match ($set) {
            'fanatically' => 'show-fanatically-' . $file,
            'enthusiast'  => 'show_' . $file,
            default       => 'show-' . $file,
        };

        return 'require ' . var_export(dirname(__DIR__, 3) . '/public/compat/' . $set . '/' . $name . '.php', true) . ';';
    }

    /**
     * Runs a stand-in host page and returns everything it printed. Fails on any
     * PHP warning or notice.
     *
     * @param list<string>          $lines    PHP statements, in order.
     * @param array<string, string> $settings Bridge settings to define first, like LUSTER_FN_SOURCE.
     * @param list<string>          $before   PHP statements before LUSTER_PATH is defined.
     */
    private function bridgePage(array $lines, array $settings = [], array $before = [], ?string $lusterPath = null): string
    {
        $script = "<?php\n"
            . implode("\n", $before) . "\n"
            . "define('LUSTER_PATH', " . var_export($lusterPath ?? $this->bridgeDir, true) . ");\n";
        foreach ($settings as $name => $value) {
            $script .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ");\n";
        }
        $script .= implode("\n", $lines) . "\n";

        $file = $this->bridgeDir . '/page.php';
        file_put_contents($file, $script);

        $command = escapeshellarg(PHP_BINARY)
            . ' -d display_errors=1 -d error_reporting=-1 -d log_errors=1 -d error_log=' . escapeshellarg($this->bridgeDir . '/php.log')
            . ' ' . escapeshellarg($file) . ' 2>&1';
        $out = (string) shell_exec($command);

        self::assertDoesNotMatchRegularExpression('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $out, "The page had PHP errors:\n{$out}");

        return $out;
    }

    /**
     * Every embed that drew, in order, with the listing it got (null: none given).
     *
     * @return list<array{0: string, 1: int|null}>
     */
    private function drawn(string $out): array
    {
        preg_match_all('/^EMBED\[([a-z-]+)\](\{.*\})$/m', $out, $m, PREG_SET_ORDER);

        return array_map(static function (array $hit): array {
            $vars = json_decode($hit[2], true);

            return [$hit[1], $vars['luster_fanlisting_id'] ?? null];
        }, $m);
    }

    /** @return array<string, mixed> The $luster_* variables the first draw of $embed could see. */
    private function seen(string $out, string $embed): array
    {
        self::assertMatchesRegularExpression('/^EMBED\[' . preg_quote($embed, '/') . '\](\{.*\})$/m', $out, "{$embed} never drew:\n{$out}");
        preg_match('/^EMBED\[' . preg_quote($embed, '/') . '\](\{.*\})$/m', $out, $m);

        return json_decode($m[1], true);
    }

    private function assertError(string $out, string $detail): void
    {
        self::assertStringContainsString(self::bridgeErrorLine(), $out);
        self::assertStringContainsString(htmlspecialchars($detail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $out);
    }

    private function phpLog(): string
    {
        return is_file($this->bridgeDir . '/php.log') ? (string) file_get_contents($this->bridgeDir . '/php.log') : '';
    }

    /** A stand-in embed: prints what it can see, the way a real one is included. */
    private function stubEmbed(string $embed): string
    {
        $name  = var_export($embed, true);
        $extra = match ($embed) {
            'stats' => "if (\$luster_fanlisting_id !== 40) {\n"
                . "    \$luster_page_title = 'Listing ' . \$luster_fanlisting_id;\n"
                . "    \$luster_listing_title = \$luster_page_title;\n"
                . "    \$luster_description = 'About ' . \$luster_fanlisting_id;\n"
                . "    \$luster_meta_description = \$luster_description;\n"
                . "}\n",
            'collective-stats' => <<<'PHP'
                if (defined('TEST_STATS_FAIL')) {
                    return "<p class=\"fl-errors\">STATS-STUB-STOPPED</p>\n";
                }
                $luster_owned = 5;
                $owned = 5;
                $luster_owned_active = 3;
                $luster_owned_upcoming = 1;
                $luster_owned_pending = 1;
                $luster_joined = 7;
                $luster_affiliates_total = 9;
                $luster_affiliates_sitewide = 4;
                $luster_members_approved = 20;
                $luster_members_pending = 2;
                $luster_categories = [['id' => 1, 'name' => 'A', 'source' => 'custom', 'count' => 2], ['id' => 2, 'name' => 'B', 'source' => 'custom', 'count' => 3]];
                $luster_owned_newest = [Luster\Models\Listing::fromRow([
                    'listingid' => 3, 'title' => 'Moon & Stars', 'subject' => 'Moons <3', 'url' => 'http://moons.example.com/?a=1&b=2', 'status' => 2,
                ])];
                $stubApp    = require LUSTER_PATH . '/bootstrap.php';
                $stubTag    = Luster\Support\VisitorChecks::tagFor($stubApp->getDatabase(), 'https://luster.test');
                // With a line break after it, so the page's next line starts on a line of its own.
                $stubCredit = Luster\Core\View::attribution() . "\n";

                PHP,
            'members' => "if (\$luster_fanlisting_id === 66) {\n    throw new RuntimeException('stub failure at C:\\\\secret\\\\path');\n}\n",
            // The category in the address while it draws (an old Fanatically category link, followed).
            'owned', 'joined' => "if (isset(\$_GET['cat'])) {\n    \$stubSeen['GET_cat'] = \$_GET['cat'];\n}\n",
            default => '',
        };

        return "<?php\n"
            . "\$stubSeen = [];\n"
            . "foreach (get_defined_vars() as \$stubName => \$stubValue) {\n"
            . "    if (strncmp(\$stubName, 'luster_', 7) === 0) {\n"
            . "        \$stubSeen[\$stubName] = \$stubValue;\n"
            . "    }\n"
            . "}\n"
            . "ksort(\$stubSeen);\n"
            . $extra
            . "return 'EMBED[' . {$name} . ']' . json_encode(\$stubSeen) . \"\\n\" . (\$stubTag ?? '') . (\$stubCredit ?? '');\n";
    }

    private function removeBridgeFolder(string $folder): void
    {
        foreach (glob($folder . '/{,.}*', GLOB_BRACE) ?: [] as $item) {
            if (in_array(basename($item), ['.', '..'], true)) {
                continue;
            }
            is_dir($item) ? $this->removeBridgeFolder($item) : unlink($item);
        }
        rmdir($folder);
    }
}
