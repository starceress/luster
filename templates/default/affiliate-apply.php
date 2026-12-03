<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Affiliate application form content fragment. Allows visitors to apply to
 become an affiliate of a listing or collective, with name, email, URL, image
 upload, message, and CAPTCHA fields. Rendered via View::renderFragment()
 from embed/affiliate-apply.php. Supports custom form templates.
*/

declare(strict_types=1);

use Luster\Core\View;

?>
<div class="fl-embed fl-embed--affiliate-apply">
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

<h2 class="fl-heading">Affiliate Application</h2>
<p class="fl-form-intro">Want to affiliate? Fill out the form below.</p>

<form class="fl-form fl-form-affiliate-apply" method="POST" action="<?= View::e($form_action) ?>" enctype="multipart/form-data">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

  <!-- Honeypot — hidden from humans, filled by bots -->
  <?= $guard_fields ?>

  <div class="fl-form-fields">
    <?= $f['name'] ?>
    <?= $f['email'] ?>
    <?= $f['url'] ?>
    <?= $f['image'] ?>
    <?= $f['message'] ?>
    <?= $f['captcha_answer'] ?>
  </div>

  <div class="fl-form-actions">
    <button type="submit" class="fl-submit fl-btn">Submit Application</button>
    <button type="reset" class="fl-btn-secondary">Clear</button>
  </div>
</form>
</div>
