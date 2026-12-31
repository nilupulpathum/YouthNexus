<?php
/**
 * Profile Settings View — CRUD-03
 */
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css', ROOT . '/assets/css/settings.css?v=20261231'];
$pageScripts = [ROOT . '/assets/js/settings.js?v=20261231b'];
$maskedEmail = $maskedEmail ?? '';
$csrfToken = $csrf_token ?? '';
$profilePictureUrl = trim((string) ($user['profile_picture_url'] ?? ''));

require __DIR__ . '/../partials/icons.view.php';
require __DIR__ . '/../layouts/dashboard-start.view.php';

$settingsInitials = strtoupper(
    mb_substr($user['first_name'] ?? 'Y', 0, 1) . mb_substr($user['last_name'] ?? 'N', 0, 1)
);
$roleKey = strtolower((string) ($userRole ?? ''));
$workspaceRoutes = [
    'zonalcoordinator' => 'zonalcoordinator',
    'zonalsecretary' => 'zonalsecretary',
    'zonaltreasurer' => 'zonaltreasurer',
    'nyscadministrator' => 'nationaldashboard',
    'divisionalcoordinator' => 'divisionalcoordinator',
    'divisionalsecretary' => 'divisionalsecretary',
    'divisionaltreasurer' => 'divisionaltreasurer',
    'clubpresident' => 'president',
    'clubsecretary' => 'secretary',
    'clubtreasurer' => 'treasurer',
    'clubmember' => 'member',
    'member' => 'member',
];
$workspaceRoute = $workspaceRoutes[$roleKey] ?? 'home';
?>

<div class="settings-container">
    <p><a class="dw-button dw-button--ghost" href="<?= ROOT ?>/<?= $escape($workspaceRoute) ?>"><span aria-hidden="true">‹</span> Back to workspace</a></p>
    <!-- Tabs Navigation -->
    <nav class="settings-tabs">
        <button type="button" class="tab-btn is-active" data-target="profile-settings">
            <span class="icon"><?= yn_icon('user') ?></span> Edit Profile
        </button>
        <button type="button" class="tab-btn" data-target="security-settings">
            <span class="icon"><?= yn_icon('lock') ?></span> Security
        </button>
        <button type="button" class="tab-btn" data-target="notification-settings">
            <span class="icon"><?= yn_icon('bell') ?></span> Notifications
        </button>
    </nav>

    <!-- Settings Content -->
    <div class="settings-content">
        <!-- Profile Settings -->
        <section id="profile-settings" class="settings-pane is-active">
            <div class="pane-header">
                <h2>Profile Information</h2>
                <p>Update your personal details and how others see you.</p>
            </div>
            <form class="settings-form" id="profile-form" data-action-base="<?= ROOT ?>/settings">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <div class="avatar-edit-section">
                    <div class="profile-avatar-preview" id="avatar-preview">
                        <?php if ($profilePictureUrl !== ''): ?>
                            <img id="avatar-preview-img" src="<?= ROOT ?>/../<?= $escape($profilePictureUrl) ?>" alt="Profile picture">
                            <span class="profile-initials" id="avatar-preview-initials" aria-hidden="true" hidden><?= $escape($settingsInitials) ?></span>
                        <?php else: ?>
                            <span class="profile-initials" id="avatar-preview-initials" aria-hidden="true"><?= $escape($settingsInitials) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="avatar-actions">
                        <button type="button" class="btn-upload" id="btn-upload">Upload new picture</button>
                        <input type="file" id="avatar-input" accept="image/jpeg,image/png,image/webp" hidden>
                        <button type="button" class="btn-delete" id="btn-delete-picture">Delete</button>
                    </div>
                </div>
                <p id="avatar-message" class="dw-field-error" hidden></p>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="first-name">First Name</label>
                        <input type="text" id="first-name" name="first_name" maxlength="50" value="<?= $escape($user['first_name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="last-name">Last Name</label>
                        <input type="text" id="last-name" name="last_name" maxlength="50" value="<?= $escape($user['last_name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" id="email" name="email" maxlength="100" value="<?= $escape($user['email']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="phone">Phone Number</label>
                        <input type="text" id="phone" name="phone" maxlength="20" value="<?= $escape($user['phone']) ?>">
                    </div>
                    <div class="form-group full-width">
                        <label for="address">Address</label>
                        <input type="text" id="address" name="address" maxlength="255" value="<?= $escape($user['address']) ?>">
                    </div>
                </div>

                <p id="profile-form-message" class="dw-field-error" hidden></p>
                <div class="form-footer">
                    <button type="submit" class="btn-save">Save Changes</button>
                    <button type="button" class="btn-cancel" id="btn-cancel-profile">Cancel</button>
                </div>
            </form>
        </section>

        <!-- Security Settings -->
        <section id="security-settings" class="settings-pane">
            <div class="pane-header">
                <h2>Security</h2>
                <p>Manage your password and account security.</p>
            </div>
            <form class="settings-form" id="security-form" novalidate data-action-base="<?= ROOT ?>/settings">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <div class="form-group">
                    <label for="current-password">Current Password</label>
                    <input type="password" id="current-password" name="current" placeholder="••••••••" autocomplete="current-password">
                </div>
                <div class="form-group">
                    <label for="new-password">New Password</label>
                    <input type="password" id="new-password" name="new" placeholder="••••••••" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label for="confirm-password">Re-enter New Password</label>
                    <input type="password" id="confirm-password" name="confirm" placeholder="••••••••" autocomplete="new-password">
                </div>
                <p id="pw-form-error" class="dw-field-error" hidden></p>
                <div class="form-footer">
                    <button type="submit" class="btn-save">Update Password</button>
                </div>
            </form>
        </section>

        <!-- Notification Settings -->
        <section id="notification-settings" class="settings-pane">
            <div class="pane-header">
                <h2>Notifications</h2>
                <p>Control which notifications you receive.</p>
            </div>
            <div class="notification-list">
                <div class="notification-item">
                    <div class="item-info">
                        <h3>Enable Email Notifications</h3>
                        <p>Receive general account updates via email.</p>
                    </div>
                    <label class="switch">
                        <input type="checkbox" id="pref-email-enabled" <?= $user['notifications']['email_enabled'] ? 'checked' : '' ?>>
                        <span class="slider round"></span>
                    </label>
                </div>
                <div class="notification-item">
                    <div class="item-info">
                        <h3>Send Announcements via Email</h3>
                        <p>Get notified about new announcements directly in your inbox.</p>
                    </div>
                    <label class="switch">
                        <input type="checkbox" id="pref-announcements-email" <?= $user['notifications']['announcements_email'] ? 'checked' : '' ?>>
                        <span class="slider round"></span>
                    </label>
                </div>
            </div>
            <p id="notif-form-message" class="dw-field-error" hidden></p>
            <div class="form-footer">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <button type="button" class="btn-save" id="btn-save-notifs">Save Preferences</button>
            </div>
        </section>
    </div>
</div>

<!-- Password verification code modal -->
<div id="pw-code-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="pw-code-title" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog" role="document">
        <header class="dw-modal__header">
            <div>
                <p>Security check</p>
                <h2 id="pw-code-title">Enter verification code</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body" id="pw-code-body">
            <p>We sent a 6-digit code<?php if ($maskedEmail !== ''): ?> to <?= $escape($maskedEmail) ?><?php endif; ?>. It expires in 15 minutes.</p>
            <div class="dw-field dw-field--span-2">
                <label for="pw-code-1">Verification code</label>
                <div class="pw-code-inputs" id="pw-code-inputs">
                    <?php for ($i = 1; $i <= 6; $i++): ?>
                        <input id="pw-code-<?= $i ?>" class="pw-code-box" type="text" inputmode="numeric" maxlength="1" autocomplete="<?= $i === 1 ? 'one-time-code' : 'off' ?>" <?= $i === 1 ? 'autofocus' : '' ?>>
                    <?php endfor; ?>
                </div>
            </div>
            <p id="pw-code-error" class="dw-field-error" hidden></p>
            <p id="pw-code-resend-wrap">Didn't get it? <button type="button" id="pw-code-resend" class="dw-button dw-button--ghost">Resend code</button> <span id="pw-code-cooldown"></span></p>
        </div>
        <div class="dw-modal__body" id="pw-code-success" hidden>
            <p>Your password has been changed.</p>
        </div>
        <footer class="dw-modal__footer" id="pw-code-footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="button" class="dw-button dw-button--primary" id="pw-code-confirm">Confirm</button>
        </footer>
    </div>
</div>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
