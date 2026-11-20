/*
 * Messages (docs/MESSAGES.md): the one script of Brain Bank. It runs on a
 * conversation page only and makes new messages appear without loading the
 * page again, so a half-written message is never lost.
 *
 * Every few seconds, while the page is on screen, it asks this site for the
 * messages that came after the last one shown, adds them, tells screen
 * readers, and updates the unread count of the menu. It pauses while the page
 * is in the background and after a long time without a key press, a tap or a
 * scroll, and it stops when the sign-in ended. Without it the page works:
 * "Check for new messages" loads it again.
 */
(function () {
    'use strict';

    var list = document.querySelector('[data-messages]');
    if (!list || !window.fetch) {
        return;
    }

    var status = document.querySelector('[data-messages-status]');
    var check = document.querySelector('[data-messages-check]');
    var live = document.querySelector('[data-messages-live]');
    var empty = document.querySelector('[data-messages-empty]');
    var write = document.getElementById('write');
    var seconds = Math.max(5, parseInt(list.getAttribute('data-seconds'), 10) || 12);
    var idleAfter = (parseInt(list.getAttribute('data-idle-minutes'), 10) || 30) * 60000;
    var after = parseInt(list.getAttribute('data-after'), 10) || 0;
    var since = parseInt(list.getAttribute('data-since'), 10) || 0;
    var unread = list.getAttribute('data-unread') || '0';
    var wait = seconds * 1000;
    var timer = null;
    var busy = false;
    var paused = false;  // after a long time without use: any key press, tap or scroll starts it again
    var stopped = false; // for good: the page has to be loaded again
    var lastInput = Date.now();

    // What the page is doing, under the messages. Told to screen readers only when it is news to act on.
    function say(text, aloud) {
        if (status && status.textContent !== text) {
            status.textContent = text;
            if (aloud && live) {
                live.textContent = text;
            }
        }
    }

    function steady() {
        say('This page checks for new messages every ' + seconds + ' seconds.', false);
    }

    function visible() {
        return document.visibilityState === 'visible';
    }

    // The reader is at the end of the conversation (the last message is on screen, or nearly).
    function atEnd() {
        return list.hidden || list.getBoundingClientRect().bottom <= window.innerHeight + 240;
    }

    function setUnread(count, label) {
        unread = String(count);
        var marks = document.querySelectorAll('[data-messages-unread]');
        for (var i = 0; i < marks.length; i++) {
            marks[i].hidden = count === 0;
            var numbers = marks[i].querySelectorAll('[data-count]');
            for (var j = 0; j < numbers.length; j++) {
                numbers[j].textContent = label;
            }
        }
    }

    function removed(ids) {
        for (var i = 0; i < ids.length; i++) {
            var item = document.getElementById('m-' + ids[i]);
            var body = item && item.querySelector('[data-body]');
            if (!body) {
                continue;
            }
            var note = document.createElement('p');
            var words = document.createElement('em');
            note.className = 'muted';
            words.textContent = 'Removed.';
            note.appendChild(words);
            body.parentNode.replaceChild(note, body);
            // What goes with the text: the message's buttons, and the mark that it was added to the knowledge.
            var gone = item.querySelectorAll('[data-actions], [data-with-text]');
            for (var j = 0; j < gone.length; j++) {
                gone[j].parentNode.removeChild(gone[j]);
            }
        }
    }

    function added(data) {
        var follow = atEnd();
        var height = list.hidden ? 0 : list.getBoundingClientRect().height;
        // The text comes from this site, escaped by the same template as the page. It is read into a
        // separate document first, where nothing can run, and each message is then moved into the page.
        var fresh = new DOMParser().parseFromString('<ol>' + data.html + '</ol>', 'text/html').body.firstElementChild;
        var count = 0;
        while (fresh && fresh.firstElementChild) {
            var item = fresh.firstElementChild;
            if (item.id && document.getElementById(item.id)) {
                fresh.removeChild(item); // shown already
            } else {
                list.appendChild(item);
                count++;
            }
        }
        if (count === 0) {
            return;
        }
        list.hidden = false;
        if (empty) {
            empty.hidden = true;
        }
        if (follow) {
            // Keep the form where it is under the reader's hands: the conversation moves up by what was added.
            window.scrollBy(0, list.getBoundingClientRect().height - height);
        }
        if (live) {
            live.textContent = (count === 1 ? '1 new message' : count + ' new messages') + ' from ' + data.from.join(', ') + '.';
        }
    }

    function stop(text) {
        stopped = true;
        window.clearTimeout(timer);
        say(text, true);
    }

    function plan() {
        window.clearTimeout(timer);
        if (!stopped && !paused && visible()) {
            timer = window.setTimeout(ask, wait);
        }
    }

    function ask() {
        window.clearTimeout(timer);
        if (busy || stopped || paused || !visible()) {
            return;
        }
        if (Date.now() - lastInput > idleAfter) {
            paused = true;
            say('This page paused checking after a while without use. It starts again when you use it.', false);
            return;
        }
        busy = true;
        var url = list.getAttribute('data-news') + '?after=' + after + '&since=' + since + '&unread=' + encodeURIComponent(unread);
        window.fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                if (response.status === 204) {
                    return null;
                }
                if (response.status === 429 || response.status >= 500) {
                    throw new Error('later');
                }
                if (!response.ok || (response.headers.get('Content-Type') || '').indexOf('application/json') === -1) {
                    stop('This page stopped checking: your sign-in ended, or this conversation is closed to you.');
                    return null;
                }
                return response.json();
            })
            .then(function (data) {
                wait = seconds * 1000;
                if (stopped) {
                    return;
                }
                steady();
                if (!data) {
                    return;
                }
                since = data.since || since;
                if (data.removed && data.removed.length) {
                    removed(data.removed);
                }
                if (data.more) {
                    stop('Many new messages came in.');
                    if (check) {
                        check.textContent = 'Load the new messages';
                    }
                    return;
                }
                if (data.count > 0) {
                    after = data.last;
                    added(data);
                }
                setUnread(data.unread, data.unreadLabel);
            })
            .catch(function () {
                // The network or the server: try again, less often each time, up to once a minute.
                wait = Math.min(wait * 2, 60000);
                say('Brain Bank cannot be reached now. This page tries again by itself.', true);
            })
            .then(function () {
                busy = false;
                plan();
            });
    }

    function used() {
        lastInput = Date.now();
        if (paused && !stopped) {
            paused = false;
            ask();
        }
    }

    ['keydown', 'pointerdown', 'scroll'].forEach(function (name) {
        window.addEventListener(name, used, { passive: true });
    });

    document.addEventListener('visibilitychange', function () {
        if (!visible()) {
            window.clearTimeout(timer);
            return;
        }
        // Coming back to the page is using it: check at once.
        lastInput = Date.now();
        paused = false;
        ask();
    });

    if (check) {
        check.addEventListener('click', function (event) {
            if (stopped) {
                return; // the link loads the page again
            }
            event.preventDefault();
            lastInput = Date.now();
            paused = false;
            ask();
        });
    }

    // Ctrl or Cmd with Enter sends the message.
    var field = document.getElementById('f-body');
    if (field && field.form) {
        field.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && field.value.trim() !== '') {
                event.preventDefault();
                if (field.form.requestSubmit) {
                    field.form.requestSubmit();
                } else {
                    field.form.submit();
                }
            }
        });
    }

    steady();
    // Opened without a place to go to: start at the end, with the newest messages above the form.
    if (!window.location.hash && !list.hidden) {
        (write || list).scrollIntoView({ block: 'end' });
    }
    plan();
})();
