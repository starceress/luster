<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one run of UpdatesCheck did.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

final class UpdatesRun
{
    /** Read what was due, and every switched-on feature had its turn. */
    public const DONE = 'done';

    /** The deadline came first, or a feature couldn't start: what was read is stored, the rest waits. */
    public const OUT_OF_TIME = 'out_of_time';

    /** Another run holds the run lock: nothing was read or stored. */
    public const STILL_RUNNING = 'still_running';

    /** The run lost its lock partway: it stopped without writing anything more. */
    public const LOCK_LOST = 'lock_lost';

    /** Check Now only: the last check started under 2 minutes ago. */
    public const TOO_SOON = 'too_soon';

    /** Every feature that reads the feeds is switched off: nothing was asked of anyone. */
    public const OFF = 'off';

    /**
     * @param list<UpdatesTurn> $turns     The switched-on features' turns, in order.
     * @param int|null          $startedAt For TOO_SOON and STILL_RUNNING: when the last check started.
     * @param string            $email     What the automatic check's emails did, '' for none.
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?FeedsRun $feeds = null,
        public readonly array $turns = [],
        public readonly ?int $startedAt = null,
        public readonly string $email = '',
    ) {}
}
