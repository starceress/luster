<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Adoption\Controllers\AdoptionAdminController;
use Luster\Controllers\Admin\BulkEmailController;
use Luster\Core\Config;
use Luster\Repositories\EmailTemplateRepo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * {listing_type} in an email (listing wording plan, L2, S7): every builder and every
 * sender that fills it by hand gives the word fans read ("fanlisting", "clique"...,
 * "listing" for Other), and the previews get that same word, so a preview and the
 * email it shows never differ.
 */
final class ListingTypeTokenParityTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function types(): array
    {
        return [
            'a fanlisting'   => ['listing', 'fanlisting'],
            'a clique'       => ['clique', 'clique'],
            'Other'          => ['other', 'listing'],
            'nothing passed' => ['', 'fanlisting'],
        ];
    }

    #[DataProvider('types')]
    public function testEveryBuilderGivesTheSameWord(string $type, string $word): void
    {
        $builds = [
            'join and update' => EmailTemplateRepo::buildTokens(listingName: 'Moon', listingUrl: 'https://fans.test/', siteName: 'Site', listingType: $type),
            'affiliates'      => EmailTemplateRepo::buildAffiliateTokens(listingName: 'Moon', listingUrl: 'https://fans.test/', siteName: 'Site', listingType: $type),
            'adoption'        => EmailTemplateRepo::buildAdoptionTokens(listingType: $type),
            'KIM'             => EmailTemplateRepo::buildKimTokens(listingType: $type),
        ];
        foreach ($builds as $name => $tokens) {
            self::assertSame($word, $tokens['{listing_type}'], $name);
        }
    }

    public function testABuilderCalledWithoutATypeSaysFanlisting(): void
    {
        $builds = [
            'join and update' => EmailTemplateRepo::buildTokens('Moon', 'https://fans.test/', 'Site'),
            'affiliates'      => EmailTemplateRepo::buildAffiliateTokens('Moon', 'https://fans.test/', 'Site'),
            'adoption'        => EmailTemplateRepo::buildAdoptionTokens(),
            'KIM'             => EmailTemplateRepo::buildKimTokens(),
        ];
        foreach ($builds as $name => $tokens) {
            self::assertSame('fanlisting', $tokens['{listing_type}'], $name);
        }
    }

    #[DataProvider('types')]
    public function testTheSendersThatFillItByHandGiveTheSameWord(string $type, string $word): void
    {
        $bulk = new ReflectionMethod(BulkEmailController::class, 'applyTokens');
        $recipient = [
            'name' => 'Fan', 'email' => 'fan@fans.test', 'url' => '', 'country' => '',
            'listing_title' => 'Moon', 'listing_subject' => 'The Moon', 'listing_type' => $type,
            'listing_url' => 'https://fans.test/', 'listing_email' => '',
        ];
        self::assertSame(
            "a {$word}",
            $bulk->invoke((new ReflectionClass(BulkEmailController::class))->newInstanceWithoutConstructor(), 'a {listing_type}', $recipient, 'Site', 'Owner', 'owner@fans.test'),
            'Bulk Email',
        );

        $adoption = new ReflectionMethod(AdoptionAdminController::class, 'applyAdoptionTokens');
        self::assertSame(
            "a {$word}",
            $adoption->invoke((new ReflectionClass(AdoptionAdminController::class))->newInstanceWithoutConstructor(), 'a {listing_type}', [], null, $this->config(), $type),
            'adoption emails',
        );
    }

    /**
     * Every read of a listing's type key turns it into the public word on the same
     * line, or hands it to something that does: a builder's listingType argument, or
     * one of the three methods tested above and in PageDataEmbedTest. A new read that
     * sent the key itself ("listing" for a fanlisting) would fail here.
     */
    public function testEveryTypeReadEndsUpAsThePublicWord(): void
    {
        $handedOn = [
            'src/Addons/Adoption/Controllers/AdoptionAdminController.php' => 'applyAdoptionTokens(',
            'src/Controllers/Admin/BulkEmailController.php'                => "'listing_type'     => \$listingType",
            'src/Support/PageData.php'                                     => "'type'        =>",
        ];
        $root  = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        $reads = 0;
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path  = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $lines = file($file->getPathname());
            foreach ($lines as $i => $line) {
                if (!str_contains($line, '->getPublicListingType(')) {
                    continue;
                }
                $reads++;
                $here = $line . ($lines[$i - 1] ?? '');
                if (str_contains($line, 'ListingTypeWords::publicWord(') || preg_match('/listingType\s*:/', $here) === 1) {
                    continue;
                }
                self::assertArrayHasKey($path, $handedOn, "{$path}:" . ($i + 1) . ' reads the type key but never turns it into the word fans read');
                self::assertStringContainsString($handedOn[$path], (string) file_get_contents($file->getPathname()), $path);
            }
        }
        self::assertGreaterThan(20, $reads, 'The scan found the reads');
    }

    public function testThePreviewsFallBackToFanlisting(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/admin.js');
        preg_match_all('/(?:listing_type|listingType|selType)\b[^\n]*?\|\|\s*\'([^\']*)\'/', $js, $m);

        self::assertNotEmpty($m[1]);
        foreach ($m[1] as $fallback) {
            self::assertSame('fanlisting', $fallback);
        }
        // The affiliate composer gives no type (its emails don't fill the token), and its
        // Preview leaves {listing_type} as typed, as the email does.
        self::assertStringContainsString("previewData.dataset.listingType === undefined ? '{listing_type}'", $js);
        self::assertStringNotContainsString('data-listing-type', (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/affiliates/email.php'));
    }

    /**
     * Every email composer hands its Preview the listing's type word, so none falls back
     * to "fanlisting" for a clique. ComposerPreviewTypeTest opens four of them for real;
     * this keeps a new composer from leaving the word out. Affiliate emails aren't about
     * one of your listings, so that composer has none.
     */
    public function testEveryComposerHandsItsPreviewTheType(): void
    {
        $root  = dirname(__DIR__, 2) . '/templates/admin';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $seen  = [];
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
            $html = (string) file_get_contents((string) $file);
            if (!preg_match('/\sid="(?:preview-modal|es-preview-data|et-preview-data)"/', $html) || $path === 'affiliates/email.php') {
                continue;
            }
            $seen[] = $path;
            // The tag's own attributes, which have ">" in their PHP: up to the next "<"
            // that doesn't start PHP.
            self::assertMatchesRegularExpression('/<div\s(?:[^<]|<\?=)*?\bid="(?:preview-modal|es-preview-data|et-preview-data)"(?:[^<]|<\?=)*?\sdata-listing-type="<\?= View::e\(/', $html, $path);
        }

        self::assertGreaterThanOrEqual(8, count($seen), implode(', ', $seen));
    }

    private function config(): Config
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_test_cfg_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return [];');
        $config = new Config($path);
        unlink($path);

        return $config;
    }
}
