<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Rules content fragment (Rules add-on): a listing's Join Rules to read, with no
 agreement form. Served from embed/rules.php through View::renderFragment(). The
 rules gate (embed/rules-gate.php) is where fans agree.
*/

declare(strict_types=1);
?>
<div class="fl-embed fl-embed--rules">
<div class="fl-rules">
<?php // The owner's rules HTML, already rendered by RulesBodyRenderer with every token escaped (as gate.php prints it). ?>
<?= $rules_body_html ?>
</div>
</div>
