<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Join Rules admin global rules editor. Configures the collective-wide rules text,
 whether fans must agree before joining, and (while they must) the gate type and gate
 label, for every listing that uses the global rules. Which listings those are is the
 Join Rules page's switch and each listing's own choice; a line at the top says it in
 words.
*/

declare(strict_types=1);

use Luster\Core\View;
use Luster\Support\RulesBodyRenderer;

/**
 * @var string $global_body
 * @var bool   $global_ask_agreement
 * @var string $global_gate_type
 * @var string $global_gate_label
 * @var string $rules_mode    the switch for every listing
 * @var int    $global_users  listings that use these rules
 * @var int    $listing_count every listing
 * @var string $success
 * @var string $error
 * @var string $base_url
 * @var string $csrf_token
 */

$b = rtrim(View::e($base_url), '/');

$defaultBody = RulesBodyRenderer::defaultBody();
$bodyVal     = $global_body !== '' ? $global_body : $defaultBody;

$currentGateType  = $global_gate_type  !== '' ? $global_gate_type  : 'checkbox';
$asksAgreement    = (bool) ($global_ask_agreement ?? true);
$defaultGateLabel = $currentGateType === 'button'
    ? 'Proceed'
    : 'Proceed';

$_users    = (int) ($global_users ?? 0);
$_listings = (int) ($listing_count ?? 0);
$_mode     = (string) ($rules_mode ?? 'per_listing');
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/rules" class="link">&larr; Back to Join Rules</a>
</div>

<?php if ($success !== ''): ?>
<div class="alert alert-success mb-xl"><?= View::e($success) ?></div>
<?php endif; ?>
<?php include LUSTER_BASE . '/templates/admin/_template-check-flash.php'; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-error" style="margin-bottom:1.25rem"><?= View::e($error) ?></div>
<?php endif; ?>

  <div class="composer-grid">

    <!-- ── Main form ──────────────────────────────────────────────────── -->
    <form method="POST" action="<?= $b ?>/admin/rules/global">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">

      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
          <?= View::icon('rules') ?>
          </div>
          <div class="panel-header-meta">
          <div class="panel-header-title">Global Join Rules HTML Template</div>
          <div class="panel-header-sub">Choose the HTML Luster prints for your Global Join Rules. These rules are applied as the default template throughout your entire collective unless overrided by custom per-listing join rules.</div>
          </div></div>
        <div class="card-body">

          <div class="callout callout-info">
            <?= View::icon('notes') ?>
            <span>
              <?php if ($_mode === 'off'): ?>
                Join Rules are off for every listing right now, so no listing shows these.
              <?php elseif ($_users === 0): ?>
                No listing uses these rules right now.
              <?php elseif ($_mode === 'every_listing'): ?>
                &ldquo;Every listing has rules&rdquo; is on: every listing without custom rules of its own uses these
                (<?= $_users ?> of <?= $_listings ?> listing<?= $_listings === 1 ? '' : 's' ?>).
              <?php else: ?>
                <?= $_users ?> listing<?= $_users === 1 ? ' is' : 's are' ?> set to use these rules.
              <?php endif; ?>
              Which listings use them is set on the <a href="<?= $b ?>/admin/rules" class="link">Join Rules page</a>.
            </span>
          </div>

          <div class="field-row">
            <label class="field-label" for="global-rules-body">
              Rules Template
            </label>
            <div>
              <textarea class="form form-mono" id="global-rules-body" name="body"
                        rows="16"
                        maxlength="10000"
                        spellcheck="false"><?= View::e($bodyVal) ?></textarea>
              <p class="form-hint">This is the default rules page fans see before they can join. It applies to every listing unless that listing has its own custom rules. You can use HTML and tokens like <code>{subject}</code> or <code>{gate_button}</code> to fill in listing details automatically. If you change this text, fans who already agreed will need to agree again next time they visit.</p>
              <div class="tpl-reset-row">
                <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="rules" data-textarea="global-rules-body"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
                <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="rules" data-textarea="global-rules-body">Check</button> &nbsp;
                <button type="button" class="btn btn-quaternary btn-xs" data-textarea="global-rules-body">Reset to Luster Default</button>
              </div>
            </div>
          </div>

          <div class="field-row">
            <label class="field-label" for="global-rules-ask-agreement">Agreement</label>
            <div>
              <label class="toggle-wrap">
                <input type="checkbox" id="global-rules-ask-agreement" name="ask_agreement" value="1"
                       <?= $asksAgreement ? 'checked' : '' ?>>
                <span class="toggle-label">Fans must agree before joining</span>
              </label>
              <p class="form-hint">When this is off, nobody on a listing using these rules is asked to agree, the rules gate shows nothing, and the join form never waits for it.</p>
            </div>
          </div>

          <div class="field-row" id="global-rules-gate-style-row" style="<?= $asksAgreement ? '' : 'display:none' ?>">
            <label class="field-label" for="global-rules-gate-type">Gate Style</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="global-rules-gate-type" name="gate_type">
                  <option value="checkbox" <?= $currentGateType === 'checkbox' ? 'selected' : '' ?>>Checkbox + Button</option>
                  <option value="button"   <?= $currentGateType === 'button'   ? 'selected' : '' ?>>Single Button</option>
                </select>
              </div>
              <p class="form-hint">&ldquo;Checkbox + Button&rdquo; shows a checkbox fans must tick before clicking the button. &ldquo;Single Button&rdquo; skips the checkbox &mdash; fans just click a button to agree and continue.</p>
            </div>
          </div>

          <div class="field-row" id="global-rules-gate-label-row" style="<?= $asksAgreement ? '' : 'display:none' ?>">
            <label class="field-label" for="global-rules-gate-label">Gate Label</label>
            <div>
              <input class="form" type="text" id="global-rules-gate-label" name="gate_label"
                     maxlength="255"
                     value="<?= View::e($global_gate_label) ?>"
                     placeholder="<?= View::e($defaultGateLabel) ?>">
              <p class="form-hint">The text on the agree button (e.g. &ldquo;I agree&rdquo; or &ldquo;Proceed&rdquo;). Leave blank to use the default.</p>
            </div>
          </div>

        </div><!-- /.card-body -->

        <div class="composer-footer">
          <button type="submit" class="btn btn-primary">Save Global Rules</button>
          <button type="reset" class="btn btn-quaternary">Reset</button>
        </div>
      </div><!-- /.card--gradient -->
    </form>

    <!-- ── Sidebar ────────────────────────────────────────────────────── -->
    <div class="composer-side">

      <?php
      $rules_tokens_textarea = 'global-rules-body';
      include LUSTER_BASE . '/templates/admin/addons/rules/_tokens.php';
      unset($rules_tokens_textarea);
      ?>

    </div><!-- /.composer-side -->
  </div><!-- /.composer-grid -->

<script type="application/json" id="luster-coltpl-defaults">
<?= json_encode(['global-rules-body' => $defaultBody], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
</script>

<script type="application/json" id="luster-coltpl-meta"><?= json_encode([
    'previewUrl' => $b . '/admin/rules/global/preview',
    'checkUrl'   => $b . '/admin/templates/check',
    'scope'      => 'global',
    'csrf'       => $csrf_token ?? '',
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>

<div id="coltpl-prev-modal" class="modal-backdrop is-hidden" style="display:none" role="dialog" aria-modal="true" aria-label="Template preview">
  <div class="modal modal--preview" style="max-width:680px;height:68vh">
    <div class="modal-header">
      <span id="coltpl-prev-title" class="modal-title">Preview</span>
      <div style="display:flex;align-items:center;gap:.5rem">
        <span id="coltpl-prev-spinner" style="display:none;font-size:.8rem;color:var(--text-muted)">Loading&hellip;</span>
        <button type="button" id="coltpl-prev-close" class="btn btn-tertiary btn-sm" aria-label="Close preview">&times;&ensp;Close</button>
      </div>
    </div>
    <div class="modal-body--iframe">
      <iframe id="coltpl-prev-iframe" title="Template preview" sandbox="allow-scripts"></iframe>
    </div>
  </div>
</div>
