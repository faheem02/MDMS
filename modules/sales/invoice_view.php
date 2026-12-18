<?php
/**
 * modules/sales/invoice_view.php — Full invoice view with payment recording
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/gate_pass_engine.php';   // v13.7 B1
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';
require_once __DIR__ . '/../../includes/invoice_void_helper.php';
require_login(); require_module('sales'); require_permission('invoices.view');

$pdo = get_pdo();
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
$bank_opts = bank_enabled((int)$_SESSION['company_id']) ? bank_list($pdo, (int)$_SESSION['company_id']) : [];   // v13 Step 5
$cid = (int)$_SESSION['company_id'];
$id  = (int)($_GET['id'] ?? 0);

$bk = booker_scope_sql('i', $cid); // v10 0.5
$inv_row = $pdo->prepare(
    'SELECT i.*, COALESCE(c.name,"Walk-in") AS customer_name, c.id AS cust_id,
            w.name AS warehouse_name, b.name AS branch_name,
            a.name AS area_name, rt.name AS route_name, bk.name AS booker_name,
            c.phone, ca.name AS customer_area, crt.name AS customer_route
     FROM invoices i
     LEFT JOIN customers c ON c.id = i.customer_id
     LEFT JOIN areas ca ON ca.id = c.area_id
     LEFT JOIN routes crt ON crt.id = c.route_id
     LEFT JOIN warehouses w ON w.id = i.warehouse_id
     LEFT JOIN branches b ON b.id = i.branch_id
     LEFT JOIN areas a ON a.id = i.area_id
     LEFT JOIN routes rt ON rt.id = i.route_id
     LEFT JOIN users bk ON bk.id = i.booker_id
     WHERE i.id=? AND i.company_id=?' . $bk['sql'] . ' LIMIT 1'
);
$inv_row->execute(array_merge([$id, $cid], $bk['params']));
$inv = $inv_row->fetch();
if (!$inv) { flash('Invoice not found.','danger'); header('Location: index.php'); exit; }

// v8: a historical document always shows the tax/discount it was recorded with
$show_tax   = tax_ui_enabled((int)$cid) || (float)($inv['tax_amount'] ?? 0) > 0 || (float)($inv['wht_amount'] ?? 0) > 0;
$show_disc  = discount_ui_enabled((int)$cid) || (float)($inv['discount_amount'] ?? 0) > 0;
$show_bonus = feature_flag($cid, 'manual_bonus_qty');

// Line items
$lines_stmt = $pdo->prepare(
    'SELECT ii.*, p.name AS product_name, p.sku AS sku, uom.name AS uom_name, buom.name AS bonus_uom_name
     FROM invoice_items ii
     LEFT JOIN products p ON p.id = ii.product_id AND p.company_id = ?
     LEFT JOIN units_of_measure uom ON uom.id = ii.uom_id AND uom.company_id = ?
     LEFT JOIN units_of_measure buom ON buom.id = ii.bonus_uom_id AND buom.company_id = ?
     WHERE ii.invoice_id = ?
     ORDER BY ii.id'
);
$lines_stmt->execute([$cid, $cid, $cid, $id]);
$lines = $lines_stmt->fetchAll();

// Payment history
$pay_stmt = $pdo->prepare(
    'SELECT * FROM payments WHERE invoice_id=? ORDER BY payment_date, id'   /* v14: voided rows shown as Reversed */
);
$pay_stmt->execute([$id]);
$payments = $pay_stmt->fetchAll();

$page_title = 'Invoice ' . $inv['invoice_number'];
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<style>
    @media print {
        /* Hide sidebar, top navbar, action buttons, and footer */
        .sidebar, .main-header, .btn-group, .btn, footer, .no-print, nav, aside {
            display: none !important;
        }
        /* Ensure document takes full white page without shadows */
        body, html {
            background-color: #fff !important;
            color: #000 !important;
            width: 100% !important;
            margin: 0 !important;
            padding: 0 !important;
        }
        .card {
            border: none !important;
            box-shadow: none !important;
            background-color: #fff !important;
            color: #000 !important;
        }
        /* Fix table text visibility on paper (override dark table styles for print) */
        table, th, td, .table-dark, tr {
            background-color: #fff !important;
            color: #000 !important;
            border-color: #dee2e6 !important;
        }
        .text-light, .text-white {
            color: #000 !important;
        }
    }
</style>

<div class="page-header">
    <div>
        <a href="index.php" class="text-muted-sm text-decoration-none">
            <i class="bi bi-arrow-left me-1"></i>All Invoices
        </a>
        <h1 class="page-title mt-1"><i class="bi bi-receipt"></i> <?= htmlspecialchars($inv['invoice_number'], ENT_QUOTES, 'UTF-8') ?></h1>
    </div>
    <div class="d-flex gap-2 flex-wrap align-items-center">
        <span class="badge status-<?= e($inv['status']) ?> fs-6 px-3 py-2"><?= e(ucfirst((string)$inv['status'])) ?></span>
        <?php
            // v13.7 B1: live gate pass (guards apply always; the badge only when the gate_pass flag is ON)
            $inv_gp = gate_pass_schema_ready($pdo) ? gate_pass_for_invoice($pdo, $cid, (int)$inv['id']) : null;
            if ($inv_gp && feature_flag($cid, 'gate_pass')):
                $gpCls = ['issued' => 'bg-primary', 'dispatched' => 'bg-info text-dark', 'delivered' => 'bg-success'][$inv_gp['status']] ?? 'bg-secondary';
        ?>
        <a href="../inventory/gate_pass_view.php?id=<?= (int)$inv_gp['id'] ?>" class="badge <?= $gpCls ?> fs-6 px-3 py-2 text-decoration-none" id="invGatePassBadge"
           title="Gate pass <?= e($inv_gp['gp_number']) ?>"><i class="bi bi-truck me-1"></i><?= e($inv_gp['gp_number']) ?> · <?= e(ucfirst((string)$inv_gp['status'])) ?></a>
        <?php endif; ?>
        <?php
            // v12: print presets + signed WhatsApp share
            $print_formats = array_keys(array_filter(['a4' => feature_flag($cid, 'print_format_a4'), 'a5' => feature_flag($cid, 'print_format_a5'), 'thermal' => feature_flag($cid, 'print_format_thermal')]));
            $can_print = can_access('sales.receipt_print') && $print_formats;
            $can_wa = feature_flag($cid, 'whatsapp_share');
            if ($can_wa) {
                require_once __DIR__ . '/../../includes/share_helpers.php';
                $co_name = (string)$pdo->query('SELECT name FROM companies WHERE id = ' . (int)$cid)->fetchColumn();
                $wa_text = $co_name . "\nInvoice " . $inv['invoice_number'] . ' · ' . date('d M Y', strtotime((string)$inv['invoice_date']))
                    . "\nTotal: PKR " . number_format((float)$inv['total_amount'], 2)
                    . "\nBalance due: PKR " . number_format((float)$inv['balance_due'], 2)
                    . "\nView: " . share_url('invoice', (int)$inv['id'], (int)$cid);
            }
        ?>
        <?php if ($can_print): ?>
        <a href="invoice_print.php?id=<?= (int)$inv['id'] ?>&amp;format=<?= e($print_formats[0]) ?>" class="btn btn-outline-primary btn-sm" id="printInvoiceBtn" target="_blank" rel="noopener">
            <i class="bi bi-printer me-1"></i>Print Invoice / Receipt
        </a>
        <?php endif; ?>
        <?php if ($can_wa): ?>
        <a href="<?= e(wa_link($inv['phone'] ?? '', $wa_text)) ?>" class="btn btn-success btn-sm" id="waShareBtn" target="_blank" rel="noopener">
            <i class="bi bi-whatsapp me-1"></i>Share on WhatsApp
        </a>
        <?php endif; ?>
        <?php
            $reissue_elig = invoice_reissue_eligibility($pdo, $cid, $inv);
            $can_edit_meta = $inv['status'] !== 'void' && can_access('sales.invoice.edit_meta');
            $voidable_ds = module_active('fleet') ? ['pending_delivery'] : ['pending_delivery', 'delivered'];
            $instant_paid = in_array((string)($inv['payment_mode'] ?? ''), ['cash', 'bank'], true);
            $can_void_btn = $inv['status'] !== 'void' && user_can('invoices.void') && empty($inv_gp)   // v13.7: not while on a gate pass
                && ($inv['status'] === 'draft' || (in_array((string)($inv['delivery_status'] ?? ''), $voidable_ds, true)
                    && (empty($inv['customer_id']) || $instant_paid || (float)$inv['amount_paid'] <= 0.0001)));
        ?>
        <?php if ($reissue_elig['ok']): ?>
        <a href="invoice_new.php?reissue_from=<?= (int)$inv['id'] ?>" class="btn btn-outline-warning btn-sm">
            <i class="bi bi-pencil-square me-1"></i>Edit (Void &amp; Re-issue)
        </a>
        <?php endif; ?>
        <?php if ($can_edit_meta): ?>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#editMetaModal">
            <i class="bi bi-pencil me-1"></i>Edit Notes / Due
        </button>
        <?php endif; ?>
        <?php if ($can_void_btn): ?>
        <form method="POST" action="invoice_void.php" class="d-inline" onsubmit="return confirm('<?= $inv['status'] === 'draft' ? 'Delete this draft invoice?' : 'Void this invoice? Stock and ledger entries will be reversed.' ?>')">
            <input type="hidden" name="id" value="<?= (int)$inv['id'] ?>">
            <button type="submit" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-<?= $inv['status'] === 'draft' ? 'trash' : 'slash-circle' ?> me-1"></i><?= $inv['status'] === 'draft' ? 'Delete Draft' : 'Void' ?>
            </button>
        </form>
        <?php endif; ?>
        <?php
            // Tier 3 delivery: block direct payment for routed invoices in transit or awaiting dispatch
            $is_active_delivery = module_active('fleet')
                && !empty($inv['area_id'])
                && in_array($inv['delivery_status'] ?? '', ['pending_delivery', 'on_manifest']);
        ?>
        <?php if ($is_active_delivery && $inv['status'] !== 'void' && $inv['balance_due'] > 0): ?>
            <span class="badge bg-warning text-dark py-2 px-3 me-2"
                  title="Payment must be recorded via delivery manifest settlement">
                <i class="bi bi-truck me-1"></i> Delivery In-Progress &mdash; Settle via Manifest
            </span>
        <?php elseif ($inv['status'] !== 'void' && $inv['balance_due'] > 0 && user_can('payments.create')): ?>
        <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#paymentModal">
            <i class="bi bi-cash-stack me-1"></i>Record Payment
        </button>
        <?php endif; ?>
    </div>
</div>

<?php
    // v13 Step 3: Super Admin header / footer notes (receipt_print + label flags), shown on past and new invoices
    $note_header = trim((string)feature_value($cid, 'receipt_header_label', ''));
    $note_footer = trim((string)feature_value($cid, 'receipt_footer_label', ''));
?>
<?php if ($note_header !== ''): ?>
<div class="alert alert-light border small py-2 mb-3" id="invoiceHeaderNote"><i class="bi bi-shop me-1"></i><?= e($note_header) ?></div>
<?php endif; ?>
<!-- Meta info -->
<?php
    $show_territory = module_active('areas_routes') && feature_flag((int)$_SESSION['company_id'], 'territory_tagging');
    $meta_col = $show_territory ? 'col-md-4' : 'col-md-6';
?>
<div class="row g-4 mb-4">
    <!-- Customer Details -->
    <div class="<?= $meta_col ?>">
        <div class="card shadow-sm h-100">
            <div class="card-header card-header-accent fw-bold">
                <i class="bi bi-person-fill text-primary me-2"></i> Customer Details
            </div>
            <div class="card-body">
                <h5 class="mb-1 fw-bold"><?= htmlspecialchars($inv['customer_name'], ENT_QUOTES, 'UTF-8') ?></h5>
                <div class="mt-2 text-muted small">
                    <div><i class="bi bi-telephone-fill me-1"></i> <?= htmlspecialchars($inv['phone'] ?: 'N/A') ?></div>
                    <?php if ($show_territory): /* v13: territory only with areas_routes + territory_tagging */ ?>
                    <div class="mt-1"><i class="bi bi-geo-alt me-1"></i> Master Area: <span class="fw-bold"><?= htmlspecialchars($inv['customer_area'] ?: 'Unassigned') ?></span></div>
                    <div><i class="bi bi-signpost-split me-1"></i> Master Route: <span class="fw-bold"><?= htmlspecialchars($inv['customer_route'] ?: 'Unassigned') ?></span></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($show_territory): ?>
    <!-- Territory & Booker Snapshot -->
    <div class="col-md-4">
        <div class="card shadow-sm h-100">
            <div class="card-header card-header-accent fw-bold">
                <i class="bi bi-geo-alt-fill text-primary me-2"></i> Territory &amp; Booker Snapshot
            </div>
            <div class="card-body px-2 py-0">
                <table class="table table-borderless table-sm mb-0 mt-2">
                    <tbody>
                        <tr>
                            <td class="text-muted" style="width: 40%;">Area:</td>
                            <td class="fw-bold"><?= htmlspecialchars($inv['area_name'] ?? 'Unassigned') ?></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Route / Sub-Area:</td>
                            <td class="fw-bold"><?= htmlspecialchars($inv['route_name'] ?? 'Unassigned') ?></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Booker:</td>
                            <td class="fw-bold"><?= htmlspecialchars($inv['booker_name'] ?? 'Direct / Admin') ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Metadata / Notes -->
    <div class="<?= $meta_col ?>">
        <div class="card shadow-sm h-100">
            <div class="card-header card-header-accent fw-bold">
                <i class="bi bi-info-circle-fill text-primary me-2"></i> Order Metadata &amp; Notes
            </div>
            <div class="card-body">
                <div class="mb-2">
                    <span class="text-muted">Invoice Date:</span> <strong><?= e($inv['invoice_date']) ?></strong>
                </div>
                <?php if ($inv['due_date']): ?>
                <div class="mb-2">
                    <span class="text-muted">Due Date:</span> <strong><?= e($inv['due_date']) ?></strong>
                </div>
                <?php endif; ?>
                <hr class="my-2">
                <?php if (feature_flag($cid, 'warehouse_multi')): /* v14 Phase F: single-warehouse shops do not see it */ ?>
                <div class="mb-2">
                    <span class="text-muted">Warehouse:</span> <strong><?= htmlspecialchars($inv['warehouse_name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
                <?php endif; ?>
                <div class="mb-0">
                    <span class="text-muted">Balance Due:</span> <strong class="text-primary">PKR <?= number_format((float)$inv['balance_due'],2) ?></strong>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Line items -->
<div class="table-card mb-4">
    <table class="table table-bordered align-middle mb-0">
        <thead><tr>
            <th>Product</th>
            <th class="text-end">Qty</th>
            <?php if ($show_bonus): ?><th class="text-end">Bonus</th><?php endif; ?>
            <th class="text-end">Unit Price</th>
            <?php if ($show_disc): ?>
            <th class="text-end">Std Disc%</th>
            <th class="text-end">Extra Disc%</th>
            <?php endif; ?>
            <?php if ($show_tax): ?>
            <th class="text-end">GST%</th>
            <th class="text-end">FT%</th>
            <th class="text-end">WHT%</th>
            <?php endif; ?>
            <th class="text-end">Line Total</th>
        </tr></thead>
        <tbody>
        <?php foreach ($lines as $ln): ?>
        <tr>
            <td class="fw-600">
                <?= htmlspecialchars($ln['product_name'] ?? $ln['description'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
                <br><small class="text-muted">SKU: <?= htmlspecialchars($ln['sku'] ?? '') ?></small>
            </td>
            <td class="text-end"><?= number_format((float)$ln['qty'],2) ?> <small class="text-muted"><?= htmlspecialchars($ln['uom_name'] ?? $ln['uom'] ?? '', ENT_QUOTES,'UTF-8') ?></small></td>
            <?php if ($show_bonus): ?>
            <td class="text-end">
                <?php if ((float)$ln['bonus_qty'] > 0): ?>
                <span class="badge badge-bonus">+<?= number_format((float)$ln['bonus_qty'],2) ?> free</span>
                <?php else: ?>—<?php endif; ?>
            </td>
            <?php endif; ?>
            <td class="text-end">PKR <?= number_format((float)$ln['unit_price'],2) ?></td>
            <?php if ($show_disc): ?>
            <td class="text-end"><?= e($ln['standard_discount_percent']) ?>%</td>
            <td class="text-end"><?= e($ln['extra_discount_percent']) ?>%</td>
            <?php endif; ?>
            <?php if ($show_tax): ?>
            <td class="text-end"><?= e($ln['gst_percent']) ?>%</td>
            <td class="text-end"><?= e($ln['further_tax_percent']) ?>%</td>
            <td class="text-end text-danger"><?= e($ln['wht_percent']) ?>%</td>
            <?php endif; ?>
            <td class="text-end fw-700">PKR <?= number_format((float)$ln['line_total'],2) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Totals -->
<div class="row justify-content-end mb-4">
    <div class="col-md-5 col-lg-4">
        <table class="table table-sm">
            <tr><td class="text-muted-sm">Subtotal</td><td class="text-end">PKR <?= number_format((float)$inv['subtotal'],2) ?></td></tr>
            <?php if ($show_disc): ?>
            <tr><td class="text-muted-sm">Discount</td><td class="text-end text-danger">- PKR <?= number_format((float)$inv['discount_amount'],2) ?></td></tr>
            <?php endif; ?>
            <?php if ($show_tax): ?>
            <tr><td class="text-muted-sm">Tax (GST + FT)</td><td class="text-end">+ PKR <?= number_format((float)$inv['tax_amount'],2) ?></td></tr>
            <?php endif; ?>
            <tr class="border-top"><td class="fw-700">Invoice Total</td><td class="text-end fw-700">PKR <?= number_format((float)$inv['total_amount'],2) ?></td></tr>
            <?php if ($show_tax && (wht_enabled((int)$cid) || (float)$inv['wht_amount'] > 0)): /* v13.6: no WHT row unless wht_deduction is ON or the invoice carries WHT */ ?>
            <tr><td class="text-muted-sm">WHT Deduction</td><td class="text-end text-danger">- PKR <?= number_format((float)$inv['wht_amount'],2) ?></td></tr>
            <?php endif; ?>
            <tr><td class="text-muted-sm">Amount Received</td><td class="text-end text-success" id="amountReceived">PKR <?= number_format((float)$inv['amount_paid'],2) ?></td></tr>
            <tr class="table-active border-top"><td class="fw-700 text-primary">Balance Due</td><td class="text-end fw-800 text-primary fs-6">PKR <?= number_format((float)$inv['balance_due'],2) ?></td></tr>
        </table>
    </div>
</div>

<?php if ($note_footer !== ''): ?>
<p class="text-center text-muted small fst-italic mb-4" id="invoiceFooterNote"><?= e($note_footer) ?></p>
<?php endif; ?>

<!-- Payment History -->
<?php if (!empty($payments)): ?>
<div class="card mb-4">
    <div class="card-header fw-600"><i class="bi bi-cash-stack me-2 text-success"></i>Payment History</div>
    <div class="card-body p-0">
        <table class="table table-sm mb-0">
            <?php $can_rev = !empty($_SESSION['is_owner']) && $inv['status'] !== 'void'; /* v14 T1-M7 */ ?>
            <thead><tr><th>Date</th><th>Method</th><th>Reference</th><th class="text-end">Amount</th><?php if ($can_rev): ?><th class="text-end"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($payments as $pay): $voided = ($pay['status'] ?? 'active') === 'voided'; ?>
            <tr<?= $voided ? ' class="text-muted"' : '' ?>>
                <td><?= e($pay['payment_date']) ?></td>
                <td><?= e(ucfirst((string)$pay['method'])) ?><?php if ($voided): ?> <span class="badge bg-secondary">Reversed</span><?php endif; ?></td>
                <td class="text-muted-sm"><?= htmlspecialchars($pay['reference'] ?? '—', ENT_QUOTES,'UTF-8') ?></td>
                <td class="text-end fw-600 <?= $voided ? 'text-decoration-line-through' : 'text-success' ?>">PKR <?= number_format((float)$pay['amount'],2) ?></td>
                <?php if ($can_rev): ?><td class="text-end">
                    <?php if (!$voided && !empty($pay['voucher_id']) && !empty($inv['customer_id']) && !in_array((string)($inv['payment_mode'] ?? ''), ['cash', 'bank'], true)): ?>
                    <form method="POST" action="payment_reverse.php" class="d-inline" onsubmit="return confirm('Reverse this receipt?\n\nIf it paid several invoices, all of them open again.');">
                        <input type="hidden" name="payment_id" value="<?= (int)$pay['id'] ?>"><input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger">Reverse</button>
                    </form>
                    <?php endif; ?>
                </td><?php endif; ?>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Notes -->
<?php if ($inv['notes']): ?>
<div class="card">
    <div class="card-body">
        <strong class="text-muted-sm">Notes:</strong><br>
        <?= nl2br(htmlspecialchars($inv['notes'], ENT_QUOTES, 'UTF-8')) ?>
    </div>
</div>
<?php endif; ?>

<!-- Payment Modal -->
<?php if ($inv['status'] !== 'void' && (float)$inv['balance_due'] > 0 && user_can('payments.create')):
    $pay_lock_until = !empty(feature_flag($cid, 'day_close_lock')) ? books_locked_until($pdo, $cid) : null;
    $min_pay_date   = $pay_lock_until ? date('Y-m-d', strtotime($pay_lock_until . ' +1 day')) : '';
?>
<div class="modal fade" id="paymentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="payment_save.php" class="modal-content">
            <?= form_nonce_field() /* v14 T1-M6 */ ?>
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-cash-stack me-2 text-success"></i>Record Payment — <?= e($inv['invoice_number']) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="invoice_id" value="<?= e($id) ?>">
                <input type="hidden" name="customer_id" value="<?= $inv['cust_id'] ?? '' ?>">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label form-label-sm fw-bold">Amount Received (PKR) <span class="text-danger">*</span></label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">PKR</span>
                            <input type="number" name="amount" class="form-control" step="0.01" min="0.01"
                                   max="<?= e(number_format((float)$inv['balance_due'], 2, '.', '')) ?>"
                                   value="<?= e(number_format((float)$inv['balance_due'], 2, '.', '')) ?>" required>
                        </div>
                        <div class="text-muted-sm mt-1">Balance due: PKR <?= number_format((float)$inv['balance_due'], 2) ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label form-label-sm fw-bold">Payment Date <span class="text-danger">*</span></label>
                        <input type="date" name="payment_date" class="form-control form-control-sm"
                               value="<?= date('Y-m-d') ?>"
                               max="<?= date('Y-m-d') ?>"
                               <?= $min_pay_date !== '' ? ('min="' . e($min_pay_date) . '"') : '' ?> required>
                    </div>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label form-label-sm fw-bold">Method <span class="text-danger">*</span></label>
                        <select name="method" id="invPayMethod" class="form-select form-select-sm">
                            <option value="cash">Cash</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="cheque">Cheque</option>
                            <option value="card">Card</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label form-label-sm fw-bold">Reference</label>
                        <input type="text" name="reference" class="form-control form-control-sm" maxlength="100" placeholder="Cheque #, transaction ID…">
                    </div>
                </div>
                <?= bank_method_group($bank_opts, 'invPayMethod', 'mb-3', 'form-label form-label-sm fw-bold') ?>
                <div class="mb-2">
                    <label class="form-label form-label-sm fw-bold">Notes</label>
                    <input type="text" name="notes" class="form-control form-control-sm" maxlength="500" placeholder="Optional payment note…">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success btn-sm fw-600"><i class="bi bi-check-circle me-1"></i>Record Payment</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($can_edit_meta)): ?>
<div class="modal fade" id="editMetaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="invoice_edit_meta.php" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Edit Notes / Due Date — <?= e($inv['invoice_number']) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="id" value="<?= (int)$inv['id'] ?>">
                <input type="hidden" name="return_to" value="view">
                <div class="mb-3">
                    <label class="form-label form-label-sm fw-bold">Due Date</label>
                    <input type="date" name="due_date" class="form-control form-control-sm" value="<?= e($inv['due_date'] ?? '') ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label form-label-sm fw-bold">Notes</label>
                    <textarea name="notes" class="form-control form-control-sm" rows="3" maxlength="2000"><?= htmlspecialchars((string)($inv['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
