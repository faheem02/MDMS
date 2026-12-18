-- =============================================================================
-- Migration: 028_phase7_tier3_coa.sql
-- Phase 7.1 - Tier 3 Chart of Accounts Expansion
-- Description: Expands the `type` ENUM with Contra-Revenue, Contra-Expense,
--              and Other; then seeds five new system accounts into company_id=1
--              (master template) and backfills all other active companies.
-- =============================================================================

-- Step 2A: Safely expand the `type` ENUM without dropping existing values
ALTER TABLE `chart_of_accounts`
    MODIFY COLUMN `type`
        ENUM('Asset','Liability','Equity','Revenue','Expense','Contra-Revenue','Contra-Expense','Other')
        NOT NULL;

-- Step 2C-i: Seed master template (company_id = 1)
INSERT INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT 1, '1015', 'Petty Cash / Cash in Hand (Branch)', 'Asset', 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `chart_of_accounts` WHERE `company_id` = 1 AND `account_code` = '1015'
);

INSERT INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT 1, '1160', 'Other Receivables', 'Asset', 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `chart_of_accounts` WHERE `company_id` = 1 AND `account_code` = '1160'
);

INSERT INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT 1, '4900', 'Sales Returns & Allowances', 'Contra-Revenue', 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `chart_of_accounts` WHERE `company_id` = 1 AND `account_code` = '4900'
);

INSERT INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT 1, '5900', 'Purchase Returns & Allowances', 'Contra-Expense', 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `chart_of_accounts` WHERE `company_id` = 1 AND `account_code` = '5900'
);

INSERT INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT 1, '6900', 'Miscellaneous Expense', 'Expense', 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `chart_of_accounts` WHERE `company_id` = 1 AND `account_code` = '6900'
);

-- Step 2C-ii: Backfill all OTHER active companies via CROSS JOIN
--             INSERT IGNORE handles UNIQUE KEY gracefully (idempotent).
INSERT IGNORE INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT
    c.id,
    tpl.account_code,
    tpl.name,
    tpl.type,
    tpl.is_system,
    tpl.is_active
FROM `companies` c
CROSS JOIN (
    SELECT `account_code`, `name`, `type`, `is_system`, `is_active`
    FROM `chart_of_accounts`
    WHERE `company_id` = 1
      AND `account_code` IN ('1015', '1160', '4900', '5900', '6900')
) AS tpl
WHERE c.is_active = 1
  AND c.id <> 1;
