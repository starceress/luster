<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Checks one email the way it goes out: a switched-off email or one without a subject
 is checked as what's sent instead, and what's new since it was saved is marked.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Repositories\EmailTemplateRepo;

/**
 * The Template Checker's way in for an email on the Emails page.
 *
 * Which email goes out follows EmailTemplateRepo::effective(): a switched-off email
 * sends nothing; one without a subject (nothing but spaces) isn't used at all, its body
 * included, and hands on to the Global email (a listing's own), then to Luster's own,
 * unless that email is off by default. The email that goes out is checked, marked with
 * where it comes from (Finding::from()).
 *
 * An email is plain text (Mailer), filled with one strtr(): a token it fills
 * (EmailCatalog) is replaced wherever it is, and anything else that reads as a token
 * goes out as typed. There are no blocks, and HTML tags aren't read as HTML.
 *
 * Findings the saved email didn't have are marked new, as TemplateCheck does.
 */
final class EmailCheck
{
    /** The tokens that put a password in an email. */
    private const PASSWORDS = ['{fan_password}', '{kim_password}'];

    /**
     * The link each email can't do without, by type: [token, its level, the message].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const LINKS = [
        'reset'             => ['{reset_url}', Finding::PROBLEM, 'Add {reset_url}. Without it, fans get no link to reset their password.'],
        'kim_reset'         => ['{reset_url}', Finding::PROBLEM, 'Add {reset_url}. Without it, fans get no link to reset their password.'],
        'collective_update' => ['{verify_url}', Finding::PROBLEM, 'Add {verify_url}. Without it, fans get no link to update their details.'],
        // ApprovalEmails only makes the link when the email has the token.
        'approve'           => ['{reset_url}', Finding::CHECK, 'Add {reset_url}. Without it, the fans you approve get no link to set their password.'],
        'kim_approved'      => ['{reset_url}', Finding::CHECK, 'Add {reset_url}. Without it, the people you approve get no link to set their password.'],
    ];

    /** An HTML tag or comment, as a fan would see it typed out. */
    private const HTML = '/<(?:!--|\/?[A-Za-z][A-Za-z0-9\-]*(?=[\s\/>])[^<>]*>)/';

    private function __construct() {}

    /**
     * @param string $type  the email's type (EmailTemplateRepo::TYPES)
     * @param string $scope CheckContext::LISTING (a listing's own), GLOBAL or COLLECTIVE
     * @param array{subject: string, body: string, enabled: bool}      $email  the email as it is in the editor
     * @param array{subject: string, body: string, enabled: bool}|null $global on a listing's own, the Global
     *                                                                         email of this type; null when
     *                                                                         none is saved (or elsewhere)
     * @param array{subject: string, body: string, enabled: bool}|null $saved  the email as last saved; null
     *                                                                         when none is saved
     * @throws \InvalidArgumentException for a type the catalog doesn't have, or one the scope doesn't offer
     */
    public static function run(string $type, string $scope, array $email, ?array $global, ?array $saved): EmailReport
    {
        if (EmailCatalog::tokens($type) === null || !self::inScope($type, $scope)) {
            throw new \InvalidArgumentException(sprintf('The template checker has no "%s" email in %s scope.', $type, $scope));
        }

        [$subject, $body, $source, $note] = self::check($type, $scope, $email, $global);

        // What the saved email has, checked the same way, when it could differ. No saved
        // email is one without a subject, which hands on.
        $before = $saved ?? ['subject' => '', 'body' => '', 'enabled' => true];
        if (self::differ($before, $email)) {
            [, , , , $savedSubject, $savedBody] = self::check($type, $scope, $before, $global);
            $subject = TemplateCheck::markNew($subject, $savedSubject);
            $body    = TemplateCheck::markNew($body, $savedBody);
        }

        return new EmailReport($source, $note, $subject, $body);
    }

    /** Whether the scope's Emails page has this email: a listing's and Global have the listing ones. */
    private static function inScope(string $type, string $scope): bool
    {
        return $scope === CheckContext::COLLECTIVE
            ? in_array($type, EmailTemplateRepo::COLLECTIVE_TYPES, true)
            : in_array($type, EmailTemplateRepo::LISTING_TYPES, true);
    }

    /**
     * @param array{subject: string, body: string, enabled: bool} $a
     * @param array{subject: string, body: string, enabled: bool} $b
     */
    private static function differ(array $a, array $b): bool
    {
        return $a['enabled'] !== $b['enabled']
            || TextPositions::normalise($a['subject']) !== TextPositions::normalise($b['subject'])
            || TextPositions::normalise($a['body']) !== TextPositions::normalise($b['body']);
    }

    /**
     * The findings for the email that goes out instead of this one, in its subject and
     * its body, where it comes from, the note, and how often each finding comes up in
     * all in the subject and in the body (TemplateChecker::counts()).
     *
     * @param array{subject: string, body: string, enabled: bool}      $email
     * @param array{subject: string, body: string, enabled: bool}|null $global
     * @return array{0: list<Finding>, 1: list<Finding>, 2: ?string, 3: string, 4: array<string, int>, 5: array<string, int>}
     */
    private static function check(string $type, string $scope, array $email, ?array $global): array
    {
        if (!$email['enabled']) {
            return [[], [], null, 'Switched off: this email isn\'t sent.', [], []];
        }
        if (trim($email['subject']) !== '') {
            [$subject, $body, $subjectCounts, $bodyCounts] = self::checkEmail($type, $scope, $email['subject'], $email['body'], Finding::IN_BOX);
            return [$subject, $body, Finding::IN_BOX, '', $subjectCounts, $bodyCounts];
        }

        // No subject: this email isn't used, so its body isn't sent either. The Check says
        // what goes out instead: Check All Templates shows it without the note.
        $unused = static fn(string $instead): array => trim($email['body']) === '' ? [] : [new Finding(
            Finding::CHECK,
            'email_body_unused',
            'Add a subject to send this text, or empty the box. Without a subject, ' . $instead,
        )];

        if ($scope === CheckContext::LISTING && $global !== null) {
            if (!$global['enabled']) {
                $found = $unused('nothing is sent: the Global email is switched off.');
                return [[], $found, null, 'Empty subject: this listing uses the Global email, which is switched off, so nothing is sent.', [], TemplateChecker::counts($found)];
            }
            if (trim($global['subject']) !== '') {
                $found = $unused('fans get the Global email instead.');
                [$subject, $body, $subjectCounts, $bodyCounts] = self::checkEmail($type, $scope, $global['subject'], $global['body'], Finding::IN_GLOBAL);
                return [$subject, [...$found, ...$body], Finding::IN_GLOBAL, 'Empty subject: this listing sends the Global email, so that one is checked.', $subjectCounts, TemplateChecker::counts($found) + $bodyCounts];
            }
        }

        if (in_array($type, EmailTemplateRepo::DISABLED_BY_DEFAULT, true)) {
            $found = $unused('nothing is sent: Luster has no email of its own for this.');
            return [[], $found, null, 'Empty subject, and Luster has no email of its own for this, so nothing is sent.', [], TemplateChecker::counts($found)];
        }
        $found      = $unused('fans get Luster\'s own email instead.');
        $collective = $scope === CheckContext::COLLECTIVE;
        [$subject, $body, $subjectCounts, $bodyCounts] = self::checkEmail(
            $type,
            $scope,
            $collective ? EmailTemplateRepo::collectiveDefaultSubject($type) : EmailTemplateRepo::defaultSubject($type),
            $collective ? EmailTemplateRepo::collectiveDefaultBody($type) : EmailTemplateRepo::defaultBody($type),
            Finding::IN_BUILT_IN,
        );
        $note = match ($scope) {
            CheckContext::LISTING => 'Empty subject: this listing sends Luster\'s own email, so that one is checked.',
            CheckContext::GLOBAL  => 'Empty subject: listings without their own send Luster\'s own email, so that one is checked.',
            default               => 'Empty subject: Luster sends its own email, so that one is checked.',
        };
        return [$subject, [...$found, ...$body], Finding::IN_BUILT_IN, $note, $subjectCounts, TemplateChecker::counts($found) + $bodyCounts];
    }

    /**
     * The findings in one email's subject and body, placed in each and marked with where
     * the email comes from. What the email needs is said on the body. Each box's are
     * ordered and cut as a page template's are (TemplateChecker::ordered()), before
     * they're placed, and counted before they're cut (TemplateChecker::counts()).
     *
     * @return array{0: list<Finding>, 1: list<Finding>, 2: array<string, int>, 3: array<string, int>}
     */
    private static function checkEmail(string $type, string $scope, string $subject, string $body, string $source): array
    {
        $budget  = new WorkBudget();
        $found   = [self::checkText($type, $scope, $subject, $budget), self::checkText($type, $scope, $body, $budget)];

        // Each box is filled on its own, so a link token has to be whole in one of them.
        [$token, $level, $message] = self::LINKS[$type] ?? [null, '', ''];
        if ($token !== null && !str_contains($subject, $token) && !str_contains($body, $token)) {
            array_unshift($found[1], new Finding($level, 'needs:' . trim($token, '{}'), $message));
        }

        $counts = [];
        foreach ([$subject, $body] as $i => $text) {
            $counts[$i] = TemplateChecker::counts($found[$i]);
            $normal     = TextPositions::normalise($text);
            $findings   = TextPositions::place($normal, TemplateChecker::ordered($found[$i]), mb_check_encoding($normal, 'UTF-8'));
            $found[$i]  = $source === Finding::IN_BOX
                ? $findings
                : array_map(static fn(Finding $finding): Finding => $finding->from($source), $findings);
        }
        return [$found[0], $found[1], $counts[0], $counts[1]];
    }

    /**
     * Every token this email doesn't fill (Enthusiast's $$name$$ ones too), each token
     * it always leaves empty or that puts a password in it (once each), and its first
     * HTML tag. Not placed yet.
     *
     * @return list<Finding>
     */
    private static function checkText(string $type, string $scope, string $text, WorkBudget $budget): array
    {
        $text     = TextPositions::normalise($text);
        $known    = (array) EmailCatalog::tokens($type);
        $empty    = EmailCatalog::alwaysEmpty($type, $scope === CheckContext::COLLECTIVE);
        $findings = [];
        $said     = [];
        $guesses  = [];

        preg_match_all(TemplateScanner::TOKEN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            [$raw, $offset] = $match[0];
            if (in_array($raw, $known, true)) {
                if (isset($said[$raw])) {
                    continue;
                }
                $said[$raw] = true;
                if (in_array($raw, $empty, true)) {
                    $findings[] = new Finding(Finding::CHECK, 'email_empty_token', sprintf(
                        'Take out %s: it\'s always empty in this email.',
                        $raw,
                    ), null, $offset, strlen($raw), $raw);
                } elseif (in_array($raw, self::PASSWORDS, true)) {
                    $findings[] = new Finding(Finding::TIP, 'token_tip', sprintf(
                        'Use {reset_url} instead of %s, so fans choose their own password. An emailed password stays in their inbox.',
                        $raw,
                    ), null, $offset, strlen($raw), $raw);
                }
                continue;
            }

            if (preg_match('/\A\{\/?(?:if|each)_/', $raw) === 1) {
                $findings[] = new Finding(Finding::PROBLEM, 'email_block', sprintf(
                    'Take out %s. Emails can\'t show or hide parts, so it goes out exactly as typed.',
                    $raw,
                ), null, $offset, strlen($raw), $raw);
                continue;
            }
            if (!array_key_exists($raw, $guesses)) {
                $guesses[$raw] = $budget->suggest > 0 ? self::suggest($type, $raw, $known, $budget) : null;
            }
            $findings[] = new Finding(Finding::PROBLEM, 'unknown_token', sprintf(
                'Fix or take out %s. Luster doesn\'t fill it in this email, so it goes out exactly as typed.',
                $raw,
            ), $guesses[$raw], $offset, strlen($raw), $raw);
        }

        // Enthusiast's tokens, as an email pasted from an Enthusiast site has them.
        preg_match_all('/\$\$[A-Za-z_]{1,64}\$\$/', $text, $enthusiast, PREG_OFFSET_CAPTURE);
        foreach ($enthusiast[0] as [$written, $offset]) {
            $findings[] = new Finding(Finding::PROBLEM, 'unknown_token', sprintf(
                'Fix or take out %s. Luster doesn\'t fill it in this email, so it goes out exactly as typed.',
                $written,
            ), TokenHints::oldName($written, 'email:' . $type, $known), $offset, strlen($written), $written);
        }

        if (preg_match(self::HTML, $text, $tag, PREG_OFFSET_CAPTURE) === 1) {
            [$written, $offset] = $tag[0];
            $findings[] = new Finding(Finding::TIP, 'email_html', sprintf(
                'Take out HTML such as %s. Emails go out as plain text, so it shows exactly as typed.',
                strlen($written) > 40 ? mb_strcut($written, 0, 37, 'UTF-8') . '...' : $written,
            ), null, $offset, strlen($written), $written);
        }

        return $findings;
    }

    /**
     * "Did you mean {fan_name}?" for the closest token this email fills, or the one an
     * old script's name stands for (TokenHints), or a word that the token belongs to
     * other emails.
     *
     * @param list<string> $known
     */
    private static function suggest(string $type, string $raw, array $known, WorkBudget $budget): ?string
    {
        $closest = Suggestions::closest($raw, $known, $budget);
        if ($closest !== null) {
            return "Did you mean {$closest}?";
        }
        $old = TokenHints::oldName($raw, 'email:' . $type, $known);
        if ($old !== null) {
            return $old;
        }
        foreach (EmailCatalog::types() as $other) {
            if (in_array($raw, (array) EmailCatalog::tokens($other), true)) {
                return "{$raw} is filled in other emails, but not in this one.";
            }
        }
        return null;
    }
}
