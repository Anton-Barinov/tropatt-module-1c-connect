<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Module\NotificationChannelProviderInterface;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use Module\Crm\OneCConnect\Repository\PolicyTransitionsRepository;
use Module\Crm\OneCConnect\Repository\PreferencesRepository;
use PDO;

/**
 * Contributes the "1С-Коннект" column to the core personal notification
 * matrix. The module keeps the values in its own table; the core only passes
 * the actor and the transaction.
 */
final class NotificationChannelProvider implements NotificationChannelProviderInterface
{
    private const CATEGORIES = ['tasks', 'comments', 'projects'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function id(): string
    {
        return 'one_c_connect';
    }

    public function labelKey(): string
    {
        return 'module_1c_connect.matrix_channel';
    }

    public function rows(int $organizationId, int $userId): array
    {
        $preferences = (new PreferencesRepository($this->pdo))->get($organizationId, $userId);
        $available = $this->available($organizationId, $userId);
        $projectsAvailable = $this->projectsAvailable($organizationId);
        $rows = [];
        foreach (self::CATEGORIES as $category) {
            $rowAvailable = $available['available'];
            $reason = $available['reason'];
            if ($category === 'projects' && $rowAvailable && !$projectsAvailable) {
                $rowAvailable = false;
                $reason = 'category_disabled';
            }
            $rows[] = [
                'category' => $category,
                'enabled' => (bool)($preferences[$category] ?? true),
                'available' => $rowAvailable,
                'reason' => $reason,
            ];
        }
        return $rows;
    }

    public function revision(int $organizationId, int $userId): int
    {
        return (new PreferencesRepository($this->pdo))->get($organizationId, $userId)['revision'];
    }

    public function save(int $organizationId, int $userId, array $rows, int $revision, PDO $pdo): int|string
    {
        $available = $this->available($organizationId, $userId);
        if (!$available['available']) {
            return 'MODULE_CHANNEL_NOT_AVAILABLE';
        }
        $clean = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['category', 'enabled']) !== []) {
                return 'MODULE_CHANNEL_ROWS_INVALID';
            }
            $category = (string)($row['category'] ?? '');
            if (!in_array($category, self::CATEGORIES, true)) {
                return 'MODULE_CHANNEL_CATEGORY_INVALID';
            }
            if (in_array($category, $seen, true)) {
                return 'MODULE_CHANNEL_ROWS_INVALID';
            }
            if (!array_key_exists('enabled', $row) || !is_bool($row['enabled'])) {
                return 'MODULE_CHANNEL_ROWS_INVALID';
            }
            $seen[] = $category;
            $clean[] = ['category' => $category, 'enabled' => $row['enabled']];
        }
        $repository = new PreferencesRepository($pdo);
        $before = $repository->get($organizationId, $userId);
        if (!$repository->save($organizationId, $userId, $clean, $revision)) {
            return 'REVISION_CONFLICT';
        }
        $transitions = new PolicyTransitionsRepository($pdo);
        foreach ($clean as $row) {
            $category = $row['category'];
            $oldValue = (bool)($before[$category] ?? true);
            if ($oldValue !== $row['enabled']) {
                $transitions->recordPreferenceChange($organizationId, $userId, $category, $oldValue, $row['enabled']);
            }
        }
        $outbox = new OutboxRepository($pdo);
        foreach ($clean as $row) {
            if ($row['enabled'] === false) {
                $outbox->cancelPendingForUser($organizationId, $userId, $row['category']);
            }
        }
        return $revision + 1;
    }

    private function projectsAvailable(int $organizationId): bool
    {
        $config = (new ConfigRepository($this->pdo))->get($organizationId);
        if ($config === null) {
            return false;
        }
        $notifications = json_decode((string)($config['notifications'] ?? ''), true);
        if (!is_array($notifications)) {
            return true;
        }
        $projects = $notifications['projects'] ?? null;
        if (!is_array($projects)) {
            return true;
        }
        return !array_key_exists('enabled', $projects) || ((bool)$projects['enabled'] && !empty($projects['events']));
    }

    /** @return array{available:bool,reason:?string} */
    private function available(int $organizationId, int $userId): array
    {
        $config = (new ConfigRepository($this->pdo))->get($organizationId);
        if ($config === null || (string)$config['profile_id'] === 'reservation') {
            return ['available' => false, 'reason' => 'module_not_configured'];
        }
        $binding = (new BindingRepository($this->pdo))->getByUser($organizationId, $userId);
        if ($binding === null) {
            return ['available' => false, 'reason' => 'binding_missing'];
        }
        if (!(bool)$binding['active']) {
            return ['available' => false, 'reason' => 'binding_paused'];
        }
        return ['available' => true, 'reason' => null];
    }
}
