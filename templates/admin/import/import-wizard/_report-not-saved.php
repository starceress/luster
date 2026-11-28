<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import wizard -- the note shown when an import's report couldn't be kept in its
 history (lstr_import_runs), so the page is showing the session's copy. Expects
 $notSaved: '' (saved), 'no_table' (Migrations 117 and 118 haven't run) or 'not_saved'.
 With the session's copy, $otherRun can name a run Luster couldn't place against
 it (ImportController::currentRun()): one of this source by this admin, started
 since the last Preview, that may have come before or after this one.
*/
use Luster\Core\View;
?>
<?php if ($notSaved !== ''): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div>
      <?php if ($notSaved === 'no_table'): ?>
        <strong>This report wasn't saved.</strong> Luster needs a database update before it can keep import reports: run the migration page (Luster needs Migrations 117 and 118). The report stays here until you go back to Import Data or start another import, so download it if you want to keep a copy.
      <?php else: ?>
        <strong>Luster couldn't save this report.</strong> It stays here until you go back to Import Data or start another import, so download it if you want to keep a copy.
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
<?php if (is_int($otherRun ?? null)): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div>
      <strong>This may not be your latest import.</strong> Luster also has a record of another <?= View::e((string) ($source_name ?? '')) ?> import you started after your last Preview (<a href="<?= rtrim(View::e($base_url), '/') ?>/admin/import/runs/<?= (int) $otherRun ?>" class="link">number <?= (int) $otherRun ?> in Luster's import history</a>), and it couldn't tell whether that one came before or after this one.
    </div>
  </div>
<?php endif; ?>
