/**
 * Basic rich text toggle for an HTML <textarea>. No dependencies.
 *
 * The textarea always holds the HTML that is submitted; "Rich text" mode edits the same HTML
 * visually (contenteditable + a small toolbar) and syncs back on every change and on submit.
 * If the HTML is a full document (<html><body>…</body></html>), only the body is edited and the
 * wrapper is kept, so server-side code that looks for </body> still works. Plain text (no tags)
 * is converted to paragraphs when switching to rich mode.
 *
 * Usage: lanlistRichTextToggle('textarea-id');
 */
window.lanlistRichTextToggle = function (textareaId) {
    var textarea = document.getElementById(textareaId);
    if (!textarea || textarea.dataset.richTextToggle) {
        return;
    }
    textarea.dataset.richTextToggle = '1';

    var storageKey = 'lanlistRichText:' + textareaId;
    var prefix = '';
    var suffix = '';

    var wrap = document.createElement('div');
    wrap.className = 'rich-text';

    var modeBar = document.createElement('div');
    modeBar.className = 'rich-text__modes';
    var htmlBtn = makeButton('HTML', 'Edit the HTML source');
    var richBtn = makeButton('Rich text', 'Edit visually');
    modeBar.appendChild(htmlBtn);
    modeBar.appendChild(richBtn);

    var toolbar = document.createElement('div');
    toolbar.className = 'rich-text__toolbar';
    toolbar.hidden = true;
    [
        ['<b>B</b>', 'Bold', 'bold'],
        ['<i>I</i>', 'Italic', 'italic'],
        ['<u>U</u>', 'Underline', 'underline'],
        ['Link', 'Insert link', 'createLink'],
        ['Unlink', 'Remove link', 'unlink'],
        ['&bull; List', 'Bulleted list', 'insertUnorderedList'],
        ['1. List', 'Numbered list', 'insertOrderedList'],
        ['Clear', 'Remove formatting', 'removeFormat'],
    ].forEach(function (def) {
        var btn = makeButton(def[0], def[1]);
        btn.innerHTML = def[0];
        btn.addEventListener('mousedown', function (e) {
            e.preventDefault(); // keep the editor selection
        });
        btn.addEventListener('click', function () {
            runCommand(def[2]);
        });
        toolbar.appendChild(btn);
    });

    var editor = document.createElement('div');
    editor.className = 'rich-text__editor';
    editor.contentEditable = 'true';
    editor.hidden = true;
    editor.addEventListener('input', syncToTextarea);

    textarea.parentNode.insertBefore(wrap, textarea);
    wrap.appendChild(modeBar);
    wrap.appendChild(toolbar);
    wrap.appendChild(editor);
    wrap.appendChild(textarea);

    htmlBtn.addEventListener('click', function () {
        setMode('html');
    });
    richBtn.addEventListener('click', function () {
        setMode('rich');
    });

    if (textarea.form) {
        textarea.form.addEventListener('submit', function () {
            if (!editor.hidden) {
                syncToTextarea();
            }
        });
    }

    setMode(readStoredMode() === 'rich' ? 'rich' : 'html');

    function makeButton(label, title) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = label;
        btn.title = title;
        return btn;
    }

    function readStoredMode() {
        try {
            return window.localStorage.getItem(storageKey);
        } catch (e) {
            return null;
        }
    }

    function storeMode(mode) {
        try {
            window.localStorage.setItem(storageKey, mode);
        } catch (e) {
            // Storage unavailable (private mode etc.): the toggle still works for this page.
        }
    }

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function plainTextToHtml(text) {
        return text.split(/\n\s*\n/).map(function (para) {
            return '<p>' + escapeHtml(para.trim()).replace(/\n/g, '<br />') + '</p>';
        }).join('\n');
    }

    function loadIntoEditor() {
        var value = textarea.value;
        var bodyOpen = value.match(/<body[^>]*>/i);
        var bodyCloseIndex = value.search(/<\/body>/i);

        if (bodyOpen && bodyCloseIndex > bodyOpen.index) {
            var start = bodyOpen.index + bodyOpen[0].length;
            prefix = value.slice(0, start);
            suffix = value.slice(bodyCloseIndex);
            editor.innerHTML = value.slice(start, bodyCloseIndex);
        } else {
            prefix = '';
            suffix = '';
            editor.innerHTML = /<[a-z][\s\S]*>/i.test(value) ? value : plainTextToHtml(value);
        }
    }

    function syncToTextarea() {
        textarea.value = prefix + editor.innerHTML + suffix;
    }

    function setMode(mode) {
        var rich = mode === 'rich';

        if (rich) {
            loadIntoEditor();
            syncToTextarea(); // so plain text converted to paragraphs is what gets sent
        }

        editor.hidden = !rich;
        toolbar.hidden = !rich;
        textarea.hidden = rich;
        htmlBtn.classList.toggle('rich-text__mode--active', !rich);
        richBtn.classList.toggle('rich-text__mode--active', rich);
        htmlBtn.setAttribute('aria-pressed', String(!rich));
        richBtn.setAttribute('aria-pressed', String(rich));
        storeMode(mode);

        if (rich) {
            editor.focus();
        }
    }

    function runCommand(command) {
        editor.focus();

        if (command === 'createLink') {
            var url = window.prompt('Link URL', 'https://');
            if (!url || url === 'https://') {
                return;
            }
            if (!/^(https?:|mailto:)/i.test(url)) {
                window.alert('Links must start with http://, https:// or mailto:');
                return;
            }
            document.execCommand('createLink', false, url);
        } else {
            document.execCommand(command, false, null);
        }

        syncToTextarea();
    }
};
