<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Join form content fragment. Renders the public "Join this listing" form with
 name, email, URL, country, additional fields, password, and CAPTCHA. Served as
 a embeddable fragment via
 View::renderFragment() from embed/join.php. Supports custom form templates.
*/

declare(strict_types=1);

use Luster\Core\View;
?>
<div class="fl-embed fl-embed--join">
<?php if (isset($form_html)): ?>
<?php if ($errors !== ''): ?>
  <div class="fl-errors"><?= $errors ?></div>
<?php endif; ?>
<?= $form_html ?>
</div>
<?php return; ?>
<?php endif; ?>

<?php if ($errors !== ''): ?>
  <div class="fl-errors"><?= $errors ?></div>
<?php endif; ?>

<h2 class="fl-heading">Join Form</h2>
<p class="fl-form-intro">Want to join? Fill out the form below.</p>

<form class="fl-form fl-form-join" method="POST" action="<?= View::e($form_action) ?>">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

    <!-- Honeypot — hidden from humans, filled by bots -->
    <?= $guard_fields ?>

    <div class="fl-form-fields">
      <?= $f['name'] ?>
      <?= $f['email'] ?>
      <?= $f['url'] ?>
      <?php if ($country_field_enabled ?? true): ?>
        <?= $f['country'] ?>
      <?php endif; ?>

      <?php foreach ($fields as $_field): ?>
        <?= $f['field_' . $_field->name] ?? '' ?>
      <?php endforeach; ?>

      <?= $f['password'] ?>
      <?= $f['password_confirm'] ?>
      <?= $f['captcha_answer'] ?>
    </div>

    <div class="fl-form-actions">
      <button type="submit" class="fl-submit">Join Listing</button>
      <button type="reset" class="fl-btn-secondary">Clear Form</button>
    </div>
</form>

<?php
$_updateUrl = (string) ($update_url ?? '');
$_resetUrl  = (string) ($lost_password_url ?? '');
?>
<?php if ($_updateUrl !== '' || $_resetUrl !== ''): ?>
<p class="fl-form-links">
  Already a member?
  <?php if ($_updateUrl !== ''): ?><a href="<?= View::e($_updateUrl) ?>">Update your information</a><?php endif; ?>
  <?php if ($_resetUrl !== ''): ?><?= $_updateUrl !== '' ? '&middot; ' : '' ?><a href="<?= View::e($_resetUrl) ?>">Forgot your password?</a><?php endif; ?>
</p>
<?php endif; ?>
</div>
