<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One import step's pictures: how many were copied, already there, kept or
 replaced, and why each one that wasn't copied wasn't. Becomes the step's image
 row on the import results.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * What happened to one import step's pictures, for its image row (ImportResult).
 *
 *  - copied:   files stored and kept: a new record's picture, a missing one filled
 *              in, or one replacing a different picture (replaced names those).
 *  - already:  Luster's file has the same bytes as Fanatically's, so nothing was stored.
 *  - kept:     Keep existing left a picture Luster already has as it is.
 *  - notCopied, with a reason line each in missing.
 *
 * A file stored for a record that then wasn't saved stops counting as copied
 * (unstore()), and counts as not copied instead.
 */
final class PictureTally
{
    public int $copied = 0;
    public int $notCopied = 0;
    public int $already = 0;
    public int $kept = 0;

    /** @var list<string> "{label}: {reason}" for each picture not copied. */
    public array $missing = [];

    /** @var list<string> Problems worth a red line on the results (a file kept that may be unused). */
    public array $errors = [];

    /** @var list<string> Each record whose different picture was replaced. */
    private array $replaced = [];

    /** @var array<string, array{label: string, replacing: bool}> Files stored this run, by name. */
    private array $stored = [];

    public function stored(string $file, string $label, bool $replacing): void
    {
        $this->copied++;
        $this->stored[$file] = ['label' => $label, 'replacing' => $replacing];
        if ($replacing) {
            $this->replaced[] = $label;
        }
    }

    public function notCopied(string $label, string $reason): void
    {
        $this->notCopied++;
        $this->missing[] = "{$label}: {$reason}";
    }

    /** A file stored this run whose record wasn't saved: it's no longer copied. */
    public function unstore(string $file, string $reason): void
    {
        $was = $this->stored[$file] ?? null;
        if ($was === null) {
            return;
        }
        unset($this->stored[$file]);
        $this->copied--;
        if ($was['replacing']) {
            $at = array_search($was['label'], $this->replaced, true);
            if ($at !== false) {
                array_splice($this->replaced, (int) $at, 1);
            }
        }
        $this->notCopied($was['label'], $reason);
    }

    /**
     * The step's image row: copied and skipped (not copied) as every importer's rows
     * have them, plus already, kept and replaced_images.
     *
     * @return array{copied: int, skipped: int, errors: list<string>, missing_images: list<string>, missing_advice: string, already: int, kept: int, replaced_images: list<string>}
     */
    public function row(string $advice): array
    {
        return [
            'copied'          => $this->copied,
            'skipped'         => $this->notCopied,
            'errors'          => $this->errors,
            'missing_images'  => $this->missing,
            'missing_advice'  => $advice,
            'already'         => $this->already,
            'kept'            => $this->kept,
            'replaced_images' => $this->replaced,
        ];
    }

    /**
     * Whether an image row has anything to show.
     *
     * @param array<string, mixed> $row
     */
    public static function worthShowing(array $row): bool
    {
        return (int) ($row['copied'] ?? 0) + (int) ($row['skipped'] ?? 0) + (int) ($row['already'] ?? 0) + (int) ($row['kept'] ?? 0) > 0
            || ($row['errors'] ?? []) !== [];
    }
}
