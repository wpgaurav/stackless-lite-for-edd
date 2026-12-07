/*
 * Stackless for EDD: the "Stackless" box on the download edit screen (Admin\DownloadTabs).
 * Switches panels (inactive panels stay in the form, so every field still saves), keeps the
 * open tab in a hidden field saved with the download and remembers it at once for the next
 * download, moves between tabs with the arrow keys, Home and End, and shows a tab with a
 * show-if checkbox only while that checkbox is ticked (and its group only while it has a tab to show).
 */
(function () {
    'use strict';

    var data = window.stacklessEddDownloadTabs || {};

    function remember(id) {
        if (!data.ajaxUrl || !data.action || !window.fetch || !window.URLSearchParams) {
            return;
        }
        var body = new window.URLSearchParams();
        body.append('action', data.action);
        body.append('nonce', data.nonce || '');
        body.append('tab', id);
        window.fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {});
    }

    function init(root) {
        if (root.getAttribute('data-stackless-dt-ready')) {
            return;
        }
        root.setAttribute('data-stackless-dt-ready', '1');
        var field = root.querySelector('[data-stackless-dt-field]');
        var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-stackless-dt-tab]'));
        if (!tabs.length) {
            return;
        }

        function visibleTabs() {
            return tabs.filter(function (tab) {
                return !tab.hidden;
            });
        }

        function select(tab, options) {
            options = options || {};
            tabs.forEach(function (other) {
                var on = other === tab;
                other.classList.toggle('is-active', on);
                other.setAttribute('aria-selected', on ? 'true' : 'false');
                other.tabIndex = on ? 0 : -1;
                var panel = document.getElementById(other.getAttribute('aria-controls'));
                if (panel) {
                    panel.hidden = !on;
                }
            });
            var id = tab.getAttribute('data-stackless-dt-tab');
            if (field) {
                field.value = id;
            }
            if (options.focus) {
                tab.focus();
            }
            // In the one-row layout on phones, bring the tab into view.
            if (options.reveal && typeof tab.scrollIntoView === 'function') {
                tab.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            }
            if (options.remember) {
                remember(id);
            }
        }

        function current() {
            for (var i = 0; i < tabs.length; i++) {
                if (tabs[i].classList.contains('is-active')) {
                    return tabs[i];
                }
            }
            return null;
        }

        /** The open tab was hidden (its show-if box was unticked): open the first one left. */
        function keepOneOpen() {
            var open = current();
            if (open && !open.hidden) {
                return;
            }
            var first = visibleTabs()[0];
            if (first) {
                select(first);
            }
        }

        root.addEventListener('click', function (event) {
            var tab = event.target.closest ? event.target.closest('[data-stackless-dt-tab]') : null;
            if (!tab || !root.contains(tab)) {
                return;
            }
            event.preventDefault();
            if (tab !== current()) {
                select(tab, { remember: true, reveal: true });
            }
        });

        root.addEventListener('keydown', function (event) {
            var tab = event.target.closest ? event.target.closest('[data-stackless-dt-tab]') : null;
            if (!tab || !root.contains(tab)) {
                return;
            }
            var list = visibleTabs();
            var index = list.indexOf(tab);
            var next = null;
            if (event.key === 'ArrowDown' || event.key === 'ArrowRight') {
                next = list[(index + 1) % list.length];
            } else if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') {
                next = list[(index - 1 + list.length) % list.length];
            } else if (event.key === 'Home') {
                next = list[0];
            } else if (event.key === 'End') {
                next = list[list.length - 1];
            }
            if (!next) {
                return;
            }
            event.preventDefault();
            select(next, { focus: true, remember: true, reveal: true });
        });

        tabs.forEach(function (tab) {
            var id = tab.getAttribute('data-stackless-dt-show-if');
            var box = id ? document.getElementById(id) : null;
            if (!box) {
                return;
            }
            var group = tab.closest ? tab.closest('[data-stackless-dt-group]') : null;
            var sync = function () {
                tab.hidden = !box.checked;
                // A group whose tabs are all hidden loses its label too (Lite's Delivery group holds only Service).
                if (group) {
                    group.hidden = !Array.prototype.some.call(group.querySelectorAll('[data-stackless-dt-tab]'), function (other) {
                        return !other.hidden;
                    });
                }
                keepOneOpen();
            };
            box.addEventListener('change', sync);
            sync();
        });
        keepOneOpen();
    }

    function initAll() {
        document.querySelectorAll('[data-stackless-dt]').forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
    // The block editor moves meta boxes into place after load; init() runs once per box.
    window.setTimeout(initAll, 1000);
})();
