-- 1. Extend Feature Flags Registry
ALTER TABLE feature_flags ADD COLUMN requires_module varchar(64) NULL AFTER module_key;

INSERT IGNORE INTO feature_flags (feature_key, module_key, requires_module, name, description, default_tier) 
VALUES ('territory_tagging', 'customers_suppliers', 'areas_routes', 'Territory Tagging', 'Enable Area and Route assignment on customer and supplier forms', 3);

-- Activate ONLY for tenants that already have the parent module active
INSERT IGNORE INTO company_features (company_id, feature_key, is_active)
SELECT company_id, 'territory_tagging', 1 
FROM company_modules 
WHERE module_key = 'areas_routes' AND is_active = 1;

-- 2. Booker Assignments Table (Audit-Safe Foreign Keys)
CREATE TABLE IF NOT EXISTS `booker_assignments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `area_id` int(10) unsigned NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `effective_from` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `effective_to` datetime NULL,
  `active_lock` tinyint(1) NULL COMMENT 'Set to 1 when active, NULL when closed. Enforces DB-level uniqueness.',
  `assigned_by` int(10) unsigned NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_active_assignment` (`user_id`, `active_lock`),
  CONSTRAINT `fk_booker_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_booker_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_booker_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_booker_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_booker_assigned_by` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Extend Customers for Attribution
ALTER TABLE customers ADD COLUMN `created_by_booker_id` int(10) unsigned NULL AFTER `is_active`;
ALTER TABLE customers ADD CONSTRAINT `fk_customers_booker` FOREIGN KEY (`created_by_booker_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

-- 4. Seed the System Role for All Active Companies
INSERT IGNORE INTO roles (company_id, name, is_system)
SELECT id, 'Order Booker', 1 FROM companies WHERE is_active = 1;
