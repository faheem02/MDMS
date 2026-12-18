#!/usr/bin/env python3
"""v13 UI / layout / form-mismatch audit (extends v12) (headless Chrome via Playwright).
For each page × flag profile (Tier-1 flags OFF / Tier-2+Custom flags ON) × theme (day/night) × viewport
(1366 / 390): checks line-table <th> vs <td> parity (incl. after the JS "Add line"), duplicate DOM ids,
<label for> targets, PHP warnings, JS console errors, page-level horizontal overflow, and low-contrast
text on new v12 controls. Writes regression_suite/ui_audit_results.json."""
import os, json, subprocess, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
B = os.environ.get('MDMS_BASE_URL', 'http://localhost/MDMS')
DB = os.environ.get('MDMS_DB_NAME', 'mdms_db')
MYSQL = os.environ.get('MYSQL_BIN', r'C:\xampp\mysql\bin\mysql.exe' if os.name == 'nt' else 'mysql')
PAGES = [
    ('Quotation', '/modules/sales/quotation_new.php', '#lineTable, table:has(#lineBody), table.line-table'),
    ('Sales Order', '/modules/sales/sales_order_new.php', '#lineTable, table:has(#lineBody), table.line-table'),
    ('Invoice', '/modules/sales/invoice_new.php', '#lineTable'),
    ('Invoice Print A4', '/modules/sales/invoice_print.php?id=46&format=a4', 'table.items'),
    ('Invoice Print A5', '/modules/sales/invoice_print.php?id=46&format=a5', 'table.items'),
    ('Invoice Print Thermal', '/modules/sales/invoice_print.php?id=46&format=thermal', None),
    ('Product Form', '/modules/products/form.php?id=3', None),
    ('Products List', '/modules/products/index.php', None),
    ('Labels', '/modules/products/labels.php', '#labelProducts'),
    ('Quick Purchase', '/modules/purchases/quick_purchase.php', 'table:has(#lineBody)'),
    ('Purchase Order', '/modules/purchases/po_new.php', 'table:has(#lineBody)'),
    ('Customer Receipt', '/modules/sales/standalone_payment.php', None),
    ('Supplier Payment', '/modules/purchases/supplier_payment.php', None),
    ('Cash Book', '/modules/accounting/cash_book.php', '#cashTable'),
    ('Vouchers', '/modules/accounting/vouchers.php', None),
    ('Vouchers – Journal', '/modules/accounting/vouchers.php?tab=journal', None),
    # v13 pages
    ('Stock Levels', '/modules/inventory/index.php', None),
    ('Stock Adjustments', '/modules/inventory/adjustments_list.php', None),
    ('Invoice View', '/modules/sales/invoice_view.php?id=3', None),
    ('Invoices List', '/modules/sales/index.php', None),
    ('Quotations List', '/modules/sales/quotations_list.php', None),
    ('Quotation View', '/modules/sales/quotation_view.php?id=1', None),
    ('Sales Orders List', '/modules/sales/sales_orders_list.php', None),
    ('Sales Order View', '/modules/sales/sales_order_view.php?id=2', None),
    ('Purchase History', '/modules/purchases/index.php', None),
    ('Banks', '/modules/accounting/banks.php', '#banksTable'),
    ('Bank Ledger (1010)', '/modules/accounting/bank_ledger.php?account=main', '#bankLedger'),
    ('Trial Balance', '/modules/accounting/trial_balance.php', None),
    # v14 & v15 pages
    ('Customer Refund', '/modules/sales/customer_refund.php?customer_id=1', None),
    ('Return View', '/modules/sales/return_view.php?id=1', None),
    ('Purchase View', '/modules/purchases/purchase_view.php?id=1', None),
    ('Customers', '/modules/customers/index.php', None),
    ('Customer Ledger', '/modules/customers/statement.php?customer_id=1', None),
    ('Suppliers', '/modules/suppliers/index.php', None),
    ('Supplier Ledger', '/modules/suppliers/statement.php?supplier_id=1', None),
    ('Balance Sheet', '/modules/accounting/balance_sheet.php', None),
    ('Profit & Loss', '/modules/accounting/profit_and_loss.php', None),
    ('Roles', '/modules/roles/index.php', None),
    ('Cash Flow', '/modules/accounting/cash_flow.php', None),
    ('General Ledger', '/modules/accounting/general_ledger.php?account_code=1200', None),
    ('Roles – Edit', '/modules/roles/index.php?edit=4', None),
    ('Sales Returns', '/modules/sales/returns_list.php', None),
    ('Fleet Reconciliation', '/modules/fleet/reconciliation_process.php?id=900', None),   # v13.1 (manifest #900 seeded below)
]
STAFF_PAGES = {'Invoice', 'Invoice View', 'Invoices List', 'Customer Receipt', 'Stock Levels', 'Products List', 'Invoice Print A4'}
PROFILES = ('tier1', 'tier2', 'custom', 'staff_cashier')
def q1(qs):
    return subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', '-N', DB, '-e', qs], capture_output=True, text=True, encoding='utf-8', errors='replace').stdout.split()

def sql(q):
    subprocess.run([MYSQL, '--default-character-set=utf8mb4', '-u', 'root', DB, '-e', q], check=True)

def set_profile(p):
    """v13: company #1 gets exactly a package (Tier 1 / Tier 2) or everything ON (Custom)."""
    pk = {'tier1': 'tier1', 'tier2': 'tier2', 'staff_cashier': 'tier2'}.get(p)
    if pk:
        flags = q1(f"SELECT feature_key FROM package_features WHERE package_key='{pk}'")
        mods = json.loads(subprocess.run(['mysql', '-N', DB, '-e', f"SELECT module_keys FROM packages WHERE `key`='{pk}'"], capture_output=True, text=True).stdout)
    else:
        flags = q1("SELECT feature_key FROM feature_flags WHERE feature_key <> 'allow_negative_stock'")
        mods = q1("SELECT `key` FROM modules")
    fl = ','.join(f"'{f}'" for f in flags); ml = ','.join(f"'{m}'" for m in mods)
    sql(f"UPDATE company_features SET is_active = (feature_key IN ({fl})) WHERE company_id = 1")
    sql(f"UPDATE company_modules SET is_active = (module_key IN ({ml})) WHERE company_id = 1")
    sql(f"INSERT IGNORE INTO company_modules (company_id, module_key, is_active) SELECT 1, `key`, 1 FROM modules WHERE `key` IN ({ml})")
    if not q1("SELECT id FROM manifests WHERE id = 900"):   # v13.1: an unreconciled, completed manifest for the reconciliation page
        sql("INSERT INTO manifests (id, company_id, manifest_date, status, driver_id, vehicle_id, area_id, route_id, created_by, is_reconciled, collected_cash_total) "
            "SELECT 900, company_id, manifest_date, 'completed', driver_id, vehicle_id, area_id, route_id, created_by, 0, 0 FROM manifests WHERE id = 3")
    if p == 'staff_cashier' and not q1("SELECT id FROM users WHERE email='uicashier@test.com'"):
        sql("INSERT INTO roles (company_id, name, is_system) VALUES (1, 'UI Cashier', 0)")
        sql("INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN ('dashboard.view','invoices.view','invoices.create','customers.view','products.view','payments.view','payments.create','inventory.view') WHERE r.company_id = 1 AND r.name = 'UI Cashier'")
        sql("INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active) VALUES (1, 'UI Cashier', 'uicashier@test.com', 'Test@1234', 0, 1)")
        sql("INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u JOIN roles r ON r.company_id = 1 AND r.name = 'UI Cashier' WHERE u.email = 'uicashier@test.com'")

JS_AUDIT = r"""
(sel) => {
  const out = {dupIds: [], badLabels: [], parity: [], overflow: false, lowContrast: []};
  const ids = {}; document.querySelectorAll('[id]').forEach(e => { ids[e.id] = (ids[e.id] || 0) + 1; });
  out.dupIds = Object.keys(ids).filter(k => ids[k] > 1);
  document.querySelectorAll('label[for]').forEach(l => { if (!document.getElementById(l.htmlFor)) out.badLabels.push(l.htmlFor); });
  out.unlinkedLabels = Array.from(document.querySelectorAll('label.form-label:not([for])')).filter(l => !l.querySelector('input,select,textarea') && !(l.parentElement && l.parentElement.querySelector('input[type=radio]'))).map(l => l.textContent.trim().slice(0, 30));
  out.overflow = document.documentElement.scrollWidth > window.innerWidth + 2 &&
                 getComputedStyle(document.body).overflowX !== 'hidden';
  if (sel) {
    document.querySelectorAll(sel).forEach((t, ti) => {
      const head = t.tHead && t.tHead.rows.length ? t.tHead.rows[t.tHead.rows.length - 1] : null;
      if (!head) return;
      const span = r => Array.from(r.cells).reduce((n, c) => n + (c.colSpan || 1), 0);
      const hc = span(head);
      const rows = Array.from((t.tBodies[0] || {rows: []}).rows).filter(r => r.offsetParent !== null || r.cells.length > 1);
      rows.forEach((r, ri) => { const c = span(r); if (c !== hc && !(r.cells.length === 1 && r.cells[0].colSpan >= 1)) out.parity.push({table: ti, row: ri, th: hc, td: c}); });
      out.tables = (out.tables || 0) + 1; out.th = hc; out.rows = rows.length;
    });
  }
  // contrast of key v12 controls (text vs effective background)
  const lum = c => { const m = c.match(/\d+(\.\d+)?/g); if (!m) return 1; const [r,g,b] = m.slice(0,3).map(v => { v = v/255; return v <= .03928 ? v/12.92 : Math.pow((v+.055)/1.055, 2.4); }); return .2126*r + .7152*g + .0722*b; };
  const bg = el => { while (el) { const c = getComputedStyle(el).backgroundColor; if (c && !/rgba\(0, 0, 0, 0\)|transparent/.test(c)) return c; el = el.parentElement; } return 'rgb(255,255,255)'; };
  document.querySelectorAll('#paymentMode, #barcodeScanInput, #barcodeAutoBtn, #printInvoiceBtn, #waShareBtn, #systemPresetsCard, #labelSize, #printLabelsBtn, #scanFindInput, label[for=paymentMode]').forEach(el => {
    const a = lum(getComputedStyle(el).color), b = lum(bg(el)); const ratio = (Math.max(a,b)+.05)/(Math.min(a,b)+.05);
    if (ratio < 3) out.lowContrast.push({id: el.id || el.getAttribute('for'), ratio: Math.round(ratio*100)/100});
  });
  return out;
}
"""

import os, mimetypes
CDN = os.environ.get('CDN_MIRROR', '/tmp/cdn')   # npm-packed copies of the jsDelivr assets (sandbox has no CDN access)
def cdn_route(route):
    path = route.request.url.split('cdn.jsdelivr.net/npm/', 1)[1].split('?')[0]
    pkg, _, rest = path.partition('/')
    name, _, ver = pkg.rpartition('@') if '@' in pkg[1:] else (pkg, '', '')
    if not rest:                                   # bare package → its main bundle
        local = f'{CDN}/apexcharts-3.54.1/package/dist/apexcharts.min.js'
    else:
        local = f'{CDN}/{name}-{ver}/package/{rest}'
    if os.path.isfile(local):
        route.fulfill(path=local, content_type=mimetypes.guess_type(local)[0] or 'application/octet-stream')
    else:
        route.fulfill(status=404, body='')

# v13 LAW 2: pages of switched-OFF features must answer 403 (gated by package, not a defect)
EXPECT_403 = {(p, n) for p in ('tier1',) for n in ('Quotation', 'Sales Order', 'Purchase Order', 'Quotations List', 'Quotation View', 'Sales Orders List',
                                                    'Sales Order View', 'Stock Adjustments', 'Cash Flow', 'General Ledger', 'Balance Sheet', 'Roles', 'Roles – Edit')} | \
             {('tier2', n) for n in ('Cash Flow', 'General Ledger', 'Balance Sheet', 'Fleet Reconciliation')} | {('tier1', 'Fleet Reconciliation')}

def main():
    results, fails = [], 0
    chrome_path = r'C:\Program Files\Google\Chrome\Application\chrome.exe' if os.name == 'nt' else '/usr/bin/google-chrome'
    with sync_playwright() as pw:
        br = pw.chromium.launch(executable_path=chrome_path, args=['--no-sandbox'])
        for profile in PROFILES:
            set_profile(profile)
            for theme in ('light', 'dark'):
                for vw in (1366, 390):
                    ctx = br.new_context(viewport={'width': vw, 'height': 900})
                    if os.path.isdir(CDN):
                        ctx.route('https://cdn.jsdelivr.net/**', cdn_route)
                    page = ctx.new_page()
                    page.goto(B + '/auth/login.php')
                    em, pw_ = ('uicashier@test.com', 'Test@1234') if profile == 'staff_cashier' else ('admin@demotradersltd.com', 'Demo@1234')
                    page.fill('input[name=email]', em); page.fill('input[name=password]', pw_)
                    page.click('button[type=submit]'); page.wait_for_load_state('networkidle')
                    page.evaluate(f"localStorage.setItem('mdms_theme','{theme}')")
                    for name, path, sel in PAGES:
                        if profile == 'staff_cashier' and name not in STAFF_PAGES:
                            continue
                        errs = []
                        expect403 = (profile, name) in EXPECT_403
                        page.on('pageerror', lambda e, errs=errs: errs.append(str(e)))
                        page.on('console', lambda m, errs=errs, x=expect403: errs.append(m.text + ' @ ' + (m.location or {}).get('url', '')) if m.type == 'error' and 'favicon' not in m.text and not ('403' in m.text and x) else None)
                        resp = page.goto(B + path); page.wait_for_load_state('networkidle')
                        html = page.content()
                        php_err = any(w in html for w in ('Fatal error', 'Warning:</b>', 'Notice:</b>', 'Deprecated:</b>', 'Uncaught'))
                        btn = page.query_selector('#addLineBtn')
                        if btn and btn.is_visible():
                            btn.click(); page.wait_for_timeout(150)
                        a = page.evaluate(JS_AUDIT, sel)
                        ok = (resp.status == (403 if expect403 else 200) and not php_err and not a['dupIds'] and not a['badLabels'] and not a.get('unlinkedLabels') and not a['parity']
                              and not errs and not a['lowContrast'] and (expect403 or not a['overflow']))   # v13: 0 overflow at 1366 AND 390
                        fails += 0 if ok else 1
                        results.append({'profile': profile, 'theme': theme, 'viewport': vw, 'page': name, 'status': resp.status,
                                        'ok': ok, 'php_error': php_err, 'js_errors': errs[:3], **a})
                        print(('PASS' if ok else 'FAIL'), profile, theme, vw, name,
                              '' if ok else json.dumps({k: a[k] for k in ('dupIds', 'badLabels', 'parity', 'lowContrast', 'overflow')} | {'js': errs[:2], 'php': php_err, 'http': resp.status})[:300])
                    ctx.close()
        br.close()
    json.dump(results, open(__import__('os').path.join(__import__('os').path.dirname(__import__('os').path.abspath(__file__)), 'ui_audit_results.json'), 'w'), indent=1)
    print(f"\n{len(results) - fails}/{len(results)} page checks clean")
    return fails

if __name__ == '__main__':
    sys.exit(1 if main() else 0)
