-- =============================================================================
-- 002_org.sql  |  Org tables: companies, branches, warehouses, company_modules
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- companies
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `companies` (
    `id`              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `name`            VARCHAR(200)    NOT NULL,
    `slug`            VARCHAR(100)    NOT NULL COMMENT 'URL-safe identifier',
    `email`           VARCHAR(180)        NULL,
    `phone`           VARCHAR(30)         NULL,
    `address`         TEXT                NULL,
    `country`         VARCHAR(80)         NULL DEFAULT 'Pakistan',
    `currency`        VARCHAR(10)     NOT NULL DEFAULT 'PKR',
    `package_key`     VARCHAR(40)         NULL COMMENT 'FK-free ref to packages.key for quick reads',
    `logo_path`       VARCHAR(255)        NULL,
    `is_active`       TINYINT(1)      NOT NULL DEFAULT 1,
    `trial_ends_at`   DATE                NULL,
    `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_companies_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Tenant companies (one per subscription)';

-- ---------------------------------------------------------------------------
-- branches
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `branches` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `name`        VARCHAR(150)    NOT NULL,
    `address`     TEXT                NULL,
    `phone`       VARCHAR(30)         NULL,
    `is_default`  TINYINT(1)      NOT NULL DEFAULT 0,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_branches_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Physical or logical branches of a company';

-- ---------------------------------------------------------------------------
-- warehouses
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `warehouses` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `branch_id`   INT UNSIGNED        NULL,
    `name`        VARCHAR(150)    NOT NULL,
    `address`     TEXT                NULL,
    `is_default`  TINYINT(1)      NOT NULL DEFAULT 0,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_warehouses_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_warehouses_branch` FOREIGN KEY (`branch_id`)
        REFERENCES `branches`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Warehouses / storage locations per company';

-- ---------------------------------------------------------------------------
-- company_modules
-- Per-tenant module activation. company_modules lives here (not 001_core)
-- because it requires companies.id as a foreign key.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `company_modules` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `module_key`  VARCHAR(80)     NOT NULL COMMENT 'Matches modules.key',
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `activated_at` DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_company_module` (`company_id`, `module_key`),
    CONSTRAINT `fk_company_modules_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Enabled feature modules per tenant company';

SET FOREIGN_KEY_CHECKS = 1;
