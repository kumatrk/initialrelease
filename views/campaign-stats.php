<?php
/** Campaign Stats — main reporting workspace. */
$__viewFile = __FILE__;
require __DIR__ . '/_deny_direct.php';

use SimpleKuma\Auth\Csrf;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Entity\Campaign;
use SimpleKuma\Utils\Formatter;

$campaignEntity = new Campaign($GLOBALS['db']);
$allCampaigns = $campaignEntity->getAll();
$permission = $GLOBALS['permission'] ?? null;
$canEditCampaign = !$permission || $permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT);

$userTimezone = $GLOBALS['userTimezone'] ?? 'UTC';
$userCurrency = $GLOBALS['userCurrency'] ?? 'USD';
$today = Formatter::getTodayInTimezone($userTimezone);

$selectedCampaignId = isset($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null;
$selectedCampaignIds = [];
$campaignIdsRaw = trim((string) ($_GET['campaign_ids'] ?? ''));
$selectAllCampaigns = strcasecmp($campaignIdsRaw, 'all') === 0;
if ($selectAllCampaigns) {
    foreach ($allCampaigns as $camp) {
        $cid = (int) ($camp['id'] ?? 0);
        if ($cid > 0) {
            $selectedCampaignIds[] = $cid;
        }
    }
} elseif ($campaignIdsRaw !== '') {
    foreach (explode(',', $campaignIdsRaw) as $part) {
        $cid = (int) trim($part);
        if ($cid > 0) {
            $selectedCampaignIds[] = $cid;
        }
    }
    $selectedCampaignIds = array_values(array_unique($selectedCampaignIds));
}
if ($selectedCampaignIds === [] && $selectedCampaignId !== null && $selectedCampaignId > 0) {
    $selectedCampaignIds = [$selectedCampaignId];
}
if ($selectedCampaignIds === [] && count($allCampaigns) > 0) {
    $selectedCampaignIds = [(int) $allCampaigns[0]['id']];
}
$selectedCampaignId = $selectedCampaignIds[0] ?? null;
$isMultiCampaign = $selectAllCampaigns || count($selectedCampaignIds) > 1;

$hasCampaign = $selectedCampaignId !== null && $selectedCampaignId > 0;

$dateFrom = $_GET['date_from'] ?? $today;
$dateTo = $_GET['date_to'] ?? $today;

$apiBase = APP_BASE_URL . '/api-campaign-stats.php';
$savedViewsApi = APP_BASE_URL . '/api-campaign-stats-saved-views.php';

$statsJsPath = __DIR__ . '/../public/assets/js/campaign-stats.js';
$statsJsVer = file_exists($statsJsPath) ? (string)filemtime($statsJsPath) : '1';
?>
<link rel="stylesheet" href="<?= htmlspecialchars(sk_css_href('assets/css/campaign-stats.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(sk_css_href('assets/css/mobile-campaign-stats.css')) ?>">

<div class="stats-v2-page" id="stats-v2-app"
     data-api-base="<?= htmlspecialchars($apiBase) ?>"
     data-saved-views-api="<?= htmlspecialchars($savedViewsApi) ?>"
     data-campaign-id="<?= (int)($selectedCampaignId ?? 0) ?>"
     data-campaign-ids="<?= htmlspecialchars($selectAllCampaigns ? 'all' : implode(',', $selectedCampaignIds)) ?>"
     data-multi-campaign="<?= $isMultiCampaign ? '1' : '0' ?>"
     data-date-from="<?= htmlspecialchars($dateFrom) ?>"
     data-date-to="<?= htmlspecialchars($dateTo) ?>"
     data-today="<?= htmlspecialchars($today) ?>"
     data-user-timezone="<?= htmlspecialchars($userTimezone) ?>"
     data-currency="<?= htmlspecialchars($userCurrency) ?>"
     data-meta-api="<?= htmlspecialchars(APP_BASE_URL . '/api-meta-entity.php') ?>"
     data-csrf="<?= htmlspecialchars(Csrf::ensureToken()) ?>">

    <div class="stats-v2-header">
        <div>
            <h1 class="page-title">Campaign Stats</h1>
        </div>
    </div>
    <div id="stats-v2-flash" class="stats-v2-flash hidden" role="alert" hidden></div>
    <?php if (!$hasCampaign): ?>
    <div class="stats-v2-message error">Select or create a campaign to view stats.</div>
    <?php else: ?>
    <div class="stats-v2-filters card">
        <div class="stats-v2-filter-row">
            <div class="stats-v2-field stats-v2-field-campaign">
                <label for="stats-v2-campaign">Campaign</label>
                <?php
                $selectedSet = array_fill_keys($selectedCampaignIds, true);
                $primaryCampaignId = (int) ($selectedCampaignId ?? 0);
                ?>
                <div class="stats-v2-campaign-scope" id="stats-v2-campaign-scope">
                    <div class="stats-v2-campaign-single<?= $isMultiCampaign ? ' hidden' : '' ?>" id="stats-v2-campaign-single-wrap">
                        <input type="search"
                               id="stats-v2-campaign-search"
                               class="stats-v2-campaign-search"
                               placeholder="Search campaigns (type 2–3 characters)…"
                               autocomplete="off"
                               aria-label="Search campaigns">
                        <div class="stats-v2-campaign-single-row">
                            <select id="stats-v2-campaign" aria-label="Campaign">
                                <?php foreach ($allCampaigns as $camp):
                                    $cid = (int) $camp['id'];
                                    $cname = (string)($camp['name'] ?? '');
                                    ?>
                                    <option value="<?= $cid ?>"
                                            data-flow-type="<?= htmlspecialchars((string)($camp['flow_type'] ?? ''), ENT_QUOTES) ?>"
                                            data-search="<?= htmlspecialchars(strtolower('#' . $cid . ' ' . $cname), ENT_QUOTES) ?>"
                                            <?= $primaryCampaignId === $cid ? 'selected' : '' ?>>
                                        #<?= $cid ?> - <?= htmlspecialchars($cname) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($canEditCampaign && $primaryCampaignId > 0): ?>
                            <a href="?page=campaign-list&amp;action=edit&amp;id=<?= (int)$primaryCampaignId ?>"
                               class="btn btn-sm btn-outline"
                               id="stats-v2-edit-campaign"
                               title="Edit this campaign">
                                Edit
                            </a>
                            <?php elseif ($canEditCampaign): ?>
                            <a href="#"
                               class="btn btn-sm btn-outline hidden"
                               id="stats-v2-edit-campaign"
                               title="Edit this campaign"
                               hidden>
                                Edit
                            </a>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm btn-outline" id="stats-v2-combine-open" title="Combine multiple campaigns">
                                Combine…
                            </button>
                        </div>
                    </div>
                    <div class="stats-v2-campaign-multi<?= $isMultiCampaign ? '' : ' hidden' ?>" id="stats-v2-campaign-multi-wrap">
                        <div class="stats-v2-campaign-multi-bar">
                            <span class="stats-v2-campaign-multi-badge" id="stats-v2-campaign-multi-label">
                                <?php if ($selectAllCampaigns): ?>
                                    All campaigns
                                <?php else: ?>
                                    <?= count($selectedCampaignIds) ?> campaigns combined
                                <?php endif; ?>
                            </span>
                            <button type="button" class="btn btn-sm btn-outline" id="stats-v2-combine-edit">Edit</button>
                            <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-combine-clear">Single campaign</button>
                        </div>
                    </div>
                    <div class="stats-v2-combine-panel hidden" id="stats-v2-combine-panel" hidden>
                        <div class="stats-v2-combine-panel-head">
                            <strong>Combine campaigns</strong>
                            <button type="button" class="stats-v2-combine-close" id="stats-v2-combine-close" aria-label="Close">×</button>
                        </div>
                        <input type="search" id="stats-v2-combine-search" class="stats-v2-combine-search" placeholder="Search campaigns…" autocomplete="off">
                        <label class="stats-v2-combine-all">
                            <input type="checkbox" id="stats-v2-campaign-all"<?= $selectAllCampaigns ? ' checked' : '' ?>>
                            All campaigns
                        </label>
                        <div class="stats-v2-combine-list" id="stats-v2-combine-list" role="group" aria-label="Campaigns to combine">
                            <?php foreach ($allCampaigns as $camp):
                                $cid = (int) $camp['id'];
                                $checked = !$selectAllCampaigns && isset($selectedSet[$cid]);
                                ?>
                                <label class="stats-v2-combine-item" data-campaign-name="<?= htmlspecialchars(strtolower((string) $camp['name']), ENT_QUOTES) ?>" data-campaign-id="<?= $cid ?>">
                                    <input type="checkbox" class="stats-v2-combine-cb" value="<?= $cid ?>"
                                           data-flow-type="<?= htmlspecialchars((string)($camp['flow_type'] ?? ''), ENT_QUOTES) ?>"
                                           <?= $checked ? 'checked' : '' ?>
                                           <?= $selectAllCampaigns ? 'disabled' : '' ?>>
                                    <span>#<?= $cid ?> - <?= htmlspecialchars($camp['name']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="stats-v2-combine-actions">
                            <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-combine-cancel">Cancel</button>
                            <button type="button" class="btn btn-sm btn-primary" id="stats-v2-combine-done">Done</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="stats-v2-field">
                <label for="stats-v2-date-from">From</label>
                <input type="date" id="stats-v2-date-from" value="<?= htmlspecialchars($dateFrom) ?>">
            </div>
            <div class="stats-v2-field">
                <label for="stats-v2-date-to">To</label>
                <input type="date" id="stats-v2-date-to" value="<?= htmlspecialchars($dateTo) ?>">
            </div>
            <div class="stats-v2-filter-actions">
                <div class="stats-v2-presets">
                    <button type="button" class="btn btn-sm btn-secondary" data-preset="today">Today</button>
                    <button type="button" class="btn btn-sm btn-secondary" data-preset="yesterday">Yesterday</button>
                    <button type="button" class="btn btn-sm btn-secondary" data-preset="last7">Last 7</button>
                    <button type="button" class="btn btn-sm btn-secondary" data-preset="last30">Last 30</button>
                </div>
                <button type="button" class="btn btn-primary" id="stats-v2-apply-filters">Apply</button>
                <button type="button" class="btn btn-sm btn-outline stats-v2-advanced-toggle" id="stats-v2-advanced-toggle" aria-expanded="false">Advanced filters</button>
            </div>
        </div>
        <div class="stats-v2-advanced-panel hidden" id="stats-v2-advanced-panel">
            <div class="stats-v2-field stats-v2-field-ts hidden" id="stats-v2-traffic-source-wrap">
                <label for="stats-v2-traffic-source">Traffic source</label>
                <select id="stats-v2-traffic-source">
                    <option value="">All traffic sources</option>
                </select>
            </div>
            <div class="stats-v2-field stats-v2-field-offer hidden" id="stats-v2-offer-wrap">
                <label for="stats-v2-offer">Offer</label>
                <select id="stats-v2-offer">
                    <option value="">All offers</option>
                </select>
            </div>
            <div class="stats-v2-field stats-v2-field-landing hidden" id="stats-v2-landing-wrap">
                <label for="stats-v2-landing">Landing page</label>
                <select id="stats-v2-landing">
                    <option value="">All landing pages</option>
                </select>
            </div>
            <div class="stats-v2-field stats-v2-field-token hidden" id="stats-v2-token-wrap">
                <label for="stats-v2-token-param">Token filter</label>
                <select id="stats-v2-token-param">
                    <option value="">Any token</option>
                </select>
            </div>
            <div class="stats-v2-field stats-v2-field-token-value hidden" id="stats-v2-token-value-wrap">
                <label for="stats-v2-token-value">Token value</label>
                <input type="text" id="stats-v2-token-value" list="stats-v2-token-values-list" placeholder="Exact value…" autocomplete="off">
                <datalist id="stats-v2-token-values-list"></datalist>
            </div>
            <div class="stats-v2-field stats-v2-field-search">
                <label for="stats-v2-breakdown-search">Filter breakdown rows</label>
                <input type="search" id="stats-v2-breakdown-search" placeholder="Search name in current report…" autocomplete="off">
            </div>
            <p class="stats-v2-advanced-hint">Offer, landing, traffic source, and token filters apply to KPIs, charts, and breakdown. Row search filters the loaded table only.</p>
        </div>
    </div>

    <div class="stats-v2-kpi-row" id="stats-v2-kpi">
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
        <div class="stats-v2-kpi-card skeleton"></div>
    </div>

    <div class="stats-v2-tabs">
        <button type="button" class="stats-v2-tab active" data-tab="overview">Overview</button>
        <button type="button" class="stats-v2-tab" data-tab="breakdown">Breakdown</button>
        <button type="button" class="stats-v2-tab" data-tab="chart">Chart</button>
        <button type="button" class="stats-v2-tab hidden" data-tab="funnel" id="stats-v2-tab-funnel">Funnel</button>
    </div>

    <div class="stats-v2-panel stats-v2-panel-overview active" data-panel="overview">
        <div class="card stats-v2-efficiency-wrap">
            <h3>Efficiency metrics</h3>
            <div class="stats-v2-efficiency-grid" id="stats-v2-overview-efficiency"></div>
        </div>
        <div class="card stats-v2-chart-wrap">
            <div class="stats-v2-chart-header">
                <h3>Performance Trend</h3>
                <div class="stats-v2-chart-header-actions">
                    <div class="stats-v2-chart-metrics stats-v2-overview-chart-metrics">
                        <label><input type="checkbox" class="overview-chart-metric" value="visitors" checked> Visitors</label>
                        <label><input type="checkbox" class="overview-chart-metric" value="clicks" checked> Clicks</label>
                        <label><input type="checkbox" class="overview-chart-metric" value="conversions" checked> Conversions</label>
                        <label><input type="checkbox" class="overview-chart-metric" value="cost" checked> Cost</label>
                        <label><input type="checkbox" class="overview-chart-metric" value="revenue" checked> Revenue</label>
                    </div>
                    <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-toggle-chart">Collapse</button>
                </div>
            </div>
            <div class="stats-v2-chart-body" id="stats-v2-overview-chart-area">
                <canvas id="stats-v2-overview-chart"></canvas>
            </div>
        </div>
    </div>

    <div class="stats-v2-panel stats-v2-panel-breakdown" data-panel="breakdown">
        <div class="card stats-v2-breakdown-config">
            <div class="stats-v2-dimensions">
                <label class="stats-v2-dim-label" for="stats-v2-dim-preset">Quick preset</label>
                <select id="stats-v2-dim-preset" class="stats-v2-dim-preset-select">
                    <option value="">Custom…</option>
                </select>
                <span class="stats-v2-dim-label">Break down by</span>
                <div id="stats-v2-dimension-tags" class="stats-v2-dimension-tags"></div>
                <select id="stats-v2-add-dimension" class="stats-v2-add-dimension">
                    <option value="">+ Add dimension</option>
                </select>
            </div>
            <div class="stats-v2-breakdown-actions">
                <div class="stats-v2-saved-views" id="stats-v2-saved-views-wrap">
                    <select id="stats-v2-saved-view" class="stats-v2-saved-view-select" title="Saved views">
                        <option value="">Saved views…</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-save-view" title="Save current breakdown config">Save view</button>
                    <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-delete-view" title="Delete selected view">Delete</button>
                </div>
                <div class="stats-v2-breakdown-run">
                    <label class="stats-v2-checkbox"><input type="checkbox" id="stats-v2-show-totals" checked> Show totals</label>
                    <label class="stats-v2-layout-label" for="stats-v2-layout" title="Nested expands one dimension at a time; Flat shows all selected dimensions as columns">
                        Layout
                        <select id="stats-v2-layout" aria-label="Breakdown layout">
                            <option value="nested">Nested</option>
                            <option value="flat">Flat table</option>
                        </select>
                    </label>
                    <select id="stats-v2-density">
                        <option value="comfortable">Comfortable</option>
                        <option value="compact">Compact</option>
                    </select>
                    <button type="button" class="btn btn-primary" id="stats-v2-run-report">Run Report</button>
                </div>
            </div>
        </div>
        <div class="card stats-v2-table-card">
            <div class="stats-v2-table-toolbar">
                <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-export-csv">Export CSV</button>
                <div class="kuma-column-picker-wrap">
                    <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-customize-columns" aria-expanded="false" aria-controls="stats-v2-column-picker">Columns</button>
                    <div id="stats-v2-column-picker" class="stats-v2-column-picker kuma-column-picker hidden" role="dialog" aria-label="Choose columns" hidden>
                        <p class="kuma-column-picker-hint">Toggle columns. Use arrows to reorder.</p>
                        <label><input type="checkbox" class="col-toggle" data-col="visitors" checked> Visitors</label>
                        <label><input type="checkbox" class="col-toggle" data-col="lp_only"> LP clicks</label>
                        <label><input type="checkbox" class="col-toggle" data-col="lp_clicks" checked> Clicks</label>
                        <label><input type="checkbox" class="col-toggle" data-col="ctr" checked> CTR</label>
                        <label><input type="checkbox" class="col-toggle" data-col="cpc"> CPC</label>
                        <label><input type="checkbox" class="col-toggle" data-col="cpv"> CPV</label>
                        <label><input type="checkbox" class="col-toggle" data-col="cpm"> CPM</label>
                        <label><input type="checkbox" class="col-toggle" data-col="ecpm"> eCPM</label>
                        <label><input type="checkbox" class="col-toggle" data-col="epc"> EPC</label>
                        <label><input type="checkbox" class="col-toggle" data-col="conversions" checked> Conversions</label>
                        <label><input type="checkbox" class="col-toggle" data-col="optins" checked> Opt-ins</label>
                        <label><input type="checkbox" class="col-toggle" data-col="cr" checked> CR</label>
                        <label><input type="checkbox" class="col-toggle" data-col="cost" checked> Cost</label>
                        <label><input type="checkbox" class="col-toggle" data-col="revenue" checked> Revenue</label>
                        <label><input type="checkbox" class="col-toggle" data-col="profit" checked> Profit</label>
                        <label><input type="checkbox" class="col-toggle" data-col="roi" checked> ROI</label>
                        <label><input type="checkbox" class="col-toggle" data-col="bot_pct" checked> Bot %</label>
                        <label><input type="checkbox" class="col-toggle" data-col="bot_clicks"> Bots</label>
                        <span class="stats-v2-col-note">Meta columns stay off until you check them. Numbers show on mapped Ad and Ad set rows.</span>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_impressions"> Meta impressions</label>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_reach"> Meta reach</label>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_clicks"> Meta clicks</label>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_ctr"> Meta CTR</label>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_cpc"> Meta CPC</label>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_cpm"> Meta CPM</label>
                        <label><input type="checkbox" class="col-toggle" data-col="meta_spend"> Meta spend</label>
                    </div>
                </div>
            </div>
            <p id="stats-v2-meta-controls-note" class="stats-v2-meta-note" hidden>Pause and Activate change the whole ad or ad set in Meta, including traffic that is not in this row.</p>
            <div id="stats-v2-breakdown-message" class="stats-v2-message"></div>
            <div class="stats-v2-table-scroll">
                <table class="stats-v2-table" id="stats-v2-breakdown-table">
                    <thead>
                        <tr id="stats-v2-breakdown-head">
                            <th data-col="name">Name</th>
                            <th class="num" data-col="visitors">Visitors</th>
                            <th class="num" data-col="lp_clicks">Clicks</th>
                            <th class="num" data-col="ctr">CTR</th>
                            <th class="num" data-col="conversions">Conv.</th>
                            <th class="num" data-col="optins">Opt-ins</th>
                            <th class="num" data-col="cr">CR</th>
                            <th class="num" data-col="cost">Cost</th>
                            <th class="num" data-col="revenue">Revenue</th>
                            <th class="num" data-col="profit">Profit</th>
                            <th class="num" data-col="roi">ROI</th>
                            <th class="num" data-col="bot_pct">Bot %</th>
                            <th class="num" data-col="bot_clicks">Bots</th>
                            <th class="num" data-col="lp_only" title="Landing page clicks">LP clicks</th>
                            <th class="num" data-col="cpc" title="Cost divided by clicks">CPC</th>
                            <th class="num" data-col="cpv" title="Cost divided by visitors">CPV</th>
                            <th class="num" data-col="cpm" title="Cost per 1,000 visitors">CPM</th>
                            <th class="num" data-col="ecpm" title="Revenue per 1,000 visitors">eCPM</th>
                            <th class="num" data-col="epc" title="Revenue divided by clicks">EPC</th>
                            <th class="num" data-col="meta_impressions" title="Impressions reported by Meta">Meta impressions</th>
                            <th class="num" data-col="meta_reach" title="People reached on a single day. A range of days stays blank.">Meta reach</th>
                            <th class="num" data-col="meta_clicks" title="Clicks reported by Meta. These are not Kuma visitors.">Meta clicks</th>
                            <th class="num" data-col="meta_ctr" title="Meta clicks divided by Meta impressions">Meta CTR</th>
                            <th class="num" data-col="meta_cpc" title="Meta spend divided by Meta clicks">Meta CPC</th>
                            <th class="num" data-col="meta_cpm" title="Meta spend per 1,000 Meta impressions">Meta CPM</th>
                            <th class="num" data-col="meta_spend" title="Spend reported by Meta">Meta spend</th>
                        </tr>
                    </thead>
                    <tbody id="stats-v2-breakdown-body">
                        <tr><td colspan="10" class="stats-v2-empty">Configure dimensions and click Run Report</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="stats-v2-pagination" id="stats-v2-pagination"></div>
        </div>
    </div>

    <div class="stats-v2-panel stats-v2-panel-chart" data-panel="chart">
        <div class="stats-v2-insights" id="stats-v2-insights">
            <div class="stats-v2-insights-hero">
                <div class="stats-v2-insights-hero-copy">
                    <p class="stats-v2-insights-kicker">Chart insights</p>
                    <h2 class="stats-v2-insights-title">When does this campaign win?</h2>
                    <p class="stats-v2-insights-sub">Hour and day-of-week angles load only when you open this tab — Overview stays fast.</p>
                </div>
                <div class="stats-v2-insights-pills" id="stats-v2-insights-highlights" aria-live="polite">
                    <div class="stats-v2-insight-pill stats-v2-insight-pill--muted">Open tab to load insights…</div>
                </div>
            </div>

            <div class="stats-v2-insights-grid">
                <article class="card stats-v2-insight-card">
                    <header class="stats-v2-insight-card-head">
                        <div>
                            <h3>By hour</h3>
                            <p class="stats-v2-insight-card-sub">Profit by hour of day across the selected range</p>
                        </div>
                        <div class="stats-v2-insight-metric-toggle" data-insight="hour" role="group" aria-label="Hour chart metric">
                            <button type="button" class="stats-v2-insight-metric is-active" data-metric="profit">Profit</button>
                            <button type="button" class="stats-v2-insight-metric" data-metric="visitors">Visitors</button>
                            <button type="button" class="stats-v2-insight-metric" data-metric="conversions">Conv.</button>
                        </div>
                    </header>
                    <div class="stats-v2-insight-chart-body">
                        <canvas id="stats-v2-insight-hour"></canvas>
                    </div>
                </article>

                <article class="card stats-v2-insight-card">
                    <header class="stats-v2-insight-card-head">
                        <div>
                            <h3>By day of week</h3>
                            <p class="stats-v2-insight-card-sub">Monday–Sunday performance across the selected range</p>
                        </div>
                        <div class="stats-v2-insight-metric-toggle" data-insight="day_of_week" role="group" aria-label="Day chart metric">
                            <button type="button" class="stats-v2-insight-metric is-active" data-metric="profit">Profit</button>
                            <button type="button" class="stats-v2-insight-metric" data-metric="visitors">Visitors</button>
                            <button type="button" class="stats-v2-insight-metric" data-metric="conversions">Conv.</button>
                        </div>
                    </header>
                    <div class="stats-v2-insight-chart-body">
                        <canvas id="stats-v2-insight-dow"></canvas>
                    </div>
                </article>
            </div>

            <article class="card stats-v2-insight-card stats-v2-insight-card--wide">
                <header class="stats-v2-insight-card-head">
                    <div>
                        <h3>Timeline</h3>
                        <p class="stats-v2-insight-card-sub">Same trend series as Overview — enlarge it here with metric toggles</p>
                    </div>
                    <div class="stats-v2-chart-toolbar stats-v2-chart-toolbar--inline">
                        <select id="stats-v2-chart-granularity" aria-label="Timeline granularity">
                            <option value="auto">Auto</option>
                            <option value="hour">Hour</option>
                            <option value="day">Day</option>
                        </select>
                        <div class="stats-v2-chart-metrics">
                            <label><input type="checkbox" class="chart-metric" value="visitors" checked> Visitors</label>
                            <label><input type="checkbox" class="chart-metric" value="clicks" checked> Clicks</label>
                            <label><input type="checkbox" class="chart-metric" value="conversions" checked> Conversions</label>
                            <label><input type="checkbox" class="chart-metric" value="cost" checked> Cost</label>
                            <label><input type="checkbox" class="chart-metric" value="revenue" checked> Revenue</label>
                        </div>
                    </div>
                </header>
                <div class="stats-v2-chart-body stats-v2-chart-body--main">
                    <canvas id="stats-v2-chart"></canvas>
                </div>
            </article>

            <div class="stats-v2-insights-status hidden" id="stats-v2-insights-status" role="status"></div>
        </div>
    </div>

    <div class="stats-v2-panel stats-v2-panel-funnel" data-panel="funnel">
        <div class="card stats-v2-funnel-analytics-card">
            <div class="stats-v2-funnel-hero">
                <div class="stats-v2-funnel-hero-left">
                    <h2 class="stats-v2-funnel-hero-title">Deep Funnel Analytics</h2>
                    <span class="stats-v2-funnel-addon-badge">Add-on</span>
                </div>
                <p class="stats-v2-funnel-hero-sub" id="stats-v2-funnel-campaign-label">Campaign</p>
            </div>
            <div class="stats-v2-funnel-kpi" id="stats-v2-funnel-kpi" aria-live="polite"></div>
        </div>

        <div class="card stats-v2-funnel-insights-card" id="stats-v2-funnel-insights-wrap">
            <div class="stats-v2-funnel-insights-head">
                <div class="stats-v2-funnel-insights-title">
                    <span class="stats-v2-funnel-insights-bulb" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18h6"/><path d="M10 22h4"/><path d="M12 2a7 7 0 0 0-4 12c.6.6 1 1.5 1 2.4V18h6v-1.6c0-.9.4-1.8 1-2.4A7 7 0 0 0 12 2z"/></svg>
                    </span>
                    <strong>Campaign insights</strong>
                    <span class="stats-v2-funnel-insights-badge" id="stats-v2-funnel-insights-badge" hidden>0 opportunities</span>
                </div>
                <button type="button" class="stats-v2-funnel-insight-more" id="stats-v2-funnel-insight-more" hidden>View all insights →</button>
            </div>
            <div id="stats-v2-funnel-insights" class="stats-v2-funnel-insights"></div>
            <div id="stats-v2-funnel-insights-extra" class="stats-v2-funnel-insights-extra" hidden></div>
        </div>

        <div class="stats-v2-funnel-subnav" role="tablist" aria-label="Funnel views">
            <button type="button" class="stats-v2-funnel-subtab active" data-funnel-view="flow" role="tab" aria-selected="true">Flow</button>
            <button type="button" class="stats-v2-funnel-subtab" data-funnel-view="levels" role="tab" aria-selected="false">Levels</button>
            <button type="button" class="stats-v2-funnel-subtab" data-funnel-view="paths" role="tab" aria-selected="false">Paths</button>
            <div class="stats-v2-funnel-focus-wrap">
                <span id="stats-v2-funnel-node-label" class="stats-v2-funnel-focus-label">All journeys</span>
                <div class="stats-v2-funnel-filter-menu">
                    <button type="button" class="stats-v2-funnel-filter-toggle" id="stats-v2-funnel-filter-toggle" aria-expanded="false" aria-controls="stats-v2-funnel-filter-panel">Filter</button>
                    <div class="stats-v2-funnel-filter-panel" id="stats-v2-funnel-filter-panel" hidden>
                        <p class="stats-v2-funnel-filter-heading">Chart options</p>
                        <button type="button" class="stats-v2-funnel-mode-btn stats-v2-funnel-filter-row" id="stats-v2-funnel-hide-exits" data-funnel-hide-exits aria-pressed="true">Hide exits</button>
                        <p class="stats-v2-funnel-filter-heading">Ribbons</p>
                        <div class="stats-v2-funnel-filter-stack" role="group" aria-label="Ribbon volume">
                            <button type="button" class="stats-v2-funnel-mode-btn stats-v2-funnel-filter-row" data-funnel-sankey-volume="all">All ribbons</button>
                            <button type="button" class="stats-v2-funnel-mode-btn stats-v2-funnel-filter-row active" data-funnel-sankey-volume="hide_thin">Hide thin</button>
                            <button type="button" class="stats-v2-funnel-mode-btn stats-v2-funnel-filter-row" data-funnel-sankey-volume="major">Major only</button>
                        </div>
                    </div>
                </div>
                <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-funnel-clear-node" data-funnel-clear-focus hidden aria-hidden="true">Clear focus</button>
            </div>
        </div>

        <div class="stats-v2-funnel-view active" data-funnel-panel="flow">
            <div class="card stats-v2-funnel-card stats-v2-funnel-flow-primary">
                <div class="stats-v2-funnel-card-head">
                    <h3>Funnel flow</h3>
                    <div class="stats-v2-funnel-flow-actions">
                        <div class="stats-v2-funnel-sankey-modes" role="group" aria-label="Flow metric">
                            <button type="button" class="stats-v2-funnel-mode-btn active" data-funnel-sankey-mode="visitors">Visitors</button>
                            <button type="button" class="stats-v2-funnel-mode-btn" data-funnel-sankey-mode="conversions">Conversions</button>
                            <button type="button" class="stats-v2-funnel-mode-btn" data-funnel-sankey-mode="revenue">Revenue</button>
                        </div>
                    </div>
                </div>

                <div id="stats-v2-funnel-retention" class="stats-v2-funnel-sankey-cols" aria-label="Level reach"></div>
                <div id="stats-v2-funnel-sankey" class="stats-v2-funnel-sankey" hidden></div>

                <div class="stats-v2-funnel-flow-footer">
                    <div class="stats-v2-funnel-slot-legend" role="group" aria-label="Filter by slot">
                        <button type="button" data-slot="1" title="Show Slot 1 paths only">Slot 1</button>
                        <button type="button" data-slot="2" title="Show Slot 2 paths only">Slot 2</button>
                        <button type="button" data-slot="3" title="Show Slot 3 paths only">Slot 3</button>
                        <button type="button" data-slot="4" title="Show Slot 4 paths only">Slot 4</button>
                        <button type="button" data-slot="5" title="Show Slot 5 paths only">Slot 5</button>
                        <button type="button" data-slot="exit" title="Toggle exit ribbons" id="stats-v2-funnel-legend-exit">Exit</button>
                    </div>
                    <p class="stats-v2-funnel-help" id="stats-v2-funnel-flow-help">Click any node to inspect</p>
                    <button type="button" class="btn btn-sm btn-secondary" id="stats-v2-funnel-clear-flow-footer" data-funnel-clear-focus hidden aria-hidden="true">Clear focus</button>
                </div>

                <div class="stats-v2-funnel-flow-links">
                    <button type="button" class="stats-v2-funnel-text-link" data-funnel-open-details="offers-paths">Offer performance</button>
                    <button type="button" class="stats-v2-funnel-text-link" data-funnel-open-details="offers-paths">Top paths</button>
                    <button type="button" class="stats-v2-funnel-text-link" data-funnel-open-details="edges">Advanced details</button>
                </div>
            </div>

            <details class="card stats-v2-funnel-card stats-v2-funnel-details" id="stats-v2-funnel-details-offers-paths">
                <summary>Offer &amp; path tables</summary>
                <div class="stats-v2-funnel-flow-grid">
                    <div>
                        <h4>Offer performance</h4>
                        <div id="stats-v2-funnel-offers" class="stats-v2-table-scroll"></div>
                        <div id="stats-v2-funnel-rev-bars" class="stats-v2-funnel-mini-bars" style="margin-top:12px"></div>
                    </div>
                    <div>
                        <h4>Top paths</h4>
                        <div id="stats-v2-funnel-top-paths" class="stats-v2-table-scroll"></div>
                        <h4 style="margin-top:14px">Where traffic is lost</h4>
                        <div id="stats-v2-funnel-loss-bars" class="stats-v2-funnel-mini-bars"></div>
                    </div>
                </div>
            </details>

            <details class="card stats-v2-funnel-card stats-v2-funnel-details" id="stats-v2-funnel-details-edges">
                <summary>Advanced details — observed transitions</summary>
                <p class="stats-v2-funnel-help">Edges derived from path aggregates (no click scan).</p>
                <div id="stats-v2-funnel-edges" class="stats-v2-table-scroll"></div>
            </details>
        </div>

        <div class="stats-v2-funnel-view" data-funnel-panel="levels">
            <div class="card stats-v2-funnel-card">
                <div class="stats-v2-funnel-card-head">
                    <div>
                        <h3>Landing page performance</h3>
                        <p class="stats-v2-funnel-help">Drop-off rate and entry volume · Select a landing page.</p>
                    </div>
                    <label class="stats-v2-funnel-metric-label" for="stats-v2-funnel-matrix-metric">Metric
                        <select id="stats-v2-funnel-matrix-metric" aria-label="Matrix metric">
                            <option value="drop_off_pct">Drop-off %</option>
                            <option value="entries">Entries</option>
                            <option value="continuation_rate">Continuation %</option>
                            <option value="downstream_cr">Downstream CR</option>
                            <option value="downstream_revenue">Downstream revenue</option>
                            <option value="rpe">RPE</option>
                        </select>
                    </label>
                </div>
                <div id="stats-v2-funnel-matrix" class="stats-v2-funnel-matrix-wrap"></div>
                <div id="stats-v2-funnel-matrix-legend" class="stats-v2-funnel-matrix-legend"></div>
                <div id="stats-v2-funnel-matrix-select" class="stats-v2-funnel-matrix-select muted">Select a cell for details.</div>
            </div>
            <details class="card stats-v2-funnel-card stats-v2-funnel-details">
                <summary>Steps detail</summary>
                <div id="stats-v2-funnel-steps" class="stats-v2-table-scroll"></div>
            </details>
        </div>

        <div class="stats-v2-funnel-view" data-funnel-panel="paths">
            <div class="card stats-v2-funnel-card">
                <div class="stats-v2-funnel-card-head">
                    <h3>Path performance</h3>
                    <div class="stats-v2-funnel-path-controls">
                        <div class="stats-v2-funnel-path-filters" role="group" aria-label="Path status filter">
                            <button type="button" class="stats-v2-funnel-path-filter active" data-path-filter="all">All paths</button>
                            <button type="button" class="stats-v2-funnel-path-filter" data-path-filter="offer_reached">Offer reached</button>
                            <button type="button" class="stats-v2-funnel-path-filter" data-path-filter="abandoned">Abandoned</button>
                            <button type="button" class="stats-v2-funnel-path-filter" data-path-filter="converted">Converted</button>
                        </div>
                        <label>Sort
                            <select id="stats-v2-funnel-path-sort" aria-label="Path sort">
                                <option value="revenue">Revenue</option>
                                <option value="conversions">Conversions</option>
                                <option value="visitors">Visitors</option>
                                <option value="cr">CR</option>
                                <option value="offer_clicks">Offer clicks</option>
                            </select>
                        </label>
                        <label class="stats-v2-checkbox"><input type="checkbox" id="stats-v2-funnel-hide-zero" checked> Hide zero traffic</label>
                    </div>
                </div>
                <p class="stats-v2-funnel-help">Compact slot chips. Hover for full names. Early offer CTAs show as skip (not Exit). Expand a row for journey stats.</p>
                <div id="stats-v2-funnel-paths"></div>
                <div id="stats-v2-funnel-paths-pager" class="stats-v2-funnel-pager"></div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="<?= ASSETS_BASE_URL ?>/assets/js/campaign-stats.js?v=<?= htmlspecialchars($statsJsVer) ?>"></script>
