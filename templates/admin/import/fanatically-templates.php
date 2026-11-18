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
        <p class="form-hint">Upload a ZIP of your Fanatically folder (or just its templates folder), with your fanlisting folders if they have their own templates. Luster finds the templates wherever they are in the ZIP and tells your changes from Fanatically's own defaults. Nothing in the ZIP is ever run, PHP included. Every file Luster finds gets a line, and anything it can't bring over is there to download.</p>
        <p class="form-hint">Each template goes where Fanatically used it: a fanlisting folder's to the Luster listing you match the folder to, site-wide page templates to your Global Templates, collective templates to your collective, and emails to your global emails. A listing whose folder had something else (Fanatically's own default, or a file Luster can't bring over) keeps looking the way it did. Everything you tick is saved together, and History (or the Emails page, for emails) can undo it.</p>
        <p class="form-hint">After the import, a report shows what happened to every file, with its downloads, for an hour. One import per upload: to import more, upload the ZIP again.</p>
        <p class="form-hint">Supported files: <code>templates/display/*.php</code> (the <code>collective-</code> versions too), <code>templates/email/*.txt</code>, <code>templates/style.css</code>, and each fanlisting folder's own <code>templates/*.php</code>.</p>
      </div>
    </div>
    <div class="field-row">
      <label class="field-label">What comes over</label>
      <div>
        <ul class="form-hint">
          <li><strong>Comes over:</strong> Stats and collective Stats; the Join, Update and Lost Password forms; your thank-you messages, as each listing's Success Message; the affiliates and codes pages, with their collective versions; the owned, past, joined and wishlist pages; and the emails Luster has.</li>
          <li><strong>Stays to copy by hand:</strong> <code>members.php</code>, the KIM pages, <code>adopt.php</code>, <code>rules.php</code>, <code>delete.php</code>'s page (its thank-you words still come over), <code>lostpassword.txt</code> and the emails Luster has no match for, <code>style.css</code> and <code>head.php</code>.</li>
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
