<?php

namespace App\Controllers;

use App\Models\AuditLog;
use App\Models\NotificationGroup;
use App\Models\RegistrarAccount;
use App\Models\RegistrarDomain;
use App\Models\Setting;
use App\Services\CommandRunner;
use App\Services\ProviderDnsSync;
use App\Services\RegistrarSync;
use App\Services\Registrars\DnsProviderInterface;
use App\Services\Registrars\ProviderRegistry;
use App\Services\Registrars\RegistrarProviderInterface;
use Core\Auth;
use Core\Controller;

/**
 * Integrations: each user's registrar and DNS provider accounts. Read only at the provider.
 * Domains found in a registrar account are only added when the user imports them from the review list.
 */
class IntegrationController extends Controller
{
    private RegistrarAccount $accountModel;

    public function __construct()
    {
        $this->accountModel = new RegistrarAccount();
    }

    public function index()
    {
        $counts = [];
        $review = [];
        try {
            $accounts = $this->accountModel->getByUser(Auth::id());
            try {
                $registrarDomains = new RegistrarDomain();
                $counts = $registrarDomains->countsForUser(Auth::id());
                foreach ($accounts as $account) {
                    $review[(int)$account['id']] = [
                        'waiting' => $registrarDomains->getUnlinked((int)$account['id']),
                        'dismissed' => $registrarDomains->getUnlinked((int)$account['id'], true),
                    ];
                }
            } catch (\PDOException $e) {
                // registrar_domains missing until the update's migration has run
            }
        } catch (\PDOException $e) {
            // Tables missing until the update's migration has run
            $accounts = null;
        }

        $providers = [];
        foreach (ProviderRegistry::all() as $key => $class) {
            $providers[$key] = [
                'label' => $class::label(),
                'fields' => $class::credentialFields(),
                'dns' => ProviderRegistry::supports($key, DnsProviderInterface::class),
                'registrar' => ProviderRegistry::supports($key, RegistrarProviderInterface::class),
            ];
        }

        // Settings that aren't secret (Cloudflare account id) are shown in the edit form; secrets never are
        foreach ($accounts ?? [] as $i => $account) {
            $full = $this->accountModel->findForUser((int)$account['id'], Auth::id());
            try {
                $saved = $full ? $this->accountModel->credentials($full) : [];
            } catch (\Throwable $e) {
                $saved = []; // saved with another APP_ENCRYPTION_KEY: the page must still open
            }
            $visible = [];
            foreach ($providers[$account['provider']]['fields'] ?? [] as $name => $field) {
                if ($field['type'] === 'text') {
                    $visible[$name] = (string)($saved[$name] ?? '');
                }
            }
            $accounts[$i]['visible_credentials'] = $visible;
            $accounts[$i]['reads_domains'] = !empty($providers[$account['provider']]['registrar'])
                && ($account['provider'] !== 'cloudflare' || trim((string)($saved['account_id'] ?? '')) !== '');
        }

        $this->view('integrations/index', [
            'accounts' => $accounts,
            'providers' => $providers,
            'counts' => $counts,
            'review' => $review,
            'groups' => $this->userGroups(),
            'graceMinutes' => ProviderDnsSync::DRIFT_GRACE_MINUTES,
            'title' => 'Integrations',
        ]);
    }

    public function add()
    {
        $this->verifyCsrf('/integrations');

        $provider = (string)($_POST['provider'] ?? '');
        $label = trim((string)($_POST['label'] ?? ''));
        if (!ProviderRegistry::has($provider)) {
            $this->fail('Choose a provider');
        }
        if ($label === '' || mb_strlen($label) > 100) {
            $this->fail('Give the account a name of up to 100 characters');
        }

        $creds = $this->credentialsFromPost($provider, []);
        if (is_string($creds)) {
            $this->fail($creds);
        }

        $test = ProviderRegistry::make($provider)->testConnection($creds);
        if ($test !== true) {
            $this->fail('Could not connect: ' . $test);
        }

        try {
            $id = $this->accountModel->createAccount(Auth::id(), $provider, $label, $creds);
        } catch (\PDOException $e) {
            $this->fail('Integrations are not available yet. An admin needs to finish the update under Settings → Updates.');
        }

        AuditLog::record('integration.added', 'Connected ' . ProviderRegistry::label($provider) . ' account "' . $label . '"', [
            'entity_type' => 'integration',
            'entity_id' => $id,
        ]);

        // Reading a big account can take a minute, so that waits for Sync now or the next scheduled check
        $_SESSION['success'] = 'Account connected. Click Sync now to read it, or it is read with the next scheduled check. Domains found there are never added on their own: you choose which ones to add.';
        $this->redirect('/integrations');
    }

    public function update($params = [])
    {
        $this->verifyCsrf('/integrations');
        $account = $this->ownAccount($params);

        $label = trim((string)($_POST['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 100) {
            $this->fail('Give the account a name of up to 100 characters');
        }

        // Blank secret fields keep the saved ones
        $saved = $this->accountModel->credentials($account);
        $creds = $this->credentialsFromPost($account['provider'], $saved);
        if (is_string($creds)) {
            $this->fail($creds);
        }
        $credsChanged = array_filter($creds, 'strlen') != array_filter($saved, 'strlen');
        if ($credsChanged) {
            $test = ProviderRegistry::make($account['provider'])->testConnection($creds);
            if ($test !== true) {
                $this->fail('Could not connect with the new settings: ' . $test);
            }
            $this->accountModel->updateCredentials((int)$account['id'], $creds);
        }

        $this->accountModel->update((int)$account['id'], [
            'label' => $label,
            'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        ]);

        if (empty($_POST['is_active'])) {
            try {
                (new RegistrarSync())->releaseStaleDates((int)$account['id']);
            } catch (\PDOException $e) {
                // Registrar columns missing until the update's migration has run
            }
        }

        AuditLog::record('integration.updated', 'Updated integration "' . $label . '"' . ($credsChanged ? ' (new credentials)' : ''), [
            'entity_type' => 'integration',
            'entity_id' => (int)$account['id'],
        ]);
        $_SESSION['success'] = 'Integration saved';
        $this->redirect('/integrations');
    }

    public function sync($params = [])
    {
        $this->verifyCsrf('/integrations');
        $account = $this->ownAccount($params);

        if (in_array((int)$account['id'], $this->accountModel->syncingIds(Auth::id()), true)) {
            $_SESSION['info'] = 'This account is already syncing.';
            $this->redirect('/integrations');
        }

        // Big accounts take a minute or more, so the sync runs in its own process when the server allows it
        if (CommandRunner::canRun()) {
            $this->accountModel->markSyncing((int)$account['id']);
            $started = CommandRunner::spawnPhp(
                realpath(__DIR__ . '/../../cron/sync_dns_provider.php'),
                ['--account=' . (int)$account['id']],
                'Sync provider account: ' . $account['label'],
                'integrations'
            );
            if ($started) {
                $_SESSION['info'] = 'Sync started in the background. This page updates when it finishes.';
                $this->redirect('/integrations');
            }
            $this->accountModel->update((int)$account['id'], ['last_status' => $account['last_status']]);
        }

        @set_time_limit(300);
        $registrar = (new RegistrarSync())->syncAccount($account);
        $dns = (new ProviderDnsSync())->syncAccount($account);
        $error = $registrar['error'] ?? $dns['error'];
        $_SESSION[$error ? 'error' : 'success'] = self::describe($account, $registrar, $dns);
        $this->redirect('/integrations');
    }

    /**
     * Accounts still syncing in the background, polled by the Integrations page
     */
    public function status()
    {
        try {
            $this->json(['syncing' => $this->accountModel->syncingIds(Auth::id())]);
        } catch (\PDOException $e) {
            $this->json(['syncing' => []]);
        }
    }

    public function delete($params = [])
    {
        $this->verifyCsrf('/integrations');
        $account = $this->ownAccount($params);

        try {
            (new RegistrarSync())->forgetAccount((int)$account['id']);
        } catch (\PDOException $e) {
            // Registrar columns missing until the update's migration has run
        }
        $this->accountModel->delete((int)$account['id']);
        AuditLog::record('integration.deleted', 'Removed integration "' . $account['label'] . '"', [
            'entity_type' => 'integration',
            'entity_id' => (int)$account['id'],
        ]);
        $_SESSION['success'] = 'Integration removed. Its saved zones and domain details were deleted too; your domains stay and use WHOIS dates again.';
        $this->redirect('/integrations');
    }

    /**
     * Add the domains ticked on the review list
     */
    public function import($params = [])
    {
        $this->verifyCsrf('/integrations');
        $account = $this->ownAccount($params);

        $rows = (new RegistrarDomain())->findUnlinked((int)$account['id'], (array)($_POST['ids'] ?? []));
        if (!$rows) {
            $this->fail('Tick the domains to add first');
        }

        $groupId = !empty($_POST['notification_group_id']) ? (int)$_POST['notification_group_id'] : null;
        if ($groupId !== null && !in_array($groupId, array_map(fn($g) => (int)$g['id'], $this->userGroups()), true)) {
            $this->fail('Choose one of your notification groups');
        }

        $done = (new RegistrarSync())->import($account, $rows, Auth::id(), $groupId);
        $added = count($done['added']);
        $linked = count($done['linked']);

        if ($added + $linked > 0) {
            AuditLog::record('domain.imported', "Added {$added} domain(s) from integration \"{$account['label']}\"" . ($linked ? ", linked {$linked} already monitored" : ''), [
                'entity_type' => 'integration',
                'entity_id' => (int)$account['id'],
            ]);
        }

        $parts = [];
        if ($added) {
            $parts[] = "Added {$added} domain(s). WHOIS, DNS and SSL details follow with the next scheduled checks.";
        }
        if ($linked) {
            $parts[] = "{$linked} were already monitored and are now linked.";
        }
        foreach ($done['failed'] as $name => $reason) {
            $parts[] = "{$name}: {$reason}.";
        }
        $_SESSION[$added + $linked > 0 ? 'success' : 'error'] = implode(' ', $parts);
        $this->redirect('/integrations');
    }

    public function dismiss($params = [])
    {
        $this->setDismissed($params, true);
    }

    public function restore($params = [])
    {
        $this->setDismissed($params, false);
    }

    private function setDismissed(array $params, bool $dismissed): never
    {
        $this->verifyCsrf('/integrations');
        $account = $this->ownAccount($params);

        $count = (new RegistrarDomain())->setDismissed((int)$account['id'], (array)($_POST['ids'] ?? []), $dismissed);
        if ($count === 0) {
            $this->fail('Tick the domains first');
        }
        $_SESSION['success'] = $dismissed
            ? "Dismissed {$count} domain(s). They stay hidden on later syncs; use Show dismissed to bring them back."
            : "{$count} domain(s) back on the list to review.";
        $this->redirect('/integrations');
    }

    /**
     * Flash message for a finished sync (also used by the background sync's log line)
     */
    public static function describe(array $account, array $registrar, array $dns): string
    {
        $parts = [];
        if ($registrar['error'] ?? null) {
            $parts[] = 'Domains: ' . $registrar['error'];
        } elseif (!empty($registrar['supported'])) {
            $text = "Found {$registrar['found']} domain(s), {$registrar['linked']} already monitored";
            if ($registrar['updated'] > 0) {
                $text .= " ({$registrar['updated']} updated from the registrar)";
            }
            $text .= '.';
            if ($registrar['waiting'] > 0) {
                $text .= " {$registrar['waiting']} not monitored yet, review them below.";
            }
            $parts[] = $text;
        }

        if ($dns['error'] ?? null) {
            $parts[] = 'Zones: ' . $dns['error'];
        } elseif (ProviderRegistry::supports($account['provider'], DnsProviderInterface::class)) {
            $text = "Found {$dns['zones']} zone(s), {$dns['linked']} matched to your domains.";
            if ($dns['mismatched'] > 0) {
                $text .= " {$dns['mismatched']} differ from public DNS (see each domain's DNS tab).";
            }
            if ($dns['unused'] > 0) {
                $text .= " {$dns['unused']} not in use (the domain's nameservers are elsewhere), so not compared.";
            }
            $parts[] = $text;
        }

        return implode(' ', $parts) ?: 'Sync finished.';
    }

    /**
     * Notification groups the user may put domains in
     */
    private function userGroups(): array
    {
        $groupModel = new NotificationGroup();
        $isolated = (new Setting())->getValue('user_isolation_mode', 'shared') === 'isolated';
        return $isolated ? $groupModel->getAllWithChannelCount(Auth::id()) : $groupModel->getAllWithChannelCount();
    }

    /**
     * @return array|string credentials, or the error to show
     */
    private function credentialsFromPost(string $provider, array $saved): array|string
    {
        $class = ProviderRegistry::all()[$provider];
        $creds = [];
        foreach ($class::credentialFields() as $name => $field) {
            $value = trim((string)($_POST['credentials'][$name] ?? ''));
            // A blank secret keeps the saved one; a blank text field (shown with its value) clears it
            if ($value === '' && $field['type'] !== 'text') {
                $value = (string)($saved[$name] ?? '');
            }
            if ($value === '' && !empty($field['required'])) {
                return "Enter the {$field['label']}";
            }
            if (strlen($value) > 500) {
                return "The {$field['label']} is too long";
            }
            $creds[$name] = $value;
        }
        return $creds;
    }

    private function ownAccount(array $params): array
    {
        $account = $this->accountModel->findForUser((int)($params['id'] ?? 0), Auth::id());
        if (!$account) {
            $this->fail('Integration not found');
        }
        return $account;
    }

    private function fail(string $message): never
    {
        $_SESSION['error'] = $message;
        $this->redirect('/integrations');
    }
}
