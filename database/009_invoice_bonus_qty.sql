-- =============================================================================
-- 009_invoice_bonus_qty.sql
-- Phase 1 schema additions:
--   1. invoice_items  — bonus_qty + 5 rate snapshot columns
--   2. invoices       — wht_amount + balance_due
--   3. document_sequences — auto-numbering table (was referenced in seeder but never created)
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- 1. invoice_items additions
-- ---------------------------------------------------------------------------
-- bonus_qty: free units given on a line. Does NOT affect line_total pricing
-- but DOES get deducted from stock alongside paid qty.
ALTER TABLE `invoice_items`
    ADD COLUMN IF NOT EXISTS `bonus_qty`
        DECIMAL(10,2) NOT NULL DEFAULT 0.00
        COMMENT 'Free/bonus units on this line — deducted from stock but not priced'
        AFTER `qty`,

    -- Snapshot discount rates at time of sale (so historical invoices are immutable)
    ADD COLUMN IF NOT EXISTS `standard_discount_percent`
        DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Snapshot of discount_profile.standard_discount_percent at sale time'
        AFTER `bonus_qty`,
    ADD COLUMN IF NOT EXISTS `extra_discount_percent`
        DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Snapshot of discount_profile.extra_discount_percent at sale time'
        AFTER `standard_discount_percent`,

    -- Snapshot tax rates at time of sale
    ADD COLUMN IF NOT EXISTS `gst_percent`
        DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Snapshot of tax_profile.gst_percent at sale time'
        AFTER `extra_discount_percent`,
    ADD COLUMN IF NOT EXISTS `further_tax_percent`
        DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Snapshot of tax_profile.further_tax_percent at sale time'
        AFTER `gst_percent`,
    ADD COLUMN IF NOT EXISTS `wht_percent`
        DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'Snapshot of tax_profile.wht_percent at sale time (WHT is deductive)'
        AFTER `further_tax_percent`;

-- ---------------------------------------------------------------------------
-- 2. invoices additions
-- WHT accounting:
--   total_amount  = subtotal - discount_amount + tax_amount  (what the invoice charges)
--   wht_amount    = sum of line WHT deductions                (buyer withholds this)
--   balance_due   = total_amount - wht_amount - amount_paid  (what customer actually owes)
-- ---------------------------------------------------------------------------
ALTER TABLE `invoices`
    ADD COLUMN IF NOT EXISTS `wht_amount`
        DECIMAL(14,2) NOT NULL DEFAULT 0.00
        COMMENT 'Total WHT deducted from this invoice (deductive, buyer pays to govt)'
        AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `balance_due`
        DECIMAL(14,2) NOT NULL DEFAULT 0.00
        COMMENT 'total_amount - wht_amount - amount_paid; updated on each payment'
        AFTER `amount_paid`;

-- ---------------------------------------------------------------------------
-- 3. document_sequences — sequential auto-numbering per company per doc type
--    (Referenced in seed_demo_company() but table was missing from Phase 0 SQL)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `document_sequences` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `doc_type`    VARCHAR(50)     NOT NULL COMMENT 'e.g. invoice, sku, receipt',
    `prefix`      VARCHAR(20)     NOT NULL DEFAULT '',
    `last_number` INT UNSIGNED    NOT NULL DEFAULT 0,
    `pad_length`  TINYINT         NOT NULL DEFAULT 5 COMMENT 'Zero-pad to this many digits',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_doc_seq_company_type` (`company_id`, `doc_type`),
    CONSTRAINT `fk_docseq_company`
        FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Sequential document numbering per company';

-- Seed the invoice sequence for the demo company if it doesn't already exist
INSERT IGNORE INTO `document_sequences` (company_id, doc_type, prefix, last_number, pad_length)
SELECT id, 'invoice', 'INV-', 0, 5 FROM companies WHERE slug = 'demo-traders-ltd';

INSERT IGNORE INTO `document_sequences` (company_id, doc_type, prefix, last_number, pad_length)
SELECT id, 'sku', 'SKU-', 0, 4 FROM companies WHERE slug = 'demo-traders-ltd';

SET FOREIGN_KEY_CHECKS = 1;
