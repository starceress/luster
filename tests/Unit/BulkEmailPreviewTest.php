<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\BulkEmailAudience;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Bulk Email's preview and send (docs/PLAN_bulk-email-preview-2026-12-15.md), through the real
 * controllers in the member-auth harness, which captures what mail() really sends.
 *
 * Star's decisions: one preview page with a real member's finished email (S1); All Listings sends
 * once per address, with the listing tokens of the fan's listing first A to Z (S2); a change
 * between preview and send sends nothing and shows the preview again (S3).
 */
final class BulkEmailPreviewTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const WORDS = ['subject' => 'Hi {fan_name}', 'body' => "Dear {fan_name},\n{listing_title} is a {listing_type}: {listing_url}\nJoin: {join_url}\n{site_name}, {owner_name}"];

    // ------------------------------------------------------------------
    // The preview is the email that's sent
    // ------------------------------------------------------------------

    public function testThePreviewShowsExactlyTheEmailThatsSent(): void
    {
        foreach (['one listing' => 1, 'All Listings' => 0] as $label => $listing) {
            $r = $this->runOne(['layout' => 'owned', 'members' => [
                ['email' => 'a@x.test', 'name' => " First\r\nSecond "],
            ], 'steps' => [
                ['do' => 'admin_user'],
                ['do' => 'bulk_preview', 'listing_id' => (string) $listing] + self::WORDS,
                ['do' => 'bulk_send', 'listing_id' => (string) $listing] + self::WORDS,
            ]]);

            self::assertNull($r['error'], $label);
            [$subject, $body] = self::example($r['tallies'][0]['preview']);
            $mails = self::mails((string) $r['mail']);
            self::assertCount(1, $mails, $label);
            self::assertSame($mails[0]['subject'], $subject, "{$label}: the subject, CR and LF out and trimmed, as sent");
            self::assertSame('Hi  FirstSecond', $subject, "{$label}: CR and LF taken out, the outer spaces trimmed off the whole subject only");
            // Mail sends line breaks as CRLF; the text is the same.
            self::assertSame($mails[0]['body'], str_replace("\r\n", "\n", $body), "{$label}: the message as sent");
            self::assertStringContainsString('Moon FL is a fanlisting: https://fans.test/fl_moon/', $body, "{$label}: the public word, the listing's own values");
            self::assertStringContainsString('Test Collective, Owner', $body);
            self::assertStringContainsString('Example: ', $r['tallies'][0]['preview'], $label);
        }
    }

    public function testBlankDetailsStayBlankAndTheLabelFallsBackToTheAddress(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test', 'name' => '', 'url' => '', 'country' => '']], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview', 'subject' => 'Hello', 'body' => '[{fan_name}|{fan_url}|{fan_country}]'],
        ]]);

        $preview = $r['tallies'][0]['preview'];
        self::assertSame('[||]', self::example($preview)[1]);
        self::assertStringContainsString('Example: a@x.test, from The Moon FL', html_entity_decode(strip_tags($preview)));
    }

    public function testUnknownTokensAreListedInOrderOnce(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test']], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview', 'subject' => '{fan_nmae} hi', 'body' => '{oops} {fan_name} {oops} {site_name}'],
        ]]);

        self::assertStringContainsString('sent as typed: {fan_nmae}, {oops}.', html_entity_decode($r['tallies'][0]['preview']));
        self::assertSame(['{fan_nmae}', '{oops}'], BulkEmailAudience::unknownTokens('{fan_nmae} hi', '{oops} {fan_name} {oops} {site_name}'));
        self::assertSame([], BulkEmailAudience::unknownTokens('{listing_subject_or_title}', '{form_url_reset} {owner_email}'));
    }

    // ------------------------------------------------------------------
    // All Listings (S2)
    // ------------------------------------------------------------------

    public function testAllListingsSendsOncePerAddressWithTheFirstListingAToZ(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [
            ['email' => 'Fan@X.test', 'name' => 'Sun Name', 'listing' => 2],
            ['email' => 'fan@x.test', 'name' => 'Moon Name', 'listing' => 1],
        ], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview', 'listing_id' => '0', 'subject' => 'Hello {fan_name}', 'body' => '{listing_title}'],
            ['do' => 'bulk_send', 'listing_id' => '0', 'subject' => 'Hello {fan_name}', 'body' => '{listing_title}'],
            // Two listings with one subject: the lower id. The index makes SQLite give ties back
            // highest id first unless the query itself orders by id.
            ['do' => 'sql', 'sql' => "UPDATE owned SET subject = 'Same'"],
            ['do' => 'sql', 'sql' => 'CREATE INDEX bulk_tied_subject ON owned(subject, listingid DESC)'],
            ['do' => 'bulk_preview', 'listing_id' => '0', 'subject' => 'Again', 'body' => '{listing_title}'],
        ]]);

        $mails = self::mails((string) $r['mail']);
        self::assertCount(1, $mails, 'one address in two capitalisations is one email');
        self::assertSame('Moon FL', $mails[0]['body'], '"The Moon FL" comes before "The Sun FL"');
        self::assertSame('Hello Moon Name', $mails[0]['subject']);
        self::assertStringContainsString('To: Moon Name <fan@x.test>', $mails[0]['headers'], 'the address as the first listing has it');
        self::assertSame('Moon FL', self::example($r['tallies'][2]['preview'])[1], 'a tie goes to the lower id');
    }

    public function testAFansListingIsTheFirstOfTheirsInTheSendToList(): void
    {
        // SQLite sorts capitals before small letters; PHP's strcasecmp() would put "apple"
        // first. The database's order is the one the admin sees, so it's the one that counts
        // (on MySQL that's its collation's, accents included).
        $r = $this->runOne(['layout' => 'owned', 'members' => [
            ['email' => 'fan@x.test', 'name' => 'Sun Name', 'listing' => 2],
            ['email' => 'fan@x.test', 'name' => 'Moon Name', 'listing' => 1],
        ], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'sql', 'sql' => "UPDATE owned SET subject = CASE listingid WHEN 1 THEN 'Zebra' ELSE 'apple' END"],
            ['do' => 'bulk_composer_page'],
            ['do' => 'bulk_preview', 'listing_id' => '0', 'subject' => 'Hello {fan_name}', 'body' => '{listing_subject}'],
        ]]);

        self::assertNull($r['error']);
        self::assertSame(1, preg_match('#id="me-listing"(.*?)</select>#s', $r['tallies'][0]['page'], $select));
        preg_match_all('#<option value="([1-9][0-9]*)"#', $select[1], $ids);
        self::assertSame(['1', '2'], $ids[1], 'the Send To list: Zebra, then apple');
        self::assertSame('Zebra', self::example($r['tallies'][1]['preview'])[1], 'so the fan gets Zebra, the first of their listings there');
    }

    // ------------------------------------------------------------------
    // The way back keeps the draft
    // ------------------------------------------------------------------

    public function testEditBringsTheDraftBackWithNothingInTheUrl(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test']], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_edit', 'keep_flashes' => true, 'listing_id' => '2', 'subject' => 'Draft <subject>', 'body' => 'Draft body & more'],
            ['do' => 'bulk_composer_page'],
        ]]);

        self::assertSame('https://luster.test/admin/emails?tab=bulk', $r['tallies'][0]['redirect']);
        $page = $r['tallies'][1]['page'];
        self::assertStringContainsString('value="Draft &lt;subject&gt;"', $page);
        self::assertStringContainsString('Draft body &amp; more</textarea>', $page);
        self::assertMatchesRegularExpression('/<option value="2"[^>]*selected/', $page);
    }

    public function testEveryRefusalKeepsTheDraft(): void
    {
        $words = ['subject' => 'Kept subject', 'body' => 'Kept body'];
        $cases = [
            'no preview'          => [['do' => 'bulk_send', 'keep_flashes' => true, 'send_key' => 'deadbeef'] + $words],
            'an hour old'         => [['do' => 'bulk_preview'] + $words, ['do' => 'age_bulk_previews', 'seconds' => 3601], ['do' => 'bulk_send', 'keep_flashes' => true] + $words],
            // The first preview's key, sent after ten newer ones.
            'the 11th pushed out' => [...array_fill(0, 11, ['do' => 'bulk_preview'] + $words), ['do' => 'bulk_send', 'keep_flashes' => true, 'preview' => 0] + $words],
            'already used'        => [['do' => 'bulk_preview'] + $words, ['do' => 'bulk_send', 'count_only' => true] + $words, ['do' => 'bulk_send', 'keep_flashes' => true] + $words],
        ];
        foreach ($cases as $case => $steps) {
            $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test']], 'steps' => [['do' => 'admin_user'], ...$steps, ['do' => 'bulk_composer_page']]]);

            self::assertNull($r['error'], $case);
            $send = array_values(array_filter($r['tallies'], static fn (array $t): bool => array_key_exists('result', $t)));
            $last = end($send);
            self::assertSame('https://luster.test/admin/emails?tab=bulk', $last['redirect'], "{$case}: back to the composer");
            self::assertSame(0, $last['delivered'], "{$case}: nothing sent");
            self::assertStringContainsString('This email was already sent or its preview is out of date. Nothing was sent.', implode(' ', array_merge(...$r['flashes'])), $case);
            $page = end($r['tallies'])['page'];
            self::assertStringContainsString('value="Kept subject"', $page, "{$case}: the draft is back");
            self::assertStringContainsString('Kept body</textarea>', $page, $case);
        }
    }

    public function testTheTenNewestPreviewsStaySendable(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test']], 'steps' => [
            ['do' => 'admin_user'],
            ...array_fill(0, 11, ['do' => 'bulk_preview'] + self::WORDS),
            ['do' => 'bulk_send', 'count_only' => true, 'preview' => 0] + self::WORDS,
            ['do' => 'bulk_send', 'count_only' => true, 'preview' => 1] + self::WORDS,
        ]]);

        self::assertNull($r['error']);
        self::assertSame(0, $r['tallies'][11]['delivered'], 'the oldest of eleven is pushed out');
        self::assertSame(1, $r['tallies'][12]['delivered'], 'the next oldest is among the ten kept, and sends');
    }

    public function testAFailedSendOffersEditMessageNotAResend(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test'], ['email' => 'b@x.test']], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview'] + self::WORDS,
            ['do' => 'bulk_send', 'fail_for' => ['b@x.test']] + self::WORDS,
        ]]);

        $result = $r['tallies'][1]['result'];
        self::assertCount(1, self::mails((string) $r['mail']), 'a@x.test only');
        self::assertStringContainsString('b@x.test', $result);
        self::assertStringContainsString('action="https://luster.test/admin/emails/edit"', $result);
        self::assertStringNotContainsString('name="send_key"', $result, 'no way to send the same batch again');
        self::assertSame(['bulk_email.send'], array_values(array_filter($r['activity'], static fn (string $a): bool => str_starts_with($a, 'bulk_email'))));
    }

    // ------------------------------------------------------------------
    // A deleted listing
    // ------------------------------------------------------------------

    public function testADeletedListingIsNeverReadAsAllListings(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test'], ['email' => 's@x.test', 'listing' => 2]], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview', 'listing_id' => '2'] + self::WORDS,
            ['do' => 'sql', 'sql' => 'DELETE FROM owned WHERE listingid = 2'],
            ['do' => 'bulk_send', 'keep_flashes' => true, 'listing_id' => '2'] + self::WORDS,
            ['do' => 'bulk_composer_page'],
            ['do' => 'bulk_preview', 'listing_id' => ''] + self::WORDS,
        ]]);

        self::assertSame(0, $r['tallies'][1]['delivered']);
        self::assertSame('', (string) $r['mail'], 'nobody, not everyone');
        $page = $r['tallies'][2]['page'];
        self::assertMatchesRegularExpression('/<option value="" selected[^>]*>Choose who to send to<\/option>/', $page);
        self::assertDoesNotMatchRegularExpression('/<option value="0"[^>]*selected/', $page, 'never All Listings');
        self::assertStringContainsString('The listing this email was for has been deleted. Choose who to send it to.', $page);
        self::assertSame('https://luster.test/admin/emails?tab=bulk', $r['tallies'][3]['redirect'], 'Preview with no choice goes back');
        self::assertStringContainsString('Choose who to send it to.', implode(' ', array_merge(...$r['flashes'])));
    }

    // ------------------------------------------------------------------
    // Anything changed since the preview (S3)
    // ------------------------------------------------------------------

    public function testAChangeSinceThePreviewSendsNothingAndTheFreshPreviewSends(): void
    {
        $changes = [
            'a member approved'           => "UPDATE fl_moon SET pending = 0 WHERE email = 'p@x.test'",
            'one out, one in (same count)' => "UPDATE fl_moon SET pending = CASE email WHEN 'a@x.test' THEN 1 WHEN 'p@x.test' THEN 0 END WHERE email IN ('a@x.test', 'p@x.test')",
            'a changed name'              => "UPDATE fl_moon SET name = 'New Name' WHERE email = 'a@x.test'",
            'a changed listing address'   => "UPDATE owned SET url = 'https://moved.test/' WHERE listingid = 1",
        ];
        foreach ($changes as $case => $sql) {
            $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test'], ['email' => 'p@x.test', 'status' => 'pending']], 'steps' => [
                ['do' => 'admin_user'],
                ['do' => 'bulk_preview'] + self::WORDS,
                ['do' => 'sql', 'sql' => $sql],
                ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
                ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
            ]]);

            self::assertNull($r['error'], $case);
            self::assertSame(0, $r['tallies'][1]['delivered'], "{$case}: nothing sent");
            self::assertStringContainsString('changed since your preview', $r['tallies'][1]['result'], $case);
            self::assertStringContainsString('name="send_key"', $r['tallies'][1]['result'], "{$case}: a fresh preview");
            self::assertGreaterThan(0, $r['tallies'][2]['delivered'], "{$case}: Send on the fresh preview sends");
        }
    }

    public function testADeletedSecondListingChangesWhoseListingAFanGets(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test'], ['email' => 'a@x.test', 'listing' => 2]], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview', 'listing_id' => '0'] + self::WORDS,
            ['do' => 'sql', 'sql' => 'DELETE FROM owned WHERE listingid = 1'],
            ['do' => 'bulk_send', 'listing_id' => '0', 'count_only' => true] + self::WORDS,
        ]]);

        self::assertSame(0, $r['tallies'][1]['delivered'], 'same address, a different listing in its email');
        self::assertStringContainsString('changed since your preview', $r['tallies'][1]['result']);
    }

    // ------------------------------------------------------------------
    // One send per preview
    // ------------------------------------------------------------------

    public function testTheKeyIsUsedUpAndSavedBeforeTheFirstEmail(): void
    {
        // Preview and Send as two requests: the key is in the session file when Send starts.
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test'], ['email' => 'b@x.test']], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'start_session'],
            ['do' => 'bulk_preview'] + self::WORDS,
            ['do' => 'next_request'],
            ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
            ['do' => 'next_request'],
            ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
        ]]);

        self::assertNull($r['error']);
        self::assertTrue($r['tallies'][1]['file_has_key'], 'the preview\'s key was saved to the session file');
        self::assertSame(2, $r['tallies'][2]['delivered']);
        self::assertSame(['session_open' => false, 'file_has_key' => false], $r['tallies'][2]['at_first'],
            'by the first email the session is written out and its file no longer has the key, so a request killed now can\'t send again');
        self::assertFalse($r['tallies'][3]['file_has_key'], 'the next request reads a session without the key');
        self::assertSame(0, $r['tallies'][4]['delivered'], 'Send again in that next request sends nothing');
    }

    public function testFiveHundredSendAndFiveHundredAndOneDont(): void
    {
        $insert = static fn (int $n): array => ['do' => 'sql', 'sql' => "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$n})
            INSERT INTO fl_moon (email, name, pending) SELECT 'm' || i || '@x.test', 'M' || i, 0 FROM n"];
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => [
            ['do' => 'admin_user'],
            $insert(500),
            ['do' => 'bulk_preview'] + self::WORDS,
            ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
            // A preview of 500, then a 501st member before its Send.
            ['do' => 'bulk_preview'] + self::WORDS,
            ['do' => 'sql', 'sql' => "INSERT INTO fl_moon (email, name, pending) VALUES ('extra@x.test', 'Extra', 0)"],
            ['do' => 'bulk_preview'] + self::WORDS,
            ['do' => 'bulk_send', 'count_only' => true, 'keep_flashes' => true, 'preview' => 1] + self::WORDS,
            ['do' => 'bulk_composer_page'],
        ]]);

        self::assertNull($r['error']);
        self::assertSame(500, $r['tallies'][1]['delivered'], 'exactly 500 send');
        self::assertNotSame('', $r['tallies'][2]['key'], 'a Send on the preview of 500');
        self::assertSame('', $r['tallies'][3]['key'], '501: no Send on the preview');
        self::assertStringContainsString('over the 500-recipient limit', $r['tallies'][3]['preview']);
        self::assertSame(0, $r['tallies'][4]['delivered'], 'the 500 preview\'s Send, now 501: nothing sent');
        self::assertSame('https://luster.test/admin/emails?tab=bulk', $r['tallies'][4]['redirect'], 'back to the composer');
        self::assertStringContainsString('This audience has 501 recipients, which is over the 500-recipient limit', implode(' ', array_merge(...$r['flashes'])));
        self::assertStringContainsString('value="Hi {fan_name}"', $r['tallies'][5]['page'], 'the draft is back');
    }

    public function testOnlyASendIsLogged(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [['email' => 'a@x.test']], 'steps' => [
            ['do' => 'admin_user'],
            ['do' => 'bulk_preview'] + self::WORDS,
            ['do' => 'bulk_send', 'send_key' => 'deadbeef', 'count_only' => true] + self::WORDS,
            ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
            ['do' => 'bulk_send', 'count_only' => true] + self::WORDS,
        ]]);

        self::assertSame(['bulk_email.send'], array_values(array_filter($r['activity'], static fn (string $a): bool => str_starts_with($a, 'bulk_email'))),
            'not the preview, the refusal or the replay');
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string} The preview's example subject and message, as text. */
    private static function example(string $preview): array
    {
        self::assertSame(1, preg_match('#id="bulk-example-subject">(.*?)</span>#s', $preview, $s), 'the example subject');
        self::assertSame(1, preg_match('#id="bulk-example-body">(.*?)</pre>#s', $preview, $b), 'the example message');

        return [html_entity_decode($s[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), html_entity_decode($b[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
    }

    /**
     * Each captured email with its headers, decoded subject and decoded body (line endings normalised).
     *
     * @return list<array{headers: string, subject: string, body: string}>
     */
    private static function mails(string $raw): array
    {
        $out = [];
        foreach (explode("\n--LSTR-MAIL-END--\n", str_replace("\r\n", "\n", $raw)) as $message) {
            if (trim($message) === '') {
                continue;
            }
            [$headers, $body] = array_pad(explode("\n\n", $message, 2), 2, '');
            $unfolded = (string) preg_replace("/\n[ \t]+/", ' ', $headers);
            preg_match('/^Subject: (.*)$/mi', $unfolded, $m);
            if (preg_match('/^Content-Transfer-Encoding: quoted-printable/mi', $unfolded) === 1) {
                $body = quoted_printable_decode($body);
            } elseif (preg_match('/^Content-Transfer-Encoding: base64/mi', $unfolded) === 1) {
                $body = (string) base64_decode($body);
            }
            $out[] = [
                'headers' => iconv_mime_decode($unfolded, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8'),
                'subject' => iconv_mime_decode($m[1] ?? '', ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8'),
                'body'    => rtrim(str_replace("\r\n", "\n", $body), "\n"),
            ];
        }

        return $out;
    }
}
