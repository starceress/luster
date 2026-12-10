<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The line a template or email save leaves for the page it goes back to: which of the
 boxes just saved have a Problem or a Check, each with a link that opens its Check
 panel. A save never waits on it or fails because of it.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Core\Database;
use Luster\Core\Session;

final class AfterSave
{
    /** Where the line waits in the session until the next admin page takes it (AdminController::adminLayout()). */
    public const FLASH = 'lstr_flash_template_check';

    /**
     * Checks what was just saved and keeps the line for the page at $back. A check that
     * fails leaves no line, and a note in the error log: the save is done either way.
     *
     * @param string $form which form was saved, so a page with more than one shows the
     *                     line at that form, where the save lands
     *                     (templates/admin/_template-check-flash.php)
     * @param string $noun 'template' or 'email', for the line
     * @param string $back the address the save goes back to
     * @param callable(): list<array{0: string, 1: string, 2: CheckReport|EmailReport|null, 3?: array{0: string, 1: int, 2: string}}> $checks
     *        each saved box's name, its box's id on the page, what its check found, and the
     *        template its findings are marked "on purpose" in (TemplateCheckDismissals)
     * @param Database|null $db where those marks are read, which leaves them out
     */
    public static function remember(Session $session, string $form, string $noun, string $back, callable $checks, ?Database $db = null): void
    {
        $session->remove(self::FLASH);
        try {
            $dismissed = $db === null ? [] : (new TemplateCheckDismissals($db))->all();
            $line      = self::line($noun, $back, $checks(), $dismissed);
        } catch (\Throwable $e) {
            error_log('[Luster] Checking the saved ' . $noun . 's failed: ' . $e->getMessage());
            return;
        }
        if ($line !== null) {
            $session->set(self::FLASH, ['form' => $form] + $line);
        }
    }

    /**
     * The boxes this save changed, by key, with their new text: every key of $new that
     * has text, and text that isn't what $old had. A box emptied hands on to another
     * template, which is that template's to check.
     *
     * @param array<string, ?string> $old
     * @param array<string, ?string> $new
     * @return array<string, string>
     */
    public static function changed(array $old, array $new): array
    {
        $changed = [];
        foreach ($new as $key => $text) {
            if ($text !== null && $text !== '' && $text !== ($old[$key] ?? null)) {
                $changed[$key] = $text;
            }
        }
        return $changed;
    }

    /**
     * The line, or null when nothing just saved has a Problem or a Check of its own.
     * Only what's in the box counts: a finding in the template it hands on to is that
     * template's.
     *
     * @param list<array{0: string, 1: string, 2: CheckReport|EmailReport|null, 3?: array{0: string, 1: int, 2: string}}> $checked
     * @param array<string, true> $dismissed the findings marked "on purpose", which don't count
     * @return array{lead: string, items: list<array{label: string, box: string, url: string, problems: int, checks: int}>}|null
     */
    public static function line(string $noun, string $back, array $checked, array $dismissed = []): ?array
    {
        $items = [];
        foreach ($checked as $item) {
            [$label, $box, $report] = $item;
            $counts = self::counts($report, $item[3] ?? null, $dismissed);
            if ($counts[Finding::PROBLEM] + $counts[Finding::CHECK] > 0) {
                $items[] = [
                    'label'    => $label,
                    'box'      => $box,
                    'url'      => self::url($back, $box),
                    'problems' => $counts[Finding::PROBLEM],
                    'checks'   => $counts[Finding::CHECK],
                ];
            }
        }
        if ($items === []) {
            return null;
        }
        $lead = count($items) === 1
            ? sprintf('1 %s has something to look at:', $noun)
            : sprintf('%d %ss have something to look at:', count($items), $noun);
        return ['lead' => $lead, 'items' => $items];
    }

    /**
     * A report's own Problems and Checks: what's in the box, not in the template it hands
     * on to. Tips don't count, and neither does a finding marked "on purpose" in $template.
     *
     * @param array{0: string, 1: int, 2: string}|null $template
     * @param array<string, true> $dismissed
     * @return array{problem: int, check: int}
     */
    public static function counts(CheckReport|EmailReport|null $report, ?array $template = null, array $dismissed = []): array
    {
        $findings = match (true) {
            $report instanceof EmailReport => [...$report->subject, ...$report->body],
            $report instanceof CheckReport => $report->findings,
            default                        => [],
        };
        $counts = [Finding::PROBLEM => 0, Finding::CHECK => 0];
        foreach ($findings as $finding) {
            if ($finding->source === Finding::IN_BOX && isset($counts[$finding->level])
                && ($template === null || !TemplateCheckDismissals::marks($finding, $template, $dismissed))) {
                $counts[$finding->level]++;
            }
        }
        return $counts;
    }

    /** $back with check=<box> in its query, which opens that box's Check panel when the page loads. */
    public static function url(string $back, string $box): string
    {
        $hash = '';
        $at   = strpos($back, '#');
        if ($at !== false) {
            $hash = substr($back, $at);
            $back = substr($back, 0, $at);
        }
        return $back . (str_contains($back, '?') ? '&' : '?') . 'check=' . rawurlencode($box) . $hash;
    }
}
