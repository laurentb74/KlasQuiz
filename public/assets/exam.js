/**
 * Moteur élève mobile-first pour exam.php (V2 — 10 formats de questions).
 * - 1 question par écran avec navigation rapide & sauvegarde locale (localStorage).
 * - Suivi des sorties d'écran (visibilitychange / blur / focus / pagehide) via sendBeacon.
 * - Heartbeat temps réel vers /api/heartbeat.php toutes les 6 s et sur navigation.
 * - Widgets tactiles : QCM, Vrai/Faux, Numérique, Classement (boutons + drag),
 *   Association, Texte à trous inline, Question ouverte + compteur, Zone cliquable.
 * - Affichage sécurisé du feedback post-soumission (hidden / score_only / detailed).
 */
(function () {
  'use strict';

  var configEl = document.getElementById('exam-config');
  if (!configEl) {
    return;
  }

  var config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch (err) {
    return;
  }

  var questionIds = Array.isArray(config.questionIds) ? config.questionIds : [];
  if (!questionIds.length) {
    return;
  }

  var studentKey = String(config.studentKey || '');
  var studentFirstName = String(config.studentFirstName || '').trim();
  var sessionCode = String(config.sessionCode || '');
  var sessionTitle = String(config.sessionTitle || '').trim();
  var penaltyMode = String(config.penaltyMode || 'question_zero');
  var graceMs = Number(config.graceMs || 1000);
  var logUrl = String(config.logUrl || '/api/log_event.php');
  var heartbeatUrl = String(config.heartbeatUrl || '/api/heartbeat.php');
  var submitUrl = String(config.submitUrl || '/api/submit_exam.php');
  var draftStorageKey = 'eval_draft_' + sessionCode + '_' + studentKey;

  var currentIndex = 0;
  var isSubmitting = false;
  var isExamFinished = false;
  var isCurrentlyAway = false;
  var awayStartedAtMs = 0;
  var awayQuestionId = questionIds[0];
  var flaggedQuestionMap = {};
  var allowedFocusMap = {};

  if (Array.isArray(config.allowedFocusLossQuestionIds)) {
    config.allowedFocusLossQuestionIds.forEach(function (qid) {
      allowedFocusMap[String(qid)] = true;
    });
  }

  if (Array.isArray(config.initialFlaggedQuestionIds)) {
    config.initialFlaggedQuestionIds.forEach(function (qid) {
      if (!allowedFocusMap[String(qid)]) {
        flaggedQuestionMap[String(qid)] = true;
      }
    });
  }

  var cards = Array.prototype.slice.call(document.querySelectorAll('.question-card'));
  var dots = Array.prototype.slice.call(document.querySelectorAll('.q-dot'));
  var progressFill = document.getElementById('progress-fill');
  var progressText = document.getElementById('progress-text');
  var prevBtn = document.getElementById('btn-prev');
  var nextBtn = document.getElementById('btn-next');
  var submitBtn = document.getElementById('btn-submit');
  var alertBanner = document.getElementById('cheat-alert-banner');
  var submitErrorEl = document.getElementById('submit-error');
  var quizScreen = document.getElementById('quiz-screen');
  var confirmationScreen = document.getElementById('confirmation-screen');
  var confirmHeroCard = document.getElementById('confirm-hero-card');
  var confirmHeroIcon = document.getElementById('confirm-hero-icon');
  var confirmHeroTitle = document.getElementById('confirm-hero-title');
  var confirmHeroSubtitle = document.getElementById('confirm-hero-subtitle');
  var confirmNextBox = document.getElementById('confirm-next-box');
  var confirmationTimeEl = document.getElementById('confirmation-time');
  var confirmationReasonEl = document.getElementById('confirmation-reason');
  var feedbackContainer = document.getElementById('feedback-container');
  var submitConfirmModal = document.getElementById('submit-confirm-modal');
  var submitModalTitle = document.getElementById('submit-modal-title');
  var submitModalBody = document.getElementById('submit-modal-body');
  var submitModalFooter = document.getElementById('submit-modal-footer');
  var submitModalClose = document.getElementById('submit-modal-close');
  var globalTimerBadge = document.getElementById('global-timer-badge');
  var imageLightbox = document.getElementById('image-lightbox');
  var imageLightboxImg = document.getElementById('image-lightbox-img');
  var imageLightboxClose = document.getElementById('image-lightbox-close');
  var lastFocusedBeforeLightbox = null;
  var lastDraftPersistMs = 0;

  function cssEsc(val) {
    var s = String(val);
    if (window.CSS && typeof window.CSS.escape === 'function') {
      return window.CSS.escape(s);
    }
    return s.replace(/["\\]/g, '\\$&');
  }

  function parseJsonResponse(resp) {
    return resp.text().then(function (txt) {
      var data = null;
      if (txt) {
        try {
          data = JSON.parse(txt);
        } catch (e) {
          data = null;
        }
      }
      return { ok: resp.ok, status: resp.status, data: data };
    });
  }

  function trapTabFocus(container, evt) {
    if (!container || evt.key !== 'Tab') {
      return;
    }
    var focusables = Array.prototype.slice.call(
      container.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')
    ).filter(function (node) {
      return node.offsetParent !== null;
    });
    if (!focusables.length) {
      evt.preventDefault();
      return;
    }
    var first = focusables[0];
    var last = focusables[focusables.length - 1];
    if (evt.shiftKey && document.activeElement === first) {
      evt.preventDefault();
      last.focus();
    } else if (!evt.shiftKey && document.activeElement === last) {
      evt.preventDefault();
      first.focus();
    } else if (!container.contains(document.activeElement)) {
      evt.preventDefault();
      first.focus();
    }
  }

  var extraTimePct = Number(config.extraTimePct || 0);
  var baseGlobalTimeLimitSec = Number(config.baseGlobalTimeLimitSec || config.globalTimeLimitSec || 0);
  var globalTimeLimitSec = Number(config.globalTimeLimitSec || 0);
  var serverClockOffsetMs = Date.now() - Number(config.serverNowMs || Date.now());
  var startedAtServerMs = Number(config.startedAtMs || Date.now());
  var startedAtClientMs = startedAtServerMs + serverClockOffsetMs;
  var globalDeadlineMs = globalTimeLimitSec > 0 ? startedAtClientMs + globalTimeLimitSec * 1000 : 0;
  var baseQuestionTimeLimits = (config.baseQuestionTimeLimits && typeof config.baseQuestionTimeLimits === 'object')
    ? config.baseQuestionTimeLimits
    : Object.assign({}, config.questionTimeLimits || {});
  var questionTimeLimits = (config.questionTimeLimits && typeof config.questionTimeLimits === 'object')
    ? config.questionTimeLimits
    : {};
  var extraTimeBadge = document.getElementById('extra-time-badge');

  function computeEffectiveSec(baseSec, pct) {
    var b = Number(baseSec || 0);
    if (b <= 0) return 0;
    var p = Number(pct || 0);
    if (p <= 0) return b;
    if (p === 33) return b + Math.round(b / 3);
    return b + Math.round(b * (p / 100));
  }

  function showStudentToast(msg) {
    var t = document.createElement('div');
    t.className = 'app-toast';
    t.setAttribute('role', 'status');
    t.setAttribute('aria-live', 'polite');
    t.textContent = msg;
    document.body.appendChild(t);
    window.setTimeout(function () {
      if (t.parentNode) {
        t.parentNode.removeChild(t);
      }
    }, 3800);
  }

  function unlockQuestionCard(qid) {
    var card = getCard(qid);
    if (!card) {
      return;
    }
    card.classList.remove('is-expired');
    card.querySelectorAll('input, textarea, select, button.ordering-btn, button.hotspot-clear-btn').forEach(function (ctrl) {
      ctrl.disabled = false;
    });
    card.querySelectorAll('.ordering-item').forEach(function (item) {
      item.setAttribute('draggable', 'true');
    });
  }

  function applyExtraTimePct(newPct, freshServerNowMs) {
    var targetPct = Math.max(0, Math.min(100, Math.round(Number(newPct || 0))));
    if (targetPct === extraTimePct) {
      return;
    }
    var prevPct = extraTimePct;
    extraTimePct = targetPct;

    if (freshServerNowMs && freshServerNowMs > 0) {
      serverClockOffsetMs = Date.now() - freshServerNowMs;
      startedAtClientMs = startedAtServerMs + serverClockOffsetMs;
    }

    if (baseGlobalTimeLimitSec > 0) {
      globalTimeLimitSec = computeEffectiveSec(baseGlobalTimeLimitSec, extraTimePct);
      globalDeadlineMs = startedAtClientMs + globalTimeLimitSec * 1000;
    }

    questionIds.forEach(function (qid) {
      var key = String(qid);
      var bSec = Number(baseQuestionTimeLimits[key] || 0);
      if (bSec > 0) {
        var oldTotal = Number(questionTimeLimits[key] || computeEffectiveSec(bSec, prevPct));
        var newTotal = computeEffectiveSec(bSec, extraTimePct);
        var deltaMs = (newTotal - oldTotal) * 1000;
        questionTimeLimits[key] = newTotal;
        questionRemainingMs[key] = Math.max(0, (questionRemainingMs[key] || 0) + deltaMs);
        if (expiredQuestions[key] && questionRemainingMs[key] > 0) {
          delete expiredQuestions[key];
          unlockQuestionCard(key);
        }
      }
    });

    if (extraTimeBadge) {
      if (extraTimePct > 0) {
        extraTimeBadge.textContent = extraTimePct === 33 ? '+1/3 temps' : ('+' + extraTimePct + ' % temps');
        extraTimeBadge.classList.remove('hidden');
      } else {
        extraTimeBadge.classList.add('hidden');
      }
    }

    updateDotsState();
    updateTimersUI();
    saveDraft();

    if (extraTimePct > prevPct) {
      showStudentToast(extraTimePct === 33
        ? 'Aménagement 1/3 temps activé : votre temps a été adapté.'
        : 'Temps supplémentaire activé (+' + extraTimePct + ' %).');
    } else if (extraTimePct === 0) {
      showStudentToast('Le temps standard a été rétabli par le formateur.');
    }
  }
  var questionRemainingMs = {};
  var expiredQuestions = {};
  var timerIntervalId = null;
  var heartbeatIntervalId = null;
  var heartbeatDebounceId = null;
  var lastTickMs = Date.now();

  questionIds.forEach(function (qid) {
    var sec = Number(questionTimeLimits[String(qid)] || 0);
    if (sec > 0) {
      questionRemainingMs[String(qid)] = sec * 1000;
    }
  });

  function formatNumberFr(num) {
    var n = Number(num);
    if (!isFinite(n)) {
      return '0';
    }
    var s = (Math.round(n * 100) / 100).toFixed(2).replace('.', ',');
    s = s.replace(/0+$/, '').replace(/,$/, '');
    return s;
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (text !== undefined && text !== null) {
      node.textContent = String(text);
    }
    return node;
  }

  function formatDateFr(isoStr) {
    var raw = String(isoStr || '').trim();
    if (!raw) {
      return '';
    }
    var m = raw.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
    if (m) {
      return m[3] + '/' + m[2] + '/' + m[1] + ' à ' + m[4] + 'h' + m[5];
    }
    var dt = new Date(raw.replace(' ', 'T'));
    if (!isNaN(dt.getTime())) {
      var dd = String(dt.getDate()).padStart(2, '0');
      var mm = String(dt.getMonth() + 1).padStart(2, '0');
      var hh = String(dt.getHours()).padStart(2, '0');
      var mi = String(dt.getMinutes()).padStart(2, '0');
      return dd + '/' + mm + '/' + dt.getFullYear() + ' à ' + hh + 'h' + mi;
    }
    return raw;
  }

  function createSvgIcon(name, size, className) {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    var s = String(size || 15);
    svg.setAttribute('width', s);
    svg.setAttribute('height', s);
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    if (className) {
      svg.setAttribute('class', className);
    }
    if (name === 'check') {
      var p1 = document.createElementNS(ns, 'path');
      p1.setAttribute('d', 'M22 11.08V12a10 10 0 1 1-5.93-9.14');
      var p2 = document.createElementNS(ns, 'path');
      p2.setAttribute('d', 'm9 11 3 3L22 4');
      svg.appendChild(p1);
      svg.appendChild(p2);
    } else if (name === 'clock') {
      var c = document.createElementNS(ns, 'circle');
      c.setAttribute('cx', '12');
      c.setAttribute('cy', '12');
      c.setAttribute('r', '10');
      var pl = document.createElementNS(ns, 'polyline');
      pl.setAttribute('points', '12 6 12 12 16 14');
      svg.appendChild(c);
      svg.appendChild(pl);
    }
    return svg;
  }

  function setTimerBadgeContent(badgeEl, text) {
    while (badgeEl.firstChild) {
      badgeEl.removeChild(badgeEl.firstChild);
    }
    badgeEl.appendChild(createSvgIcon('clock', 13, 'btn-icon'));
    badgeEl.appendChild(document.createTextNode(' ' + text));
  }

  function getActiveQuestionId() {
    return questionIds[currentIndex] || questionIds[0];
  }

  function getCard(qid) {
    return document.querySelector('.question-card[data-question-id="' + qid + '"]');
  }

  // Stockage brouillon local (localStorage avec repli sessionStorage)
  function readStorage(key) {
    try {
      var val = window.localStorage.getItem(key);
      if (val !== null) {
        return val;
      }
    } catch (e) {}
    try {
      return window.sessionStorage.getItem(key);
    } catch (e) {}
    return null;
  }

  function writeStorage(key, val) {
    try {
      window.localStorage.setItem(key, val);
      return;
    } catch (e) {}
    try {
      window.sessionStorage.setItem(key, val);
    } catch (e) {}
  }

  function clearStorage(key) {
    try {
      window.localStorage.removeItem(key);
    } catch (e) {}
    try {
      window.sessionStorage.removeItem(key);
    } catch (e) {}
  }

  // Télémétrie sortie d'écran
  function sendTelemetry(payload) {
    var body = JSON.stringify(payload);
    if (navigator.sendBeacon) {
      try {
        var blob = new Blob([body], { type: 'application/json' });
        if (navigator.sendBeacon(logUrl, blob)) {
          return;
        }
      } catch (e) {}
    }
    try {
      fetch(logUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: body,
        keepalive: true,
        credentials: 'same-origin'
      }).catch(function () {});
    } catch (e) {}
  }

  // Heartbeat temps réel (suivi en direct formateur)
  function sendHeartbeat() {
    if (isExamFinished || isSubmitting || !heartbeatUrl) {
      return;
    }
    var payload = JSON.stringify({
      student_key: studentKey,
      session_code: sessionCode,
      current_question_index: currentIndex,
      answered_count: countAnsweredQuestions()
    });
    try {
      fetch(heartbeatUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: payload,
        keepalive: true,
        credentials: 'same-origin'
      }).then(parseJsonResponse).then(function (res) {
        if (res && res.ok && res.data && res.data.ok && typeof res.data.extra_time_pct === 'number') {
          applyExtraTimePct(res.data.extra_time_pct, Number(res.data.server_now_ms || 0));
        }
      }).catch(function () {});
    } catch (e) {}
  }

  function scheduleHeartbeat() {
    if (heartbeatDebounceId) {
      window.clearTimeout(heartbeatDebounceId);
    }
    heartbeatDebounceId = window.setTimeout(function () {
      heartbeatDebounceId = null;
      sendHeartbeat();
    }, 250);
  }

  function startHeartbeatLoop() {
    sendHeartbeat();
    heartbeatIntervalId = window.setInterval(sendHeartbeat, 6000);
  }

  function renderCheatStatus() {
    if (!alertBanner || penaltyMode === 'none') {
      return;
    }

    var flaggedEntries = [];
    for (var i = 0; i < questionIds.length; i++) {
      var qid = questionIds[i];
      if (flaggedQuestionMap[String(qid)]) {
        flaggedEntries.push({ index: i, num: i + 1 });
      }
    }

    while (alertBanner.firstChild) {
      alertBanner.removeChild(alertBanner.firstChild);
    }

    if (flaggedEntries.length === 0) {
      alertBanner.className = 'cheat-status-bar is-clean';
      var cleanText = document.createElement('span');
      cleanText.className = 'cheat-status-text';
      cleanText.textContent = 'Aucune sortie d\'écran détectée';
      alertBanner.appendChild(cleanText);
      return;
    }

    alertBanner.className = 'cheat-status-bar is-flagged';

    var headerRow = document.createElement('div');
    headerRow.className = 'cheat-status-header';

    var label = document.createElement('span');
    label.className = 'cheat-status-text';
    var numList = flaggedEntries.map(function (item) { return item.num; }).join(', ');
    var prefix = flaggedEntries.length > 1
      ? 'Sortie d\'écran détectée sur les questions : '
      : 'Sortie d\'écran détectée sur la question : ';
    var suffix = penaltyMode === 'question_zero'
      ? (flaggedEntries.length > 1 ? ' (non comptabilisées)' : ' (non comptabilisée)')
      : (flaggedEntries.length > 1 ? ' (signalées au formateur)' : ' (signalée au formateur)');
    label.textContent = prefix + numList + suffix;
    headerRow.appendChild(label);

    var currentQid = questionIds[currentIndex];
    if (currentQid && flaggedQuestionMap[String(currentQid)]) {
      var curPill = document.createElement('span');
      curPill.className = 'cheat-current-pill';
      curPill.textContent = 'Question en cours (n°' + (currentIndex + 1) + ') concernée';
      headerRow.appendChild(curPill);
    }

    alertBanner.appendChild(headerRow);

    var pillsWrap = document.createElement('div');
    pillsWrap.className = 'cheat-status-nums';
    pillsWrap.setAttribute('aria-label', 'Questions concernées par une sortie d\'écran');
    flaggedEntries.forEach(function (entry) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'cheat-num-pill' + (entry.index === currentIndex ? ' is-current' : '');
      btn.textContent = String(entry.num);
      btn.title = 'Aller à la question ' + entry.num;
      btn.addEventListener('click', function () {
        navigateTo(entry.index);
      });
      pillsWrap.appendChild(btn);
    });
    alertBanner.appendChild(pillsWrap);
  }

  function handleLeave(eventType) {
    if (isExamFinished || isSubmitting || isCurrentlyAway) {
      return;
    }
    isCurrentlyAway = true;
    awayStartedAtMs = Date.now();
    awayQuestionId = getActiveQuestionId();

    sendTelemetry({
      student_key: studentKey,
      session_code: sessionCode,
      question_id: awayQuestionId,
      event_type: eventType,
      phase: 'leave',
      client_ts_ms: awayStartedAtMs
    });
  }

  function handleReturn(eventType) {
    if (isExamFinished || isSubmitting || !isCurrentlyAway || document.hidden) {
      return;
    }
    var nowMs = Date.now();
    var durationMs = Math.max(0, nowMs - awayStartedAtMs);
    var impactedQuestionId = awayQuestionId;
    isCurrentlyAway = false;

    sendTelemetry({
      student_key: studentKey,
      session_code: sessionCode,
      question_id: impactedQuestionId,
      event_type: eventType,
      phase: 'return',
      client_ts_ms: nowMs,
      duration_ms: durationMs
    });

    if (penaltyMode !== 'none' && !allowedFocusMap[String(impactedQuestionId)] && durationMs >= graceMs) {
      flaggedQuestionMap[String(impactedQuestionId)] = true;
      updateDotsState();
      renderCheatStatus();
    }
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      saveDraft();
      handleLeave('visibility_hidden');
    } else {
      handleReturn('visibility_visible');
    }
  });

  window.addEventListener('blur', function () {
    handleLeave('window_blur');
  });

  window.addEventListener('focus', function () {
    handleReturn('window_focus');
  });

  window.addEventListener('pagehide', function () {
    if (!isExamFinished && !isSubmitting) {
      saveDraft();
      if (!isCurrentlyAway) {
        handleLeave('pagehide');
      }
    }
  });

  // Anti-copier / coller dissuasif
  if (quizScreen) {
    ['copy', 'cut', 'contextmenu'].forEach(function (evtName) {
      quizScreen.addEventListener(evtName, function (evt) {
        evt.preventDefault();
      });
    });

    quizScreen.addEventListener('paste', function (evt) {
      var target = evt.target;
      if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA')) {
        evt.preventDefault();
      }
    });
  }

  // Collecte des réponses pour les 10 types
  function collectAnswerForCard(card) {
    var qType = card.getAttribute('data-question-type') || 'text';

    if (qType === 'single' || qType === 'boolean') {
      var checked = card.querySelector('input[type="radio"]:checked');
      return checked ? Number(checked.value) : '';
    }

    if (qType === 'multiple') {
      var checkedBoxes = card.querySelectorAll('input[type="checkbox"]:checked');
      var vals = [];
      checkedBoxes.forEach(function (box) {
        vals.push(Number(box.value));
      });
      return vals;
    }

    if (qType === 'numeric') {
      var numInput = card.querySelector('input.numeric-input');
      return numInput ? numInput.value.trim() : '';
    }

    if (qType === 'ordering') {
      var items = card.querySelectorAll('.ordering-item');
      var order = [];
      items.forEach(function (item) {
        var idx = Number(item.getAttribute('data-option-index'));
        if (idx > 0) {
          order.push(idx);
        }
      });
      return order;
    }

    if (qType === 'matching') {
      var map = {};
      card.querySelectorAll('.matching-select').forEach(function (sel) {
        var lIdx = sel.getAttribute('data-left-index');
        if (lIdx && sel.value !== '') {
          map[String(lIdx)] = Number(sel.value);
        }
      });
      return map;
    }

    if (qType === 'fill_blanks') {
      var blanks = [];
      var inputs = Array.prototype.slice.call(card.querySelectorAll('input[data-blank-index]'));
      inputs.sort(function (a, b) {
        return Number(a.getAttribute('data-blank-index')) - Number(b.getAttribute('data-blank-index'));
      });
      inputs.forEach(function (inp) {
        blanks.push(inp.value);
      });
      return blanks;
    }

    if (qType === 'open') {
      var ta = card.querySelector('textarea.open-textarea');
      return ta ? ta.value : '';
    }

    if (qType === 'hotspot') {
      var stage = card.querySelector('.hotspot-stage');
      if (!stage) {
        return null;
      }
      var xStr = stage.getAttribute('data-x') || '';
      var yStr = stage.getAttribute('data-y') || '';
      if (xStr !== '' && yStr !== '') {
        var x = parseFloat(xStr);
        var y = parseFloat(yStr);
        if (isFinite(x) && isFinite(y)) {
          return { x: x, y: y };
        }
      }
      return null;
    }

    var textInput = card.querySelector('input[type="text"], textarea');
    return textInput ? textInput.value : '';
  }

  function collectAnswers() {
    var answers = {};
    questionIds.forEach(function (qid) {
      var card = getCard(qid);
      if (card) {
        answers[String(qid)] = collectAnswerForCard(card);
      }
    });
    return answers;
  }

  function collectOrderingTouched() {
    var map = {};
    cards.forEach(function (card) {
      if (card.getAttribute('data-question-type') === 'ordering') {
        var list = card.querySelector('.ordering-list');
        if (list && list.getAttribute('data-touched') === '1') {
          map[String(card.getAttribute('data-question-id'))] = true;
        }
      }
    });
    return map;
  }

  function isQuestionAnswered(qid) {
    var card = getCard(qid);
    if (!card) {
      return false;
    }
    var qType = card.getAttribute('data-question-type') || 'text';
    var val = collectAnswerForCard(card);

    if (qType === 'ordering') {
      var list = card.querySelector('.ordering-list');
      return !!(list && list.getAttribute('data-touched') === '1');
    }
    if (qType === 'matching') {
      return val && typeof val === 'object' && Object.keys(val).length > 0;
    }
    if (qType === 'fill_blanks') {
      return Array.isArray(val) && val.some(function (s) {
        return String(s || '').trim() !== '';
      });
    }
    if (qType === 'hotspot') {
      return val !== null && typeof val === 'object' && typeof val.x === 'number' && typeof val.y === 'number';
    }
    if (Array.isArray(val)) {
      return val.length > 0;
    }
    return String(val === null || val === undefined ? '' : val).trim() !== '';
  }

  function countAnsweredQuestions() {
    var count = 0;
    questionIds.forEach(function (qid) {
      if (isQuestionAnswered(qid)) {
        count++;
      }
    });
    return count;
  }

  // Helpers widgets interactifs
  function syncOrderingUI(list) {
    if (!list) {
      return;
    }
    var items = Array.prototype.slice.call(list.querySelectorAll('.ordering-item'));
    var isExpired = !!list.closest('.question-card.is-expired');
    items.forEach(function (item, idx) {
      var posEl = item.querySelector('.ordering-pos');
      if (posEl) {
        posEl.textContent = String(idx + 1);
      }
      var upBtn = item.querySelector('.ordering-btn-up');
      var downBtn = item.querySelector('.ordering-btn-down');
      if (upBtn) {
        upBtn.disabled = isExpired || idx === 0;
      }
      if (downBtn) {
        downBtn.disabled = isExpired || idx === items.length - 1;
      }
    });
  }

  function syncMatchingCounter(card) {
    if (!card || card.getAttribute('data-question-type') !== 'matching') {
      return;
    }
    var counter = card.querySelector('.matching-counter');
    if (!counter) {
      return;
    }
    var selects = card.querySelectorAll('.matching-select');
    var total = selects.length;
    var done = 0;
    selects.forEach(function (sel) {
      if (sel.value !== '') {
        done++;
      }
    });
    counter.textContent = done + ' / ' + total + ' relié' + (done > 1 ? 's' : '');
    counter.classList.toggle('badge-green', total > 0 && done === total);
    counter.classList.toggle('badge-gray', !(total > 0 && done === total));
  }

  function syncOpenCounter(card) {
    if (!card || card.getAttribute('data-question-type') !== 'open') {
      return;
    }
    var ta = card.querySelector('textarea.open-textarea');
    var counter = card.querySelector('.char-counter');
    if (!ta || !counter) {
      return;
    }
    var len = ta.value.length;
    var maxChars = Number(counter.getAttribute('data-max-chars') || 0);
    if (maxChars > 0) {
      counter.textContent = len + ' / ' + maxChars;
      counter.classList.toggle('is-near-limit', len >= maxChars * 0.9);
      counter.classList.toggle('is-at-limit', len >= maxChars);
    } else {
      counter.textContent = len + ' caractère' + (len > 1 ? 's' : '');
    }
  }

  function setHotspotPin(stage, xPct, yPct) {
    if (!stage) {
      return;
    }
    var pin = stage.querySelector('.hotspot-pin');
    var coords = stage.querySelector('.hotspot-coords');
    var clearBtn = stage.querySelector('.hotspot-clear-btn');

    if (xPct === null || yPct === null || !isFinite(xPct) || !isFinite(yPct)) {
      stage.setAttribute('data-x', '');
      stage.setAttribute('data-y', '');
      if (pin) {
        pin.classList.add('hidden');
      }
      if (coords) {
        coords.classList.add('hidden');
        coords.textContent = '';
      }
      if (clearBtn) {
        clearBtn.disabled = true;
      }
      return;
    }

    var cx = Math.max(0, Math.min(100, Math.round(xPct * 100) / 100));
    var cy = Math.max(0, Math.min(100, Math.round(yPct * 100) / 100));
    stage.setAttribute('data-x', String(cx));
    stage.setAttribute('data-y', String(cy));

    if (pin) {
      pin.style.left = cx + '%';
      pin.style.top = cy + '%';
      pin.classList.remove('hidden');
    }
    if (coords) {
      coords.textContent = 'Repère : ' + formatNumberFr(cx) + ' %, ' + formatNumberFr(cy) + ' %';
      coords.classList.remove('hidden');
    }
    if (clearBtn && !stage.closest('.question-card.is-expired')) {
      clearBtn.disabled = false;
    }
  }

  function initOrderingWidgets() {
    document.querySelectorAll('.ordering-list').forEach(function (list) {
      var draggedItem = null;

      syncOrderingUI(list);

      list.addEventListener('click', function (evt) {
        var btn = evt.target.closest('.ordering-btn');
        if (!btn || btn.disabled) {
          return;
        }
        var item = btn.closest('.ordering-item');
        if (!item) {
          return;
        }
        if (btn.classList.contains('ordering-btn-up') && item.previousElementSibling) {
          list.insertBefore(item, item.previousElementSibling);
        } else if (btn.classList.contains('ordering-btn-down') && item.nextElementSibling) {
          list.insertBefore(item.nextElementSibling, item);
        } else {
          return;
        }
        list.setAttribute('data-touched', '1');
        syncOrderingUI(list);
        updateDotsState();
        saveDraft();
      });

      list.addEventListener('dragstart', function (evt) {
        var item = evt.target.closest('.ordering-item');
        if (!item || list.closest('.question-card.is-expired')) {
          evt.preventDefault();
          return;
        }
        draggedItem = item;
        item.classList.add('is-dragging');
        if (evt.dataTransfer) {
          evt.dataTransfer.effectAllowed = 'move';
          evt.dataTransfer.setData('text/plain', item.getAttribute('data-option-index') || '');
        }
      });

      list.addEventListener('dragend', function () {
        if (draggedItem) {
          draggedItem.classList.remove('is-dragging');
          draggedItem = null;
        }
        list.querySelectorAll('.ordering-item').forEach(function (elItem) {
          elItem.classList.remove('is-drag-over');
        });
      });

      list.addEventListener('dragover', function (evt) {
        if (!draggedItem) {
          return;
        }
        evt.preventDefault();
        var target = evt.target.closest('.ordering-item');
        if (!target || target === draggedItem || target.parentNode !== list) {
          return;
        }
        list.querySelectorAll('.ordering-item').forEach(function (elItem) {
          elItem.classList.remove('is-drag-over');
        });
        target.classList.add('is-drag-over');
      });

      list.addEventListener('drop', function (evt) {
        if (!draggedItem) {
          return;
        }
        evt.preventDefault();
        var target = evt.target.closest('.ordering-item');
        if (!target || target === draggedItem || target.parentNode !== list) {
          return;
        }
        target.classList.remove('is-drag-over');
        var rect = target.getBoundingClientRect();
        var insertAfter = (evt.clientY - rect.top) > rect.height / 2;
        if (insertAfter) {
          list.insertBefore(draggedItem, target.nextElementSibling);
        } else {
          list.insertBefore(draggedItem, target);
        }
        list.setAttribute('data-touched', '1');
        syncOrderingUI(list);
        updateDotsState();
        saveDraft();
      });
    });
  }

  function initHotspotWidgets() {
    document.querySelectorAll('.hotspot-stage').forEach(function (stage) {
      var img = stage.querySelector('.hotspot-image');
      var clearBtn = stage.querySelector('.hotspot-clear-btn');
      var zoomBtn = stage.querySelector('.hotspot-zoom-btn');

      if (img) {
        img.addEventListener('click', function (evt) {
          if (stage.closest('.question-card.is-expired')) {
            return;
          }
          var rect = img.getBoundingClientRect();
          if (!rect.width || !rect.height) {
            return;
          }
          var xPct = ((evt.clientX - rect.left) / rect.width) * 100;
          var yPct = ((evt.clientY - rect.top) / rect.height) * 100;
          setHotspotPin(stage, xPct, yPct);
          updateDotsState();
          saveDraft();
        });
      }

      if (clearBtn) {
        clearBtn.addEventListener('click', function () {
          if (stage.closest('.question-card.is-expired')) {
            return;
          }
          setHotspotPin(stage, null, null);
          updateDotsState();
          saveDraft();
        });
      }

      if (zoomBtn) {
        zoomBtn.addEventListener('click', function () {
          var src = zoomBtn.getAttribute('data-src') || (img ? img.src : '');
          if (src) {
            openImageLightbox(src, 'Zone interactive agrandie');
          }
        });
      }
    });
  }

  // Sauvegarde / Restauration brouillon
  function saveDraft() {
    try {
      var payload = {
        index: currentIndex,
        answers: collectAnswers(),
        orderingTouched: collectOrderingTouched(),
        questionRemainingMs: questionRemainingMs,
        expiredQuestions: expiredQuestions
      };
      writeStorage(draftStorageKey, JSON.stringify(payload));
    } catch (e) {}
  }

  function restoreDraft() {
    try {
      var raw = readStorage(draftStorageKey);
      if (!raw) {
        return;
      }
      var draft = JSON.parse(raw);
      if (!draft || typeof draft !== 'object') {
        return;
      }
      var answers = draft.answers || {};
      var orderingTouched = draft.orderingTouched || {};

      questionIds.forEach(function (qid) {
        var card = getCard(qid);
        if (!card) {
          return;
        }
        var qType = card.getAttribute('data-question-type') || 'text';
        var saved = answers[String(qid)];
        if (saved === undefined || saved === null) {
          return;
        }

        if (qType === 'single' || qType === 'boolean') {
          var sVal = String(saved);
          if (sVal !== '') {
            var radio = null;
            try { radio = card.querySelector('input[type="radio"][value="' + cssEsc(sVal) + '"]'); } catch (e) {}
            if (radio) {
              radio.checked = true;
            }
          }
        } else if (qType === 'multiple' && Array.isArray(saved)) {
          saved.forEach(function (v) {
            var cb = null;
            try { cb = card.querySelector('input[type="checkbox"][value="' + cssEsc(String(v)) + '"]'); } catch (e) {}
            if (cb) {
              cb.checked = true;
            }
          });
        } else if (qType === 'numeric') {
          var numEl = card.querySelector('input.numeric-input');
          if (numEl) {
            numEl.value = String(saved);
          }
        } else if (qType === 'ordering' && Array.isArray(saved)) {
          var list = card.querySelector('.ordering-list');
          if (list) {
            var byIdx = {};
            Array.prototype.slice.call(list.querySelectorAll('.ordering-item')).forEach(function (it) {
              byIdx[String(it.getAttribute('data-option-index'))] = it;
            });
            saved.forEach(function (idxVal) {
              var node = byIdx[String(idxVal)];
              if (node) {
                list.appendChild(node);
                delete byIdx[String(idxVal)];
              }
            });
            Object.keys(byIdx).forEach(function (remKey) {
              list.appendChild(byIdx[remKey]);
            });
            if (orderingTouched[String(qid)]) {
              list.setAttribute('data-touched', '1');
            }
            syncOrderingUI(list);
          }
        } else if (qType === 'matching' && typeof saved === 'object') {
          Object.keys(saved).forEach(function (lIdx) {
            var sel = null;
            try { sel = card.querySelector('.matching-select[data-left-index="' + cssEsc(String(lIdx)) + '"]'); } catch (e) {}
            if (sel) {
              sel.value = String(saved[lIdx]);
            }
          });
          syncMatchingCounter(card);
        } else if (qType === 'fill_blanks' && Array.isArray(saved)) {
          saved.forEach(function (val, bIdx) {
            var bInput = card.querySelector('input[data-blank-index="' + bIdx + '"]');
            if (bInput) {
              bInput.value = String(val === null || val === undefined ? '' : val);
            }
          });
        } else if (qType === 'open') {
          var ta = card.querySelector('textarea.open-textarea');
          if (ta) {
            ta.value = String(saved);
            syncOpenCounter(card);
          }
        } else if (qType === 'hotspot' && typeof saved === 'object') {
          var stage = card.querySelector('.hotspot-stage');
          if (stage && typeof saved.x === 'number' && typeof saved.y === 'number') {
            setHotspotPin(stage, saved.x, saved.y);
          }
        } else if (qType === 'text') {
          var txt = card.querySelector('input[type="text"], textarea');
          if (txt) {
            txt.value = String(saved);
          }
        }
      });

      if (draft.questionRemainingMs && typeof draft.questionRemainingMs === 'object') {
        Object.keys(questionRemainingMs).forEach(function (key) {
          if (typeof draft.questionRemainingMs[key] === 'number' && draft.questionRemainingMs[key] >= 0) {
            questionRemainingMs[key] = Math.min(draft.questionRemainingMs[key], Number(questionTimeLimits[key] || 0) * 1000);
          }
        });
      }
      if (draft.expiredQuestions && typeof draft.expiredQuestions === 'object') {
        Object.keys(draft.expiredQuestions).forEach(function (key) {
          if (draft.expiredQuestions[key]) {
            expiredQuestions[key] = true;
            lockQuestionCard(key);
          }
        });
      }

      if (typeof draft.index === 'number' && draft.index >= 0 && draft.index < questionIds.length) {
        currentIndex = draft.index;
      }
    } catch (e) {}
  }

  function syncOptionStyles() {
    document.querySelectorAll('.option-item, .boolean-btn').forEach(function (label) {
      var input = label.querySelector('input');
      if (input && input.checked) {
        label.classList.add('is-selected');
      } else {
        label.classList.remove('is-selected');
      }
    });
  }

  function updateDotsState() {
    dots.forEach(function (dot, idx) {
      var qid = questionIds[idx];
      dot.classList.toggle('is-active', idx === currentIndex);
      dot.classList.toggle('is-answered', isQuestionAnswered(qid));
      dot.classList.toggle('is-flagged', penaltyMode !== 'none' && !allowedFocusMap[String(qid)] && !!flaggedQuestionMap[String(qid)]);
      dot.classList.toggle('is-expired', !!expiredQuestions[String(qid)]);
    });
  }

  function formatTimer(totalSec) {
    var s = Math.max(0, Math.floor(totalSec));
    var hours = Math.floor(s / 3600);
    var mins = Math.floor((s % 3600) / 60);
    var secs = s % 60;
    var mm = (mins < 10 ? '0' : '') + mins;
    var ss = (secs < 10 ? '0' : '') + secs;
    return hours > 0 ? hours + ':' + mm + ':' + ss : mm + ':' + ss;
  }

  function applyTimerBadgeState(badgeEl, remainingSec, totalSec) {
    if (!badgeEl) {
      return;
    }
    badgeEl.classList.remove('is-warning', 'is-danger');
    var dangerThreshold = totalSec && totalSec <= 30 ? Math.max(5, Math.floor(totalSec * 0.25)) : 15;
    var warningThreshold = totalSec && totalSec <= 60 ? Math.max(10, Math.floor(totalSec * 0.5)) : 60;
    if (remainingSec <= dangerThreshold) {
      badgeEl.classList.add('is-danger');
    } else if (remainingSec <= warningThreshold) {
      badgeEl.classList.add('is-warning');
    }
  }

  function lockQuestionCard(qid) {
    var card = getCard(qid);
    if (!card) {
      return;
    }
    card.classList.add('is-expired');
    card.querySelectorAll('input, textarea, select, button.ordering-btn, button.hotspot-clear-btn').forEach(function (ctrl) {
      ctrl.disabled = true;
    });
    card.querySelectorAll('.ordering-item').forEach(function (item) {
      item.setAttribute('draggable', 'false');
    });
    var badge = card.querySelector('.question-timer-badge');
    if (badge) {
      badge.textContent = 'Temps écoulé';
      badge.classList.remove('is-warning');
      badge.classList.add('is-danger');
    }
  }

  function updateTimersUI() {
    if (globalTimerBadge && globalDeadlineMs > 0) {
      var gRemMs = Math.max(0, globalDeadlineMs - Date.now());
      var gRemSec = Math.max(0, Math.ceil(gRemMs / 1000));
      setTimerBadgeContent(globalTimerBadge, formatTimer(gRemSec) + ' / ' + formatTimer(globalTimeLimitSec));
      applyTimerBadgeState(globalTimerBadge, gRemSec, globalTimeLimitSec);
    }
    questionIds.forEach(function (qid) {
      var key = String(qid);
      var totalSec = Number(questionTimeLimits[key] || 0);
      if (totalSec > 0) {
        var badge = document.querySelector('.question-timer-badge[data-qid="' + qid + '"]');
        if (badge) {
          if (expiredQuestions[key]) {
            badge.textContent = 'Temps écoulé';
            badge.classList.remove('is-warning');
            badge.classList.add('is-danger');
          } else {
            var remMs = Math.max(0, questionRemainingMs[key] || 0);
            var qRemSec = Math.max(0, Math.ceil(remMs / 1000));
            setTimerBadgeContent(badge, formatTimer(qRemSec) + ' / ' + formatTimer(totalSec));
            applyTimerBadgeState(badge, qRemSec, totalSec);
          }
        }
      }
    });
  }

  function findFirstNonExpiredIndex() {
    for (var i = 0; i < questionIds.length; i++) {
      if (!expiredQuestions[String(questionIds[i])]) {
        return i;
      }
    }
    return -1;
  }

  function areAllQuestionsExpired() {
    return questionIds.every(function (qid) {
      return !!expiredQuestions[String(qid)];
    });
  }

  function startTimers() {
    if (globalDeadlineMs <= 0 && Object.keys(questionTimeLimits).length === 0) {
      return;
    }
    lastTickMs = Date.now();
    updateTimersUI();
    timerIntervalId = window.setInterval(function () {
      if (isExamFinished || isSubmitting) {
        return;
      }
      var now = Date.now();
      var delta = Math.max(0, now - lastTickMs);
      lastTickMs = now;

      if (globalDeadlineMs > 0 && now >= globalDeadlineMs) {
        updateTimersUI();
        submitExam(true, 'Le temps global imparti est écoulé : votre copie a été enregistrée automatiquement.');
        return;
      }

      var activeQid = String(getActiveQuestionId());
      if (questionTimeLimits[activeQid] > 0 && !expiredQuestions[activeQid]) {
        questionRemainingMs[activeQid] = Math.max(0, (questionRemainingMs[activeQid] || 0) - delta);
        if (questionRemainingMs[activeQid] <= 0) {
          expiredQuestions[activeQid] = true;
          lockQuestionCard(activeQid);
          updateDotsState();
          saveDraft();

          if (areAllQuestionsExpired()) {
            updateTimersUI();
            submitExam(true, 'Le temps imparti pour les questions est écoulé : votre copie a été enregistrée automatiquement.');
            return;
          }
          if (currentIndex < questionIds.length - 1) {
            currentIndex++;
            renderStep();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
          }
          var nextOpenIdx = findFirstNonExpiredIndex();
          if (nextOpenIdx !== -1 && nextOpenIdx !== currentIndex) {
            currentIndex = nextOpenIdx;
            renderStep();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
          }
        } else if (now - lastDraftPersistMs >= 2000) {
          lastDraftPersistMs = now;
          saveDraft();
        }
      }

      updateTimersUI();
    }, 250);
  }

  function closeImageLightbox() {
    if (!imageLightbox) {
      return;
    }
    imageLightbox.classList.add('hidden');
    if (imageLightboxImg) {
      imageLightboxImg.src = '';
    }
    if (lastFocusedBeforeLightbox && typeof lastFocusedBeforeLightbox.focus === 'function') {
      lastFocusedBeforeLightbox.focus();
      lastFocusedBeforeLightbox = null;
    }
  }

  function openImageLightbox(src, alt) {
    if (!imageLightbox || !imageLightboxImg) {
      return;
    }
    lastFocusedBeforeLightbox = document.activeElement;
    imageLightboxImg.src = src;
    imageLightboxImg.alt = alt || 'Illustration agrandie';
    imageLightbox.classList.remove('hidden');
    if (imageLightboxClose) {
      imageLightboxClose.focus();
    }
  }

  document.querySelectorAll('.question-image-thumb').forEach(function (imgEl) {
    imgEl.addEventListener('click', function () {
      openImageLightbox(imgEl.src, imgEl.alt);
    });
  });

  if (imageLightboxClose) {
    imageLightboxClose.addEventListener('click', function (evt) {
      evt.stopPropagation();
      closeImageLightbox();
    });
  }

  if (imageLightbox) {
    imageLightbox.addEventListener('click', function () {
      closeImageLightbox();
    });
  }

  document.addEventListener('keydown', function (evt) {
    if (submitConfirmModal && !submitConfirmModal.classList.contains('hidden')) {
      if (evt.key === 'Escape') {
        closeSubmitModal();
        return;
      }
      if (evt.key === 'Tab') {
        trapTabFocus(submitConfirmModal, evt);
      }
      return;
    }
    if (imageLightbox && !imageLightbox.classList.contains('hidden')) {
      if (evt.key === 'Escape') {
        closeImageLightbox();
        return;
      }
      if (evt.key === 'Tab') {
        trapTabFocus(imageLightbox, evt);
      }
    }
  });

  function renderStep() {
    cards.forEach(function (card, idx) {
      card.classList.toggle('is-active', idx === currentIndex);
    });

    var total = questionIds.length;
    var humanStep = currentIndex + 1;
    var pct = Math.round((humanStep / total) * 100);

    if (progressFill) {
      progressFill.style.width = pct + '%';
    }
    if (progressText) {
      progressText.textContent = 'Question ' + humanStep + ' / ' + total;
    }

    if (prevBtn) {
      prevBtn.disabled = currentIndex === 0;
    }
    if (nextBtn) {
      nextBtn.classList.toggle('hidden', currentIndex === total - 1);
    }
    if (submitBtn) {
      submitBtn.classList.toggle('hidden', currentIndex !== total - 1);
    }

    closeImageLightbox();
    syncOptionStyles();
    updateDotsState();
    renderCheatStatus();
    updateTimersUI();
    saveDraft();
  }

  function navigateTo(index) {
    if (index < 0 || index >= questionIds.length || index === currentIndex) {
      return;
    }
    currentIndex = index;
    renderStep();
    scheduleHeartbeat();
    window.scrollTo({ top: 0, behavior: 'smooth' });
    var activeCard = cards[currentIndex];
    if (activeCard) {
      var target = activeCard.querySelector('.question-prompt, .fill-blanks-prompt') || activeCard;
      if (!target.hasAttribute('tabindex')) {
        target.setAttribute('tabindex', '-1');
      }
      try { target.focus({ preventScroll: true }); } catch (e) {}
    }
  }

  dots.forEach(function (dot, idx) {
    dot.addEventListener('click', function () {
      navigateTo(idx);
    });
  });

  if (prevBtn) {
    prevBtn.addEventListener('click', function () {
      navigateTo(currentIndex - 1);
    });
  }

  if (nextBtn) {
    nextBtn.addEventListener('click', function () {
      navigateTo(currentIndex + 1);
    });
  }

  if (quizScreen) {
    quizScreen.addEventListener('change', function (evt) {
      var card = evt.target && evt.target.closest ? evt.target.closest('.question-card') : null;
      syncOptionStyles();
      if (card) {
        syncMatchingCounter(card);
      }
      updateDotsState();
      saveDraft();
    });

    quizScreen.addEventListener('input', function (evt) {
      var card = evt.target && evt.target.closest ? evt.target.closest('.question-card') : null;
      if (card) {
        syncOpenCounter(card);
      }
      updateDotsState();
      saveDraft();
    });
  }

  function clearElement(node) {
    while (node && node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function updateConfirmHero(feedback) {
    if (!confirmHeroCard) {
      return;
    }
    var mode = feedback && feedback.mode ? String(feedback.mode) : 'hidden';
    var needsManual = Number((feedback && feedback.needs_manual_grading) || 0) === 1;
    var passed = feedback ? feedback.passed : null;
    var fname = studentFirstName || '';
    var titlePrefix = fname ? (' ' + fname) : '';
    var sessLabel = sessionTitle || sessionCode;

    confirmHeroCard.className = 'card confirm-hero';
    var iconName = 'check';
    var titleTxt = '';
    var subTxt = '';

    if (mode === 'hidden') {
      titleTxt = 'Bravo' + titlePrefix + ', votre copie est bien enregistrée !';
      subTxt = 'Vos réponses pour « ' + sessLabel + ' » ont bien été transmises à votre formateur. Aucune autre action n\'est nécessaire : vous pouvez fermer cette page en toute sérénité.';
      if (confirmNextBox) {
        confirmNextBox.classList.remove('hidden');
      }
    } else if (needsManual) {
      confirmHeroCard.classList.add('is-pending');
      iconName = 'clock';
      titleTxt = 'Merci' + titlePrefix + ', votre copie est bien transmise !';
      subTxt = 'Les questions à correction automatique sont déjà notées ci-dessous. Votre formateur corrigera prochainement vos réponses rédigées pour établir votre résultat définitif.';
      if (confirmNextBox) {
        confirmNextBox.classList.add('hidden');
      }
    } else if (passed === 1) {
      titleTxt = 'Félicitations' + titlePrefix + ', évaluation réussie !';
      subTxt = 'Votre copie pour « ' + sessLabel + ' » est enregistrée et vous avez atteint le seuil d\'acquisition.';
      if (confirmNextBox) {
        confirmNextBox.classList.add('hidden');
      }
    } else {
      confirmHeroCard.classList.add('is-review');
      titleTxt = 'Merci' + titlePrefix + ', votre copie est enregistrée';
      subTxt = 'Vos réponses pour « ' + sessLabel + ' » ont bien été transmises. Consultez votre bilan ci-dessous pour repérer les notions à consolider.';
      if (confirmNextBox) {
        confirmNextBox.classList.add('hidden');
      }
    }

    if (confirmHeroIcon) {
      clearElement(confirmHeroIcon);
      confirmHeroIcon.appendChild(createSvgIcon(iconName, 34, ''));
    }
    if (confirmHeroTitle) {
      confirmHeroTitle.textContent = titleTxt;
    }
    if (confirmHeroSubtitle) {
      confirmHeroSubtitle.textContent = subTxt;
    }
  }

  function buildHotspotReviewNode(imageUrl, zones, studentClick, isCorrect) {
    var wrap = el('div', 'hotspot-review-wrap');
    var stage = el('div', 'hotspot-review-stage');

    var img = document.createElement('img');
    img.src = String(imageUrl);
    img.alt = 'Zone interactive corrigée';
    img.draggable = false;
    stage.appendChild(img);

    var safeZones = Array.isArray(zones) ? zones : [];
    var polyZones = [];

    safeZones.forEach(function (z) {
      if (!z || typeof z !== 'object') {
        return;
      }
      var shape = String(z.shape || (Array.isArray(z.points) ? 'polygon' : 'circle'));
      if (shape === 'polygon' && Array.isArray(z.points) && z.points.length >= 3) {
        polyZones.push(z);
      } else if (shape === 'rect') {
        var rectEl = el('div', 'hotspot-review-rect');
        rectEl.style.left = Number(z.x || 0) + '%';
        rectEl.style.top = Number(z.y || 0) + '%';
        rectEl.style.width = Number(z.width ?? z.w ?? 0) + '%';
        rectEl.style.height = Number(z.height ?? z.h ?? 0) + '%';
        stage.appendChild(rectEl);
      } else if (typeof z.x === 'number' && typeof z.y === 'number') {
        var r = Math.max(0, Number(z.radius || 0));
        var circleEl = el('div', 'hotspot-review-circle');
        circleEl.style.left = z.x + '%';
        circleEl.style.top = z.y + '%';
        circleEl.style.width = (r * 2) + '%';
        circleEl.style.aspectRatio = '1 / 1';
        stage.appendChild(circleEl);
      }
    });

    if (polyZones.length > 0) {
      var ns = 'http://www.w3.org/2000/svg';
      var svg = document.createElementNS(ns, 'svg');
      svg.setAttribute('class', 'hotspot-review-svg');
      svg.setAttribute('viewBox', '0 0 100 100');
      svg.setAttribute('preserveAspectRatio', 'none');
      svg.setAttribute('aria-hidden', 'true');
      polyZones.forEach(function (pz) {
        var pts = pz.points.map(function (pt) {
          if (Array.isArray(pt)) {
            return Number(pt[0]) + ',' + Number(pt[1]);
          }
          return Number(pt.x) + ',' + Number(pt.y);
        }).join(' ');
        var poly = document.createElementNS(ns, 'polygon');
        poly.setAttribute('class', 'hotspot-review-poly');
        poly.setAttribute('points', pts);
        svg.appendChild(poly);
      });
      stage.appendChild(svg);
    }

    var hasClick = studentClick && typeof studentClick === 'object'
      && isFinite(Number(studentClick.x)) && isFinite(Number(studentClick.y))
      && studentClick.x !== null && studentClick.y !== null;
    if (hasClick) {
      var cx = Number(studentClick.x);
      var cy = Number(studentClick.y);
      var pin = el('div', 'hotspot-review-pin ' + (isCorrect ? 'is-ok' : 'is-ko'));
      pin.style.left = cx + '%';
      pin.style.top = cy + '%';
      pin.title = 'Votre clic (' + formatNumberFr(cx) + ' %, ' + formatNumberFr(cy) + ' %)';
      stage.appendChild(pin);
    }

    wrap.appendChild(stage);

    var legend = el('div', 'hotspot-review-legend');
    var zoneItem = el('span', 'hotspot-legend-item');
    zoneItem.appendChild(el('span', 'hotspot-legend-swatch is-zone'));
    zoneItem.appendChild(document.createTextNode(safeZones.length > 1 ? 'Zones attendues (OU)' : 'Zone attendue'));
    legend.appendChild(zoneItem);

    if (hasClick) {
      var clickItem = el('span', 'hotspot-legend-item');
      clickItem.appendChild(el('span', 'hotspot-legend-swatch ' + (isCorrect ? 'is-ok' : 'is-ko')));
      clickItem.appendChild(document.createTextNode(isCorrect ? 'Votre clic (correct)' : 'Votre clic (hors zone)'));
      legend.appendChild(clickItem);
    }
    wrap.appendChild(legend);
    return wrap;
  }

  // Rendu sécurisé du feedback élève (mode hidden / score_only / detailed)
  function renderFeedback(feedback) {
    updateConfirmHero(feedback);
    if (!feedbackContainer) {
      return;
    }
    clearElement(feedbackContainer);

    var mode = feedback && feedback.mode ? String(feedback.mode) : 'hidden';
    if (mode === 'hidden') {
      return;
    }

    var needsManual = Number(feedback.needs_manual_grading || 0) === 1;
    var passed = feedback.passed;
    var rawScore = Number(feedback.raw_score || 0);
    var rawMax = Number(feedback.raw_max_score || 0);
    var pct = Math.max(0, Math.min(100, Number(feedback.pct || 0)));

    var scoreCard = el('section', 'card feedback-score-card');
    var header = el('div', 'feedback-score-header');
    var left = el('div');
    left.appendChild(el('div', 'muted', 'Résultat'));

    var mainScore = el('div', 'feedback-score-main', formatNumberFr(rawScore) + ' ');
    mainScore.appendChild(el('span', 'feedback-score-denom', '/ ' + formatNumberFr(rawMax) + ' pts'));
    left.appendChild(mainScore);

    if (feedback.scaled_score !== null && feedback.scaled_score !== undefined && feedback.target_scale !== null && feedback.target_scale !== undefined) {
      var scaledDiv = el('div', 'feedback-score-scaled', 'Note ramenée : ');
      scaledDiv.appendChild(el('strong', '', formatNumberFr(feedback.scaled_score) + ' / ' + formatNumberFr(feedback.target_scale)));
      left.appendChild(scaledDiv);
    }

    var side = el('div', 'feedback-score-side');
    side.appendChild(el('div', 'feedback-score-pct', formatNumberFr(pct) + ' %'));
    if (needsManual) {
      side.appendChild(el('span', 'badge badge-pending', 'En attente de correction'));
    } else if (passed === 1) {
      side.appendChild(el('span', 'badge badge-passed', 'Acquis'));
    } else if (passed === 0) {
      side.appendChild(el('span', 'badge badge-failed', 'Non acquis'));
    }

    header.appendChild(left);
    header.appendChild(side);
    scoreCard.appendChild(header);

    var bar = el('div', 'progress-bar');
    bar.style.marginTop = '12px';
    var fillCls = 'progress-fill' + (needsManual ? '' : (passed === 1 ? ' is-good' : ' is-low'));
    var fill = el('div', fillCls);
    fill.style.width = pct + '%';
    bar.appendChild(fill);
    scoreCard.appendChild(bar);

    var hintMsg = needsManual
      ? 'Certaines réponses rédigées nécessitent une correction manuelle du formateur. Votre note finale pourra être mise à jour.'
      : 'Seuil d\'acquisition : ' + formatNumberFr(feedback.pass_threshold_pct !== undefined ? feedback.pass_threshold_pct : 50) + ' %.';
    var hintEl = el('p', 'form-hint', hintMsg);
    hintEl.style.marginTop = '8px';
    scoreCard.appendChild(hintEl);

    feedbackContainer.appendChild(scoreCard);

    if (mode === 'detailed' && Array.isArray(feedback.items) && feedback.items.length > 0) {
      var section = el('section', 'feedback-section');
      section.appendChild(el('h2', 'section-heading', 'Correction détaillée'));
      var list = el('div', 'feedback-list');

      feedback.items.forEach(function (item, idx) {
        var itemPending = !!item.needs_manual_grading;
        var itemCorrect = !!item.is_correct;
        var itemCheat = !!item.cheat_flagged;
        var pEarned = Number(item.points_earned || 0);
        var pMax = Number(item.points_max || 0);
        var isPartial = !itemPending && !itemCorrect && pEarned > 0;

        var cardCls = 'card feedback-card ' + (itemPending ? 'is-pending' : (itemCorrect ? 'is-correct' : (isPartial ? 'is-partial' : 'is-wrong')));
        if (itemCheat) {
          cardCls += ' is-cheat';
        }
        var card = el('article', cardCls);

        var metaRow = el('div', 'feedback-meta-row');
        var badges = el('div', 'actions-inline');
        badges.appendChild(el('span', 'badge badge-gray', 'Q' + (idx + 1)));
        if (itemPending) {
          badges.appendChild(el('span', 'badge badge-pending', 'En attente de correction'));
        } else if (itemCorrect) {
          badges.appendChild(el('span', 'badge badge-passed', 'Correct'));
        } else if (isPartial) {
          badges.appendChild(el('span', 'badge badge-amber', 'Partiel'));
        } else {
          badges.appendChild(el('span', 'badge badge-failed', 'Incorrect'));
        }
        if (itemCheat) {
          badges.appendChild(el('span', 'badge badge-cheat', 'Sortie d\'écran détectée'));
        }
        if (item.is_manually_adjusted) {
          badges.appendChild(el('span', 'badge badge-live', 'Ajustée par le formateur'));
        }

        metaRow.appendChild(badges);
        metaRow.appendChild(el('span', 'points-chip', formatNumberFr(pEarned) + ' / ' + formatNumberFr(pMax) + ' pt' + (pMax > 1 ? 's' : '')));
        card.appendChild(metaRow);

        card.appendChild(el('div', 'feedback-prompt', item.prompt || ''));

        if (item.type === 'hotspot' && item.image_url) {
          card.appendChild(
            buildHotspotReviewNode(item.image_url, item.hotspot_zones, item.student_click, itemCorrect)
          );
        }

        var ansGrid = el('div', 'feedback-answer-grid');
        var stuBox = el('div', 'feedback-answer-box');
        stuBox.appendChild(el('span', 'feedback-label', 'Votre réponse'));
        stuBox.appendChild(el('div', '', item.answer_display || 'Aucune réponse'));
        ansGrid.appendChild(stuBox);

        if (!itemCorrect && String(item.correct_display || '').trim() !== '') {
          var expBox = el('div', 'feedback-answer-box is-expected');
          expBox.appendChild(el('span', 'feedback-label', 'Réponse attendue'));
          expBox.appendChild(el('div', '', String(item.correct_display)));
          ansGrid.appendChild(expBox);
        }
        card.appendChild(ansGrid);

        if (String(item.explanation || '').trim() !== '') {
          var exDiv = el('div', 'feedback-explanation');
          exDiv.appendChild(el('strong', '', 'Explication : '));
          exDiv.appendChild(document.createTextNode(String(item.explanation)));
          card.appendChild(exDiv);
        }

        if (String(item.manual_comment || '').trim() !== '') {
          var comDiv = el('div', 'feedback-comment');
          comDiv.appendChild(el('strong', '', 'Commentaire du formateur : '));
          comDiv.appendChild(document.createTextNode(String(item.manual_comment)));
          card.appendChild(comDiv);
        }

        list.appendChild(card);
      });

      section.appendChild(list);
      feedbackContainer.appendChild(section);
    }
  }

  // Modale accessible de confirmation avant envoi
  function getUnansweredEntries() {
    var missing = [];
    for (var i = 0; i < questionIds.length; i++) {
      if (!isQuestionAnswered(questionIds[i])) {
        missing.push({ index: i, num: i + 1 });
      }
    }
    return missing;
  }

  function closeSubmitModal() {
    if (!submitConfirmModal) {
      return;
    }
    submitConfirmModal.classList.add('hidden');
    if (submitBtn && !isSubmitting && !isExamFinished) {
      submitBtn.focus();
    }
  }

  function openSubmitModal() {
    if (!submitConfirmModal || !submitModalTitle || !submitModalBody || !submitModalFooter) {
      submitExam(true, '');
      return;
    }

    var total = questionIds.length;
    var missing = getUnansweredEntries();
    var answered = total - missing.length;

    clearElement(submitModalBody);
    clearElement(submitModalFooter);

    if (missing.length === 0) {
      submitModalTitle.textContent = 'Prêt à envoyer votre copie ?';
      submitModalBody.appendChild(
        el('span', 'badge badge-green submit-summary-pill', answered + ' / ' + total + (total > 1 ? ' questions répondues' : ' question répondue'))
      );
      submitModalBody.appendChild(
        el('p', 'muted', 'Une fois envoyée, vous ne pourrez plus modifier vos réponses.')
      );

      var reviewBtn = el('button', 'btn btn-secondary', 'Relire mes réponses');
      reviewBtn.type = 'button';
      reviewBtn.addEventListener('click', closeSubmitModal);

      var confirmBtn = el('button', 'btn btn-success', 'Confirmer et envoyer ma copie');
      confirmBtn.type = 'button';
      confirmBtn.addEventListener('click', function () {
        submitConfirmModal.classList.add('hidden');
        submitExam(true, '');
      });

      submitModalFooter.appendChild(reviewBtn);
      submitModalFooter.appendChild(confirmBtn);
      submitConfirmModal.classList.remove('hidden');
      confirmBtn.focus();
    } else {
      var firstMissing = missing[0];
      var listTxt = missing.map(function (m) { return 'Q' + m.num; }).join(', ');
      submitModalTitle.textContent = missing.length > 1
        ? 'Certaines questions sont sans réponse'
        : 'Une question est sans réponse';

      var badgeTxt = (missing.length > 1 ? 'Questions sans réponse : ' : 'Question sans réponse : ') + listTxt;
      submitModalBody.appendChild(el('span', 'badge badge-amber submit-summary-pill', badgeTxt));

      submitModalBody.appendChild(
        el('p', 'muted', answered + ' / ' + total + (total > 1 ? ' questions répondues.' : ' question répondue.') + ' Vous pouvez compléter les questions manquantes maintenant ou envoyer votre copie telle quelle.')
      );

      var pillsRow = el('div', 'submit-missing-pills');
      missing.forEach(function (entry) {
        var jumpChip = el('button', 'btn btn-secondary btn-sm', 'Q' + entry.num);
        jumpChip.type = 'button';
        jumpChip.addEventListener('click', function () {
          submitConfirmModal.classList.add('hidden');
          navigateTo(entry.index);
        });
        pillsRow.appendChild(jumpChip);
      });
      submitModalBody.appendChild(pillsRow);

      var goFirstBtn = el('button', 'btn btn-primary', 'Aller à la question Q' + firstMissing.num);
      goFirstBtn.type = 'button';
      goFirstBtn.addEventListener('click', function () {
        submitConfirmModal.classList.add('hidden');
        navigateTo(firstMissing.index);
      });

      var sendAnywayBtn = el('button', 'btn btn-success', 'Envoyer quand même');
      sendAnywayBtn.type = 'button';
      sendAnywayBtn.addEventListener('click', function () {
        submitConfirmModal.classList.add('hidden');
        submitExam(true, '');
      });

      submitModalFooter.appendChild(goFirstBtn);
      submitModalFooter.appendChild(sendAnywayBtn);
      submitConfirmModal.classList.remove('hidden');
      goFirstBtn.focus();
    }
  }

  if (submitModalClose) {
    submitModalClose.addEventListener('click', closeSubmitModal);
  }
  if (submitConfirmModal) {
    submitConfirmModal.addEventListener('click', function (evt) {
      if (evt.target === submitConfirmModal) {
        closeSubmitModal();
      }
    });
  }

  // Soumission finale
  function submitExam(skipConfirm, autoReason) {
    if (isSubmitting || isExamFinished) {
      return;
    }

    if (!skipConfirm) {
      openSubmitModal();
      return;
    }

    isSubmitting = true;
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Envoi en cours...';
    }
    if (submitErrorEl) {
      submitErrorEl.classList.add('hidden');
    }

    fetch(submitUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        student_key: studentKey,
        session_code: sessionCode,
        answers: collectAnswers()
      })
    })
      .then(parseJsonResponse)
      .then(function (res) {
        if (!res.ok || !res.data || !res.data.ok) {
          var fallbackMsg = res.status >= 500
            ? 'Erreur temporaire du serveur (HTTP ' + res.status + '). Vos réponses sont conservées, réessayez.'
            : 'Erreur lors de l\'enregistrement de la copie.';
          throw new Error((res.data && res.data.error) || fallbackMsg);
        }
        isExamFinished = true;
        if (timerIntervalId) {
          window.clearInterval(timerIntervalId);
          timerIntervalId = null;
        }
        if (heartbeatIntervalId) {
          window.clearInterval(heartbeatIntervalId);
          heartbeatIntervalId = null;
        }
        if (heartbeatDebounceId) {
          window.clearTimeout(heartbeatDebounceId);
          heartbeatDebounceId = null;
        }
        closeImageLightbox();
        clearStorage(draftStorageKey);

        if (quizScreen) {
          quizScreen.classList.add('hidden');
        }
        if (alertBanner) {
          alertBanner.classList.add('hidden');
        }
        if (confirmationScreen) {
          confirmationScreen.classList.remove('hidden');
        }
        if (confirmationTimeEl && res.data.submitted_at) {
          confirmationTimeEl.textContent = formatDateFr(res.data.submitted_at);
        }
        if (confirmationReasonEl) {
          if (autoReason) {
            confirmationReasonEl.textContent = autoReason;
            confirmationReasonEl.classList.remove('hidden');
          } else {
            confirmationReasonEl.textContent = '';
            confirmationReasonEl.classList.add('hidden');
          }
        }
        var topbar = document.getElementById('exam-topbar');
        if (topbar) {
          topbar.classList.add('hidden');
        }

        renderFeedback(res.data.feedback || { mode: 'hidden' });
        window.scrollTo({ top: 0, behavior: 'smooth' });
      })
      .catch(function (err) {
        isSubmitting = false;
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = 'Envoyer ma copie';
        }
        if (submitErrorEl) {
          submitErrorEl.textContent = err.message || 'Impossible de contacter le serveur. Vérifiez votre connexion et réessayez.';
          submitErrorEl.classList.remove('hidden');
        }
      });
  }

  if (submitBtn) {
    submitBtn.addEventListener('click', function () {
      submitExam(false, '');
    });
  }

  // Initialisation
  initOrderingWidgets();
  initHotspotWidgets();
  restoreDraft();
  cards.forEach(function (card) {
    syncMatchingCounter(card);
    syncOpenCounter(card);
  });
  renderStep();
  startTimers();
  startHeartbeatLoop();
})();
