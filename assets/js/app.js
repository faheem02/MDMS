/**
 * assets/js/app.js — MDMS Shared JavaScript (Phase 10)
 */
'use strict';

document.addEventListener('DOMContentLoaded', function () {

    // ── v12 UI audit: bind every .form-label to its control (a11y + click-to-focus) ─
    // Labels written without for="" are linked to the first form control in the same
    // field container; controls without an id get a unique generated one.
    (function () {
        let n = 0;
        document.querySelectorAll('label.form-label:not([for])').forEach(function (lbl) {
            if (lbl.querySelector('input,select,textarea')) return;
            const box = lbl.parentElement;
            if (!box) return;
            const ctl = box.querySelector('input:not([type=hidden]):not([type=radio]):not([type=checkbox]),select,textarea');
            if (!ctl) return;
            if (!ctl.id) {
                let id;
                do { id = 'fld-auto-' + (++n); } while (document.getElementById(id));
                ctl.id = id;
            }
            lbl.htmlFor = ctl.id;
        });
    })();

    // ── Auto-dismiss flash alerts after 5s ──────────────────────────────────
    document.querySelectorAll('.alert.alert-dismissible').forEach(function (el) {
        setTimeout(function () {
            const bsAlert = bootstrap.Alert.getOrCreateInstance(el);
            if (bsAlert) bsAlert.close();
        }, 5000);
    });

    // ── v8 Sidebar: desktop icon rail + mobile drawer ───────────────────────
    const root = document.documentElement;
    const sidebar = document.getElementById('appSidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    const collapseBtn = document.getElementById('sidebarCollapseBtn');
    const railBtn = document.getElementById('sidebarRailToggle');
    const SIDEBAR_KEY = 'mdms_sidebar_collapsed';
    const isDesktop = () => window.innerWidth >= 992;

    function setRail(collapsed, persist) {
        root.classList.toggle('sidebar-collapsed', collapsed);
        [collapseBtn, railBtn].forEach(function (b) {
            if (b) { b.setAttribute('aria-expanded', collapsed ? 'false' : 'true'); b.setAttribute('aria-pressed', collapsed ? 'true' : 'false'); }
        });
        if (persist !== false) { try { localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0'); } catch (e) { } }
        hideRailTip();
    }
    function setDrawer(open) {
        if (!sidebar) return;
        sidebar.classList.toggle('open', open);
        if (backdrop) backdrop.classList.toggle('show', open);
        if (collapseBtn) collapseBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function toggleSidebar(e) {
        if (e) e.stopPropagation();
        if (isDesktop()) setRail(!root.classList.contains('sidebar-collapsed'));
        else setDrawer(!sidebar.classList.contains('open'));
    }
    if (collapseBtn) collapseBtn.addEventListener('click', toggleSidebar);
    if (railBtn) railBtn.addEventListener('click', toggleSidebar);
    if (backdrop) backdrop.addEventListener('click', function () { setDrawer(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setDrawer(false); });
    document.addEventListener('click', function (e) {
        if (!isDesktop() && sidebar && sidebar.classList.contains('open') &&
            !sidebar.contains(e.target) && !(collapseBtn && collapseBtn.contains(e.target))) setDrawer(false);
    });
    window.addEventListener('resize', function () { if (isDesktop()) setDrawer(false); });
    setRail(root.classList.contains('sidebar-collapsed'), false);   // sync ARIA with boot state

    // In rail mode a group header expands the sidebar so its sub-menu can open
    document.querySelectorAll('.sidebar-link[data-bs-toggle="collapse"]').forEach(function (a) {
        a.addEventListener('click', function () {
            if (isDesktop() && root.classList.contains('sidebar-collapsed')) setRail(false);
        });
    });

    // Rail tooltips: one floating label, positioned beside the hovered icon
    var railTip = null;   // var: hoisted, setRail() may run before this line
    function hideRailTip() { if (railTip) railTip.classList.remove('show'); }
    if (sidebar) {
        railTip = document.createElement('div');
        railTip.className = 'rail-tooltip';
        railTip.setAttribute('role', 'tooltip');
        document.body.appendChild(railTip);
        sidebar.querySelectorAll('.sidebar-link, .sidebar-brand').forEach(function (link) {
            const label = (link.getAttribute('data-label') || link.textContent || '').replace(/\s+/g, ' ').trim();
            if (!label) return;
            link.setAttribute('data-label', label);
            if (!link.getAttribute('aria-label')) link.setAttribute('aria-label', label);
            link.addEventListener('mouseenter', function () {
                if (!(isDesktop() && root.classList.contains('sidebar-collapsed'))) return;
                const r = link.getBoundingClientRect();
                railTip.textContent = label;
                railTip.style.left = (r.right + 10) + 'px';
                railTip.style.top = (r.top + r.height / 2 - 14) + 'px';
                railTip.classList.add('show');
            });
            link.addEventListener('mouseleave', hideRailTip);
            link.addEventListener('focus', function () { link.dispatchEvent(new Event('mouseenter')); });
            link.addEventListener('blur', hideRailTip);
        });
        sidebar.addEventListener('scroll', hideRailTip);
    }

    // ── v8 Day / Night theme (data-theme + data-bs-theme, persisted) ─────────
    const themeToggle = document.getElementById('themeToggle');
    const THEME_KEY = 'mdms_theme';
    function getTheme() { return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }
    function applyTheme(theme, persist) {
        const next = theme === 'dark' ? 'dark' : 'light';
        root.setAttribute('data-theme', next);
        root.setAttribute('data-bs-theme', next);
        if (themeToggle) themeToggle.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
        if (persist !== false) { try { localStorage.setItem(THEME_KEY, next); localStorage.removeItem('mdms-theme'); } catch (e) { } }
        document.dispatchEvent(new CustomEvent('mdms:themechange', { detail: { theme: next } }));
    }
    if (themeToggle) themeToggle.addEventListener('click', function () { applyTheme(getTheme() === 'dark' ? 'light' : 'dark'); });
    // Persist the boot-time choice under the new key (migrates the legacy 'mdms-theme' value once)
    try { if (localStorage.getItem(THEME_KEY) === null) localStorage.setItem(THEME_KEY, getTheme()); } catch (e) { }
    if (themeToggle) themeToggle.setAttribute('aria-pressed', getTheme() === 'dark' ? 'true' : 'false');

    // ── data-confirm attribute handler ───────────────────────────────────────
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
        el.addEventListener('click', function (e) {
            if (!window.confirm(el.dataset.confirm || 'Are you sure?')) {
                e.preventDefault();
            }
        });
    });

    // ── Prevent double form submission ───────────────────────────────────────
    document.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function () {
            const btn = form.querySelector('[type=submit]');
            if (btn) {
                setTimeout(function () { btn.disabled = true; }, 50);
            }
        });
    });

    // ── Dashboard ApexCharts (theme-aware) ───────────────────────────────────
    initDashboardCharts();
    document.addEventListener('mdms:themechange', function () {
        initDashboardCharts();
    });

    // ── Searchable Party Comboboxes ──────────────────────────────────────────
    if (window.MDMSCombobox) {
        window.MDMSCombobox.initAll();
    }
});

// ── Shared HTML Escaper ──────────────────────────────────────────────────────
if (typeof window.mdmsEsc !== 'function') {
    window.mdmsEsc = function (val) {
        return String(val ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    };
}

// ── Shared Smart Auto-Add Line (up to maxAuto products, non-focus-stealing) ──
if (typeof window.mdmsMaybeAutoAddLine !== 'function') {
    window.mdmsMaybeAutoAddLine = function (lineBody, row, addLineFn, maxAuto) {
        const limit = typeof maxAuto === 'number' && maxAuto > 0 ? maxAuto : 5;
        if (!lineBody || !row || typeof addLineFn !== 'function') return false;
        const rows = lineBody.querySelectorAll('tr[data-li]');
        if (!rows.length || row !== rows[rows.length - 1] || rows.length >= limit) return false;
        const pidEl = row.querySelector('.product-id-field');
        const pid = String(pidEl ? pidEl.value : '').trim();
        if (pid === '') return false;
        addLineFn();
        return true;
    };
}

// ── Shared Searchable Combobox over Hidden <select> (Pinned Walk-in/Cash) ───
window.MDMSCombobox = (function () {
    let portal = null;
    let state = {
        select: null,
        input: null,
        items: [],
        activeIdx: -1,
        pinnedFirst: false,
    };

    function ensurePortal() {
        if (portal && document.body.contains(portal)) return portal;
        portal = document.createElement('ul');
        portal.id = 'mdmsComboPortal';
        portal.setAttribute('role', 'listbox');
        document.body.appendChild(portal);

        document.addEventListener('mousedown', function (e) {
            if (!portal || portal.style.display === 'none') return;
            if (portal.contains(e.target) || e.target === state.input) return;
            closePortal();
        });
        document.addEventListener('scroll', repositionPortal, true);
        window.addEventListener('resize', repositionPortal);
        return portal;
    }

    function getSelectedLabel(select) {
        if (!select || select.selectedIndex < 0) return '';
        const opt = select.options[select.selectedIndex];
        if (!opt) return '';
        if (opt.value === '' && select.dataset.pinnedFirst !== '1') return '';
        return (opt.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function buildOptions(select) {
        const pinnedFirst = select.dataset.pinnedFirst === '1';
        const list = [];
        Array.from(select.options).forEach(function (opt, idx) {
            const label = (opt.textContent || '').replace(/\s+/g, ' ').trim();
            const isPinned = pinnedFirst && idx === 0 && opt.value === '';
            if (!isPinned && opt.value === '') return; // skip non-pinned blank placeholder
            const code = (opt.dataset.code || opt.value || '').trim();
            const phone = (opt.dataset.phone || '').trim();
            const balance = (opt.dataset.balance || '').trim();
            const balanceLabel = (opt.dataset.balanceLabel || '').trim();
            list.push({
                value: opt.value,
                label: label,
                isPinned: isPinned,
                code: code,
                phone: phone,
                balance: balance,
                balanceLabel: balanceLabel,
                searchText: (label + ' ' + code + ' ' + phone).toLowerCase(),
            });
        });
        return list;
    }

    function closePortal() {
        if (!portal) return;
        portal.style.display = 'none';
        portal.replaceChildren();
        if (state.input) state.input.setAttribute('aria-expanded', 'false');
        state.select = null;
        state.input = null;
        state.items = [];
        state.activeIdx = -1;
    }

    function repositionPortal() {
        if (!portal || portal.style.display === 'none' || !state.input) return;
        const rect = state.input.getBoundingClientRect();
        if (rect.width === 0 && rect.height === 0) {
            closePortal();
            return;
        }
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const width = Math.min(vw - 16, Math.max(rect.width, 280));
        const left = Math.max(8, Math.min(rect.left, vw - width - 8));
        const spaceBelow = vh - rect.bottom - 10;
        const spaceAbove = rect.top - 10;

        portal.style.width = width + 'px';
        portal.style.left = left + 'px';

        if (spaceBelow >= 160 || spaceBelow >= spaceAbove) {
            portal.style.top = (rect.bottom + 3) + 'px';
            portal.style.bottom = 'auto';
            portal.style.maxHeight = Math.max(120, Math.min(280, spaceBelow)) + 'px';
        } else {
            portal.style.top = 'auto';
            portal.style.bottom = (vh - rect.top + 3) + 'px';
            portal.style.maxHeight = Math.max(120, Math.min(280, spaceAbove)) + 'px';
        }
    }

    function setActiveIndex(nextIdx) {
        if (!portal) return;
        const nodes = portal.querySelectorAll('.mdms-combo-item');
        nodes.forEach(function (n) { n.classList.remove('active'); });
        state.activeIdx = nextIdx;
        if (state.activeIdx >= 0 && nodes[state.activeIdx]) {
            nodes[state.activeIdx].classList.add('active');
            nodes[state.activeIdx].scrollIntoView({ block: 'nearest' });
        }
    }

    function selectItem(select, input, item) {
        if (!select || !input || !item) return;
        select.value = item.value;
        input.value = item.value === '' && select.dataset.pinnedFirst !== '1' ? '' : item.label;
        input.setCustomValidity('');
        closePortal();
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function openPortal(select, input, filterTerm) {
        const p = ensurePortal();
        const all = buildOptions(select);
        const term = String(filterTerm || '').trim().toLowerCase();
        const pinnedFirst = select.dataset.pinnedFirst === '1';

        const pinnedItem = pinnedFirst ? all.find(function (it) { return it.isPinned; }) : null;
        let matches = all.filter(function (it) {
            if (it.isPinned) return false;
            return !term || it.searchText.indexOf(term) !== -1;
        });
        if (term) {
            matches.sort(function (a, b) {
                const as = a.label.toLowerCase().indexOf(term) === 0 ? 0 : 1;
                const bs = b.label.toLowerCase().indexOf(term) === 0 ? 0 : 1;
                return as - bs;
            });
        }

        const visible = pinnedItem ? [pinnedItem].concat(matches) : matches;
        state.select = select;
        state.input = input;
        state.items = visible;
        state.pinnedFirst = pinnedFirst;

        if (!visible.length) {
            const emptyLi = document.createElement('li');
            emptyLi.className = 'px-3 py-2 text-muted small';
            emptyLi.textContent = 'No matching records found.';
            p.replaceChildren(emptyLi);
            state.activeIdx = -1;
            p.style.display = 'block';
            input.setAttribute('aria-expanded', 'true');
            repositionPortal();
            return;
        }

        const frag = document.createDocumentFragment();
        const currentVal = String(select.value ?? '');
        visible.forEach(function (item, idx) {
            const li = document.createElement('li');
            li.className = 'mdms-combo-item'
                + (item.isPinned ? ' is-pinned' : '')
                + (item.value === currentVal ? ' is-selected' : '');
            li.setAttribute('role', 'option');

            const row = document.createElement('div');
            row.className = 'd-flex justify-content-between align-items-center gap-2';

            const title = document.createElement('span');
            title.className = 'mdms-combo-title text-truncate';
            title.textContent = item.label;
            row.appendChild(title);

            if (item.isPinned) {
                const badge = document.createElement('span');
                badge.className = 'mdms-combo-badge';
                const kind = select.dataset.mdmsCombobox;
                badge.textContent = kind === 'invoice' ? 'Auto' : (kind === 'supplier' ? 'Cash' : 'Walk-in');
                row.appendChild(badge);
            } else if (item.balanceLabel) {
                const balSpan = document.createElement('span');
                balSpan.className = 'mdms-combo-meta';
                balSpan.textContent = item.balanceLabel;
                row.appendChild(balSpan);
            } else if (item.balance !== '') {
                const balNum = parseFloat(item.balance || '0');
                const balSpan = document.createElement('span');
                balSpan.className = 'mdms-combo-meta';
                const kind = select.dataset.mdmsCombobox;
                const formattedAbs = Math.abs(balNum).toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                if (kind === 'invoice') {
                    balSpan.textContent = 'Due: Rs. ' + formattedAbs;
                } else if (Math.abs(balNum) < 0.005) {
                    balSpan.textContent = 'Rs. 0.00';
                } else {
                    const side = kind === 'supplier' ? (balNum > 0 ? 'Cr' : 'Dr') : (balNum > 0 ? 'Dr' : 'Cr');
                    balSpan.textContent = 'Rs. ' + formattedAbs + ' ' + side;
                }
                row.appendChild(balSpan);
            }

            li.appendChild(row);

            if (!item.isPinned && (item.code || item.phone)) {
                const sub = document.createElement('div');
                sub.className = 'mdms-combo-meta';
                const parts = [];
                if (item.code) parts.push('ID #' + item.code);
                if (item.phone) parts.push(item.phone);
                sub.textContent = parts.join(' · ');
                li.appendChild(sub);
            }

            li.addEventListener('mouseenter', function () { setActiveIndex(idx); });
            li.addEventListener('mousedown', function (e) {
                e.preventDefault();
                selectItem(select, input, item);
            });
            frag.appendChild(li);
        });

        p.replaceChildren(frag);
        p.style.display = 'block';
        input.setAttribute('aria-expanded', 'true');
        repositionPortal();

        // Highlight first matching non-pinned entry when actively filtering, else currently selected option
        if (term && matches.length > 0 && pinnedItem) {
            setActiveIndex(1);
        } else {
            const selIdx = visible.findIndex(function (it) { return it.value === currentVal; });
            setActiveIndex(selIdx >= 0 ? selIdx : 0);
        }
    }

    function enhance(select) {
        if (!select || select.dataset.mdmsComboReady === '1') return;
        select.dataset.mdmsComboReady = '1';

        const pinnedFirst = select.dataset.pinnedFirst === '1';
        if (pinnedFirst && !select.value) {
            select.selectedIndex = 0;
        }

        const wasRequired = select.hasAttribute('required');
        if (wasRequired) {
            select.dataset.mdmsRequired = '1';
            select.removeAttribute('required');
        }

        select.classList.add('d-none');

        const wrap = document.createElement('div');
        wrap.className = 'mdms-combo-wrap';

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'form-control mdms-combo-input' + (select.classList.contains('form-select-sm') ? ' form-control-sm' : '');
        input.autocomplete = 'off';
        input.placeholder = select.dataset.placeholder || 'Search…';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        if (wasRequired) input.required = true;
        input.value = getSelectedLabel(select);

        const caret = document.createElement('i');
        caret.className = 'bi bi-chevron-down mdms-combo-caret';
        caret.setAttribute('aria-hidden', 'true');

        wrap.appendChild(input);
        wrap.appendChild(caret);
        select.parentNode.insertBefore(wrap, select);
        select._mdmsComboInput = input;

        input.addEventListener('focus', function () {
            openPortal(select, input, '');
            setTimeout(function () {
                if (document.activeElement === input) input.select();
            }, 0);
        });

        input.addEventListener('click', function () {
            if (!portal || portal.style.display === 'none' || state.input !== input) {
                openPortal(select, input, '');
            }
        });

        input.addEventListener('input', function () {
            input.setCustomValidity('');
            openPortal(select, input, input.value);
        });

        input.addEventListener('blur', function () {
            setTimeout(function () {
                if (state.input === input && (!portal || !portal.matches(':hover'))) {
                    closePortal();
                }
                input.value = getSelectedLabel(select);
                if (select.dataset.mdmsRequired === '1' && select.value) {
                    input.setCustomValidity('');
                }
            }, 120);
        });

        input.addEventListener('keydown', function (e) {
            const isOpen = portal && portal.style.display !== 'none' && state.input === input;
            if (e.key === 'Escape') {
                closePortal();
                input.value = getSelectedLabel(select);
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!isOpen) {
                    openPortal(select, input, input.value);
                } else if (state.items.length) {
                    setActiveIndex((state.activeIdx + 1) % state.items.length);
                }
                return;
            }
            if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!isOpen) {
                    openPortal(select, input, input.value);
                } else if (state.items.length) {
                    setActiveIndex((state.activeIdx - 1 + state.items.length) % state.items.length);
                }
                return;
            }
            if (e.key === 'Enter' && isOpen) {
                e.preventDefault();
                if (state.items.length) {
                    const chosen = state.items[state.activeIdx >= 0 ? state.activeIdx : 0];
                    selectItem(select, input, chosen);
                }
            }
        });

        // Keep visible label synchronized if programmatic scripts update select.value
        select.addEventListener('change', function () {
            if (document.activeElement !== input) {
                input.value = getSelectedLabel(select);
            }
            if (select.value) input.setCustomValidity('');
        });

        if (select.form && wasRequired) {
            select.form.addEventListener('submit', function (e) {
                if (!select.value) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    input.setCustomValidity('Please select a valid option from the list.');
                    input.reportValidity();
                    input.focus();
                    openPortal(select, input, '');
                }
            }, true);
        }
    }

    function refresh(select) {
        if (!select) return;
        if (select.dataset.mdmsComboReady !== '1') {
            enhance(select);
        }
        const input = select._mdmsComboInput;
        if (!input) return;
        if (select.dataset.pinnedFirst === '1' && !select.value) {
            select.selectedIndex = 0;
        }
        input.value = getSelectedLabel(select);
        input.setCustomValidity('');
        if (portal && portal.style.display !== 'none' && state.select === select) {
            openPortal(select, input, '');
        }
    }

    function initAll() {
        document.querySelectorAll('select[data-mdms-combobox]').forEach(enhance);
    }

    return { enhance: enhance, initAll: initAll, refresh: refresh, close: closePortal };
})();

function mdmsChartPalette() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    // v8 brand palette: gold leads, obsidian/neutral greys support, semantic colours stay semantic
    return {
        dark: dark,
        text: dark ? '#9CA3AF' : '#6B7280',
        title: dark ? '#F3F4F6' : '#121212',
        grid: dark ? 'rgba(255,255,255,0.07)' : 'rgba(18,18,18,0.08)',
        card: dark ? '#1A1A1A' : '#FFFFFF',
        blue: '#A07302',
        cyan: dark ? '#D4A63A' : '#C9A24A',
        purple: dark ? '#9CA3AF' : '#121212',
        pink: '#6B7280',
        amber: '#B45309',
        teal: '#15803D',
    };
}

var __mdmsDashCharts = { revenue: null, distribution: null };

function initDashboardCharts() {
    if (typeof ApexCharts === 'undefined') return;

    const revenueEl = document.getElementById('chartRevenue');
    const distEl = document.getElementById('chartDistribution');
    if (!revenueEl && !distEl) return;

    const p = mdmsChartPalette();

    if (__mdmsDashCharts.revenue) {
        __mdmsDashCharts.revenue.destroy();
        __mdmsDashCharts.revenue = null;
    }
    if (__mdmsDashCharts.distribution) {
        __mdmsDashCharts.distribution.destroy();
        __mdmsDashCharts.distribution = null;
    }

    if (revenueEl) {
        const thisWeek = [42, 55, 48, 70, 63, 78, 85];
        const lastWeek = [35, 48, 40, 52, 58, 60, 68];
        __mdmsDashCharts.revenue = new ApexCharts(revenueEl, {
            chart: {
                type: 'area',
                height: 300,
                toolbar: { show: false },
                fontFamily: 'Inter, system-ui, sans-serif',
                background: 'transparent',
                animations: { enabled: true, easing: 'easeinout', speed: 700 },
            },
            colors: [p.blue, p.pink],
            fill: {
                type: 'gradient',
                gradient: {
                    shadeIntensity: 1,
                    opacityFrom: 0.35,
                    opacityTo: 0.05,
                    stops: [0, 90, 100],
                },
            },
            stroke: { curve: 'smooth', width: 3 },
            dataLabels: { enabled: false },
            series: [
                { name: 'This week', data: thisWeek },
                { name: 'Last week', data: lastWeek },
            ],
            xaxis: {
                categories: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
                labels: { style: { colors: p.text, fontSize: '12px' } },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: {
                labels: {
                    style: { colors: p.text, fontSize: '12px' },
                    formatter: function (v) { return 'PKR ' + v + 'k'; },
                },
            },
            grid: {
                borderColor: p.grid,
                strokeDashArray: 4,
                xaxis: { lines: { show: false } },
            },
            legend: {
                position: 'top',
                horizontalAlign: 'right',
                labels: { colors: p.text },
            },
            tooltip: {
                theme: p.dark ? 'dark' : 'light',
                y: { formatter: function (v) { return 'PKR ' + v + 'k'; } },
            },
            markers: {
                size: 0,
                hover: { size: 6 },
            },
        });
        __mdmsDashCharts.revenue.render();
    }

    if (distEl) {
        const sales = parseFloat(distEl.dataset.sales || '0') || 0;
        const stock = parseFloat(distEl.dataset.stock || '0') || 0;
        const outstanding = parseFloat(distEl.dataset.outstanding || '0') || 0;
        const low = parseFloat(distEl.dataset.lowstock || '0') || 0;

        let series = [sales, stock, outstanding, Math.max(low * 1000, 1)];
        let labels = ['Today Sales', 'Stock Value', 'Receivables', 'Low-Stock Signal'];
        const sum = series.reduce(function (a, b) { return a + b; }, 0);
        if (sum <= 0) {
            series = [40, 28, 20, 12];
            labels = ['Sales', 'Inventory', 'Receivables', 'Ops'];
        }

        __mdmsDashCharts.distribution = new ApexCharts(distEl, {
            chart: {
                type: 'donut',
                height: 300,
                fontFamily: 'Inter, system-ui, sans-serif',
                background: 'transparent',
            },
            colors: [p.blue, p.teal, p.purple, p.amber],
            series: series,
            labels: labels,
            stroke: { width: 0 },
            plotOptions: {
                pie: {
                    donut: {
                        size: '72%',
                        labels: {
                            show: true,
                            name: { show: true, color: p.text, fontSize: '13px' },
                            value: {
                                show: true,
                                color: p.title,
                                fontSize: '18px',
                                fontWeight: 700,
                                formatter: function (val) {
                                    const n = Number(val);
                                    if (n >= 1000) return 'PKR ' + Math.round(n / 1000) + 'k';
                                    return String(Math.round(n));
                                },
                            },
                            total: {
                                show: true,
                                label: 'Mix',
                                color: p.text,
                                formatter: function () { return 'DMS'; },
                            },
                        },
                    },
                },
            },
            dataLabels: { enabled: false },
            legend: {
                position: 'bottom',
                labels: { colors: p.text },
                markers: { width: 10, height: 10, radius: 10 },
            },
            tooltip: {
                theme: p.dark ? 'dark' : 'light',
                y: {
                    formatter: function (v) {
                        return 'PKR ' + Number(v).toLocaleString();
                    },
                },
            },
        });
        __mdmsDashCharts.distribution.render();
    }
}
