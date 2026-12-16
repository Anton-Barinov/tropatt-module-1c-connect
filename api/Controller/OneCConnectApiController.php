<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Controller;

use Api\Controller\Common\BaseController;
use Module\Crm\OneCConnect\Service\PublicCrmUrl;
use Api\System\Library\Connector\ConnectorCredentialStore;
use Api\System\Library\Container;
use Api\System\Library\Http\JsonResponse;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\DialogRepository;
use Module\Crm\OneCConnect\Repository\InboxRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use Module\Crm\OneCConnect\Repository\PreferencesRepository;
use Module\Crm\OneCConnect\Service\ActorFactory;
use Module\Crm\OneCConnect\Service\BindingService;
use Module\Crm\OneCConnect\Service\ConfigService;
use Module\Crm\OneCConnect\Service\Crypto;
use Module\Crm\OneCConnect\Service\DeliveryService;
use Module\Crm\OneCConnect\Service\HealthService;
use Module\Crm\OneCConnect\Service\ModuleLogService;
use Module\Crm\OneCConnect\Service\NotificationChannelProvider;
use Module\Crm\OneCConnect\Service\NotificationFormatter;
use Module\Crm\OneCConnect\Service\SubscriptionService;
use Module\Crm\OneCConnect\Service\WebhookService;

final class OneCConnectApiController extends BaseController
{
    private const FILE_TYPES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'pdf', 'txt', 'csv', 'rtf', 'doc', 'xls', 'ppt', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'zip', '7z', 'rar'];

    public function __construct(Container $container)
    {
        parent::__construct($container);
        try {
            $this->lang()->loadModuleTranslations('crm', 'one-c-connect');
        } catch (\Throwable) {
        }
    }

    private function mt(string $key, string $fallback): string
    {
        return $this->t('module.crm.one-c-connect.' . $key, $fallback);
    }

    private function pdo(): \PDO
    {
        return $this->container->get('db.pdo');
    }

    private function credentials(): ConnectorCredentialStore
    {
        return new ConnectorCredentialStore($this->pdo());
    }

    private function actor(): ?array
    {
        $auth = $this->user();
        if (!is_array($auth) || !isset($auth['user']) || !is_array($auth['user'])) {
            return null;
        }
        return $this->organizationScopedActor((array)$auth['user']);
    }

    private function organizationId(): int
    {
        return (int)($this->actor()['organization_id'] ?? 0);
    }

    private function configRepository(): ConfigRepository
    {
        return new ConfigRepository($this->pdo());
    }

    private function bindingRepository(): BindingRepository
    {
        return new BindingRepository($this->pdo());
    }

    private function logService(): ModuleLogService
    {
        return ModuleLogService::shared();
    }

    private function configService(): ConfigService
    {
        return new ConfigService(
            $this->pdo(),
            $this->configRepository(),
            $this->bindingRepository(),
            $this->credentials()
        );
    }

    private function bindingService(): BindingService
    {
        return new BindingService(
            $this->pdo(),
            $this->configRepository(),
            $this->bindingRepository(),
            $this->credentials()
        );
    }

    private function menuRepository(): MenuRepository
    {
        return new MenuRepository($this->pdo());
    }

    private function subscriptionService(): SubscriptionService
    {
        return new SubscriptionService(
            $this->pdo(),
            $this->configRepository(),
            $this->bindingRepository(),
            $this->menuRepository(),
            $this->credentials()
        );
    }

    private function deliveryService(): DeliveryService
    {
        $pdo = $this->pdo();
        return new DeliveryService(
            $pdo,
            $this->container,
            $this->configRepository(),
            $this->bindingRepository(),
            new OutboxRepository($pdo),
            new PreferencesRepository($pdo),
            new ActorFactory($pdo, $this->container->get('service.authz')),
            $this->credentials()
        );
    }

    private function guard(): ?JsonResponse
    {
        $contextError = $this->rejectInvalidOrganizationContext();
        if ($contextError !== null) {
            return $contextError;
        }
        if ($this->actor() === null || $this->organizationId() <= 0) {
            return $this->error('ORGANIZATION_REQUIRED', $this->t('common/messages.forbidden'), 403);
        }
        return null;
    }

    public function getConfig(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $org = $this->organizationId();
        $service = $this->configService();
        $config = $service->publicConfig($org);
        $menu = $this->menuRepository()->ensure($org, ConfigService::menuDefaults());
        $config['menu'] = $this->publicMenu($menu);
        $config['can_manage'] = $this->canManage();
        $config['can_run_jobs'] = $this->canRunJobs();
        $config['request_id_required'] = true;
        return $this->success('ONEC_CONFIG', $this->t('common/messages.ok'), $config);
    }

    public function savePublicUrl(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage() || !$this->canRunJobs()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('PUT /public-url', $input, function () use ($input): JsonResponse {
            $org = $this->organizationId();
            $store = new PublicCrmUrl($this->pdo());
            if (!is_string($input['url'] ?? null) || ($input['confirmed'] ?? null) !== true
                || !is_string($input['previous'] ?? null)) {
                return $this->configError('invalid_config');
            }
            $url = PublicCrmUrl::normalize($input['url']);
            if ($input['url'] !== '' && !PublicCrmUrl::matchesInstallation(
                $input['url'], (string)($this->request()->server['HTTP_ORIGIN'] ?? $this->request()->header('Origin')),
                (string)($this->request()->server['HTTP_HOST'] ?? ''), (string)($this->request()->server['SCRIPT_NAME'] ?? '')
            )) {
                return $this->configError('public_url_invalid');
            }
            $menu = $this->menuRepository()->get($org);
            if (($menu['subscription_state'] ?? 'disabled') !== 'disabled') {
                return $this->configError('public_url_menu');
            }
            $previous = $input['previous'] === '' ? null : $input['previous'];
            if (!$store->save($org, $url, $previous)) {
                return $this->configError('revision_conflict');
            }
            return $this->success('ONEC_PUBLIC_URL_SAVED', $this->t('common/messages.ok'), ['url' => $url]);
        });
    }

    public function saveConfig(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('PUT /config', $input, function () use ($input): JsonResponse {
            $allowed = ['revision', 'request_id', 'target', 'profile_id', 'line_id', 'bot_author_id', 'login', 'password', 'credentials', 'flags', 'notifications', 'custom_profile'];
            $unknown = array_diff(array_keys($input), $allowed);
            if ($unknown !== []) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['config' => [$this->mt('unexpected_fields', 'Переданы неизвестные параметры.')]]);
            }
            $result = $this->configService()->save(
                $this->organizationId(),
                (int)$this->actor()['id'],
                $input,
                (int)($input['revision'] ?? 0),
                (string)($input['target'] ?? 'current')
            );
            if (empty($result['ok'])) {
                return $this->configError($result['error'] ?? 'invalid_config');
            }
            $config = $result['config'];
            if (!empty($result['warning'])) {
                $config['warning'] = (string)$result['warning'];
            }
            return $this->success('ONEC_CONFIG_SAVED', $this->t('common/messages.ok'), $config);
        });
    }

    public function applyDraft(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /config/apply', $input, function () use ($input): JsonResponse {
            $unknown = array_diff(array_keys($input), ['revision', 'request_id']);
            if ($unknown !== []) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['config' => [$this->mt('unexpected_fields', 'Переданы неизвестные параметры.')]]);
            }
            $result = $this->configService()->applyDraft(
                $this->organizationId(),
                (int)$this->actor()['id'],
                (int)($input['revision'] ?? 0)
            );
            if (empty($result['ok'])) {
                return $this->configError($result['error'] ?? 'apply_failed');
            }
            $config = $result['config'];
            if (!empty($result['warning'])) {
                $config['warning'] = (string)$result['warning'];
            }
            if (!empty($result['menu_was_enabled'])) {
                $config['menu_was_enabled'] = true;
            }
            return $this->success('ONEC_CONFIG_APPLIED', $this->mt('config_applied', 'Подключение переключено на проверенный черновик.'), $config);
        });
    }

    public function discardDraft(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        $ifMatch = trim((string)($this->request()->headers['If-Match'] ?? $this->request()->headers['if-match'] ?? ''), " \t\n\r\0\x0B\"");
        $revisionRaw = $ifMatch !== '' ? $ifMatch : (string)($input['revision'] ?? '');
        $revision = $revisionRaw !== '' && ctype_digit($revisionRaw) ? (int)$revisionRaw : 0;
        return $this->withRequest('DELETE /config/draft', $input + ['revision' => $revision], function () use ($revision): JsonResponse {
            $draft = $this->configRepository()->getDraft($this->organizationId());
            if ($draft !== null && $revision > 0
                && $revision !== (int)$draft['pending_revision'] && $revision !== (int)$draft['base_revision']) {
                return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409);
            }
            $this->configService()->discardDraft($this->organizationId());
            return $this->success('ONEC_DRAFT_DELETED', $this->t('common/messages.ok'), $this->configService()->publicConfig($this->organizationId()));
        });
    }

    public function check(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /check', $input, function () use ($input): JsonResponse {
            $revision = (int)($input['revision'] ?? 0);
            $target = (string)($input['target'] ?? 'current');
            $result = $this->configService()->check($this->organizationId(), $revision, $target);
            if (empty($result['ok']) && isset($result['error']) && !isset($result['checks'])) {
                return $this->configError((string)$result['error']);
            }
            $ok = !empty($result['ok']);
            return $this->success(
                $ok ? 'ONEC_CHECK' : 'ONEC_CHECK_FAILED',
                $ok ? $this->t('common/messages.ok') : $this->mt('config_check_failed', 'Проверка подключения не пройдена. Проверьте отмеченные пункты и повторите.'),
                [
                    'ok' => $ok,
                    'checks' => $result['checks'] ?? [],
                    'checked_at' => $result['checked_at'] ?? gmdate('c'),
                    'config' => $this->configService()->publicConfig($this->organizationId()),
                ]
            );
        });
    }

    public function discover(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /discover', $input, function () use ($input): JsonResponse {
            $result = $this->configService()->discover($this->organizationId(), $input);
            if (empty($result['ok'])) {
                return $this->configError((string)($result['error'] ?? 'discover_failed'));
            }
            return $this->success('ONEC_DISCOVER', $this->t('common/messages.ok'), [
                'lines' => $result['lines'] ?? [],
                'specialists' => $result['specialists'] ?? [],
                'specialists_supported' => (bool)($result['specialists_supported'] ?? false),
                'transport' => (string)($result['transport'] ?? 'rest'),
            ]);
        });
    }

    public function sendTest(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /test', $input, function () use ($input): JsonResponse {
            $result = $this->configService()->sendTest(
                $this->organizationId(),
                (string)($input['binding_id'] ?? ''),
                (int)$this->actor()['id'],
                array_key_exists('revision', $input) ? (int)$input['revision'] : null,
                array_key_exists('binding_revision', $input) ? (int)$input['binding_revision'] : null
            );
            if (empty($result['ok'])) {
                return $this->configError($result['error'] ?? 'test_failed', (int)($result['http_status'] ?? 0));
            }
            return $this->success('ONEC_TEST_SENT', $this->t('common/messages.ok'), [
                'test_id' => $result['test_id'],
                'delivery' => $result['delivery'] ?? 'sent',
            ]);
        });
    }

    public function confirmTest(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /test/confirm', $input, function () use ($input): JsonResponse {
            $result = $this->configService()->confirmTest(
                $this->organizationId(),
                (string)($input['test_id'] ?? ''),
                (int)$this->actor()['id'],
                array_key_exists('revision', $input) ? (int)$input['revision'] : null
            );
            if (empty($result['ok'])) {
                return $this->configError($result['error'] ?? 'confirm_failed');
            }
            return $this->success('ONEC_TEST_CONFIRMED', $this->t('common/messages.ok'), [
                'confirmed_at' => $result['confirmed_at'] ?? null,
                'config' => $this->configService()->publicConfig($this->organizationId()),
            ]);
        });
    }

    public function setNotifications(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /notifications', $input, function () use ($input): JsonResponse {
            $revision = (int)($input['revision'] ?? 0);
            if (array_key_exists('notifications', $input)) {
                $result = $this->configService()->setNotifications($this->organizationId(), $revision, $input['notifications']);
                if (empty($result['ok'])) {
                    return $this->configError($result['error'] ?? 'invalid_notifications');
                }
                $revision = (int)($result['config']['revision'] ?? $revision + 1);
            }
            if (!array_key_exists('active', $input)) {
                return $this->success('ONEC_NOTIFICATIONS_SAVED', $this->t('common/messages.ok'), $this->configService()->publicConfig($this->organizationId()));
            }
            if (!is_bool($input['active'])) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['active' => ['Expected boolean']]);
            }
            $result = $this->configService()->setActive(
                $this->organizationId(),
                (bool)$input['active'],
                $revision,
                (int)$this->actor()['id']
            );
            if (empty($result['ok'])) {
                return $this->configError($result['error'] ?? 'activation_failed');
            }
            return $this->success('ONEC_NOTIFICATIONS_UPDATED', $this->t('common/messages.ok'), $result['config']);
        });
    }

    public function previewNotifications(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->bodyInput();
        $format = is_array($input['format'] ?? null)
            ? array_replace_recursive(ConfigService::notificationDefaults()['format'], $input['format'])
            : ConfigService::notificationDefaults()['format'];
        $base = (new PublicCrmUrl($this->pdo()))->get($this->organizationId());
        $link = $base === null ? '' : $base . '/web/index.php?route=task-detail&task_public_id=tsk_EXAMPLE';
        $samples = [
            ['label' => 'client_and_project', 'client_title' => $this->mt('sample_client', 'ООО Пример'), 'client_visible' => true, 'project_title' => $this->mt('sample_project', 'Сервисное обслуживание'), 'project_number' => 'OPS', 'project_public_id' => 'prj_EXAMPLE', 'project_visible' => true],
            ['label' => 'client_only', 'client_title' => $this->mt('sample_client', 'ООО Пример'), 'client_visible' => true, 'project_title' => '', 'project_number' => '', 'project_visible' => false],
            ['label' => 'project_only', 'client_title' => '', 'client_visible' => false, 'project_title' => $this->mt('sample_project', 'Сервисное обслуживание'), 'project_number' => 'OPS', 'project_public_id' => 'prj_EXAMPLE', 'project_visible' => true],
            ['label' => 'none', 'client_title' => '', 'client_visible' => false, 'project_title' => '', 'project_number' => '', 'project_visible' => false],
        ];
        $out = [];
        foreach ($samples as $sample) {
            $task = array_merge($sample, [
                'task_key' => 'OPS-42',
                'task_public_id' => 'tsk_EXAMPLE',
                'title' => $this->mt('sample_task', 'Сверить акт'),
                'status_title' => $this->mt('sample_status', 'В работе'),
            ]);
            $out[] = [
                'label' => $sample['label'],
                'text' => NotificationFormatter::formatTask($task, $format, false, $this->mt('sample_event_task', 'Задача изменена'), $link, allowNoLink: $base === null)['text'],
            ];
        }
        $out[] = [
            'label' => 'previous_assignee',
            'text' => NotificationFormatter::formatTask([
                'task_key' => 'OPS-42', 'task_public_id' => 'tsk_EXAMPLE', 'title' => $this->mt('sample_task', 'Сверить акт'),
                'client_title' => '', 'client_visible' => false, 'project_title' => '', 'project_visible' => false,
            ], $format, true, $this->mt('sample_event_previous', 'Вы больше не исполнитель'), $link, allowNoLink: $base === null)['text'],
        ];
        $out[] = [
            'label' => 'project',
            'text' => NotificationFormatter::formatProject([
                'title' => $this->mt('sample_project', 'Сервисное обслуживание'), 'project_number' => 'OPS', 'project_public_id' => 'prj_EXAMPLE',
            ], $format, $this->mt('sample_event_project', 'Изменены сроки проекта'), str_replace('task-detail&task_public_id=tsk_EXAMPLE', 'project-detail&project_public_id=prj_EXAMPLE', $link), allowNoLink: $base === null)['text'],
        ];
        return $this->success('ONEC_NOTIFICATION_PREVIEW', $this->t('common/messages.ok'), ['samples' => $out]);
    }

    public function listBindings(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->request()->allInput();
        $result = $this->bindingService()->list(
            $this->organizationId(),
            (string)($input['q'] ?? ''),
            (string)($input['state'] ?? 'all'),
            (int)($input['page'] ?? 1),
            (int)($input['limit'] ?? 25)
        );
        return $this->success('ONEC_BINDINGS', $this->t('common/messages.ok'), $result);
    }

    public function createBinding(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /bindings', $input, function () use ($input): JsonResponse {
            $result = $this->bindingService()->create(
                $this->organizationId(),
                $input,
                (int)($this->actor()['id'] ?? 0),
                isset($input['suggestion_request_id']) ? (string)$input['suggestion_request_id'] : null
            );
            if (empty($result['ok'])) {
                return $this->bindingError($result['error'] ?? 'binding_failed');
            }
            return $this->success('ONEC_BINDING_CREATED', $this->t('common/messages.ok'), [
                'binding' => $result['binding'],
                'verified' => (bool)($result['verified'] ?? false),
            ], 201);
        });
    }

    public function bindingCandidates(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $result = $this->bindingService()->candidates($this->organizationId());
        if (empty($result['ok'])) {
            return $this->bindingError((string)($result['error'] ?? 'lookup_failed'));
        }
        return $this->success('ONEC_BINDING_CANDIDATES', $this->t('common/messages.ok'), [
            'result' => (string)($result['result'] ?? 'manual_only'),
            'reason' => isset($result['reason']) ? (string)$result['reason'] : null,
            'items' => array_values((array)($result['items'] ?? [])),
            'occupied' => array_values((array)($result['occupied'] ?? [])),
            'total' => (int)($result['total'] ?? 0),
        ]);
    }

    public function suggestBinding(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /bindings/suggest', $input, function () use ($input): JsonResponse {
            $result = $this->bindingService()->suggest(
                $this->organizationId(),
                (string)($input['user_public_id'] ?? ''),
                (string)($input['revision'] ?? '')
            );
            if (empty($result['ok'])) {
                return $this->bindingError($result['error'] ?? 'lookup_failed');
            }
            $result['suggestion_request_id'] = strtolower(trim((string)($input['request_id'] ?? '')));
            $result['user_public_id'] = (string)($input['user_public_id'] ?? '');
            $configRow = $this->configRepository()->get($this->organizationId());
            $result['config_revision'] = $configRow !== null ? (int)$configRow['revision'] : 0;
            return $this->success('ONEC_BINDING_SUGGEST', $this->t('common/messages.ok'), $result);
        });
    }

    public function updateBinding(array $params = []): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        $publicId = (string)($params['id'] ?? '');
        return $this->withRequest('PATCH /bindings/' . $publicId, $input + ['id' => $publicId], function () use ($publicId, $input): JsonResponse {
            $result = $this->bindingService()->update(
                $this->organizationId(),
                $publicId,
                $input,
                (int)($input['revision'] ?? 0)
            );
            if (empty($result['ok'])) {
                return $this->bindingError($result['error'] ?? 'binding_failed');
            }
            return $this->success('ONEC_BINDING_UPDATED', $this->t('common/messages.ok'), ['binding' => $result['binding']]);
        });
    }

    public function deleteBinding(array $params = []): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        $publicId = (string)($params['id'] ?? '');
        $ifMatch = trim((string)($this->request()->headers['If-Match'] ?? $this->request()->headers['if-match'] ?? ''), " \t\n\r\0\x0B\"");
        $revisionRaw = $ifMatch !== '' ? $ifMatch : (string)($input['revision'] ?? '');
        if ($revisionRaw === '' || !ctype_digit($revisionRaw)) {
            return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['revision' => ['Expected revision or If-Match']]);
        }
        $revision = (int)$revisionRaw;
        return $this->withRequest('DELETE /bindings/' . $publicId, $input + ['id' => $publicId], function () use ($publicId, $revision): JsonResponse {
            $result = $this->bindingService()->delete($this->organizationId(), $publicId, $revision);
            if (empty($result['ok'])) {
                return $this->bindingError($result['error'] ?? 'binding_failed');
            }
            return $this->success('ONEC_BINDING_DELETED', $this->t('common/messages.ok'), [
                'bindings' => $this->bindingService()->list($this->organizationId(), '', 'all', 1, 25),
            ]);
        });
    }

    public function getMenu(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $menu = $this->menuRepository()->ensure($this->organizationId(), ConfigService::menuDefaults());
        return $this->success('ONEC_MENU', $this->t('common/messages.ok'), $this->publicMenu($menu));
    }

    public function menuOptions(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->request()->allInput();
        $kind = (string)($input['kind'] ?? 'project');
        $q = trim(mb_substr((string)($input['q'] ?? ''), 0, 100, 'UTF-8'));
        $page = max(1, (int)($input['page'] ?? 1));
        $limit = min(50, max(1, (int)($input['limit'] ?? 20)));
        $options = [];
        $total = 0;
        if ($kind === 'project') {
            $list = $this->container->get('service.project')->list([
                'limit' => $limit,
                'page' => $page,
                'search' => $q,
                'sort' => 'title',
                'order' => 'ASC',
            ], $this->actor());
            foreach ((array)($list['items'] ?? []) as $project) {
                $options[] = [
                    'public_id' => (string)($project['public_id'] ?? ''),
                    'title' => (string)($project['title'] ?? ''),
                    'task_key_prefix' => (string)($project['task_key_prefix'] ?? ''),
                ];
            }
            $total = (int)($list['meta']['pagination']['total'] ?? count($options));
        } elseif ($kind === 'status') {
            $stmt = $this->pdo()->prepare('SELECT code, title, is_closed FROM statuses WHERE scope = :scope
                AND (organization_id = :org OR organization_id IS NULL) AND is_active = 1 ORDER BY sort_order ASC, code ASC');
            $stmt->execute(['scope' => 'task', 'org' => $this->organizationId()]);
            $all = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $total = count($all);
            foreach (array_slice($all, ($page - 1) * $limit, $limit) as $status) {
                $options[] = [
                    'code' => (string)$status['code'],
                    'title' => (string)$status['title'],
                    'is_closed' => (bool)$status['is_closed'],
                    'is_success' => \Api\System\Library\Support\TaskStatusSemantics::isSuccessfulCompletion($this->pdo(), (string)$status['code']),
                ];
            }
        } elseif ($kind === 'assignee') {
            $where = ' WHERE om.organization_id = :org AND u.deleted_at IS NULL AND u.is_active = 1 AND u.is_external = 0';
            $params = ['org' => $this->organizationId()];
            if ($q !== '') {
                $where .= ' AND (u.full_name LIKE :q_name OR u.login LIKE :q_login)';
                $params['q_name'] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
                $params['q_login'] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            }
            $countStmt = $this->pdo()->prepare('SELECT COUNT(*) FROM users u JOIN organization_memberships om ON om.user_id = u.id' . $where);
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();
            $offset = ($page - 1) * $limit;
            $sql = 'SELECT u.public_id, u.full_name, u.login FROM users u
                JOIN organization_memberships om ON om.user_id = u.id' . $where
                . ' ORDER BY u.full_name ASC, u.public_id ASC LIMIT ' . $limit . ' OFFSET ' . $offset;
            $stmt = $this->pdo()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $userRow) {
                $options[] = [
                    'public_id' => (string)$userRow['public_id'],
                    'title' => (string)($userRow['full_name'] !== '' ? $userRow['full_name'] : $userRow['login']),
                    'login' => (string)$userRow['login'],
                ];
            }
        } elseif ($kind === 'file_type') {
            $total = count(self::FILE_TYPES);
            foreach (array_slice(self::FILE_TYPES, ($page - 1) * $limit, $limit) as $type) {
                $options[] = ['key' => $type, 'title' => strtoupper($type)];
            }
        }
        return $this->success('ONEC_MENU_OPTIONS', $this->t('common/messages.ok'), [
            'kind' => $kind,
            'items' => $options,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ]);
    }

    public function saveMenu(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('PUT /menu', $input, function () use ($input): JsonResponse {
            $menu = $this->menuRepository()->ensure($this->organizationId(), ConfigService::menuDefaults());
            $revision = (int)($input['revision'] ?? 0);
            if ($revision !== (int)$menu['revision']) {
                return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409, [], [
                    'menu' => $this->publicMenu($menu),
                ]);
            }
            $wait = (int)($input['wait_minutes'] ?? $menu['wait_minutes']);
            if ($wait < 5 || $wait > 60) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['wait_minutes' => ['Expected 5..60']]);
            }
            $briefKeys = ['project_public_id', 'new_code', 'finish_code'];
            $hasBrief = array_intersect(array_keys($input), $briefKeys) !== [];
            $unknownTop = array_diff(array_keys($input), array_merge(['revision', 'request_id', 'wait_minutes', 'commands', 'files', 'route', '_route_', 'lang', 'locale'], $briefKeys));
            if ($unknownTop !== []) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['menu' => [$this->mt('invalid_menu_fields', 'Неизвестные параметры меню.')]]);
            }
            $currentCommands = json_decode((string)($menu['commands'] ?? ''), true);
            if (!is_array($currentCommands)) $currentCommands = ConfigService::menuDefaults()['commands'];
            $currentFiles = json_decode((string)($menu['files'] ?? ''), true);
            if (!is_array($currentFiles)) $currentFiles = ConfigService::menuDefaults()['files'];
            $commands = null;
            $files = null;
            if ($hasBrief && !array_key_exists('commands', $input)) {
                $defaults = ConfigService::menuDefaults()['commands'];
                if (array_map('json_encode', $currentCommands) !== array_map('json_encode', $defaults)) {
                    return $this->error('REVISION_CONFLICT', $this->mt('menu_full_schema_required', 'Меню уже настроено в полной схеме. Перечитайте настройки и сохраните полную форму.'), 409, [], [
                        'menu' => $this->publicMenu($menu),
                    ]);
                }
                $briefInput = $defaults;
                $projectPublic = array_key_exists('project_public_id', $input) ? trim((string)($input['project_public_id'] ?? '')) : '';
                if ($projectPublic !== '') {
                    if ($this->container->get('service.project')->get($projectPublic, $this->actor()) === null) {
                        return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['project_public_id' => [$this->mt('invalid_menu_project_fixed', 'Выберите доступный проект для фиксированного режима.')]]);
                    }
                    foreach (['new', 'finish'] as $mode) {
                        $briefInput[$mode]['project'] = ['mode' => 'fixed', 'id' => $projectPublic, 'allowed_ids' => null, 'allow_none' => true];
                    }
                }
                if (array_key_exists('new_code', $input)) {
                    $briefInput['new']['status']['default_code'] = trim((string)($input['new_code'] ?? ''));
                }
                if (array_key_exists('finish_code', $input)) {
                    $briefInput['finish']['status']['default_code'] = trim((string)($input['finish_code'] ?? ''));
                }
                $commands = $this->normalizeMenuCommands($briefInput, $defaults);
                if (is_string($commands)) {
                    return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['commands' => [$commands]]);
                }
            } elseif ($hasBrief) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['commands' => [$this->mt('invalid_menu_fields', 'Неизвестные параметры меню.')]]);
            }
            if (array_key_exists('commands', $input)) {
                $commands = $this->normalizeMenuCommands($input['commands'], $currentCommands);
                if (is_string($commands)) {
                    return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['commands' => [$commands]]);
                }
            }
            if (array_key_exists('files', $input)) {
                $files = $this->normalizeMenuFiles($input['files'], $currentFiles);
                if (is_string($files)) {
                    return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['files' => [$files]]);
                }
            }
            if (is_array($files) && !empty($files['enabled'])) {
                $configRow = $this->configRepository()->get($this->organizationId());
                $profile = \Module\Crm\OneCConnect\Config\ProfileRegistry::fromConfig($configRow ?? []);
                if ($profile === null || empty($profile['capabilities']['file_download'])) {
                    return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, [
                        'files' => [$this->mt('warning_files_profile', 'Профиль файлового узла не подтверждён. Текстовые команды доступны без файлов.')],
                    ]);
                }
            }
            if (is_array($commands) && empty($commands['new']['enabled']) && empty($commands['finish']['enabled'])
                && in_array((string)$menu['subscription_state'], ['registering', 'verifying', 'active'], true)) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, [
                    'commands' => [$this->mt('warning_no_commands', 'Обе команды отключены. Сначала отключите меню, чтобы не оставлять линию без обработчика.')],
                ]);
            }
            $set = ['wait_minutes' => $wait];
            if (is_array($commands)) {
                $set['commands'] = json_encode($commands, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if (is_array($files)) {
                $set['files'] = json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if (!$this->menuRepository()->update($this->organizationId(), $revision, $set)) {
                return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409);
            }
            return $this->success('ONEC_MENU_SAVED', $this->t('common/messages.ok'), $this->publicMenu($this->menuRepository()->get($this->organizationId())));
        });
    }

    public function menuSubscription(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        $menuRow = $this->menuRepository()->ensure($this->organizationId(), ConfigService::menuDefaults());
        $revisionInput = $input['revision'] ?? null;
        if (!is_int($revisionInput) && !(is_string($revisionInput) && ctype_digit($revisionInput))) {
            return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['revision' => ['Expected revision']]);
        }
        if ((int)$revisionInput !== (int)$menuRow['revision']) {
            return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409, [], [
                'menu' => $this->publicMenu($menuRow),
            ]);
        }
        return $this->withRequest('POST /menu/subscription', $input, function () use ($input): JsonResponse {
            $action = (string)($input['action'] ?? '');
            $service = $this->subscriptionService();
            $result = match ($action) {
                'enable' => $service->enable($this->organizationId(), (string)($input['binding_id'] ?? '')),
                'confirm' => $service->confirm($this->organizationId()),
                'disable' => $service->disable($this->organizationId()),
                'rotate' => $service->rotate($this->organizationId()),
                'check' => $service->check($this->organizationId()),
                default => ['ok' => false, 'error' => 'unknown_action'],
            };
            if (empty($result['ok'])) {
                return $this->error(strtoupper((string)($result['error'] ?? 'SUBSCRIPTION_FAILED')), $this->subscriptionMessage((string)($result['error'] ?? '')), 409, [], [
                    'state' => $result['state'] ?? null,
                ]);
            }
            return $this->success('ONEC_SUBSCRIPTION', $this->t('common/messages.ok'), [
                'state' => $result['state'] ?? null,
                'warning' => $result['warning'] ?? null,
                'menu' => $this->publicMenu($this->menuRepository()->get($this->organizationId())),
            ]);
        });
    }

    public function health(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $pdo = $this->pdo();
        $service = new HealthService(
            $pdo,
            $this->configRepository(),
            $this->bindingRepository(),
            new OutboxRepository($pdo),
            new InboxRepository($pdo),
            $this->menuRepository(),
            new DialogRepository($pdo)
        );
        $summary = $service->summarize($this->organizationId());
        $summary['can_manage_url'] = $this->canManage() && $this->canRunJobs();
        return $this->success('ONEC_HEALTH', $this->t('common/messages.ok'), $summary);
    }

    public function logs(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->request()->allInput();
        $level = (string)($input['level'] ?? 'all');
        $search = (string)($input['q'] ?? '');
        $limit = (int)($input['limit'] ?? 200);
        $result = $this->logService()->tail($limit, $level, $search);
        return $this->success('ONEC_LOGS', $this->t('common/messages.ok'), [
            'entries' => $result['entries'],
            'meta' => $result['meta'],
            'filters' => [
                'level' => strtoupper(trim($level)) !== '' ? strtoupper(trim($level)) : 'ALL',
                'q' => trim($search),
                'limit' => max(1, min(500, $limit)),
            ],
            'can_clear' => $this->canManage(),
        ]);
    }

    public function clearLogs(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canManage()) {
            return $this->error('FORBIDDEN', $this->t('common/messages.forbidden'), 403);
        }
        $input = $this->bodyInput();
        return $this->withRequest('POST /logs/clear', $input, function (): JsonResponse {
            $cleared = $this->logService()->clear();
            if (!$cleared) {
                return $this->error('LOG_CLEAR_FAILED', $this->mt('log_clear_failed', 'Не удалось очистить журнал модуля.'), 500);
            }
            $actorId = (int)($this->actor()['id'] ?? 0);
            $this->logService()->info('log.cleared', 'Журнал модуля очищен', [
                'actor_id' => $actorId,
            ], $this->organizationId());
            $result = $this->logService()->tail(200, 'all', '');
            return $this->success('ONEC_LOGS_CLEARED', $this->t('common/messages.ok'), [
                'entries' => $result['entries'],
                'meta' => $result['meta'],
                'can_clear' => true,
            ]);
        });
    }

    public function runJobs(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->canRunJobs()) {
            return $this->error('FORBIDDEN', $this->mt('jobs_root_required', 'Ручной запуск очереди доступен только суперпользователю в активной организации.'), 403);
        }
        $actor = $this->actor();
        $input = $this->bodyInput();
        return $this->withRequest('POST /jobs/run', $input, function () use ($actor): JsonResponse {
            $result = $this->deliveryService()->run($this->organizationId(), 20);
            $this->configRepository()->diagnose($this->organizationId(), 'manual', 'manual', 0);
            $this->logService()->info('jobs.manual', 'Ручной запуск обработки очереди', [
                'actor_id' => (int)($actor['id'] ?? 0),
                'processed' => (int)($result['delivery']['processed'] ?? 0),
                'sent' => (int)($result['delivery']['sent'] ?? 0),
                'retried' => (int)($result['delivery']['retried'] ?? 0),
                'failed' => (int)($result['delivery']['failed'] ?? 0),
                'suppressed' => (int)($result['delivery']['suppressed'] ?? 0),
                'uncertain' => (int)($result['delivery']['uncertain'] ?? 0),
                'facts_transferred' => (int)($result['facts']['transferred'] ?? 0),
            ], $this->organizationId());
            return $this->success('ONEC_JOBS_RUN', $this->t('common/messages.ok'), $result);
        });
    }

    public function findOperation(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->request()->allInput();
        $requestId = strtolower(trim((string)($input['request_id'] ?? '')));
        $method = (string)($input['method'] ?? '');
        $path = (string)($input['path'] ?? '');
        $route = trim($method . ' ' . $path);
        $row = $this->configRepository()->findRequestKey($this->organizationId(), (int)$this->actor()['id'], $route, $requestId);
        if ($row === null) {
            return $this->error('NOT_FOUND', $this->t('common/messages.not_found', 'Not found'), 404);
        }
        return $this->success('ONEC_OPERATION', $this->t('common/messages.ok'), $this->operationPayload($row));
    }

    public function getOperation(array $params = []): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $id = (string)($params['id'] ?? '');
        $stmt = $this->pdo()->prepare('SELECT * FROM mod_crm_one_c_connect_request_keys WHERE organization_id = :org AND request_id = :id AND actor_id = :actor LIMIT 1');
        $stmt->execute(['org' => $this->organizationId(), 'id' => strtolower($id), 'actor' => (int)$this->actor()['id']]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return $this->error('NOT_FOUND', $this->t('common/messages.not_found', 'Not found'), 404);
        }
        return $this->success('ONEC_OPERATION', $this->t('common/messages.ok'), $this->operationPayload($row));
    }

    public function getPreferences(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $organizationId = $this->organizationId();
        $userId = (int)($this->actor()['id'] ?? 0);
        $provider = new NotificationChannelProvider($this->pdo());
        $rows = $provider->rows($organizationId, $userId);
        $binding = $this->bindingRepository()->getByUser($organizationId, $userId);
        $available = $binding !== null && (bool)$binding['active'];
        return $this->success('ONEC_PREFERENCES', $this->t('common/messages.ok'), [
            'channel' => [
                'id' => 'one_c_connect',
                'label' => '1С-Коннект',
                'revision' => $provider->revision($organizationId, $userId),
                'available' => $available,
                'reason' => $binding === null ? 'binding_missing' : ($available ? null : 'binding_paused'),
                'rows' => $rows,
            ],
        ]);
    }

    public function savePreferences(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->bodyInput();
        return $this->withRequest('PATCH /me/preferences', $input, function () use ($input): JsonResponse {
            $organizationId = $this->organizationId();
            $userId = (int)($this->actor()['id'] ?? 0);
            $channel = $input['module_channels'][0] ?? $input['channel'] ?? null;
            if (!is_array($channel) || (string)($channel['id'] ?? '') !== 'one_c_connect') {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['module_channels' => [$this->mt('channel_entry_required', 'Передайте настройки канала 1С-Коннект.')]]);
            }
            $rows = $channel['rows'] ?? null;
            if (!is_array($rows)) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['rows' => [$this->mt('channel_rows_invalid', 'Список категорий заполнен неверно.')]]);
            }
            $provider = new NotificationChannelProvider($this->pdo());
            $current = $provider->revision($organizationId, $userId);
            $revision = array_key_exists('revision', $channel) ? $channel['revision'] : $current;
            if (!is_int($revision) || $revision < 0) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['revision' => ['Expected non-negative integer']]);
            }
            $ownTransaction = !$this->pdo()->inTransaction();
            if ($ownTransaction) {
                $this->pdo()->beginTransaction();
            }
            try {
                $result = $provider->save($organizationId, $userId, $rows, $revision, $this->pdo());
                if (is_string($result)) {
                    if ($ownTransaction && $this->pdo()->inTransaction()) {
                        $this->pdo()->rollBack();
                    }
                    if ($result === 'REVISION_CONFLICT') {
                        return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409, [], [
                            'reason' => 'revision_conflict',
                        ]);
                    }
                    if ($result === 'MODULE_CHANNEL_NOT_AVAILABLE') {
                        return $this->error('FORBIDDEN', $this->mt('matrix_unavailable', 'Обратитесь к администратору для привязки профиля 1С-Коннект.'), 403, [], [
                            'reason' => 'binding_required',
                        ]);
                    }
                    return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['rows' => [$this->mt('channel_rows_invalid', 'Список категорий заполнен неверно.')]]);
                }
                if ($ownTransaction && $this->pdo()->inTransaction()) {
                    $this->pdo()->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTransaction && $this->pdo()->inTransaction()) {
                    $this->pdo()->rollBack();
                }
                throw $e;
            }
            return $this->getPreferences();
        });
    }

    public function getPersonalProjects(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $organizationId = $this->organizationId();
        $binding = $this->bindingRepository()->getByUser($organizationId, (int)($this->actor()['id'] ?? 0));
        if ($binding === null || !(bool)$binding['active']) {
            return $this->error('BINDING_REQUIRED', $this->mt('binding_required', 'Сначала привяжите профиль к 1С-Коннект.'), 403);
        }
        $input = $this->request()->allInput();
        $rawMode = (string)($input['mode'] ?? 'new');
        if (!in_array($rawMode, ['new', 'finish'], true)) {
            return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['mode' => ['Expected new or finish']]);
        }
        $mode = $rawMode;
        if (!$this->personalProjectModeEnabled($mode)) {
            return $this->error('FORBIDDEN', $this->mt('personal_project_mode_disabled', 'Личный проект доступен только для команды, настроенной на личный проект сотрудника.'), 403, [], ['reason' => 'personal_project_mode_disabled']);
        }
        $stmt = $this->pdo()->prepare('SELECT * FROM mod_crm_one_c_connect_personal_projects WHERE organization_id = :org AND binding_id = :binding AND mode = :mode LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'binding' => (int)$binding['id'], 'mode' => $mode]);
        $choice = $stmt->fetch(\PDO::FETCH_ASSOC);
        $allowedIds = $this->personalAllowedIds($mode);
        $projects = $this->container->get('service.project')->list([
            'limit' => min(50, max(1, (int)($input['limit'] ?? 50))),
            'page' => max(1, (int)($input['page'] ?? 1)),
            'search' => mb_substr((string)($input['q'] ?? ''), 0, 100, 'UTF-8'),
            'sort' => 'title',
            'order' => 'ASC',
        ], $this->actor());
        if ($allowedIds !== null) {
            $projects['items'] = array_values(array_filter((array)($projects['items'] ?? []), static function ($item) use ($allowedIds): bool {
                return is_array($item) && in_array((string)($item['public_id'] ?? ''), $allowedIds, true);
            }));
        }
        return $this->success('ONEC_PERSONAL_PROJECTS', $this->t('common/messages.ok'), [
            'mode' => $mode,
            'revision' => $choice !== null ? (int)$choice['revision'] : 0,
            'choice' => $choice !== null ? (string)$choice['choice'] : 'inherit',
            'project_public_id' => $choice['project_public_id'] ?? null,
            'items' => $projects['items'] ?? [],
        ]);
    }

    public function savePersonalProjects(): JsonResponse
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $input = $this->bodyInput();
        return $this->withRequest('PUT /me/projects', $input, function () use ($input): JsonResponse {
            $organizationId = $this->organizationId();
            $binding = $this->bindingRepository()->getByUser($organizationId, (int)($this->actor()['id'] ?? 0));
            if ($binding === null || !(bool)$binding['active']) {
                return $this->error('BINDING_REQUIRED', $this->mt('binding_required', 'Сначала привяжите профиль к 1С-Коннект.'), 403);
            }
            $allowedInput = ['revision', 'request_id', 'mode', 'choice', 'project_public_id', 'route', '_route_', 'lang', 'locale'];
            if (array_diff(array_keys($input), $allowedInput) !== []) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['body' => [$this->mt('unexpected_fields', 'Переданы неизвестные параметры.')]]);
            }
            $mode = (string)($input['mode'] ?? '');
            $choice = (string)($input['choice'] ?? '');
            if (!in_array($mode, ['new', 'finish'], true) || !in_array($choice, ['inherit', 'none', 'project'], true)) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422);
            }
            if (!array_key_exists('revision', $input) || !is_int($input['revision']) || $input['revision'] < 0) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['revision' => ['Expected non-negative integer']]);
            }
            $revision = (int)$input['revision'];
            if (!$this->personalProjectModeEnabled($mode)) {
                return $this->error('FORBIDDEN', $this->mt('personal_project_mode_disabled', 'Личный проект доступен только для команды, настроенной на личный проект сотрудника.'), 403, [], ['reason' => 'personal_project_mode_disabled']);
            }
            $projectPublicId = null;
            if ($choice === 'project') {
                $projectPublicId = trim((string)($input['project_public_id'] ?? ''));
                $allowedIds = $this->personalAllowedIds($mode);
                if ($projectPublicId === '' || $this->container->get('service.project')->get($projectPublicId, $this->actor()) === null
                    || ($allowedIds !== null && !in_array($projectPublicId, $allowedIds, true))) {
                    return $this->error('PROJECT_NOT_FOUND', $this->t('common/messages.project_not_found'), 404);
                }
            } elseif (array_key_exists('project_public_id', $input) && $input['project_public_id'] !== null) {
                return $this->error('VALIDATION_ERROR', $this->t('common/messages.validation_error'), 422, ['project_public_id' => ['Only allowed for choice=project']]);
            }
            $stmt = $this->pdo()->prepare('SELECT * FROM mod_crm_one_c_connect_personal_projects WHERE organization_id = :org AND binding_id = :binding AND mode = :mode LIMIT 1');
            $stmt->execute(['org' => $organizationId, 'binding' => (int)$binding['id'], 'mode' => $mode]);
            $current = $stmt->fetch(\PDO::FETCH_ASSOC);
            $currentRevision = $current !== null ? (int)$current['revision'] : 0;
            if ($revision !== $currentRevision) {
                return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409);
            }
            $now = gmdate('Y-m-d H:i:s');
            try {
                if ($current) {
                    $upd = $this->pdo()->prepare('UPDATE mod_crm_one_c_connect_personal_projects
                        SET choice = :choice, project_public_id = :project, revision = revision + 1, updated_at = :now
                        WHERE organization_id = :org AND id = :id AND revision = :rev');
                    $upd->execute([
                        'choice' => $choice,
                        'project' => $projectPublicId,
                        'now' => $now,
                        'org' => $organizationId,
                        'id' => (int)$current['id'],
                        'rev' => $revision,
                    ]);
                    if ($upd->rowCount() !== 1) {
                        return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409);
                    }
                } else {
                    $ins = $this->pdo()->prepare('INSERT INTO mod_crm_one_c_connect_personal_projects
                        (organization_id, binding_id, mode, choice, project_public_id, revision, created_at, updated_at)
                        VALUES (:org, :binding, :mode, :choice, :project, 1, :created, :updated)');
                    $ins->execute([
                        'org' => $organizationId,
                        'binding' => (int)$binding['id'],
                        'mode' => $mode,
                        'choice' => $choice,
                        'project' => $projectPublicId,
                        'created' => $now,
                        'updated' => $now,
                    ]);
                }
            } catch (\PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    return $this->error('REVISION_CONFLICT', $this->t('common/messages.conflict', 'Conflict'), 409);
                }
                throw $e;
            }
            return $this->getPersonalProjects();
        });
    }

    public function webhook(array $params = []): JsonResponse
    {
        $request = $this->request();
        $headers = [];
        foreach ((array)$request->headers as $name => $value) {
            $headers[(string)$name] = is_array($value) ? (string)($value[0] ?? '') : (string)$value;
        }
        $contentType = (string)($request->headers['Content-Type'] ?? $request->headers['content-type'] ?? '');
        $service = new WebhookService(
            $this->pdo(),
            $this->container,
            $this->configRepository(),
            $this->bindingRepository(),
            new InboxRepository($this->pdo()),
            new DialogRepository($this->pdo()),
            $this->menuRepository(),
            new Crypto($this->credentials()),
            new ActorFactory($this->pdo(), $this->container->get('service.authz')),
            null,
            new \Module\Crm\OneCConnect\Service\FileImportService(
                $this->pdo(),
                $this->container,
                $this->configRepository(),
                new Crypto($this->credentials()),
                $this->credentials()
            )
        );
        $result = $service->handle(
            (string)($params['handle'] ?? ''),
            $request->method,
            $headers,
            $request->rawBody,
            $contentType,
            $request->bodyTooLarge
        );
        return new JsonResponse(
            (int)$result['status'],
            (int)$result['status'] === 200,
            (int)$result['status'] === 200 ? 'ONEC_WEBHOOK' : 'ONEC_WEBHOOK_REJECTED',
            (int)$result['status'] === 200 ? 'OK' : 'Rejected',
            $result['body'],
            [],
            ['timestamp' => gmdate('c')]
        );
    }

    /** @return array<int,string>|null */
    private function personalAllowedIds(string $mode): ?array
    {
        try {
            $menu = $this->menuRepository()->ensure($this->organizationId(), ConfigService::menuDefaults());
            $commands = json_decode((string)($menu['commands'] ?? ''), true);
            $allowed = $commands[$mode]['project']['allowed_ids'] ?? null;
            return is_array($allowed) ? array_values(array_map('strval', $allowed)) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function personalProjectModeEnabled(string $mode): bool
    {
        try {
            $menu = $this->menuRepository()->ensure($this->organizationId(), ConfigService::menuDefaults());
            $commands = json_decode((string)($menu['commands'] ?? ''), true);
            return is_array($commands) && (string)($commands[$mode]['project']['mode'] ?? '') === 'personal';
        } catch (\Throwable) {
            return false;
        }
    }

    private function publicMenu(?array $menu): array
    {
        if ($menu === null) {
            return [];
        }
        $commands = json_decode((string)($menu['commands'] ?? ''), true);
        $files = json_decode((string)($menu['files'] ?? ''), true);
        $defaults = ConfigService::menuDefaults();
        $commandsOut = is_array($commands) ? array_replace_recursive($defaults['commands'], $commands) : $defaults['commands'];
        foreach (['new', 'finish'] as $mode) {
            if (!isset($commandsOut[$mode]) || !is_array($commandsOut[$mode])) continue;
            $commandsOut[$mode]['project'] = (array)($commandsOut[$mode]['project'] ?? []);
            $commandsOut[$mode]['project']['project_public_id'] = $commandsOut[$mode]['project']['id'] ?? null;
            $commandsOut[$mode]['assignee'] = (array)($commandsOut[$mode]['assignee'] ?? []);
            $commandsOut[$mode]['assignee']['assignee_public_id'] = $commandsOut[$mode]['assignee']['id'] ?? null;
        }
        $filesOut = is_array($files) ? array_merge($defaults['files'], $files) : $defaults['files'];
        $verificationBindingPublicId = null;
        $verificationBindingId = (int)($menu['verification_binding_id'] ?? 0);
        if ($verificationBindingId > 0) {
            $verificationBinding = $this->bindingRepository()->getById($this->organizationId(), $verificationBindingId);
            if ($verificationBinding !== null) {
                $verificationBindingPublicId = (string)$verificationBinding['public_id'];
            }
        }
        return [
            'handle' => (string)$menu['handle'],
            'callback_url' => $this->subscriptionService()->callbackUrl((string)$menu['handle'], $this->organizationId()),
            'subscription_state' => (string)$menu['subscription_state'],
            'wait_minutes' => (int)$menu['wait_minutes'],
            'revision' => (int)$menu['revision'],
            'commands' => $commandsOut,
            'files' => $filesOut,
            'effective_limits' => $this->effectiveFileLimits($filesOut),
            'file_types' => self::FILE_TYPES,
            'verification_deadline' => $menu['verification_deadline'],
            'test_replied_at' => $menu['test_replied_at'],
            'verification_binding_public_id' => $verificationBindingPublicId,
        ];
    }

    private function effectiveFileLimits(array $files): array
    {
        $serviceMax = 100 * 1048576;
        try {
            $serviceMax = max(1, (int)$this->container->get('service.file')->getMaxUploadSizeBytes());
        } catch (\Throwable) {
        }
        $configuredMax = isset($files['max_bytes']) && $files['max_bytes'] !== null ? (int)$files['max_bytes'] : $serviceMax;
        $maxPerFile = max(1, min($serviceMax, $configuredMax));
        $configuredTotal = isset($files['total_bytes']) && $files['total_bytes'] !== null ? (int)$files['total_bytes'] : null;
        $totalBytes = $configuredTotal !== null ? max(1, $configuredTotal) : max($maxPerFile, 100 * 1048576);
        return [
            'count' => max(1, min(50, (int)($files['count'] ?? 10))),
            'max_per_file_bytes' => $maxPerFile,
            'total_bytes' => $totalBytes,
            'after_seconds' => max(0, min(900, (int)($files['after_seconds'] ?? 120))),
            'service_max_bytes' => $serviceMax,
            'mode' => in_array(($files['mode'] ?? 'compatible'), ['compatible', 'selected'], true) ? (string)$files['mode'] : 'compatible',
            'types' => array_values((array)($files['types'] ?? [])),
        ];
    }

    /** @return array<string,mixed>|string normalized commands or readable error */
    private function normalizeMenuCommands(mixed $input, array $existing): array|string
    {
        if (!is_array($input)) {
            return $this->mt('invalid_menu_commands', 'Проверьте параметры команд меню.');
        }
        $unknown = array_diff(array_keys($input), ['new', 'finish']);
        if ($unknown !== []) {
            return $this->mt('invalid_menu_commands', 'Проверьте параметры команд меню.');
        }
        $defaults = ConfigService::menuDefaults()['commands'];
        $out = [];
        foreach (['new', 'finish'] as $mode) {
            $in = $input[$mode] ?? [];
            if (!is_array($in)) {
                return $this->mt('invalid_menu_commands', 'Проверьте параметры команд меню.');
            }
            $base = array_replace_recursive($defaults[$mode], is_array($existing[$mode] ?? null) ? $existing[$mode] : []);
            $unknown = array_diff(array_keys($in), ['enabled', 'project', 'assignee', 'status', 'priority', 'text', 'review', 'time_mode', 'collecting_seconds']);
            if ($unknown !== []) {
                return $this->mt('invalid_menu_commands', 'Проверьте параметры команд меню.');
            }
            // Project
            $projectIn = array_key_exists('project', $in) ? $in['project'] : null;
            if ($projectIn !== null) {
                if (!is_array($projectIn)) return $this->mt('invalid_menu_project', 'Проверьте настройку проекта.');
                if (array_diff(array_keys($projectIn), ['mode', 'id', 'project_public_id', 'allowed_ids', 'allow_none']) !== []) {
                    return $this->mt('invalid_menu_project', 'Проверьте настройку проекта.');
                }
                $base['project'] = array_replace((array)$base['project'], $projectIn);
                if (!array_key_exists('id', $projectIn) && array_key_exists('project_public_id', $projectIn)) {
                    $base['project']['id'] = $projectIn['project_public_id'];
                }
            }
            $project = (array)$base['project'];
            $projectMode = (string)($project['mode'] ?? 'none');
            if (!in_array($projectMode, ['none', 'fixed', 'personal', 'ask'], true)) {
                return $this->mt('invalid_menu_project', 'Проверьте настройку проекта.');
            }
            $projectId = $project['id'] ?? null;
            if ($projectMode === 'fixed') {
                $projectId = trim((string)$projectId);
                if ($projectId === '' || strlen($projectId) > 64 || $this->container->get('service.project')->get($projectId, $this->actor()) === null) {
                    return $this->mt('invalid_menu_project_fixed', 'Выберите доступный проект для фиксированного режима.');
                }
                $project['id'] = $projectId;
            } else {
                if ($projectId !== null && $projectId !== '') {
                    return $this->mt('invalid_menu_project', 'Проверьте настройку проекта.');
                }
                $project['id'] = null;
            }
            if (!is_bool($project['allow_none'] ?? null)) {
                return $this->mt('invalid_menu_project', 'Проверьте настройку проекта.');
            }
            $allowedIds = $project['allowed_ids'] ?? null;
            if ($allowedIds !== null) {
                if (!is_array($allowedIds) || count($allowedIds) > 200) {
                    return $this->mt('invalid_menu_project', 'Проверьте список доступных проектов.');
                }
                $cleanIds = [];
                foreach ($allowedIds as $aid) {
                    if (!is_string($aid) || trim($aid) === '' || strlen(trim($aid)) > 64 || in_array(trim($aid), $cleanIds, true)
                        || $this->container->get('service.project')->get(trim($aid), $this->actor()) === null) {
                        return $this->mt('invalid_menu_project', 'Проверьте список доступных проектов.');
                    }
                    $cleanIds[] = trim($aid);
                }
                $project['allowed_ids'] = $cleanIds;
            }
            $base['project'] = $project;
            // Assignee
            $assigneeIn = array_key_exists('assignee', $in) ? $in['assignee'] : null;
            if ($assigneeIn !== null) {
                if (!is_array($assigneeIn) || array_diff(array_keys($assigneeIn), ['mode', 'id', 'assignee_public_id']) !== []) {
                    return $this->mt('invalid_menu_assignee', 'Проверьте настройку исполнителя.');
                }
                $base['assignee'] = array_replace((array)$base['assignee'], $assigneeIn);
                if (!array_key_exists('id', $assigneeIn) && array_key_exists('assignee_public_id', $assigneeIn)) {
                    $base['assignee']['id'] = $assigneeIn['assignee_public_id'];
                }
            }
            $assignee = (array)$base['assignee'];
            $assigneeMode = (string)($assignee['mode'] ?? 'self');
            if (!in_array($assigneeMode, ['self', 'fixed', 'ask', 'unassigned'], true)) {
                return $this->mt('invalid_menu_assignee', 'Проверьте настройку исполнителя.');
            }
            $assigneeId = $assignee['id'] ?? null;
            if ($assigneeMode === 'fixed') {
                $assigneeId = trim((string)$assigneeId);
                if ($assigneeId === '' || !$this->activeOrgUser($assigneeId)) {
                    return $this->mt('invalid_menu_assignee_fixed', 'Выберите активного сотрудника для фиксированного исполнителя.');
                }
                $assignee['id'] = $assigneeId;
            } else {
                if ($assigneeId !== null && $assigneeId !== '') {
                    return $this->mt('invalid_menu_assignee', 'Проверьте настройку исполнителя.');
                }
                $assignee['id'] = null;
            }
            $base['assignee'] = $assignee;
            // Status
            $statusIn = array_key_exists('status', $in) ? $in['status'] : null;
            if ($statusIn !== null) {
                if (!is_array($statusIn) || array_diff(array_keys($statusIn), ['default_code', 'by_project']) !== []) {
                    return $this->mt('invalid_menu_status', 'Проверьте статусы команд.');
                }
                $base['status'] = array_replace((array)$base['status'], $statusIn);
            }
            $status = (array)$base['status'];
            $defaultCode = trim((string)($status['default_code'] ?? ''));
            if (!$this->menuStatusValid($defaultCode, $mode)) {
                return $this->mt('warning_finish_status', 'Для «Работы» выберите подтверждённый успешный статус done/completed/closed.');
            }
            if ($mode === 'new' && $this->statusIsClosed($defaultCode)) {
                return $this->mt('invalid_menu_status', 'Проверьте статусы команд.');
            }
            $byProject = $status['by_project'] ?? [];
            if (!is_array($byProject) || !array_is_list($byProject)) {
                return $this->mt('invalid_menu_status', 'Проверьте статусы команд.');
            }
            $seenProjects = [];
            $cleanOverrides = [];
            foreach ($byProject as $override) {
                if (!is_array($override) || array_diff(array_keys($override), ['project_public_id', 'code']) !== []) {
                    return $this->mt('invalid_menu_status', 'Проверьте статусы команд.');
                }
                $pid = trim((string)($override['project_public_id'] ?? ''));
                $code = trim((string)($override['code'] ?? ''));
                $allowed = $project['allowed_ids'] ?? null;
                if ($pid === '' || in_array($pid, $seenProjects, true) || !$this->menuStatusValid($code, $mode)
                    || ($mode === 'new' && $this->statusIsClosed($code))
                    || ($allowed !== null && !in_array($pid, $allowed, true))
                    || $this->container->get('service.project')->get($pid, $this->actor()) === null) {
                    return $this->mt('invalid_menu_status', 'Проверьте статусы команд.');
                }
                $seenProjects[] = $pid;
                $cleanOverrides[] = ['project_public_id' => $pid, 'code' => $code];
            }
            $base['status'] = ['default_code' => $defaultCode, 'by_project' => $cleanOverrides];
            // Priority / text / review / time / collecting
            $priority = (string)($in['priority'] ?? $base['priority'] ?? 'normal');
            if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) {
                return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
            }
            $base['priority'] = $priority;
            $textIn = array_key_exists('text', $in) ? $in['text'] : null;
            if ($textIn !== null) {
                if (!is_array($textIn) || array_diff(array_keys($textIn), ['mode', 'fixed_title']) !== []) {
                    return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
                }
                $base['text'] = array_replace((array)$base['text'], $textIn);
            }
            $text = (array)$base['text'];
            $textMode = (string)($text['mode'] ?? 'first_line');
            if (!in_array($textMode, ['first_line', 'full', 'separate', 'fixed_title'], true)) {
                return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
            }
            $fixedTitle = trim((string)($text['fixed_title'] ?? ''));
            if ($textMode === 'fixed_title') {
                if ($fixedTitle === '' || mb_strlen($fixedTitle, 'UTF-8') > 255) {
                    return $this->mt('invalid_menu_fixed_title', 'Укажите заголовок для режима «Фиксированный заголовок» (до 255 символов).');
                }
            } else {
                $fixedTitle = '';
            }
            $base['text'] = ['mode' => $textMode, 'fixed_title' => $fixedTitle];
            $review = $in['review'] ?? $base['review'] ?? false;
            if (!is_bool($review)) {
                return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
            }
            $base['review'] = $review;
            $timeMode = (string)($in['time_mode'] ?? $base['time_mode'] ?? 'off');
            if (!in_array($timeMode, ['off', 'optional', 'required'], true) || ($mode === 'new' && $timeMode !== 'off')) {
                return $this->mt('invalid_menu_time_mode', 'Учёт времени доступен только для «Работы».');
            }
            $base['time_mode'] = $timeMode;
            $collecting = array_key_exists('collecting_seconds', $in) ? $in['collecting_seconds'] : ($base['collecting_seconds'] ?? 120);
            if (!is_int($collecting) && !(is_string($collecting) && ctype_digit($collecting))) {
                return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
            }
            $collecting = (int)$collecting;
            if ($collecting < 0 || $collecting > 900) {
                return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
            }
            $base['collecting_seconds'] = $collecting;
            $enabled = $in['enabled'] ?? $base['enabled'] ?? true;
            if (!is_bool($enabled)) {
                return $this->mt('invalid_menu_command_field', 'Проверьте приоритет, текст и сроки команд.');
            }
            $base['enabled'] = $enabled;
            $out[$mode] = [
                'enabled' => $base['enabled'],
                'project' => $base['project'],
                'assignee' => $base['assignee'],
                'status' => $base['status'],
                'priority' => $base['priority'],
                'text' => $base['text'],
                'review' => $base['review'],
                'time_mode' => $base['time_mode'],
                'collecting_seconds' => $base['collecting_seconds'],
            ];
        }
        return $out;
    }

    private function normalizeMenuFiles(mixed $input, array $existing): array|string
    {
        if (!is_array($input)) {
            return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
        }
        if (array_diff(array_keys($input), ['enabled', 'mode', 'types', 'count', 'after_seconds', 'max_bytes', 'total_bytes']) !== []) {
            return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
        }
        $files = array_merge(ConfigService::menuDefaults()['files'], $existing, $input);
        if (!is_bool($files['enabled'] ?? null)) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
        $mode = (string)($files['mode'] ?? 'compatible');
        if (!in_array($mode, ['compatible', 'selected'], true)) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
        $types = $files['types'] ?? [];
        if (!is_array($types) || !array_is_list($types)) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
        $cleanTypes = [];
        foreach ($types as $type) {
            if (!is_string($type) || !in_array($type, self::FILE_TYPES, true) || in_array($type, $cleanTypes, true)) {
                return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
            }
            $cleanTypes[] = $type;
        }
        if ($mode === 'selected' && $cleanTypes === []) {
            return $this->mt('invalid_menu_file_types', 'Выберите хотя бы один тип файлов для режима «Выбранные типы».');
        }
        if ($mode === 'compatible') $cleanTypes = [];
        foreach (['count' => [1, 50], 'after_seconds' => [0, 900]] as $key => [$min, $max]) {
            $value = $files[$key] ?? null;
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
            $value = (int)$value;
            if ($value < $min || $value > $max) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
            $files[$key] = $value;
        }
        foreach (['max_bytes', 'total_bytes'] as $key) {
            $value = $files[$key] ?? null;
            if ($value !== null) {
                if (!is_int($value) && !(is_string($value) && ctype_digit($value))) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
                $value = (int)$value;
                if ($value < 1) return $this->mt('invalid_menu_files', 'Проверьте настройки файлов.');
                $files[$key] = $value;
            }
        }
        return [
            'enabled' => $files['enabled'],
            'mode' => $mode,
            'types' => $cleanTypes,
            'count' => $files['count'],
            'after_seconds' => $files['after_seconds'],
            'max_bytes' => $files['max_bytes'],
            'total_bytes' => $files['total_bytes'],
        ];
    }

    private function statusIsClosed(string $code): bool
    {
        $code = strtolower(trim($code));
        if (in_array($code, ['done', 'completed', 'closed', 'canceled', 'cancelled', 'archived'], true)) {
            return true;
        }
        try {
            $stmt = $this->pdo()->prepare('SELECT is_closed FROM statuses WHERE scope = :scope AND code = :code
                AND is_active = 1 AND (organization_id = :org OR organization_id IS NULL) ORDER BY organization_id DESC LIMIT 1');
            $stmt->execute(['scope' => 'task', 'code' => $code, 'org' => $this->organizationId()]);
            $closed = $stmt->fetchColumn();
            if ($closed !== false && $closed !== null) {
                return (bool)$closed;
            }
        } catch (\Throwable) {
        }
        return false;
    }

    private function menuStatusValid(string $code, string $mode): bool
    {
        $code = strtolower(trim($code));
        if ($code === '') return false;
        if ($mode === 'finish' && !\Api\System\Library\Support\TaskStatusSemantics::isSuccessfulCompletion($this->pdo(), $code)) {
            return false;
        }
        try {
            $countAll = $this->pdo()->prepare('SELECT COUNT(*) FROM statuses WHERE scope = :scope AND is_active = 1 AND (organization_id = :org OR organization_id IS NULL)');
            $countAll->execute(['scope' => 'task', 'org' => $this->organizationId()]);
            if ((int)$countAll->fetchColumn() > 0) {
                $stmt = $this->pdo()->prepare('SELECT COUNT(*) FROM statuses WHERE scope = :scope AND code = :code AND is_active = 1 AND (organization_id = :org OR organization_id IS NULL)');
                $stmt->execute(['scope' => 'task', 'code' => $code, 'org' => $this->organizationId()]);
                return (int)$stmt->fetchColumn() > 0;
            }
        } catch (\Throwable) {
        }
        return in_array($code, ['new', 'todo', 'in_progress', 'review', 'blocked', 'done', 'completed', 'closed', 'canceled', 'cancelled'], true);
    }

    private function activeOrgUser(string $publicId): bool
    {
        try {
            $stmt = $this->pdo()->prepare('SELECT COUNT(*) FROM users u JOIN organization_memberships om ON om.user_id = u.id
                WHERE om.organization_id = :org AND u.public_id = :public AND u.deleted_at IS NULL AND u.is_active = 1 AND u.is_external = 0');
            $stmt->execute(['org' => $this->organizationId(), 'public' => $publicId]);
            return (int)$stmt->fetchColumn() === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function subscriptionMessage(string $error): string
    {
        return match ($error) {
            'hook_unsupported' => $this->mt('subscription_hook_unsupported', 'Для этого профиля подписка на события не подтверждена.'),
            'callback_url_missing' => $this->mt('config_callback_url_missing', 'Не настроен публичный HTTPS-адрес CRM (CRM_PUBLIC_URL). Без него нельзя принять входящие сообщения линии.'),
            'uncertain' => $this->mt('subscription_uncertain', 'Ответ сервера не получен. Проверьте состояние подписки в карточке линии и повторите проверку.'),
            'binding_not_active' => $this->mt('subscription_binding_not_active', 'Сначала активируйте привязку сотрудника.'),
            'connection_not_verified' => $this->mt('subscription_connection_not_verified', 'Сначала проверьте подключение.'),
            'test_reply_missing' => $this->mt('subscription_test_reply_missing', 'Отправьте «1» в линию от выбранного сотрудника и подтвердите тест.'),
            'verification_expired' => $this->mt('subscription_verification_expired', 'Срок проверки истёк. Подписка снята.'),
            'not_active' => $this->mt('subscription_not_active', 'Подписка не активна.'),
            default => $this->mt('subscription_default', 'Не удалось изменить подписку.'),
        };
    }

    private function canManage(): bool
    {
        $actor = $this->actor();
        if ($actor === null) {
            return false;
        }
        return (new ActorFactory($this->pdo(), $this->container->get('service.authz')))->isActiveEmployee(
            $this->organizationId(),
            (int)$actor['id']
        ) && $this->container->get('service.authz')->hasAnyPermissions($actor, ['settings.manage']);
    }

    private function canRunJobs(): bool
    {
        $actor = $this->actor();
        if ($actor === null || empty($actor['is_root']) || $this->organizationId() <= 0) {
            return false;
        }
        return (new ActorFactory($this->pdo(), $this->container->get('service.authz')))->isActiveEmployee(
            $this->organizationId(),
            (int)$actor['id']
        );
    }

    private function configError(string $error, int $httpStatus = 0): JsonResponse
    {
        $this->logService()->warning('api.config_error', 'Команда настройки подключения отклонена', [
            'actor_id' => (int)($this->actor()['id'] ?? 0),
            'reason' => $error,
        ], $this->organizationId());
        $status = match ($error) {
            'revision_conflict', 'line_in_use' => 409,
            'rate_limited' => 429,
            'transport_error', 'timeout', 'unexpected_response', 'empty_response' => 503,
            default => 422,
        };
        $meta = ['reason' => $error];
        if ($error === 'delivery_failed' && $httpStatus >= 100 && $httpStatus <= 599) {
            $meta['http_status'] = $httpStatus;
        }
        return $this->error(strtoupper($error), $this->configMessage($error), $status, [], $meta);
    }

    private function configMessage(string $error): string
    {
        return match ($error) {
            'revision_conflict' => $this->mt('config_revision_conflict', 'Конфигурация уже изменилась. Перечитайте её и повторите.'),
            'credentials_required' => $this->mt('config_credentials_required', 'Введите логин и пароль API.'),
            'credentials_missing' => $this->mt('config_credentials_missing', 'Пароль API не сохранён. Введите логин и пароль API.'),
            'invalid_password' => $this->mt('config_invalid_password', 'Пароль API имеет недопустимую длину.'),
            'unknown_profile' => $this->mt('config_unknown_profile', 'Профиль сервера не найден. Выберите профиль из списка или настройте свой.'),
            'custom_profile_invalid' => $this->mt('config_custom_profile_invalid', 'Проверьте адрес сервера: нужен публичный HTTPS-адрес без логина и параметров, а также корректные лимиты.'),
            'invalid_uuid' => $this->mt('config_invalid_uuid', 'Проверьте UUID линии и специалиста-бота: значение должно быть корректным UUID.'),
            'author_equals_line' => $this->mt('config_author_equals_line', 'UUID линии и специалиста-бота не должны совпадать.'),
            'invalid_login' => $this->mt('config_invalid_login', 'Укажите логин API длиной до 255 символов.'),
            'invalid_flags', 'invalid_notifications', 'invalid_config' => $this->mt('config_invalid_settings', 'Проверьте значения полей: одно из них заполнено неверно.'),
            'unauthorized' => $this->mt('config_unauthorized', '1С-Коннект отклонил логин или пароль API. Проверьте учётные данные.'),
            'callback_url_missing' => $this->mt('config_callback_url_missing', 'Не настроен публичный HTTPS-адрес CRM (CRM_PUBLIC_URL). Без него нельзя принять входящие сообщения линии.'),
            'timeout' => $this->mt('config_timeout', 'Сервер 1С-Коннект не ответил вовремя. Повторите попытку.'),
            'transport_error', 'unexpected_response', 'empty_response' => $this->mt('config_connection_failed', 'Не удалось связаться с сервером 1С-Коннект. Проверьте адрес API и соединение.'),
            'capability_unavailable', 'hook_unsupported' => $this->mt('config_capability_unavailable', 'Выбранный профиль не поддерживает это действие. Проверьте возможности сервера.'),
            'test_not_found' => $this->mt('config_test_not_found', 'Тестовая отправка не найдена. Отправьте тест ещё раз.'),
            'connection_changed' => $this->mt('config_connection_changed', 'Настройки подключения изменились. Отправьте тест заново.'),
            'binding_not_active' => $this->mt('config_binding_not_active', 'Сначала активируйте привязку сотрудника.'),
            'not_checked' => $this->mt('config_not_checked', 'Сначала проверьте подключение.'),
            'not_configured' => $this->mt('config_not_configured', 'Подключение ещё не настроено.'),
            'test_required' => $this->mt('config_test_required', 'Сначала отправьте и подтвердите тестовое сообщение.'),
            'no_active_bindings' => $this->mt('config_no_active_bindings', 'Нет активных привязок сотрудников.'),
            'suggestion_invalid' => $this->mt('binding_suggestion_invalid', 'Предложение по email устарело или изменилось. Повторите поиск или укажите UUID вручную.'),
            'rate_limited' => $this->mt('config_rate_limited', '1С-Коннект ограничил частоту запросов. Повторите позже.'),
            'line_in_use' => $this->mt('config_line_in_use', 'Эта линия уже подключена в CRM. Выберите другую линию или отключите текущее подключение.'),
            'draft_missing' => $this->mt('config_draft_missing', 'Черновик подключения не найден. Сохраните и проверьте замену заново.'),
            'draft_not_verified' => $this->mt('config_draft_not_verified', 'Сначала успешно проверьте черновик подключения, затем переключайтесь.'),
            default => $this->mt('config_default', 'Не удалось выполнить действие.'),
        };
    }

    private function bindingError(string $error): JsonResponse
    {
        $this->logService()->warning('api.binding_error', 'Команда привязки сотрудника отклонена', [
            'actor_id' => (int)($this->actor()['id'] ?? 0),
            'reason' => $error,
        ], $this->organizationId());
        $status = match ($error) {
            'not_found' => 404,
            'revision_conflict', 'binding_conflict', 'user_already_bound', 'connect_id_already_bound', 'suggestion_invalid' => 409,
            'rate_limited' => 429,
            'lookup_failed' => 503,
            default => 422,
        };
        return $this->error(strtoupper($error), $this->bindingMessage($error), $status, [], ['reason' => $error]);
    }

    private function bindingMessage(string $error): string
    {
        return match ($error) {
            'employee_not_found' => $this->mt('binding_employee_not_found', 'Сотрудник не найден в текущей организации.'),
            'invalid_connect_user_id' => $this->mt('binding_invalid_connect_user_id', 'Некорректный идентификатор сотрудника 1С-Коннект.'),
            'bot_identity_forbidden' => $this->mt('binding_bot_identity_forbidden', 'Нельзя привязать профиль к боту линии.'),
            'user_already_bound' => $this->mt('binding_user_already_bound', 'У сотрудника уже есть привязка.'),
            'connect_id_already_bound' => $this->mt('binding_connect_id_already_bound', 'Этот идентификатор уже привязан к другому сотруднику.'),
            'verification_required' => $this->mt('binding_verification_required', 'Сначала подтвердите личность сотрудника.'),
            'identity_not_verified' => $this->mt('binding_identity_not_verified', '1С-Коннект не подтвердил принадлежность к линии.'),
            'deactivate_before_replace' => $this->mt('binding_deactivate_before_replace', 'Сначала приостановите действующую привязку.'),
            'revision_conflict' => $this->mt('binding_revision_conflict', 'Привязка уже изменилась. Перечитайте список.'),
            'not_found' => $this->mt('binding_not_found', 'Привязка не найдена. Обновите список.'),
            'lookup_failed' => $this->mt('binding_lookup_failed', 'Не удалось проверить сотрудника на сервере 1С-Коннект. Проверьте подключение и повторите.'),
            'suggestion_invalid' => $this->mt('binding_suggestion_invalid', 'Предложение по email устарело или изменилось. Повторите поиск или укажите UUID вручную.'),
            'rate_limited' => $this->mt('config_rate_limited', '1С-Коннект ограничил частоту запросов. Повторите позже.'),
            default => $this->mt('binding_default', 'Не удалось изменить привязку.'),
        };
    }

    private function operationPayload(array $row): array
    {
        $rawState = (string)($row['state'] ?? 'pending');
        $state = match ($rawState) {
            'completed' => 'succeeded',
            'failed' => 'failed',
            'uncertain' => 'uncertain',
            default => 'pending',
        };
        return [
            'operation_id' => (string)$row['request_id'],
            'state' => $state,
            'result_ref' => $row['result_ref'] !== null ? (string)$row['result_ref'] : null,
            'reason' => $rawState === 'failed' ? 'internal_error' : null,
            'expires_at' => $row['expires_at'] ?? null,
        ];
    }

    /** Input without transport query flags added by the web client. */
    private function bodyInput(): array
    {
        $input = $this->request()->allInput();
        foreach (array_keys((array)$this->request()->query) as $key) {
            $key = (string)$key;
            if (str_starts_with($key, '_') || in_array($key, ['route', '_route_', 'lang', 'locale'], true)) {
                unset($input[$key]);
            }
        }
        return $input;
    }

    /**
     * Application-level request_id deduplication for mutating admin commands.
     * The stored response is replayed only after the actor/permission checks.
     */
    private function withRequest(string $route, array $input, callable $producer): JsonResponse
    {
        $requestId = strtolower(trim((string)($input['request_id'] ?? '')));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestId) !== 1) {
            return $this->error('REQUEST_ID_REQUIRED', $this->mt('request_id_required', 'Передайте request_id (UUID) для этой команды.'), 422, ['request_id' => ['UUID required']]);
        }
        $actor = $this->actor();
        if ($actor === null || $this->organizationId() <= 0) {
            return $this->error('ORGANIZATION_REQUIRED', $this->t('common/messages.forbidden'), 403);
        }
        $digestInput = $input;
        foreach (array_keys((array)$this->request()->query) as $queryKey) {
            $queryKey = (string)$queryKey;
            if (str_starts_with($queryKey, '_') || in_array($queryKey, ['route', '_route_', 'lang', 'locale'], true)) {
                unset($digestInput[$queryKey]);
            }
        }
        ksort($digestInput);
        $serialized = json_encode($digestInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        $legacyDigest = hash('sha256', $serialized);
        $requestDigest = (new Crypto($this->credentials()))->requestDigest($this->organizationId(), $serialized);
        $digest = $requestDigest['digest'];
        $kid = $requestDigest['kid'];
        $repository = $this->configRepository();
        $actorId = (int)$actor['id'];
        $orgId = $this->organizationId();

        for ($reserveAttempt = 0; $reserveAttempt < 3; $reserveAttempt++) {
            $existing = $repository->findRequestKey($orgId, $actorId, $route, $requestId);
            if ($existing !== null) {
                $existingKid = (string)($existing['digest_kid'] ?? 'v1');
                $expected = $existingKid === 'v2' ? $digest : $legacyDigest;
                if (!hash_equals((string)$existing['request_digest'], $expected)) {
                    return $this->error('REQUEST_CONFLICT', $this->mt('request_conflict', 'Этот request_id уже использован с другим телом запроса.'), 409);
                }
                $state = (string)($existing['state'] ?? 'pending');
                if ($state === 'pending') {
                    return $this->success('ONEC_IN_PROGRESS', $this->mt('request_in_progress', 'Команда выполняется.'), [
                        'operation_id' => $requestId,
                        'state' => 'pending',
                    ], 202);
                }
                if (!empty($existing['result_ref'])) {
                    $payload = json_decode((string)$existing['result_ref'], true);
                    if (is_array($payload)) {
                        return new JsonResponse(
                            (int)($payload['status'] ?? 200),
                            (bool)($payload['success'] ?? true),
                            (string)($payload['code'] ?? 'ONEC_REPLAY'),
                            (string)($payload['message'] ?? 'OK'),
                            $payload['data'] ?? [],
                            $payload['errors'] ?? [],
                            array_merge((array)($payload['meta'] ?? []), ['replayed' => true])
                        );
                    }
                }
                return $this->error(
                    $state === 'uncertain' ? 'OPERATION_UNCERTAIN' : 'OPERATION_NOT_RETRYABLE',
                    $this->mt('request_not_retryable', 'Результат команды неизвестен. Проверьте состояние перед повтором.'),
                    409,
                    [],
                    ['operation_id' => $requestId, 'state' => $state === 'uncertain' ? 'uncertain' : 'failed']
                );
            }
            if ($repository->recordRequestKey($orgId, $actorId, $route, $requestId, $digest, $kid)) {
                break;
            }
            if ($reserveAttempt === 2) {
                return $this->error('REQUEST_CONFLICT', $this->mt('request_reserve_failed', 'Не удалось зарезервировать request_id.'), 409);
            }
        }
        try {
            $response = $producer();
        } catch (\Throwable $e) {
            $this->logService()->error('api.request_failed', 'Не удалось выполнить команду модуля', [
                'route' => $route,
                'actor_id' => $actorId,
                'exception' => get_class($e),
            ], $orgId);
            $repository->completeRequestKey($orgId, $actorId, $route, $requestId, 'failed', json_encode([
                'status' => 500,
                'success' => false,
                'code' => 'INTERNAL_ERROR',
                'message' => $this->mt('internal_error', 'Внутренняя ошибка модуля. Повторите действие; подробности — в журнале модуля.'),
                'data' => null,
                'errors' => [],
                'meta' => ['operation_id' => $requestId, 'state' => 'failed'],
            ], JSON_UNESCAPED_UNICODE));
            return $this->error(
                'INTERNAL_ERROR',
                $this->mt('internal_error', 'Внутренняя ошибка модуля. Повторите действие; подробности — в журнале модуля.'),
                500,
                [],
                ['operation_id' => $requestId, 'state' => 'failed']
            );
        }
        $payload = $response->payload();
        $repository->completeRequestKey(
            $orgId,
            $actorId,
            $route,
            $requestId,
            'completed',
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        return $response;
    }
}
