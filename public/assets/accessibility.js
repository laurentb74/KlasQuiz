/**
 * Accessibilité élève : mode OpenDyslexic (100 % auto-hébergé, persistant localStorage).
 */
(function () {
  'use strict';

  var STORAGE_KEY = 'site_eval_dyslexic_mode';

  function isEnabled() {
    try {
      return window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch (e) {
      return false;
    }
  }

  function setEnabled(enabled) {
    try {
      window.localStorage.setItem(STORAGE_KEY, enabled ? '1' : '0');
    } catch (e) {}
    applyState(enabled);
  }

  function applyState(enabled) {
    document.documentElement.classList.toggle('mode-dyslexic', enabled);
    if (document.body) {
      document.body.classList.toggle('mode-dyslexic', enabled);
    }
    var buttons = document.querySelectorAll('[data-dyslexic-toggle]');
    buttons.forEach(function (btn) {
      btn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
      btn.classList.toggle('is-active', enabled);
    });
  }

  applyState(isEnabled());

  document.addEventListener('DOMContentLoaded', function () {
    applyState(isEnabled());
    document.querySelectorAll('[data-dyslexic-toggle]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        setEnabled(!isEnabled());
      });
    });
  });
})();
