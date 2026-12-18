<?php
/**
 * modules/fleet/manifest_view.php — Read-Only Manifest POD View
 * Displays settled manifest details with POD signatures, GPS links, and references.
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
require_module('fleet');
require_permission('fleet.view');

$cid = (int)$_SESSION['company_id'];
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    flash('Invalid manifest.', 'danger');
    header('Location: manifest_list.php?view=history');
    exit;
}

$pdo = get_pdo();

// Fetch manifest header
$mStmt = $pdo->prepare("
    SELECT m.*,
           COALESCE(d.name, '(removed)') AS driver_name,
           COALESCE(v.registration_no, '(removed)') AS vehicle_reg,
           COALESCE(a.name, '(removed)') AS area_name,
           COALESCE(r.name, '(removed)') AS route_name
    FROM manifests m
    LEFT JOIN drivers  d ON m.driver_id  = d.id
    LEFT JOIN vehicles v ON m.vehicle_id = v.id
    LEFT JOIN areas    a ON m.area_id    = a.id
    LEFT JOIN routes   r ON m.route_id   = r.id
    WHERE m.id = ? AND m.company_id = ?
");
$mStmt->execute([$id, $cid]);
$manifest = $mStmt->fetch(PDO::FETCH_ASSOC);

if (!$manifest) {
    flash('Manifest not found.', 'danger');
    header('Location: manifest_list.php?view=history');
    exit;
}

// Fetch all items with POD data
$itemStmt = $pdo->prepare("
    SELECT mi.id,
           mi.invoice_id,
           mi.delivery_status,
           mi.delivered_amount,
           mi.returned_amount,
           mi.notes,
           mi.pod_reference,
           mi.pod_timestamp,
           mi.pod_signature,
           mi.pod_photo,
           mi.pod_lat,
           mi.pod_lng,
           i.invoice_number,
           i.balance_due,
           i.total_amount,
           COALESCE(c.name, 'Walk-in') AS customer_name
    FROM manifest_items mi
    JOIN invoices  i ON mi.invoice_id = i.id
    LEFT JOIN customers c ON i.customer_id = c.id AND c.company_id = i.company_id
    WHERE mi.manifest_id = ?
    ORDER BY i.invoice_number ASC
");
$itemStmt->execute([$id]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT) . ' — POD View';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <a href="manifest_list.php?view=history" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to History
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-file-earmark-check me-2"></i>
            Manifest #<?= str_pad((string)$id, 6, '0', STR_PAD_LEFT) ?> — POD Record
        </h1>
    </div>
    <span class="badge bg-success fs-6 px-3 py-2">Settled</span>
</div>

<!-- Manifest Meta Banner -->
<div class="card shadow-sm mb-4">
    <div class="card-body py-3">
        <div class="row gx-4 gy-1">
            <div class="col-auto"><span class="text-muted small">Driver:</span> <strong><?= htmlspecialchars($manifest['driver_name']) ?></strong></div>
            <div class="col-auto"><span class="text-muted small">Vehicle:</span> <strong><?= htmlspecialchars($manifest['vehicle_reg']) ?></strong></div>
            <div class="col-auto"><span class="text-muted small">Area / Route:</span> <strong><?= htmlspecialchars($manifest['area_name']) ?> / <?= htmlspecialchars($manifest['route_name']) ?></strong></div>
            <div class="col-auto"><span class="text-muted small">Date:</span> <strong><?= htmlspecialchars($manifest['manifest_date']) ?></strong></div>
            <div class="col-auto ms-auto">
                <span class="text-muted small">Expected:</span> <strong>PKR <?= number_format((float)$manifest['expected_cash_total'], 2) ?></strong>
                &nbsp;&nbsp;
                <span class="text-muted small">Collected:</span>
                <strong class="text-success">PKR <?= number_format((float)$manifest['collected_cash_total'], 2) ?></strong>
            </div>
        </div>
    </div>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">Delivery Records &amp; Proof of Delivery</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Invoice #</th>
                        <th>Customer</th>
                        <th>Outcome</th>
                        <th class="text-end">Collected (PKR)</th>
                        <th>POD Reference &amp; Signature</th>
                        <th>Timestamp</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <?php
                    $outcomeBadge = match($item['delivery_status']) {
                        'delivered'           => '<span class="badge bg-success">Delivered</span>',
                        'failed'              => '<span class="badge bg-danger">Failed / Returned</span>',
                        'partially_delivered' => '<span class="badge bg-warning text-dark">Partial</span>',
                        default               => '<span class="badge bg-secondary">' . htmlspecialchars(ucfirst($item['delivery_status'])) . '</span>',
                    };
                    ?>
                    <tr>
                        <td class="fw-700"><?= htmlspecialchars($item['invoice_number']) ?></td>
                        <td><?= htmlspecialchars($item['customer_name']) ?></td>
                        <td><?= $outcomeBadge ?></td>
                        <td class="text-end fw-600 <?= (float)$item['delivered_amount'] > 0 ? 'text-success' : 'text-muted' ?>">
                            PKR <?= number_format((float)$item['delivered_amount'], 2) ?>
                        </td>
                        <td>
                            <?php if (!empty($item['pod_reference'])): ?>
                                <span class="badge bg-light text-dark border me-1">
                                    <i class="bi bi-hash"></i> <?= htmlspecialchars($item['pod_reference']) ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($item['pod_signature']) && str_starts_with((string)$item['pod_signature'], 'data:image/')): ?>
                                <img src="<?= htmlspecialchars($item['pod_signature']) ?>"
                                     style="height: 40px; border: 1px solid var(--border-color); background: #FFFFFF; border-radius: 4px; margin-left: 4px; vertical-align: middle;"
                                     alt="Signature">
                            <?php endif; ?>
                            <?php if (!empty($item['pod_lat'])): ?>
                                <a href="https://maps.google.com/?q=<?= htmlspecialchars((string)$item['pod_lat']) ?>,<?= htmlspecialchars((string)$item['pod_lng']) ?>"
                                   target="_blank" rel="noopener"
                                   class="badge bg-info text-dark ms-1">
                                    <i class="bi bi-geo-alt-fill"></i> Map
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($item['pod_photo']) && str_starts_with((string)$item['pod_photo'], 'data:image/')): ?>
                                <a href="<?= e($item['pod_photo']) ?>" target="_blank" class="badge bg-primary text-decoration-none ms-1">
                                    <i class="bi bi-camera me-1"></i>Photo
                                </a>
                            <?php endif; ?>
                            <?php if (empty($item['pod_reference']) && empty($item['pod_signature']) && empty($item['pod_lat']) && empty($item['pod_photo'])): ?>
                                <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-muted-sm small">
                            <?= $item['pod_timestamp'] ? htmlspecialchars($item['pod_timestamp']) : '—' ?>
                        </td>
                        <td class="text-muted-sm"><?= htmlspecialchars($item['notes'] ?? '') ?: '—' ?>
                            <?php if (!empty($_SESSION['is_owner']) && $item['delivery_status'] === 'pending' && in_array($manifest['status'] ?? '', ['draft', 'out_for_delivery'], true)): ?>
                            <form method="POST" action="manifest_release.php" class="d-inline" onsubmit="return confirm('Release this invoice from the manifest?')">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                <input type="hidden" name="manifest_id" value="<?= (int)$id ?>">
                                <input type="hidden" name="invoice_id" value="<?= (int)$item['invoice_id'] ?>">
                                <button class="btn btn-sm btn-outline-warning ms-1" title="Release Invoice from Manifest"><i class="bi bi-box-arrow-left"></i></button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
