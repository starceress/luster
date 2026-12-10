<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Check button beside each template box's Preview: checks the box's current
 text the way fans would get it and answers with what it found, as JSON.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Repositories\ListingRepo;
use Luster\Support\TemplateCheck\CheckContext;
use Luster\Support\TemplateCheck\CheckReport;
use Luster\Support\TemplateCheck\EmailReport;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\SiteChecks;
use Luster\Support\TemplateCheck\TemplateCheckDismissals;
use Luster\Support\TemplateCheck\TextPositions;

/**
 * One endpoint for every template page: POST scope (listing, global or collective),
 * listing_id on a listing's pages, template_type (the box's Preview type: 'rules' for
 * the Join Rules boxes) and template_html (the box's text as it is now). The saved
 * text, the listing's fields and the Global templates are read here (SiteChecks),
 * never taken from the form, so what's marked new is always "new since the last save".
 *
 * An email on the Emails page is scope email, with email_scope (the page's: global,
 * collective or a listing's id), template_type (the email's type), subject,
 * template_html (the body) and enabled ('1' while its switch is on).
 *
 * Answers {ok, source, note, findings, counts, new}: the report from
 * TemplateCheck::run() or EmailCheck::run() (positions in UTF-16 units, for
 * setSelectionRange(); an email's findings say which box they're in, subject or body),
 * how many findings there are of each level, and how many the saved text didn't have.
 * A refusal is {ok: false, error}. CsrfMiddleware checks the token, as on every POST.
 */
final class TemplateCheckController
{
    /** The scope an email on the Emails page is posted with. */
    private const EMAIL = 'email';

    /** A listing's boxes (Templates tab and Global Templates), by their Preview type. */
    public const LISTING_TYPES = [
        'members'              => 'members_template',
        'stats'                => 'stats_template',
        'affiliates_section'   => 'affiliates_section_template',
        'codes'                => 'codes_template',
        'newsfeed'             => 'newsfeed_template',
        'success'              => 'success_template',
        'join_form'            => 'join_form_template',
        'update_form'          => 'update_form_template',
        'reset_form'           => 'reset_form_template',
        'contact_form'         => 'contact_form_template',
        'codes_submit_form'    => 'codes_submit_form_template',
        'affiliate_apply_form' => 'affiliate_apply_form_template',
    ];

    /** Collective Templates' boxes, by their Preview type. */
    public const COLLECTIVE_TYPES = [
        'owned'                           => 'owned_template',
        'past_owned'                      => 'past_owned_template',
        'joined'                          => 'joined_template',
        'random'                          => 'random_listing_template',
        'latest'                          => 'latest_listing_template',
        'random-joined'                   => 'random_joined_listing_template',
        'latest-joined'                   => 'latest_joined_listing_template',
        'wishlist'                        => 'wishlist_template',
        'collective_stats'                => 'collective_stats_template',
        'collective_affiliates_section'   => 'collective_affiliates_section_template',
        'collective_codes'                => 'collective_codes_template',
        'collective_newsfeed'             => 'collective_newsfeed_template',
        'collective_success'              => 'collective_success_template',
        'collective_kim_list_overview'    => 'collective_kim_list_overview_template',
        'collective_kim_list_subject'     => 'collective_kim_list_subject_template',
        'collective_kim_list_grouped'     => 'collective_kim_list_grouped_template',
        'collective_contact_form'         => 'collective_contact_form_template',
        'collective_codes_submit_form'    => 'collective_codes_submit_form_template',
        'collective_affiliate_apply_form' => 'collective_affiliate_apply_form_template',
        'collective_adopt_form'           => 'collective_adoption_form_template',
        'collective_update_form'          => 'collective_update_form_template',
        'kim_signup_form'                 => 'kim_signup_form_template',
        'kim_update_form'                 => 'kim_update_form_template',
        'kim_reset_form'                  => 'kim_reset_form_template',
    ];

    public function __construct(private readonly Application $app) {}

    public function check(Request $request, array $params): Response
    {
        $scope = self::posted($request, 'scope');
        $type  = self::posted($request, 'template_type');
        $text  = TextPositions::normalise(self::posted($request, 'template_html'));

        if (strlen($text) > FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES) {
            return self::refuse('This template is longer than Luster can save (65,535 bytes). Shorten it, then press Check again.', 422);
        }

        $checks = new SiteChecks($this->app);
        $own    = $type === 'rules' ? SiteChecks::RULES : (self::LISTING_TYPES[$type] ?? '');
        try {
            $report = match ($scope) {
                CheckContext::LISTING    => $checks->listing((int) self::posted($request, 'listing_id'), $own, $text)
                    ?? self::refuse('This listing isn\'t there any more. Reload the page.', 404),
                CheckContext::GLOBAL     => $checks->global($own === SiteChecks::RULES ? $own : 'listing_default_' . $own, $text),
                CheckContext::COLLECTIVE => $checks->collective(self::COLLECTIVE_TYPES[$type] ?? '', $text),
                self::EMAIL              => $this->email($checks, $request, $type, $text),
                default                  => null,
            };
        } catch (\InvalidArgumentException) {
            $report = null;
        }
        if ($report instanceof Response) {
            return $report;
        }
        if ($report === null) {
            return self::refuse('Luster can\'t check this box. Reload the page, then press Check again.', 400);
        }

        // The template a finding is marked "on purpose" in (TemplateCheckDismissals).
        $where    = self::posted($request, 'email_scope');
        $template = match ($scope) {
            CheckContext::LISTING    => [TemplateCheckDismissals::LISTING, (int) self::posted($request, 'listing_id'), $own],
            CheckContext::GLOBAL     => [TemplateCheckDismissals::GLOBAL, 0, $own === SiteChecks::RULES ? $own : 'listing_default_' . $own],
            CheckContext::COLLECTIVE => [TemplateCheckDismissals::COLLECTIVE, 0, self::COLLECTIVE_TYPES[$type] ?? ''],
            default                  => match ($where) {
                'global'     => [TemplateCheckDismissals::GLOBAL_EMAIL, 0, $type],
                'collective' => [TemplateCheckDismissals::COLLECTIVE_EMAIL, 0, $type],
                default      => [TemplateCheckDismissals::EMAIL, (int) $where, $type],
            },
        };

        // A listing's empty box shows the Global template's findings, marked in that template.
        $inherited = match (true) {
            $scope === CheckContext::LISTING                => [TemplateCheckDismissals::GLOBAL, 0, $own === SiteChecks::RULES ? $own : 'listing_default_' . $own],
            $template[0] === TemplateCheckDismissals::EMAIL => [TemplateCheckDismissals::GLOBAL_EMAIL, 0, $type],
            default                                         => null,
        };

        return $report instanceof EmailReport
            ? $this->answerEmail($report, $template, $inherited)
            : $this->answer($report, $template, $inherited);
    }

    /**
     * POST /admin/templates/check/dismiss: marks one of a box's findings "on purpose", or
     * takes the mark off (undo = 1). The template is named the way the panel's answer gave
     * it (`mark`), the finding by its signature.
     */
    public function dismiss(Request $request, array $params): Response
    {
        $scope     = self::posted($request, 'scope');
        $listing   = self::posted($request, 'listing_id');
        $key       = self::posted($request, 'key');
        $signature = self::posted($request, 'signature');
        if (preg_match('/^[0-9]{1,10}$/', $listing) !== 1
            || !TemplateCheckDismissals::names($scope, (int) $listing, $key)
            || preg_match('/^[0-9a-f]{64}$/', $signature) !== 1) {
            return self::refuse('Luster can\'t mark this. Reload the page, then try again.', 400);
        }
        $db = $this->app->getDatabase();
        // New code before its migrations have run: the panel works, but there's nowhere to keep a mark.
        if (!$db->tableExists('lstr_template_check_dismissals')) {
            return self::refuse('Luster needs a database update before a finding can be marked. Run the migration page first (Luster needs Migration 125), then try again.', 409);
        }
        if ((int) $listing > 0 && (new ListingRepo($db, $this->app->getConfig()))->getById((int) $listing) === null) {
            return self::refuse('This listing isn\'t there any more. Reload the page.', 404);
        }

        $dismissals = new TemplateCheckDismissals($db);
        if (self::posted($request, 'undo') === '1') {
            $dismissals->undo($scope, (int) $listing, $key, $signature);
        } else {
            $dismissals->dismiss($scope, (int) $listing, $key, $signature);
        }
        return Response::json(['ok' => true]);
    }

    /** An email, from the Emails page's scope (email_scope) and the email as it is in the editor. */
    private function email(SiteChecks $checks, Request $request, string $type, string $body): EmailReport|Response|null
    {
        $where = self::posted($request, 'email_scope');
        [$scope, $listingId] = match (true) {
            $where === 'global'                             => [CheckContext::GLOBAL, 0],
            $where === 'collective'                         => [CheckContext::COLLECTIVE, 0],
            preg_match('/^[1-9][0-9]{0,9}$/', $where) === 1 => [CheckContext::LISTING, (int) $where],
            default                                         => [null, 0],
        };
        if ($scope === null) {
            return null;
        }

        $subject = TextPositions::normalise(self::posted($request, 'subject'));
        if (strlen($subject) > FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES) {
            return self::refuse('This subject is longer than Luster can save. Shorten it, then press Check again.', 422);
        }

        $email = ['subject' => $subject, 'body' => $body, 'enabled' => self::posted($request, 'enabled') === '1'];
        return $checks->email($scope, $listingId, $type, $email)
            ?? self::refuse('This listing isn\'t there any more. Reload the page.', 404);
    }

    /**
     * @param array{0: string, 1: int, 2: string}      $template
     * @param array{0: string, 1: int, 2: string}|null $inherited
     */
    private function answer(CheckReport $report, array $template, ?array $inherited): Response
    {
        $counts = [Finding::PROBLEM => 0, Finding::CHECK => 0, Finding::TIP => 0];
        $new    = 0;
        foreach ($report->findings as $finding) {
            $counts[$finding->level]++;
            if ($finding->new) {
                $new++;
            }
        }

        $answer = ['ok' => true] + $report->toArray() + ['counts' => $counts, 'new' => $new];
        return Response::json(TemplateCheckDismissals::marked($answer, $report->findings, $template, $this->dismissed(), $inherited));
    }

    /**
     * An email's report: its subject's findings, then its body's, each saying which box it's in.
     *
     * @param array{0: string, 1: int, 2: string}      $template
     * @param array{0: string, 1: int, 2: string}|null $inherited
     */
    private function answerEmail(EmailReport $report, array $template, ?array $inherited): Response
    {
        $answer = ['ok' => true] + $report->panel();
        return Response::json(TemplateCheckDismissals::marked($answer, array_merge($report->subject, $report->body), $template, $this->dismissed(), $inherited));
    }

    /**
     * Every finding marked "on purpose"; none when they can't be read, so a check never
     * fails over them.
     *
     * @return array<string, true>
     */
    private function dismissed(): array
    {
        try {
            return (new TemplateCheckDismissals($this->app->getDatabase()))->all();
        } catch (\Throwable $e) {
            error_log('[Luster] Reading the template check marks failed: ' . $e->getMessage());
            return [];
        }
    }

    private static function refuse(string $message, int $status): Response
    {
        return Response::json(['ok' => false, 'error' => $message], $status);
    }

    /** A posted value as text; anything else (a list, nothing) is ''. */
    private static function posted(Request $request, string $key): string
    {
        $value = $request->post($key, '');
        return is_string($value) ? $value : '';
    }
}
