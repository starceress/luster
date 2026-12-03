<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 KIM List password reset content fragment (Keep In Mind add-on, step 1 of 2).
 Presents a form where the visitor enters their email address to receive a
 time-limited reset link for their KIM entries. Rendered via
 View::renderFragment() from embed/kim-reset.php. Supports custom form templates.
*/

declare(strict_types=1);

use Luster\Core\View;

$b = rtrim(View::e($base_url), '/');
$_linkUpdate = (($link_update ?? null) !== null && $link_update !== '') ? $link_update : null;

if (($success_html ?? '') !== '') {
    echo '<div class="fl-embed fl-embed--kim-reset"><div class="fl-kim">' . $success_html . '</div></div>';
    return;
}

if (isset($form_html) && $form_html !== null) {
    ?>
<div class="fl-embed fl-embed--kim-reset"><div class="fl-kim">
  <?php if (($errors ?? '') !== ''): ?><div class="fl-errors"><?= $errors ?></div><?php endif; ?>
  <?= $form_html ?>
</div></div>
    <?php
    return;
}
?>
<div class="fl-embed fl-embed--kim-reset"><div class="fl-kim">
  <?php if ($errors !== ''): ?>
    <div class="fl-errors"><?= $errors ?></div>
  <?php endif; ?>

  <h2 class="fl-heading">KIM List &mdash; Reset Password</h2>
  <p class="fl-form-intro">Enter the email you signed up with and we'll send you a link to reset your Keep In Mind password.</p>

  <form class="fl-form fl-form-kim-reset" method="POST" action="<?= View::e($form_action) ?>">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

    <!-- Honeypot — hidden from humans, filled by bots -->
    <?= $guard_fields ?>

    <div class="fl-form-fields">
      <?= $f['email'] ?>
    </div>

    <div class="fl-form-actions">
      <button class="fl-submit fl-btn" type="submit">Send Reset Link</button>
      <button class="fl-btn-secondary" type="reset">Clear</button>
    </div>
  </form>

  <?php if ($_linkUpdate !== null): ?>
  <p class="fl-form-links">
    <a href="<?= View::e($_linkUpdate) ?>">&larr; Back to Update</a>
  </p>
  <?php endif; ?>
</div></div>
