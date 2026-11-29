<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\WhatItReads;
use PHPUnit\Framework\TestCase;

/**
 * What the Preview and the wizard's step 5 say an import reads (Unit 7-6b, plan E): the old
 * database as it is now, by kind of host only, or an upload and when it was uploaded, with
 * the note that an upload is a copy from then (G.9).
 */
final class WhatItReadsTest extends TestCase
{
    private const AT  = 1795942200; // 29 Nov 2026 08:50 UTC
    private const ZAT = 1795945800; // 29 Nov 2026 09:50 UTC

    private string $zone = '';

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    /** @return array{reads: string, note: string} */
    private static function words(string $kind, ?string $where = null, ?int $uploaded = null, bool $zip = false, ?int $zipAt = null): array
    {
        return WhatItReads::describe(['kind' => $kind, 'where' => $where, 'uploaded' => $uploaded, 'zip' => $zip, 'zip_at' => $zipAt], 'j M Y', 'H:i');
    }

    public function testALiveDatabaseIsNamedByItsKindOfHostOnly(): void
    {
        self::assertSame(['reads' => 'the old database as it is now, on this server', 'note' => ''], self::words(WhatItReads::LIVE, WhatItReads::THIS_SERVER));
        self::assertSame('the old database as it is now, on Luster\'s database server', self::words(WhatItReads::LIVE, WhatItReads::LUSTERS_SERVER)['reads']);
        self::assertSame('the old database as it is now, on another server', self::words(WhatItReads::LIVE, WhatItReads::ANOTHER_SERVER)['reads']);
        self::assertSame('the old database as it is now, on another server', self::words(WhatItReads::LIVE)['reads'], 'a host Luster can\'t place is another server');
    }

    public function testLustersOwnDatabase(): void
    {
        self::assertSame(['reads' => 'the old tables in Luster\'s own database, as they are now', 'note' => ''], self::words(WhatItReads::SAME_DATABASE));
    }

    public function testAnUploadedSqlFileSaysWhenAndThatItsACopy(): void
    {
        $words = self::words(WhatItReads::SQL_FILE, null, self::AT);

        self::assertSame('the SQL file you uploaded on 29 Nov 2026 at 08:50', $words['reads']);
        self::assertStringStartsWith('An uploaded file is a copy from when it was exported: it doesn\'t have anything that changed on the old site since.', $words['note']);
        self::assertStringContainsString('For the last import before you switch over, start again from Import Data with a fresh export', $words['note']);
    }

    public function testAnUploadWhoseTimeIsntKnownSaysNoTime(): void
    {
        self::assertSame('the SQL file you uploaded', self::words(WhatItReads::SQL_FILE)['reads']);
        self::assertSame('the BellaBuffs files you uploaded', self::words(WhatItReads::FILES)['reads']);
    }

    public function testBellaBuffsFilesAndFolder(): void
    {
        $files = self::words(WhatItReads::FILES, null, self::AT);
        self::assertSame('the BellaBuffs files you uploaded on 29 Nov 2026 at 08:50', $files['reads']);
        self::assertStringStartsWith('Uploaded files are a copy from when you downloaded them', $files['note']);

        self::assertSame(['reads' => 'your BellaBuffs folder on this server, as it is now', 'note' => ''], self::words(WhatItReads::FOLDER));
    }

    public function testAPictureZipIsACopyToo(): void
    {
        $live = self::words(WhatItReads::LIVE, WhatItReads::THIS_SERVER, null, true, self::ZAT);
        self::assertSame('the old database as it is now, on this server, and the picture ZIP you uploaded on 29 Nov 2026 at 09:50', $live['reads']);
        self::assertSame('The picture ZIP is a copy from when you made it: if any picture changed on the old site since, upload a new one.', $live['note']);

        $file = self::words(WhatItReads::SQL_FILE, null, self::AT, true, self::ZAT);
        self::assertSame('the SQL file you uploaded on 29 Nov 2026 at 08:50, and the picture ZIP you uploaded on 29 Nov 2026 at 09:50', $file['reads']);
        self::assertStringEndsWith(' The picture ZIP is a copy too: if any picture changed on the old site since, upload a new one.', $file['note']);
    }

    public function testTheAdminsOwnFormatsAreUsed(): void
    {
        $words = WhatItReads::describe(['kind' => WhatItReads::SQL_FILE, 'where' => null, 'uploaded' => self::AT, 'zip' => false, 'zip_at' => null], 'Y-m-d', 'g:i a');
        self::assertSame('the SQL file you uploaded on 2026-11-29 at 8:50 am', $words['reads']);
    }
}
