<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Every template and email in use, checked at once (the Check All Templates page and the
 Dashboard's banner). It's saved, and built again only after a change
 (TemplateCheckRevision), a Luster or checker update, or a week.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Addons\Rules\ActiveRules;
use Luster\Addons\Rules\RuleSet;
use Luster\Addons\Rules\RulesRepo;
use Luster\Core\Application;
use Luster\Core\Version;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\MemberTableClaims;

/**
 * Grouped by where the text lives:
 *
 *  - a listing's own template, Join Rules or email (LISTING);
 *  - a Global template, Global rules or Global email (GLOBAL): a template is checked once
 *    for every listing that uses it, since their fields and Country differ, and listed once
 *    with those listings; a finding only some of them get names them;
 *  - a Global template every listing has replaced (UNUSED): listed, never counted;
 *  - a Collective template or email (COLLECTIVE).
 *
 * A box of nothing but spaces hands on, like an empty one; Luster's own templates and
 * layouts aren't listed. Only Problems and Checks are kept.
 *
 * The saved copy is used while it was built for the current revision, by this checker and
 * this Luster, less than a week ago. A rebuild reads the revision, then whether an import is
 * running (MemberTableClaims' lock), then everything else; it's saved for that revision,
 * and only when no import was running, so nothing it read can be half an import. Each
 * template's own result is kept with it, by everything the check reads, so a rebuild after
 * one edit checks only what changed.
 */
final class AllTemplatesReport
{
    /** A saved report older than this, in seconds, is built again: a net for edits made outside Luster. */
    public const MAX_AGE = 604800;

    public const LISTING    = 'listing';
    public const GLOBAL     = 'global';
    public const UNUSED     = 'unused';
    public const COLLECTIVE = 'collective';

    /** A template group's kinds: a template box, Join Rules, an email. */
    public const TEMPLATE = 'template';
    public const RULES    = 'rules';
    public const EMAIL    = 'email';

    public function __construct(private readonly Application $app) {}

    /**
     * The report to show: the saved one while it's current, otherwise built again.
     *
     * @return array{built_at: int, groups: list<array<string, mixed>>}
     */
    public function current(): array
    {
        $db       = $this->app->getDatabase();
        $revision = TemplateCheckRevision::current($db);
        $saved    = $this->load();
        if ($saved !== null
            && $saved['revision'] === $revision
            && $saved['catalog'] === TemplateCatalog::VERSION
            && $saved['version'] === Version::CURRENT
            && $saved['built_at'] > time() - self::MAX_AGE) {
            return $saved['report'];
        }

        // What another checker or Luster saved is checked again: its findings may differ,
        // or be in other words.
        $same      = $saved !== null && $saved['catalog'] === TemplateCatalog::VERSION && $saved['version'] === Version::CURRENT;
        $importing = $this->importRunning();
        $results   = [];
        $report    = $this->build($same ? $saved['results'] : [], $results);
        if (!$importing) {
            $this->save($revision, $report, $results);
        }
        return $report;
    }

    /**
     * How many Problems the templates in use have: what the Dashboard's banner counts.
     *
     * @param array{groups: list<array<string, mixed>>} $report
     */
    public static function problems(array $report): int
    {
        $problems = 0;
        foreach ($report['groups'] as $group) {
            if ($group['where'] === self::UNUSED) {
                continue;
            }
            foreach ($group['findings'] as $finding) {
                $problems += $finding['level'] === Finding::PROBLEM ? 1 : 0;
            }
        }
        return $problems;
    }

    /**
     * The report without the findings marked "on purpose" (TemplateCheckDismissals::all()),
     * and without a template left with none.
     *
     * @param array{built_at: int, groups: list<array<string, mixed>>} $report
     * @param array<string, true> $dismissed
     * @return array{built_at: int, groups: list<array<string, mixed>>}
     */
    public static function withoutDismissed(array $report, array $dismissed): array
    {
        $groups = [];
        foreach ($report['groups'] as $group) {
            $group['findings'] = array_values(array_filter(
                $group['findings'],
                static fn(array $finding): bool => !isset($dismissed[TemplateCheckDismissals::key($group['scope'], (int) $group['listing_id'], $group['key'], $finding['signature'])]),
            ));
            if ($group['findings'] !== []) {
                $groups[] = $group;
            }
        }
        $report['groups'] = $groups;
        return $report;
    }

    /** Templates and emails whose pages only work while their add-on is on, by add-on. */
    private const ADDON_TEMPLATES = [
        'Kim'      => [
            'kim_signup_form_template', 'kim_update_form_template', 'kim_reset_form_template',
            'collective_kim_list_overview_template', 'collective_kim_list_subject_template', 'collective_kim_list_grouped_template',
            EmailTemplateRepo::TYPE_KIM_SIGNUP, EmailTemplateRepo::TYPE_KIM_APPLIED, EmailTemplateRepo::TYPE_KIM_APPROVED,
            EmailTemplateRepo::TYPE_KIM_UPDATE, EmailTemplateRepo::TYPE_KIM_RESET, EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE,
        ],
        'Adoption' => [
            'collective_adoption_form_template',
            EmailTemplateRepo::TYPE_ADOPTION_APPLIED, EmailTemplateRepo::TYPE_ADOPTION_APPROVED, EmailTemplateRepo::TYPE_ADOPTION_REJECTED,
        ],
        'Newsfeed' => ['newsfeed_template', 'collective_newsfeed_template'],
        'Wishlist' => ['wishlist_template'],
    ];

    /**
     * Builds the report from what's saved now. $earlier holds each template's result from
     * the last build; $results gets this build's. Everything is read straight from its
     * table, so a read that fails stops the build (and nothing is saved) instead of
     * looking like an empty box.
     *
     * @param array<string, list<array<string, mixed>>> $earlier
     * @param array<string, list<array<string, mixed>>> $results
     * @return array{built_at: int, groups: list<array<string, mixed>>}
     */
    private function build(array $earlier, array &$results): array
    {
        $db       = $this->app->getDatabase();
        $config   = $this->app->getConfig();
        $listings = (new ListingRepo($db, $config))->getAll();
        $fields   = (new FieldRepo($db, $config))->getAllFields();
        $own      = [];
        foreach ($this->rows('SELECT * FROM lstr_fanlisting_settings') as $row) {
            $own[(int) $row['fanlisting_id']] = $row;
        }
        $site   = array_column($this->rows('SELECT setting_key, setting_value FROM lstr_site_settings'), 'setting_value', 'setting_key');
        $addons = array_column($this->rows('SELECT addon_key FROM lstr_addons'), 'addon_key');

        // An add-on that's off: its pages show nothing, so its templates aren't in use.
        $off = [];
        foreach (self::ADDON_TEMPLATES as $addon => $keys) {
            if (!in_array($addon, $addons, true)) {
                $off += array_fill_keys($keys, true);
            }
        }

        // Join Rules: what each listing shows, decided as the pages decide it (ActiveRules::pick()).
        $rulesOn     = in_array('Rules', $addons, true);
        $rules       = $rulesOn ? new RulesRepo($db) : null;
        $globalBody  = (string) ($site['rules_global_body'] ?? '');
        $globalRules = trim($globalBody) === '' ? null : new RuleSet(id: 0, fanlistingId: 0, body: $globalBody, enabled: true, version: 1, updatedAt: '', useGlobal: true);
        $mode        = self::rulesMode($site);

        $check = function (string $kind, array $inputs, callable $run) use ($earlier, &$results): array {
            $key = hash('sha256', serialize([$kind, $inputs, TemplateCatalog::VERSION, Version::CURRENT]));
            $results[$key] = $earlier[$key] ?? $run();
            return $results[$key];
        };

        $groups = [];
        $users  = [];
        foreach ($listings as $listing) {
            $id      = (int) $listing->id;
            $row     = $own[$id] ?? [];
            $mine    = $fields[$id] ?? [];
            $country = (bool) ($row['country_field_enabled'] ?? true);

            $boxes = [];
            foreach (SiteChecks::LISTING_KEYS as $key) {
                // Read the way the pages read it (ListingSettingsRepo::getTemplates()).
                $text = $row[$key] ?? null;
                if ($text !== null && in_array($key, ListingSettingsRepo::LEGACY_TOKEN_TEMPLATES, true)) {
                    $text = ListingSettingsRepo::translateLegacyTokens((string) $text);
                }
                if ($key === 'members_template' && ListingSettingsRepo::isLegacyMembersTemplate($text)) {
                    $text = null;
                }
                $boxes[$key] = [self::TEMPLATE, $text, $site['listing_default_' . $key] ?? null];
            }
            if ($rulesOn) {
                $shown = ActiveRules::pick($rules->getForListing($id), $mode, $globalRules);
                if ($shown !== null) {
                    $boxes[SiteChecks::RULES] = $shown->useGlobal ? [self::RULES, null, $shown->body] : [self::RULES, $shown->body, null];
                }
            }

            foreach ($boxes as $key => [$kind, $text, $handOn]) {
                $text   = TemplateSources::isEmpty($key, $text) ? '' : (string) $text;
                $handOn = $text === '' && !TemplateSources::isEmpty($key, $handOn) ? (string) $handOn : null;
                if ($text === '' && $handOn === null) {
                    continue;
                }
                $context = CheckContext::forListing($id, $mine, $country, [$key => $handOn]);
                $found   = $check('listing', [$key, $text, $handOn, $mine, $country], static fn(): array => self::kept(TemplateCheck::run($key, $text, $context, null)->findings));
                if ($text !== '') {
                    $groups[] = self::group(isset($off[$key]) ? self::UNUSED : self::LISTING, $kind, self::LISTING, $id, $key, $found);
                } elseif (!isset($off[$key])) {
                    $users[$key === SiteChecks::RULES ? $key : 'listing_default_' . $key][$id] = $found;
                }
            }
        }

        // Each Global template listed once, with the listings that use it.
        $anyFields = array_merge(...array_values($fields));
        $globals   = [];
        foreach (SiteChecks::LISTING_KEYS as $key) {
            $globals['listing_default_' . $key] = [$key, $site['listing_default_' . $key] ?? null];
        }
        if ($rulesOn) {
            $globals[SiteChecks::RULES] = [SiteChecks::RULES, $globalRules?->body];
        }
        foreach ($globals as $key => [$box, $text]) {
            $kind = $key === SiteChecks::RULES ? self::RULES : self::TEMPLATE;
            if (isset($users[$key])) {
                $groups[] = self::group(self::GLOBAL, $kind, self::GLOBAL, 0, $key, self::shared($users[$key])) + ['users' => array_keys($users[$key])];
                continue;
            }
            if (TemplateSources::isEmpty($box, $text)) {
                continue;
            }
            $found    = $check('unused', [$key, $text, $anyFields], static fn(): array => self::kept(TemplateCheck::run($key, (string) $text, CheckContext::forGlobal($anyFields), null)->findings));
            $groups[] = self::group(self::UNUSED, $kind, self::GLOBAL, 0, $key, $found);
        }

        // Collective templates, some of which draw a box of spaces as it is (TemplateSources).
        foreach (array_keys(SiteSettingsRepo::collectiveDefaults()) as $key) {
            $text = $site[$key] ?? null;
            if (TemplateSources::isEmpty($key, $text)) {
                continue;
            }
            $found    = $check('collective', [$key, $text], static fn(): array => self::kept(TemplateCheck::run($key, (string) $text, CheckContext::forCollective(), null)->findings));
            $groups[] = self::group(isset($off[$key]) ? self::UNUSED : self::COLLECTIVE, self::TEMPLATE, self::COLLECTIVE, 0, $key, $found);
        }

        array_push($groups, ...$this->emails($listings, $check, $off));

        return [
            'built_at' => time(),
            'groups'   => array_values(array_filter($groups, static fn(array $group): bool => $group['findings'] !== [])),
        ];
    }

    /**
     * Every saved email that goes out: the Global and Collective ones, and each listing's
     * own (only what's in it: what it hands on to is the Global one's). One an add-on that's
     * off sends isn't in use.
     *
     * @param list<object> $listings
     * @param array<string, true> $off
     * @return list<array<string, mixed>>
     */
    private function emails(array $listings, callable $check, array $off): array
    {
        $rows = [];
        foreach ($this->rows('SELECT fanlisting_id, type, enabled, subject, body FROM lstr_email_templates ORDER BY fanlisting_id, type') as $row) {
            $rows[(int) $row['fanlisting_id']][(string) $row['type']] = [
                'subject' => (string) $row['subject'],
                'body'    => (string) $row['body'],
                'enabled' => (bool) $row['enabled'],
            ];
        }
        $known = array_fill_keys(array_map(static fn(object $listing): int => (int) $listing->id, $listings), true);

        $groups = [];
        foreach ($rows as $owner => $emails) {
            [$scope, $where] = match (true) {
                $owner === 0                               => [CheckContext::GLOBAL, self::GLOBAL],
                $owner === EmailTemplateRepo::COLLECTIVE_ID => [CheckContext::COLLECTIVE, self::COLLECTIVE],
                isset($known[$owner])                      => [CheckContext::LISTING, self::LISTING],
                default                                    => [null, null],
            };
            if ($scope === null) {
                continue;
            }
            foreach ($emails as $type => $email) {
                $global = $scope === CheckContext::LISTING ? ($rows[0][$type] ?? null) : null;
                try {
                    $found = $check('email', [$type, $scope, $email, $global], static function () use ($type, $scope, $email, $global): array {
                        $report = EmailCheck::run($type, $scope, $email, $global, null);
                        $own    = static fn(Finding $finding): bool => $finding->source === Finding::IN_BOX;
                        return self::kept(array_values(array_filter(array_merge($report->subject, $report->body), $own)), $report->subject);
                    });
                } catch (\InvalidArgumentException) {
                    continue;
                }
                $groups[] = self::group(isset($off[$type]) ? self::UNUSED : $where, self::EMAIL, TemplateCheckDismissals::emailScope($scope), $scope === CheckContext::LISTING ? $owner : 0, $type, $found);
            }
        }
        return $groups;
    }

    /**
     * A query's rows; a failure throws.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $stmt = $this->app->getDatabase()->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    /**
     * The Join Rules mode, the way ActiveRules::modeFrom() reads it.
     *
     * @param array<string, string|null> $site
     */
    private static function rulesMode(array $site): string
    {
        $mode = $site['rules_mode'] ?? null;
        if (in_array($mode, [ActiveRules::MODE_PER_LISTING, ActiveRules::MODE_EVERY_LISTING, ActiveRules::MODE_OFF], true)) {
            return $mode;
        }
        return ($site['rules_global_gate_enabled'] ?? null) === '1' ? ActiveRules::MODE_EVERY_LISTING : ActiveRules::MODE_PER_LISTING;
    }

    /**
     * One template's group: where it's listed, what it is, how a finding of it is marked "on
     * purpose" (scope, listing id, key), and its findings.
     *
     * @param list<array<string, mixed>> $findings
     * @return array<string, mixed>
     */
    private static function group(string $where, string $kind, string $scope, int $listingId, string $key, array $findings): array
    {
        return ['where' => $where, 'kind' => $kind, 'scope' => $scope, 'listing_id' => $listingId, 'key' => $key, 'findings' => $findings];
    }

    /**
     * A Global template's findings across the listings that use it, each once: a finding only
     * some of them get names them (`listings`).
     *
     * @param array<int, list<array<string, mixed>>> $byListing
     * @return list<array<string, mixed>>
     */
    private static function shared(array $byListing): array
    {
        $found = [];
        $who   = [];
        foreach ($byListing as $listingId => $findings) {
            foreach ($findings as $finding) {
                $at          = $finding['level'] . "\n" . $finding['signature'] . "\n" . $finding['message'];
                $found[$at] ??= $finding;
                $who[$at][]  = $listingId;
            }
        }
        $all = count($byListing);
        foreach ($found as $at => $finding) {
            if (count(array_unique($who[$at])) < $all) {
                $found[$at]['listings'] = array_values(array_unique($who[$at]));
            }
        }
        return array_values($found);
    }

    /**
     * What's kept of a template's findings: its Problems and Checks, without their spots in a
     * box (the page has no box), each with the signature a finding is marked "on purpose" by.
     *
     * @param list<Finding> $findings
     * @param list<Finding> $subject  an email's subject findings, which say so
     * @return list<array<string, mixed>>
     */
    private static function kept(array $findings, array $subject = []): array
    {
        $kept = [];
        foreach ($findings as $finding) {
            if ($finding->level === Finding::TIP) {
                continue;
            }
            $kept[] = [
                'level'      => $finding->level,
                'code'       => $finding->code,
                'message'    => $finding->message,
                'text'       => $finding->text,
                'line'       => $finding->line,
                'suggestion' => $finding->suggestion,
                'subject'    => in_array($finding, $subject, true),
                'signature'  => $finding->signature(),
            ];
        }
        return $kept;
    }

    /** Whether an import is running (it holds MemberTableClaims' lock), or that can't be told: then nothing is saved. */
    private function importRunning(): bool
    {
        $db = $this->app->getDatabase();
        try {
            $stmt = $db->prepare('SELECT IS_USED_LOCK(?)');
            $stmt->execute([MemberTableClaims::for($db, $this->app->getConfig())->lockName()]);
            $holder = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\Throwable) {
            return true;
        }
        return $holder !== null && $holder !== false;
    }

    /**
     * The saved report, or null when there's none (or it can't be read).
     *
     * @return array{revision: int, catalog: int, version: string, built_at: int, report: array{built_at: int, groups: list<array<string, mixed>>}, results: array<string, list<array<string, mixed>>>}|null
     */
    private function load(): ?array
    {
        try {
            $stmt = $this->app->getDatabase()->prepare('SELECT revision, catalog, version, built_at, report, results FROM lstr_template_check_report WHERE id = :id');
            $stmt->execute(['id' => 1]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (\PDOException) {
            return null;
        }
        if ($row === false) {
            return null;
        }
        $report  = json_decode((string) $row['report'], true);
        $results = json_decode((string) $row['results'], true);
        if (!is_array($report) || !is_array($report['groups'] ?? null) || !is_array($results)) {
            return null;
        }
        return [
            'revision' => (int) $row['revision'],
            'catalog'  => (int) $row['catalog'],
            'version'  => (string) $row['version'],
            'built_at' => (int) $row['built_at'],
            'report'   => $report,
            'results'  => $results,
        ];
    }

    /**
     * Saves a report for the revision it read first. A failure is only a slower next view.
     *
     * @param array{built_at: int, groups: list<array<string, mixed>>} $report
     * @param array<string, list<array<string, mixed>>> $results
     */
    private function save(int $revision, array $report, array $results): void
    {
        $values = [
            'id'       => 1,
            'revision' => $revision,
            'catalog'  => TemplateCatalog::VERSION,
            'version'  => Version::CURRENT,
            'built_at' => $report['built_at'],
            'report'   => json_encode($report, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'results'  => json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
        $db = $this->app->getDatabase();
        try {
            $update = $db->prepare(
                'UPDATE lstr_template_check_report SET revision = :revision, catalog = :catalog, version = :version,
                     built_at = :built_at, report = :report, results = :results WHERE id = :id'
            );
            $update->execute($values);
            if ($update->rowCount() === 0) {
                $db->prepare(
                    'INSERT INTO lstr_template_check_report (id, revision, catalog, version, built_at, report, results)
                     VALUES (:id, :revision, :catalog, :version, :built_at, :report, :results)'
                )->execute($values);
            }
        } catch (\Throwable $e) {
            // New code before its migrations have run has no table to save in (Migration
            // 125): each view builds the report until they have, and that's not a failure.
            try {
                $noTable = $e instanceof \PDOException && !$db->tableExists('lstr_template_check_report');
            } catch (\Throwable) {
                $noTable = false;
            }
            if (!$noTable) {
                error_log('[Luster] Saving the template check report failed: ' . $e->getMessage());
            }
        }
    }
}
