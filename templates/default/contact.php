<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Contact form content fragment. Provides a per-listing or collective contact
 form with name, email, URL, subject, message, and CAPTCHA fields. Served as a
 embeddable fragment via
 View::renderFragment() from embed/contact.php or embed/collective-contact.php.
 Supports custom form templates.
*/

declare(strict_types=1);

use Luster\Core\View;
?>
<div class="fl-embed fl-embed--contact">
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

<h2 class="fl-heading">Contact Form</h2>
<p class="fl-form-intro">Have a question or comment? Send a message with the form below.</p>

<form class="fl-form fl-form-contact" method="POST" action="<?= View::e($form_action) ?>">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

  <!-- Honeypot — hidden from humans, filled by bots -->
  <?= $guard_fields ?>

  <div class="fl-form-fields">
    <?= $f['name'] ?>
    <?= $f['email'] ?>
    <?= $f['url'] ?>
    <?= $f['subject'] ?>
    <?= $f['message'] ?>
    <?= $f['captcha_answer'] ?>
  </div>

  <div class="fl-form-actions">
    <button type="submit" class="fl-submit">Send Message</button>
    <button type="reset" class="fl-btn-secondary">Clear</button>
  </div>
</form>
</div>
