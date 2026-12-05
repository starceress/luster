<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Core\NetworkAddressGuard;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use Luster\Support\NetworkUpdates\UpdatesCheck;
use Luster\Support\NetworkUpdates\UpdatesRun;
use Luster\Support\OwnListings\OwnListingsRepo;
use Luster\Support\OwnListings\OwnListingsWatch;
use Luster\Support\OwnListings\OwnWarning;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Your own listings at risk (own-listings plan W5b) on a stand-in database: which
 * listings are checked, the merged spellings through reading and storing, warnings,
 * Dealt with it, Not mine, what a check notes, and clean-up. The deciding rules
 * themselves are OwnListingsJudgeTest's.
 */
final class OwnListingsWatchTest extends TestCase
{
    private const DAY = 86400;

    private int $now = 1_800_000_000;

    private TracingPdo $pdo;
    private Database $db;
    private Config $config;
    private NetworkUpdatesRepo $updates;

    private int $nextPost = 7000;

    /** @var list<string> */
    private array $requests = [];

    /** The body of TFL's one post on the fake feed. */
    private string $feedPost = '<p><strong>Overdue</strong><br />Moon</p>';

    /** Runs when a check asks TFL for page 2 (then the feed answers that there's none). */
    private ?\Closure $duringPageTwo = null;

    protected function setUp(): void
    {
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_ownlistings_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => ''], true) . ';');
        $this->config = new Config($cfgPath);
        unlink($cfgPath);

        $this->pdo            = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::OWN_LISTINGS_DDL . ';' . self::LISTINGS_DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->db = new Database($this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
        $this->updates = new NetworkUpdatesRepo($this->db);

        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // Which listings are checked
    // -----------------------------------------------------------------------

    public function testOnlyCurrentListingsWithANetworkAreChecked(): void
    {
        $tfl      = $this->listing('Moon', network: 'tfl');
        $tafl     = $this->listing('Sun', network: 'tafl');
        $none     = $this->listing('Star', network: '');
        $this->listing('Upcoming', status: 1);
        $this->listing('Inactive', status: 0);
        $closed   = $this->listing('Closed', status: 0);
        $this->pdo->quiet("INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES ({$closed}, 'closed')");

        $found = $this->watch()->listings();

        self::assertSame([[$tfl, 'tfl'], [$tafl, 'tafl']], array_map(static fn($l): array => [$l->id, $l->network], $found['checked']));
        self::assertSame([$none], array_column($found['unchecked'], 'id'));
    }

    public function testNothingShowsWhileItsOff(): void
    {
        $this->listing('Moon');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>');

        self::assertSame([], $this->watch()->warnings());
        self::assertNull($this->watch()->begin(), 'and it gets no turn in a check');

        $this->switchOn();
        self::assertCount(1, $this->watch()->warnings());
        self::assertNotNull($this->watch()->begin());
    }

    public function testNothingShowsBeforeMigration122(): void
    {
        $this->switchOn();
        $this->listing('Moon');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>');
        $this->pdo->quiet('DROP TABLE lstr_own_listing_alerts');

        self::assertFalse($this->watch()->ready());
        self::assertSame([], $this->watch()->warnings());
        self::assertNull($this->watch()->begin());
    }

    // -----------------------------------------------------------------------
    // Spellings: "C++; C#" through reading, storing and matching
    // -----------------------------------------------------------------------

    public function testTwoSpellingsInOneSectionWarnBothListings(): void
    {
        $this->switchOn();
        $plus  = $this->listing('C++');
        $sharp = $this->listing('C#');
        $this->listing('C');

        $this->store('<p><strong>Overdue</strong><br />C++<br />C#</p>');

        self::assertSame(1, $this->rows('lstr_network_update_mentions'), 'one mention, as before');
        self::assertSame([$plus, $sharp], $this->warnedListings());
    }

    public function testTwoSpellingsWithTwoDatesKeepBothSpellingsAndTheEarlierDate(): void
    {
        $post    = $this->post('<p><strong>Overdue</strong><br />C++ (Dec 9th)<br />C# (Dec 2nd)<br />C++ (Dec 1st)<br />c# (Dec 3rd)</p>');
        $reading = UpdatePostReader::read($post);

        self::assertCount(1, $reading->mentions);
        self::assertSame('C++', $reading->mentions[0]->subject);
        self::assertSame(['C#'], $reading->mentions[0]->spellings, 'each spelling once');
        self::assertStringEndsWith('-12-01', (string) $reading->mentions[0]->deadline);
    }

    public function testReorderingRemovingAndPuttingBackKeepTheMentionsId(): void
    {
        $this->switchOn();
        $plus  = $this->listing('C++');
        $sharp = $this->listing('C#');

        $post = $this->store('<p><strong>Overdue</strong><br />C++<br />C#</p>');
        $id   = $this->mentionIds()[0];
        $this->watch()->dealtWith($plus, 'tfl', $id);

        $this->store('<p><strong>Overdue</strong><br />C#<br />C++</p>', $post);
        self::assertSame([$id], $this->mentionIds());
        self::assertSame([$sharp], $this->warnedListings(), "C++'s dealt-with row stays on the same id");

        $this->store('<p><strong>Overdue</strong><br />C#</p>', $post);
        self::assertSame([$id], $this->mentionIds());
        self::assertNull($this->spellingsOf($id), 'one spelling left: none stored');
        self::assertSame([$sharp], $this->warnedListings());

        $this->store('<p><strong>Overdue</strong><br />C#<br />C++</p>', $post);
        self::assertSame([$id], $this->mentionIds());
        self::assertSame('["C++"]', $this->spellingsOf($id));
        self::assertSame([$sharp], $this->warnedListings(), 'back again, still dealt with for C++');
    }

    public function testReadingAgainAddsSpellingsWithoutMovingKeysIdsOrIdentities(): void
    {
        // What version 1 stored: one mention, no other spelling.
        $old  = new UpdateMention(UpdateMention::AT_RISK, 'C++', '', '', 'Overdue', null);
        $post = $this->post('<p><strong>Overdue</strong><br />C++<br />C#</p>');
        $this->updates->storePost($post, new PostReading([$old], []), $this->now);
        $before = $this->pdo->query('SELECT id, mention_key, identity_key, subject_spellings FROM lstr_network_update_mentions')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertNull($before[0]['subject_spellings']);

        // The next version's read hash differs, so the post is reconciled.
        $this->pdo->quiet("UPDATE lstr_network_update_posts SET read_hash = 'from-version-1'");
        $stored = $this->updates->storePost($post, UpdatePostReader::read($post), $this->now + 60);

        $after = $this->pdo->query('SELECT id, mention_key, identity_key, subject_spellings FROM lstr_network_update_mentions')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame([(int) $before[0]['id']], $stored->kept);
        self::assertSame([], $stored->added);
        self::assertSame([], $stored->identities, "nobody's timeline changes");
        self::assertSame($before[0]['id'], $after[0]['id']);
        self::assertSame($before[0]['mention_key'], $after[0]['mention_key']);
        self::assertSame($before[0]['identity_key'], $after[0]['identity_key']);
        self::assertSame('["C#"]', $after[0]['subject_spellings']);
    }

    public function testStoringWorksBeforeTheSpellingsColumnIsThere(): void
    {
        $this->pdo->quiet('DROP TABLE lstr_network_update_mentions');
        $ddl = str_replace('subject_spellings TEXT NULL,', '', NetworkUpdatesTables::DDL);
        foreach (array_filter(array_map('trim', explode(';', $ddl))) as $sql) {
            if (str_contains($sql, 'lstr_network_update_mentions')) {
                $this->pdo->quiet($sql);
            }
        }
        $updates = new NetworkUpdatesRepo($this->db);
        $post    = $this->post('<p><strong>Overdue</strong><br />C++<br />C#</p>');

        $updates->storePost($post, UpdatePostReader::read($post), $this->now);
        $this->pdo->quiet("UPDATE lstr_network_update_posts SET read_hash = 'again'");
        $updates->storePost($post, UpdatePostReader::read($post), $this->now + 60);

        self::assertSame(1, $this->rows('lstr_network_update_mentions'));
    }

    // -----------------------------------------------------------------------
    // What the owner sees and does
    // -----------------------------------------------------------------------

    public function testAWarningSaysWhatThePostSays(): void
    {
        $this->switchOn();
        $moon = $this->listing('Moon', title: 'Moon FL');
        $this->store('<p><strong>Troubles: dead link</strong><br />Moon (Dec 12th)</p>');

        $w = $this->watch()->warnings();

        self::assertCount(1, $w);
        self::assertSame([$moon, 'Moon FL', OwnWarning::AT_RISK, 'Troubles: dead link', true], [$w[0]->listingId, $w[0]->listingTitle, $w[0]->kind, $w[0]->section, $w[0]->certain]);
        self::assertNotNull($w[0]->deadline);
        self::assertStringStartsWith('https://thefanlistings.org/', $w[0]->postUrl);
    }

    public function testDealtWithPutsItAwayUntilANewerPost(): void
    {
        $this->switchOn();
        $moon = $this->listing('Moon');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - 3 * self::DAY);
        $first = $this->watch()->warnings()[0];

        self::assertTrue($this->watch()->dealtWith($moon, 'tfl', $first->mentionId));
        self::assertSame([], $this->watch()->warnings());
        self::assertFalse($this->watch()->dealtWith($moon, 'tfl', $first->mentionId), 'already put away');
        self::assertFalse($this->watch()->dealtWith($moon, 'tafl', $first->mentionId), 'wrong network');

        $this->store('<p><strong>Overdue</strong><br />Moon</p>');
        self::assertCount(1, $this->watch()->warnings(), 'a newer post shows again');
    }

    public function testNotMineOnlyOnAWarningThatMayNotBeYours(): void
    {
        $this->switchOn();
        $home = $this->listing('Home');
        $this->store('<p><strong>Overdue</strong><br />Home</p>', categories: ['Songs']);
        $this->store('<p><strong>Overdue</strong><br />Home</p>', categories: ['Movies'], at: $this->now - 2 * self::DAY);

        $w = $this->watch()->warnings();
        self::assertSame([false, false], array_map(static fn(OwnWarning $w): bool => $w->certain, $w));

        $movies = $w[1];
        self::assertTrue($this->watch()->notMine($home, 'tfl', $movies->mentionId));

        $left = $this->watch()->warnings();
        self::assertSame([[$w[0]->mentionId, true]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $left), 'Songs is certain now');
        self::assertFalse($this->watch()->notMine($home, 'tfl', $left[0]->mentionId), "a certain warning can't be Not mine");
        self::assertSame([['Movies']], $this->pdo->query('SELECT context_label FROM lstr_own_listing_not_mine')->fetchAll(\PDO::FETCH_NUM));
    }

    public function testMentionsBeforeTheListingOpenedOrPastTheCutOffDontCount(): void
    {
        $this->switchOn();
        $this->listing('Moon', opened: date('Y-m-d', $this->now - 5 * self::DAY));
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - 10 * self::DAY);
        self::assertSame([], $this->watch()->warnings(), 'before it opened');

        $this->pdo->quiet("UPDATE owned SET opened = '0000-00-00'");
        self::assertCount(1, $this->watch()->warnings(), 'a zero date has no bound');

        $this->pdo->quiet('UPDATE owned SET opened = NULL');
        self::assertCount(1, $this->watch()->warnings(), 'nor a blank one');

        $this->pdo->quiet('UPDATE lstr_network_update_posts SET published_at = ' . ($this->now - (OwnListingsWatch::CUT_OFF_DAYS + 1) * self::DAY));
        self::assertSame([], $this->watch()->warnings(), 'past the cut-off, even with the rows still kept');
    }

    public function testAWarningOlderThanTheLookBackStillShows(): void
    {
        $this->switchOn();
        $this->listing('Moon');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - 90 * self::DAY);

        self::assertCount(1, $this->watch()->warnings());
    }

    public function testTheOneTimeNote(): void
    {
        self::assertTrue($this->watch()->showNote());
        $this->watch()->dismissNote();
        self::assertFalse($this->watch()->showNote());

        $this->pdo->quiet("DELETE FROM lstr_site_settings WHERE setting_key = '" . OwnListingsWatch::NOTE_DISMISSED . "'");
        $this->switchOn();
        self::assertFalse($this->watch()->showNote(), 'switched on: no note');
    }

    // -----------------------------------------------------------------------
    // A check
    // -----------------------------------------------------------------------

    public function testACheckNotesWhatItFindsOnceAndHowItWasFound(): void
    {
        $this->switchOn();
        $moon = $this->listing('Moon');

        $run = $this->check()->run('automatic', true, 24, new Deadline(60.0, static fn(): float => 0.0));

        self::assertSame(UpdatesRun::DONE, $run->outcome);
        self::assertSame(['tfl 1', 'tafl 1', 'tfl 2', 'tafl 2'], $this->requests);
        self::assertSame([[$moon, 'tfl', 'at_risk', 'automatic', 'not_needed']], $this->pdo->query('SELECT fanlisting_id, network, kind, found_by, email_state FROM lstr_own_listing_alerts')->fetchAll(\PDO::FETCH_NUM));

        $this->now += 3 * 3600;
        $this->check()->checkNow();
        self::assertSame(1, $this->rows('lstr_own_listing_alerts'), 'noted once');
    }

    public function testTheCleanUpKeepsNoRowForAGoneListingOrAnOldMention(): void
    {
        $this->switchOn();
        $moon = $this->listing('Moon');
        $gone = $this->listing('Sun');
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>');
        $this->watch()->record('automatic', $this->now);
        $this->pdo->quiet("INSERT INTO lstr_own_listing_not_mine (fanlisting_id, network, context_key, context_label, created_at) VALUES ({$gone}, 'tfl', 'k', 'Movies', 1)");
        self::assertSame(2, $this->rows('lstr_own_listing_alerts'));

        $this->pdo->quiet("DELETE FROM owned WHERE listingid = {$gone}");
        $this->watch()->record('automatic', $this->now);
        self::assertSame([[$moon]], $this->pdo->query('SELECT fanlisting_id FROM lstr_own_listing_alerts')->fetchAll(\PDO::FETCH_NUM));
        self::assertSame(0, $this->rows('lstr_own_listing_not_mine'));

        $this->pdo->quiet('UPDATE lstr_network_update_posts SET published_at = ' . ($this->now - (NetworkUpdatesRepo::RETENTION_DAYS + 1) * self::DAY));
        $this->watch()->record('automatic', $this->now);
        self::assertSame(0, $this->rows('lstr_own_listing_alerts'), 'so the feeds can let the old mention go');
    }

    public function testWhenTheListingsCantBeReadTheCleanUpDeletesNothing(): void
    {
        $this->switchOn();
        $moon = $this->listing('Moon');
        $home = $this->listing('Home');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>');
        $this->store('<p><strong>Overdue</strong><br />Home</p>', categories: ['Songs']);
        $this->store('<p><strong>Overdue</strong><br />Home</p>', categories: ['Movies'], at: $this->now - 2 * self::DAY);
        $w = $this->watch()->warnings();
        $this->watch()->dealtWith($moon, 'tfl', $w[0]->listingId === $moon ? $w[0]->mentionId : $this->moonMention($w, $moon));
        $this->watch()->notMine($home, 'tfl', $this->homeMovies($w, $home));
        $before = [$this->rows('lstr_own_listing_alerts'), $this->rows('lstr_own_listing_not_mine')];
        $shown  = count($this->watch()->warnings());

        // Reading every listing fails once: the check stops rather than take that for "none".
        $this->pdo->failOn    = '/^SELECT listingid FROM owned ORDER BY listingid$/';
        $this->pdo->failTimes = 1;
        try {
            $this->watch()->record('automatic', $this->now);
            self::fail('a failed read of the listings is thrown');
        } catch (\PDOException) {
        }

        self::assertSame($before, [$this->rows('lstr_own_listing_alerts'), $this->rows('lstr_own_listing_not_mine')], 'Dealt with it and Not mine kept');
        self::assertSame($shown, count($this->watch()->warnings()));
    }

    public function testLinksThroughReadingStoringAndMatching(): void
    {
        $this->switchOn();
        $home = $this->listing('Home', url: 'https://example.com/home/');
        $this->store('<p><strong>Overdue</strong><br />Home</p>', at: $this->now - 3 * self::DAY);

        $this->store('<p><strong>Removed from troubles</strong><br /><a href="/another-home/">Home</a></p>', at: $this->now - 2 * self::DAY);
        self::assertSame([$home], $this->warnedListings(), 'a clearance with a relative link is someone else\'s');

        $this->store('<p><strong>Removed from troubles</strong><br /><a href="https://elsewhere.net/home/">Home</a></p>', at: $this->now - self::DAY);
        self::assertSame([$home], $this->warnedListings(), 'so is one linking another address');

        $this->store('<p><strong>Removed from troubles</strong><br /><a href="https://www.example.com/home/index.php">Home!</a></p>');
        self::assertSame([], $this->warnedListings(), "one linking the listing's own address ends it, whatever it prints");

        $this->store('<p><strong>Overdue</strong><br /><a href="https://example.com/home">The Home FL</a></p>', at: $this->now + 60);
        $w = $this->watch()->warnings();
        self::assertSame([[$home, true]], array_map(static fn(OwnWarning $w): array => [$w->listingId, $w->certain], $w), 'and a linked warning is certain');
    }

    public function testPostsReadBeforeMigration122GetTheirSpellingsAfterIt(): void
    {
        $this->switchOn();
        $sharp = $this->listing('C#');
        $this->withoutSpellingsColumn();
        $post = $this->post('<p><strong>Overdue</strong><br />C++<br />C#</p>');
        (new NetworkUpdatesRepo($this->db))->storePost($post, UpdatePostReader::read($post), $this->now);
        $this->updates->saveState('tfl', ['ok_at' => $this->now, 'read_version' => UpdatePostReader::VERSION, 'validators_version' => UpdatePostReader::VERSION, 'etag' => '"x"']);

        // Migration 122 asks first; until the column is there, nothing is done and it stays asked.
        $this->askToReadAgain('1 first');
        self::assertFalse((new NetworkUpdatesRepo($this->db))->readAgainIfAsked());
        self::assertSame('1 first', $this->setting(NetworkUpdatesRepo::READ_AGAIN));

        $this->pdo->quiet('ALTER TABLE lstr_network_update_mentions ADD COLUMN subject_spellings TEXT NULL');
        self::assertTrue((new NetworkUpdatesRepo($this->db))->readAgainIfAsked());
        self::assertSame('', $this->setting(NetworkUpdatesRepo::READ_AGAIN), 'done, so cleared');
        self::assertFalse((new NetworkUpdatesRepo($this->db))->readAgainIfAsked(), 'and done once');

        self::assertSame(['ok_at' => $this->now, 'read_version' => 0, 'validators_version' => 0, 'etag' => '"x"'], $this->updates->readState('tfl'), 'the next reading asks again, as for a new reader');
        $again = (new NetworkUpdatesRepo($this->db))->storePost($post, UpdatePostReader::read($post), $this->now + 60);
        self::assertSame('changed', $again->outcome);
        self::assertSame([$sharp], $this->warnedListings());
    }

    public function testACheckAlreadyReadingWhenTheMigrationRunsCantUndoTheAsk(): void
    {
        $this->switchOn();
        $sharp = $this->listing('C#');
        $this->withoutSpellingsColumn();
        $this->feedPost = '<p><strong>Overdue</strong><br />C++<br />C#</p>';
        // Migration 122 runs while the check is asking for TFL's page 2: page 1 is already
        // stored without spellings, by a repository that knows the column isn't there.
        $this->duringPageTwo = function (): void {
            $this->askToReadAgain('1 during');
            $this->pdo->quiet('ALTER TABLE lstr_network_update_mentions ADD COLUMN subject_spellings TEXT NULL');
            $this->duringPageTwo = null;
        };

        $this->check()->run('automatic', true, 24, new Deadline(60.0, static fn(): float => 0.0));
        self::assertNull($this->spellingsOf($this->mentionIds()[0]), 'that check stored it without spellings');
        self::assertSame(UpdatePostReader::VERSION, $this->updates->readState('tfl')['read_version'] ?? null, 'and saved the new reader version');
        self::assertSame('1 during', $this->setting(NetworkUpdatesRepo::READ_AGAIN), 'but the ask is still there');

        $this->now += 3600;
        $this->check()->run('automatic', true, 24, new Deadline(60.0, static fn(): float => 0.0));
        self::assertSame('["C#"]', $this->spellingsOf($this->mentionIds()[0]), 'the next check read it again');
        self::assertSame('', $this->setting(NetworkUpdatesRepo::READ_AGAIN));
        self::assertSame([$sharp], $this->warnedListings());
    }

    public function testAFailedReadAgainStaysAsked(): void
    {
        $this->askToReadAgain('1 asked');
        $this->pdo->failOn    = '/^UPDATE lstr_network_update_posts SET read_hash/';
        $this->pdo->failTimes = 1;

        try {
            (new NetworkUpdatesRepo($this->db))->readAgainIfAsked();
            self::fail('thrown');
        } catch (\PDOException) {
        }
        self::assertSame('1 asked', $this->setting(NetworkUpdatesRepo::READ_AGAIN));
        self::assertTrue((new NetworkUpdatesRepo($this->db))->readAgainIfAsked(), 'the next check does it');
    }

    public function testANewerAskDuringTheReadAgainWaitsForTheNextCheck(): void
    {
        $this->askToReadAgain('1 first');
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE lstr_network_update_posts SET read_hash')) {
                $this->pdo->beforeStatement = null;
                $this->askToReadAgain('2 second');
            }
        };

        self::assertTrue((new NetworkUpdatesRepo($this->db))->readAgainIfAsked());
        self::assertSame('2 second', $this->setting(NetworkUpdatesRepo::READ_AGAIN));
    }

    public function testTheRareApostrophesStillFindTheListing(): void
    {
        $this->switchOn();
        $howl = $this->listing("Howl's Moving Castle");
        $rock = $this->listing("Rock 'n' Roll");

        $this->store("<p><strong>Overdue</strong><br />Howl&#8218;s Moving Castle</p>", at: $this->now - 2 * self::DAY);
        self::assertSame([$howl], $this->warnedListings(), 'U+201A');

        $this->pdo->quiet('DELETE FROM lstr_network_update_mentions');
        $this->store("<p><strong>Overdue</strong><br />Howl\u{201B}s Moving Castle<br />Rock \u{201A}n' Roll</p>");
        self::assertSame([$howl, $rock], $this->warnedListings(), 'U+201B, and two apostrophes mixed');

        $long = "I'm Glad You're Here, We're Singing: Don't Say You Can't, Won't, Shouldn't";
        $many = $this->listing($long);
        $this->store('<p><strong>Overdue</strong><br />I&#8218;m Glad You\'re Here, We\'re Singing: Don\'t Say You Can\'t, Won\'t, Shouldn\'t</p>');
        self::assertSame([$howl, $rock, $many], $this->warnedListings(), 'seven apostrophes, the first one U+201A');
        self::assertNull(OwnListingsRepo::squashedName("Rock'n'Roll"), 'six or fewer: every mix is hashed');
        self::assertSame('imgladyourehere', OwnListingsRepo::squashedName("I'm Glad You're Here'''''"));

        self::assertCount(2, OwnListingsRepo::subjectHashes("Howl's Moving Castle"), '"howls ..." and "howl s ..."');
        self::assertCount(4, OwnListingsRepo::subjectHashes("Rock'n'Roll"), 'each apostrophe either way');
        self::assertCount(1, OwnListingsRepo::subjectHashes("Rock 'n' Roll"), 'beside a space, both ways read alike');
        self::assertCount(1, OwnListingsRepo::subjectHashes('Moon'));
    }

    public function testDeletingAListingDeletesItsRows(): void
    {
        $this->switchOn();
        $moon = $this->listing('Moon');
        $sun  = $this->listing('Sun');
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>');
        $this->watch()->record('automatic', $this->now);
        $this->pdo->quiet("INSERT INTO lstr_own_listing_not_mine (fanlisting_id, network, context_key, context_label, created_at) VALUES ({$moon}, 'tfl', 'k', 'Movies', 1)");

        $this->pdo->quiet("INSERT INTO lstr_own_listing_not_mine (fanlisting_id, network, context_key, context_label, created_at) VALUES ({$sun}, 'tfl', 'k', 'Songs', 1)");

        (new OwnListingsRepo($this->db))->deleteForListing($moon);

        self::assertSame([[$sun]], $this->pdo->query('SELECT fanlisting_id FROM lstr_own_listing_alerts')->fetchAll(\PDO::FETCH_NUM));
        self::assertSame([[$sun]], $this->pdo->query('SELECT fanlisting_id FROM lstr_own_listing_not_mine')->fetchAll(\PDO::FETCH_NUM), "Sun's Not mine kept");
    }

    // -----------------------------------------------------------------------
    // Wired into the install
    // -----------------------------------------------------------------------

    public function testWithoutTheWishlistTheFeedJobIsThereWhileTheWarningsAreOn(): void
    {
        $app = $this->app();
        foreach (['overdue_notify_enabled', 'pending_digest_enabled', 'update_email_notify'] as $key) {
            $this->pdo->quiet("REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES ('{$key}', '0')");
        }

        $app->scheduledChecks()->writeNextDue();
        self::assertSame('0', explode(' ', $this->setting('scheduled_checks_next_due') ?? '')[0], 'off: nothing due');

        $this->switchOn();
        $app->scheduledChecks()->writeNextDue();
        self::assertSame((string) (12 * 3600), explode(' ', $this->setting('scheduled_checks_next_due') ?? '')[0], '12 hours after the last attempt (never)');
    }

    public function testTheNotificationsSaveSavesTheSwitch(): void
    {
        $app = $this->app();
        $this->pdo->quiet('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)');
        $controller = new \Luster\Controllers\Admin\SettingsController($app);

        $controller->saveNotifications(new \Luster\Core\Request([], [OwnListingsWatch::ENABLED => '1'], ['REQUEST_METHOD' => 'POST']), []);
        self::assertSame('1', $this->setting(OwnListingsWatch::ENABLED));

        $controller->saveNotifications(new \Luster\Core\Request([], [OwnListingsWatch::ENABLED => '0'], ['REQUEST_METHOD' => 'POST']), []);
        self::assertSame('0', $this->setting(OwnListingsWatch::ENABLED));

        $controller->saveNotifications(new \Luster\Core\Request([], [OwnListingsWatch::ENABLED => 'yes'], ['REQUEST_METHOD' => 'POST']), []);
        self::assertSame('0', $this->setting(OwnListingsWatch::ENABLED), 'only "1" is on');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** The real Application on this test's database, with no add-ons installed. */
    private function app(): \Luster\Core\Application
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_ownlistings_app_');
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test', 'db_name' => 'luster_test'], true) . ';');
        $app = new \Luster\Core\Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $this->pdo);

        return $app;
    }

    private function setting(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private const LISTINGS_DDL = <<<'SQL'
        CREATE TABLE owned (
            listingid   INTEGER PRIMARY KEY AUTOINCREMENT,
            title       TEXT    NOT NULL DEFAULT '',
            url         TEXT    NOT NULL DEFAULT '',
            email       TEXT    NOT NULL DEFAULT '',
            subject     TEXT    NOT NULL DEFAULT '',
            status      INTEGER NOT NULL DEFAULT 2,
            imagefile   TEXT    NULL,
            opened      TEXT    NULL,
            dbtable     TEXT    NOT NULL DEFAULT '',
            additional  TEXT    NOT NULL DEFAULT '',
            catid       TEXT    NOT NULL DEFAULT '',
            category_id INTEGER NULL
        );
        CREATE TABLE lstr_listing_lifecycle (
            fanlisting_id    INTEGER NOT NULL PRIMARY KEY,
            lifecycle_status TEXT    NOT NULL,
            archived_at      TEXT    NULL,
            legacy_upcoming  INTEGER NOT NULL DEFAULT 0,
            legacy_trouble   INTEGER NOT NULL DEFAULT 0,
            adopted_to_name  TEXT    NULL,
            adopted_to_url   TEXT    NULL,
            archive_note     TEXT    NULL
        );
        CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
            source TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL
        );
        CREATE TABLE lstr_listing_categories (fanlisting_id INTEGER NOT NULL, category_id INTEGER NOT NULL);
        CREATE TABLE lstr_fanlisting_settings (
            fanlisting_id INTEGER PRIMARY KEY, image TEXT NULL, last_updated TEXT NULL, approved_by TEXT NULL,
            approval_url TEXT NULL, description TEXT NULL, listing_type TEXT NULL
        )
        SQL;

    private function watch(): OwnListingsWatch
    {
        return new OwnListingsWatch($this->db, $this->config, fn(): int => $this->now);
    }

    /** The core check, with only this feature, the networks faked: TFL's page 1 says Moon is overdue. */
    private function check(): UpdatesCheck
    {
        $fetch = new GuardedFetch(UpdateFeeds::USER_AGENT, function (array $request): array {
            $network          = str_contains($request['url'], 'animefanlistings') ? 'tafl' : 'tfl';
            $page             = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;
            $this->requests[] = $network . ' ' . $page;
            if ($page === 2 && $network === 'tfl' && $this->duringPageTwo !== null) {
                ($this->duringPageTwo)();
            }
            if ($page > 1) {
                return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
            }
            $items = $network === 'tfl'
                ? '<item><title>Movies: Overdue</title><link>https://thefanlistings.org/updates/2026/11/5000/</link>'
                    . '<pubDate>' . gmdate('D, d M Y H:i:s', $this->now - 3600) . ' +0000</pubDate>'
                    . '<category><![CDATA[Movies]]></category>'
                    . '<guid isPermaLink="false">https://thefanlistings.org/updates/?p=5000</guid>'
                    . '<content:encoded><![CDATA[' . $this->feedPost . ']]></content:encoded></item>'
                : '';

            return ['status' => 200, 'body' => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
                . '<channel><title>Updates</title>' . $items . '</channel></rss>', 'headers' => ['HTTP/1.1 200 OK']];
        });
        $updates = new NetworkUpdatesRepo($this->db);

        return new UpdatesCheck($this->db, new FeedRunLock($this->db, ''), new UpdateFeeds($updates, $fetch), $updates, [$this->watch()], fn(): int => $this->now, static fn(): float => 0.0);
    }

    private function switchOn(): void
    {
        $this->pdo->quiet("REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES ('" . OwnListingsWatch::ENABLED . "', '1')");
    }

    /** The mentions table as before Migration 122: no subject_spellings. */
    private function withoutSpellingsColumn(): void
    {
        $this->pdo->quiet('DROP TABLE lstr_network_update_mentions');
        $ddl = str_replace('subject_spellings TEXT NULL,', '', NetworkUpdatesTables::DDL);
        foreach (array_filter(array_map('trim', explode(';', $ddl))) as $sql) {
            if (str_contains($sql, 'lstr_network_update_mentions')) {
                $this->pdo->quiet($sql);
            }
        }
    }

    /** What Migration 122 does first. */
    private function askToReadAgain(string $value): void
    {
        $this->pdo->quiet("REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES ('" . NetworkUpdatesRepo::READ_AGAIN . "', '{$value}')");
    }

    /** @param list<OwnWarning> $warnings */
    private function moonMention(array $warnings, int $moon): int
    {
        foreach ($warnings as $w) {
            if ($w->listingId === $moon) {
                return $w->mentionId;
            }
        }
        self::fail('no warning for Moon');
    }

    /** @param list<OwnWarning> $warnings */
    private function homeMovies(array $warnings, int $home): int
    {
        foreach ($warnings as $w) {
            if ($w->listingId === $home && $w->contextLabel === 'Movies') {
                return $w->mentionId;
            }
        }
        self::fail('no Movies warning for Home');
    }

    private function listing(string $subject, string $network = 'tfl', int $status = 2, ?string $title = null, ?string $opened = null, ?string $url = null): int
    {
        $this->db->prepare('INSERT INTO owned (title, subject, url, status, opened) VALUES (?, ?, ?, ?, ?)')
            ->execute([$title ?? $subject . ' FL', $subject, $url ?? 'https://example.com/' . strtolower(preg_replace('/\W+/', '', $subject) ?: 'x') . '/', $status, $opened]);
        $id = (int) $this->pdo->lastInsertId();
        $this->db->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, approved_by) VALUES (?, ?)')->execute([$id, $network]);

        return $id;
    }

    /** @param list<string> $categories */
    private function post(string $html, ?int $postId = null, ?int $at = null, array $categories = ['Movies']): UpdatePost
    {
        $postId ??= $this->nextPost++;

        return new UpdatePost('tfl', $postId, 'Update ' . $postId, 'https://thefanlistings.org/updates/?p=' . $postId, $at ?? $this->now - self::DAY, $categories, $html);
    }

    /**
     * Reads and stores a post (or a new version of one already stored).
     *
     * @param list<string> $categories
     */
    private function store(string $html, ?UpdatePost $replacing = null, ?int $at = null, array $categories = ['Movies']): UpdatePost
    {
        $post = $replacing !== null
            ? new UpdatePost('tfl', $replacing->postId, $replacing->title, $replacing->url, $replacing->publishedAt, $replacing->categories, $html)
            : $this->post($html, at: $at, categories: $categories);
        $this->updates->storePost($post, UpdatePostReader::read($post), $this->now);

        return $post;
    }

    /** @return list<int> */
    private function warnedListings(): array
    {
        $ids = array_map(static fn(OwnWarning $w): int => $w->listingId, $this->watch()->warnings());
        sort($ids);

        return $ids;
    }

    /** @return list<int> */
    private function mentionIds(): array
    {
        return array_map('intval', $this->pdo->query('SELECT id FROM lstr_network_update_mentions WHERE withdrawn_at IS NULL ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function spellingsOf(int $id): ?string
    {
        $value = $this->pdo->query('SELECT subject_spellings FROM lstr_network_update_mentions WHERE id = ' . $id)->fetchColumn();

        return $value === null || $value === false ? null : (string) $value;
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
}
