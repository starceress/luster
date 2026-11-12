<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Captcha;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\FormQuestionRepo;
use Luster\Support\FormGuard;
use Luster\Support\FormQuestions;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The spam questions forms ask (FormQuestions, FormQuestionRepo, Captcha):
 * which list a form asks from, how answers match, the editors' rules, and the
 * question riding in the form's own entry.
 */
final class FormQuestionsTest extends TestCase
{
    private TracingPdo $pdo;
    private Database $db;
    private int $now = 1_800_000_000;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION  = [];
        $this->pdo = TracingPdo::memory();
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT NOT NULL PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, queue_updates INTEGER NOT NULL DEFAULT 0, own_questions INTEGER NOT NULL DEFAULT 0)');

        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_questions_cfg_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return [];');
        $this->db = new Database(new Config($cfg));
        unlink($cfg);
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
    }

    /** Migration 116's table, as SQLite has it. */
    private function migrate(): void
    {
        $this->pdo->exec('CREATE TABLE lstr_form_questions (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL DEFAULT 0,
            question TEXT NOT NULL, answers TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0)');
        $this->db->forgetTables();
    }

    private function repo(): FormQuestionRepo
    {
        return new FormQuestionRepo($this->db);
    }

    /** @return list<string> */
    private function asked(int $scope): array
    {
        return array_column((new FormQuestions($this->db))->forScope($scope), 'question');
    }

    private function builtIns(): array
    {
        return array_column(FormQuestions::BUILT_IN, 'question');
    }

    // ------------------------------------------------------------------
    // Which list a form asks from
    // ------------------------------------------------------------------

    public function testBeforeTheMigrationEveryFormAsksTheBuiltIns(): void
    {
        self::assertFalse($this->repo()->ready());
        self::assertSame($this->builtIns(), $this->asked(0));
        self::assertSame($this->builtIns(), $this->asked(3));
    }

    public function testTheBuiltInsUntilTheCollectiveSavesItsOwn(): void
    {
        $this->migrate();
        self::assertTrue($this->repo()->ready());
        self::assertSame($this->builtIns(), $this->asked(0), 'Nothing saved');

        $this->repo()->saveCollective([['question' => 'Who runs this site?', 'answers' => ['Star']]]);
        self::assertSame(['Who runs this site?'], $this->asked(0));
        self::assertSame(['Who runs this site?'], $this->asked(3), "A listing that's not switched on asks the collective's");
    }

    public function testAListingAsksItsOwnOnlyWhenSwitchedOnAndNotEmpty(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Collective?', 'answers' => ['yes']]]);

        $this->repo()->saveForListing(3, false, [['question' => 'Listing three?', 'answers' => ['yes']]]);
        self::assertSame(['Collective?'], $this->asked(3), 'Switched off: its own are saved but not asked');

        $this->repo()->saveForListing(3, true, [['question' => 'Listing three?', 'answers' => ['yes']]]);
        self::assertSame(['Listing three?'], $this->asked(3), 'Switched on');
        self::assertSame(['Collective?'], $this->asked(0), "The collective's forms aren't affected");
        self::assertSame(['Collective?'], $this->asked(4), 'Nor are other listings');

        $this->repo()->saveForListing(3, true, []);
        self::assertSame(['Collective?'], $this->asked(3), 'Switched on with none: the collective\'s');

        $this->repo()->deleteScope(0);
        self::assertSame($this->builtIns(), $this->asked(3), "No collective list either: the built-ins");
    }

    public function testASavedQuestionNothingCouldMatchIsLeftOut(): void
    {
        $this->migrate();
        // Rows the editors would never save, changed by hand in the database.
        $this->pdo->exec(
            "INSERT INTO lstr_form_questions (fanlisting_id, question, answers, position) VALUES
             (0, 'Only punctuation?', '[\"?!\"]', 0),
             (0, 'Not a list?', 'red', 1),
             (0, '   ', '[\"red\"]', 2)"
        );
        self::assertSame($this->builtIns(), $this->asked(0), 'None of them usable: the built-ins');

        $this->pdo->exec("INSERT INTO lstr_form_questions (fanlisting_id, question, answers, position) VALUES (0, 'Good one?', '[\"yes\", 7]', 3)");
        self::assertSame(['Good one?'], $this->asked(0));
        self::assertSame([['question' => 'Good one?', 'answers' => ['yes']]], array_slice($this->repo()->forScope(0), 3), 'Only text answers are read');
    }

    public function testTheSwitchIsSavedWithOrWithoutASettingsRow(): void
    {
        $this->migrate();
        self::assertFalse($this->repo()->ownQuestionsOn(5), 'No settings row: off');

        $this->repo()->saveForListing(5, true, []);
        self::assertTrue($this->repo()->ownQuestionsOn(5), 'A new row');

        $this->pdo->exec('UPDATE lstr_fanlisting_settings SET queue_updates = 1 WHERE fanlisting_id = 5');
        $this->repo()->saveForListing(5, false, []);
        self::assertFalse($this->repo()->ownQuestionsOn(5), 'The row there');
        self::assertSame(1, (int) $this->pdo->query('SELECT queue_updates FROM lstr_fanlisting_settings WHERE fanlisting_id = 5')->fetchColumn(), 'Nothing else in it changed');
    }

    public function testAFailedSaveChangesNothing(): void
    {
        $this->migrate();
        $this->repo()->saveForListing(3, false, [['question' => 'Old?', 'answers' => ['old']]]);

        $this->pdo->failOn = '/INSERT INTO lstr_form_questions/';
        try {
            $this->repo()->saveForListing(3, true, [['question' => 'New?', 'answers' => ['new']]]);
            self::fail('The save should have thrown');
        } catch (\Throwable) {
        }
        $this->pdo->failOn = null;

        self::assertSame([['question' => 'Old?', 'answers' => ['old']]], $this->repo()->forScope(3), 'The old list is still there');
        self::assertFalse($this->repo()->ownQuestionsOn(3), 'And the switch as it was');
    }

    public function testAFailedReadThrowsInsteadOfFallingBackToTheBuiltIns(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Mine?', 'answers' => ['yes']]]);
        $this->pdo->failOn = '/FROM lstr_form_questions/';

        $this->expectException(\PDOException::class);
        (new FormQuestions($this->db))->forScope(0);
    }

    // ------------------------------------------------------------------
    // Matching an answer
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function normalisedAnswers(): array
    {
        return [
            'article and full stop'  => ['A cow.', 'cow'],
            'capitals and spaces'    => ['  RED ', 'red'],
            'a word for a number'    => ['four', 'four'],
            'a number'               => ['4', '4'],
            'the, and !'             => ['The  Honey!', 'honey'],
            'an, and ?'              => ['an Ice?', 'ice'],
            'straight quotes'        => ['"blue"', 'blue'],
            'curly quotes'           => ["\u{201C}Blue\u{201D}", 'blue'],
            'quotes, then a stop'    => ['"cow".', 'cow'],
            'inner spaces squashed'  => ["snow   \t white", 'snow white'],
            'only punctuation'       => ['?!', ''],
            '"the" alone stays'      => ['the', 'the'],
            'accented capitals'      => ['ÉCLAIR', 'éclair'],
        ];
    }

    /** @dataProvider normalisedAnswers */
    public function testAnswersAreMatchedTheForgivingWay(string $typed, string $compared): void
    {
        self::assertSame($compared, FormQuestions::normalise($typed));
    }

    public function testTheBuiltInsAreAlreadyAsTheyreCompared(): void
    {
        foreach (FormQuestions::BUILT_IN as $question) {
            foreach ($question['answers'] as $answer) {
                self::assertSame($answer, FormQuestions::normalise($answer), $question['question']);
            }
        }
        self::assertCount(10, FormQuestions::BUILT_IN);
    }

    // ------------------------------------------------------------------
    // The question rides in the form's entry
    // ------------------------------------------------------------------

    private function guard(): FormGuard
    {
        return new FormGuard($this->db, fn(): int => $this->now);
    }

    private static function post(array $body): Request
    {
        return new Request([], $body, ['REQUEST_METHOD' => 'POST']);
    }

    public function testChangingTheQuestionsDoesntBreakAFormAlreadyShowing(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Which pet barks?', 'answers' => ['Dog', 'a puppy']]]);

        $guard    = $this->guard();
        $id       = $guard->open('contact_collective', 0);
        $question = Captcha::getQuestion($id, 0, new FormQuestions($this->db));
        self::assertSame('Which pet barks?', $question);
        self::assertSame(['dog', 'puppy'], $_SESSION[FormGuard::SESSION_KEY][$id]['answer'], 'Kept normalised');

        $this->repo()->saveCollective([['question' => 'Something else?', 'answers' => ['other']]]);
        $this->now += 5;

        self::assertTrue(Captcha::validate('The Puppy!', $guard->check(self::post([FormGuard::ID_FIELD => $id]), 'contact_collective', 0)));
    }

    public function testTwoTabsKeepTheirOwnQuestionsAndEachGetsOneTry(): void
    {
        $this->migrate();
        $this->repo()->saveForListing(3, true, [
            ['question' => 'Who is the hero?', 'answers' => ['Yona']],
            ['question' => 'Who guards her?',  'answers' => ['Hak']],
        ]);

        $guard = $this->guard();
        $shown = [];
        // Open forms until both questions are showing in their own tab.
        for ($i = 0; $i < 200 && count(array_unique($shown)) < 2; $i++) {
            $id         = $guard->open('join', 3);
            $shown[$id] = Captcha::getQuestion($id, 3, new FormQuestions($this->db));
        }
        self::assertCount(2, array_unique($shown), 'Both questions came up');
        $this->now += 5;

        $answers = ['Who is the hero?' => 'yona', 'Who guards her?' => 'hak'];
        $hero    = (string) array_search('Who is the hero?', $shown, true);
        $guards  = (string) array_search('Who guards her?', $shown, true);

        self::assertFalse(Captcha::validate($answers['Who guards her?'], $guard->check(self::post([FormGuard::ID_FIELD => $hero]), 'join', 3)), "The other tab's answer doesn't count");
        self::assertFalse(Captcha::validate($answers['Who is the hero?'], $guard->check(self::post([FormGuard::ID_FIELD => $hero]), 'join', 3)), 'And that try was used up');
        self::assertTrue(Captcha::validate($answers['Who guards her?'], $guard->check(self::post([FormGuard::ID_FIELD => $guards]), 'join', 3)), 'The other tab still has its own');
    }

    public function testAPreviewAsksAQuestionAndKeepsNothing(): void
    {
        $this->migrate();
        $this->repo()->saveCollective([['question' => 'Preview me?', 'answers' => ['ok']]]);
        $before = $_SESSION;

        $question = FormGuard::preview(function (): string {
            $id = $this->guard()->open('join', 0);
            return Captcha::getQuestion($id, 0, new FormQuestions($this->db));
        });

        self::assertSame('Preview me?', $question);
        self::assertSame($before, $_SESSION);
    }

    // ------------------------------------------------------------------
    // The editors' rules
    // ------------------------------------------------------------------

    public function testTheEditorReadsRowsAndDropsEmptyOnes(): void
    {
        [$questions, $problem] = FormQuestions::fromEditor(
            ['  What do bees make? ', '', 'Our mascot?', ''],
            ['honey', '   ', ' Luna , luna the cat,, ', ''],
        );

        self::assertNull($problem);
        self::assertSame([
            ['question' => 'What do bees make?', 'answers' => ['honey']],
            ['question' => 'Our mascot?',        'answers' => ['Luna', 'luna the cat']],
        ], $questions);

        self::assertSame([[], null], FormQuestions::fromEditor(null, 'not a list'), 'Nothing sent: nothing to save');
        self::assertSame([[], null], FormQuestions::fromEditor([['nested']], [42]), "Boxes that aren't text count as empty");
    }

    /** @return array<string, array{0: list<string>, 1: list<string>, 2: string}> */
    public static function refusedRows(): array
    {
        $tooManyAnswers = implode(',', range(1, FormQuestions::MAX_ANSWERS + 1));
        return [
            'answers, no question' => [['Fine?', ''], ['yes', 'orphan'], 'Question 2 has answers but no question'],
            'question, no answers' => [['', 'No answers?'], ['', ' , '], 'Question 2 needs at least one accepted answer'],
            'question too long'    => [[str_repeat('q', FormQuestions::MAX_QUESTION_LENGTH + 1)], ['yes'], 'Question 1 is too long'],
            'too many answers'     => [['Count?'], [$tooManyAnswers], 'Question 1 has more than 10 accepted answers'],
            'answer too long'      => [['Long?'], [str_repeat('a', FormQuestions::MAX_ANSWER_LENGTH + 1)], "Question 1 has an answer that's too long"],
            'only punctuation'     => [['Odd?'], ['yes, ?!'], "Question 1 has an answer that's only punctuation"],
        ];
    }

    /** @dataProvider refusedRows */
    public function testTheEditorRefusesARowThatBreaksARuleAndNamesIt(array $questionBoxes, array $answerBoxes, string $problem): void
    {
        [$questions, $found] = FormQuestions::fromEditor($questionBoxes, $answerBoxes);

        self::assertSame([], $questions, 'Nothing to save');
        self::assertStringStartsWith($problem, (string) $found);
    }

    public function testTheEditorTakesUpToFiftyQuestions(): void
    {
        $boxes = array_map(static fn(int $n): string => "Question {$n}?", range(1, FormQuestions::MAX_QUESTIONS));
        [$questions, $problem] = FormQuestions::fromEditor($boxes, array_fill(0, count($boxes), 'yes'));
        self::assertNull($problem);
        self::assertCount(FormQuestions::MAX_QUESTIONS, $questions);

        $boxes[] = 'One too many?';
        [$questions, $problem] = FormQuestions::fromEditor($boxes, array_fill(0, count($boxes), 'yes'));
        self::assertSame([], $questions);
        self::assertStringContainsString('more than 50 questions', (string) $problem);
    }

    public function testDeletingAListingDeletesItsQuestions(): void
    {
        // purgeListingData() can't run on SQLite (its codes cleanup is MySQL-only).
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/Admin/ListingController.php');
        self::assertMatchesRegularExpression('/\$formQuestions = new FormQuestionRepo\(\$db\);\s+if \(\$formQuestions->ready\(\)\) \{\s+\$formQuestions->deleteScope\(\$id\);/', $source);
    }
}
