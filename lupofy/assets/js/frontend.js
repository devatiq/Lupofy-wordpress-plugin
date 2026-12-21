(function () {
	'use strict';

	var copiedText = (window.lupofyFrontend && window.lupofyFrontend.copied) || 'Copied!';

	function copyToClipboard(text) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var area = document.createElement('textarea');
			area.value = text;
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild(area);
			area.select();
			try {
				document.execCommand('copy');
				resolve();
			} catch (err) {
				reject(err);
			} finally {
				document.body.removeChild(area);
			}
		});
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-lupofy-copy]');
		if (!btn) {
			return;
		}
		e.preventDefault();
		var url = btn.getAttribute('data-lupofy-copy');
		if (!url) {
			return;
		}

		var labelEl = btn.querySelector('span') || btn;
		var original = labelEl.textContent;

		copyToClipboard(url).then(function () {
			btn.classList.add('is-copied');
			labelEl.textContent = copiedText;
			window.setTimeout(function () {
				btn.classList.remove('is-copied');
				labelEl.textContent = original;
			}, 1800);
		});
	});
})();
