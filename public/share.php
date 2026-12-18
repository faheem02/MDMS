<?php
declare(strict_types=1);
/**
 * public/share.php — v12 SAL-06: signed, read-only public view (no login) for WhatsApp sharing.
 *   ?type=invoice&id=<invoice_id>&cid=<company_id>&sig=<hmac>
 *   ?type=statement&id=<customer_id>&cid=<company_id>&sig=<hmac>
 * Tampered / unsigned links → 403. Exposes customer-facing figures only (no costs, no internal ids).
 * Works only while the company has whatsapp_share ON (switching it off revokes every link).
 */
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/settings_helpers.php';
require_once __DIR__ . '/../includes/share_helpers.php';
require_once __DIR__ . '/../includes/ledger_reports.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$type = (string)($_GET['type'] ?? '');
$id   = (int)($_GET['id'] ?? 0);
$cid  = (int)($_GET['cid'] ?? 0);
$sig  = (string)($_GET['sig'] ?? '');

function share_deny(): never
{
    http_response_code(403);
    exit('<!doctype html><meta charset="utf-8"><title>Link not valid</title><p style="font-family:sans-serif;padding:2rem">This link is not valid or has been revoked.</p>');
}

if (!in_array($type, ['invoice', 'statement'], true) || !share_verify($type, $id, $cid, $sig)) {
    share_deny();
}
$pdo = get_pdo();
$co = $pdo->prepare('SELECT id, name, phone, address, currency, is_active FROM companies WHERE id = ?');
$co->execute([$cid]);
$company = $co->fetch(PDO::FETCH_ASSOC);
if (!$company || !(int)$company['is_active'] || !feature_flag($cid, 'whatsapp_share')) {
    share_deny();
}
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$cur = $company['currency'] ?: 'PKR';
$money = fn($v) => $cur . ' ' . number_format((float)$v, 2);
$tagline = (string)feature_value($cid, 'receipt_header_label', '');

if ($type === 'invoice') {
    $st = $pdo->prepare("SELECT i.invoice_number, i.invoice_date, i.due_date, i.status, i.subtotal, i.discount_amount, i.tax_amount,
                                i.total_amount, i.wht_amount, i.amount_paid, i.balance_due, i.payment_mode, COALESCE(c.name, 'Walk-in Customer') AS customer
                           FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id AND c.company_id = i.company_id
                          WHERE i.id = ? AND i.company_id = ?");
    $st->execute([$id, $cid]);
    $doc = $st->fetch(PDO::FETCH_ASSOC) ?: share_deny();
    $li = $pdo->prepare('SELECT COALESCE(p.name, ii.description) AS name, ii.qty, ii.bonus_qty, ii.unit_price, ii.line_total
                           FROM invoice_items ii LEFT JOIN products p ON p.id = ii.product_id AND p.company_id = ?
                          WHERE ii.invoice_id = ? ORDER BY ii.id');
    $li->execute([$cid, $id]);
    $lines = $li->fetchAll(PDO::FETCH_ASSOC);
    $title = 'Invoice ' . $doc['invoice_number'];
} else {
    $st = $pdo->prepare('SELECT id, name, balance FROM customers WHERE id = ? AND company_id = ?');
    $st->execute([$id, $cid]);
    $doc = $st->fetch(PDO::FETCH_ASSOC) ?: share_deny();
    $all = party_gl_lines($pdo, $cid, 'customer', $id, date('Y-m-d'));
    $run = 0.0;
    foreach ($all as &$r) {
        $run = round($run + (float)$r['amount'], 2);
        $r['running'] = $run;
    }
    unset($r);
    $lines = array_slice($all, -5);
    $title = 'Account statement — ' . $doc['name'];
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $h($title) ?> · <?= $h($company['name']) ?></title>
<style>
 body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f3f5f8;color:#1c2430;margin:0;padding:16px}
 .doc{max-width:640px;margin:0 auto;background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.07);padding:20px}
 h1{font-size:1.15rem;margin:0}.muted{color:#6b7684;font-size:.85rem}
 table{width:100%;border-collapse:collapse;margin-top:14px;font-size:.9rem}th,td{padding:7px 6px;border-bottom:1px solid #eceff3;text-align:left}
 th{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:#6b7684}.r{text-align:right}
 .tot td{border:0;padding:3px 6px}.big{font-size:1.1rem;font-weight:700}.due{color:#b42318}.ok{color:#067647}
 .badge{display:inline-block;padding:2px 8px;border-radius:999px;background:#eef2f7;font-size:.75rem}
</style></head><body><div class="doc">
<h1><?= $h($company['name']) ?></h1>
<?php if ($tagline !== ''): ?><div class="muted"><?= $h($tagline) ?></div><?php endif; ?>
<div class="muted"><?= $h(trim(($company['address'] ?? '') . ' ' . ($company['phone'] ?? ''))) ?></div>
<hr style="border:0;border-top:1px solid #eceff3;margin:14px 0">
<?php if ($type === 'invoice'): ?>
  <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
    <div><strong><?= $h($title) ?></strong><div class="muted"><?= $h(date('d M Y', strtotime((string)$doc['invoice_date']))) ?> · <?= $h($doc['customer']) ?></div></div>
    <div><span class="badge"><?= $h(ucfirst((string)($doc['payment_mode'] ?: $doc['status']))) ?></span></div>
  </div>
  <table><thead><tr><th>Item</th><th class="r">Qty</th><th class="r">Price</th><th class="r">Amount</th></tr></thead><tbody>
  <?php foreach ($lines as $l): ?>
    <tr><td><?= $h($l['name']) ?><?= (float)$l['bonus_qty'] > 0 ? ' <span class="muted">(+' . $h((float)$l['bonus_qty']) . ' free)</span>' : '' ?></td>
        <td class="r"><?= $h(rtrim(rtrim(number_format((float)$l['qty'], 4, '.', ''), '0'), '.')) ?></td>
        <td class="r"><?= number_format((float)$l['unit_price'], 2) ?></td><td class="r"><?= number_format((float)$l['line_total'], 2) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <table class="tot">
    <?php if ((float)$doc['discount_amount'] > 0): ?><tr><td>Discount</td><td class="r">- <?= $money($doc['discount_amount']) ?></td></tr><?php endif; ?>
    <?php if ((float)$doc['tax_amount'] > 0): ?><tr><td>Tax</td><td class="r"><?= $money($doc['tax_amount']) ?></td></tr><?php endif; ?>
    <tr class="big"><td>Total</td><td class="r"><?= $money($doc['total_amount']) ?></td></tr>
    <tr><td>Amount received</td><td class="r"><?= $money($doc['amount_paid']) ?></td></tr>
    <tr class="big <?= (float)$doc['balance_due'] > 0 ? 'due' : 'ok' ?>"><td>Balance due</td><td class="r"><?= $money($doc['balance_due']) ?></td></tr>
  </table>
<?php else: ?>
  <strong><?= $h($doc['name']) ?></strong>
  <div class="big <?= (float)$doc['balance'] > 0 ? 'due' : 'ok' ?>" style="margin-top:6px">Balance: <?= $money($doc['balance']) ?></div>
  <table><thead><tr><th>Date</th><th>Details</th><th class="r">Amount</th><th class="r">Balance</th></tr></thead><tbody>
  <?php foreach ($lines as $l): ?>
    <tr><td><?= $h(date('d M Y', strtotime((string)$l['entry_date']))) ?></td><td><?= $h(reference_label((string)$l['reference_type'], $l['reference_id'])) ?></td>
        <td class="r"><?= number_format((float)$l['amount'], 2) ?></td><td class="r"><?= number_format((float)$l['running'], 2) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$lines): ?><tr><td colspan="4" class="muted">No entries yet.</td></tr><?php endif; ?>
  </tbody></table>
  <p class="muted">Last <?= count($lines) ?> entries. Balance as of <?= $h(date('d M Y')) ?>.</p>
<?php endif; ?>
<p class="muted" style="margin-top:16px"><?= $h((string)feature_value($cid, 'receipt_footer_label', 'Thank you for your business!')) ?></p>
</div></body></html>
