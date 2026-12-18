-- 1. Register Module and Feature Flag definitions
INSERT IGNORE INTO modules (`key`, `label`, `tier`, `description`, `is_active`) 
VALUES ('areas_routes', 'Distribution: Areas & Routes', 3, 'Territory management for Tier 3 distribution', 1);

INSERT IGNORE INTO feature_flags (`feature_key`, `module_key`, `name`, `description`, `default_tier`) 
VALUES ('areas_routes', 'areas_routes', 'Areas & Routes', 'Assign customers and suppliers to specific distribution territories', 3);

-- 2. Activate for all active companies (company_modules uses module_key, not module_id)
INSERT IGNORE INTO company_modules (company_id, module_key, is_active)
SELECT c.id, 'areas_routes', 1 FROM companies c WHERE c.is_active = 1;

INSERT IGNORE INTO company_features (company_id, feature_key, is_active)
SELECT c.id, 'areas_routes', 1 FROM companies c WHERE c.is_active = 1;

-- 3. Create Master Data Tables
CREATE TABLE IF NOT EXISTS `areas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `routes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `area_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_area` (`area_id`),
  CONSTRAINT `fk_routes_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Alter Customers and Suppliers (NULLABLE, no FK enforcement per spec)
ALTER TABLE `customers` 
ADD COLUMN IF NOT EXISTS `area_id` int(10) unsigned NULL AFTER `address`,
ADD COLUMN IF NOT EXISTS `route_id` int(10) unsigned NULL AFTER `area_id`;

ALTER TABLE `suppliers` 
ADD COLUMN IF NOT EXISTS `area_id` int(10) unsigned NULL AFTER `address`,
ADD COLUMN IF NOT EXISTS `route_id` int(10) unsigned NULL AFTER `area_id`;
