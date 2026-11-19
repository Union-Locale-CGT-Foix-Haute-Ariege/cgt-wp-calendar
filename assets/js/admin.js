/**
 * Scripts Administration Vanilla ES6 — Extension cgt-wp-calendar
 * Lieux favoris en 1 clic, sélecteur média WordPress, onglets réglages et aperçu Push.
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
			updatePushPreview();
		});
	}

	/* 2. Remplissage rapide des lieux favoris */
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

	/* 3. Interrupteurs de panneaux (Document joint / Inscriptions) */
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

	/* 4. Panneaux conditionnels par radio */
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

	/* 5. Sélecteur de fichier Médiathèque WordPress */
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

	/* 6. Aperçu en direct de la notification Push */
	const previewBox = document.querySelector('[data-cgt-cal-push-preview]');
	function updatePushPreview() {
		if (!previewBox) {
			return;
		}
		const titleOut = previewBox.querySelector('[data-cgt-cal-preview-title]');
		const bodyOut = previewBox.querySelector('[data-cgt-cal-preview-body]');
		const wpTitle = document.getElementById('title') || document.querySelector('.editor-post-title__input');
		const eventTitle = (wpTitle && (wpTitle.value || wpTitle.textContent)) ? (wpTitle.value || wpTitle.textContent).trim() : 'Mobilisation CGT';
		const loc = (locNameEl && locNameEl.value.trim()) ? locNameEl.value.trim() : 'Foix / Haute-Ariège';
		const dateStr = (startDateEl && startDateEl.value) ? startDateEl.value : 'Prochainement';

		const tTpl = previewBox.getAttribute('data-title-tpl') || 'CGT FHA : {title}';
		const bTpl = previewBox.getAttribute('data-body-tpl') || '{date} — {location}';

		if (titleOut) {
			titleOut.textContent = tTpl.replace('{title}', eventTitle).replace('{date}', dateStr).replace('{location}', loc);
		}
		if (bodyOut) {
			bodyOut.textContent = bTpl.replace('{title}', eventTitle).replace('{date}', dateStr).replace('{location}', loc);
		}
	}

	if (previewBox) {
		updatePushPreview();
		if (locNameEl) locNameEl.addEventListener('input', updatePushPreview);
		const classicTitle = document.getElementById('title');
		if (classicTitle) classicTitle.addEventListener('input', updatePushPreview);
	}

	/* 7. Onglets de la page Réglages + table dynamique des lieux favoris */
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
