<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyStockTemplates;
use Luster\Import\ZipTemplateReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Tests for ZipTemplateReader.
 *
 * Creates real temp-file ZIPs via ZipArchive so the whole path, safety and
 * stock-or-edited pipeline runs without mocking anything.
 */
final class ZipTemplateReaderTest extends TestCase
{
    /** @var string[] Temp files to delete in tearDown */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->tempFiles = [];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @param array<string, string> $entries */
    private function makeZip(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lstr_zip_test_');
        $this->tempFiles[] = $path;

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString((string) $name, $content);
        }
        $zip->close();

        return $path;
    }

    /** @param array<string, string> $entries */
    private function readZip(array $entries): ZipTemplateReader
    {
        $reader = new ZipTemplateReader();
        $reader->read($this->makeZip($entries));

        return $reader;
    }

    /**
     * The entry at $path, or a failure.
     *
     * @return array<string, mixed>
     */
    private static function entry(ZipTemplateReader $reader, string $path): array
    {
        foreach ($reader->getEntries() as $entry) {
            if ($entry['path'] === $path) {
                return $entry;
            }
        }
        self::fail('No entry for ' . $path . '; found: ' . implode(', ', array_column($reader->getEntries(), 'path')));
    }

    /** @return list<string> */
    private static function paths(ZipTemplateReader $reader): array
    {
        $paths = array_column($reader->getEntries(), 'path');
        sort($paths);

        return $paths;
    }

    // -----------------------------------------------------------------------
    // What each file is
    // -----------------------------------------------------------------------

    public function testReadsASiteWideDisplayTemplate(): void
    {
        $reader = $this->readZip(['templates/display/stats.php' => '<p>{member_count}</p>']);

        self::assertNull($reader->getParseError());
        self::assertSame('', $reader->getInstallRoot());
        $entry = self::entry($reader, 'templates/display/stats.php');
        self::assertSame('display', $entry['category']);
        self::assertSame('stats.php', $entry['kind']);
        self::assertSame(ZipTemplateReader::LEVEL_SITE, $entry['level']);
        self::assertNull($entry['folder']);
        self::assertTrue($entry['known']);
        self::assertSame('<p>{member_count}</p>', $entry['content']);
        self::assertSame(hash('sha256', '<p>{member_count}</p>'), $entry['sha256']);
    }

    public function testReadsAnEmail(): void
    {
        $entry = self::entry($this->readZip(['templates/email/join.txt' => 'Hello {name}']), 'templates/email/join.txt');

        self::assertSame('email', $entry['category']);
        self::assertSame('join.txt', $entry['kind']);
        self::assertSame(ZipTemplateReader::LEVEL_SITE, $entry['level']);
    }

    public function testFindsTheFanaticallyFolderAtAnyDepthAndKeepsFullPaths(): void
    {
        $reader = $this->readZip([
            'backup/public_html/fanatically/templates/display/stats.php' => '<p>stats</p>',
            'backup/public_html/fanatically/templates/email/join.txt'    => 'Hello',
        ]);

        self::assertNull($reader->getParseError());
        self::assertSame('backup/public_html/fanatically', $reader->getInstallRoot());
        self::assertSame([
            'backup/public_html/fanatically/templates/display/stats.php',
            'backup/public_html/fanatically/templates/email/join.txt',
        ], self::paths($reader));
    }

    public function testTwoFanaticallyFoldersAreRefusedByName(): void
    {
        $reader = new ZipTemplateReader();
        $ok     = $reader->read($this->makeZip([
            'fanatically/templates/display/stats.php'     => '<p>a</p>',
            'fanatically-old/templates/email/join.txt'    => 'Hello',
        ]));

        self::assertFalse($ok);
        self::assertStringContainsString('more than one Fanatically folder', (string) $reader->getParseError());
        self::assertStringContainsString('fanatically, fanatically-old', (string) $reader->getParseError());
        self::assertSame([], $reader->getEntries());
    }

    public function testAnotherScriptsTemplatesFolderIsNeitherAnInstallNorAListing(): void
    {
        $reader = $this->readZip([
            'fanatically/templates/display/stats.php' => '<p>stats</p>',
            'blog/templates/email/welcome.txt'        => 'Welcome',
            'blog/theme/templates/page.php'           => '<?php the_content();',
        ]);

        self::assertNull($reader->getParseError());
        self::assertSame('fanatically', $reader->getInstallRoot());
        self::assertSame(['fanatically/templates/display/stats.php'], self::paths($reader));
        self::assertSame([], $reader->getRejected());
    }

    public function testAListingFolderAtAnyDepthKeepsItsWholeFolderPath(): void
    {
        $reader = $this->readZip([
            'fanatically/templates/display/stats.php'  => '<p>site</p>',
            'public_html/fl/moon/templates/stats.php'  => '<p>moon</p>',
            'fanatically/star/templates/join.php'      => '<p>star</p>',
        ]);

        $moon = self::entry($reader, 'public_html/fl/moon/templates/stats.php');
        self::assertSame(ZipTemplateReader::LEVEL_LISTING, $moon['level']);
        self::assertSame('public_html/fl/moon', $moon['folder']);
        self::assertSame('stats.php', $moon['kind']);
        self::assertTrue($moon['known']);

        // A fanlisting folder inside the Fanatically folder is still a fanlisting folder.
        $star = self::entry($reader, 'fanatically/star/templates/join.php');
        self::assertSame(ZipTemplateReader::LEVEL_LISTING, $star['level']);
        self::assertSame('fanatically/star', $star['folder']);
    }

    public function testAListingFolderWorksWithNoFanaticallyFolder(): void
    {
        $reader = $this->readZip(['moon/templates/stats.php' => '<p>moon</p>']);

        self::assertNull($reader->getParseError());
        self::assertNull($reader->getInstallRoot());
        self::assertSame('moon', self::entry($reader, 'moon/templates/stats.php')['folder']);
    }

    public function testTheInstallsOwnTemplatesFolderIsNotAListingFolder(): void
    {
        $reader = $this->readZip([
            'fanatically/templates/display/stats.php' => '<p>site</p>',
            'fanatically/templates/stats.php'         => '<p>where?</p>',
        ]);

        $entry = self::entry($reader, 'fanatically/templates/stats.php');
        self::assertFalse($entry['known']);
        self::assertTrue($entry['unused'], 'Fanatically reads its templates from templates/display/, never from here');
        self::assertStringContainsString('so this copy wasn\'t used', (string) $entry['note']);
    }

    public function testATemplatesFolderAtTheTopWithNoFolderAroundItIsListed(): void
    {
        $entry = self::entry($this->readZip(['templates/stats.php' => '<p>?</p>']), 'templates/stats.php');

        self::assertFalse($entry['known']);
        self::assertStringContainsString('Zip the fanlisting\'s folder itself', (string) $entry['note']);
    }

    public function testACollectivePageInAListingFolderIsListedAsNeverUsed(): void
    {
        $entry = self::entry($this->readZip(['moon/templates/joined.php' => '<p>j</p>']), 'moon/templates/joined.php');

        self::assertFalse($entry['known']);
        self::assertStringContainsString('never reads joined.php from a fanlisting', (string) $entry['note']);
    }

    public function testUnknownNamesAreListedNeverDropped(): void
    {
        $reader = $this->readZip([
            'templates/display/stats.php'        => '<p>s</p>',
            'templates/display/owned-listing.php' => '<p>made by the owner</p>',
            'templates/email/custom.txt'          => 'Hi',
        ]);

        foreach (['templates/display/owned-listing.php', 'templates/email/custom.txt'] as $path) {
            $entry = self::entry($reader, $path);
            self::assertFalse($entry['known'], $path);
            self::assertStringContainsString('Luster doesn\'t know this', (string) $entry['note'], $path);
            self::assertSame(FanaticallyStockTemplates::UNKNOWN, $entry['state'], $path);
        }
    }

    public function testRecognisesTheNewer123Names(): void
    {
        $reader = $this->readZip([
            'templates/display/owned-listings-past.php'   => '<p>past</p>',
            'templates/display/collective-affiliates.php' => '<p>ca</p>',
            'templates/display/collective-joined.php'     => '<p>cj</p>',
            'templates/display/collective-stats.php'      => '<p>cs</p>',
            'templates/email/admin-member-update.txt'     => 'Updated',
        ]);

        $past = self::entry($reader, 'templates/display/owned-listings-past.php');
        self::assertSame([true, ZipTemplateReader::LEVEL_SITE], [$past['known'], $past['level']]);

        $affiliates = self::entry($reader, 'templates/display/collective-affiliates.php');
        self::assertSame(ZipTemplateReader::LEVEL_COLLECTIVE, $affiliates['level']);
        self::assertSame('affiliates.php', $affiliates['kind']);

        // Fanatically looks for collective-<name> for any page shown without a listing.
        $joined = self::entry($reader, 'templates/display/collective-joined.php');
        self::assertSame([ZipTemplateReader::LEVEL_COLLECTIVE, 'joined.php'], [$joined['level'], $joined['kind']]);

        // collective-stats.php is a template of its own, not a version of stats.php.
        $stats = self::entry($reader, 'templates/display/collective-stats.php');
        self::assertSame([ZipTemplateReader::LEVEL_SITE, 'collective-stats.php'], [$stats['level'], $stats['kind']]);

        self::assertTrue(self::entry($reader, 'templates/email/admin-member-update.txt')['known']);
    }

    // -----------------------------------------------------------------------
    // The stylesheet on its own
    // -----------------------------------------------------------------------

    /** Fanatically deletes untouched templates, so an install can have only its stylesheet left. */
    public function testAStylesheetOnItsOwnIsFound(): void
    {
        $reader = $this->readZip(['templates/style.css' => '.fan-stats { color: pink; }']);

        self::assertNull($reader->getParseError());
        self::assertSame('', $reader->getInstallRoot());
        $entry = self::entry($reader, 'templates/style.css');
        self::assertSame(['style', 'style.css', ZipTemplateReader::LEVEL_SITE, true], [$entry['category'], $entry['kind'], $entry['level'], $entry['known']]);
    }

    public function testAStylesheetAlongsideListingFoldersIsFound(): void
    {
        $reader = $this->readZip([
            'site/fanatically/templates/style.css'    => '.fan-stats {}',
            'site/fanatically/moon/templates/stats.php' => '<p>moon</p>',
            'site/sun/templates/join.php'             => '<p>sun</p>',
        ]);

        self::assertSame('site/fanatically', $reader->getInstallRoot());
        self::assertTrue(self::entry($reader, 'site/fanatically/templates/style.css')['known']);
        self::assertSame('site/fanatically/moon', self::entry($reader, 'site/fanatically/moon/templates/stats.php')['folder']);
        self::assertSame('site/sun', self::entry($reader, 'site/sun/templates/join.php')['folder']);
    }

    public function testAStylesheetAtTheTopWithAListingFolderIsFound(): void
    {
        $reader = $this->readZip([
            'templates/style.css'      => '.fan-stats {}',
            'moon/templates/stats.php' => '<p>moon</p>',
        ]);

        self::assertSame('', $reader->getInstallRoot());
        self::assertTrue(self::entry($reader, 'templates/style.css')['known']);
        self::assertSame('moon', self::entry($reader, 'moon/templates/stats.php')['folder']);
    }

    public function testSeveralStylesheetsAreListedNotGuessedBetween(): void
    {
        $reader = $this->readZip([
            'old/templates/style.css' => '.a {}',
            'new/templates/style.css' => '.b {}',
        ]);

        self::assertNull($reader->getParseError());
        self::assertNull($reader->getInstallRoot());
        foreach (['old/templates/style.css', 'new/templates/style.css'] as $path) {
            $entry = self::entry($reader, $path);
            self::assertFalse($entry['known'], $path);
            self::assertStringContainsString('can\'t tell whether this is Fanatically\'s stylesheet', (string) $entry['note'], $path);
        }
    }

    public function testAStylesheetInsideAListingFolderDoesntMakeItTheFanaticallyFolder(): void
    {
        $reader = $this->readZip([
            'moon/templates/style.css' => '.a {}',
            'moon/templates/stats.php' => '<p>moon</p>',
        ]);

        self::assertNull($reader->getInstallRoot());
        self::assertSame(ZipTemplateReader::LEVEL_LISTING, self::entry($reader, 'moon/templates/stats.php')['level']);
        self::assertFalse(self::entry($reader, 'moon/templates/style.css')['known']);
    }

    public function testAnotherScriptsStylesheetIsIgnoredOnceFanaticallysFolderIsKnown(): void
    {
        $reader = $this->readZip([
            'fanatically/templates/display/stats.php' => '<p>s</p>',
            'blog/theme/templates/style.css'          => 'body {}',
        ]);

        self::assertSame(['fanatically/templates/display/stats.php'], self::paths($reader));
    }

    public function testNamesAreMatchedWithTheirCapitalsLikeFanatically(): void
    {
        $entry = self::entry($this->readZip([
            'templates/display/stats.php' => '<p>s</p>',
            'templates/display/Join.php'  => '<p>j</p>',
        ]), 'templates/display/Join.php');

        self::assertFalse($entry['known']);
    }

    // -----------------------------------------------------------------------
    // What isn't read
    // -----------------------------------------------------------------------

    public function testMacFilesAreIgnoredWithoutAReason(): void
    {
        $reader = $this->readZip([
            'templates/display/stats.php'               => '<p>s</p>',
            'templates/display/._stats.php'             => "\0\x05\x16\x07",
            '__MACOSX/templates/display/._stats.php'    => "\0\x05\x16\x07",
            '__MACOSX/moon/templates/stats.php'         => "\0",
            'templates/display/.DS_Store'               => "\0\0\0\1Bud1",
        ]);

        self::assertSame(['templates/display/stats.php'], self::paths($reader));
        self::assertSame([], $reader->getRejected());
    }

    public function testOtherFilesAreIgnoredUnread(): void
    {
        $reader = $this->readZip([
            'templates/display/stats.php' => '<p>s</p>',
            'config/database.php'         => '<?php $pass = "secret";',
            '../etc/passwd'               => 'root:x:0:0',
            '/etc/passwd'                 => 'root:x:0:0',
            'images/button.png'           => "\x89PNG\0",
        ]);

        self::assertSame(['templates/display/stats.php'], self::paths($reader));
        self::assertSame([], $reader->getRejected());
    }

    public function testDefaultsAreReadToCompareButNeverReturned(): void
    {
        $hash   = hash('sha256', '<p>stats</p>');
        $reader = $this->readZip([
            'admin/default-templates/defaults.json'           => (string) json_encode(['display/stats.php' => $hash, 'style.css' => $hash]),
            'admin/default-templates/display/stats.php'       => '<p>stats</p>',
            'admin/default-templates/email/join.txt'          => 'Hello',
        ]);

        self::assertSame([], $reader->getEntries());
        self::assertSame(['display/stats.php' => $hash, 'style.css' => $hash], $reader->getDefaultHashes());
        self::assertSame(2, $reader->getShippedDefaultCount());
    }

    // -----------------------------------------------------------------------
    // Bounds: a ZIP Luster can only read part of is refused outright
    // -----------------------------------------------------------------------

    public function testAWholeSiteZipWithHundredsOfFilesIsFine(): void
    {
        $entries = ['fanatically/templates/display/stats.php' => '<p>s</p>'];
        for ($i = 0; $i < 600; $i++) {
            $entries["fanatically/images/pic{$i}.png"] = 'x';
        }

        $reader = $this->readZip($entries);

        self::assertNull($reader->getParseError());
        self::assertSame(['fanatically/templates/display/stats.php'], self::paths($reader));
    }

    public function testMoreEntriesThanTheCapIsRefused(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lstr_zip_test_');
        $this->tempFiles[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('templates/display/stats.php', '<p>s</p>');
        for ($i = 0; $i < ZipTemplateReader::MAX_ENTRIES; $i++) {
            $zip->addFromString("f{$i}", '');
        }
        $zip->close();

        $reader = new ZipTemplateReader();
        self::assertFalse($reader->read($path));
        self::assertStringContainsString('more than the 20,000', (string) $reader->getParseError());
        self::assertSame([], $reader->getEntries());
    }

    public function testMoreTemplateFilesThanTheCapIsRefusedBeforeAnyIsRead(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lstr_zip_test_');
        $this->tempFiles[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        for ($i = 0; $i <= ZipTemplateReader::MAX_TEMPLATE_FILES; $i++) {
            $zip->addFromString("fl{$i}/templates/stats.php", '<p>s</p>');
        }
        $zip->close();

        $reader = new ZipTemplateReader();
        self::assertFalse($reader->read($path));
        self::assertStringContainsString('more than 5,000 template files', (string) $reader->getParseError());
        self::assertSame([], $reader->getEntries());
    }

    /**
     * Each file is read into a buffer its declared size: PHP keeps the whole buffer
     * a read asks for, and asking for the 512 KB maximum held that much per file.
     */
    public function testSmallFilesUseLittleMemory(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lstr_zip_test_');
        $this->tempFiles[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        for ($i = 0; $i < 500; $i++) {
            $zip->addFromString("fl{$i}/templates/stats.php", str_repeat('a', 500));
        }
        $zip->close();

        $before = memory_get_usage();
        $reader = new ZipTemplateReader();
        $reader->read($path);

        self::assertCount(500, $reader->getEntries());
        self::assertLessThan(5 * 1024 * 1024, memory_get_usage() - $before, '500 small files once held about 250 MB');
    }

    public function testAFileBiggerThanTheZipSaysIsRejected(): void
    {
        $path = $this->makeZip(['moon/templates/stats.php' => str_repeat('a', 1000)]);
        // Make the entry claim 10 bytes, in both its headers.
        $bytes = (string) file_get_contents($path);
        $claim = pack('V', 10);
        $bytes = substr_replace($bytes, $claim, (int) strpos($bytes, "PK\x03\x04") + 22, 4);
        $bytes = substr_replace($bytes, $claim, (int) strpos($bytes, "PK\x01\x02") + 24, 4);
        file_put_contents($path, $bytes);

        $reader = new ZipTemplateReader();
        $reader->read($path);

        self::assertSame([], $reader->getEntries());
        self::assertSame('It\'s bigger than the ZIP says it is.', $reader->getRejected()[0]['reason'] ?? null);
    }

    public function testANameThatIsntUtf8IsRefused(): void
    {
        $unsafe = new \ReflectionMethod(ZipTemplateReader::class, 'unsafeReason');

        self::assertStringContainsString('UTF-8', (string) $unsafe->invoke(null, "moon/templates/st\xE4ts.php"));
        self::assertNull($unsafe->invoke(null, "mo\u{F6}n/templates/stats.php"));
        self::assertStringContainsString('control character', (string) $unsafe->invoke(null, "mo\x01on/templates/stats.php"));
    }

    /** Control characters would grow sixfold in the saved preview; tabs and line breaks are fine. */
    public function testControlCharactersInATemplateAreRefused(): void
    {
        $reader = $this->readZip([
            'moon/templates/stats.php' => "<p>\x01</p>",
            'star/templates/stats.php' => "<p>\x7F</p>",
            'sun/templates/stats.php'  => "<p>\tTab,\r\nlines</p>\n",
        ]);

        self::assertSame(['sun/templates/stats.php'], self::paths($reader));
        foreach ($reader->getRejected() as $rejected) {
            self::assertSame('It isn\'t plain text (UTF-8).', $rejected['reason'], $rejected['path']);
        }
        self::assertCount(2, $reader->getRejected());
    }

    public function testATemplateNameTooLongRefusesTheZip(): void
    {
        $reader = new ZipTemplateReader();
        $ok     = $reader->read($this->makeZip([
            'templates/display/stats.php'                                      => '<p>s</p>',
            str_repeat('n', ZipTemplateReader::MAX_PATH_BYTES) . '/templates/stats.php' => '<p>long</p>',
        ]));

        self::assertFalse($ok);
        self::assertStringContainsString('too long', (string) $reader->getParseError());
    }

    public function testATemplateTooManyFoldersDeepRefusesTheZip(): void
    {
        $reader = new ZipTemplateReader();
        $ok     = $reader->read($this->makeZip([
            str_repeat('d/', ZipTemplateReader::MAX_DEPTH) . 'moon/templates/stats.php' => '<p>deep</p>',
        ]));

        self::assertFalse($ok);
        self::assertStringContainsString('too many folders deep', (string) $reader->getParseError());
    }

    public function testALongNameThatIsntATemplateIsJustIgnored(): void
    {
        $reader = $this->readZip([
            'templates/display/stats.php'                          => '<p>s</p>',
            str_repeat('n', ZipTemplateReader::MAX_PATH_BYTES) . '.png' => 'x',
        ]);

        self::assertNull($reader->getParseError());
        self::assertSame(['templates/display/stats.php'], self::paths($reader));
    }

    public function testTemplatesOverTheTotalRefuseTheWholeZipNotJustTheRest(): void
    {
        $entries = [];
        $size    = ZipTemplateReader::MAX_ENTRY_BYTES - 1000;
        $count   = intdiv(ZipTemplateReader::MAX_TOTAL_BYTES, $size) + 1;
        for ($i = 0; $i < $count; $i++) {
            $entries["fl{$i}/templates/stats.php"] = str_repeat('a', $size);
        }

        $reader = new ZipTemplateReader();
        $ok     = $reader->read($this->makeZip($entries));

        self::assertFalse($ok);
        self::assertStringContainsString('more than 10 MB', (string) $reader->getParseError());
        self::assertSame([], $reader->getEntries());
        self::assertSame([], $reader->getRejected());
    }

    // -----------------------------------------------------------------------
    // One bad file is listed, with what it is
    // -----------------------------------------------------------------------

    public function testAFileOver512KbIsRejectedOnItsOwnAndSaysWhatItWas(): void
    {
        $reader = $this->readZip([
            'templates/display/stats.php' => '<p>s</p>',
            'moon/templates/stats.php'    => str_repeat('a', ZipTemplateReader::MAX_ENTRY_BYTES + 1),
        ]);

        self::assertNull($reader->getParseError());
        self::assertSame(['templates/display/stats.php'], self::paths($reader));
        self::assertSame([[
            'path'   => 'moon/templates/stats.php',
            'reason' => 'It\'s over 512 KB.',
            'kind'   => 'stats.php',
            'level'  => ZipTemplateReader::LEVEL_LISTING,
            'folder' => 'moon',
            'known'  => true,
            'note'   => null,
            'unused' => false,
        ]], $reader->getRejected());
    }

    /**
     * A file too big to read keeps what its path says it is: a copy Fanatically
     * never read where it is (at the top of its own templates folder, or a page it
     * only reads site-wide in a fanlisting's folder) stays one, with its reason.
     */
    public function testAFileTooBigToReadStillSaysWhetherFanaticallyReadIt(): void
    {
        $big    = str_repeat('a', ZipTemplateReader::MAX_ENTRY_BYTES + 1);
        $reader = $this->readZip([
            'fanatically/templates/display/stats.php' => '<p>site</p>',
            'fanatically/templates/stats.php'         => $big,
            'moon/templates/owned-listings.php'       => $big,
            'moon/templates/join.php'                 => $big,
        ]);

        $rejected = array_column($reader->getRejected(), null, 'path');
        foreach (['fanatically/templates/stats.php', 'moon/templates/owned-listings.php'] as $path) {
            self::assertFalse($rejected[$path]['known'], $path);
            self::assertTrue($rejected[$path]['unused'], $path);
            self::assertStringContainsString('wasn\'t used', (string) $rejected[$path]['note'], $path);
        }
        self::assertTrue($rejected['moon/templates/join.php']['known']);
        self::assertFalse($rejected['moon/templates/join.php']['unused']);
        self::assertNull($rejected['moon/templates/join.php']['note']);
    }

    public function testPathsDifferingOnlyInCapitalsAreBothRejected(): void
    {
        $reader = $this->readZip([
            'moon/templates/stats.php' => '<p>lower</p>',
            'moon/templates/Stats.php' => '<p>upper</p>',
            'star/templates/join.php'  => '<p>fine</p>',
        ]);

        self::assertSame(['star/templates/join.php'], self::paths($reader));
        $rejected = $reader->getRejected();
        $paths    = array_column($rejected, 'path');
        sort($paths);
        self::assertSame(['moon/templates/Stats.php', 'moon/templates/stats.php'], $paths);
        foreach ($rejected as $r) {
            self::assertStringContainsString('apart from capitals', $r['reason']);
        }
    }

    public function testAnUnsafePathIsRejectedAndNeverRead(): void
    {
        $reader = $this->readZip([
            '../templates/display/stats.php' => '<p>outside</p>',
            '.hidden/templates/stats.php'    => '<p>hidden</p>',
        ]);

        self::assertNull($reader->getParseError());
        self::assertSame([], $reader->getEntries());
        self::assertNull($reader->getInstallRoot(), 'An unsafe path never decides where Fanatically is');
        $reasons = array_column($reader->getRejected(), 'reason', 'path');
        self::assertStringContainsString('outside its folder', $reasons['../templates/display/stats.php'] ?? '');
        self::assertStringContainsString('hidden part', $reasons['.hidden/templates/stats.php'] ?? '');
    }

    public function testBinaryContentIsRejected(): void
    {
        $reader = $this->readZip(['templates/display/stats.php' => "valid start\x00binary content"]);

        self::assertSame([], $reader->getEntries());
        self::assertSame('stats.php', $reader->getRejected()[0]['kind'] ?? null);
        self::assertStringContainsString('plain text', $reader->getRejected()[0]['reason'] ?? '');
    }

    public function testASymlinkIsRejected(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lstr_zip_test_');
        $this->tempFiles[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('moon/templates/stats.php', '/etc/passwd');
        $zip->setExternalAttributesName('moon/templates/stats.php', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();

        $reader = new ZipTemplateReader();
        $reader->read($path);

        self::assertSame([], $reader->getEntries());
        self::assertStringContainsString('link to another file', $reader->getRejected()[0]['reason'] ?? '');
    }

    // -----------------------------------------------------------------------
    // Stock or edited
    // -----------------------------------------------------------------------

    public function testAFileIdenticalToTheShippedDefaultIsUnchanged(): void
    {
        $reader = $this->readZip([
            'admin/default-templates/display/stats.php' => '<p>stock</p>',
            'admin/default-templates/defaults.json'     => (string) json_encode(['display/stats.php' => hash('sha256', '<p>stock</p>')]),
            'admin/default-templates/email/join.txt'    => 'Stock join',
            'templates/display/stats.php'               => '<p>stock</p>',
            'templates/email/join.txt'                  => 'Stock join',
        ]);

        foreach (['templates/display/stats.php', 'templates/email/join.txt'] as $path) {
            $entry = self::entry($reader, $path);
            self::assertSame([FanaticallyStockTemplates::UNCHANGED, FanaticallyStockTemplates::IN_ZIP_DEFAULT], [$entry['state'], $entry['reference']], $path);
        }
    }

    /** Both uploaded copies edited the same way: their agreeing proves nothing. */
    public function testEditedCopiesInBothPlacesThatDefaultsJsonDisagreesWithCantBeTold(): void
    {
        $reader = $this->readZip([
            'admin/default-templates/display/stats.php' => '<p>my edit</p>',
            'admin/default-templates/defaults.json'     => (string) json_encode(['display/stats.php' => hash('sha256', '<p>real stock</p>')]),
            'templates/display/stats.php'               => '<p>my edit</p>',
        ]);

        $entry = self::entry($reader, 'templates/display/stats.php');
        self::assertSame(FanaticallyStockTemplates::DISAGREE, $entry['state']);
        self::assertSame(FanaticallyStockTemplates::IN_ZIP_DEFAULT, $entry['reference']);
        self::assertSame(FanaticallyStockTemplates::DEFAULTS_JSON, $entry['conflict']);
    }

    public function testMatchingDefaultsJsonButNotTheShippedDefaultDisagrees(): void
    {
        $reader = $this->readZip([
            'admin/default-templates/display/stats.php' => '<p>new stock</p>',
            'admin/default-templates/defaults.json'     => (string) json_encode(['display/stats.php' => hash('sha256', '<p>old stock</p>')]),
            'templates/display/stats.php'               => '<p>old stock</p>',
        ]);

        $entry = self::entry($reader, 'templates/display/stats.php');
        self::assertSame(FanaticallyStockTemplates::DISAGREE, $entry['state']);
        self::assertSame(FanaticallyStockTemplates::DEFAULTS_JSON, $entry['reference']);
        self::assertSame(FanaticallyStockTemplates::IN_ZIP_DEFAULT, $entry['conflict']);
    }

    public function testDifferentFromTheShippedDefaultIsChanged(): void
    {
        $reader = $this->readZip([
            'admin/default-templates/display/stats.php' => '<p>stock</p>',
            'templates/display/stats.php'               => '<p>mine</p>',
        ]);

        $entry = self::entry($reader, 'templates/display/stats.php');
        self::assertSame([FanaticallyStockTemplates::CHANGED, FanaticallyStockTemplates::IN_ZIP_DEFAULT], [$entry['state'], $entry['reference']]);
    }

    public function testDefaultsJsonDecidesWhenTheShippedFileIsntThere(): void
    {
        $reader = $this->readZip([
            'admin/default-templates/defaults.json' => (string) json_encode([
                'display/stats.php' => hash('sha256', '<p>stock</p>'),
                'email/join.txt'    => hash('sha256', 'stock'),
            ]),
            'templates/display/stats.php' => '<p>stock</p>',
            'templates/email/join.txt'    => 'mine',
        ]);

        $stats = self::entry($reader, 'templates/display/stats.php');
        self::assertSame([FanaticallyStockTemplates::UNCHANGED, FanaticallyStockTemplates::DEFAULTS_JSON], [$stats['state'], $stats['reference']]);
        $join = self::entry($reader, 'templates/email/join.txt');
        self::assertSame([FanaticallyStockTemplates::CHANGED, FanaticallyStockTemplates::DEFAULTS_JSON], [$join['state'], $join['reference']]);
    }

    public function testWithNoReferenceLusterCantTell(): void
    {
        $entry = self::entry($this->readZip(['templates/display/stats.php' => '<p>an older version\'s stock, maybe</p>']), 'templates/display/stats.php');

        self::assertSame(FanaticallyStockTemplates::UNKNOWN, $entry['state']);
        self::assertNull($entry['reference']);
    }

    public function testAListingFolderFileIsComparedWithTheShippedDefaultOfItsKind(): void
    {
        $reader = $this->readZip([
            'fanatically/admin/default-templates/display/stats.php' => '<p>stock</p>',
            'moon/templates/stats.php'                              => '<p>stock</p>',
            'star/templates/stats.php'                              => '<p>star\'s own</p>',
        ]);

        self::assertSame(FanaticallyStockTemplates::UNCHANGED, self::entry($reader, 'moon/templates/stats.php')['state']);
        self::assertSame(FanaticallyStockTemplates::CHANGED, self::entry($reader, 'star/templates/stats.php')['state']);
    }

    public function testACollectiveVersionFanaticallyNeverShipsIsTheOwnersOwn(): void
    {
        $entry = self::entry($this->readZip(['templates/display/collective-joined.php' => '<p>mine</p>']), 'templates/display/collective-joined.php');

        self::assertSame(FanaticallyStockTemplates::CHANGED, $entry['state']);
        self::assertSame(FanaticallyStockTemplates::NOT_SHIPPED, $entry['reference']);
    }

    public function testAShippedCollectiveVersionWithNoReferenceIsUnknown(): void
    {
        $entry = self::entry($this->readZip(['templates/display/collective-codes.php' => '<p>edited, or another version</p>']), 'templates/display/collective-codes.php');

        self::assertSame(FanaticallyStockTemplates::UNKNOWN, $entry['state']);
    }
}
