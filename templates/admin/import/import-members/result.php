<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import members result page. Displays the outcome of a member-only import:
 how many members were imported, and how many were skipped and why.
*/
use Luster\Core\View;
$b          = rtrim(View::e($base_url), '/');
$imported   = (int) ($result['imported']     ?? 0);
$skipped    = (int) ($result['skipped']      ?? 0);
$listingId  = (int) ($result['listing_id']   ?? 0);
$listingName = (string) ($result['listing_title'] ?? '');

// Why rows were skipped, each shown only when it happened.
$reasons = [
    'existing' => ['Already in this listing', 'badge-inactive'],
    'no_email' => ['No email address', 'badge-inactive'],
    'rejected' => ['Rejected, and this listing has no Rejected tab', 'badge-inactive'],
    'busy'     => ['Busy just then: run the import again to add them', 'badge-pending'],
    'failed'   => ["Couldn't be saved (see the Error Log)", 'badge-error'],
];
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/import-members" class="link">&larr; Import Members</a>
</div>

<div class="card card--gradient" style="margin-bottom:1.5rem">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('check') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Import Complete</div>
      <div class="panel-header-sub">Luster finished adding members to <strong><?= View::e($listingName) ?></strong>.</div>
    </div>
  </div>

  <div class="card-body">
    <div class="stat-row">
      <div class="surface stat-tile stat-tile--success">
        <span class="stat-label">Imported</span>
        <div class="stat-value"><?= number_format($imported) ?></div>
      </div>
      <div class="surface stat-tile">
        <span class="stat-label">Skipped</span>
        <div class="stat-value"><?= number_format($skipped) ?></div>
        <?php if ($skipped > 0): ?>
        <div class="stat-pills">
          <?php foreach ($reasons as $key => [$label, $badge]): ?>
            <?php $n = (int) ($result[$key] ?? 0); if ($n === 0) { continue; } ?>
            <span class="badge <?= $badge ?>"><?= View::e($label) ?>: <?= number_format($n) ?></span>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="composer-footer">
    <?php if ($listingId > 0): ?>
    <a href="<?= $b ?>/admin/members?listing_id=<?= $listingId ?>" class="btn btn-primary">
      View Members &rarr;
    </a>
    <?php endif; ?>
    <a href="<?= $b ?>/admin/import-members" class="btn btn-ghost">Run Another Import</a>
  </div>
</div>
