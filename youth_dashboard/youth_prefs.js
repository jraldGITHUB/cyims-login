/*
  youth_prefs.js -- remembers a youth's display preference (text size) ON THIS
  DEVICE ONLY (browser localStorage). Nothing is sent to the server.

  Include it near the top of any youth page that should respect the setting:
    <script src=".../youth_dashboard/youth_prefs.js"></script>

  It sets the page's root font size, and the dashboard styles are written in rem
  units, so the whole page scales with it. Exposes window.ydPrefs.get() / .set()
  for the Settings page.
*/
(function () {
  var KEY = 'yd_text_size';
  var SIZES = { normal: '100%', large: '112.5%', xlarge: '125%' };

  function read() {
    try {
      var saved = window.localStorage.getItem(KEY);
      return SIZES[saved] ? saved : 'normal';
    } catch (e) {
      return 'normal'; // storage blocked (private mode etc.) -> just use the default
    }
  }

  function apply(size) {
    document.documentElement.style.fontSize = SIZES[size] || SIZES.normal;
  }

  apply(read());

  window.ydPrefs = {
    get: read,
    set: function (size) {
      if (!SIZES[size]) { size = 'normal'; }
      try { window.localStorage.setItem(KEY, size); } catch (e) { /* ignore */ }
      apply(size);
    }
  };
})();
