<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Check All Templates: every template and email in use, checked at once
 (AllTemplatesReport), grouped by where its text lives. Listings' own templates fold into one
 row per listing, the rest into one row per template, worst first; each template links to its
 box, where its Check panel opens.

 Expects $report (AllTemplatesReport::current(), less what's marked on purpose; null when the
 templates couldn't be read) and $listing_titles (listing id => title).
*/

declare(strict_types=1);

use Luster\Core\View;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\TemplateCheck\AllTemplatesReport;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateCheckDismissals;

$b       = rtrim(View::e($base_url ?? ''), '/');
$_groups = $report['groups'] ?? [];
$_titles = $listing_titles ?? [];

$_name = static function (array $group): string {
    return match ($group['kind']) {
        AllTemplatesReport::RULES => 'Join Rules',
        AllTemplatesReport::EMAIL => EmailTemplateRepo::LABELS[$group['key']] ?? $group['key'],
        default                   => TemplateCatalog::profile($group['key'])?->label ?? $group['key'],
    };
};

// Where each template is edited; ?check= opens its Check panel there.
$_link = static function (array $group): string {
    $id   = (int) $group['listing_id'];
    $key  = rawurlencode((string) $group['key']);
    $rule = $group['kind'] === AllTemplatesReport::RULES;
    return match (true) {
        $group['scope'] === TemplateCheckDismissals::EMAIL
            => '/admin/emails?tab=templates&listing=' . $id . '&check=et-body-' . $key,
        $group['scope'] === TemplateCheckDismissals::COLLECTIVE_EMAIL
            => '/admin/emails?tab=templates&listing=collective&check=et-body-' . $key,
        $group['scope'] === TemplateCheckDismissals::GLOBAL_EMAIL
            => '/admin/emails?tab=templates&check=et-body-' . $key,
        $group['scope'] === AllTemplatesReport::LISTING && $rule
            => '/admin/listings/' . $id . '/edit?tab=rules&check=rules-body',
        $group['scope'] === AllTemplatesReport::LISTING
            => '/admin/listings/' . $id . '/edit?check=' . $key . '#tab-templates',
        $rule
            => '/admin/rules/global?check=global-rules-body',
        $group['scope'] === AllTemplatesReport::COLLECTIVE
            => '/admin/collective/templates?check=' . $key,
        default
            => '/admin/listings/global-templates?check=' . $key,
    };
};

$_names = static function (array $ids) use ($_titles): string {
    $names = array_map(static fn(int $id): string => $_titles[$id] ?? ('Listing #' . $id), $ids);
    return implode(', ', $names);
};

$_tally = static function (array $groups): array {
    $n = ['problem' => 0, 'check' => 0];
    foreach ($groups as $group) {
        foreach ($group['findings'] as $finding) {
            $n[$finding['level'] === 'problem' ? 'problem' : 'check']++;
        }
    }
    return $n;
};
$_worst = static function (array $a, array $b): int {
    return [$b['n']['problem'], $b['n']['check']] <=> [$a['n']['problem'], $a['n']['check']];
};

// One row per listing in the Listings section (its templates inside), one row per template elsewhere.
$_rows     = [AllTemplatesReport::LISTING => [], AllTemplatesReport::GLOBAL => [], AllTemplatesReport::COLLECTIVE => [], AllTemplatesReport::UNUSED => []];
$_counts   = ['problem' => 0, 'check' => 0];
$_looked   = 0;
foreach ($_groups as $_group) {
    $_where = (string) $_group['where'];
    if ($_where !== AllTemplatesReport::UNUSED) {
        $_n = $_tally([$_group]);
        $_counts['problem'] += $_n['problem'];
        $_counts['check']   += $_n['check'];
        $_looked            += $_n['problem'] + $_n['check'] > 0 ? 1 : 0;
    }
    if ($_where === AllTemplatesReport::LISTING) {
        $_rows[$_where][(int) $_group['listing_id']]['templates'][] = $_group;
    } else {
        $_rows[$_where][] = ['templates' => [$_group]];
    }
}
foreach ($_rows as $_where => &$_list) {
    foreach ($_list as $_key => &$_row) {
        usort($_row['templates'], static fn(array $a, array $b): int => $_worst(['n' => $_tally([$a])], ['n' => $_tally([$b])]));
        $_row['n']      = $_tally($_row['templates']);
        $_row['single'] = $_where !== AllTemplatesReport::LISTING;
        $_row['title']  = $_row['single'] ? $_name($_row['templates'][0]) : ($_titles[$_key] ?? ('Listing #' . $_key));
    }
    unset($_row);
    $_list = array_values($_list);
    usort($_list, static fn(array $a, array $b): int => $_worst($a, $b) ?: strnatcasecmp($a['title'], $b['title']));
}
unset($_list);

$_sections = [
    AllTemplatesReport::LISTING    => ['tca-listing', 'Listings\' own templates and emails', 'Text a listing wrote for itself, one row per listing.'],
    AllTemplatesReport::GLOBAL     => ['tca-global', 'Global templates and emails', 'Shared by every listing that doesn\'t have its own.'],
    AllTemplatesReport::COLLECTIVE => ['tca-collective', 'Collective templates and emails', 'The collective\'s own pages and emails.'],
    AllTemplatesReport::UNUSED     => ['tca-unused', 'Not used right now', 'Every listing has its own instead of these, or their add-on is off, so they don\'t count. They\'re used again when a listing\'s box is emptied, or the add-on is switched on.'],
];
$_shown = array_filter($_sections, static fn(string $k): bool => $_rows[$k] !== [], ARRAY_FILTER_USE_KEY);
$_total = array_sum(array_map('count', $_rows));

$_count_badges = static function (array $n): string {
    $out = '';
    if ($n['problem'] > 0) {
        $out .= '<span class="badge badge-error">' . $n['problem'] . ($n['problem'] === 1 ? ' problem' : ' problems') . '</span>';
    }
    if ($n['check'] > 0) {
        $out .= '<span class="badge badge-redirect">' . $n['check'] . ($n['check'] === 1 ? ' check' : ' checks') . '</span>';
    }
    return $out;
};

$_findings = static function (array $findings) use ($_names): void { ?>
  <ul class="tpl-check-list tca-findings">
    <?php foreach ($findings as $finding): ?>
      <li class="tpl-check-item tca-finding">
        <div class="tpl-check-item-head">
          <?php if ($finding['level'] === 'problem'): ?>
            <span class="badge badge-error">Problem</span>
          <?php else: ?>
            <span class="badge badge-redirect">Check</span>
          <?php endif; ?>
          <?php if ($finding['subject'] ?? false): ?>
            <span class="tpl-check-line">Subject</span>
          <?php elseif (($finding['line'] ?? null) !== null): ?>
            <span class="tpl-check-line">Line <?= (int) $finding['line'] ?></span>
          <?php endif; ?>
        </div>
        <p class="tpl-check-message"><?= View::e((string) $finding['message']) ?></p>
        <?php if ((string) ($finding['text'] ?? '') !== ''): ?>
          <p class="tpl-check-quote"><code><?= View::e((string) $finding['text']) ?></code></p>
        <?php endif; ?>
        <?php if (($finding['suggestion'] ?? null) !== null): ?>
          <p class="tpl-check-fix"><?= View::e((string) $finding['suggestion']) ?></p>
        <?php endif; ?>
        <?php if (isset($finding['listings'])): ?>
          <p class="tpl-check-fix">Only on <?= View::e($_names($finding['listings'])) ?>.</p>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
<?php };
?>

<div class="toolbar">
  <a href="<?= $b ?>/admin/listings/global-templates" class="link">&larr; Back to Global Templates</a>
</div>

<div class="card card--gradient">
  <div class="panel-header">
    <div class="panel-header-icon"><?= View::icon('embed') ?></div>
    <div class="panel-header-meta">
      <div class="panel-header-title">Check All Templates</div>
      <div class="panel-header-sub">Every template and email your listings and collective use, checked at once.<?php if (is_array($report ?? null)): ?> Checked <?= View::e(date('j M Y, g:i a', (int) $report['built_at'])) ?>.<?php endif; ?></div>
    </div>
  </div>
  <div class="card-body">
    <?php if (!is_array($report ?? null)): ?>
      <p class="tpl-check-status">Luster couldn&rsquo;t read your templates just now, so nothing was checked. Reload the page to try again.</p>
    <?php elseif ($_counts['problem'] + $_counts['check'] === 0): ?>
      <p class="tpl-check-status">Nothing to fix in the templates and emails in use.</p>
    <?php else: ?>
      <div class="tca-summary">
        <div class="tca-tile<?= $_counts['problem'] > 0 ? ' tca-tile--problem' : ' tca-tile--zero' ?>">
          <span class="tca-num"><?= $_counts['problem'] ?></span>
          <span class="tca-tile-label"><?= $_counts['problem'] === 1 ? 'Problem' : 'Problems' ?><small>Fans would see something broken</small></span>
        </div>
        <div class="tca-tile<?= $_counts['check'] > 0 ? ' tca-tile--check' : ' tca-tile--zero' ?>">
          <span class="tca-num"><?= $_counts['check'] ?></span>
          <span class="tca-tile-label"><?= $_counts['check'] === 1 ? 'Check' : 'Checks' ?><small>Worth a second look</small></span>
        </div>
        <div class="tca-tile">
          <span class="tca-num"><?= $_looked ?></span>
          <span class="tca-tile-label"><?= $_looked === 1 ? 'Template' : 'Templates' ?><small>with something to look at</small></span>
        </div>
      </div>
      <p class="form-hint mb-0">Open a row to see what was found. The worst come first; <strong>Open</strong> takes you to the box with its Check panel open.</p>
      <?php if (count($_shown) > 1): ?>
        <nav class="section-jump tca-jump" aria-label="Sections on this page">
          <span class="ref-jump-label">Jump to:</span>
          <?php foreach ($_shown as $_section => [$_id, $_heading]): ?>
            <a href="#<?= View::e($_id) ?>" class="ref-jump-pill"><?= View::e($_heading) ?></a>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php foreach ($_shown as $_section => [$_id, $_heading, $_intro]): ?>
  <?php $_unused = $_section === AllTemplatesReport::UNUSED; ?>
  <section class="tca-section" id="<?= View::e($_id) ?>">
    <h2 class="section-label"><?= View::e($_heading) ?></h2>
    <p class="form-hint tca-intro"><?= View::e($_intro) ?></p>
    <div class="card tca-card">
      <?php foreach ($_rows[$_section] as $_row): ?>
        <?php
          $_n     = $_row['n'];
          $_first = $_row['templates'][0];
          $_lid   = (int) $_first['listing_id'];
          $_open  = $_total === 1 || (!$_unused && $_n['problem'] > 0 && $_n['problem'] + $_n['check'] <= 3);
        ?>
        <details class="tca-item<?= $_n['problem'] > 0 ? ' tca-item--problem' : '' ?>"<?= $_open ? ' open' : '' ?>>
          <summary class="tca-summary-row">
            <span class="tca-who">
              <?php if ($_row['single']): ?>
                <span class="tca-name"><?= View::e($_row['title']) ?><?php if ($_lid > 0): ?> <span class="tca-listing">&middot; <?= View::e($_titles[$_lid] ?? ('Listing #' . $_lid)) ?></span><?php endif; ?></span>
                <?php if (isset($_first['users'])): ?>
                  <span class="tca-used">Used by <?= count($_first['users']) === 1 ? '1 listing' : count($_first['users']) . ' listings' ?>: <?= View::e($_names($_first['users'])) ?></span>
                <?php endif; ?>
              <?php else: ?>
                <span class="tca-name"><?= View::e($_row['title']) ?></span>
                <span class="tca-used"><?= View::e(implode(', ', array_map($_name, $_row['templates']))) ?></span>
              <?php endif; ?>
            </span>
            <span class="tca-counts"><?= $_count_badges($_n) ?></span>
            <?php if ($_row['single']): ?>
              <a href="<?= $b . View::e($_link($_first)) ?>" class="btn btn-secondary btn-sm">Open</a>
            <?php endif; ?>
          </summary>
          <?php if ($_row['single']): ?>
            <?php $_findings($_first['findings']); ?>
          <?php else: ?>
            <div class="tca-templates">
              <?php foreach ($_row['templates'] as $_group): ?>
                <div class="tca-tpl">
                  <div class="tca-tpl-head">
                    <span class="tca-tpl-name"><?= View::e($_name($_group)) ?></span>
                    <a href="<?= $b . View::e($_link($_group)) ?>" class="btn btn-secondary btn-xs">Open</a>
                  </div>
                  <?php $_findings($_group['findings']); ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
    </div>
  </section>
<?php endforeach; ?>
