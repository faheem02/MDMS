-- Inspect feature_flags table (no sort_order)
SELECT feature_key, module_key, name, default_tier FROM feature_flags ORDER BY module_key, default_tier;

-- Inspect current purchasing-related modules
SELECT `key`, label, tier FROM modules 
WHERE `key` IN ('customers_suppliers','procurement','quick_purchase','purchase_orders')
ORDER BY tier, `key`;

-- Inspect company_modules for purchasing keys
SELECT cm.company_id, c.name AS company_name, cm.module_key, cm.is_active
FROM company_modules cm
JOIN companies c ON c.id = cm.company_id
WHERE cm.module_key IN ('customers_suppliers','procurement','quick_purchase','purchase_orders')
ORDER BY cm.company_id, cm.module_key;
