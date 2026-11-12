<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The spam questions public forms ask (lstr_form_questions, Migration 116):
 the collective's list (fanlisting_id 0) and each listing's own, plus the
 switch that makes a listing ask its own (lstr_fanlisting_settings.own_questions).

 Everything here is strict: a failed read or write throws, so a database
 problem can never look like "no questions saved". The one quiet case is an
 install that hasn't run Migration 116 yet, which ready() reports, so forms
 can ask the built-in questions until then (FormQuestions).
*/

declare(strict_types=1);

namespace Luster\Repositories;

use Luster\Core\Database;

final class FormQuestionRepo
{
    /** The fanlisting_id of the collective's list. */
    public const COLLECTIVE = 0;

    public function __construct(private readonly Database $db) {}

    /**
     * Whether Migration 116 has run. It adds the own_questions column before the
     * table, so the table being there means the column is too.
     */
    public function ready(): bool
    {
        return $this->db->tableExists('lstr_form_questions');
    }

    /**
     * The questions saved for $scope (a listing's id, or COLLECTIVE), in order.
     * Answers come back as saved, not normalised. Anything in the answers column
     * that isn't a list of text is left out.
     *
     * @return list<array{question: string, answers: list<string>}>
     */
    public function forScope(int $scope): array
    {
        $stmt = $this->db->prepare(
            'SELECT question, answers
             FROM lstr_form_questions
             WHERE fanlisting_id = :scope
             ORDER BY position ASC, id ASC'
        );
        $stmt->execute(['scope' => $scope]);

        $questions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['answers'], true);
            $answers = [];
            foreach (is_array($decoded) ? $decoded : [] as $answer) {
                if (is_string($answer)) {
                    $answers[] = $answer;
                }
            }
            $questions[] = ['question' => (string) $row['question'], 'answers' => $answers];
        }

        return $questions;
    }

    /**
     * Saves the collective's list, replacing the whole of it in one transaction.
     *
     * @param list<array{question: string, answers: list<string>}> $questions
     */
    public function saveCollective(array $questions): void
    {
        $this->inTransaction(function () use ($questions): void {
            $this->writeList(self::COLLECTIVE, $questions);
        });
    }

    /**
     * Saves a listing's switch and its list together, in one transaction.
     *
     * @param list<array{question: string, answers: list<string>}> $questions
     */
    public function saveForListing(int $listingId, bool $ownQuestions, array $questions): void
    {
        $this->inTransaction(function () use ($listingId, $ownQuestions, $questions): void {
            $this->writeOwnQuestions($listingId, $ownQuestions);
            $this->writeList($listingId, $questions);
        });
    }

    /**
     * Deletes $scope's questions: the collective going back to the built-ins, or
     * a listing being deleted.
     */
    public function deleteScope(int $scope): void
    {
        $this->db->prepare('DELETE FROM lstr_form_questions WHERE fanlisting_id = :scope')
            ->execute(['scope' => $scope]);
    }

    /** Whether listing $listingId asks its own questions. Off when it has no settings row. */
    public function ownQuestionsOn(int $listingId): bool
    {
        $stmt = $this->db->prepare('SELECT own_questions FROM lstr_fanlisting_settings WHERE fanlisting_id = :id');
        $stmt->execute(['id' => $listingId]);
        $value = $stmt->fetchColumn();

        return $value !== false && (int) $value === 1;
    }

    /** @param list<array{question: string, answers: list<string>}> $questions */
    private function writeList(int $scope, array $questions): void
    {
        $this->deleteScope($scope);

        $insert = $this->db->prepare(
            'INSERT INTO lstr_form_questions (fanlisting_id, question, answers, position)
             VALUES (:scope, :question, :answers, :position)'
        );
        foreach (array_values($questions) as $position => $question) {
            $insert->execute([
                'scope'    => $scope,
                'question' => $question['question'],
                'answers'  => json_encode(array_values($question['answers']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'position' => $position,
            ]);
        }
    }

    private function writeOwnQuestions(int $listingId, bool $on): void
    {
        // SQLite (the tests) spells "or update the row that's there" differently.
        $whenThere = $this->db->isSqlite()
            ? 'ON CONFLICT(fanlisting_id) DO UPDATE SET own_questions = excluded.own_questions'
            : 'ON DUPLICATE KEY UPDATE own_questions = VALUES(own_questions)';

        $this->db->prepare(
            "INSERT INTO lstr_fanlisting_settings (fanlisting_id, own_questions)
             VALUES (:id, :own)
             {$whenThere}"
        )->execute(['id' => $listingId, 'own' => $on ? 1 : 0]);
    }

    /** Runs $write in a transaction; anything that goes wrong rolls it all back and throws. */
    private function inTransaction(callable $write): void
    {
        $this->db->beginTransaction();
        try {
            $write();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
