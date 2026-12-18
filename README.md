# Multi-tenant Distribution Management System (MDMS)

## 1. System Overview
- **Architecture**: A multi-tenant SaaS application built for distribution and supply chain management with robust tenant isolation.
- **Core Stack**: PHP, MySQL (InnoDB), Bootstrap.

## 2. The Golden Rules & Security Invariants
- **Tenant Isolation**: Every query (SELECT, UPDATE, DELETE) and transaction must strictly bind `company_id` directly from `$_SESSION['company_id']`. There is zero reliance on client-side form payloads or URL parameters for identifying tenant boundaries.
- **The CLI Golden Rule (New Invariant)**: ALL scripts—including ad hoc CLI tools, one-off remediations, and debug scripts—MUST explicitly scope data queries and mutations to a specific `company_id` in the main `WHERE` clause. Global database mutations are strictly forbidden.
- **Guard-Agnostic Helpers**: Clean separation of tenant business logic from global/super-admin logic (e.g., `includes/flash_helpers.php` was decoupled to prevent loading tenant-scoped modules inside the super-admin interface).
- **Dynamic Access Control**: Real-time authorization checking exists in `require_login()`, pulling active modules directly from the `company_modules` table on every authenticated request to guarantee instant module revocation. The unified `customers_suppliers` module key is the single canonical gate for all customer and supplier operations.

## 3. Accounting & Financial Invariants
- **Ledger Statements**: A chronological, transaction-by-transaction sum that builds incrementally, starting strictly from the configured `opening_balance`.
- **WHT Deduction**: All invoice charges are strictly computed as `(total_amount - wht_amount)` before affecting the live customer balance.
- **Opening Balance Integrity**: Opening balance delta updates calculate the variance under strict row locks (`SELECT ... FOR UPDATE`) to preserve active transaction balances and prevent TOCTOU race conditions.
- **Independent Reconciliation**: An independent discrepancy detection tool compares the stored, denormalized live `balance` against a clean, raw sum of historical ledger records, visibly reporting `Stored`, `Recomputed`, and any resulting `Difference`.

## 4. Inventory & Stock Movement Invariants
- **Base Unit Normalization**: All stock quantities are converted and permanently stored in normalized base units. Any stock deduction and subsequent restoration rigorously accounts for `packaging_factor` + `bonus_qty`.
- **Void Stock Restoration**: Restocking from a voided invoice explicitly uses the transaction type `return_in` and is valued at the original `cost_price` (never the marked-up selling price) to absolutely protect and maintain true warehouse asset valuation.
- **Referential Integrity**: All master data tables enforce physical database foreign keys with `ON DELETE RESTRICT` for any transaction-bearing entity (`suppliers`, `customers`, etc.), preventing orphaned financial ledgers.

## 5. Completed Modules & Schema Ledger
### Completed Modules (Phase 2 Conclusion)
- Authentication & Onboarding
- Customers & Suppliers CRUD
- Invoicing & Voiding
- Quick Purchases
- Statements & Reconciliation
- Super-Admin Module Management & Audit Logs
- Company Profile Settings

### Database Migration Ledger
The system schema has evolved through the following structured migrations:
- `001_initial_schema.sql` (Core tables, users, companies, packages, modules)
- `002_products_inventory.sql` (Brands, categories, uoms, products)
- `003_customers.sql` (Customers, groups)
- `004_sales_invoices.sql` (Invoices, invoice_items)
- `005_tax_discount_schema.sql` (Taxes, standard discounts)
- `006_stock_ledger_updates.sql` (Stock ledger, stock levels)
- `007_purchases_suppliers.sql` (Suppliers, purchases)
- `008_roles_permissions.sql` (Roles, permissions, role_permissions)
- `009_company_modules.sql` (Company active modules mapping)
- `010_super_admin.sql` (Super-admin users table)
- `011_customer_opening_balance.sql` (Opening balances for customers)
- `012_supplier_opening_balance.sql` (Opening balances for suppliers)
- `013_super_admin_audit.sql` (Audit logging for super-admin actions)
- `014_company_tax_id.sql` (Tax IDs for companies)

## Core Architectural Protocols

### 1. The Golden Rule (Transaction Integrity)
- **Mandate:** Any operation modifying multiple tables (e.g., saving an order, updating a ledger, injecting stock) MUST be wrapped in a `$pdo->beginTransaction()` and `$pdo->commit()` block.
- **Rollback:** A `catch (\Throwable $e)` block must trigger `$pdo->rollBack()` if `$pdo->inTransaction()` is true.
- **Validation:** UPDATE and DELETE statements must verify success using `if ($stmt->rowCount() === 0) { throw new Exception(...); }`.
- **IDOR Protection:** All queries MUST scope to the active tenant using `company_id = ?`.

### 2. The Product Master & Zero-Trust Inputs
- **The Anchor:** The ONLY trusted data points from a frontend line item are the `product_id`, quantities, and the selected UoM strings. 
- **Server-Side Resolution:** Cost prices, tax profile IDs, and discount profile IDs MUST be queried directly from the `products` table (the Master Product record) scoped to `company_id`. Never trust `$_POST['unit_cost']` without verifying it against the master `cost_price`.
- **Profiles:** GST, Further Tax, WHT, and Discount percentages must be fetched from `tax_profiles` and `discount_profiles` using the IDs resolved from the Product Master.

### 3. Units of Measure (UoM) & Packaging Factors
- **Source of Truth:** Packaging factors MUST NEVER be trusted from frontend data. 
- **Resolution:** Factors must be queried server-side strictly from the `product_uom_conversions` table, scoped to `product_id` and `company_id` (`ORDER BY id ASC LIMIT 1` or matching `to_uom_id`). 
- **Fallback:** If no conversion record exists, safely default to a factor of `1.0000`.

### 4. Bonus Stock / BOGO (Free Goods) Logic
- **Inventory vs. Finance Separation:** Bonus units are physically received but financially free.
- **Physical Math:** 
  `ordered_base = (line_uom === 'packaging' ? qty * factor : qty) + loose_qty`
  `bonus_base = (bonus_uom === 'packaging' ? bonus_qty * factor : bonus_qty)`
  `base_qty = ordered_base + bonus_base` (This total goes to `post_stock_movement()`).
- **Financial Math:** `billable_base_qty = ordered_base` (This drives the gross financial cost).
- **Valuation:** The effective landed unit cost must factor in free stock: `net_unit_price = net_total / base_qty`.

### 5. Withholding Tax (WHT) Treatment (Scenario A)
- **Invoice Parity:** WHT is an advance tax deduction at settlement, NOT a discount on the bill.
- **Calculation:** The Grand Total of an invoice or PO must equal `Net + GST + Further Tax`. WHT is calculated and stored in the database (`wht_amount`, `wht_percent`) but is strictly **excluded** from reducing the document's Grand Total.
- **Ledger Impact:** Supplier and Customer ledgers must be credited/debited the FULL Grand Total matching the physical printed invoice. WHT is split out later during the Payment/Settlement phase.

## Phase 5: Sales Orders & Bonus Schemes Engine Rules

1. **Direct-Sale Fulfillment is One-Shot:** Sales Order to Invoice conversion is strictly a 1:1 full-quantity conversion. The direct-sales flow does not support incremental partial deliveries. `invoiced_qty` is set equal to ordered `qty` in a single pass. (The `partially_invoiced` status is reserved strictly for Phase 8 Van Sales).
2. **Stock Shortages Block Conversion (The Golden Rule & Locking Gate):**
   - Atomicity & Locking: Before converting an SO to an Invoice, all product lines must be locked inside the transaction using `SELECT current_stock FROM stock_levels WHERE product_id = ? AND warehouse_id = ? FOR UPDATE`.
   - Total Demand Aggregation: Total required stock must be aggregated per product ID across the ENTIRE document (Total Ordered Base Qty + Total Bonus Base Qty, including cross-product rewards from other lines).
   - Validation Gate: For every unique product, `available_stock >= total_aggregated_base_qty`.
   - Abort Condition: If ANY product is short, roll back immediately and throw an exception identifying the short product(s) and missing quantities. Silent partial conversion is strictly prohibited.
3. **Quotation & Standalone SO Rate Freshness:** Document creation snapshots pricing. BOGO scheme eligibility (`start_date`/`end_date`) is evaluated ONLY at initial document creation (Quotation creation, or standalone Sales Order creation). Converting Quote -> SO -> Invoice must carry forward the exact snapshotted `unit_price`, tax rates, monetary discounts, and bonus quantities. Never re-query live rates or scheme eligibility at conversion time.
4. **Strict Separation of Concerns (Discounts vs. Bonus):** Monetary discounts remain strictly governed by `discount_profiles`. The `discount_schemes` table operates strictly as a Bonus/Free Goods (BOGO) engine.
   - UI Requirement: The `volume_discount` rule type is dormant; the Scheme creation UI must completely hide or disable this option to prevent dead configuration.
5. **BOGO Repeating Multiples & Tier 1 Stacking:**
   - Formula: `scheme_bonus_base = FLOOR(ordered_base_qty / threshold_base_qty) * reward_bonus_qty` (enforcing `threshold_base_qty > 0`).
   - Additive Stacking: `final_bonus_base_qty = manual_bonus_base_qty + scheme_bonus_base`. Both manual inputs and automated bonuses must be normalized to base units before summing.
6. **Base-Unit Normalization & Cross-Product UoM:**
   - `threshold_base_qty` is always evaluated in the purchased product's primary base unit via `product_uom_conversions`.
   - If `reward_product_id` is set, `reward_bonus_qty` is evaluated and deducted in the reward product's primary base unit.
7. **Scheme Precedence (Most Specific Scope Wins):** If multiple active bonus schemes match an item, only ONE scheme executes:
   - 1st Priority: Product-specific (`product_id` match).
   - 2nd Priority: Category-specific (`category_id` match).
   - 3rd Priority: Company-wide (`product_id` IS NULL AND `category_id` IS NULL).
   - Intra-Tier Tiebreaker: If two schemes match at the same precedence tier, the scheme with the highest `id` (most recently created) takes precedence.
