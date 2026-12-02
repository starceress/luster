<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use Luster\Models\Listing;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ListingSuccessMessage;
use Luster\Support\SuccessRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The thank-you messages in Fanatically's Join, Update, Lost Password and Delete
 * pages, brought over as Luster's Success Message (SM-2a):
 * FanaticallyTemplateTranslator::successPieces() and composeSuccess().
 *
 * Each moment is what Fanatically really showed once the page was sent, so the
 * nesting cases are also compared with Fanatically's own fanatically_parse_template(),
 * read from fanatically.zip in the checkout when it's there. The fixed expectations
 * always run.
 */
final class FanaticallySuccessMessageTest extends TestCase
{
    /**
     * How Fanatically drew each page once sent (show-fanatically-*.php), written out
     * here on their own so the test doesn't take the translator's word for it.
     */
    private const FANATICALLY_CONDITIONS = [
        'joined-pending'  => ['success' => true, 'form' => false],
        'updated'         => ['success' => true, 'pending' => false, 'form' => true],
        'updated-pending' => ['success' => false, 'pending' => true, 'form' => true],
        'reset-sent'      => ['success' => true, 'form' => false],
        'removed'         => ['success' => true, 'form' => false],
    ];

    private const TYPE_OF = [
        'joined-pending'  => 'join_form',
        'updated'         => 'update_form',
        'updated-pending' => 'update_form',
        'reset-sent'      => 'reset_form',
        'removed'         => 'delete_form',
    ];

    /** Fanatically's join.php as it ships (admin/default-templates/display/join.php, without its comment). */
    private const SHIPPED_JOIN = "<div class=\"fan-join-page\">\n\n  {if_success}\n  <div class=\"fan-success\">\n    <p>Thank you for joining <strong>{title}</strong>!</p>\n  </div>\n  {/if_success}\n\n  {if_form}\n  {form}\n  {/if_form}\n\n</div>\n";

    private FanaticallyTemplateTranslator $t;

    protected function setUp(): void
    {
        $this->t = new FanaticallyTemplateTranslator();
    }

    // -----------------------------------------------------------------------
    // One page's moments
    // -----------------------------------------------------------------------

    /** @return array<string, array{string, string, string, string}> */
    public static function pages(): array
    {
        $updated = SuccessRenderer::defaultTemplate('updated');
        $held    = SuccessRenderer::defaultTemplate('updated-pending');

        return [
            'join'     => ['join_form', "<h2>Join {title}</h2>\n{if_success}\n  <p>Thanks for joining {title}! See {listing_url}</p>\n{/if_success}\n{if_form}{form}{/if_form}",
                           'joined-pending', '<p>Thanks for joining {listing_title}! See {listing_url}</p>'],
            'update'   => ['update_form', "{if_success}<p>Saved, thanks!</p>{/if_success}\n{form}",
                           'updated', "<p>Saved, thanks!</p>\n" . $updated],
            'held'     => ['update_form', "{form}\n{if_pending}<p>Waiting on me, {title}.</p>{/if_pending}",
                           'updated-pending', $held . "\n<p>Waiting on me, {listing_title}.</p>"],
            'lostpass' => ['reset_form', "{if_success}<p>Check your inbox for {title}.</p>{/if_success}{if_form}{form}{/if_form}",
                           'reset-sent', '<p>Check your inbox for {listing_title}.</p>'],
            'delete'   => ['delete_form', "{if_success}<p>Bye from {title}!</p>{/if_success}{if_form}{form}{/if_form}",
                           'removed', '<p>Bye from {listing_title}!</p>'],
        ];
    }

    #[DataProvider('pages')]
    public function testEachPageGivesItsMomentWithLustersTokens(string $type, string $page, string $action, string $expected): void
    {
        $pieces = $this->t->successPieces($type, $page, 'moon/page.php');

        self::assertNull($pieces['reason']);
        self::assertSame([$action => $expected], $pieces['moments']);
    }

    public function testSeveralBlocksComeInPageOrderAndThePageAroundThemStaysOut(): void
    {
        $pieces = $this->t->successPieces('join_form', "<h2>Mine</h2>{if_success}<p>One</p>{/if_success}<hr>{if_success}<p>Two</p>{/if_success}{form}", 'join.php');

        self::assertSame(['joined-pending' => "<p>One</p>\n<p>Two</p>"], $pieces['moments']);
    }

    public function testAnUpdateWithNoBlocksHasNothingToBring(): void
    {
        $pieces = $this->t->successPieces('update_form', "<div class=\"fan-update-page\">\n  {form}\n</div>", 'update.php');

        self::assertSame([], $pieces['moments']);
        self::assertSame([], $pieces['notes'], 'no words of the owner\'s, so no sentence either');
    }

    // -----------------------------------------------------------------------
    // Update's sentence (Star's S1): where Fanatically drew {form}
    // -----------------------------------------------------------------------

    /** @return array<string, array{string, string, bool}> */
    public static function updateSentences(): array
    {
        $s = SuccessRenderer::defaultTemplate('updated');

        return [
            '{form} between the blocks'        => ["{if_success}<p>Before</p>{/if_success}{form}{if_success}<p>After</p>{/if_success}", "<p>Before</p>\n{$s}\n<p>After</p>", true],
            '{form} inside the block'          => ['{if_success}<div class="box">{form}</div>{/if_success}', '<div class="box">' . $s . '</div>', true],
            'a wrapper split around {form}'    => ['{if_success}<div class="thanks">{/if_success}{form}{if_success}</div>{/if_success}', "<div class=\"thanks\">\n{$s}\n</div>", true],
            '{form} in the other block'        => ['{if_success}<p>Yay</p>{/if_success}{if_pending}{form}{/if_pending}', '<p>Yay</p>', false],
            'no {form}'                        => ['{if_success}<p>Yay</p>{/if_success}', '<p>Yay</p>', false],
        ];
    }

    #[DataProvider('updateSentences')]
    public function testUpdatesSentenceGoesWhereFanaticallyDrewItsOwn(string $page, string $expected, bool $sentence): void
    {
        $pieces = $this->t->successPieces('update_form', $page, 'update.php');

        self::assertNull($pieces['reason']);
        self::assertSame($expected, $pieces['moments']['updated'] ?? null);
        self::assertArrayNotHasKey('updated-pending', $pieces['moments'], 'only {form} in the pending block: nothing of the owner\'s');
        self::assertSame(
            $sentence ? ['Your message for after an update that saves right away in update.php keeps Luster\'s own sentence with it, where Fanatically showed its own.'] : [],
            $pieces['notes'],
        );
        $this->assertSameAsFanatically($page, 'updated', $pieces['moments']['updated'] ?? null);
    }

    public function testFormDrawsNothingAfterJoiningSoCopiesComeOver(): void
    {
        $page   = '{if_success}{form}<p>Hi {title}</p>{form}{form}{/if_success}';
        $pieces = $this->t->successPieces('join_form', $page, 'join.php');

        self::assertSame(['joined-pending' => '<p>Hi {listing_title}</p>'], $pieces['moments']);
        $this->assertSameAsFanatically($page, 'joined-pending', $pieces['moments']['joined-pending']);
    }

    /** @return array<string, array{string, string}> */
    public static function updateFormTwice(): array
    {
        return [
            'one in the block, one outside' => ['{if_success}<p>Hi</p>{form}{/if_success}{form}', 'more than once'],
            'one outside, one in {if_form}' => ['{if_success}<p>Hi</p>{/if_success}{form}{if_form}{form}{/if_form}', 'more than once'],
            'inside an attribute'           => ['{if_success}<a title="{form}">Hi</a>{/if_success}', 'inside an HTML tag'],
        ];
    }

    #[DataProvider('updateFormTwice')]
    public function testAnUpdateMomentLusterCantPutItsSentenceInIsRefused(string $page, string $why): void
    {
        $pieces = $this->t->successPieces('update_form', $page, 'moon/update.php');

        self::assertSame([], $pieces['moments']);
        self::assertStringStartsWith('Your message for after an update that saves right away in moon/update.php', (string) $pieces['reason']);
        self::assertStringContainsString($why, (string) $pieces['reason']);
    }

    // -----------------------------------------------------------------------
    // Nesting: what Fanatically really showed (revision 2)
    // -----------------------------------------------------------------------

    /** @return array<string, array{string, string, ?string}> */
    public static function nesting(): array
    {
        $updated = SuccessRenderer::defaultTemplate('updated');

        return [
            'join: success inside {if_form}'            => ['joined-pending', '{if_form}{if_success}<p>Hidden</p>{/if_success}{form}{/if_form}', null],
            'lostpass: success inside {if_form}'        => ['reset-sent', '{if_form}{if_success}<p>Hidden</p>{/if_success}{form}{/if_form}', null],
            'delete: success inside {if_form}'          => ['removed', '{if_form}{if_success}<p>Hidden</p>{/if_success}{form}{/if_form}', null],
            'update: success inside {if_form} (on)'     => ['updated', '{if_form}{if_success}<p>Shown</p>{/if_success}{/if_form}{form}', "<p>Shown</p>\n" . $updated],
            'update: success inside pending, saved'     => ['updated', '{if_pending}{if_success}<p>x</p>{/if_success}{/if_pending}{form}', null],
            'update: success inside pending, held'      => ['updated-pending', '{if_pending}{if_success}<p>x</p>{/if_success}{/if_pending}{form}', null],
            'update: pending inside success, saved'     => ['updated', '{if_success}{if_pending}<p>x</p>{/if_pending}{/if_success}{form}', null],
            'update: pending inside success, held'      => ['updated-pending', '{if_success}{if_pending}<p>x</p>{/if_pending}{/if_success}{form}', null],
            'join: {if_form} inside success goes'       => ['joined-pending', '{if_success}<p>a</p>{if_form}<p>b</p>{/if_form}{/if_success}{form}', '<p>a</p>'],
            'update: {if_form} inside success stays'    => ['updated', '{if_success}<p>a</p>{if_form}<p>b</p>{/if_form}{/if_success}{form}', "<p>a</p><p>b</p>\n" . $updated],
            'update: a held message after the saved one' => ['updated-pending', '{if_success}<p>saved</p>{/if_success}{form}{if_pending}<p>held</p>{/if_pending}',
                                                             SuccessRenderer::defaultTemplate('updated-pending') . "\n<p>held</p>"],
        ];
    }

    #[DataProvider('nesting')]
    public function testEachMomentIsWhatFanaticallyShowed(string $action, string $page, ?string $expected): void
    {
        $pieces = $this->t->successPieces(self::TYPE_OF[$action], $page, 'page.php');

        self::assertNull($pieces['reason']);
        self::assertSame($expected, $pieces['moments'][$action] ?? null);
        $this->assertSameAsFanatically($page, $action, $expected);
    }

    /** @return array<string, array{string}> */
    public static function crossed(): array
    {
        return [
            // The {if_form} removed takes the end of the success block with it.
            'one block cut short'  => ['{if_success}a{if_form}b{/if_success}c{/if_form}{form}'],
            // Its start goes, twice: two ends with no start between them.
            'two ends in a row'    => ['{if_form}x{if_success}a{/if_form}b{/if_success}{if_form}y{if_success}c{/if_form}d{/if_success}{form}'],
            // An end goes, then a whole block follows: two starts in a row.
            'two starts in a row'  => ['{if_success}a{if_form}b{/if_success}c{/if_form}{if_success}d{/if_success}{form}'],
        ];
    }

    #[DataProvider('crossed')]
    public function testConditionsThatDontNestInOrderAreRefused(string $page): void
    {
        $pieces = $this->t->successPieces('join_form', $page, 'moon/join.php');

        self::assertSame([], $pieces['moments']);
        self::assertSame(
            'Your message for after joining in moon/join.php sits in conditions that don\'t open and close in order, so Luster can\'t tell when Fanatically showed it.',
            $pieces['reason'],
        );
    }

    public function testABlockTagInsideMarkupIsRefused(): void
    {
        $pieces = $this->t->successPieces('join_form', '<div class="{if_success}done{/if_success}">{form}</div>', 'join.php');

        self::assertSame('join.php has {if_success} inside an HTML tag (or a script or style), so Luster can\'t pick its thank-you message out.', $pieces['reason']);
    }

    public function testABlockInsideACommentIsntPartOfIt(): void
    {
        $pieces = $this->t->successPieces('join_form', '<!-- {if_success}<p>old</p>{/if_success} -->{if_success}<p>new</p>{/if_success}{form}', 'join.php');

        self::assertSame(['joined-pending' => '<p>new</p>'], $pieces['moments']);
    }

    public function testAFileWithANulCantComeOver(): void
    {
        $pieces = $this->t->successPieces('join_form', "{if_success}<p>a\0b</p>{/if_success}{form}", 'join.php');

        self::assertStringContainsString('(a NUL)', (string) $pieces['reason']);
    }

    /** @return array<string, array{string}> */
    public static function nothingToSee(): array
    {
        return [
            'an empty block'         => ['{if_success}{/if_success}{form}'],
            'spaces'                 => ["{if_success}\n   \n{/if_success}{form}"],
            'markup only'            => ['{if_success}<div class="fan-success"></div>{/if_success}{form}'],
            'a no-break space'       => ['{if_success}<p>&nbsp;</p>{/if_success}{form}'],
            'only {form}'            => ['{if_success}{form}{/if_success}'],
        ];
    }

    #[DataProvider('nothingToSee')]
    public function testAMessageThatShowsNothingHasNoPart(string $page): void
    {
        $pieces = $this->t->successPieces('join_form', $page, 'join.php');

        self::assertNull($pieces['reason']);
        self::assertSame([], $pieces['moments']);
    }

    // -----------------------------------------------------------------------
    // Fanatically's own words, and what can't come over
    // -----------------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function fanaticallyDefaults(): array
    {
        return [
            'join as shipped'        => ['join_form', self::SHIPPED_JOIN],
            'join re-indented'       => ['join_form', "{if_success}<div class=\"fan-success\">\n\t<p>Thank you for joining <strong>{title}</strong>!</p>\n</div>{/if_success}<section>{form}</section>"],
            'join with no spaces'    => ['join_form', '{if_success}<div class="fan-success"><p>Thank you for joining <strong>{title}</strong>!</p></div>{/if_success}{form}'],
            'lostpass'               => ['reset_form', "{if_success}\n  <div class=\"fan-success\">\n    <p>If that email address is registered with <strong>{title}</strong>, a new password has been sent to it.</p>\n  </div>\n{/if_success}{if_form}{form}{/if_form}"],
            'delete'                 => ['delete_form', "{if_success}\n  <div class=\"fan-success\">\n    <p>You have been removed from <strong>{title}</strong>. A confirmation email has been sent to your address.</p>\n  </div>\n{/if_success}{if_form}{form}{/if_form}"],
        ];
    }

    #[DataProvider('fanaticallyDefaults')]
    public function testFanaticallysOwnDefaultWordsKeepLustersSentence(string $type, string $page): void
    {
        $pieces = $this->t->successPieces($type, $page, 'moon/page.php');

        self::assertSame([], $pieces['moments']);
        self::assertCount(1, $pieces['notes']);
        self::assertStringEndsWith('in moon/page.php is Fanatically\'s default, so Luster keeps its own sentence there.', $pieces['notes'][0]);
    }

    public function testAChangedDefaultIsTheOwnersWords(): void
    {
        $pieces = $this->t->successPieces('join_form', str_replace('Thank you for joining', 'Welcome to', self::SHIPPED_JOIN), 'join.php');

        self::assertSame(['joined-pending' => "<div class=\"fan-success\">\n    <p>Welcome to <strong>{listing_title}</strong>!</p>\n  </div>"], $pieces['moments']);
        self::assertSame([], $pieces['notes']);
    }

    /** @return array<string, array{string, string, string, list<string>, bool}> */
    public static function refused(): array
    {
        return [
            'PHP'                       => ['join_form', '{if_success}<p><?php echo 1; ?></p>{/if_success}{form}', 'has PHP in it, which Luster doesn\'t run.', [], true],
            '{subject}'                 => ['join_form', '{if_success}<p>Thanks for joining {subject}</p>{/if_success}{form}', 'uses {subject}, which Luster\'s Success Message doesn\'t fill.', ['{subject}'], false],
            'a condition it never had'  => ['join_form', '{if_success}{if_member}<p>x</p>{/if_member}{/if_success}{form}', 'uses {/if_member}, {if_member}, which Luster\'s Success Message doesn\'t fill.', ['{/if_member}', '{if_member}'], false],
            '{listing_url} on Update'   => ['update_form', '{if_success}<p>{listing_url}</p>{/if_success}{form}', 'uses {listing_url}, which', ['{listing_url}'], false],
            '{listing_url} on lostpass' => ['reset_form', '{if_success}<p>{listing_url}</p>{/if_success}{form}', 'uses {listing_url}, which', ['{listing_url}'], false],
            'one of Luster\'s own'      => ['join_form', '{if_success}<p>{if_updated}x{/if_updated}</p>{/if_success}{form}', 'uses {/if_updated}, {if_updated}, which', ['{/if_updated}', '{if_updated}'], false],
        ];
    }

    /** @param list<string> $unmapped */
    #[DataProvider('refused')]
    public function testAMessageLusterCantShowAsItWasIsRefusedNamingTheMoment(string $type, string $page, string $why, array $unmapped, bool $php): void
    {
        $pieces = $this->t->successPieces($type, $page, 'moon/page.php');

        self::assertSame([], $pieces['moments']);
        self::assertStringStartsWith('Your message for after', (string) $pieces['reason']);
        self::assertStringContainsString(' in moon/page.php ' . $why, (string) $pieces['reason']);
        self::assertSame($unmapped, $pieces['unmapped']);
        self::assertSame($php, $pieces['php']);
    }

    public function testAMomentTooBigOnceTranslatedIsRefusedBeforeItsBuilt(): void
    {
        // 9,000 {title} are 63,000 bytes, and about 135,000 as {listing_title}.
        $pieces = $this->t->successPieces('join_form', '{if_success}' . str_repeat('{title}', 9000) . '{/if_success}{form}', 'join.php');

        self::assertSame([], $pieces['moments']);
        self::assertStringStartsWith('Translated, your message for after joining in join.php would be 135,000 bytes', (string) $pieces['reason']);
    }

    // -----------------------------------------------------------------------
    // One place's message
    // -----------------------------------------------------------------------

    public function testAPlacesMessageHasAPartForEachMomentInTheDefaultsOrder(): void
    {
        $r = $this->t->composeSuccess([
            ['type' => 'reset_form',  'name' => 'lostpass.php',     'state' => 'text', 'content' => '{if_success}<p>Look in your inbox.</p>{/if_success}{form}'],
            ['type' => 'delete_form', 'name' => 'moon/delete.php',  'state' => 'text', 'content' => '{if_success}<p>Bye!</p>{/if_success}{form}'],
            ['type' => 'update_form', 'name' => 'moon/update.php',  'state' => 'text', 'content' => '{form}{if_pending}<p>Held for me.</p>{/if_pending}'],
            ['type' => 'join_form',   'name' => 'join.php',         'state' => 'text', 'content' => '{if_success}<p>Thanks for joining {title}!</p>{/if_success}{form}'],
        ]);

        self::assertNotNull($r);
        self::assertTrue($r->importable);
        self::assertSame('success_template', $r->targetTemplateKey);
        self::assertNull($r->manualOnlyReason);
        self::assertSame(
            "{if_joined_pending}\n<p>Thanks for joining {listing_title}!</p>\n{/if_joined_pending}\n"
            . "{if_updated_pending}\n" . SuccessRenderer::defaultTemplate('updated-pending') . "\n<p>Held for me.</p>\n{/if_updated_pending}\n"
            . "{if_removed}\n<p>Bye!</p>\n{/if_removed}\n"
            . "{if_reset_sent}\n<p>Look in your inbox.</p>\n{/if_reset_sent}",
            $r->translatedContent,
        );
        self::assertSame([
            'Your message for after an update that waits for your approval in moon/update.php keeps Luster\'s own sentence with it, where Fanatically showed its own.',
            'Fanatically emailed a new password, and Luster emails a link to choose one, so check the words of your message for after asking for a new password link.',
        ], $r->notes);
        self::assertEveryTokenIsFilled($r->translatedContent);
    }

    public function testFanaticallysDefaultsAndUnchangedPagesBringNothing(): void
    {
        self::assertNull($this->t->composeSuccess([]));
        self::assertNull($this->t->composeSuccess([
            ['type' => 'join_form',   'name' => 'join.php',   'state' => 'default'],
            ['type' => 'update_form', 'name' => 'update.php', 'state' => 'text', 'content' => '<div>{form}</div>'],
            ['type' => 'reset_form',  'name' => 'lostpass.php', 'state' => 'text', 'content' => self::fanaticallyDefaults()['lostpass'][1]],
            ['type' => 'delete_form', 'name' => 'delete.php',   'state' => 'text', 'content' => self::fanaticallyDefaults()['delete'][1]],
        ]));
    }

    public function testADefaultPageGivesNoPartAndTheOthersStillCome(): void
    {
        $r = $this->t->composeSuccess([
            ['type' => 'join_form',   'name' => 'join.php',   'state' => 'default'],
            ['type' => 'update_form', 'name' => 'update.php', 'state' => 'text', 'content' => '{if_success}<p>Saved!</p>{/if_success}{form}'],
        ]);

        self::assertNotNull($r);
        self::assertStringStartsWith("{if_updated}\n<p>Saved!</p>", $r->translatedContent);
        self::assertStringNotContainsString('joined_pending', $r->translatedContent);
        self::assertSame(["Your message for after an update that saves right away in update.php keeps Luster's own sentence with it, where Fanatically showed its own."], $r->notes);
    }

    public function testAnUnreadablePageRefusesTheWholeMessage(): void
    {
        $r = $this->t->composeSuccess([
            ['type' => 'join_form',   'name' => 'join.php',        'state' => 'text', 'content' => '{if_success}<p>Thanks!</p>{/if_success}{form}'],
            ['type' => 'delete_form', 'name' => 'moon/delete.php', 'state' => 'unreadable'],
        ]);

        self::assertNotNull($r);
        self::assertFalse($r->importable);
        self::assertSame('', $r->translatedContent);
        self::assertSame(
            'moon/delete.php couldn\'t be read, so Luster can\'t tell what its thank-you message said. '
            . 'Luster brings a Success Message whole or not at all, so copy your thank-you messages by hand.',
            $r->manualOnlyReason,
        );
    }

    public function testOnePieceThatCantComeOverRefusesTheWholeMessage(): void
    {
        // Star's S3: the join part on its own would leave Luster's sentence where
        // Fanatically showed the owner's update words.
        $r = $this->t->composeSuccess([
            ['type' => 'join_form',   'name' => 'join.php',        'state' => 'text', 'content' => '{if_success}<p>Thanks!</p>{/if_success}{form}'],
            ['type' => 'update_form', 'name' => 'moon/update.php', 'state' => 'text', 'content' => '{if_success}<p>{subject} saved you</p>{/if_success}{form}'],
        ]);

        self::assertNotNull($r);
        self::assertFalse($r->importable);
        self::assertSame(['{subject}'], $r->unmappedTokens);
        self::assertStringStartsWith('Your message for after an update that saves right away in moon/update.php uses {subject}', (string) $r->manualOnlyReason);
        self::assertStringEndsWith('whole or not at all, so copy your thank-you messages by hand.', (string) $r->manualOnlyReason);
    }

    public function testPhpInAPieceIsSaidOnTheResult(): void
    {
        $r = $this->t->composeSuccess([['type' => 'join_form', 'name' => 'join.php', 'state' => 'text', 'content' => '{if_success}<?= 1 ?>{/if_success}{form}']]);

        self::assertNotNull($r);
        self::assertTrue($r->containsPhp);
        self::assertFalse($r->importable);
    }

    public function testMessagesTooBigTogetherAreRefused(): void
    {
        $words = '<p>' . str_repeat('a', 14000) . '</p>';
        $r     = $this->t->composeSuccess([
            ['type' => 'join_form',   'name' => 'join.php',     'state' => 'text', 'content' => "{if_success}{$words}{/if_success}{form}"],
            ['type' => 'update_form', 'name' => 'update.php',   'state' => 'text', 'content' => "{if_success}{$words}{/if_success}{form}{if_pending}{$words}{/if_pending}"],
            ['type' => 'reset_form',  'name' => 'lostpass.php', 'state' => 'text', 'content' => "{if_success}{$words}{/if_success}{form}"],
            ['type' => 'delete_form', 'name' => 'delete.php',   'state' => 'text', 'content' => "{if_success}{$words}{/if_success}{form}"],
        ]);

        self::assertNotNull($r);
        self::assertFalse($r->importable);
        self::assertStringStartsWith('Together, your thank-you messages would be ', (string) $r->manualOnlyReason);
    }

    public function testEachKindOfPageComesOnce(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->t->composeSuccess([
            ['type' => 'join_form', 'name' => 'join.php',      'state' => 'default'],
            ['type' => 'join_form', 'name' => 'moon/join.php', 'state' => 'default'],
        ]);
    }

    // -----------------------------------------------------------------------
    // What fans see
    // -----------------------------------------------------------------------

    /** @return array<string, array{bool}> */
    public static function savedWhere(): array
    {
        return ['as the listing\'s own' => [true], 'as the Global one' => [false]];
    }

    #[DataProvider('savedWhere')]
    public function testFansSeeTheOwnersWordsWithRealValuesAndLustersForTheRest(bool $own): void
    {
        $r = $this->t->composeSuccess([
            ['type' => 'join_form',   'name' => 'join.php',     'state' => 'text', 'content' => '{if_success}<p>Thanks for joining {title} at {listing_url}!</p>{/if_success}{form}'],
            ['type' => 'update_form', 'name' => 'update.php',   'state' => 'text', 'content' => '{if_success}<p>Saved for {title}.</p>{/if_success}{form}{if_pending}<p>Held for {title}.</p>{/if_pending}'],
            ['type' => 'reset_form',  'name' => 'lostpass.php', 'state' => 'text', 'content' => '{if_success}<p>Look in your inbox.</p>{/if_success}{form}'],
            ['type' => 'delete_form', 'name' => 'delete.php',   'state' => 'text', 'content' => '{if_success}<p>Bye from {title}!</p>{/if_success}{form}'],
        ]);
        self::assertNotNull($r);

        $seen = self::fansSee($own ? $r->translatedContent : null, $own ? null : $r->translatedContent);

        self::assertSame([
            'joined-pending'  => '<p>Thanks for joining Moon &amp; Stars at https://fans.test/moon/!</p>',
            'updated'         => "<p>Saved for Moon &amp; Stars.</p>\n" . SuccessRenderer::defaultTemplate('updated'),
            'updated-pending' => SuccessRenderer::defaultTemplate('updated-pending') . "\n<p>Held for Moon &amp; Stars.</p>",
            'removed'         => '<p>Bye from Moon &amp; Stars!</p>',
            'reset-sent'      => '<p>Look in your inbox.</p>',
            'reset-done'      => SuccessRenderer::defaultTemplate('reset-done'),
            'code-submitted'  => SuccessRenderer::defaultTemplate('code-submitted'),
            'adopt-submitted' => SuccessRenderer::defaultTemplate('adopt-submitted'),
            // Fanatically has no contact or affiliate message to bring over: Luster's own.
            'contact-sent'         => '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, Usagi!</p></div>',
            'affiliate-apply-sent' => SuccessRenderer::defaultTemplate('affiliate-apply-sent'),
        ], $seen);
    }

    public function testEveryTokenTheMessageMapsIsOneTheSuccessMessageFills(): void
    {
        foreach (FanaticallyTemplateTranslator::successTokenMaps() as $type => $map) {
            self::assertArrayHasKey($type, array_flip(FanaticallyTemplateTranslator::SUCCESS_FILES), $type);
            foreach ($map as $source => $luster) {
                self::assertTrue(TemplateContracts::accepts('success_template', $luster), "{$type}: {$source} maps to {$luster}");
            }
        }
        foreach (['{if_joined_pending}', '{/if_updated}', '{if_updated_pending}', '{if_removed}', '{/if_reset_sent}'] as $condition) {
            self::assertTrue(TemplateContracts::accepts('success_template', $condition), $condition);
        }
        self::assertFalse(TemplateContracts::accepts('success_template', '{subject}'));
    }

    // -----------------------------------------------------------------------
    // Fanatically's real download (fanatically.zip)
    // -----------------------------------------------------------------------

    public function testFanaticallysShippedPagesBringNothing(): void
    {
        $files = self::shippedFiles();
        $notes = [];
        $list  = [];
        foreach (FanaticallyTemplateTranslator::SUCCESS_FILES as $name => $type) {
            $pieces = $this->t->successPieces($type, $files[$name], $name);
            self::assertNull($pieces['reason'], $name);
            self::assertSame([], $pieces['moments'], $name);
            array_push($notes, ...$pieces['notes']);
            $list[] = ['type' => $type, 'name' => $name, 'state' => 'text', 'content' => $files[$name]];
        }

        // join, lostpass and delete ship Fanatically's default words; update ships no block.
        self::assertCount(3, $notes);
        self::assertNull($this->t->composeSuccess($list));
    }

    public function testFanaticallysShippedPagesWithALineOfTheOwnersComeOverAsOneMessage(): void
    {
        $files = self::shippedFiles();
        $mine  = [
            'join.php'     => str_replace('{/if_success}', '<p>mine-joined {title}</p>{/if_success}', $files['join.php']),
            'update.php'   => str_replace('{form}', "{if_success}<p>mine-updated</p>{/if_success}\n  {form}\n  {if_pending}<p>mine-held</p>{/if_pending}", $files['update.php']),
            'lostpass.php' => str_replace('{/if_success}', '<p>mine-sent</p>{/if_success}', $files['lostpass.php']),
            'delete.php'   => str_replace('{/if_success}', '<p>mine-removed</p>{/if_success}', $files['delete.php']),
        ];
        $list = [];
        foreach (FanaticallyTemplateTranslator::SUCCESS_FILES as $name => $type) {
            self::assertNotSame($files[$name], $mine[$name], $name);
            $list[] = ['type' => $type, 'name' => $name, 'state' => 'text', 'content' => $mine[$name]];
        }

        $r = $this->t->composeSuccess($list);
        self::assertNotNull($r);
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertEveryTokenIsFilled($r->translatedContent);

        $seen = self::fansSee($r->translatedContent, null);
        foreach (['joined-pending' => 'mine-joined Moon &amp; Stars', 'updated' => 'mine-updated', 'updated-pending' => 'mine-held',
                  'reset-sent' => 'mine-sent', 'removed' => 'mine-removed'] as $action => $line) {
            self::assertStringContainsString($line, $seen[$action], $action);
            self::assertStringNotContainsString('{', $seen[$action], $action);
        }
        // Fanatically's own words stay with the owner's line, as they showed together.
        self::assertStringContainsString('Thank you for joining <strong>Moon &amp; Stars</strong>!', $seen['joined-pending']);
        self::assertStringContainsString(strip_tags(SuccessRenderer::defaultTemplate('updated')), strip_tags($seen['updated']));
        // And each is what Fanatically drew for that moment.
        foreach (['joined-pending' => 'join.php', 'updated' => 'update.php', 'updated-pending' => 'update.php', 'reset-sent' => 'lostpass.php', 'removed' => 'delete.php'] as $action => $name) {
            [$page] = \Luster\Import\FanaticallyPageCleanup::stripComments(self::TYPE_OF[$action], $mine[$name]);
            $pieces = $this->t->successPieces(self::TYPE_OF[$action], $mine[$name], $name);
            $this->assertSameAsFanatically((string) preg_replace('/<div class="fan-[a-z]+-page">|<\/div>\s*$/', '', $page), $action, $pieces['moments'][$action] ?? null, true);
        }
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * What a listing's fans see at each moment with this message saved, through the
     * path every listing form uses (ListingSuccessMessage), trimmed.
     *
     * @return array<string, string>
     */
    private static function fansSee(?string $own, ?string $global): array
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, success_template TEXT NULL)');
        $pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, success_template) VALUES (1, ?)')->execute([$own]);
        if ($global !== null) {
            $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([ListingSuccessMessage::GLOBAL_KEY, $global]);
        }
        $db = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);

        $message = new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db));
        $listing = Listing::fromRow(['listingid' => 1, 'title' => 'Moon & Stars', 'url' => 'https://fans.test/moon/', 'status' => 2]);
        $seen    = [];
        foreach (SuccessRenderer::LISTING_ACTIONS as $action) {
            $seen[$action] = trim($message->render($listing, $action, $action === 'contact-sent' ? ['sender_name' => 'Usagi'] : []));
        }

        return $seen;
    }

    private static function assertEveryTokenIsFilled(string $content): void
    {
        preg_match_all('/\{\/?\w+\}/', $content, $m);
        foreach (array_unique($m[0]) as $token) {
            self::assertTrue(TemplateContracts::accepts('success_template', $token), $token);
        }
    }

    /**
     * The page drawn by Fanatically's own fanatically_parse_template() for this moment
     * matches what Luster brings: the owner's words, with Luster's sentence where
     * Fanatically's was. With nothing brought, Fanatically showed nothing of the
     * owner's (only its sentence, on Update). Spaces don't count. Only runs when
     * fanatically.zip is in the checkout; the page must have nothing outside its blocks
     * but {form}.
     */
    private function assertSameAsFanatically(string $page, string $action, ?string $ours, bool $softPage = false): void
    {
        if (!self::loadFanaticallyParser()) {
            return;
        }
        $sentence = self::TYPE_OF[$action] === 'update_form';
        $theirs   = \fanatically_parse_template(
            $page,
            ['{title}' => 'TITLE', '{listing_url}' => 'URL', '{form}' => $sentence ? 'SENTENCE' : ''],
            self::FANATICALLY_CONDITIONS[$action],
        );
        $theirs = (string) preg_replace('/\s+/', '', $theirs);
        if ($ours === null) {
            self::assertContains($theirs, $sentence ? ['', 'SENTENCE'] : [''], 'Fanatically showed words of the owner\'s here: ' . $theirs);
            return;
        }
        $mine = strtr($ours, [
            '{listing_title}'                         => 'TITLE',
            '{listing_url}'                           => 'URL',
            SuccessRenderer::defaultTemplate($action) => 'SENTENCE',
        ]);
        self::assertSame($theirs, (string) preg_replace('/\s+/', '', $mine), $softPage ? 'the shipped page, with its wrapper taken off' : '');
    }

    /** Fanatically's own fanatically_parse_template(), from fanatically.zip, or false without it. */
    private static function loadFanaticallyParser(): bool
    {
        if (function_exists('fanatically_parse_template')) {
            return true;
        }
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            return false;
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $bootstrap = (string) $zip->getFromName('admin/core/bootstrap.php');
        $zip->close();
        self::assertSame(1, preg_match('/^function fanatically_parse_template\(.*?^\}$/ms', $bootstrap, $function), 'fanatically_parse_template() in bootstrap.php');

        $file = tempnam(sys_get_temp_dir(), 'lstr_fan_parse');
        self::assertIsString($file);
        file_put_contents($file, "<?php\n" . $function[0] . "\n");
        try {
            require $file;
        } finally {
            unlink($file);
        }

        return true;
    }

    /**
     * Fanatically's shipped join, update, lostpass and delete pages, from
     * fanatically.zip (skipped without it).
     *
     * @return array<string, string>
     */
    private static function shippedFiles(): array
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $files = [];
        foreach (array_keys(FanaticallyTemplateTranslator::SUCCESS_FILES) as $name) {
            $files[$name] = $zip->getFromName('admin/default-templates/display/' . $name);
            self::assertIsString($files[$name], $name);
        }
        $zip->close();

        return $files;
    }
}
