<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin Fanatically Bridge page, opened from the Fanatically Bridge tile on
 Collective's Migration & Bridges card. Says in plain words what a bridge is and
 walks a Fanatically user through what they need: the Fanatically bridge for
 their Fanatically pages (one copy per site, with its Source ID filled in, when
 more than one site was imported), the Listing Admin, Enthusiast and CodeSort
 bridges in "moved through Fanatically" mode for pages from before Fanatically
 (only for the scripts the import found listings from), and Luster's setup line.
*/

declare(strict_types=1);

use Luster\Core\View;
use Luster\Support\FanaticallyBridgeSources;

$b         = rtrim(View::e($base_url ?? ''), '/');
$sites     = is_array($bridge_sites ?? null) ? $bridge_sites : [];
$readable  = (bool) ($sites_readable ?? true);
$ep        = rtrim(str_replace('\\', '/', (string) ($embed_path ?? '/path/to/luster/public/embed')), '/');
$setupLine = "<?php defined('LUSTER_EMBED') || define('LUSTER_EMBED', '" . str_replace(["\\", "'"], ["\\\\", "\\'"], $ep)
    . "'); require_once dirname(LUSTER_EMBED) . '/../vendor/autoload.php'; Luster\\Core\\View::serveEmbedAsset(); ?>";

// Step 1: one Fanatically bridge, or one per site when there's more than one.
// Step 2: each site's "moved through Fanatically" downloads.
$fanaticallySites = [];
$oldPageSites     = [];
foreach ($sites as $site) {
    $downloads = FanaticallyBridgeSources::downloadsFor($site);
    if (array_filter($downloads, static fn(array $download): bool => $download['param'] === 'source') !== []) {
        $fanaticallySites[] = $site;
    }
    $via = array_values(array_filter($downloads, static fn(array $download): bool => $download['param'] === 'via'));
    if ($via !== []) {
        $oldPageSites[] = [(string) $site['key'], $via];
    }
}

$downloadUrl = static fn(string $set, string $param = '', string $key = ''): string => $b . '/admin/compat-bridge/' . View::e($set)
    . ($key !== '' ? '?' . View::e($param) . '=' . View::e(rawurlencode($key)) : '');
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/collective" class="link">&larr; Back to Collective</a>
</div>

<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<p>Your old fanlisting pages load Fanatically's files with lines like <code>require 'show-fanatically-join.php';</code>. A bridge is a set of stand-in files with the same names. They ask Luster for everything instead, so your old pages keep working and you don't have to rewrite them.</p>

<?php if (!$readable): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div>Luster couldn't read which Fanatically sites you've imported, so this page can't tell which downloads you need. Try reloading it.</div>
  </div>
<?php elseif ($sites === []): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div><strong>Import your Fanatically site first.</strong> The bridge finds each listing through what the import saves, so run the Fanatically import in <a href="<?= $b ?>/admin/import" class="link">Import Data</a>, then come back here.</div>
  </div>
<?php endif; ?>

<div class="card card--gradient">
  <div class="card-head">1. Your Fanatically pages</div>
  <div class="card-body">
    <p class="mt-0 mb-md">Everyone coming from Fanatically needs this one. Download it, unzip it into the folder where your old <code>show-fanatically-*.php</code> files are, and let it replace them.</p>
    <?php if (count($fanaticallySites) > 1): ?>
      <p class="mt-0 mb-md">You imported more than one Fanatically site, so each site gets its own copy with its Source ID filled in. Put each one in that site's folder.</p>
      <div class="actions-row actions-row--wrap">
        <?php foreach ($fanaticallySites as $site): ?>
          <a href="<?= $downloadUrl('fanatically', 'source', (string) $site['key']) ?>" class="btn btn-primary btn-sm"><?= View::icon('download') ?> Download for <?= View::e((string) $site['key']) ?></a>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <a href="<?= $downloadUrl('fanatically') ?>" class="btn btn-primary btn-sm"><?= View::icon('download') ?> Download the Fanatically bridge</a>
    <?php endif; ?>
  </div>
</div>

<div class="card card--gradient">
  <div class="card-head">2. Pages from before Fanatically <span class="card-head-sub">Only if you have them</span></div>
  <div class="card-body">
    <p class="mt-0 mb-md">Did some of your listings come into Fanatically from Listing Admin or Enthusiast? If you still have their old Listing Admin or Enthusiast pages (or CodeSort pages that showed their codes), those need a bridge of their own. These ones look the old numbers up through what Fanatically kept. Unzip each one into that old folder, the same way.</p>
    <?php if ($oldPageSites !== []): ?>
      <?php foreach ($oldPageSites as $i => [$key, $downloads]): ?>
        <?php if (count($sites) > 1): ?>
          <p class="<?= $i > 0 ? 'mt-lg' : 'mt-0' ?> mb-sm">Source ID <code><?= View::e($key) ?></code>:</p>
        <?php endif; ?>
        <div class="actions-row actions-row--wrap">
          <?php foreach ($downloads as $download): ?>
            <a href="<?= $downloadUrl($download['set'], $download['param'], $key) ?>" class="btn btn-secondary btn-sm"><?= View::icon('download') ?> Download the <?= View::e($download['name']) ?> bridge</a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php elseif ($sites !== []): ?>
      <p class="m-0">Nothing to do here: none of the listings you imported came into Fanatically from Listing Admin or Enthusiast.</p>
    <?php else: ?>
      <p class="m-0">Once you've imported your Fanatically site, this shows whether you need any of these.</p>
    <?php endif; ?>
  </div>
</div>

<div class="card card--gradient">
  <div class="card-head">3. Luster's setup line</div>
  <div class="card-body">
    <div class="ec-setup-head">
      <p class="m-0">Paste this at the very top of your header file, before any HTML (even before <code>&lt;!doctype html&gt;</code>). Luster's forms need it to start before your page sends anything.</p>
      <button type="button" class="btn btn-primary btn-xs es-copy ml-auto" data-snippet="<?= View::e($setupLine) ?>">Copy</button>
    </div>
    <div class="ec-setup-snip mb-0">
      <div class="ec-setup-snip-line"><code><?= View::e($setupLine) ?></code></div>
    </div>
  </div>
</div>

<p>That's it! Your old pages show your listings from Luster now. If part of a page says "Luster embed error", your browser's View Source has the reason in a comment right after it.</p>
