<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A Fanatically import's "Compare with Fanatically" card (plan design F), on its
 result page in the wizard and in the history: the last Compare (when, which copy
 of the old database it read, each section's counts and what differs), and the
 Compare button while Luster still keeps the old database for this import.
 Expects $compare (null on other pages: ['run_id', 'last' (FanaticallyComparison or
 null), 'error', 'can', 'from']), $base_url and $csrf_token.
*/
use Luster\Core\View;
use Luster\Import\FanaticallyComparison;
use Luster\Import\WhatItReads;
$compare = $compare ?? null;
?>
<?php if (is_array($compare)): ?>
<?php
  $cmpB    = rtrim(View::e($base_url), '/');
  $last    = $compare['last'];
  $cmpDate = (string) ($admin_date_format ?? 'j M Y');
  $cmpTime = (string) ($admin_time_format ?? 'H:i');
  $kindBadge = [
      FanaticallyComparison::CHECK    => 'badge-pending',
      FanaticallyComparison::UNKNOWN  => 'badge-inactive',
      FanaticallyComparison::EXPECTED => 'badge-current',
  ];
?>
<div class="card">
  <div class="card-head">Compare with Fanatically</div>
  <div class="card-body">
    <p class="m-0 mb-sm">Compare reads your Fanatically database and Luster side by side and lists what doesn't agree, so you can check the move. It changes nothing in either.</p>

    <?php if ($compare['error'] !== ''): ?>
      <div class="callout callout-err"><?= View::icon('alert') ?><div><?= View::e($compare['error']) ?></div></div>
    <?php elseif ($last === null): ?>
      <p class="text-muted">This import hasn't been compared yet.</p>
    <?php else: ?>
      <?php
        $lastAt = strtotime($last->at);
        $reads  = WhatItReads::describe($last->copy + ['zip' => false, 'zip_at' => null], $cmpDate, $cmpTime)['reads'];
      ?>
      <p class="m-0 mb-sm">
        Last compared <?= View::e($lastAt !== false ? date($cmpDate . ' ' . $cmpTime, $lastAt) : $last->at) ?>.
        It read <?= View::e($reads) ?>.
        Source ID: <code><?= View::e($last->sourceKey() !== '' ? $last->sourceKey() : '(none)') ?></code>
      </p>
      <div class="table-wrap">
        <table class="data-table">
          <tbody>
            <?php foreach (FanaticallyComparison::SECTIONS as $name => $title): ?>
              <?php $s = $last->section($name); ?>
              <tr>
                <th style="width:12rem"><?= View::e($title) ?></th>
                <td><?= View::e(ucfirst(FanaticallyComparison::stateWords($s))) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php foreach (FanaticallyComparison::SECTIONS as $name => $title): ?>
        <?php $s = $last->section($name); ?>
        <?php if ($s['items'] !== [] || $s['cut'] > 0): ?>
        <details class="card chevron mt-md">
          <summary class="chevron-head"><?= View::e($title) ?>: what doesn't agree (<?= number_format(count($s['items']) + $s['cut']) ?>)</summary>
          <div class="chevron-body">
            <div class="table-wrap">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>Kind</th>
                    <th>What</th>
                    <th>Why</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($s['items'] as $item): ?>
                  <tr>
                    <td><span class="badge <?= View::e($kindBadge[$item['kind']] ?? 'badge-inactive') ?>"><?= View::e(FanaticallyComparison::kindWords($item['kind'])) ?></span></td>
                    <td><?php if ($item['group'] !== ''): ?><span class="text-muted"><?= View::e($item['group']) ?>:</span> <?php endif; ?><?= View::e($item['label']) ?></td>
                    <td><?= View::e($item['what']) ?></td>
                  </tr>
                  <?php endforeach; ?>
                  <?php if ($s['cut'] > 0): ?>
                  <tr>
                    <td colspan="3" class="text-muted">&hellip; and <?= number_format($s['cut']) ?> more that weren't saved.</td>
                  </tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </details>
        <?php endif; ?>
      <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($compare['can']): ?>
      <form method="POST" action="<?= $cmpB ?>/admin/import/runs/<?= (int) $compare['run_id'] ?>/compare" class="mt-md">
        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
        <input type="hidden" name="from" value="<?= View::e($compare['from']) ?>">
        <button type="submit" class="btn btn-secondary btn-sm"><?= View::icon('refresh') ?> <?= $last === null ? 'Compare Now' : 'Compare Again' ?></button>
      </form>
    <?php else: ?>
      <p class="text-muted mt-md mb-0">Compare reads the old database, which Luster keeps connected for 2 hours after an import, and that time is over for this one (or it's kept for another import now). To compare, connect again and import again (Skip adds only what's new), then compare from that import's page.</p>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
