-- 1. Revoke Catalog access from Order Booker
DELETE rp FROM role_permissions rp
JOIN roles r ON rp.role_id = r.id
JOIN permissions p ON rp.permission_id = p.id
WHERE r.name = 'Order Booker' AND p.`key` = 'products.view';

-- 2. Grant Quotation/Sales and Read-Only Stock viewing
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Order Booker'
  AND p.`key` IN ('invoices.view', 'invoices.create', 'inventory.stock.view');
