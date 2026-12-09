<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Wishlist Watcher page: how the last check went, what's open or at risk for
 the owner's wishes now (each listing by its newest update), possible matches to
 look at, the history, headings Luster couldn't read, and the watcher's settings.
 Every action is a plain POST form; nothing here needs JavaScript.
*/

declare(strict_types=1);
use Luster\Addons\Wishlist\Watcher\WatchMatchRules;
use Luster\Addons\Wishlist\Watcher\WishlistWatcher;
use Luster\Core\View;
use Luster\Support\CheckingLink;
use Luster\Support\NetworkUpdates\UpdateMention;

/** @var array<string, mixed> $settings */
/** @var array<string, array<string, mixed>> $networks */
/** @var array<string, list<array<string, mixed>>> $lists */
/** @var list<array<string, mixed>> $unrecognised */
/** @var int $watching */
/** @var int $now */
/** @var bool $contact_email_blank */
/** @var array{waiting: int, failed_at: ?int} $email_status */
/** @var string $success */
/** @var string $error */
/** @var string $admin_date_format */
/** @var string $admin_time_format */
/** @var string $base_url */
/** @var string $csrf_token */
$b    = rtrim(View::e($base_url), '/');
$page = $b . '/admin/wishlist/watcher';
$csrf = '<input type="hidden" name="_csrf" value="' . View::e($csrf_token) . '">';

$networkNames  = ['tfl' => 'TFL', 'tafl' => 'TAFL'];
$networkBadge  = static fn(string $n): string => '<span class="badge badge-' . ($n === 'tafl' ? 'tafl' : 'tfl') . '">' . View::e($networkNames[$n] ?? strtoupper($n)) . '</span>';
$kindWords     = [
    WatchMatchRules::ADDRESS   => 'Same address',
    WatchMatchRules::NAME      => 'Same name',
    WatchMatchRules::ALIAS     => 'One of its other names',
    WatchMatchRules::POSSIBLE  => 'Possibly',
    WatchMatchRules::NO_LONGER => 'No longer matches',
];
$statusWords   = [
    UpdateMention::AVAILABLE => 'Open for applications',
    UpdateMention::AT_RISK   => 'At risk',
    UpdateMention::CLEARED   => 'Safe again',
    UpdateMention::TAKEN     => 'Taken or moved',
];
$dateFmt = $admin_date_format ?? 'j M Y';
$stampFmt = $dateFmt . ', ' . ($admin_time_format ?? 'H:i');
$day     = static fn(int $at): string => date($dateFmt, $at);
$httpUrl = static fn(string $url): string => preg_match('#^https?://#i', $url) === 1 ? $url : '';
$link    = static function (string $url, string $text) use ($httpUrl): string {
    $href = $httpUrl($url);
    return $href === '' ? View::e($text) : '<a href="' . View::e($href) . '" class="link" target="_blank" rel="noopener noreferrer">' . View::e($text) . '</a>';
};
$enabled = (bool) $settings['enabled'];

// Each button names its own small form, gathered after the page's content (no form
// inside a table, so the rows keep the usual actions-row layout).
$forms  = [];
$button = static function (string $action, array $fields, string $label, string $class) use ($csrf, $page, &$forms): string {
    $id = 'ww-form-' . count($forms);
    $hidden = '';
    foreach ($fields as $name => $value) {
        $hidden .= '<input type="hidden" name="' . View::e($name) . '" value="' . View::e((string) $value) . '">';
    }
    $forms[] = '<form method="POST" action="' . $page . '/' . $action . '" id="' . $id . '" hidden>' . $csrf . $hidden . '</form>';

    return '<button type="submit" form="' . $id . '" class="' . View::e($class) . '">' . View::e($label) . '</button>';
};

/** One Open or At risk row. */
$matchRow = static function (array $row, bool $atRisk) use ($button, $networkBadge, $kindWords, $day, $link): string {
    $listing = $link((string) $row['link_url'], (string) $row['subject']);
    $group   = (string) $row['group_label'] !== '' ? '<div class="text-muted">' . View::e((string) $row['group_label']) . '</div>' : '';
    $risk    = '';
    if ($atRisk) {
        $risk = '<div class="text-muted">' . View::e((string) $row['section'])
            . ($row['deadline'] !== null ? ' &middot; ' . View::e($day((int) strtotime((string) $row['deadline']))) : '') . '</div>';
    }
    $new  = $row['new'] ? ' <span class="badge badge-pending">New</span>' : '';
    $seen = $row['new'] ? $button('seen', ['match_ids[]' => (int) $row['match_id']], 'Mark Seen', 'btn btn-quaternary btn-xs') : '';

    return '<tr>'
        . '<td data-label="Your wish"><div>' . View::e((string) $row['wish_subject']) . $new . '</div></td>'
        . '<td data-label="Listing"><div>' . $listing . $group . $risk . '</div></td>'
        . '<td data-label="Network">' . $networkBadge((string) $row['network']) . '</td>'
        . '<td data-label="Update"><div>' . $link((string) $row['post_url'], (string) $row['post_title']) . '<div class="text-muted">' . View::e($day((int) $row['published_at'])) . '</div></div></td>'
        . '<td data-label="Match">' . View::e($kindWords[(string) $row['kind']] ?? (string) $row['kind']) . '</td>'
        . '<td class="actions-col" data-label=""><div class="actions-row">' . $seen
        . $button('dismiss', ['match_ids[]' => (int) $row['match_id']], 'Dismiss', 'btn btn-ghost btn-xs')
        . '</div></td></tr>';
};
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/wishlist" class="link">&larr; Back to Wishlist</a>
</div>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="card card--gradient">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('eye-on') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Wishlist Watcher</div>
      <div class="panel-header-sub">Reads the update posts TFL and TAFL publish, and tells you when a listing one of your wishes is about opens up or is at risk.</div>
    </div>
  </div>
  <div class="card-body">
    <?php if (!$enabled): ?>
      <p>The watcher is off. Switched on, Luster reads the update feeds of <strong>thefanlistings.org</strong> and <strong>animefanlistings.com</strong> (nothing about you or your site is sent), and matches every wish that isn't granted, hidden ones too, against what they say.</p>
      <p class="form-hint">Switch it on in the settings below.</p>
    <?php else: ?>
      <p>
        Watching <strong><?= (int) $watching ?></strong> <?= $watching === 1 ? 'wish' : 'wishes' ?>
        &middot; Last checked: <?= View::e(CheckingLink::lastChecked($settings['last_attempt'] !== null ? (string) $settings['last_attempt'] : null, null, $now)) ?>
      </p>
      <ul class="callout-list">
        <?php foreach ($networks as $network => $state): ?>
          <li>
            <?= $networkBadge($network) ?>
            <?php if ($state['failed_at'] !== null && ($state['ok_at'] === null || $state['failed_at'] > $state['ok_at'])): ?>
              couldn't be read on <?= View::e(date($stampFmt, (int) $state['failed_at'])) ?><?= $state['error'] !== '' ? ': ' . View::e((string) $state['error']) : '' ?>
              <?= $state['ok_at'] !== null ? '(showing what was read up to ' . View::e($day((int) $state['ok_at'])) . ')' : '' ?>
            <?php elseif ($state['ok_at'] !== null): ?>
              read fine <?= View::e(lcfirst(CheckingLink::lastChecked((string) $state['ok_at'], null, $now))) ?>
            <?php else: ?>
              not read yet
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($settings['catching_up']): ?>
        <?php $reached = array_filter(array_map(static fn(array $s): ?int => $s['reached'], $networks)); ?>
        <p class="form-hint">Reading older updates<?= $reached !== [] ? ': back to ' . View::e($day((int) max($reached))) . ' so far' : '' ?>.</p>
      <?php else: ?>
        <?php // Reading has stopped (the feed ended, or the most pages Luster reads at once) short of the look-back. ?>
        <?php foreach ($networks as $network => $state): ?>
          <?php // A day short or less isn't worth a word: posts aren't spaced to the second. ?>
          <?php if ($state['reached'] !== null && $state['reached'] > $now - ((int) $settings['days'] - 1) * 86400): ?>
            <p class="form-hint"><?= $networkBadge($network) ?> updates read only go back to <?= View::e($day((int) $state['reached'])) ?>, less than the <?= (int) $settings['days'] ?> days the watcher looks back.</p>
          <?php endif; ?>
        <?php endforeach; ?>
      <?php endif; ?>
      <?php $waitingEmails = (int) ($email_status['waiting'] ?? 0); ?>
      <?php if ($waitingEmails > 0): ?>
        <p class="form-hint">
          <?= $waitingEmails ?> <?= $waitingEmails === 1 ? 'find is' : 'finds are' ?> waiting to be emailed, with the next automatic check<?php if (($email_status['failed_at'] ?? null) !== null): ?>: the last try failed on <?= View::e(date($stampFmt, (int) $email_status['failed_at'])) ?> (the Error Log has the reason)<?php elseif ($contact_email_blank): ?>, once there's a Contact Email<?php endif; ?>.
        </p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php if ($enabled): ?>
    <div class="composer-footer">
      <?= $button('check-now', [], 'Check Now', 'btn btn-primary') ?>
      <?= $button('all-seen', [], 'Mark All Seen', 'btn btn-quaternary') ?>
    </div>
  <?php endif; ?>
</div>

<?php if ($enabled): ?>
  <div class="card">
    <div class="panel-header">
      <div class="panel-header-meta">
        <div class="panel-header-title">Open for application</div>
        <div class="panel-header-sub">Listings the networks say are open, for a wish of yours. Check the network's own page before you apply.</div>
      </div>
    </div>
    <?php if ($lists['open'] === []): ?>
      <div class="card-body"><p class="text-muted">Nothing open for your wishes right now.</p></div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table mem-table">
          <thead><tr><th>Your wish</th><th>Listing</th><th>Network</th><th>Update</th><th>Match</th><th class="actions-col"></th></tr></thead>
          <tbody><?php foreach ($lists['open'] as $row): ?><?= $matchRow($row, false) ?><?php endforeach; ?></tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="panel-header">
      <div class="panel-header-meta">
        <div class="panel-header-title">At risk</div>
        <div class="panel-header-sub">Listings the networks list as overdue or in trouble, for a wish of yours: they may open up soon.</div>
      </div>
    </div>
    <?php if ($lists['at_risk'] === []): ?>
      <div class="card-body"><p class="text-muted">Nothing at risk for your wishes right now.</p></div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table mem-table">
          <thead><tr><th>Your wish</th><th>Listing</th><th>Network</th><th>Update</th><th>Match</th><th class="actions-col"></th></tr></thead>
          <tbody><?php foreach ($lists['at_risk'] as $row): ?><?= $matchRow($row, true) ?><?php endforeach; ?></tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($lists['worth_a_look'] !== []): ?>
    <div class="card">
      <div class="panel-header">
        <div class="panel-header-meta">
          <div class="panel-header-title">Worth a look</div>
          <div class="panel-header-sub">Names close to one of your wishes, but not the same. Tell Luster which are yours. Writing a wish the way the network writes it makes it a sure match.</div>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table mem-table">
          <thead><tr><th>Your wish</th><th>The network says</th><th>Network</th><th>Update</th><th class="actions-col"></th></tr></thead>
          <tbody>
            <?php foreach ($lists['worth_a_look'] as $group): ?>
              <?php foreach ($group['matches'] as $row): ?>
                <tr>
                  <td data-label="Your wish"><?= View::e((string) $group['wish_subject']) ?></td>
                  <td data-label="The network says"><div><?= $link((string) $row['link_url'], (string) $row['subject']) ?><div class="text-muted"><?= View::e($statusWords[(string) $row['status']] ?? (string) $row['status']) ?></div></div></td>
                  <td data-label="Network"><?= $networkBadge((string) $row['network']) ?></td>
                  <td data-label="Update"><div><?= $link((string) $row['post_url'], (string) $row['post_title']) ?><div class="text-muted"><?= View::e($day((int) $row['published_at'])) ?></div></div></td>
                  <td class="actions-col" data-label=""><div class="actions-row">
                    <?= $button('this-is-it', ['match_id' => (int) $row['match_id']], 'This is it', 'btn btn-tertiary btn-xs') ?>
                    <?= $button('not-this', ['match_id' => (int) $row['match_id']], 'Not this', 'btn btn-ghost btn-xs') ?>
                  </div></td>
                </tr>
              <?php endforeach; ?>
              <?php if ($group['more'] > 0): ?>
                <tr><td colspan="5" class="text-muted" data-label="More">and <?= (int) $group['more'] ?> more for <?= View::e((string) $group['wish_subject']) ?></td></tr>
              <?php endif; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($lists['history'] !== []): ?>
    <details class="card chevron">
      <summary class="chevron-head">History</summary>
      <div class="chevron-body">
        <p class="form-hint">Every update about a listing one of your wishes matched, newest first, so you can see when it was safe again or probably adopted.</p>
        <?php foreach ($lists['history'] as $group): ?>
          <div class="section-label"><?= View::e((string) $group['wish_subject']) ?>: <?= View::e((string) $group['subject']) ?> <?= $networkBadge((string) $group['network']) ?></div>
          <ul class="callout-list mb-md">
            <?php foreach ($group['mentions'] as $mention): ?>
              <li>
                <?= View::e($day((int) $mention['published_at'])) ?>:
                <?= View::e($statusWords[(string) $mention['status']] ?? (string) $mention['status']) ?>
                (<?= $link((string) $mention['post_url'], (string) $mention['section']) ?>)<?= $mention['withdrawn'] ? ' <span class="text-muted">&middot; taken out of the post since</span>' : '' ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endforeach; ?>
      </div>
    </details>
  <?php endif; ?>

  <?php if ($unrecognised !== []): ?>
    <details class="card chevron">
      <summary class="chevron-head">Headings Luster didn't recognise (<?= count($unrecognised) ?>)</summary>
      <div class="chevron-body">
        <p class="form-hint">The names under these headings weren't checked against your wishes.</p>
        <ul class="callout-list">
          <?php foreach ($unrecognised as $entry): ?>
            <li><?= $networkBadge((string) $entry['network']) ?> &ldquo;<?= View::e((string) $entry['heading']) ?>&rdquo; in <?= $link((string) $entry['url'], (string) $entry['title']) ?>, <?= View::e($day((int) $entry['published_at'])) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </details>
  <?php endif; ?>
<?php endif; ?>

<form method="POST" action="<?= $page ?>/settings" class="js-warn-unsaved">
  <?= $csrf ?>
  <div class="card card--gradient">
    <div class="panel-header">
      <div class="panel-header-icon"><?= View::icon('gear') ?></div>
      <div class="panel-header-meta">
        <div class="panel-header-title">Watcher Settings</div>
        <div class="panel-header-sub">Whether the watcher runs, how often, and how far back it reads.</div>
      </div>
    </div>
    <div class="card-body">
      <div class="field-row">
        <label class="field-label" for="ww-enabled">Wishlist Watcher</label>
        <div>
          <label class="toggle-wrap">
            <input type="checkbox" id="ww-enabled" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
            <span class="toggle-label">Watch the networks' updates for my wishes.</span>
          </label>
          <p class="form-hint">Off by default, because it asks thefanlistings.org and animefanlistings.com for their update feeds.</p>
        </div>
      </div>
      <div class="field-row">
        <label class="field-label" for="ww-every">Check Every</label>
        <div>
          <div class="select-wrap select-auto">
            <select id="ww-every" name="every" class="form">
              <?php foreach (WishlistWatcher::EVERY_CHOICES as $hours): ?>
                <option value="<?= (int) $hours ?>"<?= (int) $settings['every'] === $hours ? ' selected' : '' ?>><?= (int) $hours ?> hours</option>
              <?php endforeach; ?>
            </select>
          </div>
          <p class="form-hint">Automatic checks start when someone visits your listings, or from your checking link or scheduled task (see <a href="<?= $b ?>/admin/settings#panel-notifications" class="link">Settings &rarr; Notifications</a>), never while you're signed in here. With none of those, only Check Now checks. Check Now works any time.</p>
        </div>
      </div>
      <div class="field-row">
        <label class="field-label" for="ww-days">Look Back</label>
        <div>
          <div class="select-wrap select-auto">
            <select id="ww-days" name="days" class="form">
              <?php foreach (WishlistWatcher::DAYS_CHOICES as $days): ?>
                <option value="<?= (int) $days ?>"<?= (int) $settings['days'] === $days ? ' selected' : '' ?>><?= (int) $days ?> days</option>
              <?php endforeach; ?>
            </select>
          </div>
          <p class="form-hint">How old an update can be and still count.</p>
        </div>
      </div>
      <div class="field-row">
        <span class="field-label">Email Me About</span>
        <div>
          <div>
            <label class="toggle-wrap">
              <input type="checkbox" name="email_open" value="1"<?= $settings['email_open'] ? ' checked' : '' ?>>
              <span class="toggle-label">Listings that open up for a wish of mine</span>
            </label>
          </div>
          <div>
            <label class="toggle-wrap">
              <input type="checkbox" name="email_risk" value="1"<?= $settings['email_risk'] ? ' checked' : '' ?>>
              <span class="toggle-label">Listings at risk</span>
            </label>
          </div>
          <?php if ($contact_email_blank): ?>
            <p class="form-hint">No email can go out until there's a Contact Email under <a href="<?= $b ?>/admin/settings#panel-general" class="link">Settings &rarr; Owner Information</a>.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="composer-footer">
      <button type="submit" class="btn btn-primary">Save Settings</button>
    </div>
  </div>
</form>

<p class="form-hint">The feeds are what the networks publish. Luster can't see their adoption boards or anything else, and the network's own page is always the final word before you apply.</p>

<?= implode("
", $forms) ?>
