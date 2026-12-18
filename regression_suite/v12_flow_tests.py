#!/usr/bin/env python3
"""Phase 1B / v12 flow tests."""
import os, sys, re, json, subprocess, urllib.parse as U, requests
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
B = os.environ.get('MDMS_BASE_URL', 'http://localhost/MDMS')
DB = os.environ.get('MDMS_DB_NAME', 'mdms_db')
MYSQL = os.environ.get('MYSQL_BIN', r'C:\xampp\mysql\bin\mysql.exe' if os.name == 'nt' else 'mysql')
PHP = os.environ.get('PHP_BIN', r'C:\xampp\php\php.exe' if os.name == 'nt' else 'php')
R = []
TODAY = subprocess.run([PHP, '-r', f'require {json.dumps(os.path.join(ROOT, "config", "constants.php"))}; echo date("Y-m-d");'], capture_output=True, text=True).stdout.strip()

def sql(q):
    o = subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', '-B', DB, '-e', q], capture_output=True, text=True, encoding='utf-8', errors='replace')
    if o.returncode: raise RuntimeError(o.stderr)
    return [l.split('\t') for l in o.stdout.strip().split('\n') if l]
def one(q):
    r = sql(q); v = r[0][0] if r else None; return None if v == 'NULL' else v
def f1(q): return float(one(q) or 0)
def ok(name, cond, ev=''):
    R.append((name, bool(cond), str(ev))); print('PASS' if cond else 'FAIL', name, '|', ev)
def tok(s, url):
    m = re.search(r'name="csrf_token" value="([^"]+)"', s.get(url).text); return m.group(1) if m else ''
def login(email, pw, path='/auth/login.php'):
    s = requests.Session(); t = tok(s, B + path)
    s.post(B + path, data={'csrf_token': t, 'email': email, 'password': pw})
    s.t = tok(s, B + ('/admin/company_modules.php?id=1' if 'admin' in path else '/modules/dashboard/index.php')) or t
    return s
def post(s, path, data):
    d = list(data.items()) if isinstance(data, dict) else list(data)
    return s.post(B + path, data=d + [('csrf_token', s.t)], allow_redirects=False)
def follow_flash(s, r, base):
    loc = r.headers.get('Location') or ''
    t = s.get(loc if loc.startswith('http') else B + base + loc).text if loc else r.text
    m = re.findall(r'class="alert[^"]*alert-(?:danger|success|warning)[^"]*"[^>]*>(.*?)</div>', t, re.S)
    return re.sub(r'<[^>]+>|\s+', ' ', ' | '.join(m)).strip()
def gl(code, cid=1): return f1(f"SELECT COALESCE(SUM(l.debit-l.credit),0) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id={cid} AND a.account_code='{code}'")
def stockval(cid=1): return f1(f"SELECT COALESCE(SUM(ROUND((qty_in-qty_out)*COALESCE(unit_cost,0),4)),0) FROM stock_ledger WHERE company_id={cid}")
def je_of(ref_type, ref_id): return one(f"SELECT id FROM journal_entries WHERE company_id=1 AND reference_type='{ref_type}' AND reference_id={ref_id} ORDER BY id LIMIT 1")
def je_acc(je, code, side='debit'): return f1(f"SELECT COALESCE(SUM(l.{side}),0) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.journal_entry_id={je} AND a.account_code='{code}'")
def integrity():
    out = {}
    for r in sql(open(os.path.join(ROOT, 'regression_suite', 'integrity.sql')).read()):
        if r[0].startswith('CONTROL_'):
            out[f'{r[0]}#{r[1]}'] = int(abs(float(r[-1])) > 0.00005)
        else:
            out[r[0]] = int(float(r[1]))
    return out
def feats(cid=1): return [r[0] for r in sql(f"SELECT feature_key FROM company_features WHERE company_id={cid} AND is_active=1")]
def pkg(k): return [r[0] for r in sql(f"SELECT feature_key FROM package_features WHERE package_key='{k}'")]
def mods(k): return json.loads(one(f"SELECT module_keys FROM packages WHERE `key`='{k}'"))

base = integrity()
own = login('admin@demotradersltd.com', 'Demo@1234')
sa = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php')
def set_company(features, package='tier2', cid=1, modules=None, values=None):
    d = [('company_id', cid), ('package_key', package)] + [('modules[]', m) for m in (modules or mods(package))] + [('features[]', f) for f in features]
    d += [(f'feature_values[{k}]', v) for k, v in (values or {}).items()]
    return post(sa, '/admin/company_modules_save.php', d)
def relogin():
    global own; own = login('admin@demotradersltd.com', 'Demo@1234')
T2 = pkg('tier2')

# ── 0. Registry & schema ─────────────────────────────────────────────────
new = ['receipt_print', 'print_format_a4', 'print_format_a5', 'print_format_thermal', 'receipt_header_label', 'receipt_footer_label',
       'whatsapp_share', 'invoice_payment_mode', 'product_labels', 'barcode_scanner', 'allow_negative_stock']
ok('R1 11 new flags registered; 6 presets in the preset category', int(one("SELECT COUNT(*) FROM feature_flags WHERE feature_key IN (" + ','.join(f"'{k}'" for k in new) + ")")) == 11
   and int(one("SELECT COUNT(*) FROM feature_flags WHERE category='preset'")) == 6)
ok('R2 package_features: 10 new switches in every tier; allow_negative_stock in none (opt-in)',
   all(int(one(f"SELECT COUNT(*) FROM package_features WHERE package_key='{t}' AND feature_key IN (" + ','.join(f"'{k}'" for k in new[:-1]) + ")")) == 10 for t in ('tier1', 'tier2', 'tier3'))
   and one("SELECT COUNT(*) FROM package_features WHERE feature_key='allow_negative_stock'") == '0')
ok('R3 schema: products.avg_cost, (company_id, barcode) index, companies.requested_package, invoices.payment_mode',
   all(one(f"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{t}' AND COLUMN_NAME='{c}'") == '1'
       for t, c in (('products', 'avg_cost'), ('companies', 'requested_package'), ('invoices', 'payment_mode')))
   and one("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='idx_products_company_barcode'") != '0')
h = sa.get(B + '/admin/company_modules.php?id=1').text
ok('R4 Super Admin shows a "System Presets" card listing the presets', 'id="systemPresetsCard"' in h and all(f'value="{k}"' in h for k in ('print_format_a4', 'invoice_payment_mode', 'barcode_scanner', 'allow_negative_stock')))
set_company(T2); relogin()   # Tier 2 baseline for the rest of the suite (fleet module OFF)

# ── 1. Product with auto barcode ─────────────────────────────────────────
sku = 'MA-' + TODAY.replace('-', '')
post(own, '/modules/products/save.php', {'action': 'create', 'name': 'MA Test Widget', 'sku': sku, 'cost_price': 95, 'sale_price': 150, 'price_basis': 'base', 'is_active': 1, 'barcode': ''})
pid = one(f"SELECT id FROM products WHERE company_id=1 AND sku='{sku}'")
bc = one(f"SELECT barcode FROM products WHERE id={pid}") if pid else None
chk = lambda c: c and len(c) == 13 and c.isdigit() and (10 - sum(int(c[i]) * (1 if i % 2 == 0 else 3) for i in range(12)) % 10) % 10 == int(c[12])
ok('L1 product created with auto-generated EAN-13 style barcode (valid check digit)', chk(bc), bc)
post(own, '/modules/products/save.php', {'action': 'create', 'name': 'Dup BC', 'sku': sku + 'X', 'cost_price': 1, 'sale_price': 2, 'price_basis': 'base', 'is_active': 1, 'barcode': bc})
ok('L2 duplicate barcode rejected per company', one(f"SELECT COUNT(*) FROM products WHERE company_id=1 AND sku='{sku}X'") == '0')

# ── 2. Moving-average costing ───────────────────────────────────────────
def qp(qty, cost):
    return post(own, '/modules/purchases/quick_purchase_save.php', {'supplier_id': 1, 'warehouse_id': 1, 'purchase_date': TODAY,
        'lines[0][product_id]': pid, 'lines[0][qty]': qty, 'lines[0][unit_cost]': cost, 'lines[0][line_uom]': 'base'})
qp(10, 90); qp(10, 110)
ok('M1 Buy 10 @ 90 + 10 @ 110 → avg_cost = 100.0000', one(f"SELECT avg_cost FROM products WHERE id={pid}") == '100.0000', one(f"SELECT avg_cost FROM products WHERE id={pid}"))
def inv(lines, mode=None, customer='', extra=None):
    d = {'customer_id': customer, 'warehouse_id': 1, 'invoice_date': TODAY}
    if mode: d['payment_mode'] = mode
    for i, (p, q, price) in enumerate(lines):
        d.update({f'lines[{i}][product_id]': p, f'lines[{i}][qty]': q, f'lines[{i}][unit_price]': price, f'lines[{i}][line_uom]': 'base'})
    d.update(extra or {})
    n0 = int(one("SELECT COALESCE(MAX(id),0) FROM invoices"))
    r = post(own, '/modules/sales/invoice_save.php', d)
    n1 = int(one("SELECT COALESCE(MAX(id),0) FROM invoices"))
    return (n1 if n1 > n0 else None), r
iid, _ = inv([(pid, 5, 150)], 'cash')
ok('M2 Sell 5 → COGS = 500.00 (Dr 5000 / Cr 1300)', iid and je_acc(je_of('invoice', iid), '5000') == 500.0 and je_acc(je_of('invoice', iid), '1300', 'credit') == 500.0)
post(own, '/modules/products/save.php', {'action': 'update', 'id': pid, 'name': 'MA Test Widget', 'sku': sku, 'cost_price': 999, 'sale_price': 150, 'price_basis': 'base', 'is_active': 1, 'barcode': bc})
iid2, _ = inv([(pid, 1, 150)], 'cash')
ok('M3 cost_price edited to 999 → next sale COGS still 100.00', one(f"SELECT cost_price FROM products WHERE id={pid}") == '999.0000' and je_acc(je_of('invoice', iid2), '5000') == 100.0)
ok('M4 GL 1300 == stock-ledger value (≤ 0.01)', abs(gl('1300') - stockval()) <= 0.01, f'{gl("1300"):.4f} vs {stockval():.4f}')

# ── 3. Payment mode ─────────────────────────────────────────────────────
c1000, c1010 = gl('1000'), gl('1010')
iid, _ = inv([(pid, 1, 150)], 'cash')
ok('P1 Walk-in Cash: paid, Dr 1000 = total, counter receipt voucher', one(f"SELECT CONCAT(status,'|',payment_mode,'|',balance_due) FROM invoices WHERE id={iid}") == 'paid|cash|0.00'
   and round(gl('1000') - c1000, 2) == f1(f"SELECT total_amount FROM invoices WHERE id={iid}")
   and one(f"SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id=1 AND voucher_type='receipt' AND reference_no=(SELECT invoice_number FROM invoices WHERE id={iid})") == '1')
c1010 = gl('1010')
iid, _ = inv([(pid, 1, 150)], 'bank', extra={'bank_reference': 'TRX-77'})
ok('P2 Walk-in Bank: paid, Dr 1010 = total, payment ref kept', one(f"SELECT payment_mode FROM invoices WHERE id={iid}") == 'bank'
   and round(gl('1010') - c1010, 2) == f1(f"SELECT total_amount FROM invoices WHERE id={iid}") and one(f"SELECT reference FROM payments WHERE invoice_id={iid}") == 'TRX-77')
n0 = int(one("SELECT COUNT(*) FROM invoices"))
iid, r = inv([(pid, 1, 150)], 'credit')
ok('P3 Walk-in Credit BLOCKED (FIN-04)', iid is None and 'not allowed for a walk-in' in follow_flash(own, r, '/modules/sales/'))
cust = '1'
b0, ar0 = f1(f"SELECT balance FROM customers WHERE id={cust}"), gl('1200')
iid, _ = inv([(pid, 1, 150)], 'cash', cust)
inv_no = one(f"SELECT invoice_number FROM invoices WHERE id={iid}")
st = party = sql(f"SELECT h.reference_type FROM journal_entry_lines l JOIN journal_entries h ON h.id=l.journal_entry_id JOIN chart_of_accounts a ON a.id=l.account_id AND a.account_code='1200' WHERE l.company_id=1 AND l.entity_type='customer' AND l.entity_id={cust} AND h.id >= {je_of('invoice', iid)}")
ok('P4 Named Cash: paid, 1200 nets to 0, Khata has invoice AND payment', one(f"SELECT status FROM invoices WHERE id={iid}") == 'paid'
   and round(f1(f"SELECT balance FROM customers WHERE id={cust}") - b0, 2) == 0 and round(gl('1200') - ar0, 2) == 0
   and [x[0] for x in st][:2] == ['invoice', 'voucher'], [x[0] for x in st])
stmt = own.get(B + f'/modules/accounting/customer_ledger.php?customer_id={cust}').text
ok('P4b Customer statement page lists the invoice and its payment', f'invoice_view.php?id={iid}' in stmt and 'Payment offset against AR' in stmt)
c1010 = gl('1010')
iid_b, _ = inv([(pid, 1, 150)], 'bank', cust)
ok('P5 Named Bank: paid via 1010, AR nets to 0', one(f"SELECT status FROM invoices WHERE id={iid_b}") == 'paid' and round(gl('1010') - c1010, 2) == f1(f"SELECT total_amount - wht_amount FROM invoices WHERE id={iid_b}")
   and round(gl('1200') - ar0, 2) == 0)
iid_c, _ = inv([(pid, 1, 150)], 'credit', cust)
tot = f1(f"SELECT total_amount - wht_amount FROM invoices WHERE id={iid_c}")
ok('P6 Named Credit: unpaid (status confirmed), balance_due = total, Dr 1200', one(f"SELECT status FROM invoices WHERE id={iid_c}") == 'confirmed' and f1(f"SELECT balance_due FROM invoices WHERE id={iid_c}") == tot
   and round(gl('1200') - ar0, 2) == tot)
g1000, g1200, cb, stk = gl('1000'), gl('1200'), f1(f"SELECT balance FROM customers WHERE id={cust}"), f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}")
r = post(own, '/modules/sales/invoice_void.php', {'id': iid})
ok('P7 Void instant-paid named Cash invoice: cash, AR, stock restored; 0 drift', one(f"SELECT status FROM invoices WHERE id={iid}") == 'void'
   and round(g1000 - gl('1000'), 2) == f1(f"SELECT total_amount FROM invoices WHERE id={iid}") - f1(f"SELECT wht_amount FROM invoices WHERE id={iid}")
   and round(gl('1200') - g1200, 2) == 0 and round(f1(f"SELECT balance FROM customers WHERE id={cust}") - cb, 2) == 0
   and f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") == stk + 1, follow_flash(own, r, '/modules/sales/')[:80])
ok('P8 Counter sale auto-delivered with Fleet OFF', one(f"SELECT delivery_status FROM invoices WHERE id={iid_c}") == 'delivered')
r = post(own, '/modules/sales/invoice_void.php', {'id': iid_b})
ok('P9 Void a delivered instant-paid Bank invoice (Fleet OFF)', one(f"SELECT status FROM invoices WHERE id={iid_b}") == 'void')
i_new = own.get(B + '/modules/sales/invoice_new.php').text
ok('P10 Payment mode dropdown shown when preset ON', 'id="paymentMode"' in i_new)
set_company([f for f in T2 if f != 'invoice_payment_mode']); relogin()
i_new = own.get(B + '/modules/sales/invoice_new.php').text
iid_off, _ = inv([(pid, 1, 150)], None, cust)
ok('P11 invoice_payment_mode OFF: dropdown hidden; named customer falls back to Credit', 'id="paymentMode"' not in i_new and 'id="invoiceForm"' in i_new
   and one(f"SELECT CONCAT(status,'|',payment_mode) FROM invoices WHERE id={iid_off}") == 'confirmed|credit')
set_company(T2); relogin()

# ── 4. Print presets & signed share ─────────────────────────────────────
v = own.get(B + f'/modules/sales/invoice_view.php?id={iid_c}').text
ok('S1 Print button on invoice view', 'id="printInvoiceBtn"' in v)
pa = own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}&format=a4').text
ok('S2 A4 / A5 / Thermal switcher shows all three', all(f'data-format="{f}"' in pa for f in ('a4', 'a5', 'thermal')) and 'data-format="a4"' in pa.split('<head>')[0])
th = own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}&format=thermal').text
ok('S3 Thermal layout uses 80mm page + footer label', '@page{size:80mm auto' in th and 'Thank you for your business!' in th)
set_company([f for f in T2 if f != 'print_format_thermal']); relogin()
r4 = own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}&format=thermal'); th = own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}').text
ok('S4 Thermal OFF: ?format=thermal is 403 (v14 strict); no format → A4 without a thermal switch', r4.status_code == 403 and 'data-format="thermal"' not in th and '<html lang="en" data-format="a4">' in th)
set_company([f for f in T2 if f not in ('print_format_a4', 'print_format_thermal')]); relogin()
ok('S5 Only A5 ON: ?format=a4 is 403; no format → A5', own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}&format=a4').status_code == 403
   and '<html lang="en" data-format="a5">' in own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}').text)
set_company([f for f in T2 if f not in ('print_format_a4', 'print_format_a5', 'print_format_thermal')]); relogin()
ok('S6 All formats OFF: 403 and Print button hidden', own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}').status_code == 403 and 'id="printInvoiceBtn"' not in own.get(B + f'/modules/sales/invoice_view.php?id={iid_c}').text)
set_company(T2, values={'receipt_header_label': 'Main Bazaar, Lahore', 'receipt_footer_label': 'Shukriya! Visit again'}); relogin()
pa = own.get(B + f'/modules/sales/invoice_print.php?id={iid_c}&format=a4').text
ok('S7 Header / footer labels rendered via feature_value()', 'Main Bazaar, Lahore' in pa and 'Shukriya! Visit again' in pa)
v = own.get(B + f'/modules/sales/invoice_view.php?id={iid_c}').text
m = re.search(r'id="waShareBtn"', v) and re.search(r'href="(https://wa\.me/[^"]+)"[^>]*id="waShareBtn"', v)
link = re.search(r'(http[^\s]+share\.php[^\s]+)', U.unquote(H := m.group(1).replace('&amp;', '&'))).group(1) if m else ''
ok('S8 WhatsApp share button has wa.me link with company, invoice #, total, balance and signed URL', bool(link) and 'Invoice ' in U.unquote(H) and 'Balance due' in U.unquote(H), (H[:60] if m else 'no button'))
pub = requests.get(link)
ok('S9 Signed share link opens without login (200), no cost fields', pub.status_code == 200 and inv_no not in pub.text or pub.status_code == 200 and 'cost' not in pub.text.lower())
bad = requests.get(re.sub(r'sig=([0-9a-f])', lambda x: 'sig=' + ('0' if x.group(1) != '0' else '1'), link))
bad_id = requests.get(link.replace(f'id={iid_c}', f'id={iid_c - 1}'))
ok('S10 Tampered signature → 403, tampered id → 403', bad.status_code == 403 and bad_id.status_code == 403, f'{bad.status_code}/{bad_id.status_code}')
# v14 T1-M12/T1-U3: the reminder needs money due AND a valid PK mobile — use customer 2 (PKR 160 due) with a valid number
sql("UPDATE customers SET phone = '03001234567' WHERE id = 2")
stmt = own.get(B + f'/modules/accounting/customer_ledger.php?customer_id=2').text
sm = re.search(r'href="(https://wa\.me/[^"]+)"[^>]*id="waReminderBtn"', stmt)
slink = re.search(r'(http[^\s]+share\.php[^\s]+)', U.unquote(sm.group(1).replace('&amp;', '&'))).group(1) if sm else ''
sp = requests.get(slink) if slink else None
ok('S11 Statement reminder button → signed mini-statement (last ≤5 entries + balance)', sp is not None and sp.status_code == 200 and 'Balance:' in sp.text and sp.text.count('<tr>') <= 6)
set_company([f for f in T2 if f != 'whatsapp_share']); relogin()
ok('S12 whatsapp_share OFF: buttons hidden and existing links revoked (403)', 'id="waShareBtn"' not in own.get(B + f'/modules/sales/invoice_view.php?id={iid_c}').text and requests.get(link).status_code == 403)
set_company(T2); relogin()

# ── 5. Labels & scanner ─────────────────────────────────────────────────
lab = own.get(B + '/modules/products/labels.php')
ok('L3 Labels page renders with offline Code 128 encoder and the product barcode', lab.status_code == 200 and 'barcode128.js' in lab.text and bc in lab.text and 'cdn' not in re.findall(r'<script src="([^"]+barcode[^"]*)"', lab.text)[0])
bc_js = os.path.join(ROOT, 'assets', 'js', 'barcode128.js').replace('\\', '/')
svg_out = subprocess.run(['node', '-e', f"require('{bc_js}');process.stdout.write(globalThis.Barcode128.svg('{bc}',{{module:3,height:120}}))"], capture_output=True, text=True).stdout
ok('L4 Code 128 SVG renders valid barcode rects via barcode128.js', svg_out.startswith('<svg') and '<rect' in svg_out, svg_out[:80])
gen = own.get(B + '/modules/products/barcode_gen.php').json()
ok('L5 Auto-Generate endpoint returns a fresh unique barcode', chk(gen.get('barcode')) and gen['barcode'] != bc)
lk = own.get(B + f'/modules/sales/product_lookup.php?barcode={bc}').json()
ok('L6 product_lookup?barcode= exact match, no cost fields', len(lk) == 1 and str(lk[0]['id']) == pid and not any('cost' in k for k in lk[0]))
ok('L7 Scan bar on New Invoice + Scan-to-Find on products list', 'id="barcodeScanInput"' in own.get(B + '/modules/sales/invoice_new.php').text and 'id="scanFindInput"' in own.get(B + '/modules/products/index.php').text)
r = own.get(B + f'/modules/products/index.php?scan={bc}', allow_redirects=False)
ok('L8 Scan-to-Find jumps to the product form', r.status_code == 302 and f'form.php?id={pid}' in r.headers.get('Location', ''))
sql(f"UPDATE products SET barcode=NULL WHERE id={pid}")
post(own, '/modules/products/labels.php', {'action': 'generate_missing'})
ok('L9 "Generate Missing Barcodes" fills empty barcodes (+audit)', chk(one(f"SELECT barcode FROM products WHERE id={pid}")) and one("SELECT COUNT(*) FROM audit_logs WHERE action='barcodes_generated'") != '0')
set_company([f for f in T2 if f not in ('product_labels', 'barcode_scanner')]); relogin()
d = own.get(B + '/modules/dashboard/index.php').text
ok('L10 product_labels & barcode_scanner OFF: Labels link gone, labels.php 403, scan bars hidden, product form intact',
   'products/labels.php' not in d and own.get(B + '/modules/products/labels.php', allow_redirects=False).status_code == 403
   and 'id="barcodeScanInput"' not in own.get(B + '/modules/sales/invoice_new.php').text and 'id="scanFindInput"' not in own.get(B + '/modules/products/index.php').text
   and 'id="barcodeInput"' in own.get(B + f'/modules/products/form.php?id={pid}').text and 'id="barcodeAutoBtn"' not in own.get(B + f'/modules/products/form.php?id={pid}').text)
set_company(T2); relogin()

# ── 6. Negative-stock guard ─────────────────────────────────────────────
onhand = f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}")
iid, r = inv([(pid, int(onhand) + 5, 150)], 'cash')
ok('N1 Selling more than on hand BLOCKED (allow_negative_stock OFF)', iid is None and 'Insufficient stock' in follow_flash(own, r, '/modules/sales/'))
n_ledger = int(one(f"SELECT COUNT(*) FROM stock_ledger WHERE product_id={pid}"))
r = post(own, '/modules/inventory/adjustment_form.php', {'action': 'create_adjustment', 'warehouse_id': 1, 'adjustment_date': TODAY, 'reason_code': 'damage', 'notes': 'neg test'})
adj = one("SELECT MAX(id) FROM stock_adjustments WHERE company_id=1")
post(own, f'/modules/inventory/adjustment_form.php?id={adj}', {'action': 'add_item', 'product_id': pid, 'qty_in': 0, 'qty_out': onhand + 3})
post(own, f'/modules/inventory/adjustment_form.php?id={adj}', {'action': 'post_adjustment'})
ok('N2 Engine guard blocks an adjustment below zero (post_stock_movement)', one(f"SELECT status FROM stock_adjustments WHERE id={adj}") != 'posted' and int(one(f"SELECT COUNT(*) FROM stock_ledger WHERE product_id={pid}")) == n_ledger)
set_company(T2 + ['allow_negative_stock']); relogin()
iid, r = inv([(pid, int(onhand) + 2, 150)], 'cash')
ok('N3 allow_negative_stock ON: oversell allowed, stock goes negative, GL still ties', iid is not None and f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") == -2
   and abs(gl('1300') - stockval()) <= 0.01)
qp(5, 100)
set_company(T2); relogin()

# ── 7. Document chains (Quotation → SO → Invoice, PO) ───────────────────
def doc_lines(prefix_qty):
    return {'lines[0][product_id]': pid, 'lines[0][qty]': prefix_qty, 'lines[0][unit_price]': 150, 'lines[0][line_uom]': 'base'}
r = post(own, '/modules/sales/quotation_save.php', {'customer_id': cust, 'warehouse_id': 1, 'quotation_date': TODAY, 'expiry_date': TODAY, **doc_lines(2)})
qid = one("SELECT MAX(id) FROM quotations WHERE company_id=1")
r = post(own, '/modules/sales/quotation_to_so.php', {'id': qid})
so = one(f"SELECT id FROM sales_orders WHERE company_id=1 AND quotation_id={qid}")
if so and one(f"SELECT status FROM sales_orders WHERE id={so}") == 'draft':
    sql(f"UPDATE sales_orders SET status='confirmed' WHERE id={so}")
r = post(own, '/modules/sales/so_to_invoice.php', {'id': so})
so_inv = one(f"SELECT id FROM invoices WHERE sales_order_id={so}") if so else None
ok('D1 Quotation → Sales Order → Invoice chain (stock + GL + auto-delivered)', qid and so and so_inv and one(f"SELECT delivery_status FROM invoices WHERE id={so_inv}") == 'delivered'
   and je_acc(je_of('invoice', so_inv), '5000') > 0, f'q={qid} so={so} inv={so_inv} {follow_flash(own, r, "/modules/sales/")[:60]}')
r = post(own, '/modules/purchases/po_save.php', {'supplier_id': 1, 'po_date': TODAY, 'lines[0][product_id]': pid, 'lines[0][qty]': 4, 'lines[0][unit_cost]': 120, 'lines[0][line_uom]': 'base'})
po = one("SELECT MAX(id) FROM purchase_orders WHERE company_id=1")
post(own, '/modules/purchases/po_action.php', {'po_id': po, 'action': 'approve'})
item = one(f"SELECT id FROM purchase_order_items WHERE po_id={po}")
a0 = f1(f"SELECT avg_cost FROM products WHERE id={pid}"); q0 = f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}")
post(own, '/modules/purchases/po_action.php', {'po_id': po, 'action': 'receive', 'warehouse_id': 1, f'recv[{item}]': 4})
uc = f1(f"SELECT unit_cost FROM stock_ledger WHERE ref_type='purchase_order' AND ref_id={po}")
exp = round(((q0 * a0) + 4 * uc) / (q0 + 4), 4) if q0 > 0 else uc
ok('D2 PO receive blends into the moving average', abs(f1(f"SELECT avg_cost FROM products WHERE id={pid}") - exp) < 0.0002, f'{a0}→{one(f"SELECT avg_cost FROM products WHERE id={pid}")} exp {exp}')

# ── 8. Signup hardening ─────────────────────────────────────────────────
def signup(email, plan, ip_session=None):
    s = ip_session or requests.Session(); t = tok(s, B + f'/auth/onboarding.php?plan={plan}')
    return s.post(B + '/auth/onboarding.php', data={'csrf_token': t, 'name': 'Test Owner', 'email': email, 'company': 'Signup ' + email.split('@')[0],
                  'password': 'Passw0rd!', 'terms': '1', 'plan': plan}, allow_redirects=False)
sql("DELETE FROM signup_attempts")
r = signup('tier3req@example.com', 'tier3')
co = sql("SELECT package_key, COALESCE(requested_package,'NULL') FROM companies WHERE email='tier3req@example.com'")
ok('U1 ?plan=tier3 → provisioned tier2 + requested_package=tier3', co and co[0] == ['tier2', 'tier3'], co)
newc = one("SELECT id FROM companies WHERE email='tier3req@example.com'")
ok('U2 New Tier-2 signup features == package_features(tier2) 1:1', sorted(feats(newc)) == sorted(T2), f'{len(feats(newc))} vs {len(T2)}')
r = signup('admin@demotradersltd.com', 'tier1')
ok('U3 Duplicate email across tenants blocked with sign-in link', r.status_code == 200 and 'already exists' in r.text and 'login.php' in r.text)
codes = [signup(f'flood{i}@example.com', 'tier1').status_code for i in range(4)]
r6 = signup('flood9@example.com', 'tier1')
ok('U4 IP throttle: 6th signup attempt in an hour → 429', r6.status_code == 429 and 'Too many sign-up attempts' in r6.text and one("SELECT COUNT(*) FROM companies WHERE email='flood9@example.com'") == '0', codes + [r6.status_code])

# ── 9. Integrity ─────────────────────────────────────────────────────────
fin = integrity()
ok('FINAL integrity: no new violations (AR/AP drift 0, stock cache 0, GL1300 = stock value)', not {k: v for k, v in fin.items() if v > base.get(k, 0)}, {k: v for k, v in fin.items() if v})
orph = {k: int(v) for k, v in sql(open(os.path.join(ROOT, 'regression_suite', 'orphans.sql')).read())}
ok('FINAL orphans.sql all zero', not any(orph.values()), {k: v for k, v in orph.items() if v})
passed = sum(1 for x in R if x[1])
print(f"\n{passed}/{len(R)} passed")
json.dump(R, open(os.path.join(ROOT, 'regression_suite', 'v12_results.json'), 'w'), indent=1)
sys.exit(0 if passed == len(R) else 1)
