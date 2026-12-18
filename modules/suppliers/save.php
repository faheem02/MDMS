<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('customers_suppliers');
$action = (string)($_POST['action'] ?? '');
require_permission(in_array($action, ['update', 'reactivate'], true) ? 'suppliers.edit' : 'suppliers.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

if ($action === 'reactivate') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        flash('Invalid supplier.', 'danger');
        header('Location: index.php');
        exit;
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, name, is_active FROM suppliers WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE');
        $st->execute([$id, $cid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Supplier not found or access denied.');
        }
        $pdo->prepare('UPDATE suppliers SET is_active = 1 WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
        audit_event($pdo, $cid, $uid, 'supplier_reactivate', 'supplier', $id, ['is_active' => (int)$row['is_active']], ['is_active' => 1]);
        $pdo->commit();
        flash('Supplier "' . $row['name'] . '" reactivated.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
    header('Location: index.php');
    exit;
}

if ($action === 'create' || $action === 'update') {
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') {
        flash('Name required.', 'danger');
        header('Location: index.php');
        exit;
    }
    $email    = trim((string)($_POST['email'] ?? '')) ?: null;
    $phone    = trim((string)($_POST['phone'] ?? '')) ?: null;
    $addr     = trim((string)($_POST['address'] ?? '')) ?: null;
    $area_id  = !empty($_POST['area_id'])  ? (int)$_POST['area_id']  : null;
    $route_id = !empty($_POST['route_id']) ? (int)$_POST['route_id'] : null;
    $active   = !empty($_POST['is_active']) ? 1 : 0;

    if ($area_id !== null) {
        $ck = $pdo->prepare('SELECT 1 FROM areas WHERE id = ? AND company_id = ?');
        $ck->execute([$area_id, $cid]);
        if (!$ck->fetchColumn()) {
            flash('Invalid area.', 'danger');
            header('Location: index.php');
            exit;
        }
    }
    if ($route_id !== null) {
        $ck = $pdo->prepare('SELECT 1 FROM routes WHERE id = ? AND company_id = ?');
        $ck->execute([$route_id, $cid]);
        if (!$ck->fetchColumn()) {
            flash('Invalid route.', 'danger');
            header('Location: index.php');
            exit;
        }
    }

    if ($action === 'create') {
        $ob = round((float)($_POST['opening_balance'] ?? 0), 2);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO suppliers (company_id,name,email,phone,address,area_id,route_id,is_active,opening_balance,balance) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$cid, $name, $email, $phone, $addr, $area_id, $route_id, $active, $ob, 0]);
            $new_id = (int)$pdo->lastInsertId();
            $ob_je = post_opening_balance($pdo, $cid, 'supplier', $new_id, $ob, $uid);
            audit_event($pdo, $cid, $uid, 'supplier_create', 'supplier', $new_id, null, [
                'name' => $name, 'opening_balance' => $ob, 'journal_id' => $ob_je,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Could not create supplier: ' . $e->getMessage(), 'danger');
            header('Location: index.php');
            exit;
        }
        flash('Supplier created.');
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM suppliers WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE');
            $st->execute([$id, $cid]);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if (!$old) {
                throw new RuntimeException('Supplier not found or access denied.');
            }
            // Decision 2A: block deactivation while supplier has a non-zero balance
            if ($active === 0 && abs((float)$old['balance']) > 0.005) {
                throw new RuntimeException(
                    'Cannot deactivate ' . $old['name'] . ': current balance is '
                    . party_balance_label((float)$old['balance'], 'supplier')
                    . '. Settle or refund the balance first.'
                );
            }
            $pdo->prepare('UPDATE suppliers SET name=?,email=?,phone=?,address=?,area_id=?,route_id=?,is_active=? WHERE id=? AND company_id=?')
                ->execute([$name, $email, $phone, $addr, $area_id, $route_id, $active, $id, $cid]);
            audit_event($pdo, $cid, $uid, 'supplier_update', 'supplier', $id, [
                'name' => $old['name'], 'phone' => $old['phone'], 'email' => $old['email'],
                'area_id' => $old['area_id'], 'route_id' => $old['route_id'], 'is_active' => $old['is_active'],
            ], [
                'name' => $name, 'phone' => $phone, 'email' => $email,
                'area_id' => $area_id, 'route_id' => $route_id, 'is_active' => $active,
            ]);
            $pdo->commit();
            flash('Supplier updated.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash($e->getMessage(), 'danger');
        }
    }
} else {
    flash('Invalid action.', 'danger');
}

header('Location: index.php');
exit;
