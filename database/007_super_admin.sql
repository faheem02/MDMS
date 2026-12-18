-- =============================================================================
-- 007_super_admin.sql  |  Super-admin layer (sits outside the tenant model)
-- Run after 006_system.sql.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- super_admins
-- Platform-level administrators. No company_id — deliberately outside the
-- multi-tenant model. These accounts can manage all companies and packages.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `super_admins` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `name`          VARCHAR(150)    NOT NULL,
    `email`         VARCHAR(180)    NOT NULL,
    `password_plain` VARCHAR(255)    NOT NULL COMMENT 'Plain text password',
    `is_active`     TINYINT(1)      NOT NULL DEFAULT 1,
    `last_login_at` DATETIME            NULL,
    `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_super_admins_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Platform super-admins — no tenant scope, full system access';

-- ---------------------------------------------------------------------------
-- Extend audit_logs to track super-admin actions
--
-- audit_logs already has:
--   company_id  INT UNSIGNED NULL  — system events have NULL here
--   user_id     INT UNSIGNED NULL  — system events have NULL here
--
-- We add super_admin_id so super-admin actions are attributable even when
-- company_id and user_id are both NULL.
-- ---------------------------------------------------------------------------
ALTER TABLE `audit_logs`
    ADD COLUMN IF NOT EXISTS `super_admin_id` INT UNSIGNED NULL
        COMMENT 'super_admins.id — set when a super-admin performs the action'
        AFTER `user_id`,
    ADD KEY IF NOT EXISTS `idx_audit_super_admin` (`super_admin_id`);

SET FOREIGN_KEY_CHECKS = 1;
