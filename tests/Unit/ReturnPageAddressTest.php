<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\ReturnPageAddress;
use PHPUnit\Framework\TestCase;

/**
 * Reset and verification emails carry a real token, and a return address comes
 * from the request. Whatever it says, the link has to stay on the configured site.
 */
final class ReturnPageAddressTest extends TestCase
{
    private const SITE = 'https://example.com/gaia';

    /**
     * @dataProvider usable
     */
    public function testAPageKeepsOnlyItsPathAndQuery(string $returnTo, string $expected): void
    {
        self::assertSame($expected, ReturnPageAddress::forEmail($returnTo, self::SITE));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function usable(): array
    {
        return [
            'an ordinary page'        => ['/gaia/kim-reset.php', 'https://example.com/gaia/kim-reset.php'],
            'keeps the query'         => ['/gaia/index.php?page=kim', 'https://example.com/gaia/index.php?page=kim'],
            'another domain'          => ['https://elsewhere.example/gaia/kim-reset.php', 'https://example.com/gaia/kim-reset.php'],
            'no scheme, other domain' => ['//elsewhere.example/gaia/kim-reset.php', 'https://example.com/gaia/kim-reset.php'],
            'a made-up scheme'        => ['x:/gaia/kim-reset.php', 'https://example.com/gaia/kim-reset.php'],
            'a bare filename'         => ['kim-reset.php', 'https://example.com/gaia/kim-reset.php'],
        ];
    }

    /**
     * @dataProvider unusable
     */
    public function testAnAddressThatIsNotAPageGivesNothing(string $returnTo): void
    {
        self::assertSame('', ReturnPageAddress::forEmail($returnTo, self::SITE));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusable(): array
    {
        return [
            'nothing'                  => [''],
            'no path at all'           => ['https://evil.test'],
            'x:https, full URL path'   => ['x:https://evil.test/reset.php'],
            'x:http, full URL path'    => ['x:http://evil.test/reset.php'],
            'mixed case'               => ['X:HTTPS://evil.test/reset.php'],
            'a scheme inside the path' => ['/x/https://evil.test/reset.php'],
            'a backslash'              => ['/\\evil.test/reset.php'],
            'a line break'             => ["/gaia/kim-reset.php\r\nBcc: someone@evil.test"],
            'a space'                  => ['/gaia/kim reset.php'],
        ];
    }

    /**
     * @dataProvider hostile
     */
    public function testWhateverComesInTheLinkNeverLeavesTheSite(string $returnTo): void
    {
        $address = ReturnPageAddress::forEmail($returnTo, self::SITE);

        self::assertTrue(
            $address === '' || (str_starts_with($address, 'https://example.com/') && parse_url($address, PHP_URL_HOST) === 'example.com'),
            'got: ' . $address,
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostile(): array
    {
        return [
            'x:https'        => ['x:https://evil.test/reset.php'],
            'x:http'         => ['x:http://evil.test/reset.php'],
            'absolute form'  => ['http://evil.test/reset.php'],
            'protocol free'  => ['//evil.test/reset.php'],
            'triple slash'   => ['///evil.test/reset.php'],
            'userinfo'       => ['//example.com@evil.test/reset.php'],
            'at sign path'   => ['@evil.test/reset.php'],
            'single slash'   => ['x:https:/evil.test/reset.php'],
            'javascript'     => ['javascript:alert(1)'],
            'in the query'   => ['/gaia/page.php?next=https://evil.test/'],
        ];
    }

    public function testThePortIsKept(): void
    {
        self::assertSame('http://example.com:8080/a.php', ReturnPageAddress::forEmail('/a.php', 'http://example.com:8080/gaia'));
    }

    public function testOriginOf(): void
    {
        self::assertSame('https://example.com', ReturnPageAddress::originOf('https://example.com/gaia'));
        self::assertSame('http://example.com:8080', ReturnPageAddress::originOf('http://example.com:8080/'));
        self::assertNull(ReturnPageAddress::originOf('not a url'));
    }
}
