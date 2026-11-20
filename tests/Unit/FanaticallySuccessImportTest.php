<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Request;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\SuccessRenderer;
use Luster\Tests\Unit\Support\RunsTemplateRescue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The template import brings Fanatically's thank-you messages over as Luster's
 * Success Message (SM-2b): one per place, made from that place's join.php,
 * update.php, lostpass.php and delete.php (a folder's own, else the site-wide one),
 * carried by one row, offered as its own destination, with the same pins and
 * "same as site-wide" rules as the other listing templates, decided apart from
 * each file's own form page.
 *
 * Every test runs in a separate process (RunsTemplateRescue defines LUSTER_BASE).
 */
final class FanaticallySuccessImportTest extends TestCase
{
    use RunsTemplateRescue;

    /** Fanatically's shipped pages, in the ZIP so each of the owner's is told from them. */
    private const DEFAULTS = [
        'fanatically/admin/default-templates/display/join.php'     => '<div class="fan-join-page">{if_success}<div class="fan-success"><p>Thank you for joining <strong>{title}</strong>!</p></div>{/if_success}{if_form}{form}{/if_form}</div>',
        'fanatically/admin/default-templates/display/update.php'   => '<div class="fan-update-page">{form}</div>',
        'fanatically/admin/default-templates/display/lostpass.php' => '<div class="fan-lostpass-page">{if_success}<div class="fan-success"><p>If that email address is registered with <strong>{title}</strong>, a new password has been sent to it.</p></div>{/if_success}{if_form}{form}{/if_form}</div>',
        'fanatically/admin/default-templates/display/delete.php'   => '<div class="fan-delete-page">{if_success}<div class="fan-success"><p>You have been removed from <strong>{title}</strong>. A confirmation email has been sent to your address.</p></div>{/if_success}{if_form}{form}{/if_form}</div>',
    ];

    private const SITE = 'fanatically/templates/display/';

    private const GLOBAL_DEST = 'site:listing_default_success_template';

    /**
     * The most the 4,997-folder previews below may use: 75% of the 128 MB limit they
     * set. It was 80 MB until the preview's file lists (Nov 17) took them to just
     * under 80 MB on PHP 8.2 and about 83 MB on 8.1. That still fits the limit with
     * room to spare, and real sites have tens of folders, not thousands. A jump past
     * this is what these tests are here to catch.
     */
    private const PREVIEW_MEMORY_CEILING = 96 * 1024 * 1024;

    /** A form page of the owner's: its wrapper, its thank-you words, and the form. */
    private static function page(string $class, string $words): string
    {
        return '<div class="' . $class . '">{if_success}' . $words . '{/if_success}{if_form}{form}{/if_form}</div>';
    }

    // -----------------------------------------------------------------------
    // The site's message becomes the Global Success Message
    // -----------------------------------------------------------------------

    #[RunInSeparateProcess]
    public function testTheSiteWideMessagesBecomeTheGlobalSuccessMessage(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, self::DEFAULTS + [
            self::SITE . 'join.php'     => self::page('j', '<p>Thanks for joining {title}!</p>'),
            self::SITE . 'update.php'   => '<div>{form}{if_pending}<p>Held for a look.</p>{/if_pending}</div>',
            self::SITE . 'lostpass.php' => self::page('l', '<p>Check your inbox.</p>'),
            self::SITE . 'delete.php'   => self::page('d', '<p>Bye from {title}!</p>'),
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('<strong>Global Templates: Success Message</strong>', $page);
        self::assertStringContainsString('name="pick[' . self::GLOBAL_DEST . ']" value="' . $this->rowOf(self::SITE . 'join.php') . '"', $page, 'join.php carries it');
        self::assertStringContainsString(
            'Made from the thank-you messages in your ' . self::SITE . 'join.php, your ' . self::SITE . 'update.php, your '
            . self::SITE . 'lostpass.php and your ' . self::SITE . 'delete.php.',
            $page,
        );
        self::assertStringContainsString("After joining: \u{201C}Thanks for joining {listing_title}!\u{201D}", $page);
        self::assertStringContainsString("After an update that waits for your approval: \u{201C}Your update has been submitted and is awaiting admin review. Changes will appear once approved. Held for a look.\u{201D}", $page);
        self::assertStringContainsString("After a member removes themselves: \u{201C}Bye from {listing_title}!\u{201D}", $page);
        self::assertStringContainsString('Fanatically emailed a new password, and Luster emails a link to choose one', $page);
        self::assertSame(3, substr_count($page, 'Its thank-you message is part of the Success Message that comes with ' . self::SITE . 'join.php.'), 'update, lostpass and delete');
        // The form page says what it took out; the message's own row says only what it brings.
        $raw = $this->previewPage($controller);
        self::assertStringContainsString('Takes out your thank-you message for after someone joins', self::destinationRow($raw, 'Global Templates: Join Form'));
        self::assertStringNotContainsString('Takes out', self::destinationRow($raw, 'Global Templates: Success Message'));
        self::assertStringContainsString('Made from the thank-you messages', self::destinationRow($raw, 'Global Templates: Success Message'));

        $this->post($controller, $this->formForDestinations($controller, [self::GLOBAL_DEST]));

        self::assertSame('Imported 1 template: Global Templates: Success Message.', $_SESSION['lstr_flash_success'] ?? $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame(
            "{if_joined_pending}\n<p>Thanks for joining {listing_title}!</p>\n{/if_joined_pending}\n"
            . "{if_updated_pending}\n" . SuccessRenderer::defaultTemplate('updated-pending') . "\n<p>Held for a look.</p>\n{/if_updated_pending}\n"
            . "{if_removed}\n<p>Bye from {listing_title}!</p>\n{/if_removed}\n"
            . "{if_reset_sent}\n<p>Check your inbox.</p>\n{/if_reset_sent}",
            $this->setting('listing_default_success_template'),
        );
        self::assertFalse($this->setting('listing_default_join_form_template'), 'The Join Form wasn\'t ticked');
        self::assertSame(
            [['fanlisting_id' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'template_key' => 'listing_default_success_template', 'value' => null]],
            $this->pdo->query('SELECT fanlisting_id, template_key, value FROM lstr_template_revisions')->fetchAll(),
            'History can undo it',
        );
    }

    #[RunInSeparateProcess]
    public function testFanaticallysOwnWordsBringNoSuccessMessage(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, self::DEFAULTS + [
            // Changed pages, but each thank-you block is still Fanatically's own.
            self::SITE . 'join.php'   => str_replace('fan-join-page', 'my-join', self::DEFAULTS['fanatically/admin/default-templates/display/join.php']),
            self::SITE . 'update.php' => '<section>{form}</section>',
        ]);

        $page = $this->previewPage($controller);
        self::assertStringNotContainsString('Success Message</strong>', $page);
        self::assertStringNotContainsString(self::GLOBAL_DEST, $page);
    }

    // -----------------------------------------------------------------------
    // A folder's message: its own pages, else the site-wide ones
    // -----------------------------------------------------------------------

    /**
     * The plan's worked example: Fanatically showed Moon the site-wide join message
     * and Moon's own held-update message. Moon's message carries both, since a
     * listing's own Success Message replaces the Global one whole.
     */
    #[RunInSeparateProcess]
    public function testAFolderMessageTakesEachPageFromTheFolderElseTheSite(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, self::DEFAULTS + [
            self::SITE . 'join.php'     => self::page('j', '<p>Thanks for joining {title}!</p>'),
            'moon/templates/update.php' => '<div>{form}{if_pending}<p>Moon holds it.</p>{/if_pending}</div>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('<strong>Moon: Success Message</strong>', $page);
        self::assertStringContainsString('name="pick[listing:' . $moon . ':success_template]" value="' . $this->rowOf('moon/templates/update.php') . '"', $page);
        self::assertStringContainsString('Made from the thank-you messages in your ' . self::SITE . 'join.php (the site-wide one) and your moon/templates/update.php.', $page);
        self::assertStringContainsString('Not ticking this means Moon uses the site-wide Success Message, if you import that.', $page);

        $this->post($controller, $this->formForDestinations($controller, [self::GLOBAL_DEST, 'listing:' . $moon . ':success_template']));

        $join = "{if_joined_pending}\n<p>Thanks for joining {listing_title}!</p>\n{/if_joined_pending}";
        self::assertSame($join, $this->setting('listing_default_success_template'));
        self::assertSame(
            $join . "\n{if_updated_pending}\n" . SuccessRenderer::defaultTemplate('updated-pending') . "\n<p>Moon holds it.</p>\n{/if_updated_pending}",
            $this->listingTemplate($moon, 'success_template'),
        );
    }

    #[RunInSeparateProcess]
    public function testTheCarrierIsThePlacesFirstReadableFile(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'moon/templates/join.php'     => "<p>\x01</p>",
            'moon/templates/delete.php'   => self::page('d', '<p>Bye!</p>'),
            'moon/templates/lostpass.php' => self::page('l', '<p>Look in your inbox.</p>'),
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $rows = array_column($this->meta()['rows'], null, 'source_path');
        self::assertArrayHasKey('success', $rows['moon/templates/lostpass.php'], 'join.php can\'t be read, and there\'s no update.php');
        self::assertArrayNotHasKey('success', $rows['moon/templates/delete.php']);
        self::assertSame('Its thank-you message is part of the Success Message that comes with moon/templates/lostpass.php.', $rows['moon/templates/delete.php']['success_note']);
        // The unreadable join.php is part of Moon's message, so none of it comes over.
        self::assertFalse($rows['moon/templates/lostpass.php']['success']['importable']);
        self::assertStringStartsWith('moon/templates/join.php couldn\'t be read', (string) $rows['moon/templates/lostpass.php']['success']['manual_only_reason']);
        $page = $this->previewPage($controller);
        self::assertStringNotContainsString(':success_template]', $page);
        self::assertStringContainsString(
            'Made from the thank-you messages in moon/templates/join.php, which Luster couldn\'t read, your moon/templates/lostpass.php and your moon/templates/delete.php.',
            html_entity_decode((string) strstr($page, 'Copy by hand'), ENT_QUOTES),
        );
    }

    // -----------------------------------------------------------------------
    // Pins: a Global Success Message keeps every listing looking the way it did
    // -----------------------------------------------------------------------

    /**
     * Moon's folder had Fanatically's own join words (so Luster's standard message),
     * Star's can't come over (so it keeps what it shows now), Sky has its own row,
     * and Plain has no pages at all (so it shows the Global one, as it showed the
     * site-wide one).
     */
    #[RunInSeparateProcess]
    public function testAGlobalSuccessMessagePinsTheListingsItWontReach(): void
    {
        $controller = $this->makeController();
        $ids        = [];
        foreach (['Moon', 'Star', 'Sky', 'Plain'] as $name) {
            $ids[$name] = $this->addListing($name, 'https://site.net/' . strtolower($name) . '/');
        }
        $this->pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('listing_default_success_template', '<p>old global</p>')");
        $this->upload($controller, self::DEFAULTS + [
            self::SITE . 'join.php'  => self::page('j', '<p>Site thanks</p>'),
            'moon/templates/join.php' => self::DEFAULTS['fanatically/admin/default-templates/display/join.php'],
            'star/templates/join.php' => self::page('j', '<p>{subject} thanks you</p>'),
            'sky/templates/join.php'  => self::page('j', '<p>Sky thanks</p>'),
        ]);
        $this->matchFolders($controller, ['moon' => $ids['Moon'], 'star' => $ids['Star'], 'sky' => $ids['Sky']]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString("Won't reach Moon: its folder's pages had only Fanatically's standard thank-you words, so Moon gets Luster's standard Success Message as its own.", $page);
        self::assertStringContainsString("Won't reach Star: its folder's thank-you messages can't come over, so Star keeps the Success Message it shows now. Copy them by hand if you want them.", $page);
        self::assertStringNotContainsString("Won't reach Sky: its folder's", $page, 'Sky has a row of its own');
        self::assertStringNotContainsString("Won't reach Plain", $page);
        self::assertStringNotContainsString("Success Message will be Luster's standard one saved as its own template", $page, 'The default message draws the same as nothing saved');
        self::assertStringContainsString('name="expect[listing:' . $ids['Moon'] . ':success_template]"', $page);

        $this->post($controller, $this->formForDestinations($controller, [self::GLOBAL_DEST]));

        self::assertSame(
            'Imported 1 template: Global Templates: Success Message. Kept Moon: Success Message, Star: Success Message looking the way they did, with a template of their own.',
            $_SESSION['lstr_flash_success'] ?? $_SESSION['lstr_flash_error'] ?? null,
        );
        self::assertSame("{if_joined_pending}\n<p>Site thanks</p>\n{/if_joined_pending}", $this->setting('listing_default_success_template'));
        self::assertSame(SuccessRenderer::defaultListingTemplate(), $this->listingTemplate($ids['Moon'], 'success_template'));
        self::assertSame('<p>old global</p>', $this->listingTemplate($ids['Star'], 'success_template'), 'Star keeps what it showed until now');
        self::assertFalse($this->listingTemplate($ids['Sky'], 'success_template'), 'Sky\'s row wasn\'t ticked');
        self::assertFalse($this->listingTemplate($ids['Plain'], 'success_template'));
    }

    #[RunInSeparateProcess]
    public function testAGlobalSuccessMessageWaitsForTheFolderMatches(): void
    {
        $controller = $this->makeController();
        $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, self::DEFAULTS + [
            self::SITE . 'join.php'     => self::page('j', '<p>Site thanks</p>'),
            'moon/templates/delete.php' => self::page('d', '<p>Moon says bye</p>'),
        ]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('Save the folder matches first: 1 of your fanlisting folders has its own Success Message, and its match tells Luster which listing to keep looking the way it did.', $page);
        self::assertStringNotContainsString('name="pick[' . self::GLOBAL_DEST . ']"', $page);
    }

    // -----------------------------------------------------------------------
    // "Same as site-wide", decided per template (revision 2, P2)
    // -----------------------------------------------------------------------

    /**
     * The site's join.php has form F1 and words M1. Alpha's has F1 and M2, Beta's
     * F2 and M1, Gamma's F1 and M1, Delta's F2 and M2. With both Global Templates
     * and every folder ticked, each listing only gets what differs from the site.
     */
    #[RunInSeparateProcess]
    public function testSameAsSiteWideIsDecidedForTheFormAndTheMessageApart(): void
    {
        $controller = $this->makeController();
        $folders    = ['alpha' => ['f1', 'M2'], 'beta' => ['f2', 'M1'], 'gamma' => ['f1', 'M1'], 'delta' => ['f2', 'M2']];
        $files      = self::DEFAULTS + [self::SITE . 'join.php' => self::page('f1', '<p>M1</p>')];
        $ids        = [];
        foreach ($folders as $folder => [$form, $words]) {
            $ids[$folder]                              = $this->addListing(ucfirst($folder), 'https://site.net/' . $folder . '/');
            $files[$folder . '/templates/join.php'] = self::page($form, '<p>' . $words . '</p>');
        }
        $this->upload($controller, $files);
        $this->matchFolders($controller, $ids);

        $page = $this->previewPage($controller);
        foreach (['Alpha: Join Form' => true, 'Alpha: Success Message' => false, 'Beta: Join Form' => false, 'Beta: Success Message' => true,
                  'Gamma: Join Form' => true, 'Gamma: Success Message' => true, 'Delta: Join Form' => false, 'Delta: Success Message' => false] as $label => $same) {
            self::assertSame($same, str_contains(self::destinationRow($page, $label), 'Comes out the same as the site-wide one.'), $label);
        }

        $rows = [$this->rowOf(self::SITE . 'join.php')];
        foreach (array_keys($folders) as $folder) {
            $rows[] = $this->rowOf($folder . '/templates/join.php');
        }
        $this->submit($controller, $rows);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, (string) ($_SESSION['lstr_flash_error'] ?? ''));

        $f2 = '<div class="f2">' . FanaticallyTemplateTranslator::formBlock('join_form_template') . '</div>';
        $m2 = "{if_joined_pending}\n<p>M2</p>\n{/if_joined_pending}";
        self::assertNull($this->listingTemplate($ids['alpha'], 'join_form_template'), 'Alpha\'s form is the site\'s (its row holds only its message)');
        self::assertSame($m2, $this->listingTemplate($ids['alpha'], 'success_template'), 'Alpha\'s words are its own');
        self::assertSame($f2, $this->listingTemplate($ids['beta'], 'join_form_template'));
        self::assertNull($this->listingTemplate($ids['beta'], 'success_template'), 'Beta\'s words are the site\'s');
        self::assertFalse($this->listingTemplate($ids['gamma'], 'join_form_template'), 'Gamma adds nothing, so it has no row');
        self::assertSame($f2, $this->listingTemplate($ids['delta'], 'join_form_template'));
        self::assertSame($m2, $this->listingTemplate($ids['delta'], 'success_template'));
    }

    // -----------------------------------------------------------------------
    // The message stands apart from its file's form page (revision 2, C1)
    // -----------------------------------------------------------------------

    #[RunInSeparateProcess]
    public function testAFormPageThatCantComeOverStillBringsItsMessage(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, [
            'moon/templates/join.php' => '<form>{if_success}<p>Moon thanks</p>{/if_success}{if_form}{form}{/if_form}</form>',
        ]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $page = $this->previewPage($controller);
        self::assertStringNotContainsString('name="pick[listing:' . $moon . ':join_form_template]"', $page, 'Its own <form> stops the form page');
        self::assertStringContainsString('name="pick[listing:' . $moon . ':success_template]"', $page);

        $this->post($controller, $this->formForDestinations($controller, ['listing:' . $moon . ':success_template']));
        self::assertSame("{if_joined_pending}\n<p>Moon thanks</p>\n{/if_joined_pending}", $this->listingTemplate($moon, 'success_template'));
        self::assertNull($this->listingTemplate($moon, 'join_form_template'));
    }

    #[RunInSeparateProcess]
    public function testAMessageThatCantComeOverLeavesTheFormPageAndIsListedToCopy(): void
    {
        $controller = $this->makeController();
        $moon       = $this->addListing('Moon', 'https://site.net/moon/');
        $file       = self::page('j', '<p>{subject} thanks you</p>');
        $this->upload($controller, ['moon/templates/join.php' => $file]);
        $this->matchFolders($controller, ['moon' => $moon]);

        $page = html_entity_decode($this->previewPage($controller), ENT_QUOTES);
        self::assertStringContainsString('name="pick[listing:' . $moon . ':join_form_template]"', $page);
        self::assertStringNotContainsString(':success_template]', $page);
        $copy = (string) strstr($page, 'Copy by hand');
        self::assertStringContainsString('Its place\'s Success Message (the thank-you messages after a form is sent).', $copy);
        self::assertStringContainsString('Your message for after joining in moon/templates/join.php uses {subject}, which Luster\'s Success Message doesn\'t fill.', $copy);
        self::assertStringContainsString('download?upload=' . $_SESSION['lstr_tpl_rescue_handle'] . '&id=' . $this->rowOf('moon/templates/join.php') . '&dest=success_template', $copy);

        self::assertSame($file, $this->download($controller, $this->rowOf('moon/templates/join.php'), 'success_template'), 'The file as the owner wrote it, words and all');
    }

    #[RunInSeparateProcess]
    public function testAnUnmatchedFolderWithOnlyAMessageIsListedAsUnmatched(): void
    {
        $controller = $this->makeController();
        $this->addListing('Moon', 'https://site.net/moon/');
        $this->upload($controller, ['moon/templates/delete.php' => self::page('d', '<p>Bye!</p>')]);
        $this->matchFolders($controller, ['moon' => 0]);

        $page = $this->previewPage($controller);
        self::assertStringContainsString('Not matched to a listing', $page);
        // The message is the part that's waiting, so that's what its download gives.
        self::assertStringContainsString('download?upload=' . $_SESSION['lstr_tpl_rescue_handle'] . '&amp;id=' . $this->rowOf('moon/templates/delete.php') . '&amp;dest=success_template"', (string) strstr($page, 'Not matched to a listing'));
    }

    // -----------------------------------------------------------------------
    // Downloads, and a preview that changed since it was shown
    // -----------------------------------------------------------------------

    #[RunInSeparateProcess]
    public function testAMessageThatImportsDownloadsAsItWouldBeSaved(): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            self::SITE . 'join.php'   => self::page('j', '<p>Thanks, {title}!</p>'),
            self::SITE . 'delete.php' => self::page('d', '<p>Bye!</p>'),
        ]);

        // Made from both files, as the preview showed it.
        self::assertSame(
            "{if_joined_pending}\n<p>Thanks, {listing_title}!</p>\n{/if_joined_pending}\n{if_removed}\n<p>Bye!</p>\n{/if_removed}",
            $this->download($controller, $this->rowOf(self::SITE . 'join.php'), 'success_template'),
        );
        self::assertSame('<div class="j">' . FanaticallyTemplateTranslator::formBlock('join_form_template') . '</div>', $this->download($controller, $this->rowOf(self::SITE . 'join.php'), ''), 'The file\'s own download is still its form page');
    }

    /** @return array<string, array{string, string}> */
    public static function damage(): array
    {
        return [
            'another of its files changed' => [self::SITE . 'update.php', 'content'],
            'another of its files gone'    => [self::SITE . 'update.php', 'kind'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('damage')]
    public function testAFileTheMessageIsMadeOfChangedSinceThePreviewImportsNothing(string $damaged, string $how): void
    {
        $controller = $this->makeController();
        $this->upload($controller, [
            self::SITE . 'join.php'   => self::page('j', '<p>Thanks!</p>'),
            self::SITE . 'update.php' => '<div>{if_success}<p>Saved!</p>{/if_success}{form}</div>',
        ]);
        $form = $this->formForDestinations($controller, [self::GLOBAL_DEST]);

        $path  = $this->base . '/storage/cache/tpl_rescue_' . $_SESSION['lstr_tpl_rescue_handle'] . '.entries';
        $lines = (array) file($path);
        foreach ($lines as $i => $line) {
            $entry = json_decode((string) $line, true);
            if (($entry['path'] ?? '') === $damaged) {
                $how === 'kind' ? $entry['kind'] = 'members.php' : $entry['content'] = '<div>{if_success}<p>Changed!</p>{/if_success}{form}</div>';
                $lines[$i] = json_encode($entry) . "\n";
            }
        }
        file_put_contents($path, implode('', $lines));

        $this->post($controller, $form);

        $this->assertNothingSaved();
        self::assertSame('Nothing was imported, because the saved preview is incomplete or damaged. Upload the ZIP again.', $_SESSION['lstr_flash_error'] ?? null);
    }

    // -----------------------------------------------------------------------
    // Memory: every folder's message can be made from the same site-wide files
    // -----------------------------------------------------------------------

    /**
     * The ZIP that found it: three site-wide pages with a message, under a 900-character
     * folder path, and 4,997 fanlisting folders each with an update.php. Every
     * folder's message is made from the site's three pages too, so a preview that
     * named them by path in every folder's row (or built the whole preview before
     * checking its size) ran out of memory here.
     */
    #[RunInSeparateProcess]
    public function testManyFoldersMadeFromLongSiteWidePathsPreviewInAModestMemoryLimit(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $zipPath = $this->manyFolders(4997, '<div>{form}{if_pending}<p>Held for a look.</p>{/if_pending}</div>', [
            'join.php'     => self::page('j', '<p>Thanks for joining {title}!</p>'),
            'lostpass.php' => self::page('l', '<p>Look in your inbox.</p>'),
            'delete.php'   => self::page('d', '<p>Bye!</p>'),
        ]);

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl(), (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $page = $this->previewPage($controller);
        self::assertLessThan(self::PREVIEW_MEMORY_CEILING, memory_get_peak_usage() - $before);

        // Every folder's row carries its message, naming the site's pages by reference.
        $rows = $this->meta()['rows'];
        $last = $rows[array_key_last($rows)];
        self::assertSame('fl4996/templates/update.php', $last['source_path']);
        self::assertTrue($last['success']['importable']);
        self::assertSame(['delete.php', 'join.php', 'lostpass.php', 'update.php'], self::sorted(array_column($last['success']['components'], 'part')));
        self::assertStringNotContainsString(str_repeat('a', 50), json_encode($last, JSON_THROW_ON_ERROR), 'no site-wide path in a folder\'s row');
        self::assertStringContainsString('Made from the thank-you messages in your ', html_entity_decode($page, ENT_QUOTES), 'the page still names them');
    }

    /**
     * A preview too big to save is refused while it's being written, inside the same
     * modest memory limit, and leaves nothing behind. Here 4,997 folders with
     * 700-character names each hold a join.php with three long thank-you blocks
     * (each row keeps the words it took out, and its message's): about 18 MB of
     * preview, which the reader's own limits let through.
     */
    #[RunInSeparateProcess]
    public function testAPreviewTooBigToSaveIsRefusedAsItsWrittenWithinMemory(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $zipPath = $this->base . '/too-big.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        for ($i = 0; $i < 4997; $i++) {
            $folder = substr(str_repeat('folder-name-', 80), 0, 700 - strlen((string) $i)) . $i;
            $page   = '<div>';
            for ($b = 0; $b < 3; $b++) {
                $page .= '{if_success}<p>' . trim(str_repeat("Thank you so much for joining {$b}, it means a lot to the whole fanlisting. ", 5)) . '</p>{/if_success}';
            }
            $zip->addFromString("{$folder}/templates/join.php", $page . '{if_form}{form}{/if_form}</div>');
        }
        $zip->close();

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        // Written a row at a time, this peaks near 27 MB (the reader's own copy of
        // the files included); holding every row and encoding them at once, about
        // 60 MB. The bound sits between, so the size is checked as it's written.
        self::assertLessThan(45 * 1024 * 1024, memory_get_peak_usage() - $before);

        self::assertStringEndsWith('/admin/import/fanatically/templates', (string) $response->getRedirectUrl());
        self::assertStringStartsWith('Luster can\'t use this ZIP. There\'s too much in it to preview at once', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertArrayNotHasKey('lstr_tpl_rescue_handle', $_SESSION);
        self::assertSame([], glob($this->base . '/storage/cache/tpl_rescue_*') ?: [], 'nothing left behind');
    }

    /**
     * Each of 4,997 folders' messages can't come over, because the site-wide join
     * message uses {subject}, so each is listed to copy by hand with its reason. The
     * reason names the site-wide join.php, under a 900-character path full of
     * ampersands (each four characters longer once escaped for the page): the words
     * name it shortened, as the page shows paths, so drawing the preview stays
     * within the same modest memory limit as the upload.
     */
    #[RunInSeparateProcess]
    public function testReasonsRepeatedForEveryFolderStayShortOnThePage(): void
    {
        $controller = $this->makeController();
        ini_set('memory_limit', '128M');
        $zipPath = $this->manyFolders(4997, '<div>{form}{if_pending}<p>Held for a look.</p>{/if_pending}</div>', [
            'join.php' => self::page('j', '<p>Thanks for joining {subject}!</p>'),
        ], 'a&');

        $before   = memory_get_usage();
        $response = $this->uploadZip($controller, $zipPath);
        self::assertStringEndsWith('/admin/import/fanatically/templates/preview', (string) $response->getRedirectUrl(), (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $page = $this->previewPage($controller);
        self::assertLessThan(self::PREVIEW_MEMORY_CEILING, memory_get_peak_usage() - $before);

        $copy = html_entity_decode((string) strstr($page, 'Copy by hand'), ENT_QUOTES);
        self::assertSame(4998, substr_count($copy, 'uses {subject}, which Luster\'s Success Message doesn\'t fill.'), 'the site\'s message and each folder\'s');
        self::assertStringNotContainsString(str_repeat('a&', 40), $copy, 'no full 900-character path in the words');
        self::assertStringContainsString('...', $copy);
    }

    /**
     * A ZIP of $count fanlisting folders, each holding $folderPage as its update.php,
     * and these site-wide pages under a 900-character folder path made of $fill.
     * Written straight to disk.
     *
     * @param array<string, string> $sitePages file name => text
     */
    private function manyFolders(int $count, string $folderPage, array $sitePages, string $fill = 'a'): string
    {
        $prefix  = implode('/', array_fill(0, 15, substr(str_repeat($fill, 59), 0, 59))) . '/';
        $zipPath = $this->base . '/many-folders.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($sitePages as $name => $text) {
            $zip->addFromString($prefix . 'fanatically/templates/display/' . $name, $text);
        }
        for ($i = 0; $i < $count; $i++) {
            $zip->addFromString("fl{$i}/templates/update.php", $folderPage);
        }
        $zip->close();

        return $zipPath;
    }

    /**
     * @param list<string> $list
     * @return list<string>
     */
    private static function sorted(array $list): array
    {
        sort($list);

        return $list;
    }

    // -----------------------------------------------------------------------
    // Fanatically's real download (fanatically.zip)
    // -----------------------------------------------------------------------

    /**
     * Fanatically's own four pages with a line of the owner's inside each thank-you
     * block (and update.php given the blocks it ships without) come over as one
     * Global Success Message, each line in its own part.
     */
    #[RunInSeparateProcess]
    public function testFanaticallysDownloadWithTheOwnersWordsComesOverAsOneMessage(): void
    {
        $source = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($source) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $controller = $this->makeController();
        $copy       = $this->base . '/fanatically-copy.zip';
        self::assertTrue(copy($source, $copy));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($copy));
        foreach ([
            'join.php'     => ['{/if_success}', '<p>mine-joined</p>{/if_success}'],
            'update.php'   => ['{form}', '{if_success}<p>mine-updated</p>{/if_success}{form}{if_pending}<p>mine-held</p>{/if_pending}'],
            'lostpass.php' => ['{/if_success}', '<p>mine-sent</p>{/if_success}'],
            'delete.php'   => ['{/if_success}', '<p>mine-removed</p>{/if_success}'],
        ] as $name => [$find, $replace]) {
            $text = $zip->getFromName('templates/display/' . $name);
            self::assertIsString($text, $name);
            // The last copy: the comment at the top names these tags too.
            $at = strrpos($text, $find);
            self::assertIsInt($at, $name);
            $zip->addFromString('templates/display/' . $name, substr_replace($text, $replace, $at, strlen($find)));
        }
        self::assertTrue($zip->close());
        $this->uploadZip($controller, $copy);

        $this->post($controller, $this->formForDestinations($controller, [self::GLOBAL_DEST]));
        self::assertSame('Imported 1 template: Global Templates: Success Message.', $_SESSION['lstr_flash_success'] ?? $_SESSION['lstr_flash_error'] ?? null);

        $saved = (string) $this->setting('listing_default_success_template');
        preg_match_all('/^\{if_(\w+)\}\n(.*?)\n\{\/if_\1\}$/ms', $saved, $parts, PREG_SET_ORDER);
        $byMoment = array_column($parts, 2, 1);
        self::assertSame(['joined_pending', 'updated', 'updated_pending', 'removed', 'reset_sent'], array_keys($byMoment));
        foreach (['joined_pending' => 'mine-joined', 'updated' => 'mine-updated', 'updated_pending' => 'mine-held', 'removed' => 'mine-removed', 'reset_sent' => 'mine-sent'] as $moment => $line) {
            self::assertStringContainsString('<p>' . $line . '</p>', $byMoment[$moment], $moment);
        }
        // Fanatically's words came with the owner's line, as they showed together.
        self::assertStringContainsString('Thank you for joining <strong>{listing_title}</strong>!', $byMoment['joined_pending']);
        self::assertStringContainsString(SuccessRenderer::defaultTemplate('updated'), $byMoment['updated']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** What the download step sends for a row (and ?dest=). */
    private function download(\Luster\Controllers\Admin\ImportController $controller, int $row, string $dest): string
    {
        $query = ['id' => (string) $row] + ($dest === '' ? [] : ['dest' => $dest]);
        ob_start();
        $controller->templateDownload($this->downloadRequest($query), []);
        $text = (string) ob_get_clean();
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, (string) ($_SESSION['lstr_flash_error'] ?? ''));

        return $text;
    }

    /** The import table's row for one destination, by its label. */
    private static function destinationRow(string $page, string $label): string
    {
        $at = strpos($page, '<strong>' . htmlspecialchars($label, ENT_QUOTES) . '</strong>');
        self::assertNotFalse($at, $label);
        $start = (int) strrpos(substr($page, 0, $at), '<tr>');
        $end   = strpos($page, '</tr>', $at);
        self::assertNotFalse($end);

        return substr($page, $start, $end - $start);
    }
}
