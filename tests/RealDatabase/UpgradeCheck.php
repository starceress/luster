<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

/**
 * Installs an older Luster, puts today's code over it, and presses the button on the
 * migration page, which is exactly what an owner does when they update.
 */
final class UpgradeCheck
{
    /**
     * Where each run starts. The first is the oldest version whose installer records
     * its migrations, so it's the furthest back an upgrade can begin (Migration 75 on).
     *
     * @var array<string, string>
     */
    public const STARTING_POINTS = [
        'oldest'   => 'eb5ab77',
        'first'    => 'v1.0.0-1',
        'previous' => 'v1.0.0-5',
    ];

    public static function run(Report $report, LusterSite $site, string $gitRef, string $label): void
    {
        $report->section('Updating from ' . $gitRef . ' (' . $label . ')');

        $site->useCodeFrom($gitRef);
        $site->startWebServer();
        $site->runInstaller();
        $before = (int) $site->value('SELECT COUNT(*) FROM lstr_migrations');
        $report->check("that version's installer finishes ({$before} migrations already recorded)", true);

        $site->useCurrentCode();
        $site->logIn();
        $report->check('the owner can log in after the new code goes on', true);

        $run = $site->runMigrations();
        $report->check("the migrations run with no errors ({$run['applied']} steps)", $run['errors'] === [], implode(' | ', $run['errors']));
        FreshInstallCheck::checkEveryMigrationIsRecorded($report, $site);

        $again = $site->runMigrations();
        $report->check('running them a second time has nothing left to do', $again['applied'] === 0 && $again['errors'] === [], "applied {$again['applied']}, errors: " . implode(' | ', $again['errors']));

        $page = $site->browser->get('/public/admin');
        $report->check('the Dashboard opens afterwards', $page->status === 200, $page->excerpt());

        FreshInstallCheck::checkNothingWasLogged($report, $site);
        $site->stopWebServer();
    }
}
