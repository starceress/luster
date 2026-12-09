<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin collective settings page. Provides toggles and configuration for
 site-wide collective features such as the contact form, codes submission,
 affiliate applications, and adoption form settings.
*/

declare(strict_types=1);
use Luster\Core\View;
$b = rtrim(View::e($base_url ?? ''), '/');
$_contactOn   = ($site_settings['collective_contact_enabled'] ?? '1') === '1';
$_affiliateOn = ($site_settings['collective_affiliate_apply_enabled'] ?? '1') === '1';
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/collective" class="link">&larr; Back to Collective</a>
</div>

<?php if (($success ?? '') !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<form method="POST" action="<?= $b ?>/admin/collective/settings" class="js-warn-unsaved">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('general') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Collective Settings</div>
        <div class="panel-header-sub">Turn site-wide collective features on or off, and choose where their messages go.</div>
      </div>
    </div>

    <div class="card-body">
      <div class="section-label">Contact Form</div>

      <p>Turns on the public contact form for your whole collective, including the contact page and the matching embed.</p>

      <div class="field-row">
        <label class="field-label"></label>
        <div>
          <label class="toggle-wrap">
            <input type="checkbox" name="collective_contact_enabled" value="1"
                   data-toggle-row="row-contact-recipient,row-url-contact"
                   <?= $_contactOn ? 'checked' : '' ?>>
            <span class="toggle-label">Enable collective contact form</span>
          </label>
        </div>
      </div>

      <div class="field-row" id="row-contact-recipient"<?= !$_contactOn ? ' style="display:none"' : '' ?>>
        <label class="field-label" for="s-collective-contact-recipient">Recipient email</label>
        <div>
          <input id="s-collective-contact-recipient" type="email"
                 name="collective_contact_recipient" class="form" maxlength="255"
                 placeholder="Defaults to Contact Email"
                 value="<?= View::e($site_settings['collective_contact_recipient'] ?? '') ?>">
          <p class="form-hint">Where collective contact messages are sent. Leave blank to use the Contact Email from General Settings.</p>
        </div>
      </div>

      <div class="field-row" id="row-url-contact"<?= !$_contactOn ? ' style="display:none"' : '' ?>>
        <label class="field-label" for="s-form-url-contact">Contact Form Page</label>
        <div>
          <input id="s-form-url-contact" type="text" name="collective_form_url_contact" class="form" maxlength="200"
                 value="<?= View::e($site_settings['collective_form_url_contact'] ?? '') ?>"
                 placeholder="contact.php">
          <p class="form-hint">The public page on your site hosting the collective contact form. Leave blank to use <code>contact.php</code> under your Website Public URL.</p>
        </div>
      </div>
    </div>

    <div class="card-body">
      <div class="section-label">Affiliate Applications</div>

      <p>Lets other sites apply to affiliate with your whole collective. This is separate from affiliate applications for one specific listing.</p>

      <div class="field-row">
        <label class="field-label"></label>
        <div>
          <label class="toggle-wrap">
            <input type="checkbox" name="collective_affiliate_apply_enabled" value="1"
                   data-toggle-row="row-url-affiliate-apply"
                   <?= $_affiliateOn ? 'checked' : '' ?>>
            <span class="toggle-label">Enable collective affiliate applications</span>
          </label>
        </div>
      </div>

      <div class="field-row" id="row-url-affiliate-apply"<?= !$_affiliateOn ? ' style="display:none"' : '' ?>>
        <label class="field-label" for="s-form-url-affiliate-apply">Affiliate Application Page</label>
        <div>
          <input id="s-form-url-affiliate-apply" type="text" name="collective_form_url_affiliate_apply" class="form" maxlength="200"
                 value="<?= View::e($site_settings['collective_form_url_affiliate_apply'] ?? '') ?>"
                 placeholder="affiliates.php">
          <p class="form-hint">The public page on your site where other sites can apply to affiliate with your collective. Leave blank to use <code>affiliates.php</code> under your Website Public URL.</p>
        </div>
      </div>
    </div>

    <?php
      $_csCollOn = ($site_settings['collective_codes_submit_enabled'] ?? '1') === '1';
    ?>
    <div class="card-body">
      <div class="section-label">Code Donations</div>

      <p>Lets visitors submit fan codes to your collective. This is separate from per-listing code donations.</p>

      <div class="field-row">
        <label class="field-label"></label>
        <div>
          <label class="toggle-wrap">
            <input type="checkbox" name="collective_codes_submit_enabled" value="1"
                   data-toggle-row="row-cs-url"
                   <?= $_csCollOn ? 'checked' : '' ?>>
            <span class="toggle-label">Enable collective code donations</span>
          </label>
        </div>
      </div>

      <div class="field-row" id="row-cs-url"<?= !$_csCollOn ? ' style="display:none"' : '' ?>>
        <label class="field-label" for="s-form-url-codes-submit">Code Submission Page</label>
        <div>
          <input id="s-form-url-codes-submit" type="text" name="collective_form_url_codes_submit" class="form" maxlength="200"
                 value="<?= View::e($site_settings['collective_form_url_codes_submit'] ?? '') ?>"
                 placeholder="codes.php">
          <p class="form-hint">The public page on your site where visitors can donate codes to your collective. Leave blank to use <code>codes.php</code> under your Website Public URL.</p>
        </div>
      </div>
    </div>

    <?php if ($adoption_installed ?? false): ?>
    <div class="card-body" id="collective-adoption-urls">
      <div class="section-label">Adoptions</div>
      <div class="field-row">
        <label class="field-label" for="s-form-url-adopt">Adoption Application Page</label>
        <div>
          <input id="s-form-url-adopt" type="text" name="collective_form_url_adopt" class="form" maxlength="200"
                 value="<?= View::e($site_settings['collective_form_url_adopt'] ?? '') ?>"
                 placeholder="adopt.php">
          <p class="form-hint">The public page on your site hosting the collective adoption application form. Leave blank to use <code>adopt.php</code> under your Website Public URL.</p>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($kim_installed ?? false): ?>
    <div class="card-body" id="collective-kim-urls">
      <div class="section-label">KIM Page URLs</div>
      <p>The public pages on your site hosting the respective KIM pages and forms. Leave blank to use the defaults (<code>kim-join.php</code>, <code>kim-update.php</code>, <code>kim-reset.php</code>, <code>kim.php</code>) under your Website Public URL.</p>

      <div class="field-row">
        <label class="field-label" for="s-kim-url-signup">Sign Up Page</label>
        <div>
          <input id="s-kim-url-signup" type="text" name="kim_url_signup" class="form" maxlength="500"
                 value="<?= View::e($site_settings['kim_url_signup'] ?? '') ?>"
                 placeholder="kim-join.php">
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="s-kim-url-update">Update Info Page</label>
        <div>
          <input id="s-kim-url-update" type="text" name="kim_url_update" class="form" maxlength="500"
                 value="<?= View::e($site_settings['kim_url_update'] ?? '') ?>"
                 placeholder="kim-update.php">
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="s-kim-url-reset">Password Reset Page</label>
        <div>
          <input id="s-kim-url-reset" type="text" name="kim_url_reset" class="form" maxlength="500"
                 value="<?= View::e($site_settings['kim_url_reset'] ?? '') ?>"
                 placeholder="kim-reset.php">
        </div>
      </div>

      <div class="field-row">
        <label class="field-label" for="s-kim-url-list">KIM List Page</label>
        <div>
          <input id="s-kim-url-list" type="text" name="kim_url_list" class="form" maxlength="500"
                 value="<?= View::e($site_settings['kim_url_list'] ?? '') ?>"
                 placeholder="kim.php">
        </div>
      </div>
    </div>
    <?php endif; ?>

    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Save Settings</button>
      <button type="submit" name="reset_defaults" value="1" class="btn btn-quaternary" formnovalidate
              data-confirm-submit="Restore every setting on this page to its default? The page addresses and contact recipient are cleared.">Reset to Default</button>
      <button type="reset" class="btn btn-ghost">Clear</button>
      <a href="<?= $b ?>/admin/collective" class="btn btn-ghost">Cancel</a>
    </div>
  </div>
</form>
