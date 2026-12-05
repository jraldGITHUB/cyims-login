/**
 * rec_background.js -- "Matching in progress" notification for Find Best Matches.
 *
 * The analysis itself runs on the server (dashboard/youth_recommend.php), one time-limited
 * step at a time, and keeps running even if the person leaves the page. This file only
 * (1) starts it, (2) checks on it, and (3) shows a small notification in the corner:
 *
 *     Matching in progress  (spinner)   ->   Matches ready  [View results] [Dismiss]
 *
 * Notification behaviour:
 *   - "Matching in progress" stays on screen until the run finishes.
 *   - "Matches ready" / "Matching didn't finish" slide away on their own after 10 seconds
 *     (a thin countdown bar along the bottom shows the time left; hovering or focusing the
 *     card pauses it). They then fold into a small tab on the right edge of the screen;
 *     click the tab to bring the notification back.
 *   - The x button slides the card away (tab stays); "Dismiss" forgets the result completely.
 *
 * Load it on the Recommendations page AND on every other dashboard page (one line in the
 * shared layout footer) so the notification follows the person around:
 *
 *     <script src="/assets/js/rec_background.js" defer></script>
 *
 * It remembers the Recommendations page address + CSRF token in localStorage when a run
 * starts, so other pages need no configuration. Nothing here changes any matching logic.
 */
(function () {
  'use strict';
  if (window.RecBackground) { return; }

  var KEY = 'recBackground.v1';
  var POLL_MS = 3000;          // how often to check while another request is doing the work
  var RETRY_MS = 4000;         // wait before retrying after a network hiccup
  var MAX_FAILS = 6;           // consecutive failures before giving up
  var AUTO_HIDE_MS = 10000;    // "ready" / "error" cards slide away after this long
  var LEAVE_MS = 420;          // length of the slide-out animation (keep in sync with the CSS)

  var cfg = null;
  var inFlight = false;
  var timer = null;
  var fails = 0;
  var toast = null;
  var peek = null;
  var lastRunId = null;

  var currentMode = null;      // 'running' | 'done' | 'error' | null (nothing shown)
  var lastView = null;         // what the card last showed, so the side tab can bring it back
  var hideTimer = null;        // auto-hide timeout
  var hideStart = 0;           // when the current auto-hide countdown (re)started
  var hideRemaining = AUTO_HIDE_MS;
  var leaveTimer = null;       // finishes the slide-out animation
  var paused = false;          // countdown paused by hover / keyboard focus

  function load() { try { var raw = window.localStorage.getItem(KEY); return raw ? JSON.parse(raw) : null; } catch (e) { return null; } }
  function save(c) { try { window.localStorage.setItem(KEY, JSON.stringify(c)); } catch (e) { /* ignore */ } }
  function drop() { try { window.localStorage.removeItem(KEY); } catch (e) { /* ignore */ } }

  function emit(state) {
    try { document.dispatchEvent(new CustomEvent('recbg:state', { detail: { state: state } })); } catch (e) { /* ignore */ }
  }

  function injectStyles() {
    if (document.getElementById('recbg-styles')) { return; }
    var css = ''
      /* ---- the card ---- */
      + '.recbg-toast{--recbg-accent:#0038a8;--recbg-tint:#e8efff;'
      + 'position:fixed;right:20px;bottom:20px;z-index:2147483000;width:360px;max-width:calc(100vw - 32px);'
      + 'display:flex;gap:14px;align-items:flex-start;padding:16px 38px 20px 20px;overflow:hidden;'
      + 'background:linear-gradient(180deg,#ffffff 0%,#f6f9ff 100%);color:#1f2937;'
      + 'border:1px solid #d7dde8;border-radius:16px;'
      + 'box-shadow:0 18px 40px rgba(15,23,42,.18),0 2px 6px rgba(15,23,42,.08);'
      + 'font-family:"Public Sans",system-ui,-apple-system,"Segoe UI",sans-serif;font-size:14px;line-height:1.4}'
      + '.recbg-toast[hidden]{display:none}'
      + '.recbg-toast::before{content:"";position:absolute;left:0;top:0;bottom:0;width:4px;background:var(--recbg-accent)}'
      + '.recbg-toast.is-done{--recbg-accent:#2f6b46;--recbg-tint:#e6f3ec}'
      + '.recbg-toast.is-error{--recbg-accent:#a90f21;--recbg-tint:#fbe9eb}'
      + '.recbg-toast.is-entering{animation:recbg-in .55s cubic-bezier(.2,.9,.3,1.15) both}'
      + '.recbg-toast.is-leaving{animation:recbg-out .42s cubic-bezier(.55,0,.75,.2) forwards;pointer-events:none}'

      /* ---- icon badge ---- */
      + '.recbg-icon{position:relative;flex:0 0 auto;width:42px;height:42px;border-radius:50%;'
      + 'display:flex;align-items:center;justify-content:center;color:var(--recbg-accent);background:var(--recbg-tint)}'
      + '.recbg-icon::after{content:"";position:absolute;inset:0;border-radius:50%;border:2px solid var(--recbg-accent);opacity:0;pointer-events:none}'
      + '.recbg-toast.is-running .recbg-icon::after{animation:recbg-ring 1.7s ease-out infinite}'
      + '.recbg-toast.is-done .recbg-icon{animation:recbg-pop .5s cubic-bezier(.2,1.4,.4,1) both}'
      + '.recbg-toast.is-done .recbg-icon::after{animation:recbg-ring .9s .15s ease-out 1 both}'
      + '.recbg-toast.is-error .recbg-icon{animation:recbg-shake .55s ease both}'
      + '.recbg-spin{animation:recbg-spin .9s linear infinite;transform-origin:50% 50%}'
      + '.recbg-check{stroke-dasharray:22;stroke-dashoffset:22;animation:recbg-draw .45s .2s ease-out forwards}'

      /* ---- text ---- */
      + '.recbg-body{flex:1 1 auto;min-width:0}'
      + '.recbg-title{margin:0;font-weight:700;font-size:14.5px;display:flex;align-items:baseline;gap:2px}'
      + '.recbg-text{margin:3px 0 0;color:#5b6472;font-size:12.5px}'
      + '.recbg-dots{display:inline-flex;gap:3px;margin-left:4px}'
      + '.recbg-dots[hidden]{display:none}'
      + '.recbg-dots i{width:4px;height:4px;border-radius:50%;background:var(--recbg-accent);animation:recbg-dot 1.2s ease-in-out infinite}'
      + '.recbg-dots i:nth-child(2){animation-delay:.15s}'
      + '.recbg-dots i:nth-child(3){animation-delay:.3s}'

      /* ---- buttons ---- */
      + '.recbg-actions{display:flex;gap:8px;margin-top:12px}'
      + '.recbg-actions[hidden]{display:none}'
      + '.recbg-actions .recbg-btn{animation:recbg-rise .4s .25s ease both}'
      + '.recbg-actions .recbg-btn + .recbg-btn{animation-delay:.33s}'
      + '.recbg-btn{border:1px solid #d7dde8;background:#fff;color:#1f2937;border-radius:9px;padding:7px 13px;'
      + 'font:inherit;font-size:12.5px;font-weight:600;cursor:pointer;transition:background .15s,transform .15s,box-shadow .15s}'
      + '.recbg-btn:hover{background:#f4f6fa;transform:translateY(-1px)}'
      + '.recbg-btn:active{transform:translateY(0)}'
      + '.recbg-btn.is-primary{background:var(--recbg-accent);border-color:var(--recbg-accent);color:#fff;'
      + 'box-shadow:0 3px 10px rgba(15,23,42,.18)}'
      + '.recbg-btn.is-primary:hover{filter:brightness(1.12);background:var(--recbg-accent)}'
      + '.recbg-btn:focus-visible,.recbg-x:focus-visible,.recbg-peek:focus-visible{outline:2px solid var(--recbg-accent);outline-offset:2px}'
      + '.recbg-x{position:absolute;top:8px;right:10px;width:24px;height:24px;border:0;border-radius:50%;background:transparent;'
      + 'color:#7b8494;font-size:18px;line-height:1;cursor:pointer;transition:background .15s,color .15s,transform .2s}'
      + '.recbg-x:hover{background:#e9edf4;color:#1f2937;transform:rotate(90deg)}'

      /* ---- bottom bar: moving bar while running, countdown when finished ---- */
      + '.recbg-bar{position:absolute;left:0;right:0;bottom:0;height:4px;background:var(--recbg-tint);overflow:hidden}'
      + '.recbg-bar-fill{display:block;height:100%;width:100%;background:var(--recbg-accent);transform-origin:left center}'
      + '.recbg-toast.is-running .recbg-bar-fill{width:38%;border-radius:4px;animation:recbg-slide 1.5s ease-in-out infinite}'
      + '.recbg-toast.is-done .recbg-bar-fill,.recbg-toast.is-error .recbg-bar-fill{animation:recbg-countdown ' + (AUTO_HIDE_MS / 1000) + 's linear forwards}'
      + '.recbg-toast.is-paused .recbg-bar-fill{animation-play-state:paused}'

      /* ---- side tab the card folds into ---- */
      + '.recbg-peek{--recbg-accent:#2f6b46;position:fixed;right:0;bottom:28px;z-index:2147483000;display:flex;align-items:center;gap:8px;'
      + 'padding:9px 14px 9px 12px;border:0;border-radius:999px 0 0 999px;background:var(--recbg-accent);color:#fff;'
      + 'font-family:"Public Sans",system-ui,-apple-system,"Segoe UI",sans-serif;font-size:12.5px;font-weight:700;cursor:pointer;'
      + 'box-shadow:-4px 6px 18px rgba(15,23,42,.25);animation:recbg-peek-in .5s cubic-bezier(.2,.9,.3,1.15) both,recbg-peek-pulse 2.6s 1s ease-in-out infinite}'
      + '.recbg-peek[hidden]{display:none}'
      + '.recbg-peek.is-error{--recbg-accent:#a90f21}'
      + '.recbg-peek:hover{padding-right:20px;transition:padding .2s}'
      + '.recbg-peek svg{flex:0 0 auto}'

      /* ---- keyframes ---- */
      + '@keyframes recbg-in{from{opacity:0;transform:translateX(120%) scale(.96)}60%{opacity:1}to{opacity:1;transform:none}}'
      + '@keyframes recbg-out{to{opacity:0;transform:translateX(120%) scale(.96)}}'
      + '@keyframes recbg-spin{to{transform:rotate(360deg)}}'
      + '@keyframes recbg-ring{from{opacity:.65;transform:scale(.85)}to{opacity:0;transform:scale(1.55)}}'
      + '@keyframes recbg-pop{0%{transform:scale(.4);opacity:0}100%{transform:scale(1);opacity:1}}'
      + '@keyframes recbg-shake{0%,100%{transform:translateX(0)}20%{transform:translateX(-5px)}40%{transform:translateX(5px)}60%{transform:translateX(-3px)}80%{transform:translateX(3px)}}'
      + '@keyframes recbg-draw{to{stroke-dashoffset:0}}'
      + '@keyframes recbg-dot{0%,80%,100%{opacity:.25;transform:translateY(0)}40%{opacity:1;transform:translateY(-3px)}}'
      + '@keyframes recbg-rise{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}'
      + '@keyframes recbg-slide{0%{transform:translateX(-110%)}100%{transform:translateX(270%)}}'
      + '@keyframes recbg-countdown{from{transform:scaleX(1)}to{transform:scaleX(0)}}'
      + '@keyframes recbg-peek-in{from{opacity:0;transform:translateX(100%)}to{opacity:1;transform:none}}'
      + '@keyframes recbg-peek-pulse{0%,100%{box-shadow:-4px 6px 18px rgba(15,23,42,.25)}50%{box-shadow:-4px 6px 18px rgba(15,23,42,.25),0 0 0 6px rgba(47,107,70,.18)}}'

      /* ---- small screens + reduced motion ---- */
      + '@media (max-width:520px){.recbg-toast{right:16px;left:16px;bottom:16px;width:auto;max-width:none}}'
      + '@media (prefers-reduced-motion:reduce){'
      + '.recbg-toast,.recbg-toast *,.recbg-toast::before,.recbg-peek,.recbg-peek *{animation-duration:.01ms!important;animation-iteration-count:1!important;animation-delay:0s!important;transition:none!important}'
      + '.recbg-toast.is-running .recbg-bar-fill{animation:none;width:100%;opacity:.5}'
      + '.recbg-check{stroke-dashoffset:0}'
      + '}';
    var style = document.createElement('style');
    style.id = 'recbg-styles';
    style.textContent = css;
    document.head.appendChild(style);
  }

  var ICON_SPIN = '<svg class="recbg-spin" width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
    + '<circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity="0.2" stroke-width="3"/>'
    + '<path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';
  var ICON_DONE = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
    + '<path class="recbg-check" d="M6.5 12.5l3.6 3.6 7.4-8.2" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  var ICON_ERROR = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
    + '<path d="M12 6.5v7M12 17.4v.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"/></svg>';
  var ICON_PEEK_DONE = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
    + '<path d="M6 12.5l4 4 8-9" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  var ICON_PEEK_ERROR = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
    + '<path d="M12 6v8M12 18v.01" stroke="currentColor" stroke-width="2.8" stroke-linecap="round"/></svg>';

  /* ------------------------------------------------------------------ auto-hide timer */

  function clearHideTimer() {
    if (hideTimer) { window.clearTimeout(hideTimer); hideTimer = null; }
  }

  // Starts (or restarts) the countdown after which a finished card slides away on its own.
  function startAutoHide(ms) {
    clearHideTimer();
    hideRemaining = ms;
    hideStart = Date.now();
    hideTimer = window.setTimeout(function () { slideAway(true); }, ms);
  }

  // Hover / focus: freeze the countdown (and the bar) so the person can read or click in peace.
  function pauseAutoHide() {
    if (!hideTimer || paused) { return; }
    paused = true;
    clearHideTimer();
    hideRemaining = Math.max(1500, hideRemaining - (Date.now() - hideStart));
    if (toast) { toast.el.classList.add('is-paused'); }
  }

  function resumeAutoHide() {
    if (!paused) { return; }
    paused = false;
    if (toast) { toast.el.classList.remove('is-paused'); }
    if (currentMode === 'done' || currentMode === 'error') { startAutoHide(hideRemaining); }
  }

  /* ------------------------------------------------------------------ building the card */

  function ensureToast() {
    if (toast) { return toast; }
    injectStyles();
    var el = document.createElement('div');
    el.className = 'recbg-toast';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.hidden = true;
    el.innerHTML = '<span class="recbg-icon"></span>'
      + '<div class="recbg-body">'
      + '<p class="recbg-title"><span class="recbg-title-text"></span>'
      + '<span class="recbg-dots" aria-hidden="true"><i></i><i></i><i></i></span></p>'
      + '<p class="recbg-text"></p>'
      + '<div class="recbg-actions" hidden></div></div>'
      + '<button type="button" class="recbg-x" aria-label="Hide notification" title="Hide">&times;</button>'
      + '<div class="recbg-bar" aria-hidden="true"><span class="recbg-bar-fill"></span></div>';
    document.body.appendChild(el);
    toast = {
      el: el,
      icon: el.querySelector('.recbg-icon'),
      title: el.querySelector('.recbg-title-text'),
      dots: el.querySelector('.recbg-dots'),
      text: el.querySelector('.recbg-text'),
      actions: el.querySelector('.recbg-actions'),
      fill: el.querySelector('.recbg-bar-fill')
    };
    el.querySelector('.recbg-x').addEventListener('click', function () { slideAway(true); });
    // Pause the countdown while the mouse is over the card or something inside it has keyboard focus.
    el.addEventListener('pointerenter', function (e) { if (!e.pointerType || e.pointerType === 'mouse') { pauseAutoHide(); } });
    el.addEventListener('pointerleave', function (e) { if (!e.pointerType || e.pointerType === 'mouse') { resumeAutoHide(); } });
    el.addEventListener('focusin', pauseAutoHide);
    el.addEventListener('focusout', resumeAutoHide);
    return toast;
  }

  function ensurePeek() {
    if (peek) { return peek; }
    injectStyles();
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'recbg-peek';
    b.hidden = true;
    b.addEventListener('click', reopen);
    document.body.appendChild(b);
    peek = b;
    return peek;
  }

  function showPeek() {
    if (!lastView || lastView.mode === 'running') { return; }
    var p = ensurePeek();
    var isError = lastView.mode === 'error';
    p.className = 'recbg-peek' + (isError ? ' is-error' : '');
    p.innerHTML = (isError ? ICON_PEEK_ERROR : ICON_PEEK_DONE)
      + '<span>' + (isError ? 'Matching failed' : 'Matches ready') + '</span>';
    p.setAttribute('aria-label', isError ? 'Show the matching error again' : 'Show the finished matches notification again');
    p.hidden = false;
  }

  function hidePeek() { if (peek) { peek.hidden = true; } }

  function button(label, primary, onClick) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'recbg-btn' + (primary ? ' is-primary' : '');
    b.textContent = label;
    b.addEventListener('click', onClick);
    return b;
  }

  /* ------------------------------------------------------------------ showing / hiding */

  // Draws the card for a given state. Called on every poll, so while the state has not
  // changed (e.g. still "running") it does nothing and the animations are not restarted.
  function render(mode, data) {
    var t = ensureToast();
    data = data || {};
    var wasHidden = t.el.hidden;
    if (mode === currentMode && !wasHidden) { return; }

    currentMode = mode;
    lastView = { mode: mode, data: data };
    hidePeek();
    clearHideTimer();
    if (leaveTimer) { window.clearTimeout(leaveTimer); leaveTimer = null; }
    paused = false;

    t.el.hidden = false;
    t.el.classList.remove('is-leaving', 'is-paused', 'is-running', 'is-done', 'is-error');
    t.el.classList.add('is-' + mode);
    t.actions.innerHTML = '';

    if (mode === 'running') {
      t.icon.innerHTML = ICON_SPIN;
      t.title.textContent = 'Matching in progress';
      t.dots.hidden = false;
      t.text.textContent = 'You can keep working. We\u2019ll let you know when it\u2019s ready.';
      t.actions.hidden = true;
    } else if (mode === 'done') {
      t.icon.innerHTML = ICON_DONE;
      t.title.textContent = 'Matches ready';
      t.dots.hidden = true;
      t.text.textContent = 'Your new recommendations are ready to view.';
      t.actions.appendChild(button('View results', true, viewResults));
      t.actions.appendChild(button('Dismiss', false, dismiss));
      t.actions.hidden = false;
    } else {
      t.icon.innerHTML = ICON_ERROR;
      t.title.textContent = 'Matching didn\u2019t finish';
      t.dots.hidden = true;
      t.text.textContent = data.message || 'Something went wrong. Please try again.';
      t.actions.appendChild(button('Open recommendations', true, function () { if (cfg) { window.location.href = cfg.url; } }));
      t.actions.appendChild(button('Dismiss', false, dismiss));
      t.actions.hidden = false;
    }

    // Replay the entrance animation only when the card was actually off screen.
    if (wasHidden) {
      t.el.classList.remove('is-entering');
      void t.el.offsetWidth;                 // restart the animation
      t.el.classList.add('is-entering');
    }

    // Restart the bottom bar: a moving bar while running, a 10-second countdown when finished.
    t.fill.style.animation = 'none';
    void t.fill.offsetWidth;
    t.fill.style.animation = '';

    if (mode !== 'running') { startAutoHide(AUTO_HIDE_MS); }
  }

  // Slides the card off to the right. With toPeek the result folds into the small side tab
  // (so it can be brought back); without it the card is gone for good.
  function slideAway(toPeek) {
    if (!toast || toast.el.hidden || toast.el.classList.contains('is-leaving')) { return; }
    clearHideTimer();
    paused = false;
    toast.el.classList.remove('is-entering', 'is-paused');
    toast.el.classList.add('is-leaving');
    if (leaveTimer) { window.clearTimeout(leaveTimer); }
    leaveTimer = window.setTimeout(function () {
      leaveTimer = null;
      if (!toast) { return; }
      toast.el.hidden = true;
      toast.el.classList.remove('is-leaving');
      if (toPeek && currentMode !== 'running') {
        showPeek();
      } else {
        currentMode = null;
      }
    }, LEAVE_MS);
  }

  // Brings the card back from the side tab.
  function reopen() {
    if (!lastView) { return; }
    var view = lastView;
    currentMode = null;                      // forces render() to redraw and replay the entrance
    render(view.mode, view.data);
  }

  // Hides everything immediately (nothing is running and there is nothing to show).
  function hide() {
    clearHideTimer();
    if (leaveTimer) { window.clearTimeout(leaveTimer); leaveTimer = null; }
    paused = false;
    if (toast) {
      toast.el.hidden = true;
      toast.el.classList.remove('is-leaving', 'is-entering', 'is-paused');
    }
    hidePeek();
    currentMode = null;
    lastView = null;
  }

  /* ------------------------------------------------------------------ talking to the server */

  function post(op) {
    var body = new URLSearchParams();
    body.set('rec_bg', '1');
    body.set('op', op);
    body.set('csrf_token', cfg.csrf);
    return fetch(cfg.url, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) {
        return r.text().then(function (txt) {
          var json = null;
          try { json = JSON.parse(txt); } catch (e) { /* not JSON */ }
          return { status: r.status, json: json };
        });
      });
  }

  function clearOnServer(keepalive) {
    if (!cfg) { return; }
    var body = new URLSearchParams();
    body.set('rec_bg', '1');
    body.set('op', 'clear');
    body.set('csrf_token', cfg.csrf);
    try {
      fetch(cfg.url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: !!keepalive });
    } catch (e) { /* ignore */ }
  }

  // "Dismiss": slide the card away for good and forget the finished job.
  function dismiss() {
    lastView = null;
    slideAway(false);
    hidePeek();
    clearOnServer(false);
    drop();
    emit('idle');
  }

  function viewResults() {
    if (!cfg) { return; }
    var url = cfg.url + (lastRunId ? ('?history_run=' + encodeURIComponent(lastRunId)) : '');
    clearOnServer(true);
    drop();
    window.location.href = url;
  }

  function schedule(ms) {
    if (timer) { window.clearTimeout(timer); }
    timer = window.setTimeout(tick, ms);
  }

  function stopLoop() {
    if (timer) { window.clearTimeout(timer); timer = null; }
  }

  function failed() {
    fails++;
    if (fails >= MAX_FAILS) {
      stopLoop();
      render('error', { message: 'Lost contact with the server. Open Recommendations to check the result.' });
      emit('error');
      return;
    }
    schedule(RETRY_MS);
  }

  function handle(res) {
    var j = res.json;
    if (res.status === 403) {          // different login / expired session: forget the job quietly
      stopLoop(); hide(); drop(); emit('idle'); return;
    }
    if (!j) { failed(); return; }
    fails = 0;
    if (j.state === 'running') {
      render('running'); emit('running'); schedule(POLL_MS);
    } else if (j.state === 'pending') {
      render('running'); emit('running'); schedule(150);
    } else if (j.state === 'done') {
      stopLoop(); lastRunId = j.run_id || null; render('done'); emit('done');
    } else if (j.state === 'error') {
      stopLoop(); render('error', { message: j.error }); emit('error');
    } else {                            // idle: nothing is running
      stopLoop(); hide(); drop(); emit('idle');
    }
  }

  function tick() {
    timer = null;
    if (!cfg || inFlight) { return; }
    inFlight = true;
    post('poll').then(function (res) { inFlight = false; handle(res); },
                      function () { inFlight = false; failed(); });
  }

  function start(opts) {
    if (!opts || !opts.url || !opts.csrf) { return; }
    cfg = { url: opts.url, csrf: opts.csrf };
    save(cfg);
    fails = 0;
    render('running');
    emit('running');
    post('start').then(function (res) {
      if (!res.json || !res.json.ok) {
        render('error', { message: (res.json && res.json.error) || 'Could not start the analysis.' });
        emit('error');
        return;
      }
      handle(res);
    }, function () {
      render('error', { message: 'Could not reach the server. Please try again.' });
      emit('error');
    });
  }

  function init() {
    cfg = load();
    if (cfg && cfg.url && cfg.csrf) { tick(); }
  }

  window.RecBackground = { start: start };

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();