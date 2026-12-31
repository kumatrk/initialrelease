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
    const ALL_METRIC_COLS = ['visitors', 'lp_only', 'lp_clicks', 'ctr', 'cpc', 'cpv', 'cpm', 'ecpm', 'epc', 'conversions', 'optins', 'cr', 'cost', 'revenue', 'profit', 'roi', 'bot_pct', 'bot_clicks', 'meta_impressions', 'meta_reach', 'meta_clicks', 'meta_ctr', 'meta_cpc', 'meta_cpm', 'meta_spend'];
    const META_COLS = ['meta_impressions', 'meta_reach', 'meta_clicks', 'meta_ctr', 'meta_cpc', 'meta_cpm', 'meta_spend'];
    const COL_LABELS = {
        visitors: 'Visitors',
        lp_only: 'LP clicks',
        lp_clicks: 'Clicks',
        ctr: 'CTR',
        cpc: 'CPC',
        cpv: 'CPV',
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
            funnelView: state.funnelView,
            funnelPathSort: state.funnelPathSort,
            funnelHideZero: state.funnelHideZero,
            funnelMatrixMetric: state.funnelMatrixMetric,
            funnelSankeyMode: state.funnelSankeyMode,
            funnelPathFilter: state.funnelPathFilter,
            funnelSankeyHideExits: state.funnelSankeyHideExits,
            funnelSankeyVolume: state.funnelSankeyVolume,
            funnelSankeySlot: state.funnelSankeySlot,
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
        funnelView: ['flow', 'levels', 'paths'].includes(prefs.funnelView) ? prefs.funnelView : 'flow',
        funnelPathSort: typeof prefs.funnelPathSort === 'string' && prefs.funnelPathSort ? prefs.funnelPathSort : 'revenue',
        funnelHideZero: prefs.funnelHideZero !== false,
        funnelMatrixMetric: typeof prefs.funnelMatrixMetric === 'string' && prefs.funnelMatrixMetric
            ? prefs.funnelMatrixMetric
            : 'drop_off_pct',
        funnelSankeyMode: ['visitors', 'conversions', 'revenue'].includes(prefs.funnelSankeyMode)
            ? prefs.funnelSankeyMode
            : 'visitors',
        funnelPathFilter: ['all', 'offer_reached', 'abandoned', 'converted'].includes(prefs.funnelPathFilter)
            ? prefs.funnelPathFilter
            : 'all',
        // Flow chart readability: hide exits + thin ribbons by default.
        funnelSankeyHideExits: prefs.funnelSankeyHideExits !== false,
        funnelSankeyVolume: ['all', 'hide_thin', 'major'].includes(prefs.funnelSankeyVolume)
            ? prefs.funnelSankeyVolume
            : 'hide_thin',
        funnelSankeySlot: (() => {
            const n = parseInt(prefs.funnelSankeySlot, 10);
            return (n >= 1 && n <= 5) ? n : 0;
        })(),
        funnelPathPage: 1,
        funnelData: null,
        funnelEdge: '',
        funnelMatrixSelection: null,
        funnelExpandedPaths: {},
        funnelInsightCards: [],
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

    const fmtPct = (n) => {
        const num = Number(n);
        if (!Number.isFinite(num)) return '—';
        return num.toFixed(2) + '%';
    };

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
        const throwIfAborted = () => {
            if (signal && signal.aborted) {
                const abortErr = new Error('Aborted');
                abortErr.name = 'AbortError';
                throw abortErr;
            }
        };
        const doFetch = async () => {
            throwIfAborted();
            const res = await fetch(qs(params), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal,
            });
            throwIfAborted();
            const text = await res.text();
            throwIfAborted();
            let data;
            try {
                data = text ? JSON.parse(text) : null;
            } catch (parseErr) {
                // Aborted / killed responses often have empty or truncated bodies.
                throwIfAborted();
                const snippet = String(text || '').replace(/\s+/g, ' ').trim().slice(0, 80);
                const err = new Error(
                    snippet
                        ? ('Bad stats response (' + res.status + '): ' + snippet)
                        : ('Bad stats response (' + res.status + ')')
                );
                err.name = 'StatsParseError';
                err.status = res.status;
                throw err;
            }
            if (!data || typeof data !== 'object') {
                throwIfAborted();
                const err = new Error('Empty stats response (' + res.status + ')');
                err.name = 'StatsParseError';
                err.status = res.status;
                throw err;
            }
            return { res, data };
        };

        // ReportingConcurrencyGuard only allows 2 heavy reports at once. Overview
        // chart + breakdown clicks collide often — retry busy with backoff.
        let res;
        let data;
        const maxBusyAttempts = 6;
        for (let attempt = 0; attempt < maxBusyAttempts; attempt++) {
            ({ res, data } = await doFetch());
            if (!(data && data.busy)) {
                break;
            }
            if (attempt === maxBusyAttempts - 1) {
                break;
            }
            await new Promise((r) => setTimeout(r, 400 + attempt * 350));
            throwIfAborted();
        }
        if (data && data.busy) {
            throw new Error(data.error || 'Server is busy running other reports. Wait a moment and try again.');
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
        if (/busy running other reports|Server is busy/i.test(msg)) {
            return 'Server is busy running other reports. Wait a moment and try again.';
        }
        if (/Invalid group_by|not available for this campaign|not valid for this campaign/i.test(msg)) {
            const m = msg.match(/Invalid group_by '([^']+)'/i);
            const key = m ? m[1] : 'That dimension';
            return key + ' is not available for this campaign’s traffic source. Remove it and run again.';
        }
        if (/StatsParseError|Bad stats response|Empty stats response|Unexpected token|is not valid JSON|Failed to execute 'json'/i.test(msg)) {
            return 'Couldn’t read the stats response. Wait a second and run the report again.';
        }
        if (/sql_mode|only_full_group_by|SQLSTATE|mysqli|GROUP BY clause|syntax error|Query failed|max_statement_time/i.test(msg)) {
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
        syncEditCampaignButton();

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

    function syncEditCampaignButton() {
        const editBtn = document.getElementById('stats-v2-edit-campaign');
        if (!editBtn) return;
        const multi = isMultiCampaign();
        // Prefer the dropdown's current value so Edit tracks the selected campaign
        // immediately, even before Apply refreshes stats / state.campaignId.
        const sel = document.getElementById('stats-v2-campaign');
        const selectedId = sel ? (parseInt(sel.value, 10) || 0) : 0;
        const id = !multi && selectedId > 0
            ? selectedId
            : (state.campaignId > 0 ? state.campaignId : 0);
        if (multi || !id) {
            editBtn.classList.add('hidden');
            editBtn.hidden = true;
            editBtn.setAttribute('aria-hidden', 'true');
            return;
        }
        editBtn.href = '?page=campaign-list&action=edit&id=' + encodeURIComponent(String(id));
        editBtn.classList.remove('hidden');
        editBtn.hidden = false;
        editBtn.removeAttribute('aria-hidden');
    }

    function filterCampaignSelect(query) {
        const sel = document.getElementById('stats-v2-campaign');
        if (!sel) return;
        const q = (query || '').trim().toLowerCase();
        const selectedValue = sel.value;
        let selectedStillVisible = false;
        Array.from(sel.options).forEach((opt) => {
            const hay = (opt.getAttribute('data-search') || opt.textContent || '').toLowerCase();
            const match = !q || q.length < 2 || hay.includes(q) || String(opt.value).includes(q);
            opt.hidden = !match;
            // Keep the currently selected campaign visible even if it does not match,
            // so changing filter text cannot silently clear the selection.
            if (opt.value === selectedValue) {
                opt.hidden = false;
                selectedStillVisible = true;
            }
        });
        if (!selectedStillVisible && sel.options.length) {
            // no-op: selection already kept visible above
        }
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
        state.breakdownPage = 1;
        renderDimensionTags();
        populateDimensionSelect();
        savePrefs();
        syncDimensionPresetActiveState();
        if (state.tab === 'breakdown') {
            loadBreakdown();
        }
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
        const cpv = visitors > 0 ? cost / visitors : 0;
        const epc = actionClicks > 0 ? revenue / actionClicks : 0;
        const cpm = visitors > 0 ? (cost / visitors) * 1000 : 0;
        const ecpm = visitors > 0 ? (revenue / visitors) * 1000 : 0;
        return `<td class="num" data-col="lp_only">${Number(lpOnly || 0).toLocaleString()}</td>
            <td class="num" data-col="cpc">${fmtRate(cpc)}</td>
            <td class="num" data-col="cpv">${fmtRate(cpv)}</td>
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
            case 'cpv': return visitors > 0 ? cost / visitors : 0;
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
        const botPct = t.bot_pct != null ? Number(t.bot_pct) : (visitors + botClicks > 0 ? (botClicks / (visitors + botClicks)) * 100 : 0);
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

    function mapBreakdownRowForCsv(row) {
        return {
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
        };
    }

    async function fetchAllBreakdownRows() {
        const sortParams = breakdownSortParams();
        // One-shot export: server aggregates once and returns the full row set
        // (avoids N× full Date×Zone recomputes from paging per_page=200).
        const data = await fetchJson({
            ...baseParams(),
            action: 'breakdown',
            dimensions: state.dimensions.join(','),
            parent_path: '[]',
            layout: state.layout,
            page: 1,
            per_page: 50000,
            export: '1',
            sort: sortParams.sort,
            order: sortParams.order,
            meta_delivery: wantsMetaDelivery() ? '1' : '0',
        });
        return (data.rows || []).map(mapBreakdownRowForCsv);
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
        // Prefs are global — drop tokens from another traffic source (e.g. bann/zoneid)
        // so nested expand does not 422 on the next level.
        const allowed = new Set(state.availableDimensions.map((d) => d.key));
        const before = state.dimensions.slice();
        state.dimensions = before.filter((d) => allowed.has(d));
        if (state.dimensions.length === 0) {
            state.dimensions = allowed.has('offer') ? ['offer'] : (state.availableDimensions[0] ? [state.availableDimensions[0].key] : []);
        }
        if (before.join(',') !== state.dimensions.join(',')) {
            savePrefs();
        }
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
        const botClicks = Number(row.bot_clicks || 0);
        const botBase = (Number(row.clicks) || 0) + botClicks;
        const botPct = row.bot_pct != null ? Number(row.bot_pct) : (botBase > 0 ? (botClicks / botBase) * 100 : 0);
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
        // Must escape quotes: this helper is used inside HTML attributes (e.g. title="...").
        // textContent→innerHTML leaves " intact, which enables attribute breakout / XSS.
        return String(s ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function breakdownSortParams() {
        const dim0 = state.dimensions[0];
        // Chronological Name order for time dims (multi-campaign hour used to sort "1 AM"/"1 PM" as strings).
        if (!state.sortByUser && (dim0 === 'date' || dim0 === 'hour' || dim0 === 'day_of_week' || dim0 === 'week')) {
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
    let funnelEchartsLoading = null;
    let funnelSankeyChart = null;
    let funnelLoadSeq = 0;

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

    function setFunnelView(view) {
        if (!['flow', 'levels', 'paths'].includes(view)) view = 'flow';
        state.funnelView = view;
        savePrefs();
        document.querySelectorAll('.stats-v2-funnel-subtab').forEach((btn) => {
            const on = btn.dataset.funnelView === view;
            btn.classList.toggle('active', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        document.querySelectorAll('.stats-v2-funnel-view').forEach((panel) => {
            panel.classList.toggle('active', panel.dataset.funnelPanel === view);
        });
        if (view === 'flow') {
            renderFunnelSankey(state.funnelData);
        }
    }

    function funnelNull(v, suffix) {
        if (v == null || v === '') return '—';
        return suffix ? (v + suffix) : String(v);
    }

    const FUNNEL_SLOT_COLORS_FALLBACK = ['#2e7d32', '#1565c0', '#7b1fa2', '#ef6c00', '#c2185b'];
    const FUNNEL_EXIT_COLOR_FALLBACK = '#9e9e9e';
    const FUNNEL_LOW_SAMPLE = 30;

    function funnelThemeTokens() {
        const root = document.querySelector('.stats-v2-page') || document.documentElement;
        const cs = getComputedStyle(root);
        const read = (name, fallback) => {
            const v = (cs.getPropertyValue(name) || '').trim();
            return v || fallback;
        };
        const dark = document.documentElement.getAttribute('data-theme-base') === 'dark';
        return {
            dark,
            text: read('--stats-v2-text', dark ? '#e8eaed' : '#111827'),
            muted: read('--stats-v2-text-muted', dark ? '#9aa0a6' : '#4b5563'),
            surface: read('--stats-v2-surface', dark ? '#252a30' : '#ffffff'),
            border: read('--stats-v2-border', dark ? '#3a424b' : '#e5e7eb'),
            slots: [
                read('--funnel-slot-1', dark ? '#81c784' : FUNNEL_SLOT_COLORS_FALLBACK[0]),
                read('--funnel-slot-2', dark ? '#64b5f6' : FUNNEL_SLOT_COLORS_FALLBACK[1]),
                read('--funnel-slot-3', dark ? '#ce93d8' : FUNNEL_SLOT_COLORS_FALLBACK[2]),
                read('--funnel-slot-4', dark ? '#ffb74d' : FUNNEL_SLOT_COLORS_FALLBACK[3]),
                read('--funnel-slot-5', dark ? '#f48fb1' : FUNNEL_SLOT_COLORS_FALLBACK[4]),
            ],
            exit: read('--funnel-slot-exit', dark ? '#b0b7bf' : FUNNEL_EXIT_COLOR_FALLBACK),
        };
    }

    function funnelSlotColor(slot) {
        const s = Math.max(1, Math.min(5, Number(slot) || 1));
        return funnelThemeTokens().slots[s - 1];
    }

    function funnelParseToken(token) {
        const t = String(token || '');
        if (t.startsWith('o:')) {
            return { kind: 'offer', level: 0, slot: parseInt(t.slice(2), 10) || 0, token: t };
        }
        if (t.startsWith('x:')) {
            return { kind: 'exit', level: parseInt(t.slice(2), 10) || 0, slot: 0, token: t };
        }
        const bits = t.split(':');
        return {
            kind: 'landing',
            level: parseInt(bits[0], 10) || 0,
            slot: parseInt(bits[1], 10) || 0,
            token: t,
        };
    }

    function funnelCompactLabel(token, node) {
        const p = funnelParseToken(token);
        if (p.kind === 'offer') return 'Offer ' + (p.slot || '?');
        if (p.kind === 'exit') return 'Exit';
        // Column headers already show the level — keep node labels short like the mock.
        return 'LP ' + (p.slot || '?');
    }

    function funnelPastelColor(hex, mixWith, amount) {
        // Simple hex → rgba wash for soft node fills (theme-safe).
        const h = String(hex || '').replace('#', '');
        if (h.length !== 6) return hex;
        const r = parseInt(h.slice(0, 2), 16);
        const g = parseInt(h.slice(2, 4), 16);
        const b = parseInt(h.slice(4, 6), 16);
        const a = Math.max(0.12, Math.min(0.55, amount == null ? 0.22 : amount));
        return 'rgba(' + r + ',' + g + ',' + b + ',' + a + ')';
    }

    function syncFunnelFocusClearButtons() {
        const hasFocus = !!(funnelNodePrefix || state.funnelEdge);
        document.querySelectorAll('[data-funnel-clear-focus]').forEach((btn) => {
            btn.hidden = !hasFocus;
            btn.setAttribute('aria-hidden', hasFocus ? 'false' : 'true');
        });
    }

    function dropSeverityClass(pct, entries) {
        if (pct == null) return 'is-empty';
        if (entries != null && entries > 0 && entries < FUNNEL_LOW_SAMPLE) return 'is-low-sample';
        if (pct >= 25) return 'is-critical';
        if (pct >= 15) return 'is-high';
        if (pct >= 8) return 'is-moderate';
        return 'is-low';
    }

    function clearFunnelFocus() {
        const hadFocus = !!(funnelNodePrefix || state.funnelEdge);
        funnelNodePrefix = '';
        state.funnelEdge = '';
        state.funnelPathPage = 1;
        state.funnelMatrixSelection = null;
        syncFunnelFocusClearButtons();
        if (hadFocus && state.tab === 'funnel') {
            loadFunnelReport();
        } else {
            renderFunnelMatrixSelect(null);
        }
    }

    function setFunnelFocus(node, edge) {
        const nextNode = node || '';
        const nextEdge = edge || '';
        if ((nextEdge && state.funnelEdge === nextEdge)
            || (!nextEdge && nextNode && funnelNodePrefix === nextNode && !state.funnelEdge)) {
            clearFunnelFocus();
            return;
        }
        funnelNodePrefix = nextNode;
        state.funnelEdge = nextEdge;
        state.funnelPathPage = 1;
        syncFunnelFocusClearButtons();
        // Open the demoted tables so the filtered top paths are obvious.
        document.querySelectorAll('.stats-v2-funnel-view[data-funnel-panel="flow"] details.stats-v2-funnel-details')
            .forEach((d, idx) => { if (idx === 0) d.open = true; });
        loadFunnelReport();
    }

    const FUNNEL_ANALYTICS_ICONS = {
        reach: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
        loss: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 18 13.5 8.5 8.5 13.5 1 6"/><polyline points="17 18 23 18 23 12"/></svg>',
        offerCr: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3h6l4 8h8"/><path d="M7 21h10"/><path d="M10 11l-3 10"/><path d="M14 11l3 10"/></svg>',
        rpe: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="8" r="6"/><path d="M8 5v6"/><path d="M18 9a6 6 0 1 1-6 6"/><path d="M18 12v6"/></svg>',
        hop: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l7.07 16.97 2.51-7.39 7.39-2.51L3 3z"/></svg>',
        warn: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
        offer: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
        path: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="6" r="2"/><circle cx="18" cy="12" r="2"/><circle cx="6" cy="18" r="2"/><path d="M8 7l8 4"/><path d="M8 17l8-4"/></svg>',
    };

    function funnelAnalyticsIcon(key, cls) {
        return '<span class="' + (cls || 'stats-v2-funnel-metric-ico') + '" aria-hidden="true">'
            + (FUNNEL_ANALYTICS_ICONS[key] || FUNNEL_ANALYTICS_ICONS.reach)
            + '</span>';
    }

    function renderFunnelKpis(totals) {
        const el = document.getElementById('stats-v2-funnel-kpi');
        if (!el) return;
        const t = totals || {};
        const entries = Number(t.entries || 0);
        const offerClicks = Number(t.offer_clicks || 0);
        const conversions = Number(t.conversions || 0);
        const revenue = Number(t.revenue || 0);
        const reach = t.offer_reach_rate == null ? null : Number(t.offer_reach_rate);
        const preOfferLossPct = reach == null ? null : Math.max(0, Math.round((100 - reach) * 100) / 100);
        const preOfferLossCount = reach == null ? null : Math.max(0, entries - offerClicks);
        const offerCr = offerClicks > 0 ? Math.round((1000 * conversions / offerClicks)) / 10 : null;
        const rpe = t.rpe == null ? null : Number(t.rpe);

        const cards = [
            {
                tone: 'is-reach',
                icon: 'reach',
                label: 'Offer reach',
                value: reach == null ? '—' : (reach.toFixed(2) + '%'),
                valueClass: 'is-accent',
                sub: offerClicks.toLocaleString() + ' of ' + entries.toLocaleString() + ' visitors',
            },
            {
                tone: 'is-loss',
                icon: 'loss',
                label: 'Pre-offer loss',
                value: preOfferLossPct == null ? '—' : (preOfferLossPct.toFixed(2) + '%'),
                valueClass: '',
                sub: (preOfferLossCount == null ? '—' : preOfferLossCount.toLocaleString()) + ' visitors',
            },
            {
                tone: 'is-offer-cr',
                icon: 'offerCr',
                label: 'Offer conversion rate',
                value: offerCr == null ? '—' : (offerCr.toFixed(2) + '%'),
                valueClass: '',
                sub: conversions.toLocaleString() + ' / ' + offerClicks.toLocaleString() + ' offer clicks',
            },
            {
                tone: 'is-rpe',
                icon: 'rpe',
                label: 'Revenue / entry',
                value: rpe == null ? '—' : fmtMoney(rpe),
                valueClass: 'is-accent',
                sub: fmtMoney(revenue) + ' / ' + entries.toLocaleString() + ' visitors',
            },
        ];

        el.innerHTML = cards.map((c) => (
            '<div class="stats-v2-funnel-metric ' + c.tone + '">'
            + '<div class="stats-v2-funnel-metric-label">'
            + funnelAnalyticsIcon(c.icon)
            + '<span>' + escapeHtml(c.label) + '</span>'
            + '</div>'
            + '<div class="stats-v2-funnel-metric-value ' + c.valueClass + '">' + escapeHtml(c.value) + '</div>'
            + '<div class="stats-v2-funnel-metric-sub">' + escapeHtml(c.sub) + '</div>'
            + '</div>'
        )).join('');
    }

    function applyFunnelInsightFocus(card) {
        if (!card) return;
        if (state.funnelView !== 'flow') setFunnelView('flow');
        if (card.edge) {
            setFunnelFocus('', card.edge);
            return;
        }
        if (card.node) {
            setFunnelFocus(card.node, '');
        }
    }

    function funnelInsightIconKey(kind) {
        if (kind === 'loss') return 'loss';
        if (kind === 'hop') return 'hop';
        if (kind === 'offer-warn' || kind === 'offer') return 'offer';
        if (kind === 'warn') return 'warn';
        return 'path';
    }

    function funnelInsightCardHtml(c, opts) {
        const clickable = !!(c.node || c.edge);
        const priority = c.priority
            ? '<span class="stats-v2-funnel-insight-priority">Priority</span>'
            : '';
        const bars = (c.bars || []).map((b) => (
            '<div class="stats-v2-funnel-insight-meter is-' + escapeHtml(b.tone || 'neutral') + '">'
            + '<span class="stats-v2-funnel-insight-meter-track"><i style="width:' + Math.max(0, Math.min(100, Number(b.pct || 0))) + '%"></i></span>'
            + (b.label
                ? '<span class="stats-v2-funnel-insight-meter-label">' + escapeHtml(b.label) + '</span>'
                : '')
            + '</div>'
        )).join('');
        const note = c.note
            ? '<p class="stats-v2-funnel-insight-note">' + escapeHtml(c.note) + '</p>'
            : '';
        const inspect = clickable
            ? '<span class="stats-v2-funnel-insight-inspect">' + escapeHtml(c.inspect || 'Inspect →') + '</span>'
            : '';
        const dataAttrs = (c.node ? ' data-node="' + escapeHtml(c.node) + '"' : '')
            + (c.edge ? ' data-edge="' + escapeHtml(c.edge) + '"' : '');
        const tag = clickable ? 'button' : 'article';
        const typeAttr = clickable ? ' type="button"' : '';
        return '<' + tag + ' class="stats-v2-funnel-insight is-' + escapeHtml(c.kind || 'path')
            + (clickable ? ' is-clickable' : '')
            + (opts?.priorityFirst && c.priority ? ' is-priority' : '') + '"'
            + typeAttr + dataAttrs + '>'
            + '<div class="stats-v2-funnel-insight-kicker">'
            + '<span class="stats-v2-funnel-insight-kind">'
            + funnelAnalyticsIcon(funnelInsightIconKey(c.kind), 'stats-v2-funnel-insight-ico')
            + escapeHtml(c.headline || c.title || '')
            + '</span>'
            + priority
            + '</div>'
            + '<div class="stats-v2-funnel-insight-metric">'
            + '<strong>' + escapeHtml(c.metric || '') + '</strong>'
            + '<span>' + escapeHtml(c.subject || '') + '</span>'
            + '</div>'
            + bars
            + note
            + inspect
            + '</' + tag + '>';
    }

    function bindFunnelInsightClicks(root) {
        root?.querySelectorAll('.stats-v2-funnel-insight.is-clickable').forEach((btn) => {
            btn.addEventListener('click', () => {
                applyFunnelInsightFocus({
                    node: btn.getAttribute('data-node') || '',
                    edge: btn.getAttribute('data-edge') || '',
                });
            });
        });
    }

    function renderFunnelInsights(data) {
        const el = document.getElementById('stats-v2-funnel-insights');
        const extra = document.getElementById('stats-v2-funnel-insights-extra');
        const badge = document.getElementById('stats-v2-funnel-insights-badge');
        const moreBtn = document.getElementById('stats-v2-funnel-insight-more');
        const wrap = document.getElementById('stats-v2-funnel-insights-wrap');
        if (!el) return;

        const totals = data?.totals || {};
        const levels = data?.levels || [];
        const offers = data?.offers || [];
        const paths = data?.paths || [];
        const edges = data?.edges || [];
        const steps = (data?.steps || []).filter((s) => Number(s.level) >= 1 && !String(s.token || '').startsWith('o:'));
        const totalOfferClicks = Number(totals.offer_clicks || 0);
        const totalRevenue = Number(totals.revenue || 0);
        const pool = [];

        let biggestLoss = null;
        let preOfferLoss = 0;
        levels.forEach((lv) => {
            if (lv.terminal || Number(lv.level) === 0) return;
            const drop = Number(lv.drop_off || 0);
            preOfferLoss += drop;
            if (!biggestLoss || drop > biggestLoss.drop) {
                biggestLoss = {
                    level: lv.level,
                    label: lv.label || ('Level ' + lv.level),
                    drop,
                    pct: Number(lv.drop_off_pct || 0),
                };
            }
        });
        if (biggestLoss && biggestLoss.drop > 0) {
            const share = preOfferLoss > 0 ? (100 * biggestLoss.drop / preOfferLoss) : 0;
            pool.push({
                id: 'loss-level',
                kind: 'loss',
                priority: true,
                score: biggestLoss.drop * (1 + biggestLoss.pct / 100) + 100,
                node: String(biggestLoss.level) + ':',
                headline: 'Biggest traffic loss',
                metric: biggestLoss.drop.toLocaleString() + ' visitors',
                subject: biggestLoss.label,
                bars: [{ pct: share, label: share.toFixed(1) + '% of pre-offer traffic loss', tone: 'danger' }],
                inspect: 'Inspect level →',
            });
        }

        let worstHop = null;
        steps.forEach((s) => {
            const drop = Number(s.drop_off || 0);
            const n = Number(s.entries || 0);
            const pct = s.drop_off_pct == null ? 0 : Number(s.drop_off_pct);
            if (drop <= 0 || n <= 0) return;
            const sampleBoost = n >= FUNNEL_LOW_SAMPLE ? 1.25 : 0.7;
            const score = drop * sampleBoost;
            if (!worstHop || score > worstHop.score) {
                worstHop = {
                    score, drop, pct, entries: n,
                    name: s.name || s.token,
                    token: s.token,
                    slot: funnelParseToken(s.token).slot,
                    level: funnelParseToken(s.token).level,
                };
            }
        });
        if (worstHop && worstHop.token) {
            const subject = (worstHop.level ? ('L' + worstHop.level + ' · ') : '')
                + (worstHop.slot ? ('Slot ' + worstHop.slot) : (worstHop.name || worstHop.token));
            pool.push({
                id: 'worst-hop',
                kind: 'hop',
                score: worstHop.score,
                node: worstHop.token,
                headline: 'Largest landing page loss',
                metric: worstHop.drop.toLocaleString() + ' exits',
                subject,
                bars: [{ pct: worstHop.pct, label: worstHop.pct.toFixed(1) + '% drop-off rate', tone: 'warn' }],
                inspect: 'Inspect landing page →',
            });
        } else if (edges.length) {
            const topEdge = edges.slice().sort((a, b) => Number(b.transitions || 0) - Number(a.transitions || 0))[0];
            if (topEdge && Number(topEdge.transitions || 0) > 0) {
                pool.push({
                    id: 'top-edge',
                    kind: 'hop',
                    score: Number(topEdge.transitions || 0),
                    edge: topEdge.id || (String(topEdge.source) + '>' + String(topEdge.target)),
                    headline: 'Busiest transition',
                    metric: Number(topEdge.transitions || 0).toLocaleString() + ' journeys',
                    subject: (topEdge.source_label || topEdge.source) + ' → ' + (topEdge.target_label || topEdge.target),
                    bars: [{ pct: 70, label: 'Highest volume hop in range', tone: 'info' }],
                    inspect: 'Inspect transition →',
                });
            }
        }

        let under = null;
        const clickFloor = Math.max(20, Math.floor(totalOfferClicks * 0.08));
        offers.forEach((o) => {
            const clicks = Number(o.offer_clicks || 0);
            if (clicks < clickFloor) return;
            const clickShare = totalOfferClicks > 0 ? (100 * clicks / totalOfferClicks) : 0;
            const revShare = totalRevenue > 0 ? (100 * Number(o.revenue || 0) / totalRevenue) : 0;
            const gap = clickShare - revShare;
            const cr = clicks > 0 ? (100 * Number(o.conversions || 0) / clicks) : 0;
            if (gap < 5 && cr >= 8) return;
            const score = gap * 2 + Math.max(0, 12 - cr);
            if (!under || score > under.score) {
                under = {
                    score, gap, cr, clickShare, revShare,
                    name: o.name || ('Offer ' + o.slot),
                    slot: o.slot,
                };
            }
        });
        if (under) {
            pool.push({
                id: 'under-offer',
                kind: 'offer-warn',
                score: 50 + under.score,
                node: 'o:' + (under.slot || ''),
                headline: 'Underperforming offer',
                metric: under.cr.toFixed(1) + '% CR',
                subject: under.name,
                bars: [
                    { pct: under.clickShare, label: under.clickShare.toFixed(1) + '% of offer traffic', tone: 'info' },
                ],
                inspect: 'Inspect offer →',
            });
        }

        let risky = null;
        steps.forEach((s) => {
            const pct = s.drop_off_pct == null ? -1 : Number(s.drop_off_pct);
            const n = Number(s.entries || 0);
            if (pct < 15 || n <= 0) return;
            const score = pct * Math.log10(n + 10);
            if (!risky || score > risky.score) {
                const p = funnelParseToken(s.token);
                risky = {
                    score, pct, entries: n, drop: Number(s.drop_off || 0),
                    token: s.token, name: s.name || s.token,
                    level: p.level, slot: p.slot,
                };
            }
        });
        if (risky && risky.token && risky.token !== worstHop?.token) {
            const subject = (risky.level ? ('L' + risky.level + ' · ') : '')
                + (risky.slot ? ('Slot ' + risky.slot) : risky.name);
            pool.push({
                id: 'risky-lp',
                kind: 'warn',
                score: risky.score,
                node: risky.token,
                headline: 'High drop-off rate',
                metric: risky.pct.toFixed(1) + '%',
                subject,
                bars: [{ pct: risky.pct, label: '', tone: 'warn' }],
                note: risky.entries.toLocaleString() + ' entries · ~' + risky.drop.toLocaleString() + ' exits',
                inspect: 'Inspect landing page →',
            });
        }

        const hero = paths.slice().sort((a, b) => Number(b.revenue || 0) - Number(a.revenue || 0))[0];
        if (hero && Number(hero.revenue || 0) > 0) {
            const revShare = totalRevenue > 0 ? (100 * Number(hero.revenue) / totalRevenue) : 0;
            const chipTxt = (hero.chips || []).map((c) => c.compact || c.label).join(' → ') || hero.path_label;
            const firstChip = (hero.chips || []).find((c) => c.token) || null;
            pool.push({
                id: 'top-path',
                kind: 'path',
                score: Number(hero.revenue || 0) / Math.max(1, totalRevenue) * 35,
                node: firstChip?.token || '',
                headline: 'Highest earning journey',
                metric: fmtMoney(hero.revenue),
                subject: chipTxt || 'Top path',
                bars: [{ pct: revShare, label: revShare.toFixed(1) + '% of campaign revenue', tone: 'good' }],
                note: Number(hero.visitors || 0).toLocaleString() + ' visitors',
                inspect: firstChip ? 'Inspect path entry →' : '',
            });
        }

        if (!pool.length) {
            el.innerHTML = '<p class="muted stats-v2-funnel-insights-empty">Insights appear once funnel traffic is available in this range.</p>';
            if (extra) { extra.hidden = true; extra.innerHTML = ''; }
            if (badge) badge.hidden = true;
            if (moreBtn) moreBtn.hidden = true;
            wrap?.classList.remove('is-expanded');
            return;
        }

        pool.sort((a, b) => b.score - a.score);
        // Prefer a diverse set for the 4-up strip (unique kinds first).
        const primary = [];
        const usedKinds = new Set();
        const usedIds = new Set();
        for (const c of pool) {
            if (primary.length >= 4) break;
            if (usedKinds.has(c.kind) && primary.length < 3) continue;
            primary.push(c);
            usedKinds.add(c.kind);
            usedIds.add(c.id);
        }
        for (const c of pool) {
            if (primary.length >= 4) break;
            if (usedIds.has(c.id)) continue;
            primary.push(c);
            usedIds.add(c.id);
        }
        const leftover = pool.filter((c) => !usedIds.has(c.id));
        state.funnelInsightCards = primary.concat(leftover);

        if (badge) {
            badge.hidden = false;
            badge.textContent = pool.length + ' opportunit' + (pool.length === 1 ? 'y' : 'ies');
        }
        if (moreBtn) {
            moreBtn.hidden = leftover.length === 0;
            moreBtn.textContent = wrap?.classList.contains('is-expanded')
                ? 'Hide extra insights'
                : 'View all insights →';
            moreBtn.setAttribute('aria-expanded', wrap?.classList.contains('is-expanded') ? 'true' : 'false');
        }

        el.innerHTML = primary.map((c) => funnelInsightCardHtml(c, { priorityFirst: true })).join('');
        bindFunnelInsightClicks(el);

        if (extra) {
            if (leftover.length && wrap?.classList.contains('is-expanded')) {
                extra.hidden = false;
                extra.innerHTML = leftover.map((c) => funnelInsightCardHtml(c)).join('');
                bindFunnelInsightClicks(extra);
            } else {
                extra.hidden = true;
                extra.innerHTML = '';
            }
        }
    }

    function renderFunnelRetention(levels, totals) {
        const el = document.getElementById('stats-v2-funnel-retention');
        if (!el) return;
        const entries = Number(totals?.entries || 0);
        const rows = (levels || []).slice().sort((a, b) => {
            const al = a.level === 0 ? 99 : a.level;
            const bl = b.level === 0 ? 99 : b.level;
            return al - bl;
        });
        if (!rows.length) {
            el.innerHTML = '<p class="stats-v2-empty">No funnel level data in this range.</p>';
            return;
        }
        let maxLoss = -1;
        let maxLossLevel = null;
        rows.forEach((lv) => {
            if (lv.terminal) return;
            const drop = Number(lv.drop_off || 0);
            if (drop > maxLoss) {
                maxLoss = drop;
                maxLossLevel = lv.level;
            }
        });
        const focusNode = funnelNodePrefix || '';
        el.innerHTML = rows.map((lv) => {
            const reachPct = entries > 0 ? Math.round(1000 * Number(lv.entries || 0) / entries) / 10 : 0;
            const barPct = Math.max(0, Math.min(100, reachPct));
            const isOffer = !!lv.terminal || Number(lv.level) === 0;
            const node = isOffer ? 'o:' : (String(lv.level) + ':');
            const isFocused = !state.funnelEdge && focusNode === node;
            const isBiggest = !isOffer && lv.level === maxLossLevel && maxLoss > 0;
            const cls = (isFocused ? ' is-focused' : '') + (isBiggest ? ' is-biggest-loss' : '');
            const title = isOffer ? 'Offers' : (lv.label || ('Level ' + lv.level));
            return '<button type="button" class="stats-v2-funnel-colhead' + cls + '" data-node="' + escapeHtml(node)
                + '" aria-pressed="' + (isFocused ? 'true' : 'false') + '" title="Focus journeys that reached this column">'
                + '<span class="stats-v2-funnel-colhead-title">' + escapeHtml(title) + '</span>'
                + '<span class="stats-v2-funnel-colhead-count">' + Number(lv.entries || 0).toLocaleString() + '</span>'
                + '<span class="stats-v2-funnel-colhead-reach">' + escapeHtml(String(reachPct)) + '% reach</span>'
                + '<span class="stats-v2-funnel-colhead-bar"><i style="width:' + barPct + '%"></i></span>'
                + '</button>';
        }).join('');
        el.querySelectorAll('[data-node]').forEach((btn) => {
            btn.addEventListener('click', () => setFunnelFocus(btn.getAttribute('data-node') || '', ''));
        });
    }

    function funnelFocusLabelText(focusNode, focusEdge) {
        if (focusEdge) return 'Filtered · transition';
        if (!focusNode) return 'All journeys';
        if (focusNode === 'o:' || focusNode === 'o') return 'Filtered · Offers';
        if (/^\d+:?$/.test(focusNode)) {
            const lvl = focusNode.replace(':', '');
            return 'Filtered · Level ' + lvl;
        }
        return 'Filtered · ' + funnelCompactLabel(focusNode);
    }

    function syncFunnelCampaignLabel() {
        const el = document.getElementById('stats-v2-funnel-campaign-label');
        if (!el) return;
        const sel = document.getElementById('stats-v2-campaign');
        const name = sel?.selectedOptions?.[0]?.textContent?.trim() || '';
        const id = state.campaignId || '';
        el.textContent = name
            ? ('Campaign: #' + id + ' – ' + name)
            : ('Campaign: #' + id);
    }

    function renderFunnelMiniBars(data) {
        const lossEl = document.getElementById('stats-v2-funnel-loss-bars');
        const revEl = document.getElementById('stats-v2-funnel-rev-bars');
        if (lossEl) {
            const levels = (data?.levels || []).filter((lv) => !lv.terminal && Number(lv.level) > 0 && Number(lv.drop_off || 0) > 0);
            const max = Math.max(1, ...levels.map((lv) => Number(lv.drop_off || 0)));
            lossEl.innerHTML = levels.length
                ? levels.map((lv) => {
                    const drop = Number(lv.drop_off || 0);
                    const w = Math.round(100 * drop / max);
                    return '<div class="stats-v2-funnel-mini-row">'
                        + '<span>' + escapeHtml(lv.label || ('Level ' + lv.level)) + '</span>'
                        + '<span class="stats-v2-funnel-mini-track is-loss"><i style="width:' + w + '%"></i></span>'
                        + '<strong>' + drop.toLocaleString() + '</strong></div>';
                }).join('')
                : '<p class="muted">No pre-offer drop-off in range.</p>';
        }
        if (revEl) {
            const offers = data?.offers || [];
            const max = Math.max(1, ...offers.map((o) => Number(o.revenue || 0)));
            revEl.innerHTML = offers.length
                ? offers.map((o) => {
                    const rev = Number(o.revenue || 0);
                    const w = Math.round(100 * rev / max);
                    return '<div class="stats-v2-funnel-mini-row">'
                        + '<button type="button" class="btn btn-sm btn-outline df-focus-node" data-node="' + escapeHtml(o.token || '') + '">'
                        + escapeHtml(o.name || ('Offer ' + o.slot)) + '</button>'
                        + '<span class="stats-v2-funnel-mini-track is-rev"><i style="width:' + w + '%"></i></span>'
                        + '<strong>' + fmtMoney(rev) + '</strong></div>';
                }).join('')
                : '<p class="muted">No offer revenue yet.</p>';
            revEl.querySelectorAll('.df-focus-node').forEach((btn) => {
                btn.addEventListener('click', () => setFunnelFocus(btn.getAttribute('data-node') || '', ''));
            });
        }
    }

    function renderFunnelOffers(offers) {
        const el = document.getElementById('stats-v2-funnel-offers');
        if (!el) return;
        const rows = offers || [];
        if (!rows.length) {
            el.innerHTML = '<p class="stats-v2-empty">No offer exits yet.</p>';
            return;
        }
        let html = '<table class="stats-v2-table"><thead><tr>'
            + '<th>Offer</th><th class="num">Clicks</th><th class="num">Conv</th><th class="num">CR</th>'
            + '<th class="num">Revenue</th><th class="num">Share</th><th class="num">EPC</th>'
            + '</tr></thead><tbody>';
        rows.forEach((o, idx) => {
            const share = o.revenue_share != null ? Number(o.revenue_share) : 0;
            html += '<tr class="' + (idx === 0 ? 'is-top-row' : '') + '">'
                + '<td><button type="button" class="btn btn-sm btn-outline df-focus-node" data-node="' + escapeHtml(o.token || '') + '">'
                + escapeHtml(o.name || ('Offer ' + o.slot)) + '</button></td>'
                + '<td class="num">' + Number(o.offer_clicks || 0).toLocaleString() + '</td>'
                + '<td class="num">' + Number(o.conversions || 0).toLocaleString() + '</td>'
                + '<td class="num">' + funnelNull(o.cr, '%') + '</td>'
                + '<td class="num">' + fmtMoney(o.revenue || 0) + '</td>'
                + '<td class="num"><span class="stats-v2-funnel-share"><i style="width:' + Math.min(100, share) + '%"></i></span> '
                + funnelNull(o.revenue_share, '%') + '</td>'
                + '<td class="num">' + (o.epc == null ? '—' : fmtMoney(o.epc)) + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
        el.querySelectorAll('.df-focus-node').forEach((btn) => {
            btn.addEventListener('click', () => setFunnelFocus(btn.getAttribute('data-node') || '', ''));
        });
    }

    function renderFunnelPathChipCell(chip) {
        if (!chip) return '<span class="stats-v2-funnel-path-empty">—</span>';
        const slot = chip.slot || funnelParseToken(chip.token).slot || 1;
        const color = funnelSlotColor(slot);
        return '<button type="button" class="stats-v2-funnel-slot-chip df-focus-node" data-node="'
            + escapeHtml(chip.token || '') + '" title="' + escapeHtml(chip.label || chip.token || '')
            + '" style="--slot-color:' + color + '">' + escapeHtml(chip.compact || String(slot)) + '</button>';
    }

    function pathColumnsFromChips(chips) {
        const cols = {
            1: null, 2: null, 3: null, 4: null, 5: null,
            offer: null,
            exitedAt: null,
            skipped: {},
            lastLp: 0,
        };
        (chips || []).forEach((c) => {
            if (c.kind === 'offer') {
                cols.offer = c;
                return;
            }
            const lvl = c.level || funnelParseToken(c.token).level;
            if (lvl >= 1 && lvl <= 5) {
                cols[lvl] = c;
                cols.lastLp = Math.max(cols.lastLp, lvl);
            }
        });
        if (cols.offer) {
            // Short-circuit / skip-ahead: L1→Offer (or L2→Offer, etc.) leaves later LP columns empty.
            // Mark those as skipped — not abandoned Exit.
            for (let lvl = 1; lvl <= 5; lvl++) {
                if (!cols[lvl] && (cols.lastLp === 0 || lvl > cols.lastLp)) {
                    cols.skipped[lvl] = true;
                }
            }
        } else {
            // Abandoned / unfinished: Exit in the next column after the last visited LP.
            let last = cols.lastLp;
            if (last > 0 && last < 5) cols.exitedAt = last + 1;
            else if (last === 5) cols.exitedAt = 5;
        }
        return cols;
    }

    function renderFunnelPathLevelCell(cols, lvl) {
        if (cols[lvl]) return renderFunnelPathChipCell(cols[lvl]);
        if (cols.exitedAt === lvl) {
            return '<span class="stats-v2-funnel-slot-chip is-exit" title="Did not continue">Exit</span>';
        }
        if (cols.skipped && cols.skipped[lvl]) {
            return '<span class="stats-v2-funnel-slot-chip is-skip" title="Skipped — journey went to an offer without this level">skip</span>';
        }
        return '<span class="stats-v2-funnel-path-empty">—</span>';
    }

    function renderFunnelPathTable(el, paths, opts) {
        if (!el) return;
        const rows = paths || [];
        const limit = opts?.limit || rows.length;
        const compact = !!opts?.compact;
        if (!rows.length) {
            el.innerHTML = '<p class="stats-v2-empty">No path aggregates yet.</p>';
            return;
        }
        if (compact) {
            let html = '<table class="stats-v2-table"><thead><tr>'
                + '<th>Path</th><th class="num">Visitors</th><th class="num">Conv</th>'
                + '<th class="num">CR</th><th class="num">Revenue</th></tr></thead><tbody>';
            rows.slice(0, limit).forEach((p, idx) => {
                const cols = pathColumnsFromChips(p.chips);
                const chipRow = [1, 2, 3, 4, 5].map((lvl) => renderFunnelPathLevelCell(cols, lvl)).join('')
                    + (cols.offer ? renderFunnelPathChipCell(cols.offer) : '<span class="stats-v2-funnel-path-empty">—</span>');
                html += '<tr class="' + (idx === 0 && (p.revenue || 0) > 0 ? 'is-top-row' : '') + '">'
                    + '<td><div class="stats-v2-funnel-path-chiprow">' + chipRow + '</div></td>'
                    + '<td class="num">' + Number(p.visitors || 0).toLocaleString() + '</td>'
                    + '<td class="num">' + Number(p.conversions || 0).toLocaleString() + '</td>'
                    + '<td class="num">' + funnelNull(p.cr, '%') + '</td>'
                    + '<td class="num">' + fmtMoney(p.revenue || 0) + '</td></tr>';
            });
            html += '</tbody></table>';
            el.innerHTML = html;
        } else {
            // Full Paths tab with fixed columns + expand
            let html = '<div class="stats-v2-funnel-paths-table-wrap"><table class="stats-v2-table stats-v2-funnel-paths-table"><thead><tr>'
                + '<th></th><th>L1</th><th>L2</th><th>L3</th><th>L4</th><th>L5</th><th>Offer</th>'
                + '<th class="num">Visits</th><th class="num">Conv.</th><th class="num">CR</th><th class="num">Revenue</th>'
                + '</tr></thead><tbody>';
            rows.slice(0, limit).forEach((p, idx) => {
                const key = String(p.path_key || idx);
                const open = !!state.funnelExpandedPaths[key];
                const cols = pathColumnsFromChips(p.chips);
                const vis = Number(p.visitors || 0);
                const conv = Number(p.conversions || 0);
                html += '<tr class="stats-v2-funnel-path-row' + (idx === 0 && Number(p.revenue || 0) > 0 ? ' is-top-row' : '') + '" data-path-key="' + escapeHtml(key) + '">'
                    + '<td><button type="button" class="btn btn-sm btn-secondary df-path-expand" aria-expanded="' + (open ? 'true' : 'false') + '">'
                    + (open ? '−' : '+') + '</button></td>';
                for (let lvl = 1; lvl <= 5; lvl++) {
                    html += '<td>' + renderFunnelPathLevelCell(cols, lvl) + '</td>';
                }
                html += '<td>' + (cols.offer ? renderFunnelPathChipCell(cols.offer) : '<span class="stats-v2-funnel-path-empty">—</span>') + '</td>'
                    + '<td class="num">' + vis.toLocaleString() + '</td>'
                    + '<td class="num">' + conv.toLocaleString() + '</td>'
                    + '<td class="num">' + funnelNull(p.cr, '%') + '</td>'
                    + '<td class="num is-rev">' + fmtMoney(p.revenue || 0) + '</td></tr>';
                if (open) {
                    const hopCount = (p.chips || []).length;
                    const shortCircuit = !!cols.offer && cols.lastLp > 0 && cols.lastLp < 5;
                    const note = shortCircuit
                        ? ('Short path: left after Level ' + cols.lastLp + ' straight to an offer ('
                            + hopCount + ' hops). Skipped levels are normal for early CTAs.')
                        : (conv > 0 && conv < vis
                            ? (conv.toLocaleString() + ' of ' + vis.toLocaleString() + ' path occupants converted — not every visitor on this path.')
                            : (p.status === 'abandoned'
                                ? 'Journey ended before an offer (abandoned / unfinished).'
                                : (p.status === 'offer_reached'
                                    ? 'Reached an offer with no conversions in this aggregate row.'
                                    : 'Occupancy aggregate for this exact path key.')));
                    html += '<tr class="stats-v2-funnel-path-detail"><td colspan="11">'
                        + '<div class="stats-v2-funnel-path-detail-inner">'
                        + '<div><strong>Path</strong><br>' + escapeHtml(p.path_label || p.path_key) + '</div>'
                        + '<div><strong>Offer clicks</strong><br>' + Number(p.offer_clicks || 0).toLocaleString() + '</div>'
                        + '<div><strong>RPE</strong><br>' + (p.rpe == null ? '—' : fmtMoney(p.rpe)) + '</div>'
                        + '<div class="muted">' + escapeHtml(note) + '</div>'
                        + '</div></td></tr>';
                }
            });
            html += '</tbody></table></div>';
            el.innerHTML = html;
            el.querySelectorAll('.df-path-expand').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const tr = btn.closest('tr');
                    const key = tr?.getAttribute('data-path-key') || '';
                    state.funnelExpandedPaths[key] = !state.funnelExpandedPaths[key];
                    renderFunnelPathTable(el, paths, opts);
                });
            });
        }
        el.querySelectorAll('.df-focus-node').forEach((btn) => {
            btn.addEventListener('click', () => setFunnelFocus(btn.getAttribute('data-node') || '', ''));
        });
    }

    function renderFunnelEdges(edges) {
        const el = document.getElementById('stats-v2-funnel-edges');
        if (!el) return;
        const rows = (edges || []).slice(0, 40);
        if (!rows.length) {
            el.innerHTML = '<p class="stats-v2-empty">No observed transitions yet.</p>';
            return;
        }
        let html = '<table class="stats-v2-table"><thead><tr>'
            + '<th>From</th><th>To</th><th class="num">Journeys</th><th class="num">Conv</th><th class="num">Revenue</th>'
            + '</tr></thead><tbody>';
        rows.forEach((e) => {
            html += '<tr>'
                + '<td><button type="button" class="btn btn-sm btn-outline df-focus-edge" data-edge="' + escapeHtml(e.id || '') + '">'
                + escapeHtml(e.source_label || e.source) + '</button></td>'
                + '<td>' + escapeHtml(e.target_label || e.target) + '</td>'
                + '<td class="num">' + Number(e.transitions || 0).toLocaleString() + '</td>'
                + '<td class="num">' + Number(e.conversions || 0).toLocaleString() + '</td>'
                + '<td class="num">' + fmtMoney(e.revenue || 0) + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
        el.querySelectorAll('.df-focus-edge').forEach((btn) => {
            btn.addEventListener('click', () => setFunnelFocus('', btn.getAttribute('data-edge') || ''));
        });
    }

    function renderFunnelMatrixSelect(cell) {
        const el = document.getElementById('stats-v2-funnel-matrix-select');
        if (!el) return;
        if (!cell) {
            el.className = 'stats-v2-funnel-matrix-select muted';
            el.textContent = 'Select a cell for details.';
            return;
        }
        el.className = 'stats-v2-funnel-matrix-select';
        const cont = cell.continuation_rate != null
            ? cell.continuation_rate
            : (cell.entries > 0 && cell.continues != null
                ? Math.round(1000 * cell.continues / cell.entries) / 10
                : null);
        el.innerHTML = '<strong>' + escapeHtml(cell.name || cell.token) + '</strong>'
            + '<div class="stats-v2-funnel-matrix-select-metrics">'
            + '<span><em>Entries</em> ' + Number(cell.entries || 0).toLocaleString() + '</span>'
            + '<span><em>Continuation</em> ' + funnelNull(cont, '%') + '</span>'
            + '<span><em>Visitors lost (approx.)</em> ' + Number(cell.drop_off || 0).toLocaleString() + '</span>'
            + '<span><em>Downstream CR</em> ' + funnelNull(cell.downstream_cr, '%') + '</span>'
            + '<span><em>Downstream revenue</em> ' + fmtMoney(cell.downstream_revenue || 0) + '</span>'
            + '</div>';
    }

    function renderFunnelMatrix(matrix) {
        const el = document.getElementById('stats-v2-funnel-matrix');
        const legend = document.getElementById('stats-v2-funnel-matrix-legend');
        if (!el) return;
        const metric = state.funnelMatrixMetric || 'drop_off_pct';
        if (legend) {
            legend.innerHTML = metric === 'drop_off_pct'
                ? '<span class="is-low">Low loss</span><span class="is-moderate">Moderate</span>'
                    + '<span class="is-high">High</span><span class="is-critical">Critical</span>'
                    + '<span class="is-low-sample">Low sample</span><span class="is-empty">No data</span>'
                : '<span class="muted">Color scale applies to drop-off %. Other metrics show values only.</span>';
        }
        let html = '<div class="stats-v2-funnel-heatmap" role="grid">';
        html += '<div class="stats-v2-funnel-heatmap-corner"></div>';
        for (let level = 1; level <= 5; level++) html += '<div class="stats-v2-funnel-heatmap-h">L' + level + '</div>';
        for (let slot = 1; slot <= 5; slot++) {
            html += '<div class="stats-v2-funnel-heatmap-h">S' + slot + '</div>';
            for (let level = 1; level <= 5; level++) {
                const cell = matrix?.[level]?.[slot] || null;
                if (!cell) {
                    html += '<div class="stats-v2-funnel-heatmap-cell is-empty" role="gridcell">—</div>';
                    continue;
                }
                let display = '—';
                let sub = Number(cell.entries || 0).toLocaleString() + ' in';
                let raw = null;
                if (metric === 'entries') {
                    raw = cell.entries;
                    display = Number(cell.entries || 0).toLocaleString();
                    sub = funnelNull(cell.drop_off_pct, '% drop');
                } else if (metric === 'continuation_rate') {
                    raw = cell.continuation_rate;
                    display = funnelNull(cell.continuation_rate, '%');
                } else if (metric === 'downstream_cr') {
                    raw = cell.downstream_cr;
                    display = funnelNull(cell.downstream_cr, '%');
                } else if (metric === 'downstream_revenue') {
                    raw = cell.downstream_revenue;
                    display = fmtMoney(cell.downstream_revenue || 0);
                } else if (metric === 'rpe') {
                    raw = cell.rpe;
                    display = cell.rpe == null ? '—' : fmtMoney(cell.rpe);
                } else {
                    raw = cell.drop_off_pct;
                    display = funnelNull(cell.drop_off_pct, '%');
                }
                const sev = metric === 'drop_off_pct' ? dropSeverityClass(raw, cell.entries) : '';
                const selected = state.funnelMatrixSelection === cell.token ? ' is-selected' : '';
                const lowSampleNote = (Number(cell.entries || 0) > 0 && Number(cell.entries) < FUNNEL_LOW_SAMPLE)
                    ? '<small>Low sample</small>' : '';
                html += '<button type="button" class="stats-v2-funnel-heatmap-cell ' + sev + selected
                    + '" role="gridcell" data-node="' + escapeHtml(cell.token || '') + '" title="'
                    + escapeHtml(cell.name || '') + '">'
                    + '<strong>' + escapeHtml(display) + '</strong>'
                    + '<span>' + escapeHtml(sub) + '</span>' + lowSampleNote + '</button>';
            }
        }
        html += '</div>';
        el.innerHTML = html;
        el.querySelectorAll('[data-node]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const token = btn.getAttribute('data-node') || '';
                const p = funnelParseToken(token);
                const cell = matrix?.[p.level]?.[p.slot] || null;
                state.funnelMatrixSelection = token;
                renderFunnelMatrixSelect(cell);
                setFunnelFocus(token, '');
            });
        });
        if (state.funnelMatrixSelection) {
            const p = funnelParseToken(state.funnelMatrixSelection);
            renderFunnelMatrixSelect(matrix?.[p.level]?.[p.slot] || null);
        }
    }

    function renderFunnelSteps(steps) {
        const el = document.getElementById('stats-v2-funnel-steps');
        if (!el) return;
        const rows = steps || [];
        if (!rows.length) {
            el.innerHTML = '<p class="stats-v2-empty">No steps yet.</p>';
            return;
        }
        let html = '<table class="stats-v2-table"><thead><tr>'
            + '<th>Node</th><th class="num">Entries</th><th class="num">Continued</th><th class="num">Drop-off</th>'
            + '<th class="num">Offer clicks</th><th class="num">Conv</th><th class="num">Revenue</th><th class="num">Downstream CR</th>'
            + '</tr></thead><tbody>';
        rows.forEach((s) => {
            const isOffer = !!s.terminal || Number(s.level) === 0;
            const dropCell = isOffer
                ? '<span class="muted">Terminal</span>'
                : (Number(s.drop_off || 0).toLocaleString() + ' (' + funnelNull(s.drop_off_pct, '%') + ')');
            html += '<tr>'
                + '<td><button type="button" class="btn btn-sm btn-outline df-focus-node" data-node="' + escapeHtml(s.token || '') + '">'
                + escapeHtml(s.name || s.token) + '</button></td>'
                + '<td class="num">' + Number(s.entries || 0).toLocaleString() + '</td>'
                + '<td class="num">' + (isOffer ? '—' : Number(s.continues || 0).toLocaleString()) + '</td>'
                + '<td class="num">' + dropCell + '</td>'
                + '<td class="num">' + Number(s.offer_clicks || 0).toLocaleString() + '</td>'
                + '<td class="num">' + Number(s.conversions || 0).toLocaleString() + '</td>'
                + '<td class="num">' + fmtMoney(isOffer ? (s.revenue || 0) : (s.downstream_revenue || 0)) + '</td>'
                + '<td class="num">' + (isOffer ? funnelNull(s.cr, '%') : funnelNull(s.downstream_cr, '%')) + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
        el.querySelectorAll('.df-focus-node').forEach((btn) => {
            btn.addEventListener('click', () => setFunnelFocus(btn.getAttribute('data-node') || '', ''));
        });
    }

    function renderFunnelPathsPager(meta) {
        const el = document.getElementById('stats-v2-funnel-paths-pager');
        if (!el) return;
        const total = Number(meta?.total || 0);
        const page = Number(meta?.page || 1);
        const per = Number(meta?.per_page || 50);
        const pages = Math.max(1, Math.ceil(total / per));
        el.innerHTML = '<span>Page ' + page + ' of ' + pages + ' (' + total + ' paths)</span>'
            + '<span class="stats-v2-funnel-pager-btns">'
            + '<button type="button" class="btn btn-sm btn-secondary" id="stats-v2-funnel-path-prev"' + (page <= 1 ? ' disabled' : '') + '>Prev</button>'
            + '<button type="button" class="btn btn-sm btn-secondary" id="stats-v2-funnel-path-next"' + (page >= pages ? ' disabled' : '') + '>Next</button>'
            + '</span>';
        document.getElementById('stats-v2-funnel-path-prev')?.addEventListener('click', () => {
            state.funnelPathPage = Math.max(1, page - 1);
            loadFunnelReport();
        });
        document.getElementById('stats-v2-funnel-path-next')?.addEventListener('click', () => {
            state.funnelPathPage = page + 1;
            loadFunnelReport();
        });
    }

    function ensureFunnelEcharts() {
        if (window.echarts) return Promise.resolve(window.echarts);
        if (funnelEchartsLoading) return funnelEchartsLoading;
        funnelEchartsLoading = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/echarts@5.5.1/dist/echarts.min.js';
            s.async = true;
            s.onload = () => resolve(window.echarts);
            s.onerror = () => reject(new Error('Could not load flow chart library'));
            document.head.appendChild(s);
        });
        return funnelEchartsLoading;
    }

    function funnelTokenSlot(token, nodeMap) {
        const p = funnelParseToken(token);
        if (p.kind === 'exit') return 'exit';
        if (p.slot) return p.slot;
        const n = nodeMap?.[token];
        return Number(n?.slot || 0) || 0;
    }

    function funnelLinkTouchesSlot(link, slot, nodeMap) {
        if (!slot) return true;
        const src = funnelTokenSlot(link.source, nodeMap);
        const tgt = funnelTokenSlot(link.target, nodeMap);
        if (slot === 'exit') return src === 'exit' || tgt === 'exit' || !!link.isExit;
        return src === slot || tgt === slot;
    }

    function applyFunnelSankeyVolumeFilter(links, volumeMode) {
        if (!links.length || volumeMode === 'all') return links.slice();
        const sorted = links.slice().sort((a, b) => b.value - a.value);
        const total = sorted.reduce((sum, l) => sum + l.value, 0) || 1;
        if (volumeMode === 'major') {
            const keep = new Set();
            let acc = 0;
            for (const l of sorted) {
                keep.add(l);
                acc += l.value;
                if (acc >= total * 0.8) break;
            }
            // Always keep at least the top link.
            if (!keep.size && sorted[0]) keep.add(sorted[0]);
            return links.filter((l) => keep.has(l));
        }
        // hide_thin: drop ribbons under 2% of total (min floor so tiny charts still filter).
        const floor = Math.max(total * 0.02, 0.0001);
        const kept = links.filter((l) => l.value >= floor);
        return kept.length ? kept : sorted.slice(0, Math.min(8, sorted.length));
    }

    function syncFunnelSankeyControls() {
        const hideExits = !!state.funnelSankeyHideExits;
        const hideBtn = document.getElementById('stats-v2-funnel-hide-exits');
        if (hideBtn) {
            hideBtn.classList.toggle('active', hideExits);
            hideBtn.setAttribute('aria-pressed', hideExits ? 'true' : 'false');
        }
        document.querySelectorAll('[data-funnel-sankey-volume]').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.funnelSankeyVolume === (state.funnelSankeyVolume || 'hide_thin'));
        });
        const slot = Number(state.funnelSankeySlot || 0);
        document.querySelectorAll('.stats-v2-funnel-slot-legend [data-slot]').forEach((btn) => {
            const key = btn.getAttribute('data-slot');
            if (key === 'exit') {
                // Muted/struck = exits currently hidden from the chart.
                btn.classList.toggle('is-muted', hideExits);
                btn.classList.toggle('is-active', !hideExits);
                btn.setAttribute('aria-pressed', hideExits ? 'false' : 'true');
                btn.title = hideExits ? 'Show exit ribbons' : 'Hide exit ribbons';
                return;
            }
            const n = parseInt(key, 10);
            const on = slot > 0 && n === slot;
            btn.classList.toggle('is-active', on);
            btn.classList.toggle('is-muted', slot > 0 && !on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        const help = document.getElementById('stats-v2-funnel-flow-help');
        if (help) {
            const bits = [];
            if (hideExits) bits.push('exits hidden');
            if ((state.funnelSankeyVolume || 'hide_thin') === 'hide_thin') bits.push('thin ribbons hidden');
            if ((state.funnelSankeyVolume || '') === 'major') bits.push('major paths only');
            if (slot > 0) bits.push('Slot ' + slot + ' only');
            help.textContent = bits.length
                ? ('Showing filtered flow (' + bits.join(', ') + '). Click a node/connection to focus journeys. Clear focus restores the full path list.')
                : 'Click a node or connection to filter paths. Use Hide exits / Hide thin / slot chips to declutter. Labels show level + LP (e.g. L2 · LP 1).';
        }
    }

    async function renderFunnelSankey(data) {
        const host = document.getElementById('stats-v2-funnel-sankey');
        if (!host || state.funnelView !== 'flow') return;
        syncFunnelSankeyControls();
        const edges = data?.edges || [];
        const nodes = data?.nodes || [];
        const steps = data?.steps || [];
        if (!edges.length && !nodes.length) {
            host.hidden = true;
            return;
        }
        if (window.matchMedia && window.matchMedia('(max-width: 767px)').matches) {
            host.hidden = true;
            return;
        }
        try {
            const echarts = await ensureFunnelEcharts();
            host.hidden = false;
            const mode = state.funnelSankeyMode || 'visitors';
            const hideExits = !!state.funnelSankeyHideExits;
            const volumeMode = state.funnelSankeyVolume || 'hide_thin';
            const slotFilter = Number(state.funnelSankeySlot || 0);
            const nodeMap = {};
            nodes.forEach((n) => { nodeMap[n.id] = n; });
            steps.forEach((s) => {
                const id = s.token;
                if (!id) return;
                if (!nodeMap[id]) nodeMap[id] = s;
                else Object.assign(nodeMap[id], s);
            });

            let sankeyLinks = [];
            edges.forEach((e) => {
                let value = Number(e.transitions || 0);
                if (mode === 'conversions') value = Number(e.conversions || 0);
                if (mode === 'revenue') value = Number(e.revenue || 0);
                if (value <= 0) return;
                sankeyLinks.push({
                    source: e.source,
                    target: e.target,
                    value: Math.max(0.0001, value),
                    conversions: Number(e.conversions || 0),
                    revenue: Number(e.revenue || 0),
                    transitions: Number(e.transitions || 0),
                });
            });

            // Synthetic exit links from step drop-off (visitors mode only — cleanest meaning).
            if (mode === 'visitors' && !hideExits) {
                steps.forEach((s) => {
                    const lvl = Number(s.level || 0);
                    if (lvl < 1 || lvl > 5) return;
                    const drop = Number(s.drop_off || 0);
                    if (drop <= 0 || !s.token) return;
                    const exitId = 'x:' + lvl;
                    nodeMap[exitId] = nodeMap[exitId] || {
                        id: exitId,
                        name: 'Did not continue',
                        level: lvl,
                        slot: 0,
                        terminal: true,
                    };
                    sankeyLinks.push({
                        source: s.token,
                        target: exitId,
                        value: drop,
                        conversions: 0,
                        revenue: 0,
                        transitions: drop,
                        isExit: true,
                    });
                });
            } else if (hideExits) {
                sankeyLinks = sankeyLinks.filter((l) => !l.isExit
                    && !String(l.source).startsWith('x:')
                    && !String(l.target).startsWith('x:'));
            }

            if (slotFilter > 0) {
                sankeyLinks = sankeyLinks.filter((l) => funnelLinkTouchesSlot(l, slotFilter, nodeMap));
            }

            sankeyLinks = applyFunnelSankeyVolumeFilter(sankeyLinks, volumeMode);

            const used = new Set();
            sankeyLinks.forEach((l) => {
                used.add(l.source);
                used.add(l.target);
            });

            const totalValue = sankeyLinks.reduce((sum, l) => sum + l.value, 0) || 1;
            // Focus already filters via API — keep remaining ribbons vivid; hover uses adjacency blur.
            const baseOpacity = (funnelNodePrefix || state.funnelEdge) ? 0.62 : 0.45;
            const theme = funnelThemeTokens();
            const exitColor = theme.exit;

            const sankeyNodes = [...used].map((id) => {
                const n = nodeMap[id] || { id };
                const p = funnelParseToken(id);
                const depth = p.kind === 'offer' ? 5 : (p.kind === 'exit' ? Math.min(5, Math.max(1, p.level)) : Math.max(0, (p.level || 1) - 1));
                const baseColor = p.kind === 'exit'
                    ? exitColor
                    : funnelSlotColor(p.slot || n.slot || 1);
                return {
                    name: id,
                    depth,
                    displayName: funnelCompactLabel(id, n),
                    fullName: n.name || id,
                    itemStyle: {
                        color: funnelPastelColor(baseColor, null, theme.dark ? 0.38 : 0.2),
                        borderColor: baseColor,
                        borderWidth: 1.5,
                    },
                    label: {
                        formatter: funnelCompactLabel(id, n),
                        fontSize: 11,
                        fontWeight: 600,
                        color: theme.text,
                    },
                    entries: Number(n.entries || n.offer_clicks || 0),
                };
            });

            // Stable slot order within each column
            sankeyNodes.sort((a, b) => {
                if (a.depth !== b.depth) return a.depth - b.depth;
                const pa = funnelParseToken(a.name);
                const pb = funnelParseToken(b.name);
                if (pa.kind !== pb.kind) return pa.kind === 'exit' ? 1 : (pb.kind === 'exit' ? -1 : 0);
                return (pa.slot || 0) - (pb.slot || 0);
            });

            const labelById = Object.fromEntries(sankeyNodes.map((n) => [n.name, n.displayName]));
            const styledLinks = sankeyLinks.map((l) => {
                const share = l.value / totalValue;
                const showPct = share >= 0.08;
                return {
                    ...l,
                    lineStyle: {
                        color: 'gradient',
                        opacity: baseOpacity,
                        curveness: 0.45,
                    },
                    edgeLabel: showPct
                        ? {
                            show: true,
                            formatter: Math.round(share * 100) + '%',
                            fontSize: 10,
                            color: theme.muted,
                        }
                        : { show: false },
                };
            });

            if (!funnelSankeyChart) {
                funnelSankeyChart = echarts.init(host);
            }
            host.style.backgroundColor = theme.surface;
            funnelSankeyChart.setOption({
                backgroundColor: theme.surface,
                tooltip: {
                    trigger: 'item',
                    backgroundColor: theme.surface,
                    borderColor: theme.border,
                    textStyle: { color: theme.text },
                    formatter: (info) => {
                        if (info.dataType === 'edge') {
                            const src = labelById[info.data.source] || info.data.source;
                            const tgt = labelById[info.data.target] || info.data.target;
                            const share = Math.round((Number(info.data.value || 0) / totalValue) * 100);
                            return (src + ' → ' + tgt
                                + '<br>Share: ' + share + '%'
                                + '<br>Visitors: ' + Number(info.data.transitions || info.data.value).toLocaleString()
                                + '<br>Conv: ' + Number(info.data.conversions || 0).toLocaleString()
                                + '<br>Revenue: ' + fmtMoney(info.data.revenue || 0));
                        }
                        const n = sankeyNodes.find((x) => x.name === info.name);
                        const title = n?.displayName || info.name;
                        const sub = n?.fullName && n.fullName !== title ? ('<br>' + n.fullName) : '';
                        return title + sub
                            + '<br>Entries: ' + Number(n?.entries || 0).toLocaleString();
                    },
                },
                series: [{
                    type: 'sankey',
                    data: sankeyNodes.map((n) => ({
                        name: n.name,
                        depth: n.depth,
                        itemStyle: n.itemStyle,
                        label: n.label,
                    })),
                    links: styledLinks,
                    emphasis: { focus: 'adjacency', lineStyle: { opacity: 0.85 } },
                    blur: { itemStyle: { opacity: 0.1 }, lineStyle: { opacity: 0.04 } },
                    lineStyle: { color: 'gradient', curveness: 0.5, opacity: Math.min(0.55, baseOpacity + 0.08) },
                    edgeLabel: { show: true },
                    nodeAlign: 'justify',
                    nodeWidth: 64,
                    nodeGap: 14,
                    layoutIterations: 40,
                    left: 8,
                    right: 8,
                    top: 8,
                    bottom: 8,
                }],
            }, true);
            funnelSankeyChart.off('click');
            funnelSankeyChart.on('click', (params) => {
                if (!params || (params.componentType !== 'series' && !params.dataType)) {
                    if (funnelNodePrefix || state.funnelEdge) clearFunnelFocus();
                    return;
                }
                if (params.dataType === 'edge' && params.data) {
                    if (params.data.isExit || String(params.data.target).startsWith('x:')) {
                        setFunnelFocus(String(params.data.source), '');
                        return;
                    }
                    setFunnelFocus('', String(params.data.source) + '>' + String(params.data.target));
                } else if (params.name && !String(params.name).startsWith('x:')) {
                    setFunnelFocus(String(params.name), '');
                }
            });
            try { funnelSankeyChart.resize(); } catch (e) { /* ignore */ }
        } catch (err) {
            console.error('[Campaign Stats] funnel sankey', err);
            host.hidden = true;
        }
    }

    async function loadFunnelReport() {
        const kpiEl = document.getElementById('stats-v2-funnel-kpi');
        if (!kpiEl) return;
        if (selectedCampaignFlowType() !== 'DeepFunnel') return;
        const seq = ++funnelLoadSeq;
        const focusNode = funnelNodePrefix;
        const focusEdge = state.funnelEdge;

        const nodeLabel = document.getElementById('stats-v2-funnel-node-label');
        if (nodeLabel) {
            nodeLabel.textContent = funnelFocusLabelText(focusNode, focusEdge);
        }
        syncFunnelCampaignLabel();
        syncFunnelFocusClearButtons();

        document.querySelectorAll('.stats-v2-funnel-mode-btn').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.funnelSankeyMode === (state.funnelSankeyMode || 'visitors'));
        });
        document.querySelectorAll('.stats-v2-funnel-path-filter').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.pathFilter === (state.funnelPathFilter || 'all'));
        });

        const params = {
            action: 'funnel',
            campaign_id: state.campaignId,
            date_from: state.dateFrom,
            date_to: state.dateTo,
            path_page: state.funnelPathPage || 1,
            path_per_page: 50,
            path_sort: state.funnelPathSort || 'revenue',
            path_order: 'desc',
            hide_zero: state.funnelHideZero ? '1' : '0',
            path_status: state.funnelPathFilter || 'all',
        };
        if (focusNode) params.node = focusNode;
        if (focusEdge) params.edge = focusEdge;

        try {
            const data = (await fetchJson(params)) || {};
            if (seq !== funnelLoadSeq) return;
            if (data.error) {
                kpiEl.innerHTML = '<span class="stats-v2-funnel-error">' + escapeHtml(data.error) + '</span>';
                return;
            }
            state.funnelData = data;
            renderFunnelKpis(data.totals);
            renderFunnelInsights(data);
            renderFunnelRetention(data.levels, data.totals);
            renderFunnelMiniBars(data);
            renderFunnelOffers(data.offers);
            renderFunnelPathTable(document.getElementById('stats-v2-funnel-top-paths'), data.paths, { limit: 8, compact: true });
            renderFunnelEdges(data.edges);
            renderFunnelMatrix(data.matrix);
            renderFunnelSteps(data.steps);
            renderFunnelPathTable(document.getElementById('stats-v2-funnel-paths'), data.paths, { compact: false });
            renderFunnelPathsPager(data.paths_meta);
            setFunnelView(state.funnelView || 'flow');
            await renderFunnelSankey(data);
        } catch (err) {
            if (seq !== funnelLoadSeq) return;
            if (!isAbortError(err)) {
                kpiEl.innerHTML = '<span class="stats-v2-funnel-error">' + escapeHtml(err.message || 'Failed to load funnel') + '</span>';
            }
        }
    }

    function setTab(tab) {
        state.tab = tab;
        savePrefs();
        document.querySelectorAll('.stats-v2-tab').forEach((el) => el.classList.toggle('active', el.dataset.tab === tab));
        document.querySelectorAll('.stats-v2-panel').forEach((el) => el.classList.toggle('active', el.dataset.panel === tab));
        // Funnel has its own Add-on metrics — hide the shared campaign KPI strip there.
        // Also toggle page class: .stats-v2-kpi-row { display:grid } overrides UA [hidden].
        const onFunnel = tab === 'funnel';
        const kpiRow = document.getElementById('stats-v2-kpi');
        if (kpiRow) {
            kpiRow.hidden = onFunnel;
            kpiRow.setAttribute('aria-hidden', onFunnel ? 'true' : 'false');
            kpiRow.classList.toggle('is-hidden-on-funnel', onFunnel);
        }
        document.querySelector('.stats-v2-page')?.classList.toggle('is-funnel-tab', onFunnel);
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

    document.querySelectorAll('[data-funnel-clear-focus]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            clearFunnelFocus();
        });
    });
    syncFunnelFocusClearButtons();

    document.getElementById('stats-v2-funnel-insight-more')?.addEventListener('click', () => {
        const wrap = document.getElementById('stats-v2-funnel-insights-wrap');
        const extra = document.getElementById('stats-v2-funnel-insights-extra');
        const more = document.getElementById('stats-v2-funnel-insight-more');
        if (!wrap) return;
        const open = !wrap.classList.contains('is-expanded');
        wrap.classList.toggle('is-expanded', open);
        if (extra) {
            if (open) {
                const cards = state.funnelInsightCards || [];
                const leftover = cards.slice(4);
                extra.hidden = leftover.length === 0;
                extra.innerHTML = leftover.map((c) => funnelInsightCardHtml(c)).join('');
                bindFunnelInsightClicks(extra);
            } else {
                extra.hidden = true;
                extra.innerHTML = '';
            }
        }
        if (more) {
            more.setAttribute('aria-expanded', open ? 'true' : 'false');
            more.textContent = open ? 'Hide extra insights' : 'View all insights →';
        }
    });

    document.getElementById('stats-v2-funnel-filter-toggle')?.addEventListener('click', (e) => {
        e.stopPropagation();
        const panel = document.getElementById('stats-v2-funnel-filter-panel');
        const toggle = document.getElementById('stats-v2-funnel-filter-toggle');
        if (!panel) return;
        const open = panel.hidden;
        panel.hidden = !open;
        toggle?.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('click', (e) => {
        const menu = document.querySelector('.stats-v2-funnel-filter-menu');
        const panel = document.getElementById('stats-v2-funnel-filter-panel');
        const toggle = document.getElementById('stats-v2-funnel-filter-toggle');
        if (!menu || !panel || panel.hidden) return;
        if (menu.contains(e.target)) return;
        panel.hidden = true;
        toggle?.setAttribute('aria-expanded', 'false');
    });

    document.querySelectorAll('[data-funnel-open-details]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const key = btn.getAttribute('data-funnel-open-details');
            const el = document.getElementById(
                key === 'edges' ? 'stats-v2-funnel-details-edges' : 'stats-v2-funnel-details-offers-paths'
            );
            if (!el) return;
            el.open = true;
            el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    });

    document.querySelectorAll('.stats-v2-funnel-subtab').forEach((btn) => {
        btn.addEventListener('click', () => setFunnelView(btn.dataset.funnelView || 'flow'));
    });

    document.getElementById('stats-v2-funnel-matrix-metric')?.addEventListener('change', (e) => {
        state.funnelMatrixMetric = e.target.value || 'drop_off_pct';
        savePrefs();
        renderFunnelMatrix(state.funnelData?.matrix);
    });

    document.getElementById('stats-v2-funnel-path-sort')?.addEventListener('change', (e) => {
        state.funnelPathSort = e.target.value || 'revenue';
        state.funnelPathPage = 1;
        savePrefs();
        if (state.tab === 'funnel') loadFunnelReport();
    });

    document.getElementById('stats-v2-funnel-hide-zero')?.addEventListener('change', (e) => {
        state.funnelHideZero = !!e.target.checked;
        state.funnelPathPage = 1;
        savePrefs();
        if (state.tab === 'funnel') loadFunnelReport();
    });

    document.querySelectorAll('[data-funnel-sankey-mode]').forEach((btn) => {
        btn.addEventListener('click', () => {
            state.funnelSankeyMode = btn.dataset.funnelSankeyMode || 'visitors';
            savePrefs();
            document.querySelectorAll('[data-funnel-sankey-mode]').forEach((b) => {
                b.classList.toggle('active', b === btn);
            });
            renderFunnelSankey(state.funnelData);
        });
    });

    document.getElementById('stats-v2-funnel-hide-exits')?.addEventListener('click', () => {
        state.funnelSankeyHideExits = !state.funnelSankeyHideExits;
        savePrefs();
        renderFunnelSankey(state.funnelData);
    });

    document.querySelectorAll('[data-funnel-sankey-volume]').forEach((btn) => {
        btn.addEventListener('click', () => {
            state.funnelSankeyVolume = btn.dataset.funnelSankeyVolume || 'hide_thin';
            savePrefs();
            renderFunnelSankey(state.funnelData);
        });
    });

    document.querySelectorAll('.stats-v2-funnel-slot-legend [data-slot]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const key = btn.getAttribute('data-slot');
            if (key === 'exit') {
                state.funnelSankeyHideExits = !state.funnelSankeyHideExits;
                savePrefs();
                renderFunnelSankey(state.funnelData);
                return;
            }
            const n = parseInt(key, 10) || 0;
            state.funnelSankeySlot = (state.funnelSankeySlot === n) ? 0 : n;
            savePrefs();
            renderFunnelSankey(state.funnelData);
        });
    });

    document.querySelectorAll('[data-path-filter]').forEach((btn) => {
        btn.addEventListener('click', () => {
            state.funnelPathFilter = btn.dataset.pathFilter || 'all';
            state.funnelPathPage = 1;
            savePrefs();
            document.querySelectorAll('[data-path-filter]').forEach((b) => {
                b.classList.toggle('active', b === btn);
            });
            if (state.tab === 'funnel') loadFunnelReport();
        });
    });

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (state.tab !== 'funnel') return;
        if (funnelNodePrefix || state.funnelEdge) {
            clearFunnelFocus();
            return;
        }
        if (state.funnelSankeySlot) {
            state.funnelSankeySlot = 0;
            savePrefs();
            renderFunnelSankey(state.funnelData);
        }
    });

    window.addEventListener('kuma-theme-change', () => {
        if (state.tab !== 'funnel' || state.funnelView !== 'flow') return;
        if (state.funnelData) renderFunnelSankey(state.funnelData);
    });

    // Sync control defaults from prefs
    const matrixMetricSel = document.getElementById('stats-v2-funnel-matrix-metric');
    if (matrixMetricSel) matrixMetricSel.value = state.funnelMatrixMetric;
    const pathSortSel = document.getElementById('stats-v2-funnel-path-sort');
    if (pathSortSel) pathSortSel.value = state.funnelPathSort;
    const hideZeroCb = document.getElementById('stats-v2-funnel-hide-zero');
    if (hideZeroCb) hideZeroCb.checked = !!state.funnelHideZero;
    document.querySelectorAll('[data-funnel-sankey-mode]').forEach((b) => {
        b.classList.toggle('active', b.dataset.funnelSankeyMode === state.funnelSankeyMode);
    });
    syncFunnelSankeyControls();
    document.querySelectorAll('[data-path-filter]').forEach((b) => {
        b.classList.toggle('active', b.dataset.pathFilter === state.funnelPathFilter);
    });
    setFunnelView(state.funnelView);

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

    function setStatsColumnPickerOpen(open) {
        const picker = document.getElementById('stats-v2-column-picker');
        const toggle = document.getElementById('stats-v2-customize-columns');
        if (!picker) return;
        if (open) {
            picker.classList.remove('hidden');
            picker.classList.add('is-open');
            picker.removeAttribute('hidden');
            if (toggle) toggle.setAttribute('aria-expanded', 'true');
            syncColumnPicker();
        } else {
            picker.classList.add('hidden');
            picker.classList.remove('is-open');
            picker.setAttribute('hidden', '');
            if (toggle) toggle.setAttribute('aria-expanded', 'false');
        }
    }

    document.getElementById('stats-v2-customize-columns')?.addEventListener('click', (e) => {
        e.stopPropagation();
        const picker = document.getElementById('stats-v2-column-picker');
        const open = !picker || picker.classList.contains('hidden') || picker.hasAttribute('hidden');
        setStatsColumnPickerOpen(open);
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
        e.stopPropagation();
        const btn = e.target.closest('.col-move');
        if (!btn) return;
        e.preventDefault();
        const col = btn.closest('label')?.querySelector('.col-toggle')?.dataset.col;
        moveVisibleColumn(col, Number(btn.dataset.dir));
    });

    document.addEventListener('click', () => {
        const picker = document.getElementById('stats-v2-column-picker');
        if (picker && !picker.classList.contains('hidden')) setStatsColumnPickerOpen(false);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        const picker = document.getElementById('stats-v2-column-picker');
        if (picker && !picker.classList.contains('hidden')) setStatsColumnPickerOpen(false);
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
    document.getElementById('stats-v2-campaign-search')?.addEventListener('input', (e) => {
        filterCampaignSelect(e.target.value || '');
    });
    document.getElementById('stats-v2-campaign')?.addEventListener('change', () => {
        syncEditCampaignButton();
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
    syncEditCampaignButton();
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
