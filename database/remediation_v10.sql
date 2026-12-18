-- =============================================================================
-- Banam Khata / MDMS — remediation_v10.sql  (Phase 0: integrity, hygiene & toggle foundation)
-- Idempotent: safe to run any number of times (MariaDB 10.4+ and MySQL 8).
-- Run AFTER remediation_v7.sql and remediation_v9.sql.
-- =============================================================================

DROP PROCEDURE IF EXISTS mdms_v10_add_col;
DROP PROCEDURE IF EXISTS mdms_v10_add_index;
DROP PROCEDURE IF EXISTS mdms_v10_decimal;
DROP PROCEDURE IF EXISTS mdms_v10_company_fk;
DELIMITER $$
CREATE PROCEDURE mdms_v10_add_col(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table)
     AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col) THEN
    SET @q = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_col, '` ', p_ddl);
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE mdms_v10_add_index(IN p_table VARCHAR(64), IN p_index VARCHAR(64), IN p_cols VARCHAR(255))
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table)
     AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_index) THEN
    SET @q = CONCAT('ALTER TABLE `', p_table, '` ADD INDEX `', p_index, '` (', p_cols, ')');
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

-- Widen/standardise a DECIMAL column while preserving NULL-ability and default
CREATE PROCEDURE mdms_v10_decimal(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_type VARCHAR(32))
BEGIN
  DECLARE v_type VARCHAR(64); DECLARE v_null VARCHAR(3); DECLARE v_def TEXT;
  SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT INTO v_type, v_null, v_def
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col LIMIT 1;
  IF v_type IS NOT NULL AND LOWER(v_type) <> LOWER(p_type) THEN
    SET @q = CONCAT('ALTER TABLE `', p_table, '` MODIFY `', p_col, '` ', p_type,
                    IF(v_null = 'NO', ' NOT NULL', ' NULL'),
                    IF(v_def IS NULL OR UPPER(v_def) = 'NULL', IF(v_null = 'NO', '', ' DEFAULT NULL'),
                       CONCAT(' DEFAULT ', TRIM(BOTH '''' FROM v_def))));
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

-- company_id -> companies(id) ON DELETE RESTRICT, only when there are 0 orphan rows
CREATE PROCEDURE mdms_v10_company_fk(IN p_table VARCHAR(64))
BEGIN
  DECLARE v_type VARCHAR(64); DECLARE v_null VARCHAR(3);
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = 'company_id')
     AND NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = 'company_id'
                        AND REFERENCED_TABLE_NAME = 'companies') THEN
    SET @orph = 0;
    SET @q = CONCAT('SELECT COUNT(*) INTO @orph FROM `', p_table, '` t LEFT JOIN companies c ON c.id = t.company_id ',
                    'WHERE t.company_id IS NOT NULL AND c.id IS NULL');
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
    IF @orph = 0 THEN
      SELECT COLUMN_TYPE, IS_NULLABLE INTO v_type, v_null FROM information_schema.COLUMNS
       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = 'company_id';
      IF LOWER(v_type) NOT LIKE '%unsigned%' THEN   -- must match companies.id INT UNSIGNED
        SET @q = CONCAT('ALTER TABLE `', p_table, '` MODIFY `company_id` INT(10) UNSIGNED ', IF(v_null = 'NO', 'NOT NULL', 'NULL'));
        PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
      END IF;
      SET @q = CONCAT('ALTER TABLE `', p_table, '` ADD CONSTRAINT `fk_', p_table, '_company` FOREIGN KEY (`company_id`) ',
                      'REFERENCES `companies`(`id`) ON DELETE RESTRICT');
      PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
    ELSE
      SELECT CONCAT('SKIPPED company FK on ', p_table, ': ', @orph, ' orphan rows') AS warning;
    END IF;
  END IF;
END$$
DELIMITER ;

-- =============================================================================
-- 0.1  DATABASE-DRIVEN TOGGLE REGISTRY (TG-04, TG-05, TG-07, ON-04)
-- =============================================================================
CALL mdms_v10_add_col('feature_flags', 'category',      "ENUM('feature','ledger','ui_element','label','report') NOT NULL DEFAULT 'feature' AFTER `requires_module`");
CALL mdms_v10_add_col('feature_flags', 'requires_flag', "VARCHAR(64) NULL DEFAULT NULL AFTER `category`");
CALL mdms_v10_add_col('feature_flags', 'default_value', "VARCHAR(255) NULL DEFAULT NULL AFTER `requires_flag`");
CALL mdms_v10_add_col('company_features', 'custom_value', "VARCHAR(255) NULL DEFAULT NULL AFTER `is_active`");
CALL mdms_v10_add_col('companies', 'is_protected', "TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`");

-- Flagship demo tenant is protected (ON-04): one column instead of 6 hard-coded checks
UPDATE companies SET is_protected = 1 WHERE id = 1 OR slug = 'demo-traders-ltd';

-- Real switches that the code now gates (no phantom keys)
INSERT IGNORE INTO feature_flags (feature_key, module_key, requires_module, category, name, description, default_tier) VALUES
 ('stock_adjustments', 'inventory', NULL, 'feature', 'Stock Adjustments & Cycle Counts',
  'Reason-coded breakage/expiry/shrinkage adjustments and cycle counts (1300 vs 5100). Available in every tier.', 1),
 ('wht_deduction', 'tax_discount', 'tax_discount', 'feature', 'WHT Deduction on Receipts',
  'Withholding-tax field on customer receipts (Dr 1400 WHT Advance).', 2);

-- Dead flags (never read by code): grn, deferred_delivery, areas_routes (the module is the switch)
DELETE FROM company_features WHERE feature_key IN ('grn', 'deferred_delivery', 'areas_routes');
DELETE FROM feature_flags    WHERE feature_key IN ('grn', 'deferred_delivery', 'areas_routes');

-- Categories (drive grouping in Super Admin)
UPDATE feature_flags SET category = 'ledger'     WHERE feature_key IN ('customer_ledger', 'supplier_ledger', 'customer_360_view', 'supplier_360_view');
UPDATE feature_flags SET category = 'report'     WHERE feature_key IN ('trial_balance', 'balance_sheet', 'aging_reports', 'cash_flow_statement', 'ledger_drilldown');
UPDATE feature_flags SET category = 'ui_element' WHERE feature_key IN ('tax_columns_ui', 'discount_columns_ui', 'manual_bonus_qty', 'territory_tagging');
UPDATE feature_flags SET name = 'Customer Statement' WHERE feature_key = 'customer_360_view';
UPDATE feature_flags SET name = 'Supplier Statement' WHERE feature_key = 'supplier_360_view';

-- package_features: the ONLY source of truth for which flags a plan switches on
CREATE TABLE IF NOT EXISTS package_features (
  package_key VARCHAR(40) NOT NULL,
  feature_key VARCHAR(64) NOT NULL,
  PRIMARY KEY (package_key, feature_key),
  KEY idx_pf_feature (feature_key),
  CONSTRAINT fk_pf_package FOREIGN KEY (package_key) REFERENCES packages(`key`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_pf_feature FOREIGN KEY (feature_key) REFERENCES feature_flags(feature_key) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which feature flags each package (tier) switches on — read by activate_package / seed_package_features / Super Admin presets';

-- Seed once per package (re-runs never overwrite a super-admin's later edits)
INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT 'tier1', f.feature_key FROM feature_flags f
 WHERE NOT EXISTS (SELECT 1 FROM package_features WHERE package_key = 'tier1')
   AND f.feature_key IN ('direct_invoicing', 'sales_returns', 'customer_360_view', 'supplier_360_view', 'quick_purchase',
                         'customer_ledger', 'supplier_ledger', 'trial_balance', 'stock_adjustments');
INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT 'tier2', f.feature_key FROM feature_flags f
 WHERE NOT EXISTS (SELECT 1 FROM package_features WHERE package_key = 'tier2')
   AND f.feature_key IN ('direct_invoicing', 'sales_returns', 'customer_360_view', 'supplier_360_view', 'quick_purchase',
                         'customer_ledger', 'supplier_ledger', 'trial_balance', 'stock_adjustments',
                         'warehouse_multi', 'sales_orders', 'bogo_schemes', 'manual_bonus_qty', 'credit_limit_enforcement',
                         'purchase_returns', 'tax_columns_ui', 'discount_columns_ui', 'territory_tagging', 'wht_deduction');
INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT 'tier3', f.feature_key FROM feature_flags f
 WHERE NOT EXISTS (SELECT 1 FROM package_features WHERE package_key = 'tier3');
-- default_tier stays as documentation, kept consistent with the seed
UPDATE feature_flags f SET default_tier =
  CASE WHEN EXISTS (SELECT 1 FROM package_features p WHERE p.package_key = 'tier1' AND p.feature_key = f.feature_key) THEN 1
       WHEN EXISTS (SELECT 1 FROM package_features p WHERE p.package_key = 'tier2' AND p.feature_key = f.feature_key) THEN 2
       ELSE 3 END;

-- Every company gets an explicit row for every registered flag (new flags default OFF, except
-- stock_adjustments which every tier includes — TG-01 / INV-01)
INSERT IGNORE INTO company_features (company_id, feature_key, is_active)
SELECT c.id, f.feature_key, IF(f.feature_key = 'stock_adjustments', 1, 0)
  FROM companies c CROSS JOIN feature_flags f;

-- =============================================================================
-- 0.2  INVENTORY GL REVALUATION & INVARIANT (DB-01)
-- =============================================================================
-- (a) Every stock_ledger row carries a unit cost (legacy rows were NULL → valued at the product's base-unit cost,
--     the same basis post_sale_cogs() uses).
UPDATE stock_ledger sl
JOIN products p ON p.id = sl.product_id
LEFT JOIN (SELECT product_id, MAX(factor) f FROM product_uom_conversions GROUP BY product_id) c ON c.product_id = p.id
SET sl.unit_cost = ROUND(p.cost_price / IF(p.price_basis = 'packaging' AND COALESCE(c.f, 1) > 1, c.f, 1), 4)
WHERE sl.unit_cost IS NULL;

-- (b) One dated revaluation JE per company: GL 1300 := SUM((qty_in - qty_out) * unit_cost)
--     v13.1: truly once per company (re-runs used to post a fresh 2-dp adjustment, e.g. 0.01 for a 0.0085 gap)
DROP TEMPORARY TABLE IF EXISTS v10_reval;
CREATE TEMPORARY TABLE v10_reval AS
SELECT c.id AS company_id,
       ROUND(COALESCE(sv.v, 0) - COALESCE(gl.v, 0), 4) AS diff,
       a1300.id AS acc_inv, a3100.id AS acc_obe
  FROM companies c
  JOIN chart_of_accounts a1300 ON a1300.company_id = c.id AND a1300.account_code = '1300'
  JOIN chart_of_accounts a3100 ON a3100.company_id = c.id AND a3100.account_code = '3100'
  LEFT JOIN (SELECT company_id, SUM((qty_in - qty_out) * COALESCE(unit_cost, 0)) v FROM stock_ledger GROUP BY company_id) sv
         ON sv.company_id = c.id
  LEFT JOIN (SELECT l.company_id, SUM(l.debit - l.credit) v
               FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '1300'
              GROUP BY l.company_id) gl ON gl.company_id = c.id
 WHERE NOT EXISTS (SELECT 1 FROM journal_entries jx WHERE jx.company_id = c.id AND jx.reference_type = 'stock_revaluation');

INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by, created_at)
SELECT company_id, CURDATE(), 'stock_revaluation', NULL,
       CONCAT('Inventory revaluation: GL 1300 brought to stock-ledger value (DB-01), adj ', diff), NULL, NOW()
  FROM v10_reval WHERE ABS(diff) >= 0.00005;

INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT je.id, r.company_id, r.acc_inv, 'none', NULL, GREATEST(r.diff, 0), GREATEST(-r.diff, 0), 'Inventory revaluation'
  FROM journal_entries je JOIN v10_reval r ON r.company_id = je.company_id
 WHERE je.reference_type = 'stock_revaluation' AND ABS(r.diff) >= 0.00005
   AND NOT EXISTS (SELECT 1 FROM journal_entry_lines x WHERE x.journal_entry_id = je.id);
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT je.id, r.company_id, r.acc_obe, 'none', NULL, GREATEST(-r.diff, 0), GREATEST(r.diff, 0), 'Opening Balance Equity (revaluation)'
  FROM journal_entries je JOIN v10_reval r ON r.company_id = je.company_id
 WHERE je.reference_type = 'stock_revaluation' AND ABS(r.diff) >= 0.00005
   AND (SELECT COUNT(*) FROM journal_entry_lines x WHERE x.journal_entry_id = je.id) = 1;
DROP TEMPORARY TABLE IF EXISTS v10_reval;

-- =============================================================================
-- 0.6  PURCHASE-RETURN CAPS (PUR-01, PUR-02)
-- =============================================================================
CALL mdms_v10_add_col('quick_purchase_items', 'returned_qty', "DECIMAL(14,4) NOT NULL DEFAULT 0.0000 AFTER `base_qty`");
CALL mdms_v10_add_col('purchase_returns', 'quick_purchase_id', "INT(10) UNSIGNED NULL DEFAULT NULL AFTER `purchase_order_id`");
CALL mdms_v10_add_index('purchase_returns', 'idx_pr_quick_purchase', '`quick_purchase_id`');

-- =============================================================================
-- 0.8  INDEXES, COMPANY FKs, DECIMAL STANDARD, LEGACY REPAIR (DB-07, DB-08, DB-09, DB-12)
-- =============================================================================
CALL mdms_v10_add_index('journal_entries',     'idx_je_company_date',   '`company_id`, `entry_date`');
CALL mdms_v10_add_index('payments',            'idx_pay_company_date',  '`company_id`, `payment_date`');
CALL mdms_v10_add_index('cash_bank_vouchers',  'idx_cbv_company_date',  '`company_id`, `voucher_date`');
CALL mdms_v10_add_index('sales_orders',        'idx_so_company_date',   '`company_id`, `order_date`');
CALL mdms_v10_add_index('purchase_orders',     'idx_po_company_date',   '`company_id`, `po_date`');
CALL mdms_v10_add_index('quotations',          'idx_qt_company_date',   '`company_id`, `quotation_date`');
CALL mdms_v10_add_index('quick_purchases',     'idx_qp_company_date',   '`company_id`, `purchase_date`');
CALL mdms_v10_add_index('sales_returns',       'idx_sr_company_date',   '`company_id`, `return_date`');
CALL mdms_v10_add_index('purchase_returns',    'idx_prt_company_date',  '`company_id`, `return_date`');
CALL mdms_v10_add_index('manifests',           'idx_man_company_date',  '`company_id`, `manifest_date`');
CALL mdms_v10_add_index('vehicle_expenses',    'idx_vexp_company',      '`company_id`, `expense_date`');
CALL mdms_v10_add_index('journal_entry_lines', 'idx_jel_company_account', '`company_id`, `account_id`');
CALL mdms_v10_add_index('journal_entry_lines', 'idx_jel_company_entity',  '`company_id`, `entity_type`, `entity_id`');

-- Dead schema (0 rows, no code) — dropped before FKs so they are not linked
DROP TABLE IF EXISTS bank_reconciliation_sessions;
DROP TABLE IF EXISTS tax_engine_config;
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'trial_ends_at');
SET @q = IF(@has_col > 0, 'ALTER TABLE companies DROP COLUMN trial_ends_at', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

-- Platform audit rows of deleted tenants keep their history with company_id = NULL
UPDATE audit_logs a LEFT JOIN companies c ON c.id = a.company_id SET a.company_id = NULL
 WHERE a.company_id IS NOT NULL AND c.id IS NULL;
CALL mdms_v10_company_fk('audit_logs');
CALL mdms_v10_company_fk('purchase_returns');
CALL mdms_v10_company_fk('routes');
CALL mdms_v10_company_fk('price_lists');
CALL mdms_v10_company_fk('stock_transfers');
CALL mdms_v10_company_fk('sales_orders');
CALL mdms_v10_company_fk('cycle_counts');
CALL mdms_v10_company_fk('purchase_orders');
CALL mdms_v10_company_fk('journal_entry_lines');
CALL mdms_v10_company_fk('credit_debit_notes');
CALL mdms_v10_company_fk('quotations');
CALL mdms_v10_company_fk('chart_of_accounts');
CALL mdms_v10_company_fk('discount_schemes');
CALL mdms_v10_company_fk('quick_purchases');
CALL mdms_v10_company_fk('company_features');
CALL mdms_v10_company_fk('areas');
CALL mdms_v10_company_fk('journal_entries');
CALL mdms_v10_company_fk('vehicle_expenses');
CALL mdms_v10_company_fk('stock_adjustments');

-- Quantities & unit prices DECIMAL(14,4); money totals DECIMAL(14,2)
CALL mdms_v10_decimal('invoice_items',        'bonus_qty',              'decimal(14,4)');
CALL mdms_v10_decimal('quotation_items',      'bonus_qty',              'decimal(14,4)');
CALL mdms_v10_decimal('sales_order_items',    'bonus_qty',              'decimal(14,4)');
CALL mdms_v10_decimal('sales_order_items',    'invoiced_qty',           'decimal(14,4)');
CALL mdms_v10_decimal('sales_order_items',    'invoiced_bonus_qty',     'decimal(14,4)');
CALL mdms_v10_decimal('discount_schemes',     'threshold_qty',          'decimal(14,4)');
CALL mdms_v10_decimal('discount_schemes',     'reward_bonus_qty',       'decimal(14,4)');
CALL mdms_v10_decimal('quick_purchase_items', 'base_qty',               'decimal(14,4)');
CALL mdms_v10_decimal('quick_purchase_items', 'bonus_qty',              'decimal(14,4)');
CALL mdms_v10_decimal('quick_purchase_items', 'std_discount_amount',    'decimal(14,2)');
CALL mdms_v10_decimal('quick_purchase_items', 'extra_discount_amount',  'decimal(14,2)');
CALL mdms_v10_decimal('quick_purchase_items', 'gst_amount',             'decimal(14,2)');
CALL mdms_v10_decimal('quick_purchase_items', 'further_tax_amount',     'decimal(14,2)');
CALL mdms_v10_decimal('quick_purchase_items', 'wht_amount',             'decimal(14,2)');
CALL mdms_v10_decimal('purchase_order_items', 'qty',                    'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'base_qty',               'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'bonus_qty',              'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'loose_qty',              'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'received_qty',           'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'returned_qty',           'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'cost_price',             'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'net_unit_price',         'decimal(14,4)');
CALL mdms_v10_decimal('purchase_order_items', 'discount_amount',        'decimal(14,2)');
CALL mdms_v10_decimal('purchase_order_items', 'tax_amount',             'decimal(14,2)');
CALL mdms_v10_decimal('purchase_order_items', 'wht_amount',             'decimal(14,2)');
CALL mdms_v10_decimal('purchase_order_items', 'total_price',            'decimal(14,2)');
CALL mdms_v10_decimal('purchase_orders',      'subtotal',               'decimal(14,2)');
CALL mdms_v10_decimal('purchase_orders',      'discount_amount',        'decimal(14,2)');
CALL mdms_v10_decimal('purchase_orders',      'tax_amount',             'decimal(14,2)');
CALL mdms_v10_decimal('purchase_orders',      'total_amount',           'decimal(14,2)');
CALL mdms_v10_decimal('purchase_returns',     'total_amount',           'decimal(14,2)');
CALL mdms_v10_decimal('purchase_return_items','quantity',               'decimal(14,4)');
CALL mdms_v10_decimal('purchase_return_items','unit_price',             'decimal(14,4)');
CALL mdms_v10_decimal('purchase_return_items','subtotal',               'decimal(14,2)');
CALL mdms_v10_decimal('purchase_return_items','tax_amount',             'decimal(14,2)');
CALL mdms_v10_decimal('purchase_return_items','discount_amount',        'decimal(14,2)');
CALL mdms_v10_decimal('credit_debit_notes',   'amount',                 'decimal(14,2)');
CALL mdms_v10_decimal('customers',            'credit_limit',           'decimal(14,2)');
CALL mdms_v10_decimal('vehicle_expenses',     'amount',                 'decimal(14,2)');
CALL mdms_v10_decimal('manifests',            'expected_cash_total',    'decimal(14,2)');
CALL mdms_v10_decimal('manifests',            'collected_cash_total',   'decimal(14,2)');
CALL mdms_v10_decimal('manifests',            'variance_amount',        'decimal(14,2)');
CALL mdms_v10_decimal('manifest_items',       'delivered_amount',       'decimal(14,2)');
CALL mdms_v10_decimal('manifest_items',       'returned_amount',        'decimal(14,2)');
CALL mdms_v10_decimal('sales_returns',        'total_amount',           'decimal(14,2)');
CALL mdms_v10_decimal('sales_return_items',   'amount',                 'decimal(14,4)');

-- DB-12: booker assignments whose area does not own the route (legacy row #3)
UPDATE booker_assignments ba
JOIN routes r ON r.id = ba.route_id AND r.company_id = ba.company_id
SET ba.area_id = r.area_id
WHERE ba.route_id IS NOT NULL AND (ba.area_id IS NULL OR ba.area_id <> r.area_id);

DROP PROCEDURE IF EXISTS mdms_v10_add_col;
DROP PROCEDURE IF EXISTS mdms_v10_add_index;
DROP PROCEDURE IF EXISTS mdms_v10_decimal;
DROP PROCEDURE IF EXISTS mdms_v10_company_fk;
