<?php
/*
 Luster -- https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Admin settings page. A multi-panel page using CSS :target panel switching
 for profile and password management, admin user accounts, appearance and
 skin selection, general configuration including SMTP, embed URL and path
 settings, blacklist management, and system details.
*/

use Luster\Core\SkinCatalog;
use Luster\Core\UpdateStatus;
use Luster\Core\Version;
use Luster\Core\View;
use Luster\Support\FormQuestions;
use Luster\Support\FormTextRules;

$b  = rtrim(View::e($base_url), '/');
$fe = $field_errors ?? [];

function cfgVal(array $cfg, string $key, $default = ''): string {
    return (string) ($cfg[$key] ?? $default);
}
?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= View::e($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="alert alert-error"><?= View::e($error) ?></div>
<?php endif; ?>

<div class="mini-nav-layout">

  <nav class="card">
    <div class="card-head">Settings</div>
    <div class="panel-body">
      <a href="#panel-general" class="mini-nav-item"><?= View::icon('general') ?> General</a>
      <a href="#panel-appearance" class="mini-nav-item"><?= View::icon('palette') ?> Appearance</a>
      <a href="#panel-admin" class="mini-nav-item"><?= View::icon('account') ?> Account Details</a>
      <a href="#panel-accounts" class="mini-nav-item"><?= View::icon('admins') ?> Admin Accounts</a>
      <a href="#panel-devices" class="mini-nav-item"><?= View::icon('devices') ?> Remembered Devices</a>
      <a href="#panel-notifications" class="mini-nav-item"><?= View::icon('bell') ?> Notifications</a>
      <a href="#panel-smtp" class="mini-nav-item"><?= View::icon('email') ?> SMTP & Email</a>
      <a href="#panel-blacklist" class="mini-nav-item"><?= View::icon('spam') ?> Spam Filtering</a>
      <a href="#panel-system" class="mini-nav-item"><?= View::icon('wrench') ?> System & Updates</a>
      <div class="select-wrap mini-nav-select-wrap">
        <select aria-label="Settings section" id="settings-nav-select">
          <option value="panel-general">General</option>
          <option value="panel-appearance">Appearance</option>
          <option value="panel-admin">Account Details</option>
          <option value="panel-accounts">Admin Accounts</option>
          <option value="panel-devices">Remembered Devices</option>
          <option value="panel-notifications">Notifications</option>
          <option value="panel-smtp">SMTP &amp; Email</option>
          <option value="panel-blacklist">Spam Filtering</option>
          <option value="panel-system">System Details</option>
        </select>
      </div>
    </div>
  </nav>

  <div class="settings-content">

<!-- ──── PANEL: ACCOUNT DETAILS ─────────────────────────────────────── -->
    <div id="panel-admin" class="mini-nav-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('account') ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Account Details</div>
            <div class="panel-header-sub">Update your login credentials and password. Changes apply immediately upon saving.</div>
          </div>
        </div>

        <form method="POST" action="<?= $b ?>/admin/settings/profile" class="js-warn-unsaved">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

          <div class="card-body">
            <div class="section-label">Login Details</div>
            <div class="field-row<?= !empty($fe['username']) ? ' has-error' : '' ?>">
              <label class="field-label" for="p-username">Username <span class="req">*</span></label>
              <div>
                <input id="p-username" type="text" name="admin_username" class="form"
                       maxlength="50" required
                       value="<?= View::e($admin_user->username ?? '') ?>">
                <p class="form-hint">The username you use to log into your Luster admin panel.</p>
                <?php if (!empty($fe['username'])): ?><p class="field-error"><?= View::e($fe['username'][0]) ?></p><?php endif; ?>
              </div>
            </div>

            <div class="field-row<?= !empty($fe['email']) ? ' has-error' : '' ?>">
              <label class="field-label" for="p-email">Email Address <span class="req">*</span></label>
              <div>
                <input id="p-email" type="email" name="admin_email" class="form"
                       maxlength="255" required
                       value="<?= View::e($admin_user->email ?? '') ?>">
                <p class="form-hint">Used for admin account messages, including admin password resets.</p>
                <?php if (!empty($fe['email'])): ?><p class="field-error"><?= View::e($fe['email'][0]) ?></p><?php endif; ?>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label" for="p-owner-name">Owner Name <span class="req">*</span></label>
              <div>
                <input id="p-owner-name" type="text" name="admin_display_name" class="form"
                       maxlength="100" required
                       value="<?= View::e($admin_user->displayName ?? '') ?>">
                <p class="form-hint">The display name shown inside the admin panel for this account.</p>
              </div>
            </div>
          </div>

          <div class="card-body">
            <div class="section-label">Change Password</div>
            <div class="field-group<?= !empty($fe['admin_current_password']) ? ' has-error' : '' ?>">
              <label class="field-label" for="p-current-pass">Current Password</label>
              <div class="input-icon-wrap">
                <input id="p-current-pass" type="password" name="admin_current_password" class="form"
                       maxlength="255" autocomplete="current-password"
                       placeholder="Enter your current password">
                <button type="button" data-pw-toggle aria-label="Show password" tabindex="-1" class="input-icon-btn">
                  <?= View::icon('eye-on') ?>
                  <?= View::icon('eye-off') ?>
                </button>
              </div>
              <p class="form-hint">Only required when when you want to change your current password.</p>
              <?php if (!empty($fe['admin_current_password'])): ?><p class="field-error"><?= View::e($fe['admin_current_password'][0]) ?></p><?php endif; ?>
            </div>
            <div class="field-grid">
              <div class="field-group<?= !empty($fe['admin_new_password']) ? ' has-error' : '' ?>">
                <label class="field-label" for="p-new-pass">New Password</label>
                <div class="input-icon-wrap">
                  <input id="p-new-pass" type="password" name="admin_new_password" class="form"
                         maxlength="255" autocomplete="new-password"
                         placeholder="Leave blank to keep current password">
                  <button type="button" data-pw-toggle aria-label="Show password" tabindex="-1" class="input-icon-btn">
                    <?= View::icon('eye-on') ?>
                    <?= View::icon('eye-off') ?>
                  </button>
                </div>
                <p class="form-hint">Leave blank to keep your current password. New passwords must be at least 12 characters.</p>
                <?php if (!empty($fe['admin_new_password'])): ?><p class="field-error"><?= View::e($fe['admin_new_password'][0]) ?></p><?php endif; ?>
              </div>
              <div class="field-group<?= !empty($fe['admin_confirm_password']) ? ' has-error' : '' ?>">
                <label class="field-label" for="p-confirm-pass">Confirm New Password</label>
                <div class="input-icon-wrap">
                  <input id="p-confirm-pass" type="password" name="admin_confirm_password" class="form"
                         maxlength="255" autocomplete="new-password"
                         placeholder="Retype new password">
                  <button type="button" data-pw-toggle class="input-icon-btn" aria-label="Show password" tabindex="-1">
                    <?= View::icon('eye-on') ?>
                    <?= View::icon('eye-off') ?>
                  </button>
                </div>
                <?php if (!empty($fe['admin_confirm_password'])): ?><p class="field-error"><?= View::e($fe['admin_confirm_password'][0]) ?></p><?php endif; ?>
              </div>
            </div>
          </div>
          <div class="composer-footer">
            <button type="submit" class="btn btn-primary">Save Settings</button>
            <button type="reset" class="btn btn-ghost">Clear</button>
          </div>
        </form>
      </div>
    </div>

<?php $devices = $remembered_devices ?? []; $devCsrf = View::e($csrf_token ?? ''); ?>
<!-- ──── PANEL: REMEMBERED DEVICES ───────────────────────────────────── -->
    <div id="panel-devices" class="mini-nav-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon"><?= View::icon('devices') ?></div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Remembered Devices</div>
            <div class="panel-header-sub">Devices where you have selected "Remember Me" for your login. Each stores a unique token that auto-signs you back in. Revoke any device you no longer trust, or revoke all at once. Maximum 10 devices can be remembered at a time.</div>
          </div>
        </div>
        <?php if ($devices === []): ?>
        <div class="card-body">
          <p class="form-hint">No remembered devices. Use &ldquo;Remember Me&rdquo; on the login form to add one.</p>
        </div>
        <?php else: ?>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Device</th>
                <th>First remembered</th>
                <th>Last used</th>
                <th class="actions-col">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($devices as $dev): ?>
              <tr>
                <td><?= View::e($dev['device_label']) ?></td>
                <td><?= View::e($dev['created_at']) ?></td>
                <td><?= $dev['last_used_at'] !== null ? View::e($dev['last_used_at']) : '<em>Not yet used</em>' ?></td>
                <td class="actions-col">
                  <div class="actions-row">
                    <form method="POST" action="<?= $b ?>/admin/settings/devices/<?= (int) $dev['id'] ?>/revoke" class="action-form-inline">
                      <input type="hidden" name="_csrf" value="<?= $devCsrf ?>">
                      <button type="submit" class="btn btn-danger btn-sm">Revoke</button>
                    </form>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="composer-footer">
          <form method="POST" action="<?= $b ?>/admin/settings/devices/revoke-all" class="action-form-inline"
                data-confirm="Revoke all remembered devices? You will need to sign in again on each device.">
            <input type="hidden" name="_csrf" value="<?= $devCsrf ?>">
            <button type="submit" class="btn btn-danger">Revoke All Devices</button>
          </form>
        </div>
        <?php endif; ?>
      </div>
    </div>

<!-- ──── PANEL: ADMIN ACCOUNTS ──────────────────────────────────────── -->
    <div id="panel-accounts" class="mini-nav-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('admins') ?>
          </div>
            <div class="panel-header-meta">
            <div class="panel-header-title">Admin Accounts &nbsp; <span class="badge badge-info2" style="font-family: var(--font-sans);"><?= count($users ?? []) ?> Total</span></div>
            <div class="panel-header-sub">All accounts with admin panel access. Each logs in independently.</div>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table mem-table">
            <thead>
              <tr>
                <th>Username</th>
                <th>Display Name</th>
                <th>Email</th>
                <th>Last Login</th>
                <th>Created</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach (($users ?? []) as $user): ?>
              <tr>
                <td data-label="Username">
                  <?= View::e($user->username) ?>
                  <?php if ($user->id === ($current_admin_id ?? 0)): ?>
                    <span class="badge badge-info badge-inline-sm">You</span>
                  <?php endif; ?>
                </td>
                <td data-label="Display Name"><?= $user->displayName !== null && $user->displayName !== '' ? View::e($user->displayName) : '<span class="text-dim">&mdash;</span>' ?></td>
                <td data-label="Email"><?= View::emailWrap($user->email) ?></td>
                <td data-label="Last Login">
                  <?= $user->lastLogin !== null ? View::e(substr($user->lastLogin, 0, 16)) : '&mdash;' ?>
                </td>
                <td data-label="Created">
                  <?= View::e(substr($user->createdAt, 0, 10)) ?>
                </td>
                <td class="actions-col">
                  <div class="actions-row">
                    <a href="<?= $b ?>/admin/admin-users/<?= $user->id ?>/edit" class="btn btn-tertiary btn-sm">Edit</a>
                    <?php if ($user->id !== ($current_admin_id ?? 0)): ?>
                      <form method="POST"
                            action="<?= $b ?>/admin/admin-users/<?= $user->id ?>/delete"
                            class="action-form-inline"
                            data-del-modal data-del-entity="admin_user"
                            data-del-name="<?= View::e($user->username) ?>">
                        <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                        <button type="submit" class="btn btn-danger btn-sm btn-icon" aria-label="Delete" title="Delete"><?= View::icon('delete') ?></button>
                      </form>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="composer-footer">
          <a href="<?= $b ?>/admin/admin-users/add" class="btn btn-primary"><?= View::icon('add') ?> Add Admin Account</a>
        </div>
      </div>
    </div>


<!-- ──── PANEL: APPEARANCE ──────────────────────────────────────────── -->
    <div id="panel-appearance" class="mini-nav-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon"><?= View::icon('palette') ?></div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Appearance</div>
            <div class="panel-header-sub">Choose a color skin for the admin panel. The skin applies to all admin pages.</div>
          </div>
        </div>

        <div class="card-body">
          <div class="section-label">Default Theme</div>
          <?php $activeDefaultTheme = $site_settings['admin_default_theme'] ?? 'light'; ?>
          <div class="field-row">
            <label class="field-label">Light / Dark</label>
            <div>
              <div class="actions-row">
                <form method="POST" action="<?= $b ?>/admin/settings/default-theme"
                      class="action-form-inline" id="default-theme-form">
                  <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                  <input type="hidden" name="admin_default_theme" id="default-theme-value"
                         value="<?= View::e($activeDefaultTheme) ?>">
                </form>
                <label class="status-pill theme-mode-btn<?= $activeDefaultTheme === 'light' ? ' theme-mode-btn--active' : '' ?>">
                  <input type="radio" name="default_theme_radio" value="light" class="sr-only"
                         <?= $activeDefaultTheme === 'light' ? 'checked' : '' ?>>
                  <?= View::icon('sun') ?> Light
                </label>
                <label class="status-pill theme-mode-btn<?= $activeDefaultTheme === 'dark' ? ' theme-mode-btn--active' : '' ?>">
                  <input type="radio" name="default_theme_radio" value="dark" class="sr-only"
                         <?= $activeDefaultTheme === 'dark' ? 'checked' : '' ?>>
                  <?= View::icon('moon') ?> Dark
                </label>
              </div>
              <p class="form-hint">Sets the starting theme for new browsers and sessions. Each admin can override it locally using the toggle button in the header.</p>
            </div>
          </div>
        </div>

        <div class="card-body">
          <div class="section-label">Active Skin</div>
          <?php
            $activeSkin   = $site_settings['selected_skin'] ?? '';
            $bundledSkins = SkinCatalog::all();
            // Each card previews both modes, in this order, with these icons
            $skinModes    = ['light' => ['icon' => 'sun', 'label' => 'Light'], 'dark' => ['icon' => 'moon', 'label' => 'Dark']];
          ?>
          <div class="skin-grid">
            <?php foreach ($bundledSkins as $skin):
                $slug = $skin['slug'];
            ?>
              <form method="POST" action="<?= $b ?>/admin/settings/skin" class="action-form-inline">
                <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                <input type="hidden" name="skin" value="<?= View::e($slug) ?>">
                <button type="submit" class="surface skin-card<?= $activeSkin === $slug ? ' skin-card--active' : '' ?>">
                  <span class="skin-card-previews">
                    <?php foreach ($skinModes as $previewMode => $mode):
                        $previewSlug = $slug;
                    ?>
                      <span class="skin-card-preview">
                        <?php include LUSTER_BASE . '/templates/admin/settings/_skin-preview.php'; ?>
                        <span class="skin-card-mode"><?= View::icon($mode['icon']) ?><span><span class="sr-only"><?= View::e($mode['label']) ?>: </span><?= View::e($skin[$previewMode]) ?></span></span>
                      </span>
                    <?php endforeach; ?>
                  </span>
                  <span class="skin-card-name"><?= View::e($skin['name']) ?></span>
                  <span class="skin-card-desc"><?= View::e($skin['desc']) ?></span>
                  <?php if ($activeSkin === $slug): ?>
                    <span class="badge badge-current">Active</span>
                  <?php endif; ?>
                </button>
              </form>
            <?php endforeach; ?>

            <?php foreach (($community_skins ?? []) as $slug): ?>
              <form method="POST" action="<?= $b ?>/admin/settings/skin" class="action-form-inline">
                <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                <input type="hidden" name="skin" value="<?= View::e($slug) ?>">
                <button type="submit" class="surface skin-card<?= $activeSkin === $slug ? ' skin-card--active' : '' ?>">
                  <?php if ($activeSkin === $slug): ?>
                    <?php // A community skin's CSS is only loaded while it's active, so only then can it be previewed ?>
                    <span class="skin-card-previews">
                      <?php foreach ($skinModes as $previewMode => $mode):
                          $previewSlug = $slug;
                      ?>
                        <span class="skin-card-preview">
                          <?php include LUSTER_BASE . '/templates/admin/settings/_skin-preview.php'; ?>
                          <span class="skin-card-mode"><?= View::icon($mode['icon']) ?><span><?= View::e($mode['label']) ?></span></span>
                        </span>
                      <?php endforeach; ?>
                    </span>
                  <?php else: ?>
                    <span class="skin-card-nopreview">
                      <span class="skin-card-nopreview-mark"><?= View::e(strtoupper(substr($slug, 0, 2))) ?></span>
                      <span>Preview shows once it's active</span>
                    </span>
                  <?php endif; ?>
                  <span class="skin-card-name"><?= View::e(ucwords(str_replace('-', ' ', $slug))) ?></span>
                  <span class="skin-card-desc">Community skin</span>
                  <?php if ($activeSkin === $slug): ?>
                    <span class="badge badge-current">Active</span>
                  <?php endif; ?>
                </button>
              </form>
            <?php endforeach; ?>
          </div>
        
          <?php if (!SkinCatalog::isBundled($activeSkin)): ?>
          <?php $activeSkinHash = $site_settings['selected_skin_hash'] ?? null; ?>
          <div class="callout callout-warn mt-lg">
            <?= View::icon('alert') ?>
            <div>
              <strong>Community skin active.</strong>
              Community skin CSS files run on every admin page and are treated as trusted code.
              Only activate skins from authors you control or explicitly trust.
              <?php if ($activeSkinHash !== null): ?>
                This fingerprint helps you confirm the file has not changed since you activated it.
                <br><code class="link-break"><?= View::e($activeSkinHash) ?></code>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>


    <form id="settings-test-email-form" method="POST" action="<?= $b ?>/admin/settings/test-email" class="is-hidden">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
    </form>

<!-- ──── PANEL: GENERAL ─────────────────────────────────────────────── -->
    <form method="POST" action="<?= $b ?>/admin/settings" class="js-warn-unsaved">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
      <div id="panel-general" class="mini-nav-panel">
        <div class="card card--gradient">
          <div class="panel-header">
            <div class="panel-header-icon">
            <?= View::icon('general') ?>
            </div>
            <div class="panel-header-meta">
              <div class="panel-header-title">General</div>
              <div class="panel-header-sub">Core site identity and display preferences.</div>
            </div>
          </div>

          <div class="card-body">
            <div class="section-label">Site Information</div>
            <div class="field-group<?= !empty($fe['site_name']) ? ' has-error' : '' ?>">
              <label class="field-label" for="s-site-name">Website Name <span class="req">*</span></label>
              <input id="s-site-name" type="text" name="site_name" class="form"
                     maxlength="100" required
                     value="<?= View::e(cfgVal($cfg, 'site_name', 'Luster')) ?>">
              <p class="form-hint">Your website's name. Luster uses this in outgoing emails and admin page titles.</p>
              <?php if (!empty($fe['site_name'])): ?><p class="field-error"><?= View::e($fe['site_name'][0]) ?></p><?php endif; ?>
            </div>
            <div class="field-group<?= !empty($fe['site_url']) ? ' has-error' : '' ?>">
              <label class="field-label" for="s-site-url">Website Public URL <span class="req">*</span></label>
              <input id="s-site-url" type="url" name="site_url" class="form" maxlength="500" required
                     value="<?= View::e(cfgVal($cfg, 'site_url')) ?>">
              <p class="form-hint">Your website's public homepage URL, <i>without</i> a trailing slash. Luster uses this for outgoing emails and as a fallback for processing embedded forms.</p>
              <?php if (!empty($fe['site_url'])): ?><p class="field-error"><?= View::e($fe['site_url'][0]) ?></p><?php endif; ?>
            </div>
          </div>

          <div class="card-body">
            <div class="section-label">Owner Information</div>
            <div class="field-grid">
              <div class="field-group">
                <label class="field-label" for="s-owner-name">Display Name</label>
                <input id="s-owner-name" type="text" name="owner_name" class="form"
                       maxlength="100"
                       value="<?= View::e(cfgVal($cfg, 'owner_name')) ?>">
                <p class="form-hint">The public display name used in outgoing emails and your internal admin account.</p>
              </div>
              <div class="field-group">
                <label class="field-label" for="s-owner-email">Contact Email</label>
                <input id="s-owner-email" type="email" name="owner_email" class="form" maxlength="255"
                       value="<?= View::e(cfgVal($cfg, 'owner_email')) ?>">
                <p class="form-hint">The public contact email used for outgoing messages. <i>(This can be different from your admin login email.)</i></p>
              </div>
            </div>
          </div>

          <div class="card-body">
            <div class="section-label">Date & Time Format</div>
              <p>Choose the timezone for all date/time display throughout the admin panel.</p>
            <div class="field-grid field-grid--3">
              <div class="field-group">
                <label class="field-label" for="s-timezone">Timezone</label>
                <?php
                  $currentTz = cfgVal($cfg, 'timezone', 'UTC');
                  $commonTz  = [
                      'UTC'        => ['UTC'],
                      'America'    => [
                          'America/New_York', 'America/Chicago', 'America/Denver',
                          'America/Los_Angeles', 'America/Anchorage', 'America/Halifax',
                          'America/Toronto', 'America/Vancouver', 'America/Phoenix',
                          'America/Mexico_City', 'America/Bogota', 'America/Lima',
                          'America/Santiago', 'America/Sao_Paulo', 'America/Buenos_Aires',
                      ],
                      'Europe'     => [
                          'Europe/London', 'Europe/Dublin', 'Europe/Lisbon',
                          'Europe/Paris', 'Europe/Berlin', 'Europe/Amsterdam',
                          'Europe/Rome', 'Europe/Madrid', 'Europe/Stockholm',
                          'Europe/Warsaw', 'Europe/Athens', 'Europe/Helsinki',
                          'Europe/Istanbul', 'Europe/Moscow',
                      ],
                      'Asia'       => [
                          'Asia/Dubai', 'Asia/Karachi', 'Asia/Kolkata',
                          'Asia/Dhaka', 'Asia/Bangkok', 'Asia/Singapore',
                          'Asia/Hong_Kong', 'Asia/Shanghai', 'Asia/Tokyo',
                          'Asia/Seoul',
                      ],
                      'Pacific'    => ['Pacific/Auckland', 'Pacific/Fiji', 'Pacific/Honolulu'],
                      'Australia'  => [
                          'Australia/Perth', 'Australia/Adelaide',
                          'Australia/Sydney', 'Australia/Brisbane',
                      ],
                      'Africa'     => [
                          'Africa/Cairo', 'Africa/Johannesburg', 'Africa/Lagos',
                          'Africa/Nairobi',
                      ],
                  ];
                  $allListed = array_merge(...array_values($commonTz));
                  if (!in_array($currentTz, $allListed, true)) {
                      $commonTz['Other'] = [$currentTz];
                  }
                ?>
                <div class="select-wrap">
                  <select id="s-timezone" name="timezone">
                    <?php foreach ($commonTz as $group => $tzList): ?>
                      <optgroup label="<?= View::e($group) ?>">
                        <?php foreach ($tzList as $tz): ?>
                          <option value="<?= View::e($tz) ?>"<?= $tz === $currentTz ? ' selected' : '' ?>>
                            <?= View::e(str_replace('_', ' ', $tz)) ?>
                          </option>
                        <?php endforeach; ?>
                      </optgroup>
                    <?php endforeach; ?>
                  </select>
                </div>

              </div>
              <div class="field-group">
                <label class="field-label" for="s-date-format">Date Format</label>
                <?php
                  $dateFmtFormats = ['j M Y', 'M j, Y', 'F j, Y', 'd/m/Y', 'm/d/Y', 'Y-m-d', 'd-m-Y', 'm-d-Y'];
                  $dateFmtOptions = array_combine($dateFmtFormats, array_map(static fn($f) => date($f), $dateFmtFormats));
                  $curDateFmt = $admin_date_format ?? 'j M Y';
                ?>
                <div class="select-wrap">
                  <select id="s-date-format" name="date_format">
                    <?php foreach ($dateFmtOptions as $fmt => $example): ?>
                      <option value="<?= View::e($fmt) ?>"<?= $fmt === $curDateFmt ? ' selected' : '' ?>><?= View::e($example) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="field-group">
                <label class="field-label" for="s-time-format">Time Format</label>
                <?php
                  $timeFmtFormats = ['H:i', 'g:i A'];
                  $timeFmtOptions = array_combine($timeFmtFormats, array_map(static fn($f) => date($f), $timeFmtFormats));
                  $curTimeFmt = $admin_time_format ?? 'H:i';
                ?>
                <div class="select-wrap">
                  <select id="s-time-format" name="time_format">
                    <?php foreach ($timeFmtOptions as $fmt => $example): ?>
                      <option value="<?= View::e($fmt) ?>"<?= $fmt === $curTimeFmt ? ' selected' : '' ?>><?= View::e($example) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
            </div>
          </div>

          <div class="card-body">
            <details class="form-details"<?= !empty($fe['embed_base_url']) ? ' open' : '' ?>>
              <summary>Advanced - Embed Form URL</summary>
              <div class="form-details-body">
                <div class="field-group<?= !empty($fe['embed_base_url']) ? ' has-error' : '' ?>">
                  <label class="field-label" for="s-embed-url">Embed Form Submission URL <span class="ec-setup-help" data-desc="This is the address your forms actually send their data to when someone hits Submit &mdash; basically, which install of Luster answers the request. It's different from Host Page URLs (Owned Listings &rarr; Settings), which control the form's location on your website, not where the form itself submits to.">?</span></label>
                  <?php $_embedBaseUrl = cfgVal($cfg, 'embed_base_url') ?: rtrim(cfgVal($cfg, 'app_url'), '/'); ?>
                  <input id="s-embed-url" type="url" name="embed_base_url" class="form" maxlength="500"
                         value="<?= View::e($_embedBaseUrl) ?>">
                  <?php if (!empty($fe['embed_base_url'])): ?><p class="field-error"><?= View::e($fe['embed_base_url'][0]) ?></p><?php endif; ?>
                  <p class="form-hint">Most sites never need to change this. Only change it if your public listing pages are on a different domain or subdirectory than where Luster itself is installed.</p>
                </div>
              </div>
            </details>
          </div>

          <div class="composer-footer">
            <button type="submit" class="btn btn-primary">Save Settings</button>
            <button type="reset" class="btn btn-ghost">Clear</button>
          </div>
        </div>
      </div>
    </form>

<!-- ──── PANEL: SMTP / EMAIL ────────────────────────────────────────── -->
    <form method="POST" action="<?= $b ?>/admin/settings/smtp" class="js-warn-unsaved">
      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
      <div id="panel-smtp" class="mini-nav-panel">
        <div class="card card--gradient">
          <div class="panel-header">
            <div class="panel-header-icon">
            <?= View::icon('email') ?>
            </div>
            <div class="panel-header-meta">
              <div class="panel-header-title">SMTP &amp; Email</div>
              <div class="panel-header-sub">Outgoing mail delivery and message sender details.</div>
            </div>
          </div>

          <div class="card-body">
            <div class="section-label">Test Email</div>
            <p>Send a test message to your admin account email to confirm your mail settings are working. Sends to <strong><?= View::e($admin_user->email ?? '') ?></strong>.
              <?= (cfgVal($cfg, 'smtp_enabled') === '1') ? 'Will use SMTP (' . View::e(cfgVal($cfg, 'smtp_host')) . ').' : 'Will use your web host\'s built-in mail sending.' ?></p>
            <button type="submit" form="settings-test-email-form" class="btn btn-secondary btn-sm">Send Test Email</button>
            <?php if (($cfg['owner_email'] ?? '') === ''): ?>
              <p class="form-hint text-warn mt-md">
                Please set a Contact Email under the "General" tab before sending a test email.
              </p>
            <?php endif; ?>
          </div>

          <div class="card-body">
            <div class="section-label">SMTP Email</div>
            <div class="field-group">
              <label class="toggle-wrap">
                <input type="checkbox" name="smtp_enabled" value="1"
                       <?= (cfgVal($cfg, 'smtp_enabled') === '1') ? 'checked' : '' ?>>
                <span class="toggle-label">Send email via SMTP</span>
              </label>
              <p class="form-hint">Turn this on when you want Luster to send mail through a real email account or email service. Leave it off only if your web host's built-in PHP mail sending is already reliable.</p>
            </div>
            <div class="field-grid">
              <div class="field-group">
                <label class="field-label" for="s-smtp-host">SMTP Host</label>
                <input id="s-smtp-host" type="text" name="smtp_host" class="form"
                       maxlength="255" placeholder="e.g. smtp.gmail.com"
                       value="<?= View::e(cfgVal($cfg, 'smtp_host')) ?>">
                <p class="form-hint">The mail server address from your email provider.</p>
              </div>
              <div class="field-group">
                <label class="field-label" for="s-smtp-port">Port</label>
                <input id="s-smtp-port" type="number" name="smtp_port" class="form form--narrow"
                       min="1" max="65535"
                       value="<?= View::e((string) (int) ($cfg['smtp_port'] ?? 587)) ?>">
                <p class="form-hint">587 for TLS, 465 for SSL.</p>
              </div>
            </div>
            <div class="field-grid">
              <div class="field-group">
                <label class="field-label" for="s-smtp-user">SMTP Username</label>
                <input id="s-smtp-user" type="text" name="smtp_user" class="form"
                       maxlength="255" autocomplete="off"
                       value="<?= View::e(cfgVal($cfg, 'smtp_user')) ?>">
                <p class="form-hint">Usually your full email address, unless your provider says otherwise.</p>
              </div>
              <div class="field-group">
                <label class="field-label" for="s-smtp-pass">SMTP Password</label>
                <input id="s-smtp-pass" type="password" name="smtp_pass" class="form"
                       maxlength="255" autocomplete="new-password"
                       placeholder="<?= (cfgVal($cfg, 'smtp_pass') !== '') ? '(password stored - leave blank to keep)' : '' ?>">
                <p class="form-hint">Leave blank to keep the current stored password. Enter a new value to replace it.</p>
              </div>
            </div>
            <div class="field-group">
              <label class="field-label" for="s-smtp-secure">Encryption</label>
              <div class="select-wrap">
                <select id="s-smtp-secure" name="smtp_secure">
                  <?php
                    $curSecure = cfgVal($cfg, 'smtp_secure', 'tls');
                    $secureOpts = ['tls' => 'STARTTLS (port 587, recommended)', 'ssl' => 'SMTPS (port 465)', 'none' => 'None (not recommended)'];
                  ?>
                  <?php foreach ($secureOpts as $val => $label): ?>
                    <option value="<?= View::e($val) ?>"<?= $val === $curSecure ? ' selected' : '' ?>><?= View::e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <p class="form-hint">Use the encryption type your email provider lists for outgoing SMTP.</p>
            </div>
            <div class="field-grid">
              <div class="field-group">
                <label class="field-label" for="s-smtp-from">From Address</label>
                <input id="s-smtp-from" type="email" name="smtp_from" class="form"
                       maxlength="255" placeholder="Defaults to Contact Email"
                       value="<?= View::e(cfgVal($cfg, 'smtp_from')) ?>">
                <p class="form-hint">The sender email address recipients see. Leave blank to use the Contact Email above.</p>
              </div>
              <div class="field-group">
                <label class="field-label" for="s-smtp-from-name">From Name</label>
                <input id="s-smtp-from-name" type="text" name="smtp_from_name" class="form"
                       maxlength="100" placeholder="Defaults to Owner Name"
                       value="<?= View::e(cfgVal($cfg, 'smtp_from_name')) ?>">
                <p class="form-hint">The sender name recipients see. Leave blank to use Owner Name.</p>
              </div>
            </div>
          </div>

          <div class="composer-footer">
            <button type="submit" class="btn btn-primary">Save Settings</button>
            <button type="reset" class="btn btn-ghost">Clear</button>
          </div>
        </div>
      </div>
    </form>


<!-- ──── PANEL: NOTIFICATIONS ────────────────────────────────────── -->
    <div id="panel-notifications" class="mini-nav-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('bell') ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Notifications</div>
            <div class="panel-header-sub">Control which automated email alerts Luster sends to administrators.</div>
          </div>
        </div>

        <form method="POST" action="<?= $b ?>/admin/settings/notifications">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

          <div class="card-body">
            <div class="section-label">Admin Alerts</div>

            <div class="field-row">
              <label class="field-label" for="notif-update-email">Luster Updates</label>
              <div>
                <label class="toggle-wrap">
                  <input type="hidden" name="update_email_notify" value="0">
                  <input type="checkbox" id="notif-update-email" name="update_email_notify" value="1"
                         <?= ($site_settings['update_email_notify'] ?? '1') === '1' ? 'checked' : '' ?>>
                  <span class="toggle-label">Email me when a new Luster update is available.</span>
                </label>
                <p class="form-hint">Sends one email when an update is detected.</p>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label" for="notif-pending-digest">Pending Digest</label>
              <div>
                <label class="toggle-wrap">
                  <input type="hidden" name="pending_digest_enabled" value="0">
                  <input type="checkbox" id="notif-pending-digest" name="pending_digest_enabled" value="1"
                         <?= ($site_settings['pending_digest_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                  <span class="toggle-label">Email me a weekly summary of all pending items.</span>
                </label>
                <p class="form-hint">Sends at most one email per week.</p>
              </div>
            </div>
          </div>

          <div class="card-body">
            <div class="section-label">Overdue Notifications</div>

            <div class="field-row">
              <label class="field-label" for="notif-stale-days">Days until Overdue Warning</label>
              <div>
                <input id="notif-stale-days" type="number" name="stale_days" class="form form--compact"
                       min="1" max="365"
                       value="<?= View::e($site_settings['stale_days'] ?? '45') ?>">
                <p class="form-hint">Shows a dashboard warning when a listing hasn't been updated in X many days. Default: 45.</p>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label" for="notif-overdue-email">Overdue Email</label>
              <div>
                <label class="toggle-wrap">
                  <input type="hidden" name="overdue_notify_enabled" value="0">
                  <input type="checkbox" id="notif-overdue-email" name="overdue_notify_enabled" value="1"
                         <?= ($site_settings['overdue_notify_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                  <span class="toggle-label">Email me a reminder when listings haven't been updated in X many days.</span>
                </label>
                <p class="form-hint">Sends at most one reminder per 24 hours.</p>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label" for="notif-overdue-days">Days Until Overdue Email</label>
              <div>
                <input id="notif-overdue-days" type="number" name="overdue_days" class="form form--compact"
                       min="1" max="365"
                       value="<?= View::e($site_settings['overdue_days'] ?? '55') ?>">
                <p class="form-hint">Sends the email reminder when this many days have passed without an update. Default: 55.</p>
              </div>
            </div>

          <?php
            // Only set once an email actually goes out, unlike overdue_notify_last_sent,
            // the 24-hour timer (see ScheduledChecks::sendOverdue()).
            $lastSentTs = (int) ($site_settings['overdue_notify_last_emailed'] ?? '0');
            if ($lastSentTs > 0) {
                $nfDatePart = date($admin_date_format ?? 'j M Y', $lastSentTs);
                $nfTimePart = date($admin_time_format ?? 'H:i', $lastSentTs);
                $nfLastSent = $nfDatePart . ' at ' . $nfTimePart;
            } else {
                $nfLastSent = 'Never';
            }
          ?>

            <div class="field-row">
              <label class="field-label">Last Overdue Email Sent</label>
              <div>
                <p>Last notification sent: <strong><?= View::e($nfLastSent) ?></strong></p>
                <button type="button" class="btn btn-quaternary btn-sm"
                        data-submit-form="overdue-now-form">
                  <?= View::icon('email') ?> Send Overdue Email Now
                </button>
                <p class="form-hint">Only sends if at least one listing is overdue. This isn't a test email: to check that your email works, use Send Test Email under <a href="#panel-smtp" class="link">SMTP &amp; Email</a>.</p>
              </div>
            </div>
          </div>

          <?php include __DIR__ . '/_own-listings.php'; ?>

          <div class="card-body">
            <?php if (($cfg['owner_email'] ?? '') === ''): ?>
              <div class="callout callout-warn mb-lg">There's no Contact Email yet, so none of these emails can be sent. Add one under <a href="#panel-general" class="link">General</a>.</div>
            <?php endif; ?>

            <details class="form-details">
            <summary>Advanced - Cron Jobs</summary>
            <div class="form-details-body">

            <p>Last checked: <strong><?= View::e($checks_last ?? 'Not yet') ?></strong>.</p>
            <?php if (!empty($wishlist_watch_on) || $ownOn): ?>
              <p><?= !empty($wishlist_watch_on) && $ownOn
                  ? 'The Wishlist Watcher and the network warnings check the same way, except when you\'re signed in here: they wait'
                  : (!empty($wishlist_watch_on) ? 'The Wishlist Watcher checks' : 'The network warnings check') . ' the same way, except when you\'re signed in here: it waits' ?> for a visit, your checking link or your scheduled task.</p>
            <?php endif; ?>

            <div class="field-row">
              <label class="field-label" for="notif-visitor-checks">Visitors Check</label>
              <div>
                <label class="toggle-wrap">
                  <input type="hidden" name="scheduled_visitor_trigger" value="0">
                  <input type="checkbox" id="notif-visitor-checks" name="scheduled_visitor_trigger" value="1"
                         <?= ($site_settings['scheduled_visitor_trigger'] ?? '1') === '1' ? 'checked' : '' ?>>
                  <span class="toggle-label">Let visits to my site trigger these emails.</span>
                </label>
                <p class="form-hint">Visits to your listing pages trigger checks for due emails. Turn this off to check only through the admin area, checking link, or scheduled task.</p>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label">Host Cron Jobs</label>
              <div>
                <div class="readonly-field embed-snippet">php <?= View::e($cron_script ?? '') ?></div>
                <p class="form-hint">For hosts that allow scheduled tasks via <strong>Cron Jobs</strong>.</p>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label">Third Party Cron Jobs</label>
              <div>
                <?php if (($checking_link ?? '') !== ''): ?>
                  <div class="readonly-field embed-snippet"><?= View::e($checking_link) ?></div>
                  <div class="actions-row actions-row--wrap mt-sm">
                    <button type="button" class="btn btn-secondary btn-sm embed-copy-btn" data-copy="<?= View::e($checking_link) ?>">Copy Link</button>
                    <button type="submit" name="new_checking_link" value="1" class="btn btn-quaternary btn-sm">Make a New Link</button>
                  </div>
                  <p class="form-hint">If you're using a free scheduling site, like cron-job.org, use the link above and set it to open the link once a day.</p>
                  <p class="form-hint"><b>Keep this to yourself</b>. Making a new link stops the old one working, and saves the settings above too.</p>
                <?php else: ?>
                  <p class="form-hint text-warn">Your checking link couldn't be shown just now. Reload this page to try again.</p>
                <?php endif; ?>
              </div>
            </div>
              </div>
            </details>
          </div>

          <div class="composer-footer">
            <button type="submit" class="btn btn-primary">Save Notification Settings</button>
            <button type="reset" class="btn btn-ghost">Clear</button>
          </div>
        </form>

        <form id="overdue-now-form" method="POST"
              action="<?= $b ?>/admin/listings/settings/send-overdue-now" style="display:none">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
        </form>
        <form id="own-listings-check-form" method="POST"
              action="<?= $b ?>/admin/settings/own-listings/check" style="display:none">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
        </form>
      </div>
    </div>


<!-- ──── PANEL: SPAM FILTERING───────────────────────────────────────────── -->
    <div id="panel-blacklist" class="mini-nav-panel">
      <?php
        // FormQuestionsController::editorData() for the collective (0).
        $fq = $form_questions ?? ['ready' => false, 'rows' => [], 'saved' => 0, 'own' => false, 'error' => null];

        // The four parts of this panel, one tab each. Their forms send you back to
        // /admin/settings?tab=<id>#panel-blacklist, and admin.js (section 13) opens
        // the tab named in ?tab=, so you land on the tab you saved from.
        $spamTabs = [
          'spam-questions'   => ['label' => 'Spam Questions',          'count' => 0,                                'badge' => ''],
          'spam-words'       => ['label' => 'Blocked Words and Links', 'count' => 0,                                'badge' => ''],
          'spam-emails'      => ['label' => 'Blocked Emails',          'count' => count($blacklist_entries ?? []), 'badge' => 'badge-info'],
          'spam-rate-limits' => ['label' => 'Rate Limits',             'count' => count($rate_limit_blocks ?? []), 'badge' => 'badge-pending'],
        ];
      ?>
      <div class="tabs-wrap">
        <div class="tabs">
          <?php foreach ($spamTabs as $tabId => $tab): ?>
            <button type="button" class="tabs-btn<?= $tabId === 'spam-questions' ? ' active' : '' ?>" data-tab="<?= View::e($tabId) ?>">
              <?= View::e($tab['label']) ?>
              <?php if ($tab['count'] > 0): ?><span class="badge <?= $tab['badge'] ?> badge-inline-sm"><?= (int) $tab['count'] ?></span><?php endif; ?>
            </button>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="tabs-select-wrap">
        <span class="overview-section-title">Section</span>
        <div class="select-wrap flex-fill">
          <select class="tabs-select" aria-label="Spam Filtering section">
            <?php foreach ($spamTabs as $tabId => $tab): ?>
              <option value="<?= View::e($tabId) ?>"><?= View::e($tab['label']) ?><?= $tab['count'] > 0 ? ' (' . (int) $tab['count'] . ')' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div id="tab-spam-questions" class="tabs-panel active">
      <div class="card card--gradient" id="spam-questions">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('spamq') ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Spam Questions</div>
            <div class="panel-header-sub">Ask visitors a random question to help reduce spam.</div>
          </div>
        </div>

        <?php if (!$fq['ready']): ?>
          <div class="card-body">
            <div class="callout callout-warn">
              <?= View::icon('alert') ?>
              <div>Spam questions need one more step after updating: go to <strong>System &amp; Updates</strong> and click <strong>Run migrations</strong>. Until then your forms ask the 10 built-in questions.</div>
            </div>
          </div>
        <?php else: ?>
          <div class="card-body q-status">
            <?php if ($fq['saved'] > 0): ?>
              <p class="q-status-text">Your forms use <strong>your own <?= (int) $fq['saved'] ?> question<?= $fq['saved'] === 1 ? '' : 's' ?></strong>.</p>
              <form method="POST" action="<?= $b ?>/admin/blacklist/questions/reset" class="q-status-action"
                    data-confirm="Go back to the built-in questions? Your own questions will be deleted.">
                <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                <button type="submit" class="btn btn-quaternary btn-sm">Go Back to the Built-In Questions</button>
              </form>
            <?php else: ?>
              <p class="q-status-text">Your forms use the <strong><?= count(FormQuestions::BUILT_IN) ?> built-in questions</strong>. Change them below and save to make them your own.</p>
            <?php endif; ?>
          </div>

          <form method="POST" action="<?= $b ?>/admin/blacklist/questions" class="js-warn-unsaved">
            <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

            <div class="card-body q-editor-body">
              <?php if ($fq['error'] !== null): ?><p class="field-error mb-lg"><?= View::e($fq['error']) ?></p><?php endif; ?>

              <?php
                $qRows = $fq['rows'];
                require LUSTER_BASE . '/templates/admin/_form-question-rows.php';
              ?>

              <details class="form-details mt-xl">
                <summary>How answers are matched</summary>
                <div class="form-details-body">
                  <p class="form-hint">Capitals, quote marks around the answer, a <code>.</code> <code>!</code> or <code>?</code> at the end, and a starting "a", "an" or "the" are ignored, so "A cow." matches <code>cow</code>.</p>
                  <p class="form-hint">Numbers must match as typed: list <code>4, four</code> to accept both.</p>
                </div>
              </details>
              <p class="form-hint">To give one listing its own questions, go to <strong>Edit Listing &rarr; Forms</strong>.</p>
            </div>

            <div class="composer-footer">
              <button type="submit" class="btn btn-primary">Save Questions</button>
            </div>
          </form>
        <?php endif; ?>
      </div>
      </div>

      <?php
        // BlacklistController::rulesData().
        $sr = $spam_rules ?? ['words' => '', 'limit' => '2', 'error' => null];
      ?>
      <div id="tab-spam-words" class="tabs-panel">
      <div class="card card--gradient" id="spam-rules">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('blacklist') ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Blocked Words & Links</div>
            <div class="panel-header-sub">Turn away public form submissions that use a forbidden word from this list or put too many links in a message.</div>
          </div>
        </div>

        <form method="POST" action="<?= $b ?>/admin/blacklist/rules" class="js-warn-unsaved">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

          <div class="card-body">
            <?php if ($sr['error'] !== null): ?><p class="field-error"><?= View::e($sr['error']) ?></p><?php endif; ?>

            <div class="field-row">
              <label class="field-label" for="spam-blocked-words">Blocked Words</label>
              <div>
                <textarea id="spam-blocked-words" name="spam_blocked_words" class="form" rows="6"
                          placeholder="One per line, like: seo services"><?= View::e($sr['words']) ?></textarea>
                <p class="form-hint">One word, phrase or web address per line. Matches whole words; capitals don't matter.</p>
              </div>
            </div>

            <div class="field-row">
              <label class="field-label" for="spam-link-limit">Link Limit</label>
              <div>
                <input id="spam-link-limit" type="number" name="spam_link_limit" class="form form--compact"
                       min="0" max="<?= FormTextRules::MAX_LINK_LIMIT ?>" step="1" placeholder="No limit"
                       value="<?= View::e($sr['limit']) ?>">
                <p class="form-hint">Maximum links per message on Contact, Affiliate Application and Adoption forms.<br>0 = no links allowed. Blank = unlimited links allowed. Default = 2 links maximum allowed.</p>
              </div>
            </div>
            <details class="form-details">
              <summary>How matching works</summary>
              <div class="form-details-body">
                <p class="form-hint"><strong>Blocked words:</strong> enter a word, phrase or web address, like <code>linktr.ee</code>. Each entry matches whole words, so <code>seo</code> doesn't block "Seoul", and <code>vpn</code> doesn't catch "AuroraVpn": add <code>auroravpn</code> too.</p>
                <p class="form-hint"><strong>Forms checked for blocked words:</strong> every box someone types in on the Join, Contact, Affiliate Application, Adoption, Code Donation and KIM Join forms.</p>
                <p class="form-hint"><strong>Link counting:</strong> each web address counts once, including addresses hidden inside links. A link that shows its own address counts once.</p>
              </div>
            </details>
          </div>

          <div class="composer-footer">
            <button type="submit" class="btn btn-primary">Save Blocked Words and Links</button>
          </div>
        </form>
      </div>
      </div>

      <div id="tab-spam-emails" class="tabs-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('blacklist') ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Blocked Emails</div>
            <div class="panel-header-sub">Block specific email addresses or whole email domains from public forms.</div>
          </div>
        </div>

        <form method="POST" action="<?= $b ?>/admin/blacklist/add">
          <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">

          <div class="card-body">
            <div class="field-grid">
              <div class="field-group">
                <label class="field-label" for="bl-pattern">Email Pattern <span class="req">*</span></label>
                <input id="bl-pattern" type="text" name="pattern" class="form" maxlength="255" required
                       placeholder="spam@example.com  or  @spam.com">
                <p class="form-hint">Use a full email address to block one person, or start with <code>@</code> to block everyone from that email domain.</p>
              </div>
              <div class="field-group">
                <label class="field-label" for="bl-note">Note</label>
                <input id="bl-note" type="text" name="note" class="form"
                       maxlength="500" placeholder="Why this address was blocked">
                <p class="form-hint">Optional. Internal note &mdash; not shown to visitors.</p>
              </div>
            </div>
          </div>

          <div class="composer-footer">
            <button type="submit" class="btn btn-primary">Add Filter Rule</button>
            <button type="reset" class="btn btn-ghost">Clear</button>
          </div>
        </form>
      </div>

      <?php if (empty($blacklist_entries)): ?>
        <div class="card empty">
          <?= View::icon('blacklist', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
          <div><strong>No spam filter patterns found.</strong></div>
          <div>Add email addresses or domains above to prevent them from joining.</div>
        </div>
      <?php else: ?>
        <div class="card">
          <div class="card-head">
            <span>Blocked Patterns</span>
            <span class="card-head-sub">&mdash; <?= count($blacklist_entries) ?> entr<?= count($blacklist_entries) === 1 ? 'y' : 'ies' ?></span>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Pattern</th>
                  <th>Note</th>
                  <th class="actions-col">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($blacklist_entries as $entry): ?>
                <tr>
                  <td><code><?= View::e($entry['pattern']) ?></code></td>
                  <td><?= $entry['note'] !== '' ? View::e($entry['note']) : '&mdash;' ?></td>
                  <td class="actions-col">
                    <form method="POST"
                          action="<?= $b ?>/admin/blacklist/<?= (int) $entry['id'] ?>/delete"
                          class="action-form-inline"
                          data-del-modal data-del-entity="blacklist"
                          data-del-name="<?= View::e($entry['pattern']) ?>">
                      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                      <button type="submit" class="btn btn-danger btn-sm btn-icon" aria-label="Delete" title="Delete"><?= View::icon('delete') ?></button>
                    </form>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>
      </div>

      <div id="tab-spam-rate-limits" class="tabs-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('timer', ['width' => 20, 'height' => 20]) ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">Rate Limits</div>
            <div class="panel-header-sub">Every public form blocks an IP address after too many attempts within an hour (or 15 minutes for admin login). Clear a block early instead of waiting it out.</div>
          </div>
        </div>

        <div class="card-body">
          <form method="POST" action="<?= $b ?>/admin/rate-limits/clear-mine">
            <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
            <button type="submit" class="btn btn-quaternary btn-sm">Unblock My IP (<?= View::e($my_ip ?? '') ?>)</button>
            <p class="form-hint">Lifts every block on your own IP address in one click &mdash; handy while you're testing forms yourself.</p>
          </form>
        </div>
      </div>

      <?php if (empty($rate_limit_blocks)): ?>
        <div class="card empty">
          <?= View::icon('timer', ['class' => 'empty-icon', 'width' => 32, 'height' => 32]) ?>
          <div><strong>No active rate limit blocks.</strong></div>
          <div>Nobody is currently blocked from submitting a public form.</div>
        </div>
      <?php else: ?>
        <div class="card">
          <div class="card-head">
            <span>Active Blocks</span>
            <span class="card-head-sub">&mdash; <?= count($rate_limit_blocks) ?> block<?= count($rate_limit_blocks) === 1 ? '' : 's' ?></span>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>IP Address</th>
                  <th>Form</th>
                  <th>Attempts</th>
                  <th>Blocked Until</th>
                  <th class="actions-col">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($rate_limit_blocks as $block): ?>
                <tr>
                  <td><code><?= View::e($block['identifier']) ?></code></td>
                  <td><?= View::e($block['action_label']) ?></td>
                  <td><?= (int) $block['attempts'] ?></td>
                  <td class="text-muted nowrap"><?= View::e(date(($admin_date_format ?? 'j M Y') . ', ' . ($admin_time_format ?? 'H:i'), strtotime($block['blocked_until']))) ?></td>
                  <td class="actions-col">
                    <form method="POST"
                          action="<?= $b ?>/admin/rate-limits/<?= (int) $block['id'] ?>/clear"
                          class="action-form-inline">
                      <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
                      <button type="submit" class="btn btn-quaternary btn-sm">Unblock</button>
                    </form>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>
      </div>
    </div>


<!-- ──── PANEL: SYSTEM & Updates ──────────────────────────────────────────────── -->
    <div id="panel-system" class="mini-nav-panel">
      <div class="card card--gradient">
        <div class="panel-header">
          <div class="panel-header-icon">
            <?= View::icon('wrench') ?>
          </div>
          <div class="panel-header-meta">
            <div class="panel-header-title">System & Updates</div>
            <div class="panel-header-sub">Version, server, and database details useful when troubleshooting.</div>
          </div>
        </div>

        <?php if (($htaccess_base_actual ?? null) !== null): ?>
        <div class="callout callout-warn" style="margin:1.25rem 1.5rem 0">
          <?= View::icon('caution') ?>
          <div>
            <strong>RewriteBase mismatch.</strong>
            Your <code>public/.htaccess</code> has
            <code>RewriteBase <?= View::e($htaccess_base_actual) ?></code>
            but your install URL suggests it should be
            <code>RewriteBase <?= View::e($htaccess_base_expected) ?></code>.
            Clean admin URLs may 404. Open <code>public/.htaccess</code>,
            find the <code>RewriteBase</code> line, and update it.
          </div>
        </div>
        <?php endif; ?>



        <!-- About (script + server) -->
        <div class="card-body">
          <div class="section-label">About</div>
          <?php
            $us         = $update_status;
            $checkedFmt = ($admin_date_format ?? 'j M Y') . ', ' . ($admin_time_format ?? 'H:i');
            $checkedStr = $us->checkedAt !== null ? date($checkedFmt, $us->checkedAt) : null;
          ?>
          <div class="field-row">
            <span class="field-label">Name</span>
            <div>Luster</div>
          </div>
          <div class="field-row">
            <span class="field-label">Install Path</span>
            <?php $_sysInstallPath = cfgVal($cfg, 'install_path') ?: (rtrim(str_replace('\\', '/', LUSTER_BASE), '/') . '/'); ?>
            <div class="text-mono text-dim"><?= View::e($_sysInstallPath) ?></div>
          </div>
          <div class="field-row">
            <span class="field-label">Installed Version</span>
            <div><?= View::e(Version::CURRENT) ?></div>
          </div>
          <?php if (!$us->neverChecked): ?>
          <div class="field-row">
            <span class="field-label">Latest Version</span>
            <div>
              <?php if ($us->latest !== null): ?>
                <?= View::e($us->latest) ?>
              <?php elseif (!$us->checkFailed): ?>
                No releases published yet
              <?php else: ?>
                Unknown
              <?php endif; ?>
            </div>
          </div>
          <div class="field-row">
            <span class="field-label">Release Status</span>
            <div class="status-inline">
              <?php if ($us->checkFailed): ?>
                <span class="badge badge-inactive">Check failed</span>
                <?php if ($us->error !== null): ?><?= View::e($us->error) ?><?php endif; ?>
              <?php elseif ($us->latest === null): ?>
                <span class="badge badge-inactive">No releases yet</span>
              <?php elseif ($us->updateAvailable): ?>
                <span class="badge badge-pending">Update available</span>
                <a href="<?= $b ?>/admin/update" class="btn btn-download btn-sm">Prepare Update &rarr;</a>
              <?php else: ?>
                <span class="badge badge-current">Up to date</span>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>
          <div class="field-row">
            <span class="field-label">Last Checked</span>
            <div class="status-inline">
              <?php if (!$us->neverChecked): ?><?= View::e($checkedStr ?? '') ?><?php endif; ?>
              <button type="button" id="update-check-btn" class="btn btn-secondary btn-xs"
                      data-url="<?= View::e($b) ?>/admin/settings/check-update"
                      data-csrf="<?= View::e($csrf_token ?? '') ?>">
                <?= View::icon('refresh') ?> Check for Updates
              </button>
              <span id="update-check-result" style="font-size:var(--fs-sm)">
                <?php if ($us->neverChecked): ?><span class="text-dim">No update check has been run yet</span><?php endif; ?>
              </span>
            </div>
          </div>
          <div class="field-row">
            <span class="field-label">PHP Version</span>
            <div><?= View::e($php_version) ?></div>
          </div>
          <div class="field-row">
            <span class="field-label">Database</span>
            <div><?= View::e($db_version) ?></div>
          </div>
        </div>

        <!-- Backup -->
        <div class="card-body">
          <div class="section-label">Backup</div>
          <p class="text-dim mb-xl">
            Downloads a ZIP of all Luster files (including uploaded images) and a SQL dump of
            every Luster and member table. Nothing is stored on the server after the download starts.
          </p>
          <form method="post" action="<?= View::e($b) ?>/admin/sysinfo/backup">
            <input type="hidden" name="_csrf" value="<?= View::e($csrf_token ?? '') ?>">
            <button type="submit" class="btn btn-download">
              <?= View::icon('download') ?> Download Full Backup
            </button>
          </form>
        </div>

        <!-- Hosting Health (collapsible) -->
        <?php $hd = $health_data ?? []; ?>
        <div class="card-body">
          <details class="form-details">
            <summary>Hosting Health</summary>
            <div class="form-details-body">
              <?php
                $extLabels = [
                  'pdo_mysql'  => 'PDO MySQL',
                  'curl'       => 'cURL',
                  'fileinfo'   => 'File information (fileinfo)',
                  'gd_imagick' => 'Image processing (GD or Imagick)',
                  'json'       => 'JSON',
                  'mbstring'   => 'Multibyte strings (mbstring)',
                ];
              ?>
              <div class="field-grid">
                <div>
                  <?php foreach ($extLabels as $key => $label):
                    $ok = (bool) ($hd['extensions'][$key] ?? false); ?>
                  <div class="sysinfo-ext-item mb-sm">
                    <?php if ($ok): ?>
                      <span class="badge badge-current">Available</span>
                    <?php else: ?>
                      <span class="badge badge-error">Missing</span>
                    <?php endif; ?>
                    <?= View::e($label) ?>
                  </div>
                  <?php endforeach; ?>
                </div>
                <div>
                  <div class="field-row">
                    <span class="field-label">Upload path writable</span>
                    <div class="status-inline">
                      <?php if ($hd['uploads_writable'] ?? false): ?>
                        <span class="badge badge-current">Writable</span>
                      <?php else: ?>
                        <span class="badge badge-error">Not writable</span>
                        <span class="text-dim">public/uploads/</span>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="field-row">
                    <span class="field-label">Logs path writable</span>
                    <div class="status-inline">
                      <?php if ($hd['logs_writable'] ?? false): ?>
                        <span class="badge badge-current">Writable</span>
                      <?php else: ?>
                        <span class="badge badge-error">Not writable</span>
                        <span class="text-dim">storage/logs/</span>
                      <?php endif; ?>
                    </div>
                  </div>
                  <?php $spd = $session_path_diagnostics ?? null; ?>
                  <?php if ($spd !== null): ?>
                  <div class="field-row">
                    <span class="field-label">Session Storage</span>
                    <div>
                      <span class="status-inline">
                        <?php if (!($spd['probeOk'] ?? true)): ?>
                          <span class="badge badge-error">Not writable</span>
                        <?php elseif ($spd['usedFallback']): ?>
                          <span class="badge badge-pending">Fallback in use</span>
                        <?php else: ?>
                          <span class="badge badge-current">Default path</span>
                        <?php endif; ?>
                        <span class="text-mono text-dim"><?= View::e($spd['path']) ?></span>
                      </span>
                      <?php if (!($spd['probeOk'] ?? true)): ?>
                        <p class="form-hint" style="color:var(--danger)">
                          Luster could not write to any session storage location. Logins will not
                          work until write permissions are fixed on the storage path above or on
                          your server&rsquo;s <code>session.save_path</code>. Contact your host.
                        </p>
                      <?php elseif ($spd['usedFallback']): ?>
                        <p class="form-hint">
                          Your server&rsquo;s configured session storage location was not writable, so
                          Luster is using a fallback location instead. Logins and member sessions still
                          work normally, but consider asking your host to fix write permissions on the
                          default <code>session.save_path</code>.
                        </p>
                      <?php endif; ?>
                    </div>
                  </div>
                  <?php endif; ?>
                  <?php
                    $applied = $hd['applied_migration'] ?? null;
                    $latest  = $hd['latest_migration']  ?? null;
                  ?>
                  <div class="field-row">
                    <span class="field-label">Migration state</span>
                    <div class="status-inline">
                      <?php if ($applied === null): ?>
                        <span class="badge badge-inactive">Unknown</span>
                      <?php elseif ($latest !== null && $applied >= $latest): ?>
                        <span class="badge badge-current">Up to date (<?= (int) $applied ?>)</span>
                      <?php else: ?>
                        <span class="badge badge-pending">Pending</span>
                        <span class="text-dim">Applied <?= (int) $applied ?> of <?= (int) $latest ?></span>
                        <a href="<?= $b ?>/migrate/" class="link" style="font-size:var(--fs-sm)">Run migrations &rarr;</a>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="field-row">
                    <span class="field-label">Outbound HTTPS</span>
                    <div class="status-inline">
                      <button type="button" id="health-check-http-btn" class="btn btn-secondary btn-xs"
                              data-url="<?= View::e($b) ?>/admin/settings/check-http"
                              data-csrf="<?= View::e($csrf_token ?? '') ?>">
                        Test connection
                      </button>
                      <span id="health-check-http-result" style="font-size:var(--fs-sm)"></span>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </details>
        </div>

        <!-- Database Connection (collapsible) -->
        <div class="card-body">
          <details class="form-details">
            <summary>Database Connection</summary>
            <div class="form-details-body">
              <p class="form-details-desc">Values from <code>config/app.php</code> &mdash; shown here so you can verify what database this install is pointing at.</p>
              <div class="field-row">
                <span class="field-label">Host</span>
                <div><?= View::e(cfgVal($cfg, 'db_host', 'localhost')) ?></div>
              </div>
              <div class="field-row">
                <span class="field-label">Database</span>
                <div><?= View::e(cfgVal($cfg, 'db_name')) ?></div>
              </div>
              <div class="field-row">
                <span class="field-label">User</span>
                <div><?= View::e(cfgVal($cfg, 'db_user')) ?></div>
              </div>
              <div class="field-row">
                <span class="field-label">Debug mode</span>
                <div class="status-inline">
                  <?php if ($cfg['app_debug'] ?? false): ?>
                    <span class="badge badge-error">Enabled</span>
                    <span class="text-dim">Turn off on a live public site.</span>
                  <?php else: ?>
                    <span class="badge badge-inactive">Disabled</span>
                  <?php endif; ?>
                </div>
              </div>
              <div class="field-row">
                <span class="field-label">Install URL</span>
                <div class="text-mono text-dim"><?= View::e(cfgVal($cfg, 'app_url')) ?></div>
              </div>
            </div>
          </details>
        </div>
      </div>
    </div>
  </div>
</div>
