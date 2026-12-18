-- ============================================================================
-- database/remediation_v16.sql — Build v13.4 Remediation Migration
-- Tier 1 Purchase Returns (1B) + "Expense Management" label rename (Track C).
-- Idempotent, MariaDB 10.4+ & MySQL 8 compatible, NO DEFINER clauses.
-- No feature_key is added or renamed (tests/check_flags.php stays 46/46).
-- ============================================================================

-- 1. Decision 1B: purchase_returns becomes a Tier 1 default feature
UPDATE feature_flags
   SET default_tier = 1
 WHERE feature_key = 'purchase_returns';

INSERT IGNORE INTO package_features (package_key, feature_key)
SELECT 'tier1', 'purchase_returns'
  FROM feature_flags
 WHERE feature_key = 'purchase_returns';

-- 2. One-time sync for Demo Traders Ltd. (id = 1, tier1).
--    Guarded via audit_logs so re-running never overrides a later Super Admin toggle-off.
UPDATE company_features cf
  JOIN companies c ON c.id = cf.company_id AND c.package_key = 'tier1'
   SET cf.is_active = 1,
       cf.activated_at = NOW()
 WHERE cf.company_id = 1
   AND cf.feature_key = 'purchase_returns'
   AND NOT EXISTS (
       SELECT 1 FROM (SELECT 1 FROM audit_logs WHERE company_id = 1 AND action = 'tier1_pr_sync_v16') AS guard_tbl
   );

INSERT INTO company_features (company_id, feature_key, is_active, activated_at)
SELECT 1, 'purchase_returns', 1, NOW()
  FROM companies c
 WHERE c.id = 1
   AND c.package_key = 'tier1'
   AND NOT EXISTS (SELECT 1 FROM (SELECT 1 FROM company_features WHERE company_id = 1 AND feature_key = 'purchase_returns') AS cf_tbl)
   AND NOT EXISTS (SELECT 1 FROM (SELECT 1 FROM audit_logs WHERE company_id = 1 AND action = 'tier1_pr_sync_v16') AS guard_tbl);

INSERT INTO audit_logs (company_id, action, entity_type, entity_id, old_data, new_data)
SELECT 1, 'tier1_pr_sync_v16', 'company', 1,
       '{"purchase_returns":0}',
       '{"purchase_returns":1,"reason":"v16 purchase_returns added to tier1"}'
  FROM companies c
 WHERE c.id = 1
   AND c.package_key = 'tier1'
   AND NOT EXISTS (SELECT 1 FROM (SELECT 1 FROM audit_logs WHERE company_id = 1 AND action = 'tier1_pr_sync_v16') AS guard_tbl);

-- 3. Track C: "Shop Expenses" -> "Expense Management" (display labels only)
UPDATE feature_flags
   SET name = 'Expense Management'
 WHERE feature_key = 'expenses';

UPDATE permissions
   SET label = 'Manage Expenses'
 WHERE `key` = 'expenses.create';
