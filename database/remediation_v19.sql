-- =============================================================================
-- Banam Khata — database/remediation_v19.sql (Build v13.6 / Stage A polish)
-- Idempotent, MariaDB 10.4+ & MySQL 8 compatible, ZERO DEFINER clauses.
-- Safe to run multiple times. Touches no posted documents, journals or stock rows.
-- =============================================================================

-- 1. N-5: sales_returns.received_warehouse_id (actual receiving warehouse) + RESTRICT FK
SET @has_sr_rwh := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_returns' AND COLUMN_NAME = 'received_warehouse_id');
SET @sql_sr_rwh := IF(@has_sr_rwh = 0,
    'ALTER TABLE `sales_returns` ADD COLUMN `received_warehouse_id` INT(10) UNSIGNED NULL DEFAULT NULL AFTER `invoice_id`',
    'DO 0');
PREPARE st1 FROM @sql_sr_rwh; EXECUTE st1; DEALLOCATE PREPARE st1;

SET @has_fk_sr_rwh := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_returns' AND CONSTRAINT_NAME = 'fk_sr_received_wh');
SET @sql_fk_sr_rwh := IF(@has_fk_sr_rwh = 0,
    'ALTER TABLE `sales_returns` ADD CONSTRAINT `fk_sr_received_wh` FOREIGN KEY (`received_warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT',
    'DO 0');
PREPARE st2 FROM @sql_fk_sr_rwh; EXECUTE st2; DEALLOCATE PREPARE st2;

-- 2. P3-7: company WHT calculation base (gross incl. GST = default)
SET @has_wht_base := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'wht_base');
SET @sql_wht_base := IF(@has_wht_base = 0,
    "ALTER TABLE `companies` ADD COLUMN `wht_base` ENUM('gross','net') NOT NULL DEFAULT 'gross' AFTER `staff_login_disabled`",
    'DO 0');
PREPARE st3 FROM @sql_wht_base; EXECUTE st3; DEALLOCATE PREPARE st3;

-- 3. P2-10: status ENUM supersets (only when a required value is missing; existing rows untouched)
SET @q_enum := (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations' AND COLUMN_NAME = 'status');
SET @sql_q_enum := IF(@q_enum IS NOT NULL AND (@q_enum NOT LIKE "%'draft'%" OR @q_enum NOT LIKE "%'sent'%" OR @q_enum NOT LIKE "%'accepted'%"
        OR @q_enum NOT LIKE "%'rejected'%" OR @q_enum NOT LIKE "%'expired'%" OR @q_enum NOT LIKE "%'converted'%"),
    "ALTER TABLE `quotations` MODIFY COLUMN `status` ENUM('draft','sent','accepted','rejected','expired','converted') NOT NULL DEFAULT 'draft'",
    'DO 0');
PREPARE st4 FROM @sql_q_enum; EXECUTE st4; DEALLOCATE PREPARE st4;

-- sales_orders: 'fulfilled' remains the canonical fully-invoiced state; 'invoiced' is added only as a reserved alias.
SET @so_enum := (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND COLUMN_NAME = 'status');
SET @sql_so_enum := IF(@so_enum IS NOT NULL AND (@so_enum NOT LIKE "%'invoiced'%" OR @so_enum NOT LIKE "%'fulfilled'%"),
    "ALTER TABLE `sales_orders` MODIFY COLUMN `status` ENUM('draft','confirmed','partially_invoiced','fulfilled','invoiced','cancelled') NOT NULL DEFAULT 'draft'",
    'DO 0');
PREPARE st5 FROM @sql_so_enum; EXECUTE st5; DEALLOCATE PREPARE st5;

-- 4. P3-6: warehouses.manage / warehouses.archive permissions + grants
INSERT INTO `permissions` (`key`, `label`, `module_key`)
SELECT 'warehouses.manage', 'Create / edit / set default warehouses', 'warehouse_multi' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'warehouses.manage');
INSERT INTO `permissions` (`key`, `label`, `module_key`)
SELECT 'warehouses.archive', 'Deactivate / reactivate warehouses', 'warehouse_multi' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'warehouses.archive');
-- Owner roles and every role that already held inventory.adjust (the v13.5 gate) keep identical access
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT DISTINCT r.id, p.id
  FROM `roles` r
  JOIN `permissions` p ON p.`key` IN ('warehouses.manage', 'warehouses.archive')
 WHERE (r.is_system = 1 AND r.name = 'Owner')
    OR EXISTS (SELECT 1 FROM `role_permissions` rp JOIN `permissions` pa ON pa.id = rp.permission_id
                WHERE rp.role_id = r.id AND pa.`key` = 'inventory.adjust');

-- 5. P3-12: one-time sweep of past-dated open quotations (never touches converted / rejected)
UPDATE `quotations`
   SET `status` = 'expired'
 WHERE `status` IN ('draft', 'sent')
   AND `expiry_date` IS NOT NULL
   AND `expiry_date` < CURDATE();
