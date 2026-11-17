<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The admin pages hand their scripts data in <script type="application/json">
 * blocks: Reset to Default's texts, for one. A listing's Templates tab puts the
 * owner's saved Global Templates in there, and those can hold anything, including
 * "</script>" (typed, or from a template pack or a template rescue ZIP someone
 * else made). json_encode() leaves that as it is unless told otherwise, and the
 * browser ends the block at the first "</script>": Reset to Default stops working
 * and the rest lands on the page as markup.
 *
 * So every such block is encoded with JSON_HEX_TAG, which writes < and > as
 * < and > (JSON.parse reads them back as they were). The real-database
 * check draws a listing's Templates tab with such a Global Template too
 * (EverydayWorkCheck).
 */
final class JsonScriptBlocksTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function blocks(): array
    {
        $root   = dirname(__DIR__, 2);
        $blocks = [];
        $files  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('#<script type="application/json"[^>]*\bid="([^"]+)"[^>]*>(.*?)</script>#s', $source, $found, PREG_SET_ORDER);
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach ($found as [, $id, $inside]) {
                $blocks[$name . ' #' . $id] = [$name, $inside];
            }
        }
        ksort($blocks);

        return $blocks;
    }

    public function testThePagesThatHaveSuchBlocksAreAllFound(): void
    {
        $files = array_values(array_unique(array_column(self::blocks(), 0)));
        sort($files);

        self::assertSame([
            'templates/admin/addons/rules/edit.php',
            'templates/admin/addons/rules/global.php',
            'templates/admin/collective/templates.php',
            'templates/admin/listings/edit.php',
            'templates/admin/listings/global-templates.php',
        ], $files);
    }

    #[DataProvider('blocks')]
    public function testEveryBlockIsWrittenWithItsTagsEscaped(string $file, string $inside): void
    {
        self::assertStringContainsString('json_encode(', $inside, $file);
        self::assertStringContainsString('JSON_HEX_TAG', $inside, $file . ': a saved text holding </script> would end the block early');
    }

    public function testEscapedTagsCantEndTheBlockAndReadBackTheSame(): void
    {
        $text = '<p>Join!</p></script><img src=x alt="out"><!-- and <script>alert(1)</script> & </SCRIPT >';
        $json = json_encode(['join_form_template' => $text], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

        self::assertIsString($json);
        self::assertStringNotContainsString('<', $json);
        self::assertStringNotContainsString('>', $json);
        self::assertSame(['join_form_template' => $text], json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }
}
