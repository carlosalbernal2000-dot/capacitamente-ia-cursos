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
			timerId: null,
			startTs: null,
			metrics: {
				ai_generation_ms: 0,
				total_tokens: 0,
				regenerations: 0,
				model: ''
			}
		};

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
			if (timerBadge) timerBadge.hidden = false;
			if (timerText) timerText.textContent = '00:00';
			state.timerId = setInterval(function () {
				var secs = Math.floor((Date.now() - state.startTs) / 1000);
				if (timerText) timerText.textContent = formatTime(secs);
			}, 1000);
		}

		function stopTimer() {
			if (state.timerId) {
				clearInterval(state.timerId);
				state.timerId = null;
			}
		}

		function getElapsedSeconds() {
			if (!state.startTs) return 0;
			return Math.max(1, Math.floor((Date.now() - state.startTs) / 1000));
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
				notas_extra: document.getElementById('cap-notas').value.trim()
			};

			startTimer();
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

		function renderGeneralBlock() {
			var g = state.proposal.general;
			var st = g._status || 'pending';
			generalContainer.className = 'cap-cb-card cap-cb-review-card is-' + st;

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
				'<div class="cap-cb-field">' +
					'<label>Nombre del curso</label>' +
					'<input type="text" data-gfield="nombre" value="' + escapeHtml(g.nombre || '') + '">' +
				'</div>' +
				'<div class="cap-cb-field">' +
					'<label>Descripción del curso</label>' +
					'<textarea rows="3" data-gfield="descripcion">' + escapeHtml(g.descripcion || '') + '</textarea>' +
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
					return '<div class="cap-cb-subitem">' +
						'<div class="cap-cb-subitem-title">' +
							'<span>Lección ' + (uIdx + 1) + '.' + (lIdx + 1) + '</span>' +
							'<span>Duración (min): <input type="number" min="5" max="240" style="width:72px;padding:4px 8px;" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="duracion_min" value="' + escapeHtml(lec.duracion_min || 25) + '"></span>' +
						'</div>' +
						'<div class="cap-cb-field">' +
							'<label>Título de la lección</label>' +
							'<input type="text" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="titulo" value="' + escapeHtml(lec.titulo || '') + '">' +
						'</div>' +
						'<div class="cap-cb-field">' +
							'<label>Contenido educativo</label>' +
							'<textarea rows="4" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="contenido">' + escapeHtml(lec.contenido || '') + '</textarea>' +
						'</div>' +
						'<div class="cap-cb-field" style="margin-bottom:0;">' +
							'<label>Actividad práctica</label>' +
							'<textarea rows="2" data-u="' + uIdx + '" data-l="' + lIdx + '" data-lfield="actividad">' + escapeHtml(lec.actividad || '') + '</textarea>' +
						'</div>' +
					'</div>';
				}).join('');

				var quizHtml = '';
				if (unit.evaluacion && Array.isArray(unit.evaluacion.preguntas) && unit.evaluacion.preguntas.length > 0) {
					var questionsHtml = unit.evaluacion.preguntas.map(function (q, qIdx) {
						var optsHtml = (q.opciones || ['', '', '', '']).map(function (opt, oIdx) {
							var checked = (parseInt(q.indice_correcta, 10) === oIdx) ? ' checked' : '';
							return '<label class="cap-cb-option-row">' +
								'<input type="radio" name="cap_q_' + uIdx + '_' + qIdx + '" value="' + oIdx + '" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qcorrect="1"' + checked + '>' +
								'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-o="' + oIdx + '" value="' + escapeHtml(opt) + '">' +
							'</label>';
						}).join('');

						return '<div class="cap-cb-question-card">' +
							'<div class="cap-cb-field">' +
								'<label>Pregunta ' + (qIdx + 1) + ' (marca el círculo de la respuesta correcta)</label>' +
								'<input type="text" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qfield="enunciado" value="' + escapeHtml(q.enunciado || '') + '">' +
							'</div>' +
							'<div class="cap-cb-options-grid">' + optsHtml + '</div>' +
							'<div class="cap-cb-field" style="margin-bottom:0;">' +
								'<label>Retroalimentación pedagógica (LearnPress)</label>' +
								'<textarea rows="2" data-u="' + uIdx + '" data-q="' + qIdx + '" data-qfield="retroalimentacion">' + escapeHtml(q.retroalimentacion || '') + '</textarea>' +
							'</div>' +
						'</div>';
					}).join('');

					quizHtml = '<div class="cap-cb-quiz-box">' +
						'<div class="cap-cb-subitem-title"><span>Evaluación de la Unidad (Cuestionario LearnPress)</span></div>' +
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

			if (el.dataset.gfield) {
				g[el.dataset.gfield] = el.value;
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
			});
		}

		if (btnSaveDraft) {
			btnSaveDraft.addEventListener('click', function () {
				if (!state.proposal) return;
				hideFeedback();

				if (state.proposal.general._status !== 'approved') {
					showFeedback('warning', 'Debes <strong>aprobar la Información General</strong> (o pulsar <em>Aprobar todo</em>) antes de guardar el borrador en LearnPress.');
					return;
				}

				var approvedUnits = (state.proposal.unidades || []).filter(function (u) {
					return u._status === 'approved';
				});

				if (approvedUnits.length === 0) {
					showFeedback('warning', 'Debes <strong>aprobar al menos una unidad</strong> antes de guardar el borrador en LearnPress.');
					return;
				}

				var rejectedUnits = (state.proposal.unidades || []).filter(function (u) {
					return u._status === 'rejected';
				}).length;

				btnSaveDraft.disabled = true;
				var origHtml = btnSaveDraft.innerHTML;
				btnSaveDraft.textContent = 'Guardando borrador en LearnPress...';

				var payload = {
					general: state.proposal.general,
					unidades: approvedUnits,
					params: state.params,
					metrics: {
						total_seconds: getElapsedSeconds(),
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
							var errMsg = (json && json.data && json.data.message) ? json.data.message : 'No se pudo guardar el borrador.';
							showFeedback('error', '<strong>Error al guardar:</strong> ' + escapeHtml(errMsg));
							return;
						}

						stopTimer();
						var d = json.data;
						savedCard.hidden = false;
						savedCard.innerHTML =
							'<div class="cap-cb-card-head" style="border-bottom-color:#bbf7d0;">' +
								'<h3 style="color:#065f46;">✓ Borrador creado correctamente en LearnPress</h3>' +
								'<span class="cap-cb-count-pill is-approved">Estado: Borrador (sin publicar)</span>' +
							'</div>' +
							'<p style="margin:0 0 12px;font-size:14px;color:#065f46;"><strong>' + escapeHtml(d.course_title) + '</strong> (ID #' + escapeHtml(d.course_id) + ')</p>' +
							'<p style="margin:0 0 16px;font-size:13.5px;color:#374151;">' + escapeHtml(d.message) + ' · Tiempo total registrado: <strong>' + formatTime(getElapsedSeconds()) + '</strong>.</p>' +
							'<div style="display:flex;flex-wrap:wrap;gap:10px;">' +
								'<a href="' + escapeHtml(d.course_builder_url) + '" class="cap-cb-btn cap-cb-btn-primary" target="_blank" rel="noopener">Abrir en Course Builder</a>' +
								'<a href="' + escapeHtml(d.wp_edit_url) + '" class="cap-cb-btn cap-cb-btn-outline" target="_blank" rel="noopener">Editar en WordPress</a>' +
							'</div>';
						savedCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
					})
					.catch(function (err) {
						showFeedback('error', '<strong>Error de red al guardar:</strong> ' + escapeHtml(err && err.message ? err.message : 'desconocido'));
					})
					.finally(function () {
						btnSaveDraft.disabled = false;
						btnSaveDraft.innerHTML = origHtml;
					});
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
			if (timerBadge) timerBadge.hidden = false;
			if (timerText) timerText.textContent = '00:00';
			state.timerId = setInterval(function () {
				if (timerText) timerText.textContent = formatTime(Math.floor((Date.now() - state.startTs) / 1000));
			}, 1000);
		}
		function stopTimer() {
			if (state.timerId) { clearInterval(state.timerId); state.timerId = null; }
		}
		function getElapsedSeconds() {
			return state.startTs ? Math.max(1, Math.floor((Date.now() - state.startTs) / 1000)) : 0;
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
					state.metrics.ai_generation_ms = d.elapsed_ms || 0;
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
			if (state.decision === 'approved') {
				decisionPill.className = 'cap-cb-count-pill is-approved';
				decisionPill.textContent = 'Propuesta aprobada';
				btnApply.disabled = false;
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
			if (!state.propuesta) return;
			var el = e.target;
			var p = state.propuesta;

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
				if (state.decision !== 'approved' || !state.propuesta) {
					showFeedback('warning', 'Debes aprobar la propuesta antes de aplicarla en LearnPress.');
					return;
				}
				hideFeedback();
				btnApply.disabled = true;
				var origHtml = btnApply.innerHTML;
				btnApply.textContent = 'Aplicando en LearnPress...';

				var payload = {
					course_id: parseInt(courseSelect.value, 10) || 0,
					target_type: state.targetType,
					item_id: state.itemId,
					propuesta: state.propuesta,
					metrics: {
						total_seconds: getElapsedSeconds(),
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
							btnApply.disabled = false;
							return;
						}
						stopTimer();
						var d = json.data;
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
						btnApply.disabled = false;
					})
					.finally(function () {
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
			if (timerBadge) timerBadge.hidden = false;
			if (timerText) timerText.textContent = '00:00';
			state.timerId = setInterval(function () {
				if (timerText) timerText.textContent = formatTime(Math.floor((Date.now() - state.startTs) / 1000));
			}, 1000);
		}
		function stopTimer() {
			if (state.timerId) { clearInterval(state.timerId); state.timerId = null; }
		}
		function getElapsedSeconds() {
			return state.startTs ? Math.max(1, Math.floor((Date.now() - state.startTs) / 1000)) : 0;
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
			var approved = (state.decision === 'approved');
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
			hideFeedback();
			savedCard.hidden = true;

			var cid = parseInt(courseSelect.value, 10) || 0;
			if (!cid) {
				showFeedback('warning', 'Selecciona primero un curso de LearnPress.');
				return;
			}

			if (!isRegen) {
				startTimer();
				state.metrics = { ai_generation_ms: 0, total_tokens: 0, regenerations: 0 };
			}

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

			fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (json) {
					if (!json || !json.success || !json.data || !json.data.resource) {
						showFeedback('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudo generar el recurso.'));
						if (!isRegen) stopTimer();
						return;
					}
					var d = json.data;
					state.courseId = d.course_id;
					state.courseTitle = d.course_title;
					state.lessonId = d.lesson_id;
					state.resourceType = d.resource_type;
					state.decision = 'pending';
					state.metrics.ai_generation_ms = d.elapsed_ms || 0;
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

		if (btnDownloadTxt) {
			btnDownloadTxt.addEventListener('click', function () {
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
			});
		}

		if (btnPrintPdf) {
			btnPrintPdf.addEventListener('click', function () {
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
				setTimeout(function () { w.print(); }, 250);
			});
		}

		if (btnAttach) {
			btnAttach.addEventListener('click', function () {
				if (state.decision !== 'approved') return;
				hideFeedback();
				btnAttach.disabled = true;
				var origHtml = btnAttach.innerHTML;
				btnAttach.textContent = 'Guardando y adjuntando...';

				var fd = new FormData();
				fd.append('action', 'cap_ia_attach_resource');
				fd.append('nonce', window.capIaAdmin.nonce);
				fd.append('course_id', String(state.courseId));
				fd.append('lesson_id', String(state.lessonId));
				fd.append('resource_type', state.resourceType);
				fd.append('titulo', editTitle.value.trim());
				fd.append('contenido', editContent.value);
				fd.append('total_seconds', String(getElapsedSeconds()));
				fd.append('ai_generation_ms', String(state.metrics.ai_generation_ms));
				fd.append('total_tokens', String(state.metrics.total_tokens));
				fd.append('regenerations', String(state.metrics.regenerations));

				fetch(window.capIaAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (!json || !json.success || !json.data) {
							showFeedback('error', '<strong>Error:</strong> ' + escapeHtml((json && json.data && json.data.message) || 'No se pudo adjuntar.'));
							btnAttach.disabled = false;
							return;
						}
						stopTimer();
						var d = json.data;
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
						btnAttach.innerHTML = origHtml;
					});
			});
		}
	}
})();
