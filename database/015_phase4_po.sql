CREATE TABLE IF NOT EXISTS `purchase_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `company_id` INT NOT NULL,
    `supplier_id` INT NOT NULL,
    `po_number` VARCHAR(50),
    `po_date` DATE NOT NULL,
    `status` ENUM('draft', 'approved', 'received') DEFAULT 'draft',
    `total_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `created_by` INT,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS `purchase_order_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `po_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `qty` DECIMAL(15,2) NOT NULL,
    `cost_price` DECIMAL(15,2) NOT NULL,
    `total_price` DECIMAL(15,2) NOT NULL
);

INSERT IGNORE INTO modules (`key`, label, tier, description, is_active, sort_order) 
VALUES ('procurement', 'Procurement', 2, 'Purchase orders, GRN, supplier billing', 1, 70);

INSERT IGNORE INTO feature_flags (feature_key, module_key, name, default_tier) 
VALUES ('grn', 'procurement', 'Formal Goods Receipt Notes', 3);

INSERT IGNORE INTO permissions (`key`, label, module_key) VALUES
('purchases.po.view', 'View Purchase Orders', 'procurement'),
('purchases.po.create', 'Create Purchase Orders', 'procurement'),
('purchases.po.approve', 'Approve Purchase Orders', 'procurement'),
('purchases.po.receive', 'Receive Purchase Orders', 'procurement');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id 
FROM roles r 
CROSS JOIN permissions p 
WHERE r.is_system = 1 AND p.`key` IN (
    'purchases.po.view',
    'purchases.po.create',
    'purchases.po.approve',
    'purchases.po.receive'
);
