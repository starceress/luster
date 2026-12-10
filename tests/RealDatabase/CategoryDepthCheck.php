<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\CategoryRepo;

/**
 * Migration 126 on a real server: categories nested more than one level deep, as an
 * older Luster could leave them, are moved up by the real migration page.
 *
 * - a subcategory of a subcategory, and one a level below that, go under their
 *   top-level category; a subcategory under a top-level one stays where it is;
 * - two categories that are each other's parent, and one whose grandparent is gone,
 *   become top-level; a subcategory whose own parent is gone is left as it is;
 * - every moved category is in the pickers' list again (CategoryRepo::buildIndentedList());
 * - running the page again changes nothing, and nothing is logged.
 */
final class CategoryDepthCheck
{
    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Categories nested too deep: Migration 126');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();

        $id = static function (string $name, ?int $parent) use ($site): int {
            $site->pdo()->prepare('INSERT INTO lstr_categories (name, slug, parent_id, source) VALUES (?, ?, ?, ?)')
                ->execute([$name, strtolower(str_replace(' ', '-', $name)), $parent, 'custom']);
            return (int) $site->pdo()->lastInsertId();
        };
        $top    = $id('Depth Top', null);
        $sub    = $id('Depth Sub', $top);
        $deep   = $id('Depth Deep', $sub);
        $deeper = $id('Depth Deeper', $deep);
        $loopA  = $id('Depth Loop A', null);
        $loopB  = $id('Depth Loop B', $loopA);
        $site->pdo()->prepare('UPDATE lstr_categories SET parent_id = ? WHERE id = ?')->execute([$loopB, $loopA]);
        $gone   = $deeper + 1000;
        $orphan = $id('Depth Orphan', $gone);
        $id('Depth Lost', $orphan);

        $listed = static fn(): array => array_map(static fn(array $c): string => $c['name'], (new CategoryRepo($site->luster()))->buildIndentedList());
        $report->check('before: the pickers miss the categories nested too deep',
            array_values(array_intersect(['Depth Deep', 'Depth Deeper', 'Depth Loop A', 'Depth Loop B', 'Depth Lost'], $listed())) === [],
            implode(', ', $listed()));

        // As on a site updated from before the migration.
        $site->pdo()->prepare('DELETE FROM lstr_migrations WHERE migration_number = ?')->execute([126]);
        $run = $site->runMigrations();
        $report->check('Migration 126 runs with no errors', $run['applied'] >= 1 && $run['errors'] === [],
            "applied {$run['applied']}, errors: " . implode(' | ', $run['errors']));
        $report->check('Migration 126 is recorded', (int) $site->value('SELECT COUNT(*) FROM lstr_migrations WHERE migration_number = ?', [126]) === 1);

        $expected = [
            'Depth Top'    => null,
            'Depth Sub'    => $top,
            'Depth Deep'   => $top,
            'Depth Deeper' => $top,
            'Depth Loop A' => null,
            'Depth Loop B' => null,
            'Depth Orphan' => $gone,
            'Depth Lost'   => null,
        ];
        $parents = static function () use ($site): array {
            $found = [];
            foreach ($site->rows("SELECT name, parent_id FROM lstr_categories WHERE name LIKE ? ORDER BY id", ['Depth %']) as $row) {
                $found[(string) $row['name']] = $row['parent_id'] === null ? null : (int) $row['parent_id'];
            }
            return $found;
        };
        $report->check('each category nested too deep is under its top-level category, or top-level when there is none; the rest stay',
            $parents() === $expected, (string) json_encode($parents()));
        $report->check('the pickers list every moved category again',
            array_values(array_diff(['Depth Deep', 'Depth Deeper', 'Depth Loop A', 'Depth Loop B', 'Depth Lost'], $listed())) === [],
            implode(', ', $listed()));

        $again = $site->runMigrations();
        $report->check('running the page again changes nothing', $again['applied'] === 0 && $again['errors'] === [] && $parents() === $expected,
            "applied {$again['applied']}, errors: " . implode(' | ', $again['errors']));

        FreshInstallCheck::checkNothingWasLogged($report, $site);
        $site->stopWebServer();
    }
}
