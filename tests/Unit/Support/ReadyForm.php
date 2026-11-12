<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Core\Database;
use Luster\Support\FormGuard;

/**
 * A public form as if a fan opened it $age seconds ago (a minute, unless a test
 * says otherwise): its entry is in the session (FormGuard), with $answer kept
 * as its question's one accepted answer, the way Captcha keeps them. Tests that
 * post a new-submission form send fields() along with what the fan typed.
 */
final class ReadyForm
{
    /** @return array{_luster_form_id: string} */
    public static function fields(Database $db, string $formKey, int $scope, int|string $answer = '7', int $age = 60): array
    {
        $guard = new FormGuard($db, static fn(): int => time() - $age);
        $id    = $guard->open($formKey, $scope);
        FormGuard::keepAnswer($id, [(string) $answer]);
        return [FormGuard::ID_FIELD => $id];
    }
}
