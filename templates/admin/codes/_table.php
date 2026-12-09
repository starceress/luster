<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Table view of the Current Codes card, shared by Collective Codes and the per-listing
 codes panel (a listing's Codes page and Edit Listing's Codes tab). Rows keep the tile
 view's hooks (.code-card, data-code-status, .code-check, .code-edit-btn), so the status
 tabs, Select all, bulk actions and edit dialogs in admin.js work the same in both views.
 One table, in the tile view's order (by size, then the saved order); reordering stays a
 tile-view job.

 Expects:
   $_tblGroups  the size groups ($code_grouped)
   $_tblUploads the codes uploads URL
   $_tblDonor   fn(object $code): ?array{name: string, url: ?string}
   $_tblCats    fn(object $code): string[], or null when the listing has no categories
                (the Categories column is left out)
*/

declare(strict_types=1);

use Luster\Core\View;

$_tblDateFmt = $admin_date_format ?? 'M j, Y';
?>
<div class="table-wrap codes-table-wrap" data-code-group>
  <table class="data-table mem-table codes-table">
    <thead>
      <tr>
        <th class="checkbox-col"><span class="sr-only">Select</span></th>
        <th>Image</th>
        <th>Size</th>
        <th>Label</th>
        <th>Donor</th>
        <?php if ($_tblCats !== null): ?>
        <th>Categories</th>
        <?php endif; ?>
        <th>Added</th>
        <th class="actions-col"><span class="sr-only">Actions</span></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($_tblGroups as $group): ?>
      <?php foreach ($group['codes'] as $code): ?>
      <?php
        $_tSized = $code->width > 0 && $code->height > 0;
        $_tSize  = $_tSized ? (int) $code->width . '×' . (int) $code->height : '';
        $_tLabel = ($code->name ?? '') !== '' ? (string) $code->name : '';
        $_tName  = $_tLabel !== '' ? $_tLabel : ($_tSized ? 'the ' . $_tSize . ' code' : 'this code');
        $_tDonor = $_tblDonor($code);
        $_tUrl   = $_tDonor !== null && $_tDonor['url'] !== null && preg_match('~^https?://~i', $_tDonor['url']) === 1 ? $_tDonor['url'] : null;
        $_tCats  = $_tblCats !== null ? $_tblCats($code) : [];
        $_tAdded = ($code->createdAt ?? '') !== '' ? strtotime((string) $code->createdAt) : false;
      ?>
      <tr class="code-card" data-code-status="<?= View::e($code->status) ?>" data-code-id="<?= (int) $code->id ?>">
        <td class="checkbox-col">
          <input type="checkbox" form="codes-bulk-form" name="selected[]" value="<?= (int) $code->id ?>" class="code-check" aria-label="Select <?= View::e($_tName) ?>">
        </td>
        <td data-label="Image">
          <img src="<?= View::e($_tblUploads . '/' . $code->filename) ?>" alt="<?= View::e($_tLabel !== '' ? $_tLabel : ($_tSized ? $_tSize . ' code' : 'Code')) ?>"
               class="codes-table-img" loading="lazy"<?= $_tSized ? ' width="' . (int) $code->width . '" height="' . (int) $code->height . '"' : '' ?>>
        </td>
        <td data-label="Size" class="codes-table-size"><?= $_tSized ? View::e($_tSize) : '<span class="text-dim">Unknown</span>' ?></td>
        <td data-label="Label"><?= $_tLabel !== '' ? View::e($_tLabel) : '<span class="text-dim">&mdash;</span>' ?></td>
        <td data-label="Donor">
          <?php if ($_tDonor === null): ?>
            <span class="text-dim">&mdash;</span>
          <?php else: ?>
            <div class="subject-title-stack">
              <span><?= View::e($_tDonor['name']) ?></span>
              <?php if ($_tUrl !== null): ?>
                <a href="<?= View::e($_tUrl) ?>" target="_blank" rel="noopener noreferrer" class="mem-url link"><?= View::e(mb_strimwidth(rtrim((string) preg_replace('~^https?://(www\.)?~i', '', $_tUrl), '/'), 0, 32, '…')) ?></a>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </td>
        <?php if ($_tblCats !== null): ?>
        <td data-label="Categories"><?= $_tCats !== [] ? View::e(implode(', ', $_tCats)) : '<span class="text-dim">&mdash;</span>' ?></td>
        <?php endif; ?>
        <td data-label="Added" class="text-muted codes-table-date"><?= $_tAdded !== false && $_tAdded > 0 ? View::e(date($_tblDateFmt, $_tAdded)) : '<span class="text-dim">&mdash;</span>' ?></td>
        <td class="actions-col" data-label="">
          <div class="actions-row">
            <button type="button" class="btn btn-tertiary btn-xs code-edit-btn" data-dialog="edit-dialog-<?= (int) $code->id ?>" aria-label="Edit <?= View::e($_tName) ?>">Edit</button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
