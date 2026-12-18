<?php
/**
 * modules/sales/index.php — Invoice list with Date, Customer, Payment Mode, Status filters
 * and Law-1/Law-2 safe View, Edit (Void & Re-issue / Metadata), and Delete/Void actions.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';

require_login();
require_module('sales');
require_permission('invoices.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

$show_pay_mode  = !empty(feature_flag($cid, 'invoice_payment_mode'));
$tax_ui_on      = tax_ui_enabled($cid);
$disc_ui_on     = discount_ui_enabled($cid);
$bonus_ui_on    = !empty(feature_flag($cid, 'manual_bonus_qty'));
$fleet_on       = module_active('fleet');
$voidable_ds    = $fleet_on ? ['pending_delivery'] : ['pending_delivery', 'delivered'];
$can_new_inv    = can_access('sales.invoice_new');
$can_edit_meta  = can_access('sales.invoice.edit_meta');
$can_void       = user_can('invoices.void');
$can_reissue    = $can_void && user_can('invoices.create') && $can_new_inv;

// Read filters
$from_raw   = trim((string)($_GET['from_date'] ?? ''));
$to_raw     = trim((string)($_GET['to_date'] ?? ''));
$from_date  = $from_raw !== '' ? report_date($from_raw, '') : '';
$to_date    = $to_raw !== '' ? report_date($to_raw, '') : '';
if ($from_date !== '' && $to_date !== '' && $from_date > $to_date) {
    [$from_date, $to_date] = [$to_date, $from_date];
}
$cust_raw   = trim((string)($_GET['customer_id'] ?? ''));
$mode_raw   = trim((string)($_GET['payment_mode'] ?? ''));
$status_raw = trim((string)($_GET['status'] ?? ''));

$bk = booker_scope_sql('i', $cid); // v10 0.5: territory lock
$where = ['i.company_id = ?'];
$params = [$cid];
if ($bk['sql'] !== '') {
    $where[] = ltrim($bk['sql'], ' AND');
    $params = array_merge($params, $bk['params']);
}
if ($from_date !== '') {
    $where[] = 'i.invoice_date >= ?';
    $params[] = $from_date;
}
if ($to_date !== '') {
    $where[] = 'i.invoice_date <= ?';
    $params[] = $to_date;
}
if ($cust_raw === 'walkin') {
    $where[] = 'i.customer_id IS NULL';
} elseif ($cust_raw !== '' && ctype_digit($cust_raw)) {
    $where[] = 'i.customer_id = ?';
    $params[] = (int)$cust_raw;
}
if ($show_pay_mode && in_array($mode_raw, ['cash', 'bank', 'credit'], true)) {
    if ($mode_raw === 'cash') {
        $where[] = "(i.payment_mode = 'cash' OR (i.payment_mode IS NULL AND i.customer_id IS NULL))";
    } elseif ($mode_raw === 'bank') {
        $where[] = "i.payment_mode = 'bank'";
    } else {
        $where[] = "(i.payment_mode = 'credit' OR (i.payment_mode IS NULL AND i.customer_id IS NOT NULL))";
    }
}
if ($status_raw === 'open') {
    $where[] = "i.status IN ('confirmed', 'partial')";
} elseif (in_array($status_raw, ['draft', 'confirmed', 'partial', 'paid', 'void'], true)) {
    $where[] = 'i.status = ?';
    $params[] = $status_raw;
}

$sql = "
    SELECT i.id, i.invoice_number, i.invoice_date, i.due_date, i.customer_id,
           i.subtotal, i.discount_amount, i.tax_amount, i.total_amount, i.wht_amount,
           i.amount_paid, i.balance_due, i.status, i.delivery_status, i.payment_mode,
           i.sales_order_id, i.notes,
           COALESCE(c.name, 'Walk-in') AS customer_name,
           EXISTS(SELECT 1 FROM sales_returns sr WHERE sr.invoice_id = i.id AND sr.company_id = i.company_id AND sr.status IN ('draft', 'posted')) AS has_returns,
           EXISTS(SELECT 1 FROM manifest_items mi WHERE mi.invoice_id = i.id) AS has_manifest,
           EXISTS(SELECT 1 FROM invoice_items ii WHERE ii.invoice_id = i.id AND ii.bonus_qty > 0) AS has_bonus
      FROM invoices i
      LEFT JOIN customers c ON c.id = i.customer_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY (i.balance_due > 0) DESC, i.invoice_date DESC, i.id DESC
     LIMIT 200
";
$invoices = $pdo->prepare($sql);
$invoices->execute($params);
$rows = $invoices->fetchAll(PDO::FETCH_ASSOC);

$show_wht_col = $tax_ui_on;
if (!$show_wht_col) {
    foreach ($rows as $r) {
        if ((float)$r['wht_amount'] > 0.0001) {
            $show_wht_col = true;
            break;
        }
    }
}

// Customers for filter combobox (territory-scoped for Order Bookers)
$ba = function_exists('get_active_booker_assignment') ? get_active_booker_assignment($uid, $cid) : null;
$custSql = 'SELECT id, name, phone, balance FROM customers WHERE company_id = ? AND is_active = 1';
$custParams = [$cid];
if (empty($_SESSION['is_owner']) && $ba) {
    $custSql .= ' AND (area_id = ? OR created_by_booker_id = ?)';
    $custParams[] = (int)$ba['area_id'];
    $custParams[] = $uid;
}
$custSql .= ' ORDER BY name';
$cStmt = $pdo->prepare($custSql);
$cStmt->execute($custParams);
$customers = $cStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Invoices';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<?php
$invFilterParts = [];
if ($from_date !== '' || $to_date !== '') {
    $invFilterParts[] = 'Period: ' . ($from_date ?: 'Start') . ' to ' . ($to_date ?: 'Today');
}
if ($cust_raw === 'walkin') {
    $invFilterParts[] = 'Customer: Walk-in';
} elseif ($cust_raw !== '' && ctype_digit((string)$cust_raw)) {
    foreach ($customers as $c) {
        if ((int)$c['id'] === (int)$cust_raw) {
            $invFilterParts[] = 'Customer: ' . $c['name'];
            break;
        }
    }
}
if ($show_pay_mode && $mode_raw !== '') {
    $invFilterParts[] = 'Mode: ' . ucfirst($mode_raw);
}
if ($status_raw !== '') {
    $invFilterParts[] = 'Status: ' . ucfirst($status_raw);
}
$invFilterParts[] = count($rows) . ' record(s)';
echo render_print_letterhead($pdo, $cid, 'Invoices Register', implode(' · ', $invFilterParts));
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-receipt"></i> Invoices</h1>
    <div class="d-flex align-items-center gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <?php if ($can_new_inv): ?>
        <a href="invoice_new.php" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>New Invoice
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Filters Card -->
<div class="card shadow-sm mb-3 no-print">
    <div class="card-body py-3">
        <form method="GET" action="index.php" class="row g-2 align-items-end">
            <div class="col-6 col-md">
                <label class="form-label form-label-sm mb-1" for="filterFromDate">From Date</label>
                <input type="date" id="filterFromDate" name="from_date" class="form-control form-control-sm" value="<?= e($from_date) ?>">
            </div>
            <div class="col-6 col-md">
                <label class="form-label form-label-sm mb-1" for="filterToDate">To Date</label>
                <input type="date" id="filterToDate" name="to_date" class="form-control form-control-sm" value="<?= e($to_date) ?>">
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label form-label-sm mb-1" for="filterCustomer">Customer</label>
                <select name="customer_id" id="filterCustomer" class="form-select form-select-sm"
                        data-mdms-combobox="customer"
                        data-pinned-first="1"
                        data-placeholder="All customers or search...">
                    <option value="" <?= $cust_raw === '' ? 'selected' : '' ?>>All Customers</option>
                    <option value="walkin" <?= $cust_raw === 'walkin' ? 'selected' : '' ?>>— Walk-in Customer —</option>
                    <?php foreach ($customers as $c): ?>
                    <option value="<?= e($c['id']) ?>"
                            data-code="<?= e($c['id']) ?>"
                            data-phone="<?= e($c['phone'] ?? '') ?>"
                            data-balance="<?= e($c['balance']) ?>"
                            data-balance-label="<?= e(party_balance_label((float)$c['balance'], 'customer', false)) ?>"
                            <?= $cust_raw === (string)$c['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($show_pay_mode): ?>
            <div class="col-6 col-md">
                <label class="form-label form-label-sm mb-1" for="filterMode">Payment Mode</label>
                <select id="filterMode" name="payment_mode" class="form-select form-select-sm">
                    <option value="">All Modes</option>
                    <option value="cash" <?= $mode_raw === 'cash' ? 'selected' : '' ?>>Cash</option>
                    <option value="bank" <?= $mode_raw === 'bank' ? 'selected' : '' ?>>Bank</option>
                    <option value="credit" <?= $mode_raw === 'credit' ? 'selected' : '' ?>>Credit</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-6 col-md">
                <label class="form-label form-label-sm mb-1" for="filterStatus">Status</label>
                <select id="filterStatus" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <option value="open" <?= $status_raw === 'open' ? 'selected' : '' ?>>Open (Unpaid / Partial)</option>
                    <option value="paid" <?= $status_raw === 'paid' ? 'selected' : '' ?>>Paid</option>
                    <option value="void" <?= $status_raw === 'void' ? 'selected' : '' ?>>Void</option>
                </select>
            </div>
            <div class="col-12 col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                <a href="index.php" class="btn btn-outline-secondary btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<!-- Invoices List Card -->
<div class="card shadow-sm">
    <div class="card-header card-header-accent d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="bi bi-list-ul me-1 text-gold"></i> Invoice Register</span>
        <span class="badge bg-gold-soft text-gold"><?= count($rows) ?> shown</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Invoice #</th>
                        <th>Customer</th>
                        <th>Date</th>
                        <th>Due</th>
                        <?php if ($show_pay_mode): ?><th>Mode</th><?php endif; ?>
                        <th class="text-end">Total</th>
                        <?php if ($show_wht_col): ?><th class="text-end">WHT</th><?php endif; ?>
                        <th class="text-end">Paid</th>
                        <th class="text-end">Balance Due</th>
                        <th>Status</th>
                        <th class="text-end no-print">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $colspan = 9 + ($show_pay_mode ? 1 : 0) + ($show_wht_col ? 1 : 0);
                if (empty($rows)):
                ?>
                <tr>
                    <td colspan="<?= $colspan ?>" class="text-center py-5 text-muted-sm">
                        <i class="bi bi-receipt d-block fs-2 mb-2"></i>No matching invoices found.
                        <?php if ($can_new_inv): ?>
                        <a href="invoice_new.php" class="d-block mt-2">Create a new invoice</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php else: foreach ($rows as $inv):
                    $effMode = (string)($inv['payment_mode'] ?: (empty($inv['customer_id']) ? 'cash' : 'credit'));
                    $instant_paid = in_array($effMode, ['cash', 'bank'], true);
                    $is_draft = $inv['status'] === 'draft';
                    $is_void  = $inv['status'] === 'void';
                    $voidable_state = !$is_void && !$is_draft
                        && in_array((string)($inv['delivery_status'] ?? ''), $voidable_ds, true)
                        && !(int)$inv['has_returns']
                        && !(int)$inv['has_manifest']
                        && (empty($inv['customer_id']) || $instant_paid || (float)$inv['amount_paid'] <= 0.0001);

                    $flag_blocked = (((float)$inv['tax_amount'] > 0.0001 || (float)$inv['wht_amount'] > 0.0001) && !$tax_ui_on)
                        || ((float)$inv['discount_amount'] > 0.0001 && !$disc_ui_on)
                        || ((int)$inv['has_bonus'] > 0 && !$bonus_ui_on);
                    $reissue_ok = $can_reissue && $voidable_state && empty($inv['sales_order_id']) && !$flag_blocked;
                ?>
                <tr>
                    <td>
                        <a href="invoice_view.php?id=<?= (int)$inv['id'] ?>" class="fw-700 text-decoration-none">
                            <?= htmlspecialchars($inv['invoice_number'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    </td>
                    <td><?= htmlspecialchars($inv['customer_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-muted-sm text-nowrap"><?= e($inv['invoice_date']) ?></td>
                    <td class="text-muted-sm text-nowrap"><?= $inv['due_date'] ? e($inv['due_date']) : '—' ?></td>
                    <?php if ($show_pay_mode): ?>
                    <td>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis text-capitalize"><?= e($effMode) ?></span>
                    </td>
                    <?php endif; ?>
                    <td class="text-end fw-600 text-nowrap">PKR <?= number_format((float)$inv['total_amount'], 2) ?></td>
                    <?php if ($show_wht_col): ?>
                    <td class="text-end text-danger text-nowrap"><?= (float)$inv['wht_amount'] > 0 ? ('- PKR ' . number_format((float)$inv['wht_amount'], 2)) : '—' ?></td>
                    <?php endif; ?>
                    <td class="text-end text-success text-nowrap">PKR <?= number_format((float)$inv['amount_paid'], 2) ?></td>
                    <td class="text-end fw-700 text-primary text-nowrap">PKR <?= number_format((float)$inv['balance_due'], 2) ?></td>
                    <td><span class="badge status-<?= e($inv['status']) ?>"><?= e(ucfirst((string)$inv['status'])) ?></span></td>
                    <td class="text-end text-nowrap no-print">
                        <a href="invoice_view.php?id=<?= (int)$inv['id'] ?>" class="btn btn-icon btn-outline-primary btn-sm" title="View">
                            <i class="bi bi-eye"></i>
                        </a>
                        <?php if ($reissue_ok): ?>
                        <a href="invoice_new.php?reissue_from=<?= (int)$inv['id'] ?>" class="btn btn-icon btn-outline-warning btn-sm" title="Edit Invoice (Void &amp; Re-issue)">
                            <i class="bi bi-pencil-square"></i>
                        </a>
                        <?php elseif (!$is_void && $can_edit_meta): ?>
                        <button type="button"
                                class="btn btn-icon btn-outline-secondary btn-sm edit-inv-meta-btn"
                                data-id="<?= (int)$inv['id'] ?>"
                                data-number="<?= e($inv['invoice_number']) ?>"
                                data-due="<?= e($inv['due_date'] ?? '') ?>"
                                data-notes="<?= e($inv['notes'] ?? '') ?>"
                                title="Edit Notes / Due Date">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <?php endif; ?>
                        <?php if ($can_void && $is_draft): ?>
                        <form method="POST" action="invoice_void.php" class="d-inline" onsubmit="return confirm('Delete this unposted draft invoice?')">
                            <input type="hidden" name="id" value="<?= (int)$inv['id'] ?>">
                            <button type="submit" class="btn btn-icon btn-outline-danger btn-sm" title="Delete Draft">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                        <?php elseif ($can_void && $voidable_state): ?>
                        <form method="POST" action="invoice_void.php" class="d-inline" onsubmit="return confirm('Void this invoice? Stock and ledger entries will be reversed.')">
                            <input type="hidden" name="id" value="<?= (int)$inv['id'] ?>">
                            <button type="submit" class="btn btn-icon btn-outline-danger btn-sm" title="Void Invoice">
                                <i class="bi bi-slash-circle"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($can_edit_meta): ?>
<!-- Lightweight Metadata Edit Modal (Due Date & Notes only — GL-safe) -->
<div class="modal fade" id="editMetaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="invoice_edit_meta.php" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Edit Invoice <span id="metaInvNumber"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="id" id="metaInvId" value="">
                <input type="hidden" name="return_to" value="index">
                <div class="mb-3">
                    <label class="form-label form-label-sm fw-bold" for="metaDueDate">Due Date</label>
                    <input type="date" name="due_date" id="metaDueDate" class="form-control form-control-sm">
                </div>
                <div class="mb-2">
                    <label class="form-label form-label-sm fw-bold" for="metaNotes">Notes</label>
                    <textarea name="notes" id="metaNotes" class="form-control form-control-sm" rows="3" maxlength="2000" placeholder="Optional invoice notes..."></textarea>
                </div>
                <div class="form-text">To change items or amounts on a settled invoice, use Sales Return or reverse its payments first.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('editMetaModal');
    if (!modalEl) return;
    document.querySelectorAll('.edit-inv-meta-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('metaInvId').value = this.dataset.id || '';
            document.getElementById('metaInvNumber').textContent = this.dataset.number || '';
            document.getElementById('metaDueDate').value = this.dataset.due || '';
            document.getElementById('metaNotes').value = this.dataset.notes || '';
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        });
    });
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
