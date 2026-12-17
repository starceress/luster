<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Support\CountryCleanup;
use Luster\Support\CountryCleanupFiles;
use Luster\Support\CountryCleanupRefused;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Clean Up Countries (docs/PLAN_country-cleanup-2026-12-16.md) through the real
 * repositories on SQLite. Its pages are in CountryCleanupPagesTest, and what only MySQL
 * does (its collations, MyISAM, character sets, a second connection) in
 * RealDatabase\CountryCleanupCheck.
 */
final class CountryCleanupTest extends TestCase
{
    private string $root;
    private Application $app;
    private TracingPdo $pdo;
    private int $now = 1_800_000_000;

    /** @var (\Closure(string): void)|null */
    private ?\Closure $onStep = null;

    /** @var (\Closure(string): void)|null */
    private ?\Closure $beforeLock = null;

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            foreach (glob($this->root . '/{,cache/}*', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->root . '/cache');
            rmdir($this->root);
        }
    }

    // ------------------------------------------------------------------
    // The spellings
    // ------------------------------------------------------------------

    public function testEverySpellingIsItsOwnLineWithItsCounts(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $this->member('fl_moon', 'b@x.test', 'UK', 1);
        $this->member('fl_moon', 'c@x.test', 'uk', 2);
        $this->member('fl_moon', 'd@x.test', 'UK ');
        $this->member('fl_moon', 'e@x.test', 'Mexico');
        $this->member('fl_moon', 'f@x.test', '');
        $this->member('fl_moon', 'g@x.test', '   ');
        $this->member('fl_moon', 'h@x.test', '123');
        $this->member('fl_sun', 'a@x.test', 'UK');
        $this->member('fl_sun', 'i@x.test', 'México');
        $this->request(1, ['country' => 'UK', 'name' => 'A']);
        $this->request(2, ['country' => ' U.K. ']);
        $this->request(2, ['name' => 'No country']);

        $found = $this->cleanup()->spellings([1, 2]);

        self::assertSame([], $found['problems']);
        self::assertSame([
            '123'    => [1, 0, 0, 0, 1, false],
            'Mexico' => [1, 0, 0, 0, 1, true],
            'México' => [1, 0, 0, 0, 1, false],
            'U.K.'   => [0, 0, 0, 1, 1, false],
            'UK'     => [2, 1, 0, 1, 2, false],
            'uk'     => [0, 0, 1, 0, 1, false],
            'UK '    => [1, 0, 0, 0, 1, false],
        ], array_combine(
            array_column($found['spellings'], 'country'),
            array_map(static fn (array $s): array => [$s['approved'], $s['pending'], $s['rejected'], $s['requests'], $s['listings'], $s['on_list']], $found['spellings']),
        ));
        self::assertSame(['México', 'U.K.', 'UK'], array_column($this->cleanup()->spellings([2])['spellings'], 'country'), 'only the chosen listings');
    }

    public function testATableThatCantBeReadIsNamedAndTheRestAreListed(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $this->member('fl_sun', 'b@x.test', 'U.K.');
        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->failOn = '/FROM fl_sun/';

        $found = $this->cleanup()->spellings([1, 2]);

        self::assertSame(["Couldn't read the members of The Sun."], $found['problems']);
        self::assertSame(['UK'], array_column($found['spellings'], 'country'));
        $preview = $this->cleanup()->preview([1, 2], ['UK'], 'United Kingdom');
        self::assertSame(["Luster couldn't read its members."], array_values(array_filter(array_column($preview['tables'], 'skipped'))));
        self::assertSame(1, $preview['members']);
    }

    // ------------------------------------------------------------------
    // Apply
    // ------------------------------------------------------------------

    public function testOnlyTheChosenSpellingsInTheChosenListingsChange(): void
    {
        $this->owned();
        foreach ([['a', 'UK', 0], ['b', 'UK', 1], ['c', 'U.K.', 2], ['d', 'uk', 0], ['e', 'UK ', 0], ['f', 'Canada', 0]] as [$who, $country, $status]) {
            $this->member('fl_moon', "{$who}@x.test", $country, $status);
            $this->member('fl_sun', "{$who}@x.test", $country, $status);
        }

        $preview = $this->cleanup()->preview([1], ['UK', 'U.K.'], 'United Kingdom');
        self::assertSame([3, 0], [$preview['members'], $preview['requests']]);
        self::assertSame([['name' => 'The Moon', 'members' => 3, 'requests' => 0, 'skipped' => '']], $preview['tables']);
        self::assertSame($this->countries('fl_sun'), $this->countries('fl_moon'), 'a preview changes nothing');

        $result = $this->cleanup()->apply($preview);

        self::assertFalse($result['changed']);
        self::assertSame([['name' => 'The Moon', 'listed' => 3, 'done' => 3, 'failed' => false, 'unsure' => false]], $result['tables']);
        self::assertSame(['a' => 'United Kingdom', 'b' => 'United Kingdom', 'c' => 'United Kingdom', 'd' => 'uk', 'e' => 'UK ', 'f' => 'Canada'], $this->countries('fl_moon'), 'every status, byte for byte');
        self::assertSame(['a' => 'UK', 'b' => 'UK', 'c' => 'U.K.', 'd' => 'uk', 'e' => 'UK ', 'f' => 'Canada'], $this->countries('fl_sun'), 'the other listing is left alone');
        self::assertSame([], $this->files(), 'nothing about members is kept');
        $this->refused('out of date', fn () => $this->cleanup()->apply($preview), true);
    }

    public function testTheEnthLayoutToo(): void
    {
        $this->enth();
        $this->pdo->quiet("INSERT INTO enth_moon_members (email, name, country, approved) VALUES ('a@x.test', 'A', 'UK', 1), ('b@x.test', 'B', 'UK', 0)");

        $found = $this->cleanup()->spellings([1])['spellings'];
        self::assertSame([1, 1, 0], [$found[0]['approved'], $found[0]['pending'], $found[0]['rejected']]);
        $result = $this->cleanup()->apply($this->cleanup()->preview([1], ['UK'], 'United Kingdom'));

        self::assertSame(2, $result['tables'][0]['done']);
        self::assertSame('2', (string) $this->pdo->query("SELECT COUNT(*) FROM enth_moon_members WHERE country = 'United Kingdom'")->fetchColumn());
    }

    public function testTheTargetAmongTheSpellingsIsLeftOutOfEverything(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $this->member('fl_moon', 'b@x.test', 'United Kingdom');

        $preview = $this->cleanup()->preview([1], ['United Kingdom', 'UK'], 'United Kingdom');

        self::assertSame(['UK'], $preview['sources']);
        self::assertSame(1, $preview['members']);
        self::assertSame(['a@x.test'], array_column($this->listed($preview), 4));
        $this->refused('already have "United Kingdom"', fn () => $this->cleanup()->preview([1], ['United Kingdom'], 'United Kingdom'));
    }

    // ------------------------------------------------------------------
    // Refusals
    // ------------------------------------------------------------------

    public function testBadChoicesAreRefusedAndLeaveNothingBehind(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $this->member('fl_sun', 'b@x.test', 'U.K.');
        $cleanup = $this->cleanup();

        $this->refused('Choose at least one listing', fn () => $cleanup->preview([], ['UK'], 'United Kingdom'));
        $this->refused('Choose at least one spelling', fn () => $cleanup->preview([1], [], 'United Kingdom'));
        $this->refused('Choose the country', fn () => $cleanup->preview([1], ['UK'], 'Atlantis'));
        $this->refused('Choose the country', fn () => $cleanup->preview([1], ['UK'], ''));
        $this->refused('"U.K." isn\'t saved', fn () => $cleanup->preview([1], ['UK', 'U.K.'], 'United Kingdom'));
        $this->refused('"uk" isn\'t saved', fn () => $cleanup->preview([1], ['uk'], 'United Kingdom'));
        $this->refused('was deleted or has no members', fn () => $cleanup->preview([1, 999], ['UK'], 'United Kingdom'), true);
        $this->refused('was deleted or has no members', fn () => $cleanup->preview([1, 4], ['UK'], 'United Kingdom'), true);

        self::assertSame([], $this->files());
        self::assertSame(['a' => 'UK'], $this->countries('fl_moon'));
    }

    public function testAColumnTooShortForTheCountryIsSkippedAndNamed(): void
    {
        $this->owned();
        $this->pdo->quiet("CREATE TABLE fl_thin (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country VARCHAR(10) NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)");
        $this->pdo->quiet("INSERT INTO owned (listingid, subject, title, dbtable) VALUES (5, 'The Thin', 'T', 'fl_thin')");
        $this->member('fl_moon', 'a@x.test', 'UK');
        $this->member('fl_thin', 'b@x.test', 'UK');
        $thin = $this->request(5, ['country' => 'UK']);

        $preview = $this->cleanup()->preview([1, 5], ['UK'], 'United Kingdom');

        self::assertSame(['', 'Its country column is too short for "United Kingdom".'], array_column($preview['tables'], 'skipped'));
        self::assertSame([1, 0], [$preview['members'], $preview['requests']]);
        $this->cleanup()->apply($preview);
        self::assertSame(['b' => 'UK'], $this->countries('fl_thin'));
        self::assertSame('UK', $this->changes($thin)['country'], 'its waiting request stays too');
        $this->refused('The Thin: Its country column', fn () => $this->cleanup()->preview([5], ['UK'], 'United Kingdom'));
        self::assertSame(1, $this->cleanup()->preview([5], ['UK'], 'Canada')['members'], 'a country that fits is fine');
    }

    public function testAMemberTableSharedByTwoListings(): void
    {
        $this->owned();
        $this->pdo->quiet("INSERT INTO owned (listingid, subject, title, dbtable) VALUES (6, 'Moon Too', 'T', 'FL_Moon')");
        $this->member('fl_moon', 'a@x.test', 'UK');
        $this->member('fl_sun', 'b@x.test', 'UK');
        $one = $this->request(1, ['country' => 'UK']);
        $six = $this->request(6, ['country' => 'UK']);

        $preview = $this->cleanup()->preview([1, 2], ['UK'], 'United Kingdom');
        self::assertSame([1, 0], [$preview['members'], $preview['requests']]);
        self::assertSame("Its members are shared with Moon Too, which you didn't choose. Choose both to change them.", $preview['tables'][1]['skipped'] ?: $preview['tables'][0]['skipped']);

        $preview = $this->cleanup()->preview([1, 2, 6], ['UK'], 'United Kingdom');
        self::assertSame([2, 2], [$preview['members'], $preview['requests']], 'counted once');
        self::assertContains('Moon Too and The Moon', array_column($preview['tables'], 'name'));
        $result = $this->cleanup()->apply($preview);
        self::assertSame([1, 1], array_column($result['tables'], 'done'), 'changed once');
        self::assertSame(['United Kingdom', 'United Kingdom'], [$this->changes($one)['country'], $this->changes($six)['country']]);
    }

    public function testAMemberTableWithNoCountryColumnIsFine(): void
    {
        $this->owned();
        $this->pdo->quiet("CREATE TABLE fl_bare (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)");
        $this->pdo->quiet("INSERT INTO owned (listingid, subject, title, dbtable) VALUES (5, 'The Bare', 'T', 'fl_bare')");
        $this->member('fl_moon', 'a@x.test', 'UK');

        self::assertSame([], $this->cleanup()->spellings([1, 5])['problems']);
        $result = $this->cleanup()->apply($this->cleanup()->preview([1, 5], ['UK'], 'United Kingdom'));
        self::assertSame([['name' => 'The Moon', 'listed' => 1, 'done' => 1, 'failed' => false, 'unsure' => false]], $result['tables']);
    }

    // ------------------------------------------------------------------
    // Waiting update requests (S2)
    // ------------------------------------------------------------------

    public function testWaitingRequestsChangeAndKeepEverythingElse(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $plain  = $this->request(1, ['name' => 'Ann "É" / Co', 'country' => 'UK', 'field_song' => '1.0', 'showurl' => 1], 'a@x.test', 'address_moved');
        $spaced = $this->request(1, ['Country' => ' UK ']);
        $other  = $this->request(1, ['country' => 'Canada']);
        $broken = $this->raw(1, '{"country":"UK"');
        $long   = $this->raw(1, '{"country":"UK","bio":"' . str_repeat('x', 65535 - 26) . '"}');
        $sun    = $this->request(2, ['country' => 'UK']);

        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        self::assertSame([1, 2, 1, 1], [$preview['members'], $preview['requests'], $preview['unreadable_requests'], $preview['long_requests']]);
        $result = $this->cleanup()->apply($preview);

        self::assertSame(['listed' => 2, 'done' => 2, 'failed' => 0], $result['requests']);
        self::assertSame('{"name":"Ann \"É\" / Co","country":"United Kingdom","field_song":"1.0","showurl":1}', $this->stored($plain));
        self::assertSame('address_moved', $this->pdo->query("SELECT review_state FROM lstr_pending_updates WHERE id = {$plain}")->fetchColumn());
        self::assertSame(['Country' => 'United Kingdom'], $this->changes($spaced), 'approving " UK " would save "UK"');
        self::assertSame('Canada', $this->changes($other)['country']);
        self::assertSame('{"country":"UK"', $this->stored($broken));
        self::assertSame(65535 - 1, strlen($this->stored($long)), 'one with no room for the longer name stays whole');
        self::assertSame('UK', $this->changes($sun)['country'], 'a listing that was not chosen');
    }

    public function testASpellingOnlyARequestHasCanBeChosen(): void
    {
        $this->owned();
        $id = $this->request(1, ['country' => 'England']);

        $preview = $this->cleanup()->preview([1], ['England'], 'United Kingdom');

        self::assertSame([0, 1], [$preview['members'], $preview['requests']]);
        $this->cleanup()->apply($preview);
        self::assertSame('United Kingdom', $this->changes($id)['country']);
    }

    // ------------------------------------------------------------------
    // The list
    // ------------------------------------------------------------------

    public function testTheListIsExactlyWhatChangesAndSafeToOpen(): void
    {
        $this->owned();
        $odd = "U\"K,\r\nétat ";
        $this->member('fl_moon', 'a@x.test', $odd, 0, '=HYPERLINK("http://x")');
        $this->member('fl_moon', 'b@x.test', '-UK', 1, "'Quoted");
        $this->member('fl_moon', 'c@x.test', 'Canada');
        $id = $this->request(1, ['country' => '-UK'], 'b@x.test');

        $preview = $this->cleanup()->preview([1], [$odd, '-UK'], 'United Kingdom');
        $text    = (string) file_get_contents($this->root . '/cache/country_cleanup_' . $preview['handle'] . '.csv');

        self::assertStringStartsWith("\u{FEFF}\"Type\",\"Listing\"", $text);
        self::assertStringContainsString('"\'=HYPERLINK(""http://x"")"', $text, 'never a formula');
        self::assertSame([
            ['Member', 'The Moon', 'fl_moon', "'=HYPERLINK(\"http://x\")", 'a@x.test', 'Approved', $odd, 'United Kingdom', '', ''],
            ['Member', 'The Moon', 'fl_moon', "''Quoted", 'b@x.test', 'Pending', "'-UK", 'United Kingdom', '', ''],
            ['Update request', 'The Moon', '', '', 'b@x.test', 'Waiting', "'-UK", 'United Kingdom', (string) $id, hash('sha256', $this->stored($id))],
        ], $this->listed($preview));

        $result = $this->cleanup()->apply($preview);
        self::assertSame([2, 1], [$result['tables'][0]['done'], $result['requests']['done']], 'every odd value comes back byte for byte');
        self::assertSame(['a' => 'United Kingdom', 'b' => 'United Kingdom', 'c' => 'Canada'], $this->countries('fl_moon'));
    }

    public function testATamperedOrExpiredListIsRefused(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');

        $this->now += 3600;
        CountryCleanupFiles::release($this->cleanup()->hold($preview, false));
        $this->now++;
        $this->refused('over an hour old', fn () => $this->cleanup()->hold($preview, false), true);
        $this->refused('over an hour old', fn () => $this->cleanup()->apply($preview), true);
        self::assertCount(2, $this->files(), 'refused with its files still there');

        $this->now -= 3601;
        file_put_contents($this->root . '/cache/country_cleanup_' . $preview['handle'] . '.csv', '"Member"', FILE_APPEND);
        $this->refused("isn't the one Luster saved", fn () => $this->cleanup()->hold($preview, false), true);
        $this->refused("isn't the one Luster saved", fn () => $this->cleanup()->apply($preview), true);
        self::assertSame(['a' => 'UK'], $this->countries('fl_moon'));
    }

    // ------------------------------------------------------------------
    // Anything changed (S4)
    // ------------------------------------------------------------------

    public function testAnyChangeSinceThePreviewChangesNothingAndGivesTheNewOne(): void
    {
        $changes = [
            'one joins'            => ["INSERT INTO fl_moon (email, name, country) VALUES ('new@x.test', 'New', 'UK')", 3, 1],
            'one leaves'           => ["DELETE FROM fl_moon WHERE email = 'a@x.test'", 1, 1],
            'one changes country'  => ["UPDATE fl_moon SET country = 'Canada' WHERE email = 'a@x.test'", 1, 1],
            'one is approved'      => ["UPDATE fl_moon SET pending = 0 WHERE email = 'b@x.test'", 2, 1],
            'a request is edited'  => ["UPDATE lstr_pending_updates SET changes = '{\"country\":\"UK\",\"name\":\"ann\"}'", 2, 1],
            'a request is gone'    => ['DELETE FROM lstr_pending_updates', 2, 0],
        ];
        foreach ($changes as $case => [$sql, $members, $requests]) {
            $this->owned();
            $this->member('fl_moon', 'a@x.test', 'UK');
            $this->member('fl_moon', 'b@x.test', 'UK', 1);
            $this->request(1, ['country' => 'UK', 'name' => 'Ann']);
            $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
            $this->pdo->quiet($sql);
            $before = $this->countries('fl_moon');

            $result = $this->cleanup()->apply($preview);

            self::assertTrue($result['changed'], $case);
            self::assertSame($before, $this->countries('fl_moon'), "{$case}: nothing changed");
            self::assertSame([$members, $requests], [$result['preview']['members'], $result['preview']['requests']], "{$case}: the new numbers");
            self::assertNotSame($preview['hash'], $result['preview']['hash'], $case);
            self::assertCount($members + $requests, $this->listed($result['preview']), "{$case}: the new list");
            self::assertCount(2, $this->files(), "{$case}: one list and its lock");
            self::assertFalse($this->cleanup()->apply($result['preview'])['changed'], "{$case}: the new one applies");
            self::assertNotContains('UK', $this->countries('fl_moon'), $case);
        }
    }

    public function testWhatChangedAndChangedBackStillApplies(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        $list    = $this->listed($preview);
        $this->pdo->quiet("UPDATE fl_moon SET country = 'Canada'");
        self::assertSame($list, $this->listed($preview), 'the download is the preview, whatever the database did');
        $this->pdo->quiet("UPDATE fl_moon SET country = 'UK'");

        self::assertFalse($this->cleanup()->apply($preview)['changed']);
    }

    public function testNobodyLeftToChangeEndsThePreview(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        $this->pdo->quiet('DELETE FROM fl_moon');

        $this->refused('Nothing to change', fn () => $this->cleanup()->apply($preview), true);
        self::assertSame([], $this->files());
    }

    public function testAChangeWhileItRunsTouchesOnlyWhatsOnTheList(): void
    {
        $this->owned();
        foreach (['a', 'b', 'c'] as $who) {
            $this->member('fl_moon', "{$who}@x.test", 'UK');
            $this->member('fl_sun', "{$who}@x.test", 'UK');
        }
        $edited = $this->request(1, ['country' => 'UK', 'name' => 'Ann']);
        $kept   = $this->request(1, ['country' => 'UK', 'name' => 'Bob']);
        $preview = $this->cleanup()->preview([1, 2], ['UK'], 'United Kingdom');

        $this->onStep = function (string $step) use ($edited): void {
            match ($step) {
                'checked'  => $this->pdo->quiet("INSERT INTO fl_moon (email, name, country) VALUES ('late@x.test', 'Late', 'UK')"),
                'fl_sun'   => $this->pdo->quiet("UPDATE fl_sun SET country = 'Canada' WHERE email = 'b@x.test'; DELETE FROM fl_sun WHERE email = 'c@x.test'"),
                'requests' => $this->pdo->quietWith('UPDATE lstr_pending_updates SET changes = ? WHERE id = ?', ['{"country":"UK","name":"ann"}', $edited]),
                default    => null,
            };
        };
        $result = $this->cleanup()->apply($preview);

        self::assertSame(['a' => 'United Kingdom', 'b' => 'United Kingdom', 'c' => 'United Kingdom', 'late' => 'UK'], $this->countries('fl_moon'), 'someone who joined after the check is not on the list');
        self::assertSame(['a' => 'United Kingdom', 'b' => 'Canada'], $this->countries('fl_sun'), 'someone who changed their own country keeps it');
        self::assertSame([[3, 3], [3, 1]], array_map(static fn (array $t): array => [$t['listed'], $t['done']], $result['tables']));
        self::assertSame(['listed' => 2, 'done' => 1, 'failed' => 0], $result['requests']);
        self::assertSame('{"country":"UK","name":"ann"}', $this->stored($edited), 'edited meanwhile, even only in capitals');
        self::assertSame('United Kingdom', $this->changes($kept)['country']);
    }

    // ------------------------------------------------------------------
    // Cut short, and run again
    // ------------------------------------------------------------------

    public function testATableThatFailsIsNamedAndRunningItAgainFinishes(): void
    {
        $this->owned();
        foreach (range(1, 7) as $i) {
            $this->member('fl_moon', "m{$i}@x.test", 'UK');
            $this->member('fl_sun', "s{$i}@x.test", $i < 4 ? 'UK' : 'U.K.');
        }
        $first  = $this->request(1, ['country' => 'U.K.']);
        $second = $this->request(1, ['country' => 'U.K.', 'name' => 'B']);
        ini_set('error_log', $this->root . '/errors.log');
        $preview = $this->cleanup()->preview([1, 2], ['UK', 'U.K.'], 'United Kingdom');

        $this->onStep = function (string $step): void {
            if ($step === 'fl_moon') {
                $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_moon WHEN OLD.email = 'm4@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");
            }
            if ($step === 'requests') {
                $this->pdo->quiet("CREATE TRIGGER stop_one BEFORE UPDATE ON lstr_pending_updates WHEN OLD.id = 1 BEGIN SELECT RAISE(ABORT, 'locked'); END");
            }
        };
        $result = $this->cleanup()->apply($preview);

        self::assertSame([['name' => 'The Moon', 'listed' => 7, 'done' => 0, 'failed' => true, 'unsure' => false], ['name' => 'The Sun', 'listed' => 7, 'done' => 7, 'failed' => false, 'unsure' => false]], $result['tables']);
        self::assertSame(array_fill(0, 7, 'UK'), array_values($this->countries('fl_moon')), 'rolled back');
        self::assertSame(['listed' => 2, 'done' => 1, 'failed' => 1], $result['requests'], 'one failing never stops the next');
        self::assertSame(['U.K.', 'United Kingdom'], [$this->changes($first)['country'], $this->changes($second)['country']]);
        self::assertStringContainsString('stopped in The Moon', (string) file_get_contents($this->root . '/errors.log'));

        $this->onStep = null;
        $this->pdo->quiet('DROP TRIGGER stop; DROP TRIGGER stop_one');
        $again = $this->cleanup()->preview([1, 2], ['UK', 'U.K.'], 'United Kingdom');
        self::assertSame([7, 1], [$again['members'], $again['requests']], 'only what is left');
        $this->cleanup()->apply($again);
        self::assertSame(['United Kingdom'], array_values(array_unique(array_merge(array_values($this->countries('fl_moon')), array_values($this->countries('fl_sun'))))));
        self::assertSame('United Kingdom', $this->changes($first)['country']);
    }

    public function testATableWithNoTransactionsThatFailsPartwayIsFinishedByRunningItAgain(): void
    {
        $this->owned();
        foreach (range(1, 7) as $i) {
            $this->member('fl_moon', "m{$i}@x.test", 'UK');
        }
        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->noTransactions = true; // as a MyISAM table behaves
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_moon WHEN OLD.email = 'm4@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");

        self::assertSame([['name' => 'The Moon', 'listed' => 7, 'done' => 3, 'failed' => true, 'unsure' => false]],
            $this->cleanup()->apply($preview)['tables'], 'never called finished, and what stayed is counted');
        self::assertSame(3, count(array_keys($this->countries('fl_moon'), 'United Kingdom', true)), 'what it had changed stays');

        $this->pdo->quiet('DROP TRIGGER stop');
        $again = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        self::assertSame(4, $again['members']);
        self::assertSame(4, $this->cleanup()->apply($again)['tables'][0]['done']);
    }

    public function testACommitAndRollbackThatBothFailStopEverythingAfterThem(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $request = $this->request(1, ['country' => 'UK']);
        ini_set('error_log', $this->root . '/errors.log');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        $this->pdo->failCommit   = true;
        $this->pdo->failRollBack = true;

        $result = $this->cleanup()->apply($preview);
        self::assertSame([['name' => 'The Moon', 'listed' => 1, 'done' => 0, 'failed' => true, 'unsure' => true]], $result['tables']);
        self::assertSame(['listed' => 1, 'done' => 0, 'failed' => 1], $result['requests']);
        self::assertTrue($result['stopped']);
        self::assertSame([], $this->pdo->statementsMatching('/^\s*UPDATE lstr_pending_updates/'), 'nothing more was written');

        $this->pdo->failRollBack = false;
        $this->pdo->rollBack();
        self::assertSame(['a' => 'UK'], $this->countries('fl_moon'));
        self::assertSame('UK', $this->changes($request)['country']);
    }

    public function testARollbackThatFailsStopsEverythingAfterIt(): void
    {
        $this->owned();
        foreach (range(1, 7) as $i) {
            $this->member('fl_moon', "m{$i}@x.test", 'UK');
        }
        $this->member('fl_sun', 's1@x.test', 'UK');
        $this->member('fl_sun', 's2@x.test', 'UK');
        $request = $this->request(1, ['country' => 'UK']);
        ini_set('error_log', $this->root . '/errors.log');
        $preview = $this->cleanup()->preview([1, 2], ['UK'], 'United Kingdom');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_moon WHEN OLD.email = 'm4@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $this->pdo->failRollBack = true;

        $result = $this->cleanup()->apply($preview);
        self::assertSame([
            ['name' => 'The Moon', 'listed' => 7, 'done' => 0, 'failed' => true, 'unsure' => true],
            ['name' => 'The Sun', 'listed' => 2, 'done' => 0, 'failed' => true, 'unsure' => false],
        ], $result['tables']);
        self::assertSame(['listed' => 1, 'done' => 0, 'failed' => 1], $result['requests']);
        self::assertTrue($result['stopped']);
        $log = (string) file_get_contents($this->root . '/errors.log');
        self::assertStringContainsString('could not roll back', $log);
        self::assertStringContainsString('stopped, because a rollback failed', $log);
        self::assertSame([], $this->pdo->statementsMatching('/^\s*UPDATE (fl_sun|lstr_pending_updates)/'), 'nothing more was written');

        // What's left once that transaction ends is what was reported.
        $this->pdo->failRollBack = false;
        $this->pdo->rollBack();
        self::assertSame(array_fill(0, 7, 'UK'), array_values($this->countries('fl_moon')));
        self::assertSame(['UK', 'UK'], array_values($this->countries('fl_sun')));
        self::assertSame('UK', $this->changes($request)['country']);
    }

    public function testWhatStayedChangedButCantBeCountedIsSaidToBeUnsure(): void
    {
        $this->owned();
        foreach (range(1, 3) as $i) {
            $this->member('fl_moon', "m{$i}@x.test", 'UK');
            $this->member('fl_sun', "s{$i}@x.test", 'UK');
        }
        ini_set('error_log', $this->root . '/errors.log');
        $preview = $this->cleanup()->preview([1, 2], ['UK'], 'United Kingdom');
        $this->pdo->quiet("CREATE TRIGGER stop BEFORE UPDATE ON fl_moon WHEN OLD.email = 'm3@x.test' BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $this->pdo->noTransactions = true;
        $this->pdo->failOn = '/COUNT\(\*\) FROM fl_moon\s+WHERE country COLLATE BINARY/';

        $result = $this->cleanup()->apply($preview);
        self::assertSame([
            ['name' => 'The Moon', 'listed' => 3, 'done' => 0, 'failed' => true, 'unsure' => true],
            ['name' => 'The Sun', 'listed' => 3, 'done' => 3, 'failed' => false, 'unsure' => false],
        ], $result['tables'], 'the rest carries on');
        self::assertFalse($result['stopped']);
        self::assertSame(2, count(array_keys($this->countries('fl_moon'), 'United Kingdom', true)), 'so 0 is the least it can be');
        self::assertStringContainsString('could not count what stayed changed in The Moon', (string) file_get_contents($this->root . '/errors.log'));
    }

    public function testACommitThatFailsIsNotCounted(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        ini_set('error_log', $this->root . '/errors.log');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        $this->pdo->failCommit = true;

        self::assertSame([['name' => 'The Moon', 'listed' => 1, 'done' => 0, 'failed' => true, 'unsure' => false]], $this->cleanup()->apply($preview)['tables']);
        self::assertSame(['a' => 'UK'], $this->countries('fl_moon'));
    }

    public function testSpellingsAcceptedBeforeAreAcceptedAgain(): void
    {
        $this->owned();
        $this->request(1, ['country' => 'U.K.']);

        // "UK" was finished by the run that was cut short.
        $this->refused('"UK" isn\'t saved', fn () => $this->cleanup()->preview([1], ['UK', 'U.K.'], 'United Kingdom'));
        self::assertSame(1, $this->cleanup()->preview([1], ['UK', 'U.K.'], 'United Kingdom', ['UK', 'U.K.'])['requests']);
        $this->refused('"Uk" isn\'t saved', fn () => $this->cleanup()->preview([1], ['Uk', 'U.K.'], 'United Kingdom', ['UK', 'U.K.']));
    }

    public function testMoreThanOneBatch(): void
    {
        $this->owned();
        $this->pdo->quiet("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 1203)
            INSERT INTO fl_moon (email, name, country) SELECT 'm' || i || '@x.test', 'M', 'UK' FROM n");

        $result = $this->cleanup()->apply($this->cleanup()->preview([1], ['UK'], 'United Kingdom'));

        self::assertSame(1203, $result['tables'][0]['done']);
        self::assertSame('0', (string) $this->pdo->query("SELECT COUNT(*) FROM fl_moon WHERE country <> 'United Kingdom'")->fetchColumn());
        self::assertFalse($this->pdo->inTransaction());
    }

    // ------------------------------------------------------------------
    // The files: in use, and swept
    // ------------------------------------------------------------------

    public function testAListInUseCantBeUsedOrSwept(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');

        $download = $this->cleanup()->hold($preview, false);
        $second   = $this->cleanup()->hold($preview, false);
        $this->refused('used in another tab', fn () => $this->cleanup()->apply($preview));
        CountryCleanupFiles::release($second);

        // Past its hour, and still being sent.
        $this->age(7200);
        $this->filesObject()->removeExpired();
        self::assertCount(2, $this->files(), 'one in use is never taken');
        CountryCleanupFiles::release($download);
        $this->filesObject()->removeExpired();
        self::assertSame([], $this->files(), 'and goes once it is let go of');
        self::assertSame(['a' => 'UK'], $this->countries('fl_moon'));
    }

    public function testASweepThatChoseAListJustBeforeItWasTakenLeavesIt(): void
    {
        $this->owned();
        $this->member('fl_moon', 'a@x.test', 'UK');
        $preview = $this->cleanup()->preview([1], ['UK'], 'United Kingdom');
        $this->age(7200);

        $lock = null;
        $this->beforeLock = function () use (&$lock, $preview): void {
            $lock = $this->filesObject()->hold($preview['handle'], true);
        };
        $this->filesObject()->removeExpired();
        self::assertIsResource($lock);
        self::assertCount(2, $this->files());

        // Touched between being chosen and locked: looked at again, so it stays.
        CountryCleanupFiles::release($lock);
        $this->beforeLock = fn () => touch($this->root . '/cache/country_cleanup_' . $preview['handle'] . '.csv');
        $this->filesObject()->removeExpired();
        self::assertCount(2, $this->files());

        // The sweep first: Apply then has nothing to use, and changes nothing.
        $this->beforeLock = null;
        $this->age(7200);
        $this->filesObject()->removeExpired();
        $this->refused('out of date', fn () => $this->cleanup()->apply($preview), true);
        self::assertSame(['a' => 'UK'], $this->countries('fl_moon'));
    }

    public function testTheSweepTakesOnlyOldCountryLists(): void
    {
        $this->owned();
        $hex   = static fn (string $c): string => str_repeat($c, 32);
        $make  = function (string $name, int $age): void {
            file_put_contents($this->root . '/cache/' . $name, 'x');
            touch($this->root . '/cache/' . $name, $this->now - $age);
        };
        $this->now = time();
        $make("country_cleanup_{$hex('a')}.csv", 7200);
        $make("country_cleanup_{$hex('a')}.check.csv", 7200);
        $make("country_cleanup_{$hex('a')}.lock", 7200);
        $make("country_cleanup_{$hex('b')}.csv", 7200);       // its lock is gone
        $make("country_cleanup_{$hex('c')}.lock", 7200);      // only the lock is left
        $make("country_cleanup_{$hex('d')}.csv", 1800);
        $make("country_cleanup_{$hex('d')}.lock", 7200);
        $make("country_cleanup_{$hex('e')}.csv", 7200);       // its comparison is being written
        $make("country_cleanup_{$hex('e')}.check.csv", 10);
        $stays = ["country_cleanup_{$hex('d')}.csv", "country_cleanup_{$hex('d')}.lock", "country_cleanup_{$hex('e')}.check.csv", "country_cleanup_{$hex('e')}.csv"];
        foreach (["import_keep_{$hex('a')}.json", "country_cleanup_{$hex('a')}.csv.bak", 'country_cleanup_' . str_repeat('F', 32) . '.csv', "xcountry_cleanup_{$hex('a')}.csv", 'country_cleanup_abc.csv', '.htaccess'] as $other) {
            $make($other, 7200);
            $stays[] = $other;
        }

        $this->filesObject()->removeExpired();

        sort($stays);
        $left = array_values(array_diff(scandir($this->root . '/cache') ?: [], ['.', '..']));
        unlink($this->root . '/cache/.htaccess');
        sort($left);
        self::assertSame($stays, $left);
    }

    // ------------------------------------------------------------------

    private function cleanup(): CountryCleanup
    {
        return new CountryCleanup($this->app->getDatabase(), $this->app->getConfig(), $this->filesObject(), $this->onStep);
    }

    private function filesObject(): CountryCleanupFiles
    {
        return new CountryCleanupFiles($this->root . '/cache', fn (): int => $this->now, $this->beforeLock);
    }

    private function refused(string $says, \Closure $run, bool $previewIsGone = false): void
    {
        try {
            $run();
        } catch (CountryCleanupRefused $e) {
            self::assertStringContainsString($says, $e->getMessage());
            self::assertSame($previewIsGone, $e->previewIsGone, $says);

            return;
        }
        self::fail("Not refused: {$says}");
    }

    /** @param array<string, mixed> $preview @return list<list<string>> the rows under the headings */
    private function listed(array $preview): array
    {
        $file = fopen($this->root . '/cache/country_cleanup_' . $preview['handle'] . '.csv', 'rb');
        $rows = [];
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($file);

        return array_slice($rows, 1);
    }

    /** Makes every file in the cache this much older, and the clock the real one. */
    private function age(int $seconds): void
    {
        $this->now = time();
        foreach ($this->files() as $name) {
            touch($this->root . '/cache/' . $name, $this->now - $seconds);
        }
        clearstatcache();
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_map('basename', glob($this->root . '/cache/*') ?: []);
    }

    /** @return array<string, string> who (before the @) => country */
    private function countries(string $table): array
    {
        $found = [];
        foreach ($this->pdo->query("SELECT email, country FROM {$table} ORDER BY email")->fetchAll() as $row) {
            $found[(string) strstr($row['email'], '@', true)] = $row['country'];
        }

        return $found;
    }

    private function member(string $table, string $email, string $country, int $pending = 0, string $name = 'Fan'): void
    {
        $this->pdo->quietWith("INSERT INTO {$table} (email, name, country, pending) VALUES (?, ?, ?, ?)", [$email, $name, $country, $pending]);
    }

    /** @param array<string, mixed> $changes */
    private function request(int $listing, array $changes, string $email = 'q@x.test', ?string $state = null): int
    {
        return $this->raw($listing, (string) json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $email, $state);
    }

    private function raw(int $listing, string $changes, string $email = 'q@x.test', ?string $state = null): int
    {
        $this->pdo->quietWith('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state) VALUES (?, ?, ?, ?)', [$listing, $email, $changes, $state]);

        return (int) $this->pdo->lastInsertId();
    }

    private function stored(int $id): string
    {
        return (string) $this->pdo->query("SELECT changes FROM lstr_pending_updates WHERE id = {$id}")->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function changes(int $id): array
    {
        return (array) json_decode($this->stored($id), true);
    }

    /** Moon (1), Sun (2), Star (3), and Void (4), which has no member table. */
    private function owned(): void
    {
        $this->boot('');
        $this->pdo->quiet("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
            subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2,
            imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')");
        $this->pdo->quiet("INSERT INTO owned (listingid, subject, title, dbtable) VALUES (1, 'The Moon', 'T', 'fl_moon'), (2, 'The Sun', 'T', 'fl_sun'), (3, 'The Star', 'T', 'fl_star'), (4, 'The Void', 'T', 'fl_gone')");
        foreach (['fl_moon', 'fl_sun', 'fl_star'] as $table) {
            $this->pdo->quiet("CREATE TABLE {$table} (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)");
        }
    }

    private function enth(): void
    {
        $this->boot('enth_');
        $this->pdo->quiet("CREATE TABLE enth_fanlistings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
            additional_info TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, upcoming INTEGER NOT NULL DEFAULT 0,
            trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL)");
        $this->pdo->quiet("INSERT INTO enth_fanlistings (id, subject, name, dbprefix) VALUES (1, 'The Moon', 'T', 'enth_moon_')");
        $this->pdo->quiet("CREATE TABLE enth_moon_members (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', approved INTEGER NOT NULL DEFAULT 0)");
    }

    private function boot(string $prefix): void
    {
        if (isset($this->root)) {
            $this->tearDown();
        }
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_countries_' . uniqid('', true);
        mkdir($this->root . '/cache', 0777, true);
        file_put_contents($this->root . '/app.php', '<?php return ' . var_export(['enth_table_prefix' => $prefix, 'app_url' => 'https://luster.test'], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $this->root . '/app.php');
        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
        $this->pdo->quiet('CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL,
            changes TEXT NOT NULL, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, review_state TEXT NULL, import_ref TEXT NULL)');
    }
}
