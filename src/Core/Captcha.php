<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The question on public forms. It comes from the owner's spam questions, or
 the built-in ones (FormQuestions). Its accepted answers are kept with the
 form it was shown on (FormGuard), so every form shown, even two tabs of the
 same form, has its own question, and each gets one try.
*/

declare(strict_types=1);

namespace Luster\Core;

use Luster\Support\FormCheck;
use Luster\Support\FormGuard;
use Luster\Support\FormQuestions;

/**
 * Usage, in an embed showing a form:
 *  $formId   = $guard->open('join', $listingId);
 *  $question = Captcha::getQuestion($formId, $listingId, new FormQuestions($db));
 *
 * And in the controller the form posts to, after FormGuard::check():
 *  $form = $guard->check($request, 'join', $listingId);
 *  if (!$form->ok() || !Captcha::validate($request->post('captcha_answer', ''), $form)) { ... }
 */
final class Captcha
{
    /** Longer than any accepted answer can be (FormQuestions::MAX_ANSWER_LENGTH, 4 bytes a character). */
    private const MAX_SUBMITTED_BYTES = 400;

    /**
     * A question, picked at random, for the form shown as $formId. It comes from
     * the list a form at $scope asks (the listing, or 0 for a collective form).
     *
     * Its accepted answers, normalised, are kept in that form's entry
     * (FormGuard::keepAnswer()), so changing the questions later can't break a
     * form already showing. In preview mode, or for an id with no entry, nothing
     * is kept.
     */
    public static function getQuestion(string $formId, int $scope, FormQuestions $questions): string
    {
        $list   = $questions->forScope($scope);
        $picked = $list[random_int(0, count($list) - 1)];

        $answers = [];
        foreach ($picked['answers'] as $answer) {
            $normalised = FormQuestions::normalise($answer);
            if ($normalised !== '' && !in_array($normalised, $answers, true)) {
                $answers[] = $normalised;
            }
        }

        FormGuard::keepAnswer($formId, $answers);

        return $picked['question'];
    }

    /** Whether $submitted is one of the answers kept with the form that passed FormGuard::check(). */
    public static function validate(mixed $submitted, FormCheck $form): bool
    {
        $accepted = $form->answer();
        if (!is_array($accepted) || !is_string($submitted) || strlen($submitted) > self::MAX_SUBMITTED_BYTES) {
            return false;
        }

        $given = FormQuestions::normalise($submitted);

        return $given !== '' && in_array($given, $accepted, true);
    }
}
