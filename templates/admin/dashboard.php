<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin dashboard. Displays a welcome block with a live greeting and quick-action
 buttons, danger/warning banners for pending items, the "Collective at a Glance"
 summary card with listing counts, member stats, growth indicators, top countries,
 recent members, recent activity, and stale-listing alerts.
*/
use Luster\Core\UpdateStatus;
use Luster\Core\View;
$b = rtrim(View::e($base_url), '/');

if (!function_exists('dashTimeAgo')) {
    function dashTimeAgo(string $dt): string
    {
        $diff = max(0, time() - (int) strtotime($dt));
        if ($diff < 60)    return 'just now';
        if ($diff < 3600)  return floor($diff / 60) . 'm ago';
        if ($diff < 86400) return floor($diff / 3600) . 'h ago';
        return floor($diff / 86400) . 'd ago';
    }
}

$newestMember        = $recent_members[0] ?? null;
$growthDiff          = $growth_this_month - $growth_last_month;
?>

<!-- ──── WELCOME BLOCK ───────────────────────────────────────────────── -->
<div class="welcome-block">
  <div class="actions-row welcome-actions">
    <a href="<?= $b ?>/admin/listings/add" class="btn btn-primary btn-sm">
      <?= View::icon('add') ?> Add Owned Listing
    </a>
    <a href="<?= $b ?>/admin/joined/add" class="btn btn-secondary btn-sm">
     <?= View::icon('add') ?> Add Joined Listing
    </a>
  </div>
  <div class="welcome-text">
    <div class="welcome-sub" id="live-datetime"></div>
    <div class="welcome-title"><?= View::e($welcome_greeting) ?></div>
    <div class="welcome-sub">
      <?php
        $_wParts = [];
        if ($total_pending > 0) {
            $n = (int) $total_pending;
            $_wParts[] = '<strong>' . $n . ' pending member' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        if (($pending_updates ?? 0) > 0) {
            $n = (int) $pending_updates;
            $_wParts[] = '<strong>' . $n . ' member update' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        if (!empty($stale_listings)) {
            $n = count($stale_listings);
            $_wParts[] = '<strong>' . $n . ' neglected listing' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        if (($pending_affiliates ?? 0) > 0) {
            $n = (int) $pending_affiliates;
            $_wParts[] = '<strong>' . $n . ' affiliate application' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        if (($pending_codes ?? 0) > 0) {
            $n = (int) $pending_codes;
            $_wParts[] = '<strong>' . $n . ' donated code' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        if (($pending_adoptions ?? 0) > 0) {
            $n = (int) $pending_adoptions;
            $_wParts[] = '<strong>' . $n . ' adoption application' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        if (($pending_kim ?? 0) > 0) {
            $n = (int) $pending_kim;
            $_wParts[] = '<strong>' . $n . ' KIM sign-up' . ($n !== 1 ? 's' : '') . '</strong>';
        }
        $_wCount = count($_wParts);
        if ($_wCount === 0) {
            $_wSentence = 'Everything is up to date!';
        } elseif ($_wCount === 1) {
            $_wSentence = 'You have ' . $_wParts[0] . ' that needs attention.';
        } elseif ($_wCount === 2) {
            $_wSentence = 'You have ' . $_wParts[0] . ' and ' . $_wParts[1] . ' that need attention.';
        } else {
            $_wLast = array_pop($_wParts);
            $_wSentence = 'You have ' . implode(', ', $_wParts) . ', and ' . $_wLast . ' that need attention.';
        }
      ?>
      <?= $_wSentence ?>
    </div>
  </div>
</div>

<!-- ──── STAT CARDS ──────────────────────────────────────────────────── -->
<div class="stats-grid stats-grid-row">

  <a href="<?= $b ?>/admin/listings" class="stat-card stat-card--link">
    <div class="stat-header"><span class="stat-icon"><?= View::icon('star') ?></span> Total Owned</div>
    <div class="stat-value"><?= (int) $total_listings ?></div>
    <div class="stat-pills">
      <?php if ($total_listings === 0): ?>
        <span class="badge badge-inactive">None yet</span>
      <?php else: ?>
        <?php if ($fan_pending > 0): ?>
          <span class="badge badge-pending"><?= (int) $fan_pending ?> Pending</span>
        <?php endif; ?>
        <?php if ($fan_upcoming > 0): ?>
          <span class="badge badge-upcoming"><?= (int) $fan_upcoming ?> Upcoming</span>
        <?php endif; ?>
        <?php if ($fan_pending === 0 && $fan_upcoming === 0): ?>
          <span class="badge badge-current">All Current</span>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </a>

  <a href="<?= $b ?>/admin/joined" class="stat-card stat-card--link">
    <div class="stat-header"><span class="stat-icon"><?= View::icon('heart') ?></span> Total Joined</div>
    <div class="stat-value"><?= (int) $total_joined ?></div>
    <div class="stat-pills">
      <?php if ($total_joined_categories > 0): ?>
        <span class="badge badge-inactive"><?= (int) $total_joined_categories ?> <?= $total_joined_categories === 1 ? 'Category' : 'Categories' ?></span>
      <?php endif; ?>
      <?php if ($total_joined_inactive > 0): ?>
        <span class="badge badge-pending"><?= (int) $total_joined_inactive ?> Pending</span>
      <?php endif; ?>
      <?php if ($total_joined === 0): ?>
        <span class="badge badge-inactive">None yet</span>
      <?php endif; ?>
    </div>
  </a>

  <a href="<?= $b ?>/admin/members" class="stat-card stat-card--link">
    <div class="stat-header"><span class="stat-icon"><?= View::icon('members') ?></span> Total Members</div>
    <div class="stat-value"><?= number_format((int) $total_members) ?></div>
    <div class="stat-pills">
      <?php if ($total_members === 0): ?>
        <span class="badge badge-inactive">None yet</span>
      <?php elseif ($member_countries > 0): ?>
        <span class="badge badge-inactive"><?= (int) $member_countries ?> <?= $member_countries === 1 ? 'Country' : 'Countries' ?></span>
      <?php endif; ?>
    </div>
  </a>

  <a href="<?= $b ?>/admin/affiliates" class="stat-card stat-card--link">
    <div class="stat-header"><span class="stat-icon"><?= View::icon('link') ?></span> Total Affiliates</div>
    <div class="stat-value"><?= (int) $total_affiliates ?></div>
    <div class="stat-pills">
      <?php if ($total_affiliates_collective > 0): ?>
        <span class="badge badge-info"><?= (int) $total_affiliates_collective ?> Collective</span>
      <?php endif; ?>
      <?php if ($total_affiliates_per_fl > 0): ?>
        <span class="badge badge-info2"><?= (int) $total_affiliates_per_fl ?> Per-FL</span>
      <?php endif; ?>
      <?php if ($total_affiliates === 0): ?>
        <span class="badge badge-inactive">None yet</span>
      <?php endif; ?>
    </div>
  </a>
</div>

<div class="overview-section-divider" aria-hidden="true"></div>

<?php if ($no_listings ?? false): ?>
<!-- ──── FIRST-TIME IMPORT CALLOUT ───────────────────────────────────── -->
<div class="onboard-callout">
  <div class="onboard-callout-heading">
    <span class="onboard-callout-sparkle">&#10022;</span>
    Getting Started
  </div>
  <p class="onboard-callout-body">
    Migrating from Enthusiast, Listing Admin, Fanatically, CodeSort, or FanUpdate? Use the Import Data Wizard brings in your listings, members, affiliates, and images in minutes.
  </p>
    <a href="<?= $b ?>/admin/import" class="btn btn-primary btn-sm">Open Import Data Wizard &rarr;</a>
    <a href="<?= $b ?>/admin/listings/add" class="btn btn-quaternary btn-sm">Add First Listing Manually&rarr;</a>
</div>
<?php endif; ?>

<!-- ──── HTTP APP URL WARNING ────────────────────────────────────────── -->
<?php if ($show_http_warning ?? false): ?>
<div class="reminder-banner">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('caution') ?></span>
    <div>
      <span class="reminder-banner-title">Your site URL uses http://</span>
      <span class="reminder-banner-msg">
        That's fine for local testing, but logins won't work correctly on a live site without HTTPS.
        <a href="<?= $b ?>/admin/settings#panel-general" class="link">Update your App URL before going live &rarr;</a>
      </span>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ──── LISTINGS WITH NO MEMBER TABLE ───────────────────────────────── -->
<?php if (!empty($no_member_table)): ?>
<div class="reminder-banner">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('caution') ?></span>
    <div>
      <span class="reminder-banner-title"><?= count($no_member_table) === 1 ? 'A listing has no member table' : 'Some listings have no member table' ?></span>
      <span class="reminder-banner-msg">
        Their members can't be shown, and nobody can join, until that's sorted. Open each one to see why:
        <?php foreach ($no_member_table as $_nmtIndex => $_nmt): ?><?= $_nmtIndex > 0 ? ', ' : '' ?><a href="<?= $b ?>/admin/listings/<?= (int) $_nmt['id'] ?>/edit" class="link"><?= View::e($_nmt['name']) ?></a><?php endforeach; ?>.
      </span>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ──── EMAILS THAT USE A PASSWORD TOKEN ────────────────────────────── -->
<?php if (($password_email_count ?? 0) > 0): ?>
<div class="reminder-banner">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('caution') ?></span>
    <div>
      <span class="reminder-banner-title"><?= $password_email_count === 1 ? 'One of your saved emails uses a password token' : (int) $password_email_count . ' of your saved emails use a password token' ?></span>
      <span class="reminder-banner-msg">
        A password sent by email stays in someone's inbox for good, so a link is safer.
        <a href="<?= $b ?>/admin/emails?tab=templates#password-emails" class="link">See which ones &rarr;</a>
      </span>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ──── TEMPLATES IN USE WITH A PROBLEM ─────────────────────────────── -->
<?php if (($template_check_problems ?? 0) > 0): ?>
<div class="reminder-banner">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('caution') ?></span>
    <div>
      <span class="reminder-banner-title"><?= $template_check_problems === 1 ? 'Fix 1 problem in your templates' : 'Fix ' . (int) $template_check_problems . ' problems in your templates' ?></span>
      <span class="reminder-banner-msg">
        Fans see these on your pages or in their emails.
        <a href="<?= $b ?>/admin/templates/check-all" class="link">See each one and how to fix it &rarr;</a>
      </span>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ──── YOUR LISTINGS ON TFL AND TAFL ───────────────────────────────── -->
<?php include __DIR__ . '/_own-listings-dashboard.php'; ?>

<!-- ──── LUSTER UPDATES ──────────────────────────────────────────────── -->
<?php if ($show_update_banner): ?>
<div class="reminder-banner reminder-banner--update">
  <div class="actions-row reminder-banner-left">
    <span class="reminder-banner-icon"><?= View::icon('sparkles') ?></span>
    <div>
      <span class="reminder-banner-title">New Luster Version Available</span>
      <span class="reminder-banner-msg">
        <strong>Version <?= View::e($update_status->latest ?? '') ?></strong> is available
        <?php if ($update_status->releaseTitle !== null
                  && !preg_match('/^(Luster\s+)?v?' . preg_quote($update_status->latest ?? '', '/') . '$/i', trim($update_status->releaseTitle))): ?>
          &mdash; <?= View::e($update_status->releaseTitle) ?>
        <?php endif; ?>
      </span>
    </div>
  </div>
  <div class="status-inline">
    <a href="<?= $b ?>/admin/update" class="btn btn-download btn-sm">
      Prepare Update &rarr;
    </a>
    <form method="POST" action="<?= $b ?>/admin/dismiss-update" class="action-form-inline">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
      <input type="hidden" name="version" value="<?= View::e($update_status->latest ?? '') ?>">
      <button type="submit" class="btn btn-quaternary btn-sm">Dismiss</button>
    </form>
  </div>
</div>

<div class="overview-section-divider" aria-hidden="true"></div>
<?php endif; ?>

<!-- ──── TO DO LIST ──────────────────────────────────────────────────── -->
<?php $hasTodo = $total_pending > 0 || !empty($stale_listings)
    || ($pending_updates ?? 0) > 0
    || ($pending_affiliates ?? 0) > 0
    || ($pending_codes ?? 0) > 0
    || ($pending_adoptions ?? 0) > 0
    || ($pending_kim ?? 0) > 0; ?>
<div class="dash-main-grid">

  <?php if ($hasTodo): ?>
  <?php $todoTotal = (int) $total_pending + count($stale_listings)
      + ($pending_updates ?? 0)
      + ($pending_affiliates ?? 0)
      + ($pending_codes ?? 0)
      + ($pending_adoptions ?? 0)
      + ($pending_kim ?? 0); ?>
  <div class="card mb-0">
    <div class="card-head"><?= View::icon('bell') ?> To Do List
      <span class="badge badge-error panel-header-badge" id="todo-total-badge"><?= $todoTotal ?></span>
    </div>

    <?php if ($total_pending > 0): ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-action">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('pending') ?></span>
          <span class="todo-toggle-title">Pending Members</span>
          <span class="badge badge-pending"><?= (int) $total_pending ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body todo-action-inner" id="todo-action">
          <span><?= (int) $total_pending ?> member<?= $total_pending !== 1 ? 's are' : ' is' ?> awaiting approval</span>
          <a href="<?= $b ?>/admin/members" class="btn btn-preview btn-sm">Review &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

    <?php if (($pending_updates ?? 0) > 0): ?>
    <?php
      // Star, Dec 15: "3 update requests are waiting for review. The oldest came in 12 days ago."
      $_puN    = (int) $pending_updates;
      $_puDays = $pending_updates_oldest_days ?? null;
      $_puAge  = $_puDays === null ? '' : ($_puDays === 0 ? 'today' : $_puDays . ' day' . ($_puDays !== 1 ? 's' : '') . ' ago');
      $_puLine = $_puN === 1
          ? '1 update request is waiting for review.' . ($_puAge !== '' ? ' It came in ' . $_puAge . '.' : '')
          : $_puN . ' update requests are waiting for review.' . ($_puAge !== '' ? ' The oldest came in ' . $_puAge . '.' : '');
    ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-updates">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('pendinginfo') ?></span>
          <span class="todo-toggle-title">Member Updates</span>
          <span class="badge badge-pending"><?= $_puN ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body todo-action-inner" id="todo-updates">
          <span><?= View::e($_puLine) ?></span>
          <a href="<?= $b ?>/admin/members?status=pending#pending-updates" class="btn btn-preview btn-sm">Review &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($stale_listings)): ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-maint">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('caution') ?></span>
          <span class="todo-toggle-title">Maintenance Needed</span>
          <span class="badge badge-pending" id="todo-maint-badge"><?= count($stale_listings) ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body" id="todo-maint">
        <?php /* Bulk-select form sits outside the per-row forms so no nesting occurs.
                  Checkboxes and "Mark Selected" use form="bulk-maint-form" to associate. */ ?>
        <form method="POST" action="<?= $b ?>/admin/maintenance/bulk-touch-updated"
              id="bulk-maint-form">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
        </form>
        <div class="todo-maint-header">
          <label class="form-check" style="font-size:var(--fs-sm)">
            <input type="checkbox" id="bulk-select-all" aria-label="Select all neglected listings">
            <span>Select all</span>
          </label>
        </div>
        <?php foreach ($stale_listings as $staleItem): ?>
        <div class="todo-mrow">
          <div class="actions-row todo-mrow-left">
            <label class="todo-mrow-check">
              <input type="checkbox" name="listing_ids[]"
                     value="<?= (int) $staleItem['listing']->id ?>"
                     form="bulk-maint-form"
                     aria-label="Select <?= View::e($staleItem['listing']->subject) ?>">
            </label>
            <a href="<?= $b ?>/admin/listings/<?= (int) $staleItem['listing']->id ?>/edit"
               class="link"><?= View::e($staleItem['listing']->subject) ?></a>
          </div>
          <div class="actions-row todo-mrow-right">
            <?php
              $daysAgo    = $staleItem['days_ago'];
              $daysColor  = ($daysAgo === null || $daysAgo >= ($overdue_threshold_days ?? 55))
                              ? 'var(--danger)'
                              : 'var(--text-dim)';
            ?>
            <span class="todo-mrow-days" style="color:<?= $daysColor ?>">
              <?php if ($daysAgo !== null): ?>
                <?= (int) $daysAgo ?> day<?= $daysAgo !== 1 ? 's' : '' ?> ago
              <?php else: ?>
                Never updated
              <?php endif; ?>
            </span>
            <form method="POST"
                  action="<?= $b ?>/admin/listings/<?= (int) $staleItem['listing']->id ?>/touch-updated"
                  class="todo-mark-form">
              <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
              <button type="submit" class="btn btn-success btn-xs">Update</button>
            </form>
          </div>
        </div>
        <?php endforeach; ?>
        <div class="todo-bulk" style="justify-content:space-between">
          <button type="submit" form="bulk-maint-form"
                  class="btn btn-tertiary btn-sm" id="bulk-mark-btn" disabled>
            Update Selected
          </button>
          <form method="POST" action="<?= $b ?>/admin/maintenance/touch-all-updated"
                data-confirm="Mark all <?= count($stale_listings) ?> neglected listing(s) as updated today?">
            <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
            <button type="submit" class="btn btn-success btn-sm">Update All &rarr;</button>
          </form>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if (($pending_affiliates ?? 0) > 0): ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-affiliates">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('link') ?></span>
          <span class="todo-toggle-title">Pending Affiliates</span>
          <span class="badge badge-pending"><?= (int) $pending_affiliates ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body todo-action-inner" id="todo-affiliates">
          <span><?= (int) $pending_affiliates ?> affiliate application<?= (int) $pending_affiliates !== 1 ? 's are' : ' is' ?> awaiting review</span>
          <a href="<?= $b ?>/admin/affiliates/pending" class="btn btn-preview btn-sm">Review &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

    <?php if (($pending_codes ?? 0) > 0): ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-codes">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('image') ?></span>
          <span class="todo-toggle-title">Pending Codes</span>
          <span class="badge badge-pending"><?= (int) $pending_codes ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body todo-action-inner" id="todo-codes">
          <span><?= (int) $pending_codes ?> code donation<?= (int) $pending_codes !== 1 ? 's are' : ' is' ?> awaiting approval</span>
          <a href="<?= $b ?>/admin/codes" class="btn btn-preview btn-sm">Review &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

    <?php if (($pending_adoptions ?? 0) > 0): ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-adoptions">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('adoptions') ?></span>
          <span class="todo-toggle-title">Pending Adoptions</span>
          <span class="badge badge-pending"><?= (int) $pending_adoptions ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body todo-action-inner" id="todo-adoptions">
          <span><?= (int) $pending_adoptions ?> adoption application<?= (int) $pending_adoptions !== 1 ? 's are' : ' is' ?> awaiting review</span>
          <a href="<?= $b ?>/admin/adoptions" class="btn btn-preview btn-sm">Review &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

    <?php if (($pending_kim ?? 0) > 0): ?>
    <div class="todo-section">
      <button class="todo-toggle" data-target="todo-kim">
        <div class="actions-row">
          <span class="todo-toggle-sigil"><?= View::icon('kim') ?></span>
          <span class="todo-toggle-title">Pending KIM Sign-Ups</span>
          <span class="badge badge-pending"><?= (int) $pending_kim ?></span>
        </div>
        <span class="todo-chev">&#9650;</span>
      </button>
      <div class="todo-body todo-action-inner" id="todo-kim">
          <span><?= (int) $pending_kim ?> Keep In Mind member<?= (int) $pending_kim !== 1 ? 's are' : ' is' ?> awaiting approval</span>
          <a href="<?= $b ?>/admin/kim" class="btn btn-preview btn-sm">Review &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

  </div>
  <?php endif; ?>

<!-- ──── AT A GLANCE ─────────────────────────────────────────────────── -->
  <?php if ($total_listings > 0 || $total_joined > 0 || $total_members > 0 || $total_affiliates > 0): ?>
  <div class="card dash-glance<?= $hasTodo ? '' : ' summary-span-full' ?>">
    <div class="card-head"><?= View::icon('sparkles') ?> At a Glance <a href="<?= $b ?>/admin/statistics" class="btn btn-preview btn-xs actions-row--right">More Statistics &rarr;</a></div>

    <div class="card-body">
      <div class="section-label">Listings</div>
      <table class="data-table data-table--key-value">
        <tbody>
          <tr>
            <td>Newest Joined</td>
            <td>
              <?php if ($newest_joined_name !== null): ?>
                <a href="<?= $b ?>/admin/joined" class="link"><?= View::e($newest_joined_name) ?></a>
              <?php else: ?>
                None yet
              <?php endif; ?>
            </td>
          </tr>
          <tr>
            <td>Newest Owned</td>
            <td>
              <?php if ($newest_owned_name !== null): ?>
                <a href="<?= $b ?>/admin/listings" class="link"><?= View::e($newest_owned_name) ?></a>
                <?php if (!empty($newest_owned_opened)): ?> <span class="text-muted nowrap">(Opened <?= View::e(date($admin_date_format, strtotime((string) $newest_owned_opened))) ?>)</span>
                <?php endif; ?>
              <?php else: ?>
                None yet
              <?php endif; ?>
            </td>
          </tr>
          <?php if ($most_active_listing_name !== null && $most_active_listing_count > 0): ?>
          <tr>
            <td>Most Active Listing</td>
            <td>
              <a href="<?= $b ?>/admin/members?listing_id=<?= (int) $most_active_listing_id ?>&status=all" class="link"><?= View::e($most_active_listing_name) ?></a>
              (<?= number_format($most_active_listing_count) ?> member<?= $most_active_listing_count !== 1 ? 's' : '' ?>)
            </td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="card-body">
      <div class="section-label">Collective</div>
      <table class="data-table data-table--key-value">
        <tbody>
          <tr>
            <td>Total Active Listings</td>
            <td><?= (int) $fan_current ?></td>
          </tr>
          <?php
            $pct = $fan_current > 0 ? ($listings_up_to_date / $fan_current) * 100 : 100;
            if ($pct >= 100) {
                $utdClass = 'text-success';
            } elseif ($pct > 50) {
                $utdClass = 'text-warn';
            } else {
                $utdClass = 'text-danger';
            }
          ?>
          <tr>
            <td>Up to Date Listings</td>
            <td class="<?= $utdClass ?>"><?= (int) $listings_up_to_date ?> of <?= (int) $fan_current ?></td>
          </tr>
          <?php if ($opened_this_year > 0): ?>
          <tr>
            <td>Opened This Year</td>
            <td><?= (int) $opened_this_year ?></td>
          </tr>
          <?php endif; ?>
          <?php if ($joined_this_year > 0): ?>
          <tr>
            <td>Joined This Year</td>
            <td><?= (int) $joined_this_year ?></td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="card-body">
      <div class="section-label">Members</div>
      <table class="data-table data-table--key-value">
        <tbody>
          <tr>
            <td>Total Members</td>
            <td><?= number_format((int) $total_members) ?></td>
          </tr>
          <tr>
            <td>New Members This Month</td>
            <td>
              <?= number_format((int) $growth_this_month) ?> member<?= $growth_this_month !== 1 ? 's' : '' ?>
              <?php if ($growthDiff > 0): ?>
                <span class="badge badge-current">+<?= (int) $growthDiff ?> vs last month</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php if ($newestMember !== null): ?>
          <tr>
            <td>Newest Member</td>
            <td>
              <a href="<?= $b ?>/admin/members?listing_id=<?= (int) $newestMember['listing_id'] ?>&status=all&search=<?= urlencode($newestMember['member']->email) ?>"
                 class="link"><?= View::e($newestMember['member']->name) ?></a>
              (<?= View::e($newestMember['listing_subject']) ?>)
              <?php if (!empty($newestMember['member']->added)): ?>
                &mdash; <?= dashTimeAgo((string) $newestMember['member']->added) ?>
              <?php endif; ?>
            </td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if (!empty($top_countries)): ?>
    <div class="card-body">
      <div class="section-label">Top <?= count($top_countries) ?> Countries</div>
      <table class="data-table data-table--key-value">
        <tbody>
          <?php $rank = 1; foreach ($top_countries as $country => $count): ?>
          <tr>
            <td><?= $rank++ ?>. <?= View::e($country) ?></td>
            <td><?= (int) $count ?><?php if ($total_members > 0): ?> <span class="text-muted nowrap">(<?= round($count / $total_members * 100) ?>%)</span><?php endif; ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
