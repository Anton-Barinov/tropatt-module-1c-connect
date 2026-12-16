<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class ConfigRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(int $organizationId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_configs WHERE organization_id = :org LIMIT 1');
        $stmt->execute(['org' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getDraft(int $organizationId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_config_drafts WHERE organization_id = :org AND expires_at > :now LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'now' => gmdate('Y-m-d H:i:s')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function create(array $data): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_configs
            (organization_id, profile_id, instance_id, region, line_id, bot_author_id, login, credential_ref, custom_profile, routing_epoch,
             active, flags, notifications, verified_at, enabled_since, revision, created_at, updated_at)
            VALUES (:org, :profile, :instance, :region, :line, :author, :login, :cred, :custom_profile, :epoch, :active, :flags, :notifications,
                    :verified, :enabled, :revision, :created, :updated)');
        $stmt->execute([
            'org' => (int)$data['organization_id'],
            'profile' => (string)$data['profile_id'],
            'instance' => $data['instance_id'] ?? null,
            'region' => (string)($data['region'] ?? 'ru'),
            'line' => $data['line_id'] ?? null,
            'author' => $data['bot_author_id'] ?? null,
            'login' => $data['login'] ?? null,
            'cred' => $data['credential_ref'] ?? null,
            'custom_profile' => $data['custom_profile'] ?? null,
            'epoch' => max(1, (int)($data['routing_epoch'] ?? 1)),
            'active' => !empty($data['active']) ? 1 : 0,
            'flags' => $data['flags'] ?? null,
            'notifications' => $data['notifications'] ?? null,
            'verified' => $data['verified_at'] ?? null,
            'enabled' => $data['enabled_since'] ?? null,
            'revision' => max(1, (int)($data['revision'] ?? 1)),
            'created' => gmdate('Y-m-d H:i:s'),
            'updated' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function update(int $organizationId, int $expectedRevision, array $set): bool
    {
        $set['updated_at'] = gmdate('Y-m-d H:i:s');
        $fields = [];
        $params = ['org' => $organizationId, 'rev' => $expectedRevision];
        foreach ($set as $column => $value) {
            if (!preg_match('/^[a-z_]+$/', (string)$column)) {
                continue;
            }
            $fields[] = '`' . $column . '` = :' . $column;
            $params[$column] = $value;
        }
        if ($fields === []) {
            return false;
        }
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_configs SET ' . implode(', ', $fields)
            . ' WHERE organization_id = :org AND revision = :rev');
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function replaceDraft(int $organizationId, array $data): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $expires = gmdate('Y-m-d H:i:s', time() + 86400);
        $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_config_drafts
            (organization_id, profile_id, instance_id, region, line_id, bot_author_id, login, credential_ref, custom_profile, routing_epoch,
             flags, notifications, pending_revision, base_revision, verified_at, expires_at, created_at, updated_at)
            VALUES (:org, :profile, :instance, :region, :line, :author, :login, :cred, :custom_profile, :epoch, :flags, :notifications,
                    :pending, :base, :verified, :expires, :created, :updated)
            ON DUPLICATE KEY UPDATE profile_id = VALUES(profile_id), instance_id = VALUES(instance_id), region = VALUES(region),
                line_id = VALUES(line_id), bot_author_id = VALUES(bot_author_id), login = VALUES(login), credential_ref = VALUES(credential_ref),
                custom_profile = VALUES(custom_profile),
                routing_epoch = VALUES(routing_epoch), flags = VALUES(flags), notifications = VALUES(notifications),
                pending_revision = VALUES(pending_revision), base_revision = VALUES(base_revision), verified_at = VALUES(verified_at),
                expires_at = VALUES(expires_at), updated_at = VALUES(updated_at)');
        $stmt->execute([
            'org' => $organizationId,
            'profile' => (string)$data['profile_id'],
            'instance' => $data['instance_id'] ?? null,
            'region' => (string)($data['region'] ?? 'ru'),
            'line' => $data['line_id'] ?? null,
            'author' => $data['bot_author_id'] ?? null,
            'login' => $data['login'] ?? null,
            'cred' => $data['credential_ref'] ?? null,
            'custom_profile' => $data['custom_profile'] ?? null,
            'epoch' => max(1, (int)($data['routing_epoch'] ?? 1)),
            'flags' => $data['flags'] ?? null,
            'notifications' => $data['notifications'] ?? null,
            'pending' => max(1, (int)($data['pending_revision'] ?? 1)),
            'base' => max(0, (int)($data['base_revision'] ?? 0)),
            'verified' => $data['verified_at'] ?? null,
            'expires' => $data['expires_at'] ?? $expires,
            'created' => $now,
            'updated' => $now,
        ]);
    }

    public function deleteDraft(int $organizationId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_config_drafts WHERE organization_id = :org');
        $stmt->execute(['org' => $organizationId]);
    }

    public function reserveLine(int $organizationId, string $instanceId, string $lineId): bool
    {
        try {
            $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_configs
                (organization_id, profile_id, instance_id, region, line_id, routing_epoch, active, revision, created_at, updated_at)
                VALUES (:org, :profile, :instance, :region, :line, 1, 0, 1, :created, :updated)');
            $stmt->execute([
                'org' => $organizationId,
                'profile' => 'reservation',
                'instance' => $instanceId,
                'region' => 'ru',
                'line' => $lineId,
                'created' => gmdate('Y-m-d H:i:s'),
                'updated' => gmdate('Y-m-d H:i:s'),
            ]);
            return true;
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    public function recordRequestKey(int $organizationId, int $actorId, string $route, string $requestId, string $digest, string $digestKid = 'v1'): bool
    {
        try {
            $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_request_keys
                (organization_id, actor_id, route, request_id, request_digest, digest_kid, state, expires_at, created_at, updated_at)
                VALUES (:org, :actor, :route, :request, :digest, :kid, :state, :expires, :created, :updated)');
            $stmt->execute([
                'org' => $organizationId,
                'actor' => $actorId,
                'route' => mb_substr($route, 0, 128, 'UTF-8'),
                'request' => strtolower($requestId),
                'digest' => $digest,
                'kid' => $digestKid,
                'state' => 'pending',
                'expires' => gmdate('Y-m-d H:i:s', time() + 86400),
                'created' => gmdate('Y-m-d H:i:s'),
                'updated' => gmdate('Y-m-d H:i:s'),
            ]);
            return true;
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    public function findRequestKey(int $organizationId, int $actorId, string $route, string $requestId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_request_keys
            WHERE organization_id = :org AND actor_id = :actor AND route = :route AND request_id = :request LIMIT 1');
        $stmt->execute([
            'org' => $organizationId,
            'actor' => $actorId,
            'route' => mb_substr($route, 0, 128, 'UTF-8'),
            'request' => strtolower($requestId),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function completeRequestKey(int $organizationId, int $actorId, string $route, string $requestId, string $state, ?string $resultRef): void
    {
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_request_keys
            SET state = :state, result_ref = :ref, updated_at = :now
            WHERE organization_id = :org AND actor_id = :actor AND route = :route AND request_id = :request');
        $stmt->execute([
            'state' => $state,
            'ref' => $resultRef,
            'now' => gmdate('Y-m-d H:i:s'),
            'org' => $organizationId,
            'actor' => $actorId,
            'route' => mb_substr($route, 0, 128, 'UTF-8'),
            'request' => strtolower($requestId),
        ]);
    }

    public function recordTest(int $organizationId, array $data): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_tests_sent
            (organization_id, public_id, binding_id, routing_epoch, connection_fingerprint, sent_at, created_at)
            VALUES (:org, :public, :binding, :epoch, :fingerprint, :sent, :created)');
        $stmt->execute([
            'org' => $organizationId,
            'public' => (string)$data['public_id'],
            'binding' => (int)$data['binding_id'],
            'epoch' => (int)$data['routing_epoch'],
            'fingerprint' => (string)$data['connection_fingerprint'],
            'sent' => gmdate('Y-m-d H:i:s'),
            'created' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function getTest(int $organizationId, string $publicId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_tests_sent WHERE organization_id = :org AND public_id = :public LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'public' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function confirmTest(int $organizationId, string $publicId, int $actorId): void
    {
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_tests_sent SET confirmed_at = :now, confirmed_by = :actor
            WHERE organization_id = :org AND public_id = :public AND confirmed_at IS NULL');
        $stmt->execute([
            'now' => gmdate('Y-m-d H:i:s'),
            'actor' => $actorId,
            'org' => $organizationId,
            'public' => $publicId,
        ]);
    }

    public function latestTest(int $organizationId, int $bindingId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_tests_sent
            WHERE organization_id = :org AND binding_id = :binding AND confirmed_at IS NOT NULL
            ORDER BY id DESC LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'binding' => $bindingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function diagnose(int $organizationId, string $operation, string $resultCode, int $elapsedMs, ?string $correlationId = null): void
    {
        try {
            $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_diagnostics
                (organization_id, correlation_id, operation, result_code, elapsed_ms, occurred_at)
                VALUES (:org, :corr, :operation, :code, :elapsed, :now)');
            $stmt->execute([
                'org' => $organizationId,
                'corr' => $correlationId,
                'operation' => mb_substr($operation, 0, 64, 'UTF-8'),
                'code' => mb_substr($resultCode, 0, 64, 'UTF-8'),
                'elapsed' => max(0, $elapsedMs),
                'now' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Diagnostics are best-effort.
        }
    }

    public function purgeDiagnostics(int $organizationId, int $days = 14): int
    {
        try {
            $stmt = $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_diagnostics WHERE organization_id = :org AND occurred_at < :cutoff');
            $stmt->execute(['org' => $organizationId, 'cutoff' => gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400)]);
            return $stmt->rowCount();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function lastDiagnostic(int $organizationId, string $operation): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_diagnostics
            WHERE organization_id = :org AND operation = :operation ORDER BY id DESC LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'operation' => $operation]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
