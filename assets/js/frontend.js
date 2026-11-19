/**
 * Scripts Front-office Vanilla ES6 — Extension cgt-wp-calendar
 * Filtrage instantané, vue colonnes/liste, modale vignette accessible,
 * formulaire d'inscription AJAX et copie de lien.
 */
(function () {
	'use strict';

	const cfg = window.cgtCalFront || {};
	const i18n = cfg.i18n || {};

	/**
	 * Normalise une chaîne pour recherche insensible aux accents et à la casse.
	 */
	const normalizeText = (value) => {
		return (value || '')
			.toString()
			.toLowerCase()
			.normalize('NFD')
			.replace(/[\u0300-\u036f]/g, '');
	};

	const modal = document.getElementById('cgt-cal-modal');
	const modalBody = modal ? modal.querySelector('[data-cgt-cal-modal-body]') : null;
	const modalClose = modal ? modal.querySelector('[data-cgt-cal-close]') : null;
	let lastTrigger = null;

	/**
	 * Initialise les boutons et formulaires d'inscription dans un conteneur donné (modale ou page unitaire).
	 */
	const bindVignetteInteractions = (root) => {
		if (!root) {
			return;
		}

		root.querySelectorAll('[data-cgt-cal-reg-toggle]').forEach((btn) => {
			if (btn.dataset.cgtBound === '1') {
				return;
			}
			btn.dataset.cgtBound = '1';

			btn.addEventListener('click', () => {
				const wrap = btn.closest('.cgt-cal-reg-internal');
				const form = wrap ? wrap.querySelector('[data-cgt-cal-reg-form]') : null;
				if (!form) {
					return;
				}
				const isHidden = form.hasAttribute('hidden');
				if (isHidden) {
					form.removeAttribute('hidden');
					btn.setAttribute('aria-expanded', 'true');
					const firstInput = form.querySelector('input[name="full_name"]');
					if (firstInput) {
						firstInput.focus();
					}
				} else {
					form.setAttribute('hidden', '');
					btn.setAttribute('aria-expanded', 'false');
				}
			});
		});

		root.querySelectorAll('[data-cgt-cal-reg-form]').forEach((form) => {
			if (form.dataset.cgtBound === '1') {
				return;
			}
			form.dataset.cgtBound = '1';

			form.addEventListener('submit', async (event) => {
				event.preventDefault();

				const feedback = form.querySelector('[data-cgt-cal-reg-feedback]');
				const submitBtn = form.querySelector('button[type="submit"]');
				const originalBtnText = submitBtn ? submitBtn.textContent : '';

				if (!cfg.ajaxUrl || !cfg.nonce) {
					return;
				}

				if (feedback) {
					feedback.className = 'cgt-cal-reg-feedback';
					feedback.textContent = '';
				}
				if (submitBtn) {
					submitBtn.disabled = true;
					submitBtn.textContent = i18n.sending || 'Envoi en cours…';
				}

				try {
					const formData = new FormData(form);
					formData.append('action', 'cgt_cal_register');
					formData.append('nonce', cfg.nonce);

					const response = await fetch(cfg.ajaxUrl, {
						method: 'POST',
						body: formData,
						credentials: 'same-origin',
					});

					const json = await response.json();
					if (json && json.success) {
						if (feedback) {
							feedback.className = 'cgt-cal-reg-feedback is-success';
							feedback.textContent = (json.data && json.data.message) ? json.data.message : 'Inscription enregistrée.';
						}

						const wrap = form.closest('.cgt-cal-reg-internal');
						const seatsEl = wrap ? wrap.querySelector('[data-cgt-cal-seats]') : null;
						if (seatsEl && json.data && typeof json.data.remaining_seats === 'number') {
							seatsEl.textContent = json.data.remaining_seats + ' ' + (i18n.seatsRemaining || 'place(s) restante(s)');
						}

						form.reset();
					} else {
						const errMsg = (json && json.data && json.data.message) ? json.data.message : (i18n.errorGeneric || 'Erreur.');
						if (feedback) {
							feedback.className = 'cgt-cal-reg-feedback is-error';
							feedback.textContent = errMsg;
						}
					}
				} catch (err) {
					if (feedback) {
						feedback.className = 'cgt-cal-reg-feedback is-error';
						feedback.textContent = i18n.errorGeneric || 'Erreur réseau.';
					}
				} finally {
					if (submitBtn) {
						submitBtn.disabled = false;
						submitBtn.textContent = originalBtnText;
					}
				}
			});
		});
	};

	/**
	 * Ouvre la vignette complète dans la modale native <dialog>.
	 */
	const openEventModal = (eventId, triggerEl) => {
		if (!modal || !modalBody) {
			return false;
		}
		const tpl = document.getElementById('cgt-cal-vignette-' + eventId);
		if (!tpl || !tpl.content) {
			return false;
		}

		lastTrigger = triggerEl || null;
		modalBody.replaceChildren(tpl.content.cloneNode(true));
		bindVignetteInteractions(modalBody);

		if (typeof modal.showModal === 'function') {
			modal.showModal();
		} else {
			modal.setAttribute('open', '');
		}

		if (modalClose) {
			modalClose.focus();
		}

		return true;
	};

	const closeEventModal = () => {
		if (!modal) {
			return;
		}
		if (typeof modal.close === 'function' && modal.open) {
			modal.close();
		} else {
			modal.removeAttribute('open');
		}
		if (lastTrigger && typeof lastTrigger.focus === 'function') {
			lastTrigger.focus();
		}
	};

	if (modal && modalClose) {
		modalClose.addEventListener('click', closeEventModal);
		modal.addEventListener('click', (event) => {
			if (event.target === modal) {
				closeEventModal();
			}
		});
		modal.addEventListener('close', () => {
			if (lastTrigger && typeof lastTrigger.focus === 'function') {
				lastTrigger.focus();
			}
		});
	}

	/* Initialisation des conteneurs calendrier et filtres instantanés */
	document.querySelectorAll('[data-cgt-cal-app]').forEach((app) => {
		let activeType = '';
		let activeAudience = '';
		let activeSearch = '';

		const cards = Array.from(app.querySelectorAll('[data-cgt-cal-card]'));
		const cols = Array.from(app.querySelectorAll('[data-cgt-cal-col]'));
		const noResultsEl = app.querySelector('[data-cgt-cal-no-results]');

		const applyFilters = () => {
			let totalVisible = 0;

			cards.forEach((card) => {
				const types = (card.getAttribute('data-types') || '').split(',').filter(Boolean);
				const audience = card.getAttribute('data-audience') || '';
				const blob = normalizeText(card.getAttribute('data-search') || '');

				const matchType = !activeType || types.includes(activeType);
				const matchAudience = !activeAudience || audience === activeAudience;
				const matchSearch = !activeSearch || blob.includes(activeSearch);
				const visible = matchType && matchAudience && matchSearch;

				card.hidden = !visible;
				if (visible) {
					totalVisible++;
				}
			});

			cols.forEach((col) => {
				const colCards = Array.from(col.querySelectorAll('[data-cgt-cal-card]'));
				const visibleInCol = colCards.filter((c) => !c.hidden).length;
				const countBadge = col.querySelector('[data-cgt-cal-col-count]');
				const emptyFilterMsg = col.querySelector('[data-cgt-cal-col-empty]');

				if (countBadge) {
					countBadge.textContent = String(visibleInCol);
				}
				if (emptyFilterMsg) {
					emptyFilterMsg.hidden = !(colCards.length > 0 && visibleInCol === 0);
				}
			});

			if (noResultsEl && cards.length > 0) {
				noResultsEl.hidden = totalVisible > 0;
			}
		};

		/* Bascule Colonnes / Liste */
		const viewBtns = app.querySelectorAll('[data-cgt-cal-view]');
		if (viewBtns.length) {
			try {
				const savedView = window.sessionStorage ? window.sessionStorage.getItem('cgt_cal_view') : null;
				if (savedView === 'columns' || savedView === 'list') {
					app.setAttribute('data-view', savedView);
					viewBtns.forEach((b) => {
						const active = b.getAttribute('data-cgt-cal-view') === savedView;
						b.classList.toggle('is-active', active);
						b.setAttribute('aria-pressed', active ? 'true' : 'false');
					});
				}
			} catch (e) {
				// Ignore si sessionStorage est restreint
			}

			viewBtns.forEach((btn) => {
				btn.addEventListener('click', () => {
					const mode = btn.getAttribute('data-cgt-cal-view') || 'columns';
					app.setAttribute('data-view', mode);
					viewBtns.forEach((b) => {
						const active = b === btn;
						b.classList.toggle('is-active', active);
						b.setAttribute('aria-pressed', active ? 'true' : 'false');
					});
					try {
						if (window.sessionStorage) {
							window.sessionStorage.setItem('cgt_cal_view', mode);
						}
					} catch (e) {
						// Ignore
					}
				});
			});
		}

		/* Filtre par type */
		const typePills = app.querySelectorAll('[data-cgt-cal-filter-type]');
		typePills.forEach((pill) => {
			if (pill.classList.contains('is-active')) {
				activeType = pill.getAttribute('data-cgt-cal-filter-type') || '';
			}
			pill.addEventListener('click', () => {
				activeType = pill.getAttribute('data-cgt-cal-filter-type') || '';
				typePills.forEach((p) => p.classList.toggle('is-active', p === pill));
				applyFilters();
			});
		});

		/* Filtre par public */
		const audienceSelect = app.querySelector('[data-cgt-cal-filter-audience]');
		if (audienceSelect) {
			audienceSelect.addEventListener('change', () => {
				activeAudience = audienceSelect.value || '';
				applyFilters();
			});
		}

		/* Recherche texte */
		const searchInput = app.querySelector('[data-cgt-cal-filter-search]');
		if (searchInput) {
			searchInput.addEventListener('input', () => {
				activeSearch = normalizeText(searchInput.value.trim());
				applyFilters();
			});
		}

		/* Ouverture modale vignette au clic sur une carte */
		cards.forEach((card) => {
			card.addEventListener('click', (event) => {
				if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
					return;
				}
				const eventId = card.getAttribute('data-event-id');
				if (!eventId) {
					return;
				}
				const link = card.querySelector('[data-cgt-cal-open]');
				if (openEventModal(eventId, link || card)) {
					event.preventDefault();
				}
			});
		});

		if (activeType) {
			applyFilters();
		}
	});

	/* Vignette rendue directement sur single-event.php */
	bindVignetteInteractions(document);

	/* Bouton Copier le lien sur single-event.php */
	document.querySelectorAll('[data-cgt-cal-copy-url]').forEach((btn) => {
		btn.addEventListener('click', async () => {
			const url = btn.getAttribute('data-cgt-cal-copy-url');
			if (!url || !navigator.clipboard) {
				return;
			}
			try {
				await navigator.clipboard.writeText(url);
				const original = btn.textContent;
				btn.textContent = i18n.copied || 'Lien copié !';
				setTimeout(() => {
					btn.textContent = original;
				}, 2200);
			} catch (e) {
				// Ignore silencieusement
			}
		});
	});
})();
