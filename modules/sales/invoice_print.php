<?php
declare(strict_types=1);
/**
 * modules/sales/invoice_print.php — v12 SAL: redesigned printable invoice / receipt.
 *   ?id=<invoice>&format=a4|a5|thermal
 * Gate: sales.receipt_print (module sales + flag receipt_print + perm invoices.view), booker territory scope.
 * Formats are Super Admin "System Presets" (print_format_a4 / _a5 / _thermal). No format → first
 * enabled one; an explicitly requested disabled format → 403 (v14); all three OFF → 403.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.receipt_print');
require_once __DIR__ . '/../../includes/invoice_print_render.php';   // v13.7: shared with gate-pass bulk print

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$id  = (int)($_GET['id'] ?? 0);

$formats = invoice_print_formats($cid);
if (!$formats) {
    http_response_code(403);
    exit('All print formats are switched off for your company.');
}
$format = (string)($_GET['format'] ?? '');
if ($format !== '' && !isset($formats[$format])) {   // v14 LAW 2: an explicitly requested OFF format is refused
    http_response_code(403);
    exit('This print format is switched off for your company.');
}
if ($format === '') {
    $format = (string)array_key_first($formats);
}

$doc = invoice_print_sheet($pdo, $cid, $id, $format);
if ($doc === null) {
    http_response_code(404);
    exit('Invoice not found.');
}
$inv = $doc['inv'];
$company = $doc['company'];
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$self = fn(string $f) => 'invoice_print.php?id=' . $id . '&format=' . $f;
?><!doctype html>
<html lang="en" data-format="<?= $h($format) ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $h($inv['invoice_number']) ?> · <?= $h($company['name']) ?></title>
<style><?= invoice_print_css($format) ?></style>
</head>
<body>
<div class="toolbar" role="toolbar" aria-label="Print options">
    <a href="invoice_view.php?id=<?= $id ?>">← Back</a>
    <span class="sp"></span>
    <?php foreach ($formats as $k => $lbl): ?>
    <a href="<?= $h($self($k)) ?>" class="fmt-btn<?= $k === $format ? ' on' : '' ?>" data-format="<?= $h($k) ?>"><?= $h($lbl) ?></a>
    <?php endforeach; ?>
    <button type="button" onclick="window.print()">Print</button>
</div>

<?= $doc['html'] ?>
</body>
</html>
