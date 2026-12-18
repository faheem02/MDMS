#!/usr/bin/env python3
"""v13.2 / remediation_v14 flow tests — Phases A–G (53 findings). Each phase expects a FRESH database:
   original dump + remediation_v14.sql (applied twice), served at http://localhost/MDMS, DB bk_test.
   Usage: python3 v14_flow_tests.py [A B C D E F G] [--reset "<shell command that rebuilds the DB>"]
   With --reset the command runs before every phase (recommended); without it phases run back-to-back."""
import os, sys, re, json, subprocess, secrets, datetime, html as H
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
import re, json, subprocess, requests, html as H
B = os.environ.get('MDMS_BASE_URL', 'http://localhost/MDMS')
DB = os.environ.get('MDMS_DB_NAME', 'mdms_db')
MYSQL = os.environ.get('MYSQL_BIN', r'C:\xampp\mysql\bin\mysql.exe' if os.name == 'nt' else 'mysql')
PHP = os.environ.get('PHP_BIN', r'C:\xampp\php\php.exe' if os.name == 'nt' else 'php')
EV = {}
WARN = ('Fatal error', 'Warning:</b>', 'Notice:</b>', 'Deprecated:</b>', 'Uncaught', 'Stack trace')
def sql(q):
    r = subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', '-B', DB, '-e', q], capture_output=True, text=True, encoding='utf-8', errors='replace')
    if r.returncode: raise RuntimeError(r.stderr)
    return [l.split('\t') for l in r.stdout.strip().split('\n') if l]
def one(q):
    r = sql(q); return r[0][0] if r and r[0] and r[0][0] != 'NULL' else None
def f1(q): return float(one(q) or 0)
def tok(s, url):
    m = re.search(r'name="csrf_token" value="([^"]+)"', s.get(url).text) or re.search(r'name="csrf-token" content="([^"]+)"', s.get(url).text)
    return m.group(1) if m else ''
def login(email, pw, path='/auth/login.php'):
    s = requests.Session(); s.t = tok(s, B + path)
    s.post(B + path, data={'csrf_token': s.t, 'email': email, 'password': pw}, allow_redirects=True)
    s.t = tok(s, B + '/modules/dashboard/index.php') or s.t
    return s
def post(s, path, data, follow=False):
    d = list(data.items()) if isinstance(data, dict) else list(data)
    return s.post(B + path, data=d + [('csrf_token', s.t)], allow_redirects=follow)
def flash(s, r=None):
    h = s.get(B + '/modules/dashboard/index.php').text if r is None or r.status_code in (301, 302) else r.text
    m = re.findall(r'class="alert[^"]*"[^>]*>(.*?)</div>', h, re.S)
    return [re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', x)).strip()[:220] for x in m][:3]
def gl(code, cid=1, to=None):
    return f1(f"SELECT COALESCE(SUM(l.debit-l.credit),0) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id JOIN journal_entries j ON j.id=l.journal_entry_id WHERE l.company_id={cid} AND a.account_code='{code}'" + (f" AND j.entry_date<='{to}'" if to else ''))
def stockval(cid=1): return f1(f"SELECT COALESCE(SUM(ROUND((qty_in-qty_out)*COALESCE(unit_cost,0),4)),0) FROM stock_ledger WHERE company_id={cid}")
def ar(cid=1): return f1(f"SELECT COALESCE(SUM(balance),0) FROM customers WHERE company_id={cid}")
def ap(cid=1): return f1(f"SELECT COALESCE(SUM(balance),0) FROM suppliers WHERE company_id={cid}")
def qoh(pid, cid=1): return f1(f"SELECT COALESCE(SUM(qty_on_hand),0) FROM stock_levels WHERE company_id={cid} AND product_id={pid}")
def avg(pid): return f1(f"SELECT avg_cost FROM products WHERE id={pid}")
def integrity():
    """regression_suite/integrity.sql → {check: violations}; CONTROL_* rows are per company (last column = drift)."""
    out = {}
    for r in sql(open(os.path.join(ROOT, 'regression_suite', 'integrity.sql')).read()):
        if r[0].startswith('CONTROL_'):
            out[f'{r[0]}#{r[1]}'] = int(abs(float(r[-1])) > 0.00005)
        else:
            out[r[0]] = int(float(r[1]))
    return out
def orphans(): return {r[0]: int(r[1]) for r in sql(open(os.path.join(ROOT, 'regression_suite', 'orphans.sql')).read())}
def audits(action, cid=1): return int(one(f"SELECT COUNT(*) FROM audit_logs WHERE company_id={cid} AND action='{action}'"))
def drift(cid=1):
    return {'gl1300_vs_stock': round(gl('1300', cid) - stockval(cid), 4), 'ar_vs_cust': round(gl('1200', cid) - ar(cid), 4), 'ap_vs_supp': round(gl('2000', cid) + ap(cid), 4)}
def sidebar(s):
    h = s.get(B + '/modules/dashboard/index.php').text
    side = h.split('id="appSidebar"')[1].split('</aside>')[0] if 'id="appSidebar"' in h else ''
    return sorted(set(re.findall(r'href="[^"]*?(/modules/[a-z_/]+\.php)"', side))), h
def codes(s, paths): return {p: s.get(B + p, allow_redirects=False).status_code for p in paths}
def has_warn(t): return any(w in t for w in WARN)
def save(name, data):
    json.dump(data, open(os.path.join(ROOT, 'regression_suite', f'{name}.json'), 'w'), indent=1, default=str)
TODAY = subprocess.run([PHP, '-r', 'require "' + os.path.join(ROOT, 'config', 'constants.php').replace('\\', '/') + '"; echo date("Y-m-d");'], capture_output=True, text=True).stdout.strip()


def custom_profile(cid=1, off=()):
    """All modules + flags ON for company (scratch DB only), except flags in `off`."""
    flags = [r[0] for r in sql("SELECT feature_key FROM feature_flags") if r[0] not in off]
    mods = [r[0] for r in sql("SELECT `key` FROM modules")]
    fl = ','.join(f"'{f}'" for f in flags); ml = ','.join(f"'{m}'" for m in mods)
    sql(f"INSERT IGNORE INTO company_features (company_id, feature_key, is_active) SELECT {cid}, feature_key, 1 FROM feature_flags")
    sql(f"UPDATE company_features SET is_active = (feature_key IN ({fl})) WHERE company_id = {cid}")
    sql(f"INSERT IGNORE INTO company_modules (company_id, module_key, is_active) SELECT {cid}, `key`, 1 FROM modules")
    sql(f"UPDATE company_modules SET is_active = (module_key IN ({ml})) WHERE company_id = {cid}")

def setflag(key, on, cid=1):
    sql(f"INSERT INTO company_features (company_id, feature_key, is_active) VALUES ({cid}, '{key}', {1 if on else 0}) ON DUPLICATE KEY UPDATE is_active = {1 if on else 0}")

def owner():
    return login('admin@demotradersltd.com', 'Demo@1234')

def ledval(pid): return f1(f"SELECT COALESCE(SUM(ROUND((qty_in-qty_out)*unit_cost,4)),0) FROM stock_ledger WHERE product_id={pid}")
def qavg(pid): return round(qoh(pid) * avg(pid), 4)
def macro_qavg(cid=1): return f1(f"SELECT COALESCE(SUM(ROUND(sl.q*p.avg_cost,4)),0) FROM (SELECT product_id, SUM(qty_on_hand) q FROM stock_levels WHERE company_id={cid} GROUP BY product_id) sl JOIN products p ON p.id=sl.product_id")
def acc(code, cid=1): return one(f"SELECT id FROM chart_of_accounts WHERE company_id={cid} AND account_code='{code}'")

def mkprod(s, name, cost=0, price=0, pkg=None):
    d = {'action': 'create', 'name': name, 'sku': 'FA-' + re.sub(r'\W', '', name)[:10].upper(), 'barcode': '', 'base_uom_id': 1, 'sale_price': price,
         'cost_price': cost, 'price_basis': 'base', 'is_active': 1}
    if pkg: d.update({'pkg_uom_id': 4, 'pkg_factor': pkg})
    post(s, '/modules/products/save.php', d)
    return int(one(f"SELECT id FROM products WHERE company_id=1 AND name='{name}'"))

def sale(s, pid, qty, price, cust='', mode='cash', bonus=0, uom='base', date=None, bank=''):
    d = {'customer_id': cust, 'warehouse_id': 1, 'invoice_date': date or TODAY, 'payment_mode': mode, 'bank_account_id': bank,
         'lines[0][product_id]': pid, 'lines[0][qty]': qty, 'lines[0][unit_price]': price, 'lines[0][line_uom]': uom, 'lines[0][bonus_qty]': bonus}
    r = post(s, '/modules/sales/invoice_save.php', d)
    return int(one("SELECT MAX(id) FROM invoices WHERE company_id=1")), flash(s, r)

def qp(s, pid, qty, cost, supp='', uom='base', bonus=0, date=None):
    r = post(s, '/modules/purchases/quick_purchase_save.php', {'supplier_id': supp, 'warehouse_id': 1, 'purchase_date': date or TODAY,
             'lines[0][product_id]': pid, 'lines[0][qty]': qty, 'lines[0][unit_cost]': cost, 'lines[0][line_uom]': uom, 'lines[0][bonus_qty]': bonus})
    return int(one("SELECT MAX(id) FROM quick_purchases WHERE company_id=1")), flash(s, r)

def opening(s, pid, qty, cost):
    r = post(s, '/modules/inventory/index.php', {'action': 'opening', 'product_id': pid, 'qty': qty, 'unit_cost': cost})
    return flash(s, r)

def adjust(s, pid, qty, reason, direction):
    r = post(s, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': pid, 'qty': qty, 'reason': reason, 'direction': direction})
    return flash(s, r)

def sret(s, inv, qty, bonus=0, post_it=True):
    ii = one(f"SELECT id FROM invoice_items WHERE invoice_id={inv} LIMIT 1")
    d = {'invoice_id': inv, f'items[{ii}][qty]': qty, 'reason': 'audit'}
    if bonus: d[f'items[{ii}][bonus_qty]'] = bonus
    r = post(s, '/modules/sales/return_create.php', d)
    sr = one(f"SELECT MAX(id) FROM sales_returns WHERE invoice_id={inv}")
    f = flash(s, r)
    if post_it and sr:
        r = post(s, f'/modules/sales/return_view.php?id={sr}', {'post_return': 1}); f += flash(s, r)
    return sr, f

def void(s, inv):
    r = post(s, '/modules/sales/invoice_void.php', {'id': inv}); return flash(s, r)

def preturn(s, supp, pid, qty, qp_id=None, date=None):
    d = [('supplier_id', supp), ('return_date', date or TODAY), ('reason', 'audit'), ('product_id[]', pid), ('quantity[]', qty)]
    if qp_id: d.append(('purchase_order_id', f'qp:{qp_id}'))
    r = post(s, '/modules/purchases/returns.php', d)
    return flash(s, r)

def snap(label, pids, cid=1):
    g = gl('1300', cid); lv = stockval(cid); qa = macro_qavg(cid)
    per = {p: {'qty': qoh(p), 'avg': avg(p), 'ledger': round(ledval(p), 4), 'qty_x_avg': qavg(p), 'gap': round(ledval(p) - qavg(p), 4)} for p in pids}
    return {'step': label, 'gl1300': round(g, 4), 'ledger': round(lv, 4), 'qty_x_avg': round(qa, 4), 'gl_vs_ledger': round(g - lv, 4),
            'ledger_vs_qavg': round(lv - qa, 4), 'cogs5000': round(gl('5000', cid), 4), 'g5100': round(gl('5100', cid), 4), 'per': per}

R = []
PH = ""
def ok(name, cond, info=''):
    R.append((PH + ' ' + name, bool(cond), str(info)[:300])); print(('PASS ' if cond else 'FAIL ') + PH + ' ' + name, str(info)[:160])

def phase_A():
    global PH
    PH = "A"
    custom_profile(off=('allow_negative_stock',)); sql("UPDATE company_modules SET is_active=0 WHERE company_id=1 AND module_key='fleet'")
    s = owner()
    def tight(pid):
        q, lv, qa = qoh(pid), ledval(pid), qavg(pid)
        return abs(lv - qa) <= 0.0001 and (abs(q) > 0.00005 or abs(lv) < 0.00005)
    def glok(): return abs(gl('1300') - stockval()) < 0.00005
    # S1
    A = mkprod(s, 'MacA', 90, 150); steps = []
    opening(s, A, 10, 90); steps.append(tight(A) and glok())
    qp(s, A, 10, 110); steps.append(tight(A) and glok())
    i1, _ = sale(s, A, 7, 150); steps.append(tight(A) and glok())
    post(s, '/modules/products/save.php', {'action': 'update', 'id': A, 'name': 'MacA', 'sku': one(f"SELECT sku FROM products WHERE id={A}"), 'base_uom_id': 1, 'sale_price': 150, 'cost_price': 999, 'price_basis': 'base', 'is_active': 1})
    i2, _ = sale(s, A, 3, 150, cust=2, mode='credit'); steps.append(tight(A) and glok() and abs(f1(f"SELECT unit_cost FROM stock_ledger WHERE ref_type='invoice' AND ref_id={i2}") - 100) < 1e-6)
    sret(s, i2, 2); steps.append(tight(A) and glok())
    void(s, i1); steps.append(tight(A) and glok())
    adjust(s, A, 1, 'damaged', 'out'); steps.append(tight(A) and glok())
    adjust(s, A, 2, 'correction', 'in'); steps.append(tight(A) and glok())
    ok('A1 S1 multi-price blend: ledger = qty×avg = GL after all 8 steps', all(steps) and qoh(A) == 20 and abs(avg(A) - 100) < 1e-9, str(steps))
    # S4 zero-qty sweep
    Dz = mkprod(s, 'MacZero', 10, 30); b5110 = gl('5110'); b5100 = gl('5100')
    qp(s, Dz, 1, 10); qp(s, Dz, 2, 11); sale(s, Dz, 3, 30)
    ok('A2 FIN-L1 sell-out sweep: ledger 0.0000 at qty 0', abs(ledval(Dz)) < 0.00005 and qoh(Dz) == 0 and glok(), f"ledger {ledval(Dz)}")
    ok('A3 FIN-L3 rounding goes to 5110 (5100 untouched)', abs(gl('5110') - b5110) > 0 and abs(gl('5100') - b5100) < 0.00005, f"5110 {gl('5110')-b5110:.4f}")
    qp(s, Dz, 5, 20); sale(s, Dz, 5, 30); ok('A4 re-buy and sell out again: 0.0000', abs(ledval(Dz)) < 0.00005 and glok())
    # S2 pack
    Bx = mkprod(s, 'MacPack', 0, 12, pkg=12); qp(s, Bx, 1, 100, uom='packaging'); lst = []
    for n in (1, 1, 10):
        i, _ = sale(s, Bx, n, 12); lst.append(tight(Bx) and glok())
    sret(s, i, 1); lst.append(tight(Bx) and glok())
    ok('A5 pack UoM 8.3333: zero drift every step', all(lst), str(lst))
    # S7 FIN-H1
    P7 = mkprod(s, 'MacPRet', 90, 150); opening(s, P7, 10, 90); q7, _ = qp(s, P7, 10, 110, supp=1); sale(s, P7, 10, 150)
    c0 = gl('5000'); f = preturn(s, 1, P7, 10, q7)
    ok('A6 FIN-H1 purchase return empties stock: ledger 0.0000, GL tie, variance −100 to 5000', abs(ledval(P7)) < 0.00005 and qoh(P7) == 0 and glok() and abs((gl('5000') - c0) + 100) < 0.005, f"{f} ledger {ledval(P7)} d5000 {gl('5000')-c0:.4f}")
    # H1 variant: return leaves units but exceeds carrying value
    P8 = mkprod(s, 'MacPRet2', 10, 50); opening(s, P8, 10, 10); q8, _ = qp(s, P8, 2, 200, supp=1); sale(s, P8, 9, 50)
    f = preturn(s, 1, P8, 2, q8)
    ok('A7 FIN-H1 return beyond carrying value: remaining units at 0 cost, no negative value', abs(ledval(P8)) < 0.00005 and qoh(P8) == 1 and avg(P8) == 0 and glok(), f"{f} ledger {ledval(P8)} avg {avg(P8)}")
    i, _ = sale(s, P8, 1, 50); ok('A8 selling the 0-cost remainder costs 0 (no cost_price fallback)', abs(f1(f"SELECT unit_cost FROM stock_ledger WHERE ref_type='invoice' AND ref_id={i}")) < 1e-9 and glok())
    # S3 FIN-H2
    setflag('allow_negative_stock', True)
    N = mkprod(s, 'MacNeg', 100, 200); c0 = gl('5000')
    sale(s, N, 5, 200); qp(s, N, 10, 150)
    ok('A9 FIN-H2 restock after negative: avg 150, ledger = qty×avg = 750', abs(avg(N) - 150) < 1e-9 and abs(ledval(N) - 750) < 0.00005 and glok(), f"avg {avg(N)} ledger {ledval(N)}")
    sale(s, N, 5, 200)
    ok('A10 FIN-H2 sell-out: ledger 0.0000, total COGS = 10 × 150 = 1500', abs(ledval(N)) < 0.00005 and abs((gl('5000') - c0) - 1500) < 0.005 and glok(), f"cogs {gl('5000')-c0:.4f}")
    N2 = mkprod(s, 'MacNeg2', 100, 200); sale(s, N2, 5, 200); qp(s, N2, 3, 150)
    ok('A11 partial cover (still negative): GL tie holds', glok() and qoh(N2) == -2, f"ledger {ledval(N2)}")
    qp(s, N2, 2, 150); ok('A12 cover to exactly 0: ledger 0.0000', abs(ledval(N2)) < 0.00005 and qoh(N2) == 0 and glok())
    setflag('allow_negative_stock', False)
    # FIN-L4
    Z = mkprod(s, 'MacZeroCost', 50, 80); e0 = gl('3100')
    f = opening(s, Z, 10, 0)
    ok('A13 FIN-L4 explicit 0 opening cost: value 0, no equity posted, cost shown', abs(ledval(Z)) < 0.00005 and abs(gl('3100') - e0) < 0.005 and 'PKR 0.0000' in ' '.join(f), str(f))
    i, _ = sale(s, Z, 5, 80); ok('A14 selling free stock costs 0', abs(f1(f"SELECT unit_cost FROM stock_ledger WHERE ref_type='invoice' AND ref_id={i}")) < 1e-9)
    Zb = mkprod(s, 'MacBlankCost', 50, 80); r = post(s, '/modules/inventory/index.php', {'action': 'opening', 'product_id': Zb, 'qty': 2, 'unit_cost': ''}); f = flash(s, r)
    ok('A15 blank cost falls back to catalogue cost 50 and says so', abs(ledval(Zb) - 100) < 0.00005 and 'catalogue cost' in ' '.join(f), str(f))
    # FIN-M10
    Bn = mkprod(s, 'MacBonus', 100, 150); qp(s, Bn, 10, 100, supp=1, bonus=2); i, _ = sale(s, Bn, 4, 150, bonus=1)
    sr, f = sret(s, i, 2); u = f1(f"SELECT qty_in FROM stock_ledger WHERE ref_type='sales_return' AND ref_id={sr}")
    ok('A16 FIN-M10 partial return restocks whole units only (2, not 2.5)', abs(u - 2) < 1e-9, f"restocked {u}")
    sr, f = sret(s, i, 2); u = f1(f"SELECT qty_in FROM stock_ledger WHERE ref_type='sales_return' AND ref_id={sr}")
    ok('A17 returning the rest of the line brings the free unit back (3)', abs(u - 3) < 1e-9 and tight(Bn) and glok(), f"restocked {u}")
    bad = {k: v for k, v in integrity().items() if v}; dr = drift()
    ok('A18 integrity clean, drift 0', not bad and all(abs(v) < 0.00005 for v in dr.values()), f'{bad} {dr}')


def phase_B():
    global PH
    PH = "B"
    custom_profile(off=('allow_negative_stock',)); sql("UPDATE company_modules SET is_active=0 WHERE company_id=1 AND module_key='fleet'")
    s = owner()
    TOM = (datetime.date.fromisoformat(TODAY) + datetime.timedelta(days=1)).isoformat()
    D5 = (datetime.date.fromisoformat(TODAY) - datetime.timedelta(days=5)).isoformat()
    D3 = (datetime.date.fromisoformat(TODAY) - datetime.timedelta(days=3)).isoformat()
    cols = {t: [r[0] for r in sql(f"SHOW COLUMNS FROM {t}")] for t in ('stock_ledger', 'payments', 'cash_bank_vouchers', 'quick_purchases')}
    ok('B1 schema: movement_date, payments.status/voided_at/void_je_id, vouchers.invoice_id, quick_purchases.status/voided_at/void_je_id',
       'movement_date' in cols['stock_ledger'] and {'status', 'voided_at', 'void_je_id'} <= set(cols['payments']) and 'invoice_id' in cols['cash_bank_vouchers']
       and {'status', 'voided_at', 'void_je_id'} <= set(cols['quick_purchases']) and 'cancelled' in one("SHOW COLUMNS FROM sales_returns LIKE 'status'")[1] if False else
       'movement_date' in cols['stock_ledger'] and {'status', 'voided_at', 'void_je_id'} <= set(cols['payments']) and 'invoice_id' in cols['cash_bank_vouchers'] and {'status', 'voided_at', 'void_je_id'} <= set(cols['quick_purchases']))
    ok('B2 sales_returns.status accepts cancelled', 'cancelled' in sql("SHOW COLUMNS FROM sales_returns LIKE 'status'")[0][1])
    ok('B3 movement_date backfilled (0 NULL rows)', int(one("SELECT COUNT(*) FROM stock_ledger WHERE movement_date IS NULL")) == 0)
    ok('B4 legacy settlement vouchers linked by invoice_id', int(one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE invoice_id IS NOT NULL")) > 0, one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE invoice_id IS NOT NULL"))
    P = mkprod(s, 'DateP', 40, 100); qp(s, P, 10, 40, date=D5)
    i, f = sale(s, P, 2, 100, date=D3)
    ok('B5 back-dated sale (after the receipt) allowed; movement_date = invoice date', one(f"SELECT movement_date FROM stock_ledger WHERE ref_type='invoice' AND ref_id={i}") == D3, str(f))
    j0 = int(one("SELECT COUNT(*) FROM journal_entries"))
    fut = {}
    fut['invoice'] = sale(s, P, 1, 100, date=TOM)[1]
    fut['quick purchase'] = qp(s, P, 1, 40, date=TOM)[1]
    fut['receipt'] = flash(s, post(s, '/modules/sales/standalone_payment_save.php', {'customer_id': 2, 'amount': 10, 'payment_date': TOM, 'method': 'cash'}))
    fut['supplier payment'] = flash(s, post(s, '/modules/purchases/supplier_payment_save.php', {'supplier_id': 1, 'amount': 10, 'payment_date': TOM, 'method': 'cash'}))
    fut['expense voucher'] = flash(s, post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TOM, 'amount': 10, 'expense_account_id': acc('6150'), 'paid_from': '1000'}))
    fut['purchase return'] = preturn(s, 1, P, 1, date=TOM)
    fut['credit note'] = flash(s, post(s, '/modules/accounting/credit_debit_notes.php', {'type': 'credit_note', 'entity_type': 'customer', 'entity_id': 2, 'offset_account_id': acc('6100'), 'note_date': TOM, 'amount': 5, 'reason': 'x'}))
    ok('B6 future dates refused on invoice, QP, receipt, supplier payment, voucher, purchase return, credit note — 0 JEs',
       int(one("SELECT COUNT(*) FROM journal_entries")) == j0 and all('future' in ' '.join(v).lower() for v in fut.values()), json.dumps(fut)[:600])
    P2 = mkprod(s, 'DateP2', 40, 100); qp(s, P2, 5, 40, date=D5); qp(s, P2, 5, 60)
    i, f = sale(s, P2, 1, 100, date=D3)
    ok('B7 back-dated sale BEFORE a later receipt is refused cleanly', 'received stock on' in ' '.join(f) and int(one(f"SELECT COUNT(*) FROM stock_ledger WHERE product_id={P2} AND type='sale_out'")) == 0, str(f))
    r = adjust(s, P2, 1, 'damaged', 'out'); ok('B8 same-day stock-out still allowed', 'posted' in ' '.join(r), str(r))
    tb = s.get(B + f'/modules/accounting/trial_balance.php?start_date={D3}&end_date={D3}').text
    ok('B9 TB inventory tie-out uses movement_date (code)', 'movement_date' in open(os.path.join(ROOT, 'modules', 'accounting', 'trial_balance.php')).read())


def phase_C():
    global PH
    PH = "C"
    s = owner()
    post(s, '/modules/accounting/bank_save.php', {'bank_name': 'Easypaisa', 'account_type': 'mobile_wallet', 'opening_balance': 1000, 'opening_date': TODAY})
    post(s, '/modules/accounting/bank_save.php', {'bank_name': 'JazzCash', 'account_type': 'mobile_wallet', 'opening_balance': 0, 'opening_date': TODAY})
    E = int(one("SELECT id FROM bank_accounts WHERE company_id=1 AND bank_name='Easypaisa'")); J = int(one("SELECT id FROM bank_accounts WHERE company_id=1 AND bank_name='JazzCash'"))
    EC = one(f"SELECT a.account_code FROM bank_accounts b JOIN chart_of_accounts a ON a.id=b.account_id WHERE b.id={E}"); JC = one(f"SELECT a.account_code FROM bank_accounts b JOIN chart_of_accounts a ON a.id=b.account_id WHERE b.id={J}")
    P = mkprod(s, 'RouteP', 60, 100); opening(s, P, 200, 60)
    C = ['1000', '1010', EC, JC, '1200', '1400', '2150', '2000', '2100']
    def bal(): return {c: round(gl(c), 2) for c in C} | {'cust2': f1("SELECT balance FROM customers WHERE id=2")}
    def d(a, b): return {k: round(b[k] - a[k], 2) for k in a if abs(b[k] - a[k]) > 0.004}
    def postret(inv, qty, **opt):
        ii = one(f"SELECT id FROM invoice_items WHERE invoice_id={inv} LIMIT 1")
        post(s, '/modules/sales/return_create.php', {'invoice_id': inv, f'items[{ii}][qty]': qty, 'reason': 't'})
        sr = one(f"SELECT MAX(id) FROM sales_returns WHERE invoice_id={inv}")
        r = post(s, f'/modules/sales/return_view.php?id={sr}', {'post_return': 1} | opt); return sr, flash(s, r)
    # C1 walk-in wallet / bank partial returns
    i, _ = sale(s, P, 2, 100, mode='bank', bank=E); b = bal(); sr, f = postret(i, 1)
    dd = d(b, bal()); ok('C1 FIN-H3 walk-in WALLET partial return refunds from the wallet (not cash)', dd.get(EC) == -100 and '1000' not in dd, f"{dd} {f}")
    v = sql(f"SELECT voucher_type, amount, bank_account_id, invoice_id FROM cash_bank_vouchers WHERE reference_no='SR-{int(sr):06d}'")
    ok('C2 refund row recorded (payment voucher, bank_account_id, invoice_id)', v and v[0][0] == 'payment' and int(v[0][2]) == E and int(v[0][3]) == i, str(v))
    i, _ = sale(s, P, 2, 100, mode='bank'); b = bal(); sr, f = postret(i, 1); dd = d(b, bal())
    ok('C3 walk-in MAIN BANK 1010 return refunds from 1010', dd.get('1010') == -100 and '1000' not in dd, str(dd))
    i, _ = sale(s, P, 2, 100); b = bal(); sr, f = postret(i, 1); dd = d(b, bal()); ok('C4 walk-in cash return refunds from 1000', dd.get('1000') == -100, str(dd))
    i, _ = sale(s, P, 2, 100, mode='bank', bank=E); b = bal(); sr, f = postret(i, 1, refund_from='cash'); dd = d(b, bal())
    ok('C5 "Refund from" override (cash) honoured', dd.get('1000') == -100 and EC not in dd, str(dd))
    html = s.get(B + f"/modules/sales/return_view.php?id={one('SELECT MAX(id) FROM sales_returns')}").text
    # C6 named paid sale: credit default / refund now
    i, _ = sale(s, P, 2, 100, cust=2, mode='cash'); b = bal(); sr, f = postret(i, 1); dd = d(b, bal())
    ok('C6 named CASH-paid return default = customer credit (advance)', dd.get('cust2') == -100 and '1000' not in dd, str(dd))
    i, _ = sale(s, P, 2, 100, cust=2, mode='bank', bank=J); b = bal(); sr, f = postret(i, 1, refund_mode='refund'); dd = d(b, bal())
    ok('C7 FIN-M4 named WALLET-paid return "Refund now" → JazzCash −100, customer unchanged', dd.get(JC) == -100 and 'cust2' not in dd, f"{dd} {f}")
    # C8 Customer Refund page
    adv = -f1("SELECT balance FROM customers WHERE id=1")
    r = post(s, '/modules/sales/customer_refund.php', {'customer_id': 1, 'amount': adv + 50, 'refund_date': TODAY, 'refund_from': f'b:{E}'}); f1x = flash(s, r)
    b = bal() | {'cust1': f1("SELECT balance FROM customers WHERE id=1")}; r = post(s, '/modules/sales/customer_refund.php', {'customer_id': 1, 'amount': 50, 'refund_date': TODAY, 'refund_from': f'b:{E}'}); dd = d(b, bal() | {'cust1': f1("SELECT balance FROM customers WHERE id=1")})
    ok('C8 Customer Refund: over-refund refused; 50 from Easypaisa → wallet −50, customer +50', 'cannot refund more' in ' '.join(f1x) and dd.get(EC) == -50 and dd.get('cust1') == 50, f"{f1x} {dd}")
    # C9 QP paid from wallet
    b = bal(); q, f = qp(s, P, 5, 60) if False else (None, None)
    r = post(s, '/modules/purchases/quick_purchase_save.php', {'supplier_id': '', 'warehouse_id': 1, 'purchase_date': TODAY, 'paid_from': f'b:{E}', 'lines[0][product_id]': P, 'lines[0][qty]': 5, 'lines[0][unit_cost]': 60, 'lines[0][line_uom]': 'base'})
    dd = d(b, bal()); q = one("SELECT MAX(id) FROM quick_purchases")
    ok('C9 T1-M1 cash purchase paid from Easypaisa → wallet −300, bank_account_id stored', dd.get(EC) == -300 and '1000' not in dd and one(f"SELECT bank_account_id FROM quick_purchases WHERE id={q}") == str(E), str(dd))
    qph = s.get(B + '/modules/purchases/quick_purchase.php').text   # v13.6 N-6: Payment Mode + Bank/Wallet picker (v13.x redesign)
    ok('C10 QP form shows the Bank / Wallet picker with wallets', 'id="qpPaymentMode"' in qph and 'id="qpBankAccountId"' in qph and f'value="{E}"' in qph)
    # C11 transfers + deactivation guard
    b = bal(); post(s, '/modules/accounting/bank_transfer.php', {'from': f'b:{E}', 'to': f'b:{J}', 'amount': 200, 'transfer_date': TODAY}); dd = d(b, bal())
    ok('C11 FIN-M9 wallet → wallet transfer (Easypaisa −200, JazzCash +200)', dd.get(EC) == -200 and dd.get(JC) == 200, str(dd))
    b = bal(); post(s, '/modules/accounting/bank_transfer.php', {'from': 'cash', 'to': 'bank', 'amount': 25, 'transfer_date': TODAY}); dd = d(b, bal())
    ok('C12 cash → main bank transfer', dd.get('1000') == -25 and dd.get('1010') == 25, str(dd))
    f = flash(s, post(s, '/modules/accounting/bank_transfer.php', {'from': 'bank', 'to': 'bank', 'amount': 5, 'transfer_date': TODAY}))
    ok('C13 same-account transfer refused', 'different' in ' '.join(f), str(f))
    row = sql(f"SELECT bank_name, account_type, opening_balance, opening_date FROM bank_accounts WHERE id={J}")[0]
    f = flash(s, post(s, '/modules/accounting/bank_save.php', {'id': J, 'bank_name': row[0], 'account_type': row[1], 'opening_balance': row[2], 'opening_date': row[3], 'is_active': 0}))
    ok('C14 T1-M3 deactivating a wallet with a balance is refused', 'still holds' in ' '.join(f) and one(f"SELECT is_active FROM bank_accounts WHERE id={J}") == '1', str(f))
    jb = round(gl(JC), 2); post(s, '/modules/accounting/bank_transfer.php', {'from': f'b:{J}', 'to': 'cash', 'amount': jb, 'transfer_date': TODAY})
    f = flash(s, post(s, '/modules/accounting/bank_save.php', {'id': J, 'bank_name': row[0], 'account_type': row[1], 'opening_balance': row[2], 'opening_date': row[3], 'is_active': 0}))
    ok('C15 after transferring the balance out it can be deactivated', one(f"SELECT is_active FROM bank_accounts WHERE id={J}") == '0', str(f))
    ok('C16 Transfer button on Banks page (Tier 1, vouchers_full OFF)', 'transferModal' in s.get(B + '/modules/accounting/banks.php').text and one("SELECT is_active FROM company_features WHERE company_id=1 AND feature_key='vouchers_full'") == '0')
    # C17-C20 v13.3 Decision 3A: vouchers.php removed party tab; voucher_save rejects receipt/payment (403); WHT & 102x wallet verified via standalone_payment_save.php
    vp = s.get(B + '/modules/accounting/vouchers.php').text
    v_rej = post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'receipt', 'voucher_date': TODAY, 'liquid': f'b:{E}', 'entity_type': 'customer', 'entity_id': 1, 'amount': 100})
    ok('C17 T1-H3 / 3A Party voucher tab removed from vouchers.php & receipt POST rejected 403', 'name="wht_amount"' not in vp and 'partyLiquid' not in vp and v_rej.status_code == 403, v_rej.status_code)
    setflag('wht_deduction', False)   # v13.6 N-3/N-6: a WHT value is "forged" only when wht_deduction is OFF
    b = bal(); post(s, '/modules/sales/standalone_payment_save.php', {'customer_id': 1, 'amount': 100, 'wht_amount': 10, 'payment_date': TODAY, 'method': 'bank_transfer', 'bank_account_id': E}); dd = d(b, bal())
    setflag('wht_deduction', True)
    ok('C18 forged WHT ignored (1400 unchanged); receipt lands in Easypaisa', '1400' not in dd and dd.get(EC) == 100, str(dd))
    ok('C19 voucher records bank_account_id & journal_entry_id', one("SELECT bank_account_id FROM cash_bank_vouchers WHERE voucher_type='receipt' ORDER BY id DESC LIMIT 1") == str(E)
       and one("SELECT journal_entry_id FROM cash_bank_vouchers WHERE voucher_type='receipt' ORDER BY id DESC LIMIT 1") is not None)
    j0 = int(one("SELECT COUNT(*) FROM journal_entries")); f = flash(s, post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'liquid': '1015', 'expense_account_id': acc('6150'), 'amount': 5}))
    ok('C20 T1-M2 forged 1015 Cash in Transit refused', int(one("SELECT COUNT(*) FROM journal_entries")) == j0, str(f))
    # C21 bank opening correction posts on the opening date
    row = sql(f"SELECT bank_name, account_type, opening_balance, opening_date FROM bank_accounts WHERE id={E}")[0]
    post(s, '/modules/accounting/bank_save.php', {'id': E, 'bank_name': row[0], 'account_type': row[1], 'opening_balance': float(row[2]) + 10, 'opening_date': row[3], 'is_active': 1})
    ok('C21 FIN-L6 opening-balance correction dated on the opening date', one("SELECT entry_date FROM journal_entries WHERE reference_type='bank_opening_balance' ORDER BY id DESC LIMIT 1") == row[3])
    # Tier 2/3 parts: custom profile
    custom_profile(off=('allow_negative_stock',)); sql("UPDATE company_modules SET is_active=0 WHERE company_id=1 AND module_key='fleet'")
    s = owner()
    d0 = {'customer_id': 2, 'warehouse_id': 1, 'invoice_date': TODAY, 'payment_mode': 'credit', 'lines[0][product_id]': P, 'lines[0][qty]': 2, 'lines[0][unit_price]': 100, 'lines[0][line_uom]': 'base', 'lines[0][gst_percent]': 99}
    post(s, '/modules/sales/invoice_save.php', d0); t = sql("SELECT tax_amount, total_amount FROM invoices ORDER BY id DESC LIMIT 1")[0]
    ok('C22 FIN-M1 tampered GST 99% ignored (product has no tax profile) → tax 0', float(t[0]) == 0 and float(t[1]) == 200, str(t))
    sql(f"UPDATE products SET sale_tax_profile_id=1, purchase_tax_profile_id=2 WHERE id={P}")
    tp = sql("SELECT gst_percent, further_tax_percent FROM tax_profiles WHERE id=1")[0]
    post(s, '/modules/sales/invoice_save.php', d0 | {'lines[0][gst_percent]': 50}); t = sql("SELECT tax_amount FROM invoices ORDER BY id DESC LIMIT 1")[0]
    ok('C23 tax comes from the sale tax profile on the server', abs(float(t[0]) - round(200 * (float(tp[0]) + float(tp[1])) / 100, 2)) < 0.02, f"{t} profile {tp}")
    # PR WHT reversal
    b = bal(); q, f = qp(s, P, 10, 60, supp=1); dq = d(b, bal()); b = bal(); f = preturn(s, 1, P, 4, q); dr = d(b, bal())
    ok('C24 FIN-M2 purchase return reverses WHT pro-rata (Dr 2150)', dr.get('2150', 0) > 0 and abs(dr.get('2150', 0) + round(dq.get('2150', 0) * 0.4, 2)) <= 0.01, f"QP {dq} PR {dr} {f}")
    # CN/DN whitelist
    def note(t, e, eid, code): return flash(s, post(s, '/modules/accounting/credit_debit_notes.php', {'type': t, 'entity_type': e, 'entity_id': eid, 'offset_account_id': acc(code), 'note_date': TODAY, 'amount': 5, 'reason': 'x'}))
    bad_ = [note('credit_note', 'customer', 2, '1000'), note('debit_note', 'supplier', 1, '3100'), note('credit_note', 'customer', 2, '2100'), note('debit_note', 'customer', 2, EC)]
    good = [note('credit_note', 'customer', 2, '6100'), note('debit_note', 'supplier', 1, '5000')]
    ok('C25 FIN-H4 CN/DN with Cash, 3100, 2100, wallet refused; 6100 / 5000 accepted', all('cannot be used' in ' '.join(x) for x in bad_) and all('cannot' not in ' '.join(x) for x in good), json.dumps(bad_ + good)[:500])
    bad = {k: v for k, v in integrity().items() if v}; dr = drift()
    ok('C26 integrity clean, drift 0', not bad and all(abs(v) < 0.00005 for v in dr.values()), f"{bad} {dr}")


def phase_D():
    global PH
    PH = "D"
    def N(): return __import__('secrets').token_hex(16)
    s = owner()
    post(s, '/modules/accounting/bank_save.php', {'bank_name': 'Easypaisa', 'account_type': 'mobile_wallet', 'opening_balance': 2000, 'opening_date': TODAY})
    E = int(one("SELECT id FROM bank_accounts WHERE company_id=1 AND bank_name='Easypaisa'")); EC = one(f"SELECT a.account_code FROM bank_accounts b JOIN chart_of_accounts a ON a.id=b.account_id WHERE b.id={E}")
    P = mkprod(s, 'VoidP', 50, 100); opening(s, P, 20, 50)
    def tie(): return abs(gl('1300') - stockval()) < 0.00005
    # D1 QP void (wallet-paid walk-in)
    w0, q0, a0 = gl(EC), qoh(P), avg(P)
    post(s, '/modules/purchases/quick_purchase_save.php', {'supplier_id': '', 'warehouse_id': 1, 'purchase_date': TODAY, 'paid_from': f'b:{E}', 'lines[0][product_id]': P, 'lines[0][qty]': 10, 'lines[0][unit_cost]': 80, 'lines[0][line_uom]': 'base'})
    q = int(one("SELECT MAX(id) FROM quick_purchases")); mid = (gl(EC), qoh(P), avg(P))
    f = flash(s, post(s, '/modules/purchases/quick_purchase_void.php', {'id': q}))
    ok('D1 T1-H2 void wallet-paid QP: wallet, stock and average restored; status void; GL tie', abs(gl(EC) - w0) < 0.005 and qoh(P) == q0 and abs(avg(P) - a0) < 0.00005 and one(f"SELECT status FROM quick_purchases WHERE id={q}") == 'void' and tie(), f"{f} mid {mid} avg {avg(P)}")
    ok('D2 QP void audited and linked to its reversal JE', int(one(f"SELECT COUNT(*) FROM audit_logs WHERE action='quick_purchase_void' AND entity_id={q}")) == 1 and one(f"SELECT void_je_id FROM quick_purchases WHERE id={q}") not in (None, 'NULL'))
    f = flash(s, post(s, '/modules/purchases/quick_purchase_void.php', {'id': q})); ok('D3 voiding twice refused', 'already void' in ' '.join(f), str(f))
    ap0 = gl('2000'); q2, _ = qp(s, P, 4, 70, supp=1); sale(s, P, 22, 100)
    f = flash(s, post(s, '/modules/purchases/quick_purchase_void.php', {'id': q2}))
    ok('D4 void refused when the purchased stock was partly sold', 'cannot be voided' in ' '.join(f) and one(f"SELECT status FROM quick_purchases WHERE id={q2}") == 'posted', str(f))
    q3, _ = qp(s, P, 5, 70, supp=1); f = flash(s, post(s, '/modules/purchases/quick_purchase_void.php', {'id': q3}))
    ok('D5 supplier (credit) QP void restores AP exactly', abs(gl('2000') - (ap0 - 280)) < 0.005 and tie(), f"{f} AP {gl('2000')} ap0 {ap0}")
    # D6 receipt reversal of a FIFO group
    post(s, '/modules/customers/save.php', {'action': 'create', 'name': 'FIFO Cust', 'phone': '03009998887', 'opening_balance': 0}); FC = one("SELECT id FROM customers WHERE name='FIFO Cust'")
    iA, _ = sale(s, P, 1, 300, cust=FC, mode='credit'); iB, _ = sale(s, P, 1, 200, cust=FC, mode='credit')
    c0 = f1(f"SELECT balance FROM customers WHERE id={FC}"); w1 = gl(EC)
    post(s, '/modules/sales/standalone_payment_save.php', {'customer_id': FC, 'invoice_id': iA, 'amount': 400, 'payment_date': TODAY, 'method': 'bank_transfer', 'bank_account_id': E})
    pB = one(f"SELECT id FROM payments WHERE invoice_id={iB} AND status='active' ORDER BY id DESC LIMIT 1")
    grp = int(one(f"SELECT COUNT(*) FROM payments WHERE voucher_id=(SELECT voucher_id FROM payments WHERE id={pB})"))
    f = flash(s, post(s, '/modules/sales/payment_reverse.php', {'payment_id': pB, 'invoice_id': iB}))
    st = sql(f"SELECT id, amount_paid, balance_due, status FROM invoices WHERE id IN ({iA},{iB}) ORDER BY id")
    ok('D6 T1-M7 reversing one line reverses the whole FIFO receipt (both invoices re-opened, wallet and customer restored)',
       all(float(r[1]) == 0 for r in st) and abs(f1(f"SELECT balance FROM customers WHERE id={FC}") - c0) < 0.005 and abs(gl(EC) - w1) < 0.005 and grp >= 2, f"{f} {st} group {grp}")
    ok('D7 payments marked voided (not deleted) with void_je_id', int(one(f"SELECT COUNT(*) FROM payments WHERE voucher_id=(SELECT voucher_id FROM payments WHERE id={pB}) AND status='voided' AND void_je_id IS NOT NULL")) == grp)
    f = void(s, iA); ok('D8 after reversal the credit invoice can be voided', one(f"SELECT status FROM invoices WHERE id={iA}") == 'void', str(f))
    # D9 instant-paid named invoice void → payments soft-voided, settlement found by invoice_id
    iC, _ = sale(s, P, 1, 100, cust=2, mode='bank', bank=E); w2 = gl(EC); f = void(s, iC)
    ok('D9 FIN-M5 void of paid named invoice: payments kept as voided, wallet reversed via invoice_id link', one(f"SELECT COUNT(*) FROM payments WHERE invoice_id={iC} AND status='voided'") == '1' and abs(gl(EC) - (w2 - 100)) < 0.005, str(f))
    ok('D10 invoice_view shows the reversed payment', 'Reversed' in s.get(B + f'/modules/sales/invoice_view.php?id={iC}').text)
    # D11 cancel draft
    qp(s, P, 20, 50); iD, _ = sale(s, P, 3, 100, cust=2, mode='credit'); ii = one(f"SELECT id FROM invoice_items WHERE invoice_id={iD}")
    post(s, '/modules/sales/return_create.php', {'invoice_id': iD, f'items[{ii}][qty]': 2}); sr = one(f"SELECT MAX(id) FROM sales_returns WHERE invoice_id={iD}")
    r1 = f1(f"SELECT returned_qty FROM invoice_items WHERE id={ii}")
    f = flash(s, post(s, f'/modules/sales/return_view.php?id={sr}', {'cancel_draft': 1}))
    ok('D11 T1-M5 cancel draft: status cancelled, reserved qty released', one(f"SELECT status FROM sales_returns WHERE id={sr}") == 'cancelled' and r1 == 2 and f1(f"SELECT returned_qty FROM invoice_items WHERE id={ii}") == 0, str(f))
    f = void(s, iD); ok('D12 invoice voidable after the draft was cancelled', one(f"SELECT status FROM invoices WHERE id={iD}") == 'void', str(f))
    # D13 nonces
    def inv_post(n):
        return post(s, '/modules/sales/invoice_save.php', {'customer_id': '', 'warehouse_id': 1, 'invoice_date': TODAY, 'payment_mode': 'cash', 'form_nonce': n, 'lines[0][product_id]': P, 'lines[0][qty]': 1, 'lines[0][unit_price]': 100, 'lines[0][line_uom]': 'base'})
    n = N(); c = int(one("SELECT COUNT(*) FROM invoices")); inv_post(n); r = inv_post(n); f = flash(s, r)
    ok('D13 T1-M6 invoice double-submit with the same nonce → 1 invoice, clean message', int(one("SELECT COUNT(*) FROM invoices")) == c + 1 and 'already submitted' in ' '.join(f), str(f))
    n = N(); c = int(one("SELECT COUNT(*) FROM payments WHERE supplier_id=1"))
    for _ in range(2): r = post(s, '/modules/purchases/supplier_payment_save.php', {'supplier_id': 1, 'amount': 7, 'payment_date': TODAY, 'method': 'cash', 'form_nonce': n})
    ok('D14 supplier payment double-submit → 1 payment', int(one("SELECT COUNT(*) FROM payments WHERE supplier_id=1")) == c + 1, str(flash(s, r)))
    for path, data, tbl in (('/modules/purchases/quick_purchase_save.php', {'supplier_id': '', 'warehouse_id': 1, 'purchase_date': TODAY, 'lines[0][product_id]': P, 'lines[0][qty]': 1, 'lines[0][unit_cost]': 50, 'lines[0][line_uom]': 'base'}, 'quick_purchases'),
                            ('/modules/sales/standalone_payment_save.php', {'customer_id': 2, 'amount': 5, 'payment_date': TODAY, 'method': 'cash'}, 'cash_bank_vouchers'),
                            ('/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 3, 'expense_account_id': acc('6150'), 'paid_from': '1000'}, 'cash_bank_vouchers')):
        n = N(); c = int(one(f"SELECT COUNT(*) FROM {tbl}")); post(s, path, data | {'form_nonce': n}); post(s, path, data | {'form_nonce': n})
        ok(f'D15 nonce blocks replay on {path.split("/")[-1]}', int(one(f"SELECT COUNT(*) FROM {tbl}")) == c + 1)
    ok('D16 money forms carry a nonce', all('name="form_nonce"' in s.get(B + p).text for p in ('/modules/sales/invoice_new.php', '/modules/purchases/quick_purchase.php', '/modules/sales/standalone_payment.php', '/modules/purchases/supplier_payment.php', '/modules/accounting/vouchers.php')))
    # D17 forward-only lock + draft on locked date
    Y = (datetime.date.fromisoformat(TODAY) - datetime.timedelta(days=1)).isoformat()
    post(s, '/modules/accounting/cash_book.php', {'action': 'lock', 'date': TODAY})
    f = flash(s, post(s, '/modules/accounting/cash_book.php', {'action': 'lock', 'date': Y}))
    ok('D17 FIN-L5 Close Day cannot move backwards', one("SELECT books_locked_until FROM companies WHERE id=1") == TODAY and 'only move forward' in ' '.join(f), str(f))
    iE = one(f"SELECT MAX(id) FROM invoices WHERE customer_id=2 AND status<>'void'"); ii = one(f"SELECT id FROM invoice_items WHERE invoice_id={iE}")
    c = int(one("SELECT COUNT(*) FROM sales_returns")); f = flash(s, post(s, '/modules/sales/return_create.php', {'invoice_id': iE, f'items[{ii}][qty]': 1}))
    ok('D18 T1-M5 draft return refused on a closed date', int(one("SELECT COUNT(*) FROM sales_returns")) == c, str(f))
    SA = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php'); SA.t = tok(SA, B + '/admin/company_modules.php?id=1')
    T1F = [x[0] for x in sql("SELECT feature_key FROM package_features WHERE package_key='tier1'")]; T1M = json.loads(one("SELECT module_keys FROM packages WHERE `key`='tier1'"))
    def sa_save(feats): SA.post(B + '/admin/company_modules_save.php', data=[('csrf_token', SA.t), ('company_id', 1), ('package_key', 'tier1')] + [('modules[]', m) for m in T1M] + [('features[]', x) for x in feats])
    sa_save([x for x in T1F if x != 'day_close_lock']); sa_save(T1F)
    acts = [x[0] for x in sql("SELECT action FROM audit_logs WHERE company_id=1 AND action IN ('books_unlock','books_relock') ORDER BY id")]
    ok('D19 Super Admin switching day_close_lock OFF/ON with a lock logs books_unlock / books_relock', acts[-2:] == ['books_unlock', 'books_relock'], str(acts))
    post(s, '/modules/accounting/cash_book.php', {'action': 'unlock', 'reopen_to': ''})
    # D20 audit parity
    out = subprocess.run([PHP, os.path.join(ROOT, 'tests', 'check_audit_parity.php')], capture_output=True, text=True)
    ok('D20 FIN-M8 static audit parity: 0 unaudited JE callers', out.returncode == 0, out.stdout.strip().replace('\n', ' | '))
    c0 = int(one("SELECT COUNT(*) FROM audit_logs WHERE action IN ('customer_create','customer_opening_balance')"))
    post(s, '/modules/customers/save.php', {'action': 'create', 'name': 'Audit OB', 'phone': '03001234567', 'opening_balance': 250})
    cid_ = one("SELECT id FROM customers WHERE name='Audit OB'")
    post(s, '/modules/customers/opening_balance.php', {'customer_id': cid_, 'opening_balance': 300})
    ok('D21 customer create + opening-balance edit write audit rows', int(one("SELECT COUNT(*) FROM audit_logs WHERE action IN ('customer_create','customer_opening_balance')")) == c0 + 2)
    # D22 triggers
    def sqlerr(q):
        r = subprocess.run(['mysql', DB, '-e', q], capture_output=True, text=True); return r.returncode, (r.stderr.strip().splitlines() or [""])[-1][:160]
    e1 = sqlerr("UPDATE journal_entry_lines SET debit = debit + 1 WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM journal_entry_lines) x)")
    e2 = sqlerr("DELETE FROM stock_ledger WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM stock_ledger) x)")
    e3 = sqlerr("UPDATE journal_entries SET entry_date = '2020-01-01' WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM journal_entries) x)")
    e4 = sqlerr("DELETE FROM journal_entries WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM journal_entries) x)")
    ok('D22 FIN-L10 triggers block line edits, stock-ledger deletes, JE date edits and JE deletes', all(e[0] != 0 and ('immutable' in e[1] or 'cannot be deleted' in e[1]) for e in (e1, e2, e3, e4)), str([e1, e2, e3, e4]))
    jid = one("SELECT MAX(id) FROM journal_entries WHERE manifest_id IS NULL")
    MF = sql("SELECT id FROM delivery_manifests ORDER BY id LIMIT 2") if one("SHOW TABLES LIKE 'delivery_manifests'") else sql("SELECT id FROM manifests ORDER BY id LIMIT 2")
    e5 = sqlerr(f"UPDATE journal_entries SET manifest_id = {MF[0][0]} WHERE id = {jid}"); e6 = sqlerr(f"UPDATE journal_entries SET manifest_id = {MF[1][0]} WHERE id = {jid}")
    ok('D23 one-time manifest link allowed, a second change blocked', e5[0] == 0 and e6[0] != 0, str([e5, e6]))
    sql(f"SET @mdms_allow_system_op = 1; UPDATE journal_entries SET manifest_id = NULL WHERE id = {jid}")
    # D24 company delete with triggers active
    g = requests.Session(); tkn = tok(g, B + '/auth/onboarding.php?plan=tier1')
    g.post(B + '/auth/onboarding.php?plan=tier1', data={'csrf_token': tkn, 'name': 'Del Test', 'email': 'del@t.pk', 'company': 'Delete Me Shop', 'plan': 'tier1', 'password': 'Shop@12345', 'terms': 1})
    dc = int(one("SELECT company_id FROM users WHERE email='del@t.pk'")); d = login('del@t.pk', 'Shop@12345')
    pp = mkprod.__wrapped__(d) if hasattr(mkprod, '__wrapped__') else None
    post(d, '/modules/products/save.php', {'action': 'create', 'name': 'DelP', 'sku': 'DEL-1', 'base_uom_id': one(f"SELECT id FROM units_of_measure WHERE company_id={dc} LIMIT 1"), 'sale_price': 10, 'cost_price': 5, 'price_basis': 'base', 'is_active': 1})
    dp = one(f"SELECT id FROM products WHERE company_id={dc}"); post(d, '/modules/inventory/index.php', {'action': 'opening', 'product_id': dp, 'qty': 3, 'unit_cost': 5})
    had = int(one(f"SELECT COUNT(*) FROM journal_entries WHERE company_id={dc}"))
    SA.t = tok(SA, B + f'/admin/company_modules.php?id={dc}')
    SA.post(B + '/admin/company_delete.php', data={'csrf_token': SA.t, 'company_id': dc, 'id': dc, 'confirm': 'DELETE', 'confirm_name': 'Delete Me Shop'})
    ok('D24 Super Admin tenant delete still works with triggers active', had > 0 and int(one(f"SELECT COUNT(*) FROM companies WHERE id={dc}")) == 0 and int(one(f"SELECT COUNT(*) FROM journal_entries WHERE company_id={dc}")) == 0, f"had {had} left {one(f'SELECT COUNT(*) FROM companies WHERE id={dc}')}")
    bad = {k: v for k, v in integrity().items() if v}; dr = drift()
    ok('D25 integrity clean, drift 0', not bad and all(abs(v) < 0.00005 for v in dr.values()), f"{bad} {dr}")


def phase_E():
    global PH
    PH = "E"
    custom_profile(off=('allow_negative_stock',)); sql("UPDATE company_modules SET is_active=0 WHERE company_id=1 AND module_key='fleet'")
    s = owner()
    def txt(u): return re.sub(r'\s+', ' ', H.unescape(re.sub(r'<script[\s\S]*?</script>|<style[\s\S]*?</style>|<[^>]+>', ' ', s.get(B + u).text)))
    # activity: wallet opened in period, contra, cash sale, cash purchase, drawings
    post(s, '/modules/accounting/bank_save.php', {'bank_name': 'Easypaisa', 'account_type': 'mobile_wallet', 'opening_balance': 3000, 'opening_date': TODAY})
    P = mkprod(s, 'CfP', 40, 100); opening(s, P, 10, 40)
    sale(s, P, 3, 100); qp(s, P, 5, 44)
    post(s, '/modules/accounting/bank_transfer.php', {'from': 'cash', 'to': 'bank', 'amount': 50, 'transfer_date': TODAY})
    post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'drawings', 'voucher_date': TODAY, 'amount': 120, 'paid_from': '1000'})
    def bs(d):
        t = s.get(B + f'/modules/accounting/balance_sheet.php?as_of={d}').text; x = H.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' | ', t)))
        return t, x
    for d in ('2026-10-31', TODAY):
        t, x = bs(d)
        ar = re.search(r'Accounts Receivable \(customers who owe you\)[ |]+([-\d,\.]+)', x); ca = re.search(r'Customer Advances \(you owe customers\)[ |]+([-\d,\.]+)', x)
        ok(f'E1 FIN-M6 Balance Sheet {d}: balanced, AR not negative, customer advances shown as a liability', 'alert-success' in t and 'alert-danger' not in t.split('Total Liabilities')[-1]
           and ar and not ar.group(1).startswith('-') and ca and float(ca.group(1).replace(',', '')) > 0, f"AR {ar and ar.group(1)} adv {ca and ca.group(1)}")
    sup_bal = f1("SELECT balance FROM suppliers WHERE id=1")   # v13.6 N-6: make supplier abc an advance (pay balance + 75)
    if sup_bal > -0.005:
        post(s, '/modules/purchases/supplier_payment_save.php', {'supplier_id': 1, 'amount': round(sup_bal + 75, 2), 'payment_date': TODAY, 'method': 'cash'})
    x = bs(TODAY)[1]; sa = re.search(r'Supplier Advances \(suppliers owe you\)[ |]+([-\d,\.]+)', x)
    ok('E2 supplier advance shown as an asset (Demo Traders supplier abc)', sa and float(sa.group(1).replace(',', '')) > 0, sa and sa.group(1))
    re_ = re.search(r'Net Income Roll-up\)[ |]+([-\d,\.]+)', x)
    pl = s.get(B + f'/modules/accounting/profit_and_loss.php?start_date=2000-01-01&end_date={TODAY}').text
    pln = re.findall(r'fs-4 mb-2"[^>]*>\s*<span>[^<]*</span>\s*<span>([-\d,\.]+)</span>', pl)
    ok('E3 Balance Sheet retained earnings = P&L since first entry', re_ and pln and re_.group(1) == pln[-1], f"{re_ and re_.group(1)} vs {pln[-1:]}")
    ok('E4 FIN-L8 P&L label "Sales (Net of Discounts)"', 'Sales (Net of Discounts)' in pl and 'Gross Sales' not in pl)
    plo = txt('/modules/accounting/profit_and_loss.php?start_date=2026-10-01&end_date=2026-10-31')
    cogs_sec = plo.split('Cost of Goods Sold')[1].split('Gross Profit')[0] if 'Cost of Goods Sold' in plo and 'Gross Profit' in plo else ''
    ok('E5 FIN-L2 legacy 6200 shown under Cost of Goods Sold (not operating expenses)', '6200' in cogs_sec, cogs_sec[:200])
    dash = s.get(B + '/modules/dashboard/index.php').text
    dt = re.findall(r'id="kpiProfit_today">([^<]+)<', dash); plt = s.get(B + f'/modules/accounting/profit_and_loss.php?start_date={TODAY}&end_date={TODAY}').text
    ok('E6 Dashboard today = P&L today', dt and pln and dt[0].replace('PKR', '').strip() == re.findall(r'fs-4 mb-2"[^>]*>\s*<span>[^<]*</span>\s*<span>([-\d,\.]+)</span>', plt)[-1], f"{dt} {re.findall(r'fs-4 mb-2[^>]*>\s*<span>[^<]*</span>\s*<span>([-\d,.]+)</span>', plt)[-1:]}")
    for a, b in (('2026-09-01', TODAY), ('2026-10-01', '2026-10-31'), (TODAY, TODAY)):
        cf = s.get(B + f'/modules/accounting/cash_flow.php?start_date={a}&end_date={b}').text
        n = lambda k: float(re.findall(rf'id="{k}">([^<]+)<', cf)[0].replace(',', ''))
        tt = re.sub(r'<script[\s\S]*?</script>|<style[\s\S]*?</style>', '', cf); body = H.unescape(re.sub(r'(\s*\|\s*)+', ' | ', re.sub(r'<[^>]+>', '|', tt)))
        body = body[body.find('Operating Activities'):body.find('Cash & Bank Balances')]
        ok(f'E7 FIN-M7 Cash Flow {a}→{b}: opening + net = closing (0.00)', abs(n('cashOpen') + n('netChange') - n('cashClose')) < 0.005, f"{n('cashOpen')} + {n('netChange')} = {n('cashClose')}")
        if b == TODAY and a == TODAY:
            ok('E8 today: no COGS / Inventory noise for the cash sale; 3100 opening not in Financing; wallet opening in opening cash',
               '[5000]' not in body and '[3100]' not in body and 'Opening balances of accounts added in this period' in cf, body[:400])
            sales = re.search(r'\[4000\][^|]*\| ([-\d,\.]+)', body); inv = re.search(r'\[1300\][^|]*\| ([-\d,\.]+)', body)
            ok('E9 cash sale shows as Sales +300, stock bought shows as Inventory −220', sales and float(sales.group(1).replace(',', '')) == 300 and inv and float(inv.group(1).replace(',', '')) == -220, f"{sales and sales.group(1)} {inv and inv.group(1)}")
    # statements
    st = s.get(B + '/modules/customers/statement.php?customer_id=1').text; stt = H.unescape(re.sub(r'<[^>]+>', ' ', st))
    ok('E10 T1-L2 no raw negative balance on the statement (Dr/Cr everywhere)', not re.search(r'-\s?[\d,]+\.\d\d', re.sub(r'<script[\s\S]*?</script>', '', stt)), re.findall(r'-\s?[\d,]+\.\d\d', stt)[:3])
    lh = re.search(r'class="[^"]*print-letterhead[^"]*"', st)   # v13.6 N-6: unified render_print_letterhead (mdms-print-letterhead)
    ok('E11 T1-L7 print letterhead present', lh and 'Demo Traders' in st[lh.start():lh.start() + 600])
    ok('E12 T1-M12 reminder hidden for an advance customer; Refund advance button shown', 'waReminderBtn' not in st and 'refundAdvanceBtn' in st)
    sql("UPDATE customers SET phone='03001234567' WHERE id=2"); st2 = s.get(B + '/modules/customers/statement.php?customer_id=2').text
    m = re.search(r'href="(https://wa\.me/[^"]+)"[^>]*id="waReminderBtn"', st2)
    ok('E13 reminder for a due customer with a valid number says "amount due" to 923001234567', m and 'wa.me/923001234567' in m.group(1) and 'amount%20due' in m.group(1), m and m.group(1)[:90])
    sql("UPDATE customers SET phone='23154' WHERE id=2"); st3 = s.get(B + '/modules/customers/statement.php?customer_id=2').text
    ok('E14 T1-U3 invalid phone → no reminder button', 'waReminderBtn' not in st3)
    i, _ = sale(s, P, 1, 100); v = s.get(B + f'/modules/sales/invoice_view.php?id={i}').text
    ok('E15 invoice share for a walk-in (no phone) opens the contact picker (wa.me/?text=)', 'https://wa.me/?text=' in v)
    bad = {k: v for k, v in integrity().items() if v}; dr = drift()
    ok('E16 drift 0', all(abs(v) < 0.00005 for v in dr.values()), f"{bad} {dr}")


def phase_F():
    global PH
    PH = "F"
    custom_profile(off=('allow_negative_stock',))
    def mkuser(n, email, keys):
        sql(f"INSERT INTO roles (company_id, name, is_system) VALUES (1, '{n}', 0)"); rid = one(f"SELECT id FROM roles WHERE company_id=1 AND name='{n}'")
        for k in keys: sql(f"INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT {rid}, id FROM permissions WHERE `key`='{k}'")
        sql(f"INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active) VALUES (1, '{n}', '{email}', 'Test@1234', 0, 1)")
        sql(f"INSERT INTO user_roles (user_id, role_id) SELECT id, {rid} FROM users WHERE email='{email}'")
        return login(email, 'Test@1234')
    s = owner()
    # ── F1 T1-H4 ──
    ok('F1 migration: 2 permissions exist; every pre-existing role with payments.create was backfilled',
       one("SELECT COUNT(*) FROM permissions WHERE `key` IN ('expenses.create','suppliers.payment.create')") == '2' and
       one("""SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE p.`key`='payments.create'
              AND rp.role_id NOT IN (SELECT y.role_id FROM role_permissions y JOIN permissions x ON x.id=y.permission_id WHERE x.`key`='expenses.create')""") == '0')
    c = mkuser('PayOnly', 'payonly@test.com', ['dashboard.view', 'invoices.view', 'invoices.create', 'customers.view', 'products.view', 'payments.view', 'payments.create'])
    r1 = post(c, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 10, 'paid_from': '1000', 'expense_account_id': acc('6000') or 0})
    r2 = c.get(B + '/modules/purchases/supplier_payment.php', allow_redirects=False)
    r3 = post(c, '/modules/purchases/supplier_payment_save.php', {'supplier_id': 1, 'amount': 5, 'payment_date': TODAY, 'payment_method': 'cash'})
    r4 = post(c, '/modules/accounting/voucher_save.php', {'voucher_type': 'payment', 'voucher_date': TODAY, 'amount': 5, 'entity_type': 'supplier', 'entity_id': 1, 'liquid': 'cash'})
    ok('F2 cashier with payments.create only: expense POST 403, supplier payment page/POST 403, voucher supplier payment 403',
       [r1.status_code, r2.status_code, r3.status_code, r4.status_code] == [403, 403, 403, 403], [r1.status_code, r2.status_code, r3.status_code, r4.status_code])
    side = c.get(B + '/modules/dashboard/index.php').text
    vp_r = c.get(B + '/modules/accounting/vouchers.php', allow_redirects=False)
    vp = vp_r.text
    ok('F3 cashier sidebar/vouchers hide expense + supplier payment (vouchers 403)',
       'supplier_payment.php' not in side and 'vouchers.php' not in side and vp_r.status_code == 403 and 'Record Expense' not in vp and 'tab=expense' not in vp and 'Supplier Payment</option>' not in vp,
       f'vouchers_http={vp_r.status_code}')
    cp = c.get(B + '/modules/sales/standalone_payment.php', allow_redirects=False)
    ok('F4 cashier still takes customer payments', cp.status_code == 200, cp.status_code)
    e = mkuser('ExpOnly', 'exp@test.com', ['dashboard.view', 'expenses.create', 'suppliers.payment.create', 'suppliers.view', 'purchases.view'])
    r5 = post(e, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 10, 'paid_from': '1000', 'expense_account_id': one("SELECT id FROM chart_of_accounts WHERE company_id=1 AND account_code LIKE '6%' AND account_code NOT IN ('6100','6200','6900') AND type='Expense' AND is_active=1 LIMIT 1")})
    ok('F5 role with expenses.create + suppliers.payment.create can reach both', r5.status_code in (200, 302) and e.get(B + '/modules/purchases/supplier_payment.php', allow_redirects=False).status_code == 200, r5.status_code)
    # ── stock_adjustments gate ──
    P = mkprod(s, 'FgP', 10, 20); opening(s, P, 5, 10)
    setflag('stock_adjustments', 0)
    inv = s.get(B + '/modules/inventory/index.php').text
    r = post(s, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': P, 'warehouse_id': 1, 'qty': 1, 'reason': 'damage', 'direction': 'out'})
    ok('F6 stock_adjustments OFF: Quick Adjustment hidden, POST 403, opening still offered', 'id="modeAdjust"' not in inv and 'id="modeOpening"' in inv and r.status_code == 403, r.status_code)
    setflag('stock_adjustments', 1)
    ok('F7 stock_adjustments ON: Quick Adjustment visible', 'id="modeAdjust"' in s.get(B + '/modules/inventory/index.php').text)
    # ── credit limit ──
    setflag('credit_limit_enforcement', 0)
    sql("UPDATE customers SET credit_limit=5000 WHERE id=1")
    ci = s.get(B + '/modules/customers/index.php?edit=1').text
    ok('F8 credit_limit OFF: column + field hidden', 'Credit Limit' not in ci and 'name="credit_limit"' not in ci)
    cu = sql("SELECT name,email,phone,address,is_active FROM customers WHERE id=1")[0]
    post(s, '/modules/customers/save.php', {'action': 'update', 'id': 1, 'name': cu[0], 'email': cu[1] or '', 'phone': cu[2] or '', 'address': cu[3] or '', 'is_active': cu[4], 'credit_limit': '1'})
    ok('F9 credit_limit OFF: edit keeps stored limit (5000), posted value ignored', f1("SELECT credit_limit FROM customers WHERE id=1") == 5000)
    rp = s.get(B + '/modules/roles/index.php?edit=' + one("SELECT id FROM roles WHERE company_id=1 AND name='PayOnly'")).text
    ok('F10 credit_limit OFF: customers.credit_override not offered on roles page', 'data-key="customers.credit_override"' not in rp)
    setflag('credit_limit_enforcement', 1)
    ok('F11 credit_limit ON: field + override back', 'name="credit_limit"' in s.get(B + '/modules/customers/index.php?edit=1').text and 'data-key="customers.credit_override"' in s.get(B + '/modules/roles/index.php?edit=' + one("SELECT id FROM roles WHERE company_id=1 AND name='PayOnly'")).text)
    # ── product form tax/disc/pack ──
    Box = int(one("SELECT p.id FROM products p JOIN product_uom_conversions c ON c.product_id=p.id WHERE p.company_id=1 LIMIT 1"))
    sql(f"UPDATE products SET sale_tax_profile_id=(SELECT id FROM tax_profiles WHERE company_id=1 AND side='sale' LIMIT 1), sale_discount_profile_id=(SELECT id FROM discount_profiles WHERE company_id=1 AND side='sale' LIMIT 1) WHERE id={Box}")
    before = sql(f"SELECT sale_tax_profile_id, sale_discount_profile_id, price_basis, (SELECT CONCAT(to_uom_id,'x',factor) FROM product_uom_conversions WHERE product_id={Box}) FROM products WHERE id={Box}")[0]
    for f in ('tax_columns_ui', 'discount_columns_ui', 'packaging_uom'): setflag(f, 0)
    pf = s.get(B + f'/modules/products/form.php?id={Box}').text
    ok('F12 Tier-1 style product form: no tax / discount / pack fields', all(k not in pf for k in ('sale_tax_profile_id', 'sale_discount_profile_id', 'purchase_tax_profile_id', 'pkg_uom_id', 'id="basisPkg"', 'Packaging UoM')))
    row = sql(f"SELECT name,sku,IFNULL(barcode,''),cost_price,sale_price,base_uom_id,IFNULL(category_id,'') FROM products WHERE id={Box}")[0]
    post(s, '/modules/products/save.php', {'action': 'update', 'id': Box, 'name': row[0], 'sku': row[1], 'barcode': row[2], 'cost_price': row[3], 'sale_price': row[4], 'base_uom_id': row[5], 'category_id': row[6], 'is_active': 1,
                                           'sale_tax_profile_id': '', 'price_basis': 'base'})
    after = sql(f"SELECT sale_tax_profile_id, sale_discount_profile_id, price_basis, (SELECT CONCAT(to_uom_id,'x',factor) FROM product_uom_conversions WHERE product_id={Box}) FROM products WHERE id={Box}")[0]
    ok('F13 edit with hidden fields keeps tax/discount profiles, price basis and pack conversion', before == after, f"{before} → {after}")
    post(s, '/modules/products/save.php', {'action': 'create', 'name': 'T1New', 'sku': 'T1NEW', 'barcode': '', 'base_uom_id': 1, 'sale_price': 50, 'cost_price': 30, 'is_active': 1,
                                           'sale_tax_profile_id': before[0], 'sale_discount_profile_id': before[1], 'price_basis': 'packaging', 'pkg_uom_id': 4, 'pkg_factor': 12})
    n = sql("SELECT purchase_tax_profile_id, sale_tax_profile_id, purchase_discount_profile_id, sale_discount_profile_id, price_basis, (SELECT COUNT(*) FROM product_uom_conversions c WHERE c.product_id=p.id) FROM products p WHERE company_id=1 AND sku='T1NEW'")[0]
    ok('F14 new product with hidden fields saves NULL profiles, base basis, no pack row (even if posted)', list(n) == ['NULL', 'NULL', 'NULL', 'NULL', 'base', '0'], n)
    opening(s, Box, 20, 0) if qoh(Box) < 5 else None
    iid, _ = sale(s, Box, 2, f1(f"SELECT sale_price FROM products WHERE id={Box}") / max(1, f1(f"SELECT factor FROM product_uom_conversions WHERE product_id={Box}")))
    ok('F15 legacy Box product still sells in base units with pack UI off', iid and f1(f"SELECT qty FROM invoice_items WHERE invoice_id={iid}") == 2, iid)
    for f in ('tax_columns_ui', 'discount_columns_ui', 'packaging_uom'): setflag(f, 1)
    pf = s.get(B + f'/modules/products/form.php?id={Box}').text
    ok('F16 flags ON: fields back', all(k in pf for k in ('sale_tax_profile_id', 'sale_discount_profile_id', 'pkg_uom_id', 'price_basis')))
    ok('F17 packaging_uom registered (products/feature), tier2+tier3 only', sql("SELECT module_key,category FROM feature_flags WHERE feature_key='packaging_uom'") == [['products', 'feature']]
       and sorted(r[0] for r in sql("SELECT package_key FROM package_features WHERE feature_key='packaging_uom'")) == ['tier2', 'tier3'])
    # ── product validation ──
    def psave(d):
        base = {'action': 'create', 'name': 'V' + d.get('sku', 'X'), 'sku': 'VX', 'barcode': '', 'base_uom_id': 1, 'sale_price': 1, 'cost_price': 1, 'is_active': 1}; base.update(d)
        return ' '.join(flash(s, post(s, '/modules/products/save.php', base, follow=True)))
    m1 = psave({'sku': row[1], 'name': 'DupSku'}); m2 = psave({'sku': 'NEGP', 'sale_price': -5}); m3 = psave({'sku': 'BADBC', 'barcode': 'ab'}); m4 = psave({'sku': 'BADBC2', 'barcode': 'ab cd!'})
    ok('F18 duplicate SKU friendly message', f'SKU {row[1]} is already used by another product.' in m1, m1)
    ok('F19 negative price rejected', 'cannot be negative' in m2 and one("SELECT COUNT(*) FROM products WHERE sku='NEGP'") == '0', m2)
    ok('F20 barcode must match ^[A-Za-z0-9-]{4,32}$', 'Barcode must be 4' in m3 and 'Barcode must be 4' in m4 and one("SELECT COUNT(*) FROM products WHERE sku IN ('BADBC','BADBC2')") == '0', m3)
    psave({'sku': 'GOODBC', 'barcode': 'AB-1234'}); ok('F21 valid barcode accepted', one("SELECT barcode FROM products WHERE sku='GOODBC'") == 'AB-1234')
    # ── fleet / procurement / print ──
    sql("UPDATE company_modules SET is_active=0 WHERE company_id=1 AND module_key='fleet'")
    r = post(s, '/modules/fleet/manifest_release.php', {'manifest_id': 1, 'invoice_id': 1})
    ok('F22 manifest_release with fleet OFF → 403', r.status_code == 403, r.status_code)
    sql("UPDATE company_modules SET is_active=1 WHERE company_id=1 AND module_key='fleet'")
    r = s.get(B + '/modules/procurement/index.php', allow_redirects=False)
    ok('F23 procurement/index.php redirects to Purchases', r.status_code == 302 and r.headers.get('Location', '').endswith('/modules/purchases/index.php'), r.status_code)
    setflag('print_format_thermal', 0)
    r1 = s.get(B + f'/modules/sales/invoice_print.php?id={iid}&format=thermal'); r2 = s.get(B + f'/modules/sales/invoice_print.php?id={iid}')
    ok('F24 print: disabled format requested → 403; no format → first enabled', r1.status_code == 403 and 'data-format="a4"' in r2.text.split('<head>')[0], [r1.status_code])
    setflag('print_format_thermal', 1)
    # ── ledger dedupe / labels ──
    side = s.get(B + '/modules/dashboard/index.php').text
    ok('F25 Accounting sidebar has no duplicate Customer/Supplier Ledger links', 'accounting/customer_ledger.php"' not in side and 'accounting/supplier_ledger.php"' not in side)
    ok('F26 customer_ledger.php follows customer_360_view', s.get(B + '/modules/accounting/customer_ledger.php?customer_id=1').status_code == 200)
    setflag('customer_360_view', 0); r = s.get(B + '/modules/accounting/customer_ledger.php?customer_id=1', allow_redirects=False); setflag('customer_360_view', 1)
    ok('F27 customer_360_view OFF → customer_ledger.php 403', r.status_code == 403, r.status_code)
    ok('F28 ledger flags removed from feature_flags / package_features / company_features',
       one("SELECT (SELECT COUNT(*) FROM feature_flags WHERE feature_key IN ('customer_ledger','supplier_ledger'))+(SELECT COUNT(*) FROM package_features WHERE feature_key IN ('customer_ledger','supplier_ledger'))+(SELECT COUNT(*) FROM company_features WHERE feature_key IN ('customer_ledger','supplier_ledger'))") == '0')
    ok('F29 labels', sql("SELECT name FROM feature_flags WHERE feature_key IN ('sales_orders','stock_adjustments') ORDER BY feature_key") == [['Sales Orders'], ['Stock Adjustments']])
    cf = subprocess.run([PHP, os.path.join(ROOT, 'tests', 'check_flags.php')], capture_output=True, text=True, env={**os.environ, 'MDMS_DB_NAME': DB}).stdout
    ok('F30 check_flags 0 phantoms', 'UNKNOWN' not in cf and 'FAIL' not in cf, cf[-200:])
    # ── opening balance flash / warnings / warehouse / roles ──
    r = post(s, '/modules/customers/opening_balance.php', {'customer_id': 0, 'opening_balance': 10}, follow=True)
    ok('F31 opening-balance error shows on the same page', 'Please select a valid customer' in r.text and 'Set Customer Opening Balance' in r.text)
    sql("UPDATE suppliers SET balance=balance WHERE id=1"); sb = f1("SELECT balance FROM suppliers WHERE id=1")
    su = (sql("SELECT name,IFNULL(email,'-'),IFNULL(phone,'-'),IFNULL(address,'-') FROM suppliers WHERE id=1")[0] + ['-'] * 4)[:4]; su = [x if x != '-' else '' for x in su]
    m = ' '.join(flash(s, post(s, '/modules/suppliers/save.php', {'action': 'update', 'id': 1, 'name': su[0], 'email': su[1], 'phone': su[2], 'address': su[3]}, follow=True)))
    ok('F32 Decision 2A: deactivating a supplier with a non-zero balance is refused', (abs(sb) < 0.005 or 'Cannot deactivate' in m) and one("SELECT is_active FROM suppliers WHERE id=1") == '1', m)
    sql("UPDATE customers SET phone='03009998887' WHERE id=2")
    m = ' '.join(flash(s, post(s, '/modules/customers/save.php', {'action': 'create', 'name': 'Dup Phone', 'phone': '03009998887', 'is_active': 1}, follow=True)))
    ok('F33 duplicate phone warns but creates', 'is also used by' in m and one("SELECT COUNT(*) FROM customers WHERE name='Dup Phone'") == '1', m)
    setflag('warehouse_multi', 0)
    ok('F34 invoice_view hides Warehouse line when warehouse_multi OFF', 'Warehouse:' not in s.get(B + f'/modules/sales/invoice_view.php?id={iid}').text)
    setflag('warehouse_multi', 1)
    ok('F35 invoice_view shows Warehouse line when ON', 'Warehouse:' in s.get(B + f'/modules/sales/invoice_view.php?id={iid}').text)
    rh = s.get(B + '/modules/roles/index.php?edit=' + one("SELECT id FROM roles WHERE company_id=1 AND name='PayOnly'")).text
    ok('F36 roles page uses plain area headings', 'Tier 2' not in rh and 'Business Management' not in rh and '>Accounts<' in rh and '>Purchases<' in rh)
    r = post(s, '/modules/sales/invoice_save.php', {'customer_id': '', 'warehouse_id': 1, 'invoice_date': TODAY, 'payment_mode': 'cash', 'lines[0][product_id]': P, 'lines[0][qty]': 999, 'lines[0][unit_price]': 20, 'lines[0][line_uom]': 'base'}, follow=True)
    ok('F37 friendly insufficient-stock message', 'Insufficient stock for "FgP": only' in H.unescape(r.text))
    bad = {k: v for k, v in integrity().items() if v}; dr = drift()
    ok('F38 integrity 0 + drift 0', not bad and all(abs(v) < 0.00005 for v in dr.values()), f"{bad} {dr}")


def phase_G():
    global PH
    PH = "G"
    custom_profile(off=('allow_negative_stock',))
    s = owner()
    ok('G1 32 legacy vouchers back-filled → 33 voucher journals linked (only the invoice-settled INV-00024 receipt stays journal-less by design)',
       int(one("SELECT COUNT(*) FROM cash_bank_vouchers v JOIN journal_entries je ON je.id=v.journal_entry_id AND je.reference_type='voucher' AND je.reference_id=v.id WHERE v.company_id=1")) >= 33   # v13.6 N-6: 33 legacy + engine-posted since
       and one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id=1 AND journal_entry_id IS NULL AND invoice_id IS NULL") == '0')
    ok('G2 1290 cleared to 0 by Dr 6900 / Cr 1290 650.91 on 2026-11-18', round(gl('1290'), 2) == 0 and
       one("SELECT COUNT(*) FROM journal_entries je JOIN journal_entry_lines l ON l.journal_entry_id=je.id JOIN chart_of_accounts a ON a.id=l.account_id WHERE je.reference_type='legacy_cleanup_v14' AND je.entry_date='2026-11-18' AND ((a.account_code='6900' AND l.debit=650.91) OR (a.account_code='1290' AND l.credit=650.91))") == '2')
    ok('G3 6200 cleared by Dr 6200 / Cr 3100 239.00', round(gl('6200'), 2) == 0 and
       one("SELECT COUNT(*) FROM journal_entries je JOIN journal_entry_lines l ON l.journal_entry_id=je.id JOIN chart_of_accounts a ON a.id=l.account_id WHERE je.reference_type='legacy_cleanup_v14' AND ((a.account_code='6200' AND l.debit=239) OR (a.account_code='3100' AND l.credit=239))") == '2')
    ok('G4 supplier payment #19 voided with audit; supplier balance unchanged', one("SELECT status FROM payments WHERE id=19") == 'voided' and audits('legacy_cleanup') == 3)
    ok('G5 books start 2026-11-19, lock 2026-11-18 (audited)', sql("SELECT books_start_date, books_locked_until FROM companies WHERE id=1") == [['2026-11-19', '2026-11-18']] and audits('books_lock') >= 1)
    pl_old = s.get(B + '/modules/accounting/profit_and_loss.php?start_date=2026-10-01&end_date=2026-10-31').text
    pl_new = s.get(B + f'/modules/accounting/profit_and_loss.php?start_date=2026-11-19&end_date={TODAY}').text
    ok('G6 banner on reports starting before 19-Nov, not after', 'booksStartBanner' in pl_old and 'booksStartBanner' not in pl_new)
    for u in ('trial_balance.php?start_date=2026-09-01&end_date=2026-12-31', 'cash_flow.php?start_date=2026-09-01', 'general_ledger.php?start_date=2026-09-01', 'cash_book.php?date=2026-10-01', 'balance_sheet.php?as_of=2026-11-01'):
        ok(f'G7 banner: {u.split("?")[0]}', 'booksStartBanner' in s.get(B + '/modules/accounting/' + u).text)
    r = post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': '2026-11-18', 'amount': 5, 'paid_from': '1000',
             'expense_account_id': one("SELECT id FROM chart_of_accounts WHERE company_id=1 AND account_code LIKE '6%' AND account_code NOT IN ('6100','6200','6900') AND type='Expense' AND is_active=1 LIMIT 1")}, follow=True)
    ok('G8 posting into the locked period (18-Nov) is refused', one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND entry_date='2026-11-18' AND reference_type<>'legacy_cleanup_v14'") == one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND entry_date='2026-11-18' AND reference_type<>'legacy_cleanup_v14'") and 'books are closed through' in r.text.lower())
    bs = s.get(B + '/modules/accounting/balance_sheet.php').text
    ok('G9 balance sheet balanced; TB ΣDr−ΣCr = 0', 'alert-success' in bs and abs(f1("SELECT SUM(debit-credit) FROM journal_entry_lines WHERE company_id=1")) < 0.00005)
    bad = {k: v for k, v in integrity().items() if v}; orp = {k: v for k, v in orphans().items() if v}; dr = drift()
    ok('G10 integrity 0, orphans 0, drift 0', not bad and not orp and all(abs(v) < 0.00005 for v in dr.values()), f"{bad} {orp} {dr}")
    before = one("SELECT COUNT(*) FROM journal_entries"); 
    with open(os.path.join(ROOT, 'database', 'remediation_v14.sql'), 'rb') as _f:
        r = subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', DB], stdin=_f, capture_output=True, text=True, encoding='utf-8', errors='replace')
    ok('G11 re-running remediation_v14 is a no-op for the clean-up (no new JEs, lock unchanged)', r.returncode == 0 and one("SELECT COUNT(*) FROM journal_entries") == before
       and audits('legacy_cleanup') == 3, r.stderr[:200])



if __name__ == '__main__':
    args = sys.argv[1:]; reset = None
    if '--reset' in args:
        i = args.index('--reset'); reset = args[i + 1]; args = args[:i] + args[i + 2:]
    phases = [a.upper() for a in args] or list('ABCDEFG')
    for p in phases:
        if reset: subprocess.run(reset, shell=True, check=True, stdout=subprocess.DEVNULL)
        print(f'\n══ Phase {p} ══'); globals()['phase_' + p]()
    n = sum(1 for r in R if r[1])
    print(f"\n{n}/{len(R)} passed")
    json.dump(R, open(os.path.join(ROOT, 'regression_suite', 'v14_results.json'), 'w'), indent=1)
    sys.exit(0 if n == len(R) else 1)
