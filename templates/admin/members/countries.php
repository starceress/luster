<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Members, Clean Up Countries: the listings to look in, the spellings saved in them, and
 the country to change the chosen ones to. Preview is the next page.
*/

use Luster\Core\Countries;
use Luster\Core\View;

$b         = rtrim(View::e($base_url), '/');
$spellings = $found['spellings'];
$all       = count($chosen) === count($listings);
$cols      = ['approved' => 'Approved', 'pending' => 'Pending'] + ($rejected ? ['rejected' => 'Rejected'] : []) + ['requests' => 'Update Requests'];
?>
<div class="page-topbar mb-lg">
  <a href="<?= $b ?>/admin/members" class="link">&larr; Back to Members</a>
</div>

<?php if ($error !== ''): ?>
  <div class="callout callout-err"><?= View::e($error) ?></div>
<?php endif; ?>
<?php foreach ($found['problems'] as $problem): ?>
  <div class="callout callout-warn"><?= View::e($problem) ?> The error log says why.</div>
<?php endforeach; ?>

<?php if ($listings === []): ?>
<div class="card empty">
  <?= View::icon('members', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
  <div><strong>None of your listings have members set up yet.</strong></div>
</div>
<?php return; endif; ?>

<p class="mt-0 mb-lg">Change different spellings of a country, like "UK" and "U.K.", to one country from Luster's list. Nothing changes until you've seen a preview.</p>

<div class="card mb-xl">
  <div class="card-head">1. Choose Listings
    <span class="card-head-sub"><?= $all ? 'All ' . count($listings) : count($chosen) . ' of ' . count($listings) ?> chosen</span>
  </div>
  <form method="GET" action="<?= $b ?>/admin/members/countries" class="card-body" id="country-listings">
    <input type="hidden" name="show" value="1">
    <label class="form-check mb-md">
      <input type="checkbox" id="country-all-listings"<?= $all ? ' checked' : '' ?>>
      <span><strong>All Listings</strong></span>
    </label>
    <div class="country-listing-grid">
      <?php foreach ($listings as $listing): ?>
        <label class="form-check">
          <input type="checkbox" name="listings[]" value="<?= (int) $listing->id ?>"<?= in_array((int) $listing->id, $chosen, true) ? ' checked' : '' ?>>
          <span><?= View::e($listing->subject !== '' ? $listing->subject : $listing->title) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm mt-lg">Show Spellings</button>
  </form>
</div>

<?php if ($spellings === [] && $chosen !== []): ?>
<div class="card empty">
  <div><strong>No members in the listings you chose have a country saved.</strong></div>
</div>
<?php elseif ($spellings !== []): ?>
<form method="POST" action="<?= $b ?>/admin/members/countries/preview">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
  <?php foreach ($chosen as $id): ?>
    <input type="hidden" name="listings[]" value="<?= (int) $id ?>">
  <?php endforeach; ?>

  <div class="card mb-xl">
    <div class="card-head">2. Choose the Spellings to Change
      <span class="card-head-sub"><?= count($spellings) ?> in the listings you chose</span>
    </div>
    <div class="table-wrap">
    <table class="data-table mem-table">
      <thead>
        <tr>
          <th class="table-col-xs"><span class="sr-only">Choose</span></th>
          <th>Saved As</th>
          <?php foreach ($cols as $label): ?><th><?= $label ?></th><?php endforeach; ?>
          <th>Listings</th>
          <th>On Luster's List</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($spellings as $i => $row): ?>
        <?php $spaces = trim($row['country']) !== $row['country']; ?>
        <tr>
          <td class="checkbox-col" data-label=""><input type="checkbox" name="sources[]" id="country-<?= $i ?>" value="<?= bin2hex($row['country']) ?>" aria-label="Change <?= View::e($row['country']) ?>"<?= in_array($row['country'], $sources, true) ? ' checked' : '' ?>></td>
          <td data-label="Saved As"><label for="country-<?= $i ?>"><span class="country-spelling"><?= View::e($row['country']) ?></span><?php if ($spaces): ?> <span class="badge badge-inactive">Extra Space</span><?php endif; ?></label></td>
          <?php foreach ($cols as $key => $label): ?><td data-label="<?= $label ?>"><?= number_format($row[$key]) ?></td><?php endforeach; ?>
          <td data-label="Listings"><?= number_format($row['listings']) ?></td>
          <td data-label="On Luster's List"><span class="badge <?= $row['on_list'] ? 'badge-current' : 'badge-pending' ?>"><?= $row['on_list'] ? 'Yes' : 'No' ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="form-hint card-body mb-0">Each line is exactly what's saved, so "UK", "uk" and "UK " with a space at the end are three lines. Update Requests are changes members asked for that are still waiting for your review.</p>
  </div>

  <div class="card">
    <div class="card-head">3. Choose the Country</div>
    <div class="card-body">
      <label class="field-label" for="country-target">Change Them To</label>
      <div class="select-wrap">
        <select id="country-target" name="target" required>
          <option value="">&mdash; Select Country &mdash;</option>
          <?php foreach (Countries::list() as $country): ?>
            <option value="<?= View::e($country) ?>"<?= $country === $target ? ' selected' : '' ?>><?= View::e($country) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <p class="form-hint">Every member with a spelling you chose gets this country, whether they're approved or not. So does every waiting update request.</p>
    </div>
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Preview Changes</button>
      <?php if ($open): ?>
        <a href="<?= $b ?>/admin/members/countries/preview" class="btn btn-quaternary">Open Your Last Preview</a>
      <?php endif; ?>
    </div>
  </div>
</form>
<?php endif; ?>
