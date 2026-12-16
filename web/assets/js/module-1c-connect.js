(function () {
  'use strict';
  var meta = window.__onecModule || { canManage: false, menuAvailable: false, version: '1.2.9' };
  var BASE = '_module/crm.one-c-connect/';
  var state = {
    config: null,
    bindings: null,
    employeePage: 1,
    employeeQ: '',
    employeeState: 'all',
    health: null,
    prefs: null,
    logs: null,
    logLevel: 'all',
    logQuery: '',
    logLimit: 200,
    menuOptions: { project: [], status: [], assignee: [], file_type: [] },
    menuDetails: null,
    formatLines: [],
    personalProjectMode: 'new',
    personalProjects: null,
    employeeSelected: {},
    bindingSuggestions: {},
    bindDialog: null,
    bindLastFocus: null,
    suggestQueue: [],
    suggestStop: false,
    customDraft: null,
    wizardStep: 1,
    wizardTestConfirmed: false,
    dirty: false,
    busy: false,
    requestEpoch: 0,
    stale: false,
    sectionDirty: { config: false, notifications: false, menu: false, personal: false, project: false }
  };
  var CAPABILITY_FIELDS = [
    ['api', 'cap_api', 'API'],
    ['line', 'cap_line', 'Линия'],
    ['subscribers', 'cap_subscribers', 'Подписчики'],
    ['employee', 'cap_employee', 'Сотрудники'],
    ['competences', 'cap_competences', 'Компетенции'],
    ['subscriptions', 'cap_subscriptions', 'Подписки'],
    ['treatment', 'cap_treatment', 'Обращения'],
    ['send_notify', 'cap_send_notify', 'Уведомления'],
    ['send_reply', 'cap_send_reply', 'Ответы в чат'],
    ['hook', 'cap_hook', 'Webhook и меню'],
    ['keyboard', 'cap_keyboard', 'Кнопки клавиатуры'],
    ['file_download', 'cap_file_download', 'Файлы'],
    ['email_lookup', 'cap_email_lookup', 'Поиск по email']
  ];


  function t(key, fallback, vars) {
    var value = fallback;
    try {
      if (window.CRM && window.CRM.i18n && typeof window.CRM.i18n.t === 'function') {
        value = window.CRM.i18n.t('module_1c_connect.' + key, fallback);
      }
    } catch (error) { /* keep the fallback */ }
    if (vars) {
      Object.keys(vars).forEach(function (name) {
        value = String(value).split('{' + name + '}').join(String(vars[name]));
      });
    }
    return value;
  }
  function byId(id) { return document.getElementById(id); }
  function text(value) { return value === null || value === undefined ? '' : String(value); }
  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (key) {
        if (key === 'text') { node.textContent = text(attrs[key]); return; }
        if (key === 'className') { node.className = attrs[key]; return; }
        if (key === 'dataset') { Object.keys(attrs.dataset).forEach(function (d) { node.dataset[d] = attrs.dataset[d]; }); return; }
        if (key.indexOf('on') === 0 && typeof attrs[key] === 'function') { node.addEventListener(key.slice(2), attrs[key]); return; }
        if (attrs[key] === true) { node.setAttribute(key, ''); }
        else if (attrs[key] !== false && attrs[key] !== null && attrs[key] !== undefined) { node.setAttribute(key, attrs[key]); }
      });
    }
    (children || []).forEach(function (child) {
      if (child === null || child === undefined) return;
      node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
    });
    return node;
  }
  function clear(node) { while (node && node.firstChild) node.removeChild(node.firstChild); }
  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var bytes = new Uint8Array(16);
    if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(bytes);
    else for (var i = 0; i < 16; i++) bytes[i] = Math.floor(Math.random() * 256);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    var hex = Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
  }
  function setNote(id, message, kind) {
    var node = byId(id);
    if (!node) return;
    node.textContent = message || '';
    node.className = 'onec-note' + (kind ? ' onec-note-' + kind : '');
  }
  function currentOrganization() {
    try {
      return window.CRM && window.CRM.api && typeof window.CRM.api.getOrganizationContext === 'function'
        ? String(window.CRM.api.getOrganizationContext() || '')
        : '';
    } catch (error) { return ''; }
  }
  function api(route, options) {
    var opts = options || {};
    var epoch = state.requestEpoch;
    var organization = currentOrganization();
    var pending = window.CRM.api.request(BASE + route, {
      method: opts.method || 'GET',
      body: opts.body,
      query: opts.query,
      noCache: opts.noCache !== false
    });
    return pending.then(function (response) {
      if (epoch !== state.requestEpoch || state.stale || (organization && currentOrganization() !== organization)) {
        return new Promise(function () {});
      }
      return response;
    }, function (error) {
      if (epoch !== state.requestEpoch || state.stale || (organization && currentOrganization() !== organization)) {
        return new Promise(function () {});
      }
      throw error;
    });
  }
  if (typeof window !== 'undefined' && window.addEventListener) {
    window.addEventListener('crm:organization-changed', function () {
      state.requestEpoch += 1;
      state.stale = true;
      state.dirty = false;
      window.onbeforeunload = null;
      try {
        document.querySelectorAll('#onecPage input, #onecPage textarea, #onecBindModal input').forEach(function (input) {
          input.value = '';
        });
        state.config = null; state.bindings = null; state.prefs = null; state.logs = null;
        state.menuOptions = { project: [], status: [], assignee: [], file_type: [] };
        state.employeeSelected = {}; state.bindingSuggestions = {};
      } catch (error) { /* ignore */ }
      window.location.reload();
    });
  }
  function errorMessage(error) {
    if (!error) return t('err_unknown', 'Неизвестная ошибка');
    var data = error.envelope || error.data || {};
    if (data.envelope) data = data.envelope;
    var raw = String(data.message || error.message || '');
    var code = String(data.code || error.code || '').toUpperCase();
    var reason = String((data.meta && data.meta.reason) || (error.meta && error.meta.reason) || '').toLowerCase();
    if (reason === 'public_url_invalid') return t('url_invalid', 'Адрес не совпадает с публичным HTTPS-адресом установки. Откройте CRM по основному домену или укажите CRM_PUBLIC_URL в api/.env.');
    if (reason === 'public_url_menu') return t('url_menu', 'Перед сменой адреса отключите меню в чате. После смены подключите его заново.');
    if (reason === 'delivery_failed' || code === 'DELIVERY_FAILED') {
      var http = Number((data.meta || {}).http_status || (error.meta || {}).http_status);
      var hint = t('delivery_check', 'Проверьте линию, специалиста-отправителя и привязку получателя. Подробности на вкладке «Журнал».');
      if (http === 401 || http === 403) hint = t('delivery_access', 'Проверьте логин, пароль и право отправлять сообщения от имени специалиста на этой линии.');
      if (http >= 500) hint = t('delivery_server', '1С-Коннект вернул ошибку сервера. Проверьте журнал и повторите тест позже.');
      return t('delivery_refused', 'Не удалось отправить тест через 1С-Коннект.') + (http >= 100 && http <= 599 ? ' HTTP ' + http + '. ' : ' ') + hint;
    }
    if (reason === 'bot_identity_forbidden') return t('sender_bound', 'Специалист-отправитель не может быть получателем. Выберите другого специалиста или проверьте привязки на вкладке «Сотрудники».');
    var rawCode = /^[A-Z0-9_]+$/.test(raw);
    if (rawCode) {
      if (!code) code = raw;
      if (!reason) reason = raw.toLowerCase();
    }
    var status = Number(error.status || data.status || 0);
    if (/failed to fetch|networkerror|load failed|network request failed/i.test(raw)) {
      return t('err_network', 'Не удалось связаться с CRM. Проверьте соединение и повторите действие.');
    }
    var firstDetail = '';
    var errorBag = data.errors || (error.envelope && error.envelope.errors) || error.errors || {};
    if (errorBag && typeof errorBag === 'object') {
      var keys = Object.keys(errorBag);
      for (var i = 0; i < keys.length && !firstDetail; i++) {
        var bag = errorBag[keys[i]];
        if (Array.isArray(bag) && bag.length) firstDetail = String(bag[0] || '');
        else if (typeof bag === 'string') firstDetail = bag;
      }
    }
    var map = {
      timeout: 'err_timeout',
      network_error: 'err_network',
      network_timeout: 'err_timeout',
      request_aborted: 'err_timeout',
      binding_required: 'err_no_active_bindings',
      project_not_found: 'err_project_not_found',
      connection_not_verified: 'err_connection_not_verified',
      callback_url_missing: 'err_callback_url_missing',
      suggestion_invalid: 'err_suggestion_invalid',
      line_identity_forbidden: 'err_validation',
      personal_project_mode_disabled: 'personal_project_mode_disabled',
      hook_failed: 'err_server_unavailable',
      menu_not_configured: 'err_not_configured',
      not_verifying: 'err_subscription_not_active',
      verification_expired: 'err_verification_expired',
      verification_reply_failed: 'err_server_unavailable',
      invalid_active: 'err_validation',
      invalid_menu_commands: 'err_validation',
      invalid_menu_project: 'err_validation',
      invalid_menu_project_fixed: 'err_validation',
      invalid_menu_assignee: 'err_validation',
      invalid_menu_assignee_fixed: 'err_validation',
      invalid_menu_status: 'err_validation',
      invalid_menu_command_field: 'err_validation',
      invalid_menu_time_mode: 'err_validation',
      invalid_menu_fixed_title: 'err_validation',
      invalid_menu_files: 'err_validation',
      invalid_menu_file_types: 'err_validation',
      invalid_menu_fields: 'err_validation',
      uncertain: 'err_server_unavailable',
      rate_limited: 'err_rate_limited',
      validation_error: 'err_validation',
      unauthorized: 'err_unauthorized',
      forbidden: 'err_forbidden',
      rate_limited: 'err_rate_limited',
      custom_profile_invalid: 'err_custom_profile',
      unknown_profile: 'err_unknown_profile',
      credentials_required: 'err_credentials_required',
      credentials_missing: 'err_credentials_missing',
      not_configured: 'err_not_configured',
      not_checked: 'err_not_checked',
      test_required: 'err_test_required',
      no_active_bindings: 'err_no_active_bindings',
      binding_not_active: 'err_no_active_bindings',
      test_not_found: 'err_test_not_found',
      connection_changed: 'err_connection_changed',
      capability_unavailable: 'err_capability_unavailable',
      hook_unsupported: 'err_hook_unsupported',
      invalid_uuid: 'err_invalid_uuid',
      author_equals_line: 'err_author_equals_line',
      invalid_login: 'err_invalid_login',
      invalid_password: 'err_validation',
      invalid_flags: 'err_validation',
      invalid_notifications: 'err_validation',
      invalid_config: 'err_validation',
      invalid_active: 'err_validation',
      nothing_to_update: 'err_validation',
      invalid_descriptor: 'err_validation',
      invalid_connect_user_id: 'err_validation',
      bot_identity_forbidden: 'err_validation',
      verification_required: 'err_verification_required',
      identity_not_verified: 'err_identity_not_verified',
      user_already_bound: 'err_already_bound',
      connect_id_already_bound: 'err_connect_id_already_bound',
      employee_not_found: 'err_employee_not_found',
      lookup_failed: 'err_lookup_failed',
      test_reply_missing: 'err_test_reply_missing',
      verification_expired: 'err_verification_expired',
      not_active: 'err_subscription_not_active',
      request_id_required: 'err_request_retry',
      request_conflict: 'err_request_retry',
      request_in_progress: 'err_request_retry',
      request_reserve_failed: 'err_request_retry',
      deactivate_before_replace: 'err_deactivate_before_replace',
      revision_conflict: 'err_conflict',
      binding_conflict: 'err_conflict',
      not_found: 'err_not_found',
      internal_error: 'err_internal',
      unhandled_error: 'err_internal'
    };
    var key = map[reason] || map[code.toLowerCase()];
    if ((code === 'VALIDATION_ERROR' || reason === 'validation_error') && firstDetail && !/^[A-Z0-9_]+$/.test(firstDetail)) {
      if (/[А-Яа-яЁё]/.test(firstDetail)) return firstDetail;
      return t('err_validation', 'Проверьте заполнение полей: одно из значений указано неверно.');
    }
    if (!key && /^(?:soap_)?http_(\d{3})$/.test(reason)) {
      status = Number(RegExp.$1);
    }
    if (!key && status) {
      if (status === 401) key = 'err_unauthorized';
      else if (status === 403) key = 'err_forbidden';
      else if (status === 404) key = 'err_not_found';
      else if (status === 409) key = 'err_conflict';
      else if (status === 422) key = 'err_validation';
      else if (status === 429) key = 'err_rate_limited';
      else if (status === 502 || status === 503) key = 'err_server_unavailable';
      else if (status === 504) key = 'err_timeout';
      else if (status >= 500) key = 'err_internal';
    }
    var fallbackTexts = {
      err_timeout: 'Сервер 1С-Коннект не ответил вовремя. Повторите попытку.',
      err_unauthorized: '1С-Коннект отклонил логин или пароль API. Проверьте учётные данные.',
      err_forbidden: 'Недостаточно прав для этого действия. Обратитесь к администратору.',
      err_not_found: 'Запись не найдена. Обновите данные и повторите действие.',
      err_conflict: 'Данные уже изменились. Обновите страницу и повторите действие.',
      err_validation: 'Проверьте заполнение полей: одно из значений указано неверно.',
      err_rate_limited: '1С-Коннект ограничил частоту запросов. Повторите позже.',
      err_server_unavailable: 'Сервис временно недоступен. Повторите попытку позже.',
      err_internal: 'Внутренняя ошибка модуля. Повторите действие; если ошибка повторяется, откройте вкладку «Журнал».',
      err_custom_profile: 'Проверьте адрес сервера: нужен публичный HTTPS-адрес без логина и параметров, а также корректные лимиты.',
      err_unknown_profile: 'Профиль сервера не найден. Выберите профиль из списка или настройте свой.',
      err_credentials_required: 'Введите логин и пароль API.',
      err_credentials_missing: 'Пароль API не сохранён. Введите логин и пароль API.',
      err_configured: 'Подключение ещё не настроено.',
      err_not_configured: 'Подключение ещё не настроено.',
      err_not_checked: 'Сначала проверьте подключение.',
      err_test_required: 'Сначала отправьте и подтвердите тестовое сообщение.',
      err_no_active_bindings: 'Нет активной привязки сотрудника. Сначала привяжите и активируйте сотрудника.',
      err_test_not_found: 'Тестовая отправка не найдена. Отправьте тест ещё раз.',
      err_connection_changed: 'Настройки подключения изменились. Отправьте тест заново.',
      err_capability_unavailable: 'Выбранный профиль не поддерживает это действие. Проверьте возможности сервера.',
      err_hook_unsupported: 'Для этого профиля подписка на события и меню недоступны.',
      err_invalid_uuid: 'Проверьте UUID: значение должно быть корректным UUID.',
      err_author_equals_line: 'UUID линии и специалиста-бота не должны совпадать.',
      err_invalid_login: 'Укажите логин API длиной до 255 символов.',
      err_verification_required: 'Сначала подтвердите личность сотрудника.',
      err_identity_not_verified: '1С-Коннект не подтвердил принадлежность сотрудника к линии.',
      err_already_bound: 'У сотрудника уже есть привязка. Приостановите или удалите её.',
      err_connect_id_already_bound: 'Этот идентификатор уже привязан к другому сотруднику.',
      err_employee_not_found: 'Сотрудник не найден в текущей организации. Обновите список.',
      err_lookup_failed: 'Не удалось проверить сотрудника на сервере 1С-Коннект. Проверьте подключение и повторите.',
      err_test_reply_missing: 'Отправьте «1» в линию от выбранного сотрудника и подтвердите тест.',
      err_verification_expired: 'Срок проверки подписки истёк. Подключите меню заново.',
      err_subscription_not_active: 'Подписка меню не активна.',
      err_request_retry: 'Команда уже выполнялась или ещё выполняется. Обновите данные и повторите.',
      err_deactivate_before_replace: 'Сначала приостановите действующую привязку.',
      err_network: 'Не удалось связаться с CRM. Проверьте соединение и повторите действие.',
      err_project_not_found: 'Проект не найден или недоступен. Обновите список.',
      err_connection_not_verified: 'Сначала проверьте подключение.',
      err_callback_url_missing: 'Подтвердите публичный адрес CRM на вкладке «Подключение». Для этого нужны права суперпользователя.',
      err_suggestion_invalid: 'Предложение по email устарело или изменилось. Повторите поиск или укажите UUID вручную.'
    };
    if (key) return t(key, fallbackTexts[key] || raw);
    if (raw && /[А-Яа-яЁё]/.test(raw) && !/^[A-Z0-9_]+$/.test(raw) && !/^internal error$/i.test(raw) && raw !== 'OK') return raw;
    return t('err_generic', 'Не удалось выполнить действие. Повторите попытку; если ошибка повторяется, откройте вкладку «Журнал».');
  }
  function refreshDirtyState() {
    var any = Object.keys(state.sectionDirty).some(function (key) { return !!state.sectionDirty[key]; });
    state.dirty = any;
    window.onbeforeunload = any ? function () { return t('unsaved_changes', 'Есть несохранённые изменения.'); } : null;
    updateSaveButtons();
  }
  function markSection(name, value) {
    if (!Object.prototype.hasOwnProperty.call(state.sectionDirty, name)) return;
    state.sectionDirty[name] = !!value;
    refreshDirtyState();
  }
  function markDirty(value) {
    markSection('config', value);
  }
  function snapshotControls(selector) {
    var out = {};
    Array.prototype.slice.call(document.querySelectorAll(selector)).forEach(function (node) {
      if (!node.id) return;
      out[node.id] = { value: node.value, checked: node.checked };
    });
    return out;
  }
  function restoreControls(snapshot) {
    Object.keys(snapshot || {}).forEach(function (id) {
      var node = byId(id);
      if (!node) return;
      node.value = snapshot[id].value;
      node.checked = snapshot[id].checked;
    });
  }
  function resetSection(section, preserveSelector) {
    if (!state.config) return;
    var snapshot = snapshotControls(preserveSelector);
    var keep = Object.assign({}, state.sectionDirty);
    state.sectionDirty[section] = false;
    if (section === 'notifications') state.sectionDirty.notifications = false;
    if (section === 'menu') state.sectionDirty.menu = false;
    // Render from the last server response without losing edits in other blocks.
    var savedConfigDirty = state.sectionDirty.config;
    var savedNotificationsDirty = state.sectionDirty.notifications;
    var savedMenuDirty = state.sectionDirty.menu;
    renderConfig();
    restoreControls(snapshot);
    state.sectionDirty.config = savedConfigDirty;
    state.sectionDirty.notifications = savedNotificationsDirty;
    state.sectionDirty.menu = savedMenuDirty;
    state.sectionDirty[section] = false;
    refreshDirtyState();
  }
  function updateSaveButtons() {
    var manage = !!meta.canManage;
    [
      ['onecSaveConfig', 'config'],
      ['onecSaveNotifications', 'notifications'],
      ['onecSaveMenu', 'menu'],
      ['onecSaveMatrix', 'personal'],
      ['onecSavePersonalProject', 'project']
    ].forEach(function (pair) {
      var button = byId(pair[0]);
      if (!button) return;
      button.disabled = !manage || state.busy || !state.sectionDirty[pair[1]];
    });
    [['onecResetNotifications', 'notifications'], ['onecResetMenu', 'menu']].forEach(function (pair) {
      var button = byId(pair[0]);
      if (!button) return;
      button.disabled = !manage || state.busy || !state.sectionDirty[pair[1]];
    });
    var check = byId('onecCheckConfig');
    if (check) check.disabled = !manage || state.busy || state.sectionDirty.config;
    var jobs = byId('onecRunJobs');
    if (jobs) jobs.hidden = !(manage && ((state.config && state.config.can_run_jobs) || (state.health && state.health.can_manage_url)));
    var draft = state.config && state.config.draft;
    var apply = byId('onecApplyDraft');
    if (apply) {
      apply.hidden = !draft;
      apply.disabled = !manage || state.busy || state.sectionDirty.config || !draft || !draft.verified_at;
    }
    var wizardApply = byId('onecWzApplyDraft');
    if (wizardApply && apply) {
      wizardApply.hidden = apply.hidden;
      wizardApply.disabled = apply.disabled;
      if (byId('onecWzDraft')) byId('onecWzDraft').hidden = !draft || state.sectionDirty.config;
    }
    var cancelDraft = byId('onecCancelDraft');
    if (cancelDraft) {
      cancelDraft.hidden = !draft;
      cancelDraft.disabled = !manage || state.busy;
    }
  }
  function copyText(value) {
    if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(value);
    var area = document.createElement('textarea');
    area.value = value;
    document.body.appendChild(area);
    area.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(area);
    return Promise.resolve();
  }
  function chip(id, label, kind) {
    var node = byId(id);
    if (!node) return;
    node.textContent = label;
    node.className = 'onec-chip' + (kind ? ' onec-chip-' + kind : '');
  }

  function customCapabilities(transport) {
    var out = {};
    CAPABILITY_FIELDS.forEach(function (item) {
      if (transport === 'soap_partner') {
        out[item[0]] = ['api', 'line', 'employee', 'competences', 'treatment', 'send_notify', 'email_lookup'].indexOf(item[0]) !== -1;
      } else {
        out[item[0]] = ['api', 'line', 'subscribers', 'employee', 'competences', 'subscriptions', 'treatment', 'send_notify', 'send_reply', 'email_lookup'].indexOf(item[0]) !== -1;
      }
    });
    return out;
  }

  function customDefaults(transport) {
    var tpt = transport === 'soap_partner' ? 'soap_partner' : 'rest';
    return {
      label: t('profile_custom_default_label', 'Свой сервер 1С-Коннект'),
      region: 'other',
      transport: tpt,
      api_base: '',
      quota: tpt === 'soap_partner'
        ? { per_second: 10, per_minute: 60, per_hour: 100 }
        : { per_second: 20, per_minute: 600, per_hour: 9000 },
      capabilities: customCapabilities(tpt),
      file_base: '',
      file_path_prefix: '/partner/api/v1/download/service/',
      file_auth: 'basic'
    };
  }

  function normalizeCustomDraft(raw) {
    var source = raw && typeof raw === 'object' ? raw : {};
    var base = customDefaults(source.transport);
    var out = base;
    ['label', 'region', 'transport', 'api_base', 'file_base', 'file_path_prefix', 'file_auth'].forEach(function (key) {
      if (source[key] !== undefined && source[key] !== null) out[key] = String(source[key]);
    });
    if (out.transport !== 'rest' && out.transport !== 'soap_partner') out.transport = 'rest';
    if (source.quota && typeof source.quota === 'object') {
      ['per_second', 'per_minute', 'per_hour'].forEach(function (key) {
        var num = Number(source.quota[key]);
        if (isFinite(num) && num > 0) out.quota[key] = Math.floor(num);
      });
    }
    var caps = customCapabilities(out.transport);
    if (source.capabilities && typeof source.capabilities === 'object') {
      CAPABILITY_FIELDS.forEach(function (item) {
        if (source.capabilities[item[0]] !== undefined) caps[item[0]] = !!source.capabilities[item[0]];
      });
    }
    if (out.transport === 'soap_partner') {
      ['send_reply', 'hook', 'keyboard', 'file_download', 'subscriptions'].forEach(function (key) { caps[key] = false; });
    }
    out.capabilities = caps;
    return out;
  }

  function customContainerId(source) {
    return source === 'wizard' ? 'onecWzCustomFields' : 'onecCustomProfileFields';
  }

  function customPrefix(source) {
    return source === 'wizard' ? 'onecWzCp' : 'onecCp';
  }

  function readCustomDraft(source) {
    var container = byId(customContainerId(source));
    if (!container || container.hidden) {
      return state.customDraft ? normalizeCustomDraft(state.customDraft) : customDefaults('rest');
    }
    function val(role, fallback) {
      var node = container.querySelector('[data-cp="' + role + '"]');
      return node ? node.value : fallback;
    }
    var transport = val('transport', 'rest');
    var draft = customDefaults(transport);
    draft.label = String(val('label', '')).trim();
    draft.api_base = String(val('api_base', '')).trim();
    draft.region = val('region', 'other');
    draft.transport = transport;
    draft.quota.per_second = Math.max(1, Number(val('quota_second', draft.quota.per_second)) || draft.quota.per_second);
    draft.quota.per_minute = Math.max(1, Number(val('quota_minute', draft.quota.per_minute)) || draft.quota.per_minute);
    draft.quota.per_hour = Math.max(1, Number(val('quota_hour', draft.quota.per_hour)) || draft.quota.per_hour);
    var caps = customCapabilities(transport);
    CAPABILITY_FIELDS.forEach(function (item) {
      var box = container.querySelector('[data-onec-cap="' + item[0] + '"]');
      if (box) caps[item[0]] = !!box.checked;
    });
    if (transport === 'soap_partner') {
      ['send_reply', 'hook', 'keyboard', 'file_download', 'subscriptions'].forEach(function (key) { caps[key] = false; });
    }
    draft.capabilities = caps;
    draft.file_base = String(val('file_base', '')).trim();
    draft.file_path_prefix = String(val('file_path_prefix', '')).trim() || '/partner/api/v1/download/service/';
    draft.file_auth = val('file_auth', 'none');
    return draft;
  }

  function renderCustomEditor(source, draft) {
    var container = byId(customContainerId(source));
    if (!container) return;
    var data = normalizeCustomDraft(draft);
    clear(container);
    container.hidden = false;
    var disabled = meta.canManage ? false : true;
    var pref = customPrefix(source);
    function field(label, control, wide, hint) {
      var wrap = el('div', { className: 'onec-field' + (wide ? ' onec-field-wide' : '') });
      wrap.appendChild(el('label', { className: 'form-label', for: control.id, text: label }));
      wrap.appendChild(control);
      if (hint) wrap.appendChild(el('div', { className: 'form-text', text: hint }));
      return wrap;
    }
    var title = el('div', { className: 'onec-custom-profile-head' }, [
      el('strong', { text: t('custom_profile_title', 'Параметры своего сервера') }),
      el('div', { className: 'small text-muted', text: t('custom_profile_hint', 'Нужен публичный HTTPS-адрес без логина и параметров. Параметры сохраняются только в вашей организации.') })
    ]);
    container.appendChild(title);
    var grid = el('div', { className: 'onec-grid' });
    var labelInput = el('input', { className: 'form-control', id: pref + '-label', maxlength: '120' }); labelInput.value = data.label; labelInput.dataset.cp = 'label'; labelInput.disabled = disabled;
    grid.appendChild(field(t('custom_label', 'Название профиля'), labelInput, true));
    var apiInput = el('input', { className: 'form-control onec-mono', id: pref + '-api', spellcheck: 'false', placeholder: 'https://' }); apiInput.value = data.api_base; apiInput.dataset.cp = 'api_base'; apiInput.disabled = disabled;
    grid.appendChild(field(t('custom_api_base', 'Адрес API (HTTPS)'), apiInput, true, t('custom_api_base_hint', 'Для REST — базовый адрес сервера, для SOAP — полный адрес PartnerWebAPI2.')));
    var transport = el('select', { className: 'form-select', id: pref + '-transport' });
    transport.appendChild(el('option', { value: 'rest', text: t('transport_rest', 'REST push API') }));
    transport.appendChild(el('option', { value: 'soap_partner', text: t('transport_soap', 'SOAP PartnerWebAPI2') }));
    transport.value = data.transport; transport.dataset.cp = 'transport'; transport.disabled = disabled;
    grid.appendChild(field(t('custom_transport', 'Протокол API'), transport));
    var region = el('select', { className: 'form-select', id: pref + '-region' });
    [['ru', t('region_ru', 'Россия')], ['eu', t('region_eu', 'Европа')], ['other', t('region_other', 'Другое')]].forEach(function (opt) { region.appendChild(el('option', { value: opt[0], text: opt[1] })); });
    region.value = data.region; region.dataset.cp = 'region'; region.disabled = disabled;
    grid.appendChild(field(t('custom_region', 'Регион'), region));
    [['quota_second', 'per_second', t('quota_second', 'Запросов в секунду')], ['quota_minute', 'per_minute', t('quota_minute', 'Запросов в минуту')], ['quota_hour', 'per_hour', t('quota_hour', 'Запросов в час')]].forEach(function (q) {
      var input = el('input', { className: 'form-control', id: pref + '-' + q[0], type: 'number', min: '1', max: '100000', step: '1' });
      input.value = data.quota[q[1]]; input.dataset.cp = q[0]; input.disabled = disabled;
      grid.appendChild(field(q[2], input));
    });
    container.appendChild(grid);
    var capsFieldset = el('fieldset', { className: 'onec-fieldset' });
    capsFieldset.appendChild(el('legend', { text: t('custom_capabilities', 'Возможности сервера') }));
    var capToggles = el('div', { className: 'onec-toggles' });
    CAPABILITY_FIELDS.forEach(function (item) {
      var capInput = el('input', { className: 'form-check-input', type: 'checkbox', id: pref + '-cap-' + item[0] });
      capInput.checked = !!data.capabilities[item[0]];
      capInput.dataset.onecCap = item[0];
      capInput.disabled = disabled || (data.transport === 'soap_partner' && ['send_reply', 'hook', 'keyboard', 'file_download', 'subscriptions'].indexOf(item[0]) !== -1);
      capToggles.appendChild(el('label', { className: 'form-check', for: pref + '-cap-' + item[0] }, [capInput, el('span', { text: t(item[1], item[2]) })]));
    });
    capsFieldset.appendChild(capToggles);
    container.appendChild(capsFieldset);
    var fileFieldset = el('fieldset', { className: 'onec-fieldset' });
    fileFieldset.appendChild(el('legend', { text: t('custom_file_node', 'Файловый узел (необязательно)') }));
    var fileGrid = el('div', { className: 'onec-grid' });
    var fileBase = el('input', { className: 'form-control onec-mono', id: pref + '-file-base', spellcheck: 'false', placeholder: 'https://' }); fileBase.value = data.file_base; fileBase.dataset.cp = 'file_base'; fileBase.disabled = disabled;
    fileGrid.appendChild(field(t('custom_file_base', 'Адрес файлового узла'), fileBase, true));
    var filePath = el('input', { className: 'form-control onec-mono', id: pref + '-file-path', maxlength: '200', spellcheck: 'false' }); filePath.value = data.file_path_prefix; filePath.dataset.cp = 'file_path_prefix'; filePath.disabled = disabled;
    fileGrid.appendChild(field(t('custom_file_path', 'Путь скачивания файлов'), filePath, true));
    var fileAuth = el('select', { className: 'form-select', id: pref + '-file-auth' });
    fileAuth.appendChild(el('option', { value: 'basic', text: t('file_auth_basic', 'Basic (логин и пароль API)') }));
    fileAuth.appendChild(el('option', { value: 'none', text: t('file_auth_none', 'Без авторизации') }));
    fileAuth.value = data.file_auth; fileAuth.dataset.cp = 'file_auth'; fileAuth.disabled = disabled;
    fileGrid.appendChild(field(t('custom_file_auth', 'Авторизация файлов'), fileAuth));
    fileFieldset.appendChild(fileGrid);
    container.appendChild(fileFieldset);
    if (!container.dataset.bound) {
      container.dataset.bound = '1';
      var sync = function () {
        state.customDraft = readCustomDraft(source);
        if (source === 'wizard') {
          var mainContainer = byId('onecCustomProfileFields');
          if (mainContainer && !mainContainer.hidden) renderCustomEditor('main', state.customDraft);
        }
      };
      container.addEventListener('input', sync);
      container.addEventListener('change', function (event) {
        if (event.target && event.target.dataset && event.target.dataset.cp === 'transport') {
          var draft = readCustomDraft(source);
          var caps = customCapabilities(draft.transport);
          if (draft.transport === 'soap_partner') {
            draft.quota = { per_second: 10, per_minute: 60, per_hour: 100 };
          }
          draft.capabilities = caps;
          state.customDraft = draft;
          renderCustomEditor(source, draft);
          if (draft.transport === 'soap_partner') {
            ['send_reply', 'hook', 'keyboard', 'file_download', 'subscriptions'].forEach(function (key) {
              var box = byId(customContainerId(source)).querySelector('[data-onec-cap="' + key + '"]');
              if (box) { box.checked = false; box.disabled = true; }
            });
          }
          return;
        }
        sync();
      });
    }
  }

  function profileLabel(p) {
    if (p.profile_id === 'cloud_ru') return t('profile_cloud_ru', '1С-Коннект · облако (Россия)');
    if (p.profile_id === 'cloud_eu') return t('profile_cloud_eu', '1С-Коннект · облако (Европа)');
    if (p.profile_id === 'custom') return t('profile_custom', 'Свой сервер (настраиваемый)');
    return p.label || p.profile_id;
  }

  function findProfile(profileId) {
    if (profileId === 'custom') {
      var draftCustom = state.config && state.config.draft && state.config.draft.profile_id === 'custom' ? state.config.draft.custom_profile : null;
      var currentCustom = state.config && state.config.profile_id === 'custom' ? state.config.custom_profile : null;
      return normalizeCustomDraft(currentCustom || draftCustom || state.customDraft);
    }
    return ((state.config && state.config.profiles) || []).filter(function (p) { return p.profile_id === profileId; })[0] || null;
  }

  function updateProfileHint(source, profileId) {
    var hintId = source === 'wizard' ? 'onecWzProfileHint' : 'onecProfileHint';
    var node = byId(hintId);
    if (!node) return;
    if (profileId === 'custom') {
      node.textContent = t('profile_custom_hint', 'Свой HTTPS-сервер: можно изменить адрес, протокол, возможности и лимиты запросов.');
      return;
    }
    var p = findProfile(profileId);
    if (!p) { node.textContent = ''; return; }
    var parts = [t('profile_preset_hint', 'Предустановленный профиль: {url}', { url: p.api_base || '' })];
    if (p.transport === 'soap_partner') parts.push(t('soap_profile_hint', 'Режим Partner API: доступны проверка и исходящие уведомления, без чата и webhook.'));
    else if (p.capabilities && !p.capabilities.hook) parts.push(t('profile_hook_off_hint', 'Подписка на события и меню недоступны в этом профиле.'));
    if (p.kind === 'local') parts.push(t('profile_local', ' (локальный)'));
    node.textContent = parts.join(' ');
  }

  function setProfileSelection(profileId, draft) {
    ['onecProfile', 'onecWzProfile'].forEach(function (id) {
      var select = byId(id);
      if (!select) return;
      if (!select.querySelector('option[value="' + profileId + '"]')) {
        select.appendChild(el('option', { value: profileId, text: profileLabel({ profile_id: profileId }) }));
      }
      select.value = profileId;
    });
    if (profileId === 'custom') {
      state.customDraft = normalizeCustomDraft(draft || state.customDraft || customDefaults('rest'));
      renderCustomEditor('main', state.customDraft);
      renderCustomEditor('wizard', state.customDraft);
    } else {
      ['onecCustomProfileFields', 'onecWzCustomFields'].forEach(function (id) {
        var box = byId(id);
        if (box) { box.hidden = true; clear(box); }
      });
    }
    updateProfileHint('main', profileId);
    updateProfileHint('wizard', profileId);
  }

  function copySelectedProfileToCustom(source) {
    var select = byId(source === 'wizard' ? 'onecWzProfile' : 'onecProfile');
    var currentId = select ? select.value : 'cloud_ru';
    var p = findProfile(currentId) || {};
    var draft = normalizeCustomDraft({
      label: (p.label || t('profile_custom_default_label', 'Свой сервер 1С-Коннект')) + ' · ' + t('profile_copy_suffix', 'свой'),
      api_base: p.api_base || '',
      transport: p.transport || 'rest',
      region: p.region || 'other',
      quota: p.quota || null,
      capabilities: p.capabilities || null,
      file_base: p.file_base || '',
      file_path_prefix: p.file_path_prefix || '/partner/api/v1/download/service/',
      file_auth: p.file_auth || 'basic'
    });
    state.customDraft = draft;
    setProfileSelection('custom', draft);
  }

  function populateProfileSelects(config) {
    var ids = ['onecProfile', 'onecWzProfile'];
    ids.forEach(function (id) {
      var select = byId(id);
      if (!select) return;
      clear(select);
      (config.profiles || []).forEach(function (p) {
        select.appendChild(el('option', { value: p.profile_id, text: profileLabel(p) + (p.kind === 'local' ? t('profile_local', ' (локальный)') : '') }));
      });
      select.appendChild(el('option', { value: 'custom', text: profileLabel({ profile_id: 'custom' }) }));
      select.value = config.profile_id || 'cloud_ru';
      if (select.value !== (config.profile_id || 'cloud_ru')) select.value = 'cloud_ru';
    });
  }

  function renderProjectRecipients(recipients) {
    var container = byId('onecProjectRecipients');
    if (!container) return;
    clear(container);
    var groups = [
      ['create', t('recipients_create', 'При создании')],
      ['update', t('recipients_update', 'При изменении')],
      ['complete', t('recipients_complete', 'При завершении')],
      ['archive', t('recipients_archive', 'При архивации')]
    ];
    var roles = [
      ['manager', t('role_manager', 'Менеджер проекта')],
      ['creator', t('role_creator', 'Автор действия')],
      ['team_manager', t('role_team_manager', 'Руководитель команды')],
      ['members', t('role_members', 'Участники проекта')]
    ];
    groups.forEach(function (group) {
      var selected = Array.isArray(recipients[group[0]]) ? recipients[group[0]] : [];
      var row = el('div', { className: 'onec-recipient-row' });
      row.appendChild(el('div', { className: 'small fw-semibold', text: group[1] }));
      var toggles = el('div', { className: 'onec-toggles' });
      roles.forEach(function (role) {
        var box = el('input', { className: 'form-check-input', type: 'checkbox' });
        box.dataset.onecRecipientGroup = group[0];
        box.dataset.onecRecipientRole = role[0];
        box.checked = selected.indexOf(role[0]) !== -1;
        box.disabled = !meta.canManage;
        toggles.appendChild(el('label', { className: 'form-check' }, [box, el('span', { text: role[1] })]));
      });
      row.appendChild(toggles);
      container.appendChild(row);
    });
  }

  var FORMAT_LINE_DEFS = [
    ['client', 'line_client', 'Клиент'],
    ['task_number', 'line_task_number', 'Номер задачи'],
    ['project_number', 'line_project_number', 'Номер проекта'],
    ['project_title', 'line_project_title', 'Название проекта'],
    ['event', 'line_event', 'Событие'],
    ['status', 'line_status', 'Статус'],
    ['title', 'line_title', 'Название задачи'],
    ['link', 'line_link', 'Ссылка (всегда последняя)']
  ];
  function formatLineLabel(key) {
    var def = FORMAT_LINE_DEFS.filter(function (item) { return item[0] === key; })[0];
    return def ? t(def[1], def[2]) : key;
  }
  function defaultFormatLines() {
    return [['client', true], ['task_number', true], ['project_number', true], ['project_title', false], ['event', false], ['status', false], ['title', true], ['link', true]];
  }
  function normalizeFormatLines(lines) {
    var map = {};
    (lines || []).forEach(function (key) { if (typeof key === 'string') map[key] = true; });
    if (!lines || !lines.length) {
      var d = defaultFormatLines();
      d.forEach(function (item) { map[item[0]] = item[1]; });
      return d.map(function (item) { return { key: item[0], enabled: item[1] }; });
    }
    map.task_number = true; map.title = true; map.link = true;
    var ordered = [];
    (lines || []).forEach(function (key) {
      if (typeof key === 'string' && key !== 'link' && FORMAT_LINE_DEFS.some(function (d) { return d[0] === key; }) && !ordered.some(function (k) { return k === key; })) {
        ordered.push(key);
      }
    });
    FORMAT_LINE_DEFS.forEach(function (def) {
      if (def[0] !== 'link' && ordered.indexOf(def[0]) === -1) ordered.push(def[0]);
    });
    var out = ordered.map(function (key) { return { key: key, enabled: key === 'task_number' || key === 'title' ? true : !!map[key] }; });
    out.push({ key: 'link', enabled: true });
    return out;
  }
  function collectFormatLines() {
    var keys = state.formatLines.filter(function (item) { return item.enabled && item.key !== 'link'; }).map(function (item) { return item.key; });
    if (keys.indexOf('task_number') === -1) keys.unshift('task_number');
    if (keys.indexOf('title') === -1) keys.push('title');
    keys.push('link');
    return keys;
  }
  function setFormatLineEnabled(key, value) {
    var item = state.formatLines.filter(function (x) { return x.key === key; })[0];
    if (item) item.enabled = !!value;
  }
  function renderFormatLines() {
    var container = byId('onecFormatLines');
    if (!container) return;
    clear(container);
    var disabled = !meta.canManage;
    var paired = byId('onecFormatContextMode') && byId('onecFormatContextMode').value === 'paired';
    state.formatLines.forEach(function (item, index) {
      if (item.key === 'link') return;
      var required = item.key === 'task_number' || item.key === 'title';
      var row = el('div', { className: 'onec-format-line-row' });
      var box = el('input', { className: 'form-check-input', type: 'checkbox', id: 'onecFormatLine_' + item.key });
      box.checked = required ? true : !!item.enabled;
      box.disabled = disabled || required;
      box.addEventListener('change', function () {
        if (box.checked && state.formatLines.some(function (x) { return x.key === item.key; })) {
          setFormatLineEnabled(item.key, true);
          if (item.key === 'client' && paired) setFormatLineEnabled('project_number', true);
          if (item.key === 'project_number' && paired) setFormatLineEnabled('client', true);
          if (item.key === 'project_title' && paired) { setFormatLineEnabled('project_number', true); setFormatLineEnabled('client', true); }
        } else {
          setFormatLineEnabled(item.key, false);
          if (paired && item.key === 'client') setFormatLineEnabled('project_number', false);
          if (paired && item.key === 'project_number') { setFormatLineEnabled('client', false); setFormatLineEnabled('project_title', false); }
        }
        renderFormatLines();
        schedulePreviewRefresh();
      });
      row.appendChild(box);
      row.appendChild(el('label', { className: 'form-check-label', for: box.id, text: formatLineLabel(item.key) }));
      if (required) row.appendChild(el('span', { className: 'small text-muted', text: t('required_line', 'обязательно') }));
      var up = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary onec-format-move', text: '↑', title: t('move_up', 'Выше'), 'aria-label': t('move_up', 'Выше') });
      var down = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary onec-format-move', text: '↓', title: t('move_down', 'Ниже'), 'aria-label': t('move_down', 'Ниже') });
      up.disabled = disabled || index === 0;
      down.disabled = disabled || index >= state.formatLines.length - 2;
      up.addEventListener('click', function () { moveFormatLine(index, -1); });
      down.addEventListener('click', function () { moveFormatLine(index, 1); });
      row.appendChild(up); row.appendChild(down);
      container.appendChild(row);
    });
    var linkRow = el('div', { className: 'onec-format-line-row is-fixed' }, [
      el('input', { className: 'form-check-input', type: 'checkbox', checked: true, disabled: true, id: 'onecFormatLineLink' }),
      el('label', { className: 'form-check-label', for: 'onecFormatLineLink', text: formatLineLabel('link') })
    ]);
    container.appendChild(linkRow);
  }
  function moveFormatLine(index, delta) {
    var target = index + delta;
    if (target < 0 || target >= state.formatLines.length - 1) return;
    var copy = state.formatLines.slice();
    var tmp = copy[index]; copy[index] = copy[target]; copy[target] = tmp;
    state.formatLines = copy;
    renderFormatLines();
    schedulePreviewRefresh();
  }
  var previewTimer = null;
  function schedulePreviewRefresh() {
    clearTimeout(previewTimer);
    previewTimer = setTimeout(function () { refreshPreview(); refreshMenuPreview(); }, 350);
  }

  function collectNotifications(source) {
    var notifications = JSON.parse(JSON.stringify((state.config && state.config.notifications) || {}));
    notifications.events = notifications.events || {};
    notifications.skip_self = notifications.skip_self || {};
    notifications.format = notifications.format || {};
    notifications.projects = notifications.projects || {};
    var wizard = source === 'wizard';
    if (wizard) {
      var updateOn = !!byId('onecWzEventUpdate').checked;
      var skipAll = !!byId('onecWzSkipOwn').checked;
      notifications.events.create = !!byId('onecWzEventCreate').checked;
      notifications.events.comment = !!byId('onecWzEventComment').checked;
      notifications.events.assign = updateOn;
      notifications.events.status = updateOn;
      notifications.events.fields = updateOn ? ['title', 'description', 'priority', 'dates', 'project', 'client'] : [];
      notifications.skip_self = { create: skipAll, assign: skipAll, change: skipAll };
      notifications.reassignment = byId('onecWzReassignment').value;
      var wzPreset = byId('onecWzFormatPreset').value;
      notifications.format.preset = wzPreset;
      notifications.format.context_mode = 'paired';
      notifications.format.task_number = notifications.format.task_number || 'key';
      notifications.format.project_number = notifications.format.project_number || 'prefix';
      if (wzPreset !== 'custom') {
        notifications.format.lines = ['client', 'task_number', 'project_number', 'title', 'link'];
      }
    } else {
      notifications.events.create = byId('onecEventCreate').checked;
      notifications.events.assign = byId('onecEventAssign').checked;
      notifications.events.status = byId('onecEventStatus').checked;
      notifications.events.comment = byId('onecEventComment').checked;
      var fields = [];
      var fieldsGroup = byId('onecEventFields').checked;
      document.querySelectorAll('#onecEventFieldList [data-onec-event-field]').forEach(function (box) {
        if (fieldsGroup && box.checked) fields.push(box.dataset.onecEventField);
      });
      notifications.events.fields = fields;
      notifications.skip_self = {
        create: byId('onecSkipSelfCreate').checked,
        assign: byId('onecSkipSelfAssign').checked,
        change: byId('onecSkipSelfChange').checked
      };
      notifications.reassignment = byId('onecReassignment').value;
      var preset = byId('onecFormatPreset').value;
      notifications.format.preset = preset;
      notifications.format.task_number = byId('onecFormatTaskNumber').value;
      notifications.format.project_number = byId('onecFormatProjectNumber').value;
      notifications.format.context_mode = preset === 'custom' ? byId('onecFormatContextMode').value : 'paired';
      notifications.format.labels = byId('onecFormatLabels').checked;
      notifications.format.lines = preset === 'custom'
        ? collectFormatLines()
        : ['client', 'task_number', 'project_number', 'title', 'link'];
      var projects = notifications.projects;
      projects.enabled = byId('onecProjectsEnabled').checked;
      projects.members_added_only = byId('onecProjectsMembersAddedOnly').checked;
      projects.skip_self = byId('onecProjectsSkipSelf').checked;
      projects.events = [];
      document.querySelectorAll('#onecProjectEvents [data-onec-project-event]').forEach(function (box) {
        if (box.checked) projects.events.push(box.dataset.onecProjectEvent);
      });
      projects.recipients = {};
      document.querySelectorAll('#onecProjectRecipients [data-onec-recipient-group]').forEach(function (box) {
        var group = box.dataset.onecRecipientGroup;
        if (!projects.recipients[group]) projects.recipients[group] = [];
        if (box.checked) projects.recipients[group].push(box.dataset.onecRecipientRole);
      });
      notifications.projects = projects;
    }
    return notifications;
  }


  function renderDraftCallout(config) {
    var callout = byId('onecDraftCallout');
    var summary = byId('onecDraftSummary');
    if (!callout || !summary) return;
    var draft = config && config.draft;
    if (!draft) {
      callout.hidden = true;
      summary.textContent = '';
      return;
    }
    callout.hidden = false;
    callout.className = 'onec-wizard-callout ' + (draft.verified_at ? 'is-ok' : 'is-warn');
    var profileLabelText = profileLabel({ profile_id: draft.profile_id, label: draft.profile_id });
    var parts = [
      t('draft_active_connection', 'Действующее подключение продолжает работать без изменений.'),
      t('draft_new_connection', 'Черновик нового подключения: {profile}, линия {line}.', {
        profile: profileLabelText,
        line: draft.line_id || '—'
      }),
      draft.verified_at
        ? t('draft_verified_ready', 'Проверка черновика пройдена — можно переключить подключение.')
        : t('draft_not_verified_ready', 'Черновик ещё не проверен. Нажмите «Сохранить и проверить».')
    ];
    summary.textContent = parts.join(' ');
  }

  function renderConfig() {
    var config = state.config;
    if (!config) return;
    populateProfileSelects(config);
    var connectionSource = config;
    if (config.draft) {
      connectionSource = Object.assign({}, config, {
        profile_id: config.draft.profile_id,
        region: config.draft.region,
        line_id: config.draft.line_id,
        bot_author_id: config.draft.bot_author_id,
        login: config.draft.login || '',
        custom_profile: config.draft.custom_profile || null
      });
    }
    var selectedProfileId = connectionSource.profile_id || 'cloud_ru';
    if (connectionSource.profile_id === 'custom' && connectionSource.custom_profile) {
      state.customDraft = normalizeCustomDraft(connectionSource.custom_profile);
    }
    setProfileSelection(selectedProfileId, state.customDraft);
    byId('onecLineId').value = connectionSource.line_id || '';
    byId('onecAuthorId').value = connectionSource.bot_author_id || '';
    byId('onecLogin').value = connectionSource.login || '';
    byId('onecPassword').value = '';
    ['Line', 'Author'].forEach(function (kind) {
      var input = byId('onecWz' + kind + 'Id');
      if (!input) return;
      input.value = byId('onec' + kind + 'Id').value;
      syncWizardSelect(kind);
    });
    if (byId('onecWzLogin')) byId('onecWzLogin').value = connectionSource.login || '';
    var draftInfo = byId('onecWzDraft');
    if (draftInfo) {
      draftInfo.hidden = !config.draft;
      draftInfo.textContent = !config.draft ? '' : config.draft.verified_at
        ? t('draft_checked_switch', 'Черновик проверен. Нажмите «Переключить подключение».')
        : t('draft_not_verified_ready', 'Нажмите «Сохранить и проверить».');
    }
    if (byId('onecWzPassword')) byId('onecWzPassword').value = '';
    renderDraftCallout(config);
    var hookReady = !!(config.capabilities && config.capabilities.hook);
    var menuButton = byId('onecTabBtnMenu');
    if (menuButton) {
      menuButton.parentElement.hidden = !hookReady;
      if (!hookReady) {
        var menuPane = byId('onecTabMenu');
        if (menuPane) menuPane.classList.remove('active');
        if (byId('onecTabConnection') && !document.querySelector('#onecPage > .onec-tab-content > .onec-pane.active')) {
          byId('onecTabConnection').classList.add('active');
        }
      }
      var filesChip = byId('onecChipFiles');
      if (filesChip) filesChip.hidden = !hookReady;
      var wzMenu = byId('onecWzOpenMenu');
      if (wzMenu) wzMenu.hidden = !hookReady;
    }
    updateSaveButtons();

    if (!state.sectionDirty.notifications) {
    var notifications = config.notifications || {};
    var events = notifications.events || {};
    var skip = notifications.skip_self || {};
    // Wizard uses the short form, main tab keeps all detailed rules.
    if (byId('onecWzEventCreate')) {
      byId('onecWzEventCreate').checked = events.create !== false;
      byId('onecWzEventUpdate').checked = !!(events.assign || events.status || (events.fields && events.fields.length));
      byId('onecWzEventComment').checked = events.comment !== false;
      byId('onecWzSkipOwn').checked = !!(skip.create && skip.assign && skip.change);
    }
    byId('onecEventCreate').checked = events.create !== false;
    byId('onecEventComment').checked = events.comment !== false;
    byId('onecEventAssign').checked = !!events.assign;
    byId('onecEventStatus').checked = !!events.status;
    var fields = Array.isArray(events.fields) ? events.fields : [];
    byId('onecEventFields').checked = fields.length > 0;
    document.querySelectorAll('#onecEventFieldList [data-onec-event-field]').forEach(function (box) {
      box.checked = fields.indexOf(box.dataset.onecEventField) !== -1;
      box.disabled = !meta.canManage || !byId('onecEventFields').checked;
    });
    syncEventGroup();
    byId('onecSkipSelfCreate').checked = skip.create !== false;
    byId('onecSkipSelfAssign').checked = skip.assign !== false;
    byId('onecSkipSelfChange').checked = skip.change !== false;
    syncSkipSelf();
    var format = notifications.format || {};
    var presetValue = ['short', 'custom'].indexOf(format.preset) !== -1 ? format.preset : 'original';
    byId('onecFormatPreset').value = presetValue;
    byId('onecFormatTaskNumber').value = format.task_number === 'public_id' ? 'public_id' : 'key';
    byId('onecFormatProjectNumber').value = format.project_number === 'public_id' ? 'public_id' : 'prefix';
    var contextMode = format.context_mode === 'independent' ? 'independent' : 'paired';
    byId('onecFormatContextMode').value = presetValue === 'custom' ? contextMode : 'paired';
    byId('onecFormatContextMode').disabled = !meta.canManage || presetValue !== 'custom';
    byId('onecFormatLabels').checked = !!format.labels;
    state.formatLines = normalizeFormatLines(Array.isArray(format.lines) ? format.lines : null);
    renderFormatLines();
    document.querySelectorAll('#onecFormatLines').forEach(function (grid) {
      var fieldset = grid.closest('fieldset');
      if (fieldset) fieldset.hidden = presetValue !== 'custom';
    });
    byId('onecReassignment').value = notifications.reassignment || 'current';
    var projects = notifications.projects || {};
    byId('onecProjectsEnabled').checked = projects.enabled !== false;
    byId('onecProjectsMembersAddedOnly').checked = !!projects.members_added_only;
    byId('onecProjectsSkipSelf').checked = projects.skip_self !== false;
    var projectEvents = Array.isArray(projects.events) ? projects.events : ['create', 'title', 'description', 'priority', 'client', 'prefix', 'dates', 'manager', 'team', 'members', 'status', 'complete', 'archive'];
    document.querySelectorAll('#onecProjectEvents [data-onec-project-event]').forEach(function (box) {
      box.checked = projectEvents.indexOf(box.dataset.onecProjectEvent) !== -1;
    });
    renderProjectRecipients(projects.recipients || {});
    if (byId('onecWzColor')) { /* no-op for old markup */ }
    if (byId('onecWzEventCreate')) byId('onecWzFormatPreset').value = format.preset === 'short' ? 'short' : 'original';
    if (byId('onecWzReassignment')) byId('onecWzReassignment').value = notifications.reassignment || 'current';
    }
    byId('onecToggleChannel').textContent = config.active ? t('stop_notifications', 'Остановить уведомления') : t('start_notifications', 'Включить уведомления');
    if (config.active) byId('onecToggleChannel').classList.remove('crm-btn-primary');
    else byId('onecToggleChannel').classList.add('crm-btn-primary');

    var connectionOk = !!config.verified_at;
    chip('onecChipConnection', connectionOk ? t('chip_conn_ok', 'Подключение проверено') : (config.profile_id ? t('chip_conn_unchecked', 'Подключение не проверено') : t('chip_none', 'Не настроено')), connectionOk ? 'ok' : 'warn');
    chip('onecChipNotifications', config.active ? t('chip_notif_on', 'Уведомления включены') : t('chip_notif_off', 'Уведомления выключены'), config.active ? 'ok' : 'muted');
    if (config.menu) {
      chip('onecChipMenu', t('chip_menu_prefix', 'Меню: ') + menuStateLabel(config.menu.subscription_state), config.menu.subscription_state === 'active' ? 'ok' : 'muted');
      if (meta.menuAvailable && !state.sectionDirty.menu) {
        if (!state.menuDetails || state.menuDetails.revision !== config.menu.revision) state.menuDetails = config.menu;
        byId('onecMenuNew').checked = !!(config.menu.commands && config.menu.commands.new && config.menu.commands.new.enabled);
        byId('onecMenuFinish').checked = !!(config.menu.commands && config.menu.commands.finish && config.menu.commands.finish.enabled);
        byId('onecMenuWait').value = config.menu.wait_minutes || 15;
        byId('onecCallbackUrl').value = config.menu.callback_url || '';
        renderMenu(config.menu);
        renderMenuFiles(config.menu);
        renderSubscription(config.menu);
      }
    }
    document.querySelectorAll('.onec-step-state').forEach(function (node) {
      var step = node.getAttribute('data-step');
      if (step === 'connection') node.textContent = connectionOk ? t('step_checked', 'проверено') : (config.profile_id ? t('step_draft', 'черновик') : t('step_not_configured', 'не настроено'));
      if (step === 'employees') node.textContent = state.bindings ? (state.bindings.total || 0) + t('step_employees', ' сотрудников') : '';
      if (step === 'notifications') node.textContent = config.active ? t('step_on', 'включено') : t('step_off', 'выключено');
      if (step === 'menu') node.textContent = config.menu ? menuStateLabel(config.menu.subscription_state) : '';
    });
    if (typeof renderWizard === 'function') renderWizard();
    renderPersonalSummary();
  }


  function menuStateLabel(value) {
    return ({ disabled: t('menu_state_disabled', 'выключено'), registering: t('menu_state_registering', 'регистрация'), verifying: t('menu_state_verifying', 'проверка'), active: t('menu_state_active', 'активно') })[value] || t('menu_state_disabled', 'выключено');
  }

  function setEmployeeNote(message, kind) {
    setNote('onecEmployeesNote', message, kind);
    setNote('onecWzEmployeesNote', message, kind);
  }

  function buildEmployeeRow(item, selectable) {
    var row = el('tr');
    row.dataset.userPublicId = item.user_public_id || '';
    var binding = item.binding;
    if (selectable) {
      var selectCell = el('td', { dataset: { label: '' } });
      var check = el('input', { className: 'form-check-input', type: 'checkbox', 'aria-label': t('select_employee', 'Выбрать сотрудника') });
      check.dataset.onecSelectUser = item.user_public_id || '';
      check.disabled = !meta.canManage || !!binding;
      check.checked = !!state.employeeSelected[item.user_public_id];
      check.addEventListener('change', function () {
        if (check.checked) state.employeeSelected[item.user_public_id] = item;
        else delete state.employeeSelected[item.user_public_id];
        var all = byId('onecEmployeesSelectAll');
        if (all) all.checked = false;
      });
      selectCell.appendChild(check);
      row.appendChild(selectCell);
    }
    row.appendChild(el('td', { dataset: { label: t('col_employee', 'Сотрудник') } }, [
      el('div', { className: 'onec-employee-name', text: item.display_name || item.login }),
      el('div', { className: 'small text-muted', text: item.login || '' })
    ]));
    var uuidCell = el('td', { dataset: { label: t('uuid_1c', 'UUID пользователя 1С-Коннект') } });
    if (binding) {
      uuidCell.appendChild(el('code', { className: 'onec-mono', text: binding.connect_user_id }));
      if (binding.connect_label) uuidCell.appendChild(el('div', { className: 'small text-muted', text: binding.connect_label }));
    }
    row.appendChild(uuidCell);
    var stateCell = el('td', { dataset: { label: t('col_state', 'Состояние') } });
    if (binding) {
      stateCell.appendChild(el('span', { className: 'onec-chip ' + (binding.active ? 'onec-chip-ok' : 'onec-chip-muted'), text: binding.active ? t('state_active', 'Активна') : t('state_paused', 'Приостановлена') }));
      if (!binding.verified_at) stateCell.appendChild(el('div', { className: 'small text-muted', text: t('identity_unverified', 'Личность не подтверждена') }));
      stateCell.appendChild(el('div', { className: 'small text-muted', text: binding.active ? t('state_active_hint', 'Уведомления и команды включены') : t('state_paused_hint', 'Доставка остановлена') }));
    } else {
      stateCell.appendChild(el('span', { className: 'onec-chip onec-chip-warn', text: t('state_unbound', 'Без привязки') }));
      stateCell.appendChild(el('div', { className: 'small text-muted', text: t('state_unbound_hint', 'Уведомления не доставляются') }));
      var suggestion = state.bindingSuggestions[item.user_public_id];
      if (suggestion && suggestion.connect_user_id) {
        stateCell.appendChild(el('div', { className: 'onec-bind-found', text: t('state_suggestion_found', 'Найдено по email: {name} · {uuid}', { name: suggestion.display_name || suggestion.login || suggestion.connect_user_id, uuid: suggestion.connect_user_id }) }));
      }
    }
    row.appendChild(stateCell);
    var actionsCell = el('td', { className: 'text-end', dataset: { label: t('col_actions', 'Действия') } });
    var actions = el('div', { className: 'onec-row-actions' });
    if (!meta.canManage) {
      actions.appendChild(el('span', { className: 'text-muted small', text: t('view_only', 'Только просмотр') }));
    } else if (binding) {
      if (binding.active) {
        var togglePause = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('pause', 'Приостановить') });
        togglePause.addEventListener('click', function () { toggleBinding(item, binding, false, togglePause); });
        actions.appendChild(togglePause);
        var replace = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('change_uuid', 'Изменить сотрудника') });
        replace.addEventListener('click', function () { openBindDialog(item); });
        actions.appendChild(replace);
      } else if (binding.verified_at) {
        var toggleActivate = el('button', { type: 'button', className: 'btn btn-sm crm-btn-primary', text: t('activate', 'Активировать') });
        toggleActivate.addEventListener('click', function () { toggleBinding(item, binding, true, toggleActivate); });
        actions.appendChild(toggleActivate);
        var changeVerified = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('change_uuid', 'Изменить сотрудника') });
        changeVerified.addEventListener('click', function () { openBindDialog(item); });
        actions.appendChild(changeVerified);
      } else {
        var confirmIdentity = el('button', { type: 'button', className: 'btn btn-sm crm-btn-primary', text: t('change_uuid', 'Изменить сотрудника') });
        confirmIdentity.addEventListener('click', function () { openBindDialog(item); });
        actions.appendChild(confirmIdentity);
      }
      var remove = el('button', { type: 'button', className: 'btn btn-sm crm-btn-danger', text: t('delete', 'Удалить') });
      remove.addEventListener('click', function () { deleteBinding(item, binding, remove); });
      actions.appendChild(remove);
    } else {
      var suggestion = state.bindingSuggestions[item.user_public_id];
      var bind = el('button', { type: 'button', className: 'btn btn-sm crm-btn-primary', text: suggestion ? t('bind_confirm_short', 'Подтвердить привязку') : t('bind_employee', 'Привязать сотрудника') });
      bind.addEventListener('click', function () { openBindDialog(item, suggestion || null); });
      actions.appendChild(bind);
    }
    actionsCell.appendChild(actions);
    row.appendChild(actionsCell);
    return row;
  }


  function replaceTableBody(body, rows) {
    if (!body || !body.parentNode) return false;
    var next = document.createElement('tbody');
    next.id = body.id;
    (rows || []).forEach(function (row) { next.appendChild(row); });
    body.parentNode.replaceChild(next, body);
    return true;
  }

  function tableBodyHasRows(body, columnCount, expectedRows) {
    if (!body || !body.children || body.children.length !== expectedRows) return false;
    for (var i = 0; i < body.children.length; i++) {
      var row = body.children[i];
      if (!row || row.tagName !== 'TR') return false;
      if (columnCount > 0 && row.children.length !== columnCount) return false;
    }
    return true;
  }

  function renderEmployees() {
    var body = byId('onecEmployeesBody');
    if (state.employeesRendering) return;
    state.employeesRendering = true;
    try {
      if (body) {
        var data = state.bindings;
        var items = (data && data.items) || [];
        var rows = [];
        if (!items.length) {
          rows.push(el('tr', null, [el('td', { colspan: '5', className: 'text-muted', text: t('no_employees', 'Нет сотрудников по выбранному фильтру.') })]));
          var pagerEmpty = byId('onecEmployeesPager');
          if (pagerEmpty) pagerEmpty.textContent = '';
        } else {
          items.forEach(function (item) { rows.push(buildEmployeeRow(item, true)); });
          if (!tableBodyHasRows({ children: rows }, 5, items.length)) {
            rows = [el('tr', null, [el('td', { colspan: '5', className: 'text-danger', text: t('employees_render_failed', 'Не удалось построить таблицу сотрудников. Нажмите «Обновить».') })])];
          }
          var pager = byId('onecEmployeesPager');
          clear(pager);
          var total = data.total || 0;
          var pages = Math.max(1, Math.ceil(total / (data.limit || 25)));
          pager.appendChild(el('span', { className: 'small text-muted', text: t('page_info', 'Страница {page} из {pages} · всего {total}', { page: data.page, pages: pages, total: total }) }));
          if (data.page > 1) {
            var prev = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('prev', 'Назад') });
            prev.addEventListener('click', function () { state.employeePage = data.page - 1; loadBindings(); });
            pager.appendChild(prev);
          }
          if (data.page < pages) {
            var next = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('next', 'Далее') });
            next.addEventListener('click', function () { state.employeePage = data.page + 1; loadBindings(); });
            pager.appendChild(next);
          }
        }
        replaceTableBody(body, rows);
        var selectAll = byId('onecEmployeesSelectAll');
        if (selectAll) selectAll.checked = false;
      }
      renderWizardEmployees();
      if (state.config && typeof renderWizard === 'function') renderWizard();
    } finally {
      state.employeesRendering = false;
    }
  }

  function ensureEmployeesTable() {
    if (!state.bindings || state.employeesRendering) return;
    var body = byId('onecEmployeesBody');
    if (!body) return;
    var items = state.bindings.items || [];
    var expected = items.length ? items.length : 1;
    var columns = items.length ? 5 : 1;
    if (!tableBodyHasRows(body, columns, expected)) renderEmployees();
  }

  function watchEmployeesTable() {
    var wrap = document.querySelector('#onecEmployeesSection .onec-table-wrap');
    if (!wrap || wrap.getAttribute('data-onec-table-watch') === '1' || typeof MutationObserver !== 'function') return;
    wrap.setAttribute('data-onec-table-watch', '1');
    var scheduled = false;
    var observer = new MutationObserver(function () {
      if (scheduled || state.employeesRendering) return;
      scheduled = true;
      window.setTimeout(function () {
        scheduled = false;
        ensureEmployeesTable();
      }, 0);
    });
    observer.observe(wrap, { childList: true, subtree: true });
  }


  function renderWizardEmployees() {
    var body = byId('onecWzEmployeesBody');
    if (!body) return;
    var data = state.bindings;
    var rows = [];
    if (!data || !data.items || !data.items.length) {
      rows.push(el('tr', null, [el('td', { colspan: '4', className: 'text-muted', text: t('no_employees', 'Нет сотрудников по выбранному фильтру.') })]));
      replaceTableBody(body, rows);
      var emptyPager = byId('onecWzEmployeesPager');
      if (emptyPager) emptyPager.textContent = '';
      return;
    }
    data.items.forEach(function (item) { rows.push(buildEmployeeRow(item, false)); });
    replaceTableBody(body, rows);
    var pager = byId('onecWzEmployeesPager');
    if (pager) {
      clear(pager);
      var total = data.total || 0;
      var pages = Math.max(1, Math.ceil(total / (data.limit || 25)));
      pager.appendChild(el('span', { className: 'small text-muted', text: t('page_info', 'Страница {page} из {pages} · всего {total}', { page: data.page || 1, pages: pages, total: total }) }));
      if ((data.page || 1) > 1) {
        var prev = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('prev', 'Назад') });
        prev.addEventListener('click', function () { state.employeePage = data.page - 1; loadBindings(); });
        pager.appendChild(prev);
      }
      if ((data.page || 1) < pages) {
        var next = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('next', 'Далее') });
        next.addEventListener('click', function () { state.employeePage = data.page + 1; loadBindings(); });
        pager.appendChild(next);
      }
    }
  }


  function reloadAfterMutation() {
    resetTestSelection();
    return Promise.all([loadConfig(), loadBindings(), loadHealth(), loadRecipients()]).then(function () { renderWizard(); });
  }

  function bindEmployeeLabel(item) {
    return (item && (item.display_name || item.login || item.user_public_id)) || '';
  }
  function bindNote(message, kind) {
    setNote('onecBindNote', message || '', kind);
  }
  function renderBindEmployee() {
    var box = byId('onecBindEmployee');
    if (!box) return;
    clear(box);
    var item = state.bindDialog ? state.bindDialog.item : null;
    if (!item) return;
    box.appendChild(el('strong', { text: item.display_name || item.login || item.user_public_id }));
    var parts = [];
    if (item.login) parts.push(item.login);
    if (item.user_public_id) parts.push(item.user_public_id);
    if (parts.length) box.appendChild(el('div', { className: 'small text-muted', text: parts.join(' · ') }));
    box.appendChild(el('div', { className: 'small text-muted', text: t('bind_employee_side', 'Сотрудник CRM, который будет получать уведомления и создавать задачи из чата.') }));
  }
  function renderBindSummary(rows) {
    var box = byId('onecBindSummary');
    clear(box);
    (rows || []).forEach(function (row) {
      var cls = 'onec-summary-row' + (row.kind ? ' ' + row.kind : '');
      box.appendChild(el('div', { className: cls }, [
        el('span', { className: 'text-muted', text: row.label }),
        el('strong', { text: row.value })
      ]));
    });
  }
  function renderBindCandidate(candidate, boxId, confirmId, titleKey) {
    boxId = boxId || 'onecBindCandidate';
    confirmId = confirmId || 'onecBindCandidateConfirm';
    titleKey = titleKey || 'bind_candidate_title';
    var box = byId(boxId);
    if (!box) return;
    clear(box);
    if (!candidate || !candidate.connect_user_id) {
      box.hidden = true;
      return;
    }
    box.hidden = false;
    box.appendChild(el('div', { className: 'fw-semibold', text: t(titleKey, titleKey === 'bind_list_selected_title' ? 'Выбран пользователь 1С-Коннект:' : 'Найдено совпадение в 1С-Коннект:') }));
    box.appendChild(el('div', { text: t('bind_candidate_name', 'Имя: {name}', { name: candidate.display_name || candidate.login || candidate.connect_user_id }) }));
    if (candidate.login) box.appendChild(el('div', { text: t('bind_candidate_login', 'Логин: {login}', { login: candidate.login }) }));
    if (candidate.email) box.appendChild(el('div', { text: t('bind_candidate_email', 'Email: {email}', { email: candidate.email }) }));
    box.appendChild(el('div', { className: 'onec-mono', text: t('bind_candidate_uuid', 'UUID: {uuid}', { uuid: candidate.connect_user_id }) }));
    var confirm = el('button', { type: 'button', className: 'btn btn-sm crm-btn-primary', id: confirmId, text: t('bind_check_button', 'Проверить и привязать') });
    confirm.addEventListener('click', function () { submitBind(candidate.connect_user_id, candidate, confirm); });
    box.appendChild(el('div', { className: 'onec-actions' }, [confirm]));
  }
  function setBindSelectMessage(message) {
    var select = byId('onecBindUserSelect');
    if (!select) return;
    clear(select);
    select.appendChild(el('option', { value: '', text: message || '' }));
    select.disabled = true;
  }
  function loadBindCandidates() {
    var dialog = state.bindDialog;
    if (!dialog || !meta.canManage || dialog.candidatesLoading) return;
    dialog.candidatesLoading = true;
    dialog.candidates = [];
    var reload = byId('onecBindUsersReload');
    if (reload) reload.disabled = true;
    setBindSelectMessage(t('bind_list_loading', 'Загружаю пользователей 1С-Коннект…'));
    renderBindCandidate(null, 'onecBindListCandidate', 'onecBindListConfirm', 'bind_list_selected_title');
    api('bindings/candidates', { method: 'GET' })
      .then(function (response) {
        if (state.bindDialog !== dialog) return;
        var data = response.data || {};
        var items = Array.isArray(data.items) ? data.items : [];
        dialog.candidates = items;
        var select = byId('onecBindUserSelect');
        if (!select) return;
        if (data.result !== 'ok') {
          setBindSelectMessage(t('bind_list_unavailable', 'Список пользователей недоступен для этого подключения. Укажите UUID вручную.'));
          return;
        }
        var occupied = data.occupied || [];
        if (!items.length && !occupied.length) {
          setBindSelectMessage(t('bind_list_empty', 'В линии 1С-Коннект нет доступных пользователей для привязки. Укажите UUID вручную.'));
          return;
        }
        clear(select);
        select.appendChild(el('option', { value: '', text: items.length ? t('bind_list_placeholder', 'Выберите пользователя из списка') : t('occupied_only', 'Все пользователи уже привязаны. Откройте список для просмотра.') }));
        items.forEach(function (item) {
          var label = item.display_name || item.login || item.connect_user_id;
          var extra = [];
          if (item.login && item.login !== label) extra.push(item.login);
          if (item.email) extra.push(item.email);
          if (extra.length) label += ' — ' + extra.join(' · ');
          select.appendChild(el('option', { value: item.connect_user_id, text: label }));
        });
        occupied.forEach(function (entry) {
          var owner = entry.employee || '—';
          var status = entry.active ? t('state_active', 'Активна') : t('state_paused', 'Приостановлена');
          var option = el('option', { text: entry.display_name + ' → ' + owner + ' (' + status + ')', value: '' });
          option.disabled = true;
          select.appendChild(option);
        });
        if (!items.length && occupied.length) bindNote(t('occupied_help', 'Даже приостановленная привязка занимает пользователя. Найдите сотрудника в таблице и измените его привязку.'), 'warn');
        select.disabled = false;
      })
      .catch(function () {
        if (state.bindDialog !== dialog) return;
        dialog.candidates = [];
        setBindSelectMessage(t('bind_list_unavailable', 'Список пользователей недоступен для этого подключения. Укажите UUID вручную.'));
      })
      .finally(function () {
        if (state.bindDialog === dialog) {
          dialog.candidatesLoading = false;
          var reloadNow = byId('onecBindUsersReload');
          if (reloadNow) reloadNow.disabled = !meta.canManage;
        }
      });
  }
  function bindListChanged() {
    var dialog = state.bindDialog;
    if (!dialog) return;
    var select = byId('onecBindUserSelect');
    var value = select ? String(select.value || '') : '';
    var uuid = byId('onecBindUuid');
    if (uuid) uuid.value = '';
    dialog.suggestionCandidateId = '';
    dialog.suggestionRequestId = '';
    if (!value) {
      dialog.candidate = null;
      renderBindCandidate(null, 'onecBindListCandidate', 'onecBindListConfirm', 'bind_list_selected_title');
      return;
    }
    var candidate = null;
    (dialog.candidates || []).forEach(function (item) {
      if (String(item.connect_user_id || '') === value) candidate = item;
    });
    if (!candidate) return;
    dialog.candidate = candidate;
    renderBindCandidate(null);
    renderBindCandidate(candidate, 'onecBindListCandidate', 'onecBindListConfirm', 'bind_list_selected_title');
    bindNote(t('bind_candidate_ready', 'Совпадение найдено. Сверьте данные и нажмите «Проверить и привязать».'), 'ok');
  }
  function showBindLookup(show) {
    var lookup = byId('onecBindLookup');
    var result = byId('onecBindResult');
    if (lookup) lookup.hidden = !show;
    if (result) result.hidden = show;
  }
  function openBindDialog(item, candidate) {
    if (!meta.canManage || !item) return;
    var dialog = byId('onecBindModal');
    if (!dialog) return;
    state.bindLastFocus = document.activeElement;
    state.bindDialog = {
      item: item, binding: item.binding || null, candidate: candidate || null,
      suggestionCandidateId: candidate ? String(candidate.connect_user_id || '') : '',
      suggestionRequestId: candidate ? String(candidate.suggestion_request_id || '') : '',
      candidates: [], candidatesLoading: false
    };
    renderBindEmployee();
    bindNote('');
    renderBindCandidate(null);
    renderBindCandidate(null, 'onecBindListCandidate', 'onecBindListConfirm', 'bind_list_selected_title');
    setBindSelectMessage(t('bind_list_loading', 'Загружаю пользователей 1С-Коннект…'));
    var uuidInput = byId('onecBindUuid');
    if (uuidInput) uuidInput.value = '';
    showBindLookup(true);
    ['onecBindActivate', 'onecBindRetry', 'onecBindDone'].forEach(function (id) { var b = byId(id); if (b) b.hidden = true; });
    var binding = state.bindDialog.binding;
    if (binding && binding.verified_at && !candidate) {
      renderBindSummary([
        { label: t('bind_crm_employee', 'Сотрудник CRM'), value: bindEmployeeLabel(item) },
        { label: t('bind_1c_user', 'Пользователь 1С-Коннект'), value: binding.connect_user_id }
      ]);
      bindNote(t('replace_help', 'Выберите нового пользователя. Прежняя привязка сохранится до успешной проверки.'), '');
    } else if (candidate && candidate.connect_user_id) {
      renderBindCandidate(candidate);
      if (binding) bindNote(t('bind_replace_hint', 'Текущая приостановленная привязка будет заменена на новую пару после проверки.'), '');
      else bindNote(t('bind_candidate_ready', 'Совпадение найдено. Сверьте данные и нажмите «Проверить и привязать».'), '');
    } else if (binding) {
      bindNote(t('bind_unverified_existing', 'Текущая привязка не подтверждена 1С-Коннект. Найдите пользователя по email или укажите UUID заново.'), 'warn');
    }
    dialog.hidden = false;
    document.body.classList.add('onec-modal-open');
    var lookup = byId('onecBindLookup');
    if (lookup && !lookup.hidden) loadBindCandidates();
    var focusTarget = candidate && candidate.connect_user_id ? byId('onecBindCandidateConfirm') : byId('onecBindUserSelect');
    if (focusTarget && typeof focusTarget.focus === 'function') setTimeout(function () { focusTarget.focus(); }, 30);
  }
  function closeBindDialog() {
    var dialog = byId('onecBindModal');
    if (!dialog || dialog.hidden) return;
    dialog.hidden = true;
    document.body.classList.remove('onec-modal-open');
    state.bindDialog = null;
    if (state.bindLastFocus && typeof state.bindLastFocus.focus === 'function') {
      try { state.bindLastFocus.focus(); } catch (error) {}
    }
    state.bindLastFocus = null;
  }
  function bindSuggest() {
    var dialog = state.bindDialog;
    if (!dialog || !dialog.item) return;
    var button = byId('onecBindSuggest');
    if (button) button.disabled = true;
    dialog.candidate = null;
    dialog.suggestionCandidateId = '';
    dialog.suggestionRequestId = '';
    var listSelect = byId('onecBindUserSelect');
    if (listSelect) listSelect.value = '';
    renderBindCandidate(null);
    renderBindCandidate(null, 'onecBindListCandidate', 'onecBindListConfirm', 'bind_list_selected_title');
    bindNote(t('bind_looking', 'Ищу пользователя 1С-Коннект по email…'), '');
    api('bindings/suggest', { method: 'POST', body: { user_public_id: dialog.item.user_public_id, revision: state.config ? state.config.revision : 0, request_id: uuid() } })
      .then(function (response) {
        var data = response.data || {};
        if (data.result === 'match' && data.candidate && data.candidate.connect_user_id) {
          dialog.candidate = data.candidate;
          dialog.suggestionCandidateId = String(data.candidate.connect_user_id || '');
          dialog.suggestionRequestId = String(data.suggestion_request_id || '');
          renderBindCandidate(data.candidate);
          bindNote(t('bind_candidate_ready', 'Совпадение найдено. Сверьте данные и нажмите «Проверить и привязать».'), 'ok');
        } else if (data.result === 'none') {
          bindNote(t('bind_find_none', 'Совпадений нет. Возможно, email не указан или не подтверждён в 1С-Коннект. Укажите UUID вручную.'), 'warn');
          var u1 = byId('onecBindUuid'); if (u1) u1.focus();
        } else if (data.result === 'ambiguous') {
          bindNote(t('bind_find_ambiguous', 'Найдено несколько совпадений. Укажите UUID вручную, чтобы выбрать нужного сотрудника.'), 'warn');
          var u2 = byId('onecBindUuid'); if (u2) u2.focus();
        } else {
          bindNote(t('bind_find_manual', 'Автоматически проверить не удалось: email отсутствует, не подтверждён или неоднозначен. Укажите UUID вручную.'), 'warn');
          var u3 = byId('onecBindUuid'); if (u3) u3.focus();
        }
      })
      .catch(function (error) { bindNote(errorMessage(error), 'error'); })
      .finally(function () { if (button) button.disabled = !meta.canManage; });
  }
  function bindManualSubmit() {
    var input = byId('onecBindUuid');
    var value = String((input && input.value) || '').trim();
    if (!value) {
      bindNote(t('bind_uuid_required', 'Укажите UUID пользователя 1С-Коннект.'), 'error');
      if (input) input.focus();
      return;
    }
    if (!/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-5][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$/.test(value)) {
      bindNote(t('bind_uuid_format', 'Укажите UUID в формате xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx.'), 'error');
      if (input) input.focus();
      return;
    }
    submitBind(value, null, byId('onecBindManualSubmit'));
  }
  function submitBind(connectId, candidate, button) {
    var dialog = state.bindDialog;
    if (!dialog || !dialog.item) return;
    var existing = dialog.binding;
    if (existing && (existing.verified_at || existing.active)) {
      if (String(existing.connect_user_id).toLowerCase() === String(connectId).toLowerCase()) {
        bindNote(t('same_person', 'Это текущий пользователь. Выберите другого.'), 'warn');
        return;
      }
      if (!window.confirm(t('replace_confirm', 'Изменить привязку сотрудника {employee} на {user}? Ожидающие сообщения будут отменены, личный проект сброшен. После проверки активируйте новую привязку.', {
        employee: bindEmployeeLabel(dialog.item), user: ((candidate && candidate.display_name) || '') + ' ' + connectId
      }))) return;
    }
    if (button) button.disabled = true;
    bindNote(t('bind_checking', 'Проверяю и сохраняю привязку…'), '');
    var request;
    if (existing && existing.public_id) {
      request = api('bindings/' + encodeURIComponent(existing.public_id), { method: 'PATCH', body: {
        connect_user_id: connectId,
        active: false,
        revision: existing.revision,
        request_id: uuid()
      } });
    } else {
      var bindBody = {
        user_public_id: dialog.item.user_public_id,
        connect_user_id: connectId,
        request_id: uuid()
      };
      if (dialog.suggestionRequestId && dialog.suggestionCandidateId === String(connectId)) {
        bindBody.suggestion_request_id = dialog.suggestionRequestId;
      }
      request = api('bindings', { method: 'POST', body: bindBody });
    }
    request.then(function (response) {
      var data = response.data || {};
      var binding = data.binding || {};
      dialog.binding = binding;
      dialog.item.binding = binding;
      dialog.candidate = candidate || dialog.candidate || null;
      delete state.bindingSuggestions[dialog.item.user_public_id];
      var verified = typeof data.verified === 'boolean' ? data.verified : !!binding.verified_at;
      showBindLookup(false);
      var rows = [
        { label: t('bind_crm_employee', 'Сотрудник CRM'), value: bindEmployeeLabel(dialog.item) },
        { label: t('bind_1c_user', 'Пользователь 1С-Коннект'), value: (candidate && (candidate.display_name || candidate.login)) ? ((candidate.display_name || candidate.login) + (candidate.login ? ' (' + candidate.login + ')' : '')) : binding.connect_user_id },
        { label: t('bind_uuid', 'UUID'), value: binding.connect_user_id },
        { label: t('bind_check_status', 'Проверка личности'), value: verified ? t('bind_verified', 'Личность подтверждена') : t('bind_unverified', 'Личность не подтверждена'), kind: verified ? 'is-verified' : 'is-unverified' }
      ];
      renderBindSummary(rows);
      var activate = byId('onecBindActivate');
      var retry = byId('onecBindRetry');
      var done = byId('onecBindDone');
      if (verified) {
        if (activate) activate.hidden = !!binding.active;
        if (retry) { retry.hidden = !!binding.active; retry.textContent = t('bind_replace_uuid', 'Изменить сотрудника'); }
        if (done) done.hidden = !binding.active;
        bindNote(binding.active
          ? t('bind_active_done', 'Привязка активна. Сотрудник будет получать уведомления и сможет создавать задачи из чата.')
          : t('bind_verified_ready', 'Проверка пройдена. Уведомления и команды адресата будут связаны с профилем «{name}». Нажмите «Активировать привязку».', { name: bindEmployeeLabel(dialog.item) })
            + (state.config && state.config.menu && state.config.menu.subscription_state === 'active'
              ? ' ' + t('bind_active_menu_note', 'Меню подключено: этот сотрудник сможет создавать задачи из чата от своего имени.')
              : ''), 'ok');
      } else {
        if (activate) activate.hidden = true;
        if (done) done.hidden = true;
        if (retry) { retry.hidden = false; retry.textContent = t('bind_retry_button', 'Повторить или изменить UUID'); }
        bindNote(t('bind_unverified_hint', '1С-Коннект не подтвердил принадлежность сотрудника к линии. Проверьте, что UUID относится к пользователю именно этой линии, и повторите поиск или укажите UUID заново. Задача не будет создана и уведомления не включатся, пока личность не подтверждена.'), 'warn');
      }
      reloadAfterMutation();
    }).catch(function (error) {
      showBindLookup(true);
      bindNote(errorMessage(error), 'error');
    }).finally(function () {
      if (button) button.disabled = !meta.canManage;
    });
  }
  function confirmMenuActivation() {
    if (state.config && state.config.menu && state.config.menu.subscription_state === 'active') {
      return window.confirm(t('bind_activate_menu_confirm', 'Меню в чате подключено. Активация привязки позволит этому сотруднику создавать задачи в CRM от своего имени через чат 1С-Коннект. Продолжить?'));
    }
    return true;
  }

  function bindActivate() {
    var dialog = state.bindDialog;
    if (!dialog || !dialog.binding) return;
    if (!confirmMenuActivation()) return;
    var button = byId('onecBindActivate');
    if (button) button.disabled = true;
    bindNote(t('bind_activating', 'Активирую привязку…'), '');
    api('bindings/' + encodeURIComponent(dialog.binding.public_id), { method: 'PATCH', body: { active: true, revision: dialog.binding.revision, request_id: uuid() } })
      .then(function (response) {
        var binding = (response.data && response.data.binding) || dialog.binding;
        dialog.binding = binding;
        dialog.item.binding = binding;
        renderBindSummary([
          { label: t('bind_crm_employee', 'Сотрудник CRM'), value: bindEmployeeLabel(dialog.item) },
          { label: t('bind_1c_user', 'Пользователь 1С-Коннект'), value: binding.connect_user_id },
          { label: t('col_state', 'Состояние'), value: t('state_active', 'Активна'), kind: 'is-verified' }
        ]);
        if (button) button.hidden = true;
        var retry = byId('onecBindRetry'); if (retry) retry.hidden = true;
        var done = byId('onecBindDone'); if (done) done.hidden = false;
        bindNote(t('bind_active_done', 'Привязка активна. Сотрудник будет получать уведомления и сможет создавать задачи из чата.'), 'ok');
        setEmployeeNote(t('binding_activated', 'Привязка активирована.'), 'ok');
        reloadAfterMutation();
      })
      .catch(function (error) { bindNote(errorMessage(error), 'error'); })
      .finally(function () { if (button) button.disabled = !meta.canManage; });
  }
  function bindRetry() {
    var dialog = state.bindDialog;
    if (!dialog) return;
    dialog.candidate = null;
    dialog.suggestionCandidateId = '';
    dialog.suggestionRequestId = '';
    renderBindCandidate(null);
    renderBindCandidate(null, 'onecBindListCandidate', 'onecBindListConfirm', 'bind_list_selected_title');
    showBindLookup(true);
    var act = byId('onecBindActivate'); if (act) act.hidden = true;
    var done = byId('onecBindDone'); if (done) done.hidden = true;
    var retry = byId('onecBindRetry'); if (retry) retry.hidden = true;
    var uuidInput = byId('onecBindUuid'); if (uuidInput) uuidInput.value = '';
    bindNote(dialog.binding && dialog.binding.public_id
      ? t('bind_replace_hint', 'Текущая приостановленная привязка будет заменена на новую пару после проверки.')
      : '', '');
    loadBindCandidates();
  }

  function selectedUnboundEmployees() {
    return Object.keys(state.employeeSelected).map(function (id) { return state.employeeSelected[id]; }).filter(function (item) {
      return item && !item.binding;
    });
  }
  function suggestSelected() {
    if (!meta.canManage || state.suggestQueue.length) return;
    var emailLookup = state.config && state.config.capabilities && state.config.capabilities.email_lookup;
    if (!emailLookup) { setEmployeeNote(t('suggest_off_hint', 'Поиск по email недоступен: способ авторизации справочного API не подтверждён на реальной линии.'), 'warn'); return; }
    var items = selectedUnboundEmployees().slice(0, 25);
    if (!items.length) { setEmployeeNote(t('suggest_select_first', 'Отметьте сотрудников без привязки (не более 25 за запуск).'), 'error'); return; }
    if (!window.confirm(t('suggest_selected_confirm', 'CRM передаст email выбранных сотрудников ({count}) настроенному серверу 1С-Коннект для поиска совпадений. Продолжить?', { count: items.length }))) return;
    state.suggestStop = false;
    state.suggestQueue = items.slice();
    var stopButton = byId('onecSuggestStop');
    if (stopButton) stopButton.hidden = false;
    var original = items.slice();
    var index = 0;
    var results = { match: 0, none: 0, ambiguous: 0, failed: 0 };
    function next() {
      if (state.suggestStop || index >= original.length) {
        state.suggestQueue = [];
        if (stopButton) stopButton.hidden = true;
        setNote('onecEmployeesNote', state.suggestStop
          ? t('suggest_stopped', 'Поиск остановлен. Проверено: {done} из {total}.', { done: index, total: original.length })
          : t('suggest_done', 'Поиск завершён: совпадений {match}, нет совпадений {none}, неоднозначно {ambiguous}, не удалось {failed}.', results), state.suggestStop ? 'warn' : 'ok');
        renderEmployees();
        return;
      }
      var item = original[index];
      index++;
      setNote('onecEmployeesNote', t('suggest_progress', 'Проверяю {done} из {total}: {name}…', { done: index, total: original.length, name: item.display_name || item.login }), '');
      api('bindings/suggest', { method: 'POST', body: { user_public_id: item.user_public_id, revision: state.config ? state.config.revision : 0, request_id: uuid() } })
        .then(function (response) {
          var data = response.data || {};
          if (data.result === 'match' && data.candidate && data.candidate.connect_user_id) {
            results.match++;
            state.bindingSuggestions[item.user_public_id] = Object.assign({}, data.candidate, {
              suggestion_request_id: data.suggestion_request_id || '',
              config_revision: data.config_revision
            });
          } else if (data.result === 'none') { results.none++; }
          else if (data.result === 'ambiguous') { results.ambiguous++; }
          else { results.failed++; }
          next();
        })
        .catch(function (error) {
          var msg = errorMessage(error);
          var code = String((error && error.data && (error.data.meta && error.data.meta.reason || error.data.code)) || '').toLowerCase();
          if (String(error && error.status) === '429' || code === 'rate_limited') {
            state.suggestStop = true;
          }
          results.failed++;
          setEmployeeNote(msg, 'error');
          next();
        });
    }
    next();
  }
  function stopSuggest() {
    state.suggestStop = true;
    var button = byId('onecSuggestStop');
    if (button) button.hidden = true;
  }

  function toggleBinding(item, binding, active, button) {
    if (active && !confirmMenuActivation()) return;
    button.disabled = true;
    api('bindings/' + encodeURIComponent(binding.public_id), { method: 'PATCH', body: { active: active, revision: binding.revision, request_id: uuid() } })
      .then(function () {
        setEmployeeNote(active ? t('binding_activated', 'Привязка активирована.') : t('binding_paused', 'Привязка приостановлена.'), 'ok');
        return reloadAfterMutation();
      })
      .catch(function (error) { setEmployeeNote(errorMessage(error), 'error'); })
      .finally(function () { button.disabled = false; });
  }

  function deleteBinding(item, binding, button) {
    if (!window.confirm(t('delete_binding_confirm', 'Удалить привязку {name}? Ожидающие уведомления будут отменены, задачи сохранятся.', {name: item.display_name || item.login}))) return;
    button.disabled = true;
    api('bindings/' + encodeURIComponent(binding.public_id), { method: 'DELETE', body: { revision: binding.revision, request_id: uuid() } })
      .then(function () { setEmployeeNote(t('binding_deleted', 'Привязка удалена.'), 'ok'); return reloadAfterMutation(); })
      .catch(function (error) { setEmployeeNote(errorMessage(error), 'error'); })
      .finally(function () { button.disabled = false; });
  }

  function nextActionLabel(code) {
    var map = {
      check_connection: t('action_check_connection', 'Проверить подключение'),
      verify_binding: t('action_verify_binding', 'Привязать сотрудника'),
      confirm_test: t('action_confirm_test', 'Подтвердить тестовый ответ'),
      check_subscription: t('action_check_subscription', 'Проверить подписку меню'),
      check_cron: t('action_check_cron', 'Проверить cron'),
      reconcile: t('action_reconcile', 'Сверить неопределённые доставки'),
      none: t('action_none', 'Действий не требуется')
    };
    return map[code] || t('action_unknown', 'Проверьте диагностику и журнал');
  }

  function errorCodeLabel(code) {
    var map = {
      not_configured: t('error_not_configured', 'Подключение не настроено'),
      uncertain_delivery: t('error_uncertain', 'Есть неопределённая доставка'),
      worker_stale: t('error_worker_stale', 'Очередь давно не обрабатывалась'),
      worker_missing: t('error_worker_missing', 'Фоновый цикл ещё не запускался'),
      cron_failed: t('error_cron_failed', 'Фоновый цикл завершился с ошибкой'),
      notify_failed: t('error_notify_failed', 'Есть недоставленные уведомления'),
      subscription_test_reply_missing: t('error_test_reply_missing', 'Подтвердите тестовый ответ «1» в чате'),
      subscription_registering: t('error_subscription_registering', 'Подписка ожидает подтверждения'),
      file_download_profile_unverified: t('error_file_profile', 'Файловый профиль не подтверждён'),
      file_import_disabled: t('error_file_disabled', 'Приём файлов выключен')
    };
    return code ? (map[code] || t('error_unknown', 'Есть ошибка, подробности в журнале')) : '—';
  }

  function installationUrl() {
    var path = location.pathname.replace(/\/web(?:\/index\.php)?\/?$/i, '').replace(/\/index\.php$/i, '').replace(/\/$/, '');
    if (location.protocol !== 'https:' || location.port || !/^[a-z0-9.-]+\.[a-z][a-z0-9-]*$/i.test(location.hostname)
        || /\.local$/i.test(location.hostname) || !/^(?:\/[a-z0-9._-]+)*$/i.test(path)) return '';
    return location.origin + path;
  }

  function saveInstallationUrl(url, previous) {
    if (state.savingAddress) return;
    var question = url ? t('url_confirm', 'Подтвердите адрес CRM для этой организации: {url}. Он будет использоваться в ссылках и для входящих сообщений. Продолжайте, только если адрес доступен извне.', {url: url})
      : t('url_clear_confirm', 'Убрать адрес? Уведомления продолжат приходить без ссылок. Для меню понадобится снова подтвердить адрес.');
    if (!window.confirm(question)) return;
    state.savingAddress = true;
    function notice(message, kind) {
      ['onecWizardAddress', 'onecConnectionAddress', 'onecMenuAddress'].forEach(function (id) {
        setNote(id + 'Note', message, kind);
      });
    }
    api('public-url', { method: 'PUT', body: { url: url, previous: previous, confirmed: true, request_id: uuid() } })
      .then(function () {
        return Promise.all([loadHealth(), api('menu')]).then(function (results) {
          var menu = results[1].data;
          if (state.config && state.config.menu) state.config.menu.callback_url = menu.callback_url;
          if (byId('onecCallbackUrl')) byId('onecCallbackUrl').value = menu.callback_url || '';
          refreshPreview();
          notice(t('url_saved', 'Настройка адреса сохранена.'), 'ok');
        });
      })
      .catch(function (error) { notice(errorMessage(error), 'error'); })
      .finally(function () { state.savingAddress = false; });
  }

  function cronStatus(data) {
    if (data.cron_status === 'ok') return t('cron_ok', 'Автоматическая обработка работает');
    return errorCodeLabel(data.cron_status === 'error' ? 'cron_failed' : (data.cron_status === 'stale' ? 'worker_stale' : 'worker_missing'));
  }

  function renderAddresses(data) {
    var saved = data.public_url || '';
    var proposed = installationUrl();
    var locked = data.public_url_locked;
    ['onecWizardAddress', 'onecConnectionAddress', 'onecMenuAddress'].forEach(function (id) {
      var box = byId(id);
      if (!box) return;
      clear(box);
      if (id === 'onecMenuAddress' && saved) return;
      var panel = el('div', {className: 'onec-wizard-callout ' + (saved ? 'is-ok' : 'is-warn')});
      panel.style.overflowWrap = 'anywhere';
      panel.appendChild(el('strong', { text: t('url_title', 'Публичный адрес CRM') }));
      if (saved) panel.appendChild(el('div', {text: saved}));
      if (locked) panel.appendChild(el('div', {className: 'small', text: t('url_locked', 'Адрес задан в настройках сервера (CRM_PUBLIC_URL).')}));
      if (!saved) panel.appendChild(el('div', {text: t('url_missing', 'Уведомления придут без ссылок. Для меню и ссылок подтвердите публичный адрес CRM.')}));
      if (!locked && data.can_manage_url) {
        if (proposed && proposed !== saved) {
          panel.appendChild(el('div', {text: proposed}));
          var use = el('button', { type: 'button', className: 'btn btn-sm crm-btn-primary mt-2', text: t('url_use', 'Подтвердить адрес CRM') });
          use.addEventListener('click', function () { saveInstallationUrl(proposed, saved); });
          panel.appendChild(use);
        } else if (!proposed) {
          panel.appendChild(el('div', {text: t('url_https', 'Откройте CRM по публичному адресу HTTPS с доменным именем или задайте CRM_PUBLIC_URL в api/.env.')}));
        }
        if (saved) {
          var remove = el('button', {type: 'button', className: 'btn btn-sm crm-btn-secondary mt-2', text: t('url_clear', 'Убрать адрес')});
          remove.addEventListener('click', function () { saveInstallationUrl('', saved); });
          panel.appendChild(remove);
        }
      } else if (!saved) panel.appendChild(el('div', {text: t('url_root', 'Попросите суперпользователя открыть CRM по публичному HTTPS-адресу и подтвердить его на вкладке «Подключение».')}));
      box.appendChild(panel);
      box.appendChild(el('div', {id: id + 'Note', role: 'status'}));
      if (id === 'onecWizardAddress' && data.cron_status !== 'ok') {
        var diag = el('button', {type: 'button', className: 'btn btn-sm crm-btn-secondary mb-2 text-wrap', text: cronStatus(data) + ' · ' + t('diagnostics', 'Диагностика')});
        diag.addEventListener('click', function () { activateMainTab('onecTabDiagnostics'); });
        box.appendChild(diag);
      }
    });
    var advice = byId('onecCronAdvice');
    if (advice) {
      advice.className = 'onec-wizard-callout is-warn';
      advice.hidden = data.cron_status === 'ok';
      advice.textContent = t('cron_help', 'В планировщике хостинга настройте запрос GET каждую минуту к {url}. В заголовке X-Cron-Key передайте значение CRON_SECRET_KEY из api/.env. Не публикуйте ключ. Через две минуты обновите диагностику. Ручной запуск обрабатывает текущие сообщения и не заменяет расписание.', {url: (proposed || saved || 'https://crm.example.com') + '/web/cron.php'});
      advice.style.overflowWrap = 'anywhere';
    }
  }

  function suppressionSummary(reasons) {
    var labels = {
      data_error: t('cancel_data', 'Не удалось сформировать сообщение'),
      expired_24h: t('cancel_age', 'Прошло более суток'),
      preference_disabled: t('cancel_prefs', 'Личные настройки'),
      policy_disabled: t('cancel_policy', 'Настройки уведомлений'),
      routing_changed: t('cancel_route', 'Изменилось подключение'),
      connection_unverified: t('cancel_unverified', 'Подключение не проверено'),
      binding_revoked: t('cancel_binding', 'Привязка отключена или изменена'),
      assignment_changed: t('cancel_assignment', 'Сменился исполнитель'),
      task_inaccessible: t('cancel_access', 'Нет доступа к задаче или проекту'),
      role_changed: t('cancel_role', 'Изменилась роль'),
      template_changed: t('cancel_template', 'Изменился шаблон'),
      status_changed: t('cancel_status', 'Изменился статус'),
      task_archived: t('cancel_archive', 'Объект в архиве'),
      user_inactive: t('cancel_user', 'Сотрудник неактивен'),
      comment_missing: t('cancel_comment', 'Комментарий удалён'),
      project_reopened: t('cancel_reopened', 'Проект переоткрыт')
    };
    labels.binding_changed = labels.binding_revoked;
    labels.assignee_changed = labels.assignment_changed;
    labels.project_inaccessible = labels.task_inaccessible;
    labels.project_archived = labels.task_archived;
    return Object.keys(reasons).map(function (key) {
      return (labels[key] || t('cancel_other', 'Другая причина, см. журнал')) + ' — ' + Number(reasons[key]);
    }).join(' · ') || '—';
  }

  function renderHealth() {
    var data = state.health;
    var list = byId('onecDiagList');
    if (!list) return;
    clear(list);
    if (!data) { list.appendChild(el('dt', { text: '—' })); list.appendChild(el('dd', { text: t('no_data', 'Нет данных') })); return; }
    renderAddresses(data);
    var cats = (data.notifications && data.notifications.categories) || {};
    var inbox = data.inbox || {};
    var files = data.files || {};
    var rows = [
      [t('diag_connection', 'Подключение'), data.verified ? t('diag_verified', 'проверено') : t('diag_unchecked', 'не проверено')],
      [t('diag_active_bindings', 'Активных привязок'), data.notifications ? data.notifications.active_bindings : 0],
      [t('diag_notifications', 'Уведомления'), data.notifications && data.notifications.enabled ? t('diag_on', 'включены') : t('diag_off', 'выключены')],
      [t('diag_last_test', 'Последний подтверждённый тест'), (data.notifications && data.notifications.last_test_confirmed_at) || '—'],
      [t('diag_menu', 'Меню'), menuStateLabel(data.menu && data.menu.state)],
      [t('diag_subscription_handler', 'Обработчик подписки'), data.menu && data.menu.handler_configured ? t('diag_handler_on', 'зарегистрирован') : t('diag_handler_off', 'не зарегистрирован')],
      [t('diag_categories', 'Счётчики уведомлений'), t('diag_categories_value', 'задачи: {tasks}, комментарии: {comments}, проекты: {projects}', { tasks: cats.tasks || 0, comments: cats.comments || 0, projects: cats.projects || 0 })],
      [t('diag_pending', 'В очереди'), data.pending_count || 0],
      [t('diag_oldest_pending', 'Старейшее в очереди'), (data.notifications && data.notifications.oldest_pending_at) || '—'],
      [t('diag_uncertain', 'Неопределённые'), data.uncertain_count || 0],
      [t('diag_errors', 'Ошибки'), data.failed_count || 0],
      [t('diag_inbox', 'Входящие сообщения'), t('diag_inbox_value', 'принято: {received}, обработано: {applied}, отклонено: {rejected}, конфликт: {conflict}', { received: inbox.received || 0, applied: inbox.applied || 0, rejected: inbox.rejected || 0, conflict: inbox.conflict || 0 })],
      [t('diag_last_check', 'Последняя проверка'), data.last_checked_at || '—'],
      [t('diag_last_inbound', 'Последний вход'), data.last_inbound_at || '—'],
      [t('diag_last_reply', 'Последний ответ в чат'), data.last_chat_reply_at || '—'],
      [t('url_title', 'Публичный адрес CRM'), data.public_url || t('url_missing_short', 'Не задан. Сообщения без ссылок.')],
      [t('diag_events_pending', 'События CRM до обработки'), data.pending_events || 0],
      [t('diag_cancelled', 'Отменённые уведомления'), data.suppressed_count || 0],
      [t('diag_cancel_reasons', 'Причины отмены'), suppressionSummary(data.suppressed_reasons || {})],
      [t('diag_cron', 'Автоматическая обработка (cron)'), cronStatus(data)],
      [t('diag_auto_time', 'Последний цикл cron (UTC)'), data.last_worker_at || '—'],
      [t('diag_manual_time', 'Ручной запуск (UTC)'), data.last_manual_at || '—'],
      [t('diag_files', 'Файлы'), files.enabled ? t('diag_on_files', 'включены') : (t('diag_off_files', 'недоступны') + (files.reason ? ' · ' + errorCodeLabel(files.reason) : ''))],
      [t('diag_last_error', 'Последняя ошибка'), errorCodeLabel(data.last_error_code)],
      [t('diag_next_action', 'Следующее действие'), nextActionLabel(data.next_action)]
    ];
    rows.forEach(function (row) {
      list.appendChild(el('dt', { text: row[0] }));
      list.appendChild(el('dd', { text: text(row[1]) }));
    });
    chip('onecChipFiles', t('chip_files_prefix', 'Файлы: ') + (files.enabled ? t('diag_on_files', 'включены') : t('diag_off_files', 'недоступны')), files.enabled ? 'ok' : 'muted');
    var needsAttention = !!((data.failed_count || 0) > 0 || (data.uncertain_count || 0) > 0 || (data.next_action && data.next_action !== 'none'));
    if (needsAttention) {
      chip('onecChipConnection', t('chip_attention', 'Требует внимания'), 'warn');
    } else if (state.config) {
      var ok = !!state.config.verified_at;
      chip('onecChipConnection', ok ? t('chip_conn_ok', 'Подключение проверено') : t('chip_conn_unchecked', 'Подключение не проверено'), ok ? 'ok' : 'warn');
    }
    if (state.config && state.config.menu) renderSubscription(state.config.menu);
    if (state.prefs) renderPreferences();
  }


  function renderPreferences() {
    var data = state.prefs;
    if (!data || !data.channel) return;
    var channel = data.channel;
    byId('onecMatrixReason').textContent = channel.available ? '' : t('matrix_unavailable', 'Обратитесь к администратору для привязки профиля 1С-Коннект.');
    var rows = channel.rows || [];
    document.querySelectorAll('#onecMatrixRows input[data-category]').forEach(function (input) {
      var row = rows.filter(function (r) { return r.category === input.dataset.category; })[0];
      input.checked = row ? !!row.enabled : true;
      input.disabled = !channel.available;
    });
    byId('onecSaveMatrix').disabled = !meta.canManage || !channel.available || !state.sectionDirty.personal;
    renderPersonalSummary();
  }
  function renderPersonalSummary() {
    var box = byId('onecPersonalSummary');
    if (!box) return;
    clear(box);
    var config = state.config || {};
    var channel = (state.prefs && state.prefs.channel) || {};
    var rows = channel.rows || [];
    var lines = [
      [t('summary_binding', 'Привязка'), channel.available ? t('state_active', 'Активна') : (channel.reason === 'binding_paused' ? t('state_paused', 'Приостановлена') : t('state_unbound', 'Без привязки'))],
      [t('category_tasks', 'Задачи'), (rows.filter(function (r) { return r.category === 'tasks'; })[0] || {}).enabled === false ? t('step_off', 'выключено') : t('step_on', 'включено')],
      [t('category_comments', 'Комментарии'), (rows.filter(function (r) { return r.category === 'comments'; })[0] || {}).enabled === false ? t('step_off', 'выключено') : t('step_on', 'включено')],
      [t('category_projects', 'Проекты'), (rows.filter(function (r) { return r.category === 'projects'; })[0] || {}).enabled === false ? t('step_off', 'выключено') : t('step_on', 'включено')],
      [t('summary_commands', 'Команды чата'), config.menu && config.menu.commands ? [config.menu.commands.new && config.menu.commands.new.enabled ? '1 · ' + t('cmd_new', 'Задача') : '', config.menu.commands.finish && config.menu.commands.finish.enabled ? '2 · ' + t('cmd_finish', 'Работа') : ''].filter(Boolean).join(', ') || t('step_off', 'выключено') : '—'],
      [t('summary_menu_state', 'Меню в чате'), config.menu ? menuStateLabel(config.menu.subscription_state) : '—']
    ];
    var pp = state.personalProjects;
    if (pp && pp.data) {
      var ppChoice = pp.data.choice === 'project' ? (pp.data.project_public_id || '—') : (pp.data.choice === 'none' ? t('project_none', 'Без проекта') : t('choice_inherit', 'Спрашивать в чате'));
      lines.push([t('summary_personal_project', 'Личный проект ({mode})', { mode: pp.mode === 'finish' ? t('cmd_finish', 'Работа') : t('cmd_new', 'Задача') }), ppChoice]);
    }
    lines.forEach(function (row) {
      box.appendChild(el('div', { className: 'onec-summary-row' }, [
        el('span', { className: 'text-muted', text: row[0] }),
        el('strong', { text: row[1] })
      ]));
    });
  }
  function personalModeEnabled(mode) {
    var cfg = state.config || {};
    var commands = cfg.menu && cfg.menu.commands;
    return !!(commands && commands[mode] && commands[mode].project && commands[mode].project.mode === 'personal');
  }
  function loadPersonalProject(mode) {
    var selectedMode = mode || state.personalProjectMode || 'new';
    state.personalProjectMode = selectedMode;
    if (byId('onecPersonalProjectMode')) byId('onecPersonalProjectMode').value = selectedMode;
    if (!personalModeEnabled(selectedMode)) {
      state.personalProjects = { mode: selectedMode, data: null, error: t('personal_project_mode_disabled', 'Личный проект доступен только для команды, настроенной на личный проект сотрудника.'), disabled: true };
      renderPersonalProject();
      return Promise.resolve();
    }
    return api('me/projects', { query: { mode: selectedMode, limit: 50, q: '' } }).then(function (response) {
      state.personalProjects = { mode: selectedMode, data: response.data || {}, error: '' };
      renderPersonalProject();
    }).catch(function (error) {
      state.personalProjects = { mode: selectedMode, data: null, error: errorMessage(error) };
      renderPersonalProject();
    });
  }
  function renderPersonalProject() {
    var pp = state.personalProjects;
    var noteId = 'onecPersonalProjectNote';
    var choice = byId('onecPersonalProjectChoice');
    var select = byId('onecPersonalProjectSelect');
    var selectWrap = byId('onecPersonalProjectSelectWrap');
    var save = byId('onecSavePersonalProject');
    if (!choice || !select) return;
    if (!pp || !pp.data) {
      if (selectWrap) selectWrap.hidden = true;
      choice.disabled = true; select.disabled = true;
      setNote(noteId, pp && pp.error ? pp.error : '', pp && pp.error ? 'warn' : '');
      if (save) save.disabled = true;
      renderPersonalSummary();
      return;
    }
    choice.disabled = false; select.disabled = false;
    var data = pp.data;
    choice.value = ['inherit', 'none', 'project'].indexOf(data.choice) !== -1 ? data.choice : 'inherit';
    clear(select);
    (data.items || []).forEach(function (item) {
      select.appendChild(optionNode(item.public_id, (item.title || item.public_id) + ' · ' + item.public_id, item.public_id === data.project_public_id));
    });
    if (data.project_public_id && !Array.prototype.some.call(select.options, function (o) { return o.value === data.project_public_id; })) {
      select.appendChild(optionNode(data.project_public_id, data.project_public_id, true));
    }
    selectWrap.hidden = choice.value !== 'project';
    if (choice.value === 'project' && data.project_public_id) select.value = data.project_public_id;
    if (save) save.disabled = !meta.canManage || !state.sectionDirty.project;
    setNote(noteId, t('personal_project_hint_ready', 'Личный выбор действует только для выбранной команды; отсутствие выбора означает вопрос в чате.'), '');
    renderPersonalSummary();
  }
  function savePersonalProject() {
    if (!state.personalProjects || !state.personalProjects.data) return;
    var mode = state.personalProjectMode || 'new';
    var choice = byId('onecPersonalProjectChoice').value;
    var body = { request_id: uuid(), revision: state.personalProjects.data.revision || 0, mode: mode, choice: choice };
    if (choice === 'project') {
      var projectId = byId('onecPersonalProjectSelect').value;
      if (!projectId) { setNote('onecPersonalProjectNote', t('personal_project_select_required', 'Выберите доступный проект.'), 'error'); return; }
      body.project_public_id = projectId;
    }
    var saveButton = byId('onecSavePersonalProject');
    if (state.busy || (saveButton && saveButton.disabled)) return;
    state.busy = true;
    api('me/projects', { method: 'PUT', body: body }).then(function (response) {
      state.busy = false;
      state.personalProjects = { mode: mode, data: response.data || {}, error: '' };
      markSection('project', false);
      renderPersonalProject();
      setNote('onecPersonalProjectNote', t('personal_project_saved', 'Личный проект сохранён.'), 'ok');
    }).catch(function (error) {
      setNote('onecPersonalProjectNote', errorMessage(error), 'error');
      loadPersonalProject(mode);
    });
  }
  function loadPreferences() {
    return api('me/preferences').then(function (response) {
      state.prefs = response.data || {};
      renderPreferences();
    }).catch(function (error) {
      setNote('onecMatrixNote', errorMessage(error), 'error');
    });
  }

  function loadHealth() {
    return api('health').then(function (response) {
      state.health = response.data || {};
      renderHealth();
      chip('onecChipNotifications', state.health.notifications && state.health.notifications.enabled ? t('chip_notif_on', 'Уведомления включены') : t('chip_notif_off', 'Уведомления выключены'), state.health.notifications && state.health.notifications.enabled ? 'ok' : 'muted');
      chip('onecChipMenu', t('chip_menu_prefix', 'Меню: ') + menuStateLabel(state.health.menu && state.health.menu.state), state.health.menu && state.health.menu.state === 'active' ? 'ok' : 'muted');
      renderWizard();
      return state.health;
    }).catch(function (error) {
      setNote('onecDiagNote', errorMessage(error), 'error');
    });
  }

  function renderPreview(samples) {
    var box = byId('onecPreviewBox');
    if (!box) return;
    box.textContent = (samples || []).map(function (sample) {
      return '• ' + sample.text;
    }).join('\n\n') || '—';
  }
  function loadConfig() {
    return api('config').then(function (response) {
      var keepEdits = !!state.sectionDirty.config;
      state.config = response.data || {};
      if (!keepEdits) renderConfig();
      updateSaveButtons();
      return state.config;
    }).catch(function (error) {
      setNote('onecConfigNote', errorMessage(error), 'error');
      throw error;
    });
  }
  function loadBindings() {
    var query = { q: state.employeeQ, state: state.employeeState, page: state.employeePage, limit: 25 };
    var generation = state.bindingsGeneration = (state.bindingsGeneration || 0) + 1;
    return api('bindings', { query: query }).then(function (response) {
      if (generation !== state.bindingsGeneration) return state.bindings;
      state.bindings = response.data || {};
      renderEmployees();
      return state.bindings;
    }).catch(function (error) {
      if (generation !== state.bindingsGeneration) return state.bindings;
      setNote('onecEmployeesNote', errorMessage(error), 'error');
      throw error;
    });
  }

  function syncEventGroup() {
    var group = byId('onecEventUpdate');
    if (!group) return;
    var assign = byId('onecEventAssign').checked;
    var status = byId('onecEventStatus').checked;
    var fields = byId('onecEventFields').checked;
    var count = (assign ? 1 : 0) + (status ? 1 : 0) + (fields ? 1 : 0);
    group.checked = count === 3;
    group.indeterminate = count > 0 && count < 3;
  }
  function syncSkipSelf() {
    var master = byId('onecSkipOwn');
    if (!master) return;
    var values = [byId('onecSkipSelfCreate').checked, byId('onecSkipSelfAssign').checked, byId('onecSkipSelfChange').checked];
    var count = values.filter(Boolean).length;
    master.checked = count === 3;
    master.indeterminate = count > 0 && count < 3;
  }

  function menuCommandDefaults(mode) {
    return {
      enabled: true,
      project: { mode: 'none', id: null, allowed_ids: null, allow_none: true },
      assignee: { mode: 'self', id: null },
      status: { default_code: mode === 'finish' ? 'done' : 'new', by_project: [] },
      priority: 'normal',
      text: { mode: 'first_line', fixed_title: '' },
      review: false,
      time_mode: 'off',
      collecting_seconds: 120
    };
  }
  function mergeCommand(base, incoming) {
    var out = JSON.parse(JSON.stringify(base || {}));
    if (!incoming || typeof incoming !== 'object') return out;
    Object.keys(incoming).forEach(function (key) {
      var value = incoming[key];
      if (value && typeof value === 'object' && !Array.isArray(value) && out[key] && typeof out[key] === 'object' && !Array.isArray(out[key])) {
        out[key] = Object.assign({}, out[key], value);
      } else {
        out[key] = value;
      }
    });
    return out;
  }
  function optionNode(value, label, selected) {
    var opt = el('option', { value: value, text: label });
    if (selected) opt.selected = true;
    return opt;
  }
  function makeSelect(id, options, value, disabled, onChange) {
    var select = el('select', { className: 'form-select', id: id });
    select.disabled = !!disabled;
    options.forEach(function (opt) { select.appendChild(optionNode(String(opt[0]), String(opt[1]), String(opt[0]) === String(value))); });
    if (!options.some(function (opt) { return String(opt[0]) === String(value); })) {
      select.appendChild(optionNode(String(value === null || value === undefined ? '' : value), String(value === null || value === undefined ? '' : value), true));
    }
    if (onChange) {
      select.addEventListener('change', function () { onChange(select.value); });
    }
    return select;
  }
  function makeCheckbox(id, label, checked, disabled, onChange) {
    var box = el('input', { className: 'form-check-input', type: 'checkbox', id: id });
    box.checked = !!checked;
    box.disabled = !!disabled;
    if (onChange) box.addEventListener('change', function () { onChange(box.checked); });
    return { box: box, label: el('label', { className: 'form-check', for: id }, [box, el('span', { text: label })]) };
  }
  function menuField(parent, labelText, control, hint, wide) {
    var wrap = el('div', { className: 'onec-field' + (wide ? ' onec-field-wide' : '') });
    if (control && control.id) wrap.appendChild(el('label', { className: 'form-label', for: control.id, text: labelText }));
    else wrap.appendChild(el('div', { className: 'form-label', text: labelText }));
    wrap.appendChild(control);
    if (hint) wrap.appendChild(el('div', { className: 'form-text', text: hint }));
    parent.appendChild(wrap);
    return wrap;
  }
  function projectOptionsList(currentId) {
    var items = (state.menuOptions.project || []).map(function (p) {
      return [p.public_id, (p.title || p.public_id) + (p.task_key_prefix ? ' · ' + p.task_key_prefix : '')];
    });
    if (currentId && !items.some(function (it) { return String(it[0]) === String(currentId); })) {
      items.push([currentId, currentId]);
    }
    return items;
  }
  var STATUS_NAME_KEYS = {
    new: ['status_name_new', 'Новая'],
    todo: ['status_name_todo', 'К выполнению'],
    in_progress: ['status_name_in_progress', 'В работе'],
    review: ['status_name_review', 'На проверке'],
    blocked: ['status_name_blocked', 'Заблокирована'],
    on_hold: ['status_name_on_hold', 'На паузе'],
    done: ['status_name_done', 'Завершена'],
    completed: ['status_name_completed', 'Завершена'],
    closed: ['status_name_closed', 'Закрыта'],
    canceled: ['status_name_canceled', 'Отменена'],
    cancelled: ['status_name_cancelled', 'Отменена'],
    archived: ['status_name_archived', 'В архиве']
  };
  function localizedStatusName(code, title) {
    var normalized = String(code || '').toLowerCase();
    var def = STATUS_NAME_KEYS[normalized];
    var fallback = def ? t(def[0], def[1]) : '';
    var value = String(title || '').trim();
    if (!value || value.toLowerCase() === normalized) return fallback || value || normalized;
    return value;
  }
  function findStatusOption(code) {
    var normalized = String(code || '').toLowerCase();
    return (state.menuOptions.status || []).filter(function (st) {
      return String(st.code || '').toLowerCase() === normalized;
    })[0] || null;
  }
  function statusOptionsList(currentCode, finishOnly) {
    var items = (state.menuOptions.status || []).filter(function (st) {
      return !finishOnly || st.is_success;
    }).map(function (st) {
      return [st.code, localizedStatusName(st.code, st.title)];
    });
    if (currentCode && !items.some(function (it) { return String(it[0]) === String(currentCode); })) {
      items.push([currentCode, localizedStatusName(currentCode, '')]);
    }
    return items;
  }
  function assigneeOptionsList(currentId) {
    var items = (state.menuOptions.assignee || []).map(function (u) {
      return [u.public_id, (u.title || u.login || u.public_id) + (u.login ? ' · ' + u.login : '')];
    });
    if (currentId && !items.some(function (it) { return String(it[0]) === String(currentId); })) {
      items.push([currentId, currentId]);
    }
    return items;
  }

  function renderMenuCommand(mode, rawCmd, menu) {
    var baseId = mode === 'new' ? 'onecMenuNewFields' : 'onecMenuFinishFields';
    var advId = mode === 'new' ? 'onecMenuNewAdvanced' : 'onecMenuFinishAdvanced';
    var basics = byId(baseId), adv = byId(advId);
    if (!basics || !adv) return;
    clear(basics); clear(adv);
    var cmd = mergeCommand(menuCommandDefaults(mode), rawCmd || {});
    var disabled = !meta.canManage;
    var prefix = 'onecMenu_' + mode + '_';
    var basicGrid = el('div', { className: 'onec-grid' });
    basics.appendChild(basicGrid);

    var projectHints = {
      none: t('hint_project_none', 'Проект не нужен — подходит для простых задач и поручений.'),
      personal: t('hint_project_personal', 'Каждый сотрудник заранее выбирает проект в разделе «Личные настройки». Если проект не выбран, бот спросит его в чате.'),
      ask: t('hint_project_ask', 'Бот покажет до 5 доступных проектов и попросит выбрать код. Список можно ограничить в дополнительных параметрах.'),
      fixed: t('hint_project_fixed', 'Все записи этой команды будут создаваться в одном выбранном проекте. Сотруднику всё равно нужен доступ к этому проекту.')
    };
    var fixedWrap = null;
    var projectModeHint = el('div', { className: 'form-text', id: prefix + 'projectModeHint' });
    var projectMode = makeSelect(prefix + 'projectMode', [
      ['none', t('project_none', 'Без проекта')],
      ['personal', t('project_personal', 'Личный проект сотрудника')],
      ['ask', t('project_ask', 'Спросить в чате')],
      ['fixed', t('project_fixed', 'Один проект')]
    ], cmd.project.mode || 'none', disabled, function () {
      var value = byId(prefix + 'projectMode').value;
      if (fixedWrap) fixedWrap.hidden = value !== 'fixed';
      projectModeHint.textContent = projectHints[value] || projectHints.none;
      refreshMenuPreview();
    });
    var projectModeWrap = menuField(basicGrid, mode === 'finish' ? t('menu_project_label_finish', 'Проект для новой работы') : t('menu_project_label_new', 'Проект для новой задачи'), projectMode);
    projectModeWrap.appendChild(projectModeHint);
    projectModeHint.textContent = projectHints[cmd.project.mode || 'none'] || projectHints.none;

    var initialProjectId = cmd.project.project_public_id || cmd.project.id || '';
    var fixedProject = makeSelect(prefix + 'fixedProject', projectOptionsList(initialProjectId), initialProjectId, disabled, refreshMenuPreview);
    fixedWrap = menuField(basicGrid, t('project_fixed_select', 'Проект для команды'), fixedProject);
    fixedWrap.hidden = (cmd.project.mode || 'none') !== 'fixed';

    var statusHintNode = el('div', { className: 'form-text', id: prefix + 'statusHint' });
    function updateStatusHint() {
      var code = byId(prefix + 'status') ? byId(prefix + 'status').value : '';
      var st = findStatusOption(code);
      var name = localizedStatusName(code, st && st.title);
      var codeNote = code ? t('status_code_note', 'Внутренний код статуса в CRM: {code} (используется только для сверки).', { code: code }) : '';
      statusHintNode.textContent = mode === 'finish'
        ? t('hint_status_finish_selected', 'Работа сразу попадёт в статус «{name}» — CRM считает его успешным завершением. {code}', { name: name, code: codeNote })
        : t('hint_status_new_selected', 'Новая задача получит статус «{name}» из справочника статусов вашей CRM. {code}', { name: name, code: codeNote });
    }
    var statusSel = makeSelect(prefix + 'status', statusOptionsList(cmd.status.default_code, mode === 'finish'),
      cmd.status.default_code || (mode === 'finish' ? 'done' : 'new'), disabled, function () { updateStatusHint(); refreshMenuPreview(); });
    var statusWrap = menuField(basicGrid, mode === 'finish' ? t('menu_status_label_finish', 'Статус выполненной работы') : t('menu_status_label_new', 'Статус новой задачи'), statusSel);
    statusWrap.appendChild(statusHintNode);
    updateStatusHint();

    var reviewCtl = makeCheckbox(prefix + 'review', t('review_checkbox', 'Подтверждать перед созданием'), !!cmd.review, disabled, refreshMenuPreview);
    var reviewWrap = el('div', { className: 'onec-field' }, [reviewCtl.label]);
    reviewWrap.appendChild(el('div', { className: 'form-text', text: t('hint_review', 'Если включено, бот покажет сводку с одноразовым кодом и создаст запись только после подтверждения. Для назначения другому сотруднику и учёта времени подтверждение включается автоматически.') }));
    basicGrid.appendChild(reviewWrap);

    if (mode === 'finish') {
      var timeSel = makeSelect(prefix + 'timeMode', [
        ['off', t('time_off', 'Не спрашивать')],
        ['optional', t('time_optional', 'Спросить, можно без времени')],
        ['required', t('time_required', 'Обязательно')]
      ], cmd.time_mode || 'off', disabled, refreshMenuPreview);
      menuField(basicGrid, t('menu_time_label', 'Спрашивать время выполнения'), timeSel,
        t('hint_time_mode', 'Для «Работы»: «Не спрашивать» — время не учитывается; «Спросить» — можно ответить «Без времени»; «Обязательно» — без минут запись не создастся. Учитывается время отправителя и влияет на отчёты и расчёты CRM.'));
    }

    var advGrid = el('div', { className: 'onec-grid' });
    adv.appendChild(el('h4', { className: 'h6 onec-advanced-title', text: (mode === 'new' ? '1 · ' + t('cmd_new', 'Задача') : '2 · ' + t('cmd_finish', 'Работа')) + ' — ' + t('advanced', 'Дополнительные параметры') }));
    adv.appendChild(advGrid);

    var allowNone = makeCheckbox(prefix + 'allowNone', t('project_allow_none', 'Разрешать «Без проекта» при выборе в чате'), cmd.project.allow_none !== false, disabled, refreshMenuPreview);
    var allowNoneWrap = el('div', { className: 'onec-field' }, [allowNone.label]);
    allowNoneWrap.appendChild(el('div', { className: 'form-text', text: t('hint_allow_none', 'Действует, когда проект выбирается в чате или задан личный проект сотрудника.') }));
    advGrid.appendChild(allowNoneWrap);
    var restrict = makeCheckbox(prefix + 'restrictProjects', t('project_restrict', 'Ограничить доступные проекты'), Array.isArray(cmd.project.allowed_ids), disabled, function () {
      if (allowedWrap) allowedWrap.hidden = !byId(prefix + 'restrictProjects').checked;
      refreshMenuPreview();
    });
    var restrictWrap = el('div', { className: 'onec-field' }, [restrict.label]);
    restrictWrap.appendChild(el('div', { className: 'form-text', text: t('hint_restrict_projects', 'Если включить, сотрудник сможет выбрать только отмеченные проекты. Если выключить — бот покажет все проекты, доступные этому сотруднику.') }));
    advGrid.appendChild(restrictWrap);
    var allowedWrap = el('div', { className: 'onec-field onec-field-wide' });
    allowedWrap.appendChild(el('div', { className: 'form-label', text: t('project_allowed', 'Доступные проекты для выбора в чате') }));
    var allowedList = el('div', { className: 'onec-check-list' });
    var selectedAllowed = Array.isArray(cmd.project.allowed_ids) ? cmd.project.allowed_ids : [];
    (state.menuOptions.project || []).forEach(function (p) {
      var cb = el('input', { className: 'form-check-input', type: 'checkbox' });
      cb.dataset.onecAllowedProject = p.public_id;
      cb.checked = selectedAllowed.indexOf(p.public_id) !== -1;
      cb.disabled = disabled;
      cb.addEventListener('change', refreshMenuPreview);
      allowedList.appendChild(el('label', { className: 'form-check' }, [cb, el('span', { text: (p.title || p.public_id) })]));
    });
    allowedWrap.appendChild(allowedList);
    allowedWrap.hidden = !Array.isArray(cmd.project.allowed_ids);
    advGrid.appendChild(allowedWrap);

    var assigneeFixedWrap = null;
    var assigneeMode = makeSelect(prefix + 'assigneeMode', [
      ['self', t('assignee_self', 'Отправитель')],
      ['ask', t('assignee_ask', 'Спросить в чате')],
      ['fixed', t('assignee_fixed', 'Фиксированный исполнитель')],
      ['unassigned', t('assignee_unassigned', 'Без назначения')]
    ], cmd.assignee.mode || 'self', disabled, function () {
      if (assigneeFixedWrap) assigneeFixedWrap.hidden = byId(prefix + 'assigneeMode').value !== 'fixed';
      refreshMenuPreview();
    });
    menuField(advGrid, t('menu_assignee_label', 'Исполнитель новой записи'), assigneeMode,
      t('hint_assignee', 'Автор задачи всегда отправитель. Здесь настраивается исполнитель: сам отправитель, выбранный сотрудник, вопрос в чате или запись без исполнителя.'));
    var initialAssigneeId = cmd.assignee.assignee_public_id || cmd.assignee.id || '';
    var assigneeFixed = makeSelect(prefix + 'assigneeId', assigneeOptionsList(initialAssigneeId), initialAssigneeId, disabled, refreshMenuPreview);
    assigneeFixedWrap = menuField(advGrid, t('assignee_fixed_select', 'Сотрудник для команды'), assigneeFixed, t('hint_assignee_fixed', 'Запись будет назначаться на этого сотрудника. Он должен быть активным сотрудником организации.'));
    assigneeFixedWrap.hidden = (cmd.assignee.mode || 'self') !== 'fixed';

    var priority = makeSelect(prefix + 'priority', [
      ['low', t('priority_low', 'Низкий')],
      ['normal', t('priority_normal', 'Обычный')],
      ['high', t('priority_high', 'Высокий')],
      ['urgent', t('priority_urgent', 'Срочный')]
    ], cmd.priority || 'normal', disabled, refreshMenuPreview);
    menuField(advGrid, t('menu_priority_label', 'Приоритет новой записи'), priority,
      t('hint_priority', 'Приоритет, который получит созданная задача в CRM. По умолчанию — «Обычный».'));

    var fixedTitleWrap = null;
    var textHintNode = el('div', { className: 'form-text' });
    var textHints = {
      first_line: t('hint_text_first_line', 'Первая строка сообщения станет заголовком, остальные строки — описанием.'),
      full: t('hint_text_full', 'Первая строка станет заголовком, а всё сообщение целиком попадёт в описание.'),
      separate: t('hint_text_separate', 'Бот сначала попросит заголовок одной строкой, затем описание (можно написать «Пропустить»).'),
      fixed_title: t('hint_text_fixed', 'Все записи получат указанный заголовок, а весь текст сообщения попадёт в описание.')
    };
    var textMode = makeSelect(prefix + 'textMode', [
      ['first_line', t('text_first_line', 'Первая строка — заголовок')],
      ['full', t('text_full', 'Заголовок из первой строки, описание целиком')],
      ['separate', t('text_separate', 'Сначала спросить заголовок')],
      ['fixed_title', t('text_fixed', 'Фиксированный заголовок')]
    ], (cmd.text && cmd.text.mode) || 'first_line', disabled, function () {
      var value = byId(prefix + 'textMode').value;
      if (fixedTitleWrap) fixedTitleWrap.hidden = value !== 'fixed_title';
      textHintNode.textContent = textHints[value] || textHints.first_line;
      refreshMenuPreview();
    });
    var textWrap = menuField(advGrid, mode === 'finish' ? t('text_mode_finish', 'Как разобрать текст «Работы»') : t('text_mode_new', 'Как разобрать текст «Задачи»'), textMode);
    textWrap.appendChild(textHintNode);
    textHintNode.textContent = textHints[(cmd.text && cmd.text.mode) || 'first_line'] || textHints.first_line;
    var fixedTitle = el('input', { className: 'form-control', id: prefix + 'fixedTitle', maxlength: '255' });
    fixedTitle.value = (cmd.text && cmd.text.fixed_title) || '';
    fixedTitle.disabled = disabled;
    fixedTitle.addEventListener('input', schedulePreviewRefresh);
    fixedTitleWrap = menuField(advGrid, t('fixed_title', 'Фиксированный заголовок'), fixedTitle);
    fixedTitleWrap.hidden = ((cmd.text && cmd.text.mode) || 'first_line') !== 'fixed_title';


    var overrideWrap = el('div', { className: 'onec-field onec-field-wide' });
    overrideWrap.appendChild(el('div', { className: 'form-label', text: t('status_by_project', 'Статусы для отдельных проектов') }));
    overrideWrap.appendChild(el('div', { className: 'form-text', text: t('hint_by_project', 'Если в каком-то проекте нужен другой статус, добавьте замену: выберите проект и статус. Для остальных проектов действует статус выше.') }));
    var overrideRows = el('div', { className: 'onec-overrides', id: prefix + 'byProject' });
    function addOverrideRow(projectId, code) {
      var row = el('div', { className: 'onec-override-row' });
      var pSel = makeSelect('', projectOptionsList(projectId), projectId || ((state.menuOptions.project || [])[0] || {}).public_id || '', disabled, refreshMenuPreview);
      pSel.classList.add('onec-override-project');
      var sSel = makeSelect('', statusOptionsList(code, mode === 'finish'), code || (mode === 'finish' ? 'done' : 'new'), disabled, refreshMenuPreview);
      sSel.classList.add('onec-override-status');
      var remove = el('button', { type: 'button', className: 'btn btn-sm crm-btn-danger', text: t('remove', 'Убрать') });
      remove.disabled = disabled;
      remove.addEventListener('click', function () { row.remove(); refreshMenuPreview(); });
      row.appendChild(pSel); row.appendChild(sSel); row.appendChild(remove);
      overrideRows.appendChild(row);
    }
    (Array.isArray(cmd.status.by_project) ? cmd.status.by_project : []).forEach(function (ov) {
      addOverrideRow(ov.project_public_id, ov.code);
    });
    var addOverride = el('button', { type: 'button', className: 'btn btn-sm crm-btn-secondary', text: t('add_override', 'Добавить замену статуса') });
    addOverride.disabled = disabled;
    addOverride.addEventListener('click', function () {
      var firstProject = ((state.menuOptions.project || [])[0] || {}).public_id || '';
      addOverrideRow(firstProject, mode === 'finish' ? 'done' : 'new');
      refreshMenuPreview();
    });
    overrideWrap.appendChild(overrideRows);
    overrideWrap.appendChild(addOverride);
    advGrid.appendChild(overrideWrap);
  }


  function renderMenu(menu) {
    if (!menu || !menu.commands) return;
    state.menuDetails = Object.assign({}, state.menuDetails || {}, menu);
    renderMenuCommand('new', menu.commands.new, menu);
    renderMenuCommand('finish', menu.commands.finish, menu);
    refreshMenuPreview();
  }

  function collectMenu() {
    var commands = {};
    ['new', 'finish'].forEach(function (mode) {
      var prefix = 'onecMenu_' + mode + '_';
      function val(name, fallback) { var node = byId(prefix + name); return node ? node.value : fallback; }
      function checked(name) { var node = byId(prefix + name); return !!(node && node.checked); }
      var modeEl = byId(mode === 'new' ? 'onecMenuNew' : 'onecMenuFinish');
      var projectMode = val('projectMode', 'none') || 'none';
      var fixedId = projectMode === 'fixed' ? (val('fixedProject', '') || null) : null;
      var allowed = null;
      if (checked('restrictProjects')) {
        allowed = [];
        document.querySelectorAll('#' + prefix + 'byProject');
        var list = byId(prefix + 'restrictProjects');
        var allowedWrap = list ? list.closest('.onec-field').nextElementSibling : null;
        if (allowedWrap) {
          allowedWrap.querySelectorAll('[data-onec-allowed-project]').forEach(function (box) {
            if (box.checked) allowed.push(box.dataset.onecAllowedProject);
          });
        }
      }
      var byProject = [];
      var rows = byId(prefix + 'byProject');
      if (rows) {
        rows.querySelectorAll('.onec-override-row').forEach(function (row) {
          var p = row.querySelector('.onec-override-project');
          var s = row.querySelector('.onec-override-status');
          if (p && s && p.value) byProject.push({ project_public_id: p.value, code: s.value });
        });
      }
      var assigneeMode = val('assigneeMode', 'self') || 'self';
      var textMode = val('textMode', 'first_line') || 'first_line';
      commands[mode] = {
        enabled: !!(modeEl && modeEl.checked),
        project: {
          mode: projectMode,
          id: fixedId,
          allowed_ids: allowed,
          allow_none: checked('allowNone')
        },
        assignee: {
          mode: assigneeMode,
          id: assigneeMode === 'fixed' ? (val('assigneeId', '') || null) : null
        },
        status: {
          default_code: val('status', mode === 'finish' ? 'done' : 'new'),
          by_project: byProject
        },
        priority: val('priority', 'normal') || 'normal',
        text: {
          mode: textMode,
          fixed_title: textMode === 'fixed_title' ? String(val('fixedTitle', '') || '').trim() : ''
        },
        review: checked('review'),
        time_mode: mode === 'finish' ? (val('timeMode', 'off') || 'off') : 'off'
      };
    });
    return commands;
  }

  function collectFiles() {
    var files = JSON.parse(JSON.stringify((state.config && state.config.menu && state.config.menu.files) || {}));
    files.enabled = !!(byId('onecFilesEnabled') && byId('onecFilesEnabled').checked);
    files.mode = byId('onecFilesMode') ? byId('onecFilesMode').value : 'compatible';
    files.types = [];
    if (files.mode === 'selected') {
      document.querySelectorAll('#onecFilesTypes [data-onec-file-type]').forEach(function (box) {
        if (box.checked) files.types.push(box.dataset.onecFileType);
      });
    }
    files.count = Math.max(1, Math.min(50, Number((byId('onecFilesCount') || {}).value || 10)));
    files.after_seconds = Math.max(0, Math.min(900, Number((byId('onecFilesWindow') || {}).value || 0)));
    var maxRaw = String((byId('onecFilesMaxMb') || {}).value || '').trim();
    files.max_bytes = maxRaw === '' ? null : Math.max(1, Math.round(Number(maxRaw) * 1048576));
    var totalRaw = String((byId('onecFilesTotalMb') || {}).value || '').trim();
    files.total_bytes = totalRaw === '' ? null : Math.max(1, Math.round(Number(totalRaw) * 1048576));
    return files;
  }

  function renderMenuFiles(menu) {
    if (!menu) return;
    var files = Object.assign({ enabled: false, mode: 'compatible', types: [], count: 10, after_seconds: 120, max_bytes: null, total_bytes: null }, menu.files || {});
    byId('onecFilesEnabled').checked = !!files.enabled;
    byId('onecFilesEnabled').disabled = !meta.canManage;
    byId('onecFilesMode').value = files.mode === 'selected' ? 'selected' : 'compatible';
    byId('onecFilesMode').disabled = !meta.canManage;
    byId('onecFilesCount').value = files.count || 10;
    byId('onecFilesWindow').value = files.after_seconds === undefined ? 120 : files.after_seconds;
    byId('onecFilesMaxMb').value = files.max_bytes ? Math.max(1, Math.round(Number(files.max_bytes) / 1048576)) : '';
    byId('onecFilesTotalMb').value = files.total_bytes ? Math.max(1, Math.round(Number(files.total_bytes) / 1048576)) : '';
    ['onecFilesCount', 'onecFilesWindow', 'onecFilesMaxMb', 'onecFilesTotalMb'].forEach(function (id) {
      if (byId(id)) byId(id).disabled = !meta.canManage;
    });
    var typeKeys = (menu.file_types || []).slice();
    if (!typeKeys.length) {
      typeKeys = (state.menuOptions.file_type || []).map(function (x) { return x.key; });
    }
    var typeBox = byId('onecFilesTypes');
    clear(typeBox);
    typeKeys.forEach(function (type) {
      var cb = el('input', { className: 'form-check-input', type: 'checkbox' });
      cb.dataset.onecFileType = type;
      cb.checked = (files.types || []).indexOf(type) !== -1;
      cb.disabled = !meta.canManage;
      cb.addEventListener('change', schedulePreviewRefresh);
      typeBox.appendChild(el('label', { className: 'form-check' }, [cb, el('span', { text: String(type).toUpperCase() })]));
    });
    var wrap = byId('onecFilesTypesWrap');
    wrap.hidden = byId('onecFilesMode').value !== 'selected';
    var limits = menu.effective_limits || {};
    var box = byId('onecFilesEffective');
    clear(box);
    if (limits.max_per_file_bytes) {
      box.appendChild(el('div', { className: 'small', text: t('files_effective_text', 'Действующие ограничения: до {count} файлов за попытку, не более {max} на файл, общий бюджет {total}, окно {window} с.', {
        count: limits.count,
        max: formatBytes(limits.max_per_file_bytes),
        total: formatBytes(limits.total_bytes),
        window: limits.after_seconds
      }) }));
      box.appendChild(el('div', { className: 'small text-muted', text: t('files_effective_hint', 'Итоговый предел на файл — минимум из настроек CRM, профиля и указанного значения. Файлы принимаются только при подтверждённом файловом профиле.') }));
    }
  }

  function subscriptionBindingState(menu) {
    var source = menu || (state.config && state.config.menu) || {};
    return source.subscription_state || 'disabled';
  }
  function sortedActiveBindings(recipients) {
    var items = [];
    if (recipients && typeof recipients.forEach === 'function') {
      recipients.forEach(function (item) { items.push(item); });
    }
    return items.sort(function (a, b) {
      var sa = String((a.binding && a.binding.active_since) || '');
      var sb = String((b.binding && b.binding.active_since) || '');
      if (sa !== sb) return sa < sb ? 1 : -1;
      return String(bindEmployeeLabel(a)).localeCompare(String(bindEmployeeLabel(b)));
    });
  }
  function syncSubscriptionBindingControl(menu) {
    var select = byId('onecSubscriptionBinding');
    if (!select) return;
    var stateName = subscriptionBindingState(menu);
    var hasOptions = Array.prototype.some.call(select.options, function (option) { return !!option.value; });
    var source = menu || (state.config && state.config.menu) || {};
    if (stateName === 'verifying' && source.verification_binding_public_id) {
      var found = false;
      Array.prototype.forEach.call(select.options, function (option) {
        if (option.value === source.verification_binding_public_id) found = true;
      });
      if (found) select.value = source.verification_binding_public_id;
    }
    select.disabled = !meta.canManage || !hasOptions || stateName !== 'disabled';
    var hint = byId('onecSubscriptionBindingHint');
    if (hint) {
      if (stateName === 'verifying' || stateName === 'registering') {
        hint.textContent = t('subscription_binding_verifying', 'Подписка ожидает подтверждения. Отправьте «1» в линию от сотрудника, выбранного для проверки. Если подтвердить должен другой сотрудник, нажмите «Отключить меню», выберите нужного и подключите снова.');
      } else if (stateName === 'active') {
        hint.textContent = t('subscription_binding_active_hint', 'Подписка активна. Чтобы сменить сотрудника для проверки, отключите меню и подключите его заново.');
      } else {
        hint.textContent = t('subscription_binding_hint', 'Сотрудник, который отправит «1» в линию для подтверждения подписки. По умолчанию выбран недавно активированный — можно выбрать другого.');
      }
    }
  }
  function renderSubscription(menu) {
    var summary = byId('onecSubscriptionSummary');
    if (!summary) return;
    clear(summary);
    var stateName = menu.subscription_state || 'disabled';
    var lines = [
      [t('menu_state_label', 'Состояние подписки'), menuStateLabel(stateName)],
      [t('menu_state_test_replied', 'Тестовый ответ получен'), menu.test_replied_at || '—'],
      [t('menu_state_deadline', 'Срок проверки'), menu.verification_deadline || '—']
    ];
    if (stateName === 'verifying' && menu.verification_binding_public_id && state.recipients) {
      var verificationItem = state.recipients.get(menu.verification_binding_public_id);
      if (verificationItem) {
        lines.push([t('menu_verification_binding', 'Ожидает ответа от'), bindEmployeeLabel(verificationItem)]);
      }
    }
    lines.forEach(function (row) {
      summary.appendChild(el('div', { className: 'onec-summary-row' }, [
        el('span', { className: 'text-muted', text: row[0] }),
        el('strong', { text: row[1] })
      ]));
    });
    syncSubscriptionBindingControl(menu);
    var bindingSelect = byId('onecSubscriptionBinding');
    var hasBindingOptions = !!(bindingSelect && Array.prototype.some.call(bindingSelect.options, function (option) { return !!option.value; }));
    var enable = byId('onecEnableSubscription');
    var confirm = byId('onecConfirmSubscription');
    var disable = byId('onecDisableSubscription');
    var rotate = byId('onecRotateSubscription');
    if (enable) enable.disabled = !meta.canManage || stateName !== 'disabled' || !bindingSelect || !hasBindingOptions;
    if (confirm) confirm.hidden = stateName !== 'verifying';
    if (disable) disable.disabled = !meta.canManage || stateName === 'disabled';
    if (rotate) rotate.disabled = !meta.canManage || stateName !== 'active';
    var inbound = byId('onecInboundInfo');
    if (inbound) {
      var health = state.health || {};
      inbound.textContent = t('inbound_info', 'Отправьте «1» в линию от привязанного сотрудника для проверки входящих. Последний вход: {inbound}; последний ответ в чат: {reply}.', {
        inbound: health.last_inbound_at || '—',
        reply: health.last_chat_reply_at || '—'
      });
    }
  }

  function renderMenuPreview() {
    var box = byId('onecMenuPreviewBox');
    if (!box) return;
    var commands;
    try { commands = collectMenu(); } catch (error) { box.textContent = '—'; return; }
    var newOn = commands.new.enabled, finishOn = commands.finish.enabled;
    var lines = [];
    var menuText = (newOn || finishOn)
      ? t('menu_preview_menu', 'Что хотите записать? Выберите пункт или отправьте 1 — Задача, 2 — Работа.')
      : t('menu_preview_disabled', 'Запись задач через чат отключена администратором.');
    lines.push(t('menu_preview_title', 'Ответ на «Меню»:'));
    lines.push(menuText);
    var buttons = [];
    if (newOn) buttons.push('[1 · ' + t('cmd_new', 'Задача') + ']');
    if (finishOn) buttons.push('[2 · ' + t('cmd_finish', 'Работа') + ']');
    if (buttons.length) lines.push(t('menu_preview_buttons', 'Кнопки: ') + buttons.join(' '));
    ['new', 'finish'].forEach(function (mode) {
      if (!commands[mode].enabled) return;
      var cmd = commands[mode];
      lines.push('');
      lines.push((mode === 'new' ? '1 · ' + t('cmd_new', 'Задача') : '2 · ' + t('cmd_finish', 'Работа')));
      if (cmd.project.mode === 'ask' || cmd.project.mode === 'personal') {
        lines.push(t('menu_preview_project_ask', 'Если проект не задан лично: «Выберите проект и отправьте его код» (коды П1… и 0 — Без проекта).'));
      } else if (cmd.project.mode === 'fixed') {
        lines.push(t('menu_preview_project_fixed', 'Проект: фиксированный ({id}).', { id: cmd.project.id || '—' }));
      }
      if (cmd.assignee.mode === 'ask') lines.push(t('menu_preview_assignee_ask', 'Затем: «Выберите исполнителя и отправьте его код».'));
      var previewStatus = findStatusOption(cmd.status.default_code);
      lines.push(t('menu_preview_status', 'Статус в CRM: {name}', { name: localizedStatusName(cmd.status.default_code, previewStatus && previewStatus.title) }));
      var prompt = mode === 'new'
        ? t('menu_wait_new', 'Напишите текст задачи. Можно приложить файл. Отмена — выйти')
        : t('menu_wait_finish', 'Напишите текст выполненной работы. Создам завершённую задачу');
      lines.push(t('menu_preview_prompt', 'Подсказка: ') + prompt);
      if (cmd.text.mode === 'separate') lines.push(t('menu_preview_separate', 'Затем: заголовок и описание отдельными сообщениями.'));
      if (cmd.text.mode === 'fixed_title') lines.push(t('menu_preview_fixed_title', 'Заголовок: «{title}».', { title: cmd.text.fixed_title || '—' }));
      if (cmd.text.mode === 'full') lines.push(t('menu_preview_full', 'Заголовок — первая строка, описание — весь текст.'));
      if (mode === 'finish' && cmd.time_mode !== 'off') {
        lines.push(cmd.time_mode === 'required'
          ? t('menu_preview_time_required', 'Затем: обязательный вопрос о времени (1–1440 мин).')
          : t('menu_preview_time_optional', 'Затем: вопрос о времени с кнопкой «Без времени».'));
      }
      if (cmd.review) lines.push(t('menu_preview_review', 'Перед созданием показывается сводка с кодом подтверждения, кнопками «Создать», «Назад» и «Отмена».'));
      lines.push(t('menu_preview_result', 'Результат: ссылка на созданную задачу в CRM.'));
    });
    var files = collectFiles();
    if (files.enabled) {
      lines.push('');
      lines.push(t('menu_preview_files', 'Файлы: до {count} файлов, окно {window} с после создания, формат: {mode}.', {
        count: files.count, window: files.after_seconds, mode: files.mode === 'selected' ? files.types.join(', ') : t('files_mode_compatible', 'все совместимые')
      }));
    }
    box.textContent = lines.join('\n');
  }
  function refreshMenuPreview() {
    clearTimeout(previewTimer);
    previewTimer = setTimeout(renderMenuPreview, 120);
  }

  function loadMenuOptions() {
    if (!meta.menuAvailable) return Promise.resolve();
    var kinds = ['project', 'status', 'assignee', 'file_type'];
    return Promise.all(kinds.map(function (kind) {
      return api('menu/options', { query: { kind: kind, limit: 50 } }).then(function (response) {
        return { kind: kind, items: (response.data && response.data.items) || [] };
      }).catch(function () { return { kind: kind, items: [] }; });
    })).then(function (results) {
      results.forEach(function (res) { state.menuOptions[res.kind] = res.items; });
      if (state.config && state.config.menu) {
        renderMenu(state.config.menu);
        renderMenuFiles(state.config.menu);
      } else {
        refreshMenuPreview();
      }
    });
  }


  function refreshPreview() {
    if (!byId('onecPreviewBox')) return Promise.resolve();
    var notifications = collectNotifications('main');
    return api('notifications/preview', { method: 'POST', body: { format: notifications.format } })
      .then(function (response) { renderPreview(response.data && response.data.samples); })
      .catch(function (error) { byId('onecPreviewBox').textContent = errorMessage(error); });
  }


  function flagsFromDom() {
    var fieldsGroup = byId('onecEventFields') ? byId('onecEventFields').checked : false;
    var hasFields = false;
    document.querySelectorAll('#onecEventFieldList [data-onec-event-field]').forEach(function (box) {
      if (fieldsGroup && box.checked) hasFields = true;
    });
    var assign = byId('onecEventAssign') ? byId('onecEventAssign').checked : false;
    var status = byId('onecEventStatus') ? byId('onecEventStatus').checked : false;
    return {
      create: byId('onecEventCreate').checked,
      update: !!(assign || status || hasFields),
      comment: byId('onecEventComment').checked,
      skip_self: !!(byId('onecSkipSelfCreate').checked && byId('onecSkipSelfAssign').checked && byId('onecSkipSelfChange').checked)
    };
  }

  function checkDetailLabel(detail) {
    var map = {
      line_found: t('check_detail_line_found', 'линия найдена'),
      line_not_listed: t('check_detail_line_not_listed', 'линия не найдена среди доступных линии сервера'),
      line_id_mismatch: t('check_detail_line_mismatch', 'указанный UUID линии не совпадает с линиями сервера'),
      author_found: t('check_detail_author_found', 'специалист-бот найден'),
      author_not_found: t('check_detail_author_not_found', 'специалист-бот не найден на линии'),
      checked: t('check_detail_checked', 'проверено'),
      unauthorized: t('check_detail_unauthorized', 'неверный логин или пароль API'),
      timeout: t('check_detail_timeout', 'сервер не ответил вовремя'),
      rate_limited: t('check_detail_rate_limited', 'превышен лимит запросов, повторите позже'),
      transport_error: t('check_detail_transport_error', 'нет связи с сервером 1С-Коннект'),
      unexpected_response: t('check_detail_unexpected_response', 'сервер вернул неожиданный ответ'),
      capability_unavailable: t('check_detail_unsupported', 'действие не поддерживается выбранным профилем'),
      hook_unsupported: t('check_detail_unsupported', 'действие не поддерживается выбранным профилем'),
      no_competence: t('check_detail_no_competence', 'у специалиста-бота нет компетенции на выбранной линии')
    };
    if (map[detail]) return map[detail];
    if (/^http_\d+$/.test(String(detail || ''))) {
      return t('check_detail_http', 'сервер вернул ошибку {code}', { code: String(detail).replace('http_', 'HTTP ') });
    }
    return String(detail || '—');
  }

  function renderChecks(checks, listId) {
    var list = byId(listId);
    if (!list) return;
    clear(list);
    (checks || []).forEach(function (check) {
      list.appendChild(el('li', { className: 'onec-check-' + check.status, text: checkLabel(check.code) + ': ' + checkStatus(check.status) + ' — ' + checkDetailLabel(check.detail) }));
    });
  }

  function submitConfig(body, noteId, checksId, onOk) {
    var target = body && body.target === 'draft' ? 'draft' : 'current';
    setNote(noteId, t('config_saving', 'Сохраняю…'), '');
    return api('config', { method: 'PUT', body: body })
      .then(function (response) {
        state.config = response.data || state.config;
        markDirty(false);
        renderConfig();
        setNote(noteId,
          target === 'draft'
            ? t('draft_saved_checking', 'Черновик сохранён. Проверяю новое подключение…')
            : t('draft_saved_checking', 'Черновик сохранён. Проверяю соединение…'),
          'ok');
        var saveWarning = state.config && state.config.warning ? String(state.config.warning) : '';
        if (saveWarning) {
          setNote(noteId, saveWarning, 'warn');
        }
        var revision = target === 'draft' && state.config && state.config.draft
          ? state.config.draft.pending_revision
          : state.config.revision;
        return api('check', { method: 'POST', body: { revision: revision, target: target, request_id: uuid() } });
      })
      .then(function (response) {
        var data = response.data || {};
        var checkOk = data.ok !== false;
        renderChecks(data.checks || [], checksId);
        var previousActive = !!(state.config && state.config.active);
        state.config = data.config || state.config;
        renderConfig();
        if (target === 'draft') {
          if (checkOk && noteId === 'onecWzNote') {
            setNote(noteId, '', '');
          } else if (checkOk) {
            setNote(noteId, t('draft_checked_switch', 'Черновик проверен. Действующее подключение не изменилось — нажмите «Переключить подключение», когда будете готовы.'), 'ok');
          } else {
            setNote(noteId, t('draft_check_failed_keep', 'Проверка черновика не пройдена. Действующее подключение продолжает работать без изменений.'), 'error');
          }
        } else {
          if (previousActive && state.config && !state.config.active) {
            setNote(noteId, t('connection_changed_stopped', 'Подключение изменилось: уведомления остановлены, меню отключено. Проверьте подключение, отправьте и подтвердите тест заново.'), 'warn');
          }
          if (state.config && meta.menuAvailable) {
            api('menu').then(function (menuResponse) {
              if (menuResponse && menuResponse.data) {
                state.config.menu = menuResponse.data;
                renderConfig();
              }
            }).catch(function () {});
          }
          if (saveWarning) {
            setNote(noteId, saveWarning, 'warn');
          } else if (checkOk) {
            setNote(noteId, t('check_done_no_messages', 'Проверка завершена. Сообщения в линию не отправлялись.'), 'ok');
          } else {
            setNote(noteId, t('check_failed_hint', 'Проверка не пройдена. Исправьте отмеченные пункты и повторите.'), 'error');
          }
        }
        loadHealth();
        if (checkOk && onOk) onOk(response);
        return response;
      })
      .catch(function (error) {
        setNote(noteId, errorMessage(error), 'error');
        throw error;
      })
      .finally(function () { updateSaveButtons(); });
  }

  function saveAndCheck() {
    if (state.busy) return;
    state.busy = true;
    var button = byId('onecSaveConfig');
    button.disabled = true;
    var profileId = byId('onecProfile').value;
    var useDraft = !!(state.config && (state.config.verified_at || state.config.active || state.config.draft));
    var revision = state.config ? state.config.revision : 0;
    if (useDraft && state.config.draft) revision = state.config.draft.pending_revision;
    var body = {
      revision: revision,
      target: useDraft ? 'draft' : 'current',
      profile_id: profileId,
      line_id: byId('onecLineId').value.trim(),
      bot_author_id: byId('onecAuthorId').value.trim(),
      login: byId('onecLogin').value.trim(),
      flags: flagsFromDom(),
      request_id: uuid()
    };
    var enteredPassword = byId('onecPassword').value;
    if (enteredPassword !== '') {
      body.credentials = { login: body.login, password: enteredPassword };
    }
    if (profileId === 'custom') body.custom_profile = readCustomDraft('main');
    submitConfig(body, 'onecConfigNote', 'onecChecks')
      .catch(function () {})
      .finally(function () { state.busy = false; updateSaveButtons(); });
  }

  function checkOnly() {
    if (!state.config) return;
    var button = byId('onecCheckConfig');
    button.disabled = true;
    var draft = state.config.draft;
    var target = draft ? 'draft' : 'current';
    var revision = draft ? draft.pending_revision : state.config.revision;
    setNote('onecConfigNote', t('checking', 'Проверяю…'), '');
    api('check', { method: 'POST', body: { revision: revision, target: target, request_id: uuid() } })
      .then(function (response) {
        var data = response.data || {};
        var checkOk = data.ok !== false;
        renderChecks(data.checks || [], 'onecChecks');
        state.config = data.config || state.config;
        renderConfig();
        if (target === 'draft') {
          setNote(
            'onecConfigNote',
            checkOk
              ? t('draft_repair_checked', 'Черновик проверен. Действующее подключение не изменилось — можно переключиться.')
              : t('draft_check_failed_keep', 'Проверка черновика не пройдена. Действующее подключение продолжает работать без изменений.'),
            checkOk ? 'ok' : 'error'
          );
        } else {
          setNote(
            'onecConfigNote',
            checkOk ? t('check_done', 'Проверка завершена.') : t('check_failed_hint', 'Проверка не пройдена. Исправьте отмеченные пункты и повторите.'),
            checkOk ? 'ok' : 'error'
          );
        }
        return loadHealth();
      })
      .catch(function (error) { setNote('onecConfigNote', errorMessage(error), 'error'); })
      .finally(function () { button.disabled = !meta.canManage || state.sectionDirty.config; });
  }

  function applyDraft(event) {
    var wizard = event && event.currentTarget && event.currentTarget.id === 'onecWzApplyDraft';
    var noteId = wizard ? 'onecWzNote' : 'onecConfigNote';
    if (!state.config || !state.config.draft || state.busy) return;
    if (state.sectionDirty.config) {
      setNote(noteId, t('draft_save_before_apply', 'Сначала сохраните и проверьте изменения черновика.'), 'warn');
      return;
    }
    var draft = state.config.draft;
    if (!draft.verified_at) {
      setNote(noteId, t('draft_not_verified_ready', 'Черновик ещё не проверен. Нажмите «Сохранить и проверить».'), 'warn');
      return;
    }
    var menuActive = !!(state.config.menu && state.config.menu.subscription_state === 'active');
    var confirmText = (state.config.active || menuActive)
      ? t('apply_draft_confirm_active', 'Переключить подключение на проверенный черновик? Уведомления будут остановлены, ожидающие сообщения отменены, меню отключено — его нужно будет подключить заново. Отправленные сообщения отозвать нельзя.')
      : t('apply_draft_confirm', 'Переключить подключение на проверенный черновик? После переключения отправьте и подтвердите тестовое сообщение и включите уведомления.');
    if (!window.confirm(confirmText)) return;
    state.busy = true;
    updateSaveButtons();
    setNote(noteId, t('apply_draft_running', 'Переключаю подключение…'), '');
    api('config/apply', { method: 'POST', body: { revision: draft.pending_revision, request_id: uuid() } })
      .then(function (response) {
        var data = response.data || {};
        var warning = data.warning ? String(data.warning) : '';
        var menuWasEnabled = !!data.menu_was_enabled;
        state.config = Object.assign({}, state.config, data);
        markDirty(false);
        return loadConfig().then(function () {
          renderChecks([], 'onecChecks');
          renderChecks([], 'onecWzChecks');
          resetTestSelection();
          state.wizardTestConfirmed = false;
          state.health = null;
          if (warning) {
            setNote(noteId, warning, 'warn');
          } else if (menuWasEnabled) {
            setNote(noteId, t('draft_applied_menu_off', 'Подключение переключено. Меню отключено — подключите его заново на вкладке «Меню». Отправьте и подтвердите тест, затем включите уведомления.'), 'ok');
          } else {
            setNote(noteId, t('draft_applied', 'Подключение переключено. Отправьте и подтвердите тест, затем включите уведомления.'), 'ok');
          }
          return loadHealth();
        });
      })
      .catch(function (error) {
        setNote(noteId, errorMessage(error), 'error');
        if (Number(error && error.status) === 409) loadConfig();
      })
      .finally(function () { state.busy = false; updateSaveButtons(); });
  }

  function checkLabel(code) {
    return ({ api: t('check_api', 'API'), line: t('check_line', 'Линия'), author: t('check_author', 'Специалист-бот'), competence: t('check_competence', 'Компетенции'), subscriptions: t('check_subscriptions', 'Подписки') })[code] || code;
  }
  function checkStatus(status) {
    return ({ passed: t('check_passed', 'успешно'), failed: t('check_failed', 'ошибка'), unsupported: t('check_unsupported', 'не поддерживается') })[status] || status;
  }

  function saveNotifications() {
    if (!state.config) return;
    var button = byId('onecSaveNotifications');
    if (state.busy || (button && button.disabled)) return;
    state.busy = true;
    button.disabled = true;
    var notifications = collectNotifications('main');
    api('notifications', { method: 'POST', body: { revision: state.config.revision, notifications: notifications, request_id: uuid() } })
      .then(function (response) {
        state.busy = false;
        state.config = response.data || state.config;
        markSection('notifications', false);
        setNote('onecNotifyNote', t('notifications_saved', 'Настройки уведомлений сохранены.'), 'ok');
        schedulePreviewRefresh();
        renderPersonalSummary();
        return loadHealth();
      })
      .catch(function (error) {
        state.busy = false;
        setNote('onecNotifyNote', errorMessage(error), 'error');
        if (Number(error && error.status) === 409) loadConfig();
      })
      .finally(function () { updateSaveButtons(); });
  }

  function applyChannelState() {
    if (!state.config) return;
    var active = !!state.config.active;
    var button = byId('onecToggleChannel');
    if (button) {
      button.textContent = active ? t('stop_notifications', 'Остановить уведомления') : t('start_notifications', 'Включить уведомления');
      button.classList.toggle('crm-btn-primary', !active);
    }
    chip('onecChipNotifications', active ? t('chip_notif_on', 'Уведомления включены') : t('chip_notif_off', 'Уведомления выключены'), active ? 'ok' : 'muted');
    var step = document.querySelector('.onec-step-state[data-step="notifications"]');
    if (step) step.textContent = active ? t('step_on', 'включено') : t('step_off', 'выключено');
    renderWizard();
  }
  function toggleChannel() {
    if (!state.config) return;
    var active = !state.config.active;
    var count = (state.health && state.health.notifications && state.health.notifications.active_bindings) || 0;
    var message = active
      ? t('notif_confirm_enable', 'Включить уведомления? Активных привязок: {count}. Перед этим должен быть отправлен и подтверждён тест на активную привязку. Старые задачи не рассылаются.', { count: count })
      : t('notif_confirm_disable', 'Остановить уведомления? Уже отправленные сообщения отозвать нельзя, ожидающие будут отменены.');
    if (!window.confirm(message)) return;
    var button = byId('onecToggleChannel');
    button.disabled = true;
    api('notifications', { method: 'POST', body: { revision: state.config.revision, active: active, request_id: uuid() } })
      .then(function (response) {
        state.config = response.data || state.config;
        applyChannelState();
        setNote('onecNotifyNote', active ? t('notifications_enabled', 'Уведомления включены.') : t('notifications_stopped', 'Уведомления остановлены.'), 'ok');
        return loadHealth();
      })
      .catch(function (error) {
        setNote('onecNotifyNote', errorMessage(error), 'error');
        if (Number(error && error.status) === 409) loadConfig();
      })
      .finally(function () { button.disabled = !meta.canManage; });
  }

  function resetTestSelection() {
    window.__onecWzTestId = window.__onecTestId = null;
    ['onecWzConfirmTest', 'onecConfirmTest'].forEach(function (id) {
      if (byId(id)) byId(id).hidden = true;
    });
  }

  function loadRecipients() {
    var recipientSelects = [byId('onecWzRecipient'), byId('onecNotifyRecipient')].filter(Boolean);
    var subscriptionSelect = byId('onecSubscriptionBinding');
    if (!meta.canManage || (!recipientSelects.length && !subscriptionSelect)) return Promise.resolve();
    var generation = state.recipientGeneration = (state.recipientGeneration || 0) + 1;
    recipientSelects.concat(subscriptionSelect ? [subscriptionSelect] : []).forEach(function (select) { select.disabled = true; });
    var recipients = new Map();
    function readPage(page) {
      return api('bindings', { query: { q: '', state: 'active', page: page, limit: 50 } }).then(function (response) {
        if (generation !== state.recipientGeneration) return;
        var data = response.data || {};
        var rows = data.items || [];
        rows.forEach(function (item) {
          if (item.binding && item.binding.active) recipients.set(item.binding.public_id, item);
        });
        if (rows.length && page * (data.limit || 50) < data.total) return readPage(page + 1);
        state.recipients = recipients;
        var ordered = sortedActiveBindings(recipients);
        recipientSelects.forEach(function (select) {
          var previous = select.value;
          clear(select);
          select.appendChild(el('option', { value: '', text: ordered.length ? t('test_recipient_label', 'Получатель теста') : t('activate_binding_first', 'Сначала активируйте привязку сотрудника.') }));
          ordered.forEach(function (item) {
            var label = bindEmployeeLabel(item);
            if (item.login && label !== item.login) label += ' (' + item.login + ')';
            select.appendChild(el('option', { value: item.binding.public_id, text: label }));
          });
          if (Array.prototype.some.call(select.options, function (option) { return option.value === previous; })) select.value = previous;
          else if (ordered.length === 1) select.selectedIndex = 1;
          select.disabled = !ordered.length;
        });
        if (subscriptionSelect) {
          var previousSub = subscriptionSelect.value;
          clear(subscriptionSelect);
          if (!ordered.length) {
            subscriptionSelect.appendChild(el('option', { value: '', text: t('activate_binding_first', 'Сначала активируйте привязку сотрудника.') }));
          } else {
            var hasOption = function (value) {
              return !!value && Array.prototype.some.call(subscriptionSelect.options, function (option) { return option.value === value; });
            };
            subscriptionSelect.appendChild(el('option', { value: '', text: t('subscription_binding_placeholder', 'Выберите сотрудника для проверки меню') }));
            ordered.forEach(function (item) {
              var label = bindEmployeeLabel(item);
              if (item.login && label !== item.login) label += ' (' + item.login + ')';
              subscriptionSelect.appendChild(el('option', { value: item.binding.public_id, text: label }));
            });
            var subMenu = (state.config && state.config.menu) || {};
            var verificationId = String(subMenu.verification_binding_public_id || '');
            if ((subMenu.subscription_state === 'verifying' || subMenu.subscription_state === 'registering') && hasOption(verificationId)) subscriptionSelect.value = verificationId;
            else if (hasOption(previousSub)) subscriptionSelect.value = previousSub;
            else if (hasOption(verificationId)) subscriptionSelect.value = verificationId;
            else subscriptionSelect.value = ordered[0].binding.public_id;
          }
        }
        if (state.config && state.config.menu) renderSubscription(state.config.menu);
        else syncSubscriptionBindingControl();
      });
    }
    return readPage(1).catch(function (error) {
      if (generation !== state.recipientGeneration) return;
      recipientSelects.forEach(function (select) {
        clear(select);
        select.appendChild(el('option', { value: '', text: errorMessage(error) }));
      });
      if (subscriptionSelect) {
        clear(subscriptionSelect);
        subscriptionSelect.appendChild(el('option', { value: '', text: errorMessage(error) }));
      }
      syncSubscriptionBindingControl();
    });
  }

  function sendTest(wizard) {
    if (!state.config || state.busy) return;
    if (wizard && (state.config.draft || state.sectionDirty.config)) {
      setWizardStep(1);
      return;
    }
    var select = byId(wizard ? 'onecWzRecipient' : 'onecNotifyRecipient');
    var note = wizard ? 'onecWzTestNote' : 'onecNotifyNote';
    var item = state.recipients && state.recipients.get(select.value);
    if (!item || select.disabled) {
      setNote(note, t('choose_recipient', 'Выберите активного получателя теста.'), 'warn');
      return;
    }
    var name = select.options[select.selectedIndex].text + ' → ' + item.binding.connect_user_id;
    if (!window.confirm(t('test_confirm_recipient', 'Отправить тест сотруднику {name}?', { name: name }))) return;
    state.busy = true;
    select.disabled = true;
    resetTestSelection();
    var body = { revision: state.config.revision, binding_id: item.binding.public_id, binding_revision: item.binding.revision, request_id: uuid() };
    return api('test', { method: 'POST', body: body })
      .then(function (response) {
        var testId = response.data.test_id;
        if (wizard) window.__onecWzTestId = testId;
        else window.__onecTestId = testId;
        byId(wizard ? 'onecWzConfirmTest' : 'onecConfirmTest').hidden = false;
        setNote(note, t('test_sent', 'Тест отправлен. Откройте 1С-Коннект и подтвердите получение.'), 'ok');
        return loadHealth();
      })
      .catch(function (error) {
        setNote(note, errorMessage(error), 'error');
        if (Number(error.status) === 409) return loadRecipients();
      })
      .finally(function () { state.busy = false; select.disabled = !meta.canManage || select.options.length < 2; });
  }

  function confirmTest() {
    if (!state.config || !window.__onecTestId) return;
    api('test/confirm', { method: 'POST', body: { revision: state.config.revision, test_id: window.__onecTestId, request_id: uuid() } })
      .then(function (response) {
        setNote('onecNotifyNote', t('test_confirmed', 'Тест подтверждён. Теперь можно включить уведомления.'), 'ok');
        state.config = (response.data && response.data.config) || state.config;
        window.__onecTestId = null;
        var confirmButton = byId('onecConfirmTest');
        if (confirmButton) confirmButton.hidden = true;
        applyChannelState();
        return loadHealth();
      })
      .catch(function (error) { setNote('onecNotifyNote', errorMessage(error), 'error'); });
  }

  function saveMenu() {
    if (!state.config || !state.config.menu) return;
    if (!meta.canManage || state.busy) return;
    var button = byId('onecSaveMenu');
    if (button && button.disabled) return;
    state.busy = true;
    if (button) button.disabled = true;
    var commands = collectMenu();
    var files = collectFiles();
    setNote('onecMenuNote', t('config_saving', 'Сохраняю…'), '');
    api('menu', { method: 'PUT', body: {
      revision: state.config.menu.revision,
      wait_minutes: Math.max(5, Math.min(60, Number(byId('onecMenuWait').value || 15))),
      commands: commands,
      files: files,
      request_id: uuid()
    } }).then(function (response) {
      state.busy = false;
      state.config.menu = response.data || state.config.menu;
      state.menuDetails = state.config.menu;
      markSection('menu', false);
      renderMenu(state.config.menu);
      renderMenuFiles(state.config.menu);
      renderSubscription(state.config.menu);
      chip('onecChipMenu', t('chip_menu_prefix', 'Меню: ') + menuStateLabel(state.config.menu.subscription_state), state.config.menu.subscription_state === 'active' ? 'ok' : 'muted');
      setNote('onecMenuNote', t('menu_saved', 'Настройки меню сохранены.'), 'ok');
      loadPersonalProject(state.personalProjectMode || 'new');
      loadHealth();
    }).catch(function (error) {
      state.busy = false;
      setNote('onecMenuNote', errorMessage(error), 'error');
      if (Number(error && error.status) === 409) loadConfig();
    }).finally(function () {
      updateSaveButtons();
    });
  }


  function subscription(action) {
    if (!state.config || !state.config.menu || state.busy) return;
    var body = { revision: state.config.menu.revision, action: action, request_id: uuid() };
    var button = byId({ enable: 'onecEnableSubscription', confirm: 'onecConfirmSubscription', disable: 'onecDisableSubscription', check: 'onecCheckSubscription', rotate: 'onecRotateSubscription' }[action]);
    function proceed() {
      if (action === 'disable' && !window.confirm(t('menu_disable_confirm', 'Отключить меню и снять подписку? Ожидающие ответы будут остановлены.'))) return;
      if (action === 'rotate' && !window.confirm(t('rotate_confirm', 'Обновить секрет обратной авторизации? Старый секрет будет действовать не более 5 минут.'))) return;
      state.busy = true;
      if (button) button.disabled = true;
      api('menu/subscription', { method: 'POST', body: body })
        .then(function (response) {
          state.busy = false;
          var data = response.data || {};
          state.config.menu = data.menu || state.config.menu;
          state.menuDetails = state.config.menu;
          renderSubscription(state.config.menu);
          chip('onecChipMenu', t('chip_menu_prefix', 'Меню: ') + menuStateLabel(state.config.menu.subscription_state), state.config.menu.subscription_state === 'active' ? 'ok' : 'muted');
          var note = data.warning || t('subscription_state', 'Состояние подписки: {state}', {state: menuStateLabel(data.state)});
          if (action === 'check' && !data.warning) {
            note += ' ' + t('check_inbound_hint', 'Отправьте «1» в линию от привязанного сотрудника, чтобы проверить входящие.');
          }
          setNote('onecMenuNote', note, data.warning ? 'warn' : 'ok');
          return loadHealth();
        })
        .catch(function (error) {
          state.busy = false;
          setNote('onecMenuNote', errorMessage(error), 'error');
          if (Number(error && error.status) === 409) loadConfig();
        })
        .finally(function () { updateSaveButtons(); if (button) button.disabled = action !== 'enable' ? !meta.canManage : false; });
    }
    if (action === 'enable') {
      state.busy = true;
      loadRecipients().then(function () {
        state.busy = false;
        var select = byId('onecSubscriptionBinding');
        if (!select || select.disabled || !String(select.value || '')) {
          setNote('onecMenuNote', t('subscription_binding_required', 'Выберите активного сотрудника для проверки меню.'), 'warn');
          return;
        }
        var item = state.recipients && state.recipients.get(select.value);
        var name = item ? bindEmployeeLabel(item) : (select.options[select.selectedIndex] ? select.options[select.selectedIndex].text : '');
        body.binding_id = select.value;
        if (!window.confirm(t('menu_connect_confirm_recipient', 'Подключить меню для сотрудника {name}? Это зарегистрирует подписку на линию, повлияет на обработку новых обращений и позволит ему создавать задачи из чата от своего имени. Убедитесь, что линия тестовая.', { name: name }))) return;
        proceed();
      }).catch(function (error) {
        state.busy = false;
        setNote('onecMenuNote', errorMessage(error), 'error');
      });
      return;
    }
    proceed();
  }
  function checkInbound() {
    if (!state.config || !state.config.menu) return;
    setNote('onecMenuNote', t('inbound_check_running', 'Проверяю состояние подписки и последние входящие…'), '');
    loadHealth().then(function () {
      renderSubscription(state.config.menu);
      setNote('onecMenuNote', t('inbound_check_done', 'Отправьте «1» в линию от привязанного сотрудника. Последний вход и ответ в чат показаны ниже.'), 'ok');
    }).catch(function (error) { setNote('onecMenuNote', errorMessage(error), 'error'); });
  }


  function saveMatrix() {
    var button = byId('onecSaveMatrix');
    if (state.busy || !button || button.disabled) return;
    state.busy = true;
    button.disabled = true;
    var rows = [];
    document.querySelectorAll('#onecMatrixRows input[data-category]').forEach(function (input) {
      rows.push({ category: input.dataset.category, enabled: !!input.checked });
    });
    var channel = (state.prefs && state.prefs.channel) || { revision: 0 };
    api('me/preferences', { method: 'PATCH', body: { request_id: uuid(), module_channels: [{ id: 'one_c_connect', revision: channel.revision, rows: rows }] } })
      .then(function (response) {
        state.prefs = response.data || state.prefs;
        state.busy = false;
        markSection('personal', false);
        renderPreferences();
        setNote('onecMatrixNote', t('personal_saved', 'Личные настройки сохранены.'), 'ok');
      })
      .catch(function (error) {
        state.busy = false;
        setNote('onecMatrixNote', errorMessage(error), 'error');
        if (Number(error && error.status) === 409) loadPreferences();
      })
      .finally(function () { updateSaveButtons(); });
  }

  function runJobs() {
    var button = byId('onecRunJobs');
    button.disabled = true;
    setNote('onecDiagNote', t('queue_processing', 'Обрабатываю очередь…'), '');
    api('jobs/run', { method: 'POST', body: { request_id: uuid() } })
      .then(function (response) {
        var result = response.data || {};
        var batch = result.delivery || {};
        setNote('onecDiagNote', t('queue_detail', 'Событий CRM обработано: {facts}. Сообщений обработано: {processed}, отправлено: {sent}, отменено: {cancelled}, отложено: {retry}, ошибок: {failed}, результат неизвестен: {uncertain}.', {
          facts: (result.facts || {}).transferred || 0, processed: batch.processed || 0, sent: batch.sent || 0,
          cancelled: batch.suppressed || 0, retry: batch.retried || 0, failed: batch.failed || 0, uncertain: batch.uncertain || 0
        }), batch.failed || batch.suppressed || batch.uncertain || batch.retried ? 'warn' : 'ok');
        return loadHealth();
      })
      .catch(function (error) { setNote('onecDiagNote', errorMessage(error), 'error'); })
      .finally(function () { button.disabled = !meta.canManage; });
  }

  function formatBytes(value) {
    var bytes = Number(value || 0);
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / 1048576).toFixed(2) + ' MB';
  }

  function logLevelLabel(level) {
    var key = String(level || '').toLowerCase();
    if (key === 'critical') return t('log_level_critical', 'Критические');
    if (key === 'error') return t('log_level_error', 'Ошибки');
    if (key === 'warning') return t('log_level_warning', 'Предупреждения');
    if (key === 'info') return t('log_level_info', 'Информация');
    if (key === 'debug') return t('log_level_debug', 'Отладка');
    return String(level || '');
  }

  function formatLogContext(context) {
    if (!context || typeof context !== 'object') return '';
    var parts = [];
    Object.keys(context).forEach(function (key) {
      var value = context[key];
      if (value === null || value === undefined) return;
      if (typeof value === 'object') {
        try { value = JSON.stringify(value); } catch (error) { value = String(value); }
      }
      parts.push(key + '=' + String(value));
    });
    return parts.join(' · ');
  }

  function renderLogs() {
    var data = state.logs;
    var body = byId('onecLogsBody');
    var meta = byId('onecLogMeta');
    if (!body || !meta) return;
    clear(body);
    clear(meta);
    var info = (data && data.meta) || {};
    var metaLine = t('log_meta_line', 'Файл: {file} · {size} / {max} · архивы: {archives}/{files}', {
      file: info.location || info.file || 'module.log',
      size: formatBytes(info.size_bytes),
      max: formatBytes(info.max_bytes),
      archives: (info.archives || []).length,
      files: info.max_files || 0
    });
    var rotationLine = t('log_meta_rotation', 'Ротация: {max} на файл, до {files} архивов, хранение {days} дн. Время записей UTC.', {
      max: formatBytes(info.max_bytes),
      files: info.max_files || 0,
      days: info.retention_days || 0
    });
    meta.appendChild(el('div', { className: 'onec-log-meta-line', text: metaLine }));
    meta.appendChild(el('div', { className: 'onec-log-meta-line small text-muted', text: rotationLine }));
    var entries = (data && data.entries) || [];
    if (!entries.length) {
      body.appendChild(el('tr', null, [el('td', { colspan: '4', className: 'text-muted', text: t('log_empty', 'Записей пока нет.') })]));
      return;
    }
    entries.forEach(function (entry) {
      var row = el('tr');
      row.appendChild(el('td', { dataset: { label: t('log_col_time', 'Время (UTC)') } }, [
        el('code', { className: 'onec-mono onec-log-time', text: entry.ts || '—' })
      ]));
      var level = String(entry.level || 'INFO').toLowerCase();
      row.appendChild(el('td', { dataset: { label: t('log_col_level', 'Уровень') } }, [
        el('span', { className: 'onec-log-level onec-log-level-' + level, text: logLevelLabel(entry.level) })
      ]));
      row.appendChild(el('td', { dataset: { label: t('log_col_event', 'Событие') } }, [
        el('code', { className: 'onec-mono onec-log-event', text: entry.event || '—' })
      ]));
      var details = el('td', { dataset: { label: t('log_col_details', 'Детали') } });
      if (entry.message) details.appendChild(el('div', { className: 'onec-log-message', text: entry.message }));
      var contextText = formatLogContext(entry.context);
      if (contextText) details.appendChild(el('div', { className: 'onec-log-context small text-muted', text: contextText }));
      if (entry.org) details.appendChild(el('div', { className: 'onec-log-context small text-muted', text: 'org=' + entry.org }));
      row.appendChild(details);
      body.appendChild(row);
    });
  }

  function loadLogs() {
    setNote('onecLogNote', t('log_loading', 'Загружаю журнал…'), '');
    return api('logs', { query: { level: state.logLevel, q: state.logQuery, limit: state.logLimit } })
      .then(function (response) {
        state.logs = response.data || { entries: [], meta: {} };
        renderLogs();
        setNote('onecLogNote', '', '');
      })
      .catch(function (error) { setNote('onecLogNote', errorMessage(error), 'error'); });
  }

  function clearLogs() {
    if (!window.confirm(t('log_clear_confirm', 'Очистить журнал модуля? Текущие записи и архивные файлы будут удалены.'))) return;
    var button = byId('onecLogClear');
    if (button) button.disabled = true;
    api('logs/clear', { method: 'POST', body: { request_id: uuid() } })
      .then(function (response) {
        state.logs = response.data || { entries: [], meta: {} };
        renderLogs();
        setNote('onecLogNote', t('log_cleared', 'Журнал модуля очищен.'), 'ok');
      })
      .catch(function (error) { setNote('onecLogNote', errorMessage(error), 'error'); })
      .finally(function () { if (button) button.disabled = !meta.canManage; });
  }

  function activeBindingsList() {
    return ((state.bindings && state.bindings.items) || []).filter(function (i) { return i.binding && i.binding.active; });
  }

  function wizardActiveCount() {
    var list = activeBindingsList();
    if (list.length) return list.length;
    return (state.health && state.health.notifications && state.health.notifications.active_bindings) || 0;
  }

  function wizardSuggestedStep() {
    var config = state.config || {};
    if (config.draft || !config.profile_id || !config.verified_at) return 1;
    if (wizardActiveCount() === 0) return 2;
    if (!config.active) {
      var confirmed = state.health && state.health.notifications && state.health.notifications.last_test_confirmed_at;
      return confirmed ? 4 : 3;
    }
    return 5;
  }

  function wizardStepDone(step) {
    var config = state.config || {};
    var confirmed = state.health && state.health.notifications && state.health.notifications.last_test_confirmed_at;
    if (step === 1) return !!config.verified_at;
    if (step === 2) return wizardActiveCount() > 0;
    if (step === 3) return !!(config.active || state.wizardTestConfirmed || confirmed);
    if (step === 4) return !!config.active;
    if (step === 5) return !!(config.verified_at && wizardActiveCount() > 0 && config.active);
    return false;
  }

  function renderWizardSummary() {
    var box = byId('onecWzSummary');
    if (!box) return;
    clear(box);
    var config = state.config || {};
    var health = state.health || {};
    var items = [
      [t('summary_connection', 'Подключение'), !!config.verified_at ? t('summary_ready', 'проверено') : t('summary_pending', 'не проверено'), !!config.verified_at],
      [t('summary_bindings', 'Активные привязки'), String(wizardActiveCount()), wizardActiveCount() > 0],
      [t('summary_notifications', 'Уведомления'), config.active ? t('step_on', 'включено') : t('step_off', 'выключено'), !!config.active],
      [t('summary_menu', 'Меню в чате'), menuStateLabel(config.menu && config.menu.subscription_state), !!(config.menu && config.menu.subscription_state === 'active')]
    ];
    if (health.files) items.push([t('diag_files', 'Файлы'), health.files.enabled ? t('diag_on_files', 'включены') : t('diag_off_files', 'недоступны'), !!health.files.enabled]);
    items.forEach(function (item) {
      box.appendChild(el('div', { className: 'onec-wizard-summary-row ' + (item[2] ? 'is-ok' : 'is-pending') }, [
        el('span', { className: 'onec-wizard-summary-label', text: item[0] }),
        el('strong', { text: item[1] })
      ]));
    });
  }

  function renderWizard() {
    if (!state.config) return;
    var steps = document.querySelectorAll('#onecWizardSteps [data-onec-wstep]');
    Array.prototype.forEach.call(steps, function (button) {
      var step = Number(button.getAttribute('data-onec-wstep'));
      var li = button.parentElement;
      li.classList.toggle('is-active', step === state.wizardStep);
      li.classList.toggle('is-done', wizardStepDone(step));
      button.setAttribute('aria-current', step === state.wizardStep ? 'step' : 'false');
    });
    document.querySelectorAll('[data-onec-wpanel]').forEach(function (panel) {
      panel.hidden = Number(panel.getAttribute('data-onec-wpanel')) !== state.wizardStep;
    });
    var progress = byId('onecWizardProgressLabel');
    if (progress) {
      progress.textContent = state.wizardStep >= 5 && wizardStepDone(5)
        ? t('wizard_done', 'Готово')
        : t('wizard_step_of', 'Шаг {step} из {total}', { step: state.wizardStep, total: 5 });
    }
    var prev = byId('onecWzPrev');
    var next = byId('onecWzNext');
    if (prev) prev.disabled = state.wizardStep <= 1;
    if (next) next.disabled = state.wizardStep >= 5;
    var bindProgress = byId('onecWzBindProgress');
    if (bindProgress) {
      var activeCount = wizardActiveCount();
      bindProgress.classList.toggle('is-ok', activeCount > 0);
      bindProgress.classList.toggle('is-warn', activeCount === 0);
      bindProgress.textContent = activeCount > 0
        ? t('wizard_bind_progress_ok', 'Готово: активных привязок — {count}. Можно переходить к шагу 3.', { count: activeCount })
        : t('wizard_bind_progress_empty', 'Пока нет активных привязок. Нажмите «Привязать сотрудника» в таблице ниже.');
    }
    var empSummary = byId('onecEmployeesSummary');
    if (empSummary) {
      var loaded = (state.bindings && state.bindings.items) || [];
      var activeLoaded = loaded.filter(function (item) { return item.binding && item.binding.active; }).length;
      var totalEmp = state.bindings ? (state.bindings.total || loaded.length) : 0;
      empSummary.classList.toggle('is-ok', activeLoaded > 0);
      empSummary.textContent = totalEmp > 0
        ? t('employees_summary_value', 'Всего сотрудников: {total}. Активных привязок на этой странице: {active}. Нажмите «Привязать сотрудника» или «Изменить сотрудника» в строке сотрудника.', { total: totalEmp, active: activeLoaded })
        : '';
    }
    var toggle = byId('onecWzToggleNotifications');
    if (toggle) {
      toggle.textContent = state.config.active ? t('stop_notifications', 'Остановить уведомления') : t('start_notifications', 'Включить уведомления');
      if (state.config.active) toggle.classList.remove('crm-btn-primary');
      else toggle.classList.add('crm-btn-primary');
    }
    renderWizardSummary();
  }

  function setWizardStep(step) {
    if (step > 1 && state.config && (state.config.draft || state.sectionDirty.config)) {
      setNote('onecWzNote', state.sectionDirty.config || !state.config.draft.verified_at
        ? t('draft_save_before_apply', 'Сначала сохраните и проверьте изменения.')
        : t('draft_checked_switch', 'Нажмите «Переключить подключение».'), 'warn');
      step = 1;
    }
    state.wizardStep = Math.max(1, Math.min(5, Number(step) || 1));
    if (state.wizardStep === 2) loadBindings();
    if (state.wizardStep === 3) loadRecipients();
    renderWizard();
  }

  function wizardPayload(extra) {
    var profileId = byId('onecWzProfile') ? byId('onecWzProfile').value : 'cloud_ru';
    var body = {
      profile_id: profileId,
      login: byId('onecWzLogin') ? byId('onecWzLogin').value.trim() : '',
      request_id: uuid()
    };
    var wizardPassword = byId('onecWzPassword') ? byId('onecWzPassword').value : '';
    if (wizardPassword !== '') {
      body.credentials = { login: body.login, password: wizardPassword };
    }
    if (profileId === 'custom') body.custom_profile = readCustomDraft('wizard');
    if (extra) Object.keys(extra).forEach(function (key) { body[key] = extra[key]; });
    return body;
  }

  function syncWizardSelect(kind) {
    var select = byId('onecWz' + kind + 'Select');
    var value = byId('onecWz' + kind + 'Id').value.trim().toLowerCase();
    if (!select) return;
    select.selectedIndex = 0;
    Array.prototype.forEach.call(select.options, function (option) {
      if (option.value.toLowerCase() === value) option.selected = true;
    });
  }

  function populateWizardSelect(selectId, items, placeholder, labelFn, inputId) {
    var select = byId(selectId);
    var input = byId(inputId);
    if (!select || !input) return;
    clear(select);
    if (!items || !items.length) {
      select.hidden = true;
      return;
    }
    select.appendChild(el('option', { value: '', text: placeholder }));
    items.forEach(function (item) {
      select.appendChild(el('option', { value: item.value, text: labelFn(item) }));
    });
    select.hidden = items.length < 2;
    if (items.length === 1 && !input.value) {
      input.value = items[0].value;
      markDirty(true);
    }
    if (items.length === 1 && input.value !== items[0].value) select.hidden = false;
    if (input.value) {
      var exists = Array.prototype.some.call(select.options, function (o) { return o.value === input.value; });
      select.value = exists ? input.value : '';
    }
    select.onchange = function () {
      input.value = select.value;
    };
  }

  function wizardDiscover() {
    var button = byId('onecWzDiscover');
    if (!button) return;
    button.disabled = true;
    setNote('onecWzNote', t('discover_running', 'Проверяю доступ и получаю список линий…'), '');
    api('discover', { method: 'POST', body: wizardPayload({}) })
      .then(function (response) {
        var data = response.data || {};
        var lines = (data.lines || []).map(function (line) {
          return { value: line.line_id, label: (line.title ? line.title + ' · ' : '') + line.line_id };
        });
        populateWizardSelect('onecWzLineSelect', lines, t('line_select_placeholder', 'Выберите линию'), function (item) { return item.label; }, 'onecWzLineId');
        var specialists = (data.specialists || []).map(function (s) {
          var sid = s.connect_user_id || s.user_id || '';
          var label = [s.name, s.login, s.email].filter(function (x) { return x; }).join(' · ');
          return { value: sid, label: (label || sid) + ' · ' + sid };
        }).filter(function (item) { return item.value; });
        populateWizardSelect('onecWzAuthorSelect', specialists, t('author_select_placeholder', 'Выберите специалиста-бота'), function (item) { return item.label; }, 'onecWzAuthorId');
        if (!data.specialists_supported) {
          byId('onecWzAuthorSelect').hidden = true;
        }
        var note = t('discover_done', 'Доступ проверен. Линий: {lines}, специалистов: {specialists}.', { lines: lines.length, specialists: specialists.length });
        if (!data.specialists_supported) note += ' ' + t('discover_author_manual', 'UUID специалиста-бота укажите вручную из карточки линии.');
        if (lines.length === 0) note += ' ' + t('discover_no_lines', 'Линии на сервере не найдены — проверьте учётную запись API.');
        setNote('onecWzNote', note, lines.length ? 'ok' : 'warn');
      })
      .catch(function (error) { setNote('onecWzNote', errorMessage(error), 'error'); })
      .finally(function () { button.disabled = !meta.canManage; });
  }

  function wizardSaveAndCheck() {
    if (state.busy) return;
    state.busy = true;
    var button = byId('onecWzSaveCheck');
    if (button) button.disabled = true;
    var profileId = byId('onecWzProfile').value;
    var useDraft = !!(state.config && (state.config.verified_at || state.config.active || state.config.draft));
    var revision = state.config ? state.config.revision : 0;
    if (useDraft && state.config.draft) revision = state.config.draft.pending_revision;
    var body = wizardPayload({
      revision: revision,
      target: useDraft ? 'draft' : 'current',
      line_id: byId('onecWzLineId').value.trim(),
      bot_author_id: byId('onecWzAuthorId').value.trim(),
      flags: (state.config && state.config.flags) || flagsFromDom()
    });
    delete body.request_id;
    body.request_id = uuid();
    submitConfig(body, 'onecWzNote', 'onecWzChecks', useDraft ? null : function () {
      var next = wizardSuggestedStep();
      if (next < 2) next = 2;
      if (next === 2) setNote('onecWzEmployeesNote', t('wizard_server_done', 'Сервер проверен. Привяжите сотрудника, чтобы продолжить.'), 'ok');
      setWizardStep(next);
    }).catch(function () {})
      .finally(function () { state.busy = false; if (button) button.disabled = !meta.canManage; updateSaveButtons(); });
  }

  function wizardConfirmTest() {
    if (!state.config || !window.__onecWzTestId) return;
    var button = byId('onecWzConfirmTest');
    if (button) button.disabled = true;
    api('test/confirm', { method: 'POST', body: { revision: state.config.revision, test_id: window.__onecWzTestId, request_id: uuid() } })
      .then(function (response) {
        state.config = (response.data && response.data.config) || state.config;
        window.__onecWzTestId = null;
        state.wizardTestConfirmed = true;
        if (button) button.hidden = true;
        applyChannelState();
        setNote('onecWzTestNote', t('test_confirmed', 'Тест подтверждён. Теперь можно включить уведомления.'), 'ok');
        return loadHealth();
      })
      .catch(function (error) { setNote('onecWzTestNote', errorMessage(error), 'error'); })
      .finally(function () { if (button) button.disabled = !meta.canManage; });
  }

  function wizardSaveNotifications() {
    if (!state.config) return;
    api('notifications', { method: 'POST', body: { revision: state.config.revision, notifications: collectNotifications('wizard'), request_id: uuid() } })
      .then(function (response) {
        state.config = response.data || state.config;
        applyChannelState();
        setNote('onecWzNotifyNote', t('notifications_saved', 'Настройки уведомлений сохранены.'), 'ok');
        return loadHealth();
      })
      .catch(function (error) { setNote('onecWzNotifyNote', errorMessage(error), 'error'); });
  }

  function wizardToggleNotifications() {
    if (!state.config) return;
    var active = !state.config.active;
    var message = active
      ? t('notif_confirm_enable', 'Включить уведомления? Перед этим должен быть отправлен и подтверждён тест на активную привязку. Старые задачи не рассылаются.')
      : t('notif_confirm_disable', 'Остановить уведомления? Уже отправленные сообщения отозвать нельзя, ожидающие будут отменены.');
    if (!window.confirm(message)) return;
    var button = byId('onecWzToggleNotifications');
    if (button) button.disabled = true;
    api('notifications', { method: 'POST', body: { revision: state.config.revision, active: active, request_id: uuid() } })
      .then(function (response) {
        state.config = response.data || state.config;
        applyChannelState();
        setNote('onecWzNotifyNote', active ? t('notifications_enabled', 'Уведомления включены.') : t('notifications_stopped', 'Уведомления остановлены.'), 'ok');
        return loadHealth();
      })
      .catch(function (error) { setNote('onecWzNotifyNote', errorMessage(error), 'error'); })
      .finally(function () { if (button) button.disabled = !meta.canManage; });
  }

  function bindEvents() {
    byId('onecConfigForm').addEventListener('submit', function (event) { event.preventDefault(); saveAndCheck(); });
    byId('onecCheckConfig').addEventListener('click', checkOnly);
    byId('onecCancelDraft').addEventListener('click', function () {
      if (!state.config || !state.config.draft) return;
      if (!window.confirm(t('draft_delete_confirm', 'Удалить черновик нового подключения? Действующее подключение не изменится.'))) return;
      api('config/draft', { method: 'DELETE', body: { revision: state.config.draft.pending_revision, request_id: uuid() } })
        .then(function () { setNote('onecConfigNote', t('draft_deleted', 'Черновик удалён.'), 'ok'); return loadConfig(); })
        .catch(function (error) { setNote('onecConfigNote', errorMessage(error), 'error'); });
    });
    if (byId('onecWzApplyDraft')) byId('onecWzApplyDraft').addEventListener('click', applyDraft);
    if (byId('onecApplyDraft')) byId('onecApplyDraft').addEventListener('click', applyDraft);
    ['onecProfile', 'onecLineId', 'onecAuthorId', 'onecLogin', 'onecPassword'].forEach(function (id) {
      byId(id).addEventListener('input', function () { markDirty(true); });
    });
    [
      ['onecConfigForm', 'config'],
      ['onecTabWizard', 'config'],
      ['onecNotifySection', 'notifications'],
      ['onecMenuSection', 'menu'],
      ['onecMatrixSection', 'personal'],
      ['onecPersonalProjectSection', 'project']
    ].forEach(function (entry) {
      var container = byId(entry[0]);
      if (!container) return;
      ['input', 'change'].forEach(function (eventName) {
        container.addEventListener(eventName, function (event) {
          var target = event.target;
          if (!target || !target.matches || !target.matches('input, select, textarea')) return;
          if (target.closest && target.closest('#onecReadOnlySummary')) return;
          if (target.id === 'onecWzRecipient' || target.id === 'onecNotifyRecipient' || target.id === 'onecSubscriptionBinding') return;
          if (entry[0] === 'onecTabWizard' && !target.closest('[data-onec-wpanel="1"]')) return;
          markSection(entry[1], true);
        });
      });
    });
    updateSaveButtons();
    byId('onecEmployeeSearch').addEventListener('input', debounce(function (event) {
      state.employeeQ = event.target.value.trim();
      state.employeePage = 1;
      loadBindings();
    }, 300));
    byId('onecEmployeeState').addEventListener('change', function (event) {
      state.employeeState = event.target.value;
      state.employeePage = 1;
      loadBindings();
    });
    byId('onecEmployeeReload').addEventListener('click', function () { loadBindings(); });
    if (byId('onecEmployeesSelectAll')) byId('onecEmployeesSelectAll').addEventListener('change', function (event) {
      var on = !!event.target.checked;
      (state.bindings && state.bindings.items || []).forEach(function (item) {
        if (item.binding) return;
        if (on) state.employeeSelected[item.user_public_id] = item;
        else delete state.employeeSelected[item.user_public_id];
      });
      document.querySelectorAll('#onecEmployeesBody [data-onec-select-user]').forEach(function (box) {
        if (!box.disabled) box.checked = on;
      });
    });
    if (byId('onecSuggestSelected')) byId('onecSuggestSelected').addEventListener('click', suggestSelected);
    if (byId('onecBindClose')) byId('onecBindClose').addEventListener('click', closeBindDialog);
    if (byId('onecBindCancel')) byId('onecBindCancel').addEventListener('click', closeBindDialog);
    if (byId('onecBindDone')) byId('onecBindDone').addEventListener('click', closeBindDialog);
    if (byId('onecBindSuggest')) byId('onecBindSuggest').addEventListener('click', bindSuggest);
    if (byId('onecBindUserSelect')) byId('onecBindUserSelect').addEventListener('change', bindListChanged);
    if (byId('onecBindUsersReload')) byId('onecBindUsersReload').addEventListener('click', function () { loadBindCandidates(); });
    if (byId('onecBindManualSubmit')) byId('onecBindManualSubmit').addEventListener('click', bindManualSubmit);
    if (byId('onecBindUuid')) byId('onecBindUuid').addEventListener('keydown', function (event) {
      if (event.key === 'Enter') { event.preventDefault(); bindManualSubmit(); }
    });
    if (byId('onecBindActivate')) byId('onecBindActivate').addEventListener('click', bindActivate);
    if (byId('onecBindRetry')) byId('onecBindRetry').addEventListener('click', bindRetry);
    Array.prototype.slice.call(document.querySelectorAll('#onecBindModal [data-onec-bind-close]')).forEach(function (node) {
      node.addEventListener('click', closeBindDialog);
    });
    document.addEventListener('keydown', function (event) {
      var modal = byId('onecBindModal');
      if (!modal || modal.hidden) return;
      if (event.key === 'Escape') { closeBindDialog(); return; }
      if (event.key === 'Tab') {
        var focusable = Array.prototype.slice.call(modal.querySelectorAll('button, input, select, textarea, a[href]')).filter(function (node) {
          return !node.hidden && !node.disabled && node.offsetParent !== null;
        });
        if (!focusable.length) return;
        var first = focusable[0], last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
      }
    });
    if (byId('onecSuggestStop')) byId('onecSuggestStop').addEventListener('click', stopSuggest);
    // Detailed notification controls.
    byId('onecEventUpdate').addEventListener('change', function (event) {
      var on = !!event.target.checked;
      ['onecEventAssign', 'onecEventStatus', 'onecEventFields'].forEach(function (id) { byId(id).checked = on; });
      document.querySelectorAll('#onecEventFieldList [data-onec-event-field]').forEach(function (box) {
        box.disabled = !meta.canManage || !byId('onecEventFields').checked;
        if (on) box.checked = true;
      });
      syncEventGroup();
      schedulePreviewRefresh();
    });
    ['onecEventCreate', 'onecEventComment'].forEach(function (id) {
      byId(id).addEventListener('change', schedulePreviewRefresh);
    });
    ['onecEventAssign', 'onecEventStatus', 'onecEventFields'].forEach(function (id) {
      byId(id).addEventListener('change', function () {
        if (id === 'onecEventFields') {
          document.querySelectorAll('#onecEventFieldList [data-onec-event-field]').forEach(function (box) {
            box.disabled = !meta.canManage || !byId('onecEventFields').checked;
          });
        }
        syncEventGroup();
        schedulePreviewRefresh();
      });
    });
    document.querySelectorAll('#onecEventFieldList [data-onec-event-field]').forEach(function (box) {
      box.addEventListener('change', function () {
        var any = Array.prototype.some.call(document.querySelectorAll('#onecEventFieldList [data-onec-event-field]'), function (b) { return b.checked; });
        if (any) byId('onecEventFields').checked = true;
        syncEventGroup();
        schedulePreviewRefresh();
      });
    });
    byId('onecSkipOwn').addEventListener('change', function (event) {
      var on = !!event.target.checked;
      ['onecSkipSelfCreate', 'onecSkipSelfAssign', 'onecSkipSelfChange'].forEach(function (id) { byId(id).checked = on; });
      syncSkipSelf();
      schedulePreviewRefresh();
    });
    ['onecSkipSelfCreate', 'onecSkipSelfAssign', 'onecSkipSelfChange'].forEach(function (id) {
      byId(id).addEventListener('change', function () { syncSkipSelf(); schedulePreviewRefresh(); });
    });
    byId('onecFormatPreset').addEventListener('change', function (event) {
      var customized = event.target.value === 'custom';
      byId('onecFormatContextMode').disabled = !meta.canManage || !customized;
      if (!customized) byId('onecFormatContextMode').value = 'paired';
      document.querySelectorAll('#onecFormatLines').forEach(function (grid) {
        var fieldset = grid.closest('fieldset');
        if (fieldset) fieldset.hidden = !customized;
      });
      renderFormatLines();
      schedulePreviewRefresh();
    });
    ['onecFormatTaskNumber', 'onecFormatProjectNumber', 'onecFormatContextMode'].forEach(function (id) {
      byId(id).addEventListener('change', function () { renderFormatLines(); schedulePreviewRefresh(); });
    });
    byId('onecFormatLabels').addEventListener('change', schedulePreviewRefresh);
    byId('onecReassignment').addEventListener('change', schedulePreviewRefresh);
    byId('onecWzFormatPreset').addEventListener('change', function () {});
    byId('onecSaveNotifications').addEventListener('click', saveNotifications);
    if (byId('onecResetNotifications')) byId('onecResetNotifications').addEventListener('click', function () {
      resetSection('notifications', '#onecConfigForm input, #onecConfigForm select, #onecConfigForm textarea, #onecMenuSection input, #onecMenuSection select, #onecMenuSection textarea');
    });
    if (byId('onecResetMenu')) byId('onecResetMenu').addEventListener('click', function () {
      resetSection('menu', '#onecConfigForm input, #onecConfigForm select, #onecConfigForm textarea, #onecNotifySection input, #onecNotifySection select, #onecNotifySection textarea');
    });
    byId('onecToggleChannel').addEventListener('click', toggleChannel);
    byId('onecPreviewReload').addEventListener('click', refreshPreview);
    if (byId('onecMenuPreviewReload')) byId('onecMenuPreviewReload').addEventListener('click', renderMenuPreview);
    var send = el('button', { type: 'button', className: 'btn crm-btn-secondary', text: t('send_test', 'Отправить тест') });
    send.addEventListener('click', function () { sendTest(false); });
    var actions = byId('onecNotifySection').querySelector('.onec-actions');
    var picker = el('select', { id: 'onecNotifyRecipient', className: 'form-select' });
    picker.setAttribute('aria-label', t('test_recipient_label', 'Получатель теста'));
    actions.appendChild(picker);
    actions.appendChild(send);
    var confirmButton = el('button', { type: 'button', className: 'btn crm-btn-secondary', id: 'onecConfirmTest', text: t('got_test', 'Я получил тест') });
    confirmButton.hidden = true;
    actions.appendChild(confirmButton);
    confirmButton.addEventListener('click', confirmTest);
    [picker, byId('onecWzRecipient')].forEach(function (select) {
      if (select) select.addEventListener('change', function () {
        resetTestSelection();
        setNote(select === picker ? 'onecNotifyNote' : 'onecWzTestNote', '', '');
      });
    });
    if (meta.menuAvailable) {
      byId('onecSaveMenu').addEventListener('click', saveMenu);
      byId('onecEnableSubscription').addEventListener('click', function () { subscription('enable'); });
      byId('onecConfirmSubscription').addEventListener('click', function () { subscription('confirm'); });
      byId('onecCheckSubscription').addEventListener('click', function () { subscription('check'); });
      if (byId('onecCheckInbound')) byId('onecCheckInbound').addEventListener('click', checkInbound);
      if (byId('onecRotateSubscription')) byId('onecRotateSubscription').addEventListener('click', function () { subscription('rotate'); });
      byId('onecDisableSubscription').addEventListener('click', function () { subscription('disable'); });
      byId('onecCopyCallback').addEventListener('click', function () {
        copyText(byId('onecCallbackUrl').value).then(function () { setNote('onecMenuNote', t('address_copied', 'Адрес скопирован.'), 'ok'); });
      });
    }
    if (meta.menuAvailable) {
      ['onecMenuNew', 'onecMenuFinish'].forEach(function (id) {
        if (byId(id)) byId(id).addEventListener('change', refreshMenuPreview);
      });
      if (byId('onecMenuWait')) byId('onecMenuWait').addEventListener('input', schedulePreviewRefresh);
      if (byId('onecFilesMode')) byId('onecFilesMode').addEventListener('change', function (event) {
        var wrap = byId('onecFilesTypesWrap');
        if (wrap) wrap.hidden = event.target.value !== 'selected';
        schedulePreviewRefresh();
      });
      ['onecFilesEnabled', 'onecFilesCount', 'onecFilesMaxMb', 'onecFilesTotalMb', 'onecFilesWindow'].forEach(function (id) {
        if (byId(id)) byId(id).addEventListener('input', schedulePreviewRefresh);
        if (byId(id)) byId(id).addEventListener('change', schedulePreviewRefresh);
      });
    }
    if (byId('onecPersonalProjectMode')) byId('onecPersonalProjectMode').addEventListener('change', function (event) {
      loadPersonalProject(event.target.value);
    });
    if (byId('onecPersonalProjectChoice')) byId('onecPersonalProjectChoice').addEventListener('change', function (event) {
      var wrap = byId('onecPersonalProjectSelectWrap');
      if (wrap) wrap.hidden = event.target.value !== 'project';
    });
    if (byId('onecSavePersonalProject')) byId('onecSavePersonalProject').addEventListener('click', savePersonalProject);
    byId('onecSaveMatrix').addEventListener('click', saveMatrix);
    byId('onecDiagReload').addEventListener('click', loadHealth);
    byId('onecRunJobs').addEventListener('click', runJobs);
    if (byId('onecLogReload')) byId('onecLogReload').addEventListener('click', loadLogs);
    if (byId('onecLogLevel')) byId('onecLogLevel').addEventListener('change', function (event) {
      state.logLevel = event.target.value;
      loadLogs();
    });
    if (byId('onecLogSearch')) byId('onecLogSearch').addEventListener('input', debounce(function (event) {
      state.logQuery = event.target.value.trim();
      loadLogs();
    }, 300));
    if (byId('onecLogLimit')) byId('onecLogLimit').addEventListener('change', function (event) {
      state.logLimit = Number(event.target.value || 200);
      loadLogs();
    });
    if (byId('onecLogClear')) byId('onecLogClear').addEventListener('click', clearLogs);
    if (byId('onecProfile')) byId('onecProfile').addEventListener('change', function (event) {
      var id = event.target.value;
      setProfileSelection(id, id === 'custom' ? (state.customDraft || (state.config && state.config.custom_profile ? normalizeCustomDraft(state.config.custom_profile) : customDefaults('rest'))) : state.customDraft);
    });
    if (byId('onecWzProfile')) byId('onecWzProfile').addEventListener('change', function (event) {
      var id = event.target.value;
      setProfileSelection(id, id === 'custom' ? (state.customDraft || (state.config && state.config.custom_profile ? normalizeCustomDraft(state.config.custom_profile) : customDefaults('rest'))) : state.customDraft);
    });
    if (byId('onecProfileMakeCustom')) byId('onecProfileMakeCustom').addEventListener('click', function () { copySelectedProfileToCustom('main'); });
    if (byId('onecWzProfileMakeCustom')) byId('onecWzProfileMakeCustom').addEventListener('click', function () { copySelectedProfileToCustom('wizard'); });
    ['Line', 'Author'].forEach(function (kind) {
      var input = byId('onecWz' + kind + 'Id');
      if (input) input.addEventListener('input', function () { syncWizardSelect(kind); });
    });
    if (byId('onecWzDiscover')) byId('onecWzDiscover').addEventListener('click', wizardDiscover);
    if (byId('onecWzSaveCheck')) byId('onecWzSaveCheck').addEventListener('click', wizardSaveAndCheck);
    if (byId('onecWzSendTest')) byId('onecWzSendTest').addEventListener('click', function () { sendTest(true); });
    if (byId('onecWzConfirmTest')) byId('onecWzConfirmTest').addEventListener('click', wizardConfirmTest);
    if (byId('onecWzSaveNotifications')) byId('onecWzSaveNotifications').addEventListener('click', wizardSaveNotifications);
    if (byId('onecWzToggleNotifications')) byId('onecWzToggleNotifications').addEventListener('click', wizardToggleNotifications);
    if (byId('onecWzOpenConnection')) byId('onecWzOpenConnection').addEventListener('click', function () { activateMainTab('onecTabConnection'); });
    if (byId('onecWzOpenMenu')) byId('onecWzOpenMenu').addEventListener('click', function () { activateMainTab('onecTabMenu'); });
    if (byId('onecWzOpenDiag')) byId('onecWzOpenDiag').addEventListener('click', function () { activateMainTab('onecTabDiagnostics'); });
    if (byId('onecWzOpenLogs')) byId('onecWzOpenLogs').addEventListener('click', function () { activateMainTab('onecTabLogs'); });
    if (byId('onecWzPrev')) byId('onecWzPrev').addEventListener('click', function () { setWizardStep(state.wizardStep - 1); });
    if (byId('onecWzNext')) byId('onecWzNext').addEventListener('click', function () {
      if (state.wizardStep === 2 && wizardActiveCount() === 0) {
        setNote('onecWzEmployeesNote', t('wizard_binding_required', 'Привяжите и активируйте хотя бы одного сотрудника.'), 'error');
        return;
      }
      if (state.wizardStep === 3 && !(state.config && state.config.active)) {
        var confirmed = state.health && state.health.notifications && state.health.notifications.last_test_confirmed_at;
        if (!confirmed && !state.wizardTestConfirmed) { setNote('onecWzTestNote', t('wizard_test_required', 'Отправьте и подтвердите тестовое сообщение.'), 'error'); return; }
      }
      setWizardStep(state.wizardStep + 1);
    });
    if (byId('onecWizardSteps')) byId('onecWizardSteps').addEventListener('click', function (event) {
      var button = event.target.closest('[data-onec-wstep]');
      if (!button) return;
      setWizardStep(Number(button.getAttribute('data-onec-wstep')));
    });
    if (byId('onecWzEmployeeSearch')) byId('onecWzEmployeeSearch').addEventListener('input', debounce(function (event) {
      state.employeeQ = event.target.value.trim();
      state.employeePage = 1;
      if (byId('onecEmployeeSearch')) byId('onecEmployeeSearch').value = state.employeeQ;
      loadBindings();
    }, 300));
    if (byId('onecWzEmployeesReload')) byId('onecWzEmployeesReload').addEventListener('click', function () { loadBindings(); });
  }


  function onecSetHash(id) {
    if (!window.history || typeof window.history.replaceState !== 'function') return;
    try { window.history.replaceState(null, '', '#' + id); } catch (error) { /* file:// or sandbox */ }
  }

  function activateMainTab(id, focus) {
    var buttons = Array.prototype.slice.call(document.querySelectorAll('#onecMainTabs [data-onec-tab]'));
    var target = buttons.filter(function (b) { return b.getAttribute('data-onec-tab') === id; })[0];
    if (!target) return;
    buttons.forEach(function (button) {
      var active = button === target;
      button.classList.toggle('active', active);
      button.setAttribute('aria-selected', active ? 'true' : 'false');
      button.setAttribute('tabindex', active ? '0' : '-1');
    });
    Array.prototype.slice.call(document.querySelectorAll('#onecPage > .onec-tab-content > .onec-pane')).forEach(function (pane) {
      pane.classList.toggle('active', pane.id === id);
    });
    if (focus !== false) target.focus({ preventScroll: true });
    onecSetHash(id);
    if (id === 'onecTabNotifications' || id === 'onecTabMenu' || (id === 'onecTabWizard' && state.wizardStep === 3)) loadRecipients();
    if (id === 'onecTabEmployees' && state.bindings) renderEmployees();
    if (id === 'onecTabDiagnostics') loadHealth();
    if (id === 'onecTabLogs' && byId('onecLogsBody')) loadLogs();
  }

  function activateSubtab(paneId, focus) {
    var target = document.querySelector('[data-onec-subtab="' + paneId + '"]');
    if (!target) return;
    var section = target.closest('.onec-section') || document;
    Array.prototype.slice.call(section.querySelectorAll('.onec-subtabs [data-onec-subtab]')).forEach(function (button) {
      var active = button === target;
      button.classList.toggle('active', active);
      button.setAttribute('aria-selected', active ? 'true' : 'false');
      button.setAttribute('tabindex', active ? '0' : '-1');
    });
    Array.prototype.slice.call(section.querySelectorAll('.onec-subtabs-content > .onec-pane')).forEach(function (pane) {
      pane.classList.toggle('active', pane.id === paneId);
    });
    if (focus !== false) target.focus({ preventScroll: true });
    if (paneId === 'onecMenuSubscriptionPane') loadRecipients();
  }

  function initOnecTabs() {
    var main = byId('onecMainTabs');
    if (!main) return;
    main.addEventListener('click', function (event) {
      var button = event.target.closest('[data-onec-tab]');
      if (!button) return;
      activateMainTab(button.getAttribute('data-onec-tab'));
    });
    main.addEventListener('keydown', function (event) {
      var keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];
      if (keys.indexOf(event.key) === -1) return;
      event.preventDefault();
      var buttons = Array.prototype.slice.call(main.querySelectorAll('[data-onec-tab]'));
      var index = buttons.indexOf(document.activeElement);
      if (index === -1) index = 0;
      if (event.key === 'ArrowLeft') index = (index + buttons.length - 1) % buttons.length;
      if (event.key === 'ArrowRight') index = (index + 1) % buttons.length;
      if (event.key === 'Home') index = 0;
      if (event.key === 'End') index = buttons.length - 1;
      activateMainTab(buttons[index].getAttribute('data-onec-tab'));
    });
    Array.prototype.slice.call(document.querySelectorAll('.onec-subtabs')).forEach(function (tabs) {
      tabs.addEventListener('click', function (event) {
        var button = event.target.closest('[data-onec-subtab]');
        if (!button) return;
        activateSubtab(button.getAttribute('data-onec-subtab'));
      });
      tabs.addEventListener('keydown', function (event) {
        if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(event.key) === -1) return;
        event.preventDefault();
        var buttons = Array.prototype.slice.call(tabs.querySelectorAll('[data-onec-subtab]'));
        var index = buttons.indexOf(document.activeElement);
        if (index === -1) index = 0;
        if (event.key === 'ArrowLeft') index = (index + buttons.length - 1) % buttons.length;
        if (event.key === 'ArrowRight') index = (index + 1) % buttons.length;
        if (event.key === 'Home') index = 0;
        if (event.key === 'End') index = buttons.length - 1;
        activateSubtab(buttons[index].getAttribute('data-onec-subtab'));
      });
    });
    Array.prototype.slice.call(document.querySelectorAll('[data-onec-goto]')).forEach(function (button) {
      button.addEventListener('click', function () {
        var tab = button.getAttribute('data-onec-goto');
        activateMainTab(tab);
        var subtab = button.getAttribute('data-onec-subtab');
        if (subtab) activateSubtab(subtab, false);
      });
    });
    var hash = String(window.location.hash || '').replace('#', '');
    if (hash && byId(hash) && byId(hash).classList.contains('onec-pane')) {
      var owner = document.querySelector('[data-onec-tab="' + hash + '"]');
      if (owner) activateMainTab(hash, false);
    }
    Array.prototype.slice.call(document.querySelectorAll('.onec-main-tabs [data-onec-tab]')).forEach(function (button) {
      var active = button.classList.contains('active');
      button.setAttribute('tabindex', active ? '0' : '-1');
    });
    Array.prototype.slice.call(document.querySelectorAll('.onec-subtabs [data-onec-subtab]')).forEach(function (button) {
      var active = button.classList.contains('active');
      button.setAttribute('tabindex', active ? '0' : '-1');
    });
  }

  function renderReadOnlySummary() {
    var list = byId('onecReadOnlyList');
    if (!list) return;
    clear(list);
    var data = state.health || {};
    var cats = (data.notifications && data.notifications.categories) || {};
    var files = data.files || {};
    var rows = [
      [t('diag_connection', 'Подключение'), data.verified ? t('diag_verified', 'проверено') : t('diag_unchecked', 'не проверено')],
      [t('diag_notifications', 'Уведомления'), data.notifications && data.notifications.enabled ? t('diag_on', 'включены') : t('diag_off', 'выключены')],
      [t('diag_active_bindings', 'Активных привязок'), data.notifications ? data.notifications.active_bindings : 0],
      [t('diag_menu', 'Меню'), menuStateLabel(data.menu && data.menu.state)],
      [t('diag_files', 'Файлы'), files.enabled ? t('diag_on_files', 'включены') : (t('diag_off_files', 'недоступны') + (files.reason ? ' · ' + errorCodeLabel(files.reason) : ''))],
      [t('diag_categories', 'Счётчики уведомлений'), t('diag_categories_value', 'задачи: {tasks}, комментарии: {comments}, проекты: {projects}', { tasks: cats.tasks || 0, comments: cats.comments || 0, projects: cats.projects || 0 })],
      [t('diag_pending', 'В очереди'), data.pending_count || 0],
      [t('diag_uncertain', 'Неопределённые'), data.uncertain_count || 0],
      [t('diag_errors', 'Ошибки'), data.failed_count || 0],
      [t('diag_last_check', 'Последняя проверка'), data.last_checked_at || '—'],
      [t('diag_last_inbound', 'Последний вход'), data.last_inbound_at || '—'],
      [t('diag_last_reply', 'Последний ответ в чат'), data.last_chat_reply_at || '—'],
      [t('url_title', 'Публичный адрес CRM'), data.public_url || t('url_missing_short', 'Не задан. Сообщения без ссылок.')],
      [t('diag_events_pending', 'События CRM до обработки'), data.pending_events || 0],
      [t('diag_cancelled', 'Отменённые уведомления'), data.suppressed_count || 0],
      [t('diag_cancel_reasons', 'Причины отмены'), suppressionSummary(data.suppressed_reasons || {})],
      [t('diag_cron', 'Автоматическая обработка (cron)'), cronStatus(data)],
      [t('diag_auto_time', 'Последний цикл cron (UTC)'), data.last_worker_at || '—'],
      [t('diag_manual_time', 'Ручной запуск (UTC)'), data.last_manual_at || '—'],
      [t('diag_next_action', 'Следующее действие'), nextActionLabel(data.next_action)]
    ];
    rows.forEach(function (row) {
      list.appendChild(el('dt', { text: row[0] }));
      list.appendChild(el('dd', { text: text(row[1]) }));
    });
  }

  function debounce(fn, wait) {
    var timer = null;
    return function (event) {
      var target = event.target;
      clearTimeout(timer);
      timer = setTimeout(function () { fn({ target: target }); }, wait);
    };
  }

  function waitForApi(callback) {
    if (window.CRM && window.CRM.api && typeof window.CRM.api.request === 'function') callback();
    else setTimeout(function () { waitForApi(callback); }, 150);
  }

  waitForApi(function () {
    document.title = t('page_title', document.title);
    if (!meta.canManage) {
      var toolbar = byId('onecStatus');
      if (toolbar) toolbar.hidden = true;
      var tabs = byId('onecMainTabs');
      if (tabs) tabs.hidden = true;
      var panes = document.querySelector('.onec-tab-content');
      if (panes) panes.hidden = true;
      var summary = byId('onecReadOnlySummary');
      if (summary) summary.hidden = false;
      api('health').then(function (response) {
        state.health = response.data || {};
        renderReadOnlySummary();
      }).catch(function (error) {
        setNote('onecDiagNote', errorMessage(error), 'error');
      }).finally(function () {
        var loading = byId('onecPageLoading');
        if (loading) loading.hidden = true;
        var page = byId('onecPage');
        if (page) page.setAttribute('aria-busy', 'false');
      });
      return;
    }
    initOnecTabs();
    bindEvents();
    watchEmployeesTable();
    window.addEventListener('pageshow', function () {
      if (state.bindings) renderEmployees();
    });
    Promise.allSettled([loadConfig(), loadBindings(), loadHealth(), loadPreferences(), loadLogs()]).then(function () {
      return Promise.allSettled([loadMenuOptions(), loadPersonalProject('new')]);
    }).then(function () {
      refreshPreview();
      loadRecipients();
      renderWizard();
      var hash = String(window.location.hash || '').replace('#', '');
      if (!hash || !byId(hash) || !byId(hash).classList.contains('onec-pane')) {
        var cfg = state.config || {};
        var activeCount = wizardActiveCount();
        if (cfg.draft || !cfg.verified_at || activeCount === 0 || !cfg.active) {
          state.wizardStep = wizardSuggestedStep();
          activateMainTab('onecTabWizard', false);
        } else {
          state.wizardStep = wizardSuggestedStep();
        }
      }
      renderWizard();
      updateSaveButtons();
    }).finally(function () {
      var loading = byId('onecPageLoading');
      if (loading) loading.hidden = true;
      var page = byId('onecPage');
      if (page) page.setAttribute('aria-busy', 'false');
      updateSaveButtons();
    });
  });
})();
