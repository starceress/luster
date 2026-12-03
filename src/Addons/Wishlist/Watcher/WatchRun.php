<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one Wishlist Watcher run did: read the feeds and matched, ran out of
 time partway, found another run still working, or lost its lock.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Support\NetworkUpdates\FeedsRun;

final class WatchRun
{
    /** Read what was due and matched. */
    public const DONE = 'done';

    /** The deadline came first; what was read is stored and matched, the rest waits. */
    public const OUT_OF_TIME = 'out_of_time';

    /** Another run holds the run lock: nothing was read, stored or matched. */
    public const STILL_RUNNING = 'still_running';

    /** The run lost its lock partway: it stopped without writing anything more. */
    public const LOCK_LOST = 'lock_lost';

    /** Check Now only: the last check started under 2 minutes ago. */
    public const TOO_SOON = 'too_soon';

    /** Check Now only: the watcher is switched off, so nothing was asked of anyone. */
    public const OFF = 'off';

    /**
     * @param int|null $startedAt For TOO_SOON: when the last check started.
     * @param string   $email     What the automatic check's email did (WatchDelivery::send()), '' for none.
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?FeedsRun $feeds = null,
        public readonly ?MatchOutcome $matched = null,
        public readonly ?int $startedAt = null,
        public readonly string $email = '',
    ) {}

    /** Whether it read and matched, all of it or as much as the deadline allowed. */
    public function ran(): bool
    {
        return $this->outcome === self::DONE || $this->outcome === self::OUT_OF_TIME;
    }
}
