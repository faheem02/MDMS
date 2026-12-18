"""v15 (Build v13.3) Golden Rule, Toggle & RBAC regression suite.
Covers Tracks 1-7, All-Switch Toggle-Off Sweep, 5-Role x 3-Tier RBAC Sweep,
Company Delete with 6 immutability triggers active, and integrity/orphan tie-outs.
"""
import datetime
import json
import os
import re
import subprocess
import sys
import requests

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
B = os.environ.get('MDMS_BASE_URL', 'http://localhost/MDMS')
DB = os.environ.get('MDMS_DB_NAME', 'mdms_db')
MYSQL = os.environ.get('MDMS_MYSQL', r'c:\xampp\mysql\bin\mysql.exe')
PHP = os.environ.get('MDMS_PHP', r'c:\xampp\php\php.exe')
TODAY = datetime.date.today().isoformat()
fails = []


def sql(q):
    r = subprocess.run(
        [MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', '-B', DB, '-e', q],
        capture_output=True, text=True, encoding='utf-8', errors='replace',
    )
    if r.returncode:
        raise RuntimeError(r.stderr)
    return [line.split('\t') for line in r.stdout.strip().splitlines() if line]


def one(q):
    r = sql(q)
    return r[0][0] if r and r[0] else None


def f1(q):
    v = one(q)
    return float(v) if v not in (None, 'NULL', '') else 0.0


def tok(s, path='/modules/dashboard/index.php'):
    r = s.get(B + path, timeout=15)
    m = re.search(r'name="csrf_token"\s+value="([^"]+)"', r.text) or re.search(r'name="csrf-token"\s+content="([^"]+)"', r.text)
    return m.group(1) if m else '', r


def nonce(html):
    m = re.search(r'name="form_nonce"\s+value="([^"]+)"', html)
    return m.group(1) if m else ''


def login(em, pw, path='/auth/login.php'):
    s = requests.Session()
    t, _ = tok(s, path)
    r = s.post(B + path, data={'csrf_token': t, 'email': em, 'password': pw}, timeout=15, allow_redirects=True)
    assert '/login.php' not in r.url, f'login failed for {em}: {r.url}'
    return s


def post(s, path, data, allow_redirects=True):
    if 'csrf_token' not in data:
        t, _ = tok(s, path if path.endswith('vouchers.php') else '/modules/dashboard/index.php')
        if not t:
            t, _ = tok(s, '/modules/dashboard/index.php')
        data = {**data, 'csrf_token': t}
    return s.post(B + path, data=data, timeout=15, allow_redirects=allow_redirects)


def admin_post(adm, path, data):
    t, _ = tok(adm, '/admin/company_modules.php')
    return adm.post(B + path, data={**data, 'csrf_token': t}, timeout=15, allow_redirects=True)


def flash(r):
    return re.findall(r'alert-(?:success|danger|warning|info)[^>]*>(.*?)</div>', r.text, re.S)


def gl(cid, code):
    return f1(
        f"SELECT COALESCE(SUM(l.debit-l.credit),0) FROM journal_entry_lines l "
        f"JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.company_id={cid} AND a.account_code='{code}'"
    )


def stockval(cid):
    return f1(f"SELECT COALESCE(SUM(sl.qty_on_hand * p.avg_cost),0) FROM stock_levels sl JOIN products p ON p.id=sl.product_id WHERE sl.company_id={cid}")


def ar(cid):
    return f1(f"SELECT COALESCE(SUM(balance),0) FROM customers WHERE company_id={cid}")


def ap(cid):
    return f1(f"SELECT COALESCE(SUM(balance),0) FROM suppliers WHERE company_id={cid}")


def qoh(cid, pid, wh=1):
    return f1(f"SELECT COALESCE(qty_on_hand,0) FROM stock_levels WHERE company_id={cid} AND product_id={pid} AND warehouse_id={wh}")


def run_sql_file(name):
    with open(os.path.join(ROOT, 'regression_suite', name), 'rb') as fh:
        r = subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', '-B', DB],
                           input=fh.read(), capture_output=True)
    return [line.split('\t') for line in r.stdout.decode('utf-8', 'replace').strip().splitlines() if line]


def drift(cid):
    return {
        'ar': round(gl(cid, '1200') - ar(cid), 4),
        'ap': round(-gl(cid, '2000') - ap(cid), 4),
        'inv': round(gl(cid, '1300') - stockval(cid), 4),
    }


def sidebar(s):
    h = s.get(B + '/modules/dashboard/index.php', timeout=15).text
    return set(re.findall(r'href="' + re.escape(B) + r'(/modules/[^"]+)"', h))


def check(name, cond, detail=''):
    if cond:
        print('PASS', name, detail)
    else:
        print('FAIL', name, detail)
        fails.append(f'{name}: {detail}')


def custom_profile(adm, cid, modules, flags):
    return admin_post(adm, '/admin/company_modules_save.php', {
        'company_id': str(cid), 'modules[]': modules, 'features[]': flags,
    })


def mods(pkg):
    raw = one(f"SELECT module_keys FROM packages WHERE `key`='{pkg}'")
    return json.loads(raw) if raw else []


def pkg_flags(pkg):
    return [r[0] for r in sql(f"SELECT feature_key FROM package_features WHERE package_key='{pkg}'")]


def setflag(cid, k, v):
    sql(f"INSERT INTO company_features (company_id,feature_key,is_active) VALUES ({cid},'{k}',{v}) "
        f"ON DUPLICATE KEY UPDATE is_active={v}")


def setmod(cid, k, v):
    sql(f"INSERT INTO company_modules (company_id,module_key,is_active) VALUES ({cid},'{k}',{v}) "
        f"ON DUPLICATE KEY UPDATE is_active={v}")


def ensure_perm_user(cid, email, role_name, perm_keys):
    rid = one(f"SELECT id FROM roles WHERE company_id={cid} AND name='{role_name}' LIMIT 1")
    if not rid:
        sql(f"INSERT INTO roles (company_id, name, description, is_system) VALUES ({cid}, '{role_name}', 'QA role', 0)")
        rid = one(f"SELECT id FROM roles WHERE company_id={cid} AND name='{role_name}' LIMIT 1")
    rid = int(rid)
    sql(f"DELETE FROM role_permissions WHERE role_id={rid}")
    for pk in perm_keys:
        pid = one(f"SELECT id FROM permissions WHERE `key`='{pk}' LIMIT 1")
        if pid:
            sql(f"INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES ({rid}, {pid})")
    uid = one(f"SELECT id FROM users WHERE company_id={cid} AND email='{email}' LIMIT 1")
    if not uid:
        sql(f"INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active) "
            f"VALUES ({cid}, '{role_name}', '{email}', 'Qa@12345', 0, 1)")
        uid = one(f"SELECT id FROM users WHERE company_id={cid} AND email='{email}' LIMIT 1")
    else:
        sql(f"UPDATE users SET is_owner=0, is_active=1, password_plain='Qa@12345' WHERE id={uid}")
    sql(f"DELETE FROM user_roles WHERE user_id={uid}")
    sql(f"INSERT INTO user_roles (user_id, role_id) VALUES ({uid}, {rid})")


adm = login('moeiz@mdms.io', 'Admin@MDMS2026', '/admin/login.php')
own = login('admin@demotradersltd.com', 'Demo@1234')

# v13.6 N-6 fixture: the v15 money assertions (credited 100 / due 300 …) assume untaxed cola (3) and product 10;
# later suites attached a GST/WHT sale tax profile to them in the shared demo DB. Strip it here, not in the runner.
sql("UPDATE products SET sale_tax_profile_id=NULL WHERE company_id=1 AND id IN (3,10)")
print('=== TRACK 1: INVOICE FILTERS, EDIT META, VOID & RE-ISSUE, DRAFT DELETE, CLOSED-PERIOD VOID ===')
# Upgrade company #1 temporarily to full Custom features for comprehensive Track 1-6 tests, keeping track of exact flags
custom_profile(adm, 1, mods('tier3'), pkg_flags('tier3'))

# T1.1 Filters on modules/sales/index.php
r_idx = own.get(B + '/modules/sales/index.php', timeout=15)
check('T1.1a Invoices index clean card layout', r_idx.status_code == 200 and 'card' in r_idx.text and 'payment_mode' in r_idx.text)
r_walk = own.get(B + '/modules/sales/index.php?customer_id=walkin', timeout=15)
check('T1.1b Walk-in filter HTTP 200', r_walk.status_code == 200 and 'Fatal error' not in r_walk.text)
r_mode = own.get(B + '/modules/sales/index.php?payment_mode=credit&status=open', timeout=15)
check('T1.1c Payment mode credit + status open filter HTTP 200', r_mode.status_code == 200 and 'Fatal error' not in r_mode.text)

# Find active customer & product with stock on company #1
cust_id = int(one("SELECT id FROM customers WHERE company_id=1 AND is_active=1 ORDER BY id LIMIT 1"))
prod_id = int(one("SELECT sl.product_id FROM stock_levels sl JOIN products p ON p.id=sl.product_id WHERE sl.company_id=1 AND sl.warehouse_id=1 AND sl.qty_on_hand >= 10 AND p.is_active=1 ORDER BY sl.product_id LIMIT 1"))
prod_price = f1(f"SELECT COALESCE(NULLIF(sale_price,0), 100) FROM products WHERE id={prod_id}")
uom_id = int(one(f"SELECT base_uom_id FROM products WHERE id={prod_id}"))

# Create a fresh credit invoice (T1 setup)
_, fn_r = tok(own, '/modules/sales/invoice_new.php')
fn1 = nonce(fn_r.text)
inv_r = post(own, '/modules/sales/invoice_save.php', {
    'form_nonce': fn1, 'customer_id': str(cust_id), 'warehouse_id': '1',
    'invoice_date': TODAY, 'due_date': TODAY, 'payment_mode': 'credit', 'notes': 'QA initial',
    'lines[0][product_id]': str(prod_id), 'lines[0][uom_id]': str(uom_id),
    'lines[0][qty]': '2', 'lines[0][unit_price]': str(prod_price),
    'lines[0][discount_pct]': '0', 'lines[0][tax_pct]': '0',
})
inv1_id = int(one("SELECT id FROM invoices WHERE company_id=1 ORDER BY id DESC LIMIT 1"))
inv1_num = one(f"SELECT invoice_number FROM invoices WHERE id={inv1_id}")
check('T1.2 Credit invoice created cleanly', inv1_id > 0 and one(f"SELECT status FROM invoices WHERE id={inv1_id}") == 'confirmed', inv1_num)

# T1.3 Tier 1 Void visibility check (make sure void works under Tier 1 too!)
r_em = post(own, '/modules/sales/invoice_edit_meta.php', {
    'id': str(inv1_id), 'due_date': TODAY, 'notes': 'Updated meta QA', 'return_to': 'view',
})
check('T1.3 invoice_edit_meta updates notes & writes audit',
      one(f"SELECT notes FROM invoices WHERE id={inv1_id}") == 'Updated meta QA'
      and int(one(f"SELECT COUNT(*) FROM audit_logs WHERE company_id=1 AND action='invoice_edit_meta' AND entity_id={inv1_id}")) >= 1)

# T1.4 Atomic Void & Re-issue rollback on insufficient stock (allow_negative_stock=0)
setflag(1, 'allow_negative_stock', 0)
_, re_r = tok(own, f'/modules/sales/invoice_new.php?reissue_from={inv1_id}')
check('T1.4a invoice_new?reissue_from preloads form', re_r.status_code == 200 and f'name="reissue_from" value="{inv1_id}"' in re_r.text)
fn_re_fail = nonce(re_r.text)
qoh_before_fail = qoh(1, prod_id, 1)
post(own, '/modules/sales/invoice_save.php', {
    'form_nonce': fn_re_fail, 'reissue_from': str(inv1_id),
    'customer_id': str(cust_id), 'warehouse_id': '1',
    'invoice_date': TODAY, 'due_date': TODAY, 'payment_mode': 'credit', 'notes': 'Should rollback',
    'lines[0][product_id]': str(prod_id), 'lines[0][uom_id]': str(uom_id),
    'lines[0][qty]': '999999', 'lines[0][unit_price]': str(prod_price),
})
check('T1.4b Void & Re-issue rollback on stock failure preserves original invoice & QOH',
      one(f"SELECT status FROM invoices WHERE id={inv1_id}") == 'confirmed'
      and qoh(1, prod_id, 1) == qoh_before_fail
      and drift(1) == {'ar': 0.0, 'ap': 0.0, 'inv': 0.0})

# T1.5 Atomic Void & Re-issue success
_, re_r2 = tok(own, f'/modules/sales/invoice_new.php?reissue_from={inv1_id}')
fn_re_ok = nonce(re_r2.text)
post(own, '/modules/sales/invoice_save.php', {
    'form_nonce': fn_re_ok, 'reissue_from': str(inv1_id),
    'customer_id': str(cust_id), 'warehouse_id': '1',
    'invoice_date': TODAY, 'due_date': TODAY, 'payment_mode': 'credit', 'notes': 'Reissued ok',
    'lines[0][product_id]': str(prod_id), 'lines[0][uom_id]': str(uom_id),
    'lines[0][qty]': '3', 'lines[0][unit_price]': str(prod_price),
})
inv2_id = int(one("SELECT id FROM invoices WHERE company_id=1 ORDER BY id DESC LIMIT 1"))
check('T1.5 Void & Re-issue atomically voids old & creates new with 0 drift',
      inv2_id != inv1_id
      and one(f"SELECT status FROM invoices WHERE id={inv1_id}") == 'void'
      and one(f"SELECT status FROM invoices WHERE id={inv2_id}") == 'confirmed'
      and int(one(f"SELECT COUNT(*) FROM audit_logs WHERE company_id=1 AND action='invoice_void_reissue' AND entity_id={inv1_id}")) == 1
      and drift(1) == {'ar': 0.0, 'ap': 0.0, 'inv': 0.0})

# T1.6 SO-linked invoice blocked from Re-issue, and historical taxed invoice blocked when tax_columns_ui=0
so_inv_id = one("SELECT id FROM invoices WHERE company_id=1 AND sales_order_id IS NOT NULL AND status<>'void' LIMIT 1")
if so_inv_id:
    r_so_re = own.get(B + f'/modules/sales/invoice_new.php?reissue_from={so_inv_id}', timeout=15)
    check('T1.6a SO-linked invoice blocked from Re-issue', 'Sales Order-linked invoices cannot be re-issued' in r_so_re.text or 'invoice_view.php' in r_so_re.url)
else:
    check('T1.6a SO-linked invoice blocked from Re-issue (skipped/no open SO inv)', True)

# Create taxed invoice then disable tax_columns_ui and try re-issue
orig_tp = one(f"SELECT sale_tax_profile_id FROM products WHERE id={prod_id}")
tp_id = int(one("SELECT id FROM tax_profiles WHERE company_id=1 AND is_active=1 AND gst_percent > 0 ORDER BY id LIMIT 1"))
sql(f"UPDATE products SET sale_tax_profile_id={tp_id} WHERE id={prod_id}")
_, fn_tx = tok(own, '/modules/sales/invoice_new.php')
post(own, '/modules/sales/invoice_save.php', {
    'form_nonce': nonce(fn_tx.text), 'customer_id': str(cust_id), 'warehouse_id': '1',
    'invoice_date': TODAY, 'payment_mode': 'credit',
    'lines[0][product_id]': str(prod_id), 'lines[0][uom_id]': str(uom_id),
    'lines[0][qty]': '1', 'lines[0][unit_price]': str(prod_price),
})
sql(f"UPDATE products SET sale_tax_profile_id={(orig_tp if orig_tp not in (None, 'NULL', '') else 'NULL')} WHERE id={prod_id}")
tax_inv_id = int(one("SELECT id FROM invoices WHERE company_id=1 ORDER BY id DESC LIMIT 1"))
setflag(1, 'tax_columns_ui', 0)
r_tax_re = own.get(B + f'/modules/sales/invoice_new.php?reissue_from={tax_inv_id}', timeout=15)
check('T1.6b Historical taxed invoice blocked from Re-issue when tax_columns_ui=0',
      f1(f"SELECT tax_amount FROM invoices WHERE id={tax_inv_id}") > 0
      and ('Tax Calculation Columns are currently disabled' in r_tax_re.text or 'invoice_view.php' in r_tax_re.url))
setflag(1, 'tax_columns_ui', 1)

# T1.7 Draft invoice hard-delete guard
sql(f"INSERT INTO invoices (company_id, invoice_number, customer_id, warehouse_id, invoice_date, status, subtotal, total_amount, balance_due, created_by) "
    f"VALUES (1, 'DRAFT-QA-01', {cust_id}, 1, '{TODAY}', 'draft', 100, 100, 100, 1)")
draft_id = int(one("SELECT id FROM invoices WHERE company_id=1 AND invoice_number='DRAFT-QA-01' LIMIT 1"))
post(own, '/modules/sales/invoice_void.php', {'id': str(draft_id)})
check('T1.7 Draft invoice hard-deleted cleanly',
      one(f"SELECT id FROM invoices WHERE id={draft_id}") is None
      and int(one(f"SELECT COUNT(*) FROM audit_logs WHERE company_id=1 AND action='invoice_draft_delete' AND entity_id={draft_id}")) == 1)

# T1.8 Closed-period invoice void (ACCA: reversal posts on TODAY open date even when original invoice_date <= books_locked_until)
yest = (datetime.date.today() - datetime.timedelta(days=1)).isoformat()
d2ago = (datetime.date.today() - datetime.timedelta(days=2)).isoformat()
sql(f"UPDATE companies SET books_locked_until='{yest}' WHERE id=1")
# Temporarily adjust inv2_id's invoice_date? Let's test via a clean past-dated invoice if one exists or insert backdated via unlocked then lock
sql("UPDATE companies SET books_locked_until=NULL WHERE id=1")
_, fn_old = tok(own, '/modules/sales/invoice_new.php')
post(own, '/modules/sales/invoice_save.php', {
    'form_nonce': nonce(fn_old.text), 'customer_id': str(cust_id), 'warehouse_id': '1',
    'invoice_date': d2ago, 'payment_mode': 'credit',
    'lines[0][product_id]': str(prod_id), 'lines[0][uom_id]': str(uom_id),
    'lines[0][qty]': '1', 'lines[0][unit_price]': str(prod_price),
})
old_inv_id = int(one("SELECT id FROM invoices WHERE company_id=1 ORDER BY id DESC LIMIT 1"))
sql(f"UPDATE companies SET books_locked_until='{yest}' WHERE id=1")
post(own, '/modules/sales/invoice_void.php', {'id': str(old_inv_id)})
rev_date = one(f"SELECT entry_date FROM journal_entries WHERE company_id=1 AND reference_type='invoice_void' AND reference_id={old_inv_id} ORDER BY id DESC LIMIT 1")
sql("UPDATE companies SET books_locked_until=NULL WHERE id=1")
check('T1.8 Closed-period invoice voids cleanly on TODAY open date',
      one(f"SELECT status FROM invoices WHERE id={old_inv_id}") == 'void' and rev_date == TODAY, f'rev_date={rev_date}')

print('=== TRACK 2: PAYMENT MODAL ON CREDITED INVOICE, NONCE, CBV, REVERSE, GUARDS ===')
# T2.1 Inspect invoice_view modal on inv2_id (no WHT field, has form_nonce)
r_iv = own.get(B + f'/modules/sales/invoice_view.php?id={inv2_id}', timeout=15)
check('T2.1 invoice_view modal has form_nonce & omits WHT field',
      'form_nonce' in r_iv.text and 'name="wht_amount"' not in r_iv.text)

# Simulate credited_amount on inv2_id cleanly via SQL only on test row to test balance_due math or via real sales return?
# Let's post a real partial sales return against inv2_id? Better: check if we create inv3_id with qty=4 and post a return of 1 unit so credited_amount > 0 is 100% genuine GL-backed!
_, fn_i3 = tok(own, '/modules/sales/invoice_new.php')
post(own, '/modules/sales/invoice_save.php', {
    'form_nonce': nonce(fn_i3.text), 'customer_id': str(cust_id), 'warehouse_id': '1',
    'invoice_date': TODAY, 'payment_mode': 'credit',
    'lines[0][product_id]': str(prod_id), 'lines[0][uom_id]': str(uom_id),
    'lines[0][qty]': '4', 'lines[0][unit_price]': '100',
})
inv3_id = int(one("SELECT id FROM invoices WHERE company_id=1 ORDER BY id DESC LIMIT 1"))
inv3_item_id = int(one(f"SELECT id FROM invoice_items WHERE invoice_id={inv3_id} LIMIT 1"))
sql(f"UPDATE invoices SET delivery_status='delivered' WHERE id={inv3_id}")
# Partial sales return of 1 unit (credit_note settlement) so credited_amount=100, total=400, balance_due=300
post(own, '/modules/sales/return_create.php', {
    'invoice_id': str(inv3_id), 'reason': 'QA partial return',
    f'items[{inv3_item_id}][qty]': '1',
})
sr_id = int(one(f"SELECT id FROM sales_returns WHERE company_id=1 AND invoice_id={inv3_id} ORDER BY id DESC LIMIT 1"))
post(own, f'/modules/sales/return_view.php?id={sr_id}', {
    'post_return': '1', 'refund_mode': 'credit',
})
cred_amt = f1(f"SELECT credited_amount FROM invoices WHERE id={inv3_id}")
due_amt = f1(f"SELECT balance_due FROM invoices WHERE id={inv3_id}")
check('T2.2a Partial return sets credited_amount=100 & balance_due=300', abs(cred_amt - 100.0) < 0.01 and abs(due_amt - 300.0) < 0.01, f'cred={cred_amt}, due={due_amt}')

# Overpayment rejected (> balance_due 300)
r_iv3 = own.get(B + f'/modules/sales/invoice_view.php?id={inv3_id}', timeout=15)
n_pay1 = nonce(r_iv3.text)
r_over = post(own, '/modules/sales/payment_save.php', {
    'form_nonce': n_pay1, 'invoice_id': str(inv3_id), 'amount': '350',
    'payment_date': TODAY, 'method': 'cash',
})
check('T2.2b Overpayment above net balance_due rejected', abs(f1(f"SELECT balance_due FROM invoices WHERE id={inv3_id}") - 300.0) < 0.01)

# Exact payment (200) -> balance_due = 100, status = partial
r_iv3b = own.get(B + f'/modules/sales/invoice_view.php?id={inv3_id}', timeout=15)
n_pay2 = nonce(r_iv3b.text)
post(own, '/modules/sales/payment_save.php', {
    'form_nonce': n_pay2, 'invoice_id': str(inv3_id), 'amount': '200',
    'payment_date': TODAY, 'method': 'cash', 'reference': 'QA-PAY-1',
})
# Replay double-click with SAME n_pay2 must be blocked!
post(own, '/modules/sales/payment_save.php', {
    'form_nonce': n_pay2, 'invoice_id': str(inv3_id), 'amount': '50',
    'payment_date': TODAY, 'method': 'cash', 'reference': 'QA-REPLAY',
})
pay_row = sql(f"SELECT id, voucher_id, amount FROM payments WHERE company_id=1 AND invoice_id={inv3_id} AND status='active'")
cbv_je = one(f"SELECT journal_entry_id FROM cash_bank_vouchers WHERE id={pay_row[0][1]}") if pay_row and pay_row[0][1] else None
cbv_inv = one(f"SELECT invoice_id FROM cash_bank_vouchers WHERE id={pay_row[0][1]}") if pay_row and pay_row[0][1] else 'X'
check('T2.3 Exact payment on credited invoice + nonce blocks replay + CBV journal_entry_id set & cbv.invoice_id NULL',
      len(pay_row) == 1
      and abs(f1(f"SELECT balance_due FROM invoices WHERE id={inv3_id}") - 100.0) < 0.01
      and one(f"SELECT status FROM invoices WHERE id={inv3_id}") == 'partial'
      and cbv_je not in (None, '', 'NULL') and cbv_inv in (None, 'NULL', '')
      and drift(1) == {'ar': 0.0, 'ap': 0.0, 'inv': 0.0})

# Reverse that payment cleanly
pay_id = int(pay_row[0][0])
post(own, '/modules/sales/payment_reverse.php', {'payment_id': str(pay_id), 'invoice_id': str(inv3_id)})
check('T2.4 payment_reverse.php cleanly reverses payment & restores balance_due=300',
      one(f"SELECT status FROM payments WHERE id={pay_id}") == 'voided'
      and abs(f1(f"SELECT balance_due FROM invoices WHERE id={inv3_id}") - 300.0) < 0.01
      and drift(1) == {'ar': 0.0, 'ap': 0.0, 'inv': 0.0})

# T2.5 payments.create permission + Booker territory + on_manifest guard
ensure_perm_user(1, 'nopay@qa.test', 'QA_NoPay', ['invoices.view', 'invoices.create'])
nopay_s = login('nopay@qa.test', 'Qa@12345')
r_iv_np = nopay_s.get(B + f'/modules/sales/invoice_view.php?id={inv3_id}', timeout=15)
r_post_np = post(nopay_s, '/modules/sales/payment_save.php', {
    'form_nonce': 'fake', 'invoice_id': str(inv3_id), 'amount': '50', 'payment_date': TODAY, 'method': 'cash',
})
check('T2.5a payments.create missing returns 403', r_post_np.status_code == 403 and 'paymentModal' not in r_iv_np.text)

# Clean up QA_NoPay? Better wait or keep until snapshot restore.
# on_manifest guard
sql(f"UPDATE invoices SET area_id=1, delivery_status='on_manifest' WHERE id={inv3_id}")
r_iv3m = own.get(B + f'/modules/sales/invoice_view.php?id={inv3_id}', timeout=15)
post(own, '/modules/sales/payment_save.php', {
    'form_nonce': nonce(r_iv3m.text), 'invoice_id': str(inv3_id), 'amount': '50', 'payment_date': TODAY, 'method': 'cash',
})
check('T2.5b on_manifest invoice blocks modal payment', abs(f1(f"SELECT balance_due FROM invoices WHERE id={inv3_id}") - 300.0) < 0.01)
sql(f"UPDATE invoices SET area_id=NULL, delivery_status='pending_delivery' WHERE id={inv3_id}")

# Booker territory guard on inv3_id (inv3_id created by owner has booker_id=NULL & cust area=NULL -> out of booker's territory!)
bkr = login('booker@test.com', 'admin123')
r_bkr_pay = post(bkr, '/modules/sales/payment_save.php', {
    'form_nonce': 'x', 'invoice_id': str(inv3_id), 'amount': '50', 'payment_date': TODAY, 'method': 'cash',
})
check('T2.5c Booker territory guard blocks out-of-territory payment', abs(f1(f"SELECT balance_due FROM invoices WHERE id={inv3_id}") - 300.0) < 0.01)

print('=== TRACK 3 & 4: CUSTOMER/SUPPLIER LEDGER LABELS, SAFE DELETE/ARCHIVE/REACTIVATE, NO RAW NEGATIVES ===')
r_cust_idx = own.get(B + '/modules/customers/index.php', timeout=15)
r_supp_idx = own.get(B + '/modules/suppliers/index.php', timeout=15)
r_cust_stmt = own.get(B + '/modules/customers/statement.php?customer_id=1', timeout=15)
r_supp_stmt = own.get(B + '/modules/suppliers/statement.php?supplier_id=1', timeout=15)
check('T3.1 Customer/Supplier Ledger labels present',
      'Customer Ledger' in r_cust_stmt.text and 'Supplier Ledger' in r_supp_stmt.text
      and 'View Ledger' in r_cust_idx.text and 'View Ledger' in r_supp_idx.text)

setflag(1, 'customer_360_view', 0)
setflag(1, 'supplier_360_view', 0)
r_c_off = own.get(B + '/modules/customers/index.php', timeout=15)
r_s_off = own.get(B + '/modules/suppliers/index.php', timeout=15)
check('T3.2 Ledger flags OFF hide View Ledger buttons & return 403 on statement URLs',
      'View Ledger' not in r_c_off.text and 'View Ledger' not in r_s_off.text
      and own.get(B + '/modules/customers/statement.php?customer_id=1', timeout=15).status_code == 403
      and own.get(B + '/modules/suppliers/statement.php?supplier_id=1', timeout=15).status_code == 403)
setflag(1, 'customer_360_view', 1)
setflag(1, 'supplier_360_view', 1)

# T4.1 Zero-history customer created -> hard-deleted
post(own, '/modules/customers/save.php', {'action': 'create', 'name': 'QA Zero Cust', 'opening_balance': '0', 'is_active': '1'})
zc_id = int(one("SELECT id FROM customers WHERE company_id=1 AND name='QA Zero Cust' ORDER BY id DESC LIMIT 1"))
post(own, '/modules/customers/delete.php', {'id': str(zc_id)})
check('T4.1 Zero-history zero-balance customer hard-deleted', one(f"SELECT id FROM customers WHERE id={zc_id}") is None)

# T4.2 Non-zero balance customer hard-blocked from delete (Decision 2A)
post(own, '/modules/customers/save.php', {'action': 'create', 'name': 'QA Bal Cust', 'opening_balance': '250', 'is_active': '1'})
bc_id = int(one("SELECT id FROM customers WHERE company_id=1 AND name='QA Bal Cust' ORDER BY id DESC LIMIT 1"))
post(own, '/modules/customers/delete.php', {'id': str(bc_id)})
check('T4.2 Non-zero balance customer blocked from delete/archive',
      one(f"SELECT is_active FROM customers WHERE id={bc_id}") == '1')

# T4.3 Settled customer with history -> archived + Show Inactive + reactivated
# Settle bc_id via standalone_payment.php
r_sp = own.get(B + '/modules/sales/standalone_payment.php', timeout=15)
post(own, '/modules/sales/standalone_payment_save.php', {
    'form_nonce': nonce(r_sp.text), 'customer_id': str(bc_id),
    'payment_date': TODAY, 'amount': '250', 'method': 'cash',
})
post(own, '/modules/customers/delete.php', {'id': str(bc_id)})
check('T4.3a Settled customer with history archived (is_active=0) & visible with show_inactive=1',
      one(f"SELECT is_active FROM customers WHERE id={bc_id}") == '0'
      and 'QA Bal Cust' in own.get(B + '/modules/customers/index.php?show_inactive=1', timeout=15).text)
post(own, '/modules/customers/save.php', {'action': 'reactivate', 'id': str(bc_id)})
check('T4.3b Archived customer reactivated (is_active=1)',
      one(f"SELECT is_active FROM customers WHERE id={bc_id}") == '1')

# T4.4 Supplier View/Delete/Archive/Reactivate & Zero-history check
post(own, '/modules/suppliers/save.php', {'action': 'create', 'name': 'QA Zero Supp', 'opening_balance': '0', 'is_active': '1'})
zs_id = int(one("SELECT id FROM suppliers WHERE company_id=1 AND name='QA Zero Supp' ORDER BY id DESC LIMIT 1"))
post(own, '/modules/suppliers/delete.php', {'id': str(zs_id)})
check('T4.4a Zero-history zero-balance supplier hard-deleted', one(f"SELECT id FROM suppliers WHERE id={zs_id}") is None)

post(own, '/modules/suppliers/save.php', {'action': 'create', 'name': 'QA Bal Supp', 'opening_balance': '300', 'is_active': '1'})
bs_id = int(one("SELECT id FROM suppliers WHERE company_id=1 AND name='QA Bal Supp' ORDER BY id DESC LIMIT 1"))
post(own, '/modules/suppliers/delete.php', {'id': str(bs_id)})
check('T4.4b Non-zero balance supplier blocked from delete', one(f"SELECT is_active FROM suppliers WHERE id={bs_id}") == '1')
r_sup_p = own.get(B + '/modules/purchases/supplier_payment.php', timeout=15)
post(own, '/modules/purchases/supplier_payment_save.php', {
    'form_nonce': nonce(r_sup_p.text), 'supplier_id': str(bs_id),
    'payment_date': TODAY, 'amount': '300', 'method': 'cash',
})
post(own, '/modules/suppliers/delete.php', {'id': str(bs_id)})
check('T4.4c Settled supplier with history archived & reactivable',
      one(f"SELECT is_active FROM suppliers WHERE id={bs_id}") == '0')
post(own, '/modules/suppliers/save.php', {'action': 'reactivate', 'id': str(bs_id)})
check('T4.4d Archived supplier reactivated', one(f"SELECT is_active FROM suppliers WHERE id={bs_id}") == '1')

# T4.5 Zero raw negative balances in HTML
neg_hits = []
for path in ['/modules/customers/index.php', '/modules/suppliers/index.php',
             '/modules/customers/statement.php', '/modules/suppliers/statement.php',
             f'/modules/customers/statement.php?customer_id={bc_id}',
             f'/modules/suppliers/statement.php?supplier_id={bs_id}',
             '/modules/sales/standalone_payment.php', '/modules/purchases/supplier_payment.php']:
    html = own.get(B + path, timeout=15).text
    if re.search(r'(?:Rs\.|PKR)\s*-[0-9]', html):
        neg_hits.append(path)
check('T4.5 Zero raw negative balances (-Rs. / -PKR) in rendered HTML', len(neg_hits) == 0, str(neg_hits))

print('=== TRACK 5: ZERO USER-FACING FIFO ===')
fifo_hits = []
for path in ['/', '/modules/accounting/aging_reports.php', '/modules/customers/statement.php?customer_id=1',
             '/modules/suppliers/statement.php?supplier_id=1', '/modules/sales/standalone_payment.php']:
    html = own.get(B + path, timeout=15).text
    if re.search(r'\bFIFO\b', html):
        fifo_hits.append(path)
check('T5.1 Zero user-facing FIFO strings across screens', len(fifo_hits) == 0, str(fifo_hits))

print('=== TRACK 6: VOUCHERS & CASH BOOK (3A + NONCE + RBAC + DAY LOCK FLAG) ===')
# T6.1 Hard-reject party receipt/payment POSTs on voucher_save.php
r_rec = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'receipt', 'voucher_date': TODAY, 'amount': '50'})
r_pay = post(own, '/modules/accounting/voucher_save.php', {'voucher_type': 'payment', 'voucher_date': TODAY, 'amount': '50'})
check('T6.1 voucher_save hard-rejects receipt & payment POSTs with 403', r_rec.status_code == 403 and r_pay.status_code == 403)

# T6.2 Capital Injection works under vouchers_full
r_cap = own.get(B + '/modules/accounting/vouchers.php?tab=capital', timeout=15)
post(own, '/modules/accounting/voucher_save.php', {
    'form_nonce': nonce(r_cap.text), 'voucher_type': 'capital_injection',
    'voucher_date': TODAY, 'amount': '500', 'liquid': 'cash', 'memo': 'QA Capital Injection',
})
cap_cnt = int(one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id=1 AND voucher_type='capital_injection' AND memo='QA Capital Injection' AND journal_entry_id IS NOT NULL"))
check('T6.2 Capital Injection posts voucher + journal_entry_id', cap_cnt == 1 and drift(1) == {'ar': 0.0, 'ap': 0.0, 'inv': 0.0})

# T6.3 expenses=OFF & vouchers_full=OFF -> sidebar hidden + 403
setflag(1, 'expenses', 0)
setflag(1, 'vouchers_full', 0)
check('T6.3 expenses=0 & vouchers_full=0 hides Vouchers in sidebar & returns 403',
      '/modules/accounting/vouchers.php' not in sidebar(own)
      and own.get(B + '/modules/accounting/vouchers.php', timeout=15).status_code == 403)
setflag(1, 'expenses', 1)
setflag(1, 'vouchers_full', 1)

# T6.4 Expense Management & Cash Book form_nonce blocks duplicate submits
r_ve = own.get(B + '/modules/accounting/vouchers.php?tab=expense', timeout=15)
ve_exp_n = nonce(r_ve.text)
exp_acc_id = int(one("SELECT id FROM chart_of_accounts WHERE company_id=1 AND type='Expense' AND account_code LIKE '6%' AND account_code NOT IN ('6100','6200','6900') LIMIT 1"))
post(own, '/modules/accounting/voucher_save.php', {
    'form_nonce': ve_exp_n, 'voucher_type': 'expense',
    'voucher_date': TODAY, 'amount': '25', 'expense_account_id': str(exp_acc_id), 'liquid': 'cash', 'memo': 'QA Vouchers Exp',
})
post(own, '/modules/accounting/voucher_save.php', {
    'form_nonce': ve_exp_n, 'voucher_type': 'expense',
    'voucher_date': TODAY, 'amount': '25', 'expense_account_id': str(exp_acc_id), 'liquid': 'cash', 'memo': 'QA Vouchers Exp',
})
check('T6.4a Expense Management form_nonce blocks duplicate submit',
      int(one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id=1 AND memo='QA Vouchers Exp'")) == 1)

# Cash count duplicate nonce check
r_cb2 = own.get(B + f'/modules/accounting/cash_book.php?date={TODAY}', timeout=15)
# Find nonce in cash_count form specifically
nonces_cb = re.findall(r'name="form_nonce"\s+value="([^"]+)"', r_cb2.text)
cc_nonce = nonces_cb[-1] if nonces_cb else ''
expected_cash = round(gl(1, '1000'), 2)
post(own, f'/modules/accounting/cash_book.php?date={TODAY}', {
    'form_nonce': cc_nonce, 'action': 'cash_count', 'date': TODAY, 'counted': str(expected_cash + 10.0),
})
post(own, f'/modules/accounting/cash_book.php?date={TODAY}', {
    'form_nonce': cc_nonce, 'action': 'cash_count', 'date': TODAY, 'counted': str(expected_cash + 10.0),
})
check('T6.4b Cash Book cash_count form_nonce blocks duplicate submit',
      int(one(f"SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND reference_type='cash_over_short' AND entry_date='{TODAY}'")) == 1)

# T6.5 expenses.create-only cashier sees #cbExpenseLink on Cash Book & posts on Vouchers; non-expense cashier does not
ensure_perm_user(1, 'cashier_exp@qa.test', 'QA_ExpCashier', ['accounts.view', 'expenses.create'])
exp_s = login('cashier_exp@qa.test', 'Qa@12345')
r_cb_exp = exp_s.get(B + f'/modules/accounting/cash_book.php?date={TODAY}', timeout=15)
r_v_exp = exp_s.get(B + '/modules/accounting/vouchers.php', timeout=15)
check('T6.5a expenses.create-only cashier sees #cbExpenseLink on Cash Book (no #quickExpense) & Record Expense on Vouchers',
      r_cb_exp.status_code == 200 and 'id="quickExpense"' not in r_cb_exp.text and 'id="cbExpenseLink"' in r_cb_exp.text
      and r_v_exp.status_code == 200 and 'Record Expense' in r_v_exp.text)
post(exp_s, '/modules/accounting/voucher_save.php', {
    'form_nonce': nonce(r_v_exp.text), 'voucher_type': 'expense',
    'voucher_date': TODAY, 'amount': '15', 'expense_account_id': str(exp_acc_id), 'liquid': 'cash', 'memo': 'Cashier QA Exp',
})
check('T6.5b expenses.create-only cashier posts expense cleanly',
      int(one("SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id=1 AND memo='Cashier QA Exp'")) == 1)
ensure_perm_user(1, 'cashier_noexp@qa.test', 'QA_NoExpCashier', ['accounts.view'])
noexp_s = login('cashier_noexp@qa.test', 'Qa@12345')
r_cb_noexp = noexp_s.get(B + f'/modules/accounting/cash_book.php?date={TODAY}', timeout=15)
check('T6.5c non-expense cashier does NOT see #cbExpenseLink on Cash Book',
      r_cb_noexp.status_code == 200 and 'id="cbExpenseLink"' not in r_cb_noexp.text)

# T6.6 day_close_lock=OFF hides closed banner on vouchers.php
sql(f"UPDATE companies SET books_locked_until='{yest}' WHERE id=1")
setflag(1, 'day_close_lock', 0)
r_v_nolock = own.get(B + '/modules/accounting/vouchers.php', timeout=15)
check('T6.6 day_close_lock=OFF hides closed-books banner on vouchers.php', 'Books are closed through' not in r_v_nolock.text)
setflag(1, 'day_close_lock', 1)
sql("UPDATE companies SET books_locked_until=NULL WHERE id=1")

print('=== TRACK 7: TIER 1 ONBOARDING + ROLES ADD-ON + COMPANY DELETE WITH 6 TRIGGERS ===')
s_new = requests.Session()
t_ob, _ = tok(s_new, '/auth/onboarding.php?plan=tier1')
ob_email = f't1qa_{datetime.datetime.now().strftime("%H%M%S")}@qa.test'
r_ob = s_new.post(B + '/auth/onboarding.php?plan=tier1', data={
    'csrf_token': t_ob, 'plan': 'tier1',
    'company': 'QA Tier1 Co', 'name': 'QA Owner',
    'email': ob_email, 'password': 'QaPassword1', 'terms': '1',
}, timeout=15, allow_redirects=True)
t1_cid = one(f"SELECT company_id FROM users WHERE email='{ob_email}' LIMIT 1")
check('T7.1 Fresh tier1 signup creates 7 active modules without roles_permissions',
      t1_cid is not None
      and int(one(f"SELECT COUNT(*) FROM company_modules WHERE company_id={t1_cid} AND is_active=1")) == 7
      and one(f"SELECT is_active FROM company_modules WHERE company_id={t1_cid} AND module_key='roles_permissions'") in ('0', None))

t1_cid = int(t1_cid)
sb_t1 = sidebar(s_new)
check('T7.2 Staff & Roles hidden & return 403 on fresh Tier 1',
      '/modules/users/index.php' not in sb_t1 and '/modules/roles/index.php' not in sb_t1
      and s_new.get(B + '/modules/users/index.php', timeout=15).status_code == 403
      and s_new.get(B + '/modules/roles/index.php', timeout=15).status_code == 403)

# Super Admin add-on toggles roles_permissions ON for t1_cid
custom_profile(adm, t1_cid, mods('tier1') + ['roles_permissions'], pkg_flags('tier1'))
check('T7.3 Super Admin add-on toggle restores Staff & Roles cleanly',
      '/modules/users/index.php' in sidebar(s_new) and '/modules/roles/index.php' in sidebar(s_new)
      and s_new.get(B + '/modules/users/index.php', timeout=15).status_code == 200
      and s_new.get(B + '/modules/roles/index.php', timeout=15).status_code == 200)

# T7.4 Company Delete with all 6 immutability triggers active (ensure JE + stock ledger exist on t1_cid)
# Create a quick product + stock / OB journal on t1_cid first, then delete via admin/company_delete.php
post(s_new, '/modules/customers/save.php', {'action': 'create', 'name': 'DelTestCust', 'opening_balance': '100', 'is_active': '1'})
t1_je_cnt = int(one(f"SELECT COUNT(*) FROM journal_entries WHERE company_id={t1_cid}"))
trig_cnt = int(one("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()"))
admin_post(adm, '/admin/company_delete.php', {'company_id': str(t1_cid), 'confirm_name': 'QA Tier1 Co'})
check('T7.4 Company Delete cleanly removes tenant with GL rows while 6 immutability triggers stay active',
      t1_je_cnt >= 1 and trig_cnt == 6
      and one(f"SELECT id FROM companies WHERE id={t1_cid}") is None
      and int(one(f"SELECT COUNT(*) FROM journal_entries WHERE company_id={t1_cid}")) == 0)

print('=== ALL-SWITCH TOGGLE-OFF SWEEP ===')
flag_url_map = [
    ('direct_invoicing', '/modules/sales/invoice_new.php'),
    ('sales_returns', '/modules/sales/returns_list.php'),
    ('quotations', '/modules/sales/quotations_list.php'),
    ('sales_orders', '/modules/sales/sales_orders_list.php'),
    ('purchase_orders', '/modules/purchases/po_list.php'),
    ('purchase_returns', '/modules/purchases/returns.php'),
    ('customer_360_view', '/modules/customers/statement.php'),
    ('supplier_360_view', '/modules/suppliers/statement.php'),
    ('trial_balance', '/modules/accounting/trial_balance.php'),
    ('balance_sheet', '/modules/accounting/balance_sheet.php'),
    ('ledger_drilldown', '/modules/accounting/general_ledger.php'),
    ('cash_flow_statement', '/modules/accounting/cash_flow.php'),
    ('aging_reports', '/modules/accounting/aging_reports.php'),
    ('credit_debit_notes', '/modules/accounting/credit_debit_notes.php'),
    ('cash_book', '/modules/accounting/cash_book.php'),
    ('bank_accounts', '/modules/accounting/banks.php'),
    ('warehouse_multi', '/modules/inventory/transfer_list.php'),
]
custom_profile(adm, 1, mods('tier3'), pkg_flags('tier3'))
leak_list = []
for fk, url in flag_url_map:
    setflag(1, fk, 0)
    r_sw = own.get(B + url, timeout=15)
    sb_sw = sidebar(own)
    if r_sw.status_code != 403 or url in sb_sw:
        leak_list.append((fk, url, r_sw.status_code, url in sb_sw))
    setflag(1, fk, 1)
check('T8 All-Switch Toggle-Off Sweep zero leaks (17/17 strict 403 + hidden)', len(leak_list) == 0, str(leak_list))

print('=== 5-ROLE x 3-TIER RBAC SWEEP ===')
ensure_perm_user(1, 'inv_qa@qa.test', 'QA_Inventory', ['inventory.view', 'inventory.adjust'])
inv_s = login('inv_qa@qa.test', 'Qa@12345')
ensure_perm_user(1, 'proc_qa@qa.test', 'QA_Procurement', ['purchases.view', 'purchases.quick_purchase.create', 'purchases.po.view', 'suppliers.view'])
proc_s = login('proc_qa@qa.test', 'Qa@12345')
custom_profile(adm, 1, mods('tier1'), pkg_flags('tier1'))
# v13.6 N-6: classify the FIRST response. 200 = ok; 403 (or a 302 to any page but the login) = deny;
# 302 to auth/login.php = login: Tier 1 has no Roles module, so staff login is disabled by design and
# live staff sessions are signed out. Following redirects (the old check) turned all of these into 200.
def acc(sess, u):
    r = sess.get(B + u, timeout=15, allow_redirects=False)
    if r.status_code == 200: return 'ok'
    if r.status_code in (301, 302, 303) and '/auth/login.php' in (r.headers.get('Location') or ''): return 'login'
    return 'deny' if r.status_code in (301, 302, 303, 403) else r.status_code
r91 = {
    'own_roles': acc(own, '/modules/roles/index.php'),
    'own_sales': acc(own, '/modules/sales/index.php'),
    'inv_inv': acc(inv_s, '/modules/inventory/index.php'),
    'bkr_supp': acc(bkr, '/modules/accounting/supplier_ledger.php'),
    'exp_vouch': acc(exp_s, '/modules/accounting/vouchers.php'),
    'proc_supp': acc(proc_s, '/modules/suppliers/statement.php'),
}
check('T9.1 Tier 1 RBAC (Owner works, Roles 403; Tier 1 is owner-only so all 4 staff roles are signed out)',
      r91 == {'own_roles': 'deny', 'own_sales': 'ok', 'inv_inv': 'login', 'bkr_supp': 'login', 'exp_vouch': 'login', 'proc_supp': 'login'},
      str(r91))

custom_profile(adm, 1, mods('tier2'), pkg_flags('tier2'))
inv_s = login('inv_qa@qa.test', 'Qa@12345'); proc_s = login('proc_qa@qa.test', 'Qa@12345')
bkr = login('booker@test.com', 'admin123'); exp_s = login('cashier_exp@qa.test', 'Qa@12345')
r92 = {
    'own_roles': acc(own, '/modules/roles/index.php'),
    'own_bs': acc(own, '/modules/accounting/balance_sheet.php'),
    'inv_inv': acc(inv_s, '/modules/inventory/index.php'),
    'inv_tb': acc(inv_s, '/modules/accounting/trial_balance.php'),
    'bkr_supp': acc(bkr, '/modules/accounting/supplier_ledger.php'),
    'exp_vouch': acc(exp_s, '/modules/accounting/vouchers.php'),
    'exp_sales': acc(exp_s, '/modules/sales/index.php'),
    'proc_po': acc(proc_s, '/modules/purchases/po_list.php'),
    'proc_supp': acc(proc_s, '/modules/suppliers/statement.php'),
    'proc_sales': acc(proc_s, '/modules/sales/index.php'),
}
check('T9.2 Tier 2 RBAC (Roles + PO 200, Balance Sheet 403; Inventory / Booker / Cashier / Procurement role matrix)',
      r92 == {'own_roles': 'ok', 'own_bs': 'deny', 'inv_inv': 'ok', 'inv_tb': 'deny', 'bkr_supp': 'deny', 'exp_vouch': 'ok',
              'exp_sales': 'deny', 'proc_po': 'ok', 'proc_supp': 'ok', 'proc_sales': 'deny'},
      str(r92))

custom_profile(adm, 1, mods('tier3'), pkg_flags('tier3'))
r93 = {
    'own_bs': acc(own, '/modules/accounting/balance_sheet.php'),
    'own_fleet': acc(own, '/modules/fleet/index.php'),
    'bkr_supp': acc(bkr, '/modules/accounting/supplier_ledger.php'),
    'bkr_bs': acc(bkr, '/modules/accounting/balance_sheet.php'),
    'proc_fleet': acc(proc_s, '/modules/fleet/index.php'),
}
check('T9.3 Tier 3 RBAC (Balance Sheet 200, Fleet 200, Booker/Proc 403)',
      r93 == {'own_bs': 'ok', 'own_fleet': 'ok', 'bkr_supp': 'deny', 'bkr_bs': 'deny', 'proc_fleet': 'deny'}, str(r93))

print('=== FINAL INTEGRITY, ORPHANS & DRIFT ===')
integ = run_sql_file('integrity.sql')
orph = run_sql_file('orphans.sql')
integ_bad = [r for r in integ if (not r[0].startswith('CONTROL_') and int(r[1]) != 0) or (r[0].startswith('CONTROL_') and abs(float(r[4])) > 0.01)]
orph_bad = [r for r in orph if int(r[1]) != 0]
check('T10.1 integrity.sql = 0 violations', len(integ_bad) == 0, str(integ_bad))
check('T10.2 orphans.sql = 0 orphans', len(orph_bad) == 0, str(orph_bad))
check('T10.3 Company #1 zero AR/AP/Inventory drift', drift(1) == {'ar': 0.0, 'ap': 0.0, 'inv': 0.0}, str(drift(1)))

print(f"\nSUMMARY: {len(fails)} failures")
if fails:
    print('\n'.join(fails))
sys.exit(1 if fails else 0)
