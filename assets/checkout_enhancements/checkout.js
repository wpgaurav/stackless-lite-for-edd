/* Stackless for EDD: consent checkboxes on the checkout (shortcode and EDD Checkout block). */
(function () {
    'use strict';
    var labels = window.stacklessEddCheckoutEnhancements || {};

    // EDD redraws the purchase form when the payment method changes (and after some AJAX updates).
    // Remember ticked consents so a redraw never silently clears them.
    var ticked = {};
    function restore() {
        document.querySelectorAll('[data-stackless-consent]').forEach(function (input) {
            if (Object.prototype.hasOwnProperty.call(ticked, input.name)) {
                input.checked = ticked[input.name];
            }
        });
    }
    function clearError(row) {
        if (!row) {
            return;
        }
        row.classList.remove('has-error');
        var input = row.querySelector('input');
        if (input) {
            input.removeAttribute('aria-invalid');
            input.removeAttribute('aria-describedby');
        }
        var error = row.querySelector('.stackless-consent-error');
        if (error) {
            error.remove();
        }
    }
    document.addEventListener('change', function (event) {
        var input = event.target;
        if (input && input.matches && input.matches('[data-stackless-consent]')) {
            ticked[input.name] = input.checked;
            if (input.checked) {
                clearError(input.closest('.stackless-consent'));
            }
        }
    });

    // Point at the box that is missing before the round trip; the server still refuses the order without it.
    document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('#edd-purchase-button, #edd_purchase_form [type="submit"]') : null;
        if (!button) {
            return;
        }
        var form = button.form || document.getElementById('edd_purchase_form');
        if (!form) {
            return;
        }
        var missing = [];
        form.querySelectorAll('[data-stackless-consent][data-required]').forEach(function (input) {
            var row = input.closest('.stackless-consent');
            clearError(row);
            if (input.checked) {
                return;
            }
            missing.push(input);
            row.classList.add('has-error');
            var error = document.createElement('span');
            error.className = 'stackless-consent-error';
            error.id = input.id + '-error';
            error.setAttribute('role', 'alert');
            error.textContent = labels.required || 'Please tick this box to continue.';
            row.appendChild(error);
            input.setAttribute('aria-invalid', 'true');
            input.setAttribute('aria-describedby', error.id);
        });
        if (!missing.length) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        missing[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
        missing[0].focus({ preventScroll: true });
    }, true);

    var queued = false;
    function onMutation() {
        if (queued) {
            return;
        }
        queued = true;
        // Background tabs pause animation frames; fall back to a timeout there.
        (document.hidden || !window.requestAnimationFrame ? function (fn) { window.setTimeout(fn, 50); } : window.requestAnimationFrame.bind(window))(function () {
            queued = false;
            restore();
        });
    }
    if ('MutationObserver' in window) {
        new MutationObserver(onMutation).observe(document.body, { childList: true, subtree: true });
    }
    if (window.jQuery) {
        window.jQuery(document.body).on('edd_gateway_loaded edd_discount_applied edd_discount_removed edd_quantity_updated', restore);
    }
}());

/*
 * Business address: ticking "I am purchasing as a business" shows and requires the street address,
 * city and postcode. Our own inputs are disabled while it is clear, so they are not sent; EDD's own
 * optional fields are hidden and not required. A field EDD itself requires is never hidden. EDD
 * redraws the purchase form when the payment method changes, so the answer is put back after that.
 */
(function () {
    'use strict';
    var state = { checked: false, values: {} };

    function sync() {
        var box = document.querySelector('[data-stackless-business]');
        var toggle = box ? box.querySelector('#stackless_edd_business') : null;
        if (!toggle) {
            return;
        }
        var on = toggle.checked;
        box.querySelectorAll('[data-stackless-business-field]').forEach(function (row) {
            row.hidden = !on;
            var input = row.querySelector('input');
            if (input) {
                input.disabled = !on;
                input.required = on;
                input.setAttribute('aria-required', String(on));
            }
        });
        (box.getAttribute('data-edd-fields') || '').split(' ').forEach(function (key) {
            var wrap = key ? document.getElementById('edd-card-' + key + '-wrap') : null;
            var input = wrap ? wrap.querySelector('input, select') : null;
            if (!input) {
                return;
            }
            if (!wrap.hasAttribute('data-stackless-business-managed')) {
                if (input.required) {
                    return;
                }
                wrap.setAttribute('data-stackless-business-managed', '');
            }
            wrap.hidden = !on;
            input.required = on;
            input.setAttribute('aria-required', String(on));
        });
    }

    function restore() {
        var toggle = document.getElementById('stackless_edd_business');
        if (!toggle) {
            return;
        }
        toggle.checked = state.checked;
        Object.keys(state.values).forEach(function (name) {
            var input = document.getElementById(name);
            if (input && input.matches('[data-stackless-business-field] input') && input.value === '') {
                input.value = state.values[name];
            }
        });
        sync();
    }

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target && target.id === 'stackless_edd_business') {
            state.checked = target.checked;
            sync();
        }
    });
    document.addEventListener('input', function (event) {
        var target = event.target;
        if (target && target.matches && target.matches('[data-stackless-business-field] input')) {
            state.values[target.id] = target.value;
        }
    });
    window.addEventListener('pageshow', function () {
        var toggle = document.getElementById('stackless_edd_business');
        if (toggle) {
            state.checked = toggle.checked;
        }
        sync();
    });
    if (window.jQuery) {
        window.jQuery(document.body).on('edd_gateway_loaded', restore);
    }
    sync();
}());
