<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin Fanatically Bridge page, opened from the Fanatically Bridge tile on
 Collective's Migration & Bridges card. Two download lists (the Fanatically
 bridge everyone needs, then the optional bridges for pages from before
 Fanatically), with a row for each bridge, or for each imported site when a
 Source ID is needed, and then the setup steps. It uses only shared admin
 classes: the download rows are the Code Snippets list (es-list), and the steps
 are the Embed Wizard's setup card (ec-wizard-card with wizard-step-node).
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

// Each bridge, and the sites with something it reads (FanaticallyBridgeSources::downloadsFor()).
$bridges = [
    'fanatically'   => ['name' => 'Fanatically',   'replaces' => ['show-fanatically-*.php']],
    'listing-admin' => ['name' => 'Listing Admin', 'replaces' => ['show-*.php']],
    'enthusiast'    => ['name' => 'Enthusiast',    'replaces' => ['show_*.php']],
    'codesort'      => ['name' => 'CodeSort',      'replaces' => ['show-codes.php', 'show-donate.php']],
];
$keysFor = array_fill_keys(array_keys($bridges), []);
foreach ($sites as $site) {
    foreach (FanaticallyBridgeSources::downloadsFor($site) as $download) {
        $keysFor[$download['set']][] = (string) $site['key'];
    }
}
// The Fanatically bridge needs no Source ID while there's one site (or none yet).
if (count($keysFor['fanatically']) <= 1) {
    $keysFor['fanatically'] = [''];
}
// A row names its site's Source ID only when there's more than one site to tell apart.
$showKeys = count($sites) > 1;

$sections = [
    ['title' => 'Your Fanatically pages', 'sub' => '', 'sets' => ['fanatically']],
    ['title' => 'Pages from before Fanatically', 'sub' => 'Only if you still have them', 'sets' => ['listing-admin', 'enthusiast', 'codesort']],
];

$downloadUrl = static fn(string $set, string $key = ''): string => $b . '/admin/compat-bridge/' . View::e($set)
    . ($key !== '' ? '?' . ($set === 'fanatically' ? 'source' : 'via') . '=' . View::e(rawurlencode($key)) : '');
$replaces = static fn(array $files): string => 'Replaces the '
    . implode(' and ', array_map(static fn(string $file): string => '<code>' . View::e($file) . '</code>', $files)) . ' files.';
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/collective" class="link">&larr; Back to Collective</a>
</div>

<?php if (($error ?? '') !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<p>A bridge keeps your old pages working. Swap in its files, and your pages ask Luster for everything instead.</p>

<?php if (!$readable): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div>Luster couldn't read which Fanatically sites you've imported. Try reloading this page.</div>
  </div>
<?php elseif ($sites === []): ?>
  <div class="callout callout-warn">
    <?= View::icon('alert') ?>
    <div><strong>Import your Fanatically site first,</strong> in <a href="<?= $b ?>/admin/import" class="link">Import Data</a>. Then come back here.</div>
  </div>
<?php elseif ($keysFor['listing-admin'] === [] && $keysFor['enthusiast'] === [] && $keysFor['codesort'] === []): ?>
  <div class="callout callout-info">
    <?= View::icon('notes') ?>
    <div>No listings imported from your Fanatically site yet, so the bridges for pages from before Fanatically have nothing to read.</div>
  </div>
<?php endif; ?>

<div class="collective-columns">
  <section class="card ec-wizard-card" aria-label="Set up your pages">
    <div class="ec-setup-top">
      <div class="ec-setup-head">
        <div class="wizard-step-node wizard-step-node--active ec-setup-step">
          <div class="wizard-step-bubble">1</div>
          <span class="wizard-step-label" data-step-sub="Unzip each download into the folder with its old files">Replace the old files</span>
        </div>
      </div>
      <p class="m-0 text-muted">Let the files in the download replace the old ones with the same names.<?php if (max(array_map('count', $keysFor)) > 1): ?> Each download has its site's Source ID filled in, so put each one in that site's own folder.<?php endif; ?></p>
    </div>

    <div class="ec-setup-top">
      <div class="ec-setup-head">
        <div class="wizard-step-node wizard-step-node--active ec-setup-step">
          <div class="wizard-step-bubble">2</div>
          <span class="wizard-step-label" data-step-sub="Once, in your header file">Add the setup line</span>
        </div>
      </div>
      <div class="ec-setup-head">
        <p class="m-0 text-muted">Paste this at the very top of your header file, before any HTML (even before <code>&lt;!doctype html&gt;</code>):</p>
        <button type="button" class="btn btn-primary btn-xs es-copy ml-auto" data-snippet="<?= View::e($setupLine) ?>">Copy</button>
      </div>
      <div class="ec-setup-snip mb-0">
        <div class="ec-setup-snip-line"><code><?= View::e($setupLine) ?></code></div>
      </div>
    </div>

    <div class="ec-setup-top">
      <div class="ec-setup-head">
        <div class="wizard-step-node wizard-step-node--active ec-setup-step">
          <div class="wizard-step-bubble">3</div>
          <span class="wizard-step-label" data-step-sub="They should show your listings from Luster">Check your pages</span>
        </div>
      </div>
      <p class="m-0 text-muted">If part of a page says "Luster embed error", your browser's View Source says why, in a comment right after it.</p>
    </div>
  </section>

  <div>
    <?php foreach ($sections as $i => $section): ?>
      <section class="card card--gradient<?= $i > 0 ? ' mt-lg' : '' ?>">
        <div class="card-head"><?= View::e($section['title']) ?><?php if ($section['sub'] !== ''): ?> <span class="card-head-sub card-head-sub--note"><?= View::e($section['sub']) ?></span><?php endif; ?></div>
        <ul class="es-list" role="list">
          <?php foreach ($section['sets'] as $set):
            $bridge = $bridges[$set];
            // One row per Source ID when the download needs one; a single row otherwise.
            $rows = $keysFor[$set] !== [] ? $keysFor[$set] : [null];
          ?>
            <?php foreach ($rows as $key): ?>
              <li class="es-item">
                <div class="es-item-row">
                  <span class="es-item-icon"><?= View::icon('bridge', ['width' => 15, 'height' => 15]) ?></span>
                  <div class="es-item-meta">
                    <span class="es-item-label"><?= View::e($bridge['name']) ?><?php if ($showKeys && $key !== null && $key !== ''): ?> <code class="link-break"><?= View::e($key) ?></code><?php endif; ?></span>
                    <p class="form-hint"><?= $replaces($bridge['replaces']) ?></p>
                  </div>
                  <?php if ($key === null): ?>
                    <button type="button" class="btn btn-primary btn-xs" disabled>Download</button>
                  <?php else: ?>
                    <a href="<?= $downloadUrl($set, $key) ?>" class="btn btn-primary btn-xs"
                       aria-label="Download the <?= View::e($bridge['name']) ?> bridge<?= $key !== '' ? ' for ' . View::e($key) : '' ?>">Download</a>
                  <?php endif; ?>
                </div>
              </li>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endforeach; ?>
  </div>
</div>
