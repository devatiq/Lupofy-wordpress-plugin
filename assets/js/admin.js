(function () {
	'use strict';

	var cfg = window.lupofyAdmin || {};
	var i18n = cfg.i18n || {};

	/**
	 * Copy text to clipboard with graceful fallback.
	 */
	function copyText(text) {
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

	/**
	 * Authenticated fetch against the plugin's lupofy/v1 REST namespace.
	 */
	function restFetch(path, options) {
		var opts = options || {};
		var headers = Object.assign(
			{
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce || '',
			},
			opts.headers || {}
		);

		return fetch((cfg.restUrl || '') + path, Object.assign({}, opts, { headers: headers }))
			.then(function (res) {
				return res.json().then(function (data) {
					if (!res.ok) {
						var err = new Error((data && data.message) || i18n.createError || 'Request failed');
						err.code = (data && data.code) || 'api_error';
						err.data = (data && data.data) || {};
						throw err;
					}
					return data;
				});
			});
	}

	/**
	 * Trigger a browser file download from a data URI.
	 */
	function triggerDownload(dataUrl, filename) {
		var link = document.createElement('a');
		link.href = dataUrl;
		link.download = filename;
		document.body.appendChild(link);
		link.click();
		document.body.removeChild(link);
	}

	/**
	 * Settings page interactivity: pill states, radio card states, nested dependencies, disconnect confirmation.
	 */
	function initSettingsUI() {
		document.querySelectorAll('.lupofy-check-pill input[type="checkbox"]').forEach(function (input) {
			input.addEventListener('change', function () {
				input.closest('.lupofy-check-pill').classList.toggle('is-checked', input.checked);
			});
		});

		document.querySelectorAll('.lupofy-radio-card input[type="radio"]').forEach(function (radio) {
			radio.addEventListener('change', function () {
				var group = radio.closest('.lupofy-radio-cards');
				if (!group) {
					return;
				}
				group.querySelectorAll('.lupofy-radio-card').forEach(function (card) {
					card.classList.remove('is-selected');
				});
				radio.closest('.lupofy-radio-card').classList.add('is-selected');
			});
		});

		document.querySelectorAll('[data-lupofy-depends]').forEach(function (el) {
			var controllerId = el.getAttribute('data-lupofy-depends');
			var controller = document.getElementById(controllerId);
			if (!controller) {
				return;
			}
			var sync = function () {
				el.classList.toggle('is-dimmed', !controller.checked);
			};
			sync();
			controller.addEventListener('change', sync);
		});

		document.querySelectorAll('.lupofy-disconnect-btn').forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				if (!window.confirm(i18n.disconnectConfirm || 'Disconnect this site from Lupofy?')) {
					e.preventDefault();
				}
			});
		});
	}

	/**
	 * Global copy buttons across Settings, Posts column, Dashboard widget, and Classic Editor.
	 */
	function initCopyHandlers() {
		document.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-lupofy-copy]');
			if (!btn) {
				return;
			}
			e.preventDefault();
			var text = btn.getAttribute('data-lupofy-copy');
			if (!text) {
				return;
			}

			var originalHtml = btn.innerHTML;
			copyText(text).then(function () {
				btn.classList.add('is-copied');
				if (btn.classList.contains('lupofy-icon-btn')) {
					btn.setAttribute('title', i18n.copied || 'Copied!');
					btn.innerHTML = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';
				} else {
					btn.textContent = i18n.copied || 'Copied!';
				}
				window.setTimeout(function () {
					btn.classList.remove('is-copied');
					btn.innerHTML = originalHtml;
				}, 1800);
			});
		});
	}

	/**
	 * Posts list Clicks column inline "Create" button: opens an inline alias form
	 * prefilled with the suggested alias so the user can accept or edit before saving.
	 */
	function initColumnCreateHandlers() {
		document.addEventListener('click', function (e) {
			// Step 1: Clicking "Create" reveals the inline prefilled alias input.
			var openBtn = e.target.closest('.lupofy-col-create-btn');
			if (openBtn) {
				e.preventDefault();
				var postId = openBtn.getAttribute('data-post-id');
				var suggested = openBtn.getAttribute('data-suggested-alias') || '';
				var cell = openBtn.closest('.lupofy-col-cell');
				if (!postId || !cell) {
					return;
				}

				cell.innerHTML =
					'<div class="lupofy-col-create-form" data-post-id="' + escapeAttr(postId) + '" data-suggested-alias="' + escapeAttr(suggested) + '">' +
					'<input type="text" class="lupofy-col-alias-input" value="' + escapeAttr(suggested) + '" placeholder="' + escapeAttr(i18n.aliasPlaceholder || 'Alias (optional)') + '" />' +
					'<div class="lupofy-col-create-actions">' +
					'<button type="button" class="button button-primary button-small lupofy-col-submit-btn">' + escapeHtml(i18n.create || 'Create') + '</button>' +
					'<button type="button" class="button button-small lupofy-col-cancel-btn">' + escapeHtml(i18n.cancel || 'Cancel') + '</button>' +
					'</div>' +
					'</div>';

				var input = cell.querySelector('.lupofy-col-alias-input');
				if (input) {
					input.focus();
					input.select();
				}
				return;
			}

			// Cancel inline form and restore the Create button.
			var cancelBtn = e.target.closest('.lupofy-col-cancel-btn');
			if (cancelBtn) {
				e.preventDefault();
				var formEl = cancelBtn.closest('.lupofy-col-create-form');
				var cellEl = cancelBtn.closest('.lupofy-col-cell');
				if (formEl && cellEl) {
					cellEl.innerHTML =
						'<button type="button" class="lupofy-col-create-btn" data-post-id="' + escapeAttr(formEl.getAttribute('data-post-id')) + '" data-suggested-alias="' + escapeAttr(formEl.getAttribute('data-suggested-alias') || '') + '">' +
						escapeHtml(i18n.create || 'Create') +
						'</button>';
				}
				return;
			}

			// Submit inline create form.
			var submitBtn = e.target.closest('.lupofy-col-submit-btn');
			if (submitBtn) {
				e.preventDefault();
				submitColumnCreate(submitBtn.closest('.lupofy-col-create-form'));
			}
		});

		document.addEventListener('keydown', function (e) {
			var input = e.target.closest('.lupofy-col-alias-input');
			if (!input) {
				return;
			}
			if (e.key === 'Enter') {
				e.preventDefault();
				submitColumnCreate(input.closest('.lupofy-col-create-form'));
			} else if (e.key === 'Escape') {
				e.preventDefault();
				var cancel = input.closest('.lupofy-col-create-form').querySelector('.lupofy-col-cancel-btn');
				if (cancel) {
					cancel.click();
				}
			}
		});
	}

	function submitColumnCreate(form) {
		if (!form) {
			return;
		}
		var postId = form.getAttribute('data-post-id');
		var suggested = form.getAttribute('data-suggested-alias') || '';
		var cell = form.closest('.lupofy-col-cell');
		var input = form.querySelector('.lupofy-col-alias-input');
		var submitBtn = form.querySelector('.lupofy-col-submit-btn');
		if (!postId || !cell || !submitBtn) {
			return;
		}

		var aliasVal = input ? input.value.trim() : '';
		var autoFallback = aliasVal === '' || aliasVal === suggested;

		submitBtn.disabled = true;
		submitBtn.textContent = i18n.creating || 'Creating...';

		var existingErr = cell.querySelector('.lupofy-col-error');
		if (existingErr) {
			existingErr.remove();
		}

		restFetch('post/' + encodeURIComponent(postId) + '/link', {
			method: 'POST',
			body: JSON.stringify({
				alias: aliasVal,
				auto_fallback: autoFallback,
			}),
		})
			.then(function (data) {
				var link = data.link || {};
				if (!link.short_url) {
					throw new Error(i18n.createError || 'Failed to create link.');
				}
				var displayUrl = link.short_url.replace(/^https?:\/\//, '');
				var qrBtnHtml = cfg.showColumnQr
					? '<button type="button" class="lupofy-icon-btn" data-lupofy-col-qr="' + escapeAttr(postId) + '" title="' + escapeAttr(i18n.showQr || 'Show QR code') + '" aria-label="' + escapeAttr(i18n.showQr || 'Show QR code') + '">' +
					  '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM20 14h1v3h-1zM14 20h3v1h-3zM18 18h3v3h-3z"/></svg>' +
					  '</button>'
					: '';
				// Replacing cell.innerHTML automatically clears any previous error notice.
				cell.innerHTML =
					'<div class="lupofy-col-clicks"><span class="lupofy-col-clicks__badge">0</span> ' +
					escapeHtml(i18n.clicksLabel || 'clicks') +
					'</div>' +
					'<div class="lupofy-col-url-row">' +
					'<a class="lupofy-col-url" href="' + escapeAttr(link.short_url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(displayUrl) + '</a>' +
					'<button type="button" class="lupofy-icon-btn" data-lupofy-copy="' + escapeAttr(link.short_url) + '" title="' + escapeAttr(i18n.copy || 'Copy') + '">' +
					'<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>' +
					'</button>' +
					qrBtnHtml +
					'</div>';
			})
			.catch(function (err) {
				submitBtn.disabled = false;
				submitBtn.textContent = i18n.create || 'Create';
				var existingErr = cell.querySelector('.lupofy-col-error');
				if (existingErr) {
					existingErr.remove();
				}
				var msg = (err && err.message) ? String(err.message) : (i18n.createError || 'Error');
				if (msg.length > 90) {
					msg = msg.slice(0, 87) + '...';
				}
				var msgEl = document.createElement('div');
				msgEl.className = 'lupofy-col-error';
				msgEl.textContent = msg;
				cell.appendChild(msgEl);
			});
	}

	/**
	 * Posts list Clicks column inline QR button handler.
	 */
	function initColumnQrHandlers() {
		document.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-lupofy-col-qr]');
			if (!btn) {
				return;
			}
			e.preventDefault();
			var postId = btn.getAttribute('data-lupofy-col-qr');
			if (postId) {
				openQrModal(postId);
			}
		});
	}

	/**
	 * Classic Editor Meta Box interactions (Create, Edit Alias, QR Modal).
	 */
	function initClassicMetaBox() {
		var box = document.getElementById('lupofy-classic-box');
		if (!box) {
			return;
		}

		var postId = box.getAttribute('data-post-id');

		box.addEventListener('click', function (e) {
			// Manual Create short link
			var createBtn = e.target.closest('[data-lupofy-action="create"]');
			if (createBtn) {
				e.preventDefault();
				var aliasInput = box.querySelector('#lupofy_custom_alias_input');
				var aliasVal = aliasInput ? aliasInput.value.trim() : '';
				var suggestedVal = aliasInput ? (aliasInput.getAttribute('data-suggested-alias') || '') : '';
				var autoFallback = aliasVal === '' || aliasVal === suggestedVal;

				createBtn.disabled = true;
				createBtn.textContent = i18n.creating || 'Creating...';

				restFetch('post/' + encodeURIComponent(postId) + '/link', {
					method: 'POST',
					body: JSON.stringify({
						alias: aliasVal,
						auto_fallback: autoFallback,
					}),
				})
					.then(function () {
						window.location.reload();
					})
					.catch(function (err) {
						createBtn.disabled = false;
						createBtn.textContent = createBtn.getAttribute('data-default-label') || 'Create short link';
						showBoxError(box, err);
					});
				return;
			}

			// Refresh click stats bypassing 15-minute cache
			var refreshBtn = e.target.closest('[data-lupofy-action="refresh-stats"]');
			if (refreshBtn) {
				e.preventDefault();
				refreshBtn.disabled = true;
				refreshBtn.textContent = i18n.refreshing || 'Refreshing...';

				restFetch('post/' + encodeURIComponent(postId) + '/link?refresh=1')
					.then(function (data) {
						var link = data.link || {};
						var el7d = box.querySelector('[data-lupofy-clicks-7d]');
						var elTotal = box.querySelector('[data-lupofy-clicks-total]');
						var elFresh = box.querySelector('[data-lupofy-freshness-text]');
						if (el7d && typeof link.clicks_7d !== 'undefined') {
							el7d.textContent = Number(link.clicks_7d).toLocaleString();
						}
						if (elTotal && typeof link.clicks_total !== 'undefined') {
							elTotal.textContent = Number(link.clicks_total).toLocaleString();
						}
						if (elFresh) {
							elFresh.textContent = i18n.updatedJustNow || 'Updated just now';
						}
						clearBoxError(box);
					})
					.catch(function (err) {
						showBoxError(box, err);
					})
					.finally(function () {
						refreshBtn.disabled = false;
						refreshBtn.textContent = i18n.refresh || 'Refresh';
					});
				return;
			}

			// Toggle Edit Alias form
			var editBtn = e.target.closest('[data-lupofy-action="toggle-edit-alias"]');
			if (editBtn) {
				e.preventDefault();
				var form = box.querySelector('.lupofy-editor-alias-form');
				if (form) {
					form.hidden = !form.hidden;
					if (!form.hidden) {
						var inp = form.querySelector('input');
						if (inp) {
							inp.focus();
						}
					}
				}
				return;
			}

			// Cancel Edit Alias
			var cancelBtn = e.target.closest('[data-lupofy-action="cancel-alias"]');
			if (cancelBtn) {
				e.preventDefault();
				var formEl = box.querySelector('.lupofy-editor-alias-form');
				if (formEl) {
					formEl.hidden = true;
				}
				return;
			}

			// Save Alias
			var saveBtn = e.target.closest('[data-lupofy-action="save-alias"]');
			if (saveBtn) {
				e.preventDefault();
				var input = box.querySelector('[data-lupofy-alias-input]');
				var newAlias = input ? input.value.trim() : '';
				if (!newAlias) {
					return;
				}

				saveBtn.disabled = true;
				saveBtn.textContent = i18n.saving || 'Saving...';

				restFetch('post/' + encodeURIComponent(postId) + '/link', {
					method: 'PATCH',
					body: JSON.stringify({ alias: newAlias }),
				})
					.then(function (data) {
						var link = data.link || {};
						var urlEl = box.querySelector('[data-lupofy-short-url-display]');
						var copyEl = box.querySelector('[data-lupofy-copy]');
						if (urlEl && link.short_url) {
							urlEl.href = link.short_url;
							urlEl.textContent = link.short_url.replace(/^https?:\/\//, '');
						}
						if (copyEl && link.short_url) {
							copyEl.setAttribute('data-lupofy-copy', link.short_url);
						}
						var aliasForm = box.querySelector('.lupofy-editor-alias-form');
						if (aliasForm) {
							aliasForm.hidden = true;
						}
						clearBoxError(box);
					})
					.catch(function (err) {
						showBoxError(box, err);
					})
					.finally(function () {
						saveBtn.disabled = false;
						saveBtn.textContent = i18n.save || 'Save';
					});
				return;
			}

			// Open QR Code modal
			var qrBtn = e.target.closest('[data-lupofy-action="open-qr"]');
			if (qrBtn) {
				e.preventDefault();
				openQrModal(postId);
			}
		});
	}

	function showBoxError(box, err) {
		clearBoxError(box);
		var div = document.createElement('div');
		div.className = 'lupofy-editor-notice lupofy-editor-notice--error';
		div.setAttribute('data-lupofy-dynamic-error', '1');
		var html = '<span>' + escapeHtml(err.message || i18n.createError || 'Error') + '</span>';
		if (err.data && err.data.upgrade_url) {
			html += '<br><a href="' + escapeAttr(err.data.upgrade_url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(i18n.upgrade || 'Upgrade plan') + ' &rarr;</a>';
		} else if (err.code === 'unauthorized') {
			html += '<br><a href="' + escapeAttr(cfg.settingsUrl || '#') + '">' + escapeHtml(i18n.reconnect || 'Reconnect') + ' &rarr;</a>';
		}
		div.innerHTML = html;
		box.prepend(div);
	}

	function clearBoxError(box) {
		box.querySelectorAll('[data-lupofy-dynamic-error]').forEach(function (el) {
			el.remove();
		});
	}

	function openQrModal(postId) {
		var existing = document.getElementById('lupofy-qr-modal-backdrop');
		if (existing) {
			existing.remove();
		}

		var backdrop = document.createElement('div');
		backdrop.id = 'lupofy-qr-modal-backdrop';
		backdrop.className = 'lupofy-modal-backdrop';
		backdrop.innerHTML =
			'<div class="lupofy-modal" role="dialog" aria-modal="true" aria-label="' + escapeAttr(i18n.qrTitle || 'Short Link QR Code') + '">' +
			'<div class="lupofy-modal__header">' +
			'<h3>' + escapeHtml(i18n.qrTitle || 'Short Link QR Code') + '</h3>' +
			'<button type="button" class="lupofy-modal__close" aria-label="' + escapeAttr(i18n.close || 'Close') + '">&times;</button>' +
			'</div>' +
			'<div class="lupofy-modal__qr-preview"><div class="lupofy-spinner-wrap"><span class="lupofy-spinner" aria-hidden="true"></span><span>' + escapeHtml(i18n.loadingQr || 'Generating QR code...') + '</span></div></div>' +
			'<div class="lupofy-modal__actions">' +
			'<button type="button" class="lupofy-btn lupofy-btn--primary" data-dl="png" disabled>' + escapeHtml(i18n.downloadPng || 'Download PNG') + '</button>' +
			'<button type="button" class="lupofy-btn lupofy-btn--outline" data-dl="svg" disabled>' + escapeHtml(i18n.downloadSvg || 'Download SVG') + '</button>' +
			'</div>' +
			'</div>';

		document.body.appendChild(backdrop);

		var close = function () {
			backdrop.remove();
		};
		backdrop.querySelector('.lupofy-modal__close').addEventListener('click', close);
		backdrop.addEventListener('click', function (e) {
			if (e.target === backdrop) {
				close();
			}
		});

		var preview = backdrop.querySelector('.lupofy-modal__qr-preview');
		var pngBtn = backdrop.querySelector('[data-dl="png"]');
		var svgBtn = backdrop.querySelector('[data-dl="svg"]');

		restFetch('post/' + encodeURIComponent(postId) + '/qr?format=svg&size=300')
			.then(function (data) {
				preview.innerHTML = '<img src="' + escapeAttr(data.data_uri) + '" alt="' + escapeAttr(i18n.qrAlt || 'QR code') + '" />';
				svgBtn.disabled = false;
				pngBtn.disabled = false;

				svgBtn.addEventListener('click', function () {
					triggerDownload(data.data_uri, data.filename || 'lupofy-qr.svg');
				});

				pngBtn.addEventListener('click', function () {
					pngBtn.disabled = true;
					restFetch('post/' + encodeURIComponent(postId) + '/qr?format=png&size=600')
						.then(function (pngData) {
							triggerDownload(pngData.data_uri, pngData.filename || 'lupofy-qr.png');
						})
						.finally(function () {
							pngBtn.disabled = false;
						});
				});
			})
			.catch(function (err) {
				preview.innerHTML = '<div class="lupofy-editor-notice lupofy-editor-notice--error">' + escapeHtml(err.message || i18n.createError || 'Error') + '</div>';
			});
	}

	function escapeHtml(str) {
		var div = document.createElement('div');
		div.textContent = String(str || '');
		return div.innerHTML;
	}

	function escapeAttr(str) {
		return String(str || '')
			.replace(/&/g, '&amp;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;');
	}

	document.addEventListener('DOMContentLoaded', function () {
		initSettingsUI();
		initCopyHandlers();
		initColumnCreateHandlers();
		initColumnQrHandlers();
		initClassicMetaBox();
	});
})();
