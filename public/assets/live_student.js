/**
 * Client élève synchronisé pour Quiz en direct (Entraînement) — live.php.
 * - Zéro suivi de sortie d'écran, zéro note officielle.
 * - Zéro dépendance externe, zéro emoji, zéro innerHTML (100 % DOM sûr).
 * - Supporte les 10 formats de questions avec conservation des brouillons entre polls.
 * - Reconnexion automatique via localStorage (live_quiz_<CODE>).
 */
(function () {
  'use strict';

  var configEl = document.getElementById('live-student-config');
  var rootEl = document.getElementById('live-student-root');
  if (!configEl || !rootEl) {
    return;
  }

  var config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch (err) {
    return;
  }

  var sessionCode = String(config.sessionCode || '');
  var sessionTitle = String(config.sessionTitle || '');
  var isActiveInitially = !!config.isActive;
  var initialState = String(config.initialState || 'lobby');
  var gamified = !!config.gamified;
  var joinUrl = String(config.joinUrl || '/api/live_join.php');
  var pollUrl = String(config.pollUrl || '/api/live_poll.php');
  var answerUrl = String(config.answerUrl || '/api/live_answer.php');
  var storageKey = 'live_quiz_' + sessionCode;

  var nickBadge = document.getElementById('live-student-nick');
  var reconnectBadge = document.getElementById('live-student-reconnect');
  var timerBadge = document.getElementById('live-student-timer');
  var lightbox = document.getElementById('image-lightbox');
  var lightboxImg = document.getElementById('image-lightbox-img');
  var lightboxClose = document.getElementById('image-lightbox-close');
  var lastFocusedBeforeLightbox = null;

  var participantKey = '';
  var nickname = '';
  var pollTimerId = null;
  var countdownIntervalId = null;
  var serverClockOffsetMs = 0;
  var currentDeadlineMs = 0;
  var isStopped = false;
  var isSendingAnswer = false;
  var consecutivePollErrors = 0;
  var POLL_BASE_MS = 1500;
  var POLL_HIDDEN_MS = 4000;
  var POLL_BACKOFF_STEPS = [1500, 3000, 5000];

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

  function updateReconnectUI() {
    if (!reconnectBadge) {
      return;
    }
    reconnectBadge.classList.toggle('hidden', consecutivePollErrors < 3);
  }

  function isCoarsePointer() {
    try {
      return !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);
    } catch (e) {
      return false;
    }
  }

  // État local pour éviter de re-render le formulaire à chaque poll
  var renderedScreenKey = '';
  var activeQuestionId = null;
  var activeQuestionObj = null;
  var activeQuestionCollectFn = null;
  var activeSubmitBtn = null;
  var activeErrorBox = null;
  var submittedForQuestionId = null;
  var submittedDisplayCache = '';

  function clearEl(node) {
    while (node && node.firstChild) {
      node.removeChild(node.firstChild);
    }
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

  function formatNumberFr(num) {
    var n = Number(num);
    if (!isFinite(n)) {
      return '0';
    }
    var s = (Math.round(n * 100) / 100).toFixed(2).replace('.', ',');
    return s.replace(/0+$/, '').replace(/,$/, '');
  }

  function svgIcon(name, size, className) {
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

    function add(tag, attrs) {
      var n = document.createElementNS(ns, tag);
      Object.keys(attrs).forEach(function (k) {
        n.setAttribute(k, attrs[k]);
      });
      svg.appendChild(n);
    }

    if (name === 'check') {
      add('path', { d: 'M22 11.08V12a10 10 0 1 1-5.93-9.14' });
      add('path', { d: 'm9 11 3 3L22 4' });
    } else if (name === 'x-circle') {
      add('circle', { cx: '12', cy: '12', r: '10' });
      add('line', { x1: '15', y1: '9', x2: '9', y2: '15' });
      add('line', { x1: '9', y1: '9', x2: '15', y2: '15' });
    } else if (name === 'clock') {
      add('circle', { cx: '12', cy: '12', r: '10' });
      add('polyline', { points: '12 6 12 12 16 14' });
    } else if (name === 'send') {
      add('line', { x1: '22', y1: '2', x2: '11', y2: '13' });
      add('polygon', { points: '22 2 15 22 11 13 2 9 22 2' });
    } else if (name === 'arrow-right') {
      add('path', { d: 'M5 12h14' });
      add('path', { d: 'm12 5 7 7-7 7' });
    } else if (name === 'user') {
      add('path', { d: 'M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2' });
      add('circle', { cx: '12', cy: '7', r: '4' });
    } else if (name === 'award') {
      add('circle', { cx: '12', cy: '8', r: '6' });
      add('path', { d: 'M15.477 12.89 17 22l-5-3-5 3 1.523-9.11' });
    } else if (name === 'flame') {
      add('path', { d: 'M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z' });
    } else if (name === 'alert') {
      add('path', { d: 'm21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z' });
      add('line', { x1: '12', y1: '9', x2: '12', y2: '13' });
      add('line', { x1: '12', y1: '17', x2: '12.01', y2: '17' });
    } else if (name === 'download') {
      add('path', { d: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4' });
      add('polyline', { points: '7 10 12 15 17 10' });
      add('line', { x1: '12', y1: '15', x2: '12', y2: '3' });
    }
    return svg;
  }

  function shuffleArray(arr) {
    var copy = arr.slice();
    for (var i = copy.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1));
      var tmp = copy[i];
      copy[i] = copy[j];
      copy[j] = tmp;
    }
    return copy;
  }

  function saveSessionLocal(key, nick) {
    try {
      window.localStorage.setItem(storageKey, JSON.stringify({
        participant_key: key,
        nickname: nick
      }));
    } catch (e) {}
  }

  function readSessionLocal() {
    try {
      var raw = window.localStorage.getItem(storageKey);
      if (!raw) {
        return null;
      }
      var parsed = JSON.parse(raw);
      if (parsed && typeof parsed.participant_key === 'string' && parsed.participant_key) {
        return {
          participant_key: parsed.participant_key,
          nickname: String(parsed.nickname || '')
        };
      }
    } catch (e) {}
    return null;
  }

  function clearSessionLocal() {
    try {
      window.localStorage.removeItem(storageKey);
    } catch (e) {}
  }

  function updateNickBadge(nick) {
    if (!nickBadge) {
      return;
    }
    if (nick) {
      clearEl(nickBadge);
      nickBadge.appendChild(svgIcon('user', 13, 'btn-icon'));
      nickBadge.appendChild(document.createTextNode(' ' + nick));
      nickBadge.classList.remove('hidden');
    } else {
      nickBadge.classList.add('hidden');
    }
  }

  function openLightbox(src, alt) {
    if (!lightbox || !lightboxImg) {
      return;
    }
    lastFocusedBeforeLightbox = document.activeElement;
    lightboxImg.src = src;
    lightboxImg.alt = alt || 'Illustration agrandie';
    lightbox.classList.remove('hidden');
    if (lightboxClose) {
      lightboxClose.focus();
    }
  }

  function closeLightbox() {
    if (!lightbox) {
      return;
    }
    lightbox.classList.add('hidden');
    if (lightboxImg) {
      lightboxImg.src = '';
    }
    if (lastFocusedBeforeLightbox && typeof lastFocusedBeforeLightbox.focus === 'function') {
      lastFocusedBeforeLightbox.focus();
      lastFocusedBeforeLightbox = null;
    }
  }

  if (lightboxClose) {
    lightboxClose.addEventListener('click', function (evt) {
      evt.stopPropagation();
      closeLightbox();
    });
  }
  if (lightbox) {
    lightbox.addEventListener('click', closeLightbox);
  }
  document.addEventListener('keydown', function (evt) {
    if (!lightbox || lightbox.classList.contains('hidden')) {
      return;
    }
    if (evt.key === 'Escape') {
      closeLightbox();
      return;
    }
    if (evt.key === 'Tab') {
      var focusables = Array.prototype.slice.call(
        lightbox.querySelectorAll('button:not([disabled]), [tabindex]:not([tabindex="-1"])')
      ).filter(function (node) { return node.offsetParent !== null; });
      if (!focusables.length) {
        evt.preventDefault();
        return;
      }
      if (evt.shiftKey && document.activeElement === focusables[0]) {
        evt.preventDefault();
        focusables[focusables.length - 1].focus();
      } else if (!evt.shiftKey && document.activeElement === focusables[focusables.length - 1]) {
        evt.preventDefault();
        focusables[0].focus();
      }
    }
  });

  function updateCountdownUI() {
    if (!timerBadge) {
      return;
    }
    if (!currentDeadlineMs || currentDeadlineMs <= 0) {
      timerBadge.classList.add('hidden');
      timerBadge.classList.remove('is-urgent');
      return;
    }
    var serverNow = Date.now() - serverClockOffsetMs;
    var remSec = Math.max(0, Math.ceil((currentDeadlineMs - serverNow) / 1000));
    var mins = Math.floor(remSec / 60);
    var secs = remSec % 60;
    var label = (mins > 0 ? mins + ':' + (secs < 10 ? '0' : '') : '') + (mins > 0 ? secs : remSec + ' s');
    clearEl(timerBadge);
    timerBadge.appendChild(svgIcon('clock', 14, 'btn-icon'));
    timerBadge.appendChild(document.createTextNode(' ' + label));
    timerBadge.classList.remove('hidden');
    timerBadge.classList.toggle('is-urgent', remSec <= 5);
  }

  function ensureCountdownLoop() {
    if (countdownIntervalId) {
      return;
    }
    countdownIntervalId = window.setInterval(updateCountdownUI, 250);
  }

  function stopPolling() {
    isStopped = true;
    if (pollTimerId) {
      window.clearTimeout(pollTimerId);
      pollTimerId = null;
    }
    if (countdownIntervalId) {
      window.clearInterval(countdownIntervalId);
      countdownIntervalId = null;
    }
    currentDeadlineMs = 0;
    updateCountdownUI();
  }

  // Écran 1 : Rejoindre
  function renderJoinScreen(errorMessage) {
    renderedScreenKey = 'join';
    activeQuestionId = null;
    activeQuestionCollectFn = null;
    currentDeadlineMs = 0;
    updateCountdownUI();
    updateNickBadge('');
    clearEl(rootEl);

    var card = el('section', 'card hero-card');
    card.style.marginTop = '16px';

    var badge = el('span', 'badge badge-live', 'Quiz en direct');
    badge.style.marginBottom = '12px';
    card.appendChild(badge);

    card.appendChild(el('h1', 'hero-title', sessionTitle || 'Rejoindre le quiz'));
    card.appendChild(el('p', 'muted hero-subtitle', 'Choisissez un pseudonyme pour participer depuis votre smartphone. Aucun compte requis, aucune note officielle.'));

    var errBox = el('div', 'alert alert-danger' + (errorMessage ? '' : ' hidden'), errorMessage || '');
    errBox.setAttribute('role', 'alert');
    card.appendChild(errBox);

    var form = el('form', 'landing-form');
    var group = el('div', 'form-group');
    var label = el('label', 'form-label', 'Votre pseudonyme');
    label.setAttribute('for', 'live-nickname-input');
    group.appendChild(label);

    var input = el('input', 'input code-input-lg');
    input.type = 'text';
    input.id = 'live-nickname-input';
    input.maxLength = 30;
    input.placeholder = 'Ex : Alex';
    input.autocomplete = 'nickname';
    input.required = true;
    input.style.textTransform = 'none';
    input.style.letterSpacing = 'normal';
    input.value = nickname || '';
    group.appendChild(input);
    group.appendChild(el('span', 'form-hint', 'Entre 2 et 30 caractères. Ce pseudo s\'affiche au tableau pendant la séance.'));
    form.appendChild(group);

    var submitBtn = el('button', 'btn btn-primary btn-block btn-lg');
    submitBtn.type = 'submit';
    submitBtn.appendChild(el('span', '', 'Rejoindre le quiz'));
    submitBtn.appendChild(svgIcon('arrow-right', 15, 'btn-icon'));
    form.appendChild(submitBtn);

    form.addEventListener('submit', function (evt) {
      evt.preventDefault();
      var nick = input.value.trim();
      if (nick.length < 2 || nick.length > 30) {
        errBox.textContent = 'Veuillez saisir un pseudonyme entre 2 et 30 caractères.';
        errBox.classList.remove('hidden');
        input.focus();
        return;
      }
      errBox.classList.add('hidden');
      submitBtn.disabled = true;

      fetch(joinUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({
          session_code: sessionCode,
          nickname: nick,
          participant_key: participantKey || ''
        })
      })
        .then(parseJsonResponse)
        .then(function (res) {
          if (!res.ok || !res.data || !res.data.ok) {
            throw new Error((res.data && res.data.error) || 'Impossible de rejoindre le quiz (HTTP ' + res.status + ').');
          }
          participantKey = String(res.data.participant_key || '');
          nickname = String(res.data.nickname || nick);
          saveSessionLocal(participantKey, nickname);
          updateNickBadge(nickname);
          isStopped = false;
          consecutivePollErrors = 0;
          updateReconnectUI();
          ensureCountdownLoop();
          pollOnce();
        })
        .catch(function (err) {
          submitBtn.disabled = false;
          errBox.textContent = err.message || 'Erreur réseau. Veuillez réessayer.';
          errBox.classList.remove('hidden');
        });
    });

    card.appendChild(form);
    rootEl.appendChild(card);
    if (!isCoarsePointer()) {
      input.focus();
    }
  }

  // Écran 2 : Salle d'attente
  function renderLobbyScreen(data) {
    var nick = (data.participant && data.participant.nickname) ? data.participant.nickname : nickname;
    var key = 'lobby:' + nick;
    if (renderedScreenKey === key) {
      return;
    }
    renderedScreenKey = key;
    activeQuestionId = null;
    activeQuestionCollectFn = null;
    currentDeadlineMs = 0;
    updateCountdownUI();
    clearEl(rootEl);

    var card = el('section', 'card live-wait-card');
    card.style.marginTop = '16px';
    var badge = el('span', 'badge badge-live', 'Connecté au quiz');
    badge.style.marginBottom = '12px';
    card.appendChild(badge);

    var title = el('h1', 'confirm-hero-title', 'Bienvenue ' + nick + ' !');
    card.appendChild(title);

    var sub = el('p', 'confirm-hero-subtitle');
    sub.style.marginTop = '10px';
    sub.appendChild(el('span', 'live-wait-pulse'));
    sub.appendChild(document.createTextNode('En attente du lancement par votre formateur...'));
    card.appendChild(sub);

    card.appendChild(el('div', 'confirm-next-box', 'Gardez cette page ouverte : la première question s\'affichera automatiquement dès le départ.'));
    rootEl.appendChild(card);
  }

  // Écran 3b : Réponse déjà envoyée (attente révélation)
  function renderSentScreen(qIndex, totalQ, answerDisplay) {
    var key = 'sent:' + activeQuestionId + ':' + (answerDisplay || '');
    if (renderedScreenKey === key) {
      return;
    }
    renderedScreenKey = key;
    activeQuestionCollectFn = null;
    clearEl(rootEl);

    var card = el('section', 'card live-sent-card');
    card.style.marginTop = '16px';
    var iconWrap = el('div', 'confirm-hero-icon');
    iconWrap.appendChild(svgIcon('check', 34, ''));
    card.appendChild(iconWrap);

    card.appendChild(el('h1', 'confirm-hero-title', 'Réponse envoyée !'));
    card.appendChild(el('p', 'confirm-hero-subtitle', 'En attente des autres participants et de la révélation par le formateur (question ' + (qIndex + 1) + ' / ' + totalQ + ').'));

    if (answerDisplay) {
      var box = el('div', 'confirm-next-box');
      box.appendChild(el('strong', '', 'Votre réponse : '));
      box.appendChild(document.createTextNode(answerDisplay));
      card.appendChild(box);
    }

    rootEl.appendChild(card);
  }

  // Construction des 10 widgets tactiles
  function buildQuestionWidget(q) {
    var qType = String(q.type || 'text');
    var options = q.options;
    var cfg = (q.config && typeof q.config === 'object') ? q.config : {};
    var wrap = el('div', 'live-widget-wrap');
    var collectFn = function () { return ''; };

    if (qType === 'single' || qType === 'multiple') {
      var list = el('div', 'option-list');
      var arr = Array.isArray(options) ? options : [];
      var inpType = qType === 'single' ? 'radio' : 'checkbox';
      var inpName = 'live_q_' + q.id;
      arr.forEach(function (optText, idx) {
        var lbl = el('label', 'option-item');
        var inp = el('input');
        inp.type = inpType;
        inp.name = inpName;
        inp.value = String(idx + 1);
        inp.addEventListener('change', function () {
          list.querySelectorAll('.option-item').forEach(function (item) {
            var c = item.querySelector('input');
            item.classList.toggle('is-selected', !!(c && c.checked));
          });
        });
        lbl.appendChild(inp);
        lbl.appendChild(el('span', '', String(optText)));
        list.appendChild(lbl);
      });
      wrap.appendChild(list);

      collectFn = function () {
        if (qType === 'single') {
          var checked = list.querySelector('input[type="radio"]:checked');
          return checked ? Number(checked.value) : null;
        }
        var vals = [];
        list.querySelectorAll('input[type="checkbox"]:checked').forEach(function (cb) {
          vals.push(Number(cb.value));
        });
        return vals;
      };
    } else if (qType === 'boolean') {
      var opts = Array.isArray(options) ? options : [];
      var trueTxt = (opts[0] && String(opts[0]).trim()) ? String(opts[0]) : 'Vrai';
      var falseTxt = (opts[1] && String(opts[1]).trim()) ? String(opts[1]) : 'Faux';
      var grid = el('div', 'boolean-grid');

      [
        { val: 1, label: trueTxt, cls: 'boolean-btn boolean-true' },
        { val: 2, label: falseTxt, cls: 'boolean-btn boolean-false' }
      ].forEach(function (item) {
        var lbl = el('label', item.cls);
        var inp = el('input', 'sr-only');
        inp.type = 'radio';
        inp.name = 'live_bool_' + q.id;
        inp.value = String(item.val);
        inp.addEventListener('change', function () {
          grid.querySelectorAll('.boolean-btn').forEach(function (b) {
            var c = b.querySelector('input');
            b.classList.toggle('is-selected', !!(c && c.checked));
          });
        });
        lbl.appendChild(inp);
        lbl.appendChild(el('span', '', item.label));
        grid.appendChild(lbl);
      });
      wrap.appendChild(grid);

      collectFn = function () {
        var checked = grid.querySelector('input[type="radio"]:checked');
        return checked ? Number(checked.value) : null;
      };
    } else if (qType === 'numeric') {
      var numRow = el('div', 'numeric-row');
      var numInp = el('input', 'input numeric-input');
      numInp.type = 'text';
      numInp.inputMode = 'decimal';
      numInp.placeholder = 'Ex : 42,5';
      numInp.autocomplete = 'off';
      numRow.appendChild(numInp);
      if (cfg.unit && String(cfg.unit).trim()) {
        numRow.appendChild(el('span', 'numeric-unit', String(cfg.unit).trim()));
      }
      wrap.appendChild(numRow);
      wrap.appendChild(el('span', 'form-hint', 'Virgule ou point accepté pour les décimales.'));
      collectFn = function () { return numInp.value.trim(); };
    } else if (qType === 'ordering') {
      var rawOpts = Array.isArray(options) ? options : [];
      var items = rawOpts.map(function (txt, idx) {
        return { origIdx: idx + 1, label: String(txt) };
      });
      if (items.length > 1) {
        var shuffled = shuffleArray(items);
        var sameOrder = shuffled.every(function (it, i) { return it.origIdx === i + 1; });
        if (sameOrder) {
          var t = shuffled[0];
          shuffled[0] = shuffled[1];
          shuffled[1] = t;
        }
        items = shuffled;
      }

      wrap.appendChild(el('p', 'form-hint', 'Utilisez les flèches pour remettre les éléments dans le bon ordre.'));
      var ol = el('ol', 'ordering-list');

      function refreshOrderUI() {
        var rows = Array.prototype.slice.call(ol.querySelectorAll('.ordering-item'));
        rows.forEach(function (row, idx) {
          var pos = row.querySelector('.ordering-pos');
          if (pos) {
            pos.textContent = String(idx + 1);
          }
          var up = row.querySelector('.ordering-btn-up');
          var down = row.querySelector('.ordering-btn-down');
          if (up) {
            up.disabled = idx === 0;
          }
          if (down) {
            down.disabled = idx === rows.length - 1;
          }
        });
      }

      items.forEach(function (item) {
        var li = el('li', 'ordering-item');
        li.setAttribute('data-option-index', String(item.origIdx));
        li.appendChild(el('span', 'ordering-pos', '1'));
        li.appendChild(el('span', 'ordering-text', item.label));

        var actions = el('div', 'ordering-actions');
        var upBtn = el('button', 'btn btn-secondary btn-sm ordering-btn ordering-btn-up', '↑');
        upBtn.type = 'button';
        upBtn.setAttribute('aria-label', 'Monter ' + item.label);
        upBtn.addEventListener('click', function () {
          if (li.previousElementSibling) {
            ol.insertBefore(li, li.previousElementSibling);
            refreshOrderUI();
          }
        });

        var downBtn = el('button', 'btn btn-secondary btn-sm ordering-btn ordering-btn-down', '↓');
        downBtn.type = 'button';
        downBtn.setAttribute('aria-label', 'Descendre ' + item.label);
        downBtn.addEventListener('click', function () {
          if (li.nextElementSibling) {
            ol.insertBefore(li.nextElementSibling, li);
            refreshOrderUI();
          }
        });

        actions.appendChild(upBtn);
        actions.appendChild(downBtn);
        li.appendChild(actions);
        ol.appendChild(li);
      });
      refreshOrderUI();
      wrap.appendChild(ol);

      collectFn = function () {
        var order = [];
        ol.querySelectorAll('.ordering-item').forEach(function (row) {
          order.push(Number(row.getAttribute('data-option-index')));
        });
        return order;
      };
    } else if (qType === 'matching') {
      var leftArr = (options && Array.isArray(options.left)) ? options.left : [];
      var rightArr = (options && Array.isArray(options.right)) ? options.right : [];
      var rightIndexed = rightArr.map(function (txt, idx) {
        return { rIdx: idx + 1, label: String(txt) };
      });
      if (rightIndexed.length > 1) {
        rightIndexed = shuffleArray(rightIndexed);
      }

      var mGrid = el('div', 'matching-grid');
      leftArr.forEach(function (leftText, lPos) {
        var lIdx = lPos + 1;
        var row = el('div', 'matching-row');
        var leftDiv = el('div', 'matching-left');
        leftDiv.appendChild(el('span', 'matching-index', String(lIdx)));
        leftDiv.appendChild(el('span', '', String(leftText)));
        row.appendChild(leftDiv);
        var arrow = el('span', 'matching-arrow', '→');
        arrow.setAttribute('aria-hidden', 'true');
        row.appendChild(arrow);

        var sel = el('select', 'select matching-select');
        sel.setAttribute('data-left-index', String(lIdx));
        sel.setAttribute('aria-label', 'Correspondance pour ' + String(leftText));
        var emptyOpt = el('option', '', '— Choisir —');
        emptyOpt.value = '';
        sel.appendChild(emptyOpt);
        rightIndexed.forEach(function (rItem) {
          var opt = el('option', '', rItem.label);
          opt.value = String(rItem.rIdx);
          sel.appendChild(opt);
        });
        row.appendChild(sel);
        mGrid.appendChild(row);
      });
      wrap.appendChild(mGrid);

      collectFn = function () {
        var map = {};
        mGrid.querySelectorAll('.matching-select').forEach(function (sel) {
          var lIdx = sel.getAttribute('data-left-index');
          if (lIdx && sel.value !== '') {
            map[String(lIdx)] = Number(sel.value);
          }
        });
        return map;
      };
    } else if (qType === 'fill_blanks') {
      var promptStr = String(q.prompt || '');
      var hints = Array.isArray(options) ? options : [];
      var markerRe = /(\{\{blank\}\}|\[\[[^\]]+\]\]|_{3,})/gi;
      var parts = promptStr.split(markerRe);
      var blankIdx = 0;
      var inputs = [];

      if (parts.length > 1) {
        var box = el('div', 'fill-blanks-prompt');
        parts.forEach(function (part) {
          if (/^(\{\{blank\}\}|\[\[[^\]]+\]\]|_{3,})$/i.test(part)) {
            var hint = (hints[blankIdx] && String(hints[blankIdx]).trim()) ? String(hints[blankIdx]).trim() : ('Trou ' + (blankIdx + 1));
            var bInp = el('input', 'blank-input');
            bInp.type = 'text';
            bInp.autocomplete = 'off';
            bInp.placeholder = hint;
            bInp.setAttribute('aria-label', 'Trou ' + (blankIdx + 1));
            inputs.push(bInp);
            box.appendChild(bInp);
            blankIdx++;
          } else if (part) {
            box.appendChild(document.createTextNode(part));
          }
        });
        wrap.appendChild(box);
      } else {
        var cnt = Math.max(1, hints.length);
        var listBox = el('div', 'fill-blanks-list');
        for (var bi = 0; bi < cnt; bi++) {
          var grp = el('div', 'form-group');
          var lblTxt = 'Réponse #' + (bi + 1) + (hints[bi] ? ' (' + hints[bi] + ')' : '');
          grp.appendChild(el('label', 'form-label', lblTxt));
          var blkInp = el('input', 'input');
          blkInp.type = 'text';
          blkInp.autocomplete = 'off';
          blkInp.placeholder = 'Votre réponse...';
          inputs.push(blkInp);
          grp.appendChild(blkInp);
          listBox.appendChild(grp);
        }
        wrap.appendChild(listBox);
      }

      collectFn = function () {
        return inputs.map(function (inp) { return inp.value; });
      };
    } else if (qType === 'open') {
      var maxChars = Number(cfg.max_chars || 0);
      var ta = el('textarea', 'textarea open-textarea');
      ta.rows = 5;
      ta.placeholder = 'Écrivez votre idée ou votre réponse...';
      if (maxChars > 0) {
        ta.maxLength = maxChars;
      }
      wrap.appendChild(ta);

      var counterRow = el('div', 'open-counter-row');
      counterRow.appendChild(el('span', 'form-hint', 'Votre réponse sera affichée anonymement au tableau.'));
      var counter = el('span', 'char-counter', maxChars > 0 ? ('0 / ' + maxChars) : '0 caractère');
      ta.addEventListener('input', function () {
        var len = ta.value.length;
        counter.textContent = maxChars > 0 ? (len + ' / ' + maxChars) : (len + ' caractère' + (len > 1 ? 's' : ''));
        counter.classList.toggle('is-near-limit', maxChars > 0 && len >= maxChars * 0.9);
        counter.classList.toggle('is-at-limit', maxChars > 0 && len >= maxChars);
      });
      counterRow.appendChild(counter);
      wrap.appendChild(counterRow);

      collectFn = function () { return ta.value; };
    } else if (qType === 'hotspot') {
      var hsCoords = null;
      if (q.image_url) {
        var stage = el('div', 'hotspot-stage');
        var toolbar = el('div', 'hotspot-toolbar');
        toolbar.appendChild(el('span', 'form-hint', 'Touchez ou cliquez sur l\'image pour placer votre repère.'));
        var actionsRow = el('div', 'actions-inline');
        var coordBadge = el('span', 'badge badge-gray hidden', '');
        var zoomBtn = el('button', 'btn btn-secondary btn-sm', 'Agrandir');
        zoomBtn.type = 'button';
        zoomBtn.addEventListener('click', function () { openLightbox(q.image_url, 'Illustration agrandie'); });
        var clearBtn = el('button', 'btn btn-secondary btn-sm', 'Effacer');
        clearBtn.type = 'button';
        clearBtn.disabled = true;
        actionsRow.appendChild(coordBadge);
        actionsRow.appendChild(zoomBtn);
        actionsRow.appendChild(clearBtn);
        toolbar.appendChild(actionsRow);
        stage.appendChild(toolbar);

        var outer = el('div', 'hotspot-img-outer');
        var imgWrap = el('div', 'hotspot-img-wrap');
        var img = el('img', 'hotspot-image');
        img.src = q.image_url;
        img.alt = 'Zone interactive';
        img.draggable = false;
        var pin = el('div', 'hotspot-pin hidden');
        img.addEventListener('click', function (evt) {
          var rect = img.getBoundingClientRect();
          if (!rect.width || !rect.height) {
            return;
          }
          var x = Math.max(0, Math.min(100, Math.round(((evt.clientX - rect.left) / rect.width) * 10000) / 100));
          var y = Math.max(0, Math.min(100, Math.round(((evt.clientY - rect.top) / rect.height) * 10000) / 100));
          hsCoords = { x: x, y: y };
          pin.style.left = x + '%';
          pin.style.top = y + '%';
          pin.classList.remove('hidden');
          coordBadge.textContent = formatNumberFr(x) + ' %, ' + formatNumberFr(y) + ' %';
          coordBadge.classList.remove('hidden');
          clearBtn.disabled = false;
        });
        clearBtn.addEventListener('click', function () {
          hsCoords = null;
          pin.classList.add('hidden');
          coordBadge.classList.add('hidden');
          clearBtn.disabled = true;
        });
        imgWrap.appendChild(img);
        imgWrap.appendChild(pin);
        outer.appendChild(imgWrap);
        stage.appendChild(outer);
        wrap.appendChild(stage);
      } else {
        wrap.appendChild(el('div', 'alert alert-warning', 'Aucune image associée à cette question.'));
      }

      collectFn = function () { return hsCoords; };
    } else {
      var txtInp = el('input', 'input');
      txtInp.type = 'text';
      txtInp.placeholder = 'Saisissez votre réponse...';
      txtInp.autocomplete = 'off';
      wrap.appendChild(txtInp);
      collectFn = function () { return txtInp.value; };
    }

    return { node: wrap, collect: collectFn };
  }

  function hasNonEmptyAnswer(qType, answer) {
    if (answer === null || answer === undefined) {
      return false;
    }
    if (qType === 'single' || qType === 'boolean') {
      return Number(answer) >= 1;
    }
    if (qType === 'multiple') {
      return Array.isArray(answer) && answer.length > 0;
    }
    if (qType === 'ordering') {
      return Array.isArray(answer) && answer.length > 0;
    }
    if (qType === 'matching') {
      return typeof answer === 'object' && Object.keys(answer).length > 0;
    }
    if (qType === 'fill_blanks') {
      return Array.isArray(answer) && answer.some(function (s) { return String(s || '').trim() !== ''; });
    }
    if (qType === 'hotspot') {
      return typeof answer === 'object' && typeof answer.x === 'number' && typeof answer.y === 'number';
    }
    return String(answer).trim() !== '';
  }

  // Écran 3 : Question ouverte
  function renderQuestionScreen(data) {
    var q = data.current_question;
    if (!q) {
      renderLobbyScreen(data);
      return;
    }
    var qIndex = Number(data.question_index || 0);
    var totalQ = Number(data.total_questions || 1);

    if ((data.my_answer && data.my_answer.submitted) || submittedForQuestionId === q.id) {
      var disp = (data.my_answer && data.my_answer.answer_display) ? data.my_answer.answer_display : submittedDisplayCache;
      activeQuestionId = q.id;
      renderSentScreen(qIndex, totalQ, disp);
      return;
    }

    // Ne PAS re-render si on est déjà sur la même question (conserve le brouillon !)
    if (renderedScreenKey === 'question:' + q.id && activeQuestionId === q.id) {
      return;
    }

    renderedScreenKey = 'question:' + q.id;
    activeQuestionId = q.id;
    activeQuestionObj = q;
    clearEl(rootEl);

    var card = el('section', 'card');
    card.style.marginTop = '12px';

    var meta = el('div', 'question-meta-header');
    var leftBadges = el('div', 'actions-inline');
    leftBadges.appendChild(el('span', 'badge badge-live', 'Question ' + (qIndex + 1) + ' / ' + totalQ));
    if (q.points) {
      var pVal = Number(q.points);
      leftBadges.appendChild(el('span', 'points-chip', formatNumberFr(pVal) + (pVal > 1 ? ' pts' : ' pt')));
    }
    meta.appendChild(leftBadges);
    card.appendChild(meta);

    if (q.type !== 'fill_blanks') {
      card.appendChild(el('div', 'question-prompt', q.prompt || ''));
    }

    if (q.attachment_url) {
      var att = el('a', 'attachment-download-card');
      att.href = q.attachment_url;
      att.setAttribute('download', q.attachment_name || '');
      var fname = String(q.attachment_name || 'Fichier');
      var dotPos = fname.lastIndexOf('.');
      var ext = dotPos !== -1 ? fname.slice(dotPos + 1).toUpperCase() : 'FICHIER';
      att.appendChild(el('span', 'attachment-ext-badge', ext));
      var info = el('span', 'attachment-download-info');
      info.appendChild(el('span', 'attachment-download-name', fname));
      info.appendChild(el('span', 'attachment-download-hint', 'Appuyez pour télécharger le fichier'));
      att.appendChild(info);
      att.appendChild(svgIcon('download', 16, 'btn-icon'));
      card.appendChild(att);
    }

    if (q.image_url && q.type !== 'hotspot') {
      var imgWrap = el('div', 'question-image-wrap');
      var img = el('img', 'question-image-thumb');
      img.src = q.image_url;
      img.alt = 'Illustration de la question';
      img.addEventListener('click', function () {
        openLightbox(q.image_url, 'Illustration agrandie');
      });
      imgWrap.appendChild(img);
      imgWrap.appendChild(el('span', 'question-image-hint', 'Cliquez sur l\'image pour l\'agrandir'));
      card.appendChild(imgWrap);
    }

    var built = buildQuestionWidget(q);
    activeQuestionCollectFn = built.collect;
    card.appendChild(built.node);

    var errBox = el('div', 'alert alert-danger hidden', '');
    errBox.setAttribute('role', 'alert');
    errBox.style.marginTop = '14px';
    activeErrorBox = errBox;
    card.appendChild(errBox);

    var btnWrap = el('div', 'exam-nav-actions');
    var submitBtn = el('button', 'btn btn-success btn-block btn-lg');
    submitBtn.type = 'button';
    submitBtn.appendChild(svgIcon('send', 16, 'btn-icon'));
    submitBtn.appendChild(el('span', '', 'Envoyer ma réponse'));
    activeSubmitBtn = submitBtn;

    submitBtn.addEventListener('click', function () {
      sendCurrentAnswer();
    });

    btnWrap.appendChild(submitBtn);
    card.appendChild(btnWrap);
    rootEl.appendChild(card);
  }

  function sendCurrentAnswer() {
    if (isSendingAnswer || !activeQuestionObj || !activeQuestionCollectFn) {
      return;
    }
    var answerVal = activeQuestionCollectFn();
    if (!hasNonEmptyAnswer(activeQuestionObj.type, answerVal)) {
      if (activeErrorBox) {
        activeErrorBox.textContent = 'Veuillez saisir ou sélectionner une réponse avant d\'envoyer.';
        activeErrorBox.classList.remove('hidden');
      }
      return;
    }

    isSendingAnswer = true;
    if (activeErrorBox) {
      activeErrorBox.classList.add('hidden');
    }
    if (activeSubmitBtn) {
      activeSubmitBtn.disabled = true;
    }

    var sentQid = activeQuestionObj.id;
    fetch(answerUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        session_code: sessionCode,
        participant_key: participantKey,
        question_id: sentQid,
        answer: answerVal
      })
    })
      .then(parseJsonResponse)
      .then(function (res) {
        isSendingAnswer = false;
        if (!res.ok || !res.data || !res.data.ok) {
          var fallbackMsg = res.status >= 500
            ? 'Erreur temporaire du serveur (HTTP ' + res.status + '). Réessayez.'
            : 'Erreur lors de l\'envoi de la réponse.';
          throw new Error((res.data && res.data.error) || fallbackMsg);
        }
        submittedForQuestionId = sentQid;
        submittedDisplayCache = String(res.data.answer_display || '');
        pollOnce();
      })
      .catch(function (err) {
        isSendingAnswer = false;
        if (activeSubmitBtn) {
          activeSubmitBtn.disabled = false;
        }
        if (activeErrorBox) {
          activeErrorBox.textContent = err.message || 'Impossible d\'envoyer votre réponse. Réessayez.';
          activeErrorBox.classList.remove('hidden');
        }
      });
  }

  // Écran 4 : Révélation synchronisée
  function renderRevealScreen(data) {
    var q = data.current_question || {};
    var rev = data.reveal || {};
    var myRes = rev.my_result || null;
    var participant = data.participant || {};
    var key = 'reveal:' + (q.id || '') + ':' + (myRes ? String(myRes.live_points) : '');
    if (renderedScreenKey === key) {
      return;
    }
    renderedScreenKey = key;
    activeQuestionCollectFn = null;
    currentDeadlineMs = 0;
    updateCountdownUI();
    closeLightbox();
    clearEl(rootEl);

    var isGamified = !!(data.session && data.session.gamified);
    var bannerClass = 'live-reveal-banner ';
    var bannerIcon = 'clock';
    var bannerTitle = 'Réponse enregistrée';

    if (!myRes || !myRes.answered) {
      bannerClass += 'is-neutral';
      bannerIcon = 'clock';
      bannerTitle = 'Temps écoulé — aucune réponse envoyée';
    } else if (myRes.needs_manual || q.type === 'open') {
      bannerClass += 'is-neutral';
      bannerIcon = 'check';
      bannerTitle = 'Réponse partagée avec le groupe';
    } else if (myRes.is_correct) {
      bannerClass += 'is-correct';
      bannerIcon = 'check';
      bannerTitle = 'Bonne réponse !';
    } else if (myRes.is_partial) {
      bannerClass += 'is-partial';
      bannerIcon = 'alert';
      bannerTitle = 'Réponse partiellement correcte';
    } else {
      bannerClass += 'is-wrong';
      bannerIcon = 'x-circle';
      bannerTitle = 'Pas tout à fait !';
    }

    var card = el('section', 'card');
    card.style.marginTop = '12px';

    var banner = el('div', bannerClass);
    var iconEl = el('div');
    iconEl.style.marginBottom = '6px';
    iconEl.appendChild(svgIcon(bannerIcon, 34, ''));
    banner.appendChild(iconEl);
    banner.appendChild(el('h1', 'confirm-hero-title', bannerTitle));

    if (isGamified && myRes && q.type !== 'open') {
      var statsRow = el('div', 'confirm-meta-pills');
      statsRow.appendChild(el('span', 'confirm-pill', '+' + (Number(myRes.live_points) || 0) + ' pts'));
      statsRow.appendChild(el('span', 'confirm-pill', 'Total : ' + (Number(participant.total_points) || 0) + ' pts'));
      if (Number(participant.current_streak) >= 2) {
        var streakPill = el('span', 'confirm-pill is-amber');
        streakPill.appendChild(svgIcon('flame', 14, 'btn-icon'));
        streakPill.appendChild(document.createTextNode(' Série de ' + participant.current_streak));
        statsRow.appendChild(streakPill);
      }
      banner.appendChild(statsRow);
    }

    card.appendChild(banner);

    var ansGrid = el('div', 'feedback-answer-grid');
    if (myRes && myRes.answered && myRes.answer_display) {
      var myBox = el('div', 'feedback-answer-box');
      myBox.appendChild(el('span', 'feedback-label', 'Votre réponse'));
      myBox.appendChild(el('div', '', String(myRes.answer_display)));
      ansGrid.appendChild(myBox);
    }
    if (rev.correct_display && String(rev.correct_display).trim() !== '' && q.type !== 'open') {
      var expBox = el('div', 'feedback-answer-box is-expected');
      expBox.appendChild(el('span', 'feedback-label', 'Réponse attendue'));
      expBox.appendChild(el('div', '', String(rev.correct_display)));
      ansGrid.appendChild(expBox);
    }
    if (ansGrid.children.length > 0) {
      card.appendChild(ansGrid);
    }

    if (rev.explanation && String(rev.explanation).trim() !== '') {
      var exDiv = el('div', 'live-explanation-box');
      exDiv.appendChild(el('strong', '', 'À retenir : '));
      exDiv.appendChild(document.createTextNode(String(rev.explanation)));
      card.appendChild(exDiv);
    }

    var waitNote = el('p', 'form-hint', 'En attente de la question suivante...');
    waitNote.style.textAlign = 'center';
    waitNote.style.marginTop = '16px';
    card.appendChild(waitNote);

    rootEl.appendChild(card);
  }

  // Écran 5 : Fin du quiz
  function renderFinishedScreen(data) {
    var sum = data.my_summary || {};
    var isGamified = !!(data.session && data.session.gamified);
    renderedScreenKey = 'finished';
    activeQuestionCollectFn = null;
    stopPolling();
    clearEl(rootEl);

    var card = el('section', 'card confirm-hero');
    card.style.marginTop = '16px';

    var iconWrap = el('div', 'confirm-hero-icon');
    iconWrap.appendChild(svgIcon('award', 34, ''));
    card.appendChild(iconWrap);

    var nick = (data.participant && data.participant.nickname) ? data.participant.nickname : nickname;
    card.appendChild(el('h1', 'confirm-hero-title', 'Bravo ' + nick + ', quiz terminé !'));
    card.appendChild(el('p', 'confirm-hero-subtitle', 'Merci d\'avoir participé à cette séance d\'entraînement pour « ' + sessionTitle + ' ».'));

    var pills = el('div', 'confirm-meta-pills');
    pills.appendChild(el('span', 'confirm-pill', (sum.correct_count || 0) + ' / ' + (sum.total_questions || 0) + ' bonnes réponses'));
    pills.appendChild(el('span', 'confirm-pill', (sum.answered_count || 0) + ' question' + ((sum.answered_count || 0) > 1 ? 's' : '') + ' traitée' + ((sum.answered_count || 0) > 1 ? 's' : '')));
    if (isGamified) {
      pills.appendChild(el('span', 'confirm-pill is-amber', (sum.total_points || 0) + ' points'));
      if (sum.rank) {
        pills.appendChild(el('span', 'confirm-pill', 'Rang ' + sum.rank + ' / ' + (sum.total_participants || 1)));
      }
    }
    card.appendChild(pills);

    var actions = el('div', 'confirm-actions');
    var homeLink = el('a', 'btn btn-primary btn-sm');
    homeLink.href = '/index.php';
    homeLink.appendChild(el('span', '', 'Rejoindre un autre quiz'));
    homeLink.appendChild(svgIcon('arrow-right', 14, 'btn-icon'));
    actions.appendChild(homeLink);
    card.appendChild(actions);

    rootEl.appendChild(card);
  }

  function renderKickedScreen() {
    clearSessionLocal();
    participantKey = '';
    stopPolling();
    renderedScreenKey = 'kicked';
    activeQuestionId = null;
    updateNickBadge('');
    clearEl(rootEl);

    var card = el('section', 'card confirm-hero is-pending');
    card.style.marginTop = '16px';
    var iconWrap = el('div', 'confirm-hero-icon');
    iconWrap.appendChild(svgIcon('alert', 34, ''));
    card.appendChild(iconWrap);
    card.appendChild(el('h1', 'confirm-hero-title', 'Participation retirée'));
    card.appendChild(el('p', 'confirm-hero-subtitle', 'Le formateur a retiré ce pseudonyme de la session. Vous pouvez rejoindre à nouveau en choisissant un autre pseudonyme.'));

    var actions = el('div', 'confirm-actions');
    var rejoinBtn = el('button', 'btn btn-primary btn-sm', 'Choisir un autre pseudonyme');
    rejoinBtn.type = 'button';
    rejoinBtn.addEventListener('click', function () {
      nickname = '';
      renderJoinScreen('');
    });
    actions.appendChild(rejoinBtn);
    card.appendChild(actions);
    rootEl.appendChild(card);
  }

  function scheduleNextPoll() {
    if (isStopped) {
      return;
    }
    if (pollTimerId) {
      window.clearTimeout(pollTimerId);
    }
    var delay;
    if (consecutivePollErrors > 0) {
      var stepIdx = Math.min(consecutivePollErrors - 1, POLL_BACKOFF_STEPS.length - 1);
      delay = POLL_BACKOFF_STEPS[stepIdx];
    } else {
      delay = document.hidden ? POLL_HIDDEN_MS : POLL_BASE_MS;
    }
    pollTimerId = window.setTimeout(pollOnce, delay);
  }

  function pollOnce() {
    if (isStopped || !participantKey) {
      return;
    }
    var url = pollUrl + '?session=' + encodeURIComponent(sessionCode) + '&key=' + encodeURIComponent(participantKey);
    fetch(url, {
      method: 'GET',
      cache: 'no-store',
      credentials: 'same-origin'
    })
      .then(function (resp) {
        if (resp.status === 404 || resp.status === 403) {
          consecutivePollErrors = 0;
          updateReconnectUI();
          clearSessionLocal();
          participantKey = '';
          renderJoinScreen('Votre session précédente n\'est plus active. Merci de vous reconnecter.');
          return null;
        }
        return parseJsonResponse(resp);
      })
      .then(function (res) {
        if (!res) {
          return;
        }
        if (!res.ok || !res.data || !res.data.ok) {
          consecutivePollErrors++;
          updateReconnectUI();
          scheduleNextPoll();
          return;
        }
        consecutivePollErrors = 0;
        updateReconnectUI();
        var data = res.data;
        if (data.kicked) {
          renderKickedScreen();
          return;
        }

        if (typeof data.server_now_ms === 'number') {
          serverClockOffsetMs = Date.now() - data.server_now_ms;
        }
        currentDeadlineMs = (data.state === 'question' && data.deadline_ms) ? Number(data.deadline_ms) : 0;
        updateCountdownUI();

        if (data.participant && data.participant.nickname) {
          nickname = String(data.participant.nickname);
          updateNickBadge(nickname);
        }

        var st = String(data.state || 'lobby');
        if (st === 'lobby') {
          renderLobbyScreen(data);
        } else if (st === 'question') {
          renderQuestionScreen(data);
        } else if (st === 'reveal') {
          renderRevealScreen(data);
        } else if (st === 'finished') {
          renderFinishedScreen(data);
          return;
        }
        scheduleNextPoll();
      })
      .catch(function () {
        consecutivePollErrors++;
        updateReconnectUI();
        scheduleNextPoll();
      });
  }

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && !isStopped && participantKey) {
      if (pollTimerId) {
        window.clearTimeout(pollTimerId);
        pollTimerId = null;
      }
      pollOnce();
    }
  });

  // Initialisation / reconnexion auto sur F5
  var saved = readSessionLocal();
  if (saved) {
    participantKey = saved.participant_key;
    nickname = saved.nickname;
    updateNickBadge(nickname);
    ensureCountdownLoop();
    pollOnce();
  } else if (!isActiveInitially || initialState === 'finished') {
    // Le fallback SSR courtois déjà rendu dans live.php reste affiché
    return;
  } else {
    renderJoinScreen('');
  }
})();
