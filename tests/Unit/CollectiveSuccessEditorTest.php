<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\SettingsController;
use Luster\Controllers\Public\CollectiveUpdateController;
use Luster\Controllers\Admin\TemplatePackController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Version;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\SuccessRenderer;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Thank-you messages, unit T2b, the editor: Collective Templates saves the Collective
 * Success Message with History like every template (Luster's own text sent back saves
 * nothing), Reset All clears it, Preview draws every moment the way fans would see it,
 * template packs carry it, and the page shows its box, its tokens and any old message
 * from before.
 */
final class CollectiveSuccessEditorTest extends TestCase
{
    private const KEY   = CollectiveSuccessMessage::KEY;
    private const OWN   = '{if_contact_sent}<p>Thanks, {sender_name}!</p>{/if_contact_sent}{if_kim_signed_up}<p>Welcome, {fan_name}</p>{/if_kim_signed_up}';
    private const OTHER = '{if_code_submitted}<p>Lovely code</p>{/if_code_submitted}';

    private PDO $pdo;
    private Application $app;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        defined('LUSTER_BASE') || define('LUSTER_BASE', $root);

        $cfgPath = (string) tempnam(sys_get_temp_dir(), 'lstr_collective_success_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'site_name' => 'Test', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application($root, $cfgPath);
        unlink($cfgPath);

        $this->pdo = new class ('sqlite::memory:') extends PDO {
            /** MySQL's upsert, in SQLite's words, for the settings table. */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'ON DUPLICATE KEY UPDATE') && str_contains($query, 'lstr_site_settings')) {
                    $query = (string) preg_replace(
                        '/VALUES\((\w+)\)/',
                        'excluded.$1',
                        str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT (setting_key) DO UPDATE SET', $query),
                    );
                }

                return parent::prepare($query, $options);
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_migrations (migration_number INTEGER PRIMARY KEY)');
        $this->pdo->exec(
            'CREATE TABLE lstr_template_revisions (
                id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, template_key TEXT NOT NULL,
                value TEXT NULL, saved_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, saved_by_admin_id INTEGER NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE lstr_activity_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NULL, ip_address TEXT NULL, created_at TEXT NULL
            )'
        );
        for ($n = 1; $n <= Version::LATEST_MIGRATION; $n++) {
            $this->pdo->exec('INSERT INTO lstr_migrations (migration_number) VALUES (' . $n . ')');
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
    // Saving
    // -----------------------------------------------------------------------

    public function testSavingKeepsTheMessageAndWhatItWasInHistory(): void
    {
        $response = $this->settings()->updateTemplates($this->post([self::KEY => self::OWN, 'return_group' => 'success']), []);

        self::assertSame(self::OWN, $this->saved());
        self::assertSame([null], $this->history(), 'what it was before (nothing) is in History');
        self::assertStringEndsWith('/admin/collective/templates?group=success', (string) $response->getRedirectUrl(), 'back on the Success Message');
    }

    /** @return array<string, array{string}> */
    public static function lustersOwn(): array
    {
        $default = SuccessRenderer::defaultCollectiveTemplate();

        return [
            'blank'                        => [''],
            'spaces'                       => ["  \r\n "],
            'the default'                  => [$default],
            'the default, as a form sends' => [str_replace("\n", "\r\n", $default) . "\r\n"],
        ];
    }

    /** What the box shows when nothing's saved, sent back, saves nothing: fans keep getting Luster's sentences, new ones too. */
    #[DataProvider('lustersOwn')]
    public function testSendingBackLustersOwnSavesNothing(string $sent): void
    {
        $this->save(self::OWN);

        $this->settings()->updateTemplates($this->post([self::KEY => $sent]), []);

        self::assertNull($this->saved());
        self::assertSame([self::OWN], $this->history());
    }

    public function testSavingItUnchangedLeavesHistoryAlone(): void
    {
        $this->save(self::OWN);

        $this->settings()->updateTemplates($this->post([self::KEY => str_replace("\n", "\r\n", self::OWN)]), []);

        self::assertSame([], $this->history());
    }

    /** Reset All clears it; the two old messages are left for the notice under the box. */
    public function testResetAllClearsItButNotTheOldMessages(): void
    {
        $this->save(self::OWN);
        $this->site()->set('collective_contact_sent_template', '<p>Old contact words</p>');
        $this->site()->set('collective_affiliate_apply_sent_template', '<p>Old affiliate words</p>');

        $this->settings()->resetAllTemplates($this->post([]), []);

        self::assertNull($this->saved());
        self::assertSame('<p>Old contact words</p>', $this->site()->get('collective_contact_sent_template'));
        self::assertSame('<p>Old affiliate words</p>', $this->site()->get('collective_affiliate_apply_sent_template'));
    }

    /**
     * The toggles beside the templates (button or link, and their words) go back to a
     * button with Luster's labels too.
     */
    public function testResetAllPutsTheTogglesBack(): void
    {
        $this->site()->set('collective_affiliate_apply_style', 'link');
        $this->site()->set('collective_affiliate_apply_toggle_label', 'Click here!');
        $this->site()->set('collective_codes_submit_style', 'link');
        $this->site()->set('collective_codes_submit_toggle_label', 'Send one');

        $this->settings()->resetAllTemplates($this->post([]), []);

        foreach (SiteSettingsRepo::COLLECTIVE_TOGGLE_SETTINGS as $key) {
            self::assertNull($this->site()->get($key), $key);
        }
    }

    // -----------------------------------------------------------------------
    // History and template packs
    // -----------------------------------------------------------------------

    public function testHistoryRestoresIt(): void
    {
        $this->settings()->updateTemplates($this->post([self::KEY => self::OWN]), []);
        $this->settings()->updateTemplates($this->post([self::KEY => self::OTHER]), []);
        $ownId = (int) $this->pdo->query("SELECT id FROM lstr_template_revisions WHERE template_key = '" . self::KEY . "' AND value IS NOT NULL")->fetchColumn();

        $this->packs()->collectiveRestoreRevision($this->post([]), ['revisionId' => (string) $ownId]);

        self::assertSame(self::OWN, $this->saved());
        self::assertSame([null, self::OWN, self::OTHER], $this->history());
    }

    public function testThePackCarriesIt(): void
    {
        $this->save(self::OWN);
        $pack = json_decode($this->packs()->collectiveExport($this->post([]), [])->getBody(), true);
        self::assertSame(self::OWN, $pack['templates'][self::KEY] ?? null);

        $this->packs()->collectiveImportApply($this->post(['templates_json' => json_encode([self::KEY => self::OTHER])]), []);
        self::assertSame(self::OTHER, $this->saved());
        self::assertSame([self::OWN], $this->history());
    }

    // -----------------------------------------------------------------------
    // Preview
    // -----------------------------------------------------------------------

    public function testThePreviewDrawsEveryMomentAsFansWouldSeeIt(): void
    {
        $tpl = '{if_contact_sent}<p>C {sender_name} {sender_email}</p>{/if_contact_sent}'
            . '{if_affiliate_apply_sent}<p>A {aff_name} {aff_url} {if_aff_email}with {aff_email}{/if_aff_email}{if_no_aff_email}without{/if_no_aff_email}</p>{/if_affiliate_apply_sent}'
            . '{if_adopt_submitted}<p>Adopt {listing_title} {listing_url}</p>{/if_adopt_submitted}'
            . '{if_kim_signed_up}<p>KIM {fan_name}, {action}</p>{/if_kim_signed_up}';

        $moments = self::moments($this->preview($tpl));

        self::assertSame(array_keys(self::previewDraws()), array_keys($moments), 'each moment, in order');
        self::assertSame('<p>C Usagi usagi@example.com</p>', $moments['After sending a contact message']);
        self::assertSame('<p>A Moonlit Fans https://example.com/moonlit/ with owner@example.com</p>', $moments['After applying to be an affiliate (with an email)']);
        self::assertSame('<p>A Moonlit Fans https://example.com/moonlit/ without</p>', $moments['After applying to be an affiliate (without an email)']);
        self::assertSame('<p>Adopt Moonlit Harbor https://example.com/moonlit-harbor/</p>', $moments['After applying to adopt (Adoption add-on)']);
        self::assertSame('<p>KIM Usagi, kim-signed-up</p>', $moments['After signing up to the KIM List (KIM add-on)']);
        foreach (['code-submitted', 'kim-updated', 'kim-email-changed', 'kim-removed', 'kim-reset-sent', 'kim-reset-done', 'collective-update-sent'] as $action) {
            self::assertSame(SuccessRenderer::defaultTemplate($action), $moments[SuccessRenderer::COLLECTIVE_ACTION_LABELS[$action]], $action . ': nothing of its own, so Luster\'s sentence');
        }
        $updated = SuccessRenderer::COLLECTIVE_ACTION_LABELS['collective-updated'];
        self::assertSame(self::sampleLists(), $moments[$updated . ' (with changes)'], 'Luster\'s lists, with no words of its own');
        self::assertStringContainsString('No changes were needed', $moments[$updated . ' (nothing to change)']);
        self::assertSame('<p class="fl-success">Done! Membership deleted: Moonlit Harbor (Sailor Moon).</p>', $moments[SuccessRenderer::COLLECTIVE_ACTION_LABELS['collective-update-removed']]);

        $this->save($tpl);
        self::assertSame($this->fansSee(), $moments, 'what a fan sees, through the forms\' own path');
    }

    /** @return array<string, array{string}> */
    public static function emptyBoxes(): array
    {
        return ['empty' => [''], 'spaces' => ["  \r\n\t "], 'the default' => [SuccessRenderer::defaultCollectiveTemplate()]];
    }

    /** A box with nothing of its own previews Luster's sentences, as fans would get them; never "the template is empty". */
    #[DataProvider('emptyBoxes')]
    public function testAnEmptyBoxPreviewsLustersSentences(string $box): void
    {
        $moments = self::moments($this->preview($box));

        self::assertSame($this->fansSee(), $moments);
        self::assertSame('<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>', $moments['After sending a contact message']);
    }

    /**
     * admin.js answers an empty box itself ("The template is empty") without asking the
     * server, except for the Success Messages, whose empty box means Luster's sentences.
     */
    public function testAdminJsSendsAnEmptyBoxToThePreview(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/admin.js');

        self::assertSame(1, preg_match("/if \\(!tplHtml\\.trim\\(\\)([^{]*)\\{\\s*if \\(!coltplModal/", $js, $shortcut), 'the empty-box shortcut');
        self::assertStringContainsString("type !== 'collective_success'", $shortcut[1]);
        self::assertStringContainsString("type !== 'success'", $shortcut[1], "the listing one's too");
        self::assertStringContainsString("collective_success: 'Success Message Preview'", $js, 'the Preview window has a title');
        self::assertStringContainsString('data-tpltype="collective_success"', (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/collective/templates.php'));
    }

    // -----------------------------------------------------------------------
    // The page
    // -----------------------------------------------------------------------

    public function testEveryMomentHasALabelAndADefault(): void
    {
        self::assertSame(SuccessRenderer::COLLECTIVE_ACTIONS, array_keys(SuccessRenderer::COLLECTIVE_ACTION_LABELS));
        foreach (SuccessRenderer::COLLECTIVE_ACTIONS as $action) {
            self::assertStringNotContainsString('<p>Done.</p>', SuccessRenderer::defaultTemplate($action), $action);
            $condition = str_replace('-', '_', $action);
            self::assertStringContainsString('{if_' . $condition . '}' . SuccessRenderer::defaultTemplate($action) . '{/if_' . $condition . '}', SuccessRenderer::defaultCollectiveTemplate());
        }
        self::assertSame(SuccessRenderer::defaultCollectiveTemplate(), SiteSettingsRepo::collectiveDefaults()[self::KEY], 'Reset to Luster Default fills in this');
        self::assertArrayNotHasKey('collective_contact_sent_template', SiteSettingsRepo::collectiveDefaults(), 'nothing reads the old message');
    }

    /** The token list names every moment's part, and nothing else. */
    public function testTheTokenListNamesEveryMoment(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/collective/templates.php');
        preg_match_all("/\\\$tok\\('" . self::KEY . "', '\\{if_(\\w+)\\}/", $view, $found);

        $expected = array_map(static fn(string $a): string => str_replace('-', '_', $a), SuccessRenderer::COLLECTIVE_ACTIONS);
        // {if_aff_email} and {if_no_changes} are conditions on what happened, not moments.
        self::assertSame($expected, array_values(array_diff($found[1], ['aff_email', 'no_changes'])));
    }

    public function testThePageShowsTheBoxWithWhatsSavedOrLustersOwn(): void
    {
        $page = self::renderPage([self::KEY => self::OWN], []);
        self::assertStringContainsString('<textarea name="' . self::KEY . '" id="' . self::KEY . '" class="form form-mono" spellcheck="false" aria-label="Success Message template">' . htmlspecialchars(self::OWN, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</textarea>', $page);
        self::assertMatchesRegularExpression('#Success Message <span class="badge badge-current[^"]*">Custom</span>#', $page);
        self::assertMatchesRegularExpression('#<option value="success"( selected)?>Success Message</option>#', $page, 'in the template menu');

        $page = self::renderPage([], []);
        self::assertStringContainsString('spellcheck="false" aria-label="Success Message template">' . htmlspecialchars(SuccessRenderer::defaultCollectiveTemplate(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</textarea>', $page, 'nothing saved: the default');
        self::assertMatchesRegularExpression('#Success Message <span class="badge badge-inactive[^"]*">Built-in</span>#', $page);
        self::assertStringNotContainsString('Your old ', $page);
        preg_match('#<script type="application/json" id="luster-coltpl-defaults">(.*?)</script>#s', $page, $defaults);
        self::assertSame(SuccessRenderer::defaultCollectiveTemplate(), json_decode($defaults[1] ?? '', true)[self::KEY] ?? null, 'Reset to Luster Default');
    }

    public function testAnOldMessageIsShownUnderTheBoxWithHowToKeepIt(): void
    {
        $page = self::renderPage([], ['contact' => '<p>Old & dear</p>']);

        self::assertStringContainsString('Your old contact form message', $page);
        self::assertStringContainsString('Your collective has a message saved for its contact form', $page);
        self::assertStringContainsString('<code>{if_contact_sent}...{/if_contact_sent}</code>', $page);
        self::assertStringContainsString('readonly aria-label="Your old contact form message">&lt;p&gt;Old &amp; dear&lt;/p&gt;</textarea>', $page);
        self::assertStringNotContainsString('affiliate application message', $page);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function settings(): SettingsController
    {
        return new SettingsController($this->app);
    }

    private function packs(): TemplatePackController
    {
        return new TemplatePackController($this->app);
    }

    private function site(): SiteSettingsRepo
    {
        return new SiteSettingsRepo($this->app->getDatabase());
    }

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request([], $body + ['_csrf' => $this->app->getCSRF()->token()], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);
    }

    private function save(?string $value): void
    {
        $this->site()->set(self::KEY, $value);
    }

    private function saved(): ?string
    {
        return $this->site()->get(self::KEY);
    }

    /** @return list<?string> What History holds for the message, oldest first. */
    private function history(): array
    {
        $stmt = $this->pdo->prepare('SELECT value FROM lstr_template_revisions WHERE fanlisting_id = ? AND template_key = ? ORDER BY id');
        $stmt->execute([TemplateRevisionRepo::COLLECTIVE_ID, self::KEY]);

        return array_column($stmt->fetchAll(), 'value');
    }

    private function preview(string $tpl): string
    {
        return $this->settings()->previewCollectiveTemplate($this->post(['template_type' => 'collective_success', 'template_html' => $tpl]), [])->getBody();
    }

    /** The Preview's sample lists for the collective update (coltplPreviewSuccess()). */
    private static function sampleLists(): string
    {
        return CollectiveUpdateController::renderSuccessSections([[
            'intro' => 'Your information has been successfully updated across the following listing(s):',
            'items' => [['title' => 'Moonlit Harbor', 'subject' => 'Sailor Moon'], ['title' => 'Starlight Garden', 'subject' => '']],
            'outro' => 'Your changes are effective immediately.',
        ]]);
    }

    /**
     * The Preview's draws: each moment under its label with the sample values its form
     * would fill in, the affiliate moment twice, and the collective update with sample
     * lists, with nothing changed, and after a removal (the lists, and whether nothing
     * changed, as a third and fourth value).
     *
     * @return array<string, array{0: string, 1: array<string, string>, 2?: string, 3?: bool}>
     */
    private static function previewDraws(): array
    {
        $draws = [];
        foreach (SuccessRenderer::COLLECTIVE_ACTION_LABELS as $action => $label) {
            if ($action === 'collective-updated') {
                $draws[$label . ' (with changes)']      = [$action, [], self::sampleLists(), false];
                $draws[$label . ' (nothing to change)'] = [$action, [], '', true];
                continue;
            }
            if ($action === 'collective-update-removed') {
                $draws[$label] = [$action, [], 'Membership deleted: Moonlit Harbor (Sailor Moon)', false];
                continue;
            }
            if ($action === 'affiliate-apply-sent') {
                $applicant = ['aff_name' => 'Moonlit Fans', 'aff_url' => 'https://example.com/moonlit/'];
                $draws[$label . ' (with an email)']    = [$action, $applicant + ['aff_email' => 'owner@example.com']];
                $draws[$label . ' (without an email)'] = [$action, $applicant + ['aff_email' => '']];
                continue;
            }
            $draws[$label] = [$action, match ($action) {
                'contact-sent'    => ['sender_name' => 'Usagi', 'sender_email' => 'usagi@example.com'],
                'adopt-submitted' => ['listing_title' => 'Moonlit Harbor', 'listing_url' => 'https://example.com/moonlit-harbor/'],
                'kim-signed-up'   => ['fan_name' => 'Usagi'],
                default           => [],
            }];
        }

        return $draws;
    }

    /**
     * What fans see at each moment from what's saved now, through CollectiveSuccessMessage
     * (the forms' own path), under the Preview's labels, trimmed like moments().
     *
     * @return array<string, string>
     */
    private function fansSee(): array
    {
        $message = new CollectiveSuccessMessage($this->site());
        $seen    = [];
        foreach (self::previewDraws() as $label => $draw) {
            $seen[$label] = trim(isset($draw[2])
                ? $message->renderWithChanges($draw[0], $draw[2], $draw[3])
                : $message->render($draw[0], $draw[1]));
        }

        return $seen;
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

    /**
     * The Collective Templates view, on its Success Message group.
     *
     * @param array<string, string> $saved
     * @param array<string, string> $old
     */
    private static function renderPage(array $saved, array $old): string
    {
        $render = static function (array $lusterViewVars): string {
            extract($lusterViewVars);
            ob_start();
            include dirname(__DIR__, 2) . '/templates/admin/collective/templates.php';

            return (string) ob_get_clean();
        };

        return $render([
            'base_url'             => 'https://luster.test',
            // Every key, as the controller's getMany() hands them over.
            'collective_templates' => $saved + array_fill_keys(array_keys(SiteSettingsRepo::collectiveDefaults()), null),
            'old_success_messages' => $old,
            'activeGroup'          => 'success',
            'success'              => '',
            'error'                => '',
            'csrf_token'           => 't',
            'collective_affiliate_apply_style'        => 'button',
            'collective_codes_submit_style'           => 'button',
            'collective_affiliate_apply_toggle_label' => null,
            'collective_codes_submit_toggle_label'    => null,
        ]);
    }
}
