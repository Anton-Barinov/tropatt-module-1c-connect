<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Module\Crm\OneCConnect\Config\ProfileRegistry;
use PDO;

/**
 * Shared MySQL quota guard for the documented 1C-Connect limits.
 *
 * Buckets are stored per account fingerprint + instance + second + scope.
 * A sliding window is the sum of the buckets inside it, so neighbouring
 * installations on the same account cannot exceed the provider quota. Chat
 * keeps a 25% reserve of every window; background work is capped at 75%.
 *
 * The guard is serialised with a MySQL named lock because a moving window
 * cannot be protected by row locks alone. On SQLite (unit tests) it is a
 * no-op: production is MySQL/InnoDB.
 */
final class ApiRateLimiter
{
    private const CHAT_RESERVE_PERCENT = 25;

    /** @param null|callable():int $clock @param null|array{per_second:int,per_minute:int,per_hour:int} $limitsOverride */
    public function __construct(
        private readonly PDO $pdo,
        private $clock = null,
        private readonly ?array $limitsOverride = null
    ) {
    }

    public static function fingerprint(array $config): string
    {
        return hash('sha256', implode('|', [
            (string)($config['profile_id'] ?? ''),
            (string)($config['instance_id'] ?? ''),
            strtolower((string)($config['line_id'] ?? '')),
            strtolower((string)($config['login'] ?? '')),
        ]));
    }

    /**
     * @param 'chat'|'background' $scope
     * @throws ConnectApiException when the window has no room for this scope
     */
    public function acquire(array $config, string $scope = 'background'): void
    {
        $scope = $scope === 'chat' ? 'chat' : 'background';
        $limits = $this->limits($config);
        if (!$this->allowed($config, $scope, $limits)) {
            throw new ConnectApiException('rate_limited', 429);
        }
    }

    /** @param array{per_second:int,per_minute:int,per_hour:int} $limits */
    private function allowed(array $config, string $scope, array $limits): bool
    {
        if ((string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return true;
        }
        $now = $this->now();
        $fingerprint = self::fingerprint($config);
        $instanceId = (string)($config['instance_id'] ?? $config['profile_id'] ?? '');
        $organizationId = (int)($config['organization_id'] ?? 0);
        $lockName = 'onec_rate_' . substr(hash('sha256', $fingerprint . '|' . $instanceId), 0, 40);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 2)');
        $lock->execute(['name' => $lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new ConnectApiException('rate_limited', 429);
        }

        $allowed = false;
        $ownsTransaction = !$this->pdo->inTransaction();
        try {
            if ($ownsTransaction && !$this->pdo->beginTransaction()) {
                return false;
            }
            $windows = [
                'second' => [$now, 1, (int)$limits['per_second']],
                'minute' => [$now, 60, (int)$limits['per_minute']],
                'hour' => [$now, 3600, (int)$limits['per_hour']],
            ];
            $usage = [];
            foreach ($windows as $key => [$end, $length, $limit]) {
                $usage[$key] = $this->sum($fingerprint, $instanceId, $end - $length + 1, $end);
            }
            $allowed = true;
            foreach ($windows as $key => [, , $limit]) {
                $ceiling = $scope === 'chat'
                    ? $limit
                    : max(0, (int)floor($limit * (100 - self::CHAT_RESERVE_PERCENT) / 100));
                if ($usage[$key] + 1 > $ceiling) {
                    $allowed = false;
                    break;
                }
            }
            if ($allowed && random_int(1, 200) === 1) {
                // Bounded cleanup: only the hourly window is ever read.
                $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_rate_buckets
                    WHERE account_fingerprint = :fingerprint AND bucket_second < :cutoff')
                    ->execute(['fingerprint' => $fingerprint, 'cutoff' => $now - 7200]);
            }
            if ($allowed) {
                $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_rate_buckets
                    (organization_id, account_fingerprint, instance_id, bucket_second, scope, used, updated_at)
                    VALUES (:org, :fingerprint, :instance, :second, :scope, 1, :now)
                    ON DUPLICATE KEY UPDATE used = used + 1, updated_at = VALUES(updated_at)')
                    ->execute([
                        'org' => $organizationId,
                        'fingerprint' => $fingerprint,
                        'instance' => mb_substr($instanceId, 0, 64, 'UTF-8'),
                        'second' => $now,
                        'scope' => $scope,
                        'now' => gmdate('Y-m-d H:i:s'),
                    ]);
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // A missing migration must not take the connector offline; the
            // provider quota still applies, but local enforcement degrades.
            $allowed = $e instanceof \PDOException
                && ((string)$e->getCode() === '42S02' || str_contains($e->getMessage(), 'rate_buckets'));
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $lockName]);
        }
        return $allowed;
    }

    private function sum(string $fingerprint, string $instanceId, int $from, int $to): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(used), 0) FROM mod_crm_one_c_connect_rate_buckets
            WHERE account_fingerprint = :fingerprint AND instance_id = :instance
              AND bucket_second >= :from AND bucket_second <= :to');
        $stmt->execute(['fingerprint' => $fingerprint, 'instance' => mb_substr($instanceId, 0, 64, 'UTF-8'), 'from' => $from, 'to' => $to]);
        return (int)$stmt->fetchColumn();
    }

    /** @return array{per_second:int,per_minute:int,per_hour:int} */
    private function limits(array $config): array
    {
        if ($this->limitsOverride !== null) {
            return [
                'per_second' => max(0, (int)$this->limitsOverride['per_second']),
                'per_minute' => max(0, (int)$this->limitsOverride['per_minute']),
                'per_hour' => max(0, (int)$this->limitsOverride['per_hour']),
            ];
        }
        $profile = ProfileRegistry::fromConfig($config);
        $quota = is_array($profile['quota'] ?? null) ? $profile['quota'] : [];
        return [
            'per_second' => max(1, (int)($quota['per_second'] ?? 20)),
            'per_minute' => max(1, (int)($quota['per_minute'] ?? 600)),
            'per_hour' => max(1, (int)($quota['per_hour'] ?? 9000)),
        ];
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int)($this->clock)();
        }
        return time();
    }
}
