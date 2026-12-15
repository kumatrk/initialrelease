/**
 * Simple Kuma Edge Redirect Engine (Cloudflare Worker)
 * Reads campaign snapshots from KV, redirects immediately, posts analytics via waitUntil().
 */

export default {
  async fetch(request, env, ctx) {
    try {
      return await handleRequest(request, env, ctx);
    } catch (err) {
      console.error('edge-redirect error', err);
      return fallbackToOrigin(request, env);
    }
  },
};

async function handleRequest(request, env, ctx) {
  const url = new URL(request.url);

  if (!isClickPath(url)) {
    return fallbackToOrigin(request, env);
  }

  const pathInfo = extractPathInfo(url);
  if (!pathInfo.key && !pathInfo.slug) {
    return new Response('Campaign key missing', { status: 400 });
  }

  const campaign = await loadCampaign(env.CAMPAIGNS, pathInfo);
  if (!campaign) {
    return fallbackToOrigin(request, env);
  }

  // Prefer slug-key payload slug_id; otherwise resolve from path + campaign.slugs
  if (!campaign.slug_id && pathInfo.slug && Array.isArray(campaign.slugs)) {
    const match = campaign.slugs.find((s) => s && s.slug === pathInfo.slug);
    if (match) campaign.slug_id = match.id;
  }

  if (campaign.status !== 'active' || !campaign.edge_enabled) {
    return fallbackToOrigin(request, env);
  }

  const params = Object.fromEntries(url.searchParams.entries());
  delete params.k;

  const enrichment = enrichRequest(request);
  const clickId = crypto.randomUUID();

  // campaign_click rules first
  const ruleUrl = matchRedirectRule(campaign, params, enrichment, 'campaign_click');
  if (ruleUrl) {
    // Same as origin RedirectRuleDestination: replace {click_id} + append click_id=
    const finalUrl = buildDestinationUrl(ruleUrl, clickId, params, campaign, false);
    ctx.waitUntil(
      postClick(env, buildPayload(campaign, clickId, params, enrichment, {
        offer_id: null,
        landing_page_id: null,
        is_direct_to_offer: false,
        redirect_rule_matched: true,
        destination_url: finalUrl,
        cost: captureCost(campaign, params),
        slug_id: campaign.slug_id || null,
      }))
    );
    return redirect(finalUrl);
  }

  const destination = resolveDestination(campaign);
  if (!destination || !destination.url) {
    if (campaign.fallback_offer && campaign.fallback_offer.url) {
      const fallbackUrl = applyOfferUrlSuffix(
        campaign.fallback_offer.url,
        campaign.fallback_offer.url_suffix
      );
      const finalUrl = buildDestinationUrl(fallbackUrl, clickId, params, campaign, true);
      ctx.waitUntil(
        postClick(env, buildPayload(campaign, clickId, params, enrichment, {
          offer_id: campaign.fallback_offer.id,
          landing_page_id: null,
          is_direct_to_offer: true,
          redirect_rule_matched: false,
          destination_url: finalUrl,
          cost: captureCost(campaign, params),
          slug_id: campaign.slug_id || null,
        }))
      );
      return redirect(finalUrl);
    }
    return fallbackToOrigin(request, env);
  }

  let destUrl = destination.url;
  const isDto = destination.type === 'offer';
  // Offer URL suffix (offer override → network default) before tokens — origin parity.
  // Redirect-rule destinations use buildDestinationUrl (token replace + click_id=), not offer suffix.
  if (isDto) {
    destUrl = applyOfferUrlSuffix(destUrl, destination.url_suffix);
  }

  if (isDto) {
    const offerRule = matchRedirectRule(campaign, params, enrichment, 'offer_click');
    if (offerRule) {
      destUrl = offerRule;
      // Origin RedirectRuleDestination: {click_id} replace + click_id= append
      const finalUrl = buildDestinationUrl(destUrl, clickId, params, campaign, true);
      ctx.waitUntil(
        postClick(env, buildPayload(campaign, clickId, params, enrichment, {
          offer_id: destination.id,
          landing_page_id: null,
          is_direct_to_offer: true,
          redirect_rule_matched: true,
          destination_url: finalUrl,
          cost: captureCost(campaign, params),
          slug_id: campaign.slug_id || null,
        }))
      );
      return redirect(finalUrl);
    }
  }

  const finalUrl = buildDestinationUrl(destUrl, clickId, params, campaign, isDto);
  ctx.waitUntil(
    postClick(env, buildPayload(campaign, clickId, params, enrichment, {
      offer_id: destination.type === 'offer' ? destination.id : null,
      landing_page_id: destination.type === 'landing_page' ? destination.id : null,
      is_direct_to_offer: isDto,
      redirect_rule_matched: false,
      destination_url: finalUrl,
      cost: captureCost(campaign, params),
      slug_id: campaign.slug_id || null,
    }))
  );
  return redirect(finalUrl);
}

function isClickPath(url) {
  const path = url.pathname.replace(/\/+$/, '') || '/';
  if (path.endsWith('/go.php') || path.endsWith('/km.php')) return true;
  if (/^\/(go|km|c)(\/|$)/i.test(path)) return true;
  if (url.searchParams.has('k') && /(go|km)\.php$/i.test(path)) return true;
  return false;
}

/**
 * Click paths and public tracker endpoints may reach origin. Everything else is 404.
 * Must include LP scripts (chomp.js / redirectless.js) + track.php — campaign editor
 * snippets load them from the tracking domain (often on this Worker).
 */
export function isOriginPassthrough(url) {
  if (isClickPath(url)) return true;
  const path = url.pathname.replace(/\/+$/, '') || '/';
  if (/(?:^|\/)(?:postback|pixel|ringba-postback|track)\.php$/i.test(path)) return true;
  if (/(?:^|\/)(?:chomp|redirectless)\.js$/i.test(path)) return true;
  if (/(?:^|\/)lp(?:\/|$)/i.test(path)) return true;
  if (/(?:^|\/)api\/domain-check\.php$/i.test(path)) return true;
  return false;
}

function extractPathInfo(url) {
  const q = url.searchParams.get('k');
  if (q) {
    return { key: q.trim(), slug: null };
  }

  const path = url.pathname.replace(/\/+$/, '');
  // /km/<campaignKey>[/<slug>] or /go/<key> or /c/<key>
  // Also: /km/<slug> when first segment is a vanity slug (looked up via slug: KV)
  const m = path.match(/\/(?:go|km|c)\/([^\/\?]+)(?:\/([^\/\?]+))?/i);
  if (m) {
    const first = decodeURIComponent(m[1]);
    const second = m[2] ? decodeURIComponent(m[2]) : null;
    if (second) {
      return { key: first, slug: second };
    }
    return { key: first, slug: null };
  }
  return { key: null, slug: null };
}

async function loadCampaign(kv, pathInfo) {
  if (!kv) return null;
  const tryKeys = [];
  if (pathInfo.key) {
    tryKeys.push('camp:' + pathInfo.key);
    // Vanity slug as sole path segment
    tryKeys.push('slug:' + pathInfo.key);
  }
  if (pathInfo.slug) {
    tryKeys.push('slug:' + pathInfo.slug);
  }

  for (const k of tryKeys) {
    const raw = await kv.get(k);
    if (!raw) continue;
    try {
      return JSON.parse(raw);
    } catch {
      continue;
    }
  }
  return null;
}

function enrichRequest(request) {
  const ua = request.headers.get('user-agent') || '';
  const country = request.headers.get('cf-ipcountry') || '';
  const city = request.cf?.city || '';
  const region = request.cf?.region || request.cf?.regionCode || '';
  const parsed = parseUa(ua);
  return {
    country: country && country !== 'XX' ? country : '',
    region,
    city,
    language: (request.headers.get('accept-language') || '').split(',')[0] || '',
    user_agent: ua,
    referer: request.headers.get('referer') || '',
    ip: request.headers.get('cf-connecting-ip') || '',
    ...parsed,
  };
}

function parseUa(ua) {
  const out = {
    device: 'desktop',
    device_brand: '',
    device_model: '',
    os: '',
    os_version: '',
    browser: '',
    browser_version: '',
  };
  if (!ua) return out;

  if (/ipad|tablet/i.test(ua)) out.device = 'tablet';
  else if (/mobi|iphone|android(?!.*tablet)/i.test(ua)) out.device = 'mobile';

  if (/windows nt/i.test(ua)) out.os = 'Windows';
  else if (/android/i.test(ua)) out.os = 'Android';
  else if (/iphone|ipad|ios/i.test(ua)) out.os = 'iOS';
  else if (/mac os x/i.test(ua)) out.os = 'macOS';
  else if (/linux/i.test(ua)) out.os = 'Linux';

  const androidVer = ua.match(/Android\s+([\d.]+)/i);
  if (androidVer) out.os_version = androidVer[1];
  const iosVer = ua.match(/OS\s+([\d_]+)/i);
  if (iosVer) out.os_version = iosVer[1].replace(/_/g, '.');

  if (/edg\//i.test(ua)) out.browser = 'Edge';
  else if (/chrome\//i.test(ua) && !/chromium/i.test(ua)) out.browser = 'Chrome';
  else if (/safari\//i.test(ua) && !/chrome/i.test(ua)) out.browser = 'Safari';
  else if (/firefox\//i.test(ua)) out.browser = 'Firefox';

  const chromeVer = ua.match(/(?:Chrome|CriOS)\/([\d.]+)/i);
  const ffVer = ua.match(/Firefox\/([\d.]+)/i);
  const safVer = ua.match(/Version\/([\d.]+).*Safari/i);
  if (chromeVer) out.browser_version = chromeVer[1];
  else if (ffVer) out.browser_version = ffVer[1];
  else if (safVer) out.browser_version = safVer[1];

  return out;
}

function matchRedirectRule(campaign, params, enrichment, executeOn) {
  const rules = Array.isArray(campaign.redirect_rules) ? campaign.redirect_rules : [];
  for (const rule of rules) {
    if (!ruleAppliesOn(rule, executeOn)) continue;
    const conditions = redirectRuleConditions(rule);
    if (!conditions.length) continue;
    let allMatch = true;
    for (const cond of conditions) {
      if (!conditionMatches(campaign, params, enrichment, cond)) {
        allMatch = false;
        break;
      }
    }
    if (allMatch && rule.redirect_url) {
      return rule.redirect_url;
    }
  }
  return null;
}

function ruleAppliesOn(rule, executeOn) {
  // Prefer execute_on_list (multi) when present; else accept array or legacy string.
  // Serializer keeps execute_on as a string so undeployed Workers still match Sync KV.
  if (Array.isArray(rule.execute_on_list) && rule.execute_on_list.length) {
    return rule.execute_on_list.indexOf(executeOn) !== -1;
  }
  const exec = rule.execute_on;
  if (Array.isArray(exec)) {
    return exec.indexOf(executeOn) !== -1;
  }
  return (exec || 'campaign_click') === executeOn;
}

/** Legacy single-condition rules + optional conditions[] (AND). */
function redirectRuleConditions(rule) {
  if (Array.isArray(rule.conditions) && rule.conditions.length) {
    return rule.conditions.filter((c) => c && c.token_name && c.operator);
  }
  if (rule.token_name && rule.operator) {
    return [{
      token_name: rule.token_name,
      token_source: rule.token_source || '',
      operator: rule.operator,
      value: rule.value || '',
      case_sensitive: !!rule.case_sensitive,
    }];
  }
  return [];
}

function conditionMatches(campaign, params, enrichment, cond) {
  const actual = resolveRuleValue(campaign, params, enrichment, cond);
  const operator = cond.operator || 'equals';
  const actualStr = String(actual == null ? '' : actual);
  // Mirror origin RedirectRuleOperators::emptyTokenOperators
  const emptyOk = (
    operator === 'equals'
    || operator === 'not_equals'
    || operator === 'not_in_list'
    || operator === 'not_contains'
    || operator === 'is_empty'
    || operator === 'is_not_empty'
  );
  if (actualStr === '' && !emptyOk) {
    return false;
  }
  return compareValues(
    actualStr,
    String(cond.value || ''),
    operator,
    !!cond.case_sensitive
  );
}

function resolveRuleValue(campaign, params, enrichment, rule) {
  const tokenName = rule.token_name || '';
  const builtins = {
    'Location (Country)': enrichment.country,
    'State/Region': enrichment.region,
    'City': enrichment.city,
    'Device': enrichment.device,
    'Device Brand': enrichment.device_brand,
    'Device Model': enrichment.device_model,
    'Operating System': enrichment.os,
    'OS Version': enrichment.os_version,
    'Browser': enrichment.browser,
    'Browser Version': enrichment.browser_version,
    'IP Address': enrichment.ip,
    // Edge has no ASN DB; prefer TS macros when present, else empty (origin evaluates fully).
    'ISP / Carrier': enrichment.isp || params.isp || params.ISP || '',
    'Connection Type': enrichment.connection_type || params.connection_type || params.conn || params.connection || '',
  };
  if (Object.prototype.hasOwnProperty.call(builtins, tokenName)) {
    return builtins[tokenName];
  }

  const customs = Array.isArray(campaign.custom_tokens) ? campaign.custom_tokens : [];
  for (const t of customs) {
    if (t.name === tokenName && t.parameter) {
      return params[t.parameter] ?? null;
    }
  }

  const tsTokens = campaign.traffic_source?.tokens || [];
  for (const t of tsTokens) {
    if ((t.name || '') === tokenName && t.parameter) {
      return params[t.parameter] ?? null;
    }
  }

  // Fallback: token_source may encode parameter
  const source = rule.token_source || '';
  if (source.startsWith('param:')) {
    return params[source.slice(6)] ?? null;
  }
  return params[tokenName] ?? null;
}

function compareValues(actual, expected, operator, caseSensitive) {
  let a = actual;
  let e = expected;
  if (!caseSensitive) {
    a = a.toLowerCase();
    e = e.toLowerCase();
  }
  switch (operator) {
    case 'not_equals':
      return a !== e;
    case 'contains':
      return e !== '' && a.includes(e);
    case 'not_contains':
      return e === '' || !a.includes(e);
    case 'starts_with':
      return e !== '' && a.startsWith(e);
    case 'ends_with':
      return e !== '' && a.endsWith(e);
    case 'in_list': {
      const parts = e.split(/[\r\n,]+/).map((p) => p.trim()).filter(Boolean);
      return parts.indexOf(a) !== -1;
    }
    case 'not_in_list': {
      const parts = e.split(/[\r\n,]+/).map((p) => p.trim()).filter(Boolean);
      return parts.indexOf(a) === -1;
    }
    case 'is_empty':
      return a === '';
    case 'is_not_empty':
      return a !== '';
    case 'equals':
    default:
      return a === e;
  }
}

function resolveDestination(campaign) {
  const rotation = campaign.rotation || {};
  const lookup = campaign.destinations || {};
  const mode = rotation.mode || 'dto';

  const pickWeighted = (items) => {
    const enabled = (items || []).filter((i) => i && i.enabled !== false);
    const available = enabled.filter((i) => {
      const full = lookup[(i.type === 'landing_page' ? 'lp:' : 'offer:') + i.id];
      if (!full) return false;
      if (full.type === 'offer' && !isOfferAvailable(full)) return false;
      return true;
    });
    if (!available.length) return null;
    const total = available.reduce((s, i) => s + (Number(i.weight) || 0), 0);
    if (total <= 0) return hydrate(available[0], lookup);
    let r = Math.floor(Math.random() * total) + 1;
    let acc = 0;
    for (const item of available) {
      acc += Number(item.weight) || 0;
      if (r <= acc) return hydrate(item, lookup);
    }
    return hydrate(available[0], lookup);
  };

  if (mode === 'split') {
    const lpPercent = Number(rotation.lp_percent) || 50;
    const roll = Math.floor(Math.random() * 100) + 1;
    if (roll <= lpPercent) {
      return pickWeighted(rotation.landing_pages);
    }
    return pickWeighted(rotation.offers);
  }

  if (mode === 'lp') {
    return pickWeighted(rotation.landing_pages);
  }

  return pickWeighted(rotation.offers);
}

function hydrate(item, lookup) {
  const key = (item.type === 'landing_page' ? 'lp:' : 'offer:') + item.id;
  const full = lookup[key];
  if (!full) return null;
  return {
    id: full.id,
    type: full.type,
    url: full.url,
    url_suffix: full.url_suffix || null,
  };
}

/**
 * Mirror SimpleKuma\Tracking\OfferUrlSuffix::append — skip duplicate keys, keep fragment.
 */
function applyOfferUrlSuffix(url, suffix) {
  const raw = suffix == null ? '' : String(suffix).trim();
  if (!raw || !url) return String(url || '');

  let base = String(url);
  let fragment = '';
  const hashPos = base.indexOf('#');
  if (hashPos !== -1) {
    fragment = base.slice(hashPos);
    base = base.slice(0, hashPos);
  }

  const existingKeys = new Set();
  const qPos = base.indexOf('?');
  if (qPos !== -1) {
    const query = base.slice(qPos + 1);
    for (const pair of query.split('&')) {
      if (!pair) continue;
      const eq = pair.indexOf('=');
      const key = decodeURIComponent(eq === -1 ? pair : pair.slice(0, eq));
      if (key) existingKeys.add(key);
    }
  }

  const suffixBody = raw.replace(/^[?&]+/, '');
  const toAdd = [];
  if (suffixBody) {
    for (const pair of suffixBody.split('&')) {
      if (!pair) continue;
      const eq = pair.indexOf('=');
      const keyRaw = eq === -1 ? pair : pair.slice(0, eq);
      let decodedKey = keyRaw;
      try {
        decodedKey = decodeURIComponent(keyRaw);
      } catch {
        /* keep raw */
      }
      if (decodedKey && existingKeys.has(decodedKey)) {
        continue;
      }
      if (decodedKey) existingKeys.add(decodedKey);
      toAdd.push(pair);
    }
  }

  if (!toAdd.length) return String(url);
  const separator = qPos !== -1 ? '&' : '?';
  return base + separator + toAdd.join('&') + fragment;
}

function isOfferAvailable(offer) {
  // Caps are origin-only; eligibility excludes capped campaigns, but skip defensively
  if (offer.cap_enabled) return false;
  if (offer.is_24_7) return true;
  const days = offer.schedule_days;
  if (!days || !days.length || !offer.schedule_start_time || !offer.schedule_end_time) {
    return true;
  }
  try {
    const tz = offer.schedule_timezone || 'UTC';
    const now = new Date();
    const day = new Intl.DateTimeFormat('en-US', { weekday: 'long', timeZone: tz })
      .format(now)
      .toLowerCase();
    if (!days.map((d) => String(d).toLowerCase()).includes(day)) return false;
    const timeStr = new Intl.DateTimeFormat('en-GB', {
      timeZone: tz,
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false,
    }).format(now);
    const start = normalizeTime(offer.schedule_start_time);
    const end = normalizeTime(offer.schedule_end_time);
    if (start > end) {
      return timeStr >= start || timeStr <= end;
    }
    return timeStr >= start && timeStr <= end;
  } catch {
    return true;
  }
}

function normalizeTime(t) {
  const s = String(t);
  return s.length === 5 ? s + ':00' : s;
}

function captureCost(campaign, params) {
  // Return RAW network/default amounts. Origin EdgeClickIngest + ClickCostResolver
  // apply campaign.cost_model (cpm → /1000) so we never double-convert.
  const ts = campaign.traffic_source || {};
  const rawKey = ts.cost_param_key != null ? String(ts.cost_param_key).trim() : '';
  const costKey = rawKey || 'cost';
  if (params[costKey] !== undefined && params[costKey] !== '' && !isNaN(Number(params[costKey]))) {
    return Number(params[costKey]);
  }
  // When a non-cost key is configured (TrafficStars price, Adsterra cpc), do not
  // fall back to params.cost — that field is often CPM / bid, not CPC.
  if (costKey === 'cost' && params.cost !== undefined && params.cost !== '' && !isNaN(Number(params.cost))) {
    return Number(params.cost);
  }
  if (campaign.default_cpc != null && !isNaN(Number(campaign.default_cpc))) {
    return Number(campaign.default_cpc);
  }
  return null;
}

/**
 * Common affiliate click-id query keys. Used so Edge does not force-append
 * click_id= when the offer already carries the id under another name
 * (e.g. EvaDav clickid={click_id}).
 */
const CLICK_ID_PARAM_KEYS = new Set([
  'click_id',
  'clickid',
  'subid',
  'sub_id',
  'cid',
  'tid',
]);

function urlHasClickIdParam(url, keys) {
  const keySet = keys || CLICK_ID_PARAM_KEYS;
  try {
    const u = new URL(String(url || ''), 'https://example.invalid');
    for (const key of u.searchParams.keys()) {
      if (keySet.has(String(key).toLowerCase())) {
        return true;
      }
    }
    return false;
  } catch {
    const lower = String(url || '').toLowerCase();
    for (const key of keySet) {
      if (lower.includes(key + '=')) {
        return true;
      }
    }
    return false;
  }
}

function buildDestinationUrl(url, clickId, params, campaign, isToOffer) {
  let out = String(url || '');
  const hasBraceTokens = /\{[a-zA-Z0-9_]+\}/.test(out);
  // Track before substitution — after replace, clickid=VALUE no longer proves a token was used.
  const hadClickIdToken = out.includes('{click_id}') || out.includes('{clickid}');
  // Edge Phase 1 DTO has no LP hop — {lp_id} resolves empty (origin LP→offer fills it).
  const replacements = {
    '{click_id}': clickId,
    '{clickid}': clickId,
    '{campaign_id}': String(campaign.campaign_id || ''),
    '{lp_id}': '',
  };
  // Only substitute tokens that appear in the URL template (origin does replace OR append, not both)
  for (const [token, value] of Object.entries(replacements)) {
    out = out.split(token).join(value);
  }
  if (hasBraceTokens) {
    // Origin: when URL has tokens, ClickTokenReplacer runs and appendParameters is skipped.
    // Phase 1 only supports the tokens above; unsupported campaigns are kept off edge.
    // Skip append when a click-id token was substituted. Also skip when click_id=/clickid=
    // is already present. Do NOT treat cid/tid/subid as blockers here — those names are
    // often used for campaign or traffic tokens, and must keep legacy click_id= append.
    const tokenPathKeys = new Set(['click_id', 'clickid']);
    if (!hadClickIdToken && !urlHasClickIdParam(out, tokenPathKeys)) {
      const join = out.includes('?') ? '&' : '?';
      out = out + join + 'click_id=' + encodeURIComponent(clickId);
    }
    return out;
  }
  return appendAllowedParams(out, clickId, params, campaign, !!isToOffer);
}

/**
 * Mirror Redirector::appendParameters — only pass allowlisted tokens + click_id.
 */
function appendAllowedParams(url, clickId, params, campaign, isToOffer) {
  try {
    const u = new URL(url, 'https://example.invalid');
    if (!urlHasClickIdParam(u.toString())) {
      u.searchParams.set('click_id', clickId);
    }

    const allowed = collectAllowedParams(params, campaign, isToOffer);
    for (const [k, v] of Object.entries(allowed)) {
      if (!u.searchParams.has(k)) {
        u.searchParams.set(k, String(v));
      }
    }

    if (url.startsWith('http://') || url.startsWith('https://')) {
      return u.toString();
    }
    return u.pathname + u.search + u.hash;
  } catch {
    if (urlHasClickIdParam(url)) {
      return url;
    }
    const join = url.includes('?') ? '&' : '?';
    return url + join + 'click_id=' + encodeURIComponent(clickId);
  }
}

function collectAllowedParams(params, campaign, isToOffer) {
  const allowed = {};
  const customs = Array.isArray(campaign.custom_tokens) ? campaign.custom_tokens : [];
  for (const t of customs) {
    const param = t.parameter;
    if (!param || params[param] === undefined) continue;
    const pass = isToOffer ? !!t.pass_to_offer : !!t.pass_to_lp;
    if (pass) allowed[param] = params[param];
  }
  const tsTokens = campaign.traffic_source?.tokens || [];
  for (const t of tsTokens) {
    const param = t.parameter;
    if (!param || params[param] === undefined) continue;
    const pass = isToOffer ? !!t.pass_to_offer : !!t.pass_to_lp;
    if (pass) allowed[param] = params[param];
  }
  return allowed;
}

function buildPayload(campaign, clickId, params, enrichment, extra) {
  return {
    click_id: clickId,
    campaign_id: campaign.campaign_id,
    slug_id: extra.slug_id || campaign.slug_id || null,
    traffic_source_id: campaign.traffic_source_id || null,
    offer_id: extra.offer_id,
    landing_page_id: extra.landing_page_id,
    is_direct_to_offer: !!extra.is_direct_to_offer,
    redirect_rule_matched: !!extra.redirect_rule_matched,
    destination_url: extra.destination_url || '',
    timestamp: Math.floor(Date.now() / 1000),
    country: enrichment.country,
    region: enrichment.region,
    city: enrichment.city,
    browser: enrichment.browser,
    browser_version: enrichment.browser_version,
    device: enrichment.device,
    device_brand: enrichment.device_brand,
    device_model: enrichment.device_model,
    language: enrichment.language,
    operating_system: enrichment.os,
    os_version: enrichment.os_version,
    referer: enrichment.referer,
    user_agent: enrichment.user_agent,
    ip: enrichment.ip,
    params,
    cost: extra.cost ?? null,
    cost_currency: 'USD',
    source: 'edge',
  };
}

async function postClick(env, payload) {
  const ingestUrl = env.INGEST_URL;
  const secret = env.INGEST_SECRET;
  if (!ingestUrl || !secret) return;

  const body = JSON.stringify(payload);
  const ts = String(Math.floor(Date.now() / 1000));
  const sig = await hmacSha256(secret, ts + '.' + body);

  try {
    const res = await fetch(ingestUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Authorization: 'Bearer ' + secret,
        'X-Edge-Timestamp': ts,
        'X-Edge-Signature': sig,
      },
      body,
      redirect: 'manual',
    });
    if (res.status < 200 || res.status >= 300) {
      console.error('edge ingest non-2xx', res.status, ingestUrl);
    }
  } catch (err) {
    console.error('edge ingest failed', err);
  }
}

async function hmacSha256(secret, message) {
  const enc = new TextEncoder();
  const key = await crypto.subtle.importKey(
    'raw',
    enc.encode(secret),
    { name: 'HMAC', hash: 'SHA-256' },
    false,
    ['sign']
  );
  const sig = await crypto.subtle.sign('HMAC', key, enc.encode(message));
  return [...new Uint8Array(sig)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

function redirect(url) {
  return new Response(null, {
    status: 302,
    headers: {
      Location: url,
      'Cache-Control': 'no-store',
    },
  });
}

async function fallbackToOrigin(request, env) {
  let incoming;
  try {
    incoming = new URL(request.url);
  } catch (err) {
    return new Response('Not found', { status: 404, headers: { 'Cache-Control': 'no-store' } });
  }
  if (!isOriginPassthrough(incoming)) {
    return new Response('Not found', { status: 404, headers: { 'Cache-Control': 'no-store' } });
  }
  const origin = env.ORIGIN_FALLBACK_URL;
  if (!origin) {
    return new Response('Edge campaign not found and origin fallback not configured', { status: 404 });
  }
  try {
    const target = new URL(incoming.pathname + incoming.search, origin.replace(/\/$/, '') + '/');
    return fetch(new Request(target.toString(), request));
  } catch (err) {
    console.error('origin fallback failed', err);
    return new Response('Origin fallback failed', { status: 502 });
  }
}
