<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ListingController;
use Luster\Controllers\Admin\TemplatePackController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Version;
use Luster\Import\TemplateRescueScope;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\ListingSuccessMessage;
use Luster\Support\SampleTemplateData;
use Luster\Support\SuccessRenderer;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The Success Message editor: the listing's Templates tab and Global Templates save
 * it the way they save every template, Reset clears it, Preview draws every moment,
 * and History and template packs carry it. Saving, restoring or copying any other
 * template leaves it as it was.
 *
 * The listing settings table is built from the installer's own column list.
 */
final class SuccessMessageEditorTest extends TestCase
{
    private const OWN    = '{if_joined_pending}<p>Own thanks, {fan_name}, from {listing_title}</p>{/if_joined_pending}';
    private const GLOBAL = '{if_joined_pending}<p>Global thanks</p>{/if_joined_pending}';
    private const OTHER  = '{if_removed}<p>Another listing says goodbye</p>{/if_removed}';
    private const KEY    = 'success_template';

    private PDO $pdo;
    private Application $app;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        defined('LUSTER_BASE') || define('LUSTER_BASE', $root);

        $cfgPath = (string) tempnam(sys_get_temp_dir(), 'lstr_success_editor_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'site_name' => 'Test', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application($root, $cfgPath);
        unlink($cfgPath);

        $this->pdo = new class ('sqlite::memory:') extends PDO {
            /** MySQL's upsert, in SQLite's words, for the two tables saved here. */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $keys = ['lstr_site_settings' => 'setting_key', 'lstr_fanlisting_settings' => 'fanlisting_id'];
                if (str_contains($query, 'ON DUPLICATE KEY UPDATE')
                    && preg_match('/INSERT INTO\s+`?(\w+)`?/', $query, $table) === 1
                    && isset($keys[$table[1]])) {
                    $query = (string) preg_replace(
                        '/VALUES\((\w+)\)/',
                        'excluded.$1',
                        str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT (' . $keys[$table[1]] . ') DO UPDATE SET', $query),
                    );
                }

                return parent::prepare($query, $options);
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));

        $this->pdo->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
        $this->pdo->exec(self::settingsTableFromInstaller($root));
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_migrations (migration_number INTEGER PRIMARY KEY)');
        $this->pdo->exec(
            'CREATE TABLE lstr_template_revisions (
                id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, template_key TEXT NOT NULL,
                value TEXT NULL, saved_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, saved_by_admin_id INTEGER NULL
            )'
        );
        for ($n = 1; $n <= Version::LATEST_MIGRATION; $n++) {
            $this->pdo->exec('INSERT INTO lstr_migrations (migration_number) VALUES (' . $n . ')');
        }
        // Listing 3 is named like the Global Templates Preview's sample listing.
        $listings = [
            [1, 'Moon FL', 'https://fans.test/fl_moon/'],
            [2, 'Star <b>FL</b>', 'https://fans.test/fl_star/'],
            [3, SampleTemplateData::LISTING_TITLE, SampleTemplateData::LISTING_URL],
        ];
        foreach ($listings as [$id, $title, $url]) {
            $this->pdo->prepare("INSERT INTO owned (listingid, title, url, email, subject, dbtable) VALUES (?, ?, ?, 'owner@example.com', 'Moon', ?)")
                ->execute([$id, $title, $url, 'fl_' . $id]);
            $this->pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id) VALUES (?)')->execute([$id]);
        }

        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue($this->app->getDatabase(), $this->pdo);

        $_SESSION = ['lstr_admin_id' => 1];
    }

    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    // -----------------------------------------------------------------------
    // The listing's Templates tab
    // -----------------------------------------------------------------------

    public function testTheTemplatesTabSavesTheListingsOwnMessage(): void
    {
        $response = $this->listings()->saveTemplates($this->post([self::KEY => self::OWN, 'return_group' => 'success']), ['id' => '1']);

        self::assertSame(self::OWN, $this->own(1));
        self::assertNull($this->own(2), 'only that listing');
        self::assertSame([null], $this->history(1, self::KEY), 'what it was before (nothing) is in History');
        self::assertStringEndsWith('/admin/listings/1/edit?group=success#tab-templates', (string) $response->getRedirectUrl(), 'back on the Success Message');
    }

    /** @return array<string, array{string}> */
    public static function nothingOfItsOwn(): array
    {
        return [
            'blank'                        => [''],
            'the default'                  => [SuccessRenderer::defaultListingTemplate()],
            'the default, as a form sends' => [str_replace("\n", "\r\n", SuccessRenderer::defaultListingTemplate()) . "\r\n"],
            'the Global one'               => [self::GLOBAL],
        ];
    }

    /** What the box showed, sent back unchanged, saves nothing: the listing keeps following the Global one. */
    #[DataProvider('nothingOfItsOwn')]
    public function testTheTemplatesTabSavesNothingForWhatItWouldShowAnyway(string $sent): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->setOwn(1, self::OWN);

        $this->listings()->saveTemplates($this->post([self::KEY => $sent]), ['id' => '1']);

        self::assertNull($this->own(1));
        self::assertSame([self::OWN], $this->history(1, self::KEY));
    }

    public function testSavingTheTemplatesTabUnchangedLeavesHistoryAlone(): void
    {
        $this->setOwn(1, self::OWN);

        $this->listings()->saveTemplates($this->post([self::KEY => self::OWN]), ['id' => '1']);

        self::assertSame(self::OWN, $this->own(1));
        self::assertSame([], $this->history(1, self::KEY));
    }

    /**
     * A template the listing holds on purpose survives saving the tab unchanged,
     * even when it's Luster's default or the Global text, which a box the owner
     * changed to would save as nothing. A Fanatically import pins a listing that way
     * (TemplateRescueScope::standardText(), the exact text it saves) so it keeps
     * looking the way it did once the site's message becomes the Global one.
     *
     * @return array<string, array{string, string, string}> key, what the listing holds, the Global text
     */
    public static function heldOnPurpose(): array
    {
        return [
            'a Success Message pinned to Luster\'s default' => [self::KEY, TemplateRescueScope::standardText(self::KEY), self::GLOBAL],
            'Stats pinned to Luster\'s standard one'      => ['stats_template', TemplateRescueScope::standardText('stats_template'), '<p>Global stats for {listing_title}</p>'],
            'a Success Message that is the Global text'    => [self::KEY, self::GLOBAL, self::GLOBAL],
        ];
    }

    #[DataProvider('heldOnPurpose')]
    public function testSavingTheTabUnchangedKeepsATemplateTheListingHoldsOnPurpose(string $key, string $held, string $global): void
    {
        $this->pdo->prepare("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?) ON CONFLICT (setting_key) DO UPDATE SET setting_value = excluded.setting_value")
            ->execute(['listing_default_' . $key, $global]);
        $this->pdo->prepare("UPDATE lstr_fanlisting_settings SET {$key} = ? WHERE fanlisting_id = 1")->execute([$held]);
        $fansSaw = $this->fansSee(1);

        // As the box holds it, and as a browser sends a textarea back (CRLF).
        foreach ([$held, str_replace("\n", "\r\n", $held)] as $sent) {
            $this->listings()->saveTemplates($this->post([$key => $sent]), ['id' => '1']);

            $stmt = $this->pdo->prepare("SELECT {$key} FROM lstr_fanlisting_settings WHERE fanlisting_id = 1");
            $stmt->execute();
            self::assertSame($held, $stmt->fetchColumn(), 'kept exactly as it was saved');
        }
        self::assertSame([], $this->history(1, $key), 'nothing changed, so nothing to undo');
        self::assertSame($fansSaw, $this->fansSee(1));
    }

    public function testAPinnedMessageStaysWithLustersOwnWordsAndItsPreviewSaysSo(): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->setOwn(1, TemplateRescueScope::standardText(self::KEY));
        $builtIn = [];
        foreach (self::previewDraws() as $label => [$action, $sample]) {
            $builtIn[$label] = trim(SuccessRenderer::render('', $action, $sample));
        }
        self::assertSame($builtIn, $this->fansSee(1), 'Luster\'s own words, not the Global message');

        $preview = self::moments($this->listings()->templatesPreview(
            $this->post(['template_type' => 'success', 'template_html' => TemplateRescueScope::standardText(self::KEY)]),
            ['id' => '1'],
        )->getBody());
        $this->listings()->saveTemplates($this->post([self::KEY => TemplateRescueScope::standardText(self::KEY)]), ['id' => '1']);

        self::assertSame($builtIn, $this->fansSee(1), 'still, after saving the tab unchanged');
        self::assertSame($this->fansSee(1), $preview, 'and the Preview said so before saving');
    }

    /**
     * Reset to Default only changes the box's text, so it marks the box too
     * (reset_template[<name>], admin.js): with the listing's own message already the
     * Global text, the box would otherwise look unchanged and keep it, and the
     * listing wouldn't follow a later change to the Global one.
     */
    public function testResetToDefaultGivesUpAMessageEvenWhenItsTextMatches(): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->setOwn(1, self::GLOBAL);

        $this->listings()->saveTemplates($this->post([self::KEY => self::GLOBAL, 'reset_template' => [self::KEY => '1']]), ['id' => '1']);

        self::assertNull($this->own(1));
        $this->setGlobal('{if_joined_pending}<p>Newer global thanks</p>{/if_joined_pending}');
        self::assertSame('<p>Newer global thanks</p>', $this->fansSee(1)['After joining'], 'it follows the Global one now');
    }

    public function testWordsWrittenAfterResetToDefaultAreStillSaved(): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->setOwn(1, self::GLOBAL);

        $this->listings()->saveTemplates($this->post([self::KEY => self::OWN, 'reset_template' => [self::KEY => '1']]), ['id' => '1']);

        self::assertSame(self::OWN, $this->own(1));
    }

    public function testResettingOneBoxLeavesAnotherUnchangedBoxAlone(): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->setOwn(1, self::GLOBAL);

        $this->listings()->saveTemplates($this->post([self::KEY => self::GLOBAL, 'reset_template' => ['stats_template' => '1']]), ['id' => '1']);

        self::assertSame(self::GLOBAL, $this->own(1), 'only the box that was reset gives its text up');
    }

    /** Clearing the box, or Reset to Default (which fills in the Global text), gives the pin up. */
    public function testClearingOrResettingAPinnedMessageGivesItUp(): void
    {
        $this->setGlobal(self::GLOBAL);
        foreach (['cleared' => '', 'reset to the Global text' => self::GLOBAL] as $how => $sent) {
            $this->setOwn(1, TemplateRescueScope::standardText(self::KEY));

            $this->listings()->saveTemplates($this->post([self::KEY => $sent]), ['id' => '1']);

            self::assertNull($this->own(1), $how);
            self::assertSame('<p>Global thanks</p>', $this->fansSee(1)['After joining'], $how);
        }
    }

    public function testResetAllTemplatesClearsTheMessage(): void
    {
        $this->setOwn(1, self::OWN);
        $this->setOwn(2, self::OTHER);

        $this->listings()->resetAllTemplates($this->post([]), ['id' => '1']);

        self::assertNull($this->own(1));
        self::assertSame(self::OTHER, $this->own(2), 'only that listing');
    }

    /** A listing's toggles (button or link, and their words) follow the Global ones again. */
    public function testResetAllTemplatesPutsTheTogglesBack(): void
    {
        $settings = new ListingSettingsRepo($this->app->getDatabase());
        foreach ([1, 2] as $listing) {
            $settings->setAffiliateApplyStyle($listing, 'link');
            $settings->setAffiliateApplyToggleLabel($listing, 'Click here!');
            $settings->setCodesSubmitToggleStyle($listing, 'link');
            $settings->setCodesSubmitToggleLabel($listing, 'Send one');
        }

        $this->listings()->resetAllTemplates($this->post([]), ['id' => '1']);

        $row = fn(int $listing): array => $this->pdo->query(
            'SELECT affiliate_apply_style, affiliate_apply_toggle_label, codes_submit_style, codes_submit_toggle_label
             FROM lstr_fanlisting_settings WHERE fanlisting_id = ' . $listing
        )->fetch(\PDO::FETCH_NUM);
        self::assertSame([null, null, null, null], $row(1));
        self::assertSame(['link', 'Click here!', 'link', 'Send one'], $row(2), 'only that listing');
    }

    // -----------------------------------------------------------------------
    // Global Templates
    // -----------------------------------------------------------------------

    public function testGlobalTemplatesSavesTheMessageAndItsHistory(): void
    {
        $this->listings()->saveGlobalTemplates($this->post([ListingSuccessMessage::GLOBAL_KEY => self::GLOBAL]), []);

        self::assertSame(self::GLOBAL, $this->global());
        self::assertSame([null], $this->history(TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, ListingSuccessMessage::GLOBAL_KEY));
    }

    public function testGlobalTemplatesSavesNothingForTheDefault(): void
    {
        $this->setGlobal(self::GLOBAL);

        $this->listings()->saveGlobalTemplates($this->post([ListingSuccessMessage::GLOBAL_KEY => str_replace("\n", "\r\n", SuccessRenderer::defaultListingTemplate())]), []);

        self::assertNull($this->global());
        self::assertSame([self::GLOBAL], $this->history(TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, ListingSuccessMessage::GLOBAL_KEY));
    }

    public function testResetAllGlobalTemplatesClearsTheMessageWithItsHistory(): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->setOwn(1, self::OWN);

        $this->listings()->resetAllGlobalTemplates($this->post([]), []);

        self::assertNull($this->global());
        self::assertSame([self::GLOBAL], $this->history(TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, ListingSuccessMessage::GLOBAL_KEY));
        self::assertSame(self::OWN, $this->own(1), "a listing's own message isn't Global's to clear");
    }

    /** The Global toggles go back to a button with Luster's labels; a listing's own stay. */
    public function testResetAllGlobalTemplatesPutsTheTogglesBack(): void
    {
        $site = new SiteSettingsRepo($this->app->getDatabase());
        foreach (SiteSettingsRepo::GLOBAL_TOGGLE_SETTINGS as $key) {
            $site->set($key, str_ends_with($key, '_label') ? 'Mine' : 'link');
        }
        (new ListingSettingsRepo($this->app->getDatabase()))->setAffiliateApplyStyle(1, 'link');

        $this->listings()->resetAllGlobalTemplates($this->post([]), []);

        foreach (SiteSettingsRepo::GLOBAL_TOGGLE_SETTINGS as $key) {
            self::assertNull($site->get($key), $key);
        }
        self::assertSame('link', $this->pdo->query('SELECT affiliate_apply_style FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetchColumn());
    }

    public function testTheGlobalOneIsWhatAListingWithoutItsOwnShows(): void
    {
        $this->listings()->saveGlobalTemplates($this->post([ListingSuccessMessage::GLOBAL_KEY => self::GLOBAL]), []);
        $this->listings()->saveTemplates($this->post([self::KEY => self::OWN]), ['id' => '1']);

        $db      = $this->app->getDatabase();
        $message = new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db));
        $repo    = new ListingRepo($db, $this->app->getConfig());

        self::assertSame('<p>Own thanks, Usagi, from Moon FL</p>', $message->render($repo->getById(1), 'joined-pending', ['fan_name' => 'Usagi']));
        self::assertSame('<p>Global thanks</p>', $message->render($repo->getById(2), 'joined-pending', ['fan_name' => 'Usagi']));
    }

    // -----------------------------------------------------------------------
    // Preview
    // -----------------------------------------------------------------------

    public function testTheListingPreviewDrawsEveryMomentAsAFanSeesIt(): void
    {
        $body = $this->listings()->templatesPreview($this->post([
            'template_type' => 'success',
            'template_html' => '{if_joined_pending}<p>Hi {fan_name} at {listing_title} ({listing_url}), {action}</p>{/if_joined_pending}{if_removed}<p>Bye from {listing_title}{fan_name}</p>{/if_removed}{if_updated}&nbsp;{/if_updated}',
        ]), ['id' => '2'])->getBody();

        self::assertSame(array_keys(self::previewDraws()), self::labels($body), 'each moment, in order');
        $moments = self::moments($body);
        self::assertSame('<p>Hi Usagi at Star &lt;b&gt;FL&lt;/b&gt; (https://fans.test/fl_star/), joined-pending</p>', $moments['After joining']);
        self::assertSame('<p>Bye from Star &lt;b&gt;FL&lt;/b&gt;</p>', $moments['After a member removes themselves'], 'only joining has a name');
        foreach (['updated', 'updated-pending', 'reset-sent', 'reset-done', 'code-submitted', 'adopt-submitted'] as $action) {
            self::assertSame(SuccessRenderer::defaultTemplate($action), $moments[SuccessRenderer::LISTING_ACTION_LABELS[$action]], $action . ': nothing of its own, so Luster\'s sentence');
        }
    }

    public function testBothPreviewsFillEveryContactAndAffiliateToken(): void
    {
        $tpl = '{if_contact_sent}<p>C {sender_name} {sender_email} {listing_title}</p>{/if_contact_sent}'
            . '{if_affiliate_apply_sent}<p>A {aff_name} {aff_url} {if_aff_email}with {aff_email}{/if_aff_email}{if_no_aff_email}without{/if_no_aff_email} {listing_title}</p>{/if_affiliate_apply_sent}';
        $previews = [
            'listing' => [$this->listings()->templatesPreview($this->post(['template_type' => 'success', 'template_html' => $tpl]), ['id' => '2']), 'Star &lt;b&gt;FL&lt;/b&gt;'],
            'global'  => [$this->listings()->globalTemplatesPreview($this->post(['template_type' => 'success', 'template_html' => $tpl]), []), htmlspecialchars(SampleTemplateData::LISTING_TITLE, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
        ];

        foreach ($previews as $where => [$response, $title]) {
            $moments = self::moments($response->getBody());
            self::assertSame('<p>C Usagi usagi@example.com ' . $title . '</p>', $moments['After sending a contact message'], $where);
            self::assertSame('<p>A Moonlit Fans https://example.com/moonlit/ with owner@example.com ' . $title . '</p>', $moments['After applying to be an affiliate (with an email)'], $where);
            self::assertSame('<p>A Moonlit Fans https://example.com/moonlit/ without ' . $title . '</p>', $moments['After applying to be an affiliate (without an email)'], $where);
        }
    }

    public function testTheGlobalPreviewUsesTheSampleListing(): void
    {
        $body = $this->listings()->globalTemplatesPreview($this->post([
            'template_type' => 'success',
            'template_html' => SuccessRenderer::defaultListingTemplate() . '{if_reset_done}<p>{listing_title}</p>{/if_reset_done}',
        ]), [])->getBody();

        $moments = self::moments($body);
        self::assertSame(array_keys(self::previewDraws()), array_keys($moments));
        // The default's own reset-done part, the empty lines of the parts after it, then the added one.
        $after = count(SuccessRenderer::LISTING_ACTIONS) - 1 - (int) array_search('reset-done', SuccessRenderer::LISTING_ACTIONS, true);
        self::assertSame(SuccessRenderer::defaultTemplate('reset-done') . str_repeat("\n", $after) . '<p>' . SampleTemplateData::LISTING_TITLE . '</p>', $moments['After setting a new password']);
        self::assertSame(SuccessRenderer::defaultTemplate('joined-pending'), $moments['After joining']);
    }

    /** @return array<string, array{string}> What a box can hold when Preview is pressed. */
    public static function boxes(): array
    {
        $default = SuccessRenderer::defaultListingTemplate();

        return [
            'empty'                        => [''],
            'spaces only'                  => ["  \r\n\t "],
            'the default'                  => [$default],
            'the default, as a form sends' => [str_replace("\n", "\r\n", $default) . "\r\n"],
            'the Global text'              => [self::GLOBAL],
            'the Global text, padded'      => ["\r\n" . self::GLOBAL . '  '],
            'its own'                      => [self::OWN],
            'its own, padded'              => ["  \r\n" . self::OWN . "\r\n"],
            'a part with nothing to see'   => ['{if_removed}&nbsp;{/if_removed}'],
        ];
    }

    /** A listing's Preview shows what its fans get once the box is saved as it is, with a Global message and without one. */
    #[DataProvider('boxes')]
    public function testTheListingPreviewShowsWhatFansGetAfterSaving(string $box): void
    {
        foreach (['with a Global message' => self::GLOBAL, 'with no Global message' => null] as $how => $global) {
            $this->setGlobal($global);
            $this->setOwn(1, self::OTHER);

            $preview = self::moments($this->listings()->templatesPreview($this->post(['template_type' => 'success', 'template_html' => $box]), ['id' => '1'])->getBody());
            $this->listings()->saveTemplates($this->post([self::KEY => $box]), ['id' => '1']);

            self::assertSame($this->fansSee(1), $preview, $how);
        }
    }

    /** The Global Preview shows what a listing with no message of its own gets once the box is saved as it is. */
    #[DataProvider('boxes')]
    public function testTheGlobalPreviewShowsWhatFansGetAfterSaving(string $box): void
    {
        $this->setGlobal(self::OTHER);

        $preview = self::moments($this->listings()->globalTemplatesPreview($this->post(['template_type' => 'success', 'template_html' => $box]), [])->getBody());
        $this->listings()->saveGlobalTemplates($this->post([ListingSuccessMessage::GLOBAL_KEY => $box]), []);

        self::assertSame($this->fansSee(3), $preview);
    }

    // -----------------------------------------------------------------------
    // History
    // -----------------------------------------------------------------------

    public function testHistoryListsAndRestoresTheMessage(): void
    {
        $this->setOwn(1, self::OWN);
        $this->listings()->saveTemplates($this->post([self::KEY => self::OTHER]), ['id' => '1']);

        $listed = $this->json($this->packs()->revisions($this->get(['key' => self::KEY]), ['id' => '1']));
        self::assertTrue($listed['ok'] ?? false, json_encode($listed));
        self::assertSame([self::OWN], array_column($listed['revisions'], 'preview'));

        $restored = $this->json($this->packs()->restoreRevision($this->post([]), ['id' => '1', 'revisionId' => (string) $listed['revisions'][0]['id']]));
        self::assertTrue($restored['ok'] ?? false, json_encode($restored));
        self::assertSame(self::OWN, $this->own(1));

        $this->packs()->flushRevisions($this->post(['key' => self::KEY]), ['id' => '1']);
        self::assertSame([], $this->history(1, self::KEY));
    }

    public function testGlobalHistoryListsAndRestoresTheMessage(): void
    {
        $this->setGlobal(self::GLOBAL);
        $this->listings()->saveGlobalTemplates($this->post([ListingSuccessMessage::GLOBAL_KEY => self::OTHER]), []);

        $listed = $this->json($this->packs()->globalRevisions($this->get(['key' => ListingSuccessMessage::GLOBAL_KEY]), []));
        self::assertTrue($listed['ok'] ?? false, json_encode($listed));
        self::assertSame([self::GLOBAL], array_column($listed['revisions'], 'preview'));

        $this->packs()->globalRestoreRevision($this->post([]), ['revisionId' => (string) $listed['revisions'][0]['id']]);
        self::assertSame(self::GLOBAL, $this->global());
    }

    /** Restoring another template's History writes the whole row back, the message included. */
    public function testRestoringAnotherTemplateKeepsTheMessage(): void
    {
        $this->pdo->exec("UPDATE lstr_fanlisting_settings SET stats_template = 'old stats' WHERE fanlisting_id = 1");
        $this->listings()->saveTemplates($this->post(['stats_template' => 'new stats', self::KEY => self::OWN]), ['id' => '1']);
        $revision = (int) $this->pdo->query("SELECT id FROM lstr_template_revisions WHERE template_key = 'stats_template'")->fetchColumn();

        $this->packs()->restoreRevision($this->post([]), ['id' => '1', 'revisionId' => (string) $revision]);

        self::assertSame('old stats', $this->pdo->query('SELECT stats_template FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetchColumn());
        self::assertSame(self::OWN, $this->own(1));
    }

    // -----------------------------------------------------------------------
    // Template packs and Copy From
    // -----------------------------------------------------------------------

    public function testAListingPackCarriesTheMessage(): void
    {
        $this->setOwn(1, self::OWN);

        $pack = json_decode($this->packs()->export($this->post([]), ['id' => '1'])->getBody(), true);
        self::assertSame(self::OWN, $pack['templates'][self::KEY] ?? null);

        $pack = json_decode($this->packs()->export($this->post([]), ['id' => '2'])->getBody(), true);
        self::assertArrayNotHasKey(self::KEY, $pack['templates'], 'nothing saved, nothing in the pack');
    }

    public function testImportingAPackSavesTheMessage(): void
    {
        $this->setOwn(2, self::OTHER);

        $result = $this->json($this->packs()->importApply($this->post(['templates_json' => json_encode([self::KEY => self::OWN])]), ['id' => '2']));

        self::assertSame(['ok' => true, 'saved' => 1], $result);
        self::assertSame(self::OWN, $this->own(2));
        self::assertSame([self::OTHER], $this->history(2, self::KEY));
    }

    public function testImportingAPackWithoutTheMessageKeepsIt(): void
    {
        $this->setOwn(1, self::OWN);

        $this->packs()->importApply($this->post(['templates_json' => json_encode(['stats_template' => 'packed stats'])]), ['id' => '1']);

        self::assertSame(self::OWN, $this->own(1));
        self::assertSame([], $this->history(1, self::KEY));
    }

    public function testCopyFromBringsTheMessageOnlyWhenTicked(): void
    {
        $this->setOwn(2, self::OTHER);
        $this->setOwn(1, self::OWN);

        $preview = $this->json($this->packs()->copySource($this->get(['from' => '2']), ['id' => '1']));
        self::assertContains(['key' => self::KEY, 'label' => 'Success Message', 'current' => self::OWN, 'incoming' => self::OTHER, 'changed' => true, 'linked_note' => null], $preview['changes']);

        $this->packs()->copyApply($this->post(['from' => '2', 'keys_json' => json_encode(['stats_template'])]), ['id' => '1']);
        self::assertSame(self::OWN, $this->own(1), 'not ticked: kept');

        $this->packs()->copyApply($this->post(['from' => '2', 'keys_json' => json_encode([self::KEY])]), ['id' => '1']);
        self::assertSame(self::OTHER, $this->own(1));
        self::assertSame([self::OWN], $this->history(1, self::KEY));
    }

    public function testAPackCarriesTheContactAndAffiliatePartsToAnotherListing(): void
    {
        $message = '{if_contact_sent}<p>Thanks, {sender_name}!</p>{/if_contact_sent}{if_affiliate_apply_sent}<p>Got it, {aff_name}.</p>{/if_affiliate_apply_sent}';
        $this->setOwn(1, $message);

        $pack = json_decode($this->packs()->export($this->post([]), ['id' => '1'])->getBody(), true);
        $this->packs()->importApply($this->post(['templates_json' => json_encode([self::KEY => $pack['templates'][self::KEY] ?? ''])]), ['id' => '2']);

        self::assertSame($message, $this->own(2));
        $seen = $this->fansSee(2);
        self::assertSame('<p>Thanks, Usagi!</p>', $seen['After sending a contact message']);
        self::assertSame('<p>Got it, Moonlit Fans.</p>', $seen['After applying to be an affiliate (with an email)']);
    }

    public function testAnOldContactOrAffiliateMessageIsShownWithHowToKeepIt(): void
    {
        $html = (static function (array $vars): string {
            extract($vars);
            ob_start();
            include dirname(__DIR__, 2) . '/templates/admin/listings/_old-success-messages.php';
            return (string) ob_get_clean();
        })(['old_success_messages' => ['contact' => "<p>Old & \"kind\" words</p>", 'affiliate' => '<p>Ta</p>']]);

        self::assertStringContainsString('Your old contact form message', $html);
        self::assertStringContainsString('<code>{if_contact_sent}...{/if_contact_sent}</code>', $html);
        self::assertStringContainsString('&lt;p&gt;Old &amp; &quot;kind&quot; words&lt;/p&gt;</textarea>', $html, 'escaped');
        self::assertStringContainsString('Your old affiliate application message', $html);
        self::assertStringContainsString('<code>{if_affiliate_apply_sent}...{/if_affiliate_apply_sent}</code>', $html);
        self::assertStringNotContainsString(' name=', $html, 'never sent back with the form');
        self::assertStringNotContainsString('class="alert', $html, 'admin.js would fade an .alert away');

        $none = (static function (): string {
            $old_success_messages = [];
            ob_start();
            include dirname(__DIR__, 2) . '/templates/admin/listings/_old-success-messages.php';
            return (string) ob_get_clean();
        })();
        self::assertSame('', trim($none));
    }

    public function testTheGlobalPackCarriesTheMessage(): void
    {
        $this->setGlobal(self::GLOBAL);
        $pack = json_decode($this->packs()->globalExport($this->post([]), [])->getBody(), true);
        self::assertSame(self::GLOBAL, $pack['templates'][self::KEY] ?? null);

        $this->packs()->globalImportApply($this->post(['templates_json' => json_encode([self::KEY => self::OTHER])]), []);
        self::assertSame(self::OTHER, $this->global());
        self::assertSame([self::GLOBAL], $this->history(TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, ListingSuccessMessage::GLOBAL_KEY));
    }

    /** Copying a listing's templates to Global takes what that listing really shows. */
    public function testCopyingAListingToGlobalTakesWhatItShows(): void
    {
        $incoming = static fn(array $preview): ?string => array_column($preview['changes'], 'incoming', 'key')[self::KEY] ?? null;

        self::assertSame(SuccessRenderer::defaultListingTemplate(), $incoming($this->json($this->packs()->globalCopySource($this->get(['from' => '1']), []))), 'nothing saved: the default');

        $this->setGlobal(self::GLOBAL);
        self::assertSame(self::GLOBAL, $incoming($this->json($this->packs()->globalCopySource($this->get(['from' => '1']), []))));

        $this->setOwn(1, self::OWN);
        self::assertSame(self::OWN, $incoming($this->json($this->packs()->globalCopySource($this->get(['from' => '1']), []))));

        $this->packs()->globalCopyApply($this->post(['from' => '1', 'keys_json' => json_encode([self::KEY])]), []);
        self::assertSame(self::OWN, $this->global());
    }

    // -----------------------------------------------------------------------
    // The pages
    // -----------------------------------------------------------------------

    public function testEveryMomentHasALabel(): void
    {
        self::assertSame(SuccessRenderer::LISTING_ACTIONS, array_keys(SuccessRenderer::LISTING_ACTION_LABELS));
    }

    /** Both editors' token lists name every moment's part, and nothing a listing's message can't show. */
    public function testBothTokenListsNameEveryMoment(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['templates/admin/listings/edit.php' => self::KEY, 'templates/admin/listings/global-templates.php' => ListingSuccessMessage::GLOBAL_KEY] as $file => $textarea) {
            $view = (string) file_get_contents($root . '/' . $file);
            preg_match_all("/\\\$l?tok\\('" . $textarea . "', '\\{if_(\\w+)\\}/", $view, $found);
            $expected = array_map(static fn(string $a): string => str_replace('-', '_', $a), SuccessRenderer::LISTING_ACTIONS);
            // {if_aff_email} is a condition on the applicant, not a moment.
            self::assertSame($expected, array_values(array_diff($found[1], ['aff_email'])), $file);
        }
    }

    public function testGlobalTemplatesShowsTheMessageBox(): void
    {
        $page = self::renderView('templates/admin/listings/global-templates.php', [
            'base_url'                => 'https://luster.test',
            'globals'                 => [ListingSuccessMessage::GLOBAL_KEY => self::GLOBAL],
            'template_sources'        => [self::KEY => 'custom'],
            'global_members_per_page' => null,
            'csrf_token'              => 't',
        ]);
        self::assertStringContainsString('<textarea name="listing_default_success_template" id="listing_default_success_template" class="form form-mono" spellcheck="false" aria-label="Success Message template">' . htmlspecialchars(self::GLOBAL, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</textarea>', $page);
        self::assertMatchesRegularExpression('#Success Message <span class="badge badge-current[^"]*">Custom</span>#', $page);

        $page = self::renderView('templates/admin/listings/global-templates.php', ['base_url' => 'https://luster.test', 'globals' => [], 'template_sources' => [], 'global_members_per_page' => null, 'csrf_token' => 't']);
        self::assertStringContainsString('spellcheck="false" aria-label="Success Message template">' . htmlspecialchars(SuccessRenderer::defaultListingTemplate(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</textarea>', $page, 'nothing saved: the default');
        preg_match('#<script type="application/json" id="luster-coltpl-defaults">(.*?)</script>#s', $page, $defaults);
        self::assertSame(SuccessRenderer::defaultListingTemplate(), json_decode($defaults[1] ?? '', true)[ListingSuccessMessage::GLOBAL_KEY] ?? null, 'Reset to Luster Default');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * lstr_fanlisting_settings as the installer makes it, every column as SQLite
     * text with the installer's NOT NULL defaults.
     */
    private static function settingsTableFromInstaller(string $root): string
    {
        $installer = (string) file_get_contents($root . '/install/index.php');
        self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `lstr_fanlisting_settings` \((.*?)\) ENGINE/s', $installer, $table));
        $columns = [];
        foreach (explode("\n", $table[1]) as $line) {
            if (preg_match('/^\s*`(\w+)`\s+(.*)$/', $line, $column) !== 1) {
                continue;
            }
            if ($column[1] === 'fanlisting_id') {
                $columns[] = 'fanlisting_id INTEGER PRIMARY KEY';
                continue;
            }
            $columns[] = $column[1] . (preg_match("/NOT NULL DEFAULT ('[^']*'|-?\\d+)/", $column[2], $default) === 1 ? ' TEXT NOT NULL DEFAULT ' . $default[1] : ' TEXT NULL');
        }
        self::assertContains('success_template TEXT NULL', $columns);

        return 'CREATE TABLE lstr_fanlisting_settings (' . implode(', ', $columns) . ')';
    }

    private function listings(): ListingController
    {
        return new ListingController($this->app);
    }

    private function packs(): TemplatePackController
    {
        return new TemplatePackController($this->app);
    }

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request([], $body + ['_csrf' => $this->app->getCSRF()->token()], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    }

    /** @param array<string, string> $query */
    private function get(array $query): Request
    {
        return new Request($query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return (array) json_decode($response->getBody(), true);
    }

    private function own(int $listing): ?string
    {
        $value = $this->pdo->query('SELECT success_template FROM lstr_fanlisting_settings WHERE fanlisting_id = ' . $listing)->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function setOwn(int $listing, ?string $value): void
    {
        $this->pdo->prepare('UPDATE lstr_fanlisting_settings SET success_template = ? WHERE fanlisting_id = ?')->execute([$value, $listing]);
    }

    private function global(): ?string
    {
        $value = $this->pdo->query("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'listing_default_success_template'")->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function setGlobal(?string $value): void
    {
        $this->pdo->prepare("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('listing_default_success_template', ?) ON CONFLICT (setting_key) DO UPDATE SET setting_value = excluded.setting_value")->execute([$value]);
    }

    /** @return list<?string> What History holds for a key, oldest first. */
    private function history(int $listing, string $key): array
    {
        $stmt = $this->pdo->prepare('SELECT value FROM lstr_template_revisions WHERE fanlisting_id = ? AND template_key = ? ORDER BY id');
        $stmt->execute([$listing, $key]);

        return array_column($stmt->fetchAll(), 'value');
    }

    /**
     * What a listing's fans see at each moment, from what's saved now, through the
     * same path the forms use; under the Preview's labels, trimmed like moments().
     *
     * @return array<string, string>
     */
    private function fansSee(int $listing): array
    {
        $db      = $this->app->getDatabase();
        $message = new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db));
        $row     = (new ListingRepo($db, $this->app->getConfig()))->getById($listing);
        self::assertNotNull($row);

        $seen = [];
        foreach (self::previewDraws() as $label => [$action, $sample]) {
            $seen[$label] = trim($message->render($row, $action, $sample));
        }

        return $seen;
    }

    /**
     * The Preview's draws, as previewSuccessMoments() makes them: each moment under its
     * label with the sample values its form would fill in, and the affiliate moment twice,
     * with an email and without.
     *
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    private static function previewDraws(): array
    {
        $draws = [];
        foreach (SuccessRenderer::LISTING_ACTION_LABELS as $action => $label) {
            if ($action === 'affiliate-apply-sent') {
                $applicant = ['aff_name' => 'Moonlit Fans', 'aff_url' => 'https://example.com/moonlit/'];
                $draws[$label . ' (with an email)']    = [$action, $applicant + ['aff_email' => 'owner@example.com']];
                $draws[$label . ' (without an email)'] = [$action, $applicant + ['aff_email' => '']];
                continue;
            }
            $draws[$label] = [$action, match ($action) {
                'joined-pending' => ['fan_name' => 'Usagi'],
                'contact-sent'   => ['sender_name' => 'Usagi', 'sender_email' => 'usagi@example.com'],
                default          => [],
            }];
        }

        return $draws;
    }

    /** @return list<string> The Preview's labels, in order. */
    private static function labels(string $body): array
    {
        return array_keys(self::moments($body));
    }

    /** @return array<string, string> Each label of the Preview, and what's drawn under it, trimmed. */
    private static function moments(string $body): array
    {
        preg_match('#<body>(.*)<script#s', $body, $inner);
        $parts = preg_split('#<div style="[^"]*text-transform:uppercase[^"]*">(.*?)</div>#s', $inner[1] ?? '', -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $moments = [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $moments[html_entity_decode($parts[$i], ENT_QUOTES, 'UTF-8')] = trim($parts[$i + 1]);
        }

        return $moments;
    }

    /** @param array<string, mixed> $vars */
    private static function renderView(string $file, array $vars): string
    {
        $render = static function (string $lusterViewFile, array $lusterViewVars): string {
            extract($lusterViewVars);
            ob_start();
            require $lusterViewFile;

            return (string) ob_get_clean();
        };

        return $render(dirname(__DIR__, 2) . '/' . $file, $vars);
    }
}
