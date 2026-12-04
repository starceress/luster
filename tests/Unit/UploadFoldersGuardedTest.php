<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Upload folders are only ever made through UploadDirectoryGuard (or
 * AdminController::ensureUploadSubdirectory(), which calls it), so every one gets the
 * .htaccess that stops scripts from running (one of Luster's security rules). This reads
 * the code itself: a bare mkdir() anywhere in src/ outside the few folders that
 * aren't uploads fails it.
 */
final class UploadFoldersGuardedTest extends TestCase
{
    /** Files that make folders that aren't upload folders, and what for. */
    private const NOT_UPLOADS = [
        'src/Core/UploadDirectoryGuard.php' => 'the guard itself',
        'src/Core/BackupService.php'        => 'storage/cache, where backups are built, outside public/',
        'src/Core/SessionPathResolver.php'  => "PHP's session files, outside public/",
        'src/Core/UpdateApplier.php'        => "the updater's staging and the program files it puts in place",
    ];

    public function testNothingButTheGuardMakesAFolder(): void
    {
        $root  = dirname(__DIR__, 2);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (isset(self::NOT_UPLOADS[$relative])) {
                continue;
            }
            foreach (self::mkdirCalls((string) file_get_contents($file->getPathname())) as $line) {
                $found[] = $relative . ':' . $line;
            }
        }

        self::assertSame([], $found, 'make upload folders with UploadDirectoryGuard::ensure(), never mkdir()');
    }

    public function testEachOfTheExceptionsStillMakesAFolder(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (array_keys(self::NOT_UPLOADS) as $relative) {
            self::assertNotSame([], self::mkdirCalls((string) file_get_contents($root . '/' . $relative)), $relative . ' needn\'t be an exception any more');
        }
    }

    /** The code donation forms' folder, uploads/codes, on all three of their pages. */
    public function testTheCodesFolderGoesThroughTheGuard(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (['src/Controllers/Admin/CodesController.php', 'src/Controllers/Admin/GlobalCodesController.php', 'src/Controllers/Public/CodesSubmitController.php'] as $relative) {
            self::assertStringContainsString(
                "UploadDirectoryGuard::ensure(\$uploadsBase . DIRECTORY_SEPARATOR . 'codes')",
                (string) file_get_contents($root . '/' . $relative),
                $relative,
            );
        }
    }

    public function testACommentNamingMkdirIsntACall(): void
    {
        self::assertSame([], self::mkdirCalls("<?php\n// mkdir(\$dir) is not allowed\n/* mkdir( */ \$x = 'mkdir(';\n"));
        self::assertSame([3], self::mkdirCalls("<?php\n\n\\mkdir(\$dir);\n"));
        self::assertSame([2], self::mkdirCalls("<?php\nif (!MKDIR(\$dir)) {}\n"));
        self::assertSame([], self::mkdirCalls("<?php\n\$this->mkdir(\$dir); Folder::mkdir(\$dir); function mkdirs() {}\n"));
    }

    /**
     * The lines that call PHP's mkdir(), read as code (comments and strings don't count).
     *
     * @return list<int>
     */
    private static function mkdirCalls(string $code): array
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn(mixed $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        $lines = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $name = $token[0] === T_NAME_FULLY_QUALIFIED ? ltrim($token[1], '\\') : ($token[0] === T_STRING ? $token[1] : null);
            if ($name === null || strtolower($name) !== 'mkdir' || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            // A method or static method of that name isn't PHP's.
            $before = $tokens[$i - 1] ?? null;
            if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                continue;
            }
            $lines[] = $token[2];
        }

        return $lines;
    }
}
