<?php
declare(strict_types=1);

use Module\Crm\OneCConnect\Controller\OneCConnectApiController;

// All administrative routes run in an authenticated workspace and require
// settings.manage (summary additionally accepts settings.view). The webhook is
// the only public route: it has its own Bearer authentication, a random
// unguessable handle and a fixed 256 KiB body limit enforced by the core
// Request before JSON decoding.
return [
    ['methods' => ['GET'], 'route' => '/config', 'controller' => OneCConnectApiController::class, 'action' => 'getConfig', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['PUT'], 'route' => '/config', 'controller' => OneCConnectApiController::class, 'action' => 'saveConfig', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['PUT'], 'route' => '/public-url', 'controller' => OneCConnectApiController::class, 'action' => 'savePublicUrl', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/config/apply', 'controller' => OneCConnectApiController::class, 'action' => 'applyDraft', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['DELETE'], 'route' => '/config/draft', 'controller' => OneCConnectApiController::class, 'action' => 'discardDraft', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/check', 'controller' => OneCConnectApiController::class, 'action' => 'check', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/discover', 'controller' => OneCConnectApiController::class, 'action' => 'discover', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/test', 'controller' => OneCConnectApiController::class, 'action' => 'sendTest', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/test/confirm', 'controller' => OneCConnectApiController::class, 'action' => 'confirmTest', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/notifications/preview', 'controller' => OneCConnectApiController::class, 'action' => 'previewNotifications', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.view', 'settings.manage']],
    ['methods' => ['POST'], 'route' => '/notifications', 'controller' => OneCConnectApiController::class, 'action' => 'setNotifications', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/bindings', 'controller' => OneCConnectApiController::class, 'action' => 'listBindings', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/bindings', 'controller' => OneCConnectApiController::class, 'action' => 'createBinding', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/bindings/candidates', 'controller' => OneCConnectApiController::class, 'action' => 'bindingCandidates', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/bindings/suggest', 'controller' => OneCConnectApiController::class, 'action' => 'suggestBinding', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['PATCH'], 'route' => '/bindings/{id}', 'controller' => OneCConnectApiController::class, 'action' => 'updateBinding', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['DELETE'], 'route' => '/bindings/{id}', 'controller' => OneCConnectApiController::class, 'action' => 'deleteBinding', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/menu/options', 'controller' => OneCConnectApiController::class, 'action' => 'menuOptions', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/menu', 'controller' => OneCConnectApiController::class, 'action' => 'getMenu', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['PUT'], 'route' => '/menu', 'controller' => OneCConnectApiController::class, 'action' => 'saveMenu', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/menu/subscription', 'controller' => OneCConnectApiController::class, 'action' => 'menuSubscription', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/health', 'controller' => OneCConnectApiController::class, 'action' => 'health', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.view', 'settings.manage']],
    ['methods' => ['GET'], 'route' => '/logs', 'controller' => OneCConnectApiController::class, 'action' => 'logs', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.view', 'settings.manage']],
    ['methods' => ['POST'], 'route' => '/logs/clear', 'controller' => OneCConnectApiController::class, 'action' => 'clearLogs', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/operations', 'controller' => OneCConnectApiController::class, 'action' => 'findOperation', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/operations/{id}', 'controller' => OneCConnectApiController::class, 'action' => 'getOperation', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['POST'], 'route' => '/jobs/run', 'controller' => OneCConnectApiController::class, 'action' => 'runJobs', 'auth' => true, 'workspace_required' => true, 'required_permissions' => ['settings.manage']],
    ['methods' => ['GET'], 'route' => '/me/preferences', 'controller' => OneCConnectApiController::class, 'action' => 'getPreferences', 'auth' => true, 'workspace_required' => true, 'required_permissions' => []],
    ['methods' => ['PATCH'], 'route' => '/me/preferences', 'controller' => OneCConnectApiController::class, 'action' => 'savePreferences', 'auth' => true, 'workspace_required' => true, 'required_permissions' => []],
    ['methods' => ['GET'], 'route' => '/me/projects', 'controller' => OneCConnectApiController::class, 'action' => 'getPersonalProjects', 'auth' => true, 'workspace_required' => true, 'required_permissions' => []],
    ['methods' => ['PUT'], 'route' => '/me/projects', 'controller' => OneCConnectApiController::class, 'action' => 'savePersonalProjects', 'auth' => true, 'workspace_required' => true, 'required_permissions' => []],
    ['methods' => ['POST', 'GET', 'PUT', 'PATCH', 'DELETE'], 'route' => '/webhook/{handle}', 'controller' => OneCConnectApiController::class, 'action' => 'webhook', 'auth' => false, 'workspace_required' => false],
];
