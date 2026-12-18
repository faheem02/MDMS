<?php
/**
 * includes/access_map.php — single source of truth for page access (fix UI-02).
 *
 * Every gated page is described ONCE here as: required module(s) + feature flag(s)
 * + permission(s) (any-of). layout/navbar.php calls can_access() to decide whether
 * to SHOW a link, and the page itself calls require_access() so a hidden page is
 * also blocked on direct URL access. Change a rule here and both stay in sync.
 */
declare(strict_types=1);

require_once __DIR__ . '/module_gate.php';
require_once __DIR__ . '/permission_gate.php';
require_once __DIR__ . '/settings_helpers.php';

/**
 * @return array<string,array{modules?:string[],flags?:string[],flags_any?:string[],perms?:string[]}>
 *         perms = any-of; modules/flags = all-of; flags_any = at least one ON (v13.6)
 */
function access_rules(): array
{
    return [
        // Sales
        'sales.invoice_new'      => ['modules' => ['sales'], 'flags' => ['direct_invoicing'], 'perms' => ['invoices.create']],
        'sales.invoice.edit_meta'=> ['modules' => ['sales'], 'flags' => ['direct_invoicing'], 'perms' => ['invoices.create']],
        'sales.invoices'         => ['modules' => ['sales'], 'perms' => ['invoices.view']],
        // v10 0.4 (LAW 2): *.view = read-only history (no flag); *.create = New/Edit/Convert (flag-gated)
        // v13 Step 2: dedicated flags. OFF = sidebar hidden + 403 (rows stay in MySQL; ON restores them)
        'sales.quotations'         => ['modules' => ['sales'], 'flags' => ['quotations'], 'perms' => ['invoices.view', 'invoices.create']],
        'sales.quotations.create'  => ['modules' => ['sales'], 'flags' => ['quotations'], 'perms' => ['invoices.create']],
        'sales.sales_orders'       => ['modules' => ['sales'], 'flags' => ['sales_orders'], 'perms' => ['invoices.view', 'invoices.edit']],
        'sales.sales_orders.create'=> ['modules' => ['sales'], 'flags' => ['sales_orders'], 'perms' => ['invoices.edit']],
        'sales.quotations.cancel'  => ['modules' => ['sales'], 'flags' => ['quotations'], 'perms' => ['quotations.cancel', 'invoices.edit']],   // v13.1: write rule
        'sales.sales_orders.cancel'=> ['modules' => ['sales'], 'flags' => ['sales_orders'], 'perms' => ['invoices.edit']],                      // v13.1: write rule
        'sales.quotation_to_so'    => ['modules' => ['sales'], 'flags' => ['quotations', 'sales_orders'], 'perms' => ['invoices.edit']],
        // v13.6 Stage A (P2-10): edit screens + lifecycle actions (same flags as create; edit = invoices.edit)
        'sales.quotations.edit'    => ['modules' => ['sales'], 'flags' => ['quotations'], 'perms' => ['invoices.edit']],
        'sales.quotations.action'  => ['modules' => ['sales'], 'flags' => ['quotations'], 'perms' => ['invoices.edit']],
        'sales.sales_orders.edit'  => ['modules' => ['sales'], 'flags' => ['sales_orders'], 'perms' => ['invoices.edit']],
        'sales.sales_orders.action'=> ['modules' => ['sales'], 'flags' => ['sales_orders'], 'perms' => ['invoices.edit']],
        'purchases.po'             => ['modules' => ['procurement'], 'flags' => ['purchase_orders'], 'perms' => ['purchases.po.view']],
        'purchases.po.create'      => ['modules' => ['procurement'], 'flags' => ['purchase_orders'], 'perms' => ['purchases.po.create']],
        'purchases.po.action'      => ['modules' => ['procurement'], 'flags' => ['purchase_orders'], 'perms' => ['purchases.po.approve', 'purchases.po.receive']],
        'purchases.po.edit'        => ['modules' => ['procurement'], 'flags' => ['purchase_orders'], 'perms' => ['purchases.po.create']],   // v13.6 P2-10: draft only
        'sales.schemes'          => ['modules' => ['sales'], 'flags' => ['bogo_schemes'], 'perms' => ['invoices.edit']],
        'sales.returns'          => ['modules' => ['sales'], 'flags' => ['sales_returns'], 'perms' => ['invoices.view']],
        'sales.customer_payment' => ['modules' => ['customers_suppliers'], 'perms' => ['payments.create', 'invoices.view', 'customers.create']],
        'customers.credit_limit' => ['modules' => ['customers_suppliers'], 'flags' => ['credit_limit_enforcement'], 'perms' => ['customers.credit_override', 'customers.create', 'customers.edit']],   // v14 LAW 2
        'customers.credit_override' => ['modules' => ['customers_suppliers'], 'flags' => ['credit_limit_enforcement'], 'perms' => ['customers.credit_override']],
        'sales.customer_refund'  => ['modules' => ['customers_suppliers'], 'perms' => ['sales.returns.post']],   // v14 FIN-M4: money out → return-posting authority
        'customers.statement'    => ['modules' => ['customers_suppliers'], 'flags' => ['customer_360_view'], 'perms' => ['ar.view', 'customers.view']],
        'suppliers.statement'    => ['modules' => ['customers_suppliers'], 'flags' => ['supplier_360_view'], 'perms' => ['ap.view', 'suppliers.view']],
        'suppliers.payment'      => ['modules' => ['customers_suppliers'], 'perms' => ['suppliers.payment.create']],   // v14 T1-H4
        'reports.territory'      => ['modules' => ['sales', 'areas_routes'], 'flags' => ['territory_tagging'], 'perms' => ['invoices.view']],   // v13 T2-10
        // Purchasing
        'purchases.returns'        => ['modules' => ['procurement'], 'flags' => ['purchase_returns'], 'perms' => ['purchases.view', 'purchases.returns.create']],
        'purchases.returns.create' => ['modules' => ['procurement'], 'flags' => ['purchase_returns'], 'perms' => ['purchases.returns.create']],
        'purchases.quick_purchase'        => ['perms' => ['purchases.view', 'purchases.quick_purchase.create']],
        'purchases.quick_purchase.create' => ['flags' => ['quick_purchase'], 'perms' => ['purchases.quick_purchase.create']],
        // Inventory
        'inventory.adjust'       => ['modules' => ['inventory'], 'flags' => ['stock_adjustments'], 'perms' => ['inventory.adjust']], // v10 0.3: all tiers
        // v13: adjustment documents, cycle counts and transfers are multi-warehouse (Tier 2+) tools;
        // Tier 1 adjusts from Stock Levels (inventory/index.php)
        'inventory.adjust.view'  => ['modules' => ['inventory'], 'flags' => ['warehouse_multi', 'stock_adjustments'], 'perms' => ['inventory.adjust']],   // v13 Step 6: = page guard
        'inventory.adjust.doc'   => ['modules' => ['inventory'], 'flags' => ['warehouse_multi', 'stock_adjustments'], 'perms' => ['inventory.adjust']],
        'inventory.transfers.view' => ['modules' => ['inventory'], 'flags' => ['warehouse_multi'], 'perms' => ['inventory.adjust', 'inventory.transfer']],
        'inventory.multi_wh'     => ['modules' => ['inventory'], 'flags' => ['warehouse_multi'], 'perms' => ['inventory.adjust']],
        'inventory.warehouses'   => ['modules' => ['inventory'], 'flags' => ['warehouse_multi'], 'perms' => ['inventory.view']],
        'inventory.warehouses.manage'  => ['modules' => ['inventory'], 'flags' => ['warehouse_multi'], 'perms' => ['warehouses.manage']],    // v13.6 P3-6
        'inventory.warehouses.archive' => ['modules' => ['inventory'], 'flags' => ['warehouse_multi'], 'perms' => ['warehouses.archive']],   // v13.6 P3-6
        // v13.7 B1: per-warehouse valuation (requires_flag warehouse_multi is enforced by feature_flag()), transfer note
        'inventory.warehouse_valuation' => ['modules' => ['inventory'], 'flags' => ['warehouse_valuation'], 'perms' => ['inventory.view']],
        'inventory.transfer_print'      => ['modules' => ['inventory'], 'flags' => ['warehouse_multi'], 'perms' => ['inventory.adjust', 'inventory.transfer']],
        // v13.7 B1: delivery gate passes — operational documents (no journal, no stock movement)
        'inventory.gate_passes'          => ['modules' => ['inventory', 'sales'], 'flags' => ['gate_pass'], 'perms' => ['gate_passes.view', 'gate_passes.manage', 'gate_passes.cancel']],
        'inventory.gate_passes.create'   => ['modules' => ['inventory', 'sales'], 'flags' => ['gate_pass'], 'perms' => ['gate_passes.manage']],
        'inventory.gate_passes.dispatch' => ['modules' => ['inventory', 'sales'], 'flags' => ['gate_pass'], 'perms' => ['gate_passes.manage']],
        'inventory.gate_passes.cancel'   => ['modules' => ['inventory', 'sales'], 'flags' => ['gate_pass'], 'perms' => ['gate_passes.cancel']],
        'inventory.gate_passes.print'    => ['modules' => ['inventory', 'sales'], 'flags' => ['gate_pass'], 'perms' => ['gate_passes.view', 'gate_passes.manage', 'gate_passes.cancel']],
        'inventory.gate_passes.bulk_invoices' => ['modules' => ['inventory', 'sales'], 'flags' => ['gate_pass', 'receipt_print'], 'perms' => ['gate_passes.view', 'gate_passes.manage', 'gate_passes.cancel']],
        // Accounting
        'accounting.vouchers'        => ['modules' => ['accounting_basic'], 'perms' => ['journals.create', 'payments.create']],
        // v11 Phase 1A (LAW 2): history is viewable read-only with accounts.view; creation is per-flag
        // v12 Phase 1B
        'sales.receipt_print'        => ['modules' => ['sales'], 'flags' => ['receipt_print'], 'perms' => ['invoices.view']],
        'products.labels'            => ['modules' => ['products'], 'flags' => ['product_labels'], 'perms' => ['products.view']],
        'accounting.vouchers.view'   => ['modules' => ['accounting_basic'], 'perms' => ['accounts.view', 'journals.create', 'payments.create', 'expenses.create']],
        'accounting.expenses'        => ['modules' => ['accounting_basic'], 'flags' => ['expenses'], 'perms' => ['expenses.create', 'journals.create']],   // v14 T1-H4
        'accounting.vouchers_full'   => ['modules' => ['accounting_basic'], 'flags' => ['vouchers_full'], 'perms' => ['journals.create']],
        'accounting.banks'           => ['modules' => ['accounting_basic'], 'flags' => ['bank_accounts'], 'perms' => ['accounts.view', 'bank_recon.view']],
        'accounting.banks.manage'    => ['modules' => ['accounting_basic'], 'flags' => ['bank_accounts'], 'perms' => ['journals.create']],
        'accounting.cash_book'         => ['modules' => ['accounting_basic'], 'flags' => ['cash_book'], 'perms' => ['accounts.view']],
        'accounting.cash_book.capital' => ['modules' => ['accounting_basic'], 'flags' => ['cash_book'], 'perms' => ['journals.create']],
        'accounting.day_close'       => ['modules' => ['accounting_basic'], 'flags' => ['day_close_lock'], 'perms' => ['accounts.view']],
        'accounting.notes'           => ['modules' => ['accounting_basic', 'accounting_full'], 'flags' => ['credit_debit_notes'], 'perms' => ['journals.create']],
        'accounting.trial_balance'   => ['modules' => ['accounting_basic'], 'flags' => ['trial_balance'], 'perms' => ['accounts.view']],
        'accounting.pl'              => ['modules' => ['accounting_basic'], 'perms' => ['reports.pl']],
        'accounting.balance_sheet'   => ['modules' => ['accounting_basic'], 'flags' => ['balance_sheet'], 'perms' => ['reports.balance_sheet']],
        'accounting.general_ledger'  => ['modules' => ['accounting_full'], 'flags' => ['ledger_drilldown'], 'perms' => ['accounts.view']],
        'accounting.cash_flow'       => ['modules' => ['accounting_basic', 'accounting_full'], 'flags' => ['cash_flow_statement'], 'perms' => ['accounts.view']],
        'accounting.aging'           => ['modules' => ['accounting_basic', 'accounting_full'], 'flags' => ['aging_reports'], 'perms' => ['accounts.view']],
        // v13.6 P3-7: read-only Tax & WHT summary — tax columns OR WHT deduction (both live under tax_discount)
        'accounting.tax_wht'         => ['modules' => ['accounting_basic', 'tax_discount'], 'flags_any' => ['tax_columns_ui', 'wht_deduction'], 'perms' => ['accounts.view']],
        // Fleet / delivery
        'fleet.menu'             => ['modules' => ['fleet'], 'perms' => ['fleet.view']],
    ];
}

function can_access(string $page): bool
{
    $rules = access_rules();
    if (!isset($rules[$page]) || empty($_SESSION['user_id'])) {
        return false;
    }
    $r   = $rules[$page];
    $cid = (int)($_SESSION['company_id'] ?? 0);
    foreach ($r['modules'] ?? [] as $m) {
        if (!module_active($m)) return false;
    }
    foreach ($r['flags'] ?? [] as $f) {
        if (empty(feature_flag($cid, $f))) return false;
    }
    if (!empty($r['flags_any'])) {   // v13.6: e.g. tax report = tax_columns_ui OR wht_deduction
        $anyOn = false;
        foreach ($r['flags_any'] as $f) {
            if (!empty(feature_flag($cid, $f))) { $anyOn = true; break; }
        }
        if (!$anyOn) return false;
    }
    if (!empty($r['perms'])) {
        foreach ($r['perms'] as $p) {
            if (user_can($p)) return true;
        }
        return false;
    }
    return true;
}

/** Page-header guard: same rule as the navbar link, 403 otherwise. */
function require_access(string $page): void
{
    if (!can_access($page)) {
        http_response_code(403);
        $title = 'Access denied';
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $title . '</title></head><body style="font-family:sans-serif;padding:2rem">'
           . '<h2>Access denied</h2><p>This feature is not enabled for your company or your role.</p>'
           . '<p><a href="' . (defined('BASE_URL') ? BASE_URL : '') . '/modules/dashboard/index.php">Back to dashboard</a></p></body></html>';
        exit;
    }
}

/**
 * v10 LAW 2: a flag-off feature keeps its read-only history reachable. Navbar shows
 * the list link when create is allowed OR the company already has rows to look at.
 */
function company_has_rows(string $table): bool
{
    static $cache = [];
    $allowed = ['sales_orders', 'quotations', 'purchase_returns', 'stock_adjustments', 'cycle_counts', 'stock_transfers'];
    if (!in_array($table, $allowed, true)) {
        return false;
    }
    $cid = (int)($_SESSION['company_id'] ?? 0);
    if (!isset($cache[$table])) {
        try {
            $st = get_pdo()->prepare("SELECT 1 FROM `{$table}` WHERE company_id = ? LIMIT 1");
            $st->execute([$cid]);
            $cache[$table] = (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

/** Show a list link: create allowed, or view allowed and history exists. */
function nav_list_visible(string $viewRule, string $createRule, string $table): bool
{
    return can_access($createRule) || (can_access($viewRule) && company_has_rows($table));
}

/**
 * v13 Step 6: is a permission meaningful for this company right now (its module is active and,
 * when it gates pages, at least one of those pages has its modules + flags ON)? Used to filter the
 * role matrix; permissions that are not available stay stored on roles but are not shown.
 */
function permission_available(string $key, ?string $module_key): bool
{
    static $memo = [];
    $cid = (int)($_SESSION['company_id'] ?? 0);
    if (in_array($key, tenant_inert_permissions(), true)) {
        return false;   // v13.1: Super-Admin-only or not checked by any tenant page
    }
    if (isset($memo[$cid][$key])) {
        return $memo[$cid][$key];
    }
    $alias = ['purchases' => ['procurement', null], 'warehouse_multi' => ['inventory', 'warehouse_multi']];
    [$mod, $flag] = $alias[(string)$module_key] ?? [(string)$module_key, null];
    $ok = ($mod === '' || module_active($mod)) && ($flag === null || !empty(feature_flag($cid, $flag)));
    if ($ok) {
        $used = false;
        foreach (access_rules() as $r) {
            if (!in_array($key, $r['perms'] ?? [], true)) {
                continue;
            }
            $used = true;
            $pass = true;
            foreach ($r['modules'] ?? [] as $m) { if (!module_active($m)) { $pass = false; break; } }
            if ($pass) {
                foreach ($r['flags'] ?? [] as $f) { if (empty(feature_flag($cid, $f))) { $pass = false; break; } }
            }
            if ($pass && !empty($r['flags_any'])) {
                $anyOn = false;
                foreach ($r['flags_any'] as $f) { if (!empty(feature_flag($cid, $f))) { $anyOn = true; break; } }
                $pass = $anyOn;
            }
            if ($pass) { $used = false; break; }   // at least one page uses it → available
        }
        $ok = !$used;
    }
    return $memo[$cid][$key] = $ok;
}

/** Owner role = the system role named Owner (always full access; cannot be edited down or deleted). */
function is_owner_role(array $role): bool
{
    return !empty($role['is_system']) && strcasecmp(trim((string)$role['name']), 'Owner') === 0;
}

/**
 * v13.1: permissions a tenant role matrix must never offer. company_modules.manage is Super-Admin only;
 * the rest are registered in `permissions` but no tenant page or action checks them yet (granting them
 * would do nothing). They stay in the DB and on existing roles (preserved by roles/save.php) and are
 * simply not shown or assignable. Remove a key from this list when a page starts checking it.
 */
function tenant_inert_permissions(): array
{
    return [
        'categories.create',
        'categories.delete',
        'categories.edit',
        'company_modules.manage',
        'dashboard.view',
        'grn.create',
        'inventory.stock.adjust',
        'invoices.delete',
        'payments.view',
        'purchases.create',
        'purchases.delete',
        'purchases.edit',
        'roles.create',
        'roles.delete',
        'roles.edit',
        'settings.edit',
        'settings.view',
        'stock_ledger.view',
        'tax_profiles.delete',
        'tax_profiles.edit',
        'uom.create',
        'uom.delete',
        'uom.edit',
        'users.delete',
        'van_sales.dispatch',
        'van_sales.view',
        'warehouses.create',
        'warehouses.edit',
        'warehouses.view',
    ];
}
