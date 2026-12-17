<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Why Clean Up Countries didn't go ahead, in words for the owner.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * Thrown before anything is changed. The message is shown as it is. `previewIsGone` is
 * true when the saved preview can't be used any more, so the page starts over.
 */
final class CountryCleanupRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $previewIsGone = false)
    {
        parent::__construct($message);
    }
}
