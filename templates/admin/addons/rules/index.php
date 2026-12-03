<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Join Rules admin overview. The switch for every listing (Choose per listing /
 Every listing has rules / No listing has rules) at the top, then every listing in a
 sortable, paginated table with search and type filtering, its Status saying what
 its fans get (Custom rules, Global rules, Off, or Paused while no listing has rules).
 Each row links to the per-listing rules editor. Also provides access to the global
 rules and settings.
*/

declare(strict_types=1);

use Luster\Core\View;

/**
 * @var array<int,array{listing_id:int,listing_title:string,listing_subject:string,listing_type:string,rules_id:int|null,rules_enabled:bool|null,rules_version:int|null,rules_updated_at:string|null,fans_get:string,asks_agreement:bool}> $rows
 *      fans_get: 'custom', 'global', 'off' or 'paused' (RulesAdminController::index())
 * @var string   $rules_mode      per_listing, every_listing or off
 * @var bool     $global_has_text whether the Global Rules Template has rules text
 * @var int      $total
 * @var int      $page
 * @var int      $pages
 * @var int      $per_page
 * @var string[] $subjects
 * @var string   $success
 * @var string   $error
 * @var string   $sort
 * @var string   $dir
 * @var string   $search
 * @var string   $type
 * @var string   $base_url
 * @var string   $csrf_token
 */

$b = rtrim(View::e($base_url), '/');

$_typeLabels = [
    'listing'    => 'Fanlisting',
    'clique'     => 'Clique',
    'collective' => 'Collective',
    'shrine'     => 'Shrine',
    'webring'    => 'Webring',
    'other'      => 'Other',
];

$filtersActive = $search !== '' || $type !== '';

$sortUrl = static function (string $col) use ($b, $sort, $dir, $search, $type): string {
    $newDir = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
    $qs = http_build_query(array_filter([
        'type'   => $type,
        'search' => $search,
        'sort'   => $col !== 'id' ? $col : '',
        'dir'    => $newDir !== 'asc' ? $newDir : '',
    ], static fn(string $v): bool => $v !== ''));
    return $b . '/admin/rules' . ($qs !== '' ? '?' . $qs : '');
};

$pageUrl = static function (int $p) use ($b, $sort, $dir, $search, $type): string {
    $qs = http_build_query(array_filter([
        'type'   => $type,
        'search' => $search,
        'sort'   => $sort !== 'id' ? $sort : '',
        'dir'    => $dir !== 'asc' ? $dir : '',
        'page'   => $p > 1 ? $p : 0,
    ], static fn($v): bool => (string) $v !== '' && $v !== 0));
    return $b . '/admin/rules' . ($qs !== '' ? '?' . $qs : '');
};

$rangeFirst = $total === 0 ? 0 : ($page - 1) * $per_page + 1;
$rangeLast  = min($page * $per_page, $total);
?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<!-- ──── RULES FOR EVERY LISTING (rules_mode) ─────────────────────────── -->
<?php
$_rulesMode    = (string) ($rules_mode ?? 'per_listing');
$_globalHasText = (bool) ($global_has_text ?? false);
$_modeChoices  = [
    'per_listing'   => 'Choose per listing',
    'every_listing' => 'Every listing has rules',
    'off'           => 'No listing has rules',
];
?>
<form method="POST" action="<?= $b ?>/admin/rules/mode" class="mb-xl">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('rules') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Rules for Every Listing</div>
        <div class="panel-header-sub">One switch for all your listings. It never changes a listing&rsquo;s own setting, so switching back puts everything as it was.</div>
      </div>
    </div>
    <div class="card-body">
      <div class="field-row">
        <span class="field-label">Join Rules</span>
        <div>
          <div class="radio-group">
            <?php foreach ($_modeChoices as $_modeValue => $_modeLabel):
                // Every listing has rules needs the global text; a choice already saved stays pickable.
                $_modeOff = $_modeValue === 'every_listing' && !$_globalHasText && $_rulesMode !== 'every_listing'; ?>
            <label class="radio-label">
              <input type="radio" name="rules_mode" value="<?= View::e($_modeValue) ?>"
                     <?= $_rulesMode === $_modeValue ? 'checked' : '' ?><?= $_modeOff ? ' disabled' : '' ?>> <?= View::e($_modeLabel) ?>
            </label>
            <?php endforeach; ?>
          </div>
          <p class="form-hint"><strong>Choose per listing:</strong> each listing&rsquo;s own setting in the list below decides.
            <strong>Every listing has rules:</strong> listings with custom rules keep them, and every other listing gets the
            <a href="<?= $b ?>/admin/rules/global" class="link">global rules</a>.
            <strong>No listing has rules:</strong> no rules show anywhere and nobody is asked to agree.</p>
          <?php if (!$_globalHasText): ?>
          <p class="form-hint">&ldquo;Every listing has rules&rdquo; needs rules text on the <a href="<?= $b ?>/admin/rules/global" class="link">Global Rules Template</a> first.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Save</button>
    </div>
  </div>
</form>

<!-- ──── TOOLBAR ─────────────────────────────────────────────────────── -->
<div class="toolbar">
  <div class="actions-row">
    <button type="button" class="btn btn-preview btn-sm filter-toggle"
            id="rules-filter-toggle"
            aria-expanded="<?= $filtersActive ? 'true' : 'false' ?>"
            aria-controls="rules-filter-panel">
      <?= View::icon('filter') ?>
      Filter<?php if ($filtersActive): ?><span class="filter-dot" aria-hidden="true"></span><?php endif; ?>
    </button>
  </div>
  <div class="actions-row actions-row--right">
    <a href="<?= $b ?>/admin/rules/global" class="btn btn-primary btn-sm"><?= View::icon('template') ?> Global Rules Template</a>
    <a href="<?= $b ?>/admin/rules/settings" class="btn btn-quaternary btn-sm"><?= View::icon('gear') ?>Join Rules Settings</a>
  </div>
</div>

<!-- ──── FILTER PANEL ────────────────────────────────────────────────── -->
<div class="filter-panel<?= $filtersActive ? '' : ' is-hidden' ?>" id="rules-filter-panel">
  <form method="GET" action="<?= $b ?>/admin/rules" class="filter-row">
    <?php if ($sort !== 'id'): ?><input type="hidden" name="sort" value="<?= View::e($sort) ?>"><?php endif; ?>
    <?php if ($dir !== 'asc'): ?><input type="hidden" name="dir"  value="<?= View::e($dir)  ?>"><?php endif; ?>
    <div class="select-wrap">
      <select name="type" class="form" id="rules-type-select">
        <option value="">All Types</option>
        <?php foreach ($_typeLabels as $val => $label): ?>
          <?php if (!in_array($val, $used_types ?? [], true)) continue; ?>
          <option value="<?= View::e($val) ?>"<?= $type === $val ? ' selected' : '' ?>><?= View::e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="search-field-wrap">
      <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
      <input type="text" name="search" class="form" placeholder="Search by subject&hellip;"
             value="<?= View::e($search) ?>" list="rules-subjects-list" autocomplete="on">
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Search</button>
    <a href="<?= $b ?>/admin/rules" class="btn btn-quaternary btn-sm">Reset</a>
  </form>
</div>

<?php if (!empty($subjects)): ?>
<datalist id="rules-subjects-list">
  <?php foreach ($subjects as $s): ?>
    <option value="<?= View::e($s) ?>">
  <?php endforeach; ?>
</datalist>
<?php endif; ?>

<!-- ──── TABLE ───────────────────────────────────────────────────────── -->
<?php if ($total === 0 && !$filtersActive): ?>
<div class="card empty">
  <?= View::icon('rules', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
  <div><strong>No listings found.</strong></div>
  <p>Add a listing first, then come back here to write join rules for it.</p>
</div>
<?php else: ?>


<form method="POST" action="<?= $b ?>/admin/rules/bulk" id="rules-bulk-form"
      data-del-bulk data-del-entity="rules">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">

  <div class="card">
    <div class="card-head">All Listings
      <span class="card-head-sub">Showing <?= $rangeFirst ?>&ndash;<?= $rangeLast ?> of <?= (int) $total ?> Listing<?= $total === 1 ? '' : 's' ?></span>
    </div>

    <div class="bulk">
      Bulk Actions:
      <div class="select-wrap">
        <select id="rules-bulk-sel" class="select-xs" name="bulk_action">
          <option value="" disabled selected>&mdash; Select &mdash;</option>
          <option value="enable">Enable</option>
          <option value="disable">Disable</option>
          <option value="use_global">Use global rules</option>
          <option value="delete">Delete</option>
        </select>
      </div>
      <button type="submit" class="btn btn-quaternary btn-sm">Apply to Selected</button>
    </div>

    <div class="table-wrap">
      <table class="data-table mem-table">
        <thead>
          <tr>
            <th class="checkbox-col">
              <input type="checkbox" id="rules-sel-all" title="Select all" aria-label="Select all">
            </th>
            <th style="width:3.5rem">
              <a href="<?= View::e($sortUrl('id')) ?>"
                 class="sort-th<?= $sort === 'id' ? ' sort-active' : '' ?>">
                # <?= View::sortIcon('id', $sort, $dir) ?>
              </a>
            </th>
            <th>
              <a href="<?= View::e($sortUrl('subject')) ?>"
                 class="sort-th<?= $sort === 'subject' ? ' sort-active' : '' ?>">
                Listing <?= View::sortIcon('subject', $sort, $dir) ?>
              </a>
            </th>
            <th>Status</th>
            <th>
              <a href="<?= View::e($sortUrl('updated_at')) ?>"
                 class="sort-th<?= $sort === 'updated_at' ? ' sort-active' : '' ?>">
                Last Updated <?= View::sortIcon('updated_at', $sort, $dir) ?>
              </a>
            </th>
            <th class="actions-col">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($rows)): ?>
          <tr>
            <td colspan="6" class="text-dim" style="text-align:center;padding:1.5rem">
              No listings match the current filters.
            </td>
          </tr>
          <?php endif; ?>
          <?php foreach ($rows as $row): ?>
          <tr class="<?= ($lifecycle_map[(int) $row['listing_id']] ?? null) ? 'row-archived' : '' ?>">
            <td class="checkbox-col" data-label="">
              <?php // Every row: "Use global rules" works on a listing with no rules yet too. ?>
              <input type="checkbox" class="rules-row-cb" name="ids[]" value="<?= (int) $row['listing_id'] ?>"
                     data-name="<?= View::e($row['listing_subject']) ?>" aria-label="Select <?= View::e($row['listing_subject']) ?>">
            </td>

            <td data-label="#" class="text-muted"><?= (int) $row['listing_id'] ?></td>

            <td data-label="Listing">
              <div class="subject-title-stack">
                <div class="actions-row">
                  <a class="link" href="<?= $b ?>/admin/rules/<?= (int) $row['listing_id'] ?>/edit"><b><?= View::e($row['listing_subject'] ?: $row['listing_title']) ?></b></a>
                  <?php if ($row['listing_type'] !== '' && $row['listing_type'] !== 'listing'): ?>
                    <span class="badge badge-inactive"><?= View::e($_typeLabels[$row['listing_type']] ?? ucfirst($row['listing_type'])) ?></span>
                  <?php endif; ?>
                </div>
                <?php if ($row['listing_subject'] !== ''): ?>
                  <span class="mem-url"><?= View::e($row['listing_title']) ?></span>
                <?php endif; ?>
              </div>
            </td>

            <td data-label="Status">
              <?php // What this listing's fans get (ActiveRules::pick()). ?>
              <?php if (($row['fans_get'] ?? '') === 'paused'): ?>
                <span class="badge badge-pending" title="No listing has rules right now (the switch above)">Paused</span>
              <?php elseif (($row['fans_get'] ?? '') === 'custom'): ?>
                <span class="badge badge-current">Custom rules</span>
              <?php elseif (($row['fans_get'] ?? '') === 'global'): ?>
                <span class="badge badge-info">Global rules</span>
              <?php else: ?>
                <span class="badge badge-inactive">Off</span>
              <?php endif; ?>
              <?php if ($row['asks_agreement'] ?? false): ?>
                <span class="badge badge-inactive badge-inline-sm">Asks to agree</span>
              <?php endif; ?>
            </td>

            <td data-label="Last Updated" class="text-muted">
              <?php if ($row['rules_updated_at'] !== null): ?>
                <?= View::e(date($admin_date_format, strtotime($row['rules_updated_at']))) ?>
              <?php else: ?>
                <span class="text-dim">&mdash;</span>
              <?php endif; ?>
            </td>

            <td class="actions-col" data-label="">
              <div class="actions-row">
                <a href="<?= $b ?>/admin/rules/<?= (int) $row['listing_id'] ?>/edit"
                   class="btn btn-tertiary btn-xs">Edit</a>

                <?php if ($row['rules_id'] !== null): ?>
                  <button type="submit" form="toggle-rules-<?= (int) $row['listing_id'] ?>"
                          class="btn btn-quaternary btn-xs">
                    <?= $row['rules_enabled'] ? 'Disable' : 'Enable' ?>
                  </button>
                  <button type="submit" form="del-rules-<?= (int) $row['listing_id'] ?>"
                          class="btn btn-danger btn-xs">Delete</button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</form>

<?php $pg_current = $page; $pg_total = $pages; $pg_url = $pageUrl;
include LUSTER_BASE . '/templates/admin/_pagination.php'; ?>

<?php foreach ($rows as $row): if ($row['rules_id'] === null) continue; ?>
<form id="toggle-rules-<?= (int) $row['listing_id'] ?>"
      method="POST"
      action="<?= $b ?>/admin/rules/<?= (int) $row['listing_id'] ?>/toggle">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
</form>
<form id="del-rules-<?= (int) $row['listing_id'] ?>"
      method="POST"
      action="<?= $b ?>/admin/rules/<?= (int) $row['listing_id'] ?>/delete"
      data-del-modal
      data-del-entity="rules"
      data-del-name="<?= View::e($row['listing_subject']) ?>">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
</form>
<?php endforeach; ?>

<?php endif; ?>
