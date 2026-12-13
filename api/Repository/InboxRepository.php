<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class InboxRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Insert an inbound event with a deduplication key of
     * (org, instance, line, message_id). Returns created|duplicate|conflict.
     *
     * @return array{status:string,row:?array}
     */
    public function register(int $organizationId, array $data): array
    {
        $now = gmdate('Y-m-d H:i:s');
        try {
            $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_inbox
                (organization_id, instance_id, line_id, message_id, treatment_id, connect_user_id, author_id,
                 binding_id, binding_revision, message_type, message_time, received_at, digest, digest_kid,
                 encrypted_input, state, response_deadline, correlation_id, created_at, updated_at)
                VALUES (:org, :instance, :line, :message, :treatment, :user, :author, :binding, :binding_rev,
                        :type, :message_time, :received, :digest, :kid, :input, :state, :deadline, :corr, :created, :updated)');
            $stmt->execute([
                'org' => $organizationId,
                'instance' => (string)$data['instance_id'],
                'line' => strtolower((string)$data['line_id']),
                'message' => strtolower((string)$data['message_id']),
                'treatment' => isset($data['treatment_id']) ? strtolower((string)$data['treatment_id']) : null,
                'user' => isset($data['connect_user_id']) ? strtolower((string)$data['connect_user_id']) : null,
                'author' => isset($data['author_id']) ? strtolower((string)$data['author_id']) : null,
                'binding' => isset($data['binding_id']) ? (int)$data['binding_id'] : null,
                'binding_rev' => isset($data['binding_revision']) ? (int)$data['binding_revision'] : null,
                'type' => (int)$data['message_type'],
                'message_time' => $data['message_time'] ?? null,
                'received' => $now,
                'digest' => (string)$data['digest'],
                'kid' => (string)($data['digest_kid'] ?? 'v1'),
                'input' => $data['encrypted_input'] ?? null,
                'state' => (string)($data['state'] ?? 'received'),
                'deadline' => $data['response_deadline'] ?? null,
                'corr' => $data['correlation_id'] ?? null,
                'created' => $now,
                'updated' => $now,
            ]);
            return ['status' => 'created', 'row' => $this->find($organizationId, (string)$data['instance_id'], (string)$data['line_id'], (string)$data['message_id'])];
        } catch (\PDOException $e) {
            if ((string)$e->getCode() !== '23000') {
                throw $e;
            }
        }
        $existing = $this->find($organizationId, (string)$data['instance_id'], (string)$data['line_id'], (string)$data['message_id']);
        if ($existing === null) {
            throw new \RuntimeException('INBOX_REGISTRATION_FAILED');
        }
        if (hash_equals((string)$existing['digest'], (string)$data['digest'])) {
            return ['status' => 'duplicate', 'row' => $existing];
        }
        // Same provider id, different payload: isolate the conflict without
        // rewriting the original and without producing any effect.
        return ['status' => 'conflict', 'row' => $existing];
    }

    public function find(int $organizationId, string $instanceId, string $lineId, string $messageId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_inbox
            WHERE organization_id = :org AND instance_id = :instance AND line_id = :line AND message_id = :message LIMIT 1');
        $stmt->execute([
            'org' => $organizationId,
            'instance' => $instanceId,
            'line' => strtolower($lineId),
            'message' => strtolower($messageId),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function setState(int $organizationId, int $id, string $state, ?string $resultCode = null, ?string $input = null): void
    {
        $terminal = in_array($state, ['applied', 'rejected', 'expired', 'conflict', 'failed'], true) ? 1 : 0;
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_inbox
            SET state = :state, result_code = COALESCE(:code, result_code),
                encrypted_input = IF(:terminal = 1, NULL, COALESCE(:input, encrypted_input)),
                updated_at = :now
            WHERE organization_id = :org AND id = :id');
        $stmt->execute([
            'state' => $state,
            'code' => $resultCode,
            'terminal' => $terminal,
            'input' => $input,
            'now' => gmdate('Y-m-d H:i:s'),
            'org' => $organizationId,
            'id' => $id,
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    public function due(int $organizationId, int $limit): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM mod_crm_one_c_connect_inbox
            WHERE organization_id = :org AND state IN ('received','processing') AND (response_deadline IS NULL OR response_deadline > :now)
            ORDER BY id ASC LIMIT {$limit}");
        $stmt->execute(['org' => $organizationId, 'now' => gmdate('Y-m-d H:i:s')]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function lastInboundAt(int $organizationId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT MAX(received_at) FROM mod_crm_one_c_connect_inbox WHERE organization_id = :org');
        $stmt->execute(['org' => $organizationId]);
        $value = $stmt->fetchColumn();
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function counts(int $organizationId): array
    {
        $stmt = $this->pdo->prepare('SELECT state, COUNT(*) AS total FROM mod_crm_one_c_connect_inbox WHERE organization_id = :org GROUP BY state');
        $stmt->execute(['org' => $organizationId]);
        $out = ['received' => 0, 'processing' => 0, 'failed' => 0, 'applied' => 0, 'rejected' => 0, 'expired' => 0, 'conflict' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string)$row['state']] = (int)$row['total'];
        }
        return $out;
    }

    public function purgeOld(int $organizationId, int $days = 30): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_inbox
            WHERE organization_id = :org AND created_at < :cutoff AND state IN (:applied,:rejected,:expired,:conflict,:failed)');
        $stmt->execute([
            'org' => $organizationId,
            'cutoff' => gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400),
            'applied' => 'applied',
            'rejected' => 'rejected',
            'expired' => 'expired',
            'conflict' => 'conflict',
            'failed' => 'failed',
        ]);
        return $stmt->rowCount();
    }
}
