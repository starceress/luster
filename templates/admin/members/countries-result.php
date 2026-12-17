<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Members, Clean Up Countries: what changed, and anything that didn't. $result comes from
 Support\CountryCleanup::apply().
*/

use Luster\Core\View;

$b        = rtrim(View::e($base_url), '/');
$count    = static fn (int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
$members  = array_sum(array_column($result['tables'], 'done'));
$requests = $result['requests'];
$failed   = array_filter($result['tables'], static fn (array $t): bool => $t['failed']);
$moved    = 0; // listed, but somebody changed or removed them in the moment before their turn
foreach ($result['tables'] as $table) {
    $moved += $table['failed'] ? 0 : max(0, $table['listed'] - $table['done']);
}
$moved += max(0, $requests['listed'] - $requests['done'] - $requests['failed']);
$whole  = $failed === [] && $requests['failed'] === 0;
$unsure = in_array(true, array_column($result['tables'], 'unsure'), true); // more may have changed than could be counted
?>
<div class="page-topbar mb-lg">
  <a href="<?= $b ?>/admin/members" class="link">&larr; Back to Members</a>
</div>

<?php if ($whole): ?>
<div class="callout callout-info">
<?php else: ?>
<div class="callout callout-err">
  <strong>Some of it couldn't be changed.</strong>
<?php endif; ?>
  <?= $unsure ? 'At least ' : '' ?><?= View::e($count($members, 'member', 'members')) ?><?= $requests['listed'] > 0 ? ' and ' . View::e($count($requests['done'], 'waiting update request', 'waiting update requests')) : '' ?> now <?= $members + $requests['done'] === 1 ? 'has' : 'have' ?> the country <strong><?= View::e($result['preview']['target']) ?></strong>.
</div>

<?php if (!$whole || $moved > 0): ?>
<div class="callout callout-warn">
  <ul class="callout-list">
    <?php foreach ($failed as $table): ?>
      <li><?= View::e($table['name']) ?>: Luster had to stop partway, so some members still have the old spelling. The error log says why. Run it again to finish.</li>
    <?php endforeach; ?>
    <?php if ($requests['failed'] > 0): ?>
      <li><?= $count($requests['failed'], 'waiting update request', 'waiting update requests') ?> couldn't be changed. The error log says why. Run it again to finish.</li>
    <?php endif; ?>
    <?php if ($moved > 0): ?>
      <li><?= $moved === 1
          ? '1 on the list was left alone, because it changed while this was running.'
          : number_format($moved) . ' on the list were left alone, because they changed while this was running.' ?></li>
    <?php endif; ?>
  </ul>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head">What Changed</div>
  <div class="table-wrap">
  <table class="data-table mem-table">
    <thead><tr><th>Listing</th><th>Changed</th><th>On the List</th></tr></thead>
    <tbody>
    <?php foreach ($result['tables'] as $table): ?>
      <tr>
        <td data-label="Listing"><?= View::e($table['name']) ?></td>
        <td data-label="Changed"><?= $table['unsure'] ? 'At least ' : '' ?><?= number_format($table['done']) ?></td>
        <td data-label="On the List"><?= number_format($table['listed']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($requests['listed'] > 0): ?>
      <tr>
        <td data-label="Listing">Waiting Update Requests</td>
        <td data-label="Changed"><?= number_format($requests['done']) ?></td>
        <td data-label="On the List"><?= number_format($requests['listed']) ?></td>
      </tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
  <div class="composer-footer">
    <a href="<?= $b ?>/admin/members/countries" class="btn btn-primary"><?= $whole ? 'Clean Up More Countries' : 'Run It Again' ?></a>
  </div>
</div>
