<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin collective embed snippets page. Shows ready-to-copy PHP embed code
 snippets for all collective-level features, including owned listings,
 joined listings, statistics, affiliates, codes, contact form, and add-on
 embeds.
*/

declare(strict_types=1);
use Luster\Core\View;

$b  = rtrim(View::e($base_url ?? ''), '/');
$ep = rtrim(str_replace('\\', '/', (string) ($embed_path ?? '/path/to/luster/public/embed')), '/');
$escapedEp  = str_replace(["\\", "'"], ["\\\\", "\\'"], $ep);
$setupLine1 = "<?php defined('LUSTER_EMBED') || define('LUSTER_EMBED', '" . $escapedEp . "'); require_once dirname(LUSTER_EMBED) . '/../vendor/autoload.php'; Luster\\Core\\View::serveEmbedAsset(); ?>";
$setupLine5 = '<link rel="stylesheet" href="?luster_css">';

// Builds an HTML-escaped PHP snippet from an array of code lines. Every embed
// line refers to the LUSTER_EMBED constant defined by the one-time setup
// snippet above, rather than baking the install path into every snippet.
$snip = static function(array $lines): string {
    $lines[] = '?>';
    return htmlspecialchars(implode("\n", $lines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/collective" class="link">&larr; Back to Collective</a>
  <a href="<?= $b ?>/admin/embed-codes" class="btn btn-quaternary btn-sm"><?= View::icon('embed', ['width' => 14, 'height' => 14]) ?> Full Embed Wizard</a>
</div>

<p>Paste the two setup lines below into your header, once. Then copy any snippet under them into your pages. (The <a href="<?= $b ?>/admin/embed-codes" class="link">Full Embed Wizard</a> has per-listing snippets and every option.)</p>

<!-- ── One-Time Setup ───────────────────────────────────────────────────── -->
<section class="mb-2xl">
  <div class="card ec-wizard-card">
    <?php include LUSTER_BASE . '/templates/admin/_embed-setup-snippet.php'; ?>
  </div>
</section>


<section class="mb-2xl">
  <div class="card card--gradient">
    <div class="card-head">Collective Specific Embed Codes</div>
    <ul class="es-list" role="list">

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/adopt.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('adoptions', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Adoption Form</span>
            <span class="es-item-desc">A form to apply to adopt one of your listings that have been put up for adoption, picked from a dropdown. (Needs the Adoption add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-on</span> <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          '$luster_fanlisting_id = 0;',
          "require LUSTER_EMBED . '/affiliate-apply.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('link', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Affiliate Application ONLY</span>
            <span class="es-item-desc">Use this only to put the application form on a page of its own: the Affiliates snippet already includes it. Applications wait for you in Affiliates → Pending. (Turn applications on in Collective Settings.)</span>
          </div>
          <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          '$luster_fanlisting_id = 0;',
          "require LUSTER_EMBED . '/affiliates.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('link', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Affiliates</span>
            <span class="es-item-desc">Your collective's own affiliates, plus the application form when applications are on. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          '$luster_fanlisting_id = 0;',
          "require LUSTER_EMBED . '/codes.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('image', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Codes</span>
            <span class="es-item-desc">Your collective's own codes (i.e. buttons), plus the collective code donation form when donations are on.</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          '$luster_fanlisting_id = 0;',
          "require LUSTER_EMBED . '/collective-codes-submit.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('image', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Code Donation Form ONLY</span>
            <span class="es-item-desc">Use this only to put the collective code donation form on a page of its own: the Codes snippet already includes it. Donations wait for you in Codes.</span>
          </div>
          <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/collective-update.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('notes', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Collective Update Form</span>
            <span class="es-item-desc">Allows fans to update their name, URL and country on all your listings they've joined, in one form. They enter their email first and receive a verification link that gives them access to the form. (Change the first step's look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/collective-contact.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('email', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Contact Form</span>
            <span class="es-item-desc">A contact form for your collective. Messages come to you by email.</span>
          </div>
          <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/joined.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('heart', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Joined Listings</span>
            <span class="es-item-desc">The listings you've joined. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/kim.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('kim', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">KIM List</span>
            <span class="es-item-desc">The public KIM List showing people who'd like to adopt your listings. (Needs the Keep In Mind add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-on</span> <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/kim-reset.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('kim', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">KIM Password Reset</span>
            <span class="es-item-desc">Two-step password reset — KIM members enter their email, receive a reset link, and pick a new password. (Needs the Keep In Mind add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-on</span> <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/kim-join.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('kim', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">KIM Join Form</span>
            <span class="es-item-desc">The KIM sign-up form, where people can sign up to be considered to adopt one of your existing listings. (Needs the Keep In Mind add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-on</span> <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/kim-update.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('kim', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">KIM Update Form</span>
            <span class="es-item-desc">Allows KIM members to change their name, URL or email. (Needs the Keep In Mind add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-on</span> <span class="badge badge-info2">Form</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/latest-joined-listing.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('heart', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Latest Joined Listing</span>
            <span class="es-item-desc">Shows the listing you joined most recently, out of the active, approved ones. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/latest-listing.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('star', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Latest Owned Listing</span>
            <span class="es-item-desc">Shows the current listing you opened most recently. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/collective-newsfeed.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('updates', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">News Feed</span>
            <span class="es-item-desc">Your collective's news posts. (Needs the News Feed add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-On</span> <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/owned.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('star', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Owned Listings</span>
            <span class="es-item-desc">Your owned listings. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "\$luster_status = 'past';",
          "require LUSTER_EMBED . '/owned.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('timer', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Past Listings</span>
            <span class="es-item-desc">Your Closed and Adopted Out listings, together in one list. (Change its look in Collective Templates, under Past Listings.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/random-joined-listing.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('heart', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Random Joined Listing</span>
            <span class="es-item-desc">Shows one of your joined listings, picked at random from the active, approved ones. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/random-listing.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('star', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Random Owned Listing</span>
            <span class="es-item-desc">Shows one current listing, picked at random. (Change its look in Collective Templates.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/collective-stats.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('sparkles', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Statistics</span>
            <span class="es-item-desc">Your whole site's live statistics: listings owned, total members and more. (Every available statistic is in the Full Embed Wizard's Template Help.)</span>
          </div>
          <span class="badge badge-info3">Statistics</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/page-data.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('notes', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Page Data (for your header)</span>
            <span class="es-item-desc">Put it at the top of your shared header, above <code>&lt;!DOCTYPE html&gt;</code>. While this prints nothing itself, it hands your header your site's name, address and display name to print, like <code>&lt;?= $luster_site_name ?&gt;</code>. (On a listing's own pages, use its Page Data snippet in Edit Listing → Website Setup instead.)</span>
          </div>
          <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>

      <?php $_s = $snip([
          '<?php',
          "require LUSTER_EMBED . '/wishlist.php';",
      ]); ?>
      <li class="es-item">
        <div class="es-item-row">
          <span class="es-item-icon"><?= View::icon('wishlist', ['width' => 15, 'height' => 15]) ?></span>
          <div class="es-item-meta">
            <span class="es-item-label">Wishlist</span>
            <span class="es-item-desc">Your wishlist. (Needs the Wishlist add-on.)</span>
          </div>
          <span class="badge badge-upcoming">Add-on</span> <span class="badge badge-info">Data</span> ✦
          <span class="es-item-actions"><button type="button" class="btn btn-quaternary btn-xs es-toggle" aria-expanded="false">View Code</button>
          <button type="button" class="btn btn-primary btn-xs es-copy" data-snippet="<?= $_s ?>">Copy</button></span>
        </div>
        <div class="es-snippet" hidden><pre class="es-snippet-pre"><?= $_s ?></pre></div>
      </li>
    </ul>
  </div>
</section>
