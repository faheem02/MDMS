-- =============================================================================
-- Banam Khata — remediation_v14.sql  (Build v13.2: financial forensic + Tier 1 deep-audit fixes)
-- Idempotent (MySQL 8 / MariaDB 10.4+). Requires remediation_v10 … v13. No definer clauses.
-- Run it as many times as you like; every step checks before it changes anything.
-- =============================================================================
SET NAMES utf8mb4;
SET @mdms_allow_system_op = 1;   -- v14: lets this migration pass the journal immutability triggers

DROP PROCEDURE IF EXISTS mdms_v14_add_col;
DELIMITER $$
CREATE PROCEDURE mdms_v14_add_col(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_col, '` ', p_ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

DROP PROCEDURE IF EXISTS mdms_v14_add_idx;
DELIMITER $$
CREATE PROCEDURE mdms_v14_add_idx(IN p_table VARCHAR(64), IN p_name VARCHAR(64), IN p_cols TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_name) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD INDEX `', p_name, '` (', p_cols, ')');
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- -----------------------------------------------------------------------------
-- PHASE A — moving-average costing core
-- FIN-L3: 5110 Inventory Rounding for every company (rounding never pollutes 5100 shrinkage)
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active)
SELECT c.id, '5110', 'Inventory Rounding', 'Expense', 1, 1 FROM companies c;

-- FIN-H1/H2/L1: a ledger row that carries a sweep / variance / true-up stores the 8-dp unit cost whose
-- ROUND(qty x unit_cost, 4) equals the row value exactly (stock ledger == GL 1300 to 0.0000).
-- Widening DECIMAL(14,4) -> DECIMAL(18,8) is lossless.
SET @t = (SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_ledger' AND COLUMN_NAME = 'unit_cost' AND NUMERIC_SCALE = 8);
SET @s = IF(@t IS NULL, 'ALTER TABLE stock_ledger MODIFY unit_cost DECIMAL(18,8) NULL DEFAULT NULL', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- -----------------------------------------------------------------------------
-- PHASE B — business dates, immutability / reversal columns
-- FIN-M3: stock_ledger.movement_date = the document's business date (TB inventory tie-out uses it)
-- -----------------------------------------------------------------------------
CALL mdms_v14_add_col('stock_ledger', 'movement_date', 'DATE NULL DEFAULT NULL AFTER `created_at`');
UPDATE stock_ledger SET movement_date = DATE(created_at) WHERE movement_date IS NULL;
CALL mdms_v14_add_idx('stock_ledger', 'idx_sl_company_movement_date', '`company_id`, `movement_date`');
CALL mdms_v14_add_idx('stock_ledger', 'idx_sl_company_product', '`company_id`, `product_id`');

-- FIN-M5: payments are never deleted — voided rows keep their history
CALL mdms_v14_add_col('payments', 'status', "ENUM('active','voided') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'active'");
CALL mdms_v14_add_col('payments', 'voided_at', 'DATETIME NULL DEFAULT NULL');
CALL mdms_v14_add_col('payments', 'void_je_id', 'BIGINT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v14_add_idx('payments', 'idx_pay_status', '`company_id`, `status`');

-- FIN-M5: invoice settlement vouchers are linked by invoice_id (never by memo text)
CALL mdms_v14_add_col('cash_bank_vouchers', 'invoice_id', 'INT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v14_add_idx('cash_bank_vouchers', 'idx_cbv_invoice', '`company_id`, `invoice_id`');
UPDATE cash_bank_vouchers v
  JOIN invoices i ON i.company_id = v.company_id AND i.invoice_number = v.reference_no
   SET v.invoice_id = i.id
 WHERE v.invoice_id IS NULL AND v.voucher_type = 'receipt'
   AND (v.memo LIKE 'Direct Invoice Upfront Payment%' OR v.memo LIKE 'Walk-in % sale%');

-- T1-H2: quick purchases can be voided (status + reversal link)
CALL mdms_v14_add_col('quick_purchases', 'status', "ENUM('posted','void') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'posted'");
CALL mdms_v14_add_col('quick_purchases', 'voided_at', 'DATETIME NULL DEFAULT NULL');
CALL mdms_v14_add_col('quick_purchases', 'void_je_id', 'BIGINT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v14_add_col('quick_purchases', 'bank_account_id', 'INT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v14_add_col('quick_purchases', 'payment_method', "VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL");

-- T1-M5: draft sales returns can be cancelled
SET @e = (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_returns' AND COLUMN_NAME = 'status');
SET @s = IF(@e NOT LIKE '%cancelled%', "ALTER TABLE sales_returns MODIFY status ENUM('draft','posted','reversed','cancelled') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT 'draft'", 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- T1-M7: every customer / supplier payment row knows its receipt voucher (multi-invoice FIFO receipts
-- are reversed as one group). Legacy rows are linked where the history makes it certain.
CALL mdms_v14_add_col('payments', 'voucher_id', 'BIGINT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v14_add_idx('payments', 'idx_pay_voucher', '`company_id`, `voucher_id`');
UPDATE payments p JOIN cash_bank_vouchers v ON v.company_id = p.company_id
       AND v.id = CAST(REGEXP_SUBSTR(p.notes, '(?<=Customer Payment #)[0-9]+') AS UNSIGNED)
   SET p.voucher_id = v.id WHERE p.voucher_id IS NULL AND p.notes REGEXP 'Customer Payment #[0-9]+';
UPDATE payments p JOIN cash_bank_vouchers v ON v.company_id = p.company_id
       AND v.id = CAST(REGEXP_SUBSTR(p.notes, '(?<=Voucher #)[0-9]+') AS UNSIGNED)
   SET p.voucher_id = v.id WHERE p.voucher_id IS NULL AND p.notes REGEXP '^Voucher #[0-9]+';
UPDATE payments p JOIN cash_bank_vouchers v ON v.company_id = p.company_id
       AND v.id = CAST(SUBSTRING(p.reference, 4) AS UNSIGNED)
   SET p.voucher_id = v.id WHERE p.voucher_id IS NULL AND p.reference REGEXP '^CR-[0-9]+$';
-- invoice-modal payments: exactly one receipt voucher with the same invoice, customer, date and amount
UPDATE payments p
  JOIN invoices i ON i.id = p.invoice_id AND i.company_id = p.company_id
  JOIN cash_bank_vouchers v ON v.company_id = p.company_id AND v.voucher_type = 'receipt' AND v.entity_type = 'customer'
       AND v.entity_id = p.customer_id AND v.reference_no = i.invoice_number AND v.voucher_date = p.payment_date AND v.amount = p.amount
   SET p.voucher_id = v.id
 WHERE p.voucher_id IS NULL
   AND (SELECT COUNT(*) FROM cash_bank_vouchers v2 WHERE v2.company_id = p.company_id AND v2.voucher_type = 'receipt'
         AND v2.entity_id = p.customer_id AND v2.reference_no = i.invoice_number AND v2.voucher_date = p.payment_date AND v2.amount = p.amount) = 1;

-- -----------------------------------------------------------------------------
-- PHASE D — T1-M6: one-time form nonces (a double-click / refresh can never post twice)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS form_nonces (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  nonce      CHAR(32) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_form_nonce (company_id, nonce),
  KEY idx_form_nonce_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── v14 Phase F (T1-H4): split Record-Expense and Pay-Supplier rights out of payments.create ──
INSERT INTO permissions (`key`, label, module_key)
SELECT 'expenses.create', 'Record Shop Expenses', 'accounting_basic' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE `key` = 'expenses.create');
INSERT INTO permissions (`key`, label, module_key)
SELECT 'suppliers.payment.create', 'Pay Suppliers', 'customers_suppliers' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE `key` = 'suppliers.payment.create');
-- backfill once: roles that could reach these pages before keep that right
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT DISTINCT rp.role_id, np.id
  FROM role_permissions rp JOIN permissions op ON op.id = rp.permission_id
  JOIN permissions np ON np.`key` = 'expenses.create'
 WHERE op.`key` = 'payments.create'
   AND NOT EXISTS (SELECT 1 FROM permissions x JOIN role_permissions y ON y.permission_id = x.id WHERE x.`key` = 'expenses.create');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT DISTINCT rp.role_id, np.id
  FROM role_permissions rp JOIN permissions op ON op.id = rp.permission_id
  JOIN permissions np ON np.`key` = 'suppliers.payment.create'
 WHERE op.`key` IN ('payments.create', 'purchases.quick_purchase.create', 'suppliers.create')
   AND NOT EXISTS (SELECT 1 FROM permissions x JOIN role_permissions y ON y.permission_id = x.id WHERE x.`key` = 'suppliers.payment.create');

-- ── v14 Phase F: packaging_uom flag (Pack UoM / Price Basis on the product form) ──
INSERT INTO feature_flags (feature_key, module_key, requires_module, category, requires_flag, default_value, name, description, default_tier)
SELECT 'packaging_uom', 'products', NULL, 'feature', NULL, NULL, 'Packaging Units (Box / Carton)',
       'Pack UoM, packaging factor and price basis on the product form. Stored pack data is kept when OFF; stock always moves in base units.', 2
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM feature_flags WHERE feature_key = 'packaging_uom');
INSERT INTO package_features (package_key, feature_key)
SELECT t.k, 'packaging_uom' FROM (SELECT 'tier2' AS k UNION ALL SELECT 'tier3') t
 WHERE NOT EXISTS (SELECT 1 FROM package_features pf WHERE pf.package_key = t.k AND pf.feature_key = 'packaging_uom');
INSERT INTO company_features (company_id, feature_key, is_active)
SELECT c.id, 'packaging_uom', IF(COALESCE(c.package_key, '') = 'tier1', 0, 1)
  FROM companies c
 WHERE NOT EXISTS (SELECT 1 FROM company_features cf WHERE cf.company_id = c.id AND cf.feature_key = 'packaging_uom');

-- ── v14 Phase F: plain feature labels; retire duplicate ledger switches ──
UPDATE feature_flags SET name = 'Sales Orders'      WHERE feature_key = 'sales_orders';
UPDATE feature_flags SET name = 'Stock Adjustments' WHERE feature_key = 'stock_adjustments';
DELETE FROM company_features WHERE feature_key IN ('customer_ledger', 'supplier_ledger');
DELETE FROM package_features WHERE feature_key IN ('customer_ledger', 'supplier_ledger');
DELETE FROM feature_flags    WHERE feature_key IN ('customer_ledger', 'supplier_ledger');

-- ══ v14 Phase G: company 1 (Demo Traders) legacy data clean-up — runs once (guarded by its own marker JE) ══
CALL mdms_v14_add_col('companies', 'books_start_date', 'DATE NULL DEFAULT NULL');

-- G1: link the 32 legacy cash/bank vouchers to the journal that already references them (exact, unique, amount-matched)
UPDATE cash_bank_vouchers v
  JOIN (SELECT v2.id AS vid, MIN(je.id) AS jid
          FROM cash_bank_vouchers v2
          JOIN journal_entries je ON je.company_id = v2.company_id AND je.reference_type = 'voucher'
                                 AND je.reference_id = v2.id AND je.entry_date = v2.voucher_date
         WHERE v2.journal_entry_id IS NULL
         GROUP BY v2.id HAVING COUNT(*) = 1) m ON m.vid = v.id
   SET v.journal_entry_id = m.jid;

DROP PROCEDURE IF EXISTS mdms_v14_legacy_g;
DELIMITER $$
CREATE PROCEDURE mdms_v14_legacy_g()
BEGIN
  DECLARE c_ok INT DEFAULT 0;
  DECLARE je1 BIGINT; DECLARE je2 BIGINT;
  DECLARE a6900 BIGINT; DECLARE a1290 BIGINT; DECLARE a6200 BIGINT; DECLARE a3100 BIGINT;
  DECLARE b1290 DECIMAL(18,4) DEFAULT 0; DECLARE b6200 DECIMAL(18,4) DEFAULT 0;
  SELECT COUNT(*) INTO c_ok FROM companies WHERE id = 1 AND name = 'Demo Traders Ltd.';
  IF c_ok = 1 AND NOT EXISTS (SELECT 1 FROM journal_entries WHERE company_id = 1 AND reference_type = 'legacy_cleanup_v14') THEN
    SELECT id INTO a6900 FROM chart_of_accounts WHERE company_id = 1 AND account_code = '6900' LIMIT 1;
    SELECT id INTO a1290 FROM chart_of_accounts WHERE company_id = 1 AND account_code = '1290' LIMIT 1;
    SELECT id INTO a6200 FROM chart_of_accounts WHERE company_id = 1 AND account_code = '6200' LIMIT 1;
    SELECT id INTO a3100 FROM chart_of_accounts WHERE company_id = 1 AND account_code = '3100' LIMIT 1;
    SELECT COALESCE(SUM(debit - credit), 0) INTO b1290 FROM journal_entry_lines WHERE company_id = 1 AND account_id = a1290;
    SELECT COALESCE(SUM(debit - credit), 0) INTO b6200 FROM journal_entry_lines WHERE company_id = 1 AND account_id = a6200;
    -- (1) Legacy walk-in suspense 1290 (650.91 Dr) written off — Dr 6900 / Cr 1290
    IF a6900 IS NOT NULL AND a1290 IS NOT NULL AND ROUND(b1290, 2) = 650.91 THEN
      INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by, created_at)
      VALUES (1, '2026-11-18', 'legacy_cleanup_v14', 1, 'Prior-period correction: clear legacy walk-in suspense (1290) — FIN-H5', NULL, NOW());
      SET je1 = LAST_INSERT_ID();
      INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, debit, credit, memo) VALUES
        (je1, 1, a6900, 650.91, 0, 'Legacy walk-in suspense written off'),
        (je1, 1, a1290, 0, 650.91, 'Legacy walk-in suspense written off');
      INSERT INTO audit_logs (company_id, action, entity_type, entity_id, new_data, created_at)
      VALUES (1, 'legacy_cleanup', 'journal_entry', je1, JSON_OBJECT('dr', '6900', 'cr', '1290', 'amount', 650.91, 'finding', 'FIN-H5'), NOW());
    END IF;
    -- (2) 239.00 posted to 6200 in error — reclass to Opening Balance Equity: Dr 6200 / Cr 3100
    IF a6200 IS NOT NULL AND a3100 IS NOT NULL AND ROUND(b6200, 2) = -239.00 THEN
      INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by, created_at)
      VALUES (1, '2026-11-18', 'legacy_cleanup_v14', 2, 'Prior-period correction: reclass 239.00 legacy 6200 credit to Opening Balance Equity — FIN-L2', NULL, NOW());
      SET je2 = LAST_INSERT_ID();
      INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, debit, credit, memo) VALUES
        (je2, 1, a6200, 239.00, 0, 'Legacy 6200 error reclassified'),
        (je2, 1, a3100, 0, 239.00, 'Legacy 6200 error reclassified');
      INSERT INTO audit_logs (company_id, action, entity_type, entity_id, new_data, created_at)
      VALUES (1, 'legacy_cleanup', 'journal_entry', je2, JSON_OBJECT('dr', '6200', 'cr', '3100', 'amount', 239.00, 'finding', 'FIN-L2'), NOW());
    END IF;
    -- (3) Supplier payment #19 (15.74) never reached the books (no journal, not in the supplier balance) → void with audit
    IF EXISTS (SELECT 1 FROM payments p WHERE p.id = 19 AND p.company_id = 1 AND p.status = 'active' AND p.supplier_id IS NOT NULL AND p.amount = 15.74
                 AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.company_id = 1 AND je.reference_type = 'supplier_payment' AND je.reference_id = 19)) THEN
      UPDATE payments SET status = 'voided', voided_at = NOW() WHERE id = 19 AND company_id = 1;
      INSERT INTO audit_logs (company_id, action, entity_type, entity_id, old_data, new_data, created_at)
      VALUES (1, 'legacy_cleanup', 'payment', 19, JSON_OBJECT('status', 'active', 'amount', 15.74),
              JSON_OBJECT('status', 'voided', 'reason', 'Unposted legacy supplier payment — never in the books'), NOW());
    END IF;
    -- (4) books start 19-Nov-2026; lock the corrected setup period only if the owner has not set a lock
    UPDATE companies SET books_start_date = '2026-11-19' WHERE id = 1 AND books_start_date IS NULL;
    UPDATE companies SET books_locked_until = '2026-11-18' WHERE id = 1 AND books_locked_until IS NULL;
    INSERT INTO audit_logs (company_id, action, entity_type, entity_id, new_data, created_at)
    VALUES (1, 'books_lock', 'company', 1, JSON_OBJECT('books_locked_until', (SELECT books_locked_until FROM companies WHERE id = 1), 'books_start_date', '2026-11-19', 'by', 'remediation_v14'), NOW());
  END IF;
END$$
DELIMITER ;
CALL mdms_v14_legacy_g();
DROP PROCEDURE IF EXISTS mdms_v14_legacy_g;

-- =============================================================================
-- PHASE D — FIN-L10: database-level immutability of posted accounting history (created LAST).
-- No definer clause. Every trigger refuses UPDATE / DELETE unless the session variable
-- @mdms_allow_system_op = 1, which is set ONLY by this migration and by admin/company_delete.php
-- (Super Admin tenant deletion, after authentication and the protected-company check).
-- journal_entries may still receive the one-time metadata fill the app performs:
-- manifest_id NULL → value and reference_id NULL/0 → value. Amounts, accounts, dates and tenants never change.
-- =============================================================================
DROP TRIGGER IF EXISTS trg_jel_no_update;
DROP TRIGGER IF EXISTS trg_jel_no_delete;
DROP TRIGGER IF EXISTS trg_sl_no_update;
DROP TRIGGER IF EXISTS trg_sl_no_delete;
DROP TRIGGER IF EXISTS trg_je_guard_update;
DROP TRIGGER IF EXISTS trg_je_no_delete;
DELIMITER $$
CREATE TRIGGER trg_jel_no_update BEFORE UPDATE ON journal_entry_lines FOR EACH ROW
BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable — post a reversing entry instead.';
  END IF;
END$$
CREATE TRIGGER trg_jel_no_delete BEFORE DELETE ON journal_entry_lines FOR EACH ROW
BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines cannot be deleted — post a reversing entry instead.';
  END IF;
END$$
CREATE TRIGGER trg_sl_no_update BEFORE UPDATE ON stock_ledger FOR EACH ROW
BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The stock ledger is immutable — post a correcting movement instead.';
  END IF;
END$$
CREATE TRIGGER trg_sl_no_delete BEFORE DELETE ON stock_ledger FOR EACH ROW
BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock ledger rows cannot be deleted — post a correcting movement instead.';
  END IF;
END$$
CREATE TRIGGER trg_je_guard_update BEFORE UPDATE ON journal_entries FOR EACH ROW
BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    IF NOT (NEW.company_id <=> OLD.company_id) OR NOT (NEW.entry_date <=> OLD.entry_date)
       OR NOT (NEW.reference_type <=> OLD.reference_type) OR NOT (NEW.created_by <=> OLD.created_by)
       OR NOT (NEW.created_at <=> OLD.created_at)
       OR (NOT (NEW.reference_id <=> OLD.reference_id) AND COALESCE(OLD.reference_id, 0) <> 0)
       OR (NOT (NEW.manifest_id <=> OLD.manifest_id) AND OLD.manifest_id IS NOT NULL) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable — only a one-time manifest / reference link may be filled.';
    END IF;
  END IF;
END$$
CREATE TRIGGER trg_je_no_delete BEFORE DELETE ON journal_entries FOR EACH ROW
BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries cannot be deleted — post a reversing entry instead.';
  END IF;
END$$
DELIMITER ;

SET @mdms_allow_system_op = 0;
DROP PROCEDURE IF EXISTS mdms_v14_add_col;
DROP PROCEDURE IF EXISTS mdms_v14_add_idx;
-- ============================== end of remediation_v14.sql ==============================
