(function () {
    'use strict';

    const app = document.getElementById('stats-v2-app');
    if (!app) return;

    const apiBase = app.dataset.apiBase;
    const savedViewsApi = app.dataset.savedViewsApi || '';
    const currency = app.dataset.currency || 'USD';
    const appToday = app.dataset.today || app.dataset.dateTo || '';

    function addDays(isoDate, days) {
        const parts = isoDate.split('-').map(Number);
        const dt = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
        dt.setUTCDate(dt.getUTCDate() + days);
        return dt.toISOString().slice(0, 10);
    }

    function daysBetween(from, to) {
        const start = new Date(from + 'T00:00:00Z');
        const end = new Date(to + 'T00:00:00Z');
        return Math.round((end - start) / 86400000) + 1;
    }
    const PREFS_KEY = 'stats_v2_prefs';
    const SAVED_VIEWS_KEY = 'stats_v2_saved_views_v1';
    const defaultColumns = ['visitors', 'lp_clicks', 'ctr', 'conversions', 'optins', 'cr', 'cost', 'revenue', 'profit', 'roi', 'bot_pct'];
    const ALL_METRIC_COLS = ['visitors', 'lp_only', 'lp_clicks', 'ctr', 'cpc', 'cpm', 'ecpm', 'epc', 'conversions', 'optins', 'cr', 'cost', 'revenue', 'profit', 'roi', 'bot_pct', 'bot_clicks', 'meta_impressions', 'meta_reach', 'meta_clicks', 'meta_ctr', 'meta_cpc', 'meta_cpm', 'meta_spend'];
    const META_COLS = ['meta_impressions', 'meta_reach', 'meta_clicks', 'meta_ctr', 'meta_cpc', 'meta_cpm', 'meta_spend'];
    const COL_LABELS = {
        visitors: 'Visitors',
        lp_only: 'LP clicks',
        lp_clicks: 'Clicks',
        ctr: 'CTR',
        cpc: 'CPC',
        cpm: 'CPM',
        ecpm: 'eCPM',
        epc: 'EPC',
        conversions: 'Conversions',
        optins: 'Opt-ins',
        cr: 'CR',
        cost: 'Cost',
        revenue: 'Revenue',
        profit: 'Profit',
        roi: 'ROI',
        bot_pct: 'Bot %',
        bot_clicks: 'Bots',
        meta_impressions: 'Meta impressions',
        meta_reach: 'Meta reach',
        meta_clicks: 'Meta clicks',
        meta_ctr: 'Meta CTR',
        meta_cpc: 'Meta CPC',
        meta_cpm: 'Meta CPM',
        meta_spend: 'Meta spend',
    };

    function ensureColumnOrder(columns) {
        columns = (Array.isArray(columns) ? columns : []).filter((col) => ALL_METRIC_COLS.includes(col));
        if (!columns.length) columns = defaultColumns.slice();
        const set = new Set(columns);
        if (!set.has('ctr') && set.has('lp_clicks')) {
            const next = [];
            columns.forEach((col) => {
                next.push(col);
                if (col === 'lp_clicks') next.push('ctr');
            });
            return next;
        }
        if (!set.has('ctr')) {
            return columns.concat(['ctr']);
        }
        return columns;
    }

    function loadPrefs() {
        try {
            const raw = localStorage.getItem(PREFS_KEY);
            if (!raw) return {};
            return JSON.parse(raw);
        } catch (e) {
            return {};
        }
    }

    const PER_PAGE_OPTIONS = [25, 50, 75, 100, 200];
    const SORTABLE_COLS = {
        name: 'name',
        visitors: 'visitors',
        lp_clicks: 'lp_clicks',
        ctr: 'ctr',
        conversions: 'conversions',
        optins: 'optins',
        cr: 'cr',
        cost: 'cost',
        revenue: 'revenue',
        profit: 'profit',
        roi: 'roi',
        bot_pct: 'bot_pct',
        bot_clicks: 'bot_clicks',
    };

    function normalizePerPage(value) {
        const n = parseInt(value, 10);
        return PER_PAGE_OPTIONS.includes(n) ? n : 25;
    }

    function savePrefs() {
        localStorage.setItem(PREFS_KEY, JSON.stringify({
            tab: state.tab,
            dimensions: state.dimensions,
            columns: state.visibleColumns,
            chartCollapsed: state.chartCollapsed,
            perPage: state.perPage,
            sort: state.sort,
            order: state.order,
            layout: state.layout,
        }));
    }

    const prefs = loadPrefs();

    function savedServerColumns() {
        const cfg = window.KUMA_UI_PREFS_CONFIG;
        if (!cfg || !cfg.reportColumns || !cfg.reportColumns.hasSaved) return null;
        const cols = cfg.reportColumns.stats;
        if (!Array.isArray(cols)) return null;
        const filtered = cols.filter((col) => ALL_METRIC_COLS.includes(col));
        return filtered.length ? filtered : null;
    }

    const prefsColumns = savedServerColumns()
        || (Array.isArray(prefs.columns) && prefs.columns.length ? prefs.columns : defaultColumns.slice());

    function parseInitialCampaignIds() {
        const raw = (app.dataset.campaignIds || '').trim();
        if (raw.toLowerCase() === 'all') {
            return { ids: [], all: true };
        }
        const ids = raw
            ? raw.split(',').map((p) => parseInt(p, 10)).filter((n) => n > 0)
            : [];
        if (!ids.length) {
            const one = parseInt(app.dataset.campaignId, 10) || 0;
            if (one > 0) ids.push(one);
        }
        return { ids, all: false };
    }
    const initialCampaignScope = parseInitialCampaignIds();

    let state = {
        campaignId: parseInt(app.dataset.campaignId, 10) || 0,
        campaignIds: initialCampaignScope.ids.slice(),
        campaignAll: !!initialCampaignScope.all,
        dateFrom: app.dataset.dateFrom,
        dateTo: app.dataset.dateTo,
        tab: prefs.tab || 'overview',
        dimensions: Array.isArray(prefs.dimensions) && prefs.dimensions.length ? prefs.dimensions : ['offer'],
        visibleColumns: ensureColumnOrder(prefsColumns),
        availableDimensions: [],
        breakdownPage: 1,
        perPage: normalizePerPage(prefs.perPage),
        sort: typeof prefs.sort === 'string' && prefs.sort ? prefs.sort : 'clicks',
        order: prefs.order === 'asc' ? 'asc' : 'desc',
        sortByUser: !!(prefs.sort && prefs.sort !== 'clicks'),
        parentStacks: {},
        exportRows: [],
        chartOverview: null,
        chartMain: null,
        chartInsightHour: null,
        chartInsightDow: null,
        insightsData: null,
        insightsDirty: true,
        insightsLoading: false,
        insightMetrics: { hour: 'profit', day_of_week: 'profit' },
        chartCollapsed: !!prefs.chartCollapsed,
        comparePeriod: false,
        density: localStorage.getItem('stats_v2_density') || 'comfortable',
        breakdownLoading: false,
        filtersRefreshing: false,
        breakdownSearch: '',
        trafficSourceId: null,
        offerId: null,
        landingPageId: null,
        tokenParam: '',
        tokenValue: '',
        campaignMeta: null,
        savedViews: [],
        savedViewsUseServer: false,
        layout: prefs.layout === 'flat' ? 'flat' : 'nested',
    };

    const fmtMoney = (n) => {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(n);
        } catch (e) {
            return '$' + Number(n).toFixed(2);
        }
    };

    // Unit rates (CPC/EPC/CPV) often sit below one cent on push traffic.
    // Keep ledger totals at 2 decimals; expand precision only when |n| < $0.01.
    const fmtRate = (n) => {
        const num = Number(n);
        if (!Number.isFinite(num)) {
            return '—';
        }
        const digits = Math.abs(num) > 0 && Math.abs(num) < 0.01 ? 4 : 2;
        try {
            return new Intl.NumberFormat(undefined, {
                style: 'currency',
                currency,
                minimumFractionDigits: digits,
                maximumFractionDigits: digits,
            }).format(num);
        } catch (e) {
            return '$' + num.toFixed(digits);
        }
    };

    const fmtPct = (n) => Number(n).toFixed(2) + '%';

    const KPI_SVGS = {
        visitors: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        clicks: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l7.07 16.97 2.51-7.39 7.39-2.51L3 3z"/><path d="M13 13l6 6"/></svg>',
        conversions: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
        cr: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
        cost: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>',
        revenue: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        profit: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        roi: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>',
        cpc: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>',
        epc: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
        cpa: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="2"/></svg>',
        roas: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        ppclick: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        lpctr: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>',
        margin: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-9-9"/><path d="M21 3v6h-6"/></svg>',
        cpv: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>',
        epv: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
    };

    function kpiIconHtml(iconKey, toneClass) {
        const svg = KPI_SVGS[iconKey] || KPI_SVGS.visitors;
        return `<span class="stats-v2-kpi-icon ${toneClass}" aria-hidden="true">${svg}</span>`;
    }

    const qs = (params) => {
        const u = new URLSearchParams(params);
        return apiBase + '?' + u.toString();
    };

    async function fetchJson(params) {
        const signal = requestAbort ? requestAbort.signal : undefined;
        const doFetch = async () => {
            const res = await fetch(qs(params), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal,
            });
            let data;
            try {
                data = await res.json();
            } catch (parseErr) {
                // Aborted / killed responses often have empty bodies — treat as abort, not a user error.
                if (signal && signal.aborted) {
                    const abortErr = new Error('Aborted');
                    abortErr.name = 'AbortError';
                    throw abortErr;
                }
                throw parseErr;
            }
            return { res, data };
        };

        let { res, data } = await doFetch();
        if (data && data.busy) {
            await new Promise((r) => setTimeout(r, 800));
            ({ res, data } = await doFetch());
        }
        if (!data.ok) {
            throw new Error(data.error || 'Request failed');
        }
        return data.data;
    }

    function isAbortError(err) {
        if (!err) {
            return false;
        }
        if (err.name === 'AbortError' || err.code === 20) {
            return true;
        }
        const msg = String(err.message || '');
        return /aborted|AbortError/i.test(msg);
    }

    /** Turn raw API/SQL errors into a short user-facing line. Full text stays in console. */
    function friendlyErrorMessage(raw) {
        const msg = String(raw || '').trim();
        if (!msg) {
            return 'Something went wrong loading stats.';
        }
        if (/sql_mode|only_full_group_by|SQLSTATE|mysqli|GROUP BY clause|syntax error|Query failed/i.test(msg)) {
            return 'Couldn’t load this report. Try again or change your filters.';
        }
        if (msg.length > 140) {
            return 'Couldn’t load stats. Please try again.';
        }
        return msg;
    }

    function clearStatsFlash() {
        const flash = document.getElementById('stats-v2-flash');
        if (!flash) {
            return;
        }
        flash.classList.add('hidden');
        flash.classList.remove('error', 'ok');
        flash.setAttribute('hidden', '');
        flash.innerHTML = '';
    }

    function showStatsError(raw) {
        const text = friendlyErrorMessage(raw);
        if (raw && String(raw) !== text) {
            console.error('[Campaign Stats]', raw);
        } else {
            console.error('[Campaign Stats]', text);
        }
        const flash = document.getElementById('stats-v2-flash');
        if (!flash) {
            return text;
        }
        flash.innerHTML = `<span class="stats-v2-flash-text">${escapeHtml(text)}</span>`
            + `<button type="button" class="stats-v2-flash-dismiss" aria-label="Dismiss">&times;</button>`;
        flash.classList.remove('hidden', 'ok');
        flash.removeAttribute('hidden');
        flash.classList.add('error');
        const btn = flash.querySelector('.stats-v2-flash-dismiss');
        if (btn) {
            btn.addEventListener('click', clearStatsFlash, { once: true });
        }
        return text;
    }

    /** Cancel in-flight stats fetches (filter change or leaving the page). */
    function resetRequestAbort() {
        if (requestAbort) {
            requestAbort.abort();
        }
        requestAbort = new AbortController();
    }

    let requestAbort = new AbortController();

    window.addEventListener('pagehide', () => {
        if (requestAbort) {
            requestAbort.abort();
        }
    });


    function isMultiCampaign() {
        return !!state.campaignAll || (Array.isArray(state.campaignIds) && state.campaignIds.length > 1);
    }

    function baseParams() {
        const p = {
            date_from: state.dateFrom,
            date_to: state.dateTo,
        };
        if (state.campaignAll) {
            p.campaign_ids = 'all';
        } else if (isMultiCampaign()) {
            p.campaign_ids = state.campaignIds.join(',');
            p.campaign_id = state.campaignIds[0] || state.campaignId;
        } else {
            p.campaign_id = state.campaignId;
        }
        if (state.trafficSourceId) {
            p.traffic_source_id = state.trafficSourceId;
        }
        if (state.offerId) {
            p.offer_id = state.offerId;
        }
        if (state.landingPageId) {
            p.landing_page_id = state.landingPageId;
        }
        if (!isMultiCampaign() && state.tokenParam && state.tokenValue) {
            p.token_param = state.tokenParam;
            p.token_value = state.tokenValue;
        }
        return p;
    }

    function countAdvancedFilters() {
        let n = [state.trafficSourceId, state.offerId, state.landingPageId].filter(Boolean).length;
        if (state.tokenParam && state.tokenValue) {
            n += 1;
        }
        return n;
    }

    function updateAdvancedToggleBadge() {
        const btn = document.getElementById('stats-v2-advanced-toggle');
        if (!btn) return;
        const n = countAdvancedFilters();
        btn.textContent = n > 0 ? `Advanced filters (${n})` : 'Advanced filters';
    }

    function renderSelectFilter(wrapId, selId, items, allLabel, stateKey) {
        const wrap = document.getElementById(wrapId);
        const sel = document.getElementById(selId);
        if (!wrap || !sel) return;

        const list = items || [];
        const show = list.length > 0;
        wrap.classList.toggle('hidden', !show);
        if (!show) {
            state[stateKey] = null;
            sel.innerHTML = `<option value="">${allLabel}</option>`;
            return;
        }

        const current = state[stateKey] ? String(state[stateKey]) : '';
        sel.innerHTML = `<option value="">${allLabel}</option>`;
        list.forEach((item) => {
            const opt = document.createElement('option');
            opt.value = String(item.id);
            opt.textContent = item.name;
            sel.appendChild(opt);
        });
        if (current && [...sel.options].some((o) => o.value === current)) {
            sel.value = current;
        } else {
            sel.value = '';
            state[stateKey] = null;
        }
    }

    function renderMetaFilters(meta) {
        renderSelectFilter(
            'stats-v2-traffic-source-wrap',
            'stats-v2-traffic-source',
            meta && meta.show_traffic_source_filter ? meta.traffic_sources : [],
            'All traffic sources',
            'trafficSourceId'
        );
        renderSelectFilter(
            'stats-v2-offer-wrap',
            'stats-v2-offer',
            meta ? meta.offers : [],
            'All offers',
            'offerId'
        );
        renderSelectFilter(
            'stats-v2-landing-wrap',
            'stats-v2-landing',
            meta ? meta.landing_pages : [],
            'All landing pages',
            'landingPageId'
        );
        renderTokenFilter(meta);
        updateAdvancedToggleBadge();
    }

    function renderTokenFilter(meta) {
        const wrap = document.getElementById('stats-v2-token-wrap');
        const valueWrap = document.getElementById('stats-v2-token-value-wrap');
        const sel = document.getElementById('stats-v2-token-param');
        if (!wrap || !sel) return;

        const tokens = (meta && meta.filter_tokens) || [];
        wrap.classList.toggle('hidden', tokens.length === 0);
        if (tokens.length === 0) {
            state.tokenParam = '';
            state.tokenValue = '';
            sel.innerHTML = '<option value="">Any token</option>';
            if (valueWrap) valueWrap.classList.add('hidden');
            return;
        }

        const current = state.tokenParam || '';
        sel.innerHTML = '<option value="">Any token</option>';
        const groups = { traffic_source: 'Traffic tokens', campaign: 'Custom tokens', tracker: 'Tracker vars', core: 'Other' };
        const byGroup = {};
        tokens.forEach((t) => {
            const g = t.group || 'core';
            if (!byGroup[g]) byGroup[g] = [];
            byGroup[g].push(t);
        });
        Object.keys(groups).forEach((g) => {
            const items = byGroup[g];
            if (!items || !items.length) return;
            const og = document.createElement('optgroup');
            og.label = groups[g];
            items.forEach((t) => {
                const opt = document.createElement('option');
                opt.value = t.key;
                opt.textContent = t.label;
                og.appendChild(opt);
            });
            sel.appendChild(og);
        });

        if (current && [...sel.options].some((o) => o.value === current)) {
            sel.value = current;
        } else {
            sel.value = '';
            state.tokenParam = '';
            state.tokenValue = '';
        }

        const showValue = !!state.tokenParam;
        if (valueWrap) valueWrap.classList.toggle('hidden', !showValue);
        const valInput = document.getElementById('stats-v2-token-value');
        if (valInput && state.tokenValue) {
            valInput.value = state.tokenValue;
        }
        if (showValue) {
            loadTokenValues(state.tokenParam);
        }
    }

    async function loadTokenValues(tokenParam) {
        const list = document.getElementById('stats-v2-token-values-list');
        if (!list || !tokenParam) return;
        list.innerHTML = '';
        try {
            const data = await fetchJson({
                campaign_id: state.campaignId,
                date_from: state.dateFrom,
                date_to: state.dateTo,
                action: 'token_values',
                token_param: tokenParam,
            });
            (data.values || []).forEach((v) => {
                const opt = document.createElement('option');
                opt.value = v;
                list.appendChild(opt);
            });
        } catch (e) {
            /* autocomplete optional */
        }
    }

    async function loadCampaignMeta() {
        const meta = await fetchJson({ ...baseParams(), action: 'meta' });
        state.campaignMeta = meta;
        renderMetaFilters(meta);
        return meta;
    }

    function syncUrl() {
        const p = new URLSearchParams(window.location.search);
        p.set('page', 'campaign-stats');
        if (state.campaignAll) {
            p.set('campaign_ids', 'all');
            p.delete('campaign_id');
        } else if (isMultiCampaign()) {
            p.set('campaign_ids', state.campaignIds.join(','));
            p.set('campaign_id', String(state.campaignIds[0] || state.campaignId));
        } else {
            p.set('campaign_id', String(state.campaignId));
            p.delete('campaign_ids');
        }
        p.set('date_from', state.dateFrom);
        p.set('date_to', state.dateTo);
        window.history.replaceState({}, '', '?' + p.toString());
    }

    function getCsrfToken() {
        return (window.KUMA_THEME_CONFIG && window.KUMA_THEME_CONFIG.csrfToken) || '';
    }

    function viewConfigPayload() {
        return {
            dimensions: state.dimensions.slice(),
            columns: state.visibleColumns.slice(),
            density: state.density,
            layout: state.layout,
            showTotals: document.getElementById('stats-v2-show-totals')?.checked !== false,
            trafficSourceId: state.trafficSourceId || null,
            offerId: state.offerId || null,
            landingPageId: state.landingPageId || null,
            tokenParam: state.tokenParam || null,
            tokenValue: state.tokenValue || null,
        };
    }

    function dimensionLabel(key) {
        const found = (state.availableDimensions || []).find((d) => d.key === key);
        if (found && found.label) return found.label;
        return String(key || '').replace(/^(ts:|token:)/, '').replace(/[_-]/g, ' ');
    }

    function syncBreakdownNameHeaders() {
        const head = document.getElementById('stats-v2-breakdown-head');
        if (!head) return;
        head.querySelectorAll('th[data-col^="dim-"]').forEach((th) => th.remove());
        let nameTh = head.querySelector('th[data-col="name"]');
        if (state.layout === 'flat' && state.dimensions.length > 0) {
            if (nameTh) nameTh.remove();
            const frag = document.createDocumentFragment();
            state.dimensions.forEach((key, idx) => {
                const th = document.createElement('th');
                th.dataset.col = 'dim-' + idx;
                th.textContent = dimensionLabel(key);
                frag.appendChild(th);
            });
            head.insertBefore(frag, head.firstChild);
        } else {
            if (!nameTh) {
                nameTh = document.createElement('th');
                nameTh.dataset.col = 'name';
                nameTh.textContent = 'Name';
                head.insertBefore(nameTh, head.firstChild);
            }
        }
    }

    function loadAllSavedViewsLocal() {
        try {
            return JSON.parse(localStorage.getItem(SAVED_VIEWS_KEY) || '{}');
        } catch (e) {
            return {};
        }
    }

    function getSavedViewsLocalForCampaign() {
        const all = loadAllSavedViewsLocal();
        return all[String(state.campaignId)] || [];
    }

    function persistSavedViewsLocalForCampaign(views) {
        const all = loadAllSavedViewsLocal();
        all[String(state.campaignId)] = views;
        localStorage.setItem(SAVED_VIEWS_KEY, JSON.stringify(all));
    }

    async function postSavedViews(action, fields) {
        if (!savedViewsApi) {
            throw new Error('Saved views API not configured');
        }
        const body = new URLSearchParams();
        body.set('action', action);
        body.set('app_csrf', getCsrfToken());
        body.set('campaign_id', String(state.campaignId));
        Object.entries(fields).forEach(([k, v]) => {
            body.set(k, typeof v === 'string' ? v : JSON.stringify(v));
        });
        const res = await fetch(savedViewsApi, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        const data = await res.json();
        if (!data.ok) {
            const err = new Error(data.error || 'Request failed');
            err.status = res.status;
            err.fallback = data.fallback;
            throw err;
        }
        return data.data;
    }

    async function loadSavedViews() {
        if (!savedViewsApi || !state.campaignId) {
            state.savedViewsUseServer = false;
            state.savedViews = getSavedViewsLocalForCampaign();
            return state.savedViews;
        }

        try {
            const u = new URL(savedViewsApi, window.location.origin);
            u.searchParams.set('campaign_id', String(state.campaignId));
            const res = await fetch(u.toString(), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await res.json();
            if (!data.ok) {
                throw new Error(data.error || 'Failed to load saved views');
            }
            state.savedViewsUseServer = true;
            state.savedViews = data.data.views || [];

            const localViews = getSavedViewsLocalForCampaign();
            if (state.savedViews.length === 0 && localViews.length > 0) {
                for (const local of localViews) {
                    try {
                        const saved = await postSavedViews('save', {
                            name: local.name,
                            config: {
                                dimensions: local.dimensions,
                                columns: local.columns,
                                density: local.density,
                                showTotals: local.showTotals,
                                trafficSourceId: local.trafficSourceId || null,
                                offerId: local.offerId || null,
                                landingPageId: local.landingPageId || null,
                                tokenParam: local.tokenParam || null,
                                tokenValue: local.tokenValue || null,
                            },
                        });
                        if (saved.view) {
                            state.savedViews.push(saved.view);
                        }
                    } catch (e) {
                        if (e.status === 409) {
                            continue;
                        }
                    }
                }
                if (state.savedViews.length > 0) {
                    localStorage.removeItem(SAVED_VIEWS_KEY);
                }
            }

            return state.savedViews;
        } catch (e) {
            state.savedViewsUseServer = false;
            state.savedViews = getSavedViewsLocalForCampaign();
            return state.savedViews;
        }
    }

    function getSavedViewsForCampaign() {
        return state.savedViews;
    }

    function renderSavedViewSelect() {
        const sel = document.getElementById('stats-v2-saved-view');
        if (!sel) return;
        const current = sel.value;
        sel.innerHTML = '<option value="">Saved views…</option>';
        getSavedViewsForCampaign().forEach((view) => {
            const opt = document.createElement('option');
            opt.value = String(view.id);
            opt.textContent = view.name;
            sel.appendChild(opt);
        });
        if (current && [...sel.options].some((o) => o.value === current)) {
            sel.value = current;
        }
    }

    function applyAdvancedFiltersFromView(view) {
        const keys = [
            ['trafficSourceId', 'stats-v2-traffic-source'],
            ['offerId', 'stats-v2-offer'],
            ['landingPageId', 'stats-v2-landing'],
        ];
        keys.forEach(([key, selId]) => {
            const sel = document.getElementById(selId);
            const val = view[key] || null;
            state[key] = val;
            if (sel) sel.value = val ? String(val) : '';
        });
        state.tokenParam = view.tokenParam || '';
        state.tokenValue = view.tokenValue || '';
        const tokenSel = document.getElementById('stats-v2-token-param');
        const tokenVal = document.getElementById('stats-v2-token-value');
        if (tokenSel) tokenSel.value = state.tokenParam;
        if (tokenVal) tokenVal.value = state.tokenValue;
        const valueWrap = document.getElementById('stats-v2-token-value-wrap');
        if (valueWrap) valueWrap.classList.toggle('hidden', !state.tokenParam);
        if (state.tokenParam) {
            loadTokenValues(state.tokenParam);
        }
        updateAdvancedToggleBadge();
    }

    function viewHasAdvancedFilters(view) {
        return !!(view.trafficSourceId || view.offerId || view.landingPageId
            || (view.tokenParam && view.tokenValue));
    }

    function applySavedView(view) {
        state.dimensions = Array.isArray(view.dimensions) ? view.dimensions.slice() : ['offer'];
        state.visibleColumns = ensureColumnOrder(
            Array.isArray(view.columns) && view.columns.length
                ? view.columns.slice()
                : defaultColumns.slice()
        );
        state.density = view.density || 'comfortable';
        state.layout = view.layout === 'flat' ? 'flat' : 'nested';
        const showTotals = document.getElementById('stats-v2-show-totals');
        if (showTotals) {
            showTotals.checked = view.showTotals !== false;
        }
        applyAdvancedFiltersFromView(view);
        document.getElementById('stats-v2-density').value = state.density;
        const layoutSel = document.getElementById('stats-v2-layout');
        if (layoutSel) layoutSel.value = state.layout;
        document.getElementById('stats-v2-breakdown-table').classList.toggle('density-compact', state.density === 'compact');
        localStorage.setItem('stats_v2_density', state.density);
        renderDimensionTags();
        populateDimensionSelect();
        syncBreakdownNameHeaders();
        applyColumnVisibility();
        savePrefs();
        syncDimensionPresetActiveState();
        if (viewHasAdvancedFilters(view)) {
            scheduleRefreshAll();
        }
    }

    function setBreakdownLoading(loading) {
        state.breakdownLoading = loading;
        const btn = document.getElementById('stats-v2-run-report');
        if (btn) {
            btn.disabled = loading;
            btn.textContent = loading ? 'Loading…' : 'Run Report';
        }
    }

    function setFiltersRefreshing(loading) {
        state.filtersRefreshing = !!loading;
        const applyBtn = document.getElementById('stats-v2-apply-filters');
        if (applyBtn) {
            applyBtn.disabled = !!loading;
            applyBtn.setAttribute('aria-busy', loading ? 'true' : 'false');
            applyBtn.textContent = loading ? 'Loading…' : 'Apply';
            applyBtn.classList.toggle('is-loading', !!loading);
        }
        document.querySelectorAll('.stats-v2-presets [data-preset]').forEach((btn) => {
            btn.disabled = !!loading;
        });
    }

    function readAdvancedFiltersFromDom() {
        const readSel = (selId, stateKey) => {
            const sel = document.getElementById(selId);
            if (sel && !sel.closest('.hidden')) {
                const v = sel.value;
                state[stateKey] = v ? parseInt(v, 10) : null;
            }
        };
        readSel('stats-v2-traffic-source', 'trafficSourceId');
        readSel('stats-v2-offer', 'offerId');
        readSel('stats-v2-landing', 'landingPageId');
        const tokenSel = document.getElementById('stats-v2-token-param');
        const tokenVal = document.getElementById('stats-v2-token-value');
        if (tokenSel && !tokenSel.closest('.hidden')) {
            state.tokenParam = tokenSel.value || '';
        }
        if (tokenVal && !tokenVal.closest('.hidden')) {
            state.tokenValue = (tokenVal.value || '').trim();
        }
        if (!state.tokenParam) {
            state.tokenValue = '';
        }
        updateAdvancedToggleBadge();
    }

    function readCampaignScopeFromDom() {
        if (isMultiCampaign()) {
            // Multi scope is owned by combine panel / state — don't overwrite from single select.
            const sel = document.getElementById('stats-v2-campaign');
            if (sel && state.campaignId > 0) {
                sel.value = String(state.campaignId);
            }
            return;
        }
        const sel = document.getElementById('stats-v2-campaign');
        const id = sel ? (parseInt(sel.value, 10) || 0) : 0;
        state.campaignAll = false;
        state.campaignId = id;
        state.campaignIds = id > 0 ? [id] : [];
    }

    function syncCombineCheckboxesFromState() {
        const allCb = document.getElementById('stats-v2-campaign-all');
        if (allCb) {
            allCb.checked = !!state.campaignAll;
        }
        const selected = new Set((state.campaignIds || []).map(String));
        document.querySelectorAll('.stats-v2-combine-cb').forEach((cb) => {
            cb.disabled = !!state.campaignAll;
            cb.checked = !!state.campaignAll || selected.has(cb.value);
        });
    }

    function openCombinePanel() {
        const panel = document.getElementById('stats-v2-combine-panel');
        if (!panel) return;
        syncCombineCheckboxesFromState();
        const search = document.getElementById('stats-v2-combine-search');
        if (search) search.value = '';
        filterCombineList('');
        panel.classList.remove('hidden');
        panel.hidden = false;
        if (search) search.focus();
    }

    function closeCombinePanel() {
        const panel = document.getElementById('stats-v2-combine-panel');
        if (!panel) return;
        panel.classList.add('hidden');
        panel.hidden = true;
    }

    function filterCombineList(query) {
        const q = (query || '').trim().toLowerCase();
        document.querySelectorAll('.stats-v2-combine-item').forEach((item) => {
            const name = item.getAttribute('data-campaign-name') || '';
            const id = item.getAttribute('data-campaign-id') || '';
            const match = !q || name.includes(q) || id.includes(q) || (`#${id}`).includes(q);
            item.classList.toggle('hidden', !match);
        });
    }

    function applyCombineSelectionFromPanel() {
        const allCb = document.getElementById('stats-v2-campaign-all');
        if (allCb && allCb.checked) {
            state.campaignAll = true;
            state.campaignIds = [];
            const sel = document.getElementById('stats-v2-campaign');
            state.campaignId = sel ? (parseInt(sel.value, 10) || state.campaignId || 0) : state.campaignId;
            return;
        }
        const selected = Array.from(document.querySelectorAll('.stats-v2-combine-cb:checked'))
            .map((cb) => parseInt(cb.value, 10))
            .filter((n) => n > 0);
        if (!selected.length) {
            const sel = document.getElementById('stats-v2-campaign');
            const one = sel ? (parseInt(sel.value, 10) || 0) : 0;
            state.campaignAll = false;
            state.campaignId = one;
            state.campaignIds = one > 0 ? [one] : [];
            return;
        }
        state.campaignAll = false;
        state.campaignIds = selected;
        state.campaignId = selected[0];
        const sel = document.getElementById('stats-v2-campaign');
        if (sel) {
            sel.value = String(state.campaignId);
        }
    }

    function updateMultiCampaignLabel() {
        const label = document.getElementById('stats-v2-campaign-multi-label');
        if (!label) return;
        if (state.campaignAll) {
            label.textContent = 'All campaigns';
            return;
        }
        const n = (state.campaignIds || []).length;
        label.textContent = n === 1 ? '1 campaign combined' : `${n} campaigns combined`;
    }

    function applyMultiCampaignUi() {
        const multi = isMultiCampaign();
        document.body.classList.toggle('stats-v2-multi-campaign', multi);
        const singleWrap = document.getElementById('stats-v2-campaign-single-wrap');
        const multiWrap = document.getElementById('stats-v2-campaign-multi-wrap');
        if (singleWrap) singleWrap.classList.toggle('hidden', multi);
        if (multiWrap) multiWrap.classList.toggle('hidden', !multi);
        updateMultiCampaignLabel();

        const savedWrap = document.getElementById('stats-v2-saved-views-wrap');
        if (multi) {
            const tokenWrap = document.getElementById('stats-v2-token-wrap');
            const tokenValueWrap = document.getElementById('stats-v2-token-value-wrap');
            if (tokenWrap) tokenWrap.classList.add('hidden');
            if (tokenValueWrap) tokenValueWrap.classList.add('hidden');
            state.tokenParam = '';
            state.tokenValue = '';
            if (savedWrap) savedWrap.classList.add('hidden');
            if (state.tab === 'funnel') {
                setTab('overview');
            }
            const allowed = new Set(['campaign', 'date', 'week', 'day_of_week', 'hour', 'offer', 'landing']);
            if (!state.dimensions.length || state.dimensions.some((d) => !allowed.has(d)) || state.dimensions.length > 1) {
                state.dimensions = ['campaign'];
            }
        } else if (savedWrap) {
            savedWrap.classList.remove('hidden');
        }
        syncFunnelTabVisibility();
    }

    function readFiltersFromDom() {
        readCampaignScopeFromDom();
        state.dateFrom = document.getElementById('stats-v2-date-from').value;
        state.dateTo = document.getElementById('stats-v2-date-to').value;
        readAdvancedFiltersFromDom();
        applyMultiCampaignUi();
        syncUrl();
    }

    const DIMENSION_PRESETS = [
        {
            group: 'Essentials',
            items: [
                { value: 'offer', label: 'By offer' },
                { value: 'landing', label: 'By landing page' },
                { value: 'landing,offer', label: 'Landing → Offer' },
                { value: 'offer,landing', label: 'Offer → Landing' },
                { value: 'date', label: 'By date' },
                { value: 'hour', label: 'By hour' },
                { value: 'week', label: 'By week' },
                { value: 'day_of_week', label: 'By day of week' },
                { value: 'offer,date', label: 'Offer → Date' },
                { value: 'offer,hour', label: 'Offer → Hour' },
                { value: 'offer,week', label: 'Offer → Week' },
                { value: 'offer,day_of_week', label: 'Offer → Day of week' },
                { value: 'landing,date', label: 'Landing → Date' },
                { value: 'landing,hour', label: 'Landing → Hour' },
                { value: 'ad_name,hour', label: 'Ad → Hour' },
                { value: 'hour,ad_name', label: 'Hour → Ad' },
            ],
        },
        {
            group: 'Audience',
            items: [
                { value: 'country', label: 'By country' },
                { value: 'offer,country', label: 'Offer → Country' },
                { value: 'landing,country', label: 'Landing → Country' },
                { value: 'device', label: 'By device' },
                { value: 'offer,device', label: 'Offer → Device' },
                { value: 'os', label: 'By OS' },
                { value: 'country,device', label: 'Country → Device' },
                { value: 'region', label: 'By state / region' },
            ],
        },
        {
            group: 'Ads & traffic',
            items: [
                { value: 'adset_name', label: 'By ad set' },
                { value: 'ad_name', label: 'By ad' },
                { value: 'placement', label: 'By placement' },
                { value: 'adset_name,ad_name', label: 'Ad set → Ad' },
                { value: 'adset_name,offer', label: 'Ad set → Offer' },
                { value: 'ad_name,offer', label: 'Ad → Offer' },
                { value: 'placement,offer', label: 'Placement → Offer' },
                { value: 'adset_name,landing', label: 'Ad set → Landing' },
                { value: 'campaign_name', label: 'By TS campaign' },
                { value: 'source', label: 'By site source' },
                { value: 'keyword', label: 'By keyword' },
                { value: 'keyword,offer', label: 'Keyword → Offer' },
            ],
        },
    ];

    function populateDimensionPresets() {
        const sel = document.getElementById('stats-v2-dim-preset');
        if (!sel) return;

        const available = new Set(state.availableDimensions.map((d) => d.key));
        const current = state.dimensions.join(',');
        sel.innerHTML = '';

        const custom = document.createElement('option');
        custom.value = '';
        custom.textContent = 'Custom…';
        sel.appendChild(custom);

        DIMENSION_PRESETS.forEach((group) => {
            const usable = group.items.filter((item) => {
                const dims = item.value.split(',').map((s) => s.trim()).filter(Boolean);
                return dims.length > 0 && dims.every((d) => available.has(d));
            });
            if (!usable.length) return;

            const og = document.createElement('optgroup');
            og.label = group.group;
            usable.forEach((item) => {
                const opt = document.createElement('option');
                opt.value = item.value;
                opt.textContent = item.label;
                og.appendChild(opt);
            });
            sel.appendChild(og);
        });

        const match = Array.from(sel.options).some((opt) => opt.value === current);
        sel.value = match ? current : '';
    }

    function syncDimensionPresetActiveState() {
        const presetSelect = document.getElementById('stats-v2-dim-preset');
        if (!presetSelect) return;
        const current = state.dimensions.join(',');
        const match = Array.from(presetSelect.options).some((opt) => opt.value === current);
        presetSelect.value = match ? current : '';
    }

    function applyDimensionPreset(raw) {
        const dims = raw.split(',').map((s) => s.trim()).filter(Boolean);
        const available = new Set(state.availableDimensions.map((d) => d.key));
        const filtered = dims.filter((d) => available.has(d));
        if (filtered.length === 0) return;
        state.dimensions = filtered;
        renderDimensionTags();
        populateDimensionSelect();
        savePrefs();
        syncDimensionPresetActiveState();
    }

    async function loadSummary() {
        const kpi = document.getElementById('stats-v2-kpi');
        kpi.innerHTML = Array(8).fill('<div class="stats-v2-kpi-card skeleton"></div>').join('');

        const requests = [fetchJson({ ...baseParams(), action: 'summary' })];
        let priorRange = null;
        if (state.comparePeriod) {
            priorRange = priorPeriod(state.dateFrom, state.dateTo);
            requests.push(fetchJson({
                ...baseParams(),
                action: 'summary',
                date_from: priorRange.from,
                date_to: priorRange.to,
            }));
        }

        const results = await Promise.all(requests);
        const data = results[0];
        const compareData = results[1] || null;

        const items = [
            { key: 'visitors', label: 'Visitors', value: data.visitors, compareKey: 'visitors', fmt: (v) => v.toLocaleString(), icon: 'visitors', tone: 'stats-v2-kpi-icon--visitors' },
            { key: 'clicks', label: 'Clicks', value: data.clicks, compareKey: 'clicks', fmt: (v) => v.toLocaleString(), icon: 'clicks', tone: 'stats-v2-kpi-icon--clicks' },
            { key: 'conversions', label: 'Conversions', value: data.conversions, compareKey: 'conversions', fmt: (v) => v.toLocaleString(), icon: 'conversions', tone: 'stats-v2-kpi-icon--conversions' },
            { key: 'optins', label: 'Opt-ins', value: data.optins || 0, compareKey: 'optins', fmt: (v) => v.toLocaleString(), icon: 'conversions', tone: 'stats-v2-kpi-icon--conversions' },
            { key: 'cr', label: 'Conversion Rate', value: data.conversion_rate, compareKey: 'conversion_rate', fmt: fmtPct, icon: 'cr', tone: 'stats-v2-kpi-icon--cr' },
            { key: 'cost', label: 'Cost', value: data.cost, compareKey: 'cost', fmt: fmtMoney, icon: 'cost', tone: 'stats-v2-kpi-icon--cost' },
            { key: 'revenue', label: 'Revenue', value: data.revenue, compareKey: 'revenue', fmt: fmtMoney, icon: 'revenue', tone: 'stats-v2-kpi-icon--revenue' },
            { key: 'profit', label: 'Profit', value: data.profit, compareKey: 'profit', fmt: fmtMoney, signed: true, icon: 'profit', tone: data.profit >= 0 ? 'stats-v2-kpi-icon--profit-pos' : 'stats-v2-kpi-icon--profit-neg' },
            { key: 'roi', label: 'ROI', value: data.roi, compareKey: 'roi', fmt: fmtPct, signed: true, icon: 'roi', tone: 'stats-v2-kpi-icon--roi' },
        ];

        kpi.innerHTML = items.map((item) => {
            let cls = 'stats-v2-kpi-value';
            if (item.signed) {
                cls += Number(item.value) >= 0 ? ' positive' : ' negative';
            }

            let deltaHtml = '';
            if (compareData && item.compareKey) {
                const prev = compareData[item.compareKey];
                const deltaStr = fmtDelta(item.value, prev);
                if (deltaStr) {
                    const deltaVal = pctChange(item.value, prev);
                    const deltaCls = deltaVal >= 0 ? 'positive' : 'negative';
                    const periodHint = priorRange ? `${priorRange.from} → ${priorRange.to}` : '';
                    deltaHtml = `<div class="stats-v2-kpi-delta ${deltaCls}" title="vs prior period ${periodHint}">${deltaStr}</div>`;
                }
            }

            const tone = item.key === 'profit'
                ? (Number(item.value) >= 0 ? 'stats-v2-kpi-icon--profit-pos' : 'stats-v2-kpi-icon--profit-neg')
                : item.tone;

            return `<div class="stats-v2-kpi-card">
                <div class="stats-v2-kpi-head">${kpiIconHtml(item.icon, tone)}<span class="stats-v2-kpi-label">${item.label}</span></div>
                <div class="${cls}">${item.fmt(item.value)}</div>${deltaHtml}
            </div>`;
        }).join('');

        renderOverviewEfficiency(data);

        return data;
    }

    function visitorsOf(row) {
        if (row.visitors != null && row.visitors !== '') return Number(row.visitors) || 0;
        return Number(row.clicks) || 0;
    }

    function clicksOf(row) {
        if (row.action_clicks != null && row.action_clicks !== '') return Number(row.action_clicks) || 0;
        if (row.visitors != null && row.visitors !== '') return Number(row.clicks) || 0;
        return (Number(row.lp_clicks) || 0) + (Number(row.direct_clicks) || 0);
    }

    function rateTds(visitors, actionClicks, lpOnly, cost, revenue) {
        const cpc = actionClicks > 0 ? cost / actionClicks : 0;
        const epc = actionClicks > 0 ? revenue / actionClicks : 0;
        const cpm = visitors > 0 ? (cost / visitors) * 1000 : 0;
        const ecpm = visitors > 0 ? (revenue / visitors) * 1000 : 0;
        return `<td class="num" data-col="lp_only">${Number(lpOnly || 0).toLocaleString()}</td>
            <td class="num" data-col="cpc">${fmtRate(cpc)}</td>
            <td class="num" data-col="cpm">${fmtRate(cpm)}</td>
            <td class="num" data-col="ecpm">${fmtRate(ecpm)}</td>
            <td class="num" data-col="epc">${fmtRate(epc)}</td>`;
    }

    function metricCsvValue(row, col) {
        const visitors = visitorsOf(row);
        const actionClicks = clicksOf(row);
        const cost = Number(row.cost) || 0;
        const revenue = Number(row.revenue) || 0;
        switch (col) {
            case 'visitors': return visitors;
            case 'lp_only': return Number(row.lp_clicks) || 0;
            case 'lp_clicks': return actionClicks;
            case 'ctr': return row.ctr != null ? row.ctr : rowCtr(row);
            case 'cpc': return actionClicks > 0 ? cost / actionClicks : 0;
            case 'cpm': return visitors > 0 ? (cost / visitors) * 1000 : 0;
            case 'ecpm': return visitors > 0 ? (revenue / visitors) * 1000 : 0;
            case 'epc': return actionClicks > 0 ? revenue / actionClicks : 0;
            case 'conversions': return row.conversions;
            case 'optins': return row.optins || 0;
            case 'cr': return row.conversion_rate;
            case 'cost': return row.cost;
            case 'revenue': return row.revenue;
            case 'profit': return row.profit;
            case 'roi': return row.roi;
            case 'bot_pct': return row.bot_pct != null ? row.bot_pct : 0;
            case 'bot_clicks': return row.bot_clicks || 0;
            case 'meta_impressions':
            case 'meta_reach':
            case 'meta_clicks':
            case 'meta_ctr':
            case 'meta_cpc':
            case 'meta_cpm':
            case 'meta_spend':
                return row[col] == null || row[col] === '' ? '' : row[col];
            default: return '';
        }
    }

    function persistReportColumns() {
        savePrefs();
        const cfg = window.KUMA_UI_PREFS_CONFIG;
        if (!window.KumaUiPrefs || !cfg) return;
        const payload = { stats: state.visibleColumns.slice() };
        const dash = window.KumaDashboardColumns && window.KumaDashboardColumns.current
            ? window.KumaDashboardColumns.current()
            : null;
        if (Array.isArray(dash) && dash.length) {
            payload.dashboard = dash;
        } else {
            try {
                const localDash = JSON.parse(localStorage.getItem('kuma_dashboard_columns') || 'null');
                if (Array.isArray(localDash) && localDash.length) payload.dashboard = localDash;
            } catch (e) { /* ignore */ }
        }
        window.KumaUiPrefs.saveReportColumns(payload).then((data) => {
            if (!data || !data.ok || !cfg.reportColumns) return;
            cfg.reportColumns.hasSaved = true;
            cfg.reportColumns.stats = state.visibleColumns.slice();
            if (data.report_columns && Array.isArray(data.report_columns.dashboard)) {
                cfg.reportColumns.dashboard = data.report_columns.dashboard;
            }
        });
    }

    function syncColumnPicker() {
        const picker = document.getElementById('stats-v2-column-picker');
        if (!picker) return;
        const labels = Array.from(picker.querySelectorAll('label'));
        const byCol = {};
        labels.forEach((label) => {
            const input = label.querySelector('.col-toggle');
            if (!input) return;
            byCol[input.dataset.col] = label;
            if (!label.querySelector('.col-move')) {
                label.insertAdjacentHTML('afterbegin',
                    '<button type="button" class="col-move" data-dir="-1" aria-label="Move earlier">↑</button>' +
                    '<button type="button" class="col-move" data-dir="1" aria-label="Move later">↓</button>'
                );
            }
        });
        const ordered = state.visibleColumns.concat(ALL_METRIC_COLS.filter((col) => !state.visibleColumns.includes(col)));
        ordered.forEach((col) => {
            if (byCol[col]) picker.appendChild(byCol[col]);
        });
        const note = picker.querySelector('.stats-v2-col-note');
        const firstMeta = byCol.meta_impressions;
        if (note && firstMeta) picker.insertBefore(note, firstMeta);
    }

    function moveVisibleColumn(col, dir) {
        const i = state.visibleColumns.indexOf(col);
        const j = i + dir;
        if (i < 0 || j < 0 || j >= state.visibleColumns.length) return;
        const tmp = state.visibleColumns[i];
        state.visibleColumns[i] = state.visibleColumns[j];
        state.visibleColumns[j] = tmp;
        persistReportColumns();
        applyColumnVisibility();
    }

    function applyColumnVisibility() {
        const head = document.getElementById('stats-v2-breakdown-head');
        const dimCols = state.layout === 'flat'
            ? state.dimensions.map((_, idx) => 'dim-' + idx)
            : ['name'];
        if (head) {
            const hidden = ALL_METRIC_COLS.filter((col) => !state.visibleColumns.includes(col));
            const order = dimCols.concat(state.visibleColumns).concat(hidden);
            order.forEach((col) => {
                const th = head.querySelector(`th[data-col="${col}"]`);
                if (th) head.appendChild(th);
            });
            document.querySelectorAll('#stats-v2-breakdown-body tr').forEach((tr) => {
                if (!tr.querySelector('td[data-col]')) return;
                order.forEach((col) => {
                    const td = tr.querySelector(`td[data-col="${col}"]`);
                    if (td) tr.appendChild(td);
                });
            });
        }
        const visible = new Set(state.visibleColumns);
        document.querySelectorAll('#stats-v2-breakdown-head [data-col]').forEach((th) => {
            const col = th.dataset.col;
            if (col === 'name' || (col && col.indexOf('dim-') === 0)) return;
            th.style.display = visible.has(col) ? '' : 'none';
        });
        document.querySelectorAll('#stats-v2-breakdown-body [data-col]').forEach((td) => {
            const col = td.dataset.col;
            if (col === 'name' || (col && col.indexOf('dim-') === 0)) {
                td.style.display = '';
                return;
            }
            td.style.display = visible.has(col) ? '' : 'none';
        });
        document.querySelectorAll('.col-toggle').forEach((cb) => {
            cb.checked = visible.has(cb.dataset.col);
        });
        syncColumnPicker();
    }

    function totalRowHtml(t) {
        const profitCls = t.profit >= 0 ? 'profit-positive' : 'profit-negative';
        const roiCls = roiRowClass(t);
        const visitors = Number(t.visitors ?? 0) || 0;
        const actionClicks = Number(t.clicks ?? ((t.lp_clicks || 0) + (t.direct_clicks || 0))) || 0;
        const lpClicks = Number(t.lp_clicks ?? 0) || 0;
        const ctr = t.ctr != null ? Number(t.ctr) : (visitors > 0 ? (lpClicks / visitors) * 100 : 0);
        const botClicks = Number(t.bot_clicks ?? 0) || 0;
        const botPct = t.bot_pct != null ? Number(t.bot_pct) : (visitors > 0 ? (botClicks / visitors) * 100 : 0);
        const leading = state.layout === 'flat'
            ? state.dimensions.map((_, idx) => (
                idx === 0
                    ? `<td data-col="dim-${idx}">Total</td>`
                    : `<td data-col="dim-${idx}"></td>`
            )).join('')
            : '<td data-col="name"><span class="stats-v2-expand-spacer" aria-hidden="true"></span>Total</td>';
        return `<tr class="total-row${roiCls}">
            ${leading}
            <td class="num" data-col="visitors">${visitors.toLocaleString()}</td>
            <td class="num" data-col="lp_clicks">${actionClicks.toLocaleString()}</td>
            <td class="num" data-col="ctr">${fmtPct(ctr)}</td>
            <td class="num" data-col="conversions">${Number(t.conversions).toLocaleString()}</td>
            <td class="num" data-col="optins">${Number(t.optins || 0).toLocaleString()}</td>
            <td class="num" data-col="cr">${fmtPct(t.conversion_rate)}</td>
            <td class="num" data-col="cost">${fmtMoney(t.cost)}</td>
            <td class="num" data-col="revenue">${fmtMoney(t.revenue)}</td>
            <td class="num" data-col="profit"><span class="${profitCls}">${fmtMoney(t.profit)}</span></td>
            <td class="num" data-col="roi"><span class="${profitCls}">${fmtPct(t.roi)}</span></td>
            <td class="num" data-col="bot_pct">${fmtPct(botPct)}</td>
            <td class="num" data-col="bot_clicks">${botClicks.toLocaleString()}</td>
            ${rateTds(visitors, actionClicks, lpClicks, Number(t.cost) || 0, Number(t.revenue) || 0)}
            ${metaTds(t)}
        </tr>`;
    }

    function exportBreakdownCsv() {
        exportBreakdownCsvAsync().catch((err) => alert(friendlyErrorMessage(err.message || 'Export failed')));
    }

    async function exportBreakdownCsvAsync() {
        if (state.dimensions.length === 0) {
            alert('Add dimensions and run a report first.');
            return;
        }

        const rows = await fetchAllBreakdownRows();
        if (!rows.length) {
            alert('Run a report first to export data.');
            return;
        }

        const dimHeaders = state.layout === 'flat'
            ? state.dimensions.map((key) => dimensionLabel(key))
            : ['Name'];
        const header = dimHeaders.concat(state.visibleColumns.map((col) => COL_LABELS[col] || col));
        const lines = [header.join(',')];
        rows.forEach((r) => {
            const leading = state.layout === 'flat'
                ? state.dimensions.map((key, idx) => {
                    const dv = (r.dim_values || [])[idx];
                    return dv ? (dv.name || dv.key || '') : (idx === 0 ? (r.name || '') : '');
                })
                : [r.name];
            const cells = leading.concat(state.visibleColumns.map((col) => metricCsvValue(r, col)));
            lines.push(cells.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(','));
        });
        const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `campaign-stats-${state.campaignId}-${state.dateFrom}-${state.dateTo}.csv`;
        a.click();
    }

    async function fetchAllBreakdownRows() {
        const all = [];
        let page = 1;
        let total = 0;
        const sortParams = breakdownSortParams();

        do {
            const data = await fetchJson({
                ...baseParams(),
                action: 'breakdown',
                dimensions: state.dimensions.join(','),
                parent_path: '[]',
                layout: state.layout,
                page,
                per_page: 200,
                sort: sortParams.sort,
                order: sortParams.order,
                meta_delivery: wantsMetaDelivery() ? '1' : '0',
            });
            total = data.total ?? 0;
            (data.rows || []).forEach((row) => {
                all.push({
                    name: row.name || row.group,
                    dim_values: row.dim_values || [],
                    clicks: row.clicks,
                    lp_clicks: row.lp_clicks,
                    action_clicks: row.action_clicks,
                    direct_clicks: row.direct_clicks,
                    ctr: row.ctr != null ? row.ctr : rowCtr(row),
                    conversions: row.conversions,
                    optins: row.optins || 0,
                    conversion_rate: row.conversion_rate,
                    cost: row.cost,
                    revenue: row.revenue,
                    profit: row.profit,
                    roi: row.roi,
                    bot_pct: row.bot_pct != null ? row.bot_pct : 0,
                    bot_clicks: row.bot_clicks || 0,
                    meta_impressions: row.meta_impressions,
                    meta_reach: row.meta_reach,
                    meta_clicks: row.meta_clicks,
                    meta_ctr: row.meta_ctr,
                    meta_cpc: row.meta_cpc,
                    meta_cpm: row.meta_cpm,
                    meta_spend: row.meta_spend,
                });
            });
            page += 1;
        } while (all.length < total);

        return all;
    }

    function renderOverviewEfficiency(data) {
        const el = document.getElementById('stats-v2-overview-efficiency');
        if (!el) return;

        const clicks = Number(data.clicks) || 0;
        const lpClicks = Number(data.lp_clicks) || 0;
        const visitors = Number(data.visitors) || 0;
        const conversions = Number(data.conversions) || 0;
        const cost = Number(data.cost) || 0;
        const revenue = Number(data.revenue) || 0;
        const profit = Number(data.profit) || 0;

        const fmtRatio = (num) => (Number.isFinite(num) ? num.toFixed(2) + 'x' : '—');

        const metrics = [
            {
                label: 'CPC',
                sub: 'Cost per click',
                value: clicks > 0 ? fmtRate(cost / clicks) : '—',
                icon: 'cpc',
                tone: 'stats-v2-kpi-icon--cost',
            },
            {
                label: 'EPC',
                sub: 'Earnings per click',
                value: clicks > 0 ? fmtRate(revenue / clicks) : '—',
                icon: 'epc',
                tone: 'stats-v2-kpi-icon--revenue',
            },
            {
                label: 'CPA',
                sub: 'Cost per conversion',
                value: conversions > 0 ? fmtRate(cost / conversions) : '—',
                icon: 'cpa',
                tone: 'stats-v2-kpi-icon--conversions',
            },
            {
                label: 'RPV',
                sub: 'Revenue per visitor',
                value: visitors > 0 ? fmtRate(revenue / visitors) : '—',
                icon: 'rpv',
                tone: 'stats-v2-kpi-icon--visitors',
            },
            {
                label: 'CPV',
                sub: 'Cost per visitor',
                value: visitors > 0 ? fmtRate(cost / visitors) : '—',
                icon: 'cpv',
                tone: 'stats-v2-kpi-icon--cost',
            },
            {
                label: 'PPV',
                sub: 'Profit per visitor',
                value: visitors > 0 ? fmtRate(profit / visitors) : '—',
                icon: 'epv',
                tone: profit >= 0 ? 'stats-v2-kpi-icon--profit-pos' : 'stats-v2-kpi-icon--profit-neg',
                valueClass: profit >= 0 ? 'profit-positive' : 'profit-negative',
            },
            {
                label: 'ROAS',
                sub: 'Return on ad spend',
                value: cost > 0 ? fmtRatio(revenue / cost) : '—',
                icon: 'roas',
                tone: 'stats-v2-kpi-icon--roi',
            },
            {
                label: 'LP CTR',
                sub: 'Visitor → LP click rate',
                value: visitors > 0 ? fmtPct((lpClicks / visitors) * 100) : '—',
                icon: 'lpctr',
                tone: 'stats-v2-kpi-icon--cr',
            },
            {
                label: 'Profit / Click',
                sub: 'Net per action click',
                value: clicks > 0 ? fmtRate(profit / clicks) : '—',
                icon: 'ppclick',
                tone: profit >= 0 ? 'stats-v2-kpi-icon--profit-pos' : 'stats-v2-kpi-icon--profit-neg',
                valueClass: profit >= 0 ? 'profit-positive' : 'profit-negative',
            },
            {
                label: 'Margin',
                sub: 'Profit ÷ revenue',
                value: revenue > 0 ? fmtPct((profit / revenue) * 100) : '—',
                icon: 'margin',
                tone: profit >= 0 ? 'stats-v2-kpi-icon--profit-pos' : 'stats-v2-kpi-icon--profit-neg',
                valueClass: profit >= 0 ? 'profit-positive' : 'profit-negative',
            },
        ];

        el.innerHTML = metrics.map((m) => `
            <div class="stats-v2-efficiency-card">
                <div class="stats-v2-kpi-head">${kpiIconHtml(m.icon, m.tone)}<span class="stats-v2-kpi-label">${m.label}</span></div>
                <div class="stats-v2-efficiency-value${m.valueClass ? ' ' + m.valueClass : ''}">${m.value}</div>
                <div class="stats-v2-efficiency-sub">${m.sub}</div>
            </div>
        `).join('');
    }

    function applyBreakdownSearch() {
        const q = (state.breakdownSearch || '').trim().toLowerCase();
        const tbody = document.getElementById('stats-v2-breakdown-body');
        if (!tbody) return;
        tbody.querySelectorAll('tr[data-row-id]').forEach((tr) => {
            if (!q) {
                tr.style.display = '';
                return;
            }
            const cells = tr.querySelectorAll('[data-col="name"], [data-col^="dim-"]');
            let text = '';
            cells.forEach((cell) => { text += ' ' + (cell.textContent || ''); });
            tr.style.display = text.toLowerCase().includes(q) ? '' : 'none';
        });
    }

    const chartColors = {
        visitors: '#4caf50',
        clicks: '#7b1fa2',
        conversions: '#ff9800',
        cost: '#1976d2',
        revenue: '#2e7d32',
    };

    function isDarkTheme() {
        if (window.KumaTheme && typeof window.KumaTheme.meta === 'function') {
            return window.KumaTheme.meta().base === 'dark';
        }
        return document.documentElement.getAttribute('data-theme-base') === 'dark';
    }

    function chartThemeColors() {
        const root = getComputedStyle(document.documentElement);
        const css = (name, fallback) => {
            const v = root.getPropertyValue(name).trim();
            return v || fallback;
        };
        const dark = isDarkTheme();
        return {
            gridColor: css('--chart-grid', dark ? 'rgba(255,255,255,0.12)' : 'rgba(0,0,0,0.08)'),
            tickColor: css('--chart-tick', dark ? '#9aa0a6' : '#666'),
        };
    }

    function buildChart(canvasId, chartData, selectedMetrics) {
        const canvas = document.getElementById(canvasId);
        if (!canvas || !window.Chart) return null;

        const { gridColor, tickColor } = chartThemeColors();

        const datasets = [];
        selectedMetrics.forEach((key) => {
            if (!chartData.datasets[key]) return;
            datasets.push({
                label: key.charAt(0).toUpperCase() + key.slice(1),
                data: chartData.datasets[key],
                borderColor: chartColors[key] || '#666',
                backgroundColor: 'transparent',
                tension: 0.3,
                yAxisID: key === 'cost' || key === 'revenue' ? 'y1' : 'y',
            });
        });

        return new Chart(canvas, {
            type: 'line',
            data: { labels: chartData.labels, datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    x: {
                        ticks: { color: tickColor },
                        grid: { color: gridColor },
                    },
                    y: {
                        type: 'linear',
                        position: 'left',
                        beginAtZero: true,
                        ticks: { color: tickColor },
                        grid: { color: gridColor },
                    },
                    y1: {
                        type: 'linear',
                        position: 'right',
                        beginAtZero: true,
                        ticks: { color: tickColor },
                        grid: { drawOnChartArea: false, color: gridColor },
                    },
                },
                plugins: {
                    legend: { labels: { color: tickColor } },
                },
            },
        });
    }

    function destroyInsightCharts() {
        ['chartInsightHour', 'chartInsightDow', 'chartMain'].forEach((key) => {
            if (state[key]) {
                try {
                    state[key].destroy();
                } catch (e) {
                    /* ignore */
                }
                state[key] = null;
            }
        });
    }

    function formatInsightMoney(n) {
        const v = Number(n) || 0;
        const sign = v > 0 ? '+' : '';
        return sign + fmtMoney(v);
    }

    function renderInsightHighlights(highlights) {
        const root = document.getElementById('stats-v2-insights-highlights');
        if (!root) return;
        const items = [
            { key: 'best_hour', title: 'Best hour', win: true },
            { key: 'worst_hour', title: 'Worst hour', win: false },
            { key: 'best_day', title: 'Best day', win: true },
            { key: 'worst_day', title: 'Worst day', win: false },
        ];
        root.innerHTML = items.map((item) => {
            const h = highlights?.[item.key];
            if (!h || !h.label) {
                return `<div class="stats-v2-insight-pill stats-v2-insight-pill--muted">${item.title}: —</div>`;
            }
            const cls = item.win ? 'stats-v2-insight-pill--win' : 'stats-v2-insight-pill--lose';
            const metaCls = (Number(h.profit) >= 0) ? 'profit-positive' : 'profit-negative';
            return `<div class="stats-v2-insight-pill ${cls}">
                <span class="stats-v2-insight-pill-label">${item.title}</span>
                <span class="stats-v2-insight-pill-value">${escapeHtml(String(h.label))}</span>
                <span class="stats-v2-insight-pill-meta ${metaCls}">${formatInsightMoney(h.profit)}</span>
            </div>`;
        }).join('');
    }

    function insightBarColors(values, metric) {
        if (metric !== 'profit') {
            return values.map(() => 'rgba(76, 175, 80, 0.75)');
        }
        return values.map((v) => (Number(v) >= 0
            ? 'rgba(46, 125, 50, 0.82)'
            : 'rgba(198, 40, 40, 0.75)'));
    }

    function buildInsightBarChart(canvasId, storeKey, series, metric) {
        const canvas = document.getElementById(canvasId);
        if (!canvas || !window.Chart || !series) return null;
        const { gridColor, tickColor } = chartThemeColors();
        const values = series[metric] || series.visitors || [];
        const labels = series.labels || [];
        if (state[storeKey]) {
            try { state[storeKey].destroy(); } catch (e) { /* ignore */ }
        }
        const isMoney = metric === 'profit' || metric === 'cost' || metric === 'revenue';
        state[storeKey] = new Chart(canvas, {
            type: 'bar',
            data: {
                labels,
                datasets: [{
                    label: metric.charAt(0).toUpperCase() + metric.slice(1),
                    data: values,
                    backgroundColor: insightBarColors(values, metric),
                    borderRadius: 6,
                    maxBarThickness: 28,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 450, easing: 'easeOutQuart' },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => {
                                const v = ctx.parsed.y;
                                return isMoney ? fmtMoney(v) : Number(v).toLocaleString();
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        ticks: { color: tickColor, maxRotation: 45, minRotation: 0, autoSkip: true, maxTicksLimit: 12 },
                        grid: { display: false },
                    },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            color: tickColor,
                            callback: (v) => (isMoney ? fmtMoney(v) : v),
                        },
                        grid: { color: gridColor },
                    },
                },
            },
        });
        return state[storeKey];
    }

    function renderInsightMetricCharts() {
        if (!state.insightsData) return;
        buildInsightBarChart(
            'stats-v2-insight-hour',
            'chartInsightHour',
            state.insightsData.hour,
            state.insightMetrics.hour || 'profit'
        );
        buildInsightBarChart(
            'stats-v2-insight-dow',
            'chartInsightDow',
            state.insightsData.day_of_week,
            state.insightMetrics.day_of_week || 'profit'
        );
    }

    async function loadChartInsights(force) {
        const root = document.getElementById('stats-v2-insights');
        const status = document.getElementById('stats-v2-insights-status');
        if (!state.campaignId) return;
        if (state.insightsLoading) return;
        if (!force && state.insightsData && !state.insightsDirty) {
            resizeChart('chartInsightHour');
            resizeChart('chartInsightDow');
            if (!state.chartMain) {
                await loadChart('stats-v2-chart', 'chartMain');
            } else {
                resizeChart('chartMain');
            }
            return;
        }

        state.insightsLoading = true;
        root?.classList.add('is-loading');
        if (status) {
            status.classList.remove('hidden', 'is-error');
            status.textContent = 'Loading insights…';
        }

        try {
            const data = await fetchJson({ ...baseParams(), action: 'chart_insights' });
            state.insightsData = data;
            state.insightsDirty = false;
            renderInsightHighlights(data.highlights || {});
            renderInsightMetricCharts();
            await loadChart('stats-v2-chart', 'chartMain');
            if (status) {
                status.textContent = '';
                status.classList.add('hidden');
            }
        } catch (err) {
            if (!isAbortError(err)) {
                console.error('[Campaign Stats] chart insights', err);
                if (status) {
                    status.classList.remove('hidden');
                    status.classList.add('is-error');
                    status.textContent = err.message || 'Couldn’t load chart insights';
                }
            }
        } finally {
            state.insightsLoading = false;
            root?.classList.remove('is-loading');
        }
    }

    function invalidateChartInsights() {
        state.insightsDirty = true;
        state.insightsData = null;
        destroyInsightCharts();
        const pills = document.getElementById('stats-v2-insights-highlights');
        if (pills) {
            pills.innerHTML = '<div class="stats-v2-insight-pill stats-v2-insight-pill--muted">Refresh insights when you open Chart…</div>';
        }
    }

    async function loadChart(canvasId, storeKey) {
        const granularity = document.getElementById('stats-v2-chart-granularity')?.value || 'auto';
        const chartData = await fetchJson({ ...baseParams(), action: 'chart', granularity });
        const metricSelector = canvasId === 'stats-v2-overview-chart'
            ? '.overview-chart-metric:checked'
            : '.stats-v2-panel-chart .chart-metric:checked';
        const selected = Array.from(document.querySelectorAll(metricSelector)).map((el) => el.value);
        const uniqueSelected = [...new Set(selected)];
        if (state[storeKey]) {
            state[storeKey].destroy();
        }
        state[storeKey] = buildChart(canvasId, chartData, uniqueSelected.length ? uniqueSelected : ['visitors', 'clicks', 'conversions']);
    }

    async function loadDimensions() {
        state.availableDimensions = await fetchJson({
            campaign_id: state.campaignId,
            action: 'dimensions',
            date_from: state.dateFrom,
            date_to: state.dateTo,
        });
        renderDimensionTags();
        populateDimensionSelect();
        populateDimensionPresets();
        syncDimensionPresetActiveState();
    }

    const DIMENSION_GROUP_LABELS = {
        core: 'Core',
        traffic_source: 'Traffic Source Tokens',
        campaign: 'Campaign Custom Tokens',
        tracker: 'Tracker Variables',
    };

    function populateDimensionSelect() {
        const sel = document.getElementById('stats-v2-add-dimension');
        const used = new Set(state.dimensions);
        sel.innerHTML = '<option value="">+ Add dimension</option>';

        const groups = {};
        state.availableDimensions.forEach((d) => {
            if (used.has(d.key)) {
                return;
            }
            const groupKey = d.group || 'core';
            if (!groups[groupKey]) {
                groups[groupKey] = [];
            }
            groups[groupKey].push(d);
        });

        ['core', 'traffic_source', 'campaign', 'tracker'].forEach((groupKey) => {
            const items = groups[groupKey];
            if (!items || !items.length) {
                return;
            }
            const og = document.createElement('optgroup');
            og.label = DIMENSION_GROUP_LABELS[groupKey] || groupKey;
            items.forEach((d) => {
                const opt = document.createElement('option');
                opt.value = d.key;
                opt.textContent = d.label;
                og.appendChild(opt);
            });
            sel.appendChild(og);
        });
    }

    function renderDimensionTags() {
        const wrap = document.getElementById('stats-v2-dimension-tags');
        wrap.innerHTML = state.dimensions.map((key, idx) => {
            const def = state.availableDimensions.find((d) => d.key === key);
            const label = def ? def.label : key;
            return `<span class="stats-v2-dim-tag" data-idx="${idx}">${label} <button type="button" aria-label="Remove" data-remove="${idx}">&times;</button></span>`;
        }).join('');
        wrap.querySelectorAll('[data-remove]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const i = parseInt(btn.dataset.remove, 10);
                state.dimensions.splice(i, 1);
                renderDimensionTags();
                populateDimensionSelect();
                savePrefs();
                syncDimensionPresetActiveState();
            });
        });
        syncDimensionPresetActiveState();
    }

    function roiRowClass(row) {
        const roi = Number(row.roi);
        if (Number.isNaN(roi) || roi === 0) {
            return '';
        }
        return roi > 0 ? ' row-roi-positive' : ' row-roi-negative';
    }

    function priorPeriod(from, to) {
        const days = daysBetween(from, to);
        const priorEnd = addDays(from, -1);
        const priorStart = addDays(priorEnd, -(days - 1));
        return { from: priorStart, to: priorEnd };
    }

    function pctChange(current, previous) {
        if (previous == null || previous === undefined) {
            return null;
        }
        if (previous === 0) {
            return current === 0 ? 0 : null;
        }
        return ((current - previous) / Math.abs(previous)) * 100;
    }

    function fmtDelta(current, previous) {
        const delta = pctChange(current, previous);
        if (delta == null) {
            return '';
        }
        const sign = delta >= 0 ? '+' : '';
        return `${sign}${delta.toFixed(1)}%`;
    }

    function rowCtr(row) {
        if (row.ctr != null && row.ctr !== '') {
            return Number(row.ctr);
        }
        const visitors = Number(row.clicks) || 0;
        const lpClicks = Number(row.lp_clicks) || 0;
        return visitors > 0 ? (lpClicks / visitors) * 100 : 0;
    }

    function rowHtml(row, level, rowId, hasChildren, expanded) {
        const profitCls = row.profit >= 0 ? 'profit-positive' : 'profit-negative';
        const indent = level > 0 ? 'child-row' : '';
        const roiCls = roiRowClass(row);
        const flat = state.layout === 'flat';
        const expandBtn = (!flat && hasChildren)
            ? `<button type="button" class="expand-btn" data-expand="${rowId}" aria-label="Expand">${expanded ? '▼' : '▶'}</button>`
            : '<span class="stats-v2-expand-spacer" aria-hidden="true"></span>';
        const botPct = row.bot_pct != null ? Number(row.bot_pct) : (Number(row.clicks) > 0 ? ((Number(row.bot_clicks) || 0) / Number(row.clicks)) * 100 : 0);
        const botClicks = Number(row.bot_clicks || 0);
        let leading;
        if (flat) {
            const vals = Array.isArray(row.dim_values) ? row.dim_values : [];
            leading = state.dimensions.map((key, idx) => {
                const dv = vals[idx];
                const text = dv ? (dv.name || dv.key || '') : (idx === 0 ? (row.name || row.group || '') : '');
                return `<td data-col="dim-${idx}" title="${escapeHtml(text)}">${escapeHtml(text)}</td>`;
            }).join('');
        } else {
            leading = `<td data-col="name">${expandBtn}<span class="stats-name-wrap"><span class="stats-row-name">${escapeHtml(row.name || row.group)}</span>${metaEntityControlHtml(row)}</span></td>`;
        }
        return `<tr class="${indent}${roiCls}" data-row-id="${rowId}" data-level="${level}">
            ${leading}
            <td class="num" data-col="visitors">${Number(row.clicks).toLocaleString()}</td>
            <td class="num" data-col="lp_clicks">${Number(row.action_clicks != null ? row.action_clicks : ((row.lp_clicks || 0) + (row.direct_clicks || 0))).toLocaleString()}</td>
            <td class="num" data-col="ctr">${fmtPct(rowCtr(row))}</td>
            <td class="num" data-col="conversions">${Number(row.conversions).toLocaleString()}</td>
            <td class="num" data-col="optins">${Number(row.optins || 0).toLocaleString()}</td>
            <td class="num" data-col="cr">${fmtPct(row.conversion_rate)}</td>
            <td class="num" data-col="cost">${fmtMoney(row.cost)}</td>
            <td class="num" data-col="revenue">${fmtMoney(row.revenue)}</td>
            <td class="num" data-col="profit"><span class="${profitCls}">${fmtMoney(row.profit)}</span></td>
            <td class="num" data-col="roi"><span class="${profitCls}">${fmtPct(row.roi)}</span></td>
            <td class="num" data-col="bot_pct">${fmtPct(botPct)}</td>
            <td class="num" data-col="bot_clicks">${botClicks.toLocaleString()}</td>
            ${rateTds(
                Number(row.clicks) || 0,
                Number(row.action_clicks != null ? row.action_clicks : ((row.lp_clicks || 0) + (row.direct_clicks || 0))) || 0,
                Number(row.lp_clicks) || 0,
                Number(row.cost) || 0,
                Number(row.revenue) || 0
            )}
            ${metaTds(row)}
        </tr>`;
    }

    function metaCell(value, kind) {
        if (value == null || value === '') return '—';
        const n = Number(value);
        if (!Number.isFinite(n)) return '—';
        if (kind === 'int') return Math.round(n).toLocaleString();
        if (kind === 'pct') return fmtPct(n);
        return fmtMoney(n);
    }

    function metaTds(row) {
        return `<td class="num" data-col="meta_impressions">${metaCell(row.meta_impressions, 'int')}</td>`
            + `<td class="num" data-col="meta_reach">${metaCell(row.meta_reach, 'int')}</td>`
            + `<td class="num" data-col="meta_clicks">${metaCell(row.meta_clicks, 'int')}</td>`
            + `<td class="num" data-col="meta_ctr">${metaCell(row.meta_ctr, 'pct')}</td>`
            + `<td class="num" data-col="meta_cpc">${metaCell(row.meta_cpc, 'money')}</td>`
            + `<td class="num" data-col="meta_cpm">${metaCell(row.meta_cpm, 'money')}</td>`
            + `<td class="num" data-col="meta_spend">${metaCell(row.meta_spend, 'money')}</td>`;
    }

    function wantsMetaDelivery() {
        return state.visibleColumns.some((col) => META_COLS.includes(col));
    }

    function prettyMetaStatus(status) {
        const map = {
            ACTIVE: 'Active',
            PAUSED: 'Paused',
            DISAPPROVED: 'Disapproved',
            WITH_ISSUES: 'With issues',
            PENDING_REVIEW: 'In review',
            CAMPAIGN_PAUSED: 'Campaign paused',
            ADSET_PAUSED: 'Ad set paused',
            ARCHIVED: 'Archived',
            DELETED: 'Deleted',
        };
        if (map[status]) {
            return map[status];
        }
        return String(status || '').replace(/_/g, ' ').toLowerCase().replace(/\b\w/g, (c) => c.toUpperCase());
    }

    function metaStatusClass(status) {
        if (status === 'ACTIVE') return 'meta-status meta-status--active';
        if (status === 'PAUSED') return 'meta-status meta-status--paused';
        return 'meta-status';
    }

    function metaEntityControlHtml(row) {
        const id = row.meta_entity_id != null ? String(row.meta_entity_id) : '';
        if (!id) return '';
        const level = row.meta_entity_level === 'ad' ? 'ad' : 'adset';
        const status = String(row.meta_status || '');
        const name = escapeHtml(row.name || row.group || '');
        let html = `<span class="${metaStatusClass(status)}" data-meta-entity="${escapeHtml(id)}" data-meta-level="${level}">${escapeHtml(prettyMetaStatus(status))}</span>`;
        if (status === 'ACTIVE' || status === 'PAUSED') {
            const next = status === 'ACTIVE' ? 'PAUSED' : 'ACTIVE';
            const label = status === 'ACTIVE' ? 'Pause' : 'Activate';
            const whole = level === 'adset' ? 'ad set' : 'ad';
            html += `<button type="button" class="btn btn-sm btn-secondary meta-entity-toggle" data-meta-entity="${escapeHtml(id)}" data-meta-level="${level}" data-next="${next}" data-name="${name}" title="${label} this whole ${whole} in Meta">${label}</button>`;
        }
        return `<span class="meta-entity-control">${html}</span>`;
    }

    function syncMetaControlsNote(enabled) {
        const note = document.getElementById('stats-v2-meta-controls-note');
        if (!note) return;
        note.hidden = !enabled;
    }

    function showStatsNotice(text) {
        const flash = document.getElementById('stats-v2-flash');
        if (!flash) return;
        flash.innerHTML = `<span class="stats-v2-flash-text">${escapeHtml(text)}</span>`
            + `<button type="button" class="stats-v2-flash-dismiss" aria-label="Dismiss">&times;</button>`;
        flash.classList.remove('hidden', 'error');
        flash.classList.add('ok');
        flash.removeAttribute('hidden');
        const btn = flash.querySelector('.stats-v2-flash-dismiss');
        if (btn) {
            btn.addEventListener('click', clearStatsFlash, { once: true });
        }
    }

    function paintMetaControl(entityId, level, status) {
        const next = status === 'ACTIVE' ? 'PAUSED' : 'ACTIVE';
        const label = status === 'ACTIVE' ? 'Pause' : 'Activate';
        const whole = level === 'adset' ? 'ad set' : 'ad';
        document.querySelectorAll(`[data-meta-entity="${CSS.escape(entityId)}"][data-meta-level="${level}"]`).forEach((el) => {
            if (el.classList.contains('meta-status')) {
                el.className = metaStatusClass(status);
                el.textContent = prettyMetaStatus(status);
            }
            if (el.classList.contains('meta-entity-toggle')) {
                el.textContent = label;
                el.dataset.next = next;
                el.title = `${label} this whole ${whole} in Meta`;
                el.disabled = false;
            }
        });
    }

    async function postMetaEntity(body) {
        const form = new FormData();
        form.append('app_csrf', app.dataset.csrf || '');
        Object.keys(body).forEach((key) => form.append(key, body[key]));
        const res = await fetch(app.dataset.metaApi, { method: 'POST', body: form, credentials: 'same-origin' });
        let data = {};
        try {
            data = await res.json();
        } catch (e) {
            data = {};
        }
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'That change could not be saved.');
        }
        return data;
    }

    function escapeHtml(s) {
        const d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    function breakdownSortParams() {
        if (state.dimensions[0] === 'date' && !state.sortByUser) {
            return { sort: 'group', order: 'asc' };
        }
        return { sort: state.sort, order: state.order };
    }

    function updateSortIndicators() {
        const activeSort = breakdownSortParams().sort;
        const activeOrder = breakdownSortParams().order;
        document.querySelectorAll('#stats-v2-breakdown-head th[data-sort]').forEach((th) => {
            const colSort = th.dataset.sort;
            const mapped = SORTABLE_COLS[th.dataset.col] || colSort;
            const isActive = mapped === activeSort
                || (activeSort === 'clicks' && mapped === 'visitors')
                || (activeSort === 'group' && mapped === 'name')
                || (activeSort === 'conversion_rate' && mapped === 'cr');
            th.classList.toggle('is-sorted', isActive);
            th.setAttribute('aria-sort', isActive ? (activeOrder === 'asc' ? 'ascending' : 'descending') : 'none');
            const indicator = th.querySelector('.sort-indicator');
            if (indicator) {
                indicator.textContent = isActive ? (activeOrder === 'asc' ? ' ▲' : ' ▼') : '';
            }
        });
    }

    function bindSortHeaders() {
        const head = document.getElementById('stats-v2-breakdown-head');
        if (!head || head.dataset.sortBound === '1') return;
        head.dataset.sortBound = '1';

        head.querySelectorAll('th[data-col]').forEach((th) => {
            const col = th.dataset.col;
            const sortKey = SORTABLE_COLS[col];
            if (!sortKey) return;

            th.dataset.sort = sortKey;
            th.classList.add('sortable-col');
            th.setAttribute('role', 'columnheader');
            th.setAttribute('tabindex', '0');
            if (!th.querySelector('.sort-indicator')) {
                const span = document.createElement('span');
                span.className = 'sort-indicator';
                span.setAttribute('aria-hidden', 'true');
                th.appendChild(span);
            }

            const activate = () => {
                const apiSort = sortKey === 'visitors' ? 'clicks'
                    : sortKey === 'cr' ? 'conversion_rate'
                    : sortKey === 'name' ? 'group'
                    : sortKey;
                if (state.sort === apiSort || (apiSort === 'clicks' && state.sort === 'visitors')) {
                    state.order = state.order === 'desc' ? 'asc' : 'desc';
                } else {
                    state.sort = apiSort;
                    state.order = apiSort === 'group' || apiSort === 'name' ? 'asc' : 'desc';
                }
                state.sortByUser = true;
                state.breakdownPage = 1;
                savePrefs();
                updateSortIndicators();
                loadBreakdown();
            };

            th.addEventListener('click', activate);
            th.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    activate();
                }
            });
        });

        updateSortIndicators();
    }

    async function runBreakdown(parentPath, level, tbody, afterRow) {
        const sortParams = breakdownSortParams();
        const flat = state.layout === 'flat';
        if (level === 0) {
            syncBreakdownNameHeaders();
        }
        const params = {
            ...baseParams(),
            action: 'breakdown',
            dimensions: state.dimensions.join(','),
            parent_path: JSON.stringify(flat ? [] : parentPath),
            layout: state.layout,
            page: level === 0 ? state.breakdownPage : 1,
            per_page: state.perPage,
            sort: sortParams.sort,
            order: sortParams.order,
            meta_delivery: wantsMetaDelivery() ? '1' : '0',
        };

        const data = await fetchJson(params);

        const frag = document.createDocumentFragment();
        const dim = data.dimension;
        const hasChildren = flat ? false : !!data.has_children;

        data.rows.forEach((row) => {
            const rowId = 'r-' + level + '-' + Math.random().toString(36).slice(2, 9);
            const path = parentPath.concat([{ dimension: dim, value: row.group_key || row.group }]);
            const tr = document.createElement('tbody');
            tr.innerHTML = rowHtml(row, level, rowId, hasChildren, false);
            const trEl = tr.firstElementChild;
            trEl.dataset.path = JSON.stringify(path);
            frag.appendChild(trEl);
        });

        if (level === 0) {
            syncMetaControlsNote(!!data.meta_controls);
            state.exportRows = data.rows.map((row) => ({
                name: row.name || row.group,
                dim_values: row.dim_values || [],
                clicks: row.clicks,
                lp_clicks: row.lp_clicks,
                ctr: row.ctr != null ? row.ctr : rowCtr(row),
                conversions: row.conversions,
                conversion_rate: row.conversion_rate,
                cost: row.cost,
                revenue: row.revenue,
                profit: row.profit,
                roi: row.roi,
            }));
            tbody.innerHTML = '';
            if (document.getElementById('stats-v2-show-totals').checked && data.totals) {
                tbody.innerHTML = totalRowHtml(data.totals);
            }
            renderPagination(data.total, data.page, data.per_page);
            updateSortIndicators();
        }

        if (afterRow) {
            afterRow.after(...frag.childNodes);
        } else {
            tbody.append(...frag.childNodes);
        }

        applyColumnVisibility();
        if (level === 0) {
            applyBreakdownSearch();
        }

        if (!flat) {
            tbody.querySelectorAll('[data-expand]').forEach((btn) => {
                btn.addEventListener('click', onExpandClick);
            });
        }

        return data;
    }

    function renderPagination(total, page, perPage) {
        const el = document.getElementById('stats-v2-pagination');
        const pages = Math.max(1, Math.ceil(total / perPage));
        const perPageOptions = PER_PAGE_OPTIONS.map((n) =>
            `<option value="${n}"${n === perPage ? ' selected' : ''}>${n}</option>`
        ).join('');
        el.innerHTML = `<span class="stats-v2-pagination-meta">
                Showing page ${page} of ${pages} (${total} rows)
            </span>
            <span class="stats-v2-pagination-controls">
                <label class="stats-v2-per-page" for="stats-v2-per-page">
                    Rows
                    <select id="stats-v2-per-page" aria-label="Rows per page">${perPageOptions}</select>
                </label>
                <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-prev" ${page <= 1 ? 'disabled' : ''}>Prev</button>
                <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-next" ${page >= pages ? 'disabled' : ''}>Next</button>
            </span>`;
        document.getElementById('stats-v2-prev')?.addEventListener('click', () => {
            state.breakdownPage--;
            loadBreakdown();
        });
        document.getElementById('stats-v2-next')?.addEventListener('click', () => {
            state.breakdownPage++;
            loadBreakdown();
        });
        document.getElementById('stats-v2-per-page')?.addEventListener('change', (e) => {
            state.perPage = normalizePerPage(e.target.value);
            state.breakdownPage = 1;
            savePrefs();
            loadBreakdown();
        });
    }

    async function onExpandClick(e) {
        const btn = e.currentTarget;
        const tr = btn.closest('tr');
        const rowId = tr.dataset.rowId;
        const path = JSON.parse(tr.dataset.path || '[]');
        const level = parseInt(tr.dataset.level, 10) + 1;
        const tbody = document.getElementById('stats-v2-breakdown-body');

        if (state.parentStacks[rowId]) {
            removeChildRows(tr);
            delete state.parentStacks[rowId];
            btn.textContent = '▶';
            return;
        }

        btn.textContent = '…';
        try {
            const childRows = [];
            const data = await fetchJson({
                ...baseParams(),
                action: 'breakdown',
                dimensions: state.dimensions.join(','),
                parent_path: JSON.stringify(path),
                page: 1,
                per_page: 100,
            });

            removeChildRows(tr);
            let insertAfter = tr;
            data.rows.forEach((row) => {
                const childId = 'r-' + level + '-' + Math.random().toString(36).slice(2, 9);
                const childPath = path.concat([{ dimension: data.dimension, value: row.group_key || row.group }]);
                const tmp = document.createElement('tbody');
                tmp.innerHTML = rowHtml(row, level, childId, data.has_children, false);
                const childTr = tmp.firstElementChild;
                childTr.dataset.path = JSON.stringify(childPath);
                childTr.dataset.parentRow = rowId;
                childTr.classList.add('child-row');
                insertAfter.after(childTr);
                insertAfter = childTr;
                childRows.push(childTr);
            });

            state.parentStacks[rowId] = childRows;
            tbody.querySelectorAll('[data-expand]').forEach((b) => b.addEventListener('click', onExpandClick));
            btn.textContent = '▼';
            applyColumnVisibility();
            applyBreakdownSearch();
        } catch (err) {
            if (isAbortError(err)) {
                return;
            }
            btn.textContent = '▶';
            showStatsError(err.message);
        }
    }

    function removeChildRows(tr) {
        const rowId = tr.dataset.rowId;
        const tbody = tr.parentElement;
        Array.from(tbody.querySelectorAll(`tr[data-parent-row="${rowId}"]`)).forEach((r) => {
            if (state.parentStacks[r.dataset.rowId]) {
                removeChildRows(r);
                delete state.parentStacks[r.dataset.rowId];
            }
            r.remove();
        });
    }

    async function loadBreakdown() {
        const msg = document.getElementById('stats-v2-breakdown-message');
        const tbody = document.getElementById('stats-v2-breakdown-body');
        msg.textContent = '';
        msg.className = 'stats-v2-message';
        clearStatsFlash();

        if (state.dimensions.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="stats-v2-empty">Add at least one dimension</td></tr>';
            return;
        }

        setBreakdownLoading(true);
        tbody.innerHTML = '<tr><td colspan="9" class="stats-v2-empty">Loading…</td></tr>';
        state.parentStacks = {};

        try {
            await runBreakdown([], 0, tbody, null);
        } catch (err) {
            if (isAbortError(err)) {
                return;
            }
            syncMetaControlsNote(false);
            const text = showStatsError(err.message);
            msg.textContent = text;
            msg.className = 'stats-v2-message stats-v2-breakdown-message error';
            tbody.innerHTML = '<tr><td colspan="9" class="stats-v2-empty">Couldn’t load breakdown</td></tr>';
        } finally {
            setBreakdownLoading(false);
        }
    }

    function resizeChart(storeKey) {
        const chart = state[storeKey];
        if (!chart) return;
        requestAnimationFrame(() => {
            try {
                chart.resize();
            } catch (e) {
                /* chart may have been destroyed */
            }
        });
    }

    let funnelNodePrefix = '';

    function selectedCampaignFlowType() {
        if (isMultiCampaign()) return '';
        const sel = document.getElementById('stats-v2-campaign');
        if (!sel || !sel.selectedOptions || !sel.selectedOptions[0]) return '';
        return sel.selectedOptions[0].getAttribute('data-flow-type') || '';
    }

    function syncFunnelTabVisibility() {
        const tab = document.getElementById('stats-v2-tab-funnel');
        if (!tab) return;
        const isDeep = selectedCampaignFlowType() === 'DeepFunnel';
        tab.classList.toggle('hidden', !isDeep);
        if (!isDeep && state.tab === 'funnel') {
            setTab('overview');
        }
    }

    async function loadFunnelReport() {
        const levelsEl = document.getElementById('stats-v2-funnel-levels');
        const stepsEl = document.getElementById('stats-v2-funnel-steps');
        const pathsEl = document.getElementById('stats-v2-funnel-paths');
        const nodeLabel = document.getElementById('stats-v2-funnel-node-label');
        if (!levelsEl || !stepsEl || !pathsEl) return;
        if (selectedCampaignFlowType() !== 'DeepFunnel') return;

        levelsEl.innerHTML = '<span style="color:#888;">Loading…</span>';
        stepsEl.innerHTML = '';
        pathsEl.innerHTML = '';

        const params = {
            action: 'funnel',
            campaign_id: state.campaignId,
            date_from: state.dateFrom,
            date_to: state.dateTo,
        };
        if (funnelNodePrefix) {
            params.node = funnelNodePrefix;
        }

        try {
            const data = (await fetchJson(params)) || {};
            if (data.error) {
                levelsEl.innerHTML = '<span style="color:#c62828;">' + escapeHtml(data.error) + '</span>';
                return;
            }

            const levels = data.levels || [];
            levelsEl.innerHTML = levels.map((lv) => {
                const label = escapeHtml(lv.label || ('Level ' + lv.level));
                return '<button type="button" class="btn btn-sm btn-secondary df-level-chip" data-level="' + escapeHtml(lv.level) + '" style="text-align:left;">'
                    + '<strong>' + label + '</strong><br>'
                    + '<span style="font-size:11px;">' + (lv.entries || 0) + ' in · ' + (lv.drop_off_pct || 0) + '% drop-off</span>'
                    + '</button>';
            }).join('') || '<span style="color:#888;">No funnel step data in this range.</span>';

            levelsEl.querySelectorAll('.df-level-chip').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const level = btn.getAttribute('data-level');
                    funnelNodePrefix = level === '0' ? 'o:' : (level + ':');
                    loadFunnelReport();
                });
            });

            const steps = data.steps || [];
            let stepsHtml = '<table class="stats-v2-table" style="width:100%;font-size:13px;"><thead><tr>'
                + '<th>Node</th><th>Entries</th><th>Continued</th><th>Drop-off</th><th>Offer clicks</th><th>Conv</th><th>Revenue</th>'
                + '</tr></thead><tbody>';
            steps.forEach((s) => {
                const level = parseInt(s.level, 10);
                const slot = parseInt(s.slot, 10);
                const name = level === 0
                    ? ('Offer slot ' + slot + (s.offer_name ? ' · ' + s.offer_name : ''))
                    : ('L' + level + ' slot ' + slot + (s.landing_page_name ? ' · ' + s.landing_page_name : ''));
                const nodeKey = level === 0 ? ('o:' + slot) : (level + ':' + slot);
                stepsHtml += '<tr>'
                    + '<td><button type="button" class="btn btn-sm btn-outline df-step-chip" data-node="' + escapeHtml(nodeKey) + '">' + escapeHtml(name) + '</button></td>'
                    + '<td>' + (s.entries || 0) + '</td>'
                    + '<td>' + (s.continues || 0) + '</td>'
                    + '<td>' + (s.drop_off || 0) + ' (' + (s.drop_off_pct || 0) + '%)</td>'
                    + '<td>' + (s.offer_clicks || 0) + '</td>'
                    + '<td>' + (s.conversions || 0) + '</td>'
                    + '<td>' + fmtMoney(s.revenue || 0) + '</td>'
                    + '</tr>';
            });
            stepsHtml += '</tbody></table>';
            stepsEl.innerHTML = steps.length ? stepsHtml : '<p style="color:#888;">No steps yet.</p>';
            stepsEl.querySelectorAll('.df-step-chip').forEach((btn) => {
                btn.addEventListener('click', () => {
                    funnelNodePrefix = btn.getAttribute('data-node') || '';
                    loadFunnelReport();
                });
            });

            if (nodeLabel) {
                nodeLabel.textContent = funnelNodePrefix
                    ? ('Paths containing node “' + funnelNodePrefix + '”.')
                    : 'Showing all paths for the date range.';
            }

            const paths = data.paths || [];
            let pathsHtml = '<table class="stats-v2-table" style="width:100%;font-size:13px;"><thead><tr>'
                + '<th>Path</th><th>Visitors</th><th>Offer clicks</th><th>Conv</th><th>CR</th><th>Revenue</th>'
                + '</tr></thead><tbody>';
            paths.forEach((p) => {
                pathsHtml += '<tr>'
                    + '<td>' + escapeHtml(p.path_label || p.path_key) + '</td>'
                    + '<td>' + (p.visitors || 0) + '</td>'
                    + '<td>' + (p.offer_clicks || 0) + '</td>'
                    + '<td>' + (p.conversions || 0) + '</td>'
                    + '<td>' + (p.cr || 0) + '%</td>'
                    + '<td>' + fmtMoney(p.revenue || 0) + '</td>'
                    + '</tr>';
            });
            pathsHtml += '</tbody></table>';
            pathsEl.innerHTML = paths.length ? pathsHtml : '<p style="color:#888;">No path aggregates yet.</p>';
        } catch (err) {
            if (!isAbortError(err)) {
                levelsEl.innerHTML = '<span style="color:#c62828;">' + escapeHtml(err.message || 'Failed to load funnel') + '</span>';
            }
        }
    }

    function setTab(tab) {
        state.tab = tab;
        savePrefs();
        document.querySelectorAll('.stats-v2-tab').forEach((el) => el.classList.toggle('active', el.dataset.tab === tab));
        document.querySelectorAll('.stats-v2-panel').forEach((el) => el.classList.toggle('active', el.dataset.panel === tab));
        if (tab === 'chart') {
            loadChartInsights(false);
        }
        if (tab === 'funnel') {
            loadFunnelReport();
        }
    }

    let refreshGeneration = 0;

    async function refreshAll() {
        const gen = ++refreshGeneration;
        setFiltersRefreshing(true);
        resetRequestAbort();
        clearStatsFlash();
        readFiltersFromDom();
        try {
            await loadCampaignMeta();
            if (gen !== refreshGeneration) {
                return;
            }
            if (!isMultiCampaign()) {
                await loadSavedViews();
                renderSavedViewSelect();
            }
            await loadDimensions();
            applyMultiCampaignUi();
            if (gen !== refreshGeneration) {
                return;
            }
            await loadSummary();
            if (gen !== refreshGeneration) {
                return;
            }
            invalidateChartInsights();
            // Chart is best-effort: KPI summary already succeeded; don't blank the page on chart bind/SQL issues.
            if (!state.chartCollapsed) {
                try {
                    await loadChart('stats-v2-overview-chart', 'chartOverview');
                } catch (chartErr) {
                    if (!isAbortError(chartErr) && gen === refreshGeneration) {
                        console.error('[Campaign Stats] overview chart', chartErr);
                    }
                }
            }
            if (gen !== refreshGeneration) {
                return;
            }
            if (state.tab === 'chart') {
                try {
                    await loadChartInsights(true);
                } catch (chartErr) {
                    if (!isAbortError(chartErr) && gen === refreshGeneration) {
                        showStatsError(chartErr.message || 'Couldn’t load chart');
                    }
                }
            }
            if (gen !== refreshGeneration) {
                return;
            }
            if (state.tab === 'breakdown' && document.getElementById('stats-v2-breakdown-body').querySelector('[data-row-id]')) {
                await loadBreakdown();
            }
            syncFunnelTabVisibility();
            if (state.tab === 'funnel') {
                await loadFunnelReport();
            }
        } catch (err) {
            if (isAbortError(err) || gen !== refreshGeneration) {
                return;
            }
            showStatsError(err.message || 'Failed to refresh stats');
        } finally {
            if (gen === refreshGeneration) {
                setFiltersRefreshing(false);
            }
        }
    }

    let refreshAllTimer = null;
    function scheduleRefreshAll() {
        if (refreshAllTimer) {
            clearTimeout(refreshAllTimer);
        }
        // Immediate feedback so spam-clicks cannot queue more work.
        setFiltersRefreshing(true);
        // Debounce so rapid Apply / filter changes do not stack abandoned server queries.
        refreshAllTimer = setTimeout(() => {
            refreshAllTimer = null;
            refreshAll();
        }, 300);
    }

    document.getElementById('stats-v2-apply-filters').addEventListener('click', () => {
        if (state.filtersRefreshing && refreshAllTimer === null) {
            // Already in-flight (past debounce); ignore extra clicks.
            return;
        }
        scheduleRefreshAll();
    });

    document.getElementById('stats-v2-advanced-toggle')?.addEventListener('click', () => {
        const panel = document.getElementById('stats-v2-advanced-panel');
        const btn = document.getElementById('stats-v2-advanced-toggle');
        const open = panel?.classList.toggle('hidden') === false;
        if (btn) {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    });

    document.getElementById('stats-v2-breakdown-search')?.addEventListener('input', (e) => {
        state.breakdownSearch = e.target.value;
        applyBreakdownSearch();
    });

    document.getElementById('stats-v2-traffic-source')?.addEventListener('change', () => {
        readAdvancedFiltersFromDom();
        scheduleRefreshAll();
    });

    document.getElementById('stats-v2-offer')?.addEventListener('change', () => {
        readAdvancedFiltersFromDom();
        scheduleRefreshAll();
    });

    document.getElementById('stats-v2-landing')?.addEventListener('change', () => {
        readAdvancedFiltersFromDom();
        scheduleRefreshAll();
    });

    document.getElementById('stats-v2-token-param')?.addEventListener('change', (e) => {
        state.tokenParam = e.target.value || '';
        state.tokenValue = '';
        const tokenVal = document.getElementById('stats-v2-token-value');
        if (tokenVal) tokenVal.value = '';
        const valueWrap = document.getElementById('stats-v2-token-value-wrap');
        if (valueWrap) valueWrap.classList.toggle('hidden', !state.tokenParam);
        if (state.tokenParam) {
            loadTokenValues(state.tokenParam);
        }
        updateAdvancedToggleBadge();
    });

    document.getElementById('stats-v2-token-value')?.addEventListener('change', () => {
        readAdvancedFiltersFromDom();
        if (state.tokenParam && state.tokenValue) {
            scheduleRefreshAll();
        }
    });

    document.getElementById('stats-v2-token-value')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            readAdvancedFiltersFromDom();
            if (state.tokenParam && state.tokenValue) {
                scheduleRefreshAll();
            }
        }
    });

    document.getElementById('stats-v2-dim-preset')?.addEventListener('change', (e) => {
        const value = e.target.value || '';
        if (!value) return;
        applyDimensionPreset(value);
    });

    document.querySelectorAll('.stats-v2-presets [data-preset]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (state.filtersRefreshing && refreshAllTimer === null) {
                return;
            }
            const today = appToday || app.dataset.dateTo || '';
            const preset = btn.dataset.preset;
            let from = today;
            let to = today;
            if (preset === 'yesterday') {
                from = to = addDays(today, -1);
            } else if (preset === 'last7') {
                from = addDays(today, -6);
            } else if (preset === 'last30') {
                from = addDays(today, -29);
            }
            document.getElementById('stats-v2-date-from').value = from;
            document.getElementById('stats-v2-date-to').value = to;
            scheduleRefreshAll();
        });
    });

    document.querySelectorAll('.stats-v2-tab').forEach((tab) => {
        tab.addEventListener('click', () => setTab(tab.dataset.tab));
    });

    document.getElementById('stats-v2-funnel-clear-node')?.addEventListener('click', () => {
        funnelNodePrefix = '';
        if (state.tab === 'funnel') {
            loadFunnelReport();
        }
    });

    document.getElementById('stats-v2-add-dimension').addEventListener('change', (e) => {
        const v = e.target.value;
        if (v && !state.dimensions.includes(v)) {
            state.dimensions.push(v);
            renderDimensionTags();
            populateDimensionSelect();
            savePrefs();
            syncDimensionPresetActiveState();
        }
        e.target.value = '';
    });

    document.getElementById('stats-v2-breakdown-body')?.addEventListener('click', async (e) => {
        const btn = e.target.closest('.meta-entity-toggle');
        if (!btn || btn.disabled) return;
        e.preventDefault();
        e.stopPropagation();
        const level = btn.dataset.metaLevel === 'ad' ? 'ad' : 'adset';
        const whole = level === 'adset' ? 'ad set' : 'ad';
        const next = btn.dataset.next === 'ACTIVE' ? 'ACTIVE' : 'PAUSED';
        const verb = next === 'PAUSED' ? 'Pause' : 'Activate';
        const name = btn.dataset.name || ('this ' + whole);
        if (!window.confirm(`${verb} the ${whole} “${name}” in Meta? This applies to the whole ${whole}.`)) {
            return;
        }
        btn.disabled = true;
        try {
            const data = await postMetaEntity({
                campaign_id: String(state.campaignId),
                level,
                entity_id: btn.dataset.metaEntity || '',
                status: next,
            });
            paintMetaControl(btn.dataset.metaEntity || '', level, data.status || next);
            const done = data.status === 'PAUSED' ? 'Paused' : 'Activated';
            const where = data.preview ? ' on this preview campaign. Meta was not called.' : ' in Meta.';
            showStatsNotice(`${done} “${data.name || name}”${where}`);
        } catch (err) {
            btn.disabled = false;
            showStatsError(err.message || 'That change could not be saved.');
        }
    });

    document.getElementById('stats-v2-run-report').addEventListener('click', () => {
        if (state.breakdownLoading) return;
        state.breakdownPage = 1;
        loadBreakdown();
    });

    document.getElementById('stats-v2-save-view')?.addEventListener('click', async () => {
        const name = window.prompt('Name this saved view:', 'My report');
        if (!name || !name.trim()) return;

        if (state.savedViewsUseServer) {
            try {
                const data = await postSavedViews('save', {
                    name: name.trim(),
                    config: viewConfigPayload(),
                });
                if (data.view) {
                    state.savedViews.push(data.view);
                    state.savedViews.sort((a, b) => a.name.localeCompare(b.name));
                    renderSavedViewSelect();
                    document.getElementById('stats-v2-saved-view').value = String(data.view.id);
                }
            } catch (e) {
                alert(e.message || 'Could not save view.');
            }
            return;
        }

        const views = getSavedViewsLocalForCampaign();
        const view = {
            id: 'sv_' + Date.now(),
            name: name.trim(),
            ...viewConfigPayload(),
            created: new Date().toISOString(),
        };
        views.push(view);
        persistSavedViewsLocalForCampaign(views);
        state.savedViews = views;
        renderSavedViewSelect();
        document.getElementById('stats-v2-saved-view').value = view.id;
    });

    document.getElementById('stats-v2-saved-view')?.addEventListener('change', (e) => {
        const id = e.target.value;
        if (!id) return;
        const view = getSavedViewsForCampaign().find((v) => String(v.id) === String(id));
        if (view) {
            applySavedView(view);
        }
    });

    document.getElementById('stats-v2-delete-view')?.addEventListener('click', async () => {
        const sel = document.getElementById('stats-v2-saved-view');
        const id = sel?.value;
        if (!id) {
            alert('Select a saved view to delete.');
            return;
        }

        if (state.savedViewsUseServer) {
            try {
                await postSavedViews('delete', { view_id: id });
                state.savedViews = state.savedViews.filter((v) => String(v.id) !== String(id));
                renderSavedViewSelect();
            } catch (e) {
                alert(e.message || 'Could not delete view.');
            }
            return;
        }

        const views = getSavedViewsLocalForCampaign().filter((v) => String(v.id) !== String(id));
        persistSavedViewsLocalForCampaign(views);
        state.savedViews = views;
        renderSavedViewSelect();
    });

    document.getElementById('stats-v2-density').value = state.density;
    document.getElementById('stats-v2-density').addEventListener('change', (e) => {
        state.density = e.target.value;
        localStorage.setItem('stats_v2_density', state.density);
        document.getElementById('stats-v2-breakdown-table').classList.toggle('density-compact', state.density === 'compact');
    });
    document.getElementById('stats-v2-breakdown-table').classList.toggle('density-compact', state.density === 'compact');

    const layoutSel = document.getElementById('stats-v2-layout');
    if (layoutSel) {
        layoutSel.value = state.layout;
        layoutSel.addEventListener('change', (e) => {
            state.layout = e.target.value === 'flat' ? 'flat' : 'nested';
            savePrefs();
            syncBreakdownNameHeaders();
            if (state.tab === 'breakdown' && state.dimensions.length) {
                state.breakdownPage = 1;
                loadBreakdown();
            }
        });
    }

    document.getElementById('stats-v2-toggle-chart').addEventListener('click', () => {
        state.chartCollapsed = !state.chartCollapsed;
        savePrefs();
        document.getElementById('stats-v2-overview-chart-area').classList.toggle('collapsed', state.chartCollapsed);
        document.getElementById('stats-v2-toggle-chart').textContent = state.chartCollapsed ? 'Expand' : 'Collapse';
        if (!state.chartCollapsed && !state.chartOverview) {
            loadChart('stats-v2-overview-chart', 'chartOverview');
        }
    });

    document.getElementById('stats-v2-customize-columns')?.addEventListener('click', () => {
        document.getElementById('stats-v2-column-picker')?.classList.toggle('hidden');
    });

    document.querySelectorAll('.col-toggle').forEach((cb) => {
        cb.addEventListener('change', () => {
            const col = cb.dataset.col;
            if (cb.checked) {
                if (!state.visibleColumns.includes(col)) state.visibleColumns.push(col);
            } else {
                state.visibleColumns = state.visibleColumns.filter((c) => c !== col);
            }
            if (state.visibleColumns.length === 0) {
                state.visibleColumns = [col];
                cb.checked = true;
            }
            persistReportColumns();
            applyColumnVisibility();
            if (META_COLS.includes(col) && cb.checked && state.campaignId && state.dimensions.length) {
                loadBreakdown();
            }
        });
    });

    document.getElementById('stats-v2-column-picker')?.addEventListener('click', (e) => {
        const btn = e.target.closest('.col-move');
        if (!btn) return;
        e.preventDefault();
        const col = btn.closest('label')?.querySelector('.col-toggle')?.dataset.col;
        moveVisibleColumn(col, Number(btn.dataset.dir));
    });

    document.getElementById('stats-v2-export-csv')?.addEventListener('click', exportBreakdownCsv);

    document.querySelectorAll('.stats-v2-panel-chart .chart-metric').forEach((el) => {
        el.addEventListener('change', () => loadChart('stats-v2-chart', 'chartMain'));
    });
    document.querySelectorAll('.overview-chart-metric').forEach((el) => {
        el.addEventListener('change', () => loadChart('stats-v2-overview-chart', 'chartOverview'));
    });
    document.getElementById('stats-v2-chart-granularity')?.addEventListener('change', () => loadChart('stats-v2-chart', 'chartMain'));

    document.querySelectorAll('.stats-v2-insight-metric-toggle').forEach((group) => {
        group.addEventListener('click', (ev) => {
            const btn = ev.target.closest('.stats-v2-insight-metric');
            if (!btn) return;
            const insight = group.getAttribute('data-insight');
            const metric = btn.getAttribute('data-metric');
            if (!insight || !metric) return;
            group.querySelectorAll('.stats-v2-insight-metric').forEach((b) => b.classList.toggle('is-active', b === btn));
            state.insightMetrics[insight] = metric;
            if (!state.insightsData) return;
            if (insight === 'hour') {
                buildInsightBarChart('stats-v2-insight-hour', 'chartInsightHour', state.insightsData.hour, metric);
            } else if (insight === 'day_of_week') {
                buildInsightBarChart('stats-v2-insight-dow', 'chartInsightDow', state.insightsData.day_of_week, metric);
            }
        });
    });

    if (state.chartCollapsed) {
        document.getElementById('stats-v2-overview-chart-area')?.classList.add('collapsed');
        document.getElementById('stats-v2-toggle-chart').textContent = 'Expand';
    }

    window.addEventListener('kuma-theme-change', () => {
        if (state.chartOverview) {
            loadChart('stats-v2-overview-chart', 'chartOverview');
        }
        if (state.chartMain) {
            loadChart('stats-v2-chart', 'chartMain');
        }
        if (state.insightsData) {
            renderInsightMetricCharts();
        }
    });

    document.getElementById('stats-v2-combine-open')?.addEventListener('click', () => {
        openCombinePanel();
    });
    document.getElementById('stats-v2-combine-edit')?.addEventListener('click', () => {
        openCombinePanel();
    });
    document.getElementById('stats-v2-combine-clear')?.addEventListener('click', () => {
        state.campaignAll = false;
        const sel = document.getElementById('stats-v2-campaign');
        const one = sel ? (parseInt(sel.value, 10) || state.campaignId || 0) : state.campaignId;
        state.campaignId = one;
        state.campaignIds = one > 0 ? [one] : [];
        closeCombinePanel();
        applyMultiCampaignUi();
        syncUrl();
        refreshAll();
    });
    document.getElementById('stats-v2-combine-close')?.addEventListener('click', () => closeCombinePanel());
    document.getElementById('stats-v2-combine-cancel')?.addEventListener('click', () => {
        syncCombineCheckboxesFromState();
        closeCombinePanel();
    });
    document.getElementById('stats-v2-combine-done')?.addEventListener('click', () => {
        applyCombineSelectionFromPanel();
        closeCombinePanel();
        applyMultiCampaignUi();
        syncUrl();
        refreshAll();
    });
    document.getElementById('stats-v2-campaign-all')?.addEventListener('change', (e) => {
        const on = !!e.target.checked;
        document.querySelectorAll('.stats-v2-combine-cb').forEach((cb) => {
            cb.disabled = on;
            if (on) cb.checked = true;
        });
    });
    document.getElementById('stats-v2-combine-search')?.addEventListener('input', (e) => {
        filterCombineList(e.target.value || '');
    });
    document.addEventListener('click', (e) => {
        const panel = document.getElementById('stats-v2-combine-panel');
        const scope = document.getElementById('stats-v2-campaign-scope');
        if (!panel || panel.hidden || !scope) return;
        if (!scope.contains(e.target)) {
            closeCombinePanel();
        }
    });

    syncFunnelTabVisibility();
    applyMultiCampaignUi();
    setTab(state.tab);
    bindSortHeaders();

    const hasCampaignScope = () => state.campaignAll || state.campaignId > 0 || (state.campaignIds && state.campaignIds.length > 0);

    loadCampaignMeta().then(() => loadDimensions()).then(() => {
        if (isMultiCampaign()) return null;
        return loadSavedViews().then(() => renderSavedViewSelect());
    }).then(() => {
        if (!hasCampaignScope()) return;
        return loadSummary();
    }).then(() => {
        if (!hasCampaignScope() || state.chartCollapsed) return;
        return loadChart('stats-v2-overview-chart', 'chartOverview');
    }).then(() => {
        applyColumnVisibility();
        syncFunnelTabVisibility();
        if (state.tab === 'funnel') {
            return loadFunnelReport();
        }
    }).catch((err) => {
        if (isAbortError(err)) {
            return;
        }
        showStatsError(err.message || 'Failed to load stats');
    });
})();
