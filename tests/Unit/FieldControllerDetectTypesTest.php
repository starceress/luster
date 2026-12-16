<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\FieldController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Models\AdditionalField;
use Luster\Repositories\FieldRepo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Detect Field Types on Edit Listing's Fields tab: the upload that scans an old
 * addform.inc.php-style file (scanTemplate) and the step that retypes the fields the
 * admin matched (applyDetected). The scanner itself is LegacyFieldTemplateScannerTest.
 *
 * PHP only lets real form uploads through is_uploaded_file(), so a scan that gets as
 * far as reading the file runs in a process of its own with a stand-in for it in the
 * controller's namespace.
 */
final class FieldControllerDetectTypesTest extends TestCase
{
    /** The real file this tool was built for, as the scanner's own test has it. */
    private const ADDFORM = <<<'FIXTURE'
        Which movie is your favorite?
        <select name="enth_<?= $field ?>">
            <option value="">Choose ---</option>
            <option value="John Wick">John Wick</option>
            <option value="John Wick: Chapter 2">John Wick: Chapter 2</option>
            <option value="John Wick: Chapter 3 - Parabellum">John Wick: Chapter 3 - Parabellum</option>
            <option value="John Wick: Chapter 4">John Wick: Chapter 4</option>
            <option value="All of them">All of them</option>
        </select>
        FIXTURE;

    private const MOVIES = 'John Wick, John Wick: Chapter 2, John Wick: Chapter 3 - Parabellum, John Wick: Chapter 4, All of them';

    private Application $app;
    private PDO $pdo;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_detect_types_' . uniqid('', true) . '.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
        $this->pdo->exec("INSERT INTO owned (listingid, title, subject, dbtable) VALUES (1, 'Wick FL', 'John Wick', 'fl_wick')");
        $this->pdo->exec("INSERT INTO owned (listingid, title, subject, dbtable) VALUES (2, 'Moon FL', 'The Moon', 'fl_moon')");

        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->app->getDatabase(), $this->pdo);

        // Imported as plain text, like every field an Enthusiast 3 import brings in.
        $this->fieldRepo()->saveFields(1, [
            ['name' => 'favorite_movie', 'label' => 'Favorite movie', 'type' => 'text', 'required' => true, 'options' => ''],
            ['name' => 'pet', 'label' => 'Pet', 'type' => 'radio', 'required' => false, 'options' => 'Cat, Dog'],
        ]);
        $this->fieldRepo()->saveFields(2, [
            ['name' => 'phase', 'label' => 'Phase', 'type' => 'text', 'required' => false, 'options' => ''],
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    // ------------------------------------------------------------------
    // Scanning the file
    // ------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testTheRealFileFindsTheDropdownAndListsTheFieldsToMatchItTo(): void
    {
        self::standInUploads();
        $before = $this->stored();

        $result = $this->scan(['template_file' => $this->upload(self::ADDFORM)]);

        self::assertTrue($result['ok']);
        self::assertCount(1, $result['candidates']);
        self::assertSame('dropdown', $result['candidates'][0]['type']);
        self::assertSame('Which movie is your favorite?', $result['candidates'][0]['label']);
        self::assertSame(explode(', ', self::MOVIES), $result['candidates'][0]['options'], 'the blank "Choose" row is left out');
        self::assertSame([['name' => 'favorite_movie', 'label' => 'Favorite movie'], ['name' => 'pet', 'label' => 'Pet']], $result['existing_fields'], 'only this listing\'s fields');
        self::assertSame($before, $this->stored(), 'a scan saves nothing');
    }

    /** @runInSeparateProcess */
    public function testPhpInTheFileNeverRunsAndNeverComesBack(): void
    {
        self::standInUploads();
        $before = $this->stored();

        // If the file ran, the made-up function would end the process with a fatal error.
        $raw    = "Pick a movie:\n<?php made_up_detect_types_call(\$_GET['x']); ?>\n<select name=\"m\"><option>John Wick</option></select>\n<?php made_up_detect_types_call('end');";
        $result = $this->scan(['template_file' => $this->upload($raw)]);

        self::assertTrue($result['ok']);
        self::assertSame(['John Wick'], $result['candidates'][0]['options']);
        self::assertStringNotContainsString('made_up_detect_types_call', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('<?php', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->stored());
    }

    /** @runInSeparateProcess */
    public function testAFileWithNoChoicesInItFindsNothing(): void
    {
        self::standInUploads();

        $result = $this->scan(['template_file' => $this->upload("Name: <input type=\"text\" name=\"name\">\n")]);

        self::assertSame(['ok' => true, 'candidates' => [], 'existing_fields' => []], $result);
    }

    /**
     * @runInSeparateProcess
     * Without PHP's tokenizer there's no safe way to tell the file's PHP from its HTML,
     * so the scan refuses instead of guessing.
     */
    public function testAServerWithoutTheTokenizerSaysSoInsteadOfScanning(): void
    {
        self::standInUploads();
        eval(<<<'PHP'
            namespace Luster\Support;
            function function_exists(string $name): bool { return $name !== 'token_get_all' && \function_exists($name); }
            PHP);

        $result = $this->scan(['template_file' => $this->upload(self::ADDFORM)]);

        self::assertSame(['ok' => false, 'error' => "Detect Field Types needs PHP's tokenizer, which this server doesn't have. Set each field's type with its Edit button instead."], $result);
    }

    public function testAFileThisRequestDidntUploadIsNeverRead(): void
    {
        // A real file on disk, named as if it were the upload.
        $result = $this->scan(['template_file' => $this->upload(self::ADDFORM)]);

        self::assertSame(['ok' => false, 'error' => 'Could not read the uploaded file.'], $result);
    }

    public function testNoFileOrAFailedUploadAsksForAFile(): void
    {
        $failed = ['name' => 'addform.inc.php', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0];

        foreach (['no file' => [], 'failed upload' => ['template_file' => $failed]] as $case => $files) {
            self::assertSame(['ok' => false, 'error' => 'Please choose a file to upload.'], $this->scan($files), $case);
        }
    }

    public function testAFileOver256KbIsRefused(): void
    {
        $file = $this->upload(self::ADDFORM);
        $file['size'] = 256 * 1024 + 1;

        self::assertSame(['ok' => false, 'error' => 'File is too large (max 256 KB).'], $this->scan(['template_file' => $file]));
    }

    public function testAnUnknownListingOrAGetRequestIsRefused(): void
    {
        $files = ['template_file' => $this->upload(self::ADDFORM)];

        self::assertSame(['ok' => false, 'error' => 'Listing not found.'], $this->scan($files, '99'));
        $get = (new FieldController($this->app))->scanTemplate(new Request([], [], ['REQUEST_METHOD' => 'GET'], $files, []), ['fid' => '1']);
        self::assertSame(['ok' => false, 'error' => 'Invalid request method.'], self::json($get));
    }

    // ------------------------------------------------------------------
    // Applying what the admin matched
    // ------------------------------------------------------------------

    public function testAMatchedFieldIsRetypedAndEverythingElseStaysAsItWas(): void
    {
        $result = $this->apply([
            ['field_name' => 'favorite_movie', 'type' => 'dropdown', 'label' => 'Which movie is your favorite?', 'options' => self::MOVIES],
        ]);

        self::assertSame(['ok' => true, 'updated' => 1], $result);
        $movie = $this->field(1, 'favorite_movie');
        self::assertSame('dropdown', $movie->type);
        self::assertSame('Which movie is your favorite?', $movie->label);
        self::assertSame(self::MOVIES, $movie->options);
        self::assertTrue($movie->required, 'a required field stays required: the review step never asks');
        self::assertSame(['pet', 'radio', 'Pet', 'Cat, Dog', false], self::shape($this->field(1, 'pet')));
        self::assertSame(['phase', 'text', 'Phase', '', false], self::shape($this->field(2, 'phase')), 'another listing is untouched');
    }

    public function testABlankLabelKeepsTheFieldsOwn(): void
    {
        $this->apply([['field_name' => 'favorite_movie', 'type' => 'dropdown', 'label' => '   ', 'options' => 'A, B']]);

        self::assertSame('Favorite movie', $this->field(1, 'favorite_movie')->label);
    }

    public function testOnlyThisListingsOwnFieldsAndKnownTypesAreChanged(): void
    {
        $before = $this->stored();

        $result = $this->apply([
            ['field_name' => 'phase', 'type' => 'dropdown', 'options' => 'New, Full'],         // listing 2's field
            ['field_name' => 'not_a_field', 'type' => 'dropdown', 'options' => 'A'],
            ['field_name' => 'favorite_movie', 'type' => 'textarea'],
            ['field_name' => 'favorite_movie', 'type' => 'evil'],
            ['field_name' => '', 'type' => 'dropdown'],
        ]);

        self::assertSame(['ok' => false, 'error' => 'No matching fields to update.'], $result);
        self::assertSame($before, $this->stored());
    }

    public function testALabelOver100CharactersChangesNothing(): void
    {
        $before = $this->stored();

        $result = $this->apply([
            ['field_name' => 'pet', 'type' => 'radio', 'label' => 'Pet', 'options' => 'Cat, Dog, Bird'],
            ['field_name' => 'favorite_movie', 'type' => 'dropdown', 'label' => str_repeat('é', 101), 'options' => self::MOVIES],
        ]);

        self::assertSame(['ok' => false, 'error' => 'A label can be at most 100 characters long. Nothing was changed.'], $result);
        self::assertSame($before, $this->stored(), 'not even the row before it');

        $this->apply([['field_name' => 'favorite_movie', 'type' => 'dropdown', 'label' => str_repeat('é', 100), 'options' => self::MOVIES]]);
        self::assertSame(str_repeat('é', 100), $this->field(1, 'favorite_movie')->label, '100 is allowed');
    }

    public function testOddPostedShapesAreSkippedWithoutAWarning(): void
    {
        $before = $this->stored();
        $odd    = [
            'not a list'         => '{"field_name": "favorite_movie"}',
            'a number'           => '5',
            'not JSON'           => 'favorite_movie=dropdown',
            'an empty list'      => '[]',
        ];
        foreach ($odd as $case => $posted) {
            $result = $this->quietly(fn(): array => self::json($this->applyRaw(['mappings_json' => $posted])));
            self::assertFalse($result['ok'], $case);
        }
        $array = $this->quietly(fn(): array => self::json($this->applyRaw(['mappings_json' => ['favorite_movie']])));
        self::assertSame(['ok' => false, 'error' => 'Nothing to apply.'], $array, 'an array instead of the JSON text');
        self::assertSame($before, $this->stored());

        // Entries that aren't objects, and values that aren't text, count as left out.
        $result = $this->quietly(fn(): array => $this->apply([
            5,
            'favorite_movie',
            ['field_name' => ['favorite_movie'], 'type' => 'dropdown'],
            ['field_name' => 'favorite_movie', 'type' => 'dropdown', 'label' => ['x'], 'options' => self::MOVIES],
        ]));
        self::assertSame(['ok' => true, 'updated' => 1], $result);
        self::assertSame(['favorite_movie', 'dropdown', 'Favorite movie', self::MOVIES, true], self::shape($this->field(1, 'favorite_movie')));
    }

    public function testAFailedSaveSaysSoAsJson(): void
    {
        $this->pdo->exec("CREATE TRIGGER no_saves BEFORE UPDATE ON owned BEGIN SELECT RAISE(ABORT, 'no saves'); END");
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_detect_types_log_' . uniqid('', true) . '.txt';
        $this->files[] = $log;
        $oldLog = ini_set('error_log', $log);

        try {
            $result = $this->apply([['field_name' => 'favorite_movie', 'type' => 'dropdown', 'options' => self::MOVIES]]);
        } finally {
            ini_set('error_log', (string) $oldLog);
        }

        self::assertSame(['ok' => false, 'error' => "Couldn't save the new field types because of a database error. Check the Current Fields list before trying again."], $result);
        self::assertStringContainsString("Detect Field Types: saving listing #1's fields failed", (string) file_get_contents($log));
    }

    public function testAnUnknownListingOrAGetRequestAppliesNothing(): void
    {
        $before   = $this->stored();
        $mappings = ['mappings_json' => json_encode([['field_name' => 'favorite_movie', 'type' => 'dropdown', 'options' => 'A']])];

        self::assertSame(['ok' => false, 'error' => 'Listing not found.'], self::json($this->applyRaw($mappings, '99')));
        $get = (new FieldController($this->app))->applyDetected(new Request([], $mappings, ['REQUEST_METHOD' => 'GET'], [], []), ['fid' => '1']);
        self::assertSame(['ok' => false, 'error' => 'Invalid request method.'], self::json($get));
        self::assertSame($before, $this->stored());
    }

    // ------------------------------------------------------------------

    private static function standInUploads(): void
    {
        if (!function_exists('Luster\Controllers\Admin\is_uploaded_file')) {
            eval(<<<'PHP'
                namespace Luster\Controllers\Admin;
                function is_uploaded_file(string $f): bool { return is_file($f); }
                PHP);
        }
    }

    /** @return array{name: string, type: string, tmp_name: string, error: int, size: int} */
    private function upload(string $contents): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_detect_types_' . uniqid('', true) . '.php';
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return ['name' => 'addform.inc.php', 'type' => 'application/x-php', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
    }

    /** @return array<string, mixed> */
    private function scan(array $files, string $listingId = '1'): array
    {
        $request = new Request([], [], ['REQUEST_METHOD' => 'POST'], $files, []);

        return self::json((new FieldController($this->app))->scanTemplate($request, ['fid' => $listingId]));
    }

    /** @return array<string, mixed> */
    private function apply(array $mappings): array
    {
        return self::json($this->applyRaw(['mappings_json' => json_encode($mappings, JSON_THROW_ON_ERROR)]));
    }

    private function applyRaw(array $post, string $listingId = '1'): Response
    {
        return (new FieldController($this->app))->applyDetected(new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []), ['fid' => $listingId]);
    }

    /**
     * Runs $call and fails on any warning or notice it raises.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function quietly(callable $call): mixed
    {
        $raised = [];
        set_error_handler(static function (int $level, string $message) use (&$raised): bool {
            $raised[] = $message;
            return true;
        });
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $raised);

        return $result;
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array
    {
        $data = json_decode($response->getBody(), true);
        self::assertIsArray($data, 'a JSON answer: ' . substr($response->getBody(), 0, 300));

        return $data;
    }

    private function fieldRepo(): FieldRepo
    {
        return new FieldRepo($this->app->getDatabase(), $this->app->getConfig());
    }

    private function field(int $listingId, string $name): AdditionalField
    {
        foreach ($this->fieldRepo()->getFieldsForListing($listingId) as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }
        self::fail("No field {$name} on listing {$listingId}");
    }

    /** @return list<mixed> */
    private static function shape(AdditionalField $field): array
    {
        return [$field->name, $field->type, $field->label, $field->options, $field->required];
    }

    /** Both listings' stored definitions, exactly as saved. */
    private function stored(): array
    {
        return $this->pdo->query('SELECT listingid, additional FROM owned ORDER BY listingid')->fetchAll();
    }
}
