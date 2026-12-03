<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Watcher\WatchDelivery;
use Luster\Addons\Wishlist\Watcher\WishlistWatchMatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Wishlist Watcher, unit W4a: which matches wait for the owner's email (WatchDelivery),
 * after each matching pass. Posts are stored for real (NetworkUpdatesRepo), so an edit
 * that takes a mention out, or puts it back, goes through the real reconciling.
 */
final class WatchDeliveryTest extends TestCase
{
    private const DAY = 86400;

    private int $now = 1_800_000_000;

    private TracingPdo $pdo;

    private Database $db;

    private NetworkUpdatesRepo $updates;

    /** @var array{days: int, email_open: bool, email_risk: bool} */
    private array $settings = ['days' => 30, 'email_open' => true, 'email_risk' => true];

    /** @var array<int, int> post id => how many times it was edited (each edit changes its body) */
    private array $edits = [];

    protected function setUp(): void
    {
        $this->pdo = TracingPdo::memory();
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::WISHLIST_DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }
        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_delivery_cfg_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return [];');
        $this->db = new Database(new Config($cfg));
        unlink($cfg);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
        $this->updates = new NetworkUpdatesRepo($this->db);
    }

    // -----------------------------------------------------------------------
    // Which new matches wait
    // -----------------------------------------------------------------------

    public function testANewSureMatchAnAutomaticCheckFoundWaits(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -2, [self::open('Moonlit Harbor')]);

        $this->pass('automatic');

        self::assertSame([['waiting', '']], $this->states($wish));
    }

    public function testMatchesFoundWhileTheOwnerIsLookingNeverWait(): void
    {
        $byCheck = $this->wish('Moonlit Harbor');
        $this->post(1, -2, [self::open('Moonlit Harbor')]);
        $this->pass('check_now');

        $bySave = $this->wish('Velvet Comet');
        $this->post(2, -1, [self::open('Velvet Comet')]);
        $this->pass('wish_saved', [$bySave]);
        $this->pass('automatic');

        self::assertSame([['not_needed', '']], $this->states($byCheck), 'Check Now found it');
        self::assertSame([['not_needed', '']], $this->states($bySave), 'saving the wish found it');
    }

    public function testAPossibleMatchNeverWaits(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -2, [self::open('Moonlit Harbor (2019)')]);

        $this->pass('automatic');

        self::assertSame([['not_needed', '']], $this->states($wish));
    }

    public function testOnlyNewsThatsSwitchedOnWaits(): void
    {
        $this->settings['email_open'] = false;
        $opening = $this->wish('Moonlit Harbor');
        $risk    = $this->wish('Velvet Comet');
        $taken   = $this->wish('Glass Orchard');
        $this->post(1, -2, [self::open('Moonlit Harbor'), self::atRisk('Velvet Comet'), self::taken('Glass Orchard')]);

        $this->pass('automatic');

        self::assertSame([['not_needed', '']], $this->states($opening), 'openings are off');
        self::assertSame([['waiting', '']], $this->states($risk));
        self::assertSame([['not_needed', '']], $this->states($taken), 'taken is never news');
    }

    public function testAFirstReadWithAnOpeningAndThenAMoveWaitsForNothing(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -20, [self::open('Moonlit Harbor')]);
        $this->post(2, -5, [self::taken('Moonlit Harbor')]);

        $this->pass('automatic');

        self::assertSame([['not_needed', ''], ['not_needed', '']], $this->states($wish), 'the opening is history; the move is no news');
    }

    public function testTheSameNewsAgainIsARepeatButAnotherStatusInBetweenMakesItNews(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -20, [self::open('Moonlit Harbor')]);
        $this->pass('automatic');
        $this->markSent($wish);

        $this->post(2, -10, [self::open('Moonlit Harbor')]);
        $this->pass('automatic');
        self::assertSame([['sent', ''], ['not_needed', '']], $this->states($wish), 'open again with nothing in between');

        $other = $this->wish('Velvet Comet');
        $this->post(3, -19, [self::open('Velvet Comet')]);
        $this->pass('automatic');
        $this->markSent($other);
        $this->post(4, -15, [self::atRisk('Velvet Comet')]);
        $this->post(5, -9, [self::open('Velvet Comet')]);
        $this->pass('automatic');
        self::assertSame([['sent', ''], ['not_needed', ''], ['waiting', '']], $this->states($other), 'at risk in between: the new opening is news');
    }

    // -----------------------------------------------------------------------
    // Waiting, cancelled, and back again
    // -----------------------------------------------------------------------

    public function testAWaitingEmailIsCancelledWhenTheListingMovesOn(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor')]);
        $this->pass('automatic');

        $this->post(2, -1, [self::taken('Moonlit Harbor')]);
        $this->pass('automatic');

        self::assertSame([['cancelled', 'superseded'], ['not_needed', '']], $this->states($wish));
    }

    public function testAnOpeningTakenOutOfItsPostAndPutBackWaitsAgain(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor'), self::open('Velvet Comet')]);
        $this->pass('automatic');

        $this->post(1, -5, [self::open('Velvet Comet')]);
        $this->pass('automatic');
        self::assertSame([['cancelled', 'withdrawn']], $this->states($wish));

        $this->post(1, -5, [self::open('Moonlit Harbor'), self::open('Velvet Comet')]);
        $this->pass('automatic');
        self::assertSame([['waiting', '']], $this->states($wish), 'the same mention row came back');
    }

    public function testAnOpeningWhoseMoveIsTakenOutWaitsAgain(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor')]);
        $this->pass('automatic');
        $this->post(2, -1, [self::taken('Moonlit Harbor'), self::taken('Velvet Comet')]);
        $this->pass('automatic');
        self::assertSame('superseded', $this->states($wish)[0][1]);

        $this->post(2, -1, [self::taken('Velvet Comet')]);
        $this->pass('automatic');

        self::assertSame(['waiting', ''], $this->states($wish)[0]);
    }

    public function testSeenDismissedSwitchedOffAndSentStayAsTheyAreWhenAMentionComesBack(): void
    {
        $seen      = $this->wish('Moonlit Harbor');
        $dismissed = $this->wish('Velvet Comet');
        $off       = $this->wish('Glass Orchard');
        $sent      = $this->wish('Paper Lantern');
        $all       = [self::open('Moonlit Harbor'), self::open('Velvet Comet'), self::atRisk('Glass Orchard'), self::open('Paper Lantern')];
        $this->post(1, -5, $all);
        $this->pass('automatic');

        $this->stamp($seen, 'seen_at', 'seen');
        $this->stamp($dismissed, 'dismissed_at', 'dismissed');
        $this->markSent($sent);
        $this->settings['email_risk'] = false;
        $this->pass('automatic');
        self::assertSame([['cancelled', 'switched_off']], $this->states($off));
        $this->settings['email_risk'] = true;

        $this->post(1, -5, []);
        $this->pass('automatic');
        $this->post(1, -5, $all);
        $this->pass('automatic');

        self::assertSame([['cancelled', 'seen']], $this->states($seen));
        self::assertSame([['cancelled', 'dismissed']], $this->states($dismissed));
        self::assertSame([['cancelled', 'switched_off']], $this->states($off), 'switched back on: still not sent');
        self::assertSame([['sent', '']], $this->states($sent));
    }

    public function testAGrantedWishCancelsItsWaitingEmail(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor')]);
        $this->pass('automatic');

        $this->pdo->quiet("UPDATE lstr_wishlist SET type = 'granted' WHERE id = {$wish}");
        $this->pass('automatic');

        self::assertSame([['cancelled', 'wish_changed']], $this->states($wish));
    }

    public function testAMatchSeenWhileItsJudgedIsLeftAlone(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor')]);
        // The owner marks it seen between the pass's read and its write.
        $this->pdo->beforeStatement = function (string $sql) use ($wish): void {
            if (str_contains($sql, "SET email_state = 'waiting'")) {
                $this->pdo->beforeStatement = null;
                $this->pdo->quiet('UPDATE ' . WishlistWatchRepo::MATCHES . " SET seen_at = {$this->now} WHERE wishlist_id = {$wish}");
            }
        };

        $this->pass('automatic');
        self::assertSame([['undecided', '']], $this->states($wish), "the write didn't happen");

        $this->pass('check_now');
        self::assertSame([['not_needed', '']], $this->states($wish), 'the next pass, whichever it is, decides: seen');
    }

    /** A pass that stops after storing its new matches, before deciding them. */
    public function testMatchesAPassCouldntDecideAreDecidedByTheNext(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor')]);
        $this->pdo->failOn    = "/email_state IN \\('undecided', 'waiting'\\)/";
        $this->pdo->failTimes = 1;

        try {
            $this->pass('automatic');
            self::fail('the decision failed');
        } catch (\PDOException) {
        }
        self::assertSame([['undecided', '']], $this->states($wish), 'stored, and still to be decided');

        $this->pass('automatic');
        self::assertSame([['waiting', '']], $this->states($wish));
    }

    public function testAnOpeningPutBackWhileOpeningsAreOffStaysSwitchedOff(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor'), self::open('Velvet Comet')]);
        $this->pass('automatic');
        $this->post(1, -5, [self::open('Velvet Comet')]);
        $this->pass('automatic');
        self::assertSame([['cancelled', 'withdrawn']], $this->states($wish));

        $this->settings['email_open'] = false;
        $this->post(1, -5, [self::open('Moonlit Harbor'), self::open('Velvet Comet')]);
        $this->pass('automatic');
        self::assertSame([['cancelled', 'switched_off']], $this->states($wish), 'the newer reason');

        $this->settings['email_open'] = true;
        $this->pass('automatic');
        self::assertSame([['cancelled', 'switched_off']], $this->states($wish), 'switched back on: still not sent');
    }

    public function testAPossibleMatchAnAutomaticCheckMakesSureIsNews(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor (2019)')]);
        $this->pass('automatic');
        self::assertSame([['not_needed', '']], $this->states($wish), 'only possible');

        (new WishlistWatchRepo($this->db))->addName($wish, 'Moonlit Harbor (2019)', WishlistWatchRepo::ALIAS, $this->now);
        $this->pass('automatic');

        self::assertSame([['waiting', '']], $this->states($wish), 'now an alias: news like a new match');
    }

    /** The new kind and the reopened decision are one write: a failure leaves neither, and the next pass does both. */
    public function testAMatchMadeSureInAPassThatFailsIsNewsInTheNext(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor (2019)')]);
        $this->pass('automatic');
        (new WishlistWatchRepo($this->db))->addName($wish, 'Moonlit Harbor (2019)', WishlistWatchRepo::ALIAS, $this->now);
        // The write that records the decision fails (it's also the one that saves the kind).
        $this->pdo->failOn    = '/email_state = CASE WHEN/';
        $this->pdo->failTimes = 1;

        try {
            $this->pass('automatic');
            self::fail('the kind change failed');
        } catch (\PDOException) {
        }
        $kind = $this->pdo->query('SELECT kind FROM ' . WishlistWatchRepo::MATCHES . " WHERE wishlist_id = {$wish}")->fetchColumn();
        self::assertSame(['possible', [['not_needed', '']]], [$kind, $this->states($wish)], 'nothing half-written');

        $this->pass('automatic');
        self::assertSame([['waiting', '']], $this->states($wish));
    }

    public function testAnEmailedMatchThatGoesPossibleAndSureAgainStaysSent(): void
    {
        $wish  = $this->wish('Moonlit Harbor');
        $repo  = new WishlistWatchRepo($this->db);
        $repo->addName($wish, 'Moonlit Harbor (2019)', WishlistWatchRepo::ALIAS, $this->now);
        $this->post(1, -5, [self::open('Moonlit Harbor (2019)')]);
        $this->pass('automatic');
        $this->markSent($wish);

        $repo->replaceAliases($wish, [], $this->now);
        $this->pass('automatic');
        $repo->addName($wish, 'Moonlit Harbor (2019)', WishlistWatchRepo::ALIAS, $this->now);
        $this->pass('automatic');

        self::assertSame([['sent', '']], $this->states($wish), 'only a match never decided before goes back to undecided');
    }

    public function testAMatchMadeSureWhileTheOwnerIsLookingStaysQuiet(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor (2019)')]);
        $this->pass('automatic');

        (new WishlistWatchRepo($this->db))->addName($wish, 'Moonlit Harbor (2019)', WishlistWatchRepo::ALIAS, $this->now);
        $this->pass('wish_saved', [$wish]);
        $this->pass('automatic');

        self::assertSame([['not_needed', '']], $this->states($wish), 'the owner saved the name, so they know');
    }

    public function testTheRuleItself(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post(1, -5, [self::open('Moonlit Harbor')]);
        $this->pass('automatic');
        $delivery = new WatchDelivery($this->db, new WishlistWatchRepo($this->db));
        $rows     = $delivery->rows('w.wishlist_id = ?', [$wish]);
        $row      = reset($rows);
        $context  = $delivery->context($rows);

        self::assertNull($delivery->reasonAgainst($row, $this->settings, $context));
        self::assertSame('seen', $delivery->reasonAgainst(['seen_at' => 1, 'dismissed_at' => 1] + $row, $this->settings, $context), 'seen comes first');
        self::assertSame('wish_changed', $delivery->reasonAgainst(['wish_exists' => false] + $row, $this->settings, $context));
        self::assertSame('weaker_match', $delivery->reasonAgainst(['kind' => 'possible'] + $row, $this->settings, $context));
        self::assertSame('withdrawn', $delivery->reasonAgainst(['withdrawn_at' => 1] + $row, $this->settings, $context));
        self::assertSame('switched_off', $delivery->reasonAgainst($row, ['email_open' => false] + $this->settings, $context));
        self::assertSame('switched_off', $delivery->reasonAgainst(['status' => UpdateMention::CLEARED] + $row, $this->settings, $context), 'cleared is never news');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @param list<int>|null $wishIds */
    private function pass(string $foundBy, ?array $wishIds = null): void
    {
        $repo    = new WishlistWatchRepo($this->db);
        $outcome = (new WishlistWatchMatcher($this->db, $repo))->match($this->now, 30, $foundBy, $wishIds);
        (new WatchDelivery($this->db, $repo))->afterMatching($this->settings);
    }

    private function wish(string $subject): int
    {
        $this->db->prepare("INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, '', 'wanted', 1)")->execute([$subject]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Stores TFL's post $id, published $daysAgo days ago, saying $mentions. Storing it
     * again with other mentions is an edit.
     *
     * @param list<UpdateMention> $mentions
     */
    private function post(int $id, int $daysAgo, array $mentions): void
    {
        $this->edits[$id] = ($this->edits[$id] ?? -1) + 1;
        $post = new UpdatePost('tfl', $id, 'Update ' . $id, 'https://thefanlistings.org/updates/?p=' . $id, $this->now + $daysAgo * self::DAY, ['Movies'], '<p>' . $id . ' edit ' . $this->edits[$id] . '</p>');
        $this->updates->storePost($post, new PostReading($mentions, []), $this->now);
    }

    private static function open(string $subject): UpdateMention
    {
        return new UpdateMention(UpdateMention::AVAILABLE, $subject, '', '', 'Closed Movies (open for applications)', null);
    }

    private static function atRisk(string $subject): UpdateMention
    {
        return new UpdateMention(UpdateMention::AT_RISK, $subject, '', '', 'Overdue', '2026-12-20');
    }

    private static function taken(string $subject): UpdateMention
    {
        return new UpdateMention(UpdateMention::TAKEN, $subject, '', '', 'Moved', null);
    }

    private function markSent(int $wish): void
    {
        $this->pdo->quiet('UPDATE ' . WishlistWatchRepo::MATCHES . " SET email_state = 'sent', emailed_at = {$this->now} WHERE wishlist_id = {$wish} AND email_state = 'waiting'");
    }

    /** As markSeen() / dismiss() do: the stamp, then the waiting email cancelled. */
    private function stamp(int $wish, string $column, string $reason): void
    {
        $this->pdo->quiet('UPDATE ' . WishlistWatchRepo::MATCHES . " SET {$column} = {$this->now} WHERE wishlist_id = {$wish}");
        $this->pdo->quiet('UPDATE ' . WishlistWatchRepo::MATCHES . " SET email_state = 'cancelled', cancel_reason = '{$reason}' WHERE wishlist_id = {$wish} AND email_state = 'waiting'");
    }

    /** @return list<array{0: string, 1: string}> each of the wish's matches, oldest first: [email_state, cancel_reason] */
    private function states(int $wish): array
    {
        $rows = $this->pdo->query('SELECT email_state, cancel_reason FROM ' . WishlistWatchRepo::MATCHES . " WHERE wishlist_id = {$wish} ORDER BY id")->fetchAll(\PDO::FETCH_NUM);

        return array_map(static fn(array $r): array => [(string) $r[0], (string) $r[1]], $rows);
    }
}
