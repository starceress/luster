<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\AutoLinkCheckState;
use PHPUnit\Framework\TestCase;

/**
 * The Auto Link Check card on Link Checker Settings (plan L2, Star's S1 and S3): while a
 * run is part-way it says how far it's got ("In progress", or "Paused" while Auto-Check
 * is off) instead of "Due now", and the Cron URL hint says once an hour is best.
 */
final class LinkCheckerSettingsCardTest extends TestCase
{
    private const DAY = 24 * 3600;

    /** A saved run line: running or idle, with its counts. */
    private static function state(string $state, int $affiliates, int $joined): AutoLinkCheckState
    {
        return AutoLinkCheckState::parse("{$state} 3 0 affiliates 7 - 0 0 0 {$affiliates} {$joined} 1700000000");
    }

    /** The card's HTML, drawn from the real template with the variables settings() gives it. */
    private static function card(?AutoLinkCheckState $run, bool $enabled, ?int $lastRunDaysAgo): string
    {
        $vars = [
            'base_url' => 'https://luster.test', 'success' => '', 'error' => '', 'csrf_token' => 't',
            'reciprocal_url' => '', 'reciprocal_default' => 'https://fans.test', 'lc_default_sort' => 'name',
            'lc_per_page' => 10, 'return_to' => '', 'cron_enabled' => $enabled, 'cron_token' => 'x',
            'cron_last_run' => $lastRunDaysAgo === null ? '' : date('Y-m-d H:i:s', time() - $lastRunDaysAgo * self::DAY),
            'cron_run' => $run, 'cron_url' => 'https://luster.test/cron/link-check.php?token=x', 'admin_date_format' => 'Y-m-d',
        ];
        $draw = static function (array $vars): string {
            extract($vars);
            ob_start();
            require dirname(__DIR__, 2) . '/templates/admin/link-checker/settings.php';
            return (string) ob_get_clean();
        };
        $html = $draw($vars);

        return substr($html, (int) strpos($html, 'Auto Link Check'));
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    public function testARunPartWaySaysHowFarItHasGot(): void
    {
        $card = self::text(self::card(self::state(AutoLinkCheckState::RUNNING, 40, 0), true, 31));

        self::assertStringContainsString('In progress: 40 affiliates and 0 joined listings checked so far. It carries on at the next visit to the Cron URL.', $card);
        self::assertStringNotContainsString('Due now', $card, 'not while the run is working');
    }

    public function testARunPartWayWithAutoCheckOffIsPaused(): void
    {
        $card = self::text(self::card(self::state(AutoLinkCheckState::RUNNING, 12, 3), false, 31));

        self::assertStringContainsString('Paused: 12 affiliates and 3 joined listings checked so far. It carries on when Auto-Check is switched back on.', $card);
        self::assertStringNotContainsString('Due now', $card);
        self::assertStringNotContainsString('In progress', $card);
    }

    public function testOneOfEachIsSingular(): void
    {
        $card = self::text(self::card(self::state(AutoLinkCheckState::RUNNING, 1, 1), true, null));

        self::assertStringContainsString('In progress: 1 affiliate and 1 joined listing checked so far.', $card);
    }

    public function testWithNoRunPartWayItsDueAsBefore(): void
    {
        foreach (['idle' => self::state(AutoLinkCheckState::IDLE, 40, 2), 'nothing saved' => AutoLinkCheckState::parse(null)] as $label => $run) {
            $card = self::text(self::card($run, true, 31));
            self::assertStringContainsString('Due now', $card, $label);
            self::assertStringNotContainsString('checked so far', $card, $label);
        }

        self::assertStringNotContainsString('Due now', self::text(self::card(self::state(AutoLinkCheckState::IDLE, 0, 0), true, 3)), 'not due yet');
    }

    public function testTheCronHintSaysOnceAnHourIsBest(): void
    {
        $card = self::text(self::card(null, true, null));

        self::assertStringContainsString('Once an hour is best. Once a day works too, a long list just takes longer. Keep the token secret.', $card);
        self::assertStringNotContainsString('once daily', $card);
    }

    /**
     * In its own process: the admin layout needs LUSTER_BASE, as bootstrap.php defines it.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheSettingsPageReadsTheSavedRun(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $sessionBefore = $_SESSION ?? null;
        $_SESSION      = ['lstr_admin_id' => 1];
        try {
            $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_lc_card_' . uniqid('', true) . '.php';
            file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
            $app = new \Luster\Core\Application(dirname(__DIR__, 2), $path);
            unlink($path);

            $pdo = Support\TracingPdo::memory();
            (new \ReflectionProperty(\Luster\Core\Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);
            // The admin layout counts pending members across the listings.
            $pdo->quiet("CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY AUTOINCREMENT, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2,
                imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')");
            $pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
            $pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES
                ('auto_link_check_enabled', '1'), ('auto_link_check_token', 'abc'),
                ('auto_link_check_run', 'running 3 0 affiliates 7 - 0 0 0 40 5 1700000000')");

            $response = (new \Luster\Controllers\Admin\LinkCheckerController($app))->settings(
                new \Luster\Core\Request([], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'REQUEST_URI' => '/admin/link-checker/settings']),
            );

            self::assertStringContainsString('In progress: 40 affiliates and 5 joined listings checked so far.', self::text($response->getBody()));
        } finally {
            $_SESSION = $sessionBefore ?? [];
        }
    }
}
