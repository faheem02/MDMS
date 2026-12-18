-- ============================================================
-- 024_phase5_sales_orders.sql
-- Phase 5: Quotations, Sales Orders, Price Lists & Schemes
-- Fully idempotent — safe to re-run.
-- ============================================================

-- ── 1. Feature Flag Registration ──────────────────────────────
INSERT INTO feature_flags (feature_key, module_key, name, description, default_tier)
VALUES (
    'sales_orders',
    'sales',
    'Sales Orders & Quotations',
    'Enables formal quotation, sales order, and partial fulfillment workflow.',
    2
)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description);

-- ── 2. Idempotent column additions to existing tables ─────────

-- 2a. invoices.sales_order_id (back-reference, nullable)
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'invoices'
      AND COLUMN_NAME  = 'sales_order_id'
);
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE invoices ADD COLUMN sales_order_id INT UNSIGNED NULL DEFAULT NULL AFTER customer_id',
    'SELECT ''invoices.sales_order_id already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Index for the new FK column
SET @idx_exists = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'invoices'
      AND INDEX_NAME   = 'idx_invoices_sales_order_id'
);
SET @sql = IF(@idx_exists = 0,
    'ALTER TABLE invoices ADD INDEX idx_invoices_sales_order_id (sales_order_id)',
    'SELECT ''idx already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2b. customers.price_list_id (nullable, assigned per customer)
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'customers'
      AND COLUMN_NAME  = 'price_list_id'
);
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE customers ADD COLUMN price_list_id INT UNSIGNED NULL DEFAULT NULL AFTER credit_limit',
    'SELECT ''customers.price_list_id already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 3. Price Lists ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS price_lists (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    company_id  INT UNSIGNED    NOT NULL,
    name        VARCHAR(100)    NOT NULL,
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_price_lists_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS price_list_items (
    id                INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    price_list_id     INT UNSIGNED    NOT NULL,
    product_id        INT UNSIGNED    NOT NULL,
    custom_base_price DECIMAL(14,4)   NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_price_list_product (price_list_id, product_id),
    INDEX idx_pli_product (product_id),
    CONSTRAINT fk_pli_price_list FOREIGN KEY (price_list_id)
        REFERENCES price_lists (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add FK from customers.price_list_id → price_lists.id (idempotent)
SET @fk_exists = (
    SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
    WHERE CONSTRAINT_SCHEMA    = DATABASE()
      AND TABLE_NAME           = 'customers'
      AND CONSTRAINT_NAME      = 'fk_customers_price_list'
);
SET @sql = IF(@fk_exists = 0,
    'ALTER TABLE customers ADD CONSTRAINT fk_customers_price_list FOREIGN KEY (price_list_id) REFERENCES price_lists (id) ON DELETE SET NULL',
    'SELECT ''fk_customers_price_list already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 4. Discount Scheme Engine ──────────────────────────────────
CREATE TABLE IF NOT EXISTS discount_schemes (
    id                 INT UNSIGNED       NOT NULL AUTO_INCREMENT,
    company_id         INT UNSIGNED       NOT NULL,
    name               VARCHAR(100)       NOT NULL,
    -- Scope: NULL = company-wide; set one or both to restrict scope
    product_id         INT UNSIGNED       NULL DEFAULT NULL,
    category_id        INT UNSIGNED       NULL DEFAULT NULL,
    -- Rule
    rule_type          ENUM('bogo_qty','volume_discount') NOT NULL,
    threshold_qty      DECIMAL(12,4)      NOT NULL COMMENT 'Min qty to trigger (base units)',
    -- Rewards (mutually exclusive per rule_type)
    reward_percent     DECIMAL(5,2)       NULL DEFAULT NULL COMMENT 'Populated for volume_discount only',
    reward_bonus_qty   DECIMAL(12,4)      NULL DEFAULT NULL COMMENT 'Populated for bogo_qty only',
    reward_product_id  INT UNSIGNED       NULL DEFAULT NULL COMMENT 'NULL = same product as purchased',
    -- Validity
    start_date         DATE               NULL DEFAULT NULL,
    end_date           DATE               NULL DEFAULT NULL,
    is_active          TINYINT(1)         NOT NULL DEFAULT 1,
    created_at         DATETIME           NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_ds_company   (company_id),
    INDEX idx_ds_product   (product_id),
    INDEX idx_ds_category  (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 5. Quotations ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS quotations (
    id                INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    company_id        INT UNSIGNED    NOT NULL,
    branch_id         INT UNSIGNED    NULL DEFAULT NULL,
    warehouse_id      INT UNSIGNED    NULL DEFAULT NULL,
    customer_id       INT UNSIGNED    NULL DEFAULT NULL,
    quotation_number  VARCHAR(50)     NOT NULL,
    quotation_date    DATE            NOT NULL,
    expiry_date       DATE            NULL DEFAULT NULL,
    status            ENUM('draft','sent','accepted','rejected','expired','converted')
                                      NOT NULL DEFAULT 'draft',
    subtotal          DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    tax_amount        DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    discount_amount   DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    total_amount      DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    wht_amount        DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    notes             TEXT            NULL DEFAULT NULL,
    created_by        INT UNSIGNED    NULL DEFAULT NULL,
    created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quotation_number (company_id, quotation_number),
    INDEX idx_quotations_company  (company_id),
    INDEX idx_quotations_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quotation_items (
    id                        INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    quotation_id              INT UNSIGNED    NOT NULL,
    product_id                INT UNSIGNED    NULL DEFAULT NULL,
    description               VARCHAR(255)    NULL DEFAULT NULL,
    uom_id                    INT UNSIGNED    NULL DEFAULT NULL,
    qty                       DECIMAL(14,4)   NOT NULL,
    bonus_qty                 DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
    unit_price                DECIMAL(14,4)   NOT NULL,
    standard_discount_percent DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    extra_discount_percent    DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    gst_percent               DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    further_tax_percent       DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    wht_percent               DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    line_total                DECIMAL(14,2)   NOT NULL,
    created_at                DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_qi_quotation (quotation_id),
    INDEX idx_qi_product   (product_id),
    CONSTRAINT fk_qi_quotation FOREIGN KEY (quotation_id)
        REFERENCES quotations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 6. Sales Orders ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS sales_orders (
    id                INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    company_id        INT UNSIGNED    NOT NULL,
    branch_id         INT UNSIGNED    NULL DEFAULT NULL,
    warehouse_id      INT UNSIGNED    NULL DEFAULT NULL,
    customer_id       INT UNSIGNED    NULL DEFAULT NULL,
    quotation_id      INT UNSIGNED    NULL DEFAULT NULL COMMENT 'Source quotation if converted',
    so_number         VARCHAR(50)     NOT NULL,
    order_date        DATE            NOT NULL,
    delivery_due_date DATE            NULL DEFAULT NULL,
    status            ENUM('draft','confirmed','partially_invoiced','fulfilled','cancelled')
                                      NOT NULL DEFAULT 'draft',
    subtotal          DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    tax_amount        DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    discount_amount   DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    total_amount      DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    wht_amount        DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    notes             TEXT            NULL DEFAULT NULL,
    created_by        INT UNSIGNED    NULL DEFAULT NULL,
    created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_so_number (company_id, so_number),
    INDEX idx_so_company   (company_id),
    INDEX idx_so_customer  (customer_id),
    INDEX idx_so_quotation (quotation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_order_items (
    id                        INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    sales_order_id            INT UNSIGNED    NOT NULL,
    product_id                INT UNSIGNED    NULL DEFAULT NULL,
    description               VARCHAR(255)    NULL DEFAULT NULL,
    uom_id                    INT UNSIGNED    NULL DEFAULT NULL,
    qty                       DECIMAL(14,4)   NOT NULL,
    bonus_qty                 DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
    unit_price                DECIMAL(14,4)   NOT NULL,
    standard_discount_percent DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    extra_discount_percent    DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    gst_percent               DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    further_tax_percent       DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    wht_percent               DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    line_total                DECIMAL(14,2)   NOT NULL,
    -- Partial fulfillment tracking
    invoiced_qty              DECIMAL(12,4)   NOT NULL DEFAULT 0.0000,
    invoiced_bonus_qty        DECIMAL(12,4)   NOT NULL DEFAULT 0.0000,
    created_at                DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_soi_so      (sales_order_id),
    INDEX idx_soi_product (product_id),
    CONSTRAINT fk_soi_sales_order FOREIGN KEY (sales_order_id)
        REFERENCES sales_orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 7. FK: invoices.sales_order_id → sales_orders.id ─────────
SET @fk_exists = (
    SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME         = 'invoices'
      AND CONSTRAINT_NAME    = 'fk_invoices_sales_order'
);
SET @sql = IF(@fk_exists = 0,
    'ALTER TABLE invoices ADD CONSTRAINT fk_invoices_sales_order FOREIGN KEY (sales_order_id) REFERENCES sales_orders (id) ON DELETE SET NULL',
    'SELECT ''fk_invoices_sales_order already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 8. Verification SELECT ────────────────────────────────────
SELECT TABLE_NAME, TABLE_ROWS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
      'price_lists','price_list_items','discount_schemes',
      'quotations','quotation_items',
      'sales_orders','sales_order_items'
  )
ORDER BY TABLE_NAME;

SELECT COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME   = 'invoices'
  AND COLUMN_NAME  = 'sales_order_id';

SELECT COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME   = 'customers'
  AND COLUMN_NAME  = 'price_list_id';

SELECT feature_key, module_key, name FROM feature_flags WHERE feature_key = 'sales_orders';
