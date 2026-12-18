<?php
/**
 * modules/fleet/manifest_release.php — v10 0.4: owner-only "Release Invoice from Manifest".
 * Moves a still-pending invoice off an open manifest (on_manifest -> pending_delivery).
 * No GL impact (cash-in-transit 1015 is only posted at settlement). Audit-logged.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/flash_helpers.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';
require_login();
require_module('fleet');          // v14 Phase F (T1): fleet OFF → 403
require_access('fleet.menu');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$manifest_id = (int)($_POST['manifest_id'] ?? 0);
$invoice_id  = (int)($_POST['invoice_id'] ?? 0);
$back = 'manifest_view.php?id=' . $manifest_id;

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['is_owner'])) {
    http_response_code(403);
    flash('Only the company owner can release an invoice from a manifest.', 'danger');
    header('Location: ' . $back); exit;
}
try {
    $pdo->beginTransaction();
    $m = $pdo->prepare("SELECT id, status FROM manifests WHERE id = ? AND company_id = ? FOR UPDATE");
    $m->execute([$manifest_id, $cid]);
    $man = $m->fetch(PDO::FETCH_ASSOC);
    if (!$man || !in_array($man['status'], ['draft', 'out_for_delivery'], true)) {
        throw new RuntimeException('Manifest not found or no longer open.');
    }
    $it = $pdo->prepare("SELECT mi.id, mi.delivery_status, i.delivery_status AS inv_ds, i.balance_due, i.invoice_number
                           FROM manifest_items mi JOIN invoices i ON i.id = mi.invoice_id AND i.company_id = ?
                          WHERE mi.manifest_id = ? AND mi.invoice_id = ? FOR UPDATE");
    $it->execute([$cid, $manifest_id, $invoice_id]);
    $row = $it->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['delivery_status'] !== 'pending' || $row['inv_ds'] !== 'on_manifest') {
        throw new RuntimeException('Only a pending, undelivered invoice can be released.');
    }
    $pdo->prepare('DELETE FROM manifest_items WHERE id = ?')->execute([(int)$row['id']]);
    $pdo->prepare("UPDATE invoices SET delivery_status = 'pending_delivery' WHERE id = ? AND company_id = ? AND delivery_status = 'on_manifest'")
        ->execute([$invoice_id, $cid]);
    $pdo->prepare('UPDATE manifests SET expected_cash_total = GREATEST(expected_cash_total - ?, 0) WHERE id = ? AND company_id = ?')
        ->execute([(float)$row['balance_due'], $manifest_id, $cid]);
    audit_event($pdo, $cid, $uid, 'manifest_release_invoice', 'manifest', $manifest_id,
        ['invoice_id' => $invoice_id, 'delivery_status' => 'on_manifest'],
        ['invoice_id' => $invoice_id, 'delivery_status' => 'pending_delivery']);
    $pdo->commit();
    flash('Invoice ' . $row['invoice_number'] . ' released from the manifest.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Release failed: ' . $e->getMessage(), 'danger');
}
header('Location: ' . $back); exit;
