-- =============================================================================
-- 004_master.sql  |  Master data: tax_profiles (FIRST), categories, units_of_measure,
--                     product_uom_conversions, products
-- NOTE: tax_profiles must precede products because products.tax_profile_id FK references it.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- tax_profiles  — MUST be created before products
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tax_profiles` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `name`        VARCHAR(100)    NOT NULL COMMENT 'e.g. Standard GST 17%',
    `rate`        DECIMAL(6,3)    NOT NULL DEFAULT 0.000 COMMENT 'Percentage, e.g. 17.000',
    `is_inclusive` TINYINT(1)     NOT NULL DEFAULT 0 COMMENT '1 = tax included in price',
    `is_default`  TINYINT(1)      NOT NULL DEFAULT 0,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_tax_profiles_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Tax profiles / GST slabs per company';

-- ---------------------------------------------------------------------------
-- categories
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `categories` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `parent_id`   INT UNSIGNED        NULL,
    `name`        VARCHAR(150)    NOT NULL,
    `description` TEXT                NULL,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `sort_order`  SMALLINT        NOT NULL DEFAULT 0,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_categories_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_categories_parent` FOREIGN KEY (`parent_id`)
        REFERENCES `categories`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Product categories with optional nesting';

-- ---------------------------------------------------------------------------
-- units_of_measure
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `units_of_measure` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `name`        VARCHAR(80)     NOT NULL COMMENT 'e.g. Piece, Kilogram, Litre',
    `abbreviation` VARCHAR(20)    NOT NULL COMMENT 'e.g. Pcs, Kg, L',
    `is_base`     TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = base UOM for conversions',
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_uom_name_company` (`company_id`, `name`),
    CONSTRAINT `fk_uom_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Units of measure per company';

-- ---------------------------------------------------------------------------
-- product_uom_conversions
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `product_uom_conversions` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `product_id`  INT UNSIGNED    NOT NULL,
    `from_uom_id` INT UNSIGNED    NOT NULL,
    `to_uom_id`   INT UNSIGNED    NOT NULL,
    `factor`      DECIMAL(14,6)   NOT NULL COMMENT 'from_uom * factor = to_uom quantity',
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_puom_product_from_to` (`product_id`, `from_uom_id`, `to_uom_id`),
    CONSTRAINT `fk_puom_company`  FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_puom_from_uom` FOREIGN KEY (`from_uom_id`) REFERENCES `units_of_measure`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_puom_to_uom`   FOREIGN KEY (`to_uom_id`)   REFERENCES `units_of_measure`(`id`) ON DELETE CASCADE
    -- product_id FK is added after products table exists (ALTER below)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='UOM conversion factors per product';

-- ---------------------------------------------------------------------------
-- products
-- tax_profile_id is nullable; FK references tax_profiles (already created above)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `products` (
    `id`              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`      INT UNSIGNED    NOT NULL,
    `category_id`     INT UNSIGNED        NULL,
    `tax_profile_id`  INT UNSIGNED        NULL,
    `base_uom_id`     INT UNSIGNED        NULL,
    `sku`             VARCHAR(100)    NOT NULL,
    `barcode`         VARCHAR(100)        NULL,
    `name`            VARCHAR(200)    NOT NULL,
    `description`     TEXT                NULL,
    `cost_price`      DECIMAL(14,4)   NOT NULL DEFAULT 0.0000,
    `sale_price`      DECIMAL(14,4)   NOT NULL DEFAULT 0.0000,
    `reorder_level`   DECIMAL(14,4)   NOT NULL DEFAULT 0.0000,
    `is_active`       TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_products_sku_company` (`company_id`, `sku`),
    CONSTRAINT `fk_products_company`     FOREIGN KEY (`company_id`)     REFERENCES `companies`(`id`)       ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_products_category`    FOREIGN KEY (`category_id`)    REFERENCES `categories`(`id`)      ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_products_tax_profile` FOREIGN KEY (`tax_profile_id`) REFERENCES `tax_profiles`(`id`)    ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_products_base_uom`    FOREIGN KEY (`base_uom_id`)    REFERENCES `units_of_measure`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Product/item master per company';

-- Add product FK to product_uom_conversions now that products exists
ALTER TABLE `product_uom_conversions`
    ADD CONSTRAINT `fk_puom_product` FOREIGN KEY (`product_id`)
        REFERENCES `products`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

SET FOREIGN_KEY_CHECKS = 1;
