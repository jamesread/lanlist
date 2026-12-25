// Buttons with data-copy="text" copy that text to the clipboard when clicked, and say so.
// Without clipboard access (old browsers, plain http), the text next to the button is selected instead.
(function () {
	'use strict';

	function selectNear(button) {
		var target = button.previousElementSibling;
		if (!target || !window.getSelection) {
			return;
		}
		var range = document.createRange();
		range.selectNodeContents(target);
		var selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange(range);
	}

	function done(button, message) {
		var label = button.getAttribute('data-label') || button.textContent;
		button.setAttribute('data-label', label);
		button.textContent = message;
		window.setTimeout(function () {
			button.textContent = label;
		}, 2000);
	}

	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('button[data-copy]') : null;
		if (!button) {
			return;
		}
		event.preventDefault();

		var text = button.getAttribute('data-copy');
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(function () {
				done(button, 'Copied');
			}, function () {
				selectNear(button);
				done(button, 'Press Ctrl+C to copy');
			});
		} else {
			selectNear(button);
			done(button, 'Press Ctrl+C to copy');
		}
	});
}());
