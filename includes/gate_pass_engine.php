<?php
/**
 * includes/gate_pass_engine.php — v13.7 Stage B / B1: manual, invoice-backed delivery gate passes.
 *
 * A gate pass is an OPERATIONAL dispatch document. It posts ZERO journal entries and ZERO stock_ledger rows,
 * and never changes invoices.delivery_status — the invoice already moved the stock and the GL.
 *
 * Lock order (deadlock-free, shared with returns_engine.php / invoice_void_helper.php / manifests / warehouses):
 *   invoices (ORDER BY id ASC FOR UPDATE)  →  warehouses (FOR UPDATE)  →  gate_passes / sequence rows.
 * One open pass per invoice is enforced twice: under the invoice row locks, and by the unique key
 * uq_gpi_active_inv (invoice_id, active_lock) — active_lock is 1 while the pass is issued / dispatched and
 * NULL once it is delivered or cancelled. A delivered pass still blocks re-passing and voiding the invoice.
 */
declare(strict_types=1);

require_once __DIR__ . '/accounting_engine.php';   // assert_not_future()

const GP_OPEN_STATUSES   = ['issued', 'dispatched'];
const GP_LIVE_STATUSES   = ['issued', 'dispatched', 'delivered'];
const GP_MAX_INVOICES    = 200;

/** Positive unique invoice ids, ascending (the lock order), capped. */
function gp_clean_ids(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
    sort($ids, SORT_NUMERIC);
    return array_slice($ids, 0, GP_MAX_INVOICES);
}

/**
 * The gate pass (if any) that makes an invoice unavailable. $statuses defaults to live passes.
 * With $lock the rows are read LOCK IN SHARE MODE — call only AFTER the invoice row is locked (lock order).
 * Returns ['id','gp_number','status','active_lock'] or null.
 */
function gate_pass_for_invoice(PDO $pdo, int $cid, int $invoice_id, array $statuses = GP_LIVE_STATUSES, bool $lock = false): ?array
{
    $ph = implode(',', array_fill(0, count($statuses), '?'));
    $st = $pdo->prepare(
        "SELECT gp.id, gp.gp_number, gp.status, gpi.active_lock
           FROM gate_pass_items gpi
           JOIN gate_passes gp ON gp.id = gpi.gate_pass_id AND gp.company_id = gpi.company_id
          WHERE gpi.company_id = ? AND gpi.invoice_id = ? AND gp.status IN ($ph)
          ORDER BY gp.id DESC LIMIT 1" . ($lock ? ' LOCK IN SHARE MODE' : '')
    );
    $st->execute(array_merge([$cid, $invoice_id], $statuses));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Friendly refusal for voiding / editing an invoice that is on a live pass. */
function gate_pass_void_message(array $gp): string
{
    return $gp['status'] === 'delivered'
        ? 'Invoice was delivered on gate pass ' . $gp['gp_number'] . ' and can no longer be voided. Post a Sales Return instead.'
        : 'Invoice is on gate pass ' . $gp['gp_number'] . ' (' . $gp['status'] . '). Cancel the gate pass first, then void the invoice.';
}

/** True when the gate_passes tables exist (remediation_v20 applied) — guards stay inert on older schemas. */
function gate_pass_schema_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gate_pass_items'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Invoices that can go on a new pass for $warehouse_id: posted (not draft / void), no live pass,
 * not on a Tier 3 manifest, inside the booker's scope. Read-only (listing).
 */
function gate_pass_eligible_invoices(PDO $pdo, int $cid, int $warehouse_id, int $limit = 300): array
{
    $bk = booker_scope_sql('i', $cid);
    $st = $pdo->prepare(
        "SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.status, i.delivery_status,
                COALESCE(c.name, 'Walk-in Customer') AS customer_name,
                (SELECT COALESCE(SUM(ii.qty + ii.bonus_qty), 0) FROM invoice_items ii WHERE ii.invoice_id = i.id) AS base_units
           FROM invoices i
           LEFT JOIN customers c ON c.id = i.customer_id AND c.company_id = i.company_id
          WHERE i.company_id = ? AND i.warehouse_id = ? AND i.status NOT IN ('draft', 'void')
            AND NOT EXISTS (SELECT 1 FROM gate_pass_items gpi JOIN gate_passes gp ON gp.id = gpi.gate_pass_id AND gp.company_id = gpi.company_id
                             WHERE gpi.company_id = i.company_id AND gpi.invoice_id = i.id AND gp.status IN ('issued','dispatched','delivered'))
            AND NOT EXISTS (SELECT 1 FROM manifest_items mi WHERE mi.invoice_id = i.id AND mi.delivery_status <> 'failed')"
        . $bk['sql'] . ' ORDER BY i.invoice_date DESC, i.id DESC LIMIT ' . max(1, min(1000, $limit))
    );
    $st->execute(array_merge([$cid, $warehouse_id], $bk['params']));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** The warehouse a pass may use: the posted one when warehouse_multi is ON, else the active default. */
function gate_pass_resolve_warehouse(PDO $pdo, int $cid, int $posted_wh): int
{
    if (!empty(feature_flag($cid, 'warehouse_multi'))) {
        return $posted_wh;
    }
    $d = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1');
    $d->execute([$cid]);
    return (int)$d->fetchColumn();
}

/**
 * Create a gate pass. Must run inside the caller's transaction, after form_nonce_claim().
 * $in: warehouse_id, gp_date, invoice_ids[], driver_name, vehicle_no, receiver_name, notes, vehicle_id, driver_id.
 * Returns ['id' => int, 'gp_number' => string].
 */
function gate_pass_create(PDO $pdo, int $cid, int $uid, array $in): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('gate_pass_create() must run inside a transaction.');
    }
    $gp_date = trim((string)($in['gp_date'] ?? ''));
    if (!is_valid_calendar_date($gp_date)) {
        throw new RuntimeException('Enter a valid gate pass date.');
    }
    assert_not_future($gp_date);
    $ids = gp_clean_ids((array)($in['invoice_ids'] ?? []));
    if (!$ids) {
        throw new RuntimeException('Select at least one invoice.');
    }
    $warehouse_id = gate_pass_resolve_warehouse($pdo, $cid, (int)($in['warehouse_id'] ?? 0));
    if ($warehouse_id <= 0) {
        throw new RuntimeException('Choose the dispatching warehouse.');
    }

    // 1. invoices FIRST, ascending id
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $li = $pdo->prepare("SELECT id, invoice_number, warehouse_id, status, invoice_date
                           FROM invoices WHERE company_id = ? AND id IN ($ph) ORDER BY id ASC FOR UPDATE");
    $li->execute(array_merge([$cid], $ids));
    $invoices = $li->fetchAll(PDO::FETCH_ASSOC);
    if (count($invoices) !== count($ids)) {
        throw new RuntimeException('One or more invoices were not found.');
    }
    // 2. warehouse
    $wh = $pdo->prepare('SELECT id, name FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1 FOR UPDATE');
    $wh->execute([$warehouse_id, $cid]);
    $whRow = $wh->fetch(PDO::FETCH_ASSOC);
    if (!$whRow) {
        throw new RuntimeException('The selected warehouse is not active.');
    }
    // 3. re-verify every invoice under the locks
    $bk = booker_scope_sql('i', $cid);
    if ($bk['sql'] !== '') {
        $sc = $pdo->prepare("SELECT COUNT(*) FROM invoices i WHERE i.company_id = ? AND i.id IN ($ph)" . $bk['sql']);
        $sc->execute(array_merge([$cid], $ids, $bk['params']));
        if ((int)$sc->fetchColumn() !== count($ids)) {
            throw new RuntimeException('One or more invoices are outside your assigned area.');
        }
    }
    $maxDate = '';
    foreach ($invoices as $inv) {
        $no = (string)$inv['invoice_number'];
        if (in_array($inv['status'], ['draft', 'void'], true)) {
            throw new RuntimeException("Invoice {$no} is {$inv['status']} and cannot go on a gate pass.");
        }
        if ((int)$inv['warehouse_id'] !== $warehouse_id) {
            throw new RuntimeException("Invoice {$no} belongs to another warehouse.");
        }
        if ((string)$inv['invoice_date'] > $gp_date) {
            throw new RuntimeException("The gate pass date cannot be before invoice {$no} (" . date('d-M-Y', strtotime((string)$inv['invoice_date'])) . ').');
        }
        $maxDate = max($maxDate, (string)$inv['invoice_date']);
        $have = gate_pass_for_invoice($pdo, $cid, (int)$inv['id'], GP_LIVE_STATUSES, true);
        if ($have) {
            throw new RuntimeException("Invoice {$no} is already on gate pass {$have['gp_number']} ({$have['status']}).");
        }
        $mf = $pdo->prepare("SELECT COUNT(*) FROM manifest_items WHERE invoice_id = ? AND delivery_status <> 'failed'");
        $mf->execute([(int)$inv['id']]);
        if ((int)$mf->fetchColumn() > 0) {
            throw new RuntimeException("Invoice {$no} is on a delivery manifest (fleet) and cannot also go on a gate pass.");
        }
    }

    // 4. optional fleet pickers (only when the fleet module is ON; otherwise forced NULL)
    $vehicle_id = null;
    $driver_id  = null;
    $vehicle_no = mb_substr(trim((string)($in['vehicle_no'] ?? '')), 0, 60);
    $driver_nm  = mb_substr(trim((string)($in['driver_name'] ?? '')), 0, 120);
    if (company_module_active($cid, 'fleet')) {
        if ((int)($in['vehicle_id'] ?? 0) > 0) {
            $v = $pdo->prepare('SELECT id, registration_no FROM vehicles WHERE id = ? AND company_id = ? AND active = 1');
            $v->execute([(int)$in['vehicle_id'], $cid]);
            $vr = $v->fetch(PDO::FETCH_ASSOC);
            if (!$vr) {
                throw new RuntimeException('The selected vehicle is not available.');
            }
            $vehicle_id = (int)$vr['id'];
            $vehicle_no = $vehicle_no !== '' ? $vehicle_no : (string)$vr['registration_no'];
        }
        if ((int)($in['driver_id'] ?? 0) > 0) {
            $d = $pdo->prepare('SELECT id, name FROM drivers WHERE id = ? AND company_id = ? AND active = 1');
            $d->execute([(int)$in['driver_id'], $cid]);
            $dr = $d->fetch(PDO::FETCH_ASSOC);
            if (!$dr) {
                throw new RuntimeException('The selected driver is not available.');
            }
            $driver_id = (int)$dr['id'];
            $driver_nm = $driver_nm !== '' ? $driver_nm : (string)$dr['name'];
        }
    }

    // 5. atomic number GP-YYYYMM-0001 (sequence row seeded first so two first-of-month passes never deadlock)
    $ym = date('Ym');
    $pdo->prepare("INSERT IGNORE INTO document_sequences (company_id, doc_type, prefix, last_number, pad_length) VALUES (?, ?, ?, 0, 4)")
        ->execute([$cid, 'gate_pass_' . $ym, 'GP-' . $ym . '-']);
    $gp_number = next_document_number($pdo, $cid, 'gate_pass_' . $ym, 'GP-' . $ym . '-', 4);

    $pdo->prepare('INSERT INTO gate_passes (company_id, warehouse_id, gp_number, gp_date, status, driver_name, vehicle_no, receiver_name,
                                            vehicle_id, driver_id, notes, created_by)
                   VALUES (?, ?, ?, ?, \'issued\', ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$cid, $warehouse_id, $gp_number, $gp_date, $driver_nm !== '' ? $driver_nm : null, $vehicle_no !== '' ? $vehicle_no : null,
                   ($r = mb_substr(trim((string)($in['receiver_name'] ?? '')), 0, 120)) !== '' ? $r : null,
                   $vehicle_id, $driver_id, ($n = trim((string)($in['notes'] ?? ''))) !== '' ? mb_substr($n, 0, 2000) : null, $uid]);
    $gp_id = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO gate_pass_items (company_id, gate_pass_id, invoice_id, active_lock) VALUES (?, ?, ?, 1)');
    foreach ($ids as $iid) {
        $ins->execute([$cid, $gp_id, $iid]);
    }
    audit_event($pdo, $cid, $uid, 'gate_pass_created', 'gate_pass', $gp_id, null, [
        'gp_number' => $gp_number, 'gp_date' => $gp_date, 'warehouse_id' => $warehouse_id,
        'invoice_ids' => $ids, 'vehicle_id' => $vehicle_id, 'driver_id' => $driver_id,
    ]);
    return ['id' => $gp_id, 'gp_number' => $gp_number];
}

/**
 * dispatch (issued → dispatched) · deliver (issued|dispatched → delivered) · cancel (issued|dispatched → cancelled).
 * Must run inside the caller's transaction, after form_nonce_claim(). Never touches invoices, stock or journals.
 */
function gate_pass_transition(PDO $pdo, int $cid, int $uid, int $gp_id, string $action, string $reason = ''): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('gate_pass_transition() must run inside a transaction.');
    }
    $rules = ['dispatch' => [['issued'], 'dispatched'], 'deliver' => [['issued', 'dispatched'], 'delivered'], 'cancel' => [['issued', 'dispatched'], 'cancelled']];
    if (!isset($rules[$action])) {
        throw new RuntimeException('Unknown gate pass action.');
    }
    [$from, $to] = $rules[$action];
    $reason = mb_substr(trim($reason), 0, 255);
    if ($action === 'cancel' && $reason === '') {
        throw new RuntimeException('Enter a reason for cancelling the gate pass.');
    }
    // invoice ids first (plain read), then lock invoices FIRST, then the gate pass
    $q = $pdo->prepare('SELECT invoice_id FROM gate_pass_items WHERE gate_pass_id = ? AND company_id = ? ORDER BY invoice_id');
    $q->execute([$gp_id, $cid]);
    $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("SELECT id FROM invoices WHERE company_id = ? AND id IN ($ph) ORDER BY id ASC FOR UPDATE")->execute(array_merge([$cid], $ids));
    }
    $g = $pdo->prepare('SELECT id, gp_number, status FROM gate_passes WHERE id = ? AND company_id = ? FOR UPDATE');
    $g->execute([$gp_id, $cid]);
    $gp = $g->fetch(PDO::FETCH_ASSOC);
    if (!$gp) {
        throw new RuntimeException('Gate pass not found.');
    }
    if (!in_array($gp['status'], $from, true)) {
        throw new RuntimeException('Gate pass ' . $gp['gp_number'] . ' is ' . $gp['status'] . ' — it cannot be ' . ($to === 'dispatched' ? 'dispatched' : ($to === 'delivered' ? 'marked delivered' : 'cancelled')) . '.');
    }
    if ($to === 'dispatched') {
        $pdo->prepare("UPDATE gate_passes SET status = 'dispatched', dispatched_by = ?, dispatched_at = NOW() WHERE id = ? AND company_id = ?")
            ->execute([$uid, $gp_id, $cid]);
    } elseif ($to === 'delivered') {
        $pdo->prepare("UPDATE gate_passes SET status = 'delivered', delivered_by = ?, delivered_at = NOW() WHERE id = ? AND company_id = ?")
            ->execute([$uid, $gp_id, $cid]);
        $pdo->prepare('UPDATE gate_pass_items SET active_lock = NULL WHERE gate_pass_id = ? AND company_id = ?')->execute([$gp_id, $cid]);
    } else {
        $pdo->prepare("UPDATE gate_passes SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ? WHERE id = ? AND company_id = ?")
            ->execute([$uid, $reason, $gp_id, $cid]);
        $pdo->prepare('UPDATE gate_pass_items SET active_lock = NULL WHERE gate_pass_id = ? AND company_id = ?')->execute([$gp_id, $cid]);
    }
    audit_event($pdo, $cid, $uid, 'gate_pass_' . $action, 'gate_pass', $gp_id,
        ['status' => $gp['status']], ['status' => $to] + ($reason !== '' ? ['cancel_reason' => $reason] : []));
    return ['gp_number' => (string)$gp['gp_number'], 'status' => $to];
}

/**
 * Every invoice line on a pass (base units) with invoice, customer, salesman and category context —
 * the print modes aggregate these rows in PHP.
 */
function gate_pass_lines(PDO $pdo, int $cid, int $gp_id): array
{
    $st = $pdo->prepare(
        "SELECT i.id AS invoice_id, i.invoice_number, i.invoice_date, COALESCE(c.name, 'Walk-in Customer') AS customer_name,
                COALESCE(u.name, '') AS salesman, ii.product_id, COALESCE(p.name, ii.description) AS product_name, p.sku,
                COALESCE(cat.name, 'Uncategorised') AS category_name, ii.qty, ii.bonus_qty, bu.name AS base_uom
           FROM gate_pass_items gpi
           JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id
           JOIN invoice_items ii ON ii.invoice_id = i.id
           LEFT JOIN products p ON p.id = ii.product_id AND p.company_id = i.company_id
           LEFT JOIN categories cat ON cat.id = p.category_id AND cat.company_id = i.company_id
           LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
           LEFT JOIN customers c ON c.id = i.customer_id AND c.company_id = i.company_id
           LEFT JOIN users u ON u.id = i.created_by
          WHERE gpi.gate_pass_id = ? AND gpi.company_id = ?
          ORDER BY i.id, ii.id"
    );
    $st->execute([$gp_id, $cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Largest pack conversion per product: [product_id => ['factor' => float, 'name' => string]]. */
function gate_pass_pack_map(PDO $pdo, int $cid, array $product_ids): array
{
    $product_ids = array_values(array_unique(array_filter(array_map('intval', $product_ids))));
    if (!$product_ids || empty(feature_flag($cid, 'packaging_uom'))) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($product_ids), '?'));
    $st = $pdo->prepare("SELECT c.product_id, c.factor, u.name FROM product_uom_conversions c
                           JOIN units_of_measure u ON u.id = c.to_uom_id
                          WHERE c.company_id = ? AND c.product_id IN ($ph) AND c.factor > 1
                          ORDER BY c.product_id, c.factor DESC, c.id DESC");
    $st->execute(array_merge([$cid], $product_ids));
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!isset($map[(int)$r['product_id']])) {
            $map[(int)$r['product_id']] = ['factor' => (float)$r['factor'], 'name' => (string)$r['name']];
        }
    }
    return $map;
}

/** "3 Box + 5" style split of a base quantity; plain number when no pack applies. */
function gate_pass_split(float $base, ?array $pack): string
{
    $fmt = fn(float $v) => rtrim(rtrim(number_format($v, 4, '.', ','), '0'), '.');
    if (!$pack || $pack['factor'] <= 1 || $base <= 0) {
        return $fmt($base);
    }
    $packs = floor(($base + 1e-9) / $pack['factor']);
    $loose = round($base - $packs * $pack['factor'], 4);
    if ($packs <= 0) {
        return $fmt($loose);
    }
    return $fmt($packs) . ' ' . $pack['name'] . ($loose > 0.0001 ? ' + ' . $fmt($loose) : '');
}
