<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Cron;

use Api\System\Library\Container;
use Api\System\Library\Connector\ConnectorCredentialStore;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\InboxRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use Module\Crm\OneCConnect\Repository\PreferencesRepository;
use Module\Crm\OneCConnect\Service\ActorFactory;
use Module\Crm\OneCConnect\Service\DeliveryService;
use Module\Crm\OneCConnect\Service\ModuleLogService;

/**
 * One-minute port. Works without a browser: it only uses the database and the
 * module's own bounded service. There is no daemon and no Redis requirement.
 */
final class ModuleCron
{
    public static function run(): string
    {
        $container = $GLOBALS['onec_connect_container'] ?? ($GLOBALS['container'] ?? null);
        if (!$container instanceof Container) {
            return json_encode(['processed' => 0, 'error' => 'container_unavailable'], JSON_UNESCAPED_UNICODE) ?: '{}';
        }
        $pdo = $container->get('db.pdo');
        $configs = new ConfigRepository($pdo);
        $bindings = new BindingRepository($pdo);
        $menus = new MenuRepository($pdo);
        $outbox = new OutboxRepository($pdo);
        $credentials = new ConnectorCredentialStore($pdo);
        $orgs = [];
        try {
            $rows = $pdo->query('SELECT organization_id FROM mod_crm_one_c_connect_configs WHERE active = 1 OR profile_id <> \'reservation\'')->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($rows as $orgId) {
                $orgId = (int)$orgId;
                if ($orgId > 0) {
                    $orgs[$orgId] = true;
                }
            }
            $menuRows = $pdo->query("SELECT organization_id FROM mod_crm_one_c_connect_menu_configs WHERE subscription_state IN ('active','verifying')")->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($menuRows as $orgId) {
                $orgId = (int)$orgId;
                if ($orgId > 0) {
                    $orgs[$orgId] = true;
                }
            }
        } catch (\Throwable) {
            return json_encode(['processed' => 0, 'error' => 'schema_unavailable'], JSON_UNESCAPED_UNICODE) ?: '{}';
        }

        $processed = 0;
        $sent = 0;
        $errors = 0;
        foreach (array_keys($orgs) as $orgId) {
            try {
                $config = $configs->get($orgId);
                if ($config === null) {
                    continue;
                }
                if ((string)$config['profile_id'] !== 'reservation') {
                    $service = new DeliveryService(
                        $pdo,
                        $container,
                        $configs,
                        $bindings,
                        $outbox,
                        new PreferencesRepository($pdo),
                        new ActorFactory($pdo, $container->get('service.authz')),
                        $credentials
                    );
                    $result = $service->run($orgId, 20);
                    $processed += (int)($result['delivery']['processed'] ?? 0);
                    $sent += (int)($result['delivery']['sent'] ?? 0);
                }
                $configs->diagnose($orgId, 'cron', 'ok', 0);
                self::expireVerification($orgId, $menus, $configs);
                (new InboxRepository($pdo))->purgeOld($orgId, 30);
                self::cleanupImports($pdo, $orgId);
                $configs->purgeDiagnostics($orgId, 14);
            } catch (\Throwable $e) {
                $errors++;
                $configs->diagnose($orgId, 'cron', 'error', 0);
                ModuleLogService::shared()->error('cron.failed', 'Ошибка фонового цикла модуля', [
                    'exception' => get_class($e),
                ], $orgId);
            }
            if ($processed >= 100) {
                break;
            }
        }
        self::cleanupTempFiles();
        ModuleLogService::shared()->prune();
        return json_encode(['processed' => $processed, 'sent' => $sent, 'errors' => $errors], JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    private static function cleanupImports(\PDO $pdo, int $orgId): void
    {
        try {
            $now = gmdate('Y-m-d H:i:s');
            $pdo->prepare("UPDATE mod_crm_one_c_connect_imports
                SET state = 'reserved', claim_token = NULL, claim_until = NULL, reason = 'lease_expired', updated_at = :now
                WHERE organization_id = :org AND state = 'downloading' AND claim_until IS NOT NULL AND claim_until < :now
                  AND attempts < 3")
                ->execute(['now' => $now, 'org' => $orgId]);
            $pdo->prepare("UPDATE mod_crm_one_c_connect_imports
                SET state = 'failed', reason = 'lease_expired', claim_token = NULL, claim_until = NULL,
                    encrypted_descriptor = NULL, updated_at = :now
                WHERE organization_id = :org AND state = 'downloading' AND claim_until IS NOT NULL AND claim_until < :now
                  AND attempts >= 3")
                ->execute(['now' => $now, 'org' => $orgId]);
            $pdo->prepare("UPDATE mod_crm_one_c_connect_imports
                SET state = 'cancelled', reason = 'expired_reservation', encrypted_descriptor = NULL,
                    claim_token = NULL, claim_until = NULL, updated_at = :now
                WHERE organization_id = :org AND state = 'reserved' AND task_public_id IS NULL
                  AND created_at < :cutoff")
                ->execute([
                    'now' => $now,
                    'org' => $orgId,
                    'cutoff' => gmdate('Y-m-d H:i:s', time() - 86400),
                ]);
        } catch (\Throwable) {
        }
    }

    private static function cleanupTempFiles(): void
    {
        try {
            $container = $GLOBALS['onec_connect_container'] ?? ($GLOBALS['container'] ?? null);
            if (!$container instanceof Container || !$container->has('config')) {
                return;
            }
            $config = $container->get('config');
            $tmp = is_object($config) && method_exists($config, 'get')
                ? trim((string)$config->get('default.storage.temp', ''))
                : '';
            if ($tmp === '' || !is_dir($tmp)) {
                return;
            }
            $cutoff = time() - 3600;
            foreach (glob(rtrim($tmp, '/') . '/onec_*.part*') ?: [] as $file) {
                if (is_file($file) && (int)@filemtime($file) < $cutoff) {
                    @unlink($file);
                }
            }
        } catch (\Throwable) {
        }
    }

    private static function expireVerification(int $orgId, MenuRepository $menus, ConfigRepository $configs): void
    {
        $menu = $menus->get($orgId);
        if ($menu === null || (string)$menu['subscription_state'] !== 'verifying') {
            return;
        }
        if ((string)($menu['verification_deadline'] ?? '') === '' || \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$menu['verification_deadline']) >= time()) {
            return;
        }
        $pdo = $menus === null ? null : ($GLOBALS['onec_connect_container'] ?? ($GLOBALS['container'] ?? null))?->get('db.pdo');
        if ($pdo instanceof \PDO) {
            $service = new \Module\Crm\OneCConnect\Service\SubscriptionService(
                $pdo,
                $configs,
                new BindingRepository($pdo),
                $menus,
                new ConnectorCredentialStore($pdo)
            );
            $service->disable($orgId);
        } else {
            $menus->update($orgId, (int)$menu['revision'], [
                'subscription_state' => 'disabled',
                'current_digest' => null,
                'previous_digest' => null,
                'verification_binding_id' => null,
                'verification_deadline' => null,
                'test_replied_at' => null,
            ]);
        }
        $configs->diagnose($orgId, 'subscription', 'verification_expired', 0);
        ModuleLogService::shared()->warning('subscription.expired', 'Срок проверки подписки истёк, подписка снята', [], $orgId);
    }
}
