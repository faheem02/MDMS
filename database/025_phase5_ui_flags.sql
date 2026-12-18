INSERT IGNORE INTO feature_flags (feature_key, module_key, name, description, default_tier) VALUES 
('direct_invoicing', 'sales', 'Allow Direct Invoicing', 'Tier 1 direct invoicing access', 1),
('deferred_delivery', 'sales', 'Deferred Delivery', 'Phase 7/8 Dispatch', 2),
('bogo_schemes', 'sales', 'Bonus & Discount Schemes Engine', 'BOGO and Volume Schemes', 2);

INSERT IGNORE INTO company_features (company_id, feature_key, is_active, activated_at)
SELECT company_id, 'direct_invoicing', 1, NOW()
FROM company_modules 
WHERE module_key = 'sales' AND is_active = 1;
