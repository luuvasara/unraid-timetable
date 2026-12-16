/* Timetable: shows one day of the timeline at a time (all 7 stay in the page for print and without JavaScript),
 * remembers the day picked while the page is open, and sends Scheduler links to the right tab. Nothing is sent to
 * the server and nothing is changed. */
(function () {
  'use strict';
  var root = document.getElementById('tt-timeline');
  if (root && !root.dataset.ttStarted) {
    root.dataset.ttStarted = '1';
    var pick = root.querySelector('.tt-daypick');
    var days = root.querySelectorAll('.tt-day');
    var buttons = pick ? pick.querySelectorAll('.tt-dp') : [];
    var show = function (n) {
      for (var i = 0; i < days.length; i++) days[i].hidden = String(i) !== String(n);
      for (var k = 0; k < buttons.length; k++) {
        var on = buttons[k].getAttribute('data-day') === String(n);
        buttons[k].setAttribute('aria-selected', on ? 'true' : 'false');
        buttons[k].tabIndex = on ? 0 : -1;
      }
    };
    if (pick && days.length) {
      root.classList.add('tt-js');
      pick.hidden = false;
      show(0);
      pick.addEventListener('click', function (e) {
        var b = e.target.closest('.tt-dp');
        if (b) show(b.getAttribute('data-day'));
      });
      pick.addEventListener('keydown', function (e) {
        var cur = Array.prototype.indexOf.call(buttons, document.activeElement);
        if (cur < 0) return;
        var next = e.key === 'ArrowRight' ? cur + 1 : e.key === 'ArrowLeft' ? cur - 1 : e.key === 'Home' ? 0 : e.key === 'End' ? buttons.length - 1 : null;
        if (next === null) return;
        e.preventDefault();
        next = (next + buttons.length) % buttons.length;
        show(buttons[next].getAttribute('data-day'));
        buttons[next].focus();
      });
      // on a narrow screen, start today's chart scrolled so the now line is in view
      var scrollers = root.querySelectorAll('.tt-day .tt-scroll');
      for (var s = 0; s < scrollers.length; s++) {
        var now = scrollers[s].querySelector('.tt-now');
        if (now && scrollers[s].scrollWidth > scrollers[s].clientWidth) {
          var x = now.getBoundingClientRect().left - scrollers[s].getBoundingClientRect().left;
          scrollers[s].scrollLeft = Math.max(0, x - scrollers[s].clientWidth * 0.5);
        }
      }
    }
  }
  // Plan tab: the quiet-hours choice is kept in this browser (localStorage) and sent as GET values; the server only
  // renders with them. A page opened without them gets the stored choice. Nothing is saved on the server.
  var pref = document.getElementById('tt-pref');
  if (pref && !pref.dataset.ttStarted) {
    pref.dataset.ttStarted = '1';
    var KEY = 'unraid-timetable.plan';
    var params = new URLSearchParams(window.location.search);
    var store = function (v) { try { window.localStorage.setItem(KEY, v); } catch (err) { /* storage off: the choice lasts for this page only */ } };
    var read = function () { try { return window.localStorage.getItem(KEY); } catch (err) { return null; } };
    var syncCustom = function () {
      var custom = pref.querySelector('input[name="quiet"][value="custom"]');
      var sels = pref.querySelectorAll('.tt-custom select');
      for (var i = 0; i < sels.length; i++) sels[i].disabled = !(custom && custom.checked);
    };
    if (params.has('quiet')) {
      var q = params.get('quiet');
      store(q === 'custom' ? 'custom:' + params.get('from') + '-' + params.get('to') : q);
    } else {
      var saved = read();
      // "none" (no quiet hours) is what the server shows when nothing is chosen, so it needs no reload
      var m = saved ? saved.match(/^(none|nights|days|custom:(\d{1,2})-(\d{1,2}))$/) : null;
      if (m && saved !== 'none') {
        // reload with the stored choice only once the Plan tab is shown, so opening the other tabs costs no reload
        var go = function () {
          params.set('quiet', m[2] !== undefined ? 'custom' : saved);
          if (m[2] !== undefined) { params.set('from', m[2]); params.set('to', m[3]); }
          window.location.replace(window.location.pathname + '?' + params.toString() + window.location.hash);
        };
        if (!('IntersectionObserver' in window)) go();
        else new IntersectionObserver(function (en, ob) { if (en[0].isIntersecting) { ob.disconnect(); go(); } }).observe(pref);
      }
    }
    syncCustom();
    // Unraid adds its csrf_token field to every form; a GET form would put that token in the address bar and the
    // browser history, so the address is built from the three plan fields only
    var show = function () {
      var q = pref.querySelector('input[name="quiet"]:checked');
      var p = new URLSearchParams(window.location.search);
      p.delete('csrf_token');
      p.set('quiet', q ? q.value : 'none');
      p.delete('from'); p.delete('to');
      if (q && q.value === 'custom') { p.set('from', pref.querySelector('select[name="from"]').value); p.set('to', pref.querySelector('select[name="to"]').value); }
      window.location.assign(window.location.pathname + '?' + p.toString() + window.location.hash);
    };
    pref.addEventListener('submit', function (e) { e.preventDefault(); show(); });
    pref.addEventListener('change', function (e) {
      syncCustom();
      // a preset shows its plan at once; custom hours wait for the button, so both hours can be picked first
      if (e.target.name === 'quiet' && e.target.value !== 'custom') show();
    });
  }
  // Settings > Scheduler opens the tab remembered in the cookie "one"; set it to the job's tab (core does the same).
  // The script is loaded by two tabs of one page: hook the click once.
  if (document.documentElement.dataset.ttGo) return;
  document.documentElement.dataset.ttGo = '1';
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('.tt a.tt-go[data-tab]');
    if (!a) return;
    try { document.cookie = 'one=' + encodeURIComponent(a.getAttribute('data-tab')) + '; path=/'; } catch (err) { /* cookies off: the page opens on its last tab */ }
  });
})();
