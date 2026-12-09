<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin unified emails page. Combines email template editing, bulk member email
 composition, and saved template management into a single tabbed interface. The
 templates tab shows per-listing and global email templates with token
 reference; the bulk tab provides a composer for sending mass emails.
*/

declare(strict_types=1);

use Luster\Controllers\Admin\EmailPasswordController;
use Luster\Core\View;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\EmailPasswordReminder;

$b = rtrim(View::e($base_url), '/');

//  Email Templates tab helpers 
$typeLabels = [
    EmailTemplateRepo::TYPE_JOIN               => 'Join Confirmation',
    EmailTemplateRepo::TYPE_APPROVE            => 'Membership Approved',
    EmailTemplateRepo::TYPE_UPDATE             => 'Update Confirmation',
    EmailTemplateRepo::TYPE_REMOVE             => 'Removal Confirmation',
    EmailTemplateRepo::TYPE_RESET              => 'Password Reset',
    EmailTemplateRepo::TYPE_NOTIFY_JOIN        => 'Admin - New Member Notification',
    EmailTemplateRepo::TYPE_NOTIFY_UPDATE      => 'Admin - Member Update Notification',
    EmailTemplateRepo::TYPE_NOTIFY_CODE        => 'Admin - Code Donation Notification',
    EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE  => 'Admin - KIM Update Notification',
    EmailTemplateRepo::TYPE_NOTIFY_COLL_UPDATE => 'Admin - Collective Update Notification',
    EmailTemplateRepo::TYPE_AFFILIATE_APPLIED  => 'Affiliate Application Notification',
    EmailTemplateRepo::TYPE_AFFILIATE_APPROVED => 'Affiliate Approved',
    EmailTemplateRepo::TYPE_AFFILIATE_REJECTED => 'Affiliate Rejected',
    EmailTemplateRepo::TYPE_CODE_APPROVED      => 'Code Donation Approved',
    EmailTemplateRepo::TYPE_ADOPTION_APPLIED   => 'Admin - Adoption Application',
    EmailTemplateRepo::TYPE_ADOPTION_APPROVED  => 'Adoption Application Approved',
    EmailTemplateRepo::TYPE_ADOPTION_REJECTED  => 'Adoption Application Rejected',
    EmailTemplateRepo::TYPE_KIM_SIGNUP         => 'KIM Sign-Up Confirmation',
    EmailTemplateRepo::TYPE_KIM_APPLIED        => 'Admin - KIM List Sign-Up',
    EmailTemplateRepo::TYPE_KIM_APPROVED       => 'KIM Sign-Up Approved',
    EmailTemplateRepo::TYPE_KIM_UPDATE         => 'KIM Entry Updated',
    EmailTemplateRepo::TYPE_KIM_RESET          => 'KIM Password Reset',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE  => 'Collective Membership Update',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM => 'Collective Update Confirmation',
];

$navLabels = [
    EmailTemplateRepo::TYPE_JOIN               => 'Join',
    EmailTemplateRepo::TYPE_APPROVE            => 'Approved',
    EmailTemplateRepo::TYPE_UPDATE             => 'Update',
    EmailTemplateRepo::TYPE_REMOVE             => 'Remove',
    EmailTemplateRepo::TYPE_RESET              => 'Password Reset',
    EmailTemplateRepo::TYPE_NOTIFY_JOIN        => 'Admin Notify',
    EmailTemplateRepo::TYPE_NOTIFY_UPDATE      => 'Admin Update Notify',
    EmailTemplateRepo::TYPE_NOTIFY_CODE        => 'Admin Code Notify',
    EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE  => 'Admin KIM Update Notify',
    EmailTemplateRepo::TYPE_NOTIFY_COLL_UPDATE => 'Admin Collective Update Notify',
    EmailTemplateRepo::TYPE_AFFILIATE_APPLIED  => 'Affiliate Applied',
    EmailTemplateRepo::TYPE_AFFILIATE_APPROVED => 'Affiliate Approved',
    EmailTemplateRepo::TYPE_AFFILIATE_REJECTED => 'Affiliate Rejected',
    EmailTemplateRepo::TYPE_CODE_APPROVED      => 'Code Approved',
    EmailTemplateRepo::TYPE_ADOPTION_APPLIED   => 'Adoption Applied',
    EmailTemplateRepo::TYPE_ADOPTION_APPROVED  => 'Adoption Approved',
    EmailTemplateRepo::TYPE_ADOPTION_REJECTED  => 'Adoption Rejected',
    EmailTemplateRepo::TYPE_KIM_SIGNUP         => 'KIM Sign-Up',
    EmailTemplateRepo::TYPE_KIM_APPLIED        => 'KIM Applied',
    EmailTemplateRepo::TYPE_KIM_APPROVED       => 'KIM Approved',
    EmailTemplateRepo::TYPE_KIM_UPDATE         => 'KIM Updated',
    EmailTemplateRepo::TYPE_KIM_RESET          => 'KIM Reset',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE  => 'Collective Update Membership',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM => 'Collective Update Confirmation',
];

$typeHints = [
    EmailTemplateRepo::TYPE_JOIN               => 'Sent to the fan after they successfully join.',
    EmailTemplateRepo::TYPE_APPROVE            => 'Sent to a fan after you approve their pending membership.',
    EmailTemplateRepo::TYPE_UPDATE             => 'Sent to a fan after their member details are updated.',
    EmailTemplateRepo::TYPE_REMOVE             => 'Sent to a fan after their membership is removed.',
    EmailTemplateRepo::TYPE_RESET              => 'Sent when a fan asks for a password reset. Keep {reset_url} in this email.',
    EmailTemplateRepo::TYPE_NOTIFY_JOIN        => "Sent to the listing's Email when a new fan joins, or to your Contact Email if the listing has none.",
    EmailTemplateRepo::TYPE_NOTIFY_UPDATE      => "Sent to the listing's Email when a fan uses the update form, or to your Contact Email if the listing has none.",
    EmailTemplateRepo::TYPE_NOTIFY_CODE        => "Sent when someone donates a code: to the listing's Email, or to your Contact Email if the listing has none or it's the collective's form.",
    EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE  => "Sent when a KIM member changes or removes an entry: to each listing's Email, or to your Contact Email if it has none. Each address gets one email.",
    EmailTemplateRepo::TYPE_NOTIFY_COLL_UPDATE => "Sent when a fan uses the collective update form: to each listing's Email, or to your Contact Email if it has none. Each address gets one email.",
    EmailTemplateRepo::TYPE_AFFILIATE_APPLIED  => 'Sent to the listing admin when a new affiliate application arrives.',
    EmailTemplateRepo::TYPE_AFFILIATE_APPROVED => 'Sent to the affiliate applicant after you approve them.',
    EmailTemplateRepo::TYPE_AFFILIATE_REJECTED => 'Sent to the affiliate applicant after you reject them.',
    EmailTemplateRepo::TYPE_CODE_APPROVED      => 'Sent to the code donor after their submitted code is approved.',
    EmailTemplateRepo::TYPE_ADOPTION_APPLIED   => 'Sent to the listing admin when someone submits an adoption application.',
    EmailTemplateRepo::TYPE_ADOPTION_APPROVED  => 'Sent to the applicant after you approve their adoption application.',
    EmailTemplateRepo::TYPE_ADOPTION_REJECTED  => 'Sent to the applicant after you reject their adoption application.',
    EmailTemplateRepo::TYPE_KIM_SIGNUP         => 'Sent to the KIM member right after they sign up. Always include {reset_url} so they can set their password.',
    EmailTemplateRepo::TYPE_KIM_APPLIED        => 'Sent to the listing admin when someone signs up to the KIM List.',
    EmailTemplateRepo::TYPE_KIM_APPROVED       => 'Sent to the KIM member after you approve their sign-up.',
    EmailTemplateRepo::TYPE_KIM_UPDATE         => 'Sent to the KIM member after their entry details are updated.',
    EmailTemplateRepo::TYPE_KIM_RESET          => 'Sent when a KIM member requests a password reset. Keep {reset_url} in this email.',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE  => 'Sent when a fan requests a secure link to update their info across every {site_name} listing they belong to. Keep {verify_url} in this email.',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM => 'Sent after a fan successfully applies changes across one or more listings via the collective update form. Keep {membership_list} in this email.',
];

$allTokenDesc = [
    '{fan_name}'        => "The fan or donor's name",
    '{fan_email}'       => "The fan or donor's email address",
    '{fan_url}'         => "The fan or donor's website link, if they gave one",
    '{fan_country}'     => "Fan's country",
    '{fan_password}'    => "Not recommended. Puts the fan's password in the email, where it stays. Only filled in on the join email",
    '{reset_url}'       => "The secure link the fan clicks to set a new password",
    '{listing_title}'    => "The listing's display name",
    '{listing_subject}' => "What the listing is about",
    '{listing_subject_or_title}' => "What the listing is about, or its display name when it has no subject",
    '{listing_type}'    => "Type of listing (fanlisting, clique, etc.; listing for Other)",
    '{listing_url}'     => "The listing's website link",
    '{listing_email}'   => "The listing's own Email, or your Contact Email if the listing has none",
    '{changes}'         => "What the fan changed, one thing per line. Passwords only ever say \"changed\"",
    '{join_url}'   => "Direct link to the join form",
    '{update_url}' => "Direct link to the update form",
    '{site_name}'       => "Your collective or site name",
    '{site_url}'        => "Your collective or site URL",
    '{owner_name}'      => "Your owner/admin name",
    '{owner_email}'     => "Your owner/admin email address",
    '{admin_url}'       => "A link to the admin page where this is waiting for you",
    '{aff_name}'           => "Affiliate applicant's site name",
    '{aff_url}'            => "Affiliate applicant's site link",
    '{aff_email}'          => "Affiliate applicant's email address",
    '{aff_message}'        => "Affiliate applicant's message, if they wrote one",
    '{applicant_name}'     => "Adoption applicant's name",
    '{applicant_email}'    => "Adoption applicant's email address",
    '{applicant_url}'      => "Adoption applicant's website link, if provided",
    '{applicant_message}'  => "Adoption applicant's message, if they wrote one",
    '{kim_name}'           => "KIM member's name",
    '{kim_email}'          => "KIM member's email address",
    '{kim_url}'            => "KIM member's website link",
    '{kim_password}'       => "Not recommended. Puts the KIM member's password in the email, where it stays. Only filled in on the sign-up email",
    '{kim_update_url}'     => "Link to the KIM update form",
    '{verify_url}'         => "The secure, single-use link the fan clicks to update their info",
    '{membership_list}'    => "Bullet list of the listings this email is registered for, one per line as \"- Title (Subject)\"",
];

$commonTokens = ['{fan_name}', '{fan_email}', '{fan_url}', '{fan_country}', '{listing_title}', '{listing_subject}', '{listing_subject_or_title}', '{listing_type}', '{listing_url}', '{listing_email}', '{join_url}', '{update_url}', '{site_name}', '{site_url}', '{owner_name}', '{owner_email}'];
$typeTokens   = array_fill_keys(EmailTemplateRepo::TYPES, $commonTokens);
$typeTokens[EmailTemplateRepo::TYPE_JOIN] = array_merge($commonTokens, ['{reset_url}', '{fan_password}']);
$typeTokens[EmailTemplateRepo::TYPE_APPROVE] = array_merge($commonTokens, ['{reset_url}']);
$typeTokens[EmailTemplateRepo::TYPE_RESET] = array_merge(
    ['{fan_name}', '{fan_email}', '{reset_url}'],
    array_slice($commonTokens, 2)
);
$affiliateTokens = ['{aff_name}', '{aff_url}', '{aff_email}', '{aff_message}', '{listing_title}', '{listing_subject}', '{listing_type}', '{listing_url}', '{site_name}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_AFFILIATE_APPLIED]  = $affiliateTokens;
$typeTokens[EmailTemplateRepo::TYPE_AFFILIATE_APPROVED] = $affiliateTokens;
$typeTokens[EmailTemplateRepo::TYPE_AFFILIATE_REJECTED] = $affiliateTokens;
$typeTokens[EmailTemplateRepo::TYPE_CODE_APPROVED] = ['{fan_name}', '{fan_email}', '{fan_url}', '{listing_title}', '{listing_subject}', '{listing_subject_or_title}', '{listing_type}', '{listing_url}', '{listing_email}', '{site_name}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_NOTIFY_CODE] = $typeTokens[EmailTemplateRepo::TYPE_CODE_APPROVED];
$adoptionTokens = ['{applicant_name}', '{applicant_email}', '{applicant_url}', '{applicant_message}', '{listing_title}', '{listing_subject}', '{listing_type}', '{listing_url}', '{site_name}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_ADOPTION_APPLIED]   = $adoptionTokens;
$typeTokens[EmailTemplateRepo::TYPE_ADOPTION_APPROVED]  = $adoptionTokens;
$typeTokens[EmailTemplateRepo::TYPE_ADOPTION_REJECTED]  = $adoptionTokens;
$kimTokens = ['{kim_name}', '{kim_email}', '{kim_url}', '{kim_update_url}', '{listing_title}', '{listing_subject}', '{listing_subject_or_title}', '{listing_type}', '{listing_url}', '{site_name}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_KIM_SIGNUP]   = array_merge(['{reset_url}'], $kimTokens, ['{kim_password}']);
$typeTokens[EmailTemplateRepo::TYPE_KIM_APPLIED]  = $kimTokens;
$typeTokens[EmailTemplateRepo::TYPE_KIM_APPROVED] = array_merge(['{reset_url}'], $kimTokens);
$typeTokens[EmailTemplateRepo::TYPE_KIM_UPDATE]   = $kimTokens;
$kimResetTokens = ['{kim_name}', '{kim_email}', '{kim_url}', '{kim_update_url}', '{listing_title}', '{listing_url}', '{site_name}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_KIM_RESET]    = array_merge(['{reset_url}'], $kimResetTokens);
$typeTokens[EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE] = ['{verify_url}', '{membership_list}', '{site_name}', '{site_url}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_NOTIFY_UPDATE] = array_merge($commonTokens, ['{changes}']);
$typeTokens[EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE] = ['{kim_name}', '{kim_email}', '{kim_url}', '{changes}', '{site_name}', '{site_url}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_NOTIFY_COLL_UPDATE] = ['{fan_name}', '{fan_email}', '{changes}', '{site_name}', '{site_url}', '{owner_name}', '{owner_email}'];
$typeTokens[EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM] = ['{membership_list}', '{site_name}', '{site_url}', '{owner_name}', '{owner_email}'];
// The notices that link to where the thing is waiting (OwnerNotice).
foreach ([EmailTemplateRepo::TYPE_NOTIFY_JOIN, EmailTemplateRepo::TYPE_NOTIFY_UPDATE, EmailTemplateRepo::TYPE_NOTIFY_CODE, EmailTemplateRepo::TYPE_AFFILIATE_APPLIED, EmailTemplateRepo::TYPE_KIM_APPLIED] as $_noticeType) {
    $typeTokens[$_noticeType][] = '{admin_url}';
}

$typeExtraHints = [
    EmailTemplateRepo::TYPE_JOIN  => 'Include {reset_url} so fans can reset their password later. {fan_password} still works, but it isn\'t recommended, because an emailed password stays in someone\'s inbox.',
    EmailTemplateRepo::TYPE_APPROVE => '{reset_url} is a link the fan can use once, for 3 days, to set or change their password. It goes to the Password Reset page in the Form URLs on the listing\'s Website Setup tab, or the one in Owned Settings, or reset.php next to the listing if both are blank. If Luster can\'t build a full reset-page address, there\'s no link, and Luster\'s own sentence offering it is left out of the email, even one you\'ve changed.',
    EmailTemplateRepo::TYPE_RESET => 'This email needs {reset_url}. Without it, the fan will not have a password reset link to click.',
    EmailTemplateRepo::TYPE_AFFILIATE_APPLIED => 'Affiliate emails use {aff_*} tokens instead of {fan_*} tokens because the person is applying with a website, not joining as a member.',
    EmailTemplateRepo::TYPE_AFFILIATE_APPROVED => 'Affiliate emails use {aff_*} tokens instead of {fan_*} tokens because the person is applying with a website, not joining as a member.',
    EmailTemplateRepo::TYPE_AFFILIATE_REJECTED => 'Affiliate emails use {aff_*} tokens instead of {fan_*} tokens because the person is applying with a website, not joining as a member.',
    EmailTemplateRepo::TYPE_CODE_APPROVED => 'Code donor emails use the fan tokens for donor details: {fan_name}, {fan_email}, and {fan_url}. There are no separate code-image tokens in this email.',
    EmailTemplateRepo::TYPE_ADOPTION_APPLIED  => 'Adoption emails use {applicant_*} tokens instead of {fan_*} tokens. This notification goes to the listing admin email when an application arrives.',
    EmailTemplateRepo::TYPE_ADOPTION_APPROVED => 'Adoption emails use {applicant_*} tokens instead of {fan_*} tokens. This email is sent to the applicant when you approve their application.',
    EmailTemplateRepo::TYPE_ADOPTION_REJECTED => 'Adoption emails use {applicant_*} tokens instead of {fan_*} tokens. This email is sent to the applicant when you reject their application.',
    EmailTemplateRepo::TYPE_KIM_SIGNUP   => 'KIM emails use {kim_*} tokens. This email is sent to the fan who just signed up. Include {reset_url} so they can reset their password later. {kim_password} still works, but it isn\'t recommended, because an emailed password stays in someone\'s inbox.',
    EmailTemplateRepo::TYPE_KIM_APPLIED  => 'KIM emails use {kim_*} tokens instead of {fan_*} tokens. This notification goes to the listing admin email when someone signs up to the KIM List.',
    EmailTemplateRepo::TYPE_KIM_APPROVED => 'KIM emails use {kim_*} tokens instead of {fan_*} tokens. This email is sent to the KIM member when you approve their sign-up. {reset_url} is a link they can use once, for 3 days, to set or change their password. It goes to the Password Reset page in Collective Settings (KIM Page URLs), or kim-reset.php under your Website Public URL if that\'s blank.',
    EmailTemplateRepo::TYPE_KIM_UPDATE   => 'KIM emails use {kim_*} tokens. This email is sent to the KIM member after their entry details are changed.',
    EmailTemplateRepo::TYPE_KIM_RESET    => 'KIM emails use {kim_*} tokens. This email must include {reset_url} so the KIM member can click a link to set a new password.',
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE => 'This email needs {verify_url}. Without it, the fan will not have a link to click to update their memberships. There is no per-fan name token since one email address can match several memberships at once.',
    EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE => "{kim_name}, {kim_email} and {kim_url} are the details on the entries in this email. If they differ between entries, each one is shown, separated by commas.",
    EmailTemplateRepo::TYPE_NOTIFY_COLL_UPDATE => "{fan_name} is the name this fan uses on the listings in this email. If they use more than one, each one is shown, separated by commas.",
    EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM => 'Uses {membership_list} to show which listings were actually changed. There is no per-fan name token since one email address can match several memberships at once.',
];

$bulkTokens = [
    '{fan_name}'        => $allTokenDesc['{fan_name}'],
    '{fan_email}'       => $allTokenDesc['{fan_email}'],
    '{fan_url}'         => $allTokenDesc['{fan_url}'],
    '{fan_country}'     => $allTokenDesc['{fan_country}'],
    '{listing_title}'    => $allTokenDesc['{listing_title}'],
    '{listing_subject}' => $allTokenDesc['{listing_subject}'],
    '{listing_subject_or_title}' => $allTokenDesc['{listing_subject_or_title}'],
    '{listing_type}'    => $allTokenDesc['{listing_type}'],
    '{listing_url}'     => $allTokenDesc['{listing_url}'],
    '{listing_email}'   => $allTokenDesc['{listing_email}'],
    '{site_name}'       => $allTokenDesc['{site_name}'],
    '{owner_name}'      => $allTokenDesc['{owner_name}'],
    '{owner_email}'     => $allTokenDesc['{owner_email}'],
];

$isGlobal      = ($scope === 'global');
$isCollective  = ($isCollective ?? false);

if ($isCollective) {
    $visibleTypes = array_values(array_filter(
        EmailTemplateRepo::TYPES,
        fn(string $t) => in_array($t, EmailTemplateRepo::COLLECTIVE_TYPES, true)
    ));
} elseif ($isGlobal) {
    $visibleTypes = array_values(array_filter(
        EmailTemplateRepo::TYPES,
        fn(string $t) => in_array($t, EmailTemplateRepo::LISTING_TYPES, true)
    ));
} else {
    $visibleTypes = array_values(array_filter(
        EmailTemplateRepo::TYPES,
        fn(string $t) => in_array($t, EmailTemplateRepo::LISTING_TYPES, true)
    ));
}

$resetConfirm = ($isGlobal || $isCollective)
    ? 'Reset this template to the built-in default? Your edits will be lost.'
    : 'Reset this template to the global version? Your per-listing customisation will be removed.';

// A link from the password reminder can open one email directly.
$openType = in_array($open_type ?? '', $visibleTypes, true) ? $open_type : ($visibleTypes[0] ?? '');

$notRecommendedTokens = ['{fan_password}', '{kim_password}'];

$passwordEmailCount = count($password_items ?? []);
$editEmailUrl = static fn(int $listingId, string $type): string =>
    $b . '/admin/emails?tab=templates&listing=' . View::e(EmailPasswordController::scopeName($listingId)) . '&type=' . View::e(urlencode($type));

//  Bulk email tab helpers 
$oldSubjectE = View::e($old_subject ?? '');
$oldBodyE    = htmlspecialchars($old_body ?? '', ENT_QUOTES, 'UTF-8');

?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php
$template_check_labels = $typeLabels;
include LUSTER_BASE . '/templates/admin/_template-check-flash.php';
?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<!-- ──── PASSWORD TOKEN REMINDER ─────────────────────────────────────── -->
<?php if ($passwordEmailCount > 0): ?>
<div class="reminder-banner">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('caution') ?></span>
    <div>
      <span class="reminder-banner-title"><?= $passwordEmailCount === 1 ? 'One of your saved emails uses a password token' : $passwordEmailCount . ' of your saved emails use a password token' ?></span>
      <span class="reminder-banner-msg">
        A password sent by email stays in someone's inbox for good, so a link is safer. This goes away once none of your saved emails use one.
        <a href="<?= $b ?>/admin/emails?tab=templates#password-emails" class="link">See which ones &rarr;</a>
      </span>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ──── TAB BAR ────────────────────────────────────────────────────── -->
<div class="tabs-wrap">
  <div class="tabs">
    <button class="tabs-btn<?= $active_tab === 'bulk'      ? ' active' : '' ?>" data-tab="bulk">Bulk Email</button>
    <button class="tabs-btn<?= $active_tab === 'templates' ? ' active' : '' ?>" data-tab="templates">Email Templates</button>
    <button class="tabs-btn<?= $active_tab === 'custom'    ? ' active' : '' ?>" data-tab="custom">Custom Templates</button>
  </div>
</div>
<div class="tabs-select-wrap">
  <span class="overview-section-title" id="section-nav-label">Section</span>
  <div class="select-wrap flex-fill">
    <select class="tabs-select" aria-labelledby="section-nav-label">
      <option value="bulk"<?=      $active_tab === 'bulk'      ? ' selected' : '' ?>>Bulk Email</option>
      <option value="templates"<?= $active_tab === 'templates' ? ' selected' : '' ?>>Email Templates</option>
      <option value="custom"<?=    $active_tab === 'custom'    ? ' selected' : '' ?>>Custom Templates</option>
    </select>
  </div>
</div>

<div id="tab-templates" class="tabs-panel<?= $active_tab === 'templates' ? ' active' : '' ?>">

  <?php if ($passwordEmailCount > 0): ?>
  <details class="card chevron email-password-list" id="password-emails" open>
    <summary class="chevron-head">Emails that use a password token</summary>
    <div class="chevron-body">
      <div class="table-wrap">
        <table class="data-table mem-table">
          <thead>
            <tr>
              <th>Email</th>
              <th>Where</th>
              <th>What's going on</th>
              <th class="actions-col">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($password_items as $item): ?>
            <tr>
              <td class="text-strong" data-label="Email"><?= View::e($typeLabels[$item['type']] ?? $item['type']) ?></td>
              <td class="text-muted" data-label="Where"><?= View::e($item['where']) ?></td>
              <td class="text-muted" data-label="What's going on">
                <div>
                <?php if ($item['kind'] === EmailPasswordReminder::SENDS_PASSWORD): ?>
                  Sends the password to the fan.
                <?php elseif ($item['kind'] === EmailPasswordReminder::NOTHING_TO_FILL): ?>
                  <b>Always empty here.</b> This email never has a password to fill in, so the token can't show one.
                <?php else: ?>
                  An old copy that nothing reads.
                <?php endif; ?>
                </div>
              </td>
              <td class="actions-col" data-label="">
                <div class="actions-row">
                  <?php if ($item['kind'] === EmailPasswordReminder::SENDS_PASSWORD): ?>
                    <a href="<?= $b ?>/admin/email-templates/password-switch?listing_id=<?= (int) $item['listing_id'] ?>&amp;type=<?= View::e(urlencode($item['type'])) ?>" class="btn btn-primary btn-xs nowrap">Review the switch</a>
                  <?php elseif ($item['kind'] === EmailPasswordReminder::NOTHING_TO_FILL): ?>
                    <a href="<?= $editEmailUrl($item['listing_id'], $item['type']) ?>" class="btn btn-secondary btn-xs nowrap">Edit this email</a>
                  <?php else: ?>
                    <form method="POST" action="<?= $b ?>/admin/email-templates/password-remove-stale" class="action-form-inline">
                      <input type="hidden" name="_csrf"       value="<?= View::e($csrf_token) ?>">
                      <input type="hidden" name="listing_id"  value="<?= (int) $item['listing_id'] ?>">
                      <input type="hidden" name="type"        value="<?= View::e($item['type']) ?>">
                      <input type="hidden" name="fingerprint" value="<?= View::e($item['fingerprint']) ?>">
                      <button type="submit" class="btn btn-danger btn-xs nowrap">Remove Stale Copy</button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </details>
  <?php endif; ?>

  <?php if (!empty($password_notes)): ?>
  <div class="callout callout-info">
    <?= View::icon('notes') ?>
    <div>
      <strong>Setting a password after approval</strong>
      <ul class="callout-list">
        <?php foreach ($password_notes as $note): ?>
          <li>
            <a href="<?= $editEmailUrl($note['listing_id'], $note['type']) ?>" class="link"><?= View::e($typeLabels[$note['type']] ?? $note['type']) ?> (<?= View::e($note['where']) ?>)</a>
            doesn't have <code>{reset_url}</code>.
            Fans can still use your Reset page once they're approved.
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!empty($password_undoable)): ?>
  <details class="card chevron">
    <summary class="chevron-head">Undo a change</summary>
    <div class="chevron-body">
      <div class="table-wrap">
        <table class="data-table mem-table">
          <thead>
            <tr>
              <th>Email</th>
              <th>Where</th>
              <th>Changed</th>
              <th class="actions-col">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($password_undoable as $change): ?>
            <tr>
              <td class="text-strong" data-label="Email"><?= View::e($typeLabels[$change['type']] ?? $change['type']) ?></td>
              <td class="text-muted" data-label="Where"><?= View::e($change['where']) ?></td>
              <td class="text-muted nowrap" data-label="Changed"><?= View::e(date($admin_date_format, strtotime($change['created_at']))) ?></td>
              <td class="actions-col" data-label="">
                <form method="POST" action="<?= $b ?>/admin/email-templates/password-undo" class="action-form-inline">
                  <input type="hidden" name="_csrf"       value="<?= View::e($csrf_token) ?>">
                  <input type="hidden" name="revision_id" value="<?= (int) $change['id'] ?>">
                  <button type="submit" class="btn btn-tertiary btn-xs">Undo</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </details>
  <?php endif; ?>

  <div class="filter-panel is-open">
    <form method="GET" action="<?= $b ?>/admin/emails" class="filter-row">
      <input type="hidden" name="tab" value="templates">
      <div class="select-wrap email-scope-select">
        <select aria-label="Templates for" name="listing" class="js-autosubmit">
          <option value="global"<?= $isGlobal ? ' selected' : '' ?>>Global Listings (Default)</option>
          <optgroup label="────────────────────────"></optgroup>
          <option value="collective"<?= $isCollective ? ' selected' : '' ?>><?= View::e($site_name_val) ?> (Collective)</option>
          <?php if (!empty($all_listings)):
            $sortedListings = $all_listings;
            usort($sortedListings, fn($a, $b) => strnatcasecmp($a->subject, $b->subject));
          ?>
            <optgroup label="────────────────────────"></optgroup>
            <?php foreach ($sortedListings as $l): ?>
              <?php $sel = (!$isGlobal && !$isCollective && (int) $scope === $l->id); ?>
              <option value="<?= (int) $l->id ?>"<?= $sel ? ' selected' : '' ?>>
                <?= View::e($l->subject) ?>
              </option>
            <?php endforeach; ?>
          <?php endif; ?>
        </select>
      </div>
      <?php if ($isCollective): ?>
        <span class="text-dim">
          Collective templates apply to site-wide actions like collective affiliates, adoptions, and KIM.
        </span>
      <?php elseif (!$isGlobal && $listing !== null): ?>
        <span class="text-dim">
          Cards showing <span class="badge badge-info">Custom</span> override the global template.
          Cards showing <span class="badge badge-info3">Global</span> inherit global templates.
        </span>
      <?php else: ?>
        <span class="text-dim">
          <span class="badge badge-info3">Global</span> templates apply to all listings unless a per-listing override exists.
        </span>
      <?php endif; ?>
    </form>
  </div>

  <div id="et-preview-data"
       data-site-name="<?= View::e($site_name_val) ?>"
       data-site-url="<?= View::e((string) ($cfg['site_url'] ?? '')) ?>"
       data-owner-name="<?= View::e($owner_name) ?>"
       data-owner-email="<?= View::e($owner_email) ?>"
       data-listing-name="<?= View::e($listing?->title ?? 'The Dark Knight') ?>"
       data-listing-subject="<?= View::e($listing?->subject ?? 'Batman') ?>"
       data-listing-type="<?= View::e($listing_type ?? 'fanlisting') ?>"
       data-listing-url="<?= View::e($listing?->url ?? 'https://batmanfan.com/') ?>"
       data-is-global="<?= $isGlobal ? '1' : '0' ?>"
       data-is-collective="<?= $isCollective ? '1' : '0' ?>"
       class="is-hidden"></div>

  <form id="et-save-form" method="POST" action="<?= $b ?>/admin/email-templates/save">
    <input type="hidden" name="_csrf"  value="<?= View::e($csrf_token) ?>">
    <input type="hidden" name="scope"  value="<?= View::e($scope) ?>">

    <div class="mini-nav-layout mini-nav-layout--tokens">
      <nav class="card">
        <div class="card-head">Template Name</div>
        <div class="panel-body">
          <!-- On narrow screens the buttons below are hidden and this dropdown picks the template instead. -->
          <div class="mini-nav-select-wrap">
            <div class="et-nav-select-row">
              <span class="overview-section-title" id="et-nav-select-label">Template</span>
              <div class="select-wrap flex-fill">
                <select id="et-nav-select" aria-labelledby="et-nav-select-label">
                  <?php foreach ($visibleTypes as $type): ?>
                    <option value="<?= View::e($type) ?>"<?= $type === $openType ? ' selected' : '' ?>><?= View::e($navLabels[$type]) ?><?= (!$isGlobal && isset($cards[$type]) && $cards[$type]['isCustomised']) ? ' &#x2726;' : '' ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          </div>
          <div class="search-field-wrap mini-nav-filter m-0 mt-xs mb-sm">
            <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
            <input type="search" id="et-nav-search" class="form"
                   placeholder="Filter templates..." autocomplete="off"
                   aria-label="Filter email templates">
          </div>
          <?php foreach ($visibleTypes as $i => $type): ?>
            <button type="button"
                    class="mini-nav-item<?= $type === $openType ? ' active' : '' ?>"
                    data-et-tab="<?= View::e($type) ?>"
                    data-et-nav-label="<?= View::e(strtolower($navLabels[$type])) ?>">
              <?= View::e($navLabels[$type]) ?>
              <?php if (!$isGlobal && isset($cards[$type]) && $cards[$type]['isCustomised']): ?>
                <span class="panel-header-badge">&#x2726;</span>
              <?php endif; ?>
            </button>
          <?php endforeach; ?>
        </div>
      </nav>

      <div class="mini-nav-tokens card">
        <div class="card-head">Available Tokens</div>
        <div class="panel-body">
          <div class="search-field-wrap m-0 mt-xs mb-sm">
            <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
            <input type="search" id="et-token-search" class="form"
                   placeholder="Search email tokens" autocomplete="off"
                   aria-label="Search email tokens">
          </div>
          <p id="et-token-empty" class="form-hint is-hidden">No tokens found.</p>
          <?php foreach ($visibleTypes as $i => $type): ?>
            <table class="et-token-table et-token-table--compact et-token-group<?= $type === $openType ? '' : ' is-hidden' ?>"
                   data-et-tokens="<?= View::e($type) ?>">
              <tbody>
                <?php foreach ($typeTokens[$type] as $token):
                  $desc = $allTokenDesc[$token] ?? '';
                ?>
                  <tr class="tok-row" tabindex="0" role="button"
                      title="<?= View::e($desc) ?>"
                      aria-label="Insert <?= View::e($token) ?>. <?= View::e($desc) ?>"
                      data-textarea="et-body-<?= View::e($type) ?>"
                      data-token="<?= View::e($token) ?>">
                    <td class="token-cell" data-desc="<?= View::e($desc) ?>"><code><?= View::e($token) ?></code><?php if (in_array($token, $notRecommendedTokens, true)): ?> <span class="text-dim">not recommended</span><?php endif; ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="settings-content">
        <?php foreach ($visibleTypes as $i => $type):
          $card = $cards[$type];
        ?>
        <div class="et-panel<?= $type === $openType ? ' active' : '' ?>"
             id="et-tab-<?= View::e($type) ?>">

          <div class="card card--gradient<?= !$card['isEnabled'] ? ' et-card-disabled' : '' ?>">

            <!-- Card header -->
            <div class="panel-header">
              <div class="panel-header-meta">
                <div class="panel-header-title"><?= View::e($typeLabels[$type]) ?></div>
                <div class="panel-header-sub"><?= View::e($typeHints[$type]) ?></div>
              </div>
              <div class="panel-header-actions">
                <?php if (!$isGlobal && !$isCollective): ?>
                  <?php if ($card['isCustomised']): ?>
                    <span class="badge badge-info">Custom</span>
                  <?php else: ?>
                    <span class="badge badge-info3">Global</span>
                  <?php endif; ?>
                <?php endif; ?>
                <label class="et-toggle-wrap" title="Toggle whether this email is sent">
                  <input type="checkbox"
                         class="et-toggle-input et-enabled-cb"
                         id="et-enabled-<?= View::e($type) ?>"
                         name="email_enabled_<?= View::e($type) ?>"
                         value="1"
                         <?= $card['isEnabled'] ? 'checked' : '' ?>>
                  <span class="et-toggle-track"></span><span class="toggle-label"><?= $card['isEnabled'] ? 'Enabled' : 'Disabled' ?></span>
                </label>
              </div>
            </div>

            <div class="modal-warning<?= $card['isEnabled'] ? ' is-hidden' : '' ?>"><?= View::icon('alert') ?> This template is <b>disabled</b> - no email(s) will be sent for this event.
</div>

            <!-- Fields -->
            <div class="card-body">
              <div class="field-group">
                <label class="field-label" for="et-subject-<?= View::e($type) ?>">Subject</label>
                <input class="form et-subject"
                       type="text"
                       id="et-subject-<?= View::e($type) ?>"
                       name="email_subject_<?= View::e($type) ?>"
                       value="<?= View::e($card['fillSubject']) ?>"
                       maxlength="255"
                       data-type="<?= View::e($type) ?>">
                <p class="form-hint">Tokens work here too. Example: <code>{listing_title}</code> becomes the real listing name when the email is sent.</p>
              </div>
              <div class="field-group">
                <label class="field-label" for="et-body-<?= View::e($type) ?>">Body</label>
                <textarea class="form et-body"
                          id="et-body-<?= View::e($type) ?>"
                          name="email_body_<?= View::e($type) ?>"
                          rows="9"
                          data-type="<?= View::e($type) ?>"><?= View::e($card['fillBody']) ?></textarea>
                <p class="form-hint">Write the email normally, then place tokens where you want Luster to fill in a fan, listing, affiliate, or owner detail.</p>
                <?php if (isset($typeExtraHints[$type])): ?>
                  <p class="form-hint"><?= View::e($typeExtraHints[$type]) ?></p>
                <?php endif; ?>
              </div>
              <div class="et-preview-panel email-preview-panel is-hidden" id="et-preview-<?= View::e($type) ?>">
                <div class="email-preview-panel-head">
                  Preview <span>(example values)</span>
                  <?php if ($isGlobal || $isCollective): ?>
                    <span class="email-preview-note">&middot; listing tokens show generic placeholders</span>
                  <?php endif; ?>
                </div>
                <div class="email-preview-panel-body">
                  <div class="email-preview-label">Subject</div>
                  <div class="et-preview-subject email-preview-subject"></div>
                  <div class="email-preview-label">Body</div>
                  <pre class="et-preview-body email-preview-pre"></pre>
                </div>
              </div>
            </div>

            <div class="composer-footer" id="et-footer-<?= View::e($type) ?>">
              <button type="submit" class="btn btn-primary">Save Template</button>
              <button type="button" class="btn btn-preview et-preview-toggle"
                      data-type="<?= View::e($type) ?>"><?= View::icon('eye-on') ?> Preview</button>
              <button type="button" class="btn btn-secondary tpl-check-btn"
                      data-check-url="<?= $b ?>/admin/templates/check"
                      data-scope="email"
                      data-csrf="<?= View::e($csrf_token) ?>"
                      data-email-scope="<?= View::e($scope) ?>"
                      data-tpltype="<?= View::e($type) ?>"
                      data-subject="et-subject-<?= View::e($type) ?>"
                      data-textarea="et-body-<?= View::e($type) ?>"
                      data-enabled="et-enabled-<?= View::e($type) ?>"
                      data-panel-after="et-footer-<?= View::e($type) ?>"
                      <?php if (!$isGlobal && !$isCollective): ?>data-global-url="<?= $b ?>/admin/emails?tab=templates&amp;type=<?= View::e(urlencode($type)) ?>"
                      data-global-label="Open the Global email"<?php endif; ?>>Check</button>
              <button type="submit"
                      form="et-reset-<?= View::e($type) ?>"
                      class="btn btn-quaternary">
                <?= ($isGlobal || $isCollective) ? 'Reset to Default' : 'Reset to Global' ?>
              </button>
            </div>

          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </form>
  <?php foreach ($visibleTypes as $type): ?>
  <form id="et-reset-<?= View::e($type) ?>"
        method="POST"
        action="<?= $b ?>/admin/email-templates/reset"
        data-confirm="<?= View::e($resetConfirm) ?>"
        class="is-hidden">
    <input type="hidden" name="_csrf"  value="<?= View::e($csrf_token) ?>">
    <input type="hidden" name="scope"  value="<?= View::e($scope) ?>">
    <input type="hidden" name="type"   value="<?= View::e($type) ?>">
  </form>
  <?php endforeach; ?>
</div>

<div id="tab-bulk" class="tabs-panel<?= $active_tab === 'bulk' ? ' active' : '' ?>">
  <div class="composer-grid">
<!-- ──── SIDEBAR ────────────────────────────────────────────────────── -->
    <div class="composer-side">

      <?php if (!empty($saved_emails) || !empty($global_email_templates)): ?>
      <div class="card">
        <div class="card-head">
          Load Template
        </div>
        <div class="card-body">
          <div class="select-wrap">
            <select id="me-tpl-select" aria-label="Load template" >
              <option value="">&mdash; Select a Template &mdash;</option>
              <?php if (!empty($global_email_templates)): ?>
                <optgroup label="Email Templates">
                  <?php foreach ($global_email_templates as $t): ?>
                    <option value="<?= View::e($t->subject) ?>"
                            data-body="<?= htmlspecialchars($t->body, ENT_QUOTES, 'UTF-8') ?>">
                      <?= View::e($t->label) ?>
                    </option>
                  <?php endforeach; ?>
                </optgroup>
              <?php endif; ?>
              <?php if (!empty($saved_emails)): ?>
                <optgroup label="Custom Templates">
                  <?php foreach ($saved_emails as $t): ?>
                    <option value="<?= View::e($t->subject) ?>"
                            data-body="<?= htmlspecialchars($t->body, ENT_QUOTES, 'UTF-8') ?>">
                      <?= View::e($t->name) ?>
                    </option>
                  <?php endforeach; ?>
                </optgroup>
              <?php endif; ?>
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
          <form method="POST" action="<?= $b ?>/admin/new-email-template/save" id="me-save-tpl-form">
            <input type="hidden" name="_csrf"       value="<?= View::e($csrf_token) ?>">
            <input type="hidden" name="referer"     value="<?= View::e($b . '/admin/emails?tab=bulk') ?>">
            <input type="hidden" name="tpl_subject" id="me-save-subject">
            <input type="hidden" name="tpl_body"    id="me-save-body">
            <input type="text"   name="tpl_name"    id="me-save-name" aria-label="Template name"
                   class="form" placeholder="Template name&hellip;" maxlength="150">
            <p class="form-hint">This saves the message as a reusable starting point. It does not send anything.</p>
            <button type="submit" class="btn btn-secondary btn-sm btn-block-center" id="me-save-btn">Save Template</button>
          </form>
        </div>
      </div>

      <div class="filter-panel is-open token-search-wrap">
      <div class="search-field-wrap">
        <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
        <input type="search"
               data-token-search
               data-token-search-scope="tab-bulk"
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
              <?php foreach ($bulkTokens as $token => $desc): ?>
                <tr class="tok-row" tabindex="0" role="button"
                    title="<?= View::e($desc) ?>"
                    aria-label="Insert <?= View::e($token) ?>. <?= View::e($desc) ?>"
                    data-textarea="me-body"
                    data-token="<?= View::e($token) ?>">
                  <td class="token-cell" data-desc="<?= View::e($desc) ?>"><code><?= View::e($token) ?></code></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
    </div>
    
<!-- ──── MAIN COMPOSE AREA ──────────────────────────────────────────── -->
    <div class="card card--gradient ">
      <form method="POST" action="<?= $b ?>/admin/emails/preview" id="compose-form">
        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">

        <div class="panel-header">
          <div class="panel-header-icon"><?= View::icon('email') ?></div>
          <div class="panel-header-title">Bulk Email</div>
          <?php
            // The chip names whichever listing Send To starts on (admin.js keeps it in step after that).
            $meChipLabel = 'All Listings';
            foreach ($listings as $lst) {
                if (($old_listing_id ?? 0) === (int) $lst->id) {
                    $meChipLabel = $lst->subject;
                }
            }
          ?>
          <span class="badge badge-info2 panel-header-badge" id="me-listing-chip">
            <span id="me-chip-label"><?= View::e($meChipLabel) ?></span>
          </span>
        </div>

        <div class="composer-block">
          <div class="composer-row">
            <span class="composer-label">From</span>
            <div>
              <?php if (($from_name_val ?? '') !== ''): ?>
                <span class="composer-name"><?= View::e($from_name_val) ?></span>
              <?php endif; ?>
              <?php if (($from_email_val ?? '') !== ''): ?>
                <span class="composer-email">&lt;<?= View::e($from_email_val) ?>&gt;</span>
              <?php else: ?>
                <span><a href="<?= $b ?>/admin/settings#panel-general" class="link">Set Contact Email in Settings</a></span>
              <?php endif; ?>
            </div>
          </div>
          <div class="composer-row">
            <label class="composer-label" for="me-listing">Send To</label>
            <div class="flex-fill">
              <div class="select-wrap">
                <select name="listing_id" id="me-listing" >
                  <option value="0"
                          data-count="<?= (int) ($deduplicated_total ?? 0) ?>"
                          data-label="All Listings"
                          <?= ($old_listing_id ?? 0) === 0 ? ' selected' : '' ?>>
                    All Listings
                  </option>
                  <?php foreach ($listings as $lst): ?>
                    <option value="<?= (int) $lst->id ?>"
                            data-count="<?= (int) ($listing_counts[$lst->id] ?? 0) ?>"
                            data-label="<?= View::e($lst->subject) ?>"
                            data-subject="<?= View::e($lst->subject) ?>"
                            data-name="<?= View::e(\Luster\Controllers\Admin\EmailsController::listingName($lst)) ?>"
                            data-type="<?= View::e($listing_types[$lst->id] ?? 'fanlisting') ?>"
                            data-url="<?= View::e($lst->url) ?>"
                            <?= ($old_listing_id ?? 0) === (int) $lst->id ? ' selected' : '' ?>>
                      <?= View::e($lst->subject) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <p class="form-hint">All listings sends <b>one email per unique email address</b>. If one fan joined more than one listing with the same email, Luster only emails them once.</p>
            </div>
          </div>
          <div class="composer-row">
            <label class="composer-label" for="me-subject">Subject</label>
            <div class="flex-fill">
              <input class="subj-input" aria-label="Subject" id="me-subject" type="text" name="subject"
                     maxlength="255" required placeholder="Enter subject&hellip;"
                     value="<?= $oldSubjectE ?>"<?php if (!empty($subject_is_listing_name)): ?>
                     data-listing-name="<?= $oldSubjectE ?>"<?php endif; ?>>
              <p class="form-hint">Tokens work in the subject. Example: <code>{listing_title}</code> becomes the selected listing's name.</p>
            </div>
          </div>
        </div>

        <div>
          <textarea class="email" aria-label="Message" id="me-body" name="body"
                    maxlength="50000" required
                    placeholder="Write your message&hellip;"><?= $oldBodyE ?></textarea>
        </div>

        <div class="composer-footer">
          <button type="button" class="btn btn-primary" id="me-send-btn"><?= View::icon('send') ?> Send</button>
          <button type="button" class="btn btn-preview" id="me-preview-btn"><?= View::icon('eye-on') ?> Preview</button>
          <button type="button" class="btn btn-ghost js-form-reset">Clear</button>
          <div class="flex-fill"></div>
          <a href="<?= $b ?>/admin/members" class="btn btn-ghost">Cancel</a>
        </div>

      </form>
    </div>
  </div>
  
<!-- ──── PREVIEW MODAL ──────────────────────────────────────────────── -->
  <div class="modal-backdrop is-hidden" id="me-preview-modal"
       data-site-name="<?= View::e($site_name_val ?? '') ?>"
       data-from-name="<?= View::e($from_name_val  ?? '') ?>"
       data-from-email="<?= View::e($from_email_val ?? '') ?>">
    <div class="modal modal--wide">
      <div class="modal-header">
        <h3 class="modal-title">Bulk Email Preview</h3>
        <button type="button" class="modal-close btn btn-quaternary btn-sm" aria-label="Close">&times; Close</button>
      </div>
      <div class="modal-body">
        <div class="composer-block">
          <div class="composer-row">
            <span class="composer-label">To</span>
            <div>
              <span class="composer-name" id="me-preview-to-label"></span>
              <span class="composer-email" id="me-preview-to-count"></span>
            </div>
          </div>
          <div class="composer-row">
            <span class="composer-label">From</span>
            <div>
              <span class="composer-name" id="me-preview-from-name"></span>
              <span class="composer-email" id="me-preview-from-email"></span>
            </div>
          </div>
          <div class="composer-row">
            <span class="composer-label">Subject</span>
            <span class="composer-val" id="me-preview-subject"></span>
          </div>
        </div>
        <div id="me-preview-body" class="body-area"></div>
      </div>
      <div class="modal-footer" id="me-footer-preview">
        <button class="btn btn-quaternary" id="me-close-preview-btn">Close</button>
      </div>
      <div id="me-footer-confirm" class="is-hidden">
        <div class="me-confirm-warning"><?= View::icon('caution') ?>Are you sure you want to send this email? This action cannot be undone.</div>
        <div class="modal-footer">
          <button type="button" class="btn btn-primary" id="me-confirm-send-btn"><?= View::icon('send') ?> Send</button>
          <button type="button" class="btn btn-quaternary" id="me-confirm-cancel-btn">Cancel</button>
        </div>
      </div>
    </div>
  </div>
</div>

<div id="tab-custom" class="tabs-panel<?= $active_tab === 'custom' ? ' active' : '' ?>">
  <div class="composer-grid">
    <div class="card card--gradient">
      <div class="panel-header">
        <div class="panel-header-icon"><?= View::icon('email') ?></div>
        
    <div class="panel-header-meta">
        <div class="panel-header-title">Add Template</div>
        <div class="panel-header-sub">Reusable email starting points for bulk messages.</div>
    </div>
      </div>

      <form method="POST" action="<?= $b ?>/admin/new-email-template/save" id="ct-new-form">
        <input type="hidden" name="_csrf"   value="<?= View::e($csrf_token) ?>">
        <input type="hidden" name="referer" value="<?= View::e($b . '/admin/emails?tab=custom') ?>">

        <div class="custom-template-body">

          <div class="field-group custom-template-row">
            <label class="field-label" for="new-tpl-name">Template Name <span class="req">*</span></label>
            <div>
              <input id="new-tpl-name" type="text" name="tpl_name" class="form"
                     maxlength="150" required placeholder="e.g. Welcome note, Monthly update&hellip;">
              <p class="form-hint">Only admins see this name.</p>
            </div>
          </div>

          <div class="field-group custom-template-row">
            <label class="field-label" for="new-tpl-subject">Subject (optional)</label>
            <div>
              <input id="new-tpl-subject" type="text" name="tpl_subject" class="form"
                     maxlength="255" placeholder="(Optional - Leave blank to fill this when composing)">
              <p class="form-hint">Tokens work here <i>after</i> you load this template into a compose screen.</p>
            </div>
          </div>

          <div class="field-group field-group--compact">
            <label class="field-label" for="new-tpl-body">Body <span class="req">*</span></label>
            <textarea id="new-tpl-body" name="tpl_body" class="form"
                      rows="9" maxlength="50000" required></textarea>
            <p class="form-hint">Saved templates are reusable starting points for bulk email. Tokens are filled when the message is sent.</p>
          </div>

          <!-- Live preview panel -->
          <div id="ct-new-preview"
               class="email-preview-panel is-hidden">
            <div class="email-preview-panel-head">
              Preview <span>(example values)</span>
            </div>
            <div class="email-preview-panel-body">
              <div class="email-preview-label">Subject</div>
              <div id="ct-preview-subject" class="email-preview-subject"></div>
              <div class="email-preview-label">Body</div>
              <pre id="ct-preview-body" class="email-preview-pre"></pre>
            </div>
          </div>

        </div>

        <div class="composer-footer">
          <button type="submit" class="btn btn-primary">Save Template</button>
          <button type="button" class="btn btn-preview" id="ct-preview-btn"><?= View::icon('eye-on') ?> Preview</button>
          <button type="button" class="btn btn-ghost js-form-reset">Clear</button>
        </div>

      </form>
    </div>
    
<!-- ──── SIDEBAR: AVAILABLE TOKENS ──────────────────────────────────── -->
    <div class="composer-side">
      <div class="filter-panel is-open token-search-wrap">
      <div class="search-field-wrap">
        <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
        <input type="search"
               data-token-search
               data-token-search-scope="tab-custom"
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
              <?php foreach ($bulkTokens as $token => $desc): ?>
                <tr class="tok-row" tabindex="0" role="button"
                    title="<?= View::e($desc) ?>"
                    aria-label="Insert <?= View::e($token) ?>. <?= View::e($desc) ?>"
                    data-textarea="new-tpl-body"
                    data-token="<?= View::e($token) ?>">
                  <td class="token-cell" data-desc="<?= View::e($desc) ?>"><code><?= View::e($token) ?></code></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
    </div>
  </div>
  
<!-- ──── SAVED TEMPLATES TABLE CARD ─────────────────────────────────── -->
  <div class="card">

    <div class="card-head">Custom Templates</div>

    <?php if (empty($saved_emails)): ?>
      <div class="empty">
        <div class="empty-icon"><?= View::icon('email', ['width' => 32, 'height' => 32]) ?></div>
        <div><strong>No saved templates yet.</strong></div>
        <div>Use the form above to create one.</div>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Template Name</th>
              <th>Subject</th>
              <th>Created On</th>
              <th class="actions-col">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($saved_emails as $t): ?>
            <tr>
              <td class="text-strong"><?= View::e($t->name) ?></td>
              <td class="text-muted"><?= $t->subject !== '' ? View::e($t->subject) : '<span class="text-dim">-</span>' ?></td>
              <td class="text-muted nowrap">
                <?= View::e(date($admin_date_format, strtotime($t->created_at))) ?>
              </td>
              <td class="actions-col">
                <div class="actions-row">
                  <a href="<?= $b ?>/admin/emails?tab=bulk&load=<?= (int) $t->id ?>"
                     class="btn btn-secondary btn-xs">Use</a>
                  <button type="button" class="btn btn-tertiary btn-xs ct-edit-btn"
                          data-id="<?= (int) $t->id ?>"
                          data-name="<?= View::e($t->name) ?>"
                          data-subject="<?= View::e($t->subject) ?>"
                          data-body="<?= htmlspecialchars($t->body, ENT_QUOTES, 'UTF-8') ?>">Edit</button>
                  <form method="POST"
                        action="<?= $b ?>/admin/new-email-template/<?= (int) $t->id ?>/delete"
                        class="action-form-inline"
                        data-del-modal data-del-entity="email_template"
                        data-del-name="<?= View::e($t->name) ?>">
                    <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
                    <button type="submit" class="btn btn-danger btn-xs">Delete</button>
                  </form>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

  </div>
  
<!-- ──── EDIT TEMPLATE MODAL ────────────────────────────────────────── -->
  <div class="modal-backdrop is-hidden" id="ct-edit-modal">
    <div class="modal">
      <div class="modal-header">
        <h3 class="modal-title">Edit Template</h3>
        <button type="button" class="modal-close btn btn-quaternary btn-sm" id="ct-edit-close" aria-label="Close">&times; Close</button>
      </div>
      <form method="POST" id="ct-edit-form"
            data-base-action="<?= $b ?>/admin/new-email-template/__ID__/update">
        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token) ?>">
        <div class="modal-body">
          <div class="field-group">
            <label class="field-label" for="ct-edit-name">Template Name <span class="req">*</span></label>
            <input type="text" id="ct-edit-name" name="tpl_name" class="form"
                   maxlength="150" required>
            <p class="form-hint">Only admins see this name.</p>
          </div>
          <div class="field-group">
            <label class="field-label" for="ct-edit-subject">Subject</label>
            <input type="text" id="ct-edit-subject" name="tpl_subject" class="form"
                   maxlength="255">
            <p class="form-hint">Optional. Tokens work here after you load this template into a compose screen.</p>
          </div>
          <div class="field-group field-group--compact">
            <label class="field-label" for="ct-edit-body">Body <span class="req">*</span></label>
            <textarea id="ct-edit-body" name="tpl_body" class="form"
                      rows="9" maxlength="50000" required></textarea>
            <p class="form-hint">Tokens are filled when the message is sent.</p>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-quaternary" id="ct-edit-cancel">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
      </form>
    </div>
  </div>

</div>
