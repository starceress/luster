<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The three places that hand out embed snippets (the Embed Wizard, Collective Code
 * Snippets and Edit Listing's Code Snippets) name them the same way: the form-only
 * Affiliate Application and Code Donation Form snippets say "ONLY", since the Affiliates
 * and Codes snippets already include their forms; and the code to copy has no comments
 * on any of them, as the Embed Wizard's has none.
 */
final class EmbedSnippetCopyTest extends TestCase
{
    private const PAGES = [
        'Embed Wizard'            => 'templates/admin/embed-codes/index.php',
        'Collective Code Snippets' => 'templates/admin/collective/snippets.php',
        'Edit Listing'            => 'templates/admin/listings/edit.php',
    ];

    private static function page(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return array_map(static fn(string $path): array => [$path], self::PAGES);
    }

    /** @dataProvider pages */
    public function testTheFormOnlySnippetsSaySo(string $path): void
    {
        $page = self::page($path);

        self::assertStringContainsString('Affiliate Application ONLY', $page);
        self::assertStringContainsString('Code Donation Form ONLY', $page);
        self::assertStringContainsString('already includes', $page, 'its description says the Affiliates and Codes snippets have the form too');
    }

    /**
     * The rules to read (rules.php) and the rules gate (rules-gate.php) have the same names in
     * the Embed Wizard and in Edit Listing's Code Snippets (Collective Code Snippets has neither:
     * rules belong to a listing). The gate is "ONLY" the agreement step, since the Join Form
     * draws it itself (Join Rules plan, J6), and both pages say so.
     */
    public function testTheRulesSnippetsHaveTheSameNames(): void
    {
        $want = ['rules.php' => 'Rules', 'rules-gate.php' => 'Rules Gate ONLY'];
        foreach (['Embed Wizard', 'Edit Listing'] as $name) {
            $page = self::page(self::PAGES[$name]);
            self::assertStringContainsString('The Join Form already includes it.', $page, "{$name}: the gate's description");
            self::assertStringContainsString('it shows the rules first, and the form once the fan has agreed.', $page, "{$name}: the Join Form's description");
        }

        preg_match_all("/'label'\s*=>\s*'([^']+)',\s*'badge'\s*=>\s*'[^']*',\s*'file'\s*=>\s*'([^']+)'/", self::page(self::PAGES['Embed Wizard']), $items, PREG_SET_ORDER);
        $wizard = [];
        foreach ($items as $item) {
            $wizard[$item[2]] = $item[1];
        }
        self::assertSame($want, array_intersect_key($wizard, $want), 'Embed Wizard');

        preg_match_all("/\\\$snipRow\('[^']*',\s*'([^']+)',(?:(?!\\\$snipRow\().)*?require LUSTER_EMBED \. '\/([a-z-]+\.php)';/s", self::page(self::PAGES['Edit Listing']), $rows, PREG_SET_ORDER);
        $listing = [];
        foreach ($rows as $row) {
            $listing[$row[2]] = $row[1];
        }
        self::assertSame($want, array_intersect_key($listing, $want), 'Edit Listing');

        self::assertStringNotContainsString("'/rules", self::page(self::PAGES['Collective Code Snippets']));
    }

    /** The lines given to $snip() / $snipRow() on the two server-drawn pages: none is a comment or ends with one. */
    public function testNoSnippetCodeHasComments(): void
    {
        foreach (['Collective Code Snippets', 'Edit Listing'] as $name) {
            preg_match_all('/\$snip(?:Row)?\((.*?)\]\)/s', self::page(self::PAGES[$name]), $calls);
            self::assertNotEmpty($calls[1], "{$name}: its snippets were found");
            foreach ($calls[1] as $call) {
                preg_match_all('/^\s*([\'"])(.*)\1,?\s*$/m', $call, $lines);
                foreach ($lines[2] as $line) {
                    self::assertDoesNotMatchRegularExpression('~^//|;\s*//~', $line, "{$name}: {$line}");
                }
            }
        }
    }

    /** The Embed Wizard builds its code in admin.js, with no comment lines either. */
    public function testTheEmbedWizardsCodeHasNoComments(): void
    {
        $js = self::page('public/assets/js/admin.js');
        $start = strpos($js, 'function generateCode(');
        self::assertNotFalse($start);
        $body = substr($js, $start, (int) strpos($js, "lines.push('?>');", $start) - $start);

        preg_match_all("~lines\.(?:push|splice)\([^\n]*~", $body, $pushes);
        self::assertNotEmpty($pushes[0]);
        foreach ($pushes[0] as $push) {
            self::assertDoesNotMatchRegularExpression("~['\"]\s*//|;\s*//[^'\"]*['\"]~", $push, $push);
        }
    }
}
