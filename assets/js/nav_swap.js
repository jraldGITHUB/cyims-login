// Sidebar navigation WITHOUT a full page reload.
// Click a sidebar link -> fetch that page -> swap only <div class="app-main">
// and the page-specific extras (modals, page scripts) that sit after .app-shell.
// Any problem falls back to a normal page load, so nothing is ever stuck.
//
// Needs the updated live_refresh.js (it exposes window.__liveRefreshStop so
// the old page's realtime connection and timers are shut down on each swap).
(function () {
  var loadedScripts = new Set();
  document.querySelectorAll('script[src]').forEach(function (s) { loadedScripts.add(s.src); });
  var busy = false;

  // Scripts that must run again on every page, even if already loaded once.
  // live_refresh.js reads window.LIVE_REFRESH, which is different per page.
  function mustRerun(src) { return /live_refresh\.js/i.test(src); }

  function fallback(url) { window.location.href = url; }

  function loadStyles(doc) {
    var wanted = [];
    doc.head.querySelectorAll('link[rel="stylesheet"]').forEach(function (l) { wanted.push(l.href); });
    var waits = [];
    wanted.forEach(function (href) {
      if (document.querySelector('link[rel="stylesheet"][href="' + href + '"]')) { return; }
      waits.push(new Promise(function (res) {
        var n = document.createElement('link');
        n.rel = 'stylesheet'; n.href = href;
        n.onload = n.onerror = res;
        document.head.appendChild(n);
      }));
    });
    return Promise.all(waits).then(function () {
      // Drop the previous page's own stylesheets so they can't bleed into this page.
      document.querySelectorAll('link[rel="stylesheet"]').forEach(function (l) {
        if (wanted.indexOf(l.href) === -1) { l.remove(); }
      });
    });
  }

  // Runs scripts one after another (external ones wait until loaded).
  function runScripts(list) {
    return list.reduce(function (p, old) {
      return p.then(function () {
        return new Promise(function (res) {
          if (old.src) {
            if (loadedScripts.has(old.src) && !mustRerun(old.src)) { return res(); }
            loadedScripts.add(old.src);
          }
          var s = document.createElement('script');
          Array.prototype.forEach.call(old.attributes, function (a) { s.setAttribute(a.name, a.value); });
          if (old.src) {
            // Cache-bust re-runs so the browser executes the file again.
            if (mustRerun(old.src)) { s.src = old.src + (old.src.indexOf('?') === -1 ? '?' : '&') + 'r=' + Date.now(); }
            s.onload = s.onerror = res;
          } else {
            s.text = old.textContent;
          }
          document.body.appendChild(s);
          if (!old.src) { res(); }
        });
      });
    }, Promise.resolve());
  }

  function extrasAfterShell(root) {
    var shell = root.querySelector('.app-shell');
    var out = [];
    for (var n = shell && shell.nextSibling; n; n = n.nextSibling) { out.push(n); }
    return out;
  }

  function stopOldPage() {
    // Shut down the previous page's live refresh (socket, timers, banner).
    try { if (typeof window.__liveRefreshStop === 'function') { window.__liveRefreshStop(); } } catch (e) {}
    window.LIVE_REFRESH = undefined;
    window.liveRefreshAfter = undefined;
  }

  function swap(doc, url, push) {
    var newMain = doc.querySelector('.app-main');
    var oldMain = document.querySelector('.app-main');
    if (!newMain || !oldMain) { return fallback(url); }

    return loadStyles(doc).then(function () {
      stopOldPage();

      // 1. Remove the old page's modals/scripts (everything after .app-shell).
      extrasAfterShell(document).forEach(function (n) { n.remove(); });

      // 2. Swap the main area.
      var scriptsInMain = Array.prototype.slice.call(newMain.querySelectorAll('script'));
      scriptsInMain.forEach(function (s) { s.remove(); });
      oldMain.replaceWith(document.importNode(newMain, true));

      // 3. Add the new page's modals first, then run its scripts.
      var scripts = [];
      extrasAfterShell(doc).forEach(function (n) {
        if (n.nodeName === 'SCRIPT') { scripts.push(n); return; }
        if (n.nodeType === 1 && n.nodeName === 'LINK') { return; }
        if (n.nodeType === 1) {
          document.body.appendChild(document.importNode(n, true));
        }
      });
      // Leaflet's stylesheet link (training programs) lives after the shell too.
      extrasAfterShell(doc).forEach(function (n) {
        if (n.nodeName === 'LINK' && !document.querySelector('link[href="' + n.getAttribute('href') + '"]')) {
          document.head.appendChild(n.cloneNode());
        }
      });

      document.title = doc.title;
      if (push) { history.pushState({ nav: 1 }, '', url); }

      // Highlight the right sidebar link and close the mobile drawer.
      var path = new URL(url, location.href).pathname;
      document.querySelectorAll('.sidebar-nav .nav-link').forEach(function (a) {
        a.classList.toggle('is-active', new URL(a.href, location.href).pathname === path);
      });
      var sb = document.getElementById('sidebar'), ov = document.getElementById('sidebar-overlay');
      if (sb) { sb.classList.remove('is-open'); }
      if (ov) { ov.classList.remove('is-active'); }

      window.scrollTo(0, 0);
      return runScripts(scriptsInMain.concat(scripts));
    });
  }

  function go(url, push) {
    if (busy) { return; }
    busy = true;
    document.body.style.cursor = 'progress';
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'nav-swap' } })
      .then(function (r) {
        var samePath = new URL(r.url).pathname === new URL(url, location.href).pathname;
        if (!r.ok || (r.redirected && !samePath)) { throw new Error('redirect'); }
        return r.text();
      })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        return swap(doc, url, push);
      })
      .catch(function () { fallback(url); })
      .then(function () { busy = false; document.body.style.cursor = ''; });
  }

  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('.sidebar-nav a.nav-link');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) { return; }
    if (a.origin !== location.origin) { return; }
    e.preventDefault();
    if (a.href === location.href) { return; }
    go(a.href, true);
  });

  // Browser Back / Forward.
  history.replaceState({ nav: 1 }, '', location.href);
  window.addEventListener('popstate', function () { go(location.href, false); });
})();
