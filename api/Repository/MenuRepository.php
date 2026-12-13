<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class MenuRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(int $organizationId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_menu_configs WHERE organization_id = :org LIMIT 1');
        $stmt->execute(['org' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getByHandle(string $handle): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_menu_configs WHERE handle = :handle LIMIT 1');
        $stmt->execute(['handle' => strtolower($handle)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function ensure(int $organizationId, array $defaults): array
    {
        $existing = $this->get($organizationId);
        if ($existing !== null) {
            return $existing;
        }
        $now = gmdate('Y-m-d H:i:s');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $handle = bin2hex(random_bytes(16));
            try {
                $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_menu_configs
                    (organization_id, handle, subscription_state, wait_minutes, commands, files, revision, created_at, updated_at)
                    VALUES (:org, :handle, :state, :wait, :commands, :files, 1, :created, :updated)');
                $stmt->execute([
                    'org' => $organizationId,
                    'handle' => $handle,
                    'state' => 'disabled',
                    'wait' => (int)($defaults['wait_minutes'] ?? 15),
                    'commands' => json_encode($defaults['commands'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'files' => json_encode($defaults['files'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created' => $now,
                    'updated' => $now,
                ]);
                return (array)$this->get($organizationId);
            } catch (\PDOException $e) {
                if ((string)$e->getCode() !== '23000') {
                    throw $e;
                }
                $existing = $this->get($organizationId);
                if ($existing !== null) {
                    return $existing;
                }
            }
        }
        throw new \RuntimeException('MENU_HANDLE_FAILED');
    }

    public function update(int $organizationId, int $expectedRevision, array $set): bool
    {
        $allowed = ['current_digest', 'previous_digest', 'rotate_until', 'subscription_state', 'verification_binding_id',
            'verification_deadline', 'test_replied_at', 'wait_minutes', 'commands', 'files'];
        $fields = [];
        $params = ['org' => $organizationId, 'rev' => $expectedRevision, 'now' => gmdate('Y-m-d H:i:s')];
        foreach ($set as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                continue;
            }
            $fields[] = '`' . $column . '` = :' . $column;
            $params[$column] = $value;
        }
        if ($fields === []) {
            return false;
        }
        $fields[] = 'revision = revision + 1';
        $fields[] = 'updated_at = :now';
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_menu_configs SET ' . implode(', ', $fields)
            . ' WHERE organization_id = :org AND revision = :rev');
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function rotateDigest(int $organizationId, string $newDigest): bool
    {
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_menu_configs
            SET previous_digest = current_digest, current_digest = :digest, rotate_until = :until,
                revision = revision + 1, updated_at = :now
            WHERE organization_id = :org');
        $stmt->execute([
            'digest' => $newDigest,
            'until' => gmdate('Y-m-d H:i:s', time() + 300),
            'now' => gmdate('Y-m-d H:i:s'),
            'org' => $organizationId,
        ]);
        return $stmt->rowCount() > 0;
    }
}
