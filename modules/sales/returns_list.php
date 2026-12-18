<?php
declare(strict_types=1);
/**
 * modules/sales/returns_list.php — Sales Returns Queue
 * Lists all sales returns (draft + posted) with action links.
 */

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.returns'); // UI-02: same rule as the sidebar link
require_module('sales');
require_permission('invoices.view');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();

if (!feature_flag($cid, 'sales_returns')) {
    flash('Sales Returns module is not active for your account.', 'danger');
    header('Location: index.php');
    exit;
}

// Fetch all returns, newest first
$bk = booker_scope_sql('i', $cid); // v10 0.5: territory lock
$stmt = $pdo->prepare("
    SELECT
        sr.id,
        sr.return_date,
        sr.total_amount,
        sr.status,
        sr.reason,
        i.invoice_number,
        COALESCE(c.name, 'Walk-in') AS customer_name
    FROM sales_returns sr
    JOIN invoices  i ON sr.invoice_id  = i.id
    LEFT JOIN customers c ON i.customer_id  = c.id AND c.company_id = i.company_id
    WHERE sr.company_id = ?{$bk['sql']}
    ORDER BY sr.id DESC
");
$stmt->execute(array_merge([$cid], $bk['params']));
$returns = $stmt->fetchAll(\PDO::FETCH_ASSOC);

$draft_count  = count(array_filter($returns, fn($r) => $r['status'] === 'draft'));

$page_title = 'Sales Returns';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<?= render_print_letterhead($pdo, $cid, 'Sales Returns Register', count($returns) . ' record(s)') ?>
<div class="page-header">
    <div>
        <h1 class="page-title">
            <i class="bi bi-arrow-counterclockwise me-2"></i>Sales Returns
        </h1>
        <p class="text-muted small mb-0">
            Review draft returns created by delivery failures or manual entry, and post them to the General Ledger.
        </p>
    </div>
    <div class="d-flex align-items-center gap-2 no-print">
        <?php if ($draft_count > 0): ?>
            <span class="badge bg-warning text-dark fs-6 px-3 py-2">
                <?= $draft_count ?> Draft<?= $draft_count !== 1 ? 's' : '' ?> Pending
            </span>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <a href="return_create.php" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>New Manual Return
        </a>
    </div>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-list-check me-1"></i>All Sales Returns
        </h6>
    </div>
    <div class="card-body p-0">
        <?php if (empty($returns)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-arrow-counterclockwise display-4 d-block mb-3 text-secondary"></i>
                <h5 class="fw-semibold">No sales returns found.</h5>
                <p class="small">Draft returns are created automatically on failed deliveries, or manually via "New Manual Return".</p>
                <a href="return_create.php" class="btn btn-outline-primary btn-sm mt-1">
                    <i class="bi bi-plus-lg me-1"></i>Create Manual Return
                </a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Return #</th>
                            <th>Date</th>
                            <th>Invoice #</th>
                            <th>Customer</th>
                            <th>Reason</th>
                            <th class="text-end">Total (PKR)</th>
                            <th class="text-center">Status</th>
                            <th class="text-center no-print">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($returns as $sr): ?>
                            <tr>
                                <td class="fw-bold text-primary">
                                    SR-<?= str_pad((string)$sr['id'], 6, '0', STR_PAD_LEFT) ?>
                                </td>
                                <td><?= htmlspecialchars($sr['return_date']) ?></td>
                                <td><?= htmlspecialchars($sr['invoice_number']) ?></td>
                                <td><?= htmlspecialchars($sr['customer_name']) ?></td>
                                <td class="text-muted small">
                                    <?= $sr['reason'] ? htmlspecialchars(mb_substr($sr['reason'], 0, 50)) . (mb_strlen($sr['reason']) > 50 ? '…' : '') : '<span class="text-muted">—</span>' ?>
                                </td>
                                <td class="text-end fw-semibold">
                                    PKR <?= number_format((float)$sr['total_amount'], 2) ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($sr['status'] === 'draft'): ?>
                                        <span class="badge bg-warning text-dark">Draft</span>
                                    <?php elseif ($sr['status'] === 'reversed'): /* v13 T7-01 */ ?>
                                        <span class="badge bg-secondary">Reversed</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Posted</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center no-print">
                                    <a href="return_view.php?id=<?= e($sr['id']) ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye me-1"></i>
                                        <?= $sr['status'] === 'draft' ? 'View / Process' : 'View' ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
