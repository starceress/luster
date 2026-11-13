<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ZipImageIndex;
use PHPUnit\Framework\TestCase;

/**
 * Finding pictures in an uploaded ZIP by their folder: what's kept, what's
 * refused, and when two files make a picture ambiguous.
 */
final class ZipImageIndexTest extends TestCase
{
    private string $dir;

    /** @var list<\ZipArchive> */
    private array $open = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_zipidx_' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ($this->open as $zip) {
            $zip->close();
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * @param array<string, string> $files name → bytes
     * @param (callable(\ZipArchive): void)|null $more
     */
    private function zip(array $files, ?callable $more = null): \ZipArchive
    {
        $path = $this->dir . '/' . uniqid('z', true) . '.zip';
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        if ($more !== null) {
            $more($zip);
        }
        $zip->close();

        $read = new \ZipArchive();
        self::assertTrue($read->open($path) === true);
        $this->open[] = $read;

        return $read;
    }

    private static function nameOf(\ZipArchive $zip, array $hit): ?string
    {
        return $hit['index'] === null ? null : (string) $zip->getNameIndex($hit['index']);
    }

    public function testAPlaceIsFoundWhateverTheZipWasMadeFrom(): void
    {
        $shapes = [
            'the whole site'        => 'mysite/images/listings/moon.png',
            'the images folder'     => 'images/listings/moon.png',
            'what\'s inside images' => 'listings/moon.png',
        ];
        foreach ($shapes as $shape => $entry) {
            $zip = $this->zip([$entry => 'moon']);
            $hit = (new ZipImageIndex($zip))->find(['images/listings/moon.png'], 'moon.png');
            self::assertSame($entry, self::nameOf($zip, $hit), $shape);
        }
    }

    public function testTwoListingsSameNamedCodesStayApart(): void
    {
        $zip   = $this->zip(['images/codes/1/50x50/button.png' => 'one', 'images/codes/2/50x50/button.png' => 'two']);
        $index = new ZipImageIndex($zip);

        self::assertSame('images/codes/1/50x50/button.png', self::nameOf($zip, $index->find(['images/codes/1/50x50/button.png'], 'button.png')));
        self::assertSame('images/codes/2/50x50/button.png', self::nameOf($zip, $index->find(['images/codes/2/50x50/button.png'], 'button.png')));
    }

    public function testABareNameNeverBorrowsAnotherListingsFile(): void
    {
        // An affiliate on listing 1 saved as button.png; only listing 9 has one.
        $zip   = $this->zip(['images/affiliates/9/button.png' => 'nine']);
        $index = new ZipImageIndex($zip);
        $hit   = $index->find(['images/affiliates/1/button.png', 'images/affiliates/0/button.png', 'images/affiliates/button.png', 'images/button.png', 'button.png'], 'button.png');
        self::assertSame('missing', $hit['outcome']);

        // Its own folder wins when it's there.
        $zip   = $this->zip(['images/affiliates/9/button.png' => 'nine', 'images/affiliates/1/button.png' => 'one']);
        $hit   = (new ZipImageIndex($zip))->find(['images/affiliates/1/button.png', 'button.png'], 'button.png');
        self::assertSame('images/affiliates/1/button.png', self::nameOf($zip, $hit));
    }

    public function testALooseFileIsFoundByNameWhenNoPlaceMatched(): void
    {
        $zip = $this->zip(['pictures/button.png' => 'loose', 'images/affiliates/9/button.png' => 'nine']);
        $hit = (new ZipImageIndex($zip))->find(['images/affiliates/1/button.png'], 'button.png');
        self::assertSame('pictures/button.png', self::nameOf($zip, $hit), 'Not inside a Fanatically folder, so it counts');

        $flat = $this->zip(['moon.png' => 'm']);
        self::assertSame('moon.png', self::nameOf($flat, (new ZipImageIndex($flat))->find(['images/listings/moon.png'], 'moon.png')));
    }

    public function testDifferentFilesAtOnePlaceAreAmbiguous(): void
    {
        $zip = $this->zip(['a/images/listings/moon.png' => 'one', 'b/images/listings/moon.png' => 'two']);
        $hit = (new ZipImageIndex($zip))->find(['images/listings/moon.png'], 'moon.png');
        self::assertSame(['index' => null, 'outcome' => 'ambiguous', 'found' => 2], $hit);

        $loose = $this->zip(['a/moon.png' => 'one', 'b/moon.png' => 'two']);
        self::assertSame('ambiguous', (new ZipImageIndex($loose))->find(['images/listings/moon.png'], 'moon.png')['outcome']);
    }

    public function testTheSameFileTwiceIsFine(): void
    {
        $zip = $this->zip(['a/images/listings/moon.png' => 'same', 'b/images/listings/moon.png' => 'same']);
        $hit = (new ZipImageIndex($zip))->find(['images/listings/moon.png'], 'moon.png');
        self::assertSame('found', $hit['outcome']);
        self::assertSame(2, $hit['found']);
    }

    public function testMatchingCrcAndSizeIsntEnoughTheBytesDecide(): void
    {
        $one = str_repeat('A', 60);
        $two = self::withCrc(str_repeat('B', 56), crc32($one));
        self::assertSame(crc32($one), crc32($two), 'Built to share a CRC-32');
        self::assertSame(strlen($one), strlen($two));
        self::assertNotSame($one, $two);

        $zip = $this->zip(['a/images/listings/moon.png' => $one, 'b/images/listings/moon.png' => $two]);
        self::assertSame('ambiguous', (new ZipImageIndex($zip))->find(['images/listings/moon.png'], 'moon.png')['outcome']);
    }

    public function testUnsafeEntriesAreNeverMatched(): void
    {
        $zip = $this->zip([
            'images/listings/notes.txt'       => 'text',
            '__MACOSX/images/listings/a.png'  => 'mac',
            'images/listings/._a.png'         => 'mac',
            'images/listings/big.png'         => str_repeat("\0", 10 * 1024 * 1024 + 1),
        ], static function (\ZipArchive $zip): void {
            $zip->addFromString('images/listings/link.png', '/etc/passwd');
            $zip->setExternalAttributesName('images/listings/link.png', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        });
        $index = new ZipImageIndex($zip);

        self::assertSame(0, $index->pictures, 'Nothing safe in it');
        foreach (['notes.txt', 'a.png', 'big.png', 'link.png'] as $name) {
            self::assertSame('missing', $index->find(['images/listings/' . $name], $name)['outcome'], $name);
        }
    }

    public function testTraversalAndAbsoluteNamesAreRefused(): void
    {
        $path = $this->dir . '/bad.zip';
        file_put_contents($path, self::rawZip(['../x.png' => 'up', '/x.png' => 'root', 'C:/x.png' => 'drive', 'ok/x.png' => 'fine']));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $this->open[] = $zip;

        $index = new ZipImageIndex($zip);
        self::assertSame(1, $index->pictures);
        self::assertSame('ok/x.png', self::nameOf($zip, $index->find(['images/listings/x.png'], 'x.png')));
    }

    public function testAnEncryptedEntryIsRefused(): void
    {
        if (!defined('ZipArchive::EM_AES_256')) {
            self::markTestSkipped('This PHP\'s zip has no encryption.');
        }
        $zip = $this->zip(['images/listings/a.png' => 'secret'], static function (\ZipArchive $zip): void {
            $zip->setEncryptionName('images/listings/a.png', \ZipArchive::EM_AES_256, 'pw');
        });

        self::assertSame(0, (new ZipImageIndex($zip))->pictures);
    }

    public function testAZipItCanOnlyReadPartOfIsntUsedAtAll(): void
    {
        // A second, different moon.png past the limit would make it
        // ambiguous, so nothing is matched from the part that was read either.
        $path = $this->dir . '/many.zip';
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('images/listings/moon.png', 'first');
        for ($i = 1; $i < ZipImageIndex::MAX_ENTRIES; $i++) {
            $zip->addFromString("f{$i}.txt", '');
        }
        $zip->addFromString('b/images/listings/moon.png', 'second');
        $zip->close();
        $read = new \ZipArchive();
        $read->open($path);
        $this->open[] = $read;
        self::assertSame(ZipImageIndex::MAX_ENTRIES + 1, $read->count());

        $index = new ZipImageIndex($read);
        self::assertStringContainsString('more than 20,000 files', (string) $index->unusable);
        self::assertSame(['index' => null, 'outcome' => 'unusable', 'found' => 0], $index->find(['images/listings/moon.png'], 'moon.png'));

        self::assertNull((new ZipImageIndex($this->zip(['a.png' => 'a'])))->unusable);
    }

    public function testADeeplyNestedNameIsRefusedWithoutUsingUpMemory(): void
    {
        // One entry, a small ZIP, a name thousands of folders deep.
        $name = str_repeat('a/', 20000) . 'x.png';
        $zip  = $this->zip([$name => 'deep', 'images/listings/moon.png' => 'moon']);

        $before = memory_get_usage();
        $index  = new ZipImageIndex($zip);
        $grown  = memory_get_usage() - $before;

        self::assertStringContainsString('too long or too many folders deep', (string) $index->unusable);
        self::assertLessThan(1024 * 1024, $grown, 'The index stays small');
        self::assertSame('unusable', $index->find(['images/listings/moon.png'], 'moon.png')['outcome']);
    }

    public function testANestedButSensibleNameIsStillRead(): void
    {
        $name = str_repeat('d/', ZipImageIndex::MAX_DEPTH - 3) . 'images/listings/moon.png';
        $zip  = $this->zip([$name => 'moon']);

        $index = new ZipImageIndex($zip);
        self::assertNull($index->unusable);
        self::assertSame($name, self::nameOf($zip, $index->find(['images/listings/moon.png'], 'moon.png')));
    }

    public function testTooManyLongNamesAltogetherAreRefused(): void
    {
        $path = $this->dir . '/long.zip';
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $folder = str_repeat('n', 240) . '/';
        $count  = intdiv(ZipImageIndex::MAX_INDEX_BYTES, 250) + 10;
        for ($i = 0; $i < $count; $i++) {
            $zip->addFromString($folder . "p{$i}.png", '');
        }
        $zip->close();
        $read = new \ZipArchive();
        $read->open($path);
        $this->open[] = $read;

        self::assertStringContainsString('too long altogether', (string) (new ZipImageIndex($read))->unusable);
    }

    public function testANonPictureWithAHugeNameIsJustIgnored(): void
    {
        $zip   = $this->zip([str_repeat('a/', 5000) . 'notes.txt' => 'x', 'images/listings/moon.png' => 'moon']);
        $index = new ZipImageIndex($zip);

        self::assertNull($index->unusable);
        self::assertSame('found', $index->find(['images/listings/moon.png'], 'moon.png')['outcome']);
    }

    /** $data plus four bytes that make its CRC-32 $target (the reverse-table method). */
    private static function withCrc(string $data, int $target): string
    {
        $table = [];
        $rev   = [];
        for ($i = 0; $i < 256; $i++) {
            $c = $i;
            for ($k = 0; $k < 8; $k++) {
                $c = ($c & 1) ? (($c >> 1) ^ 0xEDB88320) : ($c >> 1);
            }
            $table[$i]     = $c;
            $rev[$c >> 24] = (($c << 8) & 0xFFFFFFFF) ^ $i;
        }
        $fwd = 0xFFFFFFFF;
        foreach (str_split($data) as $ch) {
            $fwd = ($fwd >> 8) ^ $table[($fwd ^ ord($ch)) & 0xFF];
        }
        $bkd = $target ^ 0xFFFFFFFF;
        foreach (array_reverse(str_split(pack('V', $fwd))) as $ch) {
            $bkd = (($bkd << 8) & 0xFFFFFFFF) ^ $rev[$bkd >> 24] ^ ord($ch);
        }

        return $data . pack('V', $bkd);
    }

    /**
     * A stored ZIP built by hand, for names ZipArchive won't write.
     *
     * @param array<string, string> $entries
     */
    private static function rawZip(array $entries): string
    {
        $local   = '';
        $central = '';
        foreach ($entries as $name => $data) {
            $crc    = crc32($data);
            $len    = strlen($data);
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0) . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }

        return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);
    }
}
