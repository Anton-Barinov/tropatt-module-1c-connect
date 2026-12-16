<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class OutboxRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function enqueue(int $organizationId, array $item): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        try {
            $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_outbox
                (organization_id, delivery_key, kind, event_ref, entity_type, entity_public_id, comment_public_id, user_id,
                 binding_id, binding_revision, routing_epoch, assignment_version, role, payload, state, available_at,
                 attempts, correlation_id, created_at, updated_at)
                VALUES (:org, :key, :kind, :event, :entity_type, :entity, :comment, :user, :binding, :binding_rev, :epoch,
                        :assignment, :role, :payload, :state, :available, 0, :corr, :created, :updated)');
            $stmt->execute([
                'org' => $organizationId,
                'key' => (string)$item['delivery_key'],
                'kind' => (string)$item['kind'],
                'event' => $item['event_ref'] ?? null,
                'entity_type' => $item['entity_type'] ?? null,
                'entity' => $item['entity_public_id'] ?? null,
                'comment' => $item['comment_public_id'] ?? null,
                'user' => isset($item['user_id']) ? (int)$item['user_id'] : null,
                'binding' => isset($item['binding_id']) ? (int)$item['binding_id'] : null,
                'binding_rev' => isset($item['binding_revision']) ? (int)$item['binding_revision'] : null,
                'epoch' => isset($item['routing_epoch']) ? (int)$item['routing_epoch'] : null,
                'assignment' => isset($item['assignment_version']) ? (int)$item['assignment_version'] : null,
                'role' => $item['role'] ?? null,
                'payload' => (string)$item['payload'],
                'state' => (string)($item['state'] ?? 'pending'),
                'available' => (string)($item['available_at'] ?? $now),
                'corr' => $item['correlation_id'] ?? null,
                'created' => $now,
                'updated' => $now,
            ]);
            return true;
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Claims a bounded batch with conditional row updates instead of a
     * multi-row SELECT ... FOR UPDATE transaction. Several workers may inspect
     * the same candidates, but each row can be claimed by exactly one worker
     * and no gap locks / cross-row transaction can deadlock under load.
     *
     * @return array<int,array<string,mixed>>
     */
    public function claimBatch(int $organizationId, int $limit, int $leaseSeconds = 45): array
    {
        $limit = max(1, min(200, $limit));
        $now = gmdate('Y-m-d H:i:s');
        $leaseUntil = gmdate('Y-m-d H:i:s', time() + max(5, $leaseSeconds));
        $stmt = $this->pdo->prepare("SELECT * FROM mod_crm_one_c_connect_outbox
            WHERE organization_id = :org AND state IN ('pending','retry_wait') AND available_at <= :now
            ORDER BY available_at ASC, id ASC LIMIT {$limit}");
        $stmt->execute(['org' => $organizationId, 'now' => $now]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $upd = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
            SET state = 'claimed', claim_token = :token, claim_until = :until, updated_at = :now_updated
            WHERE id = :id AND organization_id = :org AND state IN ('pending','retry_wait') AND available_at <= :now_available");
        $claimed = [];
        foreach ($rows as $row) {
            $token = bin2hex(random_bytes(16));
            $upd->execute([
                'token' => $token,
                'until' => $leaseUntil,
                'now_updated' => $now,
                'now_available' => $now,
                'id' => (int)$row['id'],
                'org' => $organizationId,
            ]);
            if ($upd->rowCount() === 1) {
                $row['state'] = 'claimed';
                $row['claim_token'] = $token;
                $row['claim_until'] = $leaseUntil;
                $claimed[] = $row;
            }
        }
        return $claimed;
    }

    public function markSending(int $id, string $token): bool
    {
        $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
            SET state = 'sending', updated_at = :now
            WHERE id = :id AND claim_token = :token AND state = 'claimed' AND claim_until >= :now_check");
        $now = gmdate('Y-m-d H:i:s');
        $stmt->execute(['now' => $now, 'now_check' => $now, 'id' => $id, 'token' => $token]);
        return $stmt->rowCount() === 1;
    }

    public function markSent(int $id, string $token): void
    {
        $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
            SET state = 'sent', sent_at = :sent_at, reason = NULL, claim_token = NULL, claim_until = NULL, updated_at = :updated_at
            WHERE id = :id AND claim_token = :token");
        $stmt->execute(['sent_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'), 'id' => $id, 'token' => $token]);
    }

    public function markRetry(int $id, string $token, int $delaySeconds, string $reason): void
    {
        $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
            SET state = 'retry_wait', available_at = :available, attempts = attempts + 1, reason = :reason,
                claim_token = NULL, claim_until = NULL, updated_at = :now
            WHERE id = :id AND claim_token = :token");
        $stmt->execute([
            'available' => gmdate('Y-m-d H:i:s', time() + max(1, $delaySeconds)),
            'reason' => mb_substr($reason, 0, 64, 'UTF-8'),
            'now' => gmdate('Y-m-d H:i:s'),
            'id' => $id,
            'token' => $token,
        ]);
    }

    public function markTerminal(int $id, string $token, string $state, string $reason): void
    {
        $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
            SET state = :state, reason = :reason, claim_token = NULL, claim_until = NULL, updated_at = :now
            WHERE id = :id AND claim_token = :token");
        $stmt->execute([
            'state' => $state,
            'reason' => mb_substr($reason, 0, 64, 'UTF-8'),
            'now' => gmdate('Y-m-d H:i:s'),
            'id' => $id,
            'token' => $token,
        ]);
    }

    /** Recover abandoned leases: claimed never sent is retried; sending is uncertain. */
    public function reclaimExpired(int $organizationId, int $limit = 20): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare("SELECT id, state FROM mod_crm_one_c_connect_outbox
            WHERE organization_id = :org AND state IN ('claimed','sending') AND claim_until < :now LIMIT {$limit}");
        $stmt->execute(['org' => $organizationId, 'now' => $now]);
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $next = $row['state'] === 'sending' ? 'uncertain' : 'retry_wait';
            $upd = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
                SET state = :state, claim_token = NULL, claim_until = NULL, reason = :reason, updated_at = :now
                WHERE id = :id AND claim_token IS NOT NULL");
            $upd->execute(['state' => $next, 'reason' => 'lease_expired', 'now' => $now, 'id' => (int)$row['id']]);
            $count += $upd->rowCount();
        }
        return $count;
    }

    /** @return array<string,mixed> */
    public function counts(int $organizationId): array
    {
        $stmt = $this->pdo->prepare('SELECT state, COUNT(*) AS total FROM mod_crm_one_c_connect_outbox WHERE organization_id = :org GROUP BY state');
        $stmt->execute(['org' => $organizationId]);
        $out = ['pending' => 0, 'retry_wait' => 0, 'claimed' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'suppressed' => 0, 'uncertain' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string)$row['state']] = (int)$row['total'];
        }
        return $out;
    }

    public function oldestPending(int $organizationId): ?string
    {
        $stmt = $this->pdo->prepare("SELECT MIN(available_at) FROM mod_crm_one_c_connect_outbox WHERE organization_id = :org AND state IN ('pending','retry_wait')");
        $stmt->execute(['org' => $organizationId]);
        $value = $stmt->fetchColumn();
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function lastSentAt(int $organizationId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT MAX(sent_at) FROM mod_crm_one_c_connect_outbox WHERE organization_id = :org AND state = :state');
        $stmt->execute(['org' => $organizationId, 'state' => 'sent']);
        $value = $stmt->fetchColumn();
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function cancelPendingForUser(int $organizationId, int $userId, ?string $category = null): int
    {
        $sql = "UPDATE mod_crm_one_c_connect_outbox SET state = 'suppressed', reason = 'preference_disabled', updated_at = :now
            WHERE organization_id = :org AND user_id = :user AND state IN ('pending','retry_wait')";
        $params = ['now' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId, 'user' => $userId];
        if ($category !== null) {
            $sql .= ' AND payload LIKE :needle';
            $params['needle'] = '%"category":"' . $category . '"%';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /** @return array{tasks:int,comments:int,projects:int} */
    public function categoryCounts(int $organizationId): array
    {
        $out = ['tasks' => 0, 'comments' => 0, 'projects' => 0];
        try {
            $stmt = $this->pdo->prepare("SELECT payload FROM mod_crm_one_c_connect_outbox
                WHERE organization_id = :org AND state <> 'suppressed'");
            $stmt->execute(['org' => $organizationId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [] as $payloadRaw) {
                $payload = json_decode((string)$payloadRaw, true);
                $category = is_array($payload) ? (string)($payload['category'] ?? 'tasks') : 'tasks';
                if (array_key_exists($category, $out)) {
                    $out[$category]++;
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function pendingForInspection(int $organizationId, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare("SELECT id, kind, state, attempts, reason, available_at, created_at
            FROM mod_crm_one_c_connect_outbox WHERE organization_id = :org AND state NOT IN ('sent')
            ORDER BY id ASC LIMIT {$limit}");
        $stmt->execute(['org' => $organizationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
