<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The wizard's step 5 while Luster keeps what the import read (ImportKeeps): until
 when, Run Again With the Same Settings (the Preview again) and Forget the Old
 Database Now, and what Forget said. Shared by result.php and run-status.php.
 Expects $kept (null when nothing's kept for this run; its 'reads' is what Run
 again reads, for WhatItReads), $flash_success,
 $flash_error, $source, $base_url and $csrf_token.
*/
use Luster\Core\View;
use Luster\Import\WhatItReads;
$keptB   = rtrim(View::e($base_url), '/');
$keptSrc  = View::e($source);
$kept     = $kept ?? null;
$keptWhen = (string) ($admin_date_format ?? 'j M Y') . ' ' . (string) ($admin_time_format ?? 'H:i');
// What Run again reads (WhatItReads): the old database as it is now, or an upload.
$keptReads = is_array($kept) && is_array($kept['reads'] ?? null)
    ? WhatItReads::describe($kept['reads'], (string) ($admin_date_format ?? 'j M Y'), (string) ($admin_time_format ?? 'H:i'))
    : null;
?>
<?php if ((string) ($flash_success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e((string) $flash_success) ?></div>
<?php endif; ?>
<?php if ((string) ($flash_error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e((string) $flash_error) ?></div>
<?php endif; ?>
<?php if (is_array($kept)): ?>
<div class="callout callout-info">
  <?= View::icon('link') ?>
  <div>
    <strong>The old database stays connected until <?= View::e(date($keptWhen, (int) $kept['until'])) ?>.</strong>
    Luster keeps the connection and anything you uploaded for this import for 2 hours after it, so you can run it again with the same settings. Then it lets go of them by itself.
    <?php if ($keptReads !== null): ?>
      <div class="mt-sm">Run again reads <?= View::e($keptReads['reads']) ?>.<?php if ($keptReads['note'] !== ''): ?> <?= View::e($keptReads['note']) ?><?php endif; ?></div>
    <?php endif; ?>
    <div class="actions-row actions-row--wrap mt-sm">
      <a href="<?= $keptB ?>/admin/import/<?= $keptSrc ?>/preview" class="btn btn-secondary btn-sm">Run Again With the Same Settings</a>
      <form method="POST" action="<?= $keptB ?>/admin/import/<?= $keptSrc ?>/forget"
            data-confirm="Forget the old database now? Luster lets go of the connection and anything you uploaded for this import. To import again, you'd connect again.">
        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
        <button type="submit" class="btn btn-quaternary btn-sm">Forget the Old Database Now</button>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>
