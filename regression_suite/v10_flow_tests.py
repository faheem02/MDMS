#!/usr/bin/env python3
"""Phase 0 / v10 flow tests via http://localhost/MDMS."""
import os, re, json, subprocess, sys, requests
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
B = os.environ.get('MDMS_BASE_URL', 'http://localhost/MDMS')
DB = os.environ.get('MDMS_DB_NAME', 'mdms_db')
MYSQL = os.environ.get('MYSQL_BIN', r'C:\xampp\mysql\bin\mysql.exe' if os.name == 'nt' else 'mysql')
PHP = os.environ.get('PHP_BIN', r'C:\xampp\php\php.exe' if os.name == 'nt' else 'php')
R = []

def sql(q):
    out = subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', '-B', DB, '-e', q], capture_output=True, text=True, encoding='utf-8', errors='replace')
    if out.returncode: raise RuntimeError(out.stderr)
    return [l.split('\t') for l in out.stdout.strip().split('\n') if l]

def one(q):
    r = sql(q); return r[0][0] if r else None

def ok(name, cond, ev=''):
    R.append((name, bool(cond), ev)); print(('PASS' if cond else 'FAIL'), name, '|', ev)

def tok(s, url):
    m = re.search(r'name="csrf_token" value="([^"]+)"', s.get(url).text)
    return m.group(1) if m else ''

def login(email, pw, path='/auth/login.php'):
    s = requests.Session(); t = tok(s, B + path)
    s.post(B + path, data={'csrf_token': t, 'email': email, 'password': pw})
    s.headers['X-CSRF-Token'] = t
    s.t = tok(s, B + '/modules/dashboard/index.php') or t
    return s

def post(s, path, data, **kw):
    d = dict(data); d['csrf_token'] = s.t
    return s.post(B + path, data=d, allow_redirects=False, **kw)

def gl(cid, code):
    return float(one(f"SELECT COALESCE(SUM(l.debit-l.credit),0) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id={cid} AND a.account_code='{code}'"))

def stockval(cid):
    return float(one(f"SELECT COALESCE(SUM(ROUND((qty_in-qty_out)*COALESCE(unit_cost,0),4)),0) FROM stock_ledger WHERE company_id={cid}"))

def audits(): return int(one("SELECT COUNT(*) FROM audit_logs"))

def integrity():
    out = {}
    for r in sql(open(os.path.join(ROOT, 'regression_suite', 'integrity.sql')).read()):
        if r[0].startswith('CONTROL_'):
            out[f'{r[0]}#{r[1]}'] = int(abs(float(r[-1])) > 0.00005)
        else:
            out[r[0]] = int(float(r[1]))
    return out

own = login('admin@demotradersltd.com', 'Demo@1234')
sa = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php')
sa.t = tok(sa, B + '/admin/company_modules.php?id=1')

def set_company(cid, package, modules, features):
    d = [('csrf_token', sa.t), ('company_id', cid), ('package_key', package)]
    d += [('modules[]', m) for m in modules] + [('features[]', f) for f in features]
    sa.post(B + '/admin/company_modules_save.php', data=d, allow_redirects=False)
    return sa.get(B + f'/admin/company_modules.php?id={cid}').text

def cur_modules(cid): return [r[0] for r in sql(f"SELECT module_key FROM company_modules WHERE company_id={cid} AND is_active=1")]
def cur_features(cid): return [r[0] for r in sql(f"SELECT feature_key FROM company_features WHERE company_id={cid} AND is_active=1")]

base_int = integrity()
print('baseline integrity non-zero:', {k: v for k, v in base_int.items() if v})

# ── T1 Tier-1 stock adjustment (warehouse_multi OFF) ─────────────────────────
ok('T1 tier1 company has warehouse_multi OFF', 'warehouse_multi' not in cur_features(1))
a0, g1300, g5100, sv0 = audits(), gl(1, '1300'), gl(1, '5100'), stockval(1)
ucost = float(one("SELECT IF(avg_cost > 0, avg_cost, cost_price) FROM products WHERE id = 3"))  # v12: moving average
# v13 Step 1: on Tier 1 adjustments are made from Stock Levels (Quick Adjustment); the document form is a multi-warehouse tool
c403 = post(own, '/modules/inventory/adjustment_form.php', {'action': 'create_adjustment', 'warehouse_id': 1, 'adjustment_date': '2026-11-19', 'reason_code': 'damage'}).status_code
ok('T1 Tier 1: multi-warehouse adjustment document form -> 403 (Stock Levels only)', c403 == 403, c403)
post(own, '/modules/inventory/index.php', {'action': 'quick_adjust', 'product_id': 3, 'qty': 2, 'reason': 'damaged', 'direction': 'out', 'notes': 'v10 test'})
adj = int(one("SELECT MAX(id) FROM stock_adjustments WHERE company_id=1"))
ok('T1 single-WH tier forces default warehouse', one(f"SELECT warehouse_id FROM stock_adjustments WHERE id={adj}") == '1')
d1300, d5100 = round(gl(1, '1300') - g1300, 4), round(gl(1, '5100') - g5100, 4)
ok('T1 adjustment posted', one(f"SELECT status FROM stock_adjustments WHERE id={adj}") == 'posted')
ok('T1 GL 1300 credit = 5100 debit = 2 x cost (4-dp)', abs(d1300 + round(2 * ucost, 4)) < 0.00005 and abs(d5100 - round(2 * ucost, 4)) < 0.00005, f'd1300={d1300} d5100={d5100} unit={ucost}')
ok('T1 stock value moved with GL', abs(round(stockval(1) - sv0, 4) - d1300) < 0.00005, f'dStock={round(stockval(1)-sv0,4)}')
ok('T1 audit_logs row written', audits() - a0 >= 1 and one(f"SELECT COUNT(*) FROM audit_logs WHERE entity_type='stock_adjustment' AND entity_id={adj}") == '1')

# ── Upgrade company 1 to tier2 via Super Admin (exercise save + package_features) ──
t2 = [r[0] for r in sql("SELECT feature_key FROM package_features WHERE package_key='tier2'")]
mods_t2 = json.loads(one("SELECT module_keys FROM packages WHERE `key`='tier2'"))
html = set_company(1, 'tier2', mods_t2, t2)
ok('SA tier2 save -> company_features == package_features(tier2)', sorted(cur_features(1)) == sorted(t2), f'{len(cur_features(1))} vs {len(t2)}')
ok('SA audit has old_data + new_data', one("SELECT old_data IS NOT NULL AND new_data IS NOT NULL FROM audit_logs WHERE action='update_company_modules' ORDER BY id DESC LIMIT 1") == '1')
sa.post(B + '/admin/company_modules_save.php', data={'csrf_token': sa.t, 'company_id': 1, 'package_key': 'tier99', 'modules[]': mods_t2}, allow_redirects=False)
ok('SA rejects unknown package_key', one("SELECT package_key FROM companies WHERE id=1") == 'tier2')
own = login('admin@demotradersltd.com', 'Demo@1234')

# ── T2 PO: order 100, receive 40, return 41 blocked, return 10 ok ────────────
post(own, '/modules/purchases/po_save.php', {'supplier_id': 1, 'po_date': '2026-11-19', 'lines[0][product_id]': 9, 'lines[0][qty]': 100, 'lines[0][unit_cost]': 100, 'lines[0][line_uom]': 'base'})
po = int(one("SELECT MAX(id) FROM purchase_orders WHERE company_id=1"))
post(own, '/modules/purchases/po_action.php', {'po_id': po, 'action': 'approve'})
item = one(f"SELECT id FROM purchase_order_items WHERE po_id={po}")
post(own, '/modules/purchases/po_action.php', {'po_id': po, 'action': 'receive', 'warehouse_id': 1, f'recv[{item}]': 40})
ok('T2 PO received 40 of 100', [float(x) for x in sql(f"SELECT base_qty, received_qty FROM purchase_order_items WHERE id={item}")[0]] == [100.0, 40.0])
aj = own.get(B + f'/modules/purchases/returns.php?ajax_action=get_po_items&po_id={po}&warehouse_id=1').json()
ok('T2 AJAX eligible qty = received - returned = 40', aj and float(aj[0]['eligible_qty']) == 40.0, str(aj and aj[0]['eligible_qty']))
def pret(qty, src, pid=9):
    r = post(own, '/modules/purchases/returns.php', {'supplier_id': 1, 'warehouse_id': 1, 'purchase_order_id': src, 'return_date': __import__('datetime').datetime.now(__import__('zoneinfo').ZoneInfo('Asia/Karachi')).strftime('%Y-%m-%d'), 'reason': 'v10', 'product_id[0]': pid, 'quantity[0]': qty, 'unit_price[0]': 1, 'subtotal[0]': qty})
    fl = [re.sub(r'\s+', ' ', x)[:200] for x in re.findall(r'alert-danger[^>]*>(.{0,400})', r.text, re.S)]
    print('   pret', qty, src, r.status_code, fl[:1])
    return r
n0 = int(one("SELECT COUNT(*) FROM purchase_returns WHERE company_id=1"))
pret(41, po)
ok('T2 return 41 > received 40 BLOCKED', int(one("SELECT COUNT(*) FROM purchase_returns WHERE company_id=1")) == n0 and float(one(f"SELECT returned_qty+0 FROM purchase_order_items WHERE id={item}")) == 0)
a0, g2000, sv0 = audits(), gl(1, '2000'), stockval(1)
pret(10, po)
pr = one("SELECT MAX(id) FROM purchase_returns WHERE company_id=1")
ok('T2 return 10 succeeds', int(one("SELECT COUNT(*) FROM purchase_returns WHERE company_id=1")) == n0 + 1 and float(one(f"SELECT returned_qty+0 FROM purchase_order_items WHERE id={item}")) == 10)
ok('T2 GL 2000 debited & stock out & audit', gl(1, '2000') > g2000 and stockval(1) < sv0 and one(f"SELECT COUNT(*) FROM audit_logs WHERE entity_type='purchase_return' AND entity_id={pr}") == '1',
   f'dAP={round(gl(1,"2000")-g2000,2)} dStock={round(stockval(1)-sv0,2)}')
pret(31, po)
ok('T2 second return 31 (> 30 left) BLOCKED', float(one(f"SELECT returned_qty+0 FROM purchase_order_items WHERE id={item}")) == 10)

# ── T3 Quick purchase return cap ────────────────────────────────────────────
post(own, '/modules/purchases/quick_purchase_save.php', {'supplier_id': 1, 'warehouse_id': 1, 'purchase_date': '2026-11-19', 'lines[0][product_id]': 3, 'lines[0][qty]': 5, 'lines[0][unit_cost]': 50, 'lines[0][line_uom]': 'base'})
qp = int(one("SELECT MAX(id) FROM quick_purchases WHERE company_id=1"))
ok('T3 QP created with 5 units', float(one(f"SELECT SUM(base_qty)+0 FROM quick_purchase_items WHERE quick_purchase_id={qp}")) == 5)
srcs = own.get(B + '/modules/purchases/returns.php?ajax_action=get_pos&supplier_id=1').json()
ok('T3 QP selectable as return source', any(x['id'] == f'qp:{qp}' for x in srcs))
pret(6, f'qp:{qp}', 3)
ok('T3 QP return 6 > 5 BLOCKED', float(one(f"SELECT SUM(returned_qty)+0 FROM quick_purchase_items WHERE quick_purchase_id={qp}")) == 0)
pret(3, f'qp:{qp}', 3); pret(3, f'qp:{qp}', 3)
ok('T3 QP return 3 ok, then 3 more (>2 left) BLOCKED; returned_qty=3', float(one(f"SELECT SUM(returned_qty)+0 FROM quick_purchase_items WHERE quick_purchase_id={qp}")) == 3)
ok('T3 purchase_returns.quick_purchase_id stored', one(f"SELECT COUNT(*) FROM purchase_returns WHERE quick_purchase_id={qp}") == '1')

# ── T4 warehouse_multi OFF guard + consolidate ─────────────────────────────
sql("INSERT INTO stock_ledger (company_id, product_id, warehouse_id, type, qty_in, qty_out, balance_after, unit_cost, ref_type, notes) SELECT 1, 3, 8, 'transfer_in', 4, 0, 4, 50, 'test', 'v10 seed' FROM DUAL")
sql("UPDATE stock_levels SET qty_on_hand=qty_on_hand-4 WHERE company_id=1 AND product_id=3 AND warehouse_id=1")
sql("INSERT INTO stock_ledger (company_id, product_id, warehouse_id, type, qty_in, qty_out, balance_after, unit_cost, ref_type, notes) SELECT 1, 3, 1, 'transfer_out', 0, 4, 0, 50, 'test', 'v10 seed' FROM DUAL")
sql("INSERT INTO stock_levels (company_id, product_id, warehouse_id, qty_on_hand) VALUES (1,3,8,4) ON DUPLICATE KEY UPDATE qty_on_hand=qty_on_hand+4")
feats_off = [f for f in t2 if f != 'warehouse_multi']
html = set_company(1, 'tier2', mods_t2, feats_off)
ok('T4 warehouse_multi OFF BLOCKED while WH#8 holds stock', 'warehouse_multi' in cur_features(1))
g0, sv0 = gl(1, '1300'), stockval(1)
sa.post(B + '/admin/company_consolidate_stock.php', data={'csrf_token': sa.t, 'company_id': 1}, allow_redirects=False)
ok('T4 consolidate moved stock, 0 GL change, stock value unchanged',
   float(one("SELECT COALESCE(SUM(qty_on_hand),0)+0 FROM stock_levels WHERE company_id=1 AND warehouse_id=8")) == 0 and round(gl(1, '1300') - g0, 4) == 0 and abs(stockval(1) - sv0) < 0.005,
   f'dGL={round(gl(1,"1300")-g0,4)} dStock={round(stockval(1)-sv0,4)}')
set_company(1, 'tier2', mods_t2, feats_off)
ok('T4 warehouse_multi OFF succeeds after consolidation', 'warehouse_multi' not in cur_features(1))

# ── T5 fleet OFF guard ───────────────────────────────────────────────────────
t3 = [r[0] for r in sql("SELECT feature_key FROM package_features WHERE package_key='tier3'")]
mods_t3 = json.loads(one("SELECT module_keys FROM packages WHERE `key`='tier3'"))
alt_co = int(one("SELECT MIN(id) FROM companies WHERE id <> 1") or 12)
set_company(alt_co, 'tier3', mods_t3, t3)
sql(f"SET FOREIGN_KEY_CHECKS=0; INSERT INTO manifests (company_id, manifest_date, status, driver_id, vehicle_id, area_id, route_id, created_by) VALUES ({alt_co}, CURDATE(), 'draft', 0, 0, 0, 0, 0)")
set_company(alt_co, 'tier3', [m for m in mods_t3 if m != 'fleet'], t3)
ok('T5 fleet OFF BLOCKED with open manifest', 'fleet' in cur_modules(alt_co))
sql(f"UPDATE manifests SET status='completed' WHERE company_id={alt_co} AND status='draft'")
sql(f"SET FOREIGN_KEY_CHECKS=0; DELETE FROM manifests WHERE company_id={alt_co} AND driver_id=0")
set_company(alt_co, 'tier3', [m for m in mods_t3 if m != 'fleet'], t3)
ok('T5 fleet OFF allowed once no open manifest and GL1015 = 0', 'fleet' not in cur_modules(alt_co), f'GL1015={gl(alt_co,"1015")}')

# ── T6 sales_orders / quick_purchase / purchase_returns OFF → read-only ─────
own = login('admin@demotradersltd.com', 'Demo@1234')
sql("INSERT INTO sales_orders (company_id, so_number, customer_id, order_date, status, total_amount, created_by) VALUES (1,'SO-V10',NULL,CURDATE(),'confirmed',0,(SELECT id FROM users WHERE email='admin@demotradersltd.com'))")
so = one("SELECT MAX(id) FROM sales_orders WHERE company_id=1")
off = [f for f in feats_off if f not in ('sales_orders', 'quick_purchase', 'purchase_returns')]
html = set_company(1, 'tier2', mods_t2, off)
ok('T6 SA save with open SO shows warning (not blocked)', 'sales_orders' not in cur_features(1) and 'open sales order' in html)
own = login('admin@demotradersltd.com', 'Demo@1234')
g = lambda p: own.get(B + p, allow_redirects=False)
# v13 (approved owner decision 1, LAW 2): a switched-OFF feature is hidden and 403 — rows and GL stay intact; ON restores
ok('T6 SO list / view -> 403 when sales_orders OFF (LAW 2)', g('/modules/sales/sales_orders_list.php').status_code == 403 and g(f'/modules/sales/sales_order_view.php?id={so}').status_code == 403)
ok('T6 sales_order_new / save / so_to_invoice -> 403', g('/modules/sales/sales_order_new.php').status_code == 403 and post(own, '/modules/sales/sales_order_save.php', {}).status_code == 403 and post(own, '/modules/sales/so_to_invoice.php', {'id': so}).status_code == 403)
ok('T6 quotations stay usable (own flag ON) but quotation_to_so -> 403 without sales_orders', g('/modules/sales/quotation_new.php').status_code == 200 and post(own, '/modules/sales/quotation_to_so.php', {'id': 1}).status_code == 403 and g('/modules/sales/quotations_list.php').status_code == 200)
c = post(own, '/modules/sales/so_cancel.php', {'id': so})
ok('T6 SO cancel -> 403 while OFF; SO row kept intact', c.status_code == 403 and one(f"SELECT status FROM sales_orders WHERE id={so}") == 'confirmed', f'http={c.status_code}')
ok('T6 quick_purchase OFF: create 403, history 200', g('/modules/purchases/quick_purchase.php').status_code == 403 and post(own, '/modules/purchases/quick_purchase_save.php', {}).status_code == 403 and g('/modules/purchases/index.php').status_code == 200 and g(f'/modules/purchases/purchase_view.php?id={qp}').status_code == 200)
pr_list = g('/modules/purchases/returns.php')
pr_post = pret(1, po).status_code
prv = g(f'/modules/purchases/return_view.php?id={pr}').status_code
ok('T6 purchase_returns OFF: list / POST / view -> 403, rows intact', pr_list.status_code == 403 and pr_post == 403 and prv == 403 and one(f"SELECT COUNT(*) FROM purchase_returns WHERE id={pr}") == '1', f'list={pr_list.status_code} post={pr_post} view={prv}')
nav = g('/modules/dashboard/index.php').text
ok('T6 navbar hides SO / purchase-return links after flags OFF (quotations link stays)', 'sales_orders_list.php' not in nav and 'purchases/returns.php' not in nav and 'quotations_list.php' in nav)
set_company(1, 'tier2', mods_t2, feats_off)
own = login('admin@demotradersltd.com', 'Demo@1234')
g = lambda p: own.get(B + p, allow_redirects=False)
nav = g('/modules/dashboard/index.php').text
ok('T6 switching back ON restores links, SO view (Convert / Cancel) and the purchase return', 'sales_orders_list.php' in nav and 'purchases/returns.php' in nav
   and g(f'/modules/sales/sales_order_view.php?id={so}').status_code == 200 and g(f'/modules/purchases/return_view.php?id={pr}').status_code == 200)
c = post(own, '/modules/sales/so_cancel.php', {'id': so})
ok('T6 Cancel works again once ON', one(f"SELECT status FROM sales_orders WHERE id={so}") == 'cancelled', f'http={c.status_code}')

# ── T7 signups / package_features 1:1 ─────────────────────────────────────
for pk in ('tier1', 'tier2'):
    exp = sorted(r[0] for r in sql(f"SELECT feature_key FROM package_features WHERE package_key='{pk}'"))
    php = f"require 'config/database.php'; require 'includes/functions.php'; $p=get_pdo(); $p->beginTransaction(); $p->exec(\"INSERT INTO companies (name, slug) VALUES ('T{pk}','t-{pk}-v10')\"); $c=(int)$p->lastInsertId(); seed_package_features($p,$c,'{pk}'); echo json_encode($p->query(\"SELECT feature_key FROM company_features WHERE company_id=$c AND is_active=1 ORDER BY feature_key\")->fetchAll(PDO::FETCH_COLUMN)); $p->rollBack();"
    out = subprocess.run([PHP, '-r', php], capture_output=True, text=True, cwd=ROOT, env={**os.environ, 'MDMS_DB_NAME': DB})
    got = sorted(json.loads(out.stdout or '[]'))
    ok(f'T7 {pk} signup seeds == package_features 1:1', got == exp, f'{len(got)} vs {len(exp)} {out.stderr[:120]}')

# ── T8 booker isolation + cost privacy ────────────────────────────────────
bk = login('booker@test.com', 'admin123')
area = one("SELECT ba.area_id FROM booker_assignments ba JOIN users u ON u.id=ba.user_id WHERE u.email='booker@test.com' AND ba.active_lock=1 LIMIT 1")
buid = one("SELECT id FROM users WHERE email='booker@test.com'")
cid_b = one("SELECT company_id FROM users WHERE email='booker@test.com'")
allowed = {r[0] for r in sql(f"SELECT invoice_number FROM invoices WHERE company_id={cid_b} AND (area_id={area} OR booker_id={buid})")}
other = {r[0] for r in sql(f"SELECT invoice_number FROM invoices WHERE company_id={cid_b} AND NOT (COALESCE(area_id,0)={area} OR COALESCE(booker_id,0)={buid})")}
page = bk.get(B + '/modules/sales/index.php').text
shown_other = [n for n in other if n and n in page]
ok('T8 booker sales/index shows only own territory', not shown_other, f'area={area} allowed={len(allowed)} other={len(other)} leaked={shown_other[:3]}')
oinv = one(f"SELECT id FROM invoices WHERE company_id={cid_b} AND NOT (COALESCE(area_id,0)={area} OR COALESCE(booker_id,0)={buid}) LIMIT 1")
if oinv:
    r = bk.get(B + f'/modules/sales/invoice_view.php?id={oinv}', allow_redirects=False)
    ok('T8 booker cannot open out-of-territory invoice', r.status_code in (302, 403), f'http={r.status_code}')
for p in ('/modules/sales/returns_list.php', '/modules/sales/sales_orders_list.php'):
    r = bk.get(B + p); ok(f'T8 booker {p.split("/")[-1]} loads scoped (no error)', r.status_code in (200, 403) and 'Fatal' not in r.text, f'http={r.status_code}')
j = bk.get(B + '/modules/sales/product_lookup.php?q=a').text + bk.get(B + '/modules/sales/product_lookup.php?q=a&mode=purchase').text
ok('T8 booker product_lookup has no cost/purchase fields', not re.search(r'cost_price|purchase_cost|purchase_gst|purchase_standard_discount', j), j[:80])
jo = own.get(B + '/modules/sales/product_lookup.php?q=a').text
jp = own.get(B + '/modules/sales/product_lookup.php?q=a&mode=purchase').text
ok('T8 owner: sales mode hides cost, purchase mode shows cost', 'cost_price' not in jo and 'cost_price' in jp)

# ── T9 protected company ─────────────────────────────────────────────────
for ep, data in (('/admin/company_delete.php', {'company_id': 1, 'id': 1}), ('/admin/company_toggle.php', {'company_id': 1, 'id': 1}), ('/admin/company_timer_save.php', {'company_id': 1, 'id': 1, 'expires_at': '2020-01-01', 'days': 1})):
    before = one("SELECT CONCAT(is_active,'|',COALESCE(expires_at,'')) FROM companies WHERE id=1")
    sa.post(B + ep, data={**data, 'csrf_token': sa.t}, allow_redirects=False)
    ok(f'T9 protected company unchanged by {ep.split("/")[-1]}', one("SELECT CONCAT(is_active,'|',COALESCE(expires_at,'')) FROM companies WHERE id=1") == before and one("SELECT COUNT(*) FROM companies WHERE id=1") == '1')

# ── Final invariants ─────────────────────────────────────────────────────
fin = integrity()
new_bad = {k: v for k, v in fin.items() if v > base_int.get(k, 0)}
ok('FINAL integrity: no new violations (incl. GL1300 == stock value)', not new_bad, str(new_bad))
ok('FINAL GL1300 vs stock value company 1 <= 0.01', abs(gl(1, '1300') - stockval(1)) <= 0.01, f'{gl(1,"1300"):.4f} vs {stockval(1):.4f}')
passed = sum(1 for r in R if r[1])
print(f"\n{passed}/{len(R)} passed")
json.dump(R, open(os.path.join(ROOT, 'regression_suite', 'v10_results.json'), 'w'), indent=1)
sys.exit(0 if passed == len(R) else 1)
