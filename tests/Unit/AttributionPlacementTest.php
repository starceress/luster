<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * "Powered by Luster" shows once a page, under the page's LAST embed. The setup line
 * (View::serveEmbedAsset()) buffers the host page; each embed leaves a marker where the
 * line could go, and the buffer puts the line at the last one when the page is done.
 * Without the setup line the first embed keeps it, as before.
 *
 * Each case runs as its own PHP process with output_buffering=0, like a host page:
 * PHPUnit's own process has its buffers already.
 */
final class AttributionPlacementTest extends TestCase
{
    private const LINE = '<p class="fl-powered-by">';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/luster_attr_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** Where the line went: the page with it shown as [LINE], every marker shown too. */
    private static function shape(string $out): string
    {
        $out = (string) preg_replace('#\n<p class="fl-powered-by">.*?</p>#s', '[LINE]', $out);
        return str_replace('<!--luster-powered-by-->', '[MARKER]', $out);
    }

    public function testTheLineGoesUnderTheLastEmbed(): void
    {
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' echo "<header>", "<div>one</div>", Luster\Core\View::attribution(), "<p>between</p>",'
            . ' "<div>two</div>", Luster\Core\View::attribution(), "<div>three</div>", Luster\Core\View::attribution(), "<footer>";'
        );

        self::assertSame('<header><div>one</div><p>between</p><div>two</div><div>three</div>[LINE]<footer>', self::shape($out));
    }

    public function testOneEmbedStillGetsTheLine(): void
    {
        $out = $this->hostPage('Luster\Core\View::serveEmbedAsset(); echo "<div>one</div>", Luster\Core\View::attribution(), "<footer>";');

        self::assertSame('<div>one</div>[LINE]<footer>', self::shape($out));
    }

    public function testAnEmbedInsideAnotherEndsWithTheOuterOne(): void
    {
        // codes.php draws codes-submit.php inside itself: the inner one's marker comes first.
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' $inner = "<form></form>" . Luster\Core\View::attribution();'
            . ' echo "<div>codes", $inner, "</div>", Luster\Core\View::attribution(), "<footer>";'
        );

        self::assertSame('<div>codes<form></form></div>[LINE]<footer>', self::shape($out));
    }

    public function testWithoutTheSetupLineTheFirstEmbedKeepsIt(): void
    {
        $out = $this->hostPage('echo "<div>one</div>", Luster\Core\View::attribution(), "<div>two</div>", Luster\Core\View::attribution();');

        self::assertSame('<div>one</div>[LINE]<div>two</div>', self::shape($out));
    }

    public function testAPageThatFlushesEarlyStillShowsOneLine(): void
    {
        // The part sent first is decided then: the line under its last embed.
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' echo "<div>one</div>", Luster\Core\View::attribution(); ob_flush();'
            . ' echo "<div>two</div>", Luster\Core\View::attribution(), "<footer>";'
        );

        self::assertSame('<div>one</div>[LINE]<div>two</div><footer>', self::shape($out));
    }

    public function testAPageThatEndsTheBufferStillShowsOneLine(): void
    {
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' echo "<div>one</div>", Luster\Core\View::attribution(); ob_end_flush();'
            . ' echo "<div>two</div>", Luster\Core\View::attribution(), "<footer>";'
        );

        self::assertSame('<div>one</div>[LINE]<div>two</div><footer>', self::shape($out));
    }

    public function testReturnedHTMLPrintedAfterTheBufferEndedStillHasTheLine(): void
    {
        // $luster_return HTML kept for later, the page's buffer ended, then the HTML printed.
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' $kept = "<div>one</div>" . Luster\Core\View::attribution();'
            . ' echo "<div>two</div>", Luster\Core\View::attribution(); ob_end_flush();'
            . ' echo $kept, "<footer>";'
        );

        self::assertSame('<div>two</div><div>one</div>[LINE]<footer>', self::shape($out));
    }

    public function testAPageThatTakesItsOwnBufferStillShowsTheLine(): void
    {
        // The page takes the whole buffer (ob_get_clean() gives it as it is) and prints it.
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' echo "<div>one</div>", Luster\Core\View::attribution(), "<div>two</div>", Luster\Core\View::attribution();'
            . ' $page = ob_get_clean(); echo $page, "<footer>";'
        );

        self::assertSame('<div>one</div>[LINE]<div>two</div>[MARKER]<footer>', self::shape($out), 'under the first embed, as before');
    }

    public function testAMinifierThatRemovesCommentsLeavesTheLineUnderTheFirstEmbed(): void
    {
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' ob_start(static fn(string $html): string => (string) preg_replace("/<!--.*?-->/s", "", $html));'
            . ' echo "<div>one</div>", Luster\Core\View::attribution(), "<div>two</div>", Luster\Core\View::attribution(), "<footer>";'
            . ' ob_end_flush();'
        );

        self::assertSame('<div>one</div>[LINE]<div>two</div><footer>', self::shape($out));
    }

    public function testABufferOfThePagesOwnInsideStillGetsTheLineMoved(): void
    {
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset(); ob_start();'
            . ' echo "<div>one</div>", Luster\Core\View::attribution(), "<div>two</div>", Luster\Core\View::attribution(), "<footer>";'
            . ' ob_end_flush();'
        );

        self::assertSame('<div>one</div><div>two</div>[LINE]<footer>', self::shape($out));
    }

    public function testHTMLDrawnOnlyForItsValuesLeavesNoMarker(): void
    {
        // The compatibility bridge throws that HTML away (View::withoutAttribution()).
        $out = $this->hostPage(
            'Luster\Core\View::serveEmbedAsset();'
            . ' $thrown = Luster\Core\View::withoutAttribution(static fn(): string => Luster\Core\View::attribution());'
            . ' echo "[", $thrown, "]<div>one</div>", Luster\Core\View::attribution();'
        );

        self::assertSame('[]<div>one</div>[LINE]', self::shape($out));
    }

    private function hostPage(string $body): string
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script   = $this->dir . '/host.php';
        file_put_contents($script, "<?php\nrequire {$autoload};\n{$body}\n");

        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d output_buffering=0 -d display_errors=1 ' . escapeshellarg($script) . ' 2>&1');
        self::assertIsString($out, 'Could not run the host-page script');
        self::assertSame(1, substr_count($out, self::LINE), "exactly one line:\n{$out}");

        return $out;
    }
}
