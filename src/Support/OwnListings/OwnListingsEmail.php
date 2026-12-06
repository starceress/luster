<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Your own listings at risk: the email about new warnings, a scheduled job of its own.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\ErrorLogRepo;
use Luster\Support\NetworkUpdates\FeedRunLock;

/**
 * The own-listings plan, unit W5c (docs/PLAN_own-listings-at-risk-2026-12-03.md 2.6):
 * the scheduled checks' job `own_listings_email`, in their EMAIL_JOBS, so a visitor's
 * run still makes one email attempt at most across every job.
 *
 * What it sends: the rows a check marked `waiting` (OwnListingsWatch::record()), each
 * one only while it's still a warning the Dashboard shows (worked out fresh: dealt with,
 * cleared, superseded, Not mine or no longer checked rows are cancelled first). They're
 * grouped by where the email goes (the listing's own Email, else the Contact Email,
 * never the login address; rows with neither keep waiting). The group tried least
 * recently goes first (never tried before any), and a group whose last try failed
 * waits RETRY_AFTER before the next. A visitor's run sends one group; the checking link
 * and the scheduled task send every ready group.
 *
 * Never sent twice by overlapping requests: it holds its own named lock per install
 * (FeedRunLock with EMAIL_PREFIX; busy = "still running"), reads the rows again under
 * it, checks it still holds it before each group, and stamps the group's try before
 * sending, so a request that dies mid-send leaves the group waiting its retry time:
 * at most a late second email, never a burst. Nothing goes while it's off, before
 * Migration 122, or while a starting point after switching on is owed.
 */
final class OwnListingsEmail
{
    /** How long a group whose last try failed waits before the next, in seconds. */
    public const RETRY_AFTER = 43200; // 12 hours

    /** @var \Closure(): int */
    private readonly \Closure $now;

    private readonly OwnListingsRepo $repo;

    /** @param (\Closure(): int)|null $now Unix time (tests move it). */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly OwnListingsWatch $watch,
        private readonly FeedRunLock $lock,
        ?\Closure $now = null,
    ) {
        $this->now  = $now ?? static fn(): int => time();
        $this->repo = new OwnListingsRepo($db);
    }

    public static function for(Database $db, Config $config): self
    {
        return new self(
            $db,
            $config,
            OwnListingsWatch::for($db, $config),
            new FeedRunLock($db, (string) $config->get('db_name', ''), FeedRunLock::EMAIL_PREFIX),
        );
    }

    /**
     * When the job is next due: the earliest ready group (a never-tried one now, a
     * failed one RETRY_AFTER after its last try). Null when there's nothing to send: off,
     * before Migration 122, a starting point owed, or no waiting row with an address.
     * Never throws (the scheduled checks read it for every run): a failure is null.
     */
    public function dueAt(): ?int
    {
        try {
            if (!$this->watch->isOnStrict() || !$this->watch->ready() || $this->watch->startOwed()) {
                return null;
            }
            $due = null;
            foreach ($this->groups($this->repo->waiting(), $this->addresses()) as $group) {
                $at  = $group['last_try'] === null ? 1 : $group['last_try'] + self::RETRY_AFTER;
                $due = $due === null ? $at : min($due, $at);
            }

            return $due;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The job, for a runner that has claimed it. Says what happened, for the checking
     * link's report: 'off', 'starting point owed', 'still running', 'nothing to send',
     * or how many emails went and failed ("sent 1", "sent 1, failed 1").
     *
     * @param \Closure(string, string, string): void $send       to, subject, body: the runner's own send
     * @param bool                                   $everyGroup Every ready group (the link, the task), or one (a visitor)
     */
    public function run(\Closure $send, bool $everyGroup): string
    {
        // Every read that opens the gate is strict: one that fails throws (the job then
        // fails and is logged), never "on" or "nothing owed" by default.
        if (!$this->watch->isOnStrict() || !$this->watch->ready()) {
            return 'off';
        }
        if ($this->watch->startOwed()) {
            return 'starting point owed';
        }
        if (!$this->lock->take()) {
            return 'still running';
        }

        try {
            $now  = ($this->now)();
            $rows = $this->stillTrue($this->repo->waiting());

            $ready = array_filter(
                $this->groups($rows, $this->addresses()),
                static fn(array $g): bool => $g['last_try'] === null || $g['last_try'] + self::RETRY_AFTER <= $now,
            );
            if ($ready === []) {
                return 'nothing to send';
            }
            // Least recently tried first, never tried before any; then the oldest row.
            uasort($ready, static fn(array $a, array $b): int => [$a['last_try'] ?? -1, $a['first']] <=> [$b['last_try'] ?? -1, $b['first']]);

            $sent   = 0;
            $failed = 0;
            foreach ($ready as $address => $group) {
                // Again before each group: a switch-off, a switch-on owing a starting point
                // (which cancels waiting rows), or a lost lock since the last one stops here.
                if (!$this->lock->stillHeld() || !$this->watch->isOnStrict() || $this->watch->startOwed()) {
                    break;
                }
                // Only the rows still waiting are claimed for this try, and only they go.
                $ids  = $this->repo->claimForTry(array_column($group['rows'], 'id'), $now);
                $rows = array_values(array_filter($group['rows'], static fn(array $r): bool => in_array($r['id'], $ids, true)));
                if ($rows === []) {
                    continue;
                }
                try {
                    $send((string) $address, $this->subject($rows), $this->body($rows));
                } catch (\Throwable $e) {
                    $failed++;
                    $this->log('Network warnings email failed: ' . get_class($e));
                    if (!$everyGroup) {
                        break;
                    }
                    continue;
                }
                $this->repo->markSent($ids, $now);
                $sent++;
                try {
                    (new ActivityRepo($this->db))->log(null, 'own_listings.email', 'Network warnings email sent (' . count($ids) . ' warning' . (count($ids) === 1 ? '' : 's') . ')', '');
                } catch (\Throwable) {
                }
                if (!$everyGroup) {
                    break;
                }
            }

            return implode(', ', array_filter([$sent > 0 ? 'sent ' . $sent : '', $failed > 0 ? 'failed ' . $failed : ''])) ?: 'nothing to send';
        } finally {
            $this->lock->release();
        }
    }

    // -----------------------------------------------------------------------

    /**
     * The waiting rows that are still a warning the Dashboard shows, each with that
     * warning; the others are cancelled (dealt with, or no longer true: cleared,
     * superseded, Not mine, the listing no longer checked).
     *
     * @param list<array{id: int, fanlisting_id: int, network: string, mention_id: int, kind: string, found_at: int, dismissed_at: ?int, email_tries: int, email_last_try_at: ?int}> $rows
     * @return list<array<string, mixed>>
     */
    private function stillTrue(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        // Read strictly: a failure throws and every row keeps waiting. Taken for "none",
        // it would cancel them for good (a pair is only ever queued once).
        $current = [];
        foreach ($this->watch->currentWarnings() as $warning) {
            $current[OwnListingsRepo::alertKey($warning->listingId, $warning->network, $warning->mentionId)] = $warning;
        }

        $keep   = [];
        $cancel = [];
        foreach ($rows as $row) {
            $key = OwnListingsRepo::alertKey($row['fanlisting_id'], $row['network'], $row['mention_id']);
            if (isset($current[$key])) {
                $keep[] = $row + ['warning' => $current[$key]];
            } else {
                $cancel[$row['dismissed_at'] !== null ? 'dismissed' : 'not_current'][] = $row['id'];
            }
        }
        foreach ($cancel as $reason => $ids) {
            $this->repo->cancelWaiting($reason, $ids);
        }

        return $keep;
    }

    /**
     * Rows by where their email goes, with the group's last try (the latest of its rows')
     * and its oldest row. Rows with no address are left out (they keep waiting).
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, string>         $addresses listing id => its address
     * @return array<string, array{rows: list<array<string, mixed>>, last_try: ?int, first: int}>
     */
    private function groups(array $rows, array $addresses): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $address = $addresses[(int) $row['fanlisting_id']] ?? $this->contactEmail();
            if ($address === '') {
                continue;
            }
            $key = strtolower($address);
            $groups[$key] ??= ['rows' => [], 'last_try' => null, 'first' => PHP_INT_MAX, 'to' => $address];
            $groups[$key]['rows'][] = $row;
            $try = $row['email_last_try_at'];
            if ($try !== null) {
                $groups[$key]['last_try'] = max($groups[$key]['last_try'] ?? 0, (int) $try);
            }
            $groups[$key]['first'] = min($groups[$key]['first'], (int) $row['id']);
        }

        $byAddress = [];
        foreach ($groups as $group) {
            $byAddress[$group['to']] = ['rows' => $group['rows'], 'last_try' => $group['last_try'], 'first' => $group['first']];
        }

        return $byAddress;
    }

    /**
     * Where each checked listing's email goes: its own Email, else the Contact Email
     * (OwnerNotice's rule; never the login address).
     *
     * @return array<int, string>
     */
    private function addresses(): array
    {
        $found = [];
        foreach ($this->watch->listings()['checked'] as $listing) {
            $own                = trim($listing->email);
            $found[$listing->id] = $own !== '' ? $own : $this->contactEmail();
        }

        return $found;
    }

    private function contactEmail(): string
    {
        return trim((string) ($this->config->get('owner_email', '') ?? ''));
    }

    /** @param list<array<string, mixed>> $rows */
    private function subject(array $rows): string
    {
        $listings = count(array_unique(array_map(static fn(array $r): int => (int) $r['fanlisting_id'], $rows)));
        $site     = (string) ($this->config->get('site_name', 'your collective') ?? '');

        return '[' . $site . '] ' . ($listings === 1 ? 'A network lists one of your listings' : 'The networks list ' . $listings . ' of your listings');
    }

    /**
     * The email: templates/email/admin-own-listings-at-risk.txt ({warnings},
     * {collective_name}, {admin_url}), a line or two per warning.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function body(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            /** @var OwnWarning $w */
            $w       = $row['warning'];
            $network = $w->network === 'tafl' ? 'TAFL' : 'TFL';
            $line    = '- ' . $w->listingTitle . ': ' . $network
                . ($w->kind === OwnWarning::REMOVED ? ' lists it as removed (open for application).' : ' lists it under "' . $w->section . '".');
            $date = $w->deadline !== null ? strtotime($w->deadline) : false;
            if ($date !== false) {
                $line .= ' Date given: ' . date('M j, Y', $date) . '.';
            }
            if (!$w->certain) {
                $line .= ' It may not be yours: it\'s under ' . $w->contextLabel . ', and the same name shows under another category too.';
            }
            if (preg_match('#^https?://#i', $w->postUrl) === 1) {
                $line .= "\n  " . $w->postUrl;
            }
            $lines[] = $line;
        }

        $site     = (string) ($this->config->get('site_name', 'your collective') ?? '');
        $adminUrl = rtrim((string) ($this->config->get('app_url', '') ?? ''), '/') . '/admin';
        $file     = (defined('LUSTER_BASE') ? LUSTER_BASE : dirname(__DIR__, 3)) . '/templates/email/admin-own-listings-at-risk.txt';
        $template = is_file($file)
            ? str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($file))
            : "{collective_name}:\n\n{warnings}\n\n{admin_url}\n";

        return str_replace(['{warnings}', '{collective_name}', '{admin_url}'], [implode("\n\n", $lines), $site, $adminUrl], $template);
    }

    private function log(string $message): void
    {
        try {
            (new ErrorLogRepo($this->db))->log($message, 'error', 'OwnListingsEmail::run');
        } catch (\Throwable) {
            // The database is down too: the rows still wait.
        }
    }
}
