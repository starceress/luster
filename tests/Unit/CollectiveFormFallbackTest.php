<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Adoption\Controllers\AdoptPublicController;
use Luster\Controllers\Public\AffiliateApplyController;
use Luster\Controllers\Public\CodesSubmitController;
use Luster\Controllers\Public\ContactController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Support\FormGuard;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Where the collective Contact, Code Donation, Adoption and Affiliate application forms
 * send a visitor when Luster has lost track of the page they came from (an expired
 * session, say): the Host page URL saved in Collective Settings, or with that box blank,
 * the filename it shows, under the Website Public URL. The same as every box in Owned
 * Settings. Contact, Code Donations and Adoptions used to go to the Website Public URL
 * itself. Affiliates took a saved "0" for a blank box, and a box of only spaces went to
 * the Website Public URL.
 *
 * A filled-in trap field is the quickest way to that redirect: each form answers it
 * before anything else it would need.
 */
final class CollectiveFormFallbackTest extends TestCase
{
    private const SITE = 'https://fans.test/gaia';

    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = [];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_coll_fallback_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test', 'site_url' => self::SITE], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)',
            "CREATE TABLE lstr_addons (addon_key TEXT PRIMARY KEY, version TEXT NOT NULL DEFAULT '1.0.0', installed_at TEXT NULL)",
            'CREATE TABLE lstr_rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, identifier TEXT NOT NULL, action TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0, last_attempt TEXT NOT NULL, blocked_until TEXT NULL, UNIQUE (identifier, action))',
        ] as $ddl) {
            $this->pdo->quiet($ddl);
        }
        $this->pdo->quiet("INSERT INTO lstr_addons (addon_key) VALUES ('Adoption')");
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function forms(): array
    {
        return [
            'Contact'        => ['collective_form_url_contact', 'contact.php'],
            'Code Donations' => ['collective_form_url_codes_submit', 'codes-submit.php'],
            'Adoptions'      => ['collective_form_url_adopt', 'adopt.php'],
            'Affiliates'     => ['collective_form_url_affiliate_apply', 'affiliates.php'],
        ];
    }

    private function save(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    private function sendTo(string $key): ?string
    {
        $request = new Request([], [FormGuard::OLD_TRAP => 'http://spam.test/', '_luster_embed_form' => 'm1'], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []);

        /** @var Response $response */
        $response = match ($key) {
            'collective_form_url_contact'         => (new ContactController($this->app))->collectiveSubmit($request, []),
            'collective_form_url_codes_submit'    => (new CodesSubmitController($this->app))->submit($request, ['id' => '0']),
            'collective_form_url_adopt'           => (new AdoptPublicController($this->app))->collectiveSubmit($request, []),
            'collective_form_url_affiliate_apply' => (new AffiliateApplyController($this->app))->collectiveSubmit($request, []),
        };
        self::assertTrue($response->isRedirect(), $key . ': a redirect');

        return $response->getRedirectUrl();
    }

    /** @dataProvider forms */
    public function testABlankBoxUsesTheFilenameItShows(string $key, string $file): void
    {
        self::assertSame(self::SITE . '/' . $file, $this->sendTo($key));
    }

    /**
     * Any saved page wins, "0" included: only an empty box means the filename. A
     * box saved empty, or holding only spaces, is empty too.
     *
     * @dataProvider forms
     */
    public function testASavedPageStillWins(string $key, string $file): void
    {
        foreach (['our-page.php' => 'our-page.php', '/our-page.php' => 'our-page.php', '0' => '0'] as $page => $address) {
            $this->save($key, (string) $page);
            self::assertSame(self::SITE . '/' . $address, $this->sendTo($key), (string) $page);
        }

        foreach (['' => 'saved empty', '   ' => 'only spaces'] as $blank => $label) {
            $this->save($key, (string) $blank);
            self::assertSame(self::SITE . '/' . $file, $this->sendTo($key), $label);
        }
    }

    /** @dataProvider forms */
    public function testASavedFullAddressIsUsedAsItIs(string $key, string $file): void
    {
        $this->save($key, 'https://elsewhere.test/' . $file);

        self::assertSame('https://elsewhere.test/' . $file, $this->sendTo($key));
    }

    /** @dataProvider forms */
    public function testThePageTheVisitorCameFromStillComesFirst(string $key, string $file): void
    {
        $_SESSION['lstr_embed_return_to'] = self::SITE . '/where-i-was.php';

        self::assertSame(self::SITE . '/where-i-was.php', $this->sendTo($key));
    }
}
