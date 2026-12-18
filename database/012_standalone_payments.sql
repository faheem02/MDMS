-- database/012_standalone_payments.sql
-- Extend core payments table to handle standalone customer and supplier payments,
-- enforcing strict ON DELETE RESTRICT on account references to preserve history.

-- 1. Add supplier_id column
ALTER TABLE payments ADD COLUMN supplier_id INT(10) UNSIGNED DEFAULT NULL AFTER customer_id;

-- 2. Enforce RESTRICT on supplier foreign key
ALTER TABLE payments ADD CONSTRAINT fk_payments_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE RESTRICT;

-- 3. Enforce RESTRICT on customer foreign key (changing from SET NULL if it was set that way previously)
ALTER TABLE payments DROP FOREIGN KEY fk_payments_customer;
ALTER TABLE payments ADD CONSTRAINT fk_payments_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT;

-- 4. Backfill any historical payment rows that didn't populate customer_id (from older invoice flows)
UPDATE payments p 
JOIN invoices i ON p.invoice_id = i.id 
SET p.customer_id = i.customer_id 
WHERE p.customer_id IS NULL;
