<?php
/**
 * modules/accounting/credit_debit_notes.php
 *
 * Credit & Debit Notes — gated behind feature_flag 'credit_debit_notes'.
 *
 * GOLDEN RULE — every posted note atomically touches:
 *   1. Financials  → credit_debit_notes (document header)
 *   2. Subledger   → customers.balance OR suppliers.balance
 *   3. General Ledger → journal_entries + journal_entry_lines via postJournalEntry()
 *
 * SUBLEDGER NOTE: postJournalEntry() already adjusts customers.balance / suppliers.balance
 * for every line tagged with entity_type + entity_id (customer: +Dr -Cr, supplier: +Cr -Dr).
 * The AR/AP line of each note is tagged with the entity, so the subledger moves in the
 * same atomic call. A separate UPDATE here would double-count.
 *
 *   Customer + Credit Note : Dr Offset / Cr AR(entity)  → customer balance  -amount
 *   Customer + Debit Note  : Dr AR(entity) / Cr Offset  → customer balance  +amount
 *   Supplier + Debit Note  : Dr AP(entity) / Cr Offset  → supplier balance  -amount
 *   Supplier + Credit Note : Dr Offset / Cr AP(entity)  → supplier balance  +amount
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/flash_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/settings_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/accounting_engine.php';

// ── Access gate ─────────────────────────────────────────────────────────────
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.notes'); // UI-02: same rule as the sidebar link
require_module('accounting_basic');
require_permission('journals.create');

$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();

if (!feature_flag($cid, 'credit_debit_notes')) {
    flash('Credit & Debit Notes is not enabled for this company.', 'danger');
    header('Location: ' . BASE_URL . '/modules/accounting/vouchers.php');
    exit;
}

// ── Control accounts: the standard AR (1200) / AP (2000) used by every other
//    pipeline, aging and statements (name-based guessing could pick 1400 WHT Advance).
$arCode = '1200';
$apCode = '2000';

// ════════════════════════════════════════════════════════════════════════════
// POST HANDLER — atomic 3-module transaction
// ════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $type        = $_POST['type'] ?? '';
        $entity_type = $_POST['entity_type'] ?? '';
        $entity_id   = (int)($_POST['entity_id'] ?? 0);
        $offset_id   = (int)($_POST['offset_account_id'] ?? 0);
        $note_date   = trim($_POST['note_date'] ?? '');
        $amount      = round((float)($_POST['amount'] ?? 0), 2);
        $reason      = trim($_POST['reason'] ?? '');

        // ── Validate inputs ─────────────────────────────────────────────────
        if (!in_array($type, ['credit_note', 'debit_note'], true)) {
            throw new RuntimeException('Invalid note type.');
        }
        if (!in_array($entity_type, ['customer', 'supplier'], true) || $entity_id <= 0) {
            throw new RuntimeException('Select a valid customer or supplier.');
        }
        if ($offset_id <= 0) {
            throw new RuntimeException('Select an offset account.');
        }
        if (!is_valid_calendar_date($note_date)) {
            throw new RuntimeException('Invalid note date.');
        }
        assert_not_future($note_date, 'Note date');
        assert_period_open($pdo, $cid, $note_date);
        if ($amount <= 0) {
            throw new RuntimeException('Amount must be greater than zero.');
        }
        if ($reason === '') {
            throw new RuntimeException('Reason is required.');
        }

        // ════════════════════════════════════════════════════════════════════
        // BEGIN ATOMIC TRANSACTION
        // ════════════════════════════════════════════════════════════════════
        try {
            $pdo->beginTransaction();
            form_nonce_claim($pdo, $cid);

            // Tenant-scoped entity check
            $table = $entity_type === 'customer' ? 'customers' : 'suppliers';
            $eChk  = $pdo->prepare("SELECT id FROM {$table} WHERE id = ? AND company_id = ? AND is_active = 1");
            $eChk->execute([$entity_id, $cid]);
            if (!$eChk->fetchColumn()) {
                throw new RuntimeException('Invalid or unauthorized ' . $entity_type . '.');
            }

            // Tenant-scoped offset account check
            $oChk = $pdo->prepare('SELECT account_code FROM chart_of_accounts WHERE id = ? AND company_id = ? AND is_active = 1');
            $oChk->execute([$offset_id, $cid]);
            $offsetCode = $oChk->fetchColumn();
            if ($offsetCode === false) {
                throw new RuntimeException('Invalid or inactive offset account.');
            }
            // v10 DB-01: control / sub-ledger accounts cannot be a free offset
            // (1300 must only move with stock; 1200/2000 only with a party)
            if (in_array((string)$offsetCode, ['1200', '1300', '2000'], true)) {
                throw new RuntimeException('Account ' . $offsetCode . ' is a control account and cannot be used as an offset.');
            }
            // v14 FIN-H4: strict offset whitelist — a note may only move a party balance against an
            // allowance / income / expense account; never Cash, Bank, wallets, equity, tax or system accounts.
            $oc = (string)$offsetCode;
            $allowed = match ($entity_type . ':' . $type) {
                'customer:credit_note' => $oc === '6100' || (bool)preg_match('/^4\d{3}$/', $oc),
                'customer:debit_note'  => (bool)preg_match('/^4\d{3}$/', $oc),
                'supplier:debit_note'  => in_array($oc, ['5000', '6200'], true),
                'supplier:credit_note' => (bool)preg_match('/^[56]\d{3}$/', $oc) && !in_array($oc, ['6100', '6900', '5110'], true),
                default => false,
            };
            if (!$allowed) {
                throw new RuntimeException('Account ' . $oc . ' cannot be used on a ' . str_replace('_', ' ', $type) . ' for a ' . $entity_type
                    . '. Allowed: ' . ['customer:credit_note' => '6100 Sales Returns & Allowances or a 4xxx sales account',
                                       'customer:debit_note' => 'a 4xxx sales / income account',
                                       'supplier:debit_note' => '5000 Cost of Goods Sold or 6200 Purchase Returns & Allowances',
                                       'supplier:credit_note' => 'a 5xxx / 6xxx expense account'][$entity_type . ':' . $type] . '.');
            }

            // Control account (AR for customers, AP for suppliers)
            $controlCode = $entity_type === 'customer' ? $arCode : $apCode;
            $cStmt = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE company_id = ? AND account_code = ? AND is_active = 1');
            $cStmt->execute([$cid, $controlCode]);
            $control_id = (int)$cStmt->fetchColumn();
            if (!$control_id) {
                throw new RuntimeException("Accounting setup incomplete: control account {$controlCode} not found or inactive.");
            }
            if ($control_id === $offset_id) {
                throw new RuntimeException('Offset account cannot be the same as the control account.');
            }

            // 1. Financials — document header
            $seqStmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) + 1 FROM credit_debit_notes WHERE company_id = ? FOR UPDATE');
            $seqStmt->execute([$cid]);
            $prefix  = $type === 'credit_note' ? 'CN' : 'DN';
            $ref_no  = $prefix . '-' . date('Ymd') . '-' . str_pad((string)$seqStmt->fetchColumn(), 4, '0', STR_PAD_LEFT);

            $ins = $pdo->prepare(
                "INSERT INTO credit_debit_notes
                    (company_id, type, entity_type, entity_id, reference_number, note_date,
                     amount, reason, status, offset_account_id, created_by)
                 VALUES (?,?,?,?,?,?,?,?,'posted',?,?)"
            );
            $ins->execute([$cid, $type, $entity_type, $entity_id, $ref_no, $note_date,
                           $amount, $reason, $offset_id, $uid]);
            $note_id = (int)$pdo->lastInsertId();

            // 2 + 3. Subledger + General Ledger (single balanced entry; AR/AP line carries the entity tag)
            $control_line = fn(float $dr, float $cr) => [
                'account_id'  => $control_id,
                'entity_type' => $entity_type,
                'entity_id'   => $entity_id,
                'debit'       => $dr,
                'credit'      => $cr,
                'memo'        => ($type === 'credit_note' ? 'Credit' : 'Debit') . ' Note ' . $ref_no,
            ];
            $offset_line = fn(float $dr, float $cr) => [
                'account_id'  => $offset_id,
                'entity_type' => 'none',
                'entity_id'   => null,
                'debit'       => $dr,
                'credit'      => $cr,
                'memo'        => $reason,
            ];

            if ($entity_type === 'customer' && $type === 'credit_note') {
                $lines = [$offset_line($amount, 0.0), $control_line(0.0, $amount)];   // Dr Offset / Cr AR
            } elseif ($entity_type === 'customer' && $type === 'debit_note') {
                $lines = [$control_line($amount, 0.0), $offset_line(0.0, $amount)];   // Dr AR / Cr Offset
            } elseif ($entity_type === 'supplier' && $type === 'debit_note') {
                $lines = [$control_line($amount, 0.0), $offset_line(0.0, $amount)];   // Dr AP / Cr Offset (-supplier balance)
            } else {
                $lines = [$offset_line($amount, 0.0), $control_line(0.0, $amount)];   // Dr Offset / Cr AP (+supplier balance)
            }

            $je_id = postJournalEntry($pdo, $cid, $note_date, 'credit_debit_note', $note_id, "{$ref_no} — {$reason}", $lines, $uid);

            $pdo->prepare('UPDATE credit_debit_notes SET journal_entry_id = ? WHERE id = ? AND company_id = ?')
                ->execute([$je_id, $note_id, $cid]);

            audit_event($pdo, $cid, $uid, 'credit_debit_note', 'credit_debit_note', $note_id, null, ['ref' => $ref_no, 'amount' => $amount, 'offset_account_id' => $offset_id, 'journal_entry_id' => $je_id]); // v10 0.7
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        // ════════════════════════════════════════════════════════════════════
        // END TRANSACTION
        // ════════════════════════════════════════════════════════════════════

        flash("Note {$ref_no} posted successfully.", 'success');
        header('Location: ' . BASE_URL . '/modules/accounting/credit_debit_notes.php');
        exit;

    } catch (Throwable $e) {
        flash('Error posting note: ' . $e->getMessage(), 'danger');
    }
}

// ════════════════════════════════════════════════════════════════════════════
// LIST + FORM DATA
// ════════════════════════════════════════════════════════════════════════════
$listStmt = $pdo->prepare(
    "SELECT n.*, 
            CASE n.entity_type WHEN 'customer' THEN c.name ELSE s.name END AS entity_name,
            a.account_code AS offset_code, a.name AS offset_name
     FROM credit_debit_notes n
     LEFT JOIN customers c ON n.entity_type = 'customer' AND c.id = n.entity_id AND c.company_id = n.company_id
     LEFT JOIN suppliers s ON n.entity_type = 'supplier' AND s.id = n.entity_id AND s.company_id = n.company_id
     LEFT JOIN chart_of_accounts a ON a.id = n.offset_account_id AND a.company_id = n.company_id
     WHERE n.company_id = ?
     ORDER BY n.id DESC LIMIT 200"
);
$listStmt->execute([$cid]);
$notes = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// v14 FIN-H4: only allowance / income / expense accounts can be an offset (server re-checks per note type)
$offStmt = $pdo->prepare("SELECT id, account_code, name FROM chart_of_accounts WHERE company_id = ? AND is_active = 1 AND account_code REGEXP '^[456][0-9]{3}$' AND account_code NOT IN ('6900','5110') ORDER BY account_code");
$offStmt->execute([$cid]);
$offsetAccounts = $offStmt->fetchAll(PDO::FETCH_ASSOC);

$custStmt = $pdo->prepare('SELECT id, name FROM customers WHERE company_id = ? AND is_active = 1 ORDER BY name');
$custStmt->execute([$cid]);
$customers = $custStmt->fetchAll(PDO::FETCH_ASSOC);

$suppStmt = $pdo->prepare('SELECT id, name FROM suppliers WHERE company_id = ? AND is_active = 1 ORDER BY name');
$suppStmt->execute([$cid]);
$suppliers = $suppStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Credit & Debit Notes';
require_once dirname(__DIR__, 2) . '/layout/header.php';
require_once dirname(__DIR__, 2) . '/layout/navbar.php';
require_once dirname(__DIR__, 2) . '/layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Credit & Debit Notes Register'); // v13.6 P3-5 print letterhead
echo '<style>@media print { form, .btn, .modal, .modal-backdrop, .dropdown-menu { display: none !important; } .table td:empty, .table th:empty { padding: 0 !important; } }</style>'; // v13.6: print = letterhead + document, no form controls
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Credit &amp; Debit Notes</h1>
        <button type="button" class="btn btn-primary" id="btnNewNote" data-bs-toggle="modal" data-bs-target="#noteModal">
            <i class="bi bi-plus-lg me-1"></i> New Note
        </button>
    </div>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="notesTable">
                <thead>
                    <tr>
                        <th>Reference</th><th>Date</th><th>Type</th><th>Party</th>
                        <th>Offset Account</th><th class="text-end">Amount</th><th>Status</th><th>JE #</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$notes): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">No notes yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($notes as $n): ?>
                    <tr>
                        <td><?= htmlspecialchars($n['reference_number']) ?></td>
                        <td><?= htmlspecialchars($n['note_date']) ?></td>
                        <td>
                            <span class="badge <?= $n['type'] === 'credit_note' ? 'bg-success' : 'bg-warning text-dark' ?>">
                                <?= $n['type'] === 'credit_note' ? 'Credit Note' : 'Debit Note' ?>
                            </span>
                        </td>
                        <td>
                            <?= htmlspecialchars((string)($n['entity_name'] ?? '—')) ?>
                            <small class="text-muted d-block"><?= e(ucfirst((string)$n['entity_type'])) ?></small>
                        </td>
                        <td><?= htmlspecialchars(($n['offset_code'] ?? '') . ' ' . ($n['offset_name'] ?? '')) ?></td>
                        <td class="text-end"><?= number_format((float)$n['amount'], 2) ?></td>
                        <td><span class="badge bg-secondary"><?= htmlspecialchars($n['status']) ?></span></td>
                        <td><?= $n['journal_entry_id'] ? '#' . (int)$n['journal_entry_id'] : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- New Note Modal -->
<div class="modal fade" id="noteModal" tabindex="-1" aria-labelledby="noteModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content" id="noteForm" autocomplete="off">
            <?= form_nonce_field() ?>
            <div class="modal-header">
                <h5 class="modal-title" id="noteModalLabel">New Credit / Debit Note</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="noteType">Note Type</label>
                        <select class="form-select" name="type" id="noteType" required>
                            <option value="credit_note">Credit Note</option>
                            <option value="debit_note">Debit Note</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="noteDate">Date</label>
                        <input type="date" class="form-control" name="note_date" id="noteDate" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="entityType">Party Type</label>
                        <select class="form-select" name="entity_type" id="entityType" required>
                            <option value="customer">Customer</option>
                            <option value="supplier">Supplier</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="entityId">Party</label>
                        <select class="form-select" name="entity_id" id="entityId" required></select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="offsetAccount">Offset Account</label>
                        <select class="form-select" name="offset_account_id" id="offsetAccount" required>
                            <option value="">— Select account —</option>
                            <?php foreach ($offsetAccounts as $a): ?>
                                <option value="<?= (int)$a['id'] ?>"><?= htmlspecialchars($a['account_code'] . ' — ' . $a['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="noteAmount">Amount</label>
                        <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="noteAmount" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="noteReason">Reason</label>
                        <textarea class="form-control" name="reason" id="noteReason" rows="2" required></textarea>
                    </div>
                    <div class="col-12">
                        <div class="alert alert-info small mb-0" id="glPreview"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="btnPostNote">Post Note</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const parties = {
        customer: <?= json_encode($customers, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
        supplier: <?= json_encode($suppliers, JSON_HEX_TAG | JSON_HEX_AMP) ?>
    };
    const arCode = <?= json_encode($arCode) ?>, apCode = <?= json_encode($apCode) ?>;
    const typeSel = document.getElementById('noteType');
    const entSel  = document.getElementById('entityType');
    const idSel   = document.getElementById('entityId');
    const preview = document.getElementById('glPreview');

    function refresh() {
        const list = parties[entSel.value] || [];
        idSel.innerHTML = '<option value="">— Select ' + entSel.value + ' —</option>' +
            list.map(p => '<option value="' + p.id + '">' + String(p.name).replace(/</g, '&lt;') + '</option>').join('');

        const cust = entSel.value === 'customer', credit = typeSel.value === 'credit_note';
        const control = cust ? 'AR (' + arCode + ')' : 'AP (' + apCode + ')';
        const controlDebit = !credit;
        const decreases = cust ? credit : !credit;
        const effect = decreases ? 'decreases' : 'increases';
        preview.textContent = 'GL: Dr ' + (controlDebit ? control : 'Offset') + ' / Cr ' + (controlDebit ? 'Offset' : control) +
            ' — ' + entSel.value + ' balance ' + effect + ' by the amount.';
    }
    typeSel.addEventListener('change', refresh);
    entSel.addEventListener('change', refresh);
    refresh();
});
</script>

<?php require_once dirname(__DIR__, 2) . '/layout/footer.php'; ?>
