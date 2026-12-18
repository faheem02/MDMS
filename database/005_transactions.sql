-- =============================================================================
-- 005_transactions.sql  |  Inventory, parties, sequences, sales
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- stock_levels  — current on-hand quantity per product per warehouse
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stock_levels` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`    INT UNSIGNED    NOT NULL,
    `product_id`    INT UNSIGNED    NOT NULL,
    `warehouse_id`  INT UNSIGNED    NOT NULL,
    `qty_on_hand`   DECIMAL(14,4)   NOT NULL DEFAULT 0.0000,
    `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_stock_product_warehouse` (`product_id`, `warehouse_id`),
    CONSTRAINT `fk_sl_company`   FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)   ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_sl_product`   FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)    ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_sl_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`)  ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Running stock balance per product per warehouse';

-- ---------------------------------------------------------------------------
-- stock_ledger  — immutable ledger of every stock movement
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stock_ledger` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `company_id`    INT UNSIGNED    NOT NULL,
    `product_id`    INT UNSIGNED    NOT NULL,
    `warehouse_id`  INT UNSIGNED    NOT NULL,
    `type`          ENUM(
                        'purchase_in','sale_out','adjustment_in','adjustment_out',
                        'transfer_in','transfer_out','return_in','return_out','opening'
                    )               NOT NULL,
    `qty_in`        DECIMAL(14,4)   NOT NULL DEFAULT 0.0000,
    `qty_out`       DECIMAL(14,4)   NOT NULL DEFAULT 0.0000,
    `balance_after` DECIMAL(14,4)   NOT NULL DEFAULT 0.0000 COMMENT 'Snapshot of qty_on_hand after this entry',
    `unit_cost`     DECIMAL(14,4)       NULL,
    `ref_type`      VARCHAR(60)         NULL COMMENT 'e.g. invoice, purchase_order',
    `ref_id`        INT UNSIGNED        NULL COMMENT 'ID of the reference document',
    `notes`         TEXT                NULL,
    `created_by`    INT UNSIGNED        NULL COMMENT 'users.id',
    `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_sl_product_warehouse` (`product_id`, `warehouse_id`),
    KEY `idx_sl_ref`               (`ref_type`, `ref_id`),
    KEY `idx_sl_created_at`        (`created_at`),
    CONSTRAINT `fk_ledger_company`   FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)   ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_ledger_product`   FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)    ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_ledger_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`)  ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Append-only stock movement ledger';

-- ---------------------------------------------------------------------------
-- customers
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `customers` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `name`        VARCHAR(200)    NOT NULL,
    `email`       VARCHAR(180)        NULL,
    `phone`       VARCHAR(30)         NULL,
    `address`     TEXT                NULL,
    `credit_limit` DECIMAL(14,2)  NOT NULL DEFAULT 0.00,
    `balance`     DECIMAL(14,2)   NOT NULL DEFAULT 0.00 COMMENT 'Positive = owes us',
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_customers_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Customer party records per company';

-- ---------------------------------------------------------------------------
-- suppliers
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `suppliers` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `name`        VARCHAR(200)    NOT NULL,
    `email`       VARCHAR(180)        NULL,
    `phone`       VARCHAR(30)         NULL,
    `address`     TEXT                NULL,
    `balance`     DECIMAL(14,2)   NOT NULL DEFAULT 0.00 COMMENT 'Positive = we owe them',
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_suppliers_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Supplier party records per company';

-- ---------------------------------------------------------------------------
-- document_sequences  — auto-numbering per document type per company
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `document_sequences` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED    NOT NULL,
    `doc_type`    VARCHAR(60)     NOT NULL COMMENT 'e.g. invoice, purchase_order',
    `prefix`      VARCHAR(20)         NULL DEFAULT '',
    `last_number` INT UNSIGNED    NOT NULL DEFAULT 0,
    `pad_length`  TINYINT         NOT NULL DEFAULT 5,
    `updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_docseq_company_type` (`company_id`, `doc_type`),
    CONSTRAINT `fk_docseq_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Auto-incrementing document number sequences per company';

-- ---------------------------------------------------------------------------
-- invoices
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoices` (
    `id`              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`      INT UNSIGNED    NOT NULL,
    `branch_id`       INT UNSIGNED        NULL,
    `warehouse_id`    INT UNSIGNED        NULL,
    `customer_id`     INT UNSIGNED        NULL,
    `invoice_number`  VARCHAR(40)     NOT NULL,
    `invoice_date`    DATE            NOT NULL,
    `due_date`        DATE                NULL,
    `status`          ENUM('draft','confirmed','partial','paid','void') NOT NULL DEFAULT 'draft',
    `subtotal`        DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    `tax_amount`      DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    `discount_amount` DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    `total_amount`    DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    `amount_paid`     DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
    `notes`           TEXT                NULL,
    `created_by`      INT UNSIGNED        NULL,
    `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_invoice_number_company` (`company_id`, `invoice_number`),
    KEY `idx_invoices_customer` (`customer_id`),
    KEY `idx_invoices_date`     (`invoice_date`),
    CONSTRAINT `fk_invoices_company`   FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`)   ON DELETE CASCADE,
    CONSTRAINT `fk_invoices_branch`    FOREIGN KEY (`branch_id`)   REFERENCES `branches`(`id`)    ON DELETE SET NULL,
    CONSTRAINT `fk_invoices_warehouse` FOREIGN KEY (`warehouse_id`)REFERENCES `warehouses`(`id`)  ON DELETE SET NULL,
    CONSTRAINT `fk_invoices_customer`  FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Sales invoices';

-- ---------------------------------------------------------------------------
-- invoice_items
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoice_items` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `invoice_id`    INT UNSIGNED    NOT NULL,
    `product_id`    INT UNSIGNED        NULL,
    `description`   VARCHAR(255)        NULL,
    `uom_id`        INT UNSIGNED        NULL,
    `qty`           DECIMAL(14,4)   NOT NULL,
    `unit_price`    DECIMAL(14,4)   NOT NULL,
    `discount_pct`  DECIMAL(6,3)    NOT NULL DEFAULT 0.000,
    `tax_rate`      DECIMAL(6,3)    NOT NULL DEFAULT 0.000,
    `line_total`    DECIMAL(14,2)   NOT NULL,
    `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_items_invoice` (`invoice_id`),
    CONSTRAINT `fk_items_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_items_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_items_uom`     FOREIGN KEY (`uom_id`)     REFERENCES `units_of_measure`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Line items of a sales invoice';

-- ---------------------------------------------------------------------------
-- payments
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `payments` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`    INT UNSIGNED    NOT NULL,
    `invoice_id`    INT UNSIGNED        NULL,
    `customer_id`   INT UNSIGNED        NULL,
    `amount`        DECIMAL(14,2)   NOT NULL,
    `payment_date`  DATE            NOT NULL,
    `method`        ENUM('cash','card','bank_transfer','cheque','other') NOT NULL DEFAULT 'cash',
    `reference`     VARCHAR(100)        NULL,
    `notes`         TEXT                NULL,
    `created_by`    INT UNSIGNED        NULL,
    `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_payments_invoice`  (`invoice_id`),
    KEY `idx_payments_customer` (`customer_id`),
    CONSTRAINT `fk_payments_company`  FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`)  ON DELETE CASCADE,
    CONSTRAINT `fk_payments_invoice`  FOREIGN KEY (`invoice_id`)  REFERENCES `invoices`(`id`)   ON DELETE SET NULL,
    CONSTRAINT `fk_payments_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Customer payment records';

SET FOREIGN_KEY_CHECKS = 1;
