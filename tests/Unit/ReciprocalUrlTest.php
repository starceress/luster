<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Support\ReciprocalUrl;
use PHPUnit\Framework\TestCase;

/**
 * The Link Checker looks for the saved Reciprocal URL, or else the Website Public
 * URL (what affiliates link to), and only falls back to Luster's own address when
 * neither is set.
 */
final class ReciprocalUrlTest extends TestCase
{
    public function testASavedReciprocalUrlWins(): void
    {
        $config = $this->config(['reciprocal_url' => 'https://fans.test/links/', 'site_url' => 'https://fans.test', 'app_url' => 'https://fans.test/luster/public']);

        self::assertSame('https://fans.test/links', ReciprocalUrl::resolve($config));
        self::assertSame('https://fans.test', ReciprocalUrl::fallback($config));
    }

    public function testWithNoneSavedItIsTheWebsitePublicUrlNotLustersOwnAddress(): void
    {
        $config = $this->config(['reciprocal_url' => '', 'site_url' => 'https://fans.test/', 'app_url' => 'https://fans.test/luster/public']);

        self::assertSame('https://fans.test', ReciprocalUrl::resolve($config));
        self::assertSame('https://fans.test', ReciprocalUrl::fallback($config));
    }

    public function testLustersOwnAddressIsOnlyUsedWithNoWebsitePublicUrl(): void
    {
        $config = $this->config(['site_url' => '  ', 'app_url' => 'https://fans.test/luster/public/']);

        self::assertSame('https://fans.test/luster/public', ReciprocalUrl::resolve($config));
    }

    public function testNothingSetIsBlank(): void
    {
        self::assertSame('', ReciprocalUrl::resolve($this->config([])));
    }

    /** Saving the box as it was shown stores nothing, so it keeps following the Website Public URL. */
    public function testSavingTheShownDefaultStoresBlank(): void
    {
        $https = $this->config(['site_url' => 'https://fans.test']);
        self::assertSame('', ReciprocalUrl::toSave(' https://fans.test/ ', $https));
        self::assertSame('https://fans.test/links', ReciprocalUrl::toSave('https://fans.test/links/', $https));

        // An http:// Website Public URL (the installer allows one) is compared as posted,
        // before the controller's http -> https change, so it still counts as unchanged.
        $http = $this->config(['site_url' => 'http://fans.test', 'app_url' => 'http://fans.test/luster/public']);
        self::assertSame('', ReciprocalUrl::toSave('http://fans.test', $http));
        self::assertSame('https://fans.test', ReciprocalUrl::toSave('https://fans.test', $http), 'typing https:// is a real choice');

        // Nothing posted, or something that isn't text, is blank as well.
        self::assertSame('', ReciprocalUrl::toSave('', $https));
        self::assertSame('', ReciprocalUrl::toSave(null, $https));
    }

    /** @param array<string, mixed> $values */
    private function config(array $values): Config
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_reciprocal_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export($values, true) . ';');
        $config = new Config($path);
        unlink($path);
        return $config;
    }
}
