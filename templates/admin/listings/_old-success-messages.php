<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Under a Success Message box (Edit Listing's, and Collective Templates'): a message
 still saved from before the contact form or affiliate application used the Success
 Message. Nothing reads those any more, so each is shown with how to keep using it.
 Expects $old_success_messages: empty, or 'contact' and/or 'affiliate' => the text;
 $old_success_owner names whose it is ("This listing" when not set).
 Read only: saving the Success Message never touches them.
*/
use Luster\Core\View;

$_oldMoments = [
    'contact'   => ['contact form', 'contact_sent'],
    'affiliate' => ['affiliate application', 'affiliate_apply_sent'],
];
?>
<?php foreach (($old_success_messages ?? []) as $_oldWhich => $_oldText): ?>
  <?php if (!isset($_oldMoments[$_oldWhich])) { continue; } ?>
  <?php [$_oldName, $_oldCond] = $_oldMoments[$_oldWhich]; ?>
<div class="callout callout-info mt-md">
  <?= View::icon('notes') ?>
  <div>
    <strong>Your old <?= View::e($_oldName) ?> message</strong>
    <p class="form-hint"><?= View::e($old_success_owner ?? 'This listing') ?> has a message saved for its <?= View::e($_oldName) ?> from before that form used the Success Message, and Luster doesn't show it any more. To keep using it, copy it into the box above, inside <code>{if_<?= View::e($_oldCond) ?>}...{/if_<?= View::e($_oldCond) ?>}</code>.</p>
    <textarea class="form form-mono" rows="3" readonly aria-label="Your old <?= View::e($_oldName) ?> message"><?= View::e((string) $_oldText) ?></textarea>
  </div>
</div>
<?php endforeach; ?>
