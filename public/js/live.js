/*
 * Live parts of a page (docs/DESIGN.md "Scripts"; first used by step 4 of the
 * family page, docs/KNOWLEDGE.md "Live progress").
 *
 * An element with data-live-url asks that address for news every
 * data-live-every seconds while the tab is visible. The answer is JSON:
 *   { live: bool, every: seconds, phase: "reading", message: "…",
 *     parts: { name: "<li data-live-part=\"name\">…</li>" } }
 * Each part replaces the element with the same data-live-part, changing only
 * the nodes that differ, so focus, a running animation and the reader's place
 * stay as they are. The message is read out (the element named by
 * data-live-status, a polite live region) only when the phase changes.
 * It stops when live is false, after repeated errors (saying so), or when the
 * sign-in has ended. The page is complete without this file.
 */
(function () {
    'use strict';

    var MIN_SECONDS = 5;
    var MAX_SECONDS = 120;
    var MAX_FAILURES = 6;

    function sameShape(a, b) {
        return a.nodeType === b.nodeType && a.nodeName === b.nodeName;
    }

    function syncAttributes(from, to) {
        var i;
        for (i = from.attributes.length - 1; i >= 0; i -= 1) {
            if (!to.hasAttribute(from.attributes[i].name)) {
                from.removeAttribute(from.attributes[i].name);
            }
        }
        for (i = 0; i < to.attributes.length; i += 1) {
            if (from.getAttribute(to.attributes[i].name) !== to.attributes[i].value) {
                from.setAttribute(to.attributes[i].name, to.attributes[i].value);
            }
        }
    }

    // Make the old node look like the new one, touching only what differs.
    function morph(old, next) {
        if (old.isEqualNode(next)) {
            return;
        }
        if (!sameShape(old, next)) {
            old.parentNode.replaceChild(next, old);
            return;
        }
        if (old.nodeType === Node.TEXT_NODE || old.nodeType === Node.COMMENT_NODE) {
            old.nodeValue = next.nodeValue;
            return;
        }
        syncAttributes(old, next);
        var oldKids = Array.prototype.slice.call(old.childNodes);
        var newKids = Array.prototype.slice.call(next.childNodes);
        var i;
        for (i = 0; i < newKids.length; i += 1) {
            if (i < oldKids.length) {
                morph(oldKids[i], newKids[i]);
            } else {
                old.appendChild(newKids[i]);
            }
        }
        for (i = newKids.length; i < oldKids.length; i += 1) {
            old.removeChild(oldKids[i]);
        }
    }

    function start(root) {
        var url = root.getAttribute('data-live-url');
        var every = Math.max(MIN_SECONDS, parseInt(root.getAttribute('data-live-every'), 10) || 10);
        var news = document.getElementById(root.getAttribute('data-live-status') || '');
        var phase = root.getAttribute('data-live-phase');
        var failures = 0;
        var timer = null;
        var busy = false;
        var done = false;

        function say(text) {
            if (news && text) {
                news.textContent = text;
            }
        }

        function stop(text) {
            done = true;
            window.clearTimeout(timer);
            say(text);
        }

        function later(seconds) {
            window.clearTimeout(timer);
            if (!done) {
                timer = window.setTimeout(ask, seconds * 1000);
            }
        }

        function apply(data) {
            var parts = data.parts || {};
            Object.keys(parts).forEach(function (name) {
                var old = root.querySelector('[data-live-part="' + name + '"]');
                var template = document.createElement('template');
                template.innerHTML = String(parts[name]).trim();
                var next = template.content.firstElementChild;
                if (old && next && next.getAttribute('data-live-part') === name) {
                    morph(old, next);
                }
            });
            if (data.phase && data.phase !== phase) {
                phase = data.phase;
                say(data.message);
            }
            if (!data.live) {
                stop();
                return;
            }
            if (data.every) {
                every = Math.min(MAX_SECONDS, Math.max(MIN_SECONDS, parseInt(data.every, 10) || every));
            }
            later(every);
        }

        function failed() {
            failures += 1;
            if (failures >= MAX_FAILURES) {
                stop('Live updates stopped. Reload the page to see the latest.');
                return;
            }
            // Wait longer after each error: the site may be updating.
            later(Math.min(MAX_SECONDS, every * Math.pow(2, failures)));
        }

        function ask() {
            if (done || busy) {
                return;
            }
            if (document.hidden) {
                timer = null; // asked again when the tab is shown
                return;
            }
            busy = true;
            window.fetch(url, {
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                if ([401, 403, 404, 419].indexOf(response.status) !== -1) {
                    stop('Live updates stopped: sign in again or reload the page.');
                    return null;
                }
                var type = response.headers.get('Content-Type') || '';
                if (!response.ok || type.indexOf('application/json') === -1) {
                    throw new Error('Unexpected answer ' + response.status);
                }
                return response.json();
            }).then(function (data) {
                busy = false;
                if (data && !done) {
                    failures = 0;
                    apply(data);
                }
            }).catch(function () {
                busy = false;
                if (!done) {
                    failed();
                }
            });
        }

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && !done && timer === null) {
                ask();
            }
        });
        later(every);
    }

    if (!window.fetch || !('content' in document.createElement('template'))) {
        return; // an old browser: the page stays as it was drawn
    }
    Array.prototype.forEach.call(document.querySelectorAll('[data-live-url]'), start);
}());
