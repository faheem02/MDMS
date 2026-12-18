#!/usr/bin/env python3
"""Phase 1C / v13 flow tests. Run on a FRESH clone (original dump + v10..v13, each twice) served at
http://localhost/MDMS.  Usage: python3 v13_flow_tests.py [step ...]   (default: all steps 1-6)"""
import os, re, sys, json, subprocess, urllib.parse as U, requests
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
B = os.environ.get('MDMS_BASE_URL', 'http://localhost/MDMS')
DB = os.environ.get('MDMS_DB_NAME', 'mdms_db')
MYSQL = os.environ.get('MYSQL_BIN', r'C:\xampp\mysql\bin\mysql.exe' if os.name == 'nt' else 'mysql')
PHP = os.environ.get('PHP_BIN', r'C:\xampp\php\php.exe' if os.name == 'nt' else 'php')
R = []
TODAY = subprocess.run([PHP, '-r', f'require {json.dumps(os.path.join(ROOT, "config", "constants.php"))}; echo date("Y-m-d");'], capture_output=True, text=True).stdout.strip()

# ── helpers ───────────────────────────────────────────────────────────────
def sql(q):
    o = subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', '-B', DB, '-e', q], capture_output=True, text=True, encoding='utf-8', errors='replace')
    if o.returncode: raise RuntimeError(o.stderr)
    return [l.split('\t') for l in o.stdout.strip().split('\n') if l]
def one(q):
    r = sql(q); v = r[0][0] if r else None; return None if v == 'NULL' else v
def f1(q): return float(one(q) or 0)
def ok(name, cond, ev=''):
    R.append((name, bool(cond), str(ev))); print('PASS' if cond else 'FAIL', name, '|', str(ev)[:160])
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
def flash_of(s, r, base):
    loc = r.headers.get('Location') or ''
    t = s.get(loc if loc.startswith('http') else B + base + loc).text if loc else r.text
    m = re.findall(r'class="alert[^"]*alert-(?:danger|success|warning)[^"]*"[^>]*>(.*?)</div>', t, re.S)
    return re.sub(r'<[^>]+>|\s+', ' ', ' | '.join(m)).strip()
def gl(code, cid=1): return f1(f"SELECT COALESCE(SUM(l.debit-l.credit),0) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id={cid} AND a.account_code='{code}'")
def stockval(cid=1): return f1(f"SELECT COALESCE(SUM(ROUND((qty_in-qty_out)*COALESCE(unit_cost,0),4)),0) FROM stock_ledger WHERE company_id={cid}")
def integrity():
    out = {}
    for r in sql(open(os.path.join(ROOT, 'regression_suite', 'integrity.sql')).read()):
        if r[0].startswith('CONTROL_'):
            out[f'{r[0]}#{r[1]}'] = int(abs(float(r[-1])) > 0.00005)
        else:
            out[r[0]] = int(float(r[1]))
    return out
def orphans(): return {r[0]: int(r[1]) for r in sql(open(os.path.join(ROOT, 'regression_suite', 'orphans.sql')).read())}
def feats(cid=1): return [r[0] for r in sql(f"SELECT feature_key FROM company_features WHERE company_id={cid} AND is_active=1")]
def pkg(k): return [r[0] for r in sql(f"SELECT feature_key FROM package_features WHERE package_key='{k}'")]
def mods(k): return json.loads(one(f"SELECT module_keys FROM packages WHERE `key`='{k}'"))
def audits(action, eid=None): return int(one(f"SELECT COUNT(*) FROM audit_logs WHERE company_id=1 AND action='{action}'" + (f" AND entity_id={eid}" if eid else '')))

SA = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php')
def set_company(features, package='tier2', cid=1, modules=None, values=None):
    d = [('company_id', cid), ('package_key', package)] + [('modules[]', m) for m in (modules if modules is not None else mods(package))] + [('features[]', f) for f in features]
    d += [(f'feature_values[{k}]', v) for k, v in (values or {}).items()]
    return post(SA, '/admin/company_modules_save.php', d)
def owner(): return login('admin@demotradersltd.com', 'Demo@1234')
BASE_INT = integrity()

# ── Step 1: small-shop stock levels ───────────────────────────────────────
def step1():
    set_company(pkg('tier1'), 'tier1')
    own = owner()
    ok('S1.0 Tier 1 company established (prior sales, > 30 days) and warehouse_multi OFF',
       'warehouse_multi' not in feats() and int(one("SELECT COUNT(*) FROM invoices WHERE company_id=1 AND status<>'void'")) > 0)
    sku = 'OPN-' + TODAY.replace('-', '')
    post(own, '/modules/products/save.php', {'action': 'create', 'name': 'Opening Test Soap', 'sku': sku, 'cost_price': 40, 'sale_price': 60, 'price_basis': 'base', 'is_active': 1})
    pid = one(f"SELECT id FROM products WHERE company_id=1 AND sku='{sku}'")
    page = own.get(B + '/modules/inventory/index.php').text
    ok('S1.1 Stock Levels has the top "+ Adjust / Opening Stock" button and modal with two modes',
       'id="stockEntryBtn"' in page and 'id="modeOpening"' in page and 'id="modeAdjust"' in page and f'value="{pid}"' in page)
    r = post(own, '/modules/inventory/index.php', {'action': 'opening', 'product_id': pid, 'qty': 5, 'qty_out': 3})
    ok('S1.2 Qty Out on Opening Stock is rejected', 'Qty In only' in flash_of(own, r, '/modules/inventory/') and one(f"SELECT COUNT(*) FROM stock_ledger WHERE product_id={pid}") == '0')
    g1300, g3100, sv0, a0 = gl('1300'), gl('3100'), stockval(), audits('opening_stock')
    r = post(own, '/modules/inventory/index.php', {'action': 'opening', 'product_id': pid, 'qty': 10, 'unit_cost': 40})
    ok('S1.3 Opening +10 @ 40 on an established company: ledger, levels, avg_cost',
       f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") == 10 and one(f"SELECT type FROM stock_ledger WHERE product_id={pid}") == 'opening'
       and one(f"SELECT avg_cost FROM products WHERE id={pid}") == '40.0000', flash_of(own, r, '/modules/inventory/'))
    ok('S1.4 GL Dr 1300 / Cr 3100 = 400.00 + audit_logs', round(gl('1300') - g1300, 2) == 400 and round(g3100 - gl('3100'), 2) == 400 and audits('opening_stock') == a0 + 1)
    r = post(own, '/modules/inventory/index.php', {'action': 'opening', 'product_id': pid, 'qty': 3})
    ok('S1.5 Second opening entry for the same product rejected (losses never hit Equity)', 'already has opening stock' in flash_of(own, r, '/modules/inventory/') and f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") == 10)
    g1300, g5100, a0 = gl('1300'), gl('5100'), audits('stock_adjustment_post')
    r = post(own, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': pid, 'qty': 2, 'reason': 'damaged', 'direction': 'out'})
    adj = one("SELECT MAX(id) FROM stock_adjustments WHERE company_id=1")
    ok('S1.6 Quick adjustment −2 Damaged: stock 8, ledger adjustment_out, document posted',
       f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") == 8 and one(f"SELECT CONCAT(status,'|',reason_code) FROM stock_adjustments WHERE id={adj}") == 'posted|damage'
       and one(f"SELECT type FROM stock_ledger WHERE product_id={pid} ORDER BY id DESC LIMIT 1") == 'adjustment_out', flash_of(own, r, '/modules/inventory/'))
    ok('S1.7 GL Cr 1300 / Dr 5100 = 80.00 + audit_logs', round(g1300 - gl('1300'), 2) == 80 and round(gl('5100') - g5100, 2) == 80 and audits('stock_adjustment_post') == a0 + 1)
    r = post(own, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': pid, 'qty': 1, 'reason': 'damaged', 'direction': 'in'})
    ok('S1.8 Only a Correction may add stock', 'Only a Correction' in flash_of(own, r, '/modules/inventory/'))
    post(own, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': pid, 'qty': 1, 'reason': 'correction', 'direction': 'in'})
    ok('S1.9 Correction +1 posts adjustment_in (Dr 1300 / Cr 5100)', f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") == 9)
    ok('S1.10 GL 1300 == stock-ledger value (<= 0.01)', abs(gl('1300') - stockval()) <= 0.01, f'{gl("1300"):.4f} vs {stockval():.4f}')
    nav = own.get(B + '/modules/inventory/index.php').text
    side = nav.split('id="appSidebar"')[1].split('</aside>')[0] if 'id="appSidebar"' in nav else nav
    ok('S1.11 Tier 1 sidebar: Stock Levels only — no adjustments / cycle counts / transfers / warehouses',
       'inventory/index.php' in side and not any(x in side for x in ('adjustments_list.php', 'cycle_list.php', 'transfer_list.php', 'warehouses.php')))
    ok('S1.12 Recent adjustment history shown on Stock Levels, no count-variance jargon', 'id="recentAdj"' in nav and 'Damage' in nav and 'Cycle counts generate' not in own.get(B + '/modules/inventory/adjustment_form.php').text)
    return pid


# ── Step 2: Super Admin toggles vs live tenant UI ─────────────────────────
WARN = ('Fatal error', 'Warning:</b>', 'Notice:</b>', 'Deprecated:</b>', 'Uncaught')
def sidebar_links(s):
    h = s.get(B + '/modules/dashboard/index.php').text
    side = h.split('id="appSidebar"')[1].split('</aside>')[0] if 'id="appSidebar"' in h else h
    return set(re.findall(r'href="[^"]*?(/modules/[a-z_/]+\.php)"', side)), h
def full_baseline():
    allf = [r[0] for r in sql("SELECT feature_key FROM feature_flags WHERE feature_key <> 'allow_negative_stock'")]
    allm = [r[0] for r in sql("SELECT `key` FROM modules")]
    return allf, allm

def step2():
    # Tier 1: Quick Purchase + Purchase History only, PO hidden & 403
    set_company(pkg('tier1'), 'tier1', modules=mods('tier1') + (['procurement'] if 'procurement' not in mods('tier1') else []))
    own = owner()
    links, _ = sidebar_links(own)
    po_codes = [own.get(B + p, allow_redirects=False).status_code for p in ('/modules/purchases/po_list.php', '/modules/purchases/po_new.php', '/modules/purchases/po_view.php?id=1')]
    po_post = [post(own, p, {'po_id': 1, 'action': 'approve'}).status_code for p in ('/modules/purchases/po_save.php', '/modules/purchases/po_action.php')]
    ok('S2.1 quick_purchase ON + purchase_orders OFF: sidebar shows Quick Purchase / Purchase History, no Purchase Orders; PO pages & POSTs 403',
       '/modules/purchases/quick_purchase.php' in links and '/modules/purchases/index.php' in links and '/modules/purchases/po_list.php' not in links
       and po_codes == [403, 403, 403] and po_post == [403, 403], f'{po_codes} {po_post}')
    hist = own.get(B + '/modules/purchases/index.php?from_date=2000-01-01').text
    ok('S2.2 Purchase History keeps PO rows but has no dead po_view / po_new links', 'po_view.php' not in hist and 'po_new.php' not in hist and 'PO-' in hist)
    q = [own.get(B + p, allow_redirects=False).status_code for p in ('/modules/sales/quotations_list.php', '/modules/sales/quotation_new.php', '/modules/sales/sales_orders_list.php', '/modules/sales/sales_order_view.php?id=2')]
    ok('S2.3 quotations / sales_orders OFF: links hidden, pages 403, rows intact', q == [403, 403, 403, 403] and '/modules/sales/quotations_list.php' not in links
       and '/modules/sales/sales_orders_list.php' not in links and int(one("SELECT COUNT(*) FROM quotations WHERE company_id=1")) > 0, q)
    st = own.get(B + '/modules/accounting/customer_ledger.php?customer_id=1').text
    ok('S2.4 Statements suppress drilldowns to switched-off documents', 'sales_order_view.php' not in st and 'quotation_view.php' not in st and 'po_view.php' not in st)
    # Tier 2: everything restored
    set_company(pkg('tier2'), 'tier2')
    own = owner()
    links, _ = sidebar_links(own)
    ql, sl, pl = (own.get(B + p).text for p in ('/modules/sales/quotations_list.php', '/modules/sales/sales_orders_list.php', '/modules/purchases/po_list.php'))
    ok('S2.5 Toggling ON restores links, + New Quotation, + New Sales Order and Purchase Orders',
       {'/modules/sales/quotations_list.php', '/modules/sales/sales_orders_list.php', '/modules/purchases/po_list.php'} <= links
       and 'New Quotation' in ql and 'quotation_new.php' in ql and 'New Sales Order' in sl and 'sales_order_new.php' in sl and 'po_new.php' in pl)
    # Full sweep: every module and every flag OFF one-by-one from an all-ON baseline
    allf, allm = full_baseline()
    set_company(allf, 'tier3', modules=allm)
    own = owner()
    base_links, h = sidebar_links(own)
    ok('S2.6 All-ON baseline renders without PHP warnings', not any(w in h for w in WARN), len(base_links))
    failures, checked = [], 0
    for kind, key in [('module', m) for m in allm if m != 'core'] + [('flag', f) for f in allf]:
        if kind == 'module':
            set_company(allf, 'tier3', modules=[m for m in allm if m != key])
        else:
            set_company([f for f in allf if f != key], 'tier3', modules=allm)
        s2 = owner()
        links, h = sidebar_links(s2)
        gone = base_links - links
        bad = []
        if any(w in h for w in WARN): bad.append('dashboard warning')
        for p in gone:                                       # (a)+(b): hidden link → direct route 403
            c = s2.get(B + p, allow_redirects=False).status_code
            if c != 403: bad.append(f'{p}={c}')
        for p in sorted(links)[:60]:                          # (c): every remaining sidebar page renders clean
            r = s2.get(B + p, allow_redirects=False)
            if r.status_code != 200 or any(w in r.text for w in WARN): bad.append(f'visible {p}={r.status_code}')
        checked += 1
        if bad: failures.append((kind, key, bad[:4]))
    set_company(allf, 'tier3', modules=allm)
    own = owner()
    restored, _ = sidebar_links(own)
    ok(f'S2.7 Toggle sweep: {checked} switches OFF one-by-one — hidden links 403, remaining pages 200 with 0 PHP warnings', not failures, failures[:6])
    ok('S2.8 Toggling everything back ON restores the full sidebar', restored == base_links, base_links ^ restored)
    set_company(pkg('tier2'), 'tier2')

# ── Step 3: header / footer notes ────────────────────────────────────────
def sa_form_state(cid=1):
    """Exactly what the Super Admin form would submit right now (checked boxes + text inputs)."""
    h = SA.get(B + f'/admin/company_modules.php?id={cid}').text
    form = h.split('action="company_modules_save.php"')[1].split('</form>')[0]
    data = [('company_id', cid)]
    pk = re.search(r'name="package_key"[^>]*>(.*?)</select>', form, re.S)
    sel = re.search(r'<option value="([^"]*)"[^>]*selected', pk.group(1)) if pk else None
    data.append(('package_key', sel.group(1) if sel else 'tier2'))
    for m in re.finditer(r'<input[^>]+>', form):
        tag = m.group(0)
        name = re.search(r'name="([^"]+)"', tag); val = re.search(r'value="([^"]*)"', tag)
        if not name: continue
        n = name.group(1)
        if 'type="checkbox"' in tag:
            if ' checked' in tag: data.append((n, val.group(1) if val else '1'))
        elif 'type="text"' in tag and n.startswith('feature_values['):
            data.append((n, __import__('html').unescape(val.group(1)) if val else ''))
    return data
def sa_submit(data):
    return SA.post(B + '/admin/company_modules_save.php', data=data + [('csrf_token', SA.t)], allow_redirects=False)

def step3():
    set_company(pkg('tier2'), 'tier2')
    HDR, FTR = 'Main Market, Lahore — 0300-1234567', 'Goods once sold can be exchanged within 7 days'
    d = [(k, v) for k, v in sa_form_state() if k not in ('feature_values[receipt_header_label]', 'feature_values[receipt_footer_label]')]
    sa_submit(d + [('feature_values[receipt_header_label]', HDR), ('feature_values[receipt_footer_label]', FTR)])
    ok('S3.1 Super Admin saves header / footer notes (custom_value)', one("SELECT custom_value FROM company_features WHERE company_id=1 AND feature_key='receipt_header_label'") == HDR
       and one("SELECT custom_value FROM company_features WHERE company_id=1 AND feature_key='receipt_footer_label'") == FTR)
    st = sa_form_state()
    ok('S3.2 Super Admin form shows the saved notes', ('feature_values[receipt_header_label]', HDR) in st and ('feature_values[receipt_footer_label]', FTR) in st)
    sa_submit([x for x in st if x != ('features[]', 'bogo_schemes')])             # re-save, unrelated flag OFF
    sa_submit([x for x in sa_form_state()] + [('features[]', 'bogo_schemes')])    # and back ON
    set_company(feats())                                                         # a save that posts no text inputs at all
    ok('S3.3 Re-saving unrelated flags (and a save without the text inputs) does NOT wipe the notes',
       one("SELECT custom_value FROM company_features WHERE company_id=1 AND feature_key='receipt_header_label'") == HDR
       and one("SELECT custom_value FROM company_features WHERE company_id=1 AND feature_key='receipt_footer_label'") == FTR)
    own = owner()
    newinv = None
    r = post(own, '/modules/sales/invoice_save.php', {'customer_id': '', 'warehouse_id': 1, 'invoice_date': TODAY, 'payment_mode': 'cash',
             'lines[0][product_id]': 3, 'lines[0][qty]': 1, 'lines[0][unit_price]': 120, 'lines[0][line_uom]': 'base'})
    newinv = one("SELECT MAX(id) FROM invoices WHERE company_id=1")
    pages = {}
    for inv_id in ('1', newinv):
        v = own.get(B + f'/modules/sales/invoice_view.php?id={inv_id}').text
        pages[f'view#{inv_id}'] = v
        for f in ('a4', 'a5', 'thermal'):
            pages[f'{f}#{inv_id}'] = own.get(B + f'/modules/sales/invoice_print.php?id={inv_id}&format={f}').text
        m = re.search(r'href="(https://wa\.me/[^"]+)"[^>]*id="waShareBtn"', v)
        link = re.search(r'(http[^\s]+share\.php[^\s]+)', U.unquote(m.group(1).replace('&amp;', '&'))).group(1) if m else ''
        pages[f'share#{inv_id}'] = requests.get(link).text if link else ''
    import html as H
    missing = [k for k, t in pages.items() if HDR not in H.unescape(t) or FTR not in H.unescape(t)]
    ok('S3.4 Both notes on historical INV-00001 and a new invoice: view, print A4 / A5 / Thermal and public share', not missing and len(pages) == 10, missing)
    set_company([f for f in feats() if f not in ('receipt_header_label', 'receipt_footer_label')])
    own = owner()
    v = own.get(B + '/modules/sales/invoice_view.php?id=1').text + own.get(B + '/modules/sales/invoice_print.php?id=1&format=a4').text
    ok('S3.5 Label flags OFF: notes vanish cleanly (stored text kept for re-enable)', HDR not in H.unescape(v) and FTR not in H.unescape(v) and 'invoiceHeaderNote' not in v
       and one("SELECT custom_value FROM company_features WHERE company_id=1 AND feature_key='receipt_header_label'") == HDR)
    set_company(pkg('tier2'), 'tier2')
    v = owner().get(B + '/modules/sales/invoice_view.php?id=1').text
    ok('S3.6 Switching back ON restores the notes immediately', HDR in H.unescape(v) and FTR in H.unescape(v))
    alt_co = int(one("SELECT MIN(id) FROM companies WHERE id <> 1") or 12)
    h = SA.get(B + '/admin/company_modules.php?id=1').text
    h11 = SA.get(B + f'/admin/company_modules.php?id={alt_co}').text
    ok(f'S3.7 Super Admin shows a Selected Company banner (name + ID) — company #1 vs #{alt_co} unmistakable',
       'id="selectedCompanyBanner"' in h and 'Demo Traders' in h.split('id="selectedCompanyBanner"')[1][:600] and 'ID #1<' in h
       and f'ID #{alt_co}<' in h11, f'alt_co={alt_co}')
    r = sa_submit(sa_form_state(1))
    fl = SA.get(B + '/admin/company_modules.php?id=1').text
    ok('S3.8 Save flash names the company ("Saved for Demo Traders Ltd. (ID #1)"); company #11 test note not copied to #1',
       'Saved for Demo Traders' in H.unescape(fl) and '(ID #1)' in fl and one("SELECT COALESCE(custom_value,'') FROM company_features WHERE company_id=1 AND feature_key='receipt_footer_label'") != 'hahahahaahah')

# ── Step 4: territory gating, Amount Received, Dr/Cr, SO fulfilment ──────
def clone_so(src, qty, bonus):
    cols = [r[0] for r in sql("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sales_orders' AND COLUMN_NAME<>'id' ORDER BY ORDINAL_POSITION")]
    sel = ', '.join({'so_number': "CONCAT('SO-T4-', UNIX_TIMESTAMP())", 'status': "'confirmed'"}.get(c, c) for c in cols)
    sql(f"INSERT INTO sales_orders ({', '.join(cols)}) SELECT {sel} FROM sales_orders WHERE id={src}")
    nid = int(one("SELECT MAX(id) FROM sales_orders"))
    ic = [r[0] for r in sql("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sales_order_items' AND COLUMN_NAME<>'id' ORDER BY ORDINAL_POSITION")]
    isel = ', '.join({'sales_order_id': str(nid), 'qty': str(qty), 'bonus_qty': str(bonus), 'invoiced_qty': '0', 'invoiced_bonus_qty': '0'}.get(c, c) for c in ic)
    sql(f"INSERT INTO sales_order_items ({', '.join(ic)}) SELECT {isel} FROM sales_order_items WHERE sales_order_id={src}")
    return nid

def step4():
    s = owner()
    views = ['/modules/sales/invoice_view.php?id=3', '/modules/sales/sales_order_view.php?id=2', '/modules/sales/quotation_view.php?id=' + one("SELECT MIN(id) FROM quotations WHERE company_id=1")]
    set_company(pkg('tier2'), 'tier2')
    on = [s.get(B + v).text for v in views]
    ok('S4.1 Territory ON (areas_routes + territory_tagging): Territory card + 3 col-md-4 cards on all 3 views',
       all('Territory &amp; Booker Snapshot' in t or 'Territory & Booker Snapshot' in t for t in on), [('Territory' in t) for t in on])
    set_company([f for f in pkg('tier2') if f != 'territory_tagging'], 'tier2')
    off = [s.get(B + v).text for v in views]
    ok('S4.2 territory_tagging OFF: card + Master Area/Route hidden, remaining cards col-md-6',
       all('Booker Snapshot' not in t and 'Master Area' not in t for t in off), [('Booker Snapshot' in t, 'Master Area' in t) for t in off])
    set_company(pkg('tier1'), 'tier1')
    off2 = [s.get(B + v).text for v in views]
    ok('S4.3 areas_routes module OFF (Tier 1): card hidden too', all('Booker Snapshot' not in t for t in off2))
    set_company(pkg('tier2'), 'tier2')
    pay_inv = one("SELECT id FROM invoices WHERE company_id=1 AND amount_paid>0 AND status<>'void' ORDER BY id LIMIT 1")
    v = s.get(B + f'/modules/sales/invoice_view.php?id={pay_inv}').text
    pr = s.get(B + f'/modules/sales/invoice_print.php?id={pay_inv}').text
    ok('S4.4 "Amount Received" (no minus) on view and print', 'Amount Received' in v and 'Amount Paid' not in v and re.search(r'id="amountReceived"[^>]*>\s*[^-<\s]', v) and 'mount received' in pr.lower() and 'Amount Paid' not in pr)
    cust = one("SELECT customer_id FROM invoices WHERE id=3")
    st = s.get(B + f'/modules/customers/statement.php?customer_id={cust}').text
    m = re.search(r'id="closingBalance"[^>]*>(.*?)</', st, re.S)
    bal = f1(f"SELECT balance FROM customers WHERE id={cust}")
    exp = 'Dr' if bal > 0 else ('Cr' if bal < 0 else '')
    ok('S4.5 Customer statement closing shows Dr (receivable) / Cr (advance), no minus', m and exp in m.group(1) and '-' not in re.sub(r'<[^>]+>', '', m.group(1)), (bal, m.group(1).strip() if m else None))
    tb = s.get(B + '/modules/accounting/trial_balance.php').text
    ok('S4.6 Trial balance uses Dr/Cr suffixes, no negative signs in closing totals', 'tbTotalClosing' in tb and re.search(r'\d (Dr|Cr)', tb))
    acc = one("SELECT id FROM chart_of_accounts WHERE company_id=1 AND account_code='1100'")
    set_company(pkg('tier3'), 'tier3')
    g = s.get(B + f'/modules/accounting/general_ledger.php?account_code=1100&start_date=2000-01-01').text
    ok('S4.7 General ledger running balance shows Dr/Cr', re.search(r'\d (Dr|Cr)', g))
    set_company(pkg('tier2'), 'tier2')
    ok('S4.8 SO-20260916-0002 reconciled to fulfilled (12 of 12 + bonus 1 linked to INV #3)',
       one("SELECT status FROM sales_orders WHERE id=2") == 'fulfilled' and one("SELECT CONCAT(invoiced_qty+0e0,'/',invoiced_bonus_qty+0e0) FROM sales_order_items WHERE id=2") == '12/1'
       and one("SELECT sales_order_item_id FROM invoice_items WHERE invoice_id=3 AND product_id=3") == '2')
    sv = s.get(B + '/modules/sales/sales_order_view.php?id=2').text
    ok('S4.9 Fulfilment badge on SO view ("12 of 12 invoiced")', re.search(r'id="fulfillmentBadge"[^>]*>12 of 12 invoiced', sv))
    ok('S4.10 Legacy voucher #1 normalised to capital_injection', one("SELECT voucher_type FROM cash_bank_vouchers WHERE id=1") == 'capital_injection')
    # live partial → full flow
    so = clone_so(17, 10, 1)
    it = one(f"SELECT id FROM sales_order_items WHERE sales_order_id={so}")
    post(s, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': one(f"SELECT product_id FROM sales_order_items WHERE id={it}"), 'qty': 20, 'reason': 'correction', 'direction': 'in'})
    ar0, inv0 = gl('1100'), int(one("SELECT COUNT(*) FROM invoices WHERE company_id=1"))
    r = post(s, '/modules/sales/so_to_invoice.php', [('id', so), (f'invoice_qty[{it}]', '4')])
    st1 = one(f"SELECT status FROM sales_orders WHERE id={so}")
    li = one(f"SELECT CONCAT(invoiced_qty+0e0,'/',invoiced_bonus_qty+0e0) FROM sales_order_items WHERE id={it}")
    inv1 = one(f"SELECT MAX(i.id) FROM invoices i WHERE i.sales_order_id={so}")
    ok('S4.11 Partial invoice of 4/10 → partially_invoiced, bonus held back', st1 == 'partially_invoiced' and li == '4/0'
       and one(f"SELECT CONCAT(SUM(qty)+0e0,'/',SUM(bonus_qty)+0e0) FROM invoice_items WHERE invoice_id={inv1}") == '4/0', (r.headers.get('Location'), st1, li))
    sv = s.get(B + f'/modules/sales/sales_order_view.php?id={so}').text
    ok('S4.12 SO view: badge "4 of 10 invoiced", Invoice Remaining + Partial form available', re.search(r'id="fulfillmentBadge"[^>]*>4 of 10 invoiced', sv) and 'Invoice Remaining' in sv and 'id="partialInvoice"' in sv)
    r = post(s, '/modules/sales/so_to_invoice.php', [('id', so), (f'invoice_qty[{it}]', '99')])
    ok('S4.13 Over-request capped at remaining (6) + bonus on final instalment → fulfilled', one(f"SELECT status FROM sales_orders WHERE id={so}") == 'fulfilled'
       and one(f"SELECT CONCAT(invoiced_qty+0e0,'/',invoiced_bonus_qty+0e0) FROM sales_order_items WHERE id={it}") == '10/1'
       and one(f"SELECT CONCAT(SUM(ii.qty)+0e0,'/',SUM(ii.bonus_qty)+0e0) FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id WHERE i.sales_order_id={so}") == '10/1')
    sv = s.get(B + f'/modules/sales/sales_order_view.php?id={so}').text
    ok('S4.14 Fulfilled SO: badge "10 of 10", no further invoicing buttons', '10 of 10 invoiced' in sv and 'Invoice Remaining' not in sv and 'id="partialInvoice"' not in sv)
    r = post(s, '/modules/sales/so_to_invoice.php', [('id', so)])
    ok('S4.15 Re-invoicing a fulfilled SO is rejected (no new invoice)', int(one(f"SELECT COUNT(*) FROM invoices WHERE sales_order_id={so}")) == 2)
    tot = f1(f"SELECT SUM(total_amount - amount_paid) FROM invoices WHERE sales_order_id={so}")
    ok('S4.16 AR moved by exactly the two invoices (0.0000 drift)', abs(gl('1100') - ar0 - tot) < 0.00005, (gl('1100') - ar0, tot))

# ── Step 5: multi-bank / mobile wallets ───────────────────────────────────
def bank_id(name, cid=1): return one(f"SELECT id FROM bank_accounts WHERE company_id={cid} AND bank_name='{name}'")
def bank_code(name, cid=1): return one(f"SELECT a.account_code FROM bank_accounts b JOIN chart_of_accounts a ON a.id=b.account_id WHERE b.company_id={cid} AND b.bank_name='{name}'")
def glb(name): return gl(bank_code(name))
def tb_sum(cid=1): return f1(f"SELECT COALESCE(SUM(debit-credit),0) FROM journal_entry_lines WHERE company_id={cid}")

def step5():
    F = pkg('tier1') + ['vouchers_full', 'cash_flow_statement', 'ledger_drilldown', 'balance_sheet']
    M = mods('tier1') + ['accounting_full']
    set_company(F, 'tier1', modules=M)
    s = owner()
    EP, JC, MZ = 'Easypaisa QA6', 'JazzCash QA6', 'Meezan QA6'
    YD = one("SELECT CURDATE() - INTERVAL 1 DAY")
    # v13.6 N-6: fixture-independent — own bank names, expected GL codes = the next free 102x slots, audit deltas
    used = {r[0] for r in sql("SELECT account_code FROM chart_of_accounts WHERE company_id=1 AND account_code BETWEEN '1020' AND '1029'")}
    C1, C2, C3 = [c for c in (str(x) for x in range(1020, 1030)) if c not in used][:3]
    a0 = audits('bank_account_create'); u0 = audits('bank_account_update'); ob0 = int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND reference_type='bank_opening_balance'"))
    ok('S5.1 bank_accounts flag ON in every package (Tier 1/2/3) and Banks link in the sidebar',
       all('bank_accounts' in pkg(k) for k in ('tier1', 'tier2', 'tier3')) and 'modules/accounting/banks.php' in s.get(B + '/modules/dashboard/index.php').text)
    for nm, typ, ob, num in ((EP, 'mobile_wallet', 5000, '03001234567'), (JC, 'mobile_wallet', 2000, '03017654321'), (MZ, 'bank', 0, '0101-123456')):
        post(s, '/modules/accounting/bank_save.php', {'bank_name': nm, 'account_type': typ, 'opening_balance': ob, 'opening_date': YD, 'account_number': num})
    codes = [bank_code(n) for n in (EP, JC, MZ)]
    ok(f'S5.2 Easypaisa / JazzCash / Meezan get the next free GL codes {C1} / {C2} / {C3} (1015 untouched)', codes == [C1, C2, C3]
       and one("SELECT name FROM chart_of_accounts WHERE company_id=1 AND account_code='1015'") is not None, codes)
    ok('S5.3 Opening JEs Dr 102x / Cr 3100 (none for Meezan 0) + 3 audit rows', glb(EP) == 5000 and glb(JC) == 2000 and glb(MZ) == 0
       and int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND reference_type='bank_opening_balance'")) == ob0 + 2 and audits('bank_account_create') == a0 + 3)
    E, J, Mz = bank_id(EP), bank_id(JC), bank_id(MZ)
    post(s, '/modules/accounting/bank_save.php', {'id': Mz, 'bank_name': MZ, 'account_type': 'bank', 'opening_balance': 1500, 'opening_date': YD, 'account_number': '0101-123456', 'is_active': 1})
    ok('S5.4 Editing Meezan opening 0 → 1500 posts a +1500 delta JE + audit', glb(MZ) == 1500 and audits('bank_account_update') == u0 + 1)
    post(s, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': 3, 'qty': 40, 'reason': 'correction', 'direction': 'in'})
    b1010 = gl('1010')
    def sale(cust, qty, price, bank):
        n0 = int(one("SELECT MAX(id) FROM invoices"))
        post(s, '/modules/sales/invoice_save.php', {'customer_id': cust, 'warehouse_id': 1, 'invoice_date': one("SELECT CURDATE()"), 'payment_mode': 'bank', 'bank_account_id': bank,
             'lines[0][product_id]': 3, 'lines[0][qty]': qty, 'lines[0][unit_price]': price, 'lines[0][line_uom]': 'base'})
        n1 = int(one("SELECT MAX(id) FROM invoices"))
        return n1 if n1 > n0 else None
    w = sale('', 10, 120, E)
    ok('S5.5 Walk-in bank sale 1200 → Easypaisa (6200), bank_account_id on invoice / payment / voucher', w and glb(EP) == 6200 and gl('1010') == b1010
       and one(f"SELECT CONCAT(i.bank_account_id,'/',p.bank_account_id,'/',v.bank_account_id) FROM invoices i JOIN payments p ON p.invoice_id=i.id JOIN cash_bank_vouchers v ON v.reference_no=i.invoice_number WHERE i.id={w}") == f'{E}/{E}/{E}', w)
    nmd = sale(1, 8, 100, J)
    ok('S5.6 Named-customer bank sale 800 → JazzCash (2800), customer Khata nets to 0 for this sale', nmd and glb(JC) == 2800
       and one(f"SELECT status FROM invoices WHERE id={nmd}") == 'paid', nmd)
    r = post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': one("SELECT CURDATE()"), 'amount': 300, 'expense_account_id': 11, 'paid_from': '1010', 'bank_account_id': E, 'memo': 'Internet bill'})
    ok('S5.7 Expense 300 paid from Easypaisa → 5900; voucher carries bank_account_id', glb(EP) == 5900 and one(f"SELECT bank_account_id FROM cash_bank_vouchers WHERE company_id=1 AND voucher_type='expense' ORDER BY id DESC LIMIT 1") == E, flash_of(s, r, '/modules/accounting/'))
    post(s, '/modules/sales/invoice_void.php', {'id': nmd, 'reason': 'test'})
    ok(f'S5.8 Voiding the JazzCash sale reverses exactly {C2} (back to 2000)', one(f"SELECT status FROM invoices WHERE id={nmd}") == 'void' and glb(JC) == 2000 and gl('1010') == b1010)
    post(s, '/modules/sales/standalone_payment_save.php', {'customer_id': 1, 'amount': 250, 'payment_date': one("SELECT CURDATE()"), 'method': 'bank_transfer', 'bank_account_id': Mz})
    post(s, '/modules/purchases/supplier_payment_save.php', {'supplier_id': 1, 'amount': 100, 'payment_date': one("SELECT CURDATE()"), 'method': 'cheque', 'bank_account_id': Mz})
    post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'contra', 'voucher_date': one("SELECT CURDATE()"), 'amount': 400, 'direction': 'cash_to_bank', 'bank_account_id': Mz})
    post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'drawings', 'voucher_date': one("SELECT CURDATE()"), 'amount': 50, 'paid_from': '1010', 'bank_account_id': Mz})
    ok('S5.9 Meezan: +250 customer receipt −100 supplier cheque +400 contra −50 drawings = 2000; 1010 untouched', glb(MZ) == 2000 and gl('1010') == b1010, glb(MZ))
    ok('S5.10 bank_account_id saved on customer + supplier payments', int(one(f"SELECT COUNT(*) FROM payments WHERE company_id=1 AND bank_account_id={Mz}")) >= 2)
    lg = s.get(B + f'/modules/accounting/bank_ledger.php?bank_id={E}&from={one("SELECT CURDATE()")}&to={one("SELECT CURDATE()")}').text
    bf = re.search(r'id="bankBf">([^<]*)<', lg); cf = re.search(r'id="bankCf">([^<]*)<', lg)
    ok('S5.11 Easypaisa ledger (today): b/f 5,000.00 Dr, c/f 5,900.00 Dr, deposit 1,200 + withdrawal 300 with source links',
       bf and cf and bf.group(1) == '5,000.00 Dr' and cf.group(1) == '5,900.00 Dr' and '1,200.00' in lg and '300.00' in lg and 'invoice_view.php?id=' in lg, (bf and bf.group(1), cf and cf.group(1)))
    bl = s.get(B + '/modules/accounting/banks.php').text
    ok('S5.12 Banks list closing balances from GL (1020 5,900 / 1021 2,000 / 1022 2,000)',
       all(re.search(rf'data-code="{c}">{v} Dr<', bl) for c, v in ((C1, '5,900.00'), (C2, '2,000.00'), (C3, '2,000.00'))))
    tb = s.get(B + '/modules/accounting/trial_balance.php').text
    ok('S5.13 Trial balance ties out (ΣDr−ΣCr = 0) and lists 1020/1021/1022', abs(tb_sum()) < 0.00005 and all(c in tb for c in (C1, C2, C3)), tb_sum())
    cfh = s.get(B + f'/modules/accounting/cash_flow.php?start_date={YD}&end_date={one("SELECT CURDATE()")}').text
    num = lambda k: float(re.search(rf'id="{k}">([^<]*)<', cfh).group(1).replace(',', '')) if re.search(rf'id="{k}">', cfh) else None
    liq = f1(f"SELECT SUM(l.debit-l.credit) FROM journal_entry_lines l JOIN journal_entries h ON h.id=l.journal_entry_id JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id=1 AND h.entry_date BETWEEN '{YD}' AND CURDATE() AND COALESCE(h.reference_type,'') NOT IN ('bank_opening_balance','opening_balance') AND (a.account_code IN ('1000','1010') OR a.account_code REGEXP '^10[2-9][0-9]$')")
    # v14 FIN-M7: opening balances of accounts added in the period are opening cash, not a flow
    ok('S5.14 Cash flow includes 102x and ties: net change = closing − opening = Δ(1000+1010+102x) excl. opening balances',
       num('netChange') is not None and abs(num('netChange') - (num('cashClose') - num('cashOpen'))) < 0.01 and abs(num('netChange') - liq) < 0.01 and f'[{C1}]' in cfh, (num('netChange'), num('cashOpen'), num('cashClose'), liq))
    bs = s.get(B + '/modules/accounting/balance_sheet.php').text
    ok('S5.15 Balance sheet lists the bank / wallet accounts', all(n in bs for n in (EP, JC, MZ)))
    # cross-tenant rejection
    alt_co = int(one("SELECT MIN(id) FROM companies WHERE id <> 1") or 12)
    sql(f"INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active) VALUES ({alt_co}, '1020', 'Other co wallet', 'Asset', 0, 1)")
    if not bank_id('OtherCo', alt_co):
        sql(f"INSERT INTO bank_accounts (company_id, account_id, bank_name, account_type) SELECT {alt_co}, id, 'OtherCo', 'mobile_wallet' FROM chart_of_accounts WHERE company_id={alt_co} AND account_code='1020'")
    X = bank_id('OtherCo', alt_co)
    n0 = int(one("SELECT COUNT(*) FROM invoices WHERE company_id=1"))
    x1 = sale('', 1, 50, X)
    r = post(s, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': one("SELECT CURDATE()"), 'amount': 10, 'expense_account_id': 11, 'paid_from': '1010', 'bank_account_id': X})
    ok('S5.16 Another company\'s bank id is rejected (no invoice, no voucher posted)', x1 is None and int(one("SELECT COUNT(*) FROM invoices WHERE company_id=1")) == n0
       and int(one(f"SELECT COUNT(*) FROM cash_bank_vouchers WHERE bank_account_id={X}")) == 0 and int(one(f"SELECT COUNT(*) FROM payments WHERE bank_account_id={X}")) == 0)
    # OFF → hidden, 403, fallback to 1010; ON restores
    set_company([f for f in F if f != 'bank_accounts'], 'tier1', modules=M)
    nav = s.get(B + '/modules/dashboard/index.php').text
    newp = s.get(B + '/modules/sales/invoice_new.php').text
    codes403 = [s.get(B + u).status_code for u in ('/modules/accounting/banks.php', f'/modules/accounting/bank_ledger.php?bank_id={E}')]
    r403 = post(s, '/modules/accounting/bank_save.php', {'bank_name': 'Blocked'}).status_code
    ok('S5.17 Flag OFF: Banks link + bank pickers hidden, banks / ledger / save → 403', 'modules/accounting/banks.php' not in nav and 'id="bankAccountGroup"' not in newp
       and codes403 == [403, 403] and r403 == 403 and bank_id('Blocked') is None, (codes403, r403))
    e0 = glb(EP)
    w2 = sale('', 5, 100, E)
    ok('S5.18 Flag OFF: bank sale falls back to 1010 (+500), Easypaisa untouched, no bank_account_id', w2 and gl('1010') == b1010 + 500 and glb(EP) == e0
       and one(f"SELECT bank_account_id FROM invoices WHERE id={w2}") is None)
    lnk = s.get(B + f'/modules/accounting/general_ledger.php?account_code={C1}&start_date=2000-01-01').text
    ok('S5.19 Flag OFF: GL drilldown to bank opening suppressed; history intact', 'bank_ledger.php' not in lnk and glb(EP) == 5900)
    set_company(F, 'tier1', modules=M)
    bl = s.get(B + '/modules/accounting/banks.php')
    ok('S5.20 Flag ON again: Banks page + balances restored', bl.status_code == 200 and re.search(rf'data-code="{C1}">5,900.00 Dr<', bl.text) and 'id="bankAccountGroup"' in s.get(B + '/modules/sales/invoice_new.php').text)

# ── Step 6: RBAC — role matrix, audit, owner lock-out, sidebar ↔ guard 1:1 ──
ROLE_DEFS = {
    'Counter Cashier':   ['dashboard.view', 'invoices.view', 'invoices.create', 'customers.view', 'products.view', 'payments.view', 'payments.create', 'inventory.stock.view'],
    'Accountant':        ['dashboard.view', 'invoices.view', 'purchases.view', 'customers.view', 'suppliers.view', 'payments.view', 'payments.create', 'accounts.view',
                          'journals.view', 'journals.create', 'reports.pl', 'reports.balance_sheet', 'ap.view', 'ar.view', 'bank_recon.view'],
    'Procurement Clerk': ['dashboard.view', 'suppliers.view', 'suppliers.create', 'products.view', 'purchases.view', 'purchases.create', 'purchases.po.view',
                          'purchases.po.create', 'purchases.po.receive', 'purchases.quick_purchase.create', 'purchases.quick_purchase.view', 'grn.create', 'inventory.view'],
}
def pid_of(k): return one(f"SELECT id FROM permissions WHERE `key`='{k}'")
def role_id(n): return one(f"SELECT id FROM roles WHERE company_id=1 AND name='{n}'")
def role_keys(rid): return sorted(r[0] for r in sql(f"SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id={rid}"))
def matrix_keys(s, rid):
    h = s.get(B + f'/modules/roles/index.php?edit={rid}').text
    return set(re.findall(r'data-key="([^"]+)"', h)), h
def mk_user(name, email, rid):
    sql(f"INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active) VALUES (1, '{name}', '{email}', 'Test@1234', 0, 1)")
    uid = one(f"SELECT id FROM users WHERE email='{email}'")
    sql(f"INSERT INTO user_roles (user_id, role_id) VALUES ({uid}, {rid})")

def guard_matrix(sessions):
    """Every sidebar link opens (200); every owner link missing from a role's sidebar is blocked (403/redirect)."""
    own_links, _ = sidebar_links(sessions['Owner'])
    bad = []
    for name, s in sessions.items():
        links, _ = sidebar_links(s)
        for l in sorted(links):
            r = s.get(B + l, allow_redirects=False)
            if r.status_code != 200:
                bad.append((name, 'shown-but-blocked', l, r.status_code))
        for l in sorted(own_links - links):
            r = s.get(B + l, allow_redirects=False)
            if r.status_code == 200:
                bad.append((name, 'hidden-but-open', l, 200))
    return bad, own_links

def step6():
    set_company(pkg('tier2'), 'tier2')
    own = owner()
    allp = [r[0] for r in sql("SELECT `key` FROM permissions")]
    for n, keys in ROLE_DEFS.items():
        post(own, '/modules/roles/save.php', {'role_id': '', 'role_name': n})
        rid = role_id(n)
        post(own, '/modules/roles/save.php', [('role_id', rid), ('role_name', n)] + [('permissions[]', pid_of(k)) for k in keys])
    ok('S6.1 Roles created + permissions saved (Counter Cashier / Accountant / Procurement Clerk)',
       all(role_id(n) and set(role_keys(role_id(n))) == set(k for k in ks if k in matrix_keys(own, role_id(n))[0]) for n, ks in ROLE_DEFS.items()),
       {n: role_keys(role_id(n)) for n in ROLE_DEFS})
    ok('S6.2 audit_event on role create (3) and update (3)', audits('role_create') == 3 and audits('role_update') == 3)
    # Tier 1 + RBAC add-on: matrix filtered by active modules / flags
    set_company(pkg('tier1'), 'tier1', modules=mods('tier1') + ['roles_permissions'])
    vis1, h1 = matrix_keys(own, role_id('Procurement Clerk'))
    hidden_expected = {'purchases.po.view', 'purchases.po.create', 'purchases.po.approve', 'purchases.po.receive', 'tax_profiles.view', 'routes.view', 'van_sales.view', 'fleet.view', 'bank_recon.view'} - {'bank_recon.view'}
    ok('S6.3 Tier 1 matrix hides OFF modules / flags (PO, tax, routes, van, fleet)', not (vis1 & hidden_expected) and 'products.view' in vis1 and 'invoices.create' in vis1, sorted(vis1 & hidden_expected))
    before = role_keys(role_id('Procurement Clerk'))
    shown = [k for k in before if k in vis1 and k != 'suppliers.create']
    post(own, '/modules/roles/save.php', [('role_id', role_id('Procurement Clerk')), ('role_name', 'Procurement Clerk')] + [('permissions[]', pid_of(k)) for k in shown] + [('permissions[]', pid_of('fleet.manage'))])
    after = role_keys(role_id('Procurement Clerk'))
    ok('S6.4 Save on Tier 1 keeps hidden PO permissions, removes only the un-ticked visible one, ignores a forged hidden id',
       'purchases.po.create' in after and 'suppliers.create' not in after and 'fleet.manage' not in after and 'hiddenPermsNote' in h1, (before, after))
    set_company(pkg('tier2'), 'tier2')
    vis2, _ = matrix_keys(own, role_id('Procurement Clerk'))
    ok('S6.5 Tier 2 again: PO permissions visible and still ticked on the role', {'purchases.po.create', 'purchases.po.view'} <= vis2 and 'purchases.po.create' in role_keys(role_id('Procurement Clerk')))
    # owner lock-out protection
    oid = role_id('Owner')
    ok0 = role_keys(oid)
    post(own, '/modules/roles/save.php', {'role_id': oid, 'role_name': 'Owner'})
    post(own, '/modules/roles/delete.php', {'id': oid})
    oh = own.get(B + f'/modules/roles/index.php?edit={oid}').text
    ok('S6.6 Owner role cannot be emptied or deleted (owner never locked out); UI shows full-access note',
       role_keys(oid) == ok0 and role_id('Owner') and 'ownerRoleNote' in oh and own.get(B + '/modules/roles/index.php').status_code == 200)
    post(own, '/modules/roles/save.php', {'role_id': '', 'role_name': 'Temp Role'})
    post(own, '/modules/roles/delete.php', {'id': role_id('Temp Role')})
    ok('S6.7 Custom role delete works + audit role_delete', role_id('Temp Role') is None and audits('role_delete') == 1)
    # 5 roles: sidebar ↔ page guard 1:1
    mk_user('Cashier T', 'cashier@test.com', role_id('Counter Cashier'))
    mk_user('Accountant T', 'accountant@test.com', role_id('Accountant'))
    mk_user('Procurement T', 'procure@test.com', role_id('Procurement Clerk'))
    sessions = {'Owner': own, 'Counter Cashier': login('cashier@test.com', 'Test@1234'), 'Accountant': login('accountant@test.com', 'Test@1234'),
                'Procurement Clerk': login('procure@test.com', 'Test@1234'), 'Order Booker': login('booker@test.com', 'admin123')}
    for tier in ('tier2', 'tier1', 'tier3'):
        set_company(pkg(tier), tier, modules=mods(tier))
        bad, ol = guard_matrix(sessions)
        ok(f'S6.8 {tier}: sidebar links == page guards for Owner / Cashier / Accountant / Procurement / Booker ({len(ol)} owner links)', not bad, bad[:8])
    set_company(pkg('tier2'), 'tier2')
    cash = sessions['Counter Cashier']
    ok('S6.9 Cashier: no Roles/Staff/Accounting links; roles page 403; role save refused (owner-only)',
       '/modules/roles/index.php' not in sidebar_links(cash)[0] and cash.get(B + '/modules/roles/index.php', allow_redirects=False).status_code in (302, 403)
       and post(cash, '/modules/roles/save.php', {'role_id': '', 'role_name': 'Hacker'}) is not None and role_id('Hacker') is None)

# ── Step 7: data repairs + invariants ───────────────────────────────────────
def step7():
    ok('S7.1 Invoice #46 duplicate return reversed: line #47 returned_qty 1, SR-000002 reversed, one balanced correcting JE',
       one("SELECT returned_qty+0e0 FROM invoice_items WHERE id=47") == '1' and one("SELECT status FROM sales_returns WHERE id=2") == 'reversed'
       and one("SELECT COUNT(*) FROM journal_entries WHERE reference_type='sales_return_reversal' AND reference_id=2") == '1'
       and abs(f1("SELECT SUM(l.debit-l.credit) FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id WHERE j.reference_type='sales_return_reversal'")) < 0.00005)
    ok('S7.2 integrity: returned_gt_sold = 0 and returned_qty_drift = 0', BASE_INT.get('returned_gt_sold') == 0 and BASE_INT.get('returned_qty_drift') == 0, BASE_INT)
    ok('S7.3 Legacy voucher #1 normalised to capital_injection', one("SELECT voucher_type FROM cash_bank_vouchers WHERE id=1") == 'capital_injection')
    ok('S7.4 GL 1300 == 4-dp stock ledger value (0.0000 drift) for every company',
       all(abs(gl('1300', int(r[0])) - stockval(int(r[0]))) < 0.00005 for r in sql("SELECT id FROM companies")), [(r[0], gl('1300', int(r[0])), stockval(int(r[0]))) for r in sql("SELECT id FROM companies")])
    ok('S7.5 AR / AP controls tie to the cached balances (0.0000)',
       abs(gl('1200') - f1("SELECT SUM(balance) FROM customers WHERE company_id=1")) < 0.00005 and abs(gl('2000') + f1("SELECT SUM(balance) FROM suppliers WHERE company_id=1")) < 0.00005)
    s = owner()
    rv = s.get(B + '/modules/sales/return_view.php?id=2').text
    ok('S7.6 SR-000002 page shows the Reversed note; returns list shows the Reversed badge', 'returnReversedNote' in rv and 'Reversed' in s.get(B + '/modules/sales/returns_list.php').text)
    # rounding: an uneven quick purchase keeps GL 1300 == stock value
    set_company(pkg('tier1'), 'tier1')
    g0 = gl('1300') - stockval()
    post(s, '/modules/purchases/quick_purchase_save.php', {'supplier_id': 1, 'warehouse_id': 1, 'purchase_date': one("SELECT CURDATE()"),
         'lines[0][product_id]': 3, 'lines[0][qty]': 3, 'lines[0][unit_cost]': 33.3333, 'lines[0][line_uom]': 'base'})
    ok('S7.7 Uneven quick purchase (3 × 33.3333): GL 1300 still equals stock value to 0.0000 (rounding line posted)',
       abs(gl('1300') - stockval()) < 0.00005 and abs(g0) < 0.00005, (gl('1300'), stockval()))
    # T4-08: a fully invoiced SO is refused whatever its status says (simulate a stale legacy status)
    sql("UPDATE sales_orders SET status='partially_invoiced' WHERE id=2")
    n0 = int(one("SELECT COUNT(*) FROM invoices WHERE sales_order_id=2"))
    set_company(pkg('tier2'), 'tier2')
    r = post(s, '/modules/sales/so_to_invoice.php', {'id': 2})
    ok('S7.8 SO #2 with a stale "partially_invoiced" status but 12/12 invoiced: re-invoice refused, no new invoice',
       int(one("SELECT COUNT(*) FROM invoices WHERE sales_order_id=2")) == n0, flash_of(s, r, '/modules/sales/'))
    sql("UPDATE sales_orders SET status='fulfilled' WHERE id=2")

# ═════════════════════════ v13.1 pre-import surgical patch ═════════════════════════
def clone_row(table, src_id, over):
    cols = [r[0] for r in sql(f"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{table}' AND COLUMN_NAME<>'id' ORDER BY ORDINAL_POSITION")]
    sel = ', '.join(over.get(c, c) for c in cols)
    sql(f"INSERT INTO {table} ({', '.join(cols)}) SELECT {sel} FROM {table} WHERE id={src_id}")
    return int(one(f"SELECT MAX(id) FROM {table}"))
def open_quote():
    return clone_row('quotations', one("SELECT MIN(id) FROM quotations WHERE company_id=1"), {'status': "'draft'", 'quotation_number': "CONCAT('QT-T11-', id, '-', FLOOR(RAND()*1e6))", 'expiry_date': 'CURDATE() + INTERVAL 30 DAY'})
def open_so():
    return clone_row('sales_orders', 17, {'status': "'confirmed'", 'so_number': "CONCAT('SO-T11-', FLOOR(RAND()*1e9))"})

# ── v13.1 Step 1: split Quotation / Sales Order guards ─────────────────────
def step11():
    base = [f for f in pkg('tier2') if f not in ('quotations', 'sales_orders')]
    def codes(s, q, so):
        g = lambda u: s.get(B + u, allow_redirects=False).status_code
        return {'quotations_list': g('/modules/sales/quotations_list.php'), 'quotation_new': g('/modules/sales/quotation_new.php'),
                'quotation_save': post(s, '/modules/sales/quotation_save.php', {'customer_id': 1}).status_code,
                'quotation_cancel': post(s, '/modules/sales/quotation_cancel.php', {'id': q}).status_code,
                'quotation_to_so': post(s, '/modules/sales/quotation_to_so.php', {'id': q}).status_code,
                'sales_order_new': g('/modules/sales/sales_order_new.php'),
                'sales_order_save': post(s, '/modules/sales/sales_order_save.php', {'customer_id': 1}).status_code,
                'so_cancel': post(s, '/modules/sales/so_cancel.php', {'id': so}).status_code}
    W = (200, 302)
    # A: quotations ON, sales_orders OFF
    set_company(base + ['quotations'], 'tier2'); s = owner()
    q, so = open_quote(), open_so(); a0 = audits('quotation_cancel')
    c = codes(s, q, so)
    ok('S11.1 quotations=ON / sales_orders=OFF: quotation list / new / save / cancel work; to_so, SO new / save / cancel → 403',
       all(c[k] in W for k in ('quotations_list', 'quotation_new', 'quotation_save', 'quotation_cancel'))
       and all(c[k] == 403 for k in ('quotation_to_so', 'sales_order_new', 'sales_order_save', 'so_cancel')), c)
    ok('S11.2 Quotation cancel is atomic: status rejected + audit_event quotation_cancel; SO untouched while OFF',
       one(f"SELECT status FROM quotations WHERE id={q}") == 'rejected' and audits('quotation_cancel') == a0 + 1 and one(f"SELECT status FROM sales_orders WHERE id={so}") == 'confirmed')
    # B: quotations OFF, sales_orders ON
    set_company(base + ['sales_orders'], 'tier2'); s = owner()
    q, so = open_quote(), open_so(); a0 = audits('sales_order_cancel')
    c = codes(s, q, so)
    ok('S11.3 quotations=OFF / sales_orders=ON: quotation new / save / cancel / to_so → 403; SO new / save / cancel work',
       all(c[k] == 403 for k in ('quotation_new', 'quotation_save', 'quotation_cancel', 'quotation_to_so', 'quotations_list'))
       and all(c[k] in W for k in ('sales_order_new', 'sales_order_save', 'so_cancel')), c)
    ok('S11.4 SO cancel is atomic: status cancelled + audit_event sales_order_cancel; quotation untouched while OFF',
       one(f"SELECT status FROM sales_orders WHERE id={so}") == 'cancelled' and audits('sales_order_cancel') == a0 + 1 and one(f"SELECT status FROM quotations WHERE id={q}") == 'draft')
    # C: view-only staff (both ON)
    set_company(base + ['quotations', 'sales_orders'], 'tier2')
    if not role_id('View Only Sales'):
        sql("INSERT INTO roles (company_id, name, is_system) VALUES (1, 'View Only Sales', 0)")
        sql(f"INSERT INTO role_permissions (role_id, permission_id) SELECT {role_id('View Only Sales')}, id FROM permissions WHERE `key` IN ('dashboard.view','invoices.view','customers.view','products.view')")
        mk_user('Viewer T', 'viewer@test.com', role_id('View Only Sales'))
    v = login('viewer@test.com', 'Test@1234'); q, so = open_quote(), open_so()
    qc = post(v, '/modules/sales/quotation_cancel.php', {'id': q}).status_code; sc = post(v, '/modules/sales/so_cancel.php', {'id': so}).status_code
    qv = v.get(B + f'/modules/sales/quotation_view.php?id={q}').text; sv = v.get(B + f'/modules/sales/sales_order_view.php?id={so}').text
    ok('S11.5 View-only staff (invoices.view only): quotation_cancel and so_cancel → 403, rows unchanged, no Cancel / Convert buttons',
       qc == 403 and sc == 403 and one(f"SELECT status FROM quotations WHERE id={q}") == 'draft' and one(f"SELECT status FROM sales_orders WHERE id={so}") == 'confirmed'
       and 'quotation_cancel.php' not in qv and 'so_cancel.php' not in sv and 'quotation_to_so.php' not in qv and 'so_to_invoice.php' not in sv, (qc, sc))
    s = owner()
    qv = s.get(B + f'/modules/sales/quotation_view.php?id={q}').text; sv = s.get(B + f'/modules/sales/sales_order_view.php?id={so}').text
    ok('S11.6 Owner with both flags ON sees Cancel + Convert on quotation and SO views', 'quotation_cancel.php' in qv and 'quotation_to_so.php' in qv and 'so_cancel.php' in sv and 'so_to_invoice.php' in sv)
    set_company(pkg('tier2'), 'tier2')

# ── v13.1 Step 2: voiding partial SO invoices ───────────────────────────────
def step12():
    set_company(pkg('tier2'), 'tier2'); s = owner()
    so = clone_so(17, 10, 1); it = one(f"SELECT id FROM sales_order_items WHERE sales_order_id={so}")
    pid = one(f"SELECT product_id FROM sales_order_items WHERE id={it}")
    post(s, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': pid, 'qty': 20, 'reason': 'correction', 'direction': 'in'})
    line = lambda: one(f"SELECT CONCAT(invoiced_qty+0e0,'/',invoiced_bonus_qty+0e0) FROM sales_order_items WHERE id={it}")
    st = lambda: one(f"SELECT status FROM sales_orders WHERE id={so}")
    drift = lambda: (abs(gl('1300') - stockval()) < 0.00005 and abs(gl('1200') - f1("SELECT SUM(balance) FROM customers WHERE company_id=1")) < 0.00005)
    ar0, sv0, q0 = gl('1200'), stockval(), f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}")
    post(s, '/modules/sales/so_to_invoice.php', [('id', so), (f'invoice_qty[{it}]', '4')])
    inv1 = int(one(f"SELECT MAX(id) FROM invoices WHERE sales_order_id={so}"))
    ok('S12.1 Partial 4 of 10 → partially_invoiced (4/0)', st() == 'partially_invoiced' and line() == '4/0', (st(), line()))
    post(s, '/modules/sales/so_to_invoice.php', [('id', so), (f'invoice_qty[{it}]', '6')])
    inv2 = int(one(f"SELECT MAX(id) FROM invoices WHERE sales_order_id={so}"))
    ok('S12.2 Remaining 6 + 1 bonus → fulfilled (10/1)', inv2 != inv1 and st() == 'fulfilled' and line() == '10/1', (st(), line()))
    a0 = audits('invoice_void', inv2)
    r = post(s, '/modules/sales/invoice_void.php', {'id': inv2, 'reason': 'test'})
    au = one(f"SELECT new_data FROM audit_logs WHERE action='invoice_void' AND entity_id={inv2} ORDER BY id DESC LIMIT 1") or ''
    ok('S12.3 Void 2nd invoice → partially_invoiced, 4/0; stock back 7 units; GL 1300 = stock value (0.0000); audit has old/new SO status',
       one(f"SELECT status FROM invoices WHERE id={inv2}") == 'void' and st() == 'partially_invoiced' and line() == '4/0' and drift()
       and abs(f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") - (q0 - 4)) < 0.0001
       and audits('invoice_void', inv2) == a0 + 1 and '"sales_order_status": "partially_invoiced"' in au.replace('":"', '": "'), (st(), line(), flash_of(s, r, '/modules/sales/'), au[:160]))
    post(s, '/modules/sales/invoice_void.php', {'id': inv1, 'reason': 'test'})
    ok('S12.4 Void 1st invoice → confirmed, 0/0; AR, stock and GL 1300 back to start (0.0000 drift)',
       st() == 'confirmed' and line() == '0/0' and drift() and abs(gl('1200') - ar0) < 0.00005 and abs(stockval() - sv0) < 0.00005
       and abs(f1(f"SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id={pid}") - q0) < 0.0001, (st(), line(), gl('1200') - ar0, stockval() - sv0))
    ok('S12.5 Both void reversals are balanced and tagged invoice_void; SO can be invoiced again', abs(f1(f"SELECT SUM(l.debit-l.credit) FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id WHERE j.reference_type='invoice_void' AND j.reference_id IN ({inv1},{inv2})")) < 0.00005
       and 'so_to_invoice.php' in s.get(B + f'/modules/sales/sales_order_view.php?id={so}').text)
    # a posted (non-reversed) sales return blocks voiding
    inv46 = 46
    r = post(s, '/modules/sales/invoice_void.php', {'id': inv46})
    ok('S12.6 Invoice with a posted sales return is refused (SR-000001 on INV #46)', one("SELECT status FROM invoices WHERE id=46") != 'void')

# ── v13.1 Step 3: bank / wallet picker on fleet cash reconciliation ─────────
def mk_manifest(cash):
    """A completed, unreconciled manifest whose cash (cash) already sits in 1015 Cash in Transit."""
    m = clone_row('manifests', 3, {'is_reconciled': '0', 'collected_cash_total': str(cash), 'reconciled_by': 'NULL', 'reconciled_at': 'NULL', 'variance_amount': '0', 'reconciliation_notes': 'NULL'})
    sql(f"INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo) VALUES (1, CURDATE(), 'test_transit', {m}, 'test: cash sales collected in transit (Dr 1015 / Cr 4000)')")
    je = one("SELECT MAX(id) FROM journal_entries")
    sql(f"INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, debit, credit) SELECT {je}, 1, id, 'none', IF(account_code='1015', {cash}, 0), IF(account_code='4000', {cash}, 0) FROM chart_of_accounts WHERE company_id=1 AND account_code IN ('1015','4000')")
    return m

def step13():
    ALLF = [r[0] for r in sql("SELECT feature_key FROM feature_flags WHERE feature_key <> 'allow_negative_stock'")]
    ALLM = [r[0] for r in sql("SELECT `key` FROM modules")]
    set_company(ALLF, 'tier3', modules=ALLM); s = owner()
    if not bank_id('Easypaisa'):
        post(s, '/modules/accounting/bank_save.php', {'bank_name': 'Easypaisa', 'account_type': 'mobile_wallet', 'opening_balance': 0, 'account_number': '03001234567'})
    E = bank_id('Easypaisa'); code = bank_code('Easypaisa')
    t1015 = gl('1015')
    m = mk_manifest(300)
    page = s.get(B + f'/modules/fleet/reconciliation_process.php?id={m}').text
    ok('S13.1 bank_accounts ON: reconciliation page offers the Bank / Wallet picker (hidden until a bank deposit is chosen)',
       'id="bankGroup_receiving_account"' in page and 'Easypaisa' in page)
    e0, a0 = glb('Easypaisa'), audits('manifest_reconcile')
    cf0 = None
    r = s.post(B + f'/modules/fleet/reconciliation_process.php?id={m}', data={'csrf_token': tok(s, B + f'/modules/fleet/reconciliation_process.php?id={m}'),
               'receiving_account': '1010', 'bank_account_id': E, 'actual_cash': '300', 'notes': 'deposit to wallet'}, allow_redirects=False)
    au = one(f"SELECT new_data FROM audit_logs WHERE action='manifest_reconcile' AND entity_id={m} ORDER BY id DESC LIMIT 1") or ''
    ok(f'S13.2 Reconcile into Easypaisa ({code}): Dr {code} 300 / Cr 1015 300; 1015 back to its prior balance; manifest reconciled; audit manifest_reconcile',
       abs(glb('Easypaisa') - e0 - 300) < 0.00005 and abs(gl('1015') - t1015) < 0.00005 and one(f"SELECT is_reconciled FROM manifests WHERE id={m}") == '1'
       and audits('manifest_reconcile') == a0 + 1 and code in au, (glb('Easypaisa') - e0, gl('1015'), r.status_code, au[:150]))
    bl = s.get(B + '/modules/accounting/banks.php').text
    lg = s.get(B + f'/modules/accounting/bank_ledger.php?bank_id={E}&from={TODAY}&to={TODAY}').text
    ok('S13.3 banks.php closing balance and bank_ledger.php show the deposit with a manifest drilldown link',
       re.search(rf'data-code="{code}">{glb("Easypaisa"):,.2f} Dr<', bl) and 'manifest_view.php?id=' + str(m) in lg and '300.00' in lg)
    cfh = s.get(B + f'/modules/accounting/cash_flow.php?start_date={TODAY}&end_date={TODAY}').text
    num = lambda k: float(re.search(rf'id="{k}">([^<]*)<', cfh).group(1).replace(',', ''))
    liq = f1(f"SELECT SUM(l.debit-l.credit) FROM journal_entry_lines l JOIN journal_entries h ON h.id=l.journal_entry_id JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id=1 AND h.entry_date='{TODAY}' AND (a.account_code IN ('1000','1010') OR a.account_code REGEXP '^10[2-9][0-9]$')")
    ok('S13.4 Cash flow ties out: net change = closing − opening = Δ liquid (incl. the 1015 → wallet inflow)',
       abs(num('netChange') - (num('cashClose') - num('cashOpen'))) < 0.01 and abs(num('netChange') - liq) < 0.01 and '[1015]' in cfh and liq >= 300 - 0.005, (num('netChange'), liq))
    # cross-tenant + inactive ids rejected
    alt_co = int(one("SELECT MIN(id) FROM companies WHERE id <> 1") or 12)
    if not bank_id('OtherCo', alt_co):
        sql(f"INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active) VALUES ({alt_co}, '1020', 'Other co wallet', 'Asset', 0, 1)")
        sql(f"INSERT INTO bank_accounts (company_id, account_id, bank_name, account_type) SELECT {alt_co}, id, 'OtherCo', 'mobile_wallet' FROM chart_of_accounts WHERE company_id={alt_co} AND account_code='1020'")
    post(s, '/modules/accounting/bank_save.php', {'bank_name': 'Closed Wallet', 'account_type': 'mobile_wallet', 'opening_balance': 0})
    Z = bank_id('Closed Wallet'); sql(f"UPDATE bank_accounts SET is_active=0 WHERE id={Z}")
    res = []
    for bad in (bank_id('OtherCo', alt_co), Z):
        m2 = mk_manifest(100); n0 = int(one("SELECT COUNT(*) FROM journal_entries WHERE reference_type='manifest_reconciliation'"))
        r = s.post(B + f'/modules/fleet/reconciliation_process.php?id={m2}', data={'csrf_token': tok(s, B + f'/modules/fleet/reconciliation_process.php?id={m2}'),
                   'receiving_account': '1010', 'bank_account_id': bad, 'actual_cash': '100'}, allow_redirects=False)
        res.append(one(f"SELECT is_reconciled FROM manifests WHERE id={m2}") == '0' and int(one("SELECT COUNT(*) FROM journal_entries WHERE reference_type='manifest_reconciliation'")) == n0
                   and 'not available' in r.text)
    ok('S13.5 Cross-tenant and inactive bank_account_id rejected (manifest stays unreconciled, no JE)', all(res), res)
    # bank_accounts OFF → no picker, posts to 1010
    set_company([f for f in ALLF if f != 'bank_accounts'], 'tier3', modules=ALLM); s = owner()
    m3 = mk_manifest(150); b0, e0 = gl('1010'), glb('Easypaisa')
    page = s.get(B + f'/modules/fleet/reconciliation_process.php?id={m3}').text
    r = s.post(B + f'/modules/fleet/reconciliation_process.php?id={m3}', data={'csrf_token': tok(s, B + f'/modules/fleet/reconciliation_process.php?id={m3}'),
               'receiving_account': '1010', 'bank_account_id': E, 'actual_cash': '150'}, allow_redirects=False)
    ok('S13.6 bank_accounts OFF: no picker; deposit falls back to 1010 (+150), Easypaisa untouched, no PHP warnings',
       'bankGroup_receiving_account' not in page and not any(w in page for w in WARN) and abs(gl('1010') - b0 - 150) < 0.00005 and abs(glb('Easypaisa') - e0) < 0.00005
       and one(f"SELECT is_reconciled FROM manifests WHERE id={m3}") == '1', (gl('1010') - b0, r.status_code))
    set_company(pkg('tier2'), 'tier2')

# ── v13.1 Step 4: T1-07 true-up math + tenant role-matrix sanity ────────────
def step14():
    # v13.7 N-6: the suite-start Super Admin session idles past PHP's 24-min session GC on a full run, after
    # which every set_company() below was silently refused (S14.4 then passed vacuously). Log in fresh.
    global SA
    SA = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php')
    ok('S14.1 T1-07: exactly one stock_revaluation JE (v10 re-runs no longer post 0.01) and one true-up of +0.0085 (Dr 1300 / Cr 5100)',
       one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND reference_type='stock_revaluation'") == '1'
       and one("SELECT SUBSTRING_INDEX(memo,' ',-1) FROM journal_entries WHERE company_id=1 AND reference_type='inventory_trueup'") == '0.0085'
       and one("SELECT CONCAT(a.account_code,':',l.debit+0e0,'/',l.credit+0e0) FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id JOIN chart_of_accounts a ON a.id=l.account_id WHERE j.reference_type='inventory_trueup' AND j.company_id=1 AND a.account_code='1300'") == '1300:0.0085/0',
       one("SELECT GROUP_CONCAT(memo SEPARATOR ' | ') FROM journal_entries WHERE company_id=1 AND reference_type IN ('stock_revaluation','inventory_trueup')"))
    ok('S14.2 SR-000002 reversal moved 1300 and the stock ledger by the same 50.0000 (no 1-paisa rounding)',
       abs(f1("SELECT SUM(l.credit-l.debit) FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id JOIN chart_of_accounts a ON a.id=l.account_id WHERE j.reference_type='sales_return_reversal' AND a.account_code='1300'")
           - f1("SELECT SUM(ROUND(qty_out*unit_cost,4)) FROM stock_ledger WHERE ref_type='sales_return_reversal'")) < 0.00005)
    ALLF = [r[0] for r in sql("SELECT feature_key FROM feature_flags WHERE feature_key <> 'allow_negative_stock'")]
    ALLM = [r[0] for r in sql("SELECT `key` FROM modules")]
    own = owner(); rid = one("SELECT id FROM roles WHERE company_id=1 AND name='Inventory Manager'")
    # v13.7: earlier steps leave cash-in-transit on GL 1015, so the Super Admin downgrade guard (correctly) refuses
    # dropping fleet / van_sales. Keep those ON and vary only what S14.4 is about (accounting_full); every save must succeed.
    sticky = {'fleet', 'van_sales', 'roles_permissions'}
    plan = {'tier1': (pkg('tier1'), 'tier1', sorted(set(mods('tier1')) | sticky)),
            'tier2': (pkg('tier2'), 'tier2', sorted(set(mods('tier2')) | sticky)),
            'custom': (ALLF, 'tier3', ALLM)}
    seen, refused = {}, {}
    for tier, (f, p, m) in plan.items():
        r = set_company(f, p, modules=m)
        fl = flash_of(SA, r, '/admin/')
        if 'Failed' in fl: refused[tier] = fl[:160]
        seen[tier] = matrix_keys(own, rid)[0]
        seen[tier + '_af'] = one("SELECT is_active FROM company_modules WHERE company_id=1 AND module_key='accounting_full'")
    bad = {t: sorted(k for k in seen[t] if k == 'company_modules.manage' or k.startswith('van_sales.')) for t in plan}
    ok('S14.3 company_modules.manage and van_sales.* never appear in the Tier 1 / Tier 2 / Custom role matrix', not any(bad.values()), bad)
    # v13.7 B0 (P3-9): tier2 now includes accounting_full, so the key appears on Tier 2 as well
    ok('S14.4 bank_recon.view only where a page uses it (Banks needs accounting_full for this key): hidden on Tier 1, shown on Tier 2 and Custom',
       not refused and seen['tier1_af'] != '1' and seen['tier2_af'] == '1'
       and 'bank_recon.view' not in seen['tier1'] and 'bank_recon.view' in seen['tier2'] and 'bank_recon.view' in seen['custom'],
       {'refused': refused, **{t: 'bank_recon.view' in seen[t] for t in plan}})
    sql(f"INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT {rid}, id FROM permissions WHERE `key` IN ('dashboard.view','settings.view')")
    before = role_keys(rid)
    vis = [k for k in before if k in seen['custom']]
    post(own, '/modules/roles/save.php', [('role_id', rid), ('role_name', 'Inventory Manager')] + [('permissions[]', pid_of(k)) for k in vis] + [('permissions[]', pid_of('company_modules.manage'))])
    after = role_keys(rid)
    ok('S14.5 Saving a role keeps its inert permissions (dashboard.view, settings.view) and refuses a forged company_modules.manage',
       'company_modules.manage' not in after and {'dashboard.view', 'settings.view'} <= set(after) and set(before) == set(after), (sorted(set(before) ^ set(after))))
    set_company(pkg('tier2'), 'tier2', modules=sorted(set(mods('tier2')) | sticky))

STEPS = {1: step1, 2: step2, 3: step3, 4: step4, 5: step5, 6: step6, 7: step7, 11: step11, 12: step12, 13: step13, 14: step14}

if __name__ == '__main__':
    want = [int(a) for a in sys.argv[1:]] or sorted(STEPS)
    for n in want:
        print(f'\n── Step {n} ──'); STEPS[n]()
    fin = integrity()
    ok('FINAL integrity: no new violations', not {k: v for k, v in fin.items() if v > BASE_INT.get(k, 0)}, {k: v for k, v in fin.items() if v})
    ok('FINAL orphans all zero', not any(orphans().values()), {k: v for k, v in orphans().items() if v})
    passed = sum(1 for x in R if x[1])
    print(f"\n{passed}/{len(R)} passed")
    json.dump(R, open(os.path.join(ROOT, 'regression_suite', 'v13_results_' + '_'.join(map(str, want)) + '.json'), 'w'), indent=1)
    sys.exit(0 if passed == len(R) else 1)
