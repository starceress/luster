<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportOptions;
use Luster\Import\ImportPreview;
use PHPUnit\Framework\TestCase;

/**
 * The Preview step, through the real template, when Luster couldn't count some rows
 * (an 'unread' row, FanaticallyImportSource::unreadRow()). Its counts show as ?, and
 * the summary cards never claim "Nothing to import" or "None" on numbers that leave
 * those rows out.
 */
final class ImportPreviewUnreadTemplateTest extends TestCase
{
    /** @param list<array<string, mixed>> $rows */
    private function render(array $rows): string
    {
        $base_url    = 'https://luster.test';
        $source      = 'fanatically';
        $source_name = 'Fanatically';
        $error       = '';
        $conn_type   = 'Live connection';
        $conn_host   = 'localhost';
        $conn_db     = 'fan';
        $csrf_token  = 'token';
        // The backup card (unit 7-5b), as ImportController::backupCard() gives it.
        $backup      = ['needed' => 'database', 'why' => 'A database backup is enough.', 'made' => [], 'counting' => null, 'outside' => []];
        $options     = ImportOptions::fromPost(['source' => 'fanatically', 'conflict_strategy' => 'skip', 'import_affiliates' => '1']);
        $preview     = new ImportPreview($rows, 'fanatically_1x', false);

        ob_start();
        try {
            include dirname(__DIR__, 2) . '/templates/admin/import/import-wizard/preview.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private static function unreadAffiliates(): array
    {
        return ['type' => 'Affiliates', 'found' => 0, 'import' => 0, 'skip' => 0, 'unread' => true,
            'warnings' => ["Couldn't check — Luster couldn't read affiliates, so this row has no numbers."]];
    }

    /** The text of the stat card with this label. */
    private static function card(string $html, string $label): string
    {
        $start = strpos($html, '<span class="stat-label">' . $label . '</span>');
        self::assertNotFalse($start, "There's a {$label} card");
        // Up to the next card, or the Preview Summary card after the last one.
        $ends = array_filter([strpos($html, '<div class="stat-card">', $start), strpos($html, '<div class="card">', $start)], 'is_int');
        self::assertNotSame([], $ends);
        return substr($html, $start, min($ends) - $start);
    }

    public function testOnlyUnreadRowsNeverSayThereIsNothingToImport(): void
    {
        $html = $this->render([self::unreadAffiliates()]);

        self::assertStringContainsString("Some counts couldn't be read", self::card($html, 'Found'));
        self::assertStringNotContainsString('Nothing to import', self::card($html, 'Would Import'));
        self::assertStringContainsString('Not counting the rows marked ?', self::card($html, 'Would Import'));
        self::assertStringNotContainsString('>None<', self::card($html, 'Would Skip'));
        self::assertStringContainsString('Not counting the rows marked ?', self::card($html, 'Would Skip'));
        self::assertSame(3, substr_count($html, '<span class="text-dim">?</span>'), "The row's three counts are ?");
        self::assertStringContainsString("plus whatever is in the rows marked ? (Luster couldn't count those)", $html);
    }

    public function testSomeUnreadRowsStillShowTheOthersNumbers(): void
    {
        $html = $this->render([
            ['type' => 'Members', 'found' => 4, 'import' => 3, 'skip' => 1, 'warnings' => []],
            self::unreadAffiliates(),
        ]);

        self::assertStringContainsString('Not counting the rows marked ?', self::card($html, 'Would Import'));
        self::assertStringContainsString('Not counting the rows marked ?', self::card($html, 'Would Skip'));
        self::assertStringContainsString('<strong>3 record(s)</strong>', $html);
    }

    public function testWithEverythingReadTheCardsAreAsBefore(): void
    {
        $html = $this->render([['type' => 'Affiliates', 'found' => 0, 'import' => 0, 'skip' => 0, 'warnings' => []]]);

        self::assertStringContainsString('Rows found in the old data', self::card($html, 'Found'));
        self::assertStringContainsString('Nothing to import', self::card($html, 'Would Import'));
        self::assertStringContainsString('>None<', self::card($html, 'Would Skip'));
        self::assertStringNotContainsString('rows marked ?', $html);
        self::assertStringNotContainsString('<span class="text-dim">?</span>', $html);
    }
}
