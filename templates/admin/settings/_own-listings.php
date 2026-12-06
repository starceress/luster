<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Settings, Notifications: "Your Listings on TFL and TAFL" (OwnListingsWatch): the
 switch, the listings it can't check, the names it looks for, and Check Now.
 Included inside the notifications form: needs $b, $site_settings and $own_listings
 (SettingsController::ownListingsPanel(), null when the lists can't be read). Sets
 $ownOn for the rest of the panel.
*/
use Luster\Core\View;
?>
          <?php
            // Your listings on TFL and TAFL (OwnListingsWatch): null when the lists can't be read.
            $ownPanel   = $own_listings ?? null;
            $ownOn      = ($site_settings['own_listings_enabled'] ?? '0') === '1';
            $ownChecked = $ownPanel['checked'] ?? [];
            $ownMissing = $ownPanel['unchecked'] ?? [];
            $ownLastTs  = (int) ($site_settings['wishlist_watch_last_success'] ?? '0');
            $ownLast    = $ownLastTs > 0
                ? date($admin_date_format ?? 'j M Y', $ownLastTs) . ' at ' . date($admin_time_format ?? 'H:i', $ownLastTs)
                : 'Not yet';
          ?>
          <div class="card-body">
            <div class="section-label">Your Listings on TFL and TAFL</div>

            <div class="field-row">
              <label class="field-label" for="notif-own-listings">Network Warnings</label>
              <div>
                <label class="toggle-wrap">
                  <input type="hidden" name="own_listings_enabled" value="0">
                  <input type="checkbox" id="notif-own-listings" name="own_listings_enabled" value="1"
                         <?= $ownOn ? 'checked' : '' ?>>
                  <span class="toggle-label">Warn me when TFL or TAFL lists one of my listings as overdue, troubled or removed.</span>
                </label>
                <p class="form-hint">Luster reads the networks' public update posts (on thefanlistings.org and animefanlistings.com) and looks for each listing's subject, written exactly as the network writes it, on the network that approved it. Warnings show on your Dashboard, and new ones are emailed to the listing's own Email, or your Contact Email when it has none. Switching this on doesn't email what the networks already list. No warning doesn't mean the network sees no problem: a subject spelled differently, or a post Luster couldn't read, can't warn you.</p>
                <?php if ($ownPanel !== null && !($ownPanel['ready'] ?? false)): ?>
                  <div class="callout callout-warn mt-sm">This needs the migration step first: open <a href="<?= $b ?>/admin/settings#panel-system" class="link">System &amp; Updates</a> and run it.</div>
                <?php endif; ?>
                <?php if ($ownMissing !== []): ?>
                  <p class="form-hint"><?= count($ownMissing) === 1 ? 'One current listing has' : count($ownMissing) . ' current listings have' ?> no TFL or TAFL network saved, so <?= count($ownMissing) === 1 ? 'it isn\'t' : 'they aren\'t' ?> checked:
                    <?php foreach ($ownMissing as $_omIndex => $_om): ?><?= $_omIndex > 0 ? ', ' : '' ?><a href="<?= $b ?>/admin/listings/<?= (int) $_om['id'] ?>/edit" class="link"><?= View::e($_om['title']) ?></a><?php endforeach; ?>.
                  </p>
                <?php endif; ?>
                <?php if ($ownChecked !== []): ?>
                  <details class="form-details">
                    <summary>The names Luster looks for (<?= count($ownChecked) ?>)</summary>
                    <div class="form-details-body">
                      <p class="form-hint">If a network writes a subject differently, change the listing's subject to match it.</p>
                      <ul>
                        <?php foreach ($ownChecked as $_oc): ?>
                          <li><a href="<?= $b ?>/admin/listings/<?= (int) $_oc->id ?>/edit" class="link"><?= View::e($_oc->title) ?></a>: &ldquo;<?= View::e($_oc->subject) ?>&rdquo; on <?= $_oc->network === 'tafl' ? 'TAFL' : 'TFL' ?></li>
                        <?php endforeach; ?>
                      </ul>
                    </div>
                  </details>
                <?php endif; ?>
              </div>
            </div>

            <?php if ($ownOn): ?>
            <div class="field-row">
              <label class="field-label">Last Checked</label>
              <div>
                <p>Both networks last read: <strong><?= View::e($ownLast) ?></strong></p>
                <button type="button" class="btn btn-quaternary btn-sm" data-submit-form="own-listings-check-form">
                  <?= View::icon('refresh') ?> Check Now
                </button>
                <p class="form-hint">Checks by themselves every 12 hours (or as often as the Wishlist Watcher, when it's on), with your other checks below.</p>
              </div>
            </div>
            <?php endif; ?>
          </div>
