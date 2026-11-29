<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One import's result page: the wizard's step 5, and a run from the import history
 (ImportController::runPage()). The banner follows the outcome; under it, separate
 lines for the data, the pictures, the templates and the old pages; then what was
 picked, every step's counts and messages, the listing map and what comes over.
 Expects $result, $report, $outcome, $source, $source_name, $not_saved,
 $other_run, $run_id, $in_wizard, $report_url and $templates; in the wizard, also
 $kept (_kept.php); $flash_success and $flash_error; and for a Fanatically run
 with a row, $compare (_compare.php). A page drawn from a result
 alone (tests) works without $report: it leaves out what was picked, and without
 $kept.
*/
use Luster\Core\View;
use Luster\Import\FanaticallyDispositions;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Repositories\ImportRunRepo;
$b          = rtrim(View::e($base_url), '/');
$src        = View::e($source);
$srcName    = View::e($source_name);
$notSaved   = (string) ($not_saved ?? '');
$otherRun   = $other_run ?? null;
$inWizard   = (bool) ($in_wizard ?? true);
$runId      = $run_id ?? null;
$reportHref = $b . View::e((string) ($report_url ?? ('/admin/import/' . $source . '/report')));
$outcome    = (string) ($outcome ?? '') !== '' ? (string) $outcome : ImportReport::outcomeOf($result);
$templates  = $templates ?? null;
$report     = $report ?? null; // a page drawn from a result alone has no report
$isTpl      = $source === ImportRunRepo::TEMPLATES;
$problems   = $result->dataErrors();
$copied     = $result->totalImagesCopied();
$notCopied  = $result->picturesNotCopied();

// A date the way the admin shows dates: from the report's UTC times, or a row's.
$dateFmt = (string) ($admin_date_format ?? 'j M Y');
$timeFmt = (string) ($admin_time_format ?? 'H:i');
$when    = static function (?string $at) use ($dateFmt, $timeFmt): string {
    $ts = $at !== null && $at !== '' ? strtotime($at) : false;
    return $ts === false ? '' : date($dateFmt . ' ' . $timeFmt, $ts);
};
$day = static function (?string $at) use ($dateFmt): string {
    $ts = $at !== null && $at !== '' ? strtotime($at) : false;
    return $ts === false ? '' : date($dateFmt, $ts);
};

$reason = '';
foreach ($result->rows as $row) {
    if (($row['errors'] ?? []) !== []) {
        $reason = (string) $row['errors'][0];
        break;
    }
}
[$bannerTitle, $bannerSub] = match ($outcome) {
    ImportReport::ERRORS  => ['Your data came over, with ' . number_format($problems) . ' problem' . ($problems === 1 ? '' : 's') . '.', 'They\'re listed below.'],
    ImportReport::STOPPED => ['The import stopped partway.', 'What it saved before it stopped is still in Luster.'],
    ImportReport::REFUSED => ['Nothing was imported.', $reason],
    default               => [$isTpl ? 'Your templates came over.' : 'Your data came over.', ''],
};
$bannerOk = $outcome === ImportReport::FINISHED;

// What was picked, from the report's header.
$details = [];
$h       = $report?->header;
if ($h !== null && $h['luster_version'] !== '') {
    $details[] = ['Luster version', $h['luster_version']];
}
if ($h !== null) {
$details[] = ['Started', $when($h['started'])];
}
if ($h !== null && $h['finished'] !== '') {
    $details[] = ['Finished', $when($h['finished'])];
}
if ($h !== null) {
    if ($h['admin'] !== '') {
        $details[] = ['Run by', $h['admin']];
    }
    $sourceKey = $report->sourceKey();
    $details[] = ['Source', ($h['source_name'] !== '' ? $h['source_name'] : $h['source']) . ($sourceKey !== '' ? ' (Source ID ' . $sourceKey . ')' : '')];
    if (isset(ImportReport::CONNECTIONS[$h['connection']])) {
        $details[] = ['Read from', ImportReport::CONNECTIONS[$h['connection']]];
    }
    foreach ($report->sourceInfoLines() as $info) {
        $details[] = ['What the source says', $info];
    }
    if ($h['steps'] !== []) {
        $details[] = ['Picked', implode(', ', $h['steps'])];
    }
    if ($h['strategy'] !== '') {
        $details[] = ['Already in Luster', $h['strategy'] === 'overwrite' ? 'Overwrite' : 'Skip'];
    }
    if (!$isTpl && isset(ImportReport::PICTURES[$h['pictures']])) {
        $details[] = ['Pictures from', ImportReport::PICTURES[$h['pictures']]];
    }
    $details[] = ['Outcome', $report->outcomeWords((string) ($state ?? ''))];
}
?>

<div class="import-wizard">

<?php if ($inWizard): ?>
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
<?php endif; ?>
<?php require __DIR__ . '/_report-not-saved.php'; ?>
<!-- ──── RESULT BANNER ──────────────────────────────────────────────── -->
<div class="card card--gradient">
  <div class="card-body" style="display:flex;align-items:center;gap:1.375rem;flex-wrap:wrap">
    <div style="width:52px;height:52px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center">
      <?php if (!$bannerOk): ?><?= View::icon('alert') ?>
      <?php else: ?>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="26" height="26"><polyline points="20 6 9 17 4 12"/></svg>
      <?php endif; ?>
    </div>
    <div style="flex:1;min-width:0">
      <div class="panel-header-title mb-xs"><?= View::e($bannerTitle) ?></div>
      <?php if ($bannerSub !== ''): ?>
        <p class="m-0 mb-xs"><?= View::e($bannerSub) ?></p>
      <?php endif; ?>
      <div class="panel-header-sub">
        <?= $srcName ?> &middot;
        <?= View::e($result->schemaVariant) ?> &middot;
        Took <?= number_format($result->duration, 2) ?>s &middot;
        <?= number_format($result->totalImported()) ?> imported, <?= number_format($result->totalSkipped()) ?> skipped
      </div>
    </div>
    <div class="actions-row" style="flex-shrink:0">
      <a href="<?= $reportHref ?>" class="btn btn-secondary btn-sm">
        <?= View::icon('download') ?> Download Report
      </a>
    </div>
  </div>
</div>
<?php if ($inWizard): ?>
  <?php require __DIR__ . '/_kept.php'; ?>
<?php else: ?>
  <?php if ((string) ($flash_success ?? '') !== ''): ?>
    <div class="alert alert-success"><?= View::e((string) $flash_success) ?></div>
  <?php endif; ?>
  <?php if ((string) ($flash_error ?? '') !== ''): ?>
    <div class="alert alert-error"><?= View::e((string) $flash_error) ?></div>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/_compare.php'; ?>

<!-- ──── WHERE THINGS STAND ─────────────────────────────────────────── -->
<div class="card">
  <div class="card-head">Where things stand</div>
  <div class="table-wrap">
    <table class="data-table">
      <tbody>
        <?php if ($isTpl): ?>
        <tr>
          <th style="width:9rem">Templates</th>
          <td>
            <?= number_format($result->totalImported()) ?> saved<?php if ($result->totalSkipped() > 0): ?>, <?= number_format($result->totalSkipped()) ?> not saved or left to do (listed below)<?php endif; ?>.
            <a href="<?= $b ?>/admin/import/fanatically/templates" class="link">Import Fanatically Templates</a>
          </td>
        </tr>
        <?php else: ?>
        <tr>
          <th style="width:9rem">Data</th>
          <td>
            <?php if ($outcome === ImportReport::REFUSED): ?>
              Nothing was imported.
            <?php else: ?>
              <?= number_format($result->totalImported()) ?> imported, <?= number_format($result->totalSkipped()) ?> skipped,
              <?= $problems === 0 ? 'no problems.' : number_format($problems) . ' problem' . ($problems === 1 ? '' : 's') . ' (listed below).' ?>
            <?php endif; ?>
          </td>
        </tr>
        <tr>
          <th>Pictures</th>
          <td>
            <?php if ($result->imageRows === [] && $notCopied === 0): ?>
              No pictures were copied.
              <?php if ($source !== 'codesort' && $result->totalImported() > 0): ?>
                To copy them too, <a href="<?= $b ?>/admin/import/<?= $src ?>/connect" class="link">run the import again</a> with a ZIP of your image folder, a server path or your old site's address.
              <?php endif; ?>
            <?php else: ?>
              <?= number_format($copied) ?> copied<?= $notCopied > 0 ? ', ' . number_format($notCopied) . ' not copied (listed below)' : '' ?>.
            <?php endif; ?>
          </td>
        </tr>
        <?php endif; ?>
        <?php if (is_array($templates)): ?>
        <tr>
          <th>Templates</th>
          <td>
            <?php if (!$templates['readable']): ?>
              Luster couldn't read its record of template imports, so it can't say whose templates came over.
            <?php else: ?>
              <?php if ($templates['site'] !== null): ?>
                Site-wide templates: imported on <?= View::e($day($templates['site']['date'])) ?> (<a href="<?= $b ?>/admin/import/runs/<?= (int) $templates['site']['run'] ?>" class="link">import #<?= (int) $templates['site']['run'] ?></a>).
              <?php else: ?>
                Site-wide templates: Luster has no saved record of a template import for them (none was made, or its record was deleted).
              <?php endif; ?>
              <?php $tplCut = (int) ($templates['cut'] ?? 0); ?>
              <?php if ($templates['listings'] > 0): ?>
                <br><?= number_format(count($templates['covered'])) ?> of <?= number_format($templates['listings']) ?> listing<?= $templates['listings'] === 1 ? '' : 's' ?> <?= $tplCut > 0 ? 'this report kept' : 'in this import' ?> <?= count($templates['covered']) === 1 ? 'has' : 'have' ?> a template import on record.
                <?php $coveredShown = array_slice($templates['covered'], 0, 20); ?>
                <?php if ($coveredShown !== []): ?>
                  <br><span class="text-muted"><?= View::e(implode(', ', array_map(static fn(array $c): string => $c['title'] . ' (' . $day($c['date']) . ')', $coveredShown))) ?><?= count($templates['covered']) > 20 ? ' and ' . number_format(count($templates['covered']) - 20) . ' more' : '' ?></span>
                <?php endif; ?>
                <?php if ($templates['none'] !== []): ?>
                  <br>Luster has no saved record of a template import for <?= count($templates['none']) === 1 ? 'this listing' : 'these listings' ?> (none was made, or its record was deleted):
                  <span class="text-muted"><?= View::e(implode(', ', array_slice($templates['none'], 0, 20))) ?><?= count($templates['none']) > 20 ? ' and ' . number_format(count($templates['none']) - 20) . ' more' : '' ?></span>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($tplCut > 0): ?>
                <br>This report was too big to keep every listing, so it left out <?= number_format($tplCut) ?> more. Luster can't say whether their templates were imported.
              <?php endif; ?>
            <?php endif; ?>
            <br>Your templates come over separately: <a href="<?= $b ?>/admin/import/fanatically/templates" class="link">Import Fanatically Templates</a>.
          </td>
        </tr>
        <?php endif; ?>
        <?php if (in_array($source, ['fanatically', 'enthusiast', 'listing-admin', 'codesort'], true)): ?>
        <tr>
          <th>Old pages</th>
          <td>
            Not switched over yet. Your old <?= $srcName ?> pages keep running <?= $srcName ?> until you put the bridge files in place:
            <?php if ($source === 'fanatically'): ?>
              the <a href="<?= $b ?>/admin/collective/fanatically-bridges" class="link">Fanatically Bridge</a> page has them, and says which ones your pages need.
            <?php else: ?>
              they're under <a href="<?= $b ?>/admin/collective" class="link">Migration &amp; Bridges</a> on the Collective page.
            <?php endif; ?>
          </td>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ──── RESULT TABLE ───────────────────────────────────────────────── -->
<div class="card card--gradient">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('import') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Import Details</div>
      <div class="panel-header-sub">See what was added, what was skipped, and whether any images or records need attention.</div>
    </div>
  </div>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th style="min-width:160px">Data Type</th>
          <th class="table-num">Imported</th>
          <th class="table-num">Skipped</th>
          <th>Notes / Errors</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($result->rows as $row): ?>
        <?php
          $hasSkipDetail = !empty($row['skipped_items']);
          $skipItems     = $row['skipped_items'] ?? [];
          $skipCount     = count($skipItems);
          $totalSkipped  = $row['skipped'];
          // A row split four ways lists every item it skipped with a reason, and its
          // skipped number counts unchanged rows too, so only its list is counted.
          $hasFour       = ImportResult::hasFourCounts($row);
          $listedSkipped = $hasFour ? $skipCount + (int) ($row['cut']['skipped_items'] ?? 0) : $totalSkipped;
          $overflow      = max(0, $listedSkipped - $skipCount); // items not in the list: capped by the importer, or cut from the saved report
          $showItems     = array_slice($skipItems, 0, 50);
          $moreInArray   = $skipCount - count($showItems);
          $cutWarnings   = (int) ($row['cut']['warnings'] ?? 0);
          $cutErrors     = (int) ($row['cut']['errors'] ?? 0);
        ?>
        <tr>
          <td class="<?= $hasSkipDetail ? 'nowrap' : '' ?>" style="font-weight:600"><?= View::e($row['type']) ?></td>
          <td class="table-num<?= $hasSkipDetail ? ' nowrap' : '' ?>"><?= (int)$row['imported'] === 0 ? '<span class="text-dim">' . number_format($row['imported']) . '</span>' : number_format($row['imported']) ?><?php if ($hasFour && (int) $row['imported'] > 0): ?><span class="mem-url"><?= number_format((int) $row['created']) ?> new, <?= number_format((int) $row['updated']) ?> updated</span><?php endif; ?></td>
          <td class="table-num<?= $hasSkipDetail ? ' nowrap' : '' ?>"><?= (int)$totalSkipped  === 0 ? '<span class="text-dim">' . number_format($totalSkipped)  . '</span>' : number_format($totalSkipped) ?><?php if ($hasFour && (int) $totalSkipped > 0): ?><span class="mem-url"><?= number_format((int) $row['unchanged']) ?> unchanged, <?= number_format((int) $row['not_imported']) ?> not imported</span><?php endif; ?></td>
          <td class="table-cell-notes">
            <?php foreach ($row['warnings'] as $w): ?>
              <span class="text-muted"><?= View::e($w) ?></span><br>
            <?php endforeach; ?>
            <?php if ($cutWarnings > 0): ?>
              <span class="text-muted">&hellip; and <?= number_format($cutWarnings) ?> more note<?= $cutWarnings === 1 ? '' : 's' ?> that didn't fit in the saved report.</span><br>
            <?php endif; ?>
            <?php foreach ($row['errors'] as $e): ?>
              <span style="color:var(--danger);display:inline-flex;align-items:center;gap:.3rem"><?= View::icon('alert') ?> <?= View::e($e) ?></span><br>
            <?php endforeach; ?>
            <?php if ($cutErrors > 0): ?>
              <span style="color:var(--danger)">&hellip; and <?= number_format($cutErrors) ?> more error<?= $cutErrors === 1 ? '' : 's' ?> that didn't fit in the saved report.</span><br>
            <?php endif; ?>
            <?php if ($hasSkipDetail): ?>
              <?php if (!empty($row['warnings']) || !empty($row['errors'])): ?><br><?php endif; ?>
              <button type="button" class="skip-toggle btn btn-xs btn-quaternary" data-target="skip-<?= md5($row['type']) ?>">
                View <?= number_format($listedSkipped) ?> skipped item<?= $listedSkipped !== 1 ? 's' : '' ?> <span class="skip-toggle-arrow">&#9658;</span>
              </button>
            <?php elseif (empty($row['warnings']) && empty($row['errors']) && $cutWarnings === 0 && $cutErrors === 0): ?>
              <span class="text-dim">&mdash;</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php if ($hasSkipDetail): ?>
        <tr class="is-hidden" id="skip-<?= md5($row['type']) ?>">
          <td colspan="4" class="skip-detail-cell">
            <div class="skip-detail-inner">
              <div class="skip-detail-head">
                Skipped <?= View::e($row['type']) ?>
                <?php if ($listedSkipped > 50 || $overflow > 0): ?>
                  <span style="font-weight:400;text-transform:none;letter-spacing:0">&mdash; Showing <?= count($showItems) ?> of <?= number_format($listedSkipped) ?><br>
                  <a href="<?= $reportHref ?>" class="link">Download the report</a> for the rest it kept</span>
                <?php endif; ?>
              </div>
              <table class="data-table">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Reason</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($showItems as $si): ?>
                  <tr>
                    <td><?= View::e($si['label']) ?></td>
                    <td class="text-muted"><?= View::e($si['reason']) ?></td>
                  </tr>
                  <?php endforeach; ?>
                  <?php if ($moreInArray + $overflow > 0): ?>
                  <tr>
                    <td colspan="2" class="text-muted">
                      &hellip; and <?= number_format($moreInArray + $overflow) ?> more &mdash;
                      <a href="<?= $reportHref ?>" class="link">download the report</a>
                    </td>
                  </tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </td>
        </tr>
        <?php endif; ?>
        <?php endforeach; ?>
        <?php foreach ($result->imageRows as $row): ?>
        <tr>
          <td><?= View::e($row['type']) ?></td>
          <td class="table-num"><?= number_format($row['copied']) ?></td>
          <td class="table-num"><?= number_format($row['skipped']) ?></td>
          <td class="table-cell-notes">
            <?php
              // Pictures that weren't copied because they didn't need to be (the Fanatically importer's rows).
              $pictureNotes = array_filter([
                  (int) ($row['already'] ?? 0) > 0 ? number_format((int) $row['already']) . ' already there' : '',
                  (int) ($row['kept'] ?? 0) > 0 ? number_format((int) $row['kept']) . ' kept as they were' : '',
                  count($row['replaced_images'] ?? []) > 0 ? number_format(count($row['replaced_images'])) . ' replaced' : '',
              ]);
              $cutErrors = (int) ($row['cut']['errors'] ?? 0);
            ?>
            <?php foreach ($row['errors'] as $e): ?>
              <span style="color:var(--danger);display:inline-flex;align-items:center;gap:.3rem"><?= View::icon('alert') ?> <?= View::e($e) ?></span><br>
            <?php endforeach; ?>
            <?php if ($cutErrors > 0): ?>
              <span style="color:var(--danger)">&hellip; and <?= number_format($cutErrors) ?> more error<?= $cutErrors === 1 ? '' : 's' ?> that didn't fit in the saved report.</span><br>
            <?php endif; ?>
            <?php if ($pictureNotes !== []): ?>
              <span class="text-dim"><?= View::e(implode(' · ', $pictureNotes)) ?></span>
            <?php elseif (empty($row['errors']) && $cutErrors === 0): ?>
              <span class="text-dim">&mdash;</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php
  // CodeSort checks each code's image itself and lists only the ones without one.
  $missingImages = [];
  $missingCut    = 0;
  foreach ($result->rows as $row) {
      $missingImages = array_merge($missingImages, $row['missing_images'] ?? []);
      $missingCut   += (int) ($row['cut']['missing_images'] ?? 0);
  }
  $missingShown = array_slice($missingImages, 0, 20);
  $missingTotal = count($missingImages) + $missingCut;
?>
<?php if ($missingTotal > 0): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div>
      <strong><?= $missingTotal === 1 ? '1 code has' : number_format($missingTotal) . ' codes have' ?> no image yet.</strong>
      <ul class="callout-list">
        <?php foreach ($missingShown as $label): ?>
          <li><?= View::e($label) ?></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($missingTotal > count($missingShown)): ?>
        <span>&hellip; and <?= number_format($missingTotal - count($missingShown)) ?> more &mdash; <a href="<?= $reportHref ?>" class="link">download the report</a>.</span>
      <?php endif; ?>
      <p class="m-0 mt-sm"><strong>To get their images:</strong> <?= View::e(ImportResult::MISSING_IMAGES_ADVICE) ?></p>
    </div>
  </div>
<?php endif; ?>
<?php
  // Pictures an importer couldn't copy, each with why (the Fanatically importer's image rows).
  $notCopiedList   = [];
  $notCopiedCut    = 0;
  $notCopiedAdvice = '';
  $replaced        = [];
  $replacedCut     = 0;
  foreach ($result->imageRows as $row) {
      $rowMissing    = $row['missing_images'] ?? [];
      $notCopiedList = array_merge($notCopiedList, $rowMissing);
      $notCopiedCut += (int) ($row['cut']['missing_images'] ?? 0);
      if ($notCopiedAdvice === '' && $rowMissing !== []) {
          $notCopiedAdvice = (string) ($row['missing_advice'] ?? '');
      }
      $replaced     = array_merge($replaced, $row['replaced_images'] ?? []);
      $replacedCut += (int) ($row['cut']['replaced_images'] ?? 0);
  }
  $notCopiedShown = array_slice($notCopiedList, 0, 20);
  $notCopiedTotal = count($notCopiedList) + $notCopiedCut;
  $replacedShown  = array_slice($replaced, 0, 20);
  $replacedTotal  = count($replaced) + $replacedCut;
?>
<?php if ($replacedTotal > 0): ?>
  <div class="callout callout-info">
    <?= View::icon('image') ?>
    <div>
      <strong><?= $replacedTotal === 1 ? '1 picture was replaced' : number_format($replacedTotal) . ' pictures were replaced' ?> with Fanatically's.</strong>
      Overwrite gives each record Fanatically's picture when the one in Luster is different. Your old file is still in Luster's uploads folder.
      <ul class="callout-list">
        <?php foreach ($replacedShown as $label): ?>
          <li><?= View::e($label) ?></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($replacedTotal > count($replacedShown)): ?>
        <span>&hellip; and <?= number_format($replacedTotal - count($replacedShown)) ?> more &mdash; <a href="<?= $reportHref ?>" class="link">download the report</a>.</span>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
<?php if ($notCopiedTotal > 0): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div>
      <strong><?= $notCopiedTotal === 1 ? '1 picture wasn\'t copied.' : number_format($notCopiedTotal) . ' pictures weren\'t copied.' ?></strong>
      <ul class="callout-list">
        <?php foreach ($notCopiedShown as $label): ?>
          <li><?= View::e($label) ?></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($notCopiedTotal > count($notCopiedShown)): ?>
        <span>&hellip; and <?= number_format($notCopiedTotal - count($notCopiedShown)) ?> more &mdash; <a href="<?= $reportHref ?>" class="link">download the report</a>.</span>
      <?php endif; ?>
      <?php if ($notCopiedAdvice !== ''): ?>
        <p class="m-0 mt-sm"><strong>To get them:</strong> <?= View::e($notCopiedAdvice) ?></p>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<!-- ──── THE LISTING MAP (Fanatically) ──────────────────────────────── -->
<?php if ($result->listingMap !== [] || $result->listingMapCut > 0): ?>
<?php
  $mapWords = ['new' => 'New', 'updated' => 'Updated', 'kept' => 'Kept as it was', 'not_imported' => 'Not imported'];
  $mapBadge = ['new' => 'badge-current', 'updated' => 'badge-info', 'kept' => 'badge-inactive', 'not_imported' => 'badge-error'];
  $mapTotal = count($result->listingMap) + $result->listingMapCut;
?>
<details class="card chevron">
  <summary class="chevron-head">Each listing (<?= number_format($mapTotal) ?>)</summary>
  <div class="chevron-body">
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th class="table-num"><?= $srcName ?> #</th>
            <th>Listing</th>
            <th>In Luster</th>
            <th>What happened</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($result->listingMap as $entry): ?>
          <tr>
            <td class="table-num"><?= (int) $entry['id'] ?></td>
            <td><?= View::e($entry['title']) ?></td>
            <td>
              <?php if ($entry['luster_id'] !== null): ?>
                <a href="<?= $b ?>/admin/listings/<?= (int) $entry['luster_id'] ?>/edit" class="link">#<?= (int) $entry['luster_id'] ?></a>
              <?php else: ?>
                <span class="text-dim">&mdash;</span>
              <?php endif; ?>
            </td>
            <td>
              <span class="badge <?= View::e($mapBadge[$entry['outcome']] ?? 'badge-inactive') ?>"><?= View::e($mapWords[$entry['outcome']] ?? $entry['outcome']) ?></span>
              <?php if ($entry['reason'] !== ''): ?>
                <span class="text-muted"><?= View::e($entry['reason']) ?></span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if ($result->listingMapCut > 0): ?>
          <tr>
            <td colspan="4" class="text-muted">&hellip; and <?= number_format($result->listingMapCut) ?> more that didn't fit in the saved report.</td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</details>
<?php endif; ?>

<!-- ──── WHAT COMES OVER (Fanatically) ──────────────────────────────── -->
<?php if ($report !== null && $report->dispositions !== []): ?>
<details class="card chevron">
  <summary class="chevron-head">What comes over from Fanatically</summary>
  <div class="chevron-body">
    <?php foreach (FanaticallyDispositions::STATE_LABELS as $stateKey => $stateLabel): ?>
      <?php $kinds = array_values(array_filter($report->dispositions, static fn(array $d): bool => $d['state'] === $stateKey)); ?>
      <?php if ($kinds !== []): ?>
        <p class="m-0 mt-sm"><strong><?= View::e($stateLabel) ?></strong></p>
        <ul class="callout-list">
          <?php foreach ($kinds as $d): ?>
            <li><strong><?= View::e($d['kind']) ?>:</strong> <?= View::e($d['how']) ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
</details>
<?php endif; ?>

<!-- ──── WHAT WAS PICKED ────────────────────────────────────────────── -->
<?php if ($details !== []): ?>
<details class="card chevron">
  <summary class="chevron-head">About this import</summary>
  <div class="chevron-body">
    <div class="table-wrap">
      <table class="data-table">
        <tbody>
          <?php foreach ($details as [$label, $value]): ?>
          <tr>
            <th style="width:12rem"><?= View::e($label) ?></th>
            <td><?= View::e($value) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</details>
<?php endif; ?>

<!-- ──── ACTIONS ────────────────────────────────────────────────────── -->
<div class="actions-row actions-row--wrap" style="justify-content:space-between;margin-top:1.5rem">
  <?php if ($inWizard): ?>
    <a href="<?= $b ?>/admin/import" class="btn btn-secondary">&larr; Run Another Import </a>
    <div class="actions-row">
      <?php if ($runId !== null): ?>
        <a href="<?= $b ?>/admin/import/history" class="btn btn-quaternary">Import History</a>
      <?php endif; ?>
      <a href="<?= $b ?>/admin" class="btn btn-primary">Go to Dashboard &rarr;</a>
    </div>
  <?php else: ?>
    <a href="<?= $b ?>/admin/import/history" class="btn btn-secondary">&larr; Import History</a>
    <?php if ($runId !== null): ?>
      <form method="POST" action="<?= $b ?>/admin/import/runs/<?= (int) $runId ?>/delete"
            data-confirm="Delete this import's report? The import itself stays as it is.">
        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
        <button type="submit" class="btn btn-danger btn-sm"><?= View::icon('delete') ?> Delete Report</button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</div>

</div>
