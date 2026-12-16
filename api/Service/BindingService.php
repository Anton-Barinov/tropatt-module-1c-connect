<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Connector\ConnectorCredentialStore;
use Module\Crm\OneCConnect\Repository\BindingRepository;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use Module\Crm\OneCConnect\Repository\OutboxRepository;
use PDO;

final class BindingService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ConfigRepository $configs,
        private readonly BindingRepository $bindings,
        private readonly ConnectorCredentialStore $credentials,
        private readonly ?\Module\Crm\OneCConnect\Http\TransportInterface $transport = null,
        private readonly ?ModuleLogService $log = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    public function list(int $organizationId, string $q, string $state, int $page, int $limit): array
    {
        if (!in_array($state, ['all', 'unbound', 'active', 'paused'], true)) {
            $state = 'all';
        }
        return $this->bindings->employees($organizationId, trim(mb_substr($q, 0, 100, 'UTF-8')), $state, $page, min(50, max(1, $limit)));
    }

    /**
     * Explicit employee lookup: only an active internal member of this
     * workspace. The email is read with an explicit column list and only for
     * the suggest action; it is never returned to the browser.
     */
    private function employeeWithEmail(int $organizationId, string $userPublicId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT u.id, u.public_id, u.login, u.full_name, u.email, u.is_active, u.is_external
            FROM users u JOIN organization_memberships om ON om.user_id = u.id
            WHERE u.public_id = :public AND om.organization_id = :org AND u.deleted_at IS NULL LIMIT 1');
        $stmt->execute(['public' => $userPublicId, 'org' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_active'] !== 1 || (int)$row['is_external'] !== 0) {
            return null;
        }
        return $row;
    }

    /** @return array{ok:bool,error?:string,result?:string,candidate?:array} */
    public function suggest(int $organizationId, string $userPublicId, string $configRevision): array
    {
        $employee = $this->employeeWithEmail($organizationId, $userPublicId);
        if ($employee === null) {
            $this->journal()->warning('binding.suggest_failed', 'Сотрудник для поиска не найден', [
                'user_public_id' => $userPublicId,
                'reason' => 'employee_not_found',
            ], $organizationId);
            return ['ok' => false, 'error' => 'employee_not_found', 'result' => 'manual_only'];
        }
        $currentConfig = $this->configs->get($organizationId);
        $revision = trim($configRevision);
        if ($currentConfig !== null && $revision !== '' && ctype_digit($revision)
            && (int)$revision !== (int)$currentConfig['revision']) {
            return ['ok' => false, 'error' => 'revision_conflict', 'result' => 'manual_only'];
        }
        $email = trim((string)($employee['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'email_missing'];
        }
        // Domain comparison only after trimming; local part is compared byte-exact.
        [$local, $domain] = explode('@', $email, 2);
        $normalizedEmail = $local . '@' . strtolower($domain);
        $duplicates = $this->pdo->prepare('SELECT COUNT(*) FROM users u JOIN organization_memberships om ON om.user_id = u.id
            WHERE om.organization_id = :org AND LOWER(u.email) = :email AND u.deleted_at IS NULL AND u.is_active = 1');
        $duplicates->execute(['org' => $organizationId, 'email' => mb_strtolower($normalizedEmail, 'UTF-8')]);
        if ((int)$duplicates->fetchColumn() > 1) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'email_shared'];
        }

        $config = $this->configs->get($organizationId);
        if ($config === null || $config['line_id'] === null) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'not_configured'];
        }
        $profile = \Module\Crm\OneCConnect\Config\ProfileRegistry::fromConfig($config);
        if ($profile === null || empty($profile['capabilities']['email_lookup'])) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'email_lookup_unverified'];
        }
        $password = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        if ($password === null) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'credentials_missing'];
        }
        $client = ConnectApiClient::fromConfig(array_merge($config, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
        try {
            $subscribers = $client->subscribersByEmail((string)$config['line_id'], $normalizedEmail);
        } catch (ConnectApiException $e) {
            $this->configs->diagnose($organizationId, 'suggest', $e->reasonCode, 0);
            $this->journal()->warning('binding.suggest_failed', 'Поиск сотрудника по email не выполнен', [
                'user_public_id' => $userPublicId,
                'reason' => $e->reasonCode,
            ], $organizationId);
            return ['ok' => false, 'error' => $e->reasonCode === 'rate_limited' ? 'rate_limited' : 'lookup_failed', 'result' => 'lookup_failed'];
        }
        $matches = [];
        foreach ($subscribers as $subscriber) {
            $connectId = strtolower((string)($subscriber['user_id'] ?? $subscriber['subscriber_id'] ?? ''));
            if ($connectId === '' || $connectId === strtolower((string)$config['bot_author_id'])) {
                continue;
            }
            if (empty($subscriber['is_verified'])) {
                continue;
            }
            if (isset($subscriber['email']) && trim((string)$subscriber['email']) !== '') {
                $candidateEmail = trim((string)$subscriber['email']);
                [$candidateLocal, $candidateDomain] = array_pad(explode('@', $candidateEmail, 2), 2, '');
                if ($candidateLocal . '@' . strtolower($candidateDomain) !== $normalizedEmail) {
                    continue;
                }
            }
            $existing = $this->bindings->getByConnectUser($organizationId, $connectId);
            if ($existing !== null && (int)$existing['user_id'] !== (int)$employee['id']) {
                continue;
            }
            $matches[] = [
                'connect_user_id' => $connectId,
                'display_name' => (string)($subscriber['full_name'] ?? $subscriber['name'] ?? $subscriber['display_name'] ?? ''),
                'login' => (string)($subscriber['login'] ?? ''),
            ];
        }
        if ($matches === []) {
            $this->journal()->debug('binding.suggest', 'Поиск по email не дал совпадений', [
                'user_public_id' => $userPublicId,
                'result' => 'none',
            ], $organizationId);
            return ['ok' => true, 'result' => 'none'];
        }
        if (count($matches) > 1) {
            $this->journal()->info('binding.suggest', 'Поиск по email дал несколько совпадений', [
                'user_public_id' => $userPublicId,
                'result' => 'ambiguous',
                'matches' => count($matches),
            ], $organizationId);
            return ['ok' => true, 'result' => 'ambiguous'];
        }
        $this->journal()->info('binding.suggest', 'Найдено совпадение по email', [
            'user_public_id' => $userPublicId,
            'result' => 'match',
            'connect_user_id' => $matches[0]['connect_user_id'],
        ], $organizationId);
        return ['ok' => true, 'result' => 'match', 'candidate' => $matches[0]];
    }

    /**
     * Selectable 1C-Connect users of the configured line. Already bound
     * identifiers, the line itself and the bot specialist are excluded. Only
     * the fields needed for an informed choice are returned to the browser.
     *
     * @return array{ok:bool,result?:string,reason?:string,error?:string,items?:array<int,array<string,string>>,occupied?:array<int,array<string,mixed>>,total?:int}
     */
    public function candidates(int $organizationId): array
    {
        $config = $this->configs->get($organizationId);
        if ($config === null || empty($config['line_id']) || (string)($config['profile_id'] ?? '') === 'reservation') {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'not_configured', 'items' => [], 'total' => 0];
        }
        $profile = \Module\Crm\OneCConnect\Config\ProfileRegistry::fromConfig($config);
        if ($profile === null) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'capability_unavailable', 'items' => [], 'total' => 0];
        }
        $transportType = (string)($profile['transport'] ?? 'rest');
        $canList = $transportType === 'soap_partner'
            ? !empty($profile['capabilities']['employee'])
            : !empty($profile['capabilities']['subscribers']);
        if (!$canList) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'capability_unavailable', 'items' => [], 'total' => 0];
        }
        $password = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        if ($password === null) {
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'credentials_missing', 'items' => [], 'total' => 0];
        }
        $client = ConnectApiClient::fromConfig(array_merge($config, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
        try {
            $rows = $client->subscribersByLine((string)$config['line_id']);
        } catch (ConnectApiException $e) {
            $this->configs->diagnose($organizationId, 'candidates', $e->reasonCode, 0);
            $this->journal()->warning('binding.candidates_failed', 'Не удалось получить список пользователей 1С-Коннект', [
                'reason' => $e->reasonCode,
            ], $organizationId);
            if ($e->reasonCode === 'rate_limited') {
                return ['ok' => false, 'error' => 'rate_limited', 'items' => [], 'total' => 0];
            }
            return ['ok' => true, 'result' => 'manual_only', 'reason' => 'lookup_failed', 'items' => [], 'total' => 0];
        }

        $bound = [];
        $boundStmt = $this->pdo->prepare('SELECT b.connect_user_id, b.active, u.full_name, u.login
            FROM mod_crm_one_c_connect_user_bindings b
            LEFT JOIN organization_memberships om ON om.organization_id = b.organization_id AND om.user_id = b.user_id
            LEFT JOIN users u ON u.id = om.user_id AND u.deleted_at IS NULL AND u.is_active = 1 AND u.is_external = 0
            WHERE b.organization_id = :org');
        $boundStmt->execute(['org' => $organizationId]);
        foreach ($boundStmt->fetchAll(PDO::FETCH_ASSOC) as $owner) {
            $bound[strtolower(trim((string)$owner['connect_user_id']))] = [
                'employee' => trim((string)$owner['full_name']) ?: (string)$owner['login'],
                'active' => (bool)$owner['active'],
            ];
        }
        $occupied = [];
        $blocked = [];
        foreach ([$config['line_id'] ?? '', $config['bot_author_id'] ?? ''] as $blockedId) {
            $blockedId = strtolower(trim((string)$blockedId));
            if ($blockedId !== '') {
                $blocked[$blockedId] = true;
            }
        }

        $items = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawId = $row['user_id'] ?? $row['subscriber_id'] ?? $row['subscriber_user_id'] ?? $row['id'] ?? '';
            $connectId = $this->normalizeConnectId((string)$rawId);
            if ($connectId === null || isset($seen[$connectId]) || isset($blocked[$connectId])) {
                continue;
            }
            $displayName = trim((string)($row['full_name'] ?? $row['display_name'] ?? ''));
            if ($displayName === '') {
                $parts = array_filter([
                    trim((string)($row['surname'] ?? '')),
                    trim((string)($row['name'] ?? '')),
                    trim((string)($row['patronymic'] ?? '')),
                ], static fn(string $part): bool => $part !== '');
                $displayName = implode(' ', $parts);
            }
            $login = mb_substr(trim((string)($row['login'] ?? '')), 0, 120, 'UTF-8');
            if ($displayName === '') {
                $displayName = $login;
            }
            if ($displayName === '') {
                $displayName = $connectId;
            }
            $seen[$connectId] = true;
            if (isset($bound[$connectId])) {
                $occupied[] = ['display_name' => mb_substr($displayName, 0, 200, 'UTF-8')] + $bound[$connectId];
                continue;
            }
            $items[] = [
                'connect_user_id' => $connectId,
                'display_name' => mb_substr($displayName, 0, 200, 'UTF-8'),
                'login' => $login,
                'email' => mb_substr(trim((string)($row['email'] ?? '')), 0, 190, 'UTF-8'),
            ];
        }
        usort($items, static function (array $a, array $b): int {
            return strnatcasecmp($a['display_name'], $b['display_name'])
                ?: strcmp($a['login'], $b['login'])
                ?: strcmp($a['connect_user_id'], $b['connect_user_id']);
        });
        $this->journal()->debug('binding.candidates', 'Получен список пользователей 1С-Коннект', [
            'count' => count($items),
        ], $organizationId);
        return ['ok' => true, 'result' => 'ok', 'items' => $items, 'total' => count($items), 'occupied' => $occupied];
    }

    /** @return array{ok:bool,error?:string,binding?:array} */
    public function create(int $organizationId, array $input, ?int $actorId = null, ?string $suggestionRequestId = null): array
    {
        $employee = $this->employeeWithEmail($organizationId, (string)($input['user_public_id'] ?? ''));
        if ($employee === null) {
            $this->journal()->warning('binding.create_rejected', 'Привязка не создана', ['reason' => 'employee_not_found'], $organizationId);
            return ['ok' => false, 'error' => 'employee_not_found'];
        }
        $connectId = $this->normalizeConnectId((string)($input['connect_user_id'] ?? ''));
        if ($connectId === null) {
            $this->journal()->warning('binding.create_rejected', 'Привязка не создана', [
                'user_public_id' => (string)($input['user_public_id'] ?? ''),
                'reason' => 'invalid_connect_user_id',
            ], $organizationId);
            return ['ok' => false, 'error' => 'invalid_connect_user_id'];
        }
        $config = $this->configs->get($organizationId);
        if ($suggestionRequestId !== null && trim($suggestionRequestId) !== '') {
            if (!$this->suggestionStillValid($organizationId, (int)$actorId, $suggestionRequestId, (string)$employee['public_id'], $connectId, $config)) {
                return ['ok' => false, 'error' => 'suggestion_invalid'];
            }
        }
        if ($config !== null) {
            if ($connectId === strtolower((string)($config['bot_author_id'] ?? ''))) {
                return ['ok' => false, 'error' => 'bot_identity_forbidden'];
            }
            if ($connectId === strtolower((string)($config['line_id'] ?? ''))) {
                return ['ok' => false, 'error' => 'line_identity_forbidden'];
            }
        }
        if ($this->bindings->getByUser($organizationId, (int)$employee['id']) !== null) {
            return ['ok' => false, 'error' => 'user_already_bound'];
        }
        if ($this->bindings->getByConnectUser($organizationId, $connectId) !== null) {
            return ['ok' => false, 'error' => 'connect_id_already_bound'];
        }
        $label = mb_substr(trim((string)($input['connect_label'] ?? '')), 0, 255, 'UTF-8');
        $publicId = 'cbind_' . bin2hex(random_bytes(10));
        $verifiedAt = $this->verifyPair($organizationId, $config, $connectId) ? gmdate('Y-m-d H:i:s') : null;

        $this->pdo->beginTransaction();
        try {
            $this->bindings->create($organizationId, [
                'public_id' => $publicId,
                'user_id' => (int)$employee['id'],
                'user_public_id' => (string)$employee['public_id'],
                'connect_user_id' => $connectId,
                'connect_label' => $label !== '' ? $label : (string)$employee['full_name'],
                'verified_at' => $verifiedAt,
            ]);
            $this->pdo->commit();
        } catch (\PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string)$e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'binding_conflict'];
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $binding = $this->bindings->get($organizationId, $publicId);
        $this->journal()->info('binding.created', $verifiedAt !== null ? 'Привязка создана и подтверждена' : 'Привязка создана без подтверждения', [
            'binding' => $publicId,
            'user_public_id' => (string)$employee['public_id'],
            'connect_user_id' => $connectId,
            'verified' => $verifiedAt !== null,
        ], $organizationId);
        return ['ok' => true, 'binding' => $this->publicBinding($binding), 'verified' => $verifiedAt !== null];
    }

    /** @return array{ok:bool,error?:string,binding?:array} */
    public function update(int $organizationId, string $publicId, array $input, int $expectedRevision): array
    {
        $binding = $this->bindings->get($organizationId, $publicId);
        if ($binding === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ((int)$binding['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $set = [];
        if (array_key_exists('active', $input)) {
            if (!is_bool($input['active'])) {
                return ['ok' => false, 'error' => 'invalid_active'];
            }
            if ($input['active']) {
                if ((string)($binding['verified_at'] ?? '') === '') {
                    return ['ok' => false, 'error' => 'verification_required'];
                }
                $config = $this->configs->get($organizationId);
                if ($config === null) {
                    return ['ok' => false, 'error' => 'not_configured'];
                }
                if (!$this->verifyPair($organizationId, $config, (string)$binding['connect_user_id'])) {
                    $this->journal()->warning('binding.activation_rejected', '1С-Коннект не подтвердил личность сотрудника', [
                        'binding' => $publicId,
                        'connect_user_id' => (string)$binding['connect_user_id'],
                    ], $organizationId);
                    return ['ok' => false, 'error' => 'identity_not_verified'];
                }
                $set['active'] = 1;
                $set['active_since'] = gmdate('Y-m-d H:i:s');
            } else {
                $set['active'] = 0;
                $set['active_since'] = null;
            }
        }
        if (array_key_exists('connect_label', $input)) {
            $set['connect_label'] = mb_substr(trim((string)$input['connect_label']), 0, 255, 'UTF-8');
        }
        if (array_key_exists('connect_user_id', $input)) {
            $newId = $this->normalizeConnectId((string)$input['connect_user_id']);
            if ($newId === null) {
                return ['ok' => false, 'error' => 'invalid_connect_user_id'];
            }
            $requestedActive = array_key_exists('active', $input) ? $input['active'] : (bool)$binding['active'];
            if ($requestedActive === true || ((bool)$binding['active'] && !array_key_exists('active', $input))) {
                return ['ok' => false, 'error' => 'deactivate_before_replace'];
            }
            $config = $this->configs->get($organizationId);
            if ($config !== null && $newId === strtolower((string)$config['line_id'])) {
                return ['ok' => false, 'error' => 'line_identity_forbidden'];
            }
            if ($config !== null && $newId === strtolower((string)$config['bot_author_id'])) {
                return ['ok' => false, 'error' => 'bot_identity_forbidden'];
            }
            $other = $this->bindings->getByConnectUser($organizationId, $newId);
            if ($other !== null && (int)$other['id'] !== (int)$binding['id']) {
                return ['ok' => false, 'error' => 'connect_id_already_bound'];
            }
            $changed = $newId !== strtolower((string)$binding['connect_user_id']);
            if (!$changed && (bool)$binding['active']) {
                return ['ok' => false, 'error' => 'nothing_to_update'];
            }
            if ($changed) {
                $set['connect_label'] = null;
            }
            $set['connect_user_id'] = $newId;
            $set['active'] = 0;
            $set['active_since'] = null;
            $set['verified_at'] = $this->verifyPair($organizationId, $config, $newId) ? gmdate('Y-m-d H:i:s') : null;
            if ($set['verified_at'] === null && ($binding['active'] || $binding['verified_at'])) {
                return ['ok' => false, 'error' => 'identity_not_verified'];
            }
        }
        if ($set === []) {
            return ['ok' => false, 'error' => 'nothing_to_update'];
        }
        $set['revision'] = $expectedRevision + 1;
        try {
            if (!$this->bindings->update($organizationId, $publicId, $expectedRevision, $set)) {
                return ['ok' => false, 'error' => 'revision_conflict'];
            }
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'binding_conflict'];
            }
            throw $e;
        }
        if (isset($set['active']) && (int)$set['active'] === 0) {
            (new OutboxRepository($this->pdo))->cancelPendingForUser($organizationId, (int)$binding['user_id']);
        }
        if (isset($set['connect_user_id'])) {
            try {
                $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_personal_projects WHERE organization_id = :org AND binding_id = :binding')
                    ->execute(['org' => $organizationId, 'binding' => (int)$binding['id']]);
            } catch (\Throwable) {
            }
            $this->clearVerificationForBinding($organizationId, (int)$binding['id']);
        }
        $this->journal()->info('binding.updated', isset($set['active']) ? ((int)$set['active'] === 1 ? 'Привязка активирована' : 'Привязка приостановлена') : 'Привязка изменена', [
            'binding' => $publicId,
            'active' => (bool)($this->bindings->get($organizationId, $publicId)['active'] ?? false),
            'connect_user_id' => (string)($set['connect_user_id'] ?? $binding['connect_user_id']),
            'revision' => $expectedRevision + 1,
        ], $organizationId);
        return ['ok' => true, 'binding' => $this->publicBinding($this->bindings->get($organizationId, $publicId))];
    }

    /** @return array{ok:bool,error?:string} */
    public function delete(int $organizationId, string $publicId, ?int $expectedRevision = null): array
    {
        $binding = $this->bindings->get($organizationId, $publicId);
        if ($binding === null) {
            $this->journal()->warning('binding.delete_failed', 'Привязка не найдена', ['binding' => $publicId], $organizationId);
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ($expectedRevision !== null && (int)$binding['revision'] !== $expectedRevision) {
            return ['ok' => false, 'error' => 'revision_conflict'];
        }
        $this->pdo->beginTransaction();
        try {
            (new OutboxRepository($this->pdo))->cancelPendingForUser($organizationId, (int)$binding['user_id']);
            $this->pdo->prepare('DELETE FROM mod_crm_one_c_connect_personal_projects WHERE organization_id = :org AND binding_id = :binding')
                ->execute(['org' => $organizationId, 'binding' => (int)$binding['id']]);
            $this->bindings->delete($organizationId, $publicId);
            $this->clearVerificationForBinding($organizationId, (int)$binding['id']);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->journal()->info('binding.deleted', 'Привязка удалена', [
            'binding' => $publicId,
            'user_public_id' => (string)$binding['user_public_id'],
            'connect_user_id' => (string)$binding['connect_user_id'],
        ], $organizationId);
        return ['ok' => true];
    }

    public function publicBinding(?array $binding): array
    {
        if ($binding === null) {
            return [];
        }
        return [
            'public_id' => (string)$binding['public_id'],
            'connect_user_id' => (string)$binding['connect_user_id'],
            'connect_label' => $binding['connect_label'],
            'active' => (bool)$binding['active'],
            'verified_at' => $binding['verified_at'],
            'active_since' => $binding['active_since'] ?? null,
            'revision' => (int)$binding['revision'],
            'user_public_id' => (string)$binding['user_public_id'],
        ];
    }

    private function clearVerificationForBinding(int $organizationId, int $bindingId): void
    {
        try {
            $now = gmdate('Y-m-d H:i:s');
            $this->pdo->prepare("UPDATE mod_crm_one_c_connect_menu_configs
                SET subscription_state = 'disabled', current_digest = NULL, previous_digest = NULL,
                    rotate_until = NULL, verification_binding_id = NULL, verification_deadline = NULL,
                    test_replied_at = NULL, revision = revision + 1, updated_at = :now
                WHERE organization_id = :org AND verification_binding_id = :binding AND subscription_state = 'verifying'")
                ->execute(['now' => $now, 'org' => $organizationId, 'binding' => $bindingId]);
            $this->pdo->prepare("UPDATE mod_crm_one_c_connect_menu_configs
                SET verification_binding_id = NULL, verification_deadline = NULL, test_replied_at = NULL,
                    revision = revision + 1, updated_at = :now
                WHERE organization_id = :org AND verification_binding_id = :binding")
                ->execute(['now' => $now, 'org' => $organizationId, 'binding' => $bindingId]);
        } catch (\Throwable) {
        }
    }

    private function suggestionStillValid(
        int $organizationId,
        int $actorId,
        string $requestId,
        string $userPublicId,
        string $connectId,
        ?array $config
    ): bool {
        if ($actorId <= 0 || $config === null) {
            return false;
        }
        $requestId = strtolower(trim($requestId));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestId) !== 1) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM mod_crm_one_c_connect_request_keys
            WHERE organization_id = :org AND actor_id = :actor AND route = :route AND request_id = :request LIMIT 1');
        $stmt->execute([
            'org' => $organizationId,
            'actor' => $actorId,
            'route' => 'POST /bindings/suggest',
            'request' => $requestId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['state'] !== 'completed' || empty($row['result_ref'])) {
            return false;
        }
        $created = UtcTime::ts((string)($row['updated_at'] ?? $row['created_at'] ?? ''));
        if ($created === null || $created < time() - 600) {
            return false;
        }
        $payload = json_decode((string)$row['result_ref'], true);
        $data = is_array($payload) ? ($payload['data'] ?? null) : null;
        if (!is_array($data) || ($data['result'] ?? '') !== 'match' || !is_array($data['candidate'] ?? null)) {
            return false;
        }
        if ((string)($data['user_public_id'] ?? '') !== $userPublicId) {
            return false;
        }
        if (!hash_equals(strtolower((string)($data['candidate']['connect_user_id'] ?? '')), strtolower($connectId))) {
            return false;
        }
        if (isset($data['config_revision']) && (int)$data['config_revision'] !== (int)$config['revision']) {
            return false;
        }
        return true;
    }

    public function normalizeConnectId(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $value) !== 1) {
            return null;
        }
        return $value === '00000000-0000-0000-0000-000000000000' ? null : $value;
    }

    private function verifyPair(int $organizationId, ?array $config, string $connectId): bool
    {
        if ($config === null || $config['line_id'] === null) {
            return false;
        }
        $profile = \Module\Crm\OneCConnect\Config\ProfileRegistry::fromConfig($config);
        if ($profile === null || (empty($profile['capabilities']['subscriptions']) && empty($profile['capabilities']['employee']))) {
            return false;
        }
        $password = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        if ($password === null) {
            return false;
        }
        $client = ConnectApiClient::fromConfig(array_merge($config, ['password' => $password]), $this->transport, new ApiRateLimiter($this->pdo));
        try {
            if (!empty($profile['capabilities']['subscriptions'])) {
                $rows = $client->subscriptions((string)$config['line_id'], $connectId);
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $listedId = strtolower(trim((string)($row['user_id'] ?? $row['subscriber_id'] ?? $row['subscriber_user_id'] ?? $row['id'] ?? '')));
                    if ($listedId === '' || !hash_equals(strtolower($connectId), $listedId)) {
                        continue;
                    }
                    if (array_key_exists('is_verified', $row) && empty($row['is_verified'])) {
                        continue;
                    }
                    if (array_key_exists('subscribed', $row) && !$row['subscribed']) {
                        continue;
                    }
                    if (array_key_exists('is_subscribed', $row) && !$row['is_subscribed']) {
                        continue;
                    }
                    return true;
                }
                return false;
            }
            // SOAP PartnerWebAPI2 has no subscription lookup; SpecialistRead
            // is the documented identity source for this transport.
            return $client->employee((string)$config['line_id'], $connectId) !== null;
        } catch (ConnectApiException) {
            return false;
        }
    }
}
