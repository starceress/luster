<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 CSRF protection middleware. Runs on every POST request and checks
 the _csrf token field against the session-stored token. If the
 token is missing or invalid, it throws a CsrfException which the
 application converts into a 403 Forbidden response, unless the
 optional whenRefused hook answers that request instead. GET requests
 pass through untouched.
*/

declare(strict_types=1);

namespace Luster\Middleware;

use Luster\Core\CSRF;
use Luster\Core\CsrfException;
use Luster\Core\Request;
use Luster\Core\Response;
/**
 * CSRF token guard — rejects any POST request whose _csrf field is
 * missing or does not match the session-stored token.
 */
final class CsrfMiddleware
{
    /**
     * @param (\Closure(Request): ?Response)|null $whenRefused  Shown each refused POST first.
     *        A Response it returns is sent in place of the 403 page; the request still goes
     *        no further. Null keeps the 403. The admin panel uses it so a Link Checker form
     *        comes back to its page (LinkCheckerController::turnedAway()).
     */
    public function __construct(
        private readonly CSRF $csrf,
        private readonly ?\Closure $whenRefused = null,
    ) {}

    /**
     * @return Response|null  null means "continue"; a Response short-circuits.
     * @throws CsrfException  If the request is a POST with a missing/invalid token
     *                        and whenRefused has no Response for it.
     */
    public function process(Request $request): ?Response
    {
        if (!$request->isPost()) {
            return null;
        }

        $token = (string) $request->post('_csrf', '');

        if (!$this->csrf->validate($token)) {
            $instead = $this->whenRefused !== null ? ($this->whenRefused)($request) : null;
            if ($instead instanceof Response) {
                return $instead;
            }

            throw new CsrfException(
                'Invalid or missing CSRF token. Please reload the page and try again.'
            );
        }

        return null;
    }
}
