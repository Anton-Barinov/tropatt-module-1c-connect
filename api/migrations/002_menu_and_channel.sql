-- crm.one-c-connect menu and notification channel schema. MySQL/InnoDB.
-- Adds the inbound menu, webhook deduplication and the personal channel matrix.

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_menu_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `handle` CHAR(32) NOT NULL,
  `current_digest` CHAR(64) NULL,
  `previous_digest` CHAR(64) NULL,
  `rotate_until` DATETIME NULL,
  `subscription_state` VARCHAR(16) NOT NULL DEFAULT 'disabled',
  `verification_binding_id` BIGINT UNSIGNED NULL,
  `verification_deadline` DATETIME NULL,
  `test_replied_at` DATETIME NULL,
  `wait_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
  `commands` MEDIUMTEXT NULL,
  `files` MEDIUMTEXT NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_menu_org` (`organization_id`),
  UNIQUE KEY `uq_occ_menu_handle` (`handle`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_inbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `instance_id` VARCHAR(64) NOT NULL,
  `line_id` CHAR(36) NOT NULL,
  `message_id` CHAR(36) NOT NULL,
  `treatment_id` CHAR(36) NULL,
  `connect_user_id` CHAR(36) NULL,
  `author_id` CHAR(36) NULL,
  `binding_id` BIGINT UNSIGNED NULL,
  `binding_revision` BIGINT UNSIGNED NULL,
  `message_type` INT NOT NULL,
  `message_time` DATETIME NULL,
  `received_at` DATETIME NOT NULL,
  `digest` CHAR(64) NOT NULL,
  `digest_kid` VARCHAR(16) NOT NULL DEFAULT 'v1',
  `encrypted_input` MEDIUMTEXT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'received',
  `response_deadline` DATETIME NULL,
  `claim_token` CHAR(32) NULL,
  `claim_until` DATETIME NULL,
  `result_code` VARCHAR(64) NULL,
  `correlation_id` VARCHAR(64) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_inbox_message` (`organization_id`,`instance_id`,`line_id`,`message_id`),
  KEY `idx_occ_inbox_scan` (`organization_id`,`state`,`response_deadline`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_dialog_states` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `instance_id` VARCHAR(64) NOT NULL,
  `line_id` CHAR(36) NOT NULL,
  `connect_user_id` CHAR(36) NOT NULL,
  `treatment_id` CHAR(36) NOT NULL,
  `generation` INT UNSIGNED NOT NULL DEFAULT 0,
  `state` VARCHAR(16) NOT NULL DEFAULT 'idle',
  `step` VARCHAR(24) NOT NULL DEFAULT 'none',
  `step_revision` INT UNSIGNED NOT NULL DEFAULT 0,
  `encrypted_draft` MEDIUMTEXT NULL,
  `expires_at` DATETIME NULL,
  `last_message_time` DATETIME NULL,
  `binding_revision` BIGINT UNSIGNED NULL,
  `menu_revision` BIGINT UNSIGNED NULL,
  `task_public_id` VARCHAR(64) NULL,
  `collecting_until` DATETIME NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_dialog` (`organization_id`,`instance_id`,`line_id`,`connect_user_id`,`treatment_id`),
  KEY `idx_occ_dialog_expiry` (`organization_id`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_commands` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `dialog_id` BIGINT UNSIGNED NOT NULL,
  `generation` INT UNSIGNED NOT NULL,
  `inbox_id` BIGINT UNSIGNED NOT NULL,
  `mode` VARCHAR(16) NOT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `accepted_at` DATETIME NULL,
  `execute_before` DATETIME NULL,
  `task_public_id` VARCHAR(64) NULL,
  `result_code` VARCHAR(64) NULL,
  `claim_token` CHAR(32) NULL,
  `claim_until` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_command_gen` (`organization_id`,`dialog_id`,`generation`),
  UNIQUE KEY `uq_occ_command_inbox` (`organization_id`,`inbox_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_imports` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `dialog_id` BIGINT UNSIGNED NOT NULL,
  `generation` INT UNSIGNED NOT NULL,
  `file_id` CHAR(36) NOT NULL,
  `inbox_id` BIGINT UNSIGNED NULL,
  `encrypted_descriptor` MEDIUMTEXT NULL,
  `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `task_public_id` VARCHAR(64) NULL,
  `reservation_id` VARCHAR(40) NOT NULL,
  `file_public_id` VARCHAR(64) NULL,
  `sha256` CHAR(64) NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'reserved',
  `reason` VARCHAR(64) NULL,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `claim_token` CHAR(32) NULL,
  `claim_until` DATETIME NULL,
  `available_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_import_file` (`organization_id`,`dialog_id`,`generation`,`file_id`),
  KEY `idx_occ_import_scan` (`organization_id`,`state`,`available_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_channel_preferences` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `tasks` TINYINT(1) NOT NULL DEFAULT 1,
  `comments` TINYINT(1) NOT NULL DEFAULT 1,
  `projects` TINYINT(1) NOT NULL DEFAULT 1,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_channel_pref` (`organization_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_active_dialogs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `instance_id` VARCHAR(64) NOT NULL,
  `line_id` CHAR(36) NOT NULL,
  `connect_user_id` CHAR(36) NOT NULL,
  `dialog_id` BIGINT UNSIGNED NOT NULL,
  `last_message_time` DATETIME NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_active_dialog` (`organization_id`,`instance_id`,`line_id`,`connect_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_personal_projects` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `binding_id` BIGINT UNSIGNED NOT NULL,
  `mode` VARCHAR(16) NOT NULL,
  `choice` VARCHAR(16) NOT NULL DEFAULT 'inherit',
  `project_public_id` VARCHAR(64) NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_personal_project` (`organization_id`,`binding_id`,`mode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
