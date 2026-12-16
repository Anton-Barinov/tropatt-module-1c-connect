<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class BindingRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * One row per active internal employee of the workspace, with their binding
     * (or null). Never selects password or token columns from users.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,limit:int}
     */
    public function employees(int $organizationId, string $q, string $state, int $page, int $limit): array
    {
        $page = max(1, $page);
        $limit = max(1, min(50, $limit));
        $where = ['om.organization_id = :org_filter', 'u.deleted_at IS NULL', 'u.is_active = 1', 'u.is_external = 0'];
        $params = ['org_filter' => $organizationId, 'org_join' => $organizationId];
        if ($q !== '') {
            $where[] = '(u.full_name LIKE :q_name OR u.login LIKE :q_login)';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($q, 0, 100, 'UTF-8')) . '%';
            $params['q_name'] = $like;
            $params['q_login'] = $like;
        }
        if ($state === 'unbound') {
            $where[] = 'b.id IS NULL';
        } elseif ($state === 'active') {
            $where[] = 'b.active = 1';
        } elseif ($state === 'paused') {
            $where[] = 'b.id IS NOT NULL AND b.active = 0';
        }
        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM users u
            JOIN organization_memberships om ON om.user_id = u.id
            LEFT JOIN mod_crm_one_c_connect_user_bindings b ON b.user_id = u.id AND b.organization_id = :org_join
            WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare("SELECT u.id, u.public_id, u.login, u.full_name, u.email,
                b.public_id AS binding_public_id, b.connect_user_id, b.connect_label, b.active AS binding_active,
                b.verified_at, b.active_since, b.revision AS binding_revision, b.user_public_id AS binding_user_public_id
            FROM users u
            JOIN organization_memberships om ON om.user_id = u.id
            LEFT JOIN mod_crm_one_c_connect_user_bindings b ON b.user_id = u.id AND b.organization_id = :org_join
            WHERE {$whereSql}
            ORDER BY u.full_name ASC, u.public_id ASC
            LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $binding = null;
            if (!empty($row['binding_public_id'])) {
                $binding = [
                    'public_id' => (string)$row['binding_public_id'],
                    'connect_user_id' => (string)$row['connect_user_id'],
                    'connect_label' => $row['connect_label'] !== null ? (string)$row['connect_label'] : null,
                    'active' => (bool)$row['binding_active'],
                    'verified_at' => $row['verified_at'],
                    'active_since' => $row['active_since'] ?? null,
                    'revision' => (int)$row['binding_revision'],
                ];
            }
            $items[] = [
                'user_public_id' => (string)$row['public_id'],
                'display_name' => (string)$row['full_name'],
                'login' => (string)$row['login'],
                'binding' => $binding,
            ];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    public function get(int $organizationId, string $publicId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_user_bindings WHERE organization_id = :org AND public_id = :public LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'public' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getById(int $organizationId, int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_user_bindings WHERE organization_id = :org AND id = :id LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getByUser(int $organizationId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_user_bindings WHERE organization_id = :org AND user_id = :user LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'user' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getActiveByConnectUser(int $organizationId, string $connectUserId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_user_bindings
            WHERE organization_id = :org AND connect_user_id = :connect AND active = 1 LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'connect' => strtolower($connectUserId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getByConnectUser(int $organizationId, string $connectUserId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_user_bindings
            WHERE organization_id = :org AND connect_user_id = :connect LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'connect' => strtolower($connectUserId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function create(int $organizationId, array $data): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_user_bindings
            (organization_id, public_id, user_id, user_public_id, connect_user_id, connect_label, active, verified_at,
             revision, active_since, created_at, updated_at)
            VALUES (:org, :public, :user, :user_public, :connect, :label, 0, :verified, 1, NULL, :created, :updated)');
        $stmt->execute([
            'org' => $organizationId,
            'public' => (string)$data['public_id'],
            'user' => (int)$data['user_id'],
            'user_public' => (string)$data['user_public_id'],
            'connect' => strtolower((string)$data['connect_user_id']),
            'label' => $data['connect_label'] ?? null,
            'verified' => $data['verified_at'] ?? null,
            'created' => $now,
            'updated' => $now,
        ]);
    }

    public function update(int $organizationId, string $publicId, int $expectedRevision, array $set): bool
    {
        $fields = [];
        $params = ['org' => $organizationId, 'public' => $publicId, 'rev' => $expectedRevision, 'now' => gmdate('Y-m-d H:i:s')];
        foreach ($set as $column => $value) {
            if (!in_array($column, ['connect_user_id', 'connect_label', 'active', 'verified_at', 'active_since', 'revision'], true)) {
                continue;
            }
            $fields[] = '`' . $column . '` = :' . $column;
            $params[$column] = $value;
        }
        if ($fields === []) {
            return false;
        }
        $fields[] = 'updated_at = :now';
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_user_bindings SET ' . implode(', ', $fields)
            . ' WHERE organization_id = :org AND public_id = :public AND revision = :rev');
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function delete(int $organizationId, string $publicId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_user_bindings WHERE organization_id = :org AND public_id = :public');
        $stmt->execute(['org' => $organizationId, 'public' => $publicId]);
        return $stmt->rowCount() > 0;
    }

    /** @return array<int,array<string,mixed>> */
    public function activeBindings(int $organizationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_user_bindings WHERE organization_id = :org AND active = 1');
        $stmt->execute(['org' => $organizationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function countActive(int $organizationId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM mod_crm_one_c_connect_user_bindings WHERE organization_id = :org AND active = 1');
        $stmt->execute(['org' => $organizationId]);
        return (int)$stmt->fetchColumn();
    }

    public function pauseAll(int $organizationId): void
    {
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_user_bindings SET active = 0, revision = revision + 1, updated_at = :now
            WHERE organization_id = :org AND active = 1');
        $stmt->execute(['now' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId]);
    }
}
