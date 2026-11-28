<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import wizard step 5 -- a run with no result to show: it failed, it was refused
 before it started, or its history row still says it's running (with what the
 run's lock says about that: still running, didn't finish, or can't tell).
 Expects $source, $source_name, $outcome (an ImportReport outcome, or '' when the
 report couldn't be read), $error, $state and $not_saved.
*/
use Luster\Core\View;
use Luster\Import\ImportReport;
use Luster\Import\ImportRuns;
$b        = rtrim(View::e($base_url), '/');
$src      = View::e($source);
$notSaved = (string) ($not_saved ?? '');
$otherRun = $other_run ?? null;

if ($outcome === ImportReport::RUNNING && $state === ImportRuns::STILL_RUNNING) {
    $title   = 'This import is still running';
    $message = 'It carries on even if you leave this page. Check again in a minute or two.';
} elseif ($outcome === ImportReport::RUNNING && $state === ImportRuns::UNFINISHED) {
    $title   = "This import didn't finish";
    $message = 'The server may have stopped it. Some things may already be saved.';
} elseif ($outcome === ImportReport::RUNNING) {
    $title   = "Luster hasn't recorded this import finishing";
    $message = 'It may still be running. Check again in a minute or two.';
} elseif ($outcome === ImportReport::REFUSED) {
    $title   = 'Nothing was imported';
    $message = '';
} elseif ($outcome === ImportReport::FAILED) {
    $title   = 'The import failed';
    $message = 'Some things may already be saved. The report has the details.';
} else {
    $title   = "Luster couldn't show this import";
    $message = '';
}
$canRetry = in_array($outcome, [ImportReport::REFUSED, ImportReport::FAILED], true);
$canCheck = $outcome === ImportReport::RUNNING && $state !== ImportRuns::UNFINISHED;
?>

<div class="import-wizard">

<div class="wizard-steps">
  <div class="wizard-steps-line"></div>
  <div class="wizard-steps-progress wizard-steps-progress--complete"></div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Pick an import source">Source</div>
  </div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Connect or upload data">Connect</div>
  </div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Choose what to import">Options</div>
  </div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Review the dry run">Preview</div>
  </div>
  <div class="wizard-step-node wizard-step-node--active">
    <div class="wizard-step-bubble">5</div>
    <div class="wizard-step-label" data-step-sub="Results and summary">Done</div>
  </div>
</div>
<?php require __DIR__ . '/_report-not-saved.php'; ?>

<div class="card card--gradient">
  <div class="card-body" style="display:flex;align-items:center;gap:1.375rem;flex-wrap:wrap">
    <div style="width:52px;height:52px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center">
      <?= View::icon($canCheck ? 'timer' : 'alert') ?>
    </div>
    <div style="flex:1;min-width:0">
      <div class="panel-header-title mb-xs"><?= View::e($title) ?></div>
      <div class="panel-header-sub">
        <?= View::e($source_name) ?><?php if ($message !== ''): ?> &middot; <?= View::e($message) ?><?php endif; ?>
      </div>
      <?php if ($error !== ''): ?>
        <p class="m-0 mt-sm"><?= View::e($error) ?></p>
      <?php endif; ?>
    </div>
    <?php if ($outcome !== ''): ?>
    <div class="actions-row" style="flex-shrink:0">
      <a href="<?= $b ?>/admin/import/<?= $src ?>/report" class="btn btn-secondary btn-sm">
        <?= View::icon('download') ?> Download Report
      </a>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="actions-row actions-row--wrap" style="justify-content:space-between;margin-top:1.5rem">
  <a href="<?= $b ?>/admin/import" class="btn btn-secondary">&larr; Import Data</a>
  <?php if ($canCheck): ?>
    <a href="<?= $b ?>/admin/import/<?= $src ?>/result" class="btn btn-primary">Check Again</a>
  <?php elseif ($canRetry): ?>
    <a href="<?= $b ?>/admin/import/<?= $src ?>/connect" class="btn btn-primary">Try Again &rarr;</a>
  <?php endif; ?>
</div>

</div>
