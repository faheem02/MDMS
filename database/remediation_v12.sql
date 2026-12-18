-- =============================================================================
-- Banam Khata — remediation_v12.sql  (Phase 1B: moving-average costing, print presets,
-- WhatsApp share, payment mode, labels & barcode scanning, negative-stock guard, signup)
-- Idempotent (MySQL 8 / MariaDB 10.x). Requires remediation_v10.sql + remediation_v11.sql.
-- =============================================================================
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS mdms_v12_add_col;
DROP PROCEDURE IF EXISTS mdms_v12_add_index;
DELIMITER $$
CREATE PROCEDURE mdms_v12_add_col(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_col, '` ', p_ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
CREATE PROCEDURE mdms_v12_add_index(IN p_table VARCHAR(64), IN p_index VARCHAR(64), IN p_cols VARCHAR(255))
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_index) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD INDEX `', p_index, '` (', p_cols, ')');
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- -----------------------------------------------------------------------------
-- 1. Category enum gains 'preset' (Super Admin "System Presets" card)
-- -----------------------------------------------------------------------------
ALTER TABLE feature_flags
  MODIFY COLUMN category ENUM('feature','ledger','ui_element','label','report','preset') NOT NULL DEFAULT 'feature';

-- -----------------------------------------------------------------------------
-- 2. New switches (LAW 2)
-- -----------------------------------------------------------------------------
INSERT INTO feature_flags (feature_key, module_key, requires_module, category, requires_flag, default_value, name, description, default_tier) VALUES
 ('receipt_print',         'sales',     'sales',     'feature', NULL,            NULL, 'Invoice / Receipt Printing', 'Master switch for printable invoices and receipts.', 1),
 ('print_format_a4',       'sales',     'sales',     'preset',  'receipt_print', NULL, 'Print Format: A4',            'Full-page A4 commercial / tax invoice layout.', 1),
 ('print_format_a5',       'sales',     'sales',     'preset',  'receipt_print', NULL, 'Print Format: A5',            'Compact half-page A5 shop invoice.', 1),
 ('print_format_thermal',  'sales',     'sales',     'preset',  'receipt_print', NULL, 'Print Format: 80mm Thermal',  '80 mm thermal receipt slip.', 1),
 ('receipt_header_label',  'sales',     'sales',     'label',   'receipt_print', '',   'Receipt Header (address / tagline)', 'Printed under the company name.', 1),
 ('receipt_footer_label',  'sales',     'sales',     'label',   'receipt_print', 'Thank you for your business!', 'Receipt Footer Message', 'Printed at the bottom of every invoice / receipt.', 1),
 ('whatsapp_share',        'sales',     'sales',     'feature', NULL,            NULL, 'WhatsApp Sharing',            'wa.me sharing of invoices and statements via signed public links.', 1),
 ('invoice_payment_mode',  'sales',     'sales',     'preset',  NULL,            NULL, 'Invoice Payment Mode (Cash / Bank / Credit)', 'Payment mode dropdown on New Invoice.', 1),
 ('product_labels',        'products',  'products',  'feature', NULL,            NULL, 'Product Labels & Barcodes',   'Barcode numbers on products and the Labels printing page.', 1),
 ('barcode_scanner',       'sales',     'sales',     'preset',  NULL,            NULL, 'Barcode Scanner',             'Keyboard-wedge barcode scanning on products and New Invoice.', 1),
 ('allow_negative_stock',  'inventory', 'inventory', 'preset',  NULL,            NULL, 'Allow Negative Stock',        'Opt-in: lets stock fall below zero. OFF by default.', 3)
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key), requires_module = VALUES(requires_module), category = VALUES(category),
  requires_flag = VALUES(requires_flag), default_value = VALUES(default_value), name = VALUES(name),
  description = VALUES(description), default_tier = VALUES(default_tier);

-- Every new switch except allow_negative_stock is ON in all three packages
INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT p.`key`, f.feature_key
  FROM packages p
  JOIN feature_flags f ON f.feature_key IN ('receipt_print','print_format_a4','print_format_a5','print_format_thermal',
        'receipt_header_label','receipt_footer_label','whatsapp_share','invoice_payment_mode','product_labels','barcode_scanner')
 WHERE p.`key` IN ('tier1', 'tier2', 'tier3');
DELETE FROM package_features WHERE feature_key = 'allow_negative_stock';

-- Existing companies: rows per their package (INSERT IGNORE keeps later Super Admin choices)
INSERT IGNORE INTO company_features (company_id, feature_key, is_active)
SELECT c.id, f.feature_key,
       EXISTS (SELECT 1 FROM package_features pf
                WHERE pf.package_key = COALESCE(c.package_key, 'tier1') AND pf.feature_key = f.feature_key)
  FROM companies c
  JOIN feature_flags f ON f.feature_key IN ('receipt_print','print_format_a4','print_format_a5','print_format_thermal',
        'receipt_header_label','receipt_footer_label','whatsapp_share','invoice_payment_mode','product_labels',
        'barcode_scanner','allow_negative_stock');

-- -----------------------------------------------------------------------------
-- 3. Schema
-- -----------------------------------------------------------------------------
-- 3a. Moving-average cost (per BASE unit)
CALL mdms_v12_add_col('products', 'avg_cost', 'DECIMAL(14,4) NOT NULL DEFAULT 0.0000 AFTER cost_price');

-- Backfill only rows still at 0 (idempotent; never overwrites live averages on re-run).
-- Value / qty from the ledger; with no stock, the base-unit cost_price hint.
UPDATE products p
  LEFT JOIN (SELECT product_id, SUM((qty_in - qty_out) * COALESCE(unit_cost, 0)) AS v, SUM(qty_in - qty_out) AS q
               FROM stock_ledger GROUP BY product_id) sl ON sl.product_id = p.id
  LEFT JOIN (SELECT product_id, MAX(factor) AS f FROM product_uom_conversions GROUP BY product_id) cv ON cv.product_id = p.id
   SET p.avg_cost = ROUND(CASE
         WHEN sl.q > 0.00005 AND sl.v > 0 THEN sl.v / sl.q
         WHEN p.price_basis = 'packaging' AND cv.f > 1 THEN p.cost_price / cv.f
         ELSE p.cost_price END, 4)
 WHERE p.avg_cost = 0;

-- 3b. Barcodes: column exists (VARCHAR(100)); add if missing + scanner index
CALL mdms_v12_add_col('products', 'barcode', 'VARCHAR(64) NULL DEFAULT NULL AFTER sku');
UPDATE products SET barcode = NULL WHERE barcode IS NOT NULL AND TRIM(barcode) = '';
CALL mdms_v12_add_index('products', 'idx_products_company_barcode', 'company_id, barcode');

-- 3c. Signup hardening
CALL mdms_v12_add_col('companies', 'requested_package', 'VARCHAR(32) NULL DEFAULT NULL');

-- 3d. Instant cash / bank invoices: remember the payment mode on the invoice
CALL mdms_v12_add_col('invoices', 'payment_mode', "ENUM('cash','bank','credit') NULL DEFAULT NULL");

-- 3e. Signup rate limiting (per IP per hour)
CREATE TABLE IF NOT EXISTS signup_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ip_address VARCHAR(45) NOT NULL,
  email VARCHAR(190) NULL,
  succeeded TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_signup_ip_time (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP PROCEDURE IF EXISTS mdms_v12_add_col;
DROP PROCEDURE IF EXISTS mdms_v12_add_index;
