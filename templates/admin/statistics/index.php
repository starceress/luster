<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Statistics page (StatisticsController), from the whole picture down to the
 detail: a listing picker, a summary in one sentence, Growth (two charts, the month
 by month table folded under them), Countries beside the listings by status, network
 and category, then each listing. Every number shown comes from ExtendedStatsRepo; a
 listing whose members couldn't be counted shows a dash, never 0. Countries and each
 listing draw their bars inside the table (StatsChart::bar()), so the table is the chart.
*/
use Luster\Core\View;
use Luster\Support\StatsChart;

$b = rtrim(View::e($base_url), '/');

/** @var array<int, string> $names */
$picked = (int) $listing_id;

// The page's own address with one choice changed; a default is left out.
$statsUrl = static function (int $listingId, string $window) use ($b): string {
    $query = array_filter(['listing_id' => $listingId > 0 ? (string) $listingId : '', 'months' => $window !== '12' ? $window : '']);

    return $b . '/admin/statistics' . ($query === [] ? '' : '?' . http_build_query($query));
};

$monthLabel = static function (string $ym): string {
    [$y, $m] = array_map('intval', explode('-', $ym));

    return date('M Y', mktime(0, 0, 0, $m, 1, $y));
};

$num = static fn(int $n): string => number_format($n);

$nameOf = static fn(int $id): string => $names[$id] ?? ('Listing #' . $id);

$dateFormat = $admin_date_format ?? 'j M Y';

$statusLabels  = ['current' => 'Current', 'upcoming' => 'Upcoming', 'troubled' => 'Troubled', 'past' => 'Past'];
$networkLabels = ['TFL' => 'TFL', 'TAFL' => 'TAFL', 'none' => 'No network'];
$windowLabels  = ['12' => '12 months', '24' => '24 months', 'all' => 'All time'];

$notCounted = $listings['not_counted'] ?? ['no_storage' => [], 'unreadable' => []];
$reasons    = [];
foreach ($listings['rows'] ?? [] as $row) {
    $reasons[(int) $row['id']] = (string) $row['reason'];
}
?>

<?php if ($error !== ''): ?>
  <div class="callout callout-err" role="status"><?= View::icon('alert') ?><div><?= View::e($error) ?></div></div>
<?php elseif ($names === []): ?>
  <div class="callout callout-info"><?= View::icon('notes') ?><div>There are no listings yet, so there's nothing to count. Add one under <a href="<?= $b ?>/admin/listings" class="link">Owned</a>.</div></div>
<?php else: ?>

<?php
  // The summary's numbers. Only listings whose members were counted add to them.
  $countedRows     = array_values(array_filter($listings['rows'], static fn(array $r): bool => $r['approved'] !== null));
  $approvedTotal   = (int) $countries['approved'];
  $countryCount    = (int) $countries['distinct'];
  $listingCount    = count($listings['rows']);
  $pendingTotal    = array_sum(array_map(static fn(array $r): int => (int) $r['pending'], $countedRows));
  $joinedThisMonth = $growth['months'] === [] ? 0 : (int) end($growth['months']);
  $newestDates     = array_filter(array_map(static fn(array $r): string => (string) $r['newest'], $countedRows));
  $newest          = $newestDates === [] ? null : max($newestDates);
  $pendingUrl      = $b . '/admin/members?' . ($picked > 0 ? 'listing_id=' . $picked . '&amp;' : '') . 'status=pending';
?>

<!-- ──── PICKER: WHICH LISTINGS ──────────────────────────────────────── -->
<div class="toolbar">
  <form method="GET" action="<?= $b ?>/admin/statistics" class="filter-row">
    <label for="stats-listing" class="sr-only">Listing</label>
    <div class="select-wrap">
      <select name="listing_id" id="stats-listing" class="form">
        <option value=""<?= $picked === 0 ? ' selected' : '' ?>>All listings</option>
        <?php foreach ($names as $id => $name): ?>
          <option value="<?= (int) $id ?>"<?= (int) $id === $picked ? ' selected' : '' ?>><?= View::e($name) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php if ($months !== '12'): ?>
      <input type="hidden" name="months" value="<?= View::e($months) ?>">
    <?php endif; ?>
    <button type="submit" class="btn btn-secondary btn-sm">Show</button>
    <?php if ($picked > 0): ?>
      <a href="<?= View::e($statsUrl(0, $months)) ?>" class="btn btn-quaternary btn-sm">All listings</a>
    <?php endif; ?>
  </form>
</div>

<!-- ──── SUMMARY: THE WHOLE PICTURE IN ONE SENTENCE ──────────────────── -->
<div class="stats-summary">
  <p class="stats-summary-line">
    <?php if ($approvedTotal === 0): ?>
      No approved members yet
    <?php else: ?>
      <strong><?= $num($approvedTotal) ?></strong> <?= $approvedTotal === 1 ? 'member' : 'members' ?>
      <?php if ($countryCount > 0): ?>
        from <strong><?= $num($countryCount) ?></strong> <?= $countryCount === 1 ? 'country' : 'countries' ?>
      <?php endif; ?>
      <?php if ($picked === 0): ?>
        across <strong><?= $num($listingCount) ?></strong> <?= $listingCount === 1 ? 'listing' : 'listings' ?>
      <?php endif; ?>
    <?php endif; ?>
  </p>
  <p class="stats-summary-sub">
    <?php if ($pendingTotal > 0): ?>
      <a href="<?= $pendingUrl ?>" class="link"><?= $num($pendingTotal) ?> <?= $pendingTotal === 1 ? 'member is' : 'members are' ?> waiting for approval</a>.
    <?php else: ?>
      Nobody is waiting for approval.
    <?php endif; ?>
    <?php if ($joinedThisMonth > 0): ?>
      <?= $num($joinedThisMonth) ?> joined this month so far.
    <?php elseif ($newest !== null): ?>
      Nobody has joined yet this month; the newest member joined on <?= View::e(date($dateFormat, (int) strtotime($newest))) ?>.
    <?php else: ?>
      Nobody has joined yet this month.
    <?php endif; ?>
  </p>
  <p class="stats-summary-note">Counts are memberships, not people: someone in three of your listings counts three times.</p>
</div>

<?php if ($notCounted['no_storage'] !== [] || $notCounted['unreadable'] !== []): ?>
  <div class="callout callout-warn" role="status">
    <?= View::icon('alert') ?>
    <div>
      Not counted here:
      <ul class="callout-list">
        <?php foreach ($notCounted['no_storage'] as $id): ?>
          <li><?= View::e($nameOf((int) $id)) ?>: it has no member table.</li>
        <?php endforeach; ?>
        <?php foreach ($notCounted['unreadable'] as $id): ?>
          <li><?= View::e($nameOf((int) $id)) ?>: its member table couldn't be read (<?= View::e($reasons[(int) $id] ?? 'database error') ?>).</li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
<?php endif; ?>

<!-- ──── GROWTH ──────────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-head">
    <?= View::icon('members') ?> Growth
    <div class="stats-window" role="group" aria-label="Growth over">
      <?php foreach ($windowLabels as $window => $label): ?>
        <?php $current = $months === (string) $window; ?>
        <a href="<?= View::e($statsUrl($picked, (string) $window)) ?>" class="pg-link<?= $current ? ' active' : '' ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= View::e($label) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php
    $first = $growth['first'];
    $last  = $growth['last'];
    $total = (int) $growth['baseline'];

    // The two charts: what joined each month, and the total after it. One scale each.
    $joinedPoints = [];
    $totalPoints  = [];
    $running      = $total;
    foreach ($growth['months'] as $ym => $joined) {
        $running       += (int) $joined;
        $label          = $monthLabel((string) $ym) . ((string) $ym === $last ? ' (so far)' : '');
        $joinedPoints[] = ['label' => $label, 'value' => (int) $joined];
        $totalPoints[]  = ['label' => $label, 'value' => $running];
    }
    $monthTicks = StatsChart::monthTicks(array_map('strval', array_keys($growth['months'])));
    $joinedVals = array_column($joinedPoints, 'value');
    $span       = $monthLabel($first) . ' to ' . $monthLabel($last) . ' so far';
  ?>
  <div class="card-body">
    <div class="stats-growth-charts">
      <div>
        <div class="section-label">Joined each month</div>
        <?= StatsChart::columns($joinedPoints, $monthTicks, 'Members who joined each month, ' . $span . ': from ' . number_format($joinedVals === [] ? 0 : min($joinedVals)) . ' to ' . number_format($joinedVals === [] ? 0 : max($joinedVals)) . ' a month.') ?>
      </div>
      <div>
        <div class="section-label">Total members</div>
        <?= StatsChart::line($totalPoints, $monthTicks, 'Total members after each month, ' . $span . ': ' . number_format($totalPoints[0]['value'] ?? 0) . ' after the first, ' . number_format($running) . ' now.') ?>
      </div>
    </div>

    <div class="stats-notes">
      <?php if ((int) $growth['baseline'] > 0): ?>
        <p><?= $num((int) $growth['baseline']) ?> joined before <?= View::e($monthLabel($first)) ?>, so the total starts there.</p>
      <?php endif; ?>
      <?php if ((int) $growth['undated'] > 0): ?>
        <p><?= $num((int) $growth['undated']) ?> <?= (int) $growth['undated'] === 1 ? 'member has' : 'members have' ?> no join date Luster can use (common after an import), so <?= (int) $growth['undated'] === 1 ? "it isn't" : "they aren't" ?> in any month or in the totals above.</p>
      <?php endif; ?>
      <p>Growth counts today's members by the day they joined. Members who left aren't in it, so a month can look smaller now than it did at the time.</p>
    </div>

    <details class="form-details stats-details">
      <summary>Month by month</summary>
      <div class="form-details-body table-wrap">
        <table class="data-table stats-table">
          <caption class="sr-only">Members who joined each month, <?= View::e($monthLabel($first)) ?> to <?= View::e($monthLabel($last)) ?> so far, and the total after each month</caption>
          <thead><tr><th scope="col">Month</th><th scope="col" class="table-num">Joined</th><th scope="col" class="table-num">Total</th></tr></thead>
          <tbody>
            <?php foreach ($growth['months'] as $ym => $joined): ?>
              <?php $total += (int) $joined; ?>
              <tr>
                <td><?= View::e($monthLabel((string) $ym)) ?><?= (string) $ym === $last ? ' <span class="text-muted">(so far)</span>' : '' ?></td>
                <td class="table-num"><?= $num((int) $joined) ?></td>
                <td class="table-num"><?= $num($total) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </details>
  </div>
</div>

<div class="stats-pair">

<!-- ──── COUNTRIES ───────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-head"><?= View::icon('www') ?> Countries</div>
  <?php $approved = (int) $countries['approved']; ?>
  <?php if ($approved === 0): ?>
    <div class="card-body"><p class="text-muted">No approved members yet.</p></div>
  <?php else: ?>
    <?php
      $share = static fn(int $n): string => $n > 0 && $n * 200 < $approved ? 'under 1%' : round($n / $approved * 100) . '%';

      // Every row of the table, the two that aren't countries last; their bars are muted.
      $countryRows = array_map(static fn(array $r): array => ['label' => (string) $r['country'], 'count' => (int) $r['count'], 'muted' => false], $countries['rows']);
      if ((int) $countries['elsewhere'] > 0) {
          $countryRows[] = ['label' => 'Everywhere else', 'count' => (int) $countries['elsewhere'], 'muted' => true];
      }
      if ((int) $countries['none'] > 0) {
          $countryRows[] = ['label' => 'No country given', 'count' => (int) $countries['none'], 'muted' => true];
      }
      $countryMax = max([0, ...array_column($countryRows, 'count')]);
    ?>
    <div class="table-wrap">
      <table class="data-table stats-table">
        <caption class="sr-only">Approved members by country, most first</caption>
        <thead><tr><th scope="col">Country</th><th scope="col" class="stats-bar-head">Members</th><th scope="col" class="table-num">Share</th></tr></thead>
        <tbody>
          <?php foreach ($countryRows as $row): ?>
            <tr>
              <td<?= $row['muted'] ? ' class="text-muted"' : '' ?>><?= View::e($row['label']) ?></td>
              <td class="stats-bar-cell stats-bar-cell--wide"><span class="stats-bar-wrap"><?= StatsChart::bar($row['count'], $countryMax, $row['muted']) ?><span class="stats-bar-num"><?= $num($row['count']) ?></span></span></td>
              <td class="table-num"><?= $share($row['count']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="card-body"><p class="text-muted">Spellings that differ only in capitals or spaces are counted together, under the one most members used.</p></div>
  <?php endif; ?>
</div>

<!-- ──── LISTINGS BY STATUS, NETWORK AND CATEGORY ────────────────────── -->
<div class="card">
  <div class="card-head"><?= View::icon('tag') ?> Listings</div>
  <div class="card-body">
    <div class="stats-tally-pair">
      <div>
        <div class="section-label">By status</div>
        <table class="data-table data-table--key-value stats-table">
          <caption class="sr-only">Listings by status</caption>
          <tbody>
            <?php foreach ($statusLabels as $key => $label): ?>
              <tr><td><?= View::e($label) ?></td><td><?= $num((int) ($listings['status'][$key] ?? 0)) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div>
        <div class="section-label">By network</div>
        <table class="data-table data-table--key-value stats-table">
          <caption class="sr-only">Listings by network</caption>
          <tbody>
            <?php foreach ($networkLabels as $key => $label): ?>
              <tr><td><?= View::e($label) ?></td><td><?= $num((int) ($listings['network'][$key] ?? 0)) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="section-label">By category</div>
    <table class="data-table data-table--key-value stats-table">
      <caption class="sr-only">Listings by category</caption>
      <tbody>
        <?php foreach ($listings['categories'] as $category): ?>
          <tr>
            <?php $network = (string) $category['network']; ?>
            <td><?= View::e((string) $category['name']) ?><?php if ($network !== '' && strcasecmp($network, 'custom') !== 0): ?> <span class="text-muted">(<?= View::e($network) ?>)</span><?php endif; ?></td>
            <td><?= $num((int) $category['count']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if ((int) $listings['no_category'] > 0): ?>
          <tr><td>No category</td><td><?= $num((int) $listings['no_category']) ?></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <p class="text-muted mt-md">A listing in two categories counts in both, so these can add up to more than your listings.</p>
  </div>
</div>

</div>

<!-- ──── EACH LISTING ────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-head"><?= View::icon('star') ?> Each listing</div>
  <?php
    // Most members first, then by name; listings that couldn't be counted (null) go last.
    $listingRows = $listings['rows'];
    usort($listingRows, static fn(array $x, array $y): int => [$y['approved'] ?? -1, mb_strtolower($nameOf((int) $x['id']))] <=> [$x['approved'] ?? -1, mb_strtolower($nameOf((int) $y['id']))]);
    $listingMax = max([0, ...array_map(static fn(array $r): int => (int) $r['approved'], $countedRows)]);
  ?>
  <div class="table-wrap">
    <table class="data-table mem-table">
      <caption class="sr-only">Each listing: its status, network, approved and pending members, how many countries they're from, and the newest member's join date</caption>
      <thead>
        <tr>
          <th scope="col">Listing</th><th scope="col">Status</th><th scope="col">Network</th>
          <th scope="col" class="stats-bar-head">Members</th><th scope="col" class="table-num">Pending</th>
          <th scope="col" class="table-num">Countries</th><th scope="col">Newest member</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($listingRows as $row): ?>
          <?php $counted = $row['approved'] !== null; ?>
          <tr>
            <td data-label="Listing">
              <a href="<?= $b ?>/admin/members?listing_id=<?= (int) $row['id'] ?>&amp;status=all" class="link"><?= View::e($nameOf((int) $row['id'])) ?></a>
              <?php if ($row['shared_with'] !== []): ?>
                <br><span class="text-muted">Shares its member table with <?= View::e(implode(', ', array_map(static fn($id): string => $nameOf((int) $id), $row['shared_with']))) ?>, so those members count for each.</span>
              <?php endif; ?>
            </td>
            <td class="nowrap" data-label="Status"><?= View::e($statusLabels[$row['status']] ?? (string) $row['status']) ?></td>
            <td class="nowrap" data-label="Network"><?= View::e($networkLabels[$row['network']] ?? (string) $row['network']) ?></td>
            <?php if ($counted): ?>
              <td class="stats-bar-cell" data-label="Members"><span class="stats-bar-wrap"><?= StatsChart::bar((int) $row['approved'], $listingMax) ?><span class="stats-bar-num"><?= $num((int) $row['approved']) ?></span></span></td>
              <td class="table-num" data-label="Pending"><?= $num((int) $row['pending']) ?></td>
              <td class="table-num" data-label="Countries"><?= $num((int) $row['countries']) ?></td>
              <td data-label="Newest member"><?= $row['newest'] !== null ? View::e(date($dateFormat, (int) strtotime((string) $row['newest']))) : '<span class="text-muted">' . ((int) $row['approved'] === 0 ? 'No members yet' : 'No join date') . '</span>' ?></td>
            <?php else: ?>
              <td class="table-num" data-label="Members"><span aria-hidden="true">&mdash;</span><span class="sr-only">Not counted</span></td>
              <td class="table-num" data-label="Pending"><span aria-hidden="true">&mdash;</span><span class="sr-only">Not counted</span></td>
              <td class="table-num" data-label="Countries"><span aria-hidden="true">&mdash;</span><span class="sr-only">Not counted</span></td>
              <td data-label="Newest member"><span class="text-muted"><?= $row['state'] === 'no_storage' ? 'No member table' : "Couldn't be read" ?></span></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php endif; ?>
