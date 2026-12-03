<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Statistics page (StatisticsController): a listing picker, then three cards,
 Growth, Countries and Listings, each a plain table. Every number shown comes from
 ExtendedStatsRepo; a listing whose members couldn't be counted shows a dash, never 0.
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

$statusLabels  = ['current' => 'Current', 'upcoming' => 'Upcoming', 'troubled' => 'Troubled', 'past' => 'Past'];
$networkLabels = ['TFL' => 'TFL', 'TAFL' => 'TAFL', 'none' => 'No network'];
$windowLabels  = ['12' => '12 months', '24' => '24 months', 'all' => 'All time'];

$notCounted = $listings['not_counted'] ?? ['no_storage' => [], 'unreadable' => []];
$reasons    = [];
foreach ($listings['rows'] ?? [] as $row) {
    $reasons[(int) $row['id']] = (string) $row['reason'];
}
?>

<p class="text-muted mb-lg">Counts are memberships, not people: someone in three of your listings counts three times.</p>

<?php if ($error !== ''): ?>
  <div class="callout callout-err" role="status"><?= View::icon('alert') ?><div><?= View::e($error) ?></div></div>
<?php elseif ($names === []): ?>
  <div class="callout callout-info"><?= View::icon('notes') ?><div>There are no listings yet, so there's nothing to count. Add one under <a href="<?= $b ?>/admin/listings" class="link">Owned</a>.</div></div>
<?php else: ?>

<!-- ──── PICKERS: WHICH LISTINGS, HOW FAR BACK ───────────────────────── -->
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
    <label for="stats-months" class="sr-only">Growth over</label>
    <div class="select-wrap">
      <select name="months" id="stats-months" class="form">
        <?php foreach ($windowLabels as $window => $label): ?>
          <option value="<?= View::e((string) $window) ?>"<?= $months === (string) $window ? ' selected' : '' ?>>Growth: <?= View::e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Show</button>
    <?php if ($picked > 0): ?>
      <a href="<?= View::e($statsUrl(0, $months)) ?>" class="btn btn-quaternary btn-sm">All listings</a>
    <?php endif; ?>
  </form>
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
  <div class="card-head"><?= View::icon('members') ?> Growth <span class="card-head-sub"><?= View::e($windowLabels[$months]) ?></span></div>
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
    <div class="section-label">Joined each month</div>
    <?= StatsChart::columns($joinedPoints, $monthTicks, 'Members who joined each month, ' . $span . ': from ' . number_format($joinedVals === [] ? 0 : min($joinedVals)) . ' to ' . number_format($joinedVals === [] ? 0 : max($joinedVals)) . ' a month.') ?>
    <div class="section-label">Total members</div>
    <?= StatsChart::line($totalPoints, $monthTicks, 'Total members after each month, ' . $span . ': ' . number_format($totalPoints[0]['value'] ?? 0) . ' after the first, ' . number_format($running) . ' now.') ?>
  </div>
  <div class="table-wrap">
    <table class="data-table mem-table">
      <caption class="sr-only">Members who joined each month, <?= View::e($monthLabel($first)) ?> to <?= View::e($monthLabel($last)) ?> so far, and the total after each month</caption>
      <thead><tr><th scope="col">Month</th><th scope="col" class="table-num">Joined</th><th scope="col" class="table-num">Total</th></tr></thead>
      <tbody>
        <?php foreach ($growth['months'] as $ym => $joined): ?>
          <?php $total += (int) $joined; ?>
          <tr>
            <td data-label="Month"><?= View::e($monthLabel((string) $ym)) ?><?= (string) $ym === $last ? ' <span class="text-muted">(so far)</span>' : '' ?></td>
            <td class="table-num" data-label="Joined"><?= $num((int) $joined) ?></td>
            <td class="table-num" data-label="Total"><?= $num($total) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="card-body">
    <?php if ((int) $growth['baseline'] > 0): ?>
      <p><?= $num((int) $growth['baseline']) ?> joined before <?= View::e($monthLabel($first)) ?>, so the total starts there.</p>
    <?php endif; ?>
    <?php if ((int) $growth['undated'] > 0): ?>
      <p><?= $num((int) $growth['undated']) ?> <?= (int) $growth['undated'] === 1 ? 'member has' : 'members have' ?> no join date Luster can use (common after an import), so <?= (int) $growth['undated'] === 1 ? "it isn't" : "they aren't" ?> in any month or in the totals above.</p>
    <?php endif; ?>
    <p class="text-muted">Growth counts today's members by the day they joined. Members who left aren't in it, so a month can look smaller now than it did at the time.</p>
  </div>
</div>

<!-- ──── COUNTRIES ───────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-head"><?= View::icon('www') ?> Countries</div>
  <?php $approved = (int) $countries['approved']; ?>
  <?php if ($approved === 0): ?>
    <div class="card-body"><p class="text-muted">No approved members yet.</p></div>
  <?php else: ?>
    <?php $share = static fn(int $n): string => $n > 0 && $n * 200 < $approved ? 'under 1%' : round($n / $approved * 100) . '%'; ?>
    <?php
      $countryRows = array_map(static fn(array $r): array => ['label' => (string) $r['country'], 'value' => (int) $r['count']], $countries['rows']);
      if ((int) $countries['elsewhere'] > 0) {
          $countryRows[] = ['label' => 'Everywhere else', 'value' => (int) $countries['elsewhere']];
      }
      if ((int) $countries['none'] > 0) {
          $countryRows[] = ['label' => 'No country given', 'value' => (int) $countries['none']];
      }
      $topCountry = $countries['rows'][0] ?? null;
    ?>
    <div class="card-body">
      <?= StatsChart::rows($countryRows, 'Approved members by country, most first' . ($topCountry !== null ? ': ' . $topCountry['country'] . ' has the most, ' . number_format((int) $topCountry['count']) . ' of ' . number_format($approved) . '.' : '.')) ?>
    </div>
    <div class="table-wrap">
      <table class="data-table mem-table">
        <caption class="sr-only">Approved members by country, most first</caption>
        <thead><tr><th scope="col">Country</th><th scope="col" class="table-num">Members</th><th scope="col" class="table-num">Share</th></tr></thead>
        <tbody>
          <?php foreach ($countries['rows'] as $row): ?>
            <tr>
              <td data-label="Country"><?= View::e((string) $row['country']) ?></td>
              <td class="table-num" data-label="Members"><?= $num((int) $row['count']) ?></td>
              <td class="table-num" data-label="Share"><?= $share((int) $row['count']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if ((int) $countries['elsewhere'] > 0): ?>
            <tr>
              <td data-label="Country">Everywhere else</td>
              <td class="table-num" data-label="Members"><?= $num((int) $countries['elsewhere']) ?></td>
              <td class="table-num" data-label="Share"><?= $share((int) $countries['elsewhere']) ?></td>
            </tr>
          <?php endif; ?>
          <?php if ((int) $countries['none'] > 0): ?>
            <tr>
              <td data-label="Country">No country given</td>
              <td class="table-num" data-label="Members"><?= $num((int) $countries['none']) ?></td>
              <td class="table-num" data-label="Share"><?= $share((int) $countries['none']) ?></td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <div class="card-body"><p class="text-muted">Spellings that differ only in capitals or spaces are counted together, under the one most members used.</p></div>
  <?php endif; ?>
</div>

<!-- ──── LISTINGS ────────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-head"><?= View::icon('star') ?> Listings</div>
  <?php
    $listingBars = [];
    foreach ($listings['rows'] as $row) {
        if ($row['approved'] !== null) {
            $listingBars[] = ['label' => $nameOf((int) $row['id']), 'value' => (int) $row['approved']];
        }
    }
    usort($listingBars, static fn(array $a, array $b): int => [$b['value'], $a['label']] <=> [$a['value'], $b['label']]);
  ?>
  <?php if ($listingBars !== []): ?>
    <div class="card-body">
      <div class="section-label">Members per listing</div>
      <?= StatsChart::rows($listingBars, 'Approved members per listing, most first: ' . $listingBars[0]['label'] . ' has the most, ' . number_format($listingBars[0]['value']) . '.') ?>
    </div>
  <?php endif; ?>
  <div class="table-wrap">
    <table class="data-table mem-table">
      <caption class="sr-only">Each listing: its status, network, approved and pending members, how many countries they're from, and the newest member's join date</caption>
      <thead>
        <tr>
          <th scope="col">Listing</th><th scope="col">Status</th><th scope="col">Network</th>
          <th scope="col" class="table-num">Members</th><th scope="col" class="table-num">Pending</th>
          <th scope="col" class="table-num">Countries</th><th scope="col">Newest member</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($listings['rows'] as $row): ?>
          <?php $counted = $row['approved'] !== null; ?>
          <tr>
            <td data-label="Listing">
              <a href="<?= $b ?>/admin/members?listing_id=<?= (int) $row['id'] ?>&amp;status=all" class="link"><?= View::e($nameOf((int) $row['id'])) ?></a>
              <?php if ($row['shared_with'] !== []): ?>
                <br><span class="text-muted">Shares its member table with <?= View::e(implode(', ', array_map(static fn($id): string => $nameOf((int) $id), $row['shared_with']))) ?>, so those members count for each.</span>
              <?php endif; ?>
            </td>
            <td data-label="Status"><?= View::e($statusLabels[$row['status']] ?? (string) $row['status']) ?></td>
            <td data-label="Network"><?= View::e($networkLabels[$row['network']] ?? (string) $row['network']) ?></td>
            <?php if ($counted): ?>
              <td class="table-num" data-label="Members"><?= $num((int) $row['approved']) ?></td>
              <td class="table-num" data-label="Pending"><?= $num((int) $row['pending']) ?></td>
              <td class="table-num" data-label="Countries"><?= $num((int) $row['countries']) ?></td>
              <td data-label="Newest member"><?= $row['newest'] !== null ? View::e(date($admin_date_format ?? 'j M Y', (int) strtotime((string) $row['newest']))) : '<span class="text-muted">' . ((int) $row['approved'] === 0 ? 'No members yet' : 'No join date') . '</span>' ?></td>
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

  <div class="card-body">
    <div class="section-label">By status</div>
    <table class="data-table data-table--key-value">
      <caption class="sr-only">Listings by status</caption>
      <tbody>
        <?php foreach ($statusLabels as $key => $label): ?>
          <tr><td><?= View::e($label) ?></td><td><?= $num((int) ($listings['status'][$key] ?? 0)) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card-body">
    <div class="section-label">By network</div>
    <table class="data-table data-table--key-value">
      <caption class="sr-only">Listings by network</caption>
      <tbody>
        <?php foreach ($networkLabels as $key => $label): ?>
          <tr><td><?= View::e($label) ?></td><td><?= $num((int) ($listings['network'][$key] ?? 0)) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card-body">
    <div class="section-label">By category</div>
    <table class="data-table data-table--key-value">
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
    <p class="text-muted">A listing in two categories counts in both, so these can add up to more than your listings.</p>
  </div>
</div>

<?php endif; ?>
