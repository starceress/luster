<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\CodeSortImportSource;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanUpdateImportSource;
use Luster\Import\ImportError;
use Luster\Import\ImportFailure;
use Luster\Import\ImportSourceInterface;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\MemberConfirmationChanged;
use Luster\Import\TemplateRescueConflict;
use Luster\Support\MemberTablesBusy;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How an import's results put an exception into words (ImportError). Luster's own
 * words (SafeMessage) come through whole. A database, file or library error is
 * described, never quoted, since its text can name a user, a host, a database or a
 * full server path, and the full message goes to PHP's error log under the
 * reference the description gives. No password ever reaches either.
 */
final class ImportErrorTest extends TestCase
{
    /** What a server's or PHP's own message might hold, that an import's results never show. */
    private const SECRETS = ['secret_user', 'secret-host.example', 'secret_db', 'C:/secret/folder', 'hunter2'];

    private string $log;
    private string|false $logBefore;

    protected function setUp(): void
    {
        $this->log       = (string) tempnam(sys_get_temp_dir(), 'lstr_import_error_');
        $this->logBefore = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->logBefore);
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    private static function pdoError(string $state, int $number, string $words): PDOException
    {
        $e            = new PDOException("SQLSTATE[{$state}]: {$number} {$words}");
        $e->errorInfo = [$state, $number, $words];
        return $e;
    }

    private function logText(): string
    {
        return (string) file_get_contents($this->log);
    }

    private static function assertNoSecrets(string $text): void
    {
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
    }

    /** The reference in a description, after checking there's exactly one. */
    private static function referenceIn(string $text): string
    {
        self::assertSame(1, preg_match_all("/reference ([0-9A-F]{6}) in your server's PHP error log/", $text, $m), $text);
        return $m[1][0];
    }

    // ------------------------------------------------------------------
    // Described, not quoted
    // ------------------------------------------------------------------

    public function testADatabaseErrorIsDescribedWithItsCodesAndTheLogHasItsWords(): void
    {
        $e = self::pdoError('42S02', 1146, "Table 'secret_db.members' doesn't exist on secret-host.example");

        $detail = ImportError::detail($e);

        self::assertMatchesRegularExpression("/^a database error, SQLSTATE 42S02, error 1146; reference [0-9A-F]{6} in your server's PHP error log$/", $detail);
        self::assertNoSecrets($detail);
        $reference = self::referenceIn($detail);
        self::assertStringContainsString(
            "[Luster] Import error {$reference}: PDOException: SQLSTATE[42S02]: 1146 Table 'secret_db.members' doesn't exist on secret-host.example at ",
            $this->logText()
        );
    }

    /** @return array<string, array{int, string}> */
    public static function plainWords(): array
    {
        return [
            'wrong password'      => [1045, 'the database refused the user name or password'],
            'no such database'    => [1049, "the database doesn't exist, or that user can't open it"],
            'database not theirs' => [1044, "the database doesn't exist, or that user can't open it"],
            'host not allowed'    => [1130, "the database server doesn't take connections from this server"],
            'nothing listening'   => [2002, "Luster couldn't reach the database server at that host and port"],
            'gone away'           => [2006, 'the database server stopped answering'],
        ];
    }

    #[DataProvider('plainWords')]
    public function testConnectionTroubleIsSaidInPlainWords(int $number, string $words): void
    {
        $e = self::pdoError('HY000', $number, "Access denied for user 'secret_user'@'secret-host.example' to database 'secret_db'");

        $detail = ImportError::detail($e);

        self::assertStringStartsWith($words . '; reference ', $detail);
        self::assertNoSecrets($detail);
        self::assertSame(ucfirst($words), substr(ImportError::message($e), 0, strlen($words)), 'As a message of its own it starts with a capital');
    }

    public function testADatabaseErrorWithNoCodesIsStillDescribed(): void
    {
        self::assertMatchesRegularExpression(
            "/^a database error; reference [0-9A-F]{6} in your server's PHP error log$/",
            ImportError::detail(new PDOException('secret_user@secret-host.example'))
        );
    }

    public function testAFileErrorIsDescribedAndOnlyTheLogHasItsPath(): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            new \SplFileObject('C:/secret/folder/dump.sql');
            self::fail('The file should not open');
        } catch (\RuntimeException $e) {
            $detail = ImportError::detail($e);
        } finally {
            restore_error_handler();
        }

        self::assertMatchesRegularExpression("/^an unexpected error; reference [0-9A-F]{6} in your server's PHP error log$/", $detail);
        self::assertNoSecrets($detail);
        self::assertStringContainsString('Import error ' . self::referenceIn($detail) . ': RuntimeException: ', $this->logText());
        self::assertStringContainsString('C:/secret/folder/dump.sql', $this->logText());
    }

    public function testEveryCauseInTheChainIsLogged(): void
    {
        $inner = self::pdoError('HY000', 1205, 'Lock wait timeout on secret_db');
        $outer = new \RuntimeException('Could not finish in C:/secret/folder', 0, $inner);

        $detail = ImportError::detail($outer);

        self::assertNoSecrets($detail);
        $line = $this->logText();
        self::assertStringContainsString('RuntimeException: Could not finish in C:/secret/folder at ', $line);
        self::assertStringContainsString(' | caused by PDOException: SQLSTATE[HY000]: 1205 Lock wait timeout on secret_db at ', $line);
    }

    // ------------------------------------------------------------------
    // Luster's own words
    // ------------------------------------------------------------------

    public function testLustersOwnWordsComeThroughWholeAndAreNeverRewritten(): void
    {
        // Titles, Source IDs and addresses are the report's own data: nothing in them
        // is ever replaced, whatever letters they share with a password or a host.
        $words = "Listing 'Moon e' (Source ID secret-e) at https://e.example/moon/: isn't in Luster anymore";

        self::assertSame($words, ImportError::detail(new ImportFailure($words)));
        self::assertSame(MemberTablesBusy::MESSAGE, ImportError::detail(new MemberTablesBusy()));
        self::assertSame((new MemberConfirmationChanged())->getMessage(), ImportError::detail(new MemberConfirmationChanged()));
        self::assertSame('Something changed since the preview.', ImportError::detail(new TemplateRescueConflict('Something changed since the preview.')));
        self::assertSame('', $this->logText(), 'Nothing to look up, so nothing is logged');
    }

    public function testAWrappedCauseIsDescribedInBracketsAfterLustersWords(): void
    {
        $cause = self::pdoError('HY000', 1205, 'Lock wait timeout exceeded on secret_db');
        $tail  = "a database error, SQLSTATE HY000, error 1205; reference XXXXXX in your server's PHP error log";
        $blank = static fn(string $text): string => (string) preg_replace('/reference [0-9A-F]{6} /', 'reference XXXXXX ', $text);

        self::assertSame("Luster couldn't reopen it ({$tail})", $blank(ImportError::detail(new ImportFailure("Luster couldn't reopen it", $cause))));
        self::assertSame("Nothing was imported ({$tail}).", $blank(ImportError::detail(new ImportFailure('Nothing was imported.', $cause))), 'Before the full stop');
        self::assertSame(
            substr(MemberTablesBusy::MESSAGE, 0, -1) . " ({$tail}).",
            $blank(ImportError::detail(new MemberTablesBusy($cause)))
        );
        self::assertSame(
            "Listing 'Moon' wasn't saved (Luster couldn't reopen it ({$tail}))",
            $blank(ImportError::detail(new ImportFailure("Listing 'Moon' wasn't saved", new ImportFailure("Luster couldn't reopen it", $cause))))
        );
        self::assertNoSecrets(ImportError::detail(new ImportFailure('Saving failed.', $cause)));
    }

    // ------------------------------------------------------------------
    // The Connect step, for real
    // ------------------------------------------------------------------

    /** @return array<string, array{ImportSourceInterface}> */
    public static function databaseImporters(): array
    {
        return [
            'Fanatically'   => [new FanaticallyImportSource()],
            'Enthusiast'    => [new EnthusiastImportSource()],
            'Listing Admin' => [new ListingAdminImportSource()],
            'CodeSort'      => [new CodeSortImportSource()],
            'FanUpdate'     => [new FanUpdateImportSource()],
        ];
    }

    #[DataProvider('databaseImporters')]
    public function testAConnectionThatFailsNeverShowsOrLogsTheLogin(ImportSourceInterface $adapter): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('No pdo_mysql here.');
        }

        // Nothing listens on port 1.
        $message = (string) $adapter->testConnection([
            'host' => '127.0.0.1', 'port' => '1', 'name' => 'secret_db', 'user' => 'secret_user', 'pass' => 'hunter2-password',
        ]);

        self::assertStringStartsWith("Luster couldn't reach the database server at that host and port; reference ", $message);
        self::assertNoSecrets($message);
        self::assertStringNotContainsString('hunter2', $this->logText(), 'The password never reaches the log');
        self::assertStringContainsString('Import error ' . self::referenceIn($message) . ': PDOException: ', $this->logText());
    }
}
