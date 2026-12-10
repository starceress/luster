<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Shared "One-Time Setup" embed snippet block, included by the Full Embed Wizard,
 the Collective Embed Snippets page, and Edit Listing's Website Setup tab. Renders
 the two copy-paste setup lines every embed depends on (the LUSTER_EMBED bootstrap
 line and the stylesheet <link>). Expects $setupLine1 and $setupLine5 to be set
 before inclusion. Optional: $setupAsWizardStep (bool, default false) swaps the
 title between a numbered wizard-step node (Full Embed Wizard, step 1 of 3) and a
 bare heading (the other two pages, which have no further steps); $setupShowHelp
 (bool, default true) toggles the "?" tooltip icons explaining what each line does.
*/

use Luster\Core\View;

$setupAsWizardStep ??= false;
$setupShowHelp     ??= true;
?>
<div class="ec-setup-top">
  <div class="ec-setup-head">
    <?php if ($setupAsWizardStep): ?>
      <div class="wizard-step-node wizard-step-node--active ec-setup-step" id="ec-step1-node">
        <div class="wizard-step-bubble">1</div>
        <span class="wizard-step-label"
              data-step-sub="Paste both into your header, once."><span class="ec-step-title">Include This <span class="badge badge-error badge-inline-sm">Required!</span></span></span>
      </div>
    <?php else: ?>
      <strong class="ec-step-title">Include This <span class="badge badge-error badge-inline-sm">Required!</span></strong>
    <?php endif; ?>
  </div>

  <div class="ec-setup-head">
    <p style="margin:0; color: var(--text-muted);">Paste this as the very first line of your header.php, above <code>&lt;!doctype&gt;</code> or <code>&lt;html&gt;</code>:<?php if ($setupShowHelp): ?> <span class="ec-setup-help" data-desc="Connects your page to Luster, so every snippet works. It also serves Luster's stylesheet and images without showing visitors where Luster lives on your server.">?</span><?php endif; ?></p>
    <button type="button" class="btn btn-primary btn-xs es-copy ml-auto" data-snippet="<?= View::e($setupLine1) ?>">Copy</button>
  </div>
  <div class="ec-setup-snip">
    <div class="ec-setup-snip-line"><code><?= View::e($setupLine1) ?></code></div>
  </div>

  <div class="ec-setup-head">
    <p style="margin:0; color: var(--text-muted);">Paste this inside <code>&lt;head&gt;</code>, above your own stylesheet links:<?php if ($setupShowHelp): ?> <span class="ec-setup-help" data-desc="Gives every snippet Luster's default look. Placing this above your own stylesheets lets your site's CSS override Luster's defaults. (?luster_css keeps Luster's folder hidden from visitors.)">?</span><?php endif; ?></p>
    <button type="button" class="btn btn-primary btn-xs es-copy ml-auto" data-snippet="<?= View::e($setupLine5) ?>">Copy</button>
  </div>
  <div class="ec-setup-snip">
    <div class="ec-setup-snip-line"><code><?= View::e($setupLine5) ?></code></div>
  </div>
</div>
