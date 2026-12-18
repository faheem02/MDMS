-- =============================================================================
-- Banam Khata — database/remediation_v20.sql (Build v13.7 / Stage B: B0 + B1)
-- Idempotent, MariaDB 10.4+ & MySQL 8 compatible, ZERO DEFINER clauses.
-- Safe to run multiple times. Touches no posted documents, journals or stock rows,
-- never rewrites a tenant's package_key, and never switches a live flag ON for an
-- existing Tier 1 or custom (package_key IS NULL) tenant.
-- =============================================================================

-- ── 1. B0 / P3-9: package reshape ────────────────────────────────────────────
-- tier3 is a real product tier; "Custom" is the manual state (companies.package_key IS NULL).
UPDATE `packages` SET `label` = 'Tier 3 - Distribution'
 WHERE `key` = 'tier3' AND `label` <> 'Tier 3 - Distribution';

-- tier2 gains accounting_full (aging, cash flow, credit/debit notes, ledger drill-down).
-- areas_routes stays in tier2 until B2. tier1 is not touched (7 modules / 23 flags).
UPDATE `packages`
   SET `module_keys` = JSON_ARRAY_APPEND(`module_keys`, '$', 'accounting_full')
 WHERE `key` = 'tier2' AND JSON_CONTAINS(`module_keys`, '"accounting_full"') = 0;

INSERT IGNORE INTO `package_features` (`package_key`, `feature_key`)
SELECT 'tier2', f.`feature_key` FROM `feature_flags` f WHERE f.`module_key` = 'accounting_full';

-- ── 2. B1: two new Super Admin flags (46 → 48) ───────────────────────────────
INSERT INTO `feature_flags`
       (`feature_key`, `module_key`, `requires_module`, `category`, `requires_flag`, `default_value`, `name`, `description`, `default_tier`)
VALUES ('gate_pass', 'inventory', 'sales', 'feature', NULL, NULL,
        'Delivery Gate Passes',
        'Invoice-backed gate pass / challan, loading sheet, godown picking summary, packing list and pending passes. Operational only: posts no journal and no stock movement.',
        2),
       ('warehouse_valuation', 'inventory', NULL, 'report', 'warehouse_multi', NULL,
        'Per-Warehouse Stock Valuation',
        'Stock valuation grouped by warehouse (avg cost), reconciled to GL 1300 and the stock ledger. Requires Multiple Warehouses.',
        2)
ON DUPLICATE KEY UPDATE
       `module_key` = VALUES(`module_key`), `requires_module` = VALUES(`requires_module`), `category` = VALUES(`category`),
       `requires_flag` = VALUES(`requires_flag`), `name` = VALUES(`name`), `description` = VALUES(`description`),
       `default_tier` = VALUES(`default_tier`);

INSERT IGNORE INTO `package_features` (`package_key`, `feature_key`)
VALUES ('tier2', 'gate_pass'), ('tier2', 'warehouse_valuation'), ('tier3', 'gate_pass'), ('tier3', 'warehouse_valuation');

-- Company rows: OFF for tier1 and custom (NULL) tenants — a Super Admin switches them on explicitly.
-- ON only for tier2 / tier3 tenants whose parent modules (and, for valuation, warehouse_multi) are active.
INSERT IGNORE INTO `company_features` (`company_id`, `feature_key`, `is_active`, `activated_at`)
SELECT c.id, 'gate_pass',
       CASE WHEN c.package_key IN ('tier2', 'tier3')
             AND EXISTS (SELECT 1 FROM `company_modules` m WHERE m.company_id = c.id AND m.module_key = 'inventory' AND m.is_active = 1)
             AND EXISTS (SELECT 1 FROM `company_modules` m WHERE m.company_id = c.id AND m.module_key = 'sales' AND m.is_active = 1)
            THEN 1 ELSE 0 END,
       NOW()
  FROM `companies` c;

INSERT IGNORE INTO `company_features` (`company_id`, `feature_key`, `is_active`, `activated_at`)
SELECT c.id, 'warehouse_valuation',
       CASE WHEN c.package_key IN ('tier2', 'tier3')
             AND EXISTS (SELECT 1 FROM `company_modules` m WHERE m.company_id = c.id AND m.module_key = 'inventory' AND m.is_active = 1)
             AND EXISTS (SELECT 1 FROM `company_features` p WHERE p.company_id = c.id AND p.feature_key = 'warehouse_multi' AND p.is_active = 1)
            THEN 1 ELSE 0 END,
       NOW()
  FROM `companies` c;

-- ── 3. B0: requires_flag consistency sweep (3 passes = chains up to depth 3) ─
-- A child flag can never stay ON while the flag it requires is OFF or missing.
UPDATE `company_features` cf
  JOIN `feature_flags` f ON f.`feature_key` = cf.`feature_key` AND f.`requires_flag` IS NOT NULL
  LEFT JOIN `company_features` p ON p.`company_id` = cf.`company_id` AND p.`feature_key` = f.`requires_flag`
   SET cf.`is_active` = 0
 WHERE cf.`is_active` = 1 AND COALESCE(p.`is_active`, 0) = 0;
UPDATE `company_features` cf
  JOIN `feature_flags` f ON f.`feature_key` = cf.`feature_key` AND f.`requires_flag` IS NOT NULL
  LEFT JOIN `company_features` p ON p.`company_id` = cf.`company_id` AND p.`feature_key` = f.`requires_flag`
   SET cf.`is_active` = 0
 WHERE cf.`is_active` = 1 AND COALESCE(p.`is_active`, 0) = 0;
UPDATE `company_features` cf
  JOIN `feature_flags` f ON f.`feature_key` = cf.`feature_key` AND f.`requires_flag` IS NOT NULL
  LEFT JOIN `company_features` p ON p.`company_id` = cf.`company_id` AND p.`feature_key` = f.`requires_flag`
   SET cf.`is_active` = 0
 WHERE cf.`is_active` = 1 AND COALESCE(p.`is_active`, 0) = 0;

-- ── 4. B1: gate pass permissions (module_key = inventory) + Owner grants ─────
INSERT INTO `permissions` (`key`, `label`, `module_key`)
SELECT 'gate_passes.view', 'View Gate Passes & Loading Sheets', 'inventory' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'gate_passes.view');
INSERT INTO `permissions` (`key`, `label`, `module_key`)
SELECT 'gate_passes.manage', 'Create, Issue & Dispatch Gate Passes', 'inventory' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'gate_passes.manage');
INSERT INTO `permissions` (`key`, `label`, `module_key`)
SELECT 'gate_passes.cancel', 'Cancel Gate Passes', 'inventory' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'gate_passes.cancel');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
  FROM `roles` r
  JOIN `permissions` p ON p.`key` IN ('gate_passes.view', 'gate_passes.manage', 'gate_passes.cancel')
 WHERE r.is_system = 1 AND r.name = 'Owner';

-- ── 5. B1: gate pass tables (every FK INT UNSIGNED, ON DELETE RESTRICT) ──────
CREATE TABLE IF NOT EXISTS `gate_passes` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`    INT UNSIGNED NOT NULL,
  `warehouse_id`  INT UNSIGNED NOT NULL,
  `gp_number`     VARCHAR(32)  NOT NULL,
  `gp_date`       DATE         NOT NULL,
  `status`        ENUM('issued','dispatched','delivered','cancelled') NOT NULL DEFAULT 'issued',
  `driver_name`   VARCHAR(120) NULL DEFAULT NULL,
  `vehicle_no`    VARCHAR(60)  NULL DEFAULT NULL,
  `receiver_name` VARCHAR(120) NULL DEFAULT NULL,
  `vehicle_id`    INT UNSIGNED NULL DEFAULT NULL,
  `driver_id`     INT UNSIGNED NULL DEFAULT NULL,
  `notes`         TEXT NULL,
  `created_by`    INT UNSIGNED NOT NULL,
  `dispatched_by` INT UNSIGNED NULL DEFAULT NULL,
  `dispatched_at` DATETIME NULL DEFAULT NULL,
  `delivered_by`  INT UNSIGNED NULL DEFAULT NULL,
  `delivered_at`  DATETIME NULL DEFAULT NULL,
  `cancelled_by`  INT UNSIGNED NULL DEFAULT NULL,
  `cancelled_at`  DATETIME NULL DEFAULT NULL,
  `cancel_reason` VARCHAR(255) NULL DEFAULT NULL,
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gp_company_no` (`company_id`, `gp_number`),
  KEY `idx_gp_company_status_date` (`company_id`, `status`, `gp_date`),
  KEY `idx_gp_company_wh_status` (`company_id`, `warehouse_id`, `status`),
  KEY `idx_gp_warehouse` (`warehouse_id`),
  KEY `idx_gp_vehicle` (`vehicle_id`),
  KEY `idx_gp_driver` (`driver_id`),
  KEY `idx_gp_created_by` (`created_by`),
  CONSTRAINT `fk_gp_company`    FOREIGN KEY (`company_id`)   REFERENCES `companies`  (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_gp_warehouse`  FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_gp_vehicle`    FOREIGN KEY (`vehicle_id`)   REFERENCES `vehicles`   (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_gp_driver`     FOREIGN KEY (`driver_id`)    REFERENCES `drivers`    (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_gp_created_by` FOREIGN KEY (`created_by`)   REFERENCES `users`      (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='v13.7 B1: invoice-backed delivery gate passes (operational only: no journals, no stock movement)';

CREATE TABLE IF NOT EXISTS `gate_pass_items` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `gate_pass_id` INT UNSIGNED NOT NULL,
  `invoice_id`   INT UNSIGNED NOT NULL,
  `active_lock`  TINYINT(1) NULL DEFAULT 1 COMMENT '1 while the pass is issued/dispatched; NULL once delivered/cancelled',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gpi_gp_inv` (`gate_pass_id`, `invoice_id`),
  UNIQUE KEY `uq_gpi_active_inv` (`invoice_id`, `active_lock`),
  KEY `idx_gpi_company_inv` (`company_id`, `invoice_id`),
  CONSTRAINT `fk_gpi_company`   FOREIGN KEY (`company_id`)   REFERENCES `companies`   (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_gpi_gate_pass` FOREIGN KEY (`gate_pass_id`) REFERENCES `gate_passes` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_gpi_invoice`   FOREIGN KEY (`invoice_id`)   REFERENCES `invoices`    (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='v13.7 B1: invoices on a gate pass; uq_gpi_active_inv allows one open pass per invoice';
