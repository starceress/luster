<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Statistics page's charts, drawn on the server as inline SVG: no chart
 library, no JavaScript, nothing loaded from outside. A picture of the table
 under it, which holds every number.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\View;

/**
 * Three kinds: columns (one bar per month), a line (the running total, month by
 * month) and rows (horizontal bars, labelled above them, their text plain HTML).
 *
 * Each chart is one role="img" (the plot <svg>, or the rows' <div>) with an aria-label
 * that says what it shows in a sentence; screen readers read the table under it
 * instead of the marks. Each month or row has the browser's own tooltip on hover (a
 * <title>, or a title attribute); the line, its dot, the gridlines and the labels let
 * the pointer through to the month under them (pointer-events="none").
 *
 * Widths are percentages of the chart and everything else is pixels, so a chart
 * stretches to the card at any width while its text stays the same size. Colours
 * come from admin.css's .stats-chart rules, which use the skin's own variables.
 */
final class StatsChart
{
    /** The plot's height in columns() and line(), and the room under it for month labels. */
    public const PLOT_HEIGHT  = 160;
    public const LABEL_HEIGHT = 22;

    /** Room above the plot, so the top gridline and its number aren't on the edge. */
    public const TOP = 8;

    /**
     * One bar per point, from 0 up.
     *
     * @param list<array{label: string, value: int}> $points  label: the full name ("Mar 2026")
     * @param list<string>                            $ticks   one short label per point ('' = none)
     */
    public static function columns(array $points, array $ticks, string $summary): string
    {
        [$max, $grid] = self::scale(max([0, ...array_column($points, 'value')]));
        $n     = max(1, count($points));
        $slot  = 100 / $n;
        $width = $slot * 0.62;

        $marks = '';
        foreach ($points as $i => $point) {
            $h = $max > 0 ? round($point['value'] / $max * self::PLOT_HEIGHT, 1) : 0.0;
            $x = self::pct($i * $slot + ($slot - $width) / 2);
            $marks .= '<g class="stats-chart-mark"><title>' . View::e($point['label'] . ': ' . number_format($point['value'])) . '</title>'
                . '<rect class="stats-chart-hit" x="' . self::pct($i * $slot) . '" y="0" width="' . self::pct($slot) . '" height="' . self::PLOT_HEIGHT . '"/>'
                . ($h > 0 ? '<rect class="stats-chart-bar" x="' . $x . '" y="' . (self::PLOT_HEIGHT - $h) . '" width="' . self::pct($width) . '" height="' . $h . '" rx="2"/>' : '')
                . '</g>';
        }

        return self::frame($grid, $max, self::gridLines($grid, $max) . $marks . self::ticks($ticks, $slot), $summary);
    }

    /**
     * A line through the points, with a dot on the last one.
     *
     * @param list<array{label: string, value: int}> $points
     * @param list<string>                            $ticks
     */
    public static function line(array $points, array $ticks, string $summary): string
    {
        $values = array_column($points, 'value');
        [$max, $grid] = self::scale(max([0, ...$values]));
        $n    = max(1, count($points));
        $slot = 100 / $n;
        $y    = static fn(int $v): float => $max > 0 ? round(self::PLOT_HEIGHT - $v / $max * self::PLOT_HEIGHT, 1) : (float) self::PLOT_HEIGHT;
        $x    = static fn(int $i): string => self::pct($i * $slot + $slot / 2);

        // Hover areas first, so a highlighted month sits behind the line, not over it.
        $hits     = '';
        $segments = '';
        foreach ($points as $i => $point) {
            $hits .= '<g class="stats-chart-mark"><title>' . View::e($point['label'] . ': ' . number_format($point['value'])) . '</title>'
                . '<rect class="stats-chart-hit" x="' . self::pct($i * $slot) . '" y="0" width="' . self::pct($slot) . '" height="' . self::PLOT_HEIGHT . '"/></g>';
            if ($i > 0) {
                $segments .= '<line class="stats-chart-line" pointer-events="none" x1="' . $x($i - 1) . '" y1="' . $y($points[$i - 1]['value']) . '" x2="' . $x($i) . '" y2="' . $y($point['value']) . '"/>';
            }
        }
        $last = count($points) - 1;
        $dot  = $last >= 0 ? '<circle class="stats-chart-dot" pointer-events="none" cx="' . $x($last) . '" cy="' . $y($points[$last]['value']) . '" r="4"/>' : '';

        return self::frame($grid, $max, self::gridLines($grid, $max) . $hits . $segments . $dot . self::ticks($ticks, $slot), $summary);
    }

    /**
     * Horizontal bars, in the order given: each row its label, then its bar and its
     * number. The label is plain text the browser cuts with "..." to the width there
     * is (admin.css), however wide its letters; the row's tooltip and the table keep it
     * whole. Each bar is a small SVG whose width is the row's share of the largest.
     *
     * @param list<array{label: string, value: int}> $rows
     */
    public static function rows(array $rows, string $summary): string
    {
        $max = max([0, ...array_column($rows, 'value')]);

        $out = '';
        foreach ($rows as $row) {
            $share = $max > 0 ? $row['value'] / $max * 100 : 0.0;
            $out  .= '<div class="stats-chart-row" title="' . View::e($row['label'] . ': ' . number_format($row['value'])) . '">'
                . '<span class="stats-chart-label">' . View::e($row['label']) . '</span>'
                . '<span class="stats-chart-row-line">'
                . '<svg class="stats-chart-track" aria-hidden="true" focusable="false" width="100%" height="10">'
                . ($share > 0 ? '<rect class="stats-chart-bar" x="0" y="0" width="' . self::pct($share) . '" height="10" rx="2"/>' : '')
                . '</svg>'
                . '<span class="stats-chart-value">' . View::e(number_format($row['value'])) . '</span>'
                . '</span></div>';
        }

        return '<div class="stats-chart stats-chart--rows" role="img" aria-label="' . View::e($summary) . '">' . $out . '</div>';
    }

    /**
     * Month labels for the axis: every month's short name for up to a year, otherwise
     * each January's year (or every second, third ... when there are many), so they
     * never crowd.
     *
     * @param list<string> $months 'YYYY-MM'
     * @return list<string>
     */
    public static function monthTicks(array $months): array
    {
        if (count($months) <= 12) {
            return array_map(static fn(string $ym): string => date('M', (int) mktime(0, 0, 0, (int) substr($ym, 5, 2), 1, (int) substr($ym, 0, 4))), $months);
        }
        $januaries = count(array_filter($months, static fn(string $ym): bool => substr($ym, 5, 2) === '01'));
        $every     = max(1, (int) ceil($januaries / 8));
        $ticks     = [];
        $nth       = 0;
        foreach ($months as $ym) {
            $ticks[] = substr($ym, 5, 2) === '01' && $nth++ % $every === 0 ? substr($ym, 0, 4) : '';
        }

        return $ticks;
    }

    /**
     * The top of the scale and the gridlines: the smallest step of 1, 2 or 5 times a
     * power of ten that covers $max in at most 4 steps (whole numbers: counts aren't
     * halves), and the top as the first step at or above $max.
     *
     * @return array{0: int, 1: list<int>}
     */
    public static function scale(int $max): array
    {
        if ($max <= 0) {
            return [0, [0]];
        }
        for ($power = 1; ; $power *= 10) {
            foreach ([1, 2, 5] as $m) {
                if ($power * $m * 4 >= $max) {
                    $step = $power * $m;
                    $top  = (int) ceil($max / $step) * $step;

                    return [$top, range(0, $top, $step)];
                }
            }
        }
    }

    // -----------------------------------------------------------------------

    /** @param list<int> $grid */
    private static function frame(array $grid, int $max, string $plot, string $summary): string
    {
        $height = self::TOP + self::PLOT_HEIGHT + self::LABEL_HEIGHT;
        $axis   = '';
        foreach ($grid as $value) {
            $y     = $max > 0 ? round(self::PLOT_HEIGHT - $value / $max * self::PLOT_HEIGHT, 1) : self::PLOT_HEIGHT;
            $axis .= '<text class="stats-chart-tick" x="100%" dx="-6" y="' . $y . '" dy="4" text-anchor="end">' . View::e(number_format($value)) . '</text>';
        }

        return '<div class="stats-chart">'
            . '<svg class="stats-chart-axis" aria-hidden="true" focusable="false" width="44" height="' . $height . '"><g transform="translate(0 ' . self::TOP . ')">' . $axis . '</g></svg>'
            . '<svg class="stats-chart-plot" role="img" aria-label="' . View::e($summary) . '" width="100%" height="' . $height . '"><g transform="translate(0 ' . self::TOP . ')">' . $plot . '</g></svg>'
            . '</div>';
    }

    /** @param list<int> $grid */
    private static function gridLines(array $grid, int $max): string
    {
        $lines = '';
        foreach ($grid as $value) {
            $y      = $max > 0 ? round(self::PLOT_HEIGHT - $value / $max * self::PLOT_HEIGHT, 1) : self::PLOT_HEIGHT;
            $lines .= '<line class="stats-chart-grid' . ($value === 0 ? ' stats-chart-grid--base' : '') . '" pointer-events="none" x1="0" x2="100%" y1="' . $y . '" y2="' . $y . '"/>';
        }

        return $lines;
    }

    /**
     * The month labels under the plot. With more than six, every second one is marked
     * --alt, which admin.css hides on a phone, where twelve don't fit.
     *
     * @param list<string> $ticks
     */
    private static function ticks(array $ticks, float $slot): string
    {
        $many  = count(array_filter($ticks, static fn(string $t): bool => $t !== '')) > 6;
        $shown = 0;
        $out   = '';
        foreach ($ticks as $i => $tick) {
            if ($tick !== '') {
                $alt  = $many && $shown++ % 2 === 1 ? ' stats-chart-tick--alt' : '';
                $out .= '<text class="stats-chart-tick' . $alt . '" pointer-events="none" x="' . self::pct($i * $slot + $slot / 2) . '" y="' . (self::PLOT_HEIGHT + 16) . '" text-anchor="middle">' . View::e($tick) . '</text>';
            }
        }

        return $out;
    }

    private static function pct(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') . '%';
    }
}
