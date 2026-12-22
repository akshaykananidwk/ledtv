/*!
 * 2.10.9 AK Earn page-view beacon without personal data (core/AkEarn.php::scriptTag).
 * ak-connect.js is loaded with data-no-beacon="1" so it never sends typed mobile numbers; that switch also stops its
 * page-view beacon, so this sends the same beacon: {site_key, visitor_id, ref, url}. No secret, no money effect.
 */
(function (w, d) {
  'use strict';
  var s = d.currentScript;
  if (!s) return;
  var key = s.getAttribute('data-site-key') || '', master = (s.getAttribute('data-master') || '').replace(/\/+$/, '');
  function go() {
    if (!key || !master || !w.AKConnect) return;
    var body = JSON.stringify({ site_key: key, visitor_id: w.AKConnect.visitorId(), ref: w.AKConnect.ref(), url: location.href.slice(0, 300) });
    var url = master + '/api/v1/beacon';
    try { if (navigator.sendBeacon && navigator.sendBeacon(url, new Blob([body], { type: 'text/plain' }))) return; } catch (e) {}
    try { fetch(url, { method: 'POST', body: body, mode: 'no-cors', keepalive: true, headers: { 'Content-Type': 'text/plain' } }); } catch (e) {}
  }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', go); else go();
})(window, document);
