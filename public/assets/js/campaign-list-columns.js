(function () {
    'use strict';

    var FIXED = ['select', 'id', 'name', 'source', 'flow', 'status', 'actions'];
    var BASE_METRICS = ['views', 'clicks', 'conversions', 'cost', 'revenue', 'profit', 'roi'];
    var EXTRA = ['lp_clicks', 'direct', 'epc', 'ctr', 'cr', 'cpc', 'cpv', 'cpm', 'ecpm'];
    var METRICS = BASE_METRICS.concat(EXTRA);
    var LABELS = {
        views: 'Views',
        lp_clicks: 'LP clicks',
        direct: 'Direct',
        clicks: 'Clicks',
        conversions: 'Conv',
        cost: 'Cost',
        revenue: 'Revenue',
        profit: 'Profit',
        roi: 'ROI',
        epc: 'EPC',
        cpc: 'CPC',
        cpv: 'CPV',
        cpm: 'CPM',
        ecpm: 'eCPM',
        ctr: 'CTR',
        cr: 'CR'
    };
    var DEFAULTS = ['views', 'clicks', 'conversions', 'cost', 'revenue', 'profit', 'roi'];
    var STORAGE_KEY = 'kuma_campaign_list_columns';
    var columns = null;

    function allowed(list) {
        var seen = {};
        var out = [];
        (list || []).forEach(function (key) {
            if (METRICS.indexOf(key) === -1 || seen[key]) return;
            seen[key] = true;
            out.push(key);
        });
        return out.length ? out : DEFAULTS.slice();
    }

    function loadColumns() {
        var cfg = window.KUMA_UI_PREFS_CONFIG || {};
        var saved = cfg.reportColumns && cfg.reportColumns.hasSaved ? cfg.reportColumns.campaigns : null;
        if (Array.isArray(saved) && saved.length) {
            return allowed(saved);
        }
        try {
            var local = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');
            if (Array.isArray(local) && local.length) return allowed(local);
        } catch (e) { /* ignore */ }
        return allowed(cfg.reportColumns && cfg.reportColumns.campaigns);
    }

    function current() {
        return columns ? columns.slice() : null;
    }

    function tableEl() {
        return document.querySelector('.campaigns-table-sortable');
    }

    function currencyCode() {
        var table = tableEl();
        return (table && table.getAttribute('data-currency')) || 'USD';
    }

    function fmtMoney(n) {
        var num = Number(n);
        if (!Number.isFinite(num)) return '—';
        var digits = Math.abs(num) > 0 && Math.abs(num) < 0.01 ? 4 : 2;
        try {
            return new Intl.NumberFormat(undefined, {
                style: 'currency',
                currency: currencyCode(),
                minimumFractionDigits: digits,
                maximumFractionDigits: digits
            }).format(num);
        } catch (e) {
            return '$' + num.toFixed(digits);
        }
    }

    function fmtPct(n) {
        var num = Number(n);
        if (!Number.isFinite(num)) return '—';
        return num.toFixed(1) + '%';
    }

    function metricThClass(col) {
        if (col === 'cost' || col === 'revenue' || col === 'profit') return 'col-money sortable-col';
        if (col === 'roi' || col === 'ctr' || col === 'cr') return 'col-roi sortable-col';
        return 'col-num sortable-col';
    }

    function metricTdClass(col) {
        if (col === 'cost' || col === 'revenue' || col === 'profit') return 'cl-stat col-money';
        if (col === 'roi' || col === 'ctr' || col === 'cr') return 'cl-stat col-roi';
        return 'cl-stat col-num';
    }

    function sortKeyFor(col) {
        if (col === 'conversions') return 'conv';
        return col;
    }

    function metricText(tr, col) {
        if (!tr.hasAttribute('data-views')) return '—';
        var views = Number(tr.getAttribute('data-views')) || 0;
        var lp = Number(tr.getAttribute('data-lp')) || 0;
        var direct = Number(tr.getAttribute('data-direct')) || 0;
        var cost = Number(tr.getAttribute('data-cost')) || 0;
        var revenue = Number(tr.getAttribute('data-revenue')) || 0;
        var conv = Number(tr.getAttribute('data-conversions')) || 0;
        var clicks = lp + direct;
        if (col === 'views') return views.toLocaleString();
        if (col === 'lp_clicks') return lp.toLocaleString();
        if (col === 'direct') return direct.toLocaleString();
        if (col === 'clicks') return clicks.toLocaleString();
        if (col === 'conversions') return conv.toLocaleString();
        if (col === 'cost') return fmtMoney(cost);
        if (col === 'revenue') return fmtMoney(revenue);
        if (col === 'profit') return fmtMoney(revenue - cost);
        if (col === 'roi') {
            var roi = cost > 0 ? ((revenue - cost) / cost) * 100 : (revenue > 0 ? Infinity : 0);
            if (!Number.isFinite(roi)) return '∞';
            return fmtPct(roi);
        }
        if (col === 'epc') return fmtMoney(views > 0 ? revenue / views : 0);
        if (col === 'cpc') return fmtMoney(clicks > 0 ? cost / clicks : 0);
        if (col === 'cpv') return fmtMoney(views > 0 ? cost / views : 0);
        if (col === 'cpm') return fmtMoney(views > 0 ? (cost / views) * 1000 : 0);
        if (col === 'ecpm') return fmtMoney(views > 0 ? (revenue / views) * 1000 : 0);
        if (col === 'ctr') return fmtPct(views > 0 ? (lp / views) * 100 : 0);
        if (col === 'cr') return fmtPct(views > 0 ? (conv / views) * 100 : 0);
        return '—';
    }

    function ensureBaseDataCols(table) {
        var head = table.tHead && table.tHead.rows[0];
        if (!head) return;
        var map = {
            views: 'views',
            clicks: 'clicks',
            conv: 'conversions',
            cost: 'cost',
            revenue: 'revenue',
            profit: 'profit',
            roi: 'roi'
        };
        Array.prototype.forEach.call(head.cells, function (th) {
            if (th.getAttribute('data-col')) return;
            var sk = th.getAttribute('data-sort-key');
            if (sk && map[sk]) th.setAttribute('data-col', map[sk]);
            if (th.classList.contains('col-select')) th.setAttribute('data-col', 'select');
            if (th.classList.contains('col-id') && !th.getAttribute('data-col')) th.setAttribute('data-col', 'id');
            if (th.classList.contains('col-name') && !th.getAttribute('data-col')) th.setAttribute('data-col', 'name');
            if (th.classList.contains('col-source') && !th.getAttribute('data-col')) th.setAttribute('data-col', 'source');
            if (th.classList.contains('col-flow') && !th.getAttribute('data-col')) th.setAttribute('data-col', 'flow');
            if (th.classList.contains('col-status') && !th.getAttribute('data-col')) th.setAttribute('data-col', 'status');
            if (th.classList.contains('col-actions')) th.setAttribute('data-col', 'actions');
        });
    }

    function decorate(table) {
        ensureBaseDataCols(table);
        var head = table.tHead && table.tHead.rows[0];
        var body = table.tBodies[0];
        if (!head || !body) return;

        EXTRA.forEach(function (col) {
            if (head.querySelector('th[data-col="' + col + '"]')) return;
            var th = document.createElement('th');
            th.setAttribute('data-col', col);
            th.setAttribute('data-sort-key', sortKeyFor(col));
            th.setAttribute('data-sort-type', 'number');
            th.className = metricThClass(col);
            th.title = 'Sort all campaigns by ' + LABELS[col];
            th.innerHTML = LABELS[col] + ' <span class="sort-indicator" aria-hidden="true">↕</span>';
            var actions = head.querySelector('th[data-col="actions"]');
            head.insertBefore(th, actions);
        });

        Array.prototype.forEach.call(body.rows, function (tr) {
            if (tr.classList.contains('group-header')) {
                EXTRA.forEach(function (col) {
                    if (tr.querySelector('td[data-col="' + col + '"]')) return;
                    var td = document.createElement('td');
                    td.setAttribute('data-col', col);
                    td.className = 'cl-group-stat ' + metricTdClass(col);
                    td.style.fontSize = '12px';
                    td.style.fontWeight = '600';
                    td.style.color = '#666';
                    td.textContent = '—';
                    var actions = tr.querySelector('td.col-actions, td[data-col="actions"]');
                    tr.insertBefore(td, actions);
                });
                Array.prototype.forEach.call(tr.querySelectorAll('td.cl-group-stat, td.cl-stat'), function (td) {
                    if (td.getAttribute('data-col')) return;
                    if (td.classList.contains('cl-stat-views')) td.setAttribute('data-col', 'views');
                    else if (td.classList.contains('cl-stat-clicks')) td.setAttribute('data-col', 'clicks');
                    else if (td.classList.contains('cl-stat-conv')) td.setAttribute('data-col', 'conversions');
                    else if (td.classList.contains('cl-stat-cost')) td.setAttribute('data-col', 'cost');
                    else if (td.classList.contains('cl-stat-revenue')) td.setAttribute('data-col', 'revenue');
                    else if (td.classList.contains('cl-stat-profit')) td.setAttribute('data-col', 'profit');
                    else if (td.classList.contains('cl-stat-roi')) td.setAttribute('data-col', 'roi');
                });
                var act = tr.querySelector('td.col-actions');
                if (act) act.setAttribute('data-col', 'actions');
                return;
            }
            if (!tr.classList.contains('campaign-row')) return;

            var select = tr.querySelector('td.col-select');
            if (select) select.setAttribute('data-col', 'select');
            var idCell = tr.querySelector('td.col-id');
            if (idCell) idCell.setAttribute('data-col', 'id');
            var name = tr.querySelector('td.col-name');
            if (name) name.setAttribute('data-col', 'name');
            var source = tr.querySelector('td.col-source');
            if (source) source.setAttribute('data-col', 'source');
            var flow = tr.querySelector('td.col-flow');
            if (flow) flow.setAttribute('data-col', 'flow');
            var status = tr.querySelector('td.col-status');
            if (status) status.setAttribute('data-col', 'status');
            var actionsTd = tr.querySelector('td.col-actions');
            if (actionsTd) actionsTd.setAttribute('data-col', 'actions');

            Array.prototype.forEach.call(tr.querySelectorAll('td.cl-stat'), function (td) {
                if (td.getAttribute('data-col')) return;
                if (td.classList.contains('cl-stat-views')) td.setAttribute('data-col', 'views');
                else if (td.classList.contains('cl-stat-clicks')) td.setAttribute('data-col', 'clicks');
                else if (td.classList.contains('cl-stat-conv')) td.setAttribute('data-col', 'conversions');
                else if (td.classList.contains('cl-stat-cost')) td.setAttribute('data-col', 'cost');
                else if (td.classList.contains('cl-stat-revenue')) td.setAttribute('data-col', 'revenue');
                else if (td.classList.contains('cl-stat-profit')) td.setAttribute('data-col', 'profit');
                else if (td.classList.contains('cl-stat-roi')) td.setAttribute('data-col', 'roi');
            });

            EXTRA.forEach(function (col) {
                if (tr.querySelector('td[data-col="' + col + '"]')) return;
                var td = document.createElement('td');
                td.setAttribute('data-col', col);
                td.className = metricTdClass(col) + ' cl-stat-extra';
                td.style.fontSize = '12px';
                td.style.color = '#666';
                td.textContent = metricText(tr, col);
                var actions = tr.querySelector('td[data-col="actions"]');
                tr.insertBefore(td, actions);
            });
        });
    }

    function reorder(row, order, tag) {
        order.forEach(function (col) {
            var el = row.querySelector(tag + '[data-col="' + col + '"]');
            if (el) row.appendChild(el);
        });
    }

    function apply(skipPicker) {
        if (!columns) columns = loadColumns();
        var table = tableEl();
        if (!table) return;
        decorate(table);

        var hidden = METRICS.filter(function (col) { return columns.indexOf(col) === -1; });
        var order = FIXED.slice(0, 6).concat(columns).concat(hidden).concat(['actions']);
        var visible = {};
        columns.forEach(function (col) { visible[col] = true; });

        var head = table.tHead.rows[0];
        reorder(head, order, 'th');
        Array.prototype.forEach.call(head.cells, function (th) {
            var col = th.getAttribute('data-col');
            if (!col) return;
            if (FIXED.indexOf(col) !== -1) {
                th.style.display = '';
                return;
            }
            th.style.display = visible[col] ? 'table-cell' : 'none';
        });

        Array.prototype.forEach.call(table.tBodies[0].rows, function (tr) {
            if (tr.classList.contains('group-header')) {
                Array.prototype.forEach.call(tr.cells, function (td) {
                    var col = td.getAttribute('data-col');
                    if (!col) {
                        // colspan identity cell
                        td.style.display = '';
                        return;
                    }
                    if (col === 'actions') {
                        td.style.display = '';
                        return;
                    }
                    if (EXTRA.indexOf(col) !== -1 && visible[col]) {
                        td.textContent = metricText(tr, col);
                    }
                    td.style.display = visible[col] ? 'table-cell' : 'none';
                });
                return;
            }
            if (!tr.classList.contains('campaign-row')) return;
            reorder(tr, order, 'td');
            Array.prototype.forEach.call(tr.cells, function (td) {
                var col = td.getAttribute('data-col');
                if (!col) return;
                if (FIXED.indexOf(col) !== -1) {
                    td.style.display = '';
                    return;
                }
                if (EXTRA.indexOf(col) !== -1 && visible[col]) {
                    td.textContent = metricText(tr, col);
                }
                td.style.display = visible[col] ? 'table-cell' : 'none';
            });
        });
        if (!skipPicker) renderPicker();
    }

    function persist() {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(columns));
        } catch (e) { /* ignore */ }
        var cfg = window.KUMA_UI_PREFS_CONFIG;
        if (!window.KumaUiPrefs || !cfg) return;
        var payload = { campaigns: columns.slice() };
        if (cfg.reportColumns && cfg.reportColumns.hasSaved) {
            if (Array.isArray(cfg.reportColumns.dashboard)) payload.dashboard = cfg.reportColumns.dashboard;
            if (Array.isArray(cfg.reportColumns.stats)) payload.stats = cfg.reportColumns.stats;
        } else {
            try {
                var dashLocal = JSON.parse(localStorage.getItem('kuma_dashboard_columns') || 'null');
                if (Array.isArray(dashLocal) && dashLocal.length) payload.dashboard = dashLocal;
            } catch (e) { /* ignore */ }
            try {
                var statsPrefs = JSON.parse(localStorage.getItem('stats_v2_prefs') || 'null');
                if (statsPrefs && Array.isArray(statsPrefs.columns) && statsPrefs.columns.length) {
                    payload.stats = statsPrefs.columns;
                }
            } catch (e) { /* ignore */ }
        }
        window.KumaUiPrefs.saveReportColumns(payload).then(function (data) {
            if (!data || !data.ok || !cfg.reportColumns) return;
            cfg.reportColumns.hasSaved = true;
            cfg.reportColumns.campaigns = columns.slice();
            if (data.report_columns) {
                if (Array.isArray(data.report_columns.dashboard)) cfg.reportColumns.dashboard = data.report_columns.dashboard;
                if (Array.isArray(data.report_columns.stats)) cfg.reportColumns.stats = data.report_columns.stats;
                if (Array.isArray(data.report_columns.campaigns)) cfg.reportColumns.campaigns = data.report_columns.campaigns;
            }
        });
    }

    function move(col, dir) {
        var i = columns.indexOf(col);
        var j = i + dir;
        if (i < 0 || j < 0 || j >= columns.length) return;
        var tmp = columns[i];
        columns[i] = columns[j];
        columns[j] = tmp;
        persist();
        apply(true);
        renderPicker();
    }

    function setPickerOpen(open) {
        var picker = document.getElementById('campaign-list-column-picker');
        var toggle = document.getElementById('campaign-list-customize-columns');
        if (!picker) return;
        if (open) {
            picker.removeAttribute('hidden');
            picker.classList.add('is-open');
            if (toggle) toggle.setAttribute('aria-expanded', 'true');
            renderPicker();
        } else {
            picker.setAttribute('hidden', '');
            picker.classList.remove('is-open');
            if (toggle) toggle.setAttribute('aria-expanded', 'false');
        }
    }

    function renderPicker() {
        var picker = document.getElementById('campaign-list-column-picker');
        if (!picker) return;
        var ordered = columns.concat(METRICS.filter(function (col) { return columns.indexOf(col) === -1; }));
        picker.innerHTML = '<p class="kuma-column-picker-hint">Toggle columns. Use arrows to reorder.</p>' +
            ordered.map(function (col) {
                var checked = columns.indexOf(col) !== -1 ? ' checked' : '';
                var id = 'camp-list-col-' + col;
                return '<div class="kuma-column-picker-item">' +
                    '<button type="button" class="kuma-col-move" data-dir="-1" data-col="' + col + '" aria-label="Move ' + LABELS[col] + ' earlier">↑</button>' +
                    '<button type="button" class="kuma-col-move" data-dir="1" data-col="' + col + '" aria-label="Move ' + LABELS[col] + ' later">↓</button>' +
                    '<label for="' + id + '">' +
                    '<input type="checkbox" id="' + id + '" data-col="' + col + '"' + checked + '> ' +
                    LABELS[col] +
                    '</label>' +
                    '</div>';
            }).join('');
    }

    function init() {
        columns = loadColumns();
        var picker = document.getElementById('campaign-list-column-picker');
        var toggle = document.getElementById('campaign-list-customize-columns');
        if (toggle && picker) {
            toggle.addEventListener('click', function (e) {
                e.stopPropagation();
                var open = picker.hasAttribute('hidden');
                setPickerOpen(open);
            });
            picker.addEventListener('click', function (e) {
                e.stopPropagation();
                var btn = e.target.closest('.kuma-col-move');
                if (!btn) return;
                e.preventDefault();
                move(btn.getAttribute('data-col'), Number(btn.getAttribute('data-dir')));
            });
            picker.addEventListener('change', function (e) {
                var input = e.target;
                if (!input || !input.getAttribute || !input.getAttribute('data-col')) return;
                var col = input.getAttribute('data-col');
                if (input.checked) {
                    if (columns.indexOf(col) === -1) columns.push(col);
                } else {
                    var next = columns.filter(function (key) { return key !== col; });
                    if (!next.length) {
                        input.checked = true;
                        return;
                    }
                    columns = next;
                }
                try { persist(); } catch (err) { /* keep UI change */ }
                apply(true);
            });
            document.addEventListener('click', function () {
                if (!picker.hasAttribute('hidden')) setPickerOpen(false);
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !picker.hasAttribute('hidden')) setPickerOpen(false);
            });
        }
        apply(false);
    }

    window.KumaCampaignListColumns = {
        apply: function () { apply(true); },
        current: current
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
