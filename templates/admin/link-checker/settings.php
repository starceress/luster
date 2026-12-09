<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin link checker settings page. Controls default sort order, page size for link
 checker result tables, and optional cron-based automated checking configuration.
*/
declare(strict_types=1);
use Luster\Core\View;
$b = rtrim(View::e($base_url), '/');
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/link-checker" class="link">&larr; Back to Link Checker</a>
</div>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<!-- ── Display Settings ───────────────────────────────────────────────────── -->
<form method="POST" action="<?= $b ?>/admin/link-checker/settings" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">

  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('gear') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Link Checker Settings</div>
        <div class="panel-header-sub">Controls what URL the checker looks for on affiliate pages, and the default sort order and page size for results.</div>
      </div>
    </div>

    <div class="card-body">
      <div class="section-label">Reciprocal Check</div>
      <div class="field-row">
        <label class="field-label" for="lc_reciprocal_url">Reciprocal URL</label>
        <div>
          <?php $_reciprocalUrl = $reciprocal_url !== '' ? $reciprocal_url : $reciprocal_default; ?>
          <input type="url" id="lc_reciprocal_url" name="reciprocal_url" class="form" maxlength="500"
                 value="<?= View::e($_reciprocalUrl) ?>">
          <p class="form-hint">The URL the Link Checker looks for on affiliate pages to confirm they are linking back. It starts as your Website Public URL from <a href="<?= $b ?>/admin/settings#panel-general" class="link">Settings &rsaquo; General</a>, which is where affiliates usually link. Only change it if your affiliate pages link to a different address.</p>
        </div>
      </div>
    </div>

    <div class="card-body">
      <div class="section-label">Display</div>
      <div class="field-row">
        <label class="field-label" for="lc_default_sort">Default Sort</label>
        <div>
          <div class="select-wrap select-auto">
            <select id="lc_default_sort" name="lc_default_sort">
              <option value="name"<?=        $lc_default_sort === 'name'        ? ' selected' : '' ?>>Name</option>
              <option value="link_status"<?= $lc_default_sort === 'link_status' ? ' selected' : '' ?>>Status (OK, Dead&hellip;)</option>
            </select>
          </div>
          <p class="form-hint">The default column used to sort both the Affiliates and Joined Listings tables when no column header has been clicked.</p>
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="lc_per_page">Links Per Page</label>
        <div>
          <input type="number" id="lc_per_page" name="lc_per_page" class="form form--compact"
                 min="5" max="100" value="<?= (int) $lc_per_page ?>">
          <p class="form-hint">How many rows to show per page in the Affiliates and Joined Listings tables. Min 5, max 100. Default 10.</p>
        </div>
      </div>
    </div>

    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Save Settings</button>
      <button type="submit" name="reset_defaults" value="1" class="btn btn-quaternary">Reset to Default</button>
      <button type="reset" class="btn btn-ghost">Clear</button>
      <a href="<?= $b ?>/admin/link-checker" class="btn btn-ghost">Cancel</a>
    </div>
  </div>
</form>

<!-- ── Reset Link Statuses ────────────────────────────────────────────────── -->
<details class="card chevron mt-2xl">
  <summary class="card-head">Reset Link Statuses
    <div class="card-head-sub card-head-sub--note">Clears all stored link check results.</div>
  </summary>
  <div class="card-body">
    <p>Clicking <strong>Reset All Link Statuses</strong> sets all link statuses back to <i>Unchecked</i>, as if the checker had never been run.<br><br>
      <strong>When would you use this?</strong> Mostly when something has changed in bulk — for example, you migrated to a new domain, imported a fresh set of affiliates, debugging purposes, or for starting from a clean slate. Under normal day-to-day use you wouldn't need it at all.</p>
  </div>
  <form method="POST" action="<?= $b ?>/admin/link-checker/reset-all">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
    <input type="hidden" name="return_to" value="<?= View::e($return_to ?? '') ?>" data-return-here>
    <div class="composer-footer">
      <button type="submit" class="btn btn-danger">Reset All Link Statuses</button>
    </div>
  </form>
</details>

<!-- ── Auto Link Check ────────────────────────────────────────────────────── -->
<details class="card chevron mt-2xl" <?= $cron_enabled ? 'open' : '' ?>>
  <summary class="card-head">Auto Link Check
    <div class="card-head-sub card-head-sub--note">For technical users: set up a server cron job to run link checks automatically once per month.</div>
  </summary>
  <form method="POST" action="<?= $b ?>/admin/link-checker/save-cron-settings" class="js-warn-unsaved">
    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
      <?php
        /** @var \Luster\Support\AutoLinkCheckState|null $cron_run */
        $cronLastTs  = $cron_last_run !== '' ? (int) strtotime($cron_last_run) : null;
        $cronRun     = $cron_run ?? null;
        $cronRunning = $cronRun !== null && $cronRun->isRunning();
        // A run part-way says how far it's got, instead of "Due now".
        $cronIsDue   = !$cronRunning && $cronLastTs !== null && ($cronLastTs + 30 * 24 * 3600) <= time();
        $cronCount   = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
      ?>
      <div class="card-body">
        <div class="field-row">
          <label class="field-label">Last Run</label>
          <div>
            <?php if ($cronLastTs === null): ?>N/A
            <?php else: ?>
              <?= View::e(date($admin_date_format, $cronLastTs)) ?>
              <?php if ($cronIsDue): ?>
                &nbsp;<span class="badge badge-redirect">Due now</span>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($cronRunning): ?>
              <p class="form-hint"><?= View::e(
                  ($cron_enabled ? 'In progress: ' : 'Paused: ')
                  . $cronCount($cronRun->affiliatesDone, 'affiliate', 'affiliates') . ' and '
                  . $cronCount($cronRun->joinedDone, 'joined listing', 'joined listings') . ' checked so far. '
                  . ($cron_enabled ? 'It carries on at the next visit to the Cron URL.' : 'It carries on when Auto-Check is switched back on.')
              ) ?></p>
            <?php endif; ?>
          </div>
        </div>
        <div class="field-row">
          <label class="field-label" for="lc-auto-enable">Enable Auto-Check</label>
          <div>
            <label class="toggle-wrap">
              <input type="checkbox" id="lc-auto-enable" name="auto_link_check_enabled"
                     value="1" class="toggle" <?= $cron_enabled ? 'checked' : '' ?>>
              <span class="toggle-label">Run link checks automatically once per month</span>
            </label>
            <p class="form-hint">The script only runs when 30 days have elapsed since the last check.</p>
          </div>
        </div>
        <div class="field-row">
          <label class="field-label">Cron URL</label>
          <div>
            <div class="readonly-field embed-snippet"><?= View::e($cron_url) ?></div>
            <p class="form-hint">Call this URL from your cron manager. Once an hour is best. Once a day works too, a long list just takes longer. Keep the token secret.</p>
          </div>
        </div>
      </div>
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Save Settings</button>
      <button type="submit" name="regenerate_token" value="1" class="btn btn-secondary">Regenerate Token</button>
    </div>
  </form>
</details>
