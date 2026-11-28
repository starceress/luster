<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\TemplateRescueReportText;
use PHPUnit\Framework\TestCase;

/**
 * How a template import's kept row names a file Luster couldn't read
 * (TemplateRescueReportText::rejectedLabel()): a name the ZIP reader calls safe as
 * it is, any other by its file name only, never the folders above it or a host.
 */
final class TemplateRescueRejectedLabelTest extends TestCase
{
    private static function label(string $path): string
    {
        return (string) (new \ReflectionMethod(TemplateRescueReportText::class, 'rejectedLabel'))->invoke(null, $path);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function names(): array
    {
        return [
            'a safe name, refused for its size' => ['moon/templates/stats.php', 'moon/templates/stats.php'],
            'a full Unix path'                  => ['/home/private-account/moon/templates/join.php', "\u{2026}/join.php"],
            'a Windows drive'                   => ['C:\\Users\\private-account\\templates\\join.php', "\u{2026}/join.php"],
            'a Windows drive, forward slashes'  => ['C:/Users/private-account/templates/join.php', "\u{2026}/join.php"],
            'a network share'                   => ['\\\\private-server\\share\\templates\\join.php', "\u{2026}/join.php"],
            'a share written with slashes'      => ['//private-server/private-share/templates/join.php', "\u{2026}/join.php"],
            'a web address'                     => ['https://private-source.example/private-folder/templates/join.php', "\u{2026}/join.php"],
            'an address with a login'           => ['https://user:secret@private-source.example/templates/join.php', "\u{2026}/join.php"],
            'a file address'                    => ['file:///private-root/templates/join.php', "\u{2026}/join.php"],
            'climbing out'                      => ['../../private-account/templates/join.php', "\u{2026}/join.php"],
            'a hidden part'                     => ['.private/templates/join.php', "\u{2026}/join.php"],
            'a host and nothing after it'       => ['https://private-host.example', "a file whose name Luster doesn't show"],
            'a colon in the last part'          => ['/https:user:secret@private-host.example', "a file whose name Luster doesn't show"],
            'an "@" in the last part'           => ['/home/user@private-host.example', "a file whose name Luster doesn't show"],
            'only dots and slashes'             => ['/../.', "a file whose name Luster doesn't show"],
        ];
    }

    /** @dataProvider names */
    public function testARefusedNameIsShownSafely(string $path, string $label): void
    {
        self::assertSame($label, self::label($path));
    }
}
