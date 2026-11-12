<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The question on public forms: a simple sum. Its answer is kept with the form
 it was shown on (FormGuard), so every form shown, even two tabs of the same
 form, has its own question, and each gets one try.
*/

declare(strict_types=1);

namespace Luster\Core;

use Luster\Support\FormCheck;
use Luster\Support\FormGuard;

/**
 * Usage, in an embed showing a form:
 *  $formId   = $guard->open('join', $listingId);
 *  $question = Captcha::getQuestion($formId);
 *
 * And in the controller the form posts to, after FormGuard::check():
 *  $form = $guard->check($request, 'join', $listingId);
 *  if (!$form->ok() || !Captcha::validate($request->post('captcha_answer', ''), $form)) { ... }
 */
final class Captcha
{
    /**
     * A new sum for the form shown as $formId. Its answer is kept in that form's
     * entry (FormGuard::keepAnswer()); in preview mode, or for an id with no
     * entry, nothing is kept.
     *
     * Operands are 1 to 12. Subtraction puts the larger one first, and two equal
     * ones are added, so the answer is never below 1.
     */
    public static function getQuestion(string $formId): string
    {
        $a  = random_int(1, 12);
        $b  = random_int(1, 12);
        $op = random_int(0, 1) === 1 ? '+' : '-';

        if ($op === '-') {
            if ($a < $b) {
                [$a, $b] = [$b, $a];
            }
            if ($a === $b) {
                $op = '+';
            }
        }

        FormGuard::keepAnswer($formId, $op === '+' ? $a + $b : $a - $b);
        return "{$a} {$op} {$b}";
    }

    /** Whether $submitted is the answer kept with the form that passed FormGuard::check(). */
    public static function validate(mixed $submitted, FormCheck $form): bool
    {
        $expected  = $form->answer();
        $submitted = is_string($submitted) ? trim($submitted) : '';
        return is_int($expected) && preg_match('/^\d{1,4}$/', $submitted) === 1 && (int) $submitted === $expected;
    }
}
