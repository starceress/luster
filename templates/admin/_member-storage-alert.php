<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The banner on a listing's admin pages (the listing, Edit Listing and its Members
 page) when the listing has no member table: none was set up, or the one it names
 isn't in the database. Shows nothing when the table is there.

 Expects $member_storage_problem: '' when the table is there, otherwise the sentence
 to show (MemberStorageUnavailable::describe()). A listing with no table named at all
 gets the Finish Setting Up button when $finish_setup_action is set.

 A callout, not an .alert: admin.js turns every .alert into a toast that fades away,
 and this has to stay on the page for as long as the problem does.
*/
use Luster\Core\View;
?>
<?php if (($member_storage_problem ?? '') !== ''): ?>
<div class="callout callout-warn" role="status">
  <?= View::icon('alert') ?>
  <div>
    <?= View::e($member_storage_problem) ?>
    <?php include LUSTER_BASE . '/templates/admin/listings/_finish-setup-form.php'; ?>
  </div>
</div>
<?php endif; ?>
