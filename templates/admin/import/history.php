<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import history: every import Luster kept, newest first, 50 a page
 (ImportController::history()), with how it ended, its totals, who ran it, and
 links to its page, its report and its Delete. Reports are kept until they're
 deleted. Expects $runs, $total, $page, $pages, $per_page, $kept, $unreadable,
 $success and $error.
*/
use Luster\Core\View;
use Luster\Import\ImportReport;
use Luster\Import\ImportRuns;
use Luster\Repositories\ImportRunRepo;
$b       = rtrim(View::e($base_url), '/');
$base    = rtrim((string) $base_url, '/');
$pageUrl = static fn(int $p): string => $base . '/admin/import/history?page=' . $p;
$dateFmt = (string) ($admin_date_format ?? 'j M Y');
$timeFmt = (string) ($admin_time_format ?? 'H:i');

// How each outcome reads in the list, with its badge.
$outcomeOf = static function (array $run): array {
    return match (true) {
        $run['outcome'] === ImportReport::FINISHED => ['Finished', 'badge-current'],
        $run['outcome'] === ImportReport::ERRORS   => ['Finished, with problems', 'badge-pending'],
        $run['outcome'] === ImportReport::STOPPED  => ['Stopped partway', 'badge-error'],
        $run['outcome'] === ImportReport::REFUSED  => ['Nothing imported', 'badge-inactive'],
        $run['outcome'] === ImportReport::FAILED   => ['Failed', 'badge-error'],
        $run['state'] === ImportRuns::STILL_RUNNING => ['Still running', 'badge-info'],
        $run['state'] === ImportRuns::UNFINISHED   => ["Didn't finish", 'badge-error'],
        default                                    => ['May still be running', 'badge-info'],
    };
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

<?php if ($unreadable): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div><strong>Luster couldn't read the import history.</strong> Try again in a moment. If it keeps happening, Luster's error log has the details.</div>
  </div>
<?php elseif (!$kept): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div><strong>Luster isn't keeping import reports yet.</strong> It needs a database update first: run the migration page (Luster needs Migrations 117 and 118).</div>
  </div>
<?php elseif ($runs === []): ?>
  <div class="card empty">
    <?= View::icon('report', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
    <div><strong><?= $total === 0 ? 'No imports yet.' : 'Nothing on this page.' ?></strong></div>
    <div>
      <?php if ($total === 0): ?>
        Every import you run from <a href="<?= $b ?>/admin/import" class="link">Import Data</a> keeps its report here until you delete it.
      <?php else: ?>
        <a href="<?= View::e($pageUrl(1)) ?>" class="link">Go to the newest imports</a>.
      <?php endif; ?>
    </div>
  </div>
<?php else: ?>

<div class="card">
  <div class="table-wrap">
    <div class="card-head">Import History
      <span class="card-head-sub">Showing <?= $rangeFirst ?>-<?= $rangeLast ?> of <?= number_format($total) ?> import<?= $total === 1 ? '' : 's' ?>. Each report stays until you delete it.</span>
    </div>
    <table class="data-table">
      <thead>
        <tr>
          <th>Started</th>
          <th>Source</th>
          <th>Outcome</th>
          <th>Totals</th>
          <th>Run by</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($runs as $run):
          $ts               = strtotime((string) $run['started_at']);
          [$words, $badge]  = $outcomeOf($run);
          $t                = $run['totals'];
          $isTpl            = $run['source'] === ImportRunRepo::TEMPLATES;
          $busy             = $run['outcome'] === ImportReport::RUNNING && $run['state'] === ImportRuns::STILL_RUNNING;
        ?>
        <tr>
          <td class="text-dim nowrap">
            <?= $ts !== false ? View::e(date($dateFmt . ' ' . $timeFmt, $ts)) : '' ?>
          </td>
          <td>
            <a href="<?= $b ?>/admin/import/runs/<?= (int) $run['id'] ?>" class="link"><?= View::e($run['source_name']) ?> #<?= (int) $run['id'] ?></a>
            <?php if ($run['source_key'] !== ''): ?>
              <span class="mem-url">Source ID <?= View::e($run['source_key']) ?></span>
            <?php endif; ?>
          </td>
          <td><span class="badge <?= View::e($badge) ?>"><?= View::e($words) ?></span></td>
          <td class="text-muted">
            <?php if ($t === null): ?>
              <span class="text-dim">&mdash;</span>
            <?php elseif ($isTpl): ?>
              <?= number_format($t['imported']) ?> saved<?= $t['skipped'] > 0 ? ', ' . number_format($t['skipped']) . ' not saved or left to do' : '' ?>
            <?php else: ?>
              <?= number_format($t['imported']) ?> imported, <?= number_format($t['skipped']) ?> skipped<?= $t['problems'] > 0 ? ', ' . number_format($t['problems']) . ' problem' . ($t['problems'] === 1 ? '' : 's') : '' ?><?= $t['pictures_missing'] > 0 ? ', ' . number_format($t['pictures_missing']) . ' picture' . ($t['pictures_missing'] === 1 ? '' : 's') . ' not copied' : '' ?>
            <?php endif; ?>
          </td>
          <td class="text-muted nowrap"><?= $run['username'] !== '' ? View::e($run['username']) : '<span class="text-dim">&mdash;</span>' ?></td>
          <td class="nowrap">
            <div class="actions-row actions-row--right">
              <a href="<?= $b ?>/admin/import/runs/<?= (int) $run['id'] ?>/report" class="btn btn-quaternary btn-xs"><?= View::icon('download') ?> Report</a>
              <?php if (!$busy): ?>
                <form method="POST" action="<?= $b ?>/admin/import/runs/<?= (int) $run['id'] ?>/delete"
                      data-confirm="Delete the report of import #<?= (int) $run['id'] ?>? The import itself stays as it is.">
                  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
                  <button type="submit" class="btn btn-danger btn-xs btn-icon" aria-label="Delete" title="Delete"><?= View::icon('delete') ?></button>
                </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php $pg_current = $page; $pg_total = $pages; $pg_url = $pageUrl;
include LUSTER_BASE . '/templates/admin/_pagination.php'; ?>

<?php endif; ?>
