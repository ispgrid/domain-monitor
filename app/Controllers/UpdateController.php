<?php

namespace App\Controllers;

use Core\Controller;
use Core\Auth;
use App\Services\UpdateService;
use App\Services\NotificationService;
use App\Models\Setting;
use App\Models\AuditLog;
use App\Services\Logger;
use App\Helpers\DeploymentHelper;

class UpdateController extends Controller
{
    private UpdateService $updateService;
    private Setting $settingModel;
    private Logger $logger;

    public function __construct()
    {
        Auth::requireAdmin();
        $this->updateService = new UpdateService();
        $this->settingModel = new Setting();
        $this->logger = new Logger('updater');

        // Load now: after a rollback to an older version the class file may no longer exist
        class_exists(AuditLog::class);
    }

    /**
     * AJAX: Check for updates
     * POST /api/updates/check
     */
    public function check()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['error' => 'Method not allowed'], 405);
            return;
        }

        $forceCheck = isset($_POST['force']) && $_POST['force'] === '1';
        $result = $this->updateService->checkForUpdate($forceCheck);

        // When manual check finds an update, create in-app notification for admins (once per version/sha)
        if (!empty($result['available']) && empty($result['error'])) {
            $type = $result['type'] ?? 'release';
            $notifiedRelease = $this->settingModel->getValue('last_update_available_notified_release', '');
            $notifiedHotfixSha = $this->settingModel->getValue('last_update_available_notified_hotfix_sha', '');
            $shouldNotify = false;
            if ($type === 'release') {
                $latestVersion = $result['latest_version'] ?? '';
                if ($latestVersion !== '' && $latestVersion !== $notifiedRelease) {
                    $shouldNotify = true;
                    $this->settingModel->setValue('last_update_available_notified_release', $latestVersion);
                }
            } else {
                $remoteSha = $result['remote_sha'] ?? '';
                if ($remoteSha !== '' && $remoteSha !== $notifiedHotfixSha) {
                    $shouldNotify = true;
                    $this->settingModel->setValue('last_update_available_notified_hotfix_sha', $remoteSha);
                }
            }
            if ($shouldNotify) {
                try {
                    $notificationService = new NotificationService();
                    $currentVersion = $result['current_version'] ?? '';
                    $label = ($type === 'release') ? ($result['latest_version'] ?? 'latest') : 'hotfix';
                    $commitsBehind = $result['commits_behind'] ?? null;
                    $notificationService->notifyAdminsUpdateAvailable($currentVersion, $label, $type, $commitsBehind);
                } catch (\Exception $e) {
                    $this->logger->warning('Failed to send update-available notification', ['error' => $e->getMessage()]);
                }
            }
        }

        $this->json($result);
    }

    /**
     * Apply an update (download, extract, replace files)
     * POST /settings/updates/apply
     */
    public function apply()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/settings#updates');
            return;
        }

        // CSRF Protection
        $this->verifyCsrf('/settings#updates');

        if ($this->refuseInDocker()) {
            return;
        }

        $type = $_POST['update_type'] ?? 'release';

        if (!in_array($type, ['release', 'hotfix'])) {
            $_SESSION['error'] = 'Invalid update type';
            $this->redirect('/settings#updates');
            return;
        }

        $this->logger->info('Update requested by admin', [
            'type' => $type,
            'user_id' => Auth::id(),
        ]);

        $result = $this->updateService->performUpdate($type);

        AuditLog::record(
            $result['success'] ? 'update.applied' : 'update.failed',
            $result['success']
                ? "Updated from v{$result['from_version']} to " . ($result['to_version'] ?? 'latest') . " ({$type})"
                : "Update ({$type}) failed: " . implode('; ', $result['errors'])
        );

        if ($result['success']) {
            $fromVersion = $result['from_version'];
            $toVersion = $result['to_version'] ?? 'latest';
            $filesUpdated = $result['files_updated'];

            // Check for pending migrations after file update
            $hasMigrations = $this->updateService->hasPendingMigrations();

            // Only notify admins if there are NO pending migrations.
            // When migrations are pending, the user is redirected to /install/update
            // which sends the upgrade notification after migrations complete (with the correct count).
            if (!$hasMigrations) {
                try {
                    $notificationService = new NotificationService();
                    // For hotfixes $toVersion is a commit SHA (e.g. "4371f17").
                    // notifySystemUpgrade() detects the SHA format and includes it
                    // in the message as "hotfix <sha>".
                    $notificationService->notifyAdminsUpgrade(
                        $fromVersion,
                        $toVersion,
                        0,
                        !empty($result['composer_manual_required'])
                    );
                } catch (\Exception $e) {
                    // Non-critical
                    $this->logger->warning('Failed to send upgrade notification', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $message = "Update applied successfully! {$filesUpdated} file(s) updated.";
            if (!empty($result['db_backup_warning'])) {
                $message .= ' Note: Database backup was skipped (' . $result['db_backup_warning'] . '). Consider backing up your database manually.';
            }
            if ($hasMigrations) {
                $message .= ' Database migrations are pending - please run them now.';
            }
            if (!empty($result['composer_manual_required'])) {
                $message .= ' Dependencies changed but Composer could not run here (exec disabled or Composer failed, see logs/updater_*.log). Run "composer install --no-dev" manually via SSH or Terminal, as the user that owns the files.';
            }
            $_SESSION['success'] = $message;
            if ($hasMigrations) {
                $this->redirect('/install/update');
                return;
            }
            $this->redirect('/settings#updates');

        } else {
            $errors = implode('; ', $result['errors']);
            $_SESSION['error'] = "Update failed: {$errors}";
            $this->redirect('/settings#updates');
        }
    }

    /**
     * Rollback to last backup
     * POST /settings/updates/rollback
     */
    public function rollback()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/settings#updates');
            return;
        }

        // CSRF Protection
        $this->verifyCsrf('/settings#updates');

        if ($this->refuseInDocker()) {
            return;
        }

        $this->logger->info('Rollback requested by admin', [
            'user_id' => Auth::id(),
        ]);

        $result = $this->updateService->rollback();

        AuditLog::record(
            $result['success'] ? 'update.rolled_back' : 'update.rollback_failed',
            $result['success'] ? 'Rolled back to the previous version' : ($result['error'] ?? 'Rollback failed')
        );

        if ($result['success']) {
            if (isset($result['db_restored']) && !$result['db_restored']) {
                // Files are old but the database is not: the shown version and schema are still the new ones
                $_SESSION['warning'] = 'Files have been restored to the previous version, but the database could not be restored automatically (see logs/updater_*.log). Import the matching db_backup_*.sql from the backups/ directory manually.';
            } else {
                $msg = 'Rollback completed successfully. Files have been restored to the previous version.';
                if (isset($result['db_restored'])) {
                    $msg .= ' Database has also been restored from the backup.';
                }
                $_SESSION['success'] = $msg;
            }
            if (!empty($result['composer_manual_required'])) {
                $_SESSION['warning'] = trim(($_SESSION['warning'] ?? '') . ' The PHP libraries of the previous version could not be put back. Run "composer install --no-dev" via SSH or Terminal, as the user that owns the files.');
            }
        } else {
            $_SESSION['error'] = $result['error'] ?? 'Rollback failed';
        }

        $this->redirect('/settings#updates');
    }

    /**
     * Save update preferences (channel + badge) from single form
     * POST /settings/updates/preferences
     */
    public function savePreferences()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/settings#updates');
            return;
        }

        $this->verifyCsrf('/settings#updates');

        $channel = DeploymentHelper::isDocker() ? 'stable' : ($_POST['update_channel'] ?? 'stable');
        if (!in_array($channel, ['stable', 'latest'])) {
            $_SESSION['error'] = 'Invalid update channel';
            $this->redirect('/settings#updates');
            return;
        }

        $badgeEnabled = isset($_POST['update_badge_enabled']) && $_POST['update_badge_enabled'] === '1' ? '1' : '0';

        $this->settingModel->setValue('update_channel', $channel);
        $this->settingModel->setValue('update_badge_enabled', $badgeEnabled);

        if ($channel === 'latest') {
            $currentSha = $this->settingModel->getValue('installed_commit_sha', null);
            if (!$currentSha) {
                $_SESSION['info'] = 'Update preferences saved. Note: Commit tracking will begin after the first update is applied.';
            } else {
                $_SESSION['success'] = 'Update preferences saved.';
            }
        } else {
            $_SESSION['success'] = 'Update preferences saved.';
        }

        $this->settingModel->setValue('last_update_check', null);
        $this->redirect('/settings#updates');
    }

    /**
     * Update the update channel preference
     * POST /settings/updates/channel
     */
    public function updateChannel()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/settings#updates');
            return;
        }

        // CSRF Protection
        $this->verifyCsrf('/settings#updates');

        $channel = DeploymentHelper::isDocker() ? 'stable' : ($_POST['update_channel'] ?? 'stable');

        if (!in_array($channel, ['stable', 'latest'])) {
            $_SESSION['error'] = 'Invalid update channel';
            $this->redirect('/settings#updates');
            return;
        }

        $this->settingModel->setValue('update_channel', $channel);

        // If switching to "latest" and no commit SHA is tracked, try to fetch it
        if ($channel === 'latest') {
            $currentSha = $this->settingModel->getValue('installed_commit_sha', null);
            if (!$currentSha) {
                $_SESSION['info'] = 'Update channel set to Latest. Note: Commit tracking will begin after the first update is applied. Until then, only release updates will be detected.';
            } else {
                $_SESSION['success'] = 'Update channel set to Latest. You will now receive both releases and hotfix updates.';
            }
        } else {
            $_SESSION['success'] = 'Update channel set to Stable. You will only receive tagged release updates.';
        }

        // Clear cached check results so next check uses new channel
        $this->settingModel->setValue('last_update_check', null);

        $this->redirect('/settings#updates');
    }

    /**
     * Update the "show update badge in menu" preference
     * POST /settings/updates/badge
     */
    public function updateBadgePreference()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/settings#updates');
            return;
        }

        $this->verifyCsrf('/settings#updates');

        $enabled = isset($_POST['update_badge_enabled']) && $_POST['update_badge_enabled'] === '1' ? '1' : '0';
        $this->settingModel->setValue('update_badge_enabled', $enabled);

        $_SESSION['success'] = $enabled === '1'
            ? 'Update badge will be shown in the top menu when an update is available.'
            : 'Update badge in the top menu is now disabled.';
        $this->redirect('/settings#updates');
    }

    /**
     * The Docker image is updated by pulling a new image, not by replacing files
     */
    private function refuseInDocker(): bool
    {
        if (!DeploymentHelper::isDocker()) {
            return false;
        }
        $_SESSION['error'] = 'This install runs the Docker image, which is updated by pulling the new image: '
            . implode(' && ', DeploymentHelper::dockerUpdateCommands()) . '. Your data in the /data volume is kept.';
        $this->redirect('/settings#updates');
        return true;
    }
}
