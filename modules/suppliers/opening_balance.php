<?php
/**
 * modules/suppliers/opening_balance.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_login();
require_module('customers_suppliers');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission('suppliers.create');
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$preselect_id = (int)($_GET['supplier_id'] ?? 0);

// Fetch suppliers for dropdown
$sup_stmt = $pdo->prepare("SELECT id, name, opening_balance, balance FROM suppliers WHERE company_id = ? ORDER BY name");
$sup_stmt->execute([$cid]);
$suppliers = $sup_stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $new_ob = (float)($_POST['opening_balance'] ?? 0);

    if ($supplier_id > 0) {
        $pdo->beginTransaction();
        try {
            // Lock row and get current opening balance
            $stmt = $pdo->prepare("SELECT opening_balance FROM suppliers WHERE id = ? AND company_id = ? FOR UPDATE");
            $stmt->execute([$supplier_id, $cid]);
            $row = $stmt->fetch();
            
            if (!$row) {
                throw new Exception("Supplier not found or access denied.");
            }
            
            $old_ob = (float)$row['opening_balance'];
            $delta = $new_ob - $old_ob;
            
            // Fix FIN-12: record the opening balance and post the delta to the GL;
            // postJournalEntry() moves the cached balance (no direct balance update).
            $pdo->prepare("UPDATE suppliers SET opening_balance = ? WHERE id = ? AND company_id = ?")
                ->execute([round($new_ob, 2), $supplier_id, $cid]);
            $ob_je = post_opening_balance($pdo, $cid, 'supplier', $supplier_id, $delta, (int)$_SESSION['user_id']);
            audit_event($pdo, $cid, (int)$_SESSION['user_id'], 'supplier_opening_balance', 'supplier', $supplier_id,
                ['opening_balance' => $old_ob], ['opening_balance' => round($new_ob, 2), 'delta' => round($delta, 2), 'journal_id' => $ob_je]);   // v14 FIN-M8
            
            $pdo->commit();
            flash("Opening balance updated. Net balance adjusted by " . number_format($delta, 2), "success");
            header('Location: statement.php?supplier_id=' . $supplier_id);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash($e->getMessage(), "danger");
        }
    } else {
        flash("Please select a valid supplier.", "danger");
    }
}

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';   // v14 Phase F: errors show on this page
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Set Supplier Opening Balance</h2>
    <a href="statement.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Back to Suppliers</a>
</div>

<div class="row">
    <div class="col-md-6 col-lg-5 mx-auto">
        <div class="card shadow-sm">
            <div class="card-header card-header-accent fw-bold">Update Opening Balance</div>
            <div class="card-body">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label form-label-sm fw-bold">Select Supplier</label>
                        <?php $preselect_ob = ''; ?>
                        <select name="supplier_id" id="supplierSelect" class="form-select form-select-sm"
                                data-mdms-combobox="supplier"
                                data-placeholder="Search supplier by name..." required>
                            <option value="">-- Choose Supplier --</option>
                            <?php foreach($suppliers as $s):
                                $isSel = ($preselect_id === (int)$s['id']);
                                if ($isSel) {
                                    $preselect_ob = number_format((float)$s['opening_balance'], 2, '.', '');
                                }
                            ?>
                                <option value="<?= e($s['id']) ?>" data-ob="<?= (float)$s['opening_balance'] ?>" data-balance="<?= e($s['balance']) ?>" data-balance-label="<?= e(party_balance_label((float)$s['balance'], 'supplier', false)) ?>"<?= $isSel ? ' selected' : '' ?>>
                                    <?= htmlspecialchars($s['name']) ?> (<?= e(party_balance_label((float)$s['balance'], 'supplier', false)) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label class="form-label form-label-sm fw-bold">Starting Balance (Credit/Payable)</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">Rs</span>
                            <input type="number" name="opening_balance" id="obInput" class="form-control" step="0.01" value="<?= htmlspecialchars($preselect_ob, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="form-text mt-2 text-muted">
                            <i class="bi bi-info-circle"></i> Changing this will automatically shift their current live balance up or down by the difference to preserve all history.
                        </div>
                    </div>
                    <div class="text-end">
                        <button type="submit" class="btn btn-primary btn-sm px-4">
                            <i class="bi bi-save"></i> Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const suppObSel = document.getElementById('supplierSelect');
    if (!suppObSel) return;
    function syncSupplierOb() {
        const opt = suppObSel.options[suppObSel.selectedIndex];
        const obInp = document.getElementById('obInput');
        if (opt && opt.value) {
            obInp.value = parseFloat(opt.dataset.ob || 0).toFixed(2);
        } else {
            obInp.value = '';
        }
    }
    suppObSel.addEventListener('change', syncSupplierOb);
    if (window.MDMSCombobox && window.MDMSCombobox.refresh) {
        window.MDMSCombobox.refresh(suppObSel);
    }
    if (suppObSel.value) syncSupplierOb();
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
