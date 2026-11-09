<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The Collective Update email carries a real token. Its link used to be the embed's
 * return address as it stood: a path with no domain, or whatever a crafted request
 * put there. Runs the real controller and reads the mail that went out.
 */
final class CollectiveUpdateVerifyLinkTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN = ['listing' => 1, 'email' => 'a@x.test', 'name' => 'Fan A', 'password' => 'a-password-1'];

    /** @return array<string, mixed> */
    private static function requestFrom(string $returnTo): array
    {
        return ['layout' => 'owned', 'members' => [self::FAN], 'steps' => [['do' => 'collective_request', 'return_to' => $returnTo]]];
    }

    public function testTheEmailedLinkIsAFullAddressOnThisSite(): void
    {
        $results = $this->runScenarios([
            'from a page'     => self::requestFrom('/gaia/update.php'),
            'with a query'    => self::requestFrom('/gaia/index.php?page=update'),
            'another domain'  => self::requestFrom('http://evil.test/gaia/update.php'),
        ]);

        foreach ($results as $why => $r) {
            self::assertNull($r['error'], $why);
            self::assertStringNotContainsString('evil.test', $r['mail'], $why);
        }
        self::assertStringContainsString('https://fans.test/gaia/update.php?_luster_cu_token=', $results['from a page']['mail']);
        self::assertStringContainsString('https://fans.test/gaia/index.php?page=update&_luster_cu_token=', $results['with a query']['mail']);
        self::assertStringContainsString('https://fans.test/gaia/update.php?_luster_cu_token=', $results['another domain']['mail']);
    }

    public function testAnAddressThatIsNotAPageSendsNothing(): void
    {
        $results = $this->runScenarios([
            'x:https' => self::requestFrom('x:https://evil.test/update.php'),
            'x:http'  => self::requestFrom('x:http://evil.test/update.php'),
        ]);

        foreach ($results as $why => $r) {
            self::assertNull($r['error'], $why);
            self::assertSame('', $r['mail'], $why . ': there is no saved page to fall back on');
            self::assertSame([], $r['collective_tokens'], $why . ': and no token left waiting');
        }
    }
}
