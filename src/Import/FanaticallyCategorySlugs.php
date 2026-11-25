<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The words Fanatically put in its category links (?fan_cat= on the owned page,
 ?category= on the joined page), worked out the way Fanatically did.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Fanatically never saves its category slugs: every owned and joined page works
 * them out again from the category names (show-fanatically-owned.php:119-143,
 * show-fanatically-joined.php:57-81). So the Fanatically import works them out the
 * same way, once, and saves which Luster category each one leads to, for the
 * compatibility bridge to follow an old link.
 *
 * Fanatically's rule, kept exactly:
 *  - the name in lower case, every run of anything but a-z and 0-9 made one '-',
 *    and '-' trimmed from both ends (so 'Café Society' is 'caf-society');
 *  - when two or more categories end up with the same slug, each one that has a
 *    parent gets its parent's slug and a '-' in front. The parent's own slug, not
 *    one with a prefix of its own;
 *  - a slug two categories still share leads to the last one with it, in the
 *    order Fanatically read them: ORDER BY parent_id ASC, name ASC.
 */
final class FanaticallyCategorySlugs
{
    /**
     * Each slug and the Fanatically category it leads to.
     *
     * @param list<array{id: int, name: string, parent_id: int}> $categories Every Fanatically
     *        category, in Fanatically's order (parent_id, then name, as its database sorts them).
     * @return array<string, int> Slug => Fanatically category id.
     */
    public static function slugs(array $categories): array
    {
        $names = [];
        $count = [];
        foreach ($categories as $category) {
            $names[$category['id']] = $category['name'];
            $slug                    = self::slug($category['name']);
            $count[$slug]            = ($count[$slug] ?? 0) + 1;
        }

        $slugs = [];
        foreach ($categories as $category) {
            $slug   = self::slug($category['name']);
            $parent = $category['parent_id'];
            if ($count[$slug] > 1 && $parent > 0 && isset($names[$parent])) {
                $slug = self::slug($names[$parent]) . '-' . $slug;
            }
            $slugs[$slug] = $category['id'];
        }

        return $slugs;
    }

    /** One name's slug, without the parent rule (show-fanatically-owned.php:120-124). */
    public static function slug(string $name): string
    {
        $slug = strtolower($name);
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);

        return trim($slug, '-');
    }

    /**
     * What a slug is saved under in lstr_import_records: its SHA-256, so a slug
     * from a long name (and its parent's) still fits the 100-character column.
     * The bridge looks an old link up the same way.
     */
    public static function recordId(string $slug): string
    {
        return hash('sha256', $slug);
    }
}
