-- MDMS / Banam Khata Remediation v9: Sync Tier 1, Tier 2 & Custom Presets, Feature Flag Metadata, and Company Expiry Timer Schema

UPDATE packages
SET label = 'Tier 1',
    module_keys = '["core", "products", "inventory", "sales", "customers_suppliers", "procurement", "roles_permissions", "accounting_basic"]'
WHERE `key` = 'tier1';

UPDATE packages
SET label = 'Tier 2',
    module_keys = '["core", "products", "inventory", "sales", "customers_suppliers", "procurement", "roles_permissions", "accounting_basic", "tax_discount", "areas_routes"]'
WHERE `key` = 'tier2';

UPDATE packages
SET label = 'Custom',
    module_keys = '["core", "products", "inventory", "sales", "tax_discount", "customers_suppliers", "procurement", "roles_permissions", "accounting_basic", "van_sales", "fleet", "areas_routes", "accounting_full"]'
WHERE `key` = 'tier3';

UPDATE feature_flags
SET name = 'Customer Statement', default_tier = 1
WHERE feature_key = 'customer_360_view';

UPDATE feature_flags
SET name = 'Supplier Statement', default_tier = 1
WHERE feature_key = 'supplier_360_view';

UPDATE feature_flags
SET default_tier = 1
WHERE feature_key IN (
    'customer_ledger',
    'direct_invoicing',
    'quick_purchase',
    'sales_returns',
    'supplier_ledger',
    'trial_balance'
);

UPDATE feature_flags
SET default_tier = 2
WHERE feature_key IN (
    'areas_routes',
    'bogo_schemes',
    'credit_limit_enforcement',
    'deferred_delivery',
    'discount_columns_ui',
    'manual_bonus_qty',
    'purchase_returns',
    'sales_orders',
    'tax_columns_ui',
    'territory_tagging',
    'warehouse_multi'
);

UPDATE feature_flags
SET default_tier = 3
WHERE feature_key IN (
    'aging_reports',
    'balance_sheet',
    'cash_flow_statement',
    'credit_debit_notes',
    'grn',
    'ledger_drilldown',
    'pod_gps',
    'pod_photo',
    'pod_signature',
    'tax_engine'
);

-- Sync Demo Traders Ltd. (id = 1) exact 8 Tier 1 modules & 8 Tier 1 sub-features
INSERT INTO company_modules (company_id, module_key, is_active)
VALUES (1, 'roles_permissions', 1)
ON DUPLICATE KEY UPDATE is_active = 1;

INSERT INTO company_features (company_id, feature_key, is_active)
VALUES (1, 'balance_sheet', 0)
ON DUPLICATE KEY UPDATE is_active = 0;

-- Idempotent companies expiry timer columns (standard INFORMATION_SCHEMA prepared statements)
SET @col_val = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'trial_duration_value'
);
SET @sql = IF(@col_val = 0,
    'ALTER TABLE companies ADD COLUMN trial_duration_value INT NOT NULL DEFAULT 14 AFTER is_active',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_unit = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'trial_duration_unit'
);
SET @sql = IF(@col_unit = 0,
    "ALTER TABLE companies ADD COLUMN trial_duration_unit ENUM('days','months','years') NOT NULL DEFAULT 'days' AFTER trial_duration_value",
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exp = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'expires_at'
);
SET @sql = IF(@col_exp = 0,
    'ALTER TABLE companies ADD COLUMN expires_at DATETIME NULL DEFAULT NULL AFTER trial_duration_unit',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Flagship demo account is permanently active and never expires
UPDATE companies
SET trial_duration_value = 0,
    trial_duration_unit = 'days',
    expires_at = NULL,
    is_active = 1
WHERE id = 1 OR slug = 'demo-traders-ltd';

-- Initialize fresh 14-day window for other existing accounts with no expires_at yet
UPDATE companies
SET expires_at = DATE_ADD(NOW(), INTERVAL 14 DAY)
WHERE id <> 1
  AND slug <> 'demo-traders-ltd'
  AND expires_at IS NULL
  AND trial_duration_value > 0;
