<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\StatsChart;
use PHPUnit\Framework\TestCase;

/**
 * Extended Stats, unit E3: the server-drawn SVG charts (Support\StatsChart), read back
 * as XML so the tests look at elements and attributes, not string fragments.
 */
final class StatsChartTest extends TestCase
{
    public function testColumnsDrawABarPerNonZeroMonthOnARoundScale(): void
    {
        $svg = self::plot(StatsChart::columns([
            ['label' => 'Jan 2026', 'value' => 10],
            ['label' => 'Feb 2026', 'value' => 0],
            ['label' => 'Mar 2026', 'value' => 23],
        ], ['Jan', 'Feb', 'Mar'], 'Members who joined each month.'));

        self::assertSame('img', (string) $svg['role']);
        self::assertSame('Members who joined each month.', (string) $svg['aria-label']);
        $bars = $svg->xpath('.//*[@class="stats-chart-bar"]');
        self::assertCount(2, $bars, 'a month with nothing has no bar, but keeps its place');
        self::assertSame((float) StatsChart::PLOT_HEIGHT, (float) $bars[0]['y'] + (float) $bars[0]['height'], 'bars stand on the baseline');
        self::assertSame(round(10 / 30 * 160, 1), (float) $bars[0]['height'], '23 makes a scale of 0-30');
        self::assertSame(['Jan 2026: 10', 'Feb 2026: 0', 'Mar 2026: 23'], self::titles($svg), 'every month has its tooltip');
        self::assertSame(['Jan', 'Feb', 'Mar'], self::texts($svg, 'stats-chart-tick'));
        self::assertStringEndsWith('%', (string) $bars[0]['x'], 'widths are shares of the chart, so it stretches');
    }

    public function testTheAxisHasRoundSteps(): void
    {
        $html = StatsChart::columns([['label' => 'Jan', 'value' => 84]], [''], 'x');

        preg_match('#<svg class="stats-chart-axis"[^>]*>(.*?)</svg>#s', $html, $axis);
        preg_match_all('#>([0-9,]+)</text>#', $axis[1], $ticks);
        self::assertSame(['0', '50', '100'], $ticks[1]);
        self::assertStringContainsString('aria-hidden="true"', $html, 'the axis is decoration: the table has the numbers');
    }

    public function testNothingToShowDrawsAnEmptyPlotNotAnError(): void
    {
        $svg = self::plot(StatsChart::columns([], [], 'Nothing yet.'));
        self::assertSame([], $svg->xpath('.//*[@class="stats-chart-bar"]'));

        $line = self::plot(StatsChart::line([['label' => 'Jan', 'value' => 0]], ['Jan'], 'One month.'));
        self::assertSame([], $line->xpath('.//*[@class="stats-chart-line"]'), 'one month: no segment');
        self::assertCount(1, $line->xpath('.//*[@class="stats-chart-dot"]'));

        $rows = self::xml(StatsChart::rows([], 'Nothing.'));
        self::assertSame([], $rows->xpath('.//*[@class="stats-chart-bar"]'));
    }

    public function testTheLineJoinsEveryMonthAndMarksTheLast(): void
    {
        $svg = self::plot(StatsChart::line([
            ['label' => 'Jan', 'value' => 28],
            ['label' => 'Feb', 'value' => 51],
            ['label' => 'Mar (so far)', 'value' => 55],
        ], ['Jan', 'Feb', 'Mar'], 'Total members.'));

        $segments = $svg->xpath('.//*[@class="stats-chart-line"]');
        self::assertCount(2, $segments);
        self::assertSame((string) $segments[0]['x2'], (string) $segments[1]['x1'], 'joined up');
        $dot = $svg->xpath('.//*[@class="stats-chart-dot"]');
        self::assertCount(1, $dot);
        self::assertSame((string) $segments[1]['x2'], (string) $dot[0]['cx']);
        self::assertSame(['Jan: 28', 'Feb: 51', 'Mar (so far): 55'], self::titles($svg));
    }

    /** The line, its dot, the gridlines and the month labels never take the hover from the month under them. */
    public function testOnlyTheMonthsTakeThePointer(): void
    {
        $svg = self::plot(StatsChart::line([['label' => 'Jan', 'value' => 1], ['label' => 'Feb', 'value' => 2]], ['Jan', 'Feb'], 'x'));

        foreach (['stats-chart-line', 'stats-chart-dot', 'stats-chart-grid', 'stats-chart-tick'] as $class) {
            $marks = $svg->xpath('.//*[contains(concat(" ", @class, " "), " ' . $class . ' ")]');
            self::assertNotSame([], $marks, $class);
            foreach ($marks as $mark) {
                self::assertSame('none', (string) $mark['pointer-events'], $class);
            }
        }
        foreach ($svg->xpath('.//*[@class="stats-chart-hit"]') as $hit) {
            self::assertSame('', (string) $hit['pointer-events'], 'the months take it');
        }
    }

    /** Labels are whole: admin.css cuts them with "..." to the width there is, so wide letters fit too. */
    public function testRowsAreLabelledWithTheirBarsAndNumbers(): void
    {
        $long = str_repeat('美少女戦士セーラームーン', 4);
        $rows = self::xml(StatsChart::rows([
            ['label' => 'United States', 'value' => 59],
            ['label' => $long, 'value' => 5],
            ['label' => 'Nowhere', 'value' => 0],
        ], 'Members by country.'));

        self::assertSame('img', (string) $rows['role']);
        self::assertSame('Members by country.', (string) $rows['aria-label']);
        self::assertSame(['United States', $long, 'Nowhere'], self::texts($rows, 'stats-chart-label'), 'whole, as written');
        self::assertSame(['59', '5', '0'], self::texts($rows, 'stats-chart-value'));
        $bars = $rows->xpath('.//*[@class="stats-chart-bar"]');
        self::assertCount(2, $bars, 'no bar for 0');
        self::assertSame(['100%', '8.475%'], array_map(static fn($b): string => (string) $b['width'], $bars), 'shares of the largest');
        self::assertSame(['United States: 59', $long . ': 5', 'Nowhere: 0'], array_map('strval', $rows->xpath('.//*[@class="stats-chart-row"]/@title')));
        foreach ($rows->xpath('.//*[@class="stats-chart-track"]') as $track) {
            self::assertSame('true', (string) $track['aria-hidden']);
        }
    }

    /**
     * Every row's number takes the same width, so every track (and the share of it a bar
     * fills) is the same length: "1,000" mustn't get a shorter track than "999".
     */
    public function testEveryRowsNumberTakesTheSameWidth(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/admin.css');
        self::assertSame(1, preg_match('/^\.stats-chart-value \{([^}]*)\}/m', $css, $rule));
        self::assertMatchesRegularExpression('/(^|;)\s*flex:\s*none\s*;/', $rule[1]);
        self::assertMatchesRegularExpression('/(^|;)\s*width:\s*\d+ch\s*;/', $rule[1], 'a fixed width, not the width of its own digits');
        self::assertMatchesRegularExpression('/(^|;)\s*font-variant-numeric:\s*tabular-nums\s*;/', $rule[1]);
    }

    public function testEverythingWrittenIsEscaped(): void
    {
        $html = StatsChart::rows([['label' => '<b>Moon & "Co"</b>', 'value' => 1]], 'About <script>');
        $html .= StatsChart::columns([['label' => '<i>Jan</i>', 'value' => 1]], ['<i>J</i>'], '"quoted"');

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;b&gt;Moon &amp; &quot;Co&quot;&lt;/b&gt;', $html);
        self::assertStringContainsString('aria-label="&quot;quoted&quot;"', $html);
    }

    /** @return array<string, array{0: int, 1: list<int>}> */
    public static function scales(): array
    {
        return [
            'nothing'  => [0, [0]],
            'one'      => [1, [0, 1]],
            'four'     => [4, [0, 1, 2, 3, 4]],
            'five'     => [5, [0, 2, 4, 6]],
            'twenty-three' => [23, [0, 10, 20, 30]],
            'a hundred' => [100, [0, 50, 100]],
            'big'      => [1234, [0, 500, 1000, 1500]],
        ];
    }

    /** @param list<int> $grid */
    #[\PHPUnit\Framework\Attributes\DataProvider('scales')]
    public function testScales(int $max, array $grid): void
    {
        self::assertSame([end($grid), $grid], StatsChart::scale($max));
    }

    public function testAYearOfMonthLabelsMarksEverySecondOneForPhones(): void
    {
        $months = array_map(static fn(int $m): string => sprintf('2026-%02d', $m), range(1, 12));
        $points = array_map(static fn(string $ym): array => ['label' => $ym, 'value' => 1], $months);
        $svg    = self::plot(StatsChart::columns($points, StatsChart::monthTicks($months), 'x'));

        $alt = array_map('strval', $svg->xpath('.//*[@class="stats-chart-tick stats-chart-tick--alt"]'));
        self::assertSame(['Feb', 'Apr', 'Jun', 'Aug', 'Oct', 'Dec'], $alt, 'admin.css hides these on a phone');
        self::assertSame(['Jan', 'Mar', 'May', 'Jul', 'Sep', 'Nov'], self::texts($svg, 'stats-chart-tick'));
    }

    public function testMonthLabelsNeverCrowd(): void
    {
        self::assertSame(['Dec', 'Jan', 'Feb'], StatsChart::monthTicks(['2025-12', '2026-01', '2026-02']));

        $months = [];
        foreach (range(2001, 2026) as $year) {
            foreach (range(1, 12) as $month) {
                $months[] = sprintf('%04d-%02d', $year, $month);
            }
        }
        $ticks = array_values(array_filter(StatsChart::monthTicks($months)));
        self::assertLessThanOrEqual(8, count($ticks));
        self::assertSame('2001', $ticks[0]);

        $two = StatsChart::monthTicks(array_slice($months, -24));
        self::assertSame(['2025', '2026'], array_values(array_filter($two)), '24 months: each January, by its year');
    }

    // -----------------------------------------------------------------------

    /** A whole chart's markup, parsed. */
    private static function xml(string $html): \SimpleXMLElement
    {
        $xml = simplexml_load_string($html);
        self::assertNotFalse($xml, 'well-formed');

        return $xml;
    }

    /** The chart's plot <svg>, parsed. */
    private static function plot(string $html): \SimpleXMLElement
    {
        self::assertSame(1, preg_match('#<svg class="stats-chart-plot".*?</svg>#s', $html, $m));
        $svg = simplexml_load_string($m[0]);
        self::assertNotFalse($svg, 'well-formed');

        return $svg;
    }

    /** @return list<string> */
    private static function titles(\SimpleXMLElement $svg): array
    {
        return array_map('strval', $svg->xpath('.//title'));
    }

    /** @return list<string> */
    private static function texts(\SimpleXMLElement $svg, string $class): array
    {
        return array_map('strval', $svg->xpath('.//*[@class="' . $class . '"]'));
    }
}
