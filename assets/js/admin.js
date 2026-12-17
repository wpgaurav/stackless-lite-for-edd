/* Stackless admin screens: copy buttons (UI::token) everywhere; on the Dashboard, instant module
   switches, search and filters. */
(function () {
  'use strict';
  var cfg = window.stacklessEddAdmin || {};

  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-stackless-copy-value]') : null;
    if (!btn) {
      return;
    }
    var value = btn.getAttribute('data-stackless-copy-value') || '';
    var done = function () {
      btn.classList.add('is-copied');
      var label = btn.getAttribute('data-copied') || (cfg.i18n && cfg.i18n.copied) || 'Copied';
      if (window.StacklessEddToast) { window.StacklessEddToast.success(label); }
      window.setTimeout(function () { btn.classList.remove('is-copied'); }, 1500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(done, function () {});
      return;
    }
    var field = document.createElement('textarea');
    field.value = value;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.opacity = '0';
    document.body.appendChild(field);
    field.select();
    try { if (document.execCommand('copy')) { done(); } } catch (err) { /* nothing to copy with */ }
    document.body.removeChild(field);
  });

  var root = document.querySelector('.stackless-dashboard');
  if (!root) {
    return;
  }
  var search = document.getElementById('stackless-module-search');
  var count = document.getElementById('stackless-module-count');
  var empty = root.querySelector('.stackless-empty');
  var filter = 'all';

  function apply() {
    var q = search ? search.value.trim().toLowerCase() : '';
    var shown = 0;
    root.querySelectorAll('.stackless-group').forEach(function (group) {
      var visible = 0;
      group.querySelectorAll('.stackless-card').forEach(function (card) {
        var match = (q === '' || card.dataset.search.indexOf(q) !== -1) && (filter === 'all' || card.dataset.state === filter);
        card.hidden = !match;
        if (match) { visible++; }
      });
      group.hidden = visible === 0;
      shown += visible;
    });
    if (empty) { empty.hidden = shown !== 0; }
  }

  if (search) { search.addEventListener('input', apply); }
  root.querySelectorAll('.stackless-filter').forEach(function (btn) {
    btn.addEventListener('click', function () {
      filter = btn.dataset.filter;
      root.querySelectorAll('.stackless-filter').forEach(function (b) {
        var on = b === btn;
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      apply();
    });
  });

  // One card's switch, settings link and "Needs …" note, from the server's view after a toggle.
  function update(card, state) {
    var on = !!state.enabled;
    card.classList.toggle('is-on', on);
    card.dataset.state = on ? 'on' : 'off';
    var sw = card.querySelector('.stackless-switch');
    if (sw) { sw.setAttribute('aria-checked', on ? 'true' : 'false'); }
    var link = card.querySelector('.stackless-card__link--settings');
    if (link) {
      link.hidden = !state.settingsUrl;
      if (state.settingsUrl) { link.href = state.settingsUrl; }
    }
    var open = card.querySelector('.stackless-card__link--open');
    if (open) { open.hidden = !on; }
    var also = card.querySelector('.stackless-card__also');
    if (also) { also.remove(); }
    var blocked = card.querySelector('.stackless-card__blocked');
    if (blocked && (!on || state.note || blocked.hasAttribute('data-needs') || blocked.hasAttribute('data-setup'))) {
      blocked.remove();
    }
    if (on && state.note) {
      blocked = document.createElement('span');
      blocked.className = 'stackless-card__blocked';
      blocked.setAttribute('data-needs', '');
      blocked.innerHTML = cfg.icon || '';
      blocked.appendChild(document.createTextNode(state.note));
      card.querySelector('.stackless-card__foot').prepend(blocked);
    }
  }

  root.addEventListener('click', function (e) {
    var sw = e.target.closest('.stackless-switch');
    if (!sw || sw.getAttribute('aria-busy') === 'true') {
      return;
    }
    var card = sw.closest('.stackless-card');
    var next = sw.getAttribute('aria-checked') !== 'true';
    sw.setAttribute('aria-busy', 'true');
    sw.setAttribute('aria-checked', next ? 'true' : 'false');

    var body = new URLSearchParams();
    body.append('action', 'stackless_edd_toggle_module');
    body.append('nonce', cfg.nonce || '');
    body.append('module', sw.dataset.module);
    body.append('enabled', next ? '1' : '');

    fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res || !res.success) {
          var error = new Error('save');
          error.feedback = res && res.data && res.data.message;
          error.cards = res && res.data && res.data.cards;
          throw error;
        }
        var cards = res.data.cards || {};
        if (!cards[sw.dataset.module]) {
          cards[sw.dataset.module] = { enabled: !!res.data.enabled, settingsUrl: res.data.settingsUrl, note: null };
        }
        Object.keys(cards).forEach(function (id) {
          var other = root.querySelector('.stackless-card[data-module="' + id + '"]');
          if (other) { update(other, cards[id]); }
        });
        if (res.data.also) {
          var also = document.createElement('p');
          also.className = 'stackless-card__also';
          also.setAttribute('role', 'status');
          also.textContent = res.data.also;
          card.querySelector('.stackless-card__desc').after(also);
        }
        if (count && cfg.i18n) {
          count.textContent = cfg.i18n.count.replace('%1$d', res.data.count).replace('%2$d', res.data.total);
        }
        apply();
        // A toast confirms the switch when the toast script is on this screen.
        var title = card.querySelector('.stackless-card__title');
        if (window.StacklessEddToast && title && cfg.i18n && cfg.i18n.turnedOn) {
          window.StacklessEddToast.success((res.data.enabled ? cfg.i18n.turnedOn : cfg.i18n.turnedOff).replace('%s', title.textContent.trim()));
        }
      })
      .catch(function (error) {
        sw.setAttribute('aria-checked', next ? 'false' : 'true');
        // A setup failure (409) keeps the module off and says why on its card, so the reason stays after the toast.
        if (error && error.cards && error.cards[sw.dataset.module]) {
          var failed = card.querySelector('.stackless-card__blocked');
          if (failed) { failed.remove(); }
          failed = document.createElement('span');
          failed.className = 'stackless-card__blocked';
          failed.setAttribute('role', 'status');
          failed.setAttribute('data-setup', '');
          failed.innerHTML = cfg.icon || '';
          failed.appendChild(document.createTextNode(error.cards[sw.dataset.module].note || ''));
          card.querySelector('.stackless-card__foot').prepend(failed);
        }
        var message = (error && error.feedback) || (cfg.i18n && cfg.i18n.failed) || 'Could not save.';
        if (window.StacklessEddToast) { window.StacklessEddToast.error(message); } else { window.alert(message); }
      })
      .finally(function () { sw.removeAttribute('aria-busy'); });
  });
})();
