(function () {
	'use strict';

	function escapeHtml(str) {
		var div = document.createElement('div');
		div.appendChild(document.createTextNode(String(str == null ? '' : str)));
		return div.innerHTML;
	}

	function linesToArray(text) {
		return String(text || '')
			.split(/\r?\n/)
			.map(function (s) { return s.trim(); })
			.filter(Boolean);
	}

	function arrayToLines(arr) {
		if (!Array.isArray(arr)) return '';
		return arr.join('\n');
	}

	function formatTime(totalSeconds) {
		var mins = Math.floor(totalSeconds / 60);
		var secs = totalSeconds % 60;
		return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
	}

	document.addEventListener('DOMContentLoaded', function () {
		initSettingsTab();
		initCreateCourseTab();
		initCoursesCatalogTab();
		initStudentsDirectoryTab();
		initUsersManagerTab();
		initCertificatesTab();
		initUpdateCourseTab();
		initResourcesTab();
	});

	/* =========================================================================
	   TAB: CONFIGURACIÓN IA
	   ========================================================================= */
	function initSettingsTab() {
		var providerSelect = document.getElementById('cap-ia-provider');
		var modelSelect = document.getElementById('cap-ia-model');
		var apiKeyInput = document.getElementById('cap-ia-api-key');
		var toggleKeyBtn = document.getElementById('cap-ia-toggle-key');
		var testBtn = document.getElementById('cap-ia-test-btn');
		var testResult = document.getElementById('cap-ia-test-result');

		if (toggleKeyBtn && apiKeyInput) {
			toggleKeyBtn.addEventListener('click', function () {
				var isPassword = apiKeyInput.type === 'password';
				apiKeyInput.type = isPassword ? 'text' : 'password';
				toggleKeyBtn.textContent = isPassword ? 'Ocultar' : 'Mostrar';
			});
		}

		if (providerSelect && modelSelect && window.capIaAdmin && window.capIaAdmin.providers) {
			providerSelect.addEventListener('change', function () {
				var selectedProvider = providerSelect.value;
				var providerData = window.capIaAdmin.providers[selectedProvider];
				if (!providerData || !providerData.models) return;
				modelSelect.innerHTML = '';
				Object.keys(providerData.models).forEach(function (modelId) {
					var opt = document.createElement('option');
					opt.value = modelId;
					opt.textContent = providerData.models[modelId];
					modelSelect.appendChild(opt);
				});
			});
		}

		if (testBtn && testResult && window.capIaAdmin) {
			testBtn.addEventListener('click', function () {
				testBtn.disabled = true;
				var originalHtml = testBtn.innerHTML;
				testBtn.textContent = 'Probando conexión...';

				testResult.hidden = false;
				testResult.className = 'cap-cb-alert is-info';
				testResult.textContent = 'Enviando solicitud de prueba al proveedor de IA...';

				var formData = new FormData();
				formData.append('action', 'cap_ia_test_connection');
				formData.append('nonce', window.capIaAdmin.nonce);
				if (providerSelect) formData.append('provider', providerSelect.value);
				if (modelSelect) formData.append('model', modelSelect.value);
				if (apiKeyInput && apiKeyInput.value.trim() !== '') {
					formData.append('api_key', apiKeyInput.value.trim());
				}

				fetch(window.capIaAdmin.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: formData
				})
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data) {
							testResult.className = 'cap-cb-alert is-success';
							testResult.innerHTML =
								'<strong>✓ ' + escapeHtml(json.data.message) + '</strong><br>' +
								'Respuesta: <em>' + escapeHtml(json.data.reply) + '</em><br>' +
								'<small>Modelo: <code>' + escapeHtml(json.data.model) + '</code> · ' +
								'Latencia: <strong>' + escapeHtml(json.data.elapsed_ms) + ' ms</strong> · ' +
								'Tokens: <strong>' + escapeHtml(json.data.total_tokens) + '</strong></small>';
						} else {
							var errMsg = (json && json.data && json.data.message) ? json.data.message : 'No se pudo completar la prueba.';
							testResult.className = 'cap-cb-alert is-error';
							testResult.innerHTML = '<strong>✕ Error de conexión:</strong> ' + escapeHtml(errMsg);
						}
					})
					.catch(function (err) {
						testResult.className = 'cap-cb-alert is-error';
						testResult.textContent = '✕ Error de red: ' + (err && err.message ? err.message : 'desconocido');
					})
					.finally(function () {
						testBtn.disabled = false;
						testBtn.innerHTML = originalHtml;
					});
			});
		}
	}

	/* =========================================================================
	   TAB: CREAR CURSO CON IA (PASO 2)
	   ========================================================================= */
	function initCreateCourseTab() {
		var form = document.getElementById('cap-ia-generate-form');
		if (!form || !window.capIaAdmin) return;

		var btnGenerate = document.getElementById('cap-btn-generate');
		var generateStatus = document.getElementById('cap-generate-status');
		var globalFeedback = document.getElementById('cap-ia-global-feedback');
		var reviewWorkspace = document.getElementById('cap-ia-review-workspace');
		var generalContainer = document.getElementById('cap-block-general');
		var unitsContainer = document.getElementById('cap-blocks-units');
		var savedCard = document.getElementById('cap-ia-saved-card');
		var timerBadge = document.getElementById('cap-ia-timer-badge');
		var timerText = document.getElementById('cap-ia-timer-text');
		var btnApproveAll = document.getElementById('cap-btn-approve-all');
		var btnSaveDraft = document.getElementById('cap-btn-save-draft');

		var state = {
			params: {},
			proposal: null,
			covers: [],
			selectedCoverId: 0,
			coverLoading: false,
			coverStatusMsg: '',
			coverStyle: 'modern_illustration',
			coverHint: '',
			timerId: null,
			startTs: null,
			metrics: {
				ai_generation_ms: 0,
				total_tokens: 0,
				regenerations: 0,
				model: ''
			}
		};

		// Toggle quiz settings panel & unlimited time input
		var incluirQuizCb = document.getElementById('cap-incluir-quiz');
		var quizConfigPanel = document.getElementById('cap-quiz-config-panel');
		var quizSinLimiteCb = document.getElementById('cap-quiz-sin-limite');
		var quizTiempoInput = document.getElementById('cap-quiz-tiempo');

		function syncQuizPanelControls() {
			if (quizConfigPanel && incluirQuizCb) {
				quizConfigPanel.hidden = !incluirQuizCb.checked;
			}
			if (quizTiempoInput && quizSinLimiteCb) {
				quizTiempoInput.disabled = quizSinLimiteCb.checked;
			}
		}
		if (incluirQuizCb) incluirQuizCb.addEventListener('change', syncQuizPanelControls);
		if (quizSinLimiteCb) quizSinLimiteCb.addEventListener('change', syncQuizPanelControls);
		syncQuizPanelControls();

		function showFeedback(type, htmlMsg) {
			globalFeedback.hidden = false;
			globalFeedback.className = 'cap-cb-alert is-' + type;
			globalFeedback.innerHTML = htmlMsg;
		}

		function hideFeedback() {
			globalFeedback.hidden = true;
		}

		function startTimer() {
			if (state.timerId) clearInterval(state.timerId);
			state.startTs = Date.now();
			state.completedSeconds = null;
			if (timerBadge) timerBadge.hidden = false;
			if (timerText) timerText.textContent = '00:00';
			state.timerId = setInterval(function () {
				if (timerText) timerText.textContent = formatTime(getElapsedSeconds());
			}, 1000);
		}
		function stopTimer(seconds) {
			state.completedSeconds = typeof seconds === 'number' ? seconds : getElapsedSeconds();
			if (state.timerId) { clearInterval(state.timerId); state.timerId = null; }
			if (timerText) timerText.textContent = formatTime(state.completedSeconds);
		}
		function getElapsedMilliseconds() {
			return state.completedSeconds != null ? state.completedSeconds * 1000 : (state.startTs ? Math.max(0, Date.now() - state.startTs) : 0);
		}
		function getElapsedSeconds() {
			return state.completedSeconds != null ? state.completedSeconds : (state.startTs ? Math.max(1, Math.ceil(getElapsedMilliseconds() / 1000)) : 0);
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			hideFeedback();
			if (savedCard) savedCard.hidden = true;

			var tema = document.getElementById('cap-tema').value.trim();
			var publico = document.getElementById('cap-publico').value.trim();
			if (!tema || !publico) {
				showFeedback('warning', 'Completa el <strong>tema del curso</strong> y el <strong>público objetivo</strong>.');
				return;
			}

			var selectedQuizTypes = [];
			document.querySelectorAll('#cap-quiz-types-grid input[name="quiz_tipo_item"]:checked').forEach(function (cb) {
				selectedQuizTypes.push(cb.value);
			});
			if (!selectedQuizTypes.length) {
				selectedQuizTypes = ['single_choice'];
			}

			var coverStyleEl = document.getElementById('cap-cover-style');
			var autoCoverEl = document.getElementById('cap-auto-cover');
			state.coverStyle = coverStyleEl ? coverStyleEl.value : 'modern_illustration';
			state.covers = [];
			state.selectedCoverId = 0;
			state.coverLoading = false;
			state.coverStatusMsg = '';

			state.params = {
				tema: tema,
				category_id: parseInt(document.getElementById('cap-categoria').value, 10) || 0,
				nivel: document.getElementById('cap-nivel').value,
				publico: publico,
				duracion_num: parseInt(document.getElementById('cap-duracion-num').value, 10) || 10,
				duracion_unit: document.getElementById('cap-duracion-unit').value,
				num_unidades: parseInt(document.getElementById('cap-unidades').value, 10) || 3,
				lecciones_por_unidad: parseInt(document.getElementById('cap-lecciones').value, 10) || 2,
				incluir_evaluacion: document.getElementById('cap-incluir-quiz').checked ? 1 : 0,
				notas_extra: document.getElementById('cap-notas').value.trim(),
				fecha_inicio: (document.getElementById('cap-fecha-inicio') || {}).value || '',
				fecha_fin: (document.getElementById('cap-fecha-fin') || {}).value || '',
				quiz_sin_limite: (quizSinLimiteCb && quizSinLimiteCb.checked) ? 1 : 0,
				quiz_tiempo_min: parseInt((quizTiempoInput || {}).value, 10) || 20,
				quiz_num_preguntas: Math.max(1, Math.min(15, parseInt((document.getElementById('cap-quiz-num-preg') || {}).value, 10) || 3)),
				quiz_puntaje_pregunta: parseInt((document.getElementById('cap-quiz-puntaje') || {}).value, 10) || 1,
				quiz_nota_min: parseInt((document.getElementById('cap-quiz-nota') || {}).value, 10) || 70,
				curso_nota_min: parseInt((document.getElementById('cap-curso-nota') || {}).value, 10) || 80,
				curso_evaluacion: (document.getElementById('cap-curso-eval') || {}).value || 'evaluate_quiz',
				quiz_tipos: selectedQuizTypes.join(','),
				auto_cover: (autoCoverEl && autoCoverEl.checked) ? 1 : 0,
				modo_cascada_secuencial: (document.getElementById('cap-cascade-sequential') && !document.getElementById('cap-cascade-sequential').checked) ? 0 : 1,
				auto_lesson_images: (document.getElementById('cap-auto-lesson-images') && document.getElementById('cap-auto-lesson-images').checked) ? 1 : 0,
				cover_attachment_id: 0,
				publish_mode: 'publish'
			};

			startTimer();
			reviewWorkspace.hidden = true;
			btnGenerate.disabled = true;
			var origBtnHtml = btnGenerate.innerHTML;
			btnGenerate.textContent = 'Generando propuesta con IA...';
			generateStatus.textContent = 'Esto suele tardar entre 15 y 45 segundos según el número de unidades.';

			var fd = new FormData();
			fd.append('action', 'cap_ia_generate_course');
			fd.append('nonce', window.capIaAdmin.nonce);
			Object.keys(state.params).forEach(function (k) {
				fd.append(k, state.params[k]);
			});

			fetch(window.capIaAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: fd
			})
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data || !json.data.proposal) {
						var msg = (json && json.data && json.data.message) ? json.data.message : 'No se pudo generar el curso.';
						showFeedback('error', '<strong>Error al generar:</strong> ' + escapeHtml(msg));
						stopTimer();
						return;
					}

					var p = json.data.proposal;
					p.general._status = 'pending';
					(p.unidades || []).forEach(function (u) {
						u._status = 'pending';
					});

					state.proposal = p;
					state.metrics = {
						ai_generation_ms: json.data.elapsed_ms || 0,
						total_tokens: json.data.total_tokens || 0,
						regenerations: 0,
						model: json.data.model || ''
					};

					renderAllReviewBlocks();
					reviewWorkspace.hidden = false;
					reviewWorkspace.scrollIntoView({ behavior: 'smooth', block: 'start' });
					generateStatus.textContent = 'Propuesta generada. Revisa, edita y aprueba cada bloque antes de guardar como borrador.';

					if (state.params.auto_cover) {
						generateCoverOptions([state.coverStyle], 1);
					}
					if (state.params.auto_lesson_images) {
						generateAllLessonImagesQueue();
					}
				})
				.catch(function (err) {
					showFeedback('error', '<strong>Error de red:</strong> ' + escapeHtml(err && err.message ? err.message : 'Tiempo de espera agotado.'));
					stopTimer();
				})
				.finally(function () {
					btnGenerate.disabled = false;
					btnGenerate.innerHTML = origBtnHtml;
				});
		});

		function renderAllReviewBlocks() {
			renderGeneralBlock();
			renderUnitsBlocks();
			updateCounters();
		}

		function statusLabel(st) {
			if (st === 'approved') return '<span class="cap-cb-count-pill is-approved">Aprobado</span>';
			if (st === 'rejected') return '<span class="cap-cb-count-pill is-rejected">Rechazado</span>';
			return '<span class="cap-cb-count-pill is-pending">Pendiente de revisión</span>';
		}

		function getSelectedCover() {
			for (var i = 0; i < state.covers.length; i++) {
				if (state.covers[i].attachment_id === state.selectedCoverId) return state.covers[i];
			}
			return state.covers.length ? state.covers[0] : null;
		}

		function renderCoverStudioHtml() {
			var selected = getSelectedCover();
			var previewHtml = selected
				? '<img src="' + escapeHtml(selected.url) + '" alt="Portada del curso">'
				: '<div class="cap-cover-preview-empty"><span class="dashicons dashicons-format-image"></span>Sin portada seleccionada aún</div>';
			var loadingOverlay = state.coverLoading
				? '<div class="cap-cover-loading-overlay"><span class="dashicons dashicons-update" style="animation:cap-cat-spin 1s linear infinite;"></span><span>' + escapeHtml(state.coverStatusMsg || 'Generando portada con IA...') + '</span></div>'
				: '';

			var galleryHtml = '';
			if (state.covers.length > 0) {
				galleryHtml = '<div class="cap-cover-gallery">' +
					state.covers.map(function (c) {
						var isSel = c.attachment_id === state.selectedCoverId;
						return '<button type="button" class="cap-cover-thumb-btn' + (isSel ? ' is-selected' : '') + '" data-action="select-cover" data-cover-id="' + escapeHtml(c.attachment_id) + '" title="Elegir esta portada">' +
							'<img src="' + escapeHtml(c.url) + '" alt="' + escapeHtml(c.style_label || 'Portada') + '">' +
							'<span class="cap-cover-thumb-tag">' + (isSel ? '✓ ' : '') + escapeHtml(c.style_label || 'Portada') + '</span>' +
						'</button>';
					}).join('') +
				'</div>';
			}

			var styleOptions = [
				['modern_illustration', 'Ilustración moderna'],
				['3d_render', 'Arte 3D educativo'],
				['realistic_photo', 'Fotografía editorial'],
				['minimal_corporate', 'Minimalista institucional']
			].map(function (pair) {
				return '<option value="' + pair[0] + '"' + (state.coverStyle === pair[0] ? ' selected' : '') + '>' + pair[1] + '</option>';
			}).join('');

			return '' +
				'<div class="cap-cover-studio" id="cap-cover-studio">' +
					'<div class="cap-cover-studio-top">' +
						'<div class="cap-cover-preview-box">' + previewHtml + loadingOverlay + '</div>' +
						'<div class="cap-cover-controls">' +
							'<div class="cap-cover-controls-head">' +
								'<strong>Portada del Curso (Imagen destacada)</strong>' +
								(selected ? '<button type="button" class="cap-cb-del-link" style="border:none;background:none;cursor:pointer;" data-action="clear-cover">Quitar portada</button>' : '') +
							'</div>' +
							'<div class="cap-cb-grid cap-cb-grid-2" style="gap:8px;">' +
								'<select id="cap-studio-style" style="height:36px;">' + styleOptions + '</select>' +
								'<input type="text" id="cap-studio-hint" placeholder="Ej. robots coloridos, niños construyendo..." value="' + escapeHtml(state.coverHint || '') + '" style="height:36px;">' +
							'</div>' +
							'<div class="cap-cover-btn-row">' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" data-action="gen-cover-one"' + (state.coverLoading ? ' disabled' : '') + '>✨ Generar portada IA</button>' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="gen-cover-three"' + (state.coverLoading ? ' disabled' : '') + '>🎨 Generar 3 alternativas</button>' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="pick-cover-manual">📁 Subir / Elegir manual</button>' +
							'</div>' +
							'<small class="cap-cb-muted" style="' + (state.coverError ? 'color:#dc2626;font-weight:600;' : '') + '">' + (state.coverStatusMsg && !state.coverLoading ? escapeHtml(state.coverStatusMsg) : 'La imagen seleccionada se asignará automáticamente como portada destacada del curso en LearnPress.') + '</small>' +
						'</div>' +
					'</div>' +
					galleryHtml +
				'</div>';
		}

		function generateCoverOptions(stylesQueue, startVariation) {
			if (!window.capIaAdmin || !state.proposal) return;
			if (!Array.isArray(stylesQueue) || !stylesQueue.length) return;

			state.coverLoading = true;
			state.coverError = false;
			var total = stylesQueue.length;
			var done = 0;
			var lastErr = '';
			state.coverStatusMsg = total > 1 ? ('Generando alternativa 1 de ' + total + '...') : 'Generando portada con IA...';
			renderGeneralBlock();

			function finishQueue() {
				state.coverLoading = false;
				if (done > 0) {
					state.coverError = false;
					state.coverStatusMsg = '✓ ' + done + (done === 1 ? ' portada generada y guardada en Medios.' : ' alternativas generadas. Haz clic en tu favorita.');
				} else {
					state.coverError = true;
					state.coverStatusMsg = 'No se pudo generar la portada IA: ' + (lastErr || 'Verifica tu cuenta/modelo de imágenes en OpenAI o usa "Subir / Elegir manual".');
				}
				renderGeneralBlock();
			}

			function runNext(idx) {
				if (idx >= stylesQueue.length) {
					finishQueue();
					return;
				}

				if (total > 1) {
					state.coverStatusMsg = 'Generando alternativa ' + (idx + 1) + ' de ' + total + '...';
					renderGeneralBlock();
				}

				var fd = new FormData();
				fd.append('action', 'cap_ia_generate_course_cover');
				fd.append('nonce', window.capIaAdmin.nonce);
				fd.append('tema', state.params.tema || '');
				fd.append('nombre_curso', (state.proposal.general && state.proposal.general.nombre) || state.params.tema || '');
				fd.append('publico', state.params.publico || '');
				fd.append('estilo', stylesQueue[idx]);
				fd.append('indicacion', state.coverHint || '');
				fd.append('variation', String((startVariation || 1) + idx));

				var abortFurther = false;
				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data && json.data.attachment_id) {
							var item = {
								attachment_id: parseInt(json.data.attachment_id, 10),
								url: json.data.url,
								style_label: json.data.style_label || 'IA'
							};
							state.covers.push(item);
							state.selectedCoverId = item.attachment_id;
							state.params.cover_attachment_id = item.attachment_id;
							markCreatePending();
							done++;
							renderGeneralBlock();
						} else {
							lastErr = (json && json.data && json.data.message) || 'Error desconocido al generar la imagen.';
							if (idx === 0 && done === 0) abortFurther = true;
						}
					})
					.catch(function (err) {
						lastErr = (err && err.message) ? err.message : 'Error de red o tiempo de espera agotado.';
						if (idx === 0 && done === 0) abortFurther = true;
					})
					.finally(function () {
						if (abortFurther) finishQueue();
						else runNext(idx + 1);
					});
			}

			runNext(0);
		}

		function openManualMediaPicker() {
			if (!window.wp || !window.wp.media) {
				showFeedback('warning', 'La biblioteca de medios de WordPress no está disponible en esta pantalla.');
				return;
			}
			var frame = window.wp.media({
				title: 'Seleccionar o subir portada del curso',
				button: { text: 'Usar como portada del curso' },
				multiple: false,
				library: { type: 'image' }
			});
			frame.on('select', function () {
				var att = frame.state().get('selection').first().toJSON();
				if (!att || !att.id) return;
				var url = (att.sizes && att.sizes.large && att.sizes.large.url) ? att.sizes.large.url : att.url;
				var exists = false;
				for (var i = 0; i < state.covers.length; i++) {
					if (state.covers[i].attachment_id === att.id) { exists = true; break; }
				}
				if (!exists) {
					state.covers.unshift({
						attachment_id: att.id,
						url: url,
						style_label: 'Manual'
					});
				}
				state.selectedCoverId = att.id;
				state.params.cover_attachment_id = att.id;
				markCreatePending();
				state.coverStatusMsg = '✓ Imagen manual seleccionada desde Medios.';
				renderGeneralBlock();
			});
			frame.open();
		}

		function generateLessonImage(uIdx, lIdx, onDone) {
			if (!state.proposal || !state.proposal.unidades[uIdx] || !state.proposal.unidades[uIdx].lecciones[lIdx]) {
				if (onDone) onDone();
				return;
			}
			var lec = state.proposal.unidades[uIdx].lecciones[lIdx];
			lec._imgLoading = true;
			lec._imgError = '';
			renderUnitsBlocks();

			var fd = new FormData();
			fd.append('action', 'cap_ia_generate_lesson_image');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('lesson_title', lec.titulo || '');
			fd.append('course_title', (state.proposal.general && state.proposal.general.nombre) || state.params.tema || '');
			fd.append('visual_hint', lec.prompt_visual || '');
			fd.append('estilo', state.coverStyle || 'modern_illustration');

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (json && json.success && json.data && json.data.attachment_id) {
						lec.imagen_id = parseInt(json.data.attachment_id, 10);
						lec.imagen_url = json.data.url || '';
						markCreatePending(uIdx);
						lec._imgError = '';
					} else {
						lec._imgError = (json && json.data && json.data.message) ? json.data.message : 'No se pudo generar la ilustración.';
					}
				})
				.catch(function (err) {
					lec._imgError = (err && err.message) ? err.message : 'Error de red.';
				})
				.finally(function () {
					lec._imgLoading = false;
					renderUnitsBlocks();
					if (onDone) onDone();
				});
		}

		function generateAllLessonImagesQueue() {
			if (!state.proposal || !Array.isArray(state.proposal.unidades)) return;
			var queue = [];
			state.proposal.unidades.forEach(function (u, uIdx) {
				(u.lecciones || []).forEach(function (l, lIdx) {
					queue.push({ u: uIdx, l: lIdx });
				});
			});
			function next(idx) {
				if (idx >= queue.length) return;
				generateLessonImage(queue[idx].u, queue[idx].l, function () {
					next(idx + 1);
				});
			}
			next(0);
		}

		function pickLessonImageManual(uIdx, lIdx) {
			if (!window.wp || !window.wp.media) {
				showFeedback('warning', 'La biblioteca de medios de WordPress no está disponible.');
				return;
			}
			var lec = state.proposal && state.proposal.unidades[uIdx] && state.proposal.unidades[uIdx].lecciones[lIdx];
			if (!lec) return;
			var frame = window.wp.media({
				title: 'Seleccionar imagen didáctica para la lección',
				button: { text: 'Usar en esta lección' },
				multiple: false,
				library: { type: 'image' }
			});
			frame.on('select', function () {
				var att = frame.state().get('selection').first().toJSON();
				if (!att || !att.id) return;
				lec.imagen_id = att.id;
				lec.imagen_url = (att.sizes && att.sizes.large && att.sizes.large.url) ? att.sizes.large.url : att.url;
				markCreatePending(uIdx);
				lec._imgError = '';
				renderUnitsBlocks();
			});
			frame.open();
		}

		function renderGeneralBlock() {
			var g = state.proposal.general;
			var st = g._status || 'pending';
			generalContainer.className = 'cap-cb-card cap-cb-review-card is-' + st;
			if (!g.presentacion || typeof g.presentacion !== 'object') {
				g.presentacion = { bienvenida: '', metodologia: '', que_lograras: '' };
			}

			var faqsText = (Array.isArray(g.faqs) ? g.faqs : [])
				.map(function (f) { return (f.pregunta || '') + ' | ' + (f.respuesta || ''); })
				.join('\n');

			generalContainer.innerHTML =
				'<div class="cap-cb-card-head">' +
					'<div style="display:flex;align-items:center;gap:10px;">' +
						'<h3>Información General del Curso</h3>' +
						statusLabel(st) +
					'</div>' +
					'<div class="cap-cb-block-actions">' +
						'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="toggle-regen" data-block="general">🔄 Regenerar</button>' +
						'<button type="button" class="cap-cb-btn cap-cb-btn-approve cap-cb-btn-sm" data-action="approve" data-block="general">✓ Aprobar</button>' +
						'<button type="button" class="cap-cb-btn cap-cb-btn-reject cap-cb-btn-sm" data-action="reject" data-block="general">✕ Rechazar</button>' +
					'</div>' +
				'</div>' +
				'<div class="cap-cb-regen-row" id="cap-regen-general" hidden>' +
					'<input type="text" id="cap-regen-input-general" placeholder="Ej. Haz el título más profesional y añade competencias digitales específicas...">' +
					'<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" data-action="run-regen" data-block="general">Regenerar con IA</button>' +
				'</div>' +
				renderCoverStudioHtml() +
				'<div class="cap-cb-field">' +
					'<label>Nombre del curso</label>' +
					'<input type="text" data-gfield="nombre" value="' + escapeHtml(g.nombre || '') + '">' +
				'</div>' +
				'<div class="cap-cb-field">' +
					'<label>Descripción del curso</label>' +
					'<textarea rows="3" data-gfield="descripcion">' + escapeHtml(g.descripcion || '') + '</textarea>' +
				'</div>' +
				'<div class="cap-pres-box">' +
					'<div class="cap-pres-box-head"><strong>🎓 Módulo 0: Presentación del Curso (primera pantalla del estudiante)</strong></div>' +
					'<div class="cap-cb-field">' +
						'<label>Mensaje de bienvenida</label>' +
						'<textarea rows="2" data-gpres="bienvenida">' + escapeHtml(g.presentacion.bienvenida || '') + '</textarea>' +
					'</div>' +
					'<div class="cap-cb-grid cap-cb-grid-2">' +
						'<div class="cap-cb-field" style="margin-bottom:0;">' +
							'<label>Metodología en cascada</label>' +
							'<textarea rows="2" data-gpres="metodologia">' + escapeHtml(g.presentacion.metodologia || '') + '</textarea>' +
						'</div>' +
						'<div class="cap-cb-field" style="margin-bottom:0;">' +
							'<label>Qué logrará y certificación</label>' +
							'<textarea rows="2" data-gpres="que_lograras">' + escapeHtml(g.presentacion.que_lograras || '') + '</textarea>' +
						'</div>' +
					'</div>' +
				'</div>' +
				'<div class="cap-cb-grid cap-cb-grid-2">' +
					'<div class="cap-cb-field">' +
						'<label>Objetivos de aprendizaje (1 por línea)</label>' +
						'<textarea rows="4" data-glist="objetivos">' + escapeHtml(arrayToLines(g.objetivos)) + '</textarea>' +
					'</div>' +
					'<div class="cap-cb-field">' +
						'<label>Competencias (1 por línea)</label>' +
						'<textarea rows="4" data-glist="competencias">' + escapeHtml(arrayToLines(g.competencias)) + '</textarea>' +
					'</div>' +
					'<div class="cap-cb-field">' +
						'<label>Requisitos (1 por línea · LearnPress)</label>' +
						'<textarea rows="3" data-glist="requisitos">' + escapeHtml(arrayToLines(g.requisitos)) + '</textarea>' +
					'</div>' +
					'<div class="cap-cb-field">' +
						'<label>Audiencia objetivo (1 por línea · LearnPress)</label>' +
						'<textarea rows="3" data-glist="audiencia">' + escapeHtml(arrayToLines(g.audiencia)) + '</textarea>' +
					'</div>' +
					'<div class="cap-cb-field">' +
						'<label>Características clave (1 por línea · LearnPress)</label>' +
						'<textarea rows="3" data-glist="caracteristicas_clave">' + escapeHtml(arrayToLines(g.caracteristicas_clave)) + '</textarea>' +
					'</div>' +
					'<div class="cap-cb-field">' +
						'<label>Preguntas frecuentes — FAQ (formato: Pregunta | Respuesta)</label>' +
						'<textarea rows="3" data-gfaqs="faqs">' + escapeHtml(faqsText) + '</textarea>' +
					'</div>' +
				'</div>';
		}

		function renderUnitsBlocks() {
			unitsContainer.innerHTML = '';
			(state.proposal.unidades || []).forEach(function (unit, uIdx) {
				var st = unit._status || 'pending';
				var card = document.createElement('div');
				card.className = 'cap-cb-card cap-cb-review-card is-' + st;
				card.setAttribute('data-unit-card', String(uIdx));

				var lessonsHtml = (unit.lecciones || []).map(function (lec, lIdx) {
					if (!Array.isArray(lec.secciones_teoricas)) {
						lec.secciones_teoricas = [];
					}
					var introVal = lec.introduccion !== undefined ? lec.introduccion : (lec.contenido || '');
					var imgBarHtml = '<div class="cap-lesson-img-bar">' +
						(lec.imagen_url
							? '<img class="cap-lesson-img-thumb" src="' + escapeHtml(lec.imagen_url) + '" alt="Ilustración">'
							: '<div class="cap-lesson-img-empty"><span class="dashicons dashicons-format-image"></span></div>') +
						'<div class="cap-lesson-img-meta">' +
							'<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">' +
								'<strong style="font-size:12.5px;">Ilustración didáctica de la lección</strong>' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="gen-lesson-img" data-u="' + uIdx + '" data-l="' + lIdx + '"' + (lec._imgLoading ? ' disabled' : '') + '>' + (lec._imgLoading ? '⏳ Generando...' : '✨ Generar con IA') + '</button>' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="pick-lesson-img" data-u="' + uIdx + '" data-l="' + lIdx + '">📁 Elegir imagen</button>' +
								(lec.imagen_url ? '<button type="button" class="cap-cb-del-link" style="border:none;background:none;cursor:pointer;" data-action="clear-lesson-img" data-u="' + uIdx + '" data-l="' + lIdx + '">Quitar</button>' : '') +
							'</div>' +
							'<input type="text" style="margin-top:6px;height:32px;font-size:12.5px;" placeholder="Idea visual para la ilustración (opcional)..." data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="prompt_visual" value="' + escapeHtml(lec.prompt_visual || '') + '">' +
							(lec._imgError ? '<small style="color:#dc2626;display:block;margin-top:4px;">' + escapeHtml(lec._imgError) + '</small>' : '') +
						'</div>' +
					'</div>';

					var theoryHtml = lec.secciones_teoricas.map(function (sec, sIdx) {
						var defCode = (uIdx + 1) + '.' + (lIdx + 1) + '.' + (sIdx + 1);
						return '<div class="cap-theory-card">' +
							'<div class="cap-theory-card-head">' +
								'<input type="text" class="cap-theory-code" data-u="' + uIdx + '" data-l="' + lIdx + '" data-s="' + sIdx + '" data-sfield="codigo" value="' + escapeHtml((sec && sec.codigo) || defCode) + '" placeholder="' + defCode + '">' +
								'<input type="text" class="cap-theory-title" data-u="' + uIdx + '" data-l="' + lIdx + '" data-s="' + sIdx + '" data-sfield="titulo" value="' + escapeHtml((sec && sec.titulo) || '') + '" placeholder="Título de la parte teórica">' +
								'<button type="button" class="cap-cb-del-link" style="border:none;background:none;cursor:pointer;" data-action="del-theory-part" data-u="' + uIdx + '" data-l="' + lIdx + '" data-s="' + sIdx + '" title="Quitar sección">✕</button>' +
							'</div>' +
							'<textarea rows="3" placeholder="Desarrollo teórico didáctico con ejemplos claros..." data-u="' + uIdx + '" data-l="' + lIdx + '" data-s="' + sIdx + '" data-sfield="contenido">' + escapeHtml((sec && sec.contenido) || '') + '</textarea>' +
							'<input type="text" style="margin-top:6px;" placeholder="💡 Punto clave para recordar y evaluar..." data-u="' + uIdx + '" data-l="' + lIdx + '" data-s="' + sIdx + '" data-sfield="punto_clave" value="' + escapeHtml((sec && sec.punto_clave) || '') + '">' +
						'</div>';
					}).join('');

					return '<div class="cap-cb-subitem">' +
						'<div class="cap-cb-subitem-title">' +
							'<span>Lección ' + (uIdx + 1) + '.' + (lIdx + 1) + '</span>' +
							'<span>Duración (min): <input type="number" min="5" max="240" style="width:72px;padding:4px 8px;" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="duracion_min" value="' + escapeHtml(lec.duracion_min || 25) + '"></span>' +
						'</div>' +
						'<div class="cap-cb-field">' +
							'<label>Título de la lección</label>' +
							'<input type="text" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="titulo" value="' + escapeHtml(lec.titulo || '') + '">' +
						'</div>' +
						imgBarHtml +
						'<div class="cap-cb-field">' +
							'<label>Introducción didáctica (Paso 1 de la cascada)</label>' +
							'<textarea rows="3" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="introduccion">' + escapeHtml(introVal) + '</textarea>' +
						'</div>' +
						'<div class="cap-cb-field">' +
							'<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">' +
								'<label style="margin:0;">Partes teóricas numeradas en cascada (' + lec.secciones_teoricas.length + ')</label>' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="add-theory-part" data-u="' + uIdx + '" data-l="' + lIdx + '">+ Añadir parte teórica</button>' +
							'</div>' +
							'<div class="cap-theory-list">' + theoryHtml + '</div>' +
						'</div>' +
						'<div class="cap-cb-field" style="margin-bottom:0;">' +
							'<label>Síntesis clave de la lección — 1 punto por línea (Paso final de lectura)</label>' +
							'<textarea rows="3" data-u="' + uIdx + '" data-l="' + lIdx + '" data-llist="sintesis" placeholder="Idea clave 1&#10;Idea clave 2&#10;Idea clave 3">' + escapeHtml(arrayToLines(lec.sintesis)) + '</textarea>' +
						'</div>' +
						'<div class="cap-cb-field"><label>Actividad autoguiada: instrucciones y solución orientativa</label>' +
							'<textarea rows="5" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="actividad" placeholder="Ejercicio dentro de la lección, sin entregas externas...">' + escapeHtml(lec.actividad || '') + '</textarea></div>' +
					'</div>';
				}).join('');

				var quizHtml = '';
				if (unit.evaluacion && Array.isArray(unit.evaluacion.preguntas) && unit.evaluacion.preguntas.length > 0) {
					var typeMetaMap = {
						single_choice: { label: 'Opción múltiple', cls: '' },
						true_or_false: { label: 'Verdadero / Falso', cls: 'is-tf' },
						multi_choice: { label: 'Selección múltiple', cls: 'is-multi' },
						fill_in_blanks: { label: 'Completar párrafo', cls: 'is-blanks' },
						sorting_choice: { label: 'Arrastrar y ordenar', cls: 'is-sort' },
						matching_blanks: { label: 'Relacionar conceptos', cls: 'is-match' }
					};

					var questionsHtml = unit.evaluacion.preguntas.map(function (q, qIdx) {
						var qType = q.tipo || 'single_choice';
						if (!typeMetaMap[qType]) qType = 'single_choice';
						var meta = typeMetaMap[qType];
						var bodyHtml = '';

						if (qType === 'true_or_false') {
							var isT = !!q.respuesta_correcta;
							bodyHtml = '<div class="cap-cb-options-grid">' +
								'<label class="cap-cb-option-row"><input type="radio" name="cap_tf_' + uIdx + '_' + qIdx + '" value="1" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qtf="1"' + (isT ? ' checked' : '') + '><span>Verdadero</span></label>' +
								'<label class="cap-cb-option-row"><input type="radio" name="cap_tf_' + uIdx + '_' + qIdx + '" value="0" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qtf="1"' + (!isT ? ' checked' : '') + '><span>Falso</span></label>' +
							'</div>';
						} else if (qType === 'multi_choice') {
							var corrArr = Array.isArray(q.indices_correctas) ? q.indices_correctas.map(function (n) { return parseInt(n, 10); }) : [0];
							bodyHtml = '<div class="cap-cb-options-grid">' +
								(q.opciones || ['', '', '', '']).map(function (opt, oIdx) {
									var chk = corrArr.indexOf(oIdx) !== -1 ? ' checked' : '';
									return '<label class="cap-cb-option-row">' +
										'<input type="checkbox" value="' + oIdx + '" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qmulti="1"' + chk + '>' +
										'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-o="' + oIdx + '" value="' + escapeHtml(opt) + '">' +
									'</label>';
								}).join('') +
							'</div>';
						} else if (qType === 'fill_in_blanks') {
							var bancoStr = Array.isArray(q.banco_palabras) ? q.banco_palabras.join(', ') : '';
							bodyHtml = '<div class="cap-cb-field">' +
								'<label>Texto con espacios en blanco (usa <code>{{palabra}}</code> para cada espacio)</label>' +
								'<textarea rows="2" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qfield="texto_con_espacios">' + escapeHtml(q.texto_con_espacios || '') + '</textarea>' +
							'</div>' +
							'<div class="cap-cb-field">' +
								'<label>Banco de palabras sugeridas (separadas por coma)</label>' +
								'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qbank="1" value="' + escapeHtml(bancoStr) + '">' +
							'</div>';
						} else if (qType === 'sorting_choice') {
							var pasos = Array.isArray(q.pasos_ordenados) ? q.pasos_ordenados : (q.opciones || ['', '', '', '']);
							bodyHtml = '<div class="cap-cb-field"><label>Orden correcto (el estudiante deberá arrastrarlos para ordenarlos así)</label>' +
								pasos.map(function (pTxt, sIdx) {
									return '<div class="cap-sort-row"><span class="cap-sort-num">' + (sIdx + 1) + '</span>' +
										'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-sortidx="' + sIdx + '" value="' + escapeHtml(pTxt) + '">' +
									'</div>';
								}).join('') +
							'</div>';
						} else if (qType === 'matching_blanks') {
							var pares = Array.isArray(q.pares) ? q.pares : [];
							bodyHtml = '<div class="cap-cb-field"><label>Pares a relacionar (Concepto → Término correcto)</label>' +
								pares.map(function (par, mIdx) {
									return '<div class="cap-match-row">' +
										'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-matchidx="' + mIdx + '" data-matchside="concepto" value="' + escapeHtml((par && par.concepto) || '') + '" placeholder="Concepto">' +
										'<span style="color:#6366f1;font-weight:700;">→</span>' +
										'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-matchidx="' + mIdx + '" data-matchside="relacion" value="' + escapeHtml((par && par.relacion) || '') + '" placeholder="Respuesta">' +
									'</div>';
								}).join('') +
							'</div>';
						} else {
							bodyHtml = '<div class="cap-cb-options-grid">' +
								(q.opciones || ['', '', '', '']).map(function (opt, oIdx) {
									var checked = (parseInt(q.indice_correcta, 10) === oIdx) ? ' checked' : '';
									return '<label class="cap-cb-option-row">' +
										'<input type="radio" name="cap_q_' + uIdx + '_' + qIdx + '" value="' + oIdx + '" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qcorrect="1"' + checked + '>' +
										'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-o="' + oIdx + '" value="' + escapeHtml(opt) + '">' +
									'</label>';
								}).join('') +
							'</div>';
						}

						return '<div class="cap-cb-question-card">' +
							'<div class="cap-cb-field">' +
								'<label>Pregunta ' + (qIdx + 1) + '<span class="cap-qtype-badge ' + meta.cls + '">' + escapeHtml(meta.label) + '</span></label>' +
								'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qfield="enunciado" value="' + escapeHtml(q.enunciado || '') + '">' +
							'</div>' +
							bodyHtml +
							'<div class="cap-cb-field" style="margin-bottom:0;">' +
								'<label>Retroalimentación pedagógica (LearnPress)</label>' +
								'<textarea rows="2" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qfield="retroalimentacion">' + escapeHtml(q.retroalimentacion || '') + '</textarea>' +
							'</div>' +
						'</div>';
					}).join('');

					var timeSummary = state.params.quiz_sin_limite
						? 'Sin límite de tiempo'
						: ((state.params.quiz_tiempo_min || 20) + ' min');

					quizHtml = '<div class="cap-cb-quiz-box">' +
						'<div class="cap-cb-subitem-title"><span>Evaluación de la Unidad (Cuestionario LearnPress)</span><span class="cap-cb-soft-tag">' + escapeHtml(timeSummary + ' · ' + (state.params.quiz_puntaje_pregunta || 1) + ' pt/preg · Mín. ' + (state.params.quiz_nota_min || 70) + '%') + '</span></div>' +
						'<div class="cap-cb-grid cap-cb-grid-2">' +
							'<div class="cap-cb-field">' +
								'<label>Título del cuestionario</label>' +
								'<input type="text" data-u="' + uIdx + '" data-quizfield="titulo" value="' + escapeHtml(unit.evaluacion.titulo || '') + '">' +
							'</div>' +
							'<div class="cap-cb-field">' +
								'<label>Instrucciones</label>' +
								'<input type="text" data-u="' + uIdx + '" data-quizfield="instrucciones" value="' + escapeHtml(unit.evaluacion.instrucciones || '') + '">' +
							'</div>' +
						'</div>' +
						questionsHtml +
					'</div>';
				}

				card.innerHTML =
					'<div class="cap-cb-card-head">' +
						'<div style="display:flex;align-items:center;gap:10px;">' +
							'<h3>Unidad ' + (uIdx + 1) + '</h3>' +
							statusLabel(st) +
						'</div>' +
						'<div class="cap-cb-block-actions">' +
							'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-action="toggle-regen" data-block="unidad" data-u="' + uIdx + '">🔄 Regenerar unidad</button>' +
							'<button type="button" class="cap-cb-btn cap-cb-btn-approve cap-cb-btn-sm" data-action="approve" data-block="unidad" data-u="' + uIdx + '">✓ Aprobar</button>' +
							'<button type="button" class="cap-cb-btn cap-cb-btn-reject cap-cb-btn-sm" data-action="reject" data-block="unidad" data-u="' + uIdx + '">✕ Rechazar</button>' +
						'</div>' +
					'</div>' +
					'<div class="cap-cb-regen-row" id="cap-regen-unit-' + uIdx + '" hidden>' +
						'<input type="text" id="cap-regen-input-unit-' + uIdx + '" placeholder="Ej. Agrega un ejemplo más práctico y preguntas de análisis de caso...">' +
						'<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" data-action="run-regen" data-block="unidad" data-u="' + uIdx + '">Regenerar con IA</button>' +
					'</div>' +
					'<div class="cap-cb-grid cap-cb-grid-2">' +
						'<div class="cap-cb-field">' +
							'<label>Título de la unidad (sección)</label>' +
							'<input type="text" data-u="' + uIdx + '" data-ufield="titulo" value="' + escapeHtml(unit.titulo || '') + '">' +
						'</div>' +
						'<div class="cap-cb-field">' +
							'<label>Descripción breve de la unidad</label>' +
							'<input type="text" data-u="' + uIdx + '" data-ufield="descripcion" value="' + escapeHtml(unit.descripcion || '') + '">' +
						'</div>' +
					'</div>' +
					lessonsHtml +
					quizHtml;

				unitsContainer.appendChild(card);
			});
		}

		// Sync live edits from inputs/textareas into state.proposal
		reviewWorkspace.addEventListener('input', syncFieldToState);
		reviewWorkspace.addEventListener('change', syncFieldToState);

		function syncFieldToState(e) {
			if (!state.proposal) return;
			var el = e.target;
			var g = state.proposal.general;

			if (el.id === 'cap-studio-style') {
				state.coverStyle = el.value;
				return;
			}
			if (el.id === 'cap-studio-hint') {
				state.coverHint = el.value;
				return;
			}

			var changedBlock = el.dataset.u !== undefined ? state.proposal.unidades[parseInt(el.dataset.u, 10)] : g;
			if (el.matches('input[data-gfield], textarea[data-gfield], [data-gpres], [data-glist], [data-gfaqs], [data-u]')) {
				if (changedBlock) changedBlock._status = 'pending';
				var card = el.closest('.cap-cb-review-card');
				if (card) {
					card.className = 'cap-cb-card cap-cb-review-card is-pending';
					var pill = card.querySelector('.cap-cb-card-head .cap-cb-count-pill');
					if (pill) { pill.className = 'cap-cb-count-pill is-pending'; pill.textContent = 'Pendiente de revisión'; }
				}
				updateCounters();
			}
			if (el.dataset.gfield) {
				g[el.dataset.gfield] = el.value;
			} else if (el.dataset.gpres) {
				if (!g.presentacion || typeof g.presentacion !== 'object') {
					g.presentacion = { bienvenida: '', metodologia: '', que_lograras: '' };
				}
				g.presentacion[el.dataset.gpres] = el.value;
			} else if (el.dataset.glist) {
				g[el.dataset.glist] = linesToArray(el.value);
			} else if (el.dataset.gfaqs) {
				g.faqs = linesToArray(el.value).map(function (line) {
					var parts = line.split('|');
					return {
						pregunta: (parts[0] || '').trim(),
						respuesta: (parts.slice(1).join('|') || '').trim()
					};
				}).filter(function (f) { return f.pregunta !== ''; });
			} else if (el.dataset.u !== undefined) {
				var uIdx = parseInt(el.dataset.u, 10);
				var unit = state.proposal.unidades[uIdx];
				if (!unit) return;

				if (el.dataset.ufield) {
					unit[el.dataset.ufield] = el.value;
				} else if (el.dataset.l !== undefined && el.dataset.s !== undefined && el.dataset.sfield) {
					var lIdxS = parseInt(el.dataset.l, 10);
					var sIdxS = parseInt(el.dataset.s, 10);
					if (unit.lecciones && unit.lecciones[lIdxS] && Array.isArray(unit.lecciones[lIdxS].secciones_teoricas) && unit.lecciones[lIdxS].secciones_teoricas[sIdxS]) {
						unit.lecciones[lIdxS].secciones_teoricas[sIdxS][el.dataset.sfield] = el.value;
					}
				} else if (el.dataset.l !== undefined && el.dataset.llist) {
					var lIdxL = parseInt(el.dataset.l, 10);
					if (unit.lecciones && unit.lecciones[lIdxL]) {
						unit.lecciones[lIdxL][el.dataset.llist] = linesToArray(el.value);
					}
				} else if (el.dataset.l !== undefined && el.dataset.lfield) {
					var lIdx = parseInt(el.dataset.l, 10);
					if (unit.lecciones && unit.lecciones[lIdx]) {
						unit.lecciones[lIdx][el.dataset.lfield] = el.dataset.lfield === 'duracion_min' ? (parseInt(el.value, 10) || 20) : el.value;
					}
				} else if (el.dataset.quizfield && unit.evaluacion) {
					unit.evaluacion[el.dataset.quizfield] = el.value;
				} else if (el.dataset.q !== undefined && unit.evaluacion && unit.evaluacion.preguntas) {
					var qIdx = parseInt(el.dataset.q, 10);
					var q = unit.evaluacion.preguntas[qIdx];
					if (!q) return;
					if (el.dataset.qfield) {
						q[el.dataset.qfield] = el.value;
					} else if (el.dataset.qcorrect) {
						q.indice_correcta = parseInt(el.value, 10) || 0;
					} else if (el.dataset.qtf) {
						q.respuesta_correcta = el.value === '1';
					} else if (el.dataset.qmulti) {
						var idxVal = parseInt(el.value, 10);
						var cur = Array.isArray(q.indices_correctas) ? q.indices_correctas.map(function (n) { return parseInt(n, 10); }) : [];
						if (el.checked) {
							if (cur.indexOf(idxVal) === -1) cur.push(idxVal);
						} else {
							cur = cur.filter(function (n) { return n !== idxVal; });
						}
						q.indices_correctas = cur;
					} else if (el.dataset.qbank) {
						q.banco_palabras = String(el.value || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean);
					} else if (el.dataset.sortidx !== undefined) {
						var sIdx = parseInt(el.dataset.sortidx, 10);
						if (!Array.isArray(q.pasos_ordenados)) q.pasos_ordenados = [];
						q.pasos_ordenados[sIdx] = el.value;
					} else if (el.dataset.matchidx !== undefined) {
						var mIdx = parseInt(el.dataset.matchidx, 10);
						if (!Array.isArray(q.pares)) q.pares = [];
						if (!q.pares[mIdx]) q.pares[mIdx] = { concepto: '', relacion: '' };
						q.pares[mIdx][el.dataset.matchside] = el.value;
					} else if (el.dataset.o !== undefined) {
						var oIdx = parseInt(el.dataset.o, 10);
						if (!Array.isArray(q.opciones)) q.opciones = [];
						q.opciones[oIdx] = el.value;
					}
				}
			}
		}

		// Block action buttons (Approve, Reject, Toggle Regen, Run Regen)
		reviewWorkspace.addEventListener('click', function (e) {
			var btn = e.target.closest('button[data-action]');
			if (!btn || !state.proposal) return;

			var action = btn.dataset.action;
			var block = btn.dataset.block;
			var uIdx = btn.dataset.u !== undefined ? parseInt(btn.dataset.u, 10) : -1;

			if (action === 'approve' || action === 'reject') {
				var newStatus = action === 'approve' ? 'approved' : 'rejected';
				if (block === 'general') {
					state.proposal.general._status = newStatus;
					renderGeneralBlock();
				} else if (block === 'unidad' && state.proposal.unidades[uIdx]) {
					state.proposal.unidades[uIdx]._status = newStatus;
					renderUnitsBlocks();
				}
				updateCounters();
			} else if (action === 'toggle-regen') {
				var row = block === 'general'
					? document.getElementById('cap-regen-general')
					: document.getElementById('cap-regen-unit-' + uIdx);
				if (row) row.hidden = !row.hidden;
			} else if (action === 'run-regen') {
				runBlockRegeneration(btn, block, uIdx);
			} else if (action === 'select-cover') {
				var cid = parseInt(btn.getAttribute('data-cover-id'), 10) || 0;
				state.selectedCoverId = cid;
				state.params.cover_attachment_id = cid;
				markCreatePending();
				renderGeneralBlock();
			} else if (action === 'clear-cover') {
				state.selectedCoverId = 0;
				state.params.cover_attachment_id = 0;
				markCreatePending();
				state.coverStatusMsg = 'Portada removida.';
				renderGeneralBlock();
			} else if (action === 'gen-cover-one') {
				generateCoverOptions([state.coverStyle || 'modern_illustration'], state.covers.length + 1);
			} else if (action === 'gen-cover-three') {
				generateCoverOptions(['modern_illustration', '3d_render', 'realistic_photo'], state.covers.length + 1);
			} else if (action === 'pick-cover-manual') {
				openManualMediaPicker();
			} else if (action === 'gen-lesson-img') {
				generateLessonImage(uIdx, parseInt(btn.dataset.l, 10));
			} else if (action === 'pick-lesson-img') {
				pickLessonImageManual(uIdx, parseInt(btn.dataset.l, 10));
			} else if (action === 'clear-lesson-img') {
				var lClear = parseInt(btn.dataset.l, 10);
				if (state.proposal.unidades[uIdx] && state.proposal.unidades[uIdx].lecciones[lClear]) {
					state.proposal.unidades[uIdx].lecciones[lClear].imagen_id = 0;
					state.proposal.unidades[uIdx].lecciones[lClear].imagen_url = '';
					markCreatePending(uIdx);
					renderUnitsBlocks();
				}
			} else if (action === 'add-theory-part') {
				var lAdd = parseInt(btn.dataset.l, 10);
				var lecAdd = state.proposal.unidades[uIdx] && state.proposal.unidades[uIdx].lecciones[lAdd];
				if (lecAdd) {
					if (!Array.isArray(lecAdd.secciones_teoricas)) lecAdd.secciones_teoricas = [];
					var nextNum = lecAdd.secciones_teoricas.length + 1;
					markCreatePending(uIdx);
					lecAdd.secciones_teoricas.push({
						codigo: (uIdx + 1) + '.' + (lAdd + 1) + '.' + nextNum,
						titulo: '',
						contenido: '',
						punto_clave: ''
					});
					renderUnitsBlocks();
				}
			} else if (action === 'del-theory-part') {
				var lDel = parseInt(btn.dataset.l, 10);
				var sDel = parseInt(btn.dataset.s, 10);
				var lecDel = state.proposal.unidades[uIdx] && state.proposal.unidades[uIdx].lecciones[lDel];
				if (lecDel && Array.isArray(lecDel.secciones_teoricas)) {
					lecDel.secciones_teoricas.splice(sDel, 1);
					markCreatePending(uIdx);
					renderUnitsBlocks();
				}
			}
		});

		function runBlockRegeneration(btn, block, uIdx) {
			hideFeedback();
			var inputEl = block === 'general'
				? document.getElementById('cap-regen-input-general')
				: document.getElementById('cap-regen-input-unit-' + uIdx);
			var instruccion = inputEl ? inputEl.value.trim() : '';
			var currentObj = block === 'general' ? state.proposal.general : state.proposal.unidades[uIdx];

			btn.disabled = true;
			var origText = btn.textContent;
			btn.textContent = 'Regenerando...';

			var fd = new FormData();
			fd.append('action', 'cap_ia_regenerate_block');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('block_type', block);
			fd.append('tema', state.params.tema || '');
			fd.append('publico', state.params.publico || '');
			fd.append('nivel', state.params.nivel || '');
			fd.append('instruccion', instruccion);
			fd.append('current_json', JSON.stringify(currentObj));
			if (block === 'unidad') fd.append('unit_index', String(uIdx));

			fetch(window.capIaAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: fd
			})
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data || !json.data.block) {
						var errMsg = (json && json.data && json.data.message) ? json.data.message : 'No se pudo regenerar el bloque.';
						showFeedback('error', '<strong>Error al regenerar:</strong> ' + escapeHtml(errMsg));
						return;
					}

					var updated = json.data.block;
					updated._status = 'pending';
					state.metrics.regenerations += 1;
					state.metrics.total_tokens += (json.data.total_tokens || 0);

					if (block === 'general') {
						state.proposal.general = updated;
						renderGeneralBlock();
					} else {
						state.proposal.unidades[uIdx] = updated;
						renderUnitsBlocks();
					}
					updateCounters();
				})
				.catch(function (err) {
					showFeedback('error', '<strong>Error de red:</strong> ' + escapeHtml(err && err.message ? err.message : 'Error al regenerar.'));
				})
				.finally(function () {
					btn.disabled = false;
					btn.textContent = origText;
				});
		}

		function markCreatePending(unitIndex) {
			if (!state.proposal) return;
			var block = typeof unitIndex === 'number' ? state.proposal.unidades[unitIndex] : state.proposal.general;
			if (block) block._status = 'pending';
			updateCounters();
		}

		function updateCounters() {
			if (!state.proposal) return;
			var blocks = [state.proposal.general].concat(state.proposal.unidades || []);
			var approved = 0, pending = 0, rejected = 0;

			blocks.forEach(function (b) {
				if (b._status === 'approved') approved++;
				else if (b._status === 'rejected') rejected++;
				else pending++;
			});

			document.getElementById('cap-count-approved').textContent = approved + ' aprobados';
			document.getElementById('cap-count-pending').textContent = pending + ' pendientes';
			document.getElementById('cap-count-rejected').textContent = rejected + ' rechazados';
			document.getElementById('cap-review-telemetry').textContent =
				'IA: ' + (state.metrics.ai_generation_ms / 1000).toFixed(1) + 's · ' + state.metrics.total_tokens + ' tokens';
		}

		function publishApprovedCourse(triggerBtn) {
			if (!state.proposal) return;
			hideFeedback();

			if (state.proposal.general._status !== 'approved') {
				showFeedback('warning', 'Debes <strong>aprobar la Información General</strong> (o pulsar <em>Aprobar todo y Publicar</em>) antes de publicar el curso.');
				return;
			}

			var approvedUnits = (state.proposal.unidades || []).filter(function (u) {
				return u._status === 'approved';
			});

			if (approvedUnits.length === 0) {
				showFeedback('warning', 'Debes <strong>aprobar al menos una unidad</strong> antes de publicar el curso.');
				return;
			}

			var rejectedUnits = (state.proposal.unidades || []).filter(function (u) {
				return u._status === 'rejected';
			}).length;

			var activeBtn = triggerBtn || btnApproveAll || btnSaveDraft;
			var origApproveHtml = btnApproveAll ? btnApproveAll.innerHTML : '';
			var origSaveHtml = btnSaveDraft ? btnSaveDraft.innerHTML : '';
			if (btnApproveAll) btnApproveAll.disabled = true;
			if (btnSaveDraft) btnSaveDraft.disabled = true;
			if (activeBtn) activeBtn.textContent = 'Publicando curso...';

			state.params.publish_mode = 'publish';
			state.params.cover_attachment_id = state.selectedCoverId || 0;

			var payload = {
				general: state.proposal.general,
				unidades: approvedUnits,
				params: state.params,
				metrics: {
					total_seconds: getElapsedSeconds(),
					elapsed_ms: getElapsedMilliseconds(),
					ai_generation_ms: state.metrics.ai_generation_ms,
					total_tokens: state.metrics.total_tokens,
					regenerations: state.metrics.regenerations,
					units_rejected: rejectedUnits
				}
			};

			var fd = new FormData();
			fd.append('action', 'cap_ia_save_draft_course');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('payload', JSON.stringify(payload));

			fetch(window.capIaAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: fd
			})
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						var errMsg = (json && json.data && json.data.message) ? json.data.message : 'No se pudo publicar el curso.';
						showFeedback('error', '<strong>Error al publicar:</strong> ' + escapeHtml(errMsg));
						return;
					}

					var d = json.data;
					stopTimer(d.total_seconds);
					savedCard.hidden = false;
					savedCard.innerHTML =
						'<div class="cap-cb-card-head" style="border-bottom-color:#bbf7d0;">' +
							'<h3 style="color:#065f46;">✓ Curso publicado correctamente en Fundación Capacitamente</h3>' +
							'<span class="cap-cb-count-pill is-approved">Estado: Publicado</span>' +
						'</div>' +
						'<p style="margin:0 0 12px;font-size:14.5px;color:#065f46;"><strong>' + escapeHtml(d.course_title) + '</strong> (ID #' + escapeHtml(d.course_id) + ')</p>' +
						'<p style="margin:0 0 16px;font-size:13.5px;color:#374151;">' + escapeHtml(d.message) + ' · Tiempo total registrado: <strong>' + formatTime(getElapsedSeconds()) + '</strong>.</p>' +
						'<div style="display:flex;flex-wrap:wrap;gap:10px;">' +
							'<a href="' + escapeHtml(d.course_url) + '" class="cap-cb-btn cap-cb-btn-primary" target="_blank" rel="noopener"><span class="dashicons dashicons-external"></span> Ver Curso en la Web</a>' +
							'<a href="' + escapeHtml(d.catalog_url) + '" class="cap-cb-btn cap-cb-btn-outline"><span class="dashicons dashicons-book-alt"></span> Ir a Ver Cursos</a>' +
							'<a href="' + escapeHtml(d.update_ia_url) + '" class="cap-cb-btn cap-cb-btn-outline"><span class="dashicons dashicons-update"></span> Actualizar con IA</a>' +
							'<a href="' + escapeHtml(d.resources_url) + '" class="cap-cb-btn cap-cb-btn-outline"><span class="dashicons dashicons-media-document"></span> Recursos y Guiones</a>' +
						'</div>';
					savedCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
				})
				.catch(function (err) {
					showFeedback('error', '<strong>Error de red al publicar:</strong> ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
				})
				.finally(function () {
					if (btnApproveAll) {
						btnApproveAll.disabled = false;
						btnApproveAll.innerHTML = origApproveHtml;
					}
					if (btnSaveDraft) {
						btnSaveDraft.disabled = false;
						btnSaveDraft.innerHTML = origSaveHtml;
					}
				});
		}

		if (btnApproveAll) {
			btnApproveAll.addEventListener('click', function () {
				if (!state.proposal) return;
				if (state.proposal.general._status !== 'rejected') {
					state.proposal.general._status = 'approved';
				}
				(state.proposal.unidades || []).forEach(function (u) {
					if (u._status !== 'rejected') u._status = 'approved';
				});
				renderAllReviewBlocks();
				publishApprovedCourse(btnApproveAll);
			});
		}

		if (btnSaveDraft) {
			btnSaveDraft.addEventListener('click', function () {
				publishApprovedCourse(btnSaveDraft);
			});
		}
	}

	/* =========================================================================
	   TAB: ACTUALIZAR CURSO EXISTENTE (PASO 3)
	   ========================================================================= */
	function initUpdateCourseTab() {
		var form = document.getElementById('cap-upd-form');
		if (!form || !window.capIaAdmin) return;

		var courseSelect = document.getElementById('cap-upd-course');
		var summaryBar = document.getElementById('cap-upd-course-summary');
		var targetControls = document.getElementById('cap-upd-target-controls');
		var targetTypeSelect = document.getElementById('cap-upd-target-type');
		var itemWrap = document.getElementById('cap-upd-item-wrap');
		var itemLabel = document.getElementById('cap-upd-item-label');
		var itemSelect = document.getElementById('cap-upd-item-id');
		var goalInput = document.getElementById('cap-upd-goal');
		var presetsWrap = document.getElementById('cap-upd-presets');
		var btnPropose = document.getElementById('cap-upd-btn-propose');
		var statusText = document.getElementById('cap-upd-status-text');
		var feedbackBox = document.getElementById('cap-upd-feedback');
		var reviewWorkspace = document.getElementById('cap-upd-review-workspace');
		var changesSummary = document.getElementById('cap-upd-changes-summary');
		var compareGrid = document.getElementById('cap-upd-compare-grid');
		var savedCard = document.getElementById('cap-upd-saved-card');
		var decisionPill = document.getElementById('cap-upd-decision-pill');
		var telemetryEl = document.getElementById('cap-upd-telemetry');
		var btnToggleRegen = document.getElementById('cap-upd-btn-toggle-regen');
		var regenRow = document.getElementById('cap-upd-regen-row');
		var regenInput = document.getElementById('cap-upd-regen-input');
		var btnRunRegen = document.getElementById('cap-upd-btn-run-regen');
		var btnApprove = document.getElementById('cap-upd-btn-approve');
		var btnReject = document.getElementById('cap-upd-btn-reject');
		var btnApply = document.getElementById('cap-upd-btn-apply');
		var timerBadge = document.getElementById('cap-upd-timer-badge');
		var timerText = document.getElementById('cap-upd-timer-text');

		var state = {
			snapshot: null,
			busy: false,
			courseId: 0,
			targetType: 'course_info',
			itemId: 0,
			before: null,
			propuesta: null,
			resumenCambios: [],
			decision: 'pending',
			timerId: null,
			startTs: null,
			metrics: { ai_generation_ms: 0, total_tokens: 0, regenerations: 0 }
		};

		function showFeedback(type, html) {
			feedbackBox.hidden = false;
			feedbackBox.className = 'cap-cb-alert is-' + type;
			feedbackBox.innerHTML = html;
		}
		function hideFeedback() { feedbackBox.hidden = true; }

		function startTimer() {
			if (state.timerId) clearInterval(state.timerId);
			state.startTs = Date.now();
			state.completedSeconds = null;
			if (timerBadge) timerBadge.hidden = false;
			if (timerText) timerText.textContent = '00:00';
			state.timerId = setInterval(function () {
				if (timerText) timerText.textContent = formatTime(getElapsedSeconds());
			}, 1000);
		}
		function stopTimer(seconds) {
			state.completedSeconds = typeof seconds === 'number' ? seconds : getElapsedSeconds();
			if (state.timerId) { clearInterval(state.timerId); state.timerId = null; }
			if (timerText) timerText.textContent = formatTime(state.completedSeconds);
		}
		function getElapsedMilliseconds() {
			return state.completedSeconds != null ? state.completedSeconds * 1000 : (state.startTs ? Math.max(0, Date.now() - state.startTs) : 0);
		}
		function getElapsedSeconds() {
			return state.completedSeconds != null ? state.completedSeconds : (state.startTs ? Math.max(1, Math.ceil(getElapsedMilliseconds() / 1000)) : 0);
		}

		// Preset chips
		if (presetsWrap && goalInput) {
			presetsWrap.addEventListener('click', function (e) {
				var chip = e.target.closest('button[data-goal]');
				if (!chip) return;
				goalInput.value = chip.dataset.goal || '';
				goalInput.focus();
			});
		}

		function loadCourseStructure(courseId, keepSavedCard) {
			hideFeedback();
			if (!keepSavedCard) {
				reviewWorkspace.hidden = true;
				savedCard.hidden = true;
			}
			state.snapshot = null;

			if (!courseId || courseId <= 0) {
				summaryBar.hidden = true;
				targetControls.hidden = true;
				return;
			}

			summaryBar.hidden = false;
			summaryBar.innerHTML = '<span>Cargando estructura real del curso desde LearnPress...</span>';
			targetControls.hidden = true;

			var fd = new FormData();
			fd.append('action', 'cap_ia_load_course_structure');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(courseId));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						summaryBar.hidden = true;
						showFeedback('error', escapeHtml((json && json.data && json.data.message) || 'No se pudo cargar el curso.'));
						return;
					}
					state.snapshot = json.data;
					var d = json.data;
					summaryBar.innerHTML =
						'<div><strong>' + escapeHtml(d.general.nombre) + '</strong> · ' +
						'<span>' + escapeHtml(d.status_label) + '</span> · ' +
						'<span>' + d.total_sections + ' unidades</span> · ' +
						'<span>' + d.total_lessons + ' lecciones</span> · ' +
						'<span>' + d.total_quizzes + ' cuestionarios</span></div>' +
						'<a href="' + escapeHtml(d.builder_url) + '" target="_blank" rel="noopener" style="font-weight:600;color:#4f46e5;text-decoration:none;">Abrir en Course Builder ↗</a>';
					targetControls.hidden = false;
					refreshItemDropdown();
				})
				.catch(function (err) {
					summaryBar.hidden = true;
					showFeedback('error', 'Error de red: ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
				});
		}

		function refreshItemDropdown() {
			if (!state.snapshot) return;
			var type = targetTypeSelect.value;
			itemSelect.innerHTML = '';

			if (type === 'lesson') {
				itemWrap.hidden = false;
				itemLabel.textContent = 'Selecciona la lección a actualizar';
				var countL = 0;
				(state.snapshot.sections || []).forEach(function (sec) {
					if (!sec.lecciones || !sec.lecciones.length) return;
					var grp = document.createElement('optgroup');
					grp.label = sec.titulo;
					sec.lecciones.forEach(function (l) {
						var opt = document.createElement('option');
						opt.value = String(l.id);
						opt.textContent = l.titulo + ' (#' + l.id + ')';
						grp.appendChild(opt);
						countL++;
					});
					itemSelect.appendChild(grp);
				});
				if (countL === 0) {
					itemSelect.innerHTML = '<option value="0">Este curso no tiene lecciones todavía</option>';
				}
			} else if (type === 'quiz') {
				itemWrap.hidden = false;
				itemLabel.textContent = 'Selecciona el cuestionario a actualizar';
				var countQ = 0;
				(state.snapshot.sections || []).forEach(function (sec) {
					if (!sec.cuestionarios || !sec.cuestionarios.length) return;
					var grp = document.createElement('optgroup');
					grp.label = sec.titulo;
					sec.cuestionarios.forEach(function (q) {
						var opt = document.createElement('option');
						opt.value = String(q.id);
						opt.textContent = q.titulo + ' (' + (q.preguntas ? q.preguntas.length : 0) + ' preg.)';
						grp.appendChild(opt);
						countQ++;
					});
					itemSelect.appendChild(grp);
				});
				if (countQ === 0) {
					itemSelect.innerHTML = '<option value="0">Este curso no tiene cuestionarios todavía</option>';
				}
			} else {
				itemWrap.hidden = true;
			}
		}

		courseSelect.addEventListener('change', function () {
			loadCourseStructure(parseInt(courseSelect.value, 10) || 0);
		});
		targetTypeSelect.addEventListener('change', refreshItemDropdown);

		// Auto-load if preselected from LearnPress row action
		var preId = parseInt(form.dataset.preselected || '0', 10);
		if (preId > 0) {
			loadCourseStructure(preId);
		}

		function requestProposal(customGoal, isRegen) {
			if (state.busy) return;
			hideFeedback();
			savedCard.hidden = true;

			var courseId = parseInt(courseSelect.value, 10) || 0;
			var targetType = targetTypeSelect.value;
			var itemId = (targetType === 'lesson' || targetType === 'quiz') ? (parseInt(itemSelect.value, 10) || 0) : 0;

			if (!courseId) {
				showFeedback('warning', 'Selecciona primero un curso de LearnPress.');
				return;
			}
			if ((targetType === 'lesson' || targetType === 'quiz') && !itemId) {
				showFeedback('warning', 'Este curso no tiene elementos de ese tipo para actualizar. Elige otra opción.');
				return;
			}

			if (!isRegen) {
				startTimer();
				state.metrics = { ai_generation_ms: 0, total_tokens: 0, regenerations: 0 };
			}

			state.busy = true;
			state.decision = 'pending';
			state.courseId = courseId;
			reviewWorkspace.hidden = true;
			updateDecisionUI();
			var activeBtn = isRegen ? btnRunRegen : btnPropose;
			activeBtn.disabled = true;
			var origHtml = activeBtn.innerHTML;
			activeBtn.textContent = isRegen ? 'Regenerando...' : 'Analizando y generando propuesta...';
			statusText.textContent = 'Consultando a la IA con el contenido real actual del curso...';

			var fd = new FormData();
			fd.append('action', 'cap_ia_propose_course_update');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(courseId));
			fd.append('target_type', targetType);
			fd.append('item_id', String(itemId));
			fd.append('update_goal', customGoal || goalInput.value.trim());

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						showFeedback('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudo generar la propuesta.'));
						if (!isRegen) stopTimer();
						return;
					}

					var d = json.data;
					state.targetType = d.target_type;
					state.itemId = d.item_id;
					state.before = d.before;
					state.propuesta = d.propuesta;
					state.resumenCambios = d.resumen_cambios || [];
					state.decision = 'pending';
					state.metrics.ai_generation_ms += d.elapsed_ms || 0;
					state.metrics.total_tokens += (d.total_tokens || 0);
					if (isRegen) state.metrics.regenerations += 1;

					renderComparison();
					updateDecisionUI();
					reviewWorkspace.hidden = false;
					if (regenRow) regenRow.hidden = true;
					reviewWorkspace.scrollIntoView({ behavior: 'smooth', block: 'start' });
					statusText.textContent = 'Propuesta lista. Compara Antes vs. Propuesta IA, edita si deseas y aprueba antes de aplicar.';
				})
				.catch(function (err) {
					showFeedback('error', '<strong>Error de red:</strong> ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
					if (!isRegen) stopTimer();
				})
				.finally(function () {
					state.busy = false;
					updateDecisionUI();
					activeBtn.disabled = false;
					activeBtn.innerHTML = origHtml;
				});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			requestProposal(goalInput.value.trim(), false);
		});

		if (btnToggleRegen) {
			btnToggleRegen.addEventListener('click', function () {
				regenRow.hidden = !regenRow.hidden;
				if (!regenRow.hidden && regenInput) regenInput.focus();
			});
		}

		if (btnRunRegen) {
			btnRunRegen.addEventListener('click', function () {
				var base = goalInput.value.trim();
				var extra = regenInput ? regenInput.value.trim() : '';
				var combined = (base ? base + ' | ' : '') + (extra || 'Genera una alternativa más clara y práctica.');
				requestProposal(combined, true);
			});
		}

		function updateDecisionUI() {
			[btnApprove, btnReject, btnPropose, btnRunRegen, courseSelect, targetTypeSelect, itemSelect].forEach(function (el) { if (el) el.disabled = state.busy; });
			compareGrid.querySelectorAll('input,textarea,select').forEach(function (el) { el.disabled = state.busy; });
			if (state.decision === 'approved') {
				decisionPill.className = 'cap-cb-count-pill is-approved';
				decisionPill.textContent = 'Propuesta aprobada';
				btnApply.disabled = state.busy;
			} else if (state.decision === 'rejected') {
				decisionPill.className = 'cap-cb-count-pill is-rejected';
				decisionPill.textContent = 'Propuesta rechazada';
				btnApply.disabled = true;
			} else {
				decisionPill.className = 'cap-cb-count-pill is-pending';
				decisionPill.textContent = 'Pendiente de validación';
				btnApply.disabled = true;
			}

			var afterCol = compareGrid.querySelector('.cap-cb-compare-col.is-after');
			if (afterCol) {
				afterCol.className = 'cap-cb-compare-col is-after is-' + state.decision;
			}
			telemetryEl.textContent =
				'IA: ' + (state.metrics.ai_generation_ms / 1000).toFixed(1) + 's · ' + state.metrics.total_tokens + ' tokens';
		}

		if (btnApprove) {
			btnApprove.addEventListener('click', function () {
				state.decision = 'approved';
				updateDecisionUI();
			});
		}
		if (btnReject) {
			btnReject.addEventListener('click', function () {
				state.decision = 'rejected';
				updateDecisionUI();
			});
		}

		function renderComparison() {
			if (state.resumenCambios.length) {
				changesSummary.hidden = false;
				changesSummary.innerHTML =
					'<div class="cap-cb-card-head" style="margin-bottom:10px;padding-bottom:8px;">' +
						'<h3>Resumen de mejoras propuestas por la IA</h3>' +
						'<span class="cap-cb-soft-tag">' + state.resumenCambios.length + ' mejoras</span>' +
					'</div>' +
					'<ul class="cap-cb-changes-list">' +
						state.resumenCambios.map(function (c) { return '<li>' + escapeHtml(c) + '</li>'; }).join('') +
					'</ul>';
			} else {
				changesSummary.hidden = true;
			}

			var beforeHtml = '';
			var afterHtml = '';
			var b = state.before || {};
			var p = state.propuesta || {};

			if (state.targetType === 'course_info') {
				var bFaqs = (b.faqs || []).map(function (f) { return f.pregunta + ' | ' + f.respuesta; }).join('\n');
				var pFaqs = (p.faqs || []).map(function (f) { return f.pregunta + ' | ' + f.respuesta; }).join('\n');

				beforeHtml =
					'<div class="cap-cb-field"><label>Nombre actual</label><div class="cap-cb-before-box">' + escapeHtml(b.nombre || '') + '</div></div>' +
					'<div class="cap-cb-field"><label>Descripción actual</label><div class="cap-cb-before-box">' + escapeHtml(b.descripcion || '(Vacía)') + '</div></div>' +
					'<div class="cap-cb-field"><label>Requisitos actuales</label><div class="cap-cb-before-box">' + escapeHtml(arrayToLines(b.requisitos) || '(Sin definir)') + '</div></div>' +
					'<div class="cap-cb-field"><label>Audiencia actual</label><div class="cap-cb-before-box">' + escapeHtml(arrayToLines(b.audiencia) || '(Sin definir)') + '</div></div>' +
					'<div class="cap-cb-field"><label>Características clave actuales</label><div class="cap-cb-before-box">' + escapeHtml(arrayToLines(b.caracteristicas_clave) || '(Sin definir)') + '</div></div>' +
					'<div class="cap-cb-field"><label>FAQs actuales</label><div class="cap-cb-before-box">' + escapeHtml(bFaqs || '(Sin definir)') + '</div></div>';

				afterHtml =
					'<div class="cap-cb-field"><label>Nombre propuesto</label><input type="text" data-pfield="nombre" value="' + escapeHtml(p.nombre || '') + '"></div>' +
					'<div class="cap-cb-field"><label>Descripción propuesta</label><textarea rows="4" data-pfield="descripcion">' + escapeHtml(p.descripcion || '') + '</textarea></div>' +
					'<div class="cap-cb-field"><label>Requisitos (1 por línea)</label><textarea rows="3" data-plist="requisitos">' + escapeHtml(arrayToLines(p.requisitos)) + '</textarea></div>' +
					'<div class="cap-cb-field"><label>Audiencia objetivo (1 por línea)</label><textarea rows="3" data-plist="audiencia">' + escapeHtml(arrayToLines(p.audiencia)) + '</textarea></div>' +
					'<div class="cap-cb-field"><label>Características clave (1 por línea)</label><textarea rows="3" data-plist="caracteristicas_clave">' + escapeHtml(arrayToLines(p.caracteristicas_clave)) + '</textarea></div>' +
					'<div class="cap-cb-field"><label>FAQs (Pregunta | Respuesta)</label><textarea rows="3" data-pfaqs="faqs">' + escapeHtml(pFaqs) + '</textarea></div>';
			} else if (state.targetType === 'lesson') {
				beforeHtml =
					'<div class="cap-cb-field"><label>Título actual</label><div class="cap-cb-before-box">' + escapeHtml(b.titulo || '') + '</div></div>' +
					'<div class="cap-cb-field"><label>Duración actual (min)</label><div class="cap-cb-before-box">' + escapeHtml(b.duracion_min || 25) + ' min</div></div>' +
					'<div class="cap-cb-field"><label>Contenido actual</label><div class="cap-cb-before-box" style="max-height:380px;">' + escapeHtml(b.contenido || '(Vacío)') + '</div></div>';

				afterHtml =
					'<div class="cap-cb-field"><label>Título propuesto</label><input type="text" data-pfield="titulo" value="' + escapeHtml(p.titulo || '') + '"></div>' +
					'<div class="cap-cb-field"><label>Duración (minutos)</label><input type="number" min="5" max="240" data-pnum="duracion_min" value="' + escapeHtml(p.duracion_min || 25) + '"></div>' +
					'<div class="cap-cb-field"><label>Contenido educativo actualizado</label><textarea rows="8" data-pfield="contenido">' + escapeHtml(p.contenido || '') + '</textarea></div>' +
					'<div class="cap-cb-field"><label>Actividad práctica</label><textarea rows="3" data-pfield="actividad">' + escapeHtml(p.actividad || '') + '</textarea></div>';
			} else if (state.targetType === 'quiz') {
				var bPre = (b.preguntas || []).map(function (q, i) {
					return (i + 1) + '. ' + q.enunciado + '\n   Opciones: ' + (q.opciones || []).join(' / ') +
						'\n   Retroalimentación: ' + (q.retroalimentacion || '(Sin retroalimentación)');
				}).join('\n\n');

				beforeHtml =
					'<div class="cap-cb-field"><label>Título actual</label><div class="cap-cb-before-box">' + escapeHtml(b.titulo || '') + '</div></div>' +
					'<div class="cap-cb-field"><label>Preguntas actuales (' + (b.preguntas ? b.preguntas.length : 0) + ')</label><div class="cap-cb-before-box" style="max-height:480px;">' + escapeHtml(bPre || '(Sin preguntas)') + '</div></div>';

				var qCards = (p.preguntas || []).map(function (q, qIdx) {
					var optsHtml = (q.opciones || ['', '', '', '']).map(function (opt, oIdx) {
						var chk = (parseInt(q.indice_correcta, 10) === oIdx) ? ' checked' : '';
						return '<label class="cap-cb-option-row">' +
							'<input type="radio" name="cap_updq_' + qIdx + '" value="' + oIdx + '" data-uq="' + qIdx + '" data-uqcorrect="1"' + chk + '>' +
							'<input type="text" data-uq="' + qIdx + '" data-uo="' + oIdx + '" value="' + escapeHtml(opt) + '">' +
						'</label>';
					}).join('');

					return '<div class="cap-cb-question-card">' +
						'<div class="cap-cb-field"><label>Pregunta ' + (qIdx + 1) + '</label><input type="text" data-uq="' + qIdx + '" data-uqfield="enunciado" value="' + escapeHtml(q.enunciado || '') + '"></div>' +
						'<div class="cap-cb-options-grid">' + optsHtml + '</div>' +
						'<div class="cap-cb-field" style="margin-bottom:0;"><label>Retroalimentación pedagógica</label><textarea rows="2" data-uq="' + qIdx + '" data-uqfield="retroalimentacion">' + escapeHtml(q.retroalimentacion || '') + '</textarea></div>' +
					'</div>';
				}).join('');

				afterHtml =
					'<div class="cap-cb-field"><label>Título del cuestionario</label><input type="text" data-pfield="titulo" value="' + escapeHtml(p.titulo || '') + '"></div>' +
					'<div class="cap-cb-field"><label>Instrucciones</label><input type="text" data-pfield="instrucciones" value="' + escapeHtml(p.instrucciones || '') + '"></div>' +
					qCards;
			} else {
				// new_unit
				var curUnits = (b.unidades_actuales || []).map(function (t, i) { return (i + 1) + '. ' + t; }).join('\n');
				beforeHtml =
					'<div class="cap-cb-field"><label>Unidades actuales del curso (' + (b.total_unidades || 0) + ')</label>' +
					'<div class="cap-cb-before-box" style="max-height:360px;">' + escapeHtml(curUnits || '(Sin unidades todavía)') + '</div></div>' +
					'<p class="cap-cb-help">La nueva unidad aprobada se añadirá al final del programa actual sin borrar ni alterar las unidades existentes.</p>';

				var lecCards = (p.lecciones || []).map(function (lec, lIdx) {
					return '<div class="cap-cb-subitem">' +
						'<div class="cap-cb-subitem-title"><span>Nueva Lección ' + (lIdx + 1) + '</span><span><input type="number" min="5" max="240" style="width:68px;padding:3px 7px;" data-ul="' + lIdx + '" data-ulfield="duracion_min" value="' + escapeHtml(lec.duracion_min || 25) + '"> min</span></div>' +
						'<div class="cap-cb-field"><label>Título</label><input type="text" data-ul="' + lIdx + '" data-ulfield="titulo" value="' + escapeHtml(lec.titulo || '') + '"></div>' +
						'<div class="cap-cb-field"><label>Contenido</label><textarea rows="4" data-ul="' + lIdx + '" data-ulfield="contenido">' + escapeHtml(lec.contenido || '') + '</textarea></div>' +
						'<div class="cap-cb-field" style="margin-bottom:0;"><label>Actividad práctica</label><textarea rows="2" data-ul="' + lIdx + '" data-ulfield="actividad">' + escapeHtml(lec.actividad || '') + '</textarea></div>' +
					'</div>';
				}).join('');

				var evHtml = '';
				if (p.evaluacion && Array.isArray(p.evaluacion.preguntas)) {
					evHtml = '<div class="cap-cb-quiz-box"><div class="cap-cb-subitem-title"><span>Evaluación de la nueva unidad (' + p.evaluacion.preguntas.length + ' preguntas)</span></div>' +
						'<div class="cap-cb-field"><label>Título</label><input type="text" data-uevfield="titulo" value="' + escapeHtml(p.evaluacion.titulo || '') + '"></div>' +
						p.evaluacion.preguntas.map(function (q, qIdx) {
							return '<div class="cap-cb-question-card">' +
								'<div class="cap-cb-field"><label>Pregunta ' + (qIdx + 1) + '</label><input type="text" data-uevq="' + qIdx + '" data-uevqfield="enunciado" value="' + escapeHtml(q.enunciado || '') + '"></div>' +
								'<div class="cap-cb-field" style="margin-bottom:0;"><label>Retroalimentación</label><textarea rows="2" data-uevq="' + qIdx + '" data-uevqfield="retroalimentacion">' + escapeHtml(q.retroalimentacion || '') + '</textarea></div>' +
							'</div>';
						}).join('') +
					'</div>';
				}

				afterHtml =
					'<div class="cap-cb-field"><label>Título de la nueva unidad</label><input type="text" data-pfield="titulo" value="' + escapeHtml(p.titulo || '') + '"></div>' +
					'<div class="cap-cb-field"><label>Descripción de la unidad</label><input type="text" data-pfield="descripcion" value="' + escapeHtml(p.descripcion || '') + '"></div>' +
					lecCards + evHtml;
			}

			compareGrid.innerHTML =
				'<div class="cap-cb-compare-col is-before">' +
					'<div class="cap-cb-card-head"><h3>Antes (Actual en LearnPress)</h3><span class="cap-cb-soft-tag" style="background:#f1f5f9;color:#475569;">Solo lectura</span></div>' +
					beforeHtml +
				'</div>' +
				'<div class="cap-cb-compare-col is-after is-' + state.decision + '">' +
					'<div class="cap-cb-card-head"><h3>Propuesta IA (Editable)</h3><span class="cap-cb-soft-tag">Puedes ajustar antes de aprobar</span></div>' +
					afterHtml +
				'</div>';
		}

		// Sync live edits on the right-hand proposal column
		compareGrid.addEventListener('input', syncUpdateProposal);
		compareGrid.addEventListener('change', syncUpdateProposal);

		function syncUpdateProposal(e) {
			if (!state.propuesta || state.busy) return;
			var el = e.target;
			var p = state.propuesta;
			state.decision = 'pending';
			updateDecisionUI();

			if (el.dataset.pfield) {
				p[el.dataset.pfield] = el.value;
			} else if (el.dataset.pnum) {
				p[el.dataset.pnum] = parseInt(el.value, 10) || 25;
			} else if (el.dataset.plist) {
				p[el.dataset.plist] = linesToArray(el.value);
			} else if (el.dataset.pfaqs) {
				p.faqs = linesToArray(el.value).map(function (line) {
					var parts = line.split('|');
					return { pregunta: (parts[0] || '').trim(), respuesta: (parts.slice(1).join('|') || '').trim() };
				}).filter(function (f) { return f.pregunta !== ''; });
			} else if (el.dataset.uq !== undefined && Array.isArray(p.preguntas)) {
				var q = p.preguntas[parseInt(el.dataset.uq, 10)];
				if (!q) return;
				if (el.dataset.uqfield) q[el.dataset.uqfield] = el.value;
				else if (el.dataset.uqcorrect) q.indice_correcta = parseInt(el.value, 10) || 0;
				else if (el.dataset.uo !== undefined) q.opciones[parseInt(el.dataset.uo, 10)] = el.value;
			} else if (el.dataset.ul !== undefined && Array.isArray(p.lecciones)) {
				var lec = p.lecciones[parseInt(el.dataset.ul, 10)];
				if (lec && el.dataset.ulfield) {
					lec[el.dataset.ulfield] = el.dataset.ulfield === 'duracion_min' ? (parseInt(el.value, 10) || 25) : el.value;
				}
			} else if (el.dataset.uevfield && p.evaluacion) {
				p.evaluacion[el.dataset.uevfield] = el.value;
			} else if (el.dataset.uevq !== undefined && p.evaluacion && Array.isArray(p.evaluacion.preguntas)) {
				var eq = p.evaluacion.preguntas[parseInt(el.dataset.uevq, 10)];
				if (eq && el.dataset.uevqfield) eq[el.dataset.uevqfield] = el.value;
			}
		}

		if (btnApply) {
			btnApply.addEventListener('click', function () {
				if (state.busy || state.decision !== 'approved' || !state.propuesta) {
					showFeedback('warning', 'Debes aprobar la propuesta antes de aplicarla en LearnPress.');
					return;
				}
				hideFeedback();
				state.busy = true;
				updateDecisionUI();
				btnApply.disabled = true;
				var origHtml = btnApply.innerHTML;
				btnApply.textContent = 'Aplicando en LearnPress...';

				var payload = {
					course_id: state.courseId,
					target_type: state.targetType,
					item_id: state.itemId,
					propuesta: state.propuesta,
					approval: state.decision,
					metrics: {
						total_seconds: getElapsedSeconds(),
					elapsed_ms: getElapsedMilliseconds(),
						ai_generation_ms: state.metrics.ai_generation_ms,
						total_tokens: state.metrics.total_tokens,
						regenerations: state.metrics.regenerations
					}
				};

				var fd = new FormData();
				fd.append('action', 'cap_ia_apply_course_update');
				fd.append('nonce', window.capIaAdmin.nonce);
				fd.append('payload', JSON.stringify(payload));

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (!json || !json.success || !json.data) {
							showFeedback('error', '<strong>Error al aplicar:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'desconocido'));
							btnApply.disabled = state.busy;
							return;
						}
						var d = json.data;
						stopTimer(d.total_seconds);
						state.decision = 'pending';
						reviewWorkspace.hidden = true;
						savedCard.hidden = false;
						savedCard.innerHTML =
							'<div class="cap-cb-card-head" style="border-bottom-color:#bbf7d0;">' +
								'<h3 style="color:#065f46;">✓ Actualización aplicada en LearnPress</h3>' +
								'<span class="cap-cb-count-pill is-approved">Validada y guardada</span>' +
							'</div>' +
							'<p style="margin:0 0 10px;font-size:14px;color:#065f46;"><strong>' + escapeHtml(d.course_title) + '</strong> (ID #' + escapeHtml(d.course_id) + ')</p>' +
							'<p style="margin:0 0 16px;font-size:13.5px;color:#374151;">' + escapeHtml(d.message) + ' · Tiempo registrado: <strong>' + formatTime(getElapsedSeconds()) + '</strong>.</p>' +
							'<div style="display:flex;flex-wrap:wrap;gap:10px;">' +
								'<a href="' + escapeHtml(d.course_builder_url) + '" class="cap-cb-btn cap-cb-btn-primary" target="_blank" rel="noopener">Abrir en Course Builder</a>' +
								'<a href="' + escapeHtml(d.wp_edit_url) + '" class="cap-cb-btn cap-cb-btn-outline" target="_blank" rel="noopener">Ver en WordPress</a>' +
							'</div>';
						savedCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
						// Refresh course structure silently without hiding the success confirmation card
						loadCourseStructure(d.course_id, true);
					})
					.catch(function (err) {
						showFeedback('error', '<strong>Error de red:</strong> ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
						btnApply.disabled = state.busy;
					})
					.finally(function () {
						state.busy = false;
						updateDecisionUI();
						btnApply.innerHTML = origHtml;
					});
			});
		}
	}

	/* =========================================================================
	   TAB: RECURSOS Y GUIONES MULTIMEDIA (PASO 4)
	   ========================================================================= */
	function initResourcesTab() {
		var form = document.getElementById('cap-res-form');
		if (!form || !window.capIaAdmin) return;

		var courseSelect = document.getElementById('cap-res-course');
		var lessonSelect = document.getElementById('cap-res-lesson');
		var typeSelect = document.getElementById('cap-res-type');
		var notesInput = document.getElementById('cap-res-notes');
		var btnGenerate = document.getElementById('cap-res-btn-generate');
		var statusText = document.getElementById('cap-res-status-text');
		var feedbackBox = document.getElementById('cap-res-feedback');
		var reviewWorkspace = document.getElementById('cap-res-review-workspace');
		var decisionPill = document.getElementById('cap-res-decision-pill');
		var telemetryEl = document.getElementById('cap-res-telemetry');
		var editorCard = document.getElementById('cap-res-editor-card');
		var editTitle = document.getElementById('cap-res-edit-title');
		var editSummary = document.getElementById('cap-res-edit-summary');
		var editContent = document.getElementById('cap-res-edit-content');
		var btnRegen = document.getElementById('cap-res-btn-regen');
		var btnApprove = document.getElementById('cap-res-btn-approve');
		var btnReject = document.getElementById('cap-res-btn-reject');
		var btnAttach = document.getElementById('cap-res-btn-attach');
		var btnDownloadTxt = document.getElementById('cap-res-btn-download-txt');
		var btnPrintPdf = document.getElementById('cap-res-btn-print-pdf');
		var savedCard = document.getElementById('cap-res-saved-card');
		var timerBadge = document.getElementById('cap-res-timer-badge');
		var timerText = document.getElementById('cap-res-timer-text');

		var state = {
			courseId: 0,
			courseTitle: '',
			lessonId: 0,
			resourceType: 'guia_estudio',
			operationId: '',
			deliveryPending: false,
			busy: false,
			decision: 'pending',
			timerId: null,
			startTs: null,
			metrics: { ai_generation_ms: 0, total_tokens: 0, regenerations: 0 }
		};

		function showFeedback(type, html) {
			feedbackBox.hidden = false;
			feedbackBox.className = 'cap-cb-alert is-' + type;
			feedbackBox.innerHTML = html;
		}
		function hideFeedback() { feedbackBox.hidden = true; }

		function startTimer() {
			if (state.timerId) clearInterval(state.timerId);
			state.startTs = Date.now();
			state.completedSeconds = null;
			if (timerBadge) timerBadge.hidden = false;
			if (timerText) timerText.textContent = '00:00';
			state.timerId = setInterval(function () {
				if (timerText) timerText.textContent = formatTime(getElapsedSeconds());
			}, 1000);
		}
		function stopTimer(seconds) {
			state.completedSeconds = typeof seconds === 'number' ? seconds : getElapsedSeconds();
			if (state.timerId) { clearInterval(state.timerId); state.timerId = null; }
			if (timerText) timerText.textContent = formatTime(state.completedSeconds);
		}
		function getElapsedMilliseconds() {
			return state.completedSeconds != null ? state.completedSeconds * 1000 : (state.startTs ? Math.max(0, Date.now() - state.startTs) : 0);
		}
		function getElapsedSeconds() {
			return state.completedSeconds != null ? state.completedSeconds : (state.startTs ? Math.max(1, Math.ceil(getElapsedMilliseconds() / 1000)) : 0);
		}

		// Load course lessons when course changes
		courseSelect.addEventListener('change', function () {
			var cid = parseInt(courseSelect.value, 10) || 0;
			lessonSelect.innerHTML = '<option value="0">Todo el curso (general)</option>';
			lessonSelect.disabled = true;
			if (!cid) return;

			var fd = new FormData();
			fd.append('action', 'cap_ia_load_course_structure');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(cid));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) return;
					(json.data.sections || []).forEach(function (sec) {
						if (!sec.lecciones || !sec.lecciones.length) return;
						var grp = document.createElement('optgroup');
						grp.label = sec.titulo;
						sec.lecciones.forEach(function (l) {
							var opt = document.createElement('option');
							opt.value = String(l.id);
							opt.textContent = l.titulo;
							grp.appendChild(opt);
						});
						lessonSelect.appendChild(grp);
					});
					lessonSelect.disabled = false;
				})
				.catch(function () { lessonSelect.disabled = false; });
		});

		function updateDecisionUI() {
			var approved = (state.decision === 'approved') && !state.busy && !state.deliveryPending;
			[btnGenerate, btnRegen, btnApprove, btnReject, courseSelect, lessonSelect, typeSelect, editTitle, editSummary, editContent].forEach(function (el) { if (el) el.disabled = state.busy || state.deliveryPending; });
			btnAttach.disabled = !approved;
			btnDownloadTxt.disabled = !approved;
			btnPrintPdf.disabled = !approved;
			editorCard.className = 'cap-cb-card cap-cb-review-card is-' + state.decision;

			if (approved) {
				decisionPill.className = 'cap-cb-count-pill is-approved';
				decisionPill.textContent = 'Recurso aprobado';
			} else if (state.decision === 'rejected') {
				decisionPill.className = 'cap-cb-count-pill is-rejected';
				decisionPill.textContent = 'Recurso rechazado';
			} else {
				decisionPill.className = 'cap-cb-count-pill is-pending';
				decisionPill.textContent = 'Pendiente de revisión';
			}

			telemetryEl.textContent =
				'IA: ' + (state.metrics.ai_generation_ms / 1000).toFixed(1) + 's · ' + state.metrics.total_tokens + ' tokens';
		}

		function runGeneration(isRegen) {
			if (state.busy || state.deliveryPending) return;
			hideFeedback();
			savedCard.hidden = true;

			var cid = parseInt(courseSelect.value, 10) || 0;
			if (!cid) {
				showFeedback('warning', 'Selecciona primero un curso de LearnPress.');
				return;
			}

			if (!isRegen || state.completedSeconds != null) {
				state.operationId = '';
				startTimer();
				state.metrics = { ai_generation_ms: 0, total_tokens: 0, regenerations: 0 };
			}

			state.busy = true;
			state.decision = 'pending';
			reviewWorkspace.hidden = true;
			updateDecisionUI();
			var activeBtn = isRegen ? btnRegen : btnGenerate;
			activeBtn.disabled = true;
			var origHtml = activeBtn.innerHTML;
			activeBtn.textContent = isRegen ? 'Regenerando...' : 'Generando recurso con IA...';
			statusText.textContent = 'Redactando material estructurado con base en el contenido del curso...';

			var fd = new FormData();
			fd.append('action', 'cap_ia_generate_resource');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(cid));
			fd.append('lesson_id', String(parseInt(lessonSelect.value, 10) || 0));
			fd.append('resource_type', typeSelect.value);
			fd.append('notes', notesInput.value.trim());
			fd.append('operation_id', state.operationId);

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data || !json.data.resource) {
						showFeedback('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudo generar el recurso.'));
						if (!isRegen) stopTimer();
						return;
					}
					var d = json.data;
					state.operationId = d.operation_id;
					state.courseId = d.course_id;
					state.courseTitle = d.course_title;
					state.lessonId = d.lesson_id;
					state.resourceType = d.resource_type;
					state.decision = 'pending';
					state.metrics.ai_generation_ms += d.elapsed_ms || 0;
					state.metrics.total_tokens += (d.total_tokens || 0);
					if (isRegen) state.metrics.regenerations += 1;

					editTitle.value = d.resource.titulo || '';
					editSummary.value = d.resource.resumen || '';
					editContent.value = d.resource.contenido || '';

					updateDecisionUI();
					reviewWorkspace.hidden = false;
					reviewWorkspace.scrollIntoView({ behavior: 'smooth', block: 'start' });
					statusText.textContent = 'Material generado. Edita si lo deseas y pulsa Aprobar para descargarlo o adjuntarlo.';
				})
				.catch(function (err) {
					showFeedback('error', '<strong>Error de red:</strong> ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
					if (!isRegen) stopTimer();
				})
				.finally(function () {
					state.busy = false;
					updateDecisionUI();
					activeBtn.disabled = false;
					activeBtn.innerHTML = origHtml;
				});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			runGeneration(false);
		});
		if (btnRegen) btnRegen.addEventListener('click', function () { runGeneration(true); });
		if (btnApprove) btnApprove.addEventListener('click', function () { state.decision = 'approved'; updateDecisionUI(); });
		if (btnReject) btnReject.addEventListener('click', function () { state.decision = 'rejected'; updateDecisionUI(); });

		[editTitle, editSummary, editContent].forEach(function (field) {
			field.addEventListener('input', function () { state.decision = 'pending'; updateDecisionUI(); });
		});

		function resourceFormData(action) {
			var fd = new FormData();
			fd.append('action', action);
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(state.courseId));
			fd.append('lesson_id', String(state.lessonId));
			fd.append('resource_type', state.resourceType);
			fd.append('operation_id', state.operationId);
			fd.append('approval', state.decision);
			fd.append('titulo', editTitle.value.trim());
			fd.append('contenido', editContent.value);
			fd.append('total_seconds', String(getElapsedSeconds()));
			fd.append('elapsed_ms', String(getElapsedMilliseconds()));
			fd.append('ai_generation_ms', String(state.metrics.ai_generation_ms));
			fd.append('total_tokens', String(state.metrics.total_tokens));
			fd.append('regenerations', String(state.metrics.regenerations));
			return fd;
		}

		function completeDelivery(delivery) {
			if (state.deliveryPending || state.completedSeconds != null) return;
			state.deliveryPending = true;
			updateDecisionUI();
			var fd = resourceFormData('cap_ia_complete_resource');
			fd.append('delivery', delivery);
			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (response) { return response.json(); })
				.then(function (json) {
					if (!json || !json.success) throw new Error((json && json.data && json.data.message) || 'No se pudo registrar el tiempo.');
					stopTimer(json.data.total_seconds);
					statusText.textContent = 'Entrega registrada. Tiempo total: ' + formatTime(getElapsedSeconds()) + '.';
				})
				.catch(function (err) { showFeedback('warning', escapeHtml(err.message) + ' Puedes repetir la entrega para registrar la medición.'); })
				.finally(function () { state.deliveryPending = false; updateDecisionUI(); });
		}

		if (btnDownloadTxt) {
			btnDownloadTxt.addEventListener('click', function () {
				if (state.decision !== 'approved' || state.busy || state.deliveryPending) return;
				var titulo = editTitle.value.trim() || 'recurso-capacitamente';
				var body = 'FUNDACIÓN CAPACITAMENTE — RECURSO EDUCATIVO\n' +
					'Curso: ' + state.courseTitle + '\n' +
					'Título: ' + titulo + '\n\n' +
					editContent.value;
				var blob = new Blob([body], { type: 'text/plain;charset=utf-8' });
				var url = URL.createObjectURL(blob);
				var a = document.createElement('a');
				a.href = url;
				a.download = titulo.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') + '.txt';
				document.body.appendChild(a);
				a.click();
				document.body.removeChild(a);
				URL.revokeObjectURL(url);
				completeDelivery('download_txt');
			});
		}

		if (btnPrintPdf) {
			btnPrintPdf.addEventListener('click', function () {
				if (state.decision !== 'approved' || state.busy || state.deliveryPending) return;
				var w = window.open('', '_blank', 'width=900,height=700');
				if (!w) return;
				w.document.write(
					'<!doctype html><html lang="es"><head><meta charset="utf-8"><title>' + escapeHtml(editTitle.value) + '</title>' +
					'<style>body{font-family:Segoe UI,Arial,sans-serif;max-width:780px;margin:36px auto;color:#111827;line-height:1.65;}' +
					'.hdr{border-bottom:3px solid #0277bd;padding-bottom:14px;margin-bottom:24px;}' +
					'.hdr small{color:#0277bd;font-weight:700;text-transform:uppercase;letter-spacing:.05em;}' +
					'.hdr h1{margin:6px 0 4px;font-size:22px;}' +
					'.content{white-space:pre-wrap;font-size:14px;}</style></head><body>' +
					'<div class="hdr"><small>Fundación Capacitamente · Recurso Educativo</small>' +
					'<h1>' + escapeHtml(editTitle.value) + '</h1>' +
					'<div>Curso: <strong>' + escapeHtml(state.courseTitle) + '</strong></div></div>' +
					'<div class="content">' + escapeHtml(editContent.value) + '</div>' +
					'</body></html>'
				);
				w.document.close();
				w.focus();
				setTimeout(function () { w.print(); completeDelivery('print_pdf'); }, 250);
			});
		}

		if (btnAttach) {
			btnAttach.addEventListener('click', function () {
				if (state.decision !== 'approved' || state.busy || state.deliveryPending) return;
				hideFeedback();
				state.busy = true;
				updateDecisionUI();
				var origHtml = btnAttach.innerHTML;
				btnAttach.textContent = 'Guardando y adjuntando...';

				var fd = resourceFormData('cap_ia_attach_resource');

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (!json || !json.success || !json.data) {
							showFeedback('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudo adjuntar.'));
							btnAttach.disabled = false;
							return;
						}
						var d = json.data;
						stopTimer(d.total_seconds);
						savedCard.hidden = false;
						savedCard.innerHTML =
							'<div class="cap-cb-card-head" style="border-bottom-color:#bbf7d0;">' +
								'<h3 style="color:#065f46;">✓ Recurso guardado y registrado</h3>' +
								'<span class="cap-cb-count-pill is-approved">' + (d.attached_to_lp ? 'Adjunto en LearnPress' : 'Archivo listo') + '</span>' +
							'</div>' +
							'<p style="margin:0 0 14px;font-size:13.5px;color:#374151;">' + escapeHtml(d.message) + ' · Tiempo registrado: <strong>' + formatTime(getElapsedSeconds()) + '</strong>.</p>' +
							'<div style="display:flex;flex-wrap:wrap;gap:10px;">' +
								'<a href="' + escapeHtml(d.file_url) + '" class="cap-cb-btn cap-cb-btn-primary" target="_blank" rel="noopener" download>Descargar archivo (.TXT)</a>' +
								'<a href="' + escapeHtml(d.builder_url) + '" class="cap-cb-btn cap-cb-btn-outline" target="_blank" rel="noopener">Abrir curso en Course Builder</a>' +
							'</div>';
						savedCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
					})
					.catch(function (err) {
						showFeedback('error', '<strong>Error de red:</strong> ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
						btnAttach.disabled = false;
					})
					.finally(function () {
						state.busy = false;
						updateDecisionUI();
						btnAttach.innerHTML = origHtml;
					});
			});
		}
		if (form.dataset && form.dataset.preselected && parseInt(form.dataset.preselected, 10) > 0) {
			courseSelect.dispatchEvent(new Event('change'));
		}
	}

	/* =========================================================================
	   TAB: VER CURSOS (CATÁLOGO PRO — LISTA + CUADRÍCULA + VISTA RÁPIDA)
	   ========================================================================= */
	function initCoursesCatalogTab() {
		var root = document.getElementById('cap-courses-catalog-root');
		var dataEl = document.getElementById('cap-courses-initial-data');
		var viewHost = document.getElementById('cap-cat-view-host');
		if (!root || !dataEl || !viewHost) return;

		var initialPayload = { courses: [], categories: [], summary: { total: 0, published: 0, drafts: 0, students: 0 } };
		try {
			initialPayload = JSON.parse(dataEl.textContent || '{}');
		} catch (e) {
			initialPayload = { courses: [], categories: [], summary: { total: 0, published: 0, drafts: 0, students: 0 } };
		}

		var searchInput = document.getElementById('cap-cat-search');
		var categorySelect = document.getElementById('cap-cat-category');
		var levelSelect = document.getElementById('cap-cat-level');
		var statusSelect = document.getElementById('cap-cat-status');
		var resetBtn = document.getElementById('cap-cat-reset');
		var perPageSelect = document.getElementById('cap-cat-perpage');
		var sortSelect = document.getElementById('cap-cat-sort');
		var refreshBtn = document.getElementById('cap-cat-refresh');
		var countPill = document.getElementById('cap-cat-count-pill');
		var footerInfo = document.getElementById('cap-cat-footer-info');
		var paginationHost = document.getElementById('cap-cat-pagination');
		var toastBox = document.getElementById('cap-cat-toast');
		var viewButtons = document.querySelectorAll('.cap-cat-view-btn');

		var kpiTotal = document.getElementById('cap-kpi-total');
		var kpiPublished = document.getElementById('cap-kpi-published');
		var kpiDrafts = document.getElementById('cap-kpi-drafts');
		var kpiStudents = document.getElementById('cap-kpi-students');

		var modal = document.getElementById('cap-cat-modal');
		var modalBody = document.getElementById('cap-cat-modal-body');

		var selectPageCb = document.getElementById('cap-cat-select-page');
		var bulkBar = document.getElementById('cap-cat-bulk-bar');
		var bulkCount = document.getElementById('cap-cat-bulk-count');
		var bulkClearBtn = document.getElementById('cap-cat-bulk-clear');
		var bulkDeleteBtn = document.getElementById('cap-cat-bulk-delete');
		var delModal = document.getElementById('cap-cat-delete-modal');
		var delSubtitle = document.getElementById('cap-cat-del-subtitle');
		var delWarning = document.getElementById('cap-cat-del-warning');
		var delList = document.getElementById('cap-cat-del-list');
		var delPermanentCb = document.getElementById('cap-cat-del-permanent');
		var delConfirmBtn = document.getElementById('cap-cat-del-confirm');

		var savedView = 'list';
		try {
			var pref = window.localStorage.getItem('cap_ia_courses_view');
			if (pref === 'grid' || pref === 'list') savedView = pref;
		} catch (e) { /* ignore */ }

		var state = {
			courses: Array.isArray(initialPayload.courses) ? initialPayload.courses : [],
			view: savedView,
			search: '',
			category: 'all',
			level: 'all',
			status: 'all',
			sort: 'modified_desc',
			perPage: 10,
			page: 1,
			selectedIds: [],
			currentPageItems: [],
			pendingDeleteIds: [],
			toastTimer: null
		};

		function isSelected(id) {
			return state.selectedIds.indexOf(parseInt(id, 10)) !== -1;
		}

		function setSelected(id, checked) {
			var num = parseInt(id, 10);
			if (!num) return;
			var idx = state.selectedIds.indexOf(num);
			if (checked && idx === -1) state.selectedIds.push(num);
			else if (!checked && idx !== -1) state.selectedIds.splice(idx, 1);
		}

		function syncSelectionUI() {
			var count = state.selectedIds.length;
			if (bulkBar) bulkBar.hidden = count === 0;
			if (bulkCount) {
				bulkCount.textContent = count === 1 ? '1 curso seleccionado' : (count + ' cursos seleccionados');
			}
			if (bulkDeleteBtn) {
				bulkDeleteBtn.innerHTML = '<span class="dashicons dashicons-trash"></span><span>Eliminar seleccionados (' + count + ')</span>';
			}

			var deletablePage = state.currentPageItems.filter(function (c) { return c.can_delete !== false; });
			var allPageChecked = deletablePage.length > 0 && deletablePage.every(function (c) { return isSelected(c.id); });
			if (selectPageCb) {
				selectPageCb.checked = allPageChecked;
				selectPageCb.indeterminate = !allPageChecked && deletablePage.some(function (c) { return isSelected(c.id); });
			}
			var theadCb = document.getElementById('cap-cat-thead-check');
			if (theadCb) {
				theadCb.checked = allPageChecked;
				theadCb.indeterminate = !allPageChecked && deletablePage.some(function (c) { return isSelected(c.id); });
			}
		}

		function showToast(type, message) {
			if (!toastBox) return;
			if (state.toastTimer) clearTimeout(state.toastTimer);
			toastBox.hidden = false;
			toastBox.className = 'cap-cb-alert is-' + type;
			toastBox.innerHTML = message;
			state.toastTimer = setTimeout(function () {
				toastBox.hidden = true;
			}, 4500);
		}

		function updateKPIs() {
			var total = state.courses.length;
			var pub = 0;
			var drafts = 0;
			var stu = 0;
			state.courses.forEach(function (c) {
				if (c.status === 'publish') pub++;
				else drafts++;
				stu += (parseInt(c.students, 10) || 0);
			});
			if (kpiTotal) kpiTotal.textContent = String(total);
			if (kpiPublished) kpiPublished.textContent = String(pub);
			if (kpiDrafts) kpiDrafts.textContent = String(drafts);
			if (kpiStudents) kpiStudents.textContent = stu.toLocaleString('es-EC');
		}

		function getFilteredCourses() {
			var q = state.search.trim().toLowerCase();
			var list = state.courses.filter(function (c) {
				if (state.category !== 'all') {
					var cats = Array.isArray(c.categories) ? c.categories : [];
					if (cats.indexOf(state.category) === -1) return false;
				}
				if (state.level !== 'all') {
					if (state.level === 'all_levels') {
						if (c.level_key !== 'all') return false;
					} else if (c.level_key !== state.level) {
						return false;
					}
				}
				if (state.status !== 'all' && c.status !== state.status) {
					return false;
				}
				if (q !== '') {
					var hay = [
						c.title,
						c.category_text,
						c.author,
						String(c.id),
						c.level_label,
						c.excerpt
					].join(' ').toLowerCase();
					if (hay.indexOf(q) === -1) return false;
				}
				return true;
			});

			list.sort(function (a, b) {
				switch (state.sort) {
					case 'title_asc':
						return String(a.title || '').localeCompare(String(b.title || ''), 'es', { sensitivity: 'base' });
					case 'students_desc':
						return (b.students || 0) - (a.students || 0) || (b.modified_ts || 0) - (a.modified_ts || 0);
					case 'modules_desc':
						return (b.modules || 0) - (a.modules || 0) || (b.lessons || 0) - (a.lessons || 0);
					case 'status_asc':
						if (a.status === b.status) return (b.modified_ts || 0) - (a.modified_ts || 0);
						return a.status === 'publish' ? -1 : 1;
					case 'modified_desc':
					default:
						return (b.modified_ts || 0) - (a.modified_ts || 0);
				}
			});

			return list;
		}

		function levelBadgeClass(levelKey) {
			if (levelKey === 'beginner') return 'is-beginner';
			if (levelKey === 'intermediate') return 'is-intermediate';
			if (levelKey === 'expert') return 'is-expert';
			return 'is-all';
		}

		function renderThumbHtml(c, isGrid) {
			if (c.thumbnail) {
				return '<img src="' + escapeHtml(c.thumbnail) + '" alt="' + escapeHtml(c.title) + '" loading="lazy">';
			}
			if (isGrid) {
				return '<div class="cap-cat-cover-placeholder"><span class="dashicons dashicons-welcome-learn-more"></span><span>Fundación Capacitamente</span></div>';
			}
			return '<span class="dashicons dashicons-welcome-learn-more"></span>';
		}

		function renderStatusToggle(c) {
			var isPub = c.status === 'publish';
			var disabledAttr = c.can_edit ? '' : ' disabled';
			return '' +
				'<div class="cap-cat-status-wrap">' +
					'<label class="cap-cat-switch" title="' + (isPub ? 'Desactivar (pasar a borrador)' : 'Activar (publicar curso)') + '">' +
						'<input type="checkbox" class="cap-cat-status-toggle" data-course-id="' + escapeHtml(c.id) + '"' + (isPub ? ' checked' : '') + disabledAttr + '>' +
						'<span class="cap-cat-slider"></span>' +
					'</label>' +
					'<span class="cap-cat-status-text ' + (isPub ? 'is-publish' : '') + '">' + escapeHtml(isPub ? 'Activo' : c.status_label) + '</span>' +
				'</div>';
		}

		function renderListView(items) {
			var rowsHtml = items.map(function (c) {
				var subCounts = (c.lessons || 0) + ' lec · ' + (c.quizzes || 0) + ' quiz';
				var sel = isSelected(c.id);
				var canDel = c.can_delete !== false;
				return '' +
					'<tr data-course-id="' + escapeHtml(c.id) + '" class="' + (sel ? 'is-selected' : '') + '">' +
						'<td class="cap-cat-check-col">' +
							(canDel
								? '<input type="checkbox" class="cap-cat-check cap-cat-row-check" data-check-id="' + escapeHtml(c.id) + '"' + (sel ? ' checked' : '') + ' aria-label="Seleccionar curso">'
								: '') +
						'</td>' +
						'<td>' +
							'<div class="cap-cat-thumb" data-preview-id="' + escapeHtml(c.id) + '" title="Vista rápida del curso">' +
								renderThumbHtml(c, false) +
							'</div>' +
						'</td>' +
						'<td class="cap-cat-course-cell">' +
							'<button type="button" class="cap-cat-course-title" data-preview-id="' + escapeHtml(c.id) + '">' + escapeHtml(c.title) + '</button>' +
							'<div class="cap-cat-course-meta">' +
								'<span>' + escapeHtml(c.category_text) + '</span>' +
								'<span>·</span>' +
								'<span>' + escapeHtml(c.author) + '</span>' +
								'<span class="cap-cat-price-chip ' + (c.is_free ? 'is-free' : 'is-paid') + '">' + escapeHtml(c.price) + '</span>' +
								(c.is_cascade ? '<span class="cap-cat-cascade-pill" title="Recorrido didáctico en cascada activo">✨ Cascada</span>' : '') +
								(c.schedule_label ? '<span class="cap-cat-sched-pill is-' + escapeHtml(c.schedule_state || 'active') + '">' + escapeHtml(c.schedule_label) + '</span>' : '') +
							'</div>' +
						'</td>' +
						'<td>' +
							'<span class="cap-cat-level-pill ' + levelBadgeClass(c.level_key) + '">' + escapeHtml(c.level_label) + '</span>' +
						'</td>' +
						'<td class="cap-cat-duration">' + escapeHtml(c.duration) + '</td>' +
						'<td class="cap-cat-stat-cell">' +
							'<span class="cap-cat-num-badge is-cyan" title="' + escapeHtml(subCounts) + '">' + escapeHtml(c.modules) + '</span>' +
							'<span class="cap-cat-stat-sub">' + escapeHtml(subCounts) + '</span>' +
						'</td>' +
						'<td class="cap-cat-stat-cell">' +
							'<button type="button" class="cap-cat-num-badge is-indigo cap-cat-num-btn" data-students-id="' + escapeHtml(c.id) + '" title="Ver estudiantes inscritos">' +
								escapeHtml(c.students) +
							'</button>' +
						'</td>' +
						'<td>' + renderStatusToggle(c) + '</td>' +
						'<td>' +
							'<div class="cap-cat-actions">' +
								'<button type="button" class="cap-cat-act-btn is-view" data-preview-id="' + escapeHtml(c.id) + '" title="Vista rápida y temario">' +
									'<span class="dashicons dashicons-visibility"></span>' +
								'</button>' +
								(c.can_edit !== false
									? '<button type="button" class="cap-cat-act-btn is-cascade" data-cascade-id="' + escapeHtml(c.id) + '" title="Transformar a formato Didáctico en Cascada con IA"><span class="dashicons dashicons-superhero-alt"></span></button>'
									: '') +
								'<a href="' + escapeHtml(c.update_ia_url) + '" class="cap-cat-act-btn is-ai" title="Actualizar curso con IA">' +
									'<span class="dashicons dashicons-edit"></span>' +
								'</a>' +
								'<a href="' + escapeHtml(c.resources_url) + '" class="cap-cat-act-btn is-res" title="Generar recursos y guiones">' +
									'<span class="dashicons dashicons-media-document"></span>' +
								'</a>' +
								'<a href="' + escapeHtml(c.view_url) + '" class="cap-cat-act-btn is-ext" target="_blank" rel="noopener" title="Abrir curso en la web">' +
									'<span class="dashicons dashicons-external"></span>' +
								'</a>' +
								(canDel
									? '<button type="button" class="cap-cat-act-btn is-del" data-delete-id="' + escapeHtml(c.id) + '" title="Eliminar curso"><span class="dashicons dashicons-trash"></span></button>'
									: '') +
							'</div>' +
						'</td>' +
					'</tr>';
			}).join('');

			return '' +
				'<div class="cap-cat-table-wrap">' +
					'<table class="cap-cat-table">' +
						'<thead>' +
							'<tr>' +
								'<th class="cap-cat-check-col"><input type="checkbox" id="cap-cat-thead-check" class="cap-cat-check" aria-label="Seleccionar todos"></th>' +
								'<th>Portada</th>' +
								'<th class="is-sortable" data-sort="title_asc">Curso ↕</th>' +
								'<th>Nivel</th>' +
								'<th>Duración</th>' +
								'<th class="is-sortable" data-sort="modules_desc">Módulos ↕</th>' +
								'<th class="is-sortable" data-sort="students_desc">Estudiantes ↕</th>' +
								'<th class="is-sortable" data-sort="status_asc">Estado ↕</th>' +
								'<th>Acciones</th>' +
							'</tr>' +
						'</thead>' +
						'<tbody>' + rowsHtml + '</tbody>' +
					'</table>' +
				'</div>';
		}

		function renderGridView(items) {
			var cardsHtml = items.map(function (c) {
				var isPub = c.status === 'publish';
				var sel = isSelected(c.id);
				var canDel = c.can_delete !== false;
				return '' +
					'<article class="cap-cat-card' + (sel ? ' is-selected' : '') + '" data-course-id="' + escapeHtml(c.id) + '">' +
						'<div class="cap-cat-card-cover" data-preview-id="' + escapeHtml(c.id) + '" title="Ver detalle y temario">' +
							renderThumbHtml(c, true) +
							'<div class="cap-cat-cover-badges">' +
								'<span class="cap-cat-level-pill ' + levelBadgeClass(c.level_key) + '">' + escapeHtml(c.level_label) + '</span>' +
								'<span class="cap-cat-cover-status ' + (isPub ? 'is-publish' : 'is-draft') + '">' + escapeHtml(isPub ? 'Publicado' : c.status_label) + '</span>' +
							'</div>' +
							(canDel
								? '<label class="cap-cat-card-check" data-no-preview="1"><input type="checkbox" class="cap-cat-check cap-cat-row-check" data-check-id="' + escapeHtml(c.id) + '"' + (sel ? ' checked' : '') + '><span>Seleccionar</span></label>'
								: '') +
							'<span class="cap-cat-cover-price ' + (c.is_free ? 'is-free' : '') + '">' + escapeHtml(c.price) + '</span>' +
						'</div>' +
						'<div class="cap-cat-card-body">' +
							'<div class="cap-cat-card-cat" title="' + escapeHtml(c.category_text) + '">' + escapeHtml(c.category_text) + '</div>' +
							'<h4 class="cap-cat-card-title" data-preview-id="' + escapeHtml(c.id) + '">' + escapeHtml(c.title) + '</h4>' +
							'<div class="cap-cat-card-author">' +
								'<span>Por ' + escapeHtml(c.author) + '</span>' +
								'<span>#' + escapeHtml(c.id) + '</span>' +
							'</div>' +
							'<div class="cap-cat-card-metrics">' +
								'<div class="cap-cat-metric-chip" title="Duración"><span class="dashicons dashicons-clock"></span><span>' + escapeHtml(c.duration) + '</span></div>' +
								'<div class="cap-cat-metric-chip" title="Módulos / Unidades"><span class="dashicons dashicons-networking"></span><span>' + escapeHtml(c.modules) + ' mód · ' + escapeHtml(c.lessons) + ' lec</span></div>' +
								'<div class="cap-cat-metric-chip" title="Cuestionarios"><span class="dashicons dashicons-editor-help"></span><span>' + escapeHtml(c.quizzes) + ' cuest.</span></div>' +
								'<button type="button" class="cap-cat-metric-chip cap-cat-metric-btn" data-students-id="' + escapeHtml(c.id) + '" title="Ver estudiantes inscritos"><span class="dashicons dashicons-groups"></span><span>' + escapeHtml(c.students) + ' estud.</span></button>' +
							'</div>' +
						'</div>' +
						'<div class="cap-cat-card-footer">' +
							renderStatusToggle(c) +
							'<div class="cap-cat-actions">' +
								'<button type="button" class="cap-cat-act-btn is-view" data-preview-id="' + escapeHtml(c.id) + '" title="Vista rápida y temario">' +
									'<span class="dashicons dashicons-visibility"></span>' +
								'</button>' +
								(c.can_edit !== false
									? '<button type="button" class="cap-cat-act-btn is-cascade" data-cascade-id="' + escapeHtml(c.id) + '" title="Transformar a formato Didáctico en Cascada con IA"><span class="dashicons dashicons-superhero-alt"></span></button>'
									: '') +
								'<a href="' + escapeHtml(c.update_ia_url) + '" class="cap-cat-act-btn is-ai" title="Actualizar con IA">' +
									'<span class="dashicons dashicons-edit"></span>' +
								'</a>' +
								'<a href="' + escapeHtml(c.resources_url) + '" class="cap-cat-act-btn is-res" title="Recursos y guiones">' +
									'<span class="dashicons dashicons-media-document"></span>' +
								'</a>' +
								'<a href="' + escapeHtml(c.view_url) + '" class="cap-cat-act-btn is-ext" target="_blank" rel="noopener" title="Abrir curso en la web">' +
									'<span class="dashicons dashicons-external"></span>' +
								'</a>' +
								(canDel
									? '<button type="button" class="cap-cat-act-btn is-del" data-delete-id="' + escapeHtml(c.id) + '" title="Eliminar curso"><span class="dashicons dashicons-trash"></span></button>'
									: '') +
							'</div>' +
						'</div>' +
					'</article>';
			}).join('');

			return '<div class="cap-cat-grid">' + cardsHtml + '</div>';
		}

		function renderPagination(totalItems, totalPages, startIdx, endIdx) {
			if (footerInfo) {
				if (totalItems === 0) {
					footerInfo.textContent = 'Sin resultados para los filtros actuales.';
				} else {
					footerInfo.textContent = 'Mostrando ' + (startIdx + 1) + '–' + endIdx + ' de ' + totalItems + ' cursos';
				}
			}

			if (!paginationHost) return;
			if (totalPages <= 1) {
				paginationHost.innerHTML = '';
				return;
			}

			var html = '<button type="button" class="cap-cat-page-btn" data-page="' + (state.page - 1) + '"' + (state.page <= 1 ? ' disabled' : '') + '>Anterior</button>';

			var maxButtons = 5;
			var startPage = Math.max(1, state.page - 2);
			var endPage = Math.min(totalPages, startPage + maxButtons - 1);
			if (endPage - startPage + 1 < maxButtons) {
				startPage = Math.max(1, endPage - maxButtons + 1);
			}

			for (var p = startPage; p <= endPage; p++) {
				html += '<button type="button" class="cap-cat-page-btn' + (p === state.page ? ' is-active' : '') + '" data-page="' + p + '">' + p + '</button>';
			}

			html += '<button type="button" class="cap-cat-page-btn" data-page="' + (state.page + 1) + '"' + (state.page >= totalPages ? ' disabled' : '') + '>Siguiente</button>';
			paginationHost.innerHTML = html;
		}

		function syncViewButtons() {
			viewButtons.forEach(function (btn) {
				btn.classList.toggle('is-active', btn.getAttribute('data-view') === state.view);
			});
		}

		function render() {
			syncViewButtons();
			var filtered = getFilteredCourses();
			var total = filtered.length;
			var perPage = state.perPage;
			var totalPages = Math.max(1, Math.ceil(total / perPage));
			if (state.page > totalPages) state.page = totalPages;

			var startIdx = (state.page - 1) * perPage;
			var endIdx = Math.min(total, startIdx + perPage);
			var pageItems = filtered.slice(startIdx, endIdx);
			state.currentPageItems = pageItems;

			if (countPill) {
				countPill.textContent = total === 1 ? '1 curso' : total + ' cursos';
			}

			if (pageItems.length === 0) {
				viewHost.innerHTML = '' +
					'<div class="cap-cat-empty">' +
						'<span class="dashicons dashicons-search"></span>' +
						'<h4>No se encontraron cursos</h4>' +
						'<p>Prueba limpiando los filtros o crea un nuevo curso con Inteligencia Artificial.</p>' +
					'</div>';
			} else if (state.view === 'grid') {
				viewHost.innerHTML = renderGridView(pageItems);
			} else {
				viewHost.innerHTML = renderListView(pageItems);
			}

			renderPagination(total, totalPages, startIdx, endIdx);
			syncSelectionUI();
		}

		function findCourseById(id) {
			var num = parseInt(id, 10);
			for (var i = 0; i < state.courses.length; i++) {
				if (parseInt(state.courses[i].id, 10) === num) return state.courses[i];
			}
			return null;
		}

		function openPreviewModal(courseId) {
			var c = findCourseById(courseId);
			if (!c || !modal || !modalBody) return;

			var heroMedia = c.thumbnail
				? '<img src="' + escapeHtml(c.thumbnail) + '" alt="' + escapeHtml(c.title) + '">'
				: '';

			modalBody.innerHTML = '' +
				'<div class="cap-cat-modal-hero">' +
					heroMedia +
					'<div class="cap-cat-modal-hero-overlay">' +
						'<div><span class="cap-cat-level-pill ' + levelBadgeClass(c.level_key) + '">' + escapeHtml(c.level_label) + '</span></div>' +
						'<h3 id="cap-cat-modal-title">' + escapeHtml(c.title) + '</h3>' +
						'<div class="cap-cat-modal-hero-sub">' + escapeHtml(c.category_text) + ' · Por ' + escapeHtml(c.author) + ' · Actualizado ' + escapeHtml(c.modified_label) + '</div>' +
					'</div>' +
				'</div>' +
				'<div class="cap-cat-modal-content">' +
					'<div class="cap-cat-modal-stats">' +
						'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-clock"></span>' + escapeHtml(c.duration) + '</span>' +
						'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-networking"></span>' + escapeHtml(c.modules) + ' módulos · ' + escapeHtml(c.lessons) + ' lecciones</span>' +
						'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-editor-help"></span>' + escapeHtml(c.quizzes) + ' cuestionarios</span>' +
						'<button type="button" class="cap-cat-modal-stat cap-cat-modal-stat-btn" data-students-id="' + escapeHtml(c.id) + '" title="Ver listado de estudiantes inscritos"><span class="dashicons dashicons-groups"></span>' + escapeHtml(c.students) + ' ' + (parseInt(c.students, 10) === 1 ? 'estudiante' : 'estudiantes') + '</button>' +
						'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-tag"></span>' + escapeHtml(c.price) + ' · ' + escapeHtml(c.status_label) + '</span>' +
					'</div>' +
					(c.excerpt ? '<p class="cap-cat-modal-desc">' + escapeHtml(c.excerpt) + '</p>' : '') +
					'<div class="cap-cat-modal-curriculum" id="cap-cat-modal-curriculum">' +
						'<h4>Estructura del curso en LearnPress</h4>' +
						'<p class="cap-cb-muted">Cargando unidades, lecciones y cuestionarios...</p>' +
					'</div>' +
					'<div class="cap-cat-modal-actions">' +
						'<a href="' + escapeHtml(c.view_url) + '" target="_blank" rel="noopener" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm"><span class="dashicons dashicons-external"></span> Abrir en la web</a>' +
						'<a href="' + escapeHtml(c.resources_url) + '" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm"><span class="dashicons dashicons-media-document"></span> Recursos y Guiones</a>' +
						'<a href="' + escapeHtml(c.update_ia_url) + '" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm"><span class="dashicons dashicons-update"></span> Actualizar con IA</a>' +
					'</div>' +
				'</div>';

			modal.hidden = false;
			modal.setAttribute('aria-hidden', 'false');

			var currHost = document.getElementById('cap-cat-modal-curriculum');
			if (!currHost || !window.capIaAdmin) return;

			var fd = new FormData();
			fd.append('action', 'cap_ia_load_course_structure');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(c.id));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						currHost.innerHTML = '<h4>Estructura del curso en LearnPress</h4><p class="cap-cb-muted">No se pudo cargar el temario.</p>';
						return;
					}
					var sections = json.data.sections || [];
					if (!sections.length) {
						currHost.innerHTML = '<h4>Estructura del curso en LearnPress</h4><p class="cap-cb-muted">Este curso aún no tiene unidades registradas en LearnPress.</p>';
						return;
					}
					var html = '<h4>Estructura del curso (' + sections.length + ' unidades)</h4>';
					sections.forEach(function (sec, idx) {
						html += '<div class="cap-cat-curr-unit">';
						html += '<div class="cap-cat-curr-unit-head">' + escapeHtml(sec.titulo || ('Unidad ' + (idx + 1))) + '</div>';
						html += '<ul class="cap-cat-curr-list">';
						(sec.lecciones || []).forEach(function (l) {
							var dur = String(l.duracion || '')
								.replace(/\bminutes?\b/i, 'min')
								.replace(/\bhours?\b/i, 'h')
								.replace(/\bdays?\b/i, 'días')
								.replace(/\bweeks?\b/i, 'sem');
							html += '<li><span class="cap-cat-curr-item-left"><span class="dashicons dashicons-media-text"></span>' + escapeHtml(l.titulo) + '</span><span class="cap-cb-muted">' + escapeHtml(dur) + '</span></li>';
						});
						(sec.cuestionarios || []).forEach(function (q) {
							var qCnt = Array.isArray(q.preguntas) ? q.preguntas.length : 0;
							html += '<li><span class="cap-cat-curr-item-left is-quiz"><span class="dashicons dashicons-editor-help"></span>' + escapeHtml(q.titulo) + '</span><span class="cap-cb-muted">' + qCnt + ' preg.</span></li>';
						});
						if ((!sec.lecciones || !sec.lecciones.length) && (!sec.cuestionarios || !sec.cuestionarios.length)) {
							html += '<li class="cap-cb-muted">Sin lecciones ni cuestionarios en esta unidad.</li>';
						}
						html += '</ul></div>';
					});
					currHost.innerHTML = html;
				})
				.catch(function () {
					currHost.innerHTML = '<h4>Estructura del curso en LearnPress</h4><p class="cap-cb-muted">Error al consultar el temario.</p>';
				});
		}

		function openCourseStudentsModal(courseId) {
			var c = findCourseById(courseId);
			if (!modal || !modalBody || !window.capIaAdmin) return;

			var title = c ? c.title : ('Curso #' + courseId);
			modalBody.innerHTML = '' +
				'<div class="cap-stu-modal-hero">' +
					'<div class="cap-stu-avatar is-lg"><span class="dashicons dashicons-groups"></span></div>' +
					'<div>' +
						'<h3 id="cap-cat-modal-title">Estudiantes inscritos</h3>' +
						'<div class="cap-stu-modal-hero-meta">' + escapeHtml(title) + '</div>' +
					'</div>' +
				'</div>' +
				'<div class="cap-cat-modal-content">' +
					'<div class="cap-stu-loading">Cargando estudiantes inscritos desde LearnPress...</div>' +
				'</div>';

			modal.hidden = false;
			modal.setAttribute('aria-hidden', 'false');

			var fd = new FormData();
			fd.append('action', 'cap_ia_get_course_students');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(courseId));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						modalBody.querySelector('.cap-cat-modal-content').innerHTML =
							'<div class="cap-cb-alert is-error">' + escapeHtml((json && json.data && json.data.message) || 'No se pudieron cargar los estudiantes.') + '</div>';
						return;
					}

					var d = json.data;
					var students = Array.isArray(d.students) ? d.students : [];
					var courseInfo = d.course || {};

					function renderStudentsRows(filterText) {
						var q = String(filterText || '').trim().toLowerCase();
						var filtered = students.filter(function (s) {
							if (!q) return true;
							return (s.name + ' ' + s.email + ' ' + s.username + ' ' + s.status_label).toLowerCase().indexOf(q) !== -1;
						});

						if (!filtered.length) {
							return '<div class="cap-cat-empty" style="padding:28px 16px;"><p style="margin:0;">' +
								(students.length ? 'Ningún estudiante coincide con tu búsqueda.' : 'Este curso aún no tiene estudiantes reales registrados en LearnPress.') +
								'</p></div>';
						}

						var rows = filtered.map(function (s) {
							var avatar = s.avatar_url
								? '<img src="' + escapeHtml(s.avatar_url) + '" alt="' + escapeHtml(s.name) + '" loading="lazy">'
								: escapeHtml(s.initials || 'E');
							var doneClass = s.progress_pct >= 100 ? ' is-done' : '';
							var itemsText = s.total_items > 0 ? (s.completed_items + '/' + s.total_items) : '—';
							return '' +
								'<tr>' +
									'<td>' +
										'<div class="cap-stu-person">' +
											'<div class="cap-stu-avatar">' + avatar + '</div>' +
											'<div>' +
												'<strong style="display:block;font-size:13px;color:#1e293b;">' + escapeHtml(s.name) + '</strong>' +
												'<span class="cap-stu-email">' + escapeHtml(s.email) + '</span>' +
											'</div>' +
										'</div>' +
									'</td>' +
									'<td class="cap-cat-duration">' + escapeHtml(s.enrolled_at) + '</td>' +
									'<td>' +
										'<div class="cap-stu-prog-wrap">' +
											'<div class="cap-stu-prog-head">' +
												'<span class="cap-stu-prog-pct">' + escapeHtml(s.progress_pct) + '%</span>' +
												'<span class="cap-stu-prog-items">' + escapeHtml(itemsText) + '</span>' +
											'</div>' +
											'<div class="cap-stu-prog-track"><div class="cap-stu-prog-fill' + doneClass + '" style="width:' + escapeHtml(s.progress_pct) + '%;"></div></div>' +
										'</div>' +
									'</td>' +
									'<td><span class="cap-stu-badge ' + escapeHtml(s.status_badge) + '">' + escapeHtml(s.status_label) + '</span></td>' +
								'</tr>';
						}).join('');

						return '' +
							'<table class="cap-cat-table">' +
								'<thead><tr><th>Estudiante</th><th>Inscrito</th><th>Progreso</th><th>Estado</th></tr></thead>' +
								'<tbody>' + rows + '</tbody>' +
							'</table>';
					}

					var fakeNote = '';
					if (courseInfo.fake_students > 0) {
						fakeNote = '<div class="cap-stu-modal-note">Mostrando <strong>' + escapeHtml(courseInfo.real_students) + '</strong> estudiantes reales con cuenta en LearnPress (+ ' + escapeHtml(courseInfo.fake_students) + ' de conteo base configurado en el curso).</div>';
					}

					var contentHtml = '' +
						'<div class="cap-cat-modal-stats">' +
							'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-groups"></span>' + escapeHtml(courseInfo.real_students) + ' inscritos reales</span>' +
							'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-tag"></span>Curso #' + escapeHtml(courseInfo.id) + '</span>' +
						'</div>' +
						fakeNote +
						(students.length > 0
							? '<div class="cap-stu-modal-search"><div class="cap-cat-input-wrap"><span class="dashicons dashicons-search"></span><input type="text" id="cap-modal-stu-search" placeholder="Filtrar estudiante por nombre o correo..." style="width:100%;height:38px;border:1px solid #d7dce6;border-radius:9px;padding:0 12px 0 34px;font-size:13px;"></div></div>'
							: '') +
						'<div class="cap-stu-modal-list" id="cap-modal-stu-list">' + renderStudentsRows('') + '</div>' +
						'<div class="cap-cat-modal-actions">' +
							'<a href="' + escapeHtml(d.export_url) + '" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm"><span class="dashicons dashicons-upload"></span> Exportar CSV</a>' +
							'<a href="' + escapeHtml(d.directory_url) + '" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm"><span class="dashicons dashicons-groups"></span> Ver en Estudiantes</a>' +
						'</div>';

					var contentHost = modalBody.querySelector('.cap-cat-modal-content');
					if (contentHost) {
						contentHost.innerHTML = contentHtml;
						var modalSearch = document.getElementById('cap-modal-stu-search');
						var listBox = document.getElementById('cap-modal-stu-list');
						if (modalSearch && listBox) {
							modalSearch.addEventListener('input', function () {
								listBox.innerHTML = renderStudentsRows(modalSearch.value);
							});
						}
					}
				})
				.catch(function () {
					var contentHost = modalBody.querySelector('.cap-cat-modal-content');
					if (contentHost) {
						contentHost.innerHTML = '<div class="cap-cb-alert is-error">Error de red al consultar los estudiantes inscritos.</div>';
					}
				});
		}

		function closePreviewModal() {
			if (!modal) return;
			modal.hidden = true;
			modal.setAttribute('aria-hidden', 'true');
		}

		function handleStatusToggle(inputEl) {
			var courseId = parseInt(inputEl.getAttribute('data-course-id'), 10);
			var course = findCourseById(courseId);
			if (!course || !window.capIaAdmin) return;

			var targetStatus = inputEl.checked ? 'publish' : 'draft';
			inputEl.disabled = true;

			var fd = new FormData();
			fd.append('action', 'cap_ia_toggle_course_status');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_id', String(courseId));
			fd.append('status', targetStatus);

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						inputEl.checked = !inputEl.checked;
						showToast('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudo actualizar el estado.'));
						return;
					}
					course.status = json.data.status;
					course.status_label = json.data.status_label;
					if (json.data.view_url) course.view_url = json.data.view_url;
					updateKPIs();
					render();
					showToast('success', '<strong>✓ ' + escapeHtml(course.title) + ':</strong> ' + escapeHtml(json.data.message));
				})
				.catch(function () {
					inputEl.checked = !inputEl.checked;
					showToast('error', '<strong>Error de red:</strong> No se pudo cambiar el estado del curso.');
				})
				.finally(function () {
					inputEl.disabled = false;
				});
		}

		// Event listeners
		if (searchInput) {
			searchInput.addEventListener('input', function () {
				state.search = searchInput.value;
				state.page = 1;
				render();
			});
		}
		if (categorySelect) {
			categorySelect.addEventListener('change', function () {
				state.category = categorySelect.value;
				state.page = 1;
				render();
			});
		}
		if (levelSelect) {
			levelSelect.addEventListener('change', function () {
				state.level = levelSelect.value;
				state.page = 1;
				render();
			});
		}
		if (statusSelect) {
			statusSelect.addEventListener('change', function () {
				state.status = statusSelect.value;
				state.page = 1;
				render();
			});
		}
		if (perPageSelect) {
			perPageSelect.addEventListener('change', function () {
				state.perPage = parseInt(perPageSelect.value, 10) || 10;
				state.page = 1;
				render();
			});
		}
		if (sortSelect) {
			sortSelect.addEventListener('change', function () {
				state.sort = sortSelect.value;
				state.page = 1;
				render();
			});
		}
		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				state.search = '';
				state.category = 'all';
				state.level = 'all';
				state.status = 'all';
				state.sort = 'modified_desc';
				state.page = 1;
				if (searchInput) searchInput.value = '';
				if (categorySelect) categorySelect.value = 'all';
				if (levelSelect) levelSelect.value = 'all';
				if (statusSelect) statusSelect.value = 'all';
				if (sortSelect) sortSelect.value = 'modified_desc';
				render();
			});
		}

		viewButtons.forEach(function (btn) {
			btn.addEventListener('click', function () {
				var v = btn.getAttribute('data-view');
				if (v !== 'list' && v !== 'grid') return;
				state.view = v;
				try { window.localStorage.setItem('cap_ia_courses_view', v); } catch (e) { /* ignore */ }
				render();
			});
		});

		if (refreshBtn && window.capIaAdmin) {
			refreshBtn.addEventListener('click', function () {
				refreshBtn.disabled = true;
				refreshBtn.classList.add('is-spinning');
				var fd = new FormData();
				fd.append('action', 'cap_ia_list_courses');
				fd.append('nonce', window.capIaAdmin.nonce);

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data && Array.isArray(json.data.courses)) {
							state.courses = json.data.courses;
							updateKPIs();
							render();
							showToast('success', '<strong>✓ Catálogo actualizado:</strong> ' + state.courses.length + ' cursos sincronizados desde LearnPress.');
						}
					})
					.catch(function () {
						showToast('error', 'No se pudo recargar el listado de cursos.');
					})
					.finally(function () {
						refreshBtn.disabled = false;
						refreshBtn.classList.remove('is-spinning');
					});
			});
		}

		function openDeleteModal(ids) {
			if (!delModal || !delList) return;
			var validCourses = [];
			var totalStu = 0;
			ids.forEach(function (id) {
				var c = findCourseById(id);
				if (c && c.can_delete !== false) {
					validCourses.push(c);
					totalStu += (parseInt(c.students, 10) || 0);
				}
			});
			if (!validCourses.length) return;

			state.pendingDeleteIds = validCourses.map(function (c) { return parseInt(c.id, 10); });
			if (delPermanentCb) delPermanentCb.checked = false;

			if (delSubtitle) {
				delSubtitle.textContent = validCourses.length === 1
					? 'Estás a punto de eliminar 1 curso de LearnPress'
					: ('Estás a punto de eliminar ' + validCourses.length + ' cursos de LearnPress');
			}

			if (delWarning) {
				if (totalStu > 0) {
					delWarning.hidden = false;
					delWarning.innerHTML = '<strong>Atención:</strong> Los cursos seleccionados acumulan <strong>' + escapeHtml(totalStu) + ' estudiantes inscritos</strong>. Recomendamos dejarlos en papelera (sin marcar borrado permanente) por seguridad.';
				} else {
					delWarning.hidden = true;
				}
			}

			delList.innerHTML = validCourses.map(function (c) {
				return '<li>' +
					'<span><strong>' + escapeHtml(c.title) + '</strong> <small class="cap-cb-muted">(#' + escapeHtml(c.id) + ')</small></span>' +
					'<span class="cap-cat-price-chip ' + (c.status === 'publish' ? 'is-free' : 'is-paid') + '">' + escapeHtml(c.status_label) + '</span>' +
				'</li>';
			}).join('');

			if (delConfirmBtn) {
				delConfirmBtn.disabled = false;
				delConfirmBtn.innerHTML = '<span class="dashicons dashicons-trash"></span><span>Eliminar (' + validCourses.length + ')</span>';
			}

			delModal.hidden = false;
			delModal.setAttribute('aria-hidden', 'false');
		}

		function closeDeleteModal() {
			if (!delModal) return;
			delModal.hidden = true;
			delModal.setAttribute('aria-hidden', 'true');
			state.pendingDeleteIds = [];
		}

		function executeDeleteCourses() {
			if (!state.pendingDeleteIds.length || !window.capIaAdmin) return;
			var permanent = !!(delPermanentCb && delPermanentCb.checked);
			if (delConfirmBtn) {
				delConfirmBtn.disabled = true;
				delConfirmBtn.textContent = 'Eliminando...';
			}

			var fd = new FormData();
			fd.append('action', 'cap_ia_delete_courses');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('course_ids', state.pendingDeleteIds.join(','));
			fd.append('permanent', permanent ? '1' : '0');

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						showToast('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudieron eliminar los cursos.'));
						return;
					}
					var deleted = (json.data.deleted_ids || []).map(function (n) { return parseInt(n, 10); });
					state.courses = state.courses.filter(function (c) {
						return deleted.indexOf(parseInt(c.id, 10)) === -1;
					});
					state.selectedIds = state.selectedIds.filter(function (id) {
						return deleted.indexOf(id) === -1;
					});
					closeDeleteModal();
					updateKPIs();
					render();
					showToast('success', '<strong>✓ ' + escapeHtml(json.data.message) + '</strong>');
				})
				.catch(function () {
					showToast('error', '<strong>Error de red:</strong> No se pudo completar la eliminación.');
				})
				.finally(function () {
					if (delConfirmBtn) delConfirmBtn.disabled = false;
				});
		}

		if (selectPageCb) {
			selectPageCb.addEventListener('change', function () {
				var checked = selectPageCb.checked;
				state.currentPageItems.forEach(function (c) {
					if (c.can_delete !== false) setSelected(c.id, checked);
				});
				render();
			});
		}
		if (bulkClearBtn) {
			bulkClearBtn.addEventListener('click', function () {
				state.selectedIds = [];
				render();
			});
		}
		if (bulkDeleteBtn) {
			bulkDeleteBtn.addEventListener('click', function () {
				if (state.selectedIds.length) openDeleteModal(state.selectedIds.slice());
			});
		}
		if (delConfirmBtn) {
			delConfirmBtn.addEventListener('click', executeDeleteCourses);
		}
		if (delModal) {
			delModal.addEventListener('click', function (e) {
				if (e.target && e.target.closest('[data-close-del-modal="1"]')) {
					closeDeleteModal();
				}
			});
			document.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && !delModal.hidden) closeDeleteModal();
			});
		}

		// ---- 1-Click Transform to Didactic Cascade Modal ----
		var cascModal = document.getElementById('cap-cat-cascade-modal');
		var cascSubtitle = document.getElementById('cap-cat-casc-subtitle');
		var cascAddPres = document.getElementById('cap-casc-add-pres');
		var cascSeq = document.getElementById('cap-casc-sequential');
		var cascWithImg = document.getElementById('cap-casc-with-images');
		var cascProgBox = document.getElementById('cap-casc-progress-box');
		var cascProgLabel = document.getElementById('cap-casc-progress-label');
		var cascProgPct = document.getElementById('cap-casc-progress-pct');
		var cascProgFill = document.getElementById('cap-casc-progress-fill');
		var cascProgLog = document.getElementById('cap-casc-progress-log');
		var cascResult = document.getElementById('cap-casc-result');
		var cascOpenBtn = document.getElementById('cap-casc-open-course');
		var cascRunBtn = document.getElementById('cap-casc-run-btn');
		var cascActiveCourseId = 0;
		var cascRunning = false;
		var cascReview = document.getElementById('cap-casc-review');
		var cascSession = null;

		function openCascadeModal(courseId) {
			if (!cascModal || cascRunning) return;
			cascSession = null;
			if (cascReview) { cascReview.hidden = true; cascReview.innerHTML = ''; }
			[cascAddPres, cascSeq, cascWithImg].forEach(function (el) { if (el) el.disabled = false; });
			var c = findCourseById(courseId);
			if (!c) return;
			cascActiveCourseId = parseInt(c.id, 10);
			if (cascSubtitle) cascSubtitle.textContent = c.title + ' (#' + c.id + ')';
			if (cascProgBox) cascProgBox.hidden = true;
			if (cascProgLog) cascProgLog.innerHTML = '';
			if (cascProgFill) cascProgFill.style.width = '0%';
			if (cascResult) cascResult.hidden = true;
			if (cascOpenBtn) {
				cascOpenBtn.hidden = true;
				cascOpenBtn.href = c.view_url || '#';
			}
			if (cascRunBtn) {
				cascRunBtn.disabled = false;
				cascRunBtn.innerHTML = '<span class="dashicons dashicons-superhero-alt"></span><span>Generar propuestas para revisar</span>';
			}
			cascModal.hidden = false;
			cascModal.setAttribute('aria-hidden', 'false');
		}

		function closeCascadeModal() {
			if (!cascModal || cascRunning) return;
			cascModal.hidden = true;
			cascModal.setAttribute('aria-hidden', 'true');
		}

		function appendCascLog(text, isErr) {
			if (!cascProgLog) return;
			var div = document.createElement('div');
			div.style.color = isErr ? '#dc2626' : '#334155';
			div.textContent = text;
			cascProgLog.appendChild(div);
			cascProgLog.scrollTop = cascProgLog.scrollHeight;
		}

		function cascadeRequest(action, values) {
			var fd = new FormData();
			fd.append('action', action);
			fd.append('nonce', window.capIaAdmin.nonce);
			Object.keys(values).forEach(function (key) { fd.append(key, String(values[key])); });
			return fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (response) { return response.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) throw new Error((json && json.data && json.data.message) || 'No se pudo completar la operación.');
					return json.data;
				});
		}

		function cascadeError(err) {
			cascResult.hidden = false;
			cascResult.className = 'cap-cb-alert is-error';
			cascResult.textContent = err.message || 'No se pudo completar la operación.';
		}

		function cascadeField(label, field, value, sectionIndex) {
			var attrs = ' data-cfield="' + field + '"' + (sectionIndex !== undefined ? ' data-csection="' + sectionIndex + '"' : '');
			var shortField = field === 'titulo' || field === 'codigo';
			return '<div class="cap-cb-field"><label>' + escapeHtml(label) +
				(shortField ? '<input type="text"' + attrs + ' value="' + escapeHtml(value || '') + '">' :
					'<textarea rows="' + (field === 'punto_clave' ? 2 : 4) + '"' + attrs + '>' + escapeHtml(value || '') + '</textarea>') + '</label></div>';
		}

		function renderCascadeReview() {
			var task = cascSession;
			var lesson = task.lessons[task.index];
			var proposal = task.proposal;
			var fields = '';
			if (proposal) {
				fields = '<details><summary>Ver contenido actual de la lección</summary><pre class="cap-cascade-before">' + escapeHtml(task.before || '') + '</pre></details>' +
					(proposal.imagen_url ? '<img class="cap-cascade-review-image" src="' + escapeHtml(proposal.imagen_url) + '" alt="Ilustración propuesta">' : '') +
					cascadeField('Título de la lección', 'titulo', proposal.titulo) +
					cascadeField('Introducción didáctica', 'introduccion', proposal.introduccion);
				(proposal.secciones_teoricas || []).forEach(function (section, index) {
					fields += '<fieldset class="cap-theory-card"><legend>Parte teórica ' + (index + 1) + '</legend>' +
						cascadeField('Código', 'codigo', section.codigo, index) + cascadeField('Título', 'titulo', section.titulo, index) +
						cascadeField('Contenido', 'contenido', section.contenido, index) + cascadeField('Punto clave', 'punto_clave', section.punto_clave, index) + '</fieldset>';
				});
				fields += cascadeField('Síntesis: una idea por línea', 'sintesis', arrayToLines(proposal.sintesis)) +
					cascadeField('Actividad autoguiada: instrucciones y solución orientativa', 'actividad', proposal.actividad);
			}
			cascReview.hidden = false;
			cascReview.innerHTML = '<h3>Revisión ' + (task.index + 1) + ' de ' + task.lessons.length + ': ' + escapeHtml(lesson.title) + '</h3>' +
				'<p>La lección actual se conserva hasta pulsar <strong>Aprobar y aplicar esta lección</strong>.</p>' + fields +
				'<div class="cap-cb-field"><label>Indicaciones para regenerar<textarea rows="2" data-cascade-instruction placeholder="Explica qué debe mejorar la IA..."></textarea></label></div>' +
				'<div class="cap-cb-block-actions"><button type="button" class="cap-cb-btn cap-cb-btn-outline" data-cascade-review-action="regenerate">Regenerar propuesta</button>' +
				'<button type="button" class="cap-cb-btn cap-cb-btn-reject" data-cascade-review-action="reject">Rechazar y continuar</button>' +
				'<button type="button" class="cap-cb-btn cap-cb-btn-approve" data-cascade-review-action="apply"' + (!proposal ? ' disabled' : '') + '>Aprobar y aplicar esta lección</button></div>';
		}

		function nextCascadeLesson() {
			var task = cascSession;
			if (task.index >= task.lessons.length) {
				cascRunning = false;
				cascReview.hidden = true;
				cascRunBtn.disabled = false;
				cascRunBtn.textContent = 'Generar nuevas propuestas';
				[cascAddPres, cascSeq, cascWithImg].forEach(function (el) { if (el) el.disabled = false; });
				cascProgLabel.textContent = 'Revisión finalizada';
				cascProgPct.textContent = '100%';
				cascProgFill.style.width = '100%';
				cascResult.hidden = false;
				cascResult.className = 'cap-cb-alert is-success';
				cascResult.textContent = task.applied + ' lecciones aprobadas y aplicadas; ' + task.rejected + ' rechazadas sin cambios.';
				return;
			}
			task.proposal = null;
			task.token = '';
			task.started = Date.now();
			task.aiMs = 0;
			task.tokens = 0;
			task.regenerations = 0;
			generateCascadeLesson(false);
		}

		function generateCascadeLesson(isRegen) {
			var task = cascSession;
			var lesson = task.lessons[task.index];
			var instruction = cascReview.querySelector('[data-cascade-instruction]');
			var instructionText = instruction ? instruction.value : '';
			cascRunning = true;
			cascResult.hidden = true;
			cascReview.hidden = true;
			cascProgLabel.textContent = 'Generando propuesta ' + (task.index + 1) + ' de ' + task.lessons.length;
			var pct = Math.round((task.index / Math.max(1, task.lessons.length)) * 100);
			cascProgPct.textContent = pct + '%';
			cascProgFill.style.width = pct + '%';
			cascadeRequest('cap_ia_cascade_enrich_lesson', {
				course_id: cascActiveCourseId, lesson_id: lesson.id, section_id: lesson.section_id,
				unit_num: lesson.unit_num, lesson_num: lesson.lesson_num, with_image: task.withImage ? '1' : '0',
				proposal_token: task.token, instruction: instructionText
			}).then(function (data) {
				task.proposal = data.proposal;
				task.token = data.proposal_token;
				task.before = data.before;
				task.aiMs += data.elapsed_ms || 0;
				task.tokens += data.total_tokens || 0;
				if (isRegen) task.regenerations++;
				appendCascLog('Propuesta lista para revisar: ' + lesson.title);
				if (data.img_warning) appendCascLog(data.img_warning, true);
			}).catch(cascadeError).finally(function () {
				cascRunning = false;
				renderCascadeReview();
			});
		}

		function runCascadeEnrichment() {
			if (!cascActiveCourseId || cascRunning || !window.capIaAdmin) return;
			cascRunning = true;
			cascRunBtn.disabled = true;
			cascRunBtn.textContent = 'Revisión en curso';
			cascProgBox.hidden = false;
			cascProgLog.innerHTML = '';
			cascResult.hidden = true;
			cascReview.hidden = true;
			cascProgLabel.textContent = 'Consultando la estructura actual del curso...';
			cascSession = { index: 0, applied: 0, rejected: 0, withImage: !!(cascWithImg && cascWithImg.checked),
				addPresentation: !!(cascAddPres && cascAddPres.checked), sequential: !!(cascSeq && cascSeq.checked) };
			[cascAddPres, cascSeq, cascWithImg].forEach(function (el) { if (el) el.disabled = true; });
			cascadeRequest('cap_ia_cascade_plan', { course_id: cascActiveCourseId }).then(function (plan) {
				cascSession.lessons = plan.lessons || [];
				if (cascOpenBtn) cascOpenBtn.href = plan.course_url;
				cascRunning = false;
				nextCascadeLesson();
			}).catch(function (err) {
				cascRunning = false;
				cascRunBtn.disabled = false;
				cascRunBtn.textContent = 'Reintentar';
				[cascAddPres, cascSeq, cascWithImg].forEach(function (el) { if (el) el.disabled = false; });
				cascadeError(err);
			});
		}

		if (cascReview) cascReview.addEventListener('click', function (event) {
			var button = event.target.closest('[data-cascade-review-action]');
			if (!button || cascRunning || !cascSession) return;
			var task = cascSession;
			var action = button.dataset.cascadeReviewAction;
			if (action === 'regenerate') { generateCascadeLesson(true); return; }
			if (action === 'reject') {
				appendCascLog('Rechazada, sin cambios: ' + task.lessons[task.index].title);
				task.rejected++;
				task.index++;
				nextCascadeLesson();
				return;
			}
			if (action !== 'apply' || !task.proposal) return;
			cascReview.querySelectorAll('[data-cfield]').forEach(function (field) {
				if (field.dataset.csection !== undefined) task.proposal.secciones_teoricas[parseInt(field.dataset.csection, 10)][field.dataset.cfield] = field.value;
				else task.proposal[field.dataset.cfield] = field.dataset.cfield === 'sintesis' ? linesToArray(field.value) : field.value;
			});
			cascRunning = true;
			cascResult.hidden = true;
			cascReview.querySelectorAll('button').forEach(function (el) { el.disabled = true; });
			var payload = { proposal_token: task.token, proposal: task.proposal, approval: 'approved',
				add_presentation: task.addPresentation, sequential: task.sequential,
				metrics: { elapsed_ms: Date.now() - task.started, ai_generation_ms: task.aiMs, total_tokens: task.tokens, regenerations: task.regenerations } };
			cascadeRequest('cap_ia_cascade_apply_lesson', { payload: JSON.stringify(payload) }).then(function (data) {
				appendCascLog('Aprobada y aplicada: ' + task.lessons[task.index].title + ' · ' + formatTime(data.total_seconds));
				task.applied++;
				var course = findCourseById(cascActiveCourseId);
				if (course) {
					course.is_cascade = true;
					course.is_sequential = task.sequential;
					if (data.presentation_created) { course.modules = (course.modules || 0) + 1; course.lessons = (course.lessons || 0) + 1; }
					render();
				}
				if (cascOpenBtn) cascOpenBtn.hidden = false;
				task.index++;
				cascRunning = false;
				nextCascadeLesson();
			}).catch(function (err) {
				cascRunning = false;
				cascadeError(err);
				cascReview.querySelectorAll('button').forEach(function (el) { el.disabled = false; });
			});
		});

		if (cascRunBtn) cascRunBtn.addEventListener('click', runCascadeEnrichment);
		if (cascModal) {
			cascModal.addEventListener('click', function (e) {
				if (e.target && e.target.closest('[data-close-casc-modal="1"]')) closeCascadeModal();
			});
			document.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && !cascModal.hidden) closeCascadeModal();
			});
		}

		viewHost.addEventListener('click', function (e) {
			if (e.target.closest('[data-no-preview="1"]') || e.target.closest('.cap-cat-row-check') || e.target.closest('#cap-cat-thead-check')) {
				return;
			}

			var cascTrigger = e.target.closest('[data-cascade-id]');
			if (cascTrigger) {
				openCascadeModal(parseInt(cascTrigger.getAttribute('data-cascade-id'), 10));
				return;
			}

			var delTrigger = e.target.closest('[data-delete-id]');
			if (delTrigger) {
				openDeleteModal([parseInt(delTrigger.getAttribute('data-delete-id'), 10)]);
				return;
			}

			var sortTh = e.target.closest('th[data-sort]');
			if (sortTh) {
				state.sort = sortTh.getAttribute('data-sort');
				if (sortSelect) sortSelect.value = state.sort;
				state.page = 1;
				render();
				return;
			}

			var studentsTrigger = e.target.closest('[data-students-id]');
			if (studentsTrigger) {
				openCourseStudentsModal(studentsTrigger.getAttribute('data-students-id'));
				return;
			}

			var previewTrigger = e.target.closest('[data-preview-id]');
			if (previewTrigger) {
				openPreviewModal(previewTrigger.getAttribute('data-preview-id'));
			}
		});

		viewHost.addEventListener('change', function (e) {
			if (!e.target) return;
			if (e.target.id === 'cap-cat-thead-check') {
				var checkedAll = e.target.checked;
				state.currentPageItems.forEach(function (c) {
					if (c.can_delete !== false) setSelected(c.id, checkedAll);
				});
				render();
				return;
			}
			if (e.target.classList && e.target.classList.contains('cap-cat-row-check')) {
				var cid = parseInt(e.target.getAttribute('data-check-id'), 10);
				setSelected(cid, e.target.checked);
				var rowEl = e.target.closest('tr, .cap-cat-card');
				if (rowEl) rowEl.classList.toggle('is-selected', e.target.checked);
				syncSelectionUI();
				return;
			}
			if (e.target.classList && e.target.classList.contains('cap-cat-status-toggle')) {
				handleStatusToggle(e.target);
			}
		});

		if (paginationHost) {
			paginationHost.addEventListener('click', function (e) {
				var btn = e.target.closest('button[data-page]');
				if (!btn || btn.disabled) return;
				state.page = parseInt(btn.getAttribute('data-page'), 10) || 1;
				render();
				root.scrollIntoView({ behavior: 'smooth', block: 'start' });
			});
		}

		if (modal) {
			modal.addEventListener('click', function (e) {
				if (e.target && e.target.closest('[data-close-modal="1"]')) {
					closePreviewModal();
					return;
				}
				var modalStuTrigger = e.target.closest('[data-students-id]');
				if (modalStuTrigger) {
					openCourseStudentsModal(modalStuTrigger.getAttribute('data-students-id'));
				}
			});
			document.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && !modal.hidden) {
					closePreviewModal();
				}
			});
		}

		updateKPIs();
		render();
	}

	/* =========================================================================
	   TAB: ESTUDIANTES INSCRITOS (DIRECTORIO + PROGRESO + PERFIL + CSV)
	   ========================================================================= */
	function initStudentsDirectoryTab() {
		var root = document.getElementById('cap-students-directory-root');
		var dataEl = document.getElementById('cap-students-initial-data');
		var tableHost = document.getElementById('cap-stu-table-host');
		if (!root || !dataEl || !tableHost) return;

		var initial = {};
		try {
			initial = JSON.parse(dataEl.textContent || '{}');
		} catch (e) {
			initial = {};
		}

		var searchInput = document.getElementById('cap-stu-search');
		var courseSelect = document.getElementById('cap-stu-course');
		var statusSelect = document.getElementById('cap-stu-status');
		var resetBtn = document.getElementById('cap-stu-reset');
		var perPageSelect = document.getElementById('cap-stu-perpage');
		var sortSelect = document.getElementById('cap-stu-sort');
		var refreshBtn = document.getElementById('cap-stu-refresh');
		var exportLink = document.getElementById('cap-stu-export');
		var countPill = document.getElementById('cap-stu-count-pill');
		var footerInfo = document.getElementById('cap-stu-footer-info');
		var paginationHost = document.getElementById('cap-stu-pagination');
		var toastBox = document.getElementById('cap-stu-toast');
		var modeButtons = document.querySelectorAll('.cap-stu-mode-btn');

		var kpiUnique = document.getElementById('cap-stu-kpi-unique');
		var kpiEnroll = document.getElementById('cap-stu-kpi-enrollments');
		var kpiProg = document.getElementById('cap-stu-kpi-progress');
		var kpiComp = document.getElementById('cap-stu-kpi-completed');

		var modal = document.getElementById('cap-stu-modal');
		var modalBody = document.getElementById('cap-stu-modal-body');

		var state = {
			mode: initial.mode || 'enrollments',
			courseId: parseInt(initial.course_id, 10) || 0,
			status: 'all',
			search: '',
			sort: 'recent',
			perPage: 15,
			page: 1,
			exportBase: initial.export_base || '',
			result: initial.result || { items: [], total: 0, page: 1, per_page: 15, total_pages: 1 },
			debounceTimer: null,
			toastTimer: null
		};

		function showToast(type, html) {
			if (!toastBox) return;
			if (state.toastTimer) clearTimeout(state.toastTimer);
			toastBox.hidden = false;
			toastBox.className = 'cap-cb-alert is-' + type;
			toastBox.innerHTML = html;
			state.toastTimer = setTimeout(function () { toastBox.hidden = true; }, 4000);
		}

		function updateExportHref() {
			if (!exportLink || !state.exportBase) return;
			try {
				var u = new URL(state.exportBase, window.location.origin);
				if (state.courseId > 0) u.searchParams.set('course_id', String(state.courseId));
				else u.searchParams.delete('course_id');
				if (state.status && state.status !== 'all') u.searchParams.set('status', state.status);
				else u.searchParams.delete('status');
				if (state.search.trim() !== '') u.searchParams.set('search', state.search.trim());
				else u.searchParams.delete('search');
				exportLink.href = u.toString();
			} catch (e) { /* keep base */ }
		}

		function updateKpis(kpis) {
			if (!kpis) return;
			if (kpiUnique) kpiUnique.textContent = (kpis.unique_students || 0).toLocaleString('es-EC');
			if (kpiEnroll) kpiEnroll.textContent = (kpis.total_enrollments || 0).toLocaleString('es-EC');
			if (kpiProg) kpiProg.textContent = (kpis.in_progress || 0).toLocaleString('es-EC');
			if (kpiComp) kpiComp.textContent = (kpis.completed || 0).toLocaleString('es-EC');
		}

		function syncModeControls() {
			modeButtons.forEach(function (btn) {
				btn.classList.toggle('is-active', btn.getAttribute('data-mode') === state.mode);
			});
			if (sortSelect) {
				var thirdOpt = sortSelect.querySelector('option[value="course_asc"], option[value="courses_desc"]');
				if (thirdOpt) {
					if (state.mode === 'grouped') {
						thirdOpt.value = 'courses_desc';
						thirdOpt.textContent = 'Más cursos inscritos';
						if (state.sort === 'course_asc') state.sort = 'courses_desc';
					} else {
						thirdOpt.value = 'course_asc';
						thirdOpt.textContent = 'Curso (A–Z)';
						if (state.sort === 'courses_desc') state.sort = 'course_asc';
					}
					sortSelect.value = state.sort;
				}
			}
		}

		function renderEnrollmentsTable(items) {
			var rows = items.map(function (r) {
				var avatar = r.avatar_url
					? '<img src="' + escapeHtml(r.avatar_url) + '" alt="' + escapeHtml(r.name) + '" loading="lazy">'
					: escapeHtml(r.initials || 'E');
				var doneClass = r.progress_pct >= 100 ? ' is-done' : '';
				var itemsText = r.total_items > 0 ? (r.completed_items + '/' + r.total_items + ' ítems') : 'Sin ítems';

				return '' +
					'<tr>' +
						'<td>' +
							'<div class="cap-stu-person">' +
								'<div class="cap-stu-avatar">' + avatar + '</div>' +
								'<div>' +
									'<button type="button" class="cap-stu-name-btn" data-student-id="' + escapeHtml(r.user_id) + '">' + escapeHtml(r.name) + '</button>' +
									'<span class="cap-stu-email">' + escapeHtml(r.email) + '</span>' +
								'</div>' +
							'</div>' +
						'</td>' +
						'<td class="cap-cat-course-cell">' +
							'<strong style="font-size:13.5px;color:#1e293b;display:block;line-height:1.35;">' + escapeHtml(r.course_title) + '</strong>' +
							'<span class="cap-cat-stat-sub">Curso #' + escapeHtml(r.course_id) + '</span>' +
						'</td>' +
						'<td class="cap-cat-duration">' + escapeHtml(r.enrolled_at) + '</td>' +
						'<td>' +
							'<div class="cap-stu-prog-wrap">' +
								'<div class="cap-stu-prog-head">' +
									'<span class="cap-stu-prog-pct">' + escapeHtml(r.progress_pct) + '%</span>' +
									'<span class="cap-stu-prog-items">' + escapeHtml(itemsText) + '</span>' +
								'</div>' +
								'<div class="cap-stu-prog-track"><div class="cap-stu-prog-fill' + doneClass + '" style="width:' + escapeHtml(r.progress_pct) + '%;"></div></div>' +
							'</div>' +
						'</td>' +
						'<td><span class="cap-stu-badge ' + escapeHtml(r.status_badge) + '">' + escapeHtml(r.status_label) + '</span></td>' +
						'<td>' +
							'<div class="cap-cat-actions">' +
								'<button type="button" class="cap-cat-act-btn is-view" data-student-id="' + escapeHtml(r.user_id) + '" title="Ver perfil y todos los cursos del estudiante">' +
									'<span class="dashicons dashicons-visibility"></span>' +
								'</button>' +
								'<a href="' + escapeHtml(r.update_ia_url) + '" class="cap-cat-act-btn is-ai" title="Actualizar este curso con IA">' +
									'<span class="dashicons dashicons-edit"></span>' +
								'</a>' +
							'</div>' +
						'</td>' +
					'</tr>';
			}).join('');

			return '' +
				'<div class="cap-cat-table-wrap">' +
					'<table class="cap-cat-table">' +
						'<thead>' +
							'<tr>' +
								'<th>Estudiante</th>' +
								'<th>Curso</th>' +
								'<th>Inscripción</th>' +
								'<th>Progreso</th>' +
								'<th>Estado</th>' +
								'<th>Acciones</th>' +
							'</tr>' +
						'</thead>' +
						'<tbody>' + rows + '</tbody>' +
					'</table>' +
				'</div>';
		}

		function renderGroupedTable(items) {
			var rows = items.map(function (s) {
				var avatar = s.avatar_url
					? '<img src="' + escapeHtml(s.avatar_url) + '" alt="' + escapeHtml(s.name) + '" loading="lazy">'
					: escapeHtml(s.initials || 'E');
				var chips = (s.course_preview || []).map(function (t) {
					return '<span class="cap-stu-course-chip" title="' + escapeHtml(t) + '">' + escapeHtml(t) + '</span>';
				}).join('');
				if (s.more_courses > 0) {
					chips += '<span class="cap-stu-course-chip is-more">+' + escapeHtml(s.more_courses) + ' más</span>';
				}

				return '' +
					'<tr>' +
						'<td>' +
							'<div class="cap-stu-person">' +
								'<div class="cap-stu-avatar">' + avatar + '</div>' +
								'<div>' +
									'<button type="button" class="cap-stu-name-btn" data-student-id="' + escapeHtml(s.user_id) + '">' + escapeHtml(s.name) + '</button>' +
									'<span class="cap-stu-email">' + escapeHtml(s.email) + '</span>' +
								'</div>' +
							'</div>' +
						'</td>' +
						'<td><div class="cap-stu-course-chips">' + chips + '</div></td>' +
						'<td class="cap-cat-stat-cell"><span class="cap-cat-num-badge is-indigo">' + escapeHtml(s.courses_count) + '</span></td>' +
						'<td class="cap-cat-stat-cell"><span class="cap-cat-num-badge is-cyan">' + escapeHtml(s.completed_count) + '</span></td>' +
						'<td class="cap-cat-duration">' + escapeHtml(s.last_enrolled) + '</td>' +
						'<td>' +
							'<div class="cap-cat-actions">' +
								'<button type="button" class="cap-cat-act-btn is-view" data-student-id="' + escapeHtml(s.user_id) + '" title="Ver detalle y progreso del estudiante">' +
									'<span class="dashicons dashicons-visibility"></span>' +
								'</button>' +
							'</div>' +
						'</td>' +
					'</tr>';
			}).join('');

			return '' +
				'<div class="cap-cat-table-wrap">' +
					'<table class="cap-cat-table">' +
						'<thead>' +
							'<tr>' +
								'<th>Estudiante</th>' +
								'<th>Cursos inscritos</th>' +
								'<th>Total cursos</th>' +
								'<th>Completados</th>' +
								'<th>Última inscripción</th>' +
								'<th>Acciones</th>' +
							'</tr>' +
						'</thead>' +
						'<tbody>' + rows + '</tbody>' +
					'</table>' +
				'</div>';
		}

		function renderCurrentResult() {
			syncModeControls();
			updateExportHref();

			var res = state.result || { items: [], total: 0, page: 1, per_page: state.perPage, total_pages: 1 };
			var items = Array.isArray(res.items) ? res.items : [];
			var total = parseInt(res.total, 10) || 0;
			var page = parseInt(res.page, 10) || 1;
			var perPage = parseInt(res.per_page, 10) || state.perPage;
			var totalPages = parseInt(res.total_pages, 10) || 1;

			if (countPill) {
				var unitLabel = state.mode === 'grouped'
					? (total === 1 ? '1 estudiante' : total + ' estudiantes')
					: (total === 1 ? '1 inscripción' : total + ' inscripciones');
				countPill.textContent = unitLabel;
			}

			if (!items.length) {
				tableHost.innerHTML = '' +
					'<div class="cap-cat-empty">' +
						'<span class="dashicons dashicons-groups"></span>' +
						'<h4>No se encontraron estudiantes</h4>' +
						'<p>Prueba ajustando los filtros de curso, estado o búsqueda.</p>' +
					'</div>';
			} else if (state.mode === 'grouped') {
				tableHost.innerHTML = renderGroupedTable(items);
			} else {
				tableHost.innerHTML = renderEnrollmentsTable(items);
			}

			if (footerInfo) {
				if (total === 0) {
					footerInfo.textContent = 'Sin resultados para los filtros actuales.';
				} else {
					var start = (page - 1) * perPage + 1;
					var end = Math.min(total, start + items.length - 1);
					footerInfo.textContent = 'Mostrando ' + start + '–' + end + ' de ' + total + ' registros';
				}
			}

			if (paginationHost) {
				if (totalPages <= 1) {
					paginationHost.innerHTML = '';
				} else {
					var pHtml = '<button type="button" class="cap-cat-page-btn" data-stu-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>Anterior</button>';
					var maxBtns = 5;
					var sP = Math.max(1, page - 2);
					var eP = Math.min(totalPages, sP + maxBtns - 1);
					if (eP - sP + 1 < maxBtns) sP = Math.max(1, eP - maxBtns + 1);
					for (var i = sP; i <= eP; i++) {
						pHtml += '<button type="button" class="cap-cat-page-btn' + (i === page ? ' is-active' : '') + '" data-stu-page="' + i + '">' + i + '</button>';
					}
					pHtml += '<button type="button" class="cap-cat-page-btn" data-stu-page="' + (page + 1) + '"' + (page >= totalPages ? ' disabled' : '') + '>Siguiente</button>';
					paginationHost.innerHTML = pHtml;
				}
			}
		}

		function fetchStudents(showSuccessToast) {
			if (!window.capIaAdmin) return;
			if (refreshBtn) {
				refreshBtn.disabled = true;
				refreshBtn.classList.add('is-spinning');
			}
			tableHost.style.opacity = '0.55';

			var fd = new FormData();
			fd.append('action', 'cap_ia_list_students');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('mode', state.mode);
			fd.append('course_id', String(state.courseId));
			fd.append('status', state.status);
			fd.append('search', state.search.trim());
			fd.append('sort', state.sort);
			fd.append('page', String(state.page));
			fd.append('per_page', String(state.perPage));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						showToast('error', 'No se pudo cargar el listado de estudiantes.');
						return;
					}
					state.result = json.data;
					if (json.data.kpis) updateKpis(json.data.kpis);
					renderCurrentResult();
					if (showSuccessToast) {
						showToast('success', '<strong>✓ Listado actualizado</strong> desde LearnPress.');
					}
				})
				.catch(function () {
					showToast('error', 'Error de red al consultar estudiantes.');
				})
				.finally(function () {
					tableHost.style.opacity = '1';
					if (refreshBtn) {
						refreshBtn.disabled = false;
						refreshBtn.classList.remove('is-spinning');
					}
				});
		}

		function openStudentDetailModal(userId) {
			if (!modal || !modalBody || !window.capIaAdmin) return;

			modalBody.innerHTML = '' +
				'<div class="cap-stu-modal-hero">' +
					'<div class="cap-stu-avatar is-lg"><span class="dashicons dashicons-admin-users"></span></div>' +
					'<div><h3 id="cap-stu-modal-title">Cargando estudiante...</h3><div class="cap-stu-modal-hero-meta">Consultando inscripciones y progreso</div></div>' +
				'</div>' +
				'<div class="cap-cat-modal-content"><div class="cap-stu-loading">Cargando historial de cursos...</div></div>';

			modal.hidden = false;
			modal.setAttribute('aria-hidden', 'false');

			var fd = new FormData();
			fd.append('action', 'cap_ia_get_student_detail');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('user_id', String(userId));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data || !json.data.student) {
						modalBody.querySelector('.cap-cat-modal-content').innerHTML =
							'<div class="cap-cb-alert is-error">' + escapeHtml((json && json.data && json.data.message) || 'No se pudo cargar el detalle.') + '</div>';
						return;
					}
					var s = json.data.student;
					var courses = Array.isArray(json.data.courses) ? json.data.courses : [];
					var avatar = s.avatar_url
						? '<img src="' + escapeHtml(s.avatar_url) + '" alt="' + escapeHtml(s.name) + '">'
						: escapeHtml(s.initials || 'E');

					var rowsHtml = courses.length
						? courses.map(function (c) {
							var doneClass = c.progress_pct >= 100 ? ' is-done' : '';
							var itemsText = c.total_items > 0 ? (c.completed_items + '/' + c.total_items) : '—';
							return '' +
								'<tr>' +
									'<td>' +
										'<strong style="display:block;font-size:13px;color:#1e293b;">' + escapeHtml(c.course_title) + '</strong>' +
										'<span class="cap-cat-stat-sub">Inscrito: ' + escapeHtml(c.enrolled_at) + '</span>' +
									'</td>' +
									'<td>' +
										'<div class="cap-stu-prog-wrap">' +
											'<div class="cap-stu-prog-head"><span class="cap-stu-prog-pct">' + escapeHtml(c.progress_pct) + '%</span><span class="cap-stu-prog-items">' + escapeHtml(itemsText) + '</span></div>' +
											'<div class="cap-stu-prog-track"><div class="cap-stu-prog-fill' + doneClass + '" style="width:' + escapeHtml(c.progress_pct) + '%;"></div></div>' +
										'</div>' +
									'</td>' +
									'<td><span class="cap-stu-badge ' + escapeHtml(c.status_badge) + '">' + escapeHtml(c.status_label) + '</span></td>' +
									'<td><a href="' + escapeHtml(c.course_url) + '" target="_blank" rel="noopener" class="cap-cat-act-btn is-ext" title="Abrir curso"><span class="dashicons dashicons-external"></span></a></td>' +
								'</tr>';
						}).join('')
						: '<tr><td colspan="4" class="cap-cb-muted" style="text-align:center;padding:20px;">Sin cursos inscritos.</td></tr>';

					modalBody.innerHTML = '' +
						'<div class="cap-stu-modal-hero">' +
							'<div class="cap-stu-avatar is-lg">' + avatar + '</div>' +
							'<div>' +
								'<h3 id="cap-stu-modal-title">' + escapeHtml(s.name) + '</h3>' +
								'<div class="cap-stu-modal-hero-meta">' + escapeHtml(s.email) + ' · @' + escapeHtml(s.username) + ' · Registro: ' + escapeHtml(s.registered_at) + '</div>' +
							'</div>' +
						'</div>' +
						'<div class="cap-cat-modal-content">' +
							'<div class="cap-cat-modal-stats">' +
								'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-book-alt"></span>' + escapeHtml(s.total_courses) + ' ' + (s.total_courses === 1 ? 'curso' : 'cursos') + '</span>' +
								'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-awards"></span>' + escapeHtml(s.completed) + ' completados</span>' +
								'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-chart-line"></span>' + escapeHtml(s.avg_progress) + '% progreso promedio</span>' +
							'</div>' +
							'<div class="cap-stu-modal-list">' +
								'<table class="cap-cat-table">' +
									'<thead><tr><th>Curso</th><th>Progreso</th><th>Estado</th><th>Ver</th></tr></thead>' +
									'<tbody>' + rowsHtml + '</tbody>' +
								'</table>' +
							'</div>' +
							'<div class="cap-cat-modal-actions">' +
								(s.edit_user_url ? '<a href="' + escapeHtml(s.edit_user_url) + '" target="_blank" rel="noopener" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm"><span class="dashicons dashicons-admin-users"></span> Ver usuario en WordPress</a>' : '') +
								'<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" data-close-stu-modal="1">Cerrar</button>' +
							'</div>' +
						'</div>';
				})
				.catch(function () {
					var cHost = modalBody.querySelector('.cap-cat-modal-content');
					if (cHost) cHost.innerHTML = '<div class="cap-cb-alert is-error">Error de red al consultar el estudiante.</div>';
				});
		}

		function closeStuModal() {
			if (!modal) return;
			modal.hidden = true;
			modal.setAttribute('aria-hidden', 'true');
		}

		// Events
		if (searchInput) {
			searchInput.addEventListener('input', function () {
				state.search = searchInput.value;
				state.page = 1;
				if (state.debounceTimer) clearTimeout(state.debounceTimer);
				state.debounceTimer = setTimeout(function () { fetchStudents(false); }, 280);
			});
		}
		if (courseSelect) {
			courseSelect.addEventListener('change', function () {
				state.courseId = parseInt(courseSelect.value, 10) || 0;
				state.page = 1;
				fetchStudents(false);
			});
		}
		if (statusSelect) {
			statusSelect.addEventListener('change', function () {
				state.status = statusSelect.value;
				state.page = 1;
				fetchStudents(false);
			});
		}
		if (perPageSelect) {
			perPageSelect.addEventListener('change', function () {
				state.perPage = parseInt(perPageSelect.value, 10) || 15;
				state.page = 1;
				fetchStudents(false);
			});
		}
		if (sortSelect) {
			sortSelect.addEventListener('change', function () {
				state.sort = sortSelect.value;
				state.page = 1;
				fetchStudents(false);
			});
		}
		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				state.search = '';
				state.courseId = 0;
				state.status = 'all';
				state.sort = 'recent';
				state.page = 1;
				if (searchInput) searchInput.value = '';
				if (courseSelect) courseSelect.value = '0';
				if (statusSelect) statusSelect.value = 'all';
				if (sortSelect) sortSelect.value = 'recent';
				fetchStudents(false);
			});
		}
		modeButtons.forEach(function (btn) {
			btn.addEventListener('click', function () {
				var m = btn.getAttribute('data-mode');
				if (m !== 'enrollments' && m !== 'grouped') return;
				if (state.mode === m) return;
				state.mode = m;
				state.page = 1;
				syncModeControls();
				fetchStudents(false);
			});
		});
		if (refreshBtn) {
			refreshBtn.addEventListener('click', function () { fetchStudents(true); });
		}
		if (paginationHost) {
			paginationHost.addEventListener('click', function (e) {
				var btn = e.target.closest('button[data-stu-page]');
				if (!btn || btn.disabled) return;
				state.page = parseInt(btn.getAttribute('data-stu-page'), 10) || 1;
				fetchStudents(false);
				root.scrollIntoView({ behavior: 'smooth', block: 'start' });
			});
		}
		tableHost.addEventListener('click', function (e) {
			var trigger = e.target.closest('[data-student-id]');
			if (trigger) {
				openStudentDetailModal(trigger.getAttribute('data-student-id'));
			}
		});
		if (modal) {
			modal.addEventListener('click', function (e) {
				if (e.target && e.target.closest('[data-close-stu-modal="1"]')) {
					closeStuModal();
				}
			});
			document.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && !modal.hidden) {
					closeStuModal();
				}
			});
		}

		renderCurrentResult();
	}

	/* =========================================================================
	   TAB: GESTIÓN DE CERTIFICADOS
	   ========================================================================= */
	function initCertificatesTab() {
		var root = document.getElementById('cap-certificates-root');
		var dataEl = document.getElementById('cap-certificates-initial-data');
		var tableHost = document.getElementById('cap-cert-table-host');
		if (!root || !dataEl || !tableHost) return;

		var initial = {};
		try {
			initial = JSON.parse(dataEl.textContent || '{}');
		} catch (e) {
			initial = {};
		}

		var searchInput = document.getElementById('cap-cert-search');
		var courseSelect = document.getElementById('cap-cert-course');
		var statusSelect = document.getElementById('cap-cert-status');
		var dateInput = document.getElementById('cap-cert-date');
		var resetBtn = document.getElementById('cap-cert-reset');
		var refreshBtn = document.getElementById('cap-cert-refresh');
		var exportLink = document.getElementById('cap-cert-export');
		var syncBtn = document.getElementById('cap-cert-sync-btn');
		var openIssueBtn = document.getElementById('cap-cert-open-issue');
		var countPill = document.getElementById('cap-cert-count-pill');
		var footerInfo = document.getElementById('cap-cert-footer-info');
		var paginationHost = document.getElementById('cap-cert-pagination');
		var toastBox = document.getElementById('cap-cert-toast');

		var kpiTotal = document.getElementById('cap-cert-kpi-total');
		var kpiValid = document.getElementById('cap-cert-kpi-valid');
		var kpiValidPct = document.getElementById('cap-cert-kpi-valid-pct');
		var kpiRevoked = document.getElementById('cap-cert-kpi-revoked');
		var kpiRevokedPct = document.getElementById('cap-cert-kpi-revoked-pct');
		var kpiToday = document.getElementById('cap-cert-kpi-today');

		var issueModal = document.getElementById('cap-cert-issue-modal');
		var issueForm = document.getElementById('cap-cert-issue-form');
		var ciCourse = document.getElementById('cap-ci-course');
		var ciStudentSelect = document.getElementById('cap-ci-student-select');
		var ciStudentName = document.getElementById('cap-ci-student-name');
		var ciStudentEmail = document.getElementById('cap-ci-student-email');
		var ciGrade = document.getElementById('cap-ci-grade');
		var ciHours = document.getElementById('cap-ci-hours');
		var ciInstructor = document.getElementById('cap-ci-instructor');
		var ciSubmit = document.getElementById('cap-ci-submit');
		var ciFeedback = document.getElementById('cap-ci-feedback');

		var detailModal = document.getElementById('cap-cert-detail-modal');
		var detailBody = document.getElementById('cap-cert-detail-body');

		var state = {
			search: '',
			courseId: 0,
			status: 'all',
			date: '',
			page: 1,
			perPage: 15,
			canDelete: !!initial.can_delete,
			exportBase: initial.export_base || '',
			result: initial.result || { items: [], total: 0, page: 1, per_page: 15, total_pages: 1 },
			candidates: [],
			debounceTimer: null,
			toastTimer: null
		};

		function showToast(type, html) {
			if (!toastBox) return;
			if (state.toastTimer) clearTimeout(state.toastTimer);
			toastBox.hidden = false;
			toastBox.className = 'cap-cb-alert is-' + type;
			toastBox.innerHTML = html;
			state.toastTimer = setTimeout(function () { toastBox.hidden = true; }, 5500);
		}

		function copyText(text, label) {
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(function () {
					showToast('success', '<strong>✓ Copiado:</strong> ' + escapeHtml(label || text));
				});
			} else {
				window.prompt('Copia este valor:', text);
			}
		}

		function updateExportHref() {
			if (!exportLink || !state.exportBase) return;
			try {
				var u = new URL(state.exportBase, window.location.origin);
				if (state.courseId > 0) u.searchParams.set('course_id', String(state.courseId));
				else u.searchParams.delete('course_id');
				if (state.status && state.status !== 'all') u.searchParams.set('status', state.status);
				else u.searchParams.delete('status');
				if (state.search.trim() !== '') u.searchParams.set('search', state.search.trim());
				else u.searchParams.delete('search');
				if (state.date) u.searchParams.set('date', state.date);
				else u.searchParams.delete('date');
				exportLink.href = u.toString();
			} catch (e) { /* keep base */ }
		}

		function updateKpis(k) {
			if (!k) return;
			if (kpiTotal) kpiTotal.textContent = (k.total || 0).toLocaleString('es-EC');
			if (kpiValid) kpiValid.textContent = (k.valid || 0).toLocaleString('es-EC');
			if (kpiValidPct) kpiValidPct.textContent = (k.valid_pct || 0) + '% del total';
			if (kpiRevoked) kpiRevoked.textContent = (k.revoked || 0).toLocaleString('es-EC');
			if (kpiRevokedPct) kpiRevokedPct.textContent = (k.revoked_pct || 0) + '% del total';
			if (kpiToday) kpiToday.textContent = (k.today || 0).toLocaleString('es-EC');
		}

		function findCertById(id) {
			var items = (state.result && state.result.items) || [];
			var num = parseInt(id, 10);
			for (var i = 0; i < items.length; i++) {
				if (parseInt(items[i].id, 10) === num) return items[i];
			}
			return null;
		}

		function renderTable() {
			updateExportHref();
			var res = state.result || { items: [], total: 0, page: 1, per_page: 15, total_pages: 1 };
			var items = Array.isArray(res.items) ? res.items : [];
			var total = parseInt(res.total, 10) || 0;
			var page = parseInt(res.page, 10) || 1;
			var perPage = parseInt(res.per_page, 10) || state.perPage;
			var totalPages = parseInt(res.total_pages, 10) || 1;

			if (countPill) {
				countPill.textContent = total === 1 ? '1 certificado' : total + ' certificados';
			}

			if (!items.length) {
				tableHost.innerHTML = '' +
					'<div class="cap-cat-empty">' +
						'<span class="dashicons dashicons-awards"></span>' +
						'<h4>Aún no hay certificados en esta vista</h4>' +
						'<p>Haz clic en <strong>Sincronizar aprobados</strong> para emitir automáticamente a los estudiantes que ya finalizaron cursos en LearnPress, o pulsa <strong>Generar Certificado</strong>.</p>' +
					'</div>';
			} else {
				var rows = items.map(function (c) {
					var isValid = c.status === 'valid';
					var avatar = c.avatar_url
						? '<img src="' + escapeHtml(c.avatar_url) + '" alt="' + escapeHtml(c.student_name) + '" loading="lazy">'
						: escapeHtml((c.student_name || 'E').substring(0, 1).toUpperCase());

					return '' +
						'<tr>' +
							'<td><button type="button" class="cap-cert-code-btn" data-copy-code="' + escapeHtml(c.code) + '" title="Clic para copiar código">' + escapeHtml(c.code) + '</button></td>' +
							'<td>' +
								'<div class="cap-stu-person">' +
									'<div class="cap-stu-avatar">' + avatar + '</div>' +
									'<div>' +
										'<strong style="display:block;font-size:13.5px;color:#1e293b;">' + escapeHtml(c.student_name) + '</strong>' +
										'<span class="cap-stu-email">' + escapeHtml(c.student_email || 'Sin correo') + '</span>' +
									'</div>' +
								'</div>' +
							'</td>' +
							'<td class="cap-cat-course-cell">' +
								'<strong style="display:block;font-size:13.5px;color:#1e293b;line-height:1.35;">' + escapeHtml(c.course_title) + '</strong>' +
								'<span class="cap-cat-stat-sub">' + escapeHtml((c.category_name || 'Formación Continua') + (c.hours_label ? ' · ' + c.hours_label : '')) + '</span>' +
							'</td>' +
							'<td><span class="cap-cert-grade-pill">' + escapeHtml(c.grade_label) + '</span></td>' +
							'<td class="cap-cat-duration">' + escapeHtml(c.issued_human) + '</td>' +
							'<td><span class="cap-cert-status-pill ' + (isValid ? 'is-valid' : 'is-revoked') + '">' + (isValid ? '✓ Válido' : '✕ Anulado') + '</span></td>' +
							'<td>' +
								'<div class="cap-cat-actions">' +
									'<a href="' + escapeHtml(c.public_url) + '" target="_blank" rel="noopener" class="cap-cat-act-btn is-ai" title="Abrir Certificado / Descargar PDF">' +
										'<span class="dashicons dashicons-awards"></span>' +
									'</a>' +
									'<button type="button" class="cap-cat-act-btn is-view" data-cert-detail="' + escapeHtml(c.id) + '" title="Ver detalles y enlace público">' +
										'<span class="dashicons dashicons-visibility"></span>' +
									'</button>' +
									'<button type="button" class="cap-cat-act-btn ' + (isValid ? 'is-revoke' : 'is-restore') + '" data-cert-toggle="' + escapeHtml(c.id) + '" data-next-status="' + (isValid ? 'revoked' : 'valid') + '" title="' + (isValid ? 'Anular certificado' : 'Reactivar certificado') + '">' +
										'<span class="dashicons ' + (isValid ? 'dashicons-dismiss' : 'dashicons-yes') + '"></span>' +
									'</button>' +
									(state.canDelete
										? '<button type="button" class="cap-cat-act-btn is-ext" data-cert-delete="' + escapeHtml(c.id) + '" title="Eliminar permanentemente"><span class="dashicons dashicons-trash"></span></button>'
										: '') +
								'</div>' +
							'</td>' +
						'</tr>';
				}).join('');

				tableHost.innerHTML = '' +
					'<div class="cap-cat-table-wrap">' +
						'<table class="cap-cat-table cap-cert-table">' +
							'<thead><tr>' +
								'<th>Código</th>' +
								'<th>Estudiante</th>' +
								'<th>Curso</th>' +
								'<th>Nota</th>' +
								'<th>Emisión</th>' +
								'<th>Estado</th>' +
								'<th>Acciones</th>' +
							'</tr></thead>' +
							'<tbody>' + rows + '</tbody>' +
						'</table>' +
					'</div>';
			}

			if (footerInfo) {
				if (total === 0) {
					footerInfo.textContent = 'Sin certificados para los filtros actuales.';
				} else {
					var start = (page - 1) * perPage + 1;
					var end = Math.min(total, start + items.length - 1);
					footerInfo.textContent = 'Mostrando ' + start + '–' + end + ' de ' + total + ' certificados';
				}
			}

			if (paginationHost) {
				if (totalPages <= 1) {
					paginationHost.innerHTML = '';
				} else {
					var pHtml = '<button type="button" class="cap-cat-page-btn" data-cert-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>Anterior</button>';
					for (var p = 1; p <= totalPages; p++) {
						pHtml += '<button type="button" class="cap-cat-page-btn' + (p === page ? ' is-active' : '') + '" data-cert-page="' + p + '">' + p + '</button>';
					}
					pHtml += '<button type="button" class="cap-cat-page-btn" data-cert-page="' + (page + 1) + '"' + (page >= totalPages ? ' disabled' : '') + '>Siguiente</button>';
					paginationHost.innerHTML = pHtml;
				}
			}
		}

		function fetchCertificates(showUpdatedToast) {
			if (!window.capIaAdmin) return;
			if (refreshBtn) {
				refreshBtn.disabled = true;
				refreshBtn.classList.add('is-spinning');
			}
			tableHost.style.opacity = '0.55';

			var fd = new FormData();
			fd.append('action', 'cap_ia_list_certificates');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('search', state.search.trim());
			fd.append('course_id', String(state.courseId));
			fd.append('status', state.status);
			fd.append('date', state.date);
			fd.append('page', String(state.page));
			fd.append('per_page', String(state.perPage));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) return;
					state.result = json.data;
					if (json.data.kpis) updateKpis(json.data.kpis);
					renderTable();
					if (showUpdatedToast) showToast('success', '<strong>✓ Lista de certificados actualizada.</strong>');
				})
				.finally(function () {
					tableHost.style.opacity = '1';
					if (refreshBtn) {
						refreshBtn.disabled = false;
						refreshBtn.classList.remove('is-spinning');
					}
				});
		}

		function openDetailModal(cert) {
			if (!cert || !detailModal || !detailBody) return;
			var isValid = cert.status === 'valid';

			detailBody.innerHTML = '' +
				'<div class="cap-stu-modal-hero">' +
					'<div class="cap-stu-avatar is-lg"><span class="dashicons dashicons-awards"></span></div>' +
					'<div>' +
						'<h3 id="cap-cert-detail-title">Detalles del Certificado</h3>' +
						'<div class="cap-stu-modal-hero-meta">' + escapeHtml(cert.student_name) + ' · ' + escapeHtml(cert.course_title) + '</div>' +
					'</div>' +
				'</div>' +
				'<div class="cap-cat-modal-content">' +
					'<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">' +
						'<div>' +
							'<span class="cap-cert-detail-label">Código de Verificación</span>' +
							'<button type="button" class="cap-cert-code-btn" data-copy-code="' + escapeHtml(cert.code) + '">' + escapeHtml(cert.code) + ' · Copiar</button>' +
						'</div>' +
						'<div>' +
							'<span class="cap-cert-detail-label">Estado</span>' +
							'<span class="cap-cert-status-pill ' + (isValid ? 'is-valid' : 'is-revoked') + '">' + (isValid ? '✓ Válido' : '✕ Anulado') + '</span>' +
						'</div>' +
					'</div>' +
					'<div class="cap-cert-detail-grid">' +
						'<div class="cap-cert-detail-item"><span class="cap-cert-detail-label">Estudiante</span><span class="cap-cert-detail-val">' + escapeHtml(cert.student_name) + '</span><span class="cap-stu-email">' + escapeHtml(cert.student_email || '—') + '</span></div>' +
						'<div class="cap-cert-detail-item"><span class="cap-cert-detail-label">Calificación</span><span class="cap-cert-detail-val">' + escapeHtml(cert.grade_label) + '</span></div>' +
						'<div class="cap-cert-detail-item"><span class="cap-cert-detail-label">Horas certificadas</span><span class="cap-cert-detail-val">' + escapeHtml(cert.hours_label || '—') + '</span></div>' +
						'<div class="cap-cert-detail-item"><span class="cap-cert-detail-label">Instructor</span><span class="cap-cert-detail-val">' + escapeHtml(cert.instructor_name) + '</span></div>' +
						'<div class="cap-cert-detail-item"><span class="cap-cert-detail-label">Fecha de emisión</span><span class="cap-cert-detail-val">' + escapeHtml(cert.issued_long || cert.issued_human) + '</span></div>' +
						'<div class="cap-cert-detail-item"><span class="cap-cert-detail-label">Categoría</span><span class="cap-cert-detail-val">' + escapeHtml(cert.category_name || 'Formación Continua') + '</span></div>' +
					'</div>' +
					'<span class="cap-cert-detail-label">URL pública de verificación y descarga PDF</span>' +
					'<div class="cap-cert-copy-row">' +
						'<input type="text" readonly value="' + escapeHtml(cert.public_url) + '">' +
						'<button type="button" class="cap-cb-btn cap-cb-btn-outline cap-cb-btn-sm" data-copy-url="' + escapeHtml(cert.public_url) + '">Copiar URL</button>' +
					'</div>' +
					'<div class="cap-cat-modal-actions">' +
						'<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" data-close-cert-modal="detail">Cerrar</button>' +
					'</div>' +
				'</div>';

			detailModal.hidden = false;
			detailModal.setAttribute('aria-hidden', 'false');
		}

		function closeModal(which) {
			var target = which === 'issue' ? issueModal : detailModal;
			if (!target) return;
			target.hidden = true;
			target.setAttribute('aria-hidden', 'true');
		}

		// Filters
		if (searchInput) {
			searchInput.addEventListener('input', function () {
				state.search = searchInput.value;
				state.page = 1;
				if (state.debounceTimer) clearTimeout(state.debounceTimer);
				state.debounceTimer = setTimeout(function () { fetchCertificates(false); }, 280);
			});
		}
		if (courseSelect) {
			courseSelect.addEventListener('change', function () {
				state.courseId = parseInt(courseSelect.value, 10) || 0;
				state.page = 1;
				fetchCertificates(false);
			});
		}
		if (statusSelect) {
			statusSelect.addEventListener('change', function () {
				state.status = statusSelect.value;
				state.page = 1;
				fetchCertificates(false);
			});
		}
		if (dateInput) {
			dateInput.addEventListener('change', function () {
				state.date = dateInput.value;
				state.page = 1;
				fetchCertificates(false);
			});
		}
		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				state.search = '';
				state.courseId = 0;
				state.status = 'all';
				state.date = '';
				state.page = 1;
				if (searchInput) searchInput.value = '';
				if (courseSelect) courseSelect.value = '0';
				if (statusSelect) statusSelect.value = 'all';
				if (dateInput) dateInput.value = '';
				fetchCertificates(false);
			});
		}
		if (refreshBtn) {
			refreshBtn.addEventListener('click', function () { fetchCertificates(true); });
		}

		// Sync completed LearnPress courses
		if (syncBtn && window.capIaAdmin) {
			syncBtn.addEventListener('click', function () {
				syncBtn.disabled = true;
				var orig = syncBtn.innerHTML;
				syncBtn.textContent = 'Sincronizando...';

				var fd = new FormData();
				fd.append('action', 'cap_ia_sync_certificates');
				fd.append('nonce', window.capIaAdmin.nonce);

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data) {
							showToast('success', '<strong>✓ ' + escapeHtml(json.data.message) + '</strong>');
							state.page = 1;
							fetchCertificates(false);
						} else {
							showToast('error', escapeHtml((json && json.data && json.data.message) || 'No se pudo sincronizar.'));
						}
					})
					.catch(function () {
						showToast('error', 'Error de red al sincronizar certificados.');
					})
					.finally(function () {
						syncBtn.disabled = false;
						syncBtn.innerHTML = orig;
					});
			});
		}

		// Open Issue Modal
		if (openIssueBtn && issueModal) {
			openIssueBtn.addEventListener('click', function () {
				if (ciFeedback) ciFeedback.hidden = true;
				issueModal.hidden = false;
				issueModal.setAttribute('aria-hidden', 'false');
			});
		}

		// Load course candidates & default metadata when course changes in Issue Modal
		if (ciCourse && window.capIaAdmin) {
			ciCourse.addEventListener('change', function () {
				var cid = parseInt(ciCourse.value, 10) || 0;
				state.candidates = [];
				if (ciStudentSelect) {
					ciStudentSelect.innerHTML = '<option value="0">— Ingreso manual (o espera mientras carga...) —</option>';
				}
				if (!cid) return;

				var fd = new FormData();
				fd.append('action', 'cap_ia_cert_course_candidates');
				fd.append('nonce', window.capIaAdmin.nonce);
				fd.append('course_id', String(cid));

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (!json || !json.success || !json.data) return;
						var meta = json.data.meta || {};
						if (ciHours && meta.hours) ciHours.value = meta.hours;
						if (ciInstructor && meta.instructor) ciInstructor.value = meta.instructor;

						state.candidates = Array.isArray(json.data.students) ? json.data.students : [];
						if (ciStudentSelect) {
							var opts = '<option value="0">— Ingresar nombre manualmente —</option>';
							state.candidates.forEach(function (st) {
								opts += '<option value="' + escapeHtml(st.user_id) + '">' + escapeHtml(st.name + ' (' + st.email + ') · ' + st.status_label + ' ' + st.progress_pct + '%') + '</option>';
							});
							ciStudentSelect.innerHTML = opts;
						}
					});
			});
		}

		if (ciStudentSelect) {
			ciStudentSelect.addEventListener('change', function () {
				var uid = parseInt(ciStudentSelect.value, 10) || 0;
				if (!uid) return;
				for (var i = 0; i < state.candidates.length; i++) {
					if (parseInt(state.candidates[i].user_id, 10) === uid) {
						if (ciStudentName) ciStudentName.value = state.candidates[i].name || '';
						if (ciStudentEmail) ciStudentEmail.value = state.candidates[i].email || '';
						break;
					}
				}
			});
		}

		// Submit manual issue form
		if (issueForm && window.capIaAdmin) {
			issueForm.addEventListener('submit', function (e) {
				e.preventDefault();
				if (ciFeedback) ciFeedback.hidden = true;
				var cid = parseInt(ciCourse ? ciCourse.value : '0', 10) || 0;
				if (!cid) {
					if (ciFeedback) {
						ciFeedback.hidden = false;
						ciFeedback.className = 'cap-cb-alert is-error';
						ciFeedback.textContent = 'Debes seleccionar un curso de LearnPress.';
					}
					return;
				}

				if (ciSubmit) {
					ciSubmit.disabled = true;
					ciSubmit.textContent = 'Emitiendo...';
				}

				var fd = new FormData(issueForm);
				fd.append('action', 'cap_ia_issue_certificate');
				fd.append('nonce', window.capIaAdmin.nonce);

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (!json || !json.success || !json.data) {
							if (ciFeedback) {
								ciFeedback.hidden = false;
								ciFeedback.className = 'cap-cb-alert is-error';
								ciFeedback.textContent = (json && json.data && json.data.message) || 'No se pudo emitir el certificado.';
							}
							return;
						}
						var cert = json.data.certificate;
						closeModal('issue');
						issueForm.reset();
						if (ciGrade) ciGrade.value = '100';
						showToast(
							'success',
							'<strong>✓ ' + escapeHtml(json.data.message) + '</strong> ' +
							'<a href="' + escapeHtml(cert.public_url) + '" target="_blank" rel="noopener" style="font-weight:700;margin-left:8px;">Abrir Certificado PDF →</a>'
						);
						state.page = 1;
						fetchCertificates(false);
					})
					.catch(function () {
						if (ciFeedback) {
							ciFeedback.hidden = false;
							ciFeedback.className = 'cap-cb-alert is-error';
							ciFeedback.textContent = 'Error de red al emitir el certificado.';
						}
					})
					.finally(function () {
						if (ciSubmit) {
							ciSubmit.disabled = false;
							ciSubmit.innerHTML = '<span class="dashicons dashicons-awards"></span> Emitir Certificado';
						}
					});
			});
		}

		// Table clicks
		tableHost.addEventListener('click', function (e) {
			var copyCodeBtn = e.target.closest('[data-copy-code]');
			if (copyCodeBtn) {
				copyText(copyCodeBtn.getAttribute('data-copy-code'), 'Código ' + copyCodeBtn.getAttribute('data-copy-code'));
				return;
			}

			var detailBtn = e.target.closest('[data-cert-detail]');
			if (detailBtn) {
				openDetailModal(findCertById(detailBtn.getAttribute('data-cert-detail')));
				return;
			}

			var toggleBtn = e.target.closest('[data-cert-toggle]');
			if (toggleBtn && window.capIaAdmin) {
				var certId = toggleBtn.getAttribute('data-cert-toggle');
				var nextStatus = toggleBtn.getAttribute('data-next-status');
				if (nextStatus === 'revoked' && !window.confirm('¿Deseas anular este certificado? Seguirá registrado pero aparecerá como ANULADO al verificarlo.')) {
					return;
				}
				var fd = new FormData();
				fd.append('action', 'cap_ia_toggle_certificate');
				fd.append('nonce', window.capIaAdmin.nonce);
				fd.append('cert_id', String(certId));
				fd.append('status', nextStatus);

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data) {
							showToast('success', '<strong>✓ ' + escapeHtml(json.data.message) + '</strong>');
							fetchCertificates(false);
						}
					});
				return;
			}

			var delBtn = e.target.closest('[data-cert-delete]');
			if (delBtn && window.capIaAdmin) {
				if (!window.confirm('¿Eliminar permanentemente este certificado? Esta acción no se puede deshacer.')) {
					return;
				}
				var fdDel = new FormData();
				fdDel.append('action', 'cap_ia_delete_certificate');
				fdDel.append('nonce', window.capIaAdmin.nonce);
				fdDel.append('cert_id', String(delBtn.getAttribute('data-cert-delete')));

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fdDel })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data) {
							showToast('success', '<strong>✓ ' + escapeHtml(json.data.message) + '</strong>');
							fetchCertificates(false);
						}
					});
			}
		});

		if (paginationHost) {
			paginationHost.addEventListener('click', function (e) {
				var btn = e.target.closest('button[data-cert-page]');
				if (!btn || btn.disabled) return;
				state.page = parseInt(btn.getAttribute('data-cert-page'), 10) || 1;
				fetchCertificates(false);
			});
		}

		// Modal close & copy events
		[issueModal, detailModal].forEach(function (m) {
			if (!m) return;
			m.addEventListener('click', function (e) {
				var closeEl = e.target.closest('[data-close-cert-modal]');
				if (closeEl) {
					closeModal(closeEl.getAttribute('data-close-cert-modal'));
					return;
				}
				var cpCode = e.target.closest('[data-copy-code]');
				if (cpCode) {
					copyText(cpCode.getAttribute('data-copy-code'), 'Código ' + cpCode.getAttribute('data-copy-code'));
					return;
				}
				var cpUrl = e.target.closest('[data-copy-url]');
				if (cpUrl) {
					copyText(cpUrl.getAttribute('data-copy-url'), 'Enlace público de verificación');
				}
			});
		});

		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				if (issueModal && !issueModal.hidden) closeModal('issue');
				if (detailModal && !detailModal.hidden) closeModal('detail');
			}
		});

		renderTable();
	}

	/* =========================================================================
	   TAB: USUARIOS REGISTRADOS (EXCLUSIVO ADMINISTRADOR + CHECKLIST BORRADO)
	   ========================================================================= */
	function initUsersManagerTab() {
		var root = document.getElementById('cap-users-manager-root');
		var dataEl = document.getElementById('cap-users-initial-data');
		var tableHost = document.getElementById('cap-usr-table-host');
		if (!root || !dataEl || !tableHost) return;

		var initial = {};
		try {
			initial = JSON.parse(dataEl.textContent || '{}');
		} catch (e) {
			initial = {};
		}

		var searchInput = document.getElementById('cap-usr-search');
		var roleSelect = document.getElementById('cap-usr-role');
		var enrollSelect = document.getElementById('cap-usr-enrollment');
		var resetBtn = document.getElementById('cap-usr-reset');
		var perPageSelect = document.getElementById('cap-usr-perpage');
		var sortSelect = document.getElementById('cap-usr-sort');
		var refreshBtn = document.getElementById('cap-usr-refresh');
		var exportLink = document.getElementById('cap-usr-export');
		var countPill = document.getElementById('cap-usr-count-pill');
		var footerInfo = document.getElementById('cap-usr-footer-info');
		var paginationHost = document.getElementById('cap-usr-pagination');
		var toastBox = document.getElementById('cap-usr-toast');

		var selectPageCb = document.getElementById('cap-usr-select-page');
		var bulkBar = document.getElementById('cap-usr-bulk-bar');
		var bulkCount = document.getElementById('cap-usr-bulk-count');
		var bulkClearBtn = document.getElementById('cap-usr-bulk-clear');
		var bulkDeleteBtn = document.getElementById('cap-usr-bulk-delete');

		var kpiTotal = document.getElementById('cap-usr-kpi-total');
		var kpiStudents = document.getElementById('cap-usr-kpi-students');
		var kpiStaff = document.getElementById('cap-usr-kpi-staff');
		var kpiNew = document.getElementById('cap-usr-kpi-new');

		var detailModal = document.getElementById('cap-usr-detail-modal');
		var detailBody = document.getElementById('cap-usr-detail-body');
		var delModal = document.getElementById('cap-usr-delete-modal');
		var delSubtitle = document.getElementById('cap-usr-del-subtitle');
		var delWarning = document.getElementById('cap-usr-del-warning');
		var delList = document.getElementById('cap-usr-del-list');
		var delConfirmBtn = document.getElementById('cap-usr-del-confirm');

		var state = {
			search: '',
			role: 'all',
			enrollment: 'all',
			sort: 'recent',
			perPage: 15,
			page: 1,
			exportBase: initial.export_base || '',
			result: initial.result || { items: [], total: 0, page: 1, per_page: 15, total_pages: 1 },
			selectedMap: {},
			pendingDeleteUsers: [],
			debounceTimer: null,
			toastTimer: null
		};

		function showToast(type, html) {
			if (!toastBox) return;
			if (state.toastTimer) clearTimeout(state.toastTimer);
			toastBox.hidden = false;
			toastBox.className = 'cap-cb-alert is-' + type;
			toastBox.innerHTML = html;
			state.toastTimer = setTimeout(function () { toastBox.hidden = true; }, 5000);
		}

		function updateExportHref() {
			if (!exportLink || !state.exportBase) return;
			try {
				var u = new URL(state.exportBase, window.location.origin);
				if (state.search.trim() !== '') u.searchParams.set('search', state.search.trim());
				else u.searchParams.delete('search');
				if (state.role && state.role !== 'all') u.searchParams.set('role', state.role);
				else u.searchParams.delete('role');
				if (state.enrollment && state.enrollment !== 'all') u.searchParams.set('enrollment', state.enrollment);
				else u.searchParams.delete('enrollment');
				if (state.sort) u.searchParams.set('sort', state.sort);
				exportLink.href = u.toString();
			} catch (e) { /* keep base */ }
		}

		function updateKpis(k) {
			if (!k) return;
			if (kpiTotal) kpiTotal.textContent = (k.total || 0).toLocaleString('es-EC');
			if (kpiStudents) kpiStudents.textContent = (k.students || 0).toLocaleString('es-EC');
			if (kpiStaff) kpiStaff.textContent = (k.staff || 0).toLocaleString('es-EC');
			if (kpiNew) kpiNew.textContent = (k.new_30d || 0).toLocaleString('es-EC');
		}

		function getSelectedIds() {
			return Object.keys(state.selectedMap).map(function (k) { return parseInt(k, 10); }).filter(Boolean);
		}

		function syncSelectionUI() {
			var ids = getSelectedIds();
			var count = ids.length;
			if (bulkBar) bulkBar.hidden = count === 0;
			if (bulkCount) {
				bulkCount.textContent = count === 1 ? '1 usuario seleccionado' : (count + ' usuarios seleccionados');
			}
			if (bulkDeleteBtn) {
				bulkDeleteBtn.innerHTML = '<span class="dashicons dashicons-trash"></span><span>Eliminar seleccionados (' + count + ')</span>';
			}

			var items = (state.result && state.result.items) || [];
			var deletable = items.filter(function (u) { return !!u.can_delete; });
			var allChecked = deletable.length > 0 && deletable.every(function (u) { return !!state.selectedMap[u.id]; });
			var someChecked = !allChecked && deletable.some(function (u) { return !!state.selectedMap[u.id]; });

			if (selectPageCb) {
				selectPageCb.checked = allChecked;
				selectPageCb.indeterminate = someChecked;
			}
			var theadCb = document.getElementById('cap-usr-thead-check');
			if (theadCb) {
				theadCb.checked = allChecked;
				theadCb.indeterminate = someChecked;
			}
		}

		function findUserOnPage(uid) {
			var items = (state.result && state.result.items) || [];
			var num = parseInt(uid, 10);
			for (var i = 0; i < items.length; i++) {
				if (parseInt(items[i].id, 10) === num) return items[i];
			}
			return null;
		}

		function renderUsersTable() {
			updateExportHref();
			var res = state.result || { items: [], total: 0, page: 1, per_page: state.perPage, total_pages: 1 };
			var items = Array.isArray(res.items) ? res.items : [];
			var total = parseInt(res.total, 10) || 0;
			var page = parseInt(res.page, 10) || 1;
			var perPage = parseInt(res.per_page, 10) || state.perPage;
			var totalPages = parseInt(res.total_pages, 10) || 1;

			if (countPill) {
				countPill.textContent = total === 1 ? '1 usuario' : (total.toLocaleString('es-EC') + ' usuarios');
			}

			if (!items.length) {
				tableHost.innerHTML = '' +
					'<div class="cap-cat-empty">' +
						'<span class="dashicons dashicons-admin-users"></span>' +
						'<h4>No se encontraron usuarios</h4>' +
						'<p>Prueba limpiando los filtros o cambiando el término de búsqueda.</p>' +
					'</div>';
			} else {
				var rows = items.map(function (u) {
					var sel = !!state.selectedMap[u.id];
					var avatar = u.avatar_url
						? '<img src="' + escapeHtml(u.avatar_url) + '" alt="' + escapeHtml(u.name) + '" loading="lazy">'
						: escapeHtml((u.name || 'U').substring(0, 1).toUpperCase());

					var checkCell = u.can_delete
						? '<input type="checkbox" class="cap-cat-check cap-usr-row-check" data-usr-check="' + escapeHtml(u.id) + '"' + (sel ? ' checked' : '') + ' aria-label="Seleccionar usuario">'
						: '<span class="cap-usr-protected" title="' + (u.is_self ? 'Tu cuenta actual (protegida)' : 'Administrador (protegido)') + '"><span class="dashicons dashicons-shield-alt"></span></span>';

					return '' +
						'<tr class="' + (sel ? 'is-selected' : '') + '">' +
							'<td class="cap-cat-check-col">' + checkCell + '</td>' +
							'<td>' +
								'<div class="cap-stu-person">' +
									'<div class="cap-stu-avatar">' + avatar + '</div>' +
									'<div>' +
										'<button type="button" class="cap-stu-name-btn" data-usr-detail="' + escapeHtml(u.id) + '">' + escapeHtml(u.name) + '</button>' +
										'<span class="cap-stu-email">@' + escapeHtml(u.username) + ' · #' + escapeHtml(u.id) + '</span>' +
									'</div>' +
								'</div>' +
							'</td>' +
							'<td class="cap-cat-duration">' + escapeHtml(u.email || '—') + '</td>' +
							'<td><span class="cap-usr-role-pill ' + escapeHtml(u.role_badge) + '">' + escapeHtml(u.role_label) + '</span></td>' +
							'<td class="cap-cat-stat-cell"><span class="cap-cat-num-badge ' + (u.courses_count > 0 ? 'is-indigo' : 'is-cyan') + '">' + escapeHtml(u.courses_count) + '</span></td>' +
							'<td class="cap-cat-duration">' + escapeHtml(u.registered_at) + '</td>' +
							'<td>' +
								'<div class="cap-cat-actions">' +
									'<button type="button" class="cap-cat-act-btn is-view" data-usr-detail="' + escapeHtml(u.id) + '" title="Ver perfil y cursos del usuario">' +
										'<span class="dashicons dashicons-visibility"></span>' +
									'</button>' +
									(u.can_delete
										? '<button type="button" class="cap-cat-act-btn is-del" data-usr-delete="' + escapeHtml(u.id) + '" title="Eliminar usuario"><span class="dashicons dashicons-trash"></span></button>'
										: '') +
								'</div>' +
							'</td>' +
						'</tr>';
				}).join('');

				tableHost.innerHTML = '' +
					'<div class="cap-cat-table-wrap">' +
						'<table class="cap-cat-table">' +
							'<thead><tr>' +
								'<th class="cap-cat-check-col"><input type="checkbox" id="cap-usr-thead-check" class="cap-cat-check" aria-label="Seleccionar todos"></th>' +
								'<th>Usuario</th>' +
								'<th>Correo electrónico</th>' +
								'<th>Rol</th>' +
								'<th>Cursos</th>' +
								'<th>Fecha registro</th>' +
								'<th>Acciones</th>' +
							'</tr></thead>' +
							'<tbody>' + rows + '</tbody>' +
						'</table>' +
					'</div>';
			}

			if (footerInfo) {
				if (total === 0) {
					footerInfo.textContent = 'Sin resultados para los filtros actuales.';
				} else {
					var start = (page - 1) * perPage + 1;
					var end = Math.min(total, start + items.length - 1);
					footerInfo.textContent = 'Mostrando ' + start.toLocaleString('es-EC') + '–' + end.toLocaleString('es-EC') + ' de ' + total.toLocaleString('es-EC') + ' usuarios';
				}
			}

			if (paginationHost) {
				if (totalPages <= 1) {
					paginationHost.innerHTML = '';
				} else {
					var pHtml = '<button type="button" class="cap-cat-page-btn" data-usr-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>Anterior</button>';
					var maxBtns = 5;
					var sP = Math.max(1, page - 2);
					var eP = Math.min(totalPages, sP + maxBtns - 1);
					if (eP - sP + 1 < maxBtns) sP = Math.max(1, eP - maxBtns + 1);
					for (var i = sP; i <= eP; i++) {
						pHtml += '<button type="button" class="cap-cat-page-btn' + (i === page ? ' is-active' : '') + '" data-usr-page="' + i + '">' + i + '</button>';
					}
					pHtml += '<button type="button" class="cap-cat-page-btn" data-usr-page="' + (page + 1) + '"' + (page >= totalPages ? ' disabled' : '') + '>Siguiente</button>';
					paginationHost.innerHTML = pHtml;
				}
			}

			syncSelectionUI();
		}

		function fetchUsers(showSuccess) {
			if (!window.capIaAdmin) return;
			if (refreshBtn) {
				refreshBtn.disabled = true;
				refreshBtn.classList.add('is-spinning');
			}
			tableHost.style.opacity = '0.55';

			var fd = new FormData();
			fd.append('action', 'cap_ia_list_users');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('search', state.search.trim());
			fd.append('role', state.role);
			fd.append('enrollment', state.enrollment);
			fd.append('sort', state.sort);
			fd.append('page', String(state.page));
			fd.append('per_page', String(state.perPage));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						showToast('error', escapeHtml((json && json.data && json.data.message) || 'No se pudieron cargar los usuarios.'));
						return;
					}
					state.result = json.data;
					if (json.data.kpis) updateKpis(json.data.kpis);
					renderUsersTable();
					if (showSuccess) showToast('success', '<strong>✓ Listado de usuarios actualizado.</strong>');
				})
				.catch(function () {
					showToast('error', 'Error de red al consultar los usuarios.');
				})
				.finally(function () {
					tableHost.style.opacity = '1';
					if (refreshBtn) {
						refreshBtn.disabled = false;
						refreshBtn.classList.remove('is-spinning');
					}
				});
		}

		function openUserDetailModal(userId) {
			if (!detailModal || !detailBody || !window.capIaAdmin) return;

			detailBody.innerHTML = '' +
				'<div class="cap-stu-modal-hero">' +
					'<div class="cap-stu-avatar is-lg"><span class="dashicons dashicons-admin-users"></span></div>' +
					'<div><h3 id="cap-usr-detail-title">Cargando usuario...</h3><div class="cap-stu-modal-hero-meta">Consultando información y cursos en LearnPress</div></div>' +
				'</div>' +
				'<div class="cap-cat-modal-content"><div class="cap-stu-loading">Cargando perfil...</div></div>';

			detailModal.hidden = false;
			detailModal.setAttribute('aria-hidden', 'false');

			var fd = new FormData();
			fd.append('action', 'cap_ia_get_student_detail');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('user_id', String(userId));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data || !json.data.student) {
						detailBody.querySelector('.cap-cat-modal-content').innerHTML =
							'<div class="cap-cb-alert is-error">No se pudo cargar el perfil del usuario.</div>';
						return;
					}
					var s = json.data.student;
					var courses = Array.isArray(json.data.courses) ? json.data.courses : [];
					var avatar = s.avatar_url
						? '<img src="' + escapeHtml(s.avatar_url) + '" alt="' + escapeHtml(s.name) + '">'
						: escapeHtml(s.initials || 'U');

					var rowsHtml = courses.length
						? courses.map(function (c) {
							var doneClass = c.progress_pct >= 100 ? ' is-done' : '';
							return '<tr>' +
								'<td><strong>' + escapeHtml(c.course_title) + '</strong><span class="cap-cat-stat-sub">Inscrito: ' + escapeHtml(c.enrolled_at) + '</span></td>' +
								'<td><div class="cap-stu-prog-wrap"><div class="cap-stu-prog-head"><span class="cap-stu-prog-pct">' + escapeHtml(c.progress_pct) + '%</span></div><div class="cap-stu-prog-track"><div class="cap-stu-prog-fill' + doneClass + '" style="width:' + escapeHtml(c.progress_pct) + '%;"></div></div></div></td>' +
								'<td><span class="cap-stu-badge ' + escapeHtml(c.status_badge) + '">' + escapeHtml(c.status_label) + '</span></td>' +
							'</tr>';
						}).join('')
						: '<tr><td colspan="3" class="cap-cb-muted" style="text-align:center;padding:18px;">Este usuario no tiene cursos inscritos en LearnPress.</td></tr>';

					detailBody.innerHTML = '' +
						'<div class="cap-stu-modal-hero">' +
							'<div class="cap-stu-avatar is-lg">' + avatar + '</div>' +
							'<div>' +
								'<h3 id="cap-usr-detail-title">' + escapeHtml(s.name) + '</h3>' +
								'<div class="cap-stu-modal-hero-meta">' + escapeHtml(s.email) + ' · @' + escapeHtml(s.username) + ' · Registro: ' + escapeHtml(s.registered_at) + '</div>' +
							'</div>' +
						'</div>' +
						'<div class="cap-cat-modal-content">' +
							'<div class="cap-cat-modal-stats">' +
								'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-book-alt"></span>' + escapeHtml(s.total_courses) + ' ' + (s.total_courses === 1 ? 'curso' : 'cursos') + '</span>' +
								'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-awards"></span>' + escapeHtml(s.completed) + ' completados</span>' +
								'<span class="cap-cat-modal-stat"><span class="dashicons dashicons-chart-line"></span>' + escapeHtml(s.avg_progress) + '% progreso promedio</span>' +
							'</div>' +
							'<div class="cap-stu-modal-list">' +
								'<table class="cap-cat-table"><thead><tr><th>Curso</th><th>Progreso</th><th>Estado</th></tr></thead><tbody>' + rowsHtml + '</tbody></table>' +
							'</div>' +
							'<div class="cap-cat-modal-actions">' +
								'<button type="button" class="cap-cb-btn cap-cb-btn-primary cap-cb-btn-sm" data-close-usr-modal="detail">Cerrar</button>' +
							'</div>' +
						'</div>';
				})
				.catch(function () {
					var cHost = detailBody.querySelector('.cap-cat-modal-content');
					if (cHost) cHost.innerHTML = '<div class="cap-cb-alert is-error">Error de red al cargar el usuario.</div>';
				});
		}

		function openDeleteModal(usersList) {
			if (!delModal || !delList || !usersList.length) return;
			var deletable = usersList.filter(function (u) { return u && u.can_delete; });
			if (!deletable.length) return;

			state.pendingDeleteUsers = deletable;
			var withCourses = deletable.filter(function (u) { return (parseInt(u.courses_count, 10) || 0) > 0; }).length;

			if (delSubtitle) {
				delSubtitle.textContent = deletable.length === 1
					? 'Estás a punto de eliminar permanentemente 1 usuario'
					: ('Estás a punto de eliminar permanentemente ' + deletable.length + ' usuarios');
			}

			if (delWarning) {
				if (withCourses > 0) {
					delWarning.hidden = false;
					delWarning.innerHTML = '<strong>Atención:</strong> <strong>' + escapeHtml(withCourses) + '</strong> de los usuarios seleccionados tienen cursos inscritos en LearnPress.';
				} else {
					delWarning.hidden = true;
				}
			}

			delList.innerHTML = deletable.map(function (u) {
				return '<li>' +
					'<span><strong>' + escapeHtml(u.name) + '</strong> <small class="cap-cb-muted">(' + escapeHtml(u.email) + ')</small></span>' +
					'<span class="cap-usr-role-pill ' + escapeHtml(u.role_badge) + '">' + escapeHtml(u.role_label) + '</span>' +
				'</li>';
			}).join('');

			if (delConfirmBtn) {
				delConfirmBtn.disabled = false;
				delConfirmBtn.innerHTML = '<span class="dashicons dashicons-trash"></span><span>Eliminar (' + deletable.length + ')</span>';
			}

			delModal.hidden = false;
			delModal.setAttribute('aria-hidden', 'false');
		}

		function closeModal(which) {
			var target = which === 'delete' ? delModal : detailModal;
			if (!target) return;
			target.hidden = true;
			target.setAttribute('aria-hidden', 'true');
			if (which === 'delete') state.pendingDeleteUsers = [];
		}

		function executeDeleteUsers() {
			if (!state.pendingDeleteUsers.length || !window.capIaAdmin) return;
			var ids = state.pendingDeleteUsers.map(function (u) { return u.id; });
			if (delConfirmBtn) {
				delConfirmBtn.disabled = true;
				delConfirmBtn.textContent = 'Eliminando...';
			}

			var fd = new FormData();
			fd.append('action', 'cap_ia_delete_users');
			fd.append('nonce', window.capIaAdmin.nonce);
			fd.append('user_ids', ids.join(','));

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data) {
						showToast('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudieron eliminar los usuarios.'));
						return;
					}
					(json.data.deleted_ids || []).forEach(function (did) {
						delete state.selectedMap[did];
					});
					closeModal('delete');
					showToast('success', '<strong>✓ ' + escapeHtml(json.data.message) + '</strong>');
					fetchUsers(false);
				})
				.catch(function () {
					showToast('error', '<strong>Error de red:</strong> No se pudo completar la eliminación.');
				})
				.finally(function () {
					if (delConfirmBtn) delConfirmBtn.disabled = false;
				});
		}

		// Listeners
		if (searchInput) {
			searchInput.addEventListener('input', function () {
				state.search = searchInput.value;
				state.page = 1;
				if (state.debounceTimer) clearTimeout(state.debounceTimer);
				state.debounceTimer = setTimeout(function () { fetchUsers(false); }, 280);
			});
		}
		if (roleSelect) {
			roleSelect.addEventListener('change', function () {
				state.role = roleSelect.value;
				state.page = 1;
				fetchUsers(false);
			});
		}
		if (enrollSelect) {
			enrollSelect.addEventListener('change', function () {
				state.enrollment = enrollSelect.value;
				state.page = 1;
				fetchUsers(false);
			});
		}
		if (perPageSelect) {
			perPageSelect.addEventListener('change', function () {
				state.perPage = parseInt(perPageSelect.value, 10) || 15;
				state.page = 1;
				fetchUsers(false);
			});
		}
		if (sortSelect) {
			sortSelect.addEventListener('change', function () {
				state.sort = sortSelect.value;
				state.page = 1;
				fetchUsers(false);
			});
		}
		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				state.search = '';
				state.role = 'all';
				state.enrollment = 'all';
				state.sort = 'recent';
				state.page = 1;
				if (searchInput) searchInput.value = '';
				if (roleSelect) roleSelect.value = 'all';
				if (enrollSelect) enrollSelect.value = 'all';
				if (sortSelect) sortSelect.value = 'recent';
				fetchUsers(false);
			});
		}
		if (refreshBtn) {
			refreshBtn.addEventListener('click', function () { fetchUsers(true); });
		}
		if (selectPageCb) {
			selectPageCb.addEventListener('change', function () {
				var checked = selectPageCb.checked;
				var items = (state.result && state.result.items) || [];
				items.forEach(function (u) {
					if (!u.can_delete) return;
					if (checked) state.selectedMap[u.id] = u;
					else delete state.selectedMap[u.id];
				});
				renderUsersTable();
			});
		}
		if (bulkClearBtn) {
			bulkClearBtn.addEventListener('click', function () {
				state.selectedMap = {};
				renderUsersTable();
			});
		}
		if (bulkDeleteBtn) {
			bulkDeleteBtn.addEventListener('click', function () {
				var list = Object.keys(state.selectedMap).map(function (k) { return state.selectedMap[k]; });
				if (list.length) openDeleteModal(list);
			});
		}
		if (delConfirmBtn) {
			delConfirmBtn.addEventListener('click', executeDeleteUsers);
		}
		if (paginationHost) {
			paginationHost.addEventListener('click', function (e) {
				var btn = e.target.closest('button[data-usr-page]');
				if (!btn || btn.disabled) return;
				state.page = parseInt(btn.getAttribute('data-usr-page'), 10) || 1;
				fetchUsers(false);
				root.scrollIntoView({ behavior: 'smooth', block: 'start' });
			});
		}

		tableHost.addEventListener('click', function (e) {
			var detailBtn = e.target.closest('[data-usr-detail]');
			if (detailBtn) {
				openUserDetailModal(detailBtn.getAttribute('data-usr-detail'));
				return;
			}
			var delBtn = e.target.closest('[data-usr-delete]');
			if (delBtn) {
				var u = findUserOnPage(delBtn.getAttribute('data-usr-delete'));
				if (u) openDeleteModal([u]);
			}
		});

		tableHost.addEventListener('change', function (e) {
			if (!e.target) return;
			if (e.target.id === 'cap-usr-thead-check') {
				var checkedAll = e.target.checked;
				var items = (state.result && state.result.items) || [];
				items.forEach(function (u) {
					if (!u.can_delete) return;
					if (checkedAll) state.selectedMap[u.id] = u;
					else delete state.selectedMap[u.id];
				});
				renderUsersTable();
				return;
			}
			if (e.target.classList && e.target.classList.contains('cap-usr-row-check')) {
				var uid = parseInt(e.target.getAttribute('data-usr-check'), 10);
				var uObj = findUserOnPage(uid);
				if (e.target.checked && uObj) state.selectedMap[uid] = uObj;
				else delete state.selectedMap[uid];
				var tr = e.target.closest('tr');
				if (tr) tr.classList.toggle('is-selected', e.target.checked);
				syncSelectionUI();
			}
		});

		[detailModal, delModal].forEach(function (m) {
			if (!m) return;
			m.addEventListener('click', function (e) {
				var closeEl = e.target.closest('[data-close-usr-modal]');
				if (closeEl) closeModal(closeEl.getAttribute('data-close-usr-modal'));
			});
		});

		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				if (detailModal && !detailModal.hidden) closeModal('detail');
				if (delModal && !delModal.hidden) closeModal('delete');
			}
		});

		renderUsersTable();
	}
})();
