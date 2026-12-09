<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Fanatically template rescue -- step 4, the report: what one import did, kept for an
 hour after it (one import per upload). Every file of the upload is in it, by what
 happened to it (TemplateRescueGroups, with the import's record): what came over,
 and where; what was picked but not saved, because it came out the same as the
 Global Template saved with it; what could have come over but wasn't picked; the
 Global Templates still waiting for their folders; and then the preview's own lists
 (_fanatically-templates-lists.php), with the same downloads.

 Every download link names this upload (upload=), like the preview's.
*/
use Luster\Core\View;
use Luster\Import\TemplateRescueGroups;

require __DIR__ . '/_fanatically-templates-common.php';

// The lines at a place in Luster, by what happened there.
$atPlace = [];
foreach ($lines as $line) {
    if ($line['dest'] !== null) {
        $atPlace[$line['group']][] = $line;
    }
}
// The row the import took for each place it saved (or skipped).
$takenAt = [];
foreach (['saved', 'skipped'] as $what) {
    foreach ((array) ($imported[$what] ?? []) as $destId => $taken) {
        $takenAt[(string) $destId] = (int) $taken['row'];
    }
}
// A place as the import named it (a listing may have been renamed since), else as it's named now.
$placeLabel = static function (array $line) use ($imported, $destinations): string {
    $dest = (string) $line['dest'];
    return (string) ($imported['saved'][$dest]['label'] ?? $imported['skipped'][$dest]['label'] ?? $destinations[$dest]['label'] ?? $dest);
};
// A line's download: its part, as Luster would save it there.
$downloadOf = static function (array $line, array $t) use ($download): string {
    return $download . '&amp;id=' . (int) $line['row'] . (isset($t['dest']) ? '&amp;dest=' . View::e((string) $t['dest']) : '');
};
$pinned = (array) ($imported['pinned'] ?? []);
?>

<div class="page-topbar">
  <a href="<?= $b ?>/admin/import/fanatically/templates" class="link">&larr; Back to Import Fanatically Templates</a>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">Here's what happened to every file in your ZIP. This report and its downloads are kept for an hour after the import, so download what you still need to copy by hand before then. To import more from this ZIP, upload it again.</p>
    <p class="form-hint">One download has it all: every file below that's left to copy by hand, each at its path in your ZIP exactly as you wrote it, and a <code>report.txt</code> of this page to keep.</p>
    <a href="<?= $b ?>/admin/import/fanatically/templates/bundle?upload=<?= View::e($upload) ?>" class="btn btn-secondary">Download everything to copy by hand</a>
  </div>
</div>

<h2 class="section-heading">Imported</h2>
<div class="card card--gradient">
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Saved to</th>
        <th>From your ZIP</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ([TemplateRescueGroups::IMPORTED, TemplateRescueGroups::SKIPPED] as $group): ?>
      <?php foreach ($atPlace[$group] ?? [] as $line): ?>
        <?php $t = $lineRow($line); ?>
        <tr>
          <td>
            <strong><?= View::e($placeLabel($line)) ?></strong>
            <?php if ($group === TemplateRescueGroups::SKIPPED): ?>
              <p class="form-hint">Not saved: it came out the same as the Global Template you imported, and this listing had no template of its own, so it shows that one.</p>
            <?php endif; ?>
          </td>
          <td>
            <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
            <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
            <?php if (!empty($t['made_of'])): ?>
              <div class="form-hint"><?= View::e((string) $t['made_of']) ?></div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($pinned !== []): ?>
  <div class="card-body">
    <?php foreach ($pinned as $label): ?>
      <p class="form-hint">Kept <?= View::e((string) $label) ?> looking the way it did, with a template of its own.</p>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<?php if (!empty($atPlace[TemplateRescueGroups::READY])): ?>
<h2 class="section-heading">Ready, not imported</h2>
<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">These could have come over, but weren't picked. Upload the ZIP again to import them, or download one as Luster would save it.</p>
  </div>
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Could go to</th>
        <th>From your ZIP</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($atPlace[TemplateRescueGroups::READY] as $line): ?>
      <?php
        $t       = $lineRow($line);
        $instead = $takenAt[(string) $line['dest']] ?? null;
      ?>
      <tr>
        <td><strong><?= View::e($placeLabel($line)) ?></strong></td>
        <td>
          <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
          <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
          <?php if ($instead !== null && isset($rows[$instead])): ?>
            <div class="form-hint">You picked <?= View::e($shortPath((string) $rows[$instead]['source_path'])) ?> here instead.</div>
          <?php endif; ?>
          <?php if (!empty($t['made_of'])): ?>
            <div class="form-hint"><?= View::e((string) $t['made_of']) ?></div>
          <?php endif; ?>
        </td>
        <td>
          <a href="<?= $downloadOf($line, $t) ?>" class="btn btn-xs btn-ghost">Download</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($atPlace[TemplateRescueGroups::WAITING])): ?>
<h2 class="section-heading">Global Templates waiting for their folders</h2>
<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">These couldn't be picked yet, because a listing folder with its own version of them wasn't matched to a listing. Upload the ZIP again and match every folder to import them.</p>
  </div>
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Could go to</th>
        <th>From your ZIP</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($atPlace[TemplateRescueGroups::WAITING] as $line): ?>
      <?php $t = $lineRow($line); ?>
      <tr>
        <td>
          <strong><?= View::e($placeLabel($line)) ?></strong>
          <?php if (!empty($destinations[(string) $line['dest']]['blocked'])): ?>
            <p class="form-hint"><?= View::e((string) $destinations[(string) $line['dest']]['blocked']) ?></p>
          <?php endif; ?>
        </td>
        <td>
          <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
          <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
        </td>
        <td>
          <a href="<?= $downloadOf($line, $t) ?>" class="btn btn-xs btn-ghost">Download</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>
<?php
// The lists below say how to bring the rest over from here: there's no folder form on the report.
$afterImport = true;
require __DIR__ . '/_fanatically-templates-lists.php';
?>
