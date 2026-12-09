<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Shows an owner's email next to the version without its password, so they can
 confirm the change. Nothing is saved until they press the button.
*/

declare(strict_types=1);

use Luster\Core\View;

$b = rtrim(View::e($base_url ?? ''), '/');
?>

<div class="card card--gradient">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('email') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Stop this email sending a password</div>
      <div class="panel-header-sub"><?= View::e($email_label) ?> &middot; <?= View::e($where) ?></div>
    </div>
  </div>

  <div class="card-body">
    <p>Here's your email next to what Luster suggests instead. Nothing changes until you press the button, and you can undo it afterwards.</p>

    <?php if (!empty($suggestion['removed'])): ?>
      <div class="summary-stack">
        <div class="field-label summary-label">What comes out</div>
        <ul class="summary-list">
          <?php foreach ($suggestion['removed'] as $piece): ?>
            <li class="diff-del"><?= View::e($piece) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="collective-columns">
      <div class="email-preview-panel">
        <div class="email-preview-panel-head">Your email now</div>
        <div class="email-preview-panel-body">
          <div class="email-preview-label">Subject</div>
          <div class="email-preview-subject"><?= View::e($row->subject) ?></div>
          <div class="email-preview-label">Body</div>
          <pre class="email-preview-pre"><?= htmlspecialchars($row->body, ENT_QUOTES, 'UTF-8') ?></pre>
        </div>
      </div>
      <div class="email-preview-panel">
        <div class="email-preview-panel-head">Luster's suggestion <span>(not saved yet)</span></div>
        <div class="email-preview-panel-body">
          <div class="email-preview-label">Subject</div>
          <div class="email-preview-subject"><?= View::e($suggestion['subject']) ?></div>
          <div class="email-preview-label">Body</div>
          <pre class="email-preview-pre"><?= htmlspecialchars($suggestion['body'], ENT_QUOTES, 'UTF-8') ?></pre>
        </div>
      </div>
    </div>
  </div>

  <div class="composer-footer">
    <form method="POST" action="<?= $b ?>/admin/email-templates/password-switch">
      <input type="hidden" name="_csrf"       value="<?= View::e($csrf_token ?? '') ?>">
      <input type="hidden" name="listing_id"  value="<?= (int) $listing_id ?>">
      <input type="hidden" name="type"        value="<?= View::e($type) ?>">
      <input type="hidden" name="fingerprint" value="<?= View::e($fingerprint) ?>">
      <button type="submit" class="btn btn-primary" data-once-submit="Saving...">Use Luster's Suggestion</button>
    </form>
    <a href="<?= View::e($edit_url) ?>" class="btn btn-tertiary">Edit it myself instead</a>
    <a href="<?= $b ?>/admin/emails?tab=templates#password-emails" class="btn btn-quaternary">&larr; Back to Email Templates</a>
  </div>
</div>
