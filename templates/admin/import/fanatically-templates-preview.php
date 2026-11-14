<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Fanatically template rescue -- step 2. Shows every template found in the ZIP by
 its path, where it sits (site-wide, a listing's folder, a collective version)
 and whether it's Fanatically's own default or an edit. Importable templates can be
 applied to the collective or a specific listing; the rest can be downloaded for
 copying by hand, and Fanatically's untouched defaults are listed apart.

 Rows are picked and downloaded by their number, and very long paths are shortened
 on the page, so the page stays small however long the ZIP's names are.
*/
use Luster\Core\View;
use Luster\Import\FanaticallyStockTemplates;
use Luster\Import\ZipTemplateReader;

$b    = rtrim(View::e($base_url), '/');
$csrf = View::e($csrf_token);

$importable    = array_filter($rows, fn($t) => $t['importable']);
$stock         = array_filter($rows, fn($t) => !empty($t['stock']));
$previewOnly   = array_filter($rows, fn($t) => !$t['importable'] && empty($t['stock']));
$hasImportable = !empty($importable);

// A long path keeps its start and its file name.
$shortPath = static function(string $path): string {
    return mb_strlen($path) <= 160 ? $path : mb_substr($path, 0, 78) . '...' . mb_substr($path, -78);
};

// The unrecognised tokens kept for a row, and how many there were.
$tokenSummary = static function(array $t): string {
    $count = (int) ($t['unmapped_count'] ?? count((array) ($t['unmapped_tokens'] ?? [])));
    $kept  = (array) ($t['unmapped_tokens'] ?? []);
    return implode(', ', $kept) . ($count > count($kept) ? ' and ' . ($count - count($kept)) . ' more' : '');
};

$labelFor = static function(string $key): string {
    static $map = [
        'stats_template'                => 'Stats',
        'collective_stats_template'     => 'Collective Stats',
        'owned_template'                => 'Owned Listings',
        'joined_template'               => 'Joined Listings',
        'members_template'              => 'Members List',
        'affiliates_section_template'   => 'Affiliates Section',
        'newsfeed_template'             => 'News Feed',
        'codes_template'                => 'Codes',
        'codes_submit_form_template'    => 'Codes Submit Form',
        'join_form_template'            => 'Join Form',
        'affiliate_apply_form_template' => 'Affiliate Apply Form',
        'adopt_form_template'           => 'Adopt Form',
        'contact_form_template'         => 'Contact Form',
        'contact_sent_template'         => 'Contact Sent',
        'update_form_template'          => 'Update Form',
        'reset_form_template'           => 'Reset Form',
        'wishlist_template'             => 'Wishlist',
        'join'                          => 'Email: Join Confirmation',
        'approve'                       => 'Email: Approval',
        'update'                        => 'Email: Update Confirmation',
        'remove'                        => 'Email: Removal',
        'reset'                         => 'Email: Password Reset',
        'notify_join'                   => 'Email: Admin Join Notification',
        'code_approved'                 => 'Email: Code Approved',
    ];
    $key = str_starts_with($key, 'email:') ? substr($key, 6) : $key;
    return $map[$key] ?? str_replace('_', ' ', ucfirst($key));
};

$referenceLabel = static function(?string $reference): string {
    return match ($reference) {
        FanaticallyStockTemplates::IN_ZIP_DEFAULT => 'the default in your ZIP',
        FanaticallyStockTemplates::DEFAULTS_JSON  => 'your defaults.json',
        FanaticallyStockTemplates::LUSTER_LIST    => 'Fanatically 1.2.3\'s default',
        default                                   => 'Fanatically\'s default',
    };
};

// Where a file sits, in the owner's words.
$whereLabel = static function(array $t) use ($shortPath): string {
    return match ($t['level'] ?? '') {
        ZipTemplateReader::LEVEL_LISTING    => 'Listing folder: ' . (($t['folder'] ?? '') === '' ? '(top of the ZIP)' : $shortPath((string) $t['folder'])),
        ZipTemplateReader::LEVEL_COLLECTIVE => 'Collective version of ' . ($t['kind'] ?? ''),
        default                             => 'Site-wide',
    };
};
?>

<div class="page-topbar">
  <a href="<?= $b ?>/admin/import/fanatically/templates" class="link">&larr; Upload another ZIP</a>
</div>

<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<?php if (empty($rows) && empty($rejected)): ?>
  <div class="alert alert-error">No template files were found in the uploaded ZIP.</div>
<?php else: ?>

<div class="card card--gradient">
  <div class="card-body">
    <div class="field-row">
      <label class="field-label">What Luster found</label>
      <div>
        <?php if (($install_root ?? null) === null): ?>
          <p class="form-hint">No Fanatically folder in this ZIP, only fanlisting folders, so Fanatically's site-wide templates count as its defaults.</p>
        <?php else: ?>
          <p class="form-hint">Your Fanatically folder: <code class="mono-sm"><?= View::e($install_root === '' ? '(the top of the ZIP)' : $install_root) ?></code>.</p>
        <?php endif; ?>
        <?php if ((int) ($shipped ?? 0) > 0): ?>
          <p class="form-hint">Your files were compared with the <?= (int) $shipped ?> default<?= (int) $shipped === 1 ? '' : 's' ?> Fanatically ships in the same ZIP, to tell your changes from its own text.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<form method="POST" action="<?= $b ?>/admin/import/fanatically/templates/apply">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>">

  <?php if ($hasImportable): ?>
  <?php
    $hasListingKeys    = !empty(array_filter($importable, fn($t) => ($t['key_scope'] ?? 'listing') === 'listing'));
    $hasCollectiveKeys = !empty(array_filter($importable, fn($t) => ($t['key_scope'] ?? 'listing') === 'collective'));
  ?>
  <div class="card card--gradient">
    <div class="card-body">
      <?php if ($hasListingKeys): ?>
      <div class="field-row">
        <label class="field-label" for="listing_id">Target listing</label>
        <div>
          <div class="select-wrap">
            <select name="listing_id" id="listing_id" class="form">
              <option value="">— choose a listing (required for per-listing &amp; email templates) —</option>
              <?php foreach ($listings as $lst): ?>
                <option value="<?= (int) $lst->id ?>"><?= View::e($lst->subject) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <p class="form-hint">Per-listing and email templates are applied to the selected listing. Leave blank to import collective templates only.</p>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($hasCollectiveKeys): ?>
      <div class="field-row">
        <label class="field-label">Collective templates</label>
        <div>
          <p class="form-hint">Collective templates (collective stats, owned listings, joined listings) are always applied to the collective regardless of the listing chosen above.</p>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($hasImportable): ?>
  <h2 class="section-heading">Templates ready to import</h2>
  <div class="card card--gradient">
    <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th><input type="checkbox" id="select-all-importable" title="Select all"></th>
          <th>Source file</th>
          <th>Luster template</th>
          <th>Saves to</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($importable as $t): ?>
        <tr>
          <td><input type="checkbox" name="selected[]" value="<?= (int) $t['id'] ?>" class="importable-cb"></td>
          <td>
            <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
            <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
            <?php if (($t['state'] ?? '') === FanaticallyStockTemplates::CHANGED && ($t['reference'] ?? '') === FanaticallyStockTemplates::NOT_SHIPPED): ?>
              <span class="badge badge-info" title="Fanatically doesn't ship this file, so it's your own">yours</span>
            <?php elseif (($t['state'] ?? '') === FanaticallyStockTemplates::CHANGED): ?>
              <span class="badge badge-info" title="Differs from <?= View::e($referenceLabel($t['reference'] ?? null)) ?>">changed</span>
            <?php elseif (($t['state'] ?? '') === FanaticallyStockTemplates::DISAGREE): ?>
              <span class="badge badge-pending">can't tell</span>
              <div class="form-hint">It matches <?= View::e($referenceLabel($t['reference'] ?? null)) ?> but not <?= View::e($referenceLabel($t['conflict'] ?? null)) ?>, so Luster can't tell whether you changed it.</div>
            <?php else: ?>
              <span class="badge badge-pending">can't tell</span>
              <div class="form-hint">Luster can't tell whether you changed this.</div>
            <?php endif; ?>
          </td>
          <td><code class="mono-sm"><?= View::e($labelFor($t['target_template_key'] ?? '')) ?></code></td>
          <td>
            <?php if (($t['key_scope'] ?? 'listing') === 'collective'): ?>
              <span class="badge badge-info">Collective</span>
            <?php elseif (str_starts_with($t['target_template_key'] ?? '', 'email:')): ?>
              <span class="badge badge-info">Listing email</span>
            <?php else: ?>
              <span class="badge badge-info">Listing</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ((int) ($t['unmapped_count'] ?? 0) > 0): ?>
              <span class="badge badge-redirect" title="Unmapped tokens: <?= View::e($tokenSummary($t)) ?>">
                <?= (int) $t['unmapped_count'] ?> unmapped
              </span>
            <?php else: ?>
              <span class="badge badge-current">Ready</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($hasImportable): ?>
  <div class="composer-footer">
    <button type="submit" class="btn btn-primary">Import selected</button>
    <a href="<?= $b ?>/admin/import/fanatically/templates" class="btn btn-ghost">Cancel</a>
  </div>
  <?php endif; ?>

</form>

<?php if (!empty($previewOnly)): ?>
<h2 class="section-heading">Copy by hand (download to adapt)</h2>
<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">Luster can't bring these over by itself. Download one to use as a starting point when you write your Luster template.</p>
  </div>
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Source file</th>
        <th>Reason</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($previewOnly as $t): ?>
      <tr>
        <td>
          <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
          <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
        </td>
        <td>
          <?php if ($t['contains_php']): ?>
            <span class="badge badge-error">Contains PHP</span>
          <?php elseif (!empty($t['manual_only_reason'])): ?>
            <span class="badge badge-inactive">Copy by hand</span>
            <p class="form-hint"><?= View::e($t['manual_only_reason']) ?></p>
          <?php elseif ($t['target_template_key'] === null): ?>
            <span class="badge badge-inactive">No matching Luster template</span>
          <?php elseif ($t['unsupported_structure']): ?>
            <span class="badge badge-inactive">Unsupported structure</span>
          <?php else: ?>
            <span class="badge badge-inactive">Preview only</span>
          <?php endif; ?>
          <?php if ((int) ($t['unmapped_count'] ?? 0) > 0): ?>
            &nbsp;<span class="badge badge-redirect" title="<?= View::e($tokenSummary($t)) ?>"><?= (int) $t['unmapped_count'] ?> unmapped tokens</span>
          <?php endif; ?>
        </td>
        <td>
          <a href="<?= $b ?>/admin/import/fanatically/templates/download?id=<?= (int) $t['id'] ?>" class="btn btn-xs btn-ghost">Download</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($stock)): ?>
<details class="card chevron">
  <summary class="chevron-head">Fanatically's own defaults (<?= count($stock) ?>)</summary>
  <div class="chevron-body">
    <p class="form-hint">You didn't change these from Fanatically's own text, so Luster keeps its own defaults for them instead.</p>
    <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Source file</th>
          <th>Same as</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($stock as $t): ?>
        <tr>
          <td>
            <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
            <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
          </td>
          <td><?= View::e($referenceLabel($t['reference'] ?? null)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
</details>
<?php endif; ?>

<?php if (!empty($rejected)): ?>
<h2 class="section-heading">Files Luster couldn't read</h2>
<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">These look like Fanatically templates, but Luster couldn't read them safely. Nothing from them is imported.</p>
  </div>
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Path</th>
        <th>Reason</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rejected as $entry): ?>
      <tr>
        <td><code class="mono-sm"><?= View::e($shortPath((string) ($entry['path'] ?? ''))) ?></code></td>
        <td><?= View::e($entry['reason'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php endif; ?>
