<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where each part of a cut-down copy of a template came from.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * TemplateChecker checks some templates more than once: as the renderer has them once
 * the conditions it settles first are filled in, and again with a block taken out
 * that opens up a comment. Each copy is the template with pieces cut out, so every
 * offset in it is an offset in the template as written; this says which.
 */
final class OffsetMap
{
    /**
     * @param list<array{0: int, 1: int, 2: int}> $segments [start here, start in the template, length],
     *                                                    in order both ways
     */
    private function __construct(
        private readonly array $segments,
    ) {}

    /** The map of a text that isn't cut at all. */
    public static function identity(int $length): self
    {
        return new self($length > 0 ? [[0, 0, $length]] : []);
    }

    /** Where an offset here is in the template as written. */
    public function toSource(int $offset): int
    {
        $segment = self::find($this->segments, 0, $offset);
        if ($segment === null) {
            return $offset;
        }
        return $segment[1] + ($offset - $segment[0]);
    }

    /** Whether the byte at this offset in the template as written is still here. */
    public function keeps(int $sourceOffset): bool
    {
        $segment = self::find($this->segments, 1, $sourceOffset);
        return $segment !== null && $sourceOffset < $segment[1] + $segment[2];
    }

    /**
     * This text without the given ranges, and its map to the same template.
     *
     * @param list<array{0: int, 1: int}> $cuts [start, end) here, in any order; they may overlap
     * @return array{0: string, 1: self}
     */
    public function cut(string $text, array $cuts): array
    {
        usort($cuts, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $kept = [];
        $pos  = 0;
        foreach ($cuts as [$start, $end]) {
            if ($start > $pos) {
                $kept[] = [$pos, $start];
            }
            $pos = max($pos, $end);
        }
        if ($pos < strlen($text)) {
            $kept[] = [$pos, strlen($text)];
        }

        $result   = '';
        $segments = [];
        foreach ($kept as [$start, $end]) {
            foreach ($this->pieces($start, $end) as [$from, $to, $source]) {
                $here = strlen($result) + ($from - $start);
                $last = count($segments) - 1;
                if ($last >= 0 && $segments[$last][0] + $segments[$last][2] === $here && $segments[$last][1] + $segments[$last][2] === $source) {
                    $segments[$last][2] += $to - $from;
                } else {
                    $segments[] = [$here, $source, $to - $from];
                }
            }
            $result .= substr($text, $start, $end - $start);
        }
        return [$result, new self($segments)];
    }

    /**
     * The parts of [start, end) here, each as [from, to, where from starts in the template].
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private function pieces(int $start, int $end): array
    {
        $pieces = [];
        $index  = self::findIndex($this->segments, 0, $start);
        for ($i = max(0, $index); $i < count($this->segments) && $this->segments[$i][0] < $end; $i++) {
            [$here, $source, $length] = $this->segments[$i];
            $from = max($start, $here);
            $to   = min($end, $here + $length);
            if ($from < $to) {
                $pieces[] = [$from, $to, $source + ($from - $here)];
            }
        }
        return $pieces;
    }

    /**
     * The segment whose start (by column: 0 here, 1 in the template) is the last at or
     * before $offset, or null.
     *
     * @param list<array{0: int, 1: int, 2: int}> $segments
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function find(array $segments, int $column, int $offset): ?array
    {
        $index = self::findIndex($segments, $column, $offset);
        return $index >= 0 ? $segments[$index] : null;
    }

    /** @param list<array{0: int, 1: int, 2: int}> $segments */
    private static function findIndex(array $segments, int $column, int $offset): int
    {
        $low  = 0;
        $high = count($segments) - 1;
        $hit  = -1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if ($segments[$mid][$column] <= $offset) {
                $hit = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }
        return $hit;
    }
}
