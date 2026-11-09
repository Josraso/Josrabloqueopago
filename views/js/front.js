/**
 * Bloqueo de financiación denegada - respaldo en el navegador
 * Oculta los métodos de pago bloqueados si algún checkout de terceros lo pinta
 * por su cuenta, y muestra el aviso si el tema no llama a displayPaymentTop.
 * @author josra
 */
(function () {
  'use strict';

  var running = false;

  function hide(el) {
    if (el) {
      el.style.display = 'none';
    }
  }

  // Solo dentro del bloque de pagos (.payment-options): nunca se sube más arriba
  function optionWrapper(input) {
    var container = input.closest ? input.closest('.payment-options') : null;
    if (!container) {
      return null;
    }
    var el = input;
    var best = null;
    while (el.parentElement && el.parentElement !== container) {
      var parent = el.parentElement;
      if (parent.querySelectorAll('input[name="payment-option"], input[data-module-name]').length > 1) {
        break;
      }
      best = parent;
      el = parent;
    }
    return best;
  }

  function run() {
    if (running || typeof josrabp === 'undefined' || !josrabp || !josrabp.modules || !josrabp.modules.length) {
      return;
    }
    running = true;

    try {
      var i;
      var m;

      for (m = 0; m < josrabp.modules.length; m++) {
        var selector = 'input[data-module-name="' + String(josrabp.modules[m]).replace(/"/g, '') + '"]';
        var inputs = document.querySelectorAll(selector);

        for (i = 0; i < inputs.length; i++) {
          var input = inputs[i];
          if (input.checked) {
            input.checked = false;
          }
          input.disabled = true;

          if (input.id) {
            hide(document.getElementById(input.id + '-container'));
            hide(document.getElementById(input.id + '-additional-information'));
            hide(document.getElementById('pay-with-' + input.id + '-form'));
          }

          // Caja completa de la opción, con cualquier checkout: el antepasado más alto
          // que solo contiene este método de pago
          hide(optionWrapper(input));
        }
      }

      if (!document.getElementById('josrabp-notice')) {
        var anchor = document.querySelector('.payment-options') || document.getElementById('HOOK_PAYMENT');
        if (anchor && anchor.parentNode) {
          var notice = document.createElement('div');
          notice.id = 'josrabp-notice';
          notice.className = 'alert alert-warning';
          notice.setAttribute('role', 'alert');
          notice.textContent = josrabp.message || '';
          anchor.parentNode.insertBefore(notice, anchor);
        }
      }
    } finally {
      running = false;
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }

  // Checkouts que recargan los pagos por AJAX
  if (typeof MutationObserver !== 'undefined') {
    var timer = null;
    var observer = new MutationObserver(function () {
      if (timer) {
        clearTimeout(timer);
      }
      timer = setTimeout(run, 150);
    });
    var start = function () {
      if (document.body) {
        observer.observe(document.body, { childList: true, subtree: true });
      }
    };
    if (document.body) {
      start();
    } else {
      document.addEventListener('DOMContentLoaded', start);
    }
  }
})();
