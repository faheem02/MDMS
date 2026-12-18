-- =============================================================================
-- 008_product_extensions.sql
-- Extends the product/pricing schema with split tax/discount profiles.
-- =============================================================================
-- Live schema audit (run pre-migration):
--   products.tax_profile_id FK name   → fk_products_tax_profile   (confirmed)
--   tax_profiles columns to replace   → rate DECIMAL(6,3), is_inclusive TINYINT(1)
--   products.description               → already exists (ADD COLUMN IF NOT EXISTS)
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- 1. products.description
--    Already created in 004_master.sql; IF NOT EXISTS guards re-runs.
-- ---------------------------------------------------------------------------
ALTER TABLE `products`
    ADD COLUMN IF NOT EXISTS `description` TEXT NULL AFTER `name`;

-- ---------------------------------------------------------------------------
-- 2. discount_profiles
--    Per-company discount rules, split by purchase/sale side.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `discount_profiles` (
    `id`                        INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`                INT UNSIGNED    NOT NULL,
    `name`                      VARCHAR(100)    NOT NULL,
    `side`                      ENUM('purchase','sale') NOT NULL DEFAULT 'sale',
    `standard_discount_percent` DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    `extra_discount_percent`    DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    `is_default`                TINYINT(1)      NOT NULL DEFAULT 0,
    `is_active`                 TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`                DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_disc_company_side` (`company_id`, `side`),
    CONSTRAINT `fk_disc_prof_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Discount profiles per company, split by purchase/sale side';

-- ---------------------------------------------------------------------------
-- 3. Extend tax_profiles
--    Replace the single `rate` column with three separate rate columns and
--    a side enum. Also drop `is_inclusive` (subsumed into per-profile logic).
--    NOTE: Original column was `rate` DECIMAL(6,3), not `rate_percent`.
-- ---------------------------------------------------------------------------
ALTER TABLE `tax_profiles`
    DROP COLUMN IF EXISTS `rate`,
    DROP COLUMN IF EXISTS `is_inclusive`,
    ADD COLUMN IF NOT EXISTS `gst_percent`         DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'General Sales Tax %'              AFTER `name`,
    ADD COLUMN IF NOT EXISTS `further_tax_percent`  DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Further Tax % (applied on top of GST)' AFTER `gst_percent`,
    ADD COLUMN IF NOT EXISTS `wht_percent`          DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Withholding Tax %'                AFTER `further_tax_percent`,
    ADD COLUMN IF NOT EXISTS `side`                 ENUM('purchase','sale') NOT NULL DEFAULT 'sale'
        COMMENT 'Whether this profile applies on purchase or sale side'
        AFTER `wht_percent`;

-- ---------------------------------------------------------------------------
-- 4a. Drop the old tax_profile_id FK from products dynamically.
--     Queries information_schema at runtime for the exact constraint name.
--     Confirmed name from live schema: fk_products_tax_profile
-- ---------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `mdms_drop_fk_tax_profile`;

DELIMITER $$
CREATE PROCEDURE `mdms_drop_fk_tax_profile`()
BEGIN
    DECLARE v_constraint VARCHAR(200) DEFAULT NULL;

    SELECT CONSTRAINT_NAME
    INTO   v_constraint
    FROM   information_schema.KEY_COLUMN_USAGE
    WHERE  TABLE_SCHEMA            = DATABASE()
      AND  TABLE_NAME              = 'products'
      AND  COLUMN_NAME             = 'tax_profile_id'
      AND  REFERENCED_TABLE_NAME   = 'tax_profiles'
    LIMIT  1;

    IF v_constraint IS NOT NULL THEN
        SET @sql_drop_fk = CONCAT(
            'ALTER TABLE `products` DROP FOREIGN KEY `', v_constraint, '`'
        );
        PREPARE _stmt FROM @sql_drop_fk;
        EXECUTE _stmt;
        DEALLOCATE PREPARE _stmt;
    END IF;
END$$
DELIMITER ;

CALL `mdms_drop_fk_tax_profile`();
DROP PROCEDURE IF EXISTS `mdms_drop_fk_tax_profile`;

-- ---------------------------------------------------------------------------
-- 4b. Drop the old column, add 4 new nullable profile columns.
-- ---------------------------------------------------------------------------
ALTER TABLE `products`
    DROP COLUMN IF EXISTS `tax_profile_id`,
    ADD COLUMN IF NOT EXISTS `purchase_tax_profile_id`      INT UNSIGNED NULL DEFAULT NULL
        COMMENT 'FK → tax_profiles (side=purchase)'      AFTER `base_uom_id`,
    ADD COLUMN IF NOT EXISTS `sale_tax_profile_id`           INT UNSIGNED NULL DEFAULT NULL
        COMMENT 'FK → tax_profiles (side=sale)'          AFTER `purchase_tax_profile_id`,
    ADD COLUMN IF NOT EXISTS `purchase_discount_profile_id`  INT UNSIGNED NULL DEFAULT NULL
        COMMENT 'FK → discount_profiles (side=purchase)' AFTER `sale_tax_profile_id`,
    ADD COLUMN IF NOT EXISTS `sale_discount_profile_id`      INT UNSIGNED NULL DEFAULT NULL
        COMMENT 'FK → discount_profiles (side=sale)'     AFTER `purchase_discount_profile_id`;

-- ---------------------------------------------------------------------------
-- 4c. Add the 4 FK constraints for the new columns.
-- ---------------------------------------------------------------------------
ALTER TABLE `products`
    ADD CONSTRAINT `fk_products_purchase_tax`
        FOREIGN KEY (`purchase_tax_profile_id`)
        REFERENCES `tax_profiles`(`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_products_sale_tax`
        FOREIGN KEY (`sale_tax_profile_id`)
        REFERENCES `tax_profiles`(`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_products_purchase_disc`
        FOREIGN KEY (`purchase_discount_profile_id`)
        REFERENCES `discount_profiles`(`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_products_sale_disc`
        FOREIGN KEY (`sale_discount_profile_id`)
        REFERENCES `discount_profiles`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

SET FOREIGN_KEY_CHECKS = 1;
