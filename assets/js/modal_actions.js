// Opens and closes the Add / Edit / Import modals WITHOUT reloading the page.
//
//  - Any link with data-modal-open="<backdrop id>" opens that modal blank.
//    Optional: data-modal-title / data-modal-submit change the heading and
//    submit-button text (e.g. "Add youth record" / "Add youth").
//  - The X button and the Cancel link close the modal.
//  - The links keep their normal href, so they still work with JavaScript off,
//    or with Ctrl/Cmd+click (open in a new tab).
//  - "Edit" links are not touched: they still load the page, because the form
//    needs that record's data from the server.
//
// Page scripts can listen for the 'modal:opened' event (fires on the backdrop).
(function () {
  function resetForms(backdrop) {
    backdrop.querySelectorAll('form').forEach(function (form) {
      form.querySelectorAll('input, textarea, select').forEach(function (el) {
        var type = (el.type || '').toLowerCase();

        if (type === 'hidden') {
          // Keep csrf_token. Clear the ids / pin so this becomes a NEW record.
          if (el.name === 'record_id' || el.name === 'program_id' ||
              el.name === 'latitude' || el.name === 'longitude') { el.value = ''; }
          if (el.name === 'confirm_duplicate') { el.remove(); }
          return;
        }
        if (type === 'file') { el.value = ''; return; }
        if (type === 'checkbox' || type === 'radio') { el.checked = false; return; }

        if (el.tagName === 'SELECT') {
          var pick = -1;
          for (var i = 0; i < el.options.length; i++) {
            if (el.options[i].value === '') { pick = i; break; }
          }
          if (pick === -1) {
            for (var j = 0; j < el.options.length; j++) {
              if (el.options[j].value === 'Not set') { pick = j; break; }
            }
          }
          el.selectedIndex = pick === -1 ? 0 : pick;
          // Lets page scripts (status -> date rules, map row...) react.
          el.dispatchEvent(new Event('change', { bubbles: true }));
          return;
        }
        el.value = '';
      });
    });
    backdrop.querySelectorAll('.yr-modal-error').forEach(function (n) { n.remove(); });
  }

  // The address bar without ?add= / ?edit= / ?import=. Built from the CURRENT
  // address (not the close link's href), so filters changed by live search or
  // the dropdowns are kept instead of snapping back to the filters the page
  // had when it first loaded.
  function currentUrlWithoutModalParams() {
    var url = new URL(window.location.href);
    ['add', 'edit', 'import'].forEach(function (k) { url.searchParams.delete(k); });
    return url.pathname + url.search;
  }

  document.addEventListener('click', function (e) {
    if (!e.target || !e.target.closest) { return; }

    // ---- open ----
    var opener = e.target.closest('[data-modal-open]');
    if (opener) {
      if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) { return; }
      var backdrop = document.getElementById(opener.getAttribute('data-modal-open'));
      if (!backdrop) { return; }
      e.preventDefault();

      resetForms(backdrop);

      var title = opener.getAttribute('data-modal-title');
      if (title) {
        var h = backdrop.querySelector('.yr-modal-head h2');
        if (h) { h.textContent = title; }
      }
      var submitText = opener.getAttribute('data-modal-submit');
      if (submitText) {
        var sb = backdrop.querySelector('.yr-modal-actions button[type="submit"]');
        if (sb) { sb.textContent = submitText; }
      }

      backdrop.classList.add('is-open');
      backdrop.dispatchEvent(new CustomEvent('modal:opened', { bubbles: true }));

      var first = backdrop.querySelector('input:not([type="hidden"]):not([type="file"])');
      if (first && first.focus) { first.focus(); }
      return;
    }

    // ---- close (X button or Cancel link) ----
    var closer = e.target.closest('.yr-modal-close, .yr-modal-actions a.yr-btn-outline');
    if (closer) {
      var box = closer.closest('.yr-modal-backdrop');
      if (!box) { return; }
      e.preventDefault();
      box.classList.remove('is-open');
      // Drop ?add= / ?edit= / ?import= from the address bar so a later
      // refresh doesn't reopen the modal, but keep the current filters.
      if (window.history && history.replaceState) {
        history.replaceState(null, '', currentUrlWithoutModalParams());
      }
      box.dispatchEvent(new CustomEvent('modal:closed', { bubbles: true }));
    }
  });
})();