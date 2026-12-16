<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Connector\ConnectorCredentialStore;
use Module\Crm\OneCConnect\Config\ProfileRegistry;
use Module\Crm\OneCConnect\Http\TransportInterface;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use Module\Crm\OneCConnect\Repository\PolicyTransitionsRepository;
use PDO;

final class ConfigService
{
    public const MODULE = 'crm.one-c-connect';
    public const PASSWORD_KEY = 'api_password';
    public const DRAFT_PASSWORD_KEY = 'api_password_draft';

    public function __construct(
        private readonly PDO $pdo,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly ConnectorCredentialStore $credentials,
        private readonly ?TransportInterface $transport = null,
        private readonly ?ModuleLogService $log = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    /** @return array<string,mixed> */
    public static function notificationDefaults(): array
    {
        return [
            'events' => [
                'create' => true,
                'assign' => true,
                'status' => true,
                'comment' => true,
                'fields' => ['title', 'description', 'priority', 'dates', 'project', 'client'],
            ],
            'skip_self' => ['create' => true, 'assign' => true, 'change' => true],
            'reassignment' => 'current',
            'format' => [
                'preset' => 'original',
                'task_number' => 'key',
                'project_number' => 'prefix',
                'lines' => ['client', 'task_number', 'project_number', 'title', 'link'],
                'labels' => false,
                'context_mode' => 'paired',
            ],
            'projects' => [
                'enabled' => true,
                'events' => ['create', 'title', 'description', 'priority', 'client', 'prefix', 'dates', 'manager', 'team', 'members', 'status', 'complete', 'archive'],
                'recipients' => [
                    'create' => ['manager'],
                    'update' => ['manager'],
                    'complete' => ['manager'],
                    'archive' => ['manager'],
                ],
                'members_added_only' => false,
                'skip_self' => true,
            ],
        ];
    }

    /** @return array<string,mixed> */
    public static function flagDefaults(): array
    {
        return ['create' => true, 'update' => true, 'comment' => true, 'skip_self' => true];
    }

    /**
     * Compatibility hash of a message format. Cosmetic changes (line order
     * and localized labels) keep pending deliveries and render them with the
     * new style; representation/context/composition changes cancel them.
     *
     * @param array<string,mixed> $format
     */
    public static function formatHash(array $format): string
    {
        $lines = array_values(array_unique(array_map('strval', (array)($format['lines'] ?? []))));
        sort($lines);
        $compat = [
            'preset' => (string)($format['preset'] ?? 'original'),
            'task_number' => (string)($format['task_number'] ?? 'key'),
            'project_number' => (string)($format['project_number'] ?? 'prefix'),
            'context_mode' => (string)($format['context_mode'] ?? 'paired'),
            'lines' => $lines,
        ];
        return hash('sha256', json_encode($compat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    private function recordPolicyTransitions(int $organizationId, array $before, array $after): void
    {
        if (!class_exists(PolicyTransitionsRepository::class)) {
            return;
        }
        try {
            (new PolicyTransitionsRepository($this->pdo))->recordConfigChange($organizationId, $before, $after);
        } catch (\Throwable) {
        }
    }

    /** @param array<string,mixed> $notifications @return array<string,mixed> */
    public static function flagsFromNotifications(array $notifications): array
    {
        $events = (array)($notifications['events'] ?? []);
        $skip = (array)($notifications['skip_self'] ?? []);
        $fields = is_array($events['fields'] ?? null) ? $events['fields'] : [];
        return [
            'create' => (bool)($events['create'] ?? true),
            'update' => !empty($events['assign']) || !empty($events['status']) || $fields !== [],
            'comment' => (bool)($events['comment'] ?? true),
            'skip_self' => !empty($skip['create']) && !empty($skip['assign']) && !empty($skip['change']),
        ];
    }

    public static function menuDefaults(): array
    {
        return [
            'wait_minutes' => 15,
            'commands' => [
                'new' => [
                    'enabled' => true,
                    'project' => ['mode' => 'none', 'id' => null, 'allowed_ids' => null, 'allow_none' => true],
                    'assignee' => ['mode' => 'self', 'id' => null],
                    'status' => ['default_code' => 'new', 'by_project' => []],
                    'priority' => 'normal',
                    'text' => ['mode' => 'first_line', 'fixed_title' => ''],
                    'review' => false,
                    'time_mode' => 'off',
                    'collecting_seconds' => 120,
                ],
                'finish' => [
                    'enabled' => true,
                    'project' => ['mode' => 'none', 'id' => null, 'allowed_ids' => null, 'allow_none' => true],
                    'assignee' => ['mode' => 'self', 'id' => null],
                    'status' => ['default_code' => 'done', 'by_project' => []],
                    'priority' => 'normal',
                    'text' => ['mode' => 'first_line', 'fixed_title' => ''],
                    'review' => false,
                    'time_mode' => 'off',
                    'collecting_seconds' => 120,
                ],
            ],
            'files' => [
                'enabled' => false,
                'mode' => 'compatible',
                'types' => [],
                'count' => 10,
                'after_seconds' => 120,
                'max_bytes' => null,
                'total_bytes' => null,
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function publicConfig(int $organizationId): array
    {
        $row = $this->configs->get($organizationId);
        $draft = $this->configs->getDraft($organizationId);
        $menu = $this->menuRow($organizationId);
        $base = [
            'region' => null,
            'profile_id' => null,
            'line_id' => null,
            'bot_author_id' => null,
            'login' => null,
            'custom_profile' => null,
            'flags' => self::flagDefaults(),
            'notifications' => self::notificationDefaults(),
            'active' => false,
            'revision' => 0,
            'credentials_set' => false,
            'verified_at' => null,
            'enabled_since' => null,
            'menu' => null,
            'profiles' => ProfileRegistry::publicList(),
            'limits' => [
                'line_id' => 36,
                'author_id' => 36,
                'message_bytes' => NotificationFormatter::maxMessageBytes(),
            ],
            'capabilities' => [],
        ];
        if ($row === null || (string)$row['profile_id'] === 'reservation') {
            $base['menu'] = $this->publicMenu($menu);
            return $base;
        }
        $flags = $this->decodeJson((string)($row['flags'] ?? ''), self::flagDefaults());
        $notifications = $this->mergeNotifications($this->decodeJson((string)($row['notifications'] ?? ''), []));
        $config = $base;
        $config['profile_id'] = (string)$row['profile_id'];
        $config['region'] = (string)$row['region'];
        $config['line_id'] = $row['line_id'];
        $config['bot_author_id'] = $row['bot_author_id'];
        $config['login'] = (string)($row['login'] ?? '');
        $config['custom_profile'] = null;
        if ((string)$row['profile_id'] === 'custom') {
            $customRaw = $row['custom_profile'] ?? null;
            if (is_string($customRaw)) {
                $customRaw = $customRaw === '' ? null : json_decode($customRaw, true);
            }
            $config['custom_profile'] = is_array($customRaw) ? ProfileRegistry::normalizeCustom($customRaw) : null;
        }
        $flags = self::flagsFromNotifications($notifications);
        $config['flags'] = $flags;
        $config['notifications'] = $notifications;
        $config['active'] = (bool)$row['active'];
        $config['revision'] = (int)$row['revision'];
        $config['credentials_set'] = (string)($row['credential_ref'] ?? '') !== ''
            && $this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY) !== null;
        $config['verified_at'] = $row['verified_at'];
        $config['enabled_since'] = $row['enabled_since'];
        $config['routing_epoch'] = (int)$row['routing_epoch'];
        $config['violations'] = $this->violations($row, $flags, $notifications);
        $profile = ProfileRegistry::fromConfig($row);
        $config['capabilities'] = $profile['capabilities'] ?? [];
        $config['menu'] = $this->publicMenu($menu);
        $config['draft'] = $draft !== null ? [
            'pending_revision' => (int)$draft['pending_revision'],
            'base_revision' => (int)$draft['base_revision'],
            'profile_id' => (string)$draft['profile_id'],
            'region' => (string)$draft['region'],
            'line_id' => $draft['line_id'],
            'bot_author_id' => $draft['bot_author_id'],
            'login' => (string)($draft['login'] ?? ''),
            'verified_at' => $draft['verified_at'] ?? null,
            'custom_profile' => !empty($draft['custom_profile']) ? (json_decode((string)$draft['custom_profile'], true) ?: null) : null,
            'flags' => self::flagsFromNotifications($this->mergeNotifications($this->decodeJson((string)($draft['notifications'] ?? ''), []))),
            'notifications' => $this->mergeNotifications($this->decodeJson((string)($draft['notifications'] ?? ''), [])),
        ] : null;

        return $config;
    }

    /** Both the setup wizard and the connection form send a nested pair. */
    private function normalizeCredentials(array &$input): ?string
    {
        if (!array_key_exists('credentials', $input)) {
            return is_string($input['login'] ?? '') && is_string($input['password'] ?? '')
                ? null : 'credentials_required';
        }
        $pair = $input['credentials'];
        if (!is_array($pair) || array_diff(array_keys($pair), ['login', 'password']) !== []
            || !is_string($pair['login'] ?? null) || !is_string($pair['password'] ?? null)) {
            return 'credentials_required';
        }
        $login = trim($pair['login']);
        $password = $pair['password'];
        if ($login === '' || $password === '') {
            return 'credentials_required';
        }
        if (str_contains($password, '*') || strlen($password) < 4 || strlen($password) > 512) {
            return 'invalid_password';
        }
        $input['login'] = $login;
        $input['password'] = $password;
        return null;
    }

    /**
     * Save the connection. Unknown fields are rejected; a password is never
     * echoed back and a missing password never erases the stored pair.
     *
     * @return array{ok:bool,error?:string,config?:array}
     */
    public function save(int $organizationId, int $actorId, array $input, int $expectedRevision, string $target = 'current'): array
    {
        $error = $this->normalizeCredentials($input);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        $profileId = trim((string)($input['profile_id'] ?? ''));
        $customProfile = null;
        if ($profileId === 'custom') {
            $customRaw = $input['custom_profile'] ?? null;
            if (is_string($customRaw)) {
                $customRaw = $customRaw === '' ? null : json_decode($customRaw, true);
            }
            $customProfile = ProfileRegistry::normalizeCustom($customRaw);
            if ($customProfile === null) {
                return ['ok' => false, 'error' => 'custom_profile_invalid'];
            }
            $profile = $customProfile;
        } else {
            $profile = ProfileRegistry::get($profileId);
            if ($profile === null) {
                return ['ok' => false, 'error' => 'unknown_profile'];
            }
        }
        $customJson = $customProfile !== null
            ? json_encode($customProfile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $lineId = $this->normalizeUuid((string)($input['line_id'] ?? ''));
        $authorId = $this->normalizeUuid((string)($input['bot_author_id'] ?? ''));
        if ($lineId === null || $authorId === null) {
            return ['ok' => false, 'error' => 'invalid_uuid'];
        }
        if ($lineId === $authorId) {
            return ['ok' => false, 'error' => 'author_equals_line'];
        }
        $current = $this->configs->get($organizationId);
        $storedNotifications = $current !== null
            ? $this->mergeNotifications($this->decodeJson((string)($current['notifications'] ?? ''), []))
            : self::notificationDefaults();
        $hasNotifications = array_key_exists('notifications', $input) && $input['notifications'] !== null;
        $hasFlags = array_key_exists('flags', $input) && $input['flags'] !== null;
        $normalizedNotifications = null;
        if ($hasNotifications) {
            $normalizedNotifications = $this->normalizeNotificationsInput($input['notifications'], $storedNotifications);
            if ($normalizedNotifications === false) {
                return ['ok' => false, 'error' => 'invalid_notifications'];
            }
            $effectiveNotifications = $this->finalizeNotifications($this->deepMerge($storedNotifications, $normalizedNotifications));
        } else {
            $effectiveNotifications = $storedNotifications;
        }
        $flagInput = null;
        if ($hasFlags) {
            $flagInput = $this->normalizeFlags($input['flags']);
            if ($flagInput === null) {
                return ['ok' => false, 'error' => 'invalid_flags'];
            }
            if ($hasNotifications) {
                $derived = self::flagsFromNotifications($effectiveNotifications);
                foreach ($flagInput as $flagKey => $flagValue) {
                    if ($derived[$flagKey] !== $flagValue) {
                        return ['ok' => false, 'error' => 'invalid_flags'];
                    }
                }
            } else {
                $effectiveNotifications = $this->applyLegacyFlags($storedNotifications, $flagInput);
            }
        }
        $flags = self::flagsFromNotifications($effectiveNotifications);
        $flagsJson = json_encode($flags, JSON_UNESCAPED_UNICODE);
        $notificationsJson = json_encode($effectiveNotifications, JSON_UNESCAPED_UNICODE);
        $login = trim((string)($input['login'] ?? ''));
        if ($login === '' || mb_strlen($login, 'UTF-8') > 255) {
            return ['ok' => false, 'error' => 'invalid_login'];
        }
        $password = (string)($input['password'] ?? '');

        if ($target === 'draft') {
            if ($current === null || (string)$current['profile_id'] === 'reservation') {
                return ['ok' => false, 'error' => 'draft_requires_current'];
            }
            $existingDraft = $this->configs->getDraft($organizationId);
            $baseRevision = (int)$current['revision'];
            $expectedDraftRevision = $existingDraft !== null ? (int)$existingDraft['pending_revision'] : null;
            if ($expectedRevision !== $baseRevision
                && ($expectedDraftRevision === null || $expectedRevision !== $expectedDraftRevision)) {
                return ['ok' => false, 'error' => 'revision_conflict'];
            }
            if ($password !== '') {
                if (strlen($password) < 4 || strlen($password) > 512) {
                    return ['ok' => false, 'error' => 'invalid_password'];
                }
                $this->credentials->setSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY, $password);
            } elseif ($this->credentials->getSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY) === null) {
                $existingPassword = $this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY);
                if ($existingPassword !== null) {
                    $this->credentials->setSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY, $existingPassword);
                }
            }
            $draft = $current;
            $draft['profile_id'] = $profileId;
            $draft['instance_id'] = (string)$profile['instance_id'];
            $draft['region'] = (string)$profile['region'];
            $draft['line_id'] = $lineId;
            $draft['bot_author_id'] = $authorId;
            $draft['login'] = $login;
            $draft['credential_ref'] = self::PASSWORD_KEY;
            $draft['custom_profile'] = $customJson;
            $draft['flags'] = $flagsJson;
            $draft['notifications'] = $notificationsJson;
            $draft['pending_revision'] = $existingDraft !== null ? (int)$existingDraft['pending_revision'] + 1 : $baseRevision + 1;
            $draft['base_revision'] = $baseRevision;
            // Any saved change must be checked again before it can replace
            // the working connection.
            $draft['verified_at'] = null;
            $this->configs->replaceDraft($organizationId, $draft);
            $this->journal()->info('config.draft_saved', 'Сохранён черновик подключения', [
                'actor_id' => $actorId,
                'profile_id' => $profileId,
                'line_id' => $lineId,
                'author_id' => $authorId,
            ], $organizationId);
            return ['ok' => true, 'config' => $this->publicConfig($organizationId), 'target' => 'draft'];
        }

        if ($current === null) {
            if ($expectedRevision !== 0) {
                return ['ok' => false, 'error' => 'revision_conflict'];
            }
            if ($password === '') {
                return ['ok' => false, 'error' => 'credentials_required'];
            }
            if (strlen($password) < 4 || strlen($password) > 512) {
                return ['ok' => false, 'error' => 'invalid_password'];
            }
            $this->credentials->setSecret(self::MODULE, $organizationId, self::PASSWORD_KEY, $password);
            $this->configs->create([
                'organization_id' => $organizationId,
                'profile_id' => $profileId,
                'instance_id' => (string)$profile['instance_id'],
                'region' => (string)$profile['region'],
                'line_id' => $lineId,
                'bot_author_id' => $authorId,
                'login' => $login,
                'credential_ref' => self::PASSWORD_KEY,
                'custom_profile' => $customJson,
                'routing_epoch' => 1,
                'active' => 0,
                'flags' => $flagsJson,
                'notifications' => $notificationsJson,
                'revision' => 1,
            ]);
            $this->journal()->info('config.saved', 'Подключение сохранено', [
                'actor_id' => $actorId,
                'profile_id' => $profileId,
                'line_id' => $lineId,
                'author_id' => $authorId,
                'created' => true,
            ], $organizationId);
            return ['ok' => true, 'config' => $this->publicConfig($organizationId)];
        }
        if ((int)$current['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($password !== '') {
            if (strlen($password) < 4 || strlen($password) > 512) {
                return ['ok' => false, 'error' => 'invalid_password'];
            }
            $this->credentials->setSecret(self::MODULE, $organizationId, self::PASSWORD_KEY, $password);
        } elseif ((string)($current['credential_ref'] ?? '') === ''
            && $this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY) === null) {
            return ['ok' => false, 'error' => 'credentials_required'];
        }
        $set = [
            'profile_id' => $profileId,
            'instance_id' => (string)$profile['instance_id'],
            'region' => (string)$profile['region'],
            'line_id' => $lineId,
            'bot_author_id' => $authorId,
            'login' => $login,
            'credential_ref' => self::PASSWORD_KEY,
            'custom_profile' => $customJson,
            'flags' => $flagsJson,
            'notifications' => $notificationsJson,
            'revision' => $expectedRevision + 1,
        ];
        // Only a connection change invalidates the verified state and the
        // routing epoch. Changing flags or notification rules in place keeps
        // the checked connection, as required by the settings contract.
        $connectionChanged = $this->connectionFingerprint($current) !== $this->connectionFingerprint(array_merge($current, $set))
            || $this->profileFingerprint($current) !== $this->profileFingerprint(array_merge($current, $set))
            || $password !== '';
        $connectionDeactivated = false;
        $subscriptionWarning = null;
        if ($connectionChanged) {
            // Stop our own remote subscription with the OLD credentials/line
            // before the stored configuration is replaced.
            $menuRepository = new MenuRepository($this->pdo);
            $menuBefore = $menuRepository->get($organizationId);
            if ($menuBefore !== null && (string)($menuBefore['subscription_state'] ?? 'disabled') !== 'disabled') {
                $subscription = new SubscriptionService(
                    $this->pdo,
                    $this->configs,
                    $this->bindings,
                    $menuRepository,
                    $this->credentials,
                    $this->transport,
                    $this->log
                );
                $disableResult = $subscription->disable($organizationId);
                if (!empty($disableResult['warning'])) {
                    $subscriptionWarning = (string)$disableResult['warning'];
                }
            }
            $set['verified_at'] = null;
            $set['routing_epoch'] = (int)$current['routing_epoch'] + 1;
            if ((bool)$current['active']) {
                $set['active'] = 0;
                $set['enabled_since'] = null;
                $connectionDeactivated = true;
            }
        }
        if (!$this->configs->update($organizationId, $expectedRevision, $set)) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($hasNotifications || $hasFlags) {
            $this->recordPolicyTransitions($organizationId, $storedNotifications, $effectiveNotifications);
        }
        if ($connectionChanged) {
            // Never move the old queue to a new line/profile/identity.
            $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox SET state = 'suppressed', reason = 'routing_changed', updated_at = :now
                WHERE organization_id = :org AND state IN ('pending','retry_wait','claimed')");
            $stmt->execute(['now' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId]);
            $menuStmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_menu_configs
                SET subscription_state = 'disabled', current_digest = NULL, previous_digest = NULL, rotate_until = NULL,
                    verification_binding_id = NULL, verification_deadline = NULL, test_replied_at = NULL,
                    revision = revision + 1, updated_at = :now
                WHERE organization_id = :org AND subscription_state <> 'disabled'");
            $menuStmt->execute(['now' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId]);
        }
        if ($hasNotifications || $hasFlags) {
            $this->cancelDisabledPending($organizationId, $effectiveNotifications);
        }
        $this->journal()->info('config.saved', 'Подключение сохранено', [
            'actor_id' => $actorId,
            'profile_id' => $profileId,
            'line_id' => $lineId,
            'author_id' => $authorId,
            'revision' => $expectedRevision + 1,
        ], $organizationId);
        $result = ['ok' => true, 'config' => $this->publicConfig($organizationId)];
        if ($subscriptionWarning !== null) {
            $result['warning'] = $subscriptionWarning;
        }
        return $result;
    }

    /**
     * Probe the server with the supplied profile and credentials and return
     * the visible lines and (for PartnerWebAPI2) specialists, without saving
     * anything. Used by the step-by-step setup wizard.
     *
     * @return array{ok:bool,error?:string,lines?:array,specialists?:array,specialists_supported?:bool,transport?:string}
     */
    public function discover(int $organizationId, array $input): array
    {
        $error = $this->normalizeCredentials($input);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        $profileId = trim((string)($input['profile_id'] ?? ''));
        if ($profileId === 'custom') {
            $customRaw = $input['custom_profile'] ?? null;
            if (is_string($customRaw)) {
                $customRaw = $customRaw === '' ? null : json_decode($customRaw, true);
            }
            $profile = ProfileRegistry::normalizeCustom($customRaw);
            if ($profile === null) {
                return ['ok' => false, 'error' => 'custom_profile_invalid'];
            }
            $profileId = 'custom';
        } else {
            $profile = ProfileRegistry::get($profileId);
            if ($profile === null) {
                return ['ok' => false, 'error' => 'unknown_profile'];
            }
        }
        $row = $this->configs->get($organizationId);
        $loginInput = trim((string)($input['login'] ?? ''));
        $login = $loginInput !== '' ? $loginInput : trim((string)($row['login'] ?? ''));
        $password = (string)($input['password'] ?? '');
        if ($password === '') {
            // Never probe another account or server using the saved password.
            if ($row === null || $login !== (string)$row['login']
                || $this->profileFingerprint($row) !== $this->profileFingerprint([
                    'profile_id' => $profileId,
                    'custom_profile' => $profileId === 'custom' ? $profile : null,
                ])) {
                return ['ok' => false, 'error' => 'credentials_required'];
            }
            $password = (string)$this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY);
        }
        if ($login === '' || $password === '') {
            return ['ok' => false, 'error' => 'credentials_required'];
        }
        $config = [
            'organization_id' => $organizationId,
            'profile_id' => $profileId,
            'instance_id' => (string)$profile['instance_id'],
            'line_id' => '',
            'login' => $login,
            'password' => $password,
        ];
        if ($profileId === 'custom') {
            $config['custom_profile'] = json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $client = ConnectApiClient::fromConfig($config, $this->transport, new ApiRateLimiter($this->pdo));
        $started = microtime(true);
        try {
            $lines = [];
            foreach ($client->lines() as $line) {
                $id = strtolower(trim((string)($line['line_id'] ?? $line['id'] ?? '')));
                if ($id === '' || isset($lines[$id])) {
                    continue;
                }
                $lines[$id] = [
                    'line_id' => $id,
                    'title' => mb_substr(trim((string)($line['title'] ?? $line['name'] ?? '')), 0, 120, 'UTF-8'),
                ];
            }
            $specialists = [];
            try {
                $firstLine = $lines === [] ? '' : (string)(array_key_first($lines));
                foreach ($client->specialists($firstLine) as $specialist) {
                    $specialists[] = [
                        'connect_user_id' => (string)($specialist['user_id'] ?? $specialist['connect_user_id'] ?? ''),
                        'login' => (string)($specialist['login'] ?? ''),
                        'name' => (string)($specialist['name'] ?? ''),
                        'email' => (string)($specialist['email'] ?? ''),
                    ];
                }
            } catch (ConnectApiException) {
                $specialists = [];
            }
        } catch (ConnectApiException $e) {
            $this->journal()->warning('config.discover_failed', 'Не удалось получить список линий', [
                'profile_id' => $profileId,
                'reason' => $e->reasonCode,
            ], $organizationId);
            return ['ok' => false, 'error' => $e->reasonCode];
        }
        $transportName = (string)($profile['transport'] ?? 'rest');
        $this->journal()->info('config.discovered', 'Сервер доступен для настройки', [
            'profile_id' => $profileId,
            'transport' => $transportName,
            'lines' => count($lines),
            'specialists' => count($specialists),
            'elapsed_ms' => (int)round((microtime(true) - $started) * 1000),
        ], $organizationId);
        return [
            'ok' => true,
            'transport' => $transportName,
            'lines' => array_values($lines),
            'specialists' => $specialists,
            'specialists_supported' => true,
        ];
    }

    /** @return array{ok:bool,error?:string,checks?:array} */
    public function check(int $organizationId, int $expectedRevision, string $target = 'current'): array
    {
        $row = $this->configForTarget($organizationId, $target);
        if ($row === null) {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $rowRevision = (int)($row['revision'] ?? $row['pending_revision'] ?? 0);
        if ($expectedRevision > 0 && $rowRevision !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($target === 'draft' && $expectedRevision <= 0) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $password = $this->passwordFor($organizationId, $target);
        if ($password === null) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $client = ConnectApiClient::fromConfig(array_merge($row, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
        $checks = [];
        $ok = true;
        $started = microtime(true);

        try {
            $lines = $client->lines();
            $match = null;
            foreach ($lines as $line) {
                $id = strtolower((string)($line['line_id'] ?? $line['id'] ?? ''));
                if ($id === strtolower((string)$row['line_id'])) {
                    $match = $line;
                    break;
                }
            }
            if ($lines === []) {
                $checks[] = ['code' => 'line', 'status' => 'failed', 'detail' => 'line_not_listed'];
                $ok = false;
            } elseif ($match === null) {
                $checks[] = ['code' => 'line', 'status' => 'failed', 'detail' => 'line_id_mismatch'];
                $ok = false;
            } else {
                $checks[] = ['code' => 'line', 'status' => 'passed', 'detail' => 'line_found'];
            }
        } catch (ConnectApiException $e) {
            $checks[] = ['code' => 'api', 'status' => 'failed', 'detail' => $e->reasonCode];
            $ok = false;
        }

        if ($ok) {
            try {
                $employee = $client->employee((string)$row['line_id'], (string)$row['bot_author_id']);
                if ($employee === null || $employee === []) {
                    $checks[] = ['code' => 'author', 'status' => 'failed', 'detail' => 'author_not_found'];
                    $ok = false;
                } else {
                    $checks[] = ['code' => 'author', 'status' => 'passed', 'detail' => 'author_found'];
                }
            } catch (ConnectApiException $e) {
                $checks[] = ['code' => 'author', 'status' => $e->reasonCode === 'capability_unavailable' ? 'unsupported' : 'failed', 'detail' => $e->reasonCode];
                $ok = false;
            }
        }
        if ($ok) {
            try {
                $competence = $client->competences((string)$row['line_id'], (string)$row['bot_author_id']);
                if ($competence === []) {
                    $checks[] = ['code' => 'competence', 'status' => 'failed', 'detail' => 'no_competence'];
                    $ok = false;
                } else {
                    $checks[] = ['code' => 'competence', 'status' => 'passed', 'detail' => 'checked'];
                }
            } catch (ConnectApiException $e) {
                $checks[] = ['code' => 'competence', 'status' => 'failed', 'detail' => $e->reasonCode];
                $ok = false;
            }
        }

        $elapsedMs = (int)round((microtime(true) - $started) * 1000);
        $this->configs->diagnose($organizationId, 'check', $ok ? 'passed' : 'failed', $elapsedMs);
        $logContext = [
            'target' => $target,
            'profile_id' => (string)$row['profile_id'],
            'checks' => array_map(static fn(array $c): string => (string)($c['code'] ?? '') . ':' . (string)($c['status'] ?? '') . ':' . (string)($c['detail'] ?? ''), $checks),
            'elapsed_ms' => $elapsedMs,
        ];
        if ($ok) {
            $this->journal()->info('check.passed', 'Проверка подключения пройдена', $logContext, $organizationId);
        } else {
            $this->journal()->warning('check.failed', 'Проверка подключения не пройдена', $logContext, $organizationId);
        }

        if ($ok && $target !== 'draft') {
            $this->configs->update($organizationId, (int)$row['revision'], [
                'verified_at' => gmdate('Y-m-d H:i:s'),
                'revision' => (int)$row['revision'] + 1,
            ]);
        }
        if ($ok && $target === 'draft') {
            $this->pdo->prepare('UPDATE mod_crm_one_c_connect_config_drafts SET verified_at = :verified_at, updated_at = :updated_at WHERE organization_id = :org')
                ->execute(['verified_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId]);
        }

        return ['ok' => $ok, 'checks' => $checks, 'checked_at' => gmdate('c')];
    }

    /** @return array{ok:bool,error?:string,test_id?:string,delivery?:string,http_status?:int} */
    public function sendTest(int $organizationId, string $bindingPublicId, int $actorId, ?int $expectedRevision = null, ?int $bindingRevision = null): array
    {
        $row = $this->configs->get($organizationId);
        if ($row !== null && $expectedRevision !== null && (int)$row['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($row === null || $row['line_id'] === null || $row['bot_author_id'] === null) {
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', ['reason' => 'not_configured'], $organizationId);
            return ['ok' => false, 'error' => 'not_configured'];
        }
        if ((string)($row['verified_at'] ?? '') === '') {
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', ['reason' => 'not_checked'], $organizationId);
            return ['ok' => false, 'error' => 'not_checked'];
        }
        $binding = $this->bindings->get($organizationId, $bindingPublicId);
        if ($binding !== null && $bindingRevision !== null && $bindingRevision !== (int)$binding['revision']) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($binding !== null && strtolower((string)$binding['connect_user_id']) === strtolower((string)$row['bot_author_id'])) {
            return ['ok' => false, 'error' => 'bot_identity_forbidden'];
        }
        if ($binding === null || !(bool)$binding['active']) {
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', ['reason' => 'binding_not_active'], $organizationId);
            return ['ok' => false, 'error' => 'binding_not_active'];
        }
        $password = $this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY);
        if ($password === null) {
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', ['reason' => 'credentials_missing'], $organizationId);
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $testId = 'tst_' . bin2hex(random_bytes(12));
        $client = ConnectApiClient::fromConfig(array_merge($row, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
        try {
            $response = $client->notify(
                (string)$row['line_id'],
                (string)$binding['connect_user_id'],
                (string)$row['bot_author_id'],
                'Тест связи TropaTT'
            );
        } catch (ConnectApiException $e) {
            // Provider fault strings can contain private account data.
            $reason = in_array($e->reasonCode, [
                'timeout', 'rate_limited', 'unauthorized', 'transport_error', 'network_error',
                'invalid_recipient', 'message_too_long', 'capability_unavailable',
            ], true) ? $e->reasonCode : 'delivery_failed';
            $status = (int)$e->getCode();
            $this->configs->diagnose($organizationId, 'test', $reason, 0);
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', [
                'actor_id' => $actorId,
                'binding' => $bindingPublicId,
                'reason' => $reason,
                'http_status' => $status,
            ], $organizationId);
            return ['ok' => false, 'error' => $reason, 'http_status' => $status];
        }
        if ($response->timedOut) {
            $this->configs->diagnose($organizationId, 'test', 'timeout', $response->elapsedMs);
            $this->journal()->warning('test.failed', 'Нет ответа на тестовое сообщение', ['reason' => 'timeout'], $organizationId);
            return ['ok' => false, 'error' => 'timeout'];
        }
        if ($response->status === 429) {
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', [
                'actor_id' => $actorId,
                'binding' => $bindingPublicId,
                'reason' => 'rate_limited',
            ], $organizationId);
            return ['ok' => false, 'error' => 'rate_limited', 'retry_after' => $response->retryAfter()];
        }
        if (!$response->isSuccess()) {
            $this->configs->diagnose($organizationId, 'test', 'http_' . $response->status, $response->elapsedMs);
            $this->journal()->warning('test.failed', 'Тестовое сообщение не отправлено', [
                'actor_id' => $actorId,
                'binding' => $bindingPublicId,
                'reason' => 'http_' . $response->status,
                'http_status' => $response->status,
            ], $organizationId);
            return ['ok' => false, 'error' => 'delivery_failed', 'http_status' => $response->status];
        }
        $this->configs->recordTest($organizationId, [
            'public_id' => $testId,
            'binding_id' => (int)$binding['id'],
            'routing_epoch' => (int)$row['routing_epoch'],
            'connection_fingerprint' => $this->connectionFingerprint($row),
        ]);
        $this->configs->diagnose($organizationId, 'test', 'sent', $response->elapsedMs);
        $this->journal()->info('test.sent', 'Тестовое сообщение отправлено', [
            'actor_id' => $actorId,
            'binding' => $bindingPublicId,
            'test_id' => $testId,
            'http_status' => $response->status,
            'elapsed_ms' => $response->elapsedMs,
        ], $organizationId);
        return ['ok' => true, 'test_id' => $testId, 'delivery' => 'sent'];
    }

    public function confirmTest(int $organizationId, string $testId, int $actorId, ?int $expectedRevision = null): array
    {
        $test = $this->configs->getTest($organizationId, $testId);
        if ($test === null) {
            return ['ok' => false, 'error' => 'test_not_found'];
        }
        $row = $this->configs->get($organizationId);
        if ($row !== null && $expectedRevision !== null && (int)$row['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($row === null || !hash_equals((string)$test['connection_fingerprint'], $this->connectionFingerprint($row))) {
            return ['ok' => false, 'error' => 'connection_changed'];
        }
        $bindingRow = null;
        foreach ($this->bindings->activeBindings($organizationId) as $candidate) {
            if ((int)$candidate['id'] === (int)$test['binding_id']) {
                $bindingRow = $candidate;
                break;
            }
        }
        if ($bindingRow === null) {
            return ['ok' => false, 'error' => 'binding_not_active'];
        }
        if ((string)($test['confirmed_at'] ?? '') !== '') {
            return ['ok' => true, 'confirmed_at' => $test['confirmed_at'], 'already' => true];
        }
        $this->configs->confirmTest($organizationId, $testId, $actorId);
        $confirmed = $this->configs->getTest($organizationId, $testId);
        $this->journal()->info('test.confirmed', 'Получение тестового сообщения подтверждено', [
            'actor_id' => $actorId,
            'test_id' => $testId,
        ], $organizationId);
        return ['ok' => true, 'confirmed_at' => $confirmed['confirmed_at'] ?? null];
    }

    /** @return array{ok:bool,error?:string,config?:array} */
    public function setActive(int $organizationId, bool $active, int $expectedRevision, int $actorId): array
    {
        $row = $this->configs->get($organizationId);
        if ($row === null) {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        if ((int)$row['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ($active) {
            if ((string)($row['verified_at'] ?? '') === '') {
                return ['ok' => false, 'error' => 'not_checked'];
            }
            $activeBindings = $this->bindings->activeBindings($organizationId);
            if ($activeBindings === []) {
                return ['ok' => false, 'error' => 'no_active_bindings'];
            }
            $fingerprint = $this->connectionFingerprint($row);
            $confirmed = false;
            foreach ($activeBindings as $binding) {
                $test = $this->configs->latestTest($organizationId, (int)$binding['id']);
                if ($test !== null && hash_equals((string)$test['connection_fingerprint'], $fingerprint)) {
                    $confirmed = true;
                    break;
                }
            }
            if (!$confirmed) {
                return ['ok' => false, 'error' => 'test_required'];
            }
        }
        $set = [
            'active' => $active ? 1 : 0,
            'enabled_since' => $active ? gmdate('Y-m-d H:i:s') : null,
            'routing_epoch' => (int)$row['routing_epoch'] + 1,
            'revision' => (int)$row['revision'] + 1,
        ];
        if (!$this->configs->update($organizationId, $expectedRevision, $set)) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $cancelled = 0;
        if (!$active) {
            $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox SET state = 'suppressed', reason = 'channel_disabled', updated_at = :now
                WHERE organization_id = :org AND state IN ('pending','retry_wait','claimed')");
            $stmt->execute(['now' => gmdate('Y-m-d H:i:s'), 'org' => $organizationId]);
            $cancelled = $stmt->rowCount();
            try {
                $journal = $this->pdo->prepare("UPDATE module_event_journal
                    SET state = 'transferred', transferred_at = :now
                    WHERE module_name = :module AND organization_id = :org AND state = 'pending'");
                $journal->execute(['now' => gmdate('Y-m-d H:i:s'), 'module' => self::MODULE, 'org' => $organizationId]);
            } catch (\Throwable) {
            }
        }
        $this->journal()->info(
            $active ? 'notifications.enabled' : 'notifications.disabled',
            $active ? 'Уведомления включены' : 'Уведомления остановлены',
            ['actor_id' => $actorId, 'cancelled' => $cancelled],
            $organizationId
        );
        return ['ok' => true, 'config' => $this->publicConfig($organizationId)];
    }

    public function setNotifications(int $organizationId, int $expectedRevision, array $input): array
    {
        $row = $this->configs->get($organizationId);
        if ($row === null || (int)$row['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $current = $this->mergeNotifications($this->decodeJson((string)($row['notifications'] ?? ''), []));
        $notifications = $this->normalizeNotificationsInput($input, $current);
        if ($notifications === false) {
            return ['ok' => false, 'error' => 'invalid_notifications'];
        }
        $merged = $this->finalizeNotifications($this->deepMerge($current, $notifications));
        if (!$this->configs->update($organizationId, $expectedRevision, [
            'notifications' => json_encode($merged, JSON_UNESCAPED_UNICODE),
            'flags' => json_encode(self::flagsFromNotifications($merged), JSON_UNESCAPED_UNICODE),
            'revision' => $expectedRevision + 1,
        ])) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $this->recordPolicyTransitions($organizationId, $current, $merged);
        $this->cancelDisabledPending($organizationId, $merged);
        $this->journal()->info('notifications.saved', 'Настройки уведомлений сохранены', [
            'revision' => $expectedRevision + 1,
        ], $organizationId);
        return ['ok' => true, 'config' => $this->publicConfig($organizationId)];
    }

    public function discardDraft(int $organizationId): void
    {
        $this->configs->deleteDraft($organizationId);
        $this->credentials->deleteSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY);
        $this->journal()->info('config.draft_discarded', 'Черновик подключения удалён', [], $organizationId);
    }
    /**
     * Explicitly switch the working connection to the verified draft.
     * The old live stream (pending notifications and our own subscription) is
     * stopped before the stored line/credentials are replaced.
     *
     * @return array{ok:bool,error?:string,config?:array,warning?:string,menu_was_enabled?:bool}
     */
    public function applyDraft(int $organizationId, int $actorId, int $expectedDraftRevision): array
    {
        $current = $this->configs->get($organizationId);
        if ($current === null || (string)$current['profile_id'] === 'reservation') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $draft = $this->configs->getDraft($organizationId);
        if ($draft === null) {
            return ['ok' => false, 'error' => 'draft_missing'];
        }
        if ($expectedDraftRevision > 0 && (int)$draft['pending_revision'] !== $expectedDraftRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ((int)$draft['base_revision'] !== (int)$current['revision']) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        if ((string)($draft['verified_at'] ?? '') === '') {
            return ['ok' => false, 'error' => 'draft_not_verified'];
        }
        if ($this->bindings->getByConnectUser($organizationId, strtolower((string)$draft['bot_author_id'])) !== null) {
            return ['ok' => false, 'error' => 'bot_identity_forbidden'];
        }
        $draftPassword = $this->credentials->getSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY);
        if ($draftPassword === null) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $instanceId = trim((string)($draft['instance_id'] ?? ''));
        $lineId = trim((string)($draft['line_id'] ?? ''));
        $lineStmt = $this->pdo->prepare('SELECT organization_id FROM mod_crm_one_c_connect_configs
            WHERE instance_id = :instance AND line_id = :line AND organization_id <> :org LIMIT 1');
        $lineStmt->execute(['instance' => $instanceId, 'line' => $lineId, 'org' => $organizationId]);
        if ($lineStmt->fetchColumn() !== false) {
            return ['ok' => false, 'error' => 'line_in_use'];
        }

        $menuRepository = new MenuRepository($this->pdo);
        $menuBefore = $menuRepository->get($organizationId);
        $menuWasEnabled = $menuBefore !== null
            && (string)($menuBefore['subscription_state'] ?? 'disabled') !== 'disabled';
        $subscriptionWarning = null;
        if ($menuWasEnabled) {
            $subscription = new SubscriptionService(
                $this->pdo,
                $this->configs,
                $this->bindings,
                $menuRepository,
                $this->credentials,
                $this->transport,
                $this->log
            );
            $disableResult = $subscription->disable($organizationId);
            if (!empty($disableResult['warning'])) {
                $subscriptionWarning = (string)$disableResult['warning'];
            }
        }

        $oldPassword = $this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY);
        $oldNotifications = $this->mergeNotifications($this->decodeJson((string)($current['notifications'] ?? ''), []));
        $newNotifications = $this->mergeNotifications($this->decodeJson((string)($draft['notifications'] ?? ''), []));
        $this->credentials->setSecret(self::MODULE, $organizationId, self::PASSWORD_KEY, $draftPassword);
        $set = [
            'profile_id' => (string)$draft['profile_id'],
            'instance_id' => $draft['instance_id'] ?? null,
            'region' => (string)($draft['region'] ?? 'ru'),
            'line_id' => $draft['line_id'] ?? null,
            'bot_author_id' => $draft['bot_author_id'] ?? null,
            'login' => $draft['login'] ?? null,
            'credential_ref' => self::PASSWORD_KEY,
            'custom_profile' => $draft['custom_profile'] ?? null,
            'flags' => $draft['flags'] ?? null,
            'notifications' => $draft['notifications'] ?? null,
            'verified_at' => $draft['verified_at'],
            'routing_epoch' => (int)$current['routing_epoch'] + 1,
            'active' => 0,
            'enabled_since' => null,
            'revision' => (int)$current['revision'] + 1,
        ];
        try {
            $updated = $this->configs->update($organizationId, (int)$current['revision'], $set);
            if ($updated) {
                $this->recordPolicyTransitions($organizationId, $oldNotifications, $newNotifications);
            }
        } catch (\PDOException $e) {
            if ($oldPassword !== null) {
                $this->credentials->setSecret(self::MODULE, $organizationId, self::PASSWORD_KEY, $oldPassword);
            }
            if ((string)$e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'line_in_use'];
            }
            throw $e;
        }
        if (!$updated) {
            if ($oldPassword !== null) {
                $this->credentials->setSecret(self::MODULE, $organizationId, self::PASSWORD_KEY, $oldPassword);
            }
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $this->configs->deleteDraft($organizationId);
        $this->credentials->deleteSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY);
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox SET state = 'suppressed', reason = 'routing_changed', updated_at = :now
            WHERE organization_id = :org AND state IN ('pending','retry_wait','claimed')")
            ->execute(['now' => $now, 'org' => $organizationId]);
        $this->pdo->prepare("UPDATE mod_crm_one_c_connect_menu_configs
            SET subscription_state = 'disabled', current_digest = NULL, previous_digest = NULL, rotate_until = NULL,
                verification_binding_id = NULL, verification_deadline = NULL, test_replied_at = NULL,
                revision = revision + 1, updated_at = :now
            WHERE organization_id = :org AND subscription_state <> 'disabled'")
            ->execute(['now' => $now, 'org' => $organizationId]);
        $this->journal()->info('config.applied', 'Подключение переключено на проверенный черновик', [
            'actor_id' => $actorId,
            'profile_id' => (string)$draft['profile_id'],
            'line_id' => $lineId,
            'menu_was_enabled' => $menuWasEnabled,
        ], $organizationId);
        $result = [
            'ok' => true,
            'config' => $this->publicConfig($organizationId),
            'menu_was_enabled' => $menuWasEnabled,
        ];
        if ($subscriptionWarning !== null) {
            $result['warning'] = $subscriptionWarning;
        }
        return $result;
    }


    public function passwordFor(int $organizationId, string $target = 'current'): ?string
    {
        if ($target === 'draft') {
            return $this->credentials->getSecret(self::MODULE, $organizationId, self::DRAFT_PASSWORD_KEY);
        }
        return $this->credentials->getSecret(self::MODULE, $organizationId, self::PASSWORD_KEY);
    }

    public function connectionFingerprint(array $row): string
    {
        return hash('sha256', implode('|', [
            (string)($row['profile_id'] ?? ''),
            (string)($row['instance_id'] ?? ''),
            strtolower((string)($row['line_id'] ?? '')),
            strtolower((string)($row['bot_author_id'] ?? '')),
            (string)($row['login'] ?? ''),
        ]));
    }

    public function profileFingerprint(array $row): string
    {
        $custom = $row['custom_profile'] ?? null;
        if (is_string($custom)) {
            $decoded = $custom === '' ? null : json_decode($custom, true);
            $custom = is_array($decoded) ? $decoded : $custom;
        }
        if (is_array($custom)) {
            $custom = [
                'transport' => (string)($custom['transport'] ?? ''),
                'api_base' => (string)($custom['api_base'] ?? ''),
                'file_base' => (string)($custom['file_base'] ?? ''),
                'file_path_prefix' => (string)($custom['file_path_prefix'] ?? ''),
                'file_auth' => (string)($custom['file_auth'] ?? ''),
                'capabilities' => $custom['capabilities'] ?? [],
            ];
        }
        return hash('sha256', json_encode([
            (string)($row['profile_id'] ?? ''),
            $custom,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * Cancel pending notifications whose category, event or reassignment rule
     * was disabled in the new settings. Delivery also re-checks the policy, so
     * this is a prompt cleanup of already queued rows.
     *
     * @param array<string,mixed> $settings
     */
    private function cancelDisabledPending(int $organizationId, array $settings): int
    {
        $stmt = $this->pdo->prepare("SELECT id, payload FROM mod_crm_one_c_connect_outbox
            WHERE organization_id = :org AND state IN ('pending','retry_wait')");
        $stmt->execute(['org' => $organizationId]);
        $cancel = 0;
        $now = gmdate('Y-m-d H:i:s');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $payload = json_decode((string)($row['payload'] ?? ''), true);
            if (!is_array($payload)) {
                continue;
            }
            $reasons = (array)($payload['reasons'] ?? []);
            $reason = 'policy_changed';
            if (!empty($payload['format_hash'])
                && !hash_equals((string)$payload['format_hash'], self::formatHash((array)($settings['format'] ?? [])))) {
                $reason = 'template_changed';
            } elseif ($this->payloadAllowed($settings, $payload, $reasons)) {
                continue;
            }
            $upd = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_outbox
                SET state = 'suppressed', reason = :reason, updated_at = :now
                WHERE id = :id AND state IN ('pending','retry_wait')");
            $upd->execute(['reason' => $reason, 'now' => $now, 'id' => (int)$row['id']]);
            $cancel += $upd->rowCount();
        }
        return $cancel;
    }

    /**
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $payload
     * @param array<int,mixed> $reasons
     */
    public function payloadAllowed(array $settings, array $payload, array $reasons): bool
    {
        $category = (string)($payload['category'] ?? 'tasks');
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
                // A project update is recorded under one of the field names;
                // 'update' contains all update-group reasons already expanded
                // by the transfer step.
            }
            return false;
        }
        return false;
    }

    public function normalizeUuid(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $value) !== 1) {
            return null;
        }
        if ($value === '00000000-0000-0000-0000-000000000000') {
            return null;
        }
        return $value;
    }

    public function configForTarget(int $organizationId, string $target): ?array
    {
        if ($target === 'draft') {
            $draft = $this->configs->getDraft($organizationId);
            return $draft !== null ? array_merge($draft, ['revision' => (int)$draft['pending_revision']]) : null;
        }
        $row = $this->configs->get($organizationId);
        return ($row !== null && (string)$row['profile_id'] !== 'reservation') ? $row : null;
    }

    /** @return array<int,string> */
    public function violations(array $row, array $flags, array $notifications): array
    {
        $out = [];
        if ((string)($row['line_id'] ?? '') === '') {
            $out[] = 'line_missing';
        }
        if ((string)($row['bot_author_id'] ?? '') === '') {
            $out[] = 'author_missing';
        }
        if ((string)($row['verified_at'] ?? '') === '') {
            $out[] = 'connection_not_checked';
        }
        $profile = ProfileRegistry::fromConfig($row);
        if ($profile === null) {
            $out[] = 'profile_unavailable';
        }
        if ($this->bindings->countActive((int)$row['organization_id']) === 0) {
            $out[] = 'no_active_bindings';
        }
        return $out;
    }

    private function publicMenu(?array $menu): ?array
    {
        if ($menu === null) {
            return null;
        }
        $commands = $this->decodeJson((string)($menu['commands'] ?? ''), self::menuDefaults()['commands']);
        foreach (['new', 'finish'] as $mode) {
            if (!isset($commands[$mode]) || !is_array($commands[$mode])) continue;
            $commands[$mode]['project'] = (array)($commands[$mode]['project'] ?? []);
            $commands[$mode]['project']['project_public_id'] = $commands[$mode]['project']['id'] ?? null;
            $commands[$mode]['assignee'] = (array)($commands[$mode]['assignee'] ?? []);
            $commands[$mode]['assignee']['assignee_public_id'] = $commands[$mode]['assignee']['id'] ?? null;
        }
        $files = $this->decodeJson((string)($menu['files'] ?? ''), self::menuDefaults()['files']);
        return [
            'handle' => (string)$menu['handle'],
            'subscription_state' => (string)$menu['subscription_state'],
            'wait_minutes' => (int)$menu['wait_minutes'],
            'revision' => (int)$menu['revision'],
            'commands' => $commands,
            'files' => $files,
            'verification_deadline' => $menu['verification_deadline'],
            'test_replied_at' => $menu['test_replied_at'],
        ];
    }

    private function menuRow(int $organizationId): ?array
    {
        try {
            return (new \Module\Crm\OneCConnect\Repository\MenuRepository($this->pdo))->get($organizationId);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    public function mergeNotifications(array $stored): array
    {
        $defaults = self::notificationDefaults();
        $merged = $this->deepMerge($defaults, $stored);
        // A stored project block without a section keeps the accepted default.
        if (!isset($stored['projects'])) {
            $merged['projects'] = $defaults['projects'];
        }
        return $merged;
    }

    private function normalizeFlags(mixed $flags): ?array
    {
        if (!is_array($flags)) {
            return null;
        }
        if (array_diff(array_keys($flags), ['create', 'update', 'comment', 'skip_self']) !== []) {
            return null;
        }
        $out = [];
        foreach (['create', 'update', 'comment', 'skip_self'] as $key) {
            if (array_key_exists($key, $flags)) {
                if (!is_bool($flags[$key])) {
                    return null;
                }
                $out[$key] = $flags[$key];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $current @param array<string,mixed> $flags @return array<string,mixed> */
    private function applyLegacyFlags(array $current, array $flags): array
    {
        $derived = self::flagsFromNotifications($current);
        $events = (array)($current['events'] ?? []);
        $skip = (array)($current['skip_self'] ?? []);
        if (array_key_exists('create', $flags) && $flags['create'] !== $derived['create']) {
            $events['create'] = (bool)$flags['create'];
        }
        if (array_key_exists('comment', $flags) && $flags['comment'] !== $derived['comment']) {
            $events['comment'] = (bool)$flags['comment'];
        }
        if (array_key_exists('update', $flags) && $flags['update'] !== $derived['update']) {
            if ($flags['update']) {
                $events['assign'] = true;
                $events['status'] = true;
                if (empty($events['fields'])) {
                    $events['fields'] = self::notificationDefaults()['events']['fields'];
                }
            } else {
                $events['assign'] = false;
                $events['status'] = false;
                $events['fields'] = [];
            }
        }
        if (array_key_exists('skip_self', $flags) && $flags['skip_self'] !== $derived['skip_self']) {
            $value = (bool)$flags['skip_self'];
            $skip = ['create' => $value, 'assign' => $value, 'change' => $value];
        }
        $current['events'] = $events;
        $current['skip_self'] = $skip;
        return $this->finalizeNotifications($current);
    }

    /** @param array<string,mixed> $notifications @return array<string,mixed> */
    private function finalizeNotifications(array $notifications): array
    {
        $format = (array)($notifications['format'] ?? []);
        $preset = (string)($format['preset'] ?? 'original');
        if (in_array($preset, ['original', 'short'], true)) {
            $format['context_mode'] = 'paired';
            $format['lines'] = $preset === 'short'
                ? ['task_number', 'title', 'link']
                : ['client', 'task_number', 'project_number', 'title', 'link'];
        } else {
            $format['context_mode'] = (string)($format['context_mode'] ?? 'independent');
            if (!is_array($format['lines'] ?? null) || $format['lines'] === []) {
                $format['lines'] = ['client', 'task_number', 'project_number', 'title', 'link'];
            }
        }
        $notifications['format'] = $format;
        return $notifications;
    }

    /** @return array<string,mixed>|false */
    public function normalizeNotificationsInput(mixed $input, ?array $base = null): array|false
    {
        if (!is_array($input)) {
            return false;
        }
        $defaults = self::notificationDefaults();
        $unknown = array_diff(array_keys($input), ['events', 'skip_self', 'reassignment', 'format', 'projects']);
        if ($unknown !== []) {
            return false;
        }
        $out = [];
        if (array_key_exists('events', $input)) {
            if (!is_array($input['events'])) {
                return false;
            }
            $events = $input['events'];
            $unknown = array_diff(array_keys($events), ['create', 'assign', 'status', 'comment', 'fields']);
            if ($unknown !== []) {
                return false;
            }
            $clean = [];
            foreach (['create', 'assign', 'status', 'comment'] as $key) {
                if (array_key_exists($key, $events)) {
                    if (!is_bool($events[$key])) {
                        return false;
                    }
                    $clean[$key] = $events[$key];
                }
            }
            if (array_key_exists('fields', $events)) {
                if (!is_array($events['fields'])) {
                    return false;
                }
                $allowed = ['title', 'description', 'priority', 'dates', 'project', 'client'];
                $seenFields = [];
                foreach ($events['fields'] as $field) {
                    if (!is_string($field) || !in_array($field, $allowed, true) || in_array($field, $seenFields, true)) {
                        return false;
                    }
                    $seenFields[] = $field;
                }
                $clean['fields'] = array_values($seenFields);
            }
            $out['events'] = $clean;
        }
        if (array_key_exists('skip_self', $input)) {
            if (!is_array($input['skip_self'])) {
                return false;
            }
            $clean = [];
            foreach (['create', 'assign', 'change'] as $key) {
                if (array_key_exists($key, $input['skip_self'])) {
                    if (!is_bool($input['skip_self'][$key])) {
                        return false;
                    }
                    $clean[$key] = $input['skip_self'][$key];
                }
            }
            $out['skip_self'] = $clean;
        }
        if (array_key_exists('reassignment', $input)) {
            if (!in_array($input['reassignment'], ['current', 'both', 'previous'], true)) {
                return false;
            }
            $out['reassignment'] = $input['reassignment'];
        }
        if (array_key_exists('format', $input)) {
            if (!is_array($input['format'])) {
                return false;
            }
            $f = $input['format'];
            $unknown = array_diff(array_keys($f), ['preset', 'task_number', 'project_number', 'lines', 'labels', 'context_mode']);
            if ($unknown !== []) {
                return false;
            }
            $clean = [];
            if (array_key_exists('preset', $f)) {
                if (!in_array($f['preset'], ['original', 'short', 'custom'], true)) {
                    return false;
                }
                $clean['preset'] = $f['preset'];
            }
            if (array_key_exists('task_number', $f)) {
                if (!in_array($f['task_number'], ['key', 'public_id'], true)) {
                    return false;
                }
                $clean['task_number'] = $f['task_number'];
            }
            if (array_key_exists('project_number', $f)) {
                if (!in_array($f['project_number'], ['prefix', 'public_id'], true)) {
                    return false;
                }
                $clean['project_number'] = $f['project_number'];
            }
            if (array_key_exists('context_mode', $f)) {
                if (!in_array($f['context_mode'], ['paired', 'independent'], true)) {
                    return false;
                }
                $clean['context_mode'] = $f['context_mode'];
            }
            if (array_key_exists('labels', $f)) {
                if (!is_bool($f['labels'])) {
                    return false;
                }
                $clean['labels'] = $f['labels'];
            }
            if (array_key_exists('lines', $f)) {
                if (!is_array($f['lines'])) {
                    return false;
                }
                $allowed = ['client', 'task_number', 'project_number', 'project_title', 'event', 'status', 'title', 'link'];
                $lines = [];
                foreach ($f['lines'] as $line) {
                    if (!is_string($line) || !in_array($line, $allowed, true) || in_array($line, $lines, true)) {
                        return false;
                    }
                    $lines[] = $line;
                }
                $clean['lines'] = $lines;
            }
            $baseFormat = is_array($base['format'] ?? null) ? (array)$base['format'] : [];
            $effectiveFormat = array_merge([
                'preset' => 'original',
                'context_mode' => 'paired',
                'task_number' => 'key',
                'project_number' => 'prefix',
                'labels' => false,
            ], $baseFormat, $clean);
            $preset = (string)$effectiveFormat['preset'];
            if (in_array($preset, ['original', 'short'], true)) {
                if (($clean['context_mode'] ?? '') === 'independent') {
                    return false;
                }
                if (array_key_exists('preset', $clean)) {
                    $clean['context_mode'] = 'paired';
                }
                $effectiveFormat['context_mode'] = 'paired';
            }
            if ($preset === 'custom' && array_key_exists('lines', $clean)) {
                $lines = (array)$clean['lines'];
                if (!in_array('task_number', $lines, true) || !in_array('title', $lines, true)) {
                    return false;
                }
                if (in_array('link', $lines, true) && end($lines) !== 'link') {
                    return false;
                }
                if (!in_array('link', $lines, true)) {
                    return false;
                }
                if (($effectiveFormat['context_mode'] ?? 'paired') === 'paired') {
                    $hasClient = in_array('client', $lines, true);
                    $hasProject = in_array('project_number', $lines, true);
                    if ($hasClient !== $hasProject) {
                        return false;
                    }
                }
                if (in_array('project_title', $lines, true) && !in_array('project_number', $lines, true)) {
                    return false;
                }
            }
            if (($clean['lines'] ?? null) !== null) {
                $lines = (array)$clean['lines'];
                if (in_array('project_title', $lines, true) && !in_array('project_number', $lines, true)) {
                    return false;
                }
                if (($effectiveFormat['context_mode'] ?? 'paired') === 'paired'
                    && $preset === 'custom'
                    && (in_array('client', $lines, true) !== in_array('project_number', $lines, true))) {
                    return false;
                }
                if (in_array('link', $lines, true) && end($lines) !== 'link') {
                    return false;
                }
            }
            $out['format'] = $clean;
        }
        if (array_key_exists('projects', $input)) {
            if (!is_array($input['projects'])) {
                return false;
            }
            $p = $input['projects'];
            $unknown = array_diff(array_keys($p), ['enabled', 'events', 'recipients', 'members_added_only', 'skip_self']);
            if ($unknown !== []) {
                return false;
            }
            $clean = [];
            if (array_key_exists('enabled', $p)) {
                if (!is_bool($p['enabled'])) {
                    return false;
                }
                $clean['enabled'] = $p['enabled'];
            }
            if (array_key_exists('skip_self', $p)) {
                if (!is_bool($p['skip_self'])) {
                    return false;
                }
                $clean['skip_self'] = $p['skip_self'];
            }
            if (array_key_exists('members_added_only', $p)) {
                if (!is_bool($p['members_added_only'])) {
                    return false;
                }
                $clean['members_added_only'] = $p['members_added_only'];
            }
            $eventKeys = ['create', 'title', 'description', 'priority', 'client', 'prefix', 'dates', 'manager', 'team', 'members', 'status', 'complete', 'archive'];
            if (array_key_exists('events', $p)) {
                if (!is_array($p['events'])) {
                    return false;
                }
                $seenEvents = [];
                foreach ($p['events'] as $event) {
                    if (!is_string($event) || !in_array($event, $eventKeys, true) || in_array($event, $seenEvents, true)) {
                        return false;
                    }
                    $seenEvents[] = $event;
                }
                $clean['events'] = array_values($seenEvents);
            }
            if (array_key_exists('recipients', $p)) {
                if (!is_array($p['recipients'])) {
                    return false;
                }
                $allowedRoles = ['manager', 'creator', 'team_manager', 'members'];
                $recipients = [];
                foreach (['create', 'update', 'complete', 'archive'] as $group) {
                    if (!array_key_exists($group, $p['recipients'])) {
                        continue;
                    }
                    if (!is_array($p['recipients'][$group])) {
                        return false;
                    }
                    $roles = [];
                    foreach ($p['recipients'][$group] as $role) {
                        if (!is_string($role) || !in_array($role, $allowedRoles, true) || in_array($role, $roles, true)) {
                            return false;
                        }
                        $roles[] = $role;
                    }
                    $recipients[$group] = $roles;
                }
                $clean['recipients'] = $recipients;
            }
            $out['projects'] = $clean;
        }
        return $out;
    }

    private function deepMerge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = $this->deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    private function decodeJson(string $json, array $default): array
    {
        if ($json === '') {
            return $default;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : $default;
    }
}
