-- Append-only policy transition history. Pending facts and outbox rows compare
-- these transitions with their occurrence time so retroactive enabling and
-- disable -> re-enable cycles never revive stale notifications.
CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_policy_transitions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `scope` VARCHAR(16) NOT NULL,
  `user_id` INT NOT NULL DEFAULT 0,
  `transition_key` VARCHAR(128) NOT NULL,
  `old_value` VARCHAR(255) NOT NULL,
  `new_value` VARCHAR(255) NOT NULL,
  `changed_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_occ_policy_transitions_lookup` (`organization_id`,`scope`,`user_id`,`changed_at`),
  KEY `idx_occ_policy_transitions_key` (`organization_id`,`transition_key`,`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
