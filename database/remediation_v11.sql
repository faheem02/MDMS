-- =============================================================================
-- Banam Khata — remediation_v11.sql  (Phase 1A: Expenses, Vouchers, Cash Book, Day Close)
-- Idempotent: safe to run any number of times (MySQL 8 / MariaDB 10.x).
-- Requires remediation_v10.sql (package_features, feature_flags.category/default_value).
-- =============================================================================
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS mdms_v11_add_col;
DELIMITER $$
CREATE PROCEDURE mdms_v11_add_col(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col) THEN
    SET @s = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_col, '` ', p_ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- -----------------------------------------------------------------------------
-- 1. Toggle registry: new switches + package mapping (LAW 2)
-- -----------------------------------------------------------------------------
INSERT INTO feature_flags (feature_key, module_key, requires_module, category, requires_flag, default_value, name, description, default_tier) VALUES
 ('expenses',             'accounting_basic', 'accounting_basic', 'feature', NULL, NULL, 'Shop Expenses',             'Daily shop expense entry (Dr 6xxx / Cr Cash or Bank).', 1),
 ('cash_book',            'accounting_basic', 'accounting_basic', 'feature', NULL, NULL, 'Cash Book (Roznaamcha)',    'Daily cash book, physical cash count and over/short.', 1),
 ('vouchers_full',        'accounting_basic', 'accounting_basic', 'feature', NULL, NULL, 'Contra, Drawings & Journal', 'Cash<->Bank contra, owner drawings and owner manual journal vouchers.', 2),
 ('day_close_lock',       'core',             NULL,               'feature', NULL, NULL, 'Day Close / Period Lock',   'Owner can lock books through a date (companies.books_locked_until).', 1),
 ('cashbook_title_label', 'accounting_basic', 'accounting_basic', 'label',   'cash_book', 'Cash Book (Roznaamcha)', 'Cash Book Screen Title', 'Configurable heading of the Cash Book screen.', 1)
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key), requires_module = VALUES(requires_module), category = VALUES(category),
  requires_flag = VALUES(requires_flag), default_value = VALUES(default_value), name = VALUES(name),
  description = VALUES(description), default_tier = VALUES(default_tier);

INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT p.`key`, f.k
  FROM packages p
  JOIN (SELECT 'expenses' k UNION ALL SELECT 'cash_book' UNION ALL SELECT 'day_close_lock' UNION ALL SELECT 'cashbook_title_label') f
 WHERE p.`key` IN ('tier1', 'tier2', 'tier3');
INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT p.`key`, 'vouchers_full' FROM packages p WHERE p.`key` IN ('tier2', 'tier3');

-- Existing companies: switch the new flags on per their package (custom/no package => tier1 set).
-- INSERT IGNORE keeps any later Super Admin choice intact on re-runs.
INSERT IGNORE INTO company_features (company_id, feature_key, is_active)
SELECT c.id, f.feature_key,
       EXISTS (SELECT 1 FROM package_features pf
                WHERE pf.package_key = COALESCE(c.package_key, 'tier1') AND pf.feature_key = f.feature_key)
  FROM companies c
  JOIN feature_flags f ON f.feature_key IN ('expenses', 'cash_book', 'vouchers_full', 'day_close_lock', 'cashbook_title_label');

-- -----------------------------------------------------------------------------
-- 2. Schema extensions
-- -----------------------------------------------------------------------------
CALL mdms_v11_add_col('companies', 'books_locked_until', 'DATE NULL DEFAULT NULL');

-- voucher_type: keep legacy values, add expense / contra / drawings
ALTER TABLE cash_bank_vouchers
  MODIFY COLUMN voucher_type ENUM('receipt','payment','journal','capital_injection','expense','contra','drawings') NOT NULL;
-- entity_type / entity_id nullable for non-party vouchers (legacy 'none' still valid)
ALTER TABLE cash_bank_vouchers
  MODIFY COLUMN entity_type ENUM('customer','supplier','none') NULL DEFAULT NULL,
  MODIFY COLUMN entity_id INT UNSIGNED NULL DEFAULT NULL;
-- contra needs the counter account on the voucher row (account_id = credited side)
CALL mdms_v11_add_col('cash_bank_vouchers', 'contra_account_id', 'INT UNSIGNED NULL DEFAULT NULL AFTER account_id');
CALL mdms_v11_add_col('cash_bank_vouchers', 'journal_entry_id', 'INT UNSIGNED NULL DEFAULT NULL');

-- -----------------------------------------------------------------------------
-- 3. Chart of accounts: expense, drawings and over/short accounts for every company
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active)
SELECT c.id, a.code, a.nm, a.tp, 1, 1
  FROM companies c
  JOIN (SELECT '3200' code, 'Owner Drawings' nm, 'Equity' tp
        UNION ALL SELECT '6000', 'General Expenses',         'Expense'
        UNION ALL SELECT '6110', 'Shop Rent',                'Expense'
        UNION ALL SELECT '6120', 'Salaries & Wages',         'Expense'
        UNION ALL SELECT '6130', 'Electricity & Utilities',  'Expense'
        UNION ALL SELECT '6140', 'Freight & Transport',      'Expense'
        UNION ALL SELECT '6150', 'Tea, Stationery & Misc',   'Expense'
        UNION ALL SELECT '6900', 'Cash Over/Short',          'Expense') a;

-- Read path for the cash book (company, account, date)
SET @has_idx := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cash_bank_vouchers' AND INDEX_NAME = 'idx_cbv_company_type_date');
SET @s := IF(@has_idx = 0, 'ALTER TABLE cash_bank_vouchers ADD INDEX idx_cbv_company_type_date (company_id, voucher_type, voucher_date)', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

DROP PROCEDURE IF EXISTS mdms_v11_add_col;
