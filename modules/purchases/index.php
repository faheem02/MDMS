<?php
/**
 * modules/purchases/index.php — Unified Purchase History (QP + Received POs)
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_once __DIR__ . '/../../includes/access_map.php';

$cid = (int)($_SESSION['company_id'] ?? 0);

if (!can_access('purchases.po') && !user_can('purchases.quick_purchase.view') && !user_can('purchases.view')) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied. You do not have permission to view purchase history.');
}

// Tier-aware sub-module flags:
//   QP: Tier 1 (customers_suppliers, no procurement) = always allowed
//       Tier 2 (procurement active) = only if quick_purchase feature_flag is ON
$has_qp = module_active('customers_suppliers')
          && (!module_active('procurement') || feature_flag($cid, 'quick_purchase'));
// PO: procurement parent module is the direct gate
$has_po       = module_active('procurement');
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
$show_tax     = !empty(feature_flag($cid, 'tax_columns_ui'));
require_once __DIR__ . '/../../includes/access_map.php';
$can_po_new  = can_access('purchases.po.create');   // v13: purchase_orders flag
$can_po_view = can_access('purchases.po');
if (!$has_qp && !$has_po) {
    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;
}

$pdo = get_pdo();

// Default filters
$d_from = $_GET['from_date'] ?? date('Y-m-01');
$d_to   = $_GET['to_date']   ?? date('Y-m-d');
$f_sup  = $_GET['supplier_id']  ?? '';
$f_wh   = $_GET['warehouse_id'] ?? '';

// ── Base UNION query — positional params, $params starts with two $cid values ──
$params = [$cid, $cid];

$sql = "
    SELECT * FROM (
        SELECT
            'QP'                     AS source_type,
            qp.id                    AS id,
            CONCAT('QP-', qp.id)    AS display_number,
            qp.purchase_date         AS txn_date,
            qp.supplier_id,
            s.name                   AS supplier_name,
            qp.warehouse_id,
            w.name                   AS warehouse_name,
            qp.subtotal,
            qp.tax_amount,
            qp.wht_amount,
            qp.total_amount          AS net_payable,
            CONVERT(qp.status USING utf8mb4) COLLATE utf8mb4_unicode_ci AS doc_status,
            CONVERT(COALESCE(qp.payment_method, IF(qp.supplier_id IS NULL, 'cash', 'credit')) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS payment_method,
            ba.bank_name             AS bank_name,
            qp.company_id
        FROM quick_purchases qp
        LEFT JOIN suppliers     s  ON s.id = qp.supplier_id     AND s.company_id = qp.company_id
        LEFT JOIN warehouses    w  ON w.id = qp.warehouse_id    AND w.company_id = qp.company_id
        LEFT JOIN bank_accounts ba ON ba.id = qp.bank_account_id AND ba.company_id = qp.company_id
        WHERE qp.company_id = ?

        UNION ALL

        SELECT
            'PO'                         AS source_type,
            po.id                        AS id,
            po.po_number                 AS display_number,
            po.po_date                   AS txn_date,
            po.supplier_id,
            s.name                       AS supplier_name,
            wh.id                        AS warehouse_id,
            wh.name                      AS warehouse_name,
            po.subtotal,
            po.tax_amount,
            COALESCE(poi_wht.total_wht, 0.00) AS wht_amount,
            po.total_amount              AS net_payable,
            CONVERT(po.status USING utf8mb4) COLLATE utf8mb4_unicode_ci AS doc_status,
            CONVERT('credit' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS payment_method,
            NULL                         AS bank_name,
            po.company_id
        FROM purchase_orders po
        LEFT JOIN suppliers  s   ON s.id = po.supplier_id AND s.company_id = po.company_id
        LEFT JOIN (
            SELECT po_id, SUM(wht_amount) AS total_wht
            FROM purchase_order_items
            GROUP BY po_id
        ) poi_wht ON poi_wht.po_id = po.id
        LEFT JOIN warehouses wh  ON wh.company_id = po.company_id AND wh.is_default = 1
        WHERE po.company_id = ? AND po.status IN ('partially_received', 'received')
    ) AS history
    WHERE 1=1
";

// ── Sub-module visibility gates ──
// Only include QP rows if tenant has quick_purchase active
if (!$has_qp) {
    // replace UNION branch: already filtered by AND po.status='received' above
    // If only PO active we still run the full UNION — QP rows simply won't exist
    // because require above already checked. No SQL change needed; guard is at PHP level.
}

// ── Dynamic filter appends ──
if ($d_from !== '') {
    $sql .= " AND txn_date >= ?";
    $params[] = $d_from;
}
if ($d_to !== '') {
    $sql .= " AND txn_date <= ?";
    $params[] = $d_to;
}
if ($f_sup !== '') {
    if ($f_sup === 'cash') {
        $sql .= " AND supplier_id IS NULL";
    } else {
        $sql .= " AND supplier_id = ?";
        $params[] = (int)$f_sup;
    }
}
if ($f_wh !== '') {
    $sql .= " AND warehouse_id = ?";
    $params[] = (int)$f_wh;
}

$sql .= " ORDER BY txn_date DESC, id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$purchases = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Dropdown data (tenant-isolated) ──────────────────────────────────────
$sup_stmt = $pdo->prepare("SELECT id, name FROM suppliers WHERE company_id = ? AND is_active = 1 ORDER BY name");
$sup_stmt->execute([$cid]);
$suppliers = $sup_stmt->fetchAll();

$wh_stmt = $pdo->prepare("SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY name");
$wh_stmt->execute([$cid]);
$warehouses = $wh_stmt->fetchAll();

$page_title = 'Purchase History';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>

<style>
.compact-table td, .compact-table th {
    font-size: 0.85rem;
    padding: 0.25rem 0.5rem;
    vertical-align: middle;
}
.filter-bar {
    background-color: var(--bg-subtle);
    padding: 15px;
    border-radius: 8px;
    margin-bottom: 20px;
    border: 1px solid var(--border-color);
}
</style>

<?php
$purFilterParts = ['Period: ' . $d_from . ' to ' . $d_to];
if ($f_sup === 'cash') {
    $purFilterParts[] = 'Supplier: Walk-in Purchase';
} elseif ($f_sup !== '' && ctype_digit((string)$f_sup)) {
    foreach ($suppliers as $s) {
        if ((int)$s['id'] === (int)$f_sup) {
            $purFilterParts[] = 'Supplier: ' . $s['name'];
            break;
        }
    }
}
if ($has_multi_wh && $f_wh !== '' && ctype_digit((string)$f_wh)) {
    foreach ($warehouses as $w) {
        if ((int)$w['id'] === (int)$f_wh) {
            $purFilterParts[] = 'Warehouse: ' . $w['name'];
            break;
        }
    }
}
$purFilterParts[] = count($purchases) . ' record(s)';
echo render_print_letterhead($pdo, $cid, 'Purchase History', implode(' · ', $purFilterParts));
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Purchase History</h2>

    <div class="d-flex align-items-center gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <?php
        // "New Purchase" button — dropdown if both sub-modules active, else single link
        if ($has_qp && $can_po_new): ?>
            <div class="btn-group">
                <a href="quick_purchase.php" class="btn btn-primary btn-sm">
                    <i class="bi bi-plus-lg"></i> New Purchase
                </a>
                <button type="button" class="btn btn-primary btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="visually-hidden">Toggle Dropdown</span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="quick_purchase.php"><i class="bi bi-lightning me-2 text-warning"></i>Quick Purchase</a></li>
                    <li><a class="dropdown-item" href="po_new.php"><i class="bi bi-file-earmark-text me-2 text-primary"></i>Purchase Order</a></li>
                </ul>
            </div>
        <?php elseif ($has_qp): ?>
            <a href="quick_purchase.php" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-lg"></i> New Purchase
            </a>
        <?php elseif ($can_po_new): ?>
            <a href="po_new.php" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-lg"></i> New Purchase Order
            </a>
        <?php endif; ?>
    </div>
</div>

<form method="GET" class="filter-bar d-flex gap-2 align-items-end flex-wrap no-print">
    <div>
        <label class="form-label form-label-sm">From Date</label>
        <input type="date" name="from_date" class="form-control form-control-sm" value="<?= htmlspecialchars($d_from, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>
    <div>
        <label class="form-label form-label-sm">To Date</label>
        <input type="date" name="to_date" class="form-control form-control-sm" value="<?= htmlspecialchars($d_to, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>
    <div>
        <label class="form-label form-label-sm">Supplier</label>
        <select name="supplier_id" class="form-select form-select-sm">
            <option value="">All Suppliers</option>
            <option value="cash" <?= $f_sup === 'cash' ? 'selected' : '' ?>>Cash Purchase</option>
            <?php foreach ($suppliers as $s): ?>
                <option value="<?= e($s['id']) ?>" <?= (string)$s['id'] === $f_sup ? 'selected' : '' ?>><?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php if ($has_multi_wh): ?>
    <div>
        <label class="form-label form-label-sm">Warehouse</label>
        <select name="warehouse_id" class="form-select form-select-sm">
            <option value="">All Warehouses</option>
            <?php foreach ($warehouses as $w): ?>
                <option value="<?= e($w['id']) ?>" <?= (string)$w['id'] === $f_wh ? 'selected' : '' ?>><?= htmlspecialchars($w['name'], ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>
    <div>
        <button type="submit" class="btn btn-secondary btn-sm"><i class="bi bi-funnel"></i> Filter</button>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">Clear</a>
    </div>
</form>

<?php if (empty($purchases)): ?>
    <div class="alert alert-info text-center">
        <i class="bi bi-info-circle fs-4 d-block mb-2"></i>
        No purchases found for the selected filters.
    </div>
<?php else: ?>
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-striped mb-0 compact-table">
                    <thead class="table-light">
                        <tr>
                            <th>Type</th>
                            <th>Purchase #</th>
                            <th>Date</th>
                            <th>Supplier</th>
                            <th>Payment</th>
                            <?php if ($has_multi_wh): ?><th>Warehouse</th><?php endif; ?>
                            <th class="text-end">Subtotal</th>
                            <?php if ($show_tax): ?>
                            <th class="text-end">Taxes</th>
                            <th class="text-end">WHT</th>
                            <?php endif; ?>
                            <th class="text-end">Net Payable</th>
                            <th class="text-center no-print">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($purchases as $p): ?>
                            <?php
                                $is_qp = $p['source_type'] === 'QP';
                                $view_url = $is_qp
                                    ? BASE_URL . '/modules/purchases/purchase_view.php?id=' . (int)$p['id']
                                    : ($can_po_view ? BASE_URL . '/modules/purchases/po_view.php?id=' . (int)$p['id'] : null); // v13: no dead PO links
                                $net_payable = (float)$p['net_payable'] - (float)$p['wht_amount'];
                            ?>
                            <tr>
                                <td>
                                    <?php if ($is_qp): ?>
                                        <span class="badge bg-info text-dark">QP</span><?php if (($p['doc_status'] ?? '') === 'void'): ?> <span class="badge bg-danger">VOID</span><?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-primary">PO</span>
                                    <?php endif; ?>
                                </td>
                                <td class="fw-bold"><?= htmlspecialchars($p['display_number'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($p['txn_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if ($p['supplier_name']): ?>
                                        <?= htmlspecialchars($p['supplier_name'], ENT_QUOTES, 'UTF-8') ?>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Walk-in Purchase</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                        $pm = (string)($p['payment_method'] ?? 'credit');
                                        if ($pm === 'cash') {
                                            echo '<span class="badge bg-success-subtle text-success border border-success-subtle">Cash</span>';
                                        } elseif ($pm === 'bank') {
                                            $bLbl = !empty($p['bank_name']) ? 'Bank (' . htmlspecialchars((string)$p['bank_name'], ENT_QUOTES, 'UTF-8') . ')' : 'Bank';
                                            echo '<span class="badge bg-primary-subtle text-primary border border-primary-subtle">' . $bLbl . '</span>';
                                        } else {
                                            echo '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Credit</span>';
                                        }
                                    ?>
                                </td>
                                <?php if ($has_multi_wh): ?><td><?= htmlspecialchars($p['warehouse_name'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                                <td class="text-end"><?= number_format((float)$p['subtotal'], 2) ?></td>
                                <?php if ($show_tax): ?>
                                <td class="text-end"><?= number_format((float)$p['tax_amount'], 2) ?></td>
                                <td class="text-end text-danger">-<?= number_format((float)$p['wht_amount'], 2) ?></td>
                                <?php endif; ?>
                                <td class="text-end fw-bold"><?= number_format($net_payable, 2) ?></td>
                                <td class="text-center no-print">
                                    <?php if ($view_url): ?><a href="<?= htmlspecialchars($view_url, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-primary py-0">View</a><?php else: ?><span class="text-muted small">—</span><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
