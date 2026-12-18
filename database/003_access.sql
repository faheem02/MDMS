-- =============================================================================
-- 003_access.sql  |  Access: users, roles, permissions, role_permissions, user_roles
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- users
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id`              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`      INT UNSIGNED    NOT NULL,
    `name`            VARCHAR(150)    NOT NULL,
    `email`           VARCHAR(180)    NOT NULL,
    `password_plain`   VARCHAR(255)    NOT NULL COMMENT 'Plain text password',
    `is_owner`        TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = company owner/super-admin',
    `is_active`       TINYINT(1)      NOT NULL DEFAULT 1,
    `last_login_at`   DATETIME            NULL,
    `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email_company` (`company_id`, `email`),
    CONSTRAINT `fk_users_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Application users scoped to a company';

-- ---------------------------------------------------------------------------
-- roles
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `name`        VARCHAR(100)    NOT NULL,
    `description` TEXT                NULL,
    `is_system`   TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = built-in, cannot be deleted',
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_roles_name_company` (`company_id`, `name`),
    CONSTRAINT `fk_roles_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='RBAC roles scoped to a company';

-- ---------------------------------------------------------------------------
-- permissions
-- Global permission catalogue — not scoped per company.
-- Seeded in 006_system.sql.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `permissions` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `key`         VARCHAR(100)    NOT NULL COMMENT 'snake_case, e.g. products.create',
    `label`       VARCHAR(150)    NOT NULL,
    `module_key`  VARCHAR(80)         NULL COMMENT 'Optional grouping by module',
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_permissions_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='System-wide permission catalogue';

-- ---------------------------------------------------------------------------
-- role_permissions  (many-to-many: roles ↔ permissions)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `role_permissions` (
    `role_id`       INT UNSIGNED    NOT NULL,
    `permission_id` INT UNSIGNED    NOT NULL,
    PRIMARY KEY (`role_id`, `permission_id`),
    CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`)
        REFERENCES `roles`(`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_rp_permission` FOREIGN KEY (`permission_id`)
        REFERENCES `permissions`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Many-to-many pivot: roles to permissions';

-- ---------------------------------------------------------------------------
-- user_roles  (many-to-many: users ↔ roles)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_roles` (
    `user_id`   INT UNSIGNED    NOT NULL,
    `role_id`   INT UNSIGNED    NOT NULL,
    PRIMARY KEY (`user_id`, `role_id`),
    CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`)
        REFERENCES `users`(`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`)
        REFERENCES `roles`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Many-to-many pivot: users to roles';

SET FOREIGN_KEY_CHECKS = 1;
