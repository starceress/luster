<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Finish setting up button. Shows nothing unless $finish_setup_action is set,
 which AdminController::finishSetupAction() only does for a listing that can use it.
*/
use Luster\Core\View;
?>
<?php if (($finish_setup_action ?? '') !== ''): ?>
<form method="POST" action="<?= View::e($finish_setup_action) ?>" style="margin-top:.5rem">
  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
  <button type="submit" class="btn btn-primary btn-sm">Finish setting up</button>
</form>
<?php endif; ?>
