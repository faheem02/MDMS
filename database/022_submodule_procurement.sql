-- Inspect existing modules
SELECT `key`, label, tier, sort_order FROM modules ORDER BY sort_order, label;

-- Add sub-module rows if they don't already exist
INSERT IGNORE INTO modules (`key`, label, tier, description, is_active, sort_order)
VALUES 
    ('quick_purchase',  'Quick Purchases (Direct)',       2, 'Single-step direct purchase entry without a formal PO workflow.',   1, 42),
    ('purchase_orders', 'Purchase Orders (Workflow)',     2, 'Formal purchase order lifecycle: Draft -> Approved -> Received.', 1, 43);

-- Backfill: activate quick_purchase for all companies with customers_suppliers active
INSERT INTO company_modules (company_id, module_key, is_active)
SELECT company_id, 'quick_purchase', 1
FROM company_modules
WHERE module_key = 'customers_suppliers' AND is_active = 1
ON DUPLICATE KEY UPDATE is_active = 1;

-- Backfill: activate purchase_orders for all companies with procurement active
INSERT INTO company_modules (company_id, module_key, is_active)
SELECT company_id, 'purchase_orders', 1
FROM company_modules
WHERE module_key = 'procurement' AND is_active = 1
ON DUPLICATE KEY UPDATE is_active = 1;

-- Confirm
SELECT `key`, label, tier FROM modules WHERE `key` IN ('quick_purchase', 'purchase_orders');
SELECT company_id, module_key, is_active FROM company_modules WHERE module_key IN ('quick_purchase', 'purchase_orders');
