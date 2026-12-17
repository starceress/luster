<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin collective templates editor page. Provides a side-by-side template
 editor with token reference panel for customising the HTML output of all
 collective-level embeds, including owned listings, joined listings,
 affiliates, statistics, codes, and add-on templates.
*/

declare(strict_types=1);
use Luster\Core\View;
use Luster\Repositories\SiteSettingsRepo;

$b  = rtrim(View::e($base_url ?? ''), '/');
$ct = $collective_templates ?? [];
$d  = SiteSettingsRepo::collectiveDefaults();

$ownedVal           = $ct['owned_template']                              ?: $d['owned_template'];
$pastOwnedVal       = $ct['past_owned_template']                         ?: $d['past_owned_template'];
$randomVal          = $ct['random_listing_template']                     ?: $d['random_listing_template'];
$latestVal          = $ct['latest_listing_template']                     ?: $d['latest_listing_template'];
$randomJoinedVal    = $ct['random_joined_listing_template']              ?: $d['random_joined_listing_template'];
$latestJoinedVal    = $ct['latest_joined_listing_template']              ?: $d['latest_joined_listing_template'];
$joinedVal          = $ct['joined_template']                             ?: $d['joined_template'];
$affSectionVal      = $ct['collective_affiliates_section_template']      ?: $d['collective_affiliates_section_template'];
$statsVal           = $ct['collective_stats_template']                   ?: $d['collective_stats_template'];
$affApplyFormVal    = $ct['collective_affiliate_apply_form_template']  ?: $d['collective_affiliate_apply_form_template'];
$adoptionFormVal    = $ct['collective_adoption_form_template']          ?: ($d['collective_adoption_form_template'] ?? '');
$kimSignupFormVal   = $ct['kim_signup_form_template']                   ?: $d['kim_signup_form_template'];
$wishlistVal          = $ct['wishlist_template']                        ?: $d['wishlist_template'];
$collectiveUpdatesVal = $ct['collective_newsfeed_template']             ?: $d['collective_newsfeed_template'];
$collectiveCodesVal   = $ct['collective_codes_template']                ?: $d['collective_codes_template'];
$collectiveCodesSubmitFormVal = $ct['collective_codes_submit_form_template'] ?: $d['collective_codes_submit_form_template'];
$kimListOverviewVal       = $ct['collective_kim_list_overview_template']       ?: ($d['collective_kim_list_overview_template'] ?? '');
$kimListSubjectVal        = $ct['collective_kim_list_subject_template']        ?: ($d['collective_kim_list_subject_template'] ?? '');
$kimListGroupedVal        = $ct['collective_kim_list_grouped_template']        ?: ($d['collective_kim_list_grouped_template'] ?? '');
$kimUpdateFormVal         = $ct['kim_update_form_template']                    ?: ($d['kim_update_form_template'] ?? '');
$kimResetFormVal          = $ct['kim_reset_form_template']                     ?: ($d['kim_reset_form_template'] ?? '');
$contactFormVal           = $ct['collective_contact_form_template']            ?: ($d['collective_contact_form_template'] ?? '');
$collectiveUpdateFormVal  = $ct['collective_update_form_template']             ?: ($d['collective_update_form_template'] ?? '');
$successVal               = $ct['collective_success_template']                 ?: ($d['collective_success_template'] ?? '');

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

// Helper: returns 'hidden' when the active group does not match $g.
$_grp = static fn(string $g): string => ($activeGroup !== 'all' && $activeGroup !== $g) ? 'hidden' : '';

// Source badge helper -- Custom when a value is actually stored for this key,
// Built-in when it falls through to SiteSettingsRepo::collectiveDefaults().
$srcBadge = static function (string $key) use ($ct): string {
    return (($ct[$key] ?? '') !== '')
        ? '<span class="badge badge-current badge-inline-sm">Custom</span>'
        : '<span class="badge badge-inactive badge-inline-sm">Built-in</span>';
};
?>

<div class="toolbar">
  <div class="actions-row">
    <a href="<?= $b ?>/admin/collective" class="link">&larr; Back to Collective</a>
  </div>
  <div class="actions-row actions-row--right">
    <a href="<?= $b ?>/admin/templates/check-all" class="btn btn-quaternary btn-sm">Check All Templates</a>
    <a href="<?= $b ?>/admin/collective/snippets" class="btn btn-quaternary btn-sm">Collective Embed Snippets</a>
  </div>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php include LUSTER_BASE . '/templates/admin/_template-check-flash.php'; ?>
<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="filter-panel is-open" id="tpl-filter-panel">
  <div class="filter-row" id="tpl-filter-row">
    <label for="tpl-group-select" class="tpl-filter-label">Select Template:</label>
    <div class="select-wrap">
      <select id="tpl-group-select">
        <option value="all"<?= $activeGroup === 'all' ? ' selected' : '' ?>>All Templates</option>
        <option value="adoption"<?= $activeGroup === 'adoption' ? ' selected' : '' ?>>Adoption Form</option>
        <option value="affiliate-form"<?= $activeGroup === 'affiliate-form' ? ' selected' : '' ?>>Affiliate Application</option>
        <option value="affiliates"<?= $activeGroup === 'affiliates' ? ' selected' : '' ?>>Affiliates</option>
        <option value="codes-form"<?= $activeGroup === 'codes-form' ? ' selected' : '' ?>>Code Donation Form</option>
        <option value="codes"<?= $activeGroup === 'codes' ? ' selected' : '' ?>>Codes</option>
        <option value="collective-update-form"<?= $activeGroup === 'collective-update-form' ? ' selected' : '' ?>>Collective Update Membership Form</option>
        <option value="contact"<?= $activeGroup === 'contact' ? ' selected' : '' ?>>Contact Form</option>
        <option value="joined"<?= $activeGroup === 'joined' ? ' selected' : '' ?>>Joined Listings</option>
        <option value="kim-grouped"<?= $activeGroup === 'kim-grouped' ? ' selected' : '' ?>>KIM Grouped View</option>
        <option value="kim-overview"<?= $activeGroup === 'kim-overview' ? ' selected' : '' ?>>KIM List</option>
        <option value="kim-reset"<?= $activeGroup === 'kim-reset' ? ' selected' : '' ?>>KIM Reset Form</option>
        <option value="kim-signup"<?= $activeGroup === 'kim-signup' ? ' selected' : '' ?>>KIM Join Form</option>
        <option value="kim-subject"<?= $activeGroup === 'kim-subject' ? ' selected' : '' ?>>KIM Subject View</option>
        <option value="kim-update"<?= $activeGroup === 'kim-update' ? ' selected' : '' ?>>KIM Update Form</option>
        <option value="latest-joined"<?= $activeGroup === 'latest-joined' ? ' selected' : '' ?>>Latest Joined</option>
        <option value="latest-owned"<?= $activeGroup === 'latest-owned' ? ' selected' : '' ?>>Latest Owned</option>
        <option value="newsfeed"<?= $activeGroup === 'newsfeed' ? ' selected' : '' ?>>News Feed</option>
        <option value="owned"<?= $activeGroup === 'owned' ? ' selected' : '' ?>>Owned Listings</option>
        <option value="past-owned"<?= $activeGroup === 'past-owned' ? ' selected' : '' ?>>Past Listings</option>
        <option value="random-joined"<?= $activeGroup === 'random-joined' ? ' selected' : '' ?>>Random Joined</option>
        <option value="random-owned"<?= $activeGroup === 'random-owned' ? ' selected' : '' ?>>Random Owned</option>
        <option value="stats"<?= $activeGroup === 'stats' ? ' selected' : '' ?>>Statistics</option>
        <option value="success"<?= $activeGroup === 'success' ? ' selected' : '' ?>>Success Message</option>
        <option value="wishlist"<?= $activeGroup === 'wishlist' ? ' selected' : '' ?>>Wishlist</option>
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

<form method="POST" action="<?= $b ?>/admin/settings/templates" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
  <input type="hidden" name="return_group" id="tpl-return-group" value="<?= View::e($activeGroup) ?>">

  <div class="composer-grid" id="tab-templates"
       data-tpl-base="<?= $b ?>/admin/collective/templates"
       data-tpl-csrf="<?= View::e($csrf_token ?? '') ?>">

    <!-- ── Left column: template editors ─────────────────────────────────── -->
    <div class="card card--gradient">
      <div class="panel-header">
        <div class="panel-header-icon"><?= View::icon('embed') ?></div>
        <div class="panel-header-meta">
          <div class="panel-header-title">Collective HTML Templates</div>
          <div class="panel-header-sub">Choose the HTML Luster prints for collective pages, embeds, owned listings, joined listings, affiliates, and stats.</div>
        </div>
      </div>

      <div class="tpl-reset-all-row card-body" data-tpl-group="all" <?= $activeGroup !== 'all' ? 'hidden' : '' ?>>
        <div class="actions-row actions-row--wrap tpl-actions-row">
          <button type="button" class="btn btn-tertiary btn-sm"
                  id="fl-reset-all-templates"
                  data-action="<?= $b ?>/admin/settings/templates/reset-all"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>"
                  data-confirm="Reset all collective templates to the built-in defaults?&#10;&#10;Any collective template customisations will be lost.">Reset All Templates to Default</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-export-btn"
                  data-endpoint="<?= $b ?>/admin/collective/templates/template-pack/export"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Export as JSON</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-export-zip-btn"
                  data-endpoint="<?= $b ?>/admin/collective/templates/template-pack/export-zip"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Export as ZIP</button>
          <button type="button" class="btn btn-secondary btn-sm"
                  id="fl-tpack-import-btn"
                  data-endpoint="<?= $b ?>/admin/collective/templates/template-pack/import-preview"
                  data-apply-endpoint="<?= $b ?>/admin/collective/templates/template-pack/import-apply"
                  data-csrf="<?= View::e($csrf_token ?? '') ?>">Import Templates (.json)</button>
        </div>
        <input type="file" id="fl-tpack-file-input" accept=".json" style="display:none">
      </div>

      <div class="card-body">

        <!-- ── Owned Listings ── -->
        <div class="tpl-group-section" data-tpl-group="owned" <?= $_grp('owned') ?>>
          <div class="section-label">Owned Listings <?= $srcBadge('owned_template') ?></div>
          <div class="field-group">
            <textarea name="owned_template" id="owned_template" class="form form-mono" spellcheck="false" aria-label="Owned Listings template"><?= View::e($ownedVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="owned" data-textarea="owned_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="owned" data-textarea="owned_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="owned_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Past Listings ── -->
        <div class="tpl-group-section" data-tpl-group="past-owned" <?= $_grp('past-owned') ?>>
          <div class="section-label">Past Listings <?= $srcBadge('past_owned_template') ?></div>
          <p class="form-hint mb-md">Used by the Past Listings view (Closed + Adopted Out combined). Independent from the Owned Listings template above, so Past can look different from your current/upcoming/pending list.</p>
          <div class="field-group">
            <textarea name="past_owned_template" id="past_owned_template" class="form form-mono" spellcheck="false" aria-label="Past Listings template"><?= View::e($pastOwnedVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="past_owned" data-textarea="past_owned_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="past_owned" data-textarea="past_owned_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="past_owned_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Latest Owned ── -->
        <div class="tpl-group-section" data-tpl-group="latest-owned" <?= $_grp('latest-owned') ?>>
          <div class="section-label">Latest Owned <?= $srcBadge('latest_listing_template') ?></div>
          <p class="form-hint mb-md">Used by the Latest Owned embed. Styles the most recently opened listing.</p>
          <div class="field-group">
            <textarea name="latest_listing_template" id="latest_listing_template" class="form form-mono" spellcheck="false" aria-label="Latest Owned template"><?= View::e($latestVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="latest" data-textarea="latest_listing_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="latest" data-textarea="latest_listing_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="latest_listing_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Random Owned ── -->
        <div class="tpl-group-section" data-tpl-group="random-owned" <?= $_grp('random-owned') ?>>
          <div class="section-label">Random Owned <?= $srcBadge('random_listing_template') ?></div>
          <p class="form-hint mb-md">Used by the Random Owned embed. Styles one listing chosen at random from your active pool.</p>
          <div class="field-group">
            <textarea name="random_listing_template" id="random_listing_template" class="form form-mono" spellcheck="false" aria-label="Random Owned template"><?= View::e($randomVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="random" data-textarea="random_listing_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="random" data-textarea="random_listing_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="random_listing_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Collective Update Membership Form ── -->
        <div class="tpl-group-section" data-tpl-group="collective-update-form" <?= $_grp('collective-update-form') ?>>
          <div class="section-label">Collective Update Membership Form <?= $srcBadge('collective_update_form_template') ?></div>
          <p class="form-hint mb-md">Used by the Collective Update Membership Form embed. Controls the email-request step (Step 1) that sends a verification link. The update form (Step 2) is rendered automatically and is not customisable here.</p>
          <div class="field-group">
            <textarea name="collective_update_form_template" id="collective_update_form_template" class="form form-mono" spellcheck="false" aria-label="Collective Update Membership Form template"><?= View::e($collectiveUpdateFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_update_form" data-textarea="collective_update_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_update_form" data-textarea="collective_update_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_update_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Joined Listings ── -->
        <div class="tpl-group-section" data-tpl-group="joined" <?= $_grp('joined') ?>>
          <div class="section-label">Joined Listings <?= $srcBadge('joined_template') ?></div>
          <div class="field-group">
            <textarea name="joined_template" id="joined_template" class="form form-mono" spellcheck="false" aria-label="Joined Listings template"><?= View::e($joinedVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="joined" data-textarea="joined_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="joined" data-textarea="joined_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="joined_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Latest Joined ── -->
        <div class="tpl-group-section" data-tpl-group="latest-joined" <?= $_grp('latest-joined') ?>>
          <div class="section-label">Latest Joined <?= $srcBadge('latest_joined_listing_template') ?></div>
          <p class="form-hint mb-md">Used by the Latest Joined Listing embed. Styles the most recently joined active, approved listing.</p>
          <div class="field-group">
            <textarea name="latest_joined_listing_template" id="latest_joined_listing_template" class="form form-mono" spellcheck="false" aria-label="Latest Joined template"><?= View::e($latestJoinedVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="latest-joined" data-textarea="latest_joined_listing_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="latest-joined" data-textarea="latest_joined_listing_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="latest_joined_listing_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Random Joined ── -->
        <div class="tpl-group-section" data-tpl-group="random-joined" <?= $_grp('random-joined') ?>>
          <div class="section-label">Random Joined <?= $srcBadge('random_joined_listing_template') ?></div>
          <p class="form-hint mb-md">Used by the Random Joined Listing embed. Styles one joined listing chosen at random from your active, approved pool.</p>
          <div class="field-group">
            <textarea name="random_joined_listing_template" id="random_joined_listing_template" class="form form-mono" spellcheck="false" aria-label="Random Joined template"><?= View::e($randomJoinedVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="random-joined" data-textarea="random_joined_listing_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="random-joined" data-textarea="random_joined_listing_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="random_joined_listing_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Statistics ── -->
        <div class="tpl-group-section" data-tpl-group="stats" <?= $_grp('stats') ?>>
          <div class="section-label">Statistics <?= $srcBadge('collective_stats_template') ?></div>
          <div class="field-group">
            <textarea name="collective_stats_template" id="collective_stats_template" class="form form-mono" spellcheck="false" aria-label="Statistics template"><?= View::e($statsVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_stats" data-textarea="collective_stats_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_stats" data-textarea="collective_stats_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_stats_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Codes ── -->
        <div class="tpl-group-section" data-tpl-group="codes" <?= $_grp('codes') ?>>
          <div class="section-label">Codes <?= $srcBadge('collective_codes_template') ?></div>
          <p class="form-hint mb-md">Controls how collective-wide fan codes (codes with no listing assigned) are displayed. Use <code>{each_size_group}&hellip;{/each_size_group}</code> to group codes by dimensions, or a single <code>{each_code}&hellip;{/each_code}</code> loop for a flat gallery.</p>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="ct-cs-style">Toggle style</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="ct-cs-style" name="collective_codes_submit_style" class="form">
                  <option value="link" <?= ($collective_codes_submit_style ?? 'button') === 'link' ? 'selected' : '' ?>>Text link</option>
                  <option value="button" <?= ($collective_codes_submit_style ?? 'button') === 'button' ? 'selected' : '' ?>>Button</option>
                </select>
              </div>
              <p class="form-hint">How the <code>{codes_submit_toggle}</code> appears &mdash; as a plain underlined link or a styled button.</p>
            </div>
          </div>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="ct-cs-toggle-label">Toggle label</label>
            <div>
              <input id="ct-cs-toggle-label" type="text" name="collective_codes_submit_toggle_label" class="form" maxlength="200"
                     value="<?= View::e($collective_codes_submit_toggle_label ?? '') ?>"
                     placeholder="<?= View::e(SiteSettingsRepo::CODES_SUBMIT_TOGGLE_LABEL) ?>">
              <p class="form-hint">Default text for the <code>{codes_submit_toggle}</code>. Leave blank for the built-in default.</p>
            </div>
          </div>

          <div class="field-group">
            <textarea name="collective_codes_template" id="collective_codes_template" class="form form-mono" spellcheck="false" aria-label="Codes template"><?= View::e($collectiveCodesVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_codes" data-textarea="collective_codes_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_codes" data-textarea="collective_codes_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_codes_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Code Donation Form ── -->
        <div class="tpl-group-section" data-tpl-group="codes-form" <?= $_grp('codes-form') ?>>
          <div class="section-label">Code Donation Form <?= $srcBadge('collective_codes_submit_form_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the code donation form shown by the collective Code Donation embed. Use the tokens on the right to arrange fields. Leave blank to use the built-in form.</p>
          <div class="field-group">
            <textarea name="collective_codes_submit_form_template" id="collective_codes_submit_form_template" class="form form-mono" spellcheck="false" aria-label="Code Donation Form template"><?= View::e($collectiveCodesSubmitFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_codes_submit_form" data-textarea="collective_codes_submit_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_codes_submit_form" data-textarea="collective_codes_submit_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_codes_submit_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Affiliates ── -->
        <div class="tpl-group-section" data-tpl-group="affiliates" <?= $_grp('affiliates') ?>>
          <div class="section-label">Affiliates <?= $srcBadge('collective_affiliates_section_template') ?></div>
          <p class="form-hint mb-md">Controls the full affiliates section on <code>/affiliates</code> and the collective affiliates embed. Use <code>{each_affiliate}&hellip;{/each_affiliate}</code> to design each row yourself.</p>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="ct-aff-style">Toggle style</label>
            <div>
              <div class="select-wrap select-auto">
                <select id="ct-aff-style" name="collective_affiliate_apply_style" class="form">
                  <option value="link" <?= ($collective_affiliate_apply_style ?? 'button') === 'link' ? 'selected' : '' ?>>Text link</option>
                  <option value="button" <?= ($collective_affiliate_apply_style ?? 'button') === 'button' ? 'selected' : '' ?>>Button</option>
                </select>
              </div>
              <p class="form-hint">How the <code>{affiliate_apply_toggle}</code> appears &mdash; as a plain underlined link or a styled button.</p>
            </div>
          </div>

          <div class="field-row field-row--spaced">
            <label class="field-label" for="ct-aff-toggle-label">Toggle label</label>
            <div>
              <input id="ct-aff-toggle-label" type="text" name="collective_affiliate_apply_toggle_label" class="form" maxlength="200"
                     value="<?= View::e($collective_affiliate_apply_toggle_label ?? '') ?>"
                     placeholder="<?= View::e(SiteSettingsRepo::AFFILIATE_APPLY_TOGGLE_LABEL) ?>">
              <p class="form-hint">Default text for the <code>{affiliate_apply_toggle}</code>. Leave blank for the built-in default.</p>
            </div>
          </div>

          <div class="field-group">
            <textarea name="collective_affiliates_section_template" id="collective_affiliates_section_template" class="form form-mono" spellcheck="false" aria-label="Affiliates template"><?= View::e($affSectionVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_affiliates_section" data-textarea="collective_affiliates_section_template"><?= View::icon('eye-on') ?> Preview</button>
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_affiliates_section" data-textarea="collective_affiliates_section_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_affiliates_section_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Affiliate Application ── -->
        <div class="tpl-group-section" data-tpl-group="affiliate-form" <?= $_grp('affiliate-form') ?>>
          <div class="section-label">Affiliate Application <?= $srcBadge('collective_affiliate_apply_form_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the collective affiliate application form. Use the tokens on the right to arrange fields. This template is used by the affiliate-apply embed in collective mode.</p>
          <div class="field-group">
            <textarea name="collective_affiliate_apply_form_template" id="collective_affiliate_apply_form_template" class="form form-mono" spellcheck="false" aria-label="Affiliate Application template"><?= View::e($affApplyFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_affiliate_apply_form" data-textarea="collective_affiliate_apply_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_affiliate_apply_form" data-textarea="collective_affiliate_apply_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_affiliate_apply_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Contact Form ── -->
        <div class="tpl-group-section" data-tpl-group="contact" <?= $_grp('contact') ?>>
          <div class="section-label">Contact Form <?= $srcBadge('collective_contact_form_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the collective contact form. Use the tokens on the right to arrange fields. Leave blank to use the built-in form.</p>
          <div class="field-group">
            <textarea name="collective_contact_form_template" id="collective_contact_form_template" class="form form-mono" spellcheck="false" aria-label="Contact Form template"><?= View::e($contactFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_contact_form" data-textarea="collective_contact_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_contact_form" data-textarea="collective_contact_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_contact_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Success Message ── -->
        <div class="tpl-group-section" data-tpl-group="success" <?= $_grp('success') ?>>
          <div class="section-label">Success Message <?= $srcBadge('collective_success_template') ?></div>
          <p class="form-hint mb-md">What fans see after one of the collective&rsquo;s own forms worked: the contact form, affiliate application, code donation, adoption form, the KIM List&rsquo;s forms and the Collective Update Membership Form. One part per moment, each inside its <code>{if_...}</code> condition; a part you leave out shows Luster&rsquo;s own sentence. A listing&rsquo;s forms use that listing&rsquo;s Success Message instead.</p>
          <div class="field-group">
            <textarea name="collective_success_template" id="collective_success_template" class="form form-mono" spellcheck="false" aria-label="Success Message template"><?= View::e($successVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_success" data-textarea="collective_success_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_success" data-textarea="collective_success_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_success_template">Reset to Luster Default</button>
          </div>
          <?php
            $old_success_owner = 'Your collective';
            include __DIR__ . '/../listings/_old-success-messages.php';
          ?>
        </div>

        <!-- ── KIM List ── -->
        <div class="tpl-group-section" data-tpl-group="kim-overview" <?= $_grp('kim-overview') ?>>
          <div class="section-label">KIM List <?= $srcBadge('collective_kim_list_overview_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the public KIM list (<code>/kim/list</code>). Use <code>{each_kim_listing}&hellip;{/each_kim_listing}</code> to design each listing row.</p>
          <div class="field-group">
            <textarea name="collective_kim_list_overview_template" id="collective_kim_list_overview_template" class="form form-mono" spellcheck="false" aria-label="KIM List template"><?= View::e($kimListOverviewVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_kim_list_overview" data-textarea="collective_kim_list_overview_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_kim_list_overview" data-textarea="collective_kim_list_overview_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_kim_list_overview_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── KIM Subject View ── -->
        <div class="tpl-group-section" data-tpl-group="kim-subject" <?= $_grp('kim-subject') ?>>
          <div class="section-label">KIM Subject View <?= $srcBadge('collective_kim_list_subject_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the KIM member list for a single listing (<code>/kim/list/{id}</code>). Use <code>{each_kim_member}&hellip;{/each_kim_member}</code> to design each member row.</p>
          <div class="field-group">
            <textarea name="collective_kim_list_subject_template" id="collective_kim_list_subject_template" class="form form-mono" spellcheck="false" aria-label="KIM Subject View template"><?= View::e($kimListSubjectVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_kim_list_subject" data-textarea="collective_kim_list_subject_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_kim_list_subject" data-textarea="collective_kim_list_subject_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_kim_list_subject_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── KIM Grouped View ── -->
        <div class="tpl-group-section" data-tpl-group="kim-grouped" <?= $_grp('kim-grouped') ?>>
          <div class="section-label">KIM Grouped View <?= $srcBadge('collective_kim_list_grouped_template') ?></div>
          <p class="form-hint mb-md">Controls the KIM list that shows every listing&rsquo;s approved KIM members under its name, as Fanatically&rsquo;s KIM page does (<code>$luster_kim_group_by_subject = true;</code>). Use <code>{each_kim_listing}&hellip;{/each_kim_listing}</code> for each listing, with <code>{each_kim_member}&hellip;{/each_kim_member}</code> inside it. A listing shows up to 50 members, with a &ldquo;See all&rdquo; link past that, and 25 listings a page. If the template leaves out <code>{pagination}</code> or <code>{listing_kim_more_url}</code>, Luster adds its own.</p>
          <div class="field-group">
            <textarea name="collective_kim_list_grouped_template" id="collective_kim_list_grouped_template" class="form form-mono" spellcheck="false" aria-label="KIM Grouped View template"><?= View::e($kimListGroupedVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_kim_list_grouped" data-textarea="collective_kim_list_grouped_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_kim_list_grouped" data-textarea="collective_kim_list_grouped_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_kim_list_grouped_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── KIM Join Form ── -->
        <div class="tpl-group-section" data-tpl-group="kim-signup" <?= $_grp('kim-signup') ?>>
          <div class="section-label">KIM Join Form <?= $srcBadge('kim_signup_form_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the KIM (Keep In Mind) join form. Use the tokens on the right to arrange fields.</p>
          <div class="field-group">
            <textarea name="kim_signup_form_template" id="kim_signup_form_template" class="form form-mono" spellcheck="false" aria-label="KIM Join Form template"><?= View::e($kimSignupFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="kim_signup_form" data-textarea="kim_signup_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="kim_signup_form" data-textarea="kim_signup_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="kim_signup_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── KIM Update Form ── -->
        <div class="tpl-group-section" data-tpl-group="kim-update" <?= $_grp('kim-update') ?>>
          <div class="section-label">KIM Update Form <?= $srcBadge('kim_update_form_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the KIM update form. Use the tokens on the right to arrange fields. Leave blank to use the built-in form.</p>
          <div class="field-group">
            <textarea name="kim_update_form_template" id="kim_update_form_template" class="form form-mono" spellcheck="false" aria-label="KIM Update Form template"><?= View::e($kimUpdateFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="kim_update_form" data-textarea="kim_update_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="kim_update_form" data-textarea="kim_update_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="kim_update_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── KIM Reset Form ── -->
        <div class="tpl-group-section" data-tpl-group="kim-reset" <?= $_grp('kim-reset') ?>>
          <div class="section-label">KIM Reset Form <?= $srcBadge('kim_reset_form_template') ?></div>
          <p class="form-hint mb-md">Controls only the email-entry step. The step where a member actually sets their new password is fixed and cannot be customized. Leave blank to use the built-in form.</p>
          <div class="field-group">
            <textarea name="kim_reset_form_template" id="kim_reset_form_template" class="form form-mono" spellcheck="false" aria-label="KIM Reset Form template"><?= View::e($kimResetFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="kim_reset_form" data-textarea="kim_reset_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="kim_reset_form" data-textarea="kim_reset_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="kim_reset_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Adoption ── -->
        <div class="tpl-group-section" data-tpl-group="adoption" <?= $_grp('adoption') ?>>
          <div class="section-label">Collective Adoption Form <?= $srcBadge('collective_adoption_form_template') ?></div>
          <p class="form-hint mb-md">Controls the layout of the collective adoption application form. Use the tokens on the right to arrange fields. Requires the Adoption add-on.</p>
          <div class="field-group">
            <textarea name="collective_adoption_form_template" id="collective_adoption_form_template" class="form form-mono" spellcheck="false" aria-label="Collective Adoption Form template"><?= View::e($adoptionFormVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_adopt_form" data-textarea="collective_adoption_form_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_adopt_form" data-textarea="collective_adoption_form_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_adoption_form_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── Wishlist ── -->
        <div class="tpl-group-section" data-tpl-group="wishlist" <?= $_grp('wishlist') ?>>
          <div class="section-label">Wishlist <?= $srcBadge('wishlist_template') ?></div>
          <p class="form-hint mb-md">Used by the Wishlist embed. This template is self-contained &mdash; include your own wrapper element.</p>
          <div class="field-group">
            <textarea name="wishlist_template" id="wishlist_template" class="form form-mono" spellcheck="false" aria-label="Wishlist template"><?= View::e($wishlistVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="wishlist" data-textarea="wishlist_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="wishlist" data-textarea="wishlist_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="wishlist_template">Reset to Luster Default</button>
          </div>
        </div>

        <!-- ── News Feed ── -->
        <div class="tpl-group-section" data-tpl-group="newsfeed" <?= $_grp('newsfeed') ?>>
          <div class="section-label">News Feed <?= $srcBadge('collective_newsfeed_template') ?></div>
          <p class="form-hint mb-md">Used by the collective News Feed embed. Wrap each entry in <code>{each_newsfeed_entry}&hellip;{/each_newsfeed_entry}</code> &mdash; the outer wrapper and pagination are added automatically.</p>
          <div class="field-group">
            <textarea name="collective_newsfeed_template" id="collective_newsfeed_template" class="form form-mono" spellcheck="false" aria-label="News Feed template"><?= View::e($collectiveUpdatesVal) ?></textarea>
          </div>
          <div class="tpl-reset-row">
            <button type="button" class="btn btn-preview btn-xs coltpl-preview-btn" data-tpltype="collective_newsfeed" data-textarea="collective_newsfeed_template"><?= View::icon('eye-on') ?> Preview</button> &nbsp;
            <button type="button" class="btn btn-secondary btn-xs tpl-check-btn" data-tpltype="collective_newsfeed" data-textarea="collective_newsfeed_template">Check</button> &nbsp;
            <button type="button" class="btn btn-quaternary btn-xs" data-textarea="collective_newsfeed_template">Reset to Luster Default</button>
          </div>
        </div>

      </div>

      <div class="composer-footer">
        <button type="submit" class="btn btn-primary">Save Templates</button>
        <a href="<?= $b ?>/admin/listings" class="btn btn-ghost">Cancel</a>
      </div>
    </div>

    <!-- ── Right column: token reference ─────────────────────────────────── -->
    <div class="composer-side composer-side--sticky">

      <div class="filter-panel is-open token-search-wrap">
        <div class="search-field-wrap">
          <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
          <input type="search"
                 id="collective-token-search"
                 data-token-search
                 class="form"
                 placeholder="Search embed tokens"
                 autocomplete="off"
                 aria-label="Search embed tokens">
          <button type="button"
                  id="collective-token-search-clear"
                  data-token-search-clear
                  class="search-clear-btn search-clear-btn--token"
                  aria-label="Clear embed token search"
                  title="Clear search"><?= View::icon('x', ['aria-hidden' => 'true']) ?></button>
        </div>
      </div>

      <p id="collective-token-search-empty" data-token-search-empty class="form-hint form-hint--spaced" hidden>No tokens found.</p>

      <!-- ── Owned Listings ─────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="owned" <?= $_grp('owned') ?>>
        <summary class="chevron-head">Owned Listings Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Use {each_listing}...{/each_listing} for a flat list. Switch to {each_current}, {each_upcoming}, and {each_pending} for separate sections.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('owned_template', '{site_name}',                      '{site_name}',                      'The collective/site name.') ?>
            <?= $tok('owned_template', '{each_listing}{/each_listing}',   '{each_listing}...{/each_listing}',   'Repeats the HTML inside it once for each owned listing shown.') ?>
            <?= $tok('owned_template', '{each_current}{/each_current}',   '{each_current}...{/each_current}',   'Repeats the HTML inside it once for each current owned listing. Use with upcoming and pending blocks for separate sections.') ?>
            <?= $tok('owned_template', '{each_upcoming}{/each_upcoming}', '{each_upcoming}...{/each_upcoming}', 'Repeats the HTML inside it once for each upcoming owned listing.') ?>
            <?= $tok('owned_template', '{each_pending}{/each_pending}',   '{each_pending}...{/each_pending}',   'Repeats the HTML inside it once for each pending owned listing.') ?>
            <?= $tok('owned_template', '{listing_title}',      '{listing_title}',      'The listing display name.') ?>
            <?= $tok('owned_template', '{listing_url}',        '{listing_url}',        'The link to the listing.') ?>
            <?= $tok('owned_template', '{listing_subject}',    '{listing_subject}',    'What the listing is for.') ?>
            <?= $tok('owned_template', '{listing_subject_or_title}', '{listing_subject_or_title}', 'The subject, or the title when the listing has no subject.') ?>
            <?= $tok('owned_template', '{listing_status}',     '{listing_status}',     'The listing status: current, upcoming, or pending.') ?>
            <?= $tok('owned_template', '{date_opened}',        '{date_opened}',        'The date this listing opened.') ?>
            <?= $tok('owned_template', '{date_updated}',       '{date_updated}',       'The date this listing was last updated.') ?>
            <?= $tok('owned_template', '{listing_category}',   '{listing_category}',   'The listing category names, comma-separated.') ?>
            <?= $tok('owned_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('owned_template', '{listing_email}',      '{listing_email}',      'The contact email for this listing.') ?>
            <?= $tok('owned_template', '{listing_type}',       '{listing_type}',       'The listing type value.') ?>
            <?= $tok('owned_template', '{member_count}',          '{member_count}',          'How many approved members this listing has.') ?>
            <?= $tok('owned_template', '{member_pending_count}',  '{member_pending_count}',  'How many members are waiting for approval on this listing.') ?>
            <?= $tok('owned_template', '{country_count}',      '{country_count}',      'How many different countries are represented by approved members.') ?>
            <?= $tok('owned_template', '{approved_by}',        '{approved_by}',        'Network acronym from the &ldquo;Approved By&rdquo; dropdown only: &ldquo;TFL&rdquo;, &ldquo;TAFL&rdquo;, or empty. Plain text.') ?>
            <?= $tok('owned_template', '{network_name}',      '{network_name}',      'Full name of every network this listing has a category assigned under (Network &amp; Category on the listing edit page) &mdash; not the &ldquo;Approved By&rdquo; dropdown. Shows both joined with &ldquo;&amp;&rdquo; when categorized under TFL and TAFL.') ?>
            <?= $tok('owned_template', '{tfl_url}',            '{tfl_url}',            'TFL website URL.') ?>
            <?= $tok('owned_template', '{tafl_url}',           '{tafl_url}',           'TAFL website URL.') ?>
            <?= $tok('owned_template', '{listing_description}', '{listing_description}', 'The listing description, if set on the Edit Listing page.') ?>
            <?= $tok('owned_template', '{if_listing_image}{/if_listing_image}',       '{if_listing_image}...{/if_listing_image}',       'Shows only when the listing has an image.') ?>
            <?= $tok('owned_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the listing has no image.') ?>
            <?= $tok('owned_template', '{if_listing_url}{/if_listing_url}',           '{if_listing_url}...{/if_listing_url}',           'Shows only when the listing has a URL. Archived (Closed/Adopted Out) listings can have a blank URL.') ?>
            <?= $tok('owned_template', '{if_no_listing_url}{/if_no_listing_url}',     '{if_no_listing_url}...{/if_no_listing_url}',     'Shows only when the listing has no URL.') ?>
            <?= $tok('owned_template', '{adopted_to_name}',    '{adopted_to_name}',    'The new owner\'s name, for Adopted Out listings. Empty for Closed listings.') ?>
            <?= $tok('owned_template', '{adopted_to_url}',     '{adopted_to_url}',     'The new owner\'s URL, for Adopted Out listings. Empty for Closed listings.') ?>
            <?= $tok('owned_template', '{archive_note}',       '{archive_note}',       'The internal archive note, if one was set. Not shown by default in the built-in template since it\'s meant to be an internal note.') ?>
            <?= $tok('owned_template', '{archived_at}',        '{archived_at}',        'The date this listing was closed or adopted out. Empty when the date is unknown.') ?>
            <?= $tok('owned_template', '{if_archived_at}{/if_archived_at}',                   '{if_archived_at}...{/if_archived_at}',                   'Shows only when the listing has a closed or adopted-out date to show.') ?>
            <?= $tok('owned_template', '{if_archived_at_unknown}{/if_archived_at_unknown}', '{if_archived_at_unknown}...{/if_archived_at_unknown}', 'Shows only when the listing is Closed or Adopted Out and its date is marked unknown.') ?>
            <?= $tok('owned_template', '{if_status_closed}{/if_status_closed}',       '{if_status_closed}...{/if_status_closed}',       'Shows only when the listing is Closed &mdash; use for a status badge.') ?>
            <?= $tok('owned_template', '{if_status_adopted_out}{/if_status_adopted_out}', '{if_status_adopted_out}...{/if_status_adopted_out}', 'Shows only when the listing is Adopted Out &mdash; use for a status badge, or to show {adopted_to_name}.') ?>
            <?= $tok('owned_template', '{if_countries}{/if_countries}',               '{if_countries}...{/if_countries}',               'Shows only when this listing has at least one country.') ?>
            <?= $tok('owned_template', '{if_listing_category}{/if_listing_category}', '{if_listing_category}...{/if_listing_category}', 'Shows only when the listing has a category.') ?>
            <?= $tok('owned_template', '{if_date_opened}{/if_date_opened}', '{if_date_opened}...{/if_date_opened}', 'Shows only when the listing has an opened date.') ?>
            <?= $tok('owned_template', '{if_description}{/if_description}',          '{if_description}...{/if_description}',          'Shows only when this listing has a description set.') ?>
            <?= $tok('owned_template', '{if_pending}{/if_pending}',                   '{if_pending}...{/if_pending}',                   'Shows only when this listing has members waiting for approval.') ?>
            <?= $tok('owned_template', '{if_status_current}{/if_status_current}',     '{if_status_current}...{/if_status_current}',     'Shows only when the listing is current.') ?>
            <?= $tok('owned_template', '{if_status_upcoming}{/if_status_upcoming}',   '{if_status_upcoming}...{/if_status_upcoming}',   'Shows only when the listing is upcoming.') ?>
            <?= $tok('owned_template', '{if_status_pending}{/if_status_pending}',     '{if_status_pending}...{/if_status_pending}',     'Shows only when the listing is pending.') ?>
            <?= $tok('owned_template', '{if_date_updated}{/if_date_updated}',         '{if_date_updated}...{/if_date_updated}',         'Shows only when the last-updated date is set.') ?>
            <?= $tok('owned_template', '{if_tfl}{/if_tfl}',                           '{if_tfl}...{/if_tfl}',                           'Shows only when this listing has a TFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('owned_template', '{if_tafl}{/if_tafl}',                         '{if_tafl}...{/if_tafl}',                         'Shows only when this listing has a TAFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('owned_template', '{if_approved_by}{/if_approved_by}',           '{if_approved_by}...{/if_approved_by}',           'Shows only when the &ldquo;Approved By&rdquo; dropdown is set to a network.') ?>
            <?= $tok('owned_template', '{current_owned_count}',   '{current_owned_count}',   'How many current listings are in this grouped template.') ?>
            <?= $tok('owned_template', '{upcoming_owned_count}',  '{upcoming_owned_count}',  'How many upcoming listings are in this grouped template.') ?>
            <?= $tok('owned_template', '{pending_owned_count}',   '{pending_owned_count}',   'How many pending listings are in this grouped template.') ?>
            <?= $tok('owned_template', '{total_count}',     '{total_count}',     'Total number of owned listings shown.') ?>
            <?= $tok('owned_template', '{if_current_listings}{/if_current_listings}',   '{if_current_listings}...{/if_current_listings}',   'Shows only when there is at least one current listing.') ?>
            <?= $tok('owned_template', '{if_upcoming_listings}{/if_upcoming_listings}', '{if_upcoming_listings}...{/if_upcoming_listings}', 'Shows only when there is at least one upcoming listing.') ?>
            <?= $tok('owned_template', '{if_pending_listings}{/if_pending_listings}',   '{if_pending_listings}...{/if_pending_listings}',   'Shows only when there is at least one pending listing.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Past Listings ───────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="past-owned" <?= $_grp('past-owned') ?>>
        <summary class="chevron-head">Past Listings Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Use {each_past} for a single combined Closed + Adopted Out list (the default). Switch to {each_closed} and {each_adopted_out} for separate sections instead.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('past_owned_template', '{site_name}',                      '{site_name}',                      'The collective/site name.') ?>
            <?= $tok('past_owned_template', '{each_past}{/each_past}',         '{each_past}...{/each_past}',         'Repeats the HTML inside it once for each Closed + Adopted Out listing, combined in one list. Rows still carry their own real status, so {if_status_closed}/{if_status_adopted_out} work inside it.') ?>
            <?= $tok('past_owned_template', '{each_closed}{/each_closed}',     '{each_closed}...{/each_closed}',     'Repeats the HTML inside it once for each Closed listing. Use with {each_adopted_out} for separate sections instead of one combined {each_past} list.') ?>
            <?= $tok('past_owned_template', '{each_adopted_out}{/each_adopted_out}', '{each_adopted_out}...{/each_adopted_out}', 'Repeats the HTML inside it once for each Adopted Out listing.') ?>
            <?= $tok('past_owned_template', '{listing_title}',      '{listing_title}',      'The listing display name.') ?>
            <?= $tok('past_owned_template', '{listing_url}',        '{listing_url}',        'The link to the listing. May be blank for archived listings.') ?>
            <?= $tok('past_owned_template', '{listing_subject}',    '{listing_subject}',    'What the listing is for.') ?>
            <?= $tok('past_owned_template', '{listing_subject_or_title}', '{listing_subject_or_title}', 'The subject, or the title when the listing has no subject.') ?>
            <?= $tok('past_owned_template', '{listing_status}',     '{listing_status}',     'The listing status: closed or adopted_out.') ?>
            <?= $tok('past_owned_template', '{date_opened}',        '{date_opened}',        'The date this listing opened.') ?>
            <?= $tok('past_owned_template', '{date_updated}',       '{date_updated}',       'The date this listing was last updated.') ?>
            <?= $tok('past_owned_template', '{listing_category}',   '{listing_category}',   'The listing category names, comma-separated.') ?>
            <?= $tok('past_owned_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('past_owned_template', '{listing_email}',      '{listing_email}',      'The contact email for this listing.') ?>
            <?= $tok('past_owned_template', '{listing_type}',       '{listing_type}',       'The listing type value.') ?>
            <?= $tok('past_owned_template', '{member_count}',          '{member_count}',          'How many approved members this listing has.') ?>
            <?= $tok('past_owned_template', '{member_pending_count}',  '{member_pending_count}',  'How many members are waiting for approval on this listing.') ?>
            <?= $tok('past_owned_template', '{country_count}',      '{country_count}',      'How many different countries are represented by approved members.') ?>
            <?= $tok('past_owned_template', '{approved_by}',        '{approved_by}',        'Network acronym from the &ldquo;Approved By&rdquo; dropdown only: &ldquo;TFL&rdquo;, &ldquo;TAFL&rdquo;, or empty. Plain text.') ?>
            <?= $tok('past_owned_template', '{network_name}',      '{network_name}',      'Full name of every network this listing has a category assigned under &mdash; not the &ldquo;Approved By&rdquo; dropdown.') ?>
            <?= $tok('past_owned_template', '{tfl_url}',            '{tfl_url}',            'TFL website URL.') ?>
            <?= $tok('past_owned_template', '{tafl_url}',           '{tafl_url}',           'TAFL website URL.') ?>
            <?= $tok('past_owned_template', '{listing_description}', '{listing_description}', 'The listing description, if set on the Edit Listing page.') ?>
            <?= $tok('past_owned_template', '{adopted_to_name}',    '{adopted_to_name}',    'The new owner\'s name, for Adopted Out listings. Empty for Closed listings.') ?>
            <?= $tok('past_owned_template', '{adopted_to_url}',     '{adopted_to_url}',     'The new owner\'s URL, for Adopted Out listings. Empty for Closed listings.') ?>
            <?= $tok('past_owned_template', '{archive_note}',       '{archive_note}',       'The internal archive note, if one was set. Not shown by default in the built-in template since it\'s meant to be an internal note &mdash; add this token yourself if you want it public.') ?>
            <?= $tok('past_owned_template', '{archived_at}',        '{archived_at}',        'The date this listing was archived. Empty when the date is unknown.') ?>
            <?= $tok('past_owned_template', '{if_archived_at}{/if_archived_at}',                   '{if_archived_at}...{/if_archived_at}',                   'Shows only when the listing has an archived date to show.') ?>
            <?= $tok('past_owned_template', '{if_archived_at_unknown}{/if_archived_at_unknown}', '{if_archived_at_unknown}...{/if_archived_at_unknown}', 'Shows only when the listing\'s archived date is marked unknown.') ?>
            <?= $tok('past_owned_template', '{if_listing_image}{/if_listing_image}',       '{if_listing_image}...{/if_listing_image}',       'Shows only when the listing has an image.') ?>
            <?= $tok('past_owned_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the listing has no image.') ?>
            <?= $tok('past_owned_template', '{if_listing_url}{/if_listing_url}',           '{if_listing_url}...{/if_listing_url}',           'Shows only when the listing has a URL.') ?>
            <?= $tok('past_owned_template', '{if_no_listing_url}{/if_no_listing_url}',     '{if_no_listing_url}...{/if_no_listing_url}',     'Shows only when the listing has no URL.') ?>
            <?= $tok('past_owned_template', '{if_countries}{/if_countries}',               '{if_countries}...{/if_countries}',               'Shows only when this listing has at least one country.') ?>
            <?= $tok('past_owned_template', '{if_listing_category}{/if_listing_category}', '{if_listing_category}...{/if_listing_category}', 'Shows only when the listing has a category.') ?>
            <?= $tok('past_owned_template', '{if_date_opened}{/if_date_opened}', '{if_date_opened}...{/if_date_opened}', 'Shows only when the listing has an opened date.') ?>
            <?= $tok('past_owned_template', '{if_description}{/if_description}',          '{if_description}...{/if_description}',          'Shows only when this listing has a description set.') ?>
            <?= $tok('past_owned_template', '{if_pending}{/if_pending}',                   '{if_pending}...{/if_pending}',                   'Shows only when this listing has members waiting for approval.') ?>
            <?= $tok('past_owned_template', '{if_status_closed}{/if_status_closed}',       '{if_status_closed}...{/if_status_closed}',       'Shows only when the listing is Closed &mdash; use for a status badge.') ?>
            <?= $tok('past_owned_template', '{if_status_adopted_out}{/if_status_adopted_out}', '{if_status_adopted_out}...{/if_status_adopted_out}', 'Shows only when the listing is Adopted Out &mdash; use for a status badge, or to show {adopted_to_name}.') ?>
            <?= $tok('past_owned_template', '{if_date_updated}{/if_date_updated}',         '{if_date_updated}...{/if_date_updated}',         'Shows only when the last-updated date is set.') ?>
            <?= $tok('past_owned_template', '{if_tfl}{/if_tfl}',                           '{if_tfl}...{/if_tfl}',                           'Shows only when this listing has a TFL category assigned &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('past_owned_template', '{if_tafl}{/if_tafl}',                         '{if_tafl}...{/if_tafl}',                         'Shows only when this listing has a TAFL category assigned &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('past_owned_template', '{if_approved_by}{/if_approved_by}',           '{if_approved_by}...{/if_approved_by}',           'Shows only when the &ldquo;Approved By&rdquo; dropdown is set to a network.') ?>
            <?= $tok('past_owned_template', '{past_owned_count}',        '{past_owned_count}',        'How many listings (Closed + Adopted Out combined) are in this grouped template.') ?>
            <?= $tok('past_owned_template', '{closed_owned_count}',      '{closed_owned_count}',      'How many Closed listings are in this grouped template.') ?>
            <?= $tok('past_owned_template', '{adopted_out_owned_count}', '{adopted_out_owned_count}', 'How many Adopted Out listings are in this grouped template.') ?>
            <?= $tok('past_owned_template', '{total_count}',            '{total_count}',              'Total number of listings shown.') ?>
            <?= $tok('past_owned_template', '{if_past_listings}{/if_past_listings}',             '{if_past_listings}...{/if_past_listings}',             'Shows only when there is at least one past listing.') ?>
            <?= $tok('past_owned_template', '{if_closed_listings}{/if_closed_listings}',         '{if_closed_listings}...{/if_closed_listings}',         'Shows only when there is at least one Closed listing.') ?>
            <?= $tok('past_owned_template', '{if_adopted_out_listings}{/if_adopted_out_listings}', '{if_adopted_out_listings}...{/if_adopted_out_listings}', 'Shows only when there is at least one Adopted Out listing.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Latest Owned ───────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="latest-owned" <?= $_grp('latest-owned') ?>>
        <summary class="chevron-head">Latest Owned Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Always renders one listing. Wrap your row design in {each_listing}...{/each_listing} — it is required for tokens to be replaced.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('latest_listing_template', '{site_name}',                      '{site_name}',                      'The collective/site name.') ?>
            <?= $tok('latest_listing_template', '{each_listing}{/each_listing}',   '{each_listing}...{/each_listing}',   'Wrap your row design inside this. Required for token replacement.') ?>
            <?= $tok('latest_listing_template', '{listing_title}',      '{listing_title}',      'The listing display name.') ?>
            <?= $tok('latest_listing_template', '{listing_url}',        '{listing_url}',        'The link to the listing.') ?>
            <?= $tok('latest_listing_template', '{listing_subject}',    '{listing_subject}',    'What the listing is for.') ?>
            <?= $tok('latest_listing_template', '{listing_subject_or_title}', '{listing_subject_or_title}', 'The subject, or the title when the listing has no subject.') ?>
            <?= $tok('latest_listing_template', '{listing_status}',     '{listing_status}',     'The listing status: current, upcoming, or pending.') ?>
            <?= $tok('latest_listing_template', '{date_opened}',        '{date_opened}',        'The date this listing opened.') ?>
            <?= $tok('latest_listing_template', '{date_updated}',       '{date_updated}',       'The date this listing was last updated.') ?>
            <?= $tok('latest_listing_template', '{listing_category}',   '{listing_category}',   'The listing category names, comma-separated.') ?>
            <?= $tok('latest_listing_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('latest_listing_template', '{member_count}',          '{member_count}',          'How many approved members this listing has.') ?>
            <?= $tok('latest_listing_template', '{member_pending_count}',  '{member_pending_count}',  'How many members are waiting for approval.') ?>
            <?= $tok('latest_listing_template', '{country_count}',      '{country_count}',      'How many different countries are represented by approved members.') ?>
            <?= $tok('latest_listing_template', '{approved_by}',        '{approved_by}',        'Network acronym from the &ldquo;Approved By&rdquo; dropdown only: &ldquo;TFL&rdquo;, &ldquo;TAFL&rdquo;, or empty. Plain text.') ?>
            <?= $tok('latest_listing_template', '{network_name}',      '{network_name}',      'Full name of every network this listing has a category assigned under (Network &amp; Category on the listing edit page) &mdash; not the &ldquo;Approved By&rdquo; dropdown. Shows both joined with &ldquo;&amp;&rdquo; when categorized under TFL and TAFL.') ?>
            <?= $tok('latest_listing_template', '{tfl_url}',            '{tfl_url}',            'TFL website URL.') ?>
            <?= $tok('latest_listing_template', '{tafl_url}',           '{tafl_url}',           'TAFL website URL.') ?>
            <?= $tok('latest_listing_template', '{listing_description}', '{listing_description}', 'The listing description, if set on the Edit Listing page.') ?>
            <?= $tok('latest_listing_template', '{if_listing_image}{/if_listing_image}',     '{if_listing_image}...{/if_listing_image}',     'Shows only when the listing has an image.') ?>
            <?= $tok('latest_listing_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the listing has no image.') ?>
            <?= $tok('latest_listing_template', '{if_countries}{/if_countries}',             '{if_countries}...{/if_countries}',             'Shows only when this listing has at least one country.') ?>
            <?= $tok('latest_listing_template', '{if_listing_category}{/if_listing_category}', '{if_listing_category}...{/if_listing_category}', 'Shows only when the listing has a category.') ?>
            <?= $tok('latest_listing_template', '{if_date_opened}{/if_date_opened}', '{if_date_opened}...{/if_date_opened}', 'Shows only when the listing has an opened date.') ?>
            <?= $tok('latest_listing_template', '{if_description}{/if_description}',         '{if_description}...{/if_description}',         'Shows only when this listing has a description set.') ?>
            <?= $tok('latest_listing_template', '{if_pending}{/if_pending}',                 '{if_pending}...{/if_pending}',                 'Shows only when this listing has members waiting for approval.') ?>
            <?= $tok('latest_listing_template', '{if_status_current}{/if_status_current}',   '{if_status_current}...{/if_status_current}',   'Shows only when the listing is current.') ?>
            <?= $tok('latest_listing_template', '{if_status_upcoming}{/if_status_upcoming}', '{if_status_upcoming}...{/if_status_upcoming}', 'Shows only when the listing is upcoming.') ?>
            <?= $tok('latest_listing_template', '{if_status_pending}{/if_status_pending}',   '{if_status_pending}...{/if_status_pending}',   'Shows only when the listing is pending.') ?>
            <?= $tok('latest_listing_template', '{if_date_updated}{/if_date_updated}',       '{if_date_updated}...{/if_date_updated}',       'Shows only when the last-updated date is set.') ?>
            <?= $tok('latest_listing_template', '{if_tfl}{/if_tfl}',                         '{if_tfl}...{/if_tfl}',                         'Shows only when this listing has a TFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('latest_listing_template', '{if_tafl}{/if_tafl}',                       '{if_tafl}...{/if_tafl}',                       'Shows only when this listing has a TAFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('latest_listing_template', '{if_approved_by}{/if_approved_by}',         '{if_approved_by}...{/if_approved_by}',         'Shows only when the &ldquo;Approved By&rdquo; dropdown is set to a network.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Random Owned ───────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="random-owned" <?= $_grp('random-owned') ?>>
        <summary class="chevron-head">Random Owned Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Always renders one listing. Wrap your row design in {each_listing}...{/each_listing} — it is required for tokens to be replaced.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('random_listing_template', '{site_name}',                      '{site_name}',                      'The collective/site name.') ?>
            <?= $tok('random_listing_template', '{each_listing}{/each_listing}',   '{each_listing}...{/each_listing}',   'Wrap your row design inside this. Required for token replacement.') ?>
            <?= $tok('random_listing_template', '{listing_title}',      '{listing_title}',      'The listing display name.') ?>
            <?= $tok('random_listing_template', '{listing_url}',        '{listing_url}',        'The link to the listing.') ?>
            <?= $tok('random_listing_template', '{listing_subject}',    '{listing_subject}',    'What the listing is for.') ?>
            <?= $tok('random_listing_template', '{listing_subject_or_title}', '{listing_subject_or_title}', 'The subject, or the title when the listing has no subject.') ?>
            <?= $tok('random_listing_template', '{listing_status}',     '{listing_status}',     'The listing status: current, upcoming, or pending.') ?>
            <?= $tok('random_listing_template', '{date_opened}',        '{date_opened}',        'The date this listing opened.') ?>
            <?= $tok('random_listing_template', '{date_updated}',       '{date_updated}',       'The date this listing was last updated.') ?>
            <?= $tok('random_listing_template', '{listing_category}',   '{listing_category}',   'The listing category names, comma-separated.') ?>
            <?= $tok('random_listing_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('random_listing_template', '{member_count}',          '{member_count}',          'How many approved members this listing has.') ?>
            <?= $tok('random_listing_template', '{member_pending_count}',  '{member_pending_count}',  'How many members are waiting for approval.') ?>
            <?= $tok('random_listing_template', '{country_count}',      '{country_count}',      'How many different countries are represented by approved members.') ?>
            <?= $tok('random_listing_template', '{approved_by}',        '{approved_by}',        'Network acronym from the &ldquo;Approved By&rdquo; dropdown only: &ldquo;TFL&rdquo;, &ldquo;TAFL&rdquo;, or empty. Plain text.') ?>
            <?= $tok('random_listing_template', '{network_name}',      '{network_name}',      'Full name of every network this listing has a category assigned under (Network &amp; Category on the listing edit page) &mdash; not the &ldquo;Approved By&rdquo; dropdown. Shows both joined with &ldquo;&amp;&rdquo; when categorized under TFL and TAFL.') ?>
            <?= $tok('random_listing_template', '{tfl_url}',            '{tfl_url}',            'TFL website URL.') ?>
            <?= $tok('random_listing_template', '{tafl_url}',           '{tafl_url}',           'TAFL website URL.') ?>
            <?= $tok('random_listing_template', '{listing_description}', '{listing_description}', 'The listing description, if set on the Edit Listing page.') ?>
            <?= $tok('random_listing_template', '{if_listing_image}{/if_listing_image}',     '{if_listing_image}...{/if_listing_image}',     'Shows only when the listing has an image.') ?>
            <?= $tok('random_listing_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the listing has no image.') ?>
            <?= $tok('random_listing_template', '{if_countries}{/if_countries}',             '{if_countries}...{/if_countries}',             'Shows only when this listing has at least one country.') ?>
            <?= $tok('random_listing_template', '{if_listing_category}{/if_listing_category}', '{if_listing_category}...{/if_listing_category}', 'Shows only when the listing has a category.') ?>
            <?= $tok('random_listing_template', '{if_date_opened}{/if_date_opened}', '{if_date_opened}...{/if_date_opened}', 'Shows only when the listing has an opened date.') ?>
            <?= $tok('random_listing_template', '{if_description}{/if_description}',         '{if_description}...{/if_description}',         'Shows only when this listing has a description set.') ?>
            <?= $tok('random_listing_template', '{if_pending}{/if_pending}',                 '{if_pending}...{/if_pending}',                 'Shows only when this listing has members waiting for approval.') ?>
            <?= $tok('random_listing_template', '{if_status_current}{/if_status_current}',   '{if_status_current}...{/if_status_current}',   'Shows only when the listing is current.') ?>
            <?= $tok('random_listing_template', '{if_status_upcoming}{/if_status_upcoming}', '{if_status_upcoming}...{/if_status_upcoming}', 'Shows only when the listing is upcoming.') ?>
            <?= $tok('random_listing_template', '{if_status_pending}{/if_status_pending}',   '{if_status_pending}...{/if_status_pending}',   'Shows only when the listing is pending.') ?>
            <?= $tok('random_listing_template', '{if_date_updated}{/if_date_updated}',       '{if_date_updated}...{/if_date_updated}',       'Shows only when the last-updated date is set.') ?>
            <?= $tok('random_listing_template', '{if_tfl}{/if_tfl}',                         '{if_tfl}...{/if_tfl}',                         'Shows only when this listing has a TFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('random_listing_template', '{if_tafl}{/if_tafl}',                       '{if_tafl}...{/if_tafl}',                       'Shows only when this listing has a TAFL category assigned (Network &amp; Category) &mdash; independent of &ldquo;Approved By&rdquo;.') ?>
            <?= $tok('random_listing_template', '{if_approved_by}{/if_approved_by}',         '{if_approved_by}...{/if_approved_by}',         'Shows only when the &ldquo;Approved By&rdquo; dropdown is set to a network.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Collective Update Membership Form ────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="collective-update-form" <?= $_grp('collective-update-form') ?>>
        <summary class="chevron-head">Collective Update Membership Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the email-request step only. The update form (Step 2) is rendered automatically.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_update_form_template', '{site_name}',         '{site_name}',         'The collective/site name.') ?>
            <?= $tok('collective_update_form_template', '{field_email}',       '{field_email}',       'Email address field with label and input.') ?>
            <?= $tok('collective_update_form_template', '{field_email_input}', '{field_email_input}', 'Just the email input element, without the label wrapper.') ?>
            <?= $tok('collective_update_form_template', '{submit_button}',     '{submit_button}',     'The submit button.') ?>
            <?= $tok('collective_update_form_template', '{clear_button}',      '{clear_button}',      'A clear/reset button.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Joined Listings ────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="joined" <?= $_grp('joined') ?>>
        <summary class="chevron-head">Joined Listings Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Use {each_joined}...{/each_joined} for a flat list. Use {each_current_joined}...{/each_current_joined} when you want the list to follow category order.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('joined_template', '{site_name}',                                  '{site_name}',                                  'The collective/site name.') ?>
            <?= $tok('joined_template', '{each_joined}{/each_joined}',                 '{each_joined}...{/each_joined}',                 'Repeats the HTML inside it once for each joined listing. Use this for a simple list.') ?>
            <?= $tok('joined_template', '{each_current_joined}{/each_current_joined}', '{each_current_joined}...{/each_current_joined}', 'Repeats the HTML inside it once for each joined listing, in category order.') ?>
            <?= $tok('joined_template', '{listing_subject}',    '{listing_subject}',    'What this listing is about (e.g. Archeology, Marilyn Monroe).') ?>
            <?= $tok('joined_template', '{listing_url}',        '{listing_url}',        'The link to the joined listing.') ?>
            <?= $tok('joined_template', '{listing_category}',   '{listing_category}',   'The category saved for this joined listing.') ?>
            <?= $tok('joined_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('joined_template', '{listing_status}',     '{listing_status}',     'The joined listing status.') ?>
            <?= $tok('joined_template', '{date_joined}',        '{date_joined}',        'The date you added this joined listing.') ?>
            <?= $tok('joined_template', '{if_listing_image}{/if_listing_image}',         '{if_listing_image}...{/if_listing_image}',         'Shows only when the joined listing has an image.') ?>
            <?= $tok('joined_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the joined listing has no image.') ?>
            <?= $tok('joined_template', '{current_count}',  '{current_count}',  'How many joined listings are being shown.') ?>
            <?= $tok('joined_template', '{total_count}',    '{total_count}',    'The total number of joined listings in this view.') ?>
            <?= $tok('joined_template', '{if_current_listings}{/if_current_listings}', '{if_current_listings}...{/if_current_listings}', 'Shows only when there is at least one joined listing.') ?>
            <?= $tok('joined_template', '{if_no_current_listings}{/if_no_current_listings}', '{if_no_current_listings}...{/if_no_current_listings}', 'Shows only when there are no joined listings to show. Works with {each_current_joined}.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Latest Joined Listing ──────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="latest-joined" <?= $_grp('latest-joined') ?>>
        <summary class="chevron-head">Latest Joined Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Always renders one joined listing. Wrap your row design in {each_joined}...{/each_joined} — it is required for tokens to be replaced.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('latest_joined_listing_template', '{site_name}',                  '{site_name}',                  'The collective/site name.') ?>
            <?= $tok('latest_joined_listing_template', '{each_joined}{/each_joined}', '{each_joined}...{/each_joined}', 'Wrap your row design inside this. Required for token replacement.') ?>
            <?= $tok('latest_joined_listing_template', '{listing_subject}',    '{listing_subject}',    'What this listing is about (e.g. Archeology, Marilyn Monroe).') ?>
            <?= $tok('latest_joined_listing_template', '{listing_url}',        '{listing_url}',        'The link to the joined listing.') ?>
            <?= $tok('latest_joined_listing_template', '{listing_category}',   '{listing_category}',   'The category saved for this joined listing.') ?>
            <?= $tok('latest_joined_listing_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('latest_joined_listing_template', '{listing_status}',     '{listing_status}',     'The joined listing status.') ?>
            <?= $tok('latest_joined_listing_template', '{date_joined}',        '{date_joined}',        'The date you joined this listing.') ?>
            <?= $tok('latest_joined_listing_template', '{if_listing_image}{/if_listing_image}',         '{if_listing_image}...{/if_listing_image}',         'Shows only when the joined listing has an image.') ?>
            <?= $tok('latest_joined_listing_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the joined listing has no image.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Random Joined Listing ──────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="random-joined" <?= $_grp('random-joined') ?>>
        <summary class="chevron-head">Random Joined Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Always renders one joined listing. Wrap your row design in {each_joined}...{/each_joined} — it is required for tokens to be replaced.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('random_joined_listing_template', '{site_name}',                  '{site_name}',                  'The collective/site name.') ?>
            <?= $tok('random_joined_listing_template', '{each_joined}{/each_joined}', '{each_joined}...{/each_joined}', 'Wrap your row design inside this. Required for token replacement.') ?>
            <?= $tok('random_joined_listing_template', '{listing_subject}',    '{listing_subject}',    'What this listing is about (e.g. Archeology, Marilyn Monroe).') ?>
            <?= $tok('random_joined_listing_template', '{listing_url}',        '{listing_url}',        'The link to the joined listing.') ?>
            <?= $tok('random_joined_listing_template', '{listing_category}',   '{listing_category}',   'The category saved for this joined listing.') ?>
            <?= $tok('random_joined_listing_template', '{listing_image_url}',  '{listing_image_url}',  'The image URL. Empty when there is no image.') ?>
            <?= $tok('random_joined_listing_template', '{listing_status}',     '{listing_status}',     'The joined listing status.') ?>
            <?= $tok('random_joined_listing_template', '{date_joined}',        '{date_joined}',        'The date you added this joined listing.') ?>
            <?= $tok('random_joined_listing_template', '{if_listing_image}{/if_listing_image}',         '{if_listing_image}...{/if_listing_image}',         'Shows only when the joined listing has an image.') ?>
            <?= $tok('random_joined_listing_template', '{if_no_listing_image}{/if_no_listing_image}', '{if_no_listing_image}...{/if_no_listing_image}', 'Shows only when the joined listing has no image.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Collective Statistics ─────────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="stats" <?= $_grp('stats') ?>>
        <summary class="chevron-head">Statistics Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Summary numbers for the whole collective. These are template tokens, not PHP variables for sample pages.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_stats_template', '{site_name}',         '{site_name}',         'The collective/site name.') ?>
            <?= $tok('collective_stats_template', '{site_url}',          '{site_url}',          'Your website&rsquo;s public address (Website Public URL in Settings).') ?>
            <?= $tok('collective_stats_template', '{owner_name}',        '{owner_name}',        'Your display name (Display Name in Settings).') ?>
            <?= $tok('collective_stats_template', '{if_site_name}{/if_site_name}', '{if_site_name}...{/if_site_name}', 'Shows only when a Website Name is saved in Settings.') ?>
            <?= $tok('collective_stats_template', '{owned_active}',      '{owned_active}',      'How many owned listings are currently open.') ?>
            <?= $tok('collective_stats_template', '{owned_upcoming}',    '{owned_upcoming}',    'How many owned listings are marked upcoming.') ?>
            <?= $tok('collective_stats_template', '{owned_pending}',     '{owned_pending}',     'How many owned listings are marked pending.') ?>
            <?= $tok('collective_stats_template', '{owned_tfl_count}',   '{owned_tfl_count}',   'How many active owned listings are approved by TFL.') ?>
            <?= $tok('collective_stats_template', '{owned_tafl_count}',  '{owned_tafl_count}',  'How many active owned listings are approved by TAFL.') ?>
            <?= $tok('collective_stats_template', '{joined_active}',     '{joined_active}',     'How many joined listings are active.') ?>
            <?= $tok('collective_stats_template', '{joined_pending}',    '{joined_pending}',    'How many joined listings are awaiting approval.') ?>
            <?= $tok('collective_stats_template', '{joined_tfl_count}',  '{joined_tfl_count}',  'How many active joined listings are in TFL categories.') ?>
            <?= $tok('collective_stats_template', '{joined_tafl_count}', '{joined_tafl_count}', 'How many active joined listings are in TAFL categories.') ?>
            <?= $tok('collective_stats_template', '{members_total}',     '{members_total}',     'Total members across your owned listings, approved and pending.') ?>
            <?= $tok('collective_stats_template', '{members_approved}',  '{members_approved}',  'Approved members across your owned listings.') ?>
            <?= $tok('collective_stats_template', '{members_pending}',   '{members_pending}',   'Members waiting for approval across your owned listings.') ?>
            <?= $tok('collective_stats_template', '{affiliates}',           '{affiliates}',           'Number of active site-wide affiliates (same as {affiliates_sitewide}).') ?>
            <?= $tok('collective_stats_template', '{affiliates_sitewide}',  '{affiliates_sitewide}',  'Number of active site-wide affiliates (fanlisting_id is empty).') ?>
            <?= $tok('collective_stats_template', '{affiliates_total}',     '{affiliates_total}',     'Number of all active affiliates, including those attached to specific listings.') ?>
            <?= $tok('collective_stats_template', '{if_affiliates_sitewide}{/if_affiliates_sitewide}', '{if_affiliates_sitewide}...{/if_affiliates_sitewide}', 'Shows only when there is at least one active site-wide affiliate.') ?>
            <?= $tok('collective_stats_template', '{if_affiliates_total}{/if_affiliates_total}',       '{if_affiliates_total}...{/if_affiliates_total}',       'Shows only when there is at least one active affiliate of any kind.') ?>
            <?= $tok('collective_stats_template', '{wishlist_granted}',     '{wishlist_granted}',     'How many wishes on your wishlist are marked granted (hidden ones aren\'t counted). 0 while the Wishlist add-on is off.') ?>
            <?= $tok('collective_stats_template', '{if_wishlist_granted}{/if_wishlist_granted}', '{if_wishlist_granted}...{/if_wishlist_granted}', 'Shows only when at least one wish is granted.') ?>
            <?= $tok('collective_stats_template', '{owned_newest_title}',   '{owned_newest_title}',   'The title of your newest owned listing.') ?>
            <?= $tok('collective_stats_template', '{owned_newest_subject}', '{owned_newest_subject}', 'What your newest owned listing is about.') ?>
            <?= $tok('collective_stats_template', '{owned_newest_url}',     '{owned_newest_url}',     'The link to your newest owned listing.') ?>
            <?= $tok('collective_stats_template', '{owned_random_title}',   '{owned_random_title}',   'The title of a randomly chosen owned listing.') ?>
            <?= $tok('collective_stats_template', '{owned_random_subject}', '{owned_random_subject}', 'What a randomly chosen owned listing is about.') ?>
            <?= $tok('collective_stats_template', '{owned_random_url}',     '{owned_random_url}',     'The link to a randomly chosen owned listing.') ?>
            <?= $tok('collective_stats_template', '{countries_count}',   '{countries_count}',   'How many different countries are represented across your owned listings.') ?>
            <?= $tok('collective_stats_template', '{collective_last_updated}', '{collective_last_updated}', 'The date your newest owned listing was opened — the last time the collective grew.') ?>
            <?= $tok('collective_stats_template', '{tfl_url}',           '{tfl_url}',           'TFL website URL: <code>https://thefanlistings.org/</code>') ?>
            <?= $tok('collective_stats_template', '{tafl_url}',          '{tafl_url}',          'TAFL website URL: <code>https://www.animefanlistings.com/</code>') ?>
            <?= $tok('collective_stats_template', '{if_countries}{/if_countries}', '{if_countries}...{/if_countries}', 'Shows only when the collective country count is greater than zero.') ?>
            <?= $tok('collective_stats_template', '{if_pending}{/if_pending}', '{if_pending}...{/if_pending}', 'Shows only when at least one member across your owned listings is waiting for approval.') ?>
            <?= $tok('collective_stats_template', '{if_owned_upcoming}{/if_owned_upcoming}', '{if_owned_upcoming}...{/if_owned_upcoming}', 'Shows only when at least one owned listing is marked upcoming.') ?>
            <?= $tok('collective_stats_template', '{if_owned_pending}{/if_owned_pending}', '{if_owned_pending}...{/if_owned_pending}', 'Shows only when at least one owned listing is marked pending.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Codes ───────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="codes" <?= $_grp('codes') ?>>
        <summary class="chevron-head">Codes  Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Use {each_size_group}...{/each_size_group} (with an inner {each_code}...{/each_code}) to group codes by dimensions, or a single {each_code}...{/each_code} loop for a flat gallery. Renders codes with no listing assigned.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_codes_template', '{site_name}',                          '{site_name}',                          'The collective/site name.') ?>
            <?= $tok('collective_codes_template', '{site_name}', '{site_name}', 'Your website&rsquo;s name (Website Name in Settings). <code>{listing_title}</code> and <code>{listing_subject_or_title}</code> show the same here, and <code>{listing_url}</code> is empty, since this page isn&rsquo;t one listing&rsquo;s.') ?>
            <?= $tok('collective_codes_template', '{each_size_group}{/each_size_group}', '{each_size_group}...{/each_size_group}', 'Repeats the HTML inside it once per group of same-sized codes. Wrap an {each_code}...{/each_code} loop inside it.') ?>
            <?= $tok('collective_codes_template', '{group_size}',       '{group_size}',       'The group label, e.g. "88×31px" or "Other". Use inside {each_size_group}.') ?>
            <?= $tok('collective_codes_template', '{group_code_count}', '{group_code_count}', 'How many codes are in this size group. Use inside {each_size_group}.') ?>
            <?= $tok('collective_codes_template', '{each_code}{/each_code}', '{each_code}...{/each_code}', 'Repeats the HTML inside it once for each approved collective code shown.') ?>
            <?= $tok('collective_codes_template', '{code_url}',        '{code_url}',        'The full image URL for the code.') ?>
            <?= $tok('collective_codes_template', '{code_width}',      '{code_width}',      'The code\'s width in pixels. Empty when dimensions are unknown.') ?>
            <?= $tok('collective_codes_template', '{code_height}',     '{code_height}',     'The code\'s height in pixels. Empty when dimensions are unknown.') ?>
            <?= $tok('collective_codes_template', '{code_size}',       '{code_size}',       'The code\'s dimensions as &ldquo;WxH&rdquo;, e.g. &ldquo;88×31&rdquo;. Empty when unknown.') ?>
            <?= $tok('collective_codes_template', '{code_name}',       '{code_name}',       'The code\'s saved name/title. Empty when not set.') ?>
            <?= $tok('collective_codes_template', '{code_donor_name}', '{code_donor_name}', 'The donor\'s name. Empty when the code was not donated.') ?>
            <?= $tok('collective_codes_template', '{code_donor_url}',  '{code_donor_url}',  'The donor\'s website, when it starts with http:// or https://. Empty otherwise.') ?>
            <?= $tok('collective_codes_template', '{if_size}{/if_size}',           '{if_size}...{/if_size}',           'Shows only when width and height are known.') ?>
            <?= $tok('collective_codes_template', '{if_size_changed}{/if_size_changed}', '{if_size_changed}...{/if_size_changed}', 'Flat mode only. Shows when the code size differs from the previous code &mdash; useful for size headings.') ?>
            <?= $tok('collective_codes_template', '{if_donor}{/if_donor}',         '{if_donor}...{/if_donor}',         'Shows only when the code was donated by a named donor.') ?>
            <?= $tok('collective_codes_template', '{if_no_donor}{/if_no_donor}',   '{if_no_donor}...{/if_no_donor}',   'Shows only when the code has no donor.') ?>
            <?= $tok('collective_codes_template', '{if_donor_url}{/if_donor_url}', '{if_donor_url}...{/if_donor_url}', 'Shows only when the donor has a website starting with http:// or https://.') ?>
            <?= $tok('collective_codes_template', '{if_no_donor_url}{/if_no_donor_url}', '{if_no_donor_url}...{/if_no_donor_url}', 'Shows only when the donor has no website starting with http:// or https://.') ?>
            <?= $tok('collective_codes_template', '{if_code_name}{/if_code_name}',   '{if_code_name}...{/if_code_name}',   'Shows only when the code has a saved name.') ?>
            <?= $tok('collective_codes_template', '{codes_submit_toggle}', '{codes_submit_toggle}', 'Clickable trigger (link or button) that shows/hides the code donation form. Empty when collective code donations are disabled.') ?>
            <?= $tok('collective_codes_template', '{codes_submit_form}', '{codes_submit_form}', 'The code donation form itself. Place anywhere - it starts hidden and is revealed by clicking {codes_submit_toggle}.') ?>
            <?= $tok('collective_codes_template', '{if_codes}{/if_codes}',       '{if_codes}...{/if_codes}',       'Shows when there is at least one approved collective code. Place outside the loop.') ?>
            <?= $tok('collective_codes_template', '{if_no_codes}{/if_no_codes}', '{if_no_codes}...{/if_no_codes}', 'Shows when there are no approved collective codes (empty state). Place outside the loop.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Code Donation Form ────────── -->
      <details class="card chevron" data-token-card data-tpl-group="codes-form" <?= $_grp('codes-form') ?>>
        <summary class="chevron-head">Code Donation Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the layout of the collective code donation form. Leave the template blank to use the built-in form. Field tokens output the full label + input block; <code>_input</code> variants output just the raw input element.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_codes_submit_form_template', '{site_name}',                    '{site_name}',                    'The collective/site name.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_code_image}',             '{field_code_image}',             'Full label + input block for the code image upload field.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_code_image_input}',       '{field_code_image_input}',       'Just the file input element.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_submitter_name}',         '{field_submitter_name}',         'The Name field, with label and wrapper.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_submitter_name_input}',   '{field_submitter_name_input}',   'Just the Name input, no label or wrapper.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_submitter_email}',        '{field_submitter_email}',        'The Email field, with label and wrapper.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_submitter_email_input}',  '{field_submitter_email_input}',  'Just the Email input, no label or wrapper.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_submitter_url}',          '{field_submitter_url}',          'The Website field, with label and wrapper.') ?>
            <?= $tok('collective_codes_submit_form_template', '{field_submitter_url_input}',    '{field_submitter_url_input}',    'Just the Website input, no label or wrapper.') ?>
            <?= $tok('collective_codes_submit_form_template', '{captcha_block}',                '{captcha_block}',                'Full label + input block for the captcha field.') ?>
            <?= $tok('collective_codes_submit_form_template', '{captcha_block_input}',          '{captcha_block_input}',          'Just the captcha text input element.') ?>
            <?= $tok('collective_codes_submit_form_template', '{captcha_question}',             '{captcha_question}',             'The captcha question text on its own, e.g. for use inside a custom label.') ?>
            <?= $tok('collective_codes_submit_form_template', '{submit_button}',                '{submit_button}',                'The &ldquo;Submit Code&rdquo; submit button.') ?>
            <?= $tok('collective_codes_submit_form_template', '{clear_button}',                 '{clear_button}',                 'A reset button that clears the form.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Affiliates Section ─────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="affiliates" <?= $_grp('affiliates') ?>>
        <summary class="chevron-head">Affiliates Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Use {each_affiliate}...{/each_affiliate} to design each row yourself.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_affiliates_section_template', '{site_name}',                          '{site_name}',                          'The collective/site name.') ?>
            <?= $tok('collective_affiliates_section_template', '{each_affiliate}{/each_affiliate}', '{each_affiliate}...{/each_affiliate}', 'Repeats the HTML inside it once for each affiliate.') ?>
            <?= $tok('collective_affiliates_section_template', '{aff_name}',      '{aff_name}',      'The affiliate site name. Use inside {each_affiliate}.') ?>
            <?= $tok('collective_affiliates_section_template', '{aff_url}',       '{aff_url}',       'The affiliate site link. Use inside {each_affiliate}.') ?>
            <?= $tok('collective_affiliates_section_template', '{aff_image_url}', '{aff_image_url}', 'The affiliate image URL. Empty when there is no image. Use inside {each_affiliate}.') ?>
            <?= $tok('collective_affiliates_section_template', '{aff_image}', '{aff_image}', 'The affiliate&rsquo;s whole picture (an &lt;img&gt; with its name as the alt text), or nothing when there is no image. Use inside {each_affiliate}.') ?>
            <?= $tok('collective_affiliates_section_template', '{affiliates_count}', '{affiliates_count}', 'How many active affiliates there are.') ?>
            <?= $tok('collective_affiliates_section_template', '{affiliate_apply_url}', '{affiliate_apply_url}', 'The link to the collective affiliate application form.') ?>
            <?= $tok('collective_affiliates_section_template', '{affiliate_apply_toggle}',              '{affiliate_apply_toggle}',                'Clickable trigger (link or button) that shows/hides the affiliate application form. Empty when collective applications are disabled.') ?>
            <?= $tok('collective_affiliates_section_template', '{affiliate_apply_form}', '{affiliate_apply_form}', 'The affiliate application form itself. Place anywhere - it starts hidden and is revealed by clicking {affiliate_apply_toggle}.') ?>
            <?= $tok('collective_affiliates_section_template', '{if_affiliates}{/if_affiliates}',       '{if_affiliates}...{/if_affiliates}',       'Shows only when there is at least one affiliate.') ?>
            <?= $tok('collective_affiliates_section_template', '{if_no_affiliates}{/if_no_affiliates}', '{if_no_affiliates}...{/if_no_affiliates}', 'Shows only when there are no affiliates.') ?>
            <?= $tok('collective_affiliates_section_template', '{if_aff_image}{/if_aff_image}',       '{if_aff_image}...{/if_aff_image}',       'Inside {each_affiliate}, shows only when the affiliate has an image.') ?>
            <?= $tok('collective_affiliates_section_template', '{if_no_aff_image}{/if_no_aff_image}', '{if_no_aff_image}...{/if_no_aff_image}', 'Inside {each_affiliate}, shows only when the affiliate has no image.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Affiliate Application ──── -->
      <details class="card chevron" data-token-card data-tpl-group="affiliate-form" <?= $_grp('affiliate-form') ?>>
        <summary class="chevron-head">Affiliate Application Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the layout of the collective affiliate application form. Leave the template blank to use the built-in form. Field tokens output the full label + input block; <code>_input</code> variants output just the raw input element.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_affiliate_apply_form_template', '{site_name}',      '{site_name}',      'The collective/site name.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{listing_title}', '{listing_title}', 'The collective/site name (alias for {site_name}).') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{listing_url}',   '{listing_url}',   'The collective/site URL.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_name}',          '{field_name}',          'Full label + input block for the affiliate site name field.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_name_input}',    '{field_name_input}',    'Just the site name text input element.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_url}',           '{field_url}',           'Full label + input block for the site URL field.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_url_input}',     '{field_url_input}',     'Just the site URL input element.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_email}',         '{field_email}',         'Full label + input block for the email field.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_email_input}',   '{field_email_input}',   'Just the email input element.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_image}',         '{field_image}',         'Full label + input block for the site button/image upload field.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_image_input}',   '{field_image_input}',   'Just the file input element.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_message}',       '{field_message}',       'Full label + input block for the message textarea.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{field_message_input}', '{field_message_input}', 'Just the message textarea element.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{captcha_block}',       '{captcha_block}',       'Full label + input block for the captcha field.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{captcha_block_input}', '{captcha_block_input}', 'Just the captcha text input element.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{captcha_question}',    '{captcha_question}',    'The captcha question text on its own.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{submit_button}',       '{submit_button}',       'The submit button.') ?>
            <?= $tok('collective_affiliate_apply_form_template', '{clear_button}',        '{clear_button}',        'A reset button that clears the form.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Collective Contact Form ───────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="contact" <?= $_grp('contact') ?>>
        <summary class="chevron-head">Contact Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the layout of the collective contact form. Field tokens output the full label + input block; <code>_input</code> variants output just the raw input.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_contact_form_template', '{site_name}',           '{site_name}',           'The collective/site name.') ?>
            <?= $tok('collective_contact_form_template', '{field_name}',          '{field_name}',          'The Name field, with label and wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_name_input}',    '{field_name_input}',    'Just the Name input, no label or wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_email}',           '{field_email}',           'The Email field, with label and wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_email_input}',     '{field_email_input}',     'Just the Email input, no label or wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_url}',             '{field_url}',             'The Website URL field (optional), with label and wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_url_input}',       '{field_url_input}',       'Just the Website URL input, no label or wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_subject}',         '{field_subject}',         'The Subject dropdown, with label and wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_subject_input}',   '{field_subject_input}',   'Just the Subject select element, no label or wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_message}',         '{field_message}',         'The Message textarea, with label and wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{field_message_input}', '{field_message_input}', 'Just the Message textarea, no label or wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{captcha_block}',       '{captcha_block}',       'The captcha field, with label and wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{captcha_block_input}', '{captcha_block_input}', 'Just the captcha answer input, no label or wrapper.') ?>
            <?= $tok('collective_contact_form_template', '{captcha_question}',    '{captcha_question}',    'The captcha question text on its own.') ?>
            <?= $tok('collective_contact_form_template', '{submit_button}',       '{submit_button}',       'The &ldquo;Send Message&rdquo; submit button.') ?>
            <?= $tok('collective_contact_form_template', '{clear_button}',        '{clear_button}',        'A reset button that clears the form.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Success Message ─────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="success" <?= $_grp('success') ?>>
        <summary class="chevron-head">Success Message Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Each condition holds the part shown at that moment. Value tokens are filled only at the moments named.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_success_template', '{if_contact_sent}{/if_contact_sent}',                 '{if_contact_sent}...{/if_contact_sent}',                 'Shows after someone sends a message with the collective contact form.') ?>
            <?= $tok('collective_success_template', '{if_affiliate_apply_sent}{/if_affiliate_apply_sent}', '{if_affiliate_apply_sent}...{/if_affiliate_apply_sent}', 'Shows after someone applies to be a collective affiliate.') ?>
            <?= $tok('collective_success_template', '{if_code_submitted}{/if_code_submitted}',             '{if_code_submitted}...{/if_code_submitted}',             'Shows after someone donates a code with the collective form.') ?>
            <?= $tok('collective_success_template', '{if_adopt_submitted}{/if_adopt_submitted}',           '{if_adopt_submitted}...{/if_adopt_submitted}',           'Shows after someone applies to adopt with the collective form. Only with the Adoption add-on.') ?>
            <?= $tok('collective_success_template', '{if_kim_signed_up}{/if_kim_signed_up}',               '{if_kim_signed_up}...{/if_kim_signed_up}',               'Shows after someone signs up to the KIM List. Only with the KIM add-on.') ?>
            <?= $tok('collective_success_template', '{if_kim_updated}{/if_kim_updated}',                   '{if_kim_updated}...{/if_kim_updated}',                   'Shows after a signed-in fan saves changes to their KIM entries. Only with the KIM add-on.') ?>
            <?= $tok('collective_success_template', '{if_kim_email_changed}{/if_kim_email_changed}',       '{if_kim_email_changed}...{/if_kim_email_changed}',       'Shows after a KIM save that changed the email address; the fan signs in again with it. Only with the KIM add-on.') ?>
            <?= $tok('collective_success_template', '{if_kim_removed}{/if_kim_removed}',                   '{if_kim_removed}...{/if_kim_removed}',                   'Shows after a fan removes every one of their KIM entries. Only with the KIM add-on.') ?>
            <?= $tok('collective_success_template', '{if_kim_reset_sent}{/if_kim_reset_sent}',             '{if_kim_reset_sent}...{/if_kim_reset_sent}',             'Shows after someone asks for a new KIM password link. It shows whether or not the address was found, so it never says which. Only with the KIM add-on.') ?>
            <?= $tok('collective_success_template', '{if_kim_reset_done}{/if_kim_reset_done}',             '{if_kim_reset_done}...{/if_kim_reset_done}',             'Shows after a fan sets a new KIM password with the emailed link. Only with the KIM add-on.') ?>
            <?= $tok('collective_success_template', '{if_collective_update_sent}{/if_collective_update_sent}',       '{if_collective_update_sent}...{/if_collective_update_sent}',       'Shows after someone asks the Collective Update Membership Form for a link. It shows whether or not the address was found, so it never says which.') ?>
            <?= $tok('collective_success_template', '{if_collective_updated}{/if_collective_updated}',               '{if_collective_updated}...{/if_collective_updated}',               'Shows after someone updates their memberships with that link. Put {changes_html} where the lists of what happened go.') ?>
            <?= $tok('collective_success_template', '{if_collective_update_removed}{/if_collective_update_removed}', '{if_collective_update_removed}...{/if_collective_update_removed}', 'Shows after someone removes memberships with that link. Put {changes_html} where the list of what happened goes.') ?>
            <?= $tok('collective_success_template', '{changes_html}', '{changes_html}', 'Luster\'s lists of what the Collective Update Membership Form did: updated, held for review, already matching, address taken, and so on. Always shown: if you leave it out, they go after your words.') ?>
            <?= $tok('collective_success_template', '{if_no_changes}{/if_no_changes}', '{if_no_changes}...{/if_no_changes}', 'Shows when an update changed nothing because every detail already matched.') ?>
            <?= $tok('collective_success_template', '{sender_name}',  '{sender_name}',  'The name typed in the contact form ("there" if it was left blank). Only after a contact message.') ?>
            <?= $tok('collective_success_template', '{sender_email}', '{sender_email}', 'The email typed in the contact form. Only after a contact message.') ?>
            <?= $tok('collective_success_template', '{aff_name}',     '{aff_name}',     'The applicant\'s name or site name. Only after an affiliate application.') ?>
            <?= $tok('collective_success_template', '{aff_url}',      '{aff_url}',      'The applicant\'s site address. Only after an affiliate application.') ?>
            <?= $tok('collective_success_template', '{aff_email}',    '{aff_email}',    'The applicant\'s email, if they gave one. Only after an affiliate application.') ?>
            <?= $tok('collective_success_template', '{if_aff_email}{/if_aff_email}', '{if_aff_email}...{/if_aff_email}', 'Shows only when the applicant gave an email ({if_no_aff_email} for when they didn\'t).') ?>
            <?= $tok('collective_success_template', '{listing_title}', '{listing_title}', 'The listing chosen on the adoption form. Only after an adoption application.') ?>
            <?= $tok('collective_success_template', '{listing_url}',   '{listing_url}',   'The link to the listing chosen on the adoption form. Only after an adoption application.') ?>
            <?= $tok('collective_success_template', '{fan_name}',      '{fan_name}',      'The name typed on the KIM join form. Only after a KIM sign-up.') ?>
            <?= $tok('collective_success_template', '{action}',        '{action}',        'Which moment it is: contact-sent, affiliate-apply-sent, code-submitted, adopt-submitted, kim-signed-up, kim-updated, kim-email-changed, kim-removed, kim-reset-sent, kim-reset-done, collective-update-sent, collective-updated or collective-update-removed.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── KIM List ─────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="kim-overview" <?= $_grp('kim-overview') ?>>
        <summary class="chevron-head">KIM List Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Shown on the public KIM list overview. Wrap each listing row in {each_kim_listing}...{/each_kim_listing}.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_kim_list_overview_template', '{site_name}',                              '{site_name}',                              'The collective/site name.') ?>
            <?= $tok('collective_kim_list_overview_template', '{kim_nav}', '{kim_nav}', 'The KIM menu: View List | Join KIM | Update Details | Forgot Password, with this page in bold.') ?>
            <?= $tok('collective_kim_list_overview_template', '{kim_list_url}', '{kim_list_url}', 'Address of the KIM list page (View List).') ?>
            <?= $tok('collective_kim_list_overview_template', '{kim_join_url}', '{kim_join_url}', 'Address of the KIM join page (Join KIM).') ?>
            <?= $tok('collective_kim_list_overview_template', '{kim_update_url}', '{kim_update_url}', 'Address of the KIM Update Details page.') ?>
            <?= $tok('collective_kim_list_overview_template', '{kim_reset_url}', '{kim_reset_url}', 'Address of the KIM Forgot Password page.') ?>
            <?= $tok('collective_kim_list_overview_template', '{if_kim_list_url}{/if_kim_list_url}', '{if_kim_list_url}...{/if_kim_list_url}', 'Shows only when the KIM list page (View List) has an address.') ?>
            <?= $tok('collective_kim_list_overview_template', '{if_kim_join_url}{/if_kim_join_url}', '{if_kim_join_url}...{/if_kim_join_url}', 'Shows only when the KIM join page (Join KIM) has an address.') ?>
            <?= $tok('collective_kim_list_overview_template', '{if_kim_update_url}{/if_kim_update_url}', '{if_kim_update_url}...{/if_kim_update_url}', 'Shows only when the KIM Update Details page has an address.') ?>
            <?= $tok('collective_kim_list_overview_template', '{if_kim_reset_url}{/if_kim_reset_url}', '{if_kim_reset_url}...{/if_kim_reset_url}', 'Shows only when the KIM Forgot Password page has an address.') ?>
            <?= $tok('collective_kim_list_overview_template', '{each_kim_listing}{/each_kim_listing}', '{each_kim_listing}...{/each_kim_listing}', 'Repeats the HTML inside it once for each listing that has KIM sign-ups.') ?>
            <?= $tok('collective_kim_list_overview_template', '{listing_title}',     '{listing_title}',     'Listing display name. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_overview_template', '{listing_subject}',   '{listing_subject}',   'What the listing is about. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_overview_template', '{listing_url}',       '{listing_url}',       'Link to the listing. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_overview_template', '{listing_kim_url}',   '{listing_kim_url}',   'Link to the KIM member list for this listing. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_overview_template', '{listing_kim_count}', '{listing_kim_count}', 'How many approved KIM members this listing has. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_overview_template', '{if_has_listings}{/if_has_listings}', '{if_has_listings}...{/if_has_listings}', 'Shows only when there is at least one listing with KIM sign-ups.') ?>
            <?= $tok('collective_kim_list_overview_template', '{if_no_listings}{/if_no_listings}',   '{if_no_listings}...{/if_no_listings}',   'Shows only when no listings have KIM sign-ups yet.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── KIM Subject ───────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="kim-subject" <?= $_grp('kim-subject') ?>>
        <summary class="chevron-head">KIM Subject View Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Shown when a visitor views KIM members for a single listing. Wrap each member in {each_kim_member}...{/each_kim_member}.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_kim_list_subject_template', '{site_name}',                    '{site_name}',                    'The collective/site name.') ?>
            <?= $tok('collective_kim_list_subject_template', '{kim_nav}', '{kim_nav}', 'The KIM menu: View List | Join KIM | Update Details | Forgot Password. View List is in bold and goes back to the whole list.') ?>
            <?= $tok('collective_kim_list_subject_template', '{kim_list_url}', '{kim_list_url}', 'Address of the whole KIM list (View List), the way back from this listing\'s sign-ups.') ?>
            <?= $tok('collective_kim_list_subject_template', '{kim_join_url}', '{kim_join_url}', 'Address of the KIM join page (Join KIM).') ?>
            <?= $tok('collective_kim_list_subject_template', '{kim_update_url}', '{kim_update_url}', 'Address of the KIM Update Details page.') ?>
            <?= $tok('collective_kim_list_subject_template', '{kim_reset_url}', '{kim_reset_url}', 'Address of the KIM Forgot Password page.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_kim_list_url}{/if_kim_list_url}', '{if_kim_list_url}...{/if_kim_list_url}', 'Shows only when the KIM list page (View List) has an address.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_kim_join_url}{/if_kim_join_url}', '{if_kim_join_url}...{/if_kim_join_url}', 'Shows only when the KIM join page (Join KIM) has an address.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_kim_update_url}{/if_kim_update_url}', '{if_kim_update_url}...{/if_kim_update_url}', 'Shows only when the KIM Update Details page has an address.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_kim_reset_url}{/if_kim_reset_url}', '{if_kim_reset_url}...{/if_kim_reset_url}', 'Shows only when the KIM Forgot Password page has an address.') ?>
            <?= $tok('collective_kim_list_subject_template', '{listing_title}',                '{listing_title}',                'Listing display name.') ?>
            <?= $tok('collective_kim_list_subject_template', '{listing_subject}',              '{listing_subject}',              'The listing subject (what it is about).') ?>
            <?= $tok('collective_kim_list_subject_template', '{listing_subject_or_title}',     '{listing_subject_or_title}',     'The subject, or the title when there is no subject.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_listing_subject}{/if_listing_subject}', '{if_listing_subject}...{/if_listing_subject}', 'Shows only when the listing has a subject.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_listing_title}{/if_listing_title}',     '{if_listing_title}...{/if_listing_title}',     'Shows only when the listing has a title.') ?>
            <?= $tok('collective_kim_list_subject_template', '{listing_url}',                  '{listing_url}',                  'Link to the listing.') ?>
            <?= $tok('collective_kim_list_subject_template', '{each_kim_member}{/each_kim_member}', '{each_kim_member}...{/each_kim_member}', 'Repeats the HTML inside it once for each approved KIM member.') ?>
            <?= $tok('collective_kim_list_subject_template', '{member_name}',                 '{member_name}',                 'The KIM member\'s name. Use inside {each_kim_member}.') ?>
            <?= $tok('collective_kim_list_subject_template', '{member_url}',                  '{member_url}',                  'The KIM member\'s website URL. Empty when not set. Use inside {each_kim_member}.') ?>
            <?= $tok('collective_kim_list_subject_template', '{pagination}',                   '{pagination}',                   'Pagination links (embed mode only). Empty on the direct route.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_has_kim_members}{/if_has_kim_members}', '{if_has_kim_members}...{/if_has_kim_members}', 'Shows only when this listing has at least one approved KIM member.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_no_kim_members}{/if_no_kim_members}',   '{if_no_kim_members}...{/if_no_kim_members}',   'Shows only when this listing has no approved KIM members yet.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_member_url}{/if_member_url}',           '{if_member_url}...{/if_member_url}',           'Inside {each_kim_member}, shows only when the member has a website URL.') ?>
            <?= $tok('collective_kim_list_subject_template', '{if_no_member_url}{/if_no_member_url}',     '{if_no_member_url}...{/if_no_member_url}',     'Inside {each_kim_member}, shows only when the member has no website URL.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── KIM Grouped View ───────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="kim-grouped" <?= $_grp('kim-grouped') ?>>
        <summary class="chevron-head">KIM Grouped View Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Shown when the KIM list puts every listing&rsquo;s members under its name. Wrap each listing in {each_kim_listing}...{/each_kim_listing}, with {each_kim_member}...{/each_kim_member} inside it.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_kim_list_grouped_template', '{site_name}',                         '{site_name}',                         'The collective/site name.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{kim_nav}', '{kim_nav}', 'The KIM menu: View List | Join KIM | Update Details | Forgot Password, with this page in bold.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{kim_list_url}', '{kim_list_url}', 'Address of the KIM list page (View List).') ?>
            <?= $tok('collective_kim_list_grouped_template', '{kim_join_url}', '{kim_join_url}', 'Address of the KIM join page (Join KIM).') ?>
            <?= $tok('collective_kim_list_grouped_template', '{kim_update_url}', '{kim_update_url}', 'Address of the KIM Update Details page.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{kim_reset_url}', '{kim_reset_url}', 'Address of the KIM Forgot Password page.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_kim_list_url}{/if_kim_list_url}', '{if_kim_list_url}...{/if_kim_list_url}', 'Shows only when the KIM list page (View List) has an address.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_kim_join_url}{/if_kim_join_url}', '{if_kim_join_url}...{/if_kim_join_url}', 'Shows only when the KIM join page (Join KIM) has an address.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_kim_update_url}{/if_kim_update_url}', '{if_kim_update_url}...{/if_kim_update_url}', 'Shows only when the KIM Update Details page has an address.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_kim_reset_url}{/if_kim_reset_url}', '{if_kim_reset_url}...{/if_kim_reset_url}', 'Shows only when the KIM Forgot Password page has an address.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{each_kim_listing}{/each_kim_listing}', '{each_kim_listing}...{/each_kim_listing}', 'Repeats the HTML inside it once for each listing with approved KIM members on this page.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{listing_title}',                     '{listing_title}',                     'Listing display name. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{listing_subject}',                   '{listing_subject}',                   'What the listing is about. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{listing_subject_or_title}',          '{listing_subject_or_title}',          'The subject, or the title when there is no subject. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{listing_url}',                       '{listing_url}',                       'Link to the listing. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{listing_kim_count}',                 '{listing_kim_count}',                 'How many approved KIM members this listing has, all of them. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{listing_kim_more_url}',              '{listing_kim_more_url}',              'Link to this listing\'s own KIM list, for the members past the first 50. Use inside {each_kim_listing}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_listing_kim_more}{/if_listing_kim_more}', '{if_listing_kim_more}...{/if_listing_kim_more}', 'Inside {each_kim_listing}, shows only when this listing has more members than the list shows.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_listing_subject}{/if_listing_subject}',   '{if_listing_subject}...{/if_listing_subject}',   'Inside {each_kim_listing}, shows only when the listing has a subject.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_listing_title}{/if_listing_title}',       '{if_listing_title}...{/if_listing_title}',       'Inside {each_kim_listing}, shows only when the listing has a title.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{each_kim_member}{/each_kim_member}',  '{each_kim_member}...{/each_kim_member}', 'Inside {each_kim_listing}, repeats the HTML inside it once for each of the listing\'s members shown.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{member_name}',                       '{member_name}',                       'The KIM member\'s name. Use inside {each_kim_member}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{member_url}',                        '{member_url}',                        'The KIM member\'s website URL. Empty when not set. Use inside {each_kim_member}.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_member_url}{/if_member_url}',     '{if_member_url}...{/if_member_url}',     'Inside {each_kim_member}, shows only when the member has a website URL.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_no_member_url}{/if_no_member_url}', '{if_no_member_url}...{/if_no_member_url}', 'Inside {each_kim_member}, shows only when the member has no website URL.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{pagination}',                        '{pagination}',                        'Links to the other pages of listings.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_has_kim_members}{/if_has_kim_members}', '{if_has_kim_members}...{/if_has_kim_members}', 'Shows only when at least one listing has approved KIM members.') ?>
            <?= $tok('collective_kim_list_grouped_template', '{if_no_kim_members}{/if_no_kim_members}',   '{if_no_kim_members}...{/if_no_kim_members}',   'Shows only when no listing has approved KIM members yet.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── KIM Join Form ───────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="kim-signup" <?= $_grp('kim-signup') ?>>
        <summary class="chevron-head">KIM Join Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the layout of the KIM join form. Leave the template blank to use the built-in form. Field tokens output the full label + input block; <code>_input</code> variants output just the raw input element.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('kim_signup_form_template', '{site_name}',                   '{site_name}',                   'The collective/site name.') ?>
            <?= $tok('kim_signup_form_template', '{kim_nav}', '{kim_nav}', 'The KIM menu: View List | Join KIM | Update Details | Forgot Password, with this page in bold.') ?>
            <?= $tok('kim_signup_form_template', '{kim_list_url}', '{kim_list_url}', 'Address of the KIM list page (View List).') ?>
            <?= $tok('kim_signup_form_template', '{kim_join_url}', '{kim_join_url}', 'Address of the KIM join page (Join KIM).') ?>
            <?= $tok('kim_signup_form_template', '{kim_update_url}', '{kim_update_url}', 'Address of the KIM Update Details page.') ?>
            <?= $tok('kim_signup_form_template', '{kim_reset_url}', '{kim_reset_url}', 'Address of the KIM Forgot Password page.') ?>
            <?= $tok('kim_signup_form_template', '{if_kim_list_url}{/if_kim_list_url}', '{if_kim_list_url}...{/if_kim_list_url}', 'Shows only when the KIM list page (View List) has an address.') ?>
            <?= $tok('kim_signup_form_template', '{if_kim_join_url}{/if_kim_join_url}', '{if_kim_join_url}...{/if_kim_join_url}', 'Shows only when the KIM join page (Join KIM) has an address.') ?>
            <?= $tok('kim_signup_form_template', '{if_kim_update_url}{/if_kim_update_url}', '{if_kim_update_url}...{/if_kim_update_url}', 'Shows only when the KIM Update Details page has an address.') ?>
            <?= $tok('kim_signup_form_template', '{if_kim_reset_url}{/if_kim_reset_url}', '{if_kim_reset_url}...{/if_kim_reset_url}', 'Shows only when the KIM Forgot Password page has an address.') ?>
            <?= $tok('kim_signup_form_template', '{field_name}',                  '{field_name}',                  'Full label + input block for the name field.') ?>
            <?= $tok('kim_signup_form_template', '{field_name_input}',            '{field_name_input}',            'Just the name text input element.') ?>
            <?= $tok('kim_signup_form_template', '{field_url}',                   '{field_url}',                   'Full label + input block for the URL field.') ?>
            <?= $tok('kim_signup_form_template', '{field_url_input}',             '{field_url_input}',             'Just the URL input element.') ?>
            <?= $tok('kim_signup_form_template', '{field_email}',                 '{field_email}',                 'Full label + input block for the email field.') ?>
            <?= $tok('kim_signup_form_template', '{field_email_input}',           '{field_email_input}',           'Just the email input element.') ?>
            <?= $tok('kim_signup_form_template', '{field_fanlisting_id}',         '{field_fanlisting_id}',         'Full label + select block for the listing selector.') ?>
            <?= $tok('kim_signup_form_template', '{field_fanlisting_id_input}',   '{field_fanlisting_id_input}',   'Just the listing select element.') ?>
            <?= $tok('kim_signup_form_template', '{field_password}',              '{field_password}',              'Full label + input block for the password field.') ?>
            <?= $tok('kim_signup_form_template', '{field_password_input}',        '{field_password_input}',        'Just the password input element.') ?>
            <?= $tok('kim_signup_form_template', '{field_password_confirm}',      '{field_password_confirm}',      'Full label + input block for the confirm password field.') ?>
            <?= $tok('kim_signup_form_template', '{field_password_confirm_input}','{field_password_confirm_input}','Just the confirm password input element.') ?>
            <?= $tok('kim_signup_form_template', '{captcha_block}',               '{captcha_block}',               'The captcha field, with label and wrapper.') ?>
            <?= $tok('kim_signup_form_template', '{captcha_block_input}',         '{captcha_block_input}',         'Just the captcha answer input, no label or wrapper.') ?>
            <?= $tok('kim_signup_form_template', '{captcha_question}',            '{captcha_question}',            'The captcha question text on its own.') ?>
            <?= $tok('kim_signup_form_template', '{submit_button}',               '{submit_button}',               'The submit button.') ?>
            <?= $tok('kim_signup_form_template', '{clear_button}',                '{clear_button}',                'A reset button that clears the form.') ?>
            <?= $tok('kim_signup_form_template', '{if_kim_any_link}{/if_kim_any_link}', '{if_kim_any_link}...{/if_kim_any_link}', 'Shows only when the Update Details, Forgot Password or KIM list page has an address. For link rows of your own.') ?>
            <?= $tok('kim_signup_form_template', '{if_kim_link_before_list}{/if_kim_link_before_list}', '{if_kim_link_before_list}...{/if_kim_link_before_list}', 'Shows only when the Update or reset link comes before the KIM list link. Handy for a separator.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── KIM Update Form ───────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="kim-update" <?= $_grp('kim-update') ?>>
        <summary class="chevron-head">KIM Update Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the KIM update form layout. Field tokens output the full label + input block; <code>_input</code> variants output just the raw input.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('kim_update_form_template', '{site_name}',                       '{site_name}',                       'The collective/site name.') ?>
            <?= $tok('kim_update_form_template', '{kim_nav}', '{kim_nav}', 'The KIM menu: View List | Join KIM | Update Details | Forgot Password, with this page in bold.') ?>
            <?= $tok('kim_update_form_template', '{kim_list_url}', '{kim_list_url}', 'Address of the KIM list page (View List).') ?>
            <?= $tok('kim_update_form_template', '{kim_join_url}', '{kim_join_url}', 'Address of the KIM join page (Join KIM).') ?>
            <?= $tok('kim_update_form_template', '{kim_update_url}', '{kim_update_url}', 'Address of the KIM Update Details page.') ?>
            <?= $tok('kim_update_form_template', '{kim_reset_url}', '{kim_reset_url}', 'Address of the KIM Forgot Password page.') ?>
            <?= $tok('kim_update_form_template', '{if_kim_list_url}{/if_kim_list_url}', '{if_kim_list_url}...{/if_kim_list_url}', 'Shows only when the KIM list page (View List) has an address.') ?>
            <?= $tok('kim_update_form_template', '{if_kim_join_url}{/if_kim_join_url}', '{if_kim_join_url}...{/if_kim_join_url}', 'Shows only when the KIM join page (Join KIM) has an address.') ?>
            <?= $tok('kim_update_form_template', '{if_kim_update_url}{/if_kim_update_url}', '{if_kim_update_url}...{/if_kim_update_url}', 'Shows only when the KIM Update Details page has an address.') ?>
            <?= $tok('kim_update_form_template', '{if_kim_reset_url}{/if_kim_reset_url}', '{if_kim_reset_url}...{/if_kim_reset_url}', 'Shows only when the KIM Forgot Password page has an address.') ?>
            <?= $tok('kim_update_form_template', '{field_email}',                     '{field_email}',                     'Full label + input for the sign-in email field.') ?>
            <?= $tok('kim_update_form_template', '{field_email_input}',               '{field_email_input}',               'Just the email input element.') ?>
            <?= $tok('kim_update_form_template', '{field_password}',                  '{field_password}',                  'Full label + input for the sign-in password field.') ?>
            <?= $tok('kim_update_form_template', '{field_password_input}',            '{field_password_input}',            'Just the password input element.') ?>
            <?= $tok('kim_update_form_template', '{submit_button}',                   '{submit_button}',                   'The sign-in submit button.') ?>
            <?= $tok('kim_update_form_template', '{clear_button}',                    '{clear_button}',                    'A reset button that clears the form.') ?>
            <?= $tok('kim_update_form_template', '{if_kim_any_link}{/if_kim_any_link}', '{if_kim_any_link}...{/if_kim_any_link}', 'Shows only when the Forgot Password or KIM list page has an address. For link rows of your own.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── KIM Reset Form ────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="kim-reset" <?= $_grp('kim-reset') ?>>
        <summary class="chevron-head">KIM Reset Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls only the email-entry step. The step where a member actually sets their new password is fixed and cannot be customized, so a mistake here can never lock anyone out of resetting their password.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('kim_reset_form_template', '{site_name}',           '{site_name}',           'The collective/site name.') ?>
            <?= $tok('kim_reset_form_template', '{kim_nav}', '{kim_nav}', 'The KIM menu: View List | Join KIM | Update Details | Forgot Password, with this page in bold.') ?>
            <?= $tok('kim_reset_form_template', '{kim_list_url}', '{kim_list_url}', 'Address of the KIM list page (View List).') ?>
            <?= $tok('kim_reset_form_template', '{kim_join_url}', '{kim_join_url}', 'Address of the KIM join page (Join KIM).') ?>
            <?= $tok('kim_reset_form_template', '{kim_update_url}', '{kim_update_url}', 'Address of the KIM Update Details page.') ?>
            <?= $tok('kim_reset_form_template', '{kim_reset_url}', '{kim_reset_url}', 'Address of the KIM Forgot Password page.') ?>
            <?= $tok('kim_reset_form_template', '{if_kim_list_url}{/if_kim_list_url}', '{if_kim_list_url}...{/if_kim_list_url}', 'Shows only when the KIM list page (View List) has an address.') ?>
            <?= $tok('kim_reset_form_template', '{if_kim_join_url}{/if_kim_join_url}', '{if_kim_join_url}...{/if_kim_join_url}', 'Shows only when the KIM join page (Join KIM) has an address.') ?>
            <?= $tok('kim_reset_form_template', '{if_kim_update_url}{/if_kim_update_url}', '{if_kim_update_url}...{/if_kim_update_url}', 'Shows only when the KIM Update Details page has an address.') ?>
            <?= $tok('kim_reset_form_template', '{if_kim_reset_url}{/if_kim_reset_url}', '{if_kim_reset_url}...{/if_kim_reset_url}', 'Shows only when the KIM Forgot Password page has an address.') ?>
            <?= $tok('kim_reset_form_template', '{field_email}',         '{field_email}',         'Full label + input for the email field.') ?>
            <?= $tok('kim_reset_form_template', '{field_email_input}',   '{field_email_input}',   'Just the email input element.') ?>
            <?= $tok('kim_reset_form_template', '{submit_button}',       '{submit_button}',       'The submit button.') ?>
            <?= $tok('kim_reset_form_template', '{clear_button}',        '{clear_button}',        'The "Clear" reset button.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Collective Adoption Form ─────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="adoption" <?= $_grp('adoption') ?>>
        <summary class="chevron-head">Adoption Form Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Controls the layout of the collective adoption application form. Each field token has a "_input" version that prints just the bare input (no label/wrapper) for custom layouts. Requires the Adoption add-on.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_adoption_form_template', '{site_name}',              '{site_name}',              'The collective / site name.') ?>
            <?= $tok('collective_adoption_form_template', '{field_listing_id}',       '{field_listing_id}',       'The Listing selector field, with label and wrapper.') ?>
            <?= $tok('collective_adoption_form_template', '{field_listing_id_input}', '{field_listing_id_input}', 'Just the Listing select element, no label or wrapper.') ?>
            <?= $tok('collective_adoption_form_template', '{field_name}',             '{field_name}',             'The Name field, with label and wrapper.') ?>
            <?= $tok('collective_adoption_form_template', '{field_name_input}',       '{field_name_input}',       'Just the Name input.') ?>
            <?= $tok('collective_adoption_form_template', '{field_email}',            '{field_email}',            'The Email field, with label and wrapper.') ?>
            <?= $tok('collective_adoption_form_template', '{field_email_input}',      '{field_email_input}',      'Just the Email input.') ?>
            <?= $tok('collective_adoption_form_template', '{field_url}',              '{field_url}',              'The Website URL field (optional), with label and wrapper.') ?>
            <?= $tok('collective_adoption_form_template', '{field_url_input}',        '{field_url_input}',        'Just the Website URL input.') ?>
            <?= $tok('collective_adoption_form_template', '{field_message}',          '{field_message}',          'The Message textarea (optional), with label and wrapper.') ?>
            <?= $tok('collective_adoption_form_template', '{field_message_input}',    '{field_message_input}',    'Just the Message textarea.') ?>
            <?= $tok('collective_adoption_form_template', '{captcha_block}',          '{captcha_block}',          'Full label + input block for the captcha field.') ?>
            <?= $tok('collective_adoption_form_template', '{captcha_block_input}',    '{captcha_block_input}',    'Just the captcha text input element.') ?>
            <?= $tok('collective_adoption_form_template', '{captcha_question}',       '{captcha_question}',       'The captcha question text on its own.') ?>
            <?= $tok('collective_adoption_form_template', '{submit_button}',          '{submit_button}',          'The submit button.') ?>
            <?= $tok('collective_adoption_form_template', '{clear_button}',           '{clear_button}',           'A reset button that clears the form.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── Wishlist ───────────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="wishlist" <?= $_grp('wishlist') ?>>
        <summary class="chevron-head">Wishlist Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Wrap your row design in {each_wishlist_item}...{/each_wishlist_item}. This template is self-contained — include your own wrapper element.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('wishlist_template', '{site_name}',                                '{site_name}',                                'The collective/site name.') ?>
            <?= $tok('wishlist_template', '{each_wishlist_item}{/each_wishlist_item}', '{each_wishlist_item}...{/each_wishlist_item}', 'Repeats the HTML inside it once for each active wishlist entry.') ?>
            <?= $tok('wishlist_template', '{item_subject}',     '{item_subject}',     'The wishlist item title.') ?>
            <?= $tok('wishlist_template', '{item_url}',         '{item_url}',         'The link for this item. Empty when none is set.') ?>
            <?= $tok('wishlist_template', '{item_type}',        '{item_type}',        'The type label: Wanted, Top Wanted, or Granted.') ?>
            <?= $tok('wishlist_template', '{item_category}',    '{item_category}',    'The category for this item. Empty when none is set.') ?>
            <?= $tok('wishlist_template', '{item_description}', '{item_description}','The description for this item. Empty when none is set.') ?>
            <?= $tok('wishlist_template', '{item_image_url}',   '{item_image_url}',   'The image URL for this item. Empty when there is no image.') ?>
            <?= $tok('wishlist_template', '{if_item_image}{/if_item_image}',             '{if_item_image}...{/if_item_image}',             'Shows only when this item has an image.') ?>
            <?= $tok('wishlist_template', '{if_item_url}{/if_item_url}',                 '{if_item_url}...{/if_item_url}',                 'Shows only when this item has a link.') ?>
            <?= $tok('wishlist_template', '{if_no_item_url}{/if_no_item_url}',           '{if_no_item_url}...{/if_no_item_url}',           'Shows only when this item has no link.') ?>
            <?= $tok('wishlist_template', '{if_item_category}{/if_item_category}',       '{if_item_category}...{/if_item_category}',       'Shows only when this item has a category.') ?>
            <?= $tok('wishlist_template', '{if_item_description}{/if_item_description}', '{if_item_description}...{/if_item_description}', 'Shows only when this item has a description.') ?>
            <?= $tok('wishlist_template', '{if_type_top}{/if_type_top}',         '{if_type_top}...{/if_type_top}',         'Shows only when this item\'s type is Top Wanted.') ?>
            <?= $tok('wishlist_template', '{if_type_wanted}{/if_type_wanted}',   '{if_type_wanted}...{/if_type_wanted}',   'Shows only when this item\'s type is Wanted.') ?>
            <?= $tok('wishlist_template', '{if_type_granted}{/if_type_granted}', '{if_type_granted}...{/if_type_granted}', 'Shows only when this item\'s type is Granted.') ?>
            <?= $tok('wishlist_template', '{each_wishlist_item_top}{/each_wishlist_item_top}',         '{each_wishlist_item_top}...{/each_wishlist_item_top}',         'Repeats the HTML inside it once for each Top Wanted entry on this page (same per-item tokens as above). Use to build a separate section for this group.') ?>
            <?= $tok('wishlist_template', '{each_wishlist_item_wanted}{/each_wishlist_item_wanted}',   '{each_wishlist_item_wanted}...{/each_wishlist_item_wanted}',   'Repeats the HTML inside it once for each Wanted entry on this page.') ?>
            <?= $tok('wishlist_template', '{each_wishlist_item_granted}{/each_wishlist_item_granted}', '{each_wishlist_item_granted}...{/each_wishlist_item_granted}', 'Repeats the HTML inside it once for each Granted entry on this page.') ?>
            <?= $tok('wishlist_template', '{if_has_top}{/if_has_top}',         '{if_has_top}...{/if_has_top}',         'Shows only when this page has at least one Top Wanted entry. Wrap a heading + {each_wishlist_item_top} block in this to build a conditional section.') ?>
            <?= $tok('wishlist_template', '{if_has_wanted}{/if_has_wanted}',   '{if_has_wanted}...{/if_has_wanted}',   'Shows only when this page has at least one Wanted entry.') ?>
            <?= $tok('wishlist_template', '{if_has_granted}{/if_has_granted}', '{if_has_granted}...{/if_has_granted}', 'Shows only when this page has at least one Granted entry.') ?>
            <?= $tok('wishlist_template', '{if_has_items}{/if_has_items}',     '{if_has_items}...{/if_has_items}',     'Shows only when this page has at least one wishlist entry.') ?>
            <?= $tok('wishlist_template', '{if_no_items}{/if_no_items}',       '{if_no_items}...{/if_no_items}',       'Shows only when there are no wishlist entries to show. Use it for an empty-state message.') ?>
          </tbody></table>
        </div>
      </details>

      <!-- ── News Feed ───────────────────────────── -->
      <details class="card chevron" data-token-card data-tpl-group="newsfeed" <?= $_grp('newsfeed') ?>>
        <summary class="chevron-head">News Feed Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md" data-token-search-help>Wrap each entry in {each_newsfeed_entry}...{/each_newsfeed_entry}. Luster repeats it once per newsfeed entry and adds the wrapper and pagination automatically.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $tok('collective_newsfeed_template', '{if_newsfeed}{/if_newsfeed}',       '{if_newsfeed}...{/if_newsfeed}',       'Shows only when there is at least one entry on the current page.') ?>
            <?= $tok('collective_newsfeed_template', '{if_no_newsfeed}{/if_no_newsfeed}', '{if_no_newsfeed}...{/if_no_newsfeed}', 'Shows when the current page has no entries (use for an empty state message).') ?>
            <?= $tok('collective_newsfeed_template', '{site_name}',                  '{site_name}',                  'The collective/site name.') ?>
            <?= $tok('collective_newsfeed_template', '{each_newsfeed_entry}{/each_newsfeed_entry}', '{each_newsfeed_entry}...{/each_newsfeed_entry}', 'Repeats the HTML inside it once for each entry shown.') ?>
            <?= $tok('collective_newsfeed_template', '{newsfeed_title}',      '{newsfeed_title}',      'The entry title.') ?>
            <?= $tok('collective_newsfeed_template', '{newsfeed_date}',       '{newsfeed_date}',       'The posted date in human-readable format, e.g. June 1, 2025.') ?>
            <?= $tok('collective_newsfeed_template', '{newsfeed_author}',     '{newsfeed_author}',     'The author name. Empty when not set.') ?>
            <?= $tok('collective_newsfeed_template', '{newsfeed_categories}', '{newsfeed_categories}', 'Category names, comma-separated. Empty when not set.') ?>
            <?= $tok('collective_newsfeed_template', '{newsfeed_body_html}',  '{newsfeed_body_html}',  'The entry body text. Line breaks become <br>, and a small set of formatting tags (bold, links, images, etc.) is allowed — anything else shows as plain text.') ?>
            <?= $tok('collective_newsfeed_template', '{if_author}{/if_author}',         '{if_author}...{/if_author}',         'Shows only when the entry has an author set.') ?>
            <?= $tok('collective_newsfeed_template', '{if_categories}{/if_categories}', '{if_categories}...{/if_categories}', 'Shows only when the entry has categories set.') ?>
          </tbody></table>
        </div>
      </details>

    </div><!-- /.composer-side -->
  </div><!-- /.composer-grid -->
</form>

<script type="application/json" id="luster-coltpl-defaults">
<?= json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
</script>

<script type="application/json" id="luster-coltpl-meta"><?= json_encode([
    'previewUrl' => $b . '/admin/collective/templates/preview',
    'checkUrl'   => $b . '/admin/templates/check',
    'scope'      => 'collective',
    'csrf'       => $csrf_token ?? '',
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>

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
