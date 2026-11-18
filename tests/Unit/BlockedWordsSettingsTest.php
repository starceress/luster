<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\BlacklistController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Support\FormTextRules;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The Blocked Words and Links card on Settings, Spam Filtering, through the real
 * controller (BlacklistController::saveRules() and rulesData()).
 */
final class BlockedWordsSettingsTest extends TestCase
{
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_spam_rules_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        $this->pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
            description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)");
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    private function save(string $words, string $limit): string
    {
        $request = new Request([], ['spam_blocked_words' => $words, 'spam_link_limit' => $limit], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);

        return (string) (new BlacklistController($this->app))->saveRules($request, [])->getRedirectUrl();
    }

    private function stored(string $key): string|false
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        return $stmt->fetchColumn();
    }

    private function card(): array
    {
        return (new BlacklistController($this->app))->rulesData();
    }

    public function testWithNothingSavedTheCardShowsNoWordsAndTheDefaultLimit(): void
    {
        self::assertSame(['words' => '', 'limit' => '2', 'error' => null], $this->card());
    }

    public function testSavingTidiesTheListAndKeepsTheLimit(): void
    {
        self::assertSame('https://luster.test/admin/settings?tab=spam-words#panel-blacklist', $this->save("  seo \r\n\r\nSEO\nCheap Pills\n", '3'));

        self::assertSame("seo\nCheap Pills", $this->stored(FormTextRules::BLOCKED_WORDS_KEY), 'Trimmed, blank lines and repeats gone');
        self::assertSame('3', $this->stored(FormTextRules::LINK_LIMIT_KEY));
        self::assertSame(['words' => "seo\nCheap Pills", 'limit' => '3', 'error' => null], $this->card());
        self::assertSame('Blocked words and link limit saved.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame(['blacklist.rules'], $this->pdo->query('SELECT action FROM lstr_activity_log')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testBlankMeansNoLimitAndZeroMeansNone(): void
    {
        $this->save('', '');
        self::assertSame('', $this->stored(FormTextRules::LINK_LIMIT_KEY), 'Saved blank, not missing');
        self::assertSame('', $this->card()['limit'], 'The card shows it blank: no limit');

        $this->save('', '0');
        self::assertSame('0', $this->card()['limit']);

        $this->save('', '05');
        self::assertSame('5', $this->stored(FormTextRules::LINK_LIMIT_KEY));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function refusedSaves(): array
    {
        return [
            'a limit that isn\'t a number' => ['seo', 'lots', 'The link limit has to be a whole number from 0 to 100'],
            'a negative limit'             => ['seo', '-1', 'The link limit has to be a whole number'],
            'a limit over 100'             => ['seo', '101', 'The link limit has to be a whole number'],
            'a word too long'              => [str_repeat('w', FormTextRules::MAX_BLOCKED_WORD_CHARS + 1), '2', '"wwwwwwwwwwwwwwwwwwwwwwwwwwwwww..." is too long'],
            'too many words'               => [implode("\n", array_map(static fn(int $n): string => 'word' . $n, range(1, FormTextRules::MAX_BLOCKED_WORDS + 1))), '2', 'That is more than 500 blocked words'],
            // 500 words of 100 characters each, every one allowed, but é takes 2 bytes:
            // about 99,000 bytes, more than the settings column holds.
            'too big for the database'     => [self::accentedWords(FormTextRules::MAX_BLOCKED_WORDS), '2', 'That list is too long to save all together'],
        ];
    }

    /** $count different words of exactly 100 characters, mostly é (2 bytes each). */
    private static function accentedWords(int $count): string
    {
        return implode("\n", array_map(static fn(int $n): string => sprintf('%03d', $n) . str_repeat('é', 97), range(1, $count)));
    }

    public function testAListThatFitsTheColumnSaves(): void
    {
        $words = self::accentedWords(300); // About 59,000 bytes.
        self::assertLessThan(FormTextRules::MAX_BLOCKED_WORDS_BYTES, strlen($words));

        $this->save($words, '2');

        self::assertSame($words, $this->stored(FormTextRules::BLOCKED_WORDS_KEY));
        self::assertNull($this->card()['error']);
    }

    /** @dataProvider refusedSaves */
    public function testARefusedSaveKeepsWhatWasTypedAndSavesNothing(string $words, string $limit, string $problem): void
    {
        $this->save("old\nwords", '1');

        $this->save($words, $limit);

        self::assertSame("old\nwords", $this->stored(FormTextRules::BLOCKED_WORDS_KEY), 'Nothing saved');
        self::assertSame('1', $this->stored(FormTextRules::LINK_LIMIT_KEY));
        $card = $this->card();
        self::assertSame($words, $card['words'], 'What was typed comes back');
        self::assertSame($limit, $card['limit']);
        self::assertStringStartsWith($problem, (string) $card['error']);
        self::assertNull($this->card()['error'], 'Shown once');
    }

    public function testAFailedSaveSavesNeitherSetting(): void
    {
        $this->save("old\nwords", '1');
        // The second write (the limit) fails after the first (the words) went in.
        $calls = 0;
        $this->pdo->failWhen = static function (string $sql) use (&$calls): bool {
            if (str_contains($sql, 'INSERT INTO lstr_site_settings')) {
                $calls++;
                return $calls === 2;
            }
            return false;
        };

        try {
            $this->save('new', '3');
            self::fail('The save should have thrown');
        } catch (\Throwable) {
        }
        $this->pdo->failWhen = null;

        self::assertSame("old\nwords", $this->stored(FormTextRules::BLOCKED_WORDS_KEY), 'The words went back too');
        self::assertSame('1', $this->stored(FormTextRules::LINK_LIMIT_KEY));
    }
}
