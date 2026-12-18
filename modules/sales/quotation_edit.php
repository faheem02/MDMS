<?php
/**
 * modules/sales/quotation_edit.php — v13.6 Stage A (A2 / P2-10): edit a draft or sent quotation.
 * GET only renders (no writes). The form is quotation_new.php in edit mode; quotation_save.php
 * updates the header and replaces the items in ONE transaction under FOR UPDATE.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/doc_edit_helper.php';

require_login();
require_module('sales');
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_access('sales.quotations.edit');

$cid = (int)$_SESSION['company_id'];
$qid = (int)($_GET['id'] ?? 0);
$pdo = get_pdo();
$st  = $pdo->prepare('SELECT * FROM quotations WHERE id = ? AND company_id = ?');
$st->execute([$qid, $cid]);
$q = $st->fetch(PDO::FETCH_ASSOC);
if (!$q) {
    http_response_code(404);
    flash('Quotation not found.', 'danger');
    header('Location: quotations_list.php');
    exit;
}
if (!in_array($q['status'], ['draft', 'sent'], true) || (!empty($q['expiry_date']) && (string)$q['expiry_date'] < date('Y-m-d'))) {
    flash('Only draft or sent quotations that have not expired can be edited.', 'danger');
    header('Location: quotation_view.php?id=' . $qid);
    exit;
}
$it = $pdo->prepare('SELECT * FROM quotation_items WHERE quotation_id = ? ORDER BY id ASC');
$it->execute([$qid]);
$QT_EDIT = ['q' => $q, 'lines' => doc_edit_sales_lines($pdo, $cid, $it->fetchAll(PDO::FETCH_ASSOC), (string)$q['quotation_date'])];

require __DIR__ . '/quotation_new.php';
