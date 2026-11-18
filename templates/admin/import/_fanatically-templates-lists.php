<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The lists under the Fanatically template import's preview, and on its report:
 templates from folders that aren't matched, files to copy by hand, files
 Fanatically never used where they are, Fanatically's untouched defaults, and
 files Luster couldn't read. Drawn from _fanatically-templates-common.php's
 $byGroup, so each line is in one list only. The report sets $afterImport, since
 it has no folder matches to change: there, a folder is matched by uploading again.

 Last, the addresses in the owner's templates (TemplateAddresses), file by file, with
 what's risky about each, as found at upload: one into the Fanatically folder breaks
 when that install is taken down, and a relative one only works while its page
 stays where it is.
*/
use Luster\Core\View;
use Luster\Import\TemplateRescueGroups;

// The files with addresses in them, in the ZIP's order.
$withAddresses = array_filter($rows, static fn(array $t): bool => (int) ($t['address_count'] ?? 0) > 0);
?>

<?php if (!empty($byGroup[TemplateRescueGroups::WAITING])): ?>
<h2 class="section-heading">Not matched to a listing</h2>
<div class="card card--gradient">
  <div class="card-body">
    <?php if (!empty($afterImport)): ?>
      <p class="form-hint">These come from fanlisting folders that weren't matched to a Luster listing, so they had nowhere to go. Upload the ZIP again and match their folders to import them.</p>
    <?php else: ?>
      <p class="form-hint">These come from fanlisting folders that aren't matched to a Luster listing, so they have nowhere to go yet. Match the folder above to import them.</p>
    <?php endif; ?>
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

<?php if ($withAddresses !== []): ?>
<details class="card chevron">
  <summary class="chevron-head">Addresses in your templates (<?= count($withAddresses) ?> file<?= count($withAddresses) === 1 ? '' : 's' ?>)</summary>
  <div class="chevron-body">
    <p class="form-hint">These are the links, pictures and forms you wrote into your templates. When you take down your old Fanatically install, keep the files these point at, or change the addresses.</p>
    <p class="form-hint"><span class="badge badge-pending">in your Fanatically folder</span> points into the old install, so it stops working when you take that down. <span class="badge badge-inactive">relative</span> has no site in it, so it only works while the page showing it stays where it is.</p>
    <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Source file</th>
          <th>Addresses</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($withAddresses as $t): ?>
        <tr>
          <td>
            <code class="mono-sm"><?= View::e($shortPath((string) $t['source_path'])) ?></code>
            <div class="form-hint"><?= View::e($whereLabel($t)) ?></div>
          </td>
          <td>
            <?php foreach ((array) ($t['addresses'] ?? []) as $address): ?>
              <?php /* Its marks were worked out from all of it, before it was cut short. */ ?>
              <div>
                <code class="mono-sm"><?= View::e((string) ($address['address'] ?? '')) ?></code>
                <?php if (!empty($address['folder'])): ?><span class="badge badge-pending">in your Fanatically folder</span><?php endif; ?>
                <?php if (!empty($address['relative'])): ?><span class="badge badge-inactive">relative</span><?php endif; ?>
              </div>
            <?php endforeach; ?>
            <?php $more = (int) $t['address_count'] - count((array) ($t['addresses'] ?? [])); ?>
            <?php if ($more > 0 && !empty($t['addresses_cut'])): ?>
              <div class="form-hint"><?= count((array) ($t['addresses'] ?? [])) > 0 ? '&hellip;and ' . $more . ' more' : $more . ' address' . ($more === 1 ? '' : 'es') ?>, not listed here because your ZIP has so many. They're in the file itself.</div>
            <?php elseif ($more > 0): ?>
              <div class="form-hint">&hellip;and <?= $more ?> more.</div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
</details>
<?php endif; ?>
