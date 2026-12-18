-- 1. Insert into Master Seed (company_id = 1) using robust 6xxx codes
-- NOTE: This intentionally applies globally via CROSS JOIN to ensure all active tenants receive Tier 3 master data.
INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active) VALUES
(1, '1015', 'Cash in Transit', 'Asset', 1, 1),
(1, '6100', 'Sales Returns & Allowances', 'Expense', 1, 1),
(1, '6200', 'Purchase Returns & Allowances', 'Expense', 1, 1),
(1, '6900', 'Cash Short/Over', 'Expense', 1, 1);

-- 2. Backfill all active companies
INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active)
SELECT c.id, src.account_code, src.name, src.type, 1, 1
FROM companies c
CROSS JOIN (
    SELECT '1015' AS account_code, 'Cash in Transit' AS name, 'Asset' AS type UNION ALL
    SELECT '6100', 'Sales Returns & Allowances', 'Expense' UNION ALL
    SELECT '6200', 'Purchase Returns & Allowances', 'Expense' UNION ALL
    SELECT '6900', 'Cash Short/Over', 'Expense'
) src
WHERE c.id != 1 AND c.is_active = 1;
