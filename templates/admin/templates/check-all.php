<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Check All Templates: every template and email in use, checked at once
 (AllTemplatesReport), grouped by where its text lives. Each template links to its box,
 where its Check panel opens.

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

$_where = [
    AllTemplatesReport::LISTING    => [],
    AllTemplatesReport::GLOBAL     => [],
    AllTemplatesReport::COLLECTIVE => [],
    AllTemplatesReport::UNUSED     => [],
];
$_counts = ['problem' => 0, 'check' => 0];
foreach ($_groups as $_group) {
    $_where[$_group['where']][] = $_group;
    if ($_group['where'] !== AllTemplatesReport::UNUSED) {
        foreach ($_group['findings'] as $_finding) {
            $_counts[$_finding['level']] = ($_counts[$_finding['level']] ?? 0) + 1;
        }
    }
}
$_summary = [];
if ($_counts['problem'] > 0) {
    $_summary[] = $_counts['problem'] . ($_counts['problem'] === 1 ? ' problem' : ' problems');
}
if ($_counts['check'] > 0) {
    $_summary[] = $_counts['check'] . ($_counts['check'] === 1 ? ' check' : ' checks');
}

$_sections = [
    AllTemplatesReport::LISTING    => ['Listings\' own templates and emails', ''],
    AllTemplatesReport::GLOBAL     => ['Global templates and emails', ''],
    AllTemplatesReport::COLLECTIVE => ['Collective templates and emails', ''],
    AllTemplatesReport::UNUSED     => ['Not used right now', 'Every listing has its own instead of these, or their add-on is off, so they don\'t count. They\'re used again when a listing\'s box is emptied, or the add-on is switched on.'],
];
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
    <?php elseif ($_summary === []): ?>
      <p class="tpl-check-status">Nothing to fix in the templates and emails in use.</p>
    <?php else: ?>
      <p class="tpl-check-status"><?= View::e(implode(' and ', $_summary)) ?> in the templates and emails in use. Open a template to see each one in its box.</p>
    <?php endif; ?>
  </div>
</div>

<?php foreach ($_sections as $_section => [$_heading, $_intro]): ?>
  <?php if ($_where[$_section] === []) { continue; } ?>
  <h2 class="section-label"><?= View::e($_heading) ?></h2>
  <?php if ($_intro !== ''): ?>
    <p class="form-hint mb-md"><?= View::e($_intro) ?></p>
  <?php endif; ?>
  <?php foreach ($_where[$_section] as $_group): ?>
    <div class="card">
      <div class="panel-header">
        <div class="panel-header-meta">
          <div class="panel-header-title">
            <?= View::e($_name($_group)) ?>
            <?php if ((int) $_group['listing_id'] > 0): ?>
              &middot; <?= View::e($_titles[(int) $_group['listing_id']] ?? ('Listing #' . (int) $_group['listing_id'])) ?>
            <?php endif; ?>
          </div>
          <?php if (isset($_group['users'])): ?>
            <div class="panel-header-sub">Used by <?= count($_group['users']) === 1 ? '1 listing' : count($_group['users']) . ' listings' ?>: <?= View::e($_names($_group['users'])) ?></div>
          <?php endif; ?>
        </div>
        <div class="panel-header-actions">
          <a href="<?= $b . View::e($_link($_group)) ?>" class="btn btn-secondary btn-sm">Open</a>
        </div>
      </div>
      <div class="card-body">
        <ul class="tpl-check-list">
          <?php foreach ($_group['findings'] as $_finding): ?>
            <li class="tpl-check-item">
              <div class="tpl-check-item-head">
                <?php if ($_finding['level'] === 'problem'): ?>
                  <span class="badge badge-error">Problem</span>
                <?php else: ?>
                  <span class="badge badge-redirect">Check</span>
                <?php endif; ?>
                <?php if ($_finding['subject'] ?? false): ?>
                  <span class="tpl-check-line">Subject</span>
                <?php elseif (($_finding['line'] ?? null) !== null): ?>
                  <span class="tpl-check-line">Line <?= (int) $_finding['line'] ?></span>
                <?php endif; ?>
              </div>
              <p class="tpl-check-message"><?= View::e((string) $_finding['message']) ?></p>
              <?php if ((string) ($_finding['text'] ?? '') !== ''): ?>
                <p class="tpl-check-quote"><code><?= View::e((string) $_finding['text']) ?></code></p>
              <?php endif; ?>
              <?php if (($_finding['suggestion'] ?? null) !== null): ?>
                <p class="tpl-check-fix"><?= View::e((string) $_finding['suggestion']) ?></p>
              <?php endif; ?>
              <?php if (isset($_finding['listings'])): ?>
                <p class="tpl-check-fix">Only on <?= View::e($_names($_finding['listings'])) ?>.</p>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  <?php endforeach; ?>
<?php endforeach; ?>
