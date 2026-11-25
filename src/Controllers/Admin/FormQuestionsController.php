<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Saves the spam questions public forms ask (FormQuestions): the collective's
 list from Settings, Spam Filtering, and a listing's own list and switch from
 the Security Questions on its Forms tab. Both editors are drawn by their own pages, which
 ask editorData() what to show.

 A save that breaks a rule (FormQuestions::fromEditor()) saves nothing. What
 was typed and the problem go in the session under OLD_KEY, and the page shows
 them again after the redirect.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\FormQuestionRepo;
use Luster\Repositories\ListingRepo;
use Luster\Support\FormQuestions;

final class FormQuestionsController
{
    /** A refused save: its scope, what was typed, the switch, and the problem. */
    public const OLD_KEY = 'lstr_questions_old';

    /** The Spam Questions tab of Settings > Spam Filtering, where the collective's questions are edited. */
    private const QUESTIONS_TAB = '/admin/settings?tab=spam-questions#panel-blacklist';

    /** Shown when Migration 116 hasn't run, so there's nowhere to save to yet. */
    public const NOT_READY = 'Spam questions need one more step after updating: go to Settings, System & Updates, and click Run migrations.';

    public function __construct(private readonly Application $app) {}

    // -----------------------------------------------------------------------
    // POST /admin/blacklist/questions
    // -----------------------------------------------------------------------

    /** Saves the collective's list. Saving it empty means the built-ins again. */
    public function saveCollective(Request $request, array $params): Response
    {
        $back = $this->app->getBaseUrl() . self::QUESTIONS_TAB;
        $repo = new FormQuestionRepo($this->app->getDatabase());
        if (!$repo->ready()) {
            return $this->refuse(self::NOT_READY, $back);
        }

        [$questions, $problem] = FormQuestions::fromEditor($request->post('q_question'), $request->post('q_answers'));
        if ($problem !== null) {
            return $this->keepTyped($request, FormQuestionRepo::COLLECTIVE, $problem, $back);
        }

        $repo->saveCollective($questions);
        $this->log($request, 'questions.collective.save', 'Saved the collective spam questions (' . count($questions) . ')');

        $this->app->getSession()->set('lstr_flash_success', $questions === []
            ? 'No questions saved, so your forms ask the built-in questions.'
            : 'Spam questions saved. Your forms ask them from now on.');

        return Response::redirect($back);
    }

    // -----------------------------------------------------------------------
    // POST /admin/blacklist/questions/reset
    // -----------------------------------------------------------------------

    /** Deletes the collective's list, so forms ask the built-in questions again. */
    public function resetCollective(Request $request, array $params): Response
    {
        $back = $this->app->getBaseUrl() . self::QUESTIONS_TAB;
        $repo = new FormQuestionRepo($this->app->getDatabase());
        if (!$repo->ready()) {
            return $this->refuse(self::NOT_READY, $back);
        }

        $repo->deleteScope(FormQuestionRepo::COLLECTIVE);
        $this->log($request, 'questions.collective.reset', 'Went back to the built-in spam questions');
        $this->app->getSession()->set('lstr_flash_success', 'Your forms ask the built-in questions again.');

        return Response::redirect($back);
    }

    // -----------------------------------------------------------------------
    // POST /admin/listings/{id}/questions
    // -----------------------------------------------------------------------

    /** Saves a listing's switch and its own list together. */
    public function saveListing(Request $request, array $params): Response
    {
        $id      = (int) ($params['id'] ?? 0);
        $db      = $this->app->getDatabase();
        $listing = (new ListingRepo($db, $this->app->getConfig()))->getById($id);
        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $back = $this->app->getBaseUrl() . '/admin/listings/' . $id . '/edit#tab-questions';
        $repo = new FormQuestionRepo($db);
        if (!$repo->ready()) {
            return $this->refuse(self::NOT_READY, $back);
        }

        $own = $request->post('own_questions') === '1';
        [$questions, $problem] = FormQuestions::fromEditor($request->post('q_question'), $request->post('q_answers'));
        if ($problem !== null) {
            return $this->keepTyped($request, $id, $problem, $back);
        }

        $repo->saveForListing($id, $own, $questions);
        $this->log($request, 'questions.listing.save', "Saved the spam questions for listing #{$id} ({$listing->title}): "
            . ($own ? 'its own' : "the collective's") . ', ' . count($questions) . ' saved');

        $this->app->getSession()->set('lstr_flash_success', match (true) {
            !$own           => "Security questions saved. This listing's forms ask the collective's questions.",
            $questions === [] => "Saved. This listing has no questions of its own yet, so its forms ask the collective's.",
            default         => "Security questions saved. This listing's forms ask its own questions from now on.",
        });

        return Response::redirect($back);
    }

    // -----------------------------------------------------------------------
    // For the pages that draw an editor
    // -----------------------------------------------------------------------

    /**
     * What an editor shows for $scope (a listing's id, or the collective's 0):
     *  - ready: false before Migration 116, when the page says to update first;
     *  - rows: the saved questions, or for a collective with none saved the
     *    built-ins, ready to edit, or what was typed into a refused save;
     *  - saved: how many questions are saved for $scope;
     *  - own: whether a listing asks its own questions;
     *  - error: why the last save was refused, or null.
     *
     * A refused save is shown once, and only on its own editor. Reading it here
     * clears it either way, so a stale one never turns up later.
     *
     * @return array{ready: bool, rows: list<array{question: string, answers: string}>, saved: int, own: bool, error: ?string}
     */
    public function editorData(int $scope): array
    {
        $session = $this->app->getSession();
        $old     = $session->get(self::OLD_KEY);
        $session->remove(self::OLD_KEY);

        $repo = new FormQuestionRepo($this->app->getDatabase());
        if (!$repo->ready()) {
            return ['ready' => false, 'rows' => [], 'saved' => 0, 'own' => false, 'error' => null];
        }

        $saved = $repo->forScope($scope);
        $rows  = FormQuestions::asEditorRows($saved);
        if ($scope === FormQuestionRepo::COLLECTIVE && $rows === []) {
            $rows = FormQuestions::asEditorRows(FormQuestions::BUILT_IN);
        }
        $own   = $scope !== FormQuestionRepo::COLLECTIVE && $repo->ownQuestionsOn($scope);
        $error = null;

        if (is_array($old) && ($old['scope'] ?? null) === $scope) {
            $rows  = FormQuestions::editorRows(
                array_column((array) ($old['rows'] ?? []), 'question'),
                array_column((array) ($old['rows'] ?? []), 'answers'),
            );
            $own   = ($old['own'] ?? false) === true;
            $error = is_string($old['error'] ?? null) ? $old['error'] : null;
        }

        return ['ready' => true, 'rows' => $rows, 'saved' => count($saved), 'own' => $own, 'error' => $error];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** Keeps what was typed and why it was refused, then goes back to the editor. */
    private function keepTyped(Request $request, int $scope, string $problem, string $back): Response
    {
        $this->app->getSession()->set(self::OLD_KEY, [
            'scope' => $scope,
            'rows'  => FormQuestions::editorRows($request->post('q_question'), $request->post('q_answers')),
            'own'   => $request->post('own_questions') === '1',
            'error' => $problem,
        ]);

        return Response::redirect($back);
    }

    private function refuse(string $message, string $back): Response
    {
        $this->app->getSession()->set('lstr_flash_error', $message);

        return Response::redirect($back);
    }

    private function log(Request $request, string $action, string $description): void
    {
        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id'),
            $action,
            $description,
            $request->ip(),
        );
    }
}
