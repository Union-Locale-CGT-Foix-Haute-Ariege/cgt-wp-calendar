/**
 * Scripts Administration Vanilla ES6 — Extension cgt-wp-calendar
 * Lieux favoris en 1 clic, récurrence & balises d'anniversaire dynamiques (Gutenberg + Classique),
 * sélecteur média WordPress, onglets réglages et aperçu Push.
 */
(function () {
	'use strict';

	/* 1. Bascule « Journée entière » */
	const allDayCb = document.querySelector('[data-cgt-cal-all-day]');
	const timeInputs = document.querySelectorAll('[data-cgt-cal-time-input]');
	if (allDayCb && timeInputs.length) {
		allDayCb.addEventListener('change', () => {
			timeInputs.forEach((input) => {
				input.disabled = allDayCb.checked;
			});
		});
	}

	/* Synchronisation automatique de la date de fin si antérieure */
	const startDateEl = document.getElementById('cgt_cal_start_date');
	const endDateEl = document.getElementById('cgt_cal_end_date');
	if (startDateEl && endDateEl) {
		startDateEl.addEventListener('change', () => {
			if (!endDateEl.value || endDateEl.value < startDateEl.value) {
				endDateEl.value = startDateEl.value;
			}
			updateDynamicPreviews();
		});
	}

	/* 2. Récurrence, pilules d'insertion rapide & aperçu d'anniversaire en direct */
	const recFreqEl = document.getElementById('cgt_cal_recurrence_freq');
	const recIntervalEl = document.getElementById('cgt_cal_recurrence_interval');
	const recUntilEl = document.getElementById('cgt_cal_recurrence_until');
	const recCountEl = document.getElementById('cgt_cal_recurrence_count');
	const recExdatesEl = document.getElementById('cgt_cal_recurrence_exdates');
	const originYearEl = document.getElementById('cgt_cal_origin_year');
	const recExtraEls = document.querySelectorAll('[data-cgt-cal-rec-extra]');
	const annivPreviewBox = document.querySelector('[data-cgt-cal-anniv-preview]');

	let lastFocusedField = null;
	['title', 'excerpt', 'content'].forEach((id) => {
		const el = document.getElementById(id);
		if (el) {
			el.addEventListener('focus', () => {
				lastFocusedField = el;
			});
		}
	});

	function getEventTitleRaw() {
		if (window.wp && window.wp.data && typeof window.wp.data.select === 'function') {
			try {
				const editorStore = window.wp.data.select('core/editor');
				if (editorStore && typeof editorStore.getEditedPostAttribute === 'function') {
					const gbTitle = editorStore.getEditedPostAttribute('title');
					if (typeof gbTitle === 'string') {
						return gbTitle;
					}
				}
			} catch (e) {
				// Fallback DOM ci-dessous
			}
		}

		const wpTitle = document.getElementById('title') || document.querySelector('.editor-post-title__input');
		if (wpTitle) {
			return (typeof wpTitle.value === 'string' ? wpTitle.value : wpTitle.textContent) || '';
		}
		return '';
	}

	function insertTagIntoEditor(tag) {
		// Si l'utilisateur a focalisé un champ classique (titre, extrait, contenu), insérer au curseur.
		if (lastFocusedField && typeof lastFocusedField.value === 'string') {
			const start = typeof lastFocusedField.selectionStart === 'number' ? lastFocusedField.selectionStart : lastFocusedField.value.length;
			const end = typeof lastFocusedField.selectionEnd === 'number' ? lastFocusedField.selectionEnd : lastFocusedField.value.length;
			const before = lastFocusedField.value.slice(0, start);
			const after = lastFocusedField.value.slice(end);
			const sepBefore = before.length > 0 && !/\s$/.test(before) ? ' ' : '';
			const sepAfter = after.length > 0 && !/^\s/.test(after) ? ' ' : '';
			const inserted = sepBefore + tag + sepAfter;
			lastFocusedField.value = before + inserted + after;
			const caret = start + inserted.length;
			lastFocusedField.focus();
			if (typeof lastFocusedField.setSelectionRange === 'function') {
				lastFocusedField.setSelectionRange(caret, caret);
			}
			lastFocusedField.dispatchEvent(new Event('input', { bubbles: true }));
			updateDynamicPreviews();
			return;
		}

		// Sinon, insérer dans le titre Gutenberg si l'éditeur de blocs est actif.
		if (window.wp && window.wp.data && typeof window.wp.data.dispatch === 'function') {
			try {
				const editorSelect = window.wp.data.select('core/editor');
				const editorDispatch = window.wp.data.dispatch('core/editor');
				if (editorSelect && editorDispatch && typeof editorDispatch.editPost === 'function') {
					const curTitle = String(editorSelect.getEditedPostAttribute('title') || '');
					const sep = curTitle.length > 0 && !/\s$/.test(curTitle) ? ' ' : '';
					editorDispatch.editPost({ title: curTitle + sep + tag });
					updateDynamicPreviews();
					return;
				}
			} catch (e) {
				// Fallback classique
			}
		}

		// Fallback éditeur classique (#title).
		const classicTitle = document.getElementById('title');
		if (classicTitle) {
			const cur = classicTitle.value || '';
			const sep = cur.length > 0 && !/\s$/.test(cur) ? ' ' : '';
			classicTitle.value = cur + sep + tag;
			classicTitle.focus();
			classicTitle.dispatchEvent(new Event('input', { bubbles: true }));
			updateDynamicPreviews();
		}
	}

	document.querySelectorAll('[data-cgt-cal-insert-tag]').forEach((btn) => {
		btn.addEventListener('click', () => {
			const tag = btn.getAttribute('data-cgt-cal-insert-tag');
			if (tag) {
				insertTagIntoEditor(tag);
			}
		});
	});

	function daysInMonth(year, month) {
		return new Date(year, month, 0).getDate();
	}

	function parseYmd(ymd) {
		const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || '').trim());
		if (!m) {
			return null;
		}
		return { y: parseInt(m[1], 10), m: parseInt(m[2], 10), d: parseInt(m[3], 10) };
	}

	function formatYmdFr(parts) {
		const dd = String(parts.d).padStart(2, '0');
		const mm = String(parts.m).padStart(2, '0');
		return dd + '/' + mm + '/' + parts.y;
	}

	function ymdToComparable(parts) {
		return (parts.y * 10000) + (parts.m * 100) + parts.d;
	}

	function stepYmd(base, freq, interval, step) {
		if (step <= 0 || freq === 'none') {
			return base;
		}
		if (freq === 'weekly') {
			const dt = new Date(base.y, base.m - 1, base.d + (step * interval * 7));
			return { y: dt.getFullYear(), m: dt.getMonth() + 1, d: dt.getDate() };
		}
		if (freq === 'monthly') {
			const totalMonths = ((base.y * 12) + (base.m - 1)) + (step * interval);
			const ty = Math.floor(totalMonths / 12);
			const tm = (totalMonths % 12) + 1;
			const td = Math.min(base.d, daysInMonth(ty, tm));
			return { y: ty, m: tm, d: td };
		}
		if (freq === 'yearly') {
			const ty = base.y + (step * interval);
			const td = Math.min(base.d, daysInMonth(ty, base.m));
			return { y: ty, m: base.m, d: td };
		}
		return base;
	}

	function formatYmdIso(parts) {
		return parts.y + '-' + String(parts.m).padStart(2, '0') + '-' + String(parts.d).padStart(2, '0');
	}

	function parseExdatesSet(raw) {
		const set = new Set();
		String(raw || '').split(/[\s,;]+/).forEach((tok) => {
			if (/^\d{4}-\d{2}-\d{2}$/.test(tok)) {
				set.add(tok);
			}
		});
		return set;
	}

	function computeNextOccurrenceYmd() {
		const now = new Date();
		const today = { y: now.getFullYear(), m: now.getMonth() + 1, d: now.getDate() };
		const base = parseYmd(startDateEl ? startDateEl.value : '') || today;
		const freq = recFreqEl ? recFreqEl.value : 'none';
		const interval = Math.max(1, Math.min(99, parseInt(recIntervalEl ? recIntervalEl.value : '1', 10) || 1));
		const until = parseYmd(recUntilEl ? recUntilEl.value : '');
		const count = Math.max(0, Math.min(500, parseInt(recCountEl ? recCountEl.value : '0', 10) || 0));
		const exdates = parseExdatesSet(recExdatesEl ? recExdatesEl.value : '');

		if (freq === 'none') {
			return base;
		}
		if (ymdToComparable(base) >= ymdToComparable(today) && !exdates.has(formatYmdIso(base))) {
			return base;
		}

		const target = (until && ymdToComparable(until) < ymdToComparable(today)) ? until : today;
		let step = 0;
		if (ymdToComparable(target) > ymdToComparable(base)) {
			if (freq === 'yearly') {
				step = Math.max(0, Math.floor((target.y - base.y) / interval) - 1);
			} else if (freq === 'monthly') {
				const diffM = ((target.y - base.y) * 12) + (target.m - base.m);
				step = Math.max(0, Math.floor(diffM / interval) - 1);
			} else if (freq === 'weekly') {
				const d1 = new Date(base.y, base.m - 1, base.d).getTime();
				const d2 = new Date(target.y, target.m - 1, target.d).getTime();
				step = Math.max(0, Math.floor((d2 - d1) / (86400000 * 7 * interval)) - 1);
			}
		}
		if (count > 0 && step >= count) {
			step = Math.max(0, count - 1);
		}

		let last = base;
		for (let i = 0; i < 400; i++) {
			if (count > 0 && step >= count) {
				return last;
			}
			const candidate = stepYmd(base, freq, interval, step);
			if (until && ymdToComparable(candidate) > ymdToComparable(until)) {
				return last;
			}
			if (!exdates.has(formatYmdIso(candidate))) {
				last = candidate;
				if (ymdToComparable(candidate) >= ymdToComparable(today)) {
					return candidate;
				}
			}
			step++;
		}
		return last;
	}

	function formatOrdinalFr(n, feminine) {
		if (n <= 0) {
			return '';
		}
		if (n === 1) {
			return feminine ? '1re' : '1er';
		}
		return String(n) + 'e';
	}

	function resolveDynamicTagsJs(text, occYear, originYear) {
		if (!text || text.indexOf('{') === -1) {
			return (text || '').trim();
		}

		const delta = occYear - originYear;
		let out = String(text);

		if (delta <= 0) {
			out = out.replace(/(^|[\r\n(\[>])[ \t]*\{(?:anniv|anniv_f|ans)\}[ \t]+/g, '$1');
			out = out.replace(/[ \t]+\{(?:anniv|anniv_f|ans)\}(?=[.,;:!?\)\]<]|[\r\n]|$)/g, '');
			out = out.replace(/[ \t]+\{(?:anniv|anniv_f|ans)\}[ \t]+/g, ' ');
			out = out
				.replace(/\{anniv\}/g, '')
				.replace(/\{anniv_f\}/g, '')
				.replace(/\{ans\}/g, '')
				.replace(/\{origine\}/g, String(originYear))
				.replace(/\{annee\}/g, String(occYear))
				.replace(/[ \t]{2,}/g, ' ');
		} else {
			out = out
				.replace(/\{anniv\}/g, formatOrdinalFr(delta, false))
				.replace(/\{anniv_f\}/g, formatOrdinalFr(delta, true))
				.replace(/\{ans\}/g, String(delta))
				.replace(/\{origine\}/g, String(originYear))
				.replace(/\{annee\}/g, String(occYear));
		}

		return out.trim();
	}

	function toggleRecurrenceExtras() {
		if (!recFreqEl) {
			return;
		}
		const isNone = recFreqEl.value === 'none';
		recExtraEls.forEach((el) => {
			el.hidden = isNone;
		});
	}

	if (recFreqEl) {
		toggleRecurrenceExtras();
		recFreqEl.addEventListener('change', () => {
			toggleRecurrenceExtras();
			updateDynamicPreviews();
		});
	}
	if (recIntervalEl) {
		recIntervalEl.addEventListener('input', updateDynamicPreviews);
	}
	if (recUntilEl) {
		recUntilEl.addEventListener('change', updateDynamicPreviews);
	}
	if (recCountEl) {
		recCountEl.addEventListener('input', updateDynamicPreviews);
	}
	if (recExdatesEl) {
		recExdatesEl.addEventListener('input', updateDynamicPreviews);
	}
	if (originYearEl) {
		originYearEl.addEventListener('input', updateDynamicPreviews);
	}

	/* 3. Remplissage rapide des lieux favoris */
	const locNameEl = document.getElementById('cgt_cal_location_name');
	const locAddrEl = document.getElementById('cgt_cal_location_address');
	const locMapEl = document.getElementById('cgt_cal_location_map_url');
	document.querySelectorAll('[data-cgt-cal-preset-loc]').forEach((btn) => {
		btn.addEventListener('click', () => {
			try {
				const data = JSON.parse(btn.getAttribute('data-cgt-cal-preset-loc') || '{}');
				if (locNameEl) locNameEl.value = data.name || '';
				if (locAddrEl) locAddrEl.value = data.address || '';
				if (locMapEl) locMapEl.value = data.map_url || '';
				updatePushPreview();
			} catch (e) {
				// Ignore JSON invalide
			}
		});
	});

	/* 4. Interrupteurs de panneaux (Document joint) */
	document.querySelectorAll('[data-cgt-cal-toggle]').forEach((checkbox) => {
		const targetId = checkbox.getAttribute('data-cgt-cal-toggle');
		const panel = targetId ? document.getElementById(targetId) : null;
		if (!panel) {
			return;
		}
		checkbox.addEventListener('change', () => {
			panel.hidden = !checkbox.checked;
		});
	});

	/* 5. Panneaux conditionnels par radio */
	document.querySelectorAll('[data-cgt-cal-radio-group]').forEach((radio) => {
		radio.addEventListener('change', () => {
			const group = radio.getAttribute('data-cgt-cal-radio-group');
			const val = radio.value;
			document.querySelectorAll('[data-cgt-cal-radio-panel^="' + group + ':"]').forEach((panel) => {
				const expected = panel.getAttribute('data-cgt-cal-radio-panel') === (group + ':' + val);
				panel.hidden = !expected;
			});
		});
	});

	/* 6. Sélecteur de fichier Médiathèque WordPress */
	if (typeof wp !== 'undefined' && wp.media) {
		document.querySelectorAll('[data-cgt-cal-file-select]').forEach((btn) => {
			btn.addEventListener('click', (event) => {
				event.preventDefault();
				const targetId = btn.getAttribute('data-cgt-cal-file-select');
				const inputEl = document.getElementById(targetId);
				const nameEl = document.getElementById('cgt_cal_attachment_file_name');

				const frame = wp.media({
					title: 'Choisir un document joint (tract PDF, image…)',
					button: { text: 'Utiliser ce fichier' },
					multiple: false,
				});

				frame.on('select', () => {
					const att = frame.state().get('selection').first().toJSON();
					if (inputEl && att.id) {
						inputEl.value = String(att.id);
					}
					if (nameEl) {
						nameEl.textContent = att.filename || att.title || 'Fichier sélectionné';
					}
				});

				frame.open();
			});
		});

		document.querySelectorAll('[data-cgt-cal-file-clear]').forEach((btn) => {
			btn.addEventListener('click', (event) => {
				event.preventDefault();
				const targetId = btn.getAttribute('data-cgt-cal-file-clear');
				const inputEl = document.getElementById(targetId);
				const nameEl = document.getElementById('cgt_cal_attachment_file_name');
				if (inputEl) inputEl.value = '0';
				if (nameEl) nameEl.textContent = 'Aucun fichier choisi';
			});
		});
	}

	/* 7. Aperçus en direct (Titre d'anniversaire + Notification Push) */
	const previewBox = document.querySelector('[data-cgt-cal-push-preview]');

	function getResolvedTitleContext() {
		const nextOcc = computeNextOccurrenceYmd();
		const baseStart = parseYmd(startDateEl ? startDateEl.value : '') || nextOcc;
		const parsedOrigin = parseInt(originYearEl ? originYearEl.value : '', 10);
		const originYear = (parsedOrigin >= 1000 && parsedOrigin <= 2999) ? parsedOrigin : baseStart.y;
		const rawTitle = getEventTitleRaw().trim() || 'Mobilisation CGT';
		const resolvedTitle = resolveDynamicTagsJs(rawTitle, nextOcc.y, originYear) || rawTitle;

		return {
			nextOcc: nextOcc,
			originYear: originYear,
			resolvedTitle: resolvedTitle,
		};
	}

	function updateAnnivPreview() {
		if (!annivPreviewBox) {
			return;
		}
		const ctx = getResolvedTitleContext();
		const dateEl = annivPreviewBox.querySelector('[data-cgt-cal-anniv-next-date]');
		const titleEl = annivPreviewBox.querySelector('[data-cgt-cal-anniv-title]');

		if (dateEl) {
			dateEl.textContent = formatYmdFr(ctx.nextOcc);
		}
		if (titleEl) {
			titleEl.textContent = ctx.resolvedTitle;
		}
	}

	function updatePushPreview() {
		if (!previewBox) {
			return;
		}
		const ctx = getResolvedTitleContext();
		const titleOut = previewBox.querySelector('[data-cgt-cal-preview-title]');
		const bodyOut = previewBox.querySelector('[data-cgt-cal-preview-body]');
		const loc = (locNameEl && locNameEl.value.trim()) ? locNameEl.value.trim() : 'Foix / Haute-Ariège';
		const dateStr = formatYmdFr(ctx.nextOcc);

		const tTpl = previewBox.getAttribute('data-title-tpl') || 'CGT FHA : {title}';
		const bTpl = previewBox.getAttribute('data-body-tpl') || '{date} — {location}';

		if (titleOut) {
			titleOut.textContent = tTpl.replace('{title}', ctx.resolvedTitle).replace('{date}', dateStr).replace('{location}', loc);
		}
		if (bodyOut) {
			bodyOut.textContent = bTpl.replace('{title}', ctx.resolvedTitle).replace('{date}', dateStr).replace('{location}', loc);
		}
	}

	function updateDynamicPreviews() {
		updateAnnivPreview();
		updatePushPreview();
	}

	if (annivPreviewBox || previewBox) {
		updateDynamicPreviews();
		if (locNameEl) locNameEl.addEventListener('input', updatePushPreview);
		const classicTitle = document.getElementById('title');
		if (classicTitle) classicTitle.addEventListener('input', updateDynamicPreviews);

		if (window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function') {
			let lastGbTitle = null;
			window.wp.data.subscribe(() => {
				const cur = getEventTitleRaw();
				if (cur !== lastGbTitle) {
					lastGbTitle = cur;
					updateDynamicPreviews();
				}
			});
		}
	}

	/* 8. Onglets de la page Réglages + table dynamique des lieux favoris */
	const tabButtons = document.querySelectorAll('[data-cgt-cal-tab]');
	const tabPanels = document.querySelectorAll('[data-cgt-cal-panel]');
	const activeTabInput = document.querySelector('input[name="cgt_cal_active_tab"]');

	tabButtons.forEach((btn) => {
		btn.addEventListener('click', (event) => {
			event.preventDefault();
			const tab = btn.getAttribute('data-cgt-cal-tab');
			tabButtons.forEach((b) => b.classList.toggle('nav-tab-active', b === btn));
			tabPanels.forEach((p) => {
				p.hidden = p.getAttribute('data-cgt-cal-panel') !== tab;
			});
			if (activeTabInput && tab) {
				activeTabInput.value = tab;
			}
		});
	});

	const locRowsBody = document.querySelector('[data-cgt-cal-loc-rows]');
	const addLocBtn = document.querySelector('[data-cgt-cal-add-loc]');

	if (locRowsBody) {
		locRowsBody.addEventListener('click', (event) => {
			if (event.target && event.target.hasAttribute('data-cgt-cal-remove-loc')) {
				const tr = event.target.closest('tr');
				if (tr) tr.remove();
			}
		});
	}

	if (addLocBtn && locRowsBody) {
		addLocBtn.addEventListener('click', () => {
			const idx = Date.now();
			const tr = document.createElement('tr');
			tr.innerHTML =
				'<td><input type="text" class="widefat" name="preset_locations[' + idx + '][name]" value="" placeholder="Nom du lieu" /></td>' +
				'<td><input type="text" class="widefat" name="preset_locations[' + idx + '][address]" value="" placeholder="Adresse" /></td>' +
				'<td><input type="url" class="widefat" name="preset_locations[' + idx + '][map_url]" value="" placeholder="https://..." /></td>' +
				'<td><button type="button" class="button-link-delete" data-cgt-cal-remove-loc>Supprimer</button></td>';
			locRowsBody.appendChild(tr);
		});
	}
})();
