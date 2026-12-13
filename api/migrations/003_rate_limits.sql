-- Per-account sliding-window quotas for the documented 1C-Connect limits.
-- Buckets are one-second granularity: a window is the sum of buckets whose
-- second falls inside it. No credentials or message bodies are stored.
CREATE TABLE IF NOT EXISTS `mod_crm_one_c_connect_rate_buckets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` INT NOT NULL,
  `account_fingerprint` CHAR(64) NOT NULL,
  `instance_id` VARCHAR(64) NOT NULL,
  `bucket_second` BIGINT UNSIGNED NOT NULL,
  `scope` VARCHAR(16) NOT NULL,
  `used` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_occ_rate_bucket` (`account_fingerprint`,`instance_id`,`bucket_second`,`scope`),
  KEY `idx_occ_rate_scan` (`account_fingerprint`,`instance_id`,`bucket_second`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
