<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The admin Search page: a search box, then one card per kind of record with its total,
 each result a link to the record. $results comes from Support\AdminSearch::run().
*/

use Luster\Core\View;
use Luster\Support\AdminSearch;

$base    = rtrim((string) $base_url, '/');
$query   = (string) $results['query'];
$kind    = (string) $results['kind'];
$groups  = $results['groups'];
$byEmail = (bool) $results['by_email'];

$searchUrl = static function (string $kind = '', int $page = 1) use ($base, $query): string {
    $params = ['q' => $query];
    if ($kind !== '') {
        $params['kind'] = $kind;
    }
    if ($page > 1) {
        $params['page'] = $page;
    }

    return $base . '/admin/search?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
};

$titles = [
    'listings'   => ['Listings', 'listing', 'listings'],
    'members'    => [$byEmail ? 'Members With This Email' : 'Members', 'member', 'members'],
    'affiliates' => ['Affiliates', 'affiliate', 'affiliates'],
    'joined'     => ['Joined Listings', 'joined listing', 'joined listings'],
];
$badges = [
    'approved' => ['Approved', 'badge-current'],
    'pending'  => ['Pending', 'badge-pending'],
    'rejected' => ['Rejected', 'badge-error'],
    'inactive' => ['Inactive', 'badge-inactive'],
];

$anything = false;
foreach ($groups as $group) {
    if ($group['total'] > 0 || $group['problems'] !== []) {
        $anything = true;
    }
}
?>
<div class="filter-panel is-open">
  <form method="GET" action="<?= View::e($base . '/admin/search') ?>" class="filter-row" role="search">
    <div class="search-field-wrap">
      <?= View::icon('search', ['class' => 'search-field-icon', 'aria-hidden' => 'true']) ?>
      <input type="search" name="q" class="form" aria-label="Search listings, members, affiliates and joined listings"
             placeholder="Search listings, members, affiliates and joined listings&hellip;" value="<?= View::e($query) ?>">
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Search</button>
  </form>
  <p class="form-hint mt-sm mb-0">Type a member's full email address to see every listing they're in.</p>
</div>

<?php if ($results['problem'] !== ''): ?>
  <div class="callout callout-warn"><?= View::e($results['problem']) ?></div>
<?php endif; ?>

<?php if ($kind !== '' && $query !== ''): ?>
  <div class="page-topbar">
    <a href="<?= View::e($searchUrl()) ?>" class="link">&larr; All results for &ldquo;<?= View::e($query) ?>&rdquo;</a>
  </div>
<?php endif; ?>

<?php if ($groups !== [] && !$anything): ?>
  <div class="card empty">
    <?= View::icon('search', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
    <div><strong>No <?= $kind === '' ? 'listings, members, affiliates or joined listings' : View::e($titles[$kind][2]) ?> match &ldquo;<?= View::e($query) ?>&rdquo;.</strong></div>
  </div>
<?php endif; ?>

<?php foreach ($groups as $groupKind => $group): ?>
  <?php foreach ($group['problems'] as $problem): ?>
    <div class="callout callout-err"><?= View::e($problem) ?></div>
  <?php endforeach; ?>
  <?php if ($group['total'] === 0) { continue; } ?>
  <?php
    [$title, , $many] = $titles[$groupKind];
    $from = ($group['page'] - 1) * AdminSearch::PER_PAGE + 1;
    $to   = $from + count($group['items']) - 1;
  ?>
  <div class="card mb-xl" id="search-<?= View::e($groupKind) ?>">
    <div class="card-head">
      <?= View::e($title) ?>
      <span class="card-head-sub">
        <?= number_format($group['total']) ?> found<?php if ($group['total'] > count($group['items']) && $group['items'] !== []): ?>, showing <?= $from ?>&#8211;<?= $to ?><?php endif; ?>
      </span>
    </div>

    <?php if ($group['items'] !== []): ?>
    <div class="table-wrap">
    <table class="data-table mem-table">
      <thead>
        <tr>
          <?php if ($groupKind === 'listings'): ?>
            <th>Subject</th><th>Title</th>
          <?php elseif ($groupKind === 'members'): ?>
            <th>Name</th><th>Email</th><th>Listing</th><th>Status</th>
          <?php elseif ($groupKind === 'affiliates'): ?>
            <th>Name</th><th>Website</th><th>Status</th>
          <?php else: ?>
            <th>Name</th><th>Website</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($group['items'] as $item): ?>
        <tr>
        <?php if ($groupKind === 'listings'): ?>
          <td data-label="Subject"><a href="<?= View::e($base . '/admin/listings/' . (int) $item['id'] . '/edit') ?>" class="link"><b><?= View::e($item['subject'] !== '' ? $item['subject'] : $item['title']) ?></b></a></td>
          <td data-label="Title"><?= View::e($item['title']) ?></td>
        <?php elseif ($groupKind === 'members'): ?>
          <?php $badge = $badges[$item['status']] ?? $badges['pending']; ?>
          <td data-label="Name"><a href="<?= View::e($base . '/admin/members/' . (int) $item['listing_id'] . '/edit?email=' . rawurlencode($item['email'])) ?>" class="link"><b><?= View::e($item['name'] !== '' ? $item['name'] : $item['email']) ?></b></a></td>
          <td data-label="Email"><?= View::e($item['email']) ?></td>
          <td data-label="Listing"><?= View::e($item['listing']) ?></td>
          <td data-label="Status"><span class="badge <?= $badge[1] ?>"><?= $badge[0] ?></span></td>
        <?php elseif ($groupKind === 'affiliates'): ?>
          <?php $badge = $badges[$item['status']] ?? $badges['pending']; ?>
          <td data-label="Name"><a href="<?= View::e($base . '/admin/affiliates/' . (int) $item['id'] . '/edit') ?>" class="link"><b><?= View::e($item['name'] !== '' ? $item['name'] : $item['url']) ?></b></a></td>
          <td data-label="Website"><?= View::e($item['url']) ?></td>
          <td data-label="Status"><span class="badge <?= $badge[1] ?>"><?= $badge[0] ?></span></td>
        <?php else: ?>
          <td data-label="Name"><a href="<?= View::e($base . '/admin/joined/' . (int) $item['id'] . '/edit') ?>" class="link"><b><?= View::e($item['name'] !== '' ? $item['name'] : $item['url']) ?></b></a></td>
          <td data-label="Website"><?= View::e($item['url']) ?></td>
        <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>

    <?php if ($kind === '' && $group['pages'] > 1): ?>
      <div class="actions-row actions-row--right mt-md">
        <a href="<?= View::e($searchUrl($groupKind, 2)) ?>" class="btn btn-quaternary btn-sm">Next <?= AdminSearch::PER_PAGE ?> <?= View::e($many) ?> &rarr;</a>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($kind !== '') {
      $pg_current = $group['page'];
      $pg_total   = $group['pages'];
      $pg_url     = static fn (int $p): string => $searchUrl($groupKind, max(1, $p));
      include LUSTER_BASE . '/templates/admin/_pagination.php';
  } ?>
<?php endforeach; ?>
