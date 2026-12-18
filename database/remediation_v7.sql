-- =============================================================================
-- remediation_v7.sql — MDMS audit remediation (idempotent; safe to re-run)
-- Target: MySQL 8 / MariaDB 10.4+ (XAMPP)
-- NOTE: password_plain columns are intentionally NOT touched (SEC-02 excluded).
-- =============================================================================
SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- PHASE 1 — Security & tenant isolation
-- -----------------------------------------------------------------------------

-- SEC-16: login throttling store
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope`        ENUM('tenant','admin') NOT NULL DEFAULT 'tenant',
  `email`        VARCHAR(180) NOT NULL,
  `ip_address`   VARCHAR(45)  NOT NULL,
  `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_la_email` (`scope`, `email`, `attempted_at`),
  KEY `idx_la_ip`    (`scope`, `ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SEC-03: company code used by the login selector must be unique
-- (companies.slug already exists; make sure it is indexed/unique)
SET @has_uq := (SELECT COUNT(*) FROM information_schema.statistics
                WHERE table_schema = DATABASE() AND table_name = 'companies'
                  AND column_name = 'slug' AND non_unique = 0);
SET @sql := IF(@has_uq = 0, 'ALTER TABLE `companies` ADD UNIQUE KEY `uq_companies_slug` (`slug`)', 'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- SEC-10 / UI-01: permission keys the code checks that were missing from the catalogue.
-- (Navbar/dashboard aliases such as sales.invoice.* were normalised in code to the
--  canonical keys invoices.* / customers.view, so they are NOT seeded.)
INSERT IGNORE INTO `permissions` (`key`, `label`, `module_key`) VALUES
  ('sales.returns.create',      'Create Sales Returns',     'sales'),
  ('sales.returns.post',        'Post Sales Returns to GL', 'sales'),
  ('quotations.cancel',         'Cancel Quotations',        'sales'),
  ('customers.credit_override', 'Override Credit Limit',    'customers_suppliers'),
  ('purchases.returns.create',  'Create Purchase Returns',  'procurement');

-- Remove alias keys if an earlier draft of this script seeded them (role links cascade)
DELETE FROM `permissions` WHERE `key` IN
  ('sales.invoice.create','sales.invoice.view','sales.invoice.print','sales.view','sales.delete',
   'customers.customer.view','customers.customer.create','customers.customer.edit');

-- Owners' system roles get every permission (owners also bypass in code)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.is_system = 1 AND r.name = 'Owner';

-- Preserve existing access where a finer-grained gate was introduced
-- (admins can revoke afterwards from Roles):
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT rp.role_id, pn.id
FROM `role_permissions` rp
JOIN `permissions` po ON po.id = rp.permission_id
JOIN `permissions` pn ON (
       (po.`key` = 'invoices.create'  AND pn.`key` IN ('sales.returns.create','sales.returns.post'))
    OR (po.`key` = 'invoices.edit'    AND pn.`key` IN ('quotations.cancel'))
    OR (po.`key` = 'customers.create' AND pn.`key` IN ('customers.edit'))
    OR (po.`key` = 'purchases.edit'   AND pn.`key` IN ('purchases.returns.create'))
    OR (po.`key` = 'fleet.view'       AND pn.`key` IN ('fleet.manage'))
);

-- REF-05 (data): keep exactly one default warehouse per company (lowest id wins)
UPDATE `warehouses` w
JOIN (SELECT company_id, MIN(id) AS keep_id FROM `warehouses` WHERE is_default = 1 GROUP BY company_id) k
  ON k.company_id = w.company_id
SET w.is_default = IF(w.id = k.keep_id, 1, 0)
WHERE w.is_default = 1;

-- SEC-13 / REF-05 (data): every company has the standard Chart of Accounts
INSERT IGNORE INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT c.id, t.code, t.name, t.type, 1, 1
FROM `companies` c
CROSS JOIN (
            SELECT '1000' code, 'Cash on Hand' name, 'Asset' type
  UNION ALL SELECT '1010', 'Bank Account', 'Asset'
  UNION ALL SELECT '1015', 'Cash in Transit', 'Asset'
  UNION ALL SELECT '1200', 'Accounts Receivable', 'Asset'
  UNION ALL SELECT '1300', 'Inventory', 'Asset'
  UNION ALL SELECT '1400', 'WHT Advance (Receivable)', 'Asset'
  UNION ALL SELECT '2000', 'Accounts Payable', 'Liability'
  UNION ALL SELECT '2100', 'Tax Payable', 'Liability'
  UNION ALL SELECT '2150', 'WHT Payable', 'Liability'
  UNION ALL SELECT '3000', 'Owner''s Equity', 'Equity'
  UNION ALL SELECT '3100', 'Opening Balance Equity', 'Equity'
  UNION ALL SELECT '4000', 'Sales Revenue', 'Revenue'
  UNION ALL SELECT '5000', 'Cost of Goods Sold / COGS', 'Expense'
  UNION ALL SELECT '5100', 'Inventory Shrinkage & Loss', 'Expense'
  UNION ALL SELECT '6000', 'General Expenses', 'Expense'
  UNION ALL SELECT '6100', 'Sales Returns & Allowances', 'Expense'
  UNION ALL SELECT '6200', 'Purchase Returns & Allowances', 'Expense'
  UNION ALL SELECT '6300', 'Vehicle & Fleet Expense', 'Expense'
  UNION ALL SELECT '6900', 'Cash Short/Over', 'Expense'
) t;

-- -----------------------------------------------------------------------------
-- PHASE 2 — Financial & inventory engine integrity
-- -----------------------------------------------------------------------------

-- FIN-03: backfill stock_ledger rows saved with an empty type (invalid enum values)
UPDATE `stock_ledger` SET `type` = CASE
    WHEN ref_type = 'invoice'         AND qty_out > 0 THEN 'sale_out'
    WHEN ref_type = 'invoice'         AND qty_in  > 0 THEN 'return_in'
    WHEN ref_type = 'quick_purchase'  THEN 'purchase_in'
    WHEN ref_type = 'purchase_order'  THEN 'purchase_in'
    WHEN ref_type = 'sales_return'    THEN 'return_in'
    WHEN ref_type = 'purchase_return' THEN 'return_out'
    WHEN qty_in > 0                   THEN 'adjustment_in'
    ELSE 'adjustment_out'
  END
WHERE `type` = '' OR `type` IS NULL;

-- FIN-04 / FIN-22: AR/AP lines must carry their subledger entity. Recover it from the source document.
UPDATE `journal_entry_lines` l
JOIN `journal_entries` j     ON j.id = l.journal_entry_id AND j.reference_type = 'invoice'
JOIN `invoices` i            ON i.id = j.reference_id AND i.company_id = j.company_id AND i.customer_id IS NOT NULL
JOIN `chart_of_accounts` a   ON a.id = l.account_id AND a.account_code = '1200'
SET l.entity_type = 'customer', l.entity_id = i.customer_id
WHERE l.entity_type = 'none';

UPDATE `journal_entry_lines` l
JOIN `journal_entries` j     ON j.id = l.journal_entry_id AND j.reference_type = 'purchase'
JOIN `quick_purchases` q     ON q.id = j.reference_id AND q.company_id = j.company_id AND q.supplier_id IS NOT NULL
JOIN `chart_of_accounts` a   ON a.id = l.account_id AND a.account_code = '2000'
SET l.entity_type = 'supplier', l.entity_id = q.supplier_id
WHERE l.entity_type = 'none';

UPDATE `journal_entry_lines` l
JOIN `journal_entries` j     ON j.id = l.journal_entry_id AND j.reference_type = 'voucher'
JOIN `cash_bank_vouchers` v  ON v.id = j.reference_id AND v.company_id = j.company_id
                            AND v.entity_type IN ('customer','supplier') AND v.entity_id IS NOT NULL
JOIN `chart_of_accounts` a   ON a.id = l.account_id
                            AND ((a.account_code = '1200' AND v.entity_type = 'customer')
                              OR (a.account_code = '2000' AND v.entity_type = 'supplier'))
SET l.entity_type = v.entity_type, l.entity_id = v.entity_id
WHERE l.entity_type = 'none';

-- FIN-04 legacy: whatever is still on AR/AP without an entity is the old walk-in
-- routing (cash sales/purchases pushed through AR/AP). In this data these buckets net
-- to exactly 0.00 per company (the 'Legacy Walk-in Subledger Cleanup' JV already
-- offset them), so moving them to Cash 1000 changes no account total but makes every
-- historical entry reversible under the hardened engine.
UPDATE `journal_entry_lines` l
JOIN `chart_of_accounts` a  ON a.id = l.account_id AND a.account_code IN ('1200','2000')
JOIN `chart_of_accounts` c  ON c.company_id = l.company_id AND c.account_code = '1000'
JOIN (SELECT company_id, account_id, ROUND(SUM(debit - credit), 2) AS bal
        FROM `journal_entry_lines` WHERE entity_type = 'none' GROUP BY company_id, account_id) z
     ON z.company_id = l.company_id AND z.account_id = l.account_id AND z.bal = 0
SET l.account_id = c.id,
    l.memo = CONCAT(COALESCE(l.memo, ''), ' [walk-in reclass from ', a.account_code, ']')
WHERE l.entity_type = 'none';

-- FIN-12: opening balances that were only written to the cached balance get a real GL entry
--   customer: Dr 1200 (customer) / Cr 3100  (reversed when negative)
--   supplier: Dr 3100 / Cr 2000 (supplier)  (reversed when negative)
INSERT INTO `journal_entries` (company_id, entry_date, reference_type, reference_id, memo, created_by)
SELECT c.company_id, CURDATE(), 'opening_balance', c.id, CONCAT('Customer #', c.id, ' opening balance (migration)'), NULL
FROM `customers` c
WHERE ROUND(c.opening_balance, 2) <> 0
  AND NOT EXISTS (SELECT 1 FROM `journal_entries` j WHERE j.company_id = c.company_id
                    AND j.reference_type = 'opening_balance' AND j.reference_id = c.id AND j.memo LIKE 'Customer #%');

INSERT INTO `journal_entry_lines` (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT j.id, j.company_id, ar.id, 'customer', c.id,
       GREATEST(ROUND(c.opening_balance, 2), 0), GREATEST(-ROUND(c.opening_balance, 2), 0), 'Opening balance'
FROM `journal_entries` j
JOIN `customers` c ON c.id = j.reference_id AND c.company_id = j.company_id
JOIN `chart_of_accounts` ar ON ar.company_id = j.company_id AND ar.account_code = '1200'
WHERE j.reference_type = 'opening_balance' AND j.memo = CONCAT('Customer #', c.id, ' opening balance (migration)')
  AND NOT EXISTS (SELECT 1 FROM `journal_entry_lines` x WHERE x.journal_entry_id = j.id);

INSERT INTO `journal_entry_lines` (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT j.id, j.company_id, eq.id, 'none', NULL,
       GREATEST(-ROUND(c.opening_balance, 2), 0), GREATEST(ROUND(c.opening_balance, 2), 0), 'Opening Balance Equity'
FROM `journal_entries` j
JOIN `customers` c ON c.id = j.reference_id AND c.company_id = j.company_id
JOIN `chart_of_accounts` eq ON eq.company_id = j.company_id AND eq.account_code = '3100'
WHERE j.reference_type = 'opening_balance' AND j.memo = CONCAT('Customer #', c.id, ' opening balance (migration)')
  AND (SELECT COUNT(*) FROM `journal_entry_lines` x WHERE x.journal_entry_id = j.id) = 1;

INSERT INTO `journal_entries` (company_id, entry_date, reference_type, reference_id, memo, created_by)
SELECT s.company_id, CURDATE(), 'opening_balance', s.id, CONCAT('Supplier #', s.id, ' opening balance (migration)'), NULL
FROM `suppliers` s
WHERE ROUND(s.opening_balance, 2) <> 0
  AND NOT EXISTS (SELECT 1 FROM `journal_entries` j WHERE j.company_id = s.company_id
                    AND j.reference_type = 'opening_balance' AND j.reference_id = s.id AND j.memo LIKE 'Supplier #%');

INSERT INTO `journal_entry_lines` (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT j.id, j.company_id, ap.id, 'supplier', s.id,
       GREATEST(-ROUND(s.opening_balance, 2), 0), GREATEST(ROUND(s.opening_balance, 2), 0), 'Opening balance'
FROM `journal_entries` j
JOIN `suppliers` s ON s.id = j.reference_id AND s.company_id = j.company_id
JOIN `chart_of_accounts` ap ON ap.company_id = j.company_id AND ap.account_code = '2000'
WHERE j.reference_type = 'opening_balance' AND j.memo = CONCAT('Supplier #', s.id, ' opening balance (migration)')
  AND NOT EXISTS (SELECT 1 FROM `journal_entry_lines` x WHERE x.journal_entry_id = j.id);

INSERT INTO `journal_entry_lines` (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
SELECT j.id, j.company_id, eq.id, 'none', NULL,
       GREATEST(ROUND(s.opening_balance, 2), 0), GREATEST(-ROUND(s.opening_balance, 2), 0), 'Opening Balance Equity'
FROM `journal_entries` j
JOIN `suppliers` s ON s.id = j.reference_id AND s.company_id = j.company_id
JOIN `chart_of_accounts` eq ON eq.company_id = j.company_id AND eq.account_code = '3100'
WHERE j.reference_type = 'opening_balance' AND j.memo = CONCAT('Supplier #', s.id, ' opening balance (migration)')
  AND (SELECT COUNT(*) FROM `journal_entry_lines` x WHERE x.journal_entry_id = j.id) = 1;

-- FIN-01 / FIN-02: rebuild the subledger caches strictly from the GL, using the
-- exact sign convention of includes/accounting_engine.php:
--   customers.balance = SUM(debit - credit)   (positive = customer owes us)
--   suppliers.balance = SUM(credit - debit)   (positive = we owe the supplier)
UPDATE `customers` c
LEFT JOIN (SELECT company_id, entity_id, ROUND(SUM(debit - credit), 2) AS bal
             FROM `journal_entry_lines` WHERE entity_type = 'customer' GROUP BY company_id, entity_id) g
       ON g.company_id = c.company_id AND g.entity_id = c.id
SET c.balance = COALESCE(g.bal, 0);

UPDATE `suppliers` s
LEFT JOIN (SELECT company_id, entity_id, ROUND(SUM(credit - debit), 2) AS bal
             FROM `journal_entry_lines` WHERE entity_type = 'supplier' GROUP BY company_id, entity_id) g
       ON g.company_id = s.company_id AND g.entity_id = s.id
SET s.balance = COALESCE(g.bal, 0);

-- -----------------------------------------------------------------------------
-- PHASE 3 — Referential integrity & orphan prevention
-- -----------------------------------------------------------------------------

-- REF-07 / REF-01: purge rows left behind by the old company_delete.php (it ran with
-- FOREIGN_KEY_CHECKS = 0, so cascades never fired). Every table with a company_id
-- is scanned dynamically; child tables are cleaned through their parent.
DROP PROCEDURE IF EXISTS mdms_v7_purge_orphans;
DELIMITER $$
CREATE PROCEDURE mdms_v7_purge_orphans()
BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE t VARCHAR(64);
  DECLARE cur CURSOR FOR
    SELECT TABLE_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'company_id'
       AND TABLE_NAME NOT IN ('companies','audit_logs');
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  SET FOREIGN_KEY_CHECKS = 0;
  -- children whose tenant-scoped parent no longer exists
  DELETE c FROM invoice_items c          LEFT JOIN invoices p          ON p.id = c.invoice_id         WHERE p.id IS NULL;
  DELETE c FROM manifest_items c         LEFT JOIN manifests p         ON p.id = c.manifest_id        WHERE p.id IS NULL;
  DELETE c FROM quotation_items c        LEFT JOIN quotations p        ON p.id = c.quotation_id       WHERE p.id IS NULL;
  DELETE c FROM sales_order_items c      LEFT JOIN sales_orders p      ON p.id = c.sales_order_id     WHERE p.id IS NULL;
  DELETE c FROM sales_return_items c     LEFT JOIN sales_returns p     ON p.id = c.sales_return_id    WHERE p.id IS NULL;
  DELETE c FROM purchase_order_items c   LEFT JOIN purchase_orders p   ON p.id = c.po_id              WHERE p.id IS NULL;
  DELETE c FROM purchase_return_items c  LEFT JOIN purchase_returns p  ON p.id = c.purchase_return_id WHERE p.id IS NULL;
  DELETE c FROM quick_purchase_items c   LEFT JOIN quick_purchases p   ON p.id = c.quick_purchase_id  WHERE p.id IS NULL;
  DELETE c FROM stock_adjustment_items c LEFT JOIN stock_adjustments p ON p.id = c.adjustment_id      WHERE p.id IS NULL;
  DELETE c FROM stock_transfer_items c   LEFT JOIN stock_transfers p   ON p.id = c.transfer_id        WHERE p.id IS NULL;
  DELETE c FROM cycle_count_items c      LEFT JOIN cycle_counts p      ON p.id = c.cycle_count_id     WHERE p.id IS NULL;
  DELETE c FROM price_list_items c       LEFT JOIN price_lists p       ON p.id = c.price_list_id      WHERE p.id IS NULL;
  DELETE c FROM role_permissions c       LEFT JOIN roles p             ON p.id = c.role_id            WHERE p.id IS NULL;
  DELETE c FROM user_roles c             LEFT JOIN users u             ON u.id = c.user_id            WHERE u.id IS NULL;
  DELETE c FROM user_roles c             LEFT JOIN roles r             ON r.id = c.role_id            WHERE r.id IS NULL;
  DELETE c FROM journal_entry_lines c    LEFT JOIN journal_entries p   ON p.id = c.journal_entry_id   WHERE p.id IS NULL;

  -- every tenant table: rows whose company no longer exists
  OPEN cur;
  read_loop: LOOP
    FETCH cur INTO t;
    IF done THEN LEAVE read_loop; END IF;
    SET @q = CONCAT('DELETE x FROM `', t, '` x LEFT JOIN companies c ON c.id = x.company_id WHERE x.company_id IS NOT NULL AND c.id IS NULL');
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
  END LOOP;
  CLOSE cur;
  SET FOREIGN_KEY_CHECKS = 1;
END$$
DELIMITER ;
CALL mdms_v7_purge_orphans();
DROP PROCEDURE IF EXISTS mdms_v7_purge_orphans;

-- REF-07: test/debug artefacts
DELETE FROM `journal_entries`
 WHERE reference_type = 'test'
   AND NOT EXISTS (SELECT 1 FROM `journal_entry_lines` l WHERE l.journal_entry_id = journal_entries.id);

-- REF-07: sales orders whose status was truncated to '' by the invalid enum value
UPDATE `sales_orders` so
SET so.status = CASE
    WHEN EXISTS (SELECT 1 FROM `invoices` i WHERE i.sales_order_id = so.id AND i.status <> 'void')
         THEN IF(EXISTS (SELECT 1 FROM `sales_order_items` x WHERE x.sales_order_id = so.id AND x.qty - x.invoiced_qty > 0.0001),
                 'partially_invoiced', 'fulfilled')
    ELSE 'confirmed' END
WHERE so.status = '' OR so.status IS NULL;

-- REF-04: history tables must never be cascaded away by a master-data delete.
-- (Masters are now archived via is_active = 0; these FKs become RESTRICT.)
DROP PROCEDURE IF EXISTS mdms_v7_restrict_fk;
DELIMITER $$
CREATE PROCEDURE mdms_v7_restrict_fk(IN p_table VARCHAR(64), IN p_col VARCHAR(64),
                                     IN p_ref VARCHAR(64), IN p_new_name VARCHAR(64))
BEGIN
  DECLARE v_name VARCHAR(64) DEFAULT NULL;
  DECLARE v_rule VARCHAR(20) DEFAULT NULL;
  SELECT rc.CONSTRAINT_NAME, rc.DELETE_RULE INTO v_name, v_rule
    FROM information_schema.REFERENTIAL_CONSTRAINTS rc
    JOIN information_schema.KEY_COLUMN_USAGE k
      ON k.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND k.TABLE_NAME = rc.TABLE_NAME
   WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = p_table AND k.COLUMN_NAME = p_col
   LIMIT 1;
  IF v_name IS NOT NULL AND v_rule <> 'RESTRICT' THEN
    SET @q = CONCAT('ALTER TABLE `', p_table, '` DROP FOREIGN KEY `', v_name, '`');
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
    SET @q = CONCAT('ALTER TABLE `', p_table, '` ADD CONSTRAINT `', p_new_name, '` FOREIGN KEY (`', p_col,
                    '`) REFERENCES `', p_ref, '` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE');
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;
CALL mdms_v7_restrict_fk('routes',                      'area_id',     'areas',     'fk_routes_area');
CALL mdms_v7_restrict_fk('delivery_driver_assignments', 'driver_id',   'drivers',   'fk_dda_driver');
CALL mdms_v7_restrict_fk('delivery_driver_assignments', 'vehicle_id',  'vehicles',  'fk_dda_vehicle');
CALL mdms_v7_restrict_fk('delivery_driver_assignments', 'area_id',     'areas',     'fk_dda_area');
CALL mdms_v7_restrict_fk('delivery_driver_assignments', 'route_id',    'routes',    'fk_dda_route');
CALL mdms_v7_restrict_fk('invoices',                    'customer_id', 'customers', 'fk_invoices_customer');
DROP PROCEDURE IF EXISTS mdms_v7_restrict_fk;

-- -----------------------------------------------------------------------------
-- PHASE 4+ sections are appended below as each phase is implemented.
-- -----------------------------------------------------------------------------

-- =============================================================================
-- PHASE 4 AUDIT FOLLOW-UPS (approved)
-- =============================================================================

-- AUD-01: suspense account for legacy walk-in receivables
INSERT IGNORE INTO `chart_of_accounts` (`company_id`, `account_code`, `name`, `type`, `is_system`, `is_active`)
SELECT c.id, '1290', 'Legacy Walk-in Receivable Suspense', 'Asset', 1, 1 FROM `companies` c;

-- AUD-01: legacy AR lines tagged 'customer' with no customer id → 1290 (no subledger entity)
UPDATE `journal_entry_lines` jel
JOIN `journal_entries`   je  ON je.id = jel.journal_entry_id
JOIN `chart_of_accounts` ar  ON ar.id = jel.account_id AND ar.account_code = '1200'
JOIN `chart_of_accounts` sus ON sus.company_id = je.company_id AND sus.account_code = '1290'
SET jel.account_id = sus.id, jel.entity_type = 'none'
WHERE jel.entity_type = 'customer' AND jel.entity_id IS NULL;

-- AUD-02: stock_levels is a cache of stock_ledger (qty_on_hand is signed DECIMAL(14,4))
UPDATE `stock_levels` sl
LEFT JOIN (SELECT company_id, product_id, warehouse_id, SUM(qty_in - qty_out) q
             FROM `stock_ledger` GROUP BY company_id, product_id, warehouse_id) x
       ON x.company_id = sl.company_id AND x.product_id = sl.product_id AND x.warehouse_id = sl.warehouse_id
SET sl.qty_on_hand = COALESCE(x.q, 0);
INSERT INTO `stock_levels` (`company_id`, `product_id`, `warehouse_id`, `qty_on_hand`)
SELECT x.company_id, x.product_id, x.warehouse_id, x.q
FROM (SELECT company_id, product_id, warehouse_id, SUM(qty_in - qty_out) q
        FROM `stock_ledger` GROUP BY company_id, product_id, warehouse_id) x
LEFT JOIN `stock_levels` sl ON sl.product_id = x.product_id AND sl.warehouse_id = x.warehouse_id
WHERE sl.id IS NULL;

-- =============================================================================
-- PHASE 5 — Workflow & reporting schema
-- =============================================================================
DROP PROCEDURE IF EXISTS mdms_v7_add_col;
DELIMITER $$
CREATE PROCEDURE mdms_v7_add_col(IN p_table VARCHAR(64), IN p_col VARCHAR(64), IN p_ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_col) THEN
    SET @q = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_col, '` ', p_ddl);
    PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- WF-01/02: terminal delivery state for voided invoices; document-side return credit
ALTER TABLE `invoices` MODIFY `delivery_status`
  ENUM('pending_delivery','on_manifest','delivered','partially_delivered','returned','cancelled') DEFAULT 'pending_delivery';
CALL mdms_v7_add_col('invoices', 'credited_amount', "DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`");
UPDATE `invoices` SET `delivery_status` = 'cancelled' WHERE `status` = 'void';

-- WF-01: invoice line ↔ sales-order line link (precise invoiced_qty reversal on void)
CALL mdms_v7_add_col('invoice_items', 'sales_order_item_id', "INT(10) UNSIGNED NULL DEFAULT NULL AFTER `invoice_id`");

-- WF-03: per-line return tracking
CALL mdms_v7_add_col('invoice_items', 'returned_qty',       "DECIMAL(14,4) NOT NULL DEFAULT 0 AFTER `bonus_qty`");
CALL mdms_v7_add_col('invoice_items', 'returned_bonus_qty', "DECIMAL(14,4) NOT NULL DEFAULT 0 AFTER `returned_qty`");
CALL mdms_v7_add_col('sales_return_items', 'invoice_item_id', "INT(10) UNSIGNED NULL DEFAULT NULL AFTER `sales_return_id`");
CALL mdms_v7_add_col('sales_return_items', 'bonus_qty',       "DECIMAL(14,4) NOT NULL DEFAULT 0 AFTER `qty`");
ALTER TABLE `sales_return_items` MODIFY `qty` DECIMAL(14,4) NOT NULL;

UPDATE `sales_return_items` sri
JOIN `sales_returns` sr ON sr.id = sri.sales_return_id
JOIN (SELECT invoice_id, product_id, MIN(id) iid FROM `invoice_items` GROUP BY invoice_id, product_id) m
  ON m.invoice_id = sr.invoice_id AND m.product_id = sri.product_id
SET sri.invoice_item_id = m.iid
WHERE sri.invoice_item_id IS NULL;

UPDATE `invoice_items` ii
LEFT JOIN (SELECT invoice_item_id, SUM(qty) q, SUM(bonus_qty) b
             FROM `sales_return_items` WHERE invoice_item_id IS NOT NULL GROUP BY invoice_item_id) x
       ON x.invoice_item_id = ii.id
SET ii.returned_qty = COALESCE(x.q, 0), ii.returned_bonus_qty = COALESCE(x.b, 0);

-- WF-05: manifests that close with failed stops
ALTER TABLE `manifests` MODIFY `status`
  ENUM('draft','out_for_delivery','completed','partially_delivered') DEFAULT 'draft';

-- WF-06: race-free purchase-return numbering (continue from existing count)
INSERT IGNORE INTO `document_sequences` (`company_id`, `doc_type`, `prefix`, `last_number`, `pad_length`)
SELECT c.id, 'purchase_return', 'PRN-',
       (SELECT COUNT(*) FROM `purchase_returns` pr WHERE pr.company_id = c.id), 5
FROM `companies` c;

-- WF-08: partial PO receipts
ALTER TABLE `purchase_orders` MODIFY `status`
  ENUM('draft','approved','partially_received','received') DEFAULT 'draft';
CALL mdms_v7_add_col('purchase_order_items', 'received_qty', "DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `base_qty`");
UPDATE `purchase_order_items` poi
JOIN `purchase_orders` po ON po.id = poi.po_id AND po.status = 'received'
SET poi.received_qty = poi.base_qty
WHERE poi.received_qty = 0;

DROP PROCEDURE IF EXISTS mdms_v7_add_col;
