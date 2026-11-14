<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Fanatically template rescue — step 1. Upload the Fanatically ZIP archive so
 Luster can extract and translate the template files into its own format.
*/
use Luster\Core\View;
$b = rtrim(View::e($base_url), '/');
$csrf = View::e($csrf_token);
?>

<div class="page-topbar">
  <a href="<?= $b ?>/admin/import" class="link">&larr; Back to Import</a>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="card card--gradient">
  <div class="card-body">
    <div class="field-row">
      <label class="field-label">About this tool</label>
      <div>
        <p class="form-hint">Upload a ZIP of your Fanatically folder (or just its templates folder), with your fanlisting folders if they have their own templates. Luster finds the templates wherever they are in the ZIP and tells your changes from Fanatically's own defaults.</p>
        <p class="form-hint">Each template goes where Fanatically used it: a fanlisting folder's to the Luster listing you match the folder to, site-wide page templates to your Global Templates, collective templates to your collective, and emails to your global emails. A listing whose folder had something else (Fanatically's own default, or a file Luster can't bring over) keeps looking the way it did. Everything you tick is saved together, and History (or the Emails page, for emails) can undo it. Anything Luster can't bring over is there to download.</p>
        <p class="form-hint">Supported files: <code>templates/display/*.php</code>, <code>templates/email/*.txt</code>, and each fanlisting folder's own <code>templates/*.php</code>.</p>
      </div>
    </div>
    <div class="field-row">
      <label class="field-label">What gets translated</label>
      <div>
        <ul class="form-hint">
          <li><strong>Stats, collective stats and emails</strong> — translated, and importable when every token in them has an exact Luster match.</li>
          <li><strong>Owned and joined listings, members, join form, update form, affiliates, codes</strong> — preview only (structural differences; download and adapt manually).</li>
        </ul>
      </div>
    </div>
  </div>
</div>

<form method="POST" action="<?= $b ?>/admin/import/fanatically/templates" enctype="multipart/form-data">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>">

  <div class="card card--gradient">
    <div class="card-body">
      <div class="field-row">
        <label class="field-label" for="template_zip">Fanatically ZIP <span class="req">*</span></label>
        <div>
          <label class="file-drop-zone" for="template_zip">
            <input type="file" id="template_zip" name="template_zip" accept=".zip,application/zip">
            <span class="file-drop-zone__label">Choose ZIP file or drag and drop</span>
          </label>
          <p class="form-hint">Max 50 MB and 20,000 files. ZIP must contain Fanatically template files.</p>
        </div>
      </div>
    </div>
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Upload &amp; Analyse</button>
      <a href="<?= $b ?>/admin/import" class="btn btn-ghost">Cancel</a>
    </div>
  </div>
</form>
