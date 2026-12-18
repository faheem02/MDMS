<?php
/**
 * modules/dashboard/index.php — Phase 1 Dashboard with live KPI data
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_login();
require_module('core');

$pdo        = get_pdo();
$company_id = (int) $_SESSION['company_id'];

$bookerAssignment = get_active_booker_assignment((int)$_SESSION['user_id'], $company_id);
if (empty($_SESSION['is_owner']) && $bookerAssignment !== null) {
    require_once __DIR__ . '/booker_dashboard.php';
    exit;
}

$wh_id      = null; // default warehouse

// ── Default warehouse ─────────────────────────────────────
$wh = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 LIMIT 1');
$wh->execute([$company_id]);
$wh_row = $wh->fetch();
$wh_id = $wh_row ? (int)$wh_row['id'] : null;

// ── Permissions ───────────────────────────────────────────
$can_view_sales = user_can('invoices.view');
$can_view_customers = user_can('customers.view');
$can_view_inventory = user_can('inventory.stock.view');

// ── Default Initialization ────────────────────────────────
$today = ['total' => 0, 'count' => 0];
$stock_value = 0.0;
$outstanding_amt = 0.0;
$total_products = 0;
$low_stock_rows = [];
$recent_invoices = [];

// ── KPIs ──────────────────────────────────────────────────
// Today's sales
if ($can_view_sales) {
    $today_sales_row = $pdo->prepare(
        'SELECT COALESCE(SUM(total_amount),0) AS total, COUNT(*) AS count
         FROM invoices
         WHERE company_id = ? AND invoice_date = CURDATE() AND status != "void"'
    );
    $today_sales_row->execute([$company_id]);
    $today = $today_sales_row->fetch();
}

// v11 INV-05: Inventory value straight from GL 1300 (ties to Trial Balance / Balance Sheet)
require_once __DIR__ . '/../../includes/ledger_reports.php';
if ($can_view_inventory) {
    $stock_value = gl_account_balance($pdo, $company_id, '1300');

    // Total products
    $prod_count = $pdo->prepare('SELECT COUNT(*) FROM products WHERE company_id = ? AND is_active = 1');
    $prod_count->execute([$company_id]);
    $total_products = (int) $prod_count->fetchColumn();
}

// v11 INV-05: Receivables vs customer advances (sub-ledger) and net GL 1200
$customer_advances = 0.0;
$gl_1200 = 0.0;
if ($can_view_customers) {
    $ar = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN balance > 0 THEN balance END),0) AS open_ar,
                                COALESCE(SUM(CASE WHEN balance < 0 THEN ABS(balance) END),0) AS advances
                           FROM customers WHERE company_id = ?');
    $ar->execute([$company_id]);
    $arRow = $ar->fetch(PDO::FETCH_ASSOC);
    $outstanding_amt   = round((float)$arRow['open_ar'], 2);
    $customer_advances = round((float)$arRow['advances'], 2);
    $gl_1200 = gl_account_balance($pdo, $company_id, '1200');
}

// v11 INV-05: Net profit from the GL (same classification as the P&L report)
$can_view_profit = user_can('reports.pl') || user_can('accounts.view');
$profit_today = $profit_month = ['revenue' => 0, 'cogs' => 0, 'opex' => 0, 'net' => 0];
if ($can_view_profit && module_active('accounting_basic')) {
    $profit_today = gl_profit($pdo, $company_id, date('Y-m-d'), date('Y-m-d'));
    $profit_month = gl_profit($pdo, $company_id, date('Y-m-01'), date('Y-m-d'));
}

// ── Low-stock list ────────────────────────────────────────
if ($can_view_inventory) {
    $low_stock = $pdo->prepare(
        'SELECT p.id, p.name, p.sku, p.reorder_level,
                COALESCE(SUM(sl.qty_on_hand),0) AS qty_on_hand
         FROM products p
         LEFT JOIN stock_levels sl ON sl.product_id = p.id AND sl.company_id = p.company_id
         WHERE p.company_id = ? AND p.is_active = 1
         GROUP BY p.id
         HAVING qty_on_hand <= p.reorder_level
         ORDER BY qty_on_hand ASC
         LIMIT 10'
    );
    $low_stock->execute([$company_id]);
    $low_stock_rows = $low_stock->fetchAll();
}

// ── Recent invoices ───────────────────────────────────────
if ($can_view_sales) {
    $recent_inv = $pdo->prepare(
        'SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount,
                i.balance_due, i.status,
                COALESCE(c.name,"Walk-in") AS customer_name
         FROM invoices i
         LEFT JOIN customers c ON c.id = i.customer_id
         WHERE i.company_id = ?
         ORDER BY i.created_at DESC
         LIMIT 7'
    );
    $recent_inv->execute([$company_id]);
    $recent_invoices = $recent_inv->fetchAll();
}

$page_title = 'Dashboard';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<!-- Page Header -->
<div class="page-header dash-hero">
    <div>
        <h1 class="page-title mb-1"><i class="bi bi-speedometer2"></i> Distribution Command</h1>
        <div class="text-muted-sm">Welcome back<?= !empty($_SESSION['user_name']) ? ', ' . htmlspecialchars((string)$_SESSION['user_name'], ENT_QUOTES, 'UTF-8') : '' ?> &mdash; <?= date('l, d F Y') ?></div>
    </div>
</div>

<!-- KPI Cards -->
<div class="row g-3 mb-4">
    <?php if ($can_view_sales): ?>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card kpi-gradient-blue">
            <div class="kpi-card-body">
                <div class="kpi-icon"><i class="bi bi-receipt"></i></div>
                <div class="kpi-meta">
                    <div class="kpi-label">Today's Sales</div>
                    <div class="kpi-value">PKR <?= number_format((float)$today['total'], 0) ?></div>
                    <div class="kpi-sub"><?= (int)$today['count'] ?> invoice(s)</div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($can_view_inventory): ?>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card kpi-gradient-teal">
            <div class="kpi-card-body">
                <div class="kpi-icon"><i class="bi bi-boxes"></i></div>
                <div class="kpi-meta">
                    <div class="kpi-label">Inventory Value (GL 1300)</div>
                    <div class="kpi-value">PKR <?= number_format($stock_value, 0) ?></div>
                    <div class="kpi-sub"><?= $total_products ?> active product(s)</div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($can_view_customers): ?>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card kpi-gradient-violet">
            <div class="kpi-card-body">
                <div class="kpi-icon"><i class="bi bi-clock-history"></i></div>
                <div class="kpi-meta">
                    <div class="kpi-label">Receivables (Open AR)</div>
                    <div class="kpi-value" id="kpiOpenAr">PKR <?= number_format($outstanding_amt, 0) ?></div>
                    <div class="kpi-sub">Advances PKR <span id="kpiAdvances"><?= number_format($customer_advances, 0) ?></span> · Net GL 1200 PKR <span id="kpiGl1200"><?= number_format($gl_1200, 0) ?></span></div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($can_view_inventory): ?>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card kpi-gradient-amber">
            <div class="kpi-card-body">
                <div class="kpi-icon"><i class="bi bi-exclamation-triangle"></i></div>
                <div class="kpi-meta">
                    <div class="kpi-label">Low Stock</div>
                    <div class="kpi-value"><?= count($low_stock_rows) ?></div>
                    <div class="kpi-sub">Items at/below reorder level</div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($can_view_profit && module_active('accounting_basic')): ?>
<!-- v11 INV-05: GL net profit (Revenue 4xxx - COGS 5xxx - Opex 6xxx), ties to the P&L report -->
<div class="row g-3 mb-4">
    <?php foreach (['today' => ["Today's Net Profit", $profit_today, date('Y-m-d'), date('Y-m-d')], 'month' => ["This Month's Net Profit", $profit_month, date('Y-m-01'), date('Y-m-d')]] as $pk => [$plabel, $p, $pf, $pt]): ?>
    <div class="col-md-6">
        <div class="card shadow-sm h-100"><div class="card-body py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div><div class="small text-muted text-uppercase"><?= e($plabel) ?></div>
                    <div class="fs-4 fw-bold <?= $p['net'] < 0 ? 'text-danger' : 'text-success' ?>" id="kpiProfit_<?= $pk ?>">PKR <?= number_format($p['net'], 2) ?></div></div>
                <?php if (user_can('reports.pl')): ?><a class="small" href="<?= BASE_URL ?>/modules/accounting/profit_and_loss.php?start_date=<?= $pf ?>&end_date=<?= $pt ?>">P&amp;L ›</a><?php endif; ?>
            </div>
            <div class="small text-muted mt-1">Revenue <?= number_format($p['revenue'], 2) ?> − COGS <?= number_format($p['cogs'], 2) ?> − Expenses <?= number_format($p['opex'], 2) ?></div>
        </div></div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Analytics Charts -->
<div class="row g-3 mb-4">
    <div class="col-lg-7">
        <div class="card chart-card h-100">
            <div class="card-header d-flex align-items-center justify-content-between border-0 pb-0">
                <div>
                    <div class="fw-700">Revenue Overview</div>
                    <div class="text-muted-sm">Weekly distribution momentum</div>
                </div>
                <span class="badge text-bg-primary-subtle text-primary">Trend</span>
            </div>
            <div class="card-body pt-2">
                <div id="chartRevenue"></div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card chart-card h-100">
            <div class="card-header d-flex align-items-center justify-content-between border-0 pb-0">
                <div>
                    <div class="fw-700">Operations Mix</div>
                    <div class="text-muted-sm">Sales · Stock · Receivables</div>
                </div>
                <span class="badge text-bg-secondary-subtle">Live KPIs</span>
            </div>
            <div class="card-body pt-2">
                <div id="chartDistribution"
                     data-sales="<?= htmlspecialchars((string)(float)($today['total'] ?? 0), ENT_QUOTES, 'UTF-8') ?>"
                     data-stock="<?= htmlspecialchars((string)$stock_value, ENT_QUOTES, 'UTF-8') ?>"
                     data-outstanding="<?= htmlspecialchars((string)$outstanding_amt, ENT_QUOTES, 'UTF-8') ?>"
                     data-lowstock="<?= htmlspecialchars((string)count($low_stock_rows), ENT_QUOTES, 'UTF-8') ?>"></div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <!-- Low Stock -->
    <?php if ($can_view_inventory): ?>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="bi bi-exclamation-triangle text-warning"></i>
                Low Stock Alerts
            </div>
            <div class="card-body p-0">
                <?php if (empty($low_stock_rows)): ?>
                <div class="p-4 text-center text-muted-sm">
                    <i class="bi bi-check-circle-fill text-success d-block fs-3 mb-2"></i>
                    All products are adequately stocked.
                </div>
                <?php else: ?>
                <table class="table table-sm mb-0">
                    <thead><tr><th>Product</th><th>SKU</th><th class="text-end">On Hand</th><th class="text-end">Min Qty</th></tr></thead>
                    <tbody>
                    <?php foreach ($low_stock_rows as $r): ?>
                    <tr>
                        <td class="fw-500">
                            <a href="<?= BASE_URL ?>/modules/products/form.php?id=<?= e($r['id']) ?>" class="text-decoration-none">
                                <?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?>
                            </a>
                        </td>
                        <td class="text-muted-sm font-monospace"><?= htmlspecialchars($r['sku'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-end">
                            <span class="badge badge-low-stock"><?= number_format((float)$r['qty_on_hand'],2) ?></span>
                        </td>
                        <td class="text-end text-muted-sm"><?= number_format((float)$r['reorder_level'],2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Recent Invoices -->
    <?php if ($can_view_sales): ?>
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
                <span><i class="bi bi-receipt me-2 text-primary"></i>Recent Invoices</span>
                <?php if (mod('sales')): ?>
                <a href="<?= BASE_URL ?>/modules/sales/index.php" class="text-muted-sm text-decoration-none">View all <i class="bi bi-arrow-right"></i></a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recent_invoices)): ?>
                <div class="p-4 text-center text-muted-sm">
                    <i class="bi bi-receipt d-block fs-3 mb-2 text-muted"></i>
                    No invoices yet.
                    <?php if (mod('sales')): ?>
                    <a href="<?= BASE_URL ?>/modules/sales/invoice_new.php" class="d-block mt-2">Create your first invoice</a>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <table class="table table-sm mb-0">
                    <thead><tr><th>Invoice #</th><th>Customer</th><th>Date</th><th class="text-end">Total</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent_invoices as $inv): ?>
                    <tr>
                        <td><a href="<?= BASE_URL ?>/modules/sales/invoice_view.php?id=<?= e($inv['id']) ?>" class="fw-600 text-decoration-none"><?= htmlspecialchars($inv['invoice_number'], ENT_QUOTES, 'UTF-8') ?></a></td>
                        <td><?= htmlspecialchars($inv['customer_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-muted-sm"><?= e($inv['invoice_date']) ?></td>
                        <td class="text-end fw-600">PKR <?= number_format((float)$inv['total_amount'],2) ?></td>
                        <td><span class="badge status-<?= e($inv['status']) ?>"><?= e(ucfirst((string)$inv['status'])) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
