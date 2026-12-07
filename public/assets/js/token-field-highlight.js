/**
 * Used-token chips under Offer / Postback / suffix fields (visual only).
 * Does not change saved values. Unknown {tokens} get a red chip.
 */
(function (global) {
  'use strict';

  var CLICK_BUILTINS = [
    '{click_id}', '{campaign_id}', '{campaign_key}', '{campaign_name}', '{lp_id}',
    '{location}', '{state}', '{city}', '{device}', '{os}', '{browser}', '{ip}',
    '{timestamp}', '{datetime}'
  ];

  var POSTBACK_BUILTINS = [
    '{click_id}', '{campaign_id}', '{campaign_key}', '{campaign_name}', '{lp_id}',
    '{location}', '{state}', '{city}',
    '{value}', '{payout}', '{currency}', '{txid}', '{event_id}', '{event_key}',
    '{timestamp}', '{datetime}'
  ];

  var TOKEN_RE = /\{[a-zA-Z0-9_:.-]+\}/g;
  var TS_NAMED_RE = /^\{ts:[a-zA-Z0-9]+:[a-zA-Z0-9_]+\}$/;
  var TOKEN_N_RE = /^\{token([1-9]|1[0-9]|20)\}$/;
  var TS_TOKEN_N_RE = /^\{ts_token([1-9]|1[0-9]|20)\}$/;

  function unique(list) {
    var out = [];
    var seen = Object.create(null);
    list.forEach(function (item) {
      if (!item || seen[item]) return;
      seen[item] = true;
      out.push(item);
    });
    return out;
  }

  function extractTokens(text) {
    if (!text) return [];
    var found = text.match(TOKEN_RE);
    return found ? unique(found) : [];
  }

  function presetKnown(mode) {
    var base = mode === 'postback' ? POSTBACK_BUILTINS.slice() : CLICK_BUILTINS.slice();
    if (mode === 'both' || mode === 'postback') {
      POSTBACK_BUILTINS.forEach(function (t) {
        if (base.indexOf(t) === -1) base.push(t);
      });
    }
    if (mode === 'both') {
      CLICK_BUILTINS.forEach(function (t) {
        if (base.indexOf(t) === -1) base.push(t);
      });
    }
    var i;
    for (i = 1; i <= 20; i++) {
      base.push('{token' + i + '}');
      base.push('{ts_token' + i + '}');
    }
    return base;
  }

  function isKnownToken(token, knownSet) {
    if (knownSet[token]) return true;
    if (TS_NAMED_RE.test(token)) return true;
    if (TOKEN_N_RE.test(token) || TS_TOKEN_N_RE.test(token)) return true;
    return false;
  }

  function collectButtonTokens(root) {
    var scope = root || document;
    // Insert buttons only — never treat used-token chips as "known" sources
    // (that would mark typos like {clickid} as known after the first render).
    var nodes = scope.querySelectorAll('.custom-token-btn[data-token], [data-token-highlight-btn][data-token]');
    var out = [];
    for (var i = 0; i < nodes.length; i++) {
      var t = nodes[i].getAttribute('data-token');
      if (t && t.charAt(0) === '{') out.push(t);
    }
    return unique(out);
  }

  function ensureStyles() {
    if (document.getElementById('kuma-token-field-highlight-css')) return;
    var link = document.createElement('link');
    link.id = 'kuma-token-field-highlight-css';
    link.rel = 'stylesheet';
    var base = (global.ASSETS_BASE_URL || '').replace(/\/$/, '');
    var href = (base ? base + '/' : '/') + 'assets/css/token-field-highlight.css';
    // Prefer relative-to-script if ASSETS not set: derive from this script tag.
    var scripts = document.getElementsByTagName('script');
    for (var i = 0; i < scripts.length; i++) {
      var src = scripts[i].src || '';
      if (src.indexOf('token-field-highlight.js') !== -1) {
        href = src.replace(/js\/token-field-highlight\.js.*$/, 'css/token-field-highlight.css');
        break;
      }
    }
    link.href = href;
    document.head.appendChild(link);
  }

  function buildKnownMap(field, mode) {
    var map = Object.create(null);
    presetKnown(mode).forEach(function (t) { map[t] = true; });
    var extra = [];
    try {
      var raw = field.getAttribute('data-known-tokens');
      if (raw) {
        var parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) extra = extra.concat(parsed);
      }
    } catch (e) { /* ignore */ }
    collectButtonTokens(document).forEach(function (t) { extra.push(t); });
    extra.forEach(function (t) {
      if (typeof t === 'string' && t.charAt(0) === '{') map[t] = true;
    });
    return map;
  }

  function removeTokenFromValue(value, token) {
    if (!token) return value;
    // Remove exact token occurrences only (not substrings of other names).
    var parts = value.split(token);
    return parts.join('');
  }

  function render(field) {
    var state = field._kumaTokenHighlight;
    if (!state || !state.chips) return;

    var knownMap = buildKnownMap(field, state.mode);
    var tokens = extractTokens(field.value || '');
    state.chips.innerHTML = '';

    if (tokens.length === 0) {
      state.chips.classList.add('kuma-token-chips--empty');
      state.chips.innerHTML = '<span class="kuma-token-chips__hint">No {tokens} in this field yet</span>';
    } else {
      state.chips.classList.remove('kuma-token-chips--empty');
      var label = document.createElement('span');
      label.className = 'kuma-token-chips__label';
      label.textContent = 'Used tokens';
      state.chips.appendChild(label);

      tokens.forEach(function (token) {
        var known = isKnownToken(token, knownMap);
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'kuma-token-chip ' + (known ? 'kuma-token-chip--known' : 'kuma-token-chip--unknown');
        btn.setAttribute('data-token', token);
        btn.title = known
          ? 'Click to remove ' + token + ' from the field'
          : 'Not a known Kuma token — click to remove. Check spelling (e.g. {click_id}).';
        var code = document.createElement('code');
        code.textContent = token;
        btn.appendChild(code);
        if (!known) {
          var warn = document.createElement('span');
          warn.className = 'kuma-token-chip__warn';
          warn.textContent = 'unknown';
          btn.appendChild(warn);
        }
        var x = document.createElement('span');
        x.className = 'kuma-token-chip__x';
        x.setAttribute('aria-hidden', 'true');
        x.textContent = '\u00d7';
        btn.appendChild(x);
        btn.addEventListener('click', function () {
          field.value = removeTokenFromValue(field.value || '', token);
          field.dispatchEvent(new Event('input', { bubbles: true }));
          field.focus();
        });
        state.chips.appendChild(btn);
      });
    }

    // Mirror “in use” on insert buttons that share the page.
    var buttons = document.querySelectorAll('.custom-token-btn[data-token], [data-token-highlight-btn][data-token]');
    var used = Object.create(null);
    tokens.forEach(function (t) { used[t] = true; });
    for (var i = 0; i < buttons.length; i++) {
      var tok = buttons[i].getAttribute('data-token');
      if (tok && used[tok]) {
        buttons[i].classList.add('token-btn--in-use');
      } else {
        buttons[i].classList.remove('token-btn--in-use');
      }
    }
  }

  function attach(field, options) {
    if (!field || field._kumaTokenHighlight) {
      if (field && field._kumaTokenHighlight) render(field);
      return field;
    }
    ensureStyles();
    options = options || {};
    var mode = options.mode
      || field.getAttribute('data-token-highlight')
      || 'click';
    if (mode === '1' || mode === 'true') mode = 'click';

    var chips = document.createElement('div');
    chips.className = 'kuma-token-chips';
    chips.setAttribute('aria-live', 'polite');
    if (field.nextSibling) {
      field.parentNode.insertBefore(chips, field.nextSibling);
    } else {
      field.parentNode.appendChild(chips);
    }

    field._kumaTokenHighlight = { chips: chips, mode: mode };
    field.classList.add('kuma-token-field');

    var onChange = function () { render(field); };
    field.addEventListener('input', onChange);
    field.addEventListener('change', onChange);
    field.addEventListener('keyup', onChange);
    field.addEventListener('paste', function () {
      setTimeout(onChange, 0);
    });

    render(field);
    return field;
  }

  function attachAll(root) {
    var scope = root || document;
    var nodes = scope.querySelectorAll('[data-token-highlight]');
    for (var i = 0; i < nodes.length; i++) {
      attach(nodes[i]);
    }
  }

  function refreshAll() {
    var nodes = document.querySelectorAll('.kuma-token-field');
    for (var i = 0; i < nodes.length; i++) {
      render(nodes[i]);
    }
  }

  /** Call after programmatic insertTokenAtCursor so chips update. */
  function notify(field) {
    if (!field) return;
    field.dispatchEvent(new Event('input', { bubbles: true }));
  }

  global.KumaTokenField = {
    attach: attach,
    attachAll: attachAll,
    refreshAll: refreshAll,
    notify: notify,
    extractTokens: extractTokens,
    isKnownToken: function (token, mode) {
      return isKnownToken(token, buildKnownMap({ getAttribute: function () { return null; } }, mode || 'click'));
    },
    CLICK_BUILTINS: CLICK_BUILTINS,
    POSTBACK_BUILTINS: POSTBACK_BUILTINS
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { attachAll(); });
  } else {
    attachAll();
  }
})(window);
