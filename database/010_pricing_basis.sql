-- ============================================================
-- 010_pricing_basis.sql
-- Adds price_basis to products so the system knows whether
-- cost_price/sale_price are expressed per base unit or per
-- packaging unit (outer carton, bag, etc.).
-- ============================================================

ALTER TABLE products
    ADD COLUMN price_basis ENUM('base','packaging') NOT NULL DEFAULT 'base'
    AFTER reorder_level;
