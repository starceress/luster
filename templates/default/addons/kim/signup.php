<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 KIM List sign-up form content fragment (Keep In Mind add-on). Presents the
 public form for visitors to register their interest in adopting a fanlisting,
 with name, email, URL, fanlisting selector, password, and CAPTCHA fields.
 Rendered as an embeddable fragment
 via View::renderFragment() from embed/kim-signup.php. Supports custom form
 templates.
*/

declare(strict_types=1);

use Luster\Core\View;

$b = rtrim(View::e($base_url), '/');
$_linkUpdate = ($link_update !== null && $link_update !== '') ? $link_update : null;
$_linkReset  = ($link_reset  !== null && $link_reset  !== '') ? $link_reset  : null;
$_linkList   = ($link_list   !== null && $link_list   !== '') ? $link_list   : null;

if (isset($form_html) && $form_html !== null) {
    ?>
<div class="fl-embed fl-embed--kim-signup"><div class="fl-kim">
  <?php if (($errors ?? '') !== ''): ?><div class="fl-errors"><?= $errors ?></div><?php endif; ?>
  <?= $form_html ?>
</div></div>
    <?php
    return;
}
?>
<div class="fl-embed fl-embed--kim-signup"><div class="fl-kim">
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

    <?php
    $_metaLinks = [];
    if ($_linkUpdate !== null) $_metaLinks[] = '<a href="' . View::e($_linkUpdate) . '">Update your entry</a>';
    if ($_linkReset  !== null) $_metaLinks[] = '<a href="' . View::e($_linkReset)  . '">Forgot your password?</a>';
    if ($_linkList   !== null) $_metaLinks[] = '<a href="' . View::e($_linkList)   . '">View the KIM list</a>';
    ?>
    <?php if (!empty($_metaLinks)): ?>
    <p class="fl-form-links">
      Already signed up? <?= implode(' &middot; ', $_metaLinks) ?>
    </p>
    <?php endif; ?>
</div></div>
