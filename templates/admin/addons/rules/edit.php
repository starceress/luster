<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Join Rules admin per-listing editor. "Rules for this listing": Off, Use the global
 rules, or Custom rules; for Custom, the rules text (with token placeholders), "Fans
 must agree before joining", and, while they must agree, the gate type (checkbox or
 single button) and gate label. A note at the top says when the switch for every
 listing overrides this choice. Falls back to the default body template when no
 custom content has been set. Included in Edit Listing's Forms tab too, where it
 shows the editor only for Custom rules (without the choice) and otherwise a line
 saying where the rules come from.
*/

declare(strict_types=1);

use Luster\Core\View;
use Luster\Support\RulesBodyRenderer;

/**
 * @var \Luster\Models\Listing              $listing
 * @var int                                  $listing_id
 * @var \Luster\Addons\Rules\RuleSet|null    $rules      null = no rules yet
 * @var string                               $rules_mode      the switch for every listing (ActiveRules::modeFrom())
 * @var bool                                 $global_has_text whether the Global Rules Template has text
 * @var string                               $error
 * @var string                               $base_url
 * @var string                               $csrf_token
 */

$b = rtrim(View::e($base_url), '/');

$defaultBody = RulesBodyRenderer::defaultBody();
$bodyVal     = ($rules?->body ?? '') !== '' ? $rules->body : $defaultBody;

$currentGateType  = $rules?->gateType  ?? 'checkbox';
$defaultGateLabel = $currentGateType === 'button'
    ? 'Proceed'
    : 'Proceed';

// "Rules for this listing", as fans get it (ActiveRules): Use the global rules while on
// with use_global; Custom while on with text of its own; otherwise Off (custom rules
// with no text show nothing, so they're Off too).
$_rulesChoice = match (true) {
    $rules !== null && $rules->enabled && $rules->useGlobal       => 'global',
    $rules !== null && $rules->enabled && trim($rules->body) !== '' => 'custom',
    default                                                         => 'off',
};
$_rulesAsk      = $rules?->askAgreement ?? true;
$_rulesMode     = (string) ($rules_mode ?? 'per_listing');
$_globalHasText = (bool) ($global_has_text ?? true);
?>

<?php if (!($_rules_embedded ?? false)): ?>
<div class="toolbar">
  <a href="<?= $b ?>/admin/rules" class="link">&larr; Back to Join Rules</a>
</div>

<?php if ($error !== ''): ?>
<div class="alert alert-error mb-xl"><?= View::e($error) ?></div>
<?php endif; ?>

<?php if (isset($success) && $success !== ''): ?>
<div class="alert alert-success" style="margin-bottom:1.25rem"><?= View::e($success) ?></div>
<?php endif; ?>
<?php endif; ?>
<?php
// Inside Edit Listing, a save comes back to this section (?tab=rules), so its line is here.
$template_check_form = ($_rules_embedded ?? false) ? 'rules' : null;
include LUSTER_BASE . '/templates/admin/_template-check-flash.php';
unset($template_check_form);
?>

<?php
// Edit Listing's Forms tab (Join Rules plan, J4) has the editor for Custom rules only.
// Otherwise it says where this listing's rules come from, and links to the page that
// changes that. The choice itself (Off / Global / Custom) is made on the listing's own
// rules page, so the Forms tab never posts it, and a save there keeps it (editSave()).
$_rulesEmbedded  = (bool) ($_rules_embedded ?? false);
$_rulesFormsNote = null;
if ($_rulesEmbedded) {
    $_rulesFormsNote = match (true) {
        $_rulesMode === 'off'                                       => 'off-everywhere',
        $_rulesChoice === 'custom'                                  => null,
        $_rulesChoice === 'global', $_rulesMode === 'every_listing' => 'global',
        default                                                     => 'off',
    };
}
$_rulesOwnPage = $b . '/admin/rules/' . (int) $listing_id . '/edit';
?>

<?php if ($_rulesFormsNote !== null): ?>
  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('rules') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Join Rules</div>
        <div class="panel-header-sub">What this listing&rsquo;s fans see before they join.</div>
      </div>
    </div>
    <div class="card-body">
      <?php if ($_rulesFormsNote === 'off-everywhere'): ?>
      <p>Join Rules are off for every listing right now. To turn them back on, go to the <a href="<?= $b ?>/admin/rules" class="link">Join Rules page</a>.</p>
      <?php elseif ($_rulesFormsNote === 'global'): ?>
      <p>This listing uses the global rules<?= $_rulesChoice === 'off' ? ', because &ldquo;Every listing has rules&rdquo; is on' : '' ?>.
        Edit them on the <a href="<?= $b ?>/admin/rules/global" class="link">Global Rules Template</a>, or give this listing rules of its own on its <a href="<?= $_rulesOwnPage ?>" class="link">Join Rules page</a>.</p>
      <?php else: ?>
      <p>Join Rules are not currently enabled for this listing. To turn them on, go to its <a href="<?= $_rulesOwnPage ?>" class="link">Join Rules page</a>.</p>
      <?php endif; ?>
    </div>
  </div>
<?php else: ?>

  <div class="composer-grid">

    <!-- ── Main form ──────────────────────────────────────────────────── -->
    <form method="POST" action="<?= $b ?>/admin/rules/<?= (int) $listing_id ?>/edit" class="js-warn-unsaved">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
      <?php if ($_rules_embedded ?? false): ?>
      <input type="hidden" name="_redirect_to_listing" value="<?= (int) $listing_id ?>">
      <?php endif; ?>

      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
          <?= View::icon('rules') ?>
          </div>
          <div class="panel-header-meta">
          <div class="panel-header-title">Join Rules HTML Template</div>
          <div class="panel-header-sub">Choose what this listing&rsquo;s fans see before they join: no rules, the global rules, or rules of its own.</div>
          </div></div>
        <div class="card-body">

          <?php if ($_rulesMode === 'off'): ?>
          <div class="callout callout-info">
            <?= View::icon('notes') ?>
            <span>Join Rules are off for every listing right now (the switch on the <a href="<?= $b ?>/admin/rules" class="link">Join Rules page</a>). What you choose here is kept for when they&rsquo;re back on.</span>
          </div>
          <?php elseif ($_rulesMode === 'every_listing' && $_rulesChoice === 'off'): ?>
          <div class="callout callout-info">
            <?= View::icon('notes') ?>
            <span>&ldquo;Every listing has rules&rdquo; is on (the switch on the <a href="<?= $b ?>/admin/rules" class="link">Join Rules page</a>), so while this listing is Off it uses the <a href="<?= $b ?>/admin/rules/global" class="link">global rules</a>.</span>
          </div>
          <?php endif; ?>

          <?php if (!$_rulesEmbedded): // The choice is made here, not in Edit Listing's Forms tab. ?>
          <div class="field-row">
            <span class="field-label">Rules for this listing</span>
            <div>
              <div class="radio-group">
                <label class="radio-label">
                  <input type="radio" name="rules_choice" value="off" <?= $_rulesChoice === 'off' ? 'checked' : '' ?>> Off
                </label>
                <label class="radio-label">
                  <input type="radio" name="rules_choice" value="global" <?= $_rulesChoice === 'global' ? 'checked' : '' ?>> Use the global rules
                </label>
                <label class="radio-label">
                  <input type="radio" name="rules_choice" value="custom" <?= $_rulesChoice === 'custom' ? 'checked' : '' ?>> Custom rules
                </label>
              </div>
              <p class="form-hint">Off and Use the global rules keep any custom rules you&rsquo;ve written here, so you can come back to them.</p>
            </div>
          </div>

          <div id="rules-off-part"<?= $_rulesChoice === 'off' ? '' : ' hidden' ?>>
            <p class="form-hint">Fans see no rules on this listing and can join without agreeing to any.</p>
          </div>

          <div id="rules-global-part"<?= $_rulesChoice === 'global' ? '' : ' hidden' ?>>
            <p class="form-hint">This listing uses the <a href="<?= $b ?>/admin/rules/global" class="link">Global Rules Template</a>: its text, whether fans must agree, and its gate.</p>
            <?php if (!$_globalHasText): ?>
            <div class="callout callout-warn">
              <?= View::icon('alert') ?>
              <span>The Global Rules Template has no rules text yet. Add some there before choosing this.</span>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <div id="rules-custom-part"<?= $_rulesChoice === 'custom' ? '' : ' hidden' ?>>
          <div class="field-row">
            <label class="field-label" for="rules-body">
              Rules Template <span class="req">*</span>
            </label>
            <div>
              <textarea class="form form-mono" id="rules-body" name="body"
                        rows="16"
                        maxlength="10000"
                        spellcheck="false"><?= View::e($bodyVal) ?></textarea>
              <p class="form-hint">HTML is allowed. Use tokens like <code>{subject}</code>, <code>{gate_checkbox}</code>, and <code>{gate_button}</code> to insert dynamic content. Editing this text will increment the version number and require fans to agree again on their next visit.</p>
              <div class="tpl-reset-row">
                <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="rules" data-textarea="rules-body"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
                <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="rules" data-textarea="rules-body"
                        data-global-url="<?= $b ?>/admin/rules/global" data-global-label="Open the Global Rules Template">Check</button> &nbsp;
                <button type="button" class="btn btn-quaternary btn-xs" data-textarea="rules-body">Reset to Luster Default</button>
              </div>
            </div>
          </div>

          <div class="field-row">
            <label class="field-label" for="rules-ask-agreement">Agreement</label>
            <div>
              <input type="hidden" name="ask_agreement_shown" value="1">
              <label class="toggle-wrap">
                <input type="checkbox" id="rules-ask-agreement" name="ask_agreement" value="1"
                       <?= $_rulesAsk ? 'checked' : '' ?>>
                <span class="toggle-label">Fans must agree before joining</span>
              </label>
              <p class="form-hint">When this is off, nobody is asked to agree, the rules gate shows nothing, and the join form never waits for it.</p>
            </div>
          </div>

          <div class="field-row" id="rules-gate-style-row" style="<?= $_rulesAsk ? '' : 'display:none' ?>">
            <label class="field-label" for="rules-gate-type">Gate Style</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="rules-gate-type" name="gate_type">
                  <option value="checkbox" <?= $currentGateType === 'checkbox' ? 'selected' : '' ?>>Checkbox + Button</option>
                  <option value="button"   <?= $currentGateType === 'button'   ? 'selected' : '' ?>>Single Button</option>
                </select>
              </div>
              <p class="form-hint">"Checkbox + Button" — <code>{gate_checkbox}</code> renders a required checkbox; <code>{gate_button}</code> renders the submit button. "Single Button" — <code>{gate_checkbox}</code> renders as empty; <code>{gate_button}</code> renders a button that submits the agreement directly.</p>
            </div>
          </div>

          <div class="field-row" id="rules-gate-label-row" style="<?= $_rulesAsk ? '' : 'display:none' ?>">
            <label class="field-label" for="rules-gate-label">Gate Label</label>
            <div>
              <input class="form" type="text" id="rules-gate-label" name="gate_label"
                     maxlength="255"
                     value="<?= View::e($rules?->gateLabel ?? '') ?>"
                     placeholder="<?= View::e($defaultGateLabel) ?>">
              <p class="form-hint">Text shown on the <code>{gate_button}</code> button, used for both gate styles. <code>{gate_checkbox}</code> renders an unlabeled checkbox &mdash; add your own label text in the template body next to it. Leave blank to use the default for the selected gate type.</p>
            </div>
          </div>
          </div><!-- /#rules-custom-part -->

        </div><!-- /.card-body -->

        <div class="composer-footer">
          <button type="submit" class="btn btn-primary">Save Rules</button>
          <button type="reset" class="btn btn-quaternary">Reset</button>
          <?php if ($rules !== null): ?>
          <div class="flex-fill"></div>
          <button type="submit" form="rules-delete-form" class="btn btn-danger">Delete</button>
          <?php endif; ?>
        </div>
      </div><!-- /.card--gradient -->
    </form>

    <?php if ($rules !== null): ?>
    <form id="rules-delete-form"
          method="POST"
          action="<?= $b ?>/admin/rules/<?= (int) $listing_id ?>/delete"
          class="action-form-inline"
          data-del-modal
          data-del-entity="rules"
          data-del-name="<?= View::e($listing->title) ?>">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    </form>
    <?php endif; ?>

    <!-- ── Sidebar ────────────────────────────────────────────────────── -->
    <div class="composer-side">

      <?php
      $rules_tokens_textarea = 'rules-body';
      include LUSTER_BASE . '/templates/admin/addons/rules/_tokens.php';
      unset($rules_tokens_textarea);
      ?>

    </div>
  </div>
<?php endif; ?>

<?php if (!($_rules_embedded ?? false)): ?>
<script type="application/json" id="luster-coltpl-defaults">
<?= json_encode(['rules-body' => $defaultBody], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
</script>

<script type="application/json" id="luster-coltpl-meta"><?= json_encode([
    'previewUrl' => $b . '/admin/listings/' . (int) $listing_id . '/templates/preview',
    'checkUrl'   => $b . '/admin/templates/check',
    'scope'      => 'listing',
    'listingId'  => (int) $listing_id,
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
<?php endif; ?>
