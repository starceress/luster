<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimPageLink;
use PHPUnit\Framework\TestCase;

/**
 * The links on the KIM pages. These used to keep only the domain of the Website
 * Public URL, so a collective in a subfolder got links to pages that don't exist.
 */
final class KimPageLinkTest extends TestCase
{
    public function testASavedPageKeepsTheFolderOfTheWebsiteUrl(): void
    {
        self::assertSame(
            'https://example.com/gaia/kim-update.php',
            KimPageLink::to('kim-update.php', 'https://example.com/gaia', 'kim-update.php'),
        );
    }

    public function testASavedPageWorksOnAWebsiteUrlWithNoFolder(): void
    {
        self::assertSame(
            'https://example.com/my-update.php',
            KimPageLink::to('my-update.php', 'https://example.com/', 'kim-update.php'),
        );
    }

    public function testAPathIncludingTheFolderWorksOnAHomepageWebsiteUrl(): void
    {
        self::assertSame(
            'https://example.com/gaia/kim-update.php',
            KimPageLink::to('gaia/kim-update.php', 'https://example.com', 'kim-update.php'),
        );
    }

    public function testAPathFromTheDomainDoesNotGetTheFolderTwice(): void
    {
        self::assertSame(
            'https://example.com/gaia/kim-update.php',
            KimPageLink::to('/gaia/kim-update.php', 'https://example.com/gaia', 'kim-update.php'),
        );
    }

    public function testAPathFromTheDomainKeepsThePort(): void
    {
        self::assertSame(
            'http://example.com:8080/gaia/kim-update.php',
            KimPageLink::to('/gaia/kim-update.php', 'http://example.com:8080/gaia'),
        );
    }

    /**
     * @dataProvider everyKindOfSavedPage
     */
    public function testEmailsFollowTheSameRuleAsPageLinks(string $saved, string $siteUrl, string $expected): void
    {
        self::assertSame($expected, KimPageLink::address($saved, $siteUrl));
        self::assertSame($expected, KimPageLink::to($saved, $siteUrl));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function everyKindOfSavedPage(): array
    {
        return [
            'filename under a folder'    => ['kim-reset.php', 'https://example.com/gaia', 'https://example.com/gaia/kim-reset.php'],
            'filename, no folder'        => ['kim-reset.php', 'https://example.com', 'https://example.com/kim-reset.php'],
            'path with the folder'       => ['gaia/kim-reset.php', 'https://example.com', 'https://example.com/gaia/kim-reset.php'],
            'from the domain, folder'    => ['/gaia/kim-reset.php', 'https://example.com/gaia', 'https://example.com/gaia/kim-reset.php'],
            'from the domain, no folder' => ['/gaia/kim-reset.php', 'https://example.com', 'https://example.com/gaia/kim-reset.php'],
            'full address'               => ['https://elsewhere.example/kim-reset.php', 'https://example.com/gaia', 'https://elsewhere.example/kim-reset.php'],
        ];
    }

    /**
     * @dataProvider kimControllers
     */
    public function testEveryKimControllerUsesTheSameRule(string $file): void
    {
        $controller = (string) file_get_contents(dirname(__DIR__, 2) . '/src/' . $file);

        self::assertStringContainsString('KimPageLink::address(', $controller);
        self::assertStringNotContainsString('CollectiveFormUrlResolver', $controller);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function kimControllers(): array
    {
        return [
            'signup'   => ['Addons/Kim/Controllers/KimSignupController.php'],
            'update'   => ['Addons/Kim/Controllers/KimUpdateController.php'],
            'reset'    => ['Addons/Kim/Controllers/KimResetController.php'],
            'approval' => ['Support/ApprovalEmails.php'],
        ];
    }

    public function testAFullAddressIsUsedAsItIs(): void
    {
        self::assertSame(
            'https://example.com/gaia/kim/update.php',
            KimPageLink::to('https://example.com/gaia/kim/update.php', 'https://example.com', 'kim-update.php'),
        );
    }

    /**
     * @dataProvider nothingSaved
     */
    public function testWithNothingSavedTheLinkIsABareFilename(?string $saved): void
    {
        // A bare filename stays next to the page the visitor is on.
        self::assertSame('kim-update.php', KimPageLink::to($saved, 'https://example.com', 'kim-update.php'));
    }

    /**
     * @dataProvider nothingSaved
     */
    public function testWithNothingSavedAndNoUsualFilenameThereIsNoLink(?string $saved): void
    {
        self::assertNull(KimPageLink::to($saved, 'https://example.com'));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function nothingSaved(): array
    {
        return ['null' => [null], 'empty' => [''], 'spaces' => ['   ']];
    }

    /**
     * @dataProvider kimEmbeds
     */
    public function testEveryKimEmbedBuildsItsLinksThisWay(string $file): void
    {
        // The embeds boot from the live config, so they can't be run from here.
        $embed = (string) file_get_contents(dirname(__DIR__, 2) . '/public/embed/' . $file);

        self::assertStringContainsString('KimPageLink::to(', $embed);
        self::assertStringNotContainsString('parse_url(', $embed, 'splitting up the Website Public URL is what lost the folder');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function kimEmbeds(): array
    {
        return [
            'signup' => ['kim-signup.php'],
            'update' => ['kim-update.php'],
            'reset'  => ['kim-reset.php'],
            'list'   => ['kim-list.php'],
        ];
    }
}
