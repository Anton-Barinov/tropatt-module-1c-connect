<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Container;
use Api\System\Library\Security\ActorPermission;
use Api\System\Library\Support\TaskStatusSemantics;
use Module\Crm\OneCConnect\Contract\IncomingMessage;
use Module\Crm\OneCConnect\Contract\IncomingMessageHandlerInterface;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\DialogRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use PDO;

/**
 * Dialog state machine for the 1C-Connect digital menu.
 *
 * Every transition is committed by the caller before the chat reply is sent;
 * the reply itself is produced as data so a delivery failure cannot roll back
 * a task that was already created.
 */
final class MenuService
{
    private const MENU_NEW = ['id' => '1', 'text' => 'Задача'];
    private const MENU_FINISH = ['id' => '2', 'text' => 'Работа'];
    private const MENU_TEXT = 'Что хотите записать? Выберите пункт или отправьте 1 — Задача, 2 — Работа.';

    public function __construct(
        private readonly PDO $pdo,
        private readonly Container $container,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly DialogRepository $dialogs,
        private readonly MenuRepository $menus,
        private readonly ActorFactory $actors,
        private readonly Crypto $crypto,
        private readonly ?FileImportService $fileImport = null,
        private readonly ?ModuleLogService $log = null,
        private readonly ?IncomingMessageHandlerInterface $incomingHandler = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    /**
     * @return array{reply:?string,keyboard:?array,state:string,result:string}
     */
    public function process(
        int $organizationId,
        array $config,
        array $menu,
        array $event,
        array $inbox,
        array $binding,
        array $actor,
        int $dialogId
    ): array {
        $now = time();
        $state = (string)$inbox['state'];
        $messageType = (int)$event['message_type'];
        $text = $this->normalizeText((string)($event['text'] ?? ''));
        $isSystem = $messageType >= 80 && $messageType !== 200;

        $dialog = $this->getDialog($organizationId, $dialogId);
        if ($dialog === null) {
            return ['reply' => null, 'keyboard' => null, 'state' => 'closed', 'result' => 'dialog_missing'];
        }
        $dialogState = (string)$dialog['state'];
        $step = (string)($dialog['step'] ?? 'none');

        // Service events first: only explicit close events close the dialog.
        if (in_array($messageType, [80, 81, 83, 84, 85, 86, 87, 88, 89], true)) {
            return ['reply' => null, 'keyboard' => null, 'state' => $dialogState, 'result' => $messageType === 80 ? 'assigned' : 'transferred'];
        }
        if (in_array($messageType, [82, 90, 91, 92, 93], true)) {
            $this->closeDialog($organizationId, $dialogId, ['state' => 'closed', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null]);
            return ['reply' => null, 'keyboard' => null, 'state' => 'closed', 'result' => 'closed_by_provider'];
        }
        if ($messageType === 200) {
            $this->dialogs->update($organizationId, $dialogId, [
                'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                'encrypted_draft' => null,
            ]);
            $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'returned_to_bot');
            return ['reply' => null, 'keyboard' => null, 'state' => 'idle', 'result' => 'returned_to_bot'];
        }
        if (in_array($messageType, [20, 21], true)) {
            return ['reply' => null, 'keyboard' => null, 'state' => $dialogState, 'result' => 'call_event'];
        }

        // Only a confirmed user consumer may issue a command.
        if ((int)$event['author_is_user'] !== 1) {
            return ['reply' => null, 'keyboard' => null, 'state' => $dialogState, 'result' => 'not_user'];
        }

        if ($dialogState === 'closed') {
            return $this->showMenu($organizationId, $dialogId, $dialogState, $step, $menu);
        }

        if ($dialogState === 'collecting' && !empty($dialog['collecting_until'])
            && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$dialog['collecting_until']) <= $now) {
            $this->dialogs->update($organizationId, $dialogId, [
                'state' => 'idle', 'step' => 'none', 'collecting_until' => null,
            ]);
            $dialog['state'] = 'idle';
            $dialog['collecting_until'] = null;
            $dialogState = 'idle';
        }
        $commands = (array)($menu['commands'] ?? []);
        $newEnabled = !empty($commands['new']['enabled']);
        $finishEnabled = !empty($commands['finish']['enabled']);
        $waitSeconds = max(300, min(3600, ((int)($menu['wait_minutes'] ?? 15)) * 60));

        // Expired waiting: command selection still works, free text/file do not.
        $expiredWaiting = false;
        if (!in_array($step, ['body', 'draft', 'minutes', 'review'], true)
            && in_array($dialogState, ['waiting_new', 'waiting_finish'], true)
            && !empty($dialog['expires_at']) && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$dialog['expires_at']) <= $now) {
            $dialogState = 'idle';
            $step = 'none';
            $expiredWaiting = true;
            $this->dialogs->update($organizationId, $dialogId, [
                'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'encrypted_draft' => null,
            ]);
            $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'waiting_expired');
        }
        $eventFile = is_array($event['file'] ?? null) ? $event['file'] : null;
        $hasFile = $messageType === 70 || $eventFile !== null;
        $caption = '';
        if ($eventFile !== null) {
            $rawCaption = $text !== '' ? $text : (string)($eventFile['comment'] ?? '');
            $caption = $this->normalizeText($rawCaption);
        }
        $combineCaptionWithFile = $eventFile !== null
            && $caption !== ''
            && in_array($dialogState, ['waiting_new', 'waiting_finish'], true)
            && in_array($step, ['text', 'title', 'body', 'draft'], true);
        if ($hasFile) {
            if ($expiredWaiting) {
                return [
                    'reply' => 'Время ожидания истекло. Выберите 1 или 2.',
                    'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled),
                    'state' => 'idle',
                    'result' => 'waiting_expired',
                ];
            }
            if (!$combineCaptionWithFile) {
                return $this->handleFile($organizationId, $config, $menu, $event, $binding, $dialog, $dialogState, $step, (int)($inbox['id'] ?? 0), $actor);
            }
            // A message may carry a file together with its caption/comment.
            // Reserve the file for the current attempt and then apply the
            // caption through the normal text workflow so the task is
            // created once and the reserved file is attached after commit.
            $configForFiles = $config;
            $configForFiles['files'] = json_encode((array)($menu['files'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $availability = $this->fileImport?->availability($organizationId, $configForFiles);
            if ($this->fileImport === null || empty($availability['available'])) {
                return ['reply' => 'Файл получил, но прикрепление файлов пока недоступно. Напишите текст задачи — файл можно добавить в карточке CRM.', 'keyboard' => [[['text' => 'Отмена']]], 'state' => $dialogState, 'result' => 'file_unsupported_waiting'];
            }
            $reservation = $this->fileImport->reserve(
                $organizationId,
                (int)$dialog['id'],
                (int)$dialog['generation'],
                $eventFile,
                null,
                (int)($inbox['id'] ?? 0),
                $configForFiles
            );
            if (empty($reservation['ok'])) {
                $reason = (string)($reservation['error'] ?? 'file_rejected');
                $message = match ($reason) {
                    'file_too_large' => 'Файл превышает допустимый размер. Пришлите уменьшенную копию или напишите текст без файла.',
                    'file_count_exceeded' => 'Достигнут предел числа файлов в этой попытке. Напишите текст без нового файла или добавьте его в карточке.',
                    'file_budget_exceeded' => 'Исчерпан общий лимит вложений. Напишите текст без файла или добавьте его в карточке.',
                    'file_url_rejected' => 'Ссылка на файл не соответствует проверенному файловому узлу. Пришлите другой файл или напишите текст без файла.',
                    'file_type_forbidden', 'file_type_unverified' => 'Такой тип файла не принимается. Пришлите другой файл или напишите текст без файла.',
                    default => 'Файл не принят. Пришлите другой файл или напишите текст без файла.',
                };
                return ['reply' => $message, 'keyboard' => [[['text' => 'Отмена']]], 'state' => $dialogState, 'result' => 'file_rejected'];
            }
            // Continue as a text message with the caption.
            $text = $caption;
            $messageType = 1;
            $event['message_type'] = 1;
            $event['text'] = $caption;
            $event['file'] = null;
        }
        if ($messageType !== 1) {
            return ['reply' => null, 'keyboard' => null, 'state' => $dialogState, 'result' => 'unsupported_type'];
        }

        $waitingMode = in_array($dialogState, ['waiting_new', 'waiting_finish'], true);
        $mode = $dialogState === 'waiting_new' ? 'new' : ($dialogState === 'waiting_finish' ? 'finish' : '');
        $profile = $mode !== '' ? (array)($commands[$mode] ?? []) : [];
        if ($waitingMode && $step === 'draft') {
            if (empty($profile['enabled'])) {
                return $this->showMenu($organizationId, $dialogId, $dialogState, $step, $menu);
            }
            return $this->handleDraftMessage($organizationId, $config, $menu, $binding, $actor, $dialog, $mode, $profile, $text, $newEnabled, $finishEnabled);
        }
        if ($waitingMode && $step === 'text' && $this->matchFinishCommand($this->normalizedCommand($text))) {
            return ['reply' => $this->finishNeedsContentReply($mode), 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'finish_needs_content'];
        }

        $selection = $this->matchSelection($text, $newEnabled, $finishEnabled);
        if ($selection === 'menu') {
            return $this->showMenu($organizationId, $dialogId, $dialogState, $step, $menu);
        }
        if ($selection === 'cancel') {
            if ($dialogState === 'creating') {
                return ['reply' => 'Создание уже началось. Дождитесь результата.', 'keyboard' => null, 'state' => $dialogState, 'result' => 'creating'];
            }
            $this->dialogs->update($organizationId, $dialogId, [
                'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                'encrypted_draft' => null,
            ]);
            $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'cancelled');
            return $this->cancelledReply($newEnabled, $finishEnabled);
        }
        if ($selection === 'new' || $selection === 'finish') {
            $mode = $selection;
            $targetState = $mode === 'new' ? 'waiting_new' : 'waiting_finish';
            $same = $dialogState === $targetState;
            $timeMode = $mode === 'finish' ? (string)($commands[$mode]['time_mode'] ?? 'off') : 'off';
            if ($mode === 'finish' && $timeMode === 'required' && !$this->worklogAvailableForFinish($actor)) {
                $this->dialogs->update($organizationId, $dialogId, [
                    'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                    'encrypted_draft' => null,
                ]);
                $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'time_unavailable');
                return [
                    'reply' => $this->worklogUnavailableReply(true),
                    'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled),
                    'state' => 'idle',
                    'result' => 'time_unavailable',
                ];
            }
            $resetFiles = false;
            if ($dialogState === 'collecting' || !$same) {
                $cancelled = $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'mode_changed') ?? 0;
                $resetFiles = $cancelled > 0 && $dialogState === 'collecting';
            }
            $generation = (int)$dialog['generation'] + ($same ? 0 : 1);
            $expires = $same && !empty($dialog['expires_at']) && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$dialog['expires_at']) > $now
                ? (string)$dialog['expires_at']
                : gmdate('Y-m-d H:i:s', $now + $waitSeconds);
            $projectProfile = (array)($commands[$mode]['project'] ?? []);
            $projectMode = (string)($projectProfile['mode'] ?? 'none');
            $allowNone = (bool)($projectProfile['allow_none'] ?? true);
            $allowedIds = isset($projectProfile['allowed_ids']) && is_array($projectProfile['allowed_ids'])
                ? array_values(array_map('strval', $projectProfile['allowed_ids']))
                : null;
            $projectDraft = ['mode' => $mode];
            $step = 'text';
            $reply = $this->selectionPrompt($mode);
            $askProject = $projectMode === 'ask';
            $projectLabel = '';
            if ($projectMode === 'personal') {
                $resolved = $this->resolvePersonalProject($organizationId, (int)($binding['id'] ?? 0), $mode, $actor, $allowNone, $allowedIds);
                if ($resolved['status'] === 'project') {
                    $projectDraft['project_public_id'] = $resolved['project_public_id'];
                    $projectLabel = $resolved['title'] !== '' ? $resolved['title'] : $resolved['project_public_id'];
                } elseif ($resolved['status'] === 'none') {
                    $projectDraft['project_public_id'] = null;
                } else {
                    $askProject = true;
                }
            }
            if ($askProject) {
                $allProjects = $this->allProjectOptions($organizationId, $actor, $allowedIds);
                $options = $this->paginateChoices($allProjects, 0, '', 'П', $allowNone);
                if ($options === []) {
                    $this->dialogs->update($organizationId, $dialogId, ['state' => 'idle', 'step' => 'none']);
                    return [
                        'reply' => 'Нет доступных проектов. Обратитесь к администратору или создайте запись без проекта.',
                        'keyboard' => [[['text' => 'Отмена']]],
                        'state' => 'idle',
                        'result' => 'project_options_empty',
                    ];
                }
                $projectDraft['project_all'] = $allProjects;
                $projectDraft['project_page'] = 0;
                $projectDraft['project_query'] = '';
                $projectDraft['project_options'] = $options;
                $step = 'project';
                $reply = $this->choicePrompt('project', $allProjects, $options, 0, '', $allowNone);
            } elseif ((string)($commands[$mode]['assignee']['mode'] ?? 'self') === 'ask') {
                $allAssignees = $this->allAssigneeOptions($organizationId);
                $assignees = $this->paginateChoices($allAssignees, 0, '', 'И', false);
                if ($assignees === []) {
                    $this->dialogs->update($organizationId, $dialogId, ['state' => 'idle', 'step' => 'none']);
                    return ['reply' => 'Нет доступных исполнителей. Обратитесь к администратору.', 'keyboard' => [[['text' => 'Отмена']]], 'state' => 'idle', 'result' => 'assignee_options_empty'];
                }
                $projectDraft['assignee_all'] = $allAssignees;
                $projectDraft['assignee_page'] = 0;
                $projectDraft['assignee_query'] = '';
                $projectDraft['assignee_options'] = $assignees;
                $step = 'assignee';
                $reply = $this->choicePrompt('assignee', $allAssignees, $assignees, 0, '', false);
            } elseif ($projectLabel !== '') {
                $reply = 'Проект: ' . $projectLabel . "\n" . $reply;
            }
            if ($resetFiles) {
                $reply .= "\nНепривязанные файлы сброшены.";
            }
            $this->dialogs->update($organizationId, $dialogId, [
                'generation' => $generation,
                'state' => $targetState,
                'step' => $step,
                'step_revision' => (int)($dialog['step_revision'] ?? 0) + 1,
                'encrypted_draft' => in_array($step, ['project', 'assignee'], true) || array_key_exists('project_public_id', $projectDraft)
                    ? $this->crypto->encrypt($organizationId, json_encode($projectDraft, JSON_UNESCAPED_UNICODE))
                    : null,
                'expires_at' => $expires,
                'collecting_until' => null,
                'task_public_id' => null,
                'menu_revision' => (int)($menu['revision'] ?? 0),
            ]);
            return ['reply' => $reply, 'keyboard' => $this->draftKeyboard(), 'state' => $targetState, 'result' => $step === 'project' ? 'awaiting_project' : ($step === 'assignee' ? 'awaiting_assignee' : 'mode_selected')];
        }

        // A disabled command typed directly must not become task text.
        if (in_array($dialogState, ['waiting_new', 'waiting_finish'], true)) {
            $rawCommand = $this->normalizedCommand($text);
            $isDisabledNew = !$newEnabled && in_array($rawCommand, ['1', 'задача'], true);
            $isDisabledFinish = !$finishEnabled && in_array($rawCommand, ['2', 'работа'], true);
            if ($isDisabledNew || $isDisabledFinish) {
                $available = [];
                if ($newEnabled) $available[] = '1 — Задача';
                if ($finishEnabled) $available[] = '2 — Работа';
                $reply = $available === []
                    ? 'Запись задач через чат отключена администратором.'
                    : 'Эта команда отключена. Доступно: ' . implode(', ', $available) . '.';
                return [
                    'reply' => $reply,
                    'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled),
                    'state' => $dialogState,
                    'result' => 'command_disabled',
                ];
            }
        }

        if ($dialogState === 'creating') {
            return ['reply' => 'Создание уже началось. Дождитесь результата.', 'keyboard' => null, 'state' => 'creating', 'result' => 'creating'];
        }
        if ($dialogState === 'collecting') {
            if (!empty($dialog['collecting_until']) && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$dialog['collecting_until']) > $now) {
                return ['reply' => 'Для новой записи выберите 1 или 2. Файлы для созданной задачи добавляйте в карточке.', 'keyboard' => null, 'state' => 'collecting', 'result' => 'window_open'];
            }
            $this->dialogs->update($organizationId, $dialogId, ['state' => 'idle', 'step' => 'none']);
            $dialogState = 'idle';
        }

        if ($dialogState === 'idle') {
            if ($text === '') {
                return $this->showMenu($organizationId, $dialogId, 'idle', 'none', $menu);
            }
            if ($expiredWaiting) {
                return [
                    'reply' => 'Время ожидания истекло. Выберите 1 или 2.',
                    'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled),
                    'state' => 'idle',
                    'result' => 'waiting_expired',
                ];
            }
            $handler = $this->incomingHandler;
            if ($handler === null) {
                try {
                    $key = \Module\Crm\OneCConnect\Contract\IncomingMessageHandlerInterface::CONTAINER_KEY;
                    if ($this->container->has($key)) {
                        $candidate = $this->container->get($key);
                        if ($candidate instanceof IncomingMessageHandlerInterface) {
                            $handler = $candidate;
                        }
                    }
                } catch (\Throwable) {
                    $handler = null;
                }
            }
            $handler ??= new DefaultIncomingMessageHandler();
            $hint = $handler->handle(new IncomingMessage(
                $organizationId,
                $actor,
                (string)($actor['locale'] ?? 'ru-ru'),
                (string)($inbox['correlation_id'] ?? ''),
                $text,
                25.0
            ));
            if ($hint !== null && trim($hint) !== '') {
                if (!$newEnabled && !$finishEnabled) {
                    $hint = 'Запись задач через чат отключена администратором.';
                }
                $this->dialogs->update($organizationId, $dialogId, [
                    'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                    'encrypted_draft' => null,
                ]);
                $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'menu');
                return [
                    'reply' => $hint,
                    'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled),
                    'state' => 'idle',
                    'result' => 'message_handler',
                ];
            }
            return $this->showMenu($organizationId, $dialogId, 'idle', 'none', $menu);
        }

        if (!in_array($dialogState, ['waiting_new', 'waiting_finish'], true)) {
            return $this->showMenu($organizationId, $dialogId, $dialogState, $step, $menu);
        }
        $mode = $dialogState === 'waiting_new' ? 'new' : 'finish';
        $profile = (array)($commands[$mode] ?? []);
        if (empty($profile['enabled'])) {
            return $this->showMenu($organizationId, $dialogId, 'idle', 'none', $menu);
        }

        // Stepped modes: separate title/body, minutes, review.
        if (in_array($step, ['project', 'assignee', 'title', 'body', 'minutes', 'review'], true)) {
            return $this->handleStep($organizationId, $config, $menu, $binding, $actor, $dialog, $mode, $profile, $step, $text, $newEnabled, $finishEnabled);
        }

        if ($text === '') {
            return ['reply' => 'Пустое сообщение. Напишите текст записи.', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'empty'];
        }

        $textMode = (string)($profile['text']['mode'] ?? 'first_line');
        if ($textMode === 'separate') {
            $existingDraft = $this->readDraft($organizationId, $dialog) ?? [];
            $draft = array_merge($existingDraft, ['mode' => $mode]);
            unset($draft['title'], $draft['body'], $draft['minutes'], $draft['review_code'], $draft['logged_at'], $draft['messages_count']);
            $this->dialogs->update($organizationId, $dialogId, [
                'step' => 'title', 'step_revision' => (int)$dialog['step_revision'] + 1,
                'expires_at' => gmdate('Y-m-d H:i:s', $now + $waitSeconds),
                'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
            ]);
            return ['reply' => 'Напишите заголовок (одна строка до 255 символов).', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'awaiting_title'];
        }
        $parsed = $this->parseText($text, $profile);
        if ($parsed === null) {
            return ['reply' => 'Не удалось разобрать текст. Напишите заголовок задачи.', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'invalid_text'];
        }
        $existingDraft = $this->readDraft($organizationId, $dialog) ?? [];
        $draft = array_merge($existingDraft, ['title' => $parsed['title'], 'body' => $parsed['body'], 'mode' => $mode, 'messages_count' => 1]);
        unset($draft['minutes'], $draft['review_code'], $draft['logged_at']);
        $this->dialogs->update($organizationId, $dialogId, [
            'step' => 'draft',
            'step_revision' => (int)($dialog['step_revision'] ?? 0) + 1,
            'expires_at' => gmdate('Y-m-d H:i:s', $now + $waitSeconds),
            'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
        ]);
        return ['reply' => $this->draftPromptText($mode), 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'draft_started'];
    }

    private function handleStep(
        int $organizationId,
        array $config,
        array $menu,
        array $binding,
        array $actor,
        array $dialog,
        string $mode,
        array $profile,
        string $step,
        string $text,
        bool $newEnabled,
        bool $finishEnabled
    ): array {
        $draft = $this->readDraft($organizationId, $dialog);
        if ($draft === null) {
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                'encrypted_draft' => null,
            ]);
            $this->fileImport?->cancelUnattachedForDialog($organizationId, (int)$dialog['id'], 'draft_lost');
            return ['reply' => 'Черновик потерян. Выберите пункт меню заново.', 'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled), 'state' => 'idle', 'result' => 'draft_lost'];
        }
        $finishCommand = $this->matchFinishCommand($this->normalizedCommand($text));
        if ($step === 'project') {
            $rawText = $this->stripTextPrefix($text);
            $normalized = mb_strtolower(trim($rawText), 'UTF-8');
            if ($finishCommand) {
                return ['reply' => 'Сначала выберите проект из списка или нажмите «Отмена».', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'finish_needs_project'];
            }
            $all = (array)($draft['project_all'] ?? []);
            $page = max(0, (int)($draft['project_page'] ?? 0));
            $query = (string)($draft['project_query'] ?? '');
            $allowNone = (bool)($profile['project']['allow_none'] ?? true);
            $allowedIds = isset($profile['project']['allowed_ids']) && is_array($profile['project']['allowed_ids'])
                ? array_values(array_map('strval', $profile['project']['allowed_ids']))
                : null;
            if (preg_match('/^\s*поиск\s+(.+)$/iu', $rawText, $pm) === 1) {
                $query = trim((string)$pm[1]);
                $page = 0;
                $all = $this->allProjectOptions($organizationId, $actor, $allowedIds, $query);
                $draft['project_all'] = $all;
                $options = $this->paginateChoices($all, $page, $query, 'П', $allowNone);
                $draft['project_page'] = $page;
                $draft['project_query'] = $query;
                $draft['project_options'] = $options;
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->choicePrompt('project', $all, $options, $page, $query, $allowNone), 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'project_search'];
            }
            if (in_array($normalized, ['далее', 'next', 'вперёд'], true)) {
                $pages = $this->choicePages($all, $query);
                if ($page + 1 < $pages) {
                    $page++;
                }
                $options = $this->paginateChoices($all, $page, $query, 'П', $allowNone);
                $draft['project_page'] = $page;
                $draft['project_options'] = $options;
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->choicePrompt('project', $all, $options, $page, $query, $allowNone), 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'project_page'];
            }
            if (in_array($normalized, ['назад', 'назад к списку', 'prev'], true)) {
                if ($page > 0) {
                    $page--;
                } elseif ($query !== '') {
                    $query = '';
                    $page = 0;
                    $all = $this->allProjectOptions($organizationId, $actor, $allowedIds, '');
                    $draft['project_all'] = $all;
                }
                $options = $this->paginateChoices($all, $page, $query, 'П', $allowNone);
                $draft['project_page'] = $page;
                $draft['project_query'] = $query;
                $draft['project_options'] = $options;
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->choicePrompt('project', $all, $options, $page, $query, $allowNone), 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'project_page'];
            }
            $options = $this->paginateChoices($all, $page, $query, 'П', $allowNone);
            $matches = [];
            foreach ($options as $option) {
                if (mb_strtolower((string)$option['code'], 'UTF-8') === $normalized
                    || mb_strtolower((string)$option['title'], 'UTF-8') === $normalized) {
                    $matches[] = $option;
                }
            }
            if (count($matches) !== 1) {
                $reason = count($matches) > 1
                    ? 'Не понял выбор: несколько совпадений. Отправьте код из списка.\n'
                    : 'Не понял выбор. Отправьте код проекта:\n';
                return [
                    'reply' => $reason . $this->choiceLines($options),
                    'keyboard' => [[['text' => 'Отмена']]],
                    'state' => (string)$dialog['state'],
                    'result' => 'project_invalid',
                ];
            }
            $selected = $matches[0];
            $projectId = $selected['public_id'] ?? null;
            if ($projectId !== null && $this->container->get('service.project')->get((string)$projectId, $actor) === null) {
                return ['reply' => 'Проект стал недоступен. Выберите другой или обратитесь к администратору.', 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'project_denied'];
            }
            $draft['project_public_id'] = $projectId;
            unset($draft['project_options'], $draft['project_all'], $draft['project_page'], $draft['project_query']);
            $assigneeMode = (string)($profile['assignee']['mode'] ?? 'self');
            if ($assigneeMode === 'ask') {
                $allAssignees = $this->allAssigneeOptions($organizationId);
                $assignees = $this->paginateChoices($allAssignees, 0, '', 'И', false);
                if ($assignees !== []) {
                    $draft['assignee_all'] = $allAssignees;
                    $draft['assignee_page'] = 0;
                    $draft['assignee_query'] = '';
                    $draft['assignee_options'] = $assignees;
                    $this->dialogs->update($organizationId, (int)$dialog['id'], [
                        'step' => 'assignee',
                        'step_revision' => (int)$dialog['step_revision'] + 1,
                        'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                    ]);
                    return [
                        'reply' => 'Проект: ' . $selected['title'] . "\n" . $this->choicePrompt('assignee', $allAssignees, $assignees, 0, '', false),
                        'keyboard' => [[['text' => 'Отмена']]],
                        'state' => (string)$dialog['state'],
                        'result' => 'awaiting_assignee',
                    ];
                }
            }
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'step' => 'text',
                'step_revision' => (int)$dialog['step_revision'] + 1,
                'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
            ]);
            $prompt = $this->selectionPrompt($mode);
            return ['reply' => 'Проект: ' . $selected['title'] . "\n" . $prompt, 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'project_selected'];
        }
        if ($step === 'assignee') {
            $rawText = $this->stripTextPrefix($text);
            $normalized = mb_strtolower(trim($rawText), 'UTF-8');
            if ($finishCommand) {
                return ['reply' => 'Сначала выберите исполнителя из списка или нажмите «Отмена».', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'finish_needs_assignee'];
            }
            $all = (array)($draft['assignee_all'] ?? []);
            $page = max(0, (int)($draft['assignee_page'] ?? 0));
            $query = (string)($draft['assignee_query'] ?? '');
            if (preg_match('/^\s*поиск\s+(.+)$/iu', $rawText, $am) === 1) {
                $query = trim((string)$am[1]);
                $page = 0;
                $options = $this->paginateChoices($all, $page, $query, 'И', false);
                $draft['assignee_page'] = $page;
                $draft['assignee_query'] = $query;
                $draft['assignee_options'] = $options;
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->choicePrompt('assignee', $all, $options, $page, $query, false), 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'assignee_search'];
            }
            if (in_array($normalized, ['далее', 'next', 'вперёд'], true)) {
                $pages = $this->choicePages($all, $query);
                if ($page + 1 < $pages) {
                    $page++;
                }
                $options = $this->paginateChoices($all, $page, $query, 'И', false);
                $draft['assignee_page'] = $page;
                $draft['assignee_options'] = $options;
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->choicePrompt('assignee', $all, $options, $page, $query, false), 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'assignee_page'];
            }
            if (in_array($normalized, ['назад', 'назад к списку', 'prev'], true)) {
                if ($page > 0) {
                    $page--;
                } elseif ($query !== '') {
                    $query = '';
                    $page = 0;
                }
                $options = $this->paginateChoices($all, $page, $query, 'И', false);
                $draft['assignee_page'] = $page;
                $draft['assignee_query'] = $query;
                $draft['assignee_options'] = $options;
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->choicePrompt('assignee', $all, $options, $page, $query, false), 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'assignee_page'];
            }
            $options = $this->paginateChoices($all, $page, $query, 'И', false);
            $matches = [];
            foreach ($options as $option) {
                if (mb_strtolower((string)$option['code'], 'UTF-8') === $normalized
                    || mb_strtolower((string)$option['title'], 'UTF-8') === $normalized) {
                    $matches[] = $option;
                }
            }
            if (count($matches) !== 1) {
                $reason = count($matches) > 1
                    ? 'Не понял выбор: несколько совпадений. Отправьте код из списка.\n'
                    : 'Не понял выбор. Отправьте код исполнителя:\n';
                return [
                    'reply' => $reason . $this->choiceLines($options),
                    'keyboard' => [[['text' => 'Отмена']]],
                    'state' => (string)$dialog['state'],
                    'result' => 'assignee_invalid',
                ];
            }
            $selected = $matches[0];
            $draft['assignee_user_public_id'] = (string)$selected['public_id'];
            unset($draft['assignee_options'], $draft['assignee_all'], $draft['assignee_page'], $draft['assignee_query']);
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'step' => 'text',
                'step_revision' => (int)$dialog['step_revision'] + 1,
                'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
            ]);
            $prompt = $this->selectionPrompt($mode);
            return ['reply' => 'Исполнитель: ' . $selected['title'] . "\n" . $prompt, 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'assignee_selected'];
        }
        if ($step === 'title') {
            if ($finishCommand) {
                return ['reply' => 'Сначала напишите заголовок (одна строка до 255 символов).', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'finish_needs_title'];
            }
            $title = trim(preg_replace('/\s+/u', ' ', $this->stripTextPrefix($text)) ?? $text);
            if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
                return ['reply' => 'Заголовок должен быть от 1 до 255 символов. Напишите заголовок ещё раз.', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'invalid_title'];
            }
            $draft['title'] = $title;
            unset($draft['body'], $draft['minutes'], $draft['review_code'], $draft['logged_at'], $draft['messages_count']);
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'step' => 'body', 'step_revision' => (int)$dialog['step_revision'] + 1,
                'expires_at' => gmdate('Y-m-d H:i:s', time() + max(300, min(3600, ((int)($menu['wait_minutes'] ?? 15)) * 60))),
                'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
            ]);
            return ['reply' => 'Добавьте описание или напишите Пропустить.', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'awaiting_body'];
        }
        if ($step === 'body') {
            $body = $this->stripTextPrefix($text);
            if ($text === '') {
                return ['reply' => 'Добавьте описание или напишите Пропустить.', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'awaiting_body'];
            }
            if ($finishCommand) {
                $body = '';
            } elseif ($this->normalizedCommand($body) === 'пропустить') {
                $body = '';
            }
            if (mb_strlen($body, 'UTF-8') > 65000) {
                return ['reply' => 'Описание слишком длинное. Сократите текст.', 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'body_too_long'];
            }
            $draft['body'] = $body;
            $draft['mode'] = $mode;
            $draft['messages_count'] = max(1, (int)($draft['messages_count'] ?? 0));
            unset($draft['minutes'], $draft['review_code'], $draft['logged_at']);
            $waitSeconds = max(300, min(3600, ((int)($menu['wait_minutes'] ?? 15)) * 60));
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'step' => 'draft', 'step_revision' => (int)$dialog['step_revision'] + 1,
                'expires_at' => gmdate('Y-m-d H:i:s', time() + $waitSeconds),
                'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
            ]);
            if ($finishCommand) {
                $dialog['step'] = 'draft';
                return $this->finalizeDraft($organizationId, $config, $menu, $binding, $actor, $dialog, $mode, $profile, $draft, $newEnabled, $finishEnabled);
            }
            return ['reply' => $this->draftPromptText($mode), 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'draft_started'];
        }
        if ($step === 'minutes') {
            $normalized = $this->normalizedCommand($this->stripTextPrefix($text));
            $timeMode = (string)($profile['time_mode'] ?? 'off');
            $worklogOk = $this->worklogAvailableForFinish($actor);
            if ($this->matchFinishCommand($normalized)) {
                if ($timeMode === 'required') {
                    return ['reply' => 'Время обязательно. Введите длительность, например 45 мин.', 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'minutes_required'];
                }
                $normalized = 'без времени';
            }
            if ($normalized === 'без времени') {
                if ($timeMode === 'required') {
                    return ['reply' => 'Время обязательно. Введите длительность, например 45 мин.', 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'minutes_required'];
                }
                $minutes = null;
            } else {
                if (!$worklogOk) {
                    if ($timeMode === 'required') {
                        $this->dialogs->update($organizationId, (int)$dialog['id'], [
                            'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                            'encrypted_draft' => null,
                        ]);
                        $this->fileImport?->cancelUnattachedForDialog($organizationId, (int)$dialog['id'], 'time_unavailable');
                        return ['reply' => $this->worklogUnavailableReply(true), 'keyboard' => $this->menuKeyboardFor($menu), 'state' => 'idle', 'result' => 'time_unavailable'];
                    }
                    return [
                        'reply' => $this->worklogUnavailableReply(false),
                        'keyboard' => [[['text' => 'Без времени']], [['text' => 'Отмена']]],
                        'state' => (string)$dialog['state'],
                        'result' => 'awaiting_minutes_unavailable',
                    ];
                }
                $minutes = $this->parseMinutes($normalized);
                if ($minutes === null) {
                    return ['reply' => 'Введите целые минуты (1–1440), например 45 мин или 1:30.', 'keyboard' => [[['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'invalid_minutes'];
                }
            }
            $draft['minutes'] = $minutes;
            if (!empty($profile['review'])) {
                return $this->enterReview($organizationId, $config, $dialog, $profile, $draft, (string)$dialog['state'], $actor);
            }
            return $this->createTask($organizationId, $config, $binding, $actor, $dialog, $profile, (string)$draft['title'], (string)($draft['body'] ?? ''), $mode, $minutes, $menu);
        }
        if ($step === 'review') {
            $plain = trim($text);
            $plainCommand = $this->normalizedCommand($plain);
            if (in_array($plainCommand, ['назад', 'back'], true)) {
                unset($draft['review_code'], $draft['logged_at'], $draft['minutes']);
                $waitSeconds = max(300, min(3600, ((int)($menu['wait_minutes'] ?? 15)) * 60));
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'step' => 'draft',
                    'step_revision' => (int)$dialog['step_revision'] + 1,
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + $waitSeconds),
                    'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
                ]);
                return ['reply' => $this->draftPromptText($mode), 'keyboard' => $this->draftKeyboard(), 'state' => (string)$dialog['state'], 'result' => 'review_back'];
            }
            $code = (string)($draft['review_code'] ?? '');
            $accept = $plainCommand === mb_strtolower($code, 'UTF-8')
                || $plainCommand === mb_strtolower('Создать ' . $code, 'UTF-8');
            if (!$accept) {
                return ['reply' => 'Подтвердите создание кнопкой «Создать ' . $code . '» или напишите этот код. Отмена — отменить.', 'keyboard' => [[['id' => $code, 'text' => 'Создать ' . $code]], [['text' => 'Назад'], ['text' => 'Отмена']]], 'state' => (string)$dialog['state'], 'result' => 'review_pending'];
            }
            if (!empty($draft['minutes']) && isset($draft['logged_at']) && (string)$draft['logged_at'] !== gmdate('Y-m-d')) {
                $draft['logged_at'] = gmdate('Y-m-d');
                unset($draft['review_code']);
                $updated = $this->enterReview($organizationId, $config, $dialog, $profile, $draft, (string)$dialog['state'], $actor);
                $updated['reply'] = 'Дата учёта времени изменилась (UTC). '
                    . (string)$updated['reply'];
                $updated['result'] = 'review_date_changed';
                return $updated;
            }
            return $this->createTask($organizationId, $config, $binding, $actor, $dialog, $profile, (string)$draft['title'], (string)($draft['body'] ?? ''), $mode, $draft['minutes'] ?? null, $menu);
        }
        return $this->showMenu($organizationId, (int)$dialog['id'], (string)$dialog['state'], 'none', $menu);
    }

    private function enterReview(int $organizationId, array $config, array $dialog, array $profile, array $draft, string $state, array $actor = []): array
    {
        // Preserve choices made on preceding steps (project, assignee, date).
        $existing = $this->readDraft($organizationId, $dialog) ?? [];
        foreach (['project_public_id', 'assignee_user_public_id', 'logged_at'] as $preserve) {
            if (array_key_exists($preserve, $existing) && !array_key_exists($preserve, $draft)) {
                $draft[$preserve] = $existing[$preserve];
            }
        }
        $minutes = isset($draft['minutes']) && $draft['minutes'] !== null ? (int)$draft['minutes'] : null;
        if ($minutes !== null && empty($draft['logged_at'])) {
            $draft['logged_at'] = gmdate('Y-m-d');
        }
        $projectPublicId = null;
        $projectTitle = 'Без проекта';
        if (array_key_exists('project_public_id', $draft)) {
            $projectPublicId = $draft['project_public_id'] !== null && $draft['project_public_id'] !== ''
                ? (string)$draft['project_public_id'] : null;
        } elseif ((string)($profile['project']['mode'] ?? 'none') === 'fixed') {
            $projectPublicId = trim((string)($profile['project']['id'] ?? '')) ?: null;
        }
        if ($projectPublicId !== null) {
            $project = $this->container->get('service.project')->get($projectPublicId, $actor);
            $projectTitle = $project !== null
                ? (string)($project['title'] ?? $projectPublicId)
                : 'Недоступный проект';
        }
        $assigneeMode = (string)($profile['assignee']['mode'] ?? 'self');
        $assigneeLabel = 'Без назначения';
        if ($assigneeMode === 'self') {
            $assigneeLabel = trim((string)($actor['full_name'] ?? '')) ?: (string)($actor['login'] ?? ($actor['public_id'] ?? 'Отправитель'));
        } elseif ($assigneeMode === 'ask') {
            $selected = trim((string)($draft['assignee_user_public_id'] ?? ''));
            $assigneeLabel = $selected !== '' ? ($this->userLabel($organizationId, $selected) ?? $selected) : 'не выбран';
        } elseif ($assigneeMode === 'fixed') {
            $fixed = trim((string)($profile['assignee']['id'] ?? ''));
            $assigneeLabel = $fixed !== '' ? ($this->userLabel($organizationId, $fixed) ?? $fixed) : 'не выбран';
        }
        $status = $this->effectiveStatus($profile, $projectPublicId);
        $filesCount = $this->fileImport !== null
            ? $this->fileImport->countForGeneration($organizationId, (int)$dialog['id'], (int)$dialog['generation'])
            : (int)($draft['files_count'] ?? 0);
        $code = strtoupper(substr(bin2hex(random_bytes(3)), 0, 3)) . rand(1, 9);
        $draft['review_code'] = $code;
        $this->dialogs->update($organizationId, (int)$dialog['id'], [
            'step' => 'review', 'step_revision' => (int)$dialog['step_revision'] + 1,
            'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
        ]);
        $timeLine = 'без учёта времени';
        if ($minutes !== null) {
            $timeLine = $minutes . ' мин, дата (UTC): ' . (string)$draft['logged_at'];
        }
        $summary = "Проверьте запись:\n"
            . 'Тип: ' . ($draft['mode'] === 'finish' ? 'Работа' : 'Задача') . "\n"
            . 'Проект: ' . $projectTitle . "\n"
            . 'Исполнитель: ' . $assigneeLabel . "\n"
            . 'Статус: ' . $status . "\n"
            . 'Приоритет: ' . (string)($profile['priority'] ?? 'normal') . "\n"
            . 'Заголовок: ' . $draft['title'] . "\n"
            . 'Описание: ' . mb_strlen((string)($draft['body'] ?? ''), 'UTF-8') . " символов\n"
            . 'Файлы: ' . $filesCount . "\n"
            . 'Время: ' . $timeLine . "\n"
            . 'Создать ' . $code;
        return [
            'reply' => $summary,
            'keyboard' => [[['id' => $code, 'text' => 'Создать ' . $code]], [['text' => 'Назад'], ['text' => 'Отмена']]],
            'state' => $state,
            'result' => 'review',
        ];
    }

    private function createFailure(
        int $organizationId,
        array $dialog,
        string $reply,
        ?array $keyboard,
        string $result
    ): array {
        $this->dialogs->update($organizationId, (int)$dialog['id'], [
            'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
            'encrypted_draft' => null,
        ]);
        $this->fileImport?->cancelUnattachedForDialog($organizationId, (int)$dialog['id'], $result);
        return ['reply' => $reply, 'keyboard' => $keyboard, 'state' => 'idle', 'result' => $result];
    }

    private function createTask(
        int $organizationId,
        array $config,
        array $binding,
        array $actor,
        array $dialog,
        array $profile,
        string $title,
        string $body,
        string $mode,
        ?int $minutes,
        array $menu = []
    ): array {
        $keyboard = $this->menuKeyboardFor($menu);
        if (!ActorPermission::canManageTasks($actor)) {
            return $this->createFailure($organizationId, $dialog, 'Не удалось создать задачу. Проверьте с администратором доступ к задачам.', null, 'forbidden');
        }
        $draft = $this->readDraft($organizationId, $dialog) ?? [];
        $projectProfile = (array)($profile['project'] ?? []);
        $projectMode = (string)($projectProfile['mode'] ?? 'none');
        $allowNone = (bool)($projectProfile['allow_none'] ?? true);
        $allowedIds = isset($projectProfile['allowed_ids']) && is_array($projectProfile['allowed_ids'])
            ? array_values(array_map('strval', $projectProfile['allowed_ids']))
            : null;
        $projectPublicId = null;
        if ($projectMode === 'fixed') {
            $projectPublicId = trim((string)($projectProfile['id'] ?? ''));
            if ($projectPublicId === ''
                || ($allowedIds !== null && !in_array($projectPublicId, $allowedIds, true))
                || $this->container->get('service.project')->get($projectPublicId, $actor) === null) {
                return $this->createFailure($organizationId, $dialog, 'Не удалось создать задачу. Проверьте с администратором доступ к проекту.', $keyboard, 'project_denied');
            }
        } elseif ($projectMode === 'personal') {
            if (array_key_exists('project_public_id', $draft)) {
                $projectPublicId = $draft['project_public_id'] !== null && $draft['project_public_id'] !== ''
                    ? (string)$draft['project_public_id'] : null;
            } else {
                $resolved = $this->resolvePersonalProject($organizationId, (int)($binding['id'] ?? 0), $mode, $actor, $allowNone, $allowedIds);
                if ($resolved['status'] === 'project') {
                    $projectPublicId = $resolved['project_public_id'];
                } elseif ($resolved['status'] === 'none') {
                    $projectPublicId = null;
                } else {
                    return $this->createFailure($organizationId, $dialog, 'Выберите проект в профиле CRM или в настройках канала, затем повторите.', $keyboard, 'personal_project_missing');
                }
            }
            if ($projectPublicId !== null) {
                if (($allowedIds !== null && !in_array($projectPublicId, $allowedIds, true))
                    || $this->container->get('service.project')->get($projectPublicId, $actor) === null) {
                    return $this->createFailure($organizationId, $dialog, 'Проект из личных настроек недоступен. Выберите проект в профиле CRM или обратитесь к администратору.', $keyboard, 'project_denied');
                }
            }
        } elseif ($projectMode === 'ask') {
            if (!array_key_exists('project_public_id', $draft)) {
                return $this->createFailure($organizationId, $dialog, 'Сначала выберите проект. Отправьте 1 или 2, чтобы начать заново.', $keyboard, 'project_missing');
            }
            $projectPublicId = $draft['project_public_id'] !== null && $draft['project_public_id'] !== ''
                ? (string)$draft['project_public_id'] : null;
            if ($projectPublicId === null && !$allowNone) {
                return $this->createFailure($organizationId, $dialog, 'Нужно выбрать проект. Создайте запись заново и выберите проект из списка.', $keyboard, 'project_required');
            }
            if ($projectPublicId !== null
                && (($allowedIds !== null && !in_array($projectPublicId, $allowedIds, true))
                    || $this->container->get('service.project')->get($projectPublicId, $actor) === null)) {
                return $this->createFailure($organizationId, $dialog, 'Проект стал недоступен. Создайте задачу заново или обратитесь к администратору.', $keyboard, 'project_denied');
            }
        }
        $status = $this->effectiveStatus($profile, $projectPublicId);
        if ($mode === 'finish' && !TaskStatusSemantics::isSuccessfulCompletion($this->pdo, $status)) {
            return $this->createFailure($organizationId, $dialog, 'Не удалось создать задачу. Проверьте статус завершения в настройках.', null, 'invalid_finish_status');
        }
        if (!$this->statusAllowed($organizationId, $status, $projectPublicId, $actor)) {
            return $this->createFailure($organizationId, $dialog, 'Не удалось создать задачу. Проверьте статус в настройках.', null, 'invalid_status');
        }
        $assigneeMode = (string)($profile['assignee']['mode'] ?? 'self');
        $assigneePublicId = (string)$actor['public_id'];
        if ($assigneeMode === 'ask') {
            $selected = trim((string)($draft['assignee_user_public_id'] ?? ''));
            if ($selected === '' || $this->userActive($organizationId, $selected) === false) {
                return $this->createFailure($organizationId, $dialog, 'Исполнитель не выбран или недоступен. Создайте задачу заново.', $keyboard, 'assignee_missing');
            }
            $assigneePublicId = $selected;
        } elseif ($assigneeMode === 'fixed') {
            $fixed = (string)($profile['assignee']['id'] ?? '');
            if ($fixed === '' || $this->userActive($organizationId, $fixed) === false) {
                return $this->createFailure($organizationId, $dialog, 'Не удалось создать задачу. Проверьте исполнителя в настройках.', null, 'invalid_assignee');
            }
            $assigneePublicId = $fixed;
        } elseif ($assigneeMode === 'unassigned') {
            $assigneePublicId = '';
        }
        $input = [
            'title' => $title,
            'description' => $body,
            'status' => $status,
            'priority' => (string)($profile['priority'] ?? 'normal'),
        ];
        if ($projectPublicId !== null && $projectPublicId !== '') {
            $input['project_public_id'] = $projectPublicId;
        }
        if ($assigneePublicId !== '') {
            $input['assignee_user_public_id'] = $assigneePublicId;
        }
        if ($minutes !== null && $minutes > 0 && !$this->worklogAvailableForFinish($actor)) {
            $keyboard = $this->menuKeyboardFor($menu);
            return $this->createFailure($organizationId, $dialog, $this->worklogUnavailableReply(true), $keyboard, 'time_unavailable');
        }
        $this->dialogs->update($organizationId, (int)$dialog['id'], ['state' => 'creating', 'step' => 'create', 'expires_at' => null]);
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        $started = microtime(true);
        try {
            $result = $this->container->get('service.task')->create($input, $actor);
            if (!is_array($result)) {
                if ($ownTransaction) {
                    $this->pdo->rollBack();
                }
                $message = match ($result) {
                    'PROJECT_NOT_FOUND' => 'Не удалось создать задачу. Проверьте доступ к проекту.',
                    'ASSIGNEE_NOT_FOUND' => 'Не удалось создать задачу. Исполнитель недоступен.',
                    'DESCRIPTION_TOO_LONG' => 'Описание слишком длинное. Сократите текст.',
                    default => 'Не удалось создать задачу. Проверьте настройки.',
                };
                return $this->createFailure($organizationId, $dialog, $message, $keyboard, 'create_failed');
            }
            $taskPublicId = (string)$result['public_id'];
            $worklogPublicId = null;
            if ($minutes !== null && $minutes > 0) {
                $loggedAt = isset($draft['logged_at']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$draft['logged_at']) === 1
                    ? (string)$draft['logged_at'] : gmdate('Y-m-d');
                $worklog = $this->container->get('service.worklog')->create([
                    'task_public_id' => $taskPublicId,
                    'minutes_spent' => $minutes,
                    'logged_at' => $loggedAt,
                ], $actor);
                if (!is_array($worklog)) {
                    if ($ownTransaction) {
                        $this->pdo->rollBack();
                    }
                    $failure = $this->createFailure($organizationId, $dialog, 'Не удалось учесть время: ' . $this->worklogError($worklog) . '. Задача не создана, повторите ввод.', $keyboard, 'worklog_failed');
                    $failure['rollback'] = true;
                    return $failure;
                }
                $worklogPublicId = (string)($worklog['public_id'] ?? '');
            }
            $filesMenu = $menu['files'] ?? null;
            if (is_string($filesMenu)) {
                $filesMenu = json_decode($filesMenu, true);
            }
            $window = is_array($filesMenu) && array_key_exists('after_seconds', $filesMenu)
                ? (int)$filesMenu['after_seconds']
                : (int)($profile['collecting_seconds'] ?? 120);
            $window = max(0, min(900, $window));
            $collectingUntil = $window > 0 ? gmdate('Y-m-d H:i:s', time() + $window) : null;
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'state' => $collectingUntil !== null ? 'collecting' : 'idle',
                'step' => 'none',
                'task_public_id' => $taskPublicId,
                'collecting_until' => $collectingUntil,
                'expires_at' => null,
                'encrypted_draft' => null,
            ]);
            if ($ownTransaction) {
                $this->pdo->commit();
            }
            $readBack = $this->container->get('service.task')->get($taskPublicId, $actor);
            $link = $readBack !== null ? $this->linkForTask($taskPublicId, $organizationId) : null;
            $prefix = $mode === 'finish' ? 'Работа записана' : 'Задача создана';
            $minutesNote = $minutes !== null && $minutes > 0 ? ' Учтено ' . $minutes . ' мин.' : '';
            $taskKey = is_array($readBack) ? trim((string)($readBack['task_key'] ?? '')) : '';
            if ($taskKey === '') {
                $taskKey = $taskPublicId;
            }
            if ($readBack === null) {
                $text = $prefix . '.' . $minutesNote . ' Запись создана, но карточка сейчас недоступна. Проверьте доступ в CRM.';
            } elseif ($link !== null) {
                $text = $prefix . ':' . $minutesNote . ' ' . ($taskKey !== '' ? $taskKey . ' — ' . $link : $link);
            } else {
                $text = $prefix . '.' . $minutesNote . ($taskKey !== '' ? ' ' . $taskKey . '.' : '') . ' Ссылка недоступна: администратор не настроил публичный адрес CRM.';
            }
            if ($collectingUntil !== null) {
                $text .= $window < 60
                    ? ' Файлы можно добавить ещё ' . $window . ' сек.'
                    : ' Файлы можно добавить ещё ' . max(1, (int)ceil($window / 60)) . ' мин.';
            }
            $this->configs->diagnose($organizationId, 'command', 'created', (int)round((microtime(true) - $started) * 1000));
            $this->journal()->info('menu.task_created', 'Команда из чата создала запись', [
                'mode' => $mode,
                'task_public_id' => $taskPublicId,
                'has_worklog' => $worklogPublicId !== null,
                'elapsed_ms' => (int)round((microtime(true) - $started) * 1000),
            ], $organizationId);
            return [
                'reply' => trim($text),
                'keyboard' => $collectingUntil !== null ? [[['text' => 'Меню']]] : null,
                'state' => $collectingUntil !== null ? 'collecting' : 'idle',
                'result' => 'created',
                'generation' => (int)$dialog['generation'],
                'task_public_id' => $taskPublicId,
                'worklog_public_id' => $worklogPublicId,
            ];
        } catch (\Throwable $e) {
            $rollbackOuter = !$ownTransaction;
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[OneCConnect][menu] ' . get_class($e) . ': ' . $e->getMessage());
            if (!$rollbackOuter) {
                $this->dialogs->update($organizationId, (int)$dialog['id'], [
                    'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                    'encrypted_draft' => null,
                ]);
                $this->fileImport?->cancelUnattachedForDialog($organizationId, (int)$dialog['id'], 'create_error');
            }
            $this->configs->diagnose($organizationId, 'command', 'error', (int)round((microtime(true) - $started) * 1000));
            $this->journal()->error('menu.command_failed', 'Команда из чата завершилась ошибкой', [
                'mode' => $mode,
                'exception' => get_class($e),
            ], $organizationId);
            return ['reply' => 'Не удалось создать задачу из-за внутренней ошибки. Повторите позже или создайте её в CRM.', 'keyboard' => $keyboard, 'state' => 'idle', 'result' => 'create_error', 'rollback' => $rollbackOuter];
        }
    }

    private function handleFile(int $organizationId, array $config, array $menu, array $event, array $binding, array $dialog, string $state, string $step, int $inboxId, array $actor = []): array
    {
        $files = (array)($menu['files'] ?? []);
        $config['files'] = json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $availability = $this->fileImport?->availability($organizationId, $config);
        $available = !empty($availability['available']);
        $menuKeyboard = $this->menuKeyboardFor($menu);
        if (!$available) {
            if (in_array($state, ['waiting_new', 'waiting_finish'], true)) {
                return ['reply' => 'Файл получил, но прикрепление файлов пока недоступно. Напишите текст задачи — файл можно добавить в карточке CRM.', 'keyboard' => $step === 'text' ? $this->draftKeyboard() : ($step === 'draft' ? $this->draftKeyboard() : [[['text' => 'Отмена']]]), 'state' => $state, 'result' => 'file_unsupported_waiting'];
            }
            return ['reply' => 'Файл не прикреплён. Откройте нужную задачу в CRM или выберите пункт меню.', 'keyboard' => $menuKeyboard, 'state' => $state === 'closed' ? 'closed' : 'idle', 'result' => 'file_unsupported'];
        }
        if (!is_array($event['file'] ?? null)) {
            return ['reply' => 'Файл не принят. Добавьте его в карточке задачи.', 'keyboard' => null, 'state' => $state, 'result' => 'file_rejected'];
        }
        // A file without a waiting task or outside the open collecting window
        // must never be reserved: there is no loopback search for a task.
        if ($state === 'idle') {
            return ['reply' => 'Файл не прикреплён. Откройте нужную задачу в CRM или выберите пункт меню.', 'keyboard' => $menuKeyboard, 'state' => 'idle', 'result' => 'file_no_task'];
        }
        if ($state === 'creating') {
            return ['reply' => 'Создание уже началось. Дождитесь результата, затем добавьте файл.', 'keyboard' => null, 'state' => $state, 'result' => 'file_creating'];
        }
        if ($state === 'collecting') {
            if (empty($dialog['collecting_until'])
                || \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$dialog['collecting_until']) <= time()) {
                return ['reply' => 'Файл не прикреплён. Откройте нужную задачу в CRM или выберите пункт меню.', 'keyboard' => $menuKeyboard, 'state' => 'idle', 'result' => 'file_window_expired'];
            }
        }
        $isWaiting = in_array($state, ['waiting_new', 'waiting_finish'], true);
        if (!$isWaiting && $state !== 'collecting') {
            return ['reply' => 'Файл не прикреплён. Откройте нужную задачу в CRM или выберите пункт меню.', 'keyboard' => $menuKeyboard, 'state' => $state, 'result' => 'file_not_allowed'];
        }
        $taskPublicId = $state === 'collecting' ? (string)($dialog['task_public_id'] ?? '') : null;
        $reservation = $this->fileImport->reserve(
            $organizationId,
            (int)$dialog['id'],
            (int)$dialog['generation'],
            (array)$event['file'],
            $taskPublicId !== '' ? $taskPublicId : null,
            $inboxId > 0 ? $inboxId : null,
            $config
        );
        if (!empty($reservation['ok'])) {
            if (!empty($reservation['duplicate'])) {
                return ['reply' => 'Этот файл уже получен. Повторно не добавляю.', 'keyboard' => null, 'state' => $state, 'result' => 'file_duplicate'];
            }
            if ($step === 'review') {
                // The active command is stored in the encrypted draft.
                $draft = $this->readDraft($organizationId, $dialog) ?? [];
                $mode = (string)($draft['mode'] ?? 'new');
                $profile = (array)($menu['commands'][$mode] ?? []);
                $draft['files_count'] = $this->fileImport->countForGeneration($organizationId, (int)$dialog['id'], (int)$dialog['generation']);
                unset($draft['review_code']);
                $review = $this->enterReview($organizationId, $config, $dialog, $profile, $draft, (string)$dialog['state'], $actor);
                $review['reply'] = 'Файл получил. ' . (string)$review['reply'];
                $review['result'] = 'file_reserved_review';
                $review['file_reserved'] = true;
                return $review;
            }
            $hasTask = $taskPublicId !== null && $taskPublicId !== '';
            if ($state === 'collecting') {
                return [
                    'reply' => 'Файл получил. Проверю для задачи ' . $taskPublicId . '.',
                    'keyboard' => null,
                    'state' => $state,
                    'result' => 'file_reserved',
                    'file_reserved' => true,
                    'task_public_id' => $taskPublicId,
                ];
            }
            $mode = $state === 'waiting_finish' ? 'finish' : 'new';
            if ($step === 'draft') {
                $prompt = $mode === 'finish'
                    ? 'Файл получил. Прикреплю его к работе. Можно написать ещё, что нужно добавить, или нажмите «Завершить».'
                    : 'Файл получил. Прикреплю его к задаче. Можно написать ещё, что нужно добавить в заявку, или нажмите «Завершить».';
            } else {
                $prompt = $mode === 'finish'
                    ? 'Файл получил. Теперь напишите текст выполненной работы — прикреплю после создания.'
                    : 'Файл получил. Теперь напишите текст задачи — прикреплю после создания.';
            }
            return [
                'reply' => $prompt,
                'keyboard' => $this->draftKeyboard(),
                'state' => $state,
                'result' => 'file_reserved',
                'file_reserved' => true,
                'task_public_id' => null,
            ];
        }
        $reason = (string)($reservation['error'] ?? 'file_rejected');
        $reply = match ($reason) {
            'file_too_large' => 'Файл превышает допустимый размер. Добавьте уменьшенную копию в карточке CRM.',
            'file_count_exceeded' => 'Достигнут предел числа файлов в этой попытке. Остальные добавьте в карточке.',
            'file_budget_exceeded' => 'Исчерпан общий лимит вложений. Остальные добавьте в карточке.',
            'file_url_rejected' => 'Ссылка на файл не соответствует проверенному файловому узлу. Файл не принят.',
            default => 'Файл не принят. Добавьте его в карточке задачи.',
        };
        return ['reply' => $reply, 'keyboard' => null, 'state' => $state, 'result' => 'file_rejected'];
    }

    private function fileProfileConfigured(array $config): bool
    {
        $profile = \Module\Crm\OneCConnect\Config\ProfileRegistry::fromConfig($config);
        return $profile !== null && !empty($profile['capabilities']['file_download']);
    }

    private function showMenu(int $organizationId, int $dialogId, string $state, string $step, array $menu): array
    {
        $commands = (array)($menu['commands'] ?? []);
        $newEnabled = !empty($commands['new']['enabled']);
        $finishEnabled = !empty($commands['finish']['enabled']);
        $this->dialogs->update($organizationId, $dialogId, [
            'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null, 'encrypted_draft' => null,
        ]);
        $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'menu');
        return [
            'reply' => $newEnabled || $finishEnabled ? self::MENU_TEXT : 'Запись задач через чат отключена администратором.',
            'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled),
            'state' => 'idle',
            'result' => 'menu',
        ];
    }

    private function menuKeyboard(bool $newEnabled, bool $finishEnabled): array
    {
        $rows = [];
        if ($newEnabled) {
            $rows[] = self::MENU_NEW;
        }
        if ($finishEnabled) {
            $rows[] = self::MENU_FINISH;
        }
        return array_map(static fn(array $button): array => [$button], $rows);
    }

    private function draftKeyboard(): array
    {
        return [[['text' => 'Завершить'], ['text' => 'Отмена']]];
    }

    private function selectionPrompt(string $mode): string
    {
        return $mode === 'finish'
            ? 'Напишите текст выполненной работы. Можно отправить несколько сообщений — они попадут в одну работу. Когда закончите, нажмите «Завершить».'
            : 'Напишите текст задачи. Можно отправить несколько сообщений — они попадут в одну задачу. Когда закончите, нажмите «Завершить».';
    }

    private function draftPromptText(string $mode): string
    {
        return $mode === 'finish'
            ? 'Добавил в работу. Можно написать ещё, что нужно добавить, или нажмите «Завершить».'
            : 'Добавил в задачу. Можно написать ещё, что нужно добавить в заявку, или нажмите «Завершить».';
    }

    private function cancelledReply(bool $newEnabled, bool $finishEnabled): array
    {
        $hasMenu = $newEnabled || $finishEnabled;
        return [
            'reply' => $hasMenu ? "Запись отменена.\n" . self::MENU_TEXT : 'Запись отменена.',
            'keyboard' => $hasMenu ? $this->menuKeyboard($newEnabled, $finishEnabled) : null,
            'state' => 'idle',
            'result' => 'cancelled',
        ];
    }

    private function finishNeedsContentReply(string $mode): string
    {
        return $mode === 'finish'
            ? 'Пока нечего завершать: сначала напишите текст выполненной работы, затем нажмите «Завершить».'
            : 'Пока нечего завершать: сначала напишите текст задачи, затем нажмите «Завершить».';
    }

    private function matchFinishCommand(string $normalized): bool
    {
        $normalized = trim(preg_replace('/[\s.,!?;:…]+$/u', '', $normalized) ?? $normalized);
        return in_array($normalized, ['завершить', 'готово', 'закончить', 'finish', 'done', 'выполнено'], true);
    }

    private function handleDraftMessage(
        int $organizationId,
        array $config,
        array $menu,
        array $binding,
        array $actor,
        array $dialog,
        string $mode,
        array $profile,
        string $text,
        bool $newEnabled,
        bool $finishEnabled
    ): array {
        $dialogState = (string)$dialog['state'];
        $draft = $this->readDraft($organizationId, $dialog);
        if ($draft === null) {
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                'encrypted_draft' => null,
            ]);
            $this->fileImport?->cancelUnattachedForDialog($organizationId, (int)$dialog['id'], 'draft_lost');
            return ['reply' => 'Черновик потерян. Выберите пункт меню заново.', 'keyboard' => $this->menuKeyboard($newEnabled, $finishEnabled), 'state' => 'idle', 'result' => 'draft_lost'];
        }
        if ($text === '') {
            return ['reply' => 'Пустое сообщение. Напишите, что добавить, или нажмите «Завершить».', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'empty'];
        }
        $normalized = $this->normalizedCommand($text);
        if (in_array($normalized, ['отмена', 'cancel', '/cancel'], true)) {
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'state' => 'idle', 'step' => 'none', 'expires_at' => null, 'collecting_until' => null,
                'encrypted_draft' => null,
            ]);
            $this->fileImport?->cancelUnattachedForDialog($organizationId, (int)$dialog['id'], 'cancelled');
            return $this->cancelledReply($newEnabled, $finishEnabled);
        }
        if ($this->matchFinishCommand($normalized)) {
            return $this->finalizeDraft($organizationId, $config, $menu, $binding, $actor, $dialog, $mode, $profile, $draft, $newEnabled, $finishEnabled);
        }
        if (in_array($normalized, ['меню', 'menu', 'приветствие', 'start', 'начать', '/start'], true)) {
            return ['reply' => 'Сначала завершите текущую запись кнопкой «Завершить» или отмените её кнопкой «Отмена».', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'draft_active'];
        }
        $chunk = trim($text);
        $body = (string)($draft['body'] ?? '');
        $nextBody = $body === '' ? $chunk : $body . "\n\n" . $chunk;
        if (mb_strlen($nextBody, 'UTF-8') > 65000) {
            return ['reply' => 'Описание достигло максимальной длины. Нажмите «Завершить» или напишите «Отмена».', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'draft_too_long'];
        }
        $draft['body'] = $nextBody;
        $draft['mode'] = $mode;
        $draft['messages_count'] = max(1, (int)($draft['messages_count'] ?? 0)) + 1;
        unset($draft['minutes'], $draft['review_code'], $draft['logged_at']);
        $waitSeconds = max(300, min(3600, ((int)($menu['wait_minutes'] ?? 15)) * 60));
        $this->dialogs->update($organizationId, (int)$dialog['id'], [
            'step' => 'draft',
            'step_revision' => (int)($dialog['step_revision'] ?? 0) + 1,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $waitSeconds),
            'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
        ]);
        return ['reply' => $this->draftPromptText($mode), 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'draft_appended'];
    }

    private function finalizeDraft(
        int $organizationId,
        array $config,
        array $menu,
        array $binding,
        array $actor,
        array $dialog,
        string $mode,
        array $profile,
        array $draft,
        bool $newEnabled,
        bool $finishEnabled
    ): array {
        $dialogState = (string)$dialog['state'];
        $title = trim((string)($draft['title'] ?? ''));
        if ($title === '') {
            return ['reply' => 'Пока нечего сохранять. Напишите текст записи, затем нажмите «Завершить».', 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'draft_empty'];
        }
        $timeMode = (string)($profile['time_mode'] ?? 'off');
        if ($mode === 'finish' && in_array($timeMode, ['optional', 'required'], true)) {
            $worklogOk = $this->worklogAvailableForFinish($actor);
            if (!$worklogOk && $timeMode === 'required') {
                return ['reply' => $this->worklogUnavailableReply(true), 'keyboard' => $this->draftKeyboard(), 'state' => $dialogState, 'result' => 'time_unavailable'];
            }
            $draft['time_unavailable'] = !$worklogOk;
            unset($draft['minutes'], $draft['review_code'], $draft['logged_at']);
            $this->dialogs->update($organizationId, (int)$dialog['id'], [
                'step' => 'minutes',
                'step_revision' => (int)($dialog['step_revision'] ?? 0) + 1,
                'encrypted_draft' => $this->crypto->encrypt($organizationId, json_encode($draft, JSON_UNESCAPED_UNICODE)),
            ]);
            return ['reply' => $this->minutesPrompt($timeMode, $worklogOk), 'keyboard' => $timeMode === 'optional'
                ? [[['text' => 'Без времени']], [['text' => 'Отмена']]]
                : [[['text' => 'Отмена']]], 'state' => $dialogState, 'result' => $worklogOk ? 'awaiting_minutes' : 'awaiting_minutes_unavailable'];
        }
        if (!empty($profile['review'])) {
            $draft['mode'] = $mode;
            unset($draft['review_code']);
            return $this->enterReview($organizationId, $config, $dialog, $profile, $draft, $dialogState, $actor);
        }
        return $this->createTask($organizationId, $config, $binding, $actor, $dialog, $profile, $title, (string)($draft['body'] ?? ''), $mode, null, $menu);
    }

    private function matchSelection(string $text, bool $newEnabled, bool $finishEnabled): ?string
    {
        $normalized = $this->normalizedCommand($text);
        if ($normalized === '') {
            return null;
        }
        if (in_array($normalized, ['меню', 'menu', 'приветствие', 'start', 'начать', '/start'], true)) {
            return 'menu';
        }
        if (in_array($normalized, ['отмена', 'cancel', '/cancel'], true)) {
            return 'cancel';
        }
        if (($normalized === '1' || $normalized === 'задача') && $newEnabled) {
            return 'new';
        }
        if (($normalized === '2' || $normalized === 'работа') && $finishEnabled) {
            return 'finish';
        }
        return null;
    }

    private function parseText(string $text, array $profile): ?array
    {
        $text = $this->stripTextPrefix($text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $mode = (string)($profile['text']['mode'] ?? 'first_line');
        $lines = explode("\n", $text);
        $first = trim((string)array_shift($lines));
        $rest = trim(implode("\n", $lines));
        if ($mode === 'fixed_title') {
            $fixed = trim((string)($profile['text']['fixed_title'] ?? ''));
            if ($fixed === '') {
                return null;
            }
            return ['title' => $fixed, 'body' => $text];
        }
        if ($mode === 'full') {
            return ['title' => $this->limitTitle($first), 'body' => $text];
        }
        // first_line (and the default): first non-empty line is the title.
        if ($first === '' && $rest !== '') {
            $lines = explode("\n", $rest);
            $first = trim((string)array_shift($lines));
            $rest = trim(implode("\n", $lines));
        }
        if ($first === '') {
            return null;
        }
        $title = $this->limitTitle($first);
        $body = mb_strlen($first, 'UTF-8') > 255 ? $text : $rest;
        return ['title' => $title, 'body' => $body];
    }

    private function limitTitle(string $title): string
    {
        return NotificationFormatter::truncate($title, 255);
    }

    private function stripTextPrefix(string $text): string
    {
        $text = ltrim($text);
        if (mb_strlen($text, 'UTF-8') >= 7 && mb_strtolower(mb_substr($text, 0, 7), 'UTF-8') === 'текст: ') {
            return mb_substr($text, 7, null, 'UTF-8');
        }
        return $text;
    }

    private function normalizedCommand(string $text): string
    {
        $text = $this->normalizeText($text);
        $text = preg_replace('/[\s.,!?;:…]+$/u', '', $text) ?? $text;
        return mb_strtolower(trim($text), 'UTF-8');
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $text = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text) ?? $text;
        return trim($text);
    }

    private function parseMinutes(string $value): ?int
    {
        $value = trim(str_replace('ё', 'е', $value));
        if (preg_match('/^(\d{1,4})\s*мин(?:ут[аы]?)?$/', $value, $m) === 1) {
            $minutes = (int)$m[1];
            return $this->validMinutes($minutes) ? $minutes : null;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $value, $m) === 1) {
            $hours = (int)$m[1];
            $mins = (int)$m[2];
            if ($mins > 59) {
                return null;
            }
            $minutes = $hours * 60 + $mins;
            return $this->validMinutes($minutes) ? $minutes : null;
        }
        if (preg_match('/^\d+$/', $value) === 1) {
            // A bare "1" or "2" remains a menu command; bare minutes are rejected.
            return null;
        }
        return null;
    }

    private function validMinutes(int $minutes): bool
    {
        return $minutes >= 1 && $minutes <= 1440;
    }

    private function minutesPrompt(string $mode, bool $worklogAvailable = true): string
    {
        if (!$worklogAvailable) {
            return $this->worklogUnavailableReply(false);
        }
        return 'Сколько времени заняла работа? Например, 45 мин или 1:30.'
            . ($mode === 'optional' ? ' Можно выбрать «Без времени».' : '');
    }

    private function worklogUnavailableReply(bool $blocked): string
    {
        if ($blocked) {
            return 'Учёт времени для выполненных работ сейчас недоступен: в CRM запрещён учёт времени по завершённым задачам. Включите эту возможность в настройках CRM или измените режим учёта времени у команды «Работа».';
        }
        return 'Учёт времени для выполненных работ сейчас недоступен: в CRM запрещён учёт времени по завершённым задачам. Нажмите «Без времени», чтобы создать работу без учёта времени.';
    }

    private function worklogAvailableForFinish(array $actor): bool
    {
        if (!empty($actor['is_root']) || ActorPermission::isPrivileged($actor)) {
            return true;
        }
        try {
            if ($this->container->has('service.setting')) {
                $value = $this->container->get('service.setting')->get('system', 'tasks.allow_worklog_on_closed');
                if (is_array($value)) {
                    $value = $value['value'] ?? false;
                }
                if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    private function closeDialog(int $organizationId, int $dialogId, array $set): void
    {
        $set['encrypted_draft'] = null;
        $this->dialogs->update($organizationId, $dialogId, $set);
        $this->fileImport?->cancelUnattachedForDialog($organizationId, $dialogId, 'dialog_closed');
    }

    private function worklogError(mixed $code): string
    {
        return match ((string)$code) {
            'DAILY_LIMIT_EXCEEDED' => 'превышен суточный лимит',
            'MINUTES_OUT_OF_RANGE' => 'недопустимая длительность',
            'TASK_CLOSED' => 'задача уже закрыта',
            'FORBIDDEN' => 'нет прав на учёт времени',
            default => 'проверьте настройки учёта времени',
        };
    }

    private function statusAllowed(int $organizationId, string $code, ?string $projectPublicId, array $actor): bool
    {
        $checkedDictionary = false;
        try {
            $total = $this->pdo->prepare('SELECT COUNT(*) FROM statuses WHERE scope = :scope AND is_active = 1
                AND (organization_id = :org OR organization_id IS NULL)');
            $total->execute(['scope' => 'task', 'org' => $organizationId]);
            if ((int)$total->fetchColumn() > 0) {
                $checkedDictionary = true;
                $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM statuses WHERE scope = :scope AND code = :code
                    AND (organization_id = :org OR organization_id IS NULL) AND is_active = 1');
                $stmt->execute(['scope' => 'task', 'code' => $code, 'org' => $organizationId]);
                if ((int)$stmt->fetchColumn() === 0) {
                    return false;
                }
            }
        } catch (\Throwable) {
            $checkedDictionary = false;
        }
        if (!$checkedDictionary && !in_array($code, ['new', 'todo', 'in_progress', 'review', 'blocked', 'done', 'completed', 'closed', 'canceled', 'cancelled'], true)) {
            return false;
        }
        if ($projectPublicId !== null && $projectPublicId !== '') {
            $project = $this->container->get('service.project')->get($projectPublicId, $actor);
            if ($project === null) {
                return false;
            }
        }
        return true;
    }

    /** @return array<int,array{title:string,public_id:string}> */
    private function allAssigneeOptions(int $organizationId): array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT u.public_id, u.full_name, u.login
                FROM users u JOIN organization_memberships om ON om.user_id = u.id
                WHERE om.organization_id = :org AND u.deleted_at IS NULL AND u.is_active = 1 AND u.is_external = 0
                ORDER BY u.full_name ASC, u.public_id ASC LIMIT 100');
            $stmt->execute(['org' => $organizationId]);
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $out[] = [
                    'title' => (string)($row['full_name'] !== '' ? $row['full_name'] : $row['login']),
                    'public_id' => (string)$row['public_id'],
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    private function userActive(int $organizationId, string $publicId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users u JOIN organization_memberships om ON om.user_id = u.id
            WHERE om.organization_id = :org AND u.public_id = :public AND u.deleted_at IS NULL AND u.is_active = 1 AND u.is_external = 0');
        $stmt->execute(['org' => $organizationId, 'public' => $publicId]);
        return (int)$stmt->fetchColumn() === 1;
    }

    /** @return array<int,array{title:string,public_id:string}> */
    private function allProjectOptions(int $organizationId, array $actor, ?array $allowedIds = null, string $query = ''): array
    {
        $out = [];
        try {
            $limit = $allowedIds !== null ? max(5, min(100, count($allowedIds) + 5)) : 100;
            $filters = ['limit' => $limit, 'sort' => 'title', 'order' => 'ASC'];
            if (trim($query) !== '') {
                $filters['search'] = trim($query);
            }
            $list = $this->container->get('service.project')->list($filters, $actor);
            foreach ((array)($list['items'] ?? []) as $project) {
                $publicId = trim((string)($project['public_id'] ?? ''));
                if ($publicId === '') {
                    continue;
                }
                if ($allowedIds !== null && !in_array($publicId, $allowedIds, true)) {
                    continue;
                }
                $out[] = [
                    'title' => (string)($project['title'] ?? $publicId),
                    'public_id' => $publicId,
                ];
            }
        } catch (\Throwable) {
            return [];
        }
        usort($out, static function (array $a, array $b): int {
            $cmp = strcasecmp($a['title'], $b['title']);
            return $cmp !== 0 ? $cmp : strcmp($a['public_id'], $b['public_id']);
        });
        return $out;
    }

    /** @param array<int,array{title:string,public_id:string}> $all */
    private function filteredChoices(array $all, string $query): array
    {
        $query = trim(mb_strtolower($query, 'UTF-8'));
        if ($query === '') {
            return $all;
        }
        return array_values(array_filter($all, static function (array $item) use ($query): bool {
            return mb_stripos($item['title'], $query, 0, 'UTF-8') !== false || mb_stripos($item['public_id'], $query, 0, 'UTF-8') !== false;
        }));
    }

    /** @param array<int,array{title:string,public_id:string}> $all */
    private function choicePages(array $all, string $query): int
    {
        $filtered = $this->filteredChoices($all, $query);
        return max(1, (int)ceil(count($filtered) / 5));
    }

    /**
     * @param array<int,array{title:string,public_id:string}> $all
     * @return array<int,array{code:string,title:string,public_id:?string}>
     */
    private function paginateChoices(array $all, int $page, string $query, string $prefix, bool $includeNone): array
    {
        $filtered = $this->filteredChoices($all, $query);
        $titleCounts = [];
        foreach ($filtered as $item) {
            $key = mb_strtolower(trim($item['title']), 'UTF-8');
            $titleCounts[$key] = ($titleCounts[$key] ?? 0) + 1;
        }
        $page = max(0, $page);
        $slice = array_slice($filtered, $page * 5, 5);
        $options = [];
        $index = 1;
        foreach ($slice as $item) {
            $title = $item['title'];
            if (($titleCounts[mb_strtolower(trim($title), 'UTF-8')] ?? 0) > 1) {
                $title .= ' · ' . $item['public_id'];
            }
            $options[] = [
                'code' => $prefix . $index,
                'title' => $title,
                'public_id' => $item['public_id'],
            ];
            $index++;
        }
        if ($includeNone && $page === $this->choicePages($all, $query) - 1) {
            $options[] = ['code' => '0', 'title' => 'Без проекта', 'public_id' => null];
        }
        if ($includeNone && $options === []) {
            $options[] = ['code' => '0', 'title' => 'Без проекта', 'public_id' => null];
        }
        return $options;
    }

    /** @param array<int,array{code:string,title:string,public_id:?string}> $options */
    private function choiceLines(array $options): string
    {
        return implode("\n", array_map(
            static fn(array $option): string => $option['code'] . ' · ' . $option['title'],
            $options
        ));
    }

    /**
     * @param array<int,array{title:string,public_id:string}> $all
     * @param array<int,array{code:string,title:string,public_id:?string}> $options
     */
    private function choicePrompt(string $kind, array $all, array $options, int $page, string $query, bool $includeNone): string
    {
        $head = $kind === 'project'
            ? 'Выберите проект и отправьте его код:'
            : 'Выберите исполнителя и отправьте его код:';
        $pages = $this->choicePages($all, $query);
        $lines = [$head];
        if ($query !== '') {
            $lines[] = 'Поиск: ' . $query;
        }
        if ($options === []) {
            $lines[] = 'Ничего не найдено. Отправьте «Назад» или другой запрос «Поиск слово».';
        } else {
            $lines[] = $this->choiceLines($options);
        }
        if ($pages > 1) {
            $lines[] = 'Страница ' . ($page + 1) . ' из ' . $pages . '. «Далее» — следующая, «Назад» — предыдущая.';
        }
        $lines[] = 'Поиск слово — поиск по названию.';
        return implode("\n", $lines);
    }

    /** @return array{status:string,project_public_id:?string,title:string} */
    private function resolvePersonalProject(int $organizationId, int $bindingId, string $mode, array $actor, bool $allowNone, ?array $allowedIds): array
    {
        $ask = ['status' => 'ask', 'project_public_id' => null, 'title' => ''];
        if ($bindingId <= 0) {
            return $ask;
        }
        $stmt = $this->pdo->prepare('SELECT choice, project_public_id FROM mod_crm_one_c_connect_personal_projects
            WHERE organization_id = :org AND binding_id = :binding AND mode = :mode LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'binding' => $bindingId, 'mode' => $mode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $ask;
        }
        $choice = (string)($row['choice'] ?? 'inherit');
        if ($choice === 'none') {
            return $allowNone
                ? ['status' => 'none', 'project_public_id' => null, 'title' => 'Без проекта']
                : $ask;
        }
        if ($choice !== 'project') {
            return $ask;
        }
        $projectPublicId = trim((string)($row['project_public_id'] ?? ''));
        if ($projectPublicId === ''
            || ($allowedIds !== null && !in_array($projectPublicId, $allowedIds, true))) {
            return $ask;
        }
        $project = $this->container->get('service.project')->get($projectPublicId, $actor);
        if ($project === null) {
            return $ask;
        }
        return [
            'status' => 'project',
            'project_public_id' => $projectPublicId,
            'title' => (string)($project['title'] ?? $projectPublicId),
        ];
    }

    private function personalProject(int $organizationId, int $bindingId, string $mode): ?string
    {
        $stmt = $this->pdo->prepare('SELECT choice, project_public_id FROM mod_crm_one_c_connect_personal_projects
            WHERE organization_id = :org AND binding_id = :binding AND mode = :mode LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'binding' => $bindingId, 'mode' => $mode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['choice'] !== 'project') {
            return null;
        }
        return trim((string)$row['project_public_id']) ?: null;
    }

    private function effectiveStatus(array $profile, ?string $projectPublicId): string
    {
        $status = (array)($profile['status'] ?? []);
        if ($projectPublicId !== null && $projectPublicId !== '') {
            foreach ((array)($status['by_project'] ?? []) as $override) {
                if (is_array($override)
                    && trim((string)($override['project_public_id'] ?? '')) === $projectPublicId
                    && trim((string)($override['code'] ?? '')) !== '') {
                    return trim((string)$override['code']);
                }
            }
        }
        $code = trim((string)($status['default_code'] ?? ''));
        return $code !== '' ? $code : ((string)($profile['time_mode'] ?? '') === 'finish' ? 'done' : 'new');
    }

    private function menuKeyboardFor(array $menu): array
    {
        $commands = (array)($menu['commands'] ?? []);
        if ($commands === []) {
            return $this->menuKeyboard(true, true);
        }
        return $this->menuKeyboard(!empty($commands['new']['enabled']), !empty($commands['finish']['enabled']));
    }

    private function userLabel(int $organizationId, string $publicId): ?string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT u.full_name, u.login FROM users u JOIN organization_memberships om ON om.user_id = u.id
                WHERE om.organization_id = :org AND u.public_id = :public AND u.deleted_at IS NULL LIMIT 1');
            $stmt->execute(['org' => $organizationId, 'public' => $publicId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $name = trim((string)($row['full_name'] ?? ''));
            return $name !== '' ? $name : ((string)($row['login'] ?? '') ?: null);
        } catch (\Throwable) {
            return null;
        }
    }

    private function linkForTask(string $taskPublicId, int $organizationId): ?string
    {
        $base = (new PublicCrmUrl($this->pdo))->get($organizationId);
        if ($base === null) {
            return null;
        }
        return $base . '/web/index.php?route=task-detail&task_public_id=' . rawurlencode($taskPublicId);
    }

    private function getDialog(int $organizationId, int $dialogId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_dialog_states WHERE organization_id = :org AND id = :id LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'id' => $dialogId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function readDraft(int $organizationId, array $dialog): ?array
    {
        $encrypted = (string)($dialog['encrypted_draft'] ?? '');
        if ($encrypted === '') {
            return null;
        }
        $plain = $this->crypto->decrypt($organizationId, $encrypted);
        if ($plain === null) {
            return null;
        }
        $decoded = json_decode($plain, true);
        return is_array($decoded) ? $decoded : null;
    }
}
