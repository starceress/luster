<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Tests\Unit\Support\PlacementProbes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the catalog tells an owner besides where tokens work: each profile is the one for
 * its key, and its token Tips, its needs and its modes' Tips show where they should.
 */
final class TemplateCatalogTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function keys(): array
    {
        $keys = TemplateCatalog::keys();
        return array_combine($keys, array_map(static fn(string $key): array => [$key], $keys));
    }

    #[DataProvider('keys')]
    public function testAProfileIsTheOneForItsKey(string $key): void
    {
        self::assertSame($key, TemplateCatalog::profile($key)?->key);
    }

    public function testAKeyTheCatalogDoesntHaveHasNoProfile(): void
    {
        self::assertNull(TemplateCatalog::profile('join_form_template'));
        self::assertNull(TemplateCatalog::profile(''));
    }

    /** @return array<string, array{string, string, string}> each profile's token Tips */
    public static function tokenTips(): array
    {
        $cases = [];
        foreach (TemplateCatalog::keys() as $key) {
            foreach (TemplateCatalog::profile($key)->tokenTips as $token => $tip) {
                $cases["{$key} {$token}"] = [$key, $token, $tip];
            }
        }
        return $cases;
    }

    /** A token Tip shows wherever its token is written, but in a comment. */
    #[DataProvider('tokenTips')]
    public function testATokenTipShowsWhereItsTokenIs(string $key, string $token, string $tip): void
    {
        $profile = TemplateCatalog::profile($key);
        self::assertContains("token_tip {$tip}", self::said($profile, 'x ' . $token));
        self::assertNotContains("token_tip {$tip}", self::said($profile, 'x <!-- ' . $token . ' -->'));
    }

    /**
     * A fan's email address is only for the owner, so it's never on a public page: wherever
     * a profile knows {fan_email}, a Tip says it's always blank.
     */
    public function testFanEmailIsAlwaysSaidToBeBlank(): void
    {
        $knowing = 0;
        foreach (TemplateCatalog::keys() as $key) {
            $profile = TemplateCatalog::profile($key);
            if (!in_array('fan_email', PlacementProbes::names($profile)[0], true)) {
                continue;
            }
            $knowing++;
            $tips = array_filter(self::said($profile, 'x {fan_email}'), static fn(string $line): bool => str_starts_with($line, 'token_tip {fan_email} is always blank'));
            self::assertNotSame([], $tips, $key);
        }
        self::assertGreaterThan(0, $knowing);
    }

    /** @return array<string, array{string, string, string}> each profile's needs: what's said */
    public static function needs(): array
    {
        $cases = [];
        foreach (TemplateCatalog::keys() as $key) {
            foreach (TemplateCatalog::profile($key)->needs as $need) {
                $cases["{$key} {$need->id}"] = [$key, $need->id, $need->message];
            }
        }
        return $cases;
    }

    /**
     * A need is said of a template with nothing it needs, drawn some way the profile has,
     * or with what it needs only in a comment.
     */
    #[DataProvider('needs')]
    public function testANeedIsSaidOfATemplateWithoutIt(string $key, string $id, string $message): void
    {
        $profile   = TemplateCatalog::profile($key);
        $templates = ['x'];
        foreach ($profile->modes as $mode) {
            foreach ($mode->triggers as $loop) {
                $templates[] = 'x {each_' . $loop . '}y{/each_' . $loop . '}';
            }
        }
        foreach ($profile->needs as $need) {
            foreach ($need->anyOf as $token) {
                $closed      = str_starts_with($token, '{each_') ? $token . 'y{/' . substr($token, 1) : $token;
                $templates[] = 'x <!-- ' . $closed . ' -->';
            }
        }
        $said = array_merge(...array_map(static fn(string $template): array => self::said($profile, $template), $templates));
        $as   = array_filter($said, static fn(string $line): bool => str_starts_with($line, "needs:{$id} {$message}"));
        self::assertNotSame([], $as, implode("\n", $said));
    }

    /** @return array<string, array{string, string}> each mode with a Tip */
    public static function modeTips(): array
    {
        $cases = [];
        foreach (TemplateCatalog::keys() as $key) {
            foreach (TemplateCatalog::profile($key)->modes as $mode) {
                if ($mode->tip !== '') {
                    $cases["{$key} {$mode->name}"] = [$key, $mode->name];
                }
            }
        }
        return $cases;
    }

    /** A mode's Tip is said of a template drawn that way. */
    #[DataProvider('modeTips')]
    public function testAModeTipIsSaidOfATemplateDrawnThatWay(string $key, string $name): void
    {
        $profile = TemplateCatalog::profile($key);
        foreach ($profile->modes as $mode) {
            if ($mode->name === $name) {
                $loop     = $mode->triggers[0] ?? null;
                $template = $loop === null ? 'x' : 'x {each_' . $loop . '}y{/each_' . $loop . '}';
                self::assertContains("mode:{$name} {$mode->tip}", self::said($profile, $template));
            }
        }
    }

    /** @return list<string> each finding as "code message" */
    private static function said(TemplateProfile $profile, string $template): array
    {
        return array_map(static fn(Finding $f): string => $f->code . ' ' . $f->message, TemplateChecker::checkProfile($profile, $template));
    }
}
