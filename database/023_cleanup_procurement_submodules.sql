-- ============================================================
-- 023_cleanup_procurement_submodules.sql
-- Converts quick_purchase from standalone module to a
-- feature_flag under procurement, removes redundant
-- purchase_orders module row.
-- ============================================================

START TRANSACTION;

-- 1. Remove purchase_orders from modules (procurement covers it)
DELETE FROM company_modules WHERE module_key = 'purchase_orders';
DELETE FROM modules         WHERE `key`      = 'purchase_orders';

-- 2. Migrate quick_purchase from modules → feature_flags under procurement
--    Insert as a feature_flag so it appears as a sub-checkbox under Procurement
INSERT IGNORE INTO feature_flags (feature_key, module_key, name, description, default_tier)
VALUES ('quick_purchase', 'procurement', 'Allow Quick Purchases (Direct Entry)',
        'Permits direct-entry quick purchases alongside formal Purchase Orders.', 2);

-- 3. Seed company_features from existing company_modules.quick_purchase rows
--    Companies that already had quick_purchase enabled get the feature turned on
INSERT INTO company_features (company_id, feature_key, is_active, activated_at)
SELECT company_id, 'quick_purchase', is_active, NOW()
FROM company_modules
WHERE module_key = 'quick_purchase'
ON DUPLICATE KEY UPDATE is_active = VALUES(is_active);

-- 4. Remove quick_purchase from company_modules (no longer a top-level module)
DELETE FROM company_modules WHERE module_key = 'quick_purchase';
DELETE FROM modules         WHERE `key`      = 'quick_purchase';

-- 5. Verify
SELECT `key`, label, tier FROM modules WHERE `key` IN ('procurement','customers_suppliers') ORDER BY tier;
SELECT feature_key, module_key, name FROM feature_flags WHERE module_key = 'procurement';
SELECT company_id, feature_key, is_active FROM company_features WHERE feature_key = 'quick_purchase';

COMMIT;
