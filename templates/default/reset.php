<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Password reset content fragment (step 1 of 2). Presents a form where the fan
 enters their email address to receive a time-limited password reset link.
 Rendered as an embeddable fragment
 via View::renderFragment() from embed/reset.php. Supports custom form templates.
*/

declare(strict_types=1);

use Luster\Core\View;

if (isset($form_html)) {
    echo '<div class="fl-embed fl-embed--reset">';
    if ($errors !== '') {
        echo '<div class="fl-errors">' . $errors . '</div>';
    }
    echo $form_html;
    echo '</div>';
    return;
}
?>
<div class="fl-embed fl-embed--reset">
<?php if ($errors !== ''): ?>
  <div class="fl-errors"><?= $errors ?></div>
<?php endif; ?>

<h1 class="fl-heading">Reset Password</h1>
<p class="fl-form-intro">Forgot your password? Enter your email address and a link will be sent to reset your password.</p>

<form class="fl-form fl-form-reset" method="POST" action="<?= View::e($form_action) ?>">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

  <div class="fl-form-fields">
    <?= $f['email'] ?>
  </div>

  <!-- Honeypot -->
  <?= $guard_fields ?>

  <div class="fl-form-actions">
    <button type="submit" class="fl-submit">Send Reset Link</button>
    <button type="reset" class="fl-btn-secondary">Clear</button>
  </div>
</form>

<?php if (($update_url ?? '') !== ''): ?>
<p class="fl-form-links"><a href="<?= View::e($update_url) ?>">&larr; Back to Update</a></p>
<?php endif; ?>
</div>
