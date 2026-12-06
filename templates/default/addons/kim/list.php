<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 KIM List overview content fragment (Keep In Mind add-on). Displays all
 fanlistings that have KIM sign-ups, with interest counts per listing and links
 to each fanlisting's subject page. Rendered via View::renderFragment()
 from embed/kim-list.php. Supports custom overview templates.
*/

declare(strict_types=1);

use Luster\Core\View;

$b             = rtrim(View::e($base_url), '/');
$_linkSignup   = isset($link_signup) && $link_signup !== '' ? $link_signup : null;
$_linkListBase = isset($link_list_base) && $link_list_base !== '' ? $link_list_base : null;
?>
<?php if (isset($overview_template_html) && $overview_template_html !== null): ?>
<div class="fl-embed fl-embed--kim-list"><?= $overview_template_html ?></div>
<?php return; ?>
<?php endif; ?>
<div class="fl-embed fl-embed--kim-list"><div class="fl-kim">
  <?= $kim_nav ?? '' ?>

  <h2 class="fl-heading">KIM List</h2>
  <?php if ($_linkSignup !== null): ?>
  <p class="fl-form-intro">Sign up with Join KIM to add your name to a listing's list.</p>
  <?php endif; ?>

  <?php if (empty($fanlistings_with_counts)): ?>
    <p class="fl-empty">No fanlistings with sign-ups yet.</p>
  <?php else: ?>
    <ul class="fl-kim-list">
      <?php foreach ($fanlistings_with_counts as $entry): ?>
        <?php
          /** @var \Luster\Models\Listing $fl */
          $fl    = $entry['listing'];
          $count = (int) $entry['count'];
        ?>
        <li class="fl-kim-item">
          <a href="<?= View::e((string) $entry['kim_url']) ?>">
            <?= View::e($fl->subject) ?>
          </a>
          <?php if ($count === 0): ?>
            <span class="fl-kim-count fl-kim-count--empty">(none yet)</span>
          <?php else: ?>
            <span class="fl-kim-count">(<?= View::e((string) $count) ?> interested)</span>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div></div>
