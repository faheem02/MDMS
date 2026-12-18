-- Seed essential permissions for Order Booker role across all companies
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.`key` IN (
    'customers.view', 'customers.create', 'customers.edit',
    'quotations.view', 'quotations.create', 'sales.view', 'sales.create', 'products.view'
)
WHERE r.name = 'Order Booker';
