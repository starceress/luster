<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin joined listings display settings page. Controls how joined
 listings are grouped and paginated in the admin table, including display
 mode and items-per-page configuration.
*/
declare(strict_types=1);
use Luster\Core\View;
$b = rtrim(View::e($base_url), '/');
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/joined" class="link">&larr; Back to Joined Listings</a>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<form method="POST" action="<?= $b ?>/admin/joined/settings" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

  <div class="card card--gradient">

    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('gear') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Display Settings</div>
        <div class="panel-header-sub">Controls how joined listings are grouped and paginated in the admin table.</div>
      </div>
    </div>

    <div class="card-body">
      <div class="section-label">Display Preferences</div>

      <!-- Sort order -->
      <div class="field-row">
        <label class="field-label" for="display_mode">Sort Listings By</label>
        <div>
          <div class="select-wrap">
            <select id="display_mode" name="display_mode" >
              <option value="all"<?=      ($display_mode ?? 'all') === 'all'      ? ' selected' : '' ?>>Show All</option>
              <option value="network"<?=  ($display_mode ?? 'all') === 'network'  ? ' selected' : '' ?>>Group by Network</option>
              <option value="category"<?= ($display_mode ?? 'all') === 'category' ? ' selected' : '' ?>>Group by Category</option>
              <option value="status"<?=   ($display_mode ?? 'all') === 'status'   ? ' selected' : '' ?>>Group by Status</option>
            </select>
          </div>
          <p class="form-hint">Choose how the joined listings table is grouped in the admin view.</p>
        </div>
      </div>

      <!-- Per page -->
      <div class="field-row">
        <label class="field-label" for="per_page">Joined Listings Per Page</label>
        <div>
          <input type="number" id="per_page" name="per_page" class="form form--compact"
                 min="5" max="50"
                 value="<?= (int) ($per_page ?? 10) ?>">
          <p class="form-hint">How many joined listings to show per page in the table view. Min 5, max 50. Default 10.</p>
        </div>
      </div>

    </div><!-- /.card-body -->

    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Save Settings</button>
      <button type="submit" name="reset_defaults" value="1" class="btn btn-quaternary">Reset to Default</button>
      <button type="reset" class="btn btn-ghost">Clear</button>
      <a href="<?= $b ?>/admin/joined" class="btn btn-ghost">Cancel</a>
    </div>

  </div><!-- /.card.field-card -->
</form>
