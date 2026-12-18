-- =============================================================================
-- 001_core.sql  |  Engine tables: modules, packages
-- NOTE: company_modules lives in 002_org.sql (requires companies FK)
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- modules
-- Catalogue of every feature module the platform supports across all tiers.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `modules` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `key`         VARCHAR(80)     NOT NULL COMMENT 'Unique snake_case identifier, e.g. inventory',
    `label`       VARCHAR(120)    NOT NULL COMMENT 'Human-readable name',
    `tier`        TINYINT         NOT NULL DEFAULT 1 COMMENT '1=Core, 2=Standard, 3=Premium',
    `description` TEXT                        NULL,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `sort_order`  SMALLINT        NOT NULL DEFAULT 0,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_modules_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='System-wide catalogue of feature modules';

-- ---------------------------------------------------------------------------
-- packages
-- Tier bundles that link a package_key to a JSON array of module keys.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `packages` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `key`         VARCHAR(40)     NOT NULL COMMENT 'e.g. tier1, tier2, tier3',
    `label`       VARCHAR(100)    NOT NULL,
    `description` TEXT                        NULL,
    `module_keys` JSON            NOT NULL    COMMENT 'JSON array of module key strings',
    `price`       DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_packages_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Subscription tier bundles with their included module keys';

SET FOREIGN_KEY_CHECKS = 1;
