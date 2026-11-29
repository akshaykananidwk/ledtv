/* 2.10.7 Captcha: "new picture" button (core/Captcha.php). External file so it also runs under strict CSP. */
(function () {
  'use strict';
  if (window.hcCaptchaInit) return;
  window.hcCaptchaInit = true;
  function init() {
    document.querySelectorAll('.hc-captcha').forEach(function (box) {
      var img = box.querySelector('[data-captcha-img]');
      var btn = box.querySelector('[data-captcha-refresh]');
      var input = box.querySelector('input[name="captcha"]');
      if (!img || !btn) return;
      btn.addEventListener('click', function () {
        img.src = img.getAttribute('data-src') + '&r=' + Date.now();
        if (input) { input.value = ''; input.focus(); }
      });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
