<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\Model\Common\UserRepository;
use Api\System\Library\Service\AuthzService;
use PDO;

/**
 * Builds the actor envelope for a bound employee without a browser session.
 *
 * The actor carries the employee's real id, workspace and permission codes.
 * It is never root and never chosen from the inbound payload: the binding is
 * the only source of identity.
 */
final class ActorFactory
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthzService $authz
    ) {
    }

    /** @return array<string,mixed>|null */
    public function forUser(int $organizationId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT u.id, u.public_id, u.login, u.full_name, u.email, u.locale,
                u.is_active, u.is_external, u.is_root, u.deleted_at
            FROM users u JOIN organization_memberships om ON om.user_id = u.id
            WHERE u.id = :id AND om.organization_id = :org LIMIT 1');
        $stmt->execute(['id' => $userId, 'org' => $organizationId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || (int)$user['is_active'] !== 1 || (int)$user['is_external'] !== 0
            || (string)($user['deleted_at'] ?? '') !== '') {
            return null;
        }
        $actor = [
            'id' => (int)$user['id'],
            'public_id' => (string)$user['public_id'],
            'login' => (string)$user['login'],
            'full_name' => (string)$user['full_name'],
            'email' => (string)($user['email'] ?? ''),
            'locale' => (string)($user['locale'] ?? 'ru-ru'),
            'is_active' => 1,
            'is_external' => 0,
            // A binding must never become a root session. The employee keeps
            // only the permissions their own role grants.
            'is_root' => false,
            'organization_id' => $organizationId,
            'roles' => [],
            'permission_codes' => $this->authz->permissionsForUser([
                'id' => (int)$user['id'],
                'is_root' => false,
                'is_external' => 0,
            ]),
        ];
        $roles = $this->pdo->prepare('SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id');
        $roles->execute(['id' => $userId]);
        $actor['roles'] = array_values(array_filter(array_map('strval', $roles->fetchAll(PDO::FETCH_COLUMN))));
        return $actor;
    }

    /** True for an active internal member of the workspace. */
    public function isActiveEmployee(int $organizationId, int $userId): bool
    {
        return $this->forUser($organizationId, $userId) !== null;
    }
}
