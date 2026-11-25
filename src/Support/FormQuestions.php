<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The spam questions public forms ask, in place of the old sum (Captcha picks
 one and checks the answer):

  - Which list a form asks from. A collective form (scope 0) asks the
    collective's own list, or the 10 built-in questions while it has none. A
    listing's form asks that listing's own list when the owner has switched it
    on and it has at least one question; otherwise the collective's, then the
    built-ins. Before Migration 116 has run, every form asks the built-ins.
  - How an answer is matched (normalise()).
  - Reading the two editors' rows (fromEditor()): Settings, Spam Filtering for
    the collective, and the Security Questions on a listing's Forms tab.

 The built-ins are the same on every Luster site, and Luster is open source, so
 a bot made for Luster could carry their answers. An owner's own questions are
 the strong setting.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Database;
use Luster\Repositories\FormQuestionRepo;

final class FormQuestions
{
    /**
     * Used whenever the collective has no questions of its own. Every accepted
     * answer is listed: numbers match as typed, so both 4 and four are here.
     */
    public const BUILT_IN = [
        ['question' => 'What color is a red apple?',            'answers' => ['red']],
        ['question' => 'How many legs does a cat have?',         'answers' => ['4', 'four']],
        ['question' => 'What color is the sky on a clear day?',  'answers' => ['blue']],
        ['question' => 'What do bees make?',                     'answers' => ['honey']],
        ['question' => 'How many days are in a week?',           'answers' => ['7', 'seven']],
        ['question' => 'What is frozen water called?',           'answers' => ['ice']],
        ['question' => 'Which animal says "moo"?',               'answers' => ['cow']],
        ['question' => 'What is the opposite of "up"?',          'answers' => ['down']],
        ['question' => 'How many wheels does a bicycle have?',   'answers' => ['2', 'two']],
        ['question' => 'What color is snow?',                    'answers' => ['white']],
    ];

    /** The editors' limits. */
    public const MAX_QUESTIONS       = 50;
    public const MAX_QUESTION_LENGTH = 255;
    public const MAX_ANSWERS         = 10;
    public const MAX_ANSWER_LENGTH   = 100;

    private readonly FormQuestionRepo $repo;

    public function __construct(Database $db)
    {
        $this->repo = new FormQuestionRepo($db);
    }

    /**
     * The questions a form at $scope asks from: a listing's id, or 0 for a
     * collective form. Never empty. A failed read throws, the same as any other
     * read a form needs.
     *
     * @return list<array{question: string, answers: list<string>}>
     */
    public function forScope(int $scope): array
    {
        if (!$this->repo->ready()) {
            return self::BUILT_IN;
        }

        if ($scope !== FormQuestionRepo::COLLECTIVE && $this->repo->ownQuestionsOn($scope)) {
            $own = self::usable($this->repo->forScope($scope));
            if ($own !== []) {
                return $own;
            }
        }

        $collective = self::usable($this->repo->forScope(FormQuestionRepo::COLLECTIVE));

        return $collective !== [] ? $collective : self::BUILT_IN;
    }

    /**
     * An answer as it's compared: lower-case, trimmed, with runs of spaces made
     * one, without quote marks around it or . ! ? after it, and without a
     * leading "a ", "an " or "the ". So "A cow." matches cow, and "  RED " matches
     * red. Numbers stay as typed. An answer that's only punctuation comes out
     * empty, and an empty answer never matches.
     */
    public static function normalise(string $answer): string
    {
        $text = mb_strtolower($answer, 'UTF-8');
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        // Straight and curly quote marks, written as code points to keep the code ASCII.
        $quotes = '"\'\x{2018}\x{2019}\x{201C}\x{201D}';
        $text   = (string) preg_replace('/^[\s' . $quotes . ']+|[\s' . $quotes . '.!?]+$/u', '', $text);
        $text   = (string) preg_replace('/^(?:a|an|the) /u', '', $text);

        return trim($text);
    }

    /**
     * Reads an editor's rows: the Nth question box and the Nth answers box (the
     * accepted answers, separated by commas). A row with both boxes empty is
     * dropped. Returns the questions to save, or the first problem found, naming
     * the row the way the owner counts them on the page.
     *
     * @return array{0: list<array{question: string, answers: list<string>}>, 1: ?string}
     */
    public static function fromEditor(mixed $questionBoxes, mixed $answerBoxes): array
    {
        $rows      = self::editorRows($questionBoxes, $answerBoxes);
        $questions = [];

        foreach ($rows as $index => $row) {
            $number   = $index + 1;
            $question = trim($row['question']);
            $typed    = trim($row['answers']);

            if ($question === '' && $typed === '') {
                continue;
            }
            if ($question === '') {
                return [[], "Question {$number} has answers but no question. Fill in the question, or empty its answers to drop it."];
            }
            if (mb_strlen($question) > self::MAX_QUESTION_LENGTH) {
                return [[], "Question {$number} is too long. A question can be up to " . self::MAX_QUESTION_LENGTH . ' characters.'];
            }

            $answers = [];
            foreach (explode(',', $typed) as $answer) {
                $answer = trim($answer);
                if ($answer !== '') {
                    $answers[] = $answer;
                }
            }
            if ($answers === []) {
                return [[], "Question {$number} needs at least one accepted answer."];
            }
            if (count($answers) > self::MAX_ANSWERS) {
                return [[], "Question {$number} has more than " . self::MAX_ANSWERS . ' accepted answers.'];
            }
            foreach ($answers as $answer) {
                if (mb_strlen($answer) > self::MAX_ANSWER_LENGTH) {
                    return [[], "Question {$number} has an answer that's too long. An answer can be up to " . self::MAX_ANSWER_LENGTH . ' characters.'];
                }
                if (self::normalise($answer) === '') {
                    return [[], "Question {$number} has an answer that's only punctuation. Luster ignores quote marks and . ! ? when it checks an answer, so nothing would be left to match."];
                }
            }

            $questions[] = ['question' => $question, 'answers' => $answers];
        }

        if (count($questions) > self::MAX_QUESTIONS) {
            return [[], 'That is more than ' . self::MAX_QUESTIONS . ' questions. Please remove some.'];
        }

        return [$questions, null];
    }

    /**
     * The editor's boxes paired up as typed, for showing them again after a
     * refused save. Anything that isn't text counts as an empty box.
     *
     * @return list<array{question: string, answers: string}>
     */
    public static function editorRows(mixed $questionBoxes, mixed $answerBoxes): array
    {
        $questions = is_array($questionBoxes) ? array_values($questionBoxes) : [];
        $answers   = is_array($answerBoxes) ? array_values($answerBoxes) : [];

        $rows = [];
        for ($i = 0, $count = max(count($questions), count($answers)); $i < $count; $i++) {
            $rows[] = [
                'question' => is_string($questions[$i] ?? null) ? $questions[$i] : '',
                'answers'  => is_string($answers[$i] ?? null) ? $answers[$i] : '',
            ];
        }

        return $rows;
    }

    /**
     * Saved questions shaped as editor rows: the answers joined with commas.
     *
     * @param list<array{question: string, answers: list<string>}> $questions
     * @return list<array{question: string, answers: string}>
     */
    public static function asEditorRows(array $questions): array
    {
        return array_map(
            static fn(array $q): array => ['question' => $q['question'], 'answers' => implode(', ', $q['answers'])],
            $questions,
        );
    }

    /**
     * Leaves out a saved question nothing could ever match: no question text, or
     * no answer left once normalised. The editors never save one; this covers
     * rows changed by hand in the database.
     *
     * @param list<array{question: string, answers: list<string>}> $questions
     * @return list<array{question: string, answers: list<string>}>
     */
    private static function usable(array $questions): array
    {
        $usable = [];
        foreach ($questions as $question) {
            if (trim($question['question']) === '') {
                continue;
            }
            foreach ($question['answers'] as $answer) {
                if (self::normalise($answer) !== '') {
                    $usable[] = $question;
                    break;
                }
            }
        }

        return $usable;
    }
}
