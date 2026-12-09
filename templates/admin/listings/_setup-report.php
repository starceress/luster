<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What Add Listing or Finish Setting Up couldn't do, shown once on the Edit page.
 Expects $listing_setup_report: empty, or a summary and a list of lines.

 A callout, not an .alert: admin.js turns every .alert into a toast that fades
 away, and the owner has to be able to read and act on each line.
*/
use Luster\Core\View;
?>
<?php if (($listing_setup_report ?? []) !== []): ?>
<div class="callout callout-warn" role="status">
  <?= View::icon('alert') ?>
  <div>
    <strong><?= View::e((string) ($listing_setup_report['summary'] ?? '')) ?></strong>
    <?php if (($listing_setup_report['lines'] ?? []) !== []): ?>
    <ul style="margin:.5rem 0 0 1.25rem">
      <?php foreach ($listing_setup_report['lines'] as $line): ?>
      <li><?= View::e((string) $line) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
