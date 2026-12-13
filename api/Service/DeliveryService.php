<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Container;
use Api\System\Library\Connector\ConnectorCredentialStore;
use Api\System\Library\Support\TaskStatusSemantics;
use Module\Crm\OneCConnect\Config\ProfileRegistry;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use Module\Crm\OneCConnect\Repository\PreferencesRepository;
use PDO;

/**
 * Transfers durable facts from the core journal into the module outbox and
 * performs the bounded delivery worker.
 *
 * Notification text is rendered at send time from the fields the recipient is
 * allowed to read at that moment. A revoked access, a changed assignee or a
 * disabled category cancels the pending row instead of delivering stale data.
 */
final class DeliveryService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Container $container,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly OutboxRepository $outbox,
        private readonly PreferencesRepository $preferences,
        private readonly ActorFactory $actors,
        private readonly ConnectorCredentialStore $credentials,
        private readonly ?\Module\Crm\OneCConnect\Http\TransportInterface $transport = null,
        private readonly ?ModuleLogService $log = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    public function transferFacts(int $organizationId, int $limit = 20): array
    {
        $config = $this->configs->get($organizationId);
        $stmt = $this->pdo->prepare("SELECT * FROM module_event_journal
            WHERE module_name = :module AND organization_id = :org AND state = 'pending'
            ORDER BY occurred_at ASC, id ASC LIMIT {$limit}");
        $stmt->execute(['module' => ConfigService::MODULE, 'org' => $organizationId]);
        $facts = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $transferred = 0;
        foreach ($facts as $fact) {
            $this->pdo->beginTransaction();
            try {
                $this->transferOne($organizationId, $config, $fact);
                $upd = $this->pdo->prepare("UPDATE module_event_journal SET state = 'transferred', transferred_at = :now
                    WHERE id = :id AND state = 'pending'");
                $upd->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => (int)$fact['id']]);
                $this->pdo->commit();
                $transferred++;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $this->configs->diagnose($organizationId, 'transfer', 'error', 0);
                $this->journal()->error('fact.transfer_failed', 'Не удалось перенести событие в очередь', [
                    'fact_id' => (int)($fact['id'] ?? 0),
                    'entity_type' => (string)($fact['entity_type'] ?? ''),
                    'exception' => get_class($e),
                ], $organizationId);
            }
        }
        if ($transferred > 0) {
            $this->journal()->debug('facts.transferred', 'События перенесены в очередь', [
                'transferred' => $transferred,
                'remaining' => max(0, count($facts) - $transferred),
            ], $organizationId);
        }
        return ['transferred' => $transferred, 'remaining' => max(0, count($facts) - $transferred)];
    }

    private function transferOne(int $organizationId, ?array $config, array $fact): void
    {
        if ($config === null || !(bool)$config['active'] || (string)($config['line_id'] ?? '') === ''
            || (string)($config['bot_author_id'] ?? '') === '') {
            return;
        }
        $settings = (new ConfigService($this->pdo, $this->configs, $this->bindings, $this->credentials))
            ->mergeNotifications(json_decode((string)($config['notifications'] ?? ''), true) ?: []);
        $changed = json_decode((string)($fact['changed_fields'] ?? ''), true);
        $changed = is_array($changed) ? $changed : [];
        $entityType = (string)$fact['entity_type'];
        if ($entityType === 'task') {
            $this->transferTaskFact($organizationId, $config, $settings, $fact, $changed);
            return;
        }
        if ($entityType === 'project') {
            $this->transferProjectFact($organizationId, $config, $settings, $fact, $changed);
        }
    }

    private function transferTaskFact(int $organizationId, array $config, array $settings, array $fact, array $changed): void
    {
        $taskPublicId = (string)$fact['entity_public_id'];
        $kind = (string)$fact['kind'];
        $actorId = (int)($fact['actor_id'] ?? 0);
        $oldAssignee = (int)($fact['old_assignee_id'] ?? 0);
        $newAssignee = (int)($fact['new_assignee_id'] ?? 0);
        $reasons = [];

        if ($kind === 'create') {
            if (!empty($settings['events']['create'])) {
                $reasons[] = 'create';
            }
            if ($newAssignee <= 0) {
                return;
            }
            if ($actorId === $newAssignee && $this->isMenuCreatedTask($organizationId, $taskPublicId)) {
                // The creator already received the direct chat reply with the
                // task link; suppress the duplicate even with skip_self off.
                return;
            }
            $reasons = $this->filterSelf($reasons, $settings, $actorId, $newAssignee);
            if ($reasons === []) {
                return;
            }
            $this->enqueue('tasks', $newAssignee, 'current', $reasons, [
                'entity_type' => 'task',
                'task_public_id' => $taskPublicId,
                'event_ref' => (string)$fact['action_key'],
                'kind' => 'create',
                'assignment_version' => (int)($fact['assignment_version'] ?? 0),
                'new_assignee_id' => $newAssignee,
                'format_hash' => ConfigService::formatHash((array)($settings['format'] ?? [])),
                'occurred_at' => (string)($fact['occurred_at'] ?? ''),
            ], $organizationId, $config);
            return;
        }

        if ($kind === 'comment') {
            if (empty($settings['events']['comment']) || $newAssignee <= 0) {
                return;
            }
            $authorId = (int)($fact['author_id'] ?? $actorId);
            if ($authorId === $newAssignee) {
                return; // own comment is always suppressed
            }
            $reasons = $this->filterSelf(['comment'], $settings, $authorId, $newAssignee);
            if ($reasons === []) {
                return;
            }
            $this->enqueue('comments', $newAssignee, 'current', $reasons, [
                'entity_type' => 'task',
                'task_public_id' => $taskPublicId,
                'comment_public_id' => (string)($fact['comment_public_id'] ?? ''),
                'event_ref' => (string)$fact['action_key'],
                'kind' => 'comment',
                'assignment_version' => (int)($fact['assignment_version'] ?? 0),
                'new_assignee_id' => $newAssignee,
                'format_hash' => ConfigService::formatHash((array)($settings['format'] ?? [])),
                'occurred_at' => (string)($fact['occurred_at'] ?? ''),
            ], $organizationId, $config);
            return;
        }

        if ($kind !== 'update') {
            return;
        }

        $assignment = in_array('assignee', $changed, true);
        $status = in_array('status', $changed, true);
        $fieldReasons = [];
        if (in_array('title', $changed, true)) $fieldReasons[] = 'title';
        if (in_array('description', $changed, true)) $fieldReasons[] = 'description';
        if (in_array('priority', $changed, true)) $fieldReasons[] = 'priority';
        if (in_array('dates', $changed, true)) $fieldReasons[] = 'dates';
        if (in_array('project', $changed, true)) $fieldReasons[] = 'project';
        if (in_array('client', $changed, true)) $fieldReasons[] = 'client';
        $allowedFields = (array)($settings['events']['fields'] ?? []);
        $fieldReasons = array_values(array_intersect($fieldReasons, $allowedFields));

        $currentReasons = [];
        if ($assignment && !empty($settings['events']['assign'])) {
            $currentReasons[] = 'assign';
        }
        if ($status && !empty($settings['events']['status'])) {
            $currentReasons[] = 'status';
        }
        if ($fieldReasons !== []) {
            $currentReasons[] = 'fields';
        }
        $currentReasons = $this->filterSelf($currentReasons, $settings, $actorId, $newAssignee);

        $mode = (string)($settings['reassignment'] ?? 'current');
        if ($mode === 'previous') {
            // The new assignee still receives other allowed changes, but not
            // the assignment reason itself.
            $currentReasons = array_values(array_diff($currentReasons, ['assign']));
        }
        $deliverToCurrent = $newAssignee > 0 && $currentReasons !== [];

        $formatHash = ConfigService::formatHash((array)($settings['format'] ?? []));
        if ($deliverToCurrent) {
            $this->enqueue('tasks', $newAssignee, 'current', $currentReasons, [
                'entity_type' => 'task',
                'task_public_id' => $taskPublicId,
                'event_ref' => (string)$fact['action_key'],
                'kind' => 'update',
                'event_label' => $this->updateLabel(
                    in_array('assign', $currentReasons, true),
                    in_array('status', $currentReasons, true),
                    array_values(array_intersect($fieldReasons, $allowedFields))
                ),
                'assignment_version' => (int)($fact['assignment_version'] ?? 0),
                'new_assignee_id' => $newAssignee,
                'field_reasons' => $fieldReasons,
                'format_hash' => $formatHash,
                'occurred_at' => (string)($fact['occurred_at'] ?? ''),
            ], $organizationId, $config);
        }

        $notifyPrevious = $assignment && $oldAssignee > 0 && $oldAssignee !== $newAssignee
            && in_array($mode, ['both', 'previous'], true)
            && !empty($settings['events']['assign']);
        if ($notifyPrevious && !$this->selfFiltered($settings, 'assign', $actorId, $oldAssignee)) {
            $this->enqueue('tasks', $oldAssignee, 'previous', ['assign'], [
                'entity_type' => 'task',
                'task_public_id' => $taskPublicId,
                'event_ref' => (string)$fact['action_key'] . ':prev',
                'kind' => 'update',
                'previous' => true,
                'old_assignee_id' => $oldAssignee,
                'new_assignee_id' => $newAssignee,
                'assignment_version' => (int)($fact['assignment_version'] ?? 0),
                'format_hash' => $formatHash,
                'event_label' => 'Вы больше не исполнитель',
                'occurred_at' => (string)($fact['occurred_at'] ?? ''),
            ], $organizationId, $config);
        }
    }

    private function isMenuCreatedTask(int $organizationId, string $taskPublicId): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM mod_crm_one_c_connect_dialog_states
                WHERE organization_id = :org AND task_public_id = :task LIMIT 1');
            $stmt->execute(['org' => $organizationId, 'task' => $taskPublicId]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function transferProjectFact(int $organizationId, array $config, array $settings, array $fact, array $changed): void
    {
        $projectSettings = (array)($settings['projects'] ?? []);
        if (empty($projectSettings['enabled'])) {
            return;
        }
        $allowedEvents = (array)($projectSettings['events'] ?? []);
        $kind = (string)$fact['kind'];
        $reasons = [];
        $addedMemberIds = [];
        foreach ($changed as $field) {
            if (str_starts_with((string)$field, 'member_added:')) {
                $memberId = (int)substr((string)$field, strlen('member_added:'));
                if ($memberId > 0) {
                    $addedMemberIds[] = $memberId;
                }
            }
        }
        if ($kind === 'create') {
            $reasons = ['create'];
        } elseif ($kind === 'archive') {
            $reasons = ['archive'];
        } else {
            $statusChanged = in_array('status', $changed, true);
            foreach ($changed as $field) {
                if ($field === 'status') {
                    continue;
                }
                if (in_array($field, $allowedEvents, true)) {
                    $reasons[] = $field;
                }
            }
            if ($statusChanged) {
                $statusCode = $this->projectStatusCode($organizationId, (string)$fact['entity_public_id']);
                $completed = $statusCode !== null
                    && TaskStatusSemantics::isSuccessfulCompletion($this->pdo, $statusCode);
                if ($completed) {
                    if (in_array('complete', $allowedEvents, true)) {
                        $reasons[] = 'complete';
                    }
                } elseif (in_array('status', $allowedEvents, true)) {
                    $reasons[] = 'status';
                }
            }
            $reasons = array_values(array_unique($reasons));
        }
        if ($reasons === []) {
            return;
        }
        $project = $this->loadProject($organizationId, (string)$fact['entity_public_id']);
        if ($project === null) {
            return;
        }
        $actorId = (int)($fact['actor_id'] ?? 0);
        $recipients = (array)($projectSettings['recipients'] ?? []);
        $roleMap = [
            'manager' => (int)($project['manager_user_id'] ?? 0),
            'creator' => (int)($project['created_by_user_id'] ?? 0),
        ];
        if (!empty($project['team_public_id'])) {
            $team = $this->loadTeam($organizationId, (string)$project['team_public_id']);
            if ($team !== null) {
                $roleMap['team_manager'] = (int)($team['manager_user_id'] ?? 0);
                $memberIds = json_decode((string)($team['member_user_ids'] ?? ''), true);
                $roleMap['members'] = is_array($memberIds) ? array_map('intval', $memberIds) : [];
            }
        }
        $membersAddedOnly = !empty($projectSettings['members_added_only']);
        $byGroup = [
            'create' => array_values(array_intersect($reasons, ['create'])),
            'complete' => array_values(array_intersect($reasons, ['complete'])),
            'archive' => array_values(array_intersect($reasons, ['archive'])),
            'update' => array_values(array_diff($reasons, ['create', 'complete', 'archive'])),
        ];
        $eventLabels = [
            'archive' => 'Проект в архиве',
            'create' => 'Проект создан',
            'complete' => 'Проект завершён',
            'status' => 'Изменён статус проекта',
            'manager' => 'Изменён руководитель проекта',
            'team' => 'Изменена команда проекта',
            'members' => 'Изменён состав команды',
            'dates' => 'Изменены сроки проекта',
        ];
        $merged = [];
        foreach ($byGroup as $group => $groupReasons) {
            if ($groupReasons === []) {
                continue;
            }
            $roles = (array)($recipients[$group] ?? []);
            foreach ($roles as $role) {
                $ids = array_values(array_unique((array)($roleMap[$role] ?? [])));
                foreach ($ids as $userId) {
                    $userId = (int)$userId;
                    if ($userId <= 0) {
                        continue;
                    }
                    if (!empty($projectSettings['skip_self']) && $userId === $actorId) {
                        continue;
                    }
                    $entryReasons = $groupReasons;
                    if ($role === 'members' && $membersAddedOnly && in_array('members', $entryReasons, true)) {
                        $isAdded = in_array($userId, $addedMemberIds, true);
                        if (!$isAdded) {
                            $entryReasons = array_values(array_diff($entryReasons, ['members']));
                        }
                    }
                    if ($entryReasons === []) {
                        continue;
                    }
                    if (!isset($merged[$userId])) {
                        $merged[$userId] = ['reasons' => [], 'roles' => []];
                    }
                    $merged[$userId]['reasons'] = array_values(array_unique(array_merge($merged[$userId]['reasons'], $entryReasons)));
                    $merged[$userId]['roles'][] = $role;
                }
            }
        }
        $priority = ['archive', 'create', 'complete', 'status', 'manager', 'team', 'members', 'dates'];
        foreach ($merged as $userId => $entry) {
            $userReasons = (array)$entry['reasons'];
            $userRoles = array_values(array_unique((array)$entry['roles']));
            $label = 'Проект изменён';
            foreach ($priority as $candidate) {
                if (in_array($candidate, $userReasons, true)) {
                    $label = $eventLabels[$candidate] ?? $label;
                    break;
                }
            }
            $this->enqueue('projects', (int)$userId, (string)($userRoles[0] ?? 'manager'), $userReasons, [
                'entity_type' => 'project',
                'project_public_id' => (string)$fact['entity_public_id'],
                'event_ref' => (string)$fact['action_key'],
                'kind' => $kind,
                'event_label' => $label,
                'roles' => $userRoles,
                'assignment_version' => (int)($fact['assignment_version'] ?? 0),
                'format_hash' => ConfigService::formatHash((array)($settings['format'] ?? [])),
                'occurred_at' => (string)($fact['occurred_at'] ?? ''),
            ], $organizationId, $config);
        }
    }

    private function enqueue(string $category, int $userId, string $role, array $reasons, array $context, int $organizationId, array $config): void
    {
        if ($userId <= 0 || $reasons === []) {
            return;
        }
        $binding = $this->bindings->getByUser($organizationId, $userId);
        if ($binding === null || !(bool)$binding['active']) {
            return;
        }
        $occurredAt = trim((string)($context['occurred_at'] ?? ''));
        $activeSince = trim((string)($binding['active_since'] ?? ''));
        $activeSinceTs = $activeSince !== '' ? UtcTime::ts($activeSince) : null;
        $occurredAtTs = $occurredAt !== '' ? UtcTime::ts($occurredAt) : null;
        if ($activeSinceTs !== null && $occurredAtTs !== null && $activeSinceTs > $occurredAtTs) {
            // The binding was activated after the event: never send an old
            // fact to a new or restored identity.
            return;
        }
        $prefs = $this->preferences->get($organizationId, $userId);
        if (empty($prefs[$category])) {
            return;
        }
        if ($this->actors->forUser($organizationId, $userId) === null) {
            return;
        }
        $keyParts = [
            (string)$organizationId,
            (string)($context['entity_type'] ?? 'task'),
            (string)($context['task_public_id'] ?? $context['project_public_id'] ?? ''),
            (string)($context['kind'] ?? 'update'),
            (string)($context['event_ref'] ?? ''),
            (string)$userId,
        ];
        $deliveryKey = hash('sha256', json_encode($keyParts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $payload = [
            'category' => $category,
            'reasons' => array_values($reasons),
            'role' => $role,
            'kind' => (string)($context['kind'] ?? ''),
            'task_public_id' => $context['task_public_id'] ?? null,
            'project_public_id' => $context['project_public_id'] ?? null,
            'comment_public_id' => $context['comment_public_id'] ?? null,
            'event_label' => $context['event_label'] ?? null,
            'previous' => !empty($context['previous']),
            'old_assignee_id' => isset($context['old_assignee_id']) ? (int)$context['old_assignee_id'] : null,
            'roles' => array_values((array)($context['roles'] ?? [])),
            'new_assignee_id' => isset($context['new_assignee_id']) ? (int)$context['new_assignee_id'] : null,
            'field_reasons' => array_values((array)($context['field_reasons'] ?? [])),
            'format_hash' => (string)($context['format_hash'] ?? ''),
        ];
        $this->outbox->enqueue($organizationId, [
            'delivery_key' => $deliveryKey,
            'kind' => 'notification',
            'event_ref' => $context['event_ref'] ?? null,
            'entity_type' => $context['entity_type'] ?? null,
            'entity_public_id' => $context['task_public_id'] ?? $context['project_public_id'] ?? null,
            'comment_public_id' => $context['comment_public_id'] ?? null,
            'user_id' => $userId,
            'binding_id' => (int)$binding['id'],
            'binding_revision' => (int)$binding['revision'],
            'routing_epoch' => (int)$config['routing_epoch'],
            'assignment_version' => (int)($context['assignment_version'] ?? 0),
            'role' => $role,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'state' => 'pending',
            'correlation_id' => null,
        ]);
    }

    /** @return array{processed:int,sent:int,retried:int,failed:int,suppressed:int} */
    public function sendBatch(int $organizationId, int $limit = 10): array
    {
        $result = ['processed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'suppressed' => 0];
        $config = $this->configs->get($organizationId);
        if ($config === null || !(bool)$config['active']) {
            return $result;
        }
        $password = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        if ($password === null) {
            return $result;
        }
        $client = ConnectApiClient::fromConfig(array_merge($config, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
        $this->outbox->reclaimExpired($organizationId);
        $rows = $this->outbox->claimBatch($organizationId, $limit);
        foreach ($rows as $row) {
            $result['processed']++;
            $token = (string)$row['claim_token'];
            $payload = json_decode((string)$row['payload'], true);
            if (!is_array($payload)) {
                $this->outbox->markTerminal((int)$row['id'], $token, 'failed', 'bad_payload');
                $this->journal()->error('notify.failed', 'Некорректное содержимое очереди', [
                    'outbox_id' => (int)$row['id'],
                    'reason' => 'bad_payload',
                ], $organizationId);
                $result['failed']++;
                continue;
            }
            if (!empty($row['created_at']) && strtotime((string)$row['created_at'] . ' UTC') < time() - 86400) {
                $this->outbox->markTerminal((int)$row['id'], $token, 'suppressed', 'expired_24h');
                $this->journal()->info('notify.suppressed', 'Уведомление отменено по сроку', [
                    'outbox_id' => (int)$row['id'],
                    'reason' => 'expired_24h',
                ], $organizationId);
                $result['suppressed']++;
                continue;
            }
            $check = $this->recipientStillEligible($organizationId, $config, $row, $payload);
            if ($check !== null) {
                $this->outbox->markTerminal((int)$row['id'], $token, 'suppressed', $check);
                $this->journal()->info('notify.suppressed', 'Уведомление отменено', [
                    'outbox_id' => (int)$row['id'],
                    'user_id' => (int)$row['user_id'],
                    'reason' => $check,
                ], $organizationId);
                $result['suppressed']++;
                continue;
            }
            $text = $this->render($organizationId, $payload, (int)$row['user_id']);
            if ($text === null || $text === '') {
                $this->outbox->markTerminal((int)$row['id'], $token, 'suppressed', 'data_error');
                $this->journal()->error('notify.suppressed', 'Не удалось сформировать текст уведомления', [
                    'outbox_id' => (int)$row['id'],
                    'user_id' => (int)$row['user_id'],
                    'reason' => 'data_error',
                ], $organizationId);
                $result['suppressed']++;
                continue;
            }
            if (!$this->outbox->markSending((int)$row['id'], $token)) {
                continue;
            }
            try {
                $response = $client->notify(
                    (string)$config['line_id'],
                    (string)$this->connectUserId($organizationId, (int)$row['user_id']),
                    (string)$config['bot_author_id'],
                    $text
                );
            } catch (ConnectApiException $e) {
                if ($e->reasonCode === 'rate_limited' && (int)$row['attempts'] < 3) {
                    $this->outbox->markRetry((int)$row['id'], $token, 60, 'rate_limited');
                    $this->journal()->warning('notify.retried', 'Уведомление отложено из-за лимита запросов', [
                        'outbox_id' => (int)$row['id'],
                        'reason' => 'rate_limited',
                        'delay_seconds' => 60,
                    ], $organizationId);
                    $result['retried']++;
                } elseif ($e->reasonCode === 'rate_limited') {
                    $this->outbox->markTerminal((int)$row['id'], $token, 'failed', 'rate_limited');
                    $this->journal()->error('notify.failed', 'Уведомление не отправлено после лимита попыток', [
                        'outbox_id' => (int)$row['id'],
                        'reason' => 'rate_limited',
                    ], $organizationId);
                    $result['failed']++;
                } elseif (in_array($e->reasonCode, ['timeout', 'transport_error', 'ssl_error', 'connection_reset'], true)) {
                    $this->outbox->markTerminal((int)$row['id'], $token, 'uncertain', $e->reasonCode);
                    $this->journal()->warning('notify.uncertain', 'Отправка уведомления завершилась неопределённо', [
                        'outbox_id' => (int)$row['id'],
                        'reason' => $e->reasonCode,
                    ], $organizationId);
                    $result['failed']++;
                } else {
                    $this->outbox->markTerminal((int)$row['id'], $token, 'failed', $e->reasonCode);
                    $this->journal()->error('notify.failed', 'Уведомление не отправлено', [
                        'outbox_id' => (int)$row['id'],
                        'user_id' => (int)$row['user_id'],
                        'reason' => $e->reasonCode,
                    ], $organizationId);
                    $result['failed']++;
                }
                continue;
            }
            if ($response->status === 429) {
                $delay = $response->retryAfter() ?? 60;
                if ((int)$row['attempts'] < 3) {
                    $this->outbox->markRetry((int)$row['id'], $token, $delay, 'rate_limited');
                    $this->journal()->warning('notify.retried', 'Уведомление отложено из-за лимита запросов', [
                        'outbox_id' => (int)$row['id'],
                        'reason' => 'rate_limited',
                        'delay_seconds' => $delay,
                    ], $organizationId);
                    $result['retried']++;
                } else {
                    $this->outbox->markTerminal((int)$row['id'], $token, 'failed', 'rate_limited');
                    $this->journal()->error('notify.failed', 'Уведомление не отправлено после лимита попыток', [
                        'outbox_id' => (int)$row['id'],
                        'reason' => 'rate_limited',
                    ], $organizationId);
                    $result['failed']++;
                }
                continue;
            }
            if ($response->status === 401 || $response->status === 403) {
                $this->pauseBinding($organizationId, (int)($row['binding_id'] ?? 0));
                $this->outbox->markTerminal((int)$row['id'], $token, 'failed', 'auth_failed');
                $this->journal()->error('notify.failed', 'Уведомление не отправлено: ошибка авторизации', [
                    'outbox_id' => (int)$row['id'],
                    'http_status' => $response->status,
                    'reason' => 'auth_failed',
                ], $organizationId);
                $result['failed']++;
                continue;
            }
            if ($response->timedOut) {
                // The request may have reached the provider: never auto-repeat.
                $this->outbox->markTerminal((int)$row['id'], $token, 'uncertain', 'timeout');
                $this->journal()->warning('notify.uncertain', 'Отправка уведомления завершилась по таймауту', [
                    'outbox_id' => (int)$row['id'],
                    'reason' => 'timeout',
                ], $organizationId);
                $result['failed']++;
                continue;
            }
            if (!$response->isSuccess()) {
                $permanent = $response->status >= 400 && $response->status < 500 && $response->status !== 408;
                if ($permanent) {
                    $this->outbox->markTerminal((int)$row['id'], $token, 'failed', 'http_' . $response->status);
                    $this->journal()->error('notify.failed', 'Уведомление не отправлено', [
                        'outbox_id' => (int)$row['id'],
                        'http_status' => $response->status,
                        'reason' => 'http_' . $response->status,
                    ], $organizationId);
                    $result['failed']++;
                } else {
                    $attempts = (int)$row['attempts'] + 1;
                    if ($attempts >= 4) {
                        $this->outbox->markTerminal((int)$row['id'], $token, 'failed', 'http_' . $response->status);
                        $this->journal()->error('notify.failed', 'Уведомление не отправлено после повторов', [
                            'outbox_id' => (int)$row['id'],
                            'http_status' => $response->status,
                            'attempts' => $attempts,
                            'reason' => 'http_' . $response->status,
                        ], $organizationId);
                        $result['failed']++;
                    } else {
                        $delays = [60, 300, 900];
                        $delay = $delays[min(2, $attempts - 1)];
                        $this->outbox->markRetry((int)$row['id'], $token, $delay, 'http_' . $response->status);
                        $this->journal()->warning('notify.retried', 'Уведомление отложено для повтора', [
                            'outbox_id' => (int)$row['id'],
                            'http_status' => $response->status,
                            'attempts' => $attempts,
                            'delay_seconds' => $delay,
                            'reason' => 'http_' . $response->status,
                        ], $organizationId);
                        $result['retried']++;
                    }
                }
                continue;
            }
            $this->outbox->markSent((int)$row['id'], $token);
            $this->configs->diagnose($organizationId, 'notify', 'sent', $response->elapsedMs);
            $this->journal()->info('notify.sent', 'Уведомление отправлено', [
                'outbox_id' => (int)$row['id'],
                'user_id' => (int)$row['user_id'],
                'http_status' => $response->status,
                'elapsed_ms' => $response->elapsedMs,
            ], $organizationId);
            $result['sent']++;
        }
        if ($result['processed'] > 0) {
            $this->journal()->debug('worker.batch', 'Обработана партия очереди', $result, $organizationId);
        }
        return $result;
    }

    private function recipientStillEligible(int $organizationId, array $config, array $row, array $payload): ?string
    {
        if ((int)($row['routing_epoch'] ?? 0) !== (int)$config['routing_epoch']) {
            return 'routing_changed';
        }
        if ((string)($config['verified_at'] ?? '') === '') {
            return 'connection_unverified';
        }
        $binding = $this->bindings->getByUser($organizationId, (int)$row['user_id']);
        if ($binding === null || !(bool)$binding['active']) {
            return 'binding_revoked';
        }
        if ((int)$binding['revision'] !== (int)($row['binding_revision'] ?? 0)) {
            return 'binding_changed';
        }
        $prefs = $this->preferences->get($organizationId, (int)$row['user_id']);
        if (empty($prefs[(string)($payload['category'] ?? 'tasks')])) {
            return 'preference_disabled';
        }
        $settings = (new ConfigService($this->pdo, $this->configs, $this->bindings, $this->credentials))
            ->mergeNotifications(json_decode((string)($config['notifications'] ?? ''), true) ?: []);
        if (!empty($payload['format_hash'])
            && !hash_equals((string)$payload['format_hash'], ConfigService::formatHash((array)($settings['format'] ?? [])))) {
            return 'template_changed';
        }
        $reasons = (array)($payload['reasons'] ?? []);
        if (!$this->payloadAllowedBySettings($settings, (string)($payload['category'] ?? 'tasks'), $payload, $reasons)) {
            return 'policy_disabled';
        }
        $actor = $this->actors->forUser($organizationId, (int)$row['user_id']);
        if ($actor === null) {
            return 'user_inactive';
        }
        if (!empty($payload['task_public_id'])) {
            $task = $this->container->get('service.task')->get((string)$payload['task_public_id'], $actor);
            if ($task === null) {
                return 'task_inaccessible';
            }
            if (!empty($task['archived_at'])) {
                return 'task_archived';
            }
            if (!empty($payload['previous'])) {
                if ((int)($task['assignee_user_id'] ?? 0) === (int)($payload['old_assignee_id'] ?? 0)) {
                    return 'assignment_changed';
                }
                if (isset($payload['new_assignee_id']) && (int)($task['assignee_user_id'] ?? 0) !== (int)$payload['new_assignee_id']) {
                    return 'assignment_changed';
                }
            } elseif ((int)($task['assignee_user_id'] ?? 0) !== (int)$row['user_id']) {
                return 'assignee_changed';
            }
            if (!empty($payload['comment_public_id'])) {
                $stmt = $this->pdo->prepare('SELECT c.visibility, c.deleted_at, t.public_id AS task_public_id FROM comments c LEFT JOIN tasks t ON t.id = c.task_id WHERE c.public_id = :public LIMIT 1');
                $stmt->execute(['public' => (string)$payload['comment_public_id']]);
                $comment = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$comment || !empty($comment['deleted_at']) || (string)$comment['task_public_id'] !== (string)$payload['task_public_id']) {
                    return 'comment_missing';
                }
            }
        }
        if (!empty($payload['project_public_id'])) {
            $project = $this->container->get('service.project')->get((string)$payload['project_public_id'], $actor);
            if ($project === null) {
                return 'project_inaccessible';
            }
            $projectRow = $this->loadProject($organizationId, (string)$payload['project_public_id']);
            if ($projectRow === null) {
                return 'project_inaccessible';
            }
            $isArchive = (string)($payload['kind'] ?? '') === 'archive';
            if ($isArchive && empty($projectRow['archived_at'])) {
                return 'project_reopened';
            }
            if (!$isArchive && !empty($projectRow['archived_at'])) {
                return 'project_archived';
            }
            $roles = (array)($payload['roles'] ?? []);
            if ($roles !== [] && !$this->projectRoleStillHolds($organizationId, $projectRow, (int)$row['user_id'], $roles)) {
                return 'role_changed';
            }
        }
        return null;
    }

    /** @param array<string,mixed> $settings @param array<int,mixed> $reasons */
    private function payloadAllowedBySettings(array $settings, string $category, array $payload, array $reasons): bool
    {
        if ($category === 'tasks') {
            $events = (array)($settings['events'] ?? []);
            $fields = (array)($events['fields'] ?? []);
            $previous = !empty($payload['previous']);
            $mode = (string)($settings['reassignment'] ?? 'current');
            foreach ($reasons as $reason) {
                $reason = (string)$reason;
                if ($reason === 'create' && !empty($events['create'])) return true;
                if ($reason === 'assign' && !empty($events['assign'])) {
                    if ($previous && in_array($mode, ['both', 'previous'], true)) return true;
                    if (!$previous && $mode !== 'previous') return true;
                }
                if ($reason === 'status' && !empty($events['status'])) return true;
                if ($reason === 'fields') {
                    $fieldReasons = is_array($payload['field_reasons'] ?? null) ? (array)$payload['field_reasons'] : [];
                    if ($fieldReasons !== []) {
                        if (array_intersect($fieldReasons, $fields) !== []) return true;
                    } elseif ($fields !== []) {
                        return true;
                    }
                }
                if (in_array($reason, ['title', 'description', 'priority', 'dates', 'project', 'client'], true)
                    && in_array($reason, $fields, true)) return true;
            }
            return false;
        }
        if ($category === 'comments') {
            return !empty($settings['events']['comment']);
        }
        if ($category === 'projects') {
            $projects = (array)($settings['projects'] ?? []);
            if (empty($projects['enabled'])) return false;
            $allowed = (array)($projects['events'] ?? []);
            foreach ($reasons as $reason) {
                if (in_array((string)$reason, $allowed, true)) return true;
            }
            return false;
        }
        return false;
    }

    /** @param array<string,mixed> $projectRow @param array<int,mixed> $roles */
    private function projectRoleStillHolds(int $organizationId, array $projectRow, int $userId, array $roles): bool
    {
        foreach ($roles as $role) {
            switch ((string)$role) {
                case 'manager':
                    if ((int)($projectRow['manager_user_id'] ?? 0) === $userId) return true;
                    break;
                case 'creator':
                    if ((int)($projectRow['created_by_user_id'] ?? 0) === $userId) return true;
                    break;
                case 'team_manager':
                    $teamId = trim((string)($projectRow['team_public_id'] ?? ''));
                    if ($teamId !== '') {
                        $team = $this->loadTeam($organizationId, $teamId);
                        if ($team !== null && (int)($team['manager_user_id'] ?? 0) === $userId) return true;
                    }
                    break;
                case 'members':
                    $teamId = trim((string)($projectRow['team_public_id'] ?? ''));
                    if ($teamId !== '') {
                        $team = $this->loadTeam($organizationId, $teamId);
                        if ($team !== null) {
                            $members = json_decode((string)($team['member_user_ids'] ?? ''), true);
                            if (is_array($members) && in_array($userId, array_map('intval', $members), true)) return true;
                        }
                    }
                    break;
            }
        }
        return false;
    }

    private function render(int $organizationId, array $payload, int $userId): ?string
    {
        $actor = $this->actors->forUser($organizationId, $userId);
        if ($actor === null) {
            return null;
        }
        $config = $this->configs->get($organizationId);
        if ($config === null) {
            return null;
        }
        $settings = (new ConfigService($this->pdo, $this->configs, $this->bindings, $this->credentials))
            ->mergeNotifications(json_decode((string)($config['notifications'] ?? ''), true) ?: []);
        if (!empty($payload['task_public_id'])) {
            $task = $this->container->get('service.task')->get((string)$payload['task_public_id'], $actor);
            if ($task === null) {
                return null;
            }
            $context = $this->taskContext($organizationId, $task, $actor);
            $link = $this->taskLink((string)$payload['task_public_id']);
            if ($link === null) {
                return null;
            }
            $formatted = NotificationFormatter::formatTask(
                $context,
                (array)$settings['format'],
                !empty($payload['previous']),
                isset($payload['event_label']) ? (string)$payload['event_label'] : null,
                $link
            );
            return $formatted['text'];
        }
        if (!empty($payload['project_public_id'])) {
            $project = $this->container->get('service.project')->get((string)$payload['project_public_id'], $actor);
            if ($project === null) {
                return null;
            }
            $link = $this->projectLink((string)$payload['project_public_id']);
            if ($link === null) {
                return null;
            }
            $formatted = NotificationFormatter::formatProject([
                'title' => (string)($project['title'] ?? ''),
                'project_number' => $this->projectNumber($organizationId, $project),
                'project_public_id' => (string)($project['public_id'] ?? ''),
                'link' => $link,
            ], (array)$settings['format'], (string)($payload['event_label'] ?? 'Проект изменён'), $link);
            return $formatted['text'];
        }
        return null;
    }

    private function taskContext(int $organizationId, array $task, array $actor): array
    {
        $projectPublicId = (string)($task['project_public_id'] ?? '');
        $projectVisible = false;
        $projectNumber = '';
        $projectTitle = '';
        if ($projectPublicId !== '') {
            $project = $this->container->get('service.project')->get($projectPublicId, $actor);
            if ($project !== null) {
                $projectVisible = true;
                $projectNumber = $this->projectNumber($organizationId, $project);
                $projectTitle = (string)($project['title'] ?? '');
            }
        }
        // A direct client on the task is authoritative. When it exists but is
        // not readable for the recipient, fall back to no client line at all:
        // substituting the project client would disclose a different company.
        $directClientSet = trim((string)($task['task_client_public_id'] ?? '')) !== '';
        if (!$directClientSet) {
            // The joined title/id is NULL for a hidden or missing counterparty;
            // the stored reference still proves the task has its own client.
            $rawClient = $this->pdo->prepare('SELECT client_public_id FROM tasks
                WHERE public_id = :public AND organization_id = :org LIMIT 1');
            $rawClient->execute(['public' => (string)($task['public_id'] ?? ''), 'org' => $organizationId]);
            $directClientSet = trim((string)($rawClient->fetchColumn() ?: '')) !== '';
        }
        $clientTitle = '';
        if ($directClientSet) {
            $clientTitle = trim((string)($task['task_client_title'] ?? ''));
        } elseif ($projectVisible && trim((string)($task['client_public_id'] ?? '')) !== '') {
            $clientTitle = (string)($task['client_title'] ?? '');
        }
        $statusTitle = '';
        try {
            $projectDbId = isset($task['project_id']) && $task['project_id'] !== null ? (int)$task['project_id'] : 0;
            $status = $this->pdo->prepare('SELECT title FROM statuses WHERE scope = :scope AND code = :code
                AND (organization_id = :org OR organization_id IS NULL) AND is_active = 1
                AND (project_id IS NULL OR project_id = :project)
                ORDER BY (project_id = :project_order) DESC, organization_id DESC, id DESC LIMIT 1');
            $status->execute([
                'scope' => 'task',
                'code' => (string)($task['status_code'] ?? ''),
                'org' => $organizationId,
                'project' => $projectDbId,
                'project_order' => $projectDbId,
            ]);
            $statusTitle = (string)($status->fetchColumn() ?: '');
        } catch (\Throwable) {
        }
        return [
            'task_key' => $task['task_key'] ?? null,
            'task_public_id' => (string)$task['public_id'],
            'title' => (string)$task['title'],
            'client_title' => $clientTitle,
            'client_visible' => $clientTitle !== '',
            'project_title' => $projectTitle,
            'project_number' => $projectNumber,
            'project_public_id' => $projectPublicId,
            'project_visible' => $projectVisible,
            'status_title' => $statusTitle,
        ];
    }

    private function projectNumber(int $organizationId, array $project): string
    {
        $prefix = trim((string)($project['task_key_prefix'] ?? ''));
        if ($prefix !== '') {
            return $prefix;
        }
        return (string)($project['public_id'] ?? '');
    }

    public function taskLink(string $taskPublicId): ?string
    {
        $base = $this->publicBase();
        if ($base === null) {
            return null;
        }
        return $base . '/web/index.php?route=task-detail&task_public_id=' . rawurlencode($taskPublicId);
    }

    public function projectLink(string $projectPublicId): ?string
    {
        $base = $this->publicBase();
        if ($base === null) {
            return null;
        }
        return $base . '/web/index.php?route=project-detail&project_public_id=' . rawurlencode($projectPublicId);
    }

    private function publicBase(): ?string
    {
        $base = rtrim(trim((string)(getenv('CRM_PUBLIC_URL') ?: '')), '/');
        if ($base === '' || !ProfileRegistry::isAllowedHttpsOrigin($base)) {
            return null;
        }
        return $base;
    }

    private function loadProject(int $organizationId, string $publicId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT public_id, title, manager_user_id, created_by_user_id, team_public_id, status_code,
                task_key_prefix, archived_at FROM projects WHERE organization_id = :org AND public_id = :public LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'public' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function loadTeam(int $organizationId, string $teamPublicId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT manager_user_id, member_user_ids FROM teams WHERE public_id = :public AND organization_id = :org LIMIT 1');
        $stmt->execute(['public' => $teamPublicId, 'org' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function projectStatusCode(int $organizationId, string $projectPublicId): ?string
    {
        $project = $this->loadProject($organizationId, $projectPublicId);
        return $project !== null ? (string)$project['status_code'] : null;
    }

    private function pauseBinding(int $organizationId, int $bindingId): void
    {
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_user_bindings SET active = 0, revision = revision + 1, updated_at = :now
            WHERE organization_id = :org AND id = :id');
        $stmt->execute(['now' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId, 'id' => $bindingId]);
    }

    private function connectUserId(int $organizationId, int $userId): string
    {
        $binding = $this->bindings->getByUser($organizationId, $userId);
        return $binding !== null ? (string)$binding['connect_user_id'] : '';
    }

    private function filterSelf(array $reasons, array $settings, int $actorId, int $recipientId): array
    {
        if ($actorId !== $recipientId || $actorId <= 0) {
            return $reasons;
        }
        $out = [];
        foreach ($reasons as $reason) {
            if ($this->selfFiltered($settings, $reason, $actorId, $recipientId)) {
                continue;
            }
            $out[] = $reason;
        }
        return $out;
    }

    private function selfFiltered(array $settings, string $reason, int $actorId, int $recipientId): bool
    {
        if ($actorId !== $recipientId || $actorId <= 0) {
            return false;
        }
        $skip = (array)($settings['skip_self'] ?? []);
        return match ($reason) {
            'create' => !empty($skip['create']),
            'assign' => !empty($skip['assign']),
            'status', 'fields' => !empty($skip['change']),
            // A comment authored by the assignee is always skipped elsewhere.
            default => false,
        };
    }

    private function updateLabel(bool $assignment, bool $status, array $fields): string
    {
        if ($assignment) {
            return 'Изменён исполнитель задачи';
        }
        if ($status) {
            return 'Изменён статус задачи';
        }
        if ($fields !== []) {
            return 'Задача изменена';
        }
        return 'Задача изменена';
    }

    /** One bounded manual/cron port for the whole module. */
    public function run(int $organizationId, int $maxItems = 20): array
    {
        $facts = $this->transferFacts($organizationId, $maxItems);
        $sent = $this->sendBatch($organizationId, $maxItems);
        if ((int)($sent['processed'] ?? 0) > 0) {
            $this->journal()->debug('worker.run', 'Завершён цикл обработки очереди', [
                'facts_transferred' => (int)($facts['transferred'] ?? 0),
                'processed' => (int)($sent['processed'] ?? 0),
                'sent' => (int)($sent['sent'] ?? 0),
                'retried' => (int)($sent['retried'] ?? 0),
                'failed' => (int)($sent['failed'] ?? 0),
                'suppressed' => (int)($sent['suppressed'] ?? 0),
            ], $organizationId);
        }
        return ['facts' => $facts, 'delivery' => $sent];
    }
}
