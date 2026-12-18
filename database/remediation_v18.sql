-- =============================================================================
-- Banam Khata — database/remediation_v18.sql (Build v13.5 / Tier 2 Phase 3)
-- Idempotent, MariaDB 10.4+ & MySQL 8 compatible, ZERO DEFINER clauses.
-- Safe to run multiple times without overriding manual Super Admin toggles.
-- =============================================================================
SET NAMES utf8mb4;

-- 1. P2-9 / PO workflow: Extend purchase_orders.status ENUM with 'closed' and 'cancelled'
SET @po_status_enum := (
    SELECT COLUMN_TYPE
      FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'purchase_orders'
       AND COLUMN_NAME = 'status'
);
SET @sql_po_status := IF(
    @po_status_enum IS NOT NULL AND (@po_status_enum NOT LIKE '%closed%' OR @po_status_enum NOT LIKE '%cancelled%'),
    "ALTER TABLE `purchase_orders` MODIFY COLUMN `status` ENUM('draft','approved','partially_received','received','closed','cancelled') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT 'draft'",
    'DO 0'
);
PREPARE st_po_status FROM @sql_po_status; EXECUTE st_po_status; DEALLOCATE PREPARE st_po_status;

-- 2. P2-9 Caution 1: Weighted-average received base net cost on purchase_order_items
SET @has_poi_ruc := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'purchase_order_items'
       AND COLUMN_NAME = 'received_unit_cost'
);
SET @sql_poi_ruc := IF(
    @has_poi_ruc = 0,
    'ALTER TABLE `purchase_order_items` ADD COLUMN `received_unit_cost` DECIMAL(14,4) NULL DEFAULT NULL AFTER `net_unit_price`',
    'DO 0'
);
PREPARE st_poi_ruc FROM @sql_poi_ruc; EXECUTE st_poi_ruc; DEALLOCATE PREPARE st_poi_ruc;

-- 3. P2-8 Caution 2: Owner-only Staff Login Lockout flag on companies
SET @has_staff_lock := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'companies'
       AND COLUMN_NAME = 'staff_login_disabled'
);
SET @sql_staff_lock := IF(
    @has_staff_lock = 0,
    'ALTER TABLE `companies` ADD COLUMN `staff_login_disabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`',
    'DO 0'
);
PREPARE st_staff_lock FROM @sql_staff_lock; EXECUTE st_staff_lock; DEALLOCATE PREPARE st_staff_lock;

-- 4. P3-14: Normalize unused bonus_uom_id = 0 -> NULL across sales document items
UPDATE `invoice_items` SET `bonus_uom_id` = NULL WHERE `bonus_uom_id` = 0;
UPDATE `quotation_items` SET `bonus_uom_id` = NULL WHERE `bonus_uom_id` = 0;
UPDATE `sales_order_items` SET `bonus_uom_id` = NULL WHERE `bonus_uom_id` = 0;

-- 5. P2-11 Caution 4: Turn OFF orphaned company_features whose parent module/requires_module is OFF
UPDATE `company_features` cf
  JOIN `feature_flags` ff ON ff.`feature_key` = cf.`feature_key`
  LEFT JOIN `company_modules` cm_mod ON cm_mod.`company_id` = cf.`company_id` AND cm_mod.`module_key` = ff.`module_key`
  LEFT JOIN `company_modules` cm_req ON cm_req.`company_id` = cf.`company_id` AND cm_req.`module_key` = ff.`requires_module`
   SET cf.`is_active` = 0
 WHERE cf.`is_active` = 1
   AND (
     COALESCE(cm_mod.`is_active`, 0) = 0
     OR (ff.`requires_module` IS NOT NULL AND ff.`requires_module` <> '' AND COALESCE(cm_req.`is_active`, 0) = 0)
   );

-- 6. P3-14: Composite performance indexes (3 multi-tenant indexes)
SET @has_idx_sl_c_p_w := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'stock_levels'
       AND INDEX_NAME = 'idx_sl_company_prod_wh'
);
SET @sql_idx_sl_c_p_w := IF(
    @has_idx_sl_c_p_w = 0,
    'ALTER TABLE `stock_levels` ADD INDEX `idx_sl_company_prod_wh` (`company_id`, `product_id`, `warehouse_id`)',
    'DO 0'
);
PREPARE st_idx_sl_c_p_w FROM @sql_idx_sl_c_p_w; EXECUTE st_idx_sl_c_p_w; DEALLOCATE PREPARE st_idx_sl_c_p_w;

SET @has_idx_inv_c_d := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'invoices'
       AND INDEX_NAME = 'idx_inv_company_date'
);
SET @sql_idx_inv_c_d := IF(
    @has_idx_inv_c_d = 0,
    'ALTER TABLE `invoices` ADD INDEX `idx_inv_company_date` (`company_id`, `invoice_date`)',
    'DO 0'
);
PREPARE st_idx_inv_c_d FROM @sql_idx_inv_c_d; EXECUTE st_idx_inv_c_d; DEALLOCATE PREPARE st_idx_inv_c_d;

SET @has_idx_sl_c_p_w_d := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'stock_ledger'
       AND INDEX_NAME = 'idx_sl_company_prod_wh_date'
);
SET @sql_idx_sl_c_p_w_d := IF(
    @has_idx_sl_c_p_w_d = 0,
    'ALTER TABLE `stock_ledger` ADD INDEX `idx_sl_company_prod_wh_date` (`company_id`, `product_id`, `warehouse_id`, `movement_date`)',
    'DO 0'
);
PREPARE st_idx_sl_c_p_w_d FROM @sql_idx_sl_c_p_w_d; EXECUTE st_idx_sl_c_p_w_d; DEALLOCATE PREPARE st_idx_sl_c_p_w_d;

-- 7. P3-14: Align purchase_order_items.product_id signedness to INT(10) UNSIGNED NOT NULL + backing indexes
SET @poi_prod_type := (
    SELECT COLUMN_TYPE
      FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'purchase_order_items'
       AND COLUMN_NAME = 'product_id'
);
SET @sql_poi_prod := IF(
    @poi_prod_type IS NOT NULL AND LOWER(@poi_prod_type) NOT LIKE '%unsigned%',
    'ALTER TABLE `purchase_order_items` MODIFY COLUMN `product_id` INT(10) UNSIGNED NOT NULL',
    'DO 0'
);
PREPARE st_poi_prod FROM @sql_poi_prod; EXECUTE st_poi_prod; DEALLOCATE PREPARE st_poi_prod;

SET @has_idx_poi_po := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'purchase_order_items'
       AND INDEX_NAME = 'idx_poi_po'
);
SET @sql_idx_poi_po := IF(
    @has_idx_poi_po = 0,
    'ALTER TABLE `purchase_order_items` ADD INDEX `idx_poi_po` (`po_id`)',
    'DO 0'
);
PREPARE st_idx_poi_po FROM @sql_idx_poi_po; EXECUTE st_idx_poi_po; DEALLOCATE PREPARE st_idx_poi_po;

SET @has_idx_poi_prod := (
    SELECT COUNT(*)
      FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'purchase_order_items'
       AND INDEX_NAME = 'idx_poi_product'
);
SET @sql_idx_poi_prod := IF(
    @has_idx_poi_prod = 0,
    'ALTER TABLE `purchase_order_items` ADD INDEX `idx_poi_product` (`product_id`)',
    'DO 0'
);
PREPARE st_idx_poi_prod FROM @sql_idx_poi_prod; EXECUTE st_idx_poi_prod; DEALLOCATE PREPARE st_idx_poi_prod;

-- 8. P3-14: Add 7 ON DELETE RESTRICT foreign keys (fk_qi_product intentionally omitted per legacy qt_id=4, qi_id=6)
SET @has_fk_poi_po := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_order_items' AND CONSTRAINT_NAME = 'fk_poi_po'
);
SET @sql_fk_poi_po := IF(@has_fk_poi_po = 0,
    'ALTER TABLE `purchase_order_items` ADD CONSTRAINT `fk_poi_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_poi_po FROM @sql_fk_poi_po; EXECUTE st_fk_poi_po; DEALLOCATE PREPARE st_fk_poi_po;

SET @has_fk_poi_product := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_order_items' AND CONSTRAINT_NAME = 'fk_poi_product'
);
SET @sql_fk_poi_product := IF(@has_fk_poi_product = 0,
    'ALTER TABLE `purchase_order_items` ADD CONSTRAINT `fk_poi_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_poi_product FROM @sql_fk_poi_product; EXECUTE st_fk_poi_product; DEALLOCATE PREPARE st_fk_poi_product;

SET @has_fk_soi_product := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_product'
);
SET @sql_fk_soi_product := IF(@has_fk_soi_product = 0,
    'ALTER TABLE `sales_order_items` ADD CONSTRAINT `fk_soi_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_soi_product FROM @sql_fk_soi_product; EXECUTE st_fk_soi_product; DEALLOCATE PREPARE st_fk_soi_product;

SET @has_fk_quot_cust := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations' AND CONSTRAINT_NAME = 'fk_quot_customer'
);
SET @sql_fk_quot_cust := IF(@has_fk_quot_cust = 0,
    'ALTER TABLE `quotations` ADD CONSTRAINT `fk_quot_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_quot_cust FROM @sql_fk_quot_cust; EXECUTE st_fk_quot_cust; DEALLOCATE PREPARE st_fk_quot_cust;

SET @has_fk_so_cust := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND CONSTRAINT_NAME = 'fk_so_customer'
);
SET @sql_fk_so_cust := IF(@has_fk_so_cust = 0,
    'ALTER TABLE `sales_orders` ADD CONSTRAINT `fk_so_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_so_cust FROM @sql_fk_so_cust; EXECUTE st_fk_so_cust; DEALLOCATE PREPARE st_fk_so_cust;

SET @has_fk_sti_transfer := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_transfer_items' AND CONSTRAINT_NAME = 'fk_sti_transfer'
);
SET @sql_fk_sti_transfer := IF(@has_fk_sti_transfer = 0,
    'ALTER TABLE `stock_transfer_items` ADD CONSTRAINT `fk_sti_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_sti_transfer FROM @sql_fk_sti_transfer; EXECUTE st_fk_sti_transfer; DEALLOCATE PREPARE st_fk_sti_transfer;

SET @has_fk_sti_product := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_transfer_items' AND CONSTRAINT_NAME = 'fk_sti_product'
);
SET @sql_fk_sti_product := IF(@has_fk_sti_product = 0,
    'ALTER TABLE `stock_transfer_items` ADD CONSTRAINT `fk_sti_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE RESTRICT', 'DO 0');
PREPARE st_fk_sti_product FROM @sql_fk_sti_product; EXECUTE st_fk_sti_product; DEALLOCATE PREPARE st_fk_sti_product;

-- 9. P3-14 Additional composite indexes (journal_entries, purchase_orders, sales_orders)
SET @has_idx_je_c_ref := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'journal_entries' AND INDEX_NAME = 'idx_je_company_ref'
);
SET @sql_idx_je_c_ref := IF(@has_idx_je_c_ref = 0,
    'ALTER TABLE `journal_entries` ADD INDEX `idx_je_company_ref` (`company_id`, `reference_type`, `reference_id`)', 'DO 0');
PREPARE st_idx_je_c_ref FROM @sql_idx_je_c_ref; EXECUTE st_idx_je_c_ref; DEALLOCATE PREPARE st_idx_je_c_ref;

SET @has_idx_po_c_sup := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_orders' AND INDEX_NAME = 'idx_po_company_supplier'
);
SET @sql_idx_po_c_sup := IF(@has_idx_po_c_sup = 0,
    'ALTER TABLE `purchase_orders` ADD INDEX `idx_po_company_supplier` (`company_id`, `supplier_id`)', 'DO 0');
PREPARE st_idx_po_c_sup FROM @sql_idx_po_c_sup; EXECUTE st_idx_po_c_sup; DEALLOCATE PREPARE st_idx_po_c_sup;

SET @has_idx_so_c_qt := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'idx_so_company_quotation'
);
SET @sql_idx_so_c_qt := IF(@has_idx_so_c_qt = 0,
    'ALTER TABLE `sales_orders` ADD INDEX `idx_so_company_quotation` (`company_id`, `quotation_id`)', 'DO 0');
PREPARE st_idx_so_c_qt FROM @sql_idx_so_c_qt; EXECUTE st_idx_so_c_qt; DEALLOCATE PREPARE st_idx_so_c_qt;
