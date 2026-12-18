#!/usr/bin/env python3
"""Phase 1A / v11 flow tests (expenses, vouchers, cash book, day close, GL dashboard)."""
import os, sys, re, json, subprocess, html as H, requests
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
    r = sql(q); return r[0][0] if r else None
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
def flash_after(s, r):
    loc = r.headers.get('Location')
    if not loc: return ''
    t = s.get(loc if loc.startswith('http') else B + '/modules/accounting/' + loc).text
    m = re.findall(r'class="alert[^"]*alert-(?:danger|success|warning)[^"]*"[^>]*>(.*?)</div>', t, re.S)
    return re.sub(r'<[^>]+>|\s+', ' ', m[0]).strip() if m else ''
def gl(cid, code): return float(one(f"SELECT COALESCE(SUM(l.debit-l.credit),0) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id={cid} AND a.account_code='{code}'"))
def acc(cid, code): return one(f"SELECT id FROM chart_of_accounts WHERE company_id={cid} AND account_code='{code}'")
def je_lines(je): return sorted((a, float(d), float(c)) for a, d, c in sql(f"SELECT a.account_code, l.debit, l.credit FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.journal_entry_id={je}"))
def last_cbv(): return sql("SELECT id, voucher_type, COALESCE(entity_type,'NULL'), amount, journal_entry_id FROM cash_bank_vouchers WHERE company_id=1 ORDER BY id DESC LIMIT 1")[0]
def audit(action, eid=None): return int(one(f"SELECT COUNT(*) FROM audit_logs WHERE company_id=1 AND action='{action}'" + (f" AND entity_id={eid}" if eid else '')))
def integrity():
    out = {}
    for r in sql(open(os.path.join(ROOT, 'regression_suite', 'integrity.sql')).read()):
        if r[0].startswith('CONTROL_'):
            out[f'{r[0]}#{r[1]}'] = int(abs(float(r[-1])) > 0.00005)
        else:
            out[r[0]] = int(float(r[1]))
    return out
def num(txt, ident):
    m = re.search(r'id="' + ident + r'"[^>]*>\s*(?:PKR\s*)?(-?[\d,]+\.?\d*)', txt); return float(m.group(1).replace(',', '')) if m else None
def pl_net(s, f, t):
    h = s.get(B + f'/modules/accounting/profit_and_loss.php?start_date={f}&end_date={t}').text
    m = re.findall(r'<span>(-?[\d,]+\.\d{2})</span>', h); return float(m[-1].replace(',', '')) if m else None

base = integrity()
own = login('admin@demotradersltd.com', 'Demo@1234')
sa = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php')
def set_company(cid, package, modules, features, values=None):
    d = [('company_id', cid), ('package_key', package)] + [('modules[]', m) for m in modules] + [('features[]', f) for f in features]
    d += [(f'feature_values[{k}]', v) for k, v in (values or {}).items()]
    return post(sa, '/admin/company_modules_save.php', d)
def feats(cid): return [r[0] for r in sql(f"SELECT feature_key FROM company_features WHERE company_id={cid} AND is_active=1")]
def pkg(k): return [r[0] for r in sql(f"SELECT feature_key FROM package_features WHERE package_key='{k}'")]
def mods(k): return json.loads(one(f"SELECT module_keys FROM packages WHERE `key`='{k}'"))

# ── 0. Registry ───────────────────────────────────────────────────────────
ok('R1 5 new flags registered with categories', sql("SELECT GROUP_CONCAT(CONCAT(feature_key,':',category) ORDER BY feature_key) FROM feature_flags WHERE feature_key IN ('expenses','cash_book','vouchers_full','day_close_lock','cashbook_title_label')")[0][0] ==
   'cash_book:feature,cashbook_title_label:label,day_close_lock:feature,expenses:feature,vouchers_full:feature')
ok('R2 package_features: vouchers_full only tier2/tier3; others all tiers',
   sorted(r[0] for r in sql("SELECT package_key FROM package_features WHERE feature_key='vouchers_full'")) == ['tier2', 'tier3'] and
   int(one("SELECT COUNT(*) FROM package_features WHERE feature_key IN ('expenses','cash_book','day_close_lock','cashbook_title_label')")) == 12)
ok('R3 COA backfilled: 8 accounts per company', all(int(r[1]) == 8 for r in sql("SELECT c.id, COUNT(a.id) FROM companies c LEFT JOIN chart_of_accounts a ON a.company_id=c.id AND a.account_code IN ('3200','6000','6110','6120','6130','6140','6150','6900') GROUP BY c.id")))
ok('R4 schema: books_locked_until + widened voucher_type + nullable entity_type',
   one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='companies' AND COLUMN_NAME='books_locked_until'") == '1' and
   'drawings' in one("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cash_bank_vouchers' AND COLUMN_NAME='voucher_type'") and
   one("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cash_bank_vouchers' AND COLUMN_NAME='entity_type'") == 'YES')
ok('R5 Tier-1 company: expenses ON, vouchers_full OFF', 'expenses' in feats(1) and 'vouchers_full' not in feats(1), one("SELECT package_key FROM companies WHERE id=1"))

# ── 1. Tier-1 expense PKR 500 Electricity from Cash ──────────────────────
v = own.get(B + '/modules/accounting/vouchers.php').text
ok('T1 Tier-1 vouchers page: "Record Expense" shown, no Contra/Journal tabs', 'Record Expense' in v and 'tab=contra' not in v and 'tab=journal' not in v)
cb0 = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text
d0 = own.get(B + '/modules/dashboard/index.php').text
p0 = num(d0, 'kpiProfit_today'); c0 = gl(1, '1000'); e0 = gl(1, '6130')
r = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 500, 'expense_account_id': acc(1, '6130'), 'paid_from': '1000', 'memo': 'Electricity bill'})
vid, vt, et, amt, je = last_cbv()
ok('T1 cash_bank_vouchers row (type expense, entity NULL, 500)', vt == 'expense' and et == 'NULL' and float(amt) == 500, f'V#{vid} {flash_after(own, r)[:60]}')
ok('T1 JE Dr 6130 500 / Cr 1000 500', je_lines(je) == [('1000', 0.0, 500.0), ('6130', 500.0, 0.0)], je_lines(je))
ok('T1 audit_logs voucher_expense', audit('voucher_expense', vid) == 1)
cb = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text
ok('T1 Cash Book shows 500.00 outflow & closing = GL 1000', 'Electricity bill' in cb and num(cb, 'expectedClosing') == round(gl(1, '1000'), 2), f'closing={num(cb, "expectedClosing")} gl={gl(1,"1000")}')
p1 = num(own.get(B + '/modules/dashboard/index.php').text, 'kpiProfit_today')
ok("T1 Dashboard today's net profit dropped by 500", p0 is not None and round(p0 - p1, 2) == 500.0, f'{p0} -> {p1}')
ok('T1 Dashboard net profit == P&L report (today & month)', p1 == pl_net(own, TODAY, TODAY) and
   num(own.get(B + '/modules/dashboard/index.php').text, 'kpiProfit_month') == pl_net(own, TODAY[:8] + '01', TODAY),
   f'dash={p1} pl={pl_net(own, TODAY, TODAY)}')
r = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'contra', 'voucher_date': TODAY, 'amount': 10, 'direction': 'cash_to_bank'})
ok('T1 Tier-1 contra POST -> 403 (vouchers_full OFF)', r.status_code == 403)

# ── 2. Tier-2: contra, drawings, manual journal ──────────────────────────
set_company(1, 'tier2', mods('tier2'), pkg('tier2'))
own = login('admin@demotradersltd.com', 'Demo@1234')
v = own.get(B + '/modules/accounting/vouchers.php').text
ok('T2 Tier-2 vouchers page shows Expense, Contra, Drawings, Capital, Journal tabs', all(x in v for x in ('tab=expense', 'tab=contra', 'tab=drawings', 'tab=capital', 'tab=journal')))
post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'contra', 'voucher_date': TODAY, 'amount': 200, 'direction': 'cash_to_bank'})
vid, vt, _, _, je = last_cbv()
ok('T2 Contra Cash→Bank 200: Dr 1010 / Cr 1000 + audit', vt == 'contra' and je_lines(je) == [('1000', 0.0, 200.0), ('1010', 200.0, 0.0)] and audit('voucher_contra', vid) == 1)
post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'drawings', 'voucher_date': TODAY, 'amount': 300, 'paid_from': '1000'})
vid, vt, _, _, je = last_cbv()
ok('T2 Drawings 300: Dr 3200 / Cr 1000 + audit', vt == 'drawings' and je_lines(je) == [('1000', 0.0, 300.0), ('3200', 300.0, 0.0)] and audit('voucher_drawings', vid) == 1)
n_je = int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1"))
mj = {'voucher_type': 'journal', 'voucher_date': TODAY, 'memo': 'Reclass misc',
      'lines[0][account_id]': acc(1, '6150'), 'lines[0][debit]': 100, 'lines[0][credit]': 0, 'lines[0][entity_type]': 'none',
      'lines[1][account_id]': acc(1, '6000'), 'lines[1][debit]': 0, 'lines[1][credit]': 100, 'lines[1][entity_type]': 'none'}
post(own, '/modules/accounting/voucher_save.php', mj)
je = one("SELECT MAX(id) FROM journal_entries WHERE company_id=1 AND reference_type='manual_journal'")
ok('T2 Manual journal balanced Dr 6150 / Cr 6000 + audit', je and je_lines(je) == [('6000', 0.0, 100.0), ('6150', 100.0, 0.0)] and audit('manual_journal', je) == 1)
bad = dict(mj); bad['lines[0][account_id]'] = acc(1, '1300')
r = post(own, '/modules/accounting/voucher_save.php', bad)
ok('T2 Manual journal touching 1300 Inventory REJECTED', int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1")) == n_je + 1 and 'Inventory (1300)' in flash_after(own, r), flash_after(own, r)[:70])
bad = dict(mj); bad['lines[0][account_id]'] = acc(1, '1200')
r = post(own, '/modules/accounting/voucher_save.php', bad)
ok('T2 Manual journal on 1200 without a customer REJECTED', int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1")) == n_je + 1, flash_after(own, r)[:60])

# ── 3. Physical cash count: 50 short ─────────────────────────────────────
cb = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text
exp = num(cb, 'expectedClosing')
r = post(own, '/modules/accounting/cash_book.php', {'action': 'cash_count', 'date': TODAY, 'counted': round(exp - 50, 2)})
vid, vt, _, amt, je = last_cbv()
ok('T3 Cash count 50 below expected posts Dr 6900 / Cr 1000 = 50.00 + audit',
   je_lines(je) == [('1000', 0.0, 50.0), ('6900', 50.0, 0.0)] and audit('voucher_over_short', vid) == 1, flash_after(own, r)[:60])
ok('T3 Cash Book closing now equals counted cash', num(own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text, 'expectedClosing') == round(exp - 50, 2))

# ── 4. Day close lock ────────────────────────────────────────────────────
r = post(own, '/modules/accounting/cash_book.php', {'action': 'lock', 'date': TODAY})
ok('T4 Lock books through today (+ audit old/new)', one("SELECT books_locked_until FROM companies WHERE id=1") == TODAY and
   one("SELECT COUNT(*) FROM audit_logs WHERE company_id=1 AND action='books_lock' AND new_data LIKE '%" + TODAY + "%' AND old_data IS NOT NULL") == '1')
n_inv, n_je = int(one("SELECT COUNT(*) FROM invoices WHERE company_id=1")), int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1"))
r = post(own, '/modules/sales/invoice_save.php', {'customer_id': 1, 'warehouse_id': 1, 'invoice_date': TODAY, 'amount_paid': 0,
        'lines[0][product_id]': 3, 'lines[0][qty]': 1, 'lines[0][unit_price]': 120, 'lines[0][line_uom]': 'base'})
fl = re.sub(r'<[^>]+>|\s+', ' ', own.get(B + '/modules/sales/' + (r.headers.get('Location') or 'invoice_new.php').split('/')[-1]).text)
ok('T4 Invoice on locked date blocked cleanly (no 500, flash shown, nothing saved)', r.status_code in (302, 303) and 'Books are closed through' in fl and
   int(one("SELECT COUNT(*) FROM invoices WHERE company_id=1")) == n_inv, f'http={r.status_code}')
r = post(own, '/modules/sales/standalone_payment_save.php', {'customer_id': 1, 'amount': 1, 'payment_date': TODAY, 'method': 'cash', 'reference': 'v11-lock'})
loc = r.headers.get('Location') or ''
fl = re.sub(r'<[^>]+>|\s+', ' ', own.get(loc if loc.startswith('http') else B + '/modules/sales/' + (loc or 'standalone_payment.php')).text)
ok('T4 Customer receipt on locked date blocked cleanly', r.status_code in (302, 303) and 'Books are closed through' in fl and int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1")) == n_je, f'http={r.status_code}')
r = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 5, 'expense_account_id': acc(1, '6150'), 'paid_from': '1000'})
ok('T4 Expense on locked date blocked cleanly', r.status_code == 302 and 'Books are closed through' in flash_after(own, r) and int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1")) == n_je)
cb = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text
ok('T4 Locked day is read-only (no + Add Expense / count form)', 'id="quickExpense"' not in cb and 'id="cashCount"' not in cb and 'This day is closed' in cb)
post(own, '/modules/accounting/cash_book.php', {'action': 'unlock', 'date': TODAY, 'reopen_to': ''})
r = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 5, 'expense_account_id': acc(1, '6150'), 'paid_from': '1000'})
ok('T4 Unlock restores posting (+ audit)', one("SELECT books_locked_until FROM companies WHERE id=1") in (None, 'NULL') and int(one("SELECT COUNT(*) FROM journal_entries WHERE company_id=1")) == n_je + 1 and audit('books_unlock') == 1, one("SELECT books_locked_until FROM companies WHERE id=1"))

# ── 5. Toggle rule ───────────────────────────────────────────────────────
t2 = pkg('tier2')
set_company(1, 'tier2', mods('tier2'), [f for f in t2 if f != 'vouchers_full'])
own = login('admin@demotradersltd.com', 'Demo@1234')
v = own.get(B + '/modules/accounting/vouchers.php').text
ok('T5 vouchers_full OFF: Contra/Drawings/Journal tabs hidden, Expense kept', 'tab=contra' not in v and 'tab=journal' not in v and 'tab=drawings' not in v and 'Record Expense' in v)
ok('T5 vouchers_full OFF (4B): Recent Expenses hides contra/drawings while DB rows stay intact', 'Contra</span>' not in v and 'Drawings</span>' not in v and int(one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id=1 AND voucher_type IN ('contra','drawings')")) >= 2)
set_company(1, 'tier2', mods('tier2'), [f for f in t2 if f not in ('vouchers_full', 'expenses')])
own = login('admin@demotradersltd.com', 'Demo@1234')
cb = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text
d_nav = own.get(B + '/modules/dashboard/index.php').text
v = own.get(B + '/modules/accounting/vouchers.php', allow_redirects=False)
r = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'expense', 'voucher_date': TODAY, 'amount': 5, 'expense_account_id': acc(1, '6150'), 'paid_from': '1000'})
ok('T5 expenses & vouchers_full both OFF: #cbExpenseLink hidden, vouchers hidden + 403, expense POST 403 (Law 2)',
   'id="quickExpense"' not in cb and 'id="cbExpenseLink"' not in cb and 'vouchers.php' not in d_nav and v.status_code == 403 and r.status_code == 403, f'get={v.status_code} post={r.status_code}')
set_company(1, 'tier2', mods('tier2'), t2, {'cashbook_title_label': 'Daily Cash Register'})
own = login('admin@demotradersltd.com', 'Demo@1234')
cb = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}').text
ok('T5 cashbook_title_label set in Super Admin updates Cash Book title + sidebar', H.unescape(re.search(r'id="cashbookTitle">([^<]+)<', cb).group(1)) == 'Daily Cash Register' and 'Daily Cash Register</a>' in H.unescape(cb))
set_company(1, 'tier2', mods('tier2'), [f for f in t2 if f != 'cash_book'])
own = login('admin@demotradersltd.com', 'Demo@1234')
d = own.get(B + '/modules/dashboard/index.php').text
ok('T5 cash_book OFF: sidebar link gone, page 403', 'cash_book.php' not in d and own.get(B + '/modules/accounting/cash_book.php', allow_redirects=False).status_code == 403)
set_company(1, 'tier2', mods('tier2'), t2)

# ── 6. Dashboard tiles = GL ──────────────────────────────────────────────
own = login('admin@demotradersltd.com', 'Demo@1234')
d = own.get(B + '/modules/dashboard/index.php').text
ar = sql("SELECT COALESCE(SUM(CASE WHEN balance>0 THEN balance END),0), COALESCE(SUM(CASE WHEN balance<0 THEN -balance END),0) FROM customers WHERE company_id=1")[0]
ok('T6 Inventory tile = GL 1300', re.search(r'Inventory Value \(GL 1300\)</div>\s*<div class="kpi-value">PKR ([\d,]+)', d).group(1) == f'{gl(1, "1300"):,.0f}', f'{gl(1,"1300"):,.2f}')
ok('T6 Open AR / Advances / Net GL 1200 tiles match', num(d, 'kpiOpenAr') == round(float(ar[0])) and num(d, 'kpiAdvances') == round(float(ar[1])) and num(d, 'kpiGl1200') == round(gl(1, '1200')),
   f'AR={ar} gl1200={gl(1,"1200")}')
ok('T6 Dashboard month net profit == P&L report', num(d, 'kpiProfit_month') == pl_net(own, TODAY[:8] + '01', TODAY), f"{num(d, 'kpiProfit_month')} vs {pl_net(own, TODAY[:8] + '01', TODAY)}")

# ── 7. Integrity ─────────────────────────────────────────────────────────
fin = integrity()
ok('FINAL integrity: no new violations (balanced JEs, AR/AP cache, GL1300 = stock)', not {k: v for k, v in fin.items() if v > base.get(k, 0)}, {k: v for k, v in fin.items() if v})
orph = {k: int(v) for k, v in sql(open(os.path.join(ROOT, 'regression_suite', 'orphans.sql')).read())}
ok('FINAL orphans.sql all zero', not any(orph.values()), orph)
passed = sum(1 for x in R if x[1])
print(f"\n{passed}/{len(R)} passed")
json.dump(R, open(os.path.join(ROOT, 'regression_suite', 'v11_results.json'), 'w'), indent=1)
sys.exit(0 if passed == len(R) else 1)
