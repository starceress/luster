<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin bulk email preview page: the one confirm step before a bulk email goes out.
 Shows a real recipient's finished email (filled in exactly as it's sent), who it
 goes to, anything typed like a token that Luster doesn't fill, and Send or Edit
 Message. Send carries a one-time key the server keeps with this preview.
*/

declare(strict_types=1);

use Luster\Core\View;

$b = rtrim(View::e($base_url ?? ''), '/');
$draftFields = static function () use ($csrf_token, $listing_id, $subject, $body): string {
    return '<input type="hidden" name="_csrf" value="' . View::e($csrf_token ?? '') . '">'
        . '<input type="hidden" name="listing_id" value="' . (int) $listing_id . '">'
        . '<input type="hidden" name="subject" value="' . View::e($subject) . '">'
        . '<input type="hidden" name="body" value="' . View::e($body) . '">';
};
?>

<div class="card card--gradient">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('send') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Confirm Send</div>
      <div class="panel-header-sub">Check who it goes to and how it reads, then send it or go back and edit it.</div>
    </div>
  </div>

  <?php if (($notice ?? '') !== ''): ?>
    <div class="callout callout-warn"><?= View::icon('caution') ?><div><?= View::e($notice) ?></div></div>
  <?php endif; ?>

  <div class="db-info-grid summary-grid">
    <div>
      <div class="field-label summary-label">Send to</div>
      <div><?= View::e($listing_title) ?></div>
    </div>
    <div>
      <div class="field-label summary-label">Recipients</div>
      <div><strong><?= (int) $total ?></strong> unique address<?= $total !== 1 ? 'es' : '' ?></div>
    </div>
  </div>

  <?php if (!empty($sample)): ?>
  <div class="summary-stack">
    <div class="field-label summary-label">Sample recipients</div>
    <ul class="summary-list">
      <?php foreach ($sample as $addr): ?>
        <li><?= View::e($addr) ?></li>
      <?php endforeach; ?>
      <?php if ($total > count($sample)): ?>
        <li class="summary-list-more">&hellip; and <?= $total - count($sample) ?> more</li>
      <?php endif; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php if (!empty($unknown_tokens)): ?>
    <div class="callout callout-warn"><?= View::icon('caution') ?><div>These aren&rsquo;t tokens Luster knows, so they&rsquo;ll be sent as typed: <?= View::e(implode(', ', $unknown_tokens)) ?>.</div></div>
  <?php endif; ?>

  <?php if ($total === 0): ?>
    <div class="alert alert-error">No approved members to send to. Nothing will be sent.</div>
  <?php elseif (!empty($over_limit)): ?>
    <div class="alert alert-error"><?= View::e($over_limit_message ?? '') ?></div>
  <?php endif; ?>

  <?php if ($example !== null): ?>
  <div class="summary-stack" id="bulk-example">
    <div class="field-label summary-label">
      Example: <?= $example['name'] !== '' ? View::e($example['name']) . ' &lt;' . View::e($example['email']) . '&gt;' : View::e($example['email']) ?>, from <?= View::e($example['listing']) ?>
    </div>
    <div class="composer-block">
      <div class="composer-row">
        <span class="composer-label">Subject</span>
        <span class="composer-val" id="bulk-example-subject"><?= View::e($example['subject']) ?></span>
      </div>
    </div>
    <div class="summary-preview"><pre id="bulk-example-body"><?= View::e($example['body']) ?></pre></div>
    <p class="form-hint">Each recipient gets their own copy, with the tokens filled in for them.</p>
  </div>
  <?php endif; ?>

  <div class="composer-footer">
    <?php if (($send_key ?? '') !== ''): ?>
    <form method="POST" action="<?= $b ?>/admin/emails/send" id="send-form">
      <?= $draftFields() ?>
      <input type="hidden" name="send_key" value="<?= View::e($send_key) ?>">
      <button type="submit" class="btn btn-primary" data-once-submit="Sending...">
        <?= View::icon('send') ?> Send to <?= (int) $total ?> Recipient<?= $total !== 1 ? 's' : '' ?>
      </button>
    </form>
    <?php endif; ?>
    <form method="POST" action="<?= $b ?>/admin/emails/edit">
      <?= $draftFields() ?>
      <button type="submit" class="btn btn-quaternary">&larr; Edit Message</button>
    </form>
  </div>
</div>
