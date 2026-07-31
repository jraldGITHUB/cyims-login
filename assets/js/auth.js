(function () {
  'use strict';

  var form = document.getElementById('login-form');
  var password = document.getElementById('password');
  var toggle = document.getElementById('toggle-password');
  var submitBtn = document.getElementById('submit-btn');

  if (toggle && password) {
    toggle.addEventListener('click', function () {
      var isHidden = password.getAttribute('type') === 'password';
      password.setAttribute('type', isHidden ? 'text' : 'password');
      toggle.setAttribute('aria-pressed', String(isHidden));
      toggle.textContent = isHidden ? 'Hide' : 'Show';
    });
  }

  if (form && submitBtn) {
    form.addEventListener('submit', function () {
      // Native HTML5 validation (required/type=email) already ran by the
      // time 'submit' fires, so if we're here the fields are well-formed.
      submitBtn.disabled = true;
      submitBtn.textContent = 'Signing in…';
      form.classList.add('is-submitting');
    });
  }
})();
