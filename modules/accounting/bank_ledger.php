<?php
declare(strict_types=1);
/**
 * modules/accounting/bank_ledger.php — v13 Step 5: ledger of one bank / wallet (or Main Bank 1010).
 * Brought-forward, Deposits (Dr) / Withdrawals (Cr) with source-document links, running balance, c/f.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
require_once dirname(__DIR__, 2) . '/includes/ledger_reports.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_module('accounting_basic');
require_access('accounting.banks');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$valid = static fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);
$from = $valid($_GET['from'] ?? null) ? $_GET['from'] : date('Y-m-01');
$to   = $valid($_GET['to'] ?? null) ? $_GET['to'] : date('Y-m-d');
if ($from > $to) { [$from, $to] = [$to, $from]; }

$bank_id = (int)($_GET['bank_id'] ?? 0);
if ($bank_id > 0) {
    $st = $pdo->prepare('SELECT b.*, a.account_code FROM bank_accounts b JOIN chart_of_accounts a ON a.id = b.account_id AND a.company_id = b.company_id WHERE b.id = ? AND b.company_id = ?');
    $st->execute([$bank_id, $cid]);
    $bank = $st->fetch(PDO::FETCH_ASSOC);
    if (!$bank) { http_response_code(404); exit('Bank account not found.'); }
    $acc_id = (int)$bank['account_id'];
    $title  = bank_label($bank);
} else {
    $acc_id = require_accounts($pdo, $cid, ['1010'])['1010'];
    $title  = 'Main Bank Account (1010)';
}

$bf = bank_gl_balance($pdo, $cid, $acc_id, date('Y-m-d', strtotime($from . ' -1 day')));
$st = $pdo->prepare('SELECT h.id AS je_id, h.entry_date, h.reference_type, h.reference_id, h.memo, l.memo AS line_memo, l.debit, l.credit
                       FROM journal_entry_lines l JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
                      WHERE l.company_id = ? AND l.account_id = ? AND h.entry_date BETWEEN ? AND ?
                      ORDER BY h.entry_date, h.id, l.id');
$st->execute([$cid, $acc_id, $from, $to]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$dep = array_sum(array_column($rows, 'debit'));
$wd  = array_sum(array_column($rows, 'credit'));
$cf  = round($bf + $dep - $wd, 4);

$page_title = 'Bank Ledger — ' . $title;
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>
<div class="container-fluid py-4">
    <?= render_print_letterhead($pdo, (int)$cid, 'Bank Ledger — ' . $title, 'Period ' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to))) /* v13.4.1 P3-2 */ ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h4 mb-0" id="bankLedgerTitle"><a href="banks.php" class="text-decoration-none text-muted me-2 d-print-none" aria-label="Back to banks"><i class="bi bi-arrow-left"></i></a><?= e($title) ?></h1>
        <form method="GET" class="d-flex flex-wrap gap-2 align-items-center d-print-none">
            <?php if ($bank_id): ?><input type="hidden" name="bank_id" value="<?= $bank_id ?>"><?php else: ?><input type="hidden" name="account" value="main"><?php endif; ?>
            <label class="small text-muted" for="lf">From</label><input type="date" id="lf" name="from" value="<?= e($from) ?>" class="form-control form-control-sm" style="width:auto">
            <label class="small text-muted" for="lt">To</label><input type="date" id="lt" name="to" value="<?= e($to) ?>" class="form-control form-control-sm" style="width:auto">
            <button class="btn btn-sm btn-primary">Apply</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
        </form>
    </div>
    <p class="text-muted small mb-2">Period <?= e(date('d-M-Y', strtotime($from))) ?> to <?= e(date('d-M-Y', strtotime($to))) ?></p>
    <div class="card shadow-sm"><div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0" id="bankLedger">
        <thead class="table-light"><tr><th>Date</th><th>Ref</th><th>Description</th><th class="text-end">Deposit (Dr)</th><th class="text-end">Withdrawal (Cr)</th><th class="text-end">Balance</th></tr></thead>
        <tbody>
        <tr class="table-light"><td colspan="5" class="fw-semibold">Balance b/f</td><td class="text-end fw-semibold" id="bankBf"><?= e(dr_cr($bf)) ?></td></tr>
        <?php $bal = $bf; foreach ($rows as $r): $bal += (float)$r['debit'] - (float)$r['credit']; $lnk = source_document_link((string)$r['reference_type'], $r['reference_id']); ?>
        <tr>
            <td class="text-nowrap"><?= e(date('d-M-Y', strtotime($r['entry_date']))) ?></td>
            <td class="text-nowrap"><?= $lnk ? '<a href="' . e($lnk) . '">' . e(str_replace('_', ' ', $r['reference_type'])) . ' #' . (int)$r['reference_id'] . '</a>' : e(str_replace('_', ' ', $r['reference_type'])) . ' #' . (int)$r['reference_id'] ?></td>
            <td><?= e($r['memo']) ?><?= $r['line_memo'] && $r['line_memo'] !== $r['memo'] ? '<div class="small text-muted">' . e($r['line_memo']) . '</div>' : '' ?></td>
            <td class="text-end"><?= (float)$r['debit'] > 0 ? number_format((float)$r['debit'], 2) : '' ?></td>
            <td class="text-end"><?= (float)$r['credit'] > 0 ? number_format((float)$r['credit'], 2) : '' ?></td>
            <td class="text-end"><?= e(dr_cr($bal)) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-3">No transactions in this period.</td></tr><?php endif; ?>
        </tbody>
        <tfoot><tr class="table-light fw-bold"><td colspan="3" class="text-end">Totals / Balance c/f</td><td class="text-end"><?= number_format($dep, 2) ?></td><td class="text-end"><?= number_format($wd, 2) ?></td><td class="text-end" id="bankCf"><?= e(dr_cr($cf)) ?></td></tr></tfoot>
    </table>
    </div></div>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
