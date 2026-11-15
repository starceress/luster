<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyPageCleanup;
use PHPUnit\Framework\TestCase;

/**
 * The steps that get a Fanatically page ready to translate: comments out the way
 * Fanatically took them out, the parts Luster can't show left out (never from
 * inside markup), and conditions checked for order.
 */
final class FanaticallyPageCleanupTest extends TestCase
{
    public function testHtmlCommentsGoFromEveryPageAndSaySo(): void
    {
        self::assertSame(['<p>a</p><p>b</p>', true], FanaticallyPageCleanup::stripComments('stats', "<p>a</p><!-- one\ntwo --><p>b</p>"));
        self::assertSame(['<p>a</p>', false], FanaticallyPageCleanup::stripComments('stats', '<p>a</p>'));
        self::assertSame(['x', true], FanaticallyPageCleanup::stripComments('join_form', '<!-- {form} -->x'));
    }

    public function testPhpCommentBlocksGoOnlyFromThePagesFanaticallyTookThemFrom(): void
    {
        foreach (['stats', 'owned_listings', 'owned_listings_past', 'joined_listings', 'rules'] as $type) {
            self::assertSame(['x', true], FanaticallyPageCleanup::stripComments($type, "<?php /* notes\n */ ?>x"), $type);
        }
        self::assertSame(["<?php /* notes */ ?>x", false], FanaticallyPageCleanup::stripComments('collective_stats', '<?php /* notes */ ?>x'));
    }

    public function testAConditionGoesWholeAndAValueOnlyFromTheText(): void
    {
        $result = FanaticallyPageCleanup::leaveOut(
            'a{if_badge}<b>{badge}</b>{/if_badge}b{if_badge}c{/if_badge} {badge} d',
            ['badge' => 'the badge'],
            ['badge' => 'the badge'],
        );

        self::assertSame(['content' => 'ab  d', 'left_out' => ['the badge'], 'in_tag' => []], $result);
    }

    public function testNothingThereNothingNamed(): void
    {
        self::assertSame(
            ['content' => '<p>x</p>', 'left_out' => [], 'in_tag' => []],
            FanaticallyPageCleanup::leaveOut('<p>x</p>', ['badge' => 'the badge'], ['badge' => 'the badge']),
        );
    }

    /**
     * A value inside markup is named and left where it is: taking it out would
     * break the tag.
     *
     * @dataProvider valuesInsideMarkup
     */
    public function testAValueInsideMarkupIsNamedNotTakenOut(string $content): void
    {
        $result = FanaticallyPageCleanup::leaveOut($content, [], ['pic' => 'the picture']);

        self::assertSame(['{pic}'], $result['in_tag']);
        self::assertSame([], $result['left_out']);
        self::assertSame($content, $result['content']);
    }

    /** @return array<string, array{string}> */
    public static function valuesInsideMarkup(): array
    {
        return [
            'an attribute'            => ['<img src="{pic}">'],
            'after a > in quotes'     => ['<a title="1 > 0" href="{pic}">x</a>'],
            'after a > in apostrophes' => ["<a title='1 > 0' href=\"{pic}\">x</a>"],
            'a closing tag'           => ['<p>x</p {pic}>'],
            'a script'                => ['<script>let p = "{pic}";</script>'],
            'a style in capitals'     => ['<STYLE>.a { background: url({pic}) }</STYLE>'],
            'a tag that never ends'   => ['<p>x</p><img src="{pic}"'],
            'a second copy in a tag'  => ['{pic} <img src="{pic}">'],
        ];
    }

    /**
     * Removing a block whose tag sits inside markup would empty an attribute
     * (<img src="">) or cut a script, so the condition stays and its tags are
     * named, the same as a value in a tag.
     *
     * @dataProvider conditionTagsInsideMarkup
     * @param list<string> $named
     */
    public function testAConditionWithATagInsideMarkupIsNamedNotTakenOut(string $content, array $named): void
    {
        $result = FanaticallyPageCleanup::leaveOut($content, ['badge' => 'the badge'], ['badge' => 'the badge']);

        self::assertSame($named, $result['in_tag']);
        self::assertSame([], $result['left_out']);
        self::assertSame($content, $result['content']);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function conditionTagsInsideMarkup(): array
    {
        return [
            'a whole block in an attribute' => ['<img src="{if_badge}{badge}{/if_badge}">', ['{if_badge}', '{/if_badge}', '{badge}']],
            'a link address'                => ['<a href="{if_badge}https://example.com/{/if_badge}">x</a>', ['{if_badge}', '{/if_badge}']],
            'only the opening tag'          => ['<a href="x{if_badge}">y</a>{/if_badge}', ['{if_badge}']],
            'only the closing tag'          => ['{if_badge}<a href="x{/if_badge}">y</a>', ['{/if_badge}']],
            'a script'                      => ['<script>var b = "{if_badge}yes{/if_badge}";</script>', ['{if_badge}', '{/if_badge}']],
            'a style'                       => ['<style>{if_badge}.b { color: red; }{/if_badge}</style>', ['{if_badge}', '{/if_badge}']],
            'one copy of two'               => ['{if_badge}x{/if_badge}<img alt="{if_badge}y{/if_badge}">', ['{if_badge}', '{/if_badge}']],
        ];
    }

    /**
     * A block around whole elements still goes, tags and all, even when a value
     * inside it sits in an attribute: it goes with the block.
     */
    public function testABlockAroundWholeElementsStillGoes(): void
    {
        $result = FanaticallyPageCleanup::leaveOut(
            '<p>a</p>{if_badge}<a href="{badge}"><img src="{badge}" alt=""></a><script>x()</script>{/if_badge}<p>b</p>',
            ['badge' => 'the badge'],
            ['badge' => 'the badge'],
        );

        self::assertSame(['content' => '<p>a</p><p>b</p>', 'left_out' => ['the badge'], 'in_tag' => []], $result);
    }

    /**
     * Each condition is checked against the text as the earlier ones left it, so
     * a block inside an attribute that a removed block held is gone with it, not
     * named.
     */
    public function testAConditionTakenOutWithAnEarlierBlockIsntNamed(): void
    {
        $result = FanaticallyPageCleanup::leaveOut(
            'a{if_outer}<img src="{if_inner}x{/if_inner}">{/if_outer}b',
            ['outer' => 'the outer line', 'inner' => 'the inner line'],
            [],
        );

        self::assertSame(['content' => 'ab', 'left_out' => ['the outer line'], 'in_tag' => []], $result);
    }

    /**
     * A big file full of tags and tokens is checked in one pass. Checking every
     * tag for every token took minutes here (about 140 seconds), long enough to
     * time the import out. The limit is far above the time it takes now (well
     * under a second), so a slow machine doesn't fail it.
     */
    public function testABigFileFullOfTagsAndTokensIsCheckedQuickly(): void
    {
        $content = str_repeat('<i>x</i>{badge}', 30_000); // about 450 KB, just under a file's 512 KB limit
        $start   = microtime(true);

        $result = FanaticallyPageCleanup::leaveOut($content, ['badge' => 'the badge'], ['badge' => 'the badge']);

        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertSame(str_repeat('<i>x</i>', 30_000), $result['content']);
        self::assertSame(['the badge'], $result['left_out']);
    }

    public function testABigFileWithATokenInItsLastTagIsStillFound(): void
    {
        $content = str_repeat('<i>x</i>{badge}', 30_000) . '<img src="{badge}">';

        $result = FanaticallyPageCleanup::leaveOut($content, [], ['badge' => 'the badge']);

        self::assertSame(['{badge}'], $result['in_tag']);
    }

    /**
     * Thousands of different blocks left open are checked in one pass too: looking
     * through every open block at each new one took about fifteen seconds here.
     */
    public function testManyOpenConditionsAreCheckedQuickly(): void
    {
        $content = '';
        for ($i = 1; $i <= 50_000; $i++) {
            $content .= '{if_' . base_convert((string) $i, 10, 36) . '}'; // about 440 KB
        }
        $start = microtime(true);

        self::assertSame('{if_' . base_convert('50000', 10, 36) . '}', FanaticallyPageCleanup::unbalancedCondition($content));
        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertSame('{if_c7}', FanaticallyPageCleanup::unbalancedCondition('{if_c1}{if_c7}{if_c2}{if_c7}'));
    }

    public function testTakeOutHandsBackEachBlocksText(): void
    {
        $result = FanaticallyPageCleanup::takeOut(
            'a{if_success}<p>one</p>{/if_success}b{if_pending}two{/if_pending}c{if_success}three{/if_success}',
            ['success', 'pending', 'never'],
        );

        self::assertSame([
            'content' => 'abc',
            'taken'   => ['success' => ['<p>one</p>', 'three'], 'pending' => ['two']],
            'in_tag'  => [],
        ], $result);
    }

    public function testTakeOutLeavesABlockWithATagInsideMarkup(): void
    {
        $content = '<a title="{if_success}yes{/if_success}">x</a>';
        $result  = FanaticallyPageCleanup::takeOut($content, ['success']);

        self::assertSame(['content' => $content, 'taken' => [], 'in_tag' => ['{if_success}', '{/if_success}']], $result);
    }

    public function testUnwrapKeepsWhatsInsideAndDropsTheTags(): void
    {
        self::assertSame('a<p>x</p>b<i>y</i>', FanaticallyPageCleanup::unwrap('a{if_form}<p>x</p>{/if_form}b{if_form}<i>y</i>{/if_form}', 'form'));
        // Nothing is removed, so inside an attribute is fine.
        self::assertSame('<div class="on">', FanaticallyPageCleanup::unwrap('<div class="{if_form}on{/if_form}">', 'form'));
        // A tag without its partner stays, to stop the import.
        self::assertSame('{if_form}x', FanaticallyPageCleanup::unwrap('{if_form}x', 'form'));
    }

    public function testInMarkupFindsATokenInATagScriptOrStyleOnly(): void
    {
        self::assertTrue(FanaticallyPageCleanup::inMarkup('<div title="{form}">', '{form}'));
        self::assertTrue(FanaticallyPageCleanup::inMarkup('<script>"{form}"</script>', '{form}'));
        self::assertTrue(FanaticallyPageCleanup::inMarkup('{form} <i title="{form}">', '{form}'));
        self::assertFalse(FanaticallyPageCleanup::inMarkup('<div>{form}</div>', '{form}'));
        self::assertFalse(FanaticallyPageCleanup::inMarkup('<div></div>', '{form}'));
    }

    public function testALessThanSignInTheTextIsntATag(): void
    {
        $result = FanaticallyPageCleanup::leaveOut('<p>1 < 2 {pic}</p>', [], ['pic' => 'the picture']);

        self::assertSame('<p>1 < 2 </p>', $result['content']);
        self::assertSame(['the picture'], $result['left_out']);
    }

    public function testTextAfterAScriptIsText(): void
    {
        $result = FanaticallyPageCleanup::leaveOut('<script>x</script> {pic}', [], ['pic' => 'the picture']);

        self::assertSame('<script>x</script> ', $result['content']);
    }

    /** @dataProvider conditionOrders */
    public function testConditionsMustOpenAndCloseInOrder(string $content, ?string $stray): void
    {
        self::assertSame($stray, FanaticallyPageCleanup::unbalancedCondition($content));
    }

    /** @return array<string, array{string, string|null}> */
    public static function conditionOrders(): array
    {
        return [
            'none'                => ['<p>x</p>', null],
            'one after another'   => ['{if_a}x{/if_a}{if_a}y{/if_a}', null],
            'one inside another'  => ['{if_a}{if_b}x{/if_b}{/if_a}', null],
            'never closed'        => ['{if_a}x', '{if_a}'],
            'closed, never opened' => ['x{/if_a}', '{/if_a}'],
            'crossing'            => ['{if_a}{if_b}{/if_a}{/if_b}', '{/if_a}'],
            'inside itself'       => ['{if_a}{if_a}{/if_a}{/if_a}', '{if_a}'],
            'the inner one open'  => ['{if_a}{if_b}{/if_a}', '{/if_a}'],
        ];
    }
}
