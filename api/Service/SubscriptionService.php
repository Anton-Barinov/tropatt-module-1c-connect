<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Connector\ConnectorCredentialStore;
use Module\Crm\OneCConnect\Config\ProfileRegistry;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\MenuRepository;
use PDO;

/**
 * Owns the bot subscription lifecycle on the line.
 *
 * States: disabled → registering → verifying → active → disabled. Only the
 * module's own verified subscription is ever removed; the provider's
 * "delete all hooks" call is never used.
 */
final class SubscriptionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly MenuRepository $menus,
        private readonly ConnectorCredentialStore $credentials,
        private readonly ?\Module\Crm\OneCConnect\Http\TransportInterface $transport = null,
        private readonly ?ModuleLogService $log = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    /** @return array{ok:bool,error?:string,state?:string,warning?:string} */
    public function enable(int $organizationId, string $bindingPublicId): array
    {
        $config = $this->configs->get($organizationId);
        if ($config === null || (string)($config['verified_at'] ?? '') === '') {
            return ['ok' => false, 'error' => 'connection_not_verified'];
        }
        $profile = ProfileRegistry::fromConfig($config);
        if ($profile === null || empty($profile['capabilities']['hook'])) {
            $this->journal()->warning('subscription.enable_failed', 'Подписка на события недоступна для профиля', [
                'reason' => 'hook_unsupported',
                'profile_id' => (string)($config['profile_id'] ?? ''),
            ], $organizationId);
            return ['ok' => false, 'error' => 'hook_unsupported'];
        }
        $binding = $this->bindings->get($organizationId, $bindingPublicId);
        if ($binding === null || !(bool)$binding['active']) {
            return ['ok' => false, 'error' => 'binding_not_active'];
        }
        $menu = $this->menus->ensure($organizationId, ConfigService::menuDefaults());
        $callbackUrl = $this->callbackUrl((string)$menu['handle'], $organizationId);
        if ($callbackUrl === null) {
            $this->journal()->warning('subscription.enable_failed', 'Не удалось зарегистрировать подписку', [
                'reason' => 'callback_url_missing',
            ], $organizationId);
            return ['ok' => false, 'error' => 'callback_url_missing'];
        }
        $token = $this->newToken();
        $digest = hash('sha256', $token);
        $deadline = gmdate('Y-m-d H:i:s', time() + 300);
        if (!$this->menus->update($organizationId, (int)$menu['revision'], [
            'current_digest' => $digest,
            'previous_digest' => null,
            'rotate_until' => null,
            'subscription_state' => 'registering',
            'verification_binding_id' => (int)$binding['id'],
            'verification_deadline' => $deadline,
            'test_replied_at' => null,
        ])) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $client = $this->client($organizationId, $config);
        if ($client === null) {
            $this->disableLocal($organizationId);
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        try {
            $response = $client->setHook((string)$config['line_id'], $callbackUrl, $token);
        } catch (ConnectApiException $e) {
            $this->disableLocal($organizationId);
            $this->journal()->warning('subscription.enable_failed', 'Не удалось зарегистрировать подписку', [
                'reason' => $e->reasonCode,
            ], $organizationId);
            return ['ok' => false, 'error' => $e->reasonCode];
        }
        if ($response->timedOut) {
            // The hook may have been installed. Move to verifying so a user
            // test message can confirm it before the deadline expires; if the
            // hook is absent nothing arrives and the deadline disables it.
            $menu = $this->menus->get($organizationId);
            if ($menu !== null) {
                $this->menus->update($organizationId, (int)$menu['revision'], ['subscription_state' => 'verifying']);
            }
            $this->journal()->warning('subscription.enable_uncertain', 'Регистрация подписки завершилась по таймауту', [], $organizationId);
            return ['ok' => false, 'error' => 'uncertain', 'state' => 'verifying'];
        }
        if (!$response->isSuccess()) {
            $this->disableLocal($organizationId);
            $this->journal()->warning('subscription.enable_failed', 'Не удалось зарегистрировать подписку', [
                'reason' => 'hook_failed',
                'http_status' => $response->status,
            ], $organizationId);
            return ['ok' => false, 'error' => 'hook_failed'];
        }
        $menu = $this->menus->get($organizationId);
        $this->menus->update($organizationId, (int)$menu['revision'], ['subscription_state' => 'verifying']);
        $this->journal()->info('subscription.registering', 'Подписка зарегистрирована, ожидает подтверждения', [
            'binding' => $bindingPublicId,
        ], $organizationId);
        return ['ok' => true, 'state' => 'verifying'];
    }

    /** @return array{ok:bool,error?:string,state?:string} */
    public function confirm(int $organizationId): array
    {
        $menu = $this->menus->get($organizationId);
        if ($menu === null) {
            return ['ok' => false, 'error' => 'menu_not_configured'];
        }
        if ((string)$menu['subscription_state'] !== 'verifying') {
            return ['ok' => false, 'error' => 'not_verifying'];
        }
        if ((string)($menu['test_replied_at'] ?? '') === '') {
            return ['ok' => false, 'error' => 'test_reply_missing'];
        }
        if ((string)($menu['verification_deadline'] ?? '') !== '' && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$menu['verification_deadline']) < time()) {
            $this->disable($organizationId);
            return ['ok' => false, 'error' => 'verification_expired'];
        }
        $this->menus->update($organizationId, (int)$menu['revision'], [
            'subscription_state' => 'active',
            'verification_deadline' => null,
        ]);
        $this->journal()->info('subscription.active', 'Подписка активна', [], $organizationId);
        return ['ok' => true, 'state' => 'active'];
    }

    /** @return array{ok:bool,error?:string,state?:string,warning?:string} */
    public function disable(int $organizationId): array
    {
        $menu = $this->menus->get($organizationId);
        if ($menu === null) {
            return ['ok' => true, 'state' => 'disabled'];
        }
        $state = (string)$menu['subscription_state'];
        $this->disableLocal($organizationId);
        if ($state === 'disabled') {
            return ['ok' => true, 'state' => 'disabled'];
        }
        $this->journal()->info('subscription.disabled', 'Подписка отключена', ['previous_state' => $state], $organizationId);
        $config = $this->configs->get($organizationId);
        if ($config === null) {
            return ['ok' => true, 'state' => 'disabled'];
        }
        $client = $this->client($organizationId, $config);
        if ($client === null) {
            return ['ok' => true, 'state' => 'disabled', 'warning' => 'Подписка могла остаться активной: нет доступа к API. Отключите внешний сервер в карточке линии.'];
        }
        try {
            $response = $client->deleteHook((string)$config['line_id']);
        } catch (ConnectApiException) {
            return ['ok' => true, 'state' => 'disabled', 'warning' => 'Подписка могла остаться активной. Проверьте карточку линии.'];
        }
        if (!$response->isSuccess() && $response->status !== 404) {
            return ['ok' => true, 'state' => 'disabled', 'warning' => 'Подписка могла остаться активной. Проверьте карточку линии.'];
        }
        return ['ok' => true, 'state' => 'disabled'];
    }

    /** @return array{ok:bool,error?:string,state?:string,warning?:string} */
    public function rotate(int $organizationId): array
    {
        $menu = $this->menus->get($organizationId);
        $config = $this->configs->get($organizationId);
        if ($menu === null || $config === null) {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        if ((string)$menu['subscription_state'] !== 'active') {
            return ['ok' => false, 'error' => 'not_active'];
        }
        $token = $this->newToken();
        $digest = hash('sha256', $token);
        $previous = (string)($menu['current_digest'] ?? '');
        $this->menus->update($organizationId, (int)$menu['revision'], [
            'current_digest' => $digest,
            'previous_digest' => $previous !== '' ? $previous : null,
            'rotate_until' => gmdate('Y-m-d H:i:s', time() + 300),
        ]);
        $this->journal()->info('subscription.rotated', 'Секрет подписки обновлён', [], $organizationId);
        $client = $this->client($organizationId, $config);
        if ($client === null) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $callbackUrl = $this->callbackUrl((string)$menu['handle'], $organizationId);
        if ($callbackUrl === null) {
            $this->restoreDigest($organizationId, $menu);
            return ['ok' => false, 'error' => 'callback_url_missing'];
        }
        try {
            $response = $client->setHook((string)$config['line_id'], $callbackUrl, $token);
        } catch (ConnectApiException $e) {
            $this->restoreDigest($organizationId, $menu);
            return ['ok' => false, 'error' => $e->reasonCode];
        }
        if ($response->timedOut) {
            // Keep both digests during rotate_until: the provider may have
            // accepted the new token even though the response was lost.
            $this->journal()->warning('subscription.rotate_uncertain', 'Ротация секрета подписки завершилась по таймауту', [], $organizationId);
            return ['ok' => false, 'error' => 'uncertain', 'state' => 'active'];
        }
        if (!$response->isSuccess()) {
            $this->restoreDigest($organizationId, $menu);
            return ['ok' => false, 'error' => 'hook_failed'];
        }
        return ['ok' => true, 'state' => 'active'];
    }

    /** @return array{ok:bool,state?:string,checked_at?:string,error?:string} */
    public function check(int $organizationId): array
    {
        $menu = $this->menus->get($organizationId);
        if ($menu === null) {
            return ['ok' => false, 'error' => 'menu_not_configured'];
        }
        $state = (string)$menu['subscription_state'];
        if ($state === 'verifying' && (string)($menu['verification_deadline'] ?? '') !== ''
            && \Module\Crm\OneCConnect\Service\UtcTime::ts((string)$menu['verification_deadline']) < time()) {
            $this->disable($organizationId);
            return ['ok' => true, 'state' => 'disabled', 'checked_at' => gmdate('c'), 'error' => 'verification_expired'];
        }
        // The documented API exposes no "read hook" method; ownership can only
        // be confirmed by the admin in the line card. Report local state.
        return ['ok' => true, 'state' => $state, 'checked_at' => gmdate('c')];
    }

    public function callbackUrl(string $handle, int $organizationId = 0): ?string
    {
        $base = (new PublicCrmUrl($this->pdo))->get($organizationId);
        if ($base === null) {
            return null;
        }
        return $base . '/api/index.php?route=' . rawurlencode('_module/crm.one-c-connect/webhook/' . $handle);
    }

    private function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function disableLocal(int $organizationId): void
    {
        $menu = $this->menus->get($organizationId);
        if ($menu === null) {
            return;
        }
        $this->menus->update($organizationId, (int)$menu['revision'], [
            'subscription_state' => 'disabled',
            'current_digest' => null,
            'previous_digest' => null,
            'rotate_until' => null,
            'verification_binding_id' => null,
            'verification_deadline' => null,
            'test_replied_at' => null,
        ]);
    }

    private function restoreDigest(int $organizationId, array $menu): void
    {
        $this->menus->update($organizationId, (int)$menu['revision'], [
            'current_digest' => $menu['current_digest'],
            'previous_digest' => $menu['previous_digest'],
            'rotate_until' => $menu['rotate_until'],
        ]);
    }

    private function client(int $organizationId, array $config): ?ConnectApiClient
    {
        $password = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        if ($password === null) {
            return null;
        }
        return ConnectApiClient::fromConfig(array_merge($config, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
    }
}
