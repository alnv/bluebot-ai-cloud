/* Admin dashboard – plain JS, no dependencies. Amounts arrive as integer micro-credits (1 EUR = 1,000,000). */
(function () {
    'use strict';

    var body = document.body;
    var overviewUrl = body.dataset.overviewUrl;
    var loginUrl = body.dataset.loginUrl;

    var state = { data: null, sort: { key: 'spend', dir: 'desc' }, open: {} };

    var STATUS = {
        active: ['Aktiv', 'success'],
        pending: ['Unbestätigt', 'warning'],
        suspended: ['Gesperrt', 'danger']
    };

    // ---------- formatting ----------
    var eur2 = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR', minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var eur4 = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR', minimumFractionDigits: 2, maximumFractionDigits: 4 });
    var num = new Intl.NumberFormat('de-DE');
    var dateFmt = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
    var dayFmt = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeZone: 'UTC' });

    function money(micro) {
        var v = micro / 1e6;
        // small amounts (single requests) need more than 2 decimals to be meaningful
        return (Math.abs(v) > 0 && Math.abs(v) < 1 ? eur4 : eur2).format(v);
    }
    function percent(p) { return p === null || p === undefined ? '–' : num.format(p) + ' %'; }
    function factor(f) { return f === null || f === undefined ? '–' : '× ' + num.format(Number(f)); }
    function price(p) { return p === null || p === undefined ? '–' : eur4.format(Number(p)); }
    function when(iso) { return iso ? dateFmt.format(new Date(iso)) : '–'; }
    function isoDate(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    // ---------- DOM helper (textContent only, never innerHTML with data) ----------
    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') { node.className = attrs[k]; } else if (k === 'text') { node.textContent = attrs[k]; } else { node.setAttribute(k, attrs[k]); }
        });
        (children || []).forEach(function (c) { if (c !== null && c !== undefined) { node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
        return node;
    }
    function td(text, cls) { return el('td', { class: cls || '', text: text }); }
    function moneyTd(micro, signed) {
        return td(money(micro), 'text-end' + (signed && micro < 0 ? ' text-negative' : ''));
    }

    // ---------- loading ----------
    var form = document.getElementById('filter');
    var fromInput = document.getElementById('from');
    var toInput = document.getElementById('to');
    var errorBox = document.getElementById('error');

    function setPreset(name) {
        var now = new Date();
        var from = new Date(now.getFullYear(), now.getMonth(), 1);
        var to = now;
        if (name === 'last-month') { from = new Date(now.getFullYear(), now.getMonth() - 1, 1); to = new Date(now.getFullYear(), now.getMonth(), 0); }
        if (name === '30d') { from = new Date(now.getTime() - 29 * 86400000); }
        if (name === 'year') { from = new Date(now.getFullYear(), 0, 1); }
        if (name === 'all') { from = new Date(2020, 0, 1); }
        fromInput.value = isoDate(from);
        toInput.value = isoDate(to);
    }

    function load() {
        errorBox.classList.add('d-none');
        var params = new URLSearchParams({ from: fromInput.value, to: toInput.value });
        fetch(overviewUrl + '?' + params.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) {
                // session expired → the firewall redirects to the login page
                if (res.redirected || res.status === 401 || res.status === 403) { window.location.href = loginUrl; return null; }
                return res.json().then(function (json) {
                    if (!res.ok) { throw new Error(json.error || json.detail || ('HTTP ' + res.status)); }
                    return json;
                });
            })
            .then(function (json) {
                if (!json) { return; }
                state.data = json;
                state.open = {};
                render();
            })
            .catch(function (e) {
                errorBox.textContent = 'Daten konnten nicht geladen werden: ' + e.message;
                errorBox.classList.remove('d-none');
            });
    }

    // ---------- rendering ----------
    function render() {
        var d = state.data;
        var t = d.totals;
        document.getElementById('period').textContent = 'Zeitraum: ' + dayFmt.format(new Date(d.from)) + ' – ' + dayFmt.format(new Date(d.to)) + ' (UTC)';
        if (d.archived_until && d.from < d.archived_until) {
            // Archived months exist only as monthly sums: they count as whole months.
            document.getElementById('period').textContent += ' · Monate vor ' + dayFmt.format(new Date(d.archived_until)) + ' aus Monatssummen (ganze Monate, nur abgerechnete Anfragen)';
        }
        setKpi('deposits', money(t.deposits), t.topups + ' Aufladungen' + (t.refunds ? ', ' + money(t.refunds) + ' erstattet' : ''));
        setKpi('spend', money(t.spend), num.format(t.billed_requests) + ' abgerechnete Anfragen');
        setKpi('ovh_cost', money(t.ovh_cost), num.format(t.prompt_tokens + t.completion_tokens) + ' Tokens');
        setKpi('factor_cost', money(t.factor_cost), 'Differenz zu Ausgaben: ' + money(t.spend - t.factor_cost));
        setKpi('margin', money(t.margin), percent(t.margin_percent) + ' · eff. ' + factor(t.effective_factor));
        setKpi('balance', money(t.balance), t.active_customers + ' von ' + t.customers + ' Kunden aktiv');
        renderCustomers();
        renderProducts();
        renderPackages();
    }

    function setKpi(key, value, sub) {
        document.querySelector('[data-kpi="' + key + '"]').textContent = value;
        document.querySelector('[data-kpi-sub="' + key + '"]').textContent = sub;
    }

    function customerName(c) { return c.company_name ? c.company_name + ' (' + c.name + ')' : c.name; }

    function filteredCustomers() {
        var q = document.getElementById('search').value.trim().toLowerCase();
        var status = document.getElementById('status-filter').value;
        var onlyActive = document.getElementById('only-active').checked;
        var list = state.data.customers.filter(function (c) {
            if (status && c.status !== status) { return false; }
            if (onlyActive && c.requests === 0 && c.deposits === 0) { return false; }
            if (!q) { return true; }
            return [c.name, c.company_name, c.email].some(function (v) { return v && v.toLowerCase().indexOf(q) !== -1; });
        });
        var key = state.sort.key;
        var dir = state.sort.dir === 'asc' ? 1 : -1;
        list.sort(function (a, b) {
            var x = key === 'name' ? customerName(a).toLowerCase() : a[key];
            var y = key === 'name' ? customerName(b).toLowerCase() : b[key];
            if (x === y) { return 0; }
            if (x === null || x === undefined) { return 1; }
            if (y === null || y === undefined) { return -1; }
            return (x < y ? -1 : 1) * dir;
        });
        return list;
    }

    function renderCustomers() {
        var table = document.getElementById('customers');
        var tbody = table.tBodies[0];
        var list = filteredCustomers();
        tbody.replaceChildren();
        document.getElementById('count-customers').textContent = String(list.length);

        table.querySelectorAll('th[data-sort]').forEach(function (th) {
            th.classList.toggle('sorted-asc', th.dataset.sort === state.sort.key && state.sort.dir === 'asc');
            th.classList.toggle('sorted-desc', th.dataset.sort === state.sort.key && state.sort.dir === 'desc');
        });

        if (list.length === 0) {
            tbody.appendChild(el('tr', {}, [el('td', { colspan: '11', class: 'text-center text-body-secondary py-4', text: 'Keine Kunden gefunden.' })]));
        }

        var sum = { deposits: 0, credits: 0, spend: 0, ovh_cost: 0, factor_cost: 0, margin: 0, balance: 0, requests: 0 };
        list.forEach(function (c) {
            Object.keys(sum).forEach(function (k) { sum[k] += c[k]; });
            var st = STATUS[c.status] || [c.status, 'secondary'];
            var row = el('tr', { class: 'customer-row', 'data-id': c.id, title: c.email }, [
                el('td', {}, [
                    el('div', { class: 'fw-medium', text: customerName(c) }),
                    el('div', { class: 'small text-body-secondary', text: c.email + (c.customer_type === 'business' ? ' · Geschäftskunde' : '') })
                ]),
                el('td', {}, [el('span', { class: 'badge text-bg-' + st[1], text: st[0] })]),
                el('td', { class: 'text-end' }, [
                    money(c.deposits),
                    c.topups ? el('div', { class: 'small text-body-secondary', text: c.topups + '× Aufladung' }) : null
                ]),
                moneyTd(c.credits, true),
                moneyTd(c.spend),
                moneyTd(c.ovh_cost),
                moneyTd(c.factor_cost),
                el('td', { class: 'text-end' + (c.margin < 0 ? ' text-negative' : '') }, [
                    money(c.margin),
                    c.margin_percent !== null ? el('div', { class: 'small text-body-secondary', text: percent(c.margin_percent) }) : null
                ]),
                moneyTd(c.balance, true),
                td(num.format(c.requests), 'text-end'),
                td(when(c.last_usage_at), 'small')
            ]);
            tbody.appendChild(row);
            if (state.open[c.id]) { tbody.appendChild(detailRow(c)); }
        });

        var foot = table.tFoot;
        foot.replaceChildren(el('tr', {}, [
            td('Summe (' + list.length + ' Kunden)'), td(''),
            moneyTd(sum.deposits), moneyTd(sum.credits, true), moneyTd(sum.spend), moneyTd(sum.ovh_cost),
            moneyTd(sum.factor_cost), moneyTd(sum.margin, true), moneyTd(sum.balance, true),
            td(num.format(sum.requests), 'text-end'), td('')
        ]));
    }

    function detailRow(c) {
        var inner;
        if (c.products.length === 0) {
            inner = el('div', { class: 'text-body-secondary small', text: 'Keine Nutzung im Zeitraum.' });
        } else {
            inner = el('table', { class: 'table table-sm mb-0 bg-transparent' }, [
                el('thead', {}, [el('tr', {}, ['Produkt', 'Anfragen', 'Tokens In', 'Tokens Out', 'OVH-Kosten', 'OVH × Faktor', 'Ausgaben', 'Marge', 'Eff. Faktor'].map(function (h, i) {
                    return el('th', { class: i ? 'text-end' : '', text: h });
                }))]),
                el('tbody', {}, c.products.map(function (p) {
                    return el('tr', {}, [
                        td(p.model), td(num.format(p.requests), 'text-end'),
                        td(num.format(p.prompt_tokens), 'text-end'), td(num.format(p.completion_tokens), 'text-end'),
                        moneyTd(p.ovh_cost), moneyTd(p.factor_cost), moneyTd(p.spend), moneyTd(p.margin, true),
                        td(factor(p.effective_factor), 'text-end')
                    ]);
                }))
            ]);
        }
        var meta = el('div', { class: 'small text-body-secondary mb-2' }, [
            'Kunden-ID: ' + c.id + ' · registriert ' + when(c.created_at) +
            (c.refunds ? ' · Erstattungen ' + money(c.refunds) : '') +
            (c.reserved ? ' · reserviert ' + money(c.reserved) : '')
        ]);
        return el('tr', { class: 'detail-row' }, [el('td', { colspan: '11', class: 'px-4 py-3' }, [meta, inner])]);
    }

    function renderProducts() {
        var tbody = document.getElementById('products').tBodies[0];
        tbody.replaceChildren();
        var list = state.data.products.slice().sort(function (a, b) { return b.spend - a.spend; });
        if (list.length === 0) {
            tbody.appendChild(el('tr', {}, [el('td', { colspan: '12', class: 'text-center text-body-secondary py-4', text: 'Keine Nutzung im Zeitraum.' })]));
            return;
        }
        list.forEach(function (p) {
            tbody.appendChild(el('tr', {}, [
                td(p.model, 'fw-medium'),
                td(p.type === 'embedding' ? 'Embedding' : (p.type === 'text' ? 'Text' : (p.type || 'entfernt'))),
                td(price(p.cost_input_per_1m) + ' / ' + price(p.cost_output_per_1m), 'text-end small'),
                td(factor(p.markup_factor), 'text-end'),
                td(price(p.sell_input_per_1m) + ' / ' + price(p.sell_output_per_1m), 'text-end small'),
                td(num.format(p.requests), 'text-end'),
                td(num.format(p.prompt_tokens) + ' / ' + num.format(p.completion_tokens), 'text-end small'),
                moneyTd(p.ovh_cost), moneyTd(p.factor_cost), moneyTd(p.spend),
                el('td', { class: 'text-end' + (p.margin < 0 ? ' text-negative' : '') }, [money(p.margin), el('div', { class: 'small text-body-secondary', text: percent(p.margin_percent) })]),
                td(factor(p.effective_factor), 'text-end')
            ]));
        });
    }

    function renderPackages() {
        var tbody = document.getElementById('packages').tBodies[0];
        tbody.replaceChildren();
        state.data.packages.forEach(function (p) {
            tbody.appendChild(el('tr', {}, [
                td(p.id, 'fw-medium'),
                td(p.amount_eur !== null ? eur2.format(Number(p.amount_eur)) : '–', 'text-end'),
                td(num.format(p.count), 'text-end'),
                moneyTd(p.deposits), moneyTd(p.refunds)
            ]));
        });
    }

    // ---------- CSV ----------
    function csv() {
        var cols = [
            ['Kunden-ID', function (c) { return c.id; }], ['Name', function (c) { return c.name; }],
            ['Firma', function (c) { return c.company_name || ''; }], ['E-Mail', function (c) { return c.email; }],
            ['Status', function (c) { return c.status; }], ['Aufladungen', function (c) { return c.topups; }],
            ['Einzahlungen EUR', function (c) { return dec(c.deposits); }], ['Gutschriften EUR', function (c) { return dec(c.credits); }],
            ['Ausgaben EUR', function (c) { return dec(c.spend); }], ['OVH-Kosten EUR', function (c) { return dec(c.ovh_cost); }],
            ['OVH x Faktor EUR', function (c) { return dec(c.factor_cost); }], ['Marge EUR', function (c) { return dec(c.margin); }],
            ['Guthaben EUR', function (c) { return dec(c.balance); }], ['Anfragen', function (c) { return c.requests; }],
            ['Letzte Nutzung', function (c) { return c.last_usage_at || ''; }]
        ];
        function dec(micro) { return (micro / 1e6).toFixed(6).replace('.', ','); }
        function cell(v) {
            var s = String(v);
            if (/^[=+\-@\t\r]/.test(s) && !/^-?\d/.test(s)) { s = "'" + s; } // no spreadsheet formula injection
            return '"' + s.replace(/"/g, '""') + '"';
        }
        var lines = [cols.map(function (c) { return cell(c[0]); }).join(';')];
        filteredCustomers().forEach(function (c) { lines.push(cols.map(function (col) { return cell(col[1](c)); }).join(';')); });
        var blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        var a = el('a', { href: URL.createObjectURL(blob), download: 'kunden_' + fromInput.value + '_' + toInput.value + '.csv' });
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
    }

    // ---------- events ----------
    form.addEventListener('submit', function (e) { e.preventDefault(); load(); });
    document.querySelectorAll('[data-preset]').forEach(function (b) {
        b.addEventListener('click', function () { setPreset(b.dataset.preset); load(); });
    });
    document.querySelectorAll('[data-tab]').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('[data-tab]').forEach(function (x) { x.classList.toggle('active', x === b); });
            document.querySelectorAll('[data-panel]').forEach(function (p) { p.classList.toggle('d-none', p.dataset.panel !== b.dataset.tab); });
        });
    });
    document.querySelectorAll('#customers th[data-sort]').forEach(function (th) {
        th.addEventListener('click', function () {
            var key = th.dataset.sort;
            state.sort = { key: key, dir: state.sort.key === key && state.sort.dir === 'desc' ? 'asc' : (key === 'name' || key === 'status' ? 'asc' : 'desc') };
            if (state.data) { renderCustomers(); }
        });
    });
    document.querySelector('#customers tbody').addEventListener('click', function (e) {
        var row = e.target.closest('tr.customer-row');
        if (!row) { return; }
        state.open[row.dataset.id] = !state.open[row.dataset.id];
        renderCustomers();
    });
    ['search', 'status-filter', 'only-active'].forEach(function (id) {
        document.getElementById(id).addEventListener('input', function () { if (state.data) { renderCustomers(); } });
    });
    document.getElementById('csv').addEventListener('click', function () { if (state.data) { csv(); } });

    setPreset('month');
    load();
})();
