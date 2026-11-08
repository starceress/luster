<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Everything Add Listing does after the listing's row is saved. Each step runs
 even if an earlier one failed, then Luster reads back what it meant to save and
 says what's missing.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\ListingLifecycleService;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberRepo;

/**
 * The listing is never undone. An undo can fail for the same reason the step did,
 * and on a MyISAM table a failed statement can still leave the row, so the owner
 * keeps what saved and is told exactly what didn't.
 *
 * The report comes only from the read-back. A step that throws after its write
 * landed isn't missing, and several saves swallow their own errors.
 */
final class NewListingSetup
{
    public const COULDNT_CHECK_TABLE    = "Luster couldn't check whether its member table was set up. Reload this page to see.";
    public const COULDNT_CHECK_SETTINGS = "Luster couldn't check whether its type, description and image saved. Please look them over below.";
    public const COULDNT_CHECK_STATUS   = "Luster couldn't check whether its status saved. Please look at it below.";
    public const NO_TABLE               = 'It has no member table yet, so nobody can join it. Click Finish setting up to try again.';
    public const SET_AGAIN              = "Its %s didn't save. Set it again below and click Save.";
    public const SHOWING_PENDING        = "It's showing as Pending. Set the status again below and save. If you reopen it later, it'll come back as Pending, so pick Current then if that's what you want.";

    private readonly \Closure $logger;

    public function __construct(
        private readonly ListingRepo $listings,
        private readonly ListingSettingsRepo $settings,
        private readonly ListingLifecycleRepo $lifecycle,
        private readonly MemberRepo $members,
        private readonly ActivityRepo $activity,
        ?\Closure $logger = null,
    ) {
        $this->logger = $logger ?? static function (string $message): void {
            error_log($message);
        };
    }

    /**
     * @param array{title: string, subject: string, type: string, description: string, image: ?string,
     *     status: string, adopted_to_name: ?string, adopted_to_url: ?string, archive_note: ?string,
     *     archived_at: ?string, admin_id: int, ip: string} $wanted
     * @return list<string> One line per thing that isn't there. Empty when it all is.
     */
    public function run(int $listingId, array $wanted): array
    {
        $isArchiving = ListingLifecycleService::isLifecycleStatus($wanted['status']);

        $made = null;
        $this->attempt($listingId, 'making the member table', function () use ($listingId, $wanted, &$made): void {
            $made = $this->listings->provisionMemberTable($listingId, $wanted['subject']);
        });
        foreach ($made?->logLines ?? [] as $line) {
            $this->log('[Luster] Add Listing #' . $listingId . ': ' . $line);
        }

        // Form URLs stay blank so they inherit from Owned Listings Settings.
        $this->attempt($listingId, 'saving the embed settings', fn() => $this->settings->saveEmbedSettings($listingId, '', '', '', '', true, '', '', '', ''));
        $this->attempt($listingId, 'saving the type', fn() => $this->settings->saveListingType($listingId, $wanted['type']));
        $this->attempt($listingId, 'saving the description', fn() => $this->settings->saveDescription($listingId, $wanted['description']));
        if ($wanted['image'] !== null) {
            // The row keeps imagefile for Enthusiast, but the admin and public pages read this one.
            $this->attempt($listingId, 'saving the image', fn() => $this->settings->saveImage($listingId, (string) $wanted['image']));
        }

        if ($isArchiving) {
            $saved = $this->attempt($listingId, 'saving the archive details', fn() => $this->lifecycle->upsert(
                $listingId,
                $wanted['status'],
                false,
                false,
                $wanted['adopted_to_name'],
                $wanted['adopted_to_url'],
                $wanted['archive_note'],
                $wanted['archived_at'],
            ));
            if ($saved) {
                // Only logged if it fails: everything the owner asked for was saved.
                $this->attempt($listingId, 'writing the activity log', fn() => $this->activity->log(
                    $wanted['admin_id'],
                    'listing.archive',
                    "Archived new listing #{$listingId} ({$wanted['title']}) as " . ($wanted['status'] === 'adopted_out' ? 'Adopted Out' : 'Closed'),
                    $wanted['ip'],
                ));
            }
        }

        return [
            ...$this->memberTableProblems($listingId, $made),
            ...$this->settingsProblems($listingId, $wanted),
            ...($isArchiving ? $this->archiveProblems($listingId, $wanted['status']) : []),
        ];
    }

    /** @return list<string> */
    private function memberTableProblems(int $listingId, ?MemberTableSetup $made): array
    {
        try {
            $recorded = (string) $this->listings->readMemberTableName($listingId);
            if ($recorded !== '') {
                return [
                    ...($this->members->hasTable($recorded) ? [] : [MemberStorageUnavailable::describe($recorded)]),
                    ...$this->tableLeftBehind($made, $recorded),
                ];
            }
        } catch (\Throwable $e) {
            $this->log('[Luster] Add Listing #' . $listingId . ': checking the member table failed: ' . $e->getMessage());
            return [self::COULDNT_CHECK_TABLE];
        }

        if ($made !== null && $made->outcome === MemberTableSetup::NOT_RECORDED) {
            return [$made->summary() . ' ' . implode(' ', $made->lines())];
        }

        return [self::NO_TABLE];
    }

    /**
     * A table this attempt made that the listing didn't end up using stays in the
     * database, so the owner is told its name even though the listing itself is fine.
     *
     * @return list<string>
     */
    private function tableLeftBehind(?MemberTableSetup $made, string $recorded): array
    {
        if ($made === null || $made->madeTable === $recorded) {
            return [];
        }

        $lost = new MemberTableSetup(MemberTableSetup::LOST, $made->madeTable, $recorded);

        return [$lost->summary() . ' ' . implode(' ', $lost->lines())];
    }

    /**
     * Compared the way the pages read them: no type is the default type, and a blank
     * description is stored as nothing.
     *
     * @return list<string>
     */
    private function settingsProblems(int $listingId, array $wanted): array
    {
        try {
            $row = $this->settings->readSavedBasics($listingId);
        } catch (\Throwable $e) {
            $this->log('[Luster] Add Listing #' . $listingId . ': checking the settings failed: ' . $e->getMessage());
            return [self::COULDNT_CHECK_SETTINGS];
        }

        $problems = [];
        if ((((string) ($row['listing_type'] ?? '')) ?: 'listing') !== $wanted['type']) {
            $problems[] = sprintf(self::SET_AGAIN, 'type');
        }
        if ((string) ($row['description'] ?? '') !== $wanted['description']) {
            $problems[] = sprintf(self::SET_AGAIN, 'description');
        }
        if ($wanted['image'] !== null && ($row['image'] ?? null) !== $wanted['image']) {
            $problems[] = sprintf(self::SET_AGAIN, 'image');
        }

        return $problems;
    }

    /** @return list<string> */
    private function archiveProblems(int $listingId, string $status): array
    {
        try {
            return $this->lifecycle->readStatus($listingId) === $status ? [] : [self::SHOWING_PENDING];
        } catch (\Throwable $e) {
            $this->log('[Luster] Add Listing #' . $listingId . ': checking the status failed: ' . $e->getMessage());
            return [self::COULDNT_CHECK_STATUS];
        }
    }

    private function attempt(int $listingId, string $what, callable $step): bool
    {
        try {
            $step();
            return true;
        } catch (\Throwable $e) {
            $this->log('[Luster] Add Listing #' . $listingId . ': ' . $what . ' failed: ' . $e->getMessage());
            return false;
        }
    }

    /** A failed log write can't be what stops the next step. */
    private function log(string $message): void
    {
        try {
            ($this->logger)($message);
        } catch (\Throwable) {
            // Nowhere left to say so.
        }
    }
}
