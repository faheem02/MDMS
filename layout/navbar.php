<?php
require_once __DIR__ . '/../includes/module_gate.php';
require_once __DIR__ . '/../includes/access_map.php'; // UI-02: shared gates with page headers
/**
 * layout/navbar.php — Sidebar navigation + opens main-content div.
 * footer.php closes main-content and #app-layout.
 *
 * Driven by $_SESSION['active_modules'] — only shows menu groups for active modules.
 */
$current_url  = $_SERVER['REQUEST_URI'] ?? '';
$active_mods  = $_SESSION['active_modules'] ?? [];
$user_name    = $_SESSION['user_name']    ?? 'User';
$company_name = ''; // lazy-loaded below if needed

// Get company name from session cache or DB (first request only)
if (!empty($_SESSION['company_id']) && empty($_SESSION['company_name'])) {
    // Cache it in the session to avoid a query on every page
    try {
        $__pdo = get_pdo();
        $__row = $__pdo->prepare('SELECT name, slug FROM companies WHERE id = ? LIMIT 1');
        $__row->execute([$_SESSION['company_id']]);
        $__co  = $__row->fetch();
        $_SESSION['company_name'] = $__co['name'] ?? APP_NAME;
        $_SESSION['company_slug'] = $__co['slug'] ?? '';
    } catch (Throwable $e) {
        $_SESSION['company_name'] = APP_NAME;
    }
}
$company_name = $_SESSION['company_name'] ?? APP_NAME;

// Helper: is this URL the current page?
if (!function_exists('nav_active')) {   // UI-06: safe if the navbar is included twice
function nav_active(string $path): string {
    $raw = !empty($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : ($_SERVER['SCRIPT_NAME'] ?? '');
    $uri = (string)parse_url($raw, PHP_URL_PATH);
    return str_ends_with($uri, ltrim($path, '/')) ? 'active' : '';
}
}

// Helper: is any URL in group the current page?
if (!function_exists('group_active')) {
function group_active(array $paths): bool {
    $raw = !empty($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : ($_SERVER['SCRIPT_NAME'] ?? '');
    $uri = (string)parse_url($raw, PHP_URL_PATH);
    foreach ($paths as $p) {
        if (str_ends_with($uri, ltrim($p, '/'))) return true;
    }
    return false;
}
}

// Helper: module enabled?
if (!function_exists('mod')) {
function mod(string $key): bool {
    return in_array($key, $_SESSION['active_modules'] ?? [], true);
}
}

// Ensure user_can() is available for permission-gated nav items
if (!function_exists('user_can')) {
    require_once __DIR__ . '/../includes/permission_gate.php';
}
?>
<!-- ══════════════════════════════════════════════════════
     SIDEBAR
════════════════════════════════════════════════════════ -->
<aside class="sidebar" id="appSidebar">

    <!-- Brand + desktop rail toggle (v8) -->
    <div class="sidebar-header">
        <a class="sidebar-brand" href="<?= BASE_URL ?>/modules/dashboard/index.php" data-label="<?= e(APP_NAME) ?> Dashboard">
            <span class="brand-logo-pill"><img src="<?= BASE_URL ?>/assets/img/logo.svg" alt="<?= e(APP_NAME) ?> logo" width="30" height="30"></span>
            <span class="brand-name">BANAM KHATA<small>DISTRIBUTION</small></span>
        </a>
        <button type="button" class="sidebar-rail-btn d-none d-lg-inline-flex" id="sidebarRailToggle"
                aria-label="Collapse sidebar" aria-controls="appSidebar" title="Collapse / expand sidebar">
            <i class="bi bi-chevron-double-left" aria-hidden="true"></i>
        </button>
    </div>

    <!-- Company -->
    <div class="sidebar-company">
        <i class="bi bi-building me-1"></i>
        <?= htmlspecialchars($company_name, ENT_QUOTES, 'UTF-8') ?>
        <?php if (!empty($_SESSION['company_slug'])): ?>
        <div class="company-code" title="Company code — needed at login if your e-mail is used by several companies">Code: <?= e($_SESSION['company_slug']) ?></div>
        <?php endif; ?>
    </div>

    <!-- Navigation -->
    <nav class="sidebar-nav">

        <!-- Dashboard (always visible) -->
        <a class="sidebar-link <?= nav_active('/modules/dashboard/index.php') ?>"
           href="<?= BASE_URL ?>/modules/dashboard/index.php">
            <i class="bi bi-speedometer2 me-2"></i> Dashboard
        </a>

        <?php if (mod('sales') && (user_can('invoices.create') || user_can('invoices.view'))): ?>
        <?php $isActive = group_active(['/modules/sales/invoice_new.php', '/modules/sales/invoices.php', '/modules/sales/index.php', '/modules/sales/quotations_list.php', '/modules/sales/sales_orders_list.php', '/modules/sales/schemes_list.php', '/modules/reports/territory_sales.php', '/modules/sales/returns_list.php', '/modules/sales/return_create.php', '/modules/sales/return_view.php']); ?>
        <a class="sidebar-link <?= $isActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#salesCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $isActive ? 'true' : 'false' ?>">
            <i class="bi bi-receipt me-2"></i> Sales
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $isActive ? 'show' : '' ?>" id="salesCollapse">
            <?php if (can_access('sales.invoice_new')): ?>
                <a class="sidebar-sublink <?= nav_active('/modules/sales/invoice_new.php') ?>" href="<?= BASE_URL ?>/modules/sales/invoice_new.php">New Invoice</a>
            <?php endif; ?>
            
            <?php if (can_access('sales.quotations')): /* v13: OFF hides the link */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/sales/quotations_list.php') ?>" href="<?= BASE_URL ?>/modules/sales/quotations_list.php">Quotations</a>
            <?php endif; ?>
            <?php if (can_access('sales.sales_orders')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/sales/sales_orders_list.php') ?>" href="<?= BASE_URL ?>/modules/sales/sales_orders_list.php">Sales Orders</a>
            <?php endif; ?>

            <?php if (can_access('sales.schemes')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/sales/schemes_list.php') ?>" href="<?= BASE_URL ?>/modules/sales/schemes_list.php">Bonus Schemes</a>
            <?php endif; ?>

            <?php if (user_can('invoices.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/sales/invoices.php') ?: nav_active('/modules/sales/index.php') ?>" href="<?= BASE_URL ?>/modules/sales/index.php">Invoices</a>
            <?php endif; ?>
            <?php if (can_access('sales.returns')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/sales/returns_list.php') ?>" href="<?= BASE_URL ?>/modules/sales/returns_list.php">Sales Returns</a>
            <?php endif; ?>
            
            <?php if (can_access('reports.territory')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/reports/territory_sales.php') ?>" href="<?= BASE_URL ?>/modules/reports/territory_sales.php">Territory Sales</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (mod('products') && (user_can('products.view') || (mod('tax_discount') && user_can('tax_profiles.view')))): ?>
        <?php $isActive = group_active(['/modules/products/index.php', '/modules/products/labels.php', '/modules/categories/index.php', '/modules/tax/index.php', '/modules/discounts/index.php', '/modules/uom/index.php']); ?>
        <a class="sidebar-link <?= $isActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#catalogCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $isActive ? 'true' : 'false' ?>">
            <i class="bi bi-box-seam me-2"></i> Catalog
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $isActive ? 'show' : '' ?>" id="catalogCollapse">
            <?php if (user_can('products.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/products/index.php') ?>" href="<?= BASE_URL ?>/modules/products/index.php">Products List</a>
            <?php if (can_access('products.labels')): /* v12 */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/products/labels.php') ?>" href="<?= BASE_URL ?>/modules/products/labels.php">Labels</a>
            <?php endif; ?>
            <?php endif; ?>
            <?php if (user_can('categories.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/categories/index.php') ?>" href="<?= BASE_URL ?>/modules/categories/index.php">Categories</a>
            <?php endif; ?>
            <?php if (user_can('uom.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/uom/index.php') ?>" href="<?= BASE_URL ?>/modules/uom/index.php">Units of Measure</a>
            <?php endif; ?>
            <?php if (mod('tax_discount') && user_can('tax_profiles.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/tax/index.php') ?>" href="<?= BASE_URL ?>/modules/tax/index.php">Tax Profiles</a>
            <a class="sidebar-sublink <?= nav_active('/modules/discounts/index.php') ?>" href="<?= BASE_URL ?>/modules/discounts/index.php">Discount Profiles</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php
        // Purchase sub-module nav logic:
        //   PO: requires procurement parent module + view permission
        //   QP: Tier 1 (customers_suppliers, no procurement) → always available
        //       Tier 2 (procurement active) → only if quick_purchase feature_flag is ON
        $has_base_purchasing = mod('customers_suppliers');
        $nav_has_po          = can_access('purchases.po');   // v13: procurement + purchase_orders flag + perm
        $nav_has_qp          = $has_base_purchasing
                               && (!mod('procurement') || feature_flag($_SESSION['company_id'] ?? 0, 'quick_purchase'))
                               && user_can('purchases.quick_purchase.create');
        $nav_has_history     = ($has_base_purchasing || mod('procurement'))
                               && (can_access('purchases.po') || user_can('purchases.quick_purchase.view') || user_can('purchases.view'));
        if ($nav_has_po || $nav_has_qp || $nav_has_history):
        ?>
        <?php $isActive = group_active(['/modules/purchases/quick_purchase.php', '/modules/purchases/index.php', '/modules/purchases/po_list.php', '/modules/purchases/po_new.php', '/modules/purchases/returns.php']); ?>
        <a class="sidebar-link <?= $isActive ? '' : 'collapsed' ?> d-flex align-items-center"
           href="#purchasesCollapse" data-bs-toggle="collapse"
           aria-expanded="<?= $isActive ? 'true' : 'false' ?>">
            <i class="bi bi-cart-plus me-2"></i> Purchases
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $isActive ? 'show' : '' ?>" id="purchasesCollapse">
            <?php if ($nav_has_qp): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/purchases/quick_purchase.php') ?>" href="<?= BASE_URL ?>/modules/purchases/quick_purchase.php">Quick Purchase</a>
            <?php endif; ?>
            <?php if ($nav_has_po): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/purchases/po_list.php') ?>" href="<?= BASE_URL ?>/modules/purchases/po_list.php">Purchase Orders</a>
            <?php endif; ?>
            <?php if ($nav_has_history): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/purchases/index.php') ?>" href="<?= BASE_URL ?>/modules/purchases/index.php">Purchase History</a>
            <?php endif; ?>
            <?php if (can_access('purchases.returns')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/purchases/returns.php') ?>" href="<?= BASE_URL ?>/modules/purchases/returns.php">Purchase Returns</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>


        <?php if (mod('inventory') && (user_can('inventory.view') || user_can('inventory.adjust') || can_access('inventory.gate_passes'))): /* v10 INV-04; v13.7 gate-pass-only roles */ ?>
        <?php $invActive = group_active(['/modules/inventory/index.php', '/modules/inventory/warehouse_valuation.php', '/modules/inventory/gate_passes.php', '/modules/inventory/gate_pass_new.php', '/modules/inventory/gate_pass_view.php', '/modules/inventory/gate_pass_print.php', '/modules/inventory/transfer_print.php', '/modules/inventory/transfer_list.php', '/modules/inventory/transfer_form.php', '/modules/inventory/adjustments_list.php', '/modules/inventory/adjustment_form.php', '/modules/inventory/cycle_list.php', '/modules/inventory/cycle_form.php']); ?>
        <a class="sidebar-link <?= $invActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#inventoryCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $invActive ? 'true' : 'false' ?>">
            <i class="bi bi-archive me-2"></i> Inventory
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $invActive ? 'show' : '' ?>" id="inventoryCollapse">
            <a class="sidebar-sublink <?= nav_active('/modules/inventory/index.php') ?>" href="<?= BASE_URL ?>/modules/inventory/index.php">Stock Levels</a>
            <?php if (can_access('inventory.adjust.view')): /* v13: Tier 1 manages adjustments from Stock Levels */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/inventory/adjustments_list.php') ?: nav_active('/modules/inventory/adjustment_form.php') ?>" href="<?= BASE_URL ?>/modules/inventory/adjustments_list.php">Stock Adjustments</a>
            <a class="sidebar-sublink <?= nav_active('/modules/inventory/cycle_list.php') ?: nav_active('/modules/inventory/cycle_form.php') ?>" href="<?= BASE_URL ?>/modules/inventory/cycle_list.php">Cycle Counts</a>
            <?php endif; ?>
            <?php if (can_access('inventory.transfers.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/inventory/transfer_list.php') ?>" href="<?= BASE_URL ?>/modules/inventory/transfer_list.php">Stock Transfers</a>
            <?php endif; ?>
            <?php if (can_access('inventory.warehouse_valuation')): /* v13.7 B1 */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/inventory/warehouse_valuation.php') ?>" href="<?= BASE_URL ?>/modules/inventory/warehouse_valuation.php">Stock Valuation</a>
            <?php endif; ?>
            <?php if (can_access('inventory.gate_passes')): /* v13.7 B1 */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/inventory/gate_passes.php') ?: nav_active('/modules/inventory/gate_pass_new.php') ?: nav_active('/modules/inventory/gate_pass_view.php') ?: nav_active('/modules/inventory/gate_pass_print.php') ?>" href="<?= BASE_URL ?>/modules/inventory/gate_passes.php">Delivery Gate Passes</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (mod('customers_suppliers') && (user_can('suppliers.create') || user_can('suppliers.view') || can_access('suppliers.payment'))): ?>
        <?php $isActive = group_active(['/modules/suppliers/index.php', '/modules/suppliers/create.php', '/modules/suppliers/edit.php', '/modules/suppliers/opening_balance.php', '/modules/suppliers/statement.php', '/modules/purchases/supplier_payment.php']); ?>
        <a class="sidebar-link <?= $isActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#suppliersCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $isActive ? 'true' : 'false' ?>">
            <i class="bi bi-truck me-2"></i> Suppliers
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $isActive ? 'show' : '' ?>" id="suppliersCollapse">
            <?php if (user_can('suppliers.view') || user_can('suppliers.create')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/suppliers/index.php') ?>" href="<?= BASE_URL ?>/modules/suppliers/index.php">Add Suppliers</a>
            <?php endif; ?>
            <?php if (can_access('suppliers.statement')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/suppliers/statement.php') ?>" href="<?= BASE_URL ?>/modules/suppliers/statement.php">Supplier Ledger</a>
            <?php endif; ?>
            <?php if (can_access('suppliers.payment')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/purchases/supplier_payment.php') ?>" href="<?= BASE_URL ?>/modules/purchases/supplier_payment.php">Supplier Payment</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (mod('customers_suppliers') && (user_can('customers.create') || user_can('customers.view') || user_can('payments.create'))): ?>
        <?php $isActive = group_active(['/modules/customers/index.php', '/modules/customers/statement.php', '/modules/customers/opening_balance.php', '/modules/sales/standalone_payment.php']); ?>
        <a class="sidebar-link <?= $isActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#customersCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $isActive ? 'true' : 'false' ?>">
            <i class="bi bi-people me-2"></i> Customers
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $isActive ? 'show' : '' ?>" id="customersCollapse">
            <?php if (user_can('customers.view')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/customers/index.php') ?>" href="<?= BASE_URL ?>/modules/customers/index.php">Customers List</a>
            <?php endif; ?>
            <?php if (can_access('customers.statement')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/customers/statement.php') ?>" href="<?= BASE_URL ?>/modules/customers/statement.php">Customer Ledger</a>
            <?php endif; ?>
            <?php if (can_access('sales.customer_payment')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/sales/standalone_payment.php') ?>" href="<?= BASE_URL ?>/modules/sales/standalone_payment.php">Customer Payment</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (can_access('inventory.warehouses')): ?>
        <a class="sidebar-link <?= nav_active('/modules/inventory/warehouses.php') ?>" href="<?= BASE_URL ?>/modules/inventory/warehouses.php">
            <i class="bi bi-building me-2"></i> Warehouses
        </a>
        <?php endif; ?>

        <?php if (mod('accounting_basic') && (user_can('accounts.view') || user_can('journals.create') || user_can('reports.pl') || can_access('accounting.expenses') || can_access('accounting.vouchers_full') || can_access('accounting.banks'))): ?>
        <?php $isActive = group_active(['/modules/accounting/vouchers.php', '/modules/accounting/cash_book.php', '/modules/accounting/trial_balance.php', '/modules/accounting/profit_and_loss.php', '/modules/accounting/customer_ledger.php', '/modules/accounting/supplier_ledger.php', '/modules/accounting/balance_sheet.php', '/modules/accounting/cash_flow.php', '/modules/accounting/tax_wht_report.php', '/modules/accounting/credit_debit_notes.php', '/modules/accounting/aging_reports.php', '/modules/accounting/general_ledger.php', '/modules/accounting/banks.php', '/modules/accounting/bank_ledger.php']); ?>
        <a class="sidebar-link <?= $isActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#accountingCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $isActive ? 'true' : 'false' ?>">
            <i class="bi bi-calculator me-2"></i> Accounting
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $isActive ? 'show' : '' ?>" id="accountingCollapse">
            <?php if (can_access('accounting.cash_book')): /* v11 ACC-03 */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/accounting/cash_book.php') ?>" href="<?= BASE_URL ?>/modules/accounting/cash_book.php"><?= htmlspecialchars((string)feature_value((int)$_SESSION['company_id'], 'cashbook_title_label', 'Cash Book')) ?></a>
            <?php endif; ?>
            <?php if (can_access('accounting.banks')): /* v13 Step 5 */ ?>
            <a class="sidebar-sublink <?= nav_active('/modules/accounting/banks.php') ?: nav_active('/modules/accounting/bank_ledger.php') ?>" href="<?= BASE_URL ?>/modules/accounting/banks.php">Banks</a>
            <?php endif; ?>
            <?php
            $nav_exp = can_access('accounting.expenses');
            $nav_vf  = can_access('accounting.vouchers_full');
            if ($nav_exp || $nav_vf):
                $nav_v_lbl = ($nav_exp && $nav_vf) ? 'Expenses &amp; Vouchers' : ($nav_exp ? 'Expense Management' : 'Vouchers');
            ?>
            <a class="sidebar-sublink <?= nav_active('/modules/accounting/vouchers.php') ?>" href="<?= BASE_URL ?>/modules/accounting/vouchers.php"><?= $nav_v_lbl ?></a>
            <?php endif; ?>
            <?php /* v14 Phase F: Customer / Supplier ledgers live under Customers / Suppliers → Statement */ ?>
            <?php if (can_access('accounting.notes')): ?>
            <a class="sidebar-sublink <?= nav_active('/modules/accounting/credit_debit_notes.php') ?>" href="<?= BASE_URL ?>/modules/accounting/credit_debit_notes.php">Credit &amp; Debit Notes</a>
            <?php endif; ?>
            <?php
            // Reports sub-group visibility guards — module flag AND user permission
            // UI-02: identical rules to the page headers (includes/access_map.php)
            $has_tb  = can_access('accounting.trial_balance');
            $has_pl  = can_access('accounting.pl');
            $has_bs  = can_access('accounting.balance_sheet');
            $has_cf  = can_access('accounting.cash_flow');      // accounting_full + cash_flow_statement
            $has_ag  = can_access('accounting.aging');          // accounting_full + aging_reports
            $has_tw  = can_access('accounting.tax_wht');        // v13.6 P3-7: tax_columns_ui OR wht_deduction
            $reportsActive = group_active(['/modules/accounting/trial_balance.php', '/modules/accounting/profit_and_loss.php', '/modules/accounting/balance_sheet.php', '/modules/accounting/cash_flow.php', '/modules/accounting/aging_reports.php', '/modules/accounting/general_ledger.php', '/modules/accounting/tax_wht_report.php']);
            if ($has_tb || $has_pl || $has_bs || $has_cf || $has_ag || $has_tw):
            ?>
            <!-- Reports nested collapse (lives inside #accountingCollapse) -->
            <a class="sidebar-sublink d-flex align-items-center <?= $reportsActive ? '' : 'collapsed' ?>"
               href="#reportsDropdown"
               data-bs-toggle="collapse"
               data-bs-parent="#accountingCollapse"
               aria-expanded="<?= $reportsActive ? 'true' : 'false' ?>">
                <i class="bi bi-bar-chart-line me-2"></i> Reports
                <i class="bi bi-chevron-down ms-auto small"></i>
            </a>
            <div class="collapse <?= $reportsActive ? 'show' : '' ?>" id="reportsDropdown">
                <?php if ($has_tb): ?>
                <a class="sidebar-sublink ps-4 <?= nav_active('/modules/accounting/trial_balance.php') ?>"
                   href="<?= BASE_URL ?>/modules/accounting/trial_balance.php">Trial Balance</a>
                <?php endif; ?>
                <?php if ($has_pl): ?>
                <a class="sidebar-sublink ps-4 <?= nav_active('/modules/accounting/profit_and_loss.php') ?>"
                   href="<?= BASE_URL ?>/modules/accounting/profit_and_loss.php">Profit & Loss</a>
                <?php endif; ?>
                <?php if ($has_bs): ?>
                <a class="sidebar-sublink ps-4 <?= nav_active('/modules/accounting/balance_sheet.php') ?>"
                   href="<?= BASE_URL ?>/modules/accounting/balance_sheet.php">Balance Sheet</a>
                <?php endif; ?>
                <?php if ($has_cf): ?>
                <a class="sidebar-sublink ps-4 <?= nav_active('/modules/accounting/cash_flow.php') ?>"
                   href="<?= BASE_URL ?>/modules/accounting/cash_flow.php">Cash Flow</a>
                <?php endif; ?>
                <?php if ($has_ag): ?>
                <a class="sidebar-sublink ps-4 <?= nav_active('/modules/accounting/aging_reports.php') ?>"
                   href="<?= BASE_URL ?>/modules/accounting/aging_reports.php">AR/AP Aging</a>
                <?php endif; ?>
                            <?php if ($has_tw): ?>
                <a class="sidebar-sublink ps-4 <?= nav_active('/modules/accounting/tax_wht_report.php') ?>"
                   href="<?= BASE_URL ?>/modules/accounting/tax_wht_report.php">Tax &amp; WHT Summary</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (module_active('areas_routes') && user_can('routes.view')): ?>
        <?php $distActive = group_active(['/modules/distribution/areas.php', '/modules/distribution/routes.php']); ?>
        <a class="sidebar-link <?= $distActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#distributionCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $distActive ? 'true' : 'false' ?>">
            <i class="bi bi-geo-alt me-2"></i> Area & Territory
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $distActive ? 'show' : '' ?>" id="distributionCollapse">
            <a class="sidebar-sublink <?= nav_active('/modules/distribution/areas.php') ?>" href="<?= BASE_URL ?>/modules/distribution/areas.php">Areas</a>
            <a class="sidebar-sublink <?= nav_active('/modules/distribution/routes.php') ?>" href="<?= BASE_URL ?>/modules/distribution/routes.php">Sub-Areas (Routes)</a>
        </div>
        <?php endif; ?>

        <?php if (module_active('fleet') && user_can('fleet.view')): ?>
        <?php $fleetActive = group_active(['/modules/fleet/index.php', '/modules/fleet/drivers.php', '/modules/fleet/vehicles.php', '/modules/fleet/assignments.php', '/modules/fleet/assignment_history.php', '/modules/fleet/expenses.php', '/modules/fleet/assignment_edit.php']); ?>
        <a class="sidebar-link <?= $fleetActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#fleetCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $fleetActive ? 'true' : 'false' ?>">
            <i class="bi bi-truck me-2"></i> Fleet Management
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $fleetActive ? 'show' : '' ?>" id="fleetCollapse">
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/index.php') ?>" href="<?= BASE_URL ?>/modules/fleet/index.php">Fleet Dashboard</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/drivers.php') ?>" href="<?= BASE_URL ?>/modules/fleet/drivers.php">Drivers Master</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/vehicles.php') ?>" href="<?= BASE_URL ?>/modules/fleet/vehicles.php">Vehicles Master</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/assignments.php') ?>" href="<?= BASE_URL ?>/modules/fleet/assignments.php">Driver Assignments</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/assignment_history.php') ?>" href="<?= BASE_URL ?>/modules/fleet/assignment_history.php">Assignment History</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/expenses.php') ?>" href="<?= BASE_URL ?>/modules/fleet/expenses.php">Fleet Expenses</a>
        </div>
        <?php endif; ?>

        <?php if (can_access('fleet.menu')): /* UI-02: module AND permission */ ?>
        <?php $deliveryActive = group_active(['/modules/fleet/manifest_builder.php', '/modules/fleet/manifest_list.php', '/modules/fleet/manifest_settlement.php', '/modules/fleet/manifest_view.php', '/modules/fleet/manifest_print.php', '/modules/fleet/reconciliation_list.php', '/modules/fleet/reconciliation_process.php']); ?>
        <a class="sidebar-link <?= $deliveryActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#collapseDelivery" data-bs-toggle="collapse" 
           aria-expanded="<?= $deliveryActive ? 'true' : 'false' ?>">
            <i class="bi bi-box-seam me-2"></i> Delivery
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $deliveryActive ? 'show' : '' ?>" id="collapseDelivery">
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/manifest_builder.php') ?>" href="<?= BASE_URL ?>/modules/fleet/manifest_builder.php">Dispatch Manifest</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/manifest_list.php') ?>" href="<?= BASE_URL ?>/modules/fleet/manifest_list.php">Active Manifests</a>
            <a class="sidebar-sublink <?= nav_active('/modules/fleet/reconciliation_list.php') ?>" href="<?= BASE_URL ?>/modules/fleet/reconciliation_list.php">Cash Reconciliation</a>
        </div>
        <?php endif; ?>

        <?php if (module_active('roles_permissions') && (!empty($_SESSION['is_owner']) || user_can('users.view'))): ?>
        <?php $staffActive = group_active(['/modules/users/index.php', '/modules/users/management.php']); ?>
        <a class="sidebar-link <?= $staffActive ? '' : 'collapsed' ?> d-flex align-items-center" 
           href="#staffCollapse" data-bs-toggle="collapse" 
           aria-expanded="<?= $staffActive ? 'true' : 'false' ?>">
            <i class="bi bi-people me-2"></i> Staff
            <i class="bi bi-chevron-down ms-auto"></i>
        </a>
        <div class="collapse <?= $staffActive ? 'show' : '' ?>" id="staffCollapse">
            <a class="sidebar-sublink <?= nav_active('/modules/users/index.php') ?>" href="<?= BASE_URL ?>/modules/users/index.php">Add Staff</a>
            <a class="sidebar-sublink <?= nav_active('/modules/users/management.php') ?>" href="<?= BASE_URL ?>/modules/users/management.php">Staff Management</a>
        </div>
        <?php endif; ?>

        <?php if (mod('roles_permissions') && (!empty($_SESSION['is_owner']) || user_can('roles.view'))): ?>
        <a class="sidebar-link <?= nav_active('/modules/roles/index.php') ?>"
           href="<?= BASE_URL ?>/modules/roles/index.php">
            <i class="bi bi-shield-lock me-2"></i> Roles
        </a>
        <?php endif; ?>

        <?php if (!empty($_SESSION['is_owner'])): ?>
        <a class="sidebar-link <?= nav_active('/modules/settings/index.php') ?>"
           href="<?= BASE_URL ?>/modules/settings/index.php">
            <i class="bi bi-gear me-2"></i> Settings
        </a>
        <?php endif; ?>

    </nav>

    <!-- User footer -->
    <div class="sidebar-footer">
        <div class="sidebar-user">
            <div class="avatar"><?= mb_strtoupper(mb_substr($user_name, 0, 1)) ?></div>
            <div class="flex-1 overflow-hidden">
                <div class="sidebar-user-name text-truncate">
                    <?= htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') ?>
                </div>
                <form method="POST" action="<?= BASE_URL ?>/auth/logout.php" class="m-0">
                    <button type="submit" class="btn btn-link p-0 sidebar-logout">
                        <i class="bi bi-box-arrow-right me-1"></i>Logout
                    </button>
                </form>
            </div>
        </div>
    </div>
</aside>

<!-- ══════════════════════════════════════════════════════
     MAIN CONTENT (opened here, closed in footer.php)
════════════════════════════════════════════════════════ -->
<div class="main-content">
<header class="app-topbar">
    <button type="button"
            class="topbar-icon-btn"
            id="sidebarCollapseBtn"
            aria-label="Toggle sidebar"
            aria-controls="appSidebar"
            title="Collapse / expand sidebar">
        <i class="bi bi-layout-sidebar-inset" aria-hidden="true"></i>
    </button>
    <span class="app-topbar-title text-truncate">
        <?= htmlspecialchars($page_title ?? APP_NAME, ENT_QUOTES, 'UTF-8') ?>
    </span>
    <div class="app-topbar-actions ms-auto d-flex align-items-center gap-2">
        <button type="button"
                class="topbar-icon-btn theme-toggle"
                id="themeToggle"
                aria-label="Switch between day and night mode"
                title="Switch between day and night mode">
            <span class="theme-on-light"><i class="bi bi-moon-stars-fill" aria-hidden="true"></i><span class="theme-label">Night</span></span>
            <span class="theme-on-dark"><i class="bi bi-sun-fill" aria-hidden="true"></i><span class="theme-label">Day</span></span>
        </button>
    </div>
</header>
<div class="page-body">
