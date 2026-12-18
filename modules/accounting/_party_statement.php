<?php
/**
 * modules/accounting/_party_statement.php — Unified Customer & Supplier Statement
 * Shared by modules/customers/statement.php, modules/suppliers/statement.php,
 * modules/accounting/customer_ledger.php, and modules/accounting/supplier_ledger.php.
 * Entry scripts enforce their own require_access(...) and require_module(...) gates.
 */
declare(strict_types=1);
if (!defined('MDMS_PARTY_STATEMENT')) {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/includes/ledger_reports.php';

/** @var string $party */
$party      = $partyType ?? $party ?? 'customer';
$viewMode   = ($viewMode ?? 'statement') === 'ledger' ? 'ledger' : 'statement';
$cid        = (int)$_SESSION['company_id'];
$uid        = (int)$_SESSION['user_id'];
$pdo        = get_pdo();
$ctl        = party_control($party);
$label      = ucfirst($party);
$plural     = $label . 's';
$reqPath    = (string)parse_url(!empty($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : ($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH);
$self       = basename($reqPath ?: ($_SERVER['SCRIPT_NAME'] ?? 'statement.php'));
$codePrefix = $party === 'supplier' ? 'SUP-' : 'CUST-';
$normalDir  = $party === 'supplier' ? ['pos' => 'Cr', 'neg' => 'Dr'] : ['pos' => 'Dr', 'neg' => 'Cr'];

$bookerAssignment = ($party === 'customer' && function_exists('get_active_booker_assignment'))
    ? get_active_booker_assignment($uid, $cid)
    : null;
$isBookerRestricted = $party === 'customer' && empty($_SESSION['is_owner']) && $bookerAssignment;

$party_id = (int)($_GET[$party . '_id'] ?? 0);
$toRaw    = $_GET['to_date'] ?? ($_GET['to'] ?? null);
$fromRaw  = $_GET['from_date'] ?? ($_GET['from'] ?? null);
$to       = report_date(is_string($toRaw) ? $toRaw : null, date('Y-m-d'));
$from     = report_date(is_string($fromRaw) ? $fromRaw : null, date('Y-m-01', strtotime($to)));
if ($from > $to) {
    $from = $to;
}

$txFilterRaw = (string)($_GET['tx_type'] ?? 'all');
$tx_type_filter = match ($txFilterRaw) {
    'invoices', 'purchases', 'charges' => 'charges',
    'payments'                         => 'payments',
    default                            => 'all',
};

$parties    = [];
$entity     = null;
$rows       = [];
$opening    = 0.0;
$closing    = 0.0;
$aging      = null;
$cache      = 0.0;
$allTimeGl  = 0.0;
$usingGl    = false;

if ($party_id <= 0) {
    $listSql = "
        SELECT p.id, p.name, p.phone, p.address, p.opening_balance, p.balance, p.is_active,
               a.name AS area_name, r.name AS route_name
          FROM {$ctl['table']} p
          LEFT JOIN areas a ON a.id = p.area_id AND a.company_id = p.company_id
          LEFT JOIN routes r ON r.id = p.route_id AND r.company_id = p.company_id
         WHERE p.company_id = ? AND p.is_active = 1
    ";
    $listParams = [$cid];
    if ($isBookerRestricted) {
        $listSql .= ' AND (p.area_id = ? OR p.created_by_booker_id = ?)';
        $listParams[] = (int)$bookerAssignment['area_id'];
        $listParams[] = $uid;
    }
    $listSql .= ' ORDER BY p.name ASC';
    $list = $pdo->prepare($listSql);
    $list->execute($listParams);
    $parties = $list->fetchAll(PDO::FETCH_ASSOC);
} else {
    $cols = $party === 'customer'
        ? 'p.id, p.name, p.phone, p.address, p.opening_balance, p.balance, p.credit_limit, a.name AS area_name, r.name AS route_name'
        : 'p.id, p.name, p.phone, p.address, p.opening_balance, p.balance, a.name AS area_name, r.name AS route_name';
    $stSql = "
        SELECT {$cols}
          FROM {$ctl['table']} p
          LEFT JOIN areas a ON a.id = p.area_id AND a.company_id = p.company_id
          LEFT JOIN routes r ON r.id = p.route_id AND r.company_id = p.company_id
         WHERE p.id = ? AND p.company_id = ?
    ";
    $stParams = [$party_id, $cid];
    if ($isBookerRestricted) {
        $stSql .= ' AND (p.area_id = ? OR p.created_by_booker_id = ?)';
        $stParams[] = (int)$bookerAssignment['area_id'];
        $stParams[] = $uid;
    }
    $stSql .= ' LIMIT 1';
    $st = $pdo->prepare($stSql);
    $st->execute($stParams);
    $entity = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

if ($entity) {
    $cache   = round((float)$entity['balance'], 2);
    $allFull = party_gl_lines($pdo, $cid, $party, $party_id, '9999-12-31');

    if (!empty($allFull)) {
        $usingGl   = true;
        $allUptoTo = [];
        foreach ($allFull as $l) {
            $amt = (float)$l['amount'];
            $allTimeGl += $amt;
            if ($l['entry_date'] <= $to) {
                $allUptoTo[] = $l;
                if ($l['entry_date'] < $from) {
                    $opening += $amt;
                } else {
                    $rows[] = [
                        'entry_date'     => $l['entry_date'],
                        'reference_type' => (string)$l['reference_type'],
                        'reference_id'   => $l['reference_id'],
                        'je_id'          => (int)$l['je_id'],
                        'memo'           => (string)$l['memo'],
                        'amount'         => $amt,
                    ];
                }
            }
        }
        $allTimeGl = round($allTimeGl, 2);
        $opening   = round($opening, 2);
        $closing   = round($opening + array_sum(array_column($rows, 'amount')), 2);
        $aging     = aging_buckets(fifo_open_items($allUptoTo), $to);
    } else {
        // Legacy fallback only when party has zero GL control lines
        $obBase = (float)$entity['opening_balance'];
        if ($party === 'customer') {
            $stPriorChg = $pdo->prepare("SELECT COALESCE(SUM(total_amount - wht_amount), 0) FROM invoices WHERE customer_id = ? AND company_id = ? AND invoice_date < ? AND status != 'void'");
            $stPriorChg->execute([$party_id, $cid, $from]);
            $stChg = $pdo->prepare("SELECT id, invoice_number AS memo, invoice_date AS entry_date, (total_amount - wht_amount) AS amt FROM invoices WHERE customer_id = ? AND company_id = ? AND invoice_date >= ? AND invoice_date <= ? AND status != 'void'");
            $stChg->execute([$party_id, $cid, $from, $to]);
            $stAllChg = $pdo->prepare("SELECT COALESCE(SUM(total_amount - wht_amount), 0) FROM invoices WHERE customer_id = ? AND company_id = ? AND status != 'void'");
            $stAllChg->execute([$party_id, $cid]);
            $chgRefType = 'invoice';
        } else {
            $stPriorChg = $pdo->prepare("SELECT COALESCE(SUM(total_amount - wht_amount), 0) FROM quick_purchases WHERE supplier_id = ? AND company_id = ? AND status <> 'void' AND purchase_date < ?");
            $stPriorChg->execute([$party_id, $cid, $from]);
            $stChg = $pdo->prepare("SELECT id, CONCAT('QP-', id) AS memo, purchase_date AS entry_date, (total_amount - wht_amount) AS amt FROM quick_purchases WHERE supplier_id = ? AND company_id = ? AND status <> 'void' AND purchase_date >= ? AND purchase_date <= ?");
            $stChg->execute([$party_id, $cid, $from, $to]);
            $stAllChg = $pdo->prepare("SELECT COALESCE(SUM(total_amount - wht_amount), 0) FROM quick_purchases WHERE supplier_id = ? AND company_id = ? AND status <> 'void'");
            $stAllChg->execute([$party_id, $cid]);
            $chgRefType = 'purchase';
        }

        $colParty = $party . '_id';
        $stPriorPay = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE {$colParty} = ? AND company_id = ? AND status = 'active' AND payment_date < ?");
        $stPriorPay->execute([$party_id, $cid, $from]);

        $opening = round($obBase + (float)$stPriorChg->fetchColumn() - (float)$stPriorPay->fetchColumn(), 2);

        foreach ($stChg->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'entry_date'     => $r['entry_date'],
                'reference_type' => $chgRefType,
                'reference_id'   => (int)$r['id'],
                'je_id'          => 0,
                'memo'           => (string)$r['memo'],
                'amount'         => (float)$r['amt'],
                'sort_id'        => (int)$r['id'],
            ];
        }

        $stPay = $pdo->prepare("SELECT id, reference, payment_date AS entry_date, amount, method FROM payments WHERE {$colParty} = ? AND company_id = ? AND status = 'active' AND payment_date >= ? AND payment_date <= ?");
        $stPay->execute([$party_id, $cid, $from, $to]);
        foreach ($stPay->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'entry_date'     => $r['entry_date'],
                'reference_type' => $party === 'supplier' ? 'supplier_payment' : 'customer_receipt',
                'reference_id'   => 0,
                'je_id'          => 0,
                'memo'           => trim((string)($r['reference'] ?: ('Payment - ' . $r['method']))),
                'amount'         => -(float)$r['amount'],
                'sort_id'        => (int)$r['id'],
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $dc = strcmp((string)$a['entry_date'], (string)$b['entry_date']);
            return $dc !== 0 ? $dc : (($a['sort_id'] ?? 0) <=> ($b['sort_id'] ?? 0));
        });

        $closing = round($opening + array_sum(array_column($rows, 'amount')), 2);

        $stAllPay = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE {$colParty} = ? AND company_id = ? AND status = 'active'");
        $stAllPay->execute([$party_id, $cid]);
        $allTimeGl = round($obBase + (float)$stAllChg->fetchColumn() - (float)$stAllPay->fetchColumn(), 2);
    }
}

$defaultTitle = $viewMode === 'ledger' ? "{$label} Ledger (GL {$ctl['code']})" : "{$label} Ledger";
$page_title   = $viewMode === 'ledger' ? $defaultTitle : ($pageTitle ?? $defaultTitle);
require_once dirname(__DIR__, 2) . '/layout/header.php';
require_once dirname(__DIR__, 2) . '/layout/navbar.php';
require_once dirname(__DIR__, 2) . '/layout/flash.php';

$incLabel   = $party === 'supplier' ? 'Bills / Charges (Cr)' : 'Charges (Dr)';
$decLabel   = $party === 'supplier' ? 'Payments / Returns (Dr)' : 'Receipts / Credits (Cr)';
$chargesOpt = $party === 'supplier' ? 'Bills / Purchases Only' : 'Charges / Invoices Only';
$creditsOpt = $party === 'supplier' ? 'Payments / Returns Only' : 'Payments / Credits Only';
$canEditOb  = user_can($party === 'supplier' ? 'suppliers.create' : 'customers.create');
$obUrl      = BASE_URL . '/modules/' . ($party === 'supplier' ? 'suppliers' : 'customers') . '/opening_balance.php' . ($party_id > 0 ? ('?' . $party . '_id=' . $party_id) : '');
?>

<style>
.compact-table td, .compact-table th {
    font-size: 0.85rem;
    padding: 0.45rem 0.65rem;
    vertical-align: middle;
}
.profile-header {
    background: var(--bg-subtle);
    border: 1px solid var(--border-color);
    border-radius: 8px;
    padding: 15px;
    margin-bottom: 20px;
}
@media print {
    .print-letterhead { display: block !important; }
    .sidebar, .navbar, .app-topbar, .filter-bar, .action-buttons { display: none !important; }
    .main-content { margin-left: 0 !important; padding: 0 !important; }
    .card, .profile-header { border: none !important; box-shadow: none !important; }
}
</style>

<?php
// v14 T1-L2: every amount on this page uses the same Dr / Cr wording as the rows (never a raw "-503.20")
$pb = static function (float $v) use ($party): string {
    $b = round($v, 2);
    if (abs($b) < 0.005) return '0.00';
    $side = $party === 'supplier' ? ($b > 0 ? 'Cr' : 'Dr') : ($b > 0 ? 'Dr' : 'Cr');
    return number_format(abs($b), 2) . ' ' . $side;
};
// v14 T1-L7: shop letterhead on the printed statement (unified helper)
echo render_print_letterhead(
    $pdo,
    $cid,
    $page_title,
    $entity ? ($entity['name'] . ' · Period: ' . $from . ' to ' . $to) : ($plural . ' Directory')
);
?>
<div class="container-fluid py-3 px-0 px-md-2">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2 action-buttons">
        <div>
            <h2 class="mb-0"><i class="bi bi-file-earmark-text me-2 text-gold"></i><?= e($page_title) ?></h2>
            <p class="text-muted-sm mb-0">
                <?= $entity
                    ? 'Source: General Ledger control account ' . e($ctl['code']) . ' · All-time audit verified'
                    : 'Select a ' . e(strtolower($label)) . ' below to view their ledger' ?>
            </p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($viewMode === 'ledger'): ?>
                <?php if (can_access('accounting.general_ledger')): ?>
                    <a href="<?= BASE_URL ?>/modules/accounting/general_ledger.php?account_code=<?= urlencode($ctl['code']) ?>&amp;start_date=<?= urlencode($from) ?>&amp;end_date=<?= urlencode($to) ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-arrow-left me-1"></i> General Ledger (<?= e($ctl['code']) ?>)
                    </a>
                <?php endif; ?>
                <?php if (can_access('accounting.trial_balance')): ?>
                    <a href="<?= BASE_URL ?>/modules/accounting/trial_balance.php?start_date=<?= urlencode($from) ?>&amp;end_date=<?= urlencode($to) ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-journal-check me-1"></i> Trial Balance
                    </a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($party_id > 0): ?>
                <a href="<?= e($self) ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i> All <?= e($plural) ?>
                </a>
            <?php endif; ?>
            <?php if ($canEditOb): ?>
                <a href="<?= e($obUrl) ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-pencil me-1"></i> Edit Opening Balance
                </a>
            <?php endif; ?>
            <?php if ($entity && $party === 'customer' && feature_flag($cid, 'whatsapp_share')): /* v12 SAL-06 */
                require_once dirname(__DIR__, 2) . '/includes/share_helpers.php';
                $co_name = (string)$pdo->query('SELECT name FROM companies WHERE id = ' . (int)$cid)->fetchColumn();
                // v14 T1-M12 / T1-U3: a reminder only for money actually due, and only to a valid PK mobile number
                $wa_bal = round((float)$entity['balance'], 2);
                $wa_rem = $co_name . "\nDear " . $entity['name'] . ', amount due PKR ' . number_format($wa_bal, 2)
                    . ".\nLedger: " . share_url('statement', (int)$entity['id'], $cid);
                if ($wa_bal > 0.004 && wa_valid(wa_phone($entity['phone'] ?? ''))): ?>
                <a href="<?= e(wa_link($entity['phone'] ?? '', $wa_rem)) ?>" class="btn btn-success btn-sm" id="waReminderBtn" target="_blank" rel="noopener">
                    <i class="bi bi-whatsapp me-1"></i> Send Reminder on WhatsApp
                </a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($entity && $party === 'customer' && (float)$entity['balance'] < -0.004 && can_access('sales.customer_refund')): /* v14 FIN-M4 */ ?>
                <a href="<?= BASE_URL ?>/modules/sales/customer_refund.php?customer_id=<?= (int)$entity['id'] ?>" class="btn btn-outline-primary btn-sm" id="refundAdvanceBtn">
                    <i class="bi bi-arrow-return-left me-1"></i> Refund advance
                </a>
            <?php endif; ?>
            <?php if ($entity): ?>
                <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($party_id <= 0): ?>
        <div class="card shadow-sm">
            <div class="card-header card-header-accent d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-bold">
                    <i class="bi bi-<?= $party === 'supplier' ? 'truck' : 'people' ?> me-1 text-gold"></i>
                    <?= e($plural) ?> Directory
                </span>
                <div class="input-group input-group-sm no-print" style="max-width:340px;">
                    <span class="input-group-text border-end-0"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="partyDirSearch" class="form-control border-start-0"
                           placeholder="Search by name, code, phone, or city..." autocomplete="off">
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 compact-table" id="partyDirTable">
                        <thead>
                            <tr>
                                <th><?= e($label) ?> Name &amp; Details</th>
                                <th class="text-end">Opening Balance</th>
                                <th class="text-end">Current Balance</th>
                                <th class="text-end no-print">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($parties)): ?>
                                <tr>
                                    <td colspan="4" class="text-center py-5 text-muted-sm">No active <?= e(strtolower($plural)) ?> found.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($parties as $p): ?>
                                    <?php
                                    $code = $codePrefix . str_pad((string)$p['id'], 4, '0', STR_PAD_LEFT);
                                    $locParts = array_filter([$p['area_name'] ?? '', $p['route_name'] ?? '', $p['address'] ?? '']);
                                    $locText = implode(' · ', $locParts);
                                    $bal = (float)$p['balance'];
                                    $ob  = (float)$p['opening_balance'];
                                    ?>
                                    <tr class="dir-row">
                                        <td>
                                            <a href="<?= e($self) ?>?<?= e($party) ?>_id=<?= (int)$p['id'] ?>" class="fw-600 text-decoration-none">
                                                <?= e($p['name']) ?>
                                            </a>
                                            <div class="text-muted-sm">
                                                <span><?= e($code) ?></span>
                                                <?php if (!empty($p['phone'])): ?>
                                                    &nbsp;·&nbsp;<i class="bi bi-telephone"></i> <?= e($p['phone']) ?>
                                                <?php endif; ?>
                                                <?php if ($locText !== ''): ?>
                                                    &nbsp;·&nbsp;<i class="bi bi-geo-alt"></i> <?= e($locText) ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="text-end text-nowrap">Rs. <?= e($pb((float)$ob)) ?></td>
                                        <td class="text-end text-nowrap fw-600 <?= $bal > 0 ? 'text-danger' : ($bal < 0 ? 'text-success' : '') ?>">
                                            Rs. <?= number_format(abs($bal), 2) ?>
                                            <span class="badge <?= $bal >= 0 ? 'bg-danger-subtle text-danger' : 'bg-success-subtle text-success' ?> ms-1">
                                                <?= $bal >= 0 ? e($normalDir['pos']) : e($normalDir['neg']) ?>
                                            </span>
                                        </td>
                                        <td class="text-end text-nowrap no-print">
                                            <a href="<?= e($self) ?>?<?= e($party) ?>_id=<?= (int)$p['id'] ?>" class="btn btn-primary btn-sm fw-600">
                                                <i class="bi bi-file-earmark-text me-1"></i>View Ledger
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            const inp = document.getElementById('partyDirSearch');
            const tbl = document.getElementById('partyDirTable');
            if (!inp || !tbl) return;
            const rows = Array.from(tbl.querySelectorAll('tbody tr.dir-row'));
            inp.addEventListener('input', function () {
                const t = this.value.trim().toLowerCase();
                rows.forEach(tr => {
                    tr.style.display = (!t || tr.textContent.toLowerCase().includes(t)) ? '' : 'none';
                });
            });
        });
        </script>
    <?php elseif (!$entity): ?>
        <div class="alert alert-warning">
            <?= e($label) ?> not found or outside your territory. <a href="<?= e($self) ?>" class="alert-link">Return to All <?= e($plural) ?></a>
        </div>
    <?php else: ?>
        <form method="GET" action="<?= e($self) ?>" class="filter-bar panel-subtle p-3 mb-4 d-flex gap-2 align-items-end flex-wrap">
            <input type="hidden" name="<?= e($party) ?>_id" value="<?= (int)$party_id ?>">
            <div>
                <label class="form-label form-label-sm">From Date</label>
                <input type="date" name="from_date" value="<?= e($from) ?>" class="form-control form-control-sm" required>
            </div>
            <div>
                <label class="form-label form-label-sm">To Date</label>
                <input type="date" name="to_date" value="<?= e($to) ?>" class="form-control form-control-sm" required>
            </div>
            <div>
                <label class="form-label form-label-sm">Transaction Type</label>
                <select name="tx_type" class="form-select form-select-sm">
                    <option value="all" <?= $tx_type_filter === 'all' ? 'selected' : '' ?>>All Transactions</option>
                    <option value="charges" <?= $tx_type_filter === 'charges' ? 'selected' : '' ?>><?= e($chargesOpt) ?></option>
                    <option value="payments" <?= $tx_type_filter === 'payments' ? 'selected' : '' ?>><?= e($creditsOpt) ?></option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-funnel me-1"></i>Generate</button>
            </div>
        </form>

        <?php
        $locParts = array_filter([$entity['area_name'] ?? '', $entity['route_name'] ?? '', $entity['address'] ?? '']);
        $locText  = implode(' · ', $locParts);
        ?>
        <div class="profile-header d-flex flex-wrap gap-4 align-items-center">
            <div>
                <h4 class="mb-1 fw-bold"><?= e($entity['name']) ?></h4>
                <div class="text-muted-sm">
                    <?= e($codePrefix . str_pad((string)$entity['id'], 4, '0', STR_PAD_LEFT)) ?>
                    &nbsp;|&nbsp; <i class="bi bi-telephone"></i> <?= e($entity['phone'] ?: 'N/A') ?>
                    <?php if ($locText !== ''): ?>
                        &nbsp;|&nbsp; <i class="bi bi-geo-alt"></i> <?= e($locText) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="ms-auto d-flex gap-4 text-end">
                <div>
                    <div class="text-muted-sm text-uppercase fw-bold">Current Balance</div>
                    <div class="fs-5 fw-bold <?= $cache > 0 ? 'text-danger' : 'text-success' ?>">
                        <?= e(party_balance_label((float)$cache, $party)) ?>
                    </div>
                </div>
                <?php if ($party === 'customer' && array_key_exists('credit_limit', $entity) && feature_flag($cid, 'credit_limit_enforcement')): ?>
                <div class="border-start ps-4">
                    <div class="text-muted-sm text-uppercase fw-bold">Credit Limit</div>
                    <div class="fs-5 fw-bold">
                        <?= $entity['credit_limit'] === null ? '<span class="text-success">No limit set</span>' : 'Rs. ' . number_format((float)$entity['credit_limit'], 2) ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header card-header-accent d-flex flex-wrap justify-content-between gap-2">
                <strong><?= e($entity['name']) ?></strong>
                <span>Period <?= e($from) ?> → <?= e($to) ?></span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle mb-0 compact-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Document</th>
                                <th>Details / Memo</th>
                                <th class="text-end"><?= e($incLabel) ?></th>
                                <th class="text-end"><?= e($decLabel) ?></th>
                                <th class="text-end">Running Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="table-active fw-semibold">
                                <td><?= e($from) ?></td>
                                <td colspan="4">Balance Brought Forward</td>
                                <td class="text-end"><?= e(party_balance_label((float)$opening, $party, false)) ?></td>
                            </tr>
                            <?php
                            $run = $opening;
                            $tin = 0.0;
                            $tout = 0.0;
                            $shownCount = 0;
                            foreach ($rows as $r):
                                $run += (float)$r['amount'];
                                $in   = max(0.0, (float)$r['amount']);
                                $out  = max(0.0, -(float)$r['amount']);
                                $tin  += $in;
                                $tout += $out;

                                if ($tx_type_filter === 'charges' && $in <= 0.0001) continue;
                                if ($tx_type_filter === 'payments' && $out <= 0.0001) continue;
                                $shownCount++;
                                $href = source_document_link((string)$r['reference_type'], $r['reference_id']);
                            ?>
                            <tr>
                                <td class="text-nowrap"><?= e($r['entry_date']) ?></td>
                                <td class="text-nowrap">
                                    <?php if ($href): ?>
                                        <a href="<?= e($href) ?>" class="fw-600 text-decoration-none"><?= e(reference_label((string)$r['reference_type'], $r['reference_id'])) ?></a>
                                    <?php else: ?>
                                        <span class="fw-600"><?= e(reference_label((string)$r['reference_type'], $r['reference_id'])) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($r['je_id'])): ?>
                                        <span class="text-muted-sm ms-1">JE #<?= (int)$r['je_id'] ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($r['memo'] ?: '—') ?></td>
                                <td class="text-end text-danger"><?= $in > 0 ? number_format($in, 2) : '' ?></td>
                                <td class="text-end text-success"><?= $out > 0 ? number_format($out, 2) : '' ?></td>
                                <td class="text-end fw-semibold text-nowrap"><?= e(party_balance_label((float)$run, $party, false)) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if ($shownCount === 0): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted-sm py-4">No activity in this period.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-active fw-bold">
                                <td colspan="3" class="text-end">Closing Balance (as of <?= e($to) ?>):</td>
                                <td class="text-end text-danger"><?= number_format($tin, 2) ?></td>
                                <td class="text-end text-success"><?= number_format($tout, 2) ?></td>
                                <td class="text-end text-gold text-nowrap" id="closingBalance"><?= e(party_balance_label((float)$closing, $party)) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <?php
        $discrepancy = round(abs($allTimeGl - $cache), 2);
        ?>
        <?php if ($usingGl && $aging !== null): ?>
            <?php $tied = abs($aging['total'] - $closing) < 0.01; ?>
            <div class="card shadow-sm">
                <div class="card-header"><strong>Unpaid Balance by Age as of <?= e($to) ?></strong></div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th class="text-end">Current (0-30)</th>
                                    <th class="text-end">31-60</th>
                                    <th class="text-end">61-90</th>
                                    <th class="text-end">90+</th>
                                    <th class="text-end">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td class="text-end"><?= e($pb((float)$aging['current'])) ?></td>
                                    <td class="text-end"><?= e($pb((float)$aging['d31_60'])) ?></td>
                                    <td class="text-end text-warning"><?= e($pb((float)$aging['d61_90'])) ?></td>
                                    <td class="text-end text-danger"><?= e($pb((float)$aging['d90p'])) ?></td>
                                    <td class="text-end fw-bold"><?= e($pb((float)$aging['total'])) ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="card-footer small <?= ($tied && $discrepancy <= 0.01) ? 'text-success' : 'text-danger' ?>">
                    <?= $tied
                        ? '✓ Closing balance matches unpaid bills total and ledger account (' . e($ctl['code']) . ').'
                        : '⚠ Closing balance and unpaid bills total do not agree — contact your administrator.' ?>
                    <?php if ($discrepancy > 0.01): ?>
                        <div class="mt-1">
                            <strong>Reconciliation Warning:</strong> Stored profile balance (Rs. <?= e($pb((float)$cache)) ?>) differs from all-time GL subledger balance (Rs. <?= e($pb((float)$allTimeGl)) ?>) by Rs. <?= number_format($discrepancy, 2) ?>.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php elseif ($discrepancy > 0.01): ?>
            <div class="alert alert-danger mt-3 d-flex align-items-start">
                <i class="bi bi-exclamation-triangle-fill fs-4 me-3 mt-1"></i>
                <div>
                    <strong>Reconciliation Warning: Computed all-time history does not match stored balance.</strong>
                    <ul class="mb-0 mt-2">
                        <li><strong>Stored balance:</strong> Rs. <?= e($pb((float)$cache)) ?></li>
                        <li><strong>Recomputed all-time balance:</strong> Rs. <?= e($pb((float)$allTimeGl)) ?></li>
                        <li><strong>Difference:</strong> Rs. <?= number_format($discrepancy, 2) ?></li>
                    </ul>
                </div>
            </div>
        <?php else: ?>
            <div class="small text-success mt-2">
                <i class="bi bi-check-circle-fill me-1"></i>
                Reconciled: All-time balance agrees with stored profile balance (Rs. <?= e($pb((float)$cache)) ?>).
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require_once dirname(__DIR__, 2) . '/layout/footer.php'; ?>
