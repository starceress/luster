<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Fragment template for the collective-update embed. Renders either the
 initial email-request form (Step 1, pre-rendered from the admin-editable
 template) or the multi-listing update form (Step 2), depending on whether
 a verified token is present.
*/
use Luster\Core\Countries;
use Luster\Core\View;
use Luster\Support\DateFormatter;
?>
<div class="fl-embed fl-embed--collective-update">
<?php if ($success_html !== ''): ?>
<?= $success_html ?>
<?php elseif (!$token_valid): ?>
<?php /* Step 1: email-request form (rendered from collective_update_form_template) */ ?>
<?php if ($error !== ''): ?>
<p class="fl-errors"><?= $error ?></p>
<?php endif; ?>
<?= $request_form_html ?>
<?php else: ?>
<?php /* Step 2: update form — token verified */ ?>
<?php if ($error !== ''): ?>
<p class="fl-errors"><?= $error ?></p>
<?php endif; ?>
<?php
  // Pre-fill from first membership's member data
  $firstMember = $memberships[0]['member'];
  // What the fan typed and picked before an error sent the form back. Only listings
  // still on this page can be ticked again; with nothing kept, every listing is.
  $old        = is_array($old ?? null) ? $old : [];
  $keptIds    = array_key_exists('listing_ids', $old) ? array_map('intval', (array) $old['listing_ids']) : null;
?>
<h2 class="fl-heading">Update or Remove Information</h2>
<form class="fl-form fl-collective-update-form" method="post" action="<?= View::e($form_action) ?>">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <input type="hidden" name="_luster_embed_form" value="collective_update">
  <input type="hidden" name="_cu_token" value="<?= View::e($raw_token) ?>">
  <?= $guard_fields ?>
  <p class="fl-form-intro">
    Signed in as <strong><?= $token_email ?></strong>.
    <a href="<?= View::e($not_you_url ?? $form_action) ?>">Not you?</a>
  </p>
  <p class="fl-form-intro">Select the listings to apply changes to below, fill in any fields you want to change, and click "Update Memberships." Leave a field blank to keep your current value.</p>

  <div class="fl-collective-update-table-wrap">
    <table class="fl-collective-update-table">
      <thead>
        <tr>
          <th></th>
          <th>Listing</th>
          <th>Subject</th>
          <th>Website URL</th>
          <th>Date Joined</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($memberships as $m):
          $listing    = $m['listing'];
          $member     = $m['member'];
          $checkboxId = 'fl-cu-listing-' . (int) $listing->id;
        ?>
        <tr>
          <td><input type="checkbox" class="fl-checkbox" id="<?= View::e($checkboxId) ?>" name="listing_ids[]" value="<?= (int) $listing->id ?>"<?= $keptIds === null || in_array((int) $listing->id, $keptIds, true) ? ' checked' : '' ?>></td>
          <td><label for="<?= View::e($checkboxId) ?>"><?= View::e($listing->title) ?></label></td>
          <td><?= View::e($listing->subject) ?></td>
          <td><?= $listing->url !== '' ? '<a href="' . View::e($listing->url) . '" rel="nofollow noreferrer" target="_blank">' . View::e($listing->url) . '</a>' : '' ?></td>
          <td><?= View::e(DateFormatter::format($member->added)) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="fl-field fl-field--danger">
    <label class="fl-label fl-label-danger">
      <input type="checkbox" class="fl-checkbox" id="fl-cu-delete-membership" name="delete_membership" value="1">
      Permanently delete my membership(s) instead of updating them.
    </label>
    <p class="fl-field-hint">
      This immediately and permanently removes your membership from every fanlisting you select above.
      Any changes below are ignored, and this cannot be undone.
    </p>
  </div>

  <fieldset class="fl-fieldset fl-collective-update-changes">
    <legend class="fl-label">Changes to apply to selected fanlistings</legend>
    <div class="fl-field">
      <label class="fl-label" for="fl-cu-name">New Name</label>
      <input class="fl-input" type="text" id="fl-cu-name" name="name" value="<?= View::e((string) ($old['name'] ?? '')) ?>" maxlength="100" placeholder="<?= View::e($firstMember->name) ?>">
    </div>
    <div class="fl-field">
      <label class="fl-label" for="fl-cu-email">New Email</label>
      <input class="fl-input" type="email" id="fl-cu-email" name="new_email" value="<?= View::e((string) ($old['new_email'] ?? '')) ?>" maxlength="255" autocomplete="email" placeholder="<?= $token_email ?>">
      <small class="fl-field-hint">Changes the email on every fanlisting you select above.</small>
    </div>
    <div class="fl-field">
      <label class="fl-label" for="fl-cu-url">New Website URL</label>
      <input class="fl-input" type="url" id="fl-cu-url" name="url" value="<?= View::e((string) ($old['url'] ?? '')) ?>" placeholder="<?= View::e($firstMember->url) ?>" maxlength="500">
      <label class="fl-check-label">
        <input type="checkbox" class="fl-checkbox" name="delete_url" value="1"<?= !empty($old['delete_url']) ? ' checked' : '' ?>> Remove my website URL
      </label>
    </div>
    <div class="fl-field">
      <label class="fl-label" for="fl-cu-country">New Country</label>
      <?php /* Starts on "keep": memberships can have different countries, and this form only changes the ones a fan picks. */ ?>
      <?= Countries::buildSelect((string) ($old['country'] ?? ''), 'fl-cu-country', 'country', "Keep each membership's current country") ?>
    </div>
    <div class="fl-field">
      <label class="fl-label" for="fl-cu-password">New Password</label>
      <input class="fl-input" type="password" id="fl-cu-password" name="new_password" maxlength="255" autocomplete="new-password">
      <small class="fl-field-hint">Minimum 12 characters. Leave blank to keep current.</small>
    </div>
    <div class="fl-field">
      <label class="fl-label" for="fl-cu-password-confirm">Confirm New Password</label>
      <input class="fl-input" type="password" id="fl-cu-password-confirm" name="new_password_confirm" maxlength="255" autocomplete="new-password">
    </div>
  </fieldset>

  <div class="fl-form-actions">
    <button type="submit" class="fl-submit fl-btn">Update Memberships</button>
    <button type="reset" class="fl-btn-secondary">Clear</button>
  </div>
</form>
<?php if (!defined('FL_EMBED_JS_LOADED')): define('FL_EMBED_JS_LOADED', true); ?>
<script src="<?= View::e($base_url) ?>/assets/js/fl-embed.js"></script>
<?php endif; ?>
<?php endif; ?>
</div>
