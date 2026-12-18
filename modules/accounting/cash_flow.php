<?php
/**
 * modules/accounting/cash_flow.php
 * Cash Flow Statement — Tier 3 / Full Accounting only.
 * Gated: requires accounting_basic module + cash_flow_statement feature flag.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.cash_flow'); // UI-02: same rule as the sidebar link
require_module('accounting_basic');
require_permission('accounts.view');

$cid = (int)$_SESSION['company_id'];

// Defense-in-Depth: hard 403 gate — Tier 3 feature flag OR full accounting module required
if (empty(feature_flag($cid, 'cash_flow_statement')) && !module_active('accounting_full')) {
    http_response_code(403);
    die('403 Forbidden: Cash Flow Statement is a Tier 3 feature and is not enabled for your account.');
}

$pdo = get_pdo();
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date   = $_GET['end_date']   ?? date('Y-m-d');
if (!strtotime($start_date)) $start_date = date('Y-m-01');
if (!strtotime($end_date))   $end_date   = date('Y-m-d');

// v13 Step 5: cash = every liquid account — Cash 1000, Main Bank 1010 and all bank / wallet
// accounts 102x. Each flow is the counter-side (Cr − Dr) of a journal entry that touches cash,
// so the sections always add up to the change in the cash & bank balances.
require_once __DIR__ . '/../../includes/bank_engine.php';
$LIQ  = liquid_account_sql('a');
$LIQ2 = liquid_account_sql('a2');
// v14 FIN-M7: direct method, journal by journal.
//   • Opening-balance journals (a new bank / wallet's opening money) are OPENING cash, not a flow.
//   • Inside one journal, the non-cash pair COGS ↔ Inventory (5000 / 5100 / 5110 against 1300) is
//     netted out first, so a cash sale shows Sales — not "COGS paid" and "Inventory received".
//   • The cash actually moved is then allocated to the remaining counter-accounts in proportion.
$OPENING_TYPES = ['bank_opening_balance', 'opening_balance'];
$stmt = $pdo->prepare("
    SELECT l.journal_entry_id, h.reference_type, a.id AS account_id, a.account_code, a.name, a.type,
           ($LIQ) AS is_liquid, SUM(l.credit - l.debit) AS net
      FROM journal_entry_lines l
      JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id AND h.entry_date BETWEEN ? AND ?
      JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
     WHERE l.company_id = ?
       AND l.journal_entry_id IN (SELECT l2.journal_entry_id FROM journal_entry_lines l2
                                    JOIN chart_of_accounts a2 ON a2.id = l2.account_id AND a2.company_id = l2.company_id
                                   WHERE l2.company_id = ? AND $LIQ2)
     GROUP BY l.journal_entry_id, h.reference_type, a.id, a.account_code, a.name, a.type
     ORDER BY l.journal_entry_id
");
$stmt->execute([$start_date, $end_date, $cid, $cid]);
$by_je = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $by_je[(int)$r['journal_entry_id']][] = $r;
}
$flows = [];            // account_id => ['account_code','name','type','net']
$opening_in_period = 0.0;
foreach ($by_je as $lines) {
    $liquid_in = 0.0; $other = [];
    foreach ($lines as $r) {
        if ((int)$r['is_liquid'] === 1) { $liquid_in -= (float)$r['net']; }   // Dr − Cr on cash
        else { $other[$r['account_code']] = $r; }
    }
    if (abs($liquid_in) < 0.00005) continue;                                   // cash ↔ cash transfer: no flow
    if (in_array($lines[0]['reference_type'], $OPENING_TYPES, true)) { $opening_in_period += $liquid_in; continue; }
    // net the non-cash inventory pair out of this journal
    if (isset($other['1300'])) {
        foreach (['5000', '5110', '5100'] as $c) {
            if (!isset($other[$c])) continue;
            $pi = (float)$other['1300']['net']; $pc = (float)$other[$c]['net'];
            if ($pi * $pc < 0) {
                $m = min(abs($pi), abs($pc));
                $other['1300']['net'] = $pi - ($pi > 0 ? $m : -$m);
                $other[$c]['net']     = $pc - ($pc > 0 ? $m : -$m);
            }
            // v14: any remaining same-side cost true-up / rounding in a stock journal is cash spent on stock → Inventory line
            $other['1300']['net'] = (float)$other['1300']['net'] + (float)$other[$c]['net'];
            unset($other[$c]);
        }
    }
    $sum = 0.0;
    foreach ($other as $r) { $sum += (float)$r['net']; }
    $scale = abs($sum) >= 0.00005 ? $liquid_in / $sum : 0.0;                    // proportional allocation
    foreach ($other as $r) {
        $v = (float)$r['net'] * $scale;
        if (abs($v) < 0.00005) continue;
        $k = (int)$r['account_id'];
        $flows[$k] = $flows[$k] ?? ['account_code' => $r['account_code'], 'name' => $r['name'], 'type' => $r['type'], 'net' => 0.0];
        $flows[$k]['net'] += $v;
    }
}
ksort($flows);
usort($flows, fn($a, $b) => strcmp($a['account_code'], $b['account_code']));
$rows = array_values(array_filter($flows, fn($r) => abs($r['net']) >= 0.005));

$operating = []; $investing = []; $financing = [];
$net_operating = 0.0; $net_investing = 0.0; $net_financing = 0.0;
foreach ($rows as $row) {
    $row['net'] = round((float)$row['net'], 2);
    if ($row['type'] === 'Equity') {
        $financing[] = $row; $net_financing += $row['net'];
    } else {
        $operating[] = $row; $net_operating += $row['net'];
    }
}
$net_change = round($net_operating + $net_investing + $net_financing, 2);

// Cash & bank balances (opening / closing) per liquid account
$bal = $pdo->prepare("
    SELECT a.account_code, a.name,
           COALESCE(SUM(CASE WHEN h.entry_date < ? THEN l.debit - l.credit END), 0) AS opening,
           COALESCE(SUM(CASE WHEN h.entry_date <= ? THEN l.debit - l.credit END), 0) AS closing
      FROM chart_of_accounts a
      LEFT JOIN journal_entry_lines l ON l.account_id = a.id AND l.company_id = a.company_id
      LEFT JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
     WHERE a.company_id = ? AND $LIQ
     GROUP BY a.id, a.account_code, a.name
     ORDER BY a.account_code
");
$bal->execute([$start_date, $end_date, $cid]);
$liquid_rows = $bal->fetchAll(PDO::FETCH_ASSOC);
$cash_open  = round(array_sum(array_column($liquid_rows, 'opening')) + $opening_in_period, 2);   // v14: incl. new accounts' opening money
$cash_close = round(array_sum(array_column($liquid_rows, 'closing')), 2);
// 2-dp presentation: any sub-cent residue of the proportional allocation goes to the largest operating line
$resid = round(($cash_close - $cash_open) - $net_change, 2);
if (abs($resid) >= 0.005 && abs($resid) <= 0.05 && $operating) {
    $big = 0;
    foreach ($operating as $k => $r) { if (abs($r['net']) > abs($operating[$big]['net'])) $big = $k; }
    $operating[$big]['net'] = round($operating[$big]['net'] + $resid, 2);
    $net_operating += $resid;
    $net_change = round($net_operating + $net_investing + $net_financing, 2);
}

$page_title = 'Cash Flow Statement';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Cash Flow Statement', date('d-M-Y', strtotime($start_date)) . ' to ' . date('d-M-Y', strtotime($end_date))); // v13.6 P3-5 print letterhead
echo books_start_banner((int)$cid, (string)$start_date);   // v14 Phase G
?>

<div class="container-fluid py-4">
    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-4">
        <h1 class="h3 text-gray-800 mb-0">Cash Flow Statement</h1>
        <span class="badge bg-warning text-dark"><i class="bi bi-stars me-1"></i>Tier 3 Feature</span>
    </div>

    <!-- Date Range Filter -->
    <div class="card shadow mb-4">
        <div class="card-body">
            <form method="GET" action="cash_flow.php" class="no-print row gx-3 gy-2 align-items-center">
                <div class="col-sm-4 col-md-3">
                    <label class="form-label mb-0 small">Start Date</label>
                    <input type="date" name="start_date" class="form-control" value="<?= htmlspecialchars($start_date) ?>" required>
                </div>
                <div class="col-sm-4 col-md-3">
                    <label class="form-label mb-0 small">End Date</label>
                    <input type="date" name="end_date" class="form-control" value="<?= htmlspecialchars($end_date) ?>" required>
                </div>
                <div class="col-auto align-self-end">
                    <button type="submit" class="btn btn-primary">Generate Report</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-body">

            <!-- Operating Activities -->
            <h5 class="text-primary mt-2">Operating Activities</h5>
            <table class="table table-sm table-borderless mb-3">
                <tbody>
                    <?php foreach ($operating as $r): ?>
                    <tr>
                        <td style="padding-left:16px;">[<?= htmlspecialchars($r['account_code']) ?>] <?= htmlspecialchars($r['name']) ?></td>
                        <td class="text-end" style="width:25%;">
                            <span class="<?= $r['net'] >= 0 ? 'text-success' : 'text-danger' ?>">
                                <?= number_format($r['net'], 2) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="border-top fw-bold">
                        <td class="text-end">Net from Operating</td>
                        <td class="text-end <?= $net_operating >= 0 ? 'text-success' : 'text-danger' ?>"><?= number_format($net_operating, 2) ?></td>
                    </tr>
                </tbody>
            </table>

            <!-- Investing Activities (scaffold placeholder) -->
            <h5 class="text-primary mt-4">Investing Activities</h5>
            <div class="alert alert-secondary text-muted small py-2">
                <i class="bi bi-info-circle me-1"></i> No investing activity accounts configured. Add fixed asset accounts (15xx) to populate this section.
            </div>

            <!-- Financing Activities -->
            <h5 class="text-primary mt-4">Financing Activities</h5>
            <table class="table table-sm table-borderless mb-3">
                <tbody>
                    <?php foreach ($financing as $r): ?>
                    <tr>
                        <td style="padding-left:16px;">[<?= htmlspecialchars($r['account_code']) ?>] <?= htmlspecialchars($r['name']) ?></td>
                        <td class="text-end" style="width:25%;">
                            <span class="<?= $r['net'] >= 0 ? 'text-success' : 'text-danger' ?>">
                                <?= number_format($r['net'], 2) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; if (empty($financing)): ?>
                    <tr><td colspan="2" class="text-center text-muted small">No financing activity in this period.</td></tr>
                    <?php endif; ?>
                    <tr class="border-top fw-bold">
                        <td class="text-end">Net from Financing</td>
                        <td class="text-end <?= $net_financing >= 0 ? 'text-success' : 'text-danger' ?>"><?= number_format($net_financing, 2) ?></td>
                    </tr>
                </tbody>
            </table>

            <!-- v13: cash & bank balances (1000, 1010, 102x) -->
            <h5 class="text-primary mt-4">Cash &amp; Bank Balances</h5>
            <table class="table table-sm table-borderless mb-3" id="cashBalances">
                <thead><tr class="small text-muted"><th>Account</th><th class="text-end">Opening</th><th class="text-end">Closing</th></tr></thead>
                <tbody>
                    <?php foreach ($liquid_rows as $r): ?>
                    <tr><td style="padding-left:16px;">[<?= htmlspecialchars($r['account_code']) ?>] <?= htmlspecialchars($r['name']) ?></td>
                        <td class="text-end"><?= number_format((float)$r['opening'], 2) ?></td><td class="text-end"><?= number_format((float)$r['closing'], 2) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (abs($opening_in_period) >= 0.005): /* v14 FIN-M7 */ ?>
                    <tr class="small text-muted"><td style="padding-left:16px;">Opening balances of accounts added in this period</td>
                        <td class="text-end"><?= number_format($opening_in_period, 2) ?></td><td class="text-end">—</td></tr>
                    <?php endif; ?>
                    <tr class="border-top fw-bold"><td class="text-end">Total cash &amp; bank</td><td class="text-end" id="cashOpen"><?= number_format($cash_open, 2) ?></td><td class="text-end" id="cashClose"><?= number_format($cash_close, 2) ?></td></tr>
                </tbody>
            </table>

            <!-- Net Change -->
            <div class="alert <?= $net_change >= 0 ? 'alert-success' : 'alert-danger' ?> d-flex justify-content-between fw-bold fs-5 mb-0">
                <span>Net Change in Cash</span>
                <span id="netChange"><?= number_format($net_change, 2) ?></span>
            </div>

        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
