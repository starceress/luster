<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import members preview page. Shows a summary of the parsed member file,
 including detected format, column mapping, row counts, and a sample of the
 data before the admin confirms the import.
*/
use Luster\Core\View;
$b      = rtrim(View::e($base_url), '/');
$total   = (int) ($counts['total']    ?? 0);
$approved = (int) ($counts['approved'] ?? 0);
$pending  = (int) ($counts['pending']  ?? 0);
$rejected = (int) ($counts['rejected'] ?? 0);
$refused  = (int) ($counts['refused']  ?? 0);

$formatLabels = ['enthusiast' => 'Enthusiast', 'listing_admin' => 'Listing Admin'];
$formatLabel  = $formatLabels[$format] ?? 'Unknown';

// File column => what it fills, for the Column Matching table.
$columnLabels = ['email' => 'Email', 'name' => 'Name', 'country' => 'Country', 'url' => 'Website', 'password' => 'Password',
                 'showemail' => 'Show email', 'showurl' => 'Show website', 'added' => 'Join date'];
$fileColumns  = (array) ($mapping['columns'] ?? []);
$statusColumn = is_array($mapping['status'] ?? null) ? (string) ($mapping['status']['column'] ?? '') : '';
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/import-members" class="link">&larr; Back</a>
</div>

<div class="card card--gradient" style="margin-bottom:1.5rem">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('import') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Ready to Import</div>
      <div class="panel-header-sub">Check what Luster found before it adds members.</div>
    </div>
  </div>

  <?php if ($refused > 0): ?>
  <div class="card-body"><div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <span><?= $refused === 1
        ? "<strong>1 row</strong> in your .sql file couldn't be loaded, so it won't be imported."
        : '<strong>' . number_format($refused) . " rows</strong> in your .sql file couldn't be loaded, so they won't be imported." ?>
      If you need them, export the database again and upload the new file.</span>
  </div></div>
  <?php endif; ?>

  <div class="card-body">
    <div class="section-label">Summary</div>

    <div class="stat-row">
      <div class="surface stat-tile">
        <span class="stat-label">Total rows</span>
        <div class="stat-value"><?= number_format($total) ?></div>
      </div>
      <div class="surface stat-tile">
        <span class="stat-label">Approved</span>
        <div class="stat-value"><?= number_format($approved) ?></div>
      </div>
      <div class="surface stat-tile">
        <span class="stat-label">Pending</span>
        <div class="stat-value"><?= number_format($pending) ?></div>
      </div>
      <?php if ($rejected > 0): ?>
      <div class="surface stat-tile">
        <span class="stat-label">Rejected</span>
        <div class="stat-value"><?= number_format($rejected) ?></div>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($rejected > 0 && !$has_rejected_tab): ?>
    <div class="callout callout-warn">
      <?= View::icon('alert') ?>
      <span><?= $rejected === 1 ? '<strong>1 rejected member</strong> stays out' : '<strong>' . number_format($rejected) . ' rejected members</strong> stay out' ?>:
        this listing's member table has no Rejected tab, and bringing them in as pending or approved would undo your decision.</span>
    </div>
    <?php endif; ?>

    <div class="field-row">
      <span class="field-label">Destination</span>
      <div><?= View::e($listing->title) ?> <span class="text-dim">(member table: <code><?= View::e($member_table) ?></code>)</span></div>
    </div>
    <div class="field-row">
      <span class="field-label">Detected format</span>
      <div><span class="badge badge-info"><?= View::e($formatLabel) ?></span></div>
    </div>
    <div class="field-row">
      <span class="field-label">Duplicates</span>
      <div>Skipped by email address. Existing members are not overwritten.</div>
    </div>
  </div>

  <div class="card-body">
    <div class="section-label">Column Matching</div>
    <p class="form-hint">This shows which column in your file fills each member detail in Luster.</p>
    <table class="data-table" style="max-width:480px">
      <thead><tr><th>Column in your file</th><th>Fills</th></tr></thead>
      <tbody>
        <?php foreach ($columnLabels as $lusterCol => $label): ?>
        <tr>
          <td><?php if (isset($fileColumns[$lusterCol])): ?><code><?= View::e((string) $fileColumns[$lusterCol]) ?></code><?php else: ?><span class="text-dim">&mdash;</span><?php endif; ?></td>
          <td><?= View::e($label) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr>
          <td><?php if ($statusColumn !== ''): ?><code><?= View::e($statusColumn) ?></code><?php else: ?><span class="text-dim">&mdash; (everyone comes in approved)</span><?php endif; ?></td>
          <td>Approved, pending or rejected</td>
        </tr>
        <?php foreach (($field_plan['fields'] ?? []) as $field): ?>
        <tr>
          <td><code><?= View::e((string) $field['source']) ?></code></td>
          <td><?= View::e((string) $field['label']) ?> <span class="text-dim">(extra field)</span></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <?php if (($field_plan['no_column'] ?? []) !== []): ?>
    <div class="callout callout-warn">
      <?= View::icon('alert') ?>
      <span>Your file has answers for <strong><?= View::e(implode(', ', $field_plan['no_column'])) ?></strong>, but this listing's member table has no column for <?= count($field_plan['no_column']) === 1 ? 'that field' : 'those fields' ?>, so those answers won't come over. Fix it on the Fields page first if you need them.</span>
    </div>
    <?php endif; ?>
    <?php if (($field_plan['left_out'] ?? []) !== []): ?>
    <?php $_hasMExtra = in_array('mextra', array_map('strtolower', $field_plan['left_out']), true); ?>
    <p class="form-hint">Not brought over (nothing in this listing matches them):
      <?php foreach ($field_plan['left_out'] as $i => $column): ?><?= $i > 0 ? ', ' : '' ?><code><?= View::e((string) $column) ?></code><?php endforeach; ?>.
      To bring a column over as an extra field, add a field with the same name to this listing on its Fields page, then reload this page.
      <?php if ($_hasMExtra): ?>Listing Admin packs its extra fields into <code>mExtra</code>, which this importer can't unpack; the full <a href="<?= $b ?>/admin/import" class="link">Import Data</a> wizard can.<?php endif; ?></p>
    <?php endif; ?>
    <?php if ($field_plan === null): ?>
    <p class="form-hint">Luster couldn't check this listing's extra fields just now. The import will check them again when it runs.</p>
    <?php endif; ?>
  </div>

  <?php if (!empty($samples)): ?>
  <div class="card-body">
    <div class="section-label">Sample Rows</div>
    <p class="form-hint">A small peek at the uploaded data so you can confirm this is the right file.</p>
    <div style="overflow-x:auto">
      <table class="data-table">
        <thead>
          <tr>
            <?php foreach (array_keys($samples[0]) as $col): ?>
            <th><?= View::e($col) ?></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($samples as $row): ?>
          <tr>
            <?php foreach ($row as $val): ?>
            <td><?= View::e((string) $val) ?></td>
            <?php endforeach; ?>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

  <form method="POST" action="<?= $b ?>/admin/import-members/run" class="card-body">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Import <?= number_format($total) ?> Members &rarr;</button>
      <a href="<?= $b ?>/admin/import-members" class="btn btn-ghost">Cancel</a>
    </div>
  </form>
</div>
