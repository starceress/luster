<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\FormQuestionsController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\FormQuestionRepo;
use Luster\Support\FormQuestions;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The two spam question editors, through the real controller: Settings, Spam
 * Filtering for the collective, and a listing's Security Questions tab.
 */
final class FormQuestionsEditorTest extends TestCase
{
    private const LISTING = 3;

    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_questions_editor_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '',
                additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL)",
            "INSERT INTO owned (listingid, title, url, subject, dbtable) VALUES (3, 'Moon FL', 'https://fans.test/moon/', 'The Moon', 'fl_moon')",
            'CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, own_questions INTEGER NOT NULL DEFAULT 0)',
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    private function migrate(): void
    {
        $this->pdo->quiet('CREATE TABLE lstr_form_questions (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL DEFAULT 0,
            question TEXT NOT NULL, answers TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0)');
        $this->app->getDatabase()->forgetTables();
    }

    private function controller(): FormQuestionsController
    {
        return new FormQuestionsController($this->app);
    }

    private function repo(): FormQuestionRepo
    {
        return new FormQuestionRepo($this->app->getDatabase());
    }

    /** @param array<string,mixed> $body */
    private static function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    /** @return list<string> */
    private function logged(): array
    {
        return $this->pdo->query('SELECT action FROM lstr_activity_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    // ------------------------------------------------------------------
    // The collective's questions (Settings, Spam Filtering)
    // ------------------------------------------------------------------

    public function testWithNothingSavedTheEditorShowsTheBuiltInsReadyToEdit(): void
    {
        $this->migrate();
        $data = $this->controller()->editorData(FormQuestionRepo::COLLECTIVE);

        self::assertTrue($data['ready']);
        self::assertSame(0, $data['saved']);
        self::assertSame(FormQuestions::asEditorRows(FormQuestions::BUILT_IN), $data['rows']);
        self::assertSame('4, four', $data['rows'][1]['answers']);
        self::assertNull($data['error']);
    }

    public function testSavingTheCollectivesQuestions(): void
    {
        $this->migrate();
        $response = $this->controller()->saveCollective(self::post([
            'q_question' => ['Who runs this site?', '', 'What is our mascot?'],
            'q_answers'  => ['Star', '', 'Luna, a cat'],
        ]), []);

        self::assertSame('https://luster.test/admin/settings?tab=spam-questions#panel-blacklist', $response->getRedirectUrl());
        self::assertSame([
            ['question' => 'Who runs this site?', 'answers' => ['Star']],
            ['question' => 'What is our mascot?', 'answers' => ['Luna', 'a cat']],
        ], $this->repo()->forScope(FormQuestionRepo::COLLECTIVE));
        self::assertStringStartsWith('Spam questions saved', (string) ($_SESSION['lstr_flash_success'] ?? ''));
        self::assertSame(['questions.collective.save'], $this->logged());

        $data = $this->controller()->editorData(FormQuestionRepo::COLLECTIVE);
        self::assertSame(2, $data['saved']);
        self::assertSame([['question' => 'Who runs this site?', 'answers' => 'Star'], ['question' => 'What is our mascot?', 'answers' => 'Luna, a cat']], $data['rows']);
    }

    public function testARefusedSaveKeepsWhatWasTypedAndSavesNothing(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Kept?', 'answers' => ['yes']]]);

        $typed    = ['q_question' => ['New one?', 'Second?', ''], 'q_answers' => ['new', '', '']];
        $response = $this->controller()->saveCollective(self::post($typed), []);

        self::assertSame('https://luster.test/admin/settings?tab=spam-questions#panel-blacklist', $response->getRedirectUrl());
        self::assertSame([['question' => 'Kept?', 'answers' => ['yes']]], $this->repo()->forScope(0), 'The saved list is untouched');
        self::assertSame([], $this->logged());

        $data = $this->controller()->editorData(FormQuestionRepo::COLLECTIVE);
        self::assertSame('Question 2 needs at least one accepted answer.', $data['error']);
        self::assertSame([['question' => 'New one?', 'answers' => 'new'], ['question' => 'Second?', 'answers' => ''], ['question' => '', 'answers' => '']], $data['rows'], 'Every row as typed, blank ones too');
        self::assertSame(1, $data['saved']);

        $again = $this->controller()->editorData(FormQuestionRepo::COLLECTIVE);
        self::assertNull($again['error'], 'Shown once');
        self::assertSame([['question' => 'Kept?', 'answers' => 'yes']], $again['rows']);
    }

    public function testSavingNoQuestionsGoesBackToTheBuiltIns(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Gone soon?', 'answers' => ['yes']]]);

        $this->controller()->saveCollective(self::post(['q_question' => [''], 'q_answers' => ['']]), []);

        self::assertSame([], $this->repo()->forScope(0));
        self::assertStringContainsString('built-in questions', (string) ($_SESSION['lstr_flash_success'] ?? ''));
    }

    public function testGoingBackToTheBuiltInsLeavesListingsAlone(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Collective?', 'answers' => ['yes']]]);
        $this->repo()->saveForListing(self::LISTING, true, [['question' => 'Listing?', 'answers' => ['yes']]]);

        $response = $this->controller()->resetCollective(self::post([]), []);

        self::assertSame('https://luster.test/admin/settings?tab=spam-questions#panel-blacklist', $response->getRedirectUrl());
        self::assertSame([], $this->repo()->forScope(0));
        self::assertSame([['question' => 'Listing?', 'answers' => ['yes']]], $this->repo()->forScope(self::LISTING));
        self::assertTrue($this->repo()->ownQuestionsOn(self::LISTING));
        self::assertSame(['questions.collective.reset'], $this->logged());
    }

    // ------------------------------------------------------------------
    // A listing's Security Questions tab
    // ------------------------------------------------------------------

    public function testSavingAListingsSwitchAndQuestions(): void
    {
        $this->migrate();
        $data = $this->controller()->editorData(self::LISTING);
        self::assertSame([], $data['rows'], 'A listing starts empty, not with the built-ins');
        self::assertFalse($data['own']);

        $response = $this->controller()->saveListing(self::post([
            'own_questions' => '1',
            'q_question'    => ['Who is the hero?'],
            'q_answers'     => ['Yona'],
        ]), ['id' => (string) self::LISTING]);

        self::assertSame('https://luster.test/admin/listings/3/edit#tab-questions', $response->getRedirectUrl());
        self::assertTrue($this->repo()->ownQuestionsOn(self::LISTING));
        self::assertSame([['question' => 'Who is the hero?', 'answers' => ['Yona']]], $this->repo()->forScope(self::LISTING));
        self::assertSame([], $this->repo()->forScope(0), "The collective's list is untouched");
        self::assertSame(['questions.listing.save'], $this->logged());

        $data = $this->controller()->editorData(self::LISTING);
        self::assertTrue($data['own']);
        self::assertSame([['question' => 'Who is the hero?', 'answers' => 'Yona']], $data['rows']);

        // Unticked: the switch goes off, the questions stay for later.
        $this->controller()->saveListing(self::post(['q_question' => ['Who is the hero?'], 'q_answers' => ['Yona']]), ['id' => (string) self::LISTING]);
        self::assertFalse($this->repo()->ownQuestionsOn(self::LISTING));
        self::assertCount(1, $this->repo()->forScope(self::LISTING));
        self::assertStringContainsString("the collective's questions", (string) ($_SESSION['lstr_flash_success'] ?? ''));
    }

    public function testARefusedListingSaveKeepsTheSwitchAsTyped(): void
    {
        $this->migrate();
        $this->controller()->saveListing(self::post([
            'own_questions' => '1',
            'q_question'    => [''],
            'q_answers'     => ['orphan answer'],
        ]), ['id' => (string) self::LISTING]);

        self::assertFalse($this->repo()->ownQuestionsOn(self::LISTING), 'Nothing saved');

        $other = $this->controller()->editorData(FormQuestionRepo::COLLECTIVE);
        self::assertNull($other['error'], "Another editor doesn't show it");

        // ...and having been read, it's gone: it doesn't turn up on the listing later.
        $data = $this->controller()->editorData(self::LISTING);
        self::assertNull($data['error']);
        self::assertFalse($data['own']);

        // Straight back to the listing's own tab, it's there.
        $this->controller()->saveListing(self::post(['own_questions' => '1', 'q_question' => [''], 'q_answers' => ['orphan answer']]), ['id' => (string) self::LISTING]);
        $data = $this->controller()->editorData(self::LISTING);
        self::assertStringStartsWith('Question 1 has answers but no question', (string) $data['error']);
        self::assertTrue($data['own'], 'The box stays ticked');
        self::assertSame([['question' => '', 'answers' => 'orphan answer']], $data['rows']);
    }

    public function testAnUnknownListingIsNotFound(): void
    {
        $this->migrate();
        $response = $this->controller()->saveListing(self::post(['own_questions' => '1']), ['id' => '99']);

        self::assertSame(404, $response->getStatus());
        self::assertFalse($this->repo()->ownQuestionsOn(99));
    }

    // ------------------------------------------------------------------
    // Before Migration 116
    // ------------------------------------------------------------------

    public function testBeforeTheMigrationTheEditorsSayToUpdateFirst(): void
    {
        self::assertFalse($this->controller()->editorData(FormQuestionRepo::COLLECTIVE)['ready']);
        self::assertFalse($this->controller()->editorData(self::LISTING)['ready']);

        foreach ([
            fn() => $this->controller()->saveCollective(self::post(['q_question' => ['Q?'], 'q_answers' => ['a']]), []),
            fn() => $this->controller()->resetCollective(self::post([]), []),
            fn() => $this->controller()->saveListing(self::post(['own_questions' => '1', 'q_question' => ['Q?'], 'q_answers' => ['a']]), ['id' => (string) self::LISTING]),
        ] as $save) {
            unset($_SESSION['lstr_flash_error']);
            $save();
            self::assertSame(FormQuestionsController::NOT_READY, $_SESSION['lstr_flash_error'] ?? null);
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_fanlisting_settings')->fetchColumn(), 'The switch was never written');
        self::assertSame([], $this->logged());
    }

    // ------------------------------------------------------------------
    // The rows partial both pages draw
    // ------------------------------------------------------------------

    public function testTheRowsAreDrawnEscapedWithAnEmptyRowToCopy(): void
    {
        $qRows = [['question' => 'Is <b>this</b> "safe"?', 'answers' => 'yes, <i>no</i>']];
        ob_start();
        require dirname(__DIR__, 2) . '/templates/admin/_form-question-rows.php';
        $html = (string) ob_get_clean();

        self::assertStringContainsString('value="Is &lt;b&gt;this&lt;/b&gt; &quot;safe&quot;?"', $html);
        self::assertStringContainsString('value="yes, &lt;i&gt;no&lt;/i&gt;"', $html);
        self::assertStringNotContainsString('<b>this</b>', $html);
        self::assertSame(2, substr_count($html, 'name="q_question[]"'), 'The row, and the empty one in the <template>');
        self::assertStringContainsString('<template data-q-template>', $html);
        self::assertStringContainsString('data-q-add', $html);
    }
}
