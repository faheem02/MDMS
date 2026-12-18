-- =============================================================================
-- Banam Khata — remediation_v13.sql  (Phase 1C: small-shop stabilisation, toggle alignment,
-- header/footer notes, Dr/Cr + SO reconciliation, multi-bank / mobile-wallet accounting, RBAC)
-- Idempotent (MySQL 8 / MariaDB 10.4+). Requires remediation_v10, v11, v12.
-- =============================================================================
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS mdms_v13_add_col;
DELIMITER $$
CREATE PROCEDURE mdms_v13_add_col(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_col, '` ', p_ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

DROP PROCEDURE IF EXISTS mdms_v13_add_fk;
DELIMITER $$
CREATE PROCEDURE mdms_v13_add_fk(IN p_table VARCHAR(64), IN p_name VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
                  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND CONSTRAINT_NAME = p_name) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD CONSTRAINT `', p_name, '` ', p_ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- -----------------------------------------------------------------------------
-- Step 2: dedicated purchase_orders + quotations flags (Tier 2 & Custom; OFF in Tier 1)
-- Step 5: bank_accounts flag (all tiers)
-- -----------------------------------------------------------------------------
INSERT INTO feature_flags (feature_key, module_key, requires_module, category, requires_flag, default_value, name, description, default_tier) VALUES
 ('purchase_orders', 'procurement',      'procurement',      'feature', NULL, NULL, 'Purchase Orders',          'Purchase order create / approve / receive and the Purchase Orders list.', 2),
 ('quotations',      'sales',            'sales',            'feature', NULL, NULL, 'Quotations',               'Customer quotations (and Quotation → Sales Order conversion with Sales Orders ON).', 2),
 ('bank_accounts',   'accounting_basic', 'accounting_basic', 'feature', NULL, NULL, 'Banks & Mobile Wallets',   'Multiple bank / wallet accounts (102x) with opening balances and ledgers.', 1)
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key), requires_module = VALUES(requires_module), category = VALUES(category),
  name = VALUES(name), description = VALUES(description), default_tier = VALUES(default_tier);

INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT p.`key`, f.k FROM packages p
  JOIN (SELECT 'purchase_orders' k UNION ALL SELECT 'quotations') f
 WHERE p.`key` IN ('tier2', 'tier3');
DELETE FROM package_features WHERE package_key = 'tier1' AND feature_key IN ('purchase_orders', 'quotations');
INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT p.`key`, 'bank_accounts' FROM packages p WHERE p.`key` IN ('tier1', 'tier2', 'tier3');

-- Existing companies: rows per their package (INSERT IGNORE keeps later Super Admin choices)
INSERT IGNORE INTO company_features (company_id, feature_key, is_active)
SELECT c.id, f.feature_key,
       EXISTS (SELECT 1 FROM package_features pf
                WHERE pf.package_key = COALESCE(c.package_key, 'tier1') AND pf.feature_key = f.feature_key)
  FROM companies c
  JOIN feature_flags f ON f.feature_key IN ('purchase_orders', 'quotations', 'bank_accounts');

-- ---------------------------------------------------------------------------
-- Step 4: reconcile SO lines with the invoices raised from them.
-- Legacy SO→invoice conversions (incl. SO-20260916-0002 → INV-20260916-046) set
-- invoices.sales_order_id but never linked the lines or wrote invoiced_qty.
-- Link by product only where the SO has exactly one line for that product.
-- ---------------------------------------------------------------------------
UPDATE invoice_items ii
  JOIN invoices i ON i.id = ii.invoice_id AND i.sales_order_id IS NOT NULL AND i.status <> 'void'
  JOIN sales_orders so ON so.id = i.sales_order_id AND so.company_id = i.company_id
  JOIN sales_order_items soi ON soi.sales_order_id = so.id AND soi.product_id = ii.product_id
   SET ii.sales_order_item_id = soi.id
 WHERE ii.sales_order_item_id IS NULL
   AND (SELECT COUNT(*) FROM sales_order_items x WHERE x.sales_order_id = so.id AND x.product_id = ii.product_id) = 1;

UPDATE sales_order_items soi
  JOIN (SELECT ii.sales_order_item_id sid, SUM(ii.qty) q, SUM(ii.bonus_qty) b
          FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id AND i.status <> 'void'
         WHERE ii.sales_order_item_id IS NOT NULL GROUP BY ii.sales_order_item_id) t ON t.sid = soi.id
   SET soi.invoiced_qty = LEAST(soi.qty, t.q), soi.invoiced_bonus_qty = LEAST(soi.bonus_qty, t.b)
 WHERE soi.invoiced_qty < LEAST(soi.qty, t.q) OR soi.invoiced_bonus_qty < LEAST(soi.bonus_qty, t.b);

-- Status = fulfilled when every line is invoiced; partially_invoiced only when 0 < invoiced < ordered
UPDATE sales_orders so
  JOIN (SELECT sales_order_id, SUM(qty) o, SUM(LEAST(invoiced_qty, qty)) v FROM sales_order_items GROUP BY sales_order_id) t
    ON t.sales_order_id = so.id
   SET so.status = CASE WHEN t.v >= t.o - 0.0001 THEN 'fulfilled' WHEN t.v > 0.0001 THEN 'partially_invoiced' ELSE 'confirmed' END
 WHERE so.status = 'partially_invoiced';

-- Legacy voucher #1 has an empty voucher_type: normalise to capital_injection (its JE is Dr cash / Cr capital)
UPDATE cash_bank_vouchers SET voucher_type = 'capital_injection' WHERE id = 1 AND (voucher_type = '' OR voucher_type IS NULL);

-- ---------------------------------------------------------------------------
-- Step 5: multiple bank / mobile-wallet accounts. Each row owns exactly one
-- 102x Chart-of-Accounts asset (1020, 1021, …; 1015 stays Cash-in-Transit).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bank_accounts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id      INT UNSIGNED NOT NULL,
  account_id      INT UNSIGNED NOT NULL,
  bank_name       VARCHAR(120) NOT NULL,
  account_title   VARCHAR(150) NULL,
  account_number  VARCHAR(60)  NULL,
  account_type    ENUM('bank','mobile_wallet','other') NOT NULL DEFAULT 'bank',
  opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  opening_date    DATE NULL,
  notes           VARCHAR(255) NULL,
  is_default      TINYINT(1) NOT NULL DEFAULT 0,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bank_company_account (company_id, account_id),
  UNIQUE KEY uq_bank_account (account_id),
  KEY idx_bank_company_active (company_id, is_active),
  CONSTRAINT fk_bank_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE RESTRICT,
  CONSTRAINT fk_bank_coa     FOREIGN KEY (account_id) REFERENCES chart_of_accounts (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL mdms_v13_add_col('invoices',           'bank_account_id', 'INT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v13_add_col('payments',           'bank_account_id', 'INT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v13_add_col('cash_bank_vouchers', 'bank_account_id', 'INT UNSIGNED NULL DEFAULT NULL');
CALL mdms_v13_add_fk('invoices',           'fk_inv_bank_account', 'FOREIGN KEY (bank_account_id) REFERENCES bank_accounts (id) ON DELETE RESTRICT');
CALL mdms_v13_add_fk('payments',           'fk_pay_bank_account', 'FOREIGN KEY (bank_account_id) REFERENCES bank_accounts (id) ON DELETE RESTRICT');
CALL mdms_v13_add_fk('cash_bank_vouchers', 'fk_cbv_bank_account', 'FOREIGN KEY (bank_account_id) REFERENCES bank_accounts (id) ON DELETE RESTRICT');


-- ---------------------------------------------------------------------------
-- Step 7 (T7-01, approved): reverse duplicate Sales Return #2 on Invoice #46.
-- Invoice line #47 sold 1 unit but SR-000001 and SR-000002 each returned 1.
-- One balanced correcting JE (Dr 1200 customer / Cr 6100; Dr 5000 / Cr 1300 at
-- the original return cost), stock back out, line returned_qty 2 → 1, cached
-- customer balance, audit row. Runs once (guarded); history rows are kept and
-- SR-000002 is marked 'reversed'.
-- ---------------------------------------------------------------------------
ALTER TABLE sales_returns MODIFY status ENUM('draft','posted','reversed') NULL DEFAULT 'draft';

SET @sr := 2, @ii := 47;
SET @r2 := (SELECT COUNT(*) FROM sales_returns sr
              JOIN sales_return_items sri ON sri.sales_return_id = sr.id AND sri.invoice_item_id = @ii
              JOIN invoice_items ii ON ii.id = @ii AND ii.returned_qty > ii.qty + 0.0001
             WHERE sr.id = @sr AND sr.status = 'posted'
               AND NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.company_id = sr.company_id
                                  AND j.reference_type = 'sales_return_reversal' AND j.reference_id = @sr));
SELECT sr.company_id, i.customer_id, sri.product_id, sri.qty, sri.amount
  INTO @rc, @rcust, @rpid, @rqty, @ramt
  FROM sales_returns sr JOIN invoices i ON i.id = sr.invoice_id
  JOIN sales_return_items sri ON sri.sales_return_id = sr.id AND sri.invoice_item_id = @ii
 WHERE sr.id = @sr LIMIT 1;
SELECT warehouse_id, unit_cost INTO @rwh, @ruc FROM stock_ledger
 WHERE ref_type = 'sales_return' AND ref_id = @sr AND product_id = @rpid ORDER BY id LIMIT 1;
SET @rval := ROUND(@rqty * @ruc, 4);

INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by)
SELECT @rc, CURDATE(), 'sales_return_reversal', @sr, 'Reversal of duplicate Sales Return SR-000002 (Invoice #46)', NULL FROM DUAL WHERE @r2 = 1;
SET @rje := IF(@r2 = 1, LAST_INSERT_ID(), NULL);
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT @rje, @rc, a.id, x.et, x.eid, x.dr, x.cr, x.memo
  FROM (SELECT '1200' code, 'customer' et, @rcust eid, @ramt dr, 0 cr, 'AR restored — duplicate return SR-000002 reversed' memo
        UNION ALL SELECT '6100', 'none', NULL, 0, @ramt, 'Sales returns reversal — SR-000002'
        UNION ALL SELECT '5000', 'none', NULL, @rval, 0, 'COGS restored — SR-000002 reversal'
        UNION ALL SELECT '1300', 'none', NULL, 0, @rval, 'Inventory out — SR-000002 reversal') x
  JOIN chart_of_accounts a ON a.company_id = @rc AND a.account_code = x.code
 WHERE @r2 = 1 AND (x.dr > 0 OR x.cr > 0);
INSERT INTO stock_ledger (company_id, product_id, warehouse_id, type, qty_in, qty_out, balance_after, unit_cost, ref_type, ref_id, notes, created_by)
SELECT @rc, @rpid, @rwh, 'adjustment_out', 0, @rqty, sl.qty_on_hand - @rqty, @ruc, 'sales_return_reversal', @sr, 'Duplicate return SR-000002 reversed (v13)', NULL
  FROM stock_levels sl WHERE @r2 = 1 AND sl.company_id = @rc AND sl.product_id = @rpid AND sl.warehouse_id = @rwh;
UPDATE stock_levels SET qty_on_hand = qty_on_hand - @rqty WHERE @r2 = 1 AND company_id = @rc AND product_id = @rpid AND warehouse_id = @rwh;
UPDATE products p
  JOIN (SELECT product_id, SUM(ROUND((qty_in - qty_out) * COALESCE(unit_cost, 0), 4)) v, SUM(qty_in - qty_out) q
          FROM stock_ledger WHERE company_id = @rc AND product_id = @rpid GROUP BY product_id) t ON t.product_id = p.id
   SET p.avg_cost = ROUND(t.v / t.q, 4)
 WHERE @r2 = 1 AND t.q > 0.0001;
UPDATE invoice_items SET returned_qty = returned_qty - @rqty WHERE @r2 = 1 AND id = @ii;
UPDATE sales_returns SET status = 'reversed' WHERE @r2 = 1 AND id = @sr;
UPDATE customers SET balance = balance + @ramt WHERE @r2 = 1 AND id = @rcust AND company_id = @rc;
INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, old_data, new_data)
SELECT @rc, NULL, 'sales_return_reverse', 'sales_return', @sr, JSON_OBJECT('status', 'posted', 'invoice_item_returned_qty', 2),
       JSON_OBJECT('status', 'reversed', 'invoice_item_returned_qty', 1, 'je', @rje, 'amount', @ramt, 'cost', @rval, 'source', 'remediation_v13')
  FROM DUAL WHERE @r2 = 1;

-- ---------------------------------------------------------------------------
-- Step 1 (T1-07): one-time inventory true-up so GL 1300 equals the 4-dp stock
-- ledger value to 0.0000 (contra 5100). Runs last, once per company.
-- v13.1: computed into a temp table (no memo parsing). Expected on mdms_db (92):
--   ledger 12,356.1887 − GL 12,356.1802 = +0.0085 → Dr 1300 / Cr 5100 0.0085
--   (the SR-000002 reversal moves 1300 and the ledger by the same 50.0000).
-- ---------------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS v13_trueup;
CREATE TEMPORARY TABLE v13_trueup AS
SELECT c.id AS company_id,
       ROUND(COALESCE((SELECT SUM(ROUND((sl.qty_in - sl.qty_out) * COALESCE(sl.unit_cost, 0), 4)) FROM stock_ledger sl WHERE sl.company_id = c.id), 0)
           - COALESCE((SELECT SUM(l.debit - l.credit) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
                        WHERE l.company_id = c.id AND a.account_code = '1300'), 0), 4) AS diff,
       (SELECT id FROM chart_of_accounts WHERE company_id = c.id AND account_code = '1300') AS acc_inv,
       (SELECT id FROM chart_of_accounts WHERE company_id = c.id AND account_code = '5100') AS acc_loss
  FROM companies c
 WHERE NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.company_id = c.id AND j.reference_type = 'inventory_trueup' AND j.reference_id = 13);
DELETE FROM v13_trueup WHERE ABS(diff) < 0.00005 OR acc_inv IS NULL OR acc_loss IS NULL;

INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by)
SELECT company_id, CURDATE(), 'inventory_trueup', 13, CONCAT('v13 inventory rounding true-up ', diff), NULL FROM v13_trueup;
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT j.id, t.company_id, t.acc_inv, 'none', NULL, GREATEST(t.diff, 0), GREATEST(-t.diff, 0), 'v13 inventory rounding true-up'
  FROM v13_trueup t JOIN journal_entries j ON j.company_id = t.company_id AND j.reference_type = 'inventory_trueup' AND j.reference_id = 13
 WHERE NOT EXISTS (SELECT 1 FROM journal_entry_lines x WHERE x.journal_entry_id = j.id);
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT j.id, t.company_id, t.acc_loss, 'none', NULL, GREATEST(-t.diff, 0), GREATEST(t.diff, 0), 'v13 inventory rounding true-up'
  FROM v13_trueup t JOIN journal_entries j ON j.company_id = t.company_id AND j.reference_type = 'inventory_trueup' AND j.reference_id = 13
 WHERE (SELECT COUNT(*) FROM journal_entry_lines x WHERE x.journal_entry_id = j.id) = 1;
DROP TEMPORARY TABLE IF EXISTS v13_trueup;

DROP PROCEDURE IF EXISTS mdms_v13_add_fk;
DROP PROCEDURE IF EXISTS mdms_v13_add_col;
