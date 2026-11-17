<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Fanatically template rescue -- step 2. First, which Luster listing each fanlisting
 folder in the ZIP belongs to (saved on its own). Then every place in Luster the
 ZIP's templates can go, one row per place: the owner ticks a file for it, or picks
 one when two of their files could go there. A Global Template's row also lists the
 listings it won't reach, which keep looking the way they did (TemplateRescueScope),
 and it can't be ticked until every folder with its own version has been matched.
 Everything ticked is saved together, or nothing is. The rest is listed below, from
 TemplateRescueGroups: templates from folders that aren't matched, files to copy by
 hand, files Fanatically never used where they are, Fanatically's untouched
 defaults, and files Luster couldn't read.

 Rows are picked and downloaded by their number, and very long paths are shortened
 on the page, so the page stays small however long the ZIP's names are. Each
 download link also names this upload (upload=), never relying on the session's.
*/
use Luster\Core\View;
use Luster\Import\FanaticallyStockTemplates;
use Luster\Import\TemplateRescueGroups;
use Luster\Import\ZipTemplateReader;

$b    = rtrim(View::e($base_url), '/');
$csrf = View::e($csrf_token);
// Every download names this upload, so it still gives this page's files after another ZIP is uploaded.
$download = $b . '/admin/import/fanatically/templates/download?upload=' . View::e($upload ?? '');

// A long path keeps its start and its file name.
$shortPath = static function(string $path): string {
    return mb_strlen($path) <= 160 ? $path : mb_substr($path, 0, 78) . '...' . mb_substr($path, -78);
};

// What a place's Success Message was made from, in words. Its components name
// their files by reference (a row's number, or a place in the files Luster
// couldn't read), so the saved preview doesn't repeat long site-wide paths for
// every folder: the names come from the rows here.
$successMadeOf = static function(array $carrier) use ($rows, $rejected, $shortPath): string {
    $names = [];
    foreach ((array) ($carrier['success']['components'] ?? []) as $c) {
        $ref     = (string) ($c['file'] ?? '');
        $isRef   = preg_match('/^[er]\d+$/', $ref) === 1;
        $file    = !$isRef ? [] : (array) ($ref[0] === 'r' ? ($rejected[(int) substr($ref, 1)] ?? []) : ($rows[(int) substr($ref, 1)] ?? []));
        $path    = $shortPath((string) ($file['source_path'] ?? $file['path'] ?? $ref));
        $where   = ($carrier['level'] ?? '') !== ZipTemplateReader::LEVEL_SITE && ($file['level'] ?? '') === ZipTemplateReader::LEVEL_SITE ? ' (the site-wide one)' : '';
        $names[] = match (true) {
            $isRef && $ref[0] === 'r' => $path . $where . ', which Luster couldn\'t read',
            !empty($c['default'])     => 'Fanatically\'s default ' . $path . $where,
            default                   => 'your ' . $path . $where,
        };
    }
    $last = array_pop($names);

    return $last === null ? '' : 'Made from the thank-you messages in ' . ($names === [] ? $last : implode(', ', $names) . ' and ' . $last) . '.';
};

// What happens to each file, part by part (TemplateRescueGroups). The import form
// lists the parts that can come over somewhere; the lists under it are the rest, by
// group. A file joined into another file's page has a line of its own only where
// that page can't come over ('via': which file's page), or when it was never used.
$byGroup = [];
foreach ($lines as $line) {
    if ($line['dest'] === null) {
        $byGroup[$line['group']][] = $line;
    }
}
// A line's row as it's shown: its part's own fields over the file's. A list page's
// file can carry two pages ('outputs'), and a form page's its place's Success Message.
$lineRow = static function (array $line) use ($rows, $successMadeOf): array {
    $t    = $rows[(int) $line['row']];
    $part = $line['part'];
    if ($part === 'success') {
        return ['dest' => 'success_template', 'success_note' => null, 'made_of' => $successMadeOf($t)] + (array) $t['success'] + $t;
    }
    if ($part !== null && $part !== '') {
        return ['dest' => (string) $part] + (array) $t['outputs'][$part] + $t;
    }
    return $t;
};
// Fanatically's own defaults, each file once (each of a file's pages can be one).
// Only files you didn't change: a changed join.php can still have Fanatically's own
// thank-you words as its Success Message, which says nothing here.
$stock = [];
foreach ($byGroup[TemplateRescueGroups::STOCK] ?? [] as $line) {
    if (!empty($rows[(int) $line['row']]['stock'])) {
        $stock[(int) $line['row']] = $rows[(int) $line['row']];
    }
}
// A place's Success Message is saved under these two keys: a listing's own, and the Global Template.
$successKeys = ['success_template', 'listing_default_success_template'];
$canImport   = ($read_error ?? null) === null;
// A Global Template still waiting for its folders (blocked) isn't offered either.
$offered     = array_filter($destinations, fn($d) => $canImport && $d['fingerprint'] !== null && $d['blocked'] === null);

$listingNames = [];
foreach ($listings as $lst) {
    $listingNames[$lst->id] = $lst->subject !== '' ? $lst->subject : $lst->title;
}

// The unrecognised tokens kept for a row, and how many there were.
$tokenSummary = static function(array $t): string {
    $count = (int) ($t['unmapped_count'] ?? count((array) ($t['unmapped_tokens'] ?? [])));
    $kept  = (array) ($t['unmapped_tokens'] ?? []);
    return implode(', ', $kept) . ($count > count($kept) ? ' and ' . ($count - count($kept)) . ' more' : '');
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
// A file that isn't one of a fanlisting's templates (a copy in Fanatically's own
// templates folder, say) is only said to be in its folder.
$whereLabel = static function(array $t) use ($shortPath): string {
    return match ($t['level'] ?? '') {
        ZipTemplateReader::LEVEL_LISTING    => (!empty($t['known']) ? 'Listing folder: ' : 'Folder: ') . (($t['folder'] ?? '') === '' ? '(top of the ZIP)' : $shortPath((string) $t['folder'])),
        ZipTemplateReader::LEVEL_COLLECTIVE => 'Collective version of ' . ($t['kind'] ?? ''),
        default                             => 'Site-wide',
    };
};
?>

<div class="page-topbar">
  <a href="<?= $b ?>/admin/import/fanatically/templates" class="link">&larr; Upload another ZIP</a>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>
<?php if (!$canImport): ?>
  <div class="alert alert-error"><?= View::e($read_error) ?></div>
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

<?php if (!empty($folders)): ?>
<h2 class="section-heading">Your fanlisting folders</h2>
<form method="POST" action="<?= $b ?>/admin/import/fanatically/templates/folders">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>">
  <?php /* The upload and folder matches this page was drawn from: saving refuses it once they change. */ ?>
  <input type="hidden" name="scope" value="<?= View::e($scope) ?>">
  <div class="card card--gradient">
    <div class="card-body">
      <p class="form-hint">A fanlisting folder's templates go to the Luster listing you pick for it. Luster suggests the listing whose address ends in the folder's name, so check each one. A folder set to "Don't import" brings nothing over, and Luster can't keep its listing's own look when you import a site-wide template.</p>
      <?php if ($folder_picker === 'list'): ?>
        <p class="form-hint">You have a lot of listings, so each folder has a box instead of a menu: start typing a listing's name and pick it from the list, or leave the box empty to not import that folder.</p>
      <?php endif; ?>
      <?php if (!$folders_confirmed): ?>
        <p class="form-hint"><strong>Save the folder matches to import these folders' templates, and any site-wide template a folder has its own version of.</strong></p>
      <?php endif; ?>
      <?php if ((int) $more_folders > 0): ?>
        <p class="form-hint">Luster matches up to <?= (int) $max_folders ?> fanlisting folders from one ZIP, so the templates in the other <?= (int) $more_folders ?> aren't offered. Zip those folders separately to import them.</p>
      <?php endif; ?>
    </div>
    <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Folder in your ZIP</th>
          <th>Luster listing</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($folders as $f): ?>
        <tr>
          <td><code class="mono-sm"><?= View::e($f['folder'] === '' ? '(top of the ZIP)' : $shortPath($f['folder'])) ?></code></td>
          <td>
            <?php if ($folder_picker === 'list'): ?>
              <input type="text" name="listing_name[<?= (int) $f['index'] ?>]" value="<?= View::e($f['choice']) ?>" list="tpl-rescue-listings" class="form" autocomplete="off" aria-label="Luster listing for this folder" placeholder="Don't import">
            <?php else: ?>
            <div class="select-wrap">
              <select name="listing[<?= (int) $f['index'] ?>]" class="form" aria-label="Luster listing for this folder">
                <option value="0">Don't import</option>
                <?php foreach ($listingNames as $id => $name): ?>
                  <option value="<?= (int) $id ?>"<?= (int) $f['listing_id'] === (int) $id ? ' selected' : '' ?>><?= View::e($name) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php if ($folder_picker === 'list'): ?>
      <datalist id="tpl-rescue-listings">
        <?php foreach ($listing_choices as $choice): ?>
          <option value="<?= View::e($choice) ?>"></option>
        <?php endforeach; ?>
      </datalist>
    <?php endif; ?>
  </div>
  <div class="composer-footer">
    <button type="submit" class="btn btn-secondary">Save folder matches</button>
  </div>
</form>
<?php endif; ?>

<?php if (!empty($destinations)): ?>
<form method="POST" action="<?= $b ?>/admin/import/fanatically/templates/apply">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>">
  <?php /* The upload and folder matches this page was drawn from: the import refuses it once they change. */ ?>
  <input type="hidden" name="scope" value="<?= View::e($scope) ?>">

  <h2 class="section-heading">Templates ready to import</h2>
  <div class="card card--gradient">
    <div class="card-body">
      <p class="form-hint">Each row is one place in Luster. Tick the ones to bring over, and where two of your files could go to the same place, pick one. Everything you tick is saved together, or nothing is.</p>
    </div>
    <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th><?php if ($offered !== []): ?><input type="checkbox" id="select-all-importable" title="Select all"><?php endif; ?></th>
          <th>Saves to</th>
          <th>From your ZIP</th>
          <th>Now in Luster</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($destinations as $d): ?>
        <?php
          $offer  = isset($offered[$d['id']]);
          $choose = $offer && count($d['candidates']) > 1;
        ?>
        <tr>
          <td>
            <?php if ($offer): ?>
              <input type="hidden" name="expect[<?= View::e($d['id']) ?>]" value="<?= View::e($d['fingerprint']) ?>">
              <?php foreach ($d['pins'] as $pin): ?>
                <input type="hidden" name="expect[<?= View::e($pin['expect_id']) ?>]" value="<?= View::e($pin['fingerprint']) ?>">
              <?php endforeach; ?>
              <?php if (!$choose): ?>
                <input type="checkbox" name="pick[<?= View::e($d['id']) ?>]" value="<?= (int) $d['candidates'][0] ?>" class="importable-cb" aria-label="Import <?= View::e($d['label']) ?>">
              <?php endif; ?>
            <?php endif; ?>
          </td>
          <td>
            <strong><?= View::e($d['label']) ?></strong>
            <?php if ($d['blocked'] !== null): ?>
              <p class="form-hint"><strong><?= View::e($d['blocked']) ?></strong></p>
            <?php endif; ?>
            <?php foreach ($d['notes'] as $note): ?>
              <p class="form-hint"><?= View::e($note) ?></p>
            <?php endforeach; ?>
            <?php foreach ($d['pins'] as $pin): ?>
              <p class="form-hint"><?= View::e($pin['note']) ?></p>
            <?php endforeach; ?>
          </td>
          <td>
            <?php foreach ($d['candidates'] as $rowId): ?>
              <?php
                // A list page's file: what's shown is this page's output, plus the file's own notes.
                $t        = $rows[$rowId];
                $destPart = '';
                if (isset($t['outputs'][$d['key']])) {
                    $out      = $t['outputs'][$d['key']];
                    $t        = ['notes' => array_merge((array) ($out['notes'] ?? []), (array) ($t['notes'] ?? []))] + $out + $t;
                    $destPart = '&amp;dest=' . View::e($d['key']);
                } elseif (in_array($d['key'], $successKeys, true) && isset($t['success'])) {
                    // A place's Success Message: its own words and notes, none of what the
                    // file's form page took out or left out.
                    $t        = ['taken_out' => [], 'taken_out_count' => 0, 'left_out' => [], 'comments_removed' => false, 'added' => [], 'success_note' => null, 'made_of' => $successMadeOf($t)]
                        + (array) $t['success'] + $t;
                    $destPart = '&amp;dest=success_template';
                }
              ?>
              <div class="tpl-rescue-choice">
                <?php if ($choose): ?>
                  <label class="radio-label">
                    <input type="radio" name="pick[<?= View::e($d['id']) ?>]" value="<?= (int) $rowId ?>">
                    <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
                  </label>
                <?php else: ?>
                  <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
                <?php endif; ?>
                <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
                <?php if (isset($same_rows[$rowId][$d['key']])): ?>
                  <div class="form-hint">Comes out the same as the site-wide one. If you import both, this is only saved where the listing already has a template of its own.</div>
                <?php endif; ?>
                <?php if (!empty($t['comments_removed'])): ?>
                  <div class="form-hint">Comments removed (Fanatically never showed them).</div>
                <?php endif; ?>
                <?php if (!empty($t['left_out'])): ?>
                  <div class="form-hint">Leaves out what Luster can't show: <?= View::e(implode(', ', (array) $t['left_out'])) ?>.</div>
                <?php endif; ?>
                <?php foreach ((array) ($t['taken_out'] ?? []) as $piece): ?>
                  <div class="form-hint">Takes out <?= View::e((string) ($piece['label'] ?? '')) ?>, because Luster shows thank-you messages in its Success Message: &ldquo;<?= View::e((string) ($piece['words'] ?? '')) ?>&rdquo;</div>
                <?php endforeach; ?>
                <?php if ((int) ($t['taken_out_count'] ?? 0) > count((array) ($t['taken_out'] ?? []))): ?>
                  <div class="form-hint">&hellip;and <?= (int) $t['taken_out_count'] - count((array) ($t['taken_out'] ?? [])) ?> more like it.</div>
                <?php endif; ?>
                <?php if (!empty($t['success_note'])): ?>
                  <div class="form-hint"><?= View::e((string) $t['success_note']) ?></div>
                <?php endif; ?>
                <?php foreach ((array) ($t['moments'] ?? []) as $moment): ?>
                  <div class="form-hint"><?= View::e((string) ($moment['label'] ?? '')) ?>: &ldquo;<?= View::e((string) ($moment['words'] ?? '')) ?>&rdquo;</div>
                <?php endforeach; ?>
                <?php foreach ((array) ($t['notes'] ?? []) as $note): ?>
                  <div class="form-hint"><?= View::e((string) $note) ?></div>
                <?php endforeach; ?>
                <?php foreach ((array) ($t['added'] ?? []) as $words): ?>
                  <div class="form-hint">Luster adds this, so they can set a password: &ldquo;<?= View::e((string) $words) ?>&rdquo; With no Reset page to link to, it's left out when the email is sent.</div>
                <?php endforeach; ?>
                <?php if (!empty($t['made_of'])): ?>
                  <div class="form-hint"><?= View::e((string) $t['made_of']) ?></div>
                <?php endif; ?>
                <?php if (($t['state'] ?? '') === FanaticallyStockTemplates::UNCHANGED): ?>
                  <span class="badge badge-pending" title="You didn't change this file; the page comes over because of the other part">default</span>
                <?php elseif (($t['state'] ?? '') === FanaticallyStockTemplates::CHANGED && ($t['reference'] ?? '') === FanaticallyStockTemplates::NOT_SHIPPED): ?>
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
                <?php if ((int) ($t['unmapped_count'] ?? 0) > 0): ?>
                  <span class="badge badge-redirect" title="Unmapped tokens: <?= View::e($tokenSummary($t)) ?>"><?= (int) $t['unmapped_count'] ?> unmapped</span>
                <?php endif; ?>
                <?php if (!$offer): ?>
                  <a href="<?= $download ?>&amp;id=<?= (int) $rowId ?><?= $destPart ?>" class="btn btn-xs btn-ghost">Download</a>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
            <?php if ($choose): ?>
              <label class="radio-label tpl-rescue-choice">
                <input type="radio" name="pick[<?= View::e($d['id']) ?>]" value="" checked> Don't import
              </label>
            <?php endif; ?>
          </td>
          <td>
            <?php if (!$d['replaces']): ?>
              Nothing saved here yet
            <?php elseif ($d['type'] === 'email'): ?>
              Your own email. Importing replaces its words, and the Emails page can undo it.
            <?php else: ?>
              Your own template. Importing replaces it, and its History keeps the old one.
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>

  <?php if ($offered !== []): ?>
  <div class="composer-footer">
    <button type="submit" class="btn btn-primary">Import selected</button>
    <a href="<?= $b ?>/admin/import/fanatically/templates" class="btn btn-ghost">Cancel</a>
  </div>
  <?php endif; ?>
</form>
<?php endif; ?>

<?php if (!empty($byGroup[TemplateRescueGroups::WAITING])): ?>
<h2 class="section-heading">Not matched to a listing</h2>
<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">These come from fanlisting folders that aren't matched to a Luster listing, so they have nowhere to go yet. Match the folder above to import them.</p>
  </div>
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Source file</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($byGroup[TemplateRescueGroups::WAITING] as $line): ?>
      <?php $t = $lineRow($line); ?>
      <tr>
        <td>
          <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
          <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
          <?php if (($t['dest'] ?? null) === 'success_template'): ?>
            <div class="form-hint">Its place's Success Message (the thank-you messages after a form is sent).</div>
          <?php endif; ?>
        </td>
        <td>
          <a href="<?= $download ?>&amp;id=<?= (int) $line['row'] ?><?= isset($t['dest']) ? '&amp;dest=' . View::e($t['dest']) : '' ?>" class="btn btn-xs btn-ghost">Download</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($byGroup[TemplateRescueGroups::COPY])): ?>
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
    <?php foreach ($byGroup[TemplateRescueGroups::COPY] as $line): ?>
      <?php
        $t        = $lineRow($line);
        // A joined file's line: for one page that draws it and can't come over, either
        // a row's part, or a page Luster couldn't read, which might draw it.
        $via      = $line['via'];
        $viaRow   = $via === null || $via['row'] === null ? null : $rows[(int) $via['row']];
        $viaPart  = $viaRow === null ? [] : TemplateRescueGroups::part($viaRow, (string) $via['part']);
        $viaPage  = $via === null ? '' : (string) ($page_names[(string) $via['part']] ?? 'page');
      ?>
      <tr>
        <td>
          <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
          <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
          <?php if ($viaRow !== null): ?>
            <div class="form-hint">Part of your <?= View::e($viaPage) ?> in <?= View::e($shortPath((string) $viaRow['source_path'])) ?>, which can't come over<?= match (true) {
                !empty($viaPart['manual_only_reason']) => ': ' . View::e((string) $viaPart['manual_only_reason']),
                !empty($viaPart['contains_php'])       => ': it has PHP in it.',
                default                                => '.',
            } ?></div>
          <?php elseif ($via !== null): ?>
            <div class="form-hint">Your <?= View::e($viaPage) ?> in <?= View::e($shortPath((string) ($rejected[(int) $via['rejected']]['path'] ?? ''))) ?> may use it, but Luster couldn't read that page.</div>
          <?php endif; ?>
          <?php if (($t['dest'] ?? null) === 'success_template'): ?>
            <div class="form-hint">Its place's Success Message (the thank-you messages after a form is sent).</div>
          <?php endif; ?>
          <?php if (!empty($t['made_of']) && $via === null): ?>
            <div class="form-hint"><?= View::e((string) $t['made_of']) ?></div>
          <?php endif; ?>
          <?php if (!empty($t['success_note'])): ?>
            <div class="form-hint"><?= View::e((string) $t['success_note']) ?></div>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($via !== null): ?>
            <span class="badge badge-inactive">Copy by hand</span>
          <?php elseif (!empty($t['contains_php'])): ?>
            <span class="badge badge-error">Contains PHP</span>
          <?php elseif (!empty($t['manual_only_reason'])): ?>
            <span class="badge badge-inactive">Copy by hand</span>
            <p class="form-hint"><?= View::e($t['manual_only_reason']) ?></p>
          <?php elseif (($t['target_template_key'] ?? null) === null): ?>
            <span class="badge badge-inactive">No matching Luster template</span>
          <?php elseif (!empty($t['unsupported_structure'])): ?>
            <span class="badge badge-inactive">Unsupported structure</span>
          <?php else: ?>
            <span class="badge badge-inactive">Preview only</span>
          <?php endif; ?>
          <?php if ((int) ($t['unmapped_count'] ?? 0) > 0): ?>
            &nbsp;<span class="badge badge-redirect" title="<?= View::e($tokenSummary($t)) ?>"><?= (int) $t['unmapped_count'] ?> unmapped tokens</span>
          <?php endif; ?>
        </td>
        <td>
          <a href="<?= $download ?>&amp;id=<?= (int) $line['row'] ?><?= isset($t['dest']) ? '&amp;dest=' . View::e($t['dest']) : '' ?>" class="btn btn-xs btn-ghost">Download</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($byGroup[TemplateRescueGroups::UNUSED])): ?>
<h2 class="section-heading">Fanatically didn't use these</h2>
<div class="card card--gradient">
  <div class="card-body">
    <p class="form-hint">Fanatically never showed these files where they are, so there's nothing to bring over or copy. They're listed so nothing in your ZIP goes unmentioned.</p>
  </div>
  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Source file</th>
        <th>Why</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($byGroup[TemplateRescueGroups::UNUSED] as $line): ?>
      <?php if ($line['rejected'] !== null): ?>
        <?php $entry = $rejected[(int) $line['rejected']]; ?>
        <tr>
          <td><code class="mono-sm"><?= View::e($shortPath((string) ($entry['path'] ?? ''))) ?></code></td>
          <td>
            <?= View::e((string) ($entry['note'] ?? 'Fanatically never used this file where it is.')) ?>
            <div class="form-hint">Luster couldn't read it either: <?= View::e((string) ($entry['reason'] ?? '')) ?></div>
          </td>
          <td></td>
        </tr>
      <?php else: ?>
        <?php $t = $rows[(int) $line['row']]; ?>
        <tr>
          <td>
            <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
            <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
          </td>
          <td><?= View::e((string) ($t['manual_only_reason'] ?? 'No page it\'s part of ever drew it, so it doesn\'t change anything.')) ?></td>
          <td>
            <a href="<?= $download ?>&amp;id=<?= (int) $line['row'] ?>" class="btn btn-xs btn-ghost">Download</a>
          </td>
        </tr>
      <?php endif; ?>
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

<?php if (!empty($byGroup[TemplateRescueGroups::UNREADABLE])): ?>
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
    <?php foreach ($byGroup[TemplateRescueGroups::UNREADABLE] as $line): ?>
      <?php $entry = $rejected[(int) $line['rejected']]; ?>
      <tr>
        <td><code class="mono-sm"><?= View::e($shortPath((string) ($entry['path'] ?? ''))) ?></code></td>
        <td><?= View::e($entry['reason'] ?? '') ?> It's still in your ZIP.</td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php endif; ?>
