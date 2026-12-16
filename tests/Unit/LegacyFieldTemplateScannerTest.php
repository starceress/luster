<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\LegacyFieldTemplateScanner;
use PHPUnit\Framework\TestCase;

/**
 * Enthusiast 3's unprefixed schema never stored an additional field's real
 * type or option list in any database — only in a hand-written per-listing
 * PHP include (the addform.inc.php convention) the site owner wrote
 * themselves. This scanner reads that file as inert text (never executing
 * it) and looks for <select>/<option>, radio, and checkbox markup so an
 * admin can quickly re-type an imported field instead of retyping options
 * by hand from scratch.
 */
final class LegacyFieldTemplateScannerTest extends TestCase
{
    private function scanner(): LegacyFieldTemplateScanner
    {
        return new LegacyFieldTemplateScanner();
    }

    public function testDetectsDropdownFromRealAddformFixture(): void
    {
        // Mirrors the actual addform.inc.php this feature exists for.
        $raw = <<<'FIXTURE'
Which movie is your favorite?
<select name="enth_<?= $field ?>">
        <option value="">Choose ---</option>
    <option value="John Wick">John Wick</option>
    <option value="John Wick: Chapter 2">John Wick: Chapter 2</option>
    <option value="John Wick: Chapter 3 - Parabellum">John Wick: Chapter 3 - Parabellum</option>
    <option value="John Wick: Chapter 4">John Wick: Chapter 4</option>
    <option value="All of them">All of them</option>
</select>
FIXTURE;

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        self::assertSame('dropdown', $candidates[0]['type']);
        self::assertSame('Which movie is your favorite?', $candidates[0]['label']);
        self::assertSame([
            'John Wick',
            'John Wick: Chapter 2',
            'John Wick: Chapter 3 - Parabellum',
            'John Wick: Chapter 4',
            'All of them',
        ], $candidates[0]['options'], 'The blank placeholder option must be excluded.');
    }

    public function testDetectsRadioGroup(): void
    {
        $raw = <<<'FIXTURE'
Pick your favorite era:
<input type="radio" name="era" value="Classic"> Classic
<input type="radio" name="era" value="Modern"> Modern
<input type="radio" name="era" value="Future"> Future
FIXTURE;

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        self::assertSame('radio', $candidates[0]['type']);
        self::assertSame(['Classic', 'Modern', 'Future'], $candidates[0]['options']);
    }

    public function testDetectsCheckbox(): void
    {
        $raw = <<<'FIXTURE'
<input type="checkbox" name="newsletter" value="1"> Sign me up for updates
FIXTURE;

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        self::assertSame('checkbox', $candidates[0]['type']);
        self::assertSame([], $candidates[0]['options']);
    }

    public function testPlainTextFileWithNoFormMarkupReturnsEmptyArray(): void
    {
        self::assertSame([], $this->scanner()->scan('Just a plain welcome message, no form fields here at all.'));
    }

    public function testEmptyInputReturnsEmptyArray(): void
    {
        self::assertSame([], $this->scanner()->scan(''));
    }

    public function testMalformedUnclosedHtmlDoesNotThrow(): void
    {
        $raw = '<select name="x"><option value="A">A<option value="B">B';

        $candidates = $this->scanner()->scan($raw);

        self::assertNotEmpty($candidates);
        self::assertSame('dropdown', $candidates[0]['type']);
    }

    /**
     * The uploaded file is never executed, included, or eval'd — only ever
     * scanned as inert text. This proves an embedded PHP block (even one
     * attempting something clearly hostile) never runs and never leaks into
     * the returned label/options: the whole block is discarded as plain text
     * before any parsing happens. The fixture below uses an inert, made-up
     * function name rather than a real dangerous builtin, since a literal
     * shell-execution one-liner is itself a malware signature that can get
     * this very test file flagged/quarantined by antivirus software — this
     * happened to an earlier draft of the accompanying plan document.
     */
    public function testEmbeddedPhpBlockIsNeverExecutedOrLeaked(): void
    {
        $raw = <<<'FIXTURE'
Pick a color:
<?php totally_made_up_dangerous_sounding_call($_GET['x']); ?>
<select name="color">
    <option value="Red">Red</option>
    <option value="Blue">Blue</option>
</select>
FIXTURE;

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        self::assertSame('dropdown', $candidates[0]['type']);
        self::assertSame(['Red', 'Blue'], $candidates[0]['options']);

        $flat = $candidates[0]['label'] . ' ' . implode(' ', $candidates[0]['options']) . ' ' . $candidates[0]['snippet'];
        self::assertStringNotContainsString('totally_made_up_dangerous_sounding_call', $flat);
        self::assertStringNotContainsString('<?php', $flat);
        self::assertStringNotContainsString('_GET', $flat);
    }

    /**
     * A PHP file may end without closing its last block. Its code is still PHP: with
     * nothing in front of the dropdown, the label guess reads the whole page's text,
     * which used to include that last block (the HTML parser ends a "<?" at the first
     * ">", so code after a comparison came through as text).
     */
    public function testALastPhpBlockLeftOpenIsStrippedToo(): void
    {
        $raw = "<select name=\"color\"><option value=\"Red\">Red</option></select>\n"
            . "<?php if (\$count > 1) { another_made_up_call('Pick a color'); }\n";

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        self::assertSame(['Red'], $candidates[0]['options']);
        $flat = $candidates[0]['label'] . ' ' . $candidates[0]['snippet'];
        self::assertStringNotContainsString('another_made_up_call', $flat);
        self::assertStringNotContainsString('Pick a color', $flat);
    }

    /** A "?>" inside a PHP string doesn't end the PHP: this file has no HTML at all. */
    public function testAQuotedClosingTagDoesntEndThePhp(): void
    {
        $raw = "<?php \$s = '?> <select><option>PHP_ONLY_CHOICE</option></select>';\n";

        self::assertSame([], $this->scanner()->scan($raw));
    }

    /** The same inside a last block left open: none of its statements reach the label guess. */
    public function testAQuotedClosingTagInALastOpenBlockStaysOut(): void
    {
        $raw = "<select name=\"color\"><option value=\"Red\">Red</option></select>\n"
            . "<?php \$note = 'a ?> b'; another_made_up_call('Pick a color');\n";

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        $flat = $candidates[0]['label'] . ' ' . implode(' ', $candidates[0]['options']) . ' ' . $candidates[0]['snippet'];
        self::assertStringNotContainsString('another_made_up_call', $flat);
        self::assertStringNotContainsString('$note', $flat);
    }

    /**
     * Comments, heredocs and the short forms. A bare "<?" block is PHP only when
     * short_open_tag is on; either way none of it comes back.
     */
    public function testCommentsHeredocsAndShortTagsStayOut(): void
    {
        $raw = "Pick a pet:\n"
            . "<?php /* ?> <option>IN_A_COMMENT</option> */ ?>\n"
            . "<?php \$h = <<<TXT\n?> <option>IN_A_HEREDOC</option>\nTXT;\n?>\n"
            . "<? short_made_up_call(); ?>\n"
            . "<select name=\"pet\"><option value=\"<?= \$cat ?>\">Cat</option><option>Dog</option></select>\n";

        $candidates = $this->scanner()->scan($raw);

        self::assertCount(1, $candidates);
        self::assertSame(['Dog'], $candidates[0]['options'], 'an option whose value was all PHP has an empty value, so it is left out');
        self::assertSame('Pick a pet:', $candidates[0]['label']);
        $flat = json_encode($candidates, JSON_THROW_ON_ERROR);
        foreach (['IN_A_COMMENT', 'IN_A_HEREDOC', 'short_made_up_call', '$cat'] as $php) {
            self::assertStringNotContainsString($php, $flat);
        }
    }

    /**
     * A bare "<?" block is PHP whatever the server's short_open_tag says, quoted "?>" and
     * heredocs included. short_open_tag can't change while PHP runs, so each file is
     * scanned by a child PHP with it off and with it on.
     */
    public function testBareShortTagBlocksStayOutWhateverShortOpenTagSays(): void
    {
        $files = [
            'quoted closing tag' => "<? \$s = '?> <select><option>PHP_ONLY_CHOICE</option></select>';\n",
            'heredoc'            => "<? \$h = <<<TXT\n?> <select><option>HEREDOC_CHOICE</option></select> trailing_php_text\nTXT;\n",
            'beside real HTML'   => "Pick a pet:\n<? \$note = 'a ?> PHP_TEXT'; ?>\n<select name=\"pet\"><option>Dog</option></select>\n",
            // PHP ends "<?php" only at a space, tab or line break: with a vertical tab or a
            // form feed after it, it's a bare "<?" followed by "php".
            'vertical tab'       => "<?php\x0B\$s = '?> <select><option>PHP_CHOICE_VT</option></select>';\n",
            'form feed'          => "<?php\x0C\$s = '?> <select><option>PHP_CHOICE_FF</option></select>';\n",
        ];

        foreach (['0', '1'] as $shortTags) {
            $found = $this->scanInChild($shortTags, $files);
            self::assertSame([], $found['quoted closing tag'], "short_open_tag={$shortTags}");
            self::assertSame([], $found['heredoc'], "short_open_tag={$shortTags}");
            self::assertSame([], $found['vertical tab'], "short_open_tag={$shortTags}");
            self::assertSame([], $found['form feed'], "short_open_tag={$shortTags}");
            self::assertCount(1, $found['beside real HTML'], "short_open_tag={$shortTags}");
            self::assertSame(['Dog'], $found['beside real HTML'][0]['options']);
            self::assertSame('Pick a pet:', $found['beside real HTML'][0]['label'], "short_open_tag={$shortTags}");
            self::assertStringNotContainsString('PHP_TEXT', json_encode($found, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<string, string> $files
     * @return array<string, list<array{type:string, label:string, options:string[], snippet:string}>>
     */
    private function scanInChild(string $shortOpenTag, array $files): array
    {
        $input = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_scanner_' . uniqid('', true) . '.json';
        file_put_contents($input, json_encode($files, JSON_THROW_ON_ERROR));
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$out = [];'
            . 'foreach (json_decode(file_get_contents($argv[1]), true) as $k => $raw) { $out[$k] = (new Luster\Support\LegacyFieldTemplateScanner())->scan($raw); }'
            . 'echo json_encode(["setting" => ini_get("short_open_tag"), "found" => $out]);';

        $process = proc_open([PHP_BINARY, '-d', 'short_open_tag=' . $shortOpenTag, '-r', $code, $input], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        unlink($input);

        $result = json_decode($stdout, true);
        self::assertIsArray($result, $stdout . $stderr);
        self::assertSame($shortOpenTag, (string) $result['setting'], 'the child really ran with that setting');

        return $result['found'];
    }
}
