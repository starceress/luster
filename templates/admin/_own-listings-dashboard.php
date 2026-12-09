<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Dashboard's network warnings for your own listings (OwnListingsWatch), and the
 one-time note pointing at their switch. Included by dashboard.php: needs $b,
 $csrf_token and $own_listings (['warnings' => list<OwnWarning>, 'note' => bool]).
*/
use Luster\Core\View;
?>
<?php
  $_own         = $own_listings ?? ['warnings' => [], 'note' => false];
  $_ownWarnings = $_own['warnings'] ?? [];
  $_ownFmt      = $admin_date_format ?? 'j M Y';
  $_ownDate     = static function (?string $ymd) use ($_ownFmt): string {
      $at = $ymd !== null ? strtotime($ymd) : false;
      if ($at === false) {
          return '';
      }
      return date($_ownFmt, $at);
  };
?>
<?php if (!empty($_ownWarnings)): ?>
<div class="reminder-banner" id="own-listings">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('caution') ?></span>
    <div>
      <?php $_ownListed = count(array_unique(array_map(static fn($w): int => $w->listingId, $_ownWarnings))); ?>
      <span class="reminder-banner-title"><?= $_ownListed === 1 ? 'A network lists one of your listings' :'The networks list ' . $_ownListed . ' of your listings' ?></span>
      <?php foreach ($_ownWarnings as $_ow): ?>
        <?php
          $_owNetwork = $_ow->network === 'tafl' ? 'TAFL' : 'TFL';
          $_owDate    = $_ownDate($_ow->deadline);
          $_owPost    = preg_match('#^https?://#i', $_ow->postUrl) === 1 ? $_ow->postUrl : '';
        ?>
        <div class="reminder-banner-msg">
          <strong><?= View::e($_owNetwork) ?> lists <a href="<?= $b ?>/admin/listings/<?= (int) $_ow->listingId ?>/edit" class="link"><?= View::e($_ow->listingTitle) ?></a>
            <?= $_ow->kind === 'removed' ? 'as removed (open for application)' : 'under &ldquo;' . View::e($_ow->section) . '&rdquo;' ?>.</strong>
          <?php if ($_owDate !== ''): ?>Date given: <?= View::e($_owDate) ?>.<?php endif; ?>
          <?php if (!$_ow->certain): ?>
            <em>It may not be yours: it's under <?= View::e($_ow->contextLabel) ?>, and the same name shows under another category too.</em>
          <?php endif; ?>
          <?php if ($_owPost !== ''): ?>
            <a href="<?= View::e($_owPost) ?>" class="link" target="_blank" rel="noopener noreferrer">See the post</a>
          <?php endif; ?>
          <form method="POST" action="<?= $b ?>/admin/own-listings/dealt-with" class="action-form-inline">
            <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
            <input type="hidden" name="listing_id" value="<?= (int) $_ow->listingId ?>">
            <input type="hidden" name="network" value="<?= View::e($_ow->network) ?>">
            <input type="hidden" name="mention_id" value="<?= (int) $_ow->mentionId ?>">
            <button type="submit" class="btn btn-quaternary btn-sm">Dealt With It</button>
          </form>
          <?php if (!$_ow->certain && $_ow->contextKey !== ''): ?>
            <form method="POST" action="<?= $b ?>/admin/own-listings/not-mine" class="action-form-inline"
                  data-confirm="Ignore <?= View::e($_owNetwork) ?>'s entries under <?= View::e($_ow->contextLabel) ?> for this listing from now on?">
              <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
              <input type="hidden" name="listing_id" value="<?= (int) $_ow->listingId ?>">
              <input type="hidden" name="network" value="<?= View::e($_ow->network) ?>">
              <input type="hidden" name="mention_id" value="<?= (int) $_ow->mentionId ?>">
              <button type="submit" class="btn btn-quaternary btn-sm">Not mine</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <span class="reminder-banner-msg text-muted">Luster matches your listings by subject; no warning doesn't mean the network sees no problem.</span>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($_own['note'])): ?>
<div class="reminder-banner">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('bell') ?></span>
    <div>
      <span class="reminder-banner-title"><strong>New:</strong> Get notified when TFL or TAFL lists one of your listings during their updates.</span>
      <span class="reminder-banner-msg">
        Luster can read the networks' update posts and warn you when one of your listings has been officially listed as overdue, troubled, pending removal, or removed.
        <a href="<?= $b ?>/admin/settings#panel-notifications" class="link">Switch this on in Notifications &rarr;</a>
      </span>
    </div>
  </div>
  <div class="status-inline">
    <form method="POST" action="<?= $b ?>/admin/own-listings/dismiss-note" class="action-form-inline">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
      <button type="submit" class="btn btn-quaternary btn-sm">Dismiss</button>
    </form>
  </div>
</div>
<?php endif; ?>
