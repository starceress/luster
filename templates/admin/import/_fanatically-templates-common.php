<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What the Fanatically template import's preview and its report share: how a
 path, a place and a file's state are said, each line's row (a part's own
 fields over its file's), and the lines with no place of their own, by group
 (TemplateRescueGroups). Needs $base_url, $upload, $rows, $rejected and $lines.
*/
use Luster\Core\View;
use Luster\Import\FanaticallyStockTemplates;
use Luster\Import\TemplateRescueGroups;
use Luster\Import\ZipTemplateReader;

$b    = rtrim(View::e($base_url), '/');
// Every download names this upload, so it still gives this page's files after another ZIP is uploaded.
$download = $b . '/admin/import/fanatically/templates/download?upload=' . View::e($upload ?? '');

// A long path keeps its start and its file name.
$shortPath = static function(string $path): string {
    return mb_strlen($path) <= 160 ? $path : mb_substr($path, 0, 78) . '...' . mb_substr($path, -78);
};

// What a place's Success Message was made from, in words. Its components name
// their files by reference (a row's number, or a place in the files Luster
// couldn't read), so the saved preview doesn't repeat long site-wide paths for
// every folder: the names come from the rows here.
$successMadeOf = static function(array $carrier) use ($rows, $rejected, $shortPath): string {
    $names = [];
    foreach ((array) ($carrier['success']['components'] ?? []) as $c) {
        $ref     = (string) ($c['file'] ?? '');
        $isRef   = preg_match('/^[er]\d+$/', $ref) === 1;
        $file    = !$isRef ? [] : (array) ($ref[0] === 'r' ? ($rejected[(int) substr($ref, 1)] ?? []) : ($rows[(int) substr($ref, 1)] ?? []));
        $path    = $shortPath((string) ($file['source_path'] ?? $file['path'] ?? $ref));
        $where   = ($carrier['level'] ?? '') !== ZipTemplateReader::LEVEL_SITE && ($file['level'] ?? '') === ZipTemplateReader::LEVEL_SITE ? ' (the site-wide one)' : '';
        $names[] = match (true) {
            $isRef && $ref[0] === 'r' => $path . $where . ', which Luster couldn\'t read',
            !empty($c['default'])     => 'Fanatically\'s default ' . $path . $where,
            default                   => 'your ' . $path . $where,
        };
    }
    $last = array_pop($names);

    return $last === null ? '' : 'Made from the thank-you messages in ' . ($names === [] ? $last : implode(', ', $names) . ' and ' . $last) . '.';
};

// What happens to each file, part by part (TemplateRescueGroups). The import form
// lists the parts that can come over somewhere; the lists under it are the rest, by
// group. A file joined into another file's page has a line of its own only where
// that page can't come over ('via': which file's page), or when it was never used.
$byGroup = [];
foreach ($lines as $line) {
    if ($line['dest'] === null) {
        $byGroup[$line['group']][] = $line;
    }
}
// A line's row as it's shown: its part's own fields over the file's. A list page's
// file can carry two pages ('outputs'), and a form page's its place's Success Message.
$lineRow = static function (array $line) use ($rows, $successMadeOf): array {
    $t    = $rows[(int) $line['row']];
    $part = $line['part'];
    if ($part === 'success') {
        return ['dest' => 'success_template', 'success_note' => null, 'made_of' => $successMadeOf($t)] + (array) $t['success'] + $t;
    }
    if ($part !== null && $part !== '') {
        return ['dest' => (string) $part] + (array) $t['outputs'][$part] + $t;
    }
    return $t;
};
// Fanatically's own defaults, each file once (each of a file's pages can be one).
// Only files you didn't change: a changed join.php can still have Fanatically's own
// thank-you words as its Success Message, which says nothing here.
$stock = [];
foreach ($byGroup[TemplateRescueGroups::STOCK] ?? [] as $line) {
    if (!empty($rows[(int) $line['row']]['stock'])) {
        $stock[(int) $line['row']] = $rows[(int) $line['row']];
    }
}

// The unrecognised tokens kept for a row, and how many there were.
$tokenSummary = static function(array $t): string {
    $count = (int) ($t['unmapped_count'] ?? count((array) ($t['unmapped_tokens'] ?? [])));
    $kept  = (array) ($t['unmapped_tokens'] ?? []);
    return implode(', ', $kept) . ($count > count($kept) ? ' and ' . ($count - count($kept)) . ' more' : '');
};

$referenceLabel = static function(?string $reference): string {
    return match ($reference) {
        FanaticallyStockTemplates::IN_ZIP_DEFAULT => 'the default in your ZIP',
        FanaticallyStockTemplates::DEFAULTS_JSON  => 'your defaults.json',
        FanaticallyStockTemplates::LUSTER_LIST    => 'Fanatically 1.2.3\'s default',
        default                                   => 'Fanatically\'s default',
    };
};

// Where a file sits, in the owner's words.
// A file that isn't one of a fanlisting's templates (a copy in Fanatically's own
// templates folder, say) is only said to be in its folder.
$whereLabel = static function(array $t) use ($shortPath): string {
    return match ($t['level'] ?? '') {
        ZipTemplateReader::LEVEL_LISTING    => (!empty($t['known']) ? 'Listing folder: ' : 'Folder: ') . (($t['folder'] ?? '') === '' ? '(top of the ZIP)' : $shortPath((string) $t['folder'])),
        ZipTemplateReader::LEVEL_COLLECTIVE => 'Collective version of ' . ($t['kind'] ?? ''),
        default                             => 'Site-wide',
    };
};
