<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 KIM List sign-up form content fragment (Keep In Mind add-on). Presents the
 public form for visitors to register their interest in adopting a fanlisting,
 with name, email, URL, fanlisting selector, password, and CAPTCHA fields.
 Rendered as an embeddable fragment
 via View::renderFragment() from embed/kim-signup.php. Supports custom form
 templates. Its box's id, fl-kim-join, is where a Join KIM link on the same page
 goes (Fanatically's KIM page shows the list, then this form); on such a page
 ($luster_kim_nav = false) a sign-up's confirmation ($confirmation_html: the
 Collective Success Message's HTML, its values escaped by SuccessRenderer) shows
 above the form.
*/

declare(strict_types=1);

use Luster\Core\View;

$b = rtrim(View::e($base_url), '/');

if (isset($form_html) && $form_html !== null) {
    ?>
<div class="fl-embed fl-embed--kim-signup" id="fl-kim-join"><div class="fl-kim">
  <?= $confirmation_html ?? '' ?>
  <?php if (($errors ?? '') !== ''): ?><div class="fl-errors"><?= $errors ?></div><?php endif; ?>
  <?= $form_html ?>
</div></div>
    <?php
    return;
}
?>
<div class="fl-embed fl-embed--kim-signup" id="fl-kim-join"><div class="fl-kim">
    <?= $kim_nav ?? '' ?>
    <?= $confirmation_html ?? '' ?>

    <?php if ($errors !== ''): ?>
      <div class="fl-errors"><?= $errors ?></div>
    <?php endif; ?>

    <h2 class="fl-heading">KIM List &mdash; Sign Up</h2>
    <p class="fl-form-intro">Want to be kept in mind if a listing becomes available for adoption? Sign up below.</p>

    <form class="fl-form fl-form-kim-signup" method="POST" action="<?= View::e($form_action) ?>">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
      <?php if (!empty($form_marker ?? '')): ?><input type="hidden" name="_luster_embed_form" value="<?= View::e($form_marker) ?>"><?php endif; ?>

      <!-- Honeypot — hidden from humans, filled by bots -->
      <?= $guard_fields ?>

      <div class="fl-form-fields">
        <?= $f['name'] ?>
        <?= $f['email'] ?>
        <?= $f['url'] ?>
        <?= $f['fanlisting_id'] ?>
        <?= $f['password'] ?>
        <?= $f['password_confirm'] ?>
        <?= $f['captcha_answer'] ?>
      </div>

      <div class="fl-form-actions">
        <button class="fl-submit fl-btn" type="submit">Sign Up</button>
        <button class="fl-btn-secondary" type="reset">Clear</button>
      </div>
    </form>
</div></div>
