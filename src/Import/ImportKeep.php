<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One import's keep, held by this request (ImportKeeps).
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * A keep this request holds the lock of, exclusively or shared, with its record as it
 * was read (or last written) while held. Let go of it with release(), once; letting go
 * twice does nothing.
 */
final class ImportKeep
{
    /** @var resource|null */
    private mixed $lock;

    /**
     * @param resource             $lock
     * @param array<string, mixed> $record
     */
    public function __construct(
        public readonly string $handle,
        mixed $lock,
        private array $record,
        public readonly bool $exclusive,
    ) {
        $this->lock = $lock;
    }

    /** @return array<string, mixed> */
    public function record(): array
    {
        return $this->record;
    }

    public function held(): bool
    {
        return $this->lock !== null;
    }

    /** @param array<string, mixed> $record what ImportKeeps just wrote */
    public function changed(array $record): void
    {
        $this->record = $record;
    }

    public function release(): void
    {
        if ($this->lock !== null) {
            ImportKeeps::unlock($this->lock);
            $this->lock = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
