<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\PictureLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How an import's results name a picture an old script saved (PictureLabel): a web
 * address without its login, query or fragment, a full server path as just its file
 * name, and a relative path as it is.
 */
final class PictureLabelTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function labels(): array
    {
        return [
            'a relative path'             => ['images/listings/moon.png', 'images/listings/moon.png'],
            'a bare name'                 => ['moon.png', 'moon.png'],
            'spaces around it'            => ["  images/moon.png \n", 'images/moon.png'],
            'a plain address'             => ['https://example.com/images/moon.png', 'https://example.com/images/moon.png'],
            'an address with a login'     => ['https://user:secret@example.com:8080/images/moon.png?token=t#x', 'https://example.com:8080/images/moon.png'],
            'an address with no path'     => ['http://user@example.com', 'http://example.com'],
            'capitals in the scheme'      => ['HTTPS://example.com/moon.png', 'https://example.com/moon.png'],
            'protocol-relative'           => ['//user:secret@example.com/moon.png?t=1', '//example.com/moon.png'],
            'a Unix path'                 => ['/home/someone/public_html/moon.png', '…/moon.png'],
            'a Windows path'              => ['D:\\sites\\fan\\moon.png', '…/moon.png'],
            'a Windows path, slashes'     => ['d:/sites/fan/moon.png', '…/moon.png'],
            'a network share'             => ['\\\\server\\share\\moon.png', '…/moon.png'],
            'climbing out'                => ['images/../../../etc/moon.png', '…/moon.png'],
            'climbing out, backslashes'   => ['..\\private\\moon.png', '…/moon.png'],
            'a file:// address'           => ['file:///var/www/moon.png', '…/moon.png'],
            'a file:// address with a host' => ['file://private-server/home/private-account/moon.png', '…/moon.png'],
            'FILE:// in capitals'         => ['FILE://server/share/moon.png', '…/moon.png'],
            'a folder name with dots'     => ['images/v1..2/moon.png', 'images/v1..2/moon.png'],
            // Addresses parse_url() can't read keep nothing of their login, query or fragment.
            'a port that isn\'t one'      => ['https://img-user:img-secret@example.com:99999?token=private-token', 'a web address, …'],
            'a bad port, then a path'     => ['https://img-user:img-secret@example.com:99999/moon.png?token=private-token', 'a web address, …/moon.png'],
            'a port with letters'         => ['https://u:p@example.com:8o/moon.png#frag', 'a web address, …/moon.png'],
            'a host with odd characters'  => ['https://u:p@exa mple.com/moon.png?t=1', 'a web address, …/moon.png'],
            'two @ signs'                 => ['https://us@er:p@ss@example.com/moon.png?t=1', 'https://example.com/moon.png'],
            'no host at all'              => ['https://user:secret@/moon.png?t=1', 'a web address, …/moon.png'],
            'an IPv6 host'                => ['http://u:p@[2001:db8::1]:8080/moon.png?t=1', 'http://[2001:db8::1]:8080/moon.png'],
            'a web path that climbs'      => ['https://cdn.example/a/../../private-account/moon.png', 'https://cdn.example/…/moon.png'],
            'backslashes in an address'   => ['https:\\\\user:secret@example.com\\moon.png?t=1', 'https://example.com/moon.png'],
            'a drive written C://'        => ['C://private-account/moon.png', '…/moon.png'],
            'only a query'                => ['https://example.com?token=private-token', 'https://example.com'],
            // A scheme with no "//" after it.
            'file: with one slash'        => ['file:/home/private-account/moon.png', '…/moon.png'],
            'file: and a drive'           => ['file:C:/private-account/moon.png', '…/moon.png'],
            'https:/ with a login'        => ['https:/img-user:img-secret@example.com/moon.png?token=private-token', 'a web address, …/moon.png'],
            'https: with no slash'        => ['https:img-user:img-secret@example.com?token=private-token', 'a web address, …'],
            'https: and only a host'      => ['https:/img-user:img-secret@example.com/', 'a web address, …'],
            'ftp:/'                       => ['ftp:/user:secret@files.example/codes/moon.png', 'a web address, …/moon.png'],
            'another scheme, then a slash' => ['webcal:/user:secret@example.com/moon.png', 'a web address, …/moon.png'],
            'a data: address'             => ['data:image/png;base64,iVBORw0KGgo=', 'a data: address'],
            'a name with a colon'         => ['moon:2.png', 'moon:2.png'],
        ];
    }

    #[DataProvider('labels')]
    public function testAStoredPictureGetsASafeLabel(string $stored, string $label): void
    {
        self::assertSame($label, PictureLabel::of($stored));
    }

    public function testALongNameComesBackWhole(): void
    {
        // A code's label has to name its exact file: two long names can share their start.
        $name = 'codes/' . str_repeat('a', 240) . '2.png';

        self::assertSame($name, PictureLabel::of($name));
    }
}
