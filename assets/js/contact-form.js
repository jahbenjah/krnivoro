/**
 * contact-form.js
 * Envío AJAX de los formularios que apuntan a /forms/contacto.php.
 *  - Pide un token firmado anti-bot al servidor y lo coloca en "form_token".
 *  - Renueva el token si la página lleva mucho tiempo abierta y tras cada envío
 *    exitoso (cada token es de un solo uso).
 *  - Muestra los mensajes .loading / .error-message / .sent-message del template.
 */
(function () {
  'use strict';

  var ENDPOINT = '/forms/contacto.php';
  var TOKEN_MAX_AGE = 90 * 60 * 1000; // el servidor acepta hasta 2 h

  function isContactForm(form) {
    var action = form.getAttribute('action') || '';
    return action === ENDPOINT || action.slice(-ENDPOINT.length) === ENDPOINT;
  }

  function refreshToken(form) {
    var field = form.querySelector('input[name="form_token"]');
    if (!field) {
      field = document.createElement('input');
      field.type = 'hidden';
      field.name = 'form_token';
      form.appendChild(field);
    }
    return fetch(ENDPOINT + '?action=token', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d && d.token) {
          field.value = d.token;
          form.dataset.tokenAt = String(Date.now());
        }
      })
      .catch(function () { /* se reintenta al enviar */ });
  }

  function show(el, visible, text) {
    if (!el) return;
    if (typeof text === 'string') el.textContent = text;
    el.classList.toggle('d-block', visible);
  }

  function init(form) {
    var loading = form.querySelector('.loading');
    var error = form.querySelector('.error-message');
    var sent = form.querySelector('.sent-message');
    var button = form.querySelector('[type="submit"]');
    var busy = false;

    refreshToken(form);

    form.addEventListener('focusin', function () {
      if (Date.now() - Number(form.dataset.tokenAt || 0) > TOKEN_MAX_AGE) refreshToken(form);
    });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (busy) return;
      busy = true;

      show(loading, true);
      show(error, false, '');
      show(sent, false);
      if (button) button.disabled = true;

      var tokenField = form.querySelector('input[name="form_token"]');
      var renewToken = false;
      var ready = tokenField && tokenField.value ? Promise.resolve() : refreshToken(form);

      ready
        .then(function () {
          return fetch(ENDPOINT, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
          });
        })
        .then(function (response) {
          return response.text().then(function (text) {
            text = (text || '').trim();
            if (response.ok && text === 'OK') {
              renewToken = true; // el token ya se usó
              show(sent, true);
              form.reset();
            } else {
              // 400 = token expirado o inválido: pedir uno nuevo.
              // En errores de validación (422) se conserva el mismo token.
              renewToken = response.status === 400;
              throw new Error(text || 'No fue posible enviar el formulario.');
            }
          });
        })
        .catch(function (err) {
          show(error, true, err && err.message ? err.message : 'No fue posible enviar el formulario.');
        })
        .then(function () {
          show(loading, false);
          if (button) button.disabled = false;
          busy = false;
          if (renewToken) refreshToken(form);
        });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    var forms = document.querySelectorAll('form');
    for (var i = 0; i < forms.length; i++) {
      if (isContactForm(forms[i])) init(forms[i]);
    }
  });
})();
