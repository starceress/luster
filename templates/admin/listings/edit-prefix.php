<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Edit database table prefix page for a single listing. Renames the listing's member
 table (ListingRepo::renameMemberTable() does every check under the member-table
 lock). This is a rarely used maintenance operation.

 Expects $listing, $member_table (name, exists: true/false/null for "couldn't
 check"), $enth_layout, $errors (single messages, shown as alerts), $rename_outcome
 (null, or outcome + lines) and the typed $new_prefix/$confirm. The outcome and the
 warning about the member table are callouts that stay, since admin.js turns every
 .alert into a toast that fades.
*/
use Luster\Core\View;
use Luster\Support\MemberTableRename;
$b       = rtrim(View::e($base_url), '/');
$table   = (string) ($member_table['name'] ?? '');
$exists  = $member_table['exists'] ?? null;
$outcome = $rename_outcome ?? null;
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/listings/<?= (int) $listing->id ?>/edit" class="link">
    &larr; Back to <?= View::e($listing->title) ?>
  </a>
</div>

<?php foreach (($errors ?? []) as $error): ?>
  <div class="alert alert-error"><?= View::e((string) $error) ?></div>
<?php endforeach; ?>

<?php if ($outcome !== null): ?>
  <?php $attention = ($outcome['outcome'] ?? '') === MemberTableRename::NEEDS_ATTENTION; ?>
  <div class="callout <?= $attention ? 'callout-err' : 'callout-warn' ?>" role="status">
    <?= View::icon('alert') ?>
    <div>
      <strong><?= View::e($attention ? "Luster couldn't confirm what happened." : "The table wasn't renamed.") ?></strong>
      <ul class="callout-list">
        <?php foreach (($outcome['lines'] ?? []) as $line): ?>
        <li><?= View::e((string) $line) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
<?php endif; ?>

<?php if ($table === ''): ?>
  <div class="callout callout-err" role="status">
    <?= View::icon('alert') ?>
    <div><strong>Warning:</strong> this listing has no member storage name, so there's no member table to rename.</div>
  </div>
<?php elseif ($exists === false): ?>
  <div class="callout callout-err" role="status">
    <?= View::icon('alert') ?>
    <div><strong>Warning:</strong> the member table <code><?= View::e($table) ?></code> could not be found, so there's nothing to rename.</div>
  </div>
<?php elseif ($exists === null): ?>
  <div class="callout callout-warn" role="status">
    <?= View::icon('alert') ?>
    <div><strong>Warning:</strong> Luster couldn't check whether the member table <code><?= View::e($table) ?></code> is there.</div>
  </div>
<?php endif; ?>

<form method="POST" action="<?= $b ?>/admin/listings/<?= (int) $listing->id ?>/edit-prefix" class="js-warn-unsaved"
      data-del-modal
      data-del-entity="rename_prefix"
      data-del-name="<?= View::e($listing->dbprefix) ?>"
      data-del-context-from="new_prefix">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
  <input type="hidden" name="expected_prefix" value="<?= View::e($listing->dbprefix) ?>">

  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('database') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Rename Member Storage</div>
        <div class="panel-header-sub">Changes the internal name Luster uses for this listing's member records.</div>
      </div>
    </div>

    <div class="card-body">
      <div class="callout callout-err"><?= View::icon('alert') ?>
        <div><strong>High-risk change.</strong> This renames where this listing's members are stored. If anything goes wrong, Luster may not be able to find those members. There is no undo - <b>back up your database before proceeding.</b></div>
    </div>

      <div class="field-row">
        <span class="field-label">Current Prefix</span>
        <div>
          <div class="readonly-field"><?= View::e($listing->dbprefix) ?></div>
          <p class="form-hint">
            The current internal name for this listing's member records.
            <?php if ($enth_layout && $table !== ''): ?>
              Its member table is <code><?= View::e($table) ?></code>.
            <?php endif; ?>
          </p>
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="ep-new-prefix">
          New Prefix <span class="req">*</span>
        </label>
        <div>
          <input id="ep-new-prefix" type="text" name="new_prefix" class="form" pattern="[a-zA-Z0-9_]+" placeholder="e.g. fl_music_" value="<?= View::e($new_prefix ?? '') ?>" required>
          <p class="form-hint">
            Use letters, numbers, and underscores only. Choose a name Luster is not already using.
            <?php if ($enth_layout): ?>
              Luster adds <code>members</code> to the end: <code>fl2_</code> makes the table <code>fl2_members</code>.
            <?php endif; ?>
          </p>
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="ep-confirm">
          Confirm Prefix <span class="req">*</span>
        </label>
        <div>
          <input id="ep-confirm" type="text" name="confirm_prefix" class="form" placeholder="Re-enter new prefix" value="<?= View::e($confirm ?? '') ?>" required>
          <p class="form-hint">Re-enter the new prefix to confirm the change.</p>
        </div>
      </div>
    </div>

    <div class="composer-footer">
      <button type="submit" class="btn btn-danger">Rename Table</button>
      <a href="<?= $b ?>/admin/listings/<?= (int) $listing->id ?>/edit" class="btn btn-ghost">Cancel</a>
    </div>
  </div>
</form>
