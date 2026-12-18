INSERT IGNORE INTO permissions (name, module, description) VALUES ('fleet.view', 'Fleet', 'View and manage fleet master data');
INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT 1, id FROM permissions WHERE name = 'fleet.view';
