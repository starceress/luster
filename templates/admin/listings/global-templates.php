<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Global listing templates. Edit the default templates that new listings inherit for
 members row, stats, affiliates section, codes display, news feed, join form, update
 form, reset form, codes-submit form, affiliate-apply form, and contact form.
*/
declare(strict_types=1);
use Luster\Core\View;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\SuccessRenderer;

$b  = rtrim(View::e($base_url ?? ''), '/');
$g  = $globals ?? [];
$d  = [
    'listing_default_members_template'              => ListingSettingsRepo::defaultMembersTemplate(),
    'listing_default_stats_template'                => ListingSettingsRepo::defaultStatsTemplate(),
    'listing_default_affiliates_section_template'   => ListingSettingsRepo::defaultAffiliatesSectionTemplate(),
    'listing_default_newsfeed_template'             => ListingSettingsRepo::defaultNewsfeedTemplate(),
    'listing_default_join_form_template'            => ListingSettingsRepo::defaultJoinFormTemplate(),
    'listing_default_codes_submit_form_template'    => ListingSettingsRepo::defaultCodesSubmitFormTemplate(),
    'listing_default_affiliate_apply_form_template' => ListingSettingsRepo::defaultAffiliateApplyFormTemplate(),
    'listing_default_update_form_template'          => ListingSettingsRepo::defaultUpdateFormTemplate(),
    'listing_default_reset_form_template'           => ListingSettingsRepo::defaultResetFormTemplate(),
    'listing_default_codes_template'                => ListingSettingsRepo::defaultCodesTemplate(),
    'listing_default_contact_form_template'         => ListingSettingsRepo::defaultContactFormTemplate(),
    'listing_default_success_template'              => SuccessRenderer::defaultListingTemplate(),
];

// Resolve display value: prefer stored global, otherwise fall through to built-in.
// A stored value matching a recognised old default format is treated as absent
// (ListingSettingsRepo::isLegacyMembersTemplate()) so the current code default is
// shown instead. This lets default changes flow through without a manual reset —
// mirrors the per-listing equivalent in templates/admin/listings/edit.php. The
// badge computed in ListingController::globalTemplates() uses this exact same
// check so it can never disagree with what's shown here.
$val = static function (string $key) use ($g, $d): string {
    $stored = $g[$key] ?? '';
    if ($key === 'listing_default_members_template' && ListingSettingsRepo::isLegacyMembersTemplate($stored)) {
        return $d[$key];
    }
    return $stored !== '' ? $stored : $d[$key];
};

// Renders one clickable token row for the sidebar reference panel.
$tok = static function (string $ta, string $token, string $label, string $desc): string {
    // The descriptions below are written with HTML entities (&rsquo;, &mdash;). Turn them
    // into the real characters first, or the tooltip shows "&rsquo;" as text.
    $desc = html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return '<tr class="tok-row" tabindex="0" role="button"'
        . ' title="'          . View::e($desc)  . '"'
        . ' aria-label="Insert ' . View::e($label) . '. ' . View::e($desc) . '"'
        . ' data-textarea="'  . View::e($ta)    . '"'
        . ' data-token="'     . View::e($token) . '">'
        . '<td class="token-cell" data-desc="' . View::e($desc) . '"><code>' . View::e($label) . '</code></td>'
        . '</tr>' . "\n";
};

// Source badge helper — Custom when this global default has been edited away
// from Luster's built-in default, Built-in otherwise.
$tplSrc   = $template_sources ?? [];
$srcBadge = static function (string $key) use ($tplSrc): string {
    return ($tplSrc[$key] ?? 'built_in') === 'custom'
        ? '<span class="badge badge-current badge-inline-sm">Custom</span>'
        : '<span class="badge badge-inactive badge-inline-sm">Built-in</span>';
};
?>

<div class="toolbar">
  <div class="actions-row">
    <a href="<?= $b ?>/admin/listings" class="link">&larr; Back to Listings</a>
  </div>
  <div class="actions-row actions-row--right">
    <a href="<?= $b ?>/admin/templates/check-all" class="btn btn-quaternary btn-sm">Check All Templates</a>
  </div>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php include LUSTER_BASE . '/templates/admin/_template-check-flash.php'; ?>
<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<?php
$activeGroup = (string) ($_GET['group'] ?? 'all');
$_validGroups = ['all', 'members', 'join-form', 'update-form', 'reset-form', 'success', 'statistics', 'codes', 'codes-form', 'contact-form', 'affiliates', 'affiliate-form', 'newsfeed'];
if (!in_array($activeGroup, $_validGroups, true)) { $activeGroup = 'all'; }
$_grp = static fn(string $g) => ($activeGroup !== 'all' && $activeGroup !== $g) ? 'hidden' : '';
?>

<div class="filter-panel is-open" id="tpl-filter-panel">
  <div class="filter-row" id="tpl-filter-row">
    <label for="tpl-group-select" class="tpl-filter-label">Select Template:</label>
    <div class="select-wrap">
      <select id="tpl-group-select">
        <option value="all"<?= $activeGroup === 'all' ? ' selected' : '' ?>>All Templates</option>
        <option value="affiliate-form"<?= $activeGroup === 'affiliate-form' ? ' selected' : '' ?>>Affiliate Application</option>
        <option value="affiliates"<?= $activeGroup === 'affiliates' ? ' selected' : '' ?>>Affiliates</option>
        <option value="codes"<?= $activeGroup === 'codes' ? ' selected' : '' ?>>Codes</option>
        <option value="codes-form"<?= $activeGroup === 'codes-form' ? ' selected' : '' ?>>Code Donation Form</option>
        <option value="contact-form"<?= $activeGroup === 'contact-form' ? ' selected' : '' ?>>Contact Form</option>
        <option value="join-form"<?= $activeGroup === 'join-form' ? ' selected' : '' ?>>Join Form</option>
        <option value="reset-form"<?= $activeGroup === 'reset-form' ? ' selected' : '' ?>>Password Reset Form</option>
        <option value="members"<?= $activeGroup === 'members' ? ' selected' : '' ?>>Members List</option>
        <option value="newsfeed"<?= $activeGroup === 'newsfeed' ? ' selected' : '' ?>>News Feed</option>
        <option value="statistics"<?= $activeGroup === 'statistics' ? ' selected' : '' ?>>Statistics</option>
        <option value="success"<?= $activeGroup === 'success' ? ' selected' : '' ?>>Success Message</option>
        <option value="update-form"<?= $activeGroup === 'update-form' ? ' selected' : '' ?>>Update Form</option>
      </select>
    </div>
    <div class="search-field-wrap">
      <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
      <input type="search" id="tpl-group-search" class="form" aria-label="Search templates" placeholder="Search templates&hellip;" autocomplete="off">
    </div>
    <button type="button" class="btn btn-secondary btn-sm" id="tpl-group-search-btn">Search</button>
    <button type="button" class="btn btn-quaternary btn-sm" id="tpl-group-search-reset">Reset</button>
  </div>
</div>

<form method="POST" action="<?= $b ?>/admin/listings/global-templates" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
  <input type="hidden" name="return_group" id="tpl-return-group" value="<?= View::e($activeGroup) ?>">

  <div class="composer-grid" id="tab-templates"
       data-tpl-base="<?= $b ?>/admin/listings/global-templates"
       data-tpl-csrf="<?= View::e($csrf_token ?? '') ?>">

    <!-- ── Left column: template editors ─────────────────────────────────── -->
    <div class="card card--gradient">
      <div class="panel-header">
        <div class="panel-header-icon"><?= View::icon('embed') ?></div>
        <div class="panel-header-meta">
          <div class="panel-header-title">Global Listing Template Defaults</div>
          <div class="panel-header-sub">Site-wide defaults used by all listings that have not set a custom template. Overridden per listing on the listing's Templates tab.</div>
        </div>
      </div>

      <div class="tpl-reset-all-row card-body" data-tpl-group="all" <?= $activeGroup !== 'all' ? 'hidden' : '' ?>>
        <div class="actions-row actions-row--wrap tpl-actions-row">
          <button type="button" class="btn btn-tertiary btn-sm"
                  id="fl-reset-all-templates"
                  data-action="<?= $b ?>/admin/listings/global-templates/reset-all"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>"
                  data-confirm="Reset all global listing templates to the Luster built-in defaults?&#10;&#10;Any global customisations will be lost. Per-listing overrides are not affected.">Reset All Templates to Default</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-export-btn"
                  data-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/export"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Export as JSON</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-export-zip-btn"
                  data-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/export-zip"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Export as ZIP</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-import-btn"
                  data-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/import-preview"
                  data-apply-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/import-apply"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Import Templates (.json)</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-copy-btn"
                  data-listings-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/listings-for-copy"
                  data-source-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/copy-source"
                  data-apply-endpoint="<?= $b ?>/admin/listings/global-templates/template-pack/copy-apply"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Copy From&hellip;</button>
        </div>
        <input type="file" id="fl-tpack-file-input" accept=".json" style="display:none">
      </div>

      <div class="card-body">

        <div class="tpl-group-section" data-tpl-group="members" <?= $_grp('members') ?>>
          <div class="section-label">Members List <?= $srcBadge('members_template') ?></div>
          <p class="form-hint form-hint--spaced">Default for all listings. Wrap your row design in <code>{each_member}&hellip;{/each_member}</code>.</p>
          <div class="field-row field-row--spaced">
            <label class="field-label" for="gl-members-per-page">Members Per Page</label>
            <div>
              <input id="gl-members-per-page" type="number" name="listing_default_members_per_page" class="form form--compact"
                     min="10" max="100" placeholder="25"
                     value="<?= $global_members_per_page !== null ? (int) $global_members_per_page : '' ?>">
              <p class="form-hint">Global default members per page. Leave blank to use the built-in default (25). Per-listing setting overrides this.</p>
            </div>
          </div>
          <div class="field-row field-row--spaced">
            <label class="field-label">Display style</label>
            <div>
              <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_members_template" data-layout-preset="listing_default_members_template__list">List</button>
              <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_members_template" data-layout-preset="listing_default_members_template__table">Table</button>
              <p class="form-hint">Switches the template between a list layout and a table layout.</p>
            </div>
          </div>
          <div class="field-group">
            <textarea name="listing_default_members_template" id="listing_default_members_template" class="form form-mono" spellcheck="false" aria-label="Members List template"><?= View::e($val('listing_default_members_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="members" data-textarea="listing_default_members_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="members" data-textarea="listing_default_members_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_members_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="join-form" <?= $_grp('join-form') ?>>
          <div class="section-label">Join Form <?= $srcBadge('join_form_template') ?></div>
          <p class="form-hint form-hint--spaced">Default layout for the join form, including every field. Write any introductory text directly at the top of the template. Use the tokens below to arrange fields in any order.</p>
          <div class="field-group">
            <textarea name="listing_default_join_form_template" id="listing_default_join_form_template" class="form form-mono" spellcheck="false" aria-label="Join Form template"><?= View::e($val('listing_default_join_form_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="join_form" data-textarea="listing_default_join_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="join_form" data-textarea="listing_default_join_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_join_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="update-form" <?= $_grp('update-form') ?>>
          <div class="section-label">Update Form <?= $srcBadge('update_form_template') ?></div>
          <p class="form-hint form-hint--spaced">Default layout for the sign-in step only. The step where a member actually edits or deletes their membership is fixed and cannot be customized.</p>
          <div class="field-group">
            <textarea name="listing_default_update_form_template" id="listing_default_update_form_template" class="form form-mono" spellcheck="false" aria-label="Update Form template"><?= View::e($val('listing_default_update_form_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="update_form" data-textarea="listing_default_update_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="update_form" data-textarea="listing_default_update_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_update_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="reset-form" <?= $_grp('reset-form') ?>>
          <div class="section-label">Password Reset Form <?= $srcBadge('reset_form_template') ?></div>
          <p class="form-hint form-hint--spaced">Default layout for the email-entry step only. The step where a member actually sets their new password is fixed and cannot be customized.</p>
          <div class="field-group">
            <textarea name="listing_default_reset_form_template" id="listing_default_reset_form_template" class="form form-mono" spellcheck="false" aria-label="Password Reset Form template"><?= View::e($val('listing_default_reset_form_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="reset_form" data-textarea="listing_default_reset_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="reset_form" data-textarea="listing_default_reset_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_reset_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="success" <?= $_grp('success') ?>>
          <div class="section-label">Success Message <?= $srcBadge('success_template') ?></div>
          <p class="form-hint form-hint--spaced">What a fan sees after a listing's form worked, for every listing without a Success Message of its own. Each moment has its own part. Delete a part, and that moment shows Luster's own sentence instead.</p>
          <div class="field-group">
            <textarea name="listing_default_success_template" id="listing_default_success_template" class="form form-mono" spellcheck="false" aria-label="Success Message template"><?= View::e($val('listing_default_success_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="success" data-textarea="listing_default_success_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="success" data-textarea="listing_default_success_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_success_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="statistics" <?= $_grp('statistics') ?>>
          <div class="section-label">Statistics <?= $srcBadge('stats_template') ?></div>

          <?php $_glNml = ($stat_newmembers_limit ?? null) !== null && ($stat_newmembers_limit ?? '') !== '' ? (int) $stat_newmembers_limit : null; ?>
          <div class="field-row field-row--spaced">
            <label class="field-label" for="gl-newmembers-limit">Default newest members shown</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="gl-newmembers-limit" name="stat_newmembers_limit" class="form">
                  <option value="0"<?= $_glNml === null || $_glNml === 0 ? ' selected' : '' ?>>Show all</option>
                  <option value="5"<?= $_glNml !== null && $_glNml > 0 ? ' selected' : '' ?>>Truncate after 5</option>
                </select>
              </div>
              <p class="form-hint">Global default for <code>{stat_newmembers}</code>. &ldquo;Show all&rdquo; lists every approved member who joined on the most recent join date. &ldquo;Truncate&rdquo; shows the 5 most recent and adds &ldquo;&hellip;and more&rdquo;. Per-listing overrides this.</p>
            </div>
          </div>

          <div class="field-group">
            <textarea name="listing_default_stats_template" id="listing_default_stats_template" class="form form-mono" spellcheck="false" aria-label="Statistics template"><?= View::e($val('listing_default_stats_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="stats" data-textarea="listing_default_stats_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="stats" data-textarea="listing_default_stats_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_stats_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="codes" <?= $_grp('codes') ?>>
          <div class="section-label">Codes <?= $srcBadge('codes_template') ?></div>
          <p class="form-hint form-hint--spaced">Default layout for the codes/buttons gallery. Use <code>{each_size_group}</code> for grouped mode or <code>{each_code}</code> for flat mode.</p>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="gl-cs-toggle-style">Toggle style</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="gl-cs-toggle-style" name="codes_submit_toggle_style" class="form">
                  <option value="link" <?= ($codes_submit_toggle_style ?? 'button') === 'link' ? 'selected' : '' ?>>Text link</option>
                  <option value="button" <?= ($codes_submit_toggle_style ?? 'button') === 'button' ? 'selected' : '' ?>>Button</option>
                </select>
              </div>
              <p class="form-hint">How the <code>{codes_submit_toggle}</code> appears &mdash; as a plain underlined link or a styled button. Per-listing overrides this.</p>
            </div>
          </div>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="gl-cs-toggle-label">Toggle label</label>
            <div>
              <input id="gl-cs-toggle-label" type="text" name="codes_submit_toggle_label" class="form" maxlength="200"
                     value="<?= View::e($codes_submit_toggle_label ?? '') ?>"
                     placeholder="<?= View::e(\Luster\Repositories\SiteSettingsRepo::CODES_SUBMIT_TOGGLE_LABEL) ?>">
              <p class="form-hint">Default text for the <code>{codes_submit_toggle}</code>. Per-listing overrides this. Leave blank for the built-in default.</p>
            </div>
          </div>

          <div class="field-group">
            <textarea name="listing_default_codes_template" id="listing_default_codes_template" class="form form-mono" spellcheck="false" aria-label="Codes template"><?= View::e($val('listing_default_codes_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="codes" data-textarea="listing_default_codes_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="codes" data-textarea="listing_default_codes_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_codes_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="codes-form" <?= $_grp('codes-form') ?>>
          <div class="section-label">Code Donation Form <?= $srcBadge('codes_submit_form_template') ?></div>
          <p class="form-hint form-hint--spaced">Default layout for the Code Donation form. Write any introductory text directly at the top of the template. Use the tokens below to arrange fields in any order.</p>
          <div class="field-group">
            <textarea name="listing_default_codes_submit_form_template" id="listing_default_codes_submit_form_template" class="form form-mono" spellcheck="false" aria-label="Code Donation Form template"><?= View::e($val('listing_default_codes_submit_form_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="codes_submit_form" data-textarea="listing_default_codes_submit_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="codes_submit_form" data-textarea="listing_default_codes_submit_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_codes_submit_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="affiliates" <?= $_grp('affiliates') ?>>
          <div class="section-label">Affiliates <?= $srcBadge('affiliates_section_template') ?></div>
          <p>Wrap each affiliate in <code>{each_affiliate}&hellip;{/each_affiliate}</code>. Make sure to include BOTH <code>{affiliate_apply_toggle}</code> and <code>{affiliate_apply_form}</code>.</p>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="gl-aff-apply-style">Toggle style</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="gl-aff-apply-style" name="affiliate_apply_style" class="form">
                  <option value="link" <?= ($affiliate_apply_style ?? 'button') === 'link' ? 'selected' : '' ?>>Text link</option>
                  <option value="button" <?= ($affiliate_apply_style ?? 'button') === 'button' ? 'selected' : '' ?>>Button</option>
                </select>
              </div>
              <p class="form-hint">How the <code>{affiliate_apply_toggle}</code> appears &mdash; as a plain underlined link or a button.</p>
            </div>
          </div>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="gl-aff-toggle-label">Toggle label</label>
            <div>
              <input id="gl-aff-toggle-label" type="text" name="affiliate_apply_toggle_label" class="form" maxlength="200"
                     value="<?= View::e($affiliate_apply_toggle_label ?? '') ?>"
                     placeholder="<?= View::e(\Luster\Repositories\SiteSettingsRepo::AFFILIATE_APPLY_TOGGLE_LABEL) ?>">
              <p class="form-hint">Text displayed on the the <code>{affiliate_apply_toggle}</code> text link/button.</p>
            </div>
          </div>

          <div class="field-group">
            <textarea name="listing_default_affiliates_section_template" id="listing_default_affiliates_section_template" class="form form-mono" spellcheck="false" aria-label="Affiliates template"><?= View::e($val('listing_default_affiliates_section_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="affiliates_section" data-textarea="listing_default_affiliates_section_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="affiliates_section" data-textarea="listing_default_affiliates_section_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_affiliates_section_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="affiliate-form" <?= $_grp('affiliate-form') ?>>
          <div class="section-label">Affiliate Application <?= $srcBadge('affiliate_apply_form_template') ?></div>
          <p>Don't forget to add <code>{submit_button}</code> in order for your form to work.</p>
          <div class="field-group">
            <textarea name="listing_default_affiliate_apply_form_template" id="listing_default_affiliate_apply_form_template" class="form form-mono" spellcheck="false" aria-label="Affiliate Application template"><?= View::e($val('listing_default_affiliate_apply_form_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="affiliate_apply_form" data-textarea="listing_default_affiliate_apply_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="affiliate_apply_form" data-textarea="listing_default_affiliate_apply_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_affiliate_apply_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="contact-form" <?= $_grp('contact-form') ?>>
          <div class="section-label">Contact Form <?= $srcBadge('contact_form_template') ?></div>
          <p>Don't forget to add <code>{submit_button}</code> in order for your form to work.</p>
          <div class="field-group">
            <textarea name="listing_default_contact_form_template" id="listing_default_contact_form_template" class="form form-mono" spellcheck="false" aria-label="Contact Form template"><?= View::e($val('listing_default_contact_form_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="contact_form" data-textarea="listing_default_contact_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="contact_form" data-textarea="listing_default_contact_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_contact_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <div class="tpl-group-section" data-tpl-group="newsfeed" <?= $_grp('newsfeed') ?>>
          <div class="section-label">News Feed <?= $srcBadge('newsfeed_template') ?></div>
          <p>Wrap each entry in <code>{each_newsfeed_entry}&hellip;{/each_newsfeed_entry}</code>.</p>
          <div class="field-group">
            <textarea name="listing_default_newsfeed_template" id="listing_default_newsfeed_template" class="form form-mono" spellcheck="false" aria-label="News Feed template"><?= View::e($val('listing_default_newsfeed_template')) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="newsfeed" data-textarea="listing_default_newsfeed_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="newsfeed" data-textarea="listing_default_newsfeed_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="listing_default_newsfeed_template">Reset to Luster Default</button>
          </div>
        </div>

      </div>

      <div class="composer-footer">
        <button type="submit" class="btn btn-primary">Save Global Defaults</button>
        <a href="<?= $b ?>/admin/listings" class="btn btn-ghost">Cancel</a>
      </div>
    </div>

    <!-- ── Right column: token reference ─────────────────────────────────── -->
    <div class="composer-side composer-side--sticky">

      <div class="filter-panel is-open token-search-wrap">
        <div class="search-field-wrap">
          <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
          <input type="search"
                 id="global-token-search"
                 data-token-search
                 class="form"
                 placeholder="Search embed tokens"
                 autocomplete="off"
                 aria-label="Search embed tokens">
          <button type="button"
                  id="global-token-search-clear"
                  data-token-search-clear
                  class="search-clear-btn search-clear-btn--token"
                  aria-label="Clear embed token search"
                  title="Clear search"><?= View::icon('x', ['aria-hidden' => 'true']) ?></button>
        </div>
      </div>

      <p id="global-token-search-empty" data-token-search-empty class="form-hint form-hint--spaced" hidden>No tokens found.</p>

      <!-- Members List -->
      <details class="card chevron" data-token-card data-tpl-group="members" <?= $_grp('members') ?>>
        <summary class="chevron-head">Members List Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Wrap your row design in {each_member}...{/each_member}. Use {if_no_members} outside the loop for an empty state.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_members_template', '{each_member}{/each_member}',   '{each_member}...{/each_member}',   'Repeats the HTML inside it once for each approved member shown.') ?>
            <?= $tok('listing_default_members_template', '{fan_name}',    '{fan_name}',    'The member\'s display name.') ?>
            <?= $tok('listing_default_members_template', '{fan_url}',     '{fan_url}',     'The member\'s website URL.') ?>
            <?= $tok('listing_default_members_template', '{fan_country}', '{fan_country}', 'The member\'s country.') ?>
            <?= $tok('listing_default_members_template', '{fan_added}', '{fan_added}', 'The date the member joined, formatted using the Date Format set in Settings &rarr; General.') ?>
            <?= $tok('listing_default_members_template', '{fan_FIELDNAME}', '{fan_FIELDNAME}', 'Additional field value. Replace FIELDNAME with the field\'s internal name, e.g. {fan_fave_song}. A field named name, url, country or added (only an import can make one) is {fan_field:FIELDNAME} instead, because {fan_name}, {fan_url}, {fan_country} and {fan_added} are always the member\'s own.') ?>
            <?= $tok('listing_default_members_template', '{fan_additional_fields}', '{fan_additional_fields}', 'All of the member\'s additional field values at once, pre-formatted as label: value pairs. Use this instead of listing every {fan_FIELDNAME} by hand.') ?>
            <?= $tok('listing_default_members_template', '{fan_additional_field_cells}', '{fan_additional_field_cells}', 'Table-layout variant of {fan_additional_fields} — value only, no inline label. Pair with {additional_field_headers} for the header row.') ?>
            <?= $tok('listing_default_members_template', '{additional_field_headers}', '{additional_field_headers}', 'One header cell per additional field, for table-style layouts. Place outside {each_member}, rendered once.') ?>
            <?= $tok('listing_default_members_template', '{if_fan_url}{/if_fan_url}',               '{if_fan_url}...{/if_fan_url}',               'Shows only when the member has a website URL.') ?>
            <?= $tok('listing_default_members_template', '{if_no_fan_url}{/if_no_fan_url}',         '{if_no_fan_url}...{/if_no_fan_url}',         'Shows only when the member has no website URL.') ?>
            <?= $tok('listing_default_members_template', '{if_fan_country}{/if_fan_country}',       '{if_fan_country}...{/if_fan_country}',       'Shows only when the member has a country saved.') ?>
            <?= $tok('listing_default_members_template', '{if_no_fan_country}{/if_no_fan_country}', '{if_no_fan_country}...{/if_no_fan_country}', 'Shows only when the member has no country saved.') ?>
            <?= $tok('listing_default_members_template', '{if_fan_additional_fields}{/if_fan_additional_fields}',       '{if_fan_additional_fields}...{/if_fan_additional_fields}',       'Shows only when the member has at least one additional field value saved.') ?>
            <?= $tok('listing_default_members_template', '{if_no_fan_additional_fields}{/if_no_fan_additional_fields}', '{if_no_fan_additional_fields}...{/if_no_fan_additional_fields}', 'Shows only when the member has no additional field values saved.') ?>
            <?= $tok('listing_default_members_template', '{if_members}{/if_members}',       '{if_members}...{/if_members}',       'Shows when there is at least one member. Place outside {each_member}.') ?>
            <?= $tok('listing_default_members_template', '{if_no_members}{/if_no_members}', '{if_no_members}...{/if_no_members}', 'Shows when the list is empty (empty state). Place outside {each_member}.') ?>
            <?= $tok('listing_default_members_template', '{join_url}',     '{join_url}',     'URL of the join form. Useful inside {if_no_members} for a "Want to join?" link.') ?>
            <?= $tok('listing_default_members_template', '{member_count}', '{member_count}', 'Total approved member count. Place outside {each_member}.') ?>
            <?= $tok('listing_default_members_template', '{stats_line}',   '{stats_line}',   'The stats summary line, e.g. "11 member(s) — page 1 of 2".') ?>
            <?= $tok('listing_default_members_template', '{sort_link_date}',     '{sort_link_date}',     'The "Date Joined" sort link, bold when active.') ?>
            <?= $tok('listing_default_members_template', '{sort_link_name}',    '{sort_link_name}',    'The "Name" sort link, bold when active.') ?>
            <?= $tok('listing_default_members_template', '{sort_link_country}', '{sort_link_country}', 'The "Country" sort link, bold when active.') ?>
            <?= $tok('listing_default_members_template', '{if_sort_date}{/if_sort_date}',       '{if_sort_date}...{/if_sort_date}',       'Shows only when the list is currently sorted by Date Joined. Use it to hide the join date when sorting by Name or Country instead.') ?>
            <?= $tok('listing_default_members_template', '{if_no_sort_date}{/if_no_sort_date}', '{if_no_sort_date}...{/if_no_sort_date}', 'Shows only when the list is NOT currently sorted by Date Joined.') ?>
            <?= $tok('listing_default_members_template', '{if_show_search}{/if_show_search}',       '{if_show_search}...{/if_show_search}',       'Shows only when sort/filter controls are enabled for this embed. Place outside {each_member}.') ?>
            <?= $tok('listing_default_members_template', '{if_no_show_search}{/if_no_show_search}', '{if_no_show_search}...{/if_no_show_search}', 'Shows only when sort/filter controls are hidden for this embed. Place outside {each_member}.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Join Form -->
      <details class="card chevron" data-token-card data-tpl-group="join-form" <?= $_grp('join-form') ?>>
        <summary class="chevron-head">Join Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Arrange and label every field of the join form, and write any introductory text directly into the template. Each field token has a "_input" version that prints just the bare input (no label/wrapper) for custom layouts.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_join_form_template', '{listing_title}',   '{listing_title}',   'The listing\'s display name.') ?>
            <?= $tok('listing_default_join_form_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_join_form_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
            <?= $tok('listing_default_join_form_template', '{field_name}',       '{field_name}',       'The Name field, with label and wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_name_input}', '{field_name_input}', 'Just the Name input, no label or wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_email}',       '{field_email}',       'The Email field, with label and wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_email_input}', '{field_email_input}', 'Just the Email input, no label or wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_url}',       '{field_url}',       'The Website URL field, with label and wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_url_input}', '{field_url_input}', 'Just the Website URL input, no label or wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_country}',       '{field_country}',       'The Country field, with label and wrapper. Empty when the country field is disabled for this listing.') ?>
            <?= $tok('listing_default_join_form_template', '{field_country_input}', '{field_country_input}', 'Just the Country select, no label or wrapper. Empty when the country field is disabled for this listing.') ?>
            <?= $tok('listing_default_join_form_template', '{additional_fields}',       '{additional_fields}',       'All admin-defined additional fields, with labels and wrappers, in order.') ?>
            <?= $tok('listing_default_join_form_template', '{additional_fields_input}', '{additional_fields_input}', 'All admin-defined additional fields as bare inputs only, in order.') ?>
            <?= $tok('listing_default_join_form_template', '{field_password}',       '{field_password}',       'The Password field, with label and wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_password_input}', '{field_password_input}', 'Just the Password input, no label or wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_password_confirm}',       '{field_password_confirm}',       'The Confirm Password field, with label and wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{field_password_confirm_input}', '{field_password_confirm_input}', 'Just the Confirm Password input, no label or wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{captcha_block}',       '{captcha_block}',       'The captcha question field, with label and wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{captcha_block_input}', '{captcha_block_input}', 'Just the captcha answer input, no label or wrapper.') ?>
            <?= $tok('listing_default_join_form_template', '{captcha_question}', '{captcha_question}', 'The captcha question text on its own.') ?>
            <?= $tok('listing_default_join_form_template', '{submit_button}', '{submit_button}', 'The "Join Listing" submit button.') ?>
            <?= $tok('listing_default_join_form_template', '{clear_button}',  '{clear_button}',  'The "Clear Form" button.') ?>
            <?= $tok('listing_default_join_form_template', '{update_url}', '{update_url}', 'URL of the Update form page, for an &ldquo;Already a member?&rdquo; link.') ?>
            <?= $tok('listing_default_join_form_template', '{if_update_url}{/if_update_url}', '{if_update_url}...{/if_update_url}', 'Shows only when there&rsquo;s an Update page to link to.') ?>
            <?= $tok('listing_default_join_form_template', '{lost_password_url}', '{lost_password_url}', 'URL of the password reset page, for a &ldquo;Forgot your password?&rdquo; link.') ?>
            <?= $tok('listing_default_join_form_template', '{if_lost_password_url}{/if_lost_password_url}', '{if_lost_password_url}...{/if_lost_password_url}', 'Shows only when there&rsquo;s a password reset page to link to.') ?>
            <?= $tok('listing_default_join_form_template', '{if_any_link}{/if_any_link}', '{if_any_link}...{/if_any_link}', 'Shows when there&rsquo;s at least one of the two links above.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Update Form -->
      <details class="card chevron" data-token-card data-tpl-group="update-form" <?= $_grp('update-form') ?>>
        <summary class="chevron-head">Update Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Controls only the sign-in step (email + password). The step where a member actually edits or deletes their membership is fixed and cannot be customized, so a mistake here can never lock anyone out of updating their info.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_update_form_template', '{field_signin_email}',    '{field_signin_email}',    'The Email field, with label and wrapper.') ?>
            <?= $tok('listing_default_update_form_template', '{field_signin_password}', '{field_signin_password}', 'The Password field, with label and wrapper.') ?>
            <?= $tok('listing_default_update_form_template', '{lost_password_url}',     '{lost_password_url}',     'URL of the password reset page.') ?>
            <?= $tok('listing_default_update_form_template', '{if_lost_password_url}{/if_lost_password_url}', '{if_lost_password_url}...{/if_lost_password_url}', 'Shows only when there&rsquo;s a password reset page to link to.') ?>
            <?= $tok('listing_default_update_form_template', '{submit_button}',    '{submit_button}',    'The submit button.') ?>
            <?= $tok('listing_default_update_form_template', '{clear_button}',     '{clear_button}',     'The &ldquo;Clear&rdquo; reset button.') ?>
            <?= $tok('listing_default_update_form_template', '{listing_title}',   '{listing_title}',   'The listing&rsquo;s display name.') ?>
            <?= $tok('listing_default_update_form_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_update_form_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Password Reset Form -->
      <details class="card chevron" data-token-card data-tpl-group="reset-form" <?= $_grp('reset-form') ?>>
        <summary class="chevron-head">Password Reset Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Controls only the email-entry step. The step where a member actually sets their new password is fixed and cannot be customized, so a mistake here can never lock anyone out of resetting their password.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_reset_form_template', '{field_email}',   '{field_email}',   'The Email field, with label and wrapper.') ?>
            <?= $tok('listing_default_reset_form_template', '{field_email_input}', '{field_email_input}', 'Just the Email input, no label or wrapper.') ?>
            <?= $tok('listing_default_reset_form_template', '{submit_button}', '{submit_button}', 'The submit button.') ?>
            <?= $tok('listing_default_reset_form_template', '{clear_button}',  '{clear_button}',  'The &ldquo;Clear&rdquo; reset button.') ?>
            <?= $tok('listing_default_reset_form_template', '{update_url}', '{update_url}', 'URL of the Update form page, for a &ldquo;Back to Update&rdquo; link.') ?>
            <?= $tok('listing_default_reset_form_template', '{if_update_url}{/if_update_url}', '{if_update_url}...{/if_update_url}', 'Shows only when there&rsquo;s an Update page to link to.') ?>
            <?= $tok('listing_default_reset_form_template', '{listing_title}',   '{listing_title}',   'The listing&rsquo;s display name.') ?>
            <?= $tok('listing_default_reset_form_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_reset_form_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Success Message -->
      <details class="card chevron" data-token-card data-tpl-group="success" <?= $_grp('success') ?>>
        <summary class="chevron-head">Success Message Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>One message with a part for each moment, and each part shows only at its moment. A moment your message shows nothing for (its part deleted, or left with nothing to see) gets Luster&rsquo;s own sentence instead, so a fan never gets an empty box.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_success_template', '{if_joined_pending}{/if_joined_pending}',   '{if_joined_pending}...{/if_joined_pending}',   'Shows after someone joins. Every join waits for approval first.') ?>
            <?= $tok('listing_default_success_template', '{if_updated}{/if_updated}',                 '{if_updated}...{/if_updated}',                 'Shows after a member updates their details and the change is saved right away, or sets a new password and changes nothing else.') ?>
            <?= $tok('listing_default_success_template', '{if_updated_pending}{/if_updated_pending}', '{if_updated_pending}...{/if_updated_pending}', 'Shows after a member updates their details and the change waits for review (a listing&rsquo;s Hold updates for review, on its General tab).') ?>
            <?= $tok('listing_default_success_template', '{if_removed}{/if_removed}',                 '{if_removed}...{/if_removed}',                 'Shows after a member removes themselves from the listing.') ?>
            <?= $tok('listing_default_success_template', '{if_reset_sent}{/if_reset_sent}',           '{if_reset_sent}...{/if_reset_sent}',           'Shows after someone asks for a new password link. It shows whether or not the address was found, so it never tells anyone who is a member.') ?>
            <?= $tok('listing_default_success_template', '{if_reset_done}{/if_reset_done}',           '{if_reset_done}...{/if_reset_done}',           'Shows after a member sets a new password with the emailed link.') ?>
            <?= $tok('listing_default_success_template', '{if_code_submitted}{/if_code_submitted}',   '{if_code_submitted}...{/if_code_submitted}',   'Shows after someone donates a code.') ?>
            <?= $tok('listing_default_success_template', '{if_adopt_submitted}{/if_adopt_submitted}', '{if_adopt_submitted}...{/if_adopt_submitted}', 'Shows after someone applies to adopt a listing. Only with the Adoption add-on.') ?>
            <?= $tok('listing_default_success_template', '{if_contact_sent}{/if_contact_sent}', '{if_contact_sent}...{/if_contact_sent}', 'Shows after someone sends a message with the contact form.') ?>
            <?= $tok('listing_default_success_template', '{if_affiliate_apply_sent}{/if_affiliate_apply_sent}', '{if_affiliate_apply_sent}...{/if_affiliate_apply_sent}', 'Shows after someone applies to be an affiliate.') ?>
            <?= $tok('listing_default_success_template', '{listing_title}', '{listing_title}', 'The listing&rsquo;s display name.') ?>
            <?= $tok('listing_default_success_template', '{listing_url}',   '{listing_url}',   'The link to the listing.') ?>
            <?= $tok('listing_default_success_template', '{fan_name}',      '{fan_name}',      'The name the fan typed. Only after joining; blank at every other moment.') ?>
            <?= $tok('listing_default_success_template', '{sender_name}',  '{sender_name}',  'The name typed in the contact form ("there" if it was left blank). Only after a contact message.') ?>
            <?= $tok('listing_default_success_template', '{sender_email}', '{sender_email}', 'The email typed in the contact form. Only after a contact message.') ?>
            <?= $tok('listing_default_success_template', '{aff_name}',     '{aff_name}',     'The applicant\'s name or site name. Only after an affiliate application.') ?>
            <?= $tok('listing_default_success_template', '{aff_url}',      '{aff_url}',      'The applicant\'s site address. Only after an affiliate application.') ?>
            <?= $tok('listing_default_success_template', '{aff_email}',    '{aff_email}',    'The applicant\'s email, if they gave one. Only after an affiliate application.') ?>
            <?= $tok('listing_default_success_template', '{if_aff_email}{/if_aff_email}', '{if_aff_email}...{/if_aff_email}', 'Shows only when the applicant gave an email ({if_no_aff_email} for when they didn\'t).') ?>
            <?= $tok('listing_default_success_template', '{action}',        '{action}',        'Which moment it is: joined-pending, updated, updated-pending, removed, reset-sent, reset-done, code-submitted, adopt-submitted, contact-sent or affiliate-apply-sent. Handy in a class name.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Statistics -->
      <details class="card chevron" data-token-card data-tpl-group="statistics" <?= $_grp('statistics') ?>>
        <summary class="chevron-head">Statistics Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>These tokens fill in the public stats block for a listing.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_stats_template', '{stat_opened}',       '{stat_opened}',       'The date the listing opened.') ?>
            <?= $tok('listing_default_stats_template', '{stat_updated}',      '{stat_updated}',      'The most recent activity date: whichever is more recent of the newest approved member\'s join date and the Last Updated date you set. Shows &ldquo;N/A&rdquo; if neither is set.') ?>
            <?= $tok('listing_default_stats_template', '{stat_approved}',     '{stat_approved}',     'How many approved members this listing has.') ?>
            <?= $tok('listing_default_stats_template', '{stat_pending}',      '{stat_pending}',      'How many members are waiting for approval.') ?>
            <?= $tok('listing_default_stats_template', '{stat_total}',        '{stat_total}',        'Approved and pending members together.') ?>
            <?= $tok('listing_default_stats_template', '{stat_countries}',    '{stat_countries}',    'Number of distinct countries represented among approved members.') ?>
            <?= $tok('listing_default_stats_template', '{stat_affiliates}',   '{stat_affiliates}',   'How many affiliates the listing\'s Affiliates page shows (its own active ones, not site-wide ones).') ?>
            <?= $tok('listing_default_stats_template', '{if_stat_affiliates}{/if_stat_affiliates}', '{if_stat_affiliates}...{/if_stat_affiliates}', 'Shows only when the listing has at least one affiliate.') ?>
            <?= $tok('listing_default_stats_template', '{stat_newmembers}',        '{stat_newmembers}',        'Newest approved members, linked to their websites when available. Count controlled by the &ldquo;Default newest members shown&rdquo; setting above (per-listing can override). In Truncate mode, shows &ldquo;&hellip;and more&rdquo; when there are more total.') ?>
            <?= $tok('listing_default_stats_template', '{if_stat_pending}{/if_stat_pending}', '{if_stat_pending}...{/if_stat_pending}', 'Shows only when at least one member is awaiting approval.') ?>
            <?= $tok('listing_default_stats_template', '{if_stat_updated}{/if_stat_updated}', '{if_stat_updated}...{/if_stat_updated}', 'Shows only when there&rsquo;s a last-updated date (so {stat_updated} isn&rsquo;t &ldquo;N/A&rdquo;).') ?>
            <?= $tok('listing_default_stats_template', '{if_stat_opened}{/if_stat_opened}', '{if_stat_opened}...{/if_stat_opened}', 'Shows only when the listing has an opened date.') ?>
            <?= $tok('listing_default_stats_template', '{if_stat_newmembers}{/if_stat_newmembers}', '{if_stat_newmembers}...{/if_stat_newmembers}', 'Shows only when there&rsquo;s a newest member to show.') ?>
            <?= $tok('listing_default_stats_template', '{stat_growth}',            '{stat_growth}',            'Average members per day, with unit (e.g. &ldquo;0.15 members/day&rdquo;).') ?>
            <?= $tok('listing_default_stats_template', '{stat_growth_rate}',       '{stat_growth_rate}',       'Numeric growth rate only (e.g. &ldquo;0.15&rdquo;). Use this to build your own formatting.') ?>
            <?= $tok('listing_default_stats_template', '{listing_title}',   '{listing_title}',   'The listing\'s display name.') ?>
            <?= $tok('listing_default_stats_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_stats_template', '{listing_subject_or_title}', '{listing_subject_or_title}', 'The listing&rsquo;s subject, or its title when the subject is blank, so the page always has a name to show.') ?>
            <?= $tok('listing_default_stats_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
            <?= $tok('listing_default_stats_template', '{listing_description}', '{listing_description}', 'The listing&rsquo;s description, as plain text.') ?>
            <?= $tok('listing_default_stats_template', '{if_listing_description}{/if_listing_description}', '{if_listing_description}...{/if_listing_description}', 'Shows only when the listing has a description.') ?>
            <?= $tok('listing_default_stats_template', '{approved_by}',       '{approved_by}',       'Network acronym from the &ldquo;Approved By&rdquo; dropdown only: &ldquo;TFL&rdquo;, &ldquo;TAFL&rdquo;, or empty. Plain text, no link.') ?>
            <?= $tok('listing_default_stats_template', '{approved_by_link}',  '{approved_by_link}',  'The network from the &ldquo;Approved By&rdquo; dropdown as a link with its full name (&ldquo;The Fanlistings Network&rdquo;), going to the saved approval page or the network&rsquo;s home page. Empty when not approved.') ?>
            <?= $tok('listing_default_stats_template', '{site_name}',         '{site_name}',         'Your website&rsquo;s name (Website Name in Settings).') ?>
            <?= $tok('listing_default_stats_template', '{site_url}',          '{site_url}',          'Your website&rsquo;s public address (Website Public URL in Settings).') ?>
            <?= $tok('listing_default_stats_template', '{owner_name}',        '{owner_name}',        'Your display name (Display Name in Settings).') ?>
            <?= $tok('listing_default_stats_template', '{if_site_name}{/if_site_name}', '{if_site_name}...{/if_site_name}', 'Shows only when a Website Name is saved in Settings.') ?>
            <?= $tok('listing_default_stats_template', '{network_name}',      '{network_name}',      'Full name of every network the listing has a category assigned under (Network &amp; Category on the edit form) &mdash; not the &ldquo;Approved By&rdquo; dropdown. Shows both joined with &ldquo;&amp;&rdquo; when categorized under TFL and TAFL.') ?>
            <?= $tok('listing_default_stats_template', '{tfl_url}',           '{tfl_url}',           'TFL approval page URL when &ldquo;Approved By&rdquo; is TFL and one is saved, otherwise <code>https://thefanlistings.org/</code>') ?>
            <?= $tok('listing_default_stats_template', '{tafl_url}',          '{tafl_url}',          'TAFL approval page URL when &ldquo;Approved By&rdquo; is TAFL and one is saved, otherwise <code>https://www.animefanlistings.com/</code>') ?>
            <?= $tok('listing_default_stats_template', '{if_approved_by}{/if_approved_by}', '{if_approved_by}...{/if_approved_by}', 'Shows only when the &ldquo;Approved By&rdquo; dropdown is set to a network.') ?>
            <?= $tok('listing_default_stats_template', '{if_tfl}{/if_tfl}',             '{if_tfl}...{/if_tfl}',             'Shows only when this listing has a TFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('listing_default_stats_template', '{if_tafl}{/if_tafl}',           '{if_tafl}...{/if_tafl}',           'Shows only when this listing has a TAFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('listing_default_stats_template', '{previous_owners}',      '{previous_owners}',      'Comma-separated list of previous owners (set on a listing\'s General tab), linked when a URL was given, plain text otherwise.') ?>
            <?= $tok('listing_default_stats_template', '{previous_owners_count}', '{previous_owners_count}', 'How many previous owners are credited.') ?>
            <?= $tok('listing_default_stats_template', '{if_previous_owners}{/if_previous_owners}', '{if_previous_owners}...{/if_previous_owners}', 'Shows only when at least one previous owner is credited.') ?>
            <?= $tok('listing_default_stats_template', '{each_previous_owner}{/each_previous_owner}', '{each_previous_owner}...{/each_previous_owner}', 'Repeats the HTML inside it once per previous owner, for a custom layout instead of the flat {previous_owners} list.') ?>
            <?= $tok('listing_default_stats_template', '{previous_owner_name}', '{previous_owner_name}', 'Use inside {each_previous_owner}. The owner\'s name, or their URL if no name was given.') ?>
            <?= $tok('listing_default_stats_template', '{previous_owner_url}',  '{previous_owner_url}',  'Use inside {each_previous_owner}. The owner\'s URL, or empty if none was given.') ?>
            <?= $tok('listing_default_stats_template', '{if_previous_owner_url}{/if_previous_owner_url}', '{if_previous_owner_url}...{/if_previous_owner_url}', 'Use inside {each_previous_owner}. Shows only when this owner has a URL.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Codes -->
      <details class="card chevron" data-token-card data-tpl-group="codes" <?= $_grp('codes') ?>>
        <summary class="chevron-head">Codes Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Use {each_size_group}...{/each_size_group} (with an inner {each_code}...{/each_code}) to group codes by dimensions, or a single {each_code}...{/each_code} loop for a flat gallery.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_codes_template', '{listing_title}', '{listing_title}', 'The listing&rsquo;s title. <code>{site_name}</code> shows the same here.') ?>
            <?= $tok('listing_default_codes_template', '{listing_url}', '{listing_url}', 'The listing&rsquo;s address.') ?>
            <?= $tok('listing_default_codes_template', '{listing_subject_or_title}', '{listing_subject_or_title}', 'The listing&rsquo;s subject, or its title when the subject is blank.') ?>
            <?= $tok('listing_default_codes_template', '{each_size_group}{/each_size_group}', '{each_size_group}...{/each_size_group}', 'Repeats the HTML inside it once per group of same-sized codes. Wrap an {each_code}...{/each_code} loop inside it.') ?>
            <?= $tok('listing_default_codes_template', '{group_size}',       '{group_size}',       'The group label, e.g. &ldquo;88&times;31px&rdquo; or &ldquo;Other&rdquo;. Use inside {each_size_group}.') ?>
            <?= $tok('listing_default_codes_template', '{group_code_count}', '{group_code_count}', 'How many codes are in this size group. Use inside {each_size_group}.') ?>
            <?= $tok('listing_default_codes_template', '{each_code}{/each_code}', '{each_code}...{/each_code}', 'Repeats the HTML inside it once for each approved code shown.') ?>
            <?= $tok('listing_default_codes_template', '{code_url}',        '{code_url}',        'The full image URL for the code.') ?>
            <?= $tok('listing_default_codes_template', '{code_width}',      '{code_width}',      'The code\'s width in pixels. Empty when dimensions are unknown.') ?>
            <?= $tok('listing_default_codes_template', '{code_height}',     '{code_height}',     'The code\'s height in pixels. Empty when dimensions are unknown.') ?>
            <?= $tok('listing_default_codes_template', '{code_size}',       '{code_size}',       'The code\'s dimensions as &ldquo;WxH&rdquo;, e.g. &ldquo;88&times;31&rdquo;. Empty when unknown.') ?>
            <?= $tok('listing_default_codes_template', '{code_name}',       '{code_name}',       'The code\'s saved name/title. Empty when not set.') ?>
            <?= $tok('listing_default_codes_template', '{code_donor_name}', '{code_donor_name}', 'The donor\'s name. Empty when the code was not donated.') ?>
            <?= $tok('listing_default_codes_template', '{code_donor_url}',  '{code_donor_url}',  'The donor\'s website, when it starts with http:// or https://. Empty otherwise.') ?>
            <?= $tok('listing_default_codes_template', '{if_size}{/if_size}',           '{if_size}...{/if_size}',           'Shows only when width and height are known.') ?>
            <?= $tok('listing_default_codes_template', '{if_size_changed}{/if_size_changed}', '{if_size_changed}...{/if_size_changed}', 'Flat mode only. Shows when the code size differs from the previous code &mdash; useful for size headings.') ?>
            <?= $tok('listing_default_codes_template', '{if_donor}{/if_donor}',         '{if_donor}...{/if_donor}',         'Shows only when the code was donated by a named donor.') ?>
            <?= $tok('listing_default_codes_template', '{if_no_donor}{/if_no_donor}',   '{if_no_donor}...{/if_no_donor}',   'Shows only when the code has no donor.') ?>
            <?= $tok('listing_default_codes_template', '{if_donor_url}{/if_donor_url}', '{if_donor_url}...{/if_donor_url}', 'Shows only when the donor has a website starting with http:// or https://.') ?>
            <?= $tok('listing_default_codes_template', '{if_no_donor_url}{/if_no_donor_url}', '{if_no_donor_url}...{/if_no_donor_url}', 'Shows only when the donor has no website starting with http:// or https://.') ?>
            <?= $tok('listing_default_codes_template', '{if_code_name}{/if_code_name}', '{if_code_name}...{/if_code_name}', 'Shows only when the code has a saved name.') ?>
            <?= $tok('listing_default_codes_template', '{if_codes}{/if_codes}',       '{if_codes}...{/if_codes}',       'Shows when this listing has at least one approved code. Place outside the loop.') ?>
            <?= $tok('listing_default_codes_template', '{if_no_codes}{/if_no_codes}', '{if_no_codes}...{/if_no_codes}', 'Shows when this listing has no approved codes (empty state). Place outside the loop.') ?>
            <?= $tok('listing_default_codes_template', '{codes_submit_toggle}', '{codes_submit_toggle}', 'Clickable trigger (link or button) that shows/hides the code donation form. Label and style are configurable above. Empty when code donations are disabled.') ?>
            <?= $tok('listing_default_codes_template', '{codes_submit_form}', '{codes_submit_form}', 'The code donation form itself. Place anywhere - it starts hidden and is revealed by clicking {codes_submit_toggle}.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Code Donation Form -->
      <details class="card chevron" data-token-card data-tpl-group="codes-form" <?= $_grp('codes-form') ?>>
        <summary class="chevron-head">Code Donation Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Arrange and label every field of the Code Donation form. Write any introductory text directly into the template. Each field token has a "_input" version that prints just the bare input (no label/wrapper) for custom layouts.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_codes_submit_form_template', '{listing_title}',   '{listing_title}',   'The listing\'s display name.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_code_image}',       '{field_code_image}',       'The file upload field, with label and wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_code_image_input}', '{field_code_image_input}', 'Just the file input, no label or wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_submitter_name}',       '{field_submitter_name}',       'The Name field, with label and wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_submitter_name_input}', '{field_submitter_name_input}', 'Just the Name input, no label or wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_submitter_email}',       '{field_submitter_email}',       'The Email field, with label and wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_submitter_email_input}', '{field_submitter_email_input}', 'Just the Email input, no label or wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_submitter_url}',       '{field_submitter_url}',         'The Website field, with label and wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{field_submitter_url_input}', '{field_submitter_url_input}',   'Just the Website input, no label or wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{captcha_block}',       '{captcha_block}',       'The captcha question field, with label and wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{captcha_block_input}', '{captcha_block_input}', 'Just the captcha answer input, no label or wrapper.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{captcha_question}', '{captcha_question}', 'The captcha question text on its own.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{submit_button}', '{submit_button}', 'The "Submit Code" submit button.') ?>
            <?= $tok('listing_default_codes_submit_form_template', '{clear_button}',  '{clear_button}',  'The "Clear" reset button.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Affiliates -->
      <details class="card chevron" data-token-card data-tpl-group="affiliates" <?= $_grp('affiliates') ?>>
        <summary class="chevron-head">Affiliates Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Use {each_affiliate}...{/each_affiliate} to design each row yourself.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_affiliates_section_template', '{each_affiliate}{/each_affiliate}', '{each_affiliate}...{/each_affiliate}', 'Repeats the HTML inside it once for each affiliate.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{aff_name}',      '{aff_name}',      'The affiliate site name. Use inside {each_affiliate}.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{aff_url}',       '{aff_url}',       'The affiliate site link. Use inside {each_affiliate}.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{aff_image_url}', '{aff_image_url}', 'The affiliate image URL. Empty when there is no image. Use inside {each_affiliate}.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{aff_image}', '{aff_image}', 'The affiliate&rsquo;s whole picture (an &lt;img&gt; with its name as the alt text), or nothing when there is no image. Use inside {each_affiliate}.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{affiliates_count}', '{affiliates_count}', 'How many active affiliates this listing has.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{affiliate_apply_url}',                '{affiliate_apply_url}',                   'URL of the affiliate application form for this listing.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{affiliate_apply_toggle}',              '{affiliate_apply_toggle}',                'Clickable trigger (link or button) that shows/hides the affiliate application form. Label and style are configurable above. Empty when applications are disabled.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{affiliate_apply_form}', '{affiliate_apply_form}', 'The affiliate application form itself. Place anywhere - it starts hidden and is revealed by clicking {affiliate_apply_toggle}.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{if_affiliates}{/if_affiliates}',       '{if_affiliates}...{/if_affiliates}',       'Shows only when this listing has at least one affiliate.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{if_no_affiliates}{/if_no_affiliates}', '{if_no_affiliates}...{/if_no_affiliates}', 'Shows only when this listing has no affiliates.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{if_aff_image}{/if_aff_image}',       '{if_aff_image}...{/if_aff_image}',       'Inside {each_affiliate}, shows only when the affiliate has an image.') ?>
            <?= $tok('listing_default_affiliates_section_template', '{if_no_aff_image}{/if_no_aff_image}', '{if_no_aff_image}...{/if_no_aff_image}', 'Inside {each_affiliate}, shows only when the affiliate has no image.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Affiliate Application -->
      <details class="card chevron" data-token-card data-tpl-group="affiliate-form" <?= $_grp('affiliate-form') ?>>
        <summary class="chevron-head">Affiliate Application Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Arrange and label every field of the affiliate application form. Write any introductory text directly into the template. Each field token has a "_input" version that prints just the bare input (no label/wrapper) for custom layouts.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_affiliate_apply_form_template', '{listing_title}',   '{listing_title}',   'The listing\'s display name.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_name}',       '{field_name}',       'The Site Name field, with label and wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_name_input}', '{field_name_input}', 'Just the Site Name input, no label or wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_url}',       '{field_url}',       'The Site URL field, with label and wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_url_input}', '{field_url_input}', 'Just the URL input, no label or wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_email}',       '{field_email}',       'The Email field (optional), with label and wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_email_input}', '{field_email_input}', 'Just the Email input, no label or wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_image}',       '{field_image}',       'The site button/image upload field, with label and wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_image_input}', '{field_image_input}', 'Just the file input (styled drop zone), no label or wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_message}',       '{field_message}',       'The Message textarea (optional), with label and wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{field_message_input}', '{field_message_input}', 'Just the Message textarea, no label or wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{captcha_block}',       '{captcha_block}',       'The captcha question field, with label and wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{captcha_block_input}', '{captcha_block_input}', 'Just the captcha answer input, no label or wrapper.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{captcha_question}', '{captcha_question}', 'The captcha question text on its own.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{submit_button}', '{submit_button}', 'The "Submit Application" submit button.') ?>
            <?= $tok('listing_default_affiliate_apply_form_template', '{clear_button}',  '{clear_button}',  'The "Clear" reset button.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Contact Form -->
      <details class="card chevron" data-token-card data-tpl-group="contact-form" <?= $_grp('contact-form') ?>>
        <summary class="chevron-head">Contact Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Arrange and label every field of the contact form. Each field token has a "_input" version that prints just the bare input (no label/wrapper) for custom layouts.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_contact_form_template', '{listing_title}',         '{listing_title}',         'The listing\'s display name.') ?>
            <?= $tok('listing_default_contact_form_template', '{listing_subject}',       '{listing_subject}',       'What this listing is about (e.g. &ldquo;Archeology&rdquo;, &ldquo;Marilyn Monroe&rdquo;).') ?>
            <?= $tok('listing_default_contact_form_template', '{listing_url}',           '{listing_url}',           'The link to the listing.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_name}',            '{field_name}',            'The Name field, with label and wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_name_input}',      '{field_name_input}',      'Just the Name input, no label or wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_email}',           '{field_email}',           'The Email field, with label and wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_email_input}',     '{field_email_input}',     'Just the Email input, no label or wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_url}',             '{field_url}',             'The Website URL field (optional), with label and wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_url_input}',       '{field_url_input}',       'Just the Website URL input, no label or wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_subject}',         '{field_subject}',         'The Subject dropdown, with label and wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_subject_input}',   '{field_subject_input}',   'Just the Subject select element, no label or wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_message}',         '{field_message}',         'The Message textarea, with label and wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{field_message_input}',   '{field_message_input}',   'Just the Message textarea, no label or wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{captcha_block}',         '{captcha_block}',         'The captcha field, with label and wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{captcha_block_input}',   '{captcha_block_input}',   'Just the captcha answer input, no label or wrapper.') ?>
            <?= $tok('listing_default_contact_form_template', '{captcha_question}',      '{captcha_question}',      'The captcha question text on its own.') ?>
            <?= $tok('listing_default_contact_form_template', '{submit_button}',         '{submit_button}',         'The "Send Message" submit button.') ?>
            <?= $tok('listing_default_contact_form_template', '{clear_button}',          '{clear_button}',          'The "Clear" reset button.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- Newsfeed -->
      <details class="card chevron" data-token-card data-tpl-group="newsfeed" <?= $_grp('newsfeed') ?>>
        <summary class="chevron-head">News Feed Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint form-hint--spaced" data-token-search-help>Wrap each entry in {each_newsfeed_entry}...{/each_newsfeed_entry}. Luster repeats it once per news feed entry. Requires the News Feed add-on.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('listing_default_newsfeed_template', '{listing_title}',   '{listing_title}',   'The listing\'s display name.') ?>
            <?= $tok('listing_default_newsfeed_template', '{listing_subject}', '{listing_subject}', 'What the listing is about (the subject/topic, e.g. "Archaeology").') ?>
            <?= $tok('listing_default_newsfeed_template', '{listing_url}',     '{listing_url}',     'The link to the listing.') ?>
            <?= $tok('listing_default_newsfeed_template', '{if_newsfeed}{/if_newsfeed}',       '{if_newsfeed}...{/if_newsfeed}',       'Shows only when there is at least one entry on the current page.') ?>
            <?= $tok('listing_default_newsfeed_template', '{if_no_newsfeed}{/if_no_newsfeed}', '{if_no_newsfeed}...{/if_no_newsfeed}', 'Shows when the current page has no entries (use for an empty state message).') ?>
            <?= $tok('listing_default_newsfeed_template', '{each_newsfeed_entry}{/each_newsfeed_entry}', '{each_newsfeed_entry}...{/each_newsfeed_entry}', 'Repeats the HTML inside it once for each entry shown.') ?>
            <?= $tok('listing_default_newsfeed_template', '{newsfeed_title}',      '{newsfeed_title}',      'The entry title.') ?>
            <?= $tok('listing_default_newsfeed_template', '{newsfeed_date}',       '{newsfeed_date}',       'The posted date in human-readable format, e.g. June 1, 2025.') ?>
            <?= $tok('listing_default_newsfeed_template', '{newsfeed_author}',     '{newsfeed_author}',     'The author name. Empty when not set.') ?>
            <?= $tok('listing_default_newsfeed_template', '{newsfeed_categories}', '{newsfeed_categories}', 'Category names, comma-separated. Empty when not set.') ?>
            <?= $tok('listing_default_newsfeed_template', '{newsfeed_body_html}',  '{newsfeed_body_html}',  'The entry body text. Line breaks become <br>, and a small set of formatting tags (bold, links, images, etc.) is allowed — anything else shows as plain text.') ?>
            <?= $tok('listing_default_newsfeed_template', '{if_author}{/if_author}',         '{if_author}...{/if_author}',         'Shows only when the entry has an author set.') ?>
            <?= $tok('listing_default_newsfeed_template', '{if_categories}{/if_categories}', '{if_categories}...{/if_categories}', 'Shows only when the entry has categories set.') ?>
          </tbody></table>
        </div>
      </details>

    </div><!-- /.composer-side -->
  </div><!-- /.composer-grid -->
</form>

<script type="application/json" id="luster-coltpl-defaults">
<?= json_encode(array_merge($d, [
    'listing_default_members_template__list'  => ListingSettingsRepo::defaultMembersListTemplate(),
    'listing_default_members_template__table' => ListingSettingsRepo::defaultMembersTemplate(),
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
</script>

<script type="application/json" id="luster-coltpl-meta"><?= json_encode([
    'previewUrl' => $b . '/admin/listings/global-templates/preview',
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

<div id="tpl-hist-modal" class="modal-backdrop is-hidden" role="dialog" aria-modal="true" aria-label="Revision history">
  <div class="modal modal--wide">
    <div class="modal-header">
      <span id="tpl-hist-title" class="modal-title">Revision History</span>
      <div class="modal-header-actions">
        <button type="button" id="tpl-hist-close" class="btn btn-tertiary btn-sm" aria-label="Close">&times;&ensp;Close</button>
      </div>
    </div>
    <div class="modal-body" id="tpl-hist-body"></div>
    <div class="modal-footer">
      <button type="button" id="tpl-hist-flush" class="btn btn-danger btn-sm">Flush History</button>
      <button type="button" id="tpl-hist-cancel" class="btn btn-quaternary btn-sm">Close</button>
    </div>
  </div>
</div>
