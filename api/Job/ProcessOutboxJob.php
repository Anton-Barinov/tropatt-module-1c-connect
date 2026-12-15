<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Job;

use Api\System\Library\Container;
use Api\System\Library\Module\ModuleExecutionContext;
use Api\System\Library\Module\WorkspaceModuleJobInterface;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use Module\Crm\OneCConnect\Repository\PreferencesRepository;
use Module\Crm\OneCConnect\Service\ActorFactory;
use Module\Crm\OneCConnect\Service\ConfigService;
use Module\Crm\OneCConnect\Service\DeliveryService;
use Api\System\Library\Connector\ConnectorCredentialStore;

/** One bounded delivery pass for the workspace carried by the job context. */
final class ProcessOutboxJob implements WorkspaceModuleJobInterface
{
    public function handle(array $payload, ModuleExecutionContext $context): void
    {
        if ($context->organizationId <= 0) {
            throw new \RuntimeException('Workspace context required');
        }
        $container = $GLOBALS['onec_connect_container'] ?? ($GLOBALS['container'] ?? null);
        if (!$container instanceof Container) {
            throw new \RuntimeException('Module container is unavailable');
        }
        $pdo = $container->get('db.pdo');
        $configs = new ConfigRepository($pdo);
        $bindings = new BindingRepository($pdo);
        $credentials = new ConnectorCredentialStore($pdo);
        $service = new DeliveryService(
            $pdo,
            $container,
            $configs,
            $bindings,
            new OutboxRepository($pdo),
            new PreferencesRepository($pdo),
            new ActorFactory($pdo, $container->get('service.authz')),
            $credentials
        );
        $service->run($context->organizationId, max(1, min(50, (int)($payload['limit'] ?? 20))));
    }
}
