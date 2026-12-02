<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\NetworkUpdates\SubjectName;
use Luster\Support\NetworkUpdates\UpdateMention;
use PHPUnit\Framework\TestCase;

final class NetworkUpdatesSubjectNameTest extends TestCase
{
    public function testNamesAreComparedWithoutCasePunctuationOrSpacing(): void
    {
        self::assertSame('glass orchard the', SubjectName::name('Glass Orchard, The'));
        self::assertSame('pixel quest bramble thorn', SubjectName::name('Pixel  Quest: Bramble (Thorn)'));
        self::assertSame('salt and pepper', SubjectName::name('Salt &amp; Pepper'));
        self::assertSame('salt and pepper', SubjectName::name('Salt & Pepper'));
        self::assertSame('dont stop', SubjectName::name("Don't Stop"));
        self::assertSame('dont stop', SubjectName::name("Don\u{2019}t Stop"));
        self::assertSame('d e b s 2004', SubjectName::name('D.E.B.S. (2004)'));
        self::assertSame('300', SubjectName::name('300'));
        self::assertSame('', SubjectName::name(' ;:! '));
    }

    public function testNormalisedIsNameWithoutTheDecoding(): void
    {
        self::assertSame('d and apos angelo', SubjectName::normalised('D&apos;Angelo'), 'entities are left as written');
        self::assertSame('dangelo', SubjectName::normalised("D'Angelo"));
        foreach (['D&amp;apos;Angelo', 'O&#039;Brien&#44; Conan', 'Salt &amp; Pepper', 'Pixel  Quest: Bramble (Thorn)'] as $name) {
            self::assertSame(SubjectName::name($name), SubjectName::normalised(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $name);
        }
    }

    public function testAccentsComeOffWhenIntlIsThere(): void
    {
        $expected = class_exists(\Normalizer::class) ? 'pokemon mew' : "pok\u{e9}mon mew";

        self::assertSame($expected, SubjectName::name("Pok\u{e9}mon: Mew"));
    }

    public function testAddressesIgnoreTheSchemeAndWwwButKeepThePathAsWritten(): void
    {
        self::assertSame('fan.example.org/Harbor', SubjectName::address('https://www.Fan.Example.ORG/Harbor/'));
        self::assertSame('fan.example.org/Harbor', SubjectName::address('http://fan.example.org/Harbor'));
        self::assertNotSame(SubjectName::address('https://fan.example.org/harbor'), SubjectName::address('https://fan.example.org/Harbor'));
    }

    public function testALastIndexPageAndTrailingSlashDoNotCount(): void
    {
        $base = 'example.net/lanterns';

        self::assertSame($base, SubjectName::address('https://www.example.net/lanterns/index.php'));
        self::assertSame($base, SubjectName::address('https://example.net/lanterns/index.html'));
        self::assertSame($base, SubjectName::address('https://example.net/lanterns/INDEX.HTM'));
        self::assertSame($base, SubjectName::address('https://example.net/lanterns/'));
        self::assertSame('example.net', SubjectName::address('https://example.net/'));
        self::assertSame('example.net', SubjectName::address('https://example.net'));
        self::assertSame('example.net/lanterns/index.php/more', SubjectName::address('https://example.net/lanterns/index.php/more'));
    }

    public function testTheQueryIsKeptSortedWithoutTrackingAndTheFragmentDropped(): void
    {
        self::assertSame('example.net?id=1', SubjectName::address('https://example.net/index.php?id=1'));
        self::assertNotSame(SubjectName::address('https://example.net/?id=1'), SubjectName::address('https://example.net/?id=2'));
        self::assertSame(
            'example.net/fl?a=2&b=1',
            SubjectName::address('https://example.net/fl/?b=1&utm_source=tfl&a=2&UTM_medium=x#members'),
        );
        self::assertSame('example.net/fl?a=1&b=2', SubjectName::address('https://example.net/fl?a=1&amp;b=2'));
        self::assertSame('example.net/fl', SubjectName::address('https://example.net/fl?utm_source=x'));
    }

    public function testAPortIsKeptUnlessItIsTheUsualOne(): void
    {
        self::assertSame('example.net:8080/fl', SubjectName::address('http://example.net:8080/fl'));
        self::assertSame('example.net/fl', SubjectName::address('https://example.net:443/fl'));
        self::assertSame('example.net/fl', SubjectName::address('http://example.net:80/fl'));
    }

    public function testSomethingThatIsNotAnAbsoluteAddressIsBlank(): void
    {
        self::assertSame('', SubjectName::address(''));
        self::assertSame('', SubjectName::address('/updates/feed/'));
        self::assertSame('', SubjectName::address('example.net/fl'));
        self::assertSame('', SubjectName::address('mailto:'));
        self::assertSame('example.net/fl', SubjectName::address('//example.net/fl'));
    }

    public function testPeopleCategories(): void
    {
        self::assertTrue(SubjectName::isAboutPeople(['Actors']));
        self::assertTrue(SubjectName::isAboutPeople(['General', 'Musicians: Female']));
        self::assertTrue(SubjectName::isAboutPeople([' musicians: male ']));
        self::assertTrue(SubjectName::isAboutPeople(['Manga-ka & Directors']));
        self::assertFalse(SubjectName::isAboutPeople(['Movies']));
        self::assertFalse(SubjectName::isAboutPeople(['Albums']));
        self::assertFalse(SubjectName::isAboutPeople([]));
    }

    public function testMentionKeysTellListingsApart(): void
    {
        $a = new UpdateMention(UpdateMention::AT_RISK, 'Example', 'https://one.example.org/', '', 'Overdue', null);
        $b = new UpdateMention(UpdateMention::AT_RISK, 'Example', 'https://two.example.org/', '', 'Overdue', null);
        $c = new UpdateMention(UpdateMention::AT_RISK, 'Example', '', 'Films', 'Overdue', null);
        $d = new UpdateMention(UpdateMention::AT_RISK, 'Example', '', 'Songs', 'Overdue', null);
        $e = new UpdateMention(UpdateMention::CLEARED, 'example!', 'https://www.one.example.org', '', 'Removed from Troubles', '2026-12-01');

        self::assertNotSame($a->mentionKey(), $b->mentionKey(), 'two links: two listings');
        self::assertNotSame($c->mentionKey(), $d->mentionKey(), 'two groups: two listings');
        self::assertNotSame($a->mentionKey(), $e->mentionKey(), 'the status is part of the mention');

        self::assertSame($a->identityKey('tfl'), $e->identityKey('tfl'), 'the same address is the same listing');
        self::assertNotSame($a->identityKey('tfl'), $a->identityKey('tafl'));
        self::assertNotSame($a->identityKey('tfl'), $b->identityKey('tfl'));
        self::assertNotSame($c->identityKey('tfl'), $d->identityKey('tfl'));
        self::assertSame(64, strlen($a->mentionKey()));
        self::assertSame(64, strlen($c->identityKey('tfl')));
    }
}
