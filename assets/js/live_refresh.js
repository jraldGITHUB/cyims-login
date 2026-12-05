// Live updates for server-rendered pages.
//
// window.LIVE_REFRESH = {
//   url, anonKey, accessToken,
//   tables:   ['training_invitations', ...],
//   selector: '#live-region',        // what to swap (mode "swap")
//   mode:     'swap' | 'banner',     // banner = just show "Updates available"
//   pollMs:   15000                  // fallback polling if Realtime is not connected
// }
//
// Uses Supabase Realtime (postgres_changes). If the socket is not connected,
// falls back to polling so the page still updates without a manual refresh.
//
// window.__liveRefreshStop() shuts everything down (socket, timers, listeners,
// banner). nav_swap.js calls it before switching to another page.
(function () {
  // If an older copy is still running (sidebar navigation), stop it first.
  if (typeof window.__liveRefreshStop === 'function') {
    try { window.__liveRefreshStop(); } catch (e) {}
  }

  var cfg = window.LIVE_REFRESH;
  if (!cfg) { return; }
  var mode = cfg.mode || 'swap';
  var pollMs = cfg.pollMs || 15000;
  var debounceTimer = null;
  var pollTimer = null;
  var connected = false;
  var bannerShown = false;
  var bannerEl = null;
  var lastHtmlSig = null;
  var stopped = false;
  var client = null;
  var ch = null;

  // ---------- helpers ----------
  function userIsBusy() {
    // Youth drop dialog (.yd-modal-backdrop) or staff Add/Edit/Import modals (.yr-modal-backdrop.is-open)
    var modalOpen = document.querySelector('.yd-modal-backdrop:not([hidden]), .yr-modal-backdrop.is-open');
    var a = document.activeElement;
    var typing = a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName);
    return !!(modalOpen || typing);
  }

  function showBanner() {
    if (bannerShown || stopped) { return; }
    bannerShown = true;
    var b = document.createElement('div');
    bannerEl = b;
    b.setAttribute('role', 'status');
    b.style.cssText = 'position:fixed;left:50%;bottom:20px;transform:translateX(-50%);z-index:9999;' +
      'background:#0038a8;color:#fff;padding:10px 16px;border-radius:999px;font:600 13px "Public Sans",sans-serif;' +
      'box-shadow:0 6px 20px rgba(0,0,0,.25);display:flex;gap:12px;align-items:center;';
    b.innerHTML = '<span>New updates available</span>';
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.textContent = 'Refresh';
    btn.style.cssText = 'background:#fff;color:#0038a8;border:0;border-radius:999px;padding:5px 12px;font-weight:700;cursor:pointer;';
    btn.onclick = function () { window.location.reload(); };
    b.appendChild(btn);
    document.body.appendChild(b);
  }

  // Remembers which collapsible panels the person had open, so a swap
  // doesn't snap them shut.
  function swapRegion(html) {
    if (stopped) { return; }
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var next = doc.querySelector(cfg.selector);
    var cur = document.querySelector(cfg.selector);
    if (!next || !cur) { return; }

    var sig = next.innerHTML;
    if (sig === lastHtmlSig) { return; }          // nothing changed
    lastHtmlSig = sig;

    var openIds = [];
    cur.querySelectorAll('[id]').forEach(function (el) {
      var counterpart = next.querySelector('#' + CSS.escape(el.id));
      if (counterpart && counterpart.hasAttribute('hidden') && !el.hasAttribute('hidden')) {
        openIds.push(el.id);
      }
    });
    var scrollY = window.scrollY;

    cur.innerHTML = next.innerHTML;

    openIds.forEach(function (id) {
      var panel = document.getElementById(id);
      if (!panel) { return; }
      panel.hidden = false;
      var opener = cur.querySelector('[aria-controls="' + id + '"],[data-toggle-panel="' + id + '"]');
      if (opener) { opener.setAttribute('aria-expanded', 'true'); }
    });
    window.scrollTo(0, scrollY);

    if (typeof window.liveRefreshAfter === 'function') { window.liveRefreshAfter(); }
  }

  function fetchPage() {
    return fetch(window.location.pathname + window.location.search, {
      credentials: 'same-origin',
      headers: { 'X-Live-Refresh': '1' }
    }).then(function (r) {
      if (stopped) { return null; }
      if (r.redirected && /login|index\.php/i.test(r.url) && r.url !== window.location.href) {
        window.location.href = r.url;              // session ended
        return null;
      }
      return r.ok ? r.text() : null;
    });
  }

  function onChange() {
    if (stopped) { return; }
    if (mode === 'banner') { showBanner(); return; }
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(function run() {
      if (stopped) { return; }
      if (userIsBusy() || document.hidden) { debounceTimer = setTimeout(run, 2000); return; }
      fetchPage().then(function (html) { if (html) { swapRegion(html); } }).catch(function () {});
    }, 400);
  }

  // ---------- Realtime ----------
  if (window.supabase && cfg.url && cfg.anonKey) {
    try {
      client = window.supabase.createClient(cfg.url, cfg.anonKey, {
        global: { headers: { Authorization: 'Bearer ' + cfg.accessToken } }
      });
      client.realtime.setAuth(cfg.accessToken);
      ch = client.channel('live-' + Math.random().toString(36).slice(2));
      (cfg.tables || []).forEach(function (t) {
        ch.on('postgres_changes', { event: '*', schema: 'public', table: t }, onChange);
      });
      ch.subscribe(function (status) {
        connected = (status === 'SUBSCRIBED');
      });
    } catch (e) { connected = false; }
  }

  // ---------- Polling fallback (only while Realtime isn't connected) ----------
  if (mode === 'swap') {
    pollTimer = setInterval(function () {
      if (stopped || connected || document.hidden || userIsBusy()) { return; }
      fetchPage().then(function (html) {
        if (html) { swapRegion(html); }
      }).catch(function () {});
    }, pollMs);
  }

  // Catch up right away when the tab becomes visible again.
  function onVisible() {
    if (!stopped && !document.hidden && mode === 'swap' && !userIsBusy()) {
      fetchPage().then(function (html) { if (html) { swapRegion(html); } }).catch(function () {});
    }
  }
  document.addEventListener('visibilitychange', onVisible);

  // ---------- Cleanup (used by nav_swap.js when leaving the page) ----------
  window.__liveRefreshStop = function () {
    stopped = true;
    clearTimeout(debounceTimer);
    clearInterval(pollTimer);
    document.removeEventListener('visibilitychange', onVisible);
    try { if (client && ch) { client.removeChannel(ch); } } catch (e) {}
    try { if (client) { client.realtime.disconnect(); } } catch (e) {}
    if (bannerEl && bannerEl.parentNode) { bannerEl.parentNode.removeChild(bannerEl); }
    window.__liveRefreshStop = undefined;
  };
})();