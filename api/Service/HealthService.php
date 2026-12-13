<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\DialogRepository;
use Module\Crm\OneCConnect\Repository\InboxRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use Module\Crm\OneCConnect\Config\ProfileRegistry;
use PDO;

/** Read-only health summary: counts and codes, never message bodies. */
final class HealthService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly OutboxRepository $outbox,
        private readonly InboxRepository $inbox,
        private readonly MenuRepository $menus,
        private readonly DialogRepository $dialogs
    ) {
    }

    public function summarize(int $organizationId): array
    {
        $config = $this->configs->get($organizationId);
        $menu = $this->menus->get($organizationId);
        $outbox = $this->outbox->counts($organizationId);
        $inbox = $this->inbox->counts($organizationId);
        $bindingCount = $this->bindings->countActive($organizationId);
        $lastCheck = $this->configs->lastDiagnostic($organizationId, 'check');
        $lastCron = $this->configs->lastDiagnostic($organizationId, 'cron');
        $lastInbound = $this->inbox->lastInboundAt($organizationId);
        $lastReply = $this->configs->lastDiagnostic($organizationId, 'chat_reply');
        $lastSent = $this->outbox->lastSentAt($organizationId);
        $pending = (int)($outbox['pending'] ?? 0) + (int)($outbox['retry_wait'] ?? 0) + (int)($outbox['claimed'] ?? 0);
        $uncertain = (int)($outbox['uncertain'] ?? 0);
        $failed = (int)($outbox['failed'] ?? 0);
        $notifications = $config !== null && (bool)$config['active'];
        $configNotifications = is_array($config)
            ? (new ConfigService($this->pdo, $this->configs, $this->bindings, new \Api\System\Library\Connector\ConnectorCredentialStore($this->pdo)))
                ->mergeNotifications(json_decode((string)($config['notifications'] ?? ''), true) ?: [])
            : ConfigService::notificationDefaults();
        $menuState = $menu !== null ? (string)$menu['subscription_state'] : 'disabled';
        $files = array_merge(
            ConfigService::menuDefaults()['files'],
            json_decode((string)($menu['files'] ?? ''), true) ?: []
        );
        $profile = $config !== null ? ProfileRegistry::fromConfig($config) : null;
        $filesHealth = ['enabled' => false, 'reason' => 'file_download_profile_unverified'];
        if ($profile !== null && !empty($profile['capabilities']['file_download']) && (string)($profile['file_base'] ?? '') !== '') {
            $filesHealth = empty($files['enabled'])
                ? ['enabled' => false, 'reason' => 'file_import_disabled']
                : ['enabled' => true, 'reason' => null];
        }
        $lastTestConfirmed = null;
        try {
            $stmt = $this->pdo->prepare('SELECT MAX(confirmed_at) FROM mod_crm_one_c_connect_tests_sent WHERE organization_id = :org AND confirmed_at IS NOT NULL');
            $stmt->execute(['org' => $organizationId]);
            $value = $stmt->fetchColumn();
            $lastTestConfirmed = is_string($value) && $value !== '' ? $value : null;
        } catch (\Throwable) {
        }
        $categoryCounts = $this->outbox->categoryCounts($organizationId);
        $ready = $config !== null && (string)($config['verified_at'] ?? '') !== '' && $bindingCount > 0;

        $nextAction = 'none';
        $lastError = null;
        $lastCronError = $lastCron !== null && (string)($lastCron['result_code'] ?? '') === 'error';
        if ($config === null) {
            $nextAction = 'check_connection';
            $lastError = 'not_configured';
        } elseif ((string)($config['verified_at'] ?? '') === '') {
            $nextAction = 'check_connection';
        } elseif ($bindingCount === 0) {
            $nextAction = 'verify_binding';
        } elseif ($menuState === 'verifying') {
            $nextAction = (string)($menu['test_replied_at'] ?? '') === '' ? 'confirm_test' : 'confirm_test';
            $lastError = (string)($menu['test_replied_at'] ?? '') === '' ? 'subscription_test_reply_missing' : null;
        } elseif ($menuState === 'registering') {
            $nextAction = 'check_subscription';
            $lastError = 'subscription_registering';
        } elseif ($uncertain > 0) {
            $nextAction = 'reconcile';
            $lastError = 'uncertain_delivery';
        } elseif ($failed > 0) {
            $nextAction = 'reconcile';
            $lastError = 'notify_failed';
        } elseif ($lastCronError) {
            $nextAction = 'check_cron';
            $lastError = 'cron_failed';
        } elseif ($menuState === 'active' && $lastCron === null) {
            $nextAction = 'check_cron';
            $lastError = 'worker_missing';
        } elseif ($notifications && $lastSent === null && $lastTestConfirmed === null) {
            $nextAction = 'confirm_test';
        } elseif ($lastCron !== null && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$lastCron['occurred_at']) < time() - 300 && ($notifications || $menuState === 'active')) {
            $nextAction = 'check_cron';
            $lastError = 'worker_stale';
        } elseif ($notifications && $lastSent === null) {
            $nextAction = 'confirm_test';
        }

        return [
            'module' => 'crm.one-c-connect',
            'configured' => $config !== null && (string)$config['profile_id'] !== 'reservation',
            'verified' => $config !== null && (string)($config['verified_at'] ?? '') !== '',
            'ready' => $ready,
            'notifications' => [
                'enabled' => $notifications,
                'active_bindings' => $bindingCount,
                'pending' => $pending,
                'failed' => $failed,
                'uncertain' => $uncertain,
                'oldest_pending_at' => $this->outbox->oldestPending($organizationId),
                'last_sent_at' => $lastSent,
                'last_test_confirmed_at' => $lastTestConfirmed,
                'categories' => $categoryCounts,
                'events' => [
                    'create' => !empty($configNotifications['events']['create']),
                    'assign' => !empty($configNotifications['events']['assign']),
                    'status' => !empty($configNotifications['events']['status']),
                    'comment' => !empty($configNotifications['events']['comment']),
                    'projects' => !empty($configNotifications['projects']['enabled']),
                ],
            ],
            'menu' => [
                'state' => $menuState,
                'revision' => $menu !== null ? (int)$menu['revision'] : 0,
                'handler_configured' => $menu !== null && (
                    (string)($menu['current_digest'] ?? '') !== '' || (string)($menu['previous_digest'] ?? '') !== ''
                ),
                'last_test_replied_at' => $menu['test_replied_at'] ?? null,
            ],
            'files' => [
                'enabled' => (bool)$filesHealth['enabled'],
                'reason' => $filesHealth['reason'],
                'count' => (int)$files['count'],
                'max_bytes' => $files['max_bytes'],
                'after_seconds' => (int)$files['after_seconds'],
            ],
            'inbox' => $inbox,
            'pending_count' => $pending,
            'uncertain_count' => $uncertain,
            'failed_count' => $failed,
            'last_checked_at' => $lastCheck['occurred_at'] ?? null,
            'last_inbound_at' => $lastInbound,
            'last_chat_reply_at' => $lastReply['occurred_at'] ?? null,
            'last_worker_at' => $lastCron['occurred_at'] ?? null,
            'last_error_code' => $lastError,
            'next_action' => $nextAction,
            'server_time' => gmdate('c'),
        ];
    }
}
