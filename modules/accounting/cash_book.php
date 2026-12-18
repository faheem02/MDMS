<?php
declare(strict_types=1);
/**
 * modules/accounting/cash_book.php — v11 Phase 1A (ACC-03): Daily Cash Book & Day Close
 * GL 1000 Cash on Hand for one day: opening balance, every cash movement with a running balance,
 * quick expense entry, physical cash count (over/short) and owner Day Close / period lock.
 * Gate: accounting.cash_book (module accounting_basic + flag cash_book + perm accounts.view).
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/flash_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/ledger_reports.php';
require_once dirname(__DIR__, 2) . '/includes/voucher_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.cash_book');
require_module('accounting_basic');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$is_owner = !empty($_SESSION['is_owner']);

$date = (string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
    $date = date('Y-m-d');
}
$self = 'cash_book.php?date=' . urlencode($date);

$lock_feature = feature_flag($cid, 'day_close_lock');
$locked_until = $lock_feature ? books_locked_until($pdo, $cid) : null;
$day_locked   = $locked_until !== null && $date <= $locked_until;
$can_post     = can_access('accounting.vouchers') || $is_owner; // posting permission (journals/payments.create)

/** Expected closing cash (GL 1000) at end of $d. */
$closing_of = function (string $d) use ($pdo, $cid): float {
    $st = $pdo->prepare("SELECT COALESCE(SUM(l.debit - l.credit), 0) FROM journal_entry_lines l
                           JOIN journal_entries je ON je.id = l.journal_entry_id
                           JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '1000'
                          WHERE l.company_id = ? AND je.entry_date <= ?");
    $st->execute([$cid, $d]);
    return round((float)$st->fetchColumn(), 2);
};

// ── POST actions ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'cash_count') {
            if (!$can_post) {
                http_response_code(403);
                exit('You do not have permission to post cash adjustments.');
            }
            $counted = round((float)($_POST['counted'] ?? -1), 2);
            if ($counted < 0) {
                throw new RuntimeException('Enter the actual counted cash.');
            }
            $pdo->beginTransaction();
            form_nonce_claim($pdo, $cid);
            $expected = $closing_of($date);
            $diff = round($counted - $expected, 2);
            if (abs($diff) < 0.005) {
                audit_event($pdo, $cid, $uid, 'cash_count_matched', 'cash_book', null, null, ['date' => $date, 'counted' => $counted, 'expected' => $expected]);
                $pdo->commit();
                flash('Cash count matches the books (PKR ' . number_format($counted, 2) . '). Nothing to post.', 'success');
            } else {
                $res = post_cash_voucher($pdo, $cid, $uid, 'over_short', ['date' => $date, 'amount' => $diff,
                    'counted' => $counted, 'expected' => $expected,
                    'memo' => ($diff > 0 ? 'Cash over' : 'Cash short') . " on {$date}: counted " . number_format($counted, 2) . ', expected ' . number_format($expected, 2)]);
                $pdo->commit();
                flash(($diff > 0 ? 'Cash over' : 'Cash short') . ' of PKR ' . number_format(abs($diff), 2) . ' posted (Voucher #' . $res['voucher_id'] . ').', 'warning');
            }
        } elseif ($action === 'lock' || $action === 'unlock') {
            if (!$is_owner || !$lock_feature) {
                http_response_code(403);
                exit('Only the company owner can close or reopen books.');
            }
            $old = books_locked_until($pdo, $cid);
            if ($action === 'lock') {
                if ($date > date('Y-m-d')) {
                    throw new RuntimeException('You cannot close a future date.');
                }
                // v14 FIN-L5: Close Day only moves forward — opening an earlier period needs the explicit Reopen action
                if ($old !== null && $date < $old) {
                    throw new RuntimeException('Books are already closed through ' . date('d-M-Y', strtotime($old))
                        . '. Close Day can only move forward — use Reopen to open earlier dates.');
                }
                $new = $date;
            } else {
                $to = trim((string)($_POST['reopen_to'] ?? ''));
                $new = $to === '' ? null : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : throw new RuntimeException('Invalid date.'));
                if ($new !== null && $old !== null && $new >= $old) {
                    throw new RuntimeException('Reopen date must be earlier than the current lock.');
                }
            }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE companies SET books_locked_until = ? WHERE id = ?')->execute([$new, $cid]);
            audit_event($pdo, $cid, $uid, $action === 'lock' ? 'books_lock' : 'books_unlock', 'company', $cid,
                ['books_locked_until' => $old], ['books_locked_until' => $new]);
            $pdo->commit();
            flash($new ? 'Books closed through ' . strtoupper(date('d-M-Y', strtotime($new))) . '.' : 'All periods reopened.', 'success');
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
    header('Location: ' . $self);
    exit;
}

// ── Read model ──────────────────────────────────────────────────────────────
$opening = $closing_of(date('Y-m-d', strtotime($date . ' -1 day')));
$mv = $pdo->prepare("
    SELECT je.id AS je_id, je.reference_type, je.reference_id, je.memo AS je_memo, je.created_at,
           l.debit, l.credit, l.memo,
           (SELECT COALESCE(c.name, s.name) FROM journal_entry_lines p
              LEFT JOIN customers c ON p.entity_type = 'customer' AND c.id = p.entity_id AND c.company_id = p.company_id
              LEFT JOIN suppliers s ON p.entity_type = 'supplier' AND s.id = p.entity_id AND s.company_id = p.company_id
             WHERE p.journal_entry_id = je.id AND p.entity_type IN ('customer','supplier') LIMIT 1) AS party
      FROM journal_entry_lines l
      JOIN journal_entries je ON je.id = l.journal_entry_id AND je.company_id = l.company_id
      JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '1000'
     WHERE l.company_id = ? AND je.entry_date = ?
     ORDER BY je.created_at, je.id, l.id");
$mv->execute([$cid, $date]);
$rows = $mv->fetchAll(PDO::FETCH_ASSOC);
$in = array_sum(array_map(fn($r) => (float)$r['debit'], $rows));
$out = array_sum(array_map(fn($r) => (float)$r['credit'], $rows));
$closing = round($opening + $in - $out, 2);

$title = (string)feature_value($cid, 'cashbook_title_label', 'Cash Book');
// v16 Track B (3A): pure Cash Book — expenses are entered in Expense Management, this page only links there
$show_expense_link = can_access('accounting.expenses');
$can_capital       = can_access('accounting.cash_book.capital');
$cap_min_date      = $locked_until ? date('Y-m-d', strtotime($locked_until . ' +1 day')) : '';
$show_count = !$day_locked && $can_post;
$show_close = $is_owner && $lock_feature;
$has_side   = $show_count || $show_close;

$page_title = $title;
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo books_start_banner((int)$cid, (string)$date);   // v14 Phase G
?>
<div class="container-fluid py-4">
    <?= render_print_letterhead($pdo, $cid, $title, date('D, d M Y', strtotime($date))) ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h3 mb-0" id="cashbookTitle"><?= e($title) ?></h1>
        <div class="d-flex flex-wrap gap-2 align-items-center no-print">
        <form method="GET" class="d-flex gap-2 align-items-center no-print">
            <a class="btn btn-outline-secondary btn-sm" href="?date=<?= e(date('Y-m-d', strtotime($date . ' -1 day'))) ?>">‹</a>
            <input type="date" name="date" value="<?= e($date) ?>" class="form-control form-control-sm" onchange="this.form.submit()">
            <a class="btn btn-outline-secondary btn-sm" href="?date=<?= e(date('Y-m-d', strtotime($date . ' +1 day'))) ?>">›</a>
            <a class="btn btn-outline-primary btn-sm" href="?date=<?= date('Y-m-d') ?>">Today</a>
        </form>
        <?php if ($can_capital): ?>
        <button type="button" class="btn btn-primary btn-sm no-print" id="addCapitalBtn" data-bs-toggle="modal" data-bs-target="#addCapitalModal"><i class="bi bi-plus-lg me-1"></i>Add Cash / Capital</button>
        <?php endif; ?>
        <?php if ($show_expense_link): ?>
        <a class="btn btn-outline-secondary btn-sm no-print" id="cbExpenseLink" href="vouchers.php?tab=expense">Expense Management &rarr;</a>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
    </div>

    <?php if ($day_locked): ?>
    <div class="alert alert-secondary py-2"><i class="bi bi-lock-fill me-1"></i> This day is closed (books locked through <strong><?= e(strtoupper(date('d-M-Y', strtotime((string)$locked_until)))) ?></strong>). Read-only.</div>
    <?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Opening Cash</div><div class="fs-5 fw-bold"><?= number_format($opening, 2) ?></div></div></div></div>
        <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Cash In</div><div class="fs-5 fw-bold text-success"><?= number_format($in, 2) ?></div></div></div></div>
        <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Cash Out</div><div class="fs-5 fw-bold text-danger"><?= number_format($out, 2) ?></div></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-primary"><div class="card-body py-2"><div class="small text-muted">Expected Closing Cash</div><div class="fs-5 fw-bold" id="expectedClosing"><?= number_format($closing, 2) ?></div></div></div></div>
    </div>

    <div class="row g-3">
        <div class="<?= $has_side ? 'col-lg-8' : 'col-12' ?>">
            <div class="card shadow-sm">
                <div class="card-header py-2 d-flex justify-content-between"><strong>Cash movements — <?= e(date('D, d M Y', strtotime($date))) ?></strong><span class="small text-muted">GL 1000 Cash on Hand</span></div>
                <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 align-middle" id="cashTable">
                    <thead class="table-light"><tr><th>Time</th><th>Ref</th><th>Description / Party</th><th class="text-end">Cash In (Dr)</th><th class="text-end">Cash Out (Cr)</th><th class="text-end">Balance</th></tr></thead>
                    <tbody>
                        <tr class="table-light"><td colspan="5" class="fw-semibold">Opening balance</td><td class="text-end fw-semibold"><?= number_format($opening, 2) ?></td></tr>
                        <?php $bal = $opening; foreach ($rows as $r): $bal += (float)$r['debit'] - (float)$r['credit'];
                            $link = source_document_link((string)$r['reference_type'], $r['reference_id']);
                            $lbl = reference_label((string)$r['reference_type'], $r['reference_id']); ?>
                        <tr>
                            <td class="small text-muted"><?= e(date('H:i', strtotime((string)$r['created_at']))) ?></td>
                            <td class="small"><?= $link ? '<a href="' . e($link) . '">' . e($lbl) . '</a>' : e($lbl) ?></td>
                            <td><?= e((string)($r['je_memo'] ?: $r['memo'])) ?><?php if ($r['party']): ?><div class="small text-muted"><?= e($r['party']) ?></div><?php endif; ?></td>
                            <td class="text-end text-success"><?= (float)$r['debit'] > 0 ? number_format((float)$r['debit'], 2) : '' ?></td>
                            <td class="text-end text-danger"><?= (float)$r['credit'] > 0 ? number_format((float)$r['credit'], 2) : '' ?></td>
                            <td class="text-end fw-semibold"><?= number_format($bal, 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-3">No cash movements on this day.</td></tr><?php endif; ?>
                    </tbody>
                    <tfoot class="table-light"><tr><th colspan="3" class="text-end">Totals / Closing</th><th class="text-end"><?= number_format($in, 2) ?></th><th class="text-end"><?= number_format($out, 2) ?></th><th class="text-end"><?= number_format($closing, 2) ?></th></tr></tfoot>
                </table>
                </div>
            </div>
        </div>

        <?php if ($has_side): ?>
        <div class="col-lg-4 no-print">
            <?php if ($show_count): ?>
            <div class="card shadow-sm mb-3 no-print" id="cashCount">
                <div class="card-header py-2"><strong>Physical Cash Count</strong></div>
                <div class="card-body">
                    <form method="POST" onsubmit="return confirm('Post any difference to Cash Over/Short (6900)?')">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="action" value="cash_count">
                        <input type="hidden" name="date" value="<?= e($date) ?>">
                        <label class="form-label small mb-1" for="countedCash">Actual counted cash (expected <?= number_format($closing, 2) ?>)</label>
                        <input type="number" id="countedCash" name="counted" step="0.01" min="0" class="form-control form-control-sm mb-2" required>
                        <button class="btn btn-sm btn-outline-dark w-100">Reconcile Count</button>
                        <div class="form-text">Over: Dr 1000 / Cr 6900 · Short: Dr 6900 / Cr 1000</div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($show_close): ?>
            <div class="card shadow-sm no-print" id="dayClose">
                <div class="card-header py-2"><strong><i class="bi bi-lock me-1"></i> Close Day / Period Lock</strong></div>
                <div class="card-body">
                    <p class="small mb-2">Books locked through: <strong><?= $locked_until ? e(strtoupper(date('d-M-Y', strtotime($locked_until)))) : 'not locked' ?></strong></p>
                    <?php if (!$day_locked && $date <= date('Y-m-d')): ?>
                    <form method="POST" class="mb-2" onsubmit="return confirm('Lock all postings on or before <?= e($date) ?>?')">
                        <input type="hidden" name="action" value="lock"><input type="hidden" name="date" value="<?= e($date) ?>">
                        <button class="btn btn-sm btn-danger w-100">Close books through <?= e(date('d M Y', strtotime($date))) ?></button>
                    </form>
                    <?php endif; ?>
                    <?php if ($locked_until): ?>
                    <form method="POST" class="d-flex gap-2">
                        <input type="hidden" name="action" value="unlock"><input type="hidden" name="date" value="<?= e($date) ?>">
                        <input type="date" name="reopen_to" class="form-control form-control-sm" max="<?= e(date('Y-m-d', strtotime($locked_until . ' -1 day'))) ?>" title="Leave empty to reopen everything">
                        <button class="btn btn-sm btn-outline-secondary text-nowrap">Reopen</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php if ($can_capital): ?>
<div class="modal fade no-print" id="addCapitalModal" tabindex="-1" aria-labelledby="addCapitalModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <form class="modal-content" method="POST" action="cash_book_capital_save.php">
      <?= csrf_field() ?>
      <?= form_nonce_field() ?>
      <div class="modal-header">
        <h2 class="modal-title h5 mb-0" id="addCapitalModalLabel"><i class="bi bi-cash-coin me-2 text-warning"></i>Add Opening Cash / Owner Capital</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mdms-auto-grid">
          <div>
            <label class="form-label small fw-semibold" for="capDate">Date <span class="text-danger">*</span></label>
            <input type="date" id="capDate" name="capital_date" class="form-control" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>"<?= $cap_min_date !== '' ? ' min="' . e($cap_min_date) . '"' : '' ?> required>
          </div>
          <div>
            <label class="form-label small fw-semibold" for="capDestLiquid">Deposit To <span class="text-danger">*</span></label>
            <?= liquid_picker($pdo, $cid, 'liquid', 'cash', 'capDestLiquid') ?>
          </div>
          <div>
            <label class="form-label small fw-semibold" for="capAmount">Amount (PKR) <span class="text-danger">*</span></label>
            <input type="number" id="capAmount" name="amount" class="form-control" step="0.01" min="0.01" required placeholder="0.00">
          </div>
          <div>
            <label class="form-label small fw-semibold" for="capMemo">Notes / Description</label>
            <input type="text" id="capMemo" name="memo" class="form-control" maxlength="255" placeholder="Opening cash in drawer / Owner capital">
          </div>
        </div>
        <div class="form-text mt-2">Posts Dr Cash or Bank / Cr Owner's Equity (3000). Bank deposits appear in the selected Bank Ledger.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check2-circle me-1"></i>Add Cash / Capital</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
