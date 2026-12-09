<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Keep In Mind (KIM) admin cross-listing email composer for selected members.
 Renders the standard composer grid layout for emailing KIM members selected from
 the unified overview (spanning multiple listings). Shows a recipient count summary
 and supports saved template loading.
*/

/**
 * Variables:
 *   $id_email_map    array<int, array{id:int, fanlisting_id:int, name:string, email:string, url:string, added_at:string}>
 *   $listing_map     array<int, Listing>   fanlisting_id => Listing
 *   $listing_types   array<int, string>    fanlisting_id => type word for the preview ("fanlisting", "clique"...)
 *   $recipient_count int
 *   $member_names    array<string, string>   email => name
 *   $from_name       string
 *   $from_email      string
 *   $owner_name      string
 *   $owner_email     string
 *   $site_name       string
 *   $saved_emails    object[]
 *   $return_url      string
 *   $old             array{subject: string, body: string}
 *   $base_url        string
 *   $csrf_token      string
 *   $error           string
 *   $success         string
 */

declare(strict_types=1);

use Luster\Core\View;

$b          = rtrim(View::e($base_url), '/');
$count      = (int) $recipient_count;
$oldSubject = View::e($old['subject'] ?? '');
$oldBody    = htmlspecialchars($old['body'] ?? '', ENT_QUOTES, 'UTF-8');
$returnSafe = View::e($return_url);
?>

<div class="toolbar">
  <a href="<?= $returnSafe ?>" class="link">&larr; Back to Keep In Mind</a>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>

<div class="composer-grid">
  <div class="composer-side">

    <?php if (!empty($saved_emails)): ?>
    <div class="card">
      <div class="card-head">Load Template</div>
      <div class="card-body">
        <div class="select-wrap">
          <select id="es-tpl-select" aria-label="Load template">
            <option value="">&mdash; Select a Template &mdash;</option>
            <?php foreach ($saved_emails as $t): ?>
              <option value="<?= View::e($t->subject) ?>"
                      data-body="<?= htmlspecialchars($t->body, ENT_QUOTES, 'UTF-8') ?>">
                <?= View::e($t->name) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <p class="form-hint">Selecting fills the subject and message fields. You can edit before sending.</p>
        <a href="<?= $b ?>/admin/emails?tab=custom" class="btn btn-tertiary btn-sm btn-block-center">Manage Templates</a>
      </div>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-head">Save as Template</div>
      <div class="card-body">
        <form method="POST" action="<?= $b ?>/admin/new-email-template/save" id="es-save-tpl-form">
          <input type="hidden" name="_csrf"       value="<?= View::e($csrf_token) ?>">
          <input type="hidden" name="referer"     value="<?= View::e($_SERVER['REQUEST_URI'] ?? '') ?>">
          <input type="hidden" name="tpl_subject" id="es-save-subject">
          <input type="hidden" name="tpl_body"    id="es-save-body">
          <div id="es-save-emails"></div>
          <input type="text" name="tpl_name" id="es-save-name" aria-label="Template name"
                 class="form" placeholder="Template name&hellip;" maxlength="150">
          <p class="form-hint">This saves the message as a reusable starting point. It does not send anything.</p>
          <button type="submit" class="btn btn-secondary btn-sm btn-block-center">Save Template</button>
        </form>
      </div>
    </div>


      <div class="filter-panel is-open token-search-wrap">
    <div class="search-field-wrap">
      <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
      <input type="search"
             data-token-search
             class="form"
             placeholder="Search email tokens"
             autocomplete="off"
             aria-label="Search email tokens">
      <button type="button"
              data-token-search-clear
              class="search-clear-btn search-clear-btn--token"
              aria-label="Clear search"
              title="Clear search"><?= View::icon('x', ['aria-hidden' => 'true']) ?></button>
    </div></div>

    <p data-token-search-empty class="form-hint form-hint--spaced" hidden>No tokens found.</p>

    <details class="card chevron" data-token-card>
      <summary class="chevron-head">Available Tokens</summary>
      <div class="chevron-body">
        <table class="et-token-table et-token-table--compact">
          <tbody>
            <tr class="tok-row" tabindex="0" role="button" title="Member's display name"   aria-label="Insert {name}"            data-textarea="es-body" data-token="{name}">           <td class="token-cell" data-desc="Member's display name">   <code>{name}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Member's email address"  aria-label="Insert {email}"           data-textarea="es-body" data-token="{email}">          <td class="token-cell" data-desc="Member's email address">  <code>{email}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Member's website URL"    aria-label="Insert {url}"             data-textarea="es-body" data-token="{url}">            <td class="token-cell" data-desc="Member's website URL">    <code>{url}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Sign-up date"            aria-label="Insert {added_at}"        data-textarea="es-body" data-token="{added_at}">       <td class="token-cell" data-desc="Sign-up date">            <code>{added_at}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Subject or topic"        aria-label="Insert {listing_subject}" data-textarea="es-body" data-token="{listing_subject}"><td class="token-cell" data-desc="Subject or topic">        <code>{listing_subject}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="URL of the listing"      aria-label="Insert {listing_url}"     data-textarea="es-body" data-token="{listing_url}">    <td class="token-cell" data-desc="URL of the listing">      <code>{listing_url}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Collective or site name" aria-label="Insert {site_name}"       data-textarea="es-body" data-token="{site_name}">      <td class="token-cell" data-desc="Collective or site name"> <code>{site_name}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Owner's display name"   aria-label="Insert {owner_name}"      data-textarea="es-body" data-token="{owner_name}">     <td class="token-cell" data-desc="Owner's display name">    <code>{owner_name}</code></td></tr>
            <tr class="tok-row" tabindex="0" role="button" title="Owner's email address"  aria-label="Insert {owner_email}"     data-textarea="es-body" data-token="{owner_email}">    <td class="token-cell" data-desc="Owner's email address">   <code>{owner_email}</code></td></tr>
          </tbody>
        </table>
        <p class="form-hint mt-sm">Listing tokens are substituted per recipient based on their registered listing.</p>
      </div>
    </details>

  </div><!-- /.composer-side -->

  <div class="card card--gradient">
    <form method="POST" action="<?= $b ?>/admin/kim/email-selected" id="es-form">
      <input type="hidden" name="_csrf"    value="<?= View::e($csrf_token) ?>">
      <input type="hidden" name="_return"  value="<?= $returnSafe ?>">
      <div id="es-email-inputs">
        <?php foreach ($id_email_map as $memberId => $memberData): ?>
          <input type="hidden" name="kim_member_ids[]" value="<?= (int) $memberId ?>"
                 data-email="<?= View::e($memberData['email']) ?>">
        <?php endforeach; ?>
      </div>

      <div class="panel-header">
        <div class="panel-header-icon"><?= View::icon('email') ?></div>
        <div class="panel-header-title">Email Selected Keep In Mind Members</div>
        <span class="badge badge-info2 panel-header-badge">
          <span id="es-count-label"><?= $count ?> member<?= $count !== 1 ? 's' : '' ?></span>
        </span>
      </div>

      <div class="composer-block">
        <div class="composer-row">
          <span class="composer-label">From</span>
          <div>
            <?php if ($from_name !== ''): ?>
              <span class="composer-name"><?= View::e($from_name) ?></span>
            <?php endif; ?>
            <span class="composer-email">&lt;<?= View::e($from_email) ?>&gt;</span>
          </div>
        </div>
        <div class="composer-row">
          <span class="composer-label">To</span>
          <div id="es-chip" class="es-chip">
            <?php foreach ($id_email_map as $memberId => $memberData): ?>
              <span class="es-chip-item" data-id="<?= (int) $memberId ?>">
                <?php if ($memberData['name'] !== ''): ?>
                  <strong><?= View::e($memberData['name']) ?></strong>
                  <span>&lt;<?= View::e($memberData['email']) ?>&gt;</span>
                <?php else: ?>
                  <span><?= View::e($memberData['email']) ?></span>
                <?php endif; ?>
                <button type="button" class="es-chip-remove"
                        aria-label="Remove <?= View::e($memberData['email']) ?>"
                        title="Remove recipient">&times;</button>
              </span>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="composer-row">
          <span class="composer-label">Subject</span>
          <div class="flex-fill">
            <input class="subj-input" aria-label="Subject" type="text" name="subject" id="es-subject"
                   maxlength="255" required placeholder="Enter subject&hellip;"
                   value="<?= $oldSubject ?>">
            <p class="form-hint">Tokens work in the subject line too.</p>
          </div>
        </div>
      </div>

      <div>
        <textarea class="email" aria-label="Message" id="es-body" name="body"
                  maxlength="50000" required
                  placeholder="Write your message&hellip;"><?= $oldBody ?></textarea>
      </div>

      <div class="composer-footer">
        <button type="button" class="btn btn-primary" id="es-send-btn">
          <?= View::icon('send') ?>
          Send to <span id="es-send-count"><?= $count ?></span>
          Member<?= $count !== 1 ? 's' : '' ?> &rarr;
        </button>
        <button type="button" class="btn btn-preview" id="es-preview-btn"><?= View::icon('eye-on') ?> Preview</button>
        <button type="button" class="btn btn-ghost js-form-reset">Clear</button>
        <div class="flex-fill"></div>
        <a href="<?= $returnSafe ?>" class="btn btn-ghost">Cancel</a>
      </div>
    </form>
  </div><!-- /.card--gradient -->

</div><!-- /.composer-grid -->

<!-- ──── PREVIEW / CONFIRM MODAL ────────────────────────────────────── -->
<div class="modal-backdrop is-hidden" id="es-preview-modal">
  <div class="modal modal--wide">
    <div class="modal-header">
      <h3 class="modal-title">Email Preview</h3>
      <button type="button" class="modal-close btn btn-quaternary btn-sm" aria-label="Close">&times; Close</button>
    </div>
    <div class="modal-body">
      <div class="composer-block">
        <div class="composer-row">
          <span class="composer-label">From</span>
          <div>
            <span class="composer-name" id="es-preview-from-name"></span>
            <span class="composer-email" id="es-preview-from-email"></span>
          </div>
        </div>
        <div class="composer-row">
          <span class="composer-label">To</span>
          <span class="composer-val" id="es-preview-to"></span>
        </div>
        <div class="composer-row">
          <span class="composer-label">Subject</span>
          <span class="composer-val" id="es-modal-subject"></span>
        </div>
      </div>
      <div id="es-modal-body" class="body-area"></div>
    </div>
    <div id="es-footer-confirm" class="is-hidden">
      <div class="me-confirm-warning"><?= View::icon('caution') ?>This will send to all listed recipients. This action cannot be undone.</div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" id="es-modal-send">
          <?= View::icon('send') ?> Confirm &amp; Send
        </button>
        <button type="button" class="btn btn-quaternary" id="es-modal-cancel">Cancel</button>
      </div>
    </div>
    <div class="modal-footer" id="es-footer-preview">
      <button type="button" class="btn btn-quaternary" id="es-modal-close-preview">Close</button>
    </div>
  </div>
</div>

<?php
  $previewFirstEmail = (string) (array_key_first($member_names) ?? '');
  $previewFirstName  = $previewFirstEmail !== '' ? ($member_names[$previewFirstEmail] ?? '') : '';
  // For preview, use the first recipient's listing if available
  $firstMember = reset($id_email_map);
  $previewListing = $firstMember !== false ? ($listing_map[$firstMember['fanlisting_id']] ?? null) : null;
?>
<div id="es-preview-data"
     data-first-name="<?= View::e($previewFirstName) ?>"
     data-first-email="<?= View::e($previewFirstEmail) ?>"
     data-listing-name="<?= View::e($previewListing?->subject ?? '') ?>"
     data-listing-subject="<?= View::e($previewListing?->subject ?? '') ?>"
     data-listing-url="<?= View::e($previewListing?->url ?? '') ?>"
     data-listing-type="<?= View::e($previewListing !== null ? ($listing_types[$previewListing->id] ?? 'fanlisting') : 'fanlisting') ?>"
     data-site-name="<?= View::e($site_name) ?>"
     data-owner-name="<?= View::e($owner_name) ?>"
     data-owner-email="<?= View::e($owner_email) ?>"
     class="is-hidden"></div>
