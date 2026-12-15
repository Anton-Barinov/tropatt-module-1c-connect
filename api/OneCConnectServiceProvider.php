<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect;

use Api\System\Library\Container;
use Api\System\Library\Hook\HookManager;
use Api\System\Library\Module\AbstractModuleServiceProvider;
use Api\System\Library\Module\ModuleEvents;
use Api\System\Library\Module\ModuleExecutionContext;
use Api\System\Library\Module\ModuleJobDispatcher;
use Api\System\Library\Module\ModuleLifecycleInterface;
use Api\System\Library\Connector\ConnectorCredentialStore;
use Api\System\Library\Module\ScheduledTask;
use Module\Crm\OneCConnect\Cron\ModuleCron;
use Module\Crm\OneCConnect\Job\ProcessOutboxJob;
use Module\Crm\OneCConnect\Service\ModuleLogService;
use Module\Crm\OneCConnect\Service\NotificationChannelProvider;
use Module\Crm\OneCConnect\Service\SubscriptionService;
use Module\Crm\OneCConnect\Service\ConfigService;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;

final class OneCConnectServiceProvider extends AbstractModuleServiceProvider implements ModuleLifecycleInterface
{
    private ?Container $container = null;

    public function register(Container $container): void
    {
        $this->container = $container;
        // A process-local factory for workers. It carries no actor and no
        // workspace; every job creates its own context from the stored job.
        $GLOBALS['onec_connect_container'] = $container;
    }

    public function boot(Container $container): void
    {
        $this->container = $container;
        $GLOBALS['onec_connect_container'] = $container;
        try {
            if ($container->has('module.notification_channels')) {
                $container->get('module.notification_channels')->register(
                    new NotificationChannelProvider($container->get('db.pdo'))
                );
            }
        } catch (\Throwable $e) {
            error_log('[OneCConnect] channel provider registration failed: ' . get_class($e));
            ModuleLogService::shared()->error('service_provider.failed', 'Не удалось зарегистрировать канал уведомлений', [
                'exception' => get_class($e),
            ]);
        }
        try {
            /** @var HookManager $hooks */
            $hooks = $container->get('hook.manager');
        } catch (\Throwable) {
            return;
        }
        foreach ([
            ModuleEvents::TASK_CREATED,
            ModuleEvents::TASK_UPDATED,
            ModuleEvents::TASK_ASSIGNEE_CHANGED,
            ModuleEvents::TASK_STATUS_CHANGED,
            ModuleEvents::COMMENT_ADDED,
            ModuleEvents::PROJECT_CREATED,
            ModuleEvents::PROJECT_UPDATED,
            ModuleEvents::PROJECT_DELETED,
        ] as $event) {
            $hooks->register($event, function (array &$payload) use ($container, $event): void {
                try {
                    $this->scheduleTransfer($container, $event, $payload);
                } catch (\Throwable $e) {
                    // A hook must never break the CRM request.
                    error_log('[OneCConnect] hook ' . $event . ' failed: ' . get_class($e));
                    ModuleLogService::shared()->error('hook.failed', 'Ошибка обработки события CRM', [
                        'event' => $event,
                        'exception' => get_class($e),
                    ], (int)($payload['organization_id'] ?? 0) ?: null);
                }
            }, 200);
        }
    }

    /** @param array<string,mixed> $payload */
    private function scheduleTransfer(Container $container, string $event, array $payload): void
    {
        $pdo = $container->get('db.pdo');
        $organizationId = (int)($payload['organization_id'] ?? 0);
        $publicId = (string)($payload['task_public_id'] ?? $payload['project_public_id'] ?? '');
        if ($organizationId <= 0 && $publicId !== '') {
            $table = str_starts_with($event, 'project.') ? 'projects' : 'tasks';
            $stmt = $pdo->prepare("SELECT organization_id FROM {$table} WHERE public_id = :public LIMIT 1");
            $stmt->execute(['public' => $publicId]);
            $organizationId = (int)($stmt->fetchColumn() ?: 0);
        }
        if ($organizationId <= 0) {
            return;
        }
        $stmt = $pdo->prepare('SELECT public_id FROM organizations WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $organizationId]);
        $organizationPublicId = (string)($stmt->fetchColumn() ?: '');
        if ($organizationPublicId === '') {
            return;
        }
        $configStmt = $pdo->prepare('SELECT active, profile_id FROM mod_crm_one_c_connect_configs WHERE organization_id = :org LIMIT 1');
        $configStmt->execute(['org' => $organizationId]);
        $config = $configStmt->fetch(\PDO::FETCH_ASSOC);
        if (!$config || (string)$config['profile_id'] === 'reservation' || !(bool)$config['active']) {
            return;
        }
        $context = ModuleExecutionContext::forWorkspace(
            'crm.one-c-connect',
            $organizationId,
            $organizationPublicId,
            null,
            'module',
            substr(hash('sha256', $event . ':' . $publicId . ':' . (string)microtime(true)), 0, 32)
        );
        $dispatcher = new ModuleJobDispatcher($pdo);
        $dispatcher->dispatch(
            'crm.one-c-connect',
            ProcessOutboxJob::class,
            ['limit' => 50],
            0,
            $context,
            'event:' . $event . ':' . $publicId . ':' . bin2hex(random_bytes(8))
        );
    }


    public function onInstall(Container $container): void
    {
    }

    public function onActivate(Container $container): void
    {
    }

    public function onDeactivate(Container $container): void
    {
    }

    public function onUpdate(Container $container, string $fromVersion, string $toVersion): void
    {
    }

    /**
     * Uninstall keeps module tables and bindings for diagnostics/recovery but
     * stops delivery, removes the own 1C-Connect subscription and deletes the
     * stored secrets. A later install therefore starts disabled.
     */
    public function onUninstall(Container $container): void
    {
        try {
            $pdo = $container->get('db.pdo');
            if (!$pdo instanceof \PDO) {
                return;
            }
            $configs = new ConfigRepository($pdo);
            $bindings = new BindingRepository($pdo);
            $menus = new MenuRepository($pdo);
            $credentials = new ConnectorCredentialStore($pdo);
            $rows = $pdo->query("SELECT organization_id FROM mod_crm_one_c_connect_configs WHERE profile_id <> 'reservation'")->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($rows as $orgValue) {
                $organizationId = (int)$orgValue;
                if ($organizationId <= 0) {
                    continue;
                }
                try {
                    (new SubscriptionService($pdo, $configs, $bindings, $menus, $credentials))->disable($organizationId);
                } catch (\Throwable) {
                }
                foreach ([
                    ConfigService::PASSWORD_KEY,
                    ConfigService::DRAFT_PASSWORD_KEY,
                    'draft_key',
                    'inbox_digest_key',
                    'request_digest_key',
                ] as $secretKey) {
                    try {
                        $credentials->deleteSecret(ConfigService::MODULE, $organizationId, $secretKey);
                    } catch (\Throwable) {
                    }
                }
            }
            $now = gmdate('Y-m-d H:i:s');
            $pdo->prepare("UPDATE mod_crm_one_c_connect_configs
                SET active = 0, verified_at = NULL, enabled_since = NULL,
                    routing_epoch = routing_epoch + 1, revision = revision + 1, updated_at = :now
                WHERE profile_id <> 'reservation'")->execute(['now' => $now]);
            $pdo->prepare("UPDATE mod_crm_one_c_connect_menu_configs
                SET subscription_state = 'disabled', current_digest = NULL, previous_digest = NULL,
                    rotate_until = NULL, verification_binding_id = NULL, verification_deadline = NULL,
                    test_replied_at = NULL, revision = revision + 1, updated_at = :now")->execute(['now' => $now]);
            $pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
                SET state = 'suppressed', reason = 'module_uninstalled', updated_at = :now
                WHERE state IN ('pending', 'retry_wait', 'claimed')")->execute(['now' => $now]);
        } catch (\Throwable $e) {
            error_log('[OneCConnect] lifecycle uninstall cleanup failed: ' . get_class($e));
        }
    }

    /** @return array<int,array{route:string,label:string,icon:string,permission:string|null,parent:string|null}> */
    public function getMenuItems(): array
    {
        return [
            [
                'route' => 'module-1c-connect',
                'label' => '1С-Коннект',
                'icon' => '<i class="fa-solid fa-comments"></i>',
                'permission' => 'settings.manage',
                'parent' => null,
            ],
        ];
    }

    /** @return array<int,ScheduledTask> */
    public function getScheduledTasks(): array
    {
        return [
            new ScheduledTask(
                name: 'worker',
                description: '1С-Коннект: перенос фактов, отправка уведомлений и очистка',
                schedule: '* * * * *',
                handler: [ModuleCron::class, 'run'],
                enabled: true,
                timeout: 120,
                overlapAllowed: false,
                notifyOnError: true,
            ),
        ];
    }
}
