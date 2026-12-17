/**
 * Capacitamente IA — Interactive Cascade Lesson Player & Sequential Curriculum Lock
 * Built for LearnPress 4.5.1 + Course Builder 3.7.1.
 */
(function () {
	'use strict';

	var cfg = window.capIaCoursePlayer || null;
	if (!cfg) return;

	var toastTimer = null;
	function showToast(msg) {
		var el = document.getElementById('cap-seq-toast');
		if (!el) {
			el = document.createElement('div');
			el.id = 'cap-seq-toast';
			el.className = 'cap-seq-toast';
			document.body.appendChild(el);
		}
		el.textContent = msg;
		el.classList.add('is-visible');
		if (toastTimer) clearTimeout(toastTimer);
		toastTimer = setTimeout(function () {
			el.classList.remove('is-visible');
		}, 4200);
	}

	function setCookie(name, value, hours) {
		var d = new Date();
		d.setTime(d.getTime() + (hours || 8) * 3600 * 1000);
		document.cookie = name + '=' + encodeURIComponent(value) + ';path=/;SameSite=Lax;expires=' + d.toUTCString();
	}

	function getCurrentItemId() {
		if (cfg.currentItemId && parseInt(cfg.currentItemId, 10) > 0) {
			return parseInt(cfg.currentItemId, 10);
		}
		var activeLi = document.querySelector('#popup-sidebar .course-curriculum li.course-item.current[data-item-id]');
		if (activeLi) {
			return parseInt(activeLi.getAttribute('data-item-id'), 10) || 0;
		}
		var inputId = document.querySelector('form[name="learn-press-form-complete-lesson"] input[name="id"]');
		if (inputId && inputId.value) {
			return parseInt(inputId.value, 10) || 0;
		}
		return 0;
	}

	function isItemCompletedInDomOrServer(itemId) {
		if (!itemId) return false;
		var items = Array.isArray(cfg.items) ? cfg.items : [];
		for (var i = 0; i < items.length; i++) {
			if (parseInt(items[i].id, 10) === itemId && items[i].completed) {
				return true;
			}
		}
		var li = document.querySelector('li.course-item[data-item-id="' + itemId + '"]');
		if (li) {
			var ico = li.querySelector('.course-item-ico');
			if (ico) {
				if (li.getAttribute('data-item-type') === 'lp_quiz') {
					return ico.classList.contains('passed') && !ico.classList.contains('failed');
				}
				if (ico.classList.contains('completed') || ico.classList.contains('passed')) {
					return true;
				}
			}
		}
		return false;
	}

	function findItemMeta(itemId) {
		var items = Array.isArray(cfg.items) ? cfg.items : [];
		for (var i = 0; i < items.length; i++) {
			if (parseInt(items[i].id, 10) === itemId) {
				return { item: items[i], index: i };
			}
		}
		return null;
	}

	/* ======================================================================
	   1. Admin Preview Mode Bar (lets admins test student lock or unlock all)
	   ====================================================================== */
	function renderAdminPreviewBar() {
		if (!cfg.isAdmin || !cfg.sequentialEnabled) return;
		var host = document.querySelector('#learn-press-content-item .content-item-description') || document.querySelector('#learn-press-content-item');
		if (!host || document.getElementById('cap-admin-preview-bar')) return;

		var bar = document.createElement('div');
		bar.id = 'cap-admin-preview-bar';
		bar.className = 'cap-admin-preview-bar' + (cfg.adminUnlocked ? ' is-unlocked' : '');
		bar.innerHTML = cfg.adminUnlocked
			? '<span>🔓 <strong>Modo Administrador (navegación libre):</strong> los bloqueos secuenciales están desactivados solo para ti.</span>' +
				'<button type="button" class="cap-admin-preview-btn" data-toggle-admin-lock="0">Probar como Estudiante</button>'
			: '<span>👁️ <strong>Vista Estudiante activa:</strong> estás probando la cascada y el bloqueo secuencial tal como lo ven tus alumnos.</span>' +
				'<button type="button" class="cap-admin-preview-btn" data-toggle-admin-lock="1">Desbloquear todo (Admin)</button>';

		host.parentNode.insertBefore(bar, host);

		bar.querySelector('[data-toggle-admin-lock]').addEventListener('click', function () {
			var nextVal = this.getAttribute('data-toggle-admin-lock');
			setCookie(cfg.adminCookieName || 'cap_ia_admin_preview_unlock', nextVal, 8);
			window.location.reload();
		});
	}

	/* ======================================================================
	   2. Interactive Cascade Lesson Engine
	   ====================================================================== */
	function initCascadeLesson() {
		var container = document.querySelector('.cap-cascade-lesson[data-cap-cascade="1"]');
		if (!container || container.dataset.capCascadeInit === '1') return;
		container.dataset.capCascadeInit = '1';

		var steps = Array.prototype.slice.call(container.querySelectorAll('.cap-step'));
		if (!steps.length) return;

		var itemId = getCurrentItemId();
		var storageKey = 'cap_cascade_' + (cfg.userId || 0) + '_' + (cfg.courseId || 0) + '_' + itemId;
		var alreadyCompletedLP = isItemCompletedInDomOrServer(itemId);
		var bypassLock = !!(cfg.isAdmin && cfg.adminUnlocked);

		// Restore progress from server + localStorage.
		var maxUnlocked = 0;
		var readingDone = false;

		if (cfg.savedSteps && itemId && cfg.savedSteps[itemId]) {
			maxUnlocked = Math.max(maxUnlocked, parseInt(cfg.savedSteps[itemId].step, 10) || 0);
			if (cfg.savedSteps[itemId].done) readingDone = true;
		}

		try {
			var localRaw = window.localStorage.getItem(storageKey);
			if (localRaw) {
				var parsed = JSON.parse(localRaw);
				if (parsed && typeof parsed.step === 'number') {
					maxUnlocked = Math.max(maxUnlocked, parsed.step);
				}
				if (parsed && parsed.done) readingDone = true;
			}
		} catch (e) { /* ignore storage errors */ }

		if (alreadyCompletedLP || bypassLock) {
			maxUnlocked = steps.length - 1;
			readingDone = true;
		}

		if (maxUnlocked >= steps.length) {
			maxUnlocked = steps.length - 1;
		}

		// Build sticky top Progress Rail.
		var rail = document.createElement('div');
		rail.className = 'cap-cascade-rail';
		rail.innerHTML =
			'<div class="cap-cascade-rail-top">' +
				'<span class="cap-cascade-rail-title">📖 Recorrido didáctico en cascada</span>' +
				'<span class="cap-cascade-rail-pct" id="cap-cascade-pct">0%</span>' +
			'</div>' +
			'<div class="cap-cascade-bar-track"><div class="cap-cascade-bar-fill" id="cap-cascade-bar"></div></div>' +
			'<div class="cap-cascade-pills" id="cap-cascade-pills"></div>';
		container.parentNode.insertBefore(rail, container);

		var pillsHost = rail.querySelector('#cap-cascade-pills');
		var pctEl = rail.querySelector('#cap-cascade-pct');
		var barEl = rail.querySelector('#cap-cascade-bar');

		// Prepare each step card with status tag, lock banner, and interactive footer button.
		steps.forEach(function (step, idx) {
			var head = step.querySelector('.cap-step-head');
			var tag = document.createElement('span');
			tag.className = 'cap-step-status-tag';
			if (head) head.appendChild(tag);

			var lockBanner = document.createElement('div');
			lockBanner.className = 'cap-step-lock-banner';
			lockBanner.textContent = '🔒 Lee y confirma la sección anterior para desbloquear este contenido.';
			step.appendChild(lockBanner);

			var footer = document.createElement('div');
			footer.className = 'cap-step-footer';
			var isLast = (idx === steps.length - 1);
			var nextCode = !isLast ? (steps[idx + 1].getAttribute('data-step-code') || ('Sección ' + (idx + 2))) : '';

			var hint = document.createElement('span');
			hint.className = 'cap-step-hint';
			hint.textContent = isLast
				? 'Al confirmar la lectura final se habilitará el botón COMPLETAR de LearnPress.'
				: 'Lee atentamente esta sección para avanzar al siguiente bloque.';

			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'cap-step-next-btn' + (isLast ? ' is-finish' : '');
			btn.dataset.stepBtn = String(idx);
			btn.textContent = isLast
				? '✓ Finalizar lectura de la lección'
				: ('He leído esta sección → Continuar a ' + nextCode);

			footer.appendChild(hint);
			footer.appendChild(btn);
			step.appendChild(footer);
		});

		// Gate the LearnPress "COMPLETAR" button until readingDone === true.
		var completeForm = document.querySelector('form[name="learn-press-form-complete-lesson"]');
		var completeBtn = completeForm ? completeForm.querySelector('button.lp-btn-complete-item, button.button-complete-lesson') : null;
		var gateBanner = null;
		if (completeForm && completeBtn) {
			gateBanner = document.createElement('div');
			gateBanner.className = 'cap-complete-gate';
			completeForm.parentNode.insertBefore(gateBanner, completeForm);
		}

		function persistProgress() {
			try {
				window.localStorage.setItem(storageKey, JSON.stringify({ step: maxUnlocked, done: readingDone ? 1 : 0 }));
			} catch (e) { /* ignore */ }

			if (cfg.userId && itemId && cfg.ajaxUrl && cfg.nonce) {
				var fd = new FormData();
				fd.append('action', 'cap_ia_save_cascade_step');
				fd.append('nonce', cfg.nonce);
				fd.append('course_id', String(cfg.courseId || 0));
				fd.append('item_id', String(itemId));
				fd.append('step_index', String(maxUnlocked));
				fd.append('reading_done', readingDone ? '1' : '0');
				fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd }).catch(function () {});
			}
		}

		var countdownTimers = {};
		function armReadingCooldown(idx, btn) {
			if (alreadyCompletedLP || bypassLock || readingDone || idx < maxUnlocked) {
				btn.disabled = false;
				return;
			}
			var waitSec = parseInt(cfg.readingWaitSec, 10);
			if (isNaN(waitSec) || waitSec <= 0) {
				btn.disabled = false;
				return;
			}
			if (btn.dataset.cooldownDone === '1') {
				btn.disabled = false;
				return;
			}
			if (countdownTimers[idx]) return;

			var origLabel = btn.textContent;
			var remaining = waitSec;
			btn.disabled = true;
			btn.textContent = '📖 Leyendo sección... (' + remaining + 's)';

			countdownTimers[idx] = setInterval(function () {
				remaining--;
				if (remaining <= 0) {
					clearInterval(countdownTimers[idx]);
					delete countdownTimers[idx];
					btn.dataset.cooldownDone = '1';
					btn.disabled = false;
					btn.textContent = origLabel;
				} else {
					btn.textContent = '📖 Leyendo sección... (' + remaining + 's)';
				}
			}, 1000);
		}

		function renderCascadeState(justRevealedIdx) {
			var completedStepsCount = readingDone ? steps.length : maxUnlocked;
			var pct = Math.round((completedStepsCount / steps.length) * 100);
			if (readingDone) pct = 100;

			pctEl.textContent = readingDone ? '✓ 100% leído' : (pct + '% · Paso ' + (maxUnlocked + 1) + ' de ' + steps.length);
			pctEl.classList.toggle('is-done', readingDone);
			barEl.style.width = pct + '%';
			barEl.classList.toggle('is-done', readingDone);

			// Update top step pills.
			pillsHost.innerHTML = '';
			steps.forEach(function (step, idx) {
				var code = step.getAttribute('data-step-code') || String(idx + 1);
				var pill = document.createElement('button');
				pill.type = 'button';
				var isDone = readingDone || idx < maxUnlocked;
				var isActive = !readingDone && idx === maxUnlocked;
				var isLocked = idx > maxUnlocked;

				pill.className = 'cap-cascade-pill' + (isDone ? ' is-done' : (isActive ? ' is-active' : ' is-locked'));
				pill.innerHTML = (isDone ? '✓ ' : (isLocked ? '🔒 ' : '● ')) + code;
				pill.addEventListener('click', function () {
					if (isLocked) {
						showToast('🔒 Completa la lectura de la sección actual antes de saltar a «' + code + '».');
						return;
					}
					step.scrollIntoView({ behavior: 'smooth', block: 'start' });
				});
				pillsHost.appendChild(pill);
			});

			// Update cards.
			steps.forEach(function (step, idx) {
				var isDone = readingDone || idx < maxUnlocked;
				var isActive = !readingDone && idx === maxUnlocked;
				var isLocked = idx > maxUnlocked;

				step.classList.toggle('is-done', isDone);
				step.classList.toggle('is-active', isActive);
				step.classList.toggle('is-locked', isLocked);
				step.classList.toggle('is-just-revealed', idx === justRevealedIdx);

				var tag = step.querySelector('.cap-step-status-tag');
				if (tag) {
					tag.className = 'cap-step-status-tag ' + (isDone ? 'is-done' : (isActive ? 'is-active' : 'is-locked'));
					tag.textContent = isDone ? '✓ Leído' : (isActive ? 'Leyendo ahora' : '🔒 Bloqueado');
				}

				var lockBanner = step.querySelector('.cap-step-lock-banner');
				if (lockBanner) lockBanner.style.display = isLocked ? 'flex' : 'none';

				var footer = step.querySelector('.cap-step-footer');
				var btn = step.querySelector('[data-step-btn]');
				if (footer) {
					footer.style.display = isActive ? 'flex' : 'none';
				}
				if (isActive && btn) {
					armReadingCooldown(idx, btn);
				}
			});

			// Update LearnPress COMPLETAR button lock state.
			if (completeBtn && gateBanner) {
				if (readingDone || alreadyCompletedLP || bypassLock) {
					completeBtn.disabled = false;
					completeBtn.classList.remove('cap-lp-complete-locked');
					completeBtn.classList.add('cap-lp-complete-ready');
					gateBanner.className = 'cap-complete-gate is-ready';
					gateBanner.textContent = alreadyCompletedLP
						? '✓ Esta lección ya fue completada. Puedes repasar cualquier sección cuando quieras.'
						: '✓ ¡Lectura en cascada finalizada! Haz clic en COMPLETAR para registrar tu avance y desbloquear lo siguiente.';
				} else {
					completeBtn.disabled = true;
					completeBtn.classList.add('cap-lp-complete-locked');
					completeBtn.classList.remove('cap-lp-complete-ready');
					gateBanner.className = 'cap-complete-gate is-locked';
					gateBanner.textContent = '🔒 Lee y confirma todas las secciones en cascada (' + maxUnlocked + '/' + steps.length + ') para habilitar el botón COMPLETAR.';
				}
			}
		}

		container.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-step-btn]');
			if (!btn || btn.disabled) return;
			var idx = parseInt(btn.dataset.stepBtn, 10);
			if (isNaN(idx)) return;

			if (idx < steps.length - 1) {
				maxUnlocked = Math.max(maxUnlocked, idx + 1);
				persistProgress();
				renderCascadeState(idx + 1);
				setTimeout(function () {
					steps[idx + 1].scrollIntoView({ behavior: 'smooth', block: 'start' });
				}, 80);
			} else {
				readingDone = true;
				persistProgress();
				renderCascadeState(-1);
				if (completeForm) {
					setTimeout(function () {
						completeForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
					}, 100);
				}
			}
		});

		renderCascadeState(-1);
	}

	/* ======================================================================
	   3. Sequential Curriculum Lock (Sidebar, Overview Tab & Footer Next)
	   ====================================================================== */
	function applySequentialCurriculumLock() {
		if (!cfg.sequentialEnabled) return;
		if (cfg.isAdmin && cfg.adminUnlocked) return;

		var items = Array.isArray(cfg.items) ? cfg.items : [];
		if (!items.length) return;

		// Build map by item_id, updating with live DOM completed icons if fresher.
		var unlockedById = {};
		var prevTitleById = {};
		var allPrevCompleted = true;

		for (var i = 0; i < items.length; i++) {
			var it = items[i];
			var id = parseInt(it.id, 10);
			var done = !!it.completed || isItemCompletedInDomOrServer(id);
			unlockedById[id] = allPrevCompleted;
			if (i > 0) {
				prevTitleById[id] = items[i - 1].title || 'la lección anterior';
			}
			if (!done) {
				allPrevCompleted = false;
			}
		}

		// Lock sidebar & overview curriculum items.
		var itemEls = document.querySelectorAll('.course-curriculum li.course-item[data-item-id]');
		itemEls.forEach(function (li) {
			var iid = parseInt(li.getAttribute('data-item-id'), 10);
			if (!iid || unlockedById[iid] === undefined) return;

			var link = li.querySelector('a');
			if (!unlockedById[iid]) {
				li.classList.add('cap-seq-locked');
				var titleEl = li.querySelector('.course-item-title') || link;
				if (titleEl && !li.querySelector('.cap-seq-lock-ico')) {
					var lockSpan = document.createElement('span');
					lockSpan.className = 'cap-seq-lock-ico';
					lockSpan.textContent = '🔒';
					lockSpan.title = 'Bloqueado hasta completar la actividad anterior';
					titleEl.appendChild(lockSpan);
				}
				if (link && link.dataset.capLockBound !== '1') {
					link.dataset.capLockBound = '1';
					link.addEventListener('click', function (ev) {
						ev.preventDefault();
						ev.stopPropagation();
						var prevName = prevTitleById[iid] || 'la lección anterior';
						showToast('🔒 Primero completa «' + prevName + '» para desbloquear este contenido.');
					});
				}
			} else {
				li.classList.remove('cap-seq-locked');
			}
		});

		// Visually mark fully-locked module sections in the sidebar/overview.
		var sections = document.querySelectorAll('.course-curriculum .course-section');
		sections.forEach(function (sec) {
			var secItems = sec.querySelectorAll('li.course-item[data-item-id]');
			if (!secItems.length) return;
			var allLocked = true;
			secItems.forEach(function (li) {
				if (!li.classList.contains('cap-seq-locked')) {
					allLocked = false;
				}
			});
			sec.classList.toggle('cap-seq-section-locked', allLocked);
			var header = sec.querySelector('.section-title, .course-section-header');
			if (allLocked && header && !sec.querySelector('.cap-sec-lock-tag')) {
				var badge = document.createElement('span');
				badge.className = 'cap-sec-lock-tag';
				badge.textContent = '🔒 Módulo bloqueado';
				header.appendChild(badge);
			}
		});

		// Lock footer "Siguiente" button if current item isn't completed yet (or next item is locked).
		var currentId = getCurrentItemId();
		var curMeta = findItemMeta(currentId);
		if (curMeta && curMeta.index < items.length - 1) {
			var nextItem = items[curMeta.index + 1];
			if (nextItem && !unlockedById[parseInt(nextItem.id, 10)]) {
				var nextLink = document.querySelector('#popup-footer .course-item-nav .next a');
				if (nextLink) {
					nextLink.classList.add('cap-seq-nav-locked');
					if (nextLink.dataset.capLockBound !== '1') {
						nextLink.dataset.capLockBound = '1';
						nextLink.addEventListener('click', function (ev) {
							ev.preventDefault();
							ev.stopPropagation();
							showToast('🔒 Completa primero esta lección/evaluación para desbloquear «' + (nextItem.title || 'el siguiente paso') + '».');
						});
					}
				}
			}
		}
	}

	function checkRedirectNotice() {
		try {
			var params = new URLSearchParams(window.location.search);
			if (params.get('cap_locked') === '1') {
				var needId = parseInt(params.get('cap_need') || '0', 10);
				var meta = findItemMeta(needId);
				var title = (meta && meta.item && meta.item.title) ? meta.item.title : 'la lección anterior';
				showToast('🔒 Acceso bloqueado en orden secuencial: completa primero «' + title + '» para continuar.');
			}
		} catch (e) { /* ignore */ }
	}

	function ensureOverviewRouteBanner() {
		if (!cfg.sequentialEnabled) return;
		if (document.body.classList.contains('course-item-popup')) return;
		if (document.querySelector('.cap-ov-route')) return;
		var host = document.querySelector('#tab-overview .course-description, #tab-overview, .course-tab-panel-overview');
		if (!host) return;
		var wrap = document.createElement('div');
		wrap.className = 'cap-ov-route';
		wrap.innerHTML =
			'<div class="cap-ov-route-head">' +
				'<span class="cap-ov-route-badge">Ruta Didáctica en Cascada</span>' +
				'<strong>Aprendizaje progresivo y guiado paso a paso</strong>' +
			'</div>' +
			'<div class="cap-ov-route-steps">' +
				'<div class="cap-ov-route-step"><span class="cap-ov-num">1</span><div><strong>Presentación e Introducción</strong><small>Contexto y objetivos claros</small></div></div>' +
				'<div class="cap-ov-route-step"><span class="cap-ov-num">2</span><div><strong>Lectura en Cascada</strong><small>Teoría numerada paso a paso</small></div></div>' +
				'<div class="cap-ov-route-step"><span class="cap-ov-num">3</span><div><strong>Evaluación por Módulo</strong><small>Desbloquea el siguiente nivel</small></div></div>' +
				'<div class="cap-ov-route-step"><span class="cap-ov-num">4</span><div><strong>Certificación Oficial</strong><small>Con QR de verificación</small></div></div>' +
			'</div>';
		host.insertBefore(wrap, host.firstChild);
	}

	/* ======================================================================
	   4. LearnPress 4.5 Quiz UX Enhancer:
	      - Syncs selected option visual highlight class (.cap-opt-selected)
	      - Shows prominent "Continuar ->" button immediately after selecting an answer
	      - On the last question, offers "✓ Finalizar evaluación"
	      - Displays friendly unlimited-retakes notice on quiz intro
	   ====================================================================== */
	function getQuizPageInfo(quizRoot) {
		var doing = quizRoot.querySelector('.lp-quiz-doing');
		var totalPages = doing ? (parseInt(doing.getAttribute('data-num-pages'), 10) || 1) : 1;
		var curEl = quizRoot.querySelector('.questions-index .i-current');
		var curPage = curEl ? (parseInt(curEl.textContent, 10) || 1) : 1;
		var activeLink = quizRoot.querySelector('.questions-pagination a.page-numbers.current');
		if (activeLink) {
			var pTxt = parseInt(activeLink.textContent, 10);
			if (!isNaN(pTxt) && pTxt > 0) curPage = pTxt;
		}
		return { current: curPage, total: totalPages };
	}

	function questionHasAnswer(qEl) {
		if (!qEl) return false;
		if (qEl.querySelector('.answer-option input[type="radio"]:checked, .answer-option input[type="checkbox"]:checked')) return true;
		var txtInputs = qEl.querySelectorAll('input[type="text"], textarea');
		if (txtInputs.length > 0) {
			var allFilled = true;
			for (var i = 0; i < txtInputs.length; i++) {
				if (String(txtInputs[i].value || '').trim() === '') {
					allFilled = false;
					break;
				}
			}
			if (allFilled) return true;
		}
		if (qEl.classList.contains('question-sorting_choice') && qEl.dataset.capInteracted === '1') return true;
		if (qEl.querySelector('.question-explanation, .lp-question-answered, .answered-correct, .answered-wrong')) return true;
		return false;
	}

	function syncQuizSelectedClasses(quizRoot) {
		var opts = quizRoot.querySelectorAll('.answer-options .answer-option');
		opts.forEach(function (li) {
			var inp = li.querySelector('input[type="radio"], input[type="checkbox"]');
			if (inp) {
				li.classList.toggle('cap-opt-selected', !!inp.checked);
			}
		});
	}

	function enhanceActiveQuiz() {
		var quizRoot = document.getElementById('learn-press-user-quiz');
		if (!quizRoot) return;

		// Add friendly unlimited-retakes note on quiz start screen.
		var quizIntro = quizRoot.querySelector('ul.quiz-intro');
		if (quizIntro && !quizRoot.querySelector('.cap-quiz-retake-pill')) {
			var note = document.createElement('div');
			note.className = 'cap-quiz-retake-pill';
			note.textContent = '🔄 Intentos ilimitados: puedes volver a intentar esta evaluación las veces que necesites hasta aprobarla y desbloquear el siguiente módulo.';
			quizIntro.parentNode.insertBefore(note, quizIntro.nextSibling);
		}

		var doing = quizRoot.querySelector('.lp-quiz-doing');
		if (!doing) return;

		syncQuizSelectedClasses(quizRoot);

		var pageInfo = getQuizPageInfo(quizRoot);
		var questions = quizRoot.querySelectorAll('.quiz-questions .question');

		questions.forEach(function (qEl) {
			// Ensure clicking anywhere on the answer row selects the radio/checkbox cleanly.
			if (qEl.dataset.capOptBound !== '1') {
				qEl.dataset.capOptBound = '1';
				qEl.addEventListener('change', function () {
					qEl.dataset.capInteracted = '1';
					syncQuizSelectedClasses(quizRoot);
					updateQuestionNavBar(quizRoot, qEl);
				});
				qEl.addEventListener('input', function () {
					qEl.dataset.capInteracted = '1';
					updateQuestionNavBar(quizRoot, qEl);
				});
				qEl.addEventListener('click', function (ev) {
					var li = ev.target.closest('li.answer-option');
					if (li && !ev.target.closest('input') && !ev.target.closest('label')) {
						var inp = li.querySelector('input[type="radio"], input[type="checkbox"]');
						if (inp && !inp.disabled) {
							inp.click();
						}
					}
					if (ev.target.closest('.question-sorting_choice') || ev.target.closest('.instant-check')) {
						qEl.dataset.capInteracted = '1';
						setTimeout(function () {
							syncQuizSelectedClasses(quizRoot);
							updateQuestionNavBar(quizRoot, qEl);
						}, 60);
					}
				});
			}

			// Create the dynamic Continuar bar once per question element.
			if (!qEl.querySelector('.cap-quiz-nav-bar')) {
				var bar = document.createElement('div');
				bar.className = 'cap-quiz-nav-bar';
				bar.innerHTML =
					'<span class="cap-quiz-nav-hint">Selecciona una respuesta para continuar.</span>' +
					'<div class="cap-quiz-nav-actions">' +
						'<button type="button" class="cap-quiz-btn-prev" hidden>← Anterior</button>' +
						'<button type="button" class="cap-quiz-btn-next" hidden>Continuar →</button>' +
					'</div>';
				qEl.appendChild(bar);

				bar.querySelector('.cap-quiz-btn-prev').addEventListener('click', function () {
					var prevLink = quizRoot.querySelector('.questions-pagination a.prev.page-numbers');
					if (prevLink) {
						prevLink.click();
					} else {
						var info = getQuizPageInfo(quizRoot);
						var target = quizRoot.querySelector('.questions-pagination a.page-numbers[href="#page-' + (info.current - 1) + '"]');
						if (target) target.click();
					}
					setTimeout(function () {
						quizRoot.scrollIntoView({ behavior: 'smooth', block: 'start' });
					}, 80);
				});

				bar.querySelector('.cap-quiz-btn-next').addEventListener('click', function () {
					var info = getQuizPageInfo(quizRoot);
					if (info.current >= info.total) {
						var finishBtn = quizRoot.querySelector('.quiz-doing-bar-info .submit-quiz button.lp-button.submit-quiz, button.submit-quiz');
						if (finishBtn) finishBtn.click();
						return;
					}
					var nextLink = quizRoot.querySelector('.questions-pagination a.next.page-numbers');
					if (nextLink) {
						nextLink.click();
					} else {
						var target = quizRoot.querySelector('.questions-pagination a.page-numbers[href="#page-' + (info.current + 1) + '"]');
						if (target) target.click();
					}
					setTimeout(function () {
						quizRoot.scrollIntoView({ behavior: 'smooth', block: 'start' });
					}, 80);
				});
			}

			updateQuestionNavBar(quizRoot, qEl, pageInfo);
		});
	}

	function updateQuestionNavBar(quizRoot, qEl, pageInfoOpt) {
		var bar = qEl.querySelector('.cap-quiz-nav-bar');
		if (!bar) return;
		var info = pageInfoOpt || getQuizPageInfo(quizRoot);
		var qPage = parseInt(qEl.getAttribute('data-page'), 10) || info.current;
		var isLast = qPage >= info.total;
		var answered = questionHasAnswer(qEl);

		var hint = bar.querySelector('.cap-quiz-nav-hint');
		var prevBtn = bar.querySelector('.cap-quiz-btn-prev');
		var nextBtn = bar.querySelector('.cap-quiz-btn-next');

		if (prevBtn) {
			var hidePrev = (qPage <= 1);
			if (prevBtn.hidden !== hidePrev) prevBtn.hidden = hidePrev;
		}

		if (answered) {
			var readyMsg = isLast
				? '✓ Respuesta seleccionada. Ya puedes finalizar y ver tu calificación.'
				: '✓ Respuesta seleccionada. Haz clic en Continuar para ir a la pregunta ' + (qPage + 1) + ' de ' + info.total + '.';
			if (hint) {
				if (hint.className !== 'cap-quiz-nav-hint is-ready') hint.className = 'cap-quiz-nav-hint is-ready';
				if (hint.textContent !== readyMsg) hint.textContent = readyMsg;
			}
			if (nextBtn) {
				if (nextBtn.hidden !== false) nextBtn.hidden = false;
				nextBtn.classList.toggle('is-finish', isLast);
				var nextLabel = isLast ? '✓ Finalizar evaluación' : 'Continuar →';
				if (nextBtn.textContent !== nextLabel) nextBtn.textContent = nextLabel;
			}
		} else {
			var waitMsg = 'Selecciona tu respuesta (pregunta ' + qPage + ' de ' + info.total + ') para habilitar Continuar.';
			if (hint) {
				if (hint.className !== 'cap-quiz-nav-hint') hint.className = 'cap-quiz-nav-hint';
				if (hint.textContent !== waitMsg) hint.textContent = waitMsg;
			}
			if (nextBtn && nextBtn.hidden !== true) nextBtn.hidden = true;
		}
	}

	function boot() {
		function runEnhancers() {
			ensureOverviewRouteBanner();
			renderAdminPreviewBar();
			initCascadeLesson();
			applySequentialCurriculumLock();
			enhanceActiveQuiz();
		}

		runEnhancers();
		checkRedirectNotice();

		// Observe dynamic DOM updates in LearnPress 4.5 sidebar / content / quiz area (debounced + self-mutation safe).
		var popupRoot = document.getElementById('popup-course') || document.getElementById('learn-press-course');
		if (popupRoot && window.MutationObserver) {
			var obsTimer = null;
			var observer = new MutationObserver(function () {
				if (obsTimer) clearTimeout(obsTimer);
				obsTimer = setTimeout(function () {
					observer.disconnect();
					try {
						runEnhancers();
					} finally {
						observer.observe(popupRoot, { childList: true, subtree: true });
					}
				}, 80);
			});
			observer.observe(popupRoot, { childList: true, subtree: true });
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
