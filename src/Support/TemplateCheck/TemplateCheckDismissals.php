<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The findings an owner marked "this is on purpose", by template and by finding: they
 drop out of the all-templates report and the Dashboard's banner, and show greyed in
 the box's own panel with Undo.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Core\Database;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * A finding is kept by its template (scope, listing id, template key) and its signature
 * (Finding::signature(): its rule and its exact text). There's no position in it, so
 * editing elsewhere in the template doesn't bring it back, and a new mistake in the same
 * template still shows. They're applied when the report is read, so marking one doesn't
 * make the saved report stale.
 */
final class TemplateCheckDismissals
{
    /** A listing's own template or Join Rules (its id, the box's key). */
    public const LISTING = 'listing';
    /** A Global template or the Global rules. */
    public const GLOBAL = 'global';
    /** A Collective template. */
    public const COLLECTIVE = 'collective';
    /** A listing's own email (its id, the email's type). */
    public const EMAIL = 'email';
    /** A Global email. */
    public const GLOBAL_EMAIL = 'global_email';
    /** A Collective email. */
    public const COLLECTIVE_EMAIL = 'collective_email';

    public function __construct(private readonly Database $db) {}

    /** Whether this names a template a finding can be marked in: a known scope, key and listing id for it. */
    public static function names(string $scope, int $listingId, string $key): bool
    {
        $listingKeys = [...SiteChecks::LISTING_KEYS, SiteChecks::RULES];
        return match ($scope) {
            self::LISTING          => $listingId > 0 && in_array($key, $listingKeys, true),
            self::GLOBAL           => $listingId === 0 && ($key === SiteChecks::RULES
                || (str_starts_with($key, 'listing_default_') && in_array(substr($key, strlen('listing_default_')), SiteChecks::LISTING_KEYS, true))),
            self::COLLECTIVE       => $listingId === 0 && array_key_exists($key, SiteSettingsRepo::collectiveDefaults()),
            self::EMAIL            => $listingId > 0 && in_array($key, EmailTemplateRepo::TYPES, true),
            self::GLOBAL_EMAIL,
            self::COLLECTIVE_EMAIL => $listingId === 0 && in_array($key, EmailTemplateRepo::TYPES, true),
            default                => false,
        };
    }

    /** The scope an email is marked in on the Emails page's scope (CheckContext's). */
    public static function emailScope(string $checkScope): string
    {
        return match ($checkScope) {
            CheckContext::GLOBAL     => self::GLOBAL_EMAIL,
            CheckContext::COLLECTIVE => self::COLLECTIVE_EMAIL,
            default                  => self::EMAIL,
        };
    }

    /** One finding's place in all(). */
    public static function key(string $scope, int $listingId, string $templateKey, string $signature): string
    {
        return $scope . '|' . $listingId . '|' . $templateKey . '|' . $signature;
    }

    /**
     * Whether a finding is marked "on purpose" in this template. Only a box's own Problems
     * and Checks can be: what it hands on to is marked in that template.
     *
     * @param array{0: string, 1: int, 2: string} $template scope, listing id, key
     * @param array<string, true> $dismissed all()
     */
    public static function marks(Finding $finding, array $template, array $dismissed): bool
    {
        return $finding->source === Finding::IN_BOX
            && $finding->level !== Finding::TIP
            && isset($dismissed[self::key($template[0], $template[1], $template[2], $finding->signature())]);
    }

    /**
     * A Check panel's answer for one box, with what "on purpose" needs: each Problem and
     * Check with its signature, the template it's marked in (`mark`: the box's own, or the
     * Global one a listing's empty box hands on to, $inherited) and whether it's marked. The
     * counts and `new` leave the marked ones out; `dismissed` says how many there are.
     *
     * @param array<string, mixed> $answer the panel's answer, its findings in $findings' order
     * @param list<Finding> $findings
     * @param array{0: string, 1: int, 2: string} $template scope, listing id, key
     * @param array<string, true> $dismissed all()
     * @param array{0: string, 1: int, 2: string}|null $inherited the Global template, for a listing's box
     * @return array<string, mixed>
     */
    public static function marked(array $answer, array $findings, array $template, array $dismissed, ?array $inherited = null): array
    {
        $answer['mark']      = ['scope' => $template[0], 'listing_id' => $template[1], 'key' => $template[2]];
        $answer['dismissed'] = 0;
        foreach ($findings as $i => $finding) {
            $in = match (true) {
                $finding->level === Finding::TIP      => null,
                $finding->source === Finding::IN_BOX  => $template,
                $finding->source === Finding::IN_GLOBAL => $inherited,
                default                               => null,
            };
            if ($in === null) {
                continue;
            }
            $marked = isset($dismissed[self::key($in[0], $in[1], $in[2], $finding->signature())]);
            $answer['findings'][$i]['signature'] = $finding->signature();
            $answer['findings'][$i]['mark']      = ['scope' => $in[0], 'listing_id' => $in[1], 'key' => $in[2]];
            $answer['findings'][$i]['dismissed'] = $marked;
            if ($marked) {
                $answer['counts'][$finding->level]--;
                $answer['dismissed']++;
                if ($finding->new) {
                    $answer['new']--;
                }
            }
        }
        return $answer;
    }

    /** Marks a finding "on purpose" (again: nothing changes). */
    public function dismiss(string $scope, int $listingId, string $templateKey, string $signature): void
    {
        if ($this->has($scope, $listingId, $templateKey, $signature)) {
            return;
        }
        try {
            $this->db->prepare(
                'INSERT INTO lstr_template_check_dismissals (scope, listing_id, template_type, signature, created_at)
                 VALUES (:scope, :listing, :type, :signature, :at)'
            )->execute(['scope' => $scope, 'listing' => $listingId, 'type' => $templateKey, 'signature' => $signature, 'at' => time()]);
        } catch (\PDOException $e) {
            // Marked by another request at the same moment: that's this one too.
            if (!$this->has($scope, $listingId, $templateKey, $signature)) {
                throw $e;
            }
        }
    }

    /** Takes a finding's mark off. */
    public function undo(string $scope, int $listingId, string $templateKey, string $signature): void
    {
        $this->db->prepare(
            'DELETE FROM lstr_template_check_dismissals
             WHERE scope = :scope AND listing_id = :listing AND template_type = :type AND signature = :signature'
        )->execute(['scope' => $scope, 'listing' => $listingId, 'type' => $templateKey, 'signature' => $signature]);
    }

    /**
     * Every marked finding, by key(). Before the table is made (Migration 125), none.
     *
     * @return array<string, true>
     */
    public function all(): array
    {
        try {
            $stmt = $this->db->prepare('SELECT scope, listing_id, template_type, signature FROM lstr_template_check_dismissals');
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if ($this->db->tableExists('lstr_template_check_dismissals')) {
                throw $e;
            }
            return [];
        }
        $all = [];
        foreach ($rows as $row) {
            $all[self::key((string) $row['scope'], (int) $row['listing_id'], (string) $row['template_type'], (string) $row['signature'])] = true;
        }
        return $all;
    }

    private function has(string $scope, int $listingId, string $templateKey, string $signature): bool
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM lstr_template_check_dismissals
             WHERE scope = :scope AND listing_id = :listing AND template_type = :type AND signature = :signature'
        );
        $stmt->execute(['scope' => $scope, 'listing' => $listingId, 'type' => $templateKey, 'signature' => $signature]);
        $found = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        return $found;
    }
}
