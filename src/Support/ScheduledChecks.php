<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The one runner for the emails Luster sends its owner by itself: the overdue
 reminder, the weekly pending digest and the update notice, plus the automatic
 check of the TFL/TAFL update feeds (the Wishlist Watcher's, and any other feature
 that reads them). Every way of starting the checks goes through run():
 an admin page, the scheduled task (public/cron.php), a visitor or a checking
 link. Each email is claimed before it's sent, so two requests at the same moment
 can never send the same one twice.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\Mailer;
use Luster\Core\PendingItemsDigest;
use Luster\Core\UpdateChecker;
use Luster\Core\UpdateStatus;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\ErrorLogRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Runs whichever of the owner's emails are due.
 *
 * Six jobs. A job is either started and run to the end, or left for the next
 * request; it's never stopped between its claim and its email:
 *
 *   overdue       claims overdue_notify_last_sent (a day), finds the overdue listings
 *                 and emails them
 *   digest        once pending_digest_last_sent is a week old, claims
 *                 pending_digest_last_checked (6 hours), gathers what's waiting, emails
 *                 it, and only then moves the week on
 *   update_fetch  claims update_live_fetch_last_attempt (a day) and asks GitHub. Never
 *                 from an admin page, which keeps UpdateChecker's own cached check
 *   update_email  claims update_notify_claim ("<version> <time>") and emails a new
 *                 version once. The release is read fresh for every decision, and
 *                 again after the claim, never kept from earlier in the run
 *   wishlist_watch  "TFL/TAFL updates": claims wishlist_watch_last_attempt (the
 *                 Wishlist Watcher's 6 to 48 hours while it's on, else 12; 10 minutes
 *                 while older pages are still owed) and runs the check of the feeds
 *                 through $watch (Support\NetworkUpdates\UpdatesCheck), asking for page
 *                 1 once an interval (wishlist_watch_page_one_at). Only there while a
 *                 feature that reads the feeds is installed ($watch isn't null) and
 *                 one of their switches ($watchSwitches) is on (exactly '1': they make
 *                 outside requests). Never from an admin page, which mustn't wait on
 *                 the networks
 *   own_listings_email  "Network warning emails" (your own listings at risk): due at
 *                 $ownEmailDue's time (OwnListingsEmail::dueAt(): the earliest group of
 *                 warnings ready to email; null = nothing to send), claims
 *                 own_listings_email_claim, then $ownEmail sends one group for a
 *                 visitor, every ready group otherwise. Never from an admin page,
 *                 which mustn't wait on a mail server
 *
 * A claim moves one timer from the value this request read to a new one, in a single
 * statement only one request can win (claim()). Timers only ever move forward:
 * nothing puts one back or clears it, because a request still holding an old read
 * could then win a second time.
 *
 * Due jobs run oldest first. Each has the time it became due, and running one moves
 * its own time on, so a job that keeps waiting ends up first. A time budget, and the
 * visitor's one email per request, are only looked at before a job's claim.
 */
final class ScheduledChecks
{
    /** What started a run. Only a visitor's run is held to one email. */
    public const ADMIN   = 'admin';
    public const VISITOR = 'visitor';
    public const LINK    = 'link';
    public const TASK    = 'task';

    /** How long each timer waits, in seconds. */
    public const OVERDUE_EVERY      = 86400;   // a day
    public const DIGEST_EVERY       = 604800;  // a week
    public const DIGEST_LOOK_EVERY  = 21600;   // 6 hours, while nothing's waiting
    public const UPDATE_FETCH_EVERY = 86400;   // a day
    public const UPDATE_RETRY_AFTER = 86400;   // a day after an update email that didn't go

    /** The Wishlist Watcher's hours between checks (wishlist_watch_every); the default for anything else, and while it's off. */
    public const WATCH_EVERY_CHOICES = [6, 12, 24, 48];
    public const WATCH_EVERY_DEFAULT = 12;

    /** How soon it comes back while older pages are still owed (wishlist_watch_catching_up). */
    public const WATCH_CATCH_UP_EVERY = 600;   // 10 minutes

    /** How long a check may take, and how many older pages it may read: a visitor's, then anyone else's. */
    public const WATCH_VISITOR_SECONDS = 12.0;
    public const WATCH_VISITOR_PAGES   = 4;
    public const WATCH_SECONDS         = 60.0;
    public const WATCH_PAGES           = 24;

    /** The jobs, in the order they go when they've been due for equally long. */
    public const JOBS = ['overdue', 'digest', 'update_fetch', 'update_email', 'wishlist_watch', 'own_listings_email'];

    /** The jobs that can send an email. */
    private const EMAIL_JOBS = ['overdue', 'digest', 'update_email', 'wishlist_watch', 'own_listings_email'];

    /** For the Error Log: what each job is called when it fails. */
    private const JOB_NAMES = [
        'overdue'        => 'Overdue notification',
        'digest'         => 'Pending items digest',
        'update_fetch'   => 'Update check',
        'update_email'   => 'Update notification',
        'wishlist_watch' => 'TFL/TAFL updates',
        'own_listings_email' => 'Network warning emails',
    ];

    /** The Wishlist Watcher's switch: while it's on, the feed check goes by its interval. */
    private const WATCHER_SWITCH = 'wishlist_watch_enabled';

    /** Every setting a run reads, in one query. */
    private const KEYS = [
        'overdue_notify_enabled',
        'overdue_notify_last_sent',
        'pending_digest_enabled',
        'pending_digest_last_sent',
        'pending_digest_last_checked',
        'update_email_notify',
        'update_live_fetch_last_attempt',
        'update_notified_version',
        'update_notify_claim',
        'wishlist_watch_enabled',
        'wishlist_watch_every',
        'wishlist_watch_last_attempt',
        'wishlist_watch_catching_up',
        'wishlist_watch_page_one_at',
        'scheduled_checks_next_due',
        'own_listings_email_claim',
    ];

    private readonly SiteSettingsRepo $settings;
    private readonly ActivityRepo $activity;
    private readonly ErrorLogRepo $errors;

    /** @var \Closure(string, string, string): void sends one email: to, subject, body */
    private readonly \Closure $send;

    /** @var \Closure(): array<string, mixed> what's waiting, as PendingItemsDigest::gather() gives it */
    private readonly \Closure $gather;

    /** @var \Closure(): int the time now, as a Unix timestamp */
    private readonly \Closure $now;

    /** @var \Closure(): float seconds on a clock that only goes forward, for the budget */
    private readonly \Closure $clock;

    /**
     * The check of the TFL/TAFL update feeds, for a runner that has already claimed its
     * timer; null when no feature that reads them is installed. Built by Application,
     * so this class never needs a feature's own.
     *
     * @var (\Closure(bool, int, Deadline, \Closure): string)|null ask for page 1, most older pages, deadline,
     *      and the runner's own send (to, subject, body: an email through it counts as this run's); says what happened
     */
    private readonly ?\Closure $watch;

    /**
     * The switches of the installed features that read the feeds: the check is a job
     * while any of them is exactly '1'.
     *
     * @var list<string>
     */
    private readonly array $watchSwitches;

    /** @var (\Closure(): ?int)|null when the own-listings email is next due, null for nothing to send */
    private readonly ?\Closure $ownEmailDue;

    /** @var (\Closure(\Closure, bool): string)|null the own-listings email: the runner's send, and whether every group goes */
    private readonly ?\Closure $ownEmail;

    /** What started this run; null outside run(). */
    private ?string $trigger = null;

    /** The signed-in admin, for the Activity Log; null when nobody is. */
    private ?int $adminId = null;

    /** True once this run has tried to send an email, whether it went or not. */
    private bool $emailTried = false;

    /** True once this admin page's run has had UpdateChecker's own check. */
    private bool $adminStatusChecked = false;

    /**
     * @param \Closure(string, string, string): void|null $send   defaults to the Mailer
     * @param \Closure(): array<string, mixed>|null       $gather defaults to $digest->gather()
     * @param \Closure(): int|null                        $now    defaults to time()
     * @param \Closure(): float|null                      $clock  defaults to hrtime()
     * @param (\Closure(bool, int, Deadline, \Closure): string)|null $watch the check of the feeds; null = no such job
     * @param list<string>                                          $watchSwitches the switches of the features it reads them for
     */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ListingRepo $listings,
        private readonly PendingItemsDigest $digest,
        private readonly UpdateChecker $updates,
        ?\Closure $send = null,
        ?\Closure $gather = null,
        ?\Closure $now = null,
        ?\Closure $clock = null,
        ?\Closure $watch = null,
        array $watchSwitches = [self::WATCHER_SWITCH],
        ?\Closure $ownEmailDue = null,
        ?\Closure $ownEmail = null,
    ) {
        $this->watch    = $watch;
        $this->settings = new SiteSettingsRepo($db);
        $this->activity = new ActivityRepo($db);
        $this->errors   = new ErrorLogRepo($db);
        $this->send     = $send ?? fn(string $to, string $subject, string $body) => (new Mailer($this->config))->send($to, '', $subject, $body);
        $this->gather   = $gather ?? fn(): array => $this->digest->gather();
        $this->now      = $now ?? static fn(): int => time();
        $this->clock    = $clock ?? static fn(): float => hrtime(true) / 1e9;

        $this->watchSwitches = array_values(array_filter($watchSwitches, 'is_string'));
        $this->ownEmailDue   = $ownEmailDue;
        $this->ownEmail      = $ownEmail;
    }

    /**
     * Runs every job that's due, oldest first, and returns what each one did ('ran',
     * job => outcome) and which were left due for the next request ('left').
     *
     * $budgetSeconds: no job is started once this much time has passed since the run
     * began. A started job always finishes, its email included, so the budget is for
     * starting work, not a limit on how long the request takes. Null = no budget.
     *
     * Nothing here throws: a failure is logged, and the job it stopped waits for its
     * own timer, like a job that ran.
     *
     * @return array{ran: array<string, string>, left: list<string>}
     */
    public function run(string $trigger, ?float $budgetSeconds = null, ?int $adminId = null): array
    {
        if (!in_array($trigger, [self::ADMIN, self::VISITOR, self::LINK, self::TASK], true)) {
            throw new \InvalidArgumentException('Unknown way of starting the checks: ' . $trigger);
        }
        $this->trigger            = $trigger;
        $this->adminId            = $adminId;
        $this->emailTried         = false;
        $this->adminStatusChecked = false;

        $started = ($this->clock)();
        $ran     = [];
        $left    = [];
        $looked  = []; // each job is looked at once per run, whatever happens to it

        try {
            while (true) {
                // Read again before each job: the last one may have changed what's due.
                $settings = $this->readSettings();
                $schedule = $this->schedule($settings, ($this->now)());
                $due      = $this->dueNow($schedule, $looked, ($this->now)());
                if ($due === []) {
                    break;
                }
                if ($budgetSeconds !== null && ($this->clock)() - $started >= $budgetSeconds) {
                    array_push($left, ...array_keys($due));
                    break;
                }

                $job          = array_key_first($due);
                $looked[$job] = true;
                // A visitor's request only ever talks to the mail server once, so the
                // page that asked never waits on two.
                if ($trigger === self::VISITOR && $this->emailTried && in_array($job, self::EMAIL_JOBS, true)) {
                    $left[] = $job;
                    continue;
                }
                $ran[$job] = $this->runJob($job, $due[$job]);
            }

            if ($ran !== []) {
                $this->recordRun();
            }
            // A job that started may have moved a timer on or found a new version, so
            // the run saves even when the time comes out the same (see saveNextDue()).
            $this->saveNextDue($schedule, $settings, $ran !== []);
        } catch (\Throwable $e) {
            // Most likely the settings couldn't be read, and a failed read is never "due".
            $this->logFailure('Scheduled checks', 'run', $e);
        } finally {
            $this->trigger = null;
        }

        return ['ran' => $ran, 'left' => $left];
    }

    /**
     * Works out when the next check is due and saves it (scheduled_checks_next_due),
     * for when a setting it depends on changes, like the Notifications switches.
     * It always saves, even when the time comes out the same: see saveNextDue().
     * Logged, never thrown.
     */
    public function writeNextDue(): void
    {
        try {
            $settings = $this->readSettings();
            $this->saveNextDue($this->schedule($settings, ($this->now)()), $settings, true);
        } catch (\Throwable $e) {
            $this->logFailure('Scheduled checks', 'writeNextDue', $e);
        }
    }

    // -----------------------------------------------------------------------
    // What's due
    // -----------------------------------------------------------------------

    /**
     * Every switched-on job, due or not: when it becomes due ('since'), and the claim
     * that starts it: the timer ('key'), the value this request read ('seen') and the
     * value it moves to ('claim').
     *
     * @param array<string, array{exists: bool, value: ?string}> $s
     * @return array<string, array{since: int, key: string, seen: array{exists: bool, value: ?string}, claim: string, version?: string}>
     */
    private function schedule(array $s, int $now): array
    {
        $plans = [];

        if (self::switchedOn($s['overdue_notify_enabled'])) {
            $plans['overdue'] = [
                'since' => self::time($s['overdue_notify_last_sent']) + self::OVERDUE_EVERY,
                'key'   => 'overdue_notify_last_sent',
                'seen'  => $s['overdue_notify_last_sent'],
                'claim' => (string) $now,
            ];
        }

        if (self::switchedOn($s['pending_digest_enabled'])) {
            // A week after the last digest, and 6 hours after the last look at an empty
            // queue. The look is what's claimed: the week only moves when one goes out.
            $plans['digest'] = [
                'since' => max(
                    self::time($s['pending_digest_last_sent']) + self::DIGEST_EVERY,
                    self::time($s['pending_digest_last_checked']) + self::DIGEST_LOOK_EVERY,
                ),
                'key'   => 'pending_digest_last_checked',
                'seen'  => $s['pending_digest_last_checked'],
                'claim' => (string) $now,
            ];
        }

        if (self::switchedOn($s['update_email_notify'])) {
            $plans['update_fetch'] = [
                'since' => self::time($s['update_live_fetch_last_attempt']) + self::UPDATE_FETCH_EVERY,
                'key'   => 'update_live_fetch_last_attempt',
                'seen'  => $s['update_live_fetch_last_attempt'],
                'claim' => (string) $now,
            ];
            $email = $this->updateEmailPlan($s, $now);
            if ($email !== null) {
                $plans['update_email'] = $email;
            }
        }

        if ($this->watch !== null && $this->anyWatchOn($s)) {
            // The networks' first page is asked for once an interval, timed from the
            // last check that asked for it (wishlist_watch_page_one_at), never from the
            // last attempt: the 10-minute runs while catching up move that on every time,
            // and an older page that keeps failing would then keep page 1 waiting forever.
            $last  = self::time($s['wishlist_watch_last_attempt']);
            $every = (in_array(self::WATCHER_SWITCH, $this->watchSwitches, true) && $s[self::WATCHER_SWITCH]['value'] === '1'
                ? self::watchHours($s['wishlist_watch_every'])
                : self::WATCH_EVERY_DEFAULT) * 3600;
            $plans['wishlist_watch'] = [
                'since'    => $last + ($s['wishlist_watch_catching_up']['value'] === '1' ? min($every, self::WATCH_CATCH_UP_EVERY) : $every),
                'key'      => 'wishlist_watch_last_attempt',
                'seen'     => $s['wishlist_watch_last_attempt'],
                'claim'    => (string) $now,
                'page_one' => $now >= self::time($s['wishlist_watch_page_one_at']) + $every,
            ];
        }

        if ($this->ownEmailDue !== null && $this->ownEmail !== null) {
            $due = ($this->ownEmailDue)();
            if ($due !== null) {
                $plans['own_listings_email'] = [
                    'since' => $due,
                    'key'   => 'own_listings_email_claim',
                    'seen'  => $s['own_listings_email_claim'],
                    'claim' => (string) $now,
                ];
            }
        }

        return $plans;
    }

    /**
     * The update email, when there's a version to tell the owner about.
     *
     * Its claim holds the version and the time, and nothing ever clears it. It's
     * free to take when it's missing, empty, unreadable, or for the version the owner
     * was last told about (that email went). Otherwise the claim is a try that hasn't
     * been sent yet, or is being sent right now, and it waits a day from that try,
     * whichever version is new now: a mail server that's down for one version is down
     * for the next one too.
     *
     * @param array<string, array{exists: bool, value: ?string}> $s
     * @return array{since: int, key: string, seen: array{exists: bool, value: ?string}, claim: string, version: string}|null
     */
    private function updateEmailPlan(array $s, int $now): ?array
    {
        $status = $this->updateStatus();
        if ($status->latest === null || !$this->updates->shouldSendNotification($status)) {
            return null;
        }

        [$claimedVersion, $claimedAt] = self::readClaim($s['update_notify_claim']['value']);
        $since = $claimedVersion === null || $claimedVersion === $s['update_notified_version']['value']
            ? 0
            : $claimedAt + self::UPDATE_RETRY_AFTER;

        return [
            'since'   => $since,
            'key'     => 'update_notify_claim',
            'seen'    => $s['update_notify_claim'],
            'claim'   => $status->latest . ' ' . $now,
            'version' => $status->latest,
        ];
    }

    /**
     * The jobs this run can start now, oldest first (equally old: in JOBS order). An
     * admin page never asks GitHub itself here; it has UpdateChecker's own check. Nor
     * does it check the TFL/TAFL feeds or send the network warning emails, which wait
     * for a visit, the checking link or the scheduled task.
     *
     * @param array<string, array<string, mixed>> $schedule
     * @param array<string, true>                 $looked
     * @return array<string, array<string, mixed>>
     */
    private function dueNow(array $schedule, array $looked, int $now): array
    {
        $due = [];
        foreach (self::JOBS as $job) {
            if (!isset($schedule[$job]) || isset($looked[$job]) || $schedule[$job]['since'] > $now) {
                continue;
            }
            if (in_array($job, ['update_fetch', 'wishlist_watch', 'own_listings_email'], true) && $this->trigger === self::ADMIN) {
                continue;
            }
            $due[$job] = $schedule[$job];
        }
        // uasort keeps equal items in the order they came, which is JOBS order.
        uasort($due, static fn(array $a, array $b): int => $a['since'] <=> $b['since']);

        return $due;
    }

    /**
     * Saves when the next job is due, as "<time> <count>". The time is when the
     * earliest switched-on job is due, at least 1 (a job due "since forever" is due
     * now); 0 means nothing is switched on. The count goes up by one with every save,
     * so no two saves are ever the same text.
     *
     * The time is worked out from settings read a moment ago, so it's only saved over
     * the text read with them. If that text has changed, another request saved after
     * reading later settings, so this one reads them again and works the time out
     * afresh instead of putting an older plan over theirs.
     *
     * Why the count: a request that has just changed something the time depends on
     * can work out the very time that's already saved. Say the overdue check is due
     * now and an admin switches on a digest that's also due now: the time stays "now".
     * Without the count that save would leave the row exactly as it was, and a request
     * that had read the settings before the switch (digest off, overdue just sent)
     * could then put tomorrow over it, hiding the digest until tomorrow. With the
     * count, the switch's save changes the row, so that request's save fails and it
     * reads the settings again.
     *
     * So $changed says this request just changed what the time depends on: a switch
     * saved (writeNextDue()), or a run that started a job (a timer moved on, a new
     * version found). It saves even when the time is the same. Anyone else saves only
     * when the time is different, so a page load with nothing due writes nothing.
     *
     * Up to three tries. Two would do: whoever beats the first try may have read the
     * settings before this request's change, but whoever beats the second read them
     * after the first try did, so after the change too.
     *
     * @param array<string, array<string, mixed>>                $schedule
     * @param array<string, array{exists: bool, value: ?string}> $settings
     */
    private function saveNextDue(array $schedule, array $settings, bool $changed): void
    {
        for ($try = 0; $try < 3; $try++) {
            $time  = $schedule === [] ? 0 : max(1, min(array_column($schedule, 'since')));
            $saved = $settings['scheduled_checks_next_due'];
            [$savedTime, $savedCount] = self::readNextDue($saved['value']);
            if (!$changed && $savedTime === $time) {
                return;
            }
            if ($this->claim('scheduled_checks_next_due', $saved, $time . ' ' . ($savedCount + 1))) {
                return;
            }
            $settings = $this->readSettings();
            $schedule = $this->schedule($settings, ($this->now)());
        }
    }

    // -----------------------------------------------------------------------
    // The jobs
    // -----------------------------------------------------------------------

    /**
     * Runs one job to the end. A failure is logged under the job's name, and the job
     * waits for its own timer: its claim has already moved it on.
     *
     * @param array<string, mixed> $plan
     */
    private function runJob(string $job, array $plan): string
    {
        try {
            if (!$this->claim($plan['key'], $plan['seen'], $plan['claim'])) {
                return 'claimed elsewhere';
            }

            return match ($job) {
                'overdue'        => $this->sendOverdue(),
                'digest'         => $this->sendDigest(),
                'update_fetch'   => $this->fetchUpdate(),
                'update_email'   => $this->sendUpdate((string) $plan['version'], (string) $plan['claim']),
                'wishlist_watch' => $this->runWatch((bool) $plan['page_one'], (string) $plan['claim']),
                'own_listings_email' => ($this->ownEmail)(
                    fn(string $to, string $subject, string $body) => $this->sendEmail($to, $subject, $body),
                    $this->trigger !== self::VISITOR,
                ),
            };
        } catch (\Throwable $e) {
            $this->logFailure(self::JOB_NAMES[$job], $job, $e);
            return 'failed';
        }
    }

    /**
     * The overdue reminder. Its claim is the day's check, made before looking, so a
     * day with nothing overdue, or a mail server that's down, still waits the day.
     * overdue_notify_last_emailed is only written once an email has gone out: it's
     * what Settings shows as "Last notification sent".
     */
    private function sendOverdue(): string
    {
        $days  = max(1, (int) ($this->settings->get('overdue_days', '55') ?? '55'));
        $stale = $this->listings->getStaleListings($days);
        if ($stale === []) {
            return 'nothing overdue';
        }

        $to = $this->ownerEmail();
        if ($to === '') {
            return 'no contact email';
        }

        $siteName = (string) ($this->config->get('site_name', 'your collective') ?? '');
        $adminUrl = $this->adminUrl();
        $lines    = array_map(static fn($l) => '- ' . $l->title . ' (' . $l->url . ')', $stale);

        $tplPath = LUSTER_BASE . '/templates/email/admin-overdue-listings.txt';
        if (is_file($tplPath)) {
            $body = str_replace(
                ['{listings}', '{collective_name}', '{admin_url}', '{days}'],
                [implode("\n", $lines), $siteName, $adminUrl, (string) $days],
                (string) file_get_contents($tplPath),
            );
        } else {
            $body = "The following fanlistings on {$siteName} haven't been updated in {$days}+ days:\n\n"
                  . implode("\n", $lines)
                  . "\n\nLog in to mark them updated: {$adminUrl}";
        }

        $this->sendEmail($to, '[' . $siteName . '] Overdue fanlistings', $body);
        $this->settings->set('overdue_notify_last_emailed', (string) ($this->now)());
        $this->activity->log($this->adminId, 'overdue_notification', 'Overdue notification sent for ' . count($stale) . ' listing(s)', $this->ip());

        return 'sent';
    }

    /**
     * The weekly digest. Its claim is the 6-hourly look. An empty queue leaves the
     * week alone, so the week still counts from the last real digest, and a gather or
     * send that fails is tried again at the next look, never a week later.
     */
    private function sendDigest(): string
    {
        $data = ($this->gather)();
        if ((int) ($data['grand_total'] ?? 0) === 0) {
            return 'nothing waiting';
        }

        $to = $this->ownerEmail();
        if ($to === '') {
            // Nothing can be sent, so the week counts as done, as it always has.
            $this->settings->setStrict('pending_digest_last_sent', (string) ($this->now)());
            return 'no contact email';
        }

        $siteName = (string) ($this->config->get('site_name', 'your collective') ?? '');
        $body     = $this->digest->renderEmailBody($data, $siteName, $this->adminUrl());

        $this->sendEmail($to, '[' . $siteName . '] Pending items digest', $body);
        // Only the claim holder gets here, so a plain write is enough.
        $this->settings->setStrict('pending_digest_last_sent', (string) ($this->now)());
        $this->activity->log($this->adminId, 'pending_digest_notification', 'Pending items digest sent (' . (int) $data['grand_total'] . ' item(s))', $this->ip());

        return 'sent';
    }

    /** Asks GitHub for the latest version, once a day, outside admin pages. */
    private function fetchUpdate(): string
    {
        return $this->updates->getStatus(force: true)->checkFailed ? 'check failed' : 'checked';
    }

    /**
     * The check of the TFL/TAFL feeds, with this trigger's deadline and older-page limit.
     * Its timer is already claimed, so the check never claims again; it can still say
     * "still running" when an earlier check hasn't let go of the networks yet. The
     * deadline starts now, not when the run began: once started, a job gets its time.
     *
     * A check that was to ask for page 1 and really ran moves wishlist_watch_page_one_at
     * on, to $claimedAt: the time its claim wrote to the attempt timer, so both timers
     * count from the same moment. The time it finished would be a few seconds later,
     * and the next check, due an interval after the attempt, would then come a few
     * seconds too early for page 1 and put it off a whole interval. One that read
     * nothing ("still running", "off") or failed leaves it, so the next check asks for
     * page 1 instead.
     */
    private function runWatch(bool $askPageOne, string $claimedAt): string
    {
        $visitor = $this->trigger === self::VISITOR;

        $outcome = ($this->watch)(
            $askPageOne,
            $visitor ? self::WATCH_VISITOR_PAGES : self::WATCH_PAGES,
            new Deadline($visitor ? self::WATCH_VISITOR_SECONDS : self::WATCH_SECONDS, $this->clock),
            // Its email goes through sendEmail(), so a visitor's request still sends one at most.
            fn(string $to, string $subject, string $body) => $this->sendEmail($to, $subject, $body),
        );
        if ($askPageOne && $outcome !== 'still running' && $outcome !== 'off') {
            // Only the claim holder gets here, so a plain write is enough.
            $this->settings->setStrict('wishlist_watch_page_one_at', $claimedAt);
        }

        return $outcome;
    }

    /**
     * The email about a new version. After winning the claim, everything is read
     * again: between this request's read and its claim, another one may have found a
     * different latest version, or sent this email. The told version is read strictly.
     *
     * When the latest version changed, this request still holds the claim ($held), so
     * it moves the claim on to that version and tells the owner about that one. The
     * claim then says which version this try is for, as it always does.
     */
    private function sendUpdate(string $version, string $held): string
    {
        $status = $this->updateStatus();
        if ($status->latest !== null && $status->latest !== $version && $status->updateAvailable) {
            if (!$this->claim('update_notify_claim', ['exists' => true, 'value' => $held], $status->latest . ' ' . ($this->now)())) {
                return 'claimed elsewhere';
            }
            $version = $status->latest;
        }

        if ($this->settings->getStrict('update_notified_version') === $version) {
            return 'already sent';
        }
        if ($status->latest !== $version || !$this->updates->shouldSendNotification($status)) {
            // Switched off since, or this version isn't newer than what's installed now.
            return 'nothing to send';
        }

        $to = $this->ownerEmail();
        if ($to === '') {
            // Nothing can be sent, so this version counts as told, as it always has.
            $this->updates->markNotified($version);
            return 'no contact email';
        }

        $siteName = (string) ($this->config->get('site_name', 'Luster') ?? '');
        $body     = "A new version of Luster is available.\n\n"
            . 'Installed: ' . $status->installed . "\n"
            . 'Available: ' . $version . "\n\n"
            . ($status->releaseUrl !== null ? 'Release: ' . $status->releaseUrl . "\n\n" : '')
            . 'Log in to update: ' . $this->adminUrl();

        $this->sendEmail($to, '[' . $siteName . '] Luster ' . $version . ' is available', $body);
        $this->updates->markNotified($version);
        $this->activity->log($this->adminId, 'update_notification', 'Update notification sent for Luster ' . $version, $this->ip());

        return 'sent';
    }

    // -----------------------------------------------------------------------
    // Claims
    // -----------------------------------------------------------------------

    /**
     * Moves timer $key from the value this request read ($seen) to $value, and says
     * whether this request did it (SettingClaim::take(), which says how). For a timer,
     * $value is always new (a later time, or a later version and time), so a change is
     * never mistaken for none. saveNextDue() uses this too: its time can move back,
     * but its count always moves on. A failure other than someone else getting there
     * first is thrown, to be logged as the job's failure.
     *
     * @param array{exists: bool, value: ?string} $seen
     */
    private function claim(string $key, array $seen, string $value): bool
    {
        return SettingClaim::take($this->db, $key, $seen, $value);
    }

    // -----------------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------------

    /**
     * Every key in KEYS, telling a missing row from one holding NULL: a claim needs
     * to know which. Throws when the read fails, so nothing is ever due on a guess.
     *
     * @return array<string, array{exists: bool, value: ?string}>
     */
    private function readSettings(): array
    {
        $keys  = array_values(array_unique([...self::KEYS, ...$this->watchSwitches]));
        $marks = implode(', ', array_fill(0, count($keys), '?'));
        $stmt  = $this->db->prepare("SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key IN ({$marks})");
        $stmt->execute($keys);

        $found = [];
        foreach ($stmt->fetchAll() as $row) {
            $found[(string) $row['setting_key']] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
        }

        $settings = [];
        foreach ($keys as $key) {
            $settings[$key] = ['exists' => array_key_exists($key, $found), 'value' => $found[$key] ?? null];
        }

        return $settings;
    }

    /**
     * The update status as it's saved right now, read again every time it's asked
     * for. A version read earlier in a run can be one another request has moved on
     * from since, and deciding with it would tell the owner about an older version
     * and put the told version back.
     *
     * An admin page first has UpdateChecker's own check, once a run: it asks GitHub at
     * most hourly once it has checked before, and saves what it finds. Everything else
     * only reads what's saved, and asks GitHub through the update_fetch job.
     */
    private function updateStatus(): UpdateStatus
    {
        if ($this->trigger === self::ADMIN && !$this->adminStatusChecked) {
            $this->adminStatusChecked = true;
            $this->updates->getStatus();
        }

        return $this->updates->getCachedStatus();
    }

    /** Counts as this run's email even when it fails: a request only waits on one. */
    private function sendEmail(string $to, string $subject, string $body): void
    {
        $this->emailTried = true;
        ($this->send)($to, $subject, $body);
    }

    private function recordRun(): void
    {
        try {
            $this->settings->setStrict('scheduled_checks_last_run', (string) ($this->now)());
            $this->settings->setStrict('scheduled_checks_last_trigger', (string) $this->trigger);
        } catch (\Throwable $e) {
            $this->logFailure('Scheduled checks', 'run', $e);
        }
    }

    private function logFailure(string $what, string $job, \Throwable $e): void
    {
        try {
            $this->errors->log($what . ' failed: ' . $e->getMessage(), 'error', 'ScheduledChecks::' . $job);
        } catch (\Throwable) {
            // The database is down too: nothing more can be done.
        }
    }

    private function ownerEmail(): string
    {
        return (string) ($this->config->get('owner_email', '') ?? '');
    }

    private function adminUrl(): string
    {
        return rtrim((string) ($this->config->get('app_url', '') ?? ''), '/') . '/admin';
    }

    /** The admin's address for the Activity Log; nobody else's is ever logged. */
    private function ip(): string
    {
        return $this->trigger === self::ADMIN ? (string) ($_SERVER['REMOTE_ADDR'] ?? '') : '';
    }

    /**
     * Whether any feature that reads the feeds is switched on: exactly '1', since they
     * make outside requests.
     *
     * @param array<string, array{exists: bool, value: ?string}> $s
     */
    private function anyWatchOn(array $s): bool
    {
        foreach ($this->watchSwitches as $key) {
            if (($s[$key]['value'] ?? null) === '1') {
                return true;
            }
        }

        return false;
    }

    /** @param array{exists: bool, value: ?string} $setting a switch: on unless it's saved as something other than '1' */
    private static function switchedOn(array $setting): bool
    {
        return $setting['value'] === null || $setting['value'] === '1';
    }

    /** @param array{exists: bool, value: ?string} $setting a timer: 0 when it's missing, empty or not a time */
    private static function time(array $setting): int
    {
        return $setting['value'] !== null && ctype_digit($setting['value']) ? (int) $setting['value'] : 0;
    }

    /** @param array{exists: bool, value: ?string} $setting the watcher's hours: one of the choices, or the default */
    private static function watchHours(array $setting): int
    {
        foreach (self::WATCH_EVERY_CHOICES as $hours) {
            if ($setting['value'] === (string) $hours) {
                return $hours;
            }
        }

        return self::WATCH_EVERY_DEFAULT;
    }

    /**
     * The saved next-due text's time and count, or [null, 0] when there's none or it
     * can't be read (then any save is a change). VisitorChecks reads the time too.
     *
     * @return array{0: ?int, 1: int}
     */
    public static function readNextDue(?string $saved): array
    {
        if ($saved === null || preg_match('/^(\d+) (\d+)$/', $saved, $m) !== 1) {
            return [null, 0];
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /**
     * An update claim's version and time, or [null, 0] when there's none or it can't
     * be read.
     *
     * @return array{0: ?string, 1: int}
     */
    private static function readClaim(?string $claim): array
    {
        if ($claim === null || preg_match('/^(\S+) (\d+)$/', $claim, $m) !== 1) {
            return [null, 0];
        }

        return [$m[1], (int) $m[2]];
    }
}
