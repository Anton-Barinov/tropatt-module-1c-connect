-- crm.one-c-connect initial schema. MySQL/InnoDB.
-- Every table is workspace-scoped; external UUIDs are canonical lowercase.

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `profile_id` VARCHAR(64) NOT NULL,
  `instance_id` VARCHAR(64) NULL,
  `region` VARCHAR(16) NOT NULL DEFAULT 'ru',
  `line_id` CHAR(36) NULL,
  `bot_author_id` CHAR(36) NULL,
  `login` VARCHAR(255) NULL,
  `credential_ref` VARCHAR(64) NULL,
  `routing_epoch` INT UNSIGNED NOT NULL DEFAULT 1,
  `active` TINYINT(1) NOT NULL DEFAULT 0,
  `flags` TEXT NULL,
  `notifications` MEDIUMTEXT NULL,
  `verified_at` DATETIME NULL,
  `enabled_since` DATETIME NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_configs_org` (`organization_id`),
  UNIQUE KEY `uq_occ_configs_line` (`instance_id`,`line_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_config_drafts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `profile_id` VARCHAR(64) NOT NULL,
  `instance_id` VARCHAR(64) NULL,
  `region` VARCHAR(16) NOT NULL DEFAULT 'ru',
  `line_id` CHAR(36) NULL,
  `bot_author_id` CHAR(36) NULL,
  `login` VARCHAR(255) NULL,
  `credential_ref` VARCHAR(64) NULL,
  `routing_epoch` INT UNSIGNED NOT NULL DEFAULT 1,
  `flags` TEXT NULL,
  `notifications` MEDIUMTEXT NULL,
  `pending_revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `base_revision` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `verified_at` DATETIME NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_drafts_org` (`organization_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_draft_bindings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `draft_id` BIGINT UNSIGNED NOT NULL,
  `public_id` VARCHAR(40) NOT NULL,
  `user_id` INT NOT NULL,
  `connect_user_id` CHAR(36) NOT NULL,
  `connect_label` VARCHAR(255) NULL,
  `verified_at` DATETIME NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_draft_binding_user` (`organization_id`,`draft_id`,`user_id`),
  UNIQUE KEY `uq_occ_draft_binding_connect` (`organization_id`,`draft_id`,`connect_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_user_bindings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `public_id` VARCHAR(40) NOT NULL,
  `user_id` INT NOT NULL,
  `user_public_id` VARCHAR(64) NOT NULL,
  `connect_user_id` CHAR(36) NOT NULL,
  `connect_label` VARCHAR(255) NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 0,
  `verified_at` DATETIME NULL,
  `revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `active_since` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_binding_public` (`public_id`),
  UNIQUE KEY `uq_occ_binding_user` (`organization_id`,`user_id`),
  UNIQUE KEY `uq_occ_binding_connect` (`organization_id`,`connect_user_id`),
  KEY `idx_occ_binding_active` (`organization_id`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_outbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `delivery_key` CHAR(64) NOT NULL,
  `kind` VARCHAR(16) NOT NULL,
  `event_ref` VARCHAR(64) NULL,
  `entity_type` VARCHAR(16) NULL,
  `entity_public_id` VARCHAR(64) NULL,
  `comment_public_id` VARCHAR(64) NULL,
  `user_id` INT NULL,
  `binding_id` BIGINT UNSIGNED NULL,
  `binding_revision` BIGINT UNSIGNED NULL,
  `routing_epoch` INT UNSIGNED NULL,
  `assignment_version` INT UNSIGNED NULL,
  `role` VARCHAR(16) NULL,
  `payload` MEDIUMTEXT NOT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `available_at` DATETIME NOT NULL,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `claim_token` CHAR(32) NULL,
  `claim_until` DATETIME NULL,
  `sent_at` DATETIME NULL,
  `reason` VARCHAR(64) NULL,
  `correlation_id` VARCHAR(64) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_outbox_delivery` (`organization_id`,`delivery_key`),
  KEY `idx_occ_outbox_scan` (`organization_id`,`state`,`available_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_diagnostics` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `correlation_id` VARCHAR(64) NULL,
  `operation` VARCHAR(64) NOT NULL,
  `result_code` VARCHAR(64) NOT NULL,
  `elapsed_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `occurred_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_occ_diag_org_time` (`organization_id`,`occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_request_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `actor_id` INT NOT NULL,
  `route` VARCHAR(128) NOT NULL,
  `request_id` CHAR(36) NOT NULL,
  `request_digest` CHAR(64) NOT NULL,
  `digest_kid` VARCHAR(16) NOT NULL DEFAULT 'v1',
  `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `result_ref` TEXT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_request_key` (`organization_id`,`actor_id`,`route`,`request_id`),
  KEY `idx_occ_request_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_tests_sent` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `public_id` VARCHAR(40) NOT NULL,
  `binding_id` BIGINT UNSIGNED NOT NULL,
  `routing_epoch` INT UNSIGNED NOT NULL,
  `connection_fingerprint` CHAR(64) NOT NULL,
  `sent_at` DATETIME NOT NULL,
  `confirmed_at` DATETIME NULL,
  `confirmed_by` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_test_public` (`public_id`),
  KEY `idx_occ_test_org` (`organization_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
