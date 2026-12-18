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
require_permission(in_array($action, ['update', 'reactivate'], true) ? 'customers.edit' : 'customers.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$bookerAssignment = get_active_booker_assignment($uid, $cid);

if ($action === 'reactivate') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        flash('Invalid customer.', 'danger');
        header('Location: index.php');
        exit;
    }
    $pdo->beginTransaction();
    try {
        $sql = 'SELECT id, name, is_active FROM customers WHERE id = ? AND company_id = ?';
        $p   = [$id, $cid];
        if (empty($_SESSION['is_owner']) && $bookerAssignment) {
            $sql .= ' AND (area_id = ? OR created_by_booker_id = ?)';
            $p[] = (int)$bookerAssignment['area_id'];
            $p[] = $uid;
        }
        $st = $pdo->prepare($sql . ' LIMIT 1 FOR UPDATE');
        $st->execute($p);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Customer not found or access denied.');
        }
        $pdo->prepare('UPDATE customers SET is_active = 1 WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
        audit_event($pdo, $cid, $uid, 'customer_reactivate', 'customer', $id, ['is_active' => (int)$row['is_active']], ['is_active' => 1]);
        $pdo->commit();
        flash('Customer "' . $row['name'] . '" reactivated.');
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

    $created_by_booker_id = null;
    if ($bookerAssignment !== null) {
        $area_id  = (int)$bookerAssignment['area_id'];
        $route_id = !empty($bookerAssignment['route_id']) ? (int)$bookerAssignment['route_id'] : null;
        $created_by_booker_id = (int)$bookerAssignment['user_id'];
    }
    $cl_on = !empty(feature_flag($cid, 'credit_limit_enforcement'));
    $credit_limit = ($cl_on && isset($_POST['credit_limit']) && trim((string)$_POST['credit_limit']) !== '')
        ? (float)$_POST['credit_limit']
        : null;
    if ($credit_limit !== null && $credit_limit < 0) {
        flash('Credit limit cannot be negative.', 'danger');
        header('Location: index.php');
        exit;
    }

    $active = !empty($_POST['is_active']) ? 1 : 0;

    if ($action === 'create') {
        $ob = round((float)($_POST['opening_balance'] ?? 0), 2);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO customers (company_id,name,email,phone,address,area_id,route_id,credit_limit,is_active,opening_balance,balance,created_by_booker_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$cid, $name, $email, $phone, $addr, $area_id, $route_id, $credit_limit, $active, $ob, 0, $created_by_booker_id]);
            $new_id = (int)$pdo->lastInsertId();
            $ob_je = post_opening_balance($pdo, $cid, 'customer', $new_id, $ob, $uid);
            audit_event($pdo, $cid, $uid, 'customer_create', 'customer', $new_id, null, [
                'name' => $name, 'opening_balance' => $ob, 'journal_id' => $ob_je,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Could not create customer: ' . $e->getMessage(), 'danger');
            header('Location: index.php');
            exit;
        }
        $__d = null;
        if ($phone !== null) {
            $__q = $pdo->prepare('SELECT name FROM customers WHERE company_id = ? AND phone = ? AND name <> ? ORDER BY id LIMIT 1');
            $__q->execute([$cid, $phone, $name]);
            $__d = $__q->fetchColumn() ?: null;
        }
        if ($__d !== null) {
            flash('Customer created. Note: phone ' . $phone . ' is also used by ' . $__d . '.', 'warning');
        } else {
            flash('Customer created.');
        }
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $sql = 'SELECT * FROM customers WHERE id = ? AND company_id = ?';
            $p   = [$id, $cid];
            if (empty($_SESSION['is_owner']) && $bookerAssignment) {
                $sql .= ' AND (area_id = ? OR created_by_booker_id = ?)';
                $p[] = (int)$bookerAssignment['area_id'];
                $p[] = $uid;
            }
            $st = $pdo->prepare($sql . ' LIMIT 1 FOR UPDATE');
            $st->execute($p);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if (!$old) {
                throw new RuntimeException('Customer not found or access denied.');
            }
            // Decision 2A: block deactivation while customer has a non-zero balance
            if ($active === 0 && abs((float)$old['balance']) > 0.005) {
                throw new RuntimeException(
                    'Cannot deactivate ' . $old['name'] . ': current balance is '
                    . party_balance_label((float)$old['balance'], 'customer')
                    . '. Settle or refund the balance first.'
                );
            }
            $pdo->prepare('UPDATE customers SET name=?,email=?,phone=?,address=?,area_id=?,route_id=?,credit_limit=IF(?, ?, credit_limit),is_active=? WHERE id=? AND company_id=?')
                ->execute([$name, $email, $phone, $addr, $area_id, $route_id, $cl_on ? 1 : 0, $credit_limit, $active, $id, $cid]);
            audit_event($pdo, $cid, $uid, 'customer_update', 'customer', $id, [
                'name' => $old['name'], 'phone' => $old['phone'], 'email' => $old['email'],
                'area_id' => $old['area_id'], 'route_id' => $old['route_id'],
                'credit_limit' => $old['credit_limit'], 'is_active' => $old['is_active'],
            ], [
                'name' => $name, 'phone' => $phone, 'email' => $email,
                'area_id' => $area_id, 'route_id' => $route_id,
                'credit_limit' => $cl_on ? $credit_limit : $old['credit_limit'], 'is_active' => $active,
            ]);
            $pdo->commit();
            flash('Customer updated.');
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
