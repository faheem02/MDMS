-- ============================================================================
-- database/remediation_v15.sql — Build v13.3 Remediation Migration
-- Idempotent, MariaDB 10.4+ & MySQL 8 compatible, NO DEFINER clauses.
-- Safe to run multiple times without overriding manual Super Admin toggles.
-- ============================================================================

-- 1. Track 3: Rename user-facing feature flag labels from "Statement" to "Ledger"
--    (keeps feature_key intact so check_flags.php remains at 0 phantom flags)
UPDATE feature_flags
   SET name = 'Customer Ledger',
       description = 'Enables chronological customer ledger timeline'
 WHERE feature_key = 'customer_360_view';

UPDATE feature_flags
   SET name = 'Supplier Ledger',
       description = 'Enables chronological supplier ledger timeline'
 WHERE feature_key = 'supplier_360_view';

-- 2. Track 7: Move roles_permissions out of Tier 1 default package into Tier 2
UPDATE modules
   SET tier = 2
 WHERE `key` = 'roles_permissions';

UPDATE packages
   SET module_keys = '["core","products","inventory","sales","customers_suppliers","procurement","accounting_basic"]'
 WHERE `key` = 'tier1';

-- 3. Track 7 (4A): Sync Demo Traders Ltd. (id = 1) ONCE.
--    Guarded via audit_logs so subsequent runs never override manual Super Admin toggles.
UPDATE companies
   SET package_key = 'tier1'
 WHERE id = 1
   AND package_key IS NULL
   AND NOT EXISTS (
       SELECT 1
         FROM audit_logs
        WHERE company_id = 1
          AND action = 'tier1_roles_sync_v15'
   );

UPDATE company_modules cm
   SET cm.is_active = 0
 WHERE cm.company_id = 1
   AND cm.module_key = 'roles_permissions'
   AND EXISTS (SELECT 1 FROM companies c WHERE c.id = 1 AND c.package_key = 'tier1')   -- v13.4.1 P2-1: never on a Tier 2/3 company #1
   AND NOT EXISTS (
       SELECT 1
         FROM audit_logs
        WHERE company_id = 1
          AND action = 'tier1_roles_sync_v15'
   );

INSERT INTO audit_logs (company_id, action, entity_type, entity_id, old_data, new_data)
SELECT 1, 'tier1_roles_sync_v15', 'company', 1,
       '{"roles_permissions":1}',
       '{"roles_permissions":0,"reason":"v15 tier1 roles moved to tier2"}'
  FROM companies
 WHERE id = 1
   AND NOT EXISTS (
       SELECT 1
         FROM (SELECT 1 FROM audit_logs WHERE company_id = 1 AND action = 'tier1_roles_sync_v15') AS guard_tbl
   );
