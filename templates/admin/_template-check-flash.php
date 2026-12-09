<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The line after a template or email save (AfterSave): which of the boxes just saved
 have a Problem or a Check, each a link that opens its Check panel (admin.js opens it
 in place; the link's address opens it when the page loads).

 Expects $template_check_flash: the line AfterSave::remember() kept, or null when
 there's nothing to say. $template_check_labels, when set, names each box by the
 label AfterSave has for it (the Emails page names its emails this way).
 $template_check_form, when set, shows the line only when it's from that form: Edit
 Listing has two, its Templates tab and its Join Rules, and each save lands on its
 own, so the line is shown there and not at the top of the page.

 A callout, not an .alert: admin.js turns every .alert into a toast that fades away,
 and these links have to stay on the page.
*/
use Luster\Core\View;

$_tcLine  = $template_check_flash ?? null;
$_tcHere  = is_array($_tcLine) && (($template_check_form ?? null) === null || ($_tcLine['form'] ?? null) === $template_check_form);
$_tcItems = $_tcHere && is_array($_tcLine['items'] ?? null) ? $_tcLine['items'] : [];
?>
<?php if ($_tcItems !== []): ?>
<div class="callout callout-warn" role="status">
  <?= View::icon('alert') ?>
  <div>
    <?= View::e((string) $_tcLine['lead']) ?>
<?php foreach ($_tcItems as $_tcAt => $_tcItem):
    $_tcCounts = [];
    $_tcProblems = (int) $_tcItem['problems'];
    $_tcChecks   = (int) $_tcItem['checks'];
    if ($_tcProblems > 0) {
        $_tcCounts[] = $_tcProblems . ($_tcProblems === 1 ? ' problem' : ' problems');
    }
    if ($_tcChecks > 0) {
        $_tcCounts[] = $_tcChecks . ($_tcChecks === 1 ? ' check' : ' checks');
    }
    $_tcName = (string) (($template_check_labels ?? [])[$_tcItem['label']] ?? $_tcItem['label']);
?>
    <a href="<?= View::e((string) $_tcItem['url']) ?>" class="link" data-check-open="<?= View::e((string) $_tcItem['box']) ?>"><?= View::e($_tcName . ' (' . implode(', ', $_tcCounts) . ')') ?></a><?= $_tcAt < count($_tcItems) - 1 ? ',' : '.' ?>
<?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
