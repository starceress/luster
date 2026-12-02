<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one run of reading the network update feeds did.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

final class FeedsRun
{
    /** Everything that was due got its turn (or the page budget ran out). */
    public const DONE = 'done';

    /** The deadline stopped it; what's left carries on next run. */
    public const OUT_OF_TIME = 'out_of_time';

    /** The run lost its lock partway, so it stopped without writing anything more. */
    public const LOCK_LOST = 'lock_lost';

    /** A network that answered and was read. */
    public const READ = 'read';

    /** A network that couldn't be read this run; what it had is kept. */
    public const FAILED = 'failed';

    /** A network with nothing due this run. */
    public const NOTHING_DUE = 'nothing_due';

    /** A network whose turn never came (the deadline, the page budget or a lost lock). */
    public const NOT_REACHED = 'not_reached';

    /**
     * @param array<string, string> $networks  network => READ / FAILED / NOTHING_DUE / NOT_REACHED
     * @param list<StoredPost>      $stored    Every post stored this run, in order.
     */
    public function __construct(
        public readonly string $outcome,
        public readonly array $networks,
        public readonly array $stored,
        public readonly bool $catchingUp,
        public readonly int $requests,
    ) {}

    /**
     * Every network that was due was read, and at least one was (an unfinished
     * catch-up still counts): what "last success" means.
     */
    public function allRead(): bool
    {
        $readOne = false;
        foreach ($this->networks as $state) {
            if ($state === self::FAILED || $state === self::NOT_REACHED) {
                return false;
            }
            $readOne = $readOne || $state === self::READ;
        }

        return $readOne && $this->outcome !== self::LOCK_LOST;
    }
}
