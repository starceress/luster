<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A feature that works from the networks' update posts once a check has read them.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * One of the features UpdatesCheck reads the feeds for (the Wishlist Watcher is one).
 * Installed is enough to be asked about the tables it keeps; it only gets a turn in a
 * run while it's switched on.
 */
interface UpdatesListener
{
    /**
     * The tables whose rows point at stored mentions, as [table, column] pairs. The
     * clean-up keeps those mentions whether or not the feature is on now.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function references(): array;

    /**
     * Its part of the run that holds the run lock now, with its settings read fresh:
     * null while it's switched off (it then gets nothing from this run).
     */
    public function begin(): ?UpdatesTurn;
}
