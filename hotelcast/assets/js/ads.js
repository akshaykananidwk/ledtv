/*!
 * 2.10.9 ad tracking loader (core/AdTracking.php, docs/modules/ad_tracking.md).
 * Shows the cookie banner and loads Google Analytics 4 / Google Ads (gtag.js) and the Meta Pixel ONLY after the
 * visitor accepts. Never reads form fields: no name, phone or e-mail is sent. Events:
 *   sign_up (queued by the server), tv_app_download, whatsapp_click, call_click (link clicks).
 */
(function (w, d) {
  'use strict';
  var el = d.getElementById('hc-ads-cfg');
  if (!el || w.HCAds) return;
  var cfg;
  try { cfg = JSON.parse(el.textContent || '{}'); } catch (e) { return; }
  var loaded = false;
  var pending = (cfg.events || []).slice();

  function setConsent(v) {
    var exp = new Date(Date.now() + 180 * 864e5).toUTCString();
    d.cookie = cfg.cookie + '=' + v + '; expires=' + exp + '; path=' + (cfg.path || '/') + '; SameSite=Lax' + (cfg.secure ? '; Secure' : '');
    cfg.consent = v;
  }
  function script(src) {
    var s = d.createElement('script'); s.async = true; s.src = src; d.head.appendChild(s);
  }

  function load() {
    if (loaded) return;
    loaded = true;
    if (cfg.ga4 || cfg.gads) {
      w.dataLayer = w.dataLayer || [];
      w.gtag = w.gtag || function () { w.dataLayer.push(arguments); };
      w.gtag('js', new Date());
      w.gtag('consent', 'default', { ad_storage: 'granted', analytics_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted' });
      if (cfg.ga4) w.gtag('config', cfg.ga4);
      // No enhanced conversions: Google must not read e-mail / phone fields from the page.
      if (cfg.gads) w.gtag('config', cfg.gads, { allow_enhanced_conversions: false });
      script('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(cfg.ga4 || cfg.gads));
    }
    if (cfg.meta) {
      var f = w.fbq = function () { f.callMethod ? f.callMethod.apply(f, arguments) : f.queue.push(arguments); };
      if (!w._fbq) w._fbq = f;
      f.push = f; f.loaded = true; f.version = '2.0'; f.queue = [];
      // autoConfig off: Meta must not read buttons or form fields (no automatic advanced matching).
      w.fbq('set', 'autoConfig', false, cfg.meta);
      w.fbq('init', cfg.meta);
      w.fbq('track', 'PageView');
      script('https://connect.facebook.net/en_US/fbevents.js');
    }
    var p = pending; pending = [];
    p.forEach(function (ev) { send(ev.e, ev.p || {}); });
  }

  var META = { sign_up: ['track', 'CompleteRegistration'], tv_app_download: ['trackCustom', 'TvAppDownload'],
    whatsapp_click: ['track', 'Contact', { content_name: 'whatsapp' }], call_click: ['track', 'Contact', { content_name: 'call' }] };

  function send(name, params) {
    if (cfg.consent !== 'all') return;
    if (!loaded) { pending.push({ e: name, p: params }); return; }
    if (w.gtag && cfg.ga4) w.gtag('event', name, Object.assign({ send_to: cfg.ga4 }, params || {}));
    if (w.gtag && cfg.gads && name === 'sign_up') w.gtag('event', 'conversion', { send_to: cfg.gads + '/' + cfg.gadsLabel });
    if (w.fbq && cfg.meta && META[name]) {
      var m = META[name];
      w.fbq(m[0], m[1], m[2] || {});
    }
  }

  // Link clicks: TV app download (/app), WhatsApp, call.
  d.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    var href = a.getAttribute('href') || '';
    var name = null;
    if (/^tel:/i.test(href)) name = 'call_click';
    else if (/^https?:\/\/(wa\.me|api\.whatsapp\.com|chat\.whatsapp\.com)\//i.test(href)) name = 'whatsapp_click';
    else {
      try {
        var u = new URL(a.href, location.href);
        if (u.origin === location.origin && /\/app\/?$/.test(u.pathname)) name = 'tv_app_download';
      } catch (x) {}
    }
    if (!name) return;
    // Only where on the page, never the link target (a phone number) or any form value.
    send(name, { link_location: (a.closest('[id]') || {}).id || '' });
  }, true);

  // Banner
  var banner = null;
  // 2.10.10 while the banner is open the page gets extra space at the bottom, so nothing (WhatsApp / sign-up
  // buttons at the end of a page) stays hidden under it.
  var padBefore = '';
  function hide() { if (banner) { banner.remove(); banner = null; d.body.style.paddingBottom = padBefore; } }
  function show() {
    if (banner) return;
    banner = d.createElement('div');
    banner.className = 'hc-consent';
    banner.setAttribute('role', 'dialog');
    banner.setAttribute('aria-label', cfg.text.label);
    var p = d.createElement('p'); p.textContent = cfg.text.msg; banner.appendChild(p);
    var row = d.createElement('div'); row.className = 'hc-consent-btns';
    var no = d.createElement('button'); no.type = 'button'; no.className = 'hc-consent-no'; no.textContent = cfg.text.reject;
    var yes = d.createElement('button'); yes.type = 'button'; yes.className = 'hc-consent-yes'; yes.textContent = cfg.text.accept;
    no.addEventListener('click', function () { setConsent('necessary'); hide(); if (loaded) location.reload(); });
    yes.addEventListener('click', function () { setConsent('all'); hide(); load(); });
    row.appendChild(no); row.appendChild(yes); banner.appendChild(row);
    d.body.appendChild(banner);
    padBefore = d.body.style.paddingBottom;
    d.body.style.paddingBottom = (banner.offsetHeight + 24) + 'px';
  }
  d.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-hc-consent-open]') : null;
    if (t) { e.preventDefault(); show(); }
  });

  w.HCAds = { send: send, consent: function () { return cfg.consent; }, show: show };
  function init() { if (cfg.consent === 'all') load(); else if (cfg.consent !== 'necessary') show(); }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', init); else init();
})(window, document);
