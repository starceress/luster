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

<div class="toolbar">
  <a href="<?= $b ?>/admin/import" class="link">&larr; Back to Import Data Wizard</a>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<form method="POST" action="<?= $b ?>/admin/import/fanatically/templates" enctype="multipart/form-data">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>">

  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('template') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Fanatically Templates</div>
        <div class="panel-header-sub">Upload a ZIP of your Fanatically folder or templates folder. Include any fanlisting folders with custom templates. Preview the files, choose what to import, and match fanlisting templates to your listings in Luster. Nothing is saved until you confirm. You can undo changes through template History or the Emails page.</div>
      </div>
    </div>

    <div class="card-body">
      <div class="section-label">What Gets Imported</div>
      <ul class="star-list">
        <li>Stats, join, update and password reset templates.</li>
        <li>Thank-you messages, saved as each listing’s Success Message.</li>
        <li>Affiliates and codes templates, including collective versions.</li>
        <li>Owned, past, joined and wishlist templates.</li>
        <li>Emails that have a matching template in Luster.</li>
      </ul>
    </div>

    <div class="card-body">
      <div class="section-label">What Needs To be Copied Manually</div>
      <ul class="star-list">
        <li>Members, KIM, adoption, rules and membership deletion pages; style.css; head.php; and unsupported emails, including lostpassword.txt. The membership deletion page needs copying, but its thank-you message is imported.</li>
      </ul>
    </div>

    <div class="card-body">
      <div class="field-row">
        <label class="field-label" for="template_zip">Fanatically ZIP <span class="req">*</span></label>
        <div>
          <label class="file-drop-zone" for="template_zip">
            <input type="file" id="template_zip" name="template_zip" accept=".zip,application/zip">
            <span class="file-drop-icon"><?= View::icon('import') ?></span>
              <strong>Drag &amp; drop or click to browse</strong>
              <span class="form-hint">.ZIP &mdash; max 50 MB and 20,000 files</span>
          </label>
        </div>
      </div>
    </div>

    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Upload &amp; Analyze</button>
      <a href="<?= $b ?>/admin/import" class="btn btn-ghost">Cancel</a>
    </div>
  </div>
</form>
