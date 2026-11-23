<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Runs the real JoinController::submit() on both schemas, with a chosen and a
 * generated password, and checks what a new join does now that every join
 * waits for approval:
 *  - the member is saved as pending (pending=1 / approved=0)
 *  - the fan gets one email, the join email, still showing the password
 *  - no "reset your password" follow-up email
 *  - the owner gets the new member notice, at the Contact Email because this listing
 *    has no address of its own (OwnerNoticeRecipientTest has the rest of that)
 *  - the listing's Last Updated date doesn't move
 *  - the fan sees the "awaiting approval" message
 *
 * Each case runs Support/join-controller-harness.php in a child PHP process
 * started with -d sendmail_path pointing at Support/capture-mail.php, so mail()
 * writes to a temp file and nothing is ever really sent. (sendmail_path can't
 * be changed once PHP is running, hence the child process.)
 */
final class JoinControllerSubmitTest extends TestCase
{
    private const MAIL_SEPARATOR = '--LSTR-MAIL-END--';

    /** @return array<string, array{0: string, 1: string}> */
    public static function joinCaseProvider(): array
    {
        return [
            'unprefixed schema, chosen password'    => ['owned', 'chosen'],
            'unprefixed schema, generated password' => ['owned', 'generated'],
            'standard schema, chosen password'      => ['enth', 'chosen'],
            'standard schema, generated password'   => ['enth', 'generated'],
        ];
    }

    /**
     * @dataProvider joinCaseProvider
     */
    public function testNewJoinIsPendingAndTheFanGetsOnlyTheJoinEmail(string $schema, string $passwordMode): void
    {
        [$result, $mails] = $this->runHarness($schema, $passwordMode);

        self::assertNull($result['error'], 'The controller should not throw');
        self::assertNull($result['flash_error'], 'The join should not be rejected');

        // Saved, and waiting for approval.
        self::assertCount(1, $result['members']);
        $member = $result['members'][0];
        if ($schema === 'owned') {
            self::assertSame(1, (int) $member['pending']);
        } else {
            self::assertSame(0, (int) $member['approved']);
        }
        self::assertSame(0, (int) $member['showemail'], 'Nobody agreed to show this address');

        // One email to the fan: the join email, which doesn't carry the password.
        self::assertCount(2, $mails, 'The join email and the notice to the owner');
        self::assertStringContainsString('New member joined', $mails[1]);
        self::assertStringContainsString('owner@example.com', $mails[1]);
        self::assertStringNotContainsString('set a new password', $mails[1], 'No reset email');
        self::assertStringContainsString('newfan@example.com', $mails[0]);
        self::assertStringContainsString('Thank you for joining', $mails[0]);
        self::assertStringNotContainsString('set a new password', $mails[0], 'No reset email');
        self::assertStringNotContainsString('Password:', $mails[0], "Luster's own join email doesn't send the password");
        self::assertStringNotContainsString('{fan_password}', $mails[0]);
        if ($passwordMode === 'chosen') {
            self::assertStringNotContainsString($result['chosen_password'], $mails[0]);
        }

        // Joining alone doesn't count as an update.
        self::assertSame('2020-01-01', $result['last_updated']);

        self::assertStringContainsString('awaiting approval', (string) $result['success_html']);
    }

    /**
     * @dataProvider joinCaseProvider
     */
    public function testAnOwnersOwnJoinEmailStillGetsThePassword(string $schema, string $passwordMode): void
    {
        [$result, $mails] = $this->runHarness($schema, $passwordMode, true);

        self::assertNull($result['error'], 'The controller should not throw');
        self::assertSame(1, preg_match('/Password:\s*(\S+)/', $mails[0], $m), 'A saved email that asks for the password gets it');
        if ($passwordMode === 'chosen') {
            self::assertSame($result['chosen_password'], $m[1]);
        }
        self::assertTrue(password_verify($m[1], (string) $result['members'][0]['password']),
            'The emailed password is the one saved for the member');
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<string>} harness result, captured mails
     */
    private function runHarness(string $schema, string $passwordMode, bool $ownersTemplate = false): array
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available');
        }

        $support  = __DIR__ . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR;
        $mailFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_join_mail_' . uniqid('', true) . '.txt';
        $logFile  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_join_log_' . uniqid('', true) . '.txt';

        // mail() runs this through the shell. On Windows, cmd.exe strips the
        // outer pair of quotes, so the whole command gets one extra pair.
        if (DIRECTORY_SEPARATOR === '\\') {
            $sendmail = '""' . PHP_BINARY . '" "' . $support . 'capture-mail.php" "' . $mailFile . '""';
        } else {
            $sendmail = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($support . 'capture-mail.php') . ' ' . escapeshellarg($mailFile);
        }

        $process = proc_open(
            [PHP_BINARY, '-d', 'sendmail_path=' . $sendmail, '-d', 'log_errors=1', '-d', 'error_log=' . $logFile,
                $support . 'join-controller-harness.php', $schema, $passwordMode, $ownersTemplate ? 'owners_template' : ''],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'Could not start the harness process');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $raw = is_file($mailFile) ? (string) file_get_contents($mailFile) : '';
        // A fatal error is always written to the child's own error log, and also to
        // stdout when php.ini has display_errors on. Read the log before deleting it.
        $errorLog = is_file($logFile) ? substr((string) file_get_contents($logFile), -4000) : '';
        foreach ([$mailFile, $logFile] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        self::assertSame(0, $exitCode, "Harness failed (exit {$exitCode}):\n" . $stderr . "\n" . substr($stdout, 0, 2000) . "\nPHP error log:\n" . $errorLog);
        $result = json_decode($stdout, true);
        self::assertIsArray($result, "Harness output was not JSON:\n" . $stdout . "\n" . $stderr . "\nPHP error log:\n" . $errorLog);

        $mails = array_values(array_filter(
            array_map('trim', explode(self::MAIL_SEPARATOR, $raw)),
            static fn(string $mail): bool => $mail !== '',
        ));

        return [$result, $mails];
    }
}
