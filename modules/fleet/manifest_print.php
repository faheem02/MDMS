<?php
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
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    die("Invalid manifest ID.");
}

$pdo = get_pdo();

// Fetch Manifest details
$stmt = $pdo->prepare("
    SELECT 
        m.*, 
        COALESCE(d.name, '(removed)') AS driver_name, 
        COALESCE(v.registration_no, '(removed)') AS plate_number, 
        COALESCE(a.name, '(removed)') AS area_name, 
        COALESCE(r.name, '(removed)') AS route_name
    FROM manifests m
    LEFT JOIN drivers d ON m.driver_id = d.id
    LEFT JOIN vehicles v ON m.vehicle_id = v.id
    LEFT JOIN areas a ON m.area_id = a.id
    LEFT JOIN routes r ON m.route_id = r.id
    WHERE m.id = ? AND m.company_id = ?
");
$stmt->execute([$id, $cid]);
$manifest = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$manifest) {
    die("Manifest not found or unauthorized.");
}

// Fetch Manifest Items
$itemStmt = $pdo->prepare("
    SELECT 
        mi.*, 
        i.invoice_number, 
        i.balance_due, 
        COALESCE(c.name, 'Walk-in') AS customer_name, 
        c.address AS customer_address
    FROM manifest_items mi
    JOIN invoices i ON mi.invoice_id = i.id
    LEFT JOIN customers c ON i.customer_id = c.id AND c.company_id = i.company_id
    WHERE mi.manifest_id = ?
    ORDER BY i.invoice_number ASC
");
$itemStmt->execute([$id]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manifest #<?= e($id) ?> - Loading Sheet</title>
    <!-- Use standard Bootstrap for print layout styling -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            font-size: 14px;
        }
        .signature-line {
            border-bottom: 1px solid #000;
            width: 100%;
            display: inline-block;
            margin-top: 30px;
        }
        @media print {
            .no-print {
                display: none !important;
            }
            @page { margin: 1cm; }
            body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body class="bg-white text-dark p-4">

<div class="mb-4 no-print text-center">
    <button onclick="window.print()" class="btn btn-primary me-2">Print Loading Sheet</button>
    <a href="manifest_builder.php" class="btn btn-secondary">Back to Manifest Builder</a>
</div>

<div class="container-fluid p-0">
    <div class="text-center mb-4">
        <h2 class="fw-bold mb-1">DELIVERY MANIFEST / LOADING SHEET</h2>
        <h5 class="text-muted">Manifest #<?= str_pad((string)$id, 6, '0', STR_PAD_LEFT) ?></h5>
    </div>

    <div class="row mb-4 border p-3 bg-light">
        <div class="col-6">
            <strong>Date:</strong> <?= htmlspecialchars($manifest['manifest_date']) ?><br>
            <strong>Driver:</strong> <?= htmlspecialchars($manifest['driver_name']) ?><br>
            <strong>Vehicle:</strong> <?= htmlspecialchars($manifest['plate_number']) ?>
        </div>
        <div class="col-6 text-end">
            <strong>Status:</strong> <?= htmlspecialchars(ucwords(str_replace('_', ' ', $manifest['status']))) ?><br>
            <strong>Area:</strong> <?= htmlspecialchars($manifest['area_name']) ?><br>
            <strong>Route:</strong> <?= htmlspecialchars($manifest['route_name']) ?>
        </div>
    </div>

    <table class="table table-bordered table-sm align-middle">
        <thead class="table-light">
            <tr>
                <th style="width: 5%">#</th>
                <th style="width: 15%">Invoice #</th>
                <th style="width: 25%">Customer Name</th>
                <th style="width: 25%">Address</th>
                <th style="width: 15%" class="text-end">Amount to Collect (PKR)</th>
                <th style="width: 15%">Customer Signature</th>
            </tr>
        </thead>
        <tbody>
            <?php 
            $i = 1;
            $total_expected = 0;
            foreach ($items as $item): 
                $amt = (float)$item['balance_due'];
                $total_expected += $amt;
            ?>
            <tr>
                <td><?= $i++ ?></td>
                <td><?= htmlspecialchars($item['invoice_number']) ?></td>
                <td><?= htmlspecialchars($item['customer_name']) ?></td>
                <td><?= htmlspecialchars($item['customer_address']) ?></td>
                <td class="text-end fw-bold"><?= number_format($amt, 2) ?></td>
                <td></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot class="table-group-divider">
            <tr>
                <td colspan="4" class="text-end fw-bold">Total Expected Cash:</td>
                <td class="text-end fw-bold fs-5"><?= number_format($total_expected, 2) ?></td>
                <td></td>
            </tr>
        </tfoot>
    </table>

    <div class="row mt-5 pt-5">
        <div class="col-4 text-center">
            <span class="signature-line"></span>
            <span class="d-block mt-2 fw-bold">Driver Signature</span>
        </div>
        <div class="col-4"></div>
        <div class="col-4 text-center">
            <span class="signature-line"></span>
            <span class="d-block mt-2 fw-bold">Dispatcher Signature</span>
        </div>
    </div>
</div>

</body>
</html>
