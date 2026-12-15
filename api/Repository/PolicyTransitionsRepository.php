<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;
use Throwable;

/**
 * Append-only notification policy and personal preference transitions.
 *
 * A fact or outbox row is evaluated against the policy values at its
 * occurrence time and against any disabling transition that happened later,
 * so enabling or re-enabling a rule can never add retroactive deliveries.
 */
final class PolicyTransitionsRepository
{
    private const TABLE = 'mod_crm_one_c_connect_policy_transitions';
    private const PROJECT_EVENTS = ['create', 'title', 'description', 'priority', 'client', 'prefix', 'dates', 'manager', 'team', 'members', 'status', 'complete', 'archive'];
    private const PROJECT_GROUPS = ['create', 'update', 'complete', 'archive'];
    private const PROJECT_ROLES = ['manager', 'creator', 'team_manager', 'members'];
    private const TASK_FIELDS = ['title', 'description', 'priority', 'dates', 'project', 'client'];

    /** @var array<string,bool> */
    private static array $available = [];

    /** @var array<int,int> organization id => change epoch */
    private static array $epoch = [];

    /** @var array<string,array<int,array<string,string>>> */
    private array $historyCache = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string,mixed> $notifications
     * @return array<string,string>
     */
    public static function keysFromNotifications(array $notifications): array
    {
        $events = (array)($notifications['events'] ?? []);
        $fields = array_map('strval', (array)($events['fields'] ?? []));
        $skip = (array)($notifications['skip_self'] ?? []);
        $keys = [];
        foreach (['create', 'assign', 'status', 'comment'] as $key) {
            $keys['tasks.' . $key] = !empty($events[$key]) ? '1' : '0';
        }
        foreach (self::TASK_FIELDS as $field) {
            $keys['tasks.field.' . $field] = in_array($field, $fields, true) ? '1' : '0';
        }
        foreach (['create', 'assign', 'change'] as $key) {
            $keys['tasks.skip_self.' . $key] = !empty($skip[$key]) ? '1' : '0';
        }
        $keys['tasks.reassignment'] = (string)($notifications['reassignment'] ?? 'current');
        $format = (array)($notifications['format'] ?? []);
        $keys['format.compat'] = \Module\Crm\OneCConnect\Service\ConfigService::formatHash($format);
        $projects = (array)($notifications['projects'] ?? []);
        $keys['projects.enabled'] = !empty($projects['enabled']) ? '1' : '0';
        $keys['projects.skip_self'] = !empty($projects['skip_self']) ? '1' : '0';
        $keys['projects.members_added_only'] = !empty($projects['members_added_only']) ? '1' : '0';
        $projectEvents = array_map('strval', (array)($projects['events'] ?? []));
        foreach (self::PROJECT_EVENTS as $event) {
            $keys['projects.event.' . $event] = in_array($event, $projectEvents, true) ? '1' : '0';
        }
        $recipients = (array)($projects['recipients'] ?? []);
        foreach (self::PROJECT_GROUPS as $group) {
            $roles = array_map('strval', (array)($recipients[$group] ?? []));
            foreach (self::PROJECT_ROLES as $role) {
                $keys['projects.recipient.' . $group . '.' . $role] = in_array($role, $roles, true) ? '1' : '0';
            }
        }
        return $keys;
    }

    /**
     * Rebuilds the notifications structure from a key/value map. Unknown
     * keys keep the fallback value so newer settings fields are preserved.
     *
     * @param array<string,string> $keys
     * @param array<string,mixed> $fallback
     * @return array<string,mixed>
     */
    public static function notificationsFromKeys(array $keys, array $fallback): array
    {
        $out = $fallback;
        $out['events'] = (array)($fallback['events'] ?? []);
        foreach (['create', 'assign', 'status', 'comment'] as $key) {
            if (array_key_exists('tasks.' . $key, $keys)) {
                $out['events'][$key] = $keys['tasks.' . $key] === '1';
            }
        }
        $fields = [];
        foreach (self::TASK_FIELDS as $field) {
            if (($keys['tasks.field.' . $field] ?? '1') === '1') {
                $fields[] = $field;
            }
        }
        $out['events']['fields'] = $fields;
        $out['skip_self'] = (array)($fallback['skip_self'] ?? []);
        foreach (['create', 'assign', 'change'] as $key) {
            if (array_key_exists('tasks.skip_self.' . $key, $keys)) {
                $out['skip_self'][$key] = $keys['tasks.skip_self.' . $key] === '1';
            }
        }
        if (array_key_exists('tasks.reassignment', $keys)) {
            $out['reassignment'] = $keys['tasks.reassignment'];
        }
        if (array_key_exists('format.compat', $keys)) {
            $out['format_hash'] = $keys['format.compat'];
        }
        $out['projects'] = (array)($fallback['projects'] ?? []);
        foreach (['enabled', 'skip_self', 'members_added_only'] as $key) {
            if (array_key_exists('projects.' . $key, $keys)) {
                $out['projects'][$key] = $keys['projects.' . $key] === '1';
            }
        }
        $projectEvents = [];
        foreach (self::PROJECT_EVENTS as $event) {
            if (($keys['projects.event.' . $event] ?? '1') === '1') {
                $projectEvents[] = $event;
            }
        }
        $out['projects']['events'] = $projectEvents;
        $recipients = [];
        foreach (self::PROJECT_GROUPS as $group) {
            $roles = [];
            foreach (self::PROJECT_ROLES as $role) {
                if (($keys['projects.recipient.' . $group . '.' . $role] ?? '0') === '1') {
                    $roles[] = $role;
                }
            }
            $recipients[$group] = $roles;
        }
        $out['projects']['recipients'] = $recipients;
        return $out;
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    public function recordConfigChange(int $organizationId, array $before, array $after): void
    {
        $this->recordChanges(
            $organizationId,
            'config',
            0,
            self::keysFromNotifications($before),
            self::keysFromNotifications($after)
        );
    }

    public function recordPreferenceChange(int $organizationId, int $userId, string $category, bool $before, bool $after): void
    {
        if ($before === $after || $category === '') {
            return;
        }
        $this->recordChanges(
            $organizationId,
            'pref',
            $userId,
            [$category => $before ? '1' : '0'],
            [$category => $after ? '1' : '0']
        );
    }

    /**
     * @param array<string,string> $before
     * @param array<string,string> $after
     */
    private function recordChanges(int $organizationId, string $scope, int $userId, array $before, array $after): void
    {
        if (!$this->available()) {
            return;
        }
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $changed = false;
        try {
            $stmt = $this->pdo->prepare('INSERT INTO ' . self::TABLE . '
                (organization_id, scope, user_id, transition_key, old_value, new_value, changed_at)
                VALUES (:org, :scope, :user, :key, :old, :new, :at)');
            foreach ($after as $key => $newValue) {
                $oldValue = (string)($before[$key] ?? '');
                if ($oldValue === (string)$newValue) {
                    continue;
                }
                $stmt->execute([
                    'org' => $organizationId,
                    'scope' => $scope,
                    'user' => max(0, $userId),
                    'key' => substr((string)$key, 0, 128),
                    'old' => substr($oldValue, 0, 255),
                    'new' => substr((string)$newValue, 0, 255),
                    'at' => $now,
                ]);
                $changed = true;
            }
        } catch (Throwable) {
        }
        if ($changed) {
            self::$epoch[$organizationId] = (self::$epoch[$organizationId] ?? 0) + 1;
        }
    }

    /**
     * Policy values at $occurredAt, with keys disabled after the fact forced
     * to their disabled value even if they were enabled again later.
     *
     * @param array<string,string> $currentKeys
     * @return array<string,string>
     */
    public function configKeysAt(int $organizationId, string $occurredAt, array $currentKeys): array
    {
        return $this->keysAt($organizationId, 'config', 0, $occurredAt, $currentKeys);
    }

    /**
     * @param array{tasks:bool,comments:bool,projects:bool,revision:int} $currentPreferences
     * @return array{tasks:bool,comments:bool,projects:bool,revision:int}
     */
    public function preferencesAt(int $organizationId, int $userId, string $occurredAt, array $currentPreferences): array
    {
        $out = $currentPreferences;
        if ($occurredAt === '' || !$this->available()) {
            return $out;
        }
        $currentKeys = [
            'tasks' => !empty($currentPreferences['tasks']) ? '1' : '0',
            'comments' => !empty($currentPreferences['comments']) ? '1' : '0',
            'projects' => !empty($currentPreferences['projects']) ? '1' : '0',
        ];
        $values = $this->keysAt($organizationId, 'pref', $userId, $occurredAt, $currentKeys);
        foreach (['tasks', 'comments', 'projects'] as $category) {
            $out[$category] = ($values[$category] ?? '1') === '1';
        }
        return $out;
    }

    /**
     * @param array<string,string> $currentKeys
     * @return array<string,string>
     */
    private function keysAt(int $organizationId, string $scope, int $userId, string $occurredAt, array $currentKeys): array
    {
        $values = $currentKeys;
        if ($occurredAt === '' || !$this->available()) {
            return $values;
        }
        $seen = [];
        $revoked = [];
        foreach ($this->history($organizationId, $scope, $userId) as $row) {
            $changedAt = (string)$row['changed_at'];
            if (strcmp($changedAt, $occurredAt) <= 0) {
                continue;
            }
            $key = (string)$row['transition_key'];
            if (!isset($seen[$key])) {
                $values[$key] = (string)$row['old_value'];
                $seen[$key] = true;
            }
            if ((string)$row['old_value'] === '1' && (string)$row['new_value'] === '0') {
                $revoked[$key] = true;
            }
        }
        foreach ($revoked as $key => $_) {
            if (array_key_exists($key, $values) && in_array($values[$key], ['0', '1'], true)) {
                $values[$key] = '0';
            }
        }
        return $values;
    }

    /**
     * Loads append-only history once per database change epoch and process,
     * so batch delivery avoids a query per outbox row.
     *
     * @return array<int,array<string,string>>
     */
    private function history(int $organizationId, string $scope, int $userId): array
    {
        $cacheKey = $organizationId . ':' . $scope . ':' . max(0, $userId) . ':' . (self::$epoch[$organizationId] ?? 0);
        if (isset($this->historyCache[$cacheKey])) {
            return $this->historyCache[$cacheKey];
        }
        $rows = [];
        try {
            $stmt = $this->pdo->prepare('SELECT transition_key, old_value, new_value, changed_at FROM ' . self::TABLE . '
                WHERE organization_id = :org AND scope = :scope AND user_id = :user
                ORDER BY changed_at ASC, id ASC');
            $stmt->execute([
                'org' => $organizationId,
                'scope' => $scope,
                'user' => max(0, $userId),
            ]);
            foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
                $rows[] = [
                    'transition_key' => (string)$row['transition_key'],
                    'old_value' => (string)$row['old_value'],
                    'new_value' => (string)$row['new_value'],
                    'changed_at' => (string)$row['changed_at'],
                ];
            }
        } catch (Throwable) {
        }
        return $this->historyCache[$cacheKey] = $rows;
    }

    private function available(): bool
    {
        $key = spl_object_id($this->pdo);
        if (array_key_exists($key, self::$available)) {
            return self::$available[$key];
        }
        try {
            $this->pdo->query('SELECT 1 FROM ' . self::TABLE . ' LIMIT 0');
            self::$available[$key] = true;
        } catch (Throwable) {
            self::$available[$key] = false;
        }
        return self::$available[$key];
    }

    public static function resetCache(): void
    {
        self::$available = [];
        self::$epoch = [];
    }
}
