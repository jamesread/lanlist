/*
 * Quick moderation in the shared moderator panel (organizerModeratorPanel.tpl, on the random queue and the
 * organizer page): "mark as checked" and the banner upload save in place, without reloading, so the whole
 * organizer can be dealt with before moving on.
 *
 * Both are ordinary forms that POST to /api/v1/ and work without JavaScript; this sends them with
 * Accept: application/json instead. If the answer is not JSON (the misc.php shim, when the page was
 * not served through the router), it falls back to submitting the form normally.
 */
(function () {
    'use strict';

    function NotJsonError() {
        this.message = 'not json';
    }

    function postForm(form, body) {
        var headers = { 'Accept': 'application/json' };
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            headers['X-CSRF-Token'] = meta.getAttribute('content');
        }

        return fetch(form.action, { method: 'POST', headers: headers, body: body, credentials: 'same-origin' })
            .then(function (response) {
                var type = response.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) {
                    throw new NotJsonError();
                }
                return response.json().then(function (data) {
                    if (!response.ok || !data.ok) {
                        throw new Error(data.error || data.message || ('Request failed (HTTP ' + response.status + ').'));
                    }
                    return data;
                });
            });
    }

    function setStatus(el, message, kind) {
        if (!el) {
            return;
        }
        el.hidden = !message;
        el.textContent = message || '';
        el.classList.remove('organizer-banner-paste-status--error', 'quick-moderation-status--done');
        if (kind === 'error') {
            el.classList.add('organizer-banner-paste-status--error');
        } else if (kind === 'done') {
            el.classList.add('quick-moderation-status--done');
        }
    }

    function initLastChecked() {
        var form = document.querySelector('[data-quick-last-checked-form]');
        if (!form) {
            return;
        }
        var status = document.querySelector('[data-quick-last-checked-status]');
        var value = document.querySelector('[data-quick-last-checked-value]');
        var button = form.querySelector('button');

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            button.disabled = true;
            setStatus(status, 'Saving…');

            postForm(form, new FormData(form)).then(function (data) {
                if (value && data.lastChecked) {
                    value.textContent = data.lastChecked;
                }
                button.textContent = 'Marked as checked';
                setStatus(status, 'Last checked updated. This organizer will not come up again for 45 days.', 'done');
            }).catch(function (err) {
                if (err instanceof NotJsonError) {
                    form.submit();
                    return;
                }
                button.disabled = false;
                setStatus(status, err.message, 'error');
            });
        });
    }

    function imageFromClipboard(clipboard) {
        var i;
        if (!clipboard) {
            return null;
        }
        if (clipboard.files) {
            for (i = 0; i < clipboard.files.length; i++) {
                if (clipboard.files[i].type.indexOf('image/') === 0) {
                    return clipboard.files[i];
                }
            }
        }
        if (clipboard.items) {
            for (i = 0; i < clipboard.items.length; i++) {
                if (clipboard.items[i].kind === 'file' && clipboard.items[i].type.indexOf('image/') === 0) {
                    return clipboard.items[i].getAsFile();
                }
            }
        }
        return null;
    }

    function initBanner() {
        var form = document.querySelector('[data-quick-banner-form]');
        if (!form) {
            return;
        }
        var row = form.closest('[data-quick-banner-row]');
        var image = row ? row.querySelector('[data-quick-banner-image]') : null;
        var missing = row ? row.querySelector('[data-quick-banner-missing]') : null;
        var zone = form.querySelector('[data-quick-banner-paste]');
        var input = form.querySelector('input[type="file"]');
        var status = form.querySelector('[data-quick-banner-status]');
        var busy = false;

        function upload(file, fromInput) {
            if (busy) {
                return;
            }
            busy = true;
            setStatus(status, 'Uploading banner…');

            var body = new FormData(form);
            body.delete('banner');
            body.append('banner', file, file.name || 'clipboard-image');

            postForm(form, body).then(function (data) {
                if (image && data.logoUrl) {
                    image.src = data.logoUrl;
                    image.hidden = false;
                }
                if (data.logoUrl) {
                    // The banner in the page heading (organizerHeading.tpl), when there is one.
                    document.querySelectorAll('[data-quick-banner-mirror]').forEach(function (img) {
                        img.src = data.logoUrl;
                    });
                }
                if (missing) {
                    missing.hidden = true;
                }
                if (row) {
                    row.classList.remove('bad', 'warn');
                }
                setStatus(status, 'Banner updated.', 'done');
            }).catch(function (err) {
                if (err instanceof NotJsonError) {
                    if (fromInput) {
                        form.submit();
                        return;
                    }
                    err = new Error('Pasting needs the page to be opened at its /moderation/random address. Use "choose a file" instead.');
                }
                setStatus(status, err.message, 'error');
            }).then(function () {
                busy = false;
                if (input) {
                    input.value = '';
                }
            });
        }

        if (input) {
            input.addEventListener('change', function () {
                if (input.files && input.files.length) {
                    upload(input.files[0], true);
                }
            });
        }

        if (zone) {
            zone.addEventListener('paste', function (event) {
                var file = imageFromClipboard(event.clipboardData);
                if (!file) {
                    setStatus(status, 'No image found in the clipboard. Copy an image first, then try again.', 'error');
                    return;
                }
                event.preventDefault();
                upload(file, false);
            });
        }
    }

    function init() {
        initLastChecked();
        initBanner();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
