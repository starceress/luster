<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Models\Listing;
use Luster\Repositories\ListingRepo;
use Luster\Support\BulkEmailAudience;

/**
 * Bulk Email's All Listings on a real server: a fan in two listings gets one email, with
 * the tokens of their listing that comes first in the Send To list. That's the database's
 * own A-to-Z order (accents by its collation), which SQLite in the unit tests can't show.
 */
final class BulkEmailOrderCheck
{
    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Bulk Email: whose listing a fan in two gets');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();

        // Zebra first, so the lower id isn't what puts Éclair first.
        foreach (['Zebra Fans' => 'zebra', 'Éclair Fans' => 'eclair'] as $subject => $slug) {
            $table = self::addListing($report, $site, $subject, $slug);
            $site->pdo()->prepare(
                "INSERT INTO `{$table}` (email, name, country, url, pending, password, showemail, showurl, added)
                 VALUES (?, 'Both Fan', 'Japan', '', 0, '', 0, 1, '2024-06-01')"
            )->execute(['both@example.com']);
        }

        $order = array_map(static fn (Listing $l): string => $l->subject, (new ListingRepo($site->luster(), $site->config()))->getAll());
        $report->check('the Send To list puts Éclair Fans before Zebra Fans', $order === ['Éclair Fans', 'Zebra Fans'], implode(', ', $order));

        $recipients = (new BulkEmailAudience($site->luster(), $site->config()))->collect(0)['recipients'];
        $report->check(
            'All Listings sends the fan one email, with Éclair Fans as their listing',
            count($recipients) === 1 && ($recipients['both@example.com']['listing_subject'] ?? '') === 'Éclair Fans',
            (string) json_encode(array_column($recipients, 'listing_subject', 'email'), JSON_UNESCAPED_UNICODE)
        );

        $site->browser->get('/public/admin/emails?tab=bulk');
        $page = $site->browser->post('/public/admin/emails/preview', ['listing_id' => '0', 'subject' => 'Hello {fan_name}', 'body' => 'From {listing_subject}']);
        $report->check("and the preview's example is that email", $page->status === 200 && $page->contains('From Éclair Fans'), $page->excerpt(600));

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    /** @return string The listing's member table. */
    private static function addListing(Report $report, LusterSite $site, string $subject, string $slug): string
    {
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject'      => $subject,
            'title'        => $subject,
            'url'          => "https://example.com/{$slug}/",
            'email'        => 'owner@example.com',
            'status'       => 'current',
            'listing_type' => 'listing',
            'opened'       => '2024-03-05',
        ]);

        $table = (string) $site->value('SELECT dbtable FROM owned WHERE subject = :subject', ['subject' => $subject]);
        if (!$report->check("Add Listing saves {$subject}", $table !== '', $page->excerpt())) {
            throw new \RuntimeException('Nothing after this can run without the listing.');
        }

        return $table;
    }
}
