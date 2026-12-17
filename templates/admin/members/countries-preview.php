<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Members, Clean Up Countries: what would change, the list of it to download, the backup
 Apply needs, and Apply. $preview comes from Support\CountryCleanup::preview().
*/

use Luster\Core\View;

$b        = rtrim(View::e($base_url), '/');
$members  = (int) $preview['members'];
$requests = (int) $preview['requests'];
$count    = static fn (int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
$when     = static fn (int $at): string => date((string) ($admin_date_format ?? 'j M Y') . ' ' . (string) ($admin_time_format ?? 'H:i'), $at);
$parts    = [];
$button   = [];
if ($members > 0) {
    $parts[]  = $count($members, 'member', 'members');
    $button[] = $count($members, 'Member', 'Members');
}
if ($requests > 0) {
    $parts[]  = $count($requests, 'waiting update request', 'waiting update requests');
    $button[] = $count($requests, 'Update Request', 'Update Requests');
}
$skipped = array_filter($preview['tables'], static fn (array $t): bool => $t['skipped'] !== '');
$back    = $b . '/admin/members/countries?show=1&amp;' . View::e(http_build_query(['listings' => $preview['listings']], '', '&', PHP_QUERY_RFC3986));
?>
<div class="page-topbar mb-lg">
  <a href="<?= $back ?>" class="link">&larr; Choose Different Spellings</a>
</div>

<?php if ($error !== ''): ?>
  <div class="callout callout-err"><?= View::e($error) ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
  <div class="callout callout-warn"><?= View::e($notice) ?></div>
<?php endif; ?>

<div class="card mb-xl">
  <div class="card-head">Nothing Has Changed Yet</div>
  <div class="card-body">
    <p class="mt-0"><strong id="country-total"><?= View::e(implode(' and ', $parts)) ?></strong> will get the country <strong><?= View::e($preview['target']) ?></strong>.</p>
    <p class="mb-0">Spellings that change:
      <?php foreach ($preview['sources'] as $i => $source): ?><?= $i > 0 ? ', ' : '' ?><span class="country-spelling">"<?= View::e($source) ?>"</span><?php endforeach; ?></p>
  </div>
  <div class="table-wrap">
  <table class="data-table mem-table">
    <thead><tr><th>Listing</th><th>Members</th><th>Update Requests</th></tr></thead>
    <tbody>
    <?php foreach ($preview['tables'] as $table): ?>
      <?php if ($table['skipped'] !== '') { continue; } ?>
      <tr>
        <td data-label="Listing"><?= View::e($table['name']) ?></td>
        <td data-label="Members"><?= number_format($table['members']) ?></td>
        <td data-label="Update Requests"><?= number_format($table['requests']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<?php if ($skipped !== [] || $preview['unreadable_requests'] > 0 || $preview['long_requests'] > 0): ?>
<div class="callout callout-warn">
  <strong>These won't change:</strong>
  <ul class="callout-list">
    <?php foreach ($skipped as $table): ?>
      <li><?= View::e($table['name']) ?><?= $table['members'] + $table['requests'] > 0 ? ' (' . $count($table['members'] + $table['requests'], 'change', 'changes') . ' left out)' : '' ?>: <?= View::e($table['skipped']) ?></li>
    <?php endforeach; ?>
    <?php if ($preview['unreadable_requests'] > 0): ?>
      <li><?= $count($preview['unreadable_requests'], 'update request', 'update requests') ?> Luster can't read. You can reject <?= $preview['unreadable_requests'] === 1 ? 'it' : 'them' ?> on the Members page.</li>
    <?php endif; ?>
    <?php if ($preview['long_requests'] > 0): ?>
      <li><?= $count($preview['long_requests'], 'update request', 'update requests') ?> with no room for the new country. Review <?= $preview['long_requests'] === 1 ? 'it' : 'them' ?> on the Members page.</li>
    <?php endif; ?>
  </ul>
</div>
<?php endif; ?>

<div class="card mb-xl">
  <div class="card-head">Before You Apply</div>
  <div class="card-body">
    <div class="update-action-grid">
      <div class="surface update-action-card">
        <h3>The List</h3>
        <span>Everyone who will change, with the country they have now. There's no undo, so keep this if you might want to put someone back by hand.</span>
        <p class="form-hint">It has your members' email addresses in it, so don't share it.</p>
        <a href="<?= $b ?>/admin/members/countries/download?preview=<?= View::e($preview['revision']) ?>" class="btn btn-secondary"><?= View::icon('download') ?> Download List</a>
      </div>
      <form method="POST" action="<?= $b ?>/admin/members/countries/backup" class="surface update-action-card">
        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
        <h3>A Backup</h3>
        <span>Luster needs a database backup from the last 24 hours. Restoring it puts your whole database back to that moment.</span>
        <p class="form-hint"><?= $backup !== null ? '<strong>Ready:</strong> your backup from ' . View::e($when($backup['at'])) . ' counts.' : "Luster hasn't made one in the last 24 hours." ?></p>
        <button type="submit" class="btn btn-secondary"><?= View::icon('download') ?> Download Backup</button>
      </form>
    </div>
  </div>

  <form method="POST" action="<?= $b ?>/admin/members/countries/apply" id="country-apply">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    <input type="hidden" name="preview" value="<?= View::e($preview['revision']) ?>">
    <div class="card-body">
      <label class="form-check">
        <input type="checkbox" name="own_backup" value="1">
        <span>I have my own backup from before this cleanup.</span>
      </label>
      <p class="form-hint mb-0">Only needed if you didn't download one here.</p>
    </div>
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Change <?= View::e(implode(' and ', $button)) ?></button>
      <a href="<?= $b ?>/admin/members" class="btn btn-ghost">Cancel</a>
    </div>
  </form>
</div>
<p class="form-hint">This preview works for an hour, until <?= View::e($when((int) $preview['time'] + 3600)) ?>.</p>
