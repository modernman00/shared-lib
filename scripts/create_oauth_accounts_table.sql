-- Multi-Provider OAuth 2.0 / OIDC Account Bindings Table
-- Additive and backwards-compatible with legacy users.google_id / account.provider_id columns.
-- Note: user_id is VARCHAR(255) to support both integer AUTO_INCREMENT and string UUID/prefix IDs.
-- Queries against user tables MUST use separate indexed point lookups (never cross-table JOINs)
-- to guarantee index usage regardless of user table ID type or charset/collation differences.

CREATE TABLE IF NOT EXISTS `oauth_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` VARCHAR(255) NOT NULL,
  `provider` VARCHAR(32) NOT NULL,
  `provider_account_id` VARCHAR(255) NOT NULL,
  `email` VARCHAR(255) DEFAULT NULL,
  `email_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `display_name` VARCHAR(255) DEFAULT NULL,
  `avatar_url` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_oauth_provider_account` (`provider`, `provider_account_id`),
  UNIQUE KEY `uq_oauth_user_provider` (`user_id`, `provider`),
  KEY `idx_oauth_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
