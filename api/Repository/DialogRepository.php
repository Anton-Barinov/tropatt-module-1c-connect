<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class DialogRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Create the dialog row if needed and lock it, together with the
     * (org,line,connect_user) active pointer. Lock order is pointer → dialog
     * so two processes cannot invert it.
     */
    public function lock(int $organizationId, string $instanceId, string $lineId, string $connectUserId, string $treatmentId): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $insert = $driver === 'mysql'
            ? "INSERT INTO mod_crm_one_c_connect_dialog_states
                (organization_id, instance_id, line_id, connect_user_id, treatment_id, generation, state, revision, created_at, updated_at)
                VALUES (:org, :instance, :line, :user, :treatment, 0, 'idle', 1, :created, :updated)
                ON DUPLICATE KEY UPDATE revision = revision"
            : "INSERT OR IGNORE INTO mod_crm_one_c_connect_dialog_states
                (organization_id, instance_id, line_id, connect_user_id, treatment_id, generation, state, revision, created_at, updated_at)
                VALUES (:org, :instance, :line, :user, :treatment, 0, 'idle', 1, :created, :updated)";
        $stmt = $this->pdo->prepare($insert);
        $stmt->execute([
            'org' => $organizationId,
            'instance' => $instanceId,
            'line' => strtolower($lineId),
            'user' => strtolower($connectUserId),
            'treatment' => strtolower($treatmentId),
            'created' => $now,
            'updated' => $now,
        ]);

        // Active pointer is advisory and never replaces the dialog key.
        $pointer = $this->pdo->prepare($driver === 'mysql'
            ? "INSERT INTO mod_crm_one_c_connect_active_dialogs
                (organization_id, instance_id, line_id, connect_user_id, dialog_id, last_message_time, revision, created_at, updated_at)
                VALUES (:org, :instance, :line, :user, 0, :last_time, 1, :created, :updated)
                ON DUPLICATE KEY UPDATE revision = revision"
            : "INSERT OR IGNORE INTO mod_crm_one_c_connect_active_dialogs
                (organization_id, instance_id, line_id, connect_user_id, dialog_id, last_message_time, revision, created_at, updated_at)
                VALUES (:org, :instance, :line, :user, 0, :last_time, 1, :created, :updated)");
        $pointer->execute([
            'org' => $organizationId,
            'instance' => $instanceId,
            'line' => strtolower($lineId),
            'user' => strtolower($connectUserId),
            'last_time' => $now,
            'created' => $now,
            'updated' => $now,
        ]);

        $lock = $driver === 'mysql' ? ' FOR UPDATE' : '';
        $select = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_dialog_states
            WHERE organization_id = :org AND instance_id = :instance AND line_id = :line
              AND connect_user_id = :user AND treatment_id = :treatment' . $lock);
        $select->execute([
            'org' => $organizationId,
            'instance' => $instanceId,
            'line' => strtolower($lineId),
            'user' => strtolower($connectUserId),
            'treatment' => strtolower($treatmentId),
        ]);
        $dialog = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($dialog)) {
            throw new \RuntimeException('DIALOG_LOCK_FAILED');
        }

        $this->pdo->prepare('UPDATE mod_crm_one_c_connect_active_dialogs
            SET dialog_id = :dialog, last_message_time = :last_time, revision = revision + 1, updated_at = :updated_at
            WHERE organization_id = :org AND instance_id = :instance AND line_id = :line AND connect_user_id = :user')
            ->execute([
                'dialog' => (int)$dialog['id'],
                'last_time' => $now,
                'updated_at' => $now,
                'org' => $organizationId,
                'instance' => $instanceId,
                'line' => strtolower($lineId),
                'user' => strtolower($connectUserId),
            ]);

        return $dialog;
    }

    public function update(int $organizationId, int $dialogId, array $set): void
    {
        $allowed = ['generation', 'state', 'step', 'step_revision', 'encrypted_draft', 'expires_at', 'last_message_time',
            'binding_revision', 'menu_revision', 'task_public_id', 'collecting_until'];
        $fields = [];
        $params = ['org' => $organizationId, 'id' => $dialogId, 'now' => gmdate('Y-m-d H:i:s')];
        foreach ($set as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                continue;
            }
            $fields[] = '`' . $column . '` = :' . $column;
            $params[$column] = $value;
        }
        $fields[] = 'revision = revision + 1';
        $fields[] = 'updated_at = :now';
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_dialog_states SET ' . implode(', ', $fields)
            . ' WHERE organization_id = :org AND id = :id');
        $stmt->execute($params);
    }

    public function closeForUser(int $organizationId, string $instanceId, string $lineId, string $connectUserId): int
    {
        $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_dialog_states
            SET state = 'closed', expires_at = NULL, collecting_until = NULL, revision = revision + 1, updated_at = :now
            WHERE organization_id = :org AND instance_id = :instance AND line_id = :line AND connect_user_id = :user
              AND state != 'closed'");
        $stmt->execute([
            'now' => gmdate('Y-m-d H:i:s'),
            'org' => $organizationId,
            'instance' => $instanceId,
            'line' => strtolower($lineId),
            'user' => strtolower($connectUserId),
        ]);
        return $stmt->rowCount();
    }

    public function createCommand(int $organizationId, int $dialogId, int $generation, int $inboxId, string $mode): ?array
    {
        $now = gmdate('Y-m-d H:i:s');
        try {
            $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_commands
                (organization_id, dialog_id, generation, inbox_id, mode, state, accepted_at, execute_before, created_at, updated_at)
                VALUES (:org, :dialog, :generation, :inbox, :mode, :state, :accepted, :before, :created, :updated)');
            $stmt->execute([
                'org' => $organizationId,
                'dialog' => $dialogId,
                'generation' => $generation,
                'inbox' => $inboxId,
                'mode' => $mode,
                'state' => 'pending',
                'accepted' => $now,
                'before' => gmdate('Y-m-d H:i:s', time() + 300),
                'created' => $now,
                'updated' => $now,
            ]);
        } catch (\PDOException $e) {
            if ((string)$e->getCode() !== '23000') {
                throw $e;
            }
            return $this->commandByGeneration($organizationId, $dialogId, $generation);
        }
        return $this->commandByGeneration($organizationId, $dialogId, $generation);
    }

    public function commandByGeneration(int $organizationId, int $dialogId, int $generation): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_commands
            WHERE organization_id = :org AND dialog_id = :dialog AND generation = :generation LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'dialog' => $dialogId, 'generation' => $generation]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function updateCommand(int $organizationId, int $commandId, array $set): void
    {
        $allowed = ['state', 'task_public_id', 'result_code'];
        $fields = [];
        $params = ['org' => $organizationId, 'id' => $commandId, 'now' => gmdate('Y-m-d H:i:s')];
        foreach ($set as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                continue;
            }
            $fields[] = '`' . $column . '` = :' . $column;
            $params[$column] = $value;
        }
        if ($fields === []) {
            return;
        }
        $fields[] = 'updated_at = :now';
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_commands SET ' . implode(', ', $fields)
            . ' WHERE organization_id = :org AND id = :id');
        $stmt->execute($params);
    }

    public function countByState(int $organizationId): array
    {
        $stmt = $this->pdo->prepare('SELECT state, COUNT(*) AS total FROM mod_crm_one_c_connect_commands WHERE organization_id = :org GROUP BY state');
        $stmt->execute(['org' => $organizationId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string)$row['state']] = (int)$row['total'];
        }
        return $out;
    }
}
