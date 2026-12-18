INSERT IGNORE INTO permissions (`key`, label, module_key) VALUES ('fleet.view', 'View Fleet Management', 'fleet');
INSERT IGNORE INTO role_permissions (role_id, permission_id) 
SELECT r.id, p.id FROM roles r 
JOIN permissions p ON p.`key` = 'fleet.view' 
WHERE r.name IN ('Super Admin', 'Owner', 'Admin');
