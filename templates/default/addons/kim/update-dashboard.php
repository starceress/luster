<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 KIM List update dashboard content fragment (Keep In Mind add-on, step 2 of 2).
 Displays a table of the authenticated user's KIM entries across all
 fanlistings, with checkboxes to select entries for bulk update or removal.
 Includes fields for changing name, email, URL, and password. Served as a full
 page as an embeddable fragment via
 View::renderFragment() from embed/kim-update.php.
*/

declare(strict_types=1);

use Luster\Core\View;

$b          = rtrim(View::e($base_url), '/');
$_linkReset = (($link_reset ?? null) !== null && $link_reset !== '') ? $link_reset : null;
$_linkList  = (($link_list  ?? null) !== null && $link_list  !== '') ? $link_list  : null;

if (($success_html ?? '') !== '') {
    echo '<div class="fl-embed fl-embed--kim-update"><div class="fl-kim">' . $success_html . '</div></div>';
    return;
}
?>
<div class="fl-embed fl-embed--kim-update"><div class="fl-kim">

  <?php if (($errors ?? '') !== ''): ?>
    <div class="fl-errors"><?= $errors ?></div>
  <?php endif; ?>

  <h2 class="fl-heading">KIM List &mdash; Update or Remove Information</h2>

  <p class="fl-form-intro">
    Signed in as <strong><?= View::e($auth_email) ?></strong>.
    <a href="<?= View::e($sign_out_url) ?>">Not you?</a>
    <?php if ($_linkList !== null): ?>
    &middot; <a href="<?= View::e($_linkList) ?>">View the KIM list</a>
    <?php endif; ?>
  </p>

  <p class="fl-form-intro">
    Select the entries you want to update, fill in any fields you want to change,
    and click <strong>Save Changes</strong>. Leave fields blank to keep the current value.
    Check <strong>Remove?</strong> on any row to delete that entry instead.
  </p>
  <p class="fl-hint">
    Only entries that use the password you signed in with are shown here. To manage any
    others, sign in with that entry's password, or use the "Forgot your password?" link,
    which emails a link for each approved entry at your address.
  </p>

  <form class="fl-form fl-form-kim-save" method="POST" action="<?= View::e($save_action) ?>">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    <?php if (!empty($save_form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($save_form_marker) ?>"><?php endif; ?>

    <!-- Honeypot -->
    <?= $guard_fields ?>

    <div class="fl-kim-table-wrap">
      <table class="fl-kim-table">
        <thead>
          <tr>
            <th><span class="fl-sr-only">Update</span></th>
            <th>Listing</th>
            <th>Name</th>
            <th>Email</th>
            <th>Website URL</th>
            <th>Remove?</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($entries as $_e):
            // Ticked again only if it was picked before an error sent the form back.
            $_picked = ($kept_entry_ids ?? null) === null || in_array((int) $_e['id'], $kept_entry_ids, true);
          ?>
          <tr>
            <td><input type="checkbox" class="fl-checkbox" name="entry_ids[]" value="<?= View::e((string) $_e['id']) ?>" aria-label="Update <?= View::e($_e['listing_title']) ?>"<?= $_picked ? ' checked' : '' ?>></td>
            <td><?= View::e($_e['listing_title']) ?></td>
            <td>
              <?= View::e($_e['name']) ?>
              <?php if ($_e['pending']): ?><span class="fl-kim-entry-pending">(pending)</span><?php endif; ?>
            </td>
            <td><?= View::e($_e['email']) ?></td>
            <td><?= $_e['url'] !== '' ? '<a href="' . View::e($_e['url']) . '">' . View::e($_e['url']) . '</a>' : '' ?></td>
            <td style="text-align:center"><input type="checkbox" class="fl-checkbox" name="remove_ids[]" value="<?= View::e((string) $_e['id']) ?>" aria-label="Remove <?= View::e($_e['listing_title']) ?>"></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <fieldset class="fl-fieldset fl-kim-changes">
      <legend class="fl-label">Changes to apply to selected entries</legend>
      <?= $f['new_name'] ?>
      <?= $f['new_email'] ?>
      <?= $f['new_url'] ?>
      <?= $f['new_password'] ?>
      <?= $f['new_password_confirm'] ?>
    </fieldset>

    <div class="fl-form-actions">
      <button class="fl-submit fl-btn" type="submit">Save Changes</button>
      <button class="fl-btn" type="reset">Clear</button>
    </div>
  </form>

  <?php if ($_linkReset !== null): ?>
  <p class="fl-form-links"><a href="<?= View::e($_linkReset) ?>">Forgot your password?</a></p>
  <?php endif; ?>

</div></div>
