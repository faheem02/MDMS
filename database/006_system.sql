-- =============================================================================
-- 006_system.sql  |  System tables + GLOBAL SEEDS (modules, packages, permissions)
-- Run this last. seed_demo_company() depends on permissions being seeded first.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- settings  — key/value store per company (or global when company_id IS NULL)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED        NULL COMMENT 'NULL = global setting',
    `key`         VARCHAR(100)    NOT NULL,
    `value`       TEXT                NULL,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_settings_company_key` (`company_id`, `key`),
    CONSTRAINT `fk_settings_company` FOREIGN KEY (`company_id`)
        REFERENCES `companies`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Key/value settings store (global and per-company)';

-- ---------------------------------------------------------------------------
-- audit_logs  — append-only activity trail
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `company_id`  INT UNSIGNED        NULL,
    `user_id`     INT UNSIGNED        NULL,
    `action`      VARCHAR(100)    NOT NULL COMMENT 'e.g. user.login, product.create',
    `entity_type` VARCHAR(60)         NULL COMMENT 'Table name, e.g. products',
    `entity_id`   INT UNSIGNED        NULL,
    `old_data`    JSON                NULL,
    `new_data`    JSON                NULL,
    `ip_address`  VARCHAR(45)         NULL,
    `user_agent`  VARCHAR(255)        NULL,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_company`  (`company_id`),
    KEY `idx_audit_user`     (`user_id`),
    KEY `idx_audit_entity`   (`entity_type`, `entity_id`),
    KEY `idx_audit_created`  (`created_at`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
  COMMENT='Immutable audit trail of user actions';

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
-- SEED: modules  (system-wide catalogue, all tiers)
-- =============================================================================
INSERT IGNORE INTO `modules` (`key`, `label`, `tier`, `description`, `sort_order`) VALUES
-- Tier 1 — Core (always on)
('core',                 'Core System',              1, 'Login, dashboard, settings, user management',          10),
('products',             'Products & Catalogue',     1, 'Product master data, categories, UOM',                 20),
('inventory',            'Inventory Management',     1, 'Stock tracking, adjustments, ledger',                  30),
('sales',                'Sales & Invoicing',        1, 'Sales invoices and basic billing',                     40),
('tax_discount',         'Tax & Discount',           1, 'Tax profiles, discount rules',                         50),
('customers_suppliers',  'Customers & Suppliers',    1, 'Basic party management',                               60),

-- Tier 2 — Standard
('procurement',          'Procurement',              2, 'Purchase orders, GRN, supplier billing',               70),
('roles_permissions',    'Roles & Permissions',      2, 'Custom RBAC roles for staff',                          80),
('accounting_basic',     'Basic Accounting',         2, 'COA, journal entries, P&L',                            90),
('warehouse_multi',      'Multi-Warehouse',          2, 'Multiple warehouse management',                       100),

-- Tier 3 — Premium
('van_sales',            'Van Sales',                3, 'Mobile van sales with route assignment',              110),
('fleet',                'Fleet Management',         3, 'Vehicle tracking, fuel, maintenance',                 120),
('areas_routes',         'Areas & Routes',           3, 'Geographic area and route mapping',                   130),
('accounting_full',      'Full Accounting',          3, 'AP/AR, bank reconciliation, full financials',         140);

-- =============================================================================
-- SEED: packages  (tier bundles with JSON module_keys arrays)
-- =============================================================================
INSERT IGNORE INTO `packages` (`key`, `label`, `description`, `module_keys`, `price`) VALUES
(
    'tier1',
    'Starter',
    'Core modules for small businesses: products, inventory, basic sales, tax, customers/suppliers.',
    JSON_ARRAY('core','products','inventory','sales','tax_discount','customers_suppliers'),
    0.00
),
(
    'tier2',
    'Standard',
    'Everything in Tier 1 plus procurement, RBAC roles, basic accounting, and multi-warehouse.',
    JSON_ARRAY('core','products','inventory','sales','tax_discount','customers_suppliers',
               'procurement','roles_permissions','accounting_basic','warehouse_multi'),
    2999.00
),
(
    'tier3',
    'Premium',
    'Full platform: all Tier 2 modules plus van sales, fleet, areas/routes, and full accounting.',
    JSON_ARRAY('core','products','inventory','sales','tax_discount','customers_suppliers',
               'procurement','roles_permissions','accounting_basic','warehouse_multi',
               'van_sales','fleet','areas_routes','accounting_full'),
    6999.00
);

-- =============================================================================
-- SEED: permissions  (global catalogue — seeded BEFORE seed_demo_company() runs)
-- =============================================================================
INSERT IGNORE INTO `permissions` (`key`, `label`, `module_key`) VALUES
-- core
('dashboard.view',            'View Dashboard',                 'core'),
('settings.view',             'View Settings',                  'core'),
('settings.edit',             'Edit Settings',                  'core'),
('users.view',                'View Users',                     'core'),
('users.create',              'Create Users',                   'core'),
('users.edit',                'Edit Users',                     'core'),
('users.delete',              'Delete Users',                   'core'),

-- products
('products.view',             'View Products',                  'products'),
('products.create',           'Create Products',                'products'),
('products.edit',             'Edit Products',                  'products'),
('products.delete',           'Delete Products',                'products'),
('categories.view',           'View Categories',                'products'),
('categories.create',         'Create Categories',              'products'),
('categories.edit',           'Edit Categories',                'products'),
('categories.delete',         'Delete Categories',              'products'),
('uom.view',                  'View Units of Measure',          'products'),
('uom.create',                'Create UOM',                     'products'),
('uom.edit',                  'Edit UOM',                       'products'),
('uom.delete',                'Delete UOM',                     'products'),

-- inventory
('inventory.view',            'View Inventory',                 'inventory'),
('inventory.adjust',          'Post Stock Adjustments',         'inventory'),
('inventory.transfer',        'Transfer Stock',                 'inventory'),
('stock_ledger.view',         'View Stock Ledger',              'inventory'),

-- sales
('invoices.view',             'View Invoices',                  'sales'),
('invoices.create',           'Create Invoices',                'sales'),
('invoices.edit',             'Edit Invoices',                  'sales'),
('invoices.delete',           'Delete Invoices',                'sales'),
('invoices.void',             'Void Invoices',                  'sales'),
('payments.view',             'View Payments',                  'sales'),
('payments.create',           'Record Payments',                'sales'),

-- tax_discount
('tax_profiles.view',         'View Tax Profiles',              'tax_discount'),
('tax_profiles.create',       'Create Tax Profiles',            'tax_discount'),
('tax_profiles.edit',         'Edit Tax Profiles',              'tax_discount'),
('tax_profiles.delete',       'Delete Tax Profiles',            'tax_discount'),

-- customers_suppliers
('customers.view',            'View Customers',                 'customers_suppliers'),
('customers.create',          'Create Customers',               'customers_suppliers'),
('customers.edit',            'Edit Customers',                 'customers_suppliers'),
('customers.delete',          'Delete Customers',               'customers_suppliers'),
('suppliers.view',            'View Suppliers',                 'customers_suppliers'),
('suppliers.create',          'Create Suppliers',               'customers_suppliers'),
('suppliers.edit',            'Edit Suppliers',                 'customers_suppliers'),
('suppliers.delete',          'Delete Suppliers',               'customers_suppliers'),

-- procurement (tier 2)
('purchases.view',            'View Purchases',                 'procurement'),
('purchases.create',          'Create Purchase Orders',         'procurement'),
('purchases.edit',            'Edit Purchase Orders',           'procurement'),
('purchases.delete',          'Delete Purchase Orders',         'procurement'),
('grn.create',                'Receive Goods (GRN)',            'procurement'),

-- roles_permissions (tier 2)
('roles.view',                'View Roles',                     'roles_permissions'),
('roles.create',              'Create Roles',                   'roles_permissions'),
('roles.edit',                'Edit Roles',                     'roles_permissions'),
('roles.delete',              'Delete Roles',                   'roles_permissions'),

-- accounting_basic (tier 2)
('accounts.view',             'View Accounts (COA)',            'accounting_basic'),
('journals.view',             'View Journal Entries',           'accounting_basic'),
('journals.create',           'Create Journal Entries',         'accounting_basic'),
('reports.pl',                'View P&L Report',                'accounting_basic'),

-- warehouse_multi (tier 2)
('warehouses.view',           'View Warehouses',                'warehouse_multi'),
('warehouses.create',         'Create Warehouses',              'warehouse_multi'),
('warehouses.edit',           'Edit Warehouses',                'warehouse_multi'),

-- van_sales (tier 3)
('van_sales.view',            'View Van Sales',                 'van_sales'),
('van_sales.dispatch',        'Dispatch Van Load',              'van_sales'),

-- fleet (tier 3)
('fleet.view',                'View Fleet',                     'fleet'),
('fleet.manage',              'Manage Fleet',                   'fleet'),

-- areas_routes (tier 3)
('routes.view',               'View Routes',                    'areas_routes'),
('routes.manage',             'Manage Routes',                  'areas_routes'),

-- accounting_full (tier 3)
('ap.view',                   'View Accounts Payable',          'accounting_full'),
('ar.view',                   'View Accounts Receivable',       'accounting_full'),
('bank_recon.view',           'View Bank Reconciliation',       'accounting_full'),
('reports.balance_sheet',     'View Balance Sheet',             'accounting_full'),

-- admin / company management
('company_modules.manage',    'Manage Company Modules',         'core');
