<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Web\Controller;

use Web\System\Core\Controller;

final class OneCConnectWebController extends Controller
{
    public function index(): void
    {
        $sessionCookieName = trim((string)(getenv('CRM_API_SESSION_COOKIE') ?: 'crm_api_session'));
        $sessionToken = trim((string)($_COOKIE[$sessionCookieName] ?? ''));
        $canView = function_exists('crmWebApiCheckAnyPermission')
            && crmWebApiCheckAnyPermission($sessionToken, ['settings.view', 'settings.manage'], $this->baseDir);
        if (!$canView) {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            echo \Web\System\I18n\EarlyResponse::forbiddenPage($this->baseDir);
            return;
        }
        $canManage = crmWebApiCheckAnyPermission($sessionToken, ['settings.manage'], $this->baseDir);
        $manifest = json_decode((string)@file_get_contents(dirname(__DIR__, 2) . '/manifest.json'), true);
        $version = is_array($manifest) ? (string)($manifest['version'] ?? '1.2.7') : '1.2.7';
        // The chat menu is part of the initial release; do not gate it by a
        // synthetic version history.
        $menuAvailable = $canView;
        $this->render(__DIR__ . '/../template/page/module_1c_connect.php', [
            'title' => '1С-Коннект',
            'route' => 'module-1c-connect',
            'can_manage' => $canManage,
            'module_version' => $version,
            'menu_available' => $menuAvailable,
        ]);
    }
}
