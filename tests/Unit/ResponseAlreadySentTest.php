<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Response;
use PHPUnit\Framework\TestCase;

/**
 * Response::alreadySent(), for an action that sent its own headers and body (the
 * template import's downloads): send() then does nothing at all.
 *
 * PHP run from the command line keeps no headers, so the Content-Type itself is
 * checked over HTTP, in tests/RealDatabase/ImportCheck.php.
 */
final class ResponseAlreadySentTest extends TestCase
{
    /**
     * Sending it prints nothing and leaves the status the action set alone, where
     * any other response sets its own.
     *
     * @runInSeparateProcess
     */
    public function testSendingItDoesNothing(): void
    {
        http_response_code(206);
        ob_start();
        Response::alreadySent()->send();
        self::assertSame('', ob_get_clean());
        self::assertSame(206, http_response_code(), 'The status the action set is kept');
        self::assertTrue(Response::alreadySent()->isAlreadySent());

        ob_start();
        Response::html('<p>Hi</p>')->send();
        self::assertSame('<p>Hi</p>', ob_get_clean());
        self::assertSame(200, http_response_code(), 'Any other response sets its own');
        self::assertFalse(Response::html('')->isAlreadySent());
    }
}
