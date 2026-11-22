<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/codesort/ wrappers from a stand-in host page
 * (RunsCompatBridgePages) and checks which listing each include gets.
 *
 * CodeSort pages set $listing to CodeSort's listing number, which the CodeSort
 * import links to a Luster listing ('codesort' links). The links here:
 *   CodeSort listing 5 → Luster listing 20, CodeSort listing 6 → Luster listing 21
 */
final class CodeSortBridgeFileTest extends TestCase
{
    use RunsCompatBridgePages;

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([[20, 'codesort', '5'], [21, 'codesort', '6']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    public function testTheNumberGoesThroughTheImportsLinks(): void
    {
        $out = $this->page(['$listing = 5;', $this->inc('codes'), "\$listing = '6';", $this->inc('donate')]);

        self::assertSame([['codes', 20], ['codes-submit', 21]], $this->drawn($out), 'Two includes, each with its own listing');
    }

    public function testANumberWithNoLinkIsAnErrorNotTheCollective(): void
    {
        foreach (['codes', 'donate'] as $file) {
            $out = $this->page(['$listing = 7;', $this->inc($file), "echo '[PAGE-END]';"]);
            self::assertSame([], $this->drawn($out), "{$file} drew for a listing it couldn't find");
            $this->assertError($out, 'listing not found: CodeSort listing 7 has no link in Luster. Run the CodeSort import');
            self::assertStringContainsString('[PAGE-END]', $out);
        }
    }

    public function testNoListingIsAnError(): void
    {
        foreach ([[], ['$listing = 0;']] as $lines) {
            $out = $this->page(array_merge($lines, [$this->inc('codes')]));
            self::assertSame([], $this->drawn($out));
            $this->assertError($out, 'this include shows one listing, and the page names none. Set $listing or $luster_listing_id above the include.');
        }
    }

    public function testAListingPickedByHandWins(): void
    {
        self::assertSame([['codes', 30]], $this->drawn($this->page(['$listing = 5;', '$luster_listing_id = 30;', $this->inc('codes')])));
        self::assertSame([['codes', 30]], $this->drawn($this->page(['$listing = 7;', '$luster_listing_id = 30;', $this->inc('codes')])));
    }

    public function testOnlyWholeNumbersCount(): void
    {
        foreach (["'5abc'", "'5.0'", '-5', '[5]', 'true', "'codes'"] as $value) {
            $out = $this->page(["\$listing = {$value};", $this->inc('codes')]);
            self::assertSame([], $this->drawn($out), "{$value} drew something");
            $this->assertError($out, "\$listing isn't a whole number");
        }
    }

    public function testAFailedReadIsAnError(): void
    {
        $out = $this->page(['$listing = 5;', $this->inc('codes')], ["define('TEST_BROKEN_DB', true);"]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "Luster couldn't read its listing links, so it can't tell which listing CodeSort listing 5 is.");
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return $this->bridgeInclude('codesort', $file);
    }

    /**
     * @param list<string> $lines  PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, array $before = []): string
    {
        return $this->bridgePage($lines, [], $before);
    }
}
