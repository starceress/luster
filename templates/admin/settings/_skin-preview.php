<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One small drawing of the admin panel in a given skin and mode, used by the
 skin cards in Settings > Appearance. It's made of empty spans; all of its
 colors come from the skin's own tokens. The wrapper carries data-skin and
 data-theme, and tokens.css treats .skin-pv as a root, so each preview shows
 that skin and mode's real colors whatever skin the page itself is using.
 Expects $previewSlug ('' for Velvet Geode) and $previewMode ('light' or
 'dark') to be set before inclusion.
*/

use Luster\Core\View;

$previewSkinAttr = $previewSlug !== '' ? ' data-skin="' . View::e($previewSlug) . '"' : '';
?>
<span class="skin-pv"<?= $previewSkinAttr ?> data-theme="<?= View::e($previewMode) ?>" aria-hidden="true">
  <span class="skin-pv-frame">
    <span class="skin-pv-side">
      <span class="skin-pv-logo"></span>
      <span class="skin-pv-item skin-pv-item--active"></span>
      <span class="skin-pv-item"></span>
      <span class="skin-pv-label"></span>
      <span class="skin-pv-item"></span>
      <span class="skin-pv-item"></span>
      <span class="skin-pv-item"></span>
    </span>
    <span class="skin-pv-main">
      <span class="skin-pv-top"></span>
      <span class="skin-pv-body">
        <span class="skin-pv-welcome">
          <span class="skin-pv-title"></span>
          <span class="skin-pv-buttons">
            <span class="skin-pv-btn"></span>
            <span class="skin-pv-btn skin-pv-btn--second"></span>
          </span>
          <span class="skin-pv-line"></span>
        </span>
        <span class="skin-pv-stats">
          <span class="skin-pv-stat"></span>
          <span class="skin-pv-stat"></span>
          <span class="skin-pv-stat"></span>
          <span class="skin-pv-stat"></span>
        </span>
        <span class="skin-pv-card">
          <span class="skin-pv-head"></span>
          <span class="skin-pv-rows">
            <span class="skin-pv-row skin-pv-row--link"></span>
            <span class="skin-pv-row"></span>
            <span class="skin-pv-row skin-pv-row--short"></span>
          </span>
        </span>
      </span>
    </span>
  </span>
</span>
