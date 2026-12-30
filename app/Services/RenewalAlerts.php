<?php

namespace App\Services;

use App\Helpers\DomainHelper;
use App\Models\Domain;
use App\Models\NotificationChannel;
use App\Models\NotificationGroup;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Models\User;

/**
 * "Domain renewed" alerts (external and in-app) when a domain's expiration date moved later.
 * Used by the WHOIS check (check_domains.php) and the registrar sync.
 */
class RenewalAlerts
{
    /**
     * $domain is the row as saved before the new date. $log receives progress lines (the cron log).
     *
     * @return array{renewed: bool, sent: int, in_app: int}
     */
    public static function check(array $domain, ?string $newExpiration, ?callable $log = null): array
    {
        $result = ['renewed' => false, 'sent' => 0, 'in_app' => 0];
        $log ??= function (string $line): void {
        };

        $settingModel = new Setting();
        $oldExpiration = $domain['expiration_date'] ?? null;
        if (!in_array('renewed', $settingModel->getNotificationStatusTriggers()) || empty($oldExpiration) || empty($newExpiration)) {
            return $result;
        }

        // A hand-entered date replaced by the registry's first real date is not a renewal
        if (DomainHelper::isManualExpiration($domain)) {
            return $result;
        }

        // At least a day later, so a registry changing only the time does not count
        if (strtotime($newExpiration) - strtotime($oldExpiration) < 86400) {
            return $result;
        }

        $domainName = $domain['domain_name'];
        $log("  🔄 Renewed: expiration $oldExpiration → $newExpiration");
        $result['renewed'] = true;

        $groupModel = new NotificationGroup();
        if (!$groupModel->allowsDomainAlert($domain, 'status')) {
            $log("  → Status alerts are off for this domain");
            return $result;
        }

        $domainData = (new Domain())->find((int)$domain['id']);
        $notificationService = new NotificationService();

        if (!empty($domain['notification_group_id'])) {
            $channels = (new NotificationChannel())->getActiveByGroupId((int)$domain['notification_group_id']);
            $logModel = new NotificationLog();

            foreach ($channels ? $notificationService->sendDomainRenewedAlert($domainData, $channels, $oldExpiration) : [] as $sent) {
                $success = $sent['success'];
                $log($success ? "    ✓ Sent to {$sent['channel']}" : "    ✗ Failed to send to {$sent['channel']}");
                if ($success) {
                    $result['sent']++;
                }

                $logModel->log(
                    $domain['id'],
                    'domain_renewed',
                    $sent['channel'],
                    "Domain $domainName renewed until $newExpiration",
                    $success,
                    $success ? null : "Failed to send notification"
                );
            }
        }

        $usersToNotify = [];
        if ($settingModel->getValue('user_isolation_mode', 'shared') === 'isolated') {
            $userId = $domainData['user_id'] ?? null;
            if (!$userId && !empty($domain['notification_group_id'])) {
                $group = $groupModel->find((int)$domain['notification_group_id']);
                $userId = $group['user_id'] ?? null;
            }
            if ($userId) {
                $usersToNotify[] = $userId;
            }
        } else {
            foreach ((new User())->where('is_active', 1) as $user) {
                $usersToNotify[] = $user['id'];
            }
        }

        foreach ($usersToNotify as $userId) {
            try {
                $notificationService->notifyDomainRenewed((int)$userId, $domainName, (int)$domain['id'], $newExpiration);
                $result['in_app']++;
            } catch (\Exception $e) {
                $log("  ⚠ Failed to create renewal notification for user $userId: " . $e->getMessage());
            }
        }

        return $result;
    }
}
