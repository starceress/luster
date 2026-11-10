<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

/**
 * Prints what passed and what failed while the check runs, then lists every
 * failure together at the very end, where it's easy to find.
 */
final class Report
{
    private int $passed = 0;

    /** @var list<string> */
    private array $failures = [];

    private string $section = '';

    public function section(string $title): void
    {
        $this->section = $title;
        echo PHP_EOL . '== ' . $title . PHP_EOL;
    }

    public function note(string $text): void
    {
        echo '   note: ' . $text . PHP_EOL;
    }

    /** Prints one result. Returns whether it passed, so a check can stop early. */
    public function check(string $what, bool $passed, string $detail = ''): bool
    {
        if ($passed) {
            $this->passed++;
            echo '   ok    ' . $what . PHP_EOL;
            return true;
        }

        return $this->fail($what, $detail);
    }

    /** For long lists, like every admin page: a pass is counted but gets no line of its own. */
    public function checkQuietly(string $what, bool $passed, string $detail = ''): bool
    {
        if ($passed) {
            $this->passed++;
            return true;
        }

        return $this->fail($what, $detail);
    }

    public function fail(string $what, string $detail = ''): bool
    {
        $line = $what . ($detail !== '' ? ' -- ' . $detail : '');
        $this->failures[] = '[' . $this->section . '] ' . $line;
        echo '   FAIL  ' . $line . PHP_EOL;

        return false;
    }

    /** Prints the totals and returns the exit code: 0 when everything passed, 1 when not. */
    public function finish(): int
    {
        echo PHP_EOL . str_repeat('=', 60) . PHP_EOL;
        echo 'Passed: ' . $this->passed . PHP_EOL;
        echo 'Failed: ' . count($this->failures) . PHP_EOL;

        foreach ($this->failures as $failure) {
            echo '  - ' . $failure . PHP_EOL;

            // GitHub shows lines like this on the run's summary page.
            if (getenv('GITHUB_ACTIONS') === 'true') {
                echo '::error::' . str_replace(["\r", "\n"], ' ', $failure) . PHP_EOL;
            }
        }

        return $this->failures === [] ? 0 : 1;
    }
}
