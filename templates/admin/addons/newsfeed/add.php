<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Newsfeed admin add/edit form. Used for creating new entries or editing
 existing ones, for both per-listing and collective contexts. Includes fields for
 title, body, category (with datalist suggestions from existing categories),
 author, and posted-at date.
*/

declare(strict_types=1);

/**
 * @var \Luster\Addons\Newsfeed\NewsfeedEntry|null $update           null when adding
 * @var int|null                                   $fanlisting_id    null for collective
 * @var string[]                                   $known_categories for datalist
 * @var string                                     $back_url         absolute URL
 * @var string                                     $ctx_label        context label for panel
 * @var string                                     $back_label       context label for back link
 * @var bool                                       $is_edit
 * @var string                                     $error
 * @var string                                     $base_url
 * @var string                                     $csrf_token
 * @var string                                     $author
 * @var string                                     $admin_date_format
 * @var string                                     $admin_time_format
 */

use Luster\Core\View;

$b = rtrim(View::e($base_url), '/');

$defaultPostedAt = date('Y-m-d\TH:i');

$editPostedAt = '';
if ($update !== null) {
    $dt = \DateTime::createFromFormat('Y-m-d H:i:s', $update->postedAt)
       ?: \DateTime::createFromFormat('Y-m-d H:i',   $update->postedAt);
    $editPostedAt = $dt ? $dt->format('Y-m-d\TH:i') : $defaultPostedAt;
}

$formAction = $is_edit
    ? $b . '/admin/newsfeed/entry/' . (int) $update->id . '/edit'
    : ($fanlisting_id !== null
        ? $b . '/admin/newsfeed/' . (int) $fanlisting_id . '/add'
        : $b . '/admin/newsfeed/collective/add');

$isCollective = $fanlisting_id === null;

$ctxDisplay = trim((string) ($ctx_label ?? '')) ?: 'Collective';
$backLabel  = trim((string) ($back_label ?? $ctxDisplay)) ?: 'Collective';
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="toolbar">
  <a href="<?= View::e($back_url) ?>" class="link">&larr; Back to <?= View::e($backLabel) ?> News Feed</a>
</div>

<form method="POST" action="<?= View::e($formAction) ?>" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">

<!-- ──── MAIN CARD ────────────────────────────────────────────────────── -->
    <div class="card card--gradient">
      <div class="panel-header">
        <div class="panel-header-icon"><?= View::icon('updates') ?></div>
        <div class="panel-header-meta">
          <div class="panel-header-title"><?= $is_edit ? (trim((string) $update->title) !== '' ? View::e($update->title) : 'Untitled Entry') : 'Post Entry' ?></div>
          <?php if ($is_edit): ?><div class="panel-header-sub">Editing news feed entry</div><?php endif; ?>
        </div>
        <span class="badge badge-info2 panel-header-badge"><?= View::e($ctxDisplay) ?></span>
      </div>

      <div class="card-body">
        <div class="field-row">
          <label class="field-label" for="upd-title">Title <span class="req">*</span></label>
          <div>
            <input type="text" id="upd-title" name="title" class="form"
                   maxlength="255" required
                   value="<?= $is_edit ? View::e($update->title) : '' ?>"
                   placeholder="What's new?">
          </div>
        </div>
        <div class="field-row">
          <label class="field-label" for="upd-posted-at">Date<span class="req">*</span></label>
          <div>
            <input type="datetime-local" id="upd-posted-at" name="posted_at"
                   class="form form--auto" required
                   value="<?= $is_edit ? View::e($editPostedAt) : $defaultPostedAt ?>">
            <p class="form-hint">You can backdate or future-date entries.</p>
          </div>
        </div>
        <div class="field-row">
          <label class="field-label" for="upd-category-input">Category</label>
          <div>
            <input type="hidden" id="upd-category" name="category"
                   value="<?= $is_edit ? View::e($update->category) : '' ?>">
            <div data-tag-hidden="upd-category" data-tag-chips="upd-chips" data-tag-chip-class="badge badge-inactive">
              <input type="text" class="form" id="upd-category-input"
                     placeholder="Add category&hellip;"
                     list="upd-category-list">
            </div>
            <datalist id="upd-category-list">
              <?php foreach ($known_categories as $cat): ?>
                <option value="<?= View::e($cat) ?>">
              <?php endforeach; ?>
            </datalist>
            <p class="form-hint">Press Enter or comma to add. Multiple categories allowed. Start typing to see suggestions.</p>
            <div id="upd-chips" class="stat-pills"></div>
          </div>
        </div>

        <div class="field-group field-group--compact mt-xl">
          <textarea id="upd-body" name="body" class="form" aria-label="Entry"
                    rows="9" required
                    placeholder="Write your entry here&hellip;"><?= $is_edit ? View::e($update->body) : '' ?></textarea>
          <p class="form-hint">A small set of HTML tags is allowed: <code>&lt;b&gt;</code>, <code>&lt;i&gt;</code>, <code>&lt;u&gt;</code>, <code>&lt;s&gt;</code>, <code>&lt;a href="..."&gt;</code>, <code>&lt;img src="..."&gt;</code>, and a few others <span class="ec-setup-help" data-desc="Supported: &lt;b&gt;/&lt;strong&gt;, &lt;i&gt;/&lt;em&gt;, &lt;u&gt;, &lt;s&gt;, &lt;p&gt;, &lt;blockquote&gt;, &lt;br&gt;, &lt;a href=&quot;...&quot;&gt; (opens in a new tab automatically), and &lt;img src=&quot;...&quot;&gt;. All of these accept optional class and title attributes, except &lt;br&gt;, which never keeps any attribute. Attribute values must use double quotes.">?</span>. Use double quotes for attribute values. Anything else is shown as plain text.</p>
        </div>
      </div>

      <div class="card-body">
        <div class="field-row">
          <label class="field-label">Posted by</label>
          <div>
            <span class="field-value"><?= View::e($author ?? ($is_edit ? $update->author : '')) ?></span>
            <p class="form-hint">The admin account posting this entry. Not displayed publicly &mdash; stored for record-keeping only.</p>
          </div>
        </div>
      </div>

      <div class="composer-footer">
        <button type="submit" class="btn btn-primary">
          <?= $is_edit ? 'Save Changes' : 'Post Entry' ?>
        </button>
        <button type="button" class="btn btn-preview" id="upd-preview-btn"><?= View::icon('eye-on') ?> Preview</button>
        <?php if ($is_edit): ?>
          <button type="reset" class="btn btn-quaternary">Reset to Original</button>
        <?php else: ?>
          <button type="reset" class="btn btn-ghost">Clear</button>
        <?php endif; ?>
        <a href="<?= View::e($back_url) ?>" class="btn btn-ghost">Cancel</a>

        <?php if ($is_edit): ?>
          <div class="flex-fill"></div>
          <button type="submit" form="del-newsfeed-entry-form" class="btn btn-danger">Delete</button>
        <?php endif; ?>
      </div>
    </div>

</form>

<?php if ($is_edit): ?>
<!-- Out-of-flow: must stay outside the entry form above -- nested form
     elements are invalid HTML and the inner one gets silently dropped by the
     parser, so the button would submit the entry form instead of deleting. -->
<form id="del-newsfeed-entry-form" method="POST"
      action="<?= $b ?>/admin/newsfeed/entry/<?= (int) $update->id ?>/delete"
      data-del-modal
      data-del-entity="entry"
      data-del-name="<?= View::e($update->title) ?>">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
</form>
<?php endif; ?>

<!-- ──── PREVIEW ─────────────────────────────────────────────────────── -->
<div class="modal-backdrop is-hidden" id="upd-preview-modal"
     data-date-format="<?= View::e($admin_date_format) ?>"
     data-time-format="<?= View::e($admin_time_format) ?>">
  <div class="modal modal--wide">
    <div class="modal-header">
      <h3 class="modal-title">Entry Preview</h3>
      <button type="button" class="modal-close btn btn-quaternary btn-sm" id="upd-preview-close" aria-label="Close">&times; Close</button>
    </div>
    <div class="modal-body">
      <div class="composer-block">
        <div class="composer-row">
          <span class="composer-label">Title</span>
          <span id="upd-preview-title" class="composer-name"></span>
        </div>
        <div class="composer-row">
          <span class="composer-label">Date</span>
          <span id="upd-preview-date" class="composer-val"></span>
        </div>
        <div class="composer-row" id="upd-preview-cats-row">
          <span class="composer-label">Category</span>
          <span id="upd-preview-cats"></span>
        </div>
      </div>
      <div id="upd-preview-body" class="body-area"></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-quaternary" id="upd-preview-close-btn">Close</button>
    </div>
  </div>
</div>
