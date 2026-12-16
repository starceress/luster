<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Additional fields index for a single listing. Shows all custom fields defined for
 the listing (name, label, type, required status) with links to edit each field.
 Fields are read dynamically from the database and are never hardcoded.
*/

declare(strict_types=1);

use Luster\Core\View;

$b  = rtrim(View::e($base_url), '/');
$id = (int) $listing->id;
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/listings/<?= $id ?>" class="link">
    &larr; Back to <?= View::e($listing->title) ?>
  </a>
</div>

<?php if ($success !== ''): ?>
  <div class="alert alert-success" role="status"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-head">Existing Fields</div>
  <?php if (empty($fields)): ?>
    <div class="empty">
      <?= View::icon('tag', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
      <div><strong>No additional fields yet.</strong></div>
      <div>Fields you add or import will show here.</div>
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Label</th>
            <th>Field Name</th>
            <th>Type</th>
            <th>Required</th>
            <th class="actions-col">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($fields as $field): ?>
            <?php $safeName = View::e($field->name); ?>
            <tr>
              <td>
                <?= View::e($field->label) ?>
                <?php if (in_array((string) $field->name, $unsavable_fields ?? [], true)): ?>
                  <span class="badge badge-error badge-inline-sm">Can't save answers</span>
                  <p class="form-hint">Delete this field and add it again under another name.</p>
                <?php endif; ?>
              </td>
              <td>
                <code><?= $safeName ?></code>
                <?php if ($field->sharesABuiltInToken()): ?>
                  <?php
                    // An import can make a field with one of these names. Its member-list
                    // token is {fan_field:...}, because {fan_name} and friends are the member's own.
                    $builtInMeaning = [
                        'name'    => "the member's own name",
                        'url'     => "the member's own website",
                        'country' => "the member's own country",
                        'added'   => 'the date the member joined',
                    ][$field->name];
                  ?>
                  <p class="form-hint">
                    Use <code><?= View::e($field->memberToken()) ?></code> in the Members List template for this field&rsquo;s answer.
                    (<code><?= View::e('{fan_' . $field->name . '}') ?></code> is always <?= View::e($builtInMeaning) ?>.)
                  </p>
                <?php endif; ?>
              </td>
              <td class="text-muted"><?= View::e($field->typeLabel()) ?></td>
              <td>
                <?php if ($field->required): ?>
                  <span class="badge badge-current">Yes</span>
                <?php else: ?>
                  <span class="badge badge-inactive">No</span>
                <?php endif; ?>
              </td>
              <td class="actions-col">
                <a href="<?= $b ?>/admin/listings/<?= $id ?>/fields/<?= urlencode($field->name) ?>/edit"
                   class="btn btn-tertiary btn-sm">Edit</a>

                <form method="POST"
                      action="<?= $b ?>/admin/listings/<?= $id ?>/fields/<?= urlencode($field->name) ?>/delete"
                      class="inline-form-gap"
                      data-del-modal data-del-entity="field"
                      data-del-name="<?= $safeName ?>">
                  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
                  <input type="hidden" name="field_name" value="<?= $safeName ?>">
                  <button type="submit" class="btn btn-danger btn-sm btn-icon" aria-label="Delete" title="Delete"><?= View::icon('delete') ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<form method="POST" action="<?= $b ?>/admin/listings/<?= $id ?>/fields/add" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">

  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('add') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Add Field</div>
        <div class="panel-header-sub">Add an extra question to this listing&rsquo;s join and update forms.</div>
      </div>
    </div>

    <div class="card-body">
      <div class="field-row">
        <label class="field-label" for="af-name">Field Name <span class="req">*</span></label>
        <div>
          <input type="text" class="form" id="af-name" name="name"
                 maxlength="30" pattern="[a-zA-Z0-9_]+"
                 placeholder="e.g. fave_song" required
                 title="Letters, numbers and underscores only">
          <p class="form-hint">Letters, numbers and underscores (instead of spaces) only, up to 30 characters: &ldquo;fav movie&rdquo; becomes <code>fav_movie</code>. (Each field needs its own name that is unique to this listing.)</p>
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="af-label">Label <span class="req">*</span></label>
        <div>
          <input type="text" class="form" id="af-label" name="label"
                 maxlength="100" placeholder="e.g. Favourite Song" required>
          <p class="form-hint">The label members see on the join and update forms.</p>
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="af-type">Type</label>
        <div>
          <div class="select-wrap">
            <select  id="af-type" name="type">
              <option value="text">Text</option>
              <option value="dropdown">Drop Down</option>
              <option value="checkbox">Checkbox</option>
              <option value="radio">Radio Button</option>
            </select>
          </div>
          <p class="form-hint">Choose how members will answer this field.</p>
        </div>
      </div>

      <div id="af-options-row" class="field-row is-hidden">
        <label class="field-label" for="af-options">Options</label>
        <div>
          <textarea class="form" id="af-options" name="options" rows="2"
                    placeholder="e.g. Option A, Option B, Option C"></textarea>
          <p class="form-hint">Write the choices separated by commas, like <code>Red, Blue, Green</code>. (A Checkbox field left blank shows one checkbox.)</p>
        </div>
      </div>

      <div class="field-row">
        <span class="field-label">Required</span>
        <div>
          <div class="flex-row">
            <label class="form-check">
              <input type="radio" name="required" value="1">
              <span class="toggle-label">Yes</span>
            </label>
            <label class="form-check">
              <input type="radio" name="required" value="0" checked>
              <span class="toggle-label">No</span>
            </label>
          </div>
          <p class="form-hint">Choose &ldquo;Yes&rdquo; to make members answer it before the form can be submitted. (Note: TFL and TAFL rules usually don&rsquo;t allow extra required fields.)</p>
        </div>
      </div>
    </div>

    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Add Field</button>
      <button type="button" class="btn btn-ghost js-form-reset">Clear</button>
      <a href="<?= $b ?>/admin/listings/<?= $id ?>" class="btn btn-ghost">Cancel</a>
    </div>
  </div>
</form>
