/**
 * Campaign create wizard — step navigation, validation, and form helpers.
 */
(function () {
    'use strict';

    const TOTAL_STEPS = 5;
    let currentStep = 1;

    function getForm() {
        return document.getElementById('campaign-create-form');
    }

    function escapeHtml(text) {
        return String(text ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function setNavButtonVisible(btn, visible) {
        if (!btn) return;
        btn.classList.toggle('wizard-nav-btn--hidden', !visible);
        btn.setAttribute('aria-hidden', visible ? 'false' : 'true');
    }

    let progressPctAnimFrame = null;

    function updateProgress(step) {
        document.querySelectorAll('.campaign-wizard-progress-step').forEach(function (el) {
            const n = parseInt(el.getAttribute('data-step'), 10);
            el.classList.toggle('is-active', n === step);
            el.classList.toggle('is-done', n < step);
        });

        const fill = document.getElementById('wizard-progress-fill');
        if (fill) {
            const pct = ((step - 1) / (TOTAL_STEPS - 1)) * 100;
            fill.style.width = pct + '%';
        }

        animateProgressPct(step);
    }

    function animateProgressPct(step) {
        const bar = document.getElementById('wizard-progress-pct');
        if (!bar) return;

        const target = Math.round(((step - 1) / (TOTAL_STEPS - 1)) * 100);
        const start = parseInt(bar.getAttribute('data-pct') || '0', 10);
        if (start === target) {
            bar.textContent = target + '%';
            return;
        }

        if (progressPctAnimFrame) {
            cancelAnimationFrame(progressPctAnimFrame);
        }

        bar.classList.add('is-ticking');
        const duration = 420;
        const t0 = performance.now();

        function tick(now) {
            const t = Math.min(1, (now - t0) / duration);
            const eased = 1 - Math.pow(1 - t, 3);
            const value = Math.round(start + (target - start) * eased);
            bar.textContent = value + '%';
            if (t < 1) {
                progressPctAnimFrame = requestAnimationFrame(tick);
            } else {
                bar.setAttribute('data-pct', String(target));
                bar.classList.remove('is-ticking');
                progressPctAnimFrame = null;
            }
        }

        progressPctAnimFrame = requestAnimationFrame(tick);
    }

    function showStep(step) {
        document.querySelectorAll('.wizard-step').forEach(function (el) {
            const n = parseInt(el.getAttribute('data-step'), 10);
            el.classList.toggle('is-active', n === step);
            el.setAttribute('aria-hidden', n === step ? 'false' : 'true');
        });
        currentStep = step;
        updateProgress(step);

        setNavButtonVisible(document.getElementById('wizard-btn-back'), step > 1);
        setNavButtonVisible(document.getElementById('wizard-btn-next'), step < TOTAL_STEPS);
        setNavButtonVisible(document.getElementById('wizard-btn-submit'), step === TOTAL_STEPS);

        if (step === TOTAL_STEPS) {
            buildReviewSummary();
        }
        if (step === 2 && typeof window.toggleFacebookIntegration === 'function') {
            window.toggleFacebookIntegration();
        }
        if (typeof window.syncWhopWizardUi === 'function') {
            window.syncWhopWizardUi();
        }
    }

    function clearStepErrors(step) {
        const panel = document.querySelector('.wizard-step[data-step="' + step + '"]');
        if (!panel) return;
        panel.querySelectorAll('.wizard-field-error').forEach(function (el) {
            el.remove();
        });
        panel.querySelectorAll('.wizard-input-error').forEach(function (el) {
            el.classList.remove('wizard-input-error');
        });
    }

    function showFieldError(field, message) {
        if (!field) return;
        field.classList.add('wizard-input-error');
        const err = document.createElement('div');
        err.className = 'wizard-field-error';
        err.textContent = message;
        field.parentElement.appendChild(err);
    }

    function validateStep(step) {
        clearStepErrors(step);
        const form = getForm();
        if (!form) return false;

        if (step === 1) {
            const name = form.querySelector('[name="name"]');
            if (!name || !name.value.trim()) {
                showFieldError(name, 'Campaign name is required.');
                return false;
            }
        }

        if (step === 2) {
            const ts = form.querySelector('[name="traffic_source_id"]');
            if (!ts || !ts.value || ts.value === '0') {
                showFieldError(ts, 'Please select Facebook or a custom traffic source.');
                return false;
            }
            const opt = ts.options[ts.selectedIndex];
            if (opt && opt.disabled) {
                showFieldError(ts, 'This traffic source is not available in this release.');
                return false;
            }
        }

        if (step === 3) {
            const flowType = form.querySelector('[name="flow_type"]').value || 'DTO';
            let hasOffer = false;
            form.querySelectorAll('.offer-rotation-row').forEach(function (row) {
                const cb = row.querySelector('input[type="checkbox"]');
                const sel = row.querySelector('select[name="offer_id[]"]');
                if (cb && cb.checked && sel && sel.value) hasOffer = true;
            });
            if (!hasOffer) {
                const c = document.getElementById('offer_rotation_items');
                if (c) {
                    const e = document.createElement('div');
                    e.className = 'wizard-field-error';
                    e.textContent = 'Add at least one enabled offer.';
                    c.appendChild(e);
                }
                return false;
            }
            if (flowType === 'LP' || flowType === 'Split') {
                let enabledLpCount = 0;
                const lp = document.getElementById('lp_items');
                if (lp) {
                    lp.querySelectorAll('.wizard-rotation-row, div[style*="grid-template-columns"]').forEach(function (row) {
                        if (row.style.display === 'none') return;
                        const cb = row.querySelector('input[type="checkbox"]');
                        const sel = row.querySelector('select[name="lp_id[]"]');
                        if (cb && cb.checked && sel && sel.value) enabledLpCount++;
                    });
                }
                if (enabledLpCount === 0) {
                    const e = document.createElement('div');
                    e.className = 'wizard-field-error';
                    e.textContent = isWhopTrafficSourceSelected()
                        ? 'Whop Ads requires exactly one landing page (the ad destination).'
                        : 'Add at least one enabled landing page.';
                    if (lp) lp.appendChild(e);
                    return false;
                }
                if (isWhopTrafficSourceSelected() && enabledLpCount > 1) {
                    const e = document.createElement('div');
                    e.className = 'wizard-field-error';
                    e.textContent = 'Whop Ads allows only one landing page. Remove extra LPs.';
                    if (lp) lp.appendChild(e);
                    return false;
                }
            }
            if (flowType === 'DeepFunnel') {
                if (typeof window.kumaDeepFunnelsSync === 'function') {
                    window.kumaDeepFunnelsSync();
                }
                const raw = (document.getElementById('deep_funnel_json') || {}).value || '';
                let okLevels = false;
                try {
                    const data = JSON.parse(raw || '{}');
                    const levels = data.levels || [];
                    okLevels = levels.some(function (level) {
                        return (level.items || []).some(function (item) {
                            return item && item.enabled !== false && parseInt(item.id, 10) > 0;
                        });
                    });
                } catch (err) {
                    okLevels = false;
                }
                if (!okLevels) {
                    const wrap = document.getElementById('wizard-deep-funnels-wrap') || document.getElementById('df-levels-builder');
                    const e = document.createElement('div');
                    e.className = 'wizard-field-error';
                    e.textContent = 'Deep Funnel needs at least one enabled landing page on Level 1.';
                    if (wrap) wrap.appendChild(e);
                    return false;
                }
            }
            if (isWhopTrafficSourceSelected() && (flowType === 'DTO' || flowType === 'DeepFunnel')) {
                const ft = form.querySelector('[name="flow_type"]');
                showFieldError(ft, 'Whop Ads needs Landing Page → Offer (Pixel runs on your LP).');
                return false;
            }
        }

        return true;
    }

    function buildReviewSummary() {
        const form = getForm();
        const dl = document.getElementById('wizard-review-dl');
        if (!form || !dl) return;
        const name = form.querySelector('[name="name"]').value || '—';
        const status = form.querySelector('[name="status"]').selectedOptions[0].text;
        const ts = form.querySelector('[name="traffic_source_id"]').selectedOptions[0].text.trim();
        const flow = form.querySelector('[name="flow_type"]').selectedOptions[0].text;
        const referrerModeSel = form.querySelector('[name="referrer_mode"]');
        const referrerMode = referrerModeSel ? referrerModeSel.selectedOptions[0].text.trim() : '—';
        const fbAcctSel = form.querySelector('[name="facebook_marketing_ad_account_id"]');
        const fbCampSel = form.querySelector('[name="facebook_marketing_campaign_id"]');
        const fbAcct = fbAcctSel && fbAcctSel.value ? fbAcctSel.selectedOptions[0].text.trim() : '—';
        const fbCamp = fbCampSel && fbCampSel.value ? fbCampSel.selectedOptions[0].text.trim() : '—';
        let offers = 0;
        form.querySelectorAll('.offer-rotation-row').forEach(function (row) {
            const cb = row.querySelector('input[type="checkbox"]');
            const sel = row.querySelector('select[name="offer_id[]"]');
            if (cb && cb.checked && sel && sel.value) offers++;
        });
        let lpUrl = '—';
        const destEl = document.getElementById('whop-ad-destination-url');
        if (isWhopTrafficSourceSelected() && destEl) {
            const t = (destEl.textContent || '').trim();
            if (t && t !== 'Select a landing page above') lpUrl = t;
        }
        const multiConvCb = form.querySelector('[name="allow_multiple_conversions"]');
        const multiConv = multiConvCb && multiConvCb.checked ? 'Yes' : 'No';
        const edgeCb = form.querySelector('[name="edge_enabled"]');
        const edgeOn = edgeCb && edgeCb.checked ? 'Yes' : 'No';
        const tagsInput = form.querySelector('[name="tags"]');
        const tagsVal = tagsInput && tagsInput.value.trim() ? tagsInput.value.trim() : '—';
        const botModeSel = form.querySelector('[name="bot_route_mode"]');
        let botRouteLabel = 'Allow';
        if (botModeSel) {
            if (botModeSel.value === 'record_only') {
                botRouteLabel = 'Record only';
            } else if (botModeSel.value === 'safe_url') {
                const botUrl = form.querySelector('[name="bot_route_url"]');
                botRouteLabel = botUrl && botUrl.value.trim()
                    ? ('Safe URL: ' + botUrl.value.trim())
                    : 'Safe URL (empty)';
            }
        }
        const inactiveModeSel = form.querySelector('[name="inactive_redirect_mode"]');
        let inactiveRedirectLabel = 'Off';
        if (inactiveModeSel) {
            const mode = inactiveModeSel.value;
            if (mode === 'campaign') {
                const campSel = form.querySelector('[name="inactive_redirect_campaign_id"]');
                inactiveRedirectLabel = campSel && campSel.value
                    ? ('Campaign: ' + campSel.selectedOptions[0].text.trim())
                    : 'Another campaign (not selected)';
            } else if (mode === 'url') {
                const urlInput = form.querySelector('[name="inactive_redirect_url"]');
                inactiveRedirectLabel = urlInput && urlInput.value.trim()
                    ? ('URL: ' + urlInput.value.trim())
                    : 'Custom URL (empty)';
            }
        }
        const capiSel = form.querySelector('[name="facebook_capi_integration_id"]');
        const capiLabel = (capiSel && capiSel.value && capiSel.selectedOptions[0])
            ? capiSel.selectedOptions[0].text.trim()
            : '—';
        const aliasOn = form.querySelector('[name="meta_capi_use_event_source_alias"]');
        const aliasSel = form.querySelector('[name="meta_capi_event_source_url"]');
        let capiAliasLabel = 'Off';
        if (aliasOn && aliasOn.checked) {
            const aliasOpt = aliasSel && aliasSel.value && aliasSel.selectedOptions[0]
                ? aliasSel.selectedOptions[0].text.trim()
                : '';
            capiAliasLabel = aliasOpt || 'On (no domain selected)';
        }
        let honeycombSummary = '—';
        const honeyWrap = document.getElementById('honeycomb_binding_fields');
        if (honeyWrap) {
            const enabled = [];
            honeyWrap.querySelectorAll('.honeycomb-binding-panel').forEach(function (panel) {
                if (panel.style.display === 'none') return;
                const slug = panel.getAttribute('data-addon-slug') || '';
                const cb = panel.querySelector('input[type="checkbox"][name*="[enabled]"]');
                if (cb && cb.checked) {
                    const title = (panel.querySelector('strong') || {}).textContent || slug || 'Addon';
                    enabled.push(String(title).replace(/\s*\(Honeycomb\)\s*$/i, '').trim() || slug);
                }
            });
            if (enabled.length) honeycombSummary = enabled.join(', ');
        }
        let html =
            '<dt>Campaign name</dt><dd>' + escapeHtml(name) + '</dd>' +
            '<dt>Tags</dt><dd>' + escapeHtml(tagsVal) + '</dd>' +
            '<dt>Status</dt><dd>' + escapeHtml(status) + '</dd>' +
            '<dt>When paused/archived</dt><dd>' + escapeHtml(inactiveRedirectLabel) + '</dd>' +
            '<dt>Bots and proxy</dt><dd>' + escapeHtml(botRouteLabel) + '</dd>' +
            '<dt>Referrer privacy</dt><dd>' + escapeHtml(referrerMode) + '</dd>' +
            '<dt>Traffic source</dt><dd>' + escapeHtml(ts) + '</dd>' +
            '<dt>Meta CAPI</dt><dd>' + escapeHtml(capiLabel) + '</dd>' +
            '<dt>CAPI event source alias</dt><dd>' + escapeHtml(capiAliasLabel) + '</dd>' +
            '<dt>Facebook ad account</dt><dd>' + escapeHtml(fbAcct) + '</dd>' +
            '<dt>Meta campaign</dt><dd>' + escapeHtml(fbCamp) + '</dd>' +
            '<dt>Honeycomb</dt><dd>' + escapeHtml(honeycombSummary) + '</dd>' +
            '<dt>Flow type</dt><dd>' + escapeHtml(flow) + '</dd>' +
            '<dt>Enabled offers</dt><dd>' + offers + '</dd>' +
            '<dt>Multiple conversions / click</dt><dd>' + multiConv + '</dd>' +
            '<dt>Edge redirect</dt><dd>' + edgeOn + '</dd>';
        if (isWhopTrafficSourceSelected()) {
            html += '<dt>Whop ad destination</dt><dd>' + escapeHtml(lpUrl) + '</dd>';
        }
        dl.innerHTML = html;
        const whopReview = document.getElementById('wizard-whop-review-box');
        if (whopReview) {
            whopReview.style.display = isWhopTrafficSourceSelected() ? 'block' : 'none';
        }
    }

    function goNext() {
        if (!validateStep(currentStep)) return;
        if (currentStep < TOTAL_STEPS) showStep(currentStep + 1);
    }

    function goBack() {
        if (currentStep > 1) showStep(currentStep - 1);
    }

    function initWizard() {
        const initial = parseInt(document.body.getAttribute('data-initial-step') || '1', 10);
        currentStep = initial >= 1 && initial <= TOTAL_STEPS ? initial : 1;
        const nextBtn = document.getElementById('wizard-btn-next');
        const backBtn = document.getElementById('wizard-btn-back');
        const form = getForm();
        if (nextBtn) nextBtn.addEventListener('click', goNext);
        if (backBtn) backBtn.addEventListener('click', goBack);
        if (!form) return;
        form.addEventListener('submit', function (e) {
            if (currentStep < TOTAL_STEPS) {
                e.preventDefault();
                goNext();
                return;
            }
            for (let s = 1; s <= 3; s++) {
                if (!validateStep(s)) {
                    e.preventDefault();
                    showStep(s);
                    alert('Please fix the highlighted fields before creating the campaign.');
                    return;
                }
            }
            if (window.validateAllSlugs && !window.validateAllSlugs()) {
                e.preventDefault();
                showStep(4);
                return;
            }
            // Disabled rotation fields are omitted from POST and break index alignment
            // with offer_enabled[n] / lp_enabled[n]. Re-enable so they still submit.
            [
                '#offer_rotation_items select[name="offer_id[]"]',
                '#offer_rotation_items input[name="offer_weight[]"]',
                '#lp_items select[name="lp_id[]"]',
                '#lp_items input[name="lp_weight[]"]'
            ].forEach(function (sel) {
                form.querySelectorAll(sel).forEach(function (el) {
                    if (el.disabled) {
                        el.disabled = false;
                    }
                });
            });
        });
        const pctBar = document.getElementById('wizard-progress-pct');
        if (pctBar) {
            pctBar.setAttribute('data-pct', '0');
        }
        showStep(currentStep);
    }

    window.updateFlowFields = function () {
        const ft = document.getElementById('flow_type').value;
        const lpFields = document.getElementById('lp_fields');
        if (lpFields) {
            lpFields.style.display = ft === 'LP' || ft === 'Split' ? 'block' : 'none';
        }
        const splitFields = document.getElementById('split_fields');
        if (splitFields) {
            splitFields.style.display = ft === 'Split' ? 'block' : 'none';
        }
        const dfWrap = document.getElementById('wizard-deep-funnels-wrap');
        if (dfWrap) {
            dfWrap.style.display = ft === 'DeepFunnel' ? 'block' : 'none';
        }
        document.querySelectorAll('.honeycomb-deep-funnels-panel').forEach(function (el) {
            el.style.display = ft === 'DeepFunnel' ? 'block' : 'none';
        });
        if (typeof window.kumaDeepFunnelsOnFlowChange === 'function') {
            window.kumaDeepFunnelsOnFlowChange(ft);
        }
        if (typeof window.syncWhopWizardUi === 'function') {
            window.syncWhopWizardUi();
        }
    };

    window.updateSplitPercentage = function () {
        const input = document.getElementById('split_traffic_to_lp_input');
        const span = document.getElementById('split_remaining_percent');
        if (input && span) {
            let p = parseInt(input.value, 10);
            if (isNaN(p)) p = 0;
            if (p < 0) p = 0;
            if (p > 100) p = 100;
            span.textContent = (100 - p) + '% goes direct to offer';
        }
    };

    window.isWhopTrafficSourceSelected = function () {
        const ts = document.getElementById('traffic_source_id');
        if (!ts) return false;
        const opt = ts.options[ts.selectedIndex];
        return !!(opt && (opt.getAttribute('data-provider-key') || '') === 'whop');
    };

    window.toggleHoneycombBindings = function () {
        const wrap = document.getElementById('honeycomb_binding_fields');
        const section = document.getElementById('campaign-form-section-honeycomb');
        const ts = document.getElementById('traffic_source_id');
        if (!wrap || !ts) return;
        const opt = ts.options[ts.selectedIndex];
        const providerKey = opt ? (opt.getAttribute('data-provider-key') || '') : '';
        let any = false;
        wrap.querySelectorAll('.honeycomb-binding-panel').forEach(function (panel) {
            const always = panel.getAttribute('data-always-visible') === '1'
                || panel.getAttribute('data-provider-key') === '*';
            const match = always || (providerKey !== '' && panel.getAttribute('data-provider-key') === providerKey);
            panel.style.display = match ? 'block' : 'none';
            if (match) any = true;
        });
        wrap.style.display = any ? 'block' : 'none';
        if (section) {
            section.style.display = any ? '' : 'none';
        }
        if (typeof window.toggleRingbaLpCodes === 'function') {
            window.toggleRingbaLpCodes();
        }
        if (typeof window.tiktokInitPickers === 'function' && providerKey === 'tiktok') {
            window.tiktokInitPickers();
        }
    };

    window.syncWhopWizardUi = function () {
        const isWhop = isWhopTrafficSourceSelected();
        const trafficNote = document.getElementById('wizard-whop-traffic-note');
        const flowHint = document.getElementById('wizard-whop-flow-hint');
        const codesPanel = document.getElementById('whop-lp-codes-panel');
        const flowTypeEl = document.getElementById('flow_type');

        if (trafficNote) trafficNote.style.display = isWhop ? 'block' : 'none';
        if (flowHint) flowHint.style.display = isWhop ? 'block' : 'none';
        if (codesPanel) codesPanel.style.display = isWhop ? 'block' : 'none';

        if (isWhop && flowTypeEl && (flowTypeEl.value === 'DTO' || flowTypeEl.value === 'DeepFunnel')) {
            flowTypeEl.value = 'LP';
            const lpFields = document.getElementById('lp_fields');
            if (lpFields) lpFields.style.display = 'block';
            const splitFields = document.getElementById('split_fields');
            if (splitFields) splitFields.style.display = 'none';
            const dfWrap = document.getElementById('wizard-deep-funnels-wrap');
            if (dfWrap) dfWrap.style.display = 'none';
            document.querySelectorAll('.honeycomb-deep-funnels-panel').forEach(function (el) {
                el.style.display = 'none';
            });
        }

        syncWhopLpRotationLimits(isWhop);
        updateWhopAdDestination();
        toggleHoneycombBindings();
    };

    window.syncWhopLpRotationLimits = function (isWhop) {
        if (typeof isWhop === 'undefined') {
            isWhop = isWhopTrafficSourceSelected();
        }
        const legendText = document.getElementById('lp_rotation_legend_text');
        const equalizeBtn = document.getElementById('lp_equalize_weights_btn');
        const helpDefault = document.getElementById('lp_rotation_help');
        const helpWhop = document.getElementById('lp_rotation_whop_help');
        const tip = document.getElementById('lp_rotation_tip');
        const destBox = document.getElementById('whop-ad-destination-box');
        const container = document.getElementById('lp_items');

        if (legendText) {
            legendText.textContent = isWhop
                ? 'Whop Ads allows one landing page (ad destination)'
                : 'Landing Page Rotation';
        }
        if (equalizeBtn) equalizeBtn.style.display = isWhop ? 'none' : '';
        if (helpDefault) helpDefault.style.display = isWhop ? 'none' : '';
        if (helpWhop) helpWhop.style.display = isWhop ? 'block' : 'none';
        if (tip) {
            tip.textContent = isWhop
                ? '💡 Paste this LP’s URL into Whop Ads. Put Pixel + Kuma codes on that same page.'
                : '💡 Make sure your LPs include the click tracker script';
        }
        if (destBox) {
            const ft = document.getElementById('flow_type');
            const flowOk = ft && (ft.value === 'LP' || ft.value === 'Split');
            destBox.style.display = isWhop && flowOk ? 'block' : 'none';
        }
        document.querySelectorAll('.lp-add-btn').forEach(function (btn) {
            btn.style.display = isWhop ? 'none' : '';
        });
        if (!container) return;

        const rows = Array.from(container.querySelectorAll('.wizard-rotation-row'));
        if (!rows.length) return;

        if (!isWhop) {
            rows.forEach(function (row) {
                row.style.display = '';
                const weightInput = row.querySelector('input[name="lp_weight[]"]');
                const checkbox = row.querySelector('input[type="checkbox"]');
                const select = row.querySelector('select[name="lp_id[]"]');
                const hiddenInput = row.querySelector('input[type="hidden"][name^="lp_enabled"]');
                if (weightInput) weightInput.removeAttribute('data-whop-locked');
                if (checkbox) {
                    checkbox.disabled = false;
                    checkbox.style.pointerEvents = '';
                    checkbox.style.opacity = '';
                    if (row.hasAttribute('data-pre-whop-enabled')) {
                        const wasEnabled = row.getAttribute('data-pre-whop-enabled') === '1';
                        checkbox.checked = wasEnabled;
                        if (hiddenInput) hiddenInput.value = wasEnabled ? '1' : '0';
                        row.removeAttribute('data-pre-whop-enabled');
                    }
                }
                setRotationControlLocked(select, weightInput, !!(checkbox && checkbox.checked));
            });
            return;
        }

        let keepIdx = 0;
        for (let i = 0; i < rows.length; i++) {
            const cb = rows[i].querySelector('input[type="checkbox"]');
            const sel = rows[i].querySelector('select[name="lp_id[]"]');
            if (cb && cb.checked && sel && sel.value) {
                keepIdx = i;
                break;
            }
        }
        if (keepIdx === 0) {
            for (let i = 0; i < rows.length; i++) {
                const cb = rows[i].querySelector('input[type="checkbox"]');
                if (cb && cb.checked) {
                    keepIdx = i;
                    break;
                }
            }
        }

        rows.forEach(function (row, idx) {
            const checkbox = row.querySelector('input[type="checkbox"]');
            const hiddenInput = row.querySelector('input[type="hidden"][name^="lp_enabled"]');
            const select = row.querySelector('select[name="lp_id[]"]');
            const weightInput = row.querySelector('input[name="lp_weight[]"]');
            if (!row.hasAttribute('data-pre-whop-enabled') && checkbox) {
                row.setAttribute('data-pre-whop-enabled', checkbox.checked ? '1' : '0');
            }
            if (idx === keepIdx) {
                row.style.display = '';
                if (checkbox) {
                    checkbox.checked = true;
                    checkbox.disabled = true;
                    checkbox.style.pointerEvents = 'none';
                    checkbox.style.opacity = '0.6';
                }
                if (hiddenInput) hiddenInput.value = '1';
                if (weightInput) {
                    weightInput.value = '100';
                    weightInput.setAttribute('data-whop-locked', '1');
                    weightInput.readOnly = true;
                    weightInput.style.background = '#f5f5f5';
                    weightInput.style.color = '#999';
                    weightInput.style.cursor = 'not-allowed';
                }
                setRotationControlLocked(select, weightInput, true);
                if (weightInput) {
                    weightInput.readOnly = true;
                }
            } else {
                row.style.display = 'none';
                if (checkbox) {
                    checkbox.checked = false;
                    checkbox.disabled = true;
                }
                if (hiddenInput) hiddenInput.value = '0';
                if (weightInput) {
                    weightInput.value = '0';
                    weightInput.setAttribute('data-whop-locked', '1');
                }
                setRotationControlLocked(select, weightInput, false);
            }
        });
    };

    window.updateWhopAdDestination = function () {
        const destBox = document.getElementById('whop-ad-destination-box');
        const urlEl = document.getElementById('whop-ad-destination-url');
        const copyBtn = document.getElementById('copy-whop-ad-destination-btn');
        if (!urlEl) return;
        const flowTypeEl = document.getElementById('flow_type');
        const flowType = flowTypeEl ? flowTypeEl.value : '';
        const showDest = isWhopTrafficSourceSelected() && (flowType === 'LP' || flowType === 'Split');
        if (!showDest) {
            if (destBox) destBox.style.display = 'none';
            return;
        }
        if (destBox) destBox.style.display = 'block';
        let lpUrl = '';
        const container = document.getElementById('lp_items');
        if (container) {
            const rows = Array.from(container.querySelectorAll('.wizard-rotation-row'));
            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                if (row.style.display === 'none') continue;
                const checkbox = row.querySelector('input[type="checkbox"]');
                const select = row.querySelector('select[name="lp_id[]"]');
                if (!select || !select.value) continue;
                if (checkbox && !checkbox.checked) continue;
                const opt = select.options[select.selectedIndex];
                lpUrl = opt ? (opt.getAttribute('data-lp-url') || '') : '';
                break;
            }
        }
        if (lpUrl) {
            urlEl.textContent = lpUrl;
            if (copyBtn) copyBtn.disabled = false;
        } else {
            urlEl.textContent = 'Select a landing page above';
            if (copyBtn) copyBtn.disabled = true;
        }
    };

    window.copyWhopAdDestination = function () {
        const urlEl = document.getElementById('whop-ad-destination-url');
        const button = document.getElementById('copy-whop-ad-destination-btn');
        if (!urlEl) return;
        const url = (urlEl.textContent || '').trim();
        if (!url || url === 'Select a landing page above') return;
        const originalText = button ? button.innerHTML : '';
        const done = function () {
            if (!button) return;
            button.innerHTML = '✓ Copied!';
            setTimeout(function () { button.innerHTML = originalText; }, 2000);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(url).then(done).catch(function () {
                const ta = document.createElement('textarea');
                ta.value = url;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                done();
            });
        } else {
            done();
        }
    };

    window.copyWhopSnippet = function (elementId, button) {
        const el = document.getElementById(elementId);
        if (!el) return;
        const text = el.textContent || '';
        const originalText = button ? button.innerHTML : '';
        const done = function () {
            if (!button) return;
            button.innerHTML = '✓ Copied!';
            setTimeout(function () { button.innerHTML = originalText; }, 2000);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(function () {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                done();
            });
        } else {
            done();
        }
    };

    window.toggleFacebookIntegration = function () {
        const ts = document.getElementById('traffic_source_id');
        const fb = document.getElementById('facebook_integration_field');
        const metaBlock = document.getElementById('facebook_meta_campaign_field');
        if (!ts || !fb) return;
        const opt = ts.options[ts.selectedIndex];
        const isFacebook = opt && opt.getAttribute('data-is-facebook') === '1';
        fb.style.display = isFacebook ? 'block' : 'none';
        if (metaBlock) {
            metaBlock.style.display = isFacebook ? 'block' : 'none';
        }
        if (!isFacebook) {
            const capi = fb.querySelector('[name="facebook_capi_integration_id"]');
            const adAcct = document.getElementById('facebook_marketing_ad_account_id');
            const metaCamp = document.getElementById('facebook_marketing_campaign_id');
            const metaStatus = document.getElementById('fb_meta_campaign_status');
            if (capi) capi.value = '';
            if (adAcct) adAcct.value = '';
            if (metaCamp) {
                metaCamp.innerHTML = '<option value="">Select ad account first</option>';
                metaCamp.disabled = true;
            }
            if (metaStatus) {
                metaStatus.textContent = '';
            }
        }
    };

    window.toggleGoogleAdsIntegration = function () {
        const ts = document.getElementById('traffic_source_id');
        const googleField = document.getElementById('google_ads_integration_field');
        const googleSelect = document.getElementById('google_ads_integration_id');
        if (!ts || !googleField) return;
        const opt = ts.options[ts.selectedIndex];
        const isGoogle = opt && opt.getAttribute('data-is-google') === '1';
        googleField.style.display = isGoogle ? 'block' : 'none';
        if (googleSelect) {
            googleSelect.required = false;
        }
    };

    window.toggleTrafficSourceSelector = function () {
        const ts = document.getElementById('traffic_source_id');
        const sec = document.getElementById('traffic_source_postbacks_section');
        if (sec) {
            sec.style.display = 'none';
        }
        toggleFacebookIntegration();
        toggleGoogleAdsIntegration();
        toggleHoneycombBindings();
        syncWhopWizardUi();
    };

    function setRotationControlLocked(select, weightInput, isEnabled) {
        // Never use HTML disabled — omitted POST fields reindex against offer_enabled[n].
        if (select) {
            select.disabled = false;
            select.setAttribute('aria-disabled', isEnabled ? 'false' : 'true');
            select.tabIndex = isEnabled ? 0 : -1;
            select.style.pointerEvents = isEnabled ? '' : 'none';
            select.style.background = isEnabled ? '' : '#f5f5f5';
            select.style.color = isEnabled ? '' : '#999';
            select.style.cursor = isEnabled ? '' : 'not-allowed';
        }
        if (weightInput) {
            weightInput.disabled = false;
            weightInput.readOnly = !isEnabled;
            weightInput.setAttribute('aria-disabled', isEnabled ? 'false' : 'true');
            weightInput.style.background = isEnabled ? '' : '#f5f5f5';
            weightInput.style.color = isEnabled ? '' : '#999';
            weightInput.style.cursor = isEnabled ? '' : 'not-allowed';
        }
    }

    function redistributeOfferWeights() {
        const container = document.getElementById('offer_rotation_items');
        if (!container) return;
        const rows = Array.prototype.filter.call(container.querySelectorAll('.offer-rotation-row'), function (row) {
            const cb = row.querySelector('input[type="checkbox"]');
            return cb && cb.checked;
        });
        if (rows.length === 0) return;
        let total = 0;
        rows.forEach(function (row) {
            const w = row.querySelector('input[name="offer_weight[]"]');
            if (w) total += parseFloat(w.value) || 0;
        });
        if (total === 0) {
            const base = Math.floor(100 / rows.length);
            const rem = 100 - base * rows.length;
            rows.forEach(function (row, idx) {
                const w = row.querySelector('input[name="offer_weight[]"]');
                if (w) w.value = idx === rows.length - 1 ? base + rem : base;
            });
        }
    }

    window.handleOfferEnabledChange = function (idx, on) {
        const h = document.getElementById('offer_enabled_hidden_' + idx);
        if (h) h.value = on ? '1' : '0';
        const w = document.getElementById('offer_weight_' + idx);
        setRotationControlLocked(
            document.getElementById('offer_select_' + idx),
            w,
            on
        );
        if (w && !on) w.value = '0';
        redistributeOfferWeights();
    };

    window.handleLPEnabledChange = function (idx, on) {
        if (isWhopTrafficSourceSelected()) {
            syncWhopLpRotationLimits(true);
            updateWhopAdDestination();
            return;
        }
        const h = document.getElementById('lp_enabled_hidden_' + idx);
        if (h) h.value = on ? '1' : '0';
        const w = document.getElementById('lp_weight_' + idx);
        setRotationControlLocked(
            document.getElementById('lp_select_' + idx),
            w,
            on
        );
        if (w && !on) w.value = '0';
        updateWhopAdDestination();
    };

    window.equalizeOfferWeights = function () {
        const c = document.getElementById('offer_rotation_items');
        const rows = Array.prototype.filter.call(c.querySelectorAll('.offer-rotation-row'), function (r) {
            return r.querySelector('input[type="checkbox"]').checked;
        });
        if (rows.length === 0) {
            alert('Enable at least one offer.');
            return;
        }
        const base = Math.floor(100 / rows.length);
        const rem = 100 - base * rows.length;
        rows.forEach(function (row, i) {
            row.querySelector('input[name="offer_weight[]"]').value = i === rows.length - 1 ? base + rem : base;
        });
    };

    window.equalizeLPWeights = function () {
        if (isWhopTrafficSourceSelected()) return;
        const c = document.getElementById('lp_items');
        const all = c.querySelectorAll('.wizard-rotation-row');
        const enabled = Array.prototype.filter.call(all, function (row) {
            return row.querySelector('input[type="checkbox"]').checked;
        });
        if (enabled.length === 0) {
            alert('Enable at least one landing page.');
            return;
        }
        const base = Math.floor(100 / enabled.length);
        const rem = 100 - base * enabled.length;
        enabled.forEach(function (row, i) {
            row.querySelector('input[name="lp_weight[]"]').value = i === enabled.length - 1 ? base + rem : base;
        });
    };

    window.addOfferRotationItem = function () {
        const c = document.getElementById('offer_rotation_items');
        const rows = c.querySelectorAll('.offer-rotation-row');
        if (!rows.length) return;
        const idx = rows.length;
        const item = rows[0].cloneNode(true);
        item.querySelector('select[name="offer_id[]"]').selectedIndex = 0;
        item.querySelector('input[name="offer_weight[]"]').value = '';
        const hidden = item.querySelector('input[type="hidden"]');
        const cb = item.querySelector('input[type="checkbox"]');
        hidden.name = 'offer_enabled[' + idx + ']';
        hidden.id = 'offer_enabled_hidden_' + idx;
        hidden.value = '1';
        cb.id = 'offer_checkbox_' + idx;
        cb.checked = true;
        cb.onchange = function () {
            handleOfferEnabledChange(idx, this.checked);
        };
        item.querySelector('select[name="offer_id[]"]').id = 'offer_select_' + idx;
        item.querySelector('input[name="offer_weight[]"]').id = 'offer_weight_' + idx;
        setRotationControlLocked(
            item.querySelector('select[name="offer_id[]"]'),
            item.querySelector('input[name="offer_weight[]"]'),
            true
        );
        c.appendChild(item);
    };

    window.addLPItem = function () {
        if (isWhopTrafficSourceSelected()) {
            alert('Whop Ads campaigns allow only one landing page (the ad destination).');
            return;
        }
        const c = document.getElementById('lp_items');
        const rows = c.querySelectorAll('.wizard-rotation-row');
        if (!rows.length) return;
        const idx = rows.length;
        const item = rows[0].cloneNode(true);
        item.querySelector('select[name="lp_id[]"]').selectedIndex = 0;
        item.querySelector('input[name="lp_weight[]"]').value = '';
        const hidden = item.querySelector('input[type="hidden"]');
        const cb = item.querySelector('input[type="checkbox"]');
        hidden.name = 'lp_enabled[' + idx + ']';
        hidden.id = 'lp_enabled_hidden_' + idx;
        hidden.value = '1';
        cb.id = 'lp_checkbox_' + idx;
        cb.checked = true;
        cb.onchange = function () {
            handleLPEnabledChange(idx, this.checked);
        };
        item.querySelector('select[name="lp_id[]"]').id = 'lp_select_' + idx;
        item.querySelector('input[name="lp_weight[]"]').id = 'lp_weight_' + idx;
        setRotationControlLocked(
            item.querySelector('select[name="lp_id[]"]'),
            item.querySelector('input[name="lp_weight[]"]'),
            true
        );
        c.appendChild(item);
        equalizeLPWeights();
    };

    window.initializeDisabledStates = function () {
        document.querySelectorAll('.offer-rotation-row').forEach(function (row) {
            const cb = row.querySelector('input[type="checkbox"]');
            if (cb && cb.id.indexOf('offer_checkbox_') === 0) {
                const idx = cb.id.replace('offer_checkbox_', '');
                cb.onchange = function () {
                    handleOfferEnabledChange(idx, this.checked);
                };
                handleOfferEnabledChange(idx, cb.checked);
            }
        });
        document.getElementById('lp_items').querySelectorAll('.wizard-rotation-row').forEach(function (row) {
            const cb = row.querySelector('input[type="checkbox"]');
            if (cb && cb.id.indexOf('lp_checkbox_') === 0) {
                const idx = cb.id.replace('lp_checkbox_', '');
                cb.onchange = function () {
                    handleLPEnabledChange(idx, this.checked);
                };
                handleLPEnabledChange(idx, cb.checked);
            }
        });
    };

    function collectCustomTokensFromForm() {
        const tokens = [];
        document.querySelectorAll('#custom_tokens_container .custom-token-row').forEach(function (row) {
            const paramInp = row.querySelector('input[name="custom_token_parameter[]"]');
            const nameInp = row.querySelector('input[name="custom_token_name[]"]');
            if (!paramInp) return;
            const parameter = paramInp.value.trim();
            if (parameter === '') return;
            let name = nameInp ? nameInp.value.trim() : '';
            if (name === '') name = parameter;
            tokens.push({ name: name, parameter: parameter });
        });
        return tokens;
    }

    function collectTrafficSourceTokensFromForm() {
        const tsSelect = document.getElementById('traffic_source_id');
        const map = window.trafficSourceTokensById || {};
        if (!tsSelect || !tsSelect.value || tsSelect.value === '0') return [];
        return map[String(tsSelect.value)] || [];
    }

    function getRedirectRuleTokenData() {
        const base = window.redirectRuleTokens || { custom: [], builtIn: [], trafficSource: [] };
        return {
            custom: collectCustomTokensFromForm(),
            builtIn: base.builtIn || [],
            trafficSource: collectTrafficSourceTokensFromForm(),
        };
    }

    function buildRedirectRuleTokenOptionsHtml(selectedValue) {
        const tokenData = getRedirectRuleTokenData();
        let html = '<option value="">Select token...</option>';

        if (tokenData.custom && tokenData.custom.length > 0) {
            html += '<optgroup label="Custom Tokens">';
            tokenData.custom.forEach(function (token) {
                if (!token.name) return;
                const id = 'custom:' + token.name;
                html += '<option value="' + escapeHtml(id) + '"' + (selectedValue === id ? ' selected' : '') + '>' + escapeHtml(token.name) + '</option>';
            });
            html += '</optgroup>';
        }

        if (tokenData.builtIn && tokenData.builtIn.length > 0) {
            html += '<optgroup label="Built-in Tokens">';
            tokenData.builtIn.forEach(function (token) {
                if (!token.name) return;
                const id = 'builtin:' + token.name;
                html += '<option value="' + escapeHtml(id) + '"' + (selectedValue === id ? ' selected' : '') + '>' + escapeHtml(token.name) + '</option>';
            });
            html += '</optgroup>';
        }

        if (tokenData.trafficSource && tokenData.trafficSource.length > 0) {
            const grouped = {};
            tokenData.trafficSource.forEach(function (token) {
                const source = token.source || 'Unknown Traffic Source';
                if (!grouped[source]) grouped[source] = [];
                grouped[source].push(token);
            });
            Object.keys(grouped).forEach(function (sourceName) {
                html += '<optgroup label="Traffic Source: ' + escapeHtml(sourceName) + '">';
                grouped[sourceName].forEach(function (token) {
                    if (!token.name) return;
                    const id = 'traffic_source:' + sourceName + ':' + token.name;
                    html += '<option value="' + escapeHtml(id) + '"' + (selectedValue === id ? ' selected' : '') + '>' + escapeHtml(token.name) + '</option>';
                });
                html += '</optgroup>';
            });
        }

        return html;
    }

    window.refreshRedirectRuleTokenDropdowns = function () {
        document.querySelectorAll('#redirect_rules_container select[name="redirect_rule_token[]"]').forEach(function (sel) {
            const current = sel.value;
            sel.innerHTML = buildRedirectRuleTokenOptionsHtml(current);
            if (current) {
                const match = Array.prototype.find.call(sel.options, function (opt) {
                    return opt.value === current;
                });
                if (!match) sel.value = '';
            }
        });
    };

    function updateRedirectRuleNumbers() {
        const container = document.getElementById('redirect_rules_container');
        if (!container) return;
        container.querySelectorAll('.redirect-rule-row').forEach(function (row, idx) {
            const label = row.querySelector('.redirect-rule-number');
            if (label) label.textContent = 'Rule #' + (idx + 1);
            row.querySelectorAll('input[type="checkbox"]').forEach(function (cb) {
                const name = cb.getAttribute('name') || '';
                if (name.indexOf('redirect_rule_execute_on_') === 0) {
                    cb.setAttribute('name', 'redirect_rule_execute_on_' + idx + '[]');
                }
            });
        });
    }

    window.moveRedirectRule = function (btn, direction) {
        const row = btn.closest('.redirect-rule-row');
        const container = document.getElementById('redirect_rules_container');
        if (!row || !container) return;
        if (direction < 0 && row.previousElementSibling) {
            container.insertBefore(row, row.previousElementSibling);
        } else if (direction > 0 && row.nextElementSibling) {
            container.insertBefore(row.nextElementSibling, row);
        }
        updateRedirectRuleNumbers();
    };

    window.updateTokenUrlAppend = function (input) {
        const row = input.closest('.custom-token-row');
        if (!row) return;
        const p = row.querySelector('input[name="custom_token_parameter[]"]').value.trim();
        const ph = row.querySelector('input[name="custom_token_placeholder[]"]').value.trim();
        const d = row.querySelector('.url-append-display');
        if (d) {
            d.value = p && ph ? '&' + p + '=' + ph : p ? '&' + p + '=' : '';
        }
        refreshRedirectRuleTokenDropdowns();
    };

    window.addCustomTokenRow = function () {
        const c = document.getElementById('custom_tokens_container');
        if (c.querySelectorAll('.custom-token-row').length >= 10) {
            alert('Maximum 10 tokens.');
            return;
        }
        const clone = c.querySelector('.custom-token-row').cloneNode(true);
        clone.querySelectorAll('input').forEach(function (inp) {
            if (inp.type === 'checkbox') inp.checked = false;
            else inp.value = '';
        });
        c.appendChild(clone);
        refreshRedirectRuleTokenDropdowns();
    };

    window.removeCustomTokenRow = function (btn) {
        const c = document.getElementById('custom_tokens_container');
        if (c.querySelectorAll('.custom-token-row').length <= 1) {
            alert('At least one row required.');
            return;
        }
        btn.closest('.custom-token-row').remove();
        refreshRedirectRuleTokenDropdowns();
    };

    window.addRedirectRule = function (prefill) {
        const container = document.getElementById('redirect_rules_container');
        if (!container) return;

        prefill = prefill || {};
        const ruleIndex = container.querySelectorAll('.redirect-rule-row').length;
        const tokenId = prefill.token_identifier || '';
        const tokenOptionsHtml = buildRedirectRuleTokenOptionsHtml(tokenId);
        const op = prefill.operator || 'equals';
        const val = prefill.value || '';
        const url = prefill.redirect_url || '';
        const caseSens = prefill.case_sensitive ? '1' : '0';
        const executeOn = prefill.execute_on && prefill.execute_on.length ? prefill.execute_on : ['campaign_click', 'offer_click'];
        const onCampaign = executeOn.indexOf('campaign_click') !== -1 ? ' checked' : '';
        const onOffer = executeOn.indexOf('offer_click') !== -1 ? ' checked' : '';

        const row = document.createElement('div');
        row.className = 'redirect-rule-row';
        row.style.cssText = 'background:#f9f9f9;padding:16px;border:2px solid #ddd;border-radius:4px;margin-bottom:12px;';
        row.innerHTML =
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;gap:8px;flex-wrap:wrap;">' +
            '<strong class="redirect-rule-number" style="color:var(--accent);">Rule #' + (ruleIndex + 1) + '</strong>' +
            '<div style="display:flex;gap:6px;align-items:center;">' +
            '<button type="button" class="btn btn-outline" onclick="moveRedirectRule(this, -1)" style="padding:4px 8px;font-size:12px;" title="Move up" aria-label="Move rule up">↑</button>' +
            '<button type="button" class="btn btn-outline" onclick="moveRedirectRule(this, 1)" style="padding:4px 8px;font-size:12px;" title="Move down" aria-label="Move rule down">↓</button>' +
            '<button type="button" class="btn btn-outline" onclick="removeRedirectRule(this)" style="padding:4px 8px;font-size:12px;color:#d32f2f;">× Remove</button>' +
            '</div></div>' +
            '<div style="display:grid;grid-template-columns:2fr 1.5fr 2fr 3fr;gap:12px;margin-bottom:12px;">' +
            '<div><label style="display:block;font-size:12px;font-weight:500;margin-bottom:4px;">Token Name</label>' +
            '<select name="redirect_rule_token[]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">' + tokenOptionsHtml + '</select></div>' +
            '<div><label style="display:block;font-size:12px;font-weight:500;margin-bottom:4px;">Operator</label>' +
            '<select name="redirect_rule_operator[]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">' +
            '<option value="equals"' + (op === 'equals' ? ' selected' : '') + '>Equals (=)</option>' +
            '<option value="not_equals"' + (op === 'not_equals' ? ' selected' : '') + '>Not Equals (≠)</option>' +
            '<option value="in_list"' + (op === 'in_list' ? ' selected' : '') + '>In List</option>' +
            '<option value="not_in_list"' + (op === 'not_in_list' ? ' selected' : '') + '>Not In List</option>' +
            '<option value="contains"' + (op === 'contains' ? ' selected' : '') + '>Contains</option>' +
            '<option value="not_contains"' + (op === 'not_contains' ? ' selected' : '') + '>Doesn\'t Contain</option>' +
            '<option value="starts_with"' + (op === 'starts_with' ? ' selected' : '') + '>Starts With</option>' +
            '<option value="ends_with"' + (op === 'ends_with' ? ' selected' : '') + '>Ends With</option>' +
            '<option value="is_not_empty"' + (op === 'is_not_empty' ? ' selected' : '') + '>Exists (is not empty)</option>' +
            '<option value="is_empty"' + (op === 'is_empty' ? ' selected' : '') + '>Is Empty (missing)</option>' +
            '</select></div>' +
            '<div><label style="display:block;font-size:12px;font-weight:500;margin-bottom:4px;">Value to Match</label>' +
            '<input type="text" name="redirect_rule_value[]" value="' + escapeHtml(val) + '" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;" placeholder="Value (or list: a,b,c)"></div>' +
            '<div><label style="display:block;font-size:12px;font-weight:500;margin-bottom:4px;">Redirect URL</label>' +
            '<input type="url" name="redirect_rule_url[]" class="redirect-rule-url-input" value="' + escapeHtml(url) + '" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;" placeholder="https://example.com">' +
            buildWizardRedirectOfferPickerHtml() +
            '</div>' +
            '</div>' +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">' +
            '<div><label style="display:block;font-size:12px;font-weight:500;margin-bottom:4px;">Case Sensitive</label>' +
            '<select name="redirect_rule_case_sensitive[]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">' +
            '<option value="0"' + (caseSens === '0' ? ' selected' : '') + '>No (Case-insensitive)</option>' +
            '<option value="1"' + (caseSens === '1' ? ' selected' : '') + '>Yes (Case-sensitive)</option>' +
            '</select></div>' +
            '<div><label style="display:block;font-size:12px;font-weight:500;margin-bottom:4px;">Execute On</label>' +
            '<div style="display:flex;gap:16px;margin-top:8px;">' +
            '<label style="display:flex;align-items:center;gap:6px;cursor:pointer;"><input type="checkbox" name="redirect_rule_execute_on_' + ruleIndex + '[]" value="campaign_click"' + onCampaign + '><span style="font-size:12px;">Campaign Click</span></label>' +
            '<label style="display:flex;align-items:center;gap:6px;cursor:pointer;"><input type="checkbox" name="redirect_rule_execute_on_' + ruleIndex + '[]" value="offer_click"' + onOffer + '><span style="font-size:12px;">Offer Click</span></label>' +
            '</div></div></div>';

        container.appendChild(row);
        updateRedirectRuleNumbers();
    };

    function buildWizardRedirectOfferPickerHtml() {
        const offers = Array.isArray(window.redirectRuleOffers) ? window.redirectRuleOffers : [];
        if (!offers.length) {
            return '';
        }
        let opts = '<option value="">Or pick an existing offer…</option>';
        offers.forEach(function (off) {
            if (!off || !off.url) return;
            opts += '<option value="' + escapeHtml(off.url) + '">#' + (off.id || '') + ' — ' + escapeHtml(off.name || 'Offer') + '</option>';
        });
        return '<select class="redirect-rule-offer-picker" style="width:100%;margin-top:6px;padding:6px 8px;border:2px solid #ddd;border-radius:4px;font-size:12px;" aria-label="Fill redirect URL from an offer" onchange="applyWizardRedirectOfferPicker(this)">' + opts + '</select>';
    }

    window.applyWizardRedirectOfferPicker = function (selectEl) {
        if (!selectEl) return;
        const wrap = selectEl.closest('.redirect-rule-row') || selectEl.parentElement;
        const urlInput = wrap ? wrap.querySelector('.redirect-rule-url-input, input[name="redirect_rule_url[]"]') : null;
        if (!urlInput) return;
        if (selectEl.value) {
            urlInput.value = selectEl.value;
        }
    };

    window.removeRedirectRule = function (btn) {
        btn.closest('.redirect-rule-row').remove();
        updateRedirectRuleNumbers();
    };

    function bootstrapRedirectRulesFromPost() {
        const rules = window.wizardRedirectRulesFromPost;
        if (!rules || !rules.length) return;
        const container = document.getElementById('redirect_rules_container');
        if (!container || container.querySelectorAll('.redirect-rule-row').length > 0) return;
        rules.forEach(function (rule) {
            addRedirectRule(rule);
        });
    }

    function bindCustomTokenInputListeners() {
        const c = document.getElementById('custom_tokens_container');
        if (!c || c.getAttribute('data-token-listeners') === '1') return;
        c.setAttribute('data-token-listeners', '1');
        c.addEventListener('input', function (e) {
            if (e.target.matches('input[name="custom_token_name[]"], input[name="custom_token_parameter[]"]')) {
                refreshRedirectRuleTokenDropdowns();
            }
        });
        c.addEventListener('change', function (e) {
            if (e.target.matches('input[name="custom_token_placeholder[]"]')) {
                updateTokenUrlAppend(e.target);
            }
        });
    }

    window.addSlugRow = function () {
        const c = document.getElementById('slug-items-container');
        const clone = c.querySelector('.slug-row').cloneNode(true);
        clone.querySelectorAll('input').forEach(function (i) {
            i.value = '';
        });
        c.appendChild(clone);
    };

    window.removeSlugRow = function (btn) {
        const c = document.getElementById('slug-items-container');
        if (c.querySelectorAll('.slug-row').length <= 1) return;
        btn.closest('.slug-row').remove();
    };

    window.validateSlugInput = function (input) {
        const err = input.parentElement.querySelector('.slug-error');
        if (!err) return;
        err.style.display = 'none';
        if (input.value && !/^[a-zA-Z0-9_-]+$/.test(input.value.trim())) {
            err.textContent = 'Invalid slug format.';
            err.style.display = 'block';
            input.style.borderColor = '#d32f2f';
        } else {
            input.style.borderColor = '#ddd';
        }
    };

    window.validateAllSlugs = function () {
        const seen = {};
        let ok = true;
        document.querySelectorAll('#slug-items-container input[name="slug[]"]').forEach(function (inp) {
            const s = inp.value.trim().toLowerCase();
            if (!s) return;
            if (seen[s]) {
                ok = false;
                inp.style.borderColor = '#d32f2f';
            }
            seen[s] = true;
        });
        if (!ok) alert('Duplicate slugs found.');
        return ok;
    };

    document.addEventListener('DOMContentLoaded', function () {
        initWizard();
        toggleTrafficSourceSelector();
        initializeDisabledStates();
        updateFlowFields();
        syncWhopWizardUi();
        const tsSelect = document.getElementById('traffic_source_id');
        if (tsSelect) {
            tsSelect.addEventListener('change', function () {
                toggleTrafficSourceSelector();
                refreshRedirectRuleTokenDropdowns();
            });
        }
        bindCustomTokenInputListeners();
        bootstrapRedirectRulesFromPost();
    });
})();
