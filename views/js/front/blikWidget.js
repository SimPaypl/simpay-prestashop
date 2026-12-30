(function () {
  function getCleanCode(value) {
    return (value || '').replace(/[^0-9]/g, '').slice(0, 6);
  }

  function formatCode(value) {
    var clean = getCleanCode(value);
    return clean.length > 3 ? clean.slice(0, 3) + ' ' + clean.slice(3) : clean;
  }

  // Survives payment block re-renders (TheCheckout reloads it via AJAX)
  var state = {
    oneclickAvailable: false,
    aliases: [], // active aliases (saved banking apps) in BLIK order: [{uuid, app_label}]
    selectedAlias: '',
    preferCode: false,
    busy: false,
    // Set once the order exists (also after a rejected code). From then on PrestaShop drops that cart
    // from the cookie (Cart::orderExists), so retries must keep using it and skip TheCheckout's own steps
    orderCartId: '',
  };

  function getCartId(form) {
    return state.orderCartId || form.querySelector('input[name="cart_id"]').value || '';
  }

  function rememberOrderCart(form, json) {
    if (json && json.data && json.data.order_id) {
      state.orderCartId = getCartId(form);
    }
  }

  function isTheCheckout() {
    return !!document.getElementById('tc-payment-confirmation') || typeof window.tc_confirmOrderValidations !== 'undefined';
  }

  function getMainSubmitButtons() {
    return document.querySelectorAll(isTheCheckout() ? '#confirm_order' : '#payment-confirmation button');
  }

  function getMsg(form, key, fallback) {
    return form.getAttribute(key) || fallback;
  }

  // kind: 'info' (default), 'error' or 'success'
  function setMessage(form, message, kind) {
    var el = form.querySelector('[data-simpay-blik-message]');
    if (!el) return;
    el.textContent = message || '';
    el.classList.toggle('d-none', !message);

    var hint = form.querySelector('[data-simpay-blik-hint]');
    if (hint) hint.setAttribute('data-state', message ? (kind || 'info') : 'info');

    if (message && (kind === 'error' || kind === 'success')) revealStatus(form);
  }

  // Brings the payment status into view - on mobile (and in TheCheckout, where the confirm button sits
  // far below the widget) the customer would not see it otherwise. Focus goes to the message, never
  // to the BLIK code field: BLIK guidelines forbid activating it automatically (it opens the keyboard)
  function revealStatus(form) {
    // Next frame: callers often switch the visible section right after setting the message
    window.requestAnimationFrame(function () {
      var hint = form.querySelector('[data-simpay-blik-hint]');
      if (!hint || !hint.isConnected) return;

      var rect = hint.getBoundingClientRect();
      var viewport = window.innerHeight || document.documentElement.clientHeight;
      if (rect.top < 0 || rect.bottom > viewport) {
        var target = form.querySelector('.simpay-blik-widget') || hint;
        target.scrollIntoView({ behavior: 'smooth', block: target === hint ? 'center' : 'start' });
      }

      hint.setAttribute('tabindex', '-1');
      try {
        hint.focus({ preventScroll: true });
      } catch (e) {
        hint.focus();
      }
    });
  }

  // After an error the BLIK code field is cleared, so a new code can be entered right away
  function clearCode(form) {
    var input = form.querySelector('[data-simpay-blik-code]');
    if (input) input.value = '';
  }

  function setLoading(form, isLoading) {
    var loader = form.querySelector('[data-simpay-blik-loader]');
    if (loader) loader.style.display = isLoading ? 'inline-flex' : 'none';
    state.busy = !!isLoading;
    Array.prototype.forEach.call(getMainSubmitButtons(), function (btn) {
      btn.disabled = !!isLoading;
      if (isTheCheckout()) btn.classList.toggle('confirm-loading', !!isLoading);
      else if (!isLoading) btn.classList.remove('confirm-loading');
    });

    form.querySelectorAll('[data-simpay-modes] input[type="radio"]').forEach(function (el) {
      el.disabled = !!isLoading;
    });
    var changeLink = form.querySelector('[data-simpay-alias-change]');
    if (changeLink) {
      changeLink.style.pointerEvents = isLoading ? 'none' : '';
      changeLink.style.opacity = isLoading ? '0.5' : '';
    }

    if (isLoading) {
      setMessage(form, getMsg(form, 'data-simpay-msg-loading', 'Processing your data, please wait...'));
    }
  }

  function areTermsAccepted() {
    var checkboxes = document.querySelectorAll('#conditions-to-approve input[type="checkbox"]');
    if (!checkboxes.length) return true;
    return Array.prototype.every.call(checkboxes, function (cb) { return cb.checked; });
  }

  function getSelectedAdditionalInfo() {
    var selected = document.querySelector('input[name="payment-option"]:checked');
    if (!selected) return null;
    return document.querySelector('#' + selected.id + '-additional-information');
  }

  function getBlikFormFromSelected() {
    var info = getSelectedAdditionalInfo();
    if (!info) return null;
    var wrapper = info.querySelector('[data-payment-type="blik"]');
    if (!wrapper) return null;
    return wrapper.querySelector('[data-simpay-blik-form]');
  }

  // ==================== OneClick ====================

  function isOneClickEnabled(form) {
    return form.getAttribute('data-simpay-oneclick-enabled') === '1';
  }

  function isOneClickVisible(form) {
    var section = form.querySelector('[data-simpay-oneclick-section]');
    return !!section && section.style.display !== 'none';
  }

  function getSelectedAlias() {
    for (var i = 0; i < state.aliases.length; i++) {
      if (state.aliases[i].uuid === state.selectedAlias) return state.aliases[i];
    }
    return null;
  }

  // "BLIK without code" shows the selected banking app label; with several apps "Change" lists all of them
  function renderAliases(form) {
    var alias = getSelectedAlias();
    var appLabel = alias ? alias.app_label : '';

    var labelEl = form.querySelector('[data-simpay-app-label]');
    if (labelEl) labelEl.textContent = appLabel;

    var info = form.querySelector('[data-simpay-oneclick-info]');
    if (info) {
      info.textContent = appLabel
        ? getMsg(form, 'data-simpay-msg-oneclick-info', '').replace('%app_label%', appLabel)
        : getMsg(form, 'data-simpay-msg-oneclick-info-nolabel', '');
    }

    var changeLink = form.querySelector('[data-simpay-alias-change]');
    if (changeLink) changeLink.style.display = state.aliases.length > 1 ? '' : 'none';

    var list = form.querySelector('[data-simpay-alias-list]');
    if (!list) return;
    if (state.aliases.length <= 1) list.style.display = 'none';

    list.textContent = '';
    state.aliases.forEach(function (item, index) {
      var row = document.createElement('label');
      row.className = 'simpay-blik-aliases__item';

      var radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'simpay_blik_alias';
      radio.value = item.uuid;
      radio.checked = item.uuid === state.selectedAlias;
      radio.setAttribute('data-simpay-alias-radio', '');

      var text = document.createElement('span');
      text.textContent = item.app_label || ('BLIK ' + (index + 1));

      row.appendChild(radio);
      row.appendChild(text);
      list.appendChild(row);
    });
  }

  function showSection(form, section) {
    var modes = form.querySelector('[data-simpay-modes]');
    var oneclickSection = form.querySelector('[data-simpay-oneclick-section]');
    var codeSection = form.querySelector('[data-simpay-code-section]');
    var oneclickRadio = form.querySelector('[data-simpay-mode-oneclick]');
    var codeRadio = form.querySelector('[data-simpay-mode-code]');

    if (section === 'oneclick' && !state.oneclickAvailable) section = 'code';
    if (modes) modes.style.display = state.oneclickAvailable ? '' : 'none';

    if (section === 'oneclick') {
      if (oneclickRadio) oneclickRadio.checked = true;
      renderAliases(form);
      if (oneclickSection) oneclickSection.style.display = '';
      if (codeSection) codeSection.style.display = 'none';
      setMessage(form, '');
    } else {
      if (codeRadio) codeRadio.checked = true;
      if (oneclickSection) oneclickSection.style.display = 'none';
      if (codeSection) codeSection.style.display = '';
    }

    var bankModal = form.querySelector('[data-simpay-bank-modal]');
    if (bankModal) bankModal.style.display = 'none';
  }

  function checkOneClickAvailability(form) {
    if (!isOneClickEnabled(form)) return;

    var data = new URLSearchParams();
    data.set('action', 'check_oneclick');
    data.set('token', form.querySelector('input[name="token"]').value || '');

    fetch(form.action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: data.toString(),
      credentials: 'same-origin',
    })
        .then(function (res) { return res.json().catch(function () { return null; }); })
        .then(function (json) {
          var aliases = (json && json.success && json.data && Array.isArray(json.data.aliases)) ? json.data.aliases : [];
          state.aliases = aliases.filter(function (a) { return a && a.uuid; });
          state.oneclickAvailable = state.aliases.length > 0;
          // The first alias from BLIK is selected by default; keep the customer's choice if it is still active
          if (!getSelectedAlias()) {
            state.selectedAlias = state.oneclickAvailable ? state.aliases[0].uuid : '';
          }
          if (state.busy) return;
          showSection(form, state.oneclickAvailable && !state.preferCode ? 'oneclick' : 'code');
        })
        .catch(function () { /* silently ignore */ });
  }

  function submitOneClick(form) {
    if (!areTermsAccepted()) {
      setMessage(form, getMsg(form, 'data-simpay-msg-terms', 'Please accept the terms before continuing.'), 'error');
      return;
    }

    setMessage(form, '');
    setLoading(form, true);

    var data = new URLSearchParams();
    data.set('action', 'oneclick');
    data.set('token', form.querySelector('input[name="token"]').value || '');
    data.set('cart_id', getCartId(form));
    data.set('alias_uuid', state.selectedAlias || '');

    // After a failed payment without code the customer repeats it with a BLIK code
    function failWithCode(message) {
      setLoading(form, false);
      state.preferCode = true;
      showSection(form, 'code');
      clearCode(form);
      setMessage(form, message || getMsg(form, 'data-simpay-msg-failed', 'BLIK payment failed. Try again.'), 'error');
    }

    fetch(form.action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: data.toString(),
      credentials: 'same-origin',
    })
        .then(function (res) { return res.json().catch(function () { return null; }); })
        .then(function (json) {
          if (json && json.success) {
            rememberOrderCart(form, json);
            toggleOtherPayments(true);
            // The order has already been paid
            if (json.data && json.data.redirect_url) {
              window.location.href = json.data.redirect_url;
              return;
            }
            setMessage(form, getMsg(form, 'data-simpay-msg-oneclick-wait', 'Confirm the payment in your banking app.'));
            pollStatus(form, json.data.transaction_id);
            return;
          }

          rememberOrderCart(form, json);
          if (state.orderCartId) toggleOtherPayments(true);
          failWithCode(json && json.message);
        })
        .catch(function () {
          failWithCode();
        });
  }

  // ==================== Polling ====================

  function pollStatus(form, transactionId) {
    var interval = 1000;
    var timeout = 60000;
    var started = Date.now();
    var timer = null;

    function tick() {
      var data = new URLSearchParams();
      data.set('action', 'status');
      data.set('token', form.querySelector('input[name="token"]').value || '');
      data.set('cart_id', getCartId(form));
      data.set('transaction_id', transactionId);

      fetch(form.action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: data.toString(),
        credentials: 'same-origin',
      })
          .then(function (res) { return res.json().catch(function () { return null; }); })
          .then(function (json) {
            if (!json || !json.success || !json.data) {
              return;
            }

            if (json.data.status === 'paid') {
              setMessage(form, getMsg(form, 'data-simpay-msg-success', 'Payment confirmed. Redirecting to order confirmation…'), 'success');
              if (json.data.order_confirm_url) {
                window.location.href = json.data.order_confirm_url;
              }
              clearInterval(timer);
              return;
            }

            if (json.data.status === 'rejected') {
              setLoading(form, false);
              clearCode(form);
              setMessage(form, getMsg(form, 'data-simpay-msg-rejected', 'Payment rejected. Please enter a new BLIK code.'), 'error');
              state.preferCode = true;
              showSection(form, 'code');
              clearInterval(timer);
              return;
            }

            if (json.data.status === 'expired') {
              setLoading(form, false);
              clearCode(form);
              setMessage(form, getMsg(form, 'data-simpay-msg-expired', 'BLIK code expired. Please enter a new code.'), 'error');
              state.preferCode = true;
              showSection(form, 'code');
              clearInterval(timer);
              return;
            }
          });

      if (Date.now() - started > timeout) {
        setLoading(form, false);
        clearCode(form);
        setMessage(form, getMsg(form, 'data-simpay-msg-expired', 'BLIK code expired. Please enter a new code.'), 'error');
        state.preferCode = true;
        showSection(form, 'code');
        clearInterval(timer);
      }
    }

    setLoading(form, true);
    setMessage(form, getMsg(form, 'data-simpay-msg-wait', 'Waiting for confirmation in your banking app…'));
    revealStatus(form);

    timer = setInterval(tick, interval);
    tick();
  }

  // ==================== Standard BLIK ====================

  function toggleOtherPayments(disabled) {
    document.querySelectorAll('input[name="payment-option"]').forEach(function (el) {
      if (!el.checked) {
        el.disabled = !!disabled;
      }
    });
  }

  function validateCode(form) {
    var codeInput = form.querySelector('[data-simpay-blik-code]');
    if (!codeInput) return false;

    var clean = getCleanCode(codeInput.value);
    var error = null;
    if (!clean) {
      error = getMsg(form, 'data-simpay-msg-empty', 'Enter the BLIK code');
    } else if (!/^\d{6}$/.test(clean)) {
      error = getMsg(form, 'data-simpay-msg-invalid', 'Invalid BLIK code');
    }

    if (error) {
      setMessage(form, error, 'error');
      codeInput.focus();
      return false;
    }
    return true;
  }

  function submitBlik(form) {
    var codeInput = form.querySelector('[data-simpay-blik-code]');
    if (!codeInput) return;

    if (!areTermsAccepted()) {
      setMessage(form, getMsg(form, 'data-simpay-msg-terms', 'Please accept the terms before continuing.'), 'error');
      return;
    }

    if (!validateCode(form)) {
      return;
    }
    var clean = getCleanCode(codeInput.value);

    setMessage(form, '');
    setLoading(form, true);

    var data = new URLSearchParams(new FormData(form));
    data.set('blik_code', clean);
    data.set('cart_id', getCartId(form));

    var keepLoading = false;

    fetch(form.action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: data.toString(),
      credentials: 'same-origin',
    })
        .then(function (res) { return res.json().catch(function () { return null; }); })
        .then(function (json) {
          toggleOtherPayments(true);
          rememberOrderCart(form, json);
          if (json && json.success) {
            if (json.data && json.data.confirm_required && json.data.transaction_id) {
              keepLoading = true;
              pollStatus(form, json.data.transaction_id);
              return;
            }
            if (json.data && json.data.redirect_url) {
              window.location.href = json.data.redirect_url;
              return;
            }
          }
          clearCode(form);
          setMessage(form, (json && json.message) ? json.message : getMsg(form, 'data-simpay-msg-failed', 'BLIK payment failed. Try again.'), 'error');
        })
        .catch(function () {
          clearCode(form);
          setMessage(form, getMsg(form, 'data-simpay-msg-failed', 'BLIK payment failed. Try again.'), 'error');
        })
        .finally(function () {
          if (!keepLoading) {
            setLoading(form, false);
          }
        });
  }

  // ==================== UI: Move buttons ====================

  var originalButtonParent = null;
  var originalButtonNext = null;
  var originalTermsParent = null;
  var originalTermsNext = null;

  function moveMainButtonIntoWidget(form) {
    var slot = form.querySelector('[data-simpay-main-button-slot]');
    var btnWrap = document.querySelector('#payment-confirmation');
    if (!slot || !btnWrap) return;

    if (!originalButtonParent) {
      originalButtonParent = btnWrap.parentNode;
      originalButtonNext = btnWrap.nextSibling;
    }

    slot.appendChild(btnWrap);
  }

  function restoreMainButton() {
    var btnWrap = document.querySelector('#payment-confirmation');
    if (!btnWrap || !originalButtonParent) return;

    if (originalButtonNext) {
      originalButtonParent.insertBefore(btnWrap, originalButtonNext);
    } else {
      originalButtonParent.appendChild(btnWrap);
    }
  }

  function moveTermsIntoWidget(form) {
    var slot = form.querySelector('[data-simpay-terms-slot]');
    var terms = document.querySelector('#conditions-to-approve');
    if (!slot || !terms) return;
    if (!originalTermsParent) {
      originalTermsParent = terms.parentNode;
      originalTermsNext = terms.nextSibling;
    }

    slot.appendChild(terms);
  }

  function restoreTerms() {
    var terms = document.querySelector('#conditions-to-approve');
    if (!terms || !originalTermsParent) return;

    if (originalTermsNext) {
      originalTermsParent.insertBefore(terms, originalTermsNext);
    } else {
      originalTermsParent.appendChild(terms);
    }
  }

  function onPaymentOptionChange() {
    var form = getBlikFormFromSelected();
    if (form && isTheCheckout()) {
      // TheCheckout manages its own button and terms
      if (!state.busy) {
        showSection(form, state.oneclickAvailable && !state.preferCode ? 'oneclick' : 'code');
      }
      checkOneClickAvailability(form);
    } else if (form) {
      moveMainButtonIntoWidget(form);
      moveTermsIntoWidget(form);
      checkOneClickAvailability(form);
    } else {
      restoreMainButton();
      restoreTerms();
    }
  }

  // ==================== Event bindings ====================

  function bindOneClickEvents(form) {
    if (form.dataset.simpayOneClickBound === '1') return;
    form.dataset.simpayOneClickBound = '1';

    form.addEventListener('change', function (e) {
      var target = e.target;
      if (!target || state.busy) return;

      if (target.matches('[data-simpay-mode-oneclick]')) {
        state.preferCode = false;
        showSection(form, 'oneclick');
      } else if (target.matches('[data-simpay-mode-code]')) {
        state.preferCode = true;
        showSection(form, 'code');
        setMessage(form, getMsg(form, 'data-simpay-msg-hint', ''));
      } else if (target.matches('[data-simpay-alias-radio]')) {
        state.selectedAlias = target.value;
        renderAliases(form);
        var list = form.querySelector('[data-simpay-alias-list]');
        if (list) list.style.display = 'none';
      }
    });

    var changeLink = form.querySelector('[data-simpay-alias-change]');
    if (changeLink) {
      changeLink.addEventListener('click', function (e) {
        e.preventDefault();
        if (state.busy) return;
        var list = form.querySelector('[data-simpay-alias-list]');
        if (list) list.style.display = list.style.display === 'none' ? '' : 'none';
      });
    }
  }

  function triggerMainButton() {
    var btn = getMainSubmitButtons()[0];
    if (btn && !btn.disabled) btn.click();
  }

  // Enter in the code field must not submit the widget form natively
  function bindWidgetFormSubmit(form) {
    if (form.dataset.simpaySubmitBound === '1') return;
    form.dataset.simpaySubmitBound = '1';

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      triggerMainButton();
    });
  }

  // ==================== TheCheckout integration ====================

  var theCheckoutBound = false;

  function bindTheCheckout() {
    if (theCheckoutBound || !isTheCheckout()) return;
    theCheckoutBound = true;

    // TheCheckout re-enables its confirm button 3 s after the click (paymentLoaderMaxTime),
    // while BLIK still waits for the payment status - keep it locked until the payment ends
    new MutationObserver(function () {
      if (!state.busy) return;
      Array.prototype.forEach.call(getMainSubmitButtons(), function (btn) {
        if (!btn.disabled) btn.disabled = true;
        if (!btn.classList.contains('confirm-loading')) btn.classList.add('confirm-loading');
      });
    }).observe(document.body, { attributes: true, attributeFilter: ['disabled', 'class'], subtree: true });

    // Second line of defence: ignore confirm clicks while a BLIK payment is in progress
    document.addEventListener('click', function (e) {
      if (state.busy && e.target && e.target.closest('#confirm_order') && getBlikFormFromSelected()) {
        e.preventDefault();
        e.stopImmediatePropagation();
      }
    }, true);

    // Blocks order confirmation when BLIK code is missing or invalid
    if (typeof window.tc_confirmOrderValidations !== 'undefined') {
      window.tc_confirmOrderValidations['simpay_blik'] = function () {
        var form = getBlikFormFromSelected();
        if (!form) return true;
        if (state.busy) return false;
        if (isOneClickVisible(form)) return true;
        if (validateCode(form)) return true;

        // TheCheckout scrolls to its global error - bring the widget back into view
        setTimeout(function () {
          var input = form.querySelector('[data-simpay-blik-code]');
          (input || form).scrollIntoView({ behavior: 'smooth', block: 'center' });
          if (input) input.focus({ preventScroll: true });
        }, 50);
        return false;
      };
    }

    // Retry after a failed payment: the order already exists, so TheCheckout's account/address AJAX
    // would run on the new empty cart and fail - send the payment straight away instead
    document.addEventListener('click', function (e) {
      if (!state.orderCartId || !e.target || !e.target.closest('#confirm_order')) return;
      var form = getBlikFormFromSelected();
      if (!form) return;

      e.preventDefault();
      e.stopImmediatePropagation();
      if (state.busy) return;

      if (isOneClickVisible(form)) {
        submitOneClick(form);
      } else if (validateCode(form)) {
        submitBlik(form);
      }
    }, true);

    // payment.confirm() submits the option form via jQuery - run BLIK over AJAX instead
    if (window.jQuery) {
      window.jQuery(document).on('submit', '[id^="pay-with-"][id$="-form"] form', function (e) {
        var form = getBlikFormFromSelected();
        if (!form) return;

        e.preventDefault();
        e.stopImmediatePropagation();
        if (state.busy) return;

        if (isOneClickVisible(form)) {
          submitOneClick(form);
        } else {
          submitBlik(form);
        }
      });
    }
  }

  function bindMainButton() {
    if (isTheCheckout()) return;

    var confirmation = document.querySelector('#payment-confirmation');
    if (!confirmation) return;

    if (confirmation.dataset.simpayBlikBound === '1') return;
    confirmation.dataset.simpayBlikBound = '1';

    confirmation.addEventListener('click', function (e) {
      var form = getBlikFormFromSelected();
      if (!form) return;

      if (isOneClickVisible(form)) {
        e.preventDefault();
        e.stopPropagation();
        submitOneClick(form);
        return;
      }

      e.preventDefault();
      e.stopPropagation();
      submitBlik(form);
    }, true);
  }

  function initBlik() {
    bindTheCheckout();
    bindMainButton();

    document.querySelectorAll('[data-simpay-blik-form]').forEach(function (form) {
      bindOneClickEvents(form);
      bindWidgetFormSubmit(form);
    });

    document.querySelectorAll('input[name="payment-option"]').forEach(function (el) {
      if (!el.dataset.simpayBlikBound) {
        el.dataset.simpayBlikBound = '1';
        el.addEventListener('change', onPaymentOptionChange);
      }
    });

    onPaymentOptionChange();
  }

  document.addEventListener('input', function (e) {
    if (!e.target || !e.target.matches('[data-simpay-blik-code]')) return;
    e.target.value = formatCode(e.target.value);
  });

  document.addEventListener('DOMContentLoaded', function () {
    initBlik();

    if (typeof prestashop !== 'undefined' && prestashop.on) {
      prestashop.on('updatedCheckout', function () {
        initBlik();
      });
      // TheCheckout re-renders the payment block via AJAX
      prestashop.on('thecheckout_updatePaymentBlock', function () {
        initBlik();
      });
    }
  });
})();