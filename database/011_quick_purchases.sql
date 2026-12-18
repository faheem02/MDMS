-- 011_quick_purchases.sql
-- Schema for Tier 1 direct stock acquisitions (no approval workflows).

CREATE TABLE IF NOT EXISTS `quick_purchases` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT(10) UNSIGNED NOT NULL,
  `branch_id` INT(10) UNSIGNED NULL DEFAULT NULL,
  `warehouse_id` INT(10) UNSIGNED NOT NULL,
  `supplier_id` INT(10) UNSIGNED NULL DEFAULT NULL,
  `purchase_date` DATE NOT NULL,
  `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `wht_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `notes` TEXT NULL DEFAULT NULL,
  `created_by` INT(10) UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `fk_qp_company` (`company_id`),
  KEY `fk_qp_warehouse` (`warehouse_id`),
  KEY `fk_qp_supplier` (`supplier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quick_purchase_items` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `quick_purchase_id` INT(10) UNSIGNED NOT NULL,
  `product_id` INT(10) UNSIGNED NOT NULL,
  `description` VARCHAR(255) NULL DEFAULT NULL,
  `base_qty` DECIMAL(12,4) NOT NULL,
  `bonus_qty` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `base_unit_cost` DECIMAL(14,4) NOT NULL,
  `standard_discount_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `std_discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `extra_discount_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `extra_discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gst_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `gst_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `further_tax_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `further_tax_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `wht_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `wht_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `line_total` DECIMAL(14,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_qpi_qp` (`quick_purchase_id`),
  KEY `fk_qpi_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
