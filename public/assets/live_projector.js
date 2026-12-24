(() => {
  'use strict';

  const cfgEl = document.getElementById('live-projector-config');
  if (!cfgEl) return;
  const CFG = JSON.parse(cfgEl.textContent || '{}');

  const SVG_NS = 'http://www.w3.org/2000/svg';
  const POLL_ACTIVE_MS = 1500;
  const POLL_HIDDEN_MS = 3000;
  const POLL_BACKOFF_STEPS = [1500, 3000, 5000];

  let currentState = null;
  let serverOffsetMs = 0;
  let pollTimer = null;
  let timerTick = null;
  let isSendingControl = false;
  let consecutivePollErrors = 0;

  async function parseJsonResponse(res) {
    const txt = await res.text();
    let data = null;
    if (txt) {
      try {
        data = JSON.parse(txt);
      } catch (_) {
        data = null;
      }
    }
    return { ok: res.ok, status: res.status, data };
  }

  function showToast(msg) {
    const t = el('div', 'app-toast', msg);
    t.setAttribute('role', 'status');
    document.body.appendChild(t);
    setTimeout(() => { if (t.parentNode) t.parentNode.removeChild(t); }, 2200);
  }

  function fallbackCopyText(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (_) { ok = false; }
    ta.remove();
    return ok;
  }

  const els = {
    alert: document.getElementById('proj-alert'),
    progressBadge: document.getElementById('proj-progress-badge'),
    participantsBadge: document.getElementById('proj-participants-badge'),
    timerPill: document.getElementById('proj-timer-pill'),
    timerText: document.getElementById('proj-timer-text'),
    viewLobby: document.getElementById('proj-view-lobby'),
    viewQuestion: document.getElementById('proj-view-question'),
    viewFinished: document.getElementById('proj-view-finished'),
    qrWrap: document.getElementById('proj-qr-wrap'),
    qrCanvas: document.getElementById('proj-qr-canvas'),
    qrLightbox: document.getElementById('proj-qr-lightbox'),
    qrLightboxCanvas: document.getElementById('proj-qr-lightbox-canvas'),
    copyBtn: document.getElementById('proj-btn-copy-url'),
    copyLabel: document.getElementById('proj-btn-copy-label'),
    lobbyCount: document.getElementById('proj-lobby-count'),
    lobbyEmpty: document.getElementById('proj-lobby-empty'),
    lobbyChips: document.getElementById('proj-lobby-chips'),
    qNumber: document.getElementById('proj-q-number'),
    qType: document.getElementById('proj-q-type'),
    qAttBadge: document.getElementById('proj-q-attachment-badge'),
    qAttText: document.getElementById('proj-q-attachment-text'),
    stateRevealBadge: document.getElementById('proj-state-reveal-badge'),
    qPrompt: document.getElementById('proj-q-prompt'),
    qMediaWrap: document.getElementById('proj-q-media-wrap'),
    qImage: document.getElementById('proj-q-image'),
    counterSection: document.getElementById('proj-counter-section'),
    counterText: document.getElementById('proj-counter-text'),
    counterFill: document.getElementById('proj-counter-fill'),
    qChipsWrap: document.getElementById('proj-q-chips-wrap'),
    qChips: document.getElementById('proj-q-chips'),
    aggArea: document.getElementById('proj-aggregation-area'),
    expectedBox: document.getElementById('proj-expected-box'),
    explanationBox: document.getElementById('proj-explanation-box'),
    revealPodium: document.getElementById('proj-reveal-podium'),
    revealPodiumGrid: document.getElementById('proj-reveal-podium-grid'),
    finalPodiumWrap: document.getElementById('proj-final-podium-wrap'),
    finalPodiumGrid: document.getElementById('proj-final-podium-grid'),
    summaryTbody: document.getElementById('proj-summary-tbody'),
    btnRestart: document.getElementById('proj-btn-restart'),
    dockStart: document.getElementById('dock-btn-start'),
    dockReveal: document.getElementById('dock-btn-reveal'),
    dockAddTime: document.getElementById('dock-btn-add-time'),
    dockToggleVotes: document.getElementById('dock-btn-toggle-votes'),
    dockToggleVotesLabel: document.getElementById('dock-toggle-votes-label'),
    dockNext: document.getElementById('dock-btn-next'),
    dockNextLabel: document.getElementById('dock-next-label'),
    dockFinish: document.getElementById('dock-btn-finish'),
    dockFullscreen: document.getElementById('dock-btn-fullscreen'),
  };

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function svgEl(tag, attrs) {
    const node = document.createElementNS(SVG_NS, tag);
    Object.keys(attrs || {}).forEach((k) => node.setAttribute(k, String(attrs[k])));
    return node;
  }

  function clearNode(node) {
    while (node && node.firstChild) node.removeChild(node.firstChild);
  }

  function makeIcon(name, size) {
    const sz = size || 14;
    const svg = svgEl('svg', {
      class: 'btn-icon',
      width: sz,
      height: sz,
      viewBox: '0 0 24 24',
      fill: 'none',
      stroke: 'currentColor',
      'stroke-width': 2,
      'stroke-linecap': 'round',
      'stroke-linejoin': 'round',
      'aria-hidden': 'true',
    });
    if (name === 'x') {
      svg.appendChild(svgEl('line', { x1: 18, y1: 6, x2: 6, y2: 18 }));
      svg.appendChild(svgEl('line', { x1: 6, y1: 6, x2: 18, y2: 18 }));
    } else if (name === 'check') {
      svg.appendChild(svgEl('polyline', { points: '20 6 9 17 4 12' }));
    }
    return svg;
  }

  function typeLabel(type) {
    const map = {
      single: 'QCU',
      multiple: 'QCM',
      text: 'Réponse courte',
      boolean: 'Vrai / Faux',
      numeric: 'Numérique',
      ordering: 'Classement',
      matching: 'Appariement',
      fill_blanks: 'Texte à trous',
      open: 'Question ouverte',
      hotspot: 'Zone cliquable',
    };
    return map[type] || type;
  }

  function showError(msg) {
    if (!els.alert) return;
    if (!msg) {
      els.alert.classList.add('hidden');
      els.alert.textContent = '';
      return;
    }
    els.alert.textContent = msg;
    els.alert.classList.remove('hidden');
  }

  function initQr() {
    if (!els.qrCanvas || !window.LocalQRCode || !CFG.joinUrl) return;
    try {
      window.LocalQRCode.renderToCanvas(els.qrCanvas, CFG.joinUrl, { size: 280, quietZone: 4 });
    } catch (err) {
      showError('Impossible de générer le QR code : ' + err.message);
      return;
    }

    function openQrLightbox() {
      if (!els.qrLightbox || !els.qrLightboxCanvas) return;
      const size = Math.max(300, Math.min(window.innerWidth - 64, window.innerHeight - 170, 720));
      try {
        window.LocalQRCode.renderToCanvas(els.qrLightboxCanvas, CFG.joinUrl, { size, quietZone: 4 });
        els.qrLightbox.classList.remove('hidden');
      } catch (err) {
        showError('Impossible d\'agrandir le QR code : ' + err.message);
      }
    }
    function closeQrLightbox() {
      if (els.qrLightbox) els.qrLightbox.classList.add('hidden');
    }

    if (els.qrWrap) {
      els.qrWrap.addEventListener('click', openQrLightbox);
      els.qrWrap.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          e.stopPropagation();
          openQrLightbox();
        }
      });
    } else {
      els.qrCanvas.addEventListener('click', openQrLightbox);
    }
    if (els.qrLightbox) {
      els.qrLightbox.addEventListener('click', closeQrLightbox);
    }
  }

  function initTooltips() {
    if (window.__appTooltipInit) return;
    window.__appTooltipInit = true;
    const tip = el('div', 'app-tooltip');
    tip.setAttribute('role', 'tooltip');
    document.body.appendChild(tip);
    let current = null;

    function hide() {
      current = null;
      tip.classList.remove('is-visible');
    }
    function show(target) {
      const title = target.getAttribute('data-tooltip-title');
      const body = target.getAttribute('data-tooltip');
      if (!title && !body) return hide();
      current = target;
      clearNode(tip);
      if (title) tip.appendChild(el('span', 'app-tooltip-title', title));
      if (body) tip.appendChild(el('span', 'app-tooltip-body', body));
      tip.classList.add('is-visible');
      const r = target.getBoundingClientRect();
      const tr = tip.getBoundingClientRect();
      const left = Math.max(8, Math.min(window.innerWidth - tr.width - 8, r.left + r.width / 2 - tr.width / 2));
      let top = r.top - tr.height - 8;
      if (top < 8) top = r.bottom + 8;
      tip.style.left = Math.round(left) + 'px';
      tip.style.top = Math.round(top) + 'px';
    }
    document.addEventListener('mouseover', (e) => {
      const t = e.target.closest ? e.target.closest('[data-tooltip], [data-tooltip-title]') : null;
      if (t && t !== current) show(t);
    });
    document.addEventListener('mouseout', (e) => {
      if (!current) return;
      if (e.relatedTarget && current.contains && current.contains(e.relatedTarget)) return;
      const t = e.target.closest ? e.target.closest('[data-tooltip], [data-tooltip-title]') : null;
      if (t === current) hide();
    });
    document.addEventListener('focusin', (e) => {
      const t = e.target.closest ? e.target.closest('[data-tooltip], [data-tooltip-title]') : null;
      if (t) show(t);
    });
    document.addEventListener('focusout', hide);
    window.addEventListener('scroll', hide, true);
    window.addEventListener('resize', hide);
  }

  function formatMmSs(totalSec) {
    const s = Math.max(0, Math.ceil(totalSec));
    const m = Math.floor(s / 60);
    const rem = s % 60;
    return String(m).padStart(2, '0') + ':' + String(rem).padStart(2, '0');
  }

  function updateTimerDisplay() {
    if (!currentState || currentState.state !== 'question' || !currentState.deadline_ms) {
      els.timerPill.classList.add('hidden');
      els.timerPill.classList.remove('is-urgent');
      return;
    }
    const nowServerEst = Date.now() + serverOffsetMs;
    const remainingSec = (Number(currentState.deadline_ms) - nowServerEst) / 1000;
    els.timerText.textContent = formatMmSs(remainingSec);
    els.timerPill.classList.remove('hidden');
    els.timerPill.classList.toggle('is-urgent', remainingSec <= 5);
  }

  function renderParticipantChip(p, allowKick, showAnswered) {
    const chip = el('span', 'live-chip' + (showAnswered && p.answered_current ? ' is-answered' : ''));
    const label = el('span', '', p.nickname);
    chip.appendChild(label);
    if (allowKick) {
      const kickBtn = el('button', 'live-chip-kick');
      kickBtn.type = 'button';
      kickBtn.setAttribute('aria-label', 'Retirer ' + p.nickname);
      kickBtn.setAttribute('data-tooltip', 'Retirer ce pseudonyme de la salle');
      kickBtn.appendChild(makeIcon('x', 12));
      kickBtn.addEventListener('click', () => {
        if (window.confirm('Retirer « ' + p.nickname + ' » de la séance ?')) {
          sendControl('kick', p.id);
        }
      });
      chip.appendChild(kickBtn);
    }
    return chip;
  }

  function renderBars(agg, revealed) {
    const list = el('div', 'live-bars-list');
    const bars = Array.isArray(agg.bars) ? agg.bars : [];
    bars.forEach((b) => {
      let cls = 'live-bar-row';
      if (revealed) {
        if (b.is_correct === true) cls += ' is-correct';
        else if (b.is_correct === false) cls += ' is-wrong-dim';
      }
      const row = el('div', cls);
      const head = el('div', '', '');
      head.style.display = 'flex';
      head.style.justifyContent = 'space-between';
      head.style.alignItems = 'center';
      head.style.gap = '10px';
      head.style.marginBottom = '6px';

      const lblWrap = el('span', '', '');
      lblWrap.style.display = 'inline-flex';
      lblWrap.style.alignItems = 'center';
      lblWrap.style.gap = '6px';
      lblWrap.style.fontWeight = '700';
      if (revealed && b.is_correct === true) {
        lblWrap.appendChild(makeIcon('check', 16));
      }
      lblWrap.appendChild(el('span', '', b.label));

      const pctVal = Number(b.pct || 0);
      const stats = el('span', '', String(b.count || 0) + ' (' + String(Math.round(pctVal)) + ' %)');
      stats.style.fontWeight = '700';
      stats.style.whiteSpace = 'nowrap';

      head.appendChild(lblWrap);
      head.appendChild(stats);

      const track = el('div', 'live-bar-track');
      const fill = el('div', 'live-bar-fill');
      fill.style.width = Math.max(0, Math.min(100, pctVal)) + '%';
      track.appendChild(fill);

      row.appendChild(head);
      row.appendChild(track);
      list.appendChild(row);
    });
    return list;
  }

  function renderWall(agg) {
    const wrap = el('div');
    const cards = Array.isArray(agg.cards) ? agg.cards : [];
    const info = el('p', 'muted', cards.length + (cards.length > 1 ? ' réponses anonymisées reçues' : ' réponse anonymisée reçue'));
    info.style.margin = '0 0 10px';
    wrap.appendChild(info);

    const grid = el('div', 'live-wall-grid');
    if (cards.length === 0) {
      grid.appendChild(el('p', 'muted', 'Aucune réponse reçue pour cette question.'));
    } else {
      cards.forEach((c) => {
        grid.appendChild(el('div', 'live-wall-card', c.text || '(Réponse vide)'));
      });
    }
    wrap.appendChild(grid);
    return wrap;
  }

  function renderHotspot(agg, question, revealed) {
    const wrap = el('div');
    if (revealed && agg.success_rate_pct !== null && agg.success_rate_pct !== undefined) {
      const sum = el('div', 'live-grouped-summary');
      sum.appendChild(el('span', 'badge badge-green', String(Math.round(Number(agg.success_rate_pct))) + ' % de clics dans la zone'));
      sum.appendChild(el('span', 'badge badge-gray', String(agg.correct_count || 0) + ' / ' + String(agg.total || 0) + ' correct(s)'));
      wrap.appendChild(sum);
    }

    const stage = el('div', 'live-hotspot-stage');
    if (question && question.image_url) {
      const img = el('img');
      img.src = question.image_url;
      img.alt = 'Zone cliquable';
      stage.appendChild(img);
    }

    // Overlay SVG/HTML de toutes les zones cibles (reveal uniquement, mono ou multi-zones OU)
    if (revealed && agg.target && typeof agg.target === 'object') {
      const targetZones = Array.isArray(agg.target.zones) ? agg.target.zones : [agg.target];
      let polySvg = null;
      targetZones.forEach((t) => {
        if (!t || typeof t !== 'object') return;
        if (t.shape === 'polygon' && Array.isArray(t.points) && t.points.length >= 3) {
          if (!polySvg) {
            polySvg = svgEl('svg', { viewBox: '0 0 100 100', preserveAspectRatio: 'none', class: 'live-hotspot-target-svg' });
            stage.appendChild(polySvg);
          }
          const ptsStr = t.points.map((p) => p.x + ',' + p.y).join(' ');
          polySvg.appendChild(svgEl('polygon', {
            points: ptsStr,
            fill: 'rgba(22, 163, 74, 0.25)',
            stroke: '#16a34a',
            'stroke-width': 2.5,
            'vector-effect': 'non-scaling-stroke',
          }));
        } else if (t.shape === 'rect') {
          const rect = el('div', 'live-hotspot-target-rect');
          rect.style.left = Number(t.x || 0) + '%';
          rect.style.top = Number(t.y || 0) + '%';
          rect.style.width = Number(t.width ?? t.w ?? 10) + '%';
          rect.style.height = Number(t.height ?? t.h ?? 10) + '%';
          stage.appendChild(rect);
        } else {
          const r = Number(t.radius || 10);
          const circ = el('div', 'live-hotspot-target-circle');
          circ.style.left = Number(t.x || 50) + '%';
          circ.style.top = Number(t.y || 50) + '%';
          circ.style.width = (r * 2) + '%';
          circ.style.aspectRatio = '1 / 1';
          stage.appendChild(circ);
        }
      });
    }

    const clicks = Array.isArray(agg.clicks) ? agg.clicks : [];
    clicks.forEach((pt) => {
      let cls = 'live-hotspot-dot is-neutral';
      if (revealed) {
        if (pt.is_correct === true) cls = 'live-hotspot-dot is-ok';
        else if (pt.is_correct === false) cls = 'live-hotspot-dot is-ko';
      }
      const dot = el('span', cls);
      dot.style.left = Number(pt.x || 0) + '%';
      dot.style.top = Number(pt.y || 0) + '%';
      stage.appendChild(dot);
    });

    wrap.appendChild(stage);
    return wrap;
  }

  function renderGrouped(agg, revealed) {
    const wrap = el('div');
    if (revealed && agg.success_rate_pct !== null && agg.success_rate_pct !== undefined) {
      const sum = el('div', 'live-grouped-summary');
      sum.appendChild(el('span', 'badge badge-green', String(Math.round(Number(agg.success_rate_pct))) + ' % de réussite'));
      sum.appendChild(el('span', 'badge badge-gray', String(agg.correct_count || 0) + ' correct(s)'));
      if (Number(agg.partial_count || 0) > 0) {
        sum.appendChild(el('span', 'badge badge-amber', String(agg.partial_count) + ' partiel(s)'));
      }
      sum.appendChild(el('span', 'badge badge-red', String(agg.wrong_count || 0) + ' incorrect(s)'));
      wrap.appendChild(sum);
    }

    const list = el('div', 'live-grouped-list');
    const items = Array.isArray(agg.top_answers) ? agg.top_answers : [];
    if (items.length === 0) {
      list.appendChild(el('p', 'muted', 'Aucune réponse reçue.'));
    } else {
      items.forEach((it) => {
        const row = el('div', 'live-grouped-item');
        if (revealed) {
          if (it.is_correct === true) row.classList.add('is-correct');
          else if (it.is_correct === false) row.classList.add('is-wrong');
        }
        const txt = el('span', '', it.text || '(Vide)');
        txt.style.fontWeight = '600';
        const cnt = el('span', 'badge badge-blue', String(it.count || 0));
        row.appendChild(txt);
        row.appendChild(cnt);
        list.appendChild(row);
      });
    }
    wrap.appendChild(list);
    return wrap;
  }

  function renderPodium(container, podium) {
    clearNode(container);
    const list = Array.isArray(podium) ? podium : [];
    if (list.length === 0) {
      container.appendChild(el('p', 'muted', 'Aucun score enregistré.'));
      return;
    }
    list.forEach((entry) => {
      const rank = Number(entry.rank || 0);
      const cls = 'live-podium-card' + (rank >= 1 && rank <= 3 ? ' is-rank-' + rank : '');
      const card = el('div', cls);
      card.appendChild(el('div', 'badge badge-blue', '#' + rank));
      const name = el('strong', '', entry.nickname);
      name.style.fontSize = '1.05rem';
      card.appendChild(name);
      card.appendChild(el('span', 'muted', String(entry.total_points || 0) + ' pts · ' + String(entry.correct_count || 0) + ' ok'));
      container.appendChild(card);
    });
  }

  function renderSummaryTable(rows) {
    clearNode(els.summaryTbody);
    const list = Array.isArray(rows) ? rows : [];
    if (list.length === 0) {
      const tr = el('tr');
      const td = el('td', 'muted', 'Aucune question dans ce quiz.');
      td.colSpan = 5;
      tr.appendChild(td);
      els.summaryTbody.appendChild(tr);
      return;
    }
    list.forEach((q) => {
      const rate = q.success_rate_pct;
      const tr = el('tr');
      if (rate !== null && rate !== undefined && Number(rate) < 50) {
        tr.style.background = '#fef2f2';
      }
      tr.appendChild(el('td', '', 'Q' + q.position));
      const tdType = el('td');
      tdType.appendChild(el('span', 'badge badge-gray', typeLabel(q.type)));
      tr.appendChild(tdType);
      const promptStr = String(q.prompt || '');
      tr.appendChild(el('td', '', promptStr.length > 100 ? promptStr.slice(0, 100) + '…' : promptStr));

      const tdRate = el('td');
      const isOpen = Boolean(q.is_open) || q.type === 'open';
      if (isOpen) {
        tdRate.appendChild(el('span', 'badge badge-gray', 'Réponse ouverte'));
      } else if (rate === null || rate === undefined) {
        tdRate.appendChild(el('span', 'muted', 'N/A'));
      } else {
        const num = Number(rate);
        const color = num < 50 ? '#dc2626' : (num < 75 ? '#d97706' : '#16a34a');
        const box = el('div');
        box.style.display = 'flex';
        box.style.alignItems = 'center';
        box.style.gap = '8px';
        const track = el('div', 'progress-track');
        track.style.flex = '1';
        const fill = el('div', 'progress-fill');
        fill.style.width = Math.max(0, Math.min(100, num)) + '%';
        fill.style.background = color;
        track.appendChild(fill);
        const pctLbl = el('strong', '', String(Math.round(num)) + ' %');
        pctLbl.style.color = color;
        pctLbl.style.minWidth = '42px';
        pctLbl.style.textAlign = 'right';
        box.appendChild(track);
        box.appendChild(pctLbl);
        tdRate.appendChild(box);
      }
      tr.appendChild(tdRate);
      tr.appendChild(el('td', 'muted', String(q.correct_count || 0) + ' / ' + String(q.answered || 0)));
      els.summaryTbody.appendChild(tr);
    });
  }

  function renderDock(data) {
    const st = data.state;
    const isLast = (data.question_index + 1) >= data.total_questions;

    const hasActiveTimer = (st === 'question' && data.deadline_ms !== null && data.deadline_ms !== undefined);
    els.dockStart.classList.toggle('hidden', st !== 'lobby');
    els.dockReveal.classList.toggle('hidden', st !== 'question');
    els.dockAddTime.classList.toggle('hidden', !hasActiveTimer);
    els.dockToggleVotes.classList.toggle('hidden', st !== 'question');
    els.dockNext.classList.toggle('hidden', st !== 'reveal');
    els.dockFinish.classList.toggle('hidden', !(st === 'question' || st === 'reveal'));

    if (els.dockToggleVotesLabel) {
      els.dockToggleVotesLabel.textContent = data.show_votes_during ? 'Masquer les votes' : 'Voir les votes';
    }
    if (els.dockNextLabel) {
      els.dockNextLabel.textContent = isLast ? 'Terminer le quiz' : 'Question suivante';
    }
  }

  function renderState(data) {
    currentState = data;
    if (data.server_now_ms) {
      serverOffsetMs = Number(data.server_now_ms) - Date.now();
    }

    const st = data.state;
    const totalQ = Number(data.total_questions || 0);
    const qIdx = Number(data.question_index || 0);
    const pCount = Number(data.participant_count || 0);
    const aCount = Number(data.answered_count || 0);

    els.participantsBadge.textContent = pCount + (pCount > 1 ? ' participants' : ' participant');
    if (st === 'lobby') {
      els.progressBadge.textContent = 'Salle d\'attente';
    } else if (st === 'finished') {
      els.progressBadge.textContent = 'Terminé';
    } else {
      els.progressBadge.textContent = 'Question ' + Math.min(totalQ, qIdx + 1) + ' / ' + totalQ;
    }

    els.viewLobby.classList.toggle('hidden', st !== 'lobby');
    els.viewQuestion.classList.toggle('hidden', !(st === 'question' || st === 'reveal'));
    els.viewFinished.classList.toggle('hidden', st !== 'finished');

    const participants = Array.isArray(data.participants) ? data.participants : [];

    if (st === 'lobby') {
      els.lobbyCount.textContent = String(pCount);
      els.lobbyEmpty.classList.toggle('hidden', participants.length > 0);
      clearNode(els.lobbyChips);
      participants.forEach((p) => {
        els.lobbyChips.appendChild(renderParticipantChip(p, true, false));
      });
    } else if (st === 'question' || st === 'reveal') {
      const q = data.current_question || {};
      const revealed = (st === 'reveal');
      els.qNumber.textContent = 'Question ' + (q.position || (qIdx + 1));
      els.qType.textContent = typeLabel(q.type || '');
      els.qPrompt.textContent = q.prompt || '';
      els.stateRevealBadge.classList.toggle('hidden', !revealed);

      if (q.attachment_name) {
        els.qAttBadge.classList.remove('hidden');
        els.qAttText.textContent = 'Fichier joint sur téléphone : ' + q.attachment_name;
      } else {
        els.qAttBadge.classList.add('hidden');
      }

      if (q.image_url) {
        if (els.qImage.getAttribute('src') !== q.image_url) {
          els.qImage.setAttribute('src', q.image_url);
        }
        els.qMediaWrap.classList.remove('hidden');
      } else {
        els.qMediaWrap.classList.add('hidden');
      }

      els.counterText.textContent = aCount + ' / ' + pCount + (aCount > 1 ? ' réponses reçues' : ' réponse reçue');
      const pct = pCount > 0 ? Math.round((aCount / pCount) * 100) : 0;
      els.counterFill.style.width = Math.max(0, Math.min(100, pct)) + '%';

      els.qChipsWrap.classList.toggle('hidden', revealed);
      if (!revealed) {
        clearNode(els.qChips);
        participants.forEach((p) => {
          els.qChips.appendChild(renderParticipantChip(p, false, true));
        });
      }

      const showAgg = revealed || Boolean(data.show_votes_during);
      els.aggArea.classList.toggle('hidden', !showAgg || !data.aggregation);
      if (showAgg && data.aggregation) {
        clearNode(els.aggArea);
        const agg = data.aggregation;
        if (agg.kind === 'bars') els.aggArea.appendChild(renderBars(agg, revealed));
        else if (agg.kind === 'wall') els.aggArea.appendChild(renderWall(agg));
        else if (agg.kind === 'hotspot') els.aggArea.appendChild(renderHotspot(agg, q, revealed));
        else if (agg.kind === 'grouped') els.aggArea.appendChild(renderGrouped(agg, revealed));
      }

      if (revealed && q.correct_display) {
        clearNode(els.expectedBox);
        els.expectedBox.appendChild(el('strong', '', 'Réponse attendue : '));
        els.expectedBox.appendChild(el('span', '', q.correct_display));
        els.expectedBox.classList.remove('hidden');
      } else {
        els.expectedBox.classList.add('hidden');
      }

      if (revealed && q.explanation) {
        clearNode(els.explanationBox);
        els.explanationBox.appendChild(el('strong', '', 'Explication : '));
        els.explanationBox.appendChild(el('span', '', q.explanation));
        els.explanationBox.classList.remove('hidden');
      } else {
        els.explanationBox.classList.add('hidden');
      }

      const showPodium = revealed && data.session && data.session.gamified && Array.isArray(data.podium) && data.podium.length > 0;
      els.revealPodium.classList.toggle('hidden', !showPodium);
      if (showPodium) renderPodium(els.revealPodiumGrid, data.podium);
    } else if (st === 'finished') {
      const showFinal = data.session && data.session.gamified && Array.isArray(data.podium) && data.podium.length > 0;
      els.finalPodiumWrap.classList.toggle('hidden', !showFinal);
      if (showFinal) renderPodium(els.finalPodiumGrid, data.podium);
      renderSummaryTable(data.summary_analytics || []);
    }

    renderDock(data);
    updateTimerDisplay();
  }

  async function fetchState() {
    try {
      const res = await fetch('/trainer/api/live_quiz_state.php?session=' + encodeURIComponent(CFG.sessionCode), {
        cache: 'no-store',
      });
      const parsed = await parseJsonResponse(res);
      if (!parsed.ok || !parsed.data || !parsed.data.ok) {
        consecutivePollErrors++;
        const msg = (parsed.data && parsed.data.error)
          ? parsed.data.error
          : 'Erreur de synchronisation avec le serveur (HTTP ' + parsed.status + ').';
        showError(msg);
        return;
      }
      consecutivePollErrors = 0;
      showError('');
      renderState(parsed.data);
    } catch (_) {
      consecutivePollErrors++;
      showError('Connexion interrompue — nouvelle tentative automatique…');
    }
  }

  async function sendControl(command, participantId) {
    if (isSendingControl) return;
    isSendingControl = true;
    try {
      const payload = {
        session_code: CFG.sessionCode,
        csrf_token: CFG.csrfToken,
        command,
      };
      if (participantId) payload.participant_id = participantId;
      const res = await fetch('/trainer/api/live_quiz_control.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const parsed = await parseJsonResponse(res);
      if (!parsed.ok || !parsed.data || !parsed.data.ok) {
        const msg = (parsed.data && parsed.data.error)
          ? parsed.data.error
          : 'Action refusée par le serveur (HTTP ' + parsed.status + ').';
        showError(msg);
        return;
      }
      consecutivePollErrors = 0;
      showError('');
      renderState(parsed.data);
    } catch (_) {
      showError('Impossible d\'envoyer la commande. Vérifiez votre connexion.');
    } finally {
      isSendingControl = false;
    }
  }

  function schedulePoll() {
    if (pollTimer) clearTimeout(pollTimer);
    let delay;
    if (consecutivePollErrors > 0) {
      delay = POLL_BACKOFF_STEPS[Math.min(consecutivePollErrors - 1, POLL_BACKOFF_STEPS.length - 1)];
    } else {
      delay = document.hidden ? POLL_HIDDEN_MS : POLL_ACTIVE_MS;
    }
    pollTimer = setTimeout(async () => {
      await fetchState();
      schedulePoll();
    }, delay);
  }

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      if (pollTimer) clearTimeout(pollTimer);
      fetchState().then(schedulePoll);
    }
  });

  window.addEventListener('pagehide', () => {
    if (pollTimer) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
    if (timerTick) {
      clearInterval(timerTick);
      timerTick = null;
    }
  });

  function toggleFullscreen() {
    if (!document.fullscreenElement) {
      if (document.documentElement.requestFullscreen) {
        document.documentElement.requestFullscreen().catch(() => {});
      }
    } else if (document.exitFullscreen) {
      document.exitFullscreen().catch(() => {});
    }
  }

  // Liaison des boutons du dock
  els.dockStart.addEventListener('click', () => sendControl('start'));
  els.dockReveal.addEventListener('click', () => sendControl('reveal'));
  els.dockAddTime.addEventListener('click', () => sendControl('add_time'));
  els.dockToggleVotes.addEventListener('click', () => sendControl('toggle_votes'));
  els.dockNext.addEventListener('click', () => sendControl('next'));
  els.dockFinish.addEventListener('click', () => {
    if (window.confirm('Terminer immédiatement ce quiz en direct et afficher le bilan final ?')) {
      sendControl('finish');
    }
  });
  els.dockFullscreen.addEventListener('click', toggleFullscreen);
  els.btnRestart.addEventListener('click', () => {
    if (window.confirm('Recommencer ce quiz depuis la salle d\'attente ? Les réponses précédentes de cette séance seront effacées.')) {
      sendControl('restart');
    }
  });

  if (els.copyBtn) {
    function markProjCopied(ok) {
      if (!ok) {
        showToast('Copie impossible : sélectionnez le lien manuellement.');
        return;
      }
      if (els.copyLabel) {
        els.copyLabel.textContent = 'Lien copié !';
        setTimeout(() => { els.copyLabel.textContent = 'Copier le lien'; }, 1800);
      }
      showToast('Lien copié dans le presse-papiers.');
    }
    els.copyBtn.addEventListener('click', () => {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(CFG.joinUrl).then(() => {
          markProjCopied(true);
        }).catch(() => {
          markProjCopied(fallbackCopyText(CFG.joinUrl));
        });
      } else {
        markProjCopied(fallbackCopyText(CFG.joinUrl));
      }
    });
  }

  // Raccourcis clavier (ignorés dans les champs texte ou si une modale est ouverte)
  document.addEventListener('keydown', (e) => {
    const helpModal = document.getElementById('proj-help-modal');
    if (helpModal && !helpModal.classList.contains('hidden')) {
      return;
    }
    if (els.qrLightbox && !els.qrLightbox.classList.contains('hidden')) {
      if (e.key === 'Escape' || e.code === 'Space') {
        e.preventDefault();
        els.qrLightbox.classList.add('hidden');
      }
      return;
    }
    const tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
    if (tag === 'input' || tag === 'textarea' || tag === 'select' || (e.target && e.target.isContentEditable)) {
      return;
    }
    if (e.code === 'Space' || e.key === 'ArrowRight') {
      if (!currentState) return;
      e.preventDefault();
      if (currentState.state === 'lobby') sendControl('start');
      else if (currentState.state === 'question') sendControl('reveal');
      else if (currentState.state === 'reveal') sendControl('next');
    } else if (e.key === 'f' || e.key === 'F') {
      e.preventDefault();
      toggleFullscreen();
    } else if ((e.key === 'v' || e.key === 'V') && currentState && currentState.state === 'question') {
      e.preventDefault();
      sendControl('toggle_votes');
    }
  });

  initQr();
  initTooltips();
  timerTick = setInterval(updateTimerDisplay, 250);
  fetchState().then(schedulePoll);
})();
