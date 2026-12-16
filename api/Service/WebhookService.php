<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Container;
use Api\System\Library\Connector\ConnectorCredentialStore;
use Module\Crm\OneCConnect\Config\ProfileRegistry;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\DialogRepository;
use Module\Crm\OneCConnect\Repository\InboxRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use PDO;

/**
 * Inbound webhook front for 1C-Connect.
 *
 * Order is deliberate: authenticate the handle and Bearer, validate the
 * envelope, deduplicate by (org, instance, line, message_id), and only then
 * touch dialog state. A duplicate never resends a chat reply or creates a
 * second task. The HTTP response never waits for a task's outbound hook.
 */
final class WebhookService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Container $container,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly InboxRepository $inbox,
        private readonly DialogRepository $dialogs,
        private readonly MenuRepository $menus,
        private readonly Crypto $crypto,
        private readonly ActorFactory $actors,
        private readonly ?\Module\Crm\OneCConnect\Http\TransportInterface $transport = null,
        private readonly ?FileImportService $fileImport = null,
        private readonly ?ModuleLogService $log = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:array<string,mixed>,retry_after?:int}
     */
    public function handle(string $handle, string $method, array $headers, string $rawBody, string $contentType, bool $bodyTooLarge): array
    {
        if (strtoupper($method) !== 'POST') {
            $this->journal()->debug('webhook.rejected', 'Webhook отклонён', ['reason' => 'method_not_allowed']);
            return $this->response(405, ['error' => 'method_not_allowed']);
        }
        if ($bodyTooLarge || strlen($rawBody) > 262144) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'payload_too_large']);
            return $this->response(413, ['error' => 'payload_too_large']);
        }
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0] ?? ''));
        if ($mediaType !== 'application/json') {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'unsupported_media_type']);
            return $this->response(415, ['error' => 'unsupported_media_type']);
        }
        $contentEncoding = strtolower(trim($this->headerValue($headers, 'content-encoding')));
        if ($contentEncoding !== '' && $contentEncoding !== 'identity') {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'unsupported_content_encoding']);
            return $this->response(415, ['error' => 'unsupported_media_type']);
        }
        if (preg_match('/^[a-f0-9]{32}$/', $handle) !== 1) {
            $this->journal()->warning('webhook.unauthorized', 'Webhook отклонён: неверный адрес');
            return $this->unauthorized();
        }
        $menu = $this->menus->getByHandle($handle);
        if ($menu === null) {
            $this->journal()->warning('webhook.unauthorized', 'Webhook отклонён: адрес не найден');
            return $this->unauthorized();
        }
        $organizationId = (int)$menu['organization_id'];
        $config = $this->configs->get($organizationId);
        if ($config === null || (string)($config['line_id'] ?? '') === '') {
            $this->journal()->warning('webhook.unauthorized', 'Webhook отклонён: подключение не настроено', [], $organizationId);
            return $this->unauthorized();
        }
        $profile = ProfileRegistry::fromConfig($config);
        $config['capabilities'] = $profile['capabilities'] ?? [];

        $token = $this->bearer($headers);
        if ($token === null) {
            $this->journal()->warning('webhook.unauthorized', 'Webhook отклонён: нет токена', [], $organizationId);
            return $this->unauthorized();
        }
        $digest = hash('sha256', $token);
        $valid = false;
        if (!empty($menu['current_digest']) && hash_equals((string)$menu['current_digest'], $digest)) {
            $valid = true;
        } elseif (!empty($menu['previous_digest']) && !empty($menu['rotate_until'])
            && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$menu['rotate_until']) > time()
            && hash_equals((string)$menu['previous_digest'], $digest)) {
            $valid = true;
        }
        if (!$valid || (string)$menu['subscription_state'] === 'disabled') {
            $this->journal()->warning('webhook.unauthorized', 'Webhook отклонён: неверный токен или подписка отключена', [
                'subscription_state' => (string)$menu['subscription_state'],
            ], $organizationId);
            return $this->unauthorized();
        }

        $decoded = json_decode($rawBody, true, 16);
        if (!is_array($decoded) || array_is_list($decoded)) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'invalid_json'], $organizationId);
            return $this->response(400, ['error' => 'invalid_json']);
        }
        $eventType = (string)($decoded['event_type'] ?? '');
        $eventSource = (string)($decoded['event_source'] ?? '');
        if ($eventType !== 'line' || $eventSource !== 'bot') {
            $this->journal()->debug('webhook.ignored', 'Webhook пропущен', ['reason' => 'event'], $organizationId);
            return $this->response(200, ['ok' => true, 'ignored' => 'event']);
        }
        $messageId = strtolower(trim((string)($decoded['message_id'] ?? '')));
        $lineId = strtolower(trim((string)($decoded['line_id'] ?? '')));
        if (!$this->isUuid($messageId) || !$this->isUuid($lineId)) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'invalid_envelope'], $organizationId);
            return $this->response(400, ['error' => 'invalid_envelope']);
        }
        if (!hash_equals(strtolower((string)$config['line_id']), $lineId)) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён: линия не совпадает', [], $organizationId);
            return $this->response(403, ['error' => 'line_mismatch']);
        }

        $userId = strtolower(trim((string)($decoded['user_id'] ?? '')));
        $authorId = strtolower(trim((string)($decoded['author_id'] ?? '')));
        $treatmentId = strtolower(trim((string)($decoded['treatment_id'] ?? '')));
        if ($userId !== '' && !$this->isUuid($userId)) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'invalid_user'], $organizationId);
            return $this->response(400, ['error' => 'invalid_user']);
        }
        if ($authorId !== '' && !$this->isUuid($authorId)) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'invalid_author'], $organizationId);
            return $this->response(400, ['error' => 'invalid_author']);
        }
        if ($treatmentId !== '' && !$this->isUuid($treatmentId)) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'invalid_treatment'], $organizationId);
            return $this->response(400, ['error' => 'invalid_treatment']);
        }
        $messageType = (int)($decoded['message_type'] ?? 0);
        $knownTypes = array_merge([1, 20, 21, 70, 200], range(80, 93));
        if (!in_array($messageType, $knownTypes, true)) {
            $this->journal()->debug('webhook.ignored', 'Webhook пропущен', ['reason' => 'message_type', 'message_type' => $messageType], $organizationId);
            return $this->response(200, ['ok' => true, 'ignored' => 'message_type']);
        }
        $text = is_string($decoded['text'] ?? null) ? (string)$decoded['text'] : '';
        $file = is_array($decoded['file'] ?? null) ? $decoded['file'] : null;
        $messageTime = $this->normalizeTime((string)($decoded['message_time'] ?? ''));
        if ($messageTime === null) {
            $this->journal()->warning('webhook.rejected', 'Webhook отклонён', ['reason' => 'invalid_time'], $organizationId);
            return $this->response(400, ['error' => 'invalid_time']);
        }
        $eventTs = (new \DateTimeImmutable($messageTime, new \DateTimeZone('UTC')))->getTimestamp();
        if ($eventTs < time() - 300 && !in_array($messageType, [80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 90, 91, 92, 93, 200], true)) {
            $this->journal()->debug('webhook.ignored', 'Webhook пропущен', ['reason' => 'stale'], $organizationId);
            return $this->response(200, ['ok' => true, 'ignored' => 'stale']);
        }
        if ($eventTs > time() + 60) {
            $this->journal()->debug('webhook.ignored', 'Webhook пропущен', ['reason' => 'future'], $organizationId);
            return $this->response(200, ['ok' => true, 'ignored' => 'future']);
        }

        $botAuthor = strtolower((string)($config['bot_author_id'] ?? ''));
        $authorIsUser = $authorId !== '' && $authorId !== $botAuthor && $authorId !== $lineId && $authorId === $userId;
        if (!in_array($messageType, [80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 90, 91, 92, 93, 200, 20, 21], true)
            && !$authorIsUser) {
            // Echo of the bot, a specialist or a system broadcast: accept and
            // do nothing. No file, no state change and no reply.
            $this->journal()->debug('webhook.ignored', 'Webhook пропущен', ['reason' => 'author', 'message_type' => $messageType], $organizationId);
            return $this->response(200, ['ok' => true, 'ignored' => 'author']);
        }
        $canonical = [
            $eventType,
            $eventSource,
            $lineId,
            $userId !== '' ? $userId : null,
            $treatmentId !== '' ? $treatmentId : null,
            $authorId !== '' ? $authorId : null,
            $messageId,
            $messageType,
            $messageTime,
            $text === '' ? null : str_replace(["\r\n", "\r"], "\n", $text),
            $file === null ? null : [
                (string)($file['file_id'] ?? ''),
                (string)($file['file_name'] ?? ''),
                (int)($file['file_size'] ?? 0),
                isset($file['comment']) ? (string)$file['comment'] : null,
                (string)($file['url'] ?? ''),
            ],
        ];
        $inputDigest = $this->crypto->digest($organizationId, $canonical);

        $binding = $userId !== '' ? $this->bindings->getActiveByConnectUser($organizationId, $userId) : null;
        $deadline = gmdate('Y-m-d H:i:s', time() + 25);
        $encrypted = $this->crypto->encrypt($organizationId, json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        $registration = $this->inbox->register($organizationId, [
            'instance_id' => (string)($config['instance_id'] ?? $config['profile_id']),
            'line_id' => $lineId,
            'message_id' => $messageId,
            'treatment_id' => $treatmentId !== '' ? $treatmentId : null,
            'connect_user_id' => $userId !== '' ? $userId : null,
            'author_id' => $authorId !== '' ? $authorId : null,
            'binding_id' => $binding !== null ? (int)$binding['id'] : null,
            'binding_revision' => $binding !== null ? (int)$binding['revision'] : null,
            'message_type' => $messageType,
            'message_time' => $messageTime,
            'digest' => $inputDigest,
            'digest_kid' => 'v1',
            'encrypted_input' => $encrypted,
            'state' => 'received',
            'response_deadline' => $deadline,
            'correlation_id' => null,
        ]);
        $inboxRow = null;
        if ($registration['status'] === 'duplicate') {
            $existingRow = $registration['row'];
            $state = is_array($existingRow) ? (string)($existingRow['state'] ?? '') : '';
            if ($state === 'failed' && is_array($existingRow)) {
                // The previous attempt rolled back before any effect. Claim
                // the same durable inbox row for one safe retry.
                $reclaim = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_inbox
                    SET state = 'processing', result_code = NULL, updated_at = :now
                    WHERE organization_id = :org AND id = :id AND state = 'failed'");
                $now = gmdate('Y-m-d H:i:s');
                $reclaim->execute(['now' => $now, 'org' => $organizationId, 'id' => (int)$existingRow['id']]);
                if ($reclaim->rowCount() === 1) {
                    $inboxRow = $existingRow;
                    $inboxRow['state'] = 'processing';
                }
            }
            if ($inboxRow === null) {
                $this->journal()->debug('webhook.duplicate', 'Повторное входящее сообщение пропущено', ['message_type' => $messageType], $organizationId);
                return $this->response(200, ['ok' => true, 'duplicate' => true]);
            }
        } elseif ($registration['status'] === 'conflict') {
            // The original row stays untouched; a conflicting replay has no effect.
            $this->journal()->warning('webhook.conflict', 'Входящее сообщение с тем же ID содержит другие данные', ['message_type' => $messageType], $organizationId);
            return $this->response(200, ['ok' => true, 'conflict' => true]);
        } else {
            $inboxRow = $registration['row'];
        }
        if (!is_array($inboxRow)) {
            return $this->response(503, ['error' => 'storage_unavailable']);
        }

        // Subscription lifecycle: only the verification pair may drive the test.
        $subscriptionState = (string)$menu['subscription_state'];
        if ($subscriptionState === 'verifying' && (string)($menu['verification_deadline'] ?? '') !== ''
            && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$menu['verification_deadline']) < time()) {
            $this->menus->update($organizationId, (int)$menu['revision'], [
                'subscription_state' => 'disabled',
                'current_digest' => null,
                'previous_digest' => null,
                'verification_binding_id' => null,
                'verification_deadline' => null,
                'test_replied_at' => null,
            ]);
            $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'verification_expired', null);
            $this->journal()->warning('subscription.expired', 'Срок проверки подписки истёк', [], $organizationId);
            return $this->response(200, ['ok' => true]);
        }
        if (in_array($subscriptionState, ['registering', 'verifying'], true)) {
            if ($subscriptionState === 'verifying' && $authorIsUser && $messageType === 1 && trim($text) === '1'
                && $binding !== null && (int)$binding['id'] === (int)($menu['verification_binding_id'] ?? 0)) {
                $sent = $this->reply($organizationId, $config, $userId, 'Тест получен. Завершите настройку в CRM.', null);
                if (!empty($sent['ok'])) {
                    $this->menus->update($organizationId, (int)$menu['revision'], [
                        'test_replied_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                    $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'applied', 'verification_test', null);
                    $this->journal()->info('webhook.verification_test', 'Получен тестовый ответ линии', [], $organizationId);
                    return $this->response(200, ['ok' => true]);
                }
                $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'verification_reply_failed', null);
                $this->journal()->warning('webhook.verification_reply_failed', 'Не удалось ответить на тестовое сообщение', [], $organizationId);
                return $this->response(200, ['ok' => true, 'delivery' => 'failed']);
            }
            if ($authorIsUser && in_array($messageType, [1, 70], true) && $subscriptionState === 'verifying') {
                $this->reply($organizationId, $config, $userId, 'Линия настраивается. Попробуйте позже.', null);
            }
            $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'subscription_not_active', null);
            return $this->response(200, ['ok' => true]);
        }
        if ($subscriptionState !== 'active') {
            $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'subscription_not_active', null);
            return $this->response(200, ['ok' => true]);
        }

        // Service lifecycle events close or pause their own dialog even when
        // the employee binding was already revoked. Commands (1/70) still need
        // an active verified binding and an active actor.
        $isServiceEvent = in_array($messageType, [80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 90, 91, 92, 93, 200, 20, 21], true);
        $actor = [];
        if (!$isServiceEvent) {
            if ($binding === null) {
                if ($authorIsUser && in_array($messageType, [1, 70], true)) {
                    $this->reply($organizationId, $config, $userId, 'Попросите администратора связать ваш профиль с 1С-Коннект. Затем напишите Меню.', null);
                }
                $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'binding_missing', null);
                return $this->response(200, ['ok' => true]);
            }
            $actor = $this->actors->forUser($organizationId, (int)$binding['user_id']);
            if ($actor === null) {
                if ($authorIsUser) {
                    $this->reply($organizationId, $config, $userId, 'Профиль сотрудника недоступен. Обратитесь к администратору.', null);
                }
                $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'actor_inactive', null);
                return $this->response(200, ['ok' => true]);
            }
        }

        $needsTreatment = in_array($messageType, [1, 70], true) && $authorIsUser;
        $needsDialog = $needsTreatment || (
            in_array($messageType, [80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 90, 91, 92, 93, 200], true)
            && $treatmentId !== '' && $userId !== ''
        );
        if ($needsTreatment && $treatmentId === '') {
            $this->reply($organizationId, $config, $userId, 'Откройте новое обращение в линии и выберите пункт меню.', null);
            $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'rejected', 'treatment_missing', null);
            return $this->response(200, ['ok' => true]);
        }

        $menuService = new MenuService(
            $this->pdo,
            $this->container,
            $this->configs,
            $this->bindings,
            $this->dialogs,
            $this->menus,
            $this->actors,
            $this->crypto,
            $this->fileImport
        );
        $reply = null;
        $keyboard = null;
        $result = 'ignored';
        try {
            $this->pdo->beginTransaction();
            $dialogId = 0;
            if ($needsDialog) {
                $dialog = $this->dialogs->lock(
                    $organizationId,
                    (string)($config['instance_id'] ?? $config['profile_id']),
                    $lineId,
                    $userId,
                    $treatmentId
                );
                $dialogId = (int)$dialog['id'];
                $this->dialogs->update($organizationId, $dialogId, ['last_message_time' => $messageTime]);
            }
            $event = [
                'message_type' => $messageType,
                'text' => $text,
                'file' => $file,
                'author_is_user' => $authorIsUser ? 1 : 0,
                'message_time' => $messageTime,
            ];
            $processed = $menuService->process(
                $organizationId,
                $config,
                $this->decode((string)($menu['commands'] ?? ''), (string)($menu['files'] ?? ''), (int)($menu['wait_minutes'] ?? 15)),
                $event,
                $inboxRow,
                $binding ?? [],
                is_array($actor) ? $actor : [],
                $dialogId
            );
            $reply = $processed['reply'];
            $keyboard = $processed['keyboard'];
            $result = $processed['result'];
            if (!empty($processed['rollback'])) {
                $this->pdo->rollBack();
                if ($dialogId > 0) {
                    $this->dialogs->update($organizationId, $dialogId, [
                        'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                        'encrypted_draft' => null,
                    ]);
                    $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'rollback');
                }
            } else {
                $this->pdo->commit();
            }
            $taskPublicId = (string)($processed['task_public_id'] ?? '');
            if ($taskPublicId !== '' && $this->fileImport !== null) {
                try {
                    $configForFiles = $config;
                    $configForFiles['files'] = (string)($menu['files'] ?? '{}');
                    $importResult = $this->fileImport->processForTask(
                        $organizationId,
                        $dialogId,
                        $taskPublicId,
                        (int)($binding['user_id'] ?? 0),
                        is_array($actor) ? $actor : [],
                        $configForFiles,
                        isset($processed['generation']) ? (int)$processed['generation'] : null
                    );
                    if ((int)$importResult['attached'] + (int)$importResult['failed'] > 0) {
                        $keyStmt = $this->pdo->prepare('SELECT task_key FROM tasks WHERE organization_id = :org AND public_id = :public LIMIT 1');
                        $keyStmt->execute(['org' => $organizationId, 'public' => $taskPublicId]);
                        $taskKey = (string)($keyStmt->fetchColumn() ?: $taskPublicId);
                        $summary = $this->fileImport->summaryText($taskKey, $importResult);
                        if ($summary !== '') {
                            $reply = trim((string)$reply . "\n" . $summary);
                        }
                    }
                } catch (\Throwable $fileError) {
                    // The task is already committed: never turn an attachment
                    // failure into a failed webhook that invites a duplicate.
                    $this->journal()->error('webhook.file_attach_failed', 'Не удалось обработать файлы после создания записи', [
                        'task_public_id' => $taskPublicId,
                        'exception' => get_class($fileError),
                    ], $organizationId);
                    $reply = trim((string)$reply . "\nФайлы не удалось прикрепить автоматически. Добавьте их в карточке задачи.");
                }
            }
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            try {
                $this->inbox->setState($organizationId, (int)$inboxRow['id'], 'failed', 'processing_failed', null);
            } catch (\Throwable) {
            }
            $this->configs->diagnose($organizationId, 'inbound', 'error', 0);
            $this->journal()->error('webhook.processing_failed', 'Не удалось обработать входящее сообщение', [
                'message_type' => $messageType,
                'exception' => get_class($e),
                'code' => mb_substr((string)$e->getCode(), 0, 40, 'UTF-8'),
            ], $organizationId);
            $fallbackDelivered = false;
            if ($userId !== '' && $authorIsUser && in_array($messageType, [1, 70], true)) {
                try {
                    $fallback = $this->reply($organizationId, $config, $userId, 'Не удалось обработать сообщение. Попробуйте ещё раз или напишите «Меню».', null);
                    $fallbackDelivered = !empty($fallback['ok']);
                } catch (\Throwable) {
                }
            }
            return $this->response(200, ['ok' => true, 'delivery' => $fallbackDelivered ? 'sent' : 'failed', 'error' => 'processing_failed']);
        }

        if ($reply === null && $userId !== '' && $authorIsUser && in_array($messageType, [1, 70], true)) {
            $reply = 'Сообщение получено. Напишите «Меню», чтобы выбрать действие.';
            $keyboard = null;
        }

        $deliveryFailed = false;
        if ($reply !== null && $userId !== '') {
            $delivery = $this->reply($organizationId, $config, $userId, $reply, $keyboard);
            $deliveryFailed = empty($delivery['ok']);
            if ($deliveryFailed && $keyboard !== null && !empty($delivery['keyboard_rejected'])) {
                // One documented fallback only for an explicit keyboard
                // rejection: the same text without a keyboard. Timeouts and
                // ambiguous responses are never retried automatically.
                $fallback = $this->reply($organizationId, $config, $userId, $reply . "\nКнопки недоступны. Отправьте 1, 2, «Завершить» или «Отмена» текстом.", null);
                $deliveryFailed = empty($fallback['ok']);
            }
        }
        $finalState = in_array($result, ['created'], true) ? 'applied' : ($result === 'ignore' || $result === 'not_user' ? 'rejected' : 'applied');
        $this->inbox->setState($organizationId, (int)$inboxRow['id'], $finalState, $result, null);
        $this->configs->diagnose($organizationId, 'chat_reply', $deliveryFailed ? 'failed' : 'sent', 0);
        $logContext = [
            'message_type' => $messageType,
            'result' => $result,
            'delivery' => $deliveryFailed ? 'failed' : 'sent',
        ];
        if ($deliveryFailed) {
            $this->journal()->warning('webhook.reply_failed', 'Ответ в чат не доставлен', $logContext, $organizationId);
        } else {
            $this->journal()->info('webhook.processed', 'Входящее сообщение обработано', $logContext, $organizationId);
        }
        return $this->response(200, ['ok' => true, 'delivery' => $deliveryFailed ? 'failed' : 'sent']);
    }

    private function decode(string $commandsJson, string $filesJson, int $waitMinutes): array
    {
        $defaults = ConfigService::menuDefaults();
        $commands = json_decode($commandsJson, true);
        $files = json_decode($filesJson, true);
        return [
            'commands' => is_array($commands) ? $commands : $defaults['commands'],
            'files' => is_array($files) ? $files : $defaults['files'],
            'wait_minutes' => $waitMinutes > 0 ? $waitMinutes : $defaults['wait_minutes'],
            'revision' => 0,
        ];
    }

    /** @return array{ok:bool,keyboard_rejected:bool,status:int} */
    private function reply(int $organizationId, array $config, string $userId, string $text, ?array $keyboard): array
    {
        $password = (new ConnectorCredentialStore($this->pdo))->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        if ($password === null) {
            return ['ok' => false, 'keyboard_rejected' => false, 'status' => 0];
        }
        try {
            $client = ConnectApiClient::fromConfig(array_merge($config, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo), 'chat');
            $last = ['ok' => false, 'keyboard_rejected' => false, 'status' => 0];
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $response = $client->reply((string)$config['line_id'], $userId, (string)$config['bot_author_id'], $text, $keyboard);
                $body = strtolower((string)$response->body);
                $keyboardRejected = $keyboard !== null && !$response->isSuccess()
                    && (in_array($response->status, [400, 422], true)
                        || str_contains($body, 'keyboard') || str_contains($body, 'button')
                        || str_contains($body, 'клавиатур') || str_contains($body, 'кнопк'));
                $last = ['ok' => $response->isSuccess(), 'keyboard_rejected' => $keyboardRejected, 'status' => $response->status];
                if ($last['ok'] || $keyboardRejected) {
                    return $last;
                }
                if ($attempt < 2 && ($response->status === 0 || $response->status >= 500)) {
                    usleep(150000);
                    continue;
                }
                return $last;
            }
            return $last;
        } catch (ConnectApiException) {
            return ['ok' => false, 'keyboard_rejected' => false, 'status' => 0];
        }
    }

    /** @param array<string,string> $headers */
    /** @param array<string,string> $headers */
    private function headerValue(array $headers, string $name): string
    {
        $needle = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower((string)$key) === $needle) {
                return is_array($value) ? (string)($value[0] ?? '') : (string)$value;
            }
        }
        return '';
    }

    private function bearer(array $headers): ?string
    {
        $value = '';
        foreach ($headers as $name => $headerValue) {
            if (strtolower((string)$name) === 'authorization') {
                $value = is_array($headerValue) ? (string)($headerValue[0] ?? '') : (string)$headerValue;
                break;
            }
        }
        if (preg_match('/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)$/i', trim($value), $m) !== 1) {
            return null;
        }
        return strlen($m[1]) >= 32 ? $m[1] : null;
    }

    private function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $value) === 1
            && $value !== '00000000-0000-0000-0000-000000000000';
    }

    private function normalizeTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function unauthorized(): array
    {
        return $this->response(401, ['error' => 'unauthorized']);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function response(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
