<?php declare(strict_types=1); ?>
<?php $title = $t('module_1c_connect.title', '1С-Коннект'); ?>
<?php $canManage = (bool)($can_manage ?? false); ?>
<?php $menuAvailable = (bool)($menu_available ?? false); ?>
<?php $moduleVersion = (string)($module_version ?? '1.2.7'); ?>
<body data-page="module-1c-connect" data-protected="1"><div class="crm-app"><aside class="crm-sidebar"><div class="crm-brand"><span class="crm-brand-mark"></span> TropaTT</div><nav class="nav flex-column crm-nav"></nav></aside>
<div class="crm-main-wrap"><header class="crm-topbar py-2"><div class="container-fluid"></div></header>
<main class="crm-content crm-admin-page crm-module-page" id="onecPage" aria-busy="true">
<?php crm_page_head([
  ['label' => $t('admin_module_detail.link_admin', 'Administration'), 'href' => 'index.php?route=admin'],
  ['label' => $t('admin_module_detail.link_modules', 'Modules'), 'href' => 'index.php?route=admin-modules'],
  ['label' => $t('module_1c_connect.page_title', '1С-Коннект'), 'active' => true],
], $t('module_1c_connect.page_title', '1С-Коннект'), $t('module_1c_connect.subtitle', 'Внутренняя линия: уведомления и задачи из чата.'), '<a class="btn crm-btn-secondary" href="index.php?route=admin-modules">' . htmlspecialchars($t('module_1c_connect.back_to_modules', 'К модулям'), ENT_QUOTES, 'UTF-8') . '</a>'); ?>

<div class="onec-page-loading" id="onecPageLoading" role="status" aria-live="polite"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span><?= htmlspecialchars($t('module_1c_connect.loading_settings', 'Загрузка настроек 1С-Коннект…'), ENT_QUOTES, 'UTF-8') ?></span></div>
<section class="crm-card crm-section-card onec-section" id="onecReadOnlySummary" hidden aria-labelledby="onecReadOnlyHead">
  <div class="crm-section-head"><h2 class="h6 mb-0" id="onecReadOnlyHead"><?= htmlspecialchars($t('module_1c_connect.readonly_title', 'Сводка 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></h2></div>
  <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.readonly_hint', 'Режим просмотра: доступны только состояние подключения, уведомлений, меню и очереди.'), ENT_QUOTES, 'UTF-8') ?></p>
  <dl class="onec-diag" id="onecReadOnlyList"></dl>
</section>

<div class="onec-toolbar" role="status" aria-live="polite" id="onecStatus">
  <button type="button" class="onec-chip" id="onecChipConnection" data-onec-goto="onecTabConnection" title="<?= htmlspecialchars($t('module_1c_connect.open_connection', 'Открыть подключение'), ENT_QUOTES, 'UTF-8') ?>">—</button>
  <button type="button" class="onec-chip" id="onecChipNotifications" data-onec-goto="onecTabNotifications" title="<?= htmlspecialchars($t('module_1c_connect.open_notifications', 'Открыть уведомления'), ENT_QUOTES, 'UTF-8') ?>">—</button>
  <button type="button" class="onec-chip" id="onecChipMenu" data-onec-goto="onecTabMenu" title="<?= htmlspecialchars($t('module_1c_connect.open_menu', 'Открыть меню в чате'), ENT_QUOTES, 'UTF-8') ?>">—</button>
  <button type="button" class="onec-chip" id="onecChipFiles" data-onec-goto="onecTabMenu" data-onec-subtab="onecMenuFilesPane" title="<?= htmlspecialchars($t('module_1c_connect.open_files', 'Открыть настройки файлов'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($t('module_1c_connect.files_unsupported', 'Файлы: не проверено'), ENT_QUOTES, 'UTF-8') ?></button>
  <span class="ms-auto small text-muted" id="onecVersion">v<?= htmlspecialchars($moduleVersion, ENT_QUOTES, 'UTF-8') ?></span>
</div>

<ul class="nav nav-tabs onec-main-tabs" id="onecMainTabs" role="tablist" aria-label="<?= htmlspecialchars($t('module_1c_connect.sections_aria', 'Разделы 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?>">
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnWizard" data-onec-tab="onecTabWizard" aria-controls="onecTabWizard" aria-selected="false"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.wizard', 'Мастер настройки'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link active" type="button" role="tab" id="onecTabBtnConnection" data-onec-tab="onecTabConnection" aria-controls="onecTabConnection" aria-selected="true"><i class="fa-solid fa-plug" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.connection', 'Подключение'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnEmployees" data-onec-tab="onecTabEmployees" aria-controls="onecTabEmployees" aria-selected="false"><i class="fa-solid fa-users" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.employees', 'Сотрудники'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnNotifications" data-onec-tab="onecTabNotifications" aria-controls="onecTabNotifications" aria-selected="false"><i class="fa-solid fa-bell" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.notifications', 'Уведомления'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <?php if ($menuAvailable): ?>
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnMenu" data-onec-tab="onecTabMenu" aria-controls="onecTabMenu" aria-selected="false"><i class="fa-solid fa-comments" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.menu', 'Меню в чате'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <?php endif; ?>
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnPersonal" data-onec-tab="onecTabPersonal" aria-controls="onecTabPersonal" aria-selected="false"><i class="fa-solid fa-sliders" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.personal', 'Личные'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnDiagnostics" data-onec-tab="onecTabDiagnostics" aria-controls="onecTabDiagnostics" aria-selected="false"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.diagnostics', 'Диагностика'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="onecTabBtnLogs" data-onec-tab="onecTabLogs" aria-controls="onecTabLogs" aria-selected="false"><i class="fa-solid fa-file-lines" aria-hidden="true"></i><span><?= htmlspecialchars($t('module_1c_connect.log', 'Журнал'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
</ul>

<div class="tab-content onec-tab-content">
  <div class="onec-pane" id="onecTabWizard" role="tabpanel" aria-labelledby="onecTabBtnWizard" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecWizardSection" aria-labelledby="onecWizardHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecWizardHead"><?= htmlspecialchars($t('module_1c_connect.wizard_title', 'Пошаговая настройка модуля'), ENT_QUOTES, 'UTF-8') ?></h2><span class="onec-step-state" id="onecWizardProgressLabel">—</span></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.wizard_hint', 'Мастер проведёт от выбора сервера до первого уведомления. Все параметры можно изменить позже на вкладках модуля.'), ENT_QUOTES, 'UTF-8') ?></p>
      <ol class="onec-wizard-steps" id="onecWizardSteps" role="tablist">
        <li><button type="button" data-onec-wstep="1"><span class="onec-wizard-num">1</span><span><?= htmlspecialchars($t('module_1c_connect.wstep_server', 'Сервер'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
        <li><button type="button" data-onec-wstep="2"><span class="onec-wizard-num">2</span><span><?= htmlspecialchars($t('module_1c_connect.wstep_employees', 'Сотрудники'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
        <li><button type="button" data-onec-wstep="3"><span class="onec-wizard-num">3</span><span><?= htmlspecialchars($t('module_1c_connect.wstep_test', 'Проверка'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
        <li><button type="button" data-onec-wstep="4"><span class="onec-wizard-num">4</span><span><?= htmlspecialchars($t('module_1c_connect.wstep_notifications', 'Уведомления'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
        <li><button type="button" data-onec-wstep="5"><span class="onec-wizard-num">5</span><span><?= htmlspecialchars($t('module_1c_connect.wstep_done', 'Готово'), ENT_QUOTES, 'UTF-8') ?></span></button></li>
      </ol>
      <div class="onec-wizard-content">
        <div class="onec-wizard-panel" data-onec-wpanel="1">
          <h3 class="h6"><?= htmlspecialchars($t('module_1c_connect.wstep_server_title', 'Шаг 1. Сервер и доступы API'), ENT_QUOTES, 'UTF-8') ?></h3>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.wstep_server_hint', 'Выберите готовый профиль или настройте свой сервер, затем нажмите «Найти линии и специалистов» — мастер сам подставит доступные идентификаторы.'), ENT_QUOTES, 'UTF-8') ?></p>
      <div id="onecWizardAddress"></div>
          <div class="onec-grid">
            <div class="onec-field onec-field-wide">
              <label class="form-label" for="onecWzProfile"><?= htmlspecialchars($t('module_1c_connect.profile', 'Профиль сервера'), ENT_QUOTES, 'UTF-8') ?></label>
              <div class="onec-profile-row">
                <select class="form-select" id="onecWzProfile"<?= $canManage ? '' : ' disabled' ?>></select>
                <button type="button" class="btn crm-btn-secondary" id="onecWzProfileMakeCustom"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.profile_customize', 'Настроить свой профиль'), ENT_QUOTES, 'UTF-8') ?></button>
              </div>
              <div class="form-text" id="onecWzProfileHint"></div>
            </div>
            <div class="onec-field">
              <label class="form-label" for="onecWzLogin"><?= htmlspecialchars($t('module_1c_connect.login', 'Логин API'), ENT_QUOTES, 'UTF-8') ?></label>
              <input class="form-control" id="onecWzLogin" maxlength="255" autocomplete="off"<?= $canManage ? '' : ' disabled' ?>>
            </div>
            <div class="onec-field">
              <label class="form-label" for="onecWzPassword"><?= htmlspecialchars($t('module_1c_connect.password', 'Пароль API'), ENT_QUOTES, 'UTF-8') ?></label>
              <input class="form-control" id="onecWzPassword" type="password" maxlength="512" autocomplete="new-password" placeholder="<?= htmlspecialchars($t('module_1c_connect.password_keep', 'Оставьте пустым'), ENT_QUOTES, 'UTF-8') ?>"<?= $canManage ? '' : ' disabled' ?>>
            </div>
          </div>
          <div class="onec-custom-profile" id="onecWzCustomFields" hidden></div>
          <div class="onec-actions">
            <button type="button" class="btn crm-btn-secondary" id="onecWzDiscover"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.discover', 'Найти линии и специалистов'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-primary" id="onecWzSaveCheck"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.save_check', 'Сохранить и проверить'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
          <button type="button" class="btn crm-btn-primary" id="onecWzApplyDraft" hidden><?= htmlspecialchars($t('module_1c_connect.apply_draft', 'Переключить подключение'), ENT_QUOTES, 'UTF-8') ?></button>
          <p class="onec-note" id="onecWzDraft" hidden></p>
          <p class="onec-note" id="onecWzNote" role="status" aria-live="polite"></p>
          <div class="onec-wizard-discovery" id="onecWzDiscovery">
            <div class="onec-grid">
              <div class="onec-field">
                <label class="form-label" for="onecWzLineId"><?= htmlspecialchars($t('module_1c_connect.line_uuid', 'UUID линии'), ENT_QUOTES, 'UTF-8') ?></label>
                <select class="form-select" id="onecWzLineSelect" hidden aria-label="<?= htmlspecialchars($t('module_1c_connect.line_select', 'Найденные линии'), ENT_QUOTES, 'UTF-8') ?>"></select>
                <input class="form-control onec-mono" id="onecWzLineId" maxlength="36" spellcheck="false"<?= $canManage ? '' : ' disabled' ?>>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecWzAuthorId"><?= htmlspecialchars($t('module_1c_connect.author_uuid', 'UUID специалиста-бота (author_id)'), ENT_QUOTES, 'UTF-8') ?></label>
                <select class="form-select" id="onecWzAuthorSelect" hidden aria-label="<?= htmlspecialchars($t('module_1c_connect.author_select', 'Найденные специалисты'), ENT_QUOTES, 'UTF-8') ?>"></select>
                <input class="form-control onec-mono" id="onecWzAuthorId" maxlength="36" spellcheck="false"<?= $canManage ? '' : ' disabled' ?>>
              </div>
            </div>
            <ul class="onec-checks" id="onecWzChecks" aria-live="polite"></ul>
          </div>
        </div>

        <div class="onec-wizard-panel" data-onec-wpanel="2" hidden>
          <h3 class="h6"><?= htmlspecialchars($t('module_1c_connect.wstep_employees_title', 'Шаг 2. Привяжите сотрудников к 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></h3>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.wstep_employees_hint', 'Каждому сотруднику CRM нужен свой пользователь в 1С-Коннект. Нажмите «Привязать сотрудника», найдите его по email или укажите UUID вручную, затем сверьте данные и активируйте привязку.'), ENT_QUOTES, 'UTF-8') ?></p>
          <ol class="onec-bind-guide">
            <li><?= htmlspecialchars($t('module_1c_connect.bind_guide_1', 'Найдите сотрудника в списке ниже.'), ENT_QUOTES, 'UTF-8') ?></li>
            <li><?= htmlspecialchars($t('module_1c_connect.bind_guide_2', 'Нажмите «Привязать сотрудника» и укажите его пользователя в 1С-Коннект: по email или по UUID.'), ENT_QUOTES, 'UTF-8') ?></li>
            <li><?= htmlspecialchars($t('module_1c_connect.bind_guide_3', 'Сверьте сотрудника и адресата 1С-Коннект, затем нажмите «Активировать привязку».'), ENT_QUOTES, 'UTF-8') ?></li>
          </ol>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.bind_guide_uuid', 'UUID — это идентификатор сотрудника в 1С-Коннект, а не специалиста-бота линии. Его можно скопировать из карточки пользователя в 1С-Коннект или уточнить у администратора 1С-Коннект.'), ENT_QUOTES, 'UTF-8') ?></p>
          <div class="onec-wizard-callout" id="onecWzBindProgress" role="status" aria-live="polite"></div>
          <div class="onec-filters">
            <input class="form-control" id="onecWzEmployeeSearch" type="search" placeholder="<?= htmlspecialchars($t('module_1c_connect.search_employee', 'Имя или логин'), ENT_QUOTES, 'UTF-8') ?>">
            <button type="button" class="btn crm-btn-secondary" id="onecWzEmployeesReload"><?= htmlspecialchars($t('module_1c_connect.refresh', 'Обновить'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
          <div class="onec-table-wrap"><table class="onec-table" id="onecWzEmployeesTable"><thead><tr>
            <th><?= htmlspecialchars($t('module_1c_connect.col_employee', 'Сотрудник'), ENT_QUOTES, 'UTF-8') ?></th>
            <th><?= htmlspecialchars($t('module_1c_connect.uuid_1c', 'UUID пользователя 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></th>
            <th><?= htmlspecialchars($t('module_1c_connect.col_state', 'Состояние'), ENT_QUOTES, 'UTF-8') ?></th>
            <th class="text-end"><?= htmlspecialchars($t('module_1c_connect.col_actions', 'Действия'), ENT_QUOTES, 'UTF-8') ?></th>
          </tr></thead><tbody id="onecWzEmployeesBody"><tr><td colspan="4" class="text-muted"><?= htmlspecialchars($t('module_1c_connect.loading', 'Загрузка…'), ENT_QUOTES, 'UTF-8') ?></td></tr></tbody></table></div>
          <div class="onec-pagination" id="onecWzEmployeesPager"></div>
          <p class="onec-note" id="onecWzEmployeesNote" role="status" aria-live="polite"></p>
        </div>

        <div class="onec-wizard-panel" data-onec-wpanel="3" hidden>
          <h3 class="h6"><?= htmlspecialchars($t('module_1c_connect.wstep_test_title', 'Шаг 3. Проверьте доставку'), ENT_QUOTES, 'UTF-8') ?></h3>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.wstep_test_hint', 'Отправьте тестовое сообщение на активную привязку и подтвердите получение в 1С-Коннект.'), ENT_QUOTES, 'UTF-8') ?></p>
          <label for="onecWzRecipient" class="form-label"><?= htmlspecialchars($t('module_1c_connect.test_recipient_label', 'Получатель теста'), ENT_QUOTES, 'UTF-8') ?></label>
          <select class="form-select" id="onecWzRecipient" disabled></select>
          <div class="onec-actions">
            <button type="button" class="btn crm-btn-primary" id="onecWzSendTest"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.send_test', 'Отправить тест'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecWzConfirmTest" hidden><?= htmlspecialchars($t('module_1c_connect.got_test', 'Я получил тест'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
          <p class="onec-note" id="onecWzTestNote" role="status" aria-live="polite"></p>
        </div>

        <div class="onec-wizard-panel" data-onec-wpanel="4" hidden>
          <h3 class="h6"><?= htmlspecialchars($t('module_1c_connect.wstep_notifications_title', 'Шаг 4. Включите уведомления'), ENT_QUOTES, 'UTF-8') ?></h3>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.wstep_notifications_hint', 'Выберите основные события и включите канал. Точные параметры можно настроить на вкладке «Уведомления».'), ENT_QUOTES, 'UTF-8') ?></p>
          <fieldset class="onec-fieldset">
            <legend><?= htmlspecialchars($t('module_1c_connect.events_legend', 'Что отправлять'), ENT_QUOTES, 'UTF-8') ?></legend>
            <div class="onec-toggles">
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecWzEventCreate"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_create', 'Создание задачи'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecWzEventUpdate"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_update', 'Изменение, назначение, статус'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecWzEventComment"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_comment', 'Чужой комментарий'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecWzSkipOwn"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.skip_own', 'Не уведомлять о своих действиях'), ENT_QUOTES, 'UTF-8') ?></span></label>
            </div>
          </fieldset>
          <div class="onec-grid">
            <div class="onec-field">
              <label class="form-label" for="onecWzFormatPreset"><?= htmlspecialchars($t('module_1c_connect.format', 'Формат сообщения'), ENT_QUOTES, 'UTF-8') ?></label>
              <select class="form-select" id="onecWzFormatPreset"<?= $canManage ? '' : ' disabled' ?>>
                <option value="original"><?= htmlspecialchars($t('module_1c_connect.format_original', 'Стандартный'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="short"><?= htmlspecialchars($t('module_1c_connect.format_short', 'Коротко'), ENT_QUOTES, 'UTF-8') ?></option>
              </select>
            </div>
            <div class="onec-field">
              <label class="form-label" for="onecWzReassignment"><?= htmlspecialchars($t('module_1c_connect.reassignment', 'При смене исполнителя'), ENT_QUOTES, 'UTF-8') ?></label>
              <select class="form-select" id="onecWzReassignment"<?= $canManage ? '' : ' disabled' ?>>
                <option value="current"><?= htmlspecialchars($t('module_1c_connect.reassign_current', 'Только новому'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="both"><?= htmlspecialchars($t('module_1c_connect.reassign_both', 'Новому и прежнему'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="previous"><?= htmlspecialchars($t('module_1c_connect.reassign_previous', 'Только прежнему'), ENT_QUOTES, 'UTF-8') ?></option>
              </select>
            </div>
          </div>
          <div class="onec-actions">
            <button type="button" class="btn crm-btn-secondary" id="onecWzSaveNotifications"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.save_notifications', 'Сохранить уведомления'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-primary" id="onecWzToggleNotifications"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.start_notifications', 'Включить уведомления'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
          <p class="onec-note" id="onecWzNotifyNote" role="status" aria-live="polite"></p>
        </div>

        <div class="onec-wizard-panel" data-onec-wpanel="5" hidden>
          <h3 class="h6"><?= htmlspecialchars($t('module_1c_connect.wstep_done_title', 'Настройка завершена'), ENT_QUOTES, 'UTF-8') ?></h3>
          <div class="onec-wizard-summary" id="onecWzSummary"></div>
          <div class="onec-actions">
            <button type="button" class="btn crm-btn-secondary" id="onecWzOpenConnection"><?= htmlspecialchars($t('module_1c_connect.connection', 'Подключение'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecWzOpenMenu"><?= htmlspecialchars($t('module_1c_connect.menu', 'Меню в чате'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecWzOpenDiag"><?= htmlspecialchars($t('module_1c_connect.diagnostics', 'Диагностика'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecWzOpenLogs"><?= htmlspecialchars($t('module_1c_connect.log', 'Журнал'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
        </div>
      </div>
      <div class="onec-wizard-nav">
        <button type="button" class="btn crm-btn-secondary" id="onecWzPrev"><?= htmlspecialchars($t('module_1c_connect.prev', 'Назад'), ENT_QUOTES, 'UTF-8') ?></button>
        <button type="button" class="btn crm-btn-primary" id="onecWzNext"><?= htmlspecialchars($t('module_1c_connect.next', 'Далее'), ENT_QUOTES, 'UTF-8') ?></button>
      </div>
    </section>
  </div>

  <div class="onec-pane active" id="onecTabConnection" role="tabpanel" aria-labelledby="onecTabBtnConnection" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecConnectionSection" aria-labelledby="onecConnectionHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecConnectionHead"><?= htmlspecialchars($t('module_1c_connect.connection', 'Подключение'), ENT_QUOTES, 'UTF-8') ?></h2><span class="onec-step-state" data-step="connection">—</span></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.connection_hint', 'Профиль сервера и доступы API. Пароль хранится зашифрованным и никогда не возвращается в браузер.'), ENT_QUOTES, 'UTF-8') ?></p>
      <div id="onecConnectionAddress"></div>
      <form id="onecConfigForm" class="onec-form" autocomplete="off">
        <div class="onec-grid">
          <div class="onec-field onec-field-wide">
            <label class="form-label" for="onecProfile"><?= htmlspecialchars($t('module_1c_connect.profile', 'Профиль сервера'), ENT_QUOTES, 'UTF-8') ?></label>
            <div class="onec-profile-row">
              <select class="form-select" id="onecProfile" name="profile_id"<?= $canManage ? '' : ' disabled' ?>></select>
              <button type="button" class="btn crm-btn-secondary" id="onecProfileMakeCustom"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.profile_customize', 'Настроить свой профиль'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
            <div class="form-text" id="onecProfileHint"></div>
          </div>
          <div class="onec-field">
            <label class="form-label" for="onecLineId"><?= htmlspecialchars($t('module_1c_connect.line_uuid', 'UUID линии'), ENT_QUOTES, 'UTF-8') ?></label>
            <input class="form-control onec-mono" id="onecLineId" name="line_id" maxlength="36" spellcheck="false"<?= $canManage ? '' : ' disabled' ?>>
            <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.line_uuid_help', 'UUID линии поддержки, в которую сотрудники пишут в 1С-Коннект. Обычно используется одна линия.'), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
          <div class="onec-field">
            <label class="form-label" for="onecAuthorId"><?= htmlspecialchars($t('module_1c_connect.author_uuid', 'UUID специалиста-бота (author_id)'), ENT_QUOTES, 'UTF-8') ?></label>
            <input class="form-control onec-mono" id="onecAuthorId" name="bot_author_id" maxlength="36" spellcheck="false"<?= $canManage ? '' : ' disabled' ?>>
            <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.author_uuid_help', 'UUID специалиста-бота: от его имени бот отправляет уведомления и отвечает в чат. Это не бот линии и не учётная запись API.'), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
          <div class="onec-field">
            <label class="form-label" for="onecLogin"><?= htmlspecialchars($t('module_1c_connect.login', 'Логин API'), ENT_QUOTES, 'UTF-8') ?></label>
            <input class="form-control" id="onecLogin" name="login" maxlength="255" autocomplete="off"<?= $canManage ? '' : ' disabled' ?>>
          </div>
          <div class="onec-field">
            <label class="form-label" for="onecPassword"><?= htmlspecialchars($t('module_1c_connect.password', 'Пароль API'), ENT_QUOTES, 'UTF-8') ?></label>
            <input class="form-control" id="onecPassword" name="password" type="password" maxlength="512" autocomplete="new-password" placeholder="<?= htmlspecialchars($t('module_1c_connect.password_keep', 'Оставьте пустым'), ENT_QUOTES, 'UTF-8') ?>"<?= $canManage ? '' : ' disabled' ?>>
            <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.password_help', 'Пустое поле сохраняет текущий пароль; значение хранится зашифрованным.'), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
        </div>
        <div class="onec-custom-profile" id="onecCustomProfileFields" hidden></div>
        <div class="onec-wizard-callout" id="onecDraftCallout" hidden>
          <span id="onecDraftSummary"></span>
        </div>
        <div class="onec-actions">
          <button type="submit" class="btn crm-btn-primary" id="onecSaveConfig"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.save_check', 'Сохранить и проверить'), ENT_QUOTES, 'UTF-8') ?></button>
          <button type="button" class="btn crm-btn-secondary" id="onecCheckConfig"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.check_connection', 'Проверить соединение'), ENT_QUOTES, 'UTF-8') ?></button>
          <button type="button" class="btn crm-btn-primary" id="onecApplyDraft" hidden><?= htmlspecialchars($t('module_1c_connect.apply_draft', 'Переключить подключение'), ENT_QUOTES, 'UTF-8') ?></button>
          <button type="button" class="btn crm-btn-secondary" id="onecCancelDraft" hidden><?= htmlspecialchars($t('module_1c_connect.delete_draft', 'Удалить черновик'), ENT_QUOTES, 'UTF-8') ?></button>
        </div>
        <p class="onec-note" id="onecConfigNote" role="status" aria-live="polite"></p>
        <ul class="onec-checks" id="onecChecks" aria-live="polite"></ul>
      </form>
    </section>
  </div>

  <div class="onec-pane" id="onecTabEmployees" role="tabpanel" aria-labelledby="onecTabBtnEmployees" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecEmployeesSection" aria-labelledby="onecEmployeesHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecEmployeesHead"><?= htmlspecialchars($t('module_1c_connect.employees', 'Сотрудники'), ENT_QUOTES, 'UTF-8') ?></h2><span class="onec-step-state" data-step="employees">—</span></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.employees_hint', 'Привяжите сотрудников CRM к пользователям 1С-Коннект. Активная привязка включает уведомления и команды из чата; приостановленная — сохраняется, но не доставляет сообщения.'), ENT_QUOTES, 'UTF-8') ?></p>
      <div class="onec-wizard-callout" id="onecEmployeesSummary" role="status" aria-live="polite"></div>
      <div class="onec-filters">
        <input class="form-control" id="onecEmployeeSearch" type="search" placeholder="<?= htmlspecialchars($t('module_1c_connect.search_employee', 'Имя или логин'), ENT_QUOTES, 'UTF-8') ?>">
        <select class="form-select" id="onecEmployeeState" aria-label="<?= htmlspecialchars($t('module_1c_connect.filter_state_aria', 'Фильтр по состоянию привязки'), ENT_QUOTES, 'UTF-8') ?>">
          <option value="all"><?= htmlspecialchars($t('module_1c_connect.filter_all', 'Все'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="unbound"><?= htmlspecialchars($t('module_1c_connect.filter_unbound', 'Без привязки'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="active"><?= htmlspecialchars($t('module_1c_connect.filter_active', 'Активны'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="paused"><?= htmlspecialchars($t('module_1c_connect.filter_paused', 'Приостановлены'), ENT_QUOTES, 'UTF-8') ?></option>
        </select>
        <button type="button" class="btn crm-btn-secondary" id="onecEmployeeReload"><?= htmlspecialchars($t('module_1c_connect.refresh', 'Обновить'), ENT_QUOTES, 'UTF-8') ?></button>
        <button type="button" class="btn crm-btn-secondary" id="onecSuggestSelected"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.suggest_selected', 'Найти по почте выбранных'), ENT_QUOTES, 'UTF-8') ?></button>
        <button type="button" class="btn crm-btn-secondary" id="onecSuggestStop" hidden><?= htmlspecialchars($t('module_1c_connect.stop', 'Остановить'), ENT_QUOTES, 'UTF-8') ?></button>
      </div>
      <p class="small text-muted" id="onecSuggestHint"><?= htmlspecialchars($t('module_1c_connect.suggest_selected_hint', 'CRM передаст email выбранных сотрудников без привязки настроенному серверу 1С-Коннект (не более 25 за запуск).'), ENT_QUOTES, 'UTF-8') ?></p>
      <div class="onec-table-wrap"><table class="onec-table"><thead><tr>
        <th style="width:2.2rem"><input class="form-check-input" type="checkbox" id="onecEmployeesSelectAll" aria-label="<?= htmlspecialchars($t('module_1c_connect.select_all', 'Выбрать всех без привязки'), ENT_QUOTES, 'UTF-8') ?>"></th>
        <th><?= htmlspecialchars($t('module_1c_connect.col_employee', 'Сотрудник'), ENT_QUOTES, 'UTF-8') ?></th>
        <th><?= htmlspecialchars($t('module_1c_connect.uuid_1c', 'UUID пользователя 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></th>
        <th><?= htmlspecialchars($t('module_1c_connect.col_state', 'Состояние'), ENT_QUOTES, 'UTF-8') ?></th>
        <th class="text-end"><?= htmlspecialchars($t('module_1c_connect.col_actions', 'Действия'), ENT_QUOTES, 'UTF-8') ?></th>
      </tr></thead><tbody id="onecEmployeesBody"><tr><td colspan="5" class="text-muted"><?= htmlspecialchars($t('module_1c_connect.loading', 'Загрузка…'), ENT_QUOTES, 'UTF-8') ?></td></tr></tbody></table></div>
      <div class="onec-pagination" id="onecEmployeesPager"></div>
      <p class="onec-note" id="onecEmployeesNote" role="status" aria-live="polite"></p>
    </section>
  </div>

  <div class="onec-pane" id="onecTabNotifications" role="tabpanel" aria-labelledby="onecTabBtnNotifications" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecNotifySection" aria-labelledby="onecNotifyHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecNotifyHead"><?= htmlspecialchars($t('module_1c_connect.notifications', 'Уведомления'), ENT_QUOTES, 'UTF-8') ?></h2><span class="onec-step-state" data-step="notifications">—</span></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.notifications_hint', 'События, которые уходят в линию, и формат сообщения. Предпросмотр использует те же поля, что и реальная отправка.'), ENT_QUOTES, 'UTF-8') ?></p>
      <ul class="nav nav-tabs onec-subtabs" id="onecNotifyTabs" role="tablist" aria-label="<?= htmlspecialchars($t('module_1c_connect.notifications', 'Уведомления'), ENT_QUOTES, 'UTF-8') ?>">
        <li class="nav-item" role="presentation"><button class="nav-link active" type="button" role="tab" data-onec-subtab="onecNotifyEventsPane" aria-controls="onecNotifyEventsPane" aria-selected="true"><?= htmlspecialchars($t('module_1c_connect.subtab_events', 'События и формат'), ENT_QUOTES, 'UTF-8') ?></button></li>
        <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" data-onec-subtab="onecNotifyPreviewPane" aria-controls="onecNotifyPreviewPane" aria-selected="false"><?= htmlspecialchars($t('module_1c_connect.subtab_preview', 'Предпросмотр'), ENT_QUOTES, 'UTF-8') ?></button></li>
      </ul>
      <div class="onec-subtabs-content">
        <div class="onec-pane active" id="onecNotifyEventsPane" role="tabpanel">
          <fieldset class="onec-fieldset">
            <legend><?= htmlspecialchars($t('module_1c_connect.events_legend', 'Что отправлять'), ENT_QUOTES, 'UTF-8') ?></legend>
            <div class="onec-toggles">
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecEventCreate"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_create', 'Создание задачи'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecEventUpdate"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_update_group', 'Изменения в задаче'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecEventComment"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_comment', 'Чужой комментарий'), ENT_QUOTES, 'UTF-8') ?></span></label>
            </div>
            <div class="onec-fieldset onec-event-details">
              <div class="onec-toggles">
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecEventAssign"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_assign', 'Назначение или смена исполнителя'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecEventStatus"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_status', 'Изменение статуса'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecEventFields"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.event_fields', 'Прочие изменения'), ENT_QUOTES, 'UTF-8') ?></span></label>
              </div>
              <div class="onec-toggles onec-nested-toggles" id="onecEventFieldList">
                <?php foreach ([['title','field_title','Заголовок'],['description','field_description','Описание'],['priority','field_priority','Приоритет'],['dates','field_dates','Сроки'],['project','field_project','Проект'],['client','field_client','Клиент']] as $field): ?>
                <label class="form-check"><input class="form-check-input" type="checkbox" data-onec-event-field="<?= $field[0] ?>"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.' . $field[1], $field[2]), ENT_QUOTES, 'UTF-8') ?></span></label>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="onec-skip-self">
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecSkipOwn"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.skip_own', 'Не уведомлять о своих действиях'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <div class="onec-toggles onec-nested-toggles onec-skip-self-details">
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecSkipSelfCreate"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.skip_self_create', 'при создании'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecSkipSelfAssign"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.skip_self_assign', 'при назначении'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecSkipSelfChange"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.skip_self_change', 'при изменении'), ENT_QUOTES, 'UTF-8') ?></span></label>
              </div>
            </div>
          </fieldset>
          <div class="onec-grid">
            <div class="onec-field">
              <label class="form-label" for="onecFormatPreset"><?= htmlspecialchars($t('module_1c_connect.format', 'Формат сообщения'), ENT_QUOTES, 'UTF-8') ?></label>
              <select class="form-select" id="onecFormatPreset"<?= $canManage ? '' : ' disabled' ?>>
                <option value="original"><?= htmlspecialchars($t('module_1c_connect.format_original', 'Стандартный'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="short"><?= htmlspecialchars($t('module_1c_connect.format_short', 'Коротко'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="custom"><?= htmlspecialchars($t('module_1c_connect.format_custom', 'Настраиваемый'), ENT_QUOTES, 'UTF-8') ?></option>
              </select>
              <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.format_hint', 'Стандартный: клиент, номер задачи, номер проекта, название и ссылка (если клиента или проекта нет — номер задачи, название и ссылка). Коротко: номер задачи, название и ссылка.'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="onec-field">
              <label class="form-label" for="onecReassignment"><?= htmlspecialchars($t('module_1c_connect.reassignment', 'При смене исполнителя'), ENT_QUOTES, 'UTF-8') ?></label>
              <select class="form-select" id="onecReassignment"<?= $canManage ? '' : ' disabled' ?>>
                <option value="current"><?= htmlspecialchars($t('module_1c_connect.reassign_current', 'Только новому'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="both"><?= htmlspecialchars($t('module_1c_connect.reassign_both', 'Новому и прежнему'), ENT_QUOTES, 'UTF-8') ?></option>
                <option value="previous"><?= htmlspecialchars($t('module_1c_connect.reassign_previous', 'Только прежнему'), ENT_QUOTES, 'UTF-8') ?></option>
              </select>
            </div>
          </div>
          <details class="onec-advanced" id="onecNotifyAdvanced">
            <summary><?= htmlspecialchars($t('module_1c_connect.advanced', 'Дополнительные параметры'), ENT_QUOTES, 'UTF-8') ?></summary>
            <div class="onec-grid">
              <div class="onec-field">
                <label class="form-label" for="onecFormatTaskNumber"><?= htmlspecialchars($t('module_1c_connect.format_task_number', 'Номер задачи'), ENT_QUOTES, 'UTF-8') ?></label>
                <select class="form-select" id="onecFormatTaskNumber"<?= $canManage ? '' : ' disabled' ?>>
                  <option value="key"><?= htmlspecialchars($t('module_1c_connect.format_key', 'Человекочитаемый ключ'), ENT_QUOTES, 'UTF-8') ?></option>
                  <option value="public_id"><?= htmlspecialchars($t('module_1c_connect.format_public_id', 'Публичный ID'), ENT_QUOTES, 'UTF-8') ?></option>
                </select>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFormatProjectNumber"><?= htmlspecialchars($t('module_1c_connect.format_project_number', 'Номер проекта'), ENT_QUOTES, 'UTF-8') ?></label>
                <select class="form-select" id="onecFormatProjectNumber"<?= $canManage ? '' : ' disabled' ?>>
                  <option value="prefix"><?= htmlspecialchars($t('module_1c_connect.format_prefix', 'Префикс проекта'), ENT_QUOTES, 'UTF-8') ?></option>
                  <option value="public_id"><?= htmlspecialchars($t('module_1c_connect.format_public_id', 'Публичный ID'), ENT_QUOTES, 'UTF-8') ?></option>
                </select>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFormatContextMode"><?= htmlspecialchars($t('module_1c_connect.format_context_mode', 'Связка клиента и проекта'), ENT_QUOTES, 'UTF-8') ?></label>
                <select class="form-select" id="onecFormatContextMode"<?= $canManage ? '' : ' disabled' ?>>
                  <option value="paired"><?= htmlspecialchars($t('module_1c_connect.format_paired', 'Парой в одной строке'), ENT_QUOTES, 'UTF-8') ?></option>
                  <option value="independent"><?= htmlspecialchars($t('module_1c_connect.format_independent', 'Независимыми строками'), ENT_QUOTES, 'UTF-8') ?></option>
                </select>
              </div>
              <div class="onec-field">
                <label class="form-check mt-4"><input class="form-check-input" type="checkbox" id="onecFormatLabels"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.format_labels', 'Подписи перед полями'), ENT_QUOTES, 'UTF-8') ?></span></label>
              </div>
            </div>
            <fieldset class="onec-fieldset">
              <legend><?= htmlspecialchars($t('module_1c_connect.format_lines', 'Строки настраиваемого формата'), ENT_QUOTES, 'UTF-8') ?></legend>
              <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.format_lines_hint', 'Номер и название задачи обязательны. Ссылка появится в конце, если задан публичный адрес CRM. Порядок строк меняется стрелками.'), ENT_QUOTES, 'UTF-8') ?></p>
              <div class="onec-format-lines" id="onecFormatLines"></div>
            </fieldset>
            <fieldset class="onec-fieldset">
              <legend><?= htmlspecialchars($t('module_1c_connect.projects_notifications', 'Уведомления о проектах'), ENT_QUOTES, 'UTF-8') ?></legend>
              <div class="onec-toggles">
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecProjectsEnabled"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.projects_enabled', 'Отправлять уведомления о проектах'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecProjectsMembersAddedOnly"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.projects_members_added_only', 'Только при добавлении участников'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecProjectsSkipSelf"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.projects_skip_self', 'Не уведомлять о своих действиях'), ENT_QUOTES, 'UTF-8') ?></span></label>
              </div>
              <div class="onec-toggles" id="onecProjectEvents">
                <?php foreach ([['create','projects_ev_create','Создание'],['title','projects_ev_title','Название'],['description','projects_ev_description','Описание'],['priority','projects_ev_priority','Приоритет'],['client','projects_ev_client','Клиент'],['prefix','projects_ev_prefix','Префикс'],['dates','projects_ev_dates','Сроки'],['manager','projects_ev_manager','Менеджер'],['team','projects_ev_team','Команда'],['members','projects_ev_members','Участники'],['status','projects_ev_status','Статус'],['complete','projects_ev_complete','Завершение'],['archive','projects_ev_archive','Архив']] as $ev): ?>
                <label class="form-check"><input class="form-check-input" type="checkbox" data-onec-project-event="<?= $ev[0] ?>"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.' . $ev[1], $ev[2]), ENT_QUOTES, 'UTF-8') ?></span></label>
                <?php endforeach; ?>
              </div>
              <div class="onec-project-recipients" id="onecProjectRecipients"></div>
            </fieldset>
          </details>
          <div class="onec-actions">
            <button type="button" class="btn crm-btn-primary" id="onecSaveNotifications"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.save_notifications', 'Сохранить уведомления'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecResetNotifications"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.reset_defaults', 'Вернуть исходные значения'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecToggleChannel"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.start_notifications', 'Включить уведомления'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
        </div>
        <div class="onec-pane" id="onecNotifyPreviewPane" role="tabpanel">
          <div class="onec-preview">
            <div class="onec-preview-head"><span><?= htmlspecialchars($t('module_1c_connect.preview', 'Как выглядит уведомление'), ENT_QUOTES, 'UTF-8') ?></span><button type="button" class="btn btn-sm crm-btn-secondary" id="onecPreviewReload"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.refresh_example', 'Обновить пример'), ENT_QUOTES, 'UTF-8') ?></button></div>
            <pre class="onec-preview-box" id="onecPreviewBox" aria-live="polite">—</pre>
          </div>
        </div>
      </div>
      <p class="onec-note" id="onecNotifyNote" role="status" aria-live="polite"></p>
    </section>
  </div>

  <?php if ($menuAvailable): ?>
  <div class="onec-pane" id="onecTabMenu" role="tabpanel" aria-labelledby="onecTabBtnMenu" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecMenuSection" aria-labelledby="onecMenuHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecMenuHead"><?= htmlspecialchars($t('module_1c_connect.menu', 'Меню в чате'), ENT_QUOTES, 'UTF-8') ?></h2><span class="onec-step-state" data-step="menu">—</span></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.menu_hint', 'Команды, файлы и подписка линии. Изменения применяются после сохранения меню.'), ENT_QUOTES, 'UTF-8') ?></p>
      <ul class="nav nav-tabs onec-subtabs" id="onecMenuTabs" role="tablist" aria-label="<?= htmlspecialchars($t('module_1c_connect.menu', 'Меню в чате'), ENT_QUOTES, 'UTF-8') ?>">
        <li class="nav-item" role="presentation"><button class="nav-link active" type="button" role="tab" data-onec-subtab="onecMenuCommandsPane" aria-controls="onecMenuCommandsPane" aria-selected="true"><?= htmlspecialchars($t('module_1c_connect.subtab_commands', 'Команды'), ENT_QUOTES, 'UTF-8') ?></button></li>
        <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" data-onec-subtab="onecMenuFilesPane" aria-controls="onecMenuFilesPane" aria-selected="false"><?= htmlspecialchars($t('module_1c_connect.subtab_files', 'Файлы'), ENT_QUOTES, 'UTF-8') ?></button></li>
        <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" data-onec-subtab="onecMenuSubscriptionPane" aria-controls="onecMenuSubscriptionPane" aria-selected="false"><?= htmlspecialchars($t('module_1c_connect.subtab_subscription', 'Подписка'), ENT_QUOTES, 'UTF-8') ?></button></li>
      </ul>
      <div class="onec-subtabs-content">
        <div class="onec-pane active" id="onecMenuCommandsPane" role="tabpanel">
          <div class="onec-info-box" id="onecMenuHowItWorks">
            <strong><?= htmlspecialchars($t('module_1c_connect.menu_how_title', 'Как работает меню в чате'), ENT_QUOTES, 'UTF-8') ?></strong>
            <p><?= htmlspecialchars($t('module_1c_connect.menu_how_text', 'Сотрудник пишет в линию 1С-Коннект «Меню» или нажимает кнопку «1 · Задача» / «2 · Работа». Бот создаёт запись в CRM от имени сотрудника и присылает ссылку. Ниже можно отдельно настроить каждую команду: в каком проекте, с каким статусом, исполнителем и подтверждением создавать запись.'), ENT_QUOTES, 'UTF-8') ?></p>
            <ul>
              <li><?= htmlspecialchars($t('module_1c_connect.menu_how_new', '«1 · Задача» — новая задача. Обычно: без проекта, исполнитель — сам отправитель, статус «Новая», подтверждение не требуется.'), ENT_QUOTES, 'UTF-8') ?></li>
              <li><?= htmlspecialchars($t('module_1c_connect.menu_how_finish', '«2 · Работа» — отдельная уже выполненная задача для отчётов о работе. Обычно: статус «Завершена», время не запрашивается.'), ENT_QUOTES, 'UTF-8') ?></li>
            </ul>
            <p class="small text-muted mb-0"><?= htmlspecialchars($t('module_1c_connect.menu_how_defaults', 'Если не уверены — оставьте значения по умолчанию. Все подсказки ниже объясняют, на что влияет каждый параметр.'), ENT_QUOTES, 'UTF-8') ?></p>
          </div>
          <fieldset class="onec-fieldset">
            <legend><?= htmlspecialchars($t('module_1c_connect.commands_legend', 'Доступные команды'), ENT_QUOTES, 'UTF-8') ?></legend>
            <div class="onec-toggles">
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecMenuNew"<?= $canManage ? '' : ' disabled' ?>> <span>1 · <?= htmlspecialchars($t('module_1c_connect.cmd_new', 'Задача'), ENT_QUOTES, 'UTF-8') ?></span></label>
              <label class="form-check"><input class="form-check-input" type="checkbox" id="onecMenuFinish"<?= $canManage ? '' : ' disabled' ?>> <span>2 · <?= htmlspecialchars($t('module_1c_connect.cmd_finish', 'Работа'), ENT_QUOTES, 'UTF-8') ?></span></label>
            </div>
            <div class="onec-grid">
              <div class="onec-field">
                <label class="form-label" for="onecMenuWait"><?= htmlspecialchars($t('module_1c_connect.wait_minutes', 'Ожидание текста, мин'), ENT_QUOTES, 'UTF-8') ?></label>
                <input class="form-control" id="onecMenuWait" type="number" min="5" max="60" step="1"<?= $canManage ? '' : ' disabled' ?>>
              </div>
            </div>
          </fieldset>
          <div class="onec-grid">
            <div class="onec-command-card">
              <h3 class="h6">1 · <?= htmlspecialchars($t('module_1c_connect.cmd_new', 'Задача'), ENT_QUOTES, 'UTF-8') ?></h3>
              <div id="onecMenuNewFields"></div>
            </div>
            <div class="onec-command-card">
              <h3 class="h6">2 · <?= htmlspecialchars($t('module_1c_connect.cmd_finish', 'Работа'), ENT_QUOTES, 'UTF-8') ?></h3>
              <div id="onecMenuFinishFields"></div>
            </div>
          </div>
          <details class="onec-advanced" id="onecMenuAdvanced">
            <summary><?= htmlspecialchars($t('module_1c_connect.advanced', 'Дополнительные параметры'), ENT_QUOTES, 'UTF-8') ?></summary>
            <div id="onecMenuNewAdvanced"></div>
            <div id="onecMenuFinishAdvanced"></div>
          </details>
          <div class="onec-preview">
            <div class="onec-preview-head"><span><?= htmlspecialchars($t('module_1c_connect.menu_preview', 'Пример диалога'), ENT_QUOTES, 'UTF-8') ?></span><button type="button" class="btn btn-sm crm-btn-secondary" id="onecMenuPreviewReload"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.refresh_example', 'Обновить пример'), ENT_QUOTES, 'UTF-8') ?></button></div>
            <pre class="onec-preview-box" id="onecMenuPreviewBox" aria-live="polite">—</pre>
          </div>
        </div>
        <div class="onec-pane" id="onecMenuFilesPane" role="tabpanel">
          <fieldset class="onec-fieldset">
            <legend><?= htmlspecialchars($t('module_1c_connect.files_legend', 'Входящие файлы'), ENT_QUOTES, 'UTF-8') ?></legend>
            <div class="onec-grid">
              <div class="onec-field onec-field-wide">
                <label class="form-check"><input class="form-check-input" type="checkbox" id="onecFilesEnabled"<?= $canManage ? '' : ' disabled' ?>> <span><?= htmlspecialchars($t('module_1c_connect.files_enable', 'Принимать файлы из чата'), ENT_QUOTES, 'UTF-8') ?></span></label>
                <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.files_profile_hint', 'Файлы принимаются только при подтверждённом файловом профиле.'), ENT_QUOTES, 'UTF-8') ?></div>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFilesMode"><?= htmlspecialchars($t('module_1c_connect.files_mode', 'Режим форматов'), ENT_QUOTES, 'UTF-8') ?></label>
                <select class="form-select" id="onecFilesMode"<?= $canManage ? '' : ' disabled' ?>>
                  <option value="compatible"><?= htmlspecialchars($t('module_1c_connect.files_mode_compatible', 'Все совместимые'), ENT_QUOTES, 'UTF-8') ?></option>
                  <option value="selected"><?= htmlspecialchars($t('module_1c_connect.files_mode_selected', 'Выбранные типы'), ENT_QUOTES, 'UTF-8') ?></option>
                </select>
                <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.files_mode_hint', '«Все совместимые» — принимать любые безопасно распознанные файлы; «Выбранные типы» — только отмеченные ниже.'), ENT_QUOTES, 'UTF-8') ?></div>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFilesCount"><?= htmlspecialchars($t('module_1c_connect.files_count', 'Файлов за попытку'), ENT_QUOTES, 'UTF-8') ?></label>
                <input class="form-control" id="onecFilesCount" type="number" min="1" max="50" value="10"<?= $canManage ? '' : ' disabled' ?>>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFilesMaxMb"><?= htmlspecialchars($t('module_1c_connect.files_max_auto', 'Максимум на файл, МиБ (пусто — автоматически)'), ENT_QUOTES, 'UTF-8') ?></label>
                <input class="form-control" id="onecFilesMaxMb" type="number" min="1" max="100"<?= $canManage ? '' : ' disabled' ?>>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFilesTotalMb"><?= htmlspecialchars($t('module_1c_connect.files_total', 'Общий бюджет на попытку, МиБ'), ENT_QUOTES, 'UTF-8') ?></label>
                <input class="form-control" id="onecFilesTotalMb" type="number" min="1" max="1000"<?= $canManage ? '' : ' disabled' ?>>
              </div>
              <div class="onec-field">
                <label class="form-label" for="onecFilesWindow"><?= htmlspecialchars($t('module_1c_connect.files_window', 'Окно после создания, сек'), ENT_QUOTES, 'UTF-8') ?></label>
                <input class="form-control" id="onecFilesWindow" type="number" min="0" max="900" value="120"<?= $canManage ? '' : ' disabled' ?>>
              </div>
            </div>
            <div class="onec-field" id="onecFilesTypesWrap" hidden>
              <div class="form-label"><?= htmlspecialchars($t('module_1c_connect.files_types', 'Разрешённые типы файлов'), ENT_QUOTES, 'UTF-8') ?></div>
              <div class="onec-toggles" id="onecFilesTypes"></div>
            </div>
            <div class="onec-files-effective" id="onecFilesEffective"></div>
          </fieldset>
        </div>
        <div class="onec-pane" id="onecMenuSubscriptionPane" role="tabpanel">
          <div class="onec-subscription-summary" id="onecSubscriptionSummary"></div>
          <div class="onec-field">
            <label class="form-label" for="onecSubscriptionBinding"><?= htmlspecialchars($t('module_1c_connect.subscription_binding_label', 'Сотрудник для проверки меню'), ENT_QUOTES, 'UTF-8') ?></label>
            <select class="form-select" id="onecSubscriptionBinding" disabled></select>
            <div class="form-text" id="onecSubscriptionBindingHint"><?= htmlspecialchars($t('module_1c_connect.subscription_binding_hint', 'Сотрудник, который отправит «1» в линию для подтверждения подписки. По умолчанию выбран недавно активированный — можно выбрать другого.'), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
          <div class="onec-field">
      <div id="onecMenuAddress"></div>
            <label class="form-label" for="onecCallbackUrl"><?= htmlspecialchars($t('module_1c_connect.callback', 'Публичный адрес для 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></label>
            <div class="onec-copy"><input class="form-control onec-mono" id="onecCallbackUrl" readonly><button type="button" class="btn crm-btn-secondary" id="onecCopyCallback"><?= htmlspecialchars($t('module_1c_connect.copy', 'Копировать'), ENT_QUOTES, 'UTF-8') ?></button></div>
            <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.subscription_hint', 'Подписка регистрируется только для вашей проверенной линии. Отключение сначала запрещает локальные действия, затем снимает hook.'), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
          <div class="onec-actions">
            <button type="button" class="btn crm-btn-secondary" id="onecEnableSubscription"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.enable_menu', 'Подключить меню'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecConfirmSubscription"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.confirm_test', 'Подтвердить тест'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecCheckSubscription"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.check_subscription', 'Проверить подписку'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecCheckInbound"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.check_inbound', 'Проверить входящие'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-secondary" id="onecRotateSubscription"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.rotate_secret', 'Обновить секрет подписки'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="btn crm-btn-danger" id="onecDisableSubscription"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.disable_menu', 'Отключить меню'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
          <p class="small text-muted" id="onecInboundInfo"></p>
        </div>
      </div>
      <div class="onec-actions onec-actions-sticky">
        <button type="button" class="btn crm-btn-primary" id="onecSaveMenu"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.save_menu', 'Сохранить меню'), ENT_QUOTES, 'UTF-8') ?></button>
        <button type="button" class="btn crm-btn-secondary" id="onecResetMenu"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.reset_defaults', 'Вернуть исходные значения'), ENT_QUOTES, 'UTF-8') ?></button>
        <span class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.save_menu_hint', 'Сохраняются команды, файлы и ожидание текста.'), ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <p class="onec-note" id="onecMenuNote" role="status" aria-live="polite"></p>
    </section>
  </div>
  <?php endif; ?>

  <div class="onec-pane" id="onecTabPersonal" role="tabpanel" aria-labelledby="onecTabBtnPersonal" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecMatrixSection" aria-labelledby="onecMatrixHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecMatrixHead"><?= htmlspecialchars($t('module_1c_connect.personal', 'Личные настройки'), ENT_QUOTES, 'UTF-8') ?></h2></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.personal_hint', 'Какие уведомления получать лично вам. Настройки действуют только для вашей привязки.'), ENT_QUOTES, 'UTF-8') ?></p>
      <p class="small text-muted" id="onecMatrixReason"></p>
      <div class="onec-toggles" id="onecMatrixRows">
        <label class="form-check"><input class="form-check-input" type="checkbox" data-category="tasks"> <span><?= htmlspecialchars($t('module_1c_connect.category_tasks', 'Задачи'), ENT_QUOTES, 'UTF-8') ?></span></label>
        <label class="form-check"><input class="form-check-input" type="checkbox" data-category="comments"> <span><?= htmlspecialchars($t('module_1c_connect.category_comments', 'Комментарии'), ENT_QUOTES, 'UTF-8') ?></span></label>
        <label class="form-check"><input class="form-check-input" type="checkbox" data-category="projects"> <span><?= htmlspecialchars($t('module_1c_connect.category_projects', 'Проекты'), ENT_QUOTES, 'UTF-8') ?></span></label>
      </div>
      <div class="onec-actions"><button type="button" class="btn crm-btn-secondary" id="onecSaveMatrix"><?= htmlspecialchars($t('module_1c_connect.save_personal', 'Сохранить личные настройки'), ENT_QUOTES, 'UTF-8') ?></button></div>
      <p class="onec-note" id="onecMatrixNote" role="status" aria-live="polite"></p>
    </section>
    <section class="crm-card crm-section-card onec-section" id="onecPersonalProjectSection" aria-labelledby="onecPersonalProjectHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecPersonalProjectHead"><?= htmlspecialchars($t('module_1c_connect.personal_project', 'Личный проект для команд'), ENT_QUOTES, 'UTF-8') ?></h2></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.personal_project_hint', 'Используется, если команда «Задача» или «Работа» настроена на личный проект сотрудника. Выбор не расширяет доступные администратором проекты.'), ENT_QUOTES, 'UTF-8') ?></p>
      <div class="onec-grid">
        <div class="onec-field">
          <label class="form-label" for="onecPersonalProjectMode"><?= htmlspecialchars($t('module_1c_connect.personal_project_mode', 'Команда'), ENT_QUOTES, 'UTF-8') ?></label>
          <select class="form-select" id="onecPersonalProjectMode">
            <option value="new">1 · <?= htmlspecialchars($t('module_1c_connect.cmd_new', 'Задача'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="finish">2 · <?= htmlspecialchars($t('module_1c_connect.cmd_finish', 'Работа'), ENT_QUOTES, 'UTF-8') ?></option>
          </select>
        </div>
        <div class="onec-field">
          <label class="form-label" for="onecPersonalProjectChoice"><?= htmlspecialchars($t('module_1c_connect.personal_project_choice', 'Выбор проекта'), ENT_QUOTES, 'UTF-8') ?></label>
          <select class="form-select" id="onecPersonalProjectChoice">
            <option value="inherit"><?= htmlspecialchars($t('module_1c_connect.choice_inherit', 'Спрашивать в чате при выборе команды'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="none"><?= htmlspecialchars($t('module_1c_connect.choice_none', 'Без проекта'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="project"><?= htmlspecialchars($t('module_1c_connect.choice_project', 'Конкретный проект'), ENT_QUOTES, 'UTF-8') ?></option>
          </select>
        </div>
        <div class="onec-field onec-field-wide" id="onecPersonalProjectSelectWrap" hidden>
          <label class="form-label" for="onecPersonalProjectSelect"><?= htmlspecialchars($t('module_1c_connect.personal_project_select', 'Доступный проект'), ENT_QUOTES, 'UTF-8') ?></label>
          <select class="form-select" id="onecPersonalProjectSelect"></select>
        </div>
      </div>
      <div class="onec-actions"><button type="button" class="btn crm-btn-secondary" id="onecSavePersonalProject"><?= htmlspecialchars($t('module_1c_connect.save_personal_project', 'Сохранить выбор проекта'), ENT_QUOTES, 'UTF-8') ?></button></div>
      <p class="onec-note" id="onecPersonalProjectNote" role="status" aria-live="polite"></p>
    </section>
    <section class="crm-card crm-section-card onec-section" id="onecPersonalSummarySection">
      <div class="crm-section-head"><h2 class="h6 mb-0"><?= htmlspecialchars($t('module_1c_connect.personal_summary', 'Итог для сотрудника'), ENT_QUOTES, 'UTF-8') ?></h2></div>
      <div id="onecPersonalSummary" class="small"></div>
    </section>
  </div>

  <div class="onec-pane" id="onecTabDiagnostics" role="tabpanel" aria-labelledby="onecTabBtnDiagnostics" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecDiagSection" aria-labelledby="onecDiagHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecDiagHead"><?= htmlspecialchars($t('module_1c_connect.diagnostics', 'Диагностика'), ENT_QUOTES, 'UTF-8') ?></h2><button type="button" class="btn btn-sm crm-btn-secondary" id="onecDiagReload"><?= htmlspecialchars($t('module_1c_connect.refresh', 'Обновить'), ENT_QUOTES, 'UTF-8') ?></button></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.diagnostics_hint', 'Состояние линии, очереди и последних операций. Тела сообщений и секреты здесь не показываются.'), ENT_QUOTES, 'UTF-8') ?></p>
      <dl class="onec-diag" id="onecDiagList"></dl>
      <div class="onec-actions">
        <button type="button" class="btn crm-btn-secondary" id="onecRunJobs"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.run_jobs', 'Обработать очередь'), ENT_QUOTES, 'UTF-8') ?></button>
      </div>
      <div id="onecCronAdvice"></div>
      <p class="onec-note" id="onecDiagNote" role="status" aria-live="polite"></p>
    </section>
  </div>

  <div class="onec-pane" id="onecTabLogs" role="tabpanel" aria-labelledby="onecTabBtnLogs" tabindex="0">
    <section class="crm-card crm-section-card onec-section" id="onecLogSection" aria-labelledby="onecLogHead">
      <div class="crm-section-head"><h2 class="h6 mb-0" id="onecLogHead"><?= htmlspecialchars($t('module_1c_connect.log', 'Журнал'), ENT_QUOTES, 'UTF-8') ?></h2><button type="button" class="btn btn-sm crm-btn-secondary" id="onecLogReload"><?= htmlspecialchars($t('module_1c_connect.refresh', 'Обновить'), ENT_QUOTES, 'UTF-8') ?></button></div>
      <p class="onec-section-hint"><?= htmlspecialchars($t('module_1c_connect.log_hint', 'События модуля: подключение, привязки, уведомления, очередь. Секреты и тексты сообщений не записываются; файл журнала ротируется автоматически.'), ENT_QUOTES, 'UTF-8') ?></p>
      <div class="onec-log-meta" id="onecLogMeta"></div>
      <div class="onec-filters onec-log-filters">
        <select class="form-select" id="onecLogLevel" aria-label="<?= htmlspecialchars($t('module_1c_connect.log_filter_level', 'Уровень записей'), ENT_QUOTES, 'UTF-8') ?>">
          <option value="all"><?= htmlspecialchars($t('module_1c_connect.log_all_levels', 'Все уровни'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="critical"><?= htmlspecialchars($t('module_1c_connect.log_level_critical', 'Критические'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="error"><?= htmlspecialchars($t('module_1c_connect.log_level_error', 'Ошибки'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="warning"><?= htmlspecialchars($t('module_1c_connect.log_level_warning', 'Предупреждения'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="info"><?= htmlspecialchars($t('module_1c_connect.log_level_info', 'Информация'), ENT_QUOTES, 'UTF-8') ?></option>
          <option value="debug"><?= htmlspecialchars($t('module_1c_connect.log_level_debug', 'Отладка'), ENT_QUOTES, 'UTF-8') ?></option>
        </select>
        <input class="form-control" id="onecLogSearch" type="search" placeholder="<?= htmlspecialchars($t('module_1c_connect.log_search', 'Поиск по событиям и деталям'), ENT_QUOTES, 'UTF-8') ?>">
        <select class="form-select onec-log-limit" id="onecLogLimit" aria-label="<?= htmlspecialchars($t('module_1c_connect.log_limit_aria', 'Количество записей'), ENT_QUOTES, 'UTF-8') ?>">
          <option value="100">100</option>
          <option value="200" selected>200</option>
          <option value="500">500</option>
        </select>
        <button type="button" class="btn crm-btn-danger" id="onecLogClear"<?= $canManage ? '' : ' disabled' ?>><?= htmlspecialchars($t('module_1c_connect.log_clear', 'Очистить журнал'), ENT_QUOTES, 'UTF-8') ?></button>
      </div>
      <div class="onec-table-wrap"><table class="onec-table onec-log-table"><thead><tr>
        <th><?= htmlspecialchars($t('module_1c_connect.log_col_time', 'Время (UTC)'), ENT_QUOTES, 'UTF-8') ?></th>
        <th><?= htmlspecialchars($t('module_1c_connect.log_col_level', 'Уровень'), ENT_QUOTES, 'UTF-8') ?></th>
        <th><?= htmlspecialchars($t('module_1c_connect.log_col_event', 'Событие'), ENT_QUOTES, 'UTF-8') ?></th>
        <th><?= htmlspecialchars($t('module_1c_connect.log_col_details', 'Детали'), ENT_QUOTES, 'UTF-8') ?></th>
      </tr></thead><tbody id="onecLogsBody"><tr><td colspan="4" class="text-muted"><?= htmlspecialchars($t('module_1c_connect.log_loading', 'Загружаю журнал…'), ENT_QUOTES, 'UTF-8') ?></td></tr></tbody></table></div>
      <p class="onec-note" id="onecLogNote" role="status" aria-live="polite"></p>
    </section>
  </div>
</div>
</main></div></div>
<div class="onec-modal" id="onecBindModal" hidden>
  <div class="onec-modal-backdrop" data-onec-bind-close></div>
  <div class="onec-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="onecBindTitle">
    <div class="onec-modal-head">
      <h2 class="h5 mb-0" id="onecBindTitle"><?= htmlspecialchars($t('module_1c_connect.bind_modal_title', 'Привязка сотрудника к 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></h2>
      <button type="button" class="btn-close" id="onecBindClose" aria-label="<?= htmlspecialchars($t('module_1c_connect.close', 'Закрыть'), ENT_QUOTES, 'UTF-8') ?>"></button>
    </div>
    <div class="onec-modal-body">
      <div class="onec-bind-person" id="onecBindEmployee"></div>
      <div id="onecBindLookup">
        <div class="onec-bind-method">
          <div class="onec-bind-method-head"><span class="onec-bind-method-num">1</span><h3 class="h6 mb-0"><?= htmlspecialchars($t('module_1c_connect.bind_list_title', 'Выбрать пользователя 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></h3></div>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.bind_list_hint', 'Список пользователей линии 1С-Коннект загружается автоматически. Выберите нужного — UUID подставится сам. Если его нет в списке, найдите по email или укажите UUID вручную.'), ENT_QUOTES, 'UTF-8') ?></p>
          <label class="form-label" for="onecBindUserSelect"><?= htmlspecialchars($t('module_1c_connect.bind_list_label', 'Пользователь 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></label>
          <div class="onec-bind-list-row">
            <select class="form-select" id="onecBindUserSelect" aria-label="<?= htmlspecialchars($t('module_1c_connect.bind_list_label', 'Пользователь 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?>">
              <option value=""><?= htmlspecialchars($t('module_1c_connect.bind_list_loading', 'Загружаю пользователей 1С-Коннект…'), ENT_QUOTES, 'UTF-8') ?></option>
            </select>
            <button type="button" class="btn crm-btn-secondary" id="onecBindUsersReload"><?= htmlspecialchars($t('module_1c_connect.bind_list_refresh', 'Обновить список'), ENT_QUOTES, 'UTF-8') ?></button>
          </div>
          <div class="onec-bind-candidate" id="onecBindListCandidate" hidden></div>
        </div>
        <div class="onec-bind-sep"><span><?= htmlspecialchars($t('module_1c_connect.bind_or', 'или'), ENT_QUOTES, 'UTF-8') ?></span></div>
        <div class="onec-bind-method">
          <div class="onec-bind-method-head"><span class="onec-bind-method-num">2</span><h3 class="h6 mb-0"><?= htmlspecialchars($t('module_1c_connect.bind_find_title', 'Найти по email'), ENT_QUOTES, 'UTF-8') ?></h3></div>
          <p class="small text-muted"><?= htmlspecialchars($t('module_1c_connect.bind_find_hint', 'Используем email из профиля CRM. Если адрес не указан или не подтверждён в 1С-Коннект, укажите UUID вручную.'), ENT_QUOTES, 'UTF-8') ?></p>
          <button type="button" class="btn crm-btn-secondary" id="onecBindSuggest"><?= htmlspecialchars($t('module_1c_connect.bind_find_button', 'Найти сотрудника по email'), ENT_QUOTES, 'UTF-8') ?></button>
          <div class="onec-bind-candidate" id="onecBindCandidate" hidden></div>
        </div>
        <div class="onec-bind-sep"><span><?= htmlspecialchars($t('module_1c_connect.bind_or', 'или'), ENT_QUOTES, 'UTF-8') ?></span></div>
        <div class="onec-bind-method">
          <div class="onec-bind-method-head"><span class="onec-bind-method-num">3</span><h3 class="h6 mb-0"><?= htmlspecialchars($t('module_1c_connect.bind_manual_title', 'Указать UUID вручную'), ENT_QUOTES, 'UTF-8') ?></h3></div>
          <label class="form-label" for="onecBindUuid"><?= htmlspecialchars($t('module_1c_connect.bind_uuid_label', 'UUID пользователя 1С-Коннект'), ENT_QUOTES, 'UTF-8') ?></label>
          <input class="form-control onec-mono" id="onecBindUuid" maxlength="64" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" autocomplete="off" spellcheck="false">
          <div class="form-text"><?= htmlspecialchars($t('module_1c_connect.bind_uuid_hint', 'Это UUID сотрудника в 1С-Коннект, а не специалиста-бота линии. Его можно скопировать из карточки пользователя в 1С-Коннект или уточнить у администратора 1С-Коннект.'), ENT_QUOTES, 'UTF-8') ?></div>
          <div class="onec-actions"><button type="button" class="btn crm-btn-primary" id="onecBindManualSubmit"><?= htmlspecialchars($t('module_1c_connect.bind_check_button', 'Проверить и привязать'), ENT_QUOTES, 'UTF-8') ?></button></div>
        </div>
      </div>
      <div id="onecBindResult" hidden>
        <div class="onec-bind-summary" id="onecBindSummary"></div>
        <div class="onec-actions">
          <button type="button" class="btn crm-btn-primary" id="onecBindActivate" hidden><?= htmlspecialchars($t('module_1c_connect.bind_activate_button', 'Активировать привязку'), ENT_QUOTES, 'UTF-8') ?></button>
          <button type="button" class="btn crm-btn-secondary" id="onecBindRetry" hidden><?= htmlspecialchars($t('module_1c_connect.bind_retry_button', 'Изменить UUID'), ENT_QUOTES, 'UTF-8') ?></button>
          <button type="button" class="btn crm-btn-secondary" id="onecBindDone" hidden><?= htmlspecialchars($t('module_1c_connect.bind_done_button', 'Готово'), ENT_QUOTES, 'UTF-8') ?></button>
        </div>
      </div>
      <p class="onec-note" id="onecBindNote" role="status" aria-live="polite"></p>
    </div>
    <div class="onec-modal-foot"><button type="button" class="btn crm-btn-secondary" id="onecBindCancel"><?= htmlspecialchars($t('module_1c_connect.close', 'Закрыть'), ENT_QUOTES, 'UTF-8') ?></button></div>
  </div>
</div>
<script nonce="<?= $csp_nonce ?>">window.__onecModule = {canManage: <?= $canManage ? 'true' : 'false' ?>, menuAvailable: <?= $menuAvailable ? 'true' : 'false' ?>, version: <?= json_encode($moduleVersion) ?>};</script>
