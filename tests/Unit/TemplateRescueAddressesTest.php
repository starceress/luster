<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsTemplateRescue;
use PHPUnit\Framework\TestCase;

/**
 * The addresses in an owner's Fanatically templates, on the template import's
 * preview and its report (5C-4): found at upload in each file of the owner's own
 * that Fanatically used, with what's risky about each.
 */
final class TemplateRescueAddressesTest extends TestCase
{
    use RunsTemplateRescue;

    private const F = 'fanatically/templates/display/';

    /**
     * Each kind of file's addresses, with their marks, on the preview and on the
     * report. A Join template with an address into the Fanatically folder still
     * imports, with it as written. Fanatically's untouched default, and a copy it
     * never read, have none listed.
     *
     * @runInSeparateProcess
     */
    public function testTheAddressesInYourTemplatesAreListedWithWhatsRiskyAboutThem(): void
    {
        $controller = $this->makeController();
        $f          = self::F;
        $join       = '<div class="join"><img src="{listing_url}fanatically/images/banner.png"> <a href="{listing_url}">here</a> <a href="{listing_url}#top">top</a></div>{form}';
        $this->upload($controller, [
            $f . 'join.php'                         => $join,
            $f . 'stats.php'                        => '<p><img src="{some_unknown_token}/x.png"><img src="images/rel.png"> {title}</p>',
            'fanatically/templates/email/join.txt'  => "Hi {name}! Our banner: https://site.net/fanatically/banner.png.\n",
            'fanatically/templates/style.css'       => 'body { background: url(../images/bg.png); }',
            'moon/templates/owned-listings.php'     => '<img src="https://site.net/never-shown.png">',
            $f . 'kim.php'                          => '<img src="https://site.net/stock.png">',
            'fanatically/admin/default-templates/display/kim.php' => '<img src="https://site.net/stock.png">',
        ]);

        $addresses = [];
        foreach ($this->meta()['rows'] as $row) {
            if (isset($row['addresses'])) {
                $addresses[$row['source_path']] = [array_column($row['addresses'], 'address'), $row['address_count']];
            }
        }
        self::assertSame([
            $f . 'join.php'                        => [['{listing_url}fanatically/images/banner.png'], 1],
            $f . 'stats.php'                       => [['{some_unknown_token}/x.png', 'images/rel.png'], 2],
            'fanatically/templates/email/join.txt' => [['https://site.net/fanatically/banner.png'], 1],
            'fanatically/templates/style.css'      => [['../images/bg.png'], 1],
        ], $addresses, 'Never the default, and never a copy Fanatically didn\'t read');

        $section = $this->addressesOn($this->previewPage($controller));
        self::assertStringContainsString('Addresses in your templates (4 files)', $section);
        self::assertStringContainsString('keep the files these point at, or change the addresses', $section);
        self::assertMatchesRegularExpression('~<code class="mono-sm">\{listing_url\}fanatically/images/banner\.png</code>\s*<span class="badge badge-pending">in your Fanatically folder</span>\s*</div>~', $section);
        self::assertMatchesRegularExpression('~<code class="mono-sm">https://site\.net/fanatically/banner\.png</code>\s*<span class="badge badge-pending">in your Fanatically folder</span>\s*</div>~', $section);
        self::assertMatchesRegularExpression('~<code class="mono-sm">images/rel\.png</code>\s*<span class="badge badge-inactive">relative</span>\s*</div>~', $section);
        self::assertMatchesRegularExpression('~<code class="mono-sm">\.\./images/bg\.png</code>\s*<span class="badge badge-inactive">relative</span>\s*</div>~', $section);
        self::assertMatchesRegularExpression('~<code class="mono-sm">\{some_unknown_token\}/x\.png</code>\s*</div>~', $section, 'An unknown token: no mark, never relative');
        self::assertStringNotContainsString('never-shown.png', $section);
        self::assertStringNotContainsString('stock.png', $section);

        // The Join template still comes over, with the address as written.
        $this->submit($controller, [$this->rowOf($f . 'join.php')]);
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertStringContainsString('<img src="{listing_url}fanatically/images/banner.png">', (string) $this->setting('listing_default_join_form_template'));

        // And the report lists them too.
        self::assertSame($section, $this->addressesOn($this->reportPage($controller)->getBody()));
    }

    /**
     * A file full of addresses keeps its first twenty, with how many more there were.
     * With no Fanatically folder's name to go by, nothing is marked as in it.
     *
     * @runInSeparateProcess
     */
    public function testAFileFullOfAddressesKeepsItsFirstOnes(): void
    {
        $controller = $this->makeController();
        $html       = '';
        for ($i = 1; $i <= 50; $i++) {
            $html .= '<img src="/fanatically/images/' . $i . '.png">';
        }
        $this->upload($controller, ['templates/display/stats.php' => $html . '{title}']);

        $row = $this->meta()['rows'][0];
        self::assertCount(20, $row['addresses']);
        self::assertSame(50, $row['address_count']);
        self::assertSame('', $this->meta()['install_root'], 'The top of the ZIP is the Fanatically folder');

        $section = $this->addressesOn($this->previewPage($controller));
        self::assertStringContainsString('/fanatically/images/20.png', $section);
        self::assertStringNotContainsString('/fanatically/images/21.png', $section);
        self::assertStringContainsString('&hellip;and 30 more.', $section);
        self::assertStringNotContainsString('<span class="badge badge-pending">in your Fanatically folder</span>' . "\n", $section);
        self::assertSame(1, substr_count($section, 'in your Fanatically folder</span>'), 'Only in the explanation');
    }

    /**
     * The addresses kept across a whole upload share one budget (1 MB), so thousands
     * of files full of long ones can't push the preview past its own: once it's
     * spent, a file keeps how many it has, and the page says where they are.
     *
     * @runInSeparateProcess
     */
    public function testAnUploadFullOfAddressesKeepsOnlyWhatItsBudgetAllows(): void
    {
        $controller = $this->makeController();
        $files      = [];
        for ($i = 0; $i < 400; $i++) {
            $html = '';
            for ($a = 0; $a < 20; $a++) {
                $html .= '<img src="https://site.net/' . str_pad("f{$i}-a{$a}-", 120, 'x') . '.png">';
            }
            $files["fl{$i}/templates/stats.php"] = $html . '{title}';
        }
        $this->upload($controller, $files);

        $rows = $this->meta()['rows'];
        $kept = 0;
        foreach ($rows as $row) {
            self::assertSame(20, $row['address_count'], 'Every file says how many it has');
            $kept += array_sum(array_map('strlen', array_column($row['addresses'], 'address')));
        }
        self::assertLessThanOrEqual(1024 * 1024, $kept);
        self::assertGreaterThan(1024 * 1024 - 200, $kept, 'The budget is used');
        self::assertCount(20, $rows[0]['addresses']);
        self::assertArrayNotHasKey('addresses_cut', $rows[0]);
        $last = $rows[array_key_last($rows)];
        self::assertSame([], $last['addresses']);
        self::assertTrue($last['addresses_cut']);

        $section = $this->addressesOn($this->previewPage($controller));
        self::assertStringContainsString('Addresses in your templates (400 files)', $section);
        self::assertStringContainsString('20 addresses, not listed here because your ZIP has so many. They\'re in the file itself.', $section);
    }

    /**
     * The review's five cases, through a real upload: an address keeps where it
     * first appears; a CSS comment in a style attribute hides what's in it; an
     * address cut short keeps its folder mark; an attribute's entities are decoded;
     * and a srcset's data: picture isn't read as a file.
     *
     * @runInSeparateProcess
     */
    public function testEachAddressIsReadTheWayABrowserReadsIt(): void
    {
        $controller = $this->makeController();
        $f          = self::F;
        $first      = '<div style="background:url(/fanatically/bg.png)"></div>';
        for ($i = 1; $i <= 20; $i++) {
            $first .= '<img src="img-' . $i . '.png">';
        }
        $comments = '';
        for ($i = 1; $i <= 20; $i++) {
            $comments .= '/* url(old-' . $i . '.png) */ ';
        }
        $long = 'https://site.net/' . str_repeat('very-long-folder-name/', 10) . 'fanatically/images/banner.png';
        $this->upload($controller, [
            $f . 'stats.php'    => $first . '<img src="/fanatically/bg.png">{title}',
            $f . 'members.php'  => '<div style="' . $comments . 'background:url(/fanatically/live.png)">{name}</div>',
            $f . 'rules.php'    => '<img src="' . $long . '"><img src="/fanatically&#47;images/encoded.png">',
            $f . 'kim.php'      => '<img srcset="data:image/gif;base64,R0lGODlhAQABAAAAACw=,AAAA 1x, /fanatically/two.png 2x">',
        ]);

        $rows = [];
        foreach ($this->meta()['rows'] as $row) {
            $rows[$row['source_path']] = $row;
        }
        $stats = $rows[$f . 'stats.php'];
        self::assertSame(['address' => '/fanatically/bg.png', 'folder' => true, 'relative' => false], $stats['addresses'][0]);
        self::assertSame(21, $stats['address_count']);
        self::assertSame([['address' => '/fanatically/live.png', 'folder' => true, 'relative' => false]], $rows[$f . 'members.php']['addresses']);
        self::assertSame([true, true], array_column($rows[$f . 'rules.php']['addresses'], 'folder'));
        self::assertSame('/fanatically/images/encoded.png', $rows[$f . 'rules.php']['addresses'][1]['address']);
        self::assertSame([['address' => '/fanatically/two.png', 'folder' => true, 'relative' => false]], $rows[$f . 'kim.php']['addresses']);

        // The page shows each mark as it was found.
        $section = $this->addressesOn($this->previewPage($controller));
        self::assertSame(5 + 1, substr_count($section, 'in your Fanatically folder</span>'), 'Each of the five has its mark (and the explanation names it once)');
        self::assertStringNotContainsString('old-1.png', $section);
        self::assertStringNotContainsString('R0lGOD', $section);
    }

    /**
     * The review's escaped-quote cases, through a real upload: in style.css and in
     * a page's <style> block, with each kind of quote, a comment after a string
     * with an escaped quote still hides its address, and a live background after a
     * string with an escaped quote and a /* in it is still listed.
     *
     * @runInSeparateProcess
     */
    public function testCssWithEscapedQuotesIsReadTheWayABrowserReadsIt(): void
    {
        $controller = $this->makeController();
        $commented  = ".a::before { content: 'Don\\'t'; }\n/* background: url(/fanatically/unused.png); */\n.b { background: url(/fanatically/live.png); }";
        $hiding     = '.a { content: "\\"/*" } .b { background: url(/fanatically/still-live.png) } /*"*/';
        $this->upload($controller, [
            'fanatically/templates/style.css'          => $commented,
            self::F . 'stats.php'                      => '<style>' . str_replace("'", '"', $hiding) . '</style>{title}',
            self::F . 'members.php'                    => '<style>' . str_replace('"', "'", $hiding) . '</style>{name}',
        ]);

        $found = [];
        foreach ($this->meta()['rows'] as $row) {
            $found[$row['source_path']] = array_column($row['addresses'] ?? [], 'address');
        }
        self::assertSame(['/fanatically/live.png'], $found['fanatically/templates/style.css']);
        self::assertSame(['/fanatically/still-live.png'], $found[self::F . 'stats.php']);
        self::assertSame(['/fanatically/still-live.png'], $found[self::F . 'members.php'], 'With single quotes too');

        $section = $this->addressesOn($this->previewPage($controller));
        self::assertStringNotContainsString('unused.png', $section);
    }

    /**
     * The review's last two cases, through a real upload: a long inline SVG picture
     * doesn't stop the addresses after it, and a backslash before a Windows line
     * break continues the line, folder mark and all.
     *
     * @runInSeparateProcess
     */
    public function testALongPictureAndAContinuedLineDontLoseAnAddress(): void
    {
        $controller = $this->makeController();
        $svg        = 'data:image/svg+xml;utf8,<svg xmlns=\'http://www.w3.org/2000/svg\'>' . str_repeat('<circle cx=\'5\' cy=\'5\' r=\'4\' fill=\'%23ffccdd\'/>', 400) . '</svg>';
        $this->upload($controller, [
            'fanatically/templates/style.css' => '.a { background: url("' . $svg . '") } .b { background: url(/fanatically/live.png) }',
            self::F . 'stats.php'             => "<style>.b { background: url(\"/fanatic\\\r\nally/continued.png\") }</style>{title}",
        ]);

        $rows = [];
        foreach ($this->meta()['rows'] as $row) {
            $rows[$row['source_path']] = $row;
        }
        self::assertGreaterThan(8400, strlen($svg));
        self::assertSame([['address' => '/fanatically/live.png', 'folder' => true, 'relative' => false]], $rows['fanatically/templates/style.css']['addresses']);
        self::assertSame([['address' => '/fanatically/continued.png', 'folder' => true, 'relative' => false]], $rows[self::F . 'stats.php']['addresses']);
    }

    /** The collapsed addresses section of a page, from its summary to its end. */
    private function addressesOn(string $page): string
    {
        $from = strpos($page, '<summary class="chevron-head">Addresses in your templates');
        self::assertNotFalse($from, 'The page lists the addresses');
        $end = strpos($page, '</details>', $from);
        self::assertNotFalse($end);

        return substr($page, $from, $end - $from);
    }
}
