<?php
/**
 * includes/invoice_print_render.php — v13.7 B1: the invoice print sheet, shared by
 * modules/sales/invoice_print.php (one invoice) and modules/inventory/gate_pass_print.php?mode=bulk_invoices
 * (every invoice on a gate pass, one sheet per page). Read-only; honours booker scope, receipt_header_label /
 * receipt_footer_label, and the same column rules as before (flags ON, or the document carries the value).
 */

if (!function_exists('invoice_print_formats')) {
    /** Enabled print formats (Super Admin presets) in display order. */
    function invoice_print_formats(int $cid): array
    {
        return array_filter([
            'a4'      => feature_flag($cid, 'print_format_a4') ? 'A4' : null,
            'a5'      => feature_flag($cid, 'print_format_a5') ? 'A5' : null,
            'thermal' => feature_flag($cid, 'print_format_thermal') ? '80mm Thermal' : null,
        ]);
    }
}

if (!function_exists('invoice_print_css')) {
    /** The <style> body for a print format (screen preview + @media print + @page). */
    function invoice_print_css(string $format): string
    {
        ob_start(); ?>

:root{--ink:#16202c;--muted:#5f6b7a;--line:#dfe4ea;--accent:#1f3a5f;--paid:#067647;--due:#b42318}
*{box-sizing:border-box}
body{margin:0;background:#e9edf2;color:var(--ink);font-family:"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
.toolbar{position:sticky;top:0;z-index:5;display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:10px 16px;background:#1f3a5f;color:#fff}
.toolbar a,.toolbar button{font:inherit;font-size:.85rem;border:1px solid rgba(255,255,255,.35);background:transparent;color:#fff;padding:6px 12px;border-radius:6px;text-decoration:none;cursor:pointer}
.toolbar .on{background:#fff;color:#1f3a5f;font-weight:600}
.toolbar .sp{flex:1}
.sheet{background:#fff;margin:18px auto;box-shadow:0 4px 18px rgba(0,0,0,.12)}
table{width:100%;border-collapse:collapse}
.num{text-align:right;font-variant-numeric:tabular-nums}
.badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.72rem;font-weight:700;letter-spacing:.06em;border:1.5px solid currentColor}
.badge.paid{color:var(--paid)}.badge.due{color:var(--due)}.badge.void{color:#777}
/* ── A4 ───────────────────────────── */
[data-format=a4] .sheet{width:210mm;min-height:297mm;padding:16mm 15mm}
[data-format=a5] .sheet{width:148mm;min-height:210mm;padding:9mm 9mm;font-size:.82rem}
.hdr{display:flex;justify-content:space-between;gap:16px;border-bottom:3px solid var(--accent);padding-bottom:10px}
.co h1{margin:0;font-size:1.55rem;letter-spacing:-.01em;color:var(--accent)}
[data-format=a5] .co h1{font-size:1.15rem}
.co .t{color:var(--muted);font-size:.82rem;margin-top:2px}
.ttl{text-align:right}.ttl h2{margin:0;font-size:1.25rem;letter-spacing:.12em;color:var(--muted)}
[data-format=a5] .ttl h2{font-size:.95rem}
.meta{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:14px 0}
.box{border:1px solid var(--line);border-radius:6px;padding:8px 10px}
.box .l{font-size:.68rem;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)}
.box .v{font-weight:600}
.items th{background:#f2f5f9;font-size:.68rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);padding:7px 6px;border-bottom:1.5px solid var(--accent);text-align:left}
.items td{padding:6px;border-bottom:1px solid var(--line);vertical-align:top}
.sub{font-size:.72rem;color:var(--muted)}
.sum{display:flex;justify-content:space-between;gap:16px;margin-top:12px}
.sum table{width:46%}.sum td{padding:4px 6px}
[data-format=a5] .sum table{width:60%}
.sum .grand td{border-top:2px solid var(--accent);font-weight:700;font-size:1.05rem}
.sum .due td{color:var(--due);font-weight:700}
.sig{display:flex;justify-content:space-between;margin-top:40px;gap:24px}
.sig div{flex:1;border-top:1px solid var(--ink);padding-top:4px;font-size:.75rem;color:var(--muted);text-align:center}
.foot{margin-top:18px;text-align:center;color:var(--muted);font-size:.8rem}
/* ── 80mm thermal ─────────────────── */
[data-format=thermal] body{background:#e9edf2}
[data-format=thermal] .sheet{width:80mm;padding:4mm 3mm;font-family:"Courier New",ui-monospace,monospace;font-size:11.5px;color:#000}
.th-c{text-align:center}.th-hr{border:0;border-top:1px dashed #000;margin:5px 0}
.th-row{display:flex;justify-content:space-between;gap:6px}
.th-it{margin:3px 0}.th-it .nm{font-weight:700}
.th-big{font-size:14px;font-weight:700}
/* phones: shrink the paper preview so it fits the screen (print size unchanged) */
@media screen and (max-width:820px){[data-format=a4] .sheet{zoom:.44}[data-format=a5] .sheet{zoom:.62}}
@media print{
  .toolbar{display:none}
  body{background:#fff}
  .sheet{margin:0;box-shadow:none}
  .items th{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
<?php if ($format === 'a4'): ?>@page{size:A4;margin:0}<?php elseif ($format === 'a5'): ?>@page{size:A5;margin:0}<?php else: ?>@page{size:80mm auto;margin:2mm}<?php endif; ?>
<?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('invoice_print_sheet')) {
    /**
     * Render one invoice as a print sheet. Returns ['inv' => row, 'company' => row, 'html' => markup]
     * or null when the invoice is not visible to this tenant / booker.
     */
    function invoice_print_sheet(PDO $pdo, int $cid, int $id, string $format): ?array
    {
        $bk = booker_scope_sql('i', $cid);
        $st = $pdo->prepare("SELECT i.*, COALESCE(c.name, 'Walk-in Customer') AS customer_name, c.phone AS customer_phone,
                                    c.address AS customer_address, u.name AS created_by_name
                               FROM invoices i
                               LEFT JOIN customers c ON c.id = i.customer_id AND c.company_id = i.company_id
                               LEFT JOIN users u ON u.id = i.created_by
                              WHERE i.id = ? AND i.company_id = ?" . $bk['sql'] . ' LIMIT 1');
        $st->execute(array_merge([$id, $cid], $bk['params']));
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            return null;
        }
        $co = $pdo->prepare('SELECT name, phone, email, address, tax_id, currency, logo_path FROM companies WHERE id = ?');
        $co->execute([$cid]);
        $company = $co->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'currency' => 'PKR'];
        $cur = $company['currency'] ?: 'PKR';
        
        $li = $pdo->prepare('SELECT ii.*, COALESCE(p.name, ii.description) AS product_name, p.sku, uom.name AS uom_name
                               FROM invoice_items ii
                               LEFT JOIN products p ON p.id = ii.product_id AND p.company_id = ?
                               LEFT JOIN units_of_measure uom ON uom.id = ii.uom_id AND uom.company_id = ?
                              WHERE ii.invoice_id = ? ORDER BY ii.id');
        $li->execute([$cid, $cid, $id]);
        $lines = $li->fetchAll(PDO::FETCH_ASSOC);
        
        // Columns: flags ON, or the historical document itself carries the value (LAW 2)
        $has = fn(string $k) => array_reduce($lines, fn($c, $l) => $c || (float)($l[$k] ?? 0) > 0, false);
        $show_tax   = tax_ui_enabled($cid) || (float)$inv['tax_amount'] > 0 || (float)$inv['wht_amount'] > 0;
        $show_disc  = discount_ui_enabled($cid) || (float)$inv['discount_amount'] > 0 || $has('standard_discount_percent') || $has('extra_discount_percent');
        $show_bonus = feature_flag($cid, 'manual_bonus_qty') || $has('bonus_qty');
        
        $header_label = (string)feature_value($cid, 'receipt_header_label', '');
        $footer_label = (string)feature_value($cid, 'receipt_footer_label', 'Thank you for your business!');
        $mode = (string)($inv['payment_mode'] ?? '');
        $mode_label = match ($mode) { 'cash' => 'CASH', 'bank' => 'BANK', 'credit' => 'CREDIT', default => (empty($inv['customer_id']) ? 'CASH' : 'CREDIT') };
        $paid_full = (float)$inv['balance_due'] <= 0.0001 && $inv['status'] !== 'void';
        
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $n = fn($v, int $d = 2) => number_format((float)$v, $d);
        $q = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');
        ob_start(); ?>
<?php if ($format === 'thermal'): ?>
<div class="sheet" id="printSheet">
    <div class="th-c th-big"><?= $h($company['name']) ?></div>
    <?php if ($header_label !== ''): ?><div class="th-c"><?= $h($header_label) ?></div><?php endif; ?>
    <?php if (!empty($company['phone'])): ?><div class="th-c">Ph: <?= $h($company['phone']) ?></div><?php endif; ?>
    <hr class="th-hr">
    <div class="th-row"><span><?= $h($inv['invoice_number']) ?></span><span><?= $h(date('d/m/Y', strtotime((string)$inv['invoice_date']))) ?></span></div>
    <div class="th-row"><span><?= $h($inv['customer_name']) ?></span><span>[<?= $h($mode_label) ?>]</span></div>
    <hr class="th-hr">
    <?php foreach ($lines as $l): ?>
    <div class="th-it">
        <div class="nm"><?= $h($l['product_name']) ?></div>
        <div class="th-row"><span><?= $h($q($l['qty'])) ?> x <?= $n($l['unit_price']) ?><?= $show_bonus && (float)$l['bonus_qty'] > 0 ? ' +' . $h($q($l['bonus_qty'])) . ' free' : '' ?></span><span><?= $n($l['line_total']) ?></span></div>
    </div>
    <?php endforeach; ?>
    <hr class="th-hr">
    <?php if ($show_disc && (float)$inv['discount_amount'] > 0): ?><div class="th-row"><span>Discount</span><span>-<?= $n($inv['discount_amount']) ?></span></div><?php endif; ?>
    <?php if ($show_tax && (float)$inv['tax_amount'] > 0): ?><div class="th-row"><span>Tax</span><span><?= $n($inv['tax_amount']) ?></span></div><?php endif; ?>
    <div class="th-row th-big"><span>TOTAL <?= $h($cur) ?></span><span><?= $n($inv['total_amount']) ?></span></div>
    <?php if ($show_tax && (float)$inv['wht_amount'] > 0): ?><div class="th-row"><span>WHT</span><span>-<?= $n($inv['wht_amount']) ?></span></div><?php endif; ?>
    <div class="th-row"><span>Received</span><span><?= $n($inv['amount_paid']) ?></span></div>
    <div class="th-row"><span>Balance</span><span><?= $n($inv['balance_due']) ?></span></div>
    <hr class="th-hr">
    <div class="th-c"><?= $h($footer_label) ?></div>
    <div class="th-c" style="font-size:10px;margin-top:4px"><?= $h(date('d/m/Y H:i')) ?></div>
</div>
<?php else: ?>
<div class="sheet" id="printSheet">
    <div class="hdr">
        <div class="co">
            <h1><?= $h($company['name']) ?></h1>
            <?php if ($header_label !== ''): ?><div class="t"><?= $h($header_label) ?></div><?php endif; ?>
            <div class="t"><?= $h(implode(' · ', array_filter([$company['address'] ?? '', $company['phone'] ?? '', $company['email'] ?? '']))) ?></div>
            <?php if (!empty($company['tax_id'])): ?><div class="t">NTN / Tax ID: <?= $h($company['tax_id']) ?></div><?php endif; ?>
        </div>
        <div class="ttl">
            <h2><?= $show_tax && (float)$inv['tax_amount'] > 0 ? 'TAX INVOICE' : 'INVOICE' ?></h2>
            <div style="margin-top:6px">
                <?php if ($inv['status'] === 'void'): ?><span class="badge void">VOID</span>
                <?php elseif ($paid_full): ?><span class="badge paid">PAID · <?= $h($mode_label) ?></span>
                <?php else: ?><span class="badge due">DUE · <?= $h($mode_label) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="meta">
        <div class="box"><div class="l">Bill to</div><div class="v"><?= $h($inv['customer_name']) ?></div>
            <?php if (!empty($inv['customer_phone'])): ?><div class="sub"><?= $h($inv['customer_phone']) ?></div><?php endif; ?>
            <?php if (!empty($inv['customer_address'])): ?><div class="sub"><?= $h($inv['customer_address']) ?></div><?php endif; ?></div>
        <div class="box"><div class="l">Invoice</div><div class="v"><?= $h($inv['invoice_number']) ?></div>
            <div class="sub">Date: <?= $h(date('d M Y', strtotime((string)$inv['invoice_date']))) ?><?= !empty($inv['due_date']) && !$paid_full ? ' · Due: ' . $h(date('d M Y', strtotime((string)$inv['due_date']))) : '' ?></div></div>
    </div>
    <table class="items">
        <thead><tr>
            <th style="width:4%">#</th><th>Item</th><th class="num">Qty</th>
            <?php if ($show_bonus): ?><th class="num">Bonus</th><?php endif; ?>
            <th class="num">Rate</th>
            <?php if ($show_disc): ?><th class="num">Disc %</th><?php endif; ?>
            <?php if ($show_tax): ?><th class="num">Tax %</th><?php endif; ?>
            <th class="num">Amount</th>
        </tr></thead>
        <tbody>
        <?php foreach ($lines as $i => $l): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= $h($l['product_name']) ?><?php if (!empty($l['sku'])): ?><div class="sub"><?= $h($l['sku']) ?></div><?php endif; ?></td>
                <td class="num"><?= $h($q($l['qty'])) ?> <?= $h($l['uom_name'] ?? '') ?></td>
                <?php if ($show_bonus): ?><td class="num"><?= (float)$l['bonus_qty'] > 0 ? $h($q($l['bonus_qty'])) : '—' ?></td><?php endif; ?>
                <td class="num"><?= $n($l['unit_price']) ?></td>
                <?php if ($show_disc): ?><td class="num"><?= $n((float)$l['standard_discount_percent'] + (float)$l['extra_discount_percent']) ?></td><?php endif; ?>
                <?php if ($show_tax): ?><td class="num"><?= $n((float)$l['gst_percent'] + (float)$l['further_tax_percent']) ?></td><?php endif; ?>
                <td class="num"><?= $n($l['line_total']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="sum">
        <div style="flex:1;font-size:.8rem;color:var(--muted)">
            <?php if (!empty($inv['notes'])): ?><strong>Notes:</strong> <?= nl2br($h($inv['notes'])) ?><?php endif; ?>
        </div>
        <table>
            <tr><td>Subtotal</td><td class="num"><?= $n($inv['subtotal']) ?></td></tr>
            <?php if ($show_disc && (float)$inv['discount_amount'] > 0): ?><tr><td>Discount</td><td class="num">- <?= $n($inv['discount_amount']) ?></td></tr><?php endif; ?>
            <?php if ($show_tax && (float)$inv['tax_amount'] > 0): ?><tr><td>Tax (GST + FT)</td><td class="num"><?= $n($inv['tax_amount']) ?></td></tr><?php endif; ?>
            <tr class="grand"><td>Total (<?= $h($cur) ?>)</td><td class="num"><?= $n($inv['total_amount']) ?></td></tr>
            <?php if ($show_tax && (float)$inv['wht_amount'] > 0): ?><tr><td>WHT deducted</td><td class="num">- <?= $n($inv['wht_amount']) ?></td></tr><?php endif; ?>
            <tr><td>Amount received</td><td class="num"><?= $n($inv['amount_paid']) ?></td></tr>
            <tr class="<?= (float)$inv['balance_due'] > 0 ? 'due' : '' ?>"><td>Balance due</td><td class="num"><?= $n($inv['balance_due']) ?></td></tr>
        </table>
    </div>
    <?php if ($format === 'a4'): ?>
    <div class="sig"><div>Prepared by<?= !empty($inv['created_by_name']) ? ': ' . $h($inv['created_by_name']) : '' ?></div><div>Received by (customer)</div><div>Authorised signature</div></div>
    <?php endif; ?>
    <div class="foot"><?= $h($footer_label) ?></div>
</div>
<?php endif; ?>
<?php
        return ['inv' => $inv, 'company' => $company, 'html' => (string)ob_get_clean()];
    }
}
