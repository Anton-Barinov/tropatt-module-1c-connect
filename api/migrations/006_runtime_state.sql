-- Small operational state shared by cron workers (for example the round-robin
-- organization cursor that prevents large workspaces from starving small ones).
CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_runtime_state` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `state_key` VARCHAR(64) NOT NULL,
  `value` VARCHAR(255) NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_runtime_state` (`state_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
