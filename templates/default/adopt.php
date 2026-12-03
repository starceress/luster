<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Adoption application form content fragment (Adoption add-on). Allows visitors
 to submit an application expressing interest in adopting a fanlisting, with
 name, email, URL, message, and CAPTCHA fields. Rendered via
 View::renderFragment() from embed/adopt.php. Supports custom form templates.
*/

declare(strict_types=1);

use Luster\Core\View;

if (isset($success_html) && $success_html !== '') {
    echo '<div class="fl-embed fl-embed--adopt">';
    echo $success_html;
    echo '</div>';
    return;
}
if (isset($form_html)) {
    echo '<div class="fl-embed fl-embed--adopt">';
    if ($errors !== '') {
        echo '<div class="fl-errors">' . $errors . '</div>';
    }
    echo $form_html;
    echo '</div>';
    return;
}
?>
<div class="fl-embed fl-embed--adopt">

<?php if ($errors !== ''): ?>
  <div class="fl-errors"><?= $errors ?></div>
<?php endif; ?>

<h2 class="fl-heading">Adoption Application</h2>
<p class="fl-form-intro">Want to adopt a fanlisting? Fill out the form below.</p>

<form class="fl-form fl-form-adopt" method="POST" action="<?= View::e($form_action) ?>">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

  <!-- Honeypot — hidden from humans, filled by bots -->
  <?= $guard_fields ?>

  <div class="fl-form-fields">
    <?= $f['name'] ?>
    <?= $f['email'] ?>
    <?= $f['url'] ?>
    <?= $f['message'] ?>
    <?= $f['captcha_answer'] ?>
  </div>

  <div class="fl-form-actions">
    <button type="submit" class="fl-submit">Submit Application</button>
    <button type="reset" class="fl-btn-secondary">Clear</button>
  </div>
</form>
</div>
