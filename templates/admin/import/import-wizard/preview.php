<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import wizard step 4 -- dry-run preview. Shows a read-only summary of what
 the import would do, including row counts, warnings, and connection details,
 before the admin commits to running the actual import.
*/
use Luster\Core\View;
use Luster\Import\ImportPreview;
use Luster\Import\ImportOptions;
use Luster\Import\ImportResult;
use Luster\Import\WhatItReads;
$b   = rtrim(View::e($base_url), '/');
$src = View::e($source);
?>

<div class="import-wizard">

<div class="wizard-steps">
  <div class="wizard-steps-line"></div>
  <div class="wizard-steps-progress wizard-steps-progress--preview"></div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Pick an import source">Source</div>
  </div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Connect or upload data">Connect</div>
  </div>
  <div class="wizard-step-node wizard-step-node--done">
    <div class="wizard-step-bubble"><?= View::icon('check') ?></div>
    <div class="wizard-step-label" data-step-sub="Choose what to import">Options</div>
  </div>
  <div class="wizard-step-node wizard-step-node--active">
    <div class="wizard-step-bubble">4</div>
    <div class="wizard-step-label" data-step-sub="Review the dry run">Preview</div>
  </div>
  <div class="wizard-step-node">
    <div class="wizard-step-bubble">5</div>
    <div class="wizard-step-label" data-step-sub="Results and summary">Done</div>
  </div>
</div>

<?php if (($notice ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($notice) ?></div>
<?php endif; ?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
  <a href="<?= $b ?>/admin/import/<?= $src ?>/options" class="btn btn-secondary">&#8592; Back to Options</a>
<?php elseif ($preview === null): ?>
  <div class="alert alert-error">Luster could not build a preview for this import.</div>
  <a href="<?= $b ?>/admin/import/<?= $src ?>/options" class="btn btn-secondary">&#8592; Back to Options</a>
<?php else: ?>

  <?php
    $importChips = [];
    if ($options->source === 'enthusiast') {
        if ($options->importOwnedListings) $importChips[] = 'Listings';
        if ($options->importMembers)       $importChips[] = 'Members';
        if ($options->importJoined)        $importChips[] = 'Joined';
        if ($options->importCategories)    $importChips[] = 'Categories';
        if ($options->importAffiliates)    $importChips[] = 'Affiliates';
        if ($options->importSettings)      $importChips[] = 'Settings';
        if ($options->importTemplates)     $importChips[] = 'Email Templates';
    } elseif ($options->source === 'listing-admin') {
        if ($options->importListings)   $importChips[] = 'Listings';
        if ($options->importMembers)    $importChips[] = 'Members';
        if ($options->importJoined)     $importChips[] = 'Joined';
        if ($options->importCategories) $importChips[] = 'Categories';
        if ($options->importAffiliates) $importChips[] = 'Affiliates';
        if ($options->importUpdates)    $importChips[] = 'Updates';
        if ($options->importWishlist)   $importChips[] = 'Wishlist';
        if ($options->importKim)        $importChips[] = 'KIM List';
        if ($options->importRules)      $importChips[] = 'Join Rules';
        if ($options->importCodes)      $importChips[] = 'Codes';
    } elseif ($options->source === 'fanupdate') {
        if ($options->importUpdates) $importChips[] = 'Updates';
    } elseif ($options->source === 'bellabuffs') {
        if ($options->bbImportApproved)   $importChips[] = 'Members (approved)';
        if ($options->bbImportPending)    $importChips[] = 'Members (pending)';
        if ($options->bbImportAffiliates) $importChips[] = 'Affiliates';
        if ($options->bbImportCodes)      $importChips[] = 'Codes / Buttons';
    } elseif ($options->source === 'codesort') {
        if ($options->importCodeCategories) $importChips[] = 'Categories';
        if ($options->importCodeSizes)      $importChips[] = 'Sizes';
        if ($options->importCodeDonors)     $importChips[] = 'Donors';
        if ($options->importCodes)          $importChips[] = 'Codes';
    }

    $totalFound  = (int) array_sum(array_column($preview->rows, 'found'));
    $totalImport = $preview->totalToImport();
    $totalSkip   = (int) array_sum(array_column($preview->rows, 'skip'));
    // A row Luster couldn't count has no numbers ("?"), so the totals leave it out.
    $anyUnread   = in_array(true, array_column($preview->rows, 'unread'), true);
    // Rows worked out the way Run will do them (Fanatically) have the result page's
    // four numbers. Run can still find problems only saving shows.
    $anyWalked   = false;
    foreach ($preview->rows as $walkedRow) {
        $anyWalked = $anyWalked || ImportResult::hasFourCounts($walkedRow);
    }
  ?>


  <div class="stats-grid stats-grid-plain">
    <div class="stat-card">
      <div class="stat-header">
        <span class="stat-icon"><?= View::icon('database') ?></span>
        <span class="stat-label">Found</span>
      </div>
      <div class="stat-value"><?= number_format($totalFound) ?></div>
      <div class="stat-pills">
        <?php if ($anyUnread): ?>
          <span class="badge badge-pending">Some counts couldn't be read, see the notes</span>
        <?php else: ?>
          <span class="badge badge-inactive">Rows found in the old data</span>
        <?php endif; ?>
      </div>
    </div>
    <div class="stat-card">
      <div class="stat-header">
        <span class="stat-icon"><?= View::icon('import') ?></span>
        <span class="stat-label">Would Import</span>
      </div>
      <div class="stat-value"><?= number_format($totalImport) ?></div>
      <div class="stat-pills">
        <?php if ($anyUnread): ?>
          <span class="badge badge-pending">Not counting the rows marked ?</span>
        <?php elseif ($totalFound > 0): ?>
          <span class="badge badge-current"><?= number_format(round($totalImport / $totalFound * 100)) ?>% will be added or updated</span>
        <?php else: ?>
          <span class="badge badge-inactive">Nothing to import</span>
        <?php endif; ?>
      </div>
    </div>
    <div class="stat-card">
      <div class="stat-header">
        <span class="stat-icon"><?= View::icon('cancel') ?></span>
        <span class="stat-label">Would Skip</span>
      </div>
      <div class="stat-value"><?= number_format($totalSkip) ?></div>
      <div class="stat-pills">
        <?php if ($anyUnread): ?>
          <span class="badge badge-pending">Not counting the rows marked ?</span>
        <?php elseif ($totalSkip > 0): ?>
          <span class="badge badge-pending">Already in Luster, or see notes</span>
        <?php else: ?>
          <span class="badge badge-current">None</span>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-head">Preview Summary</div>
    <div class="card-body">
    <div class="field-row">
      <div class="field-label">Source</div>
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)">
        <?= View::e($source_name) ?> &mdash; 
        <?php if ($preview->schemaVariant !== ''): ?>
          <code><?= View::e(strtoupper($preview->schemaVariant)) ?></code>
        <?php endif; ?>
      </div>

      <div class="field-label">Connection</div>
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)">
        <?php if ($conn_type === 'SQL dump'): ?>
          SQL dump
        <?php elseif ($conn_host !== ''): ?>
          <?= View::e($conn_host) ?>
          <?php if ($conn_db !== ''): ?>
            <span style="color:var(--text-dim)">&mdash;</span>
            <code><?= View::e($conn_db) ?></code>
          <?php endif; ?>
        <?php else: ?>
          <?= View::e($conn_type) ?>
        <?php endif; ?>
      </div>

      <?php
        // What this import reads: the old database as it is now, or an upload (a copy
        // from when it was made). WhatItReads has the words.
        $readsWords = isset($reads) && is_array($reads)
            ? WhatItReads::describe($reads, (string) ($admin_date_format ?? 'j M Y'), (string) ($admin_time_format ?? 'H:i'))
            : null;
      ?>
      <?php if ($readsWords !== null): ?>
        <div class="field-label">Reads</div>
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)"><?= View::e(ucfirst($readsWords['reads'])) ?></div>
      <?php endif; ?>

      <?php if (!empty($importChips)): ?>
        <div class="field-label">Importing</div>
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)">
          <?php foreach ($importChips as $chip): ?>
            <span class="badge badge-inactive"><?= View::e($chip) ?></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php
        // BellaBuffs can only update its codes. Its members and affiliates are always kept.
        $conflictText = 'Skip existing records';
        if ($options->conflictStrategy === 'overwrite') {
            $conflictText = $options->source === 'bellabuffs'
                ? 'Update matching fan codes. Existing members and affiliates are kept'
                : 'Overwrite existing records';
        }
      ?>
      <div class="field-label">Conflicts</div>
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)"><?= View::e($conflictText) ?></div>

      <div class="field-label">Images</div>
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)">
        <?php if ($options->imageMode === 'zip'): ?>
          Pre-uploaded ZIP
        <?php elseif ($options->imageMode === 'auto'): ?>
          Automatic &mdash; Luster finds them from your <?= View::e($source_name) ?> settings
        <?php else: ?>
          <span class="text-dim">None</span>
        <?php endif; ?>
      </div>

      <?php if ($preview->sameDatabase): ?>
        <div class="field-label">Same database</div>
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.35rem;color:var(--text);font-size:var(--fs-md)">The old member tables are already in Luster's database, so member rows do not need to be copied.</div>
      <?php endif; ?>
    </div>
    <?php if ($readsWords !== null && $readsWords['note'] !== ''): ?>
      <div class="callout callout-info mt-md mb-0">
        <?= View::icon('timer') ?>
        <div><?= View::e($readsWords['note']) ?></div>
      </div>
    <?php endif; ?>
  </div>
      </div>

      <div class="overview-section-divider"></div>


  <div id="js-import-preview-card" class="card card--gradient import-preview-results-card">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('import') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Dry Run Results</div>
        <div class="panel-header-sub">This is a preview only. Nothing has been written yet.</div>
      </div>
    </div>
    

    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th style="min-width:160px">Data Type</th>
            <th>Found</th>
            <th>Would Import</th>
            <th>Would Skip</th>
            <th>Notes</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($preview->rows as $row): ?>
          <?php
            // Split the way the result page splits its numbers, with every one that
            // wouldn't be imported listed (and why) under a button, 50 at most.
            $hasFour   = empty($row['unread']) && ImportResult::hasFourCounts($row);
            $skipItems = $hasFour ? ($row['skipped_items'] ?? []) : [];
            $showItems = array_slice($skipItems, 0, 50);
            $moreItems = count($skipItems) - count($showItems);
            $skipId    = 'preview-skip-' . md5($row['type']);
          ?>
          <tr>
            <td style="font-weight:600"><?= View::e($row['type']) ?></td>
            <?php if (!empty($row['unread'])): ?>
            <td><span class="text-dim">?</span></td>
            <td><span class="text-dim">?</span></td>
            <td><span class="text-dim">?</span></td>
            <?php else: ?>
            <td><?= (int)$row['found']  === 0 ? '<span class="text-dim">' . number_format($row['found'])  . '</span>' : number_format($row['found']) ?></td>
            <td><?= (int)$row['import'] === 0 ? '<span class="text-dim">' . number_format($row['import']) . '</span>' : number_format($row['import']) ?><?php if ($hasFour && (int) $row['import'] > 0): ?><span class="mem-url"><?= number_format((int) $row['created']) ?> new, <?= number_format((int) $row['updated']) ?> updated</span><?php endif; ?></td>
            <td><?= (int)$row['skip']   === 0 ? '<span class="text-dim">' . number_format($row['skip'])   . '</span>' : number_format($row['skip']) ?><?php if ($hasFour && (int) $row['skip'] > 0): ?><span class="mem-url"><?= number_format((int) $row['unchanged']) ?> unchanged, <?= number_format((int) $row['not_imported']) ?> not imported</span><?php endif; ?></td>
            <?php endif; ?>
            <td class="table-cell-notes">
              <?php if ($row['warnings'] !== [] || $skipItems === []): ?>
              <span class="text-muted"><?= implode('<br>', array_map([View::class, 'e'], $row['warnings'])) ?: '&mdash;' ?></span>
              <?php endif; ?>
              <?php if ($skipItems !== []): ?>
                <?php if ($row['warnings'] !== []): ?><br><?php endif; ?>
                <button type="button" class="skip-toggle btn btn-xs btn-quaternary" data-target="<?= View::e($skipId) ?>">
                  View <?= number_format(count($skipItems)) ?> that wouldn't be imported <span class="skip-toggle-arrow">&#9658;</span>
                </button>
              <?php endif; ?>
            </td>
          </tr>
          <?php if ($skipItems !== []): ?>
          <tr class="is-hidden" id="<?= View::e($skipId) ?>">
            <td colspan="5" class="skip-detail-cell">
              <div class="skip-detail-inner">
                <div class="skip-detail-head">
                  Not imported: <?= View::e($row['type']) ?>
                  <?php if ($moreItems > 0): ?>
                    <span style="font-weight:400;text-transform:none;letter-spacing:0">&mdash; Showing <?= count($showItems) ?> of <?= number_format(count($skipItems)) ?></span>
                  <?php endif; ?>
                </div>
                <table class="data-table">
                  <thead>
                    <tr>
                      <th>Item</th>
                      <th>Reason</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($showItems as $si): ?>
                    <tr>
                      <td><?= View::e($si['label']) ?></td>
                      <td class="text-muted"><?= View::e($si['reason']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if ($moreItems > 0): ?>
                    <tr>
                      <td colspan="2" class="text-muted">&hellip; and <?= number_format($moreItems) ?> more.</td>
                    </tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </td>
          </tr>
          <?php endif; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="card-body"><div class="callout callout-warn">
      <?= View::icon('alert') ?>
      <span>Running the import will write <strong><?= number_format($totalImport) ?> record(s)</strong> to Luster<?= $anyUnread ? ', plus whatever is in the rows marked ? (Luster couldn\'t count those)' : '' ?>. The old source files and old database are not modified.<?= $anyWalked ? ' The result can still list problems Luster only finds while saving.' : '' ?></span>
    </div></div>
    <?php
      // Back up Luster first (S3): the kind this import needs, when Luster last made a
      // checked backup of each kind, and whether one counts for Run.
      $bk        = $backup;
      $bkKinds   = ['database' => 'Database only', 'complete' => 'Complete (with uploads)', 'rollback' => 'Update rollback (no uploads)'];
      $bkSize    = static fn(int $bytes): string => $bytes >= 1048576
          ? number_format($bytes / 1048576, 1) . ' MB'
          : number_format(max(1, (int) ceil($bytes / 1024))) . ' KB';
      $bkWhen    = static fn(int $at): string => date((string) ($admin_date_format ?? 'j M Y') . ' ' . (string) ($admin_time_format ?? 'H:i'), $at);
    ?>
    <div class="card-body">
      <div class="section-label">Back Up Luster First</div>
      <div class="update-action-grid">
        <form method="POST" action="<?= $b ?>/admin/import/<?= $src ?>/backup" class="surface update-action-card">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
          <h3><?= $bk['needed'] === 'complete' ? 'Complete Backup' : 'Database Backup' ?></h3>
          <span><?= View::e($bk['why']) ?></span>
          <?php if ($bk['made'] === null): ?>
            <p class="form-hint">Luster couldn't read when it last made a backup.</p>
          <?php elseif ($bk['made'] === []): ?>
            <p class="form-hint">Luster hasn't made a backup yet.</p>
          <?php else: ?>
            <p class="form-hint">Last checked backups Luster made:<br>
              <?php foreach ($bk['made'] as $bkKind => $bkEntry): ?>
                <?= View::e($bkKinds[$bkKind] ?? $bkKind) ?>: <?= View::e($bkWhen($bkEntry['at'])) ?>, <?= View::e($bkSize($bkEntry['bytes'])) ?><br>
              <?php endforeach; ?>
            </p>
          <?php endif; ?>
          <?php if ($bk['outside'] === null): ?>
            <p class="form-hint">Luster couldn't check whether it can read all your tables at one moment, so make the backup while nothing else is changing (nobody joining or updating).</p>
          <?php elseif ($bk['outside'] !== []): ?>
            <p class="form-hint">Some of your tables (<?= View::e(implode(', ', array_slice($bk['outside'], 0, 5))) ?><?= count($bk['outside']) > 5 ? ', and ' . number_format(count($bk['outside']) - 5) . ' more' : '' ?>) aren't InnoDB, as on sites that began on Enthusiast, so Luster can't read them all at one moment: make the backup while nothing else is changing (nobody joining or updating).</p>
          <?php endif; ?>
          <button type="submit" class="btn btn-primary"><?= View::icon('download') ?> Download Backup</button>
        </form>

        <div class="surface update-action-card">
          <h3>To Undo This Import</h3>
          <span>Restore the backup you made before it. That rewinds the whole database to that moment, so anything changed in Luster since is undone too. There's no undo button: Luster can't tell your own changes from the import's.</span>
          <p class="form-hint"><a href="https://luster.nu/backups#recover" target="_blank" rel="noopener noreferrer" class="link">How to restore a Luster backup</a></p>
          <?php if ($bk['counting'] !== null): ?>
            <p class="form-hint"><strong>Ready:</strong> <?= View::e($bkKinds[$bk['counting']['profile']] ?? $bk['counting']['profile']) ?> backup made <?= View::e($bkWhen($bk['counting']['at'])) ?> counts for this import.</p>
          <?php else: ?>
            <p class="form-hint">Run needs a backup of this kind that Luster made in the last 24 hours, or the tick below.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <form id="js-import-run-form" method="POST" action="<?= $b ?>/admin/import/<?= $src ?>/run">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
      <?php if ($preview->memberConfirmation !== null): ?>
      <div class="card-body">
        <input type="hidden" name="member_location_fingerprint" value="<?= View::e($preview->memberConfirmation['fingerprint']) ?>">
        <div class="import-chk">
          <input type="checkbox" name="confirm_member_location" value="1" id="ck-member-location">
          <div class="import-chk-body">
            <label class="import-chk-lbl" for="ck-member-location">These members really are in the database or file I picked (it's a moved copy or a backup).</label>
            <div class="import-chk-sub">These listings say their members are saved somewhere else, so Luster won't touch them unless you tick this. It only covers this one run, and only these listings:</div>
            <ul class="import-chk-sub">
              <?php foreach ($preview->memberConfirmation['listings'] as $listing): ?>
              <li>#<?= (int) $listing['id'] ?> <?= View::e($listing['title']) ?>: table <code><?= View::e($listing['table']) ?></code>, saved as <?= View::e($listing['database'] !== '' ? $listing['database'] : '(no database)') ?> on <?= View::e($listing['server'] !== '' ? $listing['server'] : '(no server)') ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($backup['counting'] === null): ?>
      <div class="card-body">
        <div class="import-chk">
          <input type="checkbox" name="own_backup" value="1" id="ck-own-backup">
          <div class="import-chk-body">
            <label class="import-chk-lbl" for="ck-own-backup">I have my own backup from before this import.</label>
            <div class="import-chk-sub">Or download the backup above first: Run checks for it. The tick only covers this one run.</div>
          </div>
        </div>
      </div>
      <?php endif; ?>
      <div class="composer-footer">
        <a href="<?= $b ?>/admin/import/<?= $src ?>/options" class="btn btn-quaternary">&#8592; Back</a>
        <button type="submit" class="btn btn-primary">Run Import &#8594;</button>
      </div>
    </form>
  </div>

<?php endif; ?>

<div id="js-import-processing" class="import-processing">
  <div class="import-processing-spinner" role="status" aria-label="Importing"></div>
  <div class="import-processing-title">Importing&hellip;</div>
  <div class="import-processing-sub">Do not close or refresh this tab.</div>
  <div class="progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="Import in progress">
    <div class="progress-bar progress-bar--indeterminate"></div>
  </div>
  <p class="import-processing-note">Records are being written to your Luster database. Large imports with many members may take several minutes.</p>
</div>

</div>
